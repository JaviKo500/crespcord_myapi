# SPEC 153 — Manual del back office: comprobantes de pago y datos de facturación

> **Estado:** Implemented · **Depende de:** SPEC 133 (acceso al manual del back office), SPEC 140 (emisión del comprobante), SPEC 144 y 148 (bloque "Datos de facturación" del pago), SPEC 145 (comprobante anulado), SPEC 146 (listado y detalle de comprobantes), SPEC 147 (verificación pública) · **Fecha:** 2026-12-16
>
> **Objetivo:** Que el manual del back office explique al operador, en su lenguaje, qué es un comprobante de pago, dónde verlo, qué significa cada estado y qué hacer en cada caso.

**Por qué existe esta spec:** las SPEC 138 a 148 añadieron al back office un bloque en el formulario de pago, cuatro campos en el condominio, un listado, un detalle y una página pública de verificación. `manual_backoffice/` no menciona ninguno. El operador que estrena el sistema no tiene dónde leer qué pasa después de verificar un pago.

---

## Alcance

**Dentro:**

- **`manual_backoffice/guia/07_comprobantes.md`** (nuevo): la página "7. Comprobantes de pago".
- **`manual_backoffice/guia/02_pagos.md`** (modificar): el bloque "Datos de facturación" del pago, y qué pasa con el comprobante al verificar y al anular.
- **`manual_backoffice/USER_GUIDE.md`** (modificar): entrada 7 del índice, marcada *solo backend*.
- **`manual_backoffice/assets/`**: las capturas nuevas.
- **`docs/user-manual.md`** (modificar): la página nueva en la lista de páginas publicadas.

**Fuera de alcance:**

- El manual de la app (`manual_app/`): los datos de facturación y la descarga del comprobante desde la app van en su propia actualización.
- El manual del bot.
- Cambios en `scripts/build-manual.sh`: ya publica cualquier `guia/*.md`.
- Código, schema y tests.
- Lo que añaden las SPEC 149 a 152. Cada una actualiza esta página en su propio plan.

---

## Contenido

### Página nueva: `07_comprobantes.md`

Sigue la forma de las páginas existentes: para qué sirve, pasos numerados, captura y notas.

| Apartado | Qué explica |
|---|---|
| Qué es un comprobante | Se emite solo al verificar un pago. Lleva número por condominio, datos del pagador, QR y código de barras. Llega por correo y se descarga desde la app |
| Cuánto tarda | No es inmediato: se genera en uno o dos minutos después de verificar |
| De dónde salen los datos del pagador | El orden: lo tecleado en el pago, los datos que el usuario guardó en la app, el perfil del usuario |
| Listado de comprobantes | Cómo entrar, qué es cada columna, cómo usar los filtros y *Limpiar*, y el CSV |
| Detalle de un comprobante | Los bloques, cómo abrir el PDF y cómo llegar al pago, a la vivienda y al usuario |
| Qué significa cada estado | La tabla de abajo |
| Comprobante anulado y versiones | Al anular el pago, el PDF queda con la marca "ANULADO". Si el pago vuelve a completarse, sale una versión nueva con el mismo número |
| Verificar un comprobante | La página `/verificar` y el QR, para comprobar que un comprobante es auténtico |
| Datos del condominio | Dónde se cargan RUC, dirección, teléfono y logo, y qué es el número inicial de comprobantes |
| Preguntas frecuentes | "El residente no recibió el correo", "Los datos del comprobante están mal", "El comprobante sigue en Pendiente" |

Estados, como se explican al operador:

| Estado | Qué significa | Qué hacer |
|---|---|---|
| Pendiente | El pago está verificado y el PDF se está generando | Esperar un par de minutos. Si sigue igual, avisar a soporte |
| Generado | El PDF existe y se envió el correo | Nada |
| Fallido | El PDF no se pudo generar | Avisar a soporte |
| Anulado | El pago se anuló; el PDF lleva la marca "ANULADO" | Nada |
| Reemplazado | Hay una versión más nueva del mismo comprobante | Abrir la versión nueva desde "Otras versiones" |

### Cambios en `02_pagos.md`

- **Apartado nuevo "Datos de facturación"**: los seis campos, la regla "todos o ninguno", qué muestra el bloque cuando el usuario ya tiene datos en la app, y la vista previa del perfil.
- **En "Verificar un pago"**: al completarse se emite el comprobante; a partir de ahí el bloque queda bloqueado y aparece "Ver comprobante".
- **En "Anular un pago"**: el comprobante pasa a "Anulado".
- Enlaces a la página 7 desde los tres sitios.

### Capturas

En `manual_backoffice/assets/`, sacadas del sitio local, que tiene datos saneados:

| Archivo | Pantalla |
|---|---|
| `pago_datos_facturacion.png` | Bloque del pago, editable |
| `pago_datos_facturacion_bloqueado.png` | Bloque del pago con comprobante y "Ver comprobante" |
| `comprobantes_listado.png` | Listado con filtros |
| `comprobante_detalle.png` | Detalle de un comprobante |
| `comprobante_pdf.png` | El PDF generado |
| `comprobante_pdf_anulado.png` | El PDF con la marca "ANULADO" |
| `comprobante_verificar.png` | Página pública de verificación |
| `condominio_datos_comprobante.png` | Campos del condominio |

Ninguna captura muestra datos reales de residentes ni un código de seguridad completo.

---

## Plan de implementación

1. **Capturas.** Con `make up`, preparar un pago verificado, uno anulado y uno reemitido, y sacar las ocho capturas.
2. **Página 7.** Escribir `07_comprobantes.md` y añadirla al índice de `USER_GUIDE.md`.
3. **Página 2.** Apartado "Datos de facturación" y los cambios en "Verificar un pago" y "Anular un pago".
4. **Publicación.** Ejecutar `scripts/build-manual.sh` y revisar el resultado en `build/manual-backoffice/`. Actualizar `docs/user-manual.md`.

---

## Criterios de aceptación

- [x] `scripts/build-manual.sh` termina sin errores y genera `build/manual-backoffice/comprobantes/index.html`.
- [x] El índice del manual enlaza la página 7, y la página 2 la enlaza desde sus tres apartados.
- [x] Ningún enlace interno ni imagen de las dos páginas está roto.
- [x] La página 7 cubre los diez apartados de la tabla y los cinco estados.
- [x] Todo lo que el manual describe coincide con lo que se ve en el sitio local: nombres de menús, columnas, botones y textos.
- [x] El manual no usa términos técnicos: no aparecen `pending`, `failed`, "cola", "cron", "snapshot" ni nombres de tablas.
- [x] Ninguna captura muestra datos personales reales ni un código de seguridad completo.
- [x] Sin sesión de back office, la página nueva responde como el resto del manual (SPEC 133).

---

## Decisiones

Todas son propuestas, pendientes de que el usuario las confirme.

1. **Sí: una página nueva para comprobantes; no: todo dentro de "Pagos".** La página 2 ya es larga, y el comprobante tiene sus propias pantallas.
2. **Sí: el bloque "Datos de facturación" se explica en "Pagos".** Es donde el operador lo encuentra, antes de verificar.
3. **Sí: el manual describe lo que existe hoy; no: espera a las SPEC 149 a 152.** Los comprobantes ya funcionan y el manual hace falta para el despliegue. Cada una de esas specs lo actualiza.
4. **Sí: "Fallido" remite a soporte hasta que exista el botón *Reintentar* (SPEC 149).** El manual no promete lo que el sistema todavía no hace.
5. **Sí: marcada *solo backend*.** El `administrador edificio` no entra al listado de comprobantes (SPEC 146, decisión 2).

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| El manual queda desactualizado cuando se implementen las SPEC 149 a 152. | Cada una lleva en su plan el paso de actualizar esta página. |
| "Uno o dos minutos" es falso si producción no ejecuta la cola de comprobantes cada minuto. | Antes de publicar, confirmar la línea `queue-run myapi_payment_receipt` en el crontab de producción; si no está, el manual dice "hasta una hora". |
| Las capturas enseñan datos del sitio local que parecen reales. | La base local está saneada; aun así se revisa cada captura antes de guardarla. |
