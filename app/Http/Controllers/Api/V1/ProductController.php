<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Support\ApiError;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Inventario en la app (§17.7): productos, stock, lotes, vencimientos y búsqueda por código de barras. */
class ProductController extends Controller
{
    private const STOCK_SUM = '(select coalesce(sum(quantity), 0) from product_stocks where product_stocks.product_id = products.id)';

    public function index(Request $request): JsonResponse
    {
        $page = Product::with('category')
            ->select('products.*')
            ->selectRaw(self::STOCK_SUM . ' as stock_total')
            ->where('active', true)
            ->search($request->query('q'))
            ->when($request->query('status') === 'low', fn ($q) => $q->lowStock()->whereRaw(self::STOCK_SUM . ' > 0'))
            ->when($request->query('status') === 'out', fn ($q) => $q->whereRaw(self::STOCK_SUM . ' <= 0'))
            ->orderBy('name')
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn (Product $p) => ApiPresenter::product($p, (float) $p->stock_total)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Lo que leyó la cámara: el producto activo con ese código de barras o
     * código interno, exacto. 404 `product_not_found` si no hay ninguno.
     */
    public function lookup(Request $request): JsonResponse
    {
        $code = trim((string) $request->query('code'));

        $product = $code === '' ? null : Product::where('active', true)
            ->where(fn ($q) => $q->where('barcode', $code)->orWhere('code', $code))
            ->orderByRaw('barcode = ? desc', [$code])
            ->first();

        if (! $product) {
            return ApiError::make(404, 'product_not_found', "No hay ningún producto con el código {$code}.");
        }

        return $this->show($product);
    }

    public function show(Product $product): JsonResponse
    {
        $product->load(['category', 'stocks.branch']);

        return response()->json(ApiPresenter::product($product) + [
            'description' => $product->description,
            'barcode' => $product->barcode,
            'by_branch' => $product->stocks->map(fn ($s) => ['branch_id' => $s->branch_id, 'branch' => $s->branch?->name, 'quantity' => (float) $s->quantity])->values(),
            'batches' => $product->batches()->available()->with('branch')->orderByRaw('expires_at is null')->orderBy('expires_at')->get()
                ->map(fn ($b) => ApiPresenter::batch($b->setRelation('product', null)) + ['branch_id' => $b->branch_id])->values(),
        ]);
    }

    /** Lotes vencidos con stock y los que vencen dentro de N días. */
    public function expiring(Request $request): JsonResponse
    {
        $days = max(1, min(365, (int) $request->query('days', config('vexi.expiry_alert_days'))));

        $batches = ProductBatch::available()->with(['product', 'branch'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays($days)->endOfDay())
            ->orderBy('expires_at')
            ->get();

        return response()->json([
            'days' => $days,
            'expired' => $batches->filter(fn ($b) => $b->expires_at->lt(now()->startOfDay()))->map(fn ($b) => ApiPresenter::batch($b))->values(),
            'expiring' => $batches->filter(fn ($b) => $b->expires_at->gte(now()->startOfDay()))->map(fn ($b) => ApiPresenter::batch($b))->values(),
        ]);
    }
}
