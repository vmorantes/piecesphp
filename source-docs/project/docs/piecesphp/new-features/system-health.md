# Salud de la instalación

Una pantalla del panel que dice **cómo está esta instalación**: versiones, entorno, base de datos, tareas y carpetas. Es
la primera de **Configuración › Sistema** y **solo la ve root** (ruta `system-status-health`, módulo
`PiecesPHP\SystemStatus`).

## Las dos reglas que la gobiernan

1. **Cada fila sale de algo que ya existe y dice de dónde**: la columna «Origen» nombra la constante, la función o el
   archivo del que sale el dato. Ninguna fila se escribe a mano. Lo comprueba la suite `core/system-health`.
2. **Hechos, nunca valores**: dice que una llave está definida o que una carpeta se puede escribir, pero no enseña llaves,
   contraseñas, el servidor ni el usuario de la base. La suite busca en la página la `app_key` y la contraseña del correo,
   y falla si aparecen.

## Qué enseña

**En pestañas**: la primera, **«Resumen»**, reúne solo lo que avisa o falta de todos los bloques (y dice «Todo en
orden.» si no hay nada); después, una pestaña por bloque.

| Bloque | Qué | De dónde sale |
| :-- | :-- | :-- |
| Framework | Versión, fecha, commit y su origen; de qué distribución salió; el entorno | `AppVersion`, la marca `.piecesphp-distribution`, `AppEnvironment` |
| Paquetes PHP | Cada dependencia de `src/composer.json`: restricción, versión instalada y licencia | `PiecesPHP\Core\InstalledPackages` (lo instalado por Composer) |
| PHP | Versión contra la exigida, cada extensión exigida cargada o no, límites, OPcache, ffmpeg y ffprobe | `composer.json`, `extension_loaded()`, `ini_get()`, `FfmpegAudioAdapter` |
| Base de datos | Motor y versión, juego de caracteres, número de tablas y las tablas declaradas que faltan | La conexión, `information_schema` y los mappers |
| Respaldos y tareas | El último respaldo y el siguiente; la última ejecución de cada tarea programada | La política de respaldos y el libro de tareas |
| Carpetas | Si cada carpeta que debe escribirse se puede escribir, si los registros de errores se pueden usar (uno que es un enlace, no) y si lo privado está cerrado a los demás usuarios del servidor (fila «Carpetas y archivos privados») | `src/app/config/writable-dirs.txt`, `src/app/config/private-paths.txt`, `secure-keys/` y `app/logs/` |
| Seguridad | Si las carpetas de subidas niegan PHP (con Apache; con otro servidor, «depende del servidor»), la lista de dominios permitidos y el entorno | El `.htaccess` del subsistema (`ProtectedUploads`), `$config['allowed_hosts']`, `AppEnvironment` |

## Comprobar los archivos privados desde fuera

Que exista un `.htaccess` no dice que el servidor lo obedezca: con un proxy que entrega por su cuenta los archivos de ciertas
extensiones, un respaldo o un registro de errores se descargan aunque estén en una carpeta cerrada. **«Comprobar ahora»**, en el bloque de
Seguridad, lo mide:

1. el servidor crea unos archivos de prueba, con un texto al azar, en `app/cache`, `dumps` y `tmp`, uno por cada extensión que el framework
   guarda ahí;
2. **tu navegador** los pide, sin sesión, igual que un visitante: así pasa por el proxy;
3. los archivos se borran y queda el resultado, con su fecha.

| Lo que dice | Qué significa |
| :-- | :-- |
| Sin comprobar | Nadie lo ha pulsado en esta instalación |
| Protegido | Todos se negaron (401, 403, 404 o 410) |
| Se descargan: … | Esas extensiones salen de esas carpetas. Root recibe un aviso hasta que una comprobación salga entera bien |
| No se pudo comprobar del todo | Algo respondió otra cosa (un freno de peticiones, un error, una redirección) o no respondió. No es un «protegido» |

El resultado es de esa instalación en ese servidor: en otro, hay que volver a pulsarlo. **Lo que no mira**: las imágenes, que es normal que sirva el
proxy aunque estén en una carpeta privada, y la carpeta de claves, donde la web no escribe.

## Exportar en Markdown

Cada pestaña tiene su botón **«Exportar MD»**, y la cabecera de la página otro para la vista entera. El archivo lleva,
justo bajo el título, una línea que avisa de que es un documento interno; después, la fecha de generación y la versión del framework, una
tabla por bloque (dato, estado, valor y origen) y, debajo de cada tabla, por cada dato: **qué mide, qué hacer si está mal y cuándo es una falsa alarma**. Sirve para pegarlo en un ticket o
dárselo a quien mantiene el servidor.

- Ruta `system-status-health-export` (GET, solo root, como la pantalla), con `?group=<bloque>` para uno solo y
  `group=attention` para «Lo que pide atención». Un bloque que no existe responde `400`.
- Las explicaciones salen de `SystemHealth::explanations()`, por la clave de cada tipo de fila (`key`), y el Markdown de
  `SystemHealth::markdown()`. Una fila nueva necesita su clave y sus tres textos: la suite `core/system-health` falla si
  falta.
- Cada exportación queda en el registro de actividad («Salud de la instalación exportada»: quién y qué bloque).
- Lo que llega de la instalación se escapa para que no se lea como marcado de Markdown.
- El archivo no lleva rutas absolutas ni secretos, pero sí versiones, los dominios permitidos configurados y el estado
  de la instalación: **es un documento interno**.

## Lo que todavía no enseña

Los resultados de las verificaciones, cuánto se ha desviado el clon del framework, la última versión publicada, las
versiones de las librerías de JavaScript y las actualizaciones SQL aplicadas, entre otras: no tienen todavía una fuente
en una instalación. La lista está en el registro del framework, como candidatos a crecer.

## Para un clon

`InstalledPackages` sirve también a «Acerca de»: las dos pantallas leen las versiones y licencias de lo instalado, así
que no hay que mantener una lista a mano. Una carpeta escribible nueva se añade a `writable-dirs.txt`, y una que nadie de
fuera deba leer, a `private-paths.txt`: la pantalla las mira solas, y el guion de permisos las ajusta (ver
[Gestión de Permisos y Propiedad](../content/permissions.md)).
