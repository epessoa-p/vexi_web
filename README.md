# Vexi — Panel web

SaaS multi-empresa para veterinarias. Cada veterinaria es un *tenant* aislado, con su
plan, su suscripción y sus propios datos.

## Requisitos

- PHP 8.2+
- MySQL 8
- Composer
- Node.js 20+ *(para compilar los estilos; sin él la app funciona igual,
  cargando Bootstrap desde el CDN — ver [Assets](#assets))*
- MySQL corriendo en el puerto que indique `DB_PORT` (en esta máquina, 3317)

## Instalación

```bash
composer install
cp .env.example .env          # ajusta DB_* y VEXI_*
php artisan key:generate
php artisan migrate:fresh --seed
php artisan storage:link        # fotos de mascotas (disco public)
npm install && npm run build  # opcional, ver Assets
php artisan serve
```

## Credenciales de demostración

Todas con la contraseña `Admin@1234`.

| Usuario | Papel |
|---|---|
| `vet@veterinariademo.test` | Profesional de Veterinaria Demo (rol Veterinario): las citas demo están a su nombre. |
| `superadmin@vexi.test` | Operador de la plataforma. Sin empresa: arranca en **Modo Global** y ve todas. |
| `admin@veterinariademo.test` | Administra Veterinaria Demo (plan Premium, activo). |
| `cajero@veterinariademo.test` | Cajero: ventas, caja y gastos, sin acceso clínico. Sirve para ver el filtrado en acción. |
| `admin@veterinariaprueba.test` | Administra Veterinaria Prueba (plan Básico en prueba, con un override de sucursales). |

Hay **dos** veterinarias sembradas a propósito (Veterinaria Demo trae además 3
propietarios y 5 mascotas de ejemplo): con una sola no se puede comprobar
a mano que el aislamiento funciona.

## Arquitectura

La referencia completa está en
[`../ARQUITECTURA-EMPRESAS-PLANES-PERMISOS.md`](../ARQUITECTURA-EMPRESAS-PLANES-PERMISOS.md).
En resumen, cada petición atraviesa cuatro capas en este orden:

```
¿La suscripción de la empresa está vigente?   → EnsureSubscriptionActive
    └─ ¿El plan incluye el módulo?            → CheckPlanModule       (plan:agenda, plan:pos…)
        └─ ¿El usuario tiene el permiso?      → CheckPermission       (branches.create…)
            └─ ¿Queda cupo en el plan?        → planLimitReached()    (solo al CREAR)
```

El **superadmin** (`users.is_super_admin`) salta las cuatro.

### Aislamiento entre empresas

`App\Support\Tenancy` guarda la empresa activa de la petición; el trait
`BelongsToCompany` + `CompanyScope` filtran e inyectan `company_id`
automáticamente en `Branch`, `Caja`, `Cargo`, `Personal`, `Client`, `Pet`,
`PetWeight`, `Species` y `Breed`. El código de negocio
nunca escribe `where('company_id', …)`.

Tres estados, y la diferencia entre los dos últimos importa:

| Estado | Efecto |
|---|---|
| Con empresa | Filtra por ese `company_id`. |
| Sin empresa | **Fail-closed**: no devuelve nada. Nunca "todo". |
| Sin restricción | Modo Global del superadmin: sin filtro. |

Son modelos **globales** (nunca llevan el trait): `User`, `Company`, `Role`,
`Permission`, `Plan`, `Subscription`.

### Planes y suscripciones

Un plan define **módulos** (`Plan::MODULES`: agenda, consultas, vacunas,
laboratorio, hospitalizacion, inventario, compras, pos, caja, servicios,
estadisticas, recordatorios) y **límites**
(`max_users`, `max_branches`, `max_products`; `NULL` = ilimitado).

`Plan::PERMISSION_MODULE_FEATURES` decide qué módulo de permisos exige qué
módulo de plan. Lo que **no** figura ahí es administrativo y está siempre
disponible (empresas, usuarios, roles, cargos, personal, sucursales). Hoy la
única entrada es `cajas => caja`: la ruta lleva `plan:caja` y el menú oculta el
enlace, de modo que el guardia es real y no solo visual.

Cada empresa tiene **una** suscripción, cuyo estado se **deriva de las fechas**:
una vencida corta el acceso sola, sin que el operador toque nada. Dentro de
`grace_days` se puede consultar pero no registrar cambios.

Los **overrides** de la suscripción (`max_*_override`, `features_override`)
permiten ampliar o recortar el plan para una empresa concreta sin tocar el plan
global.

## Assets

Los estilos son Bootstrap 5.3 compilado con Vite desde `resources/scss/`.
`resources/views/layouts/partials/assets.blade.php` detecta si existe el
manifest de Vite: si no lo hay (máquina sin Node, clon recién hecho) carga
Bootstrap desde el CDN para que la app siga funcionando. En cuanto ejecutes
`npm run build`, Vite toma el control solo.

## Tests

```bash
php artisan test
```

Cubren el aislamiento entre empresas, el bypass del superadmin, los cuatro
estados de suscripción, los límites de plan con sus overrides y el filtrado por
permisos.

## Deuda técnica conocida

- **`CargoController` modifica roles globales.** Un administrador de una
  veterinaria que edite un cargo apuntando a un rol existente reescribe los
  permisos de ese rol **para todas las empresas**. Está contenido tras
  `check-permission:cargos.*`, pero hay que rediseñarlo (roles por empresa, o
  permisos de cargo desacoplados del rol).
- **Soft delete e índices únicos.** `users.email`, `roles.slug`,
  `companies.tax_id` y `plans.slug` son `unique` sin incluir `deleted_at`: un
  registro borrado bloquea ese valor para siempre.

## Notificaciones (campana)

La campana de la barra superior junta dos cosas:

- **Requiere atención** (`App\Support\Alerts`): se calcula en vivo y desaparece
  sola al resolverse — pacientes esperando, tus citas en 2 h, citas sin
  confirmar, revisiones vencidas sin cita, dosis atrasadas, vacunas atrasadas,
  agotados, vencidos, stock bajo y lotes por vencer. Respeta plan y permisos;
  se cachea 60 s por persona.
- **Novedades** (`user_notifications`, `App\Support\Notifier`): avisos
  personales con leído/no leído — cita asignada, movida o cancelada, paciente
  que llegó, resultados de laboratorio listos (a quien los pidió) y abonos
  recibidos (a quien tiene `reports.finance`). Nunca se avisa a quien hizo la
  acción. Las leídas se borran a los 90 días con `model:prune` (programado en
  `routes/console.php`; en el servidor hace falta el cron de `schedule:run`).

## API para la app móvil (`/api/v1`)

Tokens de Sanctum (vencen a los 90 días, `SANCTUM_EXPIRATION` en minutos).
Cada petición lleva `Authorization: Bearer <token>`, `X-Company-Id` y
`Accept: application/json`. Capas: `auth:sanctum → api.tenant →
api.subscription → api.plan → api.permission`, iguales a la web.

| Método | Ruta | Para qué |
|---|---|---|
| POST | `/auth/login` | email, password, device_name → token + perfil |
| GET | `/me` | usuario, veterinarias, permisos, plan y suscripción |
| PUT | `/me/password` | cambia la clave y cierra las otras sesiones |
| POST | `/auth/logout` | revoca el token actual |
| GET | `/home` | resumen del día, próximas citas, alertas, no leídas |
| GET/POST | `/notifications`, `/notifications/{id}/read`, `/notifications/read-all` | campana |
| GET | `/appointments?date=` o `?from=&to=` (`&mine=1`) | agenda |
| GET/POST | `/appointments/{id}`, `/appointments/{id}/{confirm\|check_in\|start\|finish\|no_show\|cancel}` | detalle y estados |
| GET | `/appointments/options` | profesionales, servicios (con duración) y sucursales |
| POST/PUT | `/appointments`, `/appointments/{id}` | agendar y reprogramar (valida solapamientos; en el PUT lo que no se envía se conserva) |
| GET/POST | `/waiting-room`, `/appointments/{id}/assign` | sala de espera, llegada sin cita y asignar profesional |
| GET/POST/PUT | `/clients?q=`, `/clients/{id}` | propietarios: búsqueda, ficha (mascotas y saldo), alta y edición |
| GET | `/pets/options` | especies con sus razas, sexos, tamaños y estados |
| POST/PUT | `/pets`, `/pets/{id}` | alta y edición de mascotas (en el PUT lo que no se envía se conserva) |
| POST/DELETE | `/pets/{id}/photo` | foto de la mascota (multipart, campo `photo`, hasta 4 MB) |
| GET | `/pets?q=`, `/pets/{id}` | búsqueda y ficha (propietario, salud, pesos, citas) |
| GET | `/pets/{id}/consultations`, `/consultations/{id}` | historial y expediente |
| GET | `/consultations/options` | catálogos y sugerencias para el formulario |
| POST | `/consultations`, `/appointments/{id}/consultation` | abrir consulta (sin cita o al atender una cita) |
| PUT | `/consultations/{id}` (`finish: true` para cerrar) | guardar; los listados que no se envían se conservan |
| POST | `/consultations/{id}/followups` | seguimiento |
| GET | `/consultations?status=in_progress`, `?review=due` (`&mine=1`) | borradores para retomar y revisiones pendientes |
| GET | `/consultations/{id}/prescription.pdf` | receta en PDF (A5); en la web: `/consultas/{id}/receta.pdf` |
| POST | `/consultations/{id}/prescription/{item}/dispense` | entregar un medicamento vinculado y descontarlo del stock |
| DELETE | `/consultations/{id}` | descartar un borrador (una consulta finalizada no se borra) |
| GET | `/vaccinations/due?tab=overdue\|upcoming` | atrasadas y próximas |
| GET/POST | `/pets/{id}/vaccination-options`, `/pets/{id}/vaccinations` | registrar aplicación (`?vaccination_id=` al corregir) |
| PUT/DELETE | `/vaccinations/{id}` | corregir o anular (la dosis vuelve al stock) |
| GET/POST | `/pets/{id}/deworming-options`, `/pets/{id}/dewormings` | registrar desparasitación |
| PUT/DELETE | `/dewormings/{id}` | corregir o anular |
| GET | `/pets/{id}/health-card.pdf` | carnet sanitario en PDF |
| GET | `/hospitalizations`, `/hospitalizations/{id}` | internados (`?pet_id=` = historial de la mascota), tratamientos, tomas, evolución, alta y `actions` |
| GET | `/hospitalizations/options` | estados, espacios libres, profesionales, vías y productos (`?pet_id=`, `?consultation_id=`, `?hospitalization_id=`) |
| POST | `/hospitalizations` | ingreso (sin fecha = ahora; el propietario sale de la mascota) |
| POST | `/doses/{id}/give`, `/doses/{id}/skip`, `/hospitalizations/{id}/records` | tomas y cuidados (`condition` cambia el estado clínico; sin fecha = la del servidor) |
| POST | `/hospitalizations/{id}/kennel`, `/hospitalizations/{id}/treatments`, `/hospitalizations/{id}/treatments/{t}/stop` | espacio y tratamientos |
| POST | `/hospitalizations/{id}/discharge`, `/hospitalizations/{id}/cancel` | alta o fallecimiento, y anulación (`hospitalizations.create`) |
| GET | `/products?q=&status=low\|out`, `/products/{id}`, `/products/expiring` | inventario |
| GET | `/products/lookup?code=` | producto por código de barras o código interno, exacto (404 `product_not_found`) |
| GET | `/products/{id}/movements` | kardex (`inventory.view`) |
| GET/POST | `/stock-movements/options`, `/stock-movements` | conteo físico, entrada o salida (`inventory.create`; las transferencias, solo en la web) |
| GET | `/home` → `finance` | cobrado hoy y en el mes (vs. los mismos días del mes anterior) y por cobrar; solo con `reports.finance` y el módulo de ventas |
| GET | `/reports/summary?preset=this_month\|last_month\|last_30\|last_90\|this_year\|last_year&branch_id=` | Reportes › Resumen: ingresos, utilidad, ventas, consultas, comparaciones, lectura en lenguaje claro (`reports.finance`, módulos `estadisticas` y `pos`) |
| GET | `/receivables?q=&overdue=1`, `/clients/{id}/receivables` | deudores con recordatorio por WhatsApp, cobros recientes; lo que debe un cliente venta por venta (`sales.view`) |
| GET/POST | `/payments/options`, `/sales/{id}/payments` | métodos de pago y cajas abiertas; abono con las reglas de la web y recibo por WhatsApp (`sales.create`) |
| GET | `/finance/options?group=general\|basico\|proveedor\|personal` | categorías del grupo, `default_category_id`, proveedores, personal, `sources`, cuentas, cajas abiertas (`expenses.create`) |
| GET/POST | `/finance/expenses?from=&to=&group=&category=&source=`, `/finance/expenses` | gastos con `total` sin anulados; alta con `source` (account/cash/external) y `receipt` opcional |
| GET/PATCH | `/finance/expenses/{id}`, `/finance/expenses/{id}/cancel` | detalle; anular con `cancel_reason` (el dinero vuelve) |
| GET | `/finance/basics?month=YYYY-MM` | control del mes de los servicios básicos |
| GET/POST/PUT | `/finance/expense-categories` | categorías con `type` y `frequency` |
| GET/POST/PUT | `/finance/accounts`, `/finance/accounts/{id}/movements`, `/finance/accounts/{id}/transfer`, `PATCH /finance/movements/{id}/cancel` | cuentas, extracto, ingreso/egreso, transferencia y anulación (módulo `finanzas`) |
| GET | `/commissions/pending`, `/commissions/summary?from=&to=`, `/commissions/professionals/{user}?from=&to=` | por pagar (cualquier fecha), resumen y detalle (`commissions.view`, módulo `comisiones`) |
| POST | `/commissions/professionals/{user}/settle` | liquidar: `period_start`, `period_end`, `notes` y el origen del dinero (`source`…) (`commissions.create`) |
| GET/PATCH | `/commissions/settlements`, `/commissions/settlements/{id}`, `/commissions/settlements/{id}/cancel` | historial, comprobante y anulación (`commissions.edit`) |
| GET | `/me/commissions?from=&to=` | las comisiones del usuario conectado (sin permisos extra) |
| GET | `/lab/options` | estudios activos por categoría y profesionales |
| GET | `/lab?status=open\|completed\|…&pet_id=&consultation_id=&q=` (`&mine=1`) | estudios; `out_of_range` cuenta los valores fuera de referencia |
| POST | `/lab` | solicitar uno o varios estudios (uno por tipo); el propietario y la fecha salen de la mascota y del día de la veterinaria |
| GET | `/lab/{id}` | detalle: resultados con `flag` (`low`/`high`/`normal`), `rows` para cargar, adjuntos, seguimiento y acciones posibles |
| PUT | `/lab/{id}/results` (`finish: true` para completar) | guardar resultados; lo que no se envía se conserva. Al completar avisa a quien lo solicitó |
| POST | `/lab/{id}/{start\|deliver\|cancel}` | en proceso, entregado o anulado (`cancel_reason`) |
| POST/GET/DELETE | `/lab/{id}/attachments`, `/lab/{id}/attachments/{a}` | fotos o PDF del informe (multipart `files[]`, hasta 10 MB c/u) |
| GET | `/lab/{id}/report.pdf` | informe en PDF (A4, con las fotos adjuntas); en la web: `/laboratorio/{id}/informe.pdf` |

Errores con `code`: `company_required` (409), `company_forbidden`,
`permission_denied`, `plan_module_missing`, `subscription_inactive`,
`subscription_grace_readonly` (403); validación en 422 con `errors`.
De negocio (422): `appointment_closed`, `invalid_transition`,
`consultation_closed`, `cannot_dispense`, `lab_closed`, `lab_not_ready`.

## Módulos clínicos

| Módulo | Rutas | Permisos | Plan |
|---|---|---|---|
| Clientes / propietarios | `/clientes` | `clients.*` | administrativo (siempre) |
| Mascotas y ficha del paciente | `/mascotas` | `pets.*` | administrativo (siempre) |
| Especies y razas | `/configuracion/especies` | `species.*` | administrativo (siempre) |
| Servicios | `/configuracion/servicios` | `services.*` | administrativo (siempre) |
| Agenda y citas | `/agenda` | `appointments.*` | `agenda` |
| Sala de espera | `/sala-de-espera` | `appointments.*` | `agenda` |
| Consultas, recetas y seguimiento | `/consultas` | `consultations.*` | `consultas` |
| Laboratorio: solicitudes, resultados e informe | `/laboratorio` | `lab_requests.*`, `lab_results.edit` | `laboratorio` |
| Catálogo de estudios y valores de referencia | `/configuracion/estudios` | `lab_studies.*` | `laboratorio` |
| Hospitalización: admisión, tratamientos, cuidados, costos y alta | `/hospitalizacion` | `hospitalizations.*` | `hospitalizacion` |
| Jaulas y espacios de internación | `/configuracion/espacios` | `kennels.*` | `hospitalizacion` |
| Reportes: resumen, finanzas, ventas, clínica e inventario; Excel e impresión | `/reportes` | `reports.view`, `reports.finance`, `reports.export` | `estadisticas` |
| Vacunación (calendario, aplicaciones, desparasitaciones, carnet) | `/vacunacion`, `/mascotas/{id}/carnet`, `/mascotas/{id}/carnet.pdf` | `vaccinations.*` | `vacunas` |
| Catálogo de vacunas y protocolos | `/configuracion/vacunas` | `vaccines.*` | `vacunas` |
| Productos y kardex | `/inventario/productos` | `products.*` | `inventario` |
| Movimientos (entradas, salidas, ajustes, transferencias) y vencimientos | `/inventario/movimientos`, `/inventario/vencimientos` | `inventory.*` | `inventario` |
| Categorías de productos | `/configuracion/categorias-productos` | `products.*` | `inventario` |
| Punto de venta, ventas, devoluciones y anulación | `/ventas/nueva`, `/ventas` | `sales.*` | `pos` |
| Cuentas por cobrar | `/cuentas-por-cobrar` | `sales.view` (abonos: `sales.create`) | `pos` |
| Métodos de pago | `/configuracion/metodos-de-pago` | `sales.*` | `pos` |
| Caja (apertura, movimientos, arqueo y cierre) | `/caja` | `cash.*` | `caja` |
| Gastos y sus categorías | `/gastos`, `/configuracion/categorias-gastos` | `expenses.*` | `caja` |
| Proveedores | `/proveedores` | `suppliers.*` | `compras` |
| Compras, recepción y pagos a proveedores | `/compras` | `purchases.*` | `compras` |
| Cuentas por pagar | `/cuentas-por-pagar` | `purchases.view` | `compras` |
| Perfil profesional (matrícula, firma) | `/mi-perfil-profesional` | — (cada usuario el suyo) | — |

Las rutas clínicas llevan el middleware `tenant` (`RequireTenant`): sus datos
son siempre de **una** veterinaria, así que en Modo Global el superadmin debe
"entrar como" una empresa.

Cada veterinaria nueva arranca con un catálogo de especies y razas
(`App\Support\ClinicalCatalog`), idempotente y editable; el botón
«Restaurar catálogo base» agrega lo que falte sin tocar lo editado.

### Agenda

- El calendario usa FullCalendar 6 desde jsDelivr (solo en `/agenda`) y trabaja
  en modo UTC con horas "de pared": la hora que se ve es la hora local de la
  veterinaria, sin importar la zona del navegador.
- La zona horaria de la app es `America/La_Paz` por defecto (`APP_TIMEZONE`), y
  `SetTenant` aplica la de la veterinaria activa en cada petición.
- Un profesional no puede tener dos citas activas que se crucen; las
  canceladas y las de "no asistió" liberan el horario.
- Estados: Pendiente → Confirmada → En espera → En atención → Atendida, más
  Cancelada y No asistió. Las transiciones válidas están en
  `Appointment::TRANSITIONS`.

### Consultas

- Se inician desde la cita o la sala de espera ("Iniciar consulta" / "Atender"):
  la cita pasa a *En atención* y queda *Atendida* al finalizar la consulta.
  También se puede abrir una consulta sin cita desde la ficha de la mascota.
- Mientras está *En proceso* se guarda como borrador. Para finalizarla hace
  falta un diagnóstico principal. Una consulta **finalizada no se edita ni se
  elimina**: la evolución posterior se registra como seguimiento.
- Al finalizar, el peso medido pasa al historial de peso de la mascota.
- La receta (`/consultas/{id}/receta`) es una vista A5 imprimible; el botón
  "Imprimir / guardar como PDF" usa el diálogo del navegador. Lleva la
  matrícula, la especialidad y la firma del perfil profesional del veterinario.

### Vacunas y desparasitaciones

- Cada vacuna del catálogo tiene un protocolo: N dosis de serie cada X días y
  refuerzo cada Y días. Al registrar una aplicación, la próxima dosis se
  calcula sola (`Vaccine::nextDueDate`); se puede cambiar o dejar sin programar.
- Una dosis pendiente deja de contar cuando se registra una aplicación
  posterior de la misma vacuna (`Vaccination::pendingDue`). En
  desparasitaciones, una "interna y externa" cubre a las dos, pero una externa
  no cubre una interna (`Deworming::pendingDue`).
- Intervalos por defecto de desparasitación y ventana de "próximas" en
  `config/vexi.php` (`deworming`, `health_alert_days`).

### Farmacia e inventario

- La existencia es **por sucursal** y solo cambia a través de `App\Support\Stock`
  (`receive`, `consume`, `adjust`, `transfer`, `reverse`), que en la misma
  transacción deja el movimiento en el kardex con su saldo, actualiza el
  caché `product_stocks` y los lotes. Si la veterinaria no tiene sucursales,
  se crea "Sucursal principal" en el primer movimiento.
- Los movimientos son **inmutables**: un error se corrige con un ajuste o con
  una anulación (`Stock::reverse`), nunca borrando.
- Productos con "controlar lotes": exigen lote al entrar; las salidas consumen
  primero el lote que vence antes (FEFO) y nunca uno vencido, salvo que se
  elija a propósito (p. ej. al darlo de baja).
- Integración clínica (solo si el plan incluye `inventario`):
  - Medicamentos de la receta vinculados a un producto → botón *Dispensar* en
    la consulta finalizada (no deja entregar sin stock).
  - *Insumos utilizados* en la consulta → se descuentan al finalizarla. Como
    ya se usaron, admiten faltante y la existencia queda en negativo, visible.
  - Vacuna del catálogo vinculada a un producto → al aplicarla sale una dosis
    (del lote anotado o por FEFO) y, sin lote anotado, la aplicación toma el
    del frasco usado. Lo mismo con desparasitaciones. Borrar el registro
    devuelve la unidad con un movimiento de anulación.
- El límite `max_products` del plan se comprueba al crear productos.

### Ventas y caja

- Toda venta pasa por `App\Support\Sales` (`create`, `addPayment`,
  `returnItems`, `cancel`), que en una sola transacción mantiene coherentes la
  venta, el stock (kardex) y la caja. Las ventas no se borran: se anulan.
- **Qué descuenta stock lo decide el servidor:** un producto de mostrador sí;
  uno que viene de una consulta o internación ya salió del inventario y solo se
  cobra.
- **Pendiente de cobro** (`App\Support\Billables`): al elegir la mascota, el POS
  ofrece sus consultas finalizadas, estudios no anulados e internaciones
  cerradas. Cada uno se cobra una sola vez (`sale_id`), siempre al propietario
  de la mascota; al anular la venta queda otra vez pendiente. El cajero puede
  ajustar precios o quitar líneas en el carrito.
- **Pagos:** pago mixto; si se entrega de más, el excedente es vuelto y solo
  puede salir del efectivo. Con saldo pendiente la venta es a crédito y exige
  cliente; los abonos posteriores entran por la caja como "Cobro de deuda".
- **Devoluciones y anulación:** los productos vuelven al **mismo lote** del que
  salieron (`Stock::restoreFrom`). El importe se descuenta primero del saldo
  pendiente y el resto se reembolsa desde una caja abierta.
- **Caja:** con el módulo `caja`, cobrar exige un turno abierto. El arqueo
  compara el efectivo contado con el esperado (saldo inicial + movimientos en
  efectivo); los demás métodos se informan por separado. Un turno cerrado no
  admite más movimientos, y un gasto que salió de él ya no se puede eliminar.
- Numeración correlativa por veterinaria (`V-000001`). El comprobante es un
  ticket interno de 80 mm, no una factura.

### Compras y proveedores

- Toda compra pasa por `App\Support\Purchases` (`create`, `receive`,
  `closeWithDifferences`, `addPayment`, `cancel`), que mantiene coherentes la
  compra, el stock y la caja. Numeración correlativa por veterinaria (`C-000001`).
- Totales: subtotal de líneas (cada una con su descuento) − descuento general,
  más el **impuesto** (% configurable por compra).
- **Recepción** parcial o total: lo recibido entra al stock de la sucursal de
  la compra con su lote y vencimiento, al costo real de la línea, que pasa a
  ser el precio de compra del producto. No se recibe más de lo pendiente.
- **Cerrar con diferencias**: lo que no llegó deja de esperarse y el saldo con
  el proveedor se recalcula sobre lo recibido (mismo descuento e impuesto, en
  proporción).
- **Pagos**: parciales o totales, nunca por encima del saldo; si salen de una
  caja abierta quedan como egreso en su arqueo. Una compra solo se anula si no
  tiene recepciones ni pagos.

### Laboratorio

- Cada estudio elegido crea su propia solicitud: Solicitado → En proceso →
  Completado → Entregado, más Anulado (con motivo). Guardar resultados la pone
  en proceso.
- Cada resultado **copia** nombre, unidad y referencia: editar el catálogo no
  altera informes ya emitidos. Si el valor es numérico y hay rango, se marca
  alto o bajo (`LabResult::flag`).
- Completado, el resultado queda bloqueado. Para corregirlo se anula con motivo
  y se solicita de nuevo; ya entregado no se anula.
- El catálogo base trae estudios y parámetros **sin valores de referencia ni
  precio**, porque dependen de especie, método, laboratorio y plaza: los define
  cada veterinaria.
- Un estudio se puede cobrar desde que se solicita. Anular uno ya cobrado no
  toca la venta: la ficha avisa y la devolución se registra aparte, porque quien
  corrige un resultado no siempre maneja caja.
- Los adjuntos van al disco privado (`storage/app/private/lab`) y solo se
  sirven por `lab.attachments.show`, con sesión, permiso y empresa activa. La
  ruta automática `/storage` del disco privado está desactivada.

### Reportes

- Cinco pantallas, cada una responde una pregunta: **Resumen** (¿cómo va la
  veterinaria?), **Finanzas**, **Ventas**, **Clínica** e **Inventario**. Un solo
  filtro arriba (período, agrupación y sucursal) gobierna todo lo de abajo.
- **Una sola definición de cada cifra** (`App\Support\Reports\ReportData`), que
  usa también el panel de inicio:
  - *Ingresos*: dinero cobrado menos reembolsos. Lo fiado cuenta al cobrarse.
  - *Ventas*: lo vendido sin anuladas, descontando devoluciones y repartiendo el
    descuento general entre las líneas, así la suma por producto da el total.
  - *Costo*: unidades vendidas al precio de compra **actual** del producto.
  - *Utilidad estimada*: ingresos − costo − gastos. Las compras no se restan: es
    stock hasta que se vende. Es una orientación, no un balance contable.
- **Comparación justa**: "Este mes" se compara con los mismos días del mes
  anterior; sin base no se muestra porcentaje.
- **Permisos**: `reports.view` ve Clínica e Inventario sin importes;
  `reports.finance` ve el dinero (Resumen, Finanzas, Ventas y valor del
  inventario); `reports.export` descarga Excel. El veterinario solo tiene
  `reports.view`.
- **Gráficos** propios en SVG (sin librerías), con paleta validada para
  daltonismo, lectura con puntero o flechas del teclado, y cada gráfico con su
  tabla de datos. Vacunas e internaciones no tienen sucursal: el filtro de
  sucursal no las afecta y la pantalla lo avisa.
- **Excel**: `.xlsx` real con números como números y textos como texto (nunca
  fórmulas). Requiere la extensión `zip` de PHP. **PDF**: desde "Imprimir o
  PDF", con una hoja de estilos que deja solo el contenido.
- La demo siembra seis meses de actividad (`seedReportHistory`). Esas ventas no
  generan kardex: es historia ya cerrada.
### Hospitalización

- Un paciente tiene una sola internación activa y un espacio aloja a un solo
  paciente. Estados: Internado → Alta o Fallecido, más Anulada (con motivo).
- Un tratamiento genera sus tomas por adelantado, de la primera toma a la fecha
  final inclusive, con un tope de `Hospitalizations::MAX_DOSES` (200).
- Aplicar una toma con producto descuenta stock (FEFO, motivo `hospitalization`)
  y crea su cargo al precio de venta. La toma se registra aunque falte stock: el
  saldo queda en negativo, porque el medicamento ya se administró. Una toma
  aplicada no se revierte y su cargo no se quita.
- Omitir una toma exige motivo. Suspender un tratamiento cancela sus tomas
  pendientes y conserva las ya registradas.
- Los registros de cuidados actualizan el estado del paciente, y el peso pasa a
  la ficha de la mascota.
- La estadía se cuenta por día o fracción (`stayDays`). Se cobra en el POS solo
  después del alta o el fallecimiento, con el total definitivo; las tomas de un
  mismo producto se agrupan en una línea. Un adelanto durante la internación se
  registra aparte, como otro concepto: no se descuenta solo del total.
- El alta cancela las tomas pendientes, libera el espacio y bloquea la
  internación. Fallecimiento también marca a la mascota. Solo se anula un ingreso
  sin registros ni tomas aplicadas.
- `hospitalizations.edit` cubre el cuidado diario; admitir, dar de alta y anular
  piden `hospitalizations.create`.
