# 01 — Visión general

## Qué es

**PiecesPHP** es un framework/plataforma PHP propio (autor: Vicsen Morantes,
`sir.vamb@gmail.com`) para construir aplicaciones web administrativas multi-idioma
sobre stack LAMP. No es una librería genérica: es *a la vez* el framework y una
aplicación base con un conjunto grande de módulos de negocio ya construidos
(usuarios, publicaciones, noticias, documentos, convocatorias, organizaciones,
formularios, reportes, GeoJSON, newsletter, etc.).

La forma correcta de pensarlo: **un monolito modular MVC con un núcleo propio
montado encima de Slim 4**.

- Repo público de referencia: <https://github.com/vmorantes/piecesphp>
- DeepWiki: <https://deepwiki.com/vmorantes/piecesphp>
- Versión en código: `APP_VERSION` y `APP_VERSION_DATE` en `src/app/core/bootstrap.php:211-219` (se leen ahí: una cifra
  copiada aquí se pudre).

## El principio que hay que saber antes de tocar nada: EL FRAMEWORK SE AUTOINICIALIZA

**PiecesPHP es una plantilla que se clona**, y de ahí sale una decisión de arquitectura que
explica media base de código:

> **La CLI es una caja de herramientas, NO un desplegador obligatorio.** Un despliegue
> clonado tiene que arrancar solo, sin que nadie ejecute una lista de tareas.

Por eso hay funcionalidades que **materializan sus datos de arranque al usarse**: la
configuración SEO de cada idioma activo se crea al pintar su vista, las filas del segundo
factor se crean al activarlo, y así. **No son efectos laterales ni descuidos: son el camino
de activación.** Escriben una vez y convergen.

El límite está en la dirección: **materializar va en los caminos de ESCRITURA, nunca en los
de LECTURA**, y nunca en una ruta alcanzable sin autenticar — eso último fue un defecto real
(T3 del documento 18) y se corrigió.

Detalle y consecuencias prácticas en [12-convenciones.md](./12-convenciones.md).

## Stack

| Capa | Tecnología |
| :-- | :-- |
| Lenguaje | PHP `>=8.5 <8.6` (`src/composer.json`; `php` a secas en esta máquina es 8.1.34, usa `bin/cli`) |
| HTTP / routing | Slim 4 (`slim/slim`, `slim/psr7`) + capa propia `PiecesPHP\Core\Route*` |
| DI | `PiecesPHP\Core\Routing\DependenciesInjector` (PSR-11) |
| Base de datos | MySQL/MariaDB vía PDO; ORM propio (`piecesphp/database`) |
| Vistas | PHP plano (`require` + `extract`) vía `BaseController::render()` |
| Frontend | jQuery + Fomantic/Semantic UI, DataTables, SASS, TypeScript, Gulp 5 |
| Build | Gulp (`src/gulpfile.js`), `npm`/`pnpm` |
| Servidor | Apache (`src/.htaccess` hace el rewrite y las cabeceras de seguridad) |

### Paquetes propios (Composer, `piecesphp/*`)

`piecesphp/database` (ORM/ActiveRecord/EntityMapper), `piecesphp/datastructures`,
`piecesphp/geojson`, `piecesphp/html`. Viven en `src/vendor/` — **no** se editan
desde este repo.

### Dependencias externas relevantes

`mpdf/mpdf` (PDF), `phpoffice/phpspreadsheet` (Excel), `phpmailer/phpmailer`,
`studio-42/elfinder` (gestor de archivos), `spatie/url`, `pragmarx/google2fa`
(OTP/2FA), `openai-php/client`, `php-ffmpeg/php-ffmpeg` (conversión de audio de
`FfmpegAudioAdapter`), `guzzlehttp/guzzle` (también Azure Blob, por REST, desde la 9.2.0),
`react/event-loop` (acciones CLI reactivas). `scssphp/scssphp`,
`php-ffmpeg-video-streaming` y el SDK de Azure Storage salieron en la 9.2.0 (P227, P228).

## Requisitos de entorno

- **PHP 8.4.1 – 8.5** con: `openssl, pcre, hash, session, json, pdo, pdo_mysql, mysqli,
  pdo_sqlite, sqlite3, xml, xsl, xmlwriter, xmlreader, ctype, mbstring, fileinfo,
  gd, zip, curl`.
    - El `.1` del piso lo impone Symfony 8.1, que exige `>=8.4.1`.
    - **Ubuntu 24.04 LTS trae 8.3 por defecto**, así que hace falta el repositorio de
      ondrej. Ver `general.md`.
- Composer, Node 22.x LTS (recomendado 22.12.0, vía fnm), npm, Gulp CLI, TypeScript.
- Apache con `rewrite`, `headers`, `ssl` habilitados.
- Ver `source-docs/project/docs/piecesphp/content/general.md` para el despliegue
  completo paso a paso, y `.../permissions.md` para permisos de archivos
  (un solo guion, ADR 0106; `2775`/`664` solo si la web corre con OTRO usuario; en HestiaCP, `755`/`644`; **nunca 777**).

## Ramas Git

| Rama | Uso |
| :-- | :-- |
| `dev` | La única rama de trabajo; también el rediseño de la `10.0.0` (P241 a, 2026-10-28) |
| `master` | Recibe las pre-versiones etiquetadas; solo avanza (ADR 0019) |
| `last-stable` | **La última versión estable etiquetada**: la que se descarga para desplegar; solo avanza (ADR 0019) |

Medido el 2026-10-28 con `git branch --list`: no hay más ramas locales.
| ~~`updagre-to-php84`~~ | Marcador vacío, 0 commits por delante de `dev`. Retirar |
| `upgrade-to-php85` | Migración al rango 8.4.1–8.5. **Ejecutada** el 2026-08-20, mergeada a `dev` |

Flujo habitual (documentado en `IGNORE.md`): se trabaja en `dev` y se mergea hacia
las ramas temáticas (`git checkout <rama> && git merge dev`), y finalmente
`master` y `last-stable`. Hay tres remotos (`origin`, `origin2`, `origin3`).

**Política del PROPIETARIO (2026-09-14):** el resto de ramas son de trabajo, y **ninguna rama se
crea sin su permiso**. En los cuatro paquetes `piecesphp/*`, `master` es su estable y pueden
tener las ramas que quieran. Ver `.agents/rules/30-protocolo-coder.md`, «Ramas».

## Documentación existente en el repo

- `source-docs/project/docs/` — documentación MkDocs (fuente en Markdown). La
  sección `piecesphp/` es la más útil: `structure.md`, `routing.md`, `mappers.md`,
  `permissions.md`, `terminal.md`, `gulp.md`, `general.md` y `new-features/`
  (cronjobs, colas, eventos, http-client, freeze-request, protected-files,
  database-exporter, unit-testing).
- `CHANGELOG.md` — historial detallado por versión. **Es la mejor fuente para
  saber qué cambió recientemente.**
- `source-docs/api/` — documentación de la API, generada desde `openapi.json` con `bin/api-docs` (la colección de Postman salió el 2026-11-12) (hasta el 2026-09-14 en
  `files/API/`; ADR 0006).
- `.agents/context/21-pruebas-y-puertas.md` — pruebas unitarias/de desarrollo (antes
  `files/dev/tests.md`).
- `IGNORE.md` — notas del autor (snippets de comandos). No versionado.
- El trabajo pendiente vive en `.agents/docs/roadmap.md` (hasta la MAJOR) y en
  `.agents/docs/roadmap-posterior/` (después). El `TODO.md` de la raíz se borró el
  2026-09-15 por orden del propietario, que descartó su contenido.

## Estado y trabajo en curso (a la fecha de este documento)

De `IGNORE.md`:

- Módulos marcados como "faltantes por renovar": noticias internas, registro
  fotográfico, formularios, personas, documentos, banner, mensajes, últimos
  movimientos, gestor de archivos.
- Se eliminaron los módulos de chat interno y presentaciones de capacitación.
- `PHPStanResult.txt` / `PHPStanResult.Summary.txt` contienen el análisis estático
  más reciente (se generan con `bin/phpstan`).

> `IGNORE.md` es un bloc de notas local del autor: está en `.gitignore` (línea 19),
> **no se versiona ni se despliega**. Contiene comandos de uso frecuente y
> credenciales personales. Sirve como fuente de contexto sobre el trabajo en curso,
> pero nada de su contenido debe copiarse a archivos versionados.
