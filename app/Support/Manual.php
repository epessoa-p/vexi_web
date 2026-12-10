<?php

namespace App\Support;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\HtmlString;

/**
 * Manual de usuario a la medida de quien lo lee.
 *
 * Cada tema está atado a una opción del menú (su ruta) y sale solo si esa opción
 * aparece en el menú del usuario: así el manual nunca explica algo que la persona
 * no puede abrir y no hay que mantener una segunda lista de permisos. El
 * administrador ve todo lo de su plan; un cajero, solo lo de caja y ventas.
 *
 * Además, un paso puede pedir un permiso propio (por ejemplo, anular una venta
 * pide sales.edit): sin él, el paso no se muestra.
 *
 * Formato de los textos: **negrita** para lo que se ve en pantalla.
 */
final class Manual
{
    /**
     * Temas generales: los ve todo el que entra, sin importar su cargo.
     * 'when' (opcional) es una condición extra: 'plan:<módulo>'.
     */
    private const GENERAL = [
        'primeros-pasos' => [
            'title' => 'Primeros pasos',
            'icon' => 'bi-signpost-2',
            'summary' => 'Entrar, moverte por el menú y saber qué estás viendo.',
            'steps' => [
                'Entra con tu correo y tu contraseña. Si la olvidaste, pídele al administrador que te ponga una nueva desde **Personal**.',
                'El menú de la izquierda está agrupado por secciones con color: verde es Clínica, naranja Ventas y caja, dorado Finanzas. Toca una sección para abrirla.',
                'El botón **☰** de arriba oculta o muestra el menú en la computadora; en el celular lo abre como panel.',
                'Arriba ves tu cargo y tu nombre. Si trabajas en más de una veterinaria, cambia de una a otra con el botón **Empresa**.',
                'Para salir, usa **Cerrar sesión** (arriba a la derecha), sobre todo en una computadora compartida.',
            ],
            'tips' => [
                'Solo ves las opciones que tu cargo tiene permitidas y que el plan de la veterinaria incluye. Si te falta algo, pídeselo al administrador.',
                'Las horas siempre son las del país de la veterinaria (Bolivia por defecto), aunque tu equipo esté en otra zona.',
                'Si la suscripción vence, el sistema queda en solo lectura: puedes consultar, pero no registrar.',
                'Por seguridad, varios intentos fallidos seguidos bloquean la cuenta por un rato. Si te pasa, espera o pide al administrador que la desbloquee.',
            ],
        ],
        'notificaciones' => [
            'title' => 'Notificaciones',
            'icon' => 'bi-bell',
            'summary' => 'La campana avisa lo que necesita tu atención y lo que pasó.',
            'steps' => [
                'Toca la **campana** de arriba: el número es lo que tienes pendiente o sin leer.',
                '**Requiere atención** muestra pendientes en vivo (citas por confirmar, vacunas atrasadas, stock bajo…). Se van solos cuando los resuelves.',
                '**Novedades** son avisos para ti: llegó tu paciente, te asignaron una cita, hay resultados de laboratorio, entró un pago. Tócalos para ir directo.',
                'Usa **Marcar todo como leído** para limpiar la lista.',
            ],
            'tips' => ['Las novedades leídas se borran solas después de un tiempo.'],
            'route' => 'notifications.index',
            'when' => 'company',
        ],
        'perfil-profesional' => [
            'title' => 'Mi perfil profesional',
            'icon' => 'bi-person-badge',
            'summary' => 'Tus datos de profesional para recetas e informes.',
            'steps' => [
                'Abre el ícono de persona (arriba a la derecha) y elige **Mi perfil profesional**.',
                'Completa tu matrícula y especialidad, y sube la imagen de tu firma.',
                'Guarda: tus recetas e informes salen con esos datos.',
            ],
            'tips' => [],
            'route' => 'profile.professional',
        ],
        'mis-comisiones' => [
            'title' => 'Mis comisiones',
            'icon' => 'bi-person-check',
            'summary' => 'Cuánto llevas ganado por lo que atendiste o vendiste.',
            'steps' => [
                'Abre el ícono de persona (arriba a la derecha) y elige **Mis comisiones**.',
                'Verás lo pendiente de pago y lo que ya te liquidaron, con el detalle de cada venta.',
            ],
            'tips' => ['La comisión se genera cuando en la venta figuras en **Atendido por** o como profesional de la línea.'],
            'route' => 'my-commissions',
            'when' => 'plan:comisiones',
        ],
        'app-movil' => [
            'title' => 'La app en el celular',
            'icon' => 'bi-phone',
            'summary' => 'Vexi también está en el celular, con tu mismo usuario.',
            'steps' => [
                'Instala la app de Vexi y entra con el mismo correo y contraseña de la web.',
                'Verás las mismas opciones que aquí, según tu cargo.',
                'Desde **Mi perfil** puedes elegir el tema: Sistema, Claro u Oscuro.',
            ],
            'tips' => ['Lo que registras en la app aparece al instante en la web, y al revés: es el mismo sistema.'],
            'when' => 'company',
        ],
    ];

    /**
     * Temas de cada opción del menú, por nombre de ruta (el mismo de Navigation).
     * Un paso es un texto, o [texto, permiso|[permisos…]] si pide un permiso propio.
     */
    private const TOPICS = [
        // ── Principal ──────────────────────────────────────────────────────
        'dashboard' => [
            'summary' => 'El resumen del día apenas entras.',
            'steps' => [
                'Arriba tienes las cifras del día: citas, pacientes en espera, internados e ingresos.',
                'Las alertas avisan vacunas próximas o atrasadas, productos con poco stock y lotes por vencer. Tócalas para ir a la lista.',
            ],
            'tips' => ['Cada persona ve en el Dashboard solo las cifras que le corresponden según su cargo.'],
        ],
        'reports.index' => [
            'summary' => 'Números del negocio por período: finanzas, ventas, clínica e inventario.',
            'steps' => [
                'Elige el período (hoy, semana, mes o fechas propias) y, si hay varias, la sucursal.',
                'Cambia de pestaña para ver cada reporte: lo que entra, lo que se vende, la actividad clínica y el inventario.',
                ['Usa el botón **Excel** para descargar el reporte.', 'reports.export'],
            ],
            'tips' => ['Las cifras de dinero solo las ve quien tiene permiso de reportes financieros.'],
        ],

        // ── Clínica ────────────────────────────────────────────────────────
        'appointments.index' => [
            'summary' => 'Las citas del día y de la semana.',
            'steps' => [
                ['Crea una cita con **Nueva cita**: elige la mascota, el servicio, el profesional y la hora.', 'appointments.create'],
                ['Cuando el dueño confirma, márcala como **Confirmada**. Cuando llega, márcala como **Llegó**: pasa a la Sala de espera.', 'appointments.edit'],
                ['Si no viene o la cancela, cámbiale el estado para que la agenda quede al día.', 'appointments.edit'],
            ],
            'tips' => ['Desde la misma cita puedes enviarle al dueño un recordatorio por WhatsApp.'],
        ],
        'waiting-room.index' => [
            'summary' => 'Quién llegó y está esperando ser atendido.',
            'steps' => [
                'Aquí aparecen las citas marcadas como **Llegó**, en orden de llegada.',
                ['El veterinario toca **Atender**: se abre la consulta de esa cita.', 'consultations.create'],
            ],
            'tips' => ['Atender una cita abre su consulta una sola vez: si vuelves a tocar Atender, te lleva a la misma.'],
        ],
        'consultations.index' => [
            'summary' => 'La historia clínica: motivo, examen, diagnóstico y receta.',
            'steps' => [
                ['Abre una consulta desde la Sala de espera o con **Nueva consulta** eligiendo la mascota.', 'consultations.create'],
                ['Completa motivo, signos vitales, examen y diagnóstico. Puedes guardar y seguir después.', 'consultations.edit'],
                ['Agrega la receta: medicamento, dosis, vía y duración. Si el producto está en inventario, puedes entregarlo desde la consulta.', 'consultations.edit'],
                ['Toca **Finalizar consulta** cuando termines (pide al menos un diagnóstico principal).', 'consultations.edit'],
                'Imprime la receta o el informe desde la consulta.',
            ],
            'tips' => ['Una consulta finalizada queda en la historia de la mascota y lista para cobrar en Nueva venta.'],
        ],
        'hospitalizations.index' => [
            'summary' => 'Pacientes internados: espacio, tratamientos, controles y alta.',
            'steps' => [
                ['Interna a una mascota con **Ingresar paciente** y elige su espacio.', 'hospitalizations.create'],
                ['Programa los tratamientos (medicamento, dosis y cada cuántas horas): el sistema arma las tomas.', 'hospitalizations.edit'],
                ['A la hora de cada toma, toca **Aplicar** u **Omitir**. Registra también los controles (temperatura, peso, notas).', 'hospitalizations.edit'],
                ['Agrega los cargos (días de internación, insumos) para cobrarlos después.', 'hospitalizations.edit'],
                ['Cuando se va, dale el **Alta**: el espacio queda libre.', 'hospitalizations.edit'],
            ],
            'tips' => ['Puedes cambiar al paciente de espacio sin cerrar la internación.'],
        ],
        'lab.index' => [
            'summary' => 'Pedidos de laboratorio y sus resultados.',
            'steps' => [
                ['Crea un pedido eligiendo la mascota y los estudios.', 'lab_requests.create'],
                ['Cuando lleguen, carga los resultados en el pedido y adjunta archivos (PDF o fotos) si los hay.', 'lab_results.edit'],
                'Descarga el informe para entregarlo al dueño.',
            ],
            'tips' => ['Al completar resultados, el veterinario que lo pidió recibe una notificación.'],
        ],
        'health.index' => [
            'summary' => 'Vacunas y desparasitaciones, y cuándo toca la próxima.',
            'steps' => [
                ['Registra la vacuna o desparasitación aplicada: el sistema calcula la próxima fecha.', ['vaccinations.create']],
                'Revisa la lista de próximas y atrasadas para llamar a los dueños.',
                'Abre el **carnet sanitario** de la mascota para imprimirlo.',
            ],
            'tips' => ['Las vacunas atrasadas también aparecen en el Dashboard y en la campana.'],
        ],
        'clients.index' => [
            'summary' => 'Los dueños de las mascotas.',
            'steps' => [
                ['Registra un cliente con **Nuevo cliente**: nombre, documento y teléfono (con WhatsApp si tiene).', 'clients.create'],
                'Busca por nombre, documento o teléfono. En su ficha ves sus mascotas, citas y lo que debe.',
                ['Desde su ficha puedes registrarle una mascota nueva.', 'pets.create'],
            ],
            'tips' => ['Un teléfono bien cargado permite enviar recordatorios por WhatsApp.'],
        ],
        'pets.index' => [
            'summary' => 'Las mascotas y toda su historia.',
            'steps' => [
                ['Registra una mascota con su especie, raza, fecha de nacimiento y peso.', 'pets.create'],
                'Abre su ficha para ver consultas, vacunas, laboratorio, internaciones y citas en un solo lugar.',
                ['Desde la ficha puedes agendarle una cita.', 'appointments.create'],
            ],
            'tips' => [],
        ],

        // ── Ventas y caja ──────────────────────────────────────────────────
        'pos.create' => [
            'summary' => 'Cobrar productos y servicios.',
            'steps' => [
                'Elige al cliente (o véndele a consumidor final). Si la mascota tiene consultas o internación por cobrar, el sistema te las ofrece.',
                'Agrega productos y servicios. En **Atendido por** elige al profesional que atendió.',
                'Elige el método de pago y el monto. Puedes cobrar una parte y dejar el resto pendiente.',
                'Confirma la venta e imprime el comprobante.',
            ],
            'tips' => [
                'Si la veterinaria usa caja, necesitas una caja abierta para cobrar en efectivo.',
                '**Atendido por** y el profesional de cada línea son los que generan comisiones.',
            ],
        ],
        'sales.index' => [
            'summary' => 'Todas las ventas, con su detalle y comprobante.',
            'steps' => [
                'Busca por fecha, cliente o número y abre la venta para ver su detalle.',
                'Vuelve a imprimir el comprobante cuando lo pidan.',
                ['Si la venta tiene saldo, registra un **abono**.', 'sales.create'],
                ['Para devolver productos, usa **Devolución**; para dejarla sin efecto, **Anular**. Las dos ajustan stock y comisiones.', 'sales.edit'],
            ],
            'tips' => [],
        ],
        'receivables.index' => [
            'summary' => 'Quién debe y cuánto.',
            'steps' => [
                'Revisa la lista de clientes con saldo y desde cuándo deben.',
                'Envíale al cliente un recordatorio por WhatsApp con un toque.',
                ['Cobra el saldo (o una parte) registrando un abono en la venta.', 'sales.create'],
            ],
            'tips' => ['El saldo pendiente también se ve en la ficha del cliente y en la app.'],
        ],
        'cash.index' => [
            'summary' => 'Abrir, mover y cerrar la caja de tu turno.',
            'steps' => [
                ['Al empezar el turno, toca **Abrir** en tu caja e indica el efectivo inicial.', 'cash.create'],
                'Mientras está abierta, las ventas en efectivo entran solas a la caja.',
                ['Registra entradas o salidas de efectivo que no son ventas (por ejemplo, cambio o un pago menor).', 'cash.create'],
                ['Al terminar, entra a **Ver turno / cerrar** y cierra la caja: cuenta el efectivo y el sistema lo compara con lo que esperaba.', 'cash.create'],
            ],
            'tips' => ['Revisa los turnos anteriores para ver diferencias de caja.'],
        ],

        // ── Finanzas ───────────────────────────────────────────────────────
        'finance-accounts.index' => [
            'summary' => 'Dónde está el dinero: banco, efectivo, billeteras.',
            'steps' => [
                ['Crea cada cuenta con su saldo inicial.', 'accounts.create'],
                'Abre una cuenta para ver su saldo y su historial de movimientos.',
                ['Registra ingresos o egresos y **transferencias** entre cuentas.', 'account_movements.create'],
                ['Si un movimiento se cargó mal, **anúlalo**: queda el movimiento inverso a la vista.', 'account_movements.delete'],
            ],
            'tips' => ['El saldo nunca se edita a mano: solo cambia con movimientos registrados.'],
        ],
        'expenses.index' => [
            'summary' => 'Los gastos del negocio: alquiler, sueldos, servicios, insumos.',
            'steps' => [
                ['Registra un gasto con su categoría, monto y de qué cuenta (o caja) salió.', 'expenses.create'],
                'Revisa el control de servicios básicos del mes: qué está pagado y qué falta.',
                ['Registra pagos al personal, como adelantos de sueldo.', 'expenses.create'],
                ['Si un gasto se cargó mal, anúlalo: el dinero vuelve a la cuenta.', 'expenses.delete'],
            ],
            'tips' => ['Los gastos alimentan la utilidad estimada del Dashboard y de Reportes.'],
        ],
        'expense-categories.index' => [
            'summary' => 'Cómo se agrupan los gastos.',
            'steps' => [['Crea las categorías que uses (por ejemplo, «Publicidad») para ordenar tus gastos.', 'expenses.create']],
            'tips' => [],
        ],

        // ── Comisiones ─────────────────────────────────────────────────────
        'commissions.index' => [
            'summary' => 'Lo que se le debe a cada profesional y su pago.',
            'steps' => [
                'Revisa por profesional las comisiones pendientes y qué regla se aplicó en cada una.',
                ['**Liquida** las comisiones de un período pagando desde una cuenta: queda registrado como gasto.', 'commissions.create'],
                ['Si una liquidación se hizo mal, anúlala.', 'commissions.edit'],
            ],
            'tips' => ['Si se anula una venta ya liquidada, queda un ajuste negativo para la próxima liquidación.'],
        ],
        'commission-rules.index' => [
            'summary' => 'Cuánto gana cada profesional por servicio o producto.',
            'steps' => [
                ['Crea una regla general (por ejemplo, 10 % en servicios).', 'commission_rules.create'],
                ['Crea reglas más específicas por persona o por producto cuando haga falta.', 'commission_rules.create'],
            ],
            'tips' => [
                'Gana la regla más específica: persona y producto antes que una general.',
                'La comisión se calcula sobre el total de la línea, después del descuento.',
            ],
        ],

        // ── Inventario ─────────────────────────────────────────────────────
        'products.index' => [
            'summary' => 'Medicamentos, alimentos y accesorios.',
            'steps' => [
                ['Crea un producto con su categoría, precio y **stock mínimo**.', 'products.create'],
                'Busca un producto para ver su stock, sus lotes y sus vencimientos.',
                ['Edita precios y datos cuando cambien.', 'products.edit'],
            ],
            'tips' => ['Cuando un producto baja de su stock mínimo, aparece en las alertas.'],
        ],
        'stock-movements.index' => [
            'summary' => 'Todo lo que entró y salió del inventario.',
            'steps' => [
                'Revisa el historial: ventas, compras, entregas en consulta, ajustes y bajas.',
                ['Registra una **Entrada**, **Salida**, **Ajuste** o **Transferencia** de stock; en las entradas puedes indicar lote y vencimiento.', 'inventory.create'],
            ],
            'tips' => [],
        ],
        'expiry.index' => [
            'summary' => 'Lotes que vencen pronto o ya vencieron.',
            'steps' => [
                'Revisa qué vence pronto para venderlo o usarlo primero.',
                ['Da de **baja** un lote vencido: sale del stock.', 'inventory.edit'],
            ],
            'tips' => [],
        ],

        // ── Compras ────────────────────────────────────────────────────────
        'purchases.index' => [
            'summary' => 'Reponer stock comprando a proveedores.',
            'steps' => [
                ['Registra una compra: proveedor, productos, cantidades y costo, al contado o a crédito.', 'purchases.create'],
                'Al guardarla, el stock de esos productos sube.',
            ],
            'tips' => [],
        ],
        'payables.index' => [
            'summary' => 'Lo que se le debe a los proveedores.',
            'steps' => [
                'Revisa las compras a crédito con saldo pendiente.',
                ['Paga una parte o el total desde una cuenta o desde la caja.', 'purchases.edit'],
            ],
            'tips' => ['Si el plan tiene Finanzas, el pago baja el saldo de la cuenta elegida.'],
        ],
        'suppliers.index' => [
            'summary' => 'Las distribuidoras y proveedores.',
            'steps' => [['Registra cada proveedor con su contacto para usarlo en compras y gastos.', 'suppliers.create']],
            'tips' => [],
        ],

        // ── Administración ─────────────────────────────────────────────────
        'cargos.index' => [
            'summary' => 'Qué puede hacer cada puesto.',
            'steps' => [
                'Revisa qué permisos tiene cada cargo (Recepcionista, Veterinario, Cajero…).',
                ['Crea un cargo o ajusta sus permisos: el cambio vale para todas las personas con ese cargo.', ['cargos.create', 'cargos.edit']],
            ],
            'tips' => ['Este manual se arma solo con lo que cada cargo puede usar.'],
        ],
        'personal.index' => [
            'summary' => 'La gente que trabaja en la veterinaria y su acceso.',
            'steps' => [
                ['Registra a la persona con su cargo y, si va a usar el sistema, dale acceso con su correo.', 'personal.create'],
                ['Si olvida su contraseña, edita su ficha y escríbele una nueva.', 'personal.edit'],
                ['Cuando deja de trabajar, edítala y quita **Activo**: ya no podrá entrar.', 'personal.edit'],
                ['Si su acceso aparece **Bloqueado** por intentos fallidos, toca **Desbloquear** (o ponle una contraseña nueva: también lo desbloquea).', 'personal.edit'],
            ],
            'tips' => ['No hay otra pantalla de usuarios: cada persona entra con el acceso que le da su cargo.'],
        ],
        'branches.index' => [
            'summary' => 'Las sucursales de la veterinaria.',
            'steps' => [['Registra cada sucursal con su dirección y teléfono.', 'branches.create']],
            'tips' => ['Los reportes se pueden filtrar por sucursal.'],
        ],
        'cajas.index' => [
            'summary' => 'Las cajas donde se cobra.',
            'steps' => [['Crea una caja por cada punto de cobro (por ejemplo, «Caja recepción»).', 'cajas.create']],
            'tips' => ['Cada caja se abre y se cierra por turno en **Caja**.'],
        ],

        // ── Configuración ──────────────────────────────────────────────────
        'services.index' => [
            'summary' => 'Lo que la veterinaria cobra por atender.',
            'steps' => [['Crea cada servicio (consulta, baño, cirugía…) con su precio.', 'services.create']],
            'tips' => ['Revisa los precios antes de empezar a atender: se usan en citas, consultas y ventas.'],
        ],
        'kennels.index' => [
            'summary' => 'Jaulas o espacios para internar.',
            'steps' => [['Registra cada espacio de internación con un nombre fácil de ubicar.', 'kennels.create']],
            'tips' => [],
        ],
        'lab-studies.index' => [
            'summary' => 'Los estudios que se piden al laboratorio.',
            'steps' => [['Crea los estudios con sus valores a cargar (por ejemplo, hemograma).', 'lab_studies.create']],
            'tips' => [],
        ],
        'vaccines.index' => [
            'summary' => 'Las vacunas que aplica la veterinaria.',
            'steps' => [['Crea cada vacuna con su especie y cada cuánto se repite: así se calcula la próxima dosis.', 'vaccines.create']],
            'tips' => [],
        ],
        'product-categories.index' => [
            'summary' => 'Cómo se agrupan los productos.',
            'steps' => [['Crea las categorías (medicamentos, alimentos, accesorios…).', 'products.create']],
            'tips' => [],
        ],
        'payment-methods.index' => [
            'summary' => 'Cómo te pueden pagar.',
            'steps' => [['Deja activos los métodos que usas: efectivo, QR, tarjeta, transferencia.', 'sales.edit']],
            'tips' => [],
        ],
        'species.index' => [
            'summary' => 'Especies y razas para registrar mascotas.',
            'steps' => [['Agrega la especie o raza que falte.', 'species.create']],
            'tips' => [],
        ],

        // ── Plataforma (superadmin) ────────────────────────────────────────
        'companies.index' => [
            'summary' => 'Las veterinarias que usan Vexi.',
            'steps' => [
                'Crea una veterinaria: al elegir el país se completan solos el NIT/RUC, la moneda y la zona horaria.',
                'Asígnale su plan y revisa el estado de su suscripción.',
                'Entra a una veterinaria desde **Cambiar veterinaria** para ver lo que ven ellos.',
            ],
            'tips' => ['Los datos de cada veterinaria están aislados: nadie ve lo de otra.'],
        ],
        'plans.index' => [
            'summary' => 'Qué módulos trae cada plan.',
            'steps' => ['Revisa o ajusta los módulos y precios de cada plan: al cambiarlos, aparecen o desaparecen secciones del menú.'],
            'tips' => [],
        ],
        'roles.index' => [
            'summary' => 'Los roles base y sus permisos.',
            'steps' => ['Ajusta los permisos de los roles base que usan las veterinarias.'],
            'tips' => [],
        ],
        'users.index' => [
            'summary' => 'Todos los usuarios de la plataforma.',
            'steps' => ['Busca un usuario, revisa sus veterinarias y su rol, o restablece su acceso.'],
            'tips' => ['Las veterinarias crean a su gente desde **Personal**; esta pantalla es solo del operador.'],
        ],
        'login-locks.index' => [
            'summary' => 'Cuentas y conexiones bloqueadas por intentos fallidos.',
            'steps' => [
                'Revisa qué está bloqueado ahora y hasta cuándo: una **Cuenta** (un correo) o una **Conexión** (una IP).',
                'Si alguien legítimo quedó bloqueado, toca **Desbloquear**.',
                'Mira los intentos fallidos de las últimas 24 h para detectar a alguien probando contraseñas.',
            ],
            'tips' => ['Cada bloqueo repetido dura el doble. Si una conexión se bloquea seguido, puede ser un ataque.'],
        ],
    ];

    /**
     * Temas generales del manual en la app (explican la app, no la web).
     */
    private const GENERAL_APP = [
        'primeros-pasos' => [
            'title' => 'Primeros pasos',
            'summary' => 'Entrar, moverte por la app y saber qué estás viendo.',
            'steps' => [
                'Entra con el mismo correo y contraseña de la web. Si trabajas en varias veterinarias, elige en cuál.',
                'Toca **☰** (o **Menú** en la barra de abajo) para ver tus secciones, agrupadas con los mismos colores que en la web.',
                'El botón **Atrás** del teléfono te devuelve al **Inicio** desde cualquier sección.',
                'Para salir, usa **Cerrar sesión** en el menú o en **Mi perfil**.',
            ],
            'tips' => [
                'Solo ves lo que tu cargo tiene permitido y el plan de la veterinaria incluye. Si te falta algo, pídeselo al administrador.',
                'Lo que registras en la app aparece al instante en la web, y al revés: es el mismo sistema.',
            ],
        ],
        'notificaciones' => [
            'title' => 'Notificaciones',
            'summary' => 'Lo que necesita tu atención y lo que pasó.',
            'steps' => [
                'Toca la **campana** del Inicio o abre **Notificaciones** desde el menú.',
                'Toca un aviso para ir directo a lo que avisa. **Marcar leídas** limpia la lista.',
            ],
            'tips' => [],
            'section' => 'notifications',
        ],
        'mi-perfil' => [
            'title' => 'Mi perfil',
            'summary' => 'Tu contraseña, tu veterinaria y cómo se ve la app.',
            'steps' => [
                'Abre **Mi perfil** desde el menú.',
                'Usa **Cambiar contraseña** o **Cambiar de veterinaria** cuando lo necesites.',
                'En **Tema** elige Sistema, Claro u Oscuro.',
            ],
            'tips' => ['«Sistema» sigue el modo claro u oscuro del teléfono.'],
            'section' => 'profile',
        ],
    ];

    /**
     * Cómo se hace cada tema en la app: la sección de la app (Section de Flutter)
     * y sus pasos. Las opciones del menú que no están aquí se hacen en la web.
     */
    private const APP = [
        'dashboard' => [
            'section' => 'home',
            'steps' => [
                'El **Inicio** muestra lo pendiente de hoy y lo que requiere atención.',
                'Toca **Ver agenda** para ir a las citas del día.',
            ],
            'tips' => ['La barra de abajo (Inicio, Agenda, Pacientes, Menú) aparece en el Inicio y en las pantallas de Clínica.'],
        ],
        'reports.index' => [
            'section' => 'reports',
            'steps' => [
                'Elige el período arriba y, si hay varias, la sucursal.',
                'Desliza entre las pestañas: cada una es un reporte.',
            ],
            'tips' => ['Para descargar en Excel, entra a Reportes en la web.'],
        ],
        'appointments.index' => [
            'section' => 'agenda',
            'steps' => [
                'Cambia de día con las flechas o toca **Hoy**. Activa **Solo mis citas** para ver solo las tuyas.',
                ['Toca **Agendar** para crear una cita.', 'appointments.create'],
                ['Abre una cita para marcar que **Llegó**, **Reprogramar** o dejarla como «No asistió».', 'appointments.edit'],
                'Desde la cita puedes **Llamar** al dueño o **Enviar recordatorio por WhatsApp**.',
            ],
            'tips' => [],
        ],
        'waiting-room.index' => [
            'section' => 'waiting',
            'steps' => [
                'Aquí está quien **Llegó** y espera ser atendido, en orden de llegada.',
                ['Si alguien viene sin cita, usa **Llegó sin cita**.', 'appointments.create'],
                ['Abre al paciente y toca **Atender: abrir consulta**.', 'consultations.create'],
            ],
            'tips' => [],
        ],
        'pets.index' => [
            'section' => 'patients',
            'steps' => [
                'Busca por el nombre de la mascota o de su dueño.',
                ['Si es su primera visita, registra al dueño y luego su mascota.', 'pets.create'],
                'En la ficha del paciente ves su historia y, según tu acceso, puedes **Agendar cita**, empezar una **Nueva consulta** o **Internar**.',
            ],
            'tips' => [],
        ],
        'clients.index' => [
            'section' => 'clients',
            'steps' => [
                'Busca al propietario por nombre, documento o teléfono.',
                ['Registra un **Nuevo propietario**; marca **Usa WhatsApp en este número** para poder enviarle recordatorios.', 'clients.create'],
                'En su ficha ves sus mascotas y, con **Ver lo que debe y registrar abonos**, su deuda.',
            ],
            'tips' => [],
        ],
        'consultations.index' => [
            'section' => 'consultations',
            'steps' => [
                'Usa **Mías** para ver solo tus consultas.',
                ['Completa motivo, examen y diagnóstico. Agrega medicamentos, insumos o procedimientos con **Agregar**.', 'consultations.edit'],
                ['Toca **Finalizar consulta** (pide al menos un diagnóstico principal).', 'consultations.edit'],
                'Con **Compartir receta (PDF)** se la envías al dueño.',
            ],
            'tips' => [
                'Desde **Más acciones** puedes **Solicitar estudio**, **Internar** o **Agendar revisión**.',
                'Lo que se usó del inventario se descuenta al finalizar.',
            ],
        ],
        'health.index' => [
            'section' => 'vaccines',
            'steps' => [
                ['Toca **Vacunar** o **Desparasitar** y elige la mascota: la próxima dosis se programa sola.', 'vaccinations.create'],
                'Usa **Recordar por WhatsApp** para avisar al dueño de la próxima dosis.',
                'Comparte el **carnet sanitario (PDF)** desde la mascota.',
            ],
            'tips' => [],
        ],
        'hospitalizations.index' => [
            'section' => 'hospital',
            'steps' => [
                ['Con **Internar** ingresa a un paciente y elige su espacio.', 'hospitalizations.create'],
                ['Con **Indicar tratamiento** programa los medicamentos: cada toma se marca como aplicada o se omite.', 'hospitalizations.edit'],
                ['Registra controles y notas con **Nuevo registro**.', 'hospitalizations.edit'],
                ['Cuando se va, dale el **Alta médica**.', 'hospitalizations.edit'],
            ],
            'tips' => ['Arriba salen las tomas de las próximas 12 horas.'],
        ],
        'lab.index' => [
            'section' => 'lab',
            'steps' => [
                ['Toca **Solicitar estudio** y elige la mascota.', 'lab_requests.create'],
                ['Carga los resultados, **Fotografiar informe** o **Adjuntar foto**, y toca **Completar**.', 'lab_results.edit'],
                'Con **Compartir informe (PDF)** se lo envías al dueño.',
            ],
            'tips' => [],
        ],
        'products.index' => [
            'section' => 'inventory',
            'steps' => [
                'Busca un producto o toca **Escanear código de barras**.',
                'En el producto ves su stock, sus lotes y sus **Movimientos (kardex)**.',
                ['Registra una **Entrada** o **Salida**, o usa **Contar** para ajustar el stock.', 'inventory.create'],
            ],
            'tips' => [],
        ],
        'receivables.index' => [
            'section' => 'receivables',
            'steps' => [
                'En **Te deben** están los clientes con saldo; si tienes acceso a compras, también lo que **Debes a proveedores**.',
                ['Abre una deuda y toca **Registrar abono**: todo el saldo, la mitad u otro monto.', 'sales.create'],
                'Usa **Recordar por WhatsApp** o **Llamar**; después de cobrar puedes **Enviar recibo**.',
            ],
            'tips' => ['Para cobrar debe haber una caja abierta; la caja se abre desde la web.'],
        ],
    ];

    /**
     * El manual para la app: los mismos temas que el usuario puede abrir, con
     * los pasos de la app cuando la app los tiene; si no, «se hace en la web».
     *
     * @return array{general: array<int, array>, sections: array<int, array>}
     */
    public static function forApp(User $user, ?Company $company): array
    {
        $can = self::can($user, $company);

        $general = [];
        foreach (self::GENERAL_APP as $key => $topic) {
            if (($topic['section'] ?? null) === 'notifications' && $company === null) {
                continue;
            }
            $general[] = self::appTopic($key, $topic['title'], $topic + ['section' => null], $can);
        }

        $sections = [];
        foreach (Navigation::for($user, $company) as $section) {
            $topics = [];
            foreach ($section['items'] as $item) {
                $route = $item['route'];
                if (! isset(self::TOPICS[$route])) {
                    continue;
                }
                $id = self::anchor($route);
                $topics[] = isset(self::APP[$route])
                    ? self::appTopic($id, $item['label'], self::APP[$route] + ['summary' => self::TOPICS[$route]['summary']], $can)
                    // Sin pantalla en la app: solo de qué se trata y que se hace en la web.
                    : ['id' => $id, 'title' => $item['label'], 'summary' => self::TOPICS[$route]['summary'], 'steps' => [], 'tips' => [], 'section' => null, 'web_only' => true];
            }
            if ($topics !== []) {
                $sections[] = ['key' => $section['key'], 'label' => $section['label'], 'color' => $section['color'], 'topics' => $topics];
            }
        }

        return ['general' => $general, 'sections' => $sections];
    }

    /** Secciones de la app con instrucciones (para comprobar que existen en Flutter). */
    public static function appSections(): array
    {
        return array_values(array_filter(array_merge(array_column(self::APP, 'section'), array_column(self::GENERAL_APP, 'section'))));
    }

    private static function appTopic(string $id, string $title, array $topic, callable $can): array
    {
        $steps = [];
        foreach ($topic['steps'] as $step) {
            [$text, $permission] = is_array($step) ? $step : [$step, null];
            if ($permission === null || $can($permission)) {
                $steps[] = $text;
            }
        }

        return [
            'id' => $id,
            'title' => $title,
            'summary' => $topic['summary'],
            'steps' => $steps,
            'tips' => $topic['tips'],
            'section' => $topic['section'],
            'web_only' => false,
        ];
    }

    private static function can(User $user, ?Company $company): callable
    {
        return function (string|array $permissions) use ($user, $company): bool {
            foreach ((array) $permissions as $permission) {
                if ($user->hasPermissionInCompany($permission, $company)) {
                    return true;
                }
            }

            return false;
        };
    }

    /**
     * El manual de este usuario: secciones del menú con sus temas, más los generales.
     *
     * @return array{general: array<int, array>, sections: array<int, array>}
     */
    public static function for(User $user, ?Company $company, ?array $menu = null): array
    {
        $can = self::can($user, $company);

        $general = [];
        foreach (self::GENERAL as $key => $topic) {
            $when = $topic['when'] ?? null;
            $visible = match (true) {
                $when === 'company' => $company !== null,
                is_string($when) && str_starts_with($when, 'plan:') => (bool) $company?->planAllows(substr($when, 5)),
                default => true,
            };
            if ($visible) {
                $general[] = self::topic($key, $topic['title'], $topic['icon'], $topic, $can, isset($topic['route']) ? route($topic['route']) : null);
            }
        }

        $sections = [];
        foreach ($menu ?? Navigation::for($user, $company) as $section) {
            $topics = [];
            foreach ($section['items'] as $item) {
                if (isset(self::TOPICS[$item['route']])) {
                    $topics[] = self::topic(self::anchor($item['route']), $item['label'], $item['icon'], self::TOPICS[$item['route']], $can, $item['url']);
                }
            }
            if ($topics !== []) {
                $sections[] = ['key' => $section['key'], 'label' => $section['label'], 'icon' => $section['icon'], 'color' => $section['color'], 'topics' => $topics];
            }
        }

        return ['general' => $general, 'sections' => $sections];
    }

    /** Ancla del tema de la pantalla abierta (la opción activa del menú), para el botón de ayuda. */
    public static function anchorFor(array $menu): ?string
    {
        foreach ($menu as $section) {
            foreach ($section['items'] as $item) {
                if ($item['active'] && isset(self::TOPICS[$item['route']])) {
                    return self::anchor($item['route']);
                }
            }
        }

        return null;
    }

    /** Rutas con tema; sirve para comprobar que el manual cubre todo el menú. */
    public static function routes(): array
    {
        return array_keys(self::TOPICS);
    }

    private static function anchor(string $route): string
    {
        return str_replace('.', '-', $route);
    }

    private static function topic(string $id, string $title, string $icon, array $topic, callable $can, ?string $url): array
    {
        $steps = [];
        foreach ($topic['steps'] as $step) {
            [$text, $permission] = is_array($step) ? $step : [$step, null];
            if ($permission === null || $can($permission)) {
                $steps[] = self::format($text);
            }
        }

        return [
            'id' => $id,
            'title' => $title,
            'icon' => $icon,
            'url' => $url,
            'summary' => $topic['summary'],
            'steps' => $steps,
            'tips' => array_map(self::format(...), $topic['tips']),
        ];
    }

    /** Escapa el texto y convierte **negrita**. */
    private static function format(string $text): HtmlString
    {
        return new HtmlString(preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', e($text)));
    }
}
