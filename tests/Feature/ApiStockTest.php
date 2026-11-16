<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Inventario con la cámara: buscar por código de barras, contar, recibir
 * y sacar stock, y ver el kardex del producto.
 */
class ApiStockTest extends TestCase
{
    use RefreshDatabase;

    private const ENCARGADO = ['products.view', 'inventory.view', 'inventory.create'];

    private Company $company;

    private User $user;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->companyWithPlan(planAttributes: ['name' => 'Pro', 'features' => ['inventario']]);
        $this->user = $this->userInCompany($this->company, self::ENCARGADO, 'encargado');
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Central']);
    }

    private function api(?User $user = null)
    {
        // Sanctum recuerda al usuario entre peticiones de la misma prueba.
        $this->app['auth']->forgetGuards();
        $token = ($user ?? $this->user)->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $this->company->id]);
    }

    private function product(array $attributes = []): Product
    {
        return Product::factory()->create(['company_id' => $this->company->id] + $attributes);
    }

    private function stock(Product $product): float
    {
        return (float) ProductStock::allCompanies()->where('product_id', $product->id)->where('branch_id', $this->branch->id)->value('quantity');
    }

    public function test_buscar_por_codigo_de_barras_y_contar(): void
    {
        $product = $this->product(['name' => 'Bravecto 20 kg', 'barcode' => '7791234567890', 'code' => 'BRV20', 'track_batches' => false]);
        $this->product(['name' => 'Otro', 'barcode' => '111', 'active' => false]);

        $this->api()->getJson('/api/v1/products/lookup?code=7791234567890')->assertOk()
            ->assertJsonPath('id', $product->id)->assertJsonPath('barcode', '7791234567890');
        $this->api()->getJson('/api/v1/products/lookup?code=BRV20')->assertOk()->assertJsonPath('id', $product->id);
        // Inactivo o inexistente: no se encuentra, con un mensaje claro.
        $this->api()->getJson('/api/v1/products/lookup?code=111')->assertNotFound()
            ->assertJsonPath('code', 'product_not_found')
            ->assertJsonPath('message', 'No hay ningún producto con el código 111.');

        $this->api()->getJson('/api/v1/stock-movements/options')->assertOk()
            ->assertJsonPath('operations.0', ['key' => 'adjustment', 'label' => 'Ajuste (inventario físico)'])
            ->assertJsonFragment(['id' => $this->branch->id, 'name' => 'Central'])
            ->assertJsonFragment(['key' => 'loss', 'label' => 'Merma / rotura']);

        // Entrada de 10, salida de 2 por rotura y conteo: había 8, se contaron 7.
        $this->api()->postJson('/api/v1/stock-movements', ['operation' => 'in', 'product_id' => $product->id, 'branch_id' => $this->branch->id, 'quantity' => 10])
            ->assertCreated()->assertJsonPath('stock', 10)->assertJsonPath('by_branch.0.branch_id', $this->branch->id);
        $this->api()->postJson('/api/v1/stock-movements', ['operation' => 'out', 'reason' => 'loss', 'product_id' => $product->id, 'branch_id' => $this->branch->id, 'quantity' => 2])
            ->assertCreated()->assertJsonPath('stock', 8);
        $this->api()->postJson('/api/v1/stock-movements', ['operation' => 'adjustment', 'product_id' => $product->id, 'branch_id' => $this->branch->id, 'quantity' => 7, 'notes' => 'Conteo de noviembre'])
            ->assertCreated()->assertJsonPath('stock', 7);
        $this->assertSame(7.0, $this->stock($product));

        $this->api()->getJson("/api/v1/products/{$product->id}/movements")->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.reason', 'Inventario físico')
            ->assertJsonPath('data.0.quantity', -1)
            ->assertJsonPath('data.0.balance_after', 7)
            ->assertJsonPath('data.0.notes', 'Conteo de noviembre')
            ->assertJsonPath('data.1.reason', 'Merma / rotura')
            ->assertJsonPath('data.2.type_badge.label', 'Entrada');
    }

    public function test_reglas_de_la_web_y_permisos(): void
    {
        $product = $this->product(['track_batches' => true]);

        // Con lotes, el conteo exige el lote.
        $this->api()->postJson('/api/v1/stock-movements', ['operation' => 'adjustment', 'product_id' => $product->id, 'branch_id' => $this->branch->id, 'quantity' => 3])
            ->assertUnprocessable()->assertJsonPath('errors.product_batch_id.0', 'Elige el lote que contaste.');
        $this->api()->postJson('/api/v1/stock-movements', ['operation' => 'out', 'product_id' => $product->id, 'branch_id' => $this->branch->id, 'quantity' => 0])
            ->assertUnprocessable()->assertJsonPath('errors.quantity.0', 'La cantidad debe ser mayor a cero.');
        $this->api()->postJson('/api/v1/stock-movements', ['operation' => 'transfer', 'product_id' => $product->id, 'branch_id' => $this->branch->id, 'quantity' => 1])
            ->assertUnprocessable()->assertJsonPath('errors.operation.0', 'Las transferencias entre sucursales se hacen desde la web.');

        // Quien solo consulta productos no mueve stock ni ve el kardex.
        $reader = $this->userInCompany($this->company, ['products.view'], 'receptionist');
        $this->api($reader)->getJson('/api/v1/products/lookup?code=x')->assertNotFound();
        $this->api($reader)->postJson('/api/v1/stock-movements', [])->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->api($reader)->getJson("/api/v1/products/{$product->id}/movements")->assertForbidden();
    }
}
