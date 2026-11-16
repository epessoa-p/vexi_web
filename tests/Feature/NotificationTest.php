<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Client;
use App\Models\Company;
use App\Models\Consultation;
use App\Models\LabRequest;
use App\Models\PaymentMethod;
use App\Models\Pet;
use App\Models\Sale;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\Vaccination;
use App\Support\Alerts;
use App\Support\ClinicalCatalog;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Campana (§14.4): novedades personales con leído/no leído y pendientes en
 * vivo, ambos filtrados por veterinaria, plan y permisos.
 */
class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $vet;

    private User $reception;

    private Pet $pet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-11 10:00:00');

        $this->company = $this->companyWithPlan(planAttributes: ['features' => ['agenda', 'consultas', 'vacunas', 'laboratorio', 'pos']]);
        $this->vet = $this->userInCompany($this->company, [
            'appointments.view', 'consultations.view', 'lab_requests.view', 'vaccinations.view',
        ], 'veterinarian');
        $this->reception = $this->userInCompany($this->company, [
            'appointments.view', 'appointments.create', 'appointments.edit', 'sales.view', 'sales.create',
        ], 'recepcion');
        $this->pet = Pet::factory()->create(['name' => 'Firulais', 'client_id' => Client::factory()->create(['company_id' => $this->company->id])->id]);
    }

    private function inbox(User $user)
    {
        return UserNotification::allCompanies()->where('user_id', $user->id);
    }

    private function appointment(array $attributes = []): Appointment
    {
        return Appointment::factory()->create(['pet_id' => $this->pet->id, 'veterinarian_id' => $this->vet->id] + $attributes);
    }

    public function test_al_llegar_el_paciente_se_avisa_a_su_veterinario_y_no_a_quien_lo_registra(): void
    {
        $appointment = $this->appointment(['starts_at' => now()->addMinutes(10), 'ends_at' => now()->addMinutes(40), 'status' => 'confirmed']);

        $this->actingInCompany($this->reception, $this->company)
            ->post(route('appointments.transition', [$appointment, 'check_in']))->assertSessionHasNoErrors();

        $notification = $this->inbox($this->vet)->sole();
        $this->assertSame('patient_arrived', $notification->type);
        $this->assertStringContainsString('Firulais', $notification->title);
        $this->assertSame('/sala-de-espera', $notification->url);
        $this->assertSame(0, $this->inbox($this->reception)->count());

        // El globo aparece en cualquier página y al abrirla queda leída.
        $this->actingInCompany($this->vet, $this->company)->get(route('dashboard'))
            ->assertOk()->assertSee('data-bell-badge', false)
            // La novedad sin leer más el pendiente «paciente esperando».
            ->assertSee('Notificaciones: 2 pendientes', false);

        $this->actingInCompany($this->vet, $this->company)
            ->post(route('notifications.open', $notification))->assertRedirect('/sala-de-espera');
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_cita_asignada_reprogramada_y_cancelada_avisan_al_profesional(): void
    {
        $as = $this->actingInCompany($this->reception, $this->company);

        $as->post(route('appointments.store'), [
            'client_id' => $this->pet->client_id,
            'pet_id' => $this->pet->id,
            'veterinarian_id' => $this->vet->id,
            'date' => now()->addDay()->toDateString(),
            'time' => '09:00',
            'duration_minutes' => 30,
            'reason' => 'Vacuna',
        ])->assertSessionHasNoErrors();
        $appointment = Appointment::allCompanies()->latest('id')->firstOrFail();

        $as->patch(route('appointments.move', $appointment), [
            'starts_at' => now()->addDays(2)->setTime(11, 0)->toDateTimeString(),
            'ends_at' => now()->addDays(2)->setTime(11, 30)->toDateTimeString(),
        ])->assertOk();

        $as->post(route('appointments.transition', [$appointment, 'cancel']), ['cancellation_reason' => 'Viaje'])->assertSessionHasNoErrors();

        $this->assertSame(
            ['appointment_assigned', 'appointment_rescheduled', 'appointment_cancelled'],
            $this->inbox($this->vet)->orderBy('id')->pluck('type')->all(),
        );
        $this->assertStringContainsString('Viaje', $this->inbox($this->vet)->where('type', 'appointment_cancelled')->value('body'));
    }

    public function test_no_avisa_a_quien_perdio_el_permiso_ni_a_quien_ya_no_es_miembro(): void
    {
        $sinPermiso = $this->userInCompany($this->company, ['consultations.view'], 'asistente');
        $this->company->users()->updateExistingPivot($this->vet->id, ['active' => false]);

        foreach ([$sinPermiso, $this->vet] as $user) {
            $appointment = $this->appointment(['veterinarian_id' => $user->id, 'status' => 'confirmed', 'starts_at' => now(), 'ends_at' => now()->addMinutes(30)]);
            $this->actingInCompany($this->reception, $this->company)->post(route('appointments.transition', [$appointment, 'check_in']));
        }

        $this->assertSame(0, UserNotification::allCompanies()->count());
    }

    public function test_resultados_de_laboratorio_avisan_a_quien_los_pidio(): void
    {
        $lab = LabRequest::factory()->create(['pet_id' => $this->pet->id, 'requested_by' => $this->vet->id]);
        $tech = $this->userInCompany($this->company, ['lab_requests.view', 'lab_results.edit'], 'laboratorista');

        $this->actingInCompany($tech, $this->company)->put(route('lab.results.save', $lab), [
            'finish' => 1,
            'results' => [['name' => 'Hematocrito', 'value' => '45', 'unit' => '%']],
        ])->assertSessionHasNoErrors();

        $notification = $this->inbox($this->vet)->sole();
        $this->assertSame('lab_completed', $notification->type);
        $this->assertSame("/laboratorio/{$lab->id}", $notification->url);
    }

    public function test_un_abono_avisa_a_quien_ve_finanzas(): void
    {
        $owner = $this->userInCompany($this->company, ['reports.finance', 'sales.view'], 'gerencia');
        app(Tenancy::class)->runFor($this->company->id, fn () => ClinicalCatalog::seedFor($this->company));
        $cash = PaymentMethod::allCompanies()->where('company_id', $this->company->id)->where('type', 'cash')->firstOrFail();
        $sale = app(Tenancy::class)->runFor($this->company->id, fn () => Sale::create([
            'company_id' => $this->company->id, 'number' => 7, 'client_id' => $this->pet->client_id, 'user_id' => $this->reception->id,
            'status' => 'completed', 'subtotal' => 300, 'total' => 300, 'paid' => 100, 'balance' => 200,
        ]));

        $this->actingInCompany($this->reception, $this->company)
            ->post(route('sales.payments.store', $sale), ['payment_method_id' => $cash->id, 'amount' => 50])->assertSessionHasNoErrors();

        $notification = $this->inbox($owner)->sole();
        $this->assertSame('payment_received', $notification->type);
        $this->assertStringContainsString('50', $notification->title);
        $this->assertStringContainsString('saldo', $notification->body);
        $this->assertSame(0, $this->inbox($this->vet)->count());
    }

    public function test_pendientes_en_vivo_respetan_permisos_y_plan(): void
    {
        $this->appointment(['veterinarian_id' => null, 'starts_at' => now()->addDay()->setTime(9, 0), 'ends_at' => now()->addDay()->setTime(9, 30)]);
        Vaccination::factory()->create(['pet_id' => $this->pet->id, 'next_due_at' => now()->subDays(3)]);

        $keys = fn (User $user, ?Company $company = null) => app(Tenancy::class)->runFor($this->company->id,
            fn () => collect(Alerts::for($user, $company ?? $this->company))->pluck('key')->all());

        // Recepción confirma citas; el veterinario ve el atraso sanitario.
        $this->assertContains('unconfirmed', $keys($this->reception));
        $this->assertNotContains('vaccines', $keys($this->reception));
        $this->assertContains('vaccines', $keys($this->vet));
        $this->assertNotContains('unconfirmed', $keys($this->vet));

        // Sin el módulo en el plan, no hay alerta aunque haya permiso.
        Cache::flush();
        $this->company->subscription->plan->update(['features' => ['agenda']]);
        $this->assertNotContains('vaccines', $keys($this->vet, $this->company->fresh()));
    }

    public function test_revision_pendiente_sale_de_la_lista_al_agendar_cita(): void
    {
        Consultation::factory()->finished()->create([
            'pet_id' => $this->pet->id, 'started_at' => now()->subDays(10), 'next_review_at' => now()->subDay()->toDateString(),
        ]);
        // Una revisión de hace dos meses ya es historia, no alerta.
        Consultation::factory()->finished()->create([
            'pet_id' => Pet::factory()->create(['client_id' => $this->pet->client_id])->id,
            'started_at' => now()->subDays(90), 'next_review_at' => now()->subDays(60)->toDateString(),
        ]);

        $count = fn () => app(Tenancy::class)->runFor($this->company->id, fn () => Consultation::reviewDue()->count());
        $this->assertSame(1, $count());

        $this->actingInCompany($this->vet, $this->company)->get(route('consultations.index', ['review' => 'due']))
            ->assertOk()->assertSee('Revisiones pendientes')->assertSee('Firulais');

        $this->appointment(['starts_at' => now()->addDays(2)]);
        $this->assertSame(0, $count());
    }

    public function test_cada_quien_ve_solo_sus_novedades_de_la_veterinaria_activa(): void
    {
        $otra = $this->companyWithPlan();
        $otra->users()->attach($this->vet->id, ['role_id' => $this->company->getRoleForUser($this->vet)?->id, 'active' => true]);

        $mia = UserNotification::create(['company_id' => $this->company->id, 'user_id' => $this->vet->id, 'type' => 'lab_completed', 'title' => 'De esta veterinaria']);
        UserNotification::create(['company_id' => $otra->id, 'user_id' => $this->vet->id, 'type' => 'lab_completed', 'title' => 'De la otra veterinaria']);
        $ajena = UserNotification::create(['company_id' => $this->company->id, 'user_id' => $this->reception->id, 'type' => 'lab_completed', 'title' => 'De recepción']);

        $this->actingInCompany($this->vet, $this->company)->get(route('notifications.index'))
            ->assertOk()->assertSee('De esta veterinaria')->assertDontSee('De la otra veterinaria')->assertDontSee('De recepción');

        $this->actingInCompany($this->vet, $this->company)->post(route('notifications.open', $ajena))->assertNotFound();
        $this->assertNull($ajena->fresh()->read_at);

        $this->actingInCompany($this->vet, $this->company)->getJson(route('notifications.panel'))
            ->assertOk()->assertJsonPath('badge', 1);

        $this->actingInCompany($this->vet, $this->company)->post(route('notifications.read-all'))->assertRedirect();
        $this->assertNotNull($mia->fresh()->read_at);
        $this->assertSame(1, UserNotification::allCompanies()->whereNull('read_at')->where('user_id', $this->vet->id)->count());
    }

    public function test_un_enlace_manipulado_no_saca_de_la_aplicacion(): void
    {
        $notification = UserNotification::create(['company_id' => $this->company->id, 'user_id' => $this->vet->id, 'type' => 'lab_completed', 'title' => 'x', 'url' => '//malicioso.example']);

        $this->actingInCompany($this->vet, $this->company)->post(route('notifications.open', $notification))
            ->assertRedirect(route('notifications.index'));
    }

    public function test_las_leidas_viejas_se_borran_solas(): void
    {
        $vieja = UserNotification::create(['company_id' => $this->company->id, 'user_id' => $this->vet->id, 'type' => 'lab_completed', 'title' => 'vieja', 'read_at' => now()->subDays(100)]);
        $sinLeer = UserNotification::create(['company_id' => $this->company->id, 'user_id' => $this->vet->id, 'type' => 'lab_completed', 'title' => 'sin leer']);
        $sinLeer->forceFill(['created_at' => now()->subDays(100)])->save();

        Artisan::call('model:prune', ['--model' => [UserNotification::class]]);

        $this->assertNull(UserNotification::allCompanies()->find($vieja->id));
        $this->assertNotNull(UserNotification::allCompanies()->find($sinLeer->id));
    }
}
