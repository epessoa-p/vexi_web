<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Company;
use App\Models\LabRequest;
use App\Models\Sale;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Collection;

/**
 * Envía las novedades de la campana (§14.4).
 *
 * Reglas: nunca se avisa a quien hizo la acción (ya lo sabe), solo a
 * miembros activos de la veterinaria y solo si conservan el permiso para
 * ver aquello de lo que se les avisa. Un fallo aquí nunca rompe la
 * operación que lo provocó.
 */
class Notifier
{
    /** Avisa a usuarios concretos de la veterinaria activa. */
    public static function send(iterable $userIds, string $type, string $title, ?string $body = null, ?string $url = null, array $data = [], ?string $permission = null): void
    {
        $company = app(Tenancy::class)->company();
        if (! $company) {
            return;
        }

        try {
            $ids = collect($userIds)->filter()->unique()->all();
            $recipients = self::members($company)
                ->whereIn('id', $ids)
                ->reject(fn (User $user) => $user->id === auth()->id())
                ->filter(fn (User $user) => ! $permission || $user->hasPermissionInCompany($permission, $company));

            foreach ($recipients as $user) {
                UserNotification::create([
                    'company_id' => $company->id,
                    'user_id' => $user->id,
                    'type' => $type,
                    'title' => mb_substr($title, 0, 160),
                    'body' => $body ? mb_substr($body, 0, 255) : null,
                    'url' => $url ? self::path($url) : null,
                    'data' => $data ?: null,
                ]);
                // Que su campana muestre ya lo pendiente que trae la novedad.
                Alerts::forget($user, $company);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Avisa a todos los miembros que tengan un permiso. */
    public static function sendToPermission(string $permission, string $type, string $title, ?string $body = null, ?string $url = null, array $data = []): void
    {
        $company = app(Tenancy::class)->company();
        if (! $company) {
            return;
        }

        self::send(self::members($company)->pluck('id'), $type, $title, $body, $url, $data, $permission);
    }

    // ── Eventos concretos ───────────────────────────────────────────────────

    /** @param  'assigned'|'rescheduled'|'cancelled'|'arrived'  $event */
    public static function appointment(Appointment $appointment, string $event, ?int $veterinarianId = null): void
    {
        $vet = $veterinarianId ?? $appointment->veterinarian_id;
        if (! $vet) {
            return;
        }

        $appointment->loadMissing(['pet', 'client']);
        $pet = $appointment->pet?->name ?? 'Paciente';
        $when = $appointment->starts_at->isToday()
            ? 'Hoy ' . $appointment->starts_at->format('H:i')
            : ucfirst($appointment->starts_at->translatedFormat('D j M, H:i'));
        $owner = $appointment->client?->full_name;

        [$type, $title, $body] = match ($event) {
            'assigned' => ['appointment_assigned', "Nueva cita: {$pet}", $when . ($appointment->reason ? " · {$appointment->reason}" : '')],
            'rescheduled' => ['appointment_rescheduled', "Se movió la cita de {$pet}", "Ahora: {$when}"],
            'cancelled' => ['appointment_cancelled', "Se canceló la cita de {$pet}", $when . ($appointment->cancellation_reason ? " · {$appointment->cancellation_reason}" : '')],
            'arrived' => ['patient_arrived', "{$pet} llegó y espera atención", $owner ? "Propietario: {$owner}" : null],
        };

        $url = $event === 'arrived' ? route('waiting-room.index') : route('appointments.show', $appointment);

        self::send([$vet], $type, $title, $body, $url, ['appointment_id' => $appointment->id], 'appointments.view');
    }

    public static function labCompleted(LabRequest $labRequest): void
    {
        $labRequest->loadMissing(['pet', 'studyType']);

        self::send(
            [$labRequest->requested_by],
            'lab_completed',
            'Resultados listos: ' . ($labRequest->studyType?->name ?? 'estudio'),
            'Paciente: ' . ($labRequest->pet?->name ?? '—'),
            route('lab.show', $labRequest),
            ['lab_request_id' => $labRequest->id],
            'lab_requests.view',
        );
    }

    public static function paymentReceived(Sale $sale, float $amount): void
    {
        $sale = $sale->fresh('client');
        $company = app(Tenancy::class)->company();
        $client = $sale->client?->full_name ?? 'Cliente';
        $balance = (float) $sale->balance;

        self::sendToPermission(
            'reports.finance',
            'payment_received',
            'Pago recibido: ' . Money::format($amount, $company) . " de {$client}",
            "Venta {$sale->code}" . ($balance > 0 ? ' · saldo ' . Money::format($balance, $company) : ' · cuenta saldada'),
            route('sales.show', $sale),
            ['sale_id' => $sale->id],
        );
    }

    /** @return Collection<int, User> */
    protected static function members(Company $company): Collection
    {
        return $company->users()
            ->wherePivot('active', true)
            ->where('users.active', true)
            ->get();
    }

    /** Guarda la ruta relativa: el enlace sigue sirviendo si cambia el dominio. */
    protected static function path(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
