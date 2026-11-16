<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\VaccinationController as WebVaccinationController;
use App\Models\Deworming;
use App\Models\Pet;
use App\Models\Vaccination;
use App\Models\Vaccine;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Vacunas en la app (§17.5). Hereda de la web la validación (especie,
 * protocolo, próxima dosis) y el descuento del inventario: una sola regla.
 */
class VaccinationController extends WebVaccinationController
{
    /** Atrasadas o próximas, vacunas y desparasitaciones juntas. */
    public function due(Request $request): JsonResponse
    {
        $tab = $request->query('tab') === 'upcoming' ? 'upcoming' : 'overdue';
        $days = max(1, min(180, (int) $request->query('days', config('vexi.health_alert_days'))));
        $today = now()->startOfDay();

        $window = fn ($q) => $tab === 'overdue'
            ? $q->where('next_due_at', '<', $today)
            : $q->whereBetween('next_due_at', [$today, $today->copy()->addDays($days)->endOfDay()]);

        $row = fn (array $base, Pet $pet) => $base + [
            'days' => (int) $today->diffInDays($base['next_due_at'] ? \Carbon\Carbon::parse($base['next_due_at']) : $today, false),
            'pet' => ApiPresenter::pet($pet),
        ];

        $items = $window(Vaccination::pendingDue())->with(['pet.client', 'pet.species', 'pet.breed', 'vaccine'])->get()
            ->map(fn ($v) => $row(ApiPresenter::vaccination($v, true), $v->pet))
            ->concat($window(Deworming::pendingDue())->with(['pet.client', 'pet.species', 'pet.breed'])->get()
                ->map(fn ($d) => $row(ApiPresenter::deworming($d, true), $d->pet)))
            ->sortBy('next_due_at')->values();

        return response()->json(['tab' => $tab, 'days' => $days, 'data' => $items]);
    }

    /**
     * Vacunas que se le pueden aplicar a la mascota y la dosis que toca. Con
     * `vaccination_id` (al editar) incluye su vacuna aunque ya no corresponda.
     */
    public function options(Request $request, Pet $pet): JsonResponse
    {
        $editing = $request->query('vaccination_id')
            ? Vaccination::where('pet_id', $pet->id)->find($request->query('vaccination_id'))
            : null;
        $data = $this->formData($pet, $editing);

        return response()->json([
            'vaccines' => $data['vaccines']->map(fn (Vaccine $v) => [
                'id' => $v->id,
                'name' => $v->name,
                'protocol' => $v->protocol_label,
                'suggested_dose' => ($data['lastDoses'][$v->id] ?? 0) + 1,
            ])->values(),
            'professionals' => $data['professionals']->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
        ]);
    }

    public function storeForPet(Request $request, Pet $pet): JsonResponse
    {
        $data = $this->validateVaccination($pet);

        $vaccination = DB::transaction(function () use ($pet, $data, $request) {
            $vaccination = Vaccination::create($data + [
                'pet_id' => $pet->id,
                'veterinarian_id' => $data['veterinarian_id'] ?? $request->user()->id,
                'created_by' => $request->user()->id,
            ]);
            $this->discountStock($vaccination);

            return $vaccination;
        });

        return response()->json(ApiPresenter::vaccination($vaccination->fresh(['vaccine', 'veterinarian'])), 201);
    }

    /** Corrige una aplicación. No vuelve a tocar el stock: la dosis ya salió. */
    public function change(Vaccination $vaccination): JsonResponse
    {
        $vaccination->update($this->validateVaccination($vaccination->pet, $vaccination));

        return response()->json(ApiPresenter::vaccination($vaccination->fresh(['vaccine', 'veterinarian'])));
    }

    public function remove(Vaccination $vaccination): JsonResponse
    {
        $this->deleteVaccination($vaccination);

        return response()->json(['deleted' => true]);
    }
}
