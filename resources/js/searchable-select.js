import TomSelect from 'tom-select';

/**
 * Selects con buscador (Tom Select): cualquier <select data-search> con
 * muchas opciones se vuelve un desplegable donde se escribe para filtrar.
 *
 * - Con pocas opciones (menos de `data-search-min`, 8 por defecto) queda el
 *   select de siempre: buscar entre 4 veterinarios no ayuda.
 * - La búsqueda ignora tildes y mayúsculas («nunez» encuentra «Núñez»).
 * - El <select> original sigue en el formulario: se envía igual y sus
 *   onchange (filtros que se aplican solos) siguen funcionando.
 */
const DEFAULT_MIN = 8;

export function enhanceSelects(root = document) {
    root.querySelectorAll('select[data-search]').forEach((select) => {
        if (select.tomselect) {
            return;
        }
        const min = Number(select.dataset.searchMin ?? DEFAULT_MIN);
        if (select.options.length < min) {
            return;
        }

        new TomSelect(select, {
            allowEmptyOption: true,
            maxOptions: null,
            create: false,
            // Al abrir, el cursor queda listo para escribir.
            openOnFocus: true,
            selectOnTab: true,
            placeholder: select.dataset.searchPlaceholder ?? 'Escribe para buscar…',
            plugins: select.multiple ? ['remove_button'] : ['dropdown_input'],
            render: {
                no_results: () => '<div class="no-results">Sin resultados</div>',
            },
            onInitialize() {
                // El wrapper hereda is-invalid del select para mostrar el error.
                if (select.classList.contains('is-invalid')) {
                    this.wrapper.classList.add('is-invalid');
                }
            },
        });
    });
}

window.vexiEnhanceSelects = enhanceSelects;
