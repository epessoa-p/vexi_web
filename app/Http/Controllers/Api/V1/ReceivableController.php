<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\SaleController as WebSaleController;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Support\ApiPresenter;
use App\Support\Cash;
use App\Support\DebtReminder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Cuentas por cobrar en la app (§17.9): quién debe, cuánto y desde cuándo;
 * lo que debe un cliente venta por venta y el registro de abonos con las
 * mismas reglas que la web (método, referencia y caja abierta).
 */
class ReceivableController extends WebSaleController
{
    /** Deudores, del que más debe al que menos, y los últimos cobros. */
    public function debtors(Request $request): JsonResponse
    {
        $company = $request->attributes->get('tenant_company');
        $sales = Sale::with('client')->receivable()
            ->when($request->query('q'), fn ($q, $term) => $q->whereHas('client', fn ($c) => $c->search($term)))
            ->get();

        $debtors = $sales->groupBy('client_id')->map(function (Collection $group) use ($company) {
            $client = $group->first()->client;
            $balance = round((float) $group->sum('balance'), 2);
            $overdue = $group->filter(fn (Sale $s) => $s->isOverdue());

            return [
                'client' => ApiPresenter::client($client),
                'balance' => $balance,
                'overdue_balance' => round((float) $overdue->sum('balance'), 2),
                'sales_count' => $group->count(),
                'oldest' => ApiPresenter::date($group->min('created_at')),
                'whatsapp_reminder' => DebtReminder::reminderUrl($client, $balance, $company),
            ];
        })
            ->when($request->boolean('overdue'), fn ($c) => $c->filter(fn ($d) => $d['overdue_balance'] > 0))
            ->sortByDesc('balance')->values();

        return response()->json([
            'total' => round((float) $sales->sum('balance'), 2),
            'overdue_total' => round((float) $sales->filter(fn (Sale $s) => $s->isOverdue())->sum('balance'), 2),
            'data' => $debtors,
            'collections' => SalePayment::with(['sale.client', 'paymentMethod', 'user'])
                ->where('kind', 'installment')->latest('paid_at')->latest('id')->limit(20)->get()
                ->map(fn (SalePayment $p) => [
                    'id' => $p->id,
                    'paid_at' => ApiPresenter::dt($p->paid_at),
                    'amount' => (float) $p->amount,
                    'method' => $p->paymentMethod?->name,
                    'reference' => $p->reference,
                    'client' => $p->sale?->client ? ['id' => $p->sale->client->id, 'name' => $p->sale->client->full_name] : null,
                    'sale_code' => $p->sale?->code,
                    'user' => $p->user?->name,
                ])->values(),
        ]);
    }

    /** Lo que debe un cliente: cada venta con saldo, lo que llevó y lo que ya pagó. */
    public function forClient(Request $request, Client $client): JsonResponse
    {
        $company = $request->attributes->get('tenant_company');
        $sales = Sale::with(['items', 'payments.paymentMethod', 'payments.user', 'pet'])
            ->where('client_id', $client->id)->receivable()
            ->orderByRaw('due_date is null')->orderBy('due_date')->orderBy('created_at')
            ->get();
        $balance = round((float) $sales->sum('balance'), 2);

        return response()->json([
            'client' => ApiPresenter::client($client),
            'balance' => $balance,
            'overdue_balance' => round((float) $sales->filter(fn (Sale $s) => $s->isOverdue())->sum('balance'), 2),
            'whatsapp_reminder' => DebtReminder::reminderUrl($client, $balance, $company),
            'sales' => $sales->map(fn (Sale $s) => $this->presentSale($s))->values(),
        ]);
    }

    /** Métodos de pago y cajas abiertas para registrar un abono. */
    public function paymentOptions(): JsonResponse
    {
        return response()->json([
            'methods' => PaymentMethod::where('active', true)->orderBy('sort')->orderBy('id')->get()
                ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name, 'type' => $m->type, 'requires_reference' => $m->requires_reference])->values(),
            'cash_enabled' => Cash::enabled(),
            'sessions' => Cash::enabled()
                ? Cash::openSessions()->map(fn ($s) => ['id' => $s->id, 'name' => $s->caja?->name ?? "Caja #{$s->id}"])->values()
                : [],
        ]);
    }

    /** Abono a una venta. Devuelve la venta, el saldo del cliente y el recibo por WhatsApp. */
    public function pay(Request $request, Sale $sale): JsonResponse
    {
        $amount = $this->collectPayment($sale);
        $company = $request->attributes->get('tenant_company');
        $sale = $sale->fresh(['items', 'payments.paymentMethod', 'payments.user', 'pet', 'client']);
        $clientBalance = $sale->client_id
            ? round((float) Sale::where('client_id', $sale->client_id)->receivable()->sum('balance'), 2)
            : (float) $sale->balance;

        return response()->json([
            'amount' => $amount,
            'sale' => $this->presentSale($sale),
            'client_balance' => $clientBalance,
            'whatsapp_receipt' => DebtReminder::receiptUrl($sale->client, $amount, $clientBalance, $company),
        ], 201);
    }

    /** @return array<string, mixed> */
    protected function presentSale(Sale $sale): array
    {
        return [
            'id' => $sale->id,
            'code' => $sale->code,
            'created_at' => ApiPresenter::dt($sale->created_at),
            'due_date' => ApiPresenter::date($sale->due_date),
            'overdue' => $sale->isOverdue(),
            'total' => (float) $sale->total,
            'paid' => round((float) $sale->paid - (float) $sale->refunded, 2),
            'balance' => (float) $sale->balance,
            'pet' => $sale->pet?->name,
            'items' => $sale->items->map(fn ($i) => [
                'description' => $i->description,
                'quantity' => (float) $i->quantity,
                'total' => (float) $i->total,
            ])->values(),
            'payments' => $sale->payments->sortByDesc('paid_at')->map(fn (SalePayment $p) => [
                'id' => $p->id,
                'paid_at' => ApiPresenter::dt($p->paid_at),
                'amount' => (float) $p->amount,
                'method' => $p->paymentMethod?->name,
                'reference' => $p->reference,
                'kind' => $p->kind,
                'user' => $p->user?->name,
            ])->values(),
        ];
    }
}
