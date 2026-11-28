<?php

namespace App\Http\Controllers;

use App\Support\Manual;
use App\Support\Tenancy;

/**
 * Manual de usuario: solo explica lo que la persona puede abrir según su cargo
 * y el plan de la veterinaria (ver App\Support\Manual).
 */
class ManualController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $company = app(Tenancy::class)->company();

        return view('manual.index', [
            'manual' => Manual::for($user, $company),
            'company' => $company,
        ]);
    }
}
