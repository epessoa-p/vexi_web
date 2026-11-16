<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\ClientController as WebClientController;
use App\Models\Client;
use App\Models\Sale;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Propietarios en la app (recepción). Hereda la validación de la web
 * (documento único por veterinaria, tipos de documento): una sola regla.
 */
class ClientController extends WebClientController
{
    public function browse(Request $request): JsonResponse
    {
        $page = Client::withCount('pets')
            ->search($request->query('q'))
            ->when(! $request->boolean('all'), fn ($q) => $q->where('active', true))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn ($c) => ApiPresenter::clientDetail($c)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Propietario con sus mascotas y, si la veterinaria vende y el usuario puede verlo, lo que debe. */
    public function detail(Request $request, Client $client): JsonResponse
    {
        return response()->json($this->present($request, $client));
    }

    public function register(Request $request): JsonResponse
    {
        $client = Client::create([
            ...$this->validateClient(),
            'active' => $request->boolean('active', true),
        ]);

        return response()->json($this->present($request, $client), 201);
    }

    public function modify(Request $request, Client $client): JsonResponse
    {
        $client->update([
            ...$this->validateClient($client),
            'active' => $request->boolean('active', $client->active),
        ]);

        return response()->json($this->present($request, $client->fresh()));
    }

    /** @return array<string, mixed> */
    protected function present(Request $request, Client $client): array
    {
        $company = $request->attributes->get('tenant_company');
        $user = $request->user();
        $client->loadCount('pets');

        $canSeeAccount = $company->planAllows('pos') && $user->hasPermissionInCompany('sales.view', $company);

        return ApiPresenter::clientDetail($client) + [
            'pets' => $user->hasPermissionInCompany('pets.view', $company)
                ? $client->pets()->with(['species', 'breed'])->orderBy('name')->get()->map(fn ($p) => ApiPresenter::pet($p))->values()
                : null,
            'balance' => $canSeeAccount ? (float) Sale::where('client_id', $client->id)->receivable()->sum('balance') : null,
        ];
    }
}
