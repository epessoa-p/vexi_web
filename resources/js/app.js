import './bootstrap';

import * as bootstrap from 'bootstrap';
import { enhanceSelects } from './searchable-select';
import './modal-forms';

// Dropdowns, offcanvas, alerts y tooltips se inicializan solos por data-attributes;
// exponerlo permite además instanciarlos a mano desde una vista concreta.
window.bootstrap = bootstrap;

// Los módulos corren con el HTML ya leído: los selects largos ya están en la página.
enhanceSelects();
