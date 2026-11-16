{{--
    «Comisiones por pagar»: lo que se debe, de CUALQUIER fecha (no depende del
    filtro del período). Va arriba en Comisiones y en Gastos › Personal.
    Parámetro: $pending (Commissions::pending()).
--}}
@php
    $money = fn ($v) => \App\Support\Money::format($v, $tenantCompany);
    $canPay = auth()->user()->hasPermissionInCompany('commissions.create', $tenantCompany);
    $total = round($pending->sum('total'), 2);
@endphp
<div class="card border-0 shadow-sm mb-3 commission-pending">
    <div class="card-body">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
            <div class="d-flex align-items-center gap-2">
                <div class="commission-pending-icon"><i class="bi bi-person-check"></i></div>
                <div>
                    <div class="fw-bold">Comisiones por pagar</div>
                    <div class="small text-muted">
                        @if($pending->isEmpty())
                            Nada pendiente: todas las comisiones están liquidadas.
                        @else
                            {{ $money($total) }} · {{ $pending->count() }} {{ $pending->count() === 1 ? 'persona' : 'personas' }} · de cualquier fecha
                        @endif
                    </div>
                </div>
            </div>
            <a href="{{ route('commissions.index') }}" class="btn btn-sm btn-light border">Ver comisiones</a>
        </div>
        @foreach($pending as $row)
            <div class="d-flex align-items-center gap-2 py-2 border-top">
                <div class="flex-fill min-w-0">
                    <a href="{{ route('commissions.professional', $row['user']) }}" class="fw-semibold text-decoration-none">{{ $row['user']?->name }}</a>
                    <div class="small text-muted">{{ $row['count'] }} {{ $row['count'] === 1 ? 'comisión' : 'comisiones' }} · desde el {{ \Carbon\Carbon::parse($row['since'])->format('d/m/Y') }}</div>
                </div>
                <div class="fw-bold text-nowrap {{ $row['total'] < 0 ? 'text-danger' : '' }}">{{ $money($row['total']) }}</div>
                @if($canPay && $row['total'] > 0)
                    <a href="{{ route('commissions.professional', ['user' => $row['user'], 'pay' => 1]) }}#liquidar" class="btn btn-sm btn-success"><i class="bi bi-cash-coin"></i> Pagar</a>
                @endif
            </div>
        @endforeach
    </div>
</div>
@once
    <style>
        .commission-pending-icon { width: 2.4rem; height: 2.4rem; border-radius: .7rem; display: grid; place-items: center; color: #fff; background: linear-gradient(135deg, #e2b33a, #ca8a04); }
        .min-w-0 { min-width: 0; }
    </style>
@endonce
