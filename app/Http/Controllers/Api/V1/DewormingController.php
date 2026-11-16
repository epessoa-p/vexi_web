<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\DewormingController as WebDewormingController;
use App\Models\Deworming;
use App\Models\Pet;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Desparasitaciones en la app (§17.5). Hereda de la web la validación, la
 * próxima fecha por defecto y el descuento del inventario.
 */
class DewormingController extends WebDewormingController
{
    /** Tipos con su intervalo, profesionales y productos para sugerir. */
    public function options(Pet $pet): JsonResponse
    {
        $data = $this->formData($pet);

        return response()->json([
            'types' => collect(Deworming::TYPES)->map(fn ($label, $key) => [
                'key' => $key,
                'label' => $label,
                'interval_days' => Deworming::defaultIntervalDays($key),
            ])->values(),
            'professionals' => $data['professionals']->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'product_suggestions' => $data['productSuggestions']->filter()->values(),
            'inventory_products' => $data['inventoryProducts']->map(fn ($p) => ['id' => $p->id, 'name' => $p->label])->values(),
            'last_weight' => $pet->weight !== null ? (float) $pet->weight : null,
        ]);
    }

    public function storeForPet(Request $request, Pet $pet): JsonResponse
    {
        $data = $this->validateDeworming($pet);
        // Sin profesional elegido, la aplicó quien la registra (como las vacunas en la app).
        $data['veterinarian_id'] ??= $request->user()->id;

        $deworming = $this->createDeworming($pet, $data);

        return response()->json(ApiPresenter::deworming($deworming->fresh('veterinarian')), 201);
    }

    /** Corrige el registro. No vuelve a tocar el stock. */
    public function change(Deworming $deworming): JsonResponse
    {
        $deworming->update($this->validateDeworming($deworming->pet));

        return response()->json(ApiPresenter::deworming($deworming->fresh('veterinarian')));
    }

    public function remove(Deworming $deworming): JsonResponse
    {
        $this->deleteDeworming($deworming);

        return response()->json(['deleted' => true]);
    }
}
