<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Caja;
use App\Models\CashSession;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\CommissionSettlement;
use App\Models\Company;
use App\Models\Consultation;
use App\Models\Expense;
use App\Models\FinanceAccount;
use App\Models\PaymentMethod;
use App\Models\Pet;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Service;
use App\Models\User;
use App\Support\ClinicalCatalog;
use App\Support\Stock;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Comisiones (MODULO-COMISIONES.md §13) y su pago como gasto de Finanzas.
 */
class CommissionTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = [
        'sales.view', 'sales.create', 'sales.edit', 'cash.view', 'cash.create',
        'commissions.view', 'commissions.create', 'commissions.edit',
        'commission_rules.view', 'commission_rules.create', 'commission_rules.edit', 'commission_rules.delete',
        'expenses.view', 'expenses.create', 'expenses.delete', 'accounts.view', 'accounts.create',
    ];

    private Company $company;

    private User $owner;

    private User $ana;

    private User $luis;

    private Branch $branch;

    private CashSession $session;

    private PaymentMethod $cash;

    private Service $cut;

    private Service $keratin;

    private Product $shampoo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->companyWithPlan(planAttributes: ['features' => ['pos', 'caja', 'finanzas', 'comisiones', 'inventario', 'consultas']]);
        $this->owner = $this->userInCompany($this->company, self::OWNER, 'dueno');
        $this->ana = $this->userInCompany($this->company, [], 'estilista');
        $this->ana->update(['name' => 'Ana Pérez']);
        $this->luis = $this->userInCompany($this->company, [], 'estilista');
        $this->luis->update(['name' => 'Luis Rojas']);

        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
        $caja = Caja::create(['company_id' => $this->company->id, 'branch_id' => $this->branch->id, 'name' => 'Caja 1', 'active' => true]);
        $this->inTenant(fn () => ClinicalCatalog::seedFor($this->company));
        $this->cash = PaymentMethod::allCompanies()->where('company_id', $this->company->id)->where('type', 'cash')->firstOrFail();

        $this->cut = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'Corte', 'price' => 100]);
        $this->keratin = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'Alisado keratina', 'price' => 600]);
        $this->shampoo = Product::factory()->create(['company_id' => $this->company->id, 'name' => 'Shampoo', 'sale_price' => 80, 'track_batches' => false]);
        $this->inTenant(fn () => Stock::receive($this->shampoo, $this->branch, 20, 'initial'));

        $this->as()->post(route('cash.open', $caja), ['opening_amount' => 2000])->assertSessionHasNoErrors();
        $this->session = CashSession::allCompanies()->where('status', 'open')->firstOrFail();
    }

    private function as(?User $user = null)
    {
        $this->flushHeaders();

        return $this->actingInCompany($user ?? $this->owner, $this->company);
    }

    private function inTenant(callable $callback): mixed
    {
        return app(Tenancy::class)->runFor($this->company->id, $callback);
    }

    /** Las reglas del ejemplo de la especificación (A–E). */
    private function exampleRules(): void
    {
        foreach ([
            ['user_id' => null, 'applies_to' => 'servicios', 'type' => 'porcentaje', 'value' => 40],                                         // A
            ['user_id' => null, 'applies_to' => 'productos', 'type' => 'porcentaje', 'value' => 10],                                         // B
            ['user_id' => null, 'applies_to' => 'servicio', 'service_id' => $this->keratin->id, 'type' => 'porcentaje', 'value' => 30],      // C
            ['user_id' => $this->ana->id, 'applies_to' => 'servicios', 'type' => 'porcentaje', 'value' => 45],                               // D
            ['user_id' => $this->ana->id, 'applies_to' => 'servicio', 'service_id' => $this->keratin->id, 'type' => 'monto_fijo', 'value' => 150], // E
        ] as $rule) {
            $this->as()->post(route('commission-rules.store'), $rule)->assertSessionHasNoErrors();
        }
    }

    /** La venta del ejemplo: corte Ana, alisado Ana, alisado Luis, 2 shampoo Luis; descuento general 50. */
    private function exampleSale(): Sale
    {
        $this->as()->post(route('pos.store'), [
            'cash_session_id' => $this->session->id,
            'professional_id' => $this->ana->id,
            'discount' => 50,
            'items' => [
                ['type' => 'service', 'service_id' => $this->cut->id, 'description' => 'Corte', 'quantity' => 1, 'unit_price' => 100],
                ['type' => 'service', 'service_id' => $this->keratin->id, 'description' => 'Alisado keratina', 'quantity' => 1, 'unit_price' => 600],
                ['type' => 'service', 'service_id' => $this->keratin->id, 'description' => 'Alisado keratina', 'quantity' => 1, 'unit_price' => 600, 'professional_id' => $this->luis->id],
                ['type' => 'product', 'product_id' => $this->shampoo->id, 'description' => 'Shampoo', 'quantity' => 2, 'unit_price' => 80, 'professional_id' => $this->luis->id],
                ['type' => 'other', 'description' => 'Bolsa', 'quantity' => 1, 'unit_price' => 5, 'professional_id' => $this->luis->id],
            ],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 1415]],
        ])->assertSessionHasNoErrors();

        return Sale::allCompanies()->latest('id')->firstOrFail();
    }

    private function commissionsOf(Sale $sale)
    {
        return Commission::allCompanies()->where('sale_id', $sale->id)->where('kind', 'devengada')->orderBy('id')->get();
    }

    public function test_gana_la_regla_mas_especifica_y_lo_devengado_no_cambia(): void
    {
        $this->exampleRules();
        $sale = $this->exampleSale();

        $rows = $this->commissionsOf($sale);
        // Corte Ana → D (45 %), alisado Ana → E (150 fijo), alisado Luis → C (30 %), shampoo Luis → B (10 % de 160).
        $this->assertSame(['45.00', '150.00', '180.00', '16.00'], $rows->pluck('amount')->all());
        $this->assertSame([$this->ana->id, $this->ana->id, $this->luis->id, $this->luis->id], $rows->pluck('user_id')->all());
        // El descuento general no reduce la base; la «Bolsa» (otro) no tiene regla: no genera comisión.
        $this->assertSame('160.00', $rows[3]->base);
        $this->assertCount(4, $rows);

        // Cambiar o borrar una regla no altera lo ya devengado.
        $d = CommissionRule::allCompanies()->where('user_id', $this->ana->id)->where('applies_to', 'servicios')->firstOrFail();
        $this->as()->put(route('commission-rules.update', $d), ['user_id' => $this->ana->id, 'applies_to' => 'servicios', 'type' => 'porcentaje', 'value' => 50, 'active' => 1])
            ->assertSessionHasNoErrors();
        $this->as()->delete(route('commission-rules.destroy', CommissionRule::allCompanies()->where('applies_to', 'productos')->firstOrFail()))->assertSessionHasNoErrors();
        $rows = $this->commissionsOf($sale);
        $this->assertSame('45.00', $rows[0]->amount);
        $this->assertSame('45.00', $rows[0]->value);
        $this->assertSame('16.00', $rows[3]->amount);
        $this->assertNull($rows[3]->commission_rule_id);

        // No dos reglas activas iguales; un porcentaje no pasa de 100.
        $this->as()->post(route('commission-rules.store'), ['applies_to' => 'servicios', 'type' => 'porcentaje', 'value' => 20])->assertSessionHasErrors('applies_to');
        $this->as()->post(route('commission-rules.store'), ['applies_to' => 'consultas', 'type' => 'porcentaje', 'value' => 120])->assertSessionHasErrors('value');

        $this->as()->get(route('commission-rules.index'))->assertOk()->assertSee('Alisado keratina');
    }

    public function test_sin_regla_o_sin_profesional_no_hay_comision_y_la_consulta_va_a_su_veterinario(): void
    {
        // Sin reglas: nada.
        $sale = $this->exampleSale();
        $this->assertCount(0, $this->commissionsOf($sale));

        $this->as()->post(route('commission-rules.store'), ['applies_to' => 'consultas', 'type' => 'porcentaje', 'value' => 20])->assertSessionHasNoErrors();
        $this->as()->post(route('commission-rules.store'), ['applies_to' => 'servicios', 'type' => 'porcentaje', 'value' => 10])->assertSessionHasNoErrors();

        // La consulta se cobra y su comisión va al veterinario que la atendió, aunque la venta no indique a nadie.
        $client = \App\Models\Client::factory()->create(['company_id' => $this->company->id]);
        $pet = Pet::factory()->create(['company_id' => $this->company->id, 'client_id' => $client->id]);
        $consultation = Consultation::factory()->finished()->create(['pet_id' => $pet->id, 'veterinarian_id' => $this->luis->id]);
        $this->as()->post(route('pos.store'), [
            'cash_session_id' => $this->session->id, 'client_id' => $pet->client_id, 'pet_id' => $pet->id,
            'items' => [
                ['type' => 'consultation', 'consultation_id' => $consultation->id, 'description' => 'Consulta', 'quantity' => 1, 'unit_price' => 150],
                ['type' => 'service', 'service_id' => $this->cut->id, 'description' => 'Corte', 'quantity' => 1, 'unit_price' => 100],
            ],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 250]],
        ])->assertSessionHasNoErrors();

        $rows = $this->commissionsOf(Sale::allCompanies()->latest('id')->firstOrFail());
        $this->assertCount(1, $rows);   // el corte no tiene profesional
        $this->assertSame($this->luis->id, $rows[0]->user_id);
        $this->assertSame('30.00', $rows[0]->amount);
    }

    public function test_liquidar_paga_como_gasto_numera_y_no_paga_dos_veces(): void
    {
        $this->exampleRules();
        $this->exampleSale();
        $bank = $this->inTenant(fn () => FinanceAccount::create(['name' => 'Banco', 'type' => 'banco', 'balance' => 0, 'opening_balance' => 0]));
        $this->inTenant(fn () => \App\Support\Treasury::move($bank, 'ingreso', 1000, 'Saldo inicial', ['origin' => 'apertura']));

        $period = ['period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->toDateString()];
        // Sin elegir de dónde sale el dinero, no se paga.
        $this->as()->post(route('commissions.settle', $this->ana), $period)->assertSessionHasErrors('source');
        $this->as()->post(route('commissions.settle', $this->ana), $period + ['source' => 'account', 'finance_account_id' => $bank->id])->assertSessionHasNoErrors();

        $settlement = CommissionSettlement::allCompanies()->firstOrFail();
        $this->assertSame('L-000001', $settlement->code);
        $this->assertSame('195.00', $settlement->total);
        $this->assertSame(2, $settlement->commissions_count);
        $this->assertSame('805.00', $bank->fresh()->balance);

        $expense = Expense::allCompanies()->findOrFail($settlement->expense_id);
        $this->assertSame('Comisiones', $expense->category->name);
        $this->assertSame('personal', $expense->category->group);
        $this->assertSame($this->ana->id, $expense->personal->user_id);
        $this->assertSame("Liquidación L-000001 · Ana Pérez", $expense->concept);

        // Ya no hay nada pendiente de Ana; Luis sigue debiéndose.
        $this->as()->post(route('commissions.settle', $this->ana), $period + ['source' => 'account', 'finance_account_id' => $bank->id])
            ->assertSessionHasErrors('period_start');
        $this->as()->post(route('commissions.settle', $this->luis), $period + ['source' => 'cash', 'cash_session_id' => $this->session->id])->assertSessionHasNoErrors();
        $this->assertSame('L-000002', CommissionSettlement::allCompanies()->latest('id')->first()->code);

        // El gasto de una liquidación no se anula suelto.
        $this->as()->post(route('expenses.cancel', $expense), ['cancel_reason' => 'X'])->assertSessionHasErrors('cancel_reason');
        // Anular la liquidación devuelve el dinero y deja sus comisiones pendientes otra vez.
        $this->as()->post(route('commissions.settlement.cancel', $settlement), ['cancel_reason' => 'Se pagó de más'])->assertSessionHasNoErrors();
        $this->assertSame('1000.00', $bank->fresh()->balance);
        $this->assertSame('anulado', $expense->fresh()->status);
        $this->assertSame(2, Commission::allCompanies()->where('user_id', $this->ana->id)->whereNull('commission_settlement_id')->count());

        $this->as()->get(route('commissions.index'))->assertOk()->assertSee('Comisiones por pagar')->assertSee('Ana Pérez');
        $this->as()->get(route('commissions.settlement', $settlement))->assertOk()->assertSee('L-000001');
        $this->as()->get(route('commissions.professional', $this->ana))->assertOk()->assertSee('Pagar liquidación');
        $this->as()->get(route('expenses.index', ['tab' => 'personal']))->assertOk()->assertSee('Comisiones por pagar');
    }

    public function test_anular_o_devolver_borra_lo_pendiente_y_ajusta_en_negativo_lo_pagado(): void
    {
        $this->exampleRules();
        $sale = $this->exampleSale();
        $period = ['period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->toDateString()];
        $this->as()->post(route('commissions.settle', $this->ana), $period + ['source' => 'cash', 'cash_session_id' => $this->session->id])->assertSessionHasNoErrors();

        // Devolver 1 de los 2 shampoo (de Luis, pendiente): ajuste −8.
        $shampooItem = $sale->items()->allCompanies()->where('product_id', $this->shampoo->id)->firstOrFail();
        $this->as()->post(route('sales.return', $sale), ['quantities' => [$shampooItem->id => 1], 'payment_method_id' => $this->cash->id, 'cash_session_id' => $this->session->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('-8.00', Commission::allCompanies()->where('kind', 'ajuste')->where('user_id', $this->luis->id)->value('amount'));

        // Anular: lo pendiente (Luis) desaparece; lo pagado (Ana, 195) queda y se ajusta en −195.
        $this->as()->post(route('sales.cancel', $sale), ['cancel_reason' => 'Error', 'payment_method_id' => $this->cash->id, 'cash_session_id' => $this->session->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, '2 comisiones ya liquidadas'));
        $this->assertSame(0, Commission::allCompanies()->where('user_id', $this->luis->id)->count());
        $this->assertSame(2, Commission::allCompanies()->where('user_id', $this->ana->id)->whereNotNull('commission_settlement_id')->count());
        $this->assertSame(-195.0, (float) Commission::allCompanies()->where('user_id', $this->ana->id)->whereNull('commission_settlement_id')->sum('amount'));

        // Con el saldo negativo no se paga: se descuenta en la próxima.
        $this->as()->post(route('commissions.settle', $this->ana), $period + ['source' => 'cash', 'cash_session_id' => $this->session->id])
            ->assertSessionHasErrors('period_start');
    }

    public function test_cada_profesional_ve_solo_lo_suyo(): void
    {
        $this->exampleRules();
        $this->exampleSale();

        $this->as($this->ana)->get(route('my-commissions'))->assertOk()->assertSee('Alisado keratina')->assertSee('195.00')->assertDontSee('Shampoo');
        // Sin permisos, no entra a las comisiones de los demás.
        $this->as($this->ana)->get(route('commissions.professional', $this->luis))->assertForbidden();

        $this->app['auth']->forgetGuards();
        $token = $this->luis->createToken('t')->plainTextToken;
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $this->company->id])
            ->getJson('/api/v1/me/commissions')->assertOk()
            ->assertJsonPath('user.id', $this->luis->id)
            ->assertJsonPath('earned', 196)
            ->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/commissions/pending')->assertForbidden();
    }

    public function test_sin_el_modulo_en_el_plan_cobrar_no_genera_comisiones(): void
    {
        $this->exampleRules();
        $this->company->subscription->plan->update(['features' => ['pos', 'caja', 'inventario']]);
        $this->company->refresh();

        $sale = $this->exampleSale();
        $this->assertCount(0, $this->commissionsOf($sale));
        $this->as()->get(route('commissions.index'))->assertForbidden();
    }
}
