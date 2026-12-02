# Pendientes del punto 4 — API REST para la app

> **Fecha:** 2026-12-01 · **Origen:** definición de la SPEC 141.

Temas que salieron al definir el punto 4 de la hoja de tareas y que no entran, por ahora, en ninguna spec. No son una spec: son una lista para revisar. Cada uno, si se decide hacerlo, va en su propia spec o se añade al alcance de la 142 o la 143 antes de aprobarlas.

## Specs previstas del punto 4

| Spec | Contenido | Estado |
|---|---|---|
| 141 | Perfil del usuario: `GET` y `PUT /api/v1/users/me`, idioma | Draft (`specs/users/141-user-profile-and-language.md`) |
| 142 | Datos de facturación por vivienda: `GET`, `POST`, `PUT` y `DELETE` bajo `/api/v1/units/%/billing-data` | Implemented (`specs/payment-receipts/142-unit-billing-data.md`) |
| 143 | Descarga del comprobante: campo `receipt` en `GET /api/v1/payments/%`, `GET /api/v1/payments/%/receipt` y acceso al archivo privado | Approved, implementada en la rama `spec-143-payment-receipt-download` (`specs/payment-receipts/143-payment-receipt-download.md`) |

## Perfil del usuario

- Cambiar la contraseña estando autenticado, pidiendo la actual.
- Cambiar el correo. Es identificador de login desde la SPEC 120, así que necesita verificación.
- Foto de perfil. El objeto `user` ya trae `picture`, siempre en `null`.
- Unicidad de la cédula en el back office y limpieza de los duplicados que ya existan.
- Aceptar pasaportes u otros documentos alfanuméricos en `dni`.

## Idioma

- La push sigue al usuario de OneSignal, no a `users.language`. La app debe cambiar los dos a la vez.
- Traducir la bandeja de notificaciones según el idioma (aplazado en la SPEC 140).
- PDF del comprobante en inglés (aplazado en la SPEC 140).

## Datos de facturación

- Validar la cédula o el RUC con su dígito verificador (aplazado en la SPEC 138, decisión 15).
- Qué pasa con los comprobantes ya emitidos cuando el usuario cambia sus datos. Hoy no se regeneran.
- Desactivar los datos de facturación para volver a los del perfil.
- Precargar el formulario de la app con el perfil cuando no hay registro.

## Comprobante

- Que la app distinga `failed` de `pending`. Desde la SPEC 143 los dos se ven como `pending` y la descarga responde 409.
- Reenviar el comprobante por correo desde la app.
- Listado de comprobantes por vivienda y ruta por id de comprobante.
- Clave `receipt` en el listado `GET /api/v1/units/%/payments` (aplazado en la SPEC 143, decisión 4).
- Descarga por el propietario u ocupante que no es el pagador (aplazado en la SPEC 143, decisión 1).
- Descarga de versiones anteriores (`superseded`) desde la app.
- Pantallas o enlaces del back office hacia el PDF. La SPEC 143 solo abre el acceso por `system/files/…`.
- Límite de descargas por usuario.
- URL pública de verificación del código de seguridad del QR (aplazado en la SPEC 138).
- Anulación (`voided`) al anular el pago y regeneración (versión 2 o posterior) (aplazado en la SPEC 140).
- Backfill de los pagos que ya estaban "Completado" antes del despliegue de la SPEC 140.
- Reintento manual de un comprobante `failed` desde el back office.
