<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/es/44-suscriptores.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Aquí quedan todas las personas que escriben por el formulario de contacto o se suscriben. Quien no aceptó comunicaciones sale con «No»: no le envíes boletines.</p>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['newsletter-admin-list'])): ?>
<h2 class="ui header" id="el-listado-de-contactos">El listado de contactos</h2>
<p>Cómo se llega: <strong>«Contactos»</strong>, en el menú lateral.</p>
<p><img class="ui image" alt="El listado de contactos" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/newsletter-admin-list.webp')); ?>"></p>
<p>La tabla muestra: <strong>#</strong>, <strong>Nombre</strong>, <strong>Email</strong>, <strong>Acepta comunicaciones</strong> y <strong>Acciones</strong>. En cada fila puedes <strong>«Editar»</strong> o <strong>«Eliminar»</strong>.</p>
<p>Arriba están <strong>«Agregar contacto»</strong> y <strong>«Exportar listado actual»</strong>.</p>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['newsletter-admin-forms-add', 'newsletter-admin-forms-edit'])): ?>
<h2 class="ui header" id="agregar-y-editar-un-contacto">Agregar y editar un contacto</h2>
<p>Cómo se llega: pulsa <strong>«Agregar contacto»</strong>, o <strong>«Editar»</strong> en la fila de un contacto.</p>
<p><img class="ui image" alt="Agregar y editar un contacto" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/newsletter-admin-forms-add.webp')); ?>"></p>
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
<td>Nombre</td>
<td>Sí</td>
<td>El nombre del contacto.</td>
</tr>
<tr>
<td>Email</td>
<td>Sí</td>
<td>Su correo electrónico.</td>
</tr>
<tr>
<td>Acepta comunicaciones</td>
<td>No</td>
<td>Márcalo si la persona acepta recibir comunicaciones.</td>
</tr>
</tbody>
</table>
<p>Al editar, debajo está el <strong>«Historial del consentimiento»</strong>: una línea por cada cambio, el más reciente primero, con su fecha, <strong>«Sí»</strong> o <strong>«No»</strong> y de dónde vino (<strong>«Formulario de contacto»</strong>, <strong>«Panel»</strong> o <strong>«Suscripción»</strong>). Guarda los últimos 20 cambios. Un contacto anterior a este historial empieza vacío, con «Todavía no hay cambios registrados.», y se llena con su próximo cambio.</p>
<p>Si alguien que ya aceptó vuelve a escribir sin marcar la casilla, sigue en «Sí»: dejarla vacía no es pedir la baja. Para dar de baja a una persona, edita su contacto y quita la marca. Si das de baja a alguien aquí, solo se puede volver a apuntar desde aquí: ni el formulario de contacto ni la suscripción lo cambian. Si la persona te lo pide, edita su contacto y pon la marca. Lo mismo pasa con un contacto en «No» que no tenga cambios en su historial: es de antes de que se guardara.</p>
<p>Botones: <strong>«Guardar»</strong> y, al editar, <strong>«Eliminar»</strong>.</p>
<?php endif; ?>
