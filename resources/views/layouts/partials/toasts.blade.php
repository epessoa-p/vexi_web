{{--
    Avisos emergentes: bajan arriba a la derecha (arriba al centro en el
    teléfono), se van solos y se cierran al tocarlos. Los mensajes de sesión
    `success`, `error`, `warning` e `info` salen así; desde JS:
    window.vexiToast('Guardado', 'success').
--}}
@php
    // Un error de negocio (withErrors(['error' => …])) también sale como aviso; los de formulario quedan junto al formulario.
    $onlyBusinessError = isset($errors) && $errors->has('error') && collect($errors->keys())->diff(['error'])->isEmpty();
    $toastFlashes = collect(['success', 'error', 'warning', 'info'])
        ->mapWithKeys(fn ($k) => [$k => session($k) ?? ($k === 'error' && $onlyBusinessError ? $errors->first('error') : null)])
        ->filter()->all();
@endphp
<div id="vexi-toasts" class="vexi-toasts" aria-live="polite" aria-atomic="false"></div>

<style>
    .vexi-toasts { position: fixed; top: 16px; right: 16px; z-index: 1090; display: flex; flex-direction: column; gap: 10px; width: min(380px, calc(100vw - 32px)); pointer-events: none; }
    @media (max-width: 575.98px) { .vexi-toasts { left: 16px; right: 16px; width: auto; } }
    .vexi-toast { --tone: #0d6efd; pointer-events: auto; cursor: pointer; display: flex; align-items: flex-start; gap: 12px; padding: 12px 14px 12px 12px;
        background: var(--bs-body-bg, #fff); color: var(--bs-body-color, #212529); border-radius: 14px; border-left: 4px solid var(--tone);
        box-shadow: 0 10px 30px rgba(15, 23, 42, .16), 0 2px 6px rgba(15, 23, 42, .08); position: relative; overflow: hidden;
        animation: vexi-toast-in .32s cubic-bezier(.2, 1.3, .4, 1) both; }
    .vexi-toast.is-leaving { animation: vexi-toast-out .22s ease-in both; }
    .vexi-toast .vexi-toast-icon { flex: none; width: 32px; height: 32px; border-radius: 50%; display: grid; place-items: center; font-size: 1.05rem;
        color: var(--tone); background: color-mix(in srgb, var(--tone) 14%, transparent); }
    .vexi-toast .vexi-toast-text { flex: 1; align-self: center; font-size: .925rem; line-height: 1.35; font-weight: 500; }
    .vexi-toast .vexi-toast-close { flex: none; border: 0; background: none; color: var(--bs-secondary-color, #6c757d); font-size: 1.1rem; line-height: 1; padding: 2px; }
    .vexi-toast .vexi-toast-bar { position: absolute; left: 0; bottom: 0; height: 3px; background: var(--tone); opacity: .35; animation: vexi-toast-bar linear both; }
    .vexi-toast:hover .vexi-toast-bar { animation-play-state: paused; }
    .vexi-toast.success { --tone: #198754; }
    .vexi-toast.error { --tone: #dc3545; }
    .vexi-toast.warning { --tone: #d48806; }
    .vexi-toast.info { --tone: #0d6efd; }
    @keyframes vexi-toast-in { from { opacity: 0; transform: translateY(-16px) scale(.97); } to { opacity: 1; transform: none; } }
    @keyframes vexi-toast-out { to { opacity: 0; transform: translateY(-10px) scale(.97); } }
    @keyframes vexi-toast-bar { from { width: 100%; } to { width: 0; } }
    @media (prefers-reduced-motion: reduce) { .vexi-toast, .vexi-toast.is-leaving, .vexi-toast .vexi-toast-bar { animation: none; } }
</style>

<script>
(function () {
    const icons = { success: 'bi-check-lg', error: 'bi-exclamation-lg', warning: 'bi-exclamation-triangle', info: 'bi-info-lg' };
    // Los errores quedan más tiempo: hay que leerlos. Pasar el mouse por encima los detiene.
    const durations = { success: 3500, info: 3500, warning: 6000, error: 6000 };

    window.vexiToast = function (message, kind = 'info') {
        const box = document.getElementById('vexi-toasts');
        if (!box || !message) return;
        kind = icons[kind] ? kind : 'info';

        const toast = document.createElement('div');
        toast.className = `vexi-toast ${kind}`;
        toast.setAttribute('role', kind === 'error' ? 'alert' : 'status');
        toast.innerHTML = `<span class="vexi-toast-icon"><i class="bi ${icons[kind]}"></i></span><span class="vexi-toast-text"></span>`
            + '<button type="button" class="vexi-toast-close" aria-label="Cerrar"><i class="bi bi-x"></i></button><span class="vexi-toast-bar"></span>';
        toast.querySelector('.vexi-toast-text').textContent = message;

        const bar = toast.querySelector('.vexi-toast-bar');
        bar.style.animationDuration = `${durations[kind]}ms`;
        const close = () => {
            if (toast.classList.contains('is-leaving')) return;
            toast.classList.add('is-leaving');
            toast.addEventListener('animationend', () => toast.remove(), { once: true });
            setTimeout(() => toast.remove(), 400);
        };
        // Se va cuando termina la barra (que se pausa con el mouse encima).
        bar.addEventListener('animationend', close);
        toast.addEventListener('click', close);

        box.prepend(toast);
        while (box.children.length > 3) box.lastElementChild.remove();
    };

    const flashes = @json($toastFlashes);
    const show = () => Object.entries(flashes).forEach(([kind, message]) => window.vexiToast(message, kind));
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', show) : show();
})();
</script>
