<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Client;
use App\Models\Company;
use App\Models\Consultation;
use App\Models\Pet;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\User;
use App\Support\Stock;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Consulta completa desde la app: procedimientos, insumos, receta en PDF,
 * dispensar, descartar borradores y listados para retomar.
 */
class ApiConsultationExtrasTest extends TestCase
{
    use RefreshDatabase;

    private const VET = [
        'pets.view', 'consultations.view', 'consultations.create', 'consultations.edit', 'consultations.delete', 'products.view', 'inventory.create',
    ];

    private Company $company;

    private User $vet;

    private Pet $pet;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-11 10:00:00');
        $this->company = $this->companyWithPlan(planAttributes: ['name' => 'Pro', 'features' => ['consultas', 'inventario']]);
        $this->vet = $this->userInCompany($this->company, self::VET, 'veterinarian');
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id, 'name' => 'Central']);
        $this->pet = Pet::factory()->create(['name' => 'Firulais', 'client_id' => Client::factory()->create(['company_id' => $this->company->id])->id]);
    }

    private function api(?User $user = null)
    {
        $token = ($user ?? $this->vet)->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json', 'X-Company-Id' => (string) $this->company->id]);
    }

    private function stock(Product $product): float
    {
        return (float) ProductStock::allCompanies()->where('product_id', $product->id)->where('branch_id', $this->branch->id)->value('quantity');
    }

    private function open(): int
    {
        return $this->api()->postJson('/api/v1/consultations', ['client_id' => $this->pet->client_id, 'pet_id' => $this->pet->id, 'reason' => 'Herida'])
            ->assertCreated()->json('id');
    }

    public function test_procedimientos_insumos_receta_vinculada_y_dispensar(): void
    {
        $jeringa = Product::factory()->create(['company_id' => $this->company->id, 'name' => 'Jeringa 5 ml']);
        $amoxi = Product::factory()->create(['company_id' => $this->company->id, 'name' => 'Amoxicilina 500 mg']);
        app(Tenancy::class)->runFor($this->company->id, function () use ($jeringa, $amoxi) {
            Stock::receive($jeringa, $this->branch, 10, 'initial');
            Stock::receive($amoxi, $this->branch, 20, 'initial');
        });

        $this->api()->getJson('/api/v1/consultations/options')
            ->assertOk()->assertJsonFragment(['id' => $amoxi->id, 'name' => 'Amoxicilina 500 mg']);

        $id = $this->open();
        Consultation::allCompanies()->find($id)->update(['branch_id' => $this->branch->id]);

        $this->api()->putJson("/api/v1/consultations/{$id}", [
            'diagnoses' => [['type' => 'primary', 'description' => 'Herida en pata']],
            'prescription' => [['medication' => 'Amoxicilina', 'product_id' => $amoxi->id, 'dose' => '1 comp.', 'route' => 'oral', 'frequency' => 'cada 12 h', 'quantity' => '14 comp.']],
            'procedures' => [['name' => 'Sutura', 'materials' => 'Nylon 3-0', 'performed_by' => $this->vet->id, 'cost' => 80]],
            'supplies' => [['product_id' => $jeringa->id, 'quantity' => 2]],
        ])->assertOk()
            ->assertJsonPath('procedures.0.name', 'Sutura')
            ->assertJsonPath('procedures.0.performed_by', $this->vet->name)
            ->assertJsonPath('form.procedures.0.performed_by', $this->vet->id)
            ->assertJsonPath('supplies.0.product', 'Jeringa 5 ml')
            ->assertJsonPath('form.supplies.0.quantity', 2)
            ->assertJsonPath('form.prescription.0.product_id', $amoxi->id);

        // Guardar otra cosa no borra procedimientos ni insumos.
        $this->api()->putJson("/api/v1/consultations/{$id}", ['instructions' => 'Reposo'])
            ->assertOk()->assertJsonCount(1, 'procedures')->assertJsonCount(1, 'supplies');

        // Mientras está abierta no se dispensa.
        $itemId = $this->api()->getJson("/api/v1/consultations/{$id}")->json('prescription.0.id');
        $this->api()->postJson("/api/v1/consultations/{$id}/prescription/{$itemId}/dispense", ['quantity' => 14])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_dispense');

        // Al guardar, la receta se reescribe: el id se toma de la respuesta.
        $itemId = $this->api()->putJson("/api/v1/consultations/{$id}", ['finish' => true])->assertOk()->assertJsonPath('is_open', false)->json('prescription.0.id');
        $this->assertSame(8.0, $this->stock($jeringa));

        $this->api()->postJson("/api/v1/consultations/{$id}/prescription/{$itemId}/dispense", ['quantity' => 14])
            ->assertOk()->assertJsonPath('prescription.0.dispensed_quantity', 14);
        $this->assertSame(6.0, $this->stock($amoxi));

        $this->api()->postJson("/api/v1/consultations/{$id}/prescription/{$itemId}/dispense", ['quantity' => 1])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_dispense');
    }

    public function test_receta_en_pdf(): void
    {
        $id = $this->open();
        $this->api()->putJson("/api/v1/consultations/{$id}", [
            'diagnoses' => [['type' => 'primary', 'description' => 'Otitis']],
            'prescription' => [['medication' => 'Otomax', 'dose' => '4 gotas', 'route' => 'topical', 'frequency' => 'cada 12 h', 'duration' => '7 días']],
        ])->assertOk();

        $response = $this->api()->get("/api/v1/consultations/{$id}/prescription.pdf")->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('Receta-R-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT) . '-firulais.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_listados_para_retomar_y_descartar_borrador(): void
    {
        $finished = Consultation::factory()->create([
            'pet_id' => $this->pet->id, 'status' => 'finished', 'started_at' => now()->subDays(10), 'finished_at' => now()->subDays(10), 'next_review_at' => now()->subDay()->toDateString(),
        ]);
        $this->api()->getJson('/api/v1/consultations?review=due')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $finished->id);

        // Al volver a consultar, la revisión deja de estar pendiente.
        $draft = $this->open();
        $this->api()->getJson('/api/v1/consultations?review=due')->assertOk()->assertJsonCount(0, 'data');
        $this->api()->getJson('/api/v1/consultations?status=in_progress')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $draft)->assertJsonPath('data.0.pet.name', 'Firulais');

        $this->api()->deleteJson("/api/v1/consultations/{$finished->id}")
            ->assertStatus(422)->assertJsonPath('code', 'consultation_closed');
        $this->api()->deleteJson("/api/v1/consultations/{$draft}")->assertOk();
        $this->assertNull(Consultation::allCompanies()->find($draft));
    }

    public function test_la_web_descarga_la_receta_en_pdf(): void
    {
        $consultation = Consultation::factory()->create(['pet_id' => $this->pet->id]);

        $response = $this->actingInCompany($this->vet, $this->company)->get(route('consultations.prescription.pdf', $consultation))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
    }
}
