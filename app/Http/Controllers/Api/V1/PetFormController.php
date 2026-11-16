<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\PetController as WebPetController;
use App\Models\Pet;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Alta y edición de mascotas desde la app (recepción), con foto de la
 * cámara. Hereda de la web la validación y el historial de peso.
 */
class PetFormController extends WebPetController
{
    private const FIELDS = [
        'client_id', 'species_id', 'breed_id', 'name', 'sex', 'sterilized', 'birth_date', 'weight',
        'color', 'size', 'microchip', 'identification', 'status', 'notes',
    ];

    /** Especies con sus razas y las listas del formulario. */
    public function options(): JsonResponse
    {
        $pairs = fn (array $list) => collect($list)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values();

        return response()->json([
            'species' => $this->formData()['species']->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'breeds' => $s->breeds->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
            ])->values(),
            'sexes' => $pairs(Pet::SEXES),
            'sizes' => $pairs(Pet::SIZES),
            'statuses' => $pairs(Pet::STATUSES),
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $request->mergeIfMissing(['status' => 'active']);
        $pet = $this->createPet($this->validatePet());

        return response()->json($this->present($pet), 201);
    }

    /** Los campos que la app no manda conservan su valor (como en consultas). */
    public function modify(Request $request, Pet $pet): JsonResponse
    {
        $current = [
            ...$pet->only(self::FIELDS),
            'birth_date' => $pet->birth_date?->toDateString(),
            'sterilized' => (bool) $pet->sterilized,
        ];
        $request->merge(collect($current)->reject(fn ($v, $key) => $request->exists($key))->all());

        $this->updatePet($pet, $this->validatePet($pet));

        return response()->json($this->present($pet->fresh()));
    }

    /** Foto desde la cámara o la galería (multipart, campo `photo`). */
    public function photo(Request $request, Pet $pet): JsonResponse
    {
        $request->validate(['photo' => 'required|image|max:4096'], [], ['photo' => 'fotografía']);

        $this->deletePhoto($pet->photo);
        $pet->update(['photo' => $this->storePhoto($request->file('photo'))]);

        return response()->json($this->present($pet));
    }

    public function removePhoto(Pet $pet): JsonResponse
    {
        $this->deletePhoto($pet->photo);
        $pet->update(['photo' => null]);

        return response()->json($this->present($pet));
    }

    /** @return array<string, mixed> */
    protected function present(Pet $pet): array
    {
        return ApiPresenter::petDetail($pet->load(['species', 'breed', 'client']));
    }
}
