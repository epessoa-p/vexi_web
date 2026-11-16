<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\ConsultationController as WebConsultationController;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\ConsultationDiagnosis;
use App\Models\ConsultationFollowup;
use App\Models\PrescriptionItem;
use App\Models\Product;
use App\Support\ApiError;
use App\Support\ApiPresenter;
use App\Support\Staff;
use App\Support\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Consultas desde la app (§17.4): abrir, registrar evaluación, signos,
 * diagnósticos y receta, finalizar y agregar seguimientos.
 *
 * Hereda de la web la validación y el cierre (peso al historial, insumos al
 * inventario, cita atendida), así la regla es una sola.
 */
class ConsultationController extends WebConsultationController
{
    /** Filas hijas que la web reescribe al guardar. Lo que la app no envía se conserva. */
    private const ROWS = [
        'diagnoses' => ['diagnoses', ['type', 'code', 'description', 'notes']],
        'prescription' => ['prescriptionItems', ['medication', 'presentation', 'dose', 'route', 'frequency', 'duration', 'quantity', 'instructions', 'product_id']],
        'procedures' => ['procedures', ['name', 'description', 'materials', 'medications', 'performed_by', 'cost']],
        'supplies' => ['supplies', ['product_id', 'quantity', 'notes']],
    ];

    /** Catálogos para armar el formulario en el teléfono. */
    public function options(Request $request): JsonResponse
    {
        $pairs = fn (array $items) => collect($items)->map(fn ($label, $key) => ['key' => (string) $key, 'label' => is_array($label) ? $label[0] : $label])->values();
        $company = $request->attributes->get('tenant_company');

        return response()->json([
            'hydration' => $pairs(Consultation::HYDRATION),
            'mucous_membranes' => $pairs(Consultation::MUCOUS_MEMBRANES),
            'body_condition' => $pairs(Consultation::BODY_CONDITION),
            'diagnosis_types' => $pairs(ConsultationDiagnosis::TYPES),
            'routes' => $pairs(PrescriptionItem::ROUTES),
            'treatment_statuses' => $pairs(ConsultationFollowup::TREATMENT_STATUSES),
            'professionals' => Staff::professionals($company)->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            // Sugerencias con lo que la veterinaria ya escribió antes.
            'diagnosis_suggestions' => ConsultationDiagnosis::query()->distinct()->orderBy('description')->limit(300)->pluck('description'),
            'medication_suggestions' => PrescriptionItem::query()->distinct()->orderBy('medication')->limit(300)->pluck('medication'),
            'products' => $company->planAllows('inventario')
                ? Product::where('active', true)->orderBy('name')->get(['id', 'name', 'presentation', 'unit'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'presentation' => $p->presentation, 'unit' => $p->unit_label])->values()
                : [],
        ]);
    }

    /** Consulta sin cita para una mascota. */
    public function open(Request $request): JsonResponse
    {
        $consultation = $this->openWithoutAppointment();

        return $this->detailResponse($consultation, 201);
    }

    /** Atender una cita: devuelve su consulta (la crea si no existe). */
    public function openForAppointment(Appointment $appointment): JsonResponse
    {
        $existed = $appointment->consultation()->exists();
        $consultation = $this->openFromAppointment($appointment);

        return $this->detailResponse($consultation, $existed ? 200 : 201);
    }

    /**
     * Guardar borrador (`finish` = false) o finalizar. Acepta envíos parciales:
     * un listado que no viene (p. ej. `procedures`) queda como estaba.
     */
    public function save(Request $request, Consultation $consultation): JsonResponse
    {
        if (! $consultation->isOpen()) {
            return ApiError::make(422, 'consultation_closed', 'La consulta está finalizada: registra un seguimiento en su lugar.');
        }

        foreach (self::ROWS as $key => [$relation, $fields]) {
            if (! $request->has($key)) {
                $request->merge([$key => $consultation->{$relation}()->get()
                    ->map(fn ($row) => collect($row->only($fields))->map(fn ($v) => $v === null ? null : (string) $v)->all())
                    ->all()]);
            }
        }

        parent::update($consultation);

        return $this->detailResponse($consultation->fresh());
    }

    /**
     * Consultas para retomar o revisar: `status=in_progress` (borradores),
     * `review=due` (revisión vencida o de hoy) y `mine=1`.
     */
    public function browse(Request $request): JsonResponse
    {
        $reviewDue = $request->query('review') === 'due';

        $page = Consultation::with(['pet.species', 'pet.breed', 'pet.client', 'veterinarian', 'diagnoses'])
            ->when($reviewDue, fn ($q) => $q->reviewDue()->reorder()->orderBy('next_review_at'))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->boolean('mine'), fn ($q) => $q->where('veterinarian_id', $request->user()->id))
            ->when(! $reviewDue, fn ($q) => $q->latest('started_at'))
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn ($c) => ApiPresenter::consultation($c) + ['pet' => $c->pet ? ApiPresenter::pet($c->pet) : null]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Receta en PDF para compartir (WhatsApp, correo) desde el teléfono. */
    public function prescriptionFile(Consultation $consultation)
    {
        return $this->renderPrescriptionPdf($consultation)->stream($this->prescriptionFileName($consultation));
    }

    /** Descartar un borrador. Una consulta finalizada es historia clínica: no se borra. */
    public function discard(Consultation $consultation): JsonResponse
    {
        if (! $consultation->isOpen()) {
            return ApiError::make(422, 'consultation_closed', 'Una consulta finalizada no se puede eliminar.');
        }

        $consultation->delete();

        return response()->json(['deleted' => true]);
    }

    /** Entregar un medicamento de la receta y descontarlo del stock. */
    public function dispenseFromApp(Consultation $consultation, PrescriptionItem $item): JsonResponse
    {
        if ($error = $this->dispenseItem($consultation, $item)) {
            return ApiError::make(422, 'cannot_dispense', $error);
        }

        return $this->detailResponse($consultation->fresh());
    }

    public function followup(Consultation $consultation): JsonResponse
    {
        parent::storeFollowup($consultation);

        return $this->detailResponse($consultation->fresh(), 201);
    }

    protected function detailResponse(Consultation $consultation, int $status = 200): JsonResponse
    {
        if (LabController::visible(request())) {
            $consultation->load(['labRequests.studyType', 'labRequests.requester', 'labRequests.results']);
        }
        $consultation->load(['pet.species', 'pet.breed', 'veterinarian', 'diagnoses', 'prescriptionItems', 'procedures.performer', 'supplies.product', 'followups.recorder']);

        return response()->json(ApiPresenter::consultationDetail($consultation), $status);
    }
}
