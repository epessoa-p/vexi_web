<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\LabRequest;
use App\Models\LabStudyType;
use App\Models\Pet;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Laboratorio desde la app: solicitar, cargar resultados con alertas de
 * rango, fotografiar el informe externo, completar y compartir el PDF.
 */
class ApiLabTest extends TestCase
{
    use RefreshDatabase;

    private const VET = [
        'pets.view', 'consultations.view', 'consultations.create', 'consultations.edit',
        'lab_requests.view', 'lab_requests.create', 'lab_requests.edit', 'lab_results.edit',
    ];

    private Company $company;

    private User $vet;

    private Pet $pet;

    private LabStudyType $hemogram;

    private LabStudyType $xray;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-11 10:00:00');
        $this->company = $this->companyWithPlan(planAttributes: ['name' => 'Pro', 'features' => ['consultas', 'laboratorio']]);
        $this->vet = $this->userInCompany($this->company, self::VET, 'veterinarian');
        $this->pet = Pet::factory()->create(['name' => 'Nube', 'client_id' => Client::factory()->create(['company_id' => $this->company->id])->id]);
        $this->hemogram = LabStudyType::factory()->create(['company_id' => $this->company->id, 'name' => 'Hemograma', 'category' => 'hematology']);
        $this->hemogram->parameters()->create(['company_id' => $this->company->id, 'name' => 'Hematocrito', 'unit' => '%', 'reference_min' => 37, 'reference_max' => 55, 'sort' => 0]);
        $this->hemogram->parameters()->create(['company_id' => $this->company->id, 'name' => 'Leucocitos', 'unit' => 'x10³/µL', 'reference_min' => 6, 'reference_max' => 17, 'sort' => 1]);
        $this->xray = LabStudyType::factory()->create(['company_id' => $this->company->id, 'name' => 'Radiografía', 'category' => 'imaging']);
    }

    private function api(?User $user = null)
    {
        // Sanctum recuerda al usuario entre peticiones de la misma prueba.
        $this->app['auth']->forgetGuards();
        $token = ($user ?? $this->vet)->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $this->company->id]);
    }

    public function test_solicitar_desde_la_consulta_cargar_resultados_y_completar(): void
    {
        $this->api()->getJson('/api/v1/lab/options')->assertOk()
            ->assertJsonFragment(['name' => 'Hemograma', 'category_label' => 'Hematología', 'parameters_count' => 2]);

        $consultation = $this->api()->postJson('/api/v1/consultations', ['client_id' => $this->pet->client_id, 'pet_id' => $this->pet->id, 'reason' => 'Decaído'])
            ->assertCreated()->json('id');

        $created = $this->api()->postJson('/api/v1/lab', [
            'pet_id' => $this->pet->id, 'consultation_id' => $consultation,
            'study_types' => [$this->hemogram->id, $this->xray->id], 'external_lab' => 'Lab Central',
        ])->assertCreated()->assertJsonCount(2, 'data')->json('data');
        $id = collect($created)->firstWhere('study', 'Hemograma')['id'];

        // La consulta y la ficha muestran los estudios.
        $this->api()->getJson("/api/v1/consultations/{$consultation}")->assertOk()->assertJsonCount(2, 'lab_requests');

        // Al primer registro, las filas salen de los parámetros del estudio.
        $this->api()->getJson("/api/v1/lab/{$id}")->assertOk()
            ->assertJsonPath('rows.0.name', 'Hematocrito')->assertJsonPath('rows.0.value', null)
            ->assertJsonPath('editable', true)->assertJsonPath('actions', ['start', 'cancel'])
            ->assertJsonPath('consultation.id', $consultation);

        // Borrador: valores fuera de rango marcados.
        $this->api()->putJson("/api/v1/lab/{$id}/results", ['results' => [
            ['name' => 'Hematocrito', 'value' => '30', 'unit' => '%', 'reference_min' => 37, 'reference_max' => 55],
            ['name' => 'Leucocitos', 'value' => '12,5', 'unit' => 'x10³/µL', 'reference_min' => 6, 'reference_max' => 17],
        ]])->assertOk()
            ->assertJsonPath('status', 'in_process')
            ->assertJsonPath('results.0.flag', 'low')->assertJsonPath('results.0.reference', '37 – 55')
            ->assertJsonPath('results.1.flag', 'normal')->assertJsonPath('out_of_range', 1);

        // Solo observaciones: los valores se conservan. Luego completa el técnico y avisa a quien lo pidió.
        $this->api()->putJson("/api/v1/lab/{$id}/results", ['result_notes' => 'Anemia leve'])->assertOk()->assertJsonCount(2, 'results');
        $tech = $this->userInCompany($this->company, ['lab_requests.view', 'lab_results.edit'], 'labtech');
        $this->api($tech)->putJson("/api/v1/lab/{$id}/results", ['finish' => true])->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('editable', false)
            ->assertJsonPath('result_notes', 'Anemia leve')->assertJsonPath('result_date', '2026-11-11')
            ->assertJsonPath('responsible.id', $tech->id)->assertJsonPath('report_available', true);

        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->vet->id, 'type' => 'lab_completed']);
        $this->assertSame(['lab_request_id' => $id], UserNotification::allCompanies()->where('type', 'lab_completed')->first()->data);

        // Cerrado: no se corrige; sí se entrega.
        $this->api()->putJson("/api/v1/lab/{$id}/results", ['result_notes' => 'x'])->assertStatus(422)->assertJsonPath('code', 'lab_closed');
        $this->api()->postJson("/api/v1/lab/{$id}/start")->assertStatus(422)->assertJsonPath('code', 'invalid_transition');
        $this->api()->postJson("/api/v1/lab/{$id}/deliver")->assertOk()->assertJsonPath('status', 'delivered');

        // Listados.
        $this->api()->getJson('/api/v1/lab?status=open')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.study', 'Radiografía');
        $this->api()->getJson("/api/v1/lab?pet_id={$this->pet->id}")->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_foto_del_informe_externo_completar_con_archivo_y_pdf(): void
    {
        Storage::fake('local');
        $labRequest = LabRequest::factory()->create(['pet_id' => $this->pet->id, 'lab_study_type_id' => $this->xray->id, 'requested_by' => $this->vet->id]);

        // Sin valores, observaciones ni archivos no se completa.
        $this->api()->putJson("/api/v1/lab/{$labRequest->id}/results", ['finish' => true])->assertStatus(422)->assertJsonValidationErrors('results');

        $detail = $this->api()->post("/api/v1/lab/{$labRequest->id}/attachments", ['files' => [UploadedFile::fake()->image('placa.jpg', 800, 600)]])
            ->assertCreated()->assertJsonPath('attachments.0.is_image', true)->assertJsonPath('attachments.0.name', 'placa.jpg')->json();

        $this->api()->get('/api/v1' . $detail['attachments'][0]['path'])->assertOk()->assertHeader('content-type', 'image/jpeg');
        $this->api()->post("/api/v1/lab/{$labRequest->id}/attachments", ['files' => [UploadedFile::fake()->create('x.html', 1, 'text/html')]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');

        // El PDF solo existe al completar.
        $this->api()->get("/api/v1/lab/{$labRequest->id}/report.pdf")->assertStatus(422)->assertJsonPath('code', 'lab_not_ready');
        $this->api()->putJson("/api/v1/lab/{$labRequest->id}/results", ['finish' => true])->assertOk()->assertJsonPath('status', 'completed');

        $pdf = $this->api()->get("/api/v1/lab/{$labRequest->id}/report.pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString("Informe-{$labRequest->code}-radiografia-nube.pdf", $pdf->headers->get('content-disposition'));

        // Con el estudio cerrado no se quitan archivos.
        $this->api()->deleteJson('/api/v1' . $detail['attachments'][0]['path'])->assertStatus(422)->assertJsonPath('code', 'lab_closed');

        $this->actingInCompany($this->vet, $this->company)->get(route('lab.report.pdf', $labRequest))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_quitar_adjunto_anular_y_permisos(): void
    {
        Storage::fake('local');
        $labRequest = LabRequest::factory()->create(['pet_id' => $this->pet->id, 'lab_study_type_id' => $this->hemogram->id]);

        $path = $this->api()->post("/api/v1/lab/{$labRequest->id}/attachments", ['files' => [UploadedFile::fake()->create('informe.pdf', 20, 'application/pdf')]])
            ->assertCreated()->json('attachments.0.path');
        $this->api()->deleteJson('/api/v1' . $path)->assertOk()->assertJsonCount(0, 'attachments');

        $this->api()->postJson("/api/v1/lab/{$labRequest->id}/cancel")->assertStatus(422)->assertJsonValidationErrors('cancel_reason');
        $this->api()->postJson("/api/v1/lab/{$labRequest->id}/cancel", ['cancel_reason' => 'Muestra hemolizada'])->assertOk()
            ->assertJsonPath('status', 'cancelled')->assertJsonPath('cancel_reason', 'Muestra hemolizada')->assertJsonPath('actions', []);

        // Recepción ve, pero no carga resultados ni solicita.
        $reception = $this->userInCompany($this->company, ['pets.view', 'lab_requests.view'], 'receptionist');
        $this->api($reception)->getJson("/api/v1/lab/{$labRequest->id}")->assertOk();
        $this->api($reception)->putJson("/api/v1/lab/{$labRequest->id}/results", [])->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->api($reception)->postJson('/api/v1/lab', [])->assertForbidden();

        // Sin el módulo en el plan, nada; y la ficha no trae estudios.
        $basic = $this->companyWithPlan(planAttributes: ['name' => 'Básico', 'features' => ['consultas']]);
        $other = $this->userInCompany($basic, self::VET, 'veterinarian');
        $token = $other->createToken('t')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $basic->id];
        $this->app['auth']->forgetGuards();
        $this->withHeaders($headers)->getJson('/api/v1/lab')->assertForbidden()->assertJsonPath('code', 'plan_module_missing');
        $pet = Pet::factory()->create(['client_id' => Client::factory()->create(['company_id' => $basic->id])->id]);
        $this->withHeaders($headers)->getJson("/api/v1/pets/{$pet->id}/consultations")->assertOk();

        // Otra veterinaria no ve el estudio.
        $this->withHeaders($headers)->getJson("/api/v1/lab/{$labRequest->id}")->assertNotFound();
    }
}
