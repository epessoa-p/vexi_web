<?php

namespace Tests\Feature;

use App\Models\Cargo;
use App\Models\Personal;
use App\Models\User;
use App\Support\Navigation;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Menú por secciones y cabecera: Usuarios es del operador, Inventario y
 * Compras van por separado y la cabecera dice quién está conectado.
 */
class NavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_usuarios_es_solo_del_superadmin_y_las_secciones_van_separadas(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => ['inventario', 'compras', 'comisiones', 'finanzas']]);
        $admin = $this->userInCompany($company, ['users.view', 'users.create', 'personal.view', 'products.view', 'purchases.view', 'suppliers.view', 'commissions.view', 'expenses.view'], 'admin');

        $sections = app(Tenancy::class)->runFor($company->id, function () use ($admin, $company) {
            $this->actingAs($admin);

            return collect(Navigation::for($admin, $company))->keyBy('key');
        });

        $labels = fn (string $key) => collect($sections[$key]['items'] ?? [])->pluck('label')->all();
        $this->assertSame(['Productos'], $labels('inventario'));
        $this->assertSame(['Compras', 'Cuentas por pagar', 'Proveedores'], $labels('compras'));
        $this->assertSame(['Comisiones'], $labels('comisiones'));
        $this->assertNotContains('Comisiones', $labels('finanzas'));
        $this->assertNotContains('Usuarios', $labels('administracion'));
        $this->assertArrayNotHasKey('plataforma', $sections->all());

        // Aunque tenga el permiso, la pantalla de usuarios es del operador.
        $this->actingInCompany($admin, $company)->get(route('users.index'))->assertForbidden();

        $root = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($root)->get(route('users.index'))->assertOk();
    }

    public function test_la_cabecera_muestra_cargo_y_nombre_y_no_el_plan_al_dia(): void
    {
        $company = $this->companyWithPlan(companyAttributes: ['name' => 'Veterinaria Sol']);
        $user = $this->userInCompany($company, [], 'veterinarian');
        app(Tenancy::class)->runFor($company->id, function () use ($user) {
            $cargo = Cargo::create(['name' => 'Médica veterinaria']);
            Personal::create(['user_id' => $user->id, 'cargo_id' => $cargo->id, 'full_name' => 'Paula Rojas', 'active' => true]);
        });

        $this->actingInCompany($user, $company)->get(route('dashboard'))->assertOk()
            ->assertSee('Médica veterinaria')
            ->assertSee('Paula Rojas')
            ->assertDontSee('Overview')
            ->assertDontSee('Al día')
            // ☰ en la computadora (oculta la barra lateral) y en el celular (abre el panel).
            ->assertSee('id="sidebarToggle"', false)
            ->assertSee('data-bs-target="#appSidebarMobile"', false);
    }
    public function test_el_logo_de_vexi_aparece_en_el_login_y_cuando_la_veterinaria_no_subio_el_suyo(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('images/brand/vexi-logo.png');

        $company = $this->companyWithPlan(companyAttributes: ['name' => 'Veterinaria Sol', 'logo' => null]);
        $this->assertStringEndsWith('images/brand/vexi-logo.png', $company->logo_url);
        $this->assertStringStartsWith('data:image/png;base64,', $company->logoDataUri());

        $user = $this->userInCompany($company, [], 'veterinarian');
        $this->actingInCompany($user, $company)->get(route('dashboard'))->assertOk()
            ->assertSee('images/brand/vexi-mark.png')
            ->assertSee('Veterinaria Sol');

        // El superadmin sin veterinaria elegida ve el logo de Vexi.
        $root = \App\Models\User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($root)->get(route('dashboard'))->assertOk()->assertSee('images/brand/vexi-wordmark.png');
    }
}
