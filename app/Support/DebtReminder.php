<?php

namespace App\Support;

use App\Models\Client;
use App\Models\Company;

/**
 * Mensajes de WhatsApp para el cobro de deudas: el recordatorio del saldo
 * pendiente y el recibo de un abono. Enlaces wa.me con el texto ya escrito;
 * null si el propietario no tiene WhatsApp.
 */
final class DebtReminder
{
    public static function reminderUrl(?Client $client, float $balance, ?Company $company): ?string
    {
        if (! $client?->whatsapp_url || $balance <= 0) {
            return null;
        }

        $text = sprintf(
            'Hola %s, le recordamos que tiene un saldo pendiente de %s%s. Puede pagarlo en su próxima visita o responder este mensaje para coordinar. ¡Gracias!',
            $client->first_name,
            Money::format($balance, $company),
            $company ? " en {$company->name}" : ''
        );

        return $client->whatsapp_url . '?text=' . rawurlencode($text);
    }

    public static function receiptUrl(?Client $client, float $amount, float $balance, ?Company $company): ?string
    {
        if (! $client?->whatsapp_url) {
            return null;
        }

        $text = sprintf(
            'Hola %s, recibimos su pago de %s. %s ¡Gracias!%s',
            $client->first_name,
            Money::format($amount, $company),
            $balance > 0 ? 'Saldo pendiente: ' . Money::format($balance, $company) . '.' : 'Su cuenta quedó al día.',
            $company ? " {$company->name}" : ''
        );

        return $client->whatsapp_url . '?text=' . rawurlencode($text);
    }
}
