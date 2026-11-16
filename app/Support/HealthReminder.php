<?php

namespace App\Support;

use App\Models\Deworming;
use App\Models\Vaccination;

/**
 * Recordatorio por WhatsApp de una vacuna o desparasitación pendiente, con el
 * mensaje ya escrito. La web y la app usan el mismo texto.
 */
final class HealthReminder
{
    /** «Rabia (Refuerzo)» o «Desparasitación Interna». */
    public static function title(Vaccination|Deworming $record): string
    {
        if ($record instanceof Deworming) {
            return "Desparasitación {$record->type_label}";
        }

        $series = $record->vaccine?->doses_in_series ?? 1;
        $dose = $record->dose_number >= $series ? 'refuerzo' : 'dosis ' . ($record->dose_number + 1);

        return trim(($record->vaccine?->name ?? 'Vacuna') . " ({$dose})");
    }

    /** Enlace wa.me con el mensaje; null si no hay próxima fecha o el propietario no tiene WhatsApp. */
    public static function whatsappUrl(Vaccination|Deworming $record, ?string $companyName = null): ?string
    {
        $client = $record->pet?->client;

        if (! $record->next_due_at || ! $client?->whatsapp_url) {
            return null;
        }

        $text = sprintf(
            'Hola %s, le recordamos que %s tiene pendiente: %s para el %s. Agende su visita respondiendo este mensaje.%s',
            $client->first_name,
            $record->pet->name,
            self::title($record),
            $record->next_due_at->format('d/m/Y'),
            $companyName ? " {$companyName}" : ''
        );

        return $client->whatsapp_url . '?text=' . rawurlencode($text);
    }
}
