<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Breed;
use App\Models\Client;
use App\Models\Company;
use App\Models\Pet;
use App\Models\Service;
use App\Models\Species;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Recepción desde la app: propietarios, mascotas con foto, agendar,
 * reprogramar y sala de espera. Las reglas son las de la web.
 */
class ApiReceptionTest extends TestCase
{
    use RefreshDatabase;

    private const RECEPTION = [
        'clients.view', 'clients.create', 'clients.edit', 'pets.view', 'pets.create', 'pets.edit',
        'appointments.view', 'appointments.create', 'appointments.edit',
    ];

    private Company $company;

    private User $reception;

    private User $vet;

    private Species $dog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-11 10:00:00');
        $this->company = $this->companyWithPlan(planAttributes: ['name' => 'Pro', 'features' => ['agenda', 'consultas']]);
        $this->reception = $this->userInCompany($this->company, self::RECEPTION, 'receptionist');
        $this->vet = $this->userInCompany($this->company, ['appointments.view'], 'veterinarian');
        $this->dog = Species::factory()->create(['company_id' => $this->company->id, 'name' => 'Perro']);
    }

    private function api(?User $user = null)
    {
        $token = ($user ?? $this->reception)->createToken('test')->plainTextToken;

        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
            'X-Company-Id' => (string) $this->company->id,
        ]);
    }

    private function petFor(Client $client, array $attributes = []): Pet
    {
        return Pet::factory()->create(['client_id' => $client->id, 'species_id' => $this->dog->id] + $attributes);
    }

    public function test_registrar_propietario_y_mascota_con_foto(): void
    {
        Storage::fake('public');
        $breed = Breed::factory()->create(['company_id' => $this->company->id, 'species_id' => $this->dog->id, 'name' => 'Labrador']);

        $this->api()->getJson('/api/v1/pets/options')
            ->assertOk()
            ->assertJsonPath('species.0.name', 'Perro')
            ->assertJsonPath('species.0.breeds.0.name', 'Labrador')
            ->assertJsonPath('sexes.0.key', 'male');

        $clientId = $this->api()->postJson('/api/v1/clients', [
            'first_name' => 'Ana', 'last_name' => 'Pérez', 'document_type' => 'CI', 'document_number' => '4455667', 'phone' => '70000001',
        ])->assertCreated()->assertJsonPath('name', 'Ana Pérez')->assertJsonPath('pets', [])->json('id');

        // El documento es único por veterinaria, igual que en la web.
        $this->api()->postJson('/api/v1/clients', ['first_name' => 'Otra', 'document_number' => '4455667'])
            ->assertStatus(422)->assertJsonPath('errors.document_number.0', 'Ya existe un cliente con ese documento.');

        $pet = $this->api()->postJson('/api/v1/pets', [
            'client_id' => $clientId, 'species_id' => $this->dog->id, 'breed_id' => $breed->id,
            'name' => 'Toby', 'sex' => 'male', 'sterilized' => true, 'weight' => 12.5,
        ])->assertCreated()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('breed', 'Labrador')
            ->assertJsonPath('client.id', $clientId)
            ->json();
        $this->assertSame(1, Pet::find($pet['id'])->weights()->count());

        $photoUrl = $this->api()->post("/api/v1/pets/{$pet['id']}/photo", ['photo' => UploadedFile::fake()->image('toby.jpg', 600, 600)])
            ->assertOk()->json('photo_url');
        $this->assertNotNull($photoUrl);
        Storage::disk('public')->assertExists(Pet::find($pet['id'])->photo);

        // Edición parcial: lo que no se manda se conserva.
        $this->api()->putJson("/api/v1/pets/{$pet['id']}", ['name' => 'Toby II', 'weight' => 13])
            ->assertOk()
            ->assertJsonPath('name', 'Toby II')
            ->assertJsonPath('breed', 'Labrador')
            ->assertJsonPath('sterilized', true)
            ->assertJsonPath('photo_url', $photoUrl)
            ->assertJsonPath('weight', 13);
        $this->assertSame(2, Pet::find($pet['id'])->weights()->count());

        $this->api()->getJson('/api/v1/clients?q=ana')->assertOk()->assertJsonPath('data.0.pets_count', 1);
        $this->api()->getJson("/api/v1/clients/{$clientId}")->assertOk()->assertJsonPath('pets.0.name', 'Toby II');
        $this->api()->putJson("/api/v1/clients/{$clientId}", ['first_name' => 'Ana María', 'last_name' => 'Pérez'])
            ->assertOk()->assertJsonPath('name', 'Ana María Pérez')->assertJsonPath('active', true);
    }

    public function test_sin_permiso_de_alta_no_registra(): void
    {
        $vet = $this->userInCompany($this->company, ['pets.view', 'clients.view'], 'vet-lectura');

        $this->api($vet)->postJson('/api/v1/clients', ['first_name' => 'Ana'])
            ->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->api($vet)->getJson('/api/v1/pets/options')
            ->assertForbidden()->assertJsonPath('code', 'permission_denied');
    }

    public function test_agendar_reprogramar_y_solapamiento(): void
    {
        $client = Client::factory()->create(['company_id' => $this->company->id]);
        $pet = $this->petFor($client, ['name' => 'Luna']);
        $service = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'Control', 'duration_minutes' => 20]);

        $this->api()->getJson('/api/v1/appointments/options')
            ->assertOk()
            ->assertJsonPath('services.0.duration_minutes', 20)
            ->assertJsonFragment(['id' => $this->vet->id, 'name' => $this->vet->name]);

        $id = $this->api()->postJson('/api/v1/appointments', [
            'client_id' => $client->id, 'pet_id' => $pet->id, 'service_id' => $service->id, 'veterinarian_id' => $this->vet->id,
            'date' => '2026-11-12', 'time' => '09:00', 'duration_minutes' => 20, 'reason' => 'Control anual',
        ])->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('pet.name', 'Luna')
            ->assertJsonPath('service_id', $service->id)
            ->json('id');
        $this->assertSame('appointment_assigned', UserNotification::allCompanies()->where('user_id', $this->vet->id)->value('type'));

        // Otra cita del mismo profesional a la misma hora: rechazada.
        $this->api()->postJson('/api/v1/appointments', [
            'client_id' => $client->id, 'pet_id' => $pet->id, 'veterinarian_id' => $this->vet->id,
            'date' => '2026-11-12', 'time' => '09:10', 'duration_minutes' => 30,
        ])->assertStatus(422)->assertJsonValidationErrors('time');

        // Una mascota de otro propietario no se acepta.
        $stranger = $this->petFor(Client::factory()->create(['company_id' => $this->company->id]));
        $this->api()->postJson('/api/v1/appointments', [
            'client_id' => $client->id, 'pet_id' => $stranger->id, 'date' => '2026-11-12', 'time' => '15:00', 'duration_minutes' => 30,
        ])->assertStatus(422)->assertJsonPath('errors.pet_id.0', 'La mascota no pertenece al propietario elegido.');

        // Reprogramar mandando solo la hora: conserva mascota, servicio, motivo y duración.
        $this->api()->putJson("/api/v1/appointments/{$id}", ['time' => '11:30'])
            ->assertOk()
            ->assertJsonPath('reason', 'Control anual')
            ->assertJsonPath('service_id', $service->id);
        $appointment = Appointment::find($id);
        $this->assertSame('2026-11-12 11:30', $appointment->starts_at->format('Y-m-d H:i'));
        $this->assertSame('11:50', $appointment->ends_at->format('H:i'));
        $this->assertTrue(UserNotification::allCompanies()->where('user_id', $this->vet->id)->where('type', 'appointment_rescheduled')->exists());

        $appointment->update(['status' => 'attended']);
        $this->api()->putJson("/api/v1/appointments/{$id}", ['time' => '12:00'])
            ->assertStatus(422)->assertJsonPath('code', 'appointment_closed');
    }

    public function test_sala_de_espera_sin_cita_y_asignar_profesional(): void
    {
        $client = Client::factory()->create(['company_id' => $this->company->id]);
        $pet = $this->petFor($client, ['name' => 'Copito']);
        $scheduled = $this->petFor($client, ['name' => 'Rocky']);
        Appointment::factory()->create([
            'pet_id' => $scheduled->id, 'client_id' => $client->id, 'status' => 'confirmed',
            'starts_at' => now()->setTime(15, 0), 'ends_at' => now()->setTime(15, 30),
        ]);

        $id = $this->api()->postJson('/api/v1/waiting-room', ['client_id' => $client->id, 'pet_id' => $pet->id, 'reason' => 'Cojera'])
            ->assertCreated()
            ->assertJsonPath('status', 'waiting')
            ->assertJsonPath('is_walk_in', true)
            ->json('id');

        $this->api()->getJson('/api/v1/waiting-room')
            ->assertOk()
            ->assertJsonPath('waiting.0.pet.name', 'Copito')
            ->assertJsonPath('upcoming.0.pet.name', 'Rocky')
            ->assertJsonCount(0, 'in_progress');

        $this->api()->postJson("/api/v1/appointments/{$id}/assign", ['veterinarian_id' => $this->vet->id])
            ->assertOk()->assertJsonPath('veterinarian.id', $this->vet->id);
        $this->assertSame('patient_arrived', UserNotification::allCompanies()->where('user_id', $this->vet->id)->value('type'));

        $outsider = User::factory()->create();
        $this->api()->postJson("/api/v1/appointments/{$id}/assign", ['veterinarian_id' => $outsider->id])
            ->assertStatus(422)->assertJsonValidationErrors('veterinarian_id');
    }
}
