<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/es/84-configuracion-sistema.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Opciones de seguridad, respaldos, permisos y claves de API. Se llega por el botón de engranajes de la barra superior,
<strong>«Configuración del sistema» › «Sistema»</strong>, y la pantalla por su nombre.</p>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-system-security'])): ?>
<h2 class="ui header" id="seguridad">Seguridad</h2>
<p>Entra por <strong>«Seguridad»</strong>. Reúne las opciones de seguridad de la plataforma. Al final, <strong>«Cancelar»</strong> o
<strong>«Guardar»</strong>.</p>
<p><img class="ui image" alt="Seguridad" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-system-security.webp')); ?>"></p>
<table class="ui celled table">
<thead>
<tr>
<th>Campo</th>
<th>Obligatorio</th>
<th>Para qué</th>
</tr>
</thead>
<tbody>
<tr>
<td>Usar IP del usuario para encriptar el token de sesión</td>
<td>No</td>
<td>La sesión queda atada a la dirección IP desde la que se inició. Si la IP del usuario cambia (por ejemplo, al pasar del wifi a los datos móviles), tendrá que volver a iniciar sesión.</td>
</tr>
<tr>
<td>Ocultar en el panel el aviso de app_key de relleno</td>
<td>No</td>
<td>El aviso aparece cuando la llave que cifra los datos (app_key) sigue siendo la de ejemplo que trae la instalación. Ocúltalo solo si sabes por qué se mantiene así.</td>
</tr>
<tr>
<td>Días sin actividad que cierran la sesión</td>
<td>Sí</td>
<td>Cuántos días sin actividad cierran la sesión. Con 0 no caduca por inactividad.</td>
</tr>
<tr>
<td>Días desde que se abrió que la cierran (tope)</td>
<td>Sí</td>
<td>Cuántos días, contados desde que se abrió, cierran la sesión. Con 0 no hay tope.</td>
</tr>
</tbody>
</table>
<h3 class="ui header">Proxies de confianza</h3>
<p>Solo la ve root. Hace falta si la plataforma está detrás de un intermediario (un proxy, un balanceador o una red de
distribución como Cloudflare): sin ella, todas las visitas llegan con la IP de ese intermediario, y los frenos del
acceso frenarían a todos a la vez. Con la lista vacía, la plataforma usa la IP de la conexión, como siempre.</p>
<p>La sección enseña qué ve la plataforma ahora: <strong>«IP de la conexión (REMOTE_ADDR)»</strong>, lo que traen las cabeceras
<code>X-Forwarded-For</code> y <code>X-Real-IP</code> («(no llega)» si no vienen) y la <strong>«IP del visitante que usa la plataforma»</strong>. Si la
conexión llega desde una dirección privada o local con <code>X-Forwarded-For</code> y la lista está vacía, un aviso lo dice encima:
hay un intermediario y la plataforma todavía no lo conoce.</p>
<p>Cómo obtener la lista:</p>
<ul>
<li><strong>El intermediario está en la misma máquina</strong> (por ejemplo, un nginx delante de Apache, como suele montar HestiaCP): entra al panel y
  mira la «IP de la conexión»; si es la del servidor o <code>127.0.0.1</code>/<code>::1</code> y <code>X-Forwarded-For</code> trae otra, pulsa
  <strong>«Añadir esta IP a la lista»</strong> y después <strong>«Guardar»</strong>. El botón solo se activa si la petición llega con
  <code>X-Forwarded-For</code>; si la IP de la conexión es pública, pide confirmación, porque podría ser la tuya y no la del
  intermediario.</li>
<li><strong>Una red de distribución (CDN)</strong>: sus rangos de IP los publica el proveedor (Cloudflare, en <code>cloudflare.com/ips</code>).
  Copia cada rango en una línea.</li>
<li><strong>Un balanceador o un proxy de tu proveedor</strong>: pídele sus IP o rangos.</li>
</ul>
<p>Una IP o un rango CIDR por línea. No se admite un rango que abarque todas las direcciones (<code>0.0.0.0/0</code>, <code>::/0</code>): así
cualquiera podría inventar su IP. Con «Usar IP del usuario para encriptar el token de sesión» activa, cambiar la lista
cierra una vez la sesión de quien entra por los proxies que añadas o quites. Para vaciar la lista, borra todas las líneas
y guarda.</p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-system-backups'])): ?>
<h2 class="ui header" id="respaldos">Respaldos</h2>
<p>Entra por <strong>«Respaldos»</strong>. Define cada cuánto se respalda la base de datos, cuántos respaldos se guardan y qué tablas
salen sin sus filas. Al final, <strong>«Cancelar»</strong> o <strong>«Guardar»</strong>.</p>
<p><img class="ui image" alt="Respaldos" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-system-backups.webp')); ?>"></p>
<p>La pantalla calcula, con la política guardada, cuántos respaldos se conservarían y cuántos se borrarían. Los archivos
que no escribió el sistema no se tocan nunca.</p>
<table class="ui celled table">
<thead>
<tr>
<th>Campo</th>
<th>Obligatorio</th>
<th>Para qué</th>
</tr>
</thead>
<tbody>
<tr>
<td>Respaldar la base de datos automáticamente</td>
<td>No</td>
<td>Apagado, no se hace ningún respaldo nuevo y tampoco se borra ninguno.</td>
</tr>
<tr>
<td>Cada cuántos minutos</td>
<td>Sí</td>
<td>El respaldo sale cuando el último ya tiene esta edad; 1440 es un día (de 60 a 10080).</td>
</tr>
<tr>
<td>Guardar los últimos</td>
<td>Sí</td>
<td>Los más recientes, siempre (de 1 a 1000).</td>
</tr>
<tr>
<td>Borrar los respaldos que sobran</td>
<td>No</td>
<td>Solo se borra tras un respaldo correcto, y solo lo que escribió el sistema. Apagado, se guardan todos.</td>
</tr>
<tr>
<td>Un respaldo al día, durante</td>
<td>Sí</td>
<td>Días con respaldo que se conservan; 0 apaga este nivel.</td>
</tr>
<tr>
<td>Uno a la semana, durante</td>
<td>Sí</td>
<td>Semanas con respaldo que se conservan; 0 apaga este nivel.</td>
</tr>
<tr>
<td>Uno al mes, durante</td>
<td>Sí</td>
<td>Meses con respaldo que se conservan; 0 apaga este nivel.</td>
</tr>
<tr>
<td>Tablas que salen sin sus filas</td>
<td>No</td>
<td>Una casilla por tabla.</td>
</tr>
</tbody>
</table>
<div class="ui warning message">
<div class="header">Tablas sin sus filas</div>
<p>La tabla se guarda con su estructura, pero vacía: al restaurar, sus datos NO vuelven. Sirve para no sacar datos
sensibles del servidor.</p>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-system-routes'])): ?>
<h2 class="ui header" id="rutas-y-permisos">Rutas y permisos</h2>
<p>Entra por <strong>«Rutas y permisos»</strong>. Es una tabla de consulta: qué rutas existen y qué tipos de usuario pueden usar cada
una. Tiene las columnas <strong>Nombre</strong>, <strong>Ruta</strong>, <strong>Controlador</strong> y <strong>Roles con acceso</strong>.</p>
<p><img class="ui image" alt="Rutas y permisos" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-system-routes.webp')); ?>"></p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['api-keys-admin-list'])): ?>
<h2 class="ui header" id="claves-de-api">Claves de API</h2>
<p>Entra por <strong>«Claves de API»</strong>. Una clave de API deja que un programa externo use, en nombre de una persona, las
herramientas de la plataforma que esa persona le haya concedido; nunca puede más de lo que esa persona puede hacer en el
panel. Aquí ves las claves que existen y quién puede crearlas y con qué herramientas, que lo decide root. La pantalla tiene dos
pestañas: <strong>«Claves»</strong> y <strong>«Qué puede cada tipo»</strong>.</p>
<p><img class="ui image" alt="Claves de API" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/api-keys-admin-list.webp')); ?>"></p>
<h3 class="ui header">Claves</h3>
<p>Es la tabla de las claves. Root ve todas; el resto de usuarios ve las suyas (marcadas con <strong>«Tuya»</strong>) y las de los
usuarios de rango inferior al suyo. El buscador (<strong>«Nombre, dueño o herramienta»</strong>) encuentra las herramientas por su nombre interno (por ejemplo,
<code>publications_search</code>), no por el título que se ve en la tabla. Las columnas son <strong>N.º y
nombre</strong>, <strong>Dueño</strong>, <strong>Herramientas</strong>, <strong>Estado</strong>, <strong>Caducidad</strong>, <strong>Último uso</strong>, <strong>Creada</strong> y <strong>Acciones</strong>.</p>
<p>El <strong>estado</strong> de una clave es <strong>«Viva»</strong>, <strong>«Caducada»</strong> o <strong>«Revocada»</strong>. Una clave que no caduca se muestra como
<strong>«Sin caducidad»</strong>, y una que nunca se usó, como <strong>«Nunca»</strong> en <strong>«Último uso»</strong>.</p>
<p>En <strong>«Acciones»</strong>:</p>
<ul>
<li><strong>«Actividad»</strong> abre la ventana <strong>«Actividad de la clave»</strong>: arriba, cuántas llamadas lleva en el minuto y en el día
  frente a su tope, y debajo la lista de lo que pasó con la clave, con su <strong>Fecha</strong> y <strong>Qué pasó</strong>. Si no hay nada
  anotado, dice <strong>«Esta clave no tiene actividad anotada.»</strong>. <strong>«Cerrar»</strong> vuelve a la tabla.</li>
<li><strong>«Revocar»</strong> (solo en las claves vivas) pide confirmación: el programa que use la clave deja de tener acceso y no se
  puede deshacer.</li>
</ul>
<div class="ui info message">
<div class="header">La clave solo se ve entera al crearla</div>
<p>Aquí nunca se muestra el secreto de una clave, solo su nombre y su dueño. Quien la creó la vio una sola vez, en el
momento de crearla.</p>
</div>
<h3 class="ui header">Qué puede cada tipo</h3>
<p>Es la política: para cada tipo de usuario, un interruptor <strong>«Puede crear claves»</strong> y una casilla por cada herramienta que
ese tipo puede concederle a una clave. Una herramienta que el tipo no puede usar por sus permisos aparece apagada, con la
nota <strong>«su tipo no tiene permiso para esta herramienta»</strong>.</p>
<p>La política la decide root. El administrador general la ve en solo lectura, con un aviso que lo dice, y sigue pudiendo ver la
actividad de las claves y revocarlas.</p>
<ul>
<li>Mientras no se guarde nada, la pantalla avisa con <strong>«Sin guardar: rige lo de fábrica.»</strong>: solo root crea claves,
  y cada tipo puede llevar las herramientas que le dan sus permisos. Lo marcado es lo que concede hoy la fábrica.</li>
<li><strong>«Guardar»</strong> deja la política como la ves. Antes de guardar, si el cambio hace que alguna clave viva pierda
  herramientas, la pantalla lo enseña (<strong>«Claves que pierden herramientas»</strong>) y hay que confirmarlo con
  <strong>«Guardar igualmente»</strong>. Endurecer la política apaga lo ya emitido sin revocarlo: la clave sigue ahí, pero ya no puede
  usar lo que se quitó.</li>
<li><strong>«Volver a lo de fábrica»</strong> borra la política guardada, con confirmación, y cada tipo vuelve a poder lo que le dan sus
  permisos. Solo aparece si hay una política guardada, y solo para root.</li>
</ul>
<p>Si la política la fija la configuración del servidor de esta instalación, la pestaña solo se puede consultar y lo dice
con un aviso.</p>
<p>Cada persona crea sus propias claves desde <strong>«Seguridad»</strong> de su cuenta; está explicado en el capítulo <strong>Tu perfil</strong>.</p>
<?php endif; ?>
