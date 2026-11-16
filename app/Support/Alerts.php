<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Company;
use App\Models\Consultation;
use App\Models\Deworming;
use App\Models\HospitalizationDose;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\User;
use App\Models\Vaccination;
use Illuminate\Support\Facades\Cache;

/**
 * «Requiere atención» de la campana (§14.1–14.3): lo pendiente se calcula en
 * vivo, así que no hay que marcarlo como leído — desaparece al resolverse.
 *
 * Cada alerta respeta el plan de la veterinaria y los permisos de quien mira.
 * Se cachea un minuto por persona para no repetir las consultas en cada página.
 */
class Alerts
{
    public const CACHE_SECONDS = 60;

    /** Atrasos más viejos que esto ya no son una alerta, son historia. */
    public const REVIEW_LOOKBACK_DAYS = 30;

    private const TONE_ORDER = ['danger' => 0, 'warning' => 1, 'info' => 2];

    /**
     * @return list<array{key: string, icon: string, tone: string, title: string, hint: ?string, count: int, url: string}>
     */
    public static function for(User $user, ?Company $company): array
    {
        if (! $company) {
            return [];
        }

        return Cache::remember(self::key($user, $company), self::CACHE_SECONDS, fn () => self::compute($user, $company));
    }

    public static function forget(User $user, Company $company): void
    {
        Cache::forget(self::key($user, $company));
    }

    protected static function key(User $user, Company $company): string
    {
        return "alerts:{$company->id}:{$user->id}";
    }

    protected static function compute(User $user, Company $company): array
    {
        $can = fn (string $module, string $permission) => $company->planAllows($module) && $user->hasPermissionInCompany($permission, $company);
        $today = now()->startOfDay();
        $alerts = [];

        $add = function (string $key, string $icon, string $tone, int $count, string $title, string $url, ?string $hint = null) use (&$alerts) {
            if ($count > 0) {
                $alerts[] = compact('key', 'icon', 'tone', 'title', 'hint', 'count', 'url');
            }
        };

        // ── Agenda (§14.2) ──────────────────────────────────────────────────
        if ($can('agenda', 'appointments.view')) {
            $add('waiting', 'bi-door-open', 'warning',
                Appointment::onDate(now())->where('status', 'waiting')
                    ->where(fn ($q) => $q->where('veterinarian_id', $user->id)->orWhereNull('veterinarian_id'))->count(),
                'Pacientes esperando atención', route('waiting-room.index'), 'Tuyos o sin profesional asignado');

            $add('next_mine', 'bi-clock', 'info',
                Appointment::where('veterinarian_id', $user->id)->whereIn('status', ['pending', 'confirmed'])
                    ->whereBetween('starts_at', [now(), now()->addHours(2)])->count(),
                'Tus citas en las próximas 2 horas', route('appointments.index'));

            if ($user->hasPermissionInCompany('appointments.edit', $company)) {
                $add('unconfirmed', 'bi-telephone', 'warning',
                    Appointment::where('status', 'pending')
                        ->whereBetween('starts_at', [now(), now()->addDay()->endOfDay()])->count(),
                    'Citas sin confirmar para hoy y mañana', route('appointments.index'), 'Llama o escribe al propietario');
            }
        }

        // ── Clínica (§14.1) ─────────────────────────────────────────────────
        if ($can('consultas', 'consultations.view')) {
            $add('reviews', 'bi-arrow-repeat', 'info',
                Consultation::reviewDue()->count(),
                'Revisiones pendientes sin cita', route('consultations.index', ['review' => 'due']),
                'Debían volver hasta hoy y no tienen cita agendada');
        }

        if ($can('hospitalizacion', 'hospitalizations.view')) {
            $add('doses', 'bi-capsule', 'danger',
                HospitalizationDose::where('status', 'pending')->where('scheduled_at', '<', now())
                    ->whereHas('treatment.hospitalization', fn ($q) => $q->where('status', 'active'))->count(),
                'Dosis atrasadas en hospitalización', route('hospitalizations.index'));
        }

        if ($can('vacunas', 'vaccinations.view')) {
            $add('vaccines', 'bi-shield-exclamation', 'warning',
                Vaccination::pendingDue()->where('next_due_at', '<', $today)->count()
                    + Deworming::pendingDue()->where('next_due_at', '<', $today)->count(),
                'Vacunas y desparasitaciones atrasadas', route('health.index', ['tab' => 'overdue']));
        }

        // ── Inventario (§14.3) ──────────────────────────────────────────────
        if ($can('inventario', 'products.view')) {
            $stockSum = '(select coalesce(sum(quantity), 0) from product_stocks where product_stocks.product_id = products.id)';
            $batches = fn () => ProductBatch::available()->whereNotNull('expires_at');
            $expiryDays = (int) config('vexi.expiry_alert_days');

            $add('out', 'bi-box-seam', 'danger',
                Product::where('active', true)->whereRaw("$stockSum <= 0")->count(),
                'Productos agotados', route('products.index', ['status' => 'out']));
            $add('expired', 'bi-calendar-x', 'danger',
                $batches()->where('expires_at', '<', $today)->count(),
                'Lotes vencidos con stock', route('expiry.index', ['tab' => 'expired']), 'Retíralos de la venta');
            $add('low', 'bi-graph-down-arrow', 'warning',
                Product::where('active', true)->lowStock()->whereRaw("$stockSum > 0")->count(),
                'Productos bajo el stock mínimo', route('products.index', ['status' => 'low']));
            $add('expiring', 'bi-hourglass-split', 'info',
                $batches()->whereBetween('expires_at', [$today, now()->addDays($expiryDays)->endOfDay()])->count(),
                "Lotes que vencen en {$expiryDays} días", route('expiry.index'));
        }

        usort($alerts, fn ($a, $b) => self::TONE_ORDER[$a['tone']] <=> self::TONE_ORDER[$b['tone']]);

        return $alerts;
    }
}
