<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Regla de comisión: cuánto se paga, a quién y por qué. Gana la más
 * específica (App\Support\Commissions::ruleFor). Editarla o borrarla no
 * cambia lo ya devengado.
 */
class CommissionRule extends Model
{
    use BelongsToCompany;

    /** Sobre qué se aplica; «servicio» es un servicio concreto. */
    public const APPLIES_TO = [
        'servicios' => 'Todos los servicios',
        'consultas' => 'Consultas y procedimientos',
        'laboratorio' => 'Estudios de laboratorio',
        'hospitalizacion' => 'Internaciones',
        'productos' => 'Todos los productos',
        'servicio' => 'Un servicio concreto',
    ];

    /** Tipo de línea de venta de cada categoría. */
    public const LINE_TYPES = [
        'servicios' => 'service',
        'consultas' => 'consultation',
        'laboratorio' => 'lab',
        'hospitalizacion' => 'hospitalization',
        'productos' => 'product',
    ];

    public const TYPES = ['porcentaje' => 'Porcentaje', 'monto_fijo' => 'Monto fijo'];

    protected $fillable = ['company_id', 'user_id', 'applies_to', 'service_id', 'type', 'value', 'active', 'notes'];

    protected $casts = [
        'value' => 'decimal:2',
        'active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** 1 = la más específica (profesional + servicio concreto) … 4 = equipo + categoría. */
    public function getPriorityAttribute(): int
    {
        return match (true) {
            $this->user_id && $this->applies_to === 'servicio' => 1,
            (bool) $this->user_id => 2,
            $this->applies_to === 'servicio' => 3,
            default => 4,
        };
    }

    public function getWhoLabelAttribute(): string
    {
        return $this->user_id ? ($this->user?->name ?? 'Usuario eliminado') : 'Todo el equipo';
    }

    public function getWhatLabelAttribute(): string
    {
        return $this->applies_to === 'servicio'
            ? ($this->service?->name ?? 'Servicio eliminado')
            : (self::APPLIES_TO[$this->applies_to] ?? $this->applies_to);
    }

    /** «40 %» o «Bs 150.00 fijo». */
    public function getRateLabelAttribute(): string
    {
        return Commission::rate($this->type, (float) $this->value);
    }
}
