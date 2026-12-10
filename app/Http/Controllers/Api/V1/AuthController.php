<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use App\Support\ApiError;
use App\Support\LoginGuard;
use App\Support\Money;
use App\Support\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Sesión de la app móvil con tokens de Sanctum, y `GET /me` (ARQUITECTURA §11):
 * con él la app arma su menú; el servidor igual revalida cada petición.
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'required|string|max:100',
        ], [], ['device_name' => 'dispositivo']);

        $ip = $request->ip();

        // Bloqueado por intentos fallidos: se rechaza sin revisar la contraseña.
        if ($lock = LoginGuard::lockFor($data['email'], $ip)) {
            return $this->locked($lock);
        }

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            $result = LoginGuard::failed($data['email'], $ip);
            if ($result['lock']) {
                return $this->locked($result['lock']);
            }
            $left = $result['attempts_left'];
            throw ValidationException::withMessages(['email' => 'El correo o la contraseña no son correctos.'
                .($left > 0 && $left <= 2 ? ' Te '.($left === 1 ? 'queda 1 intento' : "quedan {$left} intentos").' antes de que la cuenta se bloquee.' : '')]);
        }

        LoginGuard::succeeded($data['email']);

        if (! $user->active) {
            throw ValidationException::withMessages(['email' => 'Tu usuario está desactivado. Habla con el administrador de tu veterinaria.']);
        }

        $token = $user->createToken($data['device_name'])->plainTextToken;

        return response()->json(['token' => $token, 'token_type' => 'Bearer'] + $this->profile($user, null));
    }

    /** 429 con lo que la app necesita para desactivar el botón: cuántos segundos faltan. */
    private function locked(array $lock): JsonResponse
    {
        return ApiError::make(429, 'login_locked', LoginGuard::message($lock), [
            'retry_after' => $lock['seconds'],
            'reason' => $lock['reason'],
        ])->header('Retry-After', (string) $lock['seconds']);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Sesión cerrada.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request->user(), $request->attributes->get('tenant_company')));
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => 'required|string|current_password:sanctum',
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(8)],
        ], [
            'current_password.current_password' => 'La contraseña actual no es correcta.',
            'password.different' => 'La nueva contraseña debe ser distinta de la actual.',
        ], ['current_password' => 'contraseña actual', 'password' => 'nueva contraseña']);

        $user = $request->user();
        $user->update(['password' => $data['password']]);

        // Cierra las otras sesiones: quien cambió la clave pudo hacerlo por un robo.
        $user->tokens()->whereKeyNot($user->currentAccessToken()?->getKey())->delete();

        return response()->json(['message' => 'Contraseña actualizada. Cerramos tus otras sesiones.']);
    }

    /** @return array<string, mixed> */
    protected function profile(User $user, ?Company $company): array
    {
        $companies = $user->is_super_admin
            ? Company::where('active', true)->orderBy('name')->get()
            : $user->activeCompanies()->orderBy('name')->get();

        $subscription = $company?->subscription;

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone ?? null,
            ],
            'is_super_admin' => (bool) $user->is_super_admin,
            'company' => $company ? [
                'id' => $company->id,
                'name' => $company->name,
                'currency' => $company->currency,
                'currency_symbol' => Money::symbol($company),
                'timezone' => $company->timezone,
                // Minutos respecto de UTC ahora mismo: la app muestra la hora de la veterinaria, no la del teléfono.
                'utc_offset' => now($company->timezone ?: config('vexi.default_timezone'))->utcOffset(),
                'tax_id_label' => $company->tax_id_label,
                'phone' => $company->phone,
                'address' => $company->address,
                'logo_url' => $company->logo ? asset('storage/' . $company->logo) : null,
            ] : null,
            'companies' => $companies->map(fn (Company $c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'permissions' => $company ? array_values($company->getPermissionsForUser($user)) : [],
            'plan' => $company ? [
                'name' => $subscription?->plan?->name,
                'features' => array_values($company->effectiveFeatures() ?? []),
            ] : null,
            'subscription' => $subscription ? [
                'status' => match (true) {
                    $subscription->isBlocked() => 'blocked',
                    $subscription->inGrace() => 'grace',
                    $subscription->onTrial() => 'trial',
                    $subscription->isCurrent() => 'active',
                    default => 'inactive',
                },
                'label' => $subscription->statusLabel(),
                'allows_write' => $subscription->allowsWrite(),
            ] : null,
        ];
    }
}
