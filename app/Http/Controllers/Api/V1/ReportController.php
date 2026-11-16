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
 * Resumen para el dueño en la app (§17.13): las mismas cifras que
 * Reportes › Resumen de la web (ingresos, utilidad, ventas, consultas,
 * comparación con el período anterior y la lectura en lenguaje claro).
 */
class ReportController extends WebReportController
{
    /** Períodos que ofrece la app (el rango a medida queda en la web). */
    private const APP_PRESETS = ['this_month', 'last_month', 'last_30', 'last_90', 'this_year', 'last_year'];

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
