[← Pagos](02_pagos.md) · [Índice](../USER_GUIDE.md) · [Siguiente: Reservas →](04_reservas.md)

# 3. Reclamos y requerimientos

Los residentes envían reclamos y requerimientos desde la app. Aquí la administración los revisa y les da seguimiento. Cada cambio de estado se registra como una **transacción**, que el residente ve en la línea de tiempo de su reclamo.

> **Backend** ve los reclamos de todos los condominios. **Administrador edificio** ve y gestiona solo los de sus condominios.

## Listado de reclamos

**¿Para qué sirve?**
Para ver los reclamos recibidos, filtrarlos y abrir uno para atenderlo.

**Cómo acceder**
Menú **Navegación** → **Reclamos - Requerimientos**.

**Interfaz**

![Listado de reclamos](../assets/reclamos_listado.png)

- **Crear reclamo**: para registrar un reclamo en nombre de un residente (por ejemplo, uno que llegó por teléfono).
- **Filtros**:
   - **Condominio**.
   - **Estado**: Recibido, En proceso, Resuelto o Cerrado.
   - **Tipo**: Reclamo o Requerimiento.
   - **Fecha de recepción desde / hasta**.

   Pulsa **Filtrar** para aplicarlos.
- **Tabla**: ID, **Asunto**, Condominio, Estado, Tipo, Solicitante y Fecha de recepción.
- **Asunto**: abre el reclamo para atenderlo.

Así lo ve un administrador edificio. La pantalla se titula solo *Reclamos* y, al abrir la lista **Condominio**, solo ofrece sus condominios.

![Listado de reclamos de un administrador edificio](../assets/ae_reclamos.png)

## Atender un reclamo

**¿Para qué sirve?**
Para revisar los datos del reclamo y ver su historial.

**Cómo acceder**
En el listado, pulsa el **Asunto** del reclamo.

**Interfaz**

![Formulario de un reclamo](../assets/reclamo_editar.png)

- **Asunto**, **Condominio**, **Solicitante** y **Descripción**: lo que envió el residente. Los textos en inglés que hay bajo el cuadro de **Descripción** (*Switch to plain text editor*, *Filtered HTML*) son opciones técnicas: no hace falta tocarlos.
- **Estado**: aparece en gris y **no se puede cambiar aquí**. El estado cambia creando una transacción (ver abajo).
- Más abajo, fuera de esta captura, están **Tipo**, **Fecha de recepción**, **Visibilidad** (*Privado* o *Público*), las **Imágenes** y el **Adjunto** que envió el residente. Junto a cada imagen o archivo hay un botón rojo **Eliminar**: no lo pulses, borraría lo que envió el residente.

Al final del formulario está la **Línea de tiempo de transacciones**:

![Línea de tiempo de un reclamo](../assets/reclamo_linea_tiempo.png)

- **Guardar**: guarda los cambios de los campos de arriba. **Vista previa**, a su lado, no guarda nada.
- **Crear transacción**: para cambiar el estado del reclamo.
- **Tabla**: cada cambio de estado, con la fecha, el comentario y quién lo hizo (**Autor**). El cambio más reciente está **arriba**. La fila de abajo del todo (*Recibido*) es la más antigua: la crea el sistema solo, en cuanto llega el reclamo, y por eso su **Autor** está vacío.
- **Editar**: para corregir una transacción.

## Cambiar el estado (crear una transacción)

**¿Para qué sirve?**
Para avanzar el reclamo (*En proceso*, *Resuelto*, *Cerrado*) y dejar un comentario al residente.

**Cómo acceder**
Abre el reclamo y, en **Línea de tiempo de transacciones**, pulsa **Crear transacción**. El administrador edificio también lo encuentra en **Nuevo** → **Transacción de reclamo**.

**Interfaz**

![Formulario Crear transacción](../assets/reclamo_crear_transaccion.png)

- **Estado**: el nuevo estado (Recibido, En proceso, Resuelto o Cerrado).
- **Fecha de estado**: viene con la fecha y la hora actuales. Si la cambias, escríbela con el año delante: año, mes y día separados por guiones, un espacio y la hora (**AAAA-MM-DD HH:MM**; por ejemplo, *2026-10-16 12:00* es el 16 de octubre de 2026 a las 12:00).
- **Comentario**: lo que quieres contar al residente. Es obligatorio.
- **Imágenes** y **Adjunto**: opcionales, por ejemplo una foto de la reparación.

**Cómo utilizarla**

1. Elige el nuevo **Estado**.
2. Deja la **Fecha de estado** como viene o escríbela con el formato indicado.
3. Escribe el **Comentario**.
4. Si quieres, adjunta imágenes o un archivo con **Seleccionar archivo** y **Subir al servidor**.
5. Pulsa **Guardar**.

**Resultado**

Vuelves al formulario del reclamo. La nueva transacción aparece arriba del todo en la línea de tiempo, con tu usuario como **Autor** (difuminado en la captura), y el **Estado** del reclamo cambia al que elegiste. En la tabla la fecha se muestra al revés de como la escribiste, con el día delante: *16/10/2026 12:00*.

![Transacción En proceso añadida a la línea de tiempo](../assets/reclamo_transaccion_creada.png)

En el listado de reclamos, el reclamo aparece con su nuevo estado.

**Consideraciones**

- Si la fecha no tiene el formato correcto, el formulario no se guarda y muestra este error:

  ![Error de formato de fecha](../assets/reclamo_transaccion_error_fecha.png)

  *«La fecha debe tener el formato AAAA-MM-DD HH:MM, con una fecha y una hora válidas.»* Corrige la fecha (por ejemplo, *2026-10-16 12:00* en vez de *16/10/2026*) y pulsa **Guardar** otra vez.
- Estado, Fecha de estado y Comentario son obligatorios.
