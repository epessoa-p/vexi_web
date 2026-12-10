@extends('layouts.app')

@section('title', 'Comisiones')

@section('page')
@php
    $can = fn (string $permission) => auth()->user()->hasPermissionInCompany($permission, $tenantCompany);
    $money = fn ($v) => \App\Support\Money::format($v, $tenantCompany);
    $period = ['from' => $from->toDateString(), 'to' => $to->toDateString()];
@endphp
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h1 class="mb-1"><i class="bi bi-person-check"></i> Comisiones</h1>
            <p class="text-muted mb-0">Cuánto ganó cada profesional, cuánto se le debe y qué se le pagó.</p>
        </div>
        @if($can('commission_rules.view'))
            <a href="{{ route('commission-rules.index') }}" class="btn btn-outline-primary"><i class="bi bi-sliders"></i> Reglas de comisión</a>
        @endif
    </div>

    @if($activeRules === 0)
        <div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span><i class="bi bi-exclamation-triangle"></i> No hay ninguna regla activa: <strong>no se está generando ninguna comisión</strong> al cobrar.</span>
            @if($can('commission_rules.create'))<a href="{{ route('commission-rules.index') }}" class="btn btn-sm btn-dark">Crear reglas</a>@endif
        </div>
    @endif

    @include('admin.commissions.partials.pending-card', ['pending' => $pending])

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <form method="GET" class="row g-2 align-items-end mb-3">
                <div class="col-auto"><h6 class="fw-bold mb-2 me-2">Resumen del período</h6></div>
                <div class="col-6 col-md-2"><label class="form-label small text-muted mb-1">Desde</label><input type="date" name="from" value="{{ $period['from'] }}" class="form-control form-control-sm"></div>
                <div class="col-6 col-md-2"><label class="form-label small text-muted mb-1">Hasta</label><input type="date" name="to" value="{{ $period['to'] }}" class="form-control form-control-sm"></div>
                <div class="col-auto"><button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-funnel"></i> Ver</button> <a href="{{ route('commissions.index') }}" class="btn btn-sm btn-light border" title="Mes en curso"><i class="bi bi-x-lg"></i></a></div>
            </form>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead class="table-light"><tr><th>Profesional</th><th class="text-end">Comisiones</th><th class="text-end">Ganado</th><th class="text-end">Liquidado</th><th class="text-end">Pendiente</th><th></th></tr></thead>
                    <tbody>
                        @forelse($summary as $row)
                            <tr>
                                <td class="fw-semibold">{{ $row['user']?->name }}</td>
                                <td class="text-end">{{ $row['count'] }}</td>
                                <td class="text-end text-nowrap">{{ $money($row['earned']) }}</td>
                                <td class="text-end text-nowrap text-success">{{ $money($row['settled']) }}</td>
                                <td class="text-end text-nowrap fw-semibold {{ $row['pending'] > 0 ? 'text-warning-emphasis' : '' }}">{{ $money($row['pending']) }}</td>
                                <td class="text-end"><a href="{{ route('commissions.professional', ['user' => $row['user']] + $period) }}" class="btn btn-sm btn-outline-primary">Detalle</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">Sin comisiones en el período.</td></tr>
                        @endforelse
                    </tbody>
                    @if($summary->isNotEmpty())
                        <tfoot class="fw-bold">
                            <tr>
                                <td>Total</td>
                                <td class="text-end">{{ $summary->sum('count') }}</td>
                                <td class="text-end text-nowrap">{{ $money($summary->sum('earned')) }}</td>
                                <td class="text-end text-nowrap">{{ $money($summary->sum('settled')) }}</td>
                                <td class="text-end text-nowrap">{{ $money($summary->sum('pending')) }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm" id="liquidaciones">
        <div class="card-body">
            <form method="GET" action="{{ route('commissions.index') }}#liquidaciones" class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                <h6 class="fw-bold mb-0"><i class="bi bi-receipt"></i> Liquidaciones</h6>
                <div class="d-flex gap-2">
                    <select data-search name="user_id" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Todo el equipo</option>
                        @foreach($professionals as $p)
                            <option value="{{ $p->id }}" @selected((string) request('user_id') === (string) $p->id)>{{ $p->name }}</option>
                        @endforeach
                    </select>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light"><tr><th>Nº</th><th>Profesional</th><th>Período</th><th class="text-end">Comisiones</th><th class="text-end">Total</th><th>Pagó</th></tr></thead>
                    <tbody>
                        @forelse($settlements as $s)
                            <tr role="button" onclick="location.href='{{ route('commissions.settlement', $s) }}'" class="{{ $s->isCancelled() ? 'text-muted' : '' }}">
                                <td class="fw-semibold text-nowrap">{{ $s->code }} @if($s->isCancelled())<span class="badge bg-secondary">Anulada</span>@endif</td>
                                <td>{{ $s->user?->name }}</td>
                                <td class="small text-nowrap">{{ $s->period_start->format('d/m/Y') }} – {{ $s->period_end->format('d/m/Y') }}</td>
                                <td class="text-end">{{ $s->commissions_count }}</td>
                                <td class="text-end fw-semibold text-nowrap {{ $s->isCancelled() ? 'text-decoration-line-through' : '' }}">{{ $money($s->total) }}</td>
                                <td class="small text-muted">{{ $s->paid_at->format('d/m/Y') }} · {{ $s->payer?->name }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">Todavía no hay liquidaciones.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-2 d-flex justify-content-center">{{ $settlements->fragment('liquidaciones')->links() }}</div>
        </div>
    </div>
</div>
@endsection
