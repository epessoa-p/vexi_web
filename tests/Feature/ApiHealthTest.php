<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Deworming;
use App\Models\Pet;
use App\Models\Species;
use App\Models\User;
use App\Models\Vaccination;
use App\Models\Vaccine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Vacunas y desparasitaciones desde la app: registrar, corregir, anular,
 * recordar por WhatsApp y compartir el carnet en PDF.
 */
class ApiHealthTest extends TestCase
{
    use RefreshDatabase;

    private const VET = ['pets.view', 'vaccinations.view', 'vaccinations.create', 'vaccinations.edit', 'vaccinations.delete'];

    private Company $company;

    private User $vet;

    private Pet $pet;

    private Vaccine $vaccine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-11 10:00:00');
        $this->company = $this->companyWithPlan(planAttributes: ['name' => 'Pro', 'features' => ['vacunas']]);
        $this->company->update(['name' => 'Vete Sur']);
        $this->vet = $this->userInCompany($this->company, self::VET, 'veterinarian');
        $dog = Species::factory()->create(['company_id' => $this->company->id, 'name' => 'Canino']);
        $this->pet = Pet::factory()->create([
            'name' => 'Toby',
            'species_id' => $dog->id,
            'client_id' => Client::factory()->create(['company_id' => $this->company->id, 'first_name' => 'Ana', 'whatsapp' => '+591 70000001'])->id,
        ]);
        $this->vaccine = Vaccine::factory()->create(['company_id' => $this->company->id, 'name' => 'Polivalente']);
        $this->vaccine->species()->attach($dog->id);
    }

    private function api(?User $user = null)
    {
        // Sanctum recuerda al usuario entre peticiones de la misma prueba.
        $this->app['auth']->forgetGuards();
        $token = ($user ?? $this->vet)->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $this->company->id]);
    }

    public function test_registrar_corregir_y_anular_una_desparasitacion(): void
    {
        $this->api()->getJson("/api/v1/pets/{$this->pet->id}/deworming-options")->assertOk()
            ->assertJsonFragment(['key' => 'external', 'label' => 'Externa', 'interval_days' => 30])
            ->assertJsonFragment(['name' => $this->vet->name]);

        // Sin próxima fecha, sale del intervalo del tipo; sin profesional, la aplicó quien la registra.
        $created = $this->api()->postJson("/api/v1/pets/{$this->pet->id}/dewormings", [
            'type' => 'external', 'product' => 'Pipeta X', 'weight' => 12.5, 'applied_at' => '2026-11-11',
        ])->assertCreated()
            ->assertJsonPath('name', 'Desparasitación Externa')
            ->assertJsonPath('next_due_at', '2026-12-11')
            ->assertJsonPath('veterinarian', $this->vet->name)
            ->assertJsonPath('weight', 12.5);
        $id = $created->json('id');

        // En la ficha queda pendiente, con el recordatorio para el propietario.
        $reminder = $this->api()->getJson("/api/v1/pets/{$this->pet->id}")->assertOk()
            ->assertJsonPath('health.dewormings.0.pending', true)
            ->json('health.dewormings.0.whatsapp_reminder');
        $this->assertStringStartsWith('https://wa.me/59170000001?text=', $reminder);
        $this->assertStringContainsString('Hola Ana, le recordamos que Toby tiene pendiente: Desparasitación Externa para el 11/12/2026', rawurldecode($reminder));
        $this->assertStringContainsString('Vete Sur', rawurldecode($reminder));

        $this->api()->putJson("/api/v1/dewormings/{$id}", [
            'type' => 'both', 'product' => 'Pipeta X', 'applied_at' => '2026-11-10', 'no_next_due' => true,
        ])->assertOk()->assertJsonPath('type', 'both')->assertJsonPath('next_due_at', null);

        // La fecha de hoy se valida con mensajes en español.
        $this->api()->putJson("/api/v1/dewormings/{$id}", ['type' => 'both', 'product' => 'X', 'applied_at' => '2026-11-20'])
            ->assertUnprocessable()->assertJsonPath('errors.applied_at.0', 'Fecha de aplicación debe ser una fecha igual o anterior a hoy.');

        $this->api()->deleteJson("/api/v1/dewormings/{$id}")->assertOk();
        $this->assertDatabaseMissing('dewormings', ['id' => $id]);
    }

    public function test_corregir_y_anular_una_vacuna(): void
    {
        $vaccination = Vaccination::factory()->create([
            'pet_id' => $this->pet->id, 'vaccine_id' => $this->vaccine->id, 'applied_at' => '2026-11-01', 'dose_number' => 1,
            'next_due_at' => '2026-11-22',
        ]);

        // Al editar, la vacuna propia aparece aunque ya no corresponda a la especie.
        $this->vaccine->species()->detach();
        $this->api()->getJson("/api/v1/pets/{$this->pet->id}/vaccination-options?vaccination_id={$vaccination->id}")
            ->assertOk()->assertJsonFragment(['name' => 'Polivalente']);

        $this->api()->putJson("/api/v1/vaccinations/{$vaccination->id}", [
            'vaccine_id' => $this->vaccine->id, 'applied_at' => '2026-11-02', 'dose_number' => 1, 'lot' => 'L-77', 'next_due_at' => '2026-11-30',
        ])->assertOk()->assertJsonPath('lot', 'L-77')->assertJsonPath('next_due_at', '2026-11-30');

        // Pendientes con el recordatorio listo.
        $due = $this->api()->getJson('/api/v1/vaccinations/due?tab=upcoming&days=30')->assertOk()->json('data.0');
        $this->assertSame($vaccination->id, $due['id']);
        $this->assertStringContainsString('Polivalente (dosis 2) para el 30/11/2026', rawurldecode($due['whatsapp_reminder']));

        $this->api()->deleteJson("/api/v1/vaccinations/{$vaccination->id}")->assertOk();
        $this->assertDatabaseMissing('vaccinations', ['id' => $vaccination->id]);
    }

    public function test_sin_permiso_no_corrige_ni_anula(): void
    {
        $reader = $this->userInCompany($this->company, ['pets.view', 'vaccinations.view'], 'receptionist');
        $deworming = Deworming::factory()->create(['pet_id' => $this->pet->id]);

        $this->api($reader)->putJson("/api/v1/dewormings/{$deworming->id}", ['type' => 'internal', 'product' => 'X', 'applied_at' => '2026-11-01'])
            ->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->api($reader)->deleteJson("/api/v1/dewormings/{$deworming->id}")->assertForbidden();
        $this->api($reader)->postJson("/api/v1/pets/{$this->pet->id}/dewormings", [])->assertForbidden();

        // Ver el carnet sí puede.
        $this->api($reader)->get("/api/v1/pets/{$this->pet->id}/health-card.pdf")->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_carnet_en_pdf_y_sin_whatsapp_no_hay_recordatorio(): void
    {
        Client::allCompanies()->whereKey($this->pet->client_id)->update(['whatsapp' => null]);
        Deworming::factory()->create(['pet_id' => $this->pet->id, 'next_due_at' => '2026-12-01']);

        $this->api()->getJson("/api/v1/pets/{$this->pet->id}")->assertOk()
            ->assertJsonPath('health.dewormings.0.pending', true)
            ->assertJsonPath('health.dewormings.0.whatsapp_reminder', null);

        $response = $this->api()->get("/api/v1/pets/{$this->pet->id}/health-card.pdf")->assertOk();
        $this->assertStringContainsString("Carnet-toby-{$this->pet->id}.pdf", $response->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }
}
