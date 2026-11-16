{{--
    Campana de notificaciones de la barra superior (§14.4).
    El globo se pinta con el servidor; el contenido se pide al abrirla y el
    número se refresca cada 90 s (solo si la pestaña está a la vista).
--}}
@php $bellBadge = \App\Http\Controllers\NotificationController::summary()['badge']; @endphp
<div class="dropdown bell" id="bell">
    <button class="btn btn-icon position-relative" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside"
            aria-expanded="false" aria-label="Notificaciones{{ $bellBadge ? ": {$bellBadge} " . ($bellBadge === 1 ? 'pendiente' : 'pendientes') : '' }}">
        <i class="bi bi-bell"></i>
        <span class="bell-badge {{ $bellBadge ? '' : 'd-none' }}" data-bell-badge>{{ $bellBadge > 99 ? '99+' : $bellBadge }}</span>
    </button>
    <div class="dropdown-menu dropdown-menu-end shadow border-0 p-0 bell-menu" data-bell-panel>
        <div class="bell-loading"><span class="spinner-border spinner-border-sm"></span> Cargando…</div>
    </div>
</div>

@push('styles')
<style>
    .bell-badge { position: absolute; top: 2px; right: 0; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 9px; background: #dc3545; color: #fff; font-size: 11px; font-weight: 700; line-height: 18px; text-align: center; box-shadow: 0 0 0 2px var(--bs-body-bg, #fff); }
    .bell-menu { width: min(380px, calc(100vw - 32px)); overflow: hidden; border-radius: 12px; }
    .bell-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 12px 16px; border-bottom: 1px solid var(--bs-border-color); }
    .bell-body { max-height: min(70vh, 520px); overflow-y: auto; }
    .bell-section { padding: 10px 16px 4px; font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .bell-item { display: flex; align-items: flex-start; gap: 12px; width: 100%; padding: 10px 16px; border: 0; background: none; text-align: left; color: inherit; text-decoration: none; }
    .bell-item:hover, .bell-item:focus-visible { background: var(--bs-tertiary-bg); color: inherit; }
    .bell-item.is-unread { background: rgba(13, 110, 253, .05); }
    .bell-item.is-unread .bell-title { font-weight: 600; }
    .bell-icon { flex: 0 0 32px; width: 32px; height: 32px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: 15px; }
    .bell-text { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; }
    .bell-title { font-size: 14px; line-height: 1.3; }
    .bell-hint { font-size: 12.5px; color: var(--bs-secondary-color); }
    .bell-time { font-size: 12px; color: var(--bs-secondary-color); margin-top: 2px; }
    .bell-item .badge { align-self: center; }
    .bell-dot { flex: 0 0 8px; width: 8px; height: 8px; margin-top: 6px; border-radius: 50%; background: #0d6efd; }
    .bell-empty, .bell-ok, .bell-loading { padding: 12px 16px 16px; font-size: 13px; color: var(--bs-secondary-color); }
    .bell-ok { padding-bottom: 4px; }
    .bell-ok i { color: #198754; }
    .bell-empty i { margin-right: 4px; }
    .bell-foot { display: block; padding: 10px 16px; text-align: center; font-size: 13.5px; font-weight: 500; border-top: 1px solid var(--bs-border-color); text-decoration: none; }
    .bell-foot:hover { background: var(--bs-tertiary-bg); }
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const bell = document.getElementById('bell');
    if (!bell) return;
    const panel = bell.querySelector('[data-bell-panel]');
    const badge = bell.querySelector('[data-bell-badge]');
    const button = bell.querySelector('[data-bs-toggle]');
    const url = @json(route('notifications.panel'));

    const paint = (count) => {
        badge.textContent = count > 99 ? '99+' : count;
        badge.classList.toggle('d-none', !count);
        button.setAttribute('aria-label', 'Notificaciones' + (count ? `: ${count} ${count === 1 ? 'pendiente' : 'pendientes'}` : ''));
    };

    const load = (countOnly) => fetch(url + (countOnly ? '?count_only=1' : ''), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then((r) => r.ok ? r.json() : Promise.reject(r))
        .then((data) => { paint(data.badge); if (data.html !== null) panel.innerHTML = data.html; })
        .catch(() => { if (!countOnly) panel.innerHTML = '<div class="bell-empty">No se pudieron cargar las notificaciones. Intenta de nuevo.</div>'; });

    bell.addEventListener('show.bs.dropdown', () => load(false));
    setInterval(() => { if (!document.hidden && !bell.querySelector('.show')) load(true); }, 90000);
});
</script>
@endpush
