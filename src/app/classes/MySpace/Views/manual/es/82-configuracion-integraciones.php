<?php
//Generado por bin/manual: se edita el .md (src/app/manual/framework/es/82-configuracion-integraciones.md).
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
?>
<p>Aquí conectas la plataforma con servicios de fuera. Se llega por el botón de engranajes de la barra superior, <strong>«Configuración del sistema»</strong>: Inteligencia
artificial, Servidor de correo, OsTicket y Llaves de Mapas están en el grupo <strong>«Sistema»</strong>, y Scripts, en <strong>«SEO y
Scripts»</strong>. Todas terminan con <strong>«Cancelar»</strong> y <strong>«Guardar»</strong>.</p>
<div class="ui styled fluid accordion" data-section-accordion>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-integrations-ai'])): ?>
<h2 class="active title" id="inteligencia-artificial"><span role="button" tabindex="0" aria-expanded="true" aria-controls="inteligencia-artificial-contenido"><i class="dropdown icon" aria-hidden="true"></i>Inteligencia artificial</span></h2>
<div class="active content" id="inteligencia-artificial-contenido">
<p>Entra por <strong>«Inteligencia artificial»</strong>. Es el centro de mando de toda la inteligencia artificial de la plataforma: aquí
la enciendes o la apagas, guardas tus proveedores con sus claves, y decides, función por función, con qué proveedor y
modelo trabaja, quién la usa y cuánto puede gastar.</p>
<p><img class="ui image" alt="Inteligencia artificial" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-integrations-ai.webp')); ?>"></p>
<p>La pantalla tiene cuatro pestañas: <strong>General</strong>, <strong>Proveedores</strong>, <strong>Funciones</strong> y <strong>Registro</strong>. Un solo <strong>«Guardar»</strong>,
debajo, guarda lo de las tres primeras; la cuota de tokens de <strong>General</strong> tiene el suyo, y <strong>Registro</strong> solo se consulta. Si algo no es válido en otra pestaña, la pantalla salta a
ella y lo señala.</p>
<p><strong>General</strong></p>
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
<td>IA activada</td>
<td>No</td>
<td>El interruptor general. Apagado, ninguna función de inteligencia artificial llama a un proveedor.</td>
</tr>
</tbody>
</table>
<p><strong>Proveedores</strong>, la segunda pestaña: cada proveedor de inteligencia artificial que uses, con su sobrenombre y su clave. Cada función elige
el suyo más abajo. Puedes tener varios del mismo proveedor (por ejemplo, dos de OpenAI con claves para fines distintos).</p>
<ul>
<li>Si la plataforma ya usaba <strong>OpenAI</strong>, <strong>Mistral</strong> o <strong>Groq</strong>, aparecen aquí como proveedores normales, con su clave y su
  modelo de siempre. Se editan y se quitan como cualquier otro. Hasta que guardes esta pantalla por primera vez, todo
  funciona exactamente como antes; al guardar, quedan guardados como el resto.</li>
<li><strong>«+ Añadir proveedor»</strong> añade uno nuevo. Sin ninguno, la sección dice «Todavía no hay proveedores guardados».</li>
</ul>
<p>Cada proveedor tiene estos campos:</p>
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
<td>Tipo</td>
<td>Sí</td>
<td>El proveedor: OpenAI, Mistral, Groq, DeepSeek, xAI, OpenRouter o <strong>Personalizado</strong> (cualquier otro que hable el formato de OpenAI).</td>
</tr>
<tr>
<td>Sobrenombre</td>
<td>Sí</td>
<td>Cómo lo reconoces en las funciones, por ejemplo «OpenAI principal». No se puede repetir.</td>
</tr>
<tr>
<td>Origen de la clave</td>
<td>No</td>
<td><strong>«Escribirla aquí»</strong> (por omisión) o <strong>«Del archivo de claves»</strong>, si la clave está guardada en el servidor, en la carpeta de llaves.</td>
</tr>
<tr>
<td>Clave</td>
<td>No</td>
<td>Con «Escribirla aquí»: la clave de acceso. <strong>Una vez guardada no se vuelve a enseñar</strong>: el campo dice «Guardada» con sus cuatro últimos caracteres. Vacío al guardar, conserva la que había; <strong>«Quitar la guardada»</strong> la borra. Si cambias el tipo, la dirección base o la cabecera, hay que volver a escribirla.</td>
</tr>
<tr>
<td>Nombre en el archivo</td>
<td>Sí, con «Del archivo de claves»</td>
<td>El nombre exacto del archivo de la clave: el del tipo (<code>openai</code>, <code>mistral</code> o <code>groq</code>, solo en esos tres tipos) o <code>ai-&lt;tipo&gt;-…</code>, por ejemplo <code>ai-openai-marketing</code> o <code>ai-custom-local</code>. «Probar» con una clave del archivo pide guardar antes el proveedor. Al lado dice <strong>«Está en el archivo»</strong> o <strong>«No está en el archivo»</strong>, sin enseñar la clave.</td>
</tr>
<tr>
<td>Dirección base</td>
<td>Sí, en Personalizado</td>
<td>La dirección del servicio: <code>https://</code>, o <code>http://localhost</code> o <code>http://127.0.0.1</code> para un modelo instalado en tu propio equipo.</td>
</tr>
<tr>
<td>Cabecera de la clave</td>
<td>No, en Personalizado</td>
<td>Si el proveedor pide la clave en otra cabecera. Vacía, se manda como <code>Authorization: Bearer</code>.</td>
</tr>
<tr>
<td>Cuota (tokens)</td>
<td>No</td>
<td>Cuánto puede gastar ese proveedor en cada periodo, <strong>sumando todas las funciones que lo usan</strong>. <strong>0 = sin límite.</strong></td>
</tr>
<tr>
<td>Periodo</td>
<td>No</td>
<td>Como en las funciones: Acumulado, Mensual, Cada N días o Cada N meses.</td>
</tr>
<tr>
<td>Modelo para probar</td>
<td>No</td>
<td>El modelo con el que lo prueba «Probar». Se elige de la lista, como el de las funciones.</td>
</tr>
<tr>
<td>Precios</td>
<td>No</td>
<td>Solo en un proveedor guardado: lo que cuesta cada modelo, en <strong>dólares por millón de tokens</strong> de <strong>entrada</strong> y de <strong>salida</strong>, como lo publica el proveedor. Sirven para estimar el coste en <strong>Registro</strong>; <strong>no limitan nada</strong>. <strong>«+ Añadir precio»</strong> añade otro modelo.</td>
</tr>
</tbody>
</table>
<p><strong>La lista de modelos</strong> es la que da el propio proveedor. <strong>«Actualizar modelos»</strong> se la pide con su clave y la recuerda;
al lado dice de dónde sale: «Lista del proveedor, actualizada el…» o, si todavía no se ha pedido o no se pudo, «Lista de
respaldo», con la fecha de la documentación de la que sale. Si el modelo que buscas no está, elige <strong>«Otro…»</strong> y
escríbelo. Un proveedor recién añadido solo ofrece «Otro…» hasta que lo guardas.</p>
<p>Debajo de cada uno, su <strong>consumo de este periodo</strong>. <strong>«Probar»</strong> comprueba la clave y el modelo con una llamada mínima,
sin guardar nada ni gastar cuota, y dice al lado si funciona o por qué no (la clave rechazada, un modelo que no existe,
sin conexión). <strong>«Quitar»</strong> lo retira al guardar; si una función lo está usando, no deja guardar y te dice cuál:
elige antes otro proveedor para esa función.</p>
<p><strong>Funciones</strong>, la tercera pestaña: una sección por cada función de inteligencia artificial que tenga la plataforma (por ejemplo, «Traducción
con IA»), con estos campos:</p>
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
<td>Activada</td>
<td>No</td>
<td>Enciende o apaga esa función.</td>
</tr>
<tr>
<td>Quién la usa</td>
<td>No</td>
<td>Qué tipos de usuario pueden usarla. El usuario principal (Root) siempre puede.</td>
</tr>
<tr>
<td>Proveedor</td>
<td>No</td>
<td>Cuál de tus proveedores usa la función. <strong>Sin proveedor, la función no está disponible.</strong></td>
</tr>
<tr>
<td>Modelo</td>
<td>Sí, si eliges proveedor</td>
<td>El modelo de ese proveedor que usa la función, de su lista o con «Otro…».</td>
</tr>
<tr>
<td>Cuota (tokens)</td>
<td>No</td>
<td>Cuánto puede gastar la función en cada periodo. <strong>0 = sin límite.</strong> Al llegar a la cuota, la función deja de llamar al proveedor y avisa de que se alcanzó, hasta el periodo siguiente o hasta que reinicies el contador.</td>
</tr>
<tr>
<td>Periodo</td>
<td>No</td>
<td>Cada cuánto vuelve a contar la cuota: <strong>Acumulado</strong> (no vuelve a contar), <strong>Mensual</strong>, <strong>Cada N días</strong> o <strong>Cada N meses</strong>. Con los dos últimos aparece el campo <strong>«N»</strong>.</td>
</tr>
</tbody>
</table>
<p>Debajo, la línea <strong>«Consumo de este periodo»</strong> dice lo gastado (y la cuota, si la hay) y desde cuándo. El botón
<strong>«Reiniciar el contador»</strong> pide confirmación y hace que la cuota vuelva a contar desde cero; lo gastado hasta entonces se
conserva para los informes.</p>
<p>Si la plataforma no consigue apuntar lo que gastó la IA (la base de datos no deja escribir en ese momento), la función
sigue funcionando, pero esas peticiones no cuentan para la cuota. root lo ve en <strong>«Avisos del sistema»</strong>, con cuántas
veces pasó y la hora de la última, durante 7 días.</p>
<p><strong>«Voz a texto»</strong> pasa una grabación a texto, para las funciones que la necesiten. <strong>Viene apagada</strong>, y como las demás necesita su proveedor y su modelo (Groq u OpenAI saben pasar voz a texto).</p>
<p><strong>«Asistente del panel»</strong> es la función del asistente de chat del panel: responde preguntas sobre la plataforma (dónde se
hace algo, lo que tienes pendiente) usando solo lo que quien pregunta puede ver. <strong>Viene apagada</strong>, con una cuota de 200.000 tokens
al mes: enciéndela y elige quién la usa antes de que nadie la vea. Elige también su <strong>proveedor</strong> y su <strong>modelo</strong> (uno que
admita herramientas) y la <strong>«Posición de la ventana»</strong>: <strong>«Derecha»</strong> (por omisión), <strong>«Izquierda»</strong>, <strong>«Flotante abajo a la
derecha»</strong> o <strong>«Flotante abajo a la izquierda»</strong>; en el móvil ocupa siempre la pantalla entera. <strong>«Olvidar la conversación tras»</strong>: los minutos
sin usar el chat tras los que cada navegador borra la conversación guardada (60 por omisión; de 5 a 1.440). Quien puede usarla ve el botón
del asistente junto a la campana (ver «Tu cuenta», «El asistente»).</p>
<p><strong>Registro</strong>, la cuarta pestaña: lo que ha gastado la inteligencia artificial, para consultarlo.</p>
<ul>
<li><strong>«Agrupar por»</strong>: <strong>Función</strong>, <strong>Proveedor</strong> o <strong>Modelo</strong>. <strong>«Desde»</strong>: los últimos 3, 6 o 12 meses, o <strong>Todo</strong>.</li>
<li>Cada fila dice el <strong>periodo</strong>, las <strong>llamadas</strong>, los <strong>tokens de entrada</strong>, <strong>de salida</strong> y el <strong>total</strong>, y el <strong>coste
  aproximado en dólares</strong>. Debajo, la fila de <strong>Total</strong>.</li>
<li>El coste sale de los <strong>precios</strong> que pongas a cada modelo en <strong>Proveedores</strong>, o del que da el propio proveedor si lo
  devuelve (OpenRouter lo hace). Sin precio, sale <strong>«—»</strong>; si solo una parte tiene precio, esa fila y el total dicen <strong>«parcial»</strong>.</li>
<li><strong>Es una estimación</strong>: lo que cobra el proveedor puede ser otra cosa.</li>
<li>Las funciones con periodo <strong>acumulado</strong> tienen una sola fila, que no se parte por meses.</li>
</ul>
<p><strong>Cuota de tokens</strong>, en <strong>General</strong>, con su propio <strong>«Guardar»</strong>: el <strong>«Límite de tokens de IA»</strong> (obligatorio)
solo sirve para el informe de consumo y <strong>no limita nada</strong>. La cuota que limita es la de cada función.</p>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-integrations-mail'])): ?>
<h2 class="title" id="servidor-de-correo"><span role="button" tabindex="0" aria-expanded="false" aria-controls="servidor-de-correo-contenido"><i class="dropdown icon" aria-hidden="true"></i>Servidor de correo</span></h2>
<div class="content" id="servidor-de-correo-contenido">
<p>Entra por <strong>«Servidor de correo»</strong>. Define desde dónde y cómo sale el correo de la plataforma. Tiene dos pestañas:
<strong>Configuración</strong> y <strong>Pruebas</strong>. <strong>«Mostrar contraseña»</strong> deja ver la contraseña que escribes.</p>
<p><img class="ui image" alt="Servidor de correo" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-integrations-mail.webp')); ?>"></p>
<div class="ui warning message">
<div class="header">Lo que decide si el correo sale</div>
<p>Lo que decide si el correo sale es «Entrega del correo». Retenido, ninguno sale al exterior: todos van al servidor
de pruebas.</p>
</div>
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
<td>Host</td>
<td>Sí</td>
<td>El servidor de correo.</td>
</tr>
<tr>
<td>Protocolo</td>
<td>Sí</td>
<td>El cifrado de la conexión, elegido en una lista: <strong>STARTTLS</strong> (lo habitual con el puerto 587), <strong>SSL/TLS</strong> (puerto 465) o <strong>Ninguno</strong>. Si ves «(valor actual, no válido)», elige uno de los tres antes de guardar.</td>
</tr>
<tr>
<td>Auto TLS</td>
<td>No</td>
<td>Casilla para activar el cifrado automático.</td>
</tr>
<tr>
<td>Puerto</td>
<td>Sí</td>
<td>El puerto del servidor.</td>
</tr>
<tr>
<td>Correo electrónico</td>
<td>No</td>
<td>La cuenta con la que se envía.</td>
</tr>
<tr>
<td>Contraseña</td>
<td>No</td>
<td>La contraseña de esa cuenta.</td>
</tr>
<tr>
<td>Autenticar</td>
<td>No</td>
<td>Casilla para indicar que el servidor pide autenticación.</td>
</tr>
<tr>
<td>Entrega del correo</td>
<td>Sí</td>
<td>Decide si el correo sale al exterior o se retiene.</td>
</tr>
<tr>
<td>Servidor de pruebas</td>
<td>Sí</td>
<td>Adónde van los correos cuando están retenidos.</td>
</tr>
<tr>
<td>Puerto de pruebas</td>
<td>Sí</td>
<td>El puerto del servidor de pruebas.</td>
</tr>
<tr>
<td>Nombre del remitente</td>
<td>No</td>
<td>El nombre con el que se envían los correos.</td>
</tr>
<tr>
<td>Destinatario del correo de prueba</td>
<td>No</td>
<td>A quién se envía el correo de prueba.</td>
</tr>
</tbody>
</table>
<p>Para ver lo que se envió, mira la pestaña <strong>Correos enviados</strong> de <strong>Registros</strong>.</p>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-integrations-osticket'])): ?>
<h2 class="title" id="osticket"><span role="button" tabindex="0" aria-expanded="false" aria-controls="osticket-contenido"><i class="dropdown icon" aria-hidden="true"></i>OsTicket</span></h2>
<div class="content" id="osticket-contenido">
<p>Entra por <strong>«OsTicket»</strong>. Guarda la conexión con el sistema de soporte osTicket.</p>
<p><img class="ui image" alt="OsTicket" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-integrations-osticket.webp')); ?>"></p>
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
<td>URL</td>
<td>No</td>
<td>La dirección del sistema de soporte.</td>
</tr>
<tr>
<td>Key</td>
<td>No</td>
<td>La clave de acceso a ese sistema.</td>
</tr>
</tbody>
</table>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['configurations-integrations-scripts'])): ?>
<h2 class="title" id="scripts"><span role="button" tabindex="0" aria-expanded="false" aria-controls="scripts-contenido"><i class="dropdown icon" aria-hidden="true"></i>Scripts</span></h2>
<div class="content" id="scripts-contenido">
<p>Entra por <strong>«Scripts»</strong>. Aquí insertas código propio en el sitio público, en el panel o en ambos: analítica, píxeles de
anuncios, chats y similares. <strong>«Añadir script»</strong> agrega uno nuevo a la lista.</p>
<p><img class="ui image" alt="Scripts" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/configurations-integrations-scripts.webp')); ?>"></p>
<div class="ui warning message">
<div class="header">Pega solo código en el que confíes</div>
<p>Lo que escribas aquí se ejecuta tal cual en el navegador de cada visitante o usuario. Un error puede romper la
página o exponer datos; prueba primero con el script desactivado.</p>
</div>
</div>
<?php endif; ?>
<?php if (\MySpace\Controllers\MySpaceController::manualSectionVisible(['helpers-system-generic-content-admin-forms-mapbox-keys'])): ?>
<h2 class="title" id="llaves-de-mapas"><span role="button" tabindex="0" aria-expanded="false" aria-controls="llaves-de-mapas-contenido"><i class="dropdown icon" aria-hidden="true"></i>Llaves de Mapas</span></h2>
<div class="content" id="llaves-de-mapas-contenido">
<p>Entra por <strong>«Llaves de Mapas»</strong>. Guarda las llaves de acceso del servicio de mapas de la plataforma.</p>
<p><img class="ui image" alt="Llaves de Mapas" src="<?= escape_html(\MySpace\MySpaceRoutes::staticRoute('manual/es/helpers-system-generic-content-admin-forms-mapbox-keys.webp')); ?>"></p>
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
<td>Llave local</td>
<td>Sí</td>
<td>La llave del servicio de mapas para la instalación local.</td>
</tr>
<tr>
<td>Llave producción</td>
<td>Sí</td>
<td>La llave del servicio de mapas para el sitio en producción.</td>
</tr>
<tr>
<td>Longitud</td>
<td>Sí</td>
<td>Posición inicial del mapa.</td>
</tr>
<tr>
<td>Latitud</td>
<td>Sí</td>
<td>Posición inicial del mapa.</td>
</tr>
<tr>
<td>Acercamiento</td>
<td>Sí</td>
<td>Nivel de acercamiento inicial del mapa.</td>
</tr>
</tbody>
</table>
</div>
<?php endif; ?>
</div>
