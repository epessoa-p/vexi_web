<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Support\Tenancy;
use Illuminate\Validation\Rule;

/**
 * Configuración comercial (§15.3): métodos de pago y categorías de gastos,
 * editables en línea.
 */
class SalesSettingsController extends Controller
{
    public function paymentMethods()
    {
        return view('admin.settings.payment-methods', [
            'methods' => PaymentMethod::orderBy('sort')->orderBy('name')->get(),
        ]);
    }

    public function storePaymentMethod()
    {
        PaymentMethod::create($this->validatePaymentMethod() + [
            'active' => true,
            'sort' => (int) PaymentMethod::max('sort') + 1,
        ]);

        return back()->with('success', 'Método de pago agregado.');
    }

    public function updatePaymentMethod(PaymentMethod $method)
    {
        $method->update($this->validatePaymentMethod() + ['active' => request()->boolean('active')]);

        return back()->with('success', 'Método de pago actualizado.');
    }

    /** @return array<string, mixed> */
    protected function validatePaymentMethod(): array
    {
        $validated = request()->validate([
            'name' => 'required|string|max:60',
            'type' => ['required', Rule::in(array_keys(PaymentMethod::TYPES))],
        ], [], ['name' => 'nombre']);

        return $validated + ['requires_reference' => request()->boolean('requires_reference')];
    }
}
