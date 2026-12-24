---
titulo: Tu perfil
rutas: [users-form-profile, my-space-admin-user-security]
---

# Tu perfil

Todo lo de tu cuenta está en el menú de tu nombre, arriba a la derecha.

## Tus datos

Elige **«Editar Cuenta»**: tu cuenta se abre en un panel lateral. Cambia lo que necesites y guarda.

## Tu contraseña

Elige **«Cambiar contraseña»**. Para cambiarla, el sistema te pide primero la contraseña actual.

## La seguridad de tu cuenta
<!-- ve: my-space-admin-user-security -->

En el menú de tu usuario, elige **«Seguridad»**: a su lado ves si tu verificación en dos pasos está **«Activa»** o
**«Inactiva»**. Se abre la pantalla **«Seguridad»** en la pestaña de la verificación en dos pasos. En la pestaña
**«Mis sesiones»** ves las sesiones abiertas con tu cuenta. En cada una puedes **«Cerrar»** la que no reconozcas o **«Extender»** la tuya, y **«Cerrar las demás sesiones»** las cierra todas menos la que estás usando.

![La seguridad de tu cuenta](img/my-space-admin-user-security.webp)

## Tus claves de API
<!-- ve: my-space-admin-user-security -->

Una clave de API deja que un programa externo use, en tu nombre, las herramientas de la plataforma que elijas. Trátala
como una contraseña. En **«Seguridad»** aparece la pestaña **«Claves de API»** si tu tipo de usuario puede crear claves,
si administras las de la plataforma o si ya tienes alguna; si no, la pestaña no aparece. Si no puedes crear, lo dice: qué tipos
pueden lo decide quien administra la política de claves. Tampoco aparece mientras alguien te suplanta.

La pestaña lista tus claves con su **estado** (**Viva**, **Caducada** o **Revocada**), cuándo **caduca**, su **último
uso** (o **«Nunca»**) y cuántas peticiones lleva hoy. En cada clave viva, **«Revocar»** (pide confirmación): el programa
que la use deja de tener acceso.

### Crear una clave

En **«Crear clave»**:

1. **«Nombre»**: para qué es, por ejemplo «Informe semanal».
2. **«Herramientas»**: marca las que el programa podrá usar. Solo salen las que tu tipo de usuario puede conceder. Las
   que cambian datos llevan la etiqueta **«Escribe»**.
3. **«Caduca el»**: obligatoria; la eliges tú. Los botones **«30 días»**, **«1 año»** y **«50 años»** la rellenan por ti.
4. **Tu contraseña**, o, si tienes la verificación en dos pasos activa, el **«Código de tu app de doble factor o código
   de seguridad»**. Se pide para confirmar que eres tú. Si te equivocas, el sistema lo dice y no crea nada.

Pulsa **«Crear clave»**. Se abre la ventana **«Tu clave de API»** con el secreto, la **«Dirección (POST)»** a la que
debe llamar el programa y la **«Cabecera»** que debe enviar. **El secreto se muestra una sola vez**: pulsa **«Copiar»**
y guárdalo en un lugar seguro. Si lo pierdes, no hay forma de recuperarlo: revoca la clave y crea otra. Al terminar,
**«Ya la he guardado»** cierra la ventana.

!!! warning "Cuándo se revocan tus claves solas"
    Cambiar tu contraseña o usar **«Cerrar las demás sesiones»** revoca todas tus claves vivas; los programas que las
    usan dejan de funcionar hasta que crees otras. Cerrar una sola sesión, o salir, no las revoca.
