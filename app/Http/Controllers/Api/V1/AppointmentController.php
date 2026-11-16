<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Support\ApiError;
use App\Support\ApiPresenter;
use App\Support\Notifier;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Agenda en la app (§17.2): día o rango, detalle y cambios de estado. */
class AppointmentController extends Controller
{
    private const MAX_RANGE_DAYS = 42;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => 'nullable|date',
            'from' => 'nullable|date|required_with:to',
            'to' => 'nullable|date|after_or_equal:from',
            'mine' => 'nullable|boolean',
            'status' => 'nullable|string',
        ]);

        if (! empty($data['from'])) {
            $from = Carbon::parse($data['from'])->startOfDay();
            $to = Carbon::parse($data['to'])->endOfDay();
            if ($from->diffInDays($to) > self::MAX_RANGE_DAYS) {
                return ApiError::make(422, 'range_too_long', 'Pide como máximo ' . self::MAX_RANGE_DAYS . ' días por vez.');
            }
        } else {
            $from = Carbon::parse($data['date'] ?? now())->startOfDay();
            $to = $from->copy()->endOfDay();
        }

        $appointments = Appointment::with(['pet.species', 'pet.breed', 'pet.client', 'veterinarian', 'service'])
            ->whereBetween('starts_at', [$from, $to])
            ->when($request->boolean('mine'), fn ($q) => $q->where('veterinarian_id', $request->user()->id))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->whereIn('status', explode(',', $status)))
            ->orderBy('starts_at')
            ->get();

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'data' => $appointments->map(fn ($a) => ApiPresenter::appointment($a))->values(),
        ]);
    }

    public function show(Appointment $appointment): JsonResponse
    {
        $appointment->load(['pet.species', 'pet.breed', 'client', 'veterinarian', 'service', 'consultation']);

        return response()->json(ApiPresenter::appointment($appointment));
    }

    /** confirm · check_in · start · finish · no_show · cancel — las mismas reglas que la web. */
    public function transition(Request $request, Appointment $appointment, string $action): JsonResponse
    {
        abort_unless(isset(Appointment::TRANSITIONS[$action]), 404);

        $reason = $action === 'cancel'
            ? $request->validate(['cancellation_reason' => 'nullable|string|max:255'])['cancellation_reason'] ?? null
            : null;

        if ($action === 'start' && ! $appointment->veterinarian_id) {
            $appointment->veterinarian_id = $request->user()->id;
        }

        if (! $appointment->transition($action, $reason)) {
            return ApiError::make(422, 'invalid_transition', "Una cita «{$appointment->status_label}» no admite esa acción.");
        }

        match ($action) {
            'cancel' => Notifier::appointment($appointment, 'cancelled'),
            'check_in' => Notifier::appointment($appointment, 'arrived'),
            default => null,
        };

        return $this->show($appointment->fresh());
    }
}
