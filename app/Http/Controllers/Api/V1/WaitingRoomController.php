<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\WaitingRoomController as WebWaitingRoomController;
use App\Models\Appointment;
use App\Support\ApiPresenter;
use Illuminate\Http\JsonResponse;

/**
 * Sala de espera en la app: quién llegó (en orden de llegada), quién está
 * en atención y quién falta llegar hoy. Pacientes sin cita y asignación
 * de profesional con las mismas reglas que la web.
 */
class WaitingRoomController extends WebWaitingRoomController
{
    public function board(): JsonResponse
    {
        $today = Appointment::with(['pet.species', 'pet.breed', 'pet.client', 'service', 'veterinarian', 'consultation'])
            ->onDate(now())
            ->get();

        $present = fn ($list) => $list->map(fn ($a) => ApiPresenter::appointment($a))->values();

        return response()->json([
            'waiting' => $present($today->where('status', 'waiting')->sortBy('checked_in_at')),
            'in_progress' => $present($today->where('status', 'in_progress')->sortBy('started_at')),
            'upcoming' => $present($today->whereIn('status', ['pending', 'confirmed'])->sortBy('starts_at')),
            'done_count' => $today->whereIn('status', ['attended', 'no_show', 'cancelled'])->count(),
        ]);
    }

    /** Paciente sin cita que llega ahora. */
    public function arrive(): JsonResponse
    {
        return $this->present($this->createWalkIn(), 201);
    }

    public function assignTo(Appointment $appointment): JsonResponse
    {
        $this->assignProfessional($appointment);

        return $this->present($appointment->fresh());
    }

    protected function present(Appointment $appointment, int $status = 200): JsonResponse
    {
        $appointment->load(['pet.species', 'pet.breed', 'client', 'veterinarian', 'service', 'consultation']);

        return response()->json(ApiPresenter::appointment($appointment), $status);
    }
}
