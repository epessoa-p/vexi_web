<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\ReportController as WebReportController;
use App\Models\Branch;
use App\Support\ApiError;
use App\Support\Reports\ReportPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Reportes en la app (§17.13): las mismas pantallas y cifras que Reportes de
 * la web, con las mismas reglas. Resumen, Finanzas y Ventas piden
 * `reports.finance`; con solo `reports.view` se ven Clínica e Inventario, este
 * último sin valores en dinero.
 */
class ReportController extends WebReportController
{
    /** Períodos que ofrece la app (el rango a medida queda en la web). */
    private const APP_PRESETS = ['this_month', 'last_month', 'last_30', 'last_90', 'this_year', 'last_year'];

    /** Las pantallas de reportes que este usuario puede abrir, en orden. */
    public function available(): JsonResponse
    {
        return response()->json([
            'sections' => collect($this->sections())->map(fn (array $s, string $key) => [
                'key' => $key,
                'label' => $s['label'],
                'question' => $s['question'],
            ])->values(),
        ]);
    }

    /** Finanzas, Ventas, Clínica o Inventario. El Resumen sale de overview(). */
    public function show(Request $request, string $section): JsonResponse
    {
        if ($section === 'resumen') {
            return $this->overview($request);
        }
        if (! in_array($section, ['finanzas', 'ventas', 'clinica', 'inventario'], true)) {
            return ApiError::make(404, 'not_found', 'Ese reporte no existe.');
        }
        if (! isset($this->sections()[$section])) {
            return ApiError::make(403, 'report_forbidden', 'No tienes acceso a este reporte.');
        }

        $period = $this->appPeriod($request);
        $data = $this->dataFor($section, $period);

        $body = match ($section) {
            'finanzas' => $this->financeJson($data),
            'ventas' => $this->salesJson($data),
            'clinica' => $this->clinicJson($data),
            'inventario' => $this->inventoryJson($data),
        };

        return response()->json(['section' => $section] + $this->periodJson($period) + $body);
    }

    protected function appPeriod(Request $request): ReportPeriod
    {
        if (! in_array($request->query('preset'), self::APP_PRESETS, true)) {
            $request->query->set('preset', 'this_month');
        }
        $request->query->remove('group');

        return ReportPeriod::fromRequest($request);
    }

    /** @return array<string, mixed> el período, los períodos que se pueden elegir y las sucursales */
    protected function periodJson(ReportPeriod $period): array
    {
        $branches = Branch::where('active', true)->orderBy('name')->get(['id', 'name']);

        return [
            'period' => [
                'preset' => $period->preset,
                'label' => $period->label(),
                'from' => $period->from->toDateString(),
                'to' => $period->to->toDateString(),
                'previous_label' => $period->previousLabel,
                'previous_range' => $period->previousRangeLabel(),
                'branch_id' => $period->branchId,
            ],
            'presets' => collect(self::APP_PRESETS)->map(fn ($key) => ['key' => $key, 'label' => ReportPeriod::PRESETS[$key]])->values(),
            'branches' => $branches->count() > 1 ? $branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values() : [],
        ];
    }

    /** Filas de un ranking: etiqueta, valor, cantidad y proporción sobre el total. */
    protected static function rows(iterable|null $rows, int $n = 10): array
    {
        return collect($rows ?? [])->take($n)->map(fn ($r) => [
            'label' => $r['label'],
            'value' => $r['value'],
            'quantity' => $r['quantity'] ?? null,
            'share' => round($r['share'] ?? 0, 1),
        ])->values()->all();
    }

    protected static function series(array $chart, int $index = 0): array
    {
        return array_values($chart['series'][$index]['values'] ?? []);
    }

    protected function financeJson(array $f): array
    {
        return [
            'totals' => $f['totals'],
            'deltas' => $f['deltas'],
            'with_expenses' => $f['withExpenses'],
            'chart' => [
                'labels' => $f['chart']['labels'],
                'income' => self::series($f['chart']),
                'expenses' => $f['withExpenses'] ? self::series($f['chart'], 1) : null,
            ],
            'by_method' => self::rows($f['byMethod'], 8),
            'expenses_by_category' => $f['withExpenses'] ? self::rows($f['expensesByCategory']) : null,
            'receivable' => $f['receivable'],
            'receivable_overdue' => $f['receivableOverdue'],
            'debtors' => self::rows($f['debtors']),
            'payable' => $f['withPayables'] ? $f['payable'] : null,
            'creditors' => $f['withPayables'] ? self::rows($f['creditors']) : null,
        ];
    }

    protected function salesJson(array $s): array
    {
        return [
            'total' => $s['total'],
            'count' => $s['count'],
            'ticket' => $s['ticket'],
            'deltas' => $s['deltas'],
            'chart' => ['labels' => $s['chart']['labels'], 'values' => self::series($s['chart'])],
            'by_type' => self::rows($s['byType']),
            'services' => self::rows($s['services']),
            'products' => self::rows($s['products']),
            'categories' => self::rows($s['categories']),
            'users' => self::rows($s['users']),
            'by_branch' => count($s['branches']) > 1 ? self::rows($s['branches']) : [],
        ];
    }

    protected function clinicJson(array $c): array
    {
        return [
            'count' => $c['count'],
            'patients' => $c['patients'],
            'vaccines' => $c['withVaccines'] ? $c['vaccines'] : null,
            'deltas' => $c['deltas'],
            'chart' => ['labels' => $c['chart']['labels'], 'values' => self::series($c['chart'])],
            'veterinarians' => self::rows($c['veterinarians']),
            'diagnoses' => self::rows($c['diagnoses']),
            'species' => self::rows($c['species']),
            'vaccines_by_type' => $c['withVaccines'] ? self::rows($c['vaccinesByType']) : null,
            'hospital' => $c['withHospital'] ? [
                'admitted' => $c['hospital']['admitted'],
                'active' => $c['hospital']['active'],
                'discharged' => $c['hospital']['discharged'],
                'deceased' => $c['hospital']['deceased'],
                'average_days' => $c['hospital']['averageDays'],
            ] : null,
        ];
    }

    protected function inventoryJson(array $i): array
    {
        $today = now()->startOfDay();

        return [
            // Quien no ve dinero tampoco ve cuánto vale el inventario.
            'with_value' => $i['withValue'],
            'cost' => $i['cost'] ?? null,
            'sale' => $i['sale'] ?? null,
            'by_category' => $i['withValue'] ? self::rows($i['byCategory']) : null,
            'by_product' => $i['withValue'] ? self::rows($i['byProduct']) : null,
            'negative' => $i['negative'],
            'low_count' => $i['lowCount'],
            'low' => collect($i['low'])->take(30)->values(),
            'expired_count' => $i['expiredCount'],
            'expiring_count' => $i['expiringCount'],
            'expiring' => $i['expiring']->take(30)->map(fn ($b) => [
                'product' => $b->product?->label,
                'lot' => $b->lot,
                'branch' => $b->branch?->name,
                'quantity' => (float) $b->quantity,
                'expires_at' => $b->expires_at?->toDateString(),
                'expired' => $b->expires_at !== null && $b->expires_at->lt($today),
            ])->values(),
            'movements' => collect($i['movements'])->values(),
            'expiry_days' => $i['expiryDays'],
        ];
    }

    public function overview(Request $request): JsonResponse
    {
        if (! isset($this->sections()['resumen'])) {
            return ApiError::planModuleMissing(['pos']);
        }

        if (! in_array($request->query('preset'), self::APP_PRESETS, true)) {
            $request->query->set('preset', 'this_month');
        }
        $request->query->remove('group');

        $period = ReportPeriod::fromRequest($request);
        $data = $this->dataFor('resumen', $period);
        ['finance' => $finance, 'sales' => $sales, 'clinic' => $clinic] = $data;

        $branches = Branch::where('active', true)->orderBy('name')->get(['id', 'name']);
        $top = fn (Collection $rows, int $n = 5) => $rows->take($n)->map(fn ($r) => [
            'label' => $r['label'],
            'value' => $r['value'],
            'quantity' => $r['quantity'] ?? null,
            'share' => round($r['share'], 1),
        ])->values();

        return response()->json([
            'period' => [
                'preset' => $period->preset,
                'label' => $period->label(),
                'from' => $period->from->toDateString(),
                'to' => $period->to->toDateString(),
                'previous_label' => $period->previousLabel,
                'previous_range' => $period->previousRangeLabel(),
                'branch_id' => $period->branchId,
            ],
            'presets' => collect(self::APP_PRESETS)->map(fn ($key) => ['key' => $key, 'label' => ReportPeriod::PRESETS[$key]])->values(),
            'branches' => $branches->count() > 1 ? $branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values() : [],
            'insights' => array_map(fn ($i) => [
                'icon' => str_replace('bi-', '', $i['icon']),
                'text' => trim(html_entity_decode(strip_tags($i['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            ], $data['insights']),
            'totals' => $finance['totals'],
            'deltas' => $finance['deltas'],
            'with_expenses' => $finance['withExpenses'],
            'chart' => [
                'labels' => $finance['chart']['labels'],
                'income' => $finance['chart']['series'][0]['values'],
                'expenses' => $finance['withExpenses'] ? $finance['chart']['series'][1]['values'] : null,
            ],
            'sales' => [
                'total' => $sales['total'],
                'count' => $sales['count'],
                'ticket' => $sales['ticket'],
                'deltas' => $sales['deltas'],
                // Servicios y productos juntos: la proporción es sobre todo lo vendido.
                'top' => $top($sales['services']->concat($sales['products'])->sortByDesc('value')->values()
                    ->map(fn ($r) => ['share' => $sales['total'] > 0 ? $r['value'] / $sales['total'] * 100 : 0] + $r)),
            ],
            'clinic' => $clinic ? [
                'count' => $clinic['count'],
                'patients' => $clinic['patients'],
                'vaccines' => $clinic['vaccines'],
                'deltas' => $clinic['deltas'],
            ] : null,
            'by_method' => $top($finance['byMethod'], 6),
            'expenses_by_category' => $finance['withExpenses'] ? $top($finance['expensesByCategory']) : null,
            'receivable' => $finance['receivable'],
            'receivable_overdue' => $finance['receivableOverdue'],
            'payable' => $finance['withPayables'] ? $finance['payable'] : null,
        ]);
    }
}
