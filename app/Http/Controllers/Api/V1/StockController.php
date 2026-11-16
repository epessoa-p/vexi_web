<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\StockMovementController as WebStockMovementController;
use App\Models\Product;
use App\Models\StockMovement;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;

/**
 * Movimientos de stock desde la app (§17.7): conteo físico, entradas y
 * salidas con la misma validación de la web, y el kardex del producto.
 * Las transferencias entre sucursales quedan en la web.
 */
class StockController extends WebStockMovementController
{
    /** Operaciones que ofrece la app. */
    private const APP_OPERATIONS = ['adjustment', 'in', 'out'];

    /** Sucursales y motivos para el formulario. */
    public function options(): JsonResponse
    {
        $reasons = fn (array $keys) => collect($keys)->map(fn ($key) => ['key' => $key, 'label' => StockMovement::REASONS[$key] ?? $key])->values();

        return response()->json([
            'operations' => collect(self::APP_OPERATIONS)->map(fn ($key) => ['key' => $key, 'label' => self::OPERATIONS[$key]])->values(),
            'branches' => $this->branches()->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
            'in_reasons' => $reasons(StockMovement::MANUAL_IN_REASONS),
            'out_reasons' => $reasons(StockMovement::MANUAL_OUT_REASONS),
        ]);
    }

    /** Registra el movimiento y devuelve el producto con su stock actualizado. */
    public function register(ProductController $products): JsonResponse
    {
        request()->validate(['operation' => ['required', 'in:' . implode(',', self::APP_OPERATIONS)]], [
            'operation.in' => 'Las transferencias entre sucursales se hacen desde la web.',
        ]);

        [$product] = $this->registerMovement();

        return $products->show($product->fresh())->setStatusCode(201);
    }

    /** Kardex: movimientos del producto, del más reciente al más antiguo. */
    public function movements(Product $product): JsonResponse
    {
        $page = StockMovement::with(['branch', 'batch', 'user'])
            ->where('product_id', $product->id)
            ->latest('id')
            ->paginate(30);

        return response()->json([
            'data' => collect($page->items())->map(fn (StockMovement $m) => [
                'id' => $m->id,
                'created_at' => ApiPresenter::dt($m->created_at),
                'type' => $m->type,
                'type_badge' => ['label' => $m->type_label, 'color' => $m->type_color],
                'reason' => $m->reason_label,
                'quantity' => (float) $m->quantity,
                'balance_after' => $m->balance_after !== null ? (float) $m->balance_after : null,
                'branch' => $m->branch?->name,
                'lot' => $m->batch?->lot,
                'notes' => $m->notes,
                'user' => $m->user?->name,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
