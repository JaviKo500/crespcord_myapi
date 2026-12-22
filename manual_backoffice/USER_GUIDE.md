# Manual del back office

Esta guía explica, paso a paso y con capturas reales, cómo usar el sitio web de administración de CrespCord (el *back office*) para atender lo que los residentes hacen desde la app y desde el asistente de WhatsApp: verificar pagos, dar seguimiento a reclamos, revisar reservas, supervisar los servicios de proveedores, publicar boletines y consultar los comprobantes de pago que el sistema emite.

> Las capturas se tomaron en sitios de pruebas, con dos cuentas de prueba, una por rol; por eso en la esquina de algunas verás *MOTORA-DESARROLLO* y en otras *Crespcord*. Los condominios *PRUEBAS MOTORA* y *Condominio pruebas jk* (en algunas capturas, *Condominio jk*), los importes y los textos que empiezan por «E2E» o «[Prueba manual]» son datos de prueba. Los datos de personas y de condominios reales aparecen difuminados; los nombres, cédulas y correos que sí se leen son inventados. Los recuadros naranjas son resaltados añadidos para el manual.
>
> Casi todas las capturas muestran solo la parte derecha de la pantalla, sin el menú **Navegación**, para que la letra se lea mejor. En tu pantalla el menú sigue a la izquierda.

## ¿Qué rol tengo?

El back office muestra cosas distintas según el rol de tu usuario:

| | **Backend** | **Administrador edificio** |
|---|---|---|
| Para quién | La administración central: ve todos los condominios. | Quien gestiona uno o varios edificios concretos. |
| Qué condominios ve | Todos. | Solo los condominios que tiene asignados. |
| Pagos | Revisa, aprueba y anula pagos. Reporte de pagos y CSV. | No tiene acceso. |
| Comprobantes de pago | Listado, detalle y CSV. Vuelve a generar un PDF que falló y reenvía el correo. Consulta los datos de facturación que los usuarios guardaron en la app. | No tiene acceso. |
| Reclamos | Ve, edita y da seguimiento. | Igual, pero solo de sus condominios. |
| Reservas y áreas | Listado y calendario. Crea reservas y áreas. | Listado y calendario de sus condominios. Crea reservas y áreas. |
| Servicios de proveedores | Solicitudes, proveedores, ofertas y calificaciones. | Solo consulta las solicitudes de sus condominios. |
| Boletines | Crea boletines generales, por condominio o personalizados. | Crea boletines solo de tipo *Condominio*, para sus condominios. |

## Palabras que usa este manual

| Palabra | Qué significa |
|---|---|
| **Back office** | El sitio web de administración de CrespCord: el que abres en el navegador del ordenador. |
| **Backend** | El rol de la administración central. No es una pantalla: es el tipo de usuario. |
| **ID** | El número que identifica cada registro (un pago, una reserva, un reclamo…). Suele ser un enlace azul: al pulsarlo se abre ese registro. |
| **Filtrar** | Elegir qué quieres ver (un condominio, unas fechas…) y pulsar el botón **Filtrar** para que la tabla muestre solo eso. |
| **CSV** | Un archivo con los datos de una tabla, que se abre con Excel. |
| **PDF** | Un documento que se ve igual en cualquier ordenador o teléfono y se puede imprimir. El comprobante de pago es un PDF. |
| **Código QR** | El cuadrado de puntos negros del comprobante. Se lee con la cámara del teléfono. |
| **RUC** | El número de identificación tributaria de una empresa o de un condominio (13 dígitos). |
| **Transacción** | Cada cambio de estado de un reclamo o de una solicitud, con su fecha y su comentario. |
| **Soporte** | El equipo técnico que mantiene el sistema. |

## Índice

1. [Entrar y moverse por el back office](guia/01_acceso_y_menu.md)
2. [Pagos: reporte, verificación y pagos por WhatsApp](guia/02_pagos.md) · *solo backend*
3. [Reclamos y requerimientos](guia/03_reclamos.md)
4. [Reservas, calendario y áreas comunes](guia/04_reservas.md)
5. [Servicios de proveedores](guia/05_servicios.md)
6. [Boletines](guia/06_boletines.md)
7. [Comprobantes de pago](guia/07_comprobantes.md) · *solo backend*

## Otros manuales

- [Manual de la app](/manual/): lo que ve el residente en el teléfono.
- [Manual del asistente de WhatsApp](/manual/whatsapp/): cómo un residente registra un pago enviando el comprobante.

## Qué no cubre este manual

- Las secciones del menú de backend que **no** forman parte de este módulo (Gestor Bancos, Importar, Alícuotas por enviar, los reportes y exportaciones de alícuotas, gastos, ingresos, ocupantes y propietarios, etc.). Siguen funcionando como siempre.
- La configuración del sitio (roles, permisos, menús, usuarios).
