<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Client;
use App\Models\Consultation;
use App\Models\Deworming;
use App\Models\Hospitalization;
use App\Models\HospitalizationDose;
use App\Models\LabAttachment;
use App\Models\LabRequest;
use App\Models\LabResult;
use App\Models\Pet;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\UserNotification;
use App\Models\Vaccination;
use Carbon\CarbonInterface;

/**
 * Forma JSON de cada entidad en la API v1. Un solo lugar, para que la app
 * reciba siempre los mismos campos. Las fechas van en ISO 8601 con la zona
 * horaria de la veterinaria; las etiquetas ya vienen en español.
 */
class ApiPresenter
{
    public static function dt(?CarbonInterface $value): ?string
    {
        return $value?->toIso8601String();
    }

    public static function date(?CarbonInterface $value): ?string
    {
        return $value?->toDateString();
    }

    /** @return array{label: string, color: string} */
    protected static function badge(string $label, string $color): array
    {
        return ['label' => $label, 'color' => $color];
    }

    public static function client(?Client $client): ?array
    {
        if (! $client) {
            return null;
        }

        return [
            'id' => $client->id,
            'name' => $client->full_name,
            'document' => trim(($client->document_type ?? '') . ' ' . ($client->document_number ?? '')) ?: null,
            'phone' => $client->phone,
            'whatsapp' => $client->whatsapp,
            'whatsapp_url' => $client->whatsapp_url,
            'email' => $client->email,
            'address' => $client->address,
        ];
    }

    /** Propietario con los valores tal cual se guardan, para editarlo desde la app. */
    public static function clientDetail(Client $client): array
    {
        return self::client($client) + [
            'first_name' => $client->first_name,
            'last_name' => $client->last_name,
            'document_type' => $client->document_type,
            'document_number' => $client->document_number,
            'notes' => $client->notes,
            'active' => (bool) $client->active,
            'pets_count' => $client->pets_count ?? null,
        ];
    }

    public static function pet(Pet $pet): array
    {
        return [
            'id' => $pet->id,
            'name' => $pet->name,
            'species' => $pet->species?->name,
            'breed' => $pet->breed?->name,
            'sex' => $pet->sex,
            'sex_label' => $pet->sex_label,
            'age_label' => $pet->age_label,
            'photo_url' => $pet->photo_url,
            'status' => $pet->status,
            'status_label' => $pet->status_label,
            'has_clinical_warnings' => $pet->hasClinicalWarnings(),
            'owner' => $pet->relationLoaded('client') ? ['id' => $pet->client?->id, 'name' => $pet->client?->full_name, 'phone' => $pet->client?->phone] : null,
        ];
    }

    public static function petDetail(Pet $pet): array
    {
        return self::pet($pet) + [
            'species_id' => $pet->species_id,
            'breed_id' => $pet->breed_id,
            'size' => $pet->size,
            'identification' => $pet->identification,
            'birth_date' => self::date($pet->birth_date),
            'sterilized' => (bool) $pet->sterilized,
            'weight' => $pet->weight !== null ? (float) $pet->weight : null,
            'color' => $pet->color,
            'size_label' => $pet->size_label,
            'microchip' => $pet->microchip,
            'notes' => $pet->notes,
            'clinical' => [
                'allergies' => $pet->allergies,
                'chronic_conditions' => $pet->chronic_conditions,
                'previous_surgeries' => $pet->previous_surgeries,
                'usual_medications' => $pet->usual_medications,
                'medical_history' => $pet->medical_history,
            ],
            'client' => self::client($pet->client),
        ];
    }

    public static function appointment(Appointment $a): array
    {
        return [
            'id' => $a->id,
            'starts_at' => self::dt($a->starts_at),
            'ends_at' => self::dt($a->ends_at),
            'status' => $a->status,
            'status_badge' => self::badge($a->status_label, $a->status_color ?? (Appointment::STATUSES[$a->status][1] ?? 'secondary')),
            'is_walk_in' => (bool) $a->is_walk_in,
            'reason' => $a->reason,
            'notes' => $a->notes,
            'service' => $a->service?->name,
            'service_id' => $a->service_id,
            'branch_id' => $a->branch_id,
            'checked_in_at' => self::dt($a->checked_in_at),
            'veterinarian' => $a->veterinarian ? ['id' => $a->veterinarian->id, 'name' => $a->veterinarian->name] : null,
            'pet' => $a->pet ? self::pet($a->pet) : null,
            'client' => $a->relationLoaded('client') ? self::client($a->client) : null,
            'consultation_id' => $a->relationLoaded('consultation') ? $a->consultation?->id : null,
            'actions' => collect(array_keys(Appointment::TRANSITIONS))->filter(fn ($action) => $a->canTransition($action))->values(),
            // Mismo mensaje que «Enviar recordatorio» en la web; solo con el propietario cargado y la cita vigente.
            'whatsapp_reminder' => $a->relationLoaded('client') && $a->isActive()
                ? $a->whatsappReminderUrl(app(Tenancy::class)->company()?->name)
                : null,
        ];
    }

    public static function consultation(Consultation $c): array
    {
        return [
            'id' => $c->id,
            'started_at' => self::dt($c->started_at),
            'finished_at' => self::dt($c->finished_at),
            'status' => $c->status,
            'status_badge' => self::badge($c->status_label, $c->status_color),
            'reason' => $c->reason,
            'primary_diagnosis' => $c->relationLoaded('diagnoses') ? $c->primary_diagnosis?->description : null,
            'veterinarian' => $c->veterinarian?->name,
            'next_review_at' => self::date($c->next_review_at),
        ];
    }

    public static function consultationDetail(Consultation $c): array
    {
        // Siempre completas: la app reenvía estos listados al guardar.
        $c->loadMissing(['procedures.performer', 'supplies.product', 'prescriptionItems']);

        return self::consultation($c) + [
            'pet' => $c->pet ? self::pet($c->pet) : null,
            'anamnesis' => $c->anamnesis,
            'physical_exam' => $c->physical_exam,
            'vitals' => [
                'temperature' => $c->temperature !== null ? (float) $c->temperature : null,
                'weight' => $c->weight !== null ? (float) $c->weight : null,
                'heart_rate' => $c->heart_rate,
                'respiratory_rate' => $c->respiratory_rate,
                'hydration' => $c->hydration ? (Consultation::HYDRATION[$c->hydration] ?? $c->hydration) : null,
                'body_condition' => $c->body_condition,
                'mucous_membranes' => $c->mucous_membranes ? (Consultation::MUCOUS_MEMBRANES[$c->mucous_membranes] ?? $c->mucous_membranes) : null,
            ],
            'clinical_notes' => $c->clinical_notes,
            'diagnoses' => $c->diagnoses->map(fn ($d) => ['type' => $d->type, 'type_label' => $d->type_label, 'description' => $d->description, 'notes' => $d->notes])->values(),
            'prescription_number' => $c->prescription_number,
            'prescription' => $c->prescriptionItems->map(fn ($p) => [
                'id' => $p->id,
                'medication' => $p->medication, 'presentation' => $p->presentation, 'dose' => $p->dose,
                'route' => $p->route ? $p->route_label : null, 'frequency' => $p->frequency, 'duration' => $p->duration,
                'quantity' => $p->quantity, 'instructions' => $p->instructions,
                'product_id' => $p->product_id,
                'dispensed_quantity' => $p->dispensed_quantity !== null ? (float) $p->dispensed_quantity : null,
                'dispensed_at' => self::dt($p->dispensed_at),
            ])->values(),
            'procedures' => $c->procedures->map(fn ($p) => [
                'name' => $p->name, 'description' => $p->description, 'materials' => $p->materials, 'medications' => $p->medications,
                'performed_by' => $p->performer?->name, 'cost' => $p->cost !== null ? (float) $p->cost : null,
            ])->values(),
            'supplies' => $c->supplies->map(fn ($s) => [
                'product' => $s->product?->name, 'unit' => $s->product?->unit_label, 'quantity' => (float) $s->quantity, 'notes' => $s->notes,
            ])->values(),
            'instructions' => $c->instructions,
            'recommendations' => $c->recommendations,
            'followups' => $c->followups->map(fn ($f) => [
                'recorded_at' => self::dt($f->recorded_at), 'status' => $f->treatment_status, 'status_label' => $f->status_label,
                'notes' => $f->notes, 'recorded_by' => $f->recorder?->name,
            ])->values(),
            'is_open' => $c->isOpen(),
            // Valores tal cual se guardan, para volver a editarlos desde la app.
            'form' => $c->isOpen() ? [
                'veterinarian_id' => $c->veterinarian_id,
                'reason' => $c->reason,
                'anamnesis' => $c->anamnesis,
                'physical_exam' => $c->physical_exam,
                'temperature' => $c->temperature !== null ? (float) $c->temperature : null,
                'weight' => $c->weight !== null ? (float) $c->weight : null,
                'heart_rate' => $c->heart_rate,
                'respiratory_rate' => $c->respiratory_rate,
                'hydration' => $c->hydration,
                'body_condition' => $c->body_condition,
                'mucous_membranes' => $c->mucous_membranes,
                'clinical_notes' => $c->clinical_notes,
                'instructions' => $c->instructions,
                'recommendations' => $c->recommendations,
                'next_review_at' => self::date($c->next_review_at),
                'diagnoses' => $c->diagnoses->map(fn ($d) => $d->only(['type', 'code', 'description', 'notes']))->values(),
                'prescription' => $c->prescriptionItems->map(fn ($p) => $p->only(['medication', 'presentation', 'dose', 'route', 'frequency', 'duration', 'quantity', 'instructions', 'product_id']))->values(),
                'procedures' => $c->procedures->map(fn ($p) => [...$p->only(['name', 'description', 'materials', 'medications', 'performed_by']), 'cost' => $p->cost !== null ? (float) $p->cost : null])->values(),
                'supplies' => $c->supplies->map(fn ($s) => ['product_id' => $s->product_id, 'quantity' => (float) $s->quantity, 'notes' => $s->notes])->values(),
            ] : null,
            // Solo cuando el controlador los cargó (plan y permiso de laboratorio).
            'lab_requests' => $c->relationLoaded('labRequests') ? $c->labRequests->map(fn (LabRequest $l) => self::labRequest($l))->values() : null,
        ];
    }

    /** Estudio en un listado; `out_of_range` cuenta valores fuera de referencia. */
    public static function labRequest(LabRequest $l): array
    {
        return [
            'id' => $l->id,
            'code' => $l->code,
            'study' => $l->studyType?->name,
            'category' => $l->studyType?->category_label,
            'status' => $l->status,
            'status_badge' => self::badge($l->status_label, $l->status_color),
            'requested_at' => self::dt($l->requested_at),
            'result_date' => self::date($l->result_date),
            'requester' => $l->requester?->name,
            'external_lab' => $l->external_lab,
            'out_of_range' => $l->relationLoaded('results') ? $l->results->filter(fn (LabResult $r) => in_array($r->flag, ['low', 'high'], true))->count() : null,
            'pet' => $l->relationLoaded('pet') && $l->pet ? self::pet($l->pet) : null,
        ];
    }

    public static function labRequestDetail(LabRequest $l): array
    {
        return self::labRequest($l) + [
            'notes' => $l->notes,
            'result_notes' => $l->result_notes,
            'responsible' => $l->responsible ? ['id' => $l->responsible->id, 'name' => $l->responsible->name] : null,
            'consultation' => $l->consultation ? ['id' => $l->consultation->id, 'started_at' => self::dt($l->consultation->started_at)] : null,
            'cancel_reason' => $l->cancel_reason,
            'editable' => $l->isEditable(),
            'actions' => collect(['start', 'deliver', 'cancel'])->filter(fn ($action) => $l->canTransition($action))->values(),
            'timeline' => collect(['requested_at' => 'Solicitado', 'started_at' => 'En proceso', 'completed_at' => 'Completado', 'delivered_at' => 'Entregado', 'cancelled_at' => 'Anulado'])
                ->filter(fn ($label, $field) => $l->{$field} !== null)
                ->map(fn ($label, $field) => ['label' => $label, 'at' => self::dt($l->{$field})])->values(),
            'results' => $l->results->map(fn (LabResult $r) => [
                'name' => $r->name,
                'value' => $r->value,
                'unit' => $r->unit,
                'reference' => $r->reference_label ?: null,
                'flag' => $r->flag,
            ])->values(),
            'attachments' => $l->attachments->map(fn (LabAttachment $a) => [
                'id' => $a->id,
                'name' => $a->original_name,
                'mime_type' => $a->mime_type,
                'size' => $a->size,
                'is_image' => $a->isImage(),
                // Ruta de la API (con el token): la app descarga los bytes.
                'path' => "/lab/{$l->id}/attachments/{$a->id}",
            ])->values(),
            'report_available' => in_array($l->status, ['completed', 'delivered'], true),
        ];
    }

    /** Con $reminder, agrega el enlace de WhatsApp para recordar la próxima dosis (solo en pendientes). */
    public static function vaccination(Vaccination $v, bool $reminder = false): array
    {
        return [
            'id' => $v->id,
            'kind' => 'vaccine',
            'name' => $v->vaccine?->name,
            'vaccine_id' => $v->vaccine_id,
            'applied_at' => self::date($v->applied_at),
            'dose_number' => $v->dose_number,
            'lot' => $v->lot,
            'lot_expires_at' => self::date($v->lot_expires_at),
            'next_due_at' => self::date($v->next_due_at),
            'veterinarian' => $v->veterinarian?->name,
            'veterinarian_id' => $v->veterinarian_id,
            'consultation_id' => $v->consultation_id,
            'notes' => $v->notes,
            'whatsapp_reminder' => $reminder ? HealthReminder::whatsappUrl($v, app(Tenancy::class)->company()?->name) : null,
        ];
    }

    public static function deworming(Deworming $d, bool $reminder = false): array
    {
        return [
            'id' => $d->id,
            'kind' => 'deworming',
            'name' => "Desparasitación {$d->type_label}",
            'type' => $d->type,
            'product' => $d->product,
            'product_id' => $d->product_id,
            'dose' => $d->dose,
            'weight' => $d->weight !== null ? (float) $d->weight : null,
            'applied_at' => self::date($d->applied_at),
            'next_due_at' => self::date($d->next_due_at),
            'veterinarian' => $d->veterinarian?->name,
            'veterinarian_id' => $d->veterinarian_id,
            'consultation_id' => $d->consultation_id,
            'notes' => $d->notes,
            'whatsapp_reminder' => $reminder ? HealthReminder::whatsappUrl($d, app(Tenancy::class)->company()?->name) : null,
        ];
    }

    public static function hospitalization(Hospitalization $h): array
    {
        return [
            'id' => $h->id,
            'code' => $h->code,
            'status' => $h->status,
            'status_badge' => self::badge($h->status_label, $h->status_color),
            'condition' => $h->condition,
            'condition_badge' => self::badge($h->condition_label, $h->condition_color),
            'admitted_at' => self::dt($h->admitted_at),
            'discharged_at' => self::dt($h->discharged_at),
            'days' => $h->stayDays(),
            'reason' => $h->reason,
            'kennel' => $h->kennel?->name,
            'veterinarian' => $h->veterinarian?->name,
            'pet' => $h->pet ? self::pet($h->pet) : null,
        ];
    }

    public static function dose(HospitalizationDose $dose): array
    {
        $treatment = $dose->treatment;

        return [
            'id' => $dose->id,
            'scheduled_at' => self::dt($dose->scheduled_at),
            'status' => $dose->status,
            'status_label' => HospitalizationDose::STATUSES[$dose->status][0] ?? $dose->status,
            'overdue' => $dose->status === 'pending' && $dose->scheduled_at->isPast(),
            'done_at' => self::dt($dose->done_at),
            'done_by' => $dose->doneBy?->name,
            'notes' => $dose->notes,
            'medication' => $treatment?->medication,
            'dose' => $treatment?->dose,
            'route' => $treatment?->route_label,
        ];
    }

    public static function product(Product $p, ?float $stock = null): array
    {
        return [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'brand' => $p->brand,
            'presentation' => $p->presentation,
            'category' => $p->category?->name,
            'unit' => $p->unit_label,
            'sale_price' => (float) $p->sale_price,
            'min_stock' => (float) $p->min_stock,
            'stock' => $stock ?? $p->stockIn(),
            'track_batches' => (bool) $p->track_batches,
            'image_url' => $p->image_url,
        ];
    }

    public static function batch(ProductBatch $b): array
    {
        return [
            'id' => $b->id,
            'product' => $b->product ? ['id' => $b->product->id, 'name' => $b->product->name] : null,
            'lot' => $b->lot,
            'expires_at' => self::date($b->expires_at),
            'days_left' => $b->expires_at ? (int) now()->startOfDay()->diffInDays($b->expires_at, false) : null,
            'quantity' => (float) $b->quantity,
            'branch' => $b->branch?->name,
        ];
    }

    public static function notification(UserNotification $n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'type_label' => $n->type_label,
            'title' => $n->title,
            'body' => $n->body,
            'tone' => $n->tone,
            'data' => $n->data ?? (object) [],
            'read' => $n->read_at !== null,
            'created_at' => self::dt($n->created_at),
        ];
    }

    /** Las alertas de la campana, sin la URL web (la app sabe a qué pantalla ir por `key`). */
    public static function alert(array $alert): array
    {
        return [
            'key' => $alert['key'],
            'tone' => $alert['tone'],
            'title' => $alert['title'],
            'hint' => $alert['hint'],
            'count' => $alert['count'],
        ];
    }
}
