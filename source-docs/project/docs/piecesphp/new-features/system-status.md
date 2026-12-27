# Avisos del sistema y mantenimiento

!!! warning "«Mantenimiento» aquí no es «sitio en mantenimiento»"
    Esta página es el **panel de tareas** de `root`: limpiar caché, borrar enlaces rotos. El sitio
    sigue funcionando para todo el mundo.

    Para dejar el sitio fuera de servicio y que responda 503, ve a
    [Modo mantenimiento](maintenance-mode.md).


El módulo del núcleo `PiecesPHP\SystemStatus` (`src/app/classes/PiecesPHP/SystemStatus/`) reúne en un sitio lo que el
sistema necesita que alguien revise, y las tareas de mantenimiento que antes solo existían por terminal.

## Para quien usa el panel

**Avisos del sistema** (menú de la barra superior; root y administrador general). Una tabla con los avisos activos:
gravedad (grave, atención, información), el mensaje, su estado, si el aviso lo trae un botón «Cómo arreglarlo» que
lleva a donde se arregla y, para root, la columna «Acciones». Algunos avisos salen además como **aviso flotante** en la parte inferior del panel.

- **Root puede ocultar** los avisos que admiten ocultarse, con el botón del ojo tachado («Ocultar»; el ojo,
  «Mostrar», lo vuelve a enseñar). Un aviso oculto deja de salir como flotante, pero **sigue en
  la tabla, marcado «Oculto»**: ocultar no lo resuelve. Desde ahí mismo se vuelve a mostrar.
- El aviso de la `app_key` de relleno se puede ocultar también, como siempre, desde «Seguridad e IA».

**Mantenimiento** (solo root):

- **Una fila por caché**, cada una con su icono, su nombre, lo que vacía, cuánto ocupa (o cuenta) ahora y su botón
  «Vaciar» («Renovar» en la versión de los archivos estáticos). La primera fila son los accesos rotos de
  `statics/server-delegated`, con su valor como «N de M» (rotos de todos), y debajo de la lista salen los 50 primeros si
  hay alguno. Tras el botón de una caché de la lista, todos los valores se vuelven a pintar (no tras «Vaciar» de los
  accesos rotos ni tras «Borrar todo lo temporal», cuyas respuestas no los traen).
- **Accesos rotos, «Vaciar»:** borra solo los enlaces que apuntan a un archivo que ya no existe, y las carpetas que queden
  vacías. Nunca sigue un enlace ni toca su destino. El panel lo hace como el usuario del servidor web, así que no hace
  falta ningún permiso de administrador del sistema. Queda en el registro de acciones.
- **Borrar todo lo temporal** (el recuadro del pie): la misma limpieza que «Limpiar caché» de la barra superior (marca de estáticos, cachés de
  WebP y de Publicaciones, y todos los enlaces de `server-delegated`, que se vuelven a crear al servirse).

## Los avisos que trae el framework

`SystemStatusRoutes::registerCoreAlerts()` registra **28 avisos**: 27 con `new SystemAlert(` y `new-errors`, por `NewErrorsAlert::register()`. Siete se pueden ocultar; los marca **Ocultable**.

| Clave | Gravedad | Quién lo ve | Flotante | Cuándo salta | Dónde se arregla |
| :-- | :-- | :-- | :-- | :-- | :-- |
| `app-key-placeholder` | grave | root y administrador general | sí | La `app_key` es la de relleno. A root le dice además por qué el arranque no la generó y qué hacer; a la administración general, que se lo pida a root. **Ocultable.** | `configurations-system-security` («Seguridad») |
| `app-key-generated` | información | root | sí | El arranque acaba de generar la clave de la aplicación: guarda una copia del llavero (`app-key.json`, en la carpeta de claves) fuera del servidor. Dura 30 días. **Ocultable.** | — |
| `app-keyring-unreadable` | grave | root | sí | El llavero `secure-keys/app-key.json` existe y este proceso no lo puede leer: se usa otra clave. | Sus permisos: lo leen el servidor web y la terminal. Lo comprueba `app-key-status` ([cómo](clave-de-la-aplicacion.md#comprobar-que-la-web-la-lee)) |
| `app-key-in-config` | grave | root | sí | La `app_key` está en `config.php`, que se versiona. | `bin/cli store-app-key` y quitarla de `config.php` |
| `legacy-extensions-folder` | atención | root y administrador general | sí | Existe la carpeta vieja `app/config/final-configurations-includes`; se sigue cargando. | Moverla a `app/config/extensions` |
| `backup-overdue` | atención | root | sí | La política de respaldos está encendida y el último respaldo es más viejo que dos veces el intervalo configurado, o no hay ninguno. | `configurations-system-backups` («Respaldos»); revisar que corran las tareas programadas |
| `server-delegated-broken-links` | atención | root | no | Hay enlaces rotos en `statics/server-delegated`. | `system-status-maintenance` («Estado y cachés») |
| `server-delegated-protected-links` | grave | root | no | Quedan accesos directos de `statics/server-delegated` hacia carpetas protegidas, o no se pudo revisar si los hay. | `system-status-maintenance` («Estado y cachés»), «Borrar todos los accesos directos»; si no se pudo revisar, los permisos de esa carpeta |
| `security-unmigrated-private-files` | grave | root | no | Quedan archivos privados con su nombre público en carpetas protegidas, o no se pudo revisar. Dice cuántos se entregan ya sin sesión y cuántos dependen de la protección antigua. | `bin/cli statics-protect-migrate`: primero el simulacro y luego `--run` ([cómo](protected-files.md)) |
| `mail-test-mode` | info en local, atención fuera | root | no | El correo está retenido (modo de pruebas activo). | `configurations-integrations-mail` («Correo») |
| `mail-sin-declarar` | grave | root | no | La instalación no declara su entorno, así que el correo se retiene. | Crear `app/config/environment.php`, o declarar la entrega en «Correo» |
| `mail-retenido-en-produccion` | grave | root | no | Entorno de producción con el correo retenido: nadie recibe nada. | «Servidor de correo»: poner la entrega en «Real» |
| `mail-real-en-local` | grave | root | no | Máquina local con el correo saliendo de verdad por el SMTP. | «Servidor de correo»: poner la entrega en «Retenido» |
| `mail-con-fallos` | grave | root | sí | Hay correos que no llegaron a ningún sitio en las últimas 24 horas (umbral: 1 fallo). Se apaga solo al pasar la ventana. | `system-status-mail-log` («Registro de correos»); `bin/cli mail-doctor` |
| `new-errors` | atención | root | sí | Hay errores nuevos desde la última visita de root a Registros › Errores. **Ocultable**; un error nuevo lo vuelve a enseñar. | `logs-admin-index`, pestaña de errores |
| `ai-usage-write-failed` | atención | root | sí | La IA no pudo anotar lo que gastó (la base no dejó escribir): esas peticiones no cuentan para las cuotas. Dura 7 días desde el último fallo; la función no se detiene. **Ocultable**; un fallo nuevo lo vuelve a enseñar. | `logs-admin-index`, pestaña de errores; la causa suele ser la base sin espacio, en solo lectura o sin permiso de escritura |
| `mail-log-sin-tabla` | grave | root | sí | Falta la tabla del registro de correos: no se anota ningún envío. | Aplicar el archivo de actualización que nombra el propio aviso |
| `mail-log-sin-cuerpo` | atención | root | sí | La tabla del registro existe pero le falta la columna del cuerpo. | Aplicar el archivo de actualización que nombra el propio aviso |
| `task-runs-missing` | atención | root | sí | Falta la tabla del libro de tareas programadas: corren, pero no se anota cuándo ni si fallaron. | Aplicar el archivo de actualización que nombra el propio aviso |
| `mcp-api-keys-sin-tabla` | atención | root | sí | Falta la tabla de las claves de API del MCP (solo con el MCP encendido): ningún programa externo puede consultar la plataforma, porque toda clave se niega como si fuera mala. | Aplicar el archivo de actualización que nombra el propio aviso |
| `user-type-archive-sin-tabla` | atención | root | sí | Falta la tabla del archivo de cambios de tipo: root no puede cambiar el tipo de un usuario (la pantalla lo dice y la petición responde 503 sin cambiar nada). | Aplicar el archivo de actualización que nombra el propio aviso |
| `mcp-api-key-usage-sin-tabla` | atención | root | sí | Falta la tabla del uso de las claves de API del MCP (solo con el MCP encendido): la entrada para programas no puede contar sus topes y no sirve ninguna petición. | Aplicar el archivo de actualización que nombra el propio aviso |
| `invalid-route-pattern` | grave | root | sí | Se descartaron rutas por tener un patrón que no se puede analizar. | Corregir el patrón (están en el log) |
| `environment-not-configured` | info | root | no | No existe `src/app/config/environment.php`: la instalación funciona como producción. | Crearlo desde `environment.example.php` |
| `mapbox-key-missing` | atención | root y administrador general | sí | No hay llave de MapBox para este entorno y alguna pantalla encendida usa un mapa (Geovisor, Ubicaciones, Organizaciones, Directorio o «Mi perfil»). **Ocultable.** | «Llaves de Mapas» |
| `support-recipients-placeholder` | atención | root | sí | El formulario de soporte envía a una dirección de ejemplo. **Ocultable.** | `$config['support_form_recipients']` en `config.php` |
| `allowed-hosts-empty` | atención | root | sí | La lista de dominios de confianza está vacía (también en local, desde la 10.67.0). **Ocultable.** | `$config['allowed_hosts']` en `config.php` |
| `public-site-estimated-resources` | atención | root y administrador general | sí | Hay un sitio público activo y algún recurso registrado es un contrato estimado (`ResourceContract::estimated()`): en el sitio servido sus listas salen vacías. **Ocultable**; un recurso estimado nuevo lo vuelve a enseñar. | El módulo registra su lector real y sustituye al estimado |

### Los que registra Configuración

`SettingsRoutes::registerAlerts()`, solo con `APP_CONFIGURATION_MODULE` encendido. Los dos, para root y administrador
general, flotantes y **ocultables**, y los dos se arreglan en Configuración › Imágenes de marca
(`configurations-appearance-brand-images`):

| Clave | Gravedad | Cuándo salta |
| :-- | :-- | :-- |
| `brand-images-factory` | atención | Alguna imagen de marca VISIBLE es todavía la de PiecesPHP (por su contenido, no por su nombre): el logo; las de patrocinadores si no están vacías; las del cargador con su capa encendida; los dos favicons, el logo de los correos y la imagen para redes (esta se cambia en «Identidad y SEO»). Vuelve a salir si la lista cambia. La lista, en `SettingsController::visibleFactoryBrandImages()`. |
| `brand-images-in-factory-folder` | atención | Una imagen propia está guardada dentro de `statics/images/`, que la actualización reemplaza. Se arregla volviendo a subirla. |

### El que registra Usuarios

`OtherProblemsLogController::registerAlert()`, desde `UserSystemFeaturesRoutes`:

| Clave | Gravedad | Quién lo ve | Cuándo salta | Dónde se arregla |
| :-- | :-- | :-- | :-- | :-- |
| `other-problems-no-destination` | atención | root y administrador general (ocultable) | Los mensajes de «Otros problemas» de la pantalla de acceso no llegan a nadie: osTicket sin configurar (le falta la dirección o la clave) y `other_problems_recipients` sin ninguna dirección válida. Mientras, se guardan en Registros › Otros problemas. | Configuración › Integraciones › osTicket (`configurations-integrations-osticket`, solo root: la administración general ve el aviso sin enlace) o `other_problems_recipients` en `config.php` |

«Gravedad» sigue el campo `severity` del código (`DANGER` = grave, `WARNING` = atención, `INFO` = información). Los
avisos de correo no se pueden ocultar: un fallo de correo que se puede silenciar vuelve a ser un fallo que nadie ve.

## Desde la terminal: `bin/cli system-alerts`

Los mismos avisos, sin entrar al panel. Útil al instalar o desplegar, o en un servidor sin navegador:

```bash
bin/cli system-alerts          # en un servidor
bin/cli system-alerts --local  # en tu máquina de desarrollo
```

```text
[PELIGRO] app-key-placeholder — La app_key es la de relleno: … → ruta: configurations-system-security
[INFO] environment-not-configured — El entorno no está configurado: la instalación funciona como producción. …
Total: 2 aviso(s) activo(s).
```

- Enseña **todos los avisos activos**, sean para quien sean, con su gravedad (`PELIGRO`, `ATENCIÓN`, `INFO`).
- Un aviso oculto en el panel también sale, marcado con «(oculto en el panel)»: ocultarlo no lo arregla.
- `→ ruta:` es el nombre de la ruta del panel donde se arregla.
- Sin avisos, dice «Sin avisos activos.». Es solo lectura: no oculta ni muestra nada.
- Solo root. Un aviso cuya comprobación falla no sale, y su error va al log.

## Para quien desarrolla: registrar un aviso

Un módulo registra sus avisos una vez, en el `routes()` de su clase `…Routes`:

```php
\PiecesPHP\SystemStatus\SystemAlertRegistry::register(new \PiecesPHP\SystemStatus\SystemAlert(
    'mi-modulo-sin-configurar',                                   // clave en kebab-case, única
    \PiecesPHP\SystemStatus\SystemAlert::SEVERITY_WARNING,         // INFO, WARNING o DANGER
    fn() => __(MiModuloLang::LANG_GROUP, 'Falta configurar la clave de la API.'),
    fn() => get_config('mi_modulo_api_key') === null,             // ¿está activo?
    true,                                                          // root puede ocultarlo
    [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], // quién lo ve
    true,                                                          // aviso flotante
    'mi-modulo-configuracion',                                     // ruta donde se arregla (opcional)
    __(MiModuloLang::LANG_GROUP, 'Configurar')                     // texto del botón (opcional)
));
```

Reglas:

- **La comprobación de un aviso flotante se ejecuta en cada página del panel:** tiene que ser barata (leer una
  configuración, no recorrer carpetas ni consultar tablas grandes). Un aviso caro va sin flotante: solo se evalúa en la
  página de avisos.
- **Si la comprobación lanza una excepción, el aviso cuenta como inactivo** y el error va al log: un aviso roto no tumba
  el panel.
- La clave repetida es un error de programación, que salta al registrar.
- Los avisos ocultos se guardan en la configuración (`system_alerts_hidden`).

## Para quien desarrolla: registrar una limpieza

La pantalla **Sistema → Estado y cachés** pinta su lista de cachés desde un registro (`CleanTargetRegistry`): un módulo
con una caché propia declara la suya y sale con su fila y su botón, sin tocar
Sistema. El framework registra cuatro: la marca de los estáticos, las imágenes optimizadas y los accesos directos de
`server-delegated` (desde `SystemStatusRoutes`) y los listados guardados de Publications (desde `PublicationsRoutes`,
que es su dueño). Un módulo lo hace una vez, en el `routes()` de su clase `…Routes`:

```php
use PiecesPHP\SystemStatus\CleanTarget;
use PiecesPHP\SystemStatus\CleanTargetRegistry;
use PiecesPHP\SystemStatus\Controllers\SystemStatusController;

$directory = basepath('app/cache/MiModulo');
CleanTargetRegistry::register((new CleanTarget(
    'mi-modulo-cache',                                                   // clave en kebab-case, única: el `target` del botón
    fn (): string => __(MiModuloLang::LANG_GROUP, 'Borrar la caché de mi módulo'),
    fn (): string => __(MiModuloLang::LANG_GROUP, '¿Borrar la caché de mi módulo? Se vuelve a crear al pedirse.'),
    fn (): array => SystemStatusController::cleanCacheDirectory(        // borra la carpeta y arma la respuesta
        $directory,
        __(MiModuloLang::LANG_GROUP, 'No se pudo borrar: el sistema no tiene permiso sobre su carpeta.'),
        __(MiModuloLang::LANG_GROUP, 'Caché de mi módulo borrada. Se vuelve a crear al pedirse.')
    ),
    50                                                                   // orden del botón
))->withRow(
    50,                                                                  // orden de la fila
    fn (): string => __(MiModuloLang::LANG_GROUP, 'Caché de mi módulo'),
    CleanTarget::UNIT_BYTES,                                             // UNIT_BYTES, UNIT_NUMBER o UNIT_STAMP
    ['miModuloCacheBytes'],                                              // sus claves de estado
    fn (): array => ['miModuloCacheBytes' => \PiecesPHP\SystemStatus\ServerDelegatedLinks::directorySize($directory)],
    icon: 'database'                                                     // icono de Fomantic de la fila (por omisión, 'archive')
));
```

Reglas:

- **La limpieza** (el cuarto argumento, tras la clave, el texto del botón y su pregunta) borra y devuelve `before`, `after`, `message` y `freed`, y si hace falta `extra`
  (claves que van al acuse) y `log`; si no pudo, `error` y `httpStatus`. `cleanCacheDirectory()` lo hace para una carpeta,
  y no intenta borrar si el sistema no tiene permiso sobre ella.
- **Solo root** puede pulsar una limpieza: la ruta de la pantalla y la de la acción son de root. El sexto argumento
  (`allowedTypes`, por omisión `[root]`) decide a quién se le pinta el botón entre quienes pueden entrar; abrir una
  limpieza a otro tipo pide también abrir esas rutas.
- **La fila con tamaño es opcional** (`withRow()`): sin ella, la limpieza sale al final de la lista con su texto y su
  botón, sin valor, y solo a quien puede pulsarla. Su estado se calcula al abrir la pantalla y tras cada limpieza: tiene que ser barato.
- **Las unidades**: `UNIT_BYTES` (KB o MB), `UNIT_STAMP` (una marca de texto; su botón dice «Renovar») y `UNIT_NUMBER`
  (un número; con dos claves, «N de M», la segunda es el total).
- **El icono** (`icon`, el último parámetro de `withRow()`) es un nombre de icono de Fomantic: solo letras minúsculas,
  números, guiones y espacios; con otro carácter, `withRow()` lanza `InvalidArgumentException`.
- La clave repetida es un error de programación, que salta al registrar.
- **«Borrar todo lo temporal»** de Configuración no recorre este registro (todavía): borra sus carpetas por su cuenta.

## Referencia

- `SystemAlert`: `key()`, `severity()`, `message()`, `isDismissible()`, `audience()`, `showAsNag()`, `fixRoute()`,
  `fixLabel()`.
- `SystemAlertRegistry`: `register()`, `all()`, `get()`, `visibleFor(int $tipo)`, `nagsFor(int $tipo)`, `isActive()`,
  `hidden()`, `isHidden()`, `hide()`, `show()`.
- `CleanTarget` (con `withRow()` y `rowIcon()`) y `CleanTargetRegistry`: `register()`, `all()`, `withRows()`, `get()`.
- `ServerDelegatedLinks`: `scan()`, `deleteBroken()`, `directorySize()`.
- Tarea de terminal: `Terminal\Tasks\SystemAlertsTask` (`system-alerts`); `lines()` devuelve las líneas sin imprimir.
- Rutas, bajo `<zona administrativa>/system-status/`:
  - `system-status-alerts` (GET; root y administrador general) y `system-status-alerts-toggle` (POST, root);
  - `system-status-maintenance` (GET, root), `system-status-maintenance-broken-links` (POST, root) y
    `system-status-maintenance-clean` (POST, root);
  - `system-status-site-maintenance` (GET, root) y `system-status-site-maintenance-save` (POST, root): el modo
    «Sitio en mantenimiento», descrito en [Modo mantenimiento](maintenance-mode.md);
  - `system-status-mail-log` (GET, root), `system-status-mail-log-datatables` (GET, root) y
    `system-status-mail-log-body` (GET, root, con `{id}`): el registro de correos. El cuerpo tiene su propio nombre
    porque es otro permiso que el del listado.
