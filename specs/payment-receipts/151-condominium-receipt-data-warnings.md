# SPEC 151 — Avisos de datos fiscales incompletos y numeración de comprobantes por condominio

> **Estado:** Implemented · **Depende de:** SPEC 138 (campos fiscales del condominio, `field_receipt_start_number` y tabla `myapi_receipt_sequences`), SPEC 139 (qué imprime el PDF y qué logo acepta), SPEC 144 (bloque "Datos de facturación" del formulario de pago), SPEC 146 (listado de comprobantes) · **Fecha:** 2026-12-16
>
> **Objetivo:** Que el operador sepa, antes de que se emita un comprobante, que al condominio le faltan RUC, dirección, teléfono o logo, y que vea en el formulario del condominio cuál fue el último número de comprobante emitido.

**Por qué existe esta spec:** los cuatro datos del condominio que imprime el comprobante son opcionales. Si falta alguno, el PDF sale con el hueco y nadie se entera hasta que un residente lo recibe. Además, el contador de cada condominio vive en una tabla que el back office no muestra, y el campo "Número inicial de comprobantes" sigue editable después del primer comprobante, cuando ya no tiene efecto.

---

## Alcance

**Dentro:**

- **`includes/myapi.condominium_receipt.inc`** (nuevo): qué datos le faltan a un condominio, cuál es su último número emitido y los tres avisos.
- **`myapi.module`** (modificar, solo glue): `myapi_form_condominio_node_form_alter()`, que delega en el include nuevo.
- **Formulario del condominio**: bloque "Comprobantes de pago" con el último número emitido y el aviso de datos incompletos; "Número inicial de comprobantes" deshabilitado cuando ya hay contador.
- **Formulario del pago** (`includes/myapi.payment_billing.inc`, modificar): aviso en el bloque "Datos de facturación" cuando al condominio del pago le faltan datos.
- **Listado de comprobantes** (`includes/myapi.payment_receipts_admin.inc`, modificar): aviso plegado con los condominios incompletos.
- **`myapi.info`** (modificar): un `files[]`.
- **Tests**: `tests/unit/CondominiumReceiptTest.php` (nuevo) y ajustes de `PaymentBillingFormTest` y `PaymentReceiptsAdminPageTest`. `ModuleContractTest` no cambia: lee `myapi.info` y debe seguir pasando.
- **Docs**: `docs/condominium.md`, `docs/payment-billing-form.md` y `docs/payment-receipts-list.md`.

**Fuera de alcance:**

- Hacer obligatorios los cuatro campos.
- Impedir la emisión del comprobante cuando faltan datos.
- Cambiar o reiniciar el contador desde el back office.
- Validar el RUC con su dígito verificador.
- Regenerar comprobantes ya emitidos cuando el condominio completa sus datos.
- Cambios de schema, `hook_update_N()` y endpoints `api/v1/...`.

---

## Comportamiento

### Qué es "dato incompleto"

| Dato | Campo | Falta cuando |
|---|---|---|
| RUC / Cédula | `field_ruc` | Está vacío o solo tiene espacios |
| Dirección | `field_direccion` | Está vacío o solo tiene espacios |
| Teléfono | `field_telefono` | Está vacío o solo tiene espacios |
| Logo | `field_logo` | `myapi_payment_receipt_pdf_logo_path()` devuelve `NULL` |

El logo usa la misma función que el PDF: si el PDF no lo va a dibujar (no hay archivo, no es PNG ni JPEG, o está dañado), aquí cuenta como que falta.

### Formulario del condominio

Bloque "Comprobantes de pago", al editar un condominio existente:

| Situación | Texto |
|---|---|
| El condominio tiene contador | "Último comprobante emitido: 000026" |
| No tiene contador | "Este condominio todavía no ha emitido comprobantes. El primero llevará el número inicial indicado abajo." |
| Le faltan datos | "Los comprobantes de este condominio saldrán sin: RUC / Cédula, Logo. Complete esos datos en este formulario." |

- Con contador, "Número inicial de comprobantes" se muestra deshabilitado, con la nota "Ya no se puede cambiar: el condominio ya emitió comprobantes."
- En un condominio nuevo el bloque no aparece.

### Formulario del pago

En el bloque "Datos de facturación", solo cuando el pago está guardado, tiene vivienda, **no** tiene comprobante todavía y a su condominio le faltan datos:

> El comprobante de este pago saldrá sin: RUC / Cédula, Logo. Son datos del condominio *Nombre*.

El nombre del condominio enlaza a `node/<nid>/edit` cuando el operador puede editarlo (`node_access('update')`); si no, va sin enlace.

### Listado de comprobantes

Encima de los filtros, un bloque plegado (`fieldset` colapsado): "Condominios con datos incompletos (3)". Al abrirlo, una línea por condominio con lo que le falta, enlazado a su edición con la misma regla. Sin condominios incompletos, el bloque no aparece.

### Reglas comunes

- Los avisos son texto dentro de la página, no mensajes de `drupal_set_message()`.
- Ningún aviso impide guardar, verificar ni emitir.
- Un fallo al calcular un aviso se registra en el watchdog y la página se muestra sin él.

---

## Plan de implementación

1. **Helpers puros.** `includes/myapi.condominium_receipt.inc`: datos que faltan, último número y los textos. Registro en `myapi.info`, que es lo que `ModuleContractTest` comprueba. Crear `CondominiumReceiptTest`. Verificar: `make test`, `make stan`.
2. **Formulario del condominio.** `hook_form_FORM_ID_alter()` en `myapi.module` y el bloque. Verificar: `make cc`; en local, un condominio con contador y otro sin él.
3. **Formulario del pago.** Aviso en el bloque de la SPEC 144 y ajuste de `PaymentBillingFormTest`. Verificar: `make test`.
4. **Listado de comprobantes.** Bloque plegado y ajuste de `PaymentReceiptsAdminPageTest`. Verificar: `make cc`, `make test`.
5. **Documentación.** Los tres docs. Si existe `manual_backoffice/guia/07_comprobantes.md` (SPEC 153), actualizar el apartado "Datos del condominio".

`drush updb` no hace falta. Tras desplegar, `drush cc all`.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] Un condominio con los cuatro datos no tiene faltantes; con RUC de solo espacios, falta el RUC.
- [x] Un logo que no es PNG ni JPEG cuenta como faltante.
- [x] El último número sale con el mismo formato de seis dígitos que el PDF; sin fila en `myapi_receipt_sequences` es `NULL`.
- [x] Con contador, "Número inicial de comprobantes" queda deshabilitado; sin contador, editable.
- [x] El aviso del pago aparece solo en un pago guardado, con vivienda, sin comprobante y con condominio incompleto.
- [x] El enlace al condominio existe solo con permiso de edición.
- [x] El bloque del listado no existe cuando ningún condominio está incompleto.
- [x] Los nombres de condominio salen escapados.
- [x] `ModuleContractTest` y PHPStan pasan.

Manuales en local (`make up`):

- [x] El formulario de un condominio con comprobantes muestra su último número, igual al de la tabla `myapi_receipt_sequences`.
- [x] Quitar el logo de un condominio hace aparecer el aviso en su formulario, en un pago pendiente de ese condominio y en el listado.
- [x] Completar los cuatro datos hace desaparecer los tres avisos.
- [x] Guardar un condominio con el número inicial deshabilitado no cambia su valor ni el contador.
- [x] Sin `Warning`, `Notice` ni `Deprecated` en el watchdog.

---

## Decisiones

Confirmadas al aprobar la spec.

1. **Sí: avisos; no: campos obligatorios.** Hacerlos obligatorios bloquearía cualquier edición de los condominios que hoy no los tienen, y el logo puede no existir. El aviso informa sin frenar el trabajo.
2. **Sí: el comprobante se sigue emitiendo aunque falten datos.** Un comprobante nunca bloquea un pago (SPEC 140).
3. **Sí: el aviso se muestra en tres sitios.** En el condominio es donde se arregla; en el pago es donde todavía se está a tiempo; en el listado es donde se revisa todo.
4. **Sí: el logo se evalúa con la función del PDF; no: solo "el campo tiene archivo".** Así el aviso nunca contradice lo que el PDF imprime.
5. **Sí: el número inicial se deshabilita cuando ya hay contador.** Evita que el operador lo cambie creyendo que tiene efecto.
6. **Sí: el último número va en el formulario del condominio; no: en una página nueva.** Es un dato del condominio y no justifica otra pantalla.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| Al desplegar, casi todos los condominios aparecerán como incompletos. | Es la información que se busca. El bloque del listado va plegado, con el número en el título. |
| Evaluar el logo de todos los condominios en cada carga del listado (también al paginar o filtrar) decodifica con GD la imagen de cada condominio que tiene logo. Son alrededor de cien condominios. | Los logos son pequeños. Se mide la página tras desplegar; si se vuelve lenta, se guarda el resultado en caché en otra spec. |
| El aviso del pago usa los datos del condominio de hoy; el comprobante usa los del momento de generar el PDF. | La diferencia es de minutos. El texto dice "saldrá sin", no "salió sin". |
| El `administrador edificio` puede editar pagos y condominios, y verá el aviso en esos dos formularios. Al listado de comprobantes no entra (solo `administrator` y `backend`). | Es correcto: es quien puede completar esos datos. El enlace respeta `node_access`. |
