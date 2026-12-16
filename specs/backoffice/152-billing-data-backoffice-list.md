# SPEC 152 — Listado de datos de facturación de la app en el back office

> **Estado:** Approved · **Depende de:** SPEC 131 (molde de listado y reglas comunes), SPEC 132 (`myapi_payments_admin_access()`), SPEC 138 (tabla `myapi_receipt_billing_data`), SPEC 142 (endpoints de datos de facturación por vivienda y sus estados), SPEC 146 (listado de comprobantes, del que copia la forma) · **Fecha:** 2026-12-16
>
> **Objetivo:** Añadir al back office una página de solo lectura en `admin/content/billing-data` que liste los datos de facturación que los usuarios guardaron en la app, con filtros por condominio, vivienda, usuario y estado.

**Por qué existe esta spec:** los datos de facturación de la SPEC 142 solo se ven de a uno, en el formulario de un pago pendiente (SPEC 148). El operador no puede responder "¿qué datos tiene registrados esta vivienda?" ni revisar cuáles están mal escritos antes de que lleguen a un comprobante. La SPEC 148 dejó fuera cualquier pantalla sobre esa tabla.

---

## Alcance

**Dentro:**

- **`includes/myapi.billing_data_admin.inc`** (nuevo): el listado, su formulario de filtros, sus helpers puros y su consulta.
- **`myapi.module`** (modificar, solo rutas): `admin/content/billing-data` → `MENU_NORMAL_ITEM`, título "Datos de facturación", con `myapi_payments_admin_access()`.
- **Listado** de solo lectura, una fila por registro de `myapi_receipt_billing_data`, con filtros por GET y enlace *Limpiar*.
- **`css/myapi.claims.css`** (modificar): la clase de la fila de filtros se suma al selector existente.
- **`myapi.info`** (modificar): un `files[]`.
- **Tests**: `tests/unit/BillingDataAdminPageTest.php` (nuevo) y ajuste de `ModuleContractTest`.
- **Docs**: `docs/billing-data-list.md` (nuevo).
- **`docs/produccion-checklist.md`** (modificar): enlace *Datos de facturación* en el menú *Navegación*, debajo de *Comprobantes de pago*.

**Fuera de alcance:**

- Crear, editar, activar o borrar datos de facturación desde el back office.
- Los datos que el operador teclea en un pago (`myapi_payment_billing_data`, SPEC 144): se ven en ese pago.
- Exportación CSV.
- Página de detalle.
- Mostrar qué comprobantes usaron cada registro.
- Acceso del `administrador edificio`.
- Cambios de schema, `hook_update_N()` y endpoints `api/v1/...`.

---

## Modelo de datos

Sin estructuras nuevas. Tabla base `myapi_receipt_billing_data` (`b`), con `->extend('PagerDefault')->limit(20)`. Orden: `b.changed DESC`, `b.id DESC`. Todos los joins son `LEFT`.

| Alias | Tabla | Aporta |
|---|---|---|
| `u` | `users` por `b.uid` | cuenta del dueño de los datos |
| `nv` | `node` (`vivienda`) por `b.unit_nid` | vivienda |
| `fnv` | `field_data_field_nombre_vivienda` de la vivienda | nombre de la vivienda |
| `fc` / `nc` | `field_data_field_condominio` de la vivienda → `node` (`condominio`) | condominio |

### Columnas

| # | Columna | Origen | Cuando falta |
|---|---|---|---|
| 1 | Usuario | `u.name`, enlazado a `user/<uid>` | `Usuario eliminado (#uid)`, sin enlace |
| 2 | Condominio | título del condominio | `—` |
| 3 | Vivienda | `field_nombre_vivienda`, o el título de la vivienda | `Vivienda eliminada (#nid)` |
| 4 | Facturar a | `first_name`, `last_name` y `document_number` | — |
| 5 | Contacto | `email` y `phone` | `—` en el que falte |
| 6 | Dirección | `address` | `—` |
| 7 | Estado | etiqueta de `b.status` | valor fuera de catálogo: crudo |
| 8 | Actualizado | `b.changed`, `d/m/Y H:i` | — |

Etiquetas de estado: `active` → "Activo (se usa en los comprobantes)", `inactive` → "Guardado, sin usar", `deleted` → "Eliminado por el usuario". Las claves son las constantes de `includes/myapi.payment_receipt.inc`.

### Filtros GET

Se combinan con AND y sobreviven al paginador. Basura en un parámetro → sin ese filtro (regla de la SPEC 131).

| Parámetro | Validación | Condición |
|---|---|---|
| `condominium` | entero positivo entre las opciones de `myapi_calendar_condominium_options()` | `fc.field_condominio_target_id = N` |
| `unit` | texto recortado, máximo 64 caracteres | `nv.title LIKE %texto% OR fnv.field_nombre_vivienda_value LIKE %texto%` |
| `user` | texto recortado, máximo 64 caracteres | `LIKE %texto%` sobre `u.name`, `u.mail`, `b.first_name`, `b.last_name`, `b.document_number` y `b.email` |
| `status` | `active`, `inactive`, `deleted` o `all` | `b.status = clave`; `all` no filtra |

- Sin el parámetro `status`, el listado muestra solo los `active`: son los que llegarán a un comprobante.
- *Limpiar* es un enlace a `admin/content/billing-data` sin parámetros.
- El texto de los filtros se escapa con `db_like()`: un `%` o un `_` tecleados se buscan como literales.

---

## Plan de implementación

Mismo orden que la SPEC 131: test en rojo → helpers puros → consulta → página → ruta y `.info`.

1. **Helpers puros.** Opciones y etiquetas de estado, validación de cada filtro y armado de las filas. Registro en `myapi.info` y `ModuleContractTest`. Crear `BillingDataAdminPageTest`. Verificar: `make test`, `make stan`.
2. **Consulta y página.** Función que arma la consulta filtrada, formulario de filtros y callback. Ruta en `hook_menu()` y clase CSS. Verificar: `make cc`; en local, cada filtro reduce el resultado.
3. **Documentación.** `docs/billing-data-list.md` y el checklist. Si existe `manual_backoffice/guia/07_comprobantes.md` (SPEC 153), añadir el apartado "Ver los datos de facturación de una vivienda".

`drush updb` no hace falta. Tras desplegar, `drush cc all` y crear a mano el enlace del menú.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] Las tres claves de estado tienen etiqueta; un valor fuera de catálogo se muestra crudo.
- [x] Sin `status` se filtra por `active`; `status=all` no filtra; `status=xyz` se trata como ausente.
- [x] `condominium` ajeno a las opciones y los parámetros en forma de array se ignoran sin error.
- [x] Los filtros de texto se recortan, a 64 caracteres como máximo, y `%` y `_` se buscan como literales.
- [x] Una fila sin usuario muestra `Usuario eliminado (#uid)`; sin vivienda, `Vivienda eliminada (#nid)`; sin condominio, `—`.
- [x] La única celda enlazada es el usuario.
- [x] Un `<script>` en la dirección o en los nombres sale escapado.
- [x] *Limpiar* apunta a `admin/content/billing-data` sin parámetros.
- [x] `ModuleContractTest` y PHPStan pasan.

Manuales en local (`make up`):

- [x] La página responde 200 para `administrator`, `backend` y `uid 1`; 403 para `administrador edificio` y para un autenticado sin roles.
- [x] Sin filtros muestra solo registros "Activo"; con estado "Todos", el total coincide con `SELECT COUNT(*) FROM myapi_receipt_billing_data`.
- [x] Cada filtro por separado reduce el listado a lo esperado.
- [x] Un registro creado desde la app (`POST /api/v1/units/%/billing-data`) aparece arriba del listado.
- [x] Un registro borrado desde la app aparece solo con estado "Eliminado" o "Todos".
- [x] Los filtros sobreviven al pasar de página.
- [x] `git diff -- resources/ myapi.install` está vacío.
- [x] Sin `Warning`, `Notice` ni `Deprecated` en el watchdog.

---

## Decisiones

Todas son propuestas, pendientes de que el usuario las confirme.

1. **Sí: solo lectura; no: editar desde el back office.** Son datos que el usuario declaró. Si el operador necesita otros para un pago, los teclea en ese pago (SPEC 144) y ganan sobre estos.
2. **Sí: por defecto solo los activos.** Es lo que el operador quiere revisar. Los demás están a un filtro de distancia.
3. **Sí: los eliminados se pueden ver.** La fila no se borra (SPEC 142) y los comprobantes antiguos la siguen referenciando.
4. **No: exportación CSV.** Nadie la pidió, y sacaría del sistema cédulas, correos y direcciones de todos los usuarios.
5. **No: página de detalle.** Todos los datos caben en la fila.
6. **Sí: `administrator` y `backend`; no: `administrador edificio`.** El mismo acceso que el listado de comprobantes (SPEC 146, decisión 2).
7. **Sí: página del módulo; no: una View.** La misma razón que la SPEC 146, decisión 1.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| La página muestra cédulas, correos, direcciones y teléfonos de todos los usuarios. | Solo `administrator` y `backend`, que ya los ven en los comprobantes. Sin CSV. |
| El filtro de usuario con `LIKE %texto%` sobre seis columnas recorre la tabla. | Hay pocos registros por vivienda: el volumen es bajo. |
| El operador ve un dato mal escrito y no puede corregirlo aquí. | El doc y el manual explican las dos salidas: que el usuario lo corrija en la app, o teclear los datos correctos en el pago. |
| Una cuenta `backend` ve todos los condominios, porque la consulta no pasa por `node_access`. | Es el acceso por rol de la SPEC 132, igual que en la SPEC 146. |
