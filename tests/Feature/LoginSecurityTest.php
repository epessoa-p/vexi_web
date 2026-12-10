<?php

namespace Tests\Feature;

use App\Models\LoginLock;
use App\Models\Personal;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Bloqueo por intentos fallidos: por cuenta y por conexión (IP). Mientras dura,
 * ni la contraseña correcta deja entrar, y el botón sale desactivado.
 */
class LoginSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $company = $this->companyWithPlan();
        $this->user = $this->userInCompany($company, [], 'veterinarian');
        $this->user->update(['email' => 'ana@vet.test', 'password' => Hash::make('Correcta123')]);
    }

    private function webLogin(string $email, string $password, string $ip = '10.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from(route('login'))
            ->post(route('login.store'), ['email' => $email, 'password' => $password]);
    }

    public function test_cinco_fallos_bloquean_la_cuenta_aunque_despues_acierte(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->webLogin('ana@vet.test', 'mala-'.$i)->assertSessionHasErrors('email');
        }
        // Avisa cuando quedan pocos intentos.
        $this->webLogin('ANA@vet.test', 'mala-4')->assertSessionHasErrors(['email' => 'Las credenciales no son válidas. Te queda 1 intento antes de que la cuenta se bloquee por seguridad.']);
        $this->webLogin('ana@vet.test', 'mala-5');

        $this->assertTrue(LoginLock::where('type', 'account')->where('key', 'ana@vet.test')->first()->isLocked());

        // Con la contraseña correcta tampoco entra mientras dure el bloqueo.
        $this->webLogin('ana@vet.test', 'Correcta123')->assertSessionHasErrors('email');
        $this->assertGuest();

        // La pantalla de login sale con el botón desactivado y la cuenta regresiva.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->withSession(['_old_input' => ['email' => 'ana@vet.test']])
            ->get(route('login'))->assertOk()
            ->assertSee('id="loginLock"', false)
            ->assertSee('data-reason="account"', false)
            ->assertSee('id="loginButton" disabled', false);

        // Pasado el bloqueo, entra y el contador vuelve a cero.
        $this->travel(16)->minutes();
        $this->webLogin('ana@vet.test', 'Correcta123');
        $this->assertAuthenticatedAs($this->user);
        $this->assertNull(LoginLock::where('type', 'account')->where('key', 'ana@vet.test')->first());
    }

    public function test_un_segundo_bloqueo_dura_el_doble(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->webLogin('ana@vet.test', 'mala-clave');
        }
        $this->travel(16)->minutes();
        for ($i = 0; $i < 5; $i++) {
            $this->webLogin('ana@vet.test', 'mala-clave');
        }

        $lock = LoginLock::where('type', 'account')->where('key', 'ana@vet.test')->first();
        $this->assertSame(2, $lock->lockouts);
        $this->assertEqualsWithDelta(30, now()->diffInMinutes($lock->locked_until), 1);
    }

    public function test_muchos_fallos_desde_una_ip_la_bloquean_para_cualquier_cuenta(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->webLogin("intruso{$i}@x.test", 'mala-clave', '203.0.113.9');
        }

        // Desde esa IP ni la cuenta correcta entra; desde otra, sí.
        $this->webLogin('ana@vet.test', 'Correcta123', '203.0.113.9')->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get(route('login'))
            ->assertSee('data-reason="ip"', false)->assertSee('id="loginButton" disabled', false);

        $this->webLogin('ana@vet.test', 'Correcta123', '198.51.100.7');
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_la_api_responde_429_con_los_segundos_que_faltan(): void
    {
        $body = ['email' => 'ana@vet.test', 'password' => 'mala', 'device_name' => 'test'];
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/login', $body)->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', $body)->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'El correo o la contraseña no son correctos. Te queda 1 intento antes de que la cuenta se bloquee.');
        $this->postJson('/api/v1/auth/login', $body)->assertStatus(429)->assertJsonPath('code', 'login_locked');

        $response = $this->postJson('/api/v1/auth/login', ['password' => 'Correcta123'] + $body)
            ->assertStatus(429)
            ->assertJsonPath('code', 'login_locked')
            ->assertJsonPath('reason', 'account')
            ->assertHeader('Retry-After');
        $this->assertGreaterThan(800, $response->json('retry_after'));
    }

    public function test_el_administrador_desbloquea_desde_personal(): void
    {
        $company = $this->user->companies()->first();
        app(Tenancy::class)->runFor($company->id, fn () => Personal::create(['user_id' => $this->user->id, 'full_name' => 'Ana Vet', 'email' => 'ana@vet.test', 'active' => true]));
        for ($i = 0; $i < 5; $i++) {
            $this->webLogin('ana@vet.test', 'mala-clave');
        }

        $admin = $this->userInCompany($company, ['personal.view', 'personal.edit'], 'admin');
        $personal = app(Tenancy::class)->runFor($company->id, fn () => Personal::where('user_id', $this->user->id)->first());

        $this->actingInCompany($admin, $company)->get(route('personal.index'))->assertOk()
            ->assertSee('Bloqueado')->assertSee(route('personal.unlock', $personal), false);
        $this->actingInCompany($admin, $company)->post(route('personal.unlock', $personal))->assertSessionHas('success');

        $this->assertNull(LoginLock::active()->where('key', 'ana@vet.test')->first());
    }

    public function test_el_superadmin_ve_y_quita_bloqueos(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->webLogin("x{$i}@x.test", 'mala-clave', '203.0.113.9');
        }
        $root = User::factory()->create(['is_super_admin' => true]);
        $lock = LoginLock::active()->where('type', 'ip')->firstOrFail();

        $this->actingAs($root)->get(route('login-locks.index'))->assertOk()->assertSee('203.0.113.9');
        $this->actingAs($root)->delete(route('login-locks.destroy', $lock))->assertSessionHas('success');
        $this->assertNull(LoginLock::active()->where('type', 'ip')->first());

        // Una veterinaria no entra a esta pantalla.
        $admin = $this->userInCompany($this->user->companies()->first(), ['personal.view'], 'admin');
        $this->actingAs($admin)->get(route('login-locks.index'))->assertForbidden();
    }
}
