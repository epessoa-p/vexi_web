@extends('layouts.app')

@section('title', "Comisiones · {$professional->name}")

@section('page')
@php
    $can = fn (string $permission) => auth()->user()->hasPermissionInCompany($permission, $tenantCompany);
    $money = fn ($v) => \App\Support\Money::format($v, $tenantCompany);
    $openSettle = request()->boolean('pay') || $errors->any();
@endphp
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <a href="{{ route('commissions.index') }}" class="btn btn-outline-secondary btn-sm mb-2"><i class="bi bi-arrow-left"></i> Comisiones</a>
            <h1 class="mb-0">{{ $professional->name }}</h1>
        </div>
        <form method="GET" class="d-flex align-items-end gap-2 flex-wrap">
            <div><label class="form-label small text-muted mb-1">Desde</label><input type="date" name="from" value="{{ $from->toDateString() }}" class="form-control form-control-sm"></div>
            <div><label class="form-label small text-muted mb-1">Hasta</label><input type="date" name="to" value="{{ $to->toDateString() }}" class="form-control form-control-sm"></div>
            <button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-funnel"></i> Ver</button>
        </form>
    </div>

    @if($can('commissions.create') && $pendingAll > 0)
        <details class="card border-0 shadow-sm mb-3" id="liquidar" @if($openSettle) open @endif>
            <summary class="card-body fw-semibold text-success"><i class="bi bi-cash-coin"></i> Liquidar (pagar) · pendiente {{ $money($pendingAll) }}</summary>
            <form method="POST" action="{{ route('commissions.settle', $professional) }}" class="card-body pt-0 row g-3">
                @csrf
                <div class="col-md-3">
                    <label class="form-label">Desde</label>
                    <input type="date" name="period_start" class="form-control @error('period_start') is-invalid @enderror" value="{{ old('period_start', $settleFrom) }}" required>
                    @error('period_start')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label">Hasta</label>
                    <input type="date" name="period_end" class="form-control @error('period_end') is-invalid @enderror" value="{{ old('period_end', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required>
                    @error('period_end')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label">Notas</label>
                    <input type="text" name="notes" class="form-control" value="{{ old('notes') }}" maxlength="1000">
                </div>
                <div class="col-12">
                    <div class="form-text mb-2">Se pagan las comisiones pendientes con fecha dentro del período (y los ajustes negativos se descuentan). Por defecto, desde la más antigua sin pagar hasta hoy.</div>
                    @include('admin.finance.partials.source-picker', ['source' => $source, 'id' => 'settle'])
                </div>
                <div class="col-12"><button class="btn btn-success" type="submit"><i class="bi bi-check2-circle"></i> Pagar liquidación</button></div>
            </form>
        </details>
    @endif

    @include('admin.commissions.partials.rows', ['rows' => $rows, 'totals' => $totals, 'pendingAll' => $pendingAll, 'linkSales' => $can('sales.view')])
</div>
@endsection
