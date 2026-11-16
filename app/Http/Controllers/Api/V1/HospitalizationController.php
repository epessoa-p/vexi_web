<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\HospitalizationController as WebHospitalizationController;
use App\Models\Consultation;
use App\Models\Hospitalization;
use App\Models\HospitalizationDose;
use App\Models\HospitalizationRecord;
use App\Models\HospitalizationTreatment;
use App\Models\Pet;
use App\Models\PrescriptionItem;
use App\Support\ApiPresenter;
use App\Support\Staff;
use App\Support\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hospitalización en la app (§17.6): internados, ingreso, tratamientos,
 * evolución, tomas, cambio de espacio y alta. Las acciones usan exactamente
 * la lógica de la web (stock, cargos, estado, espacios ocupados).
 */
class HospitalizationController extends WebHospitalizationController
{
    /** Internados ahora; con `pet_id`, todas las internaciones de esa mascota. */
    public function active(Request $request): JsonResponse
    {
        $petId = $request->integer('pet_id') ?: null;

        $stays = Hospitalization::with(['pet.species', 'pet.breed', 'pet.client', 'kennel', 'veterinarian'])
            ->withCount(['doses as overdue_doses' => fn ($q) => $q->where('hospitalization_doses.status', 'pending')->where('scheduled_at', '<', now())])
            ->when($petId, fn ($q) => $q->where('pet_id', $petId)->orderByDesc('admitted_at'))
            ->when(! $petId, fn ($q) => $q->where('status', 'active')
                ->orderByRaw("case when hospitalizations.condition = 'critical' then 0 when hospitalizations.condition = 'observation' then 1 else 2 end")
                ->orderBy('admitted_at'))
            ->get();

        return response()->json([
            'data' => $stays->map(fn ($h) => ApiPresenter::hospitalization($h) + ['overdue_doses' => (int) $h->overdue_doses])->values(),
        ]);
    }

    /**
     * Lo que necesitan los formularios: estados clínicos, espacios libres,
     * profesionales, vías y productos. Con `pet_id` avisa si ya está internado;
     * con `consultation_id` propone motivo y diagnóstico; con
     * `hospitalization_id` incluye el espacio que ya ocupa.
     */
    public function options(Request $request): JsonResponse
    {
        $current = $request->integer('hospitalization_id') ? Hospitalization::find($request->integer('hospitalization_id')) : null;
        $consultation = $request->integer('consultation_id')
            ? Consultation::with('diagnoses')->find($request->integer('consultation_id'))
            : null;
        $petId = $request->integer('pet_id') ?: $consultation?->pet_id;

        return response()->json([
            'conditions' => collect(Hospitalization::CONDITIONS)->map(fn ($meta, $key) => ['key' => $key, 'label' => $meta[0], 'color' => $meta[1]])->values(),
            'kennels' => $this->freeKennels($current?->kennel_id)->map(fn ($k) => ['id' => $k->id, 'name' => $k->name])->values(),
            'professionals' => Staff::professionals(app(Tenancy::class)->company())->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'routes' => collect(PrescriptionItem::ROUTES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'products' => $this->inventoryProducts()->map(fn ($p) => ['id' => $p->id, 'name' => $p->label])->values(),
            'active_hospitalization_id' => $petId ? Hospitalization::where('pet_id', $petId)->where('status', 'active')->value('id') : null,
            'suggested' => $consultation ? [
                'reason' => $consultation->reason,
                'admission_diagnosis' => $consultation->primary_diagnosis?->description,
            ] : null,
        ]);
    }

    /** Ingreso. Sin fecha, entra ahora; el propietario sale de la mascota. */
    public function admit(Request $request): JsonResponse
    {
        $request->mergeIfMissing([
            'admitted_at' => now()->format('Y-m-d H:i:s'),
            'client_id' => Pet::whereKey($request->input('pet_id'))->value('client_id'),
        ]);

        $hospitalization = $this->admitPatient();

        return $this->detail($hospitalization)->setStatusCode(201);
    }

    public function detail(Hospitalization $hospitalization): JsonResponse
    {
        $hospitalization->load(['pet.species', 'pet.breed', 'pet.client', 'kennel', 'veterinarian', 'discharger', 'consultation', 'treatments.product']);

        $doses = HospitalizationDose::with(['treatment', 'doneBy'])
            ->whereIn('hospitalization_treatment_id', $hospitalization->treatments->pluck('id'))
            ->where(fn ($q) => $q->where('status', 'pending')->where('scheduled_at', '<', now()->addHours(12))
                ->orWhere('done_at', '>=', now()->subHours(24)))
            ->orderBy('scheduled_at')
            ->get();

        $active = $hospitalization->isActive();
        $worked = $hospitalization->records()->exists()
            || $hospitalization->doses()->where('hospitalization_doses.status', 'given')->exists();

        return response()->json(ApiPresenter::hospitalization($hospitalization) + [
            'kennel_id' => $hospitalization->kennel_id,
            'consultation_id' => $hospitalization->consultation_id,
            'admission_diagnosis' => $hospitalization->admission_diagnosis,
            'notes' => $hospitalization->notes,
            'final_diagnosis' => $hospitalization->final_diagnosis,
            'home_treatment' => $hospitalization->home_treatment,
            'discharge_instructions' => $hospitalization->discharge_instructions,
            'summary' => $hospitalization->summary,
            'discharged_by' => $hospitalization->discharger?->name,
            'cancel_reason' => $hospitalization->cancel_reason,
            // Qué se puede hacer ahora; los permisos los decide el rol en la app y el servidor revalida.
            'actions' => $active ? array_values(array_filter(['record', 'kennel', 'treat', 'discharge', $worked ? null : 'cancel'])) : [],
            'treatments' => $hospitalization->treatments->map(fn ($t) => [
                'id' => $t->id,
                'medication' => $t->medication,
                'dose' => $t->dose,
                'route' => $t->route_label,
                'frequency_hours' => $t->frequency_hours,
                'starts_at' => ApiPresenter::dt($t->starts_at),
                'ends_at' => ApiPresenter::dt($t->ends_at),
                'instructions' => $t->instructions,
                'product' => $t->product?->label,
                'active' => $t->stopped_at === null,
                'stopped_at' => ApiPresenter::dt($t->stopped_at),
            ])->values(),
            'doses' => $doses->map(fn ($d) => ApiPresenter::dose($d))->values(),
            'records' => $hospitalization->records()->with('recorder')->latest('recorded_at')->limit(30)->get()->map(fn (HospitalizationRecord $r) => [
                'id' => $r->id,
                'type' => $r->type,
                'type_label' => HospitalizationRecord::TYPES[$r->type][0] ?? $r->type,
                'recorded_at' => ApiPresenter::dt($r->recorded_at),
                'notes' => $r->notes,
                'temperature' => $r->temperature !== null ? (float) $r->temperature : null,
                'heart_rate' => $r->heart_rate,
                'respiratory_rate' => $r->respiratory_rate,
                'weight' => $r->weight !== null ? (float) $r->weight : null,
                'condition' => $r->condition ? (Hospitalization::CONDITIONS[$r->condition][0] ?? $r->condition) : null,
                'recorded_by' => $r->recorder?->name,
            ])->values(),
            'record_types' => collect(HospitalizationRecord::TYPES)->map(fn ($meta, $key) => ['key' => $key, 'label' => $meta[0]])->values(),
        ]);
    }

    public function give(HospitalizationDose $dose): JsonResponse
    {
        parent::giveDose($dose);

        return response()->json(ApiPresenter::dose($dose->fresh(['treatment', 'doneBy'])));
    }

    public function skip(HospitalizationDose $dose): JsonResponse
    {
        parent::skipDose($dose);

        return response()->json(ApiPresenter::dose($dose->fresh(['treatment', 'doneBy'])));
    }

    /**
     * Evolución, cuidados o signos vitales; con `condition` cambia el estado
     * clínico. Sin fecha, la del servidor: un teléfono con el reloj adelantado
     * no debe dejar el registro «en el futuro».
     */
    public function record(Request $request, Hospitalization $hospitalization): JsonResponse
    {
        $request->mergeIfMissing(['recorded_at' => now()->format('Y-m-d H:i:s')]);

        parent::storeRecord($hospitalization);

        return $this->detail($hospitalization->fresh());
    }

    /** Mueve a otro espacio libre; `kennel_id` vacío lo deja sin espacio asignado. */
    public function relocate(Hospitalization $hospitalization): JsonResponse
    {
        parent::moveKennel($hospitalization);

        return $this->detail($hospitalization->fresh());
    }

    /** Indica un tratamiento y programa sus tomas. Sin inicio, empieza ahora. */
    public function treat(Request $request, Hospitalization $hospitalization): JsonResponse
    {
        $request->mergeIfMissing(['starts_at' => now()->format('Y-m-d H:i:s')]);

        parent::storeTreatment($hospitalization);

        return $this->detail($hospitalization->fresh())->setStatusCode(201);
    }

    /** Suspende el tratamiento: sus tomas pendientes quedan anuladas. */
    public function stop(Hospitalization $hospitalization, HospitalizationTreatment $treatment): JsonResponse
    {
        parent::stopTreatment($hospitalization, $treatment);

        return $this->detail($hospitalization->fresh());
    }

    /** Alta médica o fallecimiento. Sin fecha, ahora. */
    public function release(Request $request, Hospitalization $hospitalization): JsonResponse
    {
        $request->mergeIfMissing(['discharged_at' => now()->format('Y-m-d H:i:s')]);

        parent::discharge($hospitalization);

        return $this->detail($hospitalization->fresh());
    }

    /** Anula un ingreso hecho por error (sin registros ni tomas aplicadas). */
    public function annul(Hospitalization $hospitalization): JsonResponse
    {
        parent::cancel($hospitalization);

        return $this->detail($hospitalization->fresh());
    }
}
