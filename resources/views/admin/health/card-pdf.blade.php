@php
    // Dompdf no descarga imágenes por URL: se incrustan desde el disco.
    $embed = function (?string $path) {
        $storage = \Illuminate\Support\Facades\Storage::disk('public');
        if (! $path || ! $storage->exists($path)) {
            return null;
        }
        return 'data:' . ($storage->mimeType($path) ?: 'image/png') . ';base64,' . base64_encode($storage->get($path));
    };
    $logo = $company?->logoDataUri() ?? \App\Models\Company::defaultLogoDataUri();
    $photo = $embed($pet->photo);
    $client = $pet->client;
    $kg = fn ($w) => rtrim(rtrim(number_format((float) $w, 2), '0'), '.') . ' kg';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Carnet sanitario · {{ $pet->name }}</title>
    <style>
        @page { size: A4 portrait; margin: 14mm 14mm 18mm; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1f2937; font-size: 10px; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; }
        .rule { border-bottom: 2px solid #1f2937; margin-bottom: 10px; }
        .company { font-weight: bold; font-size: 14px; }
        .muted { color: #6b7280; }
        .small { font-size: 8.5px; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        h2 { font-size: 10.5px; margin: 16px 0 5px; text-transform: uppercase; letter-spacing: 1px; }
        .patient { background: #f9fafb; border: 1px solid #e5e7eb; }
        .patient td { padding: 3px 8px; }
        .photo { width: 64px; height: 64px; border-radius: 32px; }
        .records th { background: #f3f4f6; font-size: 9px; text-align: left; padding: 4px 5px; border: 1px solid #d1d5db; }
        .records td { padding: 4px 5px; border: 1px solid #d1d5db; }
        .empty { color: #9ca3af; text-align: center; }
        .footer { position: fixed; bottom: -10mm; left: 0; right: 0; text-align: center; }
    </style>
</head>
<body>
    <table class="rule">
        <tr>
            <td style="padding-bottom: 6px">
                @if($logo)<img src="{{ $logo }}" style="max-height: 44px; max-width: 120px"><br>@endif
                <span class="company">{{ $company?->name }}</span><br>
                <span class="small muted">{{ $company?->address }}@if($company?->phone) · Tel. {{ $company->phone }}@endif</span>
            </td>
            <td style="text-align: right; padding-bottom: 6px">
                <h1>Carnet sanitario</h1>
                <span class="small muted">Emitido el {{ now()->format('d/m/Y') }}</span>
            </td>
        </tr>
    </table>

    <table class="patient">
        <tr>
            @if($photo)
                <td rowspan="3" style="width: 72px; padding: 8px"><img src="{{ $photo }}" class="photo"></td>
            @endif
            <td style="padding-top: 8px"><span class="muted">Nombre:</span> <strong>{{ $pet->name }}</strong></td>
            <td style="padding-top: 8px"><span class="muted">Especie:</span> {{ $pet->species?->name }}</td>
            <td style="padding-top: 8px"><span class="muted">Raza:</span> {{ $pet->breed?->name ?? '—' }}</td>
        </tr>
        <tr>
            <td><span class="muted">Sexo:</span> {{ $pet->sex_label }}</td>
            <td><span class="muted">Nacimiento:</span> {{ $pet->birth_date?->format('d/m/Y') ?? '—' }}</td>
            <td><span class="muted">Microchip:</span> {{ $pet->microchip ?: '—' }}</td>
        </tr>
        <tr>
            <td colspan="3" style="padding-bottom: 8px"><span class="muted">Propietario:</span> {{ $client?->full_name }}{{ $client?->phone ? ' · ' . $client->phone : '' }}</td>
        </tr>
    </table>

    <h2>Vacunas</h2>
    <table class="records">
        <thead><tr><th>Fecha</th><th>Vacuna</th><th>Dosis</th><th>Lote / venc.</th><th>Veterinario</th><th>Próxima</th></tr></thead>
        <tbody>
            @forelse($pet->vaccinations->sortBy('applied_at') as $vaccination)
                <tr>
                    <td>{{ $vaccination->applied_at->format('d/m/Y') }}</td>
                    <td>{{ $vaccination->vaccine?->name }}</td>
                    <td>{{ $vaccination->dose_number }}</td>
                    <td>{{ $vaccination->lot ?: '—' }}{{ $vaccination->lot_expires_at ? ' · ' . $vaccination->lot_expires_at->format('m/Y') : '' }}</td>
                    <td>{{ $vaccination->veterinarian?->name }}@if($vaccination->veterinarian?->professional_license)<br><span class="small muted">Mat. {{ $vaccination->veterinarian->professional_license }}</span>@endif</td>
                    <td>{{ $vaccination->next_due_at?->format('d/m/Y') ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">Sin vacunas registradas</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Desparasitaciones</h2>
    <table class="records">
        <thead><tr><th>Fecha</th><th>Tipo</th><th>Producto</th><th>Dosis / peso</th><th>Responsable</th><th>Próxima</th></tr></thead>
        <tbody>
            @forelse($pet->dewormings->sortBy('applied_at') as $deworming)
                <tr>
                    <td>{{ $deworming->applied_at->format('d/m/Y') }}</td>
                    <td>{{ $deworming->type_label }}</td>
                    <td>{{ $deworming->product }}</td>
                    <td>{{ $deworming->dose ?: '—' }}{{ $deworming->weight ? ' · ' . $kg($deworming->weight) : '' }}</td>
                    <td>{{ $deworming->veterinarian?->name }}</td>
                    <td>{{ $deworming->next_due_at?->format('d/m/Y') ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">Sin desparasitaciones registradas</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer small muted">Documento emitido con Vexi a partir de los registros de {{ $company?->name ?? 'la veterinaria' }}.</div>
</body>
</html>
