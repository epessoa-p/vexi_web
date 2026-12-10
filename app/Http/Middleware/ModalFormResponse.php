<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Formularios enviados desde un modal (header X-Modal-Form, ver
 * resources/js/modal-forms.js). Los controladores responden como siempre, con
 * una redirección; aquí se traduce a JSON para que el modal sepa qué hacer:
 *
 * - redirect()->back()->withErrors(...) → 422 con los errores (y se quitan de
 *   la sesión, para que no aparezcan después en otra página);
 * - cualquier otra redirección → {redirect: url}. El mensaje de «guardado»
 *   queda en la sesión y se muestra al llegar a esa página.
 *
 * Los errores de validación ya vuelven como 422 JSON por sí solos (la petición
 * pide JSON), así que los controladores no cambian.
 */
class ModalFormResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->hasHeader('X-Modal-Form') || ! $response instanceof RedirectResponse) {
            return $response;
        }

        $errors = $request->session()->get('errors');
        if ($errors instanceof ViewErrorBag && $errors->any()) {
            $request->session()->forget(['errors', '_old_input']);
            $bag = $errors->getBag('default');

            return response()->json(['message' => $bag->first(), 'errors' => $bag->toArray()], 422);
        }

        return response()->json(['redirect' => $response->getTargetUrl()]);
    }
}
