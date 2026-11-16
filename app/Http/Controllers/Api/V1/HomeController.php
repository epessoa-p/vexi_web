<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Hospitalization;
use App\Models\Sale;
use App\Models\UserNotification;
use App\Support\Alerts;
use App\Support\ApiPresenter;
use App\Support\Reports\ReportData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Inicio de la app (§17.1): resumen del día, próximas citas, alertas y novedades. */
class HomeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = $request->attributes->get('tenant_company');
        $can = fn (string $module, string $permission) => $company->planAllows($module) && $user->hasPermissionInCompany($permission, $company);

        $today = null;
        if ($can('agenda', 'appointments.view')) {
            $appointments = Appointment::with(['pet.species', 'pet.breed', 'veterinarian', 'service'])->onDate(now())->orderBy('starts_at')->get();
            $today = [
                'total' => $appointments->whereNotIn('status', ['cancelled', 'no_show'])->count(),
                'pending' => $appointments->where('status', 'pending')->count(),
                'waiting' => $appointments->where('status', 'waiting')->count(),
                'in_progress' => $appointments->where('status', 'in_progress')->count(),
                'attended' => $appointments->where('status', 'attended')->count(),
                'next' => $appointments
                    ->whereIn('status', ['pending', 'confirmed', 'waiting'])
                    ->filter(fn (Appointment $a) => $a->status === 'waiting' || $a->starts_at->gte(now()->subMinutes(30)))
                    ->take(8)->map(fn ($a) => ApiPresenter::appointment($a))->values(),
            ];
        }

        return response()->json([
            'date' => now()->toDateString(),
            'greeting' => $this->greeting(),
            'today' => $today,
            'hospitalized' => $can('hospitalizacion', 'hospitalizations.view') ? Hospitalization::where('status', 'active')->count() : null,
            'finance' => $can('pos', 'reports.finance') ? $this->finance($company) : null,
            'alerts' => array_map([ApiPresenter::class, 'alert'], Alerts::for($user, $company)),
            'unread_notifications' => UserNotification::for($user)->unread()->count(),
        ]);
    }

    /**
     * Indicadores económicos para el dueño (§1.2), con el criterio de caja de
     * los reportes: lo cobrado menos lo devuelto. El mes va contra los mismos
     * días del mes anterior.
     */
    protected function finance($company): array
    {
        $month = ReportData::income(now()->startOfMonth(), now()->endOfDay());
        $previous = ReportData::income(now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfDay());
        $receivable = Sale::receivable();

        return [
            'today' => ReportData::income(now()->startOfDay(), now()->endOfDay()),
            'sales_today' => Sale::where('status', 'completed')->whereBetween('created_at', [now()->startOfDay(), now()->endOfDay()])->count(),
            'month' => $month,
            'month_delta' => ReportData::delta($month, $previous),
            'receivable' => round((float) (clone $receivable)->sum('balance'), 2),
            'receivable_overdue' => round((float) (clone $receivable)->whereNotNull('due_date')->where('due_date', '<', now()->startOfDay())->sum('balance'), 2),
            'report' => (bool) $company->planAllows('estadisticas'),
        ];
    }

    protected function greeting(): string
    {
        return match (true) {
            now()->hour < 12 => 'Buenos días',
            now()->hour < 19 => 'Buenas tardes',
            default => 'Buenas noches',
        };
    }
}
