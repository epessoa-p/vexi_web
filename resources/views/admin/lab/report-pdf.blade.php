@php
    $l = $labRequest;
    $pet = $l->pet;
    $vet = $l->responsible;
    // Dompdf no descarga imágenes por URL: se incrustan desde el disco.
    $embed = function (?string $path, string $disk = 'public') {
        $storage = \Illuminate\Support\Facades\Storage::disk($disk);
        if (! $path || ! $storage->exists($path)) {
            return null;
        }
        return 'data:' . ($storage->mimeType($path) ?: 'image/png') . ';base64,' . base64_encode($storage->get($path));
    };
    $logo = $company?->logoDataUri() ?? \App\Models\Company::defaultLogoDataUri();
    $signature = $embed($vet?->signature);
    $flags = ['low' => 'Bajo', 'high' => 'Alto'];
    // Las fotos del informe externo van al final; los PDF adjuntos solo se nombran.
    $images = $l->attachments->filter->isImage()->map(fn ($a) => $embed($a->path, 'local'))->filter();
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Informe {{ $l->code }} · {{ $pet->name }}</title>
    <style>
        @page { size: A4 portrait; margin: 14mm 14mm 26mm; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1f2937; font-size: 10.5px; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; }
        .header td { padding-bottom: 6px; }
        .rule { border-bottom: 2px solid #1f2937; margin-bottom: 10px; }
        .company { font-weight: bold; font-size: 14px; }
        .muted { color: #6b7280; }
        .small { font-size: 9px; }
        .meta { text-align: right; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        h2 { font-size: 11px; margin: 16px 0 5px; text-transform: uppercase; letter-spacing: 1px; }
        .patient { background: #f9fafb; border: 1px solid #e5e7eb; }
        .patient td { padding: 3px 8px; width: 50%; }
        .results th { background: #f3f4f6; font-size: 9.5px; text-align: left; padding: 4px 6px; }
        .results td { border-bottom: 1px solid #e5e7eb; padding: 4px 6px; }
        .value { text-align: right; font-weight: bold; }
        .out { color: #b91c1c; font-weight: bold; }
        .photo { margin-top: 8px; text-align: center; page-break-inside: avoid; }
        .photo img { max-width: 100%; max-height: 220mm; }
        .footer { position: fixed; bottom: -16mm; left: 0; right: 0; }
        .signature { text-align: center; width: 62mm; }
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
                </div>
            </td>
            <td class="meta" style="width: 70mm;">
                <h1>{{ $l->studyType?->name }}</h1>
                <span class="small muted">Informe {{ $l->code }} · {{ $l->result_date?->format('d/m/Y') }}</span>
            </td>
        </tr>
    </table>
    <div class="rule"></div>

    <table class="patient">
        <tr>
            <td><span class="muted">Paciente:</span> <strong>{{ $pet->name }}</strong></td>
            <td><span class="muted">Propietario:</span> {{ $pet->client?->full_name }}</td>
        </tr>
        <tr>
            <td><span class="muted">Especie / raza:</span> {{ $pet->species?->name }}{{ $pet->breed ? ' · ' . $pet->breed->name : '' }}</td>
            <td><span class="muted">Sexo / edad:</span> {{ $pet->sex_label }}{{ $pet->age_label ? ' · ' . $pet->age_label : '' }}</td>
        </tr>
        <tr>
            <td><span class="muted">Solicitó:</span> {{ $l->requester?->name ?? '—' }}</td>
            <td><span class="muted">Fecha de solicitud:</span> {{ $l->requested_at->format('d/m/Y') }}</td>
        </tr>
        @if($l->external_lab)
            <tr><td colspan="2"><span class="muted">Laboratorio:</span> {{ $l->external_lab }}</td></tr>
        @endif
    </table>

    @if($l->results->isNotEmpty())
        <h2>Resultados</h2>
        <table class="results">
            <thead><tr><th>Parámetro</th><th style="text-align: right">Valor</th><th>Unidad</th><th>Referencia</th><th></th></tr></thead>
            <tbody>
                @foreach($l->results as $result)
                    @php $out = in_array($result->flag, ['low', 'high'], true); @endphp
                    <tr>
                        <td>{{ $result->name }}</td>
                        <td class="value {{ $out ? 'out' : '' }}">{{ $result->value ?: '—' }}</td>
                        <td class="muted">{{ $result->unit }}</td>
                        <td class="muted">{{ $result->reference_label ?: '—' }}</td>
                        <td class="{{ $out ? 'out' : '' }}">{{ $flags[$result->flag] ?? '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if($l->result_notes)
        <h2>Observaciones</h2>
        <div>{!! nl2br(e($l->result_notes)) !!}</div>
    @endif

    @if($l->attachments->reject->isImage()->isNotEmpty())
        <h2>Otros archivos</h2>
        <div class="small muted">{{ $l->attachments->reject->isImage()->pluck('original_name')->implode(' · ') }}</div>
    @endif

    @foreach($images as $image)
        <div class="photo"><img src="{{ $image }}"></div>
    @endforeach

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
