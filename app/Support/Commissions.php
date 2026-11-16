<?php

namespace App\Support;

use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\CommissionSettlement;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Personal;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Comisiones (MODULO-COMISIONES.md):
 *
 * - Se calculan AL COBRAR, con la regla vigente ese día, y se guardan con su
 *   base, tipo y valor: nada se recalcula después.
 * - Sin regla no hay comisión. Gana la más específica (profesional + servicio
 *   concreto › profesional + categoría › equipo + servicio › equipo + categoría).
 * - Base = total de la línea (cantidad × precio − descuento de la línea). El
 *   descuento general de la venta lo asume la veterinaria. El monto fijo es por línea.
 * - Anular o devolver: lo pendiente se borra; lo ya liquidado queda y se
 *   genera un ajuste NEGATIVO que se descuenta solo en la próxima liquidación.
 * - Liquidar = pagar como un gasto de Finanzas («Comisiones», pago a personal)
 *   desde una cuenta o la caja.
 */
final class Commissions
{
    public static function enabled(?Company $company = null): bool
    {
        return (bool) ($company ?? app(Tenancy::class)->company())?->planAllows('comisiones');
    }

    /** Devenga las comisiones de una venta recién cobrada (dentro de su transacción). */
    public static function accrue(Sale $sale): void
    {
        if (! self::enabled()) {
            return;
        }

        $rules = CommissionRule::where('active', true)->get();
        if ($rules->isEmpty()) {
            return;
        }

        foreach ($sale->items()->whereNotNull('professional_id')->get() as $item) {
            $rule = self::ruleFor($item, $rules);
            if (! $rule) {
                continue;
            }

            $base = round((float) $item->total, 2);
            $amount = $rule->type === 'porcentaje' ? round($base * (float) $rule->value / 100, 2) : round((float) $rule->value, 2);
            if ($amount <= 0) {
                continue;
            }

            Commission::create([
                'company_id' => $sale->company_id,
                'sale_id' => $sale->id,
                'sale_item_id' => $item->id,
                'user_id' => $item->professional_id,
                'commission_rule_id' => $rule->id,
                'kind' => 'devengada',
                'description' => $item->description,
                'base' => $base,
                'type' => $rule->type,
                'value' => $rule->value,
                'amount' => $amount,
                'earned_at' => $sale->created_at ?? now(),
            ]);
        }
    }

    /** La regla ganadora para una línea, o null si ninguna encaja. */
    public static function ruleFor(SaleItem $item, Collection $rules): ?CommissionRule
    {
        return $rules
            ->filter(fn (CommissionRule $rule) => self::matches($rule, $item))
            // A igual prioridad, la más reciente (la validación impide duplicados activos).
            ->sortBy([fn ($a, $b) => $a->priority <=> $b->priority, fn ($a, $b) => $b->id <=> $a->id])
            ->first();
    }

    public static function matches(CommissionRule $rule, SaleItem $item): bool
    {
        if ($rule->user_id && $rule->user_id !== $item->professional_id) {
            return false;
        }

        if ($rule->applies_to === 'servicio') {
            return $item->type === 'service' && $item->service_id && $item->service_id === $rule->service_id;
        }

        return $item->type === (CommissionRule::LINE_TYPES[$rule->applies_to] ?? null);
    }

    /**
     * Al anular una venta: borra lo pendiente y ajusta en negativo lo liquidado.
     *
     * @return int cuántas comisiones ya liquidadas quedaron con un ajuste
     */
    public static function onCancel(Sale $sale, string $reason): int
    {
        Commission::where('sale_id', $sale->id)->pending()->delete();

        $adjusted = 0;
        foreach (Commission::where('sale_id', $sale->id)->where('kind', 'devengada')->get() as $commission) {
            // Lo que quedó pagado de esa comisión, contando ajustes ya liquidados.
            $net = round((float) $commission->amount + (float) Commission::where('adjusts_commission_id', $commission->id)->sum('amount'), 2);
            if ($net > 0) {
                self::adjust($commission, -$net, "Anulación {$sale->code}: {$commission->description}");
                $adjusted++;
            }
        }

        return $adjusted;
    }

    /**
     * Devolución parcial: ajuste negativo proporcional a lo devuelto.
     *
     * @param  array<int, float>  $returned  sale_item_id => cantidad devuelta ahora
     */
    public static function onReturn(Sale $sale, array $returned): void
    {
        foreach ($returned as $itemId => $quantity) {
            $commission = Commission::where('sale_item_id', $itemId)->where('kind', 'devengada')->first();
            $item = $commission?->item;
            if (! $commission || ! $item || (float) $item->quantity <= 0) {
                continue;
            }

            $amount = round((float) $commission->amount * (float) $quantity / (float) $item->quantity, 2);
            if ($amount > 0) {
                self::adjust($commission, -$amount, "Devolución {$sale->code}: {$commission->description}");
            }
        }
    }

    private static function adjust(Commission $commission, float $amount, string $description): Commission
    {
        return Commission::create([
            'company_id' => $commission->company_id,
            'sale_id' => $commission->sale_id,
            'sale_item_id' => $commission->sale_item_id,
            'user_id' => $commission->user_id,
            'commission_rule_id' => $commission->commission_rule_id,
            'kind' => 'ajuste',
            'adjusts_commission_id' => $commission->id,
            'description' => $description,
            'base' => $commission->base,
            'type' => $commission->type,
            'value' => $commission->value,
            'amount' => round($amount, 2),
            'earned_at' => now(),
        ]);
    }

    /**
     * Lo que se debe, de CUALQUIER fecha (no depende del filtro del período).
     *
     * @return Collection<int, array{user: User, count: int, total: float, since: Carbon}>
     */
    public static function pending(): Collection
    {
        return Commission::with('user')->pending()->get()
            ->groupBy('user_id')
            ->map(fn (Collection $rows) => [
                'user' => $rows->first()->user,
                'count' => $rows->where('kind', 'devengada')->count(),
                'total' => round((float) $rows->sum('amount'), 2),
                'since' => $rows->min('earned_at'),
            ])
            ->filter(fn ($row) => $row['total'] != 0.0)
            ->sortByDesc('total')->values();
    }

    /**
     * Resumen del período por profesional (solo quien tuvo movimiento).
     *
     * @return Collection<int, array{user: User, count: int, earned: float, pending: float, settled: float}>
     */
    public static function summary(Carbon $from, Carbon $to, ?int $userId = null): Collection
    {
        return Commission::with('user')
            ->whereBetween('earned_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->get()
            ->groupBy('user_id')
            ->map(fn (Collection $rows) => [
                'user' => $rows->first()->user,
                'count' => $rows->where('kind', 'devengada')->count(),
                'earned' => round((float) $rows->sum('amount'), 2),
                'pending' => round((float) $rows->whereNull('commission_settlement_id')->sum('amount'), 2),
                'settled' => round((float) $rows->whereNotNull('commission_settlement_id')->sum('amount'), 2),
            ])
            ->sortByDesc('earned')->values();
    }

    /**
     * Liquida (paga) las comisiones pendientes de un profesional en el período.
     *
     * @param  array{source: string, account: ?\App\Models\FinanceAccount, session: ?\App\Models\CashSession}  $from
     */
    public static function settle(User $professional, string $start, string $end, ?string $notes, array $from): CommissionSettlement
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->endOfDay();
        if ($start->gt($end)) {
            throw ValidationException::withMessages(['period_start' => 'El inicio del período no puede ser posterior al fin.']);
        }

        return DB::transaction(function () use ($professional, $start, $end, $notes, $from) {
            $commissions = Commission::where('user_id', $professional->id)->pending()
                ->whereBetween('earned_at', [$start, $end])->lockForUpdate()->get();
            $total = round((float) $commissions->sum('amount'), 2);

            if ($commissions->isEmpty()) {
                throw ValidationException::withMessages(['period_start' => 'No hay nada pendiente de liquidar en ese período.']);
            }
            if ($total <= 0) {
                throw ValidationException::withMessages(['period_start' => 'En ese período los ajustes superan a lo ganado ('
                    . Money::format($total, app(Tenancy::class)->company()) . '): se descontará en la próxima liquidación.']);
            }

            $companyId = app(Tenancy::class)->id();
            $number = (int) CommissionSettlement::forCompany($companyId)->lockForUpdate()->max('number') + 1;
            $settlement = CommissionSettlement::create([
                'user_id' => $professional->id,
                'number' => $number,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'commissions_count' => $commissions->where('kind', 'devengada')->count(),
                'total' => $total,
                'status' => 'pagada',
                'paid_at' => now(),
                'paid_by' => auth()->id(),
                'notes' => $notes,
            ]);

            $expense = Expenses::record([
                'expense_category_id' => self::expenseCategory()->id,
                'personal_id' => self::personalFor($professional)->id,
                'concept' => "Liquidación {$settlement->code} · {$professional->name}",
                'amount' => $total,
                'spent_at' => now()->toDateString(),
                'branch_id' => $from['session']?->caja?->branch_id ?? $from['account']?->branch_id,
                'notes' => $notes,
            ], $from);

            $settlement->update(['expense_id' => $expense->id]);
            Commission::whereIn('id', $commissions->pluck('id'))->update(['commission_settlement_id' => $settlement->id]);

            return $settlement;
        });
    }

    /** Anula una liquidación: el dinero vuelve (se anula su gasto) y las comisiones quedan pendientes otra vez. */
    public static function cancelSettlement(CommissionSettlement $settlement, string $reason): void
    {
        DB::transaction(function () use ($settlement, $reason) {
            $settlement = CommissionSettlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();
            if ($settlement->isCancelled()) {
                throw ValidationException::withMessages(['cancel_reason' => 'Esa liquidación ya está anulada.']);
            }

            if ($settlement->expense && ! $settlement->expense->isCancelled()) {
                Expenses::cancel($settlement->expense, "Anulación de la liquidación {$settlement->code}: {$reason}", fromSettlement: true);
            }

            Commission::where('commission_settlement_id', $settlement->id)->update(['commission_settlement_id' => null]);
            $settlement->update(['status' => 'anulada', 'cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason]);
        });
    }

    /** La categoría de sistema «Comisiones» (pago a personal); se crea o reactiva al liquidar. */
    public static function expenseCategory(): ExpenseCategory
    {
        $category = ExpenseCategory::firstOrNew(['name' => ExpenseCategory::COMMISSIONS]);
        $category->fill(ExpenseCategory::attributesFor('personal') + ['active' => true])->save();

        return $category;
    }

    /** La ficha de personal del profesional (el gasto se registra a su nombre); se crea si no existe. */
    public static function personalFor(User $user): Personal
    {
        return Personal::firstOrCreate(['user_id' => $user->id], ['full_name' => $user->name, 'email' => $user->email, 'active' => true]);
    }

    /**
     * Profesional de una línea: el indicado; si no, el de lo atendido que se
     * cobra (la consulta, la internación, el estudio) o el de la venta.
     */
    public static function professionalForLine(array $line, ?int $saleProfessional): ?int
    {
        if (! empty($line['professional_id'])) {
            return (int) $line['professional_id'];
        }

        $fromRecord = match (true) {
            ! empty($line['consultation_id']) => \App\Models\Consultation::whereKey($line['consultation_id'])->value('veterinarian_id'),
            ! empty($line['hospitalization_id']) => \App\Models\Hospitalization::whereKey($line['hospitalization_id'])->value('veterinarian_id'),
            ! empty($line['lab_request_id']) => \App\Models\LabRequest::whereKey($line['lab_request_id'])->selectRaw('coalesce(responsible_id, requested_by) as who')->value('who'),
            default => null,
        };

        return $fromRecord ? (int) $fromRecord : $saleProfessional;
    }
}
