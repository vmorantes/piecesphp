<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/es/10-tu-perfil.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Todo lo de tu cuenta está en el menú de tu nombre, arriba a la derecha.</p>
<h2 class="ui header" id="tus-datos">Tus datos</h2>
<p>Elige <strong>«Editar Cuenta»</strong>: tu cuenta se abre en un panel lateral. Cambia lo que necesites y guarda.</p>
<h2 class="ui header" id="tu-contrasena">Tu contraseña</h2>
<p>Elige <strong>«Cambiar contraseña»</strong>. Para cambiarla, el sistema te pide primero la contraseña actual.</p>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="ui header" id="la-seguridad-de-tu-cuenta">La seguridad de tu cuenta</h2>
<p>En el menú de tu usuario, elige <strong>«Seguridad»</strong>: a su lado ves si tu verificación en dos pasos está <strong>«Activa»</strong> o
<strong>«Inactiva»</strong>. Se abre la pantalla <strong>«Seguridad»</strong> en la pestaña de la verificación en dos pasos. En la pestaña
<strong>«Mis sesiones»</strong> ves las sesiones abiertas con tu cuenta. En cada una puedes <strong>«Cerrar»</strong> la que no reconozcas o <strong>«Extender»</strong> la tuya, y <strong>«Cerrar las demás sesiones»</strong> las cierra todas menos la que estás usando.</p>
<p><img class="ui image" alt="La seguridad de tu cuenta" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/my-space-admin-user-security.webp')); ?>"></p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="ui header" id="tus-claves-de-api">Tus claves de API</h2>
<p>Una clave de API deja que un programa externo use, en tu nombre, las herramientas de la plataforma que elijas. Trátala
como una contraseña. En <strong>«Seguridad»</strong> aparece la pestaña <strong>«Claves de API»</strong> si tu tipo de usuario puede crear claves,
si administras las de la plataforma o si ya tienes alguna; si no, la pestaña no aparece. Si no puedes crear, lo dice: qué tipos
pueden lo decide quien administra la política de claves. Tampoco aparece mientras alguien te suplanta.</p>
<p>La pestaña lista tus claves con su <strong>estado</strong> (<strong>Viva</strong>, <strong>Caducada</strong> o <strong>Revocada</strong>), cuándo <strong>caduca</strong>, su <strong>último
uso</strong> (o <strong>«Nunca»</strong>) y cuántas peticiones lleva hoy. En cada clave viva, <strong>«Revocar»</strong> (pide confirmación): el programa
que la use deja de tener acceso.</p>
<h3 class="ui header">Crear una clave</h3>
<p>En <strong>«Crear clave»</strong>:</p>
<ol>
<li><strong>«Nombre»</strong>: para qué es, por ejemplo «Informe semanal».</li>
<li><strong>«Herramientas»</strong>: marca las que el programa podrá usar. Solo salen las que tu tipo de usuario puede conceder. Las
   que cambian datos llevan la etiqueta <strong>«Escribe»</strong>.</li>
<li><strong>«Caduca el»</strong>: obligatoria; la eliges tú. Los botones <strong>«30 días»</strong>, <strong>«1 año»</strong> y <strong>«50 años»</strong> la rellenan por ti.</li>
<li><strong>Tu contraseña</strong>, o, si tienes la verificación en dos pasos activa, el <strong>«Código de tu app de doble factor o código
   de seguridad»</strong>. Se pide para confirmar que eres tú. Si te equivocas, el sistema lo dice y no crea nada.</li>
</ol>
<p>Pulsa <strong>«Crear clave»</strong>. Se abre la ventana <strong>«Tu clave de API»</strong> con el secreto, la <strong>«Dirección (POST)»</strong> a la que
debe llamar el programa y la <strong>«Cabecera»</strong> que debe enviar. <strong>El secreto se muestra una sola vez</strong>: pulsa <strong>«Copiar»</strong>
y guárdalo en un lugar seguro. Si lo pierdes, no hay forma de recuperarlo: revoca la clave y crea otra. Al terminar,
<strong>«Ya la he guardado»</strong> cierra la ventana.</p>
<div class="ui warning message">
<div class="header">Cuándo se revocan tus claves solas</div>
<p>Cambiar tu contraseña o usar <strong>«Cerrar las demás sesiones»</strong> revoca todas tus claves vivas; los programas que las
usan dejan de funcionar hasta que crees otras. Cerrar una sola sesión, o salir, no las revoca.</p>
</div>
<?php endif; ?>
