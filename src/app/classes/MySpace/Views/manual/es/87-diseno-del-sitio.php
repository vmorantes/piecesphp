<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/es/87-diseno-del-sitio.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Aquí se publica el diseño del sitio público que entrega el diseñador. Se comprueba entero antes de publicarlo: si algo falla, el sitio
sigue como está y la pantalla dice qué falló y cómo se arregla. Se llega por el botón de engranajes de la barra superior,
<strong>«Configuración del sistema» › «Sistema» › «Diseño del sitio»</strong>. Solo la ve el usuario principal.</p>
<p><img class="ui image" alt="Diseño del sitio" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/site-design-view.webp')); ?>"></p>
<h2 class="ui header" id="publicar-un-diseno">Publicar un diseño</h2>
<ol>
<li>En <strong>«Publicar un diseño»</strong>, pulsa <strong>«Elegir zip»</strong> y elige el archivo del diseñador. Debajo está lo máximo que puede pesar.</li>
<li>Si el diseño nuevo ya no trae alguna página del sitio y eso es lo que quieres, enciende <strong>«Quitar también las páginas que ya no vienen»</strong>.
   Apagado, un zip al que le falte una página se rechaza.</li>
<li>Pulsa <strong>«Publicar»</strong>. El zip queda <strong>«En cola»</strong> y se publica en un minuto, más o menos. La pantalla se actualiza sola.</li>
</ol>
<p>Quien mantiene el servidor puede encender además una entrada por SFTP: una carpeta para el diseñador, fuera de la web, donde deja el zip o
los archivos de su carpeta <code>site/</code> tal cual. Si la hay, la pantalla la nombra. Se recoge cuando lleva un minuto sin cambios, y el resultado
aparece en esta pantalla y en un archivo de texto dentro de la misma carpeta. Si solo
sube otra cosa, como la carpeta <code>site/</code> entera, no se recoge, y al minuto lo dicen esta pantalla y un archivo <code>_AVISO.txt</code> en su carpeta. Lo
que deje al lado de un zip o de sus páginas no se avisa. Por ahí no se pueden quitar páginas: eso se hace desde el panel.</p>
<div class="ui warning message">
<div class="header">Lleva lo publicado al repositorio del proyecto</div>
<p>El próximo despliegue pondrá el diseño que haya en el repositorio. Pulsa <strong>«Descargar»</strong> en ese aviso y entrega el zip a quien
mantiene el proyecto: baja el diseño que hay puesto ahora. Si ese no es ninguna versión del historial, el aviso lo dice y no ofrece descarga.</p>
</div>
<h2 class="ui header" id="el-historial">El historial</h2>
<p>En <strong>«Historial»</strong> está cada diseño que llegó, con su fecha, de dónde vino y quién lo subió:</p>
<table class="ui celled table">
<thead>
<tr>
<th>Estado</th>
<th>Qué significa</th>
</tr>
</thead>
<tbody>
<tr>
<td>Publicado</td>
<td>El sitio cambió. <strong>«Qué cambió»</strong> enumera los archivos.</td>
</tr>
<tr>
<td>Rechazado</td>
<td>El sitio sigue como estaba. <strong>«Qué falló y cómo se arregla»</strong> lo explica; corrígelo y vuelve a subirlo.</td>
</tr>
<tr>
<td>Sin cambios</td>
<td>Lo que llegó era igual a lo publicado.</td>
</tr>
<tr>
<td>Publicada ahora</td>
<td>Es el diseño que tiene el sitio en este momento. Si no lo lleva ninguna, el sitio cambió por otra vía: un despliegue o una importación.</td>
</tr>
</tbody>
</table>
<ul>
<li><strong>«Descargar»</strong> baja el zip de esa entrada.</li>
<li><strong>«Volver a esta versión»</strong> publica otra vez aquel diseño, con las mismas comprobaciones. Las páginas que no estaban en él se quitan, y
  el historial dice a qué versión se volvió, con su fecha. Se guardan los cinco últimos y el sitio que había antes de la primera
  publicación. Lo que pone el proyecto y no el diseñador se queda como está hoy.</li>
</ul>
<p>Cuando se publica o se rechaza un diseño, el usuario principal ve un aviso en el panel hasta que abre esta pantalla.</p>
<h2 class="ui header" id="si-no-se-publica">Si no se publica</h2>
<table class="ui celled table">
<thead>
<tr>
<th>Lo que dice la pantalla</th>
<th>Qué hacer</th>
</tr>
</thead>
<tbody>
<tr>
<td>La tarea del servidor no está corriendo</td>
<td>Copia la línea que aparece y pide a quien mantiene el servidor que la añada al programador de tareas. Si ya está, dale la orden de debajo: dice por qué no publica. Es normal verlo recién encendido.</td>
</tr>
<tr>
<td>La carpeta del diseñador no vale</td>
<td>Pasa el texto a quien mantiene el servidor. Lo que subas desde el panel se publica igual.</td>
</tr>
<tr>
<td>Lo que avisó la tarea en su última pasada</td>
<td>Pasa el texto a quien mantiene el servidor: hay algo que la tarea no pudo hacer. Desaparece solo cuando se arregla.</td>
</tr>
<tr>
<td>El panel no puede recibir diseños</td>
<td>Pasa el texto que aparece debajo a quien mantiene el servidor: dice qué falta.</td>
</tr>
<tr>
<td>Este paquete es de otro sitio</td>
<td>Se subió el zip de otro proyecto. Si de verdad es el diseño de este, pide al diseñador que devuelva solo la carpeta <code>site/</code> (y <code>DESIGN.md</code>).</td>
</tr>
<tr>
<td>Aún no hay un sitio público activo</td>
<td>El primer sitio lo monta quien mantiene el proyecto, desde la terminal.</td>
</tr>
</tbody>
</table>
