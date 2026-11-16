<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una novedad de la campana para una persona en una veterinaria. */
class UserNotification extends Model
{
    use BelongsToCompany, MassPrunable;

    /** tipo => [ícono Bootstrap, color, etiqueta] */
    public const TYPES = [
        'appointment_assigned' => ['bi-calendar-plus', 'primary', 'Cita asignada'],
        'appointment_rescheduled' => ['bi-calendar-event', 'warning', 'Cita reprogramada'],
        'appointment_cancelled' => ['bi-calendar-x', 'danger', 'Cita cancelada'],
        'patient_arrived' => ['bi-door-open', 'success', 'Paciente en sala de espera'],
        'lab_completed' => ['bi-clipboard2-pulse', 'info', 'Resultados de laboratorio'],
        'payment_received' => ['bi-cash-coin', 'success', 'Pago recibido'],
    ];

    /** Las leídas se borran a los 90 días; las no leídas, al año. */
    public const KEEP_READ_DAYS = 90;

    protected $fillable = ['company_id', 'user_id', 'type', 'title', 'body', 'url', 'data', 'read_at'];

    protected $casts = [
        'data' => 'array',
        'read_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeFor(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    public function getIconAttribute(): string
    {
        return self::TYPES[$this->type][0] ?? 'bi-bell';
    }

    public function getToneAttribute(): string
    {
        return self::TYPES[$this->type][1] ?? 'secondary';
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type][2] ?? 'Aviso';
    }

    public function prunable(): Builder
    {
        return static::allCompanies()->where(fn ($q) => $q
            ->where('read_at', '<', now()->subDays(self::KEEP_READ_DAYS))
            ->orWhere('created_at', '<', now()->subYear()));
    }
}
