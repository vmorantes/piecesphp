<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/es/14-programas-externos.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Un programa externo, como un asistente de IA o una automatización, puede usar la plataforma en tu nombre si le das una <strong>clave de API</strong>.</p>
<div class="ui styled fluid accordion" data-section-accordion>
<h2 class="active title" id="que-es-una-clave"><span role="button" tabindex="0" aria-expanded="true" aria-controls="que-es-una-clave-contenido"><i class="dropdown icon" aria-hidden="true"></i>Qué es una clave</span></h2>
<div class="active content" id="que-es-una-clave-contenido">
<p>Una clave es como una contraseña hecha para un solo programa:</p>
<ul>
<li><strong>Actúa en tu nombre.</strong> Nunca puede más de lo que tú puedes hacer en el panel. Si pierdes un permiso, la clave también.</li>
<li><strong>Solo usa las herramientas que le marques</strong> al crearla: buscar publicaciones, consultar un listado, crear un registro…</li>
<li><strong>Caduca</strong> el día que elijas, y puedes anularla antes.</li>
<li>Lo que el programa haga con ella queda hecho a tu nombre.</li>
</ul>
<p>Haz una clave para cada programa. Así, si una se pierde, anulas esa y los demás siguen funcionando.</p>
</div>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="title" id="crear-una-clave"><span role="button" tabindex="0" aria-expanded="false" aria-controls="crear-una-clave-contenido"><i class="dropdown icon" aria-hidden="true"></i>Crear una clave</span></h2>
<div class="content" id="crear-una-clave-contenido">
<p>En el menú de tu nombre, arriba a la derecha, elige <strong>«Seguridad»</strong> y abre la pestaña <strong>«Claves de API»</strong>. Si no te sale, tu tipo
de usuario no puede crear claves: qué tipos pueden lo decide quien administra la plataforma. A quien administra las claves, o ya tiene
alguna, le sale aunque no pueda crear, y se lo dice. Tampoco aparece mientras alguien te suplanta.</p>
<p><img class="ui image" alt="Tus claves de API" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/my-space-admin-user-security-claves.webp')); ?>"></p>
<ol>
<li><strong>«Nombre»</strong>: para qué es, por ejemplo «Informe semanal».</li>
<li><strong>«Herramientas»</strong>: marca las que el programa necesita, y ninguna más. Solo salen las que tu tipo de usuario puede dar. Las que
   cambian datos llevan la etiqueta <strong>«Escribe»</strong>: el programa crea, edita o elimina <strong>en el acto, sin pedirte confirmación</strong>.</li>
<li><strong>«Caduca el»</strong>: es obligatoria. Los botones <strong>«30 días»</strong>, <strong>«1 año»</strong> y <strong>«50 años»</strong> la rellenan por ti.</li>
<li><strong>«Tu contraseña»</strong> o, si tienes la verificación en dos pasos activa, el <strong>«Código de tu app de doble factor o código de seguridad»</strong>:
   confirma que eres tú. Si te equivocas, el sistema lo dice y no crea nada.</li>
<li>Pulsa <strong>«Crear clave»</strong>.</li>
</ol>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="title" id="copiar-la-clave-y-conectar-el-programa"><span role="button" tabindex="0" aria-expanded="false" aria-controls="copiar-la-clave-y-conectar-el-programa-contenido"><i class="dropdown icon" aria-hidden="true"></i>Copiar la clave y conectar el programa</span></h2>
<div class="content" id="copiar-la-clave-y-conectar-el-programa-contenido">
<p>Al crearla se abre la ventana <strong>«Tu clave de API»</strong>, con tres datos:</p>
<table class="ui celled table">
<thead>
<tr>
<th>Dato</th>
<th>Para qué</th>
</tr>
</thead>
<tbody>
<tr>
<td>Clave</td>
<td>Es el secreto. Pulsa <strong>«Copiar»</strong> y guárdalo en un lugar seguro.</td>
</tr>
<tr>
<td>Dirección (POST)</td>
<td>La dirección de la plataforma que el programa tiene que llamar.</td>
</tr>
<tr>
<td>Cabecera</td>
<td>Cómo tiene que enviar la clave: <code>Authorization: Bearer</code> y, detrás, la clave.</td>
</tr>
</tbody>
</table>
<div class="ui warning message">
<div class="header">La clave se muestra una sola vez</div>
<p>Al pulsar <strong>«Ya la he guardado»</strong> no se puede volver a ver. Si la pierdes, anúlala y crea otra.</p>
</div>
<p>Para conectar el programa:</p>
<ol>
<li>Comprueba que admite servidores <strong>MCP</strong> por una dirección web, con una cabecera propia. Es lo que habla la plataforma; lo dice la
   documentación del programa, a menudo como «servidor MCP remoto».</li>
<li>En su configuración, añade un servidor nuevo y pega la <strong>Dirección (POST)</strong>.</li>
<li>Donde pida la autorización, pon la <strong>Cabecera</strong> con tu clave. Si solo pide un «token», pega la clave sola.</li>
<li>Pídele que enseñe las herramientas disponibles: salen las que marcaste. Después, en tu pestaña, la clave deja de decir <strong>«Nunca»</strong> en
   <strong>«Último uso»</strong>.</li>
</ol>
<p>Una página web abierta en un navegador no puede usar la clave: la plataforma solo la acepta de un programa.</p>
<p><strong>Si una herramienta necesita archivos</strong>, el programa recibe un enlace de un solo uso para subirlos. Te lo puede pasar a ti: se abre en el
navegador, eliges los archivos y la acción se hace en tu nombre. El enlace caduca: a los 30 minutos, si quien
administra no puso otro plazo.</p>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="title" id="ver-tus-claves-y-anularlas"><span role="button" tabindex="0" aria-expanded="false" aria-controls="ver-tus-claves-y-anularlas-contenido"><i class="dropdown icon" aria-hidden="true"></i>Ver tus claves y anularlas</span></h2>
<div class="content" id="ver-tus-claves-y-anularlas-contenido">
<p>La pestaña lista tus claves con sus herramientas, su <strong>estado</strong> (<strong>«Viva»</strong>, <strong>«Caducada»</strong> o <strong>«Revocada»</strong>), cuándo <strong>caduca</strong>, su <strong>último
uso</strong> y cuántas peticiones lleva hoy.</p>
<p><strong>«Revocar»</strong>, en una clave viva, la anula para siempre, después de confirmarlo: el programa que la use deja de tener acceso. Hazlo en cuanto
dejes de usar un programa o sospeches que alguien más tiene la clave.</p>
<div class="ui warning message">
<div class="header">Cuándo se anulan solas</div>
<p>Cambiar tu contraseña o usar <strong>«Cerrar las demás sesiones»</strong> revoca todas tus claves vivas, y los programas dejan de funcionar hasta que
crees otras. Pasa lo mismo si quien administra te cambia la contraseña o cierra todas tus sesiones. Cerrar una sola sesión, o salir, no las
revoca.</p>
</div>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['my-space-admin-user-security'])): ?>
<h2 class="title" id="si-el-programa-no-se-conecta"><span role="button" tabindex="0" aria-expanded="false" aria-controls="si-el-programa-no-se-conecta-contenido"><i class="dropdown icon" aria-hidden="true"></i>Si el programa no se conecta</span></h2>
<div class="content" id="si-el-programa-no-se-conecta-contenido">
<table class="ui celled table">
<thead>
<tr>
<th>Lo que pasa</th>
<th>Qué mirar</th>
</tr>
</thead>
<tbody>
<tr>
<td>Dice que la clave no es válida (401)</td>
<td>Que esté copiada entera y sin espacios, que siga <strong>«Viva»</strong> y que tu cuenta esté activa.</td>
</tr>
<tr>
<td>Dice que hay demasiadas peticiones (429)</td>
<td>Cada clave admite 60 llamadas por minuto y 5.000 por día. También ocurre tras muchos intentos con una clave equivocada: espera una hora.</td>
</tr>
<tr>
<td>No encuentra una herramienta</td>
<td>No se la marcaste a la clave, o tu tipo de usuario ya no puede darla. Las herramientas de una clave no se cambian: crea otra.</td>
</tr>
<tr>
<td>Dice que no tienes permiso</td>
<td>Tú tampoco puedes hacerlo en el panel.</td>
</tr>
</tbody>
</table>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['api-keys-admin-list'])): ?>
<h2 class="title" id="administrar-las-claves-de-la-plataforma"><span role="button" tabindex="0" aria-expanded="false" aria-controls="administrar-las-claves-de-la-plataforma-contenido"><i class="dropdown icon" aria-hidden="true"></i>Administrar las claves de la plataforma</span></h2>
<div class="content" id="administrar-las-claves-de-la-plataforma-contenido">
<p>Se llega por el botón de engranajes de la barra superior, <strong>«Configuración del sistema» › «Sistema» › «Claves de API»</strong>. La pantalla tiene
dos pestañas: <strong>«Claves»</strong> y <strong>«Qué puede cada tipo»</strong>. Si hay herramientas que ninguno de los que crean claves puede usar, un aviso arriba
dice cuáles y a qué tipo habría que dárselas.</p>
<p><img class="ui image" alt="Claves de API" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/api-keys-admin-list.webp')); ?>"></p>
<h3 class="ui header">Claves</h3>
<p>Es la tabla de las claves. Root ve todas; el resto ve las suyas (marcadas con <strong>«Tuya»</strong>) y las de los usuarios de rango inferior al suyo.
El buscador (<strong>«Nombre, dueño o herramienta»</strong>) encuentra las herramientas por su nombre interno (por ejemplo, <code>publications_search</code>), no por
el título que se ve en la tabla.</p>
<p>Una clave que no caduca se muestra como <strong>«Sin caducidad»</strong>, y una que nunca se usó, como <strong>«Nunca»</strong> en <strong>«Último uso»</strong>. En
<strong>«Acciones»</strong>:</p>
<ul>
<li><strong>«Actividad»</strong> abre la ventana <strong>«Actividad de la clave»</strong>: arriba, cuántas llamadas lleva en el minuto y en el día frente a su tope, y
  debajo lo que pasó con la clave, con su <strong>Fecha</strong> y <strong>Qué pasó</strong>.</li>
<li><strong>«Revocar»</strong>, solo en las claves vivas, pide confirmación: el programa que use la clave deja de tener acceso y no se puede deshacer.</li>
</ul>
<p>Aquí nunca se ve el secreto de una clave: lo vio una sola vez quien la creó.</p>
<h3 class="ui header">Qué puede cada tipo</h3>
<p>Es la política: para cada tipo de usuario, un interruptor <strong>«Puede crear claves»</strong> y una casilla por cada herramienta que ese tipo puede dar a
una clave. Una que el tipo no puede usar por sus permisos aparece apagada, con la nota <strong>«su tipo no tiene permiso para esta herramienta»</strong>.</p>
<p>La política la decide root. El administrador general la ve en solo lectura, con un aviso que lo dice, y sigue pudiendo ver la actividad de las
claves y revocarlas.</p>
<ul>
<li>Mientras no se guarde nada, la pantalla avisa con <strong>«Sin guardar: rige lo de fábrica.»</strong>: solo root crea claves, y cada tipo puede
  llevar las herramientas que le dan sus permisos.</li>
<li>En <strong>«Subidas de archivos»</strong> se elige el <strong>«Tamaño máximo de cada archivo (MB)»</strong> y la <strong>«Vida del enlace de subida (minutos)»</strong>: lo que
  pueden pesar los archivos que pide una herramienta y cuánto dura el enlace para subirlos.</li>
<li><strong>«Guardar»</strong> deja la política como la ves. Si el cambio hace que alguna clave viva pierda herramientas, la pantalla lo enseña
  (<strong>«Claves que pierden herramientas»</strong>) y hay que confirmarlo con <strong>«Guardar igualmente»</strong>. La clave sigue viva, pero ya no puede usar lo que
  se quitó.</li>
<li><strong>«Volver a lo de fábrica»</strong> borra la política guardada, con confirmación. Solo aparece si hay una guardada, y solo para root.</li>
</ul>
<p>Si la política la fija la configuración del servidor de esta instalación, la pestaña solo se puede consultar y lo dice con un aviso.</p>
</div>
<?php endif; ?>
</div>
