<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use App\Support\Manual;
use App\Support\Navigation;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * El manual de usuario explica solo lo que cada persona puede abrir: el mismo
 * menú (permisos del cargo + módulos del plan) decide qué temas salen.
 */
class ManualTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_cajero_ve_solo_caja_y_ventas_y_sin_los_pasos_que_no_puede_hacer(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => array_keys(Plan::MODULES)]);
        $cashier = $this->userInCompany($company, ['sales.view', 'sales.create', 'cash.view', 'cash.create', 'clients.view'], 'cashier');

        $this->actingInCompany($cashier, $company)->get(route('manual.index'))->assertOk()
            ->assertSee('Manual de usuario')
            ->assertSee('id="cash-index"', false)
            ->assertSee('id="pos-create"', false)
            ->assertSee('id="receivables-index"', false)
            ->assertSee('Primeros pasos')
            // Fuera de su cargo: ni Finanzas, ni Clínica, ni Administración.
            ->assertDontSee('id="expenses-index"', false)
            ->assertDontSee('id="consultations-index"', false)
            ->assertDontSee('id="personal-index"', false)
            ->assertDontSee('id="companies-index"', false)
            // Ve Ventas, pero sin permiso de editar no se le explica cómo anular.
            ->assertSee('id="sales-index"', false)
            ->assertDontSee('<strong>Anular</strong>', false);
    }

    public function test_el_administrador_ve_todo_lo_de_su_plan_con_todos_sus_pasos(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => ['pos', 'caja', 'finanzas']]);
        $admin = $this->userInCompany($company, ['sales.view', 'sales.create', 'sales.edit', 'cash.view', 'cash.create', 'expenses.view', 'expenses.create', 'personal.view', 'consultations.view'], 'admin');

        $this->actingInCompany($admin, $company)->get(route('manual.index'))->assertOk()
            ->assertSee('id="expenses-index"', false)
            ->assertSee('id="personal-index"', false)
            ->assertSee('<strong>Anular</strong>', false)
            // Tiene el permiso, pero el plan no trae consultas.
            ->assertDontSee('id="consultations-index"', false);
    }

    public function test_cada_opcion_del_menu_tiene_su_tema_en_el_manual(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => array_keys(Plan::MODULES)]);
        $root = User::factory()->create(['is_super_admin' => true]);

        $routes = app(Tenancy::class)->runFor($company->id, function () use ($root, $company) {
            $this->actingAs($root);

            return collect(Navigation::for($root, $company))->flatMap(fn ($s) => array_column($s['items'], 'route'))->all();
        });

        $this->assertGreaterThan(35, count($routes), 'El superadmin con todo el plan debería ver el menú completo');
        $missing = array_diff($routes, Manual::routes(), ['manual.index']);
        $this->assertSame([], array_values($missing), 'Opciones del menú sin tema en el manual');

        foreach (Manual::routes() as $route) {
            $this->assertTrue(Route::has($route), "El manual habla de una ruta que no existe: {$route}");
        }
    }

    public function test_la_app_recibe_su_manual_con_pasos_de_la_app_y_lo_demas_como_solo_web(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => array_keys(Plan::MODULES)]);
        $vet = $this->userInCompany($company, ['appointments.view', 'pets.view', 'consultations.view', 'consultations.edit', 'expenses.view'], 'veterinarian');
        $token = $vet->createToken('test')->plainTextToken;

        $json = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $company->id])
            ->getJson('/api/v1/manual')->assertOk()->json();

        $topics = collect($json['sections'])->flatMap(fn ($s) => $s['topics'])->keyBy('id');
        $this->assertSame('agenda', $topics['appointments-index']['section']);
        $this->assertFalse($topics['appointments-index']['web_only']);
        // Sin permiso de crear citas no se le explica «Agendar».
        $this->assertStringNotContainsString('**Agendar**', implode(' ', $topics['appointments-index']['steps']));
        $this->assertStringContainsString('**Finalizar consulta**', implode(' ', $topics['consultations-index']['steps']));
        // Gastos no está en la app: se avisa que es de la web.
        $this->assertTrue($topics['expenses-index']['web_only']);
        $this->assertArrayNotHasKey('cash-index', $topics->all());
        $this->assertSame('primeros-pasos', $json['general'][0]['id']);

        // Cada sección de la app citada existe en el enum Section de Flutter (si el repo de la app está al lado).
        $shell = base_path('../vexi_movil/lib/screens/shell.dart');
        if (! is_file($shell)) {
            return;
        }
        $enum = file_get_contents($shell);
        foreach (array_unique(Manual::appSections()) as $section) {
            $this->assertMatchesRegularExpression("/^\s+{$section}\('/m", $enum, "La app no tiene la sección {$section}");
        }
    }

    public function test_el_boton_de_ayuda_lleva_al_tema_de_la_pantalla_abierta(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => ['pos', 'caja']]);
        $cashier = $this->userInCompany($company, ['sales.view', 'cash.view'], 'cashier');

        $this->actingInCompany($cashier, $company)->get(route('cash.index'))->assertOk()
            ->assertSee('href="'.route('manual.index').'#cash-index"', false);

        $this->actingInCompany($cashier, $company)->get(route('dashboard'))->assertOk()
            ->assertSee('href="'.route('manual.index').'#dashboard"', false);
    }
}
