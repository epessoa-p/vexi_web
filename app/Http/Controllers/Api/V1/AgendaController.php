<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\AppointmentController as WebAppointmentController;
use App\Models\Appointment;
use App\Support\ApiError;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Agendar y reprogramar desde la app. Hereda de la web la validación
 * (mascota del propietario, profesional de la veterinaria, solapamientos)
 * y los avisos al profesional.
 */
class AgendaController extends WebAppointmentController
{
    /** Profesionales, servicios (con su duración) y sucursales para el formulario. */
    public function options(): JsonResponse
    {
        $data = $this->formData();

        return response()->json([
            'professionals' => $data['professionals']->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'is_vet' => (bool) $u->is_vet])->values(),
            'services' => $data['services']->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->name, 'duration_minutes' => $s->duration_minutes, 'price' => $s->price !== null ? (float) $s->price : null,
            ])->values(),
            'branches' => $data['branches']->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
            'default_duration' => (int) config('vexi.agenda.default_duration'),
        ]);
    }

    public function schedule(): JsonResponse
    {
        $appointment = $this->createAppointment();

        return $this->present($appointment, 201);
    }

    /** Lo que la app no manda conserva su valor: basta con enviar la nueva fecha y hora. */
    public function reschedule(Request $request, Appointment $appointment): JsonResponse
    {
        if (! $appointment->isActive()) {
            return ApiError::make(422, 'appointment_closed', 'Solo se pueden modificar citas que no se cerraron.');
        }

        $current = [
            ...$appointment->only(['client_id', 'pet_id', 'service_id', 'veterinarian_id', 'branch_id', 'reason', 'notes']),
            'date' => $appointment->starts_at->toDateString(),
            'time' => $appointment->starts_at->format('H:i'),
            'duration_minutes' => max(5, (int) $appointment->starts_at->diffInMinutes($appointment->ends_at)),
        ];
        $request->merge(collect($current)->reject(fn ($v, $key) => $request->exists($key))->all());

        $this->updateAppointment($appointment);

        return $this->present($appointment->fresh());
    }

    protected function present(Appointment $appointment, int $status = 200): JsonResponse
    {
        $appointment->load(['pet.species', 'pet.breed', 'client', 'veterinarian', 'service', 'consultation']);

        return response()->json(ApiPresenter::appointment($appointment), $status);
    }
}
