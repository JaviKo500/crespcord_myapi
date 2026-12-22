[← Servicios](05_servicios.md) · [Índice](../USER_GUIDE.md)

# 6. Boletines

Los boletines son los comunicados que los residentes leen en la app, en **Cuenta → Boletines**.

> Este capítulo se probó con los dos roles. Las diferencias de **backend** están al final, en [Boletines con el rol backend](#boletines-con-el-rol-backend).

## Crear un boletín

**¿Para qué sirve?**
Para enviar un comunicado a los residentes de uno de tus condominios: un corte de agua, una asamblea, un mantenimiento…

**Cómo acceder**
Menú **Navegación** → **Nuevo** → **Boletin**.

**Interfaz**

![Formulario Crear Boletin](../assets/ae_boletin_nuevo.png)

- **Asunto**: el título que verán los residentes.
- **Mensaje**: el texto. La barra permite negritas, listas, enlaces, etc. Los textos en inglés de debajo (*Switch to plain text editor*, *Filtered HTML*) son opciones técnicas: no los toques.
- **Tipo de boletin**: para el administrador edificio solo existe *Condominio*.
- **Condominio**: solo ofrece tus condominios.
- **Enviar a**: *Propietarios*, *Ocupantes* o *Todos*. Aparece al elegir el condominio. En la captura está elegido *Todos*.
- **Adjunto**: un archivo opcional (por ejemplo, el acta en PDF).
- **Guardar**.

**Cómo utilizarla**

1. Escribe el **Asunto** y el **Mensaje**.
2. Elige el **Condominio**.
3. En **Enviar a**, elige a quién va dirigido.
4. Si quieres, adjunta un archivo con **Seleccionar archivo** y **Subir al servidor**.
5. Pulsa **Guardar**.

**Resultado**

Aparece el aviso *«Boletin … se ha creado»* y se abre el boletín con su mensaje, condominio y tipo. La captura muestra solo esa parte: las pestañas **Ver** y **Editar** y los datos del boletín.

![Boletín creado: pestañas Ver y Editar, mensaje, condominio y tipo](../assets/ae_boletin_publicado.png)

Para corregirlo después, usa la pestaña **Editar**.

**Consideraciones**

- **Revisa bien antes de guardar.** El formulario no tiene opción de borrador ni de despublicar para el administrador edificio, y el boletín queda publicado al guardar. Para retirar un boletín hay que pedirlo a la administración (backend).
- Elige siempre un **Condominio**. Si no eliges uno de tus condominios, el boletín no se guarda y aparece este error:

  ![Error al guardar un boletín sin condominio](../assets/ae_boletin_error_condominio.png)

  *«Debe seleccionar uno de los condominios que administra.»*
- **El boletín no se traduce.** Algunos residentes usan la app en inglés, y la app les muestra en inglés sus botones y sus avisos. El boletín, en cambio, les llega **tal como lo escribiste**. Si en un condominio hay residentes que no hablan español, puedes escribir el mensaje en los dos idiomas, uno debajo del otro.

## Boletines con el rol backend

El formulario es el mismo, con dos diferencias que se ven al abrir cada lista (en la captura las dos listas están cerradas):

![Formulario Crear Boletin de un usuario backend](../assets/boletin_backend.png)

- **Tipo de boletin**, al pulsarlo, ofrece tres opciones: *General*, *Condominio* y *Personalizado*.
- **Condominio**, al pulsarlo, ofrece todos los condominios, no solo algunos.

Tampoco tiene opción de borrador: el boletín queda publicado al guardar.
