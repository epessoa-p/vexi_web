@php
    $c = $consultation;
    $pet = $c->pet;
    $vet = $c->veterinarian;
    // Dompdf no descarga imágenes por URL: se incrustan desde el disco.
    $embed = function (?string $path) {
        if (! $path || ! \Illuminate\Support\Facades\Storage::disk('public')->exists($path)) {
            return null;
        }
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        return 'data:' . ($disk->mimeType($path) ?: 'image/png') . ';base64,' . base64_encode($disk->get($path));
    };
    $logo = $company?->logoDataUri() ?? \App\Models\Company::defaultLogoDataUri();
    $signature = $embed($vet?->signature);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Receta {{ $c->prescription_number }} · {{ $pet->name }}</title>
    <style>
        @page { size: A5 portrait; margin: 12mm; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1f2937; font-size: 10.5px; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        .header td { padding-bottom: 6px; }
        .rule { border-bottom: 2px solid #1f2937; margin-bottom: 10px; }
        .company { font-weight: bold; font-size: 14px; }
        .muted { color: #6b7280; }
        .small { font-size: 9px; }
        .meta { text-align: right; }
        .patient { background: #f9fafb; border: 1px solid #e5e7eb; margin-bottom: 10px; }
        .patient td { padding: 3px 8px; width: 50%; }
        h2 { font-size: 11px; margin: 14px 0 4px; text-transform: uppercase; letter-spacing: 1px; }
        .rx { font-size: 22px; font-weight: bold; margin: 4px 0 2px; }
        ol { padding-left: 16px; margin: 0; }
        li { margin-bottom: 7px; }
        .drug { font-weight: bold; font-size: 11px; }
        .footer { position: fixed; bottom: 0; left: 0; right: 0; }
        .signature { text-align: center; width: 60mm; }
        .signature img { max-height: 45px; max-width: 150px; }
        .line { border-top: 1px solid #1f2937; padding-top: 3px; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td>
                @if($logo)<img src="{{ $logo }}" style="max-height: 42px; max-width: 110px;"><br>@endif
                <div class="company">{{ $company?->name }}</div>
                <div class="small muted">
                    {{ $company?->address }}
                    @if($company?->phone) · Tel. {{ $company->phone }} @endif
                    @if($company?->tax_id) · {{ $company->tax_id_label }} {{ $company->tax_id }} @endif
                </div>
            </td>
            <td class="meta" style="width: 40mm;">
                <strong>Receta {{ $c->prescription_number }}</strong><br>
                <span class="small muted">{{ $c->started_at->format('d/m/Y') }}</span>
            </td>
        </tr>
    </table>
    <div class="rule"></div>

    <table class="patient">
        <tr>
            <td><span class="muted">Paciente:</span> <strong>{{ $pet->name }}</strong></td>
            <td><span class="muted">Propietario:</span> {{ $c->client?->full_name }}</td>
        </tr>
        <tr>
            <td><span class="muted">Especie / raza:</span> {{ $pet->species?->name }}{{ $pet->breed ? ' · ' . $pet->breed->name : '' }}</td>
            <td><span class="muted">Sexo / edad:</span> {{ $pet->sex_label }}{{ $pet->age_label ? ' · ' . $pet->age_label : '' }}</td>
        </tr>
        @if($c->weight !== null || $c->primary_diagnosis)
            <tr>
                <td>@if($c->weight !== null)<span class="muted">Peso:</span> {{ rtrim(rtrim(number_format($c->weight, 2), '0'), '.') }} kg @endif</td>
                <td>@if($c->primary_diagnosis)<span class="muted">Diagnóstico:</span> {{ $c->primary_diagnosis->description }} @endif</td>
            </tr>
        @endif
    </table>

    @if($c->prescriptionItems->isNotEmpty())
        <div class="rx">&#8478;</div>
        <ol>
            @foreach($c->prescriptionItems as $item)
                <li>
                    <div class="drug">{{ $item->medication }}{{ $item->presentation ? " — {$item->presentation}" : '' }}{{ $item->quantity ? " (cant. {$item->quantity})" : '' }}</div>
                    <div>
                        Administrar {{ $item->dose }} vía {{ mb_strtolower($item->route_label) }}, {{ $item->frequency }}{{ $item->duration ? ", durante {$item->duration}" : '' }}.
                        @if($item->instructions) {{ $item->instructions }} @endif
                    </div>
                </li>
            @endforeach
        </ol>
    @endif

    @if($c->instructions)
        <h2>Indicaciones</h2>
        <div>{!! nl2br(e($c->instructions)) !!}</div>
    @endif

    @if($c->next_review_at)
        <h2>Próxima revisión</h2>
        <div>{{ ucfirst($c->next_review_at->translatedFormat('l j \d\e F \d\e Y')) }}</div>
    @endif

    <table class="footer">
        <tr>
            <td style="vertical-align: bottom;" class="small muted">Documento emitido con Vexi.</td>
            <td class="signature">
                @if($signature)<img src="{{ $signature }}"><br>@endif
                <div class="line">
                    <strong>{{ $vet?->name }}</strong>
                    @if($vet?->specialty)<br><span class="small">{{ $vet->specialty }}</span>@endif
                    @if($vet?->professional_license)<br><span class="small">Mat. prof. {{ $vet->professional_license }}</span>@endif
                </div>
            </td>
        </tr>
    </table>
</body>
</html>
