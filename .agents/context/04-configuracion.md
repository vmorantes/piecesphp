# 04 — Configuración

Todo vive en **`src/app/config/`**. La configuración se lee y escribe con los
helpers globales `get_config($name)` / `set_config($name, $value)` (y
`Config::get_config()` / `Config::set_config()`).

> Orden efectivo de carga (`src/index.php`, medido el 2026-11-18): `config.php` → `Config::init()` → la siembra de la
> tabla de opciones si está vacía (`SettingsModel::initializateConfigurations()`, ~`:154`) → `final-configurations.php` y
> las **extensiones** (~`:838`) → las rutas (`initRoutes`, ~`:900`) → las **opciones guardadas en la base**, solo las
> declaradas (`SettingsModel::getConfigurations()` + `ConfigOptions::applyDeclared()`, ~`:910-917`, ADR 0055).
> Lo que el usuario cambia en el panel gana sobre el archivo; **una extensión aún no ve las opciones de la base** (H401).
>
> **La tabla de opciones se lee una vez por petición web** (ADR 0080): `SettingsModel` guarda una foto cruda que olvida
> al escribir (`save()`, `update()`, `setConfigValue()`, `deleteConfigValue()`, `cleanAll()`, el `model()` público,
> `forgetCache()`). La terminal y las pruebas leen la base siempre. **Quien escriba `pcsphp_app_config` por otro camino
> llama a `SettingsModel::forgetCache()`** (lo vigila t13 de `core/settings-snapshot`, por tokens, solo en los archivos que
> nombran `SettingsModel`). **Lo que lee, modifica y escribe una opción usa `SettingsModel::readFromDatabase()`**, no
> `getConfigValue()`. La búsqueda es la del ORM: `trim()` del nombre pedido contra `rtrim(nombre guardado, ' ')`.

## Archivos

### `critical-definitions.php`
Primer archivo del arranque, **sin acceso a helpers**. Define la constante array
`CRITICAL_CONSTANTS`. Hoy: `['ORGANIZATIONS_MODULE' => true]`.

### `config.php`
Configuración maestra. Contiene:

- Zona horaria (`date_default_timezone_set('America/Bogota')`).
- `domain`, `domain_protocol`, `base_domain_path`, `base_domain_url`, `base_url`
  (derivados de `$_SERVER`).
- `default_lang` (`es`), `cache_stamp_render_files`.
- `title_app`, `owner`, `keywords`, `description`, `developer`.
- **Paleta y forma** (JCP y JCQ, H106): `main_brand_color`, `second_brand_color`, `third_brand_color`, `data_color_2..5`,
  `theme_font`, `theme_font_size` y `theme_radius` se publican como tokens del tema por `SettingsController::themeTokens()`
  (ver [09-frontend-assets.md](./09-frontend-assets.md)), y lo de fábrica no se publica. `main_brand_color` la lee además
  el correo por PHP; `meta_theme_color` sale en la meta `theme-color` por PHP. Las edita una sola acción,
  `configurations-appearance-colors-save`, que valida todo antes de escribir.
- **Secretos**: `app_key` (usada por `BaseToken` y `BaseHashEncryption`), `CronJobKey` (solo de `secure-keys/`), `Azure`,
  `LabsMobileAPIKey`. En el repo están como `TODO:secret` / placeholders.
- **Lo que tiene pantalla no va en la plantilla** (PO, 2026-12-01, P444; JQV): salen `OpenAIApiKey`, `MistralAIApiKey`,
  `GroqAPIKey`, `translationAI`, `modelOpenAI`, `modelMistral` (su fábrica, `AIGateway::LEGACY_DEFAULT_MODEL_*`; los leen `AIGateway.php:171-172`, la traducción por
  API, que los devuelve, `APIController.php:621-622`, y `AIProviderRegistry.php:287`),
  `osTicketAPI(Key)`, `mailjet`, `hide_app_key_warning` y `accessibility_*` (fábrica en
  `SettingsController::ACCESSIBILITY_FACTORY`). **Se quedan** las visibles de fábrica (`title_app`, `owner`,
  `description`, `keywords`, los colores, `theme_font*`, `theme_radius`) y dos de comportamiento que no pueden salir:
  `check_aud_on_auth` y `translationAIEnable`, porque `get_config()` da `false` tanto si no existe como si se guardó
  `false` (no se distingue la ausencia de un «apagado» del panel). Un clon que conserve las salientes las sigue leyendo.
- **Sin pantalla y sin lector en el framework, útiles para un clon** (PO, 2026-12-01: «no usarse hoy no significa
  inútil»): `LabsMobileAPIKey` y `LabsMobileSendInLocal` (el adaptador `APILabsMobileSMS`, que el framework no llama) y
  `GEO_IP.custom_directory` con su `ini_set`, para la extensión `geoip` (`LogsMapper.php:525`, solo si existe). **Hoy
  GeoIP no funciona aquí**: `php8.5 -m` no la carga y `src/geoip` no existe (H587).
- **Destinatarios de formularios públicos**: `contact_form_recipients` (formulario de contacto) y
  `other_problems_recipients` (correo de «otros problemas» cuando osTicket falta o falla). Lista de
  direcciones, **vacía en el repositorio**. Vacía, no lista o con una dirección inválida: no se envía y queda
  en el log (`ContactFormsController::recipients()`, `UserProblemsController::otherProblemsRecipients()`).
  Nunca una dirección en el código: todo clon la hereda (ruptura 28 del `CHANGELOG`).
- `statics_path` → `src/statics`.
- Un listener de ejemplo sobre `BaseEventDispatcher::EVENT_INIT_ROUTES_NAME`, vacío: se despacha en cada arranque
  (`index.php:924`) y no hace nada.

### `database.php`
Perfiles de conexión multi-grupo:
`$config['database'][GRUPO][driver|db|user|password|host|charset]`.
El grupo por defecto es `'default'`. El archivo bifurca con `is_local()` para
separar credenciales de desarrollo y producción, así que **sin `src/app/config/environment.php` una máquina de desarrollo
usa las credenciales de producción** y no conecta (P58: el entorno sale de ese archivo, no de la cabecera `Host`).
Charset `utf8mb4`.

### `constants.php`
**Banderas de activación de módulos** (`define(...)`) + constantes varias. Las más
importantes:

| Constante | Módulo/uso |
| :-- | :-- |
| `APP_CONFIGURATION_MODULE` | Solo las pantallas de Configuración (`SettingsController.php:5437`, `:5729`): la siembra, el volcado y el aviso de lo no declarado en `index.php` corren siempre (P429 a, JQU) |
| `LOCATIONS_ENABLED`, `LOCATIONS_LANG_GROUP` | Ubicaciones |
| `IMPORTS_MODULE_ENABLED` | Importadores |
| `PIECES_PHP_DYNAMIC_IMAGES_ENABLE` | Imágenes dinámicas |
| `ACTIVE_TIMER` | Temporizadores |
| `FILE_MANAGER_MODULE` | La pantalla del gestor de archivos (elFinder), solo root |
| `FILE_MANAGER_RICH_EDITOR_MODULE` | La capa del editor (explorador y subida desde CKEditor, todos los tipos). Sin declarar, hereda `FILE_MANAGER_MODULE` (`module-constants-defaults.php`, escrito como `if` de dos ramas: dentro de `define()` el Atlas no clasifica la lectura y R4 sube). `FileManagerRoutes::RICH_EDITOR_ENABLE` |
| `PUBLICATIONS_MODULE`, `NEWS_MODULE`, `IMAGES_REPOSITORY` | Contenidos |
| `DOCUMENTS_MODULE_ENABLE` | Documentos |
| `FORMS_MODULE_ENABLE` (+ `_CATEGORIES_`, `_DOCUMENTS_TYPES_`) | Formularios |
| `EVENTS_LOG_MODULE` | Log de acciones |
| `NEWSLETTER_MODULE` | Contactos (antes «Suscriptores») |
| `API_MODULE`, `API_CRONJOBS`, `API_USERS`, `API_REPORTS` | API. `API_USERS` va en `true` en el repositorio del framework y en `false` en lo que se distribuye: lo cambia `bin/make-distribution` |
| `API_TRANSLATION_MODULE`, `API_AI_TRANSLATIONS_ACTIVE` | Traducción por API/IA |
| `ORGANIZATIONS_MODULE` | = `CRITICAL_CONSTANTS['ORGANIZATIONS_MODULE']` |
| `SYSTEM_APPROVALS_MODULE` | Aprobaciones |
| `CONTENT_NAVIGATION_HUB_MODULE` | Hub de contenidos |
| `HOME_IMAGE_BANNER` | Banner de inicio |

Otras: `ADMIN_AREA_PATH_JS`,
`CONNECT_AS_ANOTHER_USER_ID_COOKIE_NAME`/`_GET_PARAM_NAME`,
`ROOT_ORIGINAL_ID_CONFIG_NAME`, `ROOT_ID_AS_CONNECT_CONFIG_NAME`,
grupos de idioma (`ADMIN_MENU_LANG_GROUP`, `GENERAL_LANG_GROUP`, `LANG_GROUP`,
`GLOBAL_LANG_GROUP`, `MAIL_TEMPLATES_LANG_GROUP`, `USER_LOGIN_LANG_GROUP`,
`LOGIN_REPORT_LANG_GROUP`, `MAILING_GENERAL_LANG_GROUP`,
`SUPPORT_FORM_ADMIN_LANG_GROUP`, `CROPPER_ADAPTER_LANG_GROUP`),
constantes de IA (`AI_OPENAI`, `AI_MISTRAL`, `AI_MODELS`, `TRANSLATION_AI_LIST`) y
datos de proyecto: ninguno desde la `9.0.0` (`CURRENCIES` salió sin uso; `PHONE_AREA_CODES` y `NATIONALITIES`, porque
el prefijo telefónico y el gentilicio son datos de cada país: `CountryMapper::phoneCodeOptions()` y `demonymOptions()`).

> **Para desactivar un módulo, se pone su constante en `false`.** La clase
> `<Modulo>Routes` la lee como `const ENABLE = X_MODULE;` y no registra nada.

### `roles.php`
Sistema de permisos. Define `$config['roles']['active']`,
`$config['roles']['types']` (code / name / all / allowed_routes),
`$config['roles']['baseInitialSegmentedPermissions']`
(`generals`, `administratives`, `superiors`), `control_access_login` y `admin_url`.
También fija la fecha mínima de validez de los tokens de sesión con
`SessionToken::setMinimumDateCreated(...)` — **subir esa fecha invalida todas las
sesiones activas.** Ver [05-routing-y-permisos.md](./05-routing-y-permisos.md).

### `routes.php`
Orquestador central. Crea los `RouteGroup` (prefijados con `get_config('prefix_lang')`)
y delega en `XRoutes::routes(...)` / `XController::routes(...)` de cada módulo.
Grupos definidos: `/terminal`, `/core`, `/components-provider`, `/organizations`,
`/admin`, `/configurations`, `/users/`, `/tickets`, `/timing`, `/locations`,
`/importers`, `/avatars`, `/statics/`, `/tokens`, y la zona pública (raíz).
**Se declara de más específico a menos específico.**

### `containers.php`
Definición de servicios del DI (`$container_configurations`):

- `foundHandler` — se ejecuta al resolver una ruta; construye las **variables CSS
  globales** (`CSSVariables::instance('global')`) a partir de la paleta de `config.php`.
- `notFoundHandler` / `forbiddenHandler` — pantallas 404 / 403.
- `staticRouteModulesResolver` — resuelve la URL base de los estáticos de cada módulo.
- `params` — parámetros de request.
- `cors` — cabeceras CORS (se aplica si `API_MODULE`). **`Allow-Credentials: true` solo para el propio origen y
  los de `$config['cors_credentials_origins']`**, decidido por `cors_origin_allows_credentials()`
  (`AppHelpers.php`), que usa también el manejador de fatales de `bootstrap.php`. Comparación exacta de origen;
  quien la relaje a «contiene» abre la puerta a `tu-dominio.com.otro.net`. Lo vigila `core/cors`.

### `assets.php`
Registro de librerías front:
`$assets['nombre']['css'|'js'|'plugins'] = [...]`. Consumido por los helpers
`import_*()` de `AppHelpers.php`.

### `autoloads.php`
Autoloaders adicionales. Actualmente uno solo, y es clave:

```php
return [ ['psr4' => true, 'path' => app_basepath('classes')] ];
```

→ **`src/app/classes` es la raíz PSR-4 de todos los módulos**. Un namespace
`News\Controllers\NewsController` se resuelve a
`src/app/classes/News/Controllers/NewsController.php`.
(Composer solo mapea `PiecesPHP\Core\` → `app/core/psr4/PiecesPHP/Core` y
`PiecesPHP\ComposerTasks\` → `tasks/`.)

### `lang.php`
Idiomas soportados y estrategia de detección. Ver [08-i18n.md](./08-i18n.md).

### `menu.php`
Construcción del sidebar administrativo con `MenuGroupCollection`, `MenuGroup`,
`MenuItemCollection`, `MenuItem`. Cada entrada trae `visible` calculado con
`Roles::hasPermissions()` o `Controller::allowedRoute()`, y `href` con
`Controller::routeName()`. Los módulos **añaden sus propias entradas** desde
`<Modulo>Routes::init()` usando `get_sidebar_menu()->addItem(new MenuGroup([...]))`
con una `position` numérica.

### Scripts inyectados (`injected_scripts`)

Opción de `pcsphp_app_config` con una lista JSON de entradas (`label`, `zone` `panel|public|both`, `position`
`head|body_start|body_end`, `active`, `code`), editable solo por el principal en
`configurations-integrations-scripts`. La imprime `ExtraScripts::getScriptsFor($zone, $position)` **solo en los cinco
layouts** (ADR 0033); `getScripts()` es la forma antigua, `public`·`head`. **TRAMPA:** la columna JSON se lee como
objetos, no arreglos (`pendientes.md` 272.4). **FRENO:** `login.php` no llama a `ExtraScripts` a propósito; lo vigila
el caso a8 de `core/injected-scripts`.

### Metadatos y datos estructurados (ADR 0036 y 0037)

`MetaTags` (núcleo) emite canónica, `hreflang` con `x-default`, `og:locale` desde `$config['og_locales']`, Twitter,
dimensiones de la imagen local y `robots`; `StructuredData` emite UN JSON-LD con `@graph` (`WebSite`, `Organization`, y
lo que añada la página). **Invariantes:** la canónica y el `hreflang` del idioma actual son la misma cadena; con
`lang_by_cookie` y más de un idioma llevan `?i18n=`; con un solo idioma en `allowed_langs`, la canónica va limpia y no hay
`hreflang` (ADR 0082); el mapa del sitio y la redirección de publicaciones salen de `canonicalFor()`; las páginas `noindex` (panel, tokens, acceso) no emiten canónica; el JSON-LD se
codifica con `JSON_HEX_TAG` y, si falla, no imprime nada. Lo vigilan `core/meta-tags` y `core/seo-metadata`.
Guía para desarrolladores: `source-docs/project/docs/piecesphp/new-features/seo-y-scripts.md`.

### Archivos de raíz (`SiteFilesController`, ADR 0032 §3)

`robots.txt`, `humans.txt` y `llms.txt` son rutas del módulo `Settings` (`site-files-*`), sin sesión; la base vive en el
código y los añadidos en las opciones `site_files_*`. **TRAMPA:** si reaparece `src/robots.txt`, Apache lo sirve antes
que la ruta (lo vigila el caso a0 de `core/site-files`). **TRAMPA de núcleo:** un segundo `RouteGroup` con un prefijo ya
registrado pierde sus rutas en silencio (`pendientes.md` 277.1); por eso `SiteFilesController::routes()` recibe el grupo
de la zona pública.

**El sitemap** (`site-files-sitemap`, ronda 4 del bloque CF): proveedores registrados con `Sitemap::registerProvider()`
(nombre repetido → excepción); cada URL es `MetaTags::canonicalFor()`; caché de una hora en `app/cache/sitemap.xml`.
**TRAMPA:** un `src/sitemap.xml` en disco lo sirve Apache antes que la ruta (caso 1a de `core/sitemap`).

### `cookies.php`
Configuración de cookies (`secure`, `httponly`, `samesite`). Helpers:
`setCookieByConfig()`, `getCookie()`. Las opciones salen de `cookie_options_by_config()`, pura: `samesite`
inválido cae a `Lax`, y `None` sin `secure` también. **`PHPSESSID` no pasa por aquí** y sale sin `SameSite`
(`pendientes.md` 268.3).

### `functions.php`
Funciones globales específicas de la instancia (helpers de DataTables, selectores
de usuario, etc.).

### `final-configurations.php` + `extensions/`
Se cargan al final del arranque, después de las rutas. **Dos carpetas** (bloque CO, P91): `src/app/core/extensions/`
(del framework: los cronjobs del sistema, el drenaje de la cola, las traducciones dinámicas, el correo, los archivos
protegidos de sus módulos…) se carga **antes** que `src/app/config/extensions/` (del clon: sus cronjobs, colas, oyentes,
acciones de CLI, claves). Si existe la carpeta vieja `final-configurations-includes/`, se carga y sale el aviso
`legacy-extensions-folder`. **Cada archivo de `app/config` y de las dos carpetas declara de quién es**
(`@pcsphp-config framework|clon|ambos` y «Qué conviene editar aquí»; en los `ambos`, marcas de sección): lo exige la
comprobación 41 de `verify-integrity`. Ayudantes para el clon: `set_configs_from_secure_keys()` y
`set_configs_if_empty()` (`AppHelpers.php`).


Los del clon, en `src/app/config/extensions/` (medido con `git ls-files` el 2026-11-18: nueve):

| Archivo | Para qué |
| :-- | :-- |
| `api-keys.php` | Llaves de `secure-keys/` con `set_configs_from_secure_keys()` (las de IA —OpenAI, Mistral, Groq—, la del cron y las dos de reCAPTCHA v3, secreta y de sitio); **MapBox no**: va en la base, desde Integraciones › Llaves de MapBox, y sin ella salta el aviso `mapbox-key-missing` si alguna pantalla encendida pinta un mapa (`SystemStatusRoutes::mapScreens()`: una pantalla nueva con mapa se añade ahí) |
| `cli-actions.php` | Acciones CLI personalizadas (`CliActions::make()`) |
| `cronjobs.php` | Tareas programadas (`CronJobTask::make()`) |
| `event-listeners.php` | `BaseEventDispatcher::listen()` |
| `mail-log.php` | Qué se guarda del cuerpo de cada correo en el registro (`MailLogMapper::setBodyTransformer()`) |
| `protected-files.php` | `ProtectFileMiddleware::protect()` |
| `queues.php` | Handlers de cola (`QueueTask::make()`) |
| `set-additional-configurations.php` | Ajustes finales / parches de configuración |
| `structured-data.php` | Cómo se presenta la organización en el JSON-LD (`StructuredData::extendOrganization()`); lo rechazado lo enseña la comprobación 69 |

**No hay `mailing.php` del clon**: el SMTP se configura en el panel (opción `mail`, cifrada) y la guía pública lo dice
(`structure.md`). El `mailing.php` que existe es del framework, en `src/app/core/extensions/` (el logo de los correos,
`mailing_logo()`), junto a otros once que el clon no edita; la lista, en `structure.md`.

**Estos son los puntos de extensión preferidos**: si necesitas añadir un cronjob,
una cola, un listener o una acción CLI, va aquí, no en el núcleo.

## Secretos

- `getKeyFromSecureKeys()` (helper de `AppHelpers.php`) lee del directorio raíz
  `secure-keys/`. Úsalo en lugar de hardcodear llaves nuevas en `config.php`.
- `app_key` es el secreto raíz: firma tokens (`BaseToken`) y cifrado
  (`BaseHashEncryption`). Cambiarla invalida sesiones y tokens existentes.
