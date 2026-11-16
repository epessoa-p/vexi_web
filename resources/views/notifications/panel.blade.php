{{-- Contenido del desplegable de la campana. Se carga al abrirla (NotificationController@panel). --}}
<div class="bell-head">
    <strong>Notificaciones</strong>
    @if($unread > 0)
        <form action="{{ route('notifications.read-all') }}" method="POST" class="m-0">
            @csrf
            <button type="submit" class="btn btn-link btn-sm p-0 text-decoration-none">Marcar todo como leído</button>
        </form>
    @endif
</div>

<div class="bell-body">
    @if($alerts)
        <div class="bell-section">Requiere atención</div>
        @foreach($alerts as $alert)
            <a href="{{ $alert['url'] }}" class="bell-item">
                <span class="bell-icon text-bg-{{ $alert['tone'] }}"><i class="bi {{ $alert['icon'] }}"></i></span>
                <span class="bell-text">
                    <span class="bell-title">{{ $alert['title'] }}</span>
                    @if($alert['hint'])<span class="bell-hint">{{ $alert['hint'] }}</span>@endif
                </span>
                <span class="badge rounded-pill text-bg-{{ $alert['tone'] }}">{{ $alert['count'] }}</span>
            </a>
        @endforeach
    @else
        <div class="bell-ok"><i class="bi bi-check2-circle"></i> Nada pendiente por atender.</div>
    @endif

    <div class="bell-section">Novedades</div>
    @forelse($latest as $notification)
        <form action="{{ route('notifications.open', $notification) }}" method="POST" class="m-0">
            @csrf
            <button type="submit" class="bell-item {{ $notification->read_at ? '' : 'is-unread' }}">
                <span class="bell-icon text-bg-{{ $notification->tone }}"><i class="bi {{ $notification->icon }}"></i></span>
                <span class="bell-text">
                    <span class="bell-title">{{ $notification->title }}</span>
                    @if($notification->body)<span class="bell-hint">{{ $notification->body }}</span>@endif
                    <span class="bell-time">{{ $notification->created_at->diffForHumans() }}</span>
                </span>
                @unless($notification->read_at)<span class="bell-dot" title="Sin leer"></span>@endunless
            </button>
        </form>
    @empty
        <div class="bell-empty">
            <i class="bi bi-bell-slash"></i>
            Aquí verás cuando llegue tu paciente, se complete un estudio o entre un pago.
        </div>
    @endforelse
</div>

<a href="{{ route('notifications.index') }}" class="bell-foot">Ver todas las notificaciones</a>
