<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Hospitalization;
use App\Models\Kennel;
use App\Models\Pet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hospitalización completa desde la app: ingreso, espacio, tratamientos,
 * estado clínico, alta, anulación e historial en la ficha.
 */
class ApiHospitalizationTest extends TestCase
{
    use RefreshDatabase;

    private const VET = ['pets.view', 'hospitalizations.view', 'hospitalizations.create', 'hospitalizations.edit'];

    private Company $company;

    private User $vet;

    private Pet $pet;

    private Kennel $kennel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-12 10:00:00');
        $this->company = $this->companyWithPlan(planAttributes: ['name' => 'Pro', 'features' => ['hospitalizacion']]);
        $this->vet = $this->userInCompany($this->company, self::VET, 'veterinarian');
        $this->pet = Pet::factory()->create(['name' => 'Toby', 'client_id' => Client::factory()->create(['company_id' => $this->company->id])->id]);
        $this->kennel = Kennel::factory()->create(['company_id' => $this->company->id, 'name' => 'Canil 1']);
    }

    private function api(?User $user = null)
    {
        // Sanctum recuerda al usuario entre peticiones de la misma prueba.
        $this->app['auth']->forgetGuards();
        $token = ($user ?? $this->vet)->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $this->company->id]);
    }

    public function test_ingresar_tratar_cambiar_estado_mover_y_dar_el_alta(): void
    {
        $other = Kennel::factory()->create(['company_id' => $this->company->id, 'name' => 'Jaula 2']);

        $this->api()->getJson("/api/v1/hospitalizations/options?pet_id={$this->pet->id}")->assertOk()
            ->assertJsonFragment(['key' => 'critical', 'label' => 'Crítico'])
            ->assertJsonFragment(['name' => 'Canil 1'])
            ->assertJsonFragment(['key' => 'iv', 'label' => 'Intravenosa (IV)'])
            ->assertJsonPath('active_hospitalization_id', null);

        // Sin fecha ni propietario: entra ahora y el propietario sale de la mascota.
        $stay = $this->api()->postJson('/api/v1/hospitalizations', [
            'pet_id' => $this->pet->id, 'kennel_id' => $this->kennel->id, 'condition' => 'observation', 'reason' => 'Vómitos',
        ])->assertCreated()
            ->assertJsonPath('kennel', 'Canil 1')
            ->assertJsonPath('veterinarian', $this->vet->name)
            ->assertJsonPath('actions', ['record', 'kennel', 'treat', 'discharge', 'cancel'])
            ->json('id');

        // No se interna dos veces.
        $this->api()->postJson('/api/v1/hospitalizations', ['pet_id' => $this->pet->id, 'condition' => 'stable', 'reason' => 'Otra'])
            ->assertUnprocessable()->assertJsonPath('errors.pet_id.0', 'Toby ya está internado.');

        // Tratamiento desde ahora, cada 8 h por un día: 4 tomas.
        $detail = $this->api()->postJson("/api/v1/hospitalizations/{$stay}/treatments", [
            'medication' => 'Suero', 'dose' => '100 ml', 'route' => 'iv', 'frequency_hours' => 8, 'ends_at' => '2026-11-13 10:00',
        ])->assertCreated()->assertJsonPath('treatments.0.active', true);
        $this->assertCount(2, $detail->json('doses')); // las de las próximas 12 horas
        $treatment = $detail->json('treatments.0.id');

        // Cambiar el estado clínico deja un registro.
        $this->api()->postJson("/api/v1/hospitalizations/{$stay}/records", [
            'type' => 'evolution', 'condition' => 'critical', 'notes' => 'Empeora', // sin fecha: la del servidor
        ])->assertOk()->assertJsonPath('condition', 'critical')->assertJsonPath('records.0.condition', 'Crítico')
            ->assertJsonPath('actions', ['record', 'kennel', 'treat', 'discharge']); // ya no se puede anular

        $this->api()->postJson("/api/v1/hospitalizations/{$stay}/kennel", ['kennel_id' => $other->id])
            ->assertOk()->assertJsonPath('kennel', 'Jaula 2');

        $this->api()->postJson("/api/v1/hospitalizations/{$stay}/treatments/{$treatment}/stop")
            ->assertOk()->assertJsonPath('treatments.0.active', false)->assertJsonCount(0, 'doses');

        $this->api()->postJson("/api/v1/hospitalizations/{$stay}/discharge", ['outcome' => 'discharged'])
            ->assertUnprocessable()->assertJsonPath('errors.final_diagnosis.0', 'Diagnóstico final es obligatorio.');

        $this->api()->postJson("/api/v1/hospitalizations/{$stay}/discharge", [
            'outcome' => 'discharged', 'final_diagnosis' => 'Gastroenteritis', 'home_treatment' => 'Dieta blanda',
        ])->assertOk()
            ->assertJsonPath('status', 'discharged')
            ->assertJsonPath('final_diagnosis', 'Gastroenteritis')
            ->assertJsonPath('discharged_by', $this->vet->name)
            ->assertJsonPath('actions', []);

        // Cerrada no admite cambios.
        $this->api()->postJson("/api/v1/hospitalizations/{$stay}/kennel", ['kennel_id' => $this->kennel->id])
            ->assertUnprocessable()->assertJsonPath('errors.error.0', 'La internación está cerrada: ya no admite cambios.');

        // Historial en la ficha; ya no figura entre los internados.
        $this->api()->getJson("/api/v1/hospitalizations?pet_id={$this->pet->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'discharged');
        $this->api()->getJson('/api/v1/hospitalizations')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_el_espacio_ocupado_y_la_anulacion(): void
    {
        $first = Hospitalization::factory()->create(['pet_id' => Pet::factory()->create(['client_id' => $this->pet->client_id])->id, 'kennel_id' => $this->kennel->id]);

        $this->api()->getJson('/api/v1/hospitalizations/options')->assertOk()->assertJsonMissing(['name' => 'Canil 1']);
        $this->api()->getJson("/api/v1/hospitalizations/options?hospitalization_id={$first->id}")->assertOk()->assertJsonFragment(['name' => 'Canil 1']);

        $this->api()->postJson('/api/v1/hospitalizations', [
            'pet_id' => $this->pet->id, 'kennel_id' => $this->kennel->id, 'condition' => 'stable', 'reason' => 'Control',
        ])->assertUnprocessable()->assertJsonPath('errors.kennel_id.0', 'Canil 1 está ocupado.');

        $stay = $this->api()->postJson('/api/v1/hospitalizations', ['pet_id' => $this->pet->id, 'condition' => 'stable', 'reason' => 'Control'])
            ->assertCreated()->assertJsonPath('kennel', null)->json('id');

        $this->api()->postJson("/api/v1/hospitalizations/{$stay}/cancel", ['cancel_reason' => 'Error de carga'])
            ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('cancel_reason', 'Error de carga');
    }

    public function test_el_auxiliar_cuida_pero_no_ingresa_ni_da_el_alta(): void
    {
        $assistant = $this->userInCompany($this->company, ['pets.view', 'hospitalizations.view', 'hospitalizations.edit'], 'assistant');
        $stay = Hospitalization::factory()->create(['pet_id' => $this->pet->id]);

        $this->api($assistant)->postJson('/api/v1/hospitalizations', ['pet_id' => $this->pet->id])->assertForbidden();
        $this->api($assistant)->postJson("/api/v1/hospitalizations/{$stay->id}/discharge", [])->assertForbidden();
        $this->api($assistant)->postJson("/api/v1/hospitalizations/{$stay->id}/kennel", ['kennel_id' => $this->kennel->id])
            ->assertOk()->assertJsonPath('kennel', 'Canil 1');
    }
}
