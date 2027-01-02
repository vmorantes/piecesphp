# Uso de la Terminal en PiecesPHP

## Introducción
Puedes ejecutar tareas administrativas y de mantenimiento desde la terminal usando el CLI de PiecesPHP. Estas tareas están orientadas a la gestión del framework y requieren permisos de usuario root en el sistema PiecesPHP.

---

## Instrucciones básicas

Desde la raíz del repositorio, ejecuta:

```bash
bin/cli <acción> [parámetro=valor ...]
```

`bin/cli` es el atajo recomendado: elige el PHP correcto (`php8.5` si existe; con `PCSPHP_PHP_BIN` fijas otro), entra
en `src/` y llama a la forma larga **añadiendo `--local`**, que el CLI necesita para conectar con la base de datos de
la instalación local. La forma larga equivalente es:

```bash
cd src && php8.5 index.php cli --local <acción> [parámetro=valor ...]
```

> Ojo: el `php` a secas del sistema puede ser anterior al piso del framework (`>=8.5 <8.6`) y dar resultados que no
> valen. Usa `bin/cli`.

### En un servidor

En un servidor se publica **el contenido de `src/`**, no el repositorio: la carpeta de la aplicación es la del sitio
(`public_html`, por ejemplo). Ahí no existen `bin/cli` ni `permissions-and-property.sh`. Las órdenes se lanzan desde esa
carpeta, **sin `--local`**, que elegiría la base de datos local:

```bash
cd /ruta/del/sitio/public_html
php8.5 index.php cli <acción> [parámetro=valor ...]
```

Donde esta documentación escribe `bin/cli <acción>`, en un servidor es esa forma. El guion de permisos es
otra cosa: ahí lo lanza root desde el paquete de la versión, fuera del sitio, y no el `permissions.sh` de esa carpeta (ver
[Gestión de Permisos y Propiedad](permissions.md#en-un-servidor)).

### Lanzada como root

Lo que crea root es de root, y el sitio no trabaja como root: después no puede leerlo ni cambiarlo. Por eso, **una orden
lanzada como root trabaja como el dueño de la carpeta de la aplicación** (la que contiene `index.php`), sin configurar nada ni
decir nada. Lo que cree nace con el dueño correcto.

- **Se para, sin haber hecho nada y con código de salida 1**, si no puede saberlo o no puede cambiar: si esa carpeta es de root,
  si su dueño no tiene cuenta en el sistema o si a PHP le faltan las funciones `posix`. El mensaje, por la salida de error, dice
  qué hacer.
- **Con `--as-root` sigue como root**, y avisa de que lo que cree quedará de root. Es para lo que de verdad lo necesite, como leer
  un archivo de `/root`:

  ```bash
  php8.5 index.php cli db-restore file=/root/copia.sql confirm=yes --as-root
  ```

- **Los archivos que nombras en la orden los lee ese usuario**, no root. Uno que solo root puede leer necesita `--as-root`, o
  estar en una carpeta del sitio.
- **Si no la lanza root, nada cambia.**

Es una ayuda contra los accidentes, no una barrera: root está ejecutando un código que el usuario del sitio puede cambiar. Lo
más limpio sigue siendo lanzar las órdenes y el cron **con el usuario del sitio**. Y solo vale para `index.php cli` (y
`bin/cli`): un guion propio que arranca el framework por su cuenta corre con el usuario que lo lance.

### Un guion propio que arranca el framework

Si escribes un guion que incluye el arranque por su cuenta (por ejemplo, una migración que fija
`$_SERVER['HTTP_HOST']` y luego carga `index.php` o `bootstrap.php`), el framework no ve la bandera `--local`. En ese
caso **decide `src/app/config/environment.php`**, igual que en la web: si devuelve `'local'`, el guion trabaja como
local (la base de datos local, los errores en pantalla); si devuelve otra cosa o no existe, trabaja como producción.
Así, el mismo guion se comporta bien en tu máquina y en el servidor. Si quieres forzar el modo local, no lo arranques
por tu cuenta: hazlo una acción de terminal y llámala con `bin/cli`.

---

## ⚡ Orden de Preferencia

Cuando ejecutas un comando en la terminal, PiecesPHP sigue este orden estricto de resolución:

1.  **Rutas del Sistema:** Primero intenta hacer coincidir la acción contra las rutas registradas en el cargador de la aplicación.
2.  **Acciones Personalizadas (`CliActions`):** Si no hay coincidencia en rutas, busca en las acciones registradas mediante `CliActions::make()`.
3.  **Eventos desacoplados:** Si falla lo anterior y hay quien escuche el evento `EVENT_CLI_ROUTE_NOT_FOUND_NAME`, se dispara con el nombre de la acción, en lugar de la lista de acciones. El escuchador que no la atiende termina con `exit(1)`.
4.  **Error:** Si nada de lo anterior responde, muestra el mensaje de error de terminal.

---

## 💻 Autocompletado

PiecesPHP soporta autocompletado nativo para presionar la tecla `TAB` y descubrir comandos. Esto agiliza la escritura y evita errores en la terminal.

**Linux / Mac OS (Bash y Zsh)**
Simplemente ejecuta uno de estos comandos según tu shell para registrar el completador (puedes añadir la carga a tu `.bashrc` o `.zshrc`):
```bash
source bin/pieces-completion.bash
# O para zsh:
source bin/pieces-completion.zsh
```

**Windows**
Para disfrutar del autocompletado en Windows, la opción recomendada y soportada oficialmente es utilizar **Git Bash** o **WSL (Subsistema de Windows para Linux)** y seguir las mismas instrucciones indicadas arriba (usando `bin/pieces-completion.bash`).

---

## 🎨 Salida Inteligente (Salida sin Color)

La clase interna `PiecesPHP\Cli` detecta automáticamente si el comando está siendo redirigido a un archivo (Ej: `bin/cli ... > archivo.txt`) o encadenado en un pipe (`bin/cli ... | grep ...`). 

Cuando detecta la tubería, **limpia los códigos ISO de colores** para evitar que se filtren símbolos de formato (`[0m33`, etc.) en tus archivos de texto.
 
---

## Acciones disponibles

### Todas, de un vistazo

Medido contra `src/app/classes/Terminal/Tasks/` el 2026-10-05 (una acción por archivo de esa carpeta, salvo las
auxiliares abstractas); `seed`, añadida el 2026-10-08. `bin/cli help` da la lista de tu versión; `bin/cli help task=<acción>` filtra por una.
Las acciones de pruebas (`unit-tests:…`, etc.) las enumera `bin/cli gates`, no `help`.

| Acción | Parámetros | Qué hace |
| :-- | :-- | :-- |
| `db-backup` | `gz`, `data`, `routines`, `views`, `definer` (yes/no) | Respalda la base en `dumps/` |
| `db-restore` | `file=<ruta>`, `confirm=yes`, `database=` | **Restaura** un volcado, `.sql` o `.sql.gz` (el de `db-backup`). Destruye los datos de la base destino: exige `confirm=yes`. Para aplicar una actualización de `databases/actualizaciones/`, `db-update` |
| `db-update` | `file=<nombre>`, `apply=yes`, `again=yes`, `from=<n>`, `mark=yes` | Lista (con lo aplicado y lo pendiente), simula, aplica o marca las actualizaciones de la base (`databases/actualizaciones/`). Aplicar y marcar exigen un volcado de la última hora. Ver [10. db-update](#10-db-update) |
| `users-meta-normalize` | `apply=yes` | Reescribe el `meta` de los usuarios que quedó guardado con el formato de MySQL (antes de la 10.21.0) con el del framework. Sin `apply=yes` solo cuenta; aplicar exige un volcado de la última hora. No imprime valores |
| `assistant-bench` | `confirm=yes`, `user=<id>`, `fake=yes` | Pasa el banco de preguntas del asistente del panel (`src/app/classes/PiecesPHP/Mcp/assistant-bench.json`) con ese usuario e imprime cada respuesta, para revisarlas. **Llama al proveedor configurado y gasta**; con `fake=yes`, un proveedor simulado. Solo en local; no viaja en la distribución |
| `bundle` | `app`, `statics`, `all`, `zip` (yes/no) | Empaqueta la app y/o los estáticos en `bundle/` |
| `clean-cache` / `clean-logs` / `clean-all` | — | Fuerza que todos descarguen de nuevo los estáticos (renueva la marca global, borra las imágenes optimizadas y los accesos directos de `server-delegated` que el usuario que la ejecuta pueda borrar) / limpia los logs, **sin borrar los archivos del formato viejo de sesiones caducadas** / las dos |
| `scan-missing-lang` | `--exclude-lang=`, `--exclude-group=` | Informe de traducciones faltantes |
| `scan-invalid-utf8` | `table`, `limit` (def. 5000) | Busca UTF-8 inválido en columnas de texto. Solo lectura. Córrela antes de desplegar |
| `run-cronjobs` / `cronjobs-status` | — | Ejecuta los cronjobs que tocan / muestra franja, último éxito, intentos y último error (solo lectura) |
| `process-queue` | `--limit` (def. 60) | Worker de la cola |
| `public-site-inbox` | `check=yes` | Publica el diseño que espera en las carpetas de entrega. Apagada de fábrica; va en el programador de tareas. Ver [Sitio público](../new-features/sitio-publico.md) |
| `scheme-create` | `module=<Nombre>\|all`, `output=` | **Emite** el `CREATE TABLE` de los mappers del módulo, padres antes que hijas. No lo ejecuta |
| `scheme-drop` | `module=<Nombre>\|all`, `output=` | **Emite** el `DROP TABLE`, hijas antes que padres. No lo ejecuta |
| `seed` | `module=<Nombre>\|all`, `cantidad=<n>`, `escribir=yes`, `limpiar=yes` | Siembra datos de prueba en la base **local**. Sin `escribir=yes` ni `limpiar=yes` **solo simula**; escribir y limpiar van con `module=all`. Ver [Datos de prueba](../new-features/datos-de-prueba.md) |
| `verify-integrity` | `update-snapshot`, `list-narrative` | Las comprobaciones estructurales del repositorio (las que lista `bin/cli verify-integrity`) |
| `gates` | `only=<trozo>`, `with=external` | Corre **todas** las suites de pruebas y falla si alguna no corrió. `with=external` incluye las que salen a la red o envían correo. Con un argumento que no conoce, o con un valor que no le vale, no corre nada: dice cuál es y sale con 2 |
| `snapshot` | `label=`, `compare=a,b`, `dir=` | Foto de la base y del árbol, y su diferencia |
| `route-inventory` | `output=` (def. `files/dev/route-inventory.json`) | Vuelca en JSON las rutas registradas. Solo lectura |
| `generate-app-key` | — | Crea el llavero con una clave nueva, solo si no hay ninguno. Nunca imprime la clave, solo su huella. Ver [La clave de la aplicación](../new-features/clave-de-la-aplicacion.md) |
| `app-key-status` | — | Dice si el servidor web usa la misma clave que la terminal. Solo lectura; sale con 0 si está confirmada. Ver [Comprobar que la web la lee](../new-features/clave-de-la-aplicacion.md#comprobar-que-la-web-la-lee) |
| `sync-otp-records` | `apply=yes` | Crea los registros OTP que falten. Sin `apply=yes` solo informa |
| `statics-protect-migrate` | `--dry-run` (def.), `--run`, `--revert` | Aplica a `uploads/` la protección por sufijo (ver [Archivos protegidos](../new-features/protected-files.md)) |
| `repair-escaped-text` | `apply=yes` | Deshace una vez el escape que `piecesphp/database` 4 guardaba en el texto. Sin `apply=yes` solo cuenta; para aplicar exige un volcado de la última hora |
| `fix-webm-duration` | `--updir=`, `--glob=`, `--force`… | Repara la duración interna de archivos WebM con FFmpeg |
| `db-backup-rotate` | `apply` (yes/no, def. no), `dir=` (solo pruebas) | Aplica la conservación de respaldos de la política: sin `apply=yes` enseña qué se conserva y qué se borraría |
| `mail-doctor` | `horas=<n>`, `smtp=yes` | Dice si el correo puede salir de la instalación y por dónde. **No envía nada.** Sin `smtp=yes` no toca la red; con él abre una conexión al SMTP configurado y la corta sin enviar |
| `mail-demo` | — | Manda un correo de cada plantilla del catálogo a la bandeja de pruebas. Solo en una instalación `local` y solo si la entrega efectiva es «Retenido»; si no, se niega |
| `organizations-assign-codes` | — | Pone el código público a las organizaciones que no lo tienen. Idempotente |
| `profiles-create-missing` | `confirm=yes` | Enumera los usuarios cuyo tipo lleva perfil y no lo tienen; con `confirm=yes`, se lo crea a cada uno. Para correrla una vez al actualizar desde una versión que los creaba en cada petición |
| `system-alerts` | — | Enumera los avisos del sistema activos, con su gravedad y si están ocultos. Solo lectura |
| `version` | — | Imprime la versión de la instalación, su fecha y el commit del que salió, con su fuente |
| `version-stamp` | `commit=<40 hex>` | Escribe el sello de despliegue con el commit, para instalaciones sin `.git`. Sale con 1 si el hash no es válido o no hay ninguno |
| `clone-compare` | `ruta=`, `framework=`, `contra=`, `salida=`, `detalle=yes` | Compara un proyecto hecho a partir del framework con el framework, archivo por archivo, y dice de qué versión partió. Solo lectura. Ver [11. clone-compare](#11-clone-compare) |
| `clean-test-configs` | `apply=yes`, `key=<nombre>` | Retira las configuraciones de prueba (las que empiezan por el prefijo de prueba). Sin `apply=yes` solo las enumera |
| `settings-migrate-extra-scripts` | — | Pasa los «Scripts adicionales» de Identidad y SEO a la pantalla «Scripts» y retira las opciones viejas. Se puede repetir: la segunda vez no hace nada |
| `sessions-revoke-all` | `confirm=yes` | **Cierra las sesiones de todos los usuarios**. Exige `confirm=yes` |
| `data-transfer-import` | `definition=`, `file=`, `as-user=`, `credentials-out=`, `dry-run=yes` | Importa un `.xlsx` o `.csv` con un importador registrado; todo o nada. Con `dry-run=yes` valida sin guardar |
| `help` | `task=<acción>` | Lista las acciones disponibles (o solo la indicada) |

Las que siguen se detallan con ejemplo.

### 1. db-backup
Respalda la base de datos por defecto.

**Parámetros:**

- `gz` (yes|no) — Define si el respaldo se comprime en gzip. Por defecto: yes.
- `data` (yes|no) — Incluir datos de las tablas (registros). Por defecto: yes.
- `routines` (yes|no) — Incluir rutinas guardadas (funciones y procedimientos). Por defecto: yes.
- `views` (yes|no) — Incluir la estructura de vistas de BD. Por defecto: yes.
- `definer` (yes|no) — Incluir la etiqueta de DEFINER de MySQL/MariaDB en las sentencias de los objetos. Por defecto: no.

**Ejemplo:**
```bash
bin/cli db-backup gz=yes
```

**Restaurar:** `bin/cli db-restore file=<volcado.sql o volcado.sql.gz> confirm=yes` (ver la tabla de abajo).

**Contra una base de una versión anterior** (antes de aplicar sus actualizaciones), `db-backup`, `db-update` y
`db-restore` arrancan sin leer al usuario y sin cifrar las claves de servicios guardadas en claro: el respaldo sigue
sirviendo para volver atrás. Las demás órdenes necesitan la base al día (`bin/cli version` lo comprueba). Si un proyecto
añade un middleware a la ruta de una de estas tres, esa vuelve a arrancar como las demás.

> **AVISO — copias anteriores a esta versión NO restauran las contraseñas.** La base restaurada
> dejaría a todos los usuarios sin poder entrar. Si necesitas restaurar una copia de ese tipo,
> pide el procedimiento de recuperación a quien mantiene el framework.

---

### 2. bundle
Empaqueta la aplicación y/o los archivos estáticos.

**Parámetros:**

- `app` (yes|no) — Solo carpeta app. Por defecto: no

- `statics` (yes|no) — Solo carpeta statics (sin filemanager, uploads ni plugins). Por defecto: no

- `all` (yes|no) — app y statics. Por defecto: no

- `zip` (yes|no) — Define si solo copia los archivos o los comprime como zip. Por defecto: no

**Ejemplo:**
```bash
bin/cli bundle all=yes zip=yes
```

---

### 3. clean-cache
Fuerza la limpieza de caché de archivos estáticos mediante la renovación del token.

**Parámetros:**

- N/A

**Ejemplo:**
```bash
bin/cli clean-cache
```

---

### 4. clean-logs
Limpia los archivos de logs: errores, deprecaciones, logs antiguos, anotaciones de traducciones faltantes y el
registro de sesiones caducadas (`app/logs/expired-sessions.log` y su rotado).

**Borra solo lo que crea el framework**, por su nombre. Lo ajeno se queda y la orden dice cuántos archivos son. Una carpeta que es un enlace no se
vacía, y también lo dice.

**No borra los `.json` del formato viejo** de `app/logs/expired-sessions/`: los cuenta y avisa de que
**contienen datos de sesión**, para que usted decida. La carpeta se retira sola cuando queda vacía. (Hasta la `v8.0.0` sí los
borraba; ver el `CHANGELOG`.)

**Parámetros:**

- N/A

**Ejemplo:**
```bash
bin/cli clean-logs
```

---

### 5. clean-all
Limpia caché y logs en una sola acción.

**Parámetros:**

- N/A

**Ejemplo:**
```bash
bin/cli clean-all
```

---

### 6. scan-missing-lang
Revisa los mensajes faltantes por traducción y genera un archivo con ellos.

Lee el código con PhpParser, que no viene con las dependencias de la aplicación: en tu proyecto, instálalo una vez con
`composer install --working-dir=bin/tools` (el mismo paso que el PHPStan opcional). Sin él, la orden dice que no corre y
por qué.

**Parámetros:**

- `--exclude-lang` — Cadena separada por comas de idiomas a ignorar. Ejemplo: `--exclude-lang=es,en`

- `--exclude-group` — Cadena separada por comas de grupos a ignorar. Ejemplo: `--exclude-group=general,public`

**Ejemplo:**
```bash
bin/cli scan-missing-lang --exclude-lang=es,en --exclude-group=general,public
```

---

### 7. run-cronjobs
Ejecuta todas las tareas programadas (CronJobs) que cumplan su condición de tiempo en el momento de la ejecución.

**Parámetros:**

- N/A

**Ejemplo:**
```bash
bin/cli run-cronjobs
```

---

### 8. process-queue
Procesa las tareas pendientes en la cola de ejecución (tabla `pcsphp_jobs_queue`). Utiliza un sistema de bloqueos (locks) para evitar ejecuciones paralelas excesivas, y **cada trabajo lo toma un solo trabajador**: se marca «en ejecución» con una actualización condicional y, si otro trabajador se adelantó, se salta. Lo terminado de más de 30 días y lo fallido de más de 90 lo borra la tarea diaria «Purgar registros viejos».

**Parámetros:**

- `--limit` (int) — Cantidad máxima de tareas a procesar en esta ejecución. Por defecto: 60.

**Ejemplo:**
```bash
bin/cli process-queue --limit=100
```

---

### 9. help
Muestra la lista de tareas disponibles y su descripción.

**Ejemplo:**
```bash
bin/cli help
bin/cli help task=<acción>   # la descripción de una sola
```

El atajo `h` se retiró en la 8.0.0.

---

### 10. db-update
Aplica a una instalación que ya existe las actualizaciones de la base que trae `databases/actualizaciones/`: tablas
nuevas, columnas, índices. Cada versión que las necesite lo dice en el `CHANGELOG`, con el nombre del archivo.

```bash
bin/cli db-update                                             # lista: aplicada, marcada o pendiente, y cuántas faltan
bin/cli db-update file=2026-11-13-consumo-de-la-ia            # SIMULA: cuenta las sentencias y enseña cada una
bin/cli db-backup                                             # aplicar o marcar exige un volcado de la última hora
bin/cli db-update file=2026-11-13-consumo-de-la-ia apply=yes  # aplica y la registra
bin/cli db-update file=2026-11-13-consumo-de-la-ia apply=yes from=3   # sigue desde la 3.ª, tras corregir un fallo
bin/cli db-update file=2026-11-13-consumo-de-la-ia mark=yes   # la registra SIN ejecutar: ya estaba aplicada a mano
```

- `file=` es el **nombre** de un archivo de esa carpeta, con o sin `.sql`; nunca una ruta (una con `/`, `\` o `..` se
  rechaza sin leer nada).
- Sin `apply=yes` no toca la base. Con él, y sin un volcado de la última hora en `dumps/`, tampoco: lo dice y sale con 1.
- **Registra lo aplicado** (desde la 10.43.0) en la tabla `pcsphp_db_updates`: nombre, sha1 del archivo, cuántas
  sentencias, cuándo y cómo (`aplicada` o `marcada`). Si falta, la crea al aplicar o marcar la primera vez; listar no la
  crea. El listado dice de cada una si está aplicada, marcada o pendiente, y avisa si el archivo cambió desde que se
  registró.
- Una ya registrada **no se vuelve a aplicar** ni a marcar: lo dice; `again=yes` lo fuerza.
- Aplica cada sentencia por separado y dice `OK` o `FALLO`. **Para en la primera que falla**: no ejecuta las siguientes,
  no registra el archivo y sale con 1. Las anteriores quedan aplicadas (MySQL no deshace un `ALTER`): corrige lo que
  falló y sigue con `from=<n>` (la sentencia por la que seguir, 1 = la primera); al terminar sin fallos, registra el
  archivo entero.
- **`mark=yes`** registra el archivo como `marcada` sin ejecutar nada. Es para una instalación que aplicó esas
  actualizaciones a mano antes de que existiera el registro: compruébalo antes (por ejemplo, la tabla o la columna que
  añade ya están); marcar una que no está aplicada esconde un fallo.
- A diferencia de `db-restore`, no deja el rastro de «base restaurada» que leen las herramientas de desarrollo.

---

### 11. clone-compare
Compara un proyecto que nació de PiecesPHP con el framework, archivo por archivo, para saber de qué versión partió y qué
cambió. Sirve para preparar la actualización de un proyecto antiguo. **Solo lee**: no escribe en el proyecto ni en el
framework, y nunca enseña el contenido de un archivo, solo rutas y cifras (un proyecto tiene configuración y claves).

Se ejecuta desde un repositorio git del framework con sus etiquetas (las versiones `v*`) y apunta a la raíz del proyecto:

```bash
bin/cli clone-compare ruta=/var/www/html/mi-proyecto
bin/cli clone-compare ruta=/var/www/html/mi-proyecto salida=/home/yo/comparacion.json detalle=yes
bin/cli clone-compare ruta=/var/www/html/mi-proyecto contra=v10.0.0
```

| Parámetro | Qué hace |
| :-- | :-- |
| `ruta=` | La raíz del proyecto (obligatorio) |
| `framework=` | La raíz del repositorio git del framework. Por omisión, el de esta instalación |
| `contra=` | La versión contra la que se compara. Por omisión, la «más parecida» (abajo) |
| `salida=` | Un archivo `.json` con el informe completo. No puede estar dentro del proyecto |
| `detalle=yes` | Lista en pantalla las rutas de cada grupo; sin él, solo las cifras |

**De qué versión partió.** Da dos respuestas, porque un proyecto que se actualizó a mano copiando archivos no tiene una
sola:

- **nacimiento**: la versión con la que comparte más rutas (los mismos archivos, aunque cambiaran). Es la versión de la que
  nació. Si varias versiones tienen el mismo árbol de archivos, empatan, y el informe lo dice;
- **más parecida**: la versión con más archivos idénticos. Es de la que más copió, y contra la que se compara si no das
  `contra=`.

Además, para cada archivo dice la **versión más reciente que lo tiene idéntico** (o ninguna, si es propio del proyecto o lo
cambió), y cuántos archivos hay de cada versión. Un archivo que no cambió en años sale con la última versión que lo
conserva igual, no con la que se copió.

**Los grupos.** Cada archivo del proyecto y de la versión comparada cae en uno:

| Grupo | Qué significa |
| :-- | :-- |
| `igual` | El mismo contenido (los finales de línea de Windows no cuentan, en ninguno de los dos lados: las versiones 7.x del framework se guardaron con ellos) |
| `igual-nivel-1` | Igual salvo espacios al final de las líneas o líneas en blanco al final del archivo |
| `igual-nivel-2` | Solo PHP: igual salvo comentarios y espacios |
| `modificado` | Cambió |
| `solo-framework` | Está en el framework y no en el proyecto (borrado, renombrado o nuevo después) |
| `solo-framework-no-viaja` | Lo mismo, pero el framework no lo entrega a los proyectos: no le falta nada |
| `solo-proyecto` | Es del proyecto, o un archivo del framework que se movió de sitio |

En pantalla salen las dos respuestas, el resumen, los diez módulos con más cambios y las cinco versiones de las que más
archivos conserva. El JSON trae además la lista de rutas de cada grupo, el reparto por módulo y la versión de cada archivo.

!!! warning "Lo que no ve"
    - Si el proyecto es un repositorio git, solo mira lo versionado y lo nuevo que su `.gitignore` no ignora; si no lo es,
      todo el disco. Nunca mira las dependencias (`src/vendor`, `node_modules`), las cachés, los registros, las subidas,
      los respaldos ni `secure-keys/`.
    - Un archivo movido de carpeta sale dos veces: en `solo-proyecto` y en `solo-framework`.
    - Que un archivo sea idéntico a una versión no dice quién lo copió de quién: a veces el framework tomó código de un
      proyecto.
    - No lee `.gitattributes`: un archivo que tu proyecto guarda con otros finales de línea a propósito puede salir en
      `igual-nivel-1` aunque sea igual.
    - Lo que no se puede leer por permisos sale aparte (`ilegibles` en el JSON) y no cuenta en ningún grupo.
    - Cada archivo se lee entero: uno enorme fuera de las carpetas excluidas puede agotar la memoria de PHP.

---

## Programación de Tareas (Desarrollo)

### CronJobs
Las tareas se definen usando la clase `PiecesPHP\Terminal\CronJobTask` y se registran típicamente en `src/app/config/extensions/cronjobs.php`.

**Ejemplo de definición:**
```php
CronJobTask::make('Limpieza diaria', function() {
    // Lógica de la tarea
    return ['success' => true, 'message' => 'Limpieza completada'];
})->dailyAt("03:00")->addCronJob();
```

### Colas (Queues)
El sistema de colas permite ejecutar procesos pesados de forma asíncrona.

1. **Definir Handler:** Registrado en `src/app/config/extensions/queues.php`.
```php
QueueTask::make('enviar-email', function($data) {
    // Lógica usando $data
    return QueueHandlerResponse::success();
})->addQueueHandler();
```

2. **Despachar Tarea:** Desde cualquier parte de la aplicación.
```php
QueueTask::dispatch('enviar-email', ['to' => 'user@example.com', 'template' => 'welcome']);
```

3. **Ejecución:** la drena cada minuto el cronjob del sistema «Procesar la cola» (`src/app/core/extensions/cronjobs.php`), con la única línea de `crontab` de la instalación (ver [CronJobs](../new-features/cronjobs.md)). No hace falta otra. A mano: `bin/cli process-queue`. Dos ejecuciones a la vez no procesan el mismo trabajo, y un proceso muerto a mitad no atasca la cola: el trabajo que lleva más de 30 minutos en `running` vuelve a `pending` en la siguiente pasada, o a `failed` si ya agotó sus intentos (ver [Colas](../new-features/queues.md)).

---

## 🛠️ Acciones CLI Personalizadas (Custom Actions)

PiecesPHP permite registrar tus propias acciones de terminal mediante la clase `PiecesPHP\Terminal\CliActions`. Esto es ideal para integrar scripts de mantenimiento, migraciones o **motores reactivos**.

### Registro de una acción
Típicamente se definen en `src/app/config/extensions/cli-actions.php`:

```php
use PiecesPHP\Terminal\CliActions;
use React\EventLoop\Loop;

// Ejemplo de un loop reactivo (ReactPHP)
CliActions::make('mi-motor', function ($args) {
    
    echoTerminal("Iniciando motor reactivo...");
    
    Loop::addPeriodicTimer(1.0, function () {
        echoTerminal("Revisando tareas...");
    });
    
    Loop::run();
    
})->setDescription('Ejecuta un motor reactivo')->register();
```

### Ejecutar Acción
```bash
bin/cli mi-motor
```

El framework primero prefiere las acciones mediante el sistema de rutas. Pero si no se encuentra la acción, buscará en las acciones personalizadas (cli-actions).

---

## Notas y advertencias

- Algunas tareas requieren permisos de usuario root PiecesPHP.
- Los respaldos de base de datos se guardan en la carpeta `dumps` y los bundles en la carpeta `bundle`.
- Los parámetros pueden ser escritos en mayúsculas o minúsculas, pero se recomienda usar minúsculas.
- Si tienes dudas sobre los parámetros de una acción, ejecuta `bin/cli help`.
