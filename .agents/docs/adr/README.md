# Decisiones de arquitectura (ADR)

Un ADR registra **por qué** se decidió algo, qué se descartó y a cambio de qué. No describe
cómo funciona el código: eso se lee del código.

> `git log` te dice qué cambió. Jamás te dice qué descartaste, ni por qué.

Viven aquí, con la documentación de agentes, y no en `source-docs/`, a propósito: quien más
los consulta es un agente que necesita saber qué no rediscutir.

## Regla dura: los ADR son inmutables

**La inmutabilidad empieza cuando el ADR se commitea.** Antes es un borrador y se edita
libremente. Publicado, no se toca.

Si la decisión cambia, se escribe uno nuevo: el nuevo lleva `Reemplaza: NNNN`; del viejo
**solo** se toca la línea de estado, que pasa a `Reemplazado por NNNN`.

## Cuándo escribir uno

Cuando hay una **elección real entre alternativas** con consecuencias que duran. No cuando
hay código nuevo. Se escribe **antes** de implementar.

## Cambios estructurales: dos secciones obligatorias

Un cambio es **estructural** si cambia **dónde vive** algo, un **contrato** entre partes
(rutas, esquema, API pública, formato compartido), **cómo se trabaja**, o **configuración de
alcance global** (`.gitignore`, `.gitattributes`, base de datos, build, despliegue).

Entonces el ADR lleva **En cristiano** (cuatro frases sin jerga) y **Reversión** (paso a
paso, en orden inverso, en términos de estado y no de hashes; si es parcial o destructiva,
se dice).

## Decisiones anteriores a este índice

Del 2026-08-19 al 2026-09-14 las decisiones se registraron en `.agents/context/`: las
entradas T de `18-siguientes-ventanas.md`, las leyes de `19-leyes.md` y el contrato
`20-contrato-de-trabajo.md` («DECIDIDO por el PROPIETARIO», «DECISIÓN DE ARQUITECTO»).
**Siguen vigentes.** No se reescriben en bloque: cuando una tarea toque una de ellas, se
escribe su ADR **retrospectivo** citando la entrada original, y la entrada queda como
procedencia.

## Convención

`NNNN-titulo-en-kebab-case.md`, correlativos, sin reutilizar números. Estados:
`Propuesta` · `Aceptada` · `Aceptada (sin implementar)` · `Reemplazada por NNNN` ·
`Descartada`. Plantilla: `.agents/skills/arquitecto-coder/plantillas/adr-plantilla.md`.

## Índice

| # | Decisión | Estructural | Estado |
| --- | --- | --- | --- |
| [0001](0001-tres-roles-con-canal-directo.md) | Tres roles con canal directo, sobre el registro existente | sí | Aceptada |
| [0002](0002-donde-viven-estado-mapa-e-historia.md) | Dónde viven el estado, el mapa a la MAJOR y la historia | sí | Aceptada; en parte reemplazada por 0006 |
| [0003](0003-salvaguardas-forzadas-por-maquina.md) | Salvaguardas forzadas por máquina, adaptadas a PiecesPHP | sí | Aceptada |
| [0004](0004-subagentes-generados-desde-personas.md) | Subagentes generados desde personas, con modelo por coste del error | sí | Aceptada (su lista, enmendada por el 0100) |
| [0005](0005-el-coder-commitea-sin-permiso-commit-a-commit.md) | Excepción de este repositorio: el coder commitea sin pedir permiso commit a commit | sí | Aceptada |
| [0006](0006-una-razon-de-ser-por-carpeta.md) | Una razón de ser por carpeta, y fuera el build de la documentación de la API | sí | Aceptada |
| [0007](0007-actualizar-herramientas-de-analisis.md) | Excepción: los agentes actualizan las herramientas de análisis con Composer | sí | Aceptada |
| [0008](0008-sincronizar-entorno-local-de-paquetes.md) | Excepción: los agentes sincronizan el entorno local de los paquetes hermanos | sí | Aceptada |
| [0009](0009-escapestring-cede-al-marcador.md) | `escapeString()` cede al marcador y queda obsoleta; no se toca `sql_mode` | sí | Aceptada |
| [0010](0010-pruebas-contra-la-aplicacion-local.md) | Pruebas contra la aplicación local: navegador simulado y escrituras en la base de prueba | sí | Aceptada |
| [0011](0011-correo-real-a-mailinator.md) | Correo real de prueba, solo a buzones públicos de Mailinator | sí | Aceptada |
| [0012](0012-lf-en-los-cinco-repositorios.md) | Finales de línea LF en los cinco repositorios | sí | Aceptada |
| [0013](0013-gulp-sin-permiso-por-ronda.md) | Excepción: el coder compila con gulp cuando la instrucción lo dice | sí | Aceptada |
| [0014](0014-agents-md-es-la-fuente.md) | `AGENTS.md` es la fuente de las reglas; `CLAUDE.md`, un espejo | sí | Aceptada |
| [0015](0015-mailpit-como-sumidero-smtp.md) | Mailpit como sumidero SMTP local para las pruebas de correo | sí | Aceptada (sin implementar) |
| [0016](0016-guia-del-po-en-su-propio-repositorio.md) | La guía personal del PO vive en su propio repositorio; el arquitecto la escribe y la commitea | sí | Aceptada |
| [0017](0017-el-framework-actualiza-sus-paquetes.md) | Excepción: el framework actualiza sus paquetes `piecesphp/*` con Composer cuando un lote lo pide | sí | Aceptada |
| [0018](0018-recuperacion-de-contrasena.md) | La recuperación de contraseña es una sola: código ligado al usuario, con límite de intentos | sí | Aceptada |
| [0019](0019-versionado-y-etiquetas-del-framework.md) | Arquitecto y coder versionan y etiquetan el framework, salvo las versiones mayores estables | sí | Aceptada |
| [0020](0020-phpstan-mide-solo-php-85.md) | PHPStan mide solo PHP 8.5 en los cinco repositorios | sí | Aceptada |
| [0021](0021-claves-recaptcha-de-prueba-en-el-repositorio.md) | Excepción: las claves de reCAPTCHA v3 de prueba del propietario se versionan | sí | Aceptada |
| [0022](0022-importacion-y-exportacion-en-el-nucleo.md) | Importación y exportación: motor en el núcleo, un solo módulo de panel | sí | Aceptada |
| [0023](0023-usuario-de-prueba-del-agente.md) | El coder crea y usa su propio usuario de prueba local | sí | Aceptada |
| [0024](0024-lectura-y-escritura-directa-en-la-base-local.md) | El coder lee la base local directamente, y escribe en ella en las rondas que lo autorizan | sí | Aceptada |
| [0025](0025-escritura-en-la-base-local.md) | El coder escribe en la base local sin pedirlo ronda a ronda | sí | Aceptada |
| [0026](0026-revocacion-de-sesiones.md) | Cómo se revoca una sesión: marcas primero, almacén después | sí | Aceptada |
| [0027](0027-cuando-se-actualizan-las-dependencias.md) | Cuándo se actualizan las dependencias, y con qué criterio se acepta la actualización | sí | Aceptada |
| [0028](0028-taxonomia-de-la-configuracion-del-panel.md) | La taxonomía de la configuración del panel, y por qué el menú y la URL no se obligan a coincidir | sí | Aceptada |
| [0029](0029-herencia-tope-y-recados.md) | La herencia entre sesiones del arquitecto, el tope de `AHORA.md` y los recados | sí | Aceptada, sin implementar |
| [0030](0030-seguridad-e-ia-se-separan.md) | «Seguridad e IA» se separa en dos pantallas, antes de la MAJOR | sí | Aceptada |
| [0031](0031-la-mayor-estable-cuando-sea-verdadera.md) | La `v8.0.0` la etiquetan arquitecto y coder, cuando sea verdadera | sí | Aceptada |
| [0032](0032-identidad-seo-scripts-y-archivos-de-raiz.md) | Identidad y SEO: scripts por zona, metadatos completos y los archivos de raíz por ruta | sí | Aceptada; su §1 lo corrige el 0033 |
| [0033](0033-scripts-solo-en-los-cinco-layouts.md) | Los scripts inyectados solo en los cinco layouts; el acceso queda fuera (reemplaza parte del 0032) | sí | Aceptada |
| [0035](0035-cualquier-tarea-de-gulp.md) | Cualquier tarea de gulp, cuando haga falta (amplía el 0013) | sí | Aceptada |
| [0036](0036-metadatos-completos-y-datos-estructurados.md) | Los metadatos completos y los datos estructurados (desarrolla el §2 del 0032) | sí | Aceptada; la canónica la precisa el 0037 |
| [0037](0037-canonica-con-idioma-en-la-consulta.md) | La canónica lleva el idioma cuando el idioma viaja en la consulta; dónde manda el título para compartir | sí | Aceptada |
| [0034](0034-version-por-archivo-de-los-estaticos.md) | Una versión por archivo para los estáticos, y caché larga solo para lo versionado | sí | Aceptada |
| [0038](0038-politica-de-respaldos.md) | Política de respaldos: intervalo, conservación por niveles y tablas sin filas, configurables por root | sí | Aceptada |
| [0039](0039-sesiones-caducadas-sin-token.md) | Una sesión caducada deja una línea, no un archivo con el token (encargo del PO del 2026-10-02) | sí | Aceptada |
| [0040](0040-mautic-local-del-po.md) | La instalación local de Mautic del PO: qué se puede tocar para probar el envío masivo | sí | Aceptada |
| [0041](0041-sumidero-http-local.md) | Un sumidero HTTP local, lo que Mailpit es para el correo (el PO, P93) | sí | Aceptada |
| [0042](0042-la-credencial-de-mautic-es-la-del-po.md) | La credencial de Mautic es la del PO: su CSRF no se fuerza (reemplaza parte del 0040) | sí | Aceptada |
| [0043](0043-el-correo-no-se-escapa-ni-se-traga.md) | El correo no se escapa en local ni se traga en producción (el PO, antes de la estable) | sí | Aceptada |
| [0044](0044-servicios-de-desarrollo-locales.md) | Los servicios de desarrollo LOCALES se pueden usar; la red y su entorno, no (generaliza 0010, 0015, 0024, 0040-0042) | sí | Aceptada |
| [0045](0045-el-sink-se-cumple-en-el-envio.md) | «Retenido» se cumple en el envío, no solo desviando el destino (amplía el 0043) | sí | Aceptada |
| [0046](0046-la-sonda-smtp-no-sale-sola.md) | La sonda SMTP de `mail-doctor` no sale sola a la red (amplía el 0043 §6) | sí | Aceptada |
| [0047](0047-la-verificacion-empieza-limpia.md) | La verificación empieza limpia, y si no, lo dice (la última condición para la `v8.0.0`) | sí | Aceptada |
| [0048](0048-el-cuerpo-del-correo-se-captura-ahora.md) | El cuerpo del correo se captura ahora, cifrado; la vista centralizada (encargo 133), en la 8.1 | sí | Aceptada |
| [0049](0049-que-viaja-al-repositorio-publico.md) | Qué viaja al repositorio público y qué se queda en el de desarrollo (resuelve la contradicción capas/exclusión) | sí | Aceptada |
| [0050](0050-secure-keys-viaja-con-su-proteccion.md) | `secure-keys/` viaja al repositorio público con sus tres archivos de protección (reemplaza el 0049 §4) | sí | Aceptada |
| [0051](0051-el-cuerpo-se-cifra-con-clave-derivada.md) | El cuerpo del correo se cifra con una clave derivada de la de la aplicación (precisa el 0048 §2; su §2 lo reemplaza el 0052) | sí | Aceptada |
| [0052](0052-la-clave-de-relleno-solo-impide-fuera-de-local.md) | Con la clave de relleno, el cuerpo del correo no se guarda solo fuera de una instalación local (reemplaza el 0051 §2) | sí | Aceptada |
| [0053](0053-la-candidata-de-la-estable-ya-dice-v8.md) | La candidata de la estable ya dice `v8.0.0` por dentro, y las dos etiquetas van al mismo commit (precisa el 0031) | no | Aceptada |
| [0054](0054-los-recuentos-de-los-listados-no-ejecutan-sql-compilado.md) | Los recuentos de los listados se ejecutan con los valores enlazados, y el paquete deja de reinterpretar el reemplazo (P108) | sí | Aceptada |
| [0055](0055-la-base-solo-da-valor-a-las-opciones-declaradas.md) | La base de datos solo da valor a las opciones que la aplicación declara; lo demás no se aplica y se registra (P109) | sí | Aceptada |
| [0056](0056-una-funcion-anunciada-se-prueba-con-su-declaracion.md) | La comprobación 39 admite una sexta vía, `functions`: una función anunciada se prueba con su declaración (precisa la 39) | sí | Aceptada |
| [0057](0057-los-cuatro-numeros-se-fijan-con-el-arbol-delante.md) | Los cuatro números se fijan con el árbol delante, no de antemano (precisa la regla 30) | sí | Aceptada |
| [0058](0058-las-capturas-para-el-po-van-a-sus-documentos.md) | Las capturas para el PO van a su carpeta de documentos, y la guarda abre solo esa carpeta (precisa la regla 40 §3) | sí | Aceptada |
| [0059](0059-el-geovisor-es-una-pieza-con-fuentes-registradas.md) | El geovisor es una pieza del framework con fuentes registradas; dos módulos fuera (el PO, P131 a) | sí | Aceptada |
| [0060](0060-errores-graves-y-suaves.md) | Errores graves y suaves: los suaves no rompen en producción y sí en local; la traza, una vez por huella (P132, delegada) | sí | Aceptada |
| [0061](0061-el-cifrado-de-verdad-y-la-clave-que-se-cambia-sin-perder-nada.md) | El cifrado, de verdad (AES-256-GCM, una llave por propósito desde `app_key`), con llavero y rotación sin pérdidas (P137-P139) | sí | Aceptada |
| [0062](0062-la-verificacion-se-elige-por-lo-que-se-toco.md) | La verificación se elige por lo que se tocó (`@areas` y `changed-since`), y entera en cada cierre (P168) | sí | Aceptada (la entera, solo para etiquetar desde el 0101) |
| [0063](0063-los-errores-de-las-pruebas-se-podan.md) | Los errores que escriben las pruebas se marcan y se podan al terminar; un error real nunca se poda (P191) | sí | Aceptada |
| [0064](0064-el-aviso-de-errores-nuevos-no-ensena-la-cifra.md) | El aviso de errores nuevos del pie no enseña la cifra (P195 a) | no | Aceptada |
| [0065](0065-los-artefactos-eligen-las-suites-que-los-leen.md) | Un artefacto de instrumento elige solo las suites que lo leen; reemplaza esa parte del ADR 0062 §2 (E13 (5)) | sí | Aceptada |
| [0066](0066-una-suite-de-nucleo-se-declara.md) | Toda suite declara su área, y una de núcleo lo dice con `@areas nucleo` (H22) | sí | Aceptada |
| [0067](0067-las-urls-de-dentro-de-las-hojas-llevan-la-huella-de-su-archivo.md) | Las URL de dentro de las hojas llevan la huella de su archivo (`static-url()`), y el cargador no lleva la marca global (G9) | sí | Aceptada |
| [0068](0068-una-sola-pieza-para-las-subidas-de-los-formularios.md) | Una sola pieza en el núcleo para las subidas de los formularios (`FormUploadHandler`), que usan los cuatro módulos (G11, P239 a) | sí | Aceptada |
| [0069](0069-el-lenguaje-de-marcado-del-panel.md) | El lenguaje de marcado del panel: piezas con API estable, clases del framework como ganchos y, por dentro, Fomantic y el fork; la hoja de diseño como guía (D16) | sí | Aceptada |
| [0070](0070-el-indice-de-configuracion-se-retira.md) | El índice de Configuración se retira: la lista la da el panel de la barra; las pantallas de Configuración, sin migas; «Cancelar», al inicio (reemplaza el §4 del 0028; H103) | sí | Aceptada |
| [0071](0071-el-archivo-de-proyecto-de-la-guarda.md) | Lo propio del proyecto sale de la guarda a `.agents/project-architect-coder.json`, validado y con fallo cerrado | sí | Aceptada |
| [0072](0072-el-manual-de-usuario-en-el-panel.md) | El manual de usuario dentro del panel: capítulos en Markdown generados a vistas, visibles por permiso sobre las pantallas que explican, por idioma, y todas las pantallas cubiertas | sí | Aceptada |
| [0073](0073-el-centro-de-notificaciones.md) | El centro de notificaciones: una tabla por usuario con el texto en claves (se traduce al leer), `notify()` que nunca tumba a quien llama, la campana con cuatro pestañas y la vista central; las noticias, por adaptador | sí | Aceptada |
| [0074](0074-el-centro-de-mando-de-la-ia.md) | El centro de mando de la IA: un registro de capacidades, una puerta única que comprueba interruptores, permisos y cuota con periodo, y Configuración › IA como centro; lo de hoy migra solo | sí | Aceptada (sin implementar) |
| [0075](0075-el-asistente-y-mcp.md) | El asistente del panel solo por MCP: un registro de herramientas por permiso de ruta (los módulos y los clones inyectan las suyas), un servidor MCP con la sesión del usuario, el chat por la puerta del ADR 0074; y `bin/mcp`, ligero, para quien desarrolla | sí | Aceptada (sin implementar) |
| [0076](0076-de-mkdocs-a-starlight.md) | De MkDocs a Starlight: un sitio para la guía y la API en `source-docs/starlight/`, el Markdown en su sitio si el cargador puede, la conversión por máquina con su puerta, `bin/docs` igual por fuera, y MkDocs fuera al final | sí | Aceptada e implementada (`v10.26.0`) |
| [0077](0077-proveedores-de-ia-extensibles.md) | Proveedores de IA extensibles: registros con sobrenombre y clave sellada (varios del mismo tipo, y «Personalizado»), cada función con su registro y su modelo, una interfaz con una implementación compatible con OpenAI, toda la IA (también la voz) por el centro, cuota por registro, coste estimado y «Registro» | sí | Aceptada (casi entera: lo que falta, en H313) |
| [0078](0078-tipos-de-usuario-del-proyecto.md) | Los tipos de usuario los declara el proyecto en `src/app/config/user-types.php` (solo diferencias), leídos por el registro `UserTypes`; root y administración general protegidos, 99 y 50 reservados; las listas `TYPES_*` de `UsersModel`, alias en desuso hasta la 11.0.0 | sí | Aceptada (implementada en la `v10.45.0`) |
| [0079](0079-ordenes-de-la-base-sin-usuario.md) | `db-backup`, `db-update` y `db-restore` se despachan desde la terminal antes del middleware, sin leer al usuario, de una lista cerrada y comprobando que la ruta apunta a su clase; las rutas conservan sus permisos (P358 a) | sí | Aceptada (implementada en la `v10.51.0`) |
| [0080](0080-las-opciones-una-vez-por-peticion.md) | Las opciones de configuración se leen una vez por petición web: una foto cruda en `SettingsModel`, olvidada al escribir; leer-comparar-escribir va a la base; la terminal y las pruebas, como hoy (P357, P363 b) | sí | Aceptada (implementada, `b361e5cc`) |
| [0081](0081-las-ordenes-de-la-base-no-sellan.md) | `db-backup`, `db-update` y `db-restore` no sellan los secretos al arrancar: las mismas que el ADR 0079 despacha sin usuario (P364 a) | sí | Aceptada (implementada, `65fe8625`) |
| [0082](0082-canonica-sin-idioma-con-un-solo-idioma.md) | Con un solo idioma permitido, la canónica (y el mapa del sitio y la redirección de publicaciones, que salen de `canonicalFor()`) no lleva `?i18n`; precisa el 0037 | sí | Aceptada (implementada, `33877791`) |
| [0083](0083-el-mcp-del-proyecto-completo.md) | El MCP de cada proyecto, completo: herramientas que leen o actúan, para el asistente o para los programas de los clientes; lo que actúa se confirma y se registra; permisos por ruta sombra y servidor externo, con plan al PO; enmienda el 0075 | sí | Aceptada (sin implementar) |
| [0084](0084-sitio-publico-por-marcas.md) | El sitio público de un proyecto desde cualquier diseño web: un formato con marcas `<pcs-…>` y dos lectores (vista previa de doble clic y PiecesPHP con caché), dos órdenes (importar y exportar) y tres redes a prueba de descuidos | sí | Aceptada (implementada, `e667b73a`; la prueba de concepto, pendiente) |
| [0085](0085-el-clon-y-su-red-de-cuidado.md) | El clon nace en un commit, con las herramientas de su metodología, y todo clon trae su red de cuidado (un `bin/verify` ligero y PHPStan opcional); enmienda el 0049:160 | sí | Aceptada (sin implementar) |
| [0086](0086-el-sitio-por-marcas-dentro-del-proyecto.md) | El sitio por marcas vive en el repositorio del proyecto, se adapta con una frase, la primera exportación no pide sitio previo y hay página de detalle; enmienda el 0084 | sí | Aceptada (sin implementar) |
| [0087](0087-adaptar-un-diseno-dos-sitios-funcionales.md) | Adaptar un diseño: un adaptado y dos sitios funcionales (el del diseñador con datos de ejemplo que simulan al detalle, y el integrado); lo primero y lo más rápido, con los menores cambios; el kit no cambia lo que ve el diseñador; se corrige lo que finge; censo funcional y pendientes; enmienda el 0086 | sí | Aceptada (sin implementar) |
| [0088](0088-hecho-es-que-funcione-y-lo-mide-otro.md) | Hecho es que funcione, medido sobre lo servido por un agente que no lo construyó; lo aplazado, a la vista y bloqueando; «es del framework» no es respuesta; precisa el 0087 y la regla 30 | sí | Aceptada (sin implementar) |
| [0089](0089-vuelven-los-formularios-por-tipo.md) | Vuelven los formularios de usuario por tipo, con el genérico de respaldo para el tipo sin el suyo; sustituye en parte al 0078 (su R2) | no | Aceptada (implementada) |
| [0090](0090-los-tipos-de-fabrica-ajustables.md) | Los tipos de usuario de fábrica, ajustables otra vez en `user-types.php`; root y la administración general, solo para añadir; sustituye en parte al 0078 | sí | Aceptada (implementada; queda H502) |
| [0091](0091-el-mapa-del-codigo.md) | El mapa del código, generado desde el código y cotejado con el framework vivo: todo el código propio, consultable por el MCP de desarrollo, sin copias a mano | sí | Aceptada (R1 implementada) |
| [0092](0092-la-renovacion-de-la-sesion-de-una-app.md) | La renovación de la sesión de una app: llave `selector.verificador` de un solo uso que rota, firmada por una clave P-256 del dispositivo; vida propia de las sesiones de app; enmienda el 0026 | sí | Aceptada (sin implementar) |
| [0093](0093-los-tipos-de-usuario-no-se-pierden.md) | Un error en `user-types.php` no deja al proyecto sin sus tipos: se aplica por tipo, el tipo con error toma la última versión buena (una foto de estado), señales por tipo; enmienda la regla «no se aplica a medias» del 0090 | sí | Aceptada (implementada, `b0a10412`) |
| [0094](0094-ningun-codigo-en-carpetas-escribibles.md) | Ningún código en una carpeta que escribe el servidor web: las traducciones de proyecto en PHP a `app/lang/project-translations/`, los respaldos del sitio público a `app/backups/public-site/` (0700) y una puerta que vigila los `include` | sí | Aceptada (implementada, `359a0f71`) |
| [0095](0095-el-asistente-publico.md) | El asistente público: API estándar con historial firmado, un motor de respuesta enchufable (búsqueda clásica sin IA como reserva; con IA, recuperar y luego redactar), fuentes de contenido registradas con índice propio, frenos por visitante y reCAPTCHA, la puerta de la IA con un llamador del sistema, y un widget en Shadow DOM | sí | Propuesta (P441) |
| [0096](0096-verificar-segun-el-riesgo.md) | Trabajar más ágil: lo pequeño se agrupa en rondas de detalles y cada cambio se verifica según su clase de riesgo (A, B, C); nada se publica sin la verificación entera | sí | Aceptada |
| [0097](0097-el-mcp-de-la-plataforma.md) | El MCP de la plataforma: un catálogo de herramientas, tres capas de consumidores (panel, pública con barrera de dominio, externa con clave), el permiso por las rutas y la escritura como puerta a la acción existente; enmienda el 0083 y el 0095 | sí | Aceptada (fase 1 hecha) |
| [0098](0098-cada-accion-tiene-su-recorrido-real.md) | Cada acción que hace una persona tiene su recorrido real, y se corre cuando toca: la batería de recorridos, el contador de acciones sin recorrido y la elección por el mapa en la parcial | sí | Aceptada (R1 y R2 hechas) |
| [0099](0099-el-kit-absorbe-lo-de-un-proyecto.md) | El kit del sitio público absorbe lo que un proyecto resolvió: fusión y no copia, formato 2, contrato ampliable, comprobador del servidor igual al del diseñador, formularios que se envían en la vista previa, marcas por atributo, páginas anidadas y con parámetro; enmienda el 0087 §0 y deja al PO el §5 y el 0094 §4 | sí | Aceptada (lote 0 hecho) |
| [0100](0100-cuatro-subagentes-fijos.md) | Cuatro subagentes fijos (arquitecto, revisor, auditor, depurador); el resto, agentes de uso general a medida; enmienda la lista del 0004 | sí | Aceptada |
| [0101](0101-la-entera-solo-para-etiquetar.md) | La verificación ENTERA, solo para etiquetar; un cierre sin etiqueta usa la parcial de la última ronda y `verificar.sh`; enmienda el 0062 (P168) y la regla 30 | sí | Aceptada |
| [0102](0102-el-mcp-externo-para-uso-real.md) | La entrada externa del MCP, para uso real: los archivos completan su acción con un ticket de un solo uso (y un enlace para quien no tiene terminal), todo lo que el panel deja hacer al dueño, instrucciones en `initialize`; enmienda el 0097 §5 (P527-P530) | sí | Aceptada (por implementar en la 10.86.0) |
| [0103](0103-cada-ronda-verifica-lo-tocado-y-quien-lo-usa.md) | Cada ronda verifica lo tocado y a quien lo usa (medido con `bin/mcp`); la parcial, una vez por bloque; la entera, solo para etiquetar; enmienda el 0062 y el 0101 | sí | Aceptada |
| [0104](0104-las-carpetas-copian-los-permisos-de-la-que-las-contiene.md) | Las carpetas que crea la aplicación copian los permisos de la que las contiene; la web deja constancia de si leyó la clave y `app-key-status` la compara; la terminal lanzada como root trabaja como el dueño de la aplicación (P553) | sí | Aceptada |
| [0108](0108-las-vistas-del-sitio-publico-son-datos.md) | Las vistas compiladas del sitio público son datos que interpreta un conjunto cerrado de operaciones, no PHP que se incluye; quita la excepción del 0094 (decisión 4) | sí | Aceptada e implementada (`7f1561679`) |
| [0109](0109-el-buscador-de-todo-el-sitio.md) | El buscador de todo el sitio público es una lista de fábrica (`search`) con fuentes: las páginas del diseño, las publicaciones y lo que añada cada proyecto con `SiteSearch` | sí | Aceptada e implementada (JWL) |
| [0110](0110-publicar-el-diseno-sin-guiones.md) | Publicar el diseño del sitio desde el panel o por SFTP: dos entradas y una sola puerta, una orden de terminal; apagado de fábrica y solo root | sí | Aceptada por el PO (la implementa JWN) |
| [0107](0107-la-historia-publica-se-rehace-sin-nombres-de-clientes.md) | La historia pública de la distribución se rehace en una copia, sin nombres de clientes, y `make-distribution` se niega a publicarlos; excepción única a «una etiqueta no se mueve» | sí | Aceptada (implementada el 2026-12-24, 10.86.3) |
| [0106](0106-un-solo-guion-de-permisos.md) | Un solo guion de permisos: root lanza el del paquete de la versión, fuera del sitio; el entorno lo dice la marca de la web, lo privado queda cerrado a los demás (P557), y nunca dice que terminó si no terminó | sí | Aceptada (implementada en la 10.86.4) |
| [0105](0105-la-maquina-virtual-de-pruebas-de-los-agentes.md) | La máquina virtual `maquina-de-pruebas`, sitio de pruebas de los agentes: por `ga.py`, sin `ssh`, sin restaurar, cada proyecto en su usuario; excepción a la regla 40 §1 | sí | Aceptada |
