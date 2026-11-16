{{--
    Una fila por comisión: de dónde sale cada cifra (venta, concepto, base,
    tasa, importe) y si está pagada. Parámetros: $rows, $totals, $pendingAll,
    $linkSales (si se enlaza a la venta).
--}}
@php
    $money = fn ($v) => \App\Support\Money::format($v, $tenantCompany);
    $t = $totals ?? ['count' => 0, 'earned' => 0, 'pending' => 0, 'settled' => 0];
@endphp
<div class="row g-3 mb-3">
    @foreach([
        ['Ganado en el período', $t['earned'], 'bi-graph-up-arrow', ''],
        ['Liquidado', $t['settled'], 'bi-check2-circle', 'text-success'],
        ['Pendiente del período', $t['pending'], 'bi-hourglass-split', 'text-warning-emphasis'],
        ['Pendiente total', $pendingAll, 'bi-wallet2', $pendingAll < 0 ? 'text-danger' : ''],
    ] as [$label, $value, $icon, $class])
        <div class="col-6 col-lg-3">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body">
                    <div class="small text-muted"><i class="bi {{ $icon }}"></i> {{ $label }}</div>
                    <div class="fs-4 fw-bold {{ $class }}">{{ $money($value) }}</div>
                </div>
            </div>
        </div>
    @endforeach
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light"><tr><th class="ps-3">Fecha</th><th>Venta</th><th>Concepto</th><th class="text-end">Base</th><th class="text-end">Tasa</th><th class="text-end">Comisión</th><th class="pe-3">Estado</th></tr></thead>
                <tbody>
                    @forelse($rows as $c)
                        <tr>
                            <td class="ps-3 small text-nowrap">{{ $c->earned_at->format('d/m/Y') }}</td>
                            <td class="small text-nowrap">
                                @if(($linkSales ?? false) && $c->sale)
                                    <a href="{{ route('sales.show', $c->sale) }}" class="text-decoration-none">{{ $c->sale->code }}</a>
                                @else
                                    {{ $c->sale?->code }}
                                @endif
                            </td>
                            <td>
                                {{ $c->description }}
                                @if($c->isAdjustment())<span class="badge bg-danger-subtle text-danger-emphasis ms-1">Ajuste</span>@endif
                            </td>
                            <td class="text-end text-nowrap small">{{ $money($c->base) }}</td>
                            <td class="text-end text-nowrap small">{{ $c->rate_label }}</td>
                            <td class="text-end text-nowrap fw-semibold {{ (float) $c->amount < 0 ? 'text-danger' : '' }}">{{ $money($c->amount) }}</td>
                            <td class="pe-3 small text-nowrap">
                                @if($c->settlement)
                                    <span class="badge bg-success-subtle text-success-emphasis">Pagada · {{ $c->settlement->code }}</span>
                                @else
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Pendiente</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-5">Sin comisiones en el período.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
