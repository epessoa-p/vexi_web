@extends('layouts.app')

@section('title', 'Notificaciones')

@section('page')
<div class="container-fluid" style="max-width: 1100px;">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h1 class="mb-1"><i class="bi bi-bell"></i> Notificaciones</h1>
            <p class="text-muted mb-0">Lo que necesita tu atención ahora y los avisos que te llegaron.</p>
        </div>
        @if($unread > 0)
            <form action="{{ route('notifications.read-all') }}" method="POST" class="m-0">
                @csrf
                <button type="submit" class="btn btn-outline-primary"><i class="bi bi-check2-all"></i> Marcar todo como leído</button>
            </form>
        @endif
    </div>

    <div class="row g-4">
        <div class="col-lg-5 order-lg-2">
            <h2 class="h6 text-uppercase text-muted fw-bold mb-2">Requiere atención</h2>
            <div class="card border-0 shadow-sm list-group list-group-flush overflow-hidden">
                @forelse($alerts as $alert)
                    <a href="{{ $alert['url'] }}" class="list-group-item list-group-item-action d-flex gap-3 align-items-center px-3 py-3">
                        <span class="rounded-circle text-bg-{{ $alert['tone'] }} d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 36px; height: 36px;"><i class="bi {{ $alert['icon'] }}"></i></span>
                        <span class="flex-grow-1">
                            <span class="d-block fw-semibold">{{ $alert['title'] }}</span>
                            @if($alert['hint'])<small class="text-muted">{{ $alert['hint'] }}</small>@endif
                        </span>
                        <span class="badge rounded-pill text-bg-{{ $alert['tone'] }} fs-6">{{ $alert['count'] }}</span>
                    </a>
                @empty
                    <div class="text-center text-muted py-4 px-3">
                        <i class="bi bi-check2-circle text-success fs-3 d-block mb-1"></i>
                        Nada pendiente por atender.
                    </div>
                @endforelse
            </div>
            <p class="small text-muted mt-2 mb-0">Estos avisos se van solos cuando se resuelve lo pendiente: confirmar la cita, aplicar la vacuna, reponer el producto…</p>
        </div>

        <div class="col-lg-7 order-lg-1">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h2 class="h6 text-uppercase text-muted fw-bold mb-0">Novedades</h2>
                <ul class="nav nav-pills nav-sm small">
                    <li class="nav-item"><a class="nav-link py-1 {{ $onlyUnread ? '' : 'active' }}" href="{{ route('notifications.index') }}">Todas</a></li>
                    <li class="nav-item"><a class="nav-link py-1 {{ $onlyUnread ? 'active' : '' }}" href="{{ route('notifications.index', ['filter' => 'unread']) }}">Sin leer @if($unread)<span class="badge bg-danger">{{ $unread }}</span>@endif</a></li>
                </ul>
            </div>
            <div class="card border-0 shadow-sm list-group list-group-flush overflow-hidden">
                @forelse($notifications as $notification)
                    <form action="{{ route('notifications.open', $notification) }}" method="POST" class="m-0 list-group-item p-0">
                        @csrf
                        <button type="submit" class="bell-item py-3 {{ $notification->read_at ? '' : 'is-unread' }}">
                            <span class="bell-icon text-bg-{{ $notification->tone }}"><i class="bi {{ $notification->icon }}"></i></span>
                            <span class="bell-text">
                                <span class="bell-title">{{ $notification->title }}</span>
                                @if($notification->body)<span class="bell-hint">{{ $notification->body }}</span>@endif
                                <span class="bell-time" title="{{ $notification->created_at->format('d/m/Y H:i') }}">{{ $notification->type_label }} · {{ $notification->created_at->diffForHumans() }}</span>
                            </span>
                            @unless($notification->read_at)<span class="badge text-bg-primary align-self-start">Nueva</span>@endunless
                        </button>
                    </form>
                @empty
                    <div class="text-center text-muted py-5 px-3">
                        <i class="bi bi-bell-slash fs-3 d-block mb-1"></i>
                        @if($onlyUnread)
                            Estás al día: no tienes novedades sin leer.
                        @else
                            Aquí verás cuando llegue tu paciente, te asignen o cancelen una cita, se completen resultados de laboratorio o entre un pago.
                        @endif
                    </div>
                @endforelse
            </div>
            <div class="mt-3 d-flex justify-content-center">{{ $notifications->links() }}</div>
            <p class="small text-muted mb-0">Las novedades leídas se borran solas a los {{ \App\Models\UserNotification::KEEP_READ_DAYS }} días.</p>
        </div>
    </div>
</div>
@endsection
