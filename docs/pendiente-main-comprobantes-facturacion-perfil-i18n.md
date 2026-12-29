# Cambios pendientes de pasar a `main` (y a producción)

`rama-dev` lleva **189 commits** que no están en `main`. El último commit de
`main` es `c33296f`, del 25-nov-2026. Se da por hecho que `main` es lo que hay
ahora en producción; comprobarlo contra el servidor antes de empezar.

---

## Qué cambia

| Bloque | SPECs | Qué trae |
|---|---|---|
| Comprobantes de pago | 138–140, 143, 145, 147 | Tablas, PDF con TCPDF (en `lib/`), emisión por cola, descarga `GET api/v1/payments/%/receipt`, anulación, verificación pública en `/verificar` con QR |
| Back office de comprobantes | 146, 149, 150, 151 | Lista, detalle y CSV en `admin/content/payment-receipts`, *Reintentar*, estado del correo con *Reenviar*, avisos de datos del condominio |
| Datos de facturación | 142, 144, 152 | `api/v1/units/%/billing-data`, bloque de facturación en el formulario de pago, lista `admin/content/billing-data` |
| Perfil de usuario | 141 | `GET/PUT api/v1/users/me`, idioma del usuario |
| Notificaciones y correos bilingües | 154 | Push, buzón y correos en el idioma del destinatario |
| Otros | — | Entorno Docker local, manual, tests |

Todos los cambios del API son añadidos y no se ha cambiado ningún endpoint
existente, así que la app Flutter actual sigue funcionando.

---

## Pasos

### Antes de desplegar

- [ ] Fusionar `rama-dev` en `main` y desplegar desde ahí. El
  `scripts/deploy.sh` de esta rama ya sube `lib/` (TCPDF). El de `main`
  todavía no lo hace.
- [ ] Comprobar que `file_private_path` está configurado y que `www-data` puede
  escribir en él. Si no lo está, todos los comprobantes salen como fallidos:

  ```bash
  drush vget file_private_path
  ```
- [ ] Comprobar que la ruta `/verificar` está libre:

  ```bash
  drush sqlq "SELECT source, alias FROM dr_url_alias WHERE alias LIKE 'verificar%'"
  ```
- [ ] Hacer copia de la base de datos.

### Despliegue (con el sitio en mantenimiento)

- [ ] Ejecutar `scripts/deploy.sh --env prod`. Ya ejecuta `drush updb -y` y
  `drush cc all`. Hay **9 updates nuevos**:

  | Update | Qué hace |
  |---|---|
  | 7051 | Crea las tres tablas de comprobantes (SPEC 138) |
  | 7052 | Campos fiscales del condominio y número inicial de comprobante |
  | 7053 | Mapea el correo `myapi_payment_receipt` a `MyapiHtmlMailSystem` |
  | 7054 | Añade `payer_uid` a `myapi_payment_receipts` |
  | 7055 | Crea `myapi_payment_billing_data` (SPEC 144) |
  | 7056 | Añade `last_error` y `last_error_time` (SPEC 149) |
  | 7057 | Añade `mail_to`, `mail_status` y `mail_time` (SPEC 150) |
  | 7058 | Textos en inglés de las notificaciones (SPEC 154) |
  | 7059 | Añade `void_reason` y registra el correo `myapi_payment_receipt_failed_admin` |

  **Entre subir el código y ejecutar `updb` no puede pasar tiempo.** Si se
  completa un pago antes de que corran el 7054 y el 7056, se queda sin
  comprobante para siempre, porque no hay backfill. Por eso hay que poner el
  sitio en mantenimiento.
- [ ] Comprobar que no queda ningún update pendiente:

  ```bash
  drush updb --no
  ```

### Después del despliegue

- [ ] Añadir esta línea al crontab de `www-data` para la nueva cola
  (`sudo crontab -u www-data -e`; comprobar la ruta con `which drush`):

  ```cron
  * * * * * /usr/local/bin/drush -r /var/www/html queue-run myapi_payment_receipt >/dev/null 2>&1
  ```
- [ ] Añadir dos enlaces al menú `navigation`, debajo de *Reporte de pagos*:

  | Título | Ruta |
  |---|---|
  | Comprobantes de pago | `admin/content/payment-receipts` |
  | Datos de facturación | `admin/content/billing-data` |

  Los comandos `drush php-eval` para crearlos están en
  `docs/produccion-checklist.md`, en las secciones de SPEC 146 y 152.
- [ ] Rellenar en cada condominio los nuevos campos fiscales (RUC,
  dirección…) y el número inicial de comprobante. Hay que hacerlo **antes del
  primer comprobante** de ese condominio: una vez creado su contador, cambiar
  el número inicial ya no tiene efecto.

### Prueba rápida

- [ ] Verificar un pago y confirmar que se genera el comprobante, llega el
  correo con el PDF y su QR abre `/verificar`.
- [ ] Con el rol `backend` se ven los dos menús nuevos; con
  `administrador edificio`, no.
- [ ] Borrar un pago de prueba con comprobante: el comprobante queda
  **Anulado**, con *Motivo de anulación: Pago borrado*, y su QR responde
  "Comprobante anulado".
- [ ] Hay al menos un usuario activo con el rol `administrator` y un correo
  válido: recibe el aviso cuando un comprobante falla tres veces.
- [ ] Las notificaciones llegan en inglés cuando se pide con
  `Accept-Language: en`.

---

## Referencias

- `docs/produccion-checklist.md`, sección 6 (SPECs 146, 149, 150 y 152).
- `docs/payment-receipt-issue.md`, sección "Deployment checklist".
- `docs/payment-receipt-verify.md`, sección "Before deploying".
- `docs/notifications-produccion.md` (crontab de las colas).
