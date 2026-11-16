<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\CommissionSettlement;
use App\Models\Service;
use App\Models\User;
use App\Support\Commissions;
use App\Support\PaymentSource;
use App\Support\Staff;
use App\Support\Tenancy;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Comisiones (Finanzas): resumen del período, lo que se debe de cualquier
 * fecha, detalle por profesional, liquidación (se paga como gasto), historial,
 * reglas y la vista de cada profesional («Mis comisiones»).
 * La API (Api\V1\CommissionController) reutiliza estas validaciones.
 */
class CommissionController extends Controller
{
    public function index()
    {
        [$from, $to] = $this->period();

        return view('admin.commissions.index', [
            'pending' => Commissions::pending(),
            'summary' => Commissions::summary($from, $to),
            'settlements' => CommissionSettlement::with(['user', 'payer'])
                ->when(request('user_id'), fn ($q, $id) => $q->where('user_id', $id))
                ->latest('number')->paginate(20, ['*'], 'liq')->withQueryString(),
            'activeRules' => CommissionRule::where('active', true)->count(),
            'professionals' => Staff::professionals(app(Tenancy::class)->company()),
            'from' => $from,
            'to' => $to,
        ]);
    }

    public function professional(User $user)
    {
        $this->ensureStaff($user);
        [$from, $to] = $this->period();
        $oldestPending = Commission::where('user_id', $user->id)->pending()->min('earned_at');

        return view('admin.commissions.professional', [
            'professional' => $user,
            'rows' => $this->rowsFor($user, $from, $to),
            'totals' => Commissions::summary($from, $to, $user->id)->first(),
            'pendingAll' => round((float) Commission::where('user_id', $user->id)->pending()->sum('amount'), 2),
            'settleFrom' => $oldestPending ? Carbon::parse($oldestPending)->toDateString() : now()->toDateString(),
            'source' => PaymentSource::options(),
            'from' => $from,
            'to' => $to,
        ]);
    }

    public function settle(User $user)
    {
        $settlement = $this->settleFor($user, request()->all());

        return redirect()->route('commissions.settlement', $settlement)
            ->with('success', "Liquidación {$settlement->code} pagada: " . \App\Support\Money::format($settlement->total, app(Tenancy::class)->company()) . '.');
    }

    public function settlement(CommissionSettlement $settlement)
    {
        return view('admin.commissions.settlement', [
            'settlement' => $settlement->load(['user', 'payer', 'canceller', 'expense.account', 'expense.cashSession.caja', 'commissions.sale']),
        ]);
    }

    public function cancelSettlement(CommissionSettlement $settlement)
    {
        $reason = request()->validate(['cancel_reason' => 'required|string|max:255'], [], ['cancel_reason' => 'motivo'])['cancel_reason'];
        Commissions::cancelSettlement($settlement, $reason);

        return back()->with('success', "Liquidación {$settlement->code} anulada: el dinero volvió y sus comisiones quedan pendientes otra vez.");
    }

    /** Cada profesional ve solo lo suyo, sin permisos sobre las comisiones de los demás. */
    public function mine()
    {
        [$from, $to] = $this->period();
        $user = auth()->user();

        return view('admin.commissions.mine', [
            'rows' => $this->rowsFor($user, $from, $to),
            'totals' => Commissions::summary($from, $to, $user->id)->first(),
            'pendingAll' => round((float) Commission::where('user_id', $user->id)->pending()->sum('amount'), 2),
            'from' => $from,
            'to' => $to,
        ]);
    }

    // ---- Reglas ----

    public function rules()
    {
        $rules = CommissionRule::with(['user', 'service'])->get()
            ->sortBy([fn ($a, $b) => $b->active <=> $a->active, fn ($a, $b) => $a->priority <=> $b->priority, fn ($a, $b) => $a->id <=> $b->id])
            ->values();

        return view('admin.commissions.rules', [
            'rules' => $rules,
            'professionals' => Staff::professionals(app(Tenancy::class)->company()),
            'services' => Service::where('active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function storeRule()
    {
        CommissionRule::create($this->validateRule(request()->all()));

        return back()->with('success', 'Regla creada. Se aplica a lo que se cobre de ahora en adelante.');
    }

    public function updateRule(CommissionRule $rule)
    {
        $rule->update($this->validateRule(request()->all() + ['active' => request()->boolean('active')], $rule));

        return back()->with('success', 'Regla actualizada. Las comisiones ya devengadas no cambian.');
    }

    public function destroyRule(CommissionRule $rule)
    {
        $rule->delete();

        return back()->with('success', 'Regla eliminada. Las comisiones ya devengadas no cambian.');
    }

    // ---- Compartido con la API ----

    /** @return array{0: Carbon, 1: Carbon} por defecto, el mes en curso (el ciclo de pago habitual) */
    protected function period(): array
    {
        $from = request('from') ? Carbon::parse(request('from'))->startOfDay() : now()->startOfMonth();
        $to = request('to') ? Carbon::parse(request('to'))->endOfDay() : now()->endOfDay();

        return $from->lte($to) ? [$from, $to] : [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
    }

    protected function rowsFor(User $user, Carbon $from, Carbon $to)
    {
        return Commission::with(['sale', 'settlement'])
            ->where('user_id', $user->id)
            ->whereBetween('earned_at', [$from, $to])
            ->latest('earned_at')->latest('id')->get();
    }

    /** El profesional tiene que ser de esta veterinaria (o tener comisiones en ella). */
    protected function ensureStaff(User $user): void
    {
        abort_unless(Staff::belongsTo($user->id, app(Tenancy::class)->company())
            || Commission::where('user_id', $user->id)->exists(), 404);
    }

    protected function settleFor(User $user, array $input): CommissionSettlement
    {
        $this->ensureStaff($user);
        $validated = validator($input, [
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['period_end.before_or_equal' => 'El período no puede terminar en el futuro.'], [
            'period_start' => 'inicio del período', 'period_end' => 'fin del período',
        ])->validate();

        return Commissions::settle($user, $validated['period_start'], $validated['period_end'], $validated['notes'] ?? null,
            PaymentSource::validate($input));
    }

    /** @return array<string, mixed> */
    protected function validateRule(array $input, ?CommissionRule $rule = null): array
    {
        $company = app(Tenancy::class)->company();
        $validated = validator($input, [
            'user_id' => ['nullable', 'integer'],
            'applies_to' => ['required', Rule::in(array_keys(CommissionRule::APPLIES_TO))],
            'service_id' => ['nullable', 'required_if:applies_to,servicio', Rule::exists('services', 'id')->where('company_id', $company?->id)],
            'type' => ['required', Rule::in(array_keys(CommissionRule::TYPES))],
            'value' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'service_id.required_if' => 'Elige el servicio.',
        ], ['applies_to' => 'sobre qué', 'value' => 'valor', 'type' => 'tipo'])->validate();

        if (($validated['type'] ?? null) === 'porcentaje' && (float) $validated['value'] > 100) {
            throw ValidationException::withMessages(['value' => 'El porcentaje no puede ser mayor a 100.']);
        }

        $userId = ! empty($validated['user_id']) ? (int) $validated['user_id'] : null;
        if ($userId && ! Staff::belongsTo($userId, $company)) {
            throw ValidationException::withMessages(['user_id' => 'Esa persona no es del equipo de esta veterinaria.']);
        }

        $data = [
            'user_id' => $userId,
            'applies_to' => $validated['applies_to'],
            'service_id' => $validated['applies_to'] === 'servicio' ? (int) $validated['service_id'] : null,
            'type' => $validated['type'],
            'value' => round((float) $validated['value'], 2),
            'active' => $rule && array_key_exists('active', $validated) ? (bool) $validated['active'] : ($rule?->active ?? true),
            'notes' => $validated['notes'] ?? null,
        ];

        // No dos reglas activas con la misma combinación: el resultado sería ambiguo.
        $duplicate = $data['active'] && CommissionRule::where('active', true)
            ->where('user_id', $data['user_id'])->where('applies_to', $data['applies_to'])->where('service_id', $data['service_id'])
            ->when($rule, fn ($q) => $q->whereKeyNot($rule->id))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['applies_to' => 'Ya hay una regla activa para esa persona y ese concepto: edítala en vez de crear otra.']);
        }

        return $data;
    }
}
