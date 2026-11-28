<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Caja;
use App\Models\CashSession;
use App\Models\Client;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\Service;
use App\Models\User;
use App\Support\ClinicalCatalog;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Para el dueño desde la app: resumen económico, indicadores del inicio,
 * deudores y registro de abonos con las reglas de la web.
 */
class ApiReceivableTest extends TestCase
{
    use RefreshDatabase;

    private const DUENO = ['sales.view', 'sales.create', 'cash.view', 'cash.create', 'reports.view', 'reports.finance', 'clients.view'];

    private Company $company;

    private User $user;

    private CashSession $session;

    private PaymentMethod $cash;

    private PaymentMethod $transfer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->companyWithPlan(
            companyAttributes: ['name' => 'Vet Sol'],
            planAttributes: ['features' => ['pos', 'caja', 'estadisticas']],
        );
        $this->user = $this->userInCompany($this->company, self::DUENO, 'dueno');
        $branch = Branch::factory()->create(['company_id' => $this->company->id]);
        $caja = Caja::create(['company_id' => $this->company->id, 'branch_id' => $branch->id, 'name' => 'Caja 1', 'active' => true]);

        app(Tenancy::class)->runFor($this->company->id, fn () => ClinicalCatalog::seedFor($this->company));
        $this->cash = PaymentMethod::allCompanies()->where('company_id', $this->company->id)->where('type', 'cash')->firstOrFail();
        $this->transfer = PaymentMethod::allCompanies()->where('company_id', $this->company->id)->where('type', 'transfer')->firstOrFail();

        $this->actingInCompany($this->user, $this->company)->post(route('cash.open', $caja), ['opening_amount' => 0])->assertSessionHasNoErrors();
        $this->session = CashSession::allCompanies()->where('status', 'open')->firstOrFail();
    }

    private function api(?User $user = null)
    {
        $this->app['auth']->forgetGuards();
        $token = ($user ?? $this->user)->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $this->company->id]);
    }

    /** Venta por la web: total `$total`, cobrado `$paid` en efectivo. */
    private function sale(float $total, float $paid, ?Client $client = null, ?Service $service = null): Sale
    {
        $this->app['auth']->forgetGuards();
        $this->actingInCompany($this->user, $this->company)->post(route('pos.store'), array_filter([
            'cash_session_id' => $this->session->id,
            'client_id' => $client?->id,
            'due_date' => $client ? now()->addWeek()->toDateString() : null,
            'items' => [$service
                ? ['type' => 'service', 'service_id' => $service->id, 'description' => $service->name, 'quantity' => 1, 'unit_price' => $total]
                : ['type' => 'other', 'description' => 'Cirugía', 'quantity' => 1, 'unit_price' => $total]],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => $paid]],
        ]))->assertSessionHasNoErrors();

        return Sale::allCompanies()->latest('id')->firstOrFail();
    }

    public function test_deudores_y_abono_con_las_reglas_de_la_web(): void
    {
        $client = Client::factory()->create(['company_id' => $this->company->id, 'first_name' => 'Ana', 'whatsapp' => '+591 700 11 222']);
        $old = $this->sale(500, 200, $client);
        $this->sale(150, 50, $client);
        // La primera venció la semana pasada.
        Sale::allCompanies()->whereKey($old->id)->update(['due_date' => now()->subWeek()->toDateString()]);

        $this->api()->getJson('/api/v1/receivables')->assertOk()
            ->assertJsonPath('total', 400)
            ->assertJsonPath('overdue_total', 300)
            ->assertJsonPath('data.0.client.id', $client->id)
            ->assertJsonPath('data.0.balance', 400)
            ->assertJsonPath('data.0.overdue_balance', 300)
            ->assertJsonPath('data.0.sales_count', 2)
            ->assertJsonPath('data.0.whatsapp_reminder', fn ($url) => str_starts_with($url, 'https://wa.me/59170011222?text=')
                && str_contains(rawurldecode($url), 'saldo pendiente de') && str_contains(rawurldecode($url), 'en Vet Sol'));
        $this->api()->getJson('/api/v1/receivables?overdue=1&q=Ana')->assertOk()->assertJsonCount(1, 'data');
        $this->api()->getJson('/api/v1/receivables?q=Nadie')->assertOk()->assertJsonCount(0, 'data');

        $this->api()->getJson("/api/v1/clients/{$client->id}/receivables")->assertOk()
            ->assertJsonPath('balance', 400)
            ->assertJsonPath('sales.0.id', $old->id)          // la vencida primero
            ->assertJsonPath('sales.0.overdue', true)
            ->assertJsonPath('sales.0.paid', 200)
            ->assertJsonPath('sales.0.items.0.description', 'Cirugía')
            ->assertJsonPath('sales.0.payments.0.method', $this->cash->name);

        $this->api()->getJson('/api/v1/payments/options')->assertOk()
            ->assertJsonPath('cash_enabled', true)
            ->assertJsonPath('sessions.0', ['id' => $this->session->id, 'name' => 'Caja 1'])
            ->assertJsonFragment(['id' => $this->transfer->id, 'requires_reference' => true]);

        // Reglas de la web: referencia, saldo y caja abierta.
        $pay = fn (array $data) => $this->api()->postJson("/api/v1/sales/{$old->id}/payments", $data);
        $pay(['payment_method_id' => $this->transfer->id, 'amount' => 50, 'cash_session_id' => $this->session->id])
            ->assertUnprocessable()->assertJsonPath('errors.reference.0', "El pago con {$this->transfer->name} necesita un número de referencia.");
        $pay(['payment_method_id' => $this->cash->id, 'amount' => 301, 'cash_session_id' => $this->session->id])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $pay(['payment_method_id' => $this->cash->id, 'amount' => 100])
            ->assertUnprocessable()->assertJsonPath('errors.cash_session_id.0', 'Abre una caja para registrar cobros y pagos.');

        $pay(['payment_method_id' => $this->cash->id, 'amount' => 100, 'cash_session_id' => $this->session->id])
            ->assertCreated()
            ->assertJsonPath('amount', 100)
            ->assertJsonPath('sale.balance', 200)
            ->assertJsonPath('client_balance', 300)
            ->assertJsonPath('whatsapp_receipt', fn ($url) => str_contains(rawurldecode($url), 'recibimos su pago de')
                && str_contains(rawurldecode($url), 'Saldo pendiente:'));
        $this->assertSame('200.00', $old->fresh()->balance);

        $this->api()->getJson('/api/v1/receivables')->assertOk()
            ->assertJsonPath('total', 300)
            ->assertJsonPath('collections.0.amount', 100)
            ->assertJsonPath('collections.0.client.id', $client->id);

        // Quien solo consulta ventas no cobra.
        $reader = $this->userInCompany($this->company, ['sales.view'], 'consulta');
        $this->api($reader)->getJson('/api/v1/receivables')->assertOk();
        $this->api($reader)->postJson("/api/v1/sales/{$old->id}/payments", [])->assertForbidden()->assertJsonPath('code', 'permission_denied');
    }

    public function test_resumen_del_mes_e_indicadores_del_inicio(): void
    {
        $client = Client::factory()->create(['company_id' => $this->company->id]);
        $service = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'Consulta general']);
        $this->sale(300, 300, service: $service);
        $this->sale(200, 80, $client);

        $this->api()->getJson('/api/v1/reports/summary')->assertOk()
            ->assertJsonPath('period.preset', 'this_month')
            ->assertJsonCount(6, 'presets')
            ->assertJsonPath('totals.income', 380)
            ->assertJsonPath('sales.count', 2)
            ->assertJsonPath('sales.total', 500)
            ->assertJsonPath('sales.top.0.label', 'Consulta general')
            ->assertJsonPath('receivable', 120)
            ->assertJsonPath('with_expenses', true)
            ->assertJsonPath('clinic', null)
            ->assertJsonPath('insights.0.text', fn ($text) => str_starts_with($text, 'Ingresaste') && ! str_contains($text, '<'));
        // El rango a medida queda en la web: la app vuelve a «Este mes».
        $this->api()->getJson('/api/v1/reports/summary?preset=all')->assertOk()->assertJsonPath('period.preset', 'this_month');
        $this->api()->getJson('/api/v1/reports/summary?preset=last_month')->assertOk()->assertJsonPath('totals.income', 0);

        $this->api()->getJson('/api/v1/home')->assertOk()
            ->assertJsonPath('finance.today', 380)
            ->assertJsonPath('finance.month', 380)
            ->assertJsonPath('finance.sales_today', 2)
            ->assertJsonPath('finance.receivable', 120)
            ->assertJsonPath('finance.report', true);

        // Sin permiso de finanzas no hay dinero en el inicio ni resumen.
        $vet = $this->userInCompany($this->company, ['sales.view', 'reports.view'], 'vet');
        $this->api($vet)->getJson('/api/v1/home')->assertOk()->assertJsonPath('finance', null);
        $this->api($vet)->getJson('/api/v1/reports/summary')->assertForbidden();
    }

    public function test_reportes_en_la_app_respetan_permisos_y_plan(): void
    {
        $client = Client::factory()->create(['company_id' => $this->company->id]);
        $service = Service::factory()->create(['company_id' => $this->company->id, 'name' => 'Consulta general']);
        $this->sale(300, 300, service: $service);
        $this->sale(200, 80, $client);

        // Plan sin consultas ni inventario: solo los reportes de dinero.
        $this->api()->getJson('/api/v1/reports')->assertOk()
            ->assertJsonPath('sections.*.key', ['resumen', 'finanzas', 'ventas']);

        $this->api()->getJson('/api/v1/reports/finanzas')->assertOk()
            ->assertJsonPath('section', 'finanzas')
            ->assertJsonPath('period.preset', 'this_month')
            ->assertJsonPath('totals.income', 380)
            ->assertJsonPath('receivable', 120)
            ->assertJsonPath('debtors.0.value', 120)
            ->assertJsonPath('payable', null);

        $this->api()->getJson('/api/v1/reports/ventas?preset=last_30')->assertOk()
            ->assertJsonPath('period.preset', 'last_30')
            ->assertJsonPath('count', 2)
            ->assertJsonPath('total', 500)
            ->assertJsonPath('services.0.label', 'Consulta general');

        $this->api()->getJson('/api/v1/reports/resumen')->assertOk()->assertJsonPath('sales.count', 2);
        $this->api()->getJson('/api/v1/reports/clinica')->assertForbidden()->assertJsonPath('code', 'report_forbidden');
        $this->api()->getJson('/api/v1/reports/otro')->assertNotFound();

        // Con consultas e inventario en el plan, quien solo tiene reports.view ve
        // Clínica e Inventario, sin dinero.
        $subscription = $this->company->subscription;
        $subscription->plan->update(['features' => ['pos', 'caja', 'estadisticas', 'consultas', 'inventario']]);
        $vet = $this->userInCompany($this->company, ['reports.view'], 'vet');

        $this->api($vet)->getJson('/api/v1/reports')->assertOk()
            ->assertJsonPath('sections.*.key', ['clinica', 'inventario']);
        $this->api($vet)->getJson('/api/v1/reports/clinica')->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('vaccines', null)
            ->assertJsonPath('hospital', null);
        $this->api($vet)->getJson('/api/v1/reports/inventario')->assertOk()
            ->assertJsonPath('with_value', false)
            ->assertJsonPath('cost', null)
            ->assertJsonPath('by_product', null);
        $this->api($vet)->getJson('/api/v1/reports/finanzas')->assertForbidden();

        // Sin ningún permiso de reportes no hay reportes.
        $nadie = $this->userInCompany($this->company, ['sales.view'], 'caja');
        $this->api($nadie)->getJson('/api/v1/reports')->assertForbidden()->assertJsonPath('code', 'permission_denied');
    }
}
