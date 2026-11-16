@extends('layouts.app')

@section('title', 'Mis comisiones')

@section('page')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h1 class="mb-1"><i class="bi bi-person-check"></i> Mis comisiones</h1>
            <p class="text-muted mb-0">Lo que ganaste por lo que atendiste, y qué ya se te pagó.</p>
        </div>
        <form method="GET" class="d-flex align-items-end gap-2 flex-wrap">
            <div><label class="form-label small text-muted mb-1">Desde</label><input type="date" name="from" value="{{ $from->toDateString() }}" class="form-control form-control-sm"></div>
            <div><label class="form-label small text-muted mb-1">Hasta</label><input type="date" name="to" value="{{ $to->toDateString() }}" class="form-control form-control-sm"></div>
            <button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-funnel"></i> Ver</button>
        </form>
    </div>

    @include('admin.commissions.partials.rows', ['rows' => $rows, 'totals' => $totals, 'pendingAll' => $pendingAll, 'linkSales' => false])
</div>
@endsection
