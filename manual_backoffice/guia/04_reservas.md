[← Reclamos](03_reclamos.md) · [Índice](../USER_GUIDE.md) · [Siguiente: Servicios →](05_servicios.md)

# 4. Reservas, calendario y áreas comunes

Los residentes reservan las áreas comunes (asadero, piscina, gimnasio…) desde la app. Aquí se consultan esas reservas y también se crean reservas y áreas.

> **Backend** ve las reservas de todos los condominios. **Administrador edificio** ve solo las de sus condominios.

## Listado de reservas

**¿Para qué sirve?**
Para buscar reservas en forma de tabla: por condominio, por área, por estado o por fechas.

**Cómo acceder**
Menú **Navegación** → **Listado de reservas**.

**Interfaz**

![Listado de reservas confirmadas](../assets/reservas_listado.png)

- **Filtros**:
   - **Condominio**.
   - **Área**: se activa al elegir un condominio.
   - **Estado**: *Confirmada* o *Cancelada*.
   - **Fecha de reserva desde / hasta**.

   Pulsa **Filtrar** para aplicarlos.
- **Tabla**: ID, Fecha, Horario, Área, Condominio, Vivienda, Solicitante y Estado.
- **Cancelación**: en una reserva cancelada indica quién la canceló (*Usuario* o *Admin*) y el motivo.
- **Creada**: cuándo se hizo la reserva.
- **ID**: abre la reserva.

**Consideraciones**

- Esta pantalla solo sirve para consultar. Para cancelar una reserva, ábrela (ver [Cancelar una reserva](#cancelar-una-reserva)).

## Calendario de reservas

**¿Para qué sirve?**
Para ver de un vistazo qué áreas están ocupadas cada día.

**Cómo acceder**
Menú **Navegación** → **Calendario reservas**.

**Interfaz**

![Calendario de reservas, vista por mes](../assets/calendario_mes.png)

- **Filtros**:
   - **Condominio**.
   - **Área**: muestra *«- Elige un condominio -»* hasta que eliges uno.
   - **Estado**: *Confirmadas*, *Canceladas* o *Todas*.
   - **Fecha de referencia**: el día que quieres ver.

   Pulsa **Filtrar** para aplicarlos.
- **‹ hoy ›**: semana o mes anterior, vuelta a hoy y semana o mes siguiente.
- **Mes / Semana**: cambia la vista.
- **Reservas**: cada una con su horario y su área, en un color por área. Una reserva que termina al día siguiente lleva **+1** y, en el día siguiente, una flecha **↪**.

**Cómo utilizarla**

1. Elige el **Condominio** y, si quieres, el **Área**.
2. Pulsa **Filtrar**.
3. Muévete con **‹** y **›**, o cambia entre **Mes** y **Semana**.
4. Pulsa una reserva para ver su detalle:

   <img src="../assets/calendario_detalle_reserva.png" alt="Detalle de una reserva en el calendario" width="480">

   Muestra el usuario, la vivienda, el área, el condominio, la fecha, el horario, la duración, el estado y cuándo se creó. **Ver más** abre la reserva completa en otra pestaña.

Así lo ve un administrador edificio en la vista **Semana**: el filtro **Condominio** solo ofrece sus condominios.

![Calendario de un administrador edificio, vista por semana](../assets/ae_calendario_semana.png)

**Consideraciones**

- El calendario solo sirve para consultar: no se crean ni se cambian reservas desde aquí.

## Cancelar una reserva

**¿Para qué sirve?**
Para anular una reserva confirmada, por ejemplo si el área no estará disponible.

**Cómo acceder**
En **Listado de reservas**, pulsa el **ID** de la reserva. También desde el calendario, con **Ver más**.

**Interfaz**

![Reserva a punto de cancelarse, con el estado, el motivo y el botón Guardar resaltados](../assets/reserva_cancelar.png)

Los tres elementos que vas a usar están al final del formulario, resaltados en naranja en la captura:

- **Estado de la reserva**: *Confirmada* o *Cancelada*.
- **Motivo de cancelación**: texto libre. Es obligatorio para cancelar: al elegir *Cancelada* aparece un asterisco (**\***) junto a su nombre.
- **Guardar**: el botón verde.

**Cómo utilizarla**

1. Cambia **Estado de la reserva** a **Cancelada**.
2. Escribe el **Motivo de cancelación**.
3. Pulsa **Guardar**.

**Resultado**

Aparece el aviso *«Reserva … ha sido actualizado»*. En **Listado de reservas** la reserva queda **Cancelada** y la columna **Cancelación** muestra quién la canceló y el motivo:

![Reserva cancelada en el listado](../assets/reserva_cancelada_listado.png)

**Consideraciones**

- Sin **Motivo de cancelación** la reserva no se guarda: aparece el aviso *«Escriba el motivo de cancelación: es obligatorio para cancelar una reserva»*. El residente ve ese motivo.
- **Cancelada por** no se elige: el sistema anota *Admin* al cancelar desde aquí y *Usuario* cuando el residente cancela desde la app. El campo no aparece hasta que la reserva queda guardada como cancelada; a partir de entonces se muestra bloqueado, solo para consulta.
- Si vuelves a poner una reserva cancelada en *Confirmada*, **Cancelada por** se vacía.
- Cancela en lugar de borrar: la reserva cancelada queda en el historial con su motivo. El administrador edificio solo tiene los botones **Guardar** y **Vista previa** (como en la captura); backend ve además un botón rojo **Eliminar**, que no se debe usar para cancelar.

## Crear una reserva

> Backend y administrador edificio. El formulario es el mismo para los dos roles.

**¿Para qué sirve?**
Para reservar un área en nombre de un residente.

**Cómo acceder**
Menú **Navegación** → **Nuevo** → **Reserva**.

**Interfaz**

![Formulario Crear Reserva, con el autocompletado de Condominio](../assets/ae_reserva_nueva.png)

- **Título**.
- **Condominio**, **Vivienda**, **Solicitante** y **Área**: se rellenan escribiendo y eligiendo una sugerencia de la lista. Si eres administrador edificio, solo aparecen los de tus condominios. En la captura, al escribir *prue* salen los dos condominios de prueba.
   - **Vivienda** y **Área** están bloqueadas hasta que eliges el **Condominio**, y solo ofrecen las de ese condominio.
   - **Solicitante** está bloqueado hasta que eliges la **Vivienda**, y solo ofrece al propietario y a los ocupantes de esa vivienda. Se busca por su nombre de usuario.
- **Fecha**: año, mes y día. Las tres listas tienen el nombre en inglés: *Year* (año), *Month* (mes) y *Day* (día).
- **Hora de inicio** y **Hora de fin**: dos listas con las horas del área elegida, en formato de 24 horas (*13:00*, *17:00*). Están bloqueadas hasta que eliges el **Área**.
- **Estado de la reserva** y **Motivo de cancelación**: para una reserva nueva, deja *Confirmada* y el motivo vacío.

**Cómo utilizarla**

1. Escribe el **Título**.
2. En **Condominio**, escribe unas letras y elige de la lista. Haz lo mismo, en este orden, con **Vivienda**, **Solicitante** y **Área**. Al elegir, el sistema añade un número entre paréntesis detrás del nombre (por ejemplo, *Asadero (529800)*): es normal, déjalo como está.
3. Elige la **Fecha**, luego la **Hora de inicio** y después la **Hora de fin** (por ejemplo, *10:00* y *11:00*).

   ![Formulario de reserva relleno](../assets/ae_reserva_llena.png)

4. Pulsa **Guardar**.

**Resultado**

Aparece el aviso *«Reserva … se ha creado»* y se abre la reserva, en estado **Confirmada**. También aparece en **Listado de reservas** y en el calendario.

![Reserva creada](../assets/ae_reserva_creada.png)

La captura corresponde a otra reserva de prueba, hecha en otro condominio; por eso el condominio no coincide con el de la captura anterior.

**Consideraciones**

*Lo más importante*

- Si te equivocas, no la puedes borrar: cancélala (ver [Cancelar una reserva](#cancelar-una-reserva)).
- Elige siempre una sugerencia de la lista: si escribes el nombre a mano sin elegirlo, los campos que dependen de él siguen bloqueados.
- Si cambias el **Condominio**, se vacían **Vivienda**, **Solicitante** y **Área**. Si cambias la **Vivienda**, se vacía el **Solicitante**.
- Si la vivienda o el área no son del condominio, o el solicitante no vive en la vivienda, la reserva no se guarda y el formulario marca el campo en rojo.

*Sobre las horas*

- Las horas que ofrecen las listas salen del área: van desde su **Hora de apertura** hasta su **Hora de cierre**, de bloque en bloque (**Tamaño del bloque**). La **Hora de fin** solo ofrece horas posteriores a la de inicio y dentro de la **Duración máxima** del área.
- Si cambias el **Área**, o la **Hora de inicio**, se vacía la hora que ya no esté entre las nuevas opciones: vuelve a elegirla.
- Al abrir una reserva antigua cuya hora no coincide con los bloques del área (por ejemplo, *16:20*), la hora se conserva y aparece al final de la lista.
- Si el área no tiene bien puestos su horario o su tamaño de bloque, en lugar de las listas aparecen los cuadros de texto de antes: escribe la hora en formato **HH:MM** de 24 horas (*8:00* o *24:00* no son válidas).

*Si el formulario no deja guardar*

- La reserva tiene que cumplir las reglas del área, igual que si el residente la hiciera desde la app. No se guarda, y el formulario marca el campo en rojo, si:
  - el área no está **activa**;
  - la fecha y la hora de inicio ya pasaron;
  - el horario queda fuera del **horario de atención** del área, o cruza la medianoche en un área que cierra el mismo día;
  - dura más que la **duración máxima** del área;
  - se cruza con otra reserva y el área ya no tiene **cupo** en ese horario;
  - la vivienda ya tiene otra reserva **activa** en esa área;
  - el área es solo para propietarios (o solo para inquilinos) y el solicitante no lo es.
- La única diferencia con la app: desde aquí **sí** puedes reservar para una vivienda con saldo pendiente.

*Casos poco frecuentes*

- Estas reglas se revisan al crear la reserva, al cambiarle la vivienda, el solicitante, el área, la fecha o las horas, y al volver a poner en *Confirmada* una reserva cancelada. **Cancelar** una reserva nunca las revisa.
- Si el formulario marca dos problemas en el mismo campo, muestra el primero; al corregirlo y guardar, muestra el siguiente.
- Si otra persona reserva el mismo horario a la vez (desde aquí o desde la app), solo entra una de las dos: la otra ve el aviso de que el horario se cruza con una reserva existente.
- Si aparece *«No se pudo leer este campo para comprobar las reglas del área»*, revisa el valor de ese campo; si es correcto, avisa al equipo técnico.

## Crear un área común

> Backend y administrador edificio.

**¿Para qué sirve?**
Para dar de alta un área reservable (piscina, asadero, cancha…) y fijar sus reglas de uso.

**Cómo acceder**
Menú **Navegación** → **Nuevo** → **Área**.

**Interfaz**

![Formulario Crear Área](../assets/ae_area_nueva.png)

- **Nombre del área** y **Condominio** (obligatorio, con autocompletado).
- **Imagen**: PNG o JPG.
- **Hora de apertura** y **Hora de cierre**: cada una con dos listas, la hora (00 a 23) y los minutos (de 5 en 5, más *59* para poder cerrar a las *23:59*).
- **Tamaño del bloque (min)**: cada cuántos minutos se puede empezar una reserva; viene en 60. **Duración máxima (min)**: lo máximo que puede durar una reserva; viene en 120.
- **Estado del área**: *Activo*, *Cerrado* o *En Mantenimiento*.
- **Quién puede reservar**: *Ambos*, *Propietario* o *Arrendatario*.
- **Antelación mínima para cancelar (min)**: con cuántos minutos de antelación puede cancelar el residente; viene en 120.
- Más abajo, fuera de la captura, están **Categoría del área** (obligatoria), **Instrucciones o notas** (el texto que la app muestra al residente antes de reservar) y **Reservas simultáneas permitidas**.

**Cómo utilizarla**

1. Rellena los campos obligatorios (marcados con \*).
2. En cada hora, elige primero la hora y después los minutos. Si solo eliges la hora, los minutos quedan en *00*.
3. Pulsa **Guardar**.

**Consideraciones**

- Si falta un campo obligatorio, el formulario no se guarda y muestra el error arriba, con el campo marcado en rojo. En la captura falta el condominio: *«El campo Condominio es obligatorio.»*

  ![Error al crear un área sin condominio](../assets/area_error_condominio.png)

- Con las listas ya no se puede escribir mal una hora. Si al abrir un área antigua una hora aparece como cuadro de texto en lugar de listas, es que está mal guardada: escríbela en formato **HH:MM** de 24 horas (**08:00**, no *8:00*; *24:00* no se acepta). Mientras no lo esté, el formulario no se guarda y muestra *«Hora de apertura: el formato debe ser HH:MM en 24 horas (por ejemplo 08:00 o 22:30).»*
