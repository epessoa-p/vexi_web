<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Consultation;
use App\Models\Deworming;
use App\Models\Hospitalization;
use App\Models\Pet;
use App\Models\Vaccination;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pacientes en la app (§17.3): búsqueda, ficha, propietario y expediente. */
class PetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $page = Pet::with(['species', 'breed', 'client'])
            ->search($request->query('q'))
            ->when(! $request->boolean('all'), fn ($q) => $q->where('status', 'active'))
            ->orderBy('name')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn ($p) => ApiPresenter::pet($p)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, Pet $pet): JsonResponse
    {
        $pet->load(['species', 'breed', 'client']);
        $user = $request->user();
        $company = $request->attributes->get('tenant_company');
        $can = fn (string $module, string $permission) => $company->planAllows($module) && $user->hasPermissionInCompany($permission, $company);

        return response()->json(ApiPresenter::petDetail($pet) + [
            'weights' => $pet->weights()->latest('recorded_at')->limit(12)->get()
                ->map(fn ($w) => ['weight' => (float) $w->weight, 'recorded_at' => ApiPresenter::date($w->recorded_at)])->values(),
            'upcoming_appointments' => $can('agenda', 'appointments.view')
                ? $pet->appointments()->with(['veterinarian', 'service'])->where('starts_at', '>=', now()->startOfDay())
                    ->whereNotIn('status', ['cancelled', 'no_show', 'attended'])->orderBy('starts_at')->limit(5)->get()
                    ->map(fn ($a) => ApiPresenter::appointment($a->setRelation('pet', null)))->values()
                : null,
            'recent_consultations' => $can('consultas', 'consultations.view')
                ? $pet->consultations()->with(['veterinarian', 'diagnoses'])->latest('started_at')->limit(5)->get()
                    ->map(fn ($c) => ApiPresenter::consultation($c))->values()
                : null,
            'health' => $can('vacunas', 'vaccinations.view') ? $this->health($pet) : null,
            'active_hospitalization_id' => $can('hospitalizacion', 'hospitalizations.view')
                ? Hospitalization::where('pet_id', $pet->id)->where('status', 'active')->value('id')
                : null,
        ]);
    }

    /**
     * Vacunas y desparasitaciones de la ficha. Las que siguen pendientes (la
     * última de cada vacuna o tipo) traen el recordatorio por WhatsApp.
     *
     * @return array<string, mixed>
     */
    protected function health(Pet $pet): array
    {
        $pendingVaccines = Vaccination::pendingDue()->where('vaccinations.pet_id', $pet->id)->pluck('vaccinations.id')->flip();
        $pendingDewormings = Deworming::pendingDue()->where('dewormings.pet_id', $pet->id)->pluck('dewormings.id')->flip();

        return [
            'vaccinations' => $pet->vaccinations()->with(['vaccine', 'veterinarian', 'pet.client'])->latest('applied_at')->get()
                ->map(fn ($v) => ApiPresenter::vaccination($v, $pendingVaccines->has($v->id)) + ['pending' => $pendingVaccines->has($v->id)])->values(),
            'dewormings' => $pet->dewormings()->with(['veterinarian', 'pet.client'])->latest('applied_at')->get()
                ->map(fn ($d) => ApiPresenter::deworming($d, $pendingDewormings->has($d->id)) + ['pending' => $pendingDewormings->has($d->id)])->values(),
        ];
    }

    /** Historial médico: todas las consultas, de la más reciente a la más antigua. */
    public function consultations(Pet $pet): JsonResponse
    {
        $page = $pet->consultations()->with(['veterinarian', 'diagnoses'])->latest('started_at')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn ($c) => ApiPresenter::consultation($c)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function consultation(Request $request, Consultation $consultation): JsonResponse
    {
        if (LabController::visible($request)) {
            $consultation->load(['labRequests.studyType', 'labRequests.requester', 'labRequests.results']);
        }
        $consultation->load(['pet.species', 'pet.breed', 'veterinarian', 'diagnoses', 'prescriptionItems', 'procedures.performer', 'supplies.product', 'followups.recorder']);

        return response()->json(ApiPresenter::consultationDetail($consultation));
    }
}
