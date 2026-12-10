<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\Company;
use App\Support\LoginGuard;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class LoginController extends Controller
{
    public function showLoginForm(Request $request)
    {
        // Bloqueo vigente (de esta conexión o del correo que se intentó): el botón
        // sale desactivado con la cuenta regresiva.
        return view('auth.login', ['lock' => LoginGuard::lockFor(old('email'), $request->ip())]);
    }

    public function login(LoginRequest $request)
    {
        $login = trim((string) $request->email);

        // Bloqueado: se rechaza sin revisar la contraseña, ni aunque sea la correcta.
        if ($lock = LoginGuard::lockFor($login, $request->ip())) {
            return back()->withInput($request->only('email'))->withErrors(['email' => LoginGuard::message($lock)]);
        }

        try {
            $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'name';

            if (!Auth::attempt([$field => $login, 'password' => $request->password], $request->boolean('remember'))) {
                $result = LoginGuard::failed($login, $request->ip());
                $message = match (true) {
                    $result['lock'] !== null => LoginGuard::message($result['lock']),
                    $result['attempts_left'] > 0 && $result['attempts_left'] <= 2 => 'Las credenciales no son válidas. Te '
                        .($result['attempts_left'] === 1 ? 'queda 1 intento' : "quedan {$result['attempts_left']} intentos")
                        .' antes de que la cuenta se bloquee por seguridad.',
                    default => 'Las credenciales no son válidas',
                };

                return back()->withInput($request->only('email'))->withErrors(['email' => $message]);
            }

            LoginGuard::succeeded($login);
            $user = Auth::user();

            if (!$user->active) {
                Auth::logout();
                return back()->withErrors(['email' => 'Tu usuario ha sido desactivado']);
            }

            if ($user->is_super_admin) {
                session(['current_company_id' => null]);
                app(Tenancy::class)->unrestrict();
                return redirect()->route('dashboard');
            }

            $companies = $user->activeCompanies()->get();

            if ($companies->isEmpty()) {
                Auth::logout();
                return back()->withErrors(['email' => 'No tienes acceso a ninguna empresa']);
            }

            if ($companies->count() === 1) {
                $this->activateCompany($companies->first()->id);
                return redirect()->route('dashboard');
            }

            return redirect()->route('select-company')->with('companies', $companies);
        } catch (\Throwable $exception) {
            Log::error('Error al iniciar sesión', [
                'login' => $request->email,
                'message' => $exception->getMessage(),
            ]);

            return back()->withErrors(['email' => 'No fue posible iniciar sesión en este momento.']);
        }
    }

    public function selectCompany()
    {
        $user = auth()->user();
        $companies = $user->activeCompanies()->get();

        if ($companies->isEmpty()) {
            Auth::logout();
            return redirect('login')->with('error', 'No tienes acceso a ninguna empresa');
        }

        return view('auth.select-company', compact('companies'));
    }

    public function setCompany($companyId)
    {
        $user = auth()->user();

        // El superadmin puede "entrar como" cualquier empresa para dar soporte;
        // el resto, solo a las suyas.
        $company = $user->is_super_admin
            ? Company::findOrFail($companyId)
            : $user->activeCompanies()->findOrFail($companyId);

        $this->activateCompany($company->id);

        $next = self::internalPath(request('redirect'));

        return $next ? redirect()->to($next) : redirect()->route('dashboard');
    }

    /**
     * Solo rutas de esta misma aplicación: "/consultas", nunca "//otro.com" ni
     * "https://otro.com" (redirección abierta).
     */
    public static function internalPath(mixed $path): ?string
    {
        if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//')
            || str_contains($path, '\\') || preg_match('/[\x00-\x1F]/', $path)) {
            return null;
        }

        return $path;
    }

    /**
     * Vuelve al Modo Global (solo superadmin): deja de ver una empresa concreta.
     */
    public function exitCompany()
    {
        abort_unless(auth()->user()->is_super_admin, 403);

        session()->forget('current_company_id');
        app(Tenancy::class)->unrestrict();

        return redirect()->route('dashboard')
            ->with('success', 'Volviste al Modo Global: estás viendo todas las empresas.');
    }

    public function logout()
    {
        Auth::logout();
        session()->flush();
        app(Tenancy::class)->forget();

        return redirect('/login');
    }

    /**
     * Fija la empresa activa en la sesión Y en la petición en curso: sin lo
     * segundo, el CompanyScope seguiría fail-closed hasta la siguiente request.
     */
    protected function activateCompany(int $companyId): void
    {
        session(['current_company_id' => $companyId]);
        app(Tenancy::class)->set($companyId);
    }
}
