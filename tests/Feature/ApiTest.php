<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Client;
use App\Models\Company;
use App\Models\Consultation;
use App\Models\ConsultationProcedure;
use App\Models\Hospitalization;
use App\Models\HospitalizationDose;
use App\Models\Pet;
use App\Models\Species;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\Vaccination;
use App\Models\Vaccine;
use App\Support\Hospitalizations;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * API v1 de la app móvil (ARQUITECTURA §11): token Sanctum, X-Company-Id y
 * las mismas cuatro capas que la web, con errores JSON que llevan `code`.
 */
class ApiTest extends TestCase
{
    use RefreshDatabase;

    private const VET = [
        'pets.view', 'appointments.view', 'appointments.edit', 'consultations.view', 'consultations.create', 'consultations.edit',
        'vaccinations.view', 'vaccinations.create', 'hospitalizations.view', 'hospitalizations.edit', 'products.view',
    ];

    private Company $company;

    private User $vet;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-11 10:00:00');
        $this->company = $this->companyWithPlan(planAttributes: ['name' => 'Pro', 'features' => ['agenda', 'consultas', 'vacunas', 'hospitalizacion', 'inventario']]);
        $this->vet = $this->userInCompany($this->company, self::VET, 'veterinarian');
        $this->pet = Pet::factory()->create(['name' => 'Firulais', 'client_id' => Client::factory()->create(['company_id' => $this->company->id])->id]);
    }

    /** Petición autenticada como la haría la app. */
    private function api(?User $user = null, ?Company $company = null, bool $withCompany = true)
    {
        $token = ($user ?? $this->vet)->createToken('test')->plainTextToken;
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        if ($withCompany) {
            $headers['X-Company-Id'] = (string) ($company ?? $this->company)->id;
        }

        return $this->withHeaders($headers);
    }

    public function test_login_entrega_token_y_perfil(): void
    {
        $this->vet->update(['password' => 'Secreta123']);

        $response = $this->postJson('/api/v1/auth/login', ['email' => $this->vet->email, 'password' => 'Secreta123', 'device_name' => 'Pixel 8'])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.email', $this->vet->email)
            ->assertJsonPath('company', null)
            ->assertJsonPath('companies.0.id', $this->company->id);

        $this->assertNotEmpty($response->json('token'));
        $this->assertSame('Pixel 8', PersonalAccessToken::sole()->name);

        $this->postJson('/api/v1/auth/login', ['email' => $this->vet->email, 'password' => 'mala', 'device_name' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->vet->update(['active' => false]);
        $this->postJson('/api/v1/auth/login', ['email' => $this->vet->email, 'password' => 'Secreta123', 'device_name' => 'x'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'Tu usuario está desactivado. Habla con el administrador de tu veterinaria.');
    }

    public function test_me_con_veterinaria_expone_permisos_plan_y_suscripcion(): void
    {
        $this->api()->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('company.id', $this->company->id)
            ->assertJsonPath('company.timezone', 'America/La_Paz')
            ->assertJsonPath('company.utc_offset', -240)
            ->assertJsonPath('plan.name', 'Pro')
            ->assertJsonPath('plan.features', ['agenda', 'consultas', 'vacunas', 'hospitalizacion', 'inventario'])
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.allows_write', true)
            ->assertJsonFragment(['permissions' => self::VET]);
    }

    public function test_la_hora_es_la_del_pais_de_cada_veterinaria(): void
    {
        // Sin indicar país, la veterinaria queda en Bolivia.
        $nueva = \App\Models\Company::create(['name' => 'Vet Nueva', 'slug' => 'vet-nueva-'.uniqid()]);
        $this->assertSame('BO', $nueva->fresh()->country);
        $this->assertSame('America/La_Paz', $nueva->fresh()->timezone);

        // Una de México: el perfil trae su zona y su desfase, y las horas van en su hora local.
        $this->company->update(['country' => 'MX', 'timezone' => 'America/Mexico_City']);
        $this->api()->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('company.timezone', 'America/Mexico_City')
            ->assertJsonPath('company.utc_offset', now('America/Mexico_City')->utcOffset());
        $this->assertSame('America/Mexico_City', date_default_timezone_get());
    }
    public function test_sin_token_401_y_sin_veterinaria_409(): void
    {
        $this->getJson('/api/v1/home')->assertUnauthorized();

        $this->api(withCompany: false)->getJson('/api/v1/home')
            ->assertStatus(409)->assertJsonPath('code', 'company_required');
    }

    public function test_no_entra_a_una_veterinaria_ajena(): void
    {
        $ajena = $this->companyWithPlan();

        $this->api(company: $ajena)->getJson('/api/v1/home')
            ->assertForbidden()->assertJsonPath('code', 'company_forbidden');

        $this->api()->withHeaders(['X-Company-Id' => 'abc'])->getJson('/api/v1/me')
            ->assertForbidden()->assertJsonPath('code', 'company_forbidden');
    }

    public function test_los_datos_de_otra_veterinaria_no_existen(): void
    {
        $ajena = $this->companyWithPlan();
        $mascotaAjena = Pet::factory()->create(['client_id' => Client::factory()->create(['company_id' => $ajena->id])->id]);

        $this->api()->getJson("/api/v1/pets/{$mascotaAjena->id}")->assertNotFound();
        $this->api()->getJson('/api/v1/pets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Firulais');
    }

    public function test_permiso_y_plan_responden_con_su_codigo(): void
    {
        $recepcion = $this->userInCompany($this->company, ['pets.view'], 'recepcion');
        $this->api($recepcion)->getJson('/api/v1/appointments')
            ->assertForbidden()->assertJsonPath('code', 'permission_denied')->assertJsonPath('required', ['appointments.view']);

        $this->company->subscription->plan->update(['features' => ['agenda']]);
        $this->api()->getJson('/api/v1/products')
            ->assertForbidden()->assertJsonPath('code', 'plan_module_missing');
    }

    public function test_suscripcion_vencida_solo_lectura_y_bloqueada(): void
    {
        $this->company->subscription->update(['current_period_end' => now()->subDay(), 'grace_days' => 3]);
        $appointment = Appointment::factory()->create(['pet_id' => $this->pet->id]);

        $this->api()->getJson('/api/v1/appointments?date=' . $appointment->starts_at->toDateString())->assertOk();
        $this->api()->postJson("/api/v1/appointments/{$appointment->id}/confirm")
            ->assertForbidden()->assertJsonPath('code', 'subscription_grace_readonly');

        $this->company->subscription->update(['status' => 'suspended']);
        $this->api()->getJson('/api/v1/home')->assertForbidden()->assertJsonPath('code', 'subscription_inactive');
    }

    public function test_agenda_del_dia_y_cambio_de_estado_con_aviso(): void
    {
        $other = $this->userInCompany($this->company, ['appointments.view'], 'otro-vet');
        $appointment = Appointment::factory()->create([
            'pet_id' => $this->pet->id, 'veterinarian_id' => $other->id, 'status' => 'confirmed',
            'starts_at' => now()->setTime(11, 0), 'ends_at' => now()->setTime(11, 30),
        ]);

        $this->api()->getJson('/api/v1/appointments')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pet.name', 'Firulais')
            ->assertJsonPath('data.0.actions', ['check_in', 'start', 'no_show', 'cancel']);

        $this->api()->postJson("/api/v1/appointments/{$appointment->id}/check_in")
            ->assertOk()->assertJsonPath('status', 'waiting');
        $this->assertSame('patient_arrived', UserNotification::allCompanies()->where('user_id', $other->id)->value('type'));

        $this->api()->postJson("/api/v1/appointments/{$appointment->id}/confirm")
            ->assertStatus(422)->assertJsonPath('code', 'invalid_transition');
    }

    public function test_registrar_vacuna_usa_las_reglas_de_la_web(): void
    {
        $vaccine = Vaccine::factory()->create(['company_id' => $this->company->id, 'name' => 'Séxtuple']);

        $this->api()->getJson("/api/v1/pets/{$this->pet->id}/vaccination-options")
            ->assertOk()->assertJsonPath('vaccines.0.name', 'Séxtuple')->assertJsonPath('vaccines.0.suggested_dose', 1);

        // La próxima dosis sale del protocolo (21 días entre dosis de la serie).
        $this->api()->postJson("/api/v1/pets/{$this->pet->id}/vaccinations", [
            'vaccine_id' => $vaccine->id, 'applied_at' => '2026-11-11', 'dose_number' => 1,
        ])->assertCreated()->assertJsonPath('next_due_at', '2026-12-02')->assertJsonPath('name', 'Séxtuple');

        // Una vacuna de otra especie se rechaza igual que en la web.
        $gatos = Species::factory()->create(['company_id' => $this->company->id, 'name' => 'Felino']);
        $felina = Vaccine::factory()->create(['company_id' => $this->company->id, 'name' => 'Triple felina']);
        $felina->species()->attach($gatos->id);
        $this->api()->postJson("/api/v1/pets/{$this->pet->id}/vaccinations", [
            'vaccine_id' => $felina->id, 'applied_at' => '2026-11-11', 'dose_number' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors('vaccine_id');

        $this->assertSame(1, Vaccination::allCompanies()->count());
    }

    public function test_internados_y_aplicar_una_toma(): void
    {
        $stay = Hospitalization::factory()->create(['pet_id' => $this->pet->id, 'condition' => 'critical']);
        app(Tenancy::class)->runFor($this->company->id, fn () => Hospitalizations::addTreatment($stay, [
            'medication' => 'Suero', 'dose' => '100 ml', 'route' => 'iv', 'frequency_hours' => 8,
            'starts_at' => now()->setTime(6, 0), 'ends_at' => now()->addDay()->setTime(6, 0),
        ]));

        $this->api()->getJson('/api/v1/hospitalizations')
            ->assertOk()->assertJsonPath('data.0.pet.name', 'Firulais')->assertJsonPath('data.0.overdue_doses', 1);

        $detail = $this->api()->getJson("/api/v1/hospitalizations/{$stay->id}")->assertOk();
        $dose = collect($detail->json('doses'))->firstWhere('overdue', true);
        $this->assertNotNull($dose);

        $this->api()->postJson("/api/v1/doses/{$dose['id']}/give")->assertOk()->assertJsonPath('status', 'given');
        $this->api()->postJson("/api/v1/doses/{$dose['id']}/give")->assertStatus(422);

        $this->api()->postJson("/api/v1/hospitalizations/{$stay->id}/records", ['type' => 'vitals', 'recorded_at' => now()->toDateTimeString(), 'temperature' => 38.5])
            ->assertOk()->assertJsonPath('records.0.temperature', 38.5);
        $this->assertSame('given', HospitalizationDose::allCompanies()->find($dose['id'])->status);
    }

    public function test_notificaciones_y_cierre_de_sesion(): void
    {
        $n = UserNotification::create(['company_id' => $this->company->id, 'user_id' => $this->vet->id, 'type' => 'lab_completed', 'title' => 'Resultados listos']);

        $this->api()->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('unread', 1)->assertJsonPath('data.0.title', 'Resultados listos');
        $this->api()->postJson("/api/v1/notifications/{$n->id}/read")->assertOk()->assertJsonPath('read', true);
        $this->api()->getJson('/api/v1/home')->assertOk()->assertJsonPath('unread_notifications', 0);

        // Entre peticiones de una misma prueba, Laravel recuerda el usuario del guard.
        $this->app['auth']->forgetGuards();
        $token = $this->vet->createToken('movil')->plainTextToken;
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_cambiar_contrasena_cierra_las_otras_sesiones(): void
    {
        $this->vet->update(['password' => 'Secreta123']);
        $this->vet->createToken('tablet');
        $token = $this->vet->createToken('movil')->plainTextToken;

        $this->withHeaders(['Authorization' => "Bearer {$token}"])->putJson('/api/v1/me/password', [
            'current_password' => 'mala', 'password' => 'NuevaClave1', 'password_confirmation' => 'NuevaClave1',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');

        $this->withHeaders(['Authorization' => "Bearer {$token}"])->putJson('/api/v1/me/password', [
            'current_password' => 'Secreta123', 'password' => 'NuevaClave1', 'password_confirmation' => 'NuevaClave1',
        ])->assertOk();

        $this->assertSame(['movil'], $this->vet->tokens()->pluck('name')->all());
    }
    public function test_consulta_completa_desde_la_app(): void
    {
        $this->api()->getJson('/api/v1/consultations/options')
            ->assertOk()->assertJsonPath('diagnosis_types.0.key', 'primary')->assertJsonPath('routes.0.key', 'oral');

        $id = $this->api()->postJson('/api/v1/consultations', ['client_id' => $this->pet->client_id, 'pet_id' => $this->pet->id, 'reason' => 'Vómitos'])
            ->assertCreated()->assertJsonPath('is_open', true)->assertJsonPath('form.reason', 'Vómitos')->json('id');

        // Un procedimiento cargado en la web no se pierde si la app no lo envía.
        ConsultationProcedure::create(['company_id' => $this->company->id, 'consultation_id' => $id, 'name' => 'Curación', 'cost' => 0, 'sort' => 0]);

        $this->api()->putJson("/api/v1/consultations/{$id}", [
            'temperature' => 39.2, 'weight' => 12.4, 'hydration' => 'mild',
            'diagnoses' => [['type' => 'primary', 'description' => 'Gastroenteritis']],
            'prescription' => [['medication' => 'Metoclopramida', 'dose' => '0,5 ml', 'route' => 'sc', 'frequency' => 'cada 8 h']],
        ])->assertOk()->assertJsonPath('vitals.temperature', 39.2)->assertJsonPath('form.diagnoses.0.description', 'Gastroenteritis');

        // Guardar solo un campo no borra diagnósticos ni receta.
        $this->api()->putJson("/api/v1/consultations/{$id}", ['instructions' => 'Dieta blanda'])
            ->assertOk()->assertJsonCount(1, 'diagnoses')->assertJsonCount(1, 'prescription');
        $this->assertSame(1, ConsultationProcedure::allCompanies()->where('consultation_id', $id)->count());

        // Finalizar exige diagnóstico principal; con él, cierra y pasa el peso al historial.
        $this->api()->putJson("/api/v1/consultations/{$id}", ['finish' => true])
            ->assertOk()->assertJsonPath('is_open', false)->assertJsonPath('form', null);
        $this->assertSame('12.40', (string) $this->pet->weights()->latest('id')->value('weight'));

        $this->api()->putJson("/api/v1/consultations/{$id}", ['reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('code', 'consultation_closed');

        $this->api()->postJson("/api/v1/consultations/{$id}/followups", ['treatment_status' => 'improving', 'notes' => 'Ya come'])
            ->assertCreated()->assertJsonPath('followups.0.status_label', 'Mejorando');
    }

    public function test_finalizar_sin_diagnostico_principal_se_rechaza(): void
    {
        $id = $this->api()->postJson('/api/v1/consultations', ['client_id' => $this->pet->client_id, 'pet_id' => $this->pet->id])->json('id');

        $this->api()->putJson("/api/v1/consultations/{$id}", ['finish' => true])
            ->assertStatus(422)->assertJsonValidationErrors('diagnoses');
        $this->assertTrue(Consultation::allCompanies()->find($id)->isOpen());
    }

    public function test_atender_una_cita_abre_su_consulta_una_sola_vez(): void
    {
        $appointment = Appointment::factory()->create(['pet_id' => $this->pet->id, 'status' => 'waiting', 'reason' => 'Control', 'starts_at' => now(), 'ends_at' => now()->addMinutes(30)]);

        $first = $this->api()->postJson("/api/v1/appointments/{$appointment->id}/consultation")
            ->assertCreated()->assertJsonPath('reason', 'Control')->json('id');
        $this->assertSame('in_progress', $appointment->fresh()->status);

        $this->api()->postJson("/api/v1/appointments/{$appointment->id}/consultation")->assertOk()->assertJsonPath('id', $first);

        $cancelled = Appointment::factory()->create(['pet_id' => $this->pet->id, 'status' => 'cancelled']);
        $this->api()->postJson("/api/v1/appointments/{$cancelled->id}/consultation")->assertStatus(422);
    }
}
