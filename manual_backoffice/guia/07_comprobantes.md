[← Boletines](06_boletines.md) · [Índice](../USER_GUIDE.md)

# 7. Comprobantes de pago

> Este capítulo es **solo para backend**. El administrador edificio no tiene acceso a los comprobantes.

Cuando la administración verifica un pago, el sistema emite un **comprobante de pago**: un PDF con el número del comprobante, los datos de quien pagó y los del pago. Aquí se explica qué es, dónde verlo y qué hacer en cada caso.

> En las capturas de este capítulo, el código de seguridad y el código QR aparecen difuminados a propósito, igual que los nombres de los condominios reales. Los nombres, cédulas y correos que se leen en los PDF de ejemplo son inventados.

## Qué es un comprobante

Es el documento que respalda un pago verificado. **Nadie lo crea a mano**: se emite solo cuando un pago queda **Completado** (ver [Verificar un pago](02_pagos.md#verificar-un-pago)).

![PDF de un comprobante de pago](../assets/comprobante_pdf.png)

- **Datos del condominio**: logo, nombre, RUC, teléfono y dirección (ver [Datos del condominio](#datos-del-condominio)).
- **Logo de Crespcord**: sale arriba a la derecha en todos los comprobantes. Es fijo: no hay que subirlo ni configurarlo.
- **N.º**: el número del comprobante, debajo del logo de Crespcord. Cada condominio lleva su propia numeración: *000001*, *000002*… Debajo sale el **Período** (el mes del pago).
- **Valor pagado**, en números y en letras, y la **Fecha de pago**.
- **Datos del propietario**: a nombre de quién sale el comprobante (ver [De dónde salen los datos del pagador](#de-dónde-salen-los-datos-del-pagador)). En el PDF, la cédula o RUC se llama *Identificación* y el correo, *Email*.
- **Datos de la transacción**: fecha de pago, forma de pago, banco, referencia y **Código del comprobante**. Este código corto (por ejemplo, *16533-30*) es el mismo que aparece bajo el código de barras. Sirve para identificar el comprobante, pero **no** es el código de seguridad y **no** sirve para verificarlo.
- **Código QR**: el cuadrado de puntos. Es lo que sirve para comprobar que el comprobante es auténtico: lleva dentro el código de seguridad (ver [Verificar un comprobante](#verificar-un-comprobante)).
- **Código de barras**: repite el *Código del comprobante* para poder leerlo con un lector.

El residente lo recibe de dos formas:

- **Por correo**: el PDF llega adjunto al correo de los datos de facturación.
- **En la app**: recibe un aviso en el teléfono y puede descargarlo desde el pago.

## Quién recibe el comprobante

El aviso en la app y la descarga son **solo para una persona**, el pagador. Los demás residentes de la vivienda ven el pago, pero no el comprobante.

| Caso | Quién es el pagador |
|---|---|
| El **Correo electrónico** escrito en el bloque **Datos de facturación** es el de la cuenta del propietario o de un ocupante de la vivienda | Esa persona |
| El residente registró el pago en la app o por WhatsApp | Ese residente |
| El pago lo registró la administración en el back office | El ocupante de la vivienda; si no tiene ocupante, el propietario |

**Consideraciones**

- Si registras tú el pago, el comprobante **no sale a tu nombre** ni te llega a ti. Solo ocurriría si la vivienda no tiene ni ocupante ni propietario: revísalo antes de verificar el pago.
- El correo con el PDF va siempre a la dirección de los datos de facturación, aunque no sea la de la cuenta del pagador.

## En qué idioma le llega al residente

Cada residente elige en la app si la quiere ver en **español** o en **inglés**. El sistema respeta esa elección:

| Qué recibe el residente | Si eligió español | Si eligió inglés |
|---|---|---|
| El **correo** con el comprobante | En español | En inglés |
| El **nombre del archivo** adjunto | *comprobante-000027.pdf* | *receipt-000027.pdf* |
| El **aviso en el teléfono** | En español | En inglés |
| El **PDF** del comprobante | En español | **También en español** |

**Consideraciones**

- Si un residente te dice que «le llegó un correo en inglés», no es un error: tiene la app puesta en inglés. Puede cambiarlo él mismo en la app, en **Cuenta**.
- El PDF es el mismo para todos y siempre está en español.
- Lo que tú ves en el back office (pantallas, avisos y los correos para la administración) sigue siempre en español.

## Cuánto tarda

El comprobante **no es inmediato**. Al verificar el pago, el comprobante aparece en el listado como **Pendiente**, y el PDF se genera **uno o dos minutos después**. Entonces pasa a **Generado** y se envía el correo.

Si después de unos minutos sigue en *Pendiente*, mira [Preguntas frecuentes](#preguntas-frecuentes).

## De dónde salen los datos del pagador

El comprobante sale a nombre de una persona, con su cédula o RUC, correo, dirección y teléfono. El sistema busca esos datos en este orden y usa los primeros que encuentra:

1. **Lo que se escribió en el pago**: el bloque **Datos de facturación** del formulario del pago (ver [Datos de facturación](02_pagos.md#datos-de-facturación)).
2. **Los datos que el usuario guardó en la app** para esa vivienda (ver [Ver los datos de facturación de una vivienda](#ver-los-datos-de-facturación-de-una-vivienda)).
3. **El perfil del usuario**: nombres, apellidos, cédula, correo y teléfono de su cuenta. En este caso el comprobante sale **sin dirección**.

Los datos se toman **en el momento de verificar el pago**. Si el residente los cambia después en la app, el comprobante ya emitido no cambia.

## Ver los datos de facturación de una vivienda

**¿Para qué sirve?**
Para ver qué datos de facturación guardaron los usuarios en la app, y revisar si están bien escritos **antes** de que lleguen a un comprobante.

**Cómo acceder**
Menú **Navegación** → **Datos de facturación**.

**Interfaz**

![Listado de datos de facturación](../assets/datos_facturacion_listado.png)

- **Filtros**:
   - **Condominio** y **Vivienda**.
   - **Usuario**: busca por el nombre de usuario o el correo de la cuenta, y por los nombres, apellidos, cédula o RUC y correo de los datos de facturación.
   - **Estado**: al entrar viene puesto en *Activo (se usa en los comprobantes)*. Elige *- Todos -* para ver todos los registros.
- **Filtrar**: aplica los filtros.
- **Limpiar**: el texto azul junto a **Filtrar**. Quita los filtros y vuelve a mostrar solo los registros activos.
- **Tabla**, con una fila por cada registro guardado:
   - **Usuario**: la cuenta que guardó los datos. Abre la ficha del usuario.
   - **Condominio** y **Vivienda**.
   - **Facturar a**: los nombres, los apellidos y la cédula o RUC. Una raya (*—*) significa que ese dato no está guardado.
   - **Contacto**: el correo y el teléfono.
   - **Dirección**.
   - **Estado**:
     - *Activo (se usa en los comprobantes)*: son los datos que saldrán en el próximo comprobante de esa vivienda para ese usuario.
     - *Guardado, sin usar*: el usuario los tiene guardados, pero eligió otros.
     - *Eliminado por el usuario*: el usuario los borró en la app.
   - **Actualizado**: la última vez que el usuario los cambió.

**Cómo utilizarla**

1. Escribe el nombre de la vivienda en **Vivienda**, o elige el **Condominio**.
2. Pulsa **Filtrar**.
3. Revisa la fila en estado *Activo*: esos son los datos con los que saldrá el comprobante.

**Si un dato está mal escrito**

Desde esta pantalla no se puede corregir: son los datos que declaró el usuario. Hay dos salidas:

- Pide al usuario que los corrija en la app, o
- escribe los datos correctos en el bloque **Datos de facturación** del pago **antes** de verificarlo (ver [Datos de facturación](02_pagos.md#datos-de-facturación)). Lo que escribas ahí vale solo para ese pago.

**Consideraciones**

- Este listado solo sirve para consultar. Los datos no se crean, editan ni borran desde aquí.
- La tabla muestra 20 registros por página, los cambiados más recientemente primero.
- Los datos de facturación que se escriben a mano en un pago no aparecen aquí: se ven en ese pago.
- Los registros *Eliminado por el usuario* se pueden consultar porque los comprobantes ya emitidos con ellos no cambian.
- Si el usuario cambia sus datos, los comprobantes ya emitidos no cambian.

## Listado de comprobantes

**¿Para qué sirve?**
Para encontrar cualquier comprobante emitido y ver en qué estado está.

**Cómo acceder**
Menú **Navegación** → **Comprobantes de pago**.

**Interfaz**

![Listado de comprobantes de pago](../assets/comprobantes_listado.png)

Arriba de todo, en el recuadro naranja, puede aparecer el bloque **Condominios con datos incompletos**. Avisa de los condominios a los que les falta algún dato para el comprobante (ver [Datos del condominio](#datos-del-condominio)). Si todos los condominios están completos, el bloque no aparece.

Debajo están:

- **Filtros**:
   - **Pago (ID o referencia)**: el número de registro del pago o su referencia.
   - **Número**: el número del comprobante. Puedes escribirlo sin los ceros (*27* en vez de *000027*).
   - **Condominio** y **Vivienda**.
   - **Usuario**: busca por nombre, apellidos, cédula o correo, tanto en los datos impresos en el comprobante como en la cuenta del usuario.
   - **Estado**: ver [Qué significa cada estado](#qué-significa-cada-estado).
   - **Emitido desde / hasta**: la fecha en que se emitió el comprobante.
- **Filtrar**: aplica los filtros.
- **Limpiar**: el texto azul junto a **Filtrar**. Quita todos los filtros y vuelve a mostrar todos los comprobantes.
- **Descargar CSV**: el enlace azul de la derecha, encima de la tabla. Descarga en un archivo los comprobantes que cumplen los filtros.
- **Tabla**, con una fila por cada versión de cada comprobante:
   - **Número**: abre el detalle del comprobante.
   - **Versión**: *1* la primera vez. Sube si el comprobante se vuelve a emitir (ver [Comprobante anulado y versiones](#comprobante-anulado-y-versiones)).
   - **Estado** y **Emitido** (fecha y hora).
   - **Condominio** y **Vivienda**.
   - **Pago**: el ID del pago y su referencia, separados por un punto (por ejemplo, *#538432 · 121212*).
   - **Facturado a**: el nombre y la cédula o RUC que salen en el comprobante.
   - **PDF**: *Sí* cuando el PDF ya existe, *No* cuando todavía no.

**Cómo utilizarla**

1. Escribe o elige los filtros que necesites. Por ejemplo, para ver los comprobantes de hoy de un condominio: **Condominio** y **Emitido desde** con la fecha de hoy.
2. Pulsa **Filtrar**.
3. Pulsa el **Número** de un comprobante para abrirlo.

**El archivo CSV**

**Descargar CSV** baja un archivo con **los mismos comprobantes que muestra la pantalla con esos filtros**, todos en un solo archivo. Trae las columnas de la tabla, la **Referencia** del pago aparte y los seis datos de facturación, cada uno en su columna. El código de seguridad no se incluye.

**Consideraciones**

- Al abrir la pantalla no hay ningún filtro puesto: se ven todos los comprobantes, los más recientes primero.
- La tabla muestra 20 comprobantes por página.
- Este listado solo sirve para consultar. Un comprobante no se edita ni se borra.
- Con un comprobante solo se pueden hacer dos cosas: volver a generar su PDF cuando falló (ver [Si un comprobante falló](#si-un-comprobante-falló)) y reenviar su correo (ver [El residente no recibió el correo](#el-residente-no-recibió-el-correo)).

## Detalle de un comprobante

**¿Para qué sirve?**
Para ver todos los datos de un comprobante, abrir su PDF y llegar al pago, a la vivienda y al usuario.

**Cómo acceder**
En **Comprobantes de pago**, pulsa el **Número**. También puedes llegar desde el pago, con el enlace **Ver comprobante** (ver [Datos de facturación](02_pagos.md#datos-de-facturación)).

**Interfaz**

![Detalle de un comprobante](../assets/comprobante_detalle.png)

- **← Volver al listado**.
- **Comprobante**: número, versión, estado, **código de seguridad**, fecha de emisión y condominio. Si el comprobante se anuló porque se borró su pago, debajo del estado sale **Motivo de anulación**: *Pago borrado*.
- **PDF**: el enlace **Abrir PDF** abre el comprobante en otra pestaña. Si el PDF todavía no existe, aquí dice *PDF no disponible*.
- **Correo**: a qué dirección se envió el comprobante, si salió y cuándo. Debajo, el enlace **Reenviar correo** (ver [El residente no recibió el correo](#el-residente-no-recibió-el-correo)).
- **Datos de facturación usados**: los seis datos que se imprimieron en el comprobante (aquí el correo electrónico se llama solo *Correo*).
- **Relacionados**: enlaces al **Pago**, a la **Vivienda** y al **Usuario**.
- **Otras versiones de este pago**: aparece solo si el comprobante se emitió más de una vez. Pulsa el número de **Versión** para abrir esa otra versión.

Cuando el PDF no se pudo generar, debajo de **Comprobante** aparecen además el bloque **Último error** y el enlace **Reintentar** (ver [Si un comprobante falló](#si-un-comprobante-falló)).

**Consideraciones**

- El **código de seguridad** es una clave larga, de 20 letras y números, que demuestra que un comprobante es auténtico. Solo se ve aquí y va dentro del código QR del PDF. No es el *Código del comprobante* corto que está impreso en el PDF. No lo compartas con nadie que no sea el titular del comprobante.

## Qué significa cada estado

| Estado | Qué significa | Qué hacer |
|---|---|---|
| **Pendiente** | El pago está verificado y el PDF se está generando. | Esperar un par de minutos. Si sigue igual, ver [Si un comprobante falló](#si-un-comprobante-falló). |
| **Generado** | El PDF existe y el correo se puso en cola. | Nada. Si el residente dice que no le llegó, ver [El residente no recibió el correo](#el-residente-no-recibió-el-correo). |
| **Fallido** | El PDF no se pudo generar. | Reintentarlo (ver [Si un comprobante falló](#si-un-comprobante-falló)). |
| **Anulado** | El pago se anuló o se borró. El PDF lleva la marca «ANULADO». | Nada. |
| **Reemplazado** | Hay una versión más nueva del mismo comprobante. | Abrir la versión nueva desde **Otras versiones de este pago**. |

**Consideraciones**

- **Reemplazado** está en la lista del filtro **Estado**, pero hoy ningún comprobante se muestra así: cuando un comprobante se vuelve a emitir, la versión anterior sigue apareciendo como **Anulado**. Si filtras por *Reemplazado*, la tabla sale vacía.

## Si un comprobante falló

**¿Para qué sirve?**
Para volver a generar el PDF de un comprobante que no se pudo generar, sin pedir ayuda a soporte.

**Cómo acceder**
En **Comprobantes de pago**, filtra por **Estado** *Fallido* y pulsa el **Número** del comprobante.

**Interfaz**

En el detalle, debajo del bloque **Comprobante**, aparece lo que está en el recuadro naranja:

![Comprobante fallido, con el bloque Último error y el enlace Reintentar](../assets/comprobante_ultimo_error.png)

- **Último error**: la fecha y la hora del último intento, la frase *«No se pudo generar el PDF. Puede reintentarlo con el botón de abajo; si vuelve a fallar, avise a soporte con este detalle.»* y debajo, en un recuadro gris, un texto técnico (muchas veces en inglés) con el motivo; en la captura está difuminado. **No hace falta entenderlo.** Es el dato que te pedirá soporte si el problema continúa.
- **Reintentar**: el texto azul del final. Es «el botón de abajo» del que habla la frase, aunque se ve como un enlace: púlsalo para volver a generar el PDF.

**Cómo utilizarla**

1. Pulsa **Reintentar** (el texto azul).
2. Se abre una pantalla que pregunta si de verdad quieres reintentarlo:

   ![Pantalla de confirmación del reintento](../assets/comprobante_reintentar_confirmar.png)

   Pulsa el botón **Reintentar**. Si te arrepientes, pulsa **Cancelar**: vuelves al detalle sin que pase nada.
3. Espera uno o dos segundos. Vuelves al detalle con un mensaje arriba:

| Mensaje | Qué significa | Qué hacer |
|---|---|---|
| *Comprobante generado. El correo al pagador sale en un minuto.* | El PDF ya existe y el comprobante pasa a **Generado**. | Nada. |
| *PDF del comprobante anulado generado.* | Era un comprobante **Anulado** al que le faltaba su PDF con la marca «ANULADO». | Nada. No se envía ningún correo. |
| *No se pudo generar el comprobante:* y un texto | Volvió a fallar. El motivo queda en **Último error**. | Avisar a soporte con ese texto, el **Número** del comprobante y el **ID** del pago. |
| *El comprobante se está generando en este momento. Vuelva a abrirlo en un minuto.* | El sistema ya lo estaba generando. | Esperar un minuto y abrir de nuevo el comprobante. |
| *El comprobante ya no necesita reintento.* | Mientras confirmabas, el comprobante se generó o cambió de estado. | Nada. |

**Cuándo aparece el enlace Reintentar**

- En un comprobante **Fallido**.
- En un comprobante **Pendiente**. Úsalo solo si lleva varios minutos sin pasar a *Generado*.
- En un comprobante **Anulado** cuyo PDF dice *PDF no disponible*. Si su **Motivo de anulación** es *Pago borrado*, el reintento no funcionará, porque el pago ya no existe.

No aparece en un comprobante **Generado**, ni en una versión anterior de un comprobante que se volvió a emitir.

Si una versión anterior muestra el bloque **Último error**, verás el texto *«No se pudo generar el PDF. Avise a soporte con este detalle.»* y ningún enlace **Reintentar**: esa versión no se puede reintentar desde aquí. Avisa a soporte con el texto del error.

**Consideraciones**

- El comprobante conserva su **número** y su **código de seguridad**: solo se vuelve a crear el PDF.
- Al generarse, el residente recibe el correo con el PDF y el aviso en la app, igual que con cualquier comprobante. Si el comprobante falló hace días, le llegarán ahora.
- Los comprobantes que fallaron antes de que existiera esta función no muestran el bloque **Último error**, solo el enlace **Reintentar**.
- El sistema intenta generar el PDF tres veces. Si las tres fallan, envía un correo con el motivo y un enlace al comprobante a los administradores del sistema. **A backend y al administrador edificio no les llega ese correo**: para enterarte, filtra el listado por **Estado** *Fallido*.
- Si el mismo comprobante falla dos veces seguidas, no sigas reintentando: avisa a soporte.

## El residente no recibió el correo

**¿Para qué sirve?**
Para saber a qué dirección se envió el correo de un comprobante, si salió, y volver a enviarlo.

**Cómo acceder**
En **Comprobantes de pago**, busca el comprobante y pulsa su **Número**.

**Interfaz**

En el detalle, debajo del bloque **PDF**:

- **Correo**: el **Destinatario**, el **Estado** y la **Fecha** del último envío.
- **Reenviar correo**: el enlace para enviarlo otra vez.

| Estado del correo | Qué significa | Qué hacer |
|---|---|---|
| **En cola** | El correo está esperando para salir. | Esperar un par de minutos y volver a abrir el comprobante. Si sigue **En cola** después de diez minutos, reenviar; si vuelve a pasar, avisar a soporte. |
| **Enviado** | El servidor de correo lo aceptó. No confirma que haya llegado a la bandeja. | Comprobar con el residente que la dirección es la suya y que mire el correo no deseado. Si hace falta, reenviar. |
| **No enviado** | El envío falló después de tres intentos. | Reenviar. Si vuelve a fallar, avisar a soporte. |
| **Sin dirección válida** | El comprobante no tenía un correo, o estaba mal escrito. | Reenviar, escribiendo la dirección correcta. |
| **Cancelado** | El pago se anuló antes de que el correo saliera. | Nada: un comprobante anulado no se envía. |
| *Sin registro de envío* | El comprobante es anterior a esta función, o su PDF todavía no existe. | Si está **Generado**, se puede reenviar. |

**Cómo utilizarla**

1. Mira el **Destinatario** y pregunta al residente si esa es su dirección.
2. Pulsa **Reenviar correo**. Se abre esta pantalla:

   ![Pantalla para reenviar el correo del comprobante](../assets/comprobante_reenviar.png)

3. En **Correo** ya viene escrita la dirección del último envío. Si es la correcta, déjala como está. Si el residente te dio otra, bórrala y escribe la nueva con cuidado, letra por letra.
4. Pulsa el botón **Reenviar correo**. Si te arrepientes, pulsa **Cancelar**: vuelves al detalle sin que se envíe nada.
5. Vuelves al detalle con el mensaje *Correo en cola para* y la dirección, *Sale en un minuto.* El bloque **Correo** muestra **En cola**.
6. Un par de minutos después, vuelve a abrir el comprobante: el estado pasa a **Enviado** o a **No enviado**.

**Cuándo aparece el enlace Reenviar correo**

Solo en un comprobante **Generado**, que sea la versión más reciente de su pago y cuyo PDF exista. No aparece en un comprobante **Pendiente**, **Fallido** o **Anulado**, ni en una versión anterior.

**Consideraciones**

- Se envía **el mismo correo** que la primera vez, con el mismo PDF y en el mismo idioma (ver [En qué idioma le llega al residente](#en-qué-idioma-le-llega-al-residente)).
- La dirección que escribas vale **solo para ese envío**. Los **Datos de facturación usados** y el PDF no cambian: el PDF sigue mostrando el correo original.
- El aviso en la app no se vuelve a enviar.
- El bloque **Correo** muestra solo el **último** envío. Si reenvías a otra dirección, la anterior ya no aparece.
- Queda registrado quién reenvió cada comprobante y a qué dirección.
- El PDF lleva la cédula, la dirección y el teléfono del pagador. Antes de reenviarlo a una dirección distinta, comprueba que es de esa persona.
- El residente también puede descargar el comprobante desde la app.

## Comprobante anulado y versiones

**Al anular un pago**

Si anulas un pago que ya tenía comprobante (ver [Anular un pago](02_pagos.md#anular-un-pago)), el comprobante pasa a **Anulado**. Uno o dos minutos después, su PDF se sustituye por el mismo documento con la marca «ANULADO»:

![PDF de un comprobante anulado](../assets/comprobante_pdf_anulado.png)

El número del comprobante anulado no se vuelve a usar para otro pago.

**Al borrar un pago**

Con backend no se pueden borrar pagos; solo puede hacerlo un administrador del sistema. Si borra un pago que ya tenía comprobante:

- El comprobante pasa a **Anulado** y su PDF lleva la marca «ANULADO», igual que al anular el pago.
- En su detalle, debajo de **Estado**, aparece **Motivo de anulación**: *Pago borrado*, y en **Relacionados** el pago sale como *Pago eliminado*.
- El residente no recibe ningún aviso y deja de ver el pago en la app.

**Si el pago vuelve a completarse**

Si un pago anulado se aprueba otra vez y queda **Completado** (hazlo como se explica en [Anular un pago](02_pagos.md#anular-un-pago)), sale un comprobante nuevo con **el mismo número** y la **Versión** siguiente (*2*, *3*…). En el listado verás las dos filas:

- La versión nueva, en **Generado**. Es la que vale.
- La versión anterior, en **Anulado**, con su PDF marcado.

Desde el detalle de cualquiera de las dos puedes abrir la otra, en **Otras versiones de este pago**.

## Verificar un comprobante

**¿Para qué sirve?**
Para comprobar que un comprobante que alguien presenta es auténtico y sigue siendo válido. Es una página pública: no hace falta iniciar sesión, y también la puede usar el residente o un tercero.

**Cómo acceder**
Hay dos formas:

- **Escanear el código QR** del comprobante con la cámara del teléfono.
- Abrir la página **/verificar** del sitio y escribir el **código de seguridad** del comprobante: la clave de 20 letras y números. Ese código **no está impreso** en el PDF: solo lo tiene quien puede ver el [detalle del comprobante](#detalle-de-un-comprobante) en el back office. Por eso, para un residente o un tercero, la forma de verificar es el código QR.

> **Atención:** la casilla de la página se llama *Código del comprobante*, igual que el código corto impreso en el PDF (por ejemplo, *16533-30*), pero **no son lo mismo**. Si escribes el código corto, la página responde *Comprobante no encontrado* aunque el comprobante sea auténtico.

**Resultado**

![Página pública de verificación de un comprobante](../assets/comprobante_verificar.png)

| Mensaje | Qué significa |
|---|---|
| **Comprobante válido** | El comprobante es auténtico y su pago sigue en pie. |
| **Comprobante anulado** | El comprobante existió, pero ya no vale: el pago se anuló o se borró, o hay una versión más nueva. |
| **Comprobante no encontrado** | El código no corresponde a ningún comprobante, se escribió el código corto del PDF en lugar del código de seguridad, o el comprobante todavía no está listo (ver abajo). |

La captura muestra el resultado de un comprobante válido. Debajo del resultado, la casilla **Verificar otro comprobante** y el botón **Verificar** sirven para comprobar otro código.

Cuando el comprobante existe, la página muestra su número, la fecha de pago, la versión, la fecha de emisión, el importe y el condominio. Compara esos datos con los del documento que te presentan. Si el pago se borró, la fecha de pago y el importe salen como «—». La página **no** muestra el nombre ni la cédula del pagador.

**Consideraciones**

- Un comprobante que está **Pendiente** o **Fallido** (ver [Qué significa cada estado](#qué-significa-cada-estado)) todavía no tiene PDF, y la página responde **Comprobante no encontrado** aunque el código esté bien escrito. No significa que sea falso: búscalo en el [listado](#listado-de-comprobantes) y mira su estado. Cuando pase a **Generado**, la página ya dirá **Comprobante válido**.

- La página se muestra en el idioma del teléfono o del navegador de quien la abre. Si está en inglés, los mensajes son *Valid receipt*, *Voided receipt* y *Receipt not found*: significan lo mismo.

- Después de varios intentos seguidos, la página responde *«Demasiados intentos. Inténtalo de nuevo más tarde.»* Espera un rato y vuelve a probar.

## Datos del condominio

**¿Para qué sirve?**
Para que el comprobante salga con el logo, el RUC, la dirección y el teléfono del condominio.

**Cómo acceder**
Menú **Navegación** → **Reporte Condominios**, pulsa el nombre del condominio y luego la pestaña **Editar**. Los campos están al final del formulario.

**Interfaz**

![Campos del condominio que se imprimen en el comprobante](../assets/condominio_datos_comprobante.png)

- **Logo**: la imagen que sale arriba a la izquierda del comprobante.
- **RUC / Cédula**, **Dirección** y **Teléfono**: salen debajo del nombre del condominio.
- **Comprobantes de pago**: un bloque informativo, justo encima del número inicial.
   - **Último comprobante emitido**: el número del último comprobante del condominio (*000010* en la captura). Si el condominio todavía no ha emitido ninguno, el bloque lo dice.
   - **Aviso de datos incompletos**: si falta el logo, el RUC, la dirección o el teléfono, el bloque dice cuáles, en letra negrita. En la captura faltan los cuatro: *«Los comprobantes de este condominio saldrán sin: RUC / Cédula, Dirección, Teléfono, Logo. Complete esos datos en este formulario.»*
- **Número inicial de comprobantes**: el número con el que empieza la numeración del condominio. Si lo dejas vacío, el primer comprobante es el *000001*. Solo se puede escribir mientras el condominio no haya emitido ningún comprobante; en la captura ya aparece bloqueado, en gris.

**Cómo utilizarla**

1. Rellena los campos.
2. Pulsa **Guardar** al final del formulario.
3. Vuelve a abrir **Editar**: si ya no falta ningún dato, el aviso desaparece.

**Dónde más aparece el aviso**

Cuando a un condominio le falta alguno de esos cuatro datos, el sistema también lo avisa en otros dos sitios:

- **En el pago**: en el bloque **Datos de facturación** de un pago que todavía no tiene comprobante, con el texto *«El comprobante de este pago saldrá sin: …»* y el nombre del condominio. Pulsa el nombre para ir a completar los datos **antes** de verificar el pago.
- **En el listado de comprobantes**: encima de los filtros, el bloque **Condominios con datos incompletos**. El número entre paréntesis dice cuántos condominios tienen algún dato pendiente. Al entrar, el bloque está cerrado y solo se ve el título. Pulsa el título y se abre la lista:

  ![Bloque Condominios con datos incompletos, abierto](../assets/comprobantes_condominios_incompletos.png)

  Cada línea es un condominio: primero su nombre, en azul, y después los datos que le faltan. Pulsa el nombre para ir directamente a su formulario y completarlo. Pulsa otra vez el título para cerrar la lista.

**Consideraciones**

- Los cambios valen para los comprobantes que se emitan **a partir de ese momento**. Los comprobantes ya emitidos no cambian.
- Los avisos **solo informan**: aunque falten datos, el pago se puede guardar y verificar, y el comprobante se emite igual, con ese espacio vacío.
- El **logo** cuenta como que falta si la imagen no es PNG ni JPEG o el archivo está dañado: en ese caso el comprobante tampoco lo mostraría.
- El aviso se calcula con los datos **guardados**. Después de rellenar un campo, no desaparece hasta que guardas.
- **Número inicial de comprobantes** solo se aplica al emitir el **primer** comprobante del condominio. Si el condominio debe continuar una numeración anterior, escríbelo **antes** de verificar su primer pago.
- Cuando el condominio ya emitió algún comprobante, **Número inicial de comprobantes** aparece bloqueado, con la nota *«Ya no se puede cambiar: el condominio ya emitió comprobantes.»*

## Preguntas frecuentes

**El residente no recibió el correo**

1. Busca el comprobante en el listado y mira su **Estado**. Si está en *Pendiente*, todavía no se ha enviado: espera un par de minutos.
2. Si está en *Generado*, abre el detalle y mira el bloque **Correo**: dice a qué dirección se envió y si salió.
3. Si la dirección está mal o el correo no salió, pulsa **Reenviar correo** (ver [El residente no recibió el correo](#el-residente-no-recibió-el-correo)).

**Al residente le llegó el correo en inglés**

No es un error. El residente tiene la app puesta en inglés, y por eso el correo y el aviso del teléfono le llegan en ese idioma. El PDF adjunto sí está en español. Si prefiere el español, puede cambiarlo él mismo en la app, en **Cuenta** (ver [En qué idioma le llega al residente](#en-qué-idioma-le-llega-al-residente)).

**El código del comprobante sale como «no encontrado»**

Primero comprueba qué código se escribió: la página solo acepta el **código de seguridad** largo, no el código corto impreso en el PDF. Lo más fácil es escanear el código QR.

Si el código era el correcto, busca el comprobante en el listado. Si está en *Pendiente* o *Fallido*, todavía no tiene PDF, y por eso la página de verificación no lo reconoce. Cuando pase a *Generado*, la verificación funcionará (ver [Si un comprobante falló](#si-un-comprobante-falló)).

**Los datos del comprobante están mal**

Un comprobante emitido no se puede corregir: el bloque **Datos de facturación** del pago queda bloqueado. Para que los próximos comprobantes salgan bien:

- Escribe los datos correctos en el bloque **Datos de facturación** del siguiente pago **antes** de verificarlo, o
- pide al residente que corrija sus datos de facturación en la app. Puedes ver los que tiene guardados en [Ver los datos de facturación de una vivienda](#ver-los-datos-de-facturación-de-una-vivienda).

Si hace falta rehacer un comprobante ya emitido, avisa a soporte.

**El comprobante sigue en Pendiente**

Lo normal es que pase a *Generado* en uno o dos minutos. Si después de ese tiempo sigue en *Pendiente*, o si pasa a *Fallido*, abre el comprobante y pulsa **Reintentar** (ver [Si un comprobante falló](#si-un-comprobante-falló)). Si vuelve a fallar, avisa a soporte e indica el **Número** del comprobante, el **ID** del pago y el texto de **Último error**. No hace falta repetir el pago ni volver a verificarlo.
