@extends('layouts.app')

@section('title', 'Elegir veterinaria')

@section('page')
<div class="container-fluid" style="max-width: 900px;">
    <div class="mb-4">
        <h1 class="mb-1">¿En qué veterinaria quieres trabajar?</h1>
        <p class="text-muted mb-0">
            Agenda, consultas, ventas e inventario son datos de <strong>una</strong> veterinaria.
            @if($next)
                Elige cuál y te llevamos directo a <strong>{{ $nextLabel }}</strong>.
            @else
                Elige cuál para ver todos sus módulos.
            @endif
        </p>
    </div>

    @if($companies->count() > 6)
        <input type="search" id="choose-filter" class="form-control mb-3" placeholder="Buscar veterinaria…" autocomplete="off" autofocus>
    @endif

    <div class="list-group shadow-sm" id="choose-list">
        @forelse($companies as $company)
            @php $sub = $company->subscription; @endphp
            <form action="{{ route('set-company', $company->id) }}" method="POST" class="list-group-item list-group-item-action p-0" data-name="{{ mb_strtolower($company->name) }}">
                @csrf
                @if($next)<input type="hidden" name="redirect" value="{{ $next }}">@endif
                <button type="submit" class="btn w-100 text-start d-flex justify-content-between align-items-center gap-3 px-3 py-3 border-0 rounded-0">
                    <span>
                        <span class="fw-semibold d-block">{{ $company->name }}</span>
                        <span class="small text-muted">
                            Plan {{ $sub?->plan?->name ?? 'sin asignar' }}
                            @if($sub) · <span class="text-{{ $sub->allowsWrite() ? 'success' : ($sub->allowsRead() ? 'warning' : 'danger') }}">{{ $sub->statusLabel() }}</span>@endif
                        </span>
                    </span>
                    <span class="text-nowrap small text-primary">Entrar <i class="bi bi-arrow-right"></i></span>
                </button>
            </form>
        @empty
            <div class="list-group-item text-center text-muted py-5">
                No hay veterinarias activas. <a href="{{ route('companies.create') }}">Crear la primera</a>.
            </div>
        @endforelse
    </div>
    <p class="small text-muted mt-3 mb-0">Siempre puedes cambiar de veterinaria o volver al Modo Global desde la barra superior.</p>
</div>

@if($companies->count() > 6)
    <script>
        document.getElementById('choose-filter').addEventListener('input', function () {
            const term = this.value.trim().toLowerCase();
            document.querySelectorAll('#choose-list [data-name]').forEach((row) => row.classList.toggle('d-none', !row.dataset.name.includes(term)));
        });
    </script>
@endif
@endsection
