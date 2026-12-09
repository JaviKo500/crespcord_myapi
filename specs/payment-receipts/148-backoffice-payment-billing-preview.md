# SPEC 148 — Datos de facturación de la app en el pago del back office

> **Estado:** Implemented · **Depende de:** SPEC 140 (emisión del comprobante y pagador), SPEC 142 (datos de facturación por vivienda), SPEC 144 (bloque "Datos de facturación" del formulario de pago) · **Fecha:** 2026-12-09
>
> **Objetivo:** Que el operador que abre en el back office un pago todavía sin comprobante vea, cargados en los seis campos del bloque "Datos de facturación", los datos que el usuario registró en la app y con los que se emitirá ese comprobante.

**Por qué existe esta spec:** un pago registrado desde la app no guarda datos de facturación propios. Los del usuario viven en `myapi_receipt_billing_data` (SPEC 142) y solo se copian al comprobante cuando el pago se completa (SPEC 140). Hasta entonces el bloque de la SPEC 144 salía vacío, y el operador no podía revisar los datos antes de verificar el pago.

---

## Alcance

**Dentro:**

- **`includes/myapi.payment_billing.inc`** (modificar):
  - `myapi_payment_billing_preview($node)`: los seis valores que llevaría el comprobante si se emitiera ahora, y su origen (`unit` o `profile`).
  - `myapi_payment_billing_preview_markup($preview)`: el HTML de la vista previa del perfil.
  - `myapi_payment_billing_is_untouched($submitted)`: si lo enviado es lo que el formulario cargó, sin cambios.
  - `myapi_payment_billing_form_alter()` carga los campos, o añade la vista previa.
  - `myapi_payment_billing_validate()` y `myapi_payment_billing_save_from_node()` ignoran un bloque sin cambios.
- **Tests**: `tests/unit/PaymentBillingFormTest.php`.
- **Docs**: `docs/payment-billing-form.md`.

**Fuera de alcance:**

- Editar desde el back office los datos de facturación del usuario (`myapi_receipt_billing_data`).
- Recargar el bloque por AJAX al cambiar la vivienda en el formulario.
- Mostrar quién es el pagador.
- Mostrar los datos en la pestaña "Ver" del pago.
- Cambios de schema, endpoints `api/v1/...` y cualquier archivo de `resources/`.

---

## Comportamiento

| Situación al abrir el formulario | Bloque |
|---|---|
| Pago nuevo | Vacío (SPEC 144) |
| Pago sin comprobante, con fila del operador | Los valores de la fila (SPEC 144) |
| Pago sin comprobante ni fila; el pagador tiene datos de facturación activos para la vivienda | Los seis campos cargados con esos datos, editables, con una nota que dice que son los que el usuario registró en la app |
| Pago sin comprobante ni fila; el pagador no tiene datos para la vivienda | Campos vacíos y, debajo, una vista previa de solo lectura con los datos del perfil |
| Pago sin comprobante ni fila, sin vivienda | Vacío |
| Pago con comprobante | El snapshot, deshabilitado (SPEC 144) |

- Los valores salen de `myapi_payment_receipt_billing_snapshot($payer_uid, $unit_nid)`, con la vivienda y el pagador resueltos por las funciones de la emisión. El bloque y el comprobante no pueden discrepar.
- El formulario guarda en el servidor una copia de lo que cargó (`myapi_billing[prefilled]`, elemento `value`).

| Al guardar, los seis valores… | Efecto |
|---|---|
| Son iguales a la copia | No se validan ni se guarda fila. El comprobante toma lo que el usuario tenga en la app al completarse el pago |
| Difieren en algo | Se validan y se guardan como fila del pago (SPEC 144). Ganan sobre los del usuario |
| Están vacíos | No se guarda fila. El comprobante toma los datos del usuario |

- En la vista previa del perfil, un valor vacío se muestra como "—" y los valores se escapan con `check_plain()`. Con los seis vacíos no hay vista previa.
- Un fallo al resolver los datos se registra en el watchdog y el formulario se abre con el bloque vacío.
- Abrir el formulario no guarda nada.

---

## Decisiones

1. **Los datos de la app se cargan en los campos**, no en un texto aparte: es donde el operador los busca.
2. **Guardar sin cambios no crea la fila del operador.** Si la creara, la fila tendría prioridad y un cambio posterior del residente en la app dejaría de llegar al comprobante.
3. **Los datos del perfil no se cargan en los campos.** Nadie los confirmó como datos de facturación y no tienen dirección, así que no pasarían la regla "todo o nada". Se muestran en solo lectura.
4. **Refleja el pago guardado.** Cambiar la vivienda en el formulario no recarga el bloque hasta guardar.

---

## Riesgos

- **Pago tecleado por un operador `backend` o un administrador de edificio:** el pagador es el operador (SPEC 144, "Riesgos"), y el bloque muestra sus datos. Es lo que llevaría el comprobante; ahora se ve antes de completar.
- **El usuario cambia sus datos entre que el operador abre el formulario y lo guarda:** lo enviado sigue siendo igual a la copia, no se guarda fila y el comprobante sale con los datos nuevos del usuario, no con los que vio el operador.
- **Datos personales:** se muestran a quien ya puede editar el pago, los mismos que verá en el bloque cuando el comprobante exista.

---

## Criterios de aceptación

- [x] Un pago de la app sin comprobante abre con los seis campos cargados con los datos de facturación del usuario para esa vivienda.
- [x] Guardar sin tocarlos no valida ni escribe nada en `myapi_payment_billing_data`.
- [x] Cambiar algún valor lo valida y lo guarda como fila del pago.
- [x] Sin datos de facturación, los campos quedan vacíos y se muestra la vista previa del perfil.
- [x] Nada cambia en un pago nuevo, con fila del operador, con comprobante o sin vivienda.
