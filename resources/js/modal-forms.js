import { Modal } from 'bootstrap';
import { enhanceSelects } from './searchable-select';

/**
 * Formularios cortos en un modal, sin ir a otra página.
 *
 * Un enlace <a data-modal href="/servicios/crear"> abre esa misma página de
 * formulario dentro de un modal: se pide la página, se toma su
 * <form data-modal-form> y se muestra. Así no hay dos versiones del formulario,
 * y con Ctrl+clic (o sin JavaScript) el enlace sigue abriendo la página.
 *
 * Al guardar se envía por fetch: los errores de validación se muestran en el
 * modal y, si todo sale bien, se va a donde el servidor diga (el mensaje de
 * «guardado» llega como siempre). Con data-modal-pick="selector" lo creado se
 * agrega a ese <select> y queda elegido, sin salir del formulario de atrás
 * (p. ej. «+ Nuevo proveedor» dentro de una compra).
 */
let modal;
let elements;

function ensureModal() {
    if (modal) {
        return;
    }
    const wrapper = document.createElement('div');
    wrapper.innerHTML = `
        <div class="modal fade" id="vexiFormModal" tabindex="-1" aria-hidden="true" aria-labelledby="vexiFormModalTitle">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="vexiFormModalTitle"></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    </div>
                    <div class="modal-body modal-form"></div>
                </div>
            </div>
        </div>`;
    const el = wrapper.firstElementChild;
    document.body.append(el);
    modal = new Modal(el);
    elements = { el, title: el.querySelector('.modal-title'), body: el.querySelector('.modal-body') };
    // Al cerrar se vacía: la próxima vez se pide la página de nuevo (datos frescos).
    el.addEventListener('hidden.bs.modal', () => {
        elements.body.innerHTML = '';
    });
}

const loading = '<div class="text-center text-muted py-5"><div class="spinner-border spinner-border-sm"></div> Cargando…</div>';

async function open(link) {
    ensureModal();
    const url = link.href;
    elements.title.textContent = link.dataset.modalTitle ?? link.textContent.trim();
    elements.body.innerHTML = loading;
    modal.show();

    let doc;
    try {
        const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } });
        if (!response.ok) {
            throw new Error(String(response.status));
        }
        doc = new DOMParser().parseFromString(await response.text(), 'text/html');
    } catch {
        window.location.href = url;
        return;
    }

    const form = doc.querySelector('form[data-modal-form]');
    if (!form) {
        // La página no está preparada para modal (o pidió iniciar sesión): se abre normal.
        window.location.href = url;
        return;
    }

    const title = doc.querySelector('.app-main h1');
    if (title) {
        elements.title.textContent = title.textContent.trim();
    }

    const imported = document.importNode(form, true);
    imported.dataset.modalPick = link.dataset.modalPick ?? '';
    // «Cancelar» y «Volver» cierran el modal en vez de navegar.
    imported.querySelectorAll('a[href]:not([target])').forEach((a) => {
        a.removeAttribute('href');
        a.setAttribute('role', 'button');
        a.setAttribute('data-bs-dismiss', 'modal');
    });
    elements.body.innerHTML = '';
    elements.body.append(imported);

    // Scripts propios del formulario (los marcados con data-modal-script).
    doc.querySelectorAll('script[data-modal-script]').forEach((original) => {
        const script = document.createElement('script');
        script.textContent = original.textContent;
        elements.body.append(script);
    });

    enhanceSelects(elements.body);
    imported.querySelector('input:not([type=hidden]):not([type=checkbox]), select, textarea')?.focus();
}

function clearErrors(form) {
    form.querySelector('.modal-form-errors')?.remove();
    form.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
    form.querySelectorAll('.modal-field-error').forEach((el) => el.remove());
}

/** 'species.0' → species[0] / species[]; marca el campo y deja el mensaje debajo. */
function showErrors(form, errors, message) {
    clearErrors(form);
    const messages = [];
    for (const [key, list] of Object.entries(errors)) {
        const parts = key.split('.');
        const name = parts[0] + parts.slice(1).map((p) => `[${p}]`).join('');
        const field = form.querySelector(`[name="${CSS.escape(name)}"], [name="${CSS.escape(parts[0])}[]"]`);
        if (field) {
            field.classList.add('is-invalid');
            field.tomselect?.wrapper.classList.add('is-invalid');
            const anchor = field.tomselect?.wrapper ?? field.closest('.input-group') ?? field;
            const note = document.createElement('div');
            note.className = 'invalid-feedback d-block modal-field-error';
            note.textContent = list[0];
            anchor.after(note);
        }
        messages.push(list[0]);
    }
    if (!messages.length && message) {
        messages.push(message);
    }
    const box = document.createElement('div');
    box.className = 'alert alert-danger modal-form-errors d-flex gap-2';
    box.innerHTML = '<i class="bi bi-exclamation-triangle-fill mt-1"></i><div></div>';
    box.querySelector('div').innerHTML = messages.map((m) => `<div>${m.replace(/[&<>"]/g, (c) => `&#${c.charCodeAt(0)};`)}</div>`).join('');
    form.prepend(box);
    box.scrollIntoView({ block: 'nearest' });
}

async function submit(form) {
    const buttons = form.querySelectorAll('button[type=submit], button:not([type])');
    buttons.forEach((b) => { b.disabled = true; });
    const pick = form.dataset.modalPick;

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Modal-Form': '1',
                ...(pick ? { 'X-Modal-Pick': '1' } : {}),
            },
        });
        const data = await response.json().catch(() => ({}));

        if (response.status === 422) {
            showErrors(form, data.errors ?? {}, data.message);
            return;
        }
        if (response.status === 419) {
            showErrors(form, {}, 'La sesión expiró. Recarga la página e intenta de nuevo.');
            return;
        }
        if (!response.ok) {
            showErrors(form, {}, data.message ?? 'No se pudo guardar. Intenta de nuevo.');
            return;
        }

        // Elegido en el formulario de atrás: se agrega al select y listo.
        const target = pick ? document.querySelector(pick) : null;
        if (target && data.id) {
            if (target.tomselect) {
                target.tomselect.addOption({ value: String(data.id), text: data.label });
                target.tomselect.setValue(String(data.id));
            } else {
                target.add(new Option(data.label, data.id, true, true));
                target.dispatchEvent(new Event('change', { bubbles: true }));
            }
            modal.hide();
            return;
        }

        window.location.href = data.redirect ?? window.location.href;
    } catch {
        showErrors(form, {}, 'Sin conexión con el servidor. Intenta de nuevo.');
    } finally {
        buttons.forEach((b) => { b.disabled = false; });
    }
}

document.addEventListener('click', (event) => {
    const link = event.target.closest('a[data-modal]');
    // Ctrl/Cmd/Shift+clic o clic del medio: se abre la página como siempre.
    if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        return;
    }
    event.preventDefault();
    open(link);
});

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.closest('#vexiFormModal')) {
        return;
    }
    event.preventDefault();
    submit(form);
});
