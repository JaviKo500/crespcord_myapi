[← Entrar y moverse](01_acceso_y_menu.md) · [Índice](../USER_GUIDE.md) · [Siguiente: Reclamos →](03_reclamos.md)

# 2. Pagos

> Este capítulo es **solo para backend**. El administrador edificio no tiene acceso a los pagos.

Los residentes registran pagos desde la app o enviando el comprobante al asistente de WhatsApp. Esos pagos llegan como **Pendiente de verificar** y la administración los revisa aquí.

## Reporte de pagos

**¿Para qué sirve?**
Para ver todos los pagos registrados, filtrarlos y encontrar los que están pendientes de revisar.

**Cómo acceder**
Menú **Navegación** → **Reporte pagos registrador**. La pantalla que se abre se titula **Reporte de pagos**.

**Interfaz**

![Reporte de pagos](../assets/pagos_reporte.png)

- **Filtros**:
   - **Condominio** y **Estado**: *Nuevo*, *Completado*, *Anulado* o *Pendiente de verificar*.
   - **Vivienda**, **Apellidos propietario** y **Apellidos ocupante**: se escriben a mano.
   - **Forma de pago**: Depósito, Efectivo, Cheque, Transferencia, PayPhone o Tarjeta.
   - **Canal**: por dónde llegó el pago (*App*, *Bot de WhatsApp* o *Back office*).
   - **Fecha de pago desde / hasta**. Al abrir la pantalla vienen puestos los últimos 30 días.
- **Filtrar**: aplica los filtros.
- **Descargar CSV**: un enlace azul pequeño, a la derecha, justo encima de la tabla. Descarga en un archivo los pagos que cumplen los filtros, para abrirlos en Excel (ver [El archivo CSV](#el-archivo-csv)).
- **Tabla**: un pago por fila, con el número de registro (**ID**), la vivienda, el condominio, el propietario y el ocupante con sus cédulas, la fecha y forma de pago, el banco, la referencia, el **Estado**, el **Valor**, el **Canal** y la fecha de creación.
- **ID**: el número azul de la primera columna. Abre el pago para revisarlo (ver [Verificar un pago](#verificar-un-pago)). El nombre de la **Vivienda** también es un enlace, pero abre la vivienda, no el pago.

**Cómo utilizarla**

1. Elige los filtros que necesites. Por ejemplo, para ver lo que falta revisar: **Estado** → *Pendiente de verificar*.
2. Pulsa **Filtrar**.
3. Pulsa el **ID** de un pago para abrirlo.

**Consideraciones**

- La tabla muestra 20 pagos por página.
- Debajo de la tabla aparece el **Total** de los pagos filtrados y cuántos son (por ejemplo, *Total: $568,10 (4 pagos)*; se ve en la captura de [Pagos que llegan por WhatsApp](#pagos-que-llegan-por-whatsapp)). El total **incluye los anulados**. Si quieres sumar solo lo cobrado, filtra por **Estado**.
- Este reporte solo sirve para consultar. Los pagos se cambian desde su propia pantalla.

## El archivo CSV

**¿Para qué sirve?**
Para llevar a Excel (u otra hoja de cálculo) los pagos del reporte, por ejemplo para cuadrar con el banco.

**Cómo utilizarla**

1. En **Reporte pagos registrador**, aplica los filtros que quieras y pulsa **Filtrar**.
2. Pulsa **Descargar CSV**.

**Resultado**

Se descarga un archivo con **los mismos pagos que muestra la pantalla con esos filtros**, todos en un solo archivo (no se divide en páginas de 20). Trae las columnas de la tabla y dos más: **Banco emisor** y **Banco destino**, útiles para los pagos de WhatsApp.

**Consideraciones**

- El archivo está separado por **comas** y los valores usan **punto** decimal (por ejemplo, *150.00*). Si Excel lo abre todo en una sola columna, impórtalo desde **Datos → Desde texto/CSV** e indica *coma* como separador.

## Pagos que llegan por WhatsApp

**¿Para qué sirve?**
Para encontrar los pagos que los residentes enviaron al asistente de WhatsApp y comprobar que coinciden con el comprobante.

**Cómo llega un pago desde WhatsApp**

El residente envía el comprobante, el asistente lo lee y, cuando el residente confirma, le da un **número de registro**:

<img src="../assets/bot_pago_registrado.png" alt="El asistente de WhatsApp confirma el pago con su número de registro" width="560">

Ese **número de registro** es el **ID** del pago en el back office. En este ejemplo, el pago *502262* es el primero de la tabla de abajo. El pago queda **pendiente de verificación** hasta que la administración lo revise.

**Cómo encontrarlos**

En **Reporte pagos registrador**, elige **Canal** → *Bot de WhatsApp* y pulsa **Filtrar**.

![Reporte filtrado por el canal Bot de WhatsApp](../assets/pagos_canal_whatsapp.png)

En esta captura, los pagos *502092* y *502088* (entre las líneas naranjas) ya se revisaron: uno se aprobó y quedó **Completado**, y el otro se **Anuló**. Los demás siguen **Pendientes de verificar**.

**Qué trae un pago de WhatsApp**

Al abrir el pago, además de los datos normales, verás:

![Datos propios de un pago enviado por WhatsApp](../assets/pago_editar_canal_bot.png)

- **Archivo**: el comprobante que envió el residente. Pulsa **el nombre del archivo** (en azul) para abrirlo y compararlo con los datos. **No pulses el botón rojo Eliminar** que está a su lado: quitaría el comprobante del pago. La casilla *Incluir archivo en presentación* déjala como está.
- **Banco**: muestra *- Ninguno -*, es decir, queda sin elegir. Es normal en los pagos de WhatsApp.
- **Canal**: *Bot de WhatsApp*.
- **Banco emisor** y **Banco destino**: los bancos que el asistente leyó en el comprobante. Si no pudo leer alguno, ese campo queda vacío.
- **Lectura del comprobante (OCR)**: el texto técnico de lo que el asistente leyó en la imagen (en la captura aparece difuminado). Solo sirve para revisar un caso dudoso; no hace falta tocarlo.

**Consideraciones**

- Revisa siempre la **Referencia** y el **Valor** contra el comprobante adjunto: el asistente los lee de la imagen.
- Puede haber dos pagos con la misma referencia si el residente envió el mismo comprobante dos veces. Anula el que sobre (ver [Anular un pago](#anular-un-pago)).

## Datos de facturación

**¿Para qué sirve?**
Para decidir a nombre de quién sale el comprobante de un pago. Es un bloque del formulario del pago: está más abajo del campo **Canal**, casi al final. En un pago de WhatsApp queda después de los campos del asistente.

**Interfaz**

![Bloque Datos de facturación de un pago](../assets/pago_datos_facturacion.png)

- Los seis campos: **Nombres**, **Apellidos**, **Cédula o RUC**, **Correo electrónico**, **Dirección** y **Teléfono**.
- **Usar los datos del último comprobante de esta vivienda**: copia en los seis campos los datos del comprobante más reciente de la vivienda.

**Cómo utilizarla**

1. Abre el pago **antes de verificarlo**.
2. Revisa el bloque. Según el caso, verás una de estas tres cosas:
   - **Los campos ya rellenos**, con la nota *«Son los datos de facturación que el usuario registró en la app para esta vivienda.»* Si están bien, no toques nada. (Este caso no sale en las capturas de este capítulo.)
   - **Los campos vacíos** y, debajo, **Datos con los que se emitirá el comprobante**: una vista previa con los datos del perfil del usuario, **sin dirección**. Sale cuando el usuario no registró datos de facturación en la app. Si el pago lo registraste tú, ese usuario es el ocupante de la vivienda, no tú (ver [Quién recibe el comprobante](07_comprobantes.md#quién-recibe-el-comprobante)).
   - **Los campos vacíos, sin nada más**: pasa al crear un pago nuevo.
3. Si el comprobante debe salir con otros datos, escríbelos en los seis campos, o pulsa **Usar los datos del último comprobante de esta vivienda** y revísalos.
4. Pulsa **Guardar** al final del formulario.

**Consideraciones**

- El bloque es **opcional**, pero es **todos o ninguno**: si rellenas un campo, los seis son obligatorios. Si falta alguno, el pago no se guarda y aparece un aviso como *«Dirección es obligatorio si rellena los datos de facturación.»*
- **Cédula o RUC** lleva 10 dígitos (cédula) o 13 (RUC), sin espacios ni guiones.
- El PDF del comprobante se envía al **Correo electrónico** del bloque. Revísalo bien.
- Lo que escribas aquí vale **solo para este pago** y tiene prioridad sobre los datos de la app y los del perfil (ver [De dónde salen los datos del pagador](07_comprobantes.md#de-dónde-salen-los-datos-del-pagador)).
- Si la vivienda no tiene comprobantes anteriores, el botón responde *«Esta vivienda no tiene comprobantes anteriores.»* y no cambia nada.
- Si al condominio le falta el logo, el RUC, la dirección o el teléfono, verás un aviso en letra negrita casi al final del bloque, justo encima del botón **Usar los datos del último comprobante de esta vivienda** (en el recuadro naranja):

  ![Aviso de que al condominio le faltan datos para el comprobante](../assets/pago_aviso_condominio.png)

  El aviso dice qué datos **no saldrán** en el comprobante. El nombre del condominio, en azul, es un enlace: púlsalo para completar esos datos **antes** de verificar el pago (ver [Datos del condominio](07_comprobantes.md#datos-del-condominio)).

  El aviso solo informa, no impide nada: el pago se puede guardar y verificar igual. Pero si lo verificas sin completar los datos, el comprobante saldrá con esos espacios en blanco y **ya no se podrá corregir**.

**Cuando el pago ya tiene comprobante**

Después de verificar el pago, el bloque queda **bloqueado**: muestra los datos con los que se emitió el comprobante y ya no se pueden cambiar. El enlace **Ver comprobante** abre el [detalle del comprobante](07_comprobantes.md#detalle-de-un-comprobante).

![Bloque Datos de facturación bloqueado, con el enlace Ver comprobante](../assets/pago_datos_facturacion_bloqueado.png)

## Verificar un pago

**¿Para qué sirve?**
Para aprobar un pago que llegó como **Pendiente de verificar**, de cualquier canal.

**Cómo acceder**
En **Reporte pagos registrador**, pulsa el **ID** del pago.

**Interfaz**

![Formulario de un pago](../assets/pago_editar.png)

- **Vivienda**, **Fecha de Pago**, **Forma de pago**, **Referencia** y **Valor**: los datos del pago. La pantalla se titula **Editar Pagos**. Dentro de **Fecha de Pago**, la palabra *Date* significa «fecha».
- **Estado**: el estado actual del pago. Es el campo que vas a cambiar.
- **Detalle**: un comentario libre. Al anular, aquí se escribe el motivo.

**Cómo utilizarla**

1. Si el pago trae comprobante, ábrelo pulsando el nombre del archivo en **Archivo** (más abajo en el formulario) y compara la referencia, el valor y la fecha.
2. Revisa el bloque **Datos de facturación**: con esos datos saldrá el comprobante (ver [Datos de facturación](#datos-de-facturación)).
3. Si todo coincide, cambia **Estado** a **Nuevo**.

   ![Estado cambiado a Nuevo antes de guardar](../assets/pago_aprobar_nuevo.png)

4. Baja hasta el final del formulario y pulsa el botón verde **Guardar**. El cuadro **Mensaje del historial de revisiones** que hay justo encima se deja vacío.

   ![El botón Guardar, al final del formulario del pago](../assets/pago_guardar.png)

**Resultado**

Aparece el aviso *«… ha sido actualizado»* y el pago queda en estado **Completado**: el propio sistema lo pasa de *Nuevo* a *Completado* al guardar.

![Pago aprobado: el estado queda en Completado](../assets/pago_aprobado_completado.png)

En esta pantalla las fechas salen con el mes delante (*09/23/2026* es el 23 de septiembre). En el reporte de pagos, ese pago ya aparece como **Completado**.

Al completarse, el sistema emite el **comprobante de pago**. El PDF tarda uno o dos minutos en generarse y se envía por correo al residente (ver [Quién recibe el comprobante](07_comprobantes.md#quién-recibe-el-comprobante)). A partir de ese momento, el bloque **Datos de facturación** del pago queda bloqueado y aparece el enlace **Ver comprobante**.

**Consideraciones**

- Para aprobar se elige **Nuevo**: al guardar en *Nuevo* el sistema aplica el pago y lo completa él solo. Por eso, en un pago **Pendiente de verificar** la lista **Estado** no ofrece *Completado*.
- En un pago ya **Completado**, la lista **Estado** no ofrece *Pendiente de verificar*: un pago aprobado no se puede devolver a pendiente.

## Anular un pago

**¿Para qué sirve?**
Para descartar un pago que no corresponde: un comprobante duplicado, un importe que no llegó a la cuenta, etc.

**Cómo utilizarla**

1. Abre el pago desde el reporte.
2. Cambia **Estado** a **Anulado**.
3. En **Detalle**, escribe el motivo.

   ![Pago a punto de anularse, con el motivo en Detalle](../assets/pago_anular.png)

4. Baja hasta el final del formulario y pulsa **Guardar**.

**Resultado**

Aparece el aviso *«… ha sido actualizado»* y el pago queda **Anulado**. En el reporte de pagos aparece con ese estado.

Si el pago ya estaba aprobado y tenía comprobante, el comprobante pasa a **Anulado** y su PDF queda con la marca «ANULADO» (ver [Comprobante anulado y versiones](07_comprobantes.md#comprobante-anulado-y-versiones)).

**Consideraciones**

- Lo normal es anular pagos que todavía **no** están aprobados (*Pendiente de verificar*). El sistema también deja anular un pago ya **Completado**, pero ese pago ya se aplicó a la cuenta de la vivienda: antes de anularlo, consúltalo con la administración. Al anularlo, el importe vuelve a quedar pendiente en el saldo de la vivienda y se resta de la caja del condominio.
- El pago anulado sigue apareciendo en el reporte y entra en el **Total** si no filtras por estado.
- **Si anulaste un pago por error**, no lo pases directamente a **Completado**: saldría un comprobante válido, pero el importe no se descontaría del saldo de la vivienda. Cambia **Estado** a **Pendiente de verificar** y guarda; después cámbialo a **Nuevo** y vuelve a guardar, como al [verificar un pago](#verificar-un-pago).
- **Anula en lugar de borrar.** Con backend no se pueden borrar pagos; solo puede hacerlo un administrador del sistema. Si borra un pago que tenía comprobante, el comprobante también queda **Anulado** (ver [Comprobante anulado y versiones](07_comprobantes.md#comprobante-anulado-y-versiones)).
