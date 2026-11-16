<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\Money;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Comisión devengada por una línea de venta al cobrarla. Guarda la base, el
 * tipo y el valor de la regla de ese día: no se recalcula nunca. Un «ajuste»
 * es negativo (anulación o devolución de algo ya liquidado) y se descuenta en
 * la siguiente liquidación.
 */
class Commission extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'sale_id', 'sale_item_id', 'user_id', 'commission_rule_id', 'commission_settlement_id', 'kind',
        'adjusts_commission_id', 'description', 'base', 'type', 'value', 'amount', 'earned_at',
    ];

    protected $casts = [
        'base' => 'decimal:2',
        'value' => 'decimal:2',
        'amount' => 'decimal:2',
        'earned_at' => 'datetime',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class, 'sale_item_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(CommissionRule::class, 'commission_rule_id');
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(CommissionSettlement::class, 'commission_settlement_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('commission_settlement_id'));
    }

    public function isPending(): bool
    {
        return $this->commission_settlement_id === null;
    }

    public function isAdjustment(): bool
    {
        return $this->kind === 'ajuste';
    }

    public function getRateLabelAttribute(): string
    {
        return self::rate($this->type, (float) $this->value);
    }

    /** «40 %» o «Bs 150.00 fijo». */
    public static function rate(string $type, float $value): string
    {
        if ($type === 'porcentaje') {
            return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') . ' %';
        }

        return Money::format($value, app(Tenancy::class)->company()) . ' fijo';
    }
}
