<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\CommissionController as WebCommissionController;
use App\Models\Commission;
use App\Models\CommissionSettlement;
use App\Models\User;
use App\Support\ApiPresenter;
use App\Support\Commissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Comisiones en la API: lo que se debe, el resumen, el detalle por
 * profesional, liquidar (se paga como gasto de Finanzas), el historial y
 * «Mis comisiones» (cada profesional, solo lo suyo).
 */
class CommissionController extends WebCommissionController
{
    /** Por pagar, de cualquier fecha. */
    public function pendingList(): JsonResponse
    {
        $pending = Commissions::pending();

        return response()->json([
            'total' => round($pending->sum('total'), 2),
            'data' => $pending->map(fn ($row) => [
                'user' => ['id' => $row['user']?->id, 'name' => $row['user']?->name],
                'count' => $row['count'],
                'total' => $row['total'],
                'since' => ApiPresenter::date($row['since']),
            ])->values(),
        ]);
    }

    public function overview(): JsonResponse
    {
        [$from, $to] = $this->period();

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'data' => Commissions::summary($from, $to)->map(fn ($row) => ['user' => ['id' => $row['user']?->id, 'name' => $row['user']?->name]]
                + collect($row)->except('user')->all())->values(),
        ]);
    }

    public function detailFor(User $user): JsonResponse
    {
        $this->ensureStaff($user);

        return response()->json($this->statementFor($user));
    }

    public function pay(Request $request, User $user): JsonResponse
    {
        return response()->json(self::presentSettlement($this->settleFor($user, $request->all())->load(['user', 'payer', 'expense'])), 201);
    }

    public function history(Request $request): JsonResponse
    {
        $page = CommissionSettlement::with(['user', 'payer', 'expense'])
            ->when($request->query('user_id'), fn ($q, $id) => $q->where('user_id', $id))
            ->latest('number')->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($s) => self::presentSettlement($s))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function receipt(CommissionSettlement $settlement): JsonResponse
    {
        $settlement->load(['user', 'payer', 'expense', 'commissions.sale', 'commissions.settlement']);

        return response()->json(self::presentSettlement($settlement) + [
            'commissions' => $settlement->commissions->sortBy('earned_at')->map(fn ($c) => self::presentCommission($c))->values(),
        ]);
    }

    public function annul(Request $request, CommissionSettlement $settlement): JsonResponse
    {
        $reason = $request->validate(['cancel_reason' => 'required|string|max:255'], [], ['cancel_reason' => 'motivo'])['cancel_reason'];
        Commissions::cancelSettlement($settlement, $reason);

        return response()->json(self::presentSettlement($settlement->fresh(['user', 'payer', 'expense'])));
    }

    /** Lo del usuario conectado; nunca lo de un compañero. */
    public function own(Request $request): JsonResponse
    {
        return response()->json($this->statementFor($request->user()));
    }

    /** @return array<string, mixed> */
    protected function statementFor(User $user): array
    {
        [$from, $to] = $this->period();
        $totals = Commissions::summary($from, $to, $user->id)->first();

        return [
            'user' => ['id' => $user->id, 'name' => $user->name],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'earned' => $totals['earned'] ?? 0,
            'settled' => $totals['settled'] ?? 0,
            'pending' => $totals['pending'] ?? 0,
            'pending_all' => round((float) Commission::where('user_id', $user->id)->pending()->sum('amount'), 2),
            'data' => $this->rowsFor($user, $from, $to)->map(fn ($c) => self::presentCommission($c))->values(),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentCommission(Commission $c): array
    {
        return [
            'id' => $c->id,
            'earned_at' => ApiPresenter::dt($c->earned_at),
            'sale_code' => $c->sale?->code,
            'description' => $c->description,
            'kind' => $c->kind,
            'base' => (float) $c->base,
            'type' => $c->type,
            'value' => (float) $c->value,
            'rate' => $c->rate_label,
            'amount' => (float) $c->amount,
            'pending' => $c->isPending(),
            'settlement' => $c->settlement?->code,
        ];
    }

    /** @return array<string, mixed> */
    public static function presentSettlement(CommissionSettlement $s): array
    {
        return [
            'id' => $s->id,
            'code' => $s->code,
            'user' => ['id' => $s->user?->id, 'name' => $s->user?->name],
            'period_start' => ApiPresenter::date($s->period_start),
            'period_end' => ApiPresenter::date($s->period_end),
            'commissions_count' => $s->commissions_count,
            'total' => (float) $s->total,
            'status' => $s->status,
            'paid_at' => ApiPresenter::dt($s->paid_at),
            'paid_by' => $s->payer?->name,
            'source_label' => $s->expense?->source_label,
            'expense_id' => $s->expense_id,
            'notes' => $s->notes,
            'cancel_reason' => $s->cancel_reason,
        ];
    }
}
