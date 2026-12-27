# 10 — CLI, tareas programadas, colas y eventos

## Ejecutar comandos

```bash
# Desde src/
php index.php cli <acción> [parámetro=valor ...] [--flag=valor]

# Atajo desde la raíz del repo (añade automáticamente --local)
bin/cli <acción> [...]
```

Autocompletado con TAB:

```bash
source bin/pieces-completion.bash   # o bin/pieces-completion.zsh
```

`PiecesPHP\Cli` detecta si la salida va a un pipe o a un archivo y **quita los
códigos de color ANSI** automáticamente.

### Orden de resolución de una acción CLI

1. Rutas registradas del sistema (vía `TerminalController::routeID()`).
2. Acciones personalizadas registradas con `CliActions::make()`.
3. Evento `EVENT_CLI_ROUTE_NOT_FOUND_NAME`.
4. Error.

## Acciones integradas

Implementadas en `src/app/classes/Terminal/Tasks/`:

| Acción | Clase | Parámetros | Qué hace |
| :-- | :-- | :-- | :-- |
| `db-backup` | `DbBackupTask` | `gz`, `data`, `routines`, `views`, `definer` (yes/no) | Respalda la BD por defecto en `dumps/`. Usa `Database\Export\Exporter`, ya no `mysqldump` |
| `db-restore` | `DbRestoreTask` | `file=`, `confirm=yes`, `database=` | **Restaura** desde un volcado `.sql` o `.sql.gz` (por los bytes mágicos, no por la extensión). DESTRUYE datos: exige `confirm=yes`. Deja rastro en `files/dev/last-restore.json`. `gzread` NO falla con un gzip truncado: `readDump()` compara lo leído con el ISIZE de la cola (un solo miembro, que es lo que escribe `db-backup`: `GzipFileOutput.php:25`, `:45`) y sale sin aplicar nada si no cuadra |
| `bundle` | `BundleTask` | `app`, `statics`, `all`, `zip` (yes/no) | Empaqueta la app y/o estáticos en `bundle/` |
| `clean-cache` | `CleanCacheTask` | — | Renueva la marca global de estáticos (cambia la versión de todos), borra los enlaces de `server-delegated` que el usuario del terminal pueda borrar (los de `www-data` suelen quedarse, 281.4) y purga la caché de WebP. Ya no lo dispara compilar (ADR 0034) |
| `clean-logs` | `CleanLogsTask` | — | Limpia logs de errores y sesiones expiradas |
| `clean-all` | `CleanAllTask` | — | `clean-cache` + `clean-logs` |
| `scan-missing-lang` | `ScanMissingLangTask` | `--exclude-lang=`, `--exclude-group=` | Genera el reporte de traducciones faltantes |
| `run-cronjobs` | `RunCronjobsTask` | — | Ejecuta los cronjobs cuya condición horaria se cumple |
| `process-queue` | `ProcessQueueTask` | `--limit` (def. 60) | Worker de la cola |
| `scheme-create` | `SchemeCreateTask` | `module=<Nombre>\|all`, `output=` | **Emite** el `CREATE TABLE` del módulo, ordenado padres → hijas. Descubre los mappers; no ejecuta |
| `scheme-drop` | `SchemeDropTask` | `module=<Nombre>\|all`, `output=` | **Emite** el `DROP TABLE`, ordenado hijas → padres. No ejecuta |
| `snapshot` | `SnapshotTask` | `label=`, `compare=a,b`, `dir=` | Foto de la base y del árbol de `src/`, y su diff. La usa `bin/walk-attribute` ruta a ruta |
| `verify-integrity` | `VerifyIntegrityTask` | `update-snapshot`, `list-narrative` | Veintinueve comprobaciones estructurales sobre el repositorio (`21-pruebas-y-puertas.md`) |
| `gates` | `GatesTask` | `only=<trozo>`, `with=external`, `changed-since=<commit>`, `areas changed-since=<commit>` (solo imprime el reparto), `leftovers=rebase motivo="…"`, `unchanged`, `help` | Corre todas las suites de `local-tests/` (o las del área tocada, ADR 0062); falla si alguna no imprimió balance. `help` (o `--help`, `-h`) imprime la ayuda y no corre nada; un argumento que no conoce, o un valor que no le vale, sale con 2 y no corre nada |
| `route-inventory` | `RouteInventoryTask` | `output=` | Rutas registradas en JSON. Solo lectura |
| `cronjobs-status` | `CronjobsStatusTask` | — | Estado de cada cronjob. Solo lectura |
| `scan-invalid-utf8` | `ScanInvalidUtf8Task` | `table`, `limit` | UTF-8 inválido en columnas de texto. Solo lectura |
| `generate-app-key` | `GenerateAppKeyTask` | — | Crea el llavero si no hay; imprime solo la huella |
| `app-key-status` | `AppKeyStatusTask` | — | Compara la clave de la web (su marca, `app/cache/web-process.json`) con la de la terminal; solo lee (ADR 0104 §5) |
| `sync-otp-records` | `SyncOTPRecordsTask` | `apply=yes` | Crea registros OTP faltantes; sin `apply` solo informa |
| `statics-protect-migrate` | `StaticsProtectMigrateTask` | `--dry-run`, `--run`, `--revert` | Protección por sufijo de `uploads/` |
| `repair-escaped-text` | `RepairEscapedTextTask` | `apply=yes` | Ruptura 30; sin `apply` solo cuenta |
| `fix-webm-duration` | `FixWebmDurationTask` | `--updir=`, `--glob=`… | Duración de WebM con FFmpeg |
| `help` / `h` | `HelpTask` | — | Lista las acciones disponibles |
| — | `FixWebmDurationTask` | — | Corrige la duración de archivos WebM |

> **En un servidor se publica el CONTENIDO de `src/`** (la carpeta de la aplicación ES `public_html`): no hay `bin/cli` ni
> `permissions-and-property.sh`, sino `php8.5 index.php cli <acción>`, sin `--local`. El `permissions.sh` de dentro del sitio NO se
> lanza como root: root usa el del paquete de la versión, fuera del sitio (ADR 0106 §2). Un texto que manda a una persona a una orden
> la escribe con `Terminal\InstallationCommands::action()`, y la de permisos con `::permissions()` y `::permissionsNeedRoot()`,
> nunca a mano.
>
> **Lanzada como root, una orden trabaja como el dueño de la carpeta de la aplicación** (`PiecesPHP\Core\TerminalUser`, en
> `bootstrap.php`, antes de escribir nada; ADR 0104 §4). `--as-root` se retira de los argumentos como `--local`: una acción no lo ve.
>
> El comando CLI **ignora `max_execution_time`**, pero no el límite de memoria.
> Algunas tareas requieren usuario root del framework.
> Salidas: backups en `dumps/`, bundles en `bundle/`.

## CronJobs

Los del sistema se definen en `src/app/core/extensions/cronjobs.php` y los del clon en `src/app/config/extensions/cronjobs.php`:

```php
use PiecesPHP\Terminal\CronJobTask;

$cronjobs = [];
$cronjobs[] = CronJobTask::make('Limpieza temporales', function () {
    return ['success' => true, 'message' => 'Archivos temporales eliminados.'];
})->dailyAt("00:00");

CronJobTask::addCronJobs($cronjobs);   // o ->addCronJob() por tarea
```

Métodos de programación: `onMinute(int)`, `hourly()`, `dailyAt(string)`,
`weeklyOn(int $day, $time)` (0=domingo), `when(callable)`.

> **Dos del sistema no van por franja, sino por `when()`:** «Procesar la cola» (cada pasada) y, desde el bloque CQ,
> **«Respaldar base de datos»**, que pregunta a `BackupPolicy::isDue()` en vez de `dailyAt("00:00")`. Las dos
> **necesitan que el `crontab` ejecute `run-cronjobs` cada minuto**: con una pasada al día, el intervalo de respaldo
> no puede ser más fino que ese día. La tarea nueva `db-backup-rotate` enseña el plan de conservación sin borrar nada
> (`apply=yes` borra).

### Franjas, reintentos y recuperación (lote 4b-1, `#075`)

- **Qué es una franja.** `onMinute`, `hourly`, `dailyAt` y `weeklyOn` dan una FRANJA: la última
  hora programada que ya pasó (`lastDueSlot(DateTime $now)`). Por ejemplo:
  - `dailyAt('00:00')` a las 00:07 → hoy a las 00:00;
  - `dailyAt('23:30')` a las 00:07 → ayer a las 23:30;
  - `weeklyOn(0, '03:00')` un martes → el domingo anterior a las 03:00.
- **Cuándo toca una tarea con franja** (`isDue()` / `dueStatus()`). Tienen que cumplirse todas:
  - su franja es posterior a la última que salió bien;
  - no ha pasado la ventana (`recoveryWindow(int $minutos)`, por defecto 60);
  - quedan intentos en esa franja (`maxAttempts(int $n)`, por defecto 3);
  - todos los `when()` dan `true`.
  **Solo la ÚLTIMA franja:** nunca se ejecutan días atrasados en cadena.
- **`when()`** es un AND adicional. Los `when()` anteriores al método de programación se
  descartan.
- **Una tarea sin método de programación** (solo `when()` o la condición del constructor) va
  como antes: su condición decide, sin estado, sin bloqueo y sin reintentos.
- **Estado.**
  - Vive en `app/cache/cronjobs/<slug>.json`. Guarda `lastSuccessSlot`, `lastAttemptSlot`,
    `attemptsForSlot`, `lastAttemptAt`, `lastResult` y `lastError`. El error se guarda sin
    traza.
  - Se escribe con un temporal y `rename()`.
  - **El intento se anota ANTES de ejecutar:** si el estado no se puede escribir, la tarea NO
    corre (`no-state`), para no ejecutarla en cada minuto de la ventana.
- **Bloqueo:** `<slug>.lock` con `flock(LOCK_EX|LOCK_NB)`. Si otra ejecución lo tiene, la tarea
  se salta («en curso») sin gastar intento.
- **`run(DateTime $now)`** no lanza nunca. Devuelve `status`, que puede ser `executed`,
  `failed`, `locked`, `already-done`, `outside-window`, `exhausted`, `not-due` o `no-state`, y
  lo usan `run-cronjobs` y la ruta HTTP.
- **Ver el estado:** `bin/cli cronjobs-status` (root, solo lee). Da por tarea su franja, su
  ventana, su último éxito, sus intentos y su último error.
- **Crontab: cada minuto** (`* * * * *`, abajo). Con `0 * * * *`, las tareas que no son a en
  punto solo se recuperan con retraso. Antes de las franjas, no corrían nunca.

### La ruta HTTP del cron

- `core/api/cron-jobs/run` exige la cabecera `Cron-Job-Key`, y SOLO la cabecera desde `8b6993d5` (el parámetro GET
  quedaba en los logs de acceso).
- La clave sale de `secure-keys/cronjob` a través de `api-keys.php`.
- **Falla cerrada:** si `CronJobKey` no está configurada, responde 403 siempre y lo apunta en el
  log.
- Compara con `hash_equals()` (`APIController::cronJobKeyAccepted()`).
- **Trampa, cerrada en `#075`:** `getKeyFromSecureKeys()` devuelve `''` si el archivo falta, y
  antes una petición sin cabecera daba `'' === ''` y ejecutaba el cron.

### Cerrojo y libro (FR, `3bd11a18`)

- **Las tareas sin franja (`when(...)`) también toman el cerrojo** y vuelven a evaluar su condición DESPUÉS de tomarlo:
  quien lo suelta pudo dejarla en falso (un respaldo recién hecho). `flock` excluye también entre dos descriptores del
  mismo proceso (medido en `core/task-runs` b2), pero no entre máquinas.
- **El libro**: `PiecesPHP\Terminal\TaskRunMapper`, en el núcleo junto a `CronJobTask` (el núcleo no depende de un
  módulo), tabla `pcsphp_task_runs`, tope `MAX_ROWS` 20.000 recortado en cada inserción. Solo anota `executed` y
  `failed`. Quién dispara: `CronJobTask::setTriggeredBy()` (`http` desde `APIController::cronJobs`, `cli` desde
  `RunCronjobsTask`). Sin la tabla, la tarea corre y salta el aviso `task-runs-missing`. (La misma forma, tabla + `UPDATE_FILE` + aviso a root, la siguen el registro de correos, las claves del MCP, `mcp-api-keys-sin-tabla`, y el archivo de cambios de tipo,
  `user-type-archive-sin-tabla`, con `UserTypeArchiveMapper::tableState()`.)
- **Trampa abierta**: «Procesar la cola» no tiene franja y corre cada minuto aunque no haya nada: ~1.440 filas al día, y
  con el tope global expulsa la historia de las diarias en ~14 días (`#1401` H1).
- **Una prueba que anota en el libro borra lo suyo**: `core/cron-jobs` declara `EFFECT_DATABASE` desde `e26b33bf`, porque
  `gates` lo cazó como «RESTOS NUEVOS».

### Pruebas

`UnitTest-CronJobs` usa tareas sintéticas, `setEvalDate()` y `setStateDirectory()` con un
temporal. **Nunca se ejecuta el cron real en una prueba:** entre sus tareas está el respaldo de
la base.

Un solo crontab del sistema dispara todo:

```cron
* * * * * php8.5 /ruta/de/la/instalacion/index.php cli run-cronjobs run > /dev/null
```

> Con ` > /dev/null`: sin él, cron manda un correo por minuto (medido en tres servidores el 2026-12-24, miles de rebotes en la cola). Los problemas van por la salida de error.

> **SIN `--local`. NUNCA con `--local` en un servidor.**
>
> Ese flag **decide a qué BASE DE DATOS se conecta la aplicación**: en terminal,
> `is_local()` devuelve exactamente lo que diga `--local` (`Utilities.php:607-610`), y
> `config/database.php` elige credenciales y nombre de base según ese valor. Una línea de
> crontab con `--local` en producción **apunta los cronjobs a la base de desarrollo**.
>
> `bin/cli` sí lo añade solo, y está bien: es el atajo para trabajar en local.

Para tareas largas, cuida la conexión:

```php
use PiecesPHP\Core\{BaseModel, Config};

BaseModel::destroyDb(Config::app_db('default')['db'], Config::app_db('default')['host']);
// trabajo pesado
BaseModel::restoreInstancesDb(Config::app_db('default')['db'], Config::app_db('default')['host']);
```

Ejemplo real en `core/extensions/cronjobs.php`.

## Colas (Queues)

Componentes: `PiecesPHP\Terminal\QueueTask` (despacho y registro),
`Terminal\Mappers\QueueJobMapper` (persistencia, tabla `pcsphp_jobs_queue`),
`ProcessQueueTask` (worker).

**Tomar un trabajo es una actualización condicional** (`… WHERE id = ? AND status = 'pending'`, y solo se procesa con
`rowCount() === 1`, `c4f895e0`): el turno de archivos solo excluye en una máquina. `QueueTask::execute()` atrapa
`\Exception` y la convierte en fallo, así que al `catch` de `processPending` solo llega un `\Error` (las pruebas usan
`\Error`). **Abierto** (`#1401` H2): `processPending` reintenta aunque el manejador devuelva `fail(retry: false)`. La
purga (`QueueJobMapper::purge()`, 30 y 90 días) la llama la tarea diaria «Purgar registros viejos».

**Handler** — en `extensions/queues.php`:

```php
use PiecesPHP\Terminal\{QueueTask, QueueHandlerResponse};

$queueHandlers[] = QueueTask::make('nombre-de-la-cola', function ($data) {
    return $ok
        ? QueueHandlerResponse::success()
        : QueueHandlerResponse::error("Error al procesar", true); // true = reintentar
});
```

**Despacho** — desde cualquier parte:

```php
QueueTask::dispatch('nombre-de-la-cola', ['user_id' => 123], $retries = 3, $scheduledAt = "2026-03-24 10:00:00");
```

**Worker**: `php index.php cli process-queue` (programar en crontab). **Sin `--local`**, por
la misma razón que los cronjobs: ese flag elige la base de datos.
Estados, **medidos en `QueueJobMapper` el 2026-10-02**: `pending`, **`running`** (la documentación decía
`processing`, que nunca existió), `completed`, `failed`. Se registran el último error y el número de intentos.

> **Un cerrojo por archivo se toma con `PiecesPHP\Terminal\FileLock`** (tareas y cola), nunca con `fopen()` y `flock()` a mano:
> sustituye el que dejó otro usuario sin que entren dos, y solo vale quien tiene el flock del archivo que AHORA está en la ruta.
>
> **El turno va por `flock`** (bloque CO): dos pasadas no se pisan y un proceso que muere lo libera al instante.
> **Y la FILA la recupera `ProcessQueueTask::reclaimAbandoned()`** (bloque CU), al empezar cada pasada y antes de
> tomar nada nuevo: lo que lleve más de `ABANDONED_AFTER_MINUTES` (30) en `running` vuelve a `pending` si le quedan
> intentos —recuperar **no** gasta intento— o pasa a `failed` diciendo que su proceso murió. Lo cubre
> `core/queue-abandoned`, cuyo canario es **la fila RECIENTE, que no se toca**: sin él, el arreglo sería «reanimar
> todo» y se tragaría trabajos vivos.

> **La frescura se mide con `startedAt`, NO con `updatedAt`**: el worker escribe `startedAt` al marcar en curso
> (`ProcessQueueTask:196`) y **no toca `updatedAt`** ahí, así que esa columna guarda la fecha del encolado. Quien mida
> «lleva demasiado en curso» por `updatedAt` mide otra cosa.

> **Para probar un umbral, la edad se FABRICA por SQL**, nunca esperando: una prueba de 30 minutos es una prueba que
> nadie corre. Igual que con `opcache`.

> **Si una tarea puede tardar más que el umbral, se parte**: a los 30 minutos se la da por abandonada y se encola otra
> vez.

## Acciones CLI personalizadas

En `extensions/cli-actions.php`:

```php
use PiecesPHP\Terminal\CliActions;
use React\EventLoop\Loop;

CliActions::make('mi-motor', function ($args) {
    echoTerminal("Iniciando...");
    Loop::addPeriodicTimer(1.0, fn() => echoTerminal("Revisando tareas..."));
    Loop::run();
})->setDescription('Ejecuta un motor reactivo')->register();
```

Helpers de salida: `echoTerminal()`, `systemOutFormatted()`,
`Cli::systemOutFormatted($msg, ['color' => 'red', 'newLine' => true])`.
Utilidades: `getCurrentProcessOwnerUser()`, `getCurrentProcessOwnerGroup()`.

## Sistema de eventos

`PiecesPHP\Core\BaseEventDispatcher`.

```php
// Escuchar (extensions/event-listeners.php)
BaseEventDispatcher::listen('NombreEvento', function ($payload) { ... }, 'MiContexto');

// Disparar
BaseEventDispatcher::dispatch('MiContexto', 'NombreEvento', $datos);

// Eventos del sistema
BaseEventDispatcher::defaultListen(BaseEventDispatcher::EVENT_INIT_ROUTES_NAME, fn() => ...);
BaseEventDispatcher::defaultDispatch(BaseEventDispatcher::EVENT_INIT_ROUTES_NAME, null);
```

Eventos predefinidos:

| Evento | Cuándo |
| :-- | :-- |
| `EVENT_INIT_ROUTES_NAME` | Al terminar de registrar todas las rutas |
| `EVENT_ADD_DYNAMIC_TRANSLATIONS_NAME` | Tras cargar las traducciones dinámicas desde BD |
| `EVENT_CLI_ROUTE_NOT_FOUND_NAME` | Cuando una acción CLI no resuelve |

Los mappers disparan automáticamente `saving`/`saved`/`updating`/`updated` usando
el nombre de su clase como contexto (ver [06-orm-mappers.md](./06-orm-mappers.md)).

Los **contextos** agrupan eventos por dominio y evitan colisiones de nombres.

## Otras utilidades del núcleo

| Clase | Para qué |
| :-- | :-- |
| `PiecesPHP\Core\Http\HttpClient` | Cliente HTTP del framework |
| `PiecesPHP\Core\Http\FreezeRequest` | Congelar/reproducir un request |
| `PiecesPHP\Core\Cache\CacheControllersManager` | Caché de respuestas de controlador por criterios |
| `PiecesPHP\Core\Importer\*` | Importación con schema, campos y colecciones |
| `PiecesPHP\Core\Sitemap\*` | Generación de sitemap |
| `PiecesPHP\Core\PDFManager` | PDFs (mPDF) |
| `PiecesPHP\Core\Mailer` / `MailjetHandler` / `Email\Mailgun` | Correo |
| `PiecesPHP\Core\Forms\{FileUpload, FileValidator, UploadedFileAdapter}` | Subida y validación de archivos |
| `PiecesPHP\Core\Helpers\Directories\*` | `DirectoryObject`, symlinks y borrado seguro. `ProtectFileMiddleware` se movió a `PiecesPHP\Core\Statics` (alias en el nombre viejo) |
| `PiecesPHP\Core\Statics\*` | `ServerStatics`, `ProtectFileMiddleware` y `ProtectedUploads`: la protección de las subidas por el sufijo `.protected` (lote 4b; guía en `source-docs/…/protected-files.md`). Tarea: `bin/cli statics-protect-migrate`. La Salud cuenta lo que falta por migrar leyendo solo `PublicationMapper::PUBLIC_VISIBILITY_FIELDS`: **un campo nuevo en `isVisibleToPublic()` va también en esa constante**; la migración carga la publicación entera |
| `PiecesPHP\Core\FlashMessages` | Mensajes flash (`set_flash_message()`, `get_flash_messages()`) |

## Pruebas

Ver `.agents/context/21-pruebas-y-puertas.md` y
`source-docs/project/docs/piecesphp/new-features/unit-testing.md`.
Se ejecutan como acciones CLI, p. ej.:

```bash
bin/cli unit-tests:core/http-client
bin/cli unit-tests:core/helpers-directories
```

## Verificación de integridad

```bash
bin/cli verify-integrity
```

`Terminal\Tasks\VerifyIntegrityTask`. Detecta **docblocks sin cerrar** y **funciones o
métodos que han desaparecido**, comparando contra `files/dev/integrity-signatures.json`.
Sale con código 1 si algo falla, para CI.

Comprueba **dieciséis** cosas, numeradas en `VerifyIntegrityTask::run()` —que es la fuente—:
docblocks sin cerrar, firmas desaparecidas, que **toda clase bajo una raíz PSR-4 se llame como
su ruta manda y se pueda cargar**, que el núcleo **no ECLIPSE una clase de ningún paquete
`piecesphp/*`**, y doce más. La lista entera, con lo que motivó cada una, está en
`.agents/context/21-pruebas-y-puertas.md`; **no se duplica aquí para que no vuelva a quedarse
corta.**

El eclipse es el que menos se sospecha y el más difícil de ver: PSR-4 resuelve por prefijo
más largo, los paquetes registran `PiecesPHP\` y el proyecto `PiecesPHP\Core\`, así que
cualquier clase que el núcleo declare bajo ese namespace gana **siempre y en silencio**.
Los eclipses aceptados viven en `VerifyIntegrityTask::KNOWN_ECLIPSES` con su razón y la
condición que los retira; uno que no esté ahí hace fallar la tarea, y una entrada de ahí
cuyo eclipse ya no exista, también.

Cubre un hueco real: ni un docblock sin cerrar ni un `namespace` perdido son errores de
sintaxis, así que `php -l` los da por buenos. Ver `.agents/context/21-pruebas-y-puertas.md` y, para lo que la
puerta **no** atrapa, `.agents/context/18-siguientes-ventanas.md` (T10).

## Recorrido de rutas — la puerta que sustituye al paseo humano

```bash
bin/cli route-inventory                                       # inventario, del propio framework
bin/walk-routes --base=https://85.localhost/vicsen/piecesphp/src
bin/walk-routes --base=… --no-assets                          # solo rutas
bin/walk-routes --base=… --json=salida.json
```

**Existe porque el propietario no debe encontrar fallos haciendo clic**, y porque un paseo
humano **no mira los assets**: una imagen que revienta no rompe la página, solo deja un
hueco. Ahí vivían las nueve llamadas deprecadas que tumbaban `img-gen`.

- El inventario sale de `get_routes()`, **no de una lista escrita a mano**: una lista a mano
  envejece en silencio y deja de cubrir justo lo que se acaba de añadir.
- **SOLO GET**, y descarta por nombre **y** por URL lo que declare
  `files/dev/forbidden-routes.json`: `-actions-`, `-add`, `-edit`, `-delete`, `delete`,
  `destroy`, `remove` o `logout`, **aunque esté declarado como GET**. No escribe nada.
  Ese archivo tiene además un bloque `allow` que **gana** sobre los patrones, para las rutas
  cuyo nombre parece de escritura y no lo es —`-forms-add`, `-forms-edit` y
  `actions-logs-`, que son vistas—. Cada excepción lleva su razón escrita y
  `verify-integrity` falla si libera algo que no sea GET o si no la trae. Ver T100.
- Recorre después **los assets** que aparecen en las páginas visitadas. Hasta T102 esta
  línea decía «todos» y era falsa: el extractor solo aceptaba comillas dobles y los
  ayudantes del framework emiten simples, así que **no pidió un solo `.css` ni `.js`** en
  toda la campaña. Hoy acepta las dos comillas y descarta los dominios de terceros.
- **Con sesión**: exporta `PCSPHP_WALK_USER` y `PCSPHP_WALK_PASS` antes de llamarlo. Hace
  `POST /users/login/` y manda el JWT en la cabecera `JWTAuth`. **Las credenciales no se
  escriben en ningún archivo ni entran en el repositorio.** Sin ellas, todo `/admin/*`
  responde 302 y el recorrido sigue siendo útil para la zona pública y los assets.
- **Antes de correrlo, vacía el log** para que las entradas que aparezcan sean suyas.
- **Para comprobar que una respuesta ejecutó el ORM de verdad**, buscar
  `systemApprovalStatus` en el cuerpo: ese campo **no existe en ninguna tabla** y solo
  aparece si `fieldsToSelect()` pasó por `BaseEntityMapper::__callStatic`. Un 200 no
  prueba que se consultara nada; ese campo sí.
- Sale con código 1 si alguna ruta o asset no dio 2xx.

**Lo que NO cubre, y hay que decirlo**: las rutas que exigen parámetros no se piden, porque
habría que inventar valores. Son 45 de 347. El recorredor las lista como omitidas con esa
razón, nunca en silencio.

## Comprobación previa a actualizar

```bash
bin/cli scan-invalid-utf8                 # solo informa, no escribe
bin/cli scan-invalid-utf8 table=usuarios  # una tabla
bin/cli scan-invalid-utf8 limit=50000     # más filas por tabla
```

`Terminal\Tasks\ScanInvalidUtf8Task`. **De SOLO LECTURA.** Busca UTF-8 inválido en las
columnas de texto de la base de datos y sale con código 1 si encuentra alguna.

**VIAJA CON EL FRAMEWORK como comprobación previa a actualizar.** Desde que los sitios de
codificación llevan `JSON_THROW_ON_ERROR`, un texto con UTF-8 inválido deja de servir un dato
ligeramente mal y pasa a **cortar la petición con un 500**. Cualquier despliegue congelado que
vaya a descongelarse debería correr esto **antes**, no después.

La comprobación se hace con `mb_check_encoding()` y no en SQL a propósito: quien tiene que
aceptar el dato es PHP, así que preguntárselo a PHP es la única respuesta que vale.

## Sincronización de registros OTP

```bash
bin/cli sync-otp-records            # solo informa
bin/cli sync-otp-records apply=yes  # aplica
```

`Terminal\Tasks\SyncOTPRecordsTask`. Crea los registros OTP que falten, uno por usuario y
método. **Por defecto no escribe nada.**

Vivía dentro del registro de rutas, que corre en cada petición: dos barridos sobre la tabla
de usuarios por carga de página. **No la llames desde una petición.**

## Análisis estático

```bash
bin/phpstan            # config en bin/phpstan.neon y bin/phpstan.services.neon
```

Resultados en `PHPStanResult.txt` y `PHPStanResult.Summary.txt` (generado por
`bin/phpstan-process-result.php`). Hay extensiones propias en
`Core/PHPStan/` (p. ej. `SystemDynamicFunctionReturnTypeExtension`).

`bin/phpstan` analiza **solo PHP 8.5**: una pasada con `phpVersion` fijo en 80500, derivado del `.neon` (ADR 0020;
antes eran dos pasadas, 8.4 y 8.5, con su unión). **Nunca un rango**: un rango reporta la intersección de las
versiones y ciega las deprecaciones de la más nueva. Carga `phpstan/phpstan-deprecation-rules`. La línea base vive en
`PHPStanResult.Summary.baseline.txt`: es **detector de regresión, no meta a cero**.

> **La cifra visible no es el total.** Los `ignoreErrors` silencian unas tres veces más
> errores de los que se ven. Antes de concluir que algo «está limpio», comprueba si no
> está simplemente suprimido — la auditoría de las entradas estaba en el `18`, que salió del árbol
> el 2026-10-08: se lee en git (`../rules/60-estado.md`, «Citas al pasado»).

## Refactor automatizado

```bash
bin/rector             # config en bin/tools/refactorization/Rector.php
```

Emite al nivel del **piso** (`phpVersion(PhpVersion::PHP_84)`) aunque detecte hasta 8.5,
para no introducir sintaxis que rompa en la versión mínima soportada.

> ### ⚠️ Rector NO analiza las vistas, y no porque sea seguro hacerlo ahí
>
> `Rector.php` construye su lista de archivos leyendo las rutas `project://` de
> **`PHPStanResult.txt`**: solo mira archivos que PHPStan reportó con errores.
>
> Y los errores de las vistas están silenciados por un `ignoreErrors` —el mayor de
> todos, ~1.350 errores— porque las vistas reciben sus variables por `extract()` y
> PHPStan no puede seguirlas. **Como no se reportan, no entran en `PHPStanResult.txt`, y
> Rector nunca las ve.**
>
> El resultado hoy es que ninguna regla peligrosa toca vistas. Pero eso es una
> coincidencia de la cadena de herramientas, **no una garantía**: si algún día se levanta
> ese `ignoreErrors`, Rector empezará a ver exactamente los archivos donde `extract()`
> hace inservible su análisis de alcanzabilidad, y reglas como
> `RemoveUnusedVariableAssignRector` propondrán borrar variables que sí se usan.
>
> Si eso ocurre, hay que añadir `src/app/view` y `**/Views` al `skip()` de Rector
> **antes** de volver a ejecutarlo.

También conviene saber que `AppHelpers.php` y `Utilities.php` están en el `skip()` por
diseño: son los dos archivos más grandes y su revisión es manual.
