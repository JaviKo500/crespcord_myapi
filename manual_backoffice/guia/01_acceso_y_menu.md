[Índice](../USER_GUIDE.md) · [Siguiente: Pagos →](02_pagos.md)

# 1. Entrar y moverse por el back office

## Iniciar sesión

**¿Para qué sirve?**
Para entrar al sitio de administración con tu usuario de backend o de administrador edificio.

**Cómo acceder**
Abre en el navegador la dirección del sitio de CrespCord y entra con tu usuario y contraseña.

**Consideraciones**

- Es el mismo sitio web de siempre. Lo que cambia según tu rol es el menú **Navegación** de la izquierda.
- Si eres administrador edificio y, nada más entrar, el sistema te saca de la sesión, pide a la administración que revise tu cuenta: tu rol necesita una configuración que se hace a mano en cada servidor.

## Menú de backend

**¿Para qué sirve?**
Reúne los accesos a todas las pantallas. Las de este manual están al final del menú **Navegación**, a la izquierda de la pantalla.

**Interfaz**

![Final del menú Navegación de un usuario backend](../assets/menu_backend.png)

| Enlace | Qué abre | Capítulo |
|---|---|---|
| **Reporte pagos registrador** | El reporte de pagos con filtro por canal (app, WhatsApp, back office). La pantalla que abre se titula *Reporte de pagos*. | [Pagos](02_pagos.md) |
| **Comprobantes de pago** | El listado de los comprobantes emitidos. | [Comprobantes](07_comprobantes.md#listado-de-comprobantes) |
| **Datos de facturación** | Los datos de facturación que los usuarios guardaron en la app. | [Comprobantes](07_comprobantes.md#ver-los-datos-de-facturación-de-una-vivienda) |
| **Calendario reservas** | Las reservas en un calendario por mes o por semana. | [Reservas](04_reservas.md#calendario-de-reservas) |
| **Listado de reservas** | Las reservas en forma de tabla. | [Reservas](04_reservas.md) |
| **Proveedores** | El directorio de proveedores. | [Servicios](05_servicios.md#proveedores) |
| **Proveedores ▾** → **Solicitudes a proveedores** | Los servicios que piden los residentes. | [Servicios](05_servicios.md) |
| **Proveedores ▾** → **Calificaciones de servicio** | Las estrellas que dejan los residentes a los proveedores. | [Servicios](05_servicios.md#calificaciones-de-servicio) |
| **Proveedores ▾** → **Ofertas de proveedores** | Los presupuestos enviados por los proveedores. | [Servicios](05_servicios.md#ofertas-de-proveedores) |
| **Reclamos - Requerimientos** | El listado de reclamos. Es el último enlace del menú; en la captura queda tapado por la lista de **Proveedores**. | [Reclamos](03_reclamos.md) |

**Consideraciones**

- **Comprobantes de pago** y **Datos de facturación** (en los recuadros naranjas de la captura) están justo debajo de **Reporte pagos registrador**. Son los dos enlaces más nuevos del menú.
- **Solicitudes a proveedores**, **Calificaciones de servicio** y **Ofertas de proveedores** no se ven a primera vista. Para llegar a ellas se pulsa dos veces: primero **Proveedores**, que abre el directorio; entonces, junto a la palabra **Proveedores** del menú aparece una flechita (**▾**). Pulsa otra vez **Proveedores ▾** y se despliega la lista con los tres enlaces, como en la captura.
- No confundas **Reporte pagos registrador** (el de este manual, al final del menú) con **Reporte Pagos** (más arriba): son pantallas distintas.

## Menú de administrador edificio

**¿Para qué sirve?**
El administrador edificio tiene un menú corto, solo con lo que puede usar.

**Interfaz**

![Menú y pantalla Nuevo de un administrador edificio](../assets/ae_nuevo.png)

- **Gestor**: la lista de contenido de tus condominios (ver abajo).
- **Nuevo**: para crear contenido. Solo ofrece lo que tu rol puede crear: **Boletin**, **Reclamo**, **Reserva**, **Transacción de reclamo** y **Área**. Es la pantalla de la captura.
- **Calendario reservas**, **Listado de reservas** y **Reclamos - Requerimientos**: las mismas pantallas que usa backend, pero filtradas a tus condominios.
- **Solicitudes a proveedores**: tu rol también puede consultar esta pantalla (ver [Servicios](05_servicios.md)). Si el enlace no aparece en tu menú, como en la captura, pide a la administración que te lo añada.

## Gestor (lista de contenido)

**¿Para qué sirve?**
Para buscar cualquier contenido de tus condominios y abrirlo o editarlo.

**Cómo acceder**
Menú **Navegación** → **Gestor**. La pantalla que se abre se titula **Contenido**: es la misma.

**Interfaz**

![Gestor de contenido de un administrador edificio](../assets/ae_contenido.png)

- **Filtros**: Título, Tipo, Autor, Publicado y Vocabulario. Pulsa **Apply** (significa «aplicar»; hace lo mismo que **Filtrar** en las demás pantallas) y **Reiniciar** para quitarlos. En las listas, **- Any -** significa «cualquiera».
- **Añadir contenido**: lleva a la misma pantalla que **Nuevo**.
- **Tabla**: los contenidos más recientes primero, con su tipo, autor, si está publicado y la fecha de la última actualización. En esta pantalla la fecha sale con el **mes delante** (*10/16/2026* es el 16 de octubre). La etiqueta **nuevo** junto a un título solo indica que todavía no lo has abierto.
- **editar**: aparece solo en lo que tu rol puede modificar (por ejemplo, reclamos y sus transacciones). Lo demás (viviendas, condominios, solicitudes de servicio…) solo se puede ver.

## Acceso denegado

Si abres una pantalla que no corresponde a tu rol (por ejemplo, un administrador edificio que entra al reporte de pagos con un enlace), verás este aviso:

![Aviso «Acceso denegado» visto por un administrador edificio](../assets/ae_acceso_denegado.png)

El aviso dice *«Usted no está autorizado para visitar esta página.»* No es un error del sistema: esa pantalla no está disponible para tu rol. Vuelve con cualquier enlace del menú.

**Consideraciones**

- El administrador edificio **no puede borrar** nada. Para retirar una reserva se cancela, y para lo demás hay que pedirlo a la administración. Ver también [Boletines](06_boletines.md).

## Textos en inglés y otros detalles de las pantallas

Algunas pantallas muestran palabras en inglés o detalles que pueden despistar. No son errores. Esto es lo que significan:

| Lo que ves | Qué significa | Qué hacer |
|---|---|---|
| **Year**, **Month**, **Day**, **Hour**, **Minute** | Año, mes, día, hora y minuto. Aparecen en los campos de fecha. | Elige cada dato en su lista. |
| **Date** | Fecha. | Escribe o elige la fecha. |
| **Apply** y **- Any -** | «Aplicar» y «cualquiera». Aparecen en los filtros del **Gestor**. | **Apply** equivale a **Filtrar**. |
| **Switch to plain text editor** y **Filtered HTML** | Opciones técnicas del cuadro donde se escribe un mensaje largo. | No las toques. |
| **Plain text** y **Más información sobre los formatos de texto** | Lo mismo: opciones técnicas del cuadro de texto. | No las toques. |
| Un número entre paréntesis tras un nombre, como *Asadero (529800)* | El número de registro (ID) de ese elemento. Lo añade el sistema al elegir una sugerencia. | Déjalo como está. |
| **- Ninguno -** o **- Seleccionar -** en una lista | Que todavía no hay nada elegido. | Elige una opción si el campo es obligatorio. |
| Un asterisco rojo (**\***) junto al nombre de un campo | Que el campo es obligatorio. | Rellénalo antes de guardar. |
| Un botón rojo **Eliminar** junto a un archivo o una imagen | Quita ese archivo del registro. | **No lo pulses** si solo quieres ver el archivo: para verlo, pulsa su nombre. |
| **Vista previa** junto a **Guardar** | Muestra cómo quedaría, sin guardar nada. | Para guardar, pulsa **Guardar**. |
| **Mensaje del historial de revisiones** | Una nota interna opcional, al final de algunos formularios. | Déjalo vacío. |
| **Mostrar pesos de la fila** u **Ocultar pesos de la fila** | Una opción técnica para ordenar archivos. | No la toques. |
| Una fecha con el mes delante, como *09/23/2026* | El 23 de septiembre. Pasa en el **Gestor** y al ver un pago guardado. | Fíjate en cuál de los dos números es mayor que 12: ese es el día. |
