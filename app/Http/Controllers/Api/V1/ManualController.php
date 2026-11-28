<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Manual;
use App\Support\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/manual — el manual de usuario para la app, a la medida del cargo
 * y del plan (los mismos temas que el menú; ver App\Support\Manual::forApp).
 * Los textos traen **negrita** para lo que se ve en pantalla.
 */
class ManualController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json(Manual::forApp($request->user(), app(Tenancy::class)->company()));
    }
}
