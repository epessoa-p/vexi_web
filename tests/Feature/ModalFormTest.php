<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Formularios cortos en modal (resources/js/modal-forms.js) y selects con
 * buscador: el modal envía por fetch y recibe JSON en vez de redirecciones.
 */
class ModalFormTest extends TestCase
{
    use RefreshDatabase;

    private const MODAL = ['X-Modal-Form' => '1', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    public function test_el_modal_recibe_errores_de_validacion_y_luego_a_donde_ir(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => ['compras']]);
        $user = $this->userInCompany($company, ['suppliers.view', 'suppliers.create'], 'admin');

        $this->actingInCompany($user, $company)->withHeaders(self::MODAL)
            ->post(route('suppliers.store'), ['name' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $response = $this->actingInCompany($user, $company)->withHeaders(self::MODAL)
            ->post(route('suppliers.store'), ['name' => 'Distribuidora Sur', 'active' => '1'])
            ->assertOk();
        $supplier = app(Tenancy::class)->runFor($company->id, fn () => Supplier::where('name', 'Distribuidora Sur')->firstOrFail());
        $response->assertJson(['redirect' => route('suppliers.show', $supplier)]);
        // El «guardado» queda para la página a la que se va.
        $response->assertSessionHas('success');
    }

    public function test_desde_otro_formulario_lo_creado_vuelve_para_elegirlo(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => ['compras']]);
        $user = $this->userInCompany($company, ['suppliers.view', 'suppliers.create', 'purchases.create'], 'admin');

        $this->actingInCompany($user, $company)->withHeaders(self::MODAL + ['X-Modal-Pick' => '1'])
            ->post(route('suppliers.store', ['return' => 'purchase']), ['name' => 'Agrovet', 'active' => '1'])
            ->assertCreated()
            ->assertJson(['label' => 'Agrovet']);

        // El enlace de la compra abre el modal y apunta al select de proveedor.
        $this->actingInCompany($user, $company)->get(route('purchases.create'))->assertOk()
            ->assertSee('data-modal-pick="select[name=\'supplier_id\']"', false)
            ->assertSee('<select data-search', false);
    }

    public function test_un_back_con_errores_vuelve_como_422_y_no_queda_en_la_sesion(): void
    {
        Route::middleware('web')->post('/_prueba-modal', fn () => back()->withErrors(['error' => 'No se pudo guardar.']));

        $this->withHeaders(self::MODAL)->post('/_prueba-modal')
            ->assertStatus(422)
            ->assertJsonPath('errors.error.0', 'No se pudo guardar.')
            ->assertSessionMissing('errors');

        // Sin el header, la redirección de siempre.
        $this->flushHeaders()->from('/login')->post('/_prueba-modal')->assertRedirect('/login');
    }

    public function test_los_formularios_cortos_se_abren_en_modal(): void
    {
        $company = $this->companyWithPlan(planAttributes: ['features' => ['caja', 'vacunas', 'compras']]);
        $admin = $this->userInCompany($company, [
            'branches.view', 'branches.create', 'cajas.view', 'cajas.create', 'services.view', 'services.create',
            'suppliers.view', 'suppliers.create', 'vaccines.view', 'vaccines.create',
        ], 'admin');

        foreach (['branches', 'cajas', 'services', 'suppliers', 'vaccines'] as $resource) {
            $this->actingInCompany($admin, $company)->get(route("{$resource}.index"))->assertOk()
                ->assertSee('href="'.route("{$resource}.create").'" data-modal', false);
            $this->actingInCompany($admin, $company)->get(route("{$resource}.create"))->assertOk()
                ->assertSee('data-modal-form', false);
        }
    }
}
