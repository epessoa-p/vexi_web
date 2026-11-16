<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\LabRequestController as WebLabRequestController;
use App\Models\LabAttachment;
use App\Models\LabRequest;
use App\Models\LabStudyType;
use App\Models\Pet;
use App\Support\ApiError;
use App\Support\ApiPresenter;
use App\Support\Staff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Laboratorio desde la app (§6): solicitar estudios, cargar resultados,
 * fotografiar informes externos y compartir el informe en PDF.
 *
 * Hereda de la web la validación, el bloqueo al completar y el aviso de
 * «resultados listos», así la regla es una sola.
 */
class LabController extends WebLabRequestController
{
    /** ¿El usuario puede ver estudios en la veterinaria activa? Para incluirlos en otras respuestas. */
    public static function visible(Request $request): bool
    {
        $company = $request->attributes->get('tenant_company');

        return $company && $company->planAllows('laboratorio') && $request->user()->hasPermissionInCompany('lab_requests.view', $company);
    }

    /** Estudios activos por categoría y profesionales, para el formulario de solicitud. */
    public function options(Request $request): JsonResponse
    {
        return response()->json([
            'study_types' => LabStudyType::withCount('parameters')->where('active', true)->orderBy('category')->orderBy('name')->get()
                ->map(fn (LabStudyType $t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'category' => $t->category,
                    'category_label' => $t->category_label,
                    'description' => $t->description,
                    'price' => $t->price !== null ? (float) $t->price : null,
                    'parameters_count' => $t->parameters_count,
                ])->values(),
            'professionals' => Staff::professionals($request->attributes->get('tenant_company'))->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
        ]);
    }

    /**
     * Estudios con filtros: `status` (o `open` = solicitados y en proceso),
     * `pet_id`, `consultation_id`, `q` (mascota o propietario) y `mine`.
     */
    public function browse(Request $request): JsonResponse
    {
        $status = $request->query('status');

        $page = LabRequest::with(['pet.species', 'pet.breed', 'pet.client', 'studyType', 'requester', 'results'])
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['requested', 'in_process']))
            ->when($status && $status !== 'open', fn ($q) => $q->where('status', $status))
            ->when($request->query('pet_id'), fn ($q, $id) => $q->where('pet_id', $id))
            ->when($request->query('consultation_id'), fn ($q, $id) => $q->where('consultation_id', $id))
            ->when($request->query('q'), fn ($q, $term) => $q->whereHas('pet', fn ($p) => $p->search($term)))
            ->when($request->boolean('mine'), fn ($q) => $q->where('requested_by', $request->user()->id))
            ->latest('requested_at')
            ->latest('id')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (LabRequest $l) => ApiPresenter::labRequest($l)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Uno o varios estudios para una mascota (uno por cada tipo elegido). */
    public function submit(Request $request): JsonResponse
    {
        // El propietario sale de la mascota: la consulta en la app no lo trae.
        if (! $request->filled('client_id') && $pet = Pet::find($request->input('pet_id'))) {
            $request->merge(['client_id' => $pet->client_id]);
        }
        // Hoy según la veterinaria, no según el reloj del teléfono.
        if (! $request->filled('requested_at')) {
            $request->merge(['requested_at' => now()->toDateString()]);
        }

        $created = $this->createRequests();
        $created->each->load(['pet.species', 'pet.breed', 'pet.client', 'studyType', 'requester', 'results']);

        return response()->json(['data' => $created->map(fn (LabRequest $l) => ApiPresenter::labRequest($l))->values()], 201);
    }

    public function detail(LabRequest $labRequest): JsonResponse
    {
        return $this->detailResponse($labRequest);
    }

    /**
     * Guardar resultados (`finish` = true para completar). Acepta envíos
     * parciales: lo que la app no envía queda como estaba.
     */
    public function results(Request $request, LabRequest $labRequest): JsonResponse
    {
        if (! $labRequest->isEditable()) {
            return $this->closed($labRequest);
        }

        $request->merge(array_filter([
            'results' => $request->has('results') ? null : $labRequest->results->map->only(['name', 'value', 'unit', 'reference_min', 'reference_max', 'reference_text'])->all(),
            'result_date' => $request->has('result_date') ? null : $labRequest->result_date?->toDateString(),
            'responsible_id' => $request->has('responsible_id') ? null : $labRequest->responsible_id,
            'result_notes' => $request->has('result_notes') ? null : $labRequest->result_notes,
        ], fn ($value) => $value !== null));

        $this->writeResults($labRequest);

        return $this->detailResponse($labRequest->fresh());
    }

    /** En proceso, entregado o anulado (con `cancel_reason`). */
    public function transitionTo(Request $request, LabRequest $labRequest, string $action): JsonResponse
    {
        if (! $labRequest->canTransition($action)) {
            return ApiError::make(422, 'invalid_transition', "Un estudio «{$labRequest->status_label}» no admite esa acción.");
        }

        $reason = $action === 'cancel'
            ? $request->validate(['cancel_reason' => 'required|string|max:255'], [], ['cancel_reason' => 'motivo'])['cancel_reason']
            : null;

        $labRequest->transition($action, $reason);

        return $this->detailResponse($labRequest->fresh());
    }

    /** Fotos o PDF del informe (multipart `files[]`). */
    public function attach(LabRequest $labRequest): JsonResponse
    {
        if (! $labRequest->isEditable()) {
            return $this->closed($labRequest);
        }

        $this->attachFiles($labRequest);

        return $this->detailResponse($labRequest->fresh(), 201);
    }

    public function attachment(LabRequest $labRequest, LabAttachment $attachment)
    {
        return $this->downloadAttachment($labRequest, $attachment);
    }

    public function detach(LabRequest $labRequest, LabAttachment $attachment): JsonResponse
    {
        if (! $labRequest->isEditable()) {
            return $this->closed($labRequest);
        }

        $this->destroyAttachment($labRequest, $attachment);

        return $this->detailResponse($labRequest->fresh());
    }

    /** Informe en PDF para compartir con el propietario. */
    public function reportFile(LabRequest $labRequest)
    {
        if (! in_array($labRequest->status, ['completed', 'delivered'], true)) {
            return ApiError::make(422, 'lab_not_ready', 'El informe está disponible cuando el estudio se completa.');
        }

        return $this->renderReportPdf($labRequest)->stream($this->reportFileName($labRequest));
    }

    protected function closed(LabRequest $labRequest): JsonResponse
    {
        return ApiError::make(422, 'lab_closed', "El estudio está «{$labRequest->status_label}»: para corregirlo, anúlalo y solicítalo de nuevo.");
    }

    protected function detailResponse(LabRequest $labRequest, int $status = 200): JsonResponse
    {
        $labRequest->load(['pet.species', 'pet.breed', 'pet.client', 'consultation', 'studyType.parameters', 'requester', 'responsible', 'results', 'attachments']);

        return response()->json(ApiPresenter::labRequestDetail($labRequest) + ['rows' => $this->resultRows($labRequest)], $status);
    }
}
