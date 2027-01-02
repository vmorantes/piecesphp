<?php

/**
 * VerifyIntegrityTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\Config;
use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\ProjectStart;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Utilities\Helpers\StructuredData;
use PiecesPHP\LocalizationSystem\Util\ProjectTranslations;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\Repository;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteProjectFiles;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\SystemStatus\SystemHealth;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\Terminal\LoadFailures;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;
use Terminal\Distribution;
use Terminal\FormActionFields;
use Terminal\InstallationCommands;
use Terminal\InternalNames;
use Terminal\JsRequestFields;
use Terminal\ManualScreens;
use Terminal\Shell;
use Terminal\WalkthroughActions;

/**
 * VerifyIntegrityTask.
 *
 * Verificación de integridad estructural del código fuente.
 *
 * Existe por un incidente concreto: una sesión que solo tocaba docblocks dejó uno sin
 * cerrar, el comentario se tragó la declaración del método siguiente y ese método dejó
 * de existir. `php -l` no lo detecta —un docblock sin cerrar NO es un error de
 * sintaxis— y las pruebas tampoco, porque no había ninguna que llamara a ese método.
 *
 * CUÁNTAS COMPROBACIONES HAY LO DICE `main()`, no este comentario: decía «cuatro» mientras
 * enumeraba ocho y corrían diecisiete. La lista completa y al día vive en `.agents/context/21-pruebas-y-puertas.md`.
 * Aquí van solo las que explican POR QUÉ existe esto — las dos primeras son las que habrían
 * servido en aquel incidente, y el resto salió de fallos posteriores del mismo tipo:
 * estructurales, silenciosos y que ninguna prueba de comportamiento alcanza.
 *
 *   1. Docblocks sin cerrar.
 *   2. Desaparición de funciones y métodos, comparando contra una instantánea.
 *   3. Que toda clase se llame como su ruta PSR-4 manda y se pueda cargar de verdad.
 *   4. Que el núcleo no ECLIPSE una clase de un paquete declarando el mismo FQCN.
 *   5. Que ningún controlador sobreescriba `routeName`, `allowedRoute` o `_allowedRoute`
 *      sin estar en el registro, y que ninguna entrada del registro haya dejado de decidir.
 *   6. Que no aparezca ninguna FUNCIÓN DEPRECADA de las registradas.
 *   7. Que los cuatro paquetes `piecesphp/*` no se hayan desviado del instrumental común.
 *   8. Y, sin fallar, AVISA cuando la versión instalada de un paquete no es la última
 *      etiquetada en su repositorio hermano.
 *
 * Devuelve código de salida distinto de cero si algo falla, para poder usarse en CI.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class VerifyIntegrityTask extends TerminalTaskAbstract
{

    /**
     * Instantánea de firmas, relativa a la RAÍZ DEL REPOSITORIO, no a `src/`.
     * `basepath()` resuelve dentro de `src/`, y `files/dev/` vive un nivel por encima,
     * en la raíz del repositorio.
     *
     * Se versiona a propósito: sin ella en el repositorio, la comprobación no puede
     * detectar nada en una máquina limpia ni en CI.
     *
     * @var string
     */
    const SNAPSHOT_RELATIVE_PATH = 'files/dev/integrity-signatures.json';

    /**
     * Cuántas comprobaciones no se hicieron por no poder lanzar procesos en esta corrida.
     */
    private static int $withoutShell = 0;

    /**
     * El censo de formularios de la comprobación 70, para que la 79 no vuelva a leer las vistas.
     *
     * @var array{forms: list<array<string,mixed>>, views: int}|null
     */
    private static ?array $formCensus = null;

    /**
     * El documento de bin/censo-plantillas de la comprobación 36, para que la 85 no vuelva a lanzarlo.
     *
     * @var array<string,mixed>|null
     */
    private static ?array $templateCensus = null;

    /**
     * Ruta absoluta de la instantánea.
     *
     * @return string
     */
    protected static function snapshotPath(): string
    {
        return dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/' . self::SNAPSHOT_RELATIVE_PATH;
    }

    /**
     * Directorios analizados, relativos a `src/`.
     *
     * @var string[]
     */
    const SCAN_PATHS = [
        'app',
        'index.php',
    ];

    /**
     * Carpetas de subidas públicas o sin archivos, relativo a la raíz del repositorio.
     *
     * @var string
     */
    const UPLOAD_DIRS_RELATIVE_PATH = 'files/dev/upload-dirs.json';

    /**
     * Las únicas rutas que se pueden pedir con get_route('nombre-literal'): sin controlador con el trait.
     */
    const GET_ROUTE_ALLOWED_RELATIVE_PATH = 'files/dev/get-route-direct-allowed.json';

    /**
     * Lo que vive en las carpetas globales, archivo por archivo, con su estado (criterio del PO, 2026-10-14): lo global
     * solo crece si se declara global con su motivo; lo demás va a su módulo.
     */
    const GLOBAL_FILES_RELATIVE_PATH = 'files/dev/global-files.json';

    /**
     * Las carpetas globales que vigila la comprobación 49, relativas a la raíz del repositorio.
     */
    const GLOBAL_FOLDERS = ['src/app/view/', 'src/statics/core/js/', 'src/statics/core/sass/'];

    /**
     * Las únicas apariciones permitidas de los diálogos del navegador (confirm, alert) y de la pregunta de iziToast, por archivo y con su motivo (comprobación 50).
     */
    const BROWSER_DIALOGS_ALLOWED_RELATIVE_PATH = 'files/dev/browser-dialogs-allowed.json';

    /** Las celdas de la matriz de permisos que no dicen lo declarado, con su motivo (comprobación 56). */
    const PERMISSIONS_MATRIX_EXCEPTIONS_RELATIVE_PATH = 'files/dev/permissions-matrix-exceptions.json';
    /** Las citas `Clase::método(` de la documentación que no son del framework a propósito, con su motivo (comprobación 58). */
    const DOC_METHOD_EXCEPTIONS_RELATIVE_PATH = 'files/dev/doc-method-citations-exceptions.json';
    /** Los códigos que una sección de seguridad del CHANGELOG puede nombrar: APIs seguras o instrucciones a quien actualiza (comprobación 60). */
    const PUBLIC_SECURITY_DOC_ALLOWED_RELATIVE_PATH = 'files/dev/public-security-doc-allowed.json';
    /** Formas de reproducir un ataque que lo público no lleva, sin distinguir mayúsculas (comprobación 60). */
    const PUBLIC_ATTACK_FORMS = ['UNION SELECT', "' OR '", '<script>alert', 'onerror='];

    /**
     * Las vistas con su propio <head> que NO emiten <meta name="front-configurations">, con su motivo (comprobación 51).
     */
    const HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH = 'files/dev/head-without-front-configurations.json';

    /**
     * Los únicos archivos que pueden ofuscar (BaseHashEncryption::obfuscate/deobfuscate), con su motivo (ADR 0061 §10).
     * Ofuscar no protege nada: un secreto va con Crypto\Sealed. La lista solo encoge.
     */
    const OBFUSCATION_ALLOWED = [
        'src/app/classes/Documents/Mappers/DocumentsMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/Forms/Categories/Mappers/CategoriesMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/Forms/DocumentTypes/Mappers/DocumentTypesMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/News/Mappers/NewsCategoryMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/News/Mappers/NewsMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/Organizations/Mappers/OrganizationMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/PiecesPHP/BuiltIn/Banner/Mappers/BuiltInBannerMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/PiecesPHP/UserSystem/Profile/UserProfileMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/Publications/Mappers/PublicationCategoryMapper.php' => 'el slug corto de la dirección',
        'src/app/classes/Publications/Mappers/PublicationMapper.php' => 'el slug corto de la dirección',
        'src/app/core/psr4/PiecesPHP/Core/ConfigHelpers/MailConfig.php' => 'LEER la configuración de antes de la 9, que se vuelve a guardar cifrada',
        'src/app/core/psr4/PiecesPHP/Core/ConfigHelpers/MailjetConfig.php' => 'LEER la configuración de antes de la 9, que se vuelve a guardar cifrada',
        'src/app/core/psr4/PiecesPHP/Core/Crypto/EncryptedDataRegistry.php' => 'LEER lo de antes de la 9 al rotar la clave',
    ];

    /**
     * Donde Sealed recibe el propósito de una ENTRADA del registro ($site->purpose()), que ya está declarado por
     * construcción: no lleva constante, y no puede llevarla.
     */
    const SEALED_FROM_REGISTRY = [
        'src/app/core/psr4/PiecesPHP/Core/Crypto/EncryptedData.php' => 'read(): el propósito de la propia entrada',
        'src/app/core/psr4/PiecesPHP/Core/Crypto/KeyRotation.php' => 'resealSite(): el propósito de la entrada que se rota',
    ];

    /**
     * Quién puede abrir cada ruta, congelado. Se versiona: sin esto en el repositorio la
     * comprobación no detecta nada en una máquina limpia.
     */
    const DECLARED_PERMISSIONS_RELATIVE_PATH = 'files/dev/permissions-declared.json';

    /** Los sitios donde el mensaje de una excepción llega a una respuesta, declarados uno a uno (P56). */
    const EXCEPTION_MESSAGE_DECLARED_RELATIVE_PATH = 'files/dev/exception-message-declared.json';

    /** Cada capacidad anunciada, con las rutas o acciones que la sirven y dónde se anuncia (comprobación 39). */
    const ANNOUNCED_CAPABILITIES_RELATIVE_PATH = 'files/dev/announced-capabilities.json';

    /** El censo de lo que la campaña borró o movió, con lo que hay que buscar de cada ruta (comprobación 40). */
    const CAMPAIGN_REMOVALS_RELATIVE_PATH = 'files/dev/campaign-removals.json';

    /** Restos reales admitidos: lo que aún nombra una ruta vieja sin ser a propósito. Está en 0, así que cualquier resto falla. */
    const CAMPAIGN_REMNANTS_DECLARED = 0;

    /** Dónde vive la configuración que tiene que decir de quién es (comprobación 41). */
    const CONFIG_OWNERSHIP_DIRS = ['src/app/config/', 'src/app/core/extensions/'];
    const CONFIG_OWNERSHIP_VALUES = ['framework', 'clon', 'ambos'];
    const CONFIG_MARK_FRAMEWORK = '//── Del framework: no lo edites ──';
    const CONFIG_MARK_CLON = '//── Del clon ──';
    const EXCEPTION_MESSAGE_CLASSES = ['usuario', 'tecnico', 'mezclado', 'interno', 'no-excepcion', 'solo-local', 'log', 'terminal'];

    /** Los de bin/ que viajan a la distribución (ADR 0049 §6). Un archivo nuevo de bin/ se clasifica: aquí o en bin/distribution-exclude.txt. */
    const BIN_TRAVELS = [
        'bin/.gitignore', 'bin/censo-scss', 'bin/check-routes', 'bin/cli', 'bin/huella-css', 'bin/live-cache', 'bin/node/copyDependencies.php', 'bin/node/copyDependencies.sh',
        'bin/normaliza-eol', 'bin/package-css', 'bin/pieces-completion.bash', 'bin/pieces-completion.zsh', 'bin/tools/.gitignore',
        'bin/tools/check-routes.php', 'bin/tools/forbidden-routes.php', 'bin/tools/live-cache.php',
        //El formato fijado viaja para que obligue a los clones (P236).
        'bin/formatear', 'bin/tools/formato/css.js', 'bin/tools/formato/js.js', 'bin/tools/formato/php-editor', 'bin/tools/formato/php.php', 'bin/tools/js-beautify/LICENSE', 'bin/tools/js-beautify/beautify-css.js',
        'bin/tools/phpfmt/LICENSE', 'bin/tools/phpfmt/fmt.stub.php',
        //El generador del manual de usuario viaja: cada proyecto escribe sus capítulos (ADR 0072).
        'bin/manual',
        //El MCP para quien desarrolla viaja: sirve sobre el clon (ADR 0075, punto 5).
        'bin/mcp',
        //La verificación de una orden viaja: en un clon sigue su camino ligero (ADR 0085 §3).
        'bin/verify',
        //PHPStan, opcional en todo clon: sin nuestra línea base ni las extensiones de campaña (ADR 0085 §4).
        'bin/phpstan', 'bin/phpstan.neon', 'bin/tools/composer.json', 'bin/tools/composer.lock',
        //El recorrido simple del navegador viaja: el censo funcional de un clon lo pide (H708).
        'bin/capturas-manual', 'bin/tools/navegador/capturas-manual.js', 'bin/tools/navegador/recetas.js',
        'bin/navegador', 'bin/tools/navegador/enmascarado.js', 'bin/tools/navegador/marca.js', 'bin/tools/navegador/recorrer.js',
    ];

    /** La carpeta de las claves viaja solo con su protección, y nada más: algo de más puede ser una clave versionada (ADR 0050). */
    const SECURE_KEYS_DIR = 'secure-keys/';
    const SECURE_KEYS_VERSIONED = ['secure-keys/.editorconfig', 'secure-keys/.gitignore', 'secure-keys/.htaccess'];

    /** Las familias de rutas del panel que no son pantallas (comprobación 61, ADR 0072). */
    const MANUAL_NOT_SCREENS_RELATIVE_PATH = 'files/dev/manual-not-screens.json';
    /** El trinquete de pantallas sin capítulo del manual (comprobación 61). */
    const MANUAL_COVERAGE_BASELINE_RELATIVE_PATH = 'files/dev/manual-coverage-baseline.json';
    /** Rutas sueltas que solo se registran con su constante en verdadero (H400): en falso, no aplican, como las de un módulo apagado. La suite vigila que el registro siga usándola. */
    const OFF_ROUTES_BY_CONSTANT = [
        'helpers-system-generic-content-admin-forms-home-image' => 'HOME_IMAGE_BANNER',
        'api-admin-users-actions' => 'API_USERS',
    ];

    /** Lo que la distribución TIENE que llevar en constants.php (P551). Va aquí y no se lee de la lista: así, una entrada que desaparezca de ella se ve. */
    const DISTRIBUTION_FACTORY_CONSTANTS = ['API_USERS' => 'false'];

    /** Las extensiones de PHPStan del núcleo, relativas a `src/`: cargan solo con bin/tools/vendor, así que no viajan (comprobación 47). */
    const PHPSTAN_EXTENSIONS_DIR = 'app/core/psr4/PiecesPHP/Core/PHPStan/';

    /** La cobertura de rutas localizadas del mapa del código (ADR 0091): trinquete que solo sube. */
    const ATLAS_COVERAGE_BASELINE_RELATIVE_PATH = 'files/dev/atlas-coverage-baseline.json';

    /**
     * Lo que cada comprobación necesita y NO viaja (ADR 0049), relativo a la raíz. En la distribución, sin eso, dice
     * `[NO APLICA EN LA DISTRIBUCIÓN]`; aquí lo que falte es un fallo. Una comprobación que lea algo así se añade aquí.
     */
    const DISTRIBUTION_REQUIREMENTS = [
        2 => [self::SNAPSHOT_RELATIVE_PATH],
        6 => [self::DEPRECATED_RELATIVE_PATH],
        7 => [self::TOOLCHAIN_RELATIVE_PATH],
        8 => [self::NARRATIVE_RELATIVE_PATH],
        11 => ['files/dev/volatile-state.json'],
        12 => [self::FORBIDDEN_RELATIVE_PATH, 'files/dev/route-inventory.json'],
        13 => ['bin/phpstan.neon', self::UNIVERSE_RELATIVE_PATH],
        18 => ['bin/tools/vendor/autoload.php'],
        19 => ['bin/censo-retornos-ignorados'],
        21 => ['bin/censo-claves-huerfanas'],
        23 => ['files/dev/route-inventory.json', self::PUBLIC_ROUTES_RELATIVE_PATH],
        24 => ['bin/censo-sql-concatenado'],
        25 => ['bin/censo-formas-de-lectura'],
        26 => [self::PHPSTAN_BASELINE_RELATIVE_PATH],
        27 => ['bin/censo-sql-identificadores'],
        28 => ['bin/censo-sql-interpolado'],
        29 => [self::UPLOAD_DIRS_RELATIVE_PATH],
        30 => [self::GET_ROUTE_ALLOWED_RELATIVE_PATH],
        32 => [self::EXCEPTION_MESSAGE_DECLARED_RELATIVE_PATH],
        34 => [self::LOGIN_USER_DATA_RELATIVE_PATH],
        35 => [self::DECLARED_PERMISSIONS_RELATIVE_PATH],
        36 => ['bin/censo-plantillas'],
        38 => ['files/dev/column-renames.json'],
        39 => [self::ANNOUNCED_CAPABILITIES_RELATIVE_PATH, 'bin/censo-claves-config'],
        40 => [self::CAMPAIGN_REMOVALS_RELATIVE_PATH, 'bin/censo-borrados'],
        44 => ['bin/censo-rutas-doc', 'files/dev/doc-path-exemptions.json'],
        45 => ['bin/censo-claves-config', 'files/dev/doc-config-exemptions.json'],
        58 => ['source-docs', self::DOC_METHOD_EXCEPTIONS_RELATIVE_PATH],
        59 => ['bin/censo-estilos-en-linea'],
        60 => [self::PUBLIC_SECURITY_DOC_ALLOWED_RELATIVE_PATH],
        62 => ['.git'],
        63 => [self::MAIL_SENDERS_EXCEPTIONS_RELATIVE_PATH],
        65 => ['files/dev/route-inventory.json', self::API_SPEC_RELATIVE_PATH, self::API_EXCLUSIONS_RELATIVE_PATH, 'bin/api-docs'],
        70 => [FormActionFields::DECLARED_RELATIVE_PATH, '.git'],
        71 => ['bin/censo-scss', self::SCSS_CENSUS_BASELINE_RELATIVE_PATH],
        72 => [self::SHOWCASES_RELATIVE_PATH, '.git'],
        74 => [self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH],
        77 => [self::WRITABLE_INCLUDES_RELATIVE_PATH],
        78 => [self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH],
        79 => [WalkthroughActions::BASELINE_RELATIVE_PATH, WalkthroughActions::PIECES_RELATIVE_DIR, '.git'],
        81 => [self::SESSION_NAME_LITERAL_EXEMPTIONS_RELATIVE_PATH],
        82 => [self::UNSTYLED_CLASSES_RELATIVE_PATH, '.git'],
        85 => ['bin/censo-plantillas'],
        86 => [self::MKDIR_REVIEWED_RELATIVE_PATH],
        88 => [InternalNames::BASELINE_RELATIVE_PATH, InternalNames::EXCLUDE_RELATIVE_PATH, '.git'],
    ];

    /** El guion de permisos que se edita y su copia idéntica, relativos a la raíz (comprobación 87, ADR 0106 §1). */
    const PERMISSION_SCRIPTS = ['permissions-and-property.sh', 'src/permissions.sh'];

    /** Dónde puede ir el literal del nombre de sesión fuera de SessionToken, por archivo con su número y su motivo (comprobación 81, H427). */
    const SESSION_NAME_LITERAL_EXEMPTIONS_RELATIVE_PATH = 'files/dev/session-name-literal-exemptions.json';

    /** Los include con ruta dinámica, revisados a mano con su motivo (comprobación 77, ADR 0094). */
    const WRITABLE_INCLUDES_RELATIVE_PATH = 'files/dev/writable-includes-reviewed.json';

    /** Los mkdir() de src/app fuera de InheritedDirectory, revisados a mano (comprobación 86, ADR 0104 §6). */
    const MKDIR_REVIEWED_RELATIVE_PATH = 'files/dev/mkdir-reviewed.json';

    /** El único archivo que crea carpetas sin revisarse (comprobación 86), relativo a src/. */
    const MKDIR_OWNER = 'app/core/psr4/PiecesPHP/Core/Helpers/Directories/InheritedDirectory.php';

    /** La línea base del censo de SCSS, relativa a la raíz (comprobación 71). */
    const SCSS_CENSUS_BASELINE_RELATIVE_PATH = 'files/dev/scss-census-baseline.json';

    /** El registro de escaparates del tema, relativo a la raíz (comprobación 72, H220). */
    const SHOWCASES_RELATIVE_PATH = 'files/dev/escaparates.json';

    /** La especificación OpenAPI de la API, fuente de su documentación (comprobación 65). */
    const API_SPEC_RELATIVE_PATH = 'source-docs/api/openapi.json';

    /** Las rutas sin sesión o con /api/ que no se documentan, cada una con su motivo (comprobación 65). */
    const API_EXCLUSIONS_RELATIVE_PATH = 'files/dev/api-exclusions.json';

    /** El archivo que define APP_VERSION y APP_VERSION_DATE, relativo a la raíz (comprobación 62). */
    const VERSION_DEFINES_RELATIVE_PATH = 'src/app/core/bootstrap.php';

    /** Los envíos de correo que no construyen su cuerpo con una definición del catálogo, cada uno con su motivo (comprobación 63). */
    const MAIL_SENDERS_EXCEPTIONS_RELATIVE_PATH = 'files/dev/mail-senders-exceptions.json';

    /** Las clases del marcado sin estilo ni gancho que ya estaban, congeladas por archivo (comprobación 82): solo bajan. */
    const UNSTYLED_CLASSES_RELATIVE_PATH = 'files/dev/unstyled-classes.json';

    /** El tema, relativo a la raíz: sus hojas no ignoradas dan estilo (comprobación 82). */
    const UNSTYLED_THEME_DIR = 'src/statics/plugins/fomantic-piecesphp/';

    /** El kit de los sitios por marcas: su marcado se mide con el sitio, no aquí (comprobación 82). */
    const UNSTYLED_KIT_DIR = 'src/app/classes/PiecesPHP/PublicSite/kit/';

    /** Las suites: dan ganchos, no usos (comprobación 82). */
    const UNSTYLED_SUITES_DIR = 'src/app/core/system-controllers/local-tests/';

    /** La raíz de toda vista y el sufijo de su clase propia (ADR 0069): nombran la zona aunque no pinten (comprobación 82). */
    const UNSTYLED_ZONE_ROOT = 'module-view-container';
    const UNSTYLED_ZONE_SUFFIX = '-view';

    /** Lo que es un nombre de clase (comprobación 82). */
    const UNSTYLED_CLASS_PATTERN = '/^-?[A-Za-z_][\w-]*$/';

    /** Las piezas del panel, relativas a src/: un `<input type="file">` dentro de ellas es la pieza (comprobación 83). */
    const NATIVE_INPUTS_PIECES_DIR = 'app/view/panel/built-in/content/';

    /**
     * Los archivos, relativos a src/, donde un `<input type="file">` suelto está decidido (comprobación 83). Exime el
     * archivo entero solo para el de archivo; uno de fecha sigue fallando. Cada entrada, con su motivo.
     */
    const NATIVE_INPUTS_FILE_EXCEPTIONS = [
        'app/classes/DataImportExportUtility/Views/data-transfer/import-form.php' => 'oculto: lo abre el botón «Examinar» del tema y su nombre lo pinta un campo de texto; la plantilla de datos no es un adjunto',
        'app/classes/PiecesPHP/AdminPanel/Views/panel/pages/test-cropper.php' => 'página de prueba del recortador: CropperAdapterComponent toma el primer input[type="file"] de su contenedor',
        'app/classes/PiecesPHP/Settings/Views/panel/pages/app_configurations/inc/brand-image-dark-mode.php' => 'oculto, dentro de la tarjeta de imagen (data-image-card): lo abre el botón «Elegir imagen oscura»',
        'app/core/system-views/queue-request.php' => 'página de prueba de la cola de peticiones, sin el tema: prueba nombres de campo de archivo anidados',
        'app/view/panel/built-in/utilities/simple-cropper/workspace.php' => 'la plantilla de cropperAdapterWorkSpace(): el recortador lee su propio input',
        'app/view/panel/built-in/utilities/simple-upload-placeholder/workspace.php' => 'la plantilla de simpleUploadPlaceholderWorkSpace(): la caja de subida es el componente',
    ];

    /** Las piezas que SON la barra de envío o su ventana, relativas a src/: su botón de envío es la pieza (comprobación 84). */
    const LOOSE_SUBMIT_PIECES = [
        'app/view/panel/built-in/content/form-action-bar.php',
        'app/view/panel/built-in/content/form-modal.php',
        'app/view/panel/built-in/content/filter-actions.php',
    ];

    /**
     * Las zonas, relativas a src/ (carpeta acabada en `/` o archivo), donde un envío propio está decidido (comprobación 84),
     * cada una con su motivo. Viajan con la regla: un clon las hereda sin files/dev/.
     */
    const LOOSE_SUBMIT_ZONES = [
        'app/view/pages/' => 'el sitio público: no es el panel ni lleva su barra',
        'app/view/layout/' => 'el marco del sitio público: no es el panel',
        'app/core/system-views/' => 'las vistas del núcleo sin el tema (errores, pruebas de la cola)',
        'app/classes/PiecesPHP/UserSystem/Views/usuarios/login.php' => 'la entrada al panel: se pinta antes de él y sin su barra',
        'app/classes/PiecesPHP/UserSystem/Views/usuarios/problems/' => 'los problemas de acceso: se pintan sin sesión, fuera del panel',
        'app/classes/PiecesPHP/AdminPanel/Views/panel/pages/design-sheet/examples/' => 'los ejemplos de la hoja de diseño: enseñan el marcado del tema tal cual',
    ];

    /** El marcador de un envío propio decidido, en la línea anterior a la etiqueta y con su motivo (comprobación 84). */
    const LOOSE_SUBMIT_MARK = '@envio-propio';

    /** Las piezas que tiene que pintar un formulario de alta o de edición, directa o por una plantilla incluida (comprobación 85). */
    const FORM_ROUTE_PIECES = ['form-action-bar.php', 'form-modal.php'];

    /**
     * El marco del panel, relativo a la raíz (comprobación 85): no es el formulario ni se sigue. La barra lateral de la cuenta
     * (topbar.php) lleva su propia barra común, y por la cabecera la tendría cualquier pantalla.
     */
    const FORM_ROUTE_FRAME_DIR = 'src/app/view/panel/layout/';

    /** Las configuraciones del editor y del compilador de TypeScript, relativas a la raíz (comprobación 64). */
    const EDITOR_CONFIG_RELATIVE_PATHS = ['jsconfig.json', 'src/statics/core/ts/tsconfig.json'];

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        //Procesar entrada
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'verify-integrity';

        //Permisos
        $permissions = [
            UsersModel::TYPE_USER_ROOT,
        ];
        //Establecer propiedades
        $this->description = new StringArray([
            "Verifica la integridad estructural del código fuente.\r\n",
            "\tComprueba docblocks sin cerrar, desaparición de funciones o métodos,\r\n",
            "\trutas PSR-4, eclipses, sobreescrituras, deprecadas e instrumental común.\r\n",
            "\tDevuelve código de salida 1 si algo falla, para uso en CI.\r\n",
            "\tParámetros:\r\n",
            "\t  update-snapshot (yes|no) regenera la instantánea de firmas en vez de comparar. Por defecto: no",
            "\t  list-narrative (yes|no) lista los bloques narrativos con su archivo, línea y prosa. Por defecto: no",
            "\t  list-form-fields (yes|no) lista cada formulario de las vistas con su acción, lo que envía y lo que lee (comprobación 70). Por defecto: no",
            "\t  list-walkthrough-actions (yes|no) lista cada acción de las pantallas con su origen y su recorrido (comprobación 79). Por defecto: no",
            "\t  update-walkthrough-actions (yes|no) regenera la línea base de las acciones sin recorrido (comprobación 79). Por defecto: no",
            "\t  list-internal-names (yes|no) lista cada nombre interno en los comentarios de lo que viaja, con su línea (comprobación 88). Por defecto: no",
            "\t  update-internal-names (yes|no) regenera la línea base de los nombres internos; no admite que suban (comprobación 88). Por defecto: no",
        ]);
        $this->route = "{$startRoute}/verify-integrity[/]";
        $this->controller = self::class . '::main';
        $this->name = $name;
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray($permissions);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {
        $titleTask = "Verificando integridad del código";
        echoTerminal("\e[32m*** {$titleTask} ***\e[39m");

        $updateSnapshot = TerminalData::instance()->getArgument('update-snapshot', 'no') === 'yes';

        //Sin esto no se puede recortar: la puerta agrega por archivo y hacen falta las líneas.
        if (TerminalData::instance()->getArgument('list-narrative', 'no') === 'yes') {
            [$bloques, $prosa] = self::collectNarrativeBlocks();
            foreach ($bloques as $b) {
                echoTerminal($b['file'] . ':' . $b['line'] . ':' . $b['prose']);
            }
            echoTerminal('TOTAL ' . count($bloques) . ' bloques, ' . $prosa . ' líneas de prosa');
            exit(0);
        }

        if (TerminalData::instance()->getArgument('list-form-fields', 'no') === 'yes') {
            $census = FormActionFields::census(dirname(rtrim(str_replace('\\', '/', basepath('')), '/')), [], static fn (string $route): bool => self::offModuleOfRoute($route) !== null);
            echoTerminal((string) json_encode($census, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
            exit(0);
        }

        if (TerminalData::instance()->getArgument('update-unstyled-classes', 'no') === 'yes') {
            exit(self::writeUnstyledClassesBaseline() ? 0 : 1);
        }

        foreach (['list-walkthrough-actions' => 'list', 'update-walkthrough-actions' => 'update'] as $argument => $mode) {
            if (TerminalData::instance()->getArgument($argument, 'no') === 'yes') {
                exit(self::walkthroughActionsTool($mode) ? 0 : 1);
            }
        }

        foreach (['list-internal-names' => 'list', 'update-internal-names' => 'update'] as $argument => $mode) {
            if (TerminalData::instance()->getArgument($argument, 'no') === 'yes') {
                exit(self::internalNamesTool($mode) ? 0 : 1);
            }
        }

        $files = self::collectFiles();
        echoTerminal("\e[94mINFO:\e[39m " . count($files) . " archivos PHP analizados.");

        //──── 1. Docblocks sin cerrar ───────────────────────────────────────────────────
        $docblockFailures = self::checkDocblocks($files);

        //──── 2. Inventario de firmas ───────────────────────────────────────────────────
        $signatures = self::collectSignatures($files);
        $snapshotPath = self::snapshotPath();

        if ($updateSnapshot) {
            self::writeSnapshot($snapshotPath, $signatures);
            $total = array_sum(array_map('count', $signatures));
            echoTerminal("\e[34mInstantánea regenerada:\e[39m {$total} firmas en " . count($signatures) . " archivos.");
            echoTerminal("\e[32m*** {$titleTask}, tarea finalizada ***\e[39m");
            exit(0);
        }

        $signatureFailures = Distribution::applies('2', self::DISTRIBUTION_REQUIREMENTS[2]) ? self::compareSignatures($snapshotPath, $signatures) : [];

        if (TerminalData::instance()->getArgument('update-permissions', 'no') === 'yes') {
            $permisos = self::collectDeclaredPermissions();
            $canarios = self::validateDeclaredPermissions($permisos);
            if (count($canarios) > 0) {
                foreach ($canarios as $line) {
                    echoTerminal("\e[31mPERMISO:\e[39m {$line}");
                }
                echoTerminal("\e[31mLa línea base NO se escribe: el instrumento no ve lo que dice ver.\e[39m");
                exit(1);
            }
            if (!self::writeDeclaredPermissions($permisos)) {
                echoTerminal("\e[31mPERMISO:\e[39m no se pudo escribir " . self::DECLARED_PERMISSIONS_RELATIVE_PATH . ": la línea base NO se ha regenerado.");
                exit(1);
            }
            echoTerminal("\e[34mLínea base de permisos regenerada:\e[39m " . count($permisos) . " rutas.");
            echoTerminal("\e[32m*** {$titleTask}, tarea finalizada ***\e[39m");
            exit(0);
        }

        //──── 3. Las clases declaradas se pueden cargar ─────────────────────────────────
        $loadFailures = self::checkClassesAreLoadable($files);

        //──── 4. El núcleo no eclipsa clases de los paquetes ────────────────────────────
        $eclipseFailures = self::checkPackageEclipses($files);

        //──── 5. Las sobreescrituras de rutas están registradas y siguen decidiendo ─────
        $overrideFailures = self::checkRouteOverrides($files);

        //──── 6. No hay llamadas a funciones deprecadas ─────────────────────────────────
        $deprecatedFailures = Distribution::applies('6', self::DISTRIBUTION_REQUIREMENTS[6]) ? self::checkDeprecatedFunctions($files) : [];

        //──── 7. Los paquetes no se han desviado del instrumental común ─────────────────
        $toolchainFailures = Distribution::applies('7', self::DISTRIBUTION_REQUIREMENTS[7]) ? self::withShell('7', fn(): array => self::checkSharedToolchain()) : [];

        //──── 8. No hay comentarios narrativos fuera del registro ───────────────────────
        $narrativeFailures = Distribution::applies('8', self::DISTRIBUTION_REQUIREMENTS[8]) ? self::checkNarrativeComments() : [];

        //──── 9. Los guiones de bin/ están marcados como ejecutables EN EL ÍNDICE ───────
        $executableFailures = self::withShell('9', fn(): array => self::checkExecutableBits());

        //──── 10. Los tipos declarados en los mappers existen ───────────────────────────
        $typeFailures = self::checkDeclaredTypes($files);

        //──── 11. La lista de tablas volátiles coincide con la que se deriva del código ─
        $volatileFailures = Distribution::applies('11', self::DISTRIBUTION_REQUIREMENTS[11]) ? self::checkVolatileTablesMatchCode() : [];

        //──── 12. La lista de rutas prohibidas vive en un solo sitio ────────────────────
        $forbiddenFailures = Distribution::applies('12', self::DISTRIBUTION_REQUIREMENTS[12]) ? self::checkForbiddenRoutesAreSingle() : [];

        //──── 13. Todo el PHP versionado se analiza o está declarado fuera ──────────────
        $universeFailures = Distribution::applies('13', self::DISTRIBUTION_REQUIREMENTS[13]) ? self::withShell('13', fn(): array => self::checkPhpStanUniverse()) : [];

        //──── 14. Todo objectToMapper() siembra la instantánea de la fila ───────────────
        $seedingFailures = self::checkSnapshotSeeding($files);

        //──── 15. Ninguna propiedad se declara después del primer método ────────────────
        $orderFailures = self::checkPropertiesBeforeMethods();

        //──── 16. Ningún docblock quedó separado de lo que documenta ────────────────────
        $orphanFailures = self::checkOrphanDocblocks($files);

        //──── 17. La versión instalada de cada paquete contra la última etiquetada ──────
        $versiones = (Shell::processes() ? self::collectPackageVersions() : self::withoutShell('17', ['fallos' => [], 'avisos' => []]));

        //──── 18. Ningún `if/else` con las dos ramas iguales ───────────────────────────
        $twinFailures = Distribution::applies('18', self::DISTRIBUTION_REQUIREMENTS[18]) ? self::checkTwinBranches($files) : [];

        //──── 19. Los retornos ignorados sin declarar no han crecido ───────────────────
        $returnFailures = Distribution::applies('19', self::DISTRIBUTION_REQUIREMENTS[19]) ? self::withShell('19', fn(): array => self::checkIgnoredReturns()) : [];

        //──── 20. Ningún enlace del árbol servido apunta al vacío ──────────────────────
        $symlinkFailures = self::checkDanglingDelegatedLinks();

        //──── 21. Las claves de traducción que nadie pide no han crecido ───────────────
        $langFailures = Distribution::applies('21', self::DISTRIBUTION_REQUIREMENTS[21]) ? self::withShell('21', fn(): array => self::checkOrphanLangKeys()) : [];

        //──── 22. Las etiquetas de cada vista cuadran ──────────────────────────────────
        $tagFailures = self::checkViewTagBalance();

        //──── 23. Ninguna ruta de un módulo con control de acceso queda sin declarar ────
        $routeDeclFailures = Distribution::applies('23', self::DISTRIBUTION_REQUIREMENTS[23]) ? self::checkUndeclaredRoutesInGuardedModules() : [];

        //──── 24. Las concatenaciones de SQL con valor de petición no han crecido ───────
        $sqlFailures = Distribution::applies('24', self::DISTRIBUTION_REQUIREMENTS[24]) ? self::withShell('24', fn(): array => self::checkConcatenatedSql()) : [];

        //──── 25. Ninguna forma «para leer» acaba ejecutándose sin declararlo ───────────
        $readingFailures = Distribution::applies('25', self::DISTRIBUTION_REQUIREMENTS[25]) ? self::withShell('25', fn(): array => self::checkReadingForms()) : [];

        //──── 26. Las tres cifras de la línea base de PHPStan dicen lo mismo ────────────
        $baselineFailures = Distribution::applies('26', self::DISTRIBUTION_REQUIREMENTS[26]) ? self::checkPhpStanBaselineAgrees() : [];

        //──── 27. Ningún identificador de SQL viene de la petición ──────────────────────
        $identifierFailures = Distribution::applies('27', self::DISTRIBUTION_REQUIREMENTS[27]) ? self::withShell('27', fn(): array => self::checkSqlIdentifiers()) : [];

        //──── 28. La interpolación de SQL con valor de petición no ha crecido ───────────
        $interpolationFailures = Distribution::applies('28', self::DISTRIBUTION_REQUIREMENTS[28]) ? self::withShell('28', fn(): array => self::checkInterpolatedSql()) : [];

        //──── 29. Toda carpeta de subidas está protegida o declarada ────────────────────
        $uploadFailures = Distribution::applies('29', self::DISTRIBUTION_REQUIREMENTS[29]) ? self::checkUploadDirsProtected() : [];

        //──── 30. Ningún get_route() con nombre literal fuera de su lista ───────────────
        $getRouteFailures = Distribution::applies('30', self::DISTRIBUTION_REQUIREMENTS[30]) ? self::checkGetRouteLiterals() : [];

        //──── 31. Todas las suites y tareas cargaron al arrancar ────────────────────────
        $bootLoadFailures = self::checkBootLoadFailures();

        //──── 32. Ningún mensaje de excepción llega a la respuesta sin declararse ───────
        $exceptionMessageFailures = Distribution::applies('32', self::DISTRIBUTION_REQUIREMENTS[32]) ? self::checkExceptionMessages() : [];

        //──── 33. El nombre de la sesión de PHP y el del JavaScript no divergen ─────────
        $sessionNameFailures = self::checkSessionTokenName();

        //──── 34. Al navegador solo viajan los campos declarados del usuario ────────────
        $loginUserDataFailures = Distribution::applies('34', self::DISTRIBUTION_REQUIREMENTS[34]) ? self::checkLoginUserData() : [];

        //──── 35. Quién puede abrir cada ruta no ha cambiado sin declararse ─────────────
        $declaredPermissionFailures = Distribution::applies('35', self::DISTRIBUTION_REQUIREMENTS[35]) ? self::checkDeclaredPermissions() : [];

        //──── 36. Toda plantilla nombrada en un render(), un _render() o un view() existe ─
        $templateFailures = Distribution::applies('36', self::DISTRIBUTION_REQUIREMENTS[36]) ? self::withShell('36', fn(): array => self::checkRenderedTemplatesExist()) : [];

        //──── 37. Todo controlador que dependa del modelo deducido resuelve a uno que existe ─
        $deducedModelFailures = self::checkModelIsAssigned();

        //──── 38. Ninguna columna del esquema lleva guion bajo sin estar declarada ──────
        $columnRenameFailures = Distribution::applies('38', self::DISTRIBUTION_REQUIREMENTS[38]) ? self::checkSchemaColumnNaming() : [];

        //──── 39. Toda capacidad anunciada tiene su ruta o su acción de terminal ────────
        $capabilityFailures = Distribution::applies('39', self::DISTRIBUTION_REQUIREMENTS[39]) ? self::withShell('39', fn(): array => self::checkAnnouncedCapabilities()) : [];

        //──── 40. Nada nombra una ruta que la campaña borró o movió ─────────────────────
        $remnantFailures = Distribution::applies('40', self::DISTRIBUTION_REQUIREMENTS[40]) ? self::withShell('40', fn(): array => self::checkCampaignRemnants()) : [];

        //──── 41. Cada archivo de configuración dice de quién es ────────────────────────
        $configOwnershipFailures = self::withShell('41', fn(): array => self::checkConfigOwnership());

        //──── 42. Ninguna ruta declara un alias ─────────────────────────────────────────
        $aliasFailures = self::withShell('42', fn(): array => self::checkNoRouteAlias());

        //──── 43. La decisión de la entrega del correo vive en un solo sitio ────────────
        $mailDecisionFailures = self::checkMailDeliveryDecision();

        //──── 44. La documentación no nombra rutas que no existen ───────────────────────
        $docPathFailures = Distribution::applies('44', self::DISTRIBUTION_REQUIREMENTS[44]) ? self::withShell('44', fn(): array => self::checkDocumentedPaths()) : [];

        //──── 45. La documentación no nombra claves de configuración que no existen ─────
        $docConfigFailures = Distribution::applies('45', self::DISTRIBUTION_REQUIREMENTS[45]) ? self::withShell('45', fn(): array => self::checkDocumentedConfigKeys()) : [];

        //──── 46. El número de registro ni se recorta ni sirve para ordenar ─────────────
        $paddingFailures = self::withShell('46', fn(): array => self::checkRegisterNumberPadding());
        //──── 47. La distribución pública lleva lo decidido y nada de la campaña ────────
        $distributionFailures = Distribution::applies('47', ['bin/make-distribution', 'bin/distribution-exclude.txt', Distribution::VALUES_FILE]) ? self::withShell('47', fn(): array => self::checkDistribution()) : [];

        //──── 48. Lo que se cifra usa un propósito declarado, y ofuscar solo donde se permite ─
        $sealedFailures = self::checkSealedPurposes();

        //──── 49. Lo global solo crece si se declara global ──────────────────────────────
        $globalFailures = Distribution::applies('49', [self::GLOBAL_FILES_RELATIVE_PATH]) ? self::withShell('49', fn(): array => self::checkGlobalFilesDeclared()) : [];

        //──── 50. Nadie pregunta ni avisa con el diálogo del navegador ──────────────────
        $dialogFailures = Distribution::applies('50', [self::BROWSER_DIALOGS_ALLOWED_RELATIVE_PATH]) ? self::withShell('50', fn(): array => self::checkBrowserDialogs()) : [];

        //──── 51. Toda vista con su propio <head> publica el nombre de la sesión ────────
        $frontConfigFailures = Distribution::applies('51', [self::HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH]) ? self::withShell('51', fn(): array => self::checkHeadsEmitFrontConfigurations()) : [];

        //──── 52. Nadie llama desde el código a un método que decide la operación por la ruta ─
        $routeDecidedFailures = self::checkRouteDecidedOperationCalls();

        //──── 53. Toda área que declara una suite existe y es de un módulo de la lista ──
        $suiteAreaFailures = self::checkSuiteAreas();

        //──── 54. Ningún color suelto en el SCSS del panel ─────────────────────────────
        $looseColorFailures = self::withShell('54', fn(): array => self::checkLooseColorsInPanelScss());

        //──── 55. Toda dirección a un archivo local del SCSS lleva static-url() ─────────
        $unstampedFailures = self::withShell('55', fn(): array => self::checkScssStaticUrls());

        //──── 57. Toda acción de bin/cli que cita la documentación existe ───────────────
        $docCliFailures = Distribution::applies('57', ['source-docs']) ? self::withShell('57', fn(): array => self::checkDocumentedCliActions()) : [];

        //──── 58. Toda cita `Clase::método(` de la documentación nombra un método que existe ──
        $docMethodFailures = Distribution::applies('58', self::DISTRIBUTION_REQUIREMENTS[58]) ? self::withShell('58', fn(): array => self::checkDocumentedMethods()) : [];

        //──── 59. Ninguna vista gana style= (fase (1) del rediseño, D16) ─────────────────
        $inlineStyleFailures = Distribution::applies('59', self::DISTRIBUTION_REQUIREMENTS[59]) ? self::withShell('59', fn(): array => self::checkInlineStyles()) : [];

        //──── 60. Una sección de seguridad del CHANGELOG no nombra lo que arregló ────────
        $publicSecurityFailures = Distribution::applies('60', self::DISTRIBUTION_REQUIREMENTS[60]) ? self::withShell('60', fn(): array => self::checkPublicSecurityDocs()) : [];

        //──── 61. El manual: sus rutas existen y la cobertura de las pantallas solo sube (ADR 0072) ──
        $manualFailures = self::checkManualCoverage();

        //──── 91. Una pantalla del manual que cambió no se queda sin que nadie mire su capítulo ─
        $manualFailures = array_merge($manualFailures, self::checkManualScreens());

        //──── 62. La fecha de versión es la del lanzamiento ──────────────────────────────
        $versionDateFailures = Distribution::applies('62', self::DISTRIBUTION_REQUIREMENTS[62]) ? self::withShell('62', fn(): array => self::checkVersionDate()) : [];

        //──── 63. Todo envío de correo está catalogado (H189) ──────────────────────────────
        $mailSenderFailures = Distribution::applies('63', self::DISTRIBUTION_REQUIREMENTS[63]) ? self::withShell('63', fn(): array => self::checkMailSendersCatalogued()) : [];

        //──── 64. El jsconfig y el tsconfig son JSON válido y ningún JS lleva /// <reference path> ─
        $editorFailures = self::withShell('64', fn(): array => self::checkEditorConfigs());

        //──── 65. Toda ruta pública está en la documentación de la API o excluida con su motivo ─
        $apiDocFailures = Distribution::applies('65', self::DISTRIBUTION_REQUIREMENTS[65]) ? self::withShell('65', fn(): array => self::checkApiDocumentation()) : [];

        //──── 66. Cada herramienta MCP del panel tiene una ruta de permiso que existe y un esquema válido ─
        $mcpToolFailures = self::checkMcpTools();

        //──── 67. Nadie lee las listas de tipos de UsersModel fuera de su registro (ADR 0078) ─
        $userTypeListFailures = self::checkUserTypeListReads();

        //──── 68. user-types.php se aplica entero y ningún módulo encendido asigna un tipo retirado (ADR 0078) ─
        $userTypesFileFailures = self::checkUserTypesFile();

        //Una login_redirect_route de otro dominio avisa y no falla (P416).
        $loginRedirect = get_config('login_redirect_route');
        $loginRedirectWarning = ProjectStart::loginRedirectHostWarning($loginRedirect, get_config('allowed_hosts'), get_config('allowed_hosts_infer_www') !== false, ProjectStart::absoluteURLParts($loginRedirect) !== null ? ProjectStart::loginLoopURLs() : [], (string) parse_url(baseurl(), PHP_URL_PATH), Config::get_allowed_langs());
        if ($loginRedirectWarning !== null) {
            echoTerminal("\e[33mAVISO:\e[39m login_redirect_route: {$loginRedirectWarning}");
        }

        //──── 69. Lo que las extensiones añaden a la organización del JSON-LD se aplica entero ─
        $structuredDataFailures = self::checkStructuredDataOrganization();

        //──── 70. Lo que envía cada formulario es lo que lee su acción (H423) ─────────────
        $formFieldFailures = Distribution::applies('70', self::DISTRIBUTION_REQUIREMENTS[70]) ? self::withShell('70', fn(): array => self::checkFormActionFields()) : [];

        //──── 71. El CSS propio no crece: el censo de SCSS solo baja (H163) ──────────────
        $scssCensusFailures = Distribution::applies('71', self::DISTRIBUTION_REQUIREMENTS[71]) ? self::withShell('71', fn(): array => self::checkScssCensus()) : [];

        //──── 72. El registro de escaparates no se pudre; lo desfasado y lo que no tiene escaparate se avisa (H220) ─
        $showcaseFailures = Distribution::applies('72', self::DISTRIBUTION_REQUIREMENTS[72]) ? self::withShell('72', fn(): array => self::checkShowcases()) : [];

        //──── 73. La puerta del desuso, en MODO INFORME: lista las marcas y no falla (H491 (7)) ─
        $deprecationGateFailures = self::checkDeprecationMarks();

        //──── 74. El mapa del código cuadra con el framework vivo (ADR 0091) ───────────
        try {
            $atlasFailures = self::checkAtlas();
        } catch (\Throwable $e) {
            $atlasFailures = ['el mapa del código falló al calcular: ' . get_class($e) . ': ' . $e->getMessage()];
        }

        //──── 75. El conmutador de prueba de los módulos solo se llama en las suites ─────
        $testingSwitchFailures = self::checkTestingSwitchCalls();

        //──── 76. Ningún .php de traducciones en la carpeta que escribe la web (ADR 0094) ─
        $legacyTranslationFailures = array_map(fn(string $file): string => ProjectTranslations::legacyMessage($file), ProjectTranslations::legacyFiles());

        //──── 77. Ningún include puede cargar código de una carpeta que escribe la web (ADR 0094) ─
        $writableIncludeFailures = Distribution::applies('77', self::DISTRIBUTION_REQUIREMENTS[77]) ? self::checkWritableIncludes() : [];

        //──── 78. Las marcas del mapa del código nombran lo que existe (ADR 0091) ───────
        try {
            $atlasMarkFailures = self::checkAtlasMarks();
        } catch (\Throwable $e) {
            $atlasMarkFailures = ['las marcas del mapa del código fallaron al calcular: ' . get_class($e) . ': ' . $e->getMessage()];
        }

        //──── 79. Cada acción que hace una persona en una pantalla tiene su recorrido real (ADR 0098) ─
        $walkthroughFailures = Distribution::applies('79', self::DISTRIBUTION_REQUIREMENTS[79]) ? self::withShell('79', fn(): array => self::checkWalkthroughActions()) : [];

        //──── 80. Toda plantilla con su propio <html> lleva los atributos del cargador (H654) ─
        $htmlLoaderFailures = self::checkHtmlLoaderAttributes();

        //──── 81. El literal del nombre de sesión no aparece fuera de SessionToken sin declararse (H427) ─
        $sessionLiteralFailures = Distribution::applies('81', self::DISTRIBUTION_REQUIREMENTS[81]) ? self::checkSessionNameLiterals() : [];

        //──── 82. Ninguna clase nueva sin estilo ni gancho en el marcado (L2) ────────────
        $unstyledFailures = Distribution::applies('82', self::DISTRIBUTION_REQUIREMENTS[82]) ? self::withShell('82', fn(): array => self::checkUnstyledClasses()) : [];

        //──── 83. Ningún control nativo de fecha ni de archivo donde el tema tiene el suyo ──
        $nativeInputFailures = self::checkNativeInputs();

        //──── 84. Ningún «Guardar» fuera de la barra común del panel (H787) ─────────────
        $looseSubmitFailures = self::checkLooseSubmits();

        //──── 85. Cada formulario de alta y de edición pinta la barra común (H787) ──────
        $formRouteFailures = Distribution::applies('85', self::DISTRIBUTION_REQUIREMENTS[85]) ? self::withShell('85', fn(): array => self::checkFormRoutesRender()) : [];

        //──── 86. Ningún mkdir() fuera de InheritedDirectory sin revisar (ADR 0104) ──────
        $looseMkdirFailures = Distribution::applies('86', self::DISTRIBUTION_REQUIREMENTS[86]) ? self::checkLooseMkdir() : [];

        //──── 87. El guion de permisos y su copia dentro del sitio son el mismo (ADR 0106) ─
        $permissionCopyFailures = self::checkPermissionScriptCopy();

        //──── 88. Ningún nombre interno nuevo en los comentarios de lo que viaja ─────────
        $internalNameFailures = Distribution::applies('88', self::DISTRIBUTION_REQUIREMENTS[88]) ? self::withShell('88', fn(): array => self::checkInternalNames()) : [];

        //──── 89 y 90. Avisos del diseño del sitio público: PROJECT.md viejo y los archivos del proyecto (ADR 0099) ─
        self::reportPublicSiteDesign();

        //──── 56. La matriz de permisos y lo declarado dicen lo mismo ───────────────────
        $matrixFailures = Distribution::applies('56', ['files/dev/permissions-matrix.json', 'files/dev/permissions-declared.json', self::PERMISSIONS_MATRIX_EXCEPTIONS_RELATIVE_PATH])
            ? self::checkPermissionsMatrixAgainstDeclared() : [];

        //──── El código propio de un clon (H366): línea base SOLO para las reglas de estilo ─
        $styleFailures = ['COMENTARIO' => $narrativeFailures, 'COLOR SUELTO' => $looseColorFailures, 'STYLE EN VISTA' => $inlineStyleFailures, 'ORDEN' => $orderFailures, 'DOCBLOCK HUÉRFANO' => $orphanFailures];
        if (TerminalData::instance()->getArgument('update-clone-baseline', 'no') === 'yes') {
            exit(self::writeCloneBaseline($styleFailures) ? 0 : 1);
        }
        [$styleFailures, $cloneFailures] = self::applyCloneBaseline($styleFailures);
        $frameworkWithClone = self::frameworkHasCloneBaseline(Distribution::root());
        if ($frameworkWithClone !== null) {
            $cloneFailures[] = $frameworkWithClone;
        }
        $narrativeFailures = $styleFailures['COMENTARIO'];
        $looseColorFailures = $styleFailures['COLOR SUELTO'];
        $inlineStyleFailures = $styleFailures['STYLE EN VISTA'];
        $orderFailures = $styleFailures['ORDEN'];
        $orphanFailures = $styleFailures['DOCBLOCK HUÉRFANO'];

        //──── Resultado ─────────────────────────────────────────────────────────────────
        $failures = count($cloneFailures) + count($sealedFailures) + count($docblockFailures) + count($signatureFailures)
         + count($loadFailures) + count($eclipseFailures) + count($overrideFailures)
         + count($deprecatedFailures) + count($toolchainFailures) + count($narrativeFailures)
         + count($executableFailures) + count($typeFailures) + count($volatileFailures)
         + count($forbiddenFailures) + count($universeFailures) + count($seedingFailures)
         + count($orderFailures) + count($orphanFailures) + count($mailDecisionFailures)
         + count($versiones['fallos']) + count($twinFailures) + count($returnFailures)
         + count($symlinkFailures) + count($langFailures) + count($tagFailures)
         + count($routeDeclFailures) + count($sqlFailures) + count($readingFailures)
         + count($baselineFailures) + count($identifierFailures) + count($interpolationFailures)
         + count($uploadFailures) + count($getRouteFailures) + count($bootLoadFailures) + count($exceptionMessageFailures)
         + count($sessionNameFailures) + count($loginUserDataFailures)
         + count($declaredPermissionFailures) + count($templateFailures)
         + count($deducedModelFailures) + count($columnRenameFailures) + count($capabilityFailures)
         + count($remnantFailures) + count($configOwnershipFailures) + count($aliasFailures)
         + count($docPathFailures) + count($docConfigFailures) + count($paddingFailures)
         + count($distributionFailures) + count($globalFailures) + count($dialogFailures) + count($frontConfigFailures)
         + count($routeDecidedFailures) + count($suiteAreaFailures) + count($looseColorFailures)
         + count($unstampedFailures) + count($matrixFailures) + count($docCliFailures) + count($docMethodFailures)
         + count($inlineStyleFailures) + count($publicSecurityFailures) + count($manualFailures) + count($versionDateFailures) + count($mailSenderFailures)
         + count($editorFailures) + count($apiDocFailures) + count($mcpToolFailures) + count($userTypeListFailures) + count($userTypesFileFailures)
         + count($structuredDataFailures) + count($formFieldFailures) + count($scssCensusFailures) + count($showcaseFailures)
         + count($deprecationGateFailures) + count($atlasFailures) + count($testingSwitchFailures)
         + count($legacyTranslationFailures) + count($writableIncludeFailures) + count($atlasMarkFailures) + count($walkthroughFailures)
         + count($htmlLoaderFailures) + count($sessionLiteralFailures) + count($unstyledFailures) + count($nativeInputFailures)
         + count($looseSubmitFailures) + count($formRouteFailures) + count($looseMkdirFailures)
         + count($permissionCopyFailures) + count($internalNameFailures);

        foreach ($cloneFailures as $line) {
            echoTerminal("\e[31mLÍNEA BASE DEL CLON:\e[39m {$line}");
        }
        foreach ($returnFailures as $line) {
            echoTerminal("\e[31mRETORNO:\e[39m {$line}");
        }
        foreach ($sessionNameFailures as $line) {
            echoTerminal("\e[31mSESIÓN:\e[39m {$line}");
        }
        foreach ($loginUserDataFailures as $line) {
            echoTerminal("\e[31mNAVEGADOR:\e[39m {$line}");
        }
        foreach ($declaredPermissionFailures as $line) {
            echoTerminal("\e[31mPERMISO:\e[39m {$line}");
        }
        foreach ($templateFailures as $line) {
            echoTerminal("\e[31mPLANTILLA:\e[39m {$line}");
        }
        foreach ($deducedModelFailures as $line) {
            echoTerminal("\e[31mMODELO:\e[39m {$line}");
        }
        foreach ($columnRenameFailures as $line) {
            echoTerminal("\e[31mCOLUMNA:\e[39m {$line}");
        }
        foreach ($capabilityFailures as $line) {
            echoTerminal("\e[31mCAPACIDAD:\e[39m {$line}");
        }
        foreach ($remnantFailures as $line) {
            echoTerminal("\e[31mRESTO:\e[39m {$line}");
        }
        foreach ($configOwnershipFailures as $line) {
            echoTerminal("\e[31mCONFIGURACIÓN:\e[39m {$line}");
        }
        foreach ($mailDecisionFailures as $line) {
            echoTerminal("\e[31mCORREO:\e[39m {$line}");
        }
        foreach ($aliasFailures as $line) {
            echoTerminal("\e[31mALIAS:\e[39m {$line}");
        }
        foreach ($paddingFailures as $line) {
            echoTerminal("\e[31mNÚMERO DE REGISTRO:\e[39m {$line}");
        }
        foreach ($sealedFailures as $line) {
            echoTerminal("\e[31mCIFRADO:\e[39m {$line}");
        }
        foreach ($globalFailures as $line) {
            echoTerminal("\e[31mLO GLOBAL:\e[39m {$line}");
        }
        foreach ($dialogFailures as $line) {
            echoTerminal("\e[31mDIÁLOGO DEL NAVEGADOR:\e[39m {$line}");
        }
        foreach ($frontConfigFailures as $line) {
            echoTerminal("\e[31mCABECERA:\e[39m {$line}");
        }
        foreach ($routeDecidedFailures as $line) {
            echoTerminal("\e[31mOPERACIÓN POR LA RUTA:\e[39m {$line}");
        }
        foreach ($suiteAreaFailures as $line) {
            echoTerminal("\e[31mÁREA DE SUITE:\e[39m {$line}");
        }
        foreach ($testingSwitchFailures as $line) {
            echoTerminal("\e[31mCONMUTADOR DE PRUEBA:\e[39m {$line}");
        }
        foreach ($legacyTranslationFailures as $line) {
            echoTerminal("\e[31mTRADUCCIONES EN PHP:\e[39m {$line}");
        }
        foreach ($writableIncludeFailures as $line) {
            echoTerminal("\e[31mCÓDIGO DESDE CARPETA ESCRIBIBLE:\e[39m {$line}");
        }
        foreach ($atlasMarkFailures as $line) {
            echoTerminal("\e[31mMARCA DEL MAPA:\e[39m {$line}");
        }
        foreach ($walkthroughFailures as $line) {
            echoTerminal("\e[31mACCIÓN SIN RECORRIDO:\e[39m {$line}");
        }
        foreach ($htmlLoaderFailures as $line) {
            echoTerminal("\e[31mCARGADOR EN <html>:\e[39m {$line}");
        }
        foreach ($sessionLiteralFailures as $line) {
            echoTerminal("\e[31mLITERAL DE SESIÓN:\e[39m {$line}");
        }
        foreach ($unstyledFailures as $line) {
            echoTerminal("\e[31mCLASE SIN ESTILO:\e[39m {$line}");
        }
        foreach ($nativeInputFailures as $line) {
            echoTerminal("\e[31mCONTROL NATIVO:\e[39m {$line}");
        }
        foreach ($looseSubmitFailures as $line) {
            echoTerminal("\e[31mENVÍO SUELTO:\e[39m {$line}");
        }
        foreach ($formRouteFailures as $line) {
            echoTerminal("\e[31mFORMULARIO SIN BARRA:\e[39m {$line}");
        }
        foreach ($permissionCopyFailures as $line) {
            echoTerminal("\e[31mGUION DE PERMISOS:\e[39m {$line}");
        }
        foreach ($internalNameFailures as $line) {
            echoTerminal("\e[31mNOMBRE INTERNO:\e[39m {$line}");
        }
        foreach ($looseMkdirFailures as $line) {
            echoTerminal("\e[31mCARPETA SIN HEREDAR:\e[39m {$line}");
        }
        foreach ($looseColorFailures as $line) {
            echoTerminal("\e[31mCOLOR SUELTO:\e[39m {$line}");
        }
        foreach ($inlineStyleFailures as $line) {
            echoTerminal("\e[31mSTYLE EN VISTA:\e[39m {$line}");
        }
        foreach ($scssCensusFailures as $line) {
            echoTerminal("\e[31mCENSO DE SCSS:\e[39m {$line}");
        }
        foreach ($showcaseFailures as $line) {
            echoTerminal("\e[31mESCAPARATES:\e[39m {$line}");
        }
        foreach ($unstampedFailures as $line) {
            echoTerminal("\e[31mSCSS SIN HUELLA:\e[39m {$line}");
        }
        foreach ($matrixFailures as $line) {
            echoTerminal("\e[31mMATRIZ DE PERMISOS:\e[39m {$line}");
        }
        foreach ($docCliFailures as $line) {
            echoTerminal("\e[31mDOCUMENTACIÓN:\e[39m {$line}");
        }
        foreach ($docMethodFailures as $line) {
            echoTerminal("\e[31mDOCUMENTACIÓN:\e[39m {$line}");
        }
        foreach ($publicSecurityFailures as $line) {
            echoTerminal("\e[31mDOCUMENTACIÓN:\e[39m {$line}");
        }
        foreach ($manualFailures as $line) {
            echoTerminal("\e[31mMANUAL:\e[39m {$line}");
        }
        foreach ($mailSenderFailures as $line) {
            echoTerminal("\e[31mCORREO SIN CATALOGAR:\e[39m {$line}");
        }
        foreach ($editorFailures as $line) {
            echoTerminal("\e[31mEDITOR:\e[39m {$line}");
        }
        foreach ($apiDocFailures as $line) {
            echoTerminal("\e[31mAPI:\e[39m {$line}");
        }
        foreach ($mcpToolFailures as $line) {
            echoTerminal("\e[31mHERRAMIENTA MCP:\e[39m {$line}");
        }
        foreach ($userTypeListFailures as $line) {
            echoTerminal("\e[31mLISTA DE TIPOS:\e[39m {$line}");
        }
        foreach ($userTypesFileFailures as $line) {
            echoTerminal("\e[31mTIPOS DE USUARIO:\e[39m {$line}");
        }
        foreach ($atlasFailures as $line) {
            echoTerminal("\e[31mMAPA DEL CÓDIGO:\e[39m {$line}");
        }
        foreach ($structuredDataFailures as $line) {
            echoTerminal("\e[31mDATOS ESTRUCTURADOS:\e[39m {$line}");
        }
        foreach ($formFieldFailures as $line) {
            echoTerminal("\e[31mFORMULARIO:\e[39m {$line}");
        }
        foreach ($versionDateFailures as $line) {
            echoTerminal("\e[31mFECHA DE VERSIÓN:\e[39m {$line}");
        }
        foreach ($distributionFailures as $line) {
            echoTerminal("\e[31mDISTRIBUCIÓN:\e[39m {$line}");
        }
        foreach ($docPathFailures as $line) {
            echoTerminal("\e[31mDOCUMENTACIÓN:\e[39m {$line}");
        }
        foreach ($docConfigFailures as $line) {
            echoTerminal("\e[31mDOCUMENTACIÓN:\e[39m {$line}");
        }
        foreach ($symlinkFailures as $line) {
            echoTerminal("\e[31mENLACE:\e[39m {$line}");
        }
        foreach ($langFailures as $line) {
            echoTerminal("\e[31mTRADUCCIÓN:\e[39m {$line}");
        }
        foreach ($tagFailures as $line) {
            echoTerminal("\e[31mETIQUETA:\e[39m {$line}");
        }
        foreach ($routeDeclFailures as $line) {
            echoTerminal("\e[31mRUTA SIN DECLARAR:\e[39m {$line}");
        }
        foreach ($sqlFailures as $line) {
            echoTerminal("\e[31mSQL CONCATENADO:\e[39m {$line}");
        }
        foreach ($readingFailures as $line) {
            echoTerminal("\e[31mFORMA DE LECTURA:\e[39m {$line}");
        }
        foreach ($baselineFailures as $line) {
            echoTerminal("\e[31mLÍNEA BASE:\e[39m {$line}");
        }
        foreach ($identifierFailures as $line) {
            echoTerminal("\e[31mSQL IDENTIFICADOR:\e[39m {$line}");
        }
        foreach ($interpolationFailures as $line) {
            echoTerminal("\e[31mSQL INTERPOLADO:\e[39m {$line}");
        }
        foreach ($uploadFailures as $line) {
            echoTerminal("\e[31mSUBIDAS:\e[39m {$line}");
        }
        foreach ($getRouteFailures as $line) {
            echoTerminal("\e[31mGET_ROUTE:\e[39m {$line}");
        }
        foreach ($exceptionMessageFailures as $line) {
            echoTerminal("\e[31mMENSAJE DE EXCEPCIÓN:\e[39m {$line}");
        }
        foreach ($bootLoadFailures as $line) {
            echoTerminal("\e[31mARRANQUE:\e[39m {$line}");
        }
        foreach ($docblockFailures as $line) {
            echoTerminal("\e[31mDOCBLOCK:\e[39m {$line}");
        }
        foreach ($signatureFailures as $line) {
            echoTerminal("\e[31mFIRMA:\e[39m {$line}");
        }
        foreach ($loadFailures as $line) {
            echoTerminal("\e[31mCARGA:\e[39m {$line}");
        }
        foreach ($eclipseFailures as $line) {
            echoTerminal("\e[31mECLIPSE:\e[39m {$line}");
        }
        foreach ($overrideFailures as $line) {
            echoTerminal("\e[31mRUTA:\e[39m {$line}");
        }
        foreach ($deprecatedFailures as $line) {
            echoTerminal("\e[31mDEPRECADA:\e[39m {$line}");
        }
        foreach ($toolchainFailures as $line) {
            echoTerminal("\e[31mINSTRUMENTAL:\e[39m {$line}");
        }
        foreach ($executableFailures as $line) {
            echoTerminal("\e[31mEJECUTABLE:\e[39m {$line}");
        }
        foreach ($typeFailures as $line) {
            echoTerminal("\e[31mTIPO:\e[39m {$line}");
        }
        foreach ($volatileFailures as $line) {
            echoTerminal("\e[31mVOLÁTIL:\e[39m {$line}");
        }
        foreach ($narrativeFailures as $line) {
            echoTerminal("\e[31mCOMENTARIO:\e[39m {$line}");
        }
        foreach ($forbiddenFailures as $line) {
            echoTerminal("\e[31mPROHIBIDAS:\e[39m {$line}");
        }
        foreach ($universeFailures as $line) {
            echoTerminal("\e[31mUNIVERSO:\e[39m {$line}");
        }
        foreach ($seedingFailures as $line) {
            echoTerminal("\e[31mINSTANTÁNEA:\e[39m {$line}");
        }
        foreach ($orderFailures as $line) {
            echoTerminal("\e[31mORDEN:\e[39m {$line}");
        }
        foreach ($orphanFailures as $line) {
            echoTerminal("\e[31mDOCBLOCK HUÉRFANO:\e[39m {$line}");
        }
        foreach ($versiones['fallos'] as $line) {
            echoTerminal("\e[31mVERSIÓN:\e[39m {$line}");
        }
        foreach ($versiones['avisos'] as $line) {
            echoTerminal("\e[33mVERSIÓN:\e[39m {$line}");
        }
        foreach ($twinFailures as $line) {
            echoTerminal("\e[31mRAMAS GEMELAS:\e[39m {$line}");
        }

        if ($failures === 0) {
            echoTerminal("\e[32mOK:\e[39m docblocks, firmas, carga, eclipses, rutas, deprecadas, instrumental, comentarios, bits de ejecución, tipos, volátiles, rutas prohibidas, universo de análisis, instantáneas, orden de propiedades, docblocks, ramas gemelas, línea base de PHPStan, permisos declarados, plantillas de las vistas, el modelo asignado de cada controlador, capacidades anunciadas, restos de la campaña, de quién es cada configuración, las rutas y las claves de configuración que nombra la documentación, las listas de tipos de usuario, el archivo de tipos de usuario, el mapa del código, las marcas del mapa, las acciones sin recorrido, los atributos del cargador en cada <html>, el literal del nombre de sesión, las clases sin estilo, los controles nativos de fecha y de archivo, los nombres internos en los comentarios de lo que viaja, la distribución pública, lo que envía cada formulario contra lo que lee su acción, el conmutador de prueba de los módulos y carga del arranque sin novedad. Las versiones de los paquetes y el diseño del sitio público (PROJECT.md y los archivos del proyecto) se informan arriba: avisan, no fallan.");
            if (self::$withoutShell > 0) {
                echoTerminal("\e[33mSIN PROCESOS:\e[39m " . self::$withoutShell . ' comprobación(es) NO se hicieron, cada una con su línea «' . Shell::NOT_APPLICABLE . '» arriba: el OK solo vale para las demás.');
            }
            if (Distribution::announcedCount() > 0) {
                echoTerminal("\e[33mEN LA DISTRIBUCIÓN:\e[39m " . Distribution::announcedCount() . ' comprobación(es) NO se hicieron, cada una con su línea «'
                    . Distribution::NOT_APPLICABLE . '» arriba: el OK solo vale para las demás.');
            }
            //Una comprobación que no se hizo no avala nada (LEY 13): sin procesos, la tarea llega a su resumen y sale con 1.
            if (self::$withoutShell > 0) {
                echoTerminal("\e[33m*** {$titleTask}, tarea finalizada SIN HACER " . self::$withoutShell . ' COMPROBACIÓN(ES): ' . Shell::processesReason() . " ***\e[39m");
                exit(1);
            }
            echoTerminal("\e[32m*** {$titleTask}, tarea finalizada ***\e[39m");
            exit(0);
        }

        if (self::$withoutShell > 0) {
            echoTerminal("\e[33mSIN PROCESOS:\e[39m " . self::$withoutShell . ' comprobación(es) NO se hicieron, cada una con su línea «' . Shell::NOT_APPLICABLE . '» arriba.');
        }
        echoTerminal("\e[31mFALLOS: {$failures}\e[39m");
        echoTerminal("\e[33mSi los cambios son intencionados, regenera la instantánea con:\e[39m");
        echoTerminal("  bin/cli verify-integrity update-snapshot=yes");
        echoTerminal("\e[31m*** {$titleTask}, tarea finalizada CON FALLOS ***\e[39m");
        exit(1);
    }

    /**
     * Archivos PHP a analizar, con ruta relativa a `src/`.
     *
     * @return string[]
     */
    protected static function collectFiles(): array
    {
        $base = rtrim(str_replace('\\', '/', basepath('')), '/');
        $result = [];

        foreach (self::SCAN_PATHS as $relative) {
            $absolute = $base . '/' . $relative;

            if (is_file($absolute)) {
                $result[] = $relative;
                continue;
            }
            if (!is_dir($absolute)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($absolute, \RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getPathname());
                $result[] = ltrim(str_replace($base, '', $path), '/');
            }
        }

        sort($result);
        return $result;
    }

    /**
     * Docblocks sin cerrar.
     *
     * Dos señales, porque cada una cubre un caso que la otra no ve:
     *
     *   a) Recuento desbalanceado de `/**` frente a `* /`. Detecta que a un docblock le
     *      falta el cierre.
     *   b) Un token de docblock que contiene `function `. Eso solo puede pasar si el
     *      comentario se tragó código, que es el daño real: el método deja de existir.
     *
     * @param string[] $files
     * @return string[]
     */
    protected static function checkDocblocks(array $files): array
    {
        $failures = [];
        $base = rtrim(str_replace('\\', '/', basepath('')), '/');

        $ilegibles = 0;

        foreach ($files as $relative) {
            $content = @file_get_contents($base . '/' . $relative);
            if (!is_string($content)) {
                //NO SE DESCARTA EN SILENCIO: se cuenta y se publica abajo. LEY 15.
                $ilegibles++;
                continue;
            }

            //Se tokeniza y no se cuenta texto: «image/*» dentro de una cadena produce decenas de falsos positivos.
            foreach (@token_get_all($content) ?: [] as $token) {
                if (!is_array($token)) {
                    continue;
                }
                if (!in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true)) {
                    continue;
                }
                $text = $token[1];
                if (!str_starts_with($text, '/*')) {
                    continue; //comentario de línea
                }

                //(a) Comentario de bloque sin cerrar hasta el final del archivo.
                if (substr(rtrim($text), -2) !== '*/') {
                    $failures[] = "{$relative}:{$token[2]}: comentario de bloque sin cerrar";
                    continue;
                }

                //Se exige que la línea no empiece por «*»: sin esa condición, un docblock que MENCIONE una firma da falso positivo.
                if (self::hasSwallowedDeclaration($text)) {
                    $failures[] = "{$relative}:{$token[2]}: un docblock se tragó una declaración de función; le falta el cierre";
                }
            }
        }

        echoTerminal("\e[94mINFO:\e[39m " . (count($files) - $ilegibles) . " archivo(s) con sus docblocks comprobados"
            . ($ilegibles > 0 ? ", {$ilegibles} ilegible(s) y por tanto SIN comprobar." : ", ninguno ilegible."));

        return $failures;
    }

    /**
     * Inventario de firmas por archivo.
     *
     * Se usa el analizador léxico de PHP en vez de expresiones regulares: así una
     * declaración comentada no cuenta, que es justo lo que hay que distinguir.
     *
     * @param string[] $files
     * @return array<string,string[]>
     */
    protected static function collectSignatures(array $files): array
    {
        $base = rtrim(str_replace('\\', '/', basepath('')), '/');
        $inventory = [];

        foreach ($files as $relative) {
            $content = @file_get_contents($base . '/' . $relative);
            if (!is_string($content)) {
                continue;
            }

            $tokens = @token_get_all($content);
            if (!is_array($tokens)) {
                continue;
            }

            $signatures = [];
            $context = '';
            $total = count($tokens);

            for ($i = 0; $i < $total; $i++) {
                $token = $tokens[$i];
                if (!is_array($token)) {
                    continue;
                }

                //Contexto: clase, interfaz, trait o enum
                if (in_array($token[0], [\T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM], true)) {
                    $name = self::nextName($tokens, $i, $total);
                    if ($name !== null) {
                        $context = $name;
                    }
                    continue;
                }

                if ($token[0] !== \T_FUNCTION) {
                    continue;
                }

                $name = self::nextName($tokens, $i, $total);
                if ($name === null) {
                    continue; //closure o función flecha: no tiene nombre que vigilar
                }

                $signatures[] = $context !== '' ? "{$context}::{$name}" : $name;
            }

            if (count($signatures) > 0) {
                sort($signatures);
                $inventory[$relative] = array_values(array_unique($signatures));
            }
        }

        ksort($inventory);
        return $inventory;
    }

    /**
     * Siguiente token con nombre a partir de una posición, saltando espacios.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @param int $from
     * @param int $total
     * @return string|null
     */
    protected static function nextName(array $tokens, int $from, int $total): ?string
    {
        for ($j = $from + 1; $j < $total; $j++) {
            $next = $tokens[$j];
            if (is_array($next) && in_array($next[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }
            if (is_array($next) && $next[0] === \T_STRING) {
                return $next[1];
            }
            //`&` de retorno por referencia
            if ($next === '&') {
                continue;
            }
            return null;
        }
        return null;
    }

    /**
     * @param string $path
     * @param array<string,string[]> $signatures
     * @return void
     */
    protected static function writeSnapshot(string $path, array $signatures): void
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $content = json_encode($signatures, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        file_put_contents($path, is_string($content) ? $content . "\n" : '{}');
    }

    /**
     * Compara el inventario actual contra la instantánea.
     *
     * Solo se reportan DESAPARICIONES. Una firma nueva no es un fallo: es trabajo
     * normal. Lo que nunca debe pasar en silencio es que algo deje de existir.
     *
     * @param string $path
     * @param array<string,string[]> $signatures
     * @return string[]
     */
    protected static function compareSignatures(string $path, array $signatures): array
    {
        if (!is_file($path)) {
            return [
                "no existe la instantánea en " . self::SNAPSHOT_RELATIVE_PATH . "; genérala con: bin/cli verify-integrity update-snapshot=yes",
            ];
        }

        $rawContent = @file_get_contents($path);
        $previousInventory = is_string($rawContent) ? json_decode($rawContent, true) : null;
        if (!is_array($previousInventory)) {
            return ["la instantánea " . self::SNAPSHOT_RELATIVE_PATH . " no es JSON válido"];
        }

        $failures = [];

        foreach ($previousInventory as $file => $before) {
            if (!is_array($before)) {
                continue;
            }

            //Un archivo borrado a propósito no es un fallo estructural, pero sí conviene
            //verlo: es la diferencia entre «lo borré» y «se lo tragó un comentario».
            if (!array_key_exists($file, $signatures)) {
                if (!is_file(rtrim(str_replace('\\', '/', basepath('')), '/') . '/' . $file)) {
                    continue; //archivo eliminado; nada que comparar
                }
                $failures[] = "{$file}: el archivo existe pero ya no declara ninguna función (antes: " . count($before) . ")";
                continue;
            }

            $missingSignatures = array_diff($before, $signatures[$file]);
            foreach ($missingSignatures as $missing) {
                $failures[] = "{$file}: desapareció {$missing}()";
            }
        }

        return $failures;
    }

    /**
     * Raíces PSR-4 del proyecto: prefijo de namespace => directorio relativo a `src/`.
     *
     * `src/app/classes` lo registra el autoloader PROPIO (`config/autoloads.php`) como raíz
     * sin prefijo; `app/core/psr4/PiecesPHP/Core` lo registra Composer. Si se añade una
     * raíz nueva en cualquiera de los dos sitios, va aquí también o deja de comprobarse.
     *
     * @var array<string,string>
     */
    const PSR4_ROOTS = [
        '' => 'app/classes',
        'PiecesPHP\\Core\\' => 'app/core/psr4/PiecesPHP/Core',
    ];

    /**
     * Comprueba que toda clase declarada bajo una raíz PSR-4 se llame como su ruta manda y
     * se pueda CARGAR de verdad.
     *
     * Dos comprobaciones, porque ninguna cubre a la otra:
     *
     *   1. RUTA CONTRA NAMESPACE. El FQCN esperado sale de la RUTA; el declarado, del
     *      archivo. Es la única forma de detectar un `namespace` perdido o equivocado —
     *      derivar el nombre del propio archivo es circular y no detecta nada.
     *   2. CARGA REAL con `class_exists($fqcn, true)`, que atrapa un padre, interfaz o trait
     *      que no resuelve.
     *
     * `composer dump-autoload --strict-psr` NO sirve aquí: el `psr-4` de `composer.json`
     * solo declara `PiecesPHP\Core\`, así que no ve nada de `src/app/classes`, que es donde
     * vive la mayoría del código propio.
     *
     * LO QUE NINGUNA ATRAPA, para que nadie confíe de más en esta puerta: un `use` que falta
     * y solo se referencia DENTRO del cuerpo de un método. La clase se declara y se carga
     * sin problema; el fallo aparece al ejecutar esa línea, y eso solo lo caza una prueba.
     *
     * @param string[] $files rutas relativas a `src/`
     * @return string[]
     */
    protected static function checkClassesAreLoadable(array $files): array
    {
        $failures = [];
        //`basepath('')` resuelve a la raíz del repositorio; el código vive un nivel dentro.
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $srcRoot = is_dir($repoRoot . '/src/app') ? $repoRoot . '/src' : $repoRoot;

        $checked = 0;

        foreach ($files as $relative) {
            $relative = str_replace('\\', '/', $relative);

            $prefix = null;
            $rootDir = null;
            foreach (self::PSR4_ROOTS as $namespacePrefix => $directory) {
                if (mb_strpos($relative, $directory . '/') === 0) {
                    $prefix = $namespacePrefix;
                    $rootDir = $directory;
                    break;
                }
            }
            if ($rootDir === null) {
                continue;
            }

            $code = @file_get_contents($srcRoot . '/' . $relative);
            if ($code === false) {
                continue;
            }

            $declared = self::declaredClass($code);
            if ($declared === null) {
                //Vistas y archivos de configuración no declaran clase: no es un fallo.
                continue;
            }

            $withoutExtension = mb_substr($relative, mb_strlen($rootDir) + 1, -4);
            $expected = $prefix . str_replace('/', '\\', $withoutExtension);
            $checked++;

            if ($declared !== $expected) {
                $failures[] = $relative . ' — declara ' . $declared . ' y su ruta exige ' . $expected;
                continue;
            }

            //En proceso y no en subproceso: el framework registra su propio autoloader además del de Composer.
            try {
                $exists = class_exists($declared, true)
                    || interface_exists($declared, true)
                    || trait_exists($declared, true)
                    || enum_exists($declared, true);
                if (!$exists) {
                    $failures[] = $relative . ' — ' . $declared . ' no se puede cargar';
                }
            } catch (\Throwable $e) {
                $failures[] = $relative . ' — ' . mb_substr($e->getMessage(), 0, 90);
            }
        }

        echoTerminal("\e[94mINFO:\e[39m {$checked} clases comprobadas contra su ruta PSR-4.");

        return $failures;
    }

    /**
     * FQCN declarado en un archivo, o null si no declara ninguna clase con nombre.
     *
     * Se lee por ESTRUCTURA con `token_get_all()`, nunca por línea ni por expresión regular:
     * es la tercera regla del proyecto y hay tres incidentes detrás.
     *
     * @param string $code
     * @return string|null
     */
    protected static function declaredClass(string $code): ?string
    {
        $tokens = @token_get_all($code);
        $total = count($tokens);
        $namespace = '';

        for ($i = 0; $i < $total; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_NAMESPACE) {
                $namespace = '';
                for ($j = $i + 1; $j < $total; $j++) {
                    if ($tokens[$j] === ';' || $tokens[$j] === '{') {
                        break;
                    }
                    if (is_array($tokens[$j]) && !in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $namespace .= $tokens[$j][1];
                    }
                }
                continue;
            }
            if (in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                //`Foo::class` no declara nada, y una clase anónima no tiene nombre.
                $previous = $tokens[$i - 1] ?? null;
                if (is_array($previous) && $previous[0] === T_DOUBLE_COLON) {
                    continue;
                }
                $name = self::nextName($tokens, $i + 1, $total);
                if ($name !== null) {
                    return ($namespace !== '' ? $namespace . '\\' : '') . $name;
                }
            }
        }

        return null;
    }

    /**
     * Eclipses CONOCIDOS y aceptados, con su razón y la condición que los retira.
     *
     * Esta lista no es una lista de excepciones cómodas: es un registro. Un eclipse que
     * no esté aquí hace fallar la comprobación, y una entrada de aquí cuyo eclipse ya no
     * exista TAMBIÉN la hace fallar. Lo segundo importa tanto como lo primero: una
     * supresión que sobrevive a su motivo es una mentira que nadie vuelve a leer.
     *
     * @var array<string,array{reason:string,retiredWhen:string}>
     */
    const KNOWN_ECLIPSES = [
        'PiecesPHP\\Core\\Database\\Meta\\MetaProperty' => [
            'reason' => 'Dos LINAJES distintos, no dos versiones: la del núcleo se apoya en '
                . 'EntityMapper y la del paquete en ORM. Aquí solo está poblado el primero '
                . '(35 clases contra 0), así que la del núcleo es la única que funciona. '
                . 'Ver T16 en .agents/context/18-siguientes-ventanas.md.',
            'retiredWhen' => 'Cuando EntityMapper y ORM se unifiquen, o cuando el núcleo '
                . 'deje de declarar esta clase.',
        ],
    ];

    /**
     * Comprueba que el núcleo no ECLIPSE una clase de ningún paquete `piecesphp/*`.
     *
     * El mecanismo es estructural y no accidental: PSR-4 resuelve por PREFIJO MÁS LARGO.
     * Los paquetes registran `PiecesPHP\` => `src/`; el proyecto registra
     * `PiecesPHP\Core\` => `app/core/psr4/PiecesPHP/Core`. Como el segundo prefijo es más
     * largo, CUALQUIER clase que el núcleo declare bajo `PiecesPHP\Core\` gana siempre, y
     * lo hace EN SILENCIO: no hay aviso, no hay error, y las dos clases pueden no tener
     * nada que ver entre sí.
     *
     * Ya pasó una vez —`MetaProperty`— y el coste no fue el eclipse en sí, sino que un
     * arreglo aplicado al archivo del paquete no llegaba aquí y nadie tenía forma de
     * saberlo. Esta puerta es lo único que impide que se repita.
     *
     * Los prefijos de cada paquete se LEEN de su `composer.json`, no se dan por sabidos:
     * si un paquete cambia su `psr-4`, la comprobación se adapta en vez de dejar de mirar.
     *
     * @param string[] $files rutas relativas a `src/`
     * @return string[]
     */
    protected static function checkPackageEclipses(array $files): array
    {
        $failures = [];
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $srcRoot = is_dir($repoRoot . '/src/app') ? $repoRoot . '/src' : $repoRoot;
        $vendorDir = $srcRoot . '/vendor/piecesphp';

        //Prefijo PSR-4 => directorio absoluto, por paquete.
        $packages = [];
        foreach (glob($vendorDir . '/*', \GLOB_ONLYDIR) ?: [] as $packageDir) {
            $manifest = $packageDir . '/composer.json';
            if (!is_file($manifest)) {
                continue;
            }
            $raw = @file_get_contents($manifest);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data)) {
                continue;
            }
            $psr4 = $data['autoload']['psr-4'] ?? [];
            if (!is_array($psr4) || count($psr4) === 0) {
                continue;
            }
            $roots = [];
            foreach ($psr4 as $prefix => $directories) {
                foreach ((array) $directories as $directory) {
                    $roots[(string) $prefix][] = rtrim($packageDir . '/' . trim((string) $directory, '/'), '/');
                }
            }
            $packages[basename($packageDir)] = $roots;
        }

        //Cero paquetes NO es un aprobado: la puerta no está mirando, y tiene que decirlo en voz alta.
        if (count($packages) === 0) {
            return ['no se encontró ningún paquete en ' . $vendorDir . ': la comprobación no pudo mirar nada'];
        }

        $eclipsed = [];

        foreach ($files as $relative) {
            $relative = str_replace('\\', '/', $relative);

            $insideRoot = false;
            foreach (self::PSR4_ROOTS as $directory) {
                if (mb_strpos($relative, $directory . '/') === 0) {
                    $insideRoot = true;
                    break;
                }
            }
            if (!$insideRoot) {
                continue;
            }

            $code = @file_get_contents($srcRoot . '/' . $relative);
            if ($code === false) {
                continue;
            }
            $declared = self::declaredClass($code);
            if ($declared === null) {
                continue;
            }

            foreach ($packages as $packageName => $roots) {
                foreach ($roots as $prefix => $directories) {
                    if ($prefix !== '' && mb_strpos($declared, $prefix) !== 0) {
                        continue;
                    }
                    $sub = mb_substr($declared, mb_strlen($prefix));
                    foreach ($directories as $directory) {
                        $candidate = $directory . '/' . str_replace('\\', '/', $sub) . '.php';
                        if (is_file($candidate)) {
                            $eclipsed[$declared][$packageName] = $relative;
                        }
                    }
                }
            }
        }

        foreach ($eclipsed as $fqcn => $packagesByName) {
            if (array_key_exists($fqcn, self::KNOWN_ECLIPSES)) {
                continue;
            }
            $failures[] = $fqcn . ' — declarada en ' . reset($packagesByName)
                . ' y también en el paquete ' . implode(', ', array_keys($packagesByName))
                . '. El núcleo gana por prefijo más largo y la del paquete no se ejecuta jamás aquí.'
                . ' Si es a propósito, va a KNOWN_ECLIPSES con su razón y su condición de retirada.';
        }

        foreach (self::KNOWN_ECLIPSES as $fqcn => $entry) {
            if (!array_key_exists($fqcn, $eclipsed)) {
                $failures[] = $fqcn . ' — figura en KNOWN_ECLIPSES pero ya no colisiona con ningún paquete.'
                    . ' La entrada sobrevivió a su motivo: retírala.';
            }
        }

        $total = count($eclipsed);
        echoTerminal("\e[94mINFO:\e[39m " . count($packages) . " paquetes examinados, {$total} eclipses encontrados"
            . ($total > 0 ? ' (' . count(self::KNOWN_ECLIPSES) . ' registrados).' : '.'));

        return $failures;
    }

    /**
     * Ruta del trait que aporta los tres métodos de ruta, relativa a `src/`.
     *
     * @var string
     */
    const ROUTING_TRAIT_PATH = 'app/core/psr4/PiecesPHP/Core/Routing/ControllerRoutingTrait.php';

    /**
     * Los tres métodos que el trait aporta y que un controlador puede sobreescribir.
     *
     * @var string[]
     */
    const ROUTE_METHODS = ['routeName', 'allowedRoute', '_allowedRoute'];

    /**
     * SOBREESCRITURAS DE RUTA AUTORIZADAS: `FQCN::método` => razón.
     *
     * Cada entrada es una respuesta escrita a una sola pregunta: **¿este método DECIDE algo
     * que el trait no decide?** Si la respuesta es no, el método sobra y se borra; el
     * criterio no es el parecido con el cuerpo canónico, que fue el criterio anterior y
     * dejaba vivas dieciséis copias que no hacían nada.
     *
     * @var array<string,string>
     */
    /** La línea base del código propio de un clon (H366): la crea el clon con update-clone-baseline=yes; en el framework no existe. */
    const CLONE_BASELINE_RELATIVE_PATH = 'files/clone/verify-integrity.json';
    /** Las reglas de estilo que admite esa línea base. Las de funcionamiento y seguridad nunca. */
    const CLONE_STYLE_RULES = ['COMENTARIO', 'COLOR SUELTO', 'STYLE EN VISTA', 'ORDEN', 'DOCBLOCK HUÉRFANO'];

    const KNOWN_ROUTE_OVERRIDES = [
        //──── Propiedad del recurso ────────────────────────────────────────────────────
        'News\\Controllers\\NewsController::_allowedRoute' => 'actions-delete: solo el creador, o los tipos de NewsMapper::CAN_DELETE_ALL.',
        'PiecesPHP\\BuiltIn\\Banner\\Controllers\\BuiltInBannerController::_allowedRoute' => 'actions-delete: solo el creador, o BuiltInBannerMapper::CAN_DELETE_ALL.',
        'Documents\\Controllers\\DocumentsController::_allowedRoute' => 'Borrado y edición: el creador, el encargado de la organización del creador (P414 b), o CAN_DELETE_ALL / CAN_EDIT_ALL.',
        'Forms\\DocumentTypes\\Controllers\\DocumentTypesController::_allowedRoute' => 'Borrado y edición: el creador, el encargado de la organización del creador (P414 b), o CAN_DELETE_ALL / CAN_EDIT_ALL.',
        'Forms\\Categories\\Controllers\\CategoriesController::_allowedRoute' => 'Borrado y edición: el creador, el encargado de la organización del creador (P414 b), o CAN_DELETE_ALL / CAN_EDIT_ALL.',

        //──── Propiedad del recurso MÁS pertenencia a la organización ──────────────────
        'Publications\\Controllers\\PublicationsController::_allowedRoute' => 'Borrado y edición: creador o autor, o administrador de la MISMA organización que el creador, o CAN_DELETE_ALL / CAN_EDIT_ALL.',
        'Organizations\\Controllers\\MyOrganizationProfileController::_allowedRoute' => 'Rutas del perfil de organización: solo el administrador de esa organización, o PROFILE_EDITOR_SUPER. Sin organización, deniega.',
        'Organizations\\Controllers\\OrganizationsController::_allowedRoute' => 'Borrado y edición: protege la organización inicial (INITIAL_ID_GLOBAL), y permite al editor de su propia organización o a su administrador. Respeta DISABLE_NORMAL_EDIT_FORM.',

        //──── Política de la base y suplantación ───────────────────────────────────────
        'PiecesPHP\\Mcp\\Controllers\\McpApiKeysMineController::_allowedRoute' => 'actions-add: solo si la política de claves deja crear al tipo (McpApiKeysPolicy::canCreate) y sin suplantar; actions-revoke: sin suplantar.',

        //──── Registro protegido ───────────────────────────────────────────────────────
        'News\\Controllers\\NewsCategoryController::_allowedRoute' => 'actions-delete: impide borrar la categoría UNCATEGORIZED_ID, a la que caen las noticias sin categoría.',
        'Publications\\Controllers\\PublicationsCategoryController::_allowedRoute' => 'actions-delete: impide borrar la categoría UNCATEGORIZED_ID y las que el proyecto protege (publications_protected_categories).',
    ];

    /**
     * La línea base del clon (H366): `style` (regla => archivo => cifra), `overrides` (`Clase::método` => motivo) y `obfuscation`, y
     * lo que no se pudo leer. Sin archivo, todo vacío y nada cambia. `PCSPHP_CLONE_BASELINE` cambia la ruta (las pruebas).
     *
     * @return array{exists:bool,path:string,style:array<string,array<string,int>>,overrides:array<string,string>,obfuscation:array<string,string>,errors:string[]}
     */
    protected static function cloneBaseline(): array
    {
        $path = getenv('PCSPHP_CLONE_BASELINE') ?: Distribution::root() . '/' . self::CLONE_BASELINE_RELATIVE_PATH;
        $result = ['exists' => is_file($path), 'path' => $path, 'style' => [], 'overrides' => [], 'obfuscation' => [], 'errors' => []];
        if (!$result['exists']) {
            return $result;
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            $result['errors'][] = "{$path} no es JSON válido: la línea base del clon no se aplica";
            return $result;
        }
        foreach ((array) ($data['style'] ?? []) as $rule => $files) {
            if (!in_array($rule, self::CLONE_STYLE_RULES, true)) {
                $result['errors'][] = "{$path}: «{$rule}» no es una regla de estilo; solo admite " . implode(', ', self::CLONE_STYLE_RULES);
                continue;
            }
            foreach ((array) $files as $file => $count) {
                if (is_string($file) && is_int($count) && $count > 0) {
                    $result['style'][$rule][$file] = $count;
                }
            }
        }
        foreach ((array) ($data['route_overrides'] ?? []) as $key => $reason) {
            if (!is_string($key) || preg_match('/^[\\\\\w]+::(routeName|allowedRoute|_allowedRoute)$/', $key) !== 1 || !is_string($reason) || trim($reason) === '') {
                $result['errors'][] = "{$path}: la sobreescritura «" . (is_string($key) ? $key : '?') . '» necesita la forma Clase::routeName|allowedRoute|_allowedRoute y su motivo';
                continue;
            }
            $result['overrides'][$key] = $reason;
        }
        //Los usos de obfuscate()/deobfuscate() del proyecto (H369), como Clase::método: ofuscar no guarda un secreto.
        foreach ((array) ($data['obfuscation'] ?? []) as $key => $reason) {
            if (!is_string($key) || preg_match('/^[\\\\\w]+::\w+$/', $key) !== 1 || !is_string($reason) || trim($reason) === '') {
                $result['errors'][] = "{$path}: el uso de ofuscación «" . (is_string($key) ? $key : '?') . '» necesita la forma Clase::método y su motivo';
                continue;
            }
            $result['obfuscation'][$key] = $reason;
        }
        return $result;
    }

    /**
     * El repositorio del framework (se reconoce por bin/distribution-exclude.txt, que no viaja) no puede tener la línea base
     * de un proyecto: escondería sus propios fallos de estilo. El mensaje, o null si no pasa.
     *
     * @param string $root La raíz del repositorio
     * @return string|null
     */
    protected static function frameworkHasCloneBaseline(string $root): ?string
    {
        if (!is_file($root . '/' . self::CLONE_BASELINE_RELATIVE_PATH) || !is_file($root . '/bin/distribution-exclude.txt')) {
            return null;
        }
        return self::CLONE_BASELINE_RELATIVE_PATH . ' es de un proyecto, no del framework: este repositorio es el del framework'
            . ' (tiene bin/distribution-exclude.txt) y sus fallos de estilo no se congelan. Quita el archivo.';
    }

    /**
     * El archivo y la cifra de un fallo de estilo, o null si la línea no es de un archivo (un resumen).
     *
     * @param string $rule
     * @param string $line
     * @return array{0:string,1:int}|null
     */
    protected static function cloneStyleEntry(string $rule, string $line): ?array
    {
        return match ($rule) {
            'ORDEN', 'COLOR SUELTO', 'DOCBLOCK HUÉRFANO' => preg_match('/^(\S+?):\d+ — /u', $line, $m) === 1 ? [$m[1], 1] : null,
            'COMENTARIO' => preg_match('/^(\S+) — (?:\d+ bloque\(s\) narrativo\(s\), (\d+) líneas de prosa|la prosa narrativa CRECIÓ de \d+ a (\d+) líneas)/u', $line, $m) === 1
                ? [$m[1], (int) (($m[3] ?? '') !== '' ? $m[3] : ($m[2] ?? '0'))] : null,
            'STYLE EN VISTA' => preg_match('/^(\S+): \d+ -> (\d+)$/u', $line, $m) === 1 ? [$m[1], (int) $m[2]] : null,
            default => null,
        };
    }

    /**
     * La cifra de cada archivo en los fallos de una regla de estilo: ORDEN, COLOR SUELTO y DOCBLOCK HUÉRFANO cuentan líneas; COMENTARIO, las
     * líneas de prosa; STYLE EN VISTA, los style=".
     *
     * @param string $rule
     * @param string[] $lines
     * @return array<string,int>
     */
    protected static function cloneStyleCounts(string $rule, array $lines): array
    {
        $counts = [];
        foreach ($lines as $line) {
            $entry = self::cloneStyleEntry($rule, $line);
            if ($entry !== null) {
                $counts[$entry[0]] = in_array($rule, ['ORDEN', 'COLOR SUELTO', 'DOCBLOCK HUÉRFANO'], true) ? ($counts[$entry[0]] ?? 0) + $entry[1] : max($counts[$entry[0]] ?? 0, $entry[1]);
            }
        }
        ksort($counts);
        return $counts;
    }

    /**
     * Aplica la línea base del clon a los fallos de estilo: por regla y por archivo, lo que no supera la cifra congelada no
     * falla; lo que la supera, o un archivo que no está, sí. Lo que baja avisa para regenerar. Devuelve los fallos de estilo
     * que quedan y los del propio archivo.
     *
     * @param array<string,string[]> $styleFailures
     * @return array{0:array<string,string[]>,1:string[]}
     */
    protected static function applyCloneBaseline(array $styleFailures): array
    {
        $baseline = self::cloneBaseline();
        if (!$baseline['exists']) {
            return [$styleFailures, []];
        }
        $suppressed = 0;
        $lower = [];
        foreach ($styleFailures as $rule => $lines) {
            $frozen = $baseline['style'][$rule] ?? [];
            $counts = self::cloneStyleCounts($rule, $lines);
            $kept = [];
            $keptFile = false;
            foreach ($lines as $line) {
                $entry = self::cloneStyleEntry($rule, $line);
                if ($entry === null) {
                    continue;
                }
                $now = $counts[$entry[0]];
                if (isset($frozen[$entry[0]]) && $now <= $frozen[$entry[0]]) {
                    $suppressed++;
                    continue;
                }
                $kept[] = $line . (isset($frozen[$entry[0]]) ? " [línea base del clon: {$frozen[$entry[0]]}; ahora {$now}]" : '');
                $keptFile = true;
            }
            //Las líneas que no son de un archivo (el resumen de un censo) siguen si queda algún fallo de archivo en la regla.
            foreach ($lines as $line) {
                if (self::cloneStyleEntry($rule, $line) === null && ($keptFile || $counts === [])) {
                    $kept[] = $line;
                }
            }
            foreach ($frozen as $file => $count) {
                if (($counts[$file] ?? 0) < $count) {
                    $lower[] = "{$rule} {$file}: {$count} -> " . ($counts[$file] ?? 0);
                }
            }
            $styleFailures[$rule] = $kept;
        }
        echoTerminal("\e[94mINFO:\e[39m línea base del clon ({$baseline['path']}): {$suppressed} fallo(s) de estilo congelado(s) en "
            . implode(', ', self::CLONE_STYLE_RULES) . '; ' . count($baseline['overrides']) . ' sobreescritura(s) de ruta del clon.');
        if ($lower !== []) {
            echoTerminal("\e[33mAVISO:\e[39m la línea base del clon BAJA en " . count($lower) . ' archivo(s): ' . implode('; ', $lower)
                . '. Regenera con bin/cli verify-integrity update-clone-baseline=yes');
        }
        return [$styleFailures, $baseline['errors']];
    }

    /**
     * Escribe la línea base del clon con los fallos de estilo de ahora y conserva sus sobreescrituras de ruta.
     *
     * @param array<string,string[]> $styleFailures
     * @return bool
     */
    protected static function writeCloneBaseline(array $styleFailures): bool
    {
        $baseline = self::cloneBaseline();
        if ($baseline['errors'] !== []) {
            foreach ($baseline['errors'] as $error) {
                echoTerminal("\e[31mLÍNEA BASE DEL CLON:\e[39m {$error}");
            }
            echoTerminal("\e[31mNo se escribe: arregla primero el archivo.\e[39m");
            return false;
        }
        $style = [];
        foreach (self::CLONE_STYLE_RULES as $rule) {
            $counts = self::cloneStyleCounts($rule, $styleFailures[$rule] ?? []);
            if ($counts !== []) {
                $style[$rule] = $counts;
            }
        }
        $previous = $baseline['exists'] ? json_decode((string) file_get_contents($baseline['path']), true) : [];
        $document = [
            'measured' => [
                'date' => date('Y-m-d H:i'),
                'method' => 'bin/cli verify-integrity update-clone-baseline=yes: los fallos de ' . implode(', ', self::CLONE_STYLE_RULES)
                    . ' por archivo (ORDEN, COLOR SUELTO y DOCBLOCK HUÉRFANO, líneas; COMENTARIO, líneas de prosa; STYLE EN VISTA, style=")',
            ],
            'style' => (object) $style,
            'route_overrides' => (object) (is_array($previous['route_overrides'] ?? null) ? $previous['route_overrides'] : []),
            'obfuscation' => (object) (is_array($previous['obfuscation'] ?? null) ? $previous['obfuscation'] : []),
        ];
        $directory = dirname($baseline['path']);
        if (!is_dir($directory) && !mkdir($directory, 0775, true)) {
            echoTerminal("\e[31mLÍNEA BASE DEL CLON:\e[39m no se pudo crear {$directory}");
            return false;
        }
        $json = json_encode($document, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || file_put_contents($baseline['path'], $json . "\n") === false) {
            echoTerminal("\e[31mLÍNEA BASE DEL CLON:\e[39m no se pudo escribir {$baseline['path']}");
            return false;
        }
        echoTerminal("\e[34mLínea base del clon escrita:\e[39m " . array_sum(array_map('count', $style)) . " archivo(s) con fallos de estilo en {$baseline['path']}.");
        return true;
    }

    /**
     * Comprueba las sobreescrituras de `routeName`, `allowedRoute` y `_allowedRoute`.
     *
     * DOS DIRECCIONES, y hacen falta las dos:
     *
     *   1. Un controlador declara uno de los tres y NO está en `KNOWN_ROUTE_OVERRIDES`.
     *   2. Una entrada del registro **ha dejado de decidir algo**, o su declaración ya no
     *      existe. Una sobreescritura que no decide es andamio, y el andamio vuelve solo:
     *      así empezó esto, con dieciséis copias que no hacían nada.
     *
     * El veredicto lo da `routeMethodDecides()`, **el mismo clasificador con el que se
     * construyó el registro**: la puerta no puede separarse del criterio.
     *
     * LO QUE NO ATRAPA, para que nadie confíe de más: el clasificador razona sobre el cuerpo
     * del método, no sobre quién lo llama. Un `if ($name == 'SAMPLE') { $allow = false; }`
     * cuenta como que decide, aunque ninguna ruta se llame así. Esa clase de hueco solo la
     * cierra mirar los sitios de llamada, y eso no lo hace esta puerta.
     *
     * @param string[] $files rutas relativas a `src/`
     * @return string[]
     */
    protected static function checkRouteOverrides(array $files): array
    {
        $failures = [];
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $srcRoot = is_dir($repoRoot . '/src/app') ? $repoRoot . '/src' : $repoRoot;

        $traitCode = @file_get_contents($srcRoot . '/' . self::ROUTING_TRAIT_PATH);
        if (!is_string($traitCode)) {
            return ['no se encontró ' . self::ROUTING_TRAIT_PATH . ': la comprobación no pudo mirar nada'];
        }
        $canonical = self::routeMethodBody($traitCode, 'routeName');
        //El cuerpo EXACTO de la plantilla neutra sale del propio trait: si el trait cambia, la
        //comparación cambia con él y ninguna copia queda exenta por parecerse.
        $canonicalAllowed = self::routeMethodBody($traitCode, '_allowedRoute');
        if ($canonical === null) {
            return [self::ROUTING_TRAIT_PATH . ' ya no declara routeName(): la comprobación no pudo mirar nada'];
        }

        $found = [];
        $plantillas = 0;
        //Las del clon (H366) entran con las mismas reglas: registradas con su motivo y con el mismo clasificador.
        $known = self::KNOWN_ROUTE_OVERRIDES + self::cloneBaseline()['overrides'];

        foreach ($files as $relative) {
            $relative = str_replace('\\', '/', $relative);
            if ($relative === self::ROUTING_TRAIT_PATH) {
                continue;
            }
            $code = @file_get_contents($srcRoot . '/' . $relative);
            if ($code === false) {
                continue;
            }
            $declared = null;
            foreach (self::ROUTE_METHODS as $method) {
                if (mb_strpos($code, 'function ' . $method) === false) {
                    continue;
                }
                $body = self::routeMethodBody($code, $method);
                if ($body === null) {
                    continue;
                }
                $declared ??= self::declaredClass($code);
                if ($declared === null) {
                    continue;
                }
                $key = $declared . '::' . $method;
                $found[$key] = true;

                //LA PLANTILLA NEUTRA NO SE REGISTRA: un cuerpo que no decide nada no tiene razón
                //que declarar. Va en las 41 por decisión del PROPIETARIO. Ver T149.
                if ($method === '_allowedRoute' && $canonicalAllowed !== null
                    && trim($body['body']) === trim($canonicalAllowed['body'])) {
                    $plantillas++;
                    continue;
                }

                if (!array_key_exists($key, $known)) {
                    $failures[] = $key . ' — sobreescribe un método del trait sin estar registrado.'
                        . ' Si decide algo, va a KNOWN_ROUTE_OVERRIDES con su razón (en un clon, a «route_overrides» de '
                        . self::CLONE_BASELINE_RELATIVE_PATH . '); si no, se borra.';
                    continue;
                }
                //UN CUERPO INERTE NO SIGNIFICA UN MÉTODO INERTE si lo que llama está
                //sobreescrito en la misma clase: la decisión vive una llamada más abajo.
                $delega = false;
                foreach (self::ROUTE_METHODS as $otro) {
                    if ($otro === $method) {
                        continue;
                    }
                    if (mb_strpos($body['body'], 'self::' . $otro . '(') === false
                        && mb_strpos($body['body'], 'static::' . $otro . '(') === false) {
                        continue;
                    }
                    if (mb_strpos($code, 'function ' . $otro) !== false) {
                        $delega = true;
                        break;
                    }
                }

                if (!$delega && !self::routeMethodDecides($method, $body, $canonical)) {
                    //Aviso, no orden: esta comprobación LEE el cuerpo, y nadie verifica una orden
                    //antes de obedecerla. Ver T21.
                    $failures[] = $key . ' — está registrado y su cuerpo se limita a devolver si la ruta'
                        . ' vino vacía, que es lo que hace el trait. ¿SIGUE DECIDIENDO ALGO? Compruébalo'
                        . ' antes de borrarlo: esta comprobación lee el cuerpo y no ve lo que se delega.';
                }
            }
        }

        foreach ($known as $key => $reason) {
            if (!array_key_exists($key, $found)) {
                $failures[] = $key . ' — figura en ' . (array_key_exists($key, self::KNOWN_ROUTE_OVERRIDES) ? 'KNOWN_ROUTE_OVERRIDES' : self::CLONE_BASELINE_RELATIVE_PATH)
                    . ' pero ya no se declara. Retira la entrada.';
            }
        }

        echoTerminal("\e[94mINFO:\e[39m " . count($found) . " sobreescritura(s) de ruta comprobadas contra el registro, "
            . "de las que " . $plantillas . " son la plantilla neutra de `_allowedRoute`.");

        return $failures;
    }

    /**
     * Firma y cuerpo normalizados de un método, sin comentarios. Por TOKENS.
     *
     * @param string $code
     * @param string $method
     * @return array{signature:string,body:string}|null
     */
    protected static function routeMethodBody(string $code, string $method): ?array
    {
        $tokens = @token_get_all($code);
        $total = count($tokens);

        for ($i = 0; $i < $total; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $name = null;
            for ($j = $i + 1; $j < $total; $j++) {
                if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $name = $tokens[$j][1];
                }
                break;
            }
            if ($name !== $method) {
                continue;
            }

            $signature = '';
            $k = $j;
            for (; $k < $total; $k++) {
                $token = $tokens[$k];
                if ($token === '{') {
                    break;
                }
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $signature .= is_array($token) ? $token[1] : $token;
            }
            if ($k >= $total) {
                return null;
            }

            $body = '';
            $depth = 0;
            for (; $k < $total; $k++) {
                $token = $tokens[$k];
                $text = is_array($token) ? $token[1] : $token;
                if ($text === '{') {
                    $depth++;
                    if ($depth === 1) {
                        continue;
                    }
                }
                if ($text === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if (is_array($token) && $token[0] === T_WHITESPACE) {
                    $text = ' ';
                }
                $body .= $text;
            }

            return [
                'signature' => (string) preg_replace('/\s+/', ' ', trim($signature)),
                'body' => trim((string) preg_replace('/\s+/', ' ', $body)),
            ];
        }

        return null;
    }

    /**
     * ¿Este método DECIDE algo que el trait no decida?
     *
     * CONSERVADOR A PROPÓSITO: solo devuelve `false` para un conjunto CERRADO de formas
     * demostrablemente inertes. Todo lo que no puede probar cuenta como que decide, que es
     * el lado seguro — un falso «decide» deja un método de más; un falso «no decide» borra
     * una regla de autorización.
     *
     * @param string $method
     * @param array{signature:string,body:string} $body
     * @param array{signature:string,body:string} $canonical cuerpo de `routeName` en el trait
     * @return bool
     */
    protected static function routeMethodDecides(string $method, array $body, array $canonical): bool
    {
        $text = $body['body'];

        if ($method === 'routeName') {
            //Inerte solo si es EXACTAMENTE el cuerpo canónico.
            return $text !== $canonical['body'];
        }

        //Formas aceptadas de «la ruta no vino vacía».
        $emptyChecks = [
            '$route !== \'\'',
            '(string) $route !== \'\'',
            'strlen($route) > 0',
            'mb_strlen($route) > 0',
        ];

        preg_match_all('/\$allow\s*=\s*([^;]+);/', $text, $assignments);
        preg_match_all('/return\s+([^;]+);/', $text, $returns);

        $assigned = array_map('trim', $assignments[1]);
        //El closure `$getParam` trae su propio `return $paramValue;`: no es del método.
        $returned = array_values(array_filter(
            array_map('trim', $returns[1]),
            fn (string $expression) => $expression !== '$paramValue'
        ));

        if (count($assigned) !== 1 || !in_array($assigned[0], $emptyChecks, true)) {
            return true;
        }
        if (count($returned) !== 1 || $returned[0] !== '$allow') {
            return true;
        }
        if ($method === 'allowedRoute' && !str_contains($text, 'self::routeName($name, $params, true)')) {
            return true;
        }

        return false;
    }

    /**
     * Registro de funciones deprecadas, relativo a la RAÍZ DEL REPOSITORIO.
     *
     * @var string
     */
    const DEPRECATED_RELATIVE_PATH = 'files/dev/deprecated-functions.json';

    /**
     * Comprueba que no se llame a ninguna función deprecada de las registradas.
     *
     * **Existe porque los dos detectores que teníamos fallaron a la vez y nadie lo notó.**
     * PHPStan no reportaba las nueve llamadas a `imagedestroy()`, `finfo_close()` y
     * `curl_close()` que había, y el detector de ejecución —`bootstrap.php` promueve
     * `E_DEPRECATED` a excepción— **solo dispara si alguien pisa la línea**. Una de esas
     * nueve tumbaba la generación de imágenes con un 400, y para verlo había que pedir esa
     * imagen concreta.
     *
     * Esta es determinista: mira el código, no la ejecución. **Por TOKENS**, así que no le
     * afecta que el nombre aparezca dentro de una cadena o de un comentario — que fue el
     * error que dio 32 falsos positivos en la primera `verify-integrity`.
     *
     * La lista vive en un ARCHIVO editable con la versión en que cada función se deprecó,
     * para ampliarla sin tocar esta tarea.
     *
     * @param string[] $files rutas relativas a `src/`
     * @return string[]
     */
    protected static function checkDeprecatedFunctions(array $files): array
    {
        $failures = [];
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $srcRoot = is_dir($repoRoot . '/src/app') ? $repoRoot . '/src' : $repoRoot;
        $registryPath = dirname($repoRoot) . '/' . self::DEPRECATED_RELATIVE_PATH;

        if (!is_file($registryPath)) {
            $registryPath = $repoRoot . '/' . self::DEPRECATED_RELATIVE_PATH;
        }

        $raw = @file_get_contents($registryPath);
        $registry = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($registry) || !isset($registry['deprecated']) || !is_array($registry['deprecated'])) {
            return ['no se pudo leer ' . self::DEPRECATED_RELATIVE_PATH . ': la comprobación no pudo mirar nada'];
        }

        $deprecated = $registry['deprecated'];
        $usedAllowance = [];

        foreach ($files as $relative) {
            $relative = str_replace('\\', '/', $relative);
            $code = @file_get_contents($srcRoot . '/' . $relative);
            if ($code === false) {
                continue;
            }
            //Filtro barato antes de tokenizar: la mayoría de archivos no menciona ninguna.
            $mentions = false;
            foreach ($deprecated as $name => $entry) {
                if (mb_strpos($code, $name) !== false) {
                    $mentions = true;
                    break;
                }
            }
            if (!$mentions) {
                continue;
            }

            foreach (self::calledFunctions($code) as $name => $lines) {
                if (!array_key_exists($name, $deprecated)) {
                    continue;
                }
                $allowed = $deprecated[$name]['allowedPaths'] ?? [];
                if (in_array($relative, (array) $allowed, true)) {
                    $usedAllowance[$name . '|' . $relative] = true;
                    continue;
                }
                $since = $deprecated[$name]['since'] ?? '?';
                $failures[] = $relative . ':' . implode(',', $lines) . ' — llama a ' . $name . '()'
                    . ', deprecada en PHP ' . $since . '. ' . ($deprecated[$name]['note'] ?? '');
            }
        }

        foreach ($deprecated as $name => $entry) {
            foreach ((array) ($entry['allowedPaths'] ?? []) as $allowedPath) {
                if (!array_key_exists($name . '|' . $allowedPath, $usedAllowance)) {
                    $failures[] = $name . '() ya no aparece en ' . $allowedPath
                        . ', pero sigue permitida ahí. Retira la ruta de allowedPaths.';
                }
            }
        }

        echoTerminal("\e[94mINFO:\e[39m " . count($deprecated) . " funciones deprecadas vigiladas.");

        return $failures;
    }

    /**
     * ¿Este comentario de bloque se ha tragado una declaración de función?
     *
     * @param string $text
     * @return bool
     */
    protected static function hasSwallowedDeclaration(string $text): bool
    {
        foreach (explode("\n", $text) as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || $trimmed[0] === '*' || mb_strpos($trimmed, '/*') === 0) {
                continue;
            }
            if (preg_match('/\bfunction\s+\w+\s*\(/', $line) === 1) {
                return true;
            }
        }

        return false;
    }
    /**
     * Funciones LLAMADAS en un código, con las líneas donde se llaman.
     *
     * Descarta lo que no es una llamada a función global: métodos (`->x()`, `::x()`),
     * declaraciones (`function x()`), y nombres dentro de cadenas o comentarios — que los
     * tokens ya separan solos.
     *
     * @param string $code
     * @return array<string,int[]>
     */
    protected static function calledFunctions(string $code): array
    {
        $tokens = @token_get_all($code);
        $total = count($tokens);
        $found = [];

        for ($i = 0; $i < $total; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING) {
                continue;
            }

            //Lo siguiente que no sea espacio tiene que ser un paréntesis de apertura.
            $next = null;
            for ($j = $i + 1; $j < $total; $j++) {
                if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $next = $tokens[$j];
                break;
            }
            if ($next !== '(') {
                continue;
            }

            //Lo anterior no puede ser `->`, `::`, `function`, `new` ni `?->`.
            $previous = null;
            for ($k = $i - 1; $k >= 0; $k--) {
                if (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $previous = $tokens[$k];
                break;
            }
            if (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }

            $found[$token[1]][] = $token[2];
        }

        return $found;
    }

    /**
     * Registro del instrumental común a los cinco repositorios, relativo a la RAÍZ.
     *
     * @var string
     */
    const TOOLCHAIN_RELATIVE_PATH = 'files/dev/shared-toolchain.json';

    /**
     * Comprueba que los cuatro paquetes `piecesphp/*` no se hayan desviado del instrumental.
     *
     * **Existe porque ya pasó.** Los cuatro paquetes se declararon verdes sobre EXACTAMENTE
     * la misma configuración que había cegado a piecesphp —`phpVersion` como rango, que
     * reporta la intersección y no la unión— y nadie lo comprobó. La pregunta «¿están los
     * cinco al día?» no puede depender de que alguien se acuerde de hacerla.
     *
     * No compara los archivos byte a byte: legítimamente difieren en rutas y nombres. Busca
     * MARCAS —trozos de texto que solo existen si la propiedad está implementada—.
     *
     * Si los paquetes no están clonados al lado, la comprobación lo DICE y no aprueba en
     * silencio; pero tampoco falla, porque un despliegue no tiene por qué tenerlos.
     *
     * @return string[]
     */
    protected static function checkSharedToolchain(): array
    {
        $failures = [];
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $registryPath = dirname($repoRoot) . '/' . self::TOOLCHAIN_RELATIVE_PATH;
        if (!is_file($registryPath)) {
            $registryPath = $repoRoot . '/' . self::TOOLCHAIN_RELATIVE_PATH;
        }

        $raw = @file_get_contents($registryPath);
        $registry = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($registry) || !isset($registry['files']) || !is_array($registry['files'])) {
            return ['no se pudo leer ' . self::TOOLCHAIN_RELATIVE_PATH . ': la comprobación no pudo mirar nada'];
        }

        $packagesRoot = dirname(dirname($repoRoot));
        $present = 0;
        $sinSeguimiento = 0;

        foreach ((array) ($registry['packages'] ?? []) as $package) {
            $packageRoot = $packagesRoot . '/' . $package;
            if (!is_dir($packageRoot)) {
                continue; //No está clonado al lado: no es un fallo de este repositorio.
            }
            $present++;

            $omitidoSeguimiento = 0;
            $failures = array_merge($failures, self::checkToolchainTracking($package, $packageRoot, $registry, $omitidoSeguimiento));
            $sinSeguimiento += $omitidoSeguimiento;

            foreach ($registry['files'] as $relative => $entry) {
                $file = $packageRoot . '/' . $relative;
                if (!is_file($file)) {
                    if (($entry['optional'] ?? false) === true) {
                        continue; //Solo se exige a los paquetes que lo tengan.
                    }
                    $failures[] = $package . ' — le falta ' . $relative . '. ' . ($entry['why'] ?? '');
                    continue;
                }
                $content = (string) @file_get_contents($file);
                $missing = [];
                foreach ((array) ($entry['markers'] ?? []) as $marker) {
                    if (mb_strpos($content, (string) $marker) === false) {
                        $missing[] = $marker;
                    }
                }
                if (count($missing) > 0) {
                    $failures[] = $package . '/' . $relative . ' — se ha desviado: no contiene «'
                        . implode('», «', $missing) . '». ' . ($entry['why'] ?? '');
                }
            }
        }

        if ($present === 0) {
            echoTerminal("\e[33mAVISO:\e[39m ningún paquete clonado junto al repositorio: el instrumental común NO se comprobó.");
            return $failures;
        }

        //LA VERSION DEL ANALIZADOR, no solo la marca: una marca presente no dice CON QUE se
        //midio, y los cinco repositorios miden hoy con tres phpstan distintos. Ver T165.
        $analizadores = 0;
        foreach ((array) ($registry['analyzers'] ?? []) as $repo => $declarado) {
            if (!is_array($declarado) || !isset($declarado['version'])) {
                continue;
            }
            $raiz = $repo === 'piecesphp' ? dirname($repoRoot) . '/bin/tools' : $packagesRoot . '/' . $repo;
            $instalado = self::installedAnalyzerVersion($raiz);
            if ($instalado === null) {
                $failures[] = $repo . ' — no se pudo leer la versión de phpstan en ' . $raiz . ': SIN COMPROBAR';
                continue;
            }
            $analizadores++;
            if ($instalado !== (string) $declarado['version']) {
                $failures[] = $repo . ' — phpstan DECLARADO ' . $declarado['version'] . ' e INSTALADO ' . $instalado
                    . '. Una cifra medida con otro analizador no es comparable.';
            }
        }

        echoTerminal("\e[94mINFO:\e[39m {$present} paquetes comprobados contra el instrumental común"
            . ($sinSeguimiento > 0 ? ", {$sinSeguimiento} sin estado de seguimiento comprobable." : ", todos con su estado de seguimiento.")
            . " {$analizadores} analizador(es) contra su versión declarada.");

        return $failures;
    }

    const NARRATIVE_RELATIVE_PATH = 'files/dev/narrative-comments.json';

    /**
     * La lista de rutas que un recorredor NUNCA pide. Vive aquí y en ningún otro sitio.
     */
    const FORBIDDEN_RELATIVE_PATH = 'files/dev/forbidden-routes.json';

    /**
     * Qué PHP del repositorio queda fuera del análisis estático, y con qué razón.
     */
    const UNIVERSE_RELATIVE_PATH = 'files/dev/phpstan-universe.json';

    /** Los paquetes con código propio que comparten esta convención. */
    const PACKAGES_WITH_SOURCE = ['database', 'datastructures', 'html', 'geojson'];

    /** Declaración de propiedad: visibilidad, nombre y `=` o `;`. Sin paréntesis por medio. */
    const PROPERTY_PATTERN = '/^\s*(?:(?:final|abstract)\s+)?(?:public|protected|private|var)(?:\s+static)?(?:\s+readonly)?(?:\s+[\w\|\\\\\?]+)?\s+\$\w+\s*(?:=|;)/';

    /** Firma de método. */
    const METHOD_PATTERN = '/^\s*(?:(?:final|abstract|public|protected|private|static)\s+)*function\s/';

    /** Apertura de clase, trait, interfaz o enum. */
    const CLASS_PATTERN = '/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|trait|interface|enum)\s/';

    /**
     * Un comentario que frena algo cabe en una línea (LEY 7).
     *
     * La regla anterior —«¿impide romper algo?»— no frenaba la deriva porque no hablaba del
     * TAMAÑO: un relato de doce líneas siempre encuentra una frase suya que sí impide romper
     * algo, y con esa se justifica entero.
     *
     * @return array{0: list<array{file: string, line: int, prose: int}>, 1: int}
     */
    protected static function collectNarrativeBlocks(): array
    {
        //`@codigo-comentado` exime al bloque: una línea de código comentada NO es relato, y
        //contarla como tal prohibía «comentar en vez de borrar». Se declara, no se adivina.
        //`@typedef` y `@property` son tipos de JSDoc, como `@param`: un bloque de tipos no es relato.
        $anotaciones = ['@param', '@return', '@var', '@package', '@author', '@throws', '@codigo-comentado', '@typedef', '@property'];
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $roots = [$repoRoot . '/app', dirname($repoRoot) . '/bin'];
        $excluir = ['/vendor/', '/node_modules/', '/bin/tools/', '.min.', '/statics/core/', '/statics/plugins/'];

        $bloques = [];
        $prosaTotal = 0;
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $p = str_replace('\\', '/', (string) $file->getPathname());
                if (!preg_match('/\.(php|js|ts)$/', $p)) {
                    continue;
                }
                foreach ($excluir as $skip) {
                    if (mb_strpos($p, $skip) !== false) {
                        continue 2;
                    }
                }
                $lines = preg_split('/\R/', (string) file_get_contents($p)) ?: [];
                $isSuite = mb_strpos($p, '/app/core/system-controllers/local-tests/') !== false;
                $n = count($lines);
                for ($i = 0; $i < $n; $i++) {
                    $l = trim((string) $lines[$i]);
                    $inicio = null;
                    $fin = null;
                    if (str_starts_with($l, '/*')) {
                        $inicio = $i;
                        while ($i < $n && mb_strpos((string) $lines[$i], '*/') === false) {
                            $i++;
                        }
                        $fin = min($i, $n - 1);
                    } elseif (str_starts_with($l, '//')) {
                        $inicio = $i;
                        while ($i + 1 < $n && preg_match('#^\s*//#', (string) $lines[$i + 1]) === 1) {
                            $i++;
                        }
                        $fin = $i;
                    }
                    if ($inicio === null || $fin === null) {
                        continue;
                    }
                    $cuerpo = array_slice($lines, $inicio, $fin - $inicio + 1);
                    $texto = implode("\n", $cuerpo);
                    foreach ($anotaciones as $a) {
                        if (mb_strpos($texto, $a) !== false) {
                            continue 2;
                        }
                    }
                    $prosa = 0;
                    foreach ($cuerpo as $linea) {
                        //`//+` y no `//`: una línea `/// <reference …>` dejaba una barra suelta delante,
                        //así que la exclusión de abajo no la reconocía y la contaba como prosa.
                        $t = trim((string) preg_replace('#^\s*(/\*\*?|\*/|\*|//+)\s?#', '', (string) $linea));
                        $t = trim(str_replace('*/', '', $t));
                        if ($t === '' || str_starts_with($t, '<reference') || str_starts_with($t, '@ts-')) {
                            continue;
                        }
                        //@areas, @lane, @shares, @requires-module y @requires-config solo en local-tests/: son declaraciones que leen la 53 y GatesTask.
                        if ($isSuite && (str_starts_with($t, '@areas ') || str_starts_with($t, '@lane ') || str_starts_with($t, '@shares ') || str_starts_with($t, '@requires-module ') || str_starts_with($t, '@requires-config '))) {
                            continue;
                        }
                        $prosa++;
                    }
                    if ($prosa > 2) {
                        $relativo = ltrim(str_replace(dirname($repoRoot), '', $p), '/');
                        $bloques[] = ['file' => $relativo, 'line' => $inicio + 1, 'prose' => $prosa];
                        $prosaTotal += $prosa;
                    }
                }
            }
        }
        usort($bloques, static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return [$bloques, $prosaTotal];
    }

    /**
     * Falla ante cualquier bloque narrativo que no esté en el registro.
     *
     * Misma forma que `KNOWN_ECLIPSES`: la lista SOLO PUEDE ENCOGER. Y guarda las líneas de
     * prosa de cada entrada para que «encoger» sea medible en líneas y no solo en entradas —
     * un bloque que crece de 4 a 30 líneas mantiene el conteo de entradas y empeora el
     * archivo.
     *
     * El registro se ancla por ARCHIVO, no por línea: cualquier edición encima desplazaría
     * los números y volvería la puerta un generador de ruido.
     *
     * @return string[]
     */
    protected static function checkNarrativeComments(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $registryPath = dirname($repoRoot) . '/' . self::NARRATIVE_RELATIVE_PATH;
        $raw = @file_get_contents($registryPath);
        $registry = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($registry) || !isset($registry['entries']) || !is_array($registry['entries'])) {
            return ['no se pudo leer ' . self::NARRATIVE_RELATIVE_PATH . ': la comprobación no pudo mirar nada'];
        }

        [$bloques, $prosaTotal] = self::collectNarrativeBlocks();

        $permitidos = [];
        foreach ($registry['entries'] as $entry) {
            $permitidos[(string) ($entry['file'] ?? '')] = [
                'blocks' => (int) ($entry['blocks'] ?? 0),
                'prose' => (int) ($entry['prose'] ?? 0),
            ];
        }

        $porArchivo = [];
        foreach ($bloques as $b) {
            $porArchivo[$b['file']]['blocks'] = ($porArchivo[$b['file']]['blocks'] ?? 0) + 1;
            $porArchivo[$b['file']]['prose'] = ($porArchivo[$b['file']]['prose'] ?? 0) + $b['prose'];
        }

        $failures = [];
        foreach ($porArchivo as $file => $datos) {
            if (!array_key_exists($file, $permitidos)) {
                $failures[] = $file . ' — ' . $datos['blocks'] . ' bloque(s) narrativo(s), '
                    . $datos['prose'] . ' líneas de prosa, y el archivo NO está en el registro.'
                    . ' La guarda cabe en una línea (LEY 7); el relato va al CHANGELOG.';
                continue;
            }
            if ($datos['prose'] > $permitidos[$file]['prose']) {
                $failures[] = $file . ' — la prosa narrativa CRECIÓ de '
                    . $permitidos[$file]['prose'] . ' a ' . $datos['prose'] . ' líneas.'
                    . ' El registro solo puede encoger.';
            }
        }
        foreach ($permitidos as $file => $datos) {
            if (!array_key_exists($file, $porArchivo)) {
                $failures[] = $file . ' — figura en el registro y ya no tiene comentarios narrativos.'
                    . ' Quita la entrada: la lista solo puede encoger, y encoger incluye vaciarse.';
            }
        }

        echoTerminal("\e[94mINFO:\e[39m " . count($bloques) . ' bloque(s) narrativo(s) en '
            . count($porArchivo) . ' archivo(s), ' . $prosaTotal . ' líneas de prosa registradas.');

        return $failures;
    }
    /**
     * Las tablas del acuñado de slug declaradas en `volatile-state.json` tienen que coincidir
     * con las que el código descubre.
     *
     * Existe porque la lista está COPIADA: sale de `PreferSlugsFiller::mappersWithSlug()`, pero
     * una vez escrita nada detectaba que divergiera. Añadir un módulo con `preferSlug` la dejaba
     * corta en silencio, y el recorredor reportaría un hallazgo falso. Ver T64.
     *
     * @return string[]
     */
    protected static function checkVolatileTablesMatchCode(): array
    {
        $path = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/files/dev/volatile-state.json';
        if (!is_file($path)) {
            return ['no existe files/dev/volatile-state.json: la comprobación de volátiles NO se hizo.'];
        }
        $declared = json_decode((string) file_get_contents($path), true);
        if (!is_array($declared)) {
            return ['files/dev/volatile-state.json no es JSON válido.'];
        }

        $derived = array_keys(\Terminal\Jobs\PreferSlugsFiller::mappersWithSlug());
        $declaredTables = array_keys((array) ($declared['tables'] ?? []));

        sort($derived);
        $missing = array_values(array_diff($derived, $declaredTables));
        //Solo se exige que estén las derivadas: `volatile-state.json` tiene además entradas de
        //otra naturaleza, como `login_attempts`, que no salen de este descubrimiento.
        $extra = [];
        foreach ($declaredTables as $table) {
            if (in_array($table, $derived, true)) {
                continue;
            }
            //Se reconoce por la razón escrita: si dice que es acuñado de slug, tiene que estar.
            $reason = (string) ($declared['tables'][$table] ?? '');
            if (mb_strpos($reason, 'ACUÑADO PEREZOSO DEL SLUG') !== false) {
                $extra[] = $table;
            }
        }

        $failures = [];
        foreach ($missing as $table) {
            $failures[] = "«{$table}» tiene `preferSlug` y NO está declarada en volatile-state.json.";
        }
        foreach ($extra as $table) {
            $failures[] = "«{$table}» está declarada como acuñado de slug y el código YA NO la descubre.";
        }

        echoTerminal("\e[94mINFO:\e[39m " . count($derived) . ' tabla(s) con acuñado de slug comprobadas contra el registro de volátiles.');

        return $failures;
    }

    /**
     * Todo tipo declarado en un `$fields` tiene que existir en el vocabulario de EntityMapper.
     *
     * Existe porque `'type' => 'test'` —«text» mal escrito— sobrevivió años en
     * `SystemApprovalsMapper`. Medido: con un tipo desconocido, `validateType()` devuelve
     * TRUE PARA TODO, `castPHPToSQLTypes()` no convierte, y `SchemeCreator` lo copia al DDL.
     * O sea: el campo no se valida y la tabla no se puede crear. Ver T54.
     *
     * Se lee del código, sin instanciar nada: instanciar un mapper abre conexión.
     *
     * @param string[] $files
     * @return string[]
     */
    protected static function checkDeclaredTypes(array $files): array
    {
        $vocabulary = (new \ReflectionClass(\PiecesPHP\Core\Database\EntityMapper::class))
            ->getDefaultProperties()['supportedTypes'] ?? [];
        if (!is_array($vocabulary) || count($vocabulary) === 0) {
            return ['no se pudo leer EntityMapper::$supportedTypes: la comprobación de tipos NO se hizo.'];
        }

        $base = rtrim(str_replace('\\', '/', basepath('')), '/');
        $failures = [];
        $checked = 0;
        foreach ($files as $file) {
            $contents = (string) @file_get_contents($base . '/' . $file);
            if (mb_strpos($contents, '$fields') === false) {
                continue;
            }
            //Solo dentro del bloque `$fields = [ … ];`, para no confundirlo con otros arrays.
            if (preg_match('/\$fields\s*=\s*\[(.*?)\n\s*\];/s', $contents, $block) !== 1) {
                continue;
            }
            preg_match_all("/'type'\s*=>\s*'([^']*)'/", $block[1], $declared, \PREG_SET_ORDER);
            foreach ($declared as $match) {
                $checked++;
                if (!in_array(mb_strtolower($match[1]), $vocabulary, true)) {
                    $failures[] = $file . " declara «{$match[1]}», que no está en el vocabulario de EntityMapper ("
                        . implode('|', $vocabulary) . ').';
                }
            }
        }

        echoTerminal("\e[94mINFO:\e[39m {$checked} tipo(s) declarados comprobados contra el vocabulario.");

        return $failures;
    }

    /**
     * Un guion con almohadilla-admiración tiene que estar marcado como ejecutable EN EL ÍNDICE.
     *
     * Este repositorio tiene `core.fileMode = false`, así que `chmod +x` funciona en el disco y
     * git NO lo registra: el guion corre aquí y llega sin permisos a quien clone. Pasó con
     * `bin/live-cache`, y es la clase de regla que solo se cumple si alguien se acuerda (LEY 11).
     *
     * Y al revés, en todo el índice: **un archivo en 100755 tiene que empezar por almohadilla-admiración**.
     * La `v8.0.1` viajó con 586 archivos marcados como ejecutables sin serlo (`.php`, `.js`, imágenes…), y el
     * PO tuvo que publicar con una orden especial para conservarlos (pendientes.md 372 y 373).
     *
     * @return string[]
     */
    protected static function checkExecutableBits(): array
    {
        $root = rtrim(str_replace('\\', '/', basepath('..')), '/');
        if (!is_dir($root . '/.git')) {
            return [];
        }

        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg($root) . ' ls-files -s -- bin 2>/dev/null', $output, $status);
        if ($status !== 0) {
            return [];
        }

        $failures = [];
        $checked = 0;
        foreach ($output as $line) {
            if (preg_match('/^(\d{6})\s+\S+\s+\d+\t(.+)$/', $line, $matched) !== 1) {
                continue;
            }
            [$all, $mode, $relative] = $matched;
            $file = $root . '/' . $relative;
            if (!is_file($file)) {
                continue;
            }
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            $firstLine = (string) fgets($handle, 512);
            fclose($handle);
            if (mb_substr($firstLine, 0, 2) !== '#!') {
                continue;
            }
            $checked++;
            //Un guion con CRLF NO ARRANCA: `env` busca un intérprete llamado «php\r». Pasó con
            //bin/live-cache, que quedó inservible sin que nada lo dijera.
            if (mb_strpos($firstLine, "\r") !== false) {
                $failures[] = $relative . ' — su primera línea termina en CRLF, así que NO ARRANCA:'
                    . ' `env` busca un intérprete con un retorno de carro en el nombre.';
            }
            if ($mode !== '100755') {
                $failures[] = $relative . ' — empieza por «#!» pero git lo tiene como ' . $mode
                    . '. Este repositorio ignora el chmod del disco: «git update-index --chmod=+x ' . $relative . '».';
            }
        }

        //Al revés: lo que está en 100755 tiene que ser un programa.
        [$ejecutables, $sinPrograma] = self::executablesWithoutShebang($root, self::nulSeparated('git -C ' . escapeshellarg($root) . ' ls-files -s -z'));
        foreach (array_slice($sinPrograma, 0, 10) as $relative) {
            $failures[] = $relative . ' — git lo tiene como 100755 y no empieza por «#!»: no es un programa.'
                . ' «git update-index --chmod=-x -- ' . $relative . '» (y chmod -x en el disco).';
        }
        if (count($sinPrograma) > 10) {
            $failures[] = '… y ' . (count($sinPrograma) - 10) . ' más en 100755 sin «#!».';
        }

        echoTerminal("\e[94mINFO:\e[39m {$checked} guion(es) de bin/ comprobados contra su bit de ejecución; "
            . "{$ejecutables} archivo(s) en 100755 en el índice, " . ($ejecutables - count($sinPrograma)) . ' con «#!».');

        return $failures;
    }

    /**
     * De las entradas de `git ls-files -s -z`: cuántas están en 100755 y cuáles de ellas no empiezan por «#!».
     *
     * @param string[] $entries
     * @return array{0: int, 1: string[]}
     */
    protected static function executablesWithoutShebang(string $root, array $entries): array
    {
        $executables = 0;
        $withoutShebang = [];
        foreach ($entries as $entry) {
            //files/design/: los bits del diseñador (un zip de Mac) no son nuestros (ADR 0086 §4).
            if (preg_match('/^(\d{6})\s+\S+\s+\d+\t(.+)$/s', $entry, $matched) !== 1 || $matched[1] !== '100755' || str_starts_with($matched[2], SiteExporter::DESIGN_DIRECTORY . '/')) {
                continue;
            }
            $executables++;
            $start = (string) @file_get_contents($root . '/' . $matched[2], false, null, 0, 2);
            if ($start !== '#!') {
                $withoutShebang[] = $matched[2];
            }
        }
        return [$executables, $withoutShebang];
    }

    /**
     * La lista de rutas prohibidas existe UNA sola vez, y todo el que la usa la lee de ahí.
     *
     * Existe porque estaba COPIADA en `bin/walk-routes` y en `bin/walk-attribute`. Lo que
     * cuesta que diverja no es ruido: un recorredor que pida una ruta de escritura ESCRIBE
     * creyendo que solo lee, se lo atribuye a una ruta de lectura, y deja inservible la foto
     * de la que depende E3. Cuando se midió, los 17 patrones aún coincidían, pero el
     * comentario que explicaba por qué se mira también la URL solo estaba en una de las dos:
     * la razón había divergido antes que el dato. Ver LEY 11 y T73.
     *
     * LÍMITE: esto LEE EL CUERPO de los archivos. Reconoce la copia por su forma y el uso por
     * el nombre `$isForbidden`; quien la reintroduzca con otro nombre pasa por delante. Avisa,
     * no demuestra. Lo que demuestra es la equivalencia de veredictos sobre el inventario.
     *
     * @return string[]
     */
    protected static function checkForbiddenRoutesAreSingle(): array
    {
        $root = rtrim(str_replace('\\', '/', basepath('..')), '/');
        $path = $root . '/' . self::FORBIDDEN_RELATIVE_PATH;

        if (!is_file($path)) {
            return ['no existe ' . self::FORBIDDEN_RELATIVE_PATH . ': la comprobación no pudo mirar nada.'];
        }

        $declared = json_decode((string) file_get_contents($path), true);
        $patterns = is_array($declared) ? ($declared['patterns'] ?? null) : null;
        if (!is_array($patterns) || count($patterns) === 0) {
            return [self::FORBIDDEN_RELATIVE_PATH . ' no declara `patterns` o está vacío.'];
        }

        $failures = [];
        $users = 0;

        foreach ((array) glob($root . '/bin/*') as $file) {
            if (!is_string($file) || !is_file($file)) {
                continue;
            }
            $content = (string) file_get_contents($file);
            $relative = 'bin/' . basename($file);

            //UNA SEGUNDA DECLARACIÓN LITERAL ES LA COPIA VOLVIENDO.
            if (preg_match('/\$forbidden\s*=\s*\[/', $content) === 1) {
                $failures[] = $relative . ' vuelve a declarar la lista con `$forbidden = [`.'
                    . ' Se lee de ' . self::FORBIDDEN_RELATIVE_PATH . ' con bin/tools/forbidden-routes.php.';
            }

            //Y QUIEN LA USA TIENE QUE LEERLA DE AHÍ, no traérsela por su cuenta.
            if (mb_strpos($content, '$isForbidden') === false) {
                continue;
            }
            $users++;
            if (mb_strpos($content, 'tools/forbidden-routes.php') === false) {
                $failures[] = $relative . ' filtra rutas prohibidas sin cargar bin/tools/forbidden-routes.php:'
                    . ' está decidiendo con una lista propia.';
            }
        }

        if ($users === 0) {
            $failures[] = 'ningún guion de bin/ usa la lista: o se dejó de filtrar, o la comprobación'
                . ' dejó de reconocer a quien lo hace.';
        }

        $failures = array_merge($failures, self::checkForbiddenAllowances($root, $declared, $patterns));

        echoTerminal("\e[94mINFO:\e[39m " . count($patterns) . ' patrón(es) de rutas prohibidas, leídos por '
            . $users . ' guion(es) desde un solo sitio.');

        return $failures;
    }

    /**
     * Las excepciones de la lista de prohibidas solo pueden liberar rutas GET.
     *
     * Una excepción se compara por subcadena igual que los patrones, así que puede pasarse de
     * ancha sin que nadie lo note. Y lo que hay al otro lado no es ruido: **una ruta de escritura
     * liberada hace que el recorredor ESCRIBA creyendo que solo lee**. Ver T100.
     *
     * @param array<string,mixed>|null $declared
     * @param array<int,string> $patterns
     * @return string[]
     */
    protected static function checkForbiddenAllowances(string $root, $declared, array $patterns): array
    {
        $allowances = is_array($declared) ? ($declared['allow'] ?? []) : [];
        if (!is_array($allowances) || $allowances === []) {
            return [];
        }

        $inventoryPath = $root . '/files/dev/route-inventory.json';
        if (!is_file($inventoryPath)) {
            return ['hay excepciones declaradas en ' . self::FORBIDDEN_RELATIVE_PATH
                . ' y no existe files/dev/route-inventory.json: no se pueden comprobar.'];
        }

        $inventory = json_decode((string) file_get_contents($inventoryPath), true);
        if (!is_array($inventory)) {
            return ['files/dev/route-inventory.json no se puede leer: las excepciones quedan sin comprobar.'];
        }

        $failures = [];
        $freed = 0;

        foreach ($allowances as $exception => $reason) {
            $exception = mb_strtolower((string) $exception);
            if (!is_string($reason) || trim($reason) === '') {
                $failures[] = 'la excepción «' . $exception . '» no declara su razón.';
            }

            $matches = 0;
            foreach ($inventory as $route) {
                if (!is_array($route)) {
                    continue;
                }
                $name = (string) ($route['name'] ?? '');
                $url = (string) ($route['url'] ?? '');
                $haystack = mb_strtolower($name . ' ' . $url);
                if (mb_strpos($haystack, $exception) === false) {
                    continue;
                }
                $vetoed = false;
                foreach ($patterns as $needle) {
                    if (mb_strpos($haystack, (string) $needle) !== false) {
                        $vetoed = true;
                        break;
                    }
                }
                if (!$vetoed) {
                    continue;
                }
                $matches++;
                //LO QUE NO PUEDE PASAR: liberar algo que no sea GET.
                if (mb_strtoupper((string) ($route['method'] ?? '')) !== 'GET') {
                    $failures[] = 'la excepción «' . $exception . '» libera ' . $name
                        . ', que es ' . (string) $route['method'] . ': el recorredor escribiría creyendo que lee.';
                }
            }

            if ($matches === 0) {
                $failures[] = 'la excepción «' . $exception . '» no libera ninguna ruta:'
                    . ' o sobra, o el patrón que la motivaba ya no existe.';
            }
            $freed += $matches;
        }

        echoTerminal("\e[94mINFO:\e[39m " . count($allowances) . ' excepción(es) declaradas liberan '
            . $freed . ' ruta(s), todas GET.');

        return $failures;
    }

    /**
     * Del PHP versionado que nombra `$relatives`: [total, analizados, excluidos, sin cubrir] según los bloques de primer nivel del neon.
     *
     * @param string[] $relatives
     * @param array<string, string[]> $blocks
     * @return array{0: int, 1: int, 2: int, 3: string[]}
     */
    protected static function phpStanUniverseTally(string $root, array $relatives, array $blocks): array
    {
        $uncovered = [];
        $analysed = 0;
        $excludedCount = 0;
        $total = 0;

        foreach ($relatives as $relative) {
            $file = $root . '/' . $relative;
            if (!is_file($file)) {
                continue;
            }
            //files/design/ es el diseño tal como lo entrega el diseñador (ADR 0086 §4): no es código del proyecto.
            if (str_starts_with($relative, SiteExporter::DESIGN_DIRECTORY . '/') || !self::looksLikePhp($relative, $file)) {
                continue;
            }
            $total++;

            $under = static function (array $prefixes) use ($relative): bool {
                foreach ($prefixes as $prefix) {
                    //Cadena vacía = la raíz del repositorio: lo cubre todo.
                    if ($prefix === '' || $relative === $prefix || str_starts_with($relative, rtrim($prefix, '/') . '/')) {
                        return true;
                    }
                }
                return false;
            };

            if ($under($blocks['excludePaths'])) {
                $excludedCount++;
                continue;
            }
            if ($under($blocks['paths'])) {
                $analysed++;
                continue;
            }
            $uncovered[] = $relative;
        }

        return [$total, $analysed, $excludedCount, $uncovered];
    }

    /**
     * Todo el PHP versionado está DENTRO del análisis estático o DECLARADO fuera.
     *
     * `paths` apunta a la raíz, así que TODO entra por defecto y lo único que saca código es
     * `excludePaths`. Una exclusión no baja la cifra de errores: la deja igual de verde midiendo
     * menos, que es la única forma en que uno de nuestros números puede AFIRMAR algo falso. Por
     * eso cada exclusión tiene que estar declarada con su razón. Ver T77 y T79.
     *
     * @return string[]
     */
    protected static function checkPhpStanUniverse(): array
    {
        $root = rtrim(str_replace('\\', '/', basepath('..')), '/');
        $neonPath = $root . '/bin/phpstan.neon';
        $universePath = $root . '/' . self::UNIVERSE_RELATIVE_PATH;

        if (!is_file($neonPath) || !is_file($universePath)) {
            return ['falta bin/phpstan.neon o ' . self::UNIVERSE_RELATIVE_PATH . ': la comprobación no pudo mirar nada.'];
        }

        //Solo el bloque de PRIMER nivel: el neon lleva muchos `paths:` dentro de ignoreErrors.
        $neon = str_replace("\r\n", "\n", (string) file_get_contents($neonPath));
        $blocks = ['paths' => [], 'excludePaths' => []];
        foreach (['paths', 'excludePaths'] as $key) {
            //Con comentarios y blancos dentro: el neon los lleva y son suyos, no del lector.
            if (preg_match('/^    ' . $key . ':\n((?:        .*\n|\n)*)/m', $neon, $matched) !== 1) {
                return ["bin/phpstan.neon ya no declara `{$key}:` de primer nivel: la comprobación no pudo mirar nada."];
            }
            $blocks[$key] = [];
            foreach (explode("\n", $matched[1]) as $line) {
                $line = trim($line);
                if ($line === '' || !str_starts_with($line, '- ')) {
                    continue;
                }
                //Las rutas del neon son relativas a bin/. `..` es la raíz del repositorio.
                $value = trim(mb_substr($line, 2));
                $resolved = $value === '..' ? '' : str_replace('../', '', $value);
                $blocks[$key][] = $resolved;
            }
            if (count($blocks[$key]) === 0) {
                return ["bin/phpstan.neon declara `{$key}:` sin una sola ruta: la comprobación no pudo mirar nada."];
            }
        }

        $declared = json_decode((string) file_get_contents($universePath), true);
        $reasons = is_array($declared) ? (array) ($declared['excluded'] ?? []) : [];

        //UNA EXCLUSIÓN SIN RAZÓN ESCRITA ES UN TROZO DE CÓDIGO QUE DEJA DE MEDIRSE EN SILENCIO.
        $failures = [];
        foreach ($blocks['excludePaths'] as $excluded) {
            if (!array_key_exists($excluded, $reasons)) {
                $failures[] = 'bin/phpstan.neon excluye «' . $excluded . '» y ' . self::UNIVERSE_RELATIVE_PATH
                    . ' no dice por qué. Una exclusión no baja la cifra: la deja igual midiendo menos.';
            }
        }
        foreach (array_keys($reasons) as $reason) {
            if (!in_array($reason, $blocks['excludePaths'], true)) {
                $failures[] = self::UNIVERSE_RELATIVE_PATH . ' justifica «' . $reason
                    . '», que el neon ya no excluye. La lista solo puede encoger: quítala.';
            }
        }

        $output = [];
        $status = 0;
        //`core.quotePath=false`: sin él git ENTRECOMILLA los nombres con acentos y el archivo
        //se pierde en silencio, que es justo lo que esta comprobación viene a impedir.
        exec('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files 2>/dev/null', $output, $status);
        if ($status !== 0) {
            return [];
        }

        [$total, $analysed, $excludedCount, $uncovered] = self::phpStanUniverseTally($root, $output, $blocks);

        foreach (array_slice($uncovered, 0, 10) as $relative) {
            $failures[] = $relative . ' — ni lo analiza PHPStan ni está excluido. El baseline no lo'
                . ' cuenta y aun así sale verde.';
        }
        if (count($uncovered) > 10) {
            $failures[] = '… y ' . (count($uncovered) - 10) . ' archivo(s) más en la misma situación.';
        }

        echoTerminal("\e[94mINFO:\e[39m {$total} archivo(s) PHP versionados: {$analysed} analizados y {$excludedCount} excluidos, "
            . 'con ' . count($reasons) . ' exclusión(es) declarada(s).');

        return $failures;
    }

    /**
     * Ningún docblock queda separado de lo que documenta.
     *
     * Un docblock con `@param` o `@return` seguido de OTRO docblock significa que alguien
     * insertó algo entre la documentación y su firma. Pasó dos veces en una sola sesión, las
     * dos por editar anclando en la línea `function` sin mirar lo que llevaba encima. Ver T91.
     *
     * @param string[] $files
     * @return string[]
     */
    protected static function checkOrphanDocblocks(array $files): array
    {
        $failures = [];
        $checked = 0;

        foreach ($files as $relative) {
            $path = basepath($relative);
            if (!is_file($path)) {
                continue;
            }
            $checked++;
            $lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($path)));
            $index = 0;
            $count = count($lines);

            while ($index < $count) {
                if (!str_starts_with(trim($lines[$index]), '/**')) {
                    $index++;
                    continue;
                }
                $end = $index;
                $documents = false;
                while ($end < $count && !str_ends_with(trim($lines[$end]), '*/')) {
                    if (preg_match('/@(param|return)\b/', $lines[$end]) === 1) {
                        $documents = true;
                    }
                    $end++;
                }
                $next = $end + 1;
                while ($next < $count && trim($lines[$next]) === '') {
                    $next++;
                }
                if ($documents && $next < $count && str_starts_with(trim($lines[$next]), '/**')) {
                    $failures[] = $relative . ':' . ($index + 1) . ' — un docblock con @param/@return'
                        . ' va seguido de otro docblock: quedó separado de lo que documenta.';
                }
                $index = $end + 1;
            }
        }

        echoTerminal("\e[94mINFO:\e[39m {$checked} archivo(s) comprobados: ningún docblock separado de su firma.");

        return $failures;
    }
    /**
     * Ninguna propiedad se declara DESPUÉS del primer método de su clase.
     *
     * Corre sobre los cinco repositorios, no solo sobre este: la convención es común y una
     * comprobación que solo mira su propia casa no cierra nada. Ver T89.
     *
     * @return string[]
     */
    protected static function checkPropertiesBeforeMethods(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $packagesRoot = dirname(dirname($repoRoot));
        $roots = [dirname($repoRoot) . '/src', dirname($repoRoot) . '/bin', dirname($repoRoot) . '/tasks'];

        foreach (self::PACKAGES_WITH_SOURCE as $package) {
            $roots[] = $packagesRoot . '/' . $package . '/src';
        }

        $failures = [];
        $scanned = 0;

        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $entry) {
                $path = str_replace('\\', '/', $entry->getPathname());
                if (!str_ends_with($path, '.php')) {
                    continue;
                }
                //bin/tools/phpfmt/: phpfmt, de terceros (lo usa bin/formatear, P90); su orden no es nuestra convención.
                if (preg_match('#/(vendor|node_modules|phpstan-src|test-data)/#', $path) === 1 || str_contains($path, '/bin/tools/phpfmt/')) {
                    continue;
                }
                $scanned++;
                foreach (self::propertiesAfterMethods($path) as $line => $code) {
                    $relative = str_replace($packagesRoot . '/', '', $path);
                    $failures[] = (is_array($relative) ? implode('', $relative) : $relative) . ":{$line} — " . $code
                        . ' se declara después del primer método. Las propiedades van arriba.';
                }
            }
        }

        echoTerminal("\e[94mINFO:\e[39m {$scanned} archivo(s) PHP comprobados en los cinco repositorios: propiedades antes que métodos.");

        return $failures;
    }

    /**
     * @return array<int, string> Línea => código, de cada propiedad mal colocada.
     */
    protected static function propertiesAfterMethods(string $path): array
    {
        $raw = (string) @file_get_contents($path);
        $lines = explode("\n", str_replace("\r\n", "\n", $raw));

        $firstMethod = null;
        $promoted = 0;
        $found = [];

        foreach ($lines as $index => $line) {
            //Cada clase empieza de cero: un archivo con dos clases no arrastra la primera.
            if (preg_match(self::CLASS_PATTERN, $line) === 1) {
                $firstMethod = null;
                continue;
            }
            if (str_contains($line, 'function') && preg_match(self::METHOD_PATTERN, $line) === 1) {
                if ($firstMethod === null) {
                    $firstMethod = $index;
                }
                //Las propiedades promovidas van dentro de la lista de parámetros: no se pueden subir.
                $promoted = substr_count($line, '(') - substr_count($line, ')');
                continue;
            }
            if ($promoted > 0) {
                $promoted += substr_count($line, '(') - substr_count($line, ')');
                continue;
            }
            if ($firstMethod !== null && preg_match(self::PROPERTY_PATTERN, $line) === 1) {
                $found[$index + 1] = trim($line);
            }
        }

        return $found;
    }
    /**
     * Todo `objectToMapper()` siembra la instantánea de la fila.
     *
     * La fila entera ya llega como argumento —para eso existe el método—, así que sembrarla es
     * una línea. Sin ella, esos objetos dirían «no lo sé» y son 113 llamadas: el camino de los
     * listados. Ver T87.
     *
     * @param string[] $files
     * @return string[]
     */
    protected static function checkSnapshotSeeding(array $files): array
    {
        $failures = [];
        $seeded = 0;

        foreach ($files as $relative) {
            $path = basepath($relative);
            if (!is_file($path)) {
                continue;
            }
            $content = (string) file_get_contents($path);
            //La DECLARACIÓN, no la mención: si no, esta comprobación se cuenta a sí misma.
            if (preg_match('/public static function objectToMapper\s*\(/', $content) !== 1) {
                continue;
            }
            if (mb_strpos($content, 'seedSnapshotFrom(') === false) {
                $failures[] = $relative . ' define objectToMapper() y no siembra la instantánea:'
                    . ' falta `$mapper->seedSnapshotFrom($element);`.';
                continue;
            }
            $seeded++;
        }

        echoTerminal("\e[94mINFO:\e[39m {$seeded} objectToMapper() comprobados: todos siembran la instantánea.");

        return $failures;
    }
    /**
     * ¿Es PHP? Por extensión, o por almohadilla-admiración: `bin/walk-routes` no lleva `.php`.
     *
     * @return bool
     */
    protected static function looksLikePhp(string $relative, string $file): bool
    {
        if (str_ends_with(mb_strtolower($relative), '.php')) {
            return true;
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        $firstLine = (string) fgets($handle, 512);
        fclose($handle);

        return mb_substr($firstLine, 0, 2) === '#!' && mb_strpos($firstLine, 'php') !== false;
    }

    /**
     * Lo que las herramientas PRODUCEN también es instrumental compartido.
     *
     * Esta comprobación existe porque la de las marcas aprobó en verde cuatro repositorios
     * cuyo estado de seguimiento divergía: `PHPStanResult.json` versionado aquí y ni versionado
     * ni ignorado en los paquetes, y un `bin/Preview/` generado colándose en `html`. Las líneas
     * de `.gitignore` de los intermedios sí se habían propagado; la decisión sobre el archivo
     * de la unión, no. **El defecto no era la divergencia: era el alcance de la puerta.**
     *
     * @param array<string, mixed> $registry
     * @return string[]
     */
    protected static function checkToolchainTracking(string $package, string $packageRoot, array $registry, ?int &$omitido = null): array
    {
        $omitido = 0;
        $tracking = $registry['tracking'] ?? null;
        if (!is_array($tracking)) {
            $omitido = 1;
            return [];
        }
        if (!is_dir($packageRoot . '/.git')) {
            //Sin repositorio no hay estado de seguimiento que comprobar. SE CUENTA, no se calla.
            $omitido = 1;
            return [];
        }

        $failures = [];
        $git = 'git -C ' . escapeshellarg($packageRoot) . ' ';

        foreach ((array) ($tracking['tracked'] ?? []) as $relative => $why) {
            $out = trim((string) @shell_exec($git . 'ls-files -- ' . escapeshellarg((string) $relative) . ' 2>/dev/null'));
            if ($out === '') {
                $failures[] = $package . ' — ' . $relative . ' NO está versionado y debería estarlo. ' . (string) $why;
            }
        }

        foreach ((array) ($tracking['executable'] ?? []) as $relative => $why) {
            if (!is_file($packageRoot . '/' . $relative)) {
                continue; //Solo se exige a los paquetes que lo tengan.
            }
            $modo = trim((string) @shell_exec($git . 'ls-files -s -- ' . escapeshellarg((string) $relative) . ' 2>/dev/null'));
            if ($modo !== '' && !str_starts_with($modo, '100755')) {
                $failures[] = $package . ' — ' . $relative . ' está en git sin el bit de ejecución. ' . (string) $why;
            }
        }

        foreach ((array) ($tracking['ignored'] ?? []) as $relative => $why) {
            $seguido = trim((string) @shell_exec($git . 'ls-files -- ' . escapeshellarg((string) $relative) . ' 2>/dev/null'));
            if ($seguido !== '') {
                $failures[] = $package . ' — ' . $relative . ' está VERSIONADO y debería estar ignorado. ' . (string) $why;
                continue;
            }
            //`check-ignore` devuelve 1 cuando NO está ignorado: se mira la salida, no el código.
            $ignorado = trim((string) @shell_exec($git . 'check-ignore -- ' . escapeshellarg((string) $relative) . ' 2>/dev/null'));
            if ($ignorado === '') {
                $failures[] = $package . ' — ' . $relative . ' no está ignorado ni versionado: la política no se ha propagado. ' . (string) $why;
            }
        }

        return $failures;
    }

    /**
     * Compara la versión INSTALADA de cada paquete `piecesphp/*` con la última ETIQUETADA
     * en el repositorio hermano.
     *
     * NO produce fallos: que la instalada vaya por detrás de la etiquetada puede ser
     * deliberado —una etiqueta preparada y todavía sin empujar es un estado legítimo—. Lo
     * que no puede es no verse. Ver T107.
     *
     * @return array{avisos: string[], fallos: string[]}
     */
    protected static function collectPackageVersions(): array
    {
        $avisos = [];
        $fallos = [];
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $lockPath = $repoRoot . '/composer.lock';

        $raw = @file_get_contents($lockPath);
        $lock = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($lock)) {
            //Sin el lock no hay nada que comparar, y eso SÍ es un fallo: la comprobación no miró nada.
            return ['avisos' => [], 'fallos' => ['no se pudo leer src/composer.lock: la comparación de versiones NO se hizo.']];
        }

        $packagesRoot = dirname(dirname($repoRoot));
        $instalados = [];
        foreach (array_merge((array) ($lock['packages'] ?? []), (array) ($lock['packages-dev'] ?? [])) as $paquete) {
            $nombre = (string) ($paquete['name'] ?? '');
            if (!str_starts_with($nombre, 'piecesphp/')) {
                continue;
            }
            $instalados[$nombre] = (string) ($paquete['version'] ?? '');
        }

        if (count($instalados) === 0) {
            return ['avisos' => ['src/composer.lock no declara ningún paquete `piecesphp/*`.'], 'fallos' => []];
        }

        $comparados = 0;
        $alDia = 0;
        $alDiaNombres = [];
        $descartadasForma = 0;
        $descartadasPre = 0;
        $etiquetasVistas = 0;
        foreach ($instalados as $nombre => $instalada) {
            $directorio = $packagesRoot . '/' . substr($nombre, strlen('piecesphp/'));
            if (!is_dir($directorio . '/.git')) {
                //Un despliegue no tiene por qué tener los paquetes al lado: se DICE, no se aprueba en silencio.
                $avisos[] = $nombre . ' — instalada ' . $instalada . '; sin veredicto: no está clonado al lado.';
                continue;
            }
            $descartes = null;
            $etiqueta = self::latestLocalTag($directorio, $descartes);
            $descartadasForma += (int) ($descartes['forma'] ?? 0);
            $descartadasPre += (int) ($descartes['prelanzamiento'] ?? 0);
            $etiquetasVistas += (int) ($descartes['aceptadas'] ?? 0);
            if ($etiqueta === null) {
                $avisos[] = $nombre . ' — instalada ' . $instalada . '; sin veredicto: no tiene ninguna etiqueta con forma de versión.';
                continue;
            }
            $comparados++;
            if (version_compare(ltrim($instalada, 'v'), ltrim($etiqueta, 'v'), '==')) {
                $alDia++;
                $alDiaNombres[] = $nombre . ' ' . $instalada;
                continue;
            }
            $avisos[] = $nombre . ' — INSTALADA ' . $instalada . ', ETIQUETADA ' . $etiqueta
                . '. Puede ser deliberado; queda dicho.';
        }

        $avisos[] = $comparados . ' paquete(s) comparado(s), ' . $alDia . ' al día'
            . (count($alDiaNombres) > 0 ? ': ' . implode(', ', $alDiaNombres) : '') . '.';
        //LO QUE SE TIRA SE DICE: el filtro anterior descartaba `v3`, `v4` y las `vX.Y` sin
        //contarlas, y acertaba por suerte. Ver T165.
        $avisos[] = $etiquetasVistas . ' etiqueta(s) con forma de versión aceptadas; '
            . $descartadasForma . ' descartada(s) por forma y '
            . $descartadasPre . ' por ser pre-lanzamiento, que se ignoran a propósito.';
        return ['avisos' => $avisos, 'fallos' => $fallos];
    }

    /**
     * Última etiqueta local con forma de versión, ordenada por versión y no alfabéticamente.
     *
     * ACEPTA `vX`, `vX.Y` y `vX.Y.Z`, y NORMALIZA a tres partes antes de comparar. El filtro
     * anterior exigía exactamente tres, así que descartaba `v3`, `v4` y las dieciocho `vX.Y`
     * de `piecesphp` **sin decirlo**: acertaba por suerte, y el día que la mayor se etiquetara
     * `v8` habría dicho que la última es `v7.1.0`. Ver la sección «Etiquetas de versión» de
     * `.agents/context/12-convenciones.md` y T165.
     *
     * LOS PRE-LANZAMIENTOS SE IGNORAN A PROPÓSITO —`-beta`, `-beta.N`—: una etiqueta de prueba
     * no es la última publicada. Ignorar por decisión y descartar por descuido se ven igual en
     * el resultado; lo que los separa es que uno está escrito y contado.
     *
     * @param string $directorio Raíz del repositorio del paquete.
     * @param array<string,int>|null $descartes Recibe `forma` y `prelanzamiento` si se pasa.
     * @return string|null
     */
    protected static function latestLocalTag(string $directorio, ?array &$descartes = null): ?string
    {
        $descartes = ['forma' => 0, 'prelanzamiento' => 0, 'aceptadas' => 0];
        $salida = [];
        $estado = 0;
        exec('git -C ' . escapeshellarg($directorio) . ' tag --list 2>/dev/null', $salida, $estado);
        if ($estado !== 0) {
            return null;
        }
        $versiones = [];
        foreach ($salida as $linea) {
            $etiqueta = trim((string) $linea);
            if ($etiqueta === '') {
                continue;
            }
            if (preg_match('/^v?\d+(\.\d+){0,2}$/', $etiqueta) !== 1) {
                if (preg_match('/^v?\d+(\.\d+){0,2}-/', $etiqueta) === 1) {
                    $descartes['prelanzamiento']++;
                } else {
                    $descartes['forma']++;
                }
                continue;
            }
            //A TRES PARTES ANTES DE COMPARAR: `v3` es `3.0.0`, y sin esto `version_compare`
            //ordenaría `3` por debajo de `3.0.1` de forma que nadie espera.
            $partes = explode('.', ltrim($etiqueta, 'v'));
            while (count($partes) < 3) {
                $partes[] = '0';
            }
            $versiones[] = ['etiqueta' => $etiqueta, 'normal' => implode('.', $partes)];
        }
        $descartes['aceptadas'] = count($versiones);
        if (count($versiones) === 0) {
            return null;
        }
        usort($versiones, static fn (array $a, array $b): int => version_compare($a['normal'], $b['normal']));
        $ultima = end($versiones);
        return is_array($ultima) ? (string) $ultima['etiqueta'] : null;
    }

    /**
     * Ruta del autocargador del utillaje, donde vive el analizador de sintaxis.
     *
     * @return string
     */
    protected static function toolchainAutoloadPath(): string
    {
        return dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/bin/tools/vendor/autoload.php';
    }

    /**
     * Versión de `phpstan/phpstan` instalada bajo una raíz, leída de su `installed.json`.
     *
     * @param string $raiz Directorio que contiene `vendor/`.
     * @return string|null
     */
    protected static function installedAnalyzerVersion(string $raiz): ?string
    {
        $ruta = $raiz . '/vendor/composer/installed.json';
        $crudo = @file_get_contents($ruta);
        if (!is_string($crudo)) {
            return null;
        }
        $json = json_decode($crudo, true);
        if (!is_array($json)) {
            return null;
        }
        $paquetes = isset($json['packages']) && is_array($json['packages']) ? $json['packages'] : $json;
        foreach ($paquetes as $paquete) {
            if (is_array($paquete) && ($paquete['name'] ?? '') === 'phpstan/phpstan') {
                return (string) ($paquete['version'] ?? '');
            }
        }
        return null;
    }

    /**
     * Las claves de traducción que NADIE pide no han crecido.
     *
     * Delega en `bin/censo-claves-huerfanas --trinquete`, que es donde vive el método.
     *
     * Existe porque el paso 6 de la plantilla de lote censaba IDENTIFICADORES y nunca
     * censó TEXTO VISIBLE: los cuatro lotes de E3 dieron cero honesto dentro de ese
     * universo y aun así dejaron 39 cadenas huérfanas en los diccionarios de los módulos
     * que se conservan. Ver T144.
     *
     * @return string[]
     */
    protected static function checkOrphanLangKeys(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $script = $root . '/bin/censo-claves-huerfanas';

        if (!is_file($script)) {
            //Una comprobación que no encuentra su instrumento NO reporta «todo bien». LEY 18.
            return ['no existe ' . $script . ': el trinquete de traducciones NO se ha comprobado'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
        exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($script) . ' --trinquete 2>&1', $output, $status);

        $line = '';
        foreach ($output as $candidate) {
            if (mb_strpos($candidate, 'TRINQUETE') === 0) {
                $line = $candidate;
            }
        }

        if ($status !== 0) {
            return [$line !== '' ? $line : 'el censo de claves salió con código ' . $status];
        }

        echoTerminal("\e[94mINFO:\e[39m " . ($line !== '' ? mb_substr($line, mb_strlen('TRINQUETE: ')) : 'claves de traducción comprobadas.'));
        return [];
    }

    /**
     * 63. Todo envío de correo está catalogado (H189): un archivo que envía correo construye el cuerpo con el render() de
     * una definición del catálogo (una clase que extiende MailDefinition) o figura, con su motivo, en
     * mail-senders-exceptions.json. Es ESTÁTICA: mira el código, con el módulo encendido o apagado. Busca los envíos de
     * varias formas, porque con una sola se escapan: `new Mailer`/`new PHPMailer`, `mail(`/`\mail(`/`mb_send_mail(`, y
     * cualquier `->Body =`, `->Body .=` o `->msgHTML(`. El cuerpo vale si sale de `$d->render(` con `$d` creado con
     * `new <Definición>(` o tomado de `MailCatalog::get(`, directo o por una variable asignada así. Su cota: no sigue
     * variables entre archivos ni ve un cuerpo armado en otra clase.
     *
     * @return string[]
     */
    protected static function checkMailSendersCatalogued(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $files = [];
        //También los nuevos sin versionar: un envío recién escrito no espera al commit para verse.
        foreach (self::nulSeparated('git -C ' . escapeshellarg($root) . " -c core.quotePath=false ls-files -z --cached --others --exclude-standard -- 'src/app/*.php'") as $relative) {
            if (!str_starts_with($relative, 'src/vendor/') && is_file($root . '/' . $relative)) {
                $files[$relative] = (string) file_get_contents($root . '/' . $relative);
            }
        }
        //Las definiciones salen del código, no de lo registrado: un módulo apagado no registra las suyas (#2446).
        $definitions = [];
        foreach ($files as $code) {
            if (preg_match_all('/\bclass\s+(\w+)\s+extends\s+\\\\?(?:[\w\\\\]+\\\\)?MailDefinition\b/', $code, $found) > 0) {
                $definitions = array_merge($definitions, $found[1]);
            }
        }
        $definitions = array_values(array_unique($definitions));

        //Canario: las formas se ven, y los bien hechos pasan.
        $d = ['RecoveryPasswordMail'];
        $casos = [
            'bien' => ["<?php \$d = new RecoveryPasswordMail(true);\n\$m = new Mailer();\n\$m->Body = \$d->render(\$x);", false],
            'por variable' => ["<?php \$d = new RecoveryPasswordMail(true);\n\$html = \$d->render(\$x);\n\$m = new Mailer();\n\$m->Body = \$html;", false],
            'del catálogo' => ["<?php \$d = MailCatalog::get(\$k);\n\$m = new Mailer;\n\$m->Body = \$d->render(\$x);", false],
            'sin definición' => ["<?php \$m = new Mailer();\n\$m->Body = '<p>hola</p>';", true],
            'otro render' => ["<?php \$d = new RecoveryPasswordMail(true);\n\$html = \$vista->render(\$v);\n\$m = new Mailer();\n\$m->Body = \$html;", true],
            'solo Body' => ["<?php \$correo->Body = \$html;", true],
            'msgHTML' => ["<?php \$d = new RecoveryPasswordMail(true);\n\$m->msgHTML('<p>x</p>');", true],
            'mail nativo' => ["<?php \\mail('a@b.c', 's', 'b');", true],
        ];
        foreach ($casos as $nombre => [$codigo, $debeFallar]) {
            if ((self::mailSenderProblem($codigo, $d) !== null) !== $debeFallar || !self::sendsMail($codigo)) {
                return ["canario muerto: el caso «{$nombre}» no se clasifica como debe: la comprobación no miró nada"];
            }
        }
        if (count($definitions) === 0) {
            return ['canario muerto: no encuentra ninguna clase que extienda MailDefinition: la comprobación no miró nada'];
        }

        $declared = json_decode((string) @file_get_contents($root . '/' . self::MAIL_SENDERS_EXCEPTIONS_RELATIVE_PATH), true);
        if (!is_array($declared['excepciones'] ?? null)) {
            return ['no se pudo leer ' . self::MAIL_SENDERS_EXCEPTIONS_RELATIVE_PATH . ': la comprobación no miró nada'];
        }
        $exceptions = [];
        foreach ($declared['excepciones'] as $exception) {
            if (is_array($exception) && is_string($exception['archivo'] ?? null) && is_string($exception['motivo'] ?? null) && trim($exception['motivo']) !== '') {
                $exceptions[$exception['archivo']] = 0;
            }
        }

        $failures = [];
        $senders = 0;
        foreach ($files as $relative => $code) {
            //Fuera: el propio Mailer, las suites, y este archivo, cuyos canarios escriben envíos a propósito.
            if (str_contains($relative, '/local-tests/') || $relative === 'src/app/core/psr4/PiecesPHP/Core/Mailer.php'
                || $relative === 'src/app/classes/Terminal/Tasks/VerifyIntegrityTask.php' || !self::sendsMail($code)) {
                continue;
            }
            $senders++;
            $problem = self::mailSenderProblem($code, $definitions);
            if ($problem === null) {
                continue;
            }
            if (array_key_exists($relative, $exceptions)) {
                $exceptions[$relative]++;
                continue;
            }
            $failures[] = "{$relative}: {$problem}. Construye el asunto y el cuerpo con una MailDefinition del catálogo, o decláralo con su motivo en " . self::MAIL_SENDERS_EXCEPTIONS_RELATIVE_PATH;
        }
        foreach ($exceptions as $file => $uses) {
            if ($uses === 0) {
                $failures[] = "«{$file}» de " . self::MAIL_SENDERS_EXCEPTIONS_RELATIVE_PATH . ' ya no tiene un envío sin catalogar: sobra';
            }
        }
        echoTerminal("\e[94mINFO:\e[39m 63 correos catalogados: {$senders} archivo(s) que envían correo, " . count($definitions) . ' clase(s) de definición en el código, ' . count($exceptions)
            . ' excepción(es) declarada(s). Estática; no sigue variables entre archivos ni ve un cuerpo armado en otra clase.');
        return $failures;
    }

    /**
     * Si un código envía correo, por cualquiera de sus formas.
     *
     * @param string $code
     * @return bool
     */
    protected static function sendsMail(string $code): bool
    {
        return preg_match('/new\s+\\\\?(?:[\w\\\\]+\\\\)?(?:Mailer|PHPMailer)\b|(?<![\w>:$])\\\\?(?:mb_send_mail|mail)\s*\(|->Body\s*\.?=|->msgHTML\s*\(/', $code) === 1;
    }

    /**
     * Por qué un código que envía correo no está catalogado, o null si lo está.
     *
     * @param string $code
     * @param string[] $definitions Los nombres cortos de las clases que extienden MailDefinition
     * @return string|null
     */
    protected static function mailSenderProblem(string $code, array $definitions): ?string
    {
        if (preg_match('/(?<![\w>:$])\\\\?(?:mb_send_mail|mail)\s*\(/', $code) === 1) {
            return 'usa mail() o mb_send_mail() nativos';
        }
        if (preg_match('/->msgHTML\s*\(/', $code) === 1) {
            return 'arma el cuerpo con msgHTML(), no con el render() de su definición';
        }
        //Las variables que son una definición: creadas con new <Definición>( o tomadas del catálogo.
        $alternatives = implode('|', array_map(fn(string $short): string => preg_quote($short, '/'), $definitions));
        $variables = [];
        if (preg_match_all('/\$(\w+)\s*=\s*(?:new\s+\\\\?(?:[\w\\\\]+\\\\)?(?:' . $alternatives . ')\s*\(|MailCatalog::get\s*\()/', $code, $found) > 0) {
            $variables = $found[1];
        }
        if ($variables === []) {
            return 'envía correo sin crear ninguna definición del catálogo';
        }
        $fromDefinition = '\$(?:' . implode('|', array_map(fn(string $v): string => preg_quote($v, '/'), $variables)) . ')->render\s*\(';
        $bodies = [];
        if (preg_match_all('/->Body\s*(\.?=)([^;]*);/', $code, $matches, \PREG_SET_ORDER) !== false) {
            $bodies = $matches;
        }
        foreach ($bodies as [, $operator, $body]) {
            $direct = preg_match('/' . $fromDefinition . '/', $body) === 1;
            $viaVariable = preg_match('/^\s*\$(\w+)\s*$/', $body, $variable) === 1
                && preg_match('/\$' . preg_quote($variable[1], '/') . '\s*=\s*' . $fromDefinition . '/', $code) === 1;
            if ($operator === '.=' || (!$direct && !$viaVariable)) {
                return 'un cuerpo (->Body) no sale del render() de su definición: «' . trim(mb_substr($body, 0, 60)) . '»';
            }
        }
        return null;
    }

    /**
     * 62. La fecha de versión es la del lanzamiento (H185): APP_VERSION_DATE es la fecha (`%cs`) del último commit que cambió la línea
     * `define('APP_VERSION',` de bootstrap.php; si esa línea está cambiada en el árbol respecto a HEAD (un lanzamiento en preparación),
     * la de hoy. Sin historia de git (un clon sin ella o la distribución) no aplica, y lo dice. En un clon o en la distribución
     * (ADR 0085 §5) la historia es la del proyecto: APP_VERSION tiene que ser la etiqueta de `.piecesphp-distribution`, y la
     * fecha no se mira.
     *
     * @return string[]
     */
    protected static function checkVersionDate(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $relative = self::VERSION_DEFINES_RELATIVE_PATH;
        //Canario: la versión no se confunde con la fecha, aunque la fecha vaya primero.
        $sembrado = self::versionDefinesIn("define('APP_VERSION_DATE', (new \\DateTime('2001-02-03'))->format('Y-m-d'));\ndefine('APP_VERSION', 'v9.8.7');");
        if ($sembrado !== ['version' => 'v9.8.7', 'date' => '2001-02-03']) {
            return ['canario muerto: no separa APP_VERSION de APP_VERSION_DATE: la comprobación no miró nada (' . json_encode($sembrado) . ')'];
        }

        $current = self::versionDefinesIn((string) @file_get_contents($root . '/' . $relative));
        if ($current['version'] === null || $current['date'] === null) {
            return ["{$relative}: no se encuentran define('APP_VERSION', …) y define('APP_VERSION_DATE', …) con una fecha AAAA-MM-DD: la comprobación no miró nada"];
        }

        if (Distribution::isDistribution($root)) {
            $mark = (string) @file_get_contents($root . '/' . Distribution::MARK_FILE);
            if (preg_match('/^etiqueta:\s*(\S+)\s*$/m', $mark, $tag) !== 1) {
                return [Distribution::MARK_FILE . ': no dice su «etiqueta:»: la comprobación no miró nada'];
            }
            if ($current['version'] !== $tag[1]) {
                return ["{$relative}: APP_VERSION es {$current['version']} y " . Distribution::MARK_FILE . " dice que este proyecto nace de {$tag[1]}: o la versión o la marca están mal"];
            }
            Distribution::announce(Distribution::NOT_APPLICABLE . " 62 fecha de versión: APP_VERSION {$current['version']} es la etiqueta de " . Distribution::MARK_FILE . '; la fecha no se compara con el commit, que es del proyecto (ADR 0085 §5)');
            return [];
        }

        $git = 'git -C ' . escapeshellarg($root) . ' ';
        $headRan = exec($git . 'show ' . escapeshellarg('HEAD:' . $relative) . ' 2>/dev/null', $headLines, $headStatus) !== false;
        $logRan = exec($git . 'log -1 --format=%cs%x20%h -G ' . escapeshellarg("define\\('APP_VERSION',") . ' -- ' . escapeshellarg($relative) . ' 2>/dev/null', $logLines, $logStatus) !== false;
        $log = trim(implode('', $logLines));
        if (!$headRan || !$logRan || $headStatus !== 0 || $logStatus !== 0 || preg_match('/^(\d{4}-\d{2}-\d{2}) (\w+)$/', $log, $launch) !== 1) {
            echoTerminal("\e[33mAVISO:\e[39m 62 fecha de versión: sin historia de git de {$relative}, no aplica.");
            return [];
        }

        $head = self::versionDefinesIn(implode("\n", $headLines));
        if ($head['version'] !== $current['version']) {
            $reference = date('Y-m-d');
            $why = "hoy, porque APP_VERSION está cambiada en el árbol ({$head['version']} → {$current['version']}): un lanzamiento en preparación";
        } else {
            $reference = $launch[1];
            $why = "la del commit {$launch[2]}, el último que cambió APP_VERSION";
        }

        if ($current['date'] !== $reference) {
            return ["{$relative}: APP_VERSION_DATE es {$current['date']} y la fecha de {$current['version']} es {$reference} ({$why}): pon APP_VERSION_DATE a {$reference} en el mismo commit que cambia APP_VERSION"];
        }
        echoTerminal("\e[94mINFO:\e[39m 62 fecha de versión: {$current['version']} con {$current['date']}, {$why}.");
        return [];
    }

    /**
     * Los valores de `define('APP_VERSION', …)` y de la fecha `AAAA-MM-DD` de `define('APP_VERSION_DATE', …)` en un código PHP.
     *
     * @param string $php
     * @return array{version: string|null, date: string|null}
     */
    protected static function versionDefinesIn(string $php): array
    {
        $version = preg_match("/define\\(\\s*'APP_VERSION'\\s*,\\s*'([^']+)'\\s*\\)/", $php, $v) === 1 ? $v[1] : null;
        $date = preg_match("/define\\(\\s*'APP_VERSION_DATE'\\s*,[^;]*?'(\\d{4}-\\d{2}-\\d{2})'/", $php, $d) === 1 ? $d[1] : null;
        return ['version' => $version, 'date' => $date];
    }

    /**
     * Los módulos apagados de esta instalación (H364, H400) y los prefijos de los nombres de sus rutas. Apaga su carpeta una
     * clase `*Routes` con una constante `ENABLE` o `…_ENABLE` en falso; las `ENABLE_…` apagan una parte, no la carpeta.
     * Si la clase tiene `ENABLE` en verdadero, sus `…_ENABLE` no apagan la carpeta. Apaga lo de su archivo un
     * `->active(CONSTANTE)` con la constante global en falso. Los nombres salen del `$baseRouteName` de los controladores y
     * del nombre de la clase (el de sus estáticos). Se lee el código, sin registrar nada; los interruptores, por tokens.
     *
     * @param string|null $classesRoot Otra raíz que `src/app/classes`, para las pruebas; sin caché
     * @return array<string,string[]> Clase => prefijos
     */
    protected static function offModuleRoutePrefixes(?string $classesRoot = null): array
    {
        static $cache = null;
        if ($classesRoot === null && is_array($cache)) {
            return $cache;
        }
        $found = [];
        $baseRouteNames = static function (string $source): array {
            return preg_match_all('/static\s+\$baseRouteName\s*=\s*[\'"]([^\'"]+)[\'"]/', $source, $names) > 0 ? $names[1] : [];
        };
        $root = rtrim(str_replace('\\', '/', $classesRoot ?? basepath('app/classes')), '/');
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', (string) $file);
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1 || preg_match('/^class\s+(\w+)/m', $source, $class) !== 1) {
                continue;
            }
            $className = trim($namespace[1]) . '\\' . $class[1];
            $switchesIn = self::offSwitchesIn($source);
            foreach ($switchesIn['actives'] as $constantName) {
                if (defined($constantName) && constant($constantName) === false) {
                    $found[$className] = array_merge($found[$className] ?? [$className], $baseRouteNames($source));
                    break;
                }
            }
            $switches = $switchesIn['enables'];
            if (!str_ends_with($path, 'Routes.php') || $switches === [] || !class_exists($className)) {
                continue;
            }
            //Con `ENABLE` en verdadero la clase está encendida: un `…_ENABLE` en falso apaga una parte, no la carpeta (A6).
            if (in_array('ENABLE', $switches, true) && defined($className . '::ENABLE') && constant($className . '::ENABLE') !== false) {
                $switches = ['ENABLE'];
            }
            foreach ($switches as $switch) {
                if (!defined($className . '::' . $switch) || constant($className . '::' . $switch) !== false) {
                    continue;
                }
                $prefixes = [$className];
                $moduleIterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname($path), \FilesystemIterator::SKIP_DOTS));
                foreach ($moduleIterator as $moduleFile) {
                    if (str_ends_with((string) $moduleFile, '.php')) {
                        $prefixes = array_merge($prefixes, $baseRouteNames((string) file_get_contents((string) $moduleFile)));
                    }
                }
                $found[$className] = array_merge($found[$className] ?? [], $prefixes);
                break;
            }
        }
        $found = array_map(static fn (array $prefixes): array => array_values(array_unique($prefixes)), $found);
        ksort($found);
        if ($classesRoot === null) {
            $cache = $found;
        }
        return $found;
    }

    /**
     * Los interruptores de un código PHP, por tokens: lo que esté en un comentario o en una cadena no cuenta.
     *
     * @param string $source
     * @return array{actives: string[], enables: string[]} Las CONSTANTES de `->active(CONSTANTE)` y los nombres de las
     *                                                     constantes de clase `ENABLE` y `…_ENABLE`
     */
    protected static function offSwitchesIn(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT])
        ));
        $actives = [];
        $enables = [];
        foreach ($tokens as $i => $token) {
            [$t1, $t2, $t3, $t4] = [$tokens[$i + 1] ?? null, $tokens[$i + 2] ?? null, $tokens[$i + 3] ?? null, $tokens[$i + 4] ?? null];
            if (
                $token->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR])
                    && $t1?->is(\T_STRING) && $t1->text === 'active' && $t2?->text === '('
                    && $t3?->is(\T_STRING) && preg_match('/^[A-Z][A-Z0-9_]*$/', $t3->text) === 1 && $t4?->text === ')'
            ) {
                $actives[] = $t3->text;
            }
            if ($token->is(\T_CONST) && $t1?->is(\T_STRING) && preg_match('/^(?:\w+_)?ENABLE$/', $t1->text) === 1 && $t2?->text === '=') {
                $enables[] = $t1->text;
            }
        }
        return ['actives' => array_values(array_unique($actives)), 'enables' => array_values(array_unique($enables))];
    }

    /**
     * El módulo apagado del sujeto de un canario del mapa (H716), solo en la distribución: en el framework todo está
     * encendido y un canario que cae es un fallo. El sujeto es una ruta, o un símbolo cuya clase da su `$baseRouteName`.
     *
     * @param string $subject Nombre de ruta, clase o `Clase::método`
     * @param bool|null $distribution Para las pruebas: en lugar de Distribution::isDistribution()
     * @param string|null $classesRoot Para las pruebas: ver offModuleRoutePrefixes()
     * @return string|null
     */
    protected static function canarySubjectOff(string $subject, ?bool $distribution = null, ?string $classesRoot = null): ?string
    {
        if (!($distribution ?? Distribution::isDistribution())) {
            return null;
        }
        $class = explode('::', $subject)[0];
        if (str_contains($class, '\\') && class_exists($class) && property_exists($class, 'baseRouteName')) {
            $property = new \ReflectionProperty($class, 'baseRouteName');
            $baseRouteName = $property->isStatic() ? $property->getValue() : null;
            if (is_string($baseRouteName) && $baseRouteName !== '') {
                return self::offModuleOfRoute($baseRouteName, $classesRoot);
            }
        }
        return self::offModuleOfRoute($class, $classesRoot);
    }

    /**
     * El módulo apagado al que pertenece un nombre de ruta (su clase), o la constante en falso de una ruta de
     * `OFF_ROUTES_BY_CONSTANT`; null si no es de ninguno (H364, H400).
     *
     * @param string $routeName
     * @param string|null $classesRoot Para las pruebas: ver offModuleRoutePrefixes()
     * @param array<string,string>|null $routesByConstant Para las pruebas: en lugar de `OFF_ROUTES_BY_CONSTANT`
     * @return string|null
     */
    public static function offModuleOfRoute(string $routeName, ?string $classesRoot = null, ?array $routesByConstant = null): ?string
    {
        $constantName = ($routesByConstant ?? self::OFF_ROUTES_BY_CONSTANT)[$routeName] ?? null;
        if (is_string($constantName) && defined($constantName) && constant($constantName) === false) {
            return $constantName;
        }
        foreach (self::offModuleRoutePrefixes($classesRoot) as $routesClass => $prefixes) {
            foreach ($prefixes as $prefix) {
                if ($routeName === $prefix || str_starts_with($routeName, $prefix . '-')) {
                    return $routesClass;
                }
            }
        }
        return null;
    }

    /**
     * 61. El manual de usuario (ADR 0072): toda ruta que cita un capítulo, en `rutas` y en `ve`, existe; los marcadores de sección de sus
     * fuentes (`<!-- ve: … -->`, H182) están tras un `##`, bien formados y con rutas del capítulo que existen; y la cifra de pantallas del
     * panel sin capítulo solo baja (trinquete en `manual-coverage-baseline.json`).
     *
     * Pantalla: ruta GET con sesión cuya dirección cae bajo `/admin/`, fuera de las familias de `manual-not-screens.json`.
     * Las rutas salen de `get_routes()`, las de esta instalación: en un clon también valen. Sin la línea base o sin las
     * familias (no viajan), la cobertura avisa y no falla; en el repositorio de desarrollo, falla.
     *
     * @return string[]
     */
    protected static function checkManualCoverage(): array
    {
        $root = Distribution::root();
        $indexFile = $root . '/src/app/classes/MySpace/Views/manual/index.php';
        if (!is_file($indexFile)) {
            return ['no existe ' . $indexFile . ': sin índice del manual no hay nada que comprobar (bin/manual lo genera)'];
        }
        $index = require $indexFile;
        $routes = get_routes();
        if (!is_array($index) || !is_array($routes)) {
            return ['no se pudo leer el índice del manual o las rutas: la comprobación no miró nada'];
        }

        //a) Toda ruta citada existe. La de un módulo apagado no aplica (H364): se cuenta y no falla.
        $failures = [];
        $covered = [];
        $notApplicable = [];
        $offModule = static function ($routeName) use ($routes, &$notApplicable): bool {
            if (!is_string($routeName) || array_key_exists($routeName, $routes)) {
                return false;
            }
            $module = self::offModuleOfRoute($routeName);
            if ($module === null) {
                return false;
            }
            $notApplicable[$module][$routeName] = true;
            return true;
        };
        foreach ($index as $chapter) {
            $cited = is_array($chapter) ? ($chapter['rutas'] ?? []) : [];
            foreach (is_array($cited) ? $cited : [] as $routeName) {
                if ($offModule($routeName)) {
                    continue;
                }
                if (!is_string($routeName) || !array_key_exists($routeName, $routes)) {
                    $failures[] = 'el capítulo «' . ($chapter['slug'] ?? '?') . '» (' . ($chapter['idioma'] ?? '?') . ') cita la ruta «' . (is_string($routeName) ? $routeName : '?') . '», que no existe';
                    continue;
                }
                $covered[$routeName] = true;
            }
            //`ve` decide quién ve el capítulo: una ruta suya que no exista lo esconde a todos. No cubre: cubre `rutas`.
            $seenBy = is_array($chapter) ? ($chapter['ve'] ?? []) : [];
            foreach (is_array($seenBy) ? $seenBy : [] as $routeName) {
                if ($offModule($routeName)) {
                    continue;
                }
                if (!is_string($routeName) || !array_key_exists($routeName, $routes)) {
                    $failures[] = 'el capítulo «' . ($chapter['slug'] ?? '?') . '» (' . ($chapter['idioma'] ?? '?') . ') tiene en `ve` la ruta «' . (is_string($routeName) ? $routeName : '?') . '», que no existe';
                }
            }
        }

        //a2) Las secciones (H182, H198): `<!-- ve: … -->` solo en la línea siguiente a un `##` o un `###`, bien formado,
        //con rutas del capítulo que existan. Se mira la FUENTE de cada capítulo del índice; bin/manual aplica la misma regla.
        foreach ($index as $chapter) {
            if (!is_array($chapter) || !is_string($chapter['slug'] ?? null) || !is_string($chapter['idioma'] ?? null) || !is_string($chapter['origen'] ?? null)) {
                continue;
            }
            $source = $root . '/src/app/manual/' . $chapter['origen'] . '/' . $chapter['idioma'] . '/' . $chapter['slug'] . '.md';
            $text = is_file($source) ? file_get_contents($source) : false;
            if ($text === false) {
                $failures[] = 'no se pudo leer la fuente del capítulo «' . $chapter['slug'] . '» (' . $chapter['idioma'] . '): ' . $source;
                continue;
            }
            $chapterRoutes = $chapter['rutas'] ?? [];
            $lines = preg_split('/\R/', $text) ?: [];
            $inCode = false;
            foreach ($lines as $i => $line) {
                if (str_starts_with(ltrim($line), '```')) {
                    $inCode = !$inCode;
                }
                if ($inCode || preg_match('/<!--\s*ve\b/', $line) !== 1) {
                    continue;
                }
                $where = 'src/app/manual/' . $chapter['origen'] . '/' . $chapter['idioma'] . '/' . $chapter['slug'] . '.md:' . ($i + 1);
                if (preg_match('/^#{2,3}\s/', $lines[$i - 1] ?? '') !== 1) {
                    $failures[] = "{$where}: el marcador de sección no está en la línea siguiente a un `##` o un `###`";
                    continue;
                }
                if (preg_match('/^<!-- ve: ([a-z0-9]+(?:-[a-z0-9]+)*(?:, [a-z0-9]+(?:-[a-z0-9]+)*)*) -->$/', trim($line), $marker) !== 1) {
                    $failures[] = "{$where}: el marcador de sección está mal formado (<!-- ve: ruta, ruta -->)";
                    continue;
                }
                foreach (explode(', ', $marker[1]) as $routeName) {
                    if (!is_array($chapterRoutes) || !in_array($routeName, $chapterRoutes, true)) {
                        $failures[] = "{$where}: la sección nombra «{$routeName}», que no está en las `rutas` del capítulo";
                    } elseif ($offModule($routeName)) {
                        continue;
                    } elseif (!array_key_exists($routeName, $routes)) {
                        $failures[] = "{$where}: la sección nombra «{$routeName}», que no existe";
                    }
                }
            }
        }

        if ($notApplicable !== []) {
            $total = array_sum(array_map('count', $notApplicable));
            echoTerminal("\e[94mINFO:\e[39m 61 manual: {$total} ruta(s) citada(s) no aplica(n), módulo apagado: " . implode(', ', array_map(
                static fn (string $module, array $names): string => $module . ' (' . count($names) . ')',
                array_keys($notApplicable),
                $notApplicable
            )) . '.');
        }

        //b) La cobertura: las pantallas sin capítulo.
        $familiesFile = $root . '/' . self::MANUAL_NOT_SCREENS_RELATIVE_PATH;
        $baselineFile = $root . '/' . self::MANUAL_COVERAGE_BASELINE_RELATIVE_PATH;
        $missing = Distribution::missing([self::MANUAL_NOT_SCREENS_RELATIVE_PATH, self::MANUAL_COVERAGE_BASELINE_RELATIVE_PATH], $root);
        if ($missing !== []) {
            if (Distribution::isDistribution($root)) {
                echoTerminal("\e[33mAVISO:\e[39m 61 manual: sin " . implode(' ni ', $missing) . ', que no viajan: la cobertura no se mide aquí.');
                return $failures;
            }
            return array_merge($failures, ['faltan ' . implode(' y ', $missing) . ': la cobertura del manual NO se ha comprobado']);
        }
        $families = json_decode((string) file_get_contents($familiesFile), true);
        $baseline = json_decode((string) file_get_contents($baselineFile), true);
        if (!is_array($families) || !is_array($families['familias'] ?? null) || !is_array($baseline) || !is_int($baseline['sin_capitulo'] ?? null)) {
            return array_merge($failures, ['no se pudo leer ' . self::MANUAL_NOT_SCREENS_RELATIVE_PATH . ' o ' . self::MANUAL_COVERAGE_BASELINE_RELATIVE_PATH . ': la cobertura NO se ha comprobado']);
        }
        $patterns = [];
        foreach ($families['familias'] as $family) {
            if (!is_array($family) || !is_string($family['nombre'] ?? null) || @preg_match('#' . str_replace('#', '\\#', $family['nombre']) . '#', '') === false) {
                return array_merge($failures, ['una familia de ' . self::MANUAL_NOT_SCREENS_RELATIVE_PATH . ' no es una expresión regular válida']);
            }
            $patterns[] = '#' . str_replace('#', '\\#', $family['nombre']) . '#';
        }
        $screens = [];
        //El panel vive donde diga admin_path (P399).
        $panelPattern = '#/' . preg_quote(ProjectStart::adminPath(), '#') . '/#';
        foreach ($routes as $key => $route) {
            $name = is_string($key) && $key !== '' ? $key : (string) ($route['name'] ?? '');
            if (!is_array($route) || !($route['require_login'] ?? false) || !str_contains(strtoupper((string) ($route['method'] ?? '')), 'GET')) {
                continue;
            }
            //La dirección, con cada parámetro relleno: la de una ruta con {id} también cae bajo el panel.
            $url = get_route($name, array_fill_keys(array_keys((array) ($route['parameters'] ?? [])), '1'), true);
            if (!is_string($url) || preg_match($panelPattern, (string) parse_url($url, \PHP_URL_PATH)) !== 1) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $name) === 1) {
                    continue 2;
                }
            }
            $screens[] = $name;
        }
        sort($screens);
        $without = array_values(array_filter($screens, fn (string $name): bool => !isset($covered[$name])));
        $count = count($without);
        $frozen = $baseline['sin_capitulo'];
        $first = implode(', ', array_slice($without, 0, 5));
        if ($count > $frozen) {
            return array_merge($failures, ["{$count} pantalla(s) del panel sin capítulo del manual, y la línea base es {$frozen}: una pantalla nueva necesita su capítulo (ADR 0072). Las primeras: {$first}"]);
        }
        echoTerminal("\e[94mINFO:\e[39m 61 manual: {$count} de " . count($screens) . " pantalla(s) del panel sin capítulo (línea base {$frozen})"
            . ($count < $frozen ? '; BAJA: actualiza ' . self::MANUAL_COVERAGE_BASELINE_RELATIVE_PATH : '') . ($first !== '' ? ". Las primeras: {$first}" : '.'));
        return $failures;
    }

    /**
     * 91. Las pantallas del manual que cambiaron después de quedar al día (ManualScreens) y los capítulos tocados sin apuntar.
     * En el repositorio del framework, falla; en un proyecto, avisa: allí el manual es de quien lo lleva. Las rutas que el
     * mapa del código no resuelve se cuentan siempre: no están vigiladas; una que lo estaba y dejó de estarlo es un problema.
     *
     * @param array{screens:array<string,array<string,mixed>>,unwatched:array<string,string>}|null $measured Para las pruebas.
     * @param array<string,array<string,string>>|null $state Para las pruebas.
     * @param bool|null $distribution Para las pruebas.
     * @return string[]
     */
    protected static function checkManualScreens(?array $measured = null, ?array $state = null, ?bool $distribution = null): array
    {
        $started = microtime(true);
        $measured ??= ManualScreens::measure();
        $broken = $state === null ? ManualScreens::broken() : null;
        $state ??= $broken === null ? ManualScreens::state($measured['screens']) : [];
        $distribution ??= Distribution::isDistribution();
        $watched = count($measured['screens']);
        $problems = [];
        if ($broken !== null) {
            $problems[] = $broken;
        } elseif ($watched === 0) {
            $problems[] = 'ninguna pantalla del manual vigilada: el índice del manual o el mapa del código no dieron nada';
        } elseif ($state === []) {
            $problems[] = 'no hay nada guardado en ' . ManualScreens::FRAMEWORK_FILE . ': la primera vez, bin/cli manual-screens first=yes';
        } else {
            $status = ManualScreens::compare($measured['screens'], $state);
            if ($status['pending'] !== []) {
                $problems[] = count($status['pending']) . ' pantalla(s) del manual cambiaron y nadie ha dicho si su capítulo sigue valiendo: '
                    . implode(', ', array_map(fn(string $route): string => "{$route} ({$measured['screens'][$route]['chapter']})", $status['pending']))
                    . '. Las tres salidas: ' . ManualScreens::WAYS_OUT . '.';
            }
            if ($status['unrecorded'] !== []) {
                $problems[] = count($status['unrecorded']) . ' pantalla(s) sin apuntar, porque su capítulo cambió de texto o porque son nuevas: corre bin/manual (o bin/cli manual-screens chapters=yes): '
                    . implode(', ', $status['unrecorded']) . '.';
            }
            $lost = ManualScreens::lost($measured['unwatched'], $state);
            if ($lost !== []) {
                $problems[] = count($lost) . ' pantalla(s) guardada(s) que han dejado de vigilarse: '
                    . implode('; ', array_map(fn(string $route): string => "{$route}, {$measured['unwatched'][$route]}", $lost)) . '. Salida: ' . ManualScreens::LOST_WAY_OUT . '.';
            }
        }
        $partial = count(array_filter($measured['screens'], fn(array $screen): bool => $screen['unresolved'] !== []));
        echoTerminal("\e[94mINFO:\e[39m 91 manual: {$watched} pantalla(s) vigilada(s), {$partial} de ellas con alguna vista que el mapa no resuelve; "
            . count($measured['unwatched']) . ' ruta(s) de capítulo sin vigilar (bin/cli manual-screens dice por qué); ' . number_format(microtime(true) - $started, 1, ',', '') . ' s.');
        if ($distribution) {
            foreach ($problems as $problem) {
                echoTerminal("\e[33mAVISO:\e[39m 91 manual: {$problem}");
            }
            return [];
        }
        return $problems;
    }

    /**
     * 71. El censo de SCSS no se mueve de su línea base (H163): ni clases que pisan al tema, ni clases propias declaradas, ni
     * reglas que no pueden casar, ni líneas, ni reglas del CSS compilado. Una bajada sin rehacer la base también cae.
     *
     * Delega en `bin/censo-scss --trinquete`, que compila con `gulp sass-all` y es donde viven el universo y el método.
     * Compila porque gulp solo reescribe un CSS que cambia: por la fecha no se puede saber si el compilado está al día.
     *
     * @return string[]
     */
    protected static function checkScssCensus(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $script = $root . '/bin/censo-scss';

        if (!is_file($script)) {
            //Una comprobación que no encuentra su instrumento NO reporta «todo bien». LEY 18.
            return ['no existe ' . $script . ': el trinquete del censo de SCSS NO se ha comprobado'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
        exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($script) . ' --trinquete 2>&1', $output, $status);

        $line = '';
        $extra = [];
        foreach ($output as $candidate) {
            if (mb_strpos($candidate, 'TRINQUETE') === 0) {
                $line = $candidate;
            } elseif ($line !== '' && mb_strpos($candidate, '    ') === 0) {
                $extra[] = trim($candidate);
            }
        }

        if ($status !== 0) {
            return array_merge([$line !== '' ? $line : 'el censo de SCSS salió con código ' . $status . ': ' . mb_substr(implode(' ', $output), -300)], $extra);
        }
        //Sin veredicto no se comparó nada (un censo que ignora --trinquete sale con 0 y escribe la foto). LEY 18.
        if ($line === '') {
            return ['bin/censo-scss --trinquete salió con 0 sin línea TRINQUETE: el censo de SCSS NO se ha comparado con su línea base'];
        }

        echoTerminal("\e[94mINFO:\e[39m 71 " . mb_substr($line, mb_strlen('TRINQUETE: ')));
        return [];
    }

    /**
     * 73. La puerta del desuso (H491 (7)), en MODO INFORME: lista toda marca de desuso de un comentario de `src/` y dice
     * si lleva su cola (sustituto y prueba, o la decisión del PO que la mata). No falla nunca: es la primera ronda.
     *
     * @return string[] Siempre vacío mientras esté en modo informe.
     */
    protected static function checkDeprecationMarks(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);
        $canary = self::deprecationGateCanary();
        if ($canary !== '') {
            echoTerminal("\e[94mINFO:\e[39m desuso (73), MODO INFORME: CANARIO MUERTO, {$canary}: la lista de abajo no vale.");
        }
        $decisions = $root . '/.agents/docs/decisiones-del-po.md';
        $decisionsText = is_file($decisions) ? (string) file_get_contents($decisions) : null;
        $files = 0;
        $counts = ['válida' => 0, 'inválida' => 0, 'sin comprobar' => 0, 'no aplica' => 0];
        $lines = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $path = str_replace('\\', '/', (string) $file->getPathname());
            $relative = mb_substr($path, mb_strlen($repoRoot) + 1);
            $extension = strtolower((string) pathinfo($path, \PATHINFO_EXTENSION));
            //Los enlaces (los de statics/server-delegated, al servir) repetirían su origen.
            if (!$file->isFile() || $file->isLink() || !in_array($extension, ['php', 'js', 'ts', 'scss'], true) || str_ends_with($path, '.min.js')
                || preg_match('#(^|/)(vendor|node_modules)/|^statics/plugins/|^statics/server-delegated/|^app/logs/|^app/cache/#', $relative) === 1) {
                continue;
            }
            $files++;
            $content = (string) file_get_contents($path);
            if (mb_stripos($content, 'deprecated') === false && mb_stripos($content, 'en desuso') === false) {
                continue;
            }
            foreach (self::deprecationMarks($content, $extension) as $mark) {
                [$verdict, $reason] = self::deprecationVerdict(self::deprecationMarkParts($mark['text']), $decisionsText);
                $counts[$verdict]++;
                $lines[] = "src/{$relative}:{$mark['line']} · {$verdict}" . ($reason !== '' ? " ({$reason})" : '') . ' · ' . mb_substr(trim($mark['text']), 0, 160, 'UTF-8');
            }
        }
        foreach ($lines as $line) {
            echoTerminal("\e[94mDESUSO:\e[39m {$line}");
        }
        echoTerminal("\e[94mINFO:\e[39m desuso (73) ejecutada en MODO INFORME (no falla): " . count($lines) . " marca(s) en {$files} archivo(s) de src/ (php, js, ts y scss; sin vendor, node_modules, *.min.js, statics/plugins, logs ni caché): {$counts['válida']} válida(s), {$counts['inválida']} inválida(s), {$counts['sin comprobar']} sin comprobar, {$counts['no aplica']} que no aplica(n) aquí.");
        return [];
    }

    /**
     * Las marcas de desuso de un archivo, solo dentro de comentarios: por tokens en PHP; en JS, TS y SCSS, con un lector
     * que salta las cadenas. Una por línea que la lleve.
     *
     * @param string $content
     * @param string $extension php, js, ts o scss
     * @return array<int,array{line:int,text:string}>
     */
    protected static function deprecationMarks(string $content, string $extension): array
    {
        $comments = [];
        if ($extension === 'php') {
            foreach (token_get_all($content) as $token) {
                if (is_array($token) && ($token[0] === \T_COMMENT || $token[0] === \T_DOC_COMMENT)) {
                    $comments[] = [(int) $token[2], (string) $token[1]];
                }
            }
        } else {
            $length = strlen($content);
            $line = 1;
            for ($i = 0; $i < $length; $i++) {
                $char = $content[$i];
                if ($char === "\n") {
                    $line++;
                } elseif ($char === '"' || $char === "'" || $char === '`') {
                    for ($i++; $i < $length && $content[$i] !== $char; $i++) {
                        if ($content[$i] === '\\') {
                            $i++;
                            //Una cadena partida con la barra al final de la línea también cuenta esa línea.
                            if (($content[$i] ?? '') === "\n") {
                                $line++;
                            }
                        } elseif ($content[$i] === "\n") {
                            $line++;
                        }
                    }
                } elseif ($char === '/' && ($content[$i + 1] ?? '') === '/') {
                    $end = strpos($content, "\n", $i);
                    $end = $end === false ? $length : $end;
                    $comments[] = [$line, substr($content, $i, $end - $i)];
                    $i = $end - 1;
                } elseif ($char === '/' && ($content[$i + 1] ?? '') === '*') {
                    $end = strpos($content, '*/', $i + 2);
                    $end = $end === false ? $length : $end + 2;
                    $block = substr($content, $i, $end - $i);
                    $comments[] = [$line, $block];
                    $line += substr_count($block, "\n");
                    $i = $end - 1;
                }
            }
        }
        $marks = [];
        $needle = '/(@' . 'deprecated|en desuso)/iu';
        foreach ($comments as [$start, $text]) {
            foreach (preg_split('/\R/', $text) ?: [] as $offset => $row) {
                if (preg_match($needle, $row) === 1) {
                    $marks[] = ['line' => $start + $offset, 'text' => $row];
                }
            }
        }
        return $marks;
    }

    /**
     * La cola de una marca: `<desde> sale en <X.Y.Z> · sustituto: <símbolo> · prueba: <suite> <caso>` o
     * `<desde> sale en <X.Y.Z> · muere: decisiones-del-po <AAAA-MM-DD> «<cita>»`. Sin ninguna de las dos, `form` es null.
     *
     * @param string $text
     * @return array{form:string|null,substitute?:string,suite?:string,case?:string,date?:string,quote?:string}
     */
    protected static function deprecationMarkParts(string $text): array
    {
        $head = '(?:@' . 'deprecated|en desuso)\s+\S+\s+sale en\s+\d+\.\d+\.\d+\s*·\s*';
        if (preg_match('/' . $head . 'sustituto:\s*(\S+)\s*·\s*prueba:\s*(\S+)\s+(.+?)\s*(?:\*\/)?\s*$/iu', $text, $m) === 1) {
            return ['form' => 'substitute', 'substitute' => $m[1], 'suite' => $m[2], 'case' => $m[3]];
        }
        if (preg_match('/' . $head . 'muere:\s*decisiones-del-po\s+(\d{4}-\d{2}-\d{2})\s+«(.+?)»/iu', $text, $m) === 1) {
            return ['form' => 'decision', 'date' => $m[1], 'quote' => $m[2]];
        }
        return ['form' => null];
    }

    /**
     * El veredicto de una marca con su cola: válida, inválida, sin comprobar (un símbolo que no se reconoce) o no aplica
     * (la decisión del PO, en una distribución, donde su registro no viaja).
     *
     * @param array{form:string|null,substitute?:string,suite?:string,case?:string,date?:string,quote?:string} $parts
     * @param string|null $decisionsText El registro de decisiones del PO, o null si no está
     * @return array{0:string,1:string}
     */
    protected static function deprecationVerdict(array $parts, ?string $decisionsText): array
    {
        $substitute = $parts['substitute'] ?? '';
        $suiteName = $parts['suite'] ?? '';
        $case = $parts['case'] ?? '';
        $date = $parts['date'] ?? '';
        $quote = $parts['quote'] ?? '';
        if ($parts['form'] === null) {
            return ['inválida', 'sin la cola: «sale en X.Y.Z · sustituto: … · prueba: …» o «· muere: decisiones-del-po …»'];
        }
        if ($parts['form'] === 'decision') {
            if ($decisionsText === null) {
                return ['no aplica', 'el registro de decisiones del PO no viaja'];
            }
            foreach (preg_split('/\R/', $decisionsText) ?: [] as $row) {
                if (str_contains($row, $date) && str_contains($row, $quote)) {
                    return str_contains(mb_strtolower($row), 'tachada') ? ['inválida', 'la decisión está tachada'] : ['válida', ''];
                }
            }
            return ['inválida', 'no hay fila con esa fecha y esa cita en decisiones-del-po.md'];
        }
        $suite = 'unit-tests:' . $suiteName;
        $action = \PiecesPHP\Terminal\CliActions::exists($suite) ? \PiecesPHP\Terminal\CliActions::get($suite) : null;
        if ($action === null) {
            return ['inválida', "la suite {$suite} no existe"];
        }
        $suiteFile = (string) $action->definedIn();
        //El caso, como comienzo del nombre entre comillas dentro de un $check (también con el nombre en otra línea): «v1»
        //no casa con «v10».
        $suiteText = is_file($suiteFile) ? (string) file_get_contents($suiteFile) : '';
        $caseFound = $case !== '' && preg_match('/\$check\([^;]*?[\'"]' . preg_quote($case, '/') . '[\s\'"]/s', $suiteText) === 1;
        if (!$caseFound) {
            return ['inválida', "el caso «{$case}» no está en un \$check de {$suite}"];
        }
        $symbol = ltrim($substitute, '\\');
        $symbol = preg_replace('/\(\)$/', '', $symbol) ?? $symbol;
        if (str_contains($symbol, '::')) {
            [$class, $member] = explode('::', $symbol, 2);
            $known = class_exists($class) && (method_exists($class, $member) || defined($symbol) || property_exists($class, ltrim($member, '$')));
        } else {
            $known = class_exists($symbol) || interface_exists($symbol) || trait_exists($symbol) || function_exists($symbol) || defined($symbol);
        }
        if (!$known && function_exists('get_config') && get_config($symbol) !== false) {
            $known = true;
        }
        return $known ? ['válida', ''] : ['sin comprobar', "no reconozco el sustituto «{$substitute}»"];
    }

    /**
     * El canario de la 73: ve una marca bien formada de un comentario, rechaza una sin sustituto e ignora una cadena que
     * dice lo mismo fuera de un comentario. Devuelve '' si está vivo, o qué falló.
     *
     * @return string
     */
    protected static function deprecationGateCanary(): string
    {
        $tag = '@' . 'deprecated';
        $php = "<?php\n// {$tag} 1.0.0 sale en 2.0.0 · sustituto: PiecesPHP\\Core\\Config · prueba: core/zz zz1\n/* {$tag} 1.0.0 sale en 2.0.0 */\n\$a = '{$tag} 1.0.0';\n";
        $marks = self::deprecationMarks($php, 'php');
        if (count($marks) !== 2) {
            return 'en PHP ve ' . count($marks) . ' marca(s) de 2 (las dos de comentario, y no la cadena)';
        }
        $good = self::deprecationMarkParts($marks[0]['text']);
        if ($good['form'] !== 'substitute' || ($good['substitute'] ?? '') !== 'PiecesPHP\\Core\\Config' || ($good['suite'] ?? '') !== 'core/zz') {
            return 'no lee la cola de la marca bien formada';
        }
        if (self::deprecationMarkParts($marks[1]['text'])['form'] !== null) {
            return 'acepta una marca sin sustituto';
        }
        $js = "var a = \"{$tag} x\";\n// {$tag} 1.0.0 sale en 2.0.0 · muere: decisiones-del-po 2026-01-01 «zz»\n/*\n {$tag} 1.0.0\n*/\n";
        $jsMarks = self::deprecationMarks($js, 'js');
        if (count($jsMarks) !== 2 || $jsMarks[0]['line'] !== 2 || $jsMarks[1]['line'] !== 4 || self::deprecationMarkParts($jsMarks[0]['text'])['form'] !== 'decision') {
            return 'en JS no ve las marcas de los comentarios (de línea y de bloque), o ve la de la cadena';
        }
        return '';
    }

    /**
     * 72. El registro de escaparates (H220, P300): el tema replica nuestro panel, y `files/dev/escaparates.json` dice qué
     * escaparate replica cada vista y con qué huella de sus fuentes se concilió.
     *
     * FALLA solo si el registro se pudre (forma, rutas, fuentes, commits). Lo desfasado y lo que no tiene escaparate se
     * AVISA: es trabajo para el agente del tema, no un fallo del framework. No lee el repositorio del tema.
     *
     * @return string[]
     */
    protected static function checkShowcases(): array
    {
        $root = Distribution::root();
        $routes = get_routes();
        $review = self::showcaseRegistryReview($root . '/' . self::SHOWCASES_RELATIVE_PATH, $root, is_array($routes) ? $routes : []);
        if ($review['failures'] !== []) {
            return $review['failures'];
        }
        echoTerminal("\e[94mINFO:\e[39m 72 " . $review['line']);
        foreach ($review['groups'] as $group => $names) {
            if ($names !== []) {
                echoTerminal('    ' . $group . ': ' . implode(', ', $names));
            }
        }
        return [];
    }

    /**
     * Revisa el registro de escaparates contra la tabla de rutas y el árbol (comprobación 72; la suite la llama con copias).
     *
     * Universo: rutas con GET entre sus métodos, con sesión, sin «statics» en el patrón y bajo la dirección del panel
     * (ProjectStart::adminPath(), como la 61), menos `no_es_vista`.
     *
     * @param string $registryFile El registro (o una copia).
     * @param string $root Donde se leen las fuentes y se consulta git.
     * @param array<mixed> $routes Nombre => ['method' => …, 'route' => …, 'require_login' => …], como get_routes().
     * @param callable(string): bool|null $isOff Si una ruta que no está en la tabla es de un módulo apagado (por omisión,
     *                                          offModuleOfRoute()): no aplica, como en la 61, y no falla.
     * @param callable(string, array<mixed>): bool|null $inPanel Si la ruta vive bajo el panel (por omisión, su dirección
     *                                                         con get_route() contra adminPath(), como la 61).
     * @return array{failures: string[], line: string, counts: array<string,int>, groups: array<string,string[]>}
     */
    public static function showcaseRegistryReview(string $registryFile, string $root, array $routes, ?callable $isOff = null, ?callable $inPanel = null): array
    {
        $isOff = $isOff ?? fn (string $routeName): bool => self::offModuleOfRoute($routeName) !== null;
        if ($inPanel === null) {
            $panelPattern = '#/' . preg_quote(ProjectStart::adminPath(), '#') . '/#';
            $inPanel = static function (string $routeName, array $route) use ($panelPattern): bool {
                //La dirección, con cada parámetro relleno: la de una ruta con {id} también cae bajo el panel.
                $url = get_route($routeName, array_fill_keys(array_keys((array) ($route['parameters'] ?? [])), '1'), true);
                return is_string($url) && preg_match($panelPattern, (string) parse_url($url, \PHP_URL_PATH)) === 1;
            };
        }
        $empty = ['failures' => [], 'line' => '', 'counts' => [], 'groups' => []];
        $name = basename($registryFile);
        $data = is_file($registryFile) ? json_decode((string) file_get_contents($registryFile), true) : null;
        if (!is_array($data)) {
            return ['failures' => ["{$name} no existe o no es JSON válido: el registro de escaparates NO se ha comprobado"]] + $empty;
        }
        foreach (['why' => 'string', 'metodo' => 'string', 'vistas' => 'array', 'no_es_vista' => 'array'] as $key => $type) {
            if (($type === 'string' && !is_string($data[$key] ?? null)) || ($type === 'array' && !is_array($data[$key] ?? null))) {
                return ['failures' => ["{$name} no trae «{$key}» ({$type}): el registro de escaparates NO se ha comprobado"]] + $empty;
            }
        }

        //Por nombre, como la 61: la clave o, si no la hay, su «name».
        $byName = [];
        foreach ($routes as $key => $route) {
            $routeName = is_string($key) && $key !== '' ? $key : (is_array($route) ? (string) ($route['name'] ?? '') : '');
            if ($routeName !== '' && is_array($route)) {
                $byName[$routeName] = $route;
            }
        }
        $routes = $byName;
        if ($routes === []) {
            return ['failures' => ['la tabla de rutas sale vacía: no se leyó, y el registro de escaparates NO se ha comprobado']] + $empty;
        }
        //Lo que el registro puede nombrar (GET, sesión, sin «statics»); el universo, eso mismo bajo el panel.
        $nameable = [];
        $universe = [];
        foreach ($routes as $key => $route) {
            $methods = array_map('trim', explode('|', strtoupper((string) ($route['method'] ?? ''))));
            if (in_array('GET', $methods, true) && ($route['require_login'] ?? false) && !str_contains((string) ($route['route'] ?? ''), 'statics')) {
                $nameable[$key] = true;
                if ($inPanel($key, $route)) {
                    $universe[$key] = true;
                }
            }
        }
        $outside = static fn (string $route): string => "la ruta «{$route}» existe pero el registro no puede nombrarla (sin GET, sin sesión o con «statics»)";

        $failures = [];
        $seen = [];
        $notViews = [];
        $off = [];
        foreach ($data['no_es_vista'] as $i => $entry) {
            $route = is_array($entry) ? ($entry['ruta'] ?? null) : null;
            if (!is_string($route) || !is_string($entry['motivo'] ?? null) || trim($entry['motivo']) === '') {
                $failures[] = "no_es_vista[{$i}]: le falta «ruta» o «motivo»";
                continue;
            }
            if (!array_key_exists($route, $routes)) {
                if ($isOff($route)) {
                    $off[] = $route;
                } else {
                    $failures[] = "no_es_vista: la ruta «{$route}» no existe en la tabla de rutas";
                }
            } elseif (!isset($nameable[$route])) {
                $failures[] = 'no_es_vista: ' . $outside($route);
            }
            if (isset($seen[$route])) {
                $failures[] = "la ruta «{$route}» está repetida en el registro";
            }
            $seen[$route] = true;
            $notViews[$route] = true;
        }

        $stale = [];
        $unreconciled = [];
        $withShowcase = [];
        foreach ($data['vistas'] as $i => $entry) {
            $route = is_array($entry) ? ($entry['ruta'] ?? null) : null;
            $sources = is_array($entry) ? ($entry['fuentes'] ?? null) : null;
            if (!is_string($route) || !array_key_exists('escaparate', $entry) || !is_array($sources) || $sources === []
                || !array_key_exists('huella', $entry) || !array_key_exists('conciliado', $entry)) {
                $failures[] = "vistas[{$i}]: le falta «ruta», «escaparate», «fuentes», «huella» o «conciliado»";
                continue;
            }
            //Una cadena, o una lista de cadenas si la vista tiene pestañas con escaparate cada una.
            $showcases = is_array($entry['escaparate']) ? $entry['escaparate'] : [$entry['escaparate']];
            if ($showcases === [] || count(array_filter($showcases, fn ($x): bool => is_string($x) && $x !== '')) !== count($showcases)) {
                $failures[] = "«{$route}»: el escaparate es una cadena o una lista no vacía de cadenas";
                continue;
            }
            if (isset($seen[$route])) {
                $failures[] = isset($notViews[$route]) ? "la ruta «{$route}» está en vistas y en no_es_vista" : "la ruta «{$route}» está repetida en el registro";
            }
            $seen[$route] = true;
            if (!array_key_exists($route, $routes)) {
                if ($isOff($route)) {
                    //De un módulo apagado: sus fuentes pueden no existir en un clon que lo quitó.
                    $off[] = $route;
                } else {
                    $failures[] = "vistas: la ruta «{$route}» no existe en la tabla de rutas";
                }
                continue;
            }
            if (!isset($nameable[$route])) {
                $failures[] = 'vistas: ' . $outside($route);
                continue;
            }
            $sourcesOk = true;
            foreach ($sources as $source) {
                if (!is_string($source) || !is_file($root . '/' . $source)) {
                    $failures[] = "«{$route}»: la fuente «" . (is_string($source) ? $source : '?') . '» no existe';
                    $sourcesOk = false;
                }
            }
            $fingerprint = $entry['huella'];
            $commit = $entry['conciliado'];
            if (($fingerprint === null) !== ($commit === null)) {
                $failures[] = "«{$route}»: huella y conciliado van juntos (las dos o ninguna)";
                continue;
            }
            if ($fingerprint !== null && (!is_string($fingerprint) || preg_match('/^[0-9a-f]{40}$/', $fingerprint) !== 1)) {
                $failures[] = "«{$route}»: la huella no es un sha1";
                continue;
            }
            if ($commit !== null && (!is_string($commit) || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1)) {
                $failures[] = "«{$route}»: conciliado «" . (is_string($commit) ? $commit : '?') . '» no es un hash entero (40 hexadecimales)';
                continue;
            }
            if ($commit !== null && !self::isHistoryCommit($root, $commit)) {
                $failures[] = "«{$route}»: conciliado «{$commit}» no es un commit del historial";
                continue;
            }
            //La huella registrada es la de sus fuentes en el commit conciliado: una inventada no se queda «desfasada» para siempre.
            if ($commit !== null) {
                $missing = [];
                $atCommit = self::showcaseFingerprint($sources, function (string $file) use ($root, $commit, &$missing): ?string {
                    $content = self::gitBlob($root, $commit, $file);
                    if ($content === null) {
                        $missing[] = $file;
                    }
                    return $content;
                });
                if ($missing !== []) {
                    $failures[] = "«{$route}»: la fuente «{$missing[0]}» no existía en el commit conciliado {$commit}: recalcula la huella en un commit que tenga todas sus fuentes, o pon huella y conciliado a null hasta conciliarla";
                    continue;
                }
                if ($atCommit !== $fingerprint) {
                    $failures[] = "«{$route}»: la huella registrada no es la de sus fuentes en el commit conciliado {$commit}";
                    continue;
                }
            }
            if (isset($universe[$route])) {
                $withShowcase[] = $route;
            }
            if ($fingerprint === null) {
                $unreconciled[] = $route;
            } elseif ($sourcesOk && self::showcaseFingerprint($sources, fn (string $file): ?string => ($c = @file_get_contents($root . '/' . $file)) === false ? null : $c) !== $fingerprint) {
                $stale[] = $route;
            }
        }
        if ($failures !== []) {
            return ['failures' => $failures] + $empty;
        }

        //Un universo vacío no es «todo cubierto»: es que la tabla de rutas no se leyó (o el filtro del panel quedó ciego).
        if ($universe === []) {
            return ['failures' => ['el universo de la 72 sale con 0 vistas: la tabla de rutas no se leyó (o ninguna cuelga del panel); el registro de escaparates NO se ha comprobado']] + $empty;
        }
        $views = array_diff(array_keys($universe), array_keys($notViews));
        $without = array_values(array_diff($views, $withShowcase));
        sort($without);
        sort($stale);
        sort($unreconciled);
        sort($off);
        $counts = ['N' => count($withShowcase), 'M' => count($views), 'K' => count($stale), 'S' => count($unreconciled), 'U' => count($without)];
        return [
            'failures' => [],
            'line' => "escaparates ejecutada: {$counts['N']}/{$counts['M']} vistas del panel con escaparate; {$counts['K']} desfasadas; {$counts['S']} sin conciliar; {$counts['U']} sin escaparate",
            'counts' => $counts,
            'groups' => ['desfasadas' => $stale, 'sin conciliar' => $unreconciled, 'sin escaparate' => $without, 'de módulos apagados (no aplican)' => $off],
        ];
    }

    /**
     * La huella de las fuentes de una vista: sha1 de «<ruta>\0<sha1 del contenido>\n» por fuente, ordenadas por ruta. El
     * contenido con los CRLF pasados a LF, para que el final de línea de la extracción no la cambie.
     *
     * @param array<mixed> $sources Rutas relativas a la raíz.
     * @param callable(string): ?string $read El contenido de una fuente (del árbol o de un commit), o null si no se pudo leer.
     * @return string|null Null si alguna fuente no se pudo leer.
     */
    public static function showcaseFingerprint(array $sources, callable $read): ?string
    {
        $paths = array_values(array_filter($sources, 'is_string'));
        sort($paths, \SORT_STRING);
        $lines = '';
        foreach ($paths as $path) {
            $content = $read($path);
            if (!is_string($content)) {
                return null;
            }
            $lines .= $path . "\0" . sha1(str_replace("\r\n", "\n", $content)) . "\n";
        }
        return sha1($lines);
    }

    /**
     * El contenido de un archivo en un commit (`git cat-file blob <commit>:<ruta>`), sin perder bytes, o null si no existía.
     *
     * @param string $root
     * @param string $commit
     * @param string $path
     * @return string|null
     */
    protected static function gitBlob(string $root, string $commit, string $path): ?string
    {
        $process = proc_open(
            ['git', '-C', $root, '--no-optional-locks', 'cat-file', 'blob', $commit . ':' . $path],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return null;
        }
        $content = stream_get_contents($pipes[1]);
        //RETORNO-IGNORADO: el error de git no aporta; decide el código de salida.
        stream_get_contents($pipes[2]);
        //RETORNO-IGNORADO: cerrar la tubería ya leída no cambia el resultado; decide proc_close().
        fclose($pipes[1]);
        //RETORNO-IGNORADO: ídem, la del error.
        fclose($pipes[2]);
        return proc_close($process) === 0 && is_string($content) ? $content : null;
    }

    /**
     * Si el commit existe y está en la historia de HEAD.
     *
     * @param string $root
     * @param string $commit
     * @return bool
     */
    protected static function isHistoryCommit(string $root, string $commit): bool
    {
        if (preg_match('/^[0-9a-f]{7,40}$/', $commit) !== 1) {
            return false;
        }
        $output = [];
        $status = 1;
        //RETORNO-IGNORADO: lo que decide es $status.
        exec('git -C ' . escapeshellarg($root) . ' --no-optional-locks merge-base --is-ancestor ' . escapeshellarg($commit) . ' HEAD 2>/dev/null', $output, $status);
        return $status === 0;
    }

    /**
     * 59. Ninguna vista gana `style="`: la cuenta de cada archivo solo baja (fase (1) del rediseño, D16).
     *
     * Delega en `bin/censo-estilos-en-linea --trinquete`, que es donde viven el universo y el método.
     *
     * @return string[]
     */
    protected static function checkInlineStyles(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $script = $root . '/bin/censo-estilos-en-linea';

        if (!is_file($script)) {
            //Una comprobación que no encuentra su instrumento NO reporta «todo bien». LEY 18.
            return ['no existe ' . $script . ': el trinquete de style= en las vistas NO se ha comprobado'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
        exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($script) . ' --trinquete 2>&1', $output, $status);

        $line = '';
        $extra = [];
        foreach ($output as $candidate) {
            if (mb_strpos($candidate, 'TRINQUETE') === 0) {
                $line = $candidate;
            } elseif ($line !== '' && mb_strpos($candidate, '    ') === 0) {
                $extra[] = trim($candidate);
            }
        }

        if ($status !== 0) {
            return array_merge([$line !== '' ? $line : 'el censo de style= salió con código ' . $status], $extra);
        }

        echoTerminal("\e[94mINFO:\e[39m " . ($line !== '' ? mb_substr($line, mb_strlen('TRINQUETE: ')) : 'style= en las vistas comprobado.')
            . ' Universo: las vistas PHP versionadas de src/app bajo view/ o views/.');
        foreach ($extra as $bajada) {
            echoTerminal("      {$bajada}");
        }
        return [];
    }

    /**
     * Ninguna función «para leer» acaba ejecutándose sin estar declarada.
     *
     * `getCompiledSQL()` sin argumento produce SQL NO EJECUTABLE —quita los dos puntos del
     * marcador a propósito—, y `DataTablesHelper` la ejecutaba. Solo se nota cuando hay valores
     * de reemplazo, y por eso durmió años. El censo mira las 22 formas de los cinco
     * repositorios; la lista de EJECUTADA declaradas solo puede encoger. Ver T160, T161 y T164.
     *
     * @return string[]
     */
    protected static function checkReadingForms(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $script = $root . '/bin/censo-formas-de-lectura';

        if (!is_file($script)) {
            //Una comprobación que no encuentra su instrumento NO reporta «todo bien». LEY 18.
            return ['no existe ' . $script . ': el trinquete de formas de lectura NO se ha comprobado'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
        exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($script) . ' --trinquete 2>&1', $output, $status);

        $line = '';
        $extra = [];
        foreach ($output as $candidate) {
            if (mb_strpos($candidate, 'TRINQUETE') === 0) {
                $line = $candidate;
            }
            if (mb_strpos($candidate, '                ') === 0 && mb_strpos($candidate, '.php:') !== false) {
                $extra[] = trim($candidate);
            }
        }

        if ($status !== 0) {
            return array_merge([$line !== '' ? $line : 'el censo de formas de lectura salió con código ' . $status], $extra);
        }

        echoTerminal("\e[94mINFO:\e[39m " . ($line !== '' ? mb_substr($line, mb_strlen('TRINQUETE: ')) : 'formas de lectura comprobadas.'));
        return [];
    }

    /** La línea base de PHPStan. Su cifra vive en el campo; los otros dos sitios tienen que coincidir. */
    const PHPSTAN_BASELINE_RELATIVE_PATH = 'PHPStanResult.Summary.baseline.txt';

    /**
     * Las tres cifras de la línea base de PHPStan dicen lo mismo.
     *
     * El archivo nombra la cifra vigente en TRES sitios: el campo `[TOTAL DE ERRORES VISIBLES]`
     * de su instantánea, el lado izquierdo del `[REPARTO]` más reciente, y la cabecera si nombra
     * alguna. Derivaban cada uno por su lado —749 en la cabecera, 747 en el campo, 744 en el
     * reparto, que era la verdad—, y `bin/phpstan-process-result.php` solo mira el campo.
     *
     * Lee con las convenciones de ese guion: el campo es la ÚLTIMA coincidencia y los repartos
     * van del más reciente al más antiguo. Ese orden no se supone: se comprueba que cada reparto
     * parta de donde llega el siguiente. Ver T168.
     *
     * @return string[]
     */
    protected static function checkPhpStanBaselineAgrees(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $path = $root . '/' . self::PHPSTAN_BASELINE_RELATIVE_PATH;

        if (!is_file($path)) {
            //Una comprobación que no encuentra lo que compara NO reporta «todo bien». LEY 18.
            return ['no existe ' . self::PHPSTAN_BASELINE_RELATIVE_PATH . ': la línea base de PHPStan NO se ha comprobado'];
        }
        $text = (string) file_get_contents($path);

        if (preg_match_all('/\[TOTAL DE ERRORES VISIBLES\]\s*\R\s*(\d+)/u', $text, $campos) < 1) {
            return [self::PHPSTAN_BASELINE_RELATIVE_PATH . ': no tiene campo [TOTAL DE ERRORES VISIBLES]; sin él no hay cifra que comparar'];
        }
        $campo = (int) $campos[1][count($campos[1]) - 1];

        if (preg_match_all('/\[REPARTO\]\s*(\d+)\s*<-\s*(\d+)/u', $text, $repartos, \PREG_SET_ORDER) < 1) {
            return [self::PHPSTAN_BASELINE_RELATIVE_PATH . ': no tiene ningún [REPARTO]; sin él la cifra no dice de dónde viene'];
        }

        $failures = [];
        $total = count($repartos);
        for ($i = 0; $i < $total - 1; $i++) {
            //LA CADENA PRUEBA EL ORDEN: sin ella, «el primero es el más reciente» sería una suposición.
            if ((int) $repartos[$i][2] !== (int) $repartos[$i + 1][1]) {
                $failures[] = 'la cadena de [REPARTO] se rompe: «' . trim($repartos[$i][0]) . '» parte de '
                    . $repartos[$i][2] . ' y el siguiente, «' . trim($repartos[$i + 1][0]) . '», llega a '
                    . $repartos[$i + 1][1] . '. Sin cadena no se sabe cuál es el más reciente.';
            }
        }

        $ultimo = (int) $repartos[0][1];
        if ($campo !== $ultimo) {
            $failures[] = 'el campo [TOTAL DE ERRORES VISIBLES] dice ' . $campo . ' y el [REPARTO] más reciente llega a '
                . $ultimo . ' («' . trim($repartos[0][0]) . '»). Son la misma cifra y no concuerdan.';
        }

        $cabecera = '';
        if (preg_match('/\[NOTA DE MEDICIÓN\][^\n]*\R\s*(.+?)(?:\R[ \t]*\R|\z)/su', $text, $nota) === 1) {
            $cabecera = $nota[1];
        }
        $enCabecera = [];
        if (preg_match_all('/(\d{1,3}(?:\.\d{3})+|\d+)\s+(?:tripletas?|errores)\b/iu', $cabecera, $nombradas) > 0) {
            $enCabecera = array_map(fn ($n) => (int) str_replace('.', '', $n), $nombradas[1]);
        }
        foreach ($enCabecera as $nombrada) {
            if ($nombrada !== $campo) {
                $failures[] = 'la cabecera nombra ' . $nombrada . ' y el campo [TOTAL DE ERRORES VISIBLES] dice ' . $campo
                    . '. La cabecera dice DE DÓNDE sale la cifra, no la repite.';
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m línea base de PHPStan: " . $campo . ' en el campo, igual que el [REPARTO] más reciente ('
                . $ultimo . ' <- ' . $repartos[0][2] . '); ' . $total . ' reparto(s) encadenados; la cabecera '
                . (count($enCabecera) > 0 ? 'nombra la misma cifra.' : 'no nombra cifra.'));
        }

        return $failures;
    }

    /**
     * Las concatenaciones de SQL con valor de petición no han crecido.
     *
     * `where(string)` y `having(string)` CONCATENAN; la vía preparada —array, `WhereSegment`,
     * `HavingSegment`— ya existe. El censo tokeniza y traza hacia atrás dentro del método.
     * Ver T150 y T151.
     *
     * @return string[]
     */
    protected static function checkConcatenatedSql(): array
    {
        return self::runSqlCensusRatchet('censo-sql-concatenado', 'SQL concatenado', 'SQL concatenado comprobado.');
    }

    /**
     * Ningún identificador de SQL (tabla, columna, lista de campos) viene de la petición. Para
     * un identificador no hay marcador: la cota es cero. Ver #020 y #024.
     *
     * @return string[]
     */
    protected static function checkSqlIdentifiers(): array
    {
        return self::runSqlCensusRatchet('censo-sql-identificadores', 'identificadores de SQL', 'identificadores de SQL comprobados.');
    }

    /**
     * La interpolación de SQL con valor de petición no ha crecido: la forma que el censo de
     * concatenaciones no ve. Las C de `processFromQuery()` se declaran con `count` EXACTO (#024).
     *
     * @return string[]
     */
    protected static function checkInterpolatedSql(): array
    {
        return self::runSqlCensusRatchet('censo-sql-interpolado', 'SQL interpolado', 'SQL interpolado comprobado.');
    }

    /**
     * Corre un censo de SQL con `--trinquete`: si falla, devuelve su línea TRINQUETE y los sitios
     * que lista; si pasa, imprime esa línea como INFO.
     *
     * @return string[]
     */
    protected static function runSqlCensusRatchet(string $scriptName, string $what, string $infoFallback): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $script = $root . '/bin/' . $scriptName;

        if (!is_file($script)) {
            //Una comprobación que no encuentra su instrumento NO reporta «todo bien». LEY 18.
            return ['no existe ' . $script . ': el trinquete de ' . $what . ' NO se ha comprobado'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
        exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($script) . ' --trinquete 2>&1', $output, $status);

        $line = '';
        $extra = [];
        foreach ($output as $candidate) {
            if (mb_strpos($candidate, 'TRINQUETE') === 0) {
                $line = $candidate;
            }
            if (mb_strpos($candidate, '                ') === 0 && mb_strpos($candidate, '.php:') !== false) {
                $extra[] = trim($candidate);
            }
        }

        if ($status !== 0) {
            return array_merge([$line !== '' ? $line : 'el censo de ' . $what . ' salió con código ' . $status], $extra);
        }

        echoTerminal("\e[94mINFO:\e[39m " . ($line !== '' ? mb_substr($line, mb_strlen('TRINQUETE: ')) : $infoFallback));
        return [];
    }

    /** Rutas públicas declaradas dentro de un módulo con control de acceso. Solo encoge. */
    /**
     * Ruta absoluta de la línea base de permisos declarados.
     *
     * @return string
     */
    protected static function declaredPermissionsPath(): string
    {
        return dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/' . self::DECLARED_PERMISSIONS_RELATIVE_PATH;
    }

    /**
     * Quién puede abrir cada ruta, preguntándoselo al framework arrancado.
     *
     * Se pregunta con `get_route_roles_allowed()`, que combina LAS DOS FUENTES: lo que declara la
     * ruta y las listas de `src/app/config/roles.php`. Leer solo `rolesAllowed` fue el origen de la
     * afirmación falsa «a users-list no la puede abrir nadie».
     *
     * El mapa va POR NOMBRE, no por entrada: el inventario trae `terminal-help` dos veces.
     *
     * @return array<string,array{requireLogin:bool,roles:array<int|string>}>
     */
    protected static function collectDeclaredPermissions(): array
    {
        $routes = get_routes();
        if (!is_array($routes)) {
            return [];
        }

        $mapa = [];

        foreach ($routes as $route) {
            $name = $route['name'] ?? null;
            if (!is_string($name) || $name === '' || isset($mapa[$name])) {
                continue;
            }

            $codigos = [];
            foreach ((array) get_route_roles_allowed($name, 'code') as $code) {
                //Un código que no sea número se deja TAL CUAL: castear a int lo convertiría en 0,
                //que es el código de root, y el diff mentiría en el sentido más caro.
                $esNumero = is_int($code) || (is_string($code) && $code !== '' && ctype_digit($code));
                $codigos[] = $esNumero ? (int) $code : $code;
            }
            $codigos = array_values(array_unique($codigos, \SORT_REGULAR));
            sort($codigos);

            $mapa[$name] = [
                'requireLogin' => (bool) ($route['require_login'] ?? false),
                'roles' => $codigos,
            ];
        }

        ksort($mapa);

        return $mapa;
    }

    /**
     * Los dos canarios del instrumento. Ningún censo reporta un cero sin probar que ve.
     *
     * @param array<string,array{requireLogin:bool,roles:array<int|string>}> $mapa
     * @return string[]
     */
    protected static function validateDeclaredPermissions(array $mapa): array
    {
        $fallos = [];

        //Canario de LAS DOS FUENTES: `users-list` no declara roles en la ruta y la abren root y
        //administrador general por las listas de roles.php. Si sale vacía, se está leyendo una sola.
        $roles = $mapa['users-list']['roles'] ?? null;
        if (!is_array($roles) || !in_array(0, $roles, true) || !in_array(1, $roles, true)) {
            $fallos[] = 'CANARIO CAÍDO: «users-list» tendría que traer 0 y 1 y trae ['
                . (is_array($roles) ? implode(', ', array_map('strval', $roles)) : 'nada')
                . ']. Se está leyendo solo lo declarado en la ruta, no las listas de roles.php.';
        }

        //Canario de COBERTURA: con la cifra de la matriz HTTP (204) mediría lo mismo. Los módulos apagados bajan el suelo (H364).
        $floor = 300 - self::offModuleRoutesInBaseline($mapa);
        if (count($mapa) <= $floor) {
            $fallos[] = 'CANARIO CAÍDO: la línea base trae ' . count($mapa) . " rutas y tendría que traer más de {$floor}"
                . ' (300, menos las de los módulos apagados). Con 204 se estaría midiendo lo mismo que la matriz por HTTP.';
        }

        return $fallos;
    }

    /**
     * Cuántas rutas de la línea base de permisos eran de un módulo hoy apagado y ya no están (H364). Sin línea base, 0.
     *
     * @param array<string,mixed> $mapa Lo de ahora
     * @return int
     */
    protected static function offModuleRoutesInBaseline(array $mapa): int
    {
        $baseline = json_decode((string) @file_get_contents(self::declaredPermissionsPath()), true);
        if (!is_array($baseline) || !is_array($baseline['rutas'] ?? null)) {
            return 0;
        }
        $off = 0;
        foreach (array_keys($baseline['rutas']) as $name) {
            if (!array_key_exists((string) $name, $mapa) && self::offModuleOfRoute((string) $name) !== null) {
                $off++;
            }
        }
        return $off;
    }

    /**
     * Escribe la línea base de permisos declarados.
     *
     * @param array<string,array{requireLogin:bool,roles:array<int|string>}> $mapa
     * @return bool `false` si no se pudo escribir: una línea base que no se escribió no se anuncia.
     */
    protected static function writeDeclaredPermissions(array $mapa): bool
    {
        $documento = [
            'medido' => [
                'fecha' => date('Y-m-d H:i'),
                'metodo' => 'bin/cli verify-integrity update-permissions=yes: get_route_roles_allowed($nombre, \'code\') sobre cada ruta de get_routes(), sin pedir ninguna URL',
                'fuentes' => 'las dos: los roles declarados en la ruta y las listas de src/app/config/roles.php',
                'rutas' => count($mapa),
            ],
            'rutas' => $mapa,
        ];
        $contenido = json_encode($documento, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        return file_put_contents(self::declaredPermissionsPath(), is_string($contenido) ? $contenido . "\n" : '{}') !== false;
    }

    /**
     * Quién puede abrir cada ruta no ha cambiado sin declararse.
     *
     * La matriz de `bin/walk-matrix` solo recorre GET. Un permiso de crear,
     * editar o borrar se podía revertir y la puerta seguía en verde, con el usuario general
     * borrando un registro real (medido en la ronda #545). Esta puerta no pide ninguna URL, porque
     * pedir un POST EJECUTA la acción: comprobar quién puede borrar pidiendo el borrado es borrar.
     *
     * NO sustituye a la matriz: la matriz demuestra que el servidor obedece lo declarado, y esta
     * solo que lo declarado no se movió. Hacen falta las dos.
     *
     * @return string[]
     */
    protected static function checkDeclaredPermissions(): array
    {
        $path = self::declaredPermissionsPath();
        $baseline = json_decode((string) @file_get_contents($path), true);
        if (!is_array($baseline) || !isset($baseline['rutas']) || !is_array($baseline['rutas'])) {
            return ['no se pudo leer ' . self::DECLARED_PERMISSIONS_RELATIVE_PATH . ': la comprobación no miró nada.'];
        }

        $ahora = self::collectDeclaredPermissions();

        $fallos = self::validateDeclaredPermissions($ahora);
        if (count($fallos) > 0) {
            return $fallos;
        }

        $etiquetas = UsersModel::getTypesUser();
        $conNombre = static function (array $codigos) use ($etiquetas): string {
            $partes = [];
            foreach ($codigos as $codigo) {
                $etiqueta = $etiquetas[$codigo] ?? null;
                $partes[] = is_string($etiqueta) ? $codigo . ' (' . $etiqueta . ')' : (string) $codigo;
            }
            return $partes === [] ? 'nadie' : implode(', ', $partes);
        };

        $sugerencia = ' Si es intencionado, regenera con: bin/cli verify-integrity update-permissions=yes';

        $noAplica = [];
        foreach ($baseline['rutas'] as $nombre => $antes) {
            $nombre = (string) $nombre;
            if (!isset($ahora[$nombre])) {
                //La de un módulo apagado no aplica (H400): se cuenta y no falla.
                $modulo = self::offModuleOfRoute($nombre);
                if ($modulo !== null) {
                    $noAplica[$modulo] = ($noAplica[$modulo] ?? 0) + 1;
                    continue;
                }
                $fallos[] = $nombre . ' — estaba en la línea base y YA NO EXISTE.' . $sugerencia;
                continue;
            }
            $rolesAntes = array_values((array) ($antes['roles'] ?? []));
            $rolesAhora = $ahora[$nombre]['roles'];
            if ($rolesAntes !== $rolesAhora) {
                $entran = array_values(array_diff($rolesAhora, $rolesAntes));
                $salen = array_values(array_diff($rolesAntes, $rolesAhora));
                $fallos[] = $nombre . ' — quién puede abrirla CAMBIÓ. Antes: ' . $conNombre($rolesAntes)
                    . '. Ahora: ' . $conNombre($rolesAhora)
                    . ($entran !== [] ? '. ENTRAN: ' . $conNombre($entran) : '')
                    . ($salen !== [] ? '. SALEN: ' . $conNombre($salen) : '')
                    . '.' . $sugerencia;
            }
            $loginAntes = ($antes['requireLogin'] ?? false) === true;
            if ($loginAntes !== $ahora[$nombre]['requireLogin']) {
                $fallos[] = $nombre . ' — requireLogin pasa de ' . ($loginAntes ? 'true' : 'false')
                    . ' a ' . ($ahora[$nombre]['requireLogin'] ? 'true' : 'false')
                    . ($loginAntes ? '. La ruta deja de ser pública.' : '. LA RUTA PASA A SER PÚBLICA.')
                    . $sugerencia;
            }
        }

        foreach ($ahora as $nombre => $datos) {
            if (!isset($baseline['rutas'][$nombre])) {
                $fallos[] = $nombre . ' — ruta NUEVA, sin línea base. La abren: ' . $conNombre($datos['roles'])
                    . '.' . $sugerencia;
            }
        }

        if ($noAplica !== []) {
            echoTerminal("\e[94mINFO:\e[39m permisos: " . array_sum($noAplica) . ' ruta(s) de la línea base no aplica(n), módulo apagado: ' . implode(', ', array_map(
                static fn (string $modulo, int $cuantas): string => "{$modulo} ({$cuantas})",
                array_keys($noAplica),
                $noAplica
            )) . '.');
        }

        return $fallos;
    }

    /**
     * Toda plantilla nombrada en un `render()` o en un `_render()` con cadena literal existe.
     *
     * Los dos componen la ruta en tiempo de ejecución y la cargan con `require`
     * (BaseController). Una cadena mal escrita NO falla al analizar ni al arrancar:
     * lanza; si nadie la captura, acaba en el manejador global (500). Se descubre
     * cuando un usuario visita esa ruta, y se lleva la página entera.
     *
     * Son DOS cargadores y no componen igual: `_render()` no añade extensión, porque el nombre ya
     * la trae. Y hay una TERCERA familia: diez controladores exponen un `view()` estático que
     * compone la ruta y llama al `render()` de su clase, así que la cadena real la pone quien llama
     * a `view()` y el censo la sigue en dos saltos. El censo cuenta las tres aparte por eso.
     *
     * NO lleva línea base: la puerta es «ninguna rota», no «no han crecido». Y el censo declara su
     * propia cobertura, incluido lo que NO mira, porque una llamada descartada en silencio es una
     * cadena sin vigilar.
     *
     * @return string[]
     */
    protected static function checkRenderedTemplatesExist(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $script = $root . '/bin/censo-plantillas';

        if (!is_file($script)) {
            //Una comprobación que no encuentra su instrumento NO reporta «todo bien». LEY 18.
            return ['no existe ' . $script . ': las plantillas de las vistas NO se han comprobado'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que se lee es $output entero.
        exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($script) . ' --json 2>/dev/null', $output, $status);

        $documento = json_decode(implode("\n", $output), true);
        if (!is_array($documento) || !isset($documento['rotas']) || !is_array($documento['medido'] ?? null)) {
            return ['el censo de plantillas no devolvió un JSON legible (código ' . $status . '): las plantillas NO se han comprobado'];
        }
        self::$templateCensus = $documento;

        $medido = $documento['medido'];
        $resueltas = (int) ($medido['llamadas_resueltas'] ?? 0);
        if ($resueltas < 200) {
            //El canario de cobertura: con el árbol de hoy son más de 200. Si baja de golpe, el censo
            //dejó de ver, y un cero suyo no significaría nada.
            return ['el censo de plantillas solo resolvió ' . $resueltas . ' llamada(s) y con este árbol'
                . ' pasan de 200: el instrumento ha dejado de ver y la comprobación NO vale'];
        }

        $failures = [];
        foreach ($documento['rotas'] as $rota) {
            if (!is_array($rota)) {
                continue;
            }
            //`_render()` no anade extension, asi que ahi las piezas son DOS y el mensaje lo dice:
            //un mensaje que promete tres piezas manda a buscar una que no existe.
            $familia = (string) ($rota['familia'] ?? 'render');
            $cuantas = $familia === 'render' ? 'Las tres piezas' : 'Las dos piezas (este cargador NO anade extension)';
            //En una cadena de dos saltos, saber en cuál de los dos está el error es la mitad del
            //arreglo: quien llamó, por qué `view()` pasó, y dónde acabó buscando.
            $saltos = '';
            if ($familia === 'view') {
                $cuantas = 'Las piezas';
                $saltos = ' DOS SALTOS: lo llama ' . ($rota['salto1'] ?? '?')
                    . ' y pasa por el view() de ' . ($rota['salto2'] ?? '?')
                    . ', que es quien decide la carpeta y el prefijo.';
            }
            if ($familia === 'tabla') {
                $cuantas = 'Las piezas';
                $saltos = ' LA CADENA NO ESTA EN LA LLAMADA: esta escrita en ' . ($rota['salto1'] ?? '?')
                    . ', dentro de una tabla de datos, y la consume el render() de ' . ($rota['salto2'] ?? '?')
                    . '. Se corrige donde esta escrita, no donde se usa.';
            }
            //`tabla` no es un método: se nombra como lo que es, para no inventar una llamada.
            $comoSeLlama = $familia === 'tabla' ? 'la clave \'view\' de la tabla' : $familia . '()';
            $failures[] = ($rota['archivo'] ?? '?') . ':' . ($rota['linea'] ?? '?')
                . ' — ' . $comoSeLlama . ' con \'' . ($rota['cadena'] ?? '?') . '\' nombra una plantilla que NO EXISTE.'
                . ' Buscada en: ' . ($rota['resuelta'] ?? '?') . '.' . $saltos
                . ' ' . $cuantas . ': directorio «' . ($rota['directorio'] ?? '?') . '» (lo fija '
                . ($rota['directorio_lo_fija'] ?? '?') . '), prefijo «' . ($rota['prefijo'] ?? '') . '»'
                . ($rota['prefijo_lo_pone'] !== null ? ' (lo pone ' . $rota['prefijo_lo_pone'] . ')' : ' (ninguna clase lo pone)')
                . ' y ' . ($familia === 'tabla' ? 'la cadena de la tabla' : 'la cadena del propio ' . $familia . '()')
                . '. Si moviste la vista, la cadena va con ella.';
        }

        $porFamilia = [];
        foreach ((array) ($medido['por_familia'] ?? []) as $familia => $cuantas) {
            //`tabla` no es un método: es dónde está escrita la cadena, así que no lleva paréntesis.
            $porFamilia[] = ($familia === 'tabla' ? 'tabla de datos' : $familia . '()') . ' ' . (int) $cuantas;
        }
        echoTerminal("\e[94mINFO:\e[39m " . $resueltas . ' plantilla(s) nombradas con cadena literal, todas existen'
            . ($porFamilia !== [] ? ' (' . implode(' · ', $porFamilia) . ')' : '')
            . '. El censo declara lo que no mira: bin/censo-plantillas.');

        return $failures;
    }

    /**
     * Ninguna columna del esquema lleva guion bajo si no está declarada en el artefacto.
     *
     * La tabla de convenciones decía «camelCase, ocho excepciones, y la lista no crece», y creció:
     * La novena entró el 2026-09-24 con la revocación de sesiones y nadie lo notó, porque no había
     * nada que lo mirara.
     * Según se cierran los renombrados, sus entradas salen del artefacto y esta puerta se estrecha
     * sola; cuando no quede ninguna, una columna con guion bajo ya no puede volver a entrar.
     *
     * @param string|null $schemaPath Solo para provocarla con un esquema de juguete.
     * @param string|null $artifactPath Idem con otro artefacto.
     * @return string[]
     */
    protected static function checkSchemaColumnNaming(?string $schemaPath = null, ?string $artifactPath = null): array
    {
        $schemaPath ??= basepath('../databases/piecesphp_structure.sql');
        $artifactPath ??= basepath('../files/dev/column-renames.json');

        $schema = @file_get_contents($schemaPath);
        if (!is_string($schema) || $schema === '') {
            return ['no se pudo leer el esquema en ' . $schemaPath . ': sin él esta comprobación no mira nada.'];
        }
        $artifact = json_decode((string) @file_get_contents($artifactPath), true);
        if (!is_array($artifact) || !isset($artifact['entries']) || !is_array($artifact['entries'])) {
            return ['no se pudo leer ' . $artifactPath . ' o no trae «entries»: la lista de excepciones es ese archivo.'];
        }

        $declared = [];
        foreach ($artifact['entries'] as $entry) {
            if (is_array($entry) && isset($entry['column']) && is_string($entry['column'])) {
                $declared[$entry['column']] = true;
            }
        }

        //Las columnas se leen de las definiciones: una línea de CREATE TABLE que empieza por un
        //nombre entre acentos graves. Las claves e índices (KEY, CONSTRAINT) NO son columnas.
        $columns = [];
        $indexes = [];
        $inTable = false;
        foreach (preg_split('/\R/', $schema) ?: [] as $line) {
            $trimmed = trim($line);
            if (preg_match('/^CREATE TABLE/i', $trimmed) === 1) {
                $inTable = true;
                continue;
            }
            if ($inTable && preg_match('/^\)/', $trimmed) === 1) {
                $inTable = false;
                continue;
            }
            //Los nombres de ÍNDICE también van en camelCase. Los `CONSTRAINT` no: los genera MySQL.
            if ($inTable && preg_match('/^(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s+`([^`]+)`/i', $trimmed, $indice) === 1) {
                $indexes[$indice[1]] = true;
                continue;
            }
            if (!$inTable || preg_match('/^(PRIMARY |UNIQUE |KEY |CONSTRAINT |FOREIGN )/i', $trimmed) === 1) {
                continue;
            }
            if (preg_match('/^`([A-Za-z0-9_]+)`/', $trimmed, $match) === 1) {
                $columns[$match[1]] = true;
            }
        }

        if (count($columns) < 50) {
            //Canario de cobertura: con este esquema son más de cien. Si baja de golpe, el recorrido
            //dejó de ver y un cero suyo no significaría nada.
            return ['solo ' . count($columns) . ' columna(s) leídas del esquema y con este árbol son más de cien:'
                . ' el recorrido ha dejado de ver y la comprobación NO vale'];
        }

        $failures = [];
        $indexesWithUnderscore = [];
        foreach (array_keys($indexes) as $index) {
            if (mb_strpos($index, '_') === false) {
                continue;
            }
            $indexesWithUnderscore[] = $index;
            if (!isset($declared[$index])) {
                $failures[] = 'el índice `' . $index . '` lleva guion bajo y NO está declarado en ' . $artifactPath
                    . '. Los nombres de índice van en camelCase como las columnas; los CONSTRAINT no cuentan,'
                    . ' que los genera MySQL.';
            }
        }
        sort($indexesWithUnderscore);

        $withUnderscore = [];
        foreach (array_keys($columns) as $column) {
            if (mb_strpos($column, '_') === false) {
                continue;
            }
            $withUnderscore[] = $column;
            if (!isset($declared[$column])) {
                $failures[] = '`' . $column . '` lleva guion bajo y NO está declarada en ' . $artifactPath
                    . '. Las columnas van en camelCase (.agents/context/12-convenciones.md); si es una excepción'
                    . ' que hay que renombrar más adelante, declárala ahí con su forma nueva.';
            }
        }
        sort($withUnderscore);

        echoTerminal("\e[94mINFO:\e[39m " . count($columns) . ' nombre(s) de columna distintos y ' . count($indexes) . ' índice(s) en el esquema; '
            . count($withUnderscore) . ' nombre(s) y ' . count($indexesWithUnderscore) . ' índice(s) con guion bajo, '
            . count($declared) . ' declarada(s) en el artefacto'
            . (count($withUnderscore) === 0 && count($indexesWithUnderscore) === 0
                ? '. Ninguna lleva guion bajo HOY; las declaradas siguen admitidas por el artefacto.' : '.'));

        return $failures;
    }

    /**
     * Toda capacidad anunciada tiene la ruta o la acción de terminal que la sirve.
     *
     * Nace del 2026-09-26 y de la rama `antigravity`: por dos veces se ofreció en pantalla una función cuyo método o ruta
     * no existía, y nada lo miraba. El artefacto nombra cada capacidad, las rutas y acciones que la sirven y dónde se
     * anuncia; la puerta falla si falta una ruta, una acción o el archivo que la anuncia.
     *
     * Las acciones de terminal se miran como rutas: `TerminalController` registra cada tarea con el prefijo
     * `terminal-`, y `bin/cli` arranca como terminal. Fuera del terminal la puerta no ve las acciones, y lo dice.
     *
     * **Siete vías de prueba**: ruta, acción, clave de configuración (`config`, del universo de
     * `bin/censo-claves-config --universo`, que es el mismo cálculo de la 45), aviso registrado (`alert`), guion de
     * `bin/` versionado y ejecutable (`scripts`), función global (`functions`, ADR 0056) o función de Sass
     * (`sass_functions`, ADR 0067: una clave de `functions: {` del adaptador de `src/gulpfile.js`, por texto). La de funciones prueba
     * EXISTENCIA (`function_exists` tras el arranque), no comportamiento: eso lo prueba la suite de la función. Y desde el 2026-10-05 **cada `## Nuevo` de las secciones de la MAYOR en
     * curso del CHANGELOG lo nombra alguna capacidad** en su `changelog`: se anunciaba `mail-demo` y nadie lo había
     * declarado. Solo obliga a los `## Nuevo`. Es la mayor y no la última sección: una 8.0.1 no deja sin anunciar lo de la 8.0.0.
     *
     * @param string|null $artifactPath Solo para provocarla con otro artefacto.
     * @param string|null $changelogPath Solo para provocarla con otro CHANGELOG.
     * @return string[]
     */
    protected static function checkAnnouncedCapabilities(?string $artifactPath = null, ?string $changelogPath = null): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $artifactPath ??= $root . '/' . self::ANNOUNCED_CAPABILITIES_RELATIVE_PATH;

        $rutas = array_keys(get_routes());
        $esTerminal = TerminalData::getInstance()->isTerminal();

        //Las claves que el código lee: del censo de la 45, tras su canario. Un solo cálculo, no dos que diverjan.
        $claves = self::configKeysUniverse($root);
        if ($claves === null) {
            return ['bin/censo-claves-config --universo no dio su lista de claves: las capacidades por clave no se pudieron comprobar'];
        }

        //Canario de dos caras por cada vía: lo que existe pasa y lo inventado falla, con el mismo validador.
        $sembrado = [
            'zz-canario-existe' => ['routes' => ['users-form-login'], 'actions' => [], 'config' => ['upload_dir'], 'alert' => ['invalid-route-pattern'], 'scripts' => ['bin/cli'], 'functions' => ['basepath'], 'sass_functions' => ['zz-canario-sass'], 'announced' => []],
            'zz-canario-falta' => ['routes' => ['zz-ruta-que-no-existe'], 'actions' => [], 'announced' => []],
            'zz-canario-clave' => ['config' => ['zz_clave_inventada'], 'announced' => []],
            'zz-canario-aviso' => ['alert' => ['zz-aviso-inventado'], 'announced' => []],
            'zz-canario-guion' => ['scripts' => ['bin/zz-guion-inventado'], 'announced' => []],
            'zz-canario-funcion' => ['functions' => ['zz_funcion_inventada'], 'announced' => []],
            'zz-canario-sass' => ['sass_functions' => ['zz-funcion-sass-inventada'], 'announced' => []],
        ];
        //La de Sass, contra un gulpfile sembrado: el canario no depende de lo que declare el real.
        $canario = self::validateAnnouncedCapabilities($sembrado, $rutas, $root, $claves, "functions: { 'zz-canario-sass(\$x)': f }");
        if (count($canario) !== 6 || !str_contains($canario[0], 'zz-ruta-que-no-existe')
            || !str_contains($canario[1], 'zz_clave_inventada') || !str_contains($canario[2], 'zz-aviso-inventado')
            || !str_contains($canario[3], 'zz-guion-inventado') || !str_contains($canario[4], 'zz_funcion_inventada')
            || !str_contains($canario[5], 'zz-funcion-sass-inventada')) {
            return ['canario muerto: el validador no distingue lo que existe de lo inventado (ruta, clave, aviso, guion, función o función de Sass); la comprobación no miró nada'];
        }
        if (!$esTerminal) {
            return ['fuera del terminal las acciones de terminal no están registradas: esta comprobación solo vale desde bin/cli'];
        }

        $registro = json_decode((string) @file_get_contents($artifactPath), true);
        $capacidades = is_array($registro) && is_array($registro['capabilities'] ?? null) ? $registro['capabilities'] : null;
        if ($capacidades === null || count($capacidades) === 0) {
            return ['no se pudo leer ' . self::ANNOUNCED_CAPABILITIES_RELATIVE_PATH . ' o no declara ninguna capacidad: la comprobación no miró nada'];
        }

        $failures = self::validateAnnouncedCapabilities($capacidades, $rutas, $root, $claves);
        $apagadas = self::announcedRoutesOff($capacidades, $rutas);
        if ($apagadas !== []) {
            echoTerminal("\e[94mINFO:\e[39m capacidades: " . array_sum($apagadas) . ' ruta(s) anunciada(s) no aplica(n), módulo apagado: ' . implode(', ', array_map(
                static fn (string $modulo, int $n): string => "{$modulo} ({$n})",
                array_keys($apagadas),
                $apagadas
            )) . '.');
        }

        //El CHANGELOG: cada «## Nuevo» de la mayor en curso, cubierto; cada `changelog`, un encabezado que existe.
        $changelogPath ??= $root . '/CHANGELOG.md';
        $encabezados = self::currentChangelogHeadings((string) @file_get_contents($changelogPath));
        if ($encabezados['todos'] === []) {
            $failures[] = 'no se pudieron leer los encabezados de la mayor en curso de ' . basename($changelogPath) . ': la comprobación del CHANGELOG no miró nada';
        }
        $secciones = implode(', ', $encabezados['secciones']);
        $nombrados = [];
        foreach ($capacidades as $nombre => $capacidad) {
            $texto = is_array($capacidad) && is_string($capacidad['changelog'] ?? null) ? $capacidad['changelog'] : null;
            if ($texto === null) {
                continue;
            }
            $nombrados[$texto] = true;
            if ($encabezados['todos'] !== [] && !in_array($texto, $encabezados['todos'], true)) {
                $failures[] = "{$nombre}: su `changelog` nombra «{$texto}», que no es un encabezado de ninguna sección del CHANGELOG (¿se renombró?)";
            }
        }
        foreach ($encabezados['nuevo'] as $nuevo) {
            if (!isset($nombrados[$nuevo])) {
                $failures[] = "el CHANGELOG anuncia «## {$nuevo}» y ninguna capacidad de " . self::ANNOUNCED_CAPABILITIES_RELATIVE_PATH . ' lo nombra en su `changelog`: declárala con su ruta, acción, clave, aviso, guion, función o función de Sass';
            }
        }

        if (count($failures) === 0) {
            $n = ['routes' => 0, 'actions' => 0, 'config' => 0, 'alert' => 0, 'scripts' => 0, 'functions' => 0, 'sass_functions' => 0];
            foreach ($capacidades as $capacidad) {
                foreach (array_keys($n) as $via) {
                    $n[$via] += count((array) ($capacidad[$via] ?? []));
                }
            }
            echoTerminal("\e[94mINFO:\e[39m capacidades anunciadas: " . count($capacidades) . " en " . self::ANNOUNCED_CAPABILITIES_RELATIVE_PATH
                . "; {$n['routes']} ruta(s), {$n['actions']} acción(es) de terminal, {$n['config']} clave(s) de configuración, {$n['alert']} aviso(s), {$n['scripts']} guion(es), {$n['functions']} función(es) y {$n['sass_functions']} función(es) de Sass,"
                . ' todos existen, y sus anuncios también. ' . count($encabezados['nuevo']) . " «## Nuevo» de las secciones {$secciones} del CHANGELOG, todos con capacidad."
                . ' Solo obliga a los «## Nuevo»: lo anunciado dentro de otros encabezados no está obligado.');
        }
        return $failures;
    }

    /**
     * Las claves de configuración que el código lee, del censo de la 45, o null si no se pudieron leer.
     *
     * @param string $root
     * @return string[]|null
     */
    protected static function configKeysUniverse(string $root): ?array
    {
        $censo = $root . '/bin/censo-claves-config';
        if (!is_file($censo)) {
            return null;
        }
        $salida = [];
        $codigo = 0;
        //RETORNO-IGNORADO: devuelve la última línea; lo que se mira es $salida entera y $codigo.
        exec(escapeshellarg($censo) . ' --universo 2>&1', $salida, $codigo);
        foreach ($codigo === 0 ? $salida : [] as $linea) {
            if (str_starts_with($linea, 'UNIVERSO-JSON ')) {
                $lista = json_decode(substr($linea, strlen('UNIVERSO-JSON ')), true);
                return is_array($lista) ? array_values(array_map('strval', $lista)) : null;
            }
        }
        return null;
    }

    /**
     * `todos`: los encabezados `##` de TODAS las secciones `# X.Y.Z` del CHANGELOG, porque abrir una mayor no borra lo anunciado en la anterior.
     * `nuevo` y `secciones`: solo los de la MAYOR en curso, la del primer `# X.Y.Z`. Sin el `## ` delante.
     *
     * @param string $texto
     * @return array{todos:string[],nuevo:string[],secciones:string[]}
     */
    protected static function currentChangelogHeadings(string $texto): array
    {
        $todos = [];
        $nuevo = [];
        $secciones = [];
        $mayor = null;
        $enCurso = false;
        foreach (preg_split('/\R/', $texto) ?: [] as $linea) {
            if (preg_match('/^# (\d+)\.(\d+)\.(\d+)/', $linea, $version) === 1) {
                $mayor ??= $version[1];
                $enCurso = $version[1] === $mayor;
                if ($enCurso) {
                    $secciones[] = $version[1] . '.' . $version[2] . '.' . $version[3];
                }
                continue;
            }
            if ($mayor === null) {
                continue;
            }
            if (preg_match('/^## (.+?)\s*$/u', $linea, $m) === 1) {
                $todos[] = $m[1];
                if ($enCurso && str_starts_with($m[1], 'Nuevo')) {
                    $nuevo[] = $m[1];
                }
            }
        }
        return ['todos' => $todos, 'nuevo' => $nuevo, 'secciones' => $secciones];
    }

    /**
     * Nada del árbol nombra una ruta, una carpeta, una plantilla o una clase que la campaña borró o movió.
     *
     * Nace del 2026-10-01: `gulp init-project` cayó en la máquina del PO porque el gulpfile seguía nombrando una carpeta
     * movida. `bin/censo-borrados` hace el censo entero, que tarda unos segundos (GX), y deja en su artefacto qué buscar de cada ruta;
     * esta puerta lo busca otra vez en segundos. La cota solo baja, y lo que nombra una ruta vieja a propósito va declarado
     * en el artefacto con su motivo. No ve lo que el censo no ve: la documentación, ni una clase por su nombre corto.
     *
     * @param string|null $artifactPath Solo para provocarla con otro artefacto.
     * @return string[]
     */
    protected static function checkCampaignRemnants(?string $artifactPath = null): array
    {
        $start = microtime(true);
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $artifactPath ??= $root . '/' . self::CAMPAIGN_REMOVALS_RELATIVE_PATH;

        //Canario de dos caras: la ruta vieja se ve, y la misma ruta con un carácter más detrás no.
        $canario = self::findCampaignRemnants([['forma' => 'ruta', 'busca' => 'src/zz-canario/borrado.php']], [
            'zz/nombra.php' => "<?php\n\$x = 'src/zz-canario/borrado.php';\n",
            'zz/otra.php' => "<?php\n\$x = 'src/zz-canario/borrado.php5';\n",
        ]);
        if ($canario !== ['zz/nombra.php:2 — ruta «src/zz-canario/borrado.php»']) {
            return ['canario muerto: el buscador no distingue una ruta vieja de otra más larga; la comprobación no miró nada'];
        }

        $registro = json_decode((string) @file_get_contents($artifactPath), true);
        $filas = is_array($registro) && is_array($registro['filas'] ?? null) ? $registro['filas'] : null;
        if ($filas === null || count($filas) === 0) {
            return ['no se pudo leer ' . self::CAMPAIGN_REMOVALS_RELATIVE_PATH . ' o no tiene filas: la comprobación no miró nada'];
        }
        $aProposito = is_array($registro['a_proposito'] ?? null) ? $registro['a_proposito'] : [];
        $buscas = [];
        foreach ($filas as $fila) {
            foreach ((array) ($fila['buscas'] ?? []) as $busca) {
                if (is_array($busca) && is_string($busca['busca'] ?? null) && is_string($busca['forma'] ?? null)) {
                    $buscas[] = $busca;
                }
            }
        }
        if (count($buscas) === 0) {
            return [self::CAMPAIGN_REMOVALS_RELATIVE_PATH . ' no dice qué buscar (`buscas`): regenéralo con bin/censo-borrados'];
        }

        $output = [];
        $status = 0;
        //`core.quotePath=false`: sin él git entrecomilla los nombres con acentos y el archivo se pierde en silencio.
        //RETORNO-IGNORADO: el resultado de git llega en $status, que se mira justo debajo.
        exec('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files 2>/dev/null', $output, $status);
        if ($status !== 0) {
            return ['git ls-files falló: la comprobación no miró nada'];
        }
        $textos = [];
        foreach ($output as $relative) {
            //El mismo ámbito que bin/censo-borrados: sin documentación, sin vendor y sin el propio censo.
            if (str_ends_with($relative, '.md') || preg_match('#^(\.agents/|source-docs/|src/vendor/)#', $relative) === 1
                || in_array($relative, [self::CAMPAIGN_REMOVALS_RELATIVE_PATH, 'bin/censo-borrados', 'CHANGELOG.md'], true)
                || (preg_match('#^(src/|bin/|files/dev/|databases/)#', $relative) !== 1 && str_contains($relative, '/'))
                || !is_file($root . '/' . $relative)) {
                continue;
            }
            $texto = (string) @file_get_contents($root . '/' . $relative);
            if ($relative === self::PHPSTAN_BASELINE_RELATIVE_PATH && str_contains($texto, '================[RESUMEN]')) {
                //Su nota de medición es historia y nombra rutas viejas a propósito: cuenta solo el resumen, con sus números de línea.
                [$nota, $resumen] = explode('================[RESUMEN]', $texto, 2);
                $texto = str_repeat("\n", substr_count($nota, "\n")) . '================[RESUMEN]' . $resumen;
            }
            $textos[$relative] = $texto;
        }

        //EL CENSO RANCIO, en segundos: el entero corre en bin/verify tras phpstan, pero lo que se queda
        //atrás cada día —un archivo añadido o quitado— se ve contando su universo contra el de hoy.
        $rancio = self::campaignCensusStaleness($registro, array_keys($textos), $root);

        $reales = [];
        $declarados = 0;
        foreach (self::findCampaignRemnants($buscas, $textos) as $resto) {
            $archivo = explode(':', $resto, 2)[0];
            $aguja = preg_match('/«(.*)»$/u', $resto, $m) === 1 ? $m[1] : '';
            //Por archivo Y por texto: otra ruta vieja en un archivo declarado sigue siendo un resto.
            if (in_array($aguja, (array) ($aProposito[$archivo]['busca'] ?? []), true)) {
                $declarados++;
            } else {
                $reales[] = $resto;
            }
        }

        $failures = $rancio;
        if (count($reales) > self::CAMPAIGN_REMNANTS_DECLARED) {
            foreach ($reales as $resto) {
                $failures[] = $resto . ': nombra una ruta que la campaña borró o movió. Cámbiala por la de hoy (files/dev/campaign-removals.json dice cuál)'
                    . ' o, si es a propósito, decláralo con su motivo en bin/censo-borrados.';
            }
        }
        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m restos de la campaña: " . count($buscas) . ' texto(s) de ' . count($filas) . ' ruta(s) borradas o movidas, buscados en '
                . count($textos) . ' archivo(s) en ' . number_format(microtime(true) - $start, 1) . ' s: ' . count($reales) . ' resto(s) real(es), igual que la cota; '
                . $declarados . ' a propósito, declarados con su motivo. No mira la documentación ni una clase por su nombre corto.');
            echoTerminal("\e[94mINFO:\e[39m censo de borrados: al día con este árbol (" . count($textos) . ' archivo(s), los mismos que conoce su artefacto).'
                . ' Lo que NO ve: una fila nueva de borrado o movido, que da el censo entero: bin/censo-borrados, dentro de bin/artefactos --check en bin/verify.');
        }
        return $failures;
    }

    /**
     * Si el artefacto del censo de borrados se quedó atrás: su universo contra el de hoy. Si difieren, nombra los
     * archivos añadidos o quitados desde el commit del artefacto, del mismo ámbito, para que se vea qué lo dejó rancio.
     *
     * @param array<mixed> $registro El artefacto ya leído.
     * @param string[] $universo Los archivos que la comprobación recorre hoy.
     * @param string $root
     * @return string[]
     */
    protected static function campaignCensusStaleness(array $registro, array $universo, string $root): array
    {
        $conocidos = is_int($registro['archivos_en_el_censo'] ?? null) ? $registro['archivos_en_el_censo'] : null;
        if ($conocidos === null) {
            return [self::CAMPAIGN_REMOVALS_RELATIVE_PATH . ' no dice cuántos archivos censó (`archivos_en_el_censo`): regenéralo con bin/censo-borrados'];
        }
        $huella = is_string($registro['huella_del_universo'] ?? null) ? $registro['huella_del_universo'] : null;
        if ($huella === null) {
            return [self::CAMPAIGN_REMOVALS_RELATIVE_PATH . ' no dice la huella de su universo (`huella_del_universo`): regenéralo con bin/censo-borrados'];
        }
        //La cuenta sola no basta: añadir un archivo y quitar otro la deja igual. La huella es de la lista ordenada.
        $ordenado = $universo;
        sort($ordenado, \SORT_STRING);
        if ($conocidos === count($universo) && hash_equals($huella, sha1(implode("\n", $ordenado)))) {
            return [];
        }
        $cambiados = [];
        $commit = is_string($registro['commit'] ?? null) ? $registro['commit'] : '';
        if (preg_match('/^[0-9a-f]{7,40}$/', $commit) === 1) {
            $salida = [];
            $codigo = 0;
            //RETORNO-IGNORADO: el resultado de git llega en $codigo; si falla, se dice la cifra sin los nombres.
            exec('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false diff --name-status --diff-filter=AD ' . escapeshellarg($commit) . ' 2>/dev/null', $salida, $codigo);
            $enUniverso = array_flip($universo);
            foreach ($codigo === 0 ? $salida : [] as $linea) {
                [$estado, $ruta] = array_pad(explode("\t", $linea, 2), 2, '');
                if (($estado === 'A' && isset($enUniverso[$ruta])) || ($estado === 'D' && preg_match('#^(src/(?!vendor/)|bin/|files/dev/|databases/)#', $ruta) === 1 && !str_ends_with($ruta, '.md'))) {
                    $cambiados[] = ($estado === 'A' ? 'nuevo ' : 'quitado ') . $ruta;
                }
            }
        }
        return ['el censo de borrados está RANCIO: su artefacto conoce ' . $conocidos . ' archivo(s) y hoy hay ' . count($universo)
            . ($conocidos === count($universo) ? ', los mismos en número pero no los mismos archivos' : '')
            . ($cambiados !== [] ? ' (' . implode(', ', $cambiados) . ')' : '') . '. Regenéralo con bin/censo-borrados y commitéalo.'];
    }

    /**
     * Ninguna ruta declara un alias: el mecanismo se retiró en el bloque CX (P92).
     *
     * El sexto argumento de `Route` sigue existiendo —son 221 declaraciones posicionales— pero no
     * hace nada, así que declararlo ahora es escribir código que nadie honra. Cota 0.
     *
     * @return string[]
     */
    protected static function checkNoRouteAlias(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));

        //CANARIO de dos caras: la forma que se busca tiene que verse, y la inerte no.
        if (self::routeAliasProblem('        $this->alias = null;') !== null
            || self::routeAliasProblem("        \$this->alias = \$alias;") === null) {
            return ['el canario de la comprobación de alias no distingue un alias declarado de `null`: no se miró nada'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: el resultado de la orden se mira en `$status`, no en lo que devuelve exec().
        exec('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -- ' . escapeshellarg('src/app') . ' 2>/dev/null', $output, $status);
        if ($status !== 0) {
            return ['no se pudo listar src/app con git: la comprobación de alias no miró nada'];
        }

        $failures = [];
        $revisados = 0;
        foreach ($output as $relative) {
            if (!str_ends_with($relative, '.php')) {
                continue;
            }
            $contents = (string) @file_get_contents($root . '/' . $relative);
            if ($contents === '') {
                continue;
            }
            if (!str_contains($contents, 'alias')) {
                continue;
            }
            //Este archivo queda fuera: lleva las formas del canario como texto, y se detectaría a sí mismo.
            if (str_ends_with($relative, 'Terminal/Tasks/VerifyIntegrityTask.php')) {
                continue;
            }
            $revisados++;
            foreach (explode("\n", $contents) as $numero => $linea) {
                $problema = self::routeAliasProblem($linea);
                if ($problema !== null) {
                    $failures[] = "{$relative}:" . ($numero + 1) . " — {$problema}";
                }
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m alias de ruta: 0 declarados en {$revisados} archivo(s) que nombran «alias»."
                . ' El mecanismo se retiró en el bloque CX; el sexto argumento de Route queda ignorado.');
        }

        return $failures;
    }

    /**
     * 47. La distribución pública lleva lo decidido y nada de la campaña (ADR 0049 §7, ADR 0050).
     *
     * Cinco partes. Cuatro miran el PLAN: que `bin/distribution-exclude.txt` no nombre nada del universo de
     * `.agents/capas.json` (dos autoridades sobre una ruta es la trampa del §2), que `capas.py` pase, que cada ruta de
     * los dos mapas de «no aplica» exista aquí y que cada valor de fábrica de `bin/distribution-values.txt` case una vez en
     * el árbol (la 4 y la 5, que corren antes de la 3 porque la 3 puede salir pronto). **La 3
     * mira el RESULTADO, y es la que vale**: genera la distribución de HEAD (`bin/make-distribution --desde-arbol`), lo
     * que se va a etiquetar y no la última etiqueta, en un temporal propio; la recorre, valida su src/composer.json contra
     * su composer.lock (`composer validate`, sin red) y lo borra al terminar, también si falla.
     *
     * @return string[]
     */
    protected static function checkDistribution(): array
    {
        $failures = [];
        $root = Distribution::root();

        //──── 1. Las dos autoridades no se solapan ─────────────────────────────────────
        $manifest = json_decode((string) @file_get_contents($root . '/.agents/capas.json'), true);
        $exclude = @file($root . '/bin/distribution-exclude.txt', \FILE_IGNORE_NEW_LINES);
        if (!is_array($manifest) || !is_array($manifest['universo'] ?? null) || !is_array($exclude)) {
            return ['no se pudo leer .agents/capas.json o bin/distribution-exclude.txt: la distribución NO se comprobó.'];
        }
        $universe = array_map('strval', $manifest['universo']);
        $patterns = 0;
        foreach ($exclude as $line) {
            $line = trim((string) $line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $patterns++;
            $bareLine = rtrim($line, '/');
            foreach ($universe as $entry) {
                $bareEntry = rtrim($entry, '/');
                if ($bareLine === $bareEntry || str_starts_with($bareLine, $bareEntry . '/') || str_starts_with($bareEntry, $bareLine . '/') || fnmatch($line, $bareEntry)) {
                    $failures[] = "bin/distribution-exclude.txt nombra «{$line}», del universo de .agents/capas.json («{$entry}»):"
                        . ' dos autoridades sobre la misma ruta (ADR 0049 §2). Lo del andamiaje lo decide capas.json.';
                }
            }
        }

        //──── 2. Nada del universo se queda sin capa ───────────────────────────────────
        $capas = [];
        $capasStatus = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
        exec('cd ' . escapeshellarg($root) . ' && python3 -B .agents/scripts/capas.py 2>&1', $capas, $capasStatus);
        if ($capasStatus !== 0) {
            $failures[] = '.agents/scripts/capas.py falla (salida ' . $capasStatus . '): ' . implode(' | ', array_slice($capas, 0, 4));
        }

        //──── 4. Los dos mapas de «no aplica» nombran lo que existe aquí ───────────────
        $maps = [
            'VerifyIntegrityTask::DISTRIBUTION_REQUIREMENTS' => self::DISTRIBUTION_REQUIREMENTS,
            'GatesTask::SUITE_DISTRIBUTION_REQUIREMENTS' => GatesTask::SUITE_DISTRIBUTION_REQUIREMENTS,
        ];
        $mapPaths = 0;
        foreach ($maps as $mapName => $map) {
            foreach ($map as $key => $paths) {
                foreach (Distribution::missing($paths, $root) as $relative) {
                    $failures[] = "{$mapName}[{$key}] nombra {$relative}, que no existe aquí: el mapa quedó rancio, y en el clon esa"
                        . ' comprobación fallaría en vez de decir «no aplica».';
                }
                $mapPaths += count($paths);
            }
        }

        //──── 5. Los valores de fábrica casan con el árbol ─────────────────────────────
        $values = self::distributionValues($root);
        $failures = array_merge($failures, $values['failures']);

        //──── 3. La distribución generada cumple lo decidido ───────────────────────────
        //HEAD, no la última etiqueta: la lista de exclusión se lee del árbol, y comparar una etiqueta vieja mezclaba dos versiones.
        $commit = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse HEAD 2>/dev/null'));
        if (preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
            $failures[] = 'no se pudo leer el commit de HEAD: la distribución NO se generó.';
            return $failures;
        }
        $dest = rtrim(sys_get_temp_dir(), '/') . '/piecesphp-integridad-47-' . getmypid();
        $started = microtime(true);
        try {
            self::removeTree($dest);
            $generation = [];
            $generationStatus = 0;
            //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
            exec(escapeshellarg($root . '/bin/make-distribution') . ' --desde-arbol ' . escapeshellarg($dest) . ' 2>&1', $generation, $generationStatus);
            $byAuthority = array_values(array_filter($generation, fn (string $l): bool => str_starts_with($l, 'Borrados por autoridad:')));
            if ($generationStatus !== 0) {
                $reason = array_values(array_filter($generation, fn (string $l): bool => str_starts_with($l, 'ERROR:')))[0] ?? (string) end($generation);
                $failures[] = 'bin/make-distribution --desde-arbol falló (salida ' . $generationStatus . '): ' . $reason;
            } else {
                $failures = array_merge($failures, self::distributionProblems($root, $commit, $dest, $manifest, $byAuthority[0] ?? 'sin línea de borrados', $started));
                $failures = array_merge($failures, self::distributionComposerProblems($dest));
                $failures = array_merge($failures, self::distributionFactoryProblems($dest, $values['entries']));
            }
        } finally {
            self::removeTree($dest);
            if (file_exists($dest)) {
                $failures[] = "no se pudo borrar el temporal {$dest}: bórralo a mano.";
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m distribución: {$patterns} patrón(es) en bin/distribution-exclude.txt, ninguno del universo de capas; "
                . trim((string) ($capas[0] ?? '')) . "; {$mapPaths} ruta(s) en los dos mapas de «no aplica», todas existen aquí.");
        }
        return $failures;
    }

    /**
     * Lo que la distribución generada en `$dest` lleva y no debería, o le falta.
     *
     * @param string $root
     * @param string $commit El commit de HEAD del que se generó.
     * @param string $dest
     * @param array<mixed> $currentManifest
     * @param string $byAuthority La línea de `make-distribution` con lo borrado por cada autoridad.
     * @param float $started
     * @return string[]
     */
    protected static function distributionProblems(string $root, string $commit, string $dest, array $currentManifest, string $byAuthority, float $started): array
    {
        $failures = [];
        $tag = 'HEAD (' . substr($commit, 0, 8) . ')';
        //Con -z: sin él git entrecomilla las rutas con tildes, y nueve archivos de la capa C no se veían.
        $listed = self::nulSeparated('git -C ' . escapeshellarg($dest) . ' ls-files -z');
        $files = array_flip($listed);
        $tagFiles = self::nulSeparated('git -C ' . escapeshellarg($root) . ' ls-tree -r -z --name-only ' . escapeshellarg($commit));
        $tagManifestRaw = [];
        //RETORNO-IGNORADO: `exec()` devuelve la última línea; aquí se lee la salida entera, y sin ella el json_decode falla.
        exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg($commit . ':.agents/capas.json') . ' 2>/dev/null', $tagManifestRaw);
        $manifest = json_decode(implode("\n", $tagManifestRaw), true);
        if (count($listed) === 0 || count($tagFiles) === 0 || !is_array($manifest) || !is_array($manifest['capas'] ?? null)) {
            return ["la distribución de {$tag} no se pudo recorrer: la comprobación no miró nada."];
        }

        //La capa de cada archivo del universo, calculada aquí y no leída del guion que la borró.
        $universe = array_map('strval', (array) ($manifest['universo'] ?? $currentManifest['universo']));
        $layers = ['A' => [], 'B' => [], 'C' => []];
        foreach ($tagFiles as $file) {
            $inUniverse = false;
            foreach ($universe as $entry) {
                $inUniverse = $inUniverse || $file === $entry || (str_ends_with($entry, '/') && str_starts_with($file, $entry));
            }
            if (!$inUniverse) {
                continue;
            }
            foreach ($manifest['capas'] as $layer => $definition) {
                foreach ((array) ($definition['patrones'] ?? []) as $pattern) {
                    if (isset($layers[$layer]) && fnmatch((string) $pattern, $file)) {
                        $layers[$layer][$file] = true;
                        continue 3;
                    }
                }
            }
        }
        $travelledC = array_keys(array_intersect_key($layers['C'], $files));
        if (count($layers['C']) === 0) {
            $failures[] = "{$tag} no tiene ningún archivo de la capa C: el canario no puede decir si se borra.";
        }
        foreach (array_slice($travelledC, 0, 8) as $file) {
            $failures[] = "viaja un archivo de la capa C, que se queda (ADR 0049 §3): {$file}";
        }
        if (count($travelledC) > 8) {
            $failures[] = '… y ' . (count($travelledC) - 8) . ' más de la capa C.';
        }
        foreach (['A', 'B'] as $layer) {
            if (count(array_intersect_key($layers[$layer], $files)) === 0) {
                $failures[] = "no viaja ningún archivo de la capa {$layer}, que viaja (ADR 0049 §3).";
            }
        }
        foreach (['AGENTS.md', 'CLAUDE.md'] as $entry) {
            if (!isset($files[$entry])) {
                $failures[] = "falta {$entry}: es el punto de entrada de las capas que viajan (ADR 0049 §3).";
            }
        }

        $secureKeys = array_values(array_filter($listed, fn (string $f): bool => str_starts_with($f, self::SECURE_KEYS_DIR)));
        sort($secureKeys);
        $expected = self::SECURE_KEYS_VERSIONED;
        sort($expected);
        if ($secureKeys !== $expected) {
            $failures[] = self::SECURE_KEYS_DIR . ' tiene que llevar exactamente ' . implode(', ', $expected) . ' (ADR 0050), y lleva: '
                . (count($secureKeys) > 0 ? implode(', ', $secureKeys) : 'nada') . '. Algo de más puede ser una clave versionada por error.';
        }

        $extensions = array_values(array_filter($listed, fn (string $f): bool => str_starts_with($f, 'src/' . self::PHPSTAN_EXTENSIONS_DIR)));
        if (count($extensions) > 0) {
            $failures[] = 'viajan ' . count($extensions) . ' extensión(es) de PHPStan de src/' . self::PHPSTAN_EXTENSIONS_DIR
                . ', que dependen de bin/tools/vendor y se quedan: ' . implode(', ', array_slice($extensions, 0, 3));
        }

        $analysis = array_values(array_filter($listed, fn (string $f): bool => str_starts_with($f, 'PHPStanResult')));
        if (count($analysis) > 0) {
            $failures[] = 'viajan artefactos de PHPStan, que se quedan (ADR 0049 §5): ' . implode(', ', $analysis);
        }

        $bin = array_values(array_filter($listed, fn (string $f): bool => str_starts_with($f, 'bin/')));
        sort($bin);
        $binExpected = self::BIN_TRAVELS;
        sort($binExpected);
        foreach (array_diff($bin, $binExpected) as $file) {
            $failures[] = "viaja {$file}, que no es de los " . count($binExpected) . ' de bin/ que viajan (ADR 0049 §6). Si viaja, va en BIN_TRAVELS; si no, en bin/distribution-exclude.txt.';
        }
        foreach (array_diff($binExpected, $bin) as $file) {
            $failures[] = "no viaja {$file}, que es de los de bin/ que viajan (ADR 0049 §6).";
        }

        //El README del público (pendientes.md 375): idéntico al README.distribucion.md de la etiqueta, y ni él ni la lista
        //de commits de git blame viajan. Una etiqueta anterior que no lo trae deja el README.md del desarrollo, y se dice.
        $readmePublico = shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg($commit . ':README.distribucion.md') . ' 2>/dev/null');
        if (is_string($readmePublico) && $readmePublico !== '') {
            $readme = 'README.md es el del público';
            if ((string) @file_get_contents($dest . '/README.md') !== $readmePublico) {
                $failures[] = "el README.md de la distribución no es el README.distribucion.md de {$tag}: viajaría el del repositorio de desarrollo.";
            }
        } else {
            $readme = "AVISO: {$tag} no trae README.distribucion.md, así que README.md es el del desarrollo";
        }
        foreach (['README.distribucion.md', '.git-blame-ignore-revs'] as $quedan) {
            if (isset($files[$quedan])) {
                $failures[] = "viaja {$quedan}, que se queda (pendientes.md 375).";
            }
        }

        $mark = (string) @file_get_contents($dest . '/' . Distribution::MARK_FILE);
        //Desde HEAD, make-distribution marca «sin etiqueta» y el commit; la etiqueta la pone el PO al publicar.
        if (!isset($files[Distribution::MARK_FILE]) || mb_strpos($mark, "etiqueta: sin etiqueta\ncommit: {$commit}\n") !== 0) {
            $failures[] = 'la distribución no lleva su marca ' . Distribution::MARK_FILE . " con «etiqueta: sin etiqueta» y el commit {$commit}: un clon no sabría que lo es.";
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m distribución de {$tag} generada y recorrida en " . number_format(microtime(true) - $started, 1) . ' s: '
                . count($listed) . ' archivo(s); capa C 0 de ' . count($layers['C']) . ', A ' . count(array_intersect_key($layers['A'], $files))
                . ', B ' . count(array_intersect_key($layers['B'], $files)) . '; ' . count($secureKeys) . ' en ' . self::SECURE_KEYS_DIR
                . ', 0 de PHPStan, 0 extensiones de PHPStan, ' . count($bin) . ' de bin/; con su marca; ' . $readme . '. ' . $byAuthority . '.');
        }
        return $failures;
    }

    /**
     * Las entradas de `bin/distribution-values.txt` del árbol y sus fallos: mal formada, o cuya línea de origen no está
     * exactamente una vez en su archivo. Sin entradas es un fallo: hoy hay una decidida (P551).
     *
     * @param string $root
     * @return array{entries:list<array{file:string,from:string,to:string}>,failures:string[]}
     */
    protected static function distributionValues(string $root): array
    {
        $list = Distribution::VALUES_FILE;
        $content = @file_get_contents($root . '/' . $list);
        if (!is_string($content)) {
            return ['entries' => [], 'failures' => ["no se pudo leer {$list}: los valores de fábrica de la distribución NO se comprobaron."]];
        }
        ['entries' => $entries, 'error' => $error] = Distribution::parseValues($content);
        $failures = $error !== null ? ["{$list}: {$error}."] : [];
        foreach ($entries as $entry) {
            $matches = self::exactLineCountIn($root . '/' . $entry['file'], $entry['from']);
            if ($matches !== 1) {
                $failures[] = "{$list}: «{$entry['from']}» aparece {$matches} veces en {$entry['file']} y tiene que aparecer 1. Está muerta: corrige la lista"
                    . ' o la línea; así, bin/make-distribution no genera nada.';
            }
        }
        return ['entries' => $entries, 'failures' => $failures];
    }

    /**
     * Cuántas líneas de un archivo son exactamente `$line`, con cualquier final de línea. Sin archivo, 0.
     *
     * @param string $file
     * @param string $line
     * @return int
     */
    protected static function exactLineCountIn(string $file, string $line): int
    {
        return is_file($file) ? Distribution::exactLineCount((string) file_get_contents($file), $line) : 0;
    }

    /**
     * Lo que falla en los valores de fábrica de la distribución generada: las constantes de DISTRIBUTION_FACTORY_CONSTANTS,
     * cada entrada de la lista aplicada, y la sintaxis de los PHP que cambió, con el php del proyecto.
     *
     * @param string $dest
     * @param list<array{file:string,from:string,to:string}> $entries
     * @return string[]
     */
    protected static function distributionFactoryProblems(string $dest, array $entries): array
    {
        $failures = [];
        $constantsFile = 'src/app/config/constants.php';
        //Sin comentarios: una definición comentada no cuenta.
        $code = is_file($dest . '/' . $constantsFile) ? php_strip_whitespace($dest . '/' . $constantsFile) : '';
        $values = [];
        foreach (self::DISTRIBUTION_FACTORY_CONSTANTS as $constant => $expected) {
            $found = [];
            $count = preg_match_all('/\bdefine\(\s*[\'"]' . preg_quote($constant, '/') . '[\'"]\s*,\s*([^)]*?)\s*\)/', $code, $found);
            if ($count !== 1 || $found[1] !== [$expected]) {
                $failures[] = "la distribución tiene que llevar {$constant} en {$expected} (P551) y lleva: " . (implode(', ', $found[1]) ?: 'ninguna definición')
                    . '. Lo cambia ' . Distribution::VALUES_FILE . ', que se lee del commit: tiene que estar commiteada.';
            }
            $values[] = "{$constant} en {$expected}";
        }
        foreach ($entries as $entry) {
            if (self::exactLineCountIn($dest . '/' . $entry['file'], $entry['to']) !== 1 || self::exactLineCountIn($dest . '/' . $entry['file'], $entry['from']) !== 0) {
                $failures[] = "la distribución no lleva «{$entry['to']}» en {$entry['file']}: el valor de fábrica no se aplicó.";
            }
        }
        $php = trim((string) shell_exec('command -v php8.5 2>/dev/null')) ?: PHP_BINARY;
        $changed = array_unique([$constantsFile, ...array_column($entries, 'file')]);
        foreach ($changed as $file) {
            if (!str_ends_with($file, '.php')) {
                continue;
            }
            $output = [];
            $status = 0;
            //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
            exec(escapeshellarg($php) . ' -l ' . escapeshellarg($dest . '/' . $file) . ' 2>&1', $output, $status);
            if ($status !== 0) {
                $failures[] = "{$file} de la distribución no pasa php -l: " . trim(implode(' ', $output));
            }
        }
        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m distribución: " . count($entries) . ' valor(es) de fábrica aplicado(s); ' . implode(', ', $values) . '; ' . count($changed) . ' archivo(s) pasan php -l.');
        }
        return $failures;
    }

    /**
     * La salida de una orden con `-z`, partida por NUL.
     *
     * @param string $command
     * @return string[]
     */
    protected static function nulSeparated(string $command): array
    {
        $output = shell_exec($command . ' 2>/dev/null');
        return is_string($output) ? array_values(array_filter(explode("\0", $output), fn (string $f): bool => $f !== '')) : [];
    }

    /**
     * Si el src/composer.json de la distribución casa con su composer.lock: `composer validate --no-check-publish`, sin red,
     * con el php del proyecto. Sale con 0 si es válido (los avisos, como la licencia que falta, no cuentan) y con otro código
     * si hay errores o el lock no está al día, que es lo que se le diría a quien clona. Sin composer, lo dice y no falla.
     *
     * @param string $dest
     * @return string[]
     */
    protected static function distributionComposerProblems(string $dest): array
    {
        $composer = trim((string) shell_exec('command -v composer 2>/dev/null'));
        $php = trim((string) shell_exec('command -v php8.5 2>/dev/null')) ?: PHP_BINARY;
        if ($composer === '') {
            echoTerminal("\e[33mAVISO:\e[39m distribución: no hay composer en el PATH; su src/composer.json NO se validó.");
            return [];
        }
        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea; aquí deciden el código de salida y la salida entera.
        exec(escapeshellarg($php) . ' ' . escapeshellarg($composer) . ' validate --no-check-publish --no-interaction ' . escapeshellarg($dest . '/src/composer.json') . ' 2>&1', $output, $status);
        if ($status !== 0) {
            $lines = array_values(array_filter(array_map('trim', $output), fn (string $l): bool => str_starts_with($l, '- ')));
            return ['el src/composer.json de la distribución no pasa composer validate (salida ' . $status . '): ' . implode(' | ', array_slice($lines, 0, 3))];
        }
        echoTerminal("\e[94mINFO:\e[39m distribución: su src/composer.json pasa composer validate contra su composer.lock (sin red).");
        return [];
    }

    /**
     * Borra un árbol del temporal sin seguir enlaces. Solo lo usa la comprobación 47, sobre su propio temporal.
     *
     * @param string $path
     * @return void
     */
    protected static function removeTree(string $path): void
    {
        if (!str_starts_with($path, rtrim(sys_get_temp_dir(), '/') . '/piecesphp-integridad-47-') || !file_exists($path)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isDir() && !$entry->isLink()) {
                //RETORNO-IGNORADO: lo que no se borre lo dice quien llama, que mira si el temporal sigue ahí.
                @rmdir($entry->getPathname());
            } else {
                //RETORNO-IGNORADO: lo que no se borre lo dice quien llama, que mira si el temporal sigue ahí.
                @unlink($entry->getPathname());
            }
        }
        //RETORNO-IGNORADO: quien llama comprueba con file_exists() que el temporal ya no está.
        @rmdir($path);
    }

    /**
     * 46. El número de registro de los listados ni se recorta ni sirve para ordenar (P95).
     *
     * `LPAD(id, 5, 0)` **recorta en silencio**: desde el 100.000, el 123456 salía como `12345`, que es el
     * número de OTRO registro. Y ordenar por `idPadding` es ordenar texto y sin índice. Lo que se pinta lleva
     * `GREATEST(5, CHAR_LENGTH(id))`; lo que ordena es el `id` real. Cota 0. Los comentarios no cuentan:
     * no ordenan nada.
     *
     * @return string[]
     */
    protected static function checkRegisterNumberPadding(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));

        //CANARIO de dos caras: las formas defectuosas se ven, y las buenas no.
        $canario = self::registerNumberProblem('"LPAD({$table}.id, 5, 0) AS idPadding",') !== null
            && self::registerNumberProblem("            'idPadding',") !== null
            && self::registerNumberProblem("            'idPadding' => 'DESC',") !== null
            && self::registerNumberProblem("        '`idPadding` DESC',") !== null
            && self::registerNumberProblem('"LPAD({$table}.id, GREATEST(5, CHAR_LENGTH({$table}.id)), \'0\') AS idPadding",') === null
            && self::registerNumberProblem('                $columns[] = $e->idPadding;') === null
            && self::registerNumberProblem("        //Por el id REAL: `idPadding` es una cadena.") === null;
        if (!$canario) {
            return ['el canario del número de registro no distingue la forma que recorta u ordena de la buena: no se miró nada'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: el resultado de la orden se mira en `$status`, no en lo que devuelve exec().
        exec('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -- ' . escapeshellarg('src/app') . ' 2>/dev/null', $output, $status);
        if ($status !== 0) {
            return ['no se pudo listar src/app con git: la comprobación del número de registro no miró nada'];
        }

        $failures = [];
        $revisados = 0;
        $expresiones = 0;
        foreach ($output as $relative) {
            //Fuera, los dos que llevan las formas del defecto como texto: este, por su canario, y la suite que
            //prueba la expresión, que evalúa la vieja para ver que recorta. Ninguno pinta ni ordena un listado.
            if (!str_ends_with($relative, '.php') || str_ends_with($relative, 'Terminal/Tasks/VerifyIntegrityTask.php')
                || str_ends_with($relative, 'local-tests/UnitTest-RegisterNumber.php')) {
                continue;
            }
            $contents = (string) @file_get_contents($root . '/' . $relative);
            if (!str_contains($contents, 'LPAD') && !str_contains($contents, 'idPadding')) {
                continue;
            }
            $revisados++;
            $expresiones += substr_count($contents, 'LPAD(');
            foreach (explode("\n", $contents) as $numero => $linea) {
                $problema = self::registerNumberProblem($linea);
                if ($problema !== null) {
                    $failures[] = "{$relative}:" . ($numero + 1) . " — {$problema}";
                }
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m número de registro: {$expresiones} LPAD( en {$revisados} archivo(s) de src/app que nombran LPAD o idPadding;"
                . ' ninguno recorta y ninguno ordena por idPadding. Excluidos 2 por llevar el defecto como texto (este y'
                . ' UnitTest-RegisterNumber). No ve un LPAD escrito con otra forma, ni un archivo sin seguimiento en git, ni un orden armado en tiempo de ejecución.');
        }

        return $failures;
    }

    /**
     * @param string $linea
     * @return string|null
     */
    protected static function registerNumberProblem(string $linea): ?string
    {
        $codigo = ltrim($linea);
        if (str_starts_with($codigo, '//') || str_starts_with($codigo, '*') || str_starts_with($codigo, '/*')) {
            return null;
        }
        if (preg_match('/LPAD\(\s*[^,()]+,\s*\d+\s*,/i', $codigo) === 1) {
            return 'LPAD con un ancho fijo recorta en silencio desde el 100.000: use GREATEST(5, CHAR_LENGTH(id))';
        }
        if (preg_match('/[\'"`]idPadding[\'"`]/', $codigo) === 1) {
            return 'idPadding como columna de orden: ordena texto y sin índice; ordene por el id real, calificado con su tabla';
        }
        return null;
    }

    /**
     * 44. La documentación no manda al lector a archivos que no existen.
     *
     * Delega en `bin/censo-rutas-doc`, que es quien sabe de bases y exenciones, y aquí solo se
     * traduce su veredicto. **Una guía de instalación que nombra archivos inexistentes es la
     * trampa embarcada en su forma más pura**: el clon nuevo la sigue. Y `source-docs/` viaja al
     * repositorio público (ADR 0049 §8), así que esto es lo que el lector de fuera va a leer.
     *
     * Cota 0: ninguna ruta no existente y no eximida.
     *
     * @return string[]
     */
    protected static function checkDocumentedPaths(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $censo = $root . '/bin/censo-rutas-doc';
        if (!is_file($censo)) {
            return ['no se encontró bin/censo-rutas-doc: la comprobación de las rutas de la documentación no miró nada'];
        }

        $salida = [];
        $codigo = 0;
        //`2>&1` para que un canario caído del censo llegue aquí en vez de perderse.
        //RETORNO-IGNORADO: devuelve la última línea; lo que se mira es $salida entera y $codigo.
        exec(escapeshellarg($censo) . ' 2>&1', $salida, $codigo);
        $texto = implode("\n", $salida);

        //El canario del propio censo tiene que haber corrido: si no está su línea, no midió nada.
        if (!str_contains($texto, 'canario:')) {
            return ['bin/censo-rutas-doc no emitió su línea de canario: no se puede dar por bueno lo que dice'];
        }

        if ($codigo === 0) {
            foreach ($salida as $linea) {
                if (str_starts_with(trim($linea), 'documentos leidos')
                    || str_starts_with(trim($linea), 'rutas comprobables')
                    || str_starts_with(trim($linea), 'rutas de subidas')
                    || str_starts_with(trim($linea), 'eximidas por declaracion')
                    || str_starts_with(trim($linea), 'declaradas sin aparecer')) {
                    echoTerminal("\e[94mINFO:\e[39m documentación: " . trim($linea));
                }
            }
            echoTerminal("\e[94mINFO:\e[39m documentación: 0 ruta(s) inexistentes en source-docs/. Comprueba que el archivo EXISTA,"
                . ' no que sea el que el texto quiere decir. Exenciones declaradas en files/dev/doc-path-exemptions.json.');
            return [];
        }

        //Un fallo que no dice dónde está la mentira no sirve: se reconstruyen los pares
        //ruta -> documento de la cola de la salida del censo.
        $fallos = [];
        $rutaActual = '';
        foreach ($salida as $linea) {
            if (preg_match('/^  (\S.*)$/', $linea, $m) === 1 && !str_contains($linea, '(fuera de alcance)') && !str_contains($linea, '(eximida/')) {
                $rutaActual = trim($m[1]);
                continue;
            }
            if (preg_match('/^      <- (.+)$/', $linea, $m) === 1 && $rutaActual !== '') {
                $fallos[] = "«{$rutaActual}» no existe y la nombra " . trim($m[1])
                    . '. Si es un marcador, un endpoint, una ruta elidida o un generado, declárala en files/dev/doc-path-exemptions.json con su motivo.';
            }
        }
        if ($fallos === []) {
            $fallos[] = 'bin/censo-rutas-doc salió con código ' . $codigo . ' y no se pudo leer qué ruta falló. Córrelo a mano: bin/censo-rutas-doc';
        }
        return $fallos;
    }

    /**
     * 45. La documentación no manda al lector a claves de configuración que no existen.
     *
     * Nace de la única mentira medida el 2026-10-03: `structure.md` mandaba configurar el SMTP
     * escribiendo una clave «mailing_settings» —con la contraseña en claro— que no se lee en ningún
     * sitio. **La comprobación 44 no podía verla**: su patrón exige una barra y «mailing.php» no la
     * tiene. Una clase de afirmación sin puerta es una clase de afirmación que miente.
     *
     * Y por eso este docblock NO escribe la llamada en su forma literal: el censo la buscaría aquí
     * y daría la clave por existente, tapando lo que esta puerta viene a cazar.
     *
     * Cota 0: ninguna clave citada que no exista y no esté eximida.
     *
     * @return string[]
     */
    protected static function checkDocumentedConfigKeys(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $censo = $root . '/bin/censo-claves-config';
        if (!is_file($censo)) {
            return ['no se encontró bin/censo-claves-config: la comprobación de las claves de la documentación no miró nada'];
        }

        $salida = [];
        $codigo = 0;
        //RETORNO-IGNORADO: devuelve la última línea; lo que se mira es $salida entera y $codigo.
        exec(escapeshellarg($censo) . ' 2>&1', $salida, $codigo);
        $texto = implode("\n", $salida);

        if (!str_contains($texto, 'canario:')) {
            return ['bin/censo-claves-config no emitió su línea de canario: no se puede dar por bueno lo que dice'];
        }

        if ($codigo === 0) {
            foreach ($salida as $linea) {
                $limpia = trim($linea);
                if (str_starts_with($limpia, 'universo del codigo')
                    || str_starts_with($limpia, 'NO resolubles')
                    || str_starts_with($limpia, 'claves que cita la doc')
                    || str_starts_with($limpia, 'eximidas')) {
                    echoTerminal("\e[94mINFO:\e[39m claves de configuración: {$limpia}");
                }
            }
            echoTerminal("\e[94mINFO:\e[39m claves de configuración: 0 clave(s) inexistentes en source-docs/."
                . ' El universo del código es una cota INFERIOR: las llamadas cuyo argumento es una variable no se resuelven.');
            return [];
        }

        $fallos = [];
        $claveActual = '';
        foreach ($salida as $linea) {
            if (preg_match('/^  (\S.*)$/', $linea, $m) === 1 && !str_contains($linea, '(eximida/')) {
                $claveActual = trim($m[1]);
                continue;
            }
            if (preg_match('/^      <- (.+)$/', $linea, $m) === 1 && $claveActual !== '') {
                $fallos[] = "la clave «{$claveActual}» no existe en el código y la nombra " . trim($m[1])
                    . '. Si es un ejemplo de un módulo inventado, declárala en files/dev/doc-config-exemptions.json con su motivo.';
            }
        }
        if ($fallos === []) {
            $fallos[] = 'bin/censo-claves-config salió con código ' . $codigo . ' y no se pudo leer qué clave falló. Córrelo a mano: bin/censo-claves-config';
        }
        return $fallos;
    }

    /**
     * 43. Quién decide si el correo sale. Desde el ADR 0043 §1 lo decide `MailDelivery` y nadie
     * mas: antes estaba repartido entre `test_mode` y `is_local()`, y la ausencia del archivo de
     * entorno acababa enviando de verdad. Cota 0.
     *
     * Mira el CUERPO de `testModeActive()`, no cada linea del archivo: una busqueda por linea caza
     * como si fuera la decision cualquier otro uso legitimo del archivo (hasta la 9.0.0, el getter
     * `testMode()`). Medido el 2026-10-03: ese falso positivo salio en la primera version.
     *
     * @return string[]
     */
    protected static function checkMailDeliveryDecision(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $relative = 'src/app/core/psr4/PiecesPHP/Core/ConfigHelpers/MailConfig.php';
        $contents = (string) @file_get_contents($root . '/' . $relative);
        if ($contents === '') {
            return ["no se pudo leer {$relative}: la comprobacion de la entrega del correo no miro nada"];
        }

        //CANARIO de dos caras: la decision vieja tiene que verse como problema, y la nueva no.
        $vieja = '    public function testModeActive(): bool' . "\n" . '    {' . "\n"
            . '        if ($this->testMode === self::TEST_MODE_ON) {' . "\n"
            . '            return true;' . "\n"
            . '        }' . "\n"
            . '        return function_exists(\'is_local\') && is_local();' . "\n"
            . '    }';
        $nueva = '    public function testModeActive(): bool' . "\n" . '    {' . "\n"
            . '        return MailDelivery::goesToSink();' . "\n"
            . '    }';
        if (self::mailDecisionProblem($vieja) === null || self::mailDecisionProblem($nueva) !== null) {
            return ['el canario de la comprobacion de la entrega del correo no distingue la decision vieja de la nueva: no se miro nada'];
        }

        $problema = self::mailDecisionProblem($contents);
        if ($problema !== null) {
            return ["{$relative} — {$problema}"];
        }

        echoTerminal("\e[94mINFO:\e[39m entrega del correo: la decide MailDelivery y nadie mas."
            . ' Se mira el cuerpo de testModeActive(), no el archivo.');

        return [];
    }

    /**
     * Qué tiene de malo el código que decide si el correo sale, o null si no tiene nada.
     *
     * @param string $codigo Un archivo completo o el cuerpo de un metodo.
     * @return string|null
     */
    protected static function mailDecisionProblem(string $codigo): ?string
    {
        if (preg_match('/function\s+testModeActive\s*\([^)]*\)\s*:\s*bool\s*\{(.*?)\n    \}/s', $codigo, $matches) !== 1) {
            return 'no se encontro el cuerpo de testModeActive(): si se renombro, esta comprobacion dejo de mirar lo que dice mirar';
        }
        $cuerpo = $matches[1];
        if (preg_match('/\bis_local\s*\(/', $cuerpo) === 1) {
            return 'la decision de la entrega vuelve a leer is_local(): la decide MailDelivery (ADR 0043 §1)';
        }
        if (preg_match('/\$this->testMode\b/', $cuerpo) === 1) {
            return 'la decision de la entrega vuelve a leer test_mode: la decide MailDelivery (ADR 0043 §1)';
        }
        if (!str_contains($cuerpo, 'MailDelivery::goesToSink()')) {
            return 'la decision de la entrega ya no pasa por MailDelivery::goesToSink(): vuelve a estar repartida';
        }
        return null;
    }

    /**
     * Qué tiene de malo una línea que asigna un alias de ruta, o null si no tiene nada.
     *
     * @param string $linea
     * @return string|null
     */
    protected static function routeAliasProblem(string $linea): ?string
    {
        if (preg_match('/->alias\s*=\s*(.+?);/', $linea, $m) !== 1) {
            return null;
        }
        $valor = trim($m[1]);
        if ($valor === 'null') {
            return null;
        }
        return "declara un alias de ruta («{$valor}»), y el mecanismo se retiró: no se registra ninguna segunda ruta";
    }

    /**
     * Cada archivo de configuración dice si es del framework, del clon o de los dos, y qué conviene editar en él.
     *
     * Nace del bloque CO (P91): el PO mezclaba lo nuclear con lo del clon y no sabía qué podía tocar. La cabecera va en el
     * primer docblock del archivo; un «ambos» lleva además las dos marcas de sección, sin mover código.
     *
     * @return string[]
     */
    protected static function checkConfigOwnership(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));

        //Canario de dos caras: una cabecera completa pasa y la misma sin su valor válido falla.
        $buena = "<?php\n\n/**\n * @pcsphp-config clon\n * Qué conviene editar aquí: todo.\n */\n\$x = 1;\n";
        $mala = "<?php\n\n/**\n * @pcsphp-config otro\n * Qué conviene editar aquí: todo.\n */\n\$x = 1;\n";
        if (self::configOwnershipProblem($buena) !== null || self::configOwnershipProblem($mala) === null) {
            return ['canario muerto: el validador no distingue una cabecera válida de otra que no lo es; la comprobación no miró nada'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: el resultado de git llega en $status, que se mira justo debajo.
        exec('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -- ' . implode(' ', array_map('escapeshellarg', self::CONFIG_OWNERSHIP_DIRS)) . ' 2>/dev/null', $output, $status);
        if ($status !== 0) {
            return ['git ls-files falló: la comprobación no miró nada'];
        }

        $failures = [];
        $porValor = array_fill_keys(self::CONFIG_OWNERSHIP_VALUES, 0);
        foreach ($output as $relative) {
            if (!str_ends_with($relative, '.php') || !is_file($root . '/' . $relative)) {
                continue;
            }
            $texto = (string) @file_get_contents($root . '/' . $relative);
            $problema = self::configOwnershipProblem($texto);
            if ($problema !== null) {
                $failures[] = "{$relative}: {$problema}";
                continue;
            }
            if (preg_match('/@pcsphp-config\s+(\w+)/u', $texto, $valor) === 1) {
                $porValor[$valor[1]]++;
            }
        }
        if (count($failures) === 0) {
            $total = array_sum($porValor);
            echoTerminal("\e[94mINFO:\e[39m de quién es cada configuración: {$total} archivo(s) en " . implode(' y ', self::CONFIG_OWNERSHIP_DIRS)
                . " con su cabecera: {$porValor['framework']} del framework, {$porValor['clon']} del clon y {$porValor['ambos']} de los dos, estos con sus dos marcas de sección.");
        }
        return $failures;
    }

    /**
     * Qué le falta a la cabecera de un archivo de configuración, o null si está completa.
     *
     * @param string $texto El contenido del archivo.
     * @return string|null
     */
    protected static function configOwnershipProblem(string $texto): ?string
    {
        $docblock = null;
        foreach (token_get_all($texto) as $token) {
            if (is_array($token) && $token[0] === T_DOC_COMMENT) {
                $docblock = $token[1];
                break;
            }
        }
        if ($docblock === null) {
            return 'no tiene docblock: le falta la cabecera «@pcsphp-config framework|clon|ambos».';
        }
        if (preg_match('/@pcsphp-config\s+(\w+)/u', $docblock, $valor) !== 1 || !in_array($valor[1], self::CONFIG_OWNERSHIP_VALUES, true)) {
            return 'su primer docblock no dice «@pcsphp-config framework|clon|ambos».';
        }
        if (preg_match('/Qué conviene editar aquí:\s*\S/u', $docblock) !== 1) {
            return 'su cabecera no dice «Qué conviene editar aquí: …».';
        }
        if ($valor[1] === 'ambos' && (!str_contains($texto, self::CONFIG_MARK_FRAMEWORK) || !str_contains($texto, self::CONFIG_MARK_CLON))) {
            return 'es «ambos» y le falta alguna de sus dos marcas de sección («' . self::CONFIG_MARK_FRAMEWORK . '» y «' . self::CONFIG_MARK_CLON . '»).';
        }
        return null;
    }

    /**
     * Dónde aparece cada texto buscado, con los límites de bin/censo-borrados, como «archivo:línea — forma «texto»».
     *
     * Cada archivo se trocea en palabras una sola vez y un texto solo se busca donde aparece su último segmento: buscar
     * los mil y pico textos en cada archivo costaba nueve segundos.
     *
     * @param array<array<string,string>> $buscas Cada una con `forma`, `busca` y, si la tiene, `ambito`.
     * @param array<string,string> $textos El contenido de cada archivo, por su ruta.
     * @return string[]
     */
    protected static function findCampaignRemnants(array $buscas, array $textos): array
    {
        $porUltimo = [];
        foreach ($buscas as $busca) {
            $partes = preg_split('~[/\\\\]+~', $busca['busca'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $ultimo = (string) end($partes);
            $porUltimo[$ultimo][] = $busca;
        }
        $limites = [
            'clase' => ['(?<![\\w\\\\])', '(?![\\w])'],
            'plantilla' => ['(?<![\\w\\-.\\/])', '(?![\\w\\-])'],
        ];
        $hallados = [];
        foreach ($textos as $archivo => $texto) {
            $palabras = array_flip(preg_split('~[^\\p{L}\\p{N}_.\\-]+~u', $texto, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $lineas = null;
            foreach ($porUltimo as $ultimo => $grupo) {
                if (!isset($palabras[$ultimo])) {
                    continue;
                }
                foreach ($grupo as $busca) {
                    $aguja = $busca['busca'];
                    if (!str_contains($texto, $aguja)
                        || ($busca['forma'] === 'plantilla' && !str_ends_with($archivo, '.php'))
                        || (isset($busca['ambito']) && !str_starts_with($archivo, $busca['ambito']))) {
                        continue;
                    }
                    [$izquierda, $derecha] = $limites[$busca['forma']] ?? ['(?<![\\w\\-.])', '(?![\\w\\-])'];
                    $patron = '~' . $izquierda . preg_quote($aguja, '~') . $derecha . '~u';
                    $lineas ??= explode("\n", $texto);
                    foreach ($lineas as $indice => $linea) {
                        if (str_contains($linea, $aguja) && preg_match($patron, $linea) === 1) {
                            $hallados[$archivo . ':' . ($indice + 1) . ' — ' . $busca['forma'] . ' «' . $aguja . '»'] = true;
                        }
                    }
                }
            }
        }
        return array_keys($hallados);
    }

    /**
     * Por qué un guion no sirve de prueba de una capacidad, o null si sirve: tiene que estar en `bin/`, versionado y
     * marcado ejecutable en el índice (el disco no basta: el chmod no viaja con el clon).
     *
     * @param string $root
     * @param string $script Ruta relativa a la raíz, como `bin/make-distribution`.
     * @return string|null
     */
    protected static function scriptCapabilityProblem(string $root, string $script): ?string
    {
        if (!str_starts_with($script, 'bin/') || str_contains($script, '..')) {
            return 'no es una ruta de bin/';
        }
        if (!is_file($root . '/' . $script)) {
            return 'NO EXISTE';
        }
        $indice = [];
        //RETORNO-IGNORADO: se lee la salida entera; vacía es «no versionado».
        exec('git -C ' . escapeshellarg($root) . ' ls-files -s -- ' . escapeshellarg($script) . ' 2>/dev/null', $indice);
        $modo = substr((string) ($indice[0] ?? ''), 0, 6);
        if ($modo === '') {
            return 'no está versionado';
        }
        if ($modo !== '100755') {
            return "no es ejecutable en el índice ({$modo})";
        }
        return null;
    }

    /**
     * Por qué una función de Sass no sirve de prueba de una capacidad, o null si sirve: tiene que ser una clave de
     * `functions: {` en el adaptador de src/gulpfile.js (ADR 0067), con su firma (`'static-url($path)'`). Por texto.
     *
     * @param string|null $gulpfile El texto de src/gulpfile.js, o null si no se pudo leer.
     * @param string $function El nombre, sin firma, como `static-url`.
     * @return string|null
     */
    protected static function sassFunctionCapabilityProblem(?string $gulpfile, string $function): ?string
    {
        if ($gulpfile === null) {
            return 'no se puede comprobar: falta src/gulpfile.js';
        }
        if (preg_match('/functions:\s*\{[^}]*[\'"]' . preg_quote($function, '/') . '\(/', $gulpfile) !== 1) {
            return 'NO está declarada en `functions: {` de src/gulpfile.js';
        }
        return null;
    }

    /**
     * Lo que falta de cada capacidad: rutas sin registrar, acciones sin su ruta `terminal-`, funciones sin declarar y
     * anuncios sin archivo.
     *
     * @param array<mixed> $capacidades
     * @param array<int|string> $rutas Los nombres de `get_routes()`.
     * @param string $root La raíz del repositorio, para los anuncios.
     * @param string[] $claves Las claves de configuración que el código lee.
     * @param string|null $gulpfile El texto donde se buscan las funciones de Sass; sin él, src/gulpfile.js.
     * @param array<string,string>|null $routesByConstant Para las pruebas: ver offModuleOfRoute()
     * @return string[]
     */
    protected static function validateAnnouncedCapabilities(array $capacidades, array $rutas, string $root, array $claves = [], ?string $gulpfile = null, ?array $routesByConstant = null): array
    {
        if ($gulpfile === null) {
            $leido = @file_get_contents($root . '/src/gulpfile.js');
            $gulpfile = $leido === false ? null : $leido;
        }
        $existentes = array_flip(array_map('strval', $rutas));
        $clavesLeidas = array_flip($claves);
        $failures = [];
        foreach ($capacidades as $nombre => $capacidad) {
            $capacidad = is_array($capacidad) ? $capacidad : [];
            $servidas = (array) ($capacidad['routes'] ?? []);
            $acciones = (array) ($capacidad['actions'] ?? []);
            $porClave = (array) ($capacidad['config'] ?? []);
            $porAviso = (array) ($capacidad['alert'] ?? []);
            $guiones = (array) ($capacidad['scripts'] ?? []);
            $funciones = (array) ($capacidad['functions'] ?? []);
            $funcionesSass = (array) ($capacidad['sass_functions'] ?? []);
            if (count($servidas) + count($acciones) + count($porClave) + count($porAviso) + count($guiones) + count($funciones) + count($funcionesSass) === 0) {
                $failures[] = "{$nombre}: no nombra ninguna ruta, acción, clave, aviso, guion, función ni función de Sass; una capacidad sin quien la sirva no se anuncia";
            }
            foreach ($funcionesSass as $funcionSass) {
                $problema = self::sassFunctionCapabilityProblem($gulpfile, (string) $funcionSass);
                if ($problema !== null) {
                    $failures[] = "{$nombre}: la función de Sass `{$funcionSass}` {$problema}";
                }
            }
            foreach ($funciones as $funcion) {
                if (!function_exists((string) $funcion)) {
                    $failures[] = "{$nombre}: la función `{$funcion}` NO está declarada tras el arranque";
                }
            }
            foreach ($guiones as $guion) {
                $problema = self::scriptCapabilityProblem($root, (string) $guion);
                if ($problema !== null) {
                    $failures[] = "{$nombre}: el guion `{$guion}` {$problema}";
                }
            }
            foreach ($porClave as $clave) {
                if (!isset($clavesLeidas[(string) $clave])) {
                    $failures[] = "{$nombre}: la clave de configuración `{$clave}` NO la lee el código (bin/censo-claves-config --universo)";
                }
            }
            foreach ($porAviso as $aviso) {
                if (SystemAlertRegistry::get((string) $aviso) === null) {
                    $failures[] = "{$nombre}: el aviso `{$aviso}` NO está registrado en SystemAlertRegistry";
                }
            }
            foreach ($servidas as $ruta) {
                if (!isset($existentes[(string) $ruta])) {
                    //La de un módulo apagado no aplica (H404): la cuenta announcedRoutesOff() y no falla.
                    if (self::offModuleOfRoute((string) $ruta, null, $routesByConstant) !== null) {
                        continue;
                    }
                    $failures[] = "{$nombre}: la ruta `{$ruta}` NO EXISTE; se anuncia una función que nadie sirve";
                }
            }
            foreach ($acciones as $accion) {
                //Una acción es lo que se teclea en bin/cli: una tarea con ruta o una de CliActions, que no tiene ruta.
                if (!isset($existentes['terminal-' . $accion]) && !CliActions::exists((string) $accion)) {
                    $failures[] = "{$nombre}: la acción de terminal `{$accion}` NO EXISTE (ni ruta terminal-{$accion} ni acción de CliActions)";
                }
            }
            foreach ((array) ($capacidad['announced'] ?? []) as $anuncio) {
                if (!is_file($root . '/' . $anuncio)) {
                    $failures[] = "{$nombre}: se dice anunciada en `{$anuncio}`, que no existe";
                }
            }
        }
        return $failures;
    }

    /**
     * Las rutas de las capacidades que no existen porque su módulo está apagado, por módulo: las que
     * validateAnnouncedCapabilities() deja pasar.
     *
     * @param array<mixed> $capacidades
     * @param array<int|string> $rutas Los nombres de `get_routes()`.
     * @param array<string,string>|null $routesByConstant Para las pruebas: ver offModuleOfRoute()
     * @return array<string,int>
     */
    protected static function announcedRoutesOff(array $capacidades, array $rutas, ?array $routesByConstant = null): array
    {
        $existentes = array_flip(array_map('strval', $rutas));
        $off = [];
        foreach ($capacidades as $capacidad) {
            foreach ((array) (is_array($capacidad) ? ($capacidad['routes'] ?? []) : []) as $ruta) {
                $modulo = isset($existentes[(string) $ruta]) ? null : self::offModuleOfRoute((string) $ruta, null, $routesByConstant);
                if ($modulo !== null) {
                    $off[$modulo] = ($off[$modulo] ?? 0) + 1;
                }
            }
        }
        return $off;
    }

    /**
     * Ningún archivo LEE `$this->model` sin asignarlo.
     *
     * Hasta el 2026-09-25 `BaseController::__construct()` DEDUCÍA el modelo del nombre de la clase
     * con un `str_replace`, y esta comprobación vigilaba que el nombre compuesto existiera. La
     * deducción se retiró: ya no hay nombre que componer, y con ella se fue la trampa de que un
     * controlador cambiado de espacio de nombres se quedara con un modelo genérico sin enterarse.
     *
     * LO QUE QUEDA VIGILADO ES LA CONSECUENCIA. Sin deducción, un controlador que no asigne su
     * modelo recibe un `BaseModel` GENÉRICO, sin tabla ni campos —esa rama se conservó a propósito,
     * porque de ella dependen las llamadas directas `new BaseController()`—. Así que leer
     * `$this->model` sin haberlo asignado sigue dando un objeto que no es el que se espera, y sigue
     * sin fallar: los errores empiezan en la primera consulta.
     *
     * SE MIDE SOBRE TOKENS, NO SOBRE TEXTO, y no es un lujo: dos archivos del árbol nombran
     * `$this->model` DENTRO DE UN COMENTARIO —uno de ellos este mismo docblock—, y un `grep` los
     * cuenta como lecturas. Medido el 2026-09-25: 29 archivos lo nombran, 27 lo leen y lo asignan,
     * y los 2 restantes son comentarios.
     *
     * @return string[]
     */
    protected static function checkModelIsAssigned(): array
    {
        $base = rtrim(str_replace('\\', '/', basepath('')), '/');
        $failures = [];
        $leen = 0;
        $mirados = 0;

        foreach (self::collectFiles() as $relative) {
            $absolute = $base . '/' . $relative;
            $source = (string) @file_get_contents($absolute);
            if ($source === '' || mb_strpos($source, 'this->model') === false) {
                continue;
            }
            $mirados++;

            //Se recorre el archivo en tokens y se cuentan por separado las LECTURAS y las
            //ASIGNACIONES de `$this->model`, saltándose comentarios y docblocks.
            $lecturas = 0;
            $asignaciones = 0;
            $tokens = token_get_all($source);
            $total = count($tokens);
            for ($i = 0; $i < $total; $i++) {
                $token = $tokens[$i];
                if (!is_array($token) || $token[0] !== T_VARIABLE || $token[1] !== '$this') {
                    continue;
                }
                //`$this` `->` `model`
                $flecha = $tokens[$i + 1] ?? null;
                $nombre = $tokens[$i + 2] ?? null;
                if (!is_array($flecha) || $flecha[0] !== T_OBJECT_OPERATOR) {
                    continue;
                }
                if (!is_array($nombre) || $nombre[0] !== T_STRING || $nombre[1] !== 'model') {
                    continue;
                }
                //Lo que sigue decide si es asignación: un `=` que no sea comparación.
                $siguiente = null;
                for ($j = $i + 3; $j < $total; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                        continue;
                    }
                    $siguiente = $tokens[$j];
                    break;
                }
                if ($siguiente === '=') {
                    $asignaciones++;
                } else {
                    $lecturas++;
                }
                $i += 2;
            }

            if ($lecturas > 0) {
                $leen++;
            }
            if ($lecturas > 0 && $asignaciones === 0) {
                $failures[] = $relative . ' — lee `$this->model` ' . $lecturas . ' vez/veces y NO lo asigna nunca.'
                    . ' Sin la deducción retirada el 2026-09-25, lo que recibe es un BaseModel GENÉRICO, sin'
                    . ' tabla ni campos, y no falla hasta la primera consulta.'
                    . ' Se arregla asignando el modelo en el constructor: $this->model = (new SuMapper())->getModel().';
            }
        }

        if ($mirados < 10) {
            //Canario de cobertura: con este árbol son 29. Si baja de golpe, el recorrido dejó de ver.
            return ['solo ' . $mirados . ' archivo(s) nombran `$this->model` y con este árbol son casi treinta:'
                . ' el recorrido ha dejado de ver y la comprobación NO vale'];
        }

        echoTerminal("\e[94mINFO:\e[39m " . $leen . ' archivo(s) leen `$this->model` de ' . $mirados . ' que lo nombran'
            . ' (la diferencia son comentarios, y por eso se mide en tokens); todos lo asignan.'
            . ' La deducción por nombre de clase se retiró: lo vigila la suite core/generic-model-on-construct.');

        return $failures;
    }

    const PUBLIC_ROUTES_RELATIVE_PATH = 'files/dev/public-routes-in-guarded-modules.json';

    const LOGIN_USER_DATA_RELATIVE_PATH = 'files/dev/login-user-data-declared.json';

    /**
     * Ninguna ruta de un módulo con control de acceso queda sin declarar.
     *
     * `DefaultAccessControlModules` decide el acceso con `routeName()`, que SIN USUARIO CONCEDE.
     * La otra capa —`src/index.php` §8— solo mira `require_login`. Una ruta que no declare ni
     * `require_login` ni `roles_allowed` no la ve ninguna de las dos: NACE PÚBLICA, y nada avisa.
     * Medido en AH y AJ: de 306 rutas, 95 no declaran nada, y dentro de los módulos con control
     * son CUATRO. Ver T148 y T150.
     *
     * @return string[]
     */
    protected static function checkUndeclaredRoutesInGuardedModules(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);

        $inventario = json_decode((string) @file_get_contents($root . '/files/dev/route-inventory.json'), true);
        if (!is_array($inventario)) {
            return ['no se pudo leer files/dev/route-inventory.json: la comprobación no miró nada'];
        }
        $registro = json_decode((string) @file_get_contents($root . '/' . self::PUBLIC_ROUTES_RELATIVE_PATH), true);
        if (!is_array($registro) || !isset($registro['entries']) || !is_array($registro['entries'])) {
            return ['no se pudo leer ' . self::PUBLIC_ROUTES_RELATIVE_PATH . ': la comprobación no miró nada'];
        }

        //Las bases SALEN DEL ÁRBOL: un módulo nuevo que instale el middleware entra solo, y una
        //clase que lo cite sin declarar `$baseRouteName` —el propio trait— no aporta base.
        $bases = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $p = str_replace('\\', '/', (string) $file->getPathname());
            if (!str_ends_with($p, '.php') || mb_strpos($p, '/logs/') !== false) {
                continue;
            }
            $contenido = (string) file_get_contents($p);
            if (mb_strpos($contenido, 'DefaultAccessControlModules') === false) {
                continue;
            }
            if (preg_match("/baseRouteName\s*=\s*'([^']+)'/", $contenido, $m) === 1) {
                $bases[] = $m[1];
            }
        }
        $bases = array_values(array_unique($bases));

        if (count($bases) === 0) {
            return ['ninguna clase declara base con DefaultAccessControlModules: el censo no vio nada'];
        }

        $declaradas = [];
        foreach ($registro['entries'] as $entry) {
            $declaradas[] = (string) ($entry['route'] ?? '');
        }

        $failures = [];
        $sinDeclarar = [];
        foreach ($inventario as $ruta) {
            $nombre = (string) ($ruta['name'] ?? '');
            $delModulo = false;
            foreach ($bases as $base) {
                if ($nombre === $base || str_starts_with($nombre, $base . '-')) {
                    $delModulo = true;
                    break;
                }
            }
            if (!$delModulo) {
                continue;
            }
            $pideLogin = ($ruta['requireLogin'] ?? false) === true;
            $tieneRoles = is_array($ruta['rolesAllowed'] ?? null) && count($ruta['rolesAllowed']) > 0;
            if ($pideLogin || $tieneRoles) {
                continue;
            }
            $sinDeclarar[] = $nombre;
            if (in_array($nombre, $declaradas, true)) {
                continue;
            }
            $failures[] = $nombre . ' — está en un módulo que instala DefaultAccessControlModules y no'
                . ' declara ni require_login ni roles_allowed: NACE PÚBLICA. Si es a propósito, va a '
                . self::PUBLIC_ROUTES_RELATIVE_PATH . ' con su razón.';
        }

        foreach ($declaradas as $nombre) {
            if (!in_array($nombre, $sinDeclarar, true)) {
                $failures[] = $nombre . ' — figura como pública declarada y ya no lo es (o ya no existe).'
                    . ' Quita la entrada: la lista solo puede encoger.';
            }
        }

        echoTerminal("\e[94mINFO:\e[39m " . count($inventario) . ' ruta(s) del inventario contra '
            . count($bases) . ' módulo(s) con control de acceso: ' . count($sinDeclarar)
            . ' sin declaración, ' . count($declaradas) . ' declarada(s) como públicas.');

        return $failures;
    }
    /**
     * Las vistas cuyas etiquetas NO cuadran a propósito. Como `KNOWN_ECLIPSES`: solo encoge.
     */
    const KNOWN_UNBALANCED_VIEWS = [
        'src/app/view/panel/layout/header.php' => [
            'reason' => 'Abre el armazón de la página que cierra footer.php: el desbalance es '
                . 'el reparto entre los dos archivos, no un error. Medido: 9 <div> y 7 </div>.',
            'retiredWhen' => 'Cuando el armazón del panel deje de repartirse entre dos archivos.',
        ],
        'src/app/view/panel/layout/footer.php' => [
            'reason' => 'Cierra lo que abrió header.php. Medido: 0 <div> y 2 </div>.',
            'retiredWhen' => 'Cuando el armazón del panel deje de repartirse entre dos archivos.',
        ],
    ];

    /**
     * Las etiquetas de cada vista cuadran.
     *
     * Existe por dos incidentes de la misma forma: anclar una edición en un `</div>` A
     * SANGRÍA FIJA. La sangría no dice qué cierra ese `</div>`, y las dos veces cerró un
     * contenedor INTERIOR: en `generic-report-view.php` (bloque AB) se fueron las mitades
     * de arriba de dos tarjetas y quedaron dos pies huérfanos RENDIDOS EN PANTALLA, con sus
     * etiquetas visibles. Lo vio el PROPIETARIO, no la puerta.
     *
     * VIABILIDAD MEDIDA ANTES DE CONSTRUIRLA, porque un `<div>` dentro de un `if` con su
     * cierre en el `else` daría desbalance legítimo: de 178 vistas del árbol, **176 cuadran**
     * en las ocho etiquetas. Las dos que no son el armazón del panel, y van declaradas.
     *
     * @return string[]
     */
    protected static function checkViewTagBalance(): array
    {
        $tags = ['div', 'section', 'table', 'form', 'ul', 'li', 'tr', 'td'];

        //CANARIO: un desbalance conocido tiene que salir, y uno equilibrado no. Sin las dos
        //caras, un «todas cuadran» no significaría nada. LEY 16.
        $roto = self::tagBalance('<div class="a"><div></div>', 'div');
        $sano = self::tagBalance('<div class="a"><div></div></div>', 'div');
        if ($roto[0] === $roto[1] || $sano[0] !== $sano[1]) {
            return ['CANARIO CAÍDO: el contador de etiquetas no distingue un desbalance de un '
                . 'equilibrio. La comprobación NO se hace.'];
        }

        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);
        $views = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot . '/app', \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $p = str_replace('\\', '/', (string) $file->getPathname());
            if (!str_ends_with($p, '.php')) {
                continue;
            }
            if (mb_strpos($p, '/Views/') === false && mb_strpos($p, '/view/') === false) {
                continue;
            }
            $views[] = $p;
        }

        sort($views);

        $failures = [];
        $descuadradas = [];

        foreach ($views as $p) {
            $relativo = ltrim(str_replace($root, '', $p), '/');
            $contenido = (string) file_get_contents($p);
            $malas = [];

            foreach ($tags as $tag) {
                [$abren, $cierran] = self::tagBalance($contenido, $tag);
                if ($abren !== $cierran) {
                    $malas[] = "<{$tag}> {$abren}/{$cierran}";
                }
            }

            if (count($malas) === 0) {
                continue;
            }

            $descuadradas[] = $relativo;

            if (array_key_exists($relativo, self::KNOWN_UNBALANCED_VIEWS)) {
                continue;
            }

            $failures[] = $relativo . ' — ' . implode(', ', $malas)
                . '. Una edición en una vista se cierra CONTANDO ETIQUETAS: si el desbalance es'
                . ' a propósito, va a KNOWN_UNBALANCED_VIEWS con su razón y su condición de retirada.';
        }

        foreach (self::KNOWN_UNBALANCED_VIEWS as $relativo => $entry) {
            if (!in_array($relativo, $descuadradas, true)) {
                $failures[] = $relativo . ' — figura como desbalance declarado y ya cuadra.'
                    . ' Quita la entrada: la lista solo puede encoger.';
            }
        }

        echoTerminal("\e[94mINFO:\e[39m " . count($views) . ' vista(s) comprobadas en '
            . count($tags) . ' etiquetas, ' . count(self::KNOWN_UNBALANCED_VIEWS) . ' desbalance(s) declarado(s).');

        return $failures;
    }

    /**
     * Cuántas veces abre y cuántas cierra una etiqueta en un texto.
     *
     * @param string $contenido
     * @param string $tag
     * @return array{0: int, 1: int}
     */
    protected static function tagBalance(string $contenido, string $tag): array
    {
        $abren = preg_match_all('#<' . $tag . '[\s>/]#i', $contenido);
        $cierran = preg_match_all('#</' . $tag . '\s*>#i', $contenido);

        return [is_int($abren) ? $abren : 0, is_int($cierran) ? $cierran : 0];
    }

    /**
     * Ningún enlace de `statics/server-delegated/` apunta al vacío.
     *
     * `ServerStatics::createDynamicSymlink()` crea enlaces al servir y NUNCA retira uno
     * cuyo destino desapareció. Borrar los `Statics/` de un módulo deja un enlace roto por
     * archivo, y el directorio está declarado volátil, así que la foto no los ve.
     *
     * SE COMPRUEBA AQUÍ Y NO SE RETIRA EN CALIENTE, por dos medidas:
     *
     *  1. El retorno temprano de `createDynamicSymlink()` ocurre ANTES de normalizar la
     *     ruta —`realpath()` falla y devuelve—, así que borrar ahí actuaría sobre una ruta
     *     sin normalizar, que es donde un `../` se vuelve un borrado.
     *  2. Ese camino solo corre cuando ALGUIEN PIDE el asset. Nadie pide los de un módulo
     *     muerto, así que la limpieza en caliente no llegaría nunca a los que importan.
     *
     * Ver T142.
     *
     * @return string[]
     */
    protected static function checkDanglingDelegatedLinks(): array
    {
        $base = basepath('statics/server-delegated');
        if (!is_dir($base)) {
            echoTerminal("\e[94mINFO:\e[39m no hay árbol servido delegado que comprobar.");
            return [];
        }

        $broken = [];
        $checked = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $entry) {
            $path = (string) $entry->getPathname();
            if (!is_link($path)) {
                continue;
            }
            $checked++;
            //`file_exists()` SIGUE el enlace: da false justo cuando el destino no está.
            if (!file_exists($path)) {
                $broken[] = str_replace(basepath(), '', $path) . ' — su destino ya no existe';
            }
        }

        echoTerminal("\e[94mINFO:\e[39m {$checked} enlace(s) del árbol servido comprobados contra su destino.");
        return $broken;
    }

    /**
     * Los retornos ignorados SIN DECLARAR no han crecido.
     *
     * Delega en `bin/censo-retornos-ignorados --trinquete`, que es donde vive el método:
     * duplicarlo aquí crearía dos verdades sin puerta entre ellas (LEY 11).
     *
     * @return string[]
     */
    protected static function checkIgnoredReturns(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $script = $root . '/bin/censo-retornos-ignorados';

        if (!is_file($script)) {
            //Una comprobación que no encuentra su instrumento NO reporta «todo bien». LEY 18.
            return ['no existe ' . $script . ': el trinquete de retornos NO se ha comprobado'];
        }

        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que decide es $status.
        exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($script) . ' --trinquete 2>&1', $output, $status);

        $line = '';
        foreach ($output as $candidate) {
            if (mb_strpos($candidate, 'TRINQUETE') === 0) {
                $line = $candidate;
            }
        }

        if ($status !== 0) {
            return [$line !== '' ? $line : 'el censo de retornos salió con código ' . $status];
        }

        echoTerminal("\e[94mINFO:\e[39m " . ($line !== '' ? mb_substr($line, mb_strlen('TRINQUETE: ')) : 'retornos ignorados comprobados.'));
        return [];
    }

    /**
     * Al navegador solo viajan los campos del usuario que están DECLARADOS.
     *
     * Antes el login mandaba «lo que tuviera la tabla menos dos campos quitados a mano», así que una columna nueva en
     * `pcsphp_users` viajaba sola al navegador de todos los usuarios sin que nadie lo decidiera. Esta comprobación cierra
     * las tres puertas: la constante contra la lista declarada, la lista contra las columnas que existen, y las columnas
     * nuevas contra la lista.
     *
     * @return string[]
     */
    protected static function checkLoginUserData(): array
    {
        $failures = [];
        $relative = self::LOGIN_USER_DATA_RELATIVE_PATH;
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $raw = @file_get_contents(dirname($repoRoot) . '/' . $relative);
        $declared = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($declared) || !isset($declared['fields']) || !is_array($declared['fields'])) {
            //Una comprobación que no encuentra su declaración NO reporta «todo bien». LEY 18.
            return ['no se pudo leer ' . $relative . ': los campos que viajan al navegador NO se han comprobado'];
        }

        $declaredFields = array_values(array_filter($declared['fields'], 'is_string'));
        $inCode = \PiecesPHP\UserSystem\Controllers\UsersController::LOGIN_USER_DATA_FIELDS;
        $excluded = is_array($declared['excluded'] ?? null) ? array_keys($declared['excluded']) : [];

        $sobranEnCodigo = array_values(array_diff($inCode, $declaredFields));
        $faltanEnCodigo = array_values(array_diff($declaredFields, $inCode));
        if (count($sobranEnCodigo) > 0) {
            $failures[] = 'UsersController::LOGIN_USER_DATA_FIELDS manda campos que ' . $relative
                . ' no declara: ' . implode(', ', $sobranEnCodigo) . '.';
        }
        if (count($faltanEnCodigo) > 0) {
            $failures[] = $relative . ' declara campos que el login ya no manda: ' . implode(', ', $faltanEnCodigo)
                . '. Una lista que miente es peor que ninguna.';
        }

        //Y contra la TABLA: una columna nueva tiene que estar declarada, aunque sea para excluirla.
        $columns = array_keys((new \PiecesPHP\UserSystem\ORM\UsersModel())->getFields());
        $sinDecidir = array_values(array_diff($columns, $declaredFields, $excluded));
        if (count($sinDecidir) > 0) {
            $failures[] = 'la tabla de usuarios tiene columnas que ' . $relative . ' no menciona: '
                . implode(', ', $sinDecidir) . '. Decide si viajan al navegador o no, y escríbelo.';
        }
        $inventadas = array_values(array_diff($declaredFields, $columns));
        if (count($inventadas) > 0) {
            $failures[] = $relative . ' declara campos que no son columnas de la tabla: ' . implode(', ', $inventadas) . '.';
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m navegador: " . count($declaredFields) . ' campo(s) del usuario declarados y '
                . count($excluded) . ' excluidos, contra ' . count($columns) . ' columnas de la tabla.');
        }

        return $failures;
    }

    /**
     * El nombre de la sesión vive en DOS lados —PHP y el JavaScript del navegador— y tienen que decir lo mismo.
     *
     * El valor real sale de la configuración, pero los dos lados llevan un valor POR DEFECTO escrito, y hasta hoy nada
     * impedía que se separaran: el literal estaba copiado en cuatro sitios y coincidía por costumbre, no por contrato.
     * Si divergen, el navegador guardaría la sesión con un nombre y el servidor la buscaría con otro.
     *
     * @return string[]
     */
    protected static function checkSessionTokenName(): array
    {
        $failures = [];
        $phpFile = 'app/core/psr4/PiecesPHP/Core/SessionToken.php';
        $jsFile = 'statics/core/js/user-system/PiecesPHPSystemUserHelper.js';

        $php = @file_get_contents(basepath($phpFile));
        $js = @file_get_contents(basepath($jsFile));

        if (!is_string($php) || !is_string($js)) {
            //Una comprobación que no encuentra sus archivos NO reporta «todo bien». LEY 18.
            return ['no se pudieron leer ' . $phpFile . ' y ' . $jsFile . ': el nombre de la sesión NO se ha comprobado'];
        }

        $phpDefault = preg_match("/const\s+TOKEN_NAME\s*=\s*'([^']+)'/", $php, $m) === 1 ? $m[1] : null;
        $jsDefault = preg_match("/static\s+defaultJWTAuthName\s*=\s*'([^']+)'/", $js, $m) === 1 ? $m[1] : null;

        if ($phpDefault === null) {
            $failures[] = $phpFile . ' — no se encontró la constante TOKEN_NAME: sin ella no se puede comparar nada.';
        }
        if ($jsDefault === null) {
            $failures[] = $jsFile . ' — no se encontró «static defaultJWTAuthName»: sin él no se puede comparar nada.';
        }
        if ($phpDefault !== null && $jsDefault !== null && $phpDefault !== $jsDefault) {
            $failures[] = 'el nombre de la sesión por defecto DIVERGE: «' . $phpDefault . '» en ' . $phpFile
                . ' y «' . $jsDefault . '» en ' . $jsFile . '. El navegador guardaría con uno y el servidor buscaría con otro.';
        }

        //Y que el JavaScript siga LEYENDO el del servidor: si deja de hacerlo, el nombre configurado no llegaría.
        if (!str_contains($js, 'frontConfigurationsFromBackend.sessionTokenName')) {
            $failures[] = $jsFile . ' — ya no lee «sessionTokenName» de las configuraciones del frente: el nombre'
                . ' configurado en el servidor no llegaría al navegador.';
        }
        if (!str_contains((string) @file_get_contents(basepath('app/config/final-configurations.php')), "add_to_front_configurations('sessionTokenName'")) {
            $failures[] = 'app/config/final-configurations.php — ya no inyecta «sessionTokenName»: el navegador se'
                . ' quedaría con su valor de último recurso.';
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m nombre de la sesión: «" . (string) $phpDefault . "» por defecto en los dos lados, y el JavaScript lo recibe del servidor.");
        }

        return $failures;
    }

    /**
     * Suites y tareas que no cargaron al arrancar (LoadFailures): se saltaron para no tumbar bin/cli, y aquí fallan.
     *
     * @return string[]
     */
    protected static function checkBootLoadFailures(): array
    {
        $failures = [];
        foreach (LoadFailures::all() as $failure) {
            $failures[] = "{$failure['type']}: no se cargó " . LoadFailures::describe($failure);
        }

        //Canario (LEY 15): sin fallos, se dice cuánto se cargó. Cero suites o cero tareas es que no se miró nada.
        $suites = LoadFailures::loadedCount(LoadFailures::TYPE_SUITE);
        $tasks = LoadFailures::loadedCount(LoadFailures::TYPE_TASK);
        if ($suites === 0 || $tasks === 0) {
            $failures[] = "{$suites} suite(s) y {$tasks} tarea(s) cargadas; con cero, la carga no pasó por LoadFailures y la comprobación no miró nada";
        }
        echoTerminal("\e[94mINFO:\e[39m arranque: {$suites} archivo(s) de suite y {$tasks} de tarea cargados; " . count(LoadFailures::all()) . " sin cargar.");

        return $failures;
    }

    /**
     * Ningún mensaje de excepción llega a una respuesta salvo lo declarado (P56).
     *
     * Un sitio es un `$x->getMessage()` cuyo valor va a setMessage(), a setValue() o a una clave 'message'/'error'.
     * Se identifica por archivo y por los tipos del catch que declara `$x` ('-' si no hay catch): sin número de línea,
     * que se mueve con cada cambio. La lista es un multiconjunto y cuadra en los dos sentidos.
     *
     * @return string[]
     */
    protected static function checkExceptionMessages(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);

        //Canario: los tres destinos, dentro de un catch, se ven; y el catch se lee.
        $sembrado = self::exceptionMessageSites("<?php\ntry{}catch(\\PDOException \$e){ \$r->setMessage(\$e->getMessage()); \$r->setValue('x', \$e->getMessage()); return ['error' => \$e->getMessage()]; }\n\$y = \$e->getMessage();\n");
        $canarioVivo = count($sembrado) === 3 && $sembrado[0]['exception'] === '\\PDOException';
        if (!$canarioVivo) {
            return ['canario muerto: el tokenizador no ve los sitios sembrados o no lee su catch: la comprobación no miró nada'];
        }

        $registro = json_decode((string) @file_get_contents($root . '/' . self::EXCEPTION_MESSAGE_DECLARED_RELATIVE_PATH), true);
        $declarados = is_array($registro) && is_array($registro['sites'] ?? null) ? $registro['sites'] : null;
        if ($declarados === null) {
            return ['no se pudo leer ' . self::EXCEPTION_MESSAGE_DECLARED_RELATIVE_PATH . ': la comprobación no miró nada'];
        }

        $failures = [];
        $pendientes = [];
        foreach ($declarados as $i => $sitio) {
            $archivo = is_array($sitio) ? ($sitio['file'] ?? null) : null;
            $excepcion = is_array($sitio) ? ($sitio['exception'] ?? null) : null;
            $clase = is_array($sitio) ? ($sitio['class'] ?? null) : null;
            if (!is_string($archivo) || !is_string($excepcion) || !in_array($clase, self::EXCEPTION_MESSAGE_CLASSES, true)) {
                $failures[] = self::EXCEPTION_MESSAGE_DECLARED_RELATIVE_PATH . ": la entrada {$i} no tiene file, exception y una clase válida (" . implode('|', self::EXCEPTION_MESSAGE_CLASSES) . ')';
                continue;
            }
            $pendientes["{$archivo}|{$excepcion}"] = ($pendientes["{$archivo}|{$excepcion}"] ?? 0) + 1;
        }

        //Universo: src/app sin vendor, logs ni las pruebas.
        $archivos = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $p = str_replace('\\', '/', (string) $file->getPathname());
            if ($file->isFile() && str_ends_with($p, '.php') && mb_strpos($p, '/vendor/') === false && mb_strpos($p, '/logs/') === false
                && mb_strpos($p, '/system-controllers/local-tests/') === false) {
                $archivos[] = $p;
            }
        }

        $vistos = 0;
        foreach ($archivos as $archivo) {
            $contenido = (string) file_get_contents($archivo);
            if (mb_strpos($contenido, 'getMessage') === false) {
                continue;
            }
            $relativo = mb_substr($archivo, mb_strlen($root) + 1);
            foreach (self::exceptionMessageSites($contenido) as $sitio) {
                $vistos++;
                $clave = "{$relativo}|{$sitio['exception']}";
                if (($pendientes[$clave] ?? 0) > 0) {
                    $pendientes[$clave]--;
                } else {
                    $failures[] = "{$relativo}:{$sitio['line']}: el mensaje de una excepción ({$sitio['exception']}) va a la respuesta sin declararse; responde con CustomSlimErrorHandler::genericMessage(log_exception(\$e)) o decláralo en " . self::EXCEPTION_MESSAGE_DECLARED_RELATIVE_PATH;
                }
            }
        }
        foreach ($pendientes as $clave => $sobran) {
            if ($sobran > 0) {
                [$archivo, $excepcion] = explode('|', $clave, 2);
                $failures[] = self::EXCEPTION_MESSAGE_DECLARED_RELATIVE_PATH . ": {$sobran} declaración(es) de más para {$archivo} ({$excepcion}); la lista solo encoge";
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m mensajes de excepción: " . count($archivos) . " archivo(s) en el universo (src/app, sin vendor, logs ni local-tests); {$vistos} sitio(s) que llegan a una respuesta, todos declarados (" . count($declarados) . ').');
        }
        return $failures;
    }

    /**
     * Los sitios de un código PHP donde `$x->getMessage()` va a setMessage(), setValue() o una clave 'message'/'error'.
     *
     * @param string $code
     * @return array<int,array{line:int,exception:string}>
     */
    protected static function exceptionMessageSites(string $code): array
    {
        $t = token_get_all($code);
        $n = count($t);
        $txt = fn(int $i): string => is_array($t[$i]) ? $t[$i][1] : $t[$i];
        $salta = function (int $i, int $dir) use ($t, $n): int {
            do {
                $i += $dir;
            } while ($i >= 0 && $i < $n && is_array($t[$i]) && in_array($t[$i][0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true));
            return $i;
        };
        $sitios = [];
        for ($i = 0; $i < $n; $i++) {
            if (!is_array($t[$i]) || $t[$i][0] !== \T_STRING || $t[$i][1] !== 'getMessage') {
                continue;
            }
            $flecha = $salta($i, -1);
            if ($flecha < 0 || $txt($flecha) !== '->') {
                continue;
            }
            $variable = $salta($flecha, -1);
            $nombre = $variable >= 0 ? $txt($variable) : '';
            $profundidad = 0;
            $funciones = [];
            $claveArray = null;
            for ($j = $variable - 1; $j >= 0; $j--) {
                $x = $txt($j);
                if ($x === ')') {
                    $profundidad++;
                } elseif ($x === '(') {
                    if ($profundidad === 0) {
                        $funciones[] = $txt($salta($j, -1));
                    } else {
                        $profundidad--;
                    }
                } elseif (($x === ';' || $x === '{' || $x === '}') && $profundidad === 0) {
                    break;
                } elseif ($x === '=>' && $profundidad === 0 && $claveArray === null) {
                    $claveArray = trim($txt($salta($j, -1)), "'\"");
                }
            }
            if (!in_array('setMessage', $funciones, true) && !in_array('setValue', $funciones, true) && !in_array($claveArray, ['message', 'error'], true)) {
                continue;
            }
            $excepcion = '-';
            for ($j = $i; $j >= 0; $j--) {
                if (is_array($t[$j]) && $t[$j][0] === \T_CATCH) {
                    $k = $j;
                    $tipos = '';
                    while ($k + 1 < $n && $txt($k) !== ')') {
                        $k++;
                        $tipos .= $txt($k);
                    }
                    if ($nombre !== '' && str_contains($tipos, $nombre)) {
                        $excepcion = trim(str_replace($nombre, '', rtrim($tipos, ')')), '( ');
                        $excepcion = (string) preg_replace('/\s*\|\s*/', ' | ', $excepcion);
                        break;
                    }
                }
            }
            $sitios[] = ['line' => (int) $t[$i][2], 'exception' => $excepcion];
        }
        return $sitios;
    }

    /**
     * get_route('nombre-literal') está vetado (P36): se pide X::routeName('sufijo'). Por tokens, nunca por texto.
     *
     * @return string[]
     */
    protected static function checkGetRouteLiterals(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);

        //Canario de dos caras: ve una llamada literal sembrada y NO cuenta la de un comentario.
        $sembrado = self::getRouteCalls("<?php\necho get_route('zz-canario', []);\n// get_route('zz-comentario')\n\$x = get_route(\$nombre);\n");
        $canarioVivo = count($sembrado) === 2 && $sembrado[0]['name'] === 'zz-canario' && $sembrado[1]['name'] === null;
        $definicion = str_contains((string) @file_get_contents($repoRoot . '/app/core/AppHelpers.php'), 'function get_route(');
        if (!$canarioVivo || !$definicion) {
            return ['canario muerto: el tokenizador no ve la llamada sembrada, cuenta un comentario, o AppHelpers.php ya no define get_route(): la comprobación no miró nada'];
        }

        $registro = json_decode((string) @file_get_contents($root . '/' . self::GET_ROUTE_ALLOWED_RELATIVE_PATH), true);
        $permitidas = is_array($registro) && is_array($registro['allowed'] ?? null) ? $registro['allowed'] : null;
        if ($permitidas === null) {
            return ['no se pudo leer ' . self::GET_ROUTE_ALLOWED_RELATIVE_PATH . ': la comprobación no miró nada'];
        }

        //Universo: src/app y src/index.php, sin vendor, logs ni las pruebas (comparan contra la URL real a propósito).
        $archivos = [$repoRoot . '/index.php'];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $p = str_replace('\\', '/', (string) $file->getPathname());
            if ($file->isFile() && str_ends_with($p, '.php') && mb_strpos($p, '/vendor/') === false && mb_strpos($p, '/logs/') === false
                && mb_strpos($p, '/system-controllers/local-tests/') === false) {
                $archivos[] = $p;
            }
        }

        $failures = [];
        $usadas = [];
        $literales = 0;
        $conExpresion = 0;
        foreach ($archivos as $archivo) {
            $contenido = (string) file_get_contents($archivo);
            if (mb_strpos($contenido, 'get_route') === false) {
                continue;
            }
            foreach (self::getRouteCalls($contenido) as $llamada) {
                if ($llamada['name'] === null) {
                    $conExpresion++;
                    continue;
                }
                $literales++;
                $sitio = mb_substr($archivo, mb_strlen($root) + 1) . ':' . $llamada['line'];
                if (array_key_exists($llamada['name'], $permitidas)) {
                    $usadas[$llamada['name']] = true;
                } else {
                    $failures[] = "{$sitio}: get_route('{$llamada['name']}') con nombre literal; usa X::routeName('sufijo') del controlador que la registra";
                }
            }
        }
        foreach (array_keys($permitidas) as $nombre) {
            if (!array_key_exists((string) $nombre, $usadas)) {
                $failures[] = self::GET_ROUTE_ALLOWED_RELATIVE_PATH . ": `{$nombre}` ya no aparece en ninguna llamada; la lista solo encoge";
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m get_route(): " . count($archivos) . " archivo(s) en el universo (src/app y src/index.php, sin vendor, logs ni local-tests); {$literales} con nombre literal, todas en la lista (" . count($permitidas) . " nombre(s)); {$conExpresion} con variable o expresión, que no se juzgan.");
        }
        return $failures;
    }

    /**
     * 50. Nadie pregunta ni avisa con el diálogo del navegador (confirm, alert), con la pregunta de iziToast ni con un
     * toast de Fomantic con botones (la clave de las acciones dentro de la llamada al toast) en src/app ni src/statics (sin vendor,
     * plugins de terceros ni .min.js). Este archivo escribe esas formas partidas para no casar consigo mismo. Se pregunta
     * con confirmAction() y se avisa con successMessage()/errorMessage(). Lo permitido, por archivo y con su número exacto.
     * Las vistas de src/app/classes/MySpace/Views/manual/ quedan fuera: las genera bin/manual desde la prosa, que puede
     * nombrar un diálogo sin llamarlo; lo que se corrige es el .md, nunca la vista.
     *
     * @return string[]
     */
    protected static function checkBrowserDialogs(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);
        $patron = '/(?<![\w.$])(?:window\.)?(?:confirm|alert)\s*\(|iziToast\.question/';

        //Canario: ve las tres formas sembradas y no confunde confirmAction con confirm. Partidas, para no casar aquí.
        $sembrado = 'window.conf' . "irm('a'); al" . "ert('b'); iziToast" . '.question({}); confirmAction({}); x.alertBox(1);';
        if (preg_match_all($patron, $sembrado) !== 3) {
            return ['canario muerto: el patrón no ve las tres formas sembradas, o confunde confirmAction(: la comprobación no miró nada'];
        }
        //Y la pregunta con un toast: una con botones (aunque un texto lleve paréntesis o la palabra) y un aviso sin ellos.
        $toastSembrado = '$.to' . "ast({ message: 'x (y)', act" . "ions: [{ text: 'Sí' }] }); $('body').to" . "ast({ message: 'actions: no' });";
        if (self::countToastQuestions($toastSembrado) !== 1) {
            return ['canario muerto: no se distingue un toast con botones de un aviso: la comprobación no miró nada'];
        }
        if (!is_dir($root . '/.git')) {
            echoTerminal("\e[94mINFO:\e[39m diálogos del navegador: sin .git no hay universo que medir; no se comprueba.");
            return [];
        }

        $registro = json_decode((string) @file_get_contents($root . '/' . self::BROWSER_DIALOGS_ALLOWED_RELATIVE_PATH), true);
        $permitidos = is_array($registro) && is_array($registro['permitidos'] ?? null) ? $registro['permitidos'] : null;
        if ($permitidos === null) {
            return ['no se pudo leer ' . self::BROWSER_DIALOGS_ALLOWED_RELATIVE_PATH . ': la comprobación no miró nada'];
        }

        $archivos = 0;
        $vistasDelManual = 0;
        $encontrados = [];
        foreach (self::nulSeparated('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -z --cached --others --exclude-standard -- src/app src/statics') as $relativo) {
            if (preg_match('/\.(js|php|ts)$/', $relativo) !== 1 || str_starts_with($relativo, 'src/vendor/') || str_starts_with($relativo, 'src/statics/plugins/')
                || str_ends_with($relativo, '.min.js') || str_contains($relativo, '/node_modules/') || !is_file($root . '/' . $relativo)) {
                continue;
            }
            if (str_starts_with($relativo, 'src/app/classes/MySpace/Views/manual/')) {
                $vistasDelManual++;
                continue;
            }
            $archivos++;
            $texto = (string) file_get_contents($root . '/' . $relativo);
            $veces = (int) preg_match_all($patron, $texto) + self::countToastQuestions($texto);
            if ($veces > 0) {
                $encontrados[$relativo] = $veces;
            }
        }

        $failures = [];
        foreach ($encontrados as $relativo => $veces) {
            $permitidas = is_array($permitidos[$relativo] ?? null) ? (int) ($permitidos[$relativo]['apariciones'] ?? 0) : 0;
            if ($veces !== $permitidas) {
                $failures[] = "{$relativo}: {$veces} diálogo(s) del navegador o pregunta(s) de iziToast o con toast (permitidas: {$permitidas}); pregunta con confirmAction() y avisa con successMessage()/errorMessage()";
            }
        }
        foreach ($permitidos as $relativo => $entrada) {
            if (!array_key_exists((string) $relativo, $encontrados)) {
                $failures[] = self::BROWSER_DIALOGS_ALLOWED_RELATIVE_PATH . ": `{$relativo}` ya no tiene ninguna; quítala de la lista";
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m diálogos del navegador: {$archivos} archivo(s) .js/.php/.ts en src/app y src/statics (sin vendor, plugins de terceros ni .min.js); "
                . array_sum($encontrados) . ' aparición(es) en ' . count($encontrados) . " archivo(s), todas declaradas, {$vistasDelManual} vista(s) generadas del manual fuera (las genera bin/manual desde la prosa).");
        }
        return $failures;
    }

    /**
     * Cuántas llamadas al toast de Fomantic llevan la clave de las acciones dentro: un toast con botones es una pregunta. Recorre cada llamada
     * hasta su paréntesis de cierre, saltando lo que va entre comillas, para que un texto no la corte ni la alargue.
     *
     * @param string $text
     * @return int
     */
    protected static function countToastQuestions(string $text): int
    {
        $questions = 0;
        $offset = 0;
        while (preg_match('/\.toast\s*\(/', $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1] + strlen($match[0][0]);
            $depth = 1;
            $quote = null;
            $length = strlen($text);
            $i = $start;
            while ($i < $length && $depth > 0) {
                $char = $text[$i];
                if ($quote !== null) {
                    if ($char === '\\') {
                        $i++;
                    } elseif ($char === $quote) {
                        $quote = null;
                    }
                } elseif ($char === '"' || $char === "'" || $char === '`') {
                    $quote = $char;
                } elseif ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth--;
                }
                $i++;
            }
            $call = (string) preg_replace('/([\'"`])(?:\\\\.|(?!\1).)*\1/s', '""', substr($text, $start, $i - $start));
            if (preg_match('/\bactions\s*:/', $call) === 1) {
                $questions++;
            }
            $offset = $i;
        }
        return $questions;
    }

    /**
     * 49. Lo global solo crece si se declara global (criterio del PO, 2026-10-14). Todo archivo de las carpetas globales
     * está en el artefacto, «pendiente de auditar» o «global» con su motivo; un archivo nuevo sin declarar falla, y una
     * entrada sin archivo también, para que la lista no mienta. Mira lo versionado y lo nuevo que git no ignora: un
     * archivo recién creado cuenta aunque aún no se haya añadido al índice.
     *
     * @return string[]
     */
    protected static function checkGlobalFilesDeclared(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);
        if (!is_dir($root . '/.git')) {
            echoTerminal("\e[94mINFO:\e[39m lo global: sin .git no hay universo que medir; no se comprueba.");
            return [];
        }

        $registro = json_decode((string) @file_get_contents($root . '/' . self::GLOBAL_FILES_RELATIVE_PATH), true);
        $declarados = is_array($registro) && is_array($registro['archivos'] ?? null) ? $registro['archivos'] : null;
        if ($declarados === null) {
            return ['no se pudo leer ' . self::GLOBAL_FILES_RELATIVE_PATH . ': la comprobación no miró nada'];
        }

        $carpetas = implode(' ', array_map('escapeshellarg', self::GLOBAL_FOLDERS));
        $universo = [];
        foreach (self::nulSeparated('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -z --cached --others --exclude-standard -- ' . $carpetas) as $relativo) {
            if (is_file($root . '/' . $relativo)) {
                $universo[$relativo] = true;
            }
        }
        //Canario: cada carpeta aporta algo. Un universo vacío diría «nada nuevo» sin haber mirado.
        foreach (self::GLOBAL_FOLDERS as $carpeta) {
            if (count(array_filter(array_keys($universo), fn (string $f): bool => str_starts_with($f, $carpeta))) === 0) {
                return ["canario muerto: git no lista ningún archivo en {$carpeta}; la comprobación no miró nada"];
            }
        }

        $failures = [];
        $pendientes = 0;
        $globales = 0;
        foreach (array_keys($universo) as $relativo) {
            if (!array_key_exists($relativo, $declarados)) {
                $failures[] = "{$relativo}: archivo nuevo en lo global: muévelo a su módulo o declaralo global con su motivo en " . self::GLOBAL_FILES_RELATIVE_PATH;
            }
        }
        foreach ($declarados as $relativo => $entrada) {
            $relativo = (string) $relativo;
            if (!array_key_exists($relativo, $universo)) {
                $failures[] = self::GLOBAL_FILES_RELATIVE_PATH . ": `{$relativo}` ya no existe; quítala de la lista";
                continue;
            }
            $estado = is_array($entrada) ? ($entrada['estado'] ?? null) : null;
            $motivo = is_array($entrada) ? trim((string) ($entrada['motivo'] ?? '')) : '';
            if ($estado === 'pendiente de auditar') {
                $pendientes++;
            } elseif ($estado === 'global' && $motivo !== '') {
                $globales++;
            } else {
                $failures[] = self::GLOBAL_FILES_RELATIVE_PATH . ": `{$relativo}` necesita estado «pendiente de auditar», o «global» con su motivo";
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m lo global: " . count($universo) . ' archivo(s) en ' . implode(', ', self::GLOBAL_FOLDERS)
                . " (versionados y nuevos que git no ignora); {$pendientes} pendiente(s) de auditar y {$globales} declarado(s) global(es), todos en la lista.");
        }
        return $failures;
    }

    /**
     * 51. Toda vista PHP con su propio <head> emite <meta name="front-configurations"> o está declarada, con su motivo, en
     * HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH. Sin esa meta el JavaScript no recibe el nombre de la sesión y cae a
     * JWTAuth: con otro nombre configurado, la página de acceso dejaba entrar y el panel devolvía al login (H12).
     *
     * @return string[]
     */
    protected static function checkHeadsEmitFrontConfigurations(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);
        if (!is_dir($root . '/.git')) {
            echoTerminal("\e[94mINFO:\e[39m cabeceras: sin .git no hay universo que medir; no se comprueba.");
            return [];
        }
        $registro = json_decode((string) @file_get_contents($root . '/' . self::HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH), true);
        $declaradas = is_array($registro) && is_array($registro['archivos'] ?? null) ? $registro['archivos'] : null;
        if ($declaradas === null) {
            return ['no se pudo leer ' . self::HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH . ': la comprobación no miró nada'];
        }

        //El universo: las vistas (Views/, view/, system-views/) de src/app que abren su propio <head>.
        $conCabecera = [];
        foreach (self::nulSeparated('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -z --cached --others --exclude-standard -- src/app') as $relativo) {
            if (!str_ends_with($relativo, '.php') || preg_match('#/(Views|view|system-views)/#', $relativo) !== 1 || !is_file($root . '/' . $relativo)) {
                continue;
            }
            $contenido = (string) file_get_contents($root . '/' . $relativo);
            if (preg_match('/<head[\s>]/i', $contenido) === 1) {
                $conCabecera[$relativo] = str_contains($contenido, 'name="front-configurations"');
            }
        }
        //Canario: la página de acceso es una vista con su propio <head>. Si no aparece, el universo no miró nada.
        $canario = 'src/app/classes/PiecesPHP/UserSystem/Views/usuarios/login.php';
        if (!array_key_exists($canario, $conCabecera)) {
            return ["canario muerto: {$canario} no está entre las vistas con <head>; la comprobación no miró nada"];
        }

        $failures = [];
        foreach ($conCabecera as $relativo => $emite) {
            if (!$emite && !array_key_exists($relativo, $declaradas)) {
                $failures[] = "{$relativo}: tiene su propio <head> y no emite <meta name=\"front-configurations\">; sin ella el JavaScript no sabe el nombre de la sesión. Añádela (como view/panel/layout/header.php) o declárala con su motivo en " . self::HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH;
            }
        }
        foreach ($declaradas as $relativo => $motivo) {
            $relativo = (string) $relativo;
            if (!array_key_exists($relativo, $conCabecera)) {
                $failures[] = self::HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH . ": `{$relativo}` ya no es una vista con <head>; quítala de la lista";
            } elseif ($conCabecera[$relativo]) {
                $failures[] = self::HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH . ": `{$relativo}` ya emite la meta; quítala de la lista";
            } elseif (!is_string($motivo) || trim($motivo) === '') {
                $failures[] = self::HEAD_WITHOUT_FRONT_CONFIGURATIONS_RELATIVE_PATH . ": `{$relativo}` necesita su motivo";
            }
        }

        if (count($failures) === 0) {
            $emiten = count(array_filter($conCabecera));
            echoTerminal("\e[94mINFO:\e[39m cabeceras: " . count($conCabecera) . " vista(s) con su propio <head>; {$emiten} emiten el nombre de la sesión y " . (count($conCabecera) - $emiten) . ' están declaradas sin ella, con su motivo.');
        }
        return $failures;
    }

    /**
     * 48 (ADR 0061 §8 y §10). Toda llamada a Sealed::seal()/open() lleva como propósito una CONSTANTE con nombre cuyo
     * valor está en EncryptedDataRegistry; un literal o una variable no se aceptan, porque no se pueden auditar. Y
     * BaseHashEncryption::obfuscate()/deobfuscate() solo en OBFUSCATION_ALLOWED: ofuscar no protege un secreto.
     *
     * @return string[]
     */
    protected static function checkSealedPurposes(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);

        //Canario de dos caras: ve el propósito constante, marca el literal, la ofuscación y NO cuenta un comentario.
        $sembrado = self::cryptoCalls("<?php\nnamespace Zz;\nuse PiecesPHP\\Core\\Crypto\\Sealed;\nSealed::seal(\$a, Sealed::PURPOSE_TOTP_SECRET);\nSealed::open(\$b, 'zz-literal');\n// Sealed::seal(\$c, 'zz-comentario');\n\\PiecesPHP\\Core\\BaseHashEncryption::obfuscate('a', 'b');\n");
        $canarioVivo = count($sembrado) === 3
            && $sembrado[0]['kind'] === 'sealed' && $sembrado[0]['purpose'] === \PiecesPHP\Core\Crypto\Sealed::PURPOSE_TOTP_SECRET
            && $sembrado[1]['kind'] === 'sealed' && $sembrado[1]['purpose'] === null
            && $sembrado[2]['kind'] === 'obfuscate';
        if (!$canarioVivo) {
            return ['canario muerto: el tokenizador no ve las llamadas sembradas de Sealed y de la ofuscación, o cuenta un comentario: la comprobación no miró nada'];
        }

        $declared = \PiecesPHP\Core\Crypto\EncryptedDataRegistry::purposes();
        $archivos = [$repoRoot . '/index.php'];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $path = str_replace('\\', '/', (string) $file->getPathname());
            if ($file->isFile() && str_ends_with($path, '.php') && mb_strpos($path, '/vendor/') === false && mb_strpos($path, '/logs/') === false
                && mb_strpos($path, '/system-controllers/local-tests/') === false) {
                $archivos[] = $path;
            }
        }

        $failures = [];
        $sealedCalls = 0;
        $obfuscating = [];
        $cloneObfuscation = self::cloneBaseline()['obfuscation'];
        $cloneSeen = [];
        foreach ($archivos as $archivo) {
            $contenido = (string) file_get_contents($archivo);
            if (mb_strpos($contenido, 'Sealed') === false && mb_strpos($contenido, 'obfuscate') === false) {
                continue;
            }
            $relativo = mb_substr($archivo, mb_strlen($root) + 1);
            foreach (self::cryptoCalls($contenido) as $llamada) {
                $sitio = "{$relativo}:{$llamada['line']}";
                if ($llamada['kind'] === 'obfuscate') {
                    $obfuscating[$relativo] = true;
                    $method = self::methodAtLine($contenido, (int) $llamada['line']);
                    if ($method !== null && array_key_exists($method, $cloneObfuscation)) {
                        $cloneSeen[$method] = true;
                        continue;
                    }
                    if (!array_key_exists($relativo, self::OBFUSCATION_ALLOWED)) {
                        $failures[] = "{$sitio}: ofusca fuera de la lista" . ($method !== null ? " ({$method})" : '')
                            . '; un secreto va con Crypto\\Sealed y un propósito declarado. En un proyecto, se declara en «obfuscation» de ' . self::CLONE_BASELINE_RELATIVE_PATH;
                    }
                    continue;
                }
                $sealedCalls++;
                if ($llamada['purpose'] === null && array_key_exists($relativo, self::SEALED_FROM_REGISTRY)) {
                    continue;
                }
                if ($llamada['purpose'] === null) {
                    $failures[] = "{$sitio}: Sealed con un propósito que no es una constante con nombre: no se puede auditar";
                } elseif (!in_array($llamada['purpose'], $declared, true)) {
                    $failures[] = "{$sitio}: Sealed con el propósito «{$llamada['purpose']}», que no está en EncryptedDataRegistry";
                }
            }
        }
        foreach (array_keys(self::OBFUSCATION_ALLOWED) as $permitido) {
            if (!array_key_exists($permitido, $obfuscating)) {
                $failures[] = "OBFUSCATION_ALLOWED: {$permitido} ya no ofusca; la lista solo encoge";
            }
        }
        foreach (array_keys($cloneObfuscation) as $declarado) {
            if (!array_key_exists($declarado, $cloneSeen)) {
                $failures[] = self::CLONE_BASELINE_RELATIVE_PATH . ": {$declarado} figura en «obfuscation» y ya no ofusca; retira la entrada";
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m cifrado: " . count($archivos) . " archivo(s) en el universo (src/app y src/index.php, sin vendor, logs ni local-tests); {$sealedCalls} llamada(s) a Sealed, todas con un propósito declarado (" . count($declared) . '); ' . count($obfuscating) . ' archivo(s) que ofuscan, todos en la lista.');
        }
        return $failures;
    }

    /**
     * La clase y el método (`Espacio\Clase::método`) que contienen una línea de un código PHP, o null si la línea no está dentro
     * de un método de una clase. Por tokens, siguiendo las llaves.
     *
     * @param string $code
     * @param int $line
     * @return string|null
     */
    protected static function methodAtLine(string $code, int $line): ?string
    {
        $tokens = token_get_all($code);
        $namespace = '';
        $depth = 0;
        $stack = [];
        $pending = null;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $tokenLine = is_array($token) ? $token[2] : null;
            if ($tokenLine !== null && $tokenLine >= $line) {
                break;
            }
            if (is_array($token)) {
                if ($token[0] === \T_NAMESPACE) {
                    $name = '';
                    for ($j = $i + 1; $j < $count && $tokens[$j] !== ';' && $tokens[$j] !== '{'; $j++) {
                        $name .= is_array($tokens[$j]) ? trim($tokens[$j][1]) : '';
                    }
                    $namespace = $name;
                } elseif (in_array($token[0], [\T_CLASS, \T_TRAIT, \T_INTERFACE, \T_ENUM], true) || $token[0] === \T_FUNCTION) {
                    for ($j = $i + 1; $j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [\T_WHITESPACE, \T_COMMENT], true); $j++) {
                    }
                    if (is_array($tokens[$j] ?? null) && $tokens[$j][0] === \T_STRING) {
                        $pending = [$token[0] === \T_FUNCTION ? 'function' : 'class', $tokens[$j][1]];
                    } elseif ($tokens[$j] === '&' && is_array($tokens[$j + 1] ?? null) && $tokens[$j + 1][0] === \T_STRING) {
                        $pending = ['function', $tokens[$j + 1][1]];
                    }
                } elseif (in_array($token[0], [\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $depth++;
                }
                continue;
            }
            if ($token === ';' && $pending !== null && $pending[0] === 'function') {
                $pending = null;
            } elseif ($token === '{') {
                $depth++;
                if ($pending !== null) {
                    $stack[] = [$pending[0], $pending[1], $depth];
                    $pending = null;
                }
            } elseif ($token === '}') {
                while ($stack !== [] && end($stack)[2] >= $depth) {
                    array_pop($stack);
                }
                $depth--;
            }
        }
        $class = null;
        $method = null;
        foreach ($stack as [$kind, $name]) {
            if ($kind === 'class') {
                $class = $name;
                $method = null;
            } elseif ($class !== null && $method === null) {
                $method = $name;
            }
        }
        return $class !== null && $method !== null ? ($namespace !== '' ? $namespace . '\\' : '') . $class . '::' . $method : null;
    }

    /**
     * Las llamadas a Sealed::seal()/open() y a la ofuscación de un código PHP. En las de Sealed, el valor del
     * propósito si el segundo argumento es una constante de clase que se resuelve; null si es otra cosa.
     *
     * @param string $code
     * @return array<int,array{line:int,kind:string,purpose:string|null}>
     */
    protected static function cryptoCalls(string $code): array
    {
        $tokens = array_values(array_filter(token_get_all($code), fn ($t) => !is_array($t) || !in_array($t[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)));
        $namespace = '';
        $uses = [];
        $class = null;
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === \T_NAMESPACE && is_array($tokens[$i + 1] ?? null)) {
                $namespace = ltrim((string) $tokens[$i + 1][1], '\\');
            }
            if (is_array($token) && $token[0] === \T_USE && is_array($tokens[$i + 1] ?? null) && in_array($tokens[$i + 1][0], [\T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_STRING], true)) {
                $full = ltrim((string) $tokens[$i + 1][1], '\\');
                $alias = is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === \T_AS && is_array($tokens[$i + 3] ?? null) ? (string) $tokens[$i + 3][1] : substr((string) strrchr('\\' . $full, '\\'), 1);
                $uses[$alias] = $full;
            }
            if (is_array($token) && $token[0] === \T_CLASS && $class === null && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === \T_STRING) {
                $class = ($namespace !== '' ? $namespace . '\\' : '') . $tokens[$i + 1][1];
            }
        }
        $resolve = function (string $name) use ($namespace, $uses, $class): ?string {
            if (in_array(strtolower($name), ['self', 'static'], true)) {
                return $class;
            }
            if (str_starts_with($name, '\\')) {
                return ltrim($name, '\\');
            }
            $first = explode('\\', $name)[0];
            if (array_key_exists($first, $uses)) {
                return $uses[$first] . substr($name, strlen($first));
            }
            return ($namespace !== '' ? $namespace . '\\' : '') . $name;
        };

        $calls = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || !in_array($token[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $short = substr((string) strrchr('\\' . $token[1], '\\'), 1);
            $double = $tokens[$i + 1] ?? null;
            $method = $tokens[$i + 2] ?? null;
            $paren = $tokens[$i + 3] ?? null;
            if (!is_array($double) || $double[0] !== \T_DOUBLE_COLON || !is_array($method) || $method[0] !== \T_STRING || $paren !== '(') {
                continue;
            }
            if ($short === 'BaseHashEncryption' && in_array($method[1], ['obfuscate', 'deobfuscate'], true)) {
                $calls[] = ['line' => (int) $token[2], 'kind' => 'obfuscate', 'purpose' => null];
                continue;
            }
            if ($short !== 'Sealed' || !in_array($method[1], ['seal', 'open'], true)) {
                continue;
            }
            //El segundo argumento: lo que hay entre la primera coma de nivel 0 y la siguiente o el paréntesis que cierra.
            $depth = 0;
            $argument = [];
            $index = 0;
            for ($j = $i + 4; $j < count($tokens); $j++) {
                $t = $tokens[$j];
                if (in_array($t, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif (in_array($t, [')', ']', '}'], true)) {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                } elseif ($t === ',' && $depth === 0) {
                    $index++;
                    if ($index > 1) {
                        break;
                    }
                    continue;
                }
                if ($index === 1) {
                    $argument[] = $t;
                }
            }
            $purpose = null;
            if (count($argument) === 3 && is_array($argument[0]) && is_array($argument[1]) && $argument[1][0] === \T_DOUBLE_COLON && is_array($argument[2]) && $argument[2][0] === \T_STRING) {
                $owner = $resolve((string) $argument[0][1]);
                $constant = $owner !== null ? $owner . '::' . $argument[2][1] : null;
                $value = $constant !== null && defined($constant) ? constant($constant) : null;
                $purpose = is_string($value) ? $value : null;
            }
            $calls[] = ['line' => (int) $token[2], 'kind' => 'sealed', 'purpose' => $purpose];
        }
        return $calls;
    }

    /**
     * 67. Las listas de tipos de `UsersModel` (`TYPES_*` y `ARE_AUTO_APPROVAL`) son alias en desuso de los tipos de
     * fábrica (ADR 0078): en `src/app` se lee `UserTypes`. Por tokens, nunca por texto. Fuera quedan `UsersModel.php`,
     * que las define, y `UserTypes.php`; en `local-tests/` vale la línea que prueba el alias a propósito, con la marca
     * `@alias-tipos-de-usuario` en un comentario de esa línea o de la anterior.
     *
     * @return string[]
     */
    protected static function checkUserTypeListReads(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);

        //Canario de tres caras: ve la lectura sembrada, no cuenta la de un comentario y sí ve la marca.
        $sembrado = self::userTypeListReads("<?php\n\$a = UsersModel::TYPES_USERS;\n// UsersModel::TYPES_USERS\n//@alias-tipos-de-usuario: prueba el alias\n\$b = \\PiecesPHP\\UserSystem\\ORM\\UsersModel::ARE_AUTO_APPROVAL;\n\$c = Otra::TYPES_USERS;\n");
        $canarioVivo = count($sembrado) === 2 && $sembrado[0]['name'] === 'TYPES_USERS' && !$sembrado[0]['marked']
            && $sembrado[1]['name'] === 'ARE_AUTO_APPROVAL' && $sembrado[1]['marked'];
        if (!$canarioVivo) {
            return ['canario muerto: el tokenizador no ve la lectura sembrada, cuenta un comentario o no ve la marca: la comprobación no miró nada'];
        }

        $excluidos = [
            $repoRoot . '/app/classes/PiecesPHP/UserSystem/ORM/UsersModel.php',
            $repoRoot . '/app/classes/PiecesPHP/UserSystem/UserTypes.php',
        ];
        $archivos = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $p = str_replace('\\', '/', (string) $file->getPathname());
            if ($file->isFile() && str_ends_with($p, '.php') && mb_strpos($p, '/vendor/') === false && mb_strpos($p, '/logs/') === false
                && !in_array($p, $excluidos, true)) {
                $archivos[] = $p;
            }
        }

        $failures = [];
        $marcadas = 0;
        foreach ($archivos as $archivo) {
            $contenido = (string) file_get_contents($archivo);
            if (mb_strpos($contenido, 'TYPES_') === false && mb_strpos($contenido, 'ARE_AUTO_APPROVAL') === false) {
                continue;
            }
            $enPruebas = mb_strpos($archivo, '/system-controllers/local-tests/') !== false;
            foreach (self::userTypeListReads($contenido) as $lectura) {
                if ($enPruebas && $lectura['marked']) {
                    $marcadas++;
                    continue;
                }
                $sitio = mb_substr($archivo, mb_strlen($root) + 1) . ':' . $lectura['line'];
                $failures[] = "{$sitio}: UsersModel::{$lectura['name']} es un alias en desuso de los tipos de fábrica; usa UserTypes";
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m listas de tipos de usuario: " . count($archivos) . " archivo(s) en el universo (src/app sin vendor ni logs, fuera UsersModel.php y UserTypes.php); 0 lecturas de UsersModel::TYPES_* o ARE_AUTO_APPROVAL; {$marcadas} en local-tests marcadas con @alias-tipos-de-usuario.");
        }
        return $failures;
    }

    /**
     * 68. `src/app/config/user-types.php` se aplica entero (con un error, el tipo afectado se queda en su última versión buena, y aquí cae), ningún tipo
     * retirado lo sigue asignando un módulo encendido y ningún tipo trae en `routes` una ruta solo de root (ADR 0090). Lo que solo conviene revisar (una prioridad desde 400, una
     * etiqueta o una descripción sin traducción a un idioma permitido) se imprime como aviso y no falla.
     *
     * @return string[]
     */
    protected static function checkUserTypesFile(): array
    {
        $failures = [];
        foreach (UserTypes::errors() as $error) {
            $failures[] = "src/app/config/user-types.php: {$error}; ese tipo no se aplica y se queda en su última versión buena (UserTypes::fallbacks())";
        }
        //Sin rutas registradas, rootOnlyRoutes() no puede mirar: eso es un fallo, no un verde.
        if (!is_array(get_routes())) {
            $failures[] = 'src/app/config/user-types.php: no hay rutas registradas, así que no se pudo comprobar si algún tipo trae en routes una ruta solo de root';
        }
        foreach (array_merge(UserTypes::moduleConflicts(), UserTypes::rootOnlyRoutes()) as $conflict) {
            $failures[] = "src/app/config/user-types.php: {$conflict}";
        }
        $warnings = array_merge(UserTypes::warnings(), UserTypes::missingTranslations(Config::get_allowed_langs()));
        foreach ($warnings as $warning) {
            echoTerminal("\e[33mAVISO:\e[39m tipos de usuario: {$warning}");
        }
        if ($failures === []) {
            $file = is_file(UserTypes::file()) ? 'src/app/config/user-types.php' : 'sin src/app/config/user-types.php';
            echoTerminal("\e[94mINFO:\e[39m tipos de usuario ({$file}): " . count(UserTypes::codes()) . ' con rol (' . implode(', ', UserTypes::codes()) . '), ' . count(UserTypes::retired()) . ' retirado(s), ' . count($warnings) . ' aviso(s).');
        }
        return $failures;
    }

    /**
     * Corre una comprobación que lanza procesos (exec()); sin exec() en este PHP, NO APLICA con su motivo y la tarea sigue
     * hasta su resumen (H508).
     *
     * @param string $check El número de la comprobación.
     * @param callable():array<mixed> $run
     * @return array<mixed>
     */
    private static function withShell(string $check, callable $run): array
    {
        return Shell::processes() ? $run() : self::withoutShell($check, []);
    }

    /**
     * Anuncia que una comprobación no aplica sin exec() y devuelve lo que vale como «sin resultado».
     *
     * @template T
     * @param string $check
     * @param T $empty
     * @return T
     */
    private static function withoutShell(string $check, mixed $empty): mixed
    {
        //Aparte de Distribution::announce(): lo que falta aquí es una función de PHP, no un archivo que no viaja.
        self::$withoutShell++;
        echoTerminal("\e[33m" . Shell::NOT_APPLICABLE . " {$check}: " . Shell::processesReason() . "\e[39m");
        return $empty;
    }

    /**
     * 74. El mapa del código cuadra con el framework vivo (ADR 0091, R1): para toda ruta registrada y todo tipo con rol, lo
     * que concede el modelo (PermissionModel) es lo que concede Roles::hasPermissions(); los canarios, fijados por símbolo,
     * siguen dando lo que dan; y la cobertura de rutas localizadas se imprime siempre y, en el repositorio, solo sube
     * (files/dev/atlas-coverage-baseline.json). En un clon la coherencia y los canarios aplican; el trinquete, no.
     *
     * @return string[]
     */
    protected static function checkAtlas(): array
    {
        $failures = [];
        $security = \PiecesPHP\Settings\Controllers\SettingsController::class . '::ROLES_SECURITY_AND_AI';
        $located = \PiecesPHP\Core\Atlas\RouteDeclarations::get()->located('configurations-system-security');
        //En la distribución, con su módulo apagado la ruta no se registra: los dos canarios de la constante no aplican (H716).
        $securityOff = self::canarySubjectOff('configurations-system-security');
        if ($securityOff !== null) {
            echoTerminal("INFO: 74 canarios de {$security}: NO APLICA, configurations-system-security es del módulo apagado {$securityOff}");
        } elseif (($located['roles']['symbol'] ?? null) !== $security) {
            $failures[] = "canario: configurations-system-security tendría que tomar sus roles de {$security}, y da " . var_export($located['roles']['symbol'] ?? null, true) . ': la declaración o su evaluación no miran';
        }
        $usersList = \PiecesPHP\Core\Atlas\PermissionModel::explain('users-list', \PiecesPHP\UserSystem\ORM\UsersModel::TYPE_USER_ADMIN_GRAL);
        $bySegment = array_filter($usersList['ways'] ?? [], fn(array $way): bool => $way['way'] === 'segmento' && ($way['segment'] ?? null) === 'administratives');
        if ($bySegment === []) {
            $failures[] = 'canario: users-list tendría que conceder a la administración general por el segmento administratives: el modelo no ve roles.php';
        }
        //En un clon, el proyecto puede añadir o quitar rutas con esa constante: allí basta con que la vea.
        $using = \PiecesPHP\Core\Atlas\Atlas::routesUsing($security);
        if ($securityOff === null && (Distribution::isDistribution() ? $using < 1 : $using !== 5)) {
            $failures[] = "canario: {$security} la usan " . (Distribution::isDistribution() ? 'al menos una ruta' : '5 rutas') . " y el mapa cuenta {$using}";
        }

        $coherence = \PiecesPHP\Core\Atlas\Atlas::coherence();
        if ($coherence['cells'] === 0) {
            $failures[] = 'la coherencia no comparó ninguna celda: sin rutas registradas o sin roles, no miró nada';
        }
        foreach ($coherence['mismatches'] as $cell) {
            $failures[] = "{$cell['route']} para el tipo {$cell['userType']}: el mapa dice " . ($cell['model'] ? 'concede' : 'no concede') . ' y Roles::hasPermissions() ' . ($cell['framework'] ? 'concede' : 'no concede');
        }

        $coverage = \PiecesPHP\Core\Atlas\RouteDeclarations::get()->coverage();
        $index = \PiecesPHP\Core\Atlas\TokenIndex::get()->stats();
        echoTerminal("INFO: 74 mapa del código: {$coverage['located']} de {$coverage['total']} rutas con declaración localizada; {$coverage['resolvedRoles']} con roles resueltos; {$coverage['withoutRoles']} sin roles declarados; " . count($coverage['notLocated']) . ' no localizadas: ' . implode(', ', $coverage['notLocated'])
            . ". Coherencia: {$coherence['cells']} celdas (ruta × tipo con rol), " . count($coherence['mismatches']) . " distintas. Índice: {$index['files']} archivos en {$index['milliseconds']} ms.");

        if (Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74])) {
            $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
            $baseline = json_decode((string) @file_get_contents($root . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true);
            $floor = is_array($baseline) && is_int($baseline['located'] ?? null) ? $baseline['located'] : null;
            if ($floor === null) {
                $failures[] = self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH . ' no se puede leer o no tiene «located»: sin línea base no hay trinquete (bin/censo-atlas --guardar)';
            } elseif ($coverage['located'] < $floor) {
                $failures[] = "la cobertura de rutas localizadas baja de {$floor} a {$coverage['located']}: una declaración dejó de unirse por valor (ver las no localizadas)";
            } elseif (($lost = array_values(array_diff($coverage['notLocated'], (array) ($baseline['notLocated'] ?? [])))) !== []) {
                //La cifra sola deja pasar un cambio de una por otra: la que se pierde se nombra.
                $failures[] = 'dejan de localizarse ' . implode(', ', $lost) . ' (la cifra no baja porque otras entraron)';
            } elseif ($coverage['located'] > $floor) {
                echoTerminal("\e[33mAVISO:\e[39m 74 la cobertura sube de {$floor} a {$coverage['located']}: sube la línea base con bin/censo-atlas --guardar en el commit que la sube.");
            }
        }
        return [...$failures, ...self::checkAtlasSymbols()];
    }

    /**
     * 74, R2a (ADR 0091): el índice de símbolos y el grafo de llamadas. El censo token a token cuadra con el índice archivo
     * a archivo (el 100 %); lo cargado de src/app cuadra con la reflexión (métodos y constantes); las constantes de R1
     * están en el índice con su línea; los canarios por símbolo dan lo que dan; y, en el repositorio, el porcentaje de
     * llamadas exactas solo sube (files/dev/atlas-coverage-baseline.json, «callsExactPercent»).
     *
     * @return string[]
     */
    protected static function checkAtlasSymbols(): array
    {
        $failures = [];
        $store = \PiecesPHP\Core\Atlas\AtlasStore::app();
        $census = \PiecesPHP\Core\Atlas\AtlasChecks::census($store);
        $graph = $store->graph();
        foreach (array_slice($census['mismatches'], 0, 20) as $mismatch) {
            $failures[] = "el índice de símbolos no cuadra con el censo: {$mismatch}";
        }
        if (array_sum($census['census']) === 0) {
            $failures[] = 'el censo de símbolos no contó nada: sin archivos de src/app, no miró nada';
        }
        foreach ($graph->unindexed() as $item) {
            $failures[] = "sin indexar: {$item['file']}:{$item['line']} ({$item['reason']})";
        }
        $reflection = \PiecesPHP\Core\Atlas\AtlasChecks::reflection($graph, basepath('app'));
        foreach (array_slice($reflection['mismatches'], 0, 20) as $mismatch) {
            $failures[] = "el índice de símbolos no cuadra con la reflexión: {$mismatch}";
        }
        if ($reflection['compared'] === 0) {
            $failures[] = 'el cotejo con la reflexión no comparó ninguna clase: no miró nada';
        }
        foreach (array_slice(\PiecesPHP\Core\Atlas\AtlasChecks::r1Constants($graph), 0, 20) as $mismatch) {
            $failures[] = "R1 y el índice de símbolos no ven igual una constante: {$mismatch}";
        }
        foreach (\PiecesPHP\Core\Atlas\AtlasChecks::canaries($graph, basepath('')) as $canary) {
            $failures[] = $canary;
        }
        $coverage = $graph->coverage();
        $exact = \PiecesPHP\Core\Atlas\Atlas::exactPercent($coverage['calls']);
        $groups = [];
        foreach ($census['census'] as $group => $count) {
            $groups[] = "{$group} {$census['indexed'][$group]} de {$count}";
        }
        $calls = $coverage['calls'];
        echoTerminal('INFO: 74 índice de símbolos: ' . implode(', ', $groups) . ' (censo token a token, ' . count($census['mismatches']) . ' archivo(s) que no cuadran). Reflexión: '
            . "{$reflection['compared']} de {$reflection['indexedTypes']} tipos indexados cotejados (los cargados; {$reflection['skippedAnonymous']} anónimas fuera). Llamadas: {$calls['total']}; exactas {$calls['exacta']}, anotadas {$calls['anotada']}, por nombre {$calls['por nombre']}, dinámicas {$calls['dinámica']}, nativas {$calls['nativa']}, externas {$calls['externa']}; "
            . number_format($exact, 2, ',', '') . ' % exactas o anotadas sobre las resolubles.');
        if (Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74])) {
            $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
            $baseline = json_decode((string) @file_get_contents($root . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true);
            $floor = is_array($baseline) && (is_float($baseline['callsExactPercent'] ?? null) || is_int($baseline['callsExactPercent'] ?? null)) ? (float) $baseline['callsExactPercent'] : null;
            if ($floor === null) {
                $failures[] = self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH . ' no tiene «callsExactPercent»: sin línea base no hay trinquete de llamadas (bin/censo-atlas --guardar)';
            } elseif ($exact < $floor) {
                $failures[] = 'el porcentaje de llamadas exactas o anotadas baja de ' . number_format($floor, 2, ',', '') . ' a ' . number_format($exact, 2, ',', '') . ' %: una llamada nueva va por nombre o es dinámica (tipa la variable o el parámetro)';
            } elseif ($exact > $floor) {
                echoTerminal("\e[33mAVISO:\e[39m 74 el porcentaje de llamadas exactas sube de {$floor} a {$exact}: sube la línea base con bin/censo-atlas --guardar en el commit que la sube.");
            }
        }
        return [...$failures, ...self::checkAtlasTables()];
    }

    /**
     * 74, R3 (ADR 0091): la tabla y las columnas de cada mapper, leídas por tokens, frente a la reflexión de $table y
     * $fields (falla si no cuadran); la diferencia con databases/piecesphp_structure.sql, solo informada; y, en el
     * repositorio, las tablas resueltas y el porcentaje de sumideros resueltos solo suben (atlas-coverage-baseline.json).
     *
     * @return string[]
     */
    protected static function checkAtlasTables(): array
    {
        $failures = [];
        $tables = \PiecesPHP\Core\Atlas\Atlas::tableIndex();
        $cotejo = \PiecesPHP\Core\Atlas\AtlasChecks::mapperTables($tables);
        foreach (array_slice($cotejo['mismatches'], 0, 20) as $mismatch) {
            $failures[] = "el índice de tablas no cuadra con la reflexión: {$mismatch}";
        }
        if ($cotejo['compared'] === 0) {
            $failures[] = 'el cotejo de tablas no comparó ningún mapper: no miró nada';
        }
        $resolved = count(array_filter($tables->mappers(), fn(array $mapper): bool => $mapper['table'] !== null));
        $withoutTable = count($tables->mappers()) - $resolved;
        $coverage = \PiecesPHP\Core\Atlas\Atlas::writeSinks()->coverage();
        $sinksPercent = \PiecesPHP\Core\Atlas\Atlas::sinksResolvedPercent($coverage);
        $diff = $tables->schemaDiff();
        echoTerminal("INFO: 74 tablas: {$resolved} de " . count($tables->mappers()) . " mappers con tabla; {$cotejo['compared']} cotejados con la reflexión, " . count($cotejo['mismatches']) . ' distintos; ' . count($tables->tables()) . ' tablas (mappers y esquema). Sumideros de escritura: ' . $coverage['total'] . ' (' . implode(', ', array_map(fn(int|string $precision, mixed $count): string => $precision . ' ' . (is_int($count) ? $count : 0), array_keys($coverage['byPrecision']), $coverage['byPrecision'])) . "), sin ver {$coverage['unseen']}; " . number_format($sinksPercent, 2, ',', '') . ' % resueltos.');
        foreach ($diff as $table => $difference) {
            echoTerminal("INFO: 74 esquema · {$table}: " . (string) json_encode($difference, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        }
        if (Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74])) {
            $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
            $baseline = json_decode((string) @file_get_contents($root . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true);
            //Tres cifras, cada una por su lado: mappers sin tabla y escrituras sin ver solo bajan; el porcentaje, solo sube.
            $floors = [];
            foreach (['mappersWithoutTable', 'sinksUnseen', 'sinksResolvedPercent'] as $key) {
                $floors[$key] = is_array($baseline) && is_numeric($baseline[$key] ?? null) ? (float) $baseline[$key] : null;
            }
            if (in_array(null, $floors, true)) {
                $failures[] = self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH . ' no tiene «mappersWithoutTable», «sinksUnseen» o «sinksResolvedPercent»: sin línea base no hay trinquete de R3 (bin/censo-atlas --guardar)';
            } else {
                if ($withoutTable > $floors['mappersWithoutTable']) {
                    $failures[] = "los mappers sin tabla resuelta suben de {$floors['mappersWithoutTable']} a {$withoutTable}: uno nuevo no se lee por tokens (ver unresolved de table_uses)";
                } elseif ($withoutTable < $floors['mappersWithoutTable']) {
                    echoTerminal("\e[33mAVISO:\e[39m 74 los mappers sin tabla bajan a {$withoutTable}: bin/censo-atlas --guardar en el commit que los baja.");
                }
                if ($coverage['unseen'] > $floors['sinksUnseen']) {
                    $failures[] = "las escrituras sin ver suben de {$floors['sinksUnseen']} a {$coverage['unseen']}: tipa el receptor, resuelve el SQL o anótala con @pcsphp-escribe";
                } elseif ($coverage['unseen'] < $floors['sinksUnseen']) {
                    echoTerminal("\e[33mAVISO:\e[39m 74 las escrituras sin ver bajan a {$coverage['unseen']}: bin/censo-atlas --guardar en el commit que las baja.");
                }
                if ($sinksPercent < $floors['sinksResolvedPercent']) {
                    $failures[] = 'los sumideros de escritura resueltos bajan de ' . number_format($floors['sinksResolvedPercent'], 2, ',', '') . ' a ' . number_format($sinksPercent, 2, ',', '') . ' %: una escritura nueva no resuelve su tabla (tipa el receptor o anótala con @pcsphp-escribe)';
                } elseif ($sinksPercent > $floors['sinksResolvedPercent']) {
                    echoTerminal("\e[33mAVISO:\e[39m 74 los sumideros resueltos suben a {$sinksPercent} %: bin/censo-atlas --guardar en el commit que los sube.");
                }
            }
        }
        return [...$failures, ...self::checkAtlasConfig()];
    }

    /**
     * 74, R4 (ADR 0091): las opciones que el índice ve declaradas, frente a ConfigOptions::all() con el framework arrancado
     * (nombre, dueño y forma; falla si no cuadran); las que se leen y nadie declara, informadas; y, en el repositorio, las
     * lecturas de opción dinámicas sin anotar solo bajan («configDynamicReads» de la línea base del atlas).
     *
     * @return string[]
     */
    protected static function checkAtlasConfig(): array
    {
        $failures = [];
        $config = \PiecesPHP\Core\Atlas\Atlas::configIndex();
        $cotejo = \PiecesPHP\Core\Atlas\AtlasChecks::configOptions($config, \PiecesPHP\Core\ConfigHelpers\ConfigOptions::all());
        foreach (array_slice($cotejo['mismatches'], 0, 20) as $mismatch) {
            $failures[] = "el índice de opciones no cuadra con ConfigOptions::all(): {$mismatch}";
        }
        if ($cotejo['compared'] === 0) {
            $failures[] = 'el cotejo de opciones no comparó ninguna: sin declaraciones leídas, no miró nada';
        }
        $counts = $config->counts();
        $dynamic = $config->dynamicReads();
        echoTerminal("INFO: 74 opciones: {$cotejo['compared']} declaradas en el índice, cotejadas con ConfigOptions::all() (" . count(\PiecesPHP\Core\ConfigHelpers\ConfigOptions::all()) . '), ' . count($cotejo['mismatches']) . ' distintas; ' . count($cotejo['notLocated']) . ' del catálogo con nombre calculado, sin sitio por tokens: ' . implode(', ', $cotejo['notLocated'])
            . '. Lecturas: ' . (string) json_encode($counts['get'] ?? [], \JSON_UNESCAPED_UNICODE) . '; escrituras: ' . (string) json_encode($counts['set'] ?? [], \JSON_UNESCAPED_UNICODE) . "; dinámicas sin anotar {$dynamic}.");
        echoTerminal('INFO: 74 opciones leídas que nadie declara (' . count($cotejo['undeclaredReads']) . '): ' . implode(', ', $cotejo['undeclaredReads']));
        echoTerminal('INFO: 74 de esas, sin valor de fábrica ni escritura (' . count($cotejo['orphanReads']) . '): ' . implode(', ', $cotejo['orphanReads']));
        if (Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74])) {
            $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
            $baseline = json_decode((string) @file_get_contents($root . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true);
            $floor = is_array($baseline) && is_int($baseline['configDynamicReads'] ?? null) ? $baseline['configDynamicReads'] : null;
            //Una declaración que el índice deja de localizar no la excusan las otras sin ver: la lista se congela.
            $knownNotLocated = is_array($baseline) && is_array($baseline['configNotLocated'] ?? null) ? array_map('strval', $baseline['configNotLocated']) : null;
            if ($knownNotLocated === null) {
                $failures[] = self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH . ' no tiene «configNotLocated»: sin la lista, una declaración que se deje de ver no se nota (bin/censo-atlas --guardar)';
            } elseif (($lost = array_values(array_diff($cotejo['notLocated'], $knownNotLocated))) !== []) {
                $failures[] = 'opciones del catálogo que el índice deja de localizar: ' . implode(', ', $lost) . ' (su declaración ya no se lee por tokens; si es a propósito, bin/censo-atlas --guardar)';
            }
            if ($floor === null) {
                $failures[] = self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH . ' no tiene «configDynamicReads»: sin línea base no hay trinquete de R4 (bin/censo-atlas --guardar)';
            } elseif ($dynamic > $floor) {
                $failures[] = "las lecturas de opción dinámicas sin anotar suben de {$floor} a {$dynamic}: usa un nombre literal o una constante, o anótala con @pcsphp-opcion";
            } elseif ($dynamic < $floor) {
                echoTerminal("\e[33mAVISO:\e[39m 74 las lecturas de opción dinámicas bajan a {$dynamic}: bin/censo-atlas --guardar en el commit que las baja.");
            }
        }
        return [...$failures, ...self::checkAtlasModules()];
    }

    /**
     * 74, R4 (ADR 0091): los interruptores de módulo. Canario: PUBLICATIONS_MODULE guarda sus rutas y la tarea programada
     * de cronjobs.php; y, en el repositorio, las lecturas de un interruptor que no se saben clasificar solo bajan
     * («moduleUnclassified» de la línea base del atlas).
     *
     * @return string[]
     */
    protected static function checkAtlasModules(): array
    {
        $failures = [];
        $switches = \PiecesPHP\Core\Atlas\Atlas::moduleSwitches();
        $modules = $switches->modules();
        if ($modules === []) {
            $failures[] = 'el índice de módulos no vio ningún interruptor: no miró nada';
        }
        $publications = $modules['PUBLICATIONS_MODULE'] ?? null;
        if ($publications === null && Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74])) {
            $failures[] = 'canario: el índice de módulos no ve PUBLICATIONS_MODULE: no mira constants.php';
        }
        if ($publications !== null) {
            $cron = array_filter((array) ($publications['sites'] ?? []), fn(array $site): bool => $site['file'] === 'app/core/extensions/cronjobs.php' && in_array('tarea programada', array_column((array) $site['contents'], 'kind'), true));
            if ($cron === [] || ($publications['routes'] ?? []) === []) {
                $failures[] = 'canario: PUBLICATIONS_MODULE tendría que guardar sus rutas y su tarea programada de cronjobs.php: el índice de módulos no mira';
            }
        }
        $unclassified = $switches->unclassifiedCount();
        $sites = array_sum(array_map(fn(array $module): int => count((array) ($module['sites'] ?? [])), $modules));
        echoTerminal('INFO: 74 módulos: ' . count($modules) . " interruptores, {$sites} sitios guardados, " . count($switches->subSwitches()) . " subinterruptores; {$unclassified} lecturas sin clasificar.");
        if (Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74])) {
            $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
            $baseline = json_decode((string) @file_get_contents($root . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true);
            $floor = is_array($baseline) && is_int($baseline['moduleUnclassified'] ?? null) ? $baseline['moduleUnclassified'] : null;
            if ($floor === null) {
                $failures[] = self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH . ' no tiene «moduleUnclassified»: sin línea base no hay trinquete de los módulos (bin/censo-atlas --guardar)';
            } elseif ($unclassified > $floor) {
                $failures[] = "las lecturas de un interruptor de módulo sin clasificar suben de {$floor} a {$unclassified}: léelo en un if, un ternario o un return temprano, no por una variable";
            } elseif ($unclassified < $floor) {
                echoTerminal("\e[33mAVISO:\e[39m 74 las lecturas de un interruptor sin clasificar bajan a {$unclassified}: bin/censo-atlas --guardar en el commit que las baja.");
            }
        }
        return [...$failures, ...self::checkAtlasTexts()];
    }

    /**
     * 74, R5 (ADR 0091): los textos. Las traducciones cargadas contra los diccionarios del índice, los canarios de
     * peticiones y diccionarios (PHP y JS), el escáner del JS («error» falla; «NO APLICA» se dice) y, en el repositorio,
     * el trinquete de los textos de PHP.
     *
     * @return string[]
     */
    protected static function checkAtlasTexts(): array
    {
        $ratchet = Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74]);
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $baseline = $ratchet ? json_decode((string) @file_get_contents($root . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true) : null;
        $result = \PiecesPHP\Core\Atlas\Atlas::textChecks($ratchet, $baseline, self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH);
        foreach ($result['info'] as $line) {
            echoTerminal('INFO: ' . $line);
        }
        return [...$result['failures'], ...self::checkAtlasViews()];
    }

    /**
     * 74, R6a (ADR 0091): las vistas. La carpeta global, la clase que declara cada cargador y las constantes de los
     * prefijos contra lo vivo (reflexión sin instanciar), todo sitio resuelto llega a un archivo, los canarios y, en el
     * repositorio, el trinquete de las vistas (falla solo si empeora; la mejora la avisa bin/censo-atlas).
     *
     * @return string[]
     */
    protected static function checkAtlasViews(): array
    {
        $ratchet = Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74]);
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $baseline = $ratchet ? json_decode((string) @file_get_contents(dirname($src) . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true) : null;
        $result = \PiecesPHP\Core\Atlas\AtlasChecks::viewChecks(\PiecesPHP\Core\Atlas\Atlas::views(), \PiecesPHP\Core\Atlas\Atlas::textRequests(), (string) \PiecesPHP\Core\BaseController::getViewDir(), $src, $ratchet, $baseline, self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH);
        foreach ($result['info'] as $line) {
            echoTerminal('INFO: ' . $line);
        }
        return [...$result['failures'], ...self::checkAtlasEvents()];
    }

    /**
     * 74, R6b (ADR 0091): los eventos, la cola y las tareas contra lo registrado al arrancar (leído sin invocar nada), los
     * activos y las librerías de default_assets contra lo vivo, sus canarios, y en el repositorio su trinquete. Las
     * variables reservadas de render, solo INFO. El canario vivo solo mira que se resuelva: el cotejo con los mappers de
     * SystemApprovals lo hace la suite atlas-events (aquí no se incluye ningún archivo).
     *
     * @return string[]
     */
    protected static function checkAtlasEvents(): array
    {
        $ratchet = Distribution::applies('74', self::DISTRIBUTION_REQUIREMENTS[74]);
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $baseline = $ratchet ? json_decode((string) @file_get_contents(dirname($src) . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true) : null;
        $queueName = class_exists(\PiecesPHP\Core\TestQueueRequest::class) ? \PiecesPHP\Core\TestQueueRequest::QUEUE_NAME : null;
        $result = \PiecesPHP\Core\Atlas\AtlasChecks::eventAssetChecks(\PiecesPHP\Core\Atlas\Atlas::events(), \PiecesPHP\Core\Atlas\EventIndex::live(), \PiecesPHP\Core\Atlas\Atlas::assets(), get_config('default_assets'), \PiecesPHP\Core\Atlas\Atlas::viewReserved(), $queueName, null, $ratchet, $baseline, self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH, static fn (string $symbol): ?string => self::canarySubjectOff($symbol));
        foreach ($result['info'] as $line) {
            echoTerminal('INFO: ' . $line);
        }
        return $result['failures'];
    }

    /**
     * 78. Las marcas del mapa del código (ADR 0091, Decisión 4) nombran lo que existe: las de llamada y de roles, un
     * símbolo del índice; las de ruta, una ruta registrada; las de opción, una opción declarada, leída o escrita; una mal formada o de tipo desconocido falla. En el
     * repositorio, las llamadas dinámicas sin anotar solo bajan («dynamicUnannotated» de la línea base del atlas); en un
     * clon, eso no aplica.
     *
     * @return string[]
     */
    protected static function checkAtlasMarks(): array
    {
        $store = \PiecesPHP\Core\Atlas\AtlasStore::app();
        $graph = $store->graph();
        $marks = \PiecesPHP\Core\Atlas\AtlasMarks::collect($store);
        $routes = get_routes();
        //Las opciones conocidas, sin contar la lectura que la propia marca anota (si no, toda -opcion se daría por buena).
        $options = array_keys(\PiecesPHP\Core\ConfigHelpers\ConfigOptions::all());
        foreach (\PiecesPHP\Core\Atlas\Atlas::configIndex()->options() as $name => $option) {
            $seen = array_filter([...$option['reads'], ...$option['writes'], ...$option['defaults']], fn(array $use): bool => ($use['precision'] ?? null) !== \PiecesPHP\Core\Atlas\ConfigIndex::ANNOTATED);
            if ($option['declared'] !== null || $seen !== []) {
                $options[] = $name;
            }
        }
        $result = \PiecesPHP\Core\Atlas\AtlasMarks::check($marks, $graph, is_array($routes) ? array_map('strval', array_keys($routes)) : [], array_map('strval', array_keys(\PiecesPHP\Core\Atlas\Atlas::tableIndex()->tables())), array_map('strval', $options), \PiecesPHP\Core\Atlas\Atlas::events());
        $failures = $result['failures'];
        //Una @pcsphp-escribe que no anota ningún sumidero se pudre en silencio (el código de debajo cambió): falla, como una -llama.
        $failures = array_merge($failures, \PiecesPHP\Core\Atlas\AtlasMarks::unappliedWrites(\PiecesPHP\Core\Atlas\Atlas::writeSinks()->marks()));
        //Una @pcsphp-texto que nombra un grupo o una clave que no existe, o que no anota ninguna petición dinámica, falla.
        $failures = array_merge($failures, \PiecesPHP\Core\Atlas\Atlas::textMarkFailures());
        if (($graph->coverage()['calls']['total'] ?? 0) === 0) {
            $failures[] = 'el grafo de llamadas está vacío: la comprobación no miró nada';
        }
        $types = [];
        foreach ($result['byType'] as $type => $count) {
            $types[] = "{$type} {$count}";
        }
        $baselineNote = '';
        if (Distribution::applies('78', self::DISTRIBUTION_REQUIREMENTS[78])) {
            $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
            $baseline = json_decode((string) @file_get_contents($root . '/' . self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH), true);
            $notice = null;
            $ratchet = \PiecesPHP\Core\Atlas\AtlasMarks::ratchet($result['dynamic'], $baseline, self::ATLAS_COVERAGE_BASELINE_RELATIVE_PATH, $notice);
            if ($ratchet !== null) {
                $failures[] = $ratchet;
            }
            if ($notice !== null) {
                echoTerminal("\e[33mAVISO:\e[39m 78 {$notice}");
            }
            $floor = is_array($baseline) ? ($baseline[\PiecesPHP\Core\Atlas\AtlasMarks::BASELINE_KEY] ?? null) : null;
            $baselineNote = ' (línea base ' . (is_int($floor) ? $floor : 'sin cifra') . ')';
        }
        echoTerminal("INFO: 78 marcas del mapa del código: {$result['total']} en " . count($marks) . ' archivo(s) (' . implode(', ', $types) . "); rotas {$result['broken']}; mal formadas {$result['malformed']}. Llamadas dinámicas: anotadas {$result['annotated']}, sin anotar {$result['dynamic']}{$baselineNote}.");
        return $failures;
    }

    /**
     * 79. Cada acción que hace una persona en una pantalla tiene su recorrido real (ADR 0098, Decisión 2): las rutas que piden
     * los formularios de las vistas (motor de la 70) y el JS de src/app (JsRequestFields) y que escriben, contra las `acciones`
     * de las piezas de bin/tools/recorridos. Una sin recorrido fuera de su línea base, o una pieza que nombra una ruta que no
     * existe, falla; lo que sale de la línea base avisa.
     *
     * @return string[]
     */
    protected static function checkWalkthroughActions(): array
    {
        $state = self::walkthroughActionsState();
        if ($state['fatal'] !== null) {
            return [$state['fatal']];
        }
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $baselineError = null;
        $baseline = WalkthroughActions::loadBaseline($root, $baselineError);
        $result = WalkthroughActions::compare($state['actions'], $state['pieces'], $baseline, $state['registered'], $state['off']);
        $failures = [...$state['failures'], ...$result['failures']];
        if ($baselineError !== null) {
            $failures[] = $baselineError;
        }
        foreach ($result['notices'] as $notice) {
            echoTerminal("\e[33mAVISO:\e[39m 79 {$notice}");
        }
        echoTerminal('INFO: 79 ' . self::walkthroughActionsLine($state, $result, $baseline));
        return $failures;
    }

    /**
     * Los modos de la 79: `list` lista cada acción con su origen y su recorrido; `update` regenera la línea base. True si pudo.
     *
     * @param string $mode list o update.
     * @return bool
     */
    protected static function walkthroughActionsTool(string $mode): bool
    {
        $state = self::walkthroughActionsState();
        if ($state['fatal'] !== null || $state['failures'] !== []) {
            foreach ($state['fatal'] !== null ? [$state['fatal']] : $state['failures'] as $line) {
                echoTerminal("\e[31mACCIÓN SIN RECORRIDO:\e[39m {$line}");
            }
            return false;
        }
        $result = WalkthroughActions::compare($state['actions'], $state['pieces'], null, $state['registered'], $state['off']);
        if ($result['failures'] !== []) {
            foreach ($result['failures'] as $line) {
                echoTerminal("\e[31mACCIÓN SIN RECORRIDO:\e[39m {$line}");
            }
            return false;
        }
        if ($mode === 'list') {
            foreach ($state['actions'] as $route => $action) {
                $pieces = $result['covered'][$route] ?? [];
                echoTerminal("{$route} · {$action['why']} · " . ($pieces === [] ? 'SIN RECORRIDO' : 'recorrido en ' . implode(', ', $pieces)) . ' · ' . implode('; ', $action['origins']));
            }
            foreach ($result['outside'] as $route) {
                echoTerminal("{$route} · declarada en " . implode(', ', $result['covered'][$route]) . ' · los motores no la ven como acción');
            }
            echoTerminal(self::walkthroughActionsLine($state, $result, null));
            return true;
        }
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $json = json_encode(WalkthroughActions::baselineDocument($result['missing']), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || @file_put_contents($root . '/' . WalkthroughActions::BASELINE_RELATIVE_PATH, $json . "\n") === false) {
            echoTerminal("\e[31mACCIÓN SIN RECORRIDO:\e[39m no se pudo escribir " . WalkthroughActions::BASELINE_RELATIVE_PATH);
            return false;
        }
        echoTerminal('línea base escrita: ' . WalkthroughActions::BASELINE_RELATIVE_PATH . ' con ' . count($result['missing']) . ' acción(es) sin recorrido de ' . count($state['actions']) . '.');
        return true;
    }

    /**
     * 88. Ningún nombre interno nuevo en los comentarios del código que viaja (InternalNames): por archivo y categoría, lo que
     * había está congelado y solo baja. Rehacer la línea base: InternalNames::UPDATE_COMMAND.
     *
     * @param array{sources:array<string,string>,unseen:array<string,int>,stays:int}|null $universe null lee el árbol.
     * @param array{files:array<string,array<string,int>>,unread:string[],exceptions:list<array{archivo:string,texto:string,motivo:string}>}|null $baseline null lee la línea base.
     * @return string[]
     */
    public static function checkInternalNames(?array $universe = null, ?array $baseline = null): array
    {
        $started = microtime(true);
        $root = Distribution::root();
        $canary = InternalNames::canary();
        if ($canary !== null) {
            return [$canary];
        }
        $baseline ??= InternalNames::loadBaseline($root . '/' . InternalNames::BASELINE_RELATIVE_PATH);
        if ($baseline === null) {
            return [InternalNames::BASELINE_RELATIVE_PATH . ' no se puede leer, su total no cuadra con sus archivos o una excepción no trae archivo, texto con el nombre dentro y motivo: sin línea base no hay trinquete. Si no existe, ' . InternalNames::UPDATE_COMMAND . '; si existe, corrígelo a mano: la orden no pisa uno que no vale'];
        }
        $universe ??= InternalNames::sources($root);
        if ($universe === null) {
            return ['git ls-files no listó nada en src/ y bin/, o falta ' . InternalNames::EXCLUDE_RELATIVE_PATH . ': la comprobación de nombres internos no miró nada'];
        }
        $census = InternalNames::census($universe['sources'], $baseline['exceptions']);
        $result = InternalNames::compare($census, $baseline);
        foreach ($census['stale'] as $exception) {
            echoTerminal("\e[33mAVISO:\e[39m 88 la excepción de {$exception} ya no casa con ningún comentario: quítala de " . InternalNames::BASELINE_RELATIVE_PATH . '.');
        }
        if ($result['failures'] === []) {
            echoTerminal(self::internalNamesLine($census, $universe) . ($result['lowered'] > 0 ? " BAJAN {$result['lowered']}: rehaz la línea base con " . InternalNames::UPDATE_COMMAND . '.' : '')
                . ' ' . number_format(microtime(true) - $started, 1, ',', '') . ' s.');
        }
        return $result['failures'];
    }

    /**
     * La línea de la 88: las cifras, el universo mirado por lenguaje y lo que no se mira.
     *
     * @param array{hits:array<string,array<string,list<array{line:int,text:string}>>>,languages:array<string,int>,unread:string[],stale:string[]} $census
     * @param array{sources:array<string,string>,unseen:array<string,int>,stays:int} $universe
     * @return string
     */
    protected static function internalNamesLine(array $census, array $universe): string
    {
        $totals = InternalNames::totals(InternalNames::counts($census['hits']));
        return "\e[94mINFO:\e[39m 88 nombres internos: " . array_sum($totals) . ' en los comentarios de ' . count($census['hits']) . ' de ' . count($universe['sources']) . ' archivo(s) de src/ y bin/ que viajan ('
            . InternalNames::pairs($census['languages']) . '): ' . InternalNames::pairs($totals) . '; ' . count($census['unread']) . ' que no se pudieron leer. No mira: ' . InternalNames::NOT_SEEN . '; '
            . $universe['stays'] . ' archivo(s) que no viajan ni ' . array_sum($universe['unseen']) . ' sin lector (' . InternalNames::pairs($universe['unseen']) . ').';
    }

    /**
     * Los modos de la 88: `list` lista cada aparición; `update` rehace la línea base si nada sube. True si pudo.
     *
     * @param string $mode list o update.
     * @return bool
     */
    protected static function internalNamesTool(string $mode): bool
    {
        $root = Distribution::root();
        $path = $root . '/' . InternalNames::BASELINE_RELATIVE_PATH;
        $problem = InternalNames::canary();
        $universe = $problem === null ? InternalNames::sources($root) : null;
        if ($universe === null) {
            echoTerminal("\e[31mNOMBRE INTERNO:\e[39m " . ($problem ?? 'git ls-files no listó nada o falta ' . InternalNames::EXCLUDE_RELATIVE_PATH) . '. No se escribe nada.');
            return false;
        }
        $previous = is_file($path) ? InternalNames::loadBaseline($path) : null;
        $census = InternalNames::census($universe['sources'], $previous['exceptions'] ?? []);
        if ($mode === 'list') {
            foreach ($census['hits'] as $relative => $byCategory) {
                foreach ($byCategory as $category => $hits) {
                    foreach ($hits as $hit) {
                        echoTerminal("{$relative}:{$hit['line']}\t{$category}\t{$hit['text']}");
                    }
                }
            }
            echoTerminal(self::internalNamesLine($census, $universe));
            return true;
        }
        $problem = is_file($path) && $previous === null
            ? InternalNames::BASELINE_RELATIVE_PATH . ' existe y no vale (JSON, total o una excepción incompleta)'
            : InternalNames::rebuildProblem($census, $previous, array_keys($universe['sources']));
        $commit = trim((string) shell_exec('git --no-optional-locks -C ' . escapeshellarg($root) . ' rev-parse --short HEAD 2>/dev/null'));
        $json = json_encode(InternalNames::baselineDocument($census, $commit, date('Y-m-d'), $previous['exceptions'] ?? []), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if ($problem !== null || !is_string($json) || @file_put_contents($path, $json . "\n") === false) {
            echoTerminal("\e[31mNOMBRE INTERNO:\e[39m " . ($problem ?? 'no se pudo escribir ' . InternalNames::BASELINE_RELATIVE_PATH) . '. La línea base NO se escribe.');
            return false;
        }
        echoTerminal("\e[34mLínea base de nombres internos rehecha:\e[39m " . InternalNames::BASELINE_RELATIVE_PATH);
        echoTerminal(self::internalNamesLine($census, $universe));
        return true;
    }

    /**
     * Lo que mide la 79: las piezas, las acciones y la cobertura de los motores; `fatal` si no pudo mirar.
     *
     * @return array{fatal: string|null, failures: string[], pieces: array<string,string[]>, actions: array<string,array{methods: string[], why: string, origins: string[]}>, registered: string[], off: string[], stats: array<string,int>, unseen: array{files: int, requests: int}, views: int, scripts: int, seconds: float}
     */
    protected static function walkthroughActionsState(): array
    {
        $started = microtime(true);
        $state = ['fatal' => null, 'failures' => [], 'pieces' => [], 'actions' => [], 'registered' => [], 'off' => [], 'stats' => [], 'unseen' => ['files' => 0, 'requests' => 0], 'views' => 0, 'scripts' => 0, 'seconds' => 0.0];
        foreach (['el lector de acciones' => WalkthroughActions::canary(), 'el motor de la 70' => FormActionFields::canary(), 'JsRequestFields' => JsRequestFields::canaryJs()] as $who => $canary) {
            if ($canary !== null) {
                $state['fatal'] = "canario muerto ({$who}): {$canary}; la comprobación no miró nada";
                return $state;
            }
        }
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $declaredForms = FormActionFields::loadDeclared($root);
        $declaredJs = JsRequestFields::loadDeclaredJs($root);
        if ($declaredForms === null || $declaredJs === null) {
            $state['fatal'] = 'no se pudo leer ' . FormActionFields::DECLARED_RELATIVE_PATH . ' o ' . JsRequestFields::DECLARED_RELATIVE_PATH . ': la comprobación no miró nada';
            return $state;
        }
        $routes = is_array(get_routes()) ? get_routes() : [];
        $forms = self::$formCensus ?? FormActionFields::census($root, [], static fn (string $route): bool => self::offModuleOfRoute($route) !== null);
        $scripts = JsRequestFields::censusJs($root);
        if ($forms['forms'] === [] || $scripts['requests'] === []) {
            $state['fatal'] = 'ningún formulario o ninguna petición de JS en src/app: el universo está vacío y la comprobación no miró nada';
            return $state;
        }
        $targets = WalkthroughActions::screenTargets($forms['forms'], $declaredForms, $scripts['requests'], $declaredJs);
        $actions = WalkthroughActions::actions($targets['targets'], $routes);
        $pieces = WalkthroughActions::pieces($root);
        $registered = array_map('strval', array_keys($routes));
        $off = [];
        foreach ($pieces['pieces'] as $names) {
            foreach ($names as $name) {
                if (!array_key_exists($name, $routes) && self::offModuleOfRoute($name) !== null) {
                    $off[] = $name;
                }
            }
        }
        $state['failures'] = $pieces['failures'];
        $state['pieces'] = $pieces['pieces'];
        $state['actions'] = $actions['actions'];
        $state['registered'] = $registered;
        $state['off'] = $off;
        $state['stats'] = $targets['stats'] + $actions['stats'];
        $state['unseen'] = WalkthroughActions::unseenRequests($root);
        $state['views'] = $forms['views'];
        $state['scripts'] = $scripts['files'];
        $state['seconds'] = microtime(true) - $started;
        return $state;
    }

    /**
     * La línea de «ejecutada» de la 79, con su cobertura (LEY 15).
     *
     * @param array{fatal: string|null, failures: string[], pieces: array<string,string[]>, actions: array<string,array{methods: string[], why: string, origins: string[]}>, registered: string[], off: string[], stats: array<string,int>, unseen: array{files: int, requests: int}, views: int, scripts: int, seconds: float} $state
     * @param array{failures: string[], notices: string[], missing: string[], covered: array<string,string[]>, outside: string[]} $result
     * @param array{count: int, missing: string[]}|null $baseline
     * @return string
     */
    protected static function walkthroughActionsLine(array $state, array $result, ?array $baseline): string
    {
        $stats = $state['stats'];
        $declared = array_sum(array_map('count', $state['pieces']));
        return 'acciones sin recorrido ejecutada: ' . count($result['missing']) . ' de ' . count($state['actions']) . ' acción(es)' . ($baseline !== null ? " (línea base {$baseline['count']})" : '')
            . "; formularios: {$stats['formsResolved']} con ruta de {$stats['forms']} en {$state['views']} vista(s), {$stats['formsUnresolved']} sin resolver, {$stats['formsOff']} de módulos apagados"
            . "; JS de src/app: {$stats['requests']} petición(es) en {$state['scripts']} archivo(s), {$stats['requestsResolved']} resuelta(s), {$stats['requestsUnresolved']} sin resolver"
            . "; {$stats['targets']} ruta(s) pedida(s), {$stats['unregistered']} sin registrar; GET: {$stats['getWrites']} de {$stats['get']} con escrituras según el mapa, {$stats['getUnseen']} sin escritura vista pero con escrituras posibles sin ver"
            . "; SIN MIRAR: {$state['unseen']['requests']} petición(es) en {$state['unseen']['files']} archivo(s) de " . WalkthroughActions::UNSEEN_JS_DIR
            . '; piezas: ' . count($state['pieces']) . " con {$declared} acción(es) declarada(s), " . count($result['outside']) . ' que los motores no ven como acción (' . implode(', ', $result['outside']) . ')'
            . '; en ' . number_format($state['seconds'], 1, ',', '') . ' s.';
    }

    /**
     * 70. Cada `name` que envía un formulario de las vistas lo lee la acción que lo recibe, y lo que la acción lee lo envía
     * el formulario (H423). Lo legítimo, y cada formulario fuera del cruce, se declara en files/dev/form-action-fields.json.
     *
     * @return string[]
     */
    protected static function checkFormActionFields(): array
    {
        $canary = FormActionFields::canary();
        if ($canary !== null) {
            return ['canario muerto: ' . $canary . '; la comprobación no miró nada'];
        }
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $declared = FormActionFields::loadDeclared($root);
        if ($declared === null) {
            return ['no se pudo leer ' . FormActionFields::DECLARED_RELATIVE_PATH . ' (o le falta una de sus secciones: ' . implode(', ', FormActionFields::SECTIONS) . '): la comprobación no miró nada'];
        }
        $census = FormActionFields::census($root, [], static fn (string $route): bool => self::offModuleOfRoute($route) !== null);
        self::$formCensus = $census;
        $routes = is_array(get_routes()) ? get_routes() : [];
        $result = FormActionFields::compare($census['forms'], $declared, $routes);
        if ($census['forms'] === []) {
            return ['ningún formulario en las vistas de src/app: el universo está vacío y la comprobación no miró nada'];
        }
        if ($result['failures'] === []) {
            $stats = $result['stats'];
            $reasons = [];
            foreach ($result['outReasons'] as $reason => $count) {
                $reasons[] = "{$count} {$reason}";
            }
            $declaredCount = count($declared['fuera']) + count($declared['accion-declarada']);
            $fieldCount = static fn (array $section): int => array_sum(array_map(static fn ($fields): int => is_array($fields) ? count($fields) : 0, $section));
            echoTerminal("\e[94mINFO:\e[39m formularios: {$stats['forms']} en {$census['views']} vista(s) de src/app (sin suites ni el manual generado); "
                . "{$stats['crossedForms']} cruzado(s) en {$stats['pairs']} par(es) formulario-acción ({$stats['sent']} campo(s) enviado(s), {$stats['read']} leído(s)), "
                . count($declared['accion-declarada']) . " con la acción declarada a mano; {$stats['out']} fuera (" . implode(', ', $reasons) . "), {$stats['off']} de módulos apagados; "
                . "{$stats['sentUnread']} enviado(s) que nadie lee y {$stats['readUnsent']} leído(s) que nadie envía, todos declarados; "
                . "{$stats['dynamic']} name(s) dinámico(s) sin juzgar. Excepciones: {$declaredCount} formulario(s) y "
                . ($fieldCount($declared['enviados-sin-lector']) + $fieldCount($declared['leidos-sin-envio'])) . ' campo(s), cada uno con su motivo.');
        }
        return $result['failures'];
    }

    /**
     * 69. Lo que las extensiones pasan a `StructuredData::extendOrganization()` se aplica entero: lo rechazado no sale en
     * el JSON-LD, en local tumba la petición y aquí cae.
     *
     * @return string[]
     */
    protected static function checkStructuredDataOrganization(): array
    {
        $failures = [];
        foreach (StructuredData::errors() as $error) {
            $failures[] = "StructuredData::extendOrganization(): {$error}; no se aplicó";
        }
        if ($failures === []) {
            $organization = array_values(array_filter(StructuredData::defaultNodes(), fn(array $node) => ($node['@id'] ?? null) === baseurl() . '#organization'))[0] ?? [];
            echoTerminal("\e[94mINFO:\e[39m datos estructurados: la organización es " . var_export($organization['@type'] ?? null, true) . ', con ' . count($organization) . ' propiedad(es) y 0 rechazos de extendOrganization().');
        }
        return $failures;
    }

    /**
     * Las lecturas de `UsersModel::TYPES_*` y `UsersModel::ARE_AUTO_APPROVAL` de un código PHP, con su línea y si llevan
     * la marca `@alias-tipos-de-usuario` en un comentario de esa línea o de la anterior.
     *
     * @param string $code
     * @return array<int,array{line:int,name:string,marked:bool}>
     */
    protected static function userTypeListReads(string $code): array
    {
        $nombres = ['TYPES_USERS', 'TYPES_USER_PRIORITY', 'TYPES_USER_DO_NOT_HAVE_AUTHORITY_OVER_SAME_TYPE', 'TYPES_USER_DONT_REQUIRE_ORGANIZATION',
            'TYPES_USER_SHOULD_HAVE_PROFILE', 'TYPES_WITH_EXTERNAL_LOGIN', 'ARE_AUTO_APPROVAL'];
        $todos = token_get_all($code);
        $lineasMarcadas = [];
        foreach ($todos as $t) {
            if (is_array($t) && in_array($t[0], [\T_COMMENT, \T_DOC_COMMENT], true) && mb_strpos($t[1], '@alias-tipos-de-usuario') !== false) {
                $lineasMarcadas[(int) $t[2]] = true;
            }
        }
        $tokens = array_values(array_filter($todos, fn ($t) => !is_array($t) || !in_array($t[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)));
        $lecturas = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== \T_STRING || !in_array($token[1], $nombres, true)) {
                continue;
            }
            $dosPuntos = $tokens[$i - 1] ?? null;
            $clase = $tokens[$i - 2] ?? null;
            if (!is_array($dosPuntos) || $dosPuntos[0] !== \T_DOUBLE_COLON || !is_array($clase)
                || !in_array($clase[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $partes = explode('\\', $clase[1]);
            if (end($partes) !== 'UsersModel') {
                continue;
            }
            $linea = (int) $token[2];
            $lecturas[] = ['line' => $linea, 'name' => $token[1], 'marked' => isset($lineasMarcadas[$linea]) || isset($lineasMarcadas[$linea - 1])];
        }
        return $lecturas;
    }

    /**
     * Las llamadas a get_route() de un código PHP: línea y nombre si el primer argumento es literal (null si no).
     *
     * @param string $code
     * @return array<int,array{line:int,name:string|null}>
     */
    protected static function getRouteCalls(string $code): array
    {
        $tokens = array_values(array_filter(token_get_all($code), fn ($t) => !is_array($t) || !in_array($t[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)));
        $calls = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || !in_array($token[0], [\T_STRING, \T_NAME_FULLY_QUALIFIED], true) || ltrim($token[1], '\\') !== 'get_route') {
                continue;
            }
            $anterior = $tokens[$i - 1] ?? null;
            //La definición y los métodos ajenos con el mismo nombre no son llamadas a la función.
            if (is_array($anterior) && in_array($anterior[0], [\T_FUNCTION, \T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON], true)) {
                continue;
            }
            if (($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }
            $argumento = $tokens[$i + 2] ?? null;
            $siguiente = $tokens[$i + 3] ?? null;
            $literal = is_array($argumento) && $argumento[0] === \T_CONSTANT_ENCAPSED_STRING && in_array($siguiente, [',', ')'], true);
            $calls[] = ['line' => (int) $token[2], 'name' => $literal ? stripslashes(mb_substr($argumento[1], 1, -1)) : null];
        }
        return $calls;
    }

    /**
     * Toda carpeta de subidas —el valor de una constante `UPLOAD_DIR` de `src/app`— está
     * registrada en `ProtectFileMiddleware::protect()` o declarada en `files/dev/upload-dirs.json`.
     *
     * Lo protegido se lee de `getProtectedDirectories()` y no del texto de `protected-files.php`:
     * `bin/cli` arranca por `src/index.php`, que ya lo incluyó, y leer el texto daría por buena
     * una línea comentada.
     *
     * @return string[]
     */
    protected static function checkUploadDirsProtected(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);

        $registro = json_decode((string) @file_get_contents($root . '/' . self::UPLOAD_DIRS_RELATIVE_PATH), true);
        $publicas = is_array($registro) ? ($registro['publicas'] ?? null) : null;
        $sinArchivos = is_array($registro) ? ($registro['sin_archivos'] ?? null) : null;
        if (!is_array($publicas) || !is_array($sinArchivos)) {
            return ['no se pudo leer ' . self::UPLOAD_DIRS_RELATIVE_PATH . ': la comprobación no miró nada'];
        }
        $protegidas = array_keys(\PiecesPHP\Core\Statics\ProtectFileMiddleware::getProtectedDirectories());
        if (count($protegidas) === 0) {
            //SIN REGISTRACIONES NO HAY CON QUÉ COMPARAR: no es «nada protegido», es no haber mirado. LEY 18.
            return ['ProtectFileMiddleware no tiene ninguna carpeta registrada: protected-files.php no se cargó y la comprobación no miró nada'];
        }
        $uploadsDir = (string) get_config('upload_dir');

        //El universo SALE DEL ÁRBOL, por tokens: un UPLOAD_DIR nuevo entra solo, y un comentario no cuenta.
        $constantes = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repoRoot . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $p = str_replace('\\', '/', (string) $file->getPathname());
            if (!$file->isFile() || !str_ends_with($p, '.php') || mb_strpos($p, '/vendor/') !== false || mb_strpos($p, '/logs/') !== false) {
                continue;
            }
            $contenido = (string) file_get_contents($p);
            if (mb_strpos($contenido, 'UPLOAD_DIR') === false) {
                continue;
            }
            $tokens = array_values(array_filter(token_get_all($contenido), fn ($t) => !is_array($t) || !in_array($t[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)));
            foreach ($tokens as $i => $token) {
                $nombre = $tokens[$i + 1] ?? null;
                if (!is_array($token) || $token[0] !== \T_CONST || !is_array($nombre) || $nombre[1] !== 'UPLOAD_DIR') {
                    continue;
                }
                $sitio = mb_substr($p, mb_strlen($repoRoot) + 1) . ':' . $nombre[2];
                $valor = $tokens[$i + 3] ?? null;
                $esLiteral = ($tokens[$i + 2] ?? null) === '=' && is_array($valor) && $valor[0] === \T_CONSTANT_ENCAPSED_STRING;
                $constantes[] = ['sitio' => $sitio, 'valor' => $esLiteral ? stripslashes(mb_substr($valor[1], 1, -1)) : null];
            }
        }
        if (count($constantes) === 0) {
            return ['ninguna constante UPLOAD_DIR en src/app: el censo no vio nada'];
        }

        $failures = [];
        $vistos = [];
        $cuenta = ['protegidas' => 0, 'publicas' => 0, 'sin_archivos' => 0];
        foreach ($constantes as $constante) {
            $valor = $constante['valor'];
            if ($valor === null) {
                $failures[] = "{$constante['sitio']}: UPLOAD_DIR no es un literal y no se puede resolver";
                continue;
            }
            $vistos[] = $valor;
            $real = realpath(append_to_path_system($uploadsDir, $valor));
            $protegida = $real !== false && in_array($real, $protegidas, true);
            $esPublica = array_key_exists($valor, $publicas);
            $esSinArchivos = array_key_exists($valor, $sinArchivos);
            if ((int) $protegida + (int) $esPublica + (int) $esSinArchivos > 1) {
                $failures[] = "{$constante['sitio']}: `{$valor}` está en más de un sitio a la vez (protegida, pública o sin archivos)";
            } elseif ($protegida) {
                $cuenta['protegidas']++;
            } elseif ($esPublica) {
                $cuenta['publicas']++;
            } elseif ($esSinArchivos) {
                $cuenta['sin_archivos']++;
            } else {
                $failures[] = "{$constante['sitio']}: la carpeta de subidas `{$valor}` no está protegida ni declarada en " . self::UPLOAD_DIRS_RELATIVE_PATH;
            }
        }
        foreach (array_merge(array_keys($publicas), array_keys($sinArchivos)) as $declarada) {
            if (!in_array((string) $declarada, $vistos, true)) {
                $failures[] = self::UPLOAD_DIRS_RELATIVE_PATH . ": `{$declarada}` ya no casa con ningún UPLOAD_DIR; la lista solo encoge";
            }
        }

        if (count($failures) === 0) {
            echoTerminal("\e[94mINFO:\e[39m " . count($constantes) . " carpeta(s) de subidas: {$cuenta['protegidas']} protegida(s), {$cuenta['publicas']} pública(s) y {$cuenta['sin_archivos']} sin archivos, declaradas.");
        }
        return $failures;
    }

    /**
     * Un `if/else` cuyas DOS ramas hacen lo mismo: la condición no decide nada.
     *
     * Se compara el ÁRBOL DE SINTAXIS, no el texto: con expresiones regulares esto es
     * indetectable —cambia el sangrado, el orden de los comentarios o una línea en blanco y
     * el patrón deja de casar— y además el `grep` de una máquina puede no ser el que crees.
     * Ver bloque S y LEY 16.
     *
     * Solo `if/else` de dos ramas SIN `elseif`. Un `elseif` que repite el cuerpo de otro es
     * legítimo —varias condiciones distintas con la misma salida, como un comparador—; dos
     * ramas de un `if/else` idénticas no lo son nunca: la condición se evalúa y se tira.
     *
     * @param string[] $files
     * @return string[]
     */
    protected static function checkTwinBranches(array $files): array
    {
        $autoload = self::toolchainAutoloadPath();
        if (!is_file($autoload)) {
            //NO SE APRUEBA EN SILENCIO: sin analizador la comprobación no miró nada (LEY 13).
            return ['no existe bin/tools/vendor/autoload.php: la comprobación de ramas gemelas NO se hizo. Ejecuta `composer install` en bin/tools.'];
        }
        require_once $autoload;
        if (!class_exists(\PhpParser\ParserFactory::class)) {
            return ['bin/tools/vendor no trae nikic/php-parser: la comprobación de ramas gemelas NO se hizo.'];
        }

        $base = rtrim(str_replace('\\', '/', basepath('')), '/');
        $parser = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion();
        $printer = new \PhpParser\PrettyPrinter\Standard();

        $failures = [];
        $analysed = 0;

        foreach ($files as $relative) {
            $path = $base . '/' . $relative;
            $code = @file_get_contents($path);
            if (!is_string($code)) {
                continue;
            }
            try {
                $ast = $parser->parse($code);
            } catch (\Throwable $exception) {
                $failures[] = $relative . ' — no se pudo analizar: ' . $exception->getMessage();
                continue;
            }
            if ($ast === null) {
                continue;
            }
            $analysed++;

            //PROMOVIDAS: una propiedad suelta aquí la ve la comprobación 15 como fuera de sitio.
            $visitor = new class ($printer) extends \PhpParser\NodeVisitorAbstract {
                public function __construct(
                    private \PhpParser\PrettyPrinter\Standard $printer,
                    public array $found = []
                ) {
                }
                public function enterNode(\PhpParser\Node $node)
                {
                    if (!$node instanceof \PhpParser\Node\Stmt\If_) {
                        return null;
                    }
                    if ($node->else === null || count($node->elseifs) > 0) {
                        return null;
                    }
                    if ($this->printer->prettyPrint($node->stmts) === $this->printer->prettyPrint($node->else->stmts)) {
                        $this->found[] = $node->getStartLine();
                    }
                    return null;
                }
            };
            $traverser = new \PhpParser\NodeTraverser();
            $traverser->addVisitor($visitor);
            $traverser->traverse($ast);

            foreach ($visitor->found as $line) {
                $failures[] = $relative . ':' . $line . ' — las DOS ramas de este `if/else` hacen lo mismo:'
                    . ' la condición se evalúa y su respuesta se tira. O decide algo, o sobra.';
            }
        }

        $veredicto = count($failures) === 0
            ? 'ningún `if/else` con las dos ramas iguales'
            : count($failures) . ' con las dos ramas iguales';
        echoTerminal("\e[94mINFO:\e[39m {$analysed} archivo(s) analizados por sintaxis: {$veredicto}.");

        return $failures;
    }
    /**
     * 65. La documentación de la API cubre lo público (orden del PO, D12): (1) cada `x-piecesphp-ruta` de openapi.json es una
     * ruta del inventario y su método casa; (2) toda ruta sin sesión y toda ruta con /api/ en el patrón está en openapi.json o en
     * files/dev/api-exclusions.json con su motivo, y la lista no guarda nombres que ya no existen o que ya se documentan; (3) las
     * páginas generadas son las que da `bin/api-docs` (su --check).
     *
     * @return string[]
     */
    protected static function checkApiDocumentation(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $leer = static function (string $relative) use ($root): mixed {
            $text = @file_get_contents($root . '/' . $relative);
            return is_string($text) ? json_decode($text, true) : null;
        };
        $inventory = $leer('files/dev/route-inventory.json');
        $spec = $leer(self::API_SPEC_RELATIVE_PATH);
        $exclusions = $leer(self::API_EXCLUSIONS_RELATIVE_PATH);
        if (!is_array($inventory) || !is_array($spec) || !is_array($exclusions) || !is_array($exclusions['excluidas'] ?? null)) {
            return ['no se pueden leer el inventario, openapi.json o la lista de excluidas como JSON: la comprobación no miró nada.'];
        }

        //Canario: una ruta sin sesión sin documentar, una x-piecesphp-ruta inventada, un método que no casa y una exclusión
        //que sobra, sobre datos sembrados; cada una tiene que caer, y la que está bien, no.
        $sembrado = self::apiCoverage(
            [
                ['name' => 'zz-doc', 'method' => 'GET', 'pattern' => '/zz-doc[/]', 'requireLogin' => false],
                ['name' => 'zz-sin-doc', 'method' => 'GET', 'pattern' => '/zz-sin-doc[/]', 'requireLogin' => false],
                ['name' => 'zz-api', 'method' => 'POST', 'pattern' => '/core/api/zz[/]', 'requireLogin' => true],
                ['name' => 'zz-panel', 'method' => 'GET', 'pattern' => '/admin/zz[/]', 'requireLogin' => true],
            ],
            ['paths' => ['/zz-doc/' => ['get' => ['x-piecesphp-ruta' => 'zz-doc']], '/zz-inventada/' => ['get' => ['x-piecesphp-ruta' => 'zz-inventada']], '/core/api/zz/' => ['get' => ['x-piecesphp-ruta' => 'zz-api']]]],
            ['zz-panel' => 'sobra']
        );
        $esperado = ['zz-inventada', 'zz-api', 'zz-sin-doc', 'zz-panel'];
        $cazadas = array_values(array_filter($esperado, static fn (string $n): bool => count(array_filter($sembrado['failures'], static fn (string $f): bool => str_contains($f, "«{$n}»"))) === 1));
        if ($cazadas !== $esperado || count($sembrado['failures']) !== 4) {
            return ['canario muerto: sobre datos sembrados no caen exactamente las cuatro rutas malas (' . implode('; ', $sembrado['failures']) . '): la comprobación no miró nada.'];
        }

        $result = self::apiCoverage($inventory, $spec, $exclusions['excluidas']);
        $failures = $result['failures'];

        $output = [];
        $code = 0;
        //RETORNO-IGNORADO: lo que cuenta es $code y las líneas de $output, y se comprueban.
        exec(escapeshellarg($root . '/bin/api-docs') . ' --check 2>&1', $output, $code);
        if ($code !== 0) {
            $failures[] = 'bin/api-docs --check (código ' . $code . '): ' . implode(' · ', array_map('trim', $output));
        }

        if ($failures === []) {
            echoTerminal("\e[94mINFO:\e[39m documentación de la API: {$result['documented']} operación(es) con su ruta, "
                . "{$result['public']} ruta(s) sin sesión o con /api/ ({$result['excluded']} excluidas con motivo) y las páginas al día (bin/api-docs --check).");
        }
        return $failures;
    }

    /**
     * La parte de datos de la comprobación 65, sin disco: el inventario, la especificación y las excluidas (nombre => motivo).
     *
     * @param array<int,mixed> $inventory
     * @param array<string,mixed> $spec
     * @param array<string,mixed> $exclusions
     * @return array{failures:string[],documented:int,public:int,excluded:int}
     */
    public static function apiCoverage(array $inventory, array $spec, array $exclusions): array
    {
        $routes = [];
        foreach ($inventory as $route) {
            if (is_array($route) && is_string($route['name'] ?? null)) {
                $routes[$route['name']] = $route;
            }
        }
        $failures = [];
        $documented = [];
        $operations = 0;
        foreach (is_array($spec['paths'] ?? null) ? $spec['paths'] : [] as $path => $item) {
            foreach (is_array($item) ? $item : [] as $method => $operation) {
                if (!is_array($operation) || !in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }
                $operations++;
                $name = $operation['x-piecesphp-ruta'] ?? null;
                if (!is_string($name) || $name === '') {
                    $failures[] = "la operación " . strtoupper($method) . " {$path} no lleva x-piecesphp-ruta.";
                    continue;
                }
                $documented[$name] = true;
                if (!isset($routes[$name])) {
                    $failures[] = "la operación " . strtoupper($method) . " {$path} cita la ruta «{$name}», que no existe en el inventario.";
                    continue;
                }
                $methods = explode('|', (string) ($routes[$name]['method'] ?? ''));
                if (!in_array(strtoupper($method), $methods, true)) {
                    $failures[] = "la operación " . strtoupper($method) . " {$path} cita la ruta «{$name}», que es " . implode('|', $methods) . '.';
                }
            }
        }
        $public = 0;
        $excluded = 0;
        foreach ($routes as $name => $route) {
            $isPublic = ($route['requireLogin'] ?? true) === false || str_contains((string) ($route['pattern'] ?? ''), '/api/');
            if (!$isPublic) {
                continue;
            }
            $public++;
            if (isset($documented[$name])) {
                continue;
            }
            if (array_key_exists($name, $exclusions)) {
                $excluded++;
                if (!is_string($exclusions[$name]) || trim($exclusions[$name]) === '') {
                    $failures[] = "la ruta «{$name}» está excluida sin motivo en " . self::API_EXCLUSIONS_RELATIVE_PATH . '.';
                }
                continue;
            }
            $failures[] = "la ruta «{$name}» (" . ($route['method'] ?? '') . ' ' . ($route['pattern'] ?? '') . ') es pública o de /api/ y no está en '
                . self::API_SPEC_RELATIVE_PATH . ' ni excluida con su motivo en ' . self::API_EXCLUSIONS_RELATIVE_PATH . '.';
        }
        foreach ($exclusions as $name => $reason) {
            $route = $routes[$name] ?? null;
            $stillPublic = is_array($route) && (($route['requireLogin'] ?? true) === false || str_contains((string) ($route['pattern'] ?? ''), '/api/'));
            if (!$stillPublic || isset($documented[$name])) {
                $failures[] = "la exclusión «{$name}» sobra: " . (isset($documented[$name]) ? 'ya está documentada.' : 'no es una ruta pública ni de /api/ del inventario.');
            }
        }
        return ['failures' => $failures, 'documented' => $operations, 'public' => $public, 'excluded' => $excluded];
    }

    /**
     * 66. Cada herramienta del servidor MCP del panel (McpToolRegistry, ADR 0075 §6) exige el permiso de una ruta que
     * existe, y su inputSchema está dentro del subconjunto que admite McpProtocol::schemaProblem(), la misma validación
     * del constructor de McpTool. Una herramienta con la ruta mal escrita no la vería nadie y nadie lo notaría.
     *
     * @return string[]
     */
    protected static function checkMcpTools(): array
    {
        //Canario: la validación que se reutiliza rechaza lo que tiene que rechazar.
        if (\PiecesPHP\Core\Mcp\McpProtocol::schemaProblem(['type' => 'object', 'properties' => ['zz' => ['type' => 'array']], 'additionalProperties' => false]) === null) {
            return ['canario muerto: McpProtocol::schemaProblem() acepta una propiedad de tipo array: la comprobación no miró nada'];
        }
        $routes = get_routes();
        $routes = is_array($routes) ? $routes : [];
        $failures = [];
        $tools = \PiecesPHP\Core\Mcp\McpToolRegistry::all();
        foreach ($tools as $key => $tool) {
            if (!array_key_exists($tool->permissionRoute(), $routes)) {
                $failures[] = "«{$key}» exige el permiso de la ruta «{$tool->permissionRoute()}», que no está registrada: no la vería nadie";
            }
            $problem = \PiecesPHP\Core\Mcp\McpProtocol::schemaProblem($tool->inputSchema());
            if ($problem !== null) {
                $failures[] = "«{$key}»: su inputSchema no vale: {$problem}";
            }
        }
        echoTerminal('INFO: 66 herramientas MCP del panel: ' . count($tools) . ' registrada(s) (' . implode(', ', array_keys($tools)) . '), contra ' . count($routes) . ' ruta(s); ' . count($failures) . ' fallo(s).');
        return $failures;
    }

    /**
     * 64. El editor y el compilador leen JSON válido, y ningún JS propio vuelve a las referencias `/// <reference path>`
     * (decisión del PO, 2026-11-06). jsconfig.json y src/statics/core/ts/tsconfig.json se leen con json_decode estricto:
     * TypeScript tolera una coma final, pero el editor la marca como problema y gulp lee el tsconfig. Y los .js versionados de
     * src/ (sin vendor, plugins ni .min.js) no llevan la directiva: el jsconfig.json ya le da al editor todos los archivos, y
     * una referencia a una ruta que no existe es un error del editor.
     *
     * @return string[]
     */
    protected static function checkEditorConfigs(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);
        $failures = [];
        foreach (self::EDITOR_CONFIG_RELATIVE_PATHS as $relative) {
            $text = @file_get_contents($root . '/' . $relative);
            if (!is_string($text)) {
                $failures[] = "{$relative}: no existe o no se puede leer.";
                continue;
            }
            try {
                $decoded = json_decode($text, true, 512, \JSON_THROW_ON_ERROR);
                if (!is_array($decoded) || !is_array($decoded['compilerOptions'] ?? null)) {
                    $failures[] = "{$relative}: es JSON, pero sin el objeto compilerOptions.";
                }
            } catch (\JsonException $e) {
                $failures[] = "{$relative}: no es JSON estricto ({$e->getMessage()}); una coma final o un comentario lo rompen.";
            }
        }

        //Canario: cae la directiva con espacios delante y sin ellos; no caen un comentario normal ni una que no sea `path`.
        $sembrado = "/// <reference path=\"a.js\" />\n  ///<reference path='b.js'/>\n// /// <reference path=\"c.js\" />\n/// <reference types=\"jquery\" />\n";
        if (self::jsReferenceLines($sembrado) !== [1, 2]) {
            return array_merge($failures, ['canario muerto: el patrón no separa la directiva /// <reference path> de un comentario: la comprobación no miró nada']);
        }
        if (!is_dir($root . '/.git')) {
            echoTerminal("\e[94mINFO:\e[39m referencias /// en los JS: sin .git no hay universo que medir; no se comprueba.");
            return $failures;
        }
        $scripts = array_values(array_filter(
            self::nulSeparated('git -C ' . escapeshellarg($root) . " -c core.quotePath=false ls-files -z -- 'src/**/*.js'"),
            static fn (string $f): bool => !str_contains($f, '/vendor/') && !str_contains($f, '/plugins/') && !str_ends_with($f, '.min.js')
        ));
        if ($scripts === []) {
            return array_merge($failures, ['canario muerto: git no lista ningún .js propio de src/; la comprobación no miró nada']);
        }
        foreach ($scripts as $relative) {
            $text = @file_get_contents($root . '/' . $relative);
            if (!is_string($text)) {
                $failures[] = "{$relative}: no se pudo leer";
                continue;
            }
            foreach (self::jsReferenceLines($text) as $line) {
                $failures[] = "{$relative}:{$line} — /// <reference path>: quítala; el jsconfig.json ya le da al editor todos los archivos.";
            }
        }

        if ($failures === []) {
            echoTerminal("\e[94mINFO:\e[39m editor: " . count(self::EDITOR_CONFIG_RELATIVE_PATHS) . ' configuración(es) en JSON estricto y '
                . count($scripts) . ' JS propio(s) sin /// <reference path>.');
        }
        return $failures;
    }

    /**
     * Las líneas (desde 1) que son una directiva `/// <reference path=…>`.
     *
     * @param string $text
     * @return int[]
     */
    protected static function jsReferenceLines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            if (preg_match('/^\s*\/\/\/\s*<reference\s+path\s*=/', $line) === 1) {
                $lines[] = $index + 1;
            }
        }
        return $lines;
    }

    /**
     * 54. Ningún color escrito a mano en el SCSS del panel (criterio del PO, «colores solo por variable»; bloque HF): cada
     * color es una variable de SCSS con nombre de su papel, en la paleta de src/statics/core/sass/includes/_variables.scss
     * si lo usan dos o más hojas, o arriba de su hoja (.agents/context/16-frontend-arquitectura.md §5).
     *
     * Universo: las .scss versionadas de src/, sin vendor, plugins ni la zona pública (src/statics/sass/). En cada línea se
     * quita lo que va tras «//» y se saltan las que DEFINEN una variable (empiezan por «$» o «--»); cuenta cada «#» con 3 a
     * 8 cifras hex y cada rgb()/rgba() que no lleve var() dentro. No ve un color con nombre (red, white) ni uno tras un «//»
     * que no sea comentario, como el de una url(http://…).
     *
     * @return string[]
     */
    protected static function checkLooseColorsInPanelScss(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);
        if (!is_dir($root . '/.git')) {
            echoTerminal("\e[94mINFO:\e[39m colores del SCSS del panel: sin .git no hay universo que medir; no se comprueba.");
            return [];
        }

        $sheets = array_values(array_filter(
            self::nulSeparated('git -C ' . escapeshellarg($root) . " -c core.quotePath=false ls-files -z -- 'src/**/*.scss'"),
            static fn (string $f): bool => !str_contains($f, '/vendor/') && !str_contains($f, '/plugins/') && !str_starts_with($f, 'src/statics/sass/')
        ));
        //Canario: sin hojas, «0 colores sueltos» se diría sin haber mirado.
        if ($sheets === []) {
            return ['canario muerto: git no lista ninguna .scss del panel; la comprobación no miró nada'];
        }

        $failures = [];
        foreach ($sheets as $relative) {
            $lines = @file($root . '/' . $relative, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                $failures[] = "{$relative}: no se pudo leer";
                continue;
            }
            foreach ($lines as $index => $line) {
                $code = explode('//', $line, 2)[0];
                $trimmed = ltrim($code);
                if (str_starts_with($trimmed, '$') || str_starts_with($trimmed, '--')) {
                    continue;
                }
                $colors = preg_match_all('/#[0-9a-fA-F]{3,8}\b/', $code, $matches) > 0 ? $matches[0] : [];
                $offset = 0;
                while (preg_match('/rgba?\(/', $code, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
                    $start = $match[0][1];
                    $i = $start + strlen($match[0][0]);
                    $depth = 1;
                    while ($i < strlen($code) && $depth > 0) {
                        $depth += $code[$i] === '(' ? 1 : ($code[$i] === ')' ? -1 : 0);
                        $i++;
                    }
                    $call = substr($code, $start, $i - $start);
                    if (!str_contains($call, 'var(')) {
                        $colors[] = $call;
                    }
                    $offset = $i;
                }
                foreach ($colors as $color) {
                    $failures[] = $relative . ':' . ($index + 1) . " — {$color}: color suelto; ponlo en una variable de SCSS con nombre de su papel"
                        . ' (en la paleta de src/statics/core/sass/includes/_variables.scss si lo usan dos o más hojas; si no, arriba de su hoja).';
                }
            }
        }

        if ($failures === []) {
            echoTerminal("\e[94mINFO:\e[39m colores del SCSS del panel: " . count($sheets) . ' hoja(s), 0 colores sueltos. No mira la zona pública'
                . ' (src/statics/sass/), los plugins, lo que va tras «//» ni las líneas que definen una variable.');
        }
        return $failures;
    }

    /**
     * 55. Toda dirección a un archivo local dentro de un .scss propio se escribe con static-url(), que al compilar le pone
     * la huella de su contenido (ADR 0067; la función la declara sassCompileAdapter() de src/gulpfile.js). Sin ella el
     * archivo va sin sello y el navegador lo revalida en cada visita.
     *
     * Universo: las .scss versionadas de src/, sin vendor ni node_modules. Cae todo url( cuya dirección no empiece por
     * static-url(, http:, https:, // ni data:, y todo @import de una hoja .css local entre comillas; un @import de un módulo
     * de Sass (sin url( ni .css) no es una dirección. No mira las líneas que empiezan por «//», «/*» o «*».
     *
     * @return string[]
     */
    protected static function checkScssStaticUrls(): array
    {
        //Canario: cae el url() suelto y el @import url() local; no caen static-url(), data:, lo externo ni un módulo de Sass.
        $sembrado = "a { background: url('../a.png'); }\n@import url('../f.css');\nb { background: url(static-url('../a.png')); }\n"
            . "c { background: url(\"data:image/png;base64,xx\"); }\nd { background: url(https://x); }\n@import 'parcial';\n";
        if (array_keys(self::scssUnstampedAddresses($sembrado)) !== [1, 2]) {
            return ['canario muerto: el patrón no separa una dirección suelta de static-url(), data:, lo externo o un módulo de Sass: la comprobación no miró nada'];
        }

        $repoRoot = rtrim(str_replace('\\', '/', basepath('')), '/');
        $root = dirname($repoRoot);
        if (!is_dir($root . '/.git')) {
            echoTerminal("\e[94mINFO:\e[39m direcciones del SCSS: sin .git no hay universo que medir; no se comprueba.");
            return [];
        }

        $sheets = array_values(array_filter(
            self::nulSeparated('git -C ' . escapeshellarg($root) . " -c core.quotePath=false ls-files -z -- 'src/**/*.scss'"),
            static fn (string $f): bool => !str_starts_with($f, 'src/vendor/') && !str_contains($f, '/node_modules/')
        ));
        if ($sheets === []) {
            return ['canario muerto: git no lista ninguna .scss de src/; la comprobación no miró nada'];
        }

        $failures = [];
        $addresses = 0;
        foreach ($sheets as $relative) {
            $text = @file_get_contents($root . '/' . $relative);
            if ($text === false) {
                $failures[] = "{$relative}: no se pudo leer";
                continue;
            }
            $addresses += preg_match_all('/(?<![\w-])url\(|@import\b/', $text);
            foreach (self::scssUnstampedAddresses($text) as $line => $address) {
                $failures[] = "{$relative}:{$line} — {$address}: dirección a un archivo local sin huella; escríbela con url(static-url('…')) (ADR 0067)";
            }
        }

        if ($failures === []) {
            echoTerminal("\e[94mINFO:\e[39m direcciones del SCSS: " . count($sheets) . " hoja(s), {$addresses} url( o @import, ninguna a un archivo local sin static-url().");
        }
        return $failures;
    }

    /**
     * 56. Cada celda de la matriz de permisos medida por HTTP (files/dev/permissions-matrix.json, `bin/walk-matrix`) dice lo
     * que declara su ruta (files/dev/permissions-declared.json): sin `require_login`, CONCEDE a todos; con él, sin sesión
     * NIEGA, el tipo que tiene la ruta en sus roles CONCEDE y el que no, NIEGA (src/index.php §8 y Roles::hasPermissions()).
     * Sin red: lee los dos artefactos. G17-17.
     *
     * Fuera por regla, porque el instrumento no puede medirlas: los estáticos de módulo pedidos sin archivo (la URL acaba en
     * `/statics/` o `/statics-resolver/`: 404 o 403 de «no hay archivo»), y las `terminal-*`, que fuera de la terminal no se
     * sirven. Lo que discrepa por un motivo del producto va en files/dev/permissions-matrix-exceptions.json con su motivo.
     * Falla si una celda discrepa sin excepción, si una excepción sobra o si nombra una ruta que no existe.
     * PCSPHP_PERMISSIONS_MATRIX lee otra matriz, solo para provocarla.
     *
     * @return string[]
     */
    protected static function checkPermissionsMatrixAgainstDeclared(): array
    {
        //Canario: cae la discrepancia sin excepción y la excepción que sobra; la discrepancia con excepción, no.
        $celda = static fn (string $clase): array => ['clase' => $clase, 'codigo' => $clase === 'CONCEDE' ? 200 : 403];
        $matrizSembrada = [
            'zz-a' => ['url' => '/zz-a/', 'filas' => ['zz (0)' => $celda('CONCEDE'), 'zz (1)' => $celda('CONCEDE')]],
            'zz-b' => ['url' => '/zz-b/', 'filas' => ['zz (0)' => $celda('CONCEDE'), 'zz (1)' => $celda('CONCEDE')]],
            'zz-c' => ['url' => '/zz-c/', 'filas' => ['zz (0)' => $celda('CONCEDE'), 'zz (1)' => $celda('NIEGA')]],
            'zz-modulo' => ['url' => '/zz/statics/', 'filas' => ['zz (0)' => $celda('NIEGA')]],
        ];
        $declaradoSembrado = array_fill_keys(['zz-a', 'zz-b', 'zz-c', 'zz-modulo'], ['requireLogin' => true, 'roles' => [0]]);
        $excepcionesSembradas = [
            ['ruta' => 'zz-b', 'tipos' => [1], 'sin_sesion' => false, 'motivo' => 'x'],
            ['ruta' => 'zz-c', 'tipos' => [1], 'sin_sesion' => false, 'motivo' => 'x'],
        ];
        $canario = self::permissionsMatrixDiscrepancies($matrizSembrada, $declaradoSembrado, $excepcionesSembradas);
        if (count($canario) !== 2 || !str_starts_with($canario[0], 'zz-a') || !str_starts_with($canario[1], 'zz-c')) {
            return ['canario muerto: no distingue una discrepancia sin excepción, una con excepción y una excepción que sobra: la comprobación no miró nada'];
        }

        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $rutaMatriz = getenv('PCSPHP_PERMISSIONS_MATRIX') ?: $root . '/files/dev/permissions-matrix.json';
        $matriz = json_decode((string) @file_get_contents($rutaMatriz), true);
        $declarado = json_decode((string) @file_get_contents($root . '/files/dev/permissions-declared.json'), true);
        $excepciones = json_decode((string) @file_get_contents($root . '/' . self::PERMISSIONS_MATRIX_EXCEPTIONS_RELATIVE_PATH), true);
        if (!is_array($matriz['matriz'] ?? null) || !is_array($declarado['rutas'] ?? null) || !is_array($excepciones['excepciones'] ?? null)) {
            return ['no se pudo leer la matriz, lo declarado o ' . self::PERMISSIONS_MATRIX_EXCEPTIONS_RELATIVE_PATH . ': la comprobación no miró nada'];
        }

        $failures = self::permissionsMatrixDiscrepancies($matriz['matriz'], $declarado['rutas'], $excepciones['excepciones']);
        if ($failures === []) {
            $celdas = array_sum(array_map(static fn ($fila): int => is_array($fila['filas'] ?? null) ? count($fila['filas']) : 0, $matriz['matriz']));
            echoTerminal("\e[94mINFO:\e[39m matriz de permisos: " . count($matriz['matriz']) . " ruta(s) y {$celdas} celda(s) contra lo declarado; "
                . count($excepciones['excepciones']) . ' excepción(es) con su motivo, todas necesarias. Fuera por regla: estáticos de módulo, statics-files y terminal-*.');
        }
        return $failures;
    }

    /**
     * 57. Cada cita `bin/cli <acción>` de la documentación (los .md versionados de source-docs/) nombra una acción que
     * existe: una de CliActions o una tarea de la terminal, las mismas que lista `bin/cli _list-actions`. G17-12.
     *
     * La acción es la primera palabra tras `bin/cli`, sin opciones. No cuentan, por regla: un marcador (lleva `<`, `{` o
     * `$`, o es `...`), y la acción que el mismo documento declara con `CliActions::make('…')`, que es el ejemplo de la guía.
     * En un clon, tampoco las que la distribución excluye a propósito y su marca nombra (Distribution::excludedActions()).
     *
     * @return string[]
     */
    protected static function checkDocumentedCliActions(): array
    {
        $excluidas = Distribution::excludedActions();
        $acciones = self::documentedCliKnownActions();
        //Canario: cae la acción inventada; no caen una que existe, los marcadores ni el ejemplo que el texto declara.
        $sembrado = "bin/cli verify-integrity\nbin/cli zz-accion-inventada\nbin/cli <accion>\nbin/cli ...\nCliActions::make('zz-ejemplo', fn () => 1);\nbin/cli zz-ejemplo\n";
        if (!in_array('verify-integrity', $acciones, true) || self::documentedCliActionsMissing($sembrado, $acciones) !== [2 => 'zz-accion-inventada']) {
            return ['canario muerto: no separa una acción que no existe de una que sí, de un marcador o del ejemplo de la guía: la comprobación no miró nada'];
        }

        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $documentos = array_values(array_filter(
            self::nulSeparated('git -C ' . escapeshellarg($root) . " -c core.quotePath=false ls-files -z -- 'source-docs/*.md'"),
            static fn (string $f): bool => is_file($root . '/' . $f)
        ));
        if ($documentos === []) {
            return ['canario muerto: git no lista ningún .md de source-docs/: la comprobación no miró nada'];
        }

        $failures = [];
        $citas = 0;
        foreach ($documentos as $documento) {
            $texto = (string) file_get_contents($root . '/' . $documento);
            $citas += preg_match_all('/bin\/cli\s+[^\s-]/', $texto);
            foreach (self::documentedCliActionsMissing($texto, $acciones) as $linea => $accion) {
                $failures[] = "{$documento}:{$linea} cita `bin/cli {$accion}`, que no es ninguna acción de bin/cli (bin/cli _list-actions)";
            }
        }
        if ($failures === []) {
            echoTerminal("\e[94mINFO:\e[39m acciones de bin/cli en la documentación: {$citas} cita(s) en " . count($documentos) . ' .md de source-docs/, todas existen.'
                . ' No cuentan los marcadores ni el ejemplo que declara el propio documento'
                . ($excluidas !== [] ? '; ' . count($excluidas) . ' acción(es) que la distribución excluye, según ' . Distribution::MARK_FILE . '.' : '.'));
        }
        return $failures;
    }

    /**
     * Las acciones que una cita de la documentación puede nombrar: las de CliActions, las tareas de la terminal y, en un
     * clon, las que la distribución excluye a propósito según su marca.
     *
     * @param string|null $markRoot La raíz donde se busca la marca; por defecto, la de esta instalación (las pruebas pasan otra).
     * @return string[]
     */
    protected static function documentedCliKnownActions(?string $markRoot = null): array
    {
        $tareas = get_config('terminalTaskAvailablesVerbose');
        return array_merge(CliActions::listActionNames(), array_map(static fn ($t): string => (string) ($t['name'] ?? ''), is_array($tareas) ? $tareas : []), Distribution::excludedActions($markRoot));
    }

    /**
     * Las citas `bin/cli <acción>` de un texto que no existen, por línea (la primera de cada línea).
     *
     * @param string $text
     * @param string[] $actions
     * @return array<int,string>
     */
    protected static function documentedCliActionsMissing(string $text, array $actions): array
    {
        //RETORNO-IGNORADO: sin ninguna declaración, $declared[1] queda vacío y no añade nada.
        preg_match_all("/CliActions::make\\(\\s*['\"]([^'\"]+)['\"]/", $text, $declared);
        $known = array_flip(array_merge($actions, $declared[1]));
        $missing = [];
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            if (preg_match_all('/bin\/cli\s+([^\s`\'"|;&()\[\]]+)/', $line, $matches) < 1) {
                continue;
            }
            foreach ($matches[1] as $action) {
                $action = rtrim($action, '.,:');
                if ($action === '' || $action[0] === '-' || $action === '...' || $action === '…' || preg_match('/[<{$]/', $action) === 1) {
                    continue;
                }
                if (!isset($known[$action])) {
                    $missing[$index + 1] ??= $action;
                }
            }
        }
        return $missing;
    }

    /**
     * 60. Lo público no enseña a atacar (regla 40 §6bis): un código en línea de una sección del CHANGELOG con «seguridad»
     * en el título no nombra una clase, un método ni una variable, salvo lo permitido; y CHANGELOG.md, los .md de
     * source-docs/ y los README no llevan una forma de reproducir un ataque. Su cota: solo ve las secciones con esa
     * palabra en el título, y no entiende prosa.
     *
     * @return string[]
     */
    protected static function checkPublicSecurityDocs(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        //Canario: cuentan las cuatro formas, también bajo un ###; no cuentan ni el código normal, ni un bloque, ni otra sección.
        $sembrado = "# 1\n## Corrige — SEGURIDAD: algo\n`Zz::a()` `zz()` `\$zz` `zz(\$a)` `zz`\n```\n`Zz::bloque()`\n```\n### Sub\n`Zz::b`\n## Otra\n`Zz::c()`\n";
        $sembrados = self::securitySectionCodes($sembrado);
        $nombrados = array_values(array_filter($sembrados['codigos'], static fn (array $c): bool => self::codeNamesInternals($c[1])));
        if ($sembrados['secciones'] !== 1 || count($sembrados['codigos']) !== 6 || array_column($nombrados, 1) !== ['Zz::a()', 'zz()', '$zz', 'zz($a)', 'Zz::b']
            || self::attackFormIn('una uNiOn sElEcT aquí') !== 'UNION SELECT' || self::attackFormIn('nada') !== null) {
            return ['canario muerto: no separa lo que una sección de seguridad no debe nombrar: la comprobación no miró nada (' . json_encode($sembrados, \JSON_UNESCAPED_UNICODE) . ')'];
        }

        $declarado = json_decode((string) @file_get_contents($root . '/' . self::PUBLIC_SECURITY_DOC_ALLOWED_RELATIVE_PATH), true);
        if (!is_array($declarado['permitidos'] ?? null)) {
            return ['no se pudo leer ' . self::PUBLIC_SECURITY_DOC_ALLOWED_RELATIVE_PATH . ': la comprobación no miró nada'];
        }
        $changelog = @file_get_contents($root . '/CHANGELOG.md');
        $publicos = array_values(array_filter(
            self::nulSeparated('git -C ' . escapeshellarg($root) . " -c core.quotePath=false ls-files -z -- CHANGELOG.md README.md README.distribucion.md 'source-docs/*.md'"),
            static fn (string $f): bool => is_file($root . '/' . $f)
        ));
        if ($changelog === false || !in_array('CHANGELOG.md', $publicos, true)) {
            return ['canario muerto: git no lista CHANGELOG.md: la comprobación no miró nada'];
        }

        $usos = array_fill_keys($declarado['permitidos'], 0);
        $failures = [];
        $vistos = self::securitySectionCodes($changelog);
        foreach ($vistos['codigos'] as [$linea, $codigo]) {
            if (!self::codeNamesInternals($codigo)) {
                continue;
            }
            if (isset($usos[$codigo])) {
                $usos[$codigo]++;
                continue;
            }
            $failures[] = "CHANGELOG.md:{$linea}, en una sección de seguridad, nombra `{$codigo}`: se cuenta en términos generales; si es una API segura o una instrucción, va en " . self::PUBLIC_SECURITY_DOC_ALLOWED_RELATIVE_PATH;
        }
        foreach ($usos as $codigo => $veces) {
            if ($veces === 0) {
                $failures[] = "«{$codigo}» de " . self::PUBLIC_SECURITY_DOC_ALLOWED_RELATIVE_PATH . ' ya no aparece en ninguna sección de seguridad: sobra';
            }
        }
        foreach ($publicos as $publico) {
            foreach (preg_split('/\R/', (string) file_get_contents($root . '/' . $publico)) ?: [] as $index => $line) {
                $forma = self::attackFormIn($line);
                if ($forma !== null) {
                    $failures[] = "{$publico}:" . ($index + 1) . " lleva «{$forma}»: lo público no enseña a reproducir un ataque";
                }
            }
        }
        echoTerminal("\e[94mINFO:\e[39m lo público no enseña a atacar: {$vistos['secciones']} sección(es) de seguridad del CHANGELOG, "
            . count($vistos['codigos']) . ' código(s) en línea mirados, ' . count($usos) . ' permitido(s); ' . count($publicos)
            . ' documento(s) públicos mirados por formas de ataque. Solo ve secciones con «seguridad» en el título, y no entiende prosa.');
        return $failures;
    }

    /**
     * Los códigos en línea de las secciones `## ` con «seguridad» en el título. Una sección acaba en el siguiente `## ` o `# `.
     *
     * @param string $text
     * @return array{secciones: int, codigos: array<int, array{0: int, 1: string}>} Cada código: [línea, código]
     */
    protected static function securitySectionCodes(string $text): array
    {
        $secciones = 0;
        $codigos = [];
        $dentro = false;
        $enBloque = false;
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $enBloque = !$enBloque;
                continue;
            }
            if ($enBloque) {
                continue;
            }
            if (str_starts_with($line, '## ') || str_starts_with($line, '# ')) {
                $dentro = str_starts_with($line, '## ') && mb_stripos($line, 'seguridad') !== false;
                $secciones += $dentro ? 1 : 0;
            }
            if (!$dentro) {
                continue;
            }
            //RETORNO-IGNORADO: sin código en línea, $tramos[1] queda vacío.
            preg_match_all('/`([^`]*)`/', $line, $tramos);
            foreach ($tramos[1] as $tramo) {
                $codigos[] = [$index + 1, $tramo];
            }
        }
        return ['secciones' => $secciones, 'codigos' => $codigos];
    }

    /**
     * Si un código en línea nombra algo interno: una clase, un método o una variable.
     *
     * @param string $code
     * @return bool
     */
    protected static function codeNamesInternals(string $code): bool
    {
        return str_contains($code, '::') || str_ends_with($code, '()') || str_starts_with($code, '$') || str_contains($code, '($');
    }

    /**
     * La forma de reproducir un ataque que lleva una línea, si lleva alguna.
     *
     * @param string $line
     * @return string|null
     */
    protected static function attackFormIn(string $line): ?string
    {
        foreach (self::PUBLIC_ATTACK_FORMS as $forma) {
            if (mb_stripos($line, $forma) !== false) {
                return $forma;
            }
        }
        return null;
    }

    /**
     * 58. Cada cita `Clase::método(` de la documentación (código en línea o bloque de código de los .md versionados de
     * source-docs/) nombra un método que existe en una clase, interfaz o trait del framework: src/app y los paquetes
     * piecesphp/*, heredados incluidos. Un nombre corto vale si el método está en ALGUNA de las clases que se llaman así.
     * Lo que no es del framework a propósito (un ejemplo, ReactPHP) va en las excepciones, con su motivo. G17-12.
     *
     * @return string[]
     */
    protected static function checkDocumentedMethods(): array
    {
        $inicio = microtime(true);
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $indice = self::frameworkClassIndex($root);
        //Canario: cae la clase inventada y el método que no existe; no caen el que existe (corto y con espacio de nombres),
        //el comodín ni self::.
        $sembrado = "`Config::get_lang()` y `\\PiecesPHP\\Core\\Config::get_lang()`\n`ZzClaseInventada::zz()`\n`Config::zzNoExiste()`\n`*Routes::routes()` `self::zz()`\n";
        $faltan = array_values(array_filter(self::documentedMethodCitations($sembrado), static fn (array $c): bool => !self::documentedMethodExists($c[1], $c[2], $indice)));
        if ($faltan !== [[2, 'ZzClaseInventada', 'zz'], [3, 'Config', 'zzNoExiste']]) {
            return ['canario muerto: no separa un método inexistente de uno que existe, de un comodín o de self::: la comprobación no miró nada (' . json_encode($faltan) . ')'];
        }

        $excepciones = json_decode((string) @file_get_contents($root . '/' . self::DOC_METHOD_EXCEPTIONS_RELATIVE_PATH), true);
        if (!is_array($excepciones['excepciones'] ?? null)) {
            return ['no se pudo leer ' . self::DOC_METHOD_EXCEPTIONS_RELATIVE_PATH . ': la comprobación no miró nada'];
        }
        $documentos = array_values(array_filter(
            self::nulSeparated('git -C ' . escapeshellarg($root) . " -c core.quotePath=false ls-files -z -- 'source-docs/*.md'"),
            static fn (string $f): bool => is_file($root . '/' . $f)
        ));
        if ($documentos === []) {
            return ['canario muerto: git no lista ningún .md de source-docs/: la comprobación no miró nada'];
        }

        $exceptuadas = [];
        foreach ($excepciones['excepciones'] as $excepcion) {
            $exceptuadas[($excepcion['documento'] ?? '') . '|' . ($excepcion['cita'] ?? '')] = 0;
        }
        $failures = [];
        $citas = 0;
        foreach ($documentos as $documento) {
            foreach (self::documentedMethodCitations((string) file_get_contents($root . '/' . $documento)) as [$linea, $clase, $metodo]) {
                $citas++;
                if (self::documentedMethodExists($clase, $metodo, $indice)) {
                    continue;
                }
                $clave = "{$documento}|{$clase}::{$metodo}";
                if (isset($exceptuadas[$clave])) {
                    $exceptuadas[$clave]++;
                    continue;
                }
                $failures[] = "{$documento}:{$linea} cita `{$clase}::{$metodo}(`, que no es un método de ninguna clase del framework (src/app y piecesphp/*)";
            }
        }
        foreach ($exceptuadas as $clave => $usos) {
            if ($usos === 0) {
                $failures[] = "la excepción «{$clave}» de " . self::DOC_METHOD_EXCEPTIONS_RELATIVE_PATH . ' ya no hace falta: o la cita resuelve o ese documento ya no la tiene';
            }
        }
        if ($failures === []) {
            echoTerminal("\e[94mINFO:\e[39m métodos citados en la documentación: {$citas} cita(s) en " . count($documentos) . ' .md de source-docs/; '
                . count($exceptuadas) . ' excepción(es) con su motivo, todas necesarias; ' . count($indice) . ' nombres de clase indexados, '
                . round(microtime(true) - $inicio, 2) . ' s. No cuentan self::, static::, parent:: ni un comodín (`*Routes::`).');
        }
        return $failures;
    }

    /**
     * Las citas `Clase::método(` de un texto markdown que van en código (en línea o en bloque), por línea.
     *
     * @param string $text
     * @return array<int, array{0: int, 1: string, 2: string}> [línea, clase como se escribió sin la barra inicial, método]
     */
    protected static function documentedMethodCitations(string $text): array
    {
        $citas = [];
        $enBloque = false;
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $enBloque = !$enBloque;
                continue;
            }
            //RETORNO-IGNORADO: sin código en línea, $tramos[1] queda vacío.
            preg_match_all('/`([^`]*)`/', $line, $tramos);
            foreach ($enBloque ? [$line] : $tramos[1] as $tramo) {
                //RETORNO-IGNORADO: sin citas, $coincidencias queda vacío.
                preg_match_all('/(?<![\w\\*<{$])(\\\\?[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*)::([A-Za-z_]\w*)\(/', $tramo, $coincidencias, \PREG_SET_ORDER);
                foreach ($coincidencias as $coincidencia) {
                    $clase = ltrim($coincidencia[1], '\\');
                    if (!in_array(strtolower($clase), ['self', 'static', 'parent'], true)) {
                        $citas[] = [$index + 1, $clase, $coincidencia[2]];
                    }
                }
            }
        }
        return $citas;
    }

    /**
     * Las clases, interfaces, traits y enums del framework (src/app y src/vendor/piecesphp/*, sin sus vendor), por nombre
     * corto, leídas por tokens.
     *
     * @param string $root
     * @return array<string, string[]>
     */
    protected static function frameworkClassIndex(string $root): array
    {
        $indice = [];
        foreach (["{$root}/src/app", "{$root}/src/vendor/piecesphp"] as $base) {
            if (!is_dir($base)) {
                continue;
            }
            $archivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($archivos as $archivo) {
                $ruta = $archivo->getPathname();
                if (!$archivo->isFile() || !str_ends_with($ruta, '.php') || str_contains(substr($ruta, strlen($base)), '/vendor/')) {
                    continue;
                }
                $tokens = token_get_all((string) file_get_contents($ruta));
                $espacio = '';
                $total = count($tokens);
                for ($i = 0; $i < $total; $i++) {
                    $token = $tokens[$i];
                    if (!is_array($token)) {
                        continue;
                    }
                    if ($token[0] === \T_NAMESPACE) {
                        $espacio = '';
                        for ($j = $i + 1; $j < $total && $tokens[$j] !== ';' && $tokens[$j] !== '{'; $j++) {
                            if (is_array($tokens[$j]) && in_array($tokens[$j][0], [\T_STRING, \T_NAME_QUALIFIED], true)) {
                                $espacio .= $tokens[$j][1];
                            }
                        }
                        continue;
                    }
                    if (!in_array($token[0], [\T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM], true)) {
                        continue;
                    }
                    //`Clase::class` no declara nada; una clase anónima tampoco tiene nombre.
                    $previo = $i - 1;
                    while ($previo >= 0 && is_array($tokens[$previo]) && $tokens[$previo][0] === \T_WHITESPACE) {
                        $previo--;
                    }
                    if ($previo >= 0 && is_array($tokens[$previo]) && in_array($tokens[$previo][0], [\T_DOUBLE_COLON, \T_NEW], true)) {
                        continue;
                    }
                    $nombre = $i + 2 < $total && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === \T_WHITESPACE && is_array($tokens[$i + 2]) && $tokens[$i + 2][0] === \T_STRING ? $tokens[$i + 2][1] : null;
                    if ($nombre !== null) {
                        $indice[$nombre][] = ltrim("{$espacio}\\{$nombre}", '\\');
                    }
                }
            }
        }
        return $indice;
    }

    /**
     * Si `Clase::método` existe: con espacio de nombres, esa clase; con nombre corto, alguna de las que se llaman así.
     *
     * @param string $clase
     * @param string $metodo
     * @param array<string, string[]> $indice
     * @return bool
     */
    protected static function documentedMethodExists(string $clase, string $metodo, array $indice): bool
    {
        $candidatas = str_contains($clase, '\\') ? [$clase] : array_unique($indice[$clase] ?? []);
        foreach ($candidatas as $candidata) {
            if ((class_exists($candidata) || interface_exists($candidata) || trait_exists($candidata)) && (new \ReflectionClass($candidata))->hasMethod($metodo)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lo que no cuadra entre la matriz y lo declarado, con las excepciones aplicadas: discrepancias, excepciones que sobran
     * y excepciones de rutas que no existen.
     *
     * @param array<mixed> $matriz
     * @param array<mixed> $declarado
     * @param array<mixed> $excepciones
     * @return string[]
     */
    protected static function permissionsMatrixDiscrepancies(array $matriz, array $declarado, array $excepciones): array
    {
        $exceptuadas = [];
        $failures = [];
        foreach ($excepciones as $excepcion) {
            $ruta = (string) ($excepcion['ruta'] ?? '');
            if (!array_key_exists($ruta, $declarado)) {
                $failures[] = "{$ruta}: la excepción nombra una ruta que no existe; quítala";
                continue;
            }
            foreach ((array) ($excepcion['tipos'] ?? []) as $tipo) {
                $exceptuadas[$ruta][(string) $tipo] = true;
            }
            if (($excepcion['sin_sesion'] ?? false) === true) {
                $exceptuadas[$ruta]['sin-sesion'] = true;
            }
        }

        foreach ($matriz as $ruta => $fila) {
            $ruta = (string) $ruta;
            $url = (string) ($fila['url'] ?? '');
            if (str_starts_with($ruta, 'terminal-') || $ruta === 'statics-files' || preg_match('#/statics(-resolver)?/$#', $url) === 1) {
                continue;
            }
            $rutaDeclarada = $declarado[$ruta] ?? null;
            if (!is_array($rutaDeclarada)) {
                $failures[] = "{$ruta}: está en la matriz y no en lo declarado; regenera los dos";
                continue;
            }
            foreach ((array) ($fila['filas'] ?? []) as $identidad => $celda) {
                $tipo = preg_match('/\((\d+)\)$/', (string) $identidad, $m) === 1 ? $m[1] : null;
                $quien = $tipo ?? 'sin-sesion';
                if (!($rutaDeclarada['requireLogin'] ?? false)) {
                    $esperado = 'CONCEDE';
                } elseif ($tipo === null) {
                    $esperado = 'NIEGA';
                } else {
                    $esperado = in_array((int) $tipo, array_map('intval', (array) ($rutaDeclarada['roles'] ?? [])), true) ? 'CONCEDE' : 'NIEGA';
                }
                $clase = (string) ($celda['clase'] ?? '');
                $exceptuada = isset($exceptuadas[$ruta][$quien]);
                if ($clase !== $esperado && !$exceptuada) {
                    $failures[] = "{$ruta} [{$identidad}]: la matriz dice {$clase} (HTTP " . ($celda['codigo'] ?? '?') . ") y lo declarado, {$esperado}; arregla el permiso o escribe la excepción con su motivo";
                } elseif ($clase === $esperado && $exceptuada) {
                    $failures[] = "{$ruta} [{$identidad}]: la excepción sobra, la matriz ya dice lo declarado ({$esperado}); quítala";
                }
                unset($exceptuadas[$ruta][$quien]);
            }
        }
        foreach ($exceptuadas as $ruta => $quienes) {
            foreach (array_keys($quienes) as $quien) {
                $failures[] = "{$ruta} [{$quien}]: la excepción nombra a alguien que la matriz no mide; quítala";
            }
        }
        return $failures;
    }

    /**
     * Las direcciones a un archivo local sin static-url() de un texto SCSS, por número de línea (la primera de cada línea).
     *
     * @param string $text
     * @return array<int,string>
     */
    protected static function scssUnstampedAddresses(string $text): array
    {
        $found = [];
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '*')) {
                continue;
            }
            if (preg_match_all('/(?<![\w-])url\(\s*([\'"]?)([^\'")]*)/', $line, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as $match) {
                    $address = $match[2];
                    if (!str_starts_with($address, 'static-url(') && preg_match('~^(https?:|//|data:)~i', $address) !== 1) {
                        $found[$index + 1] ??= "url({$match[1]}{$address}{$match[1]})";
                    }
                }
            }
            if (preg_match('/@import\s+([^;]*)/', $line, $import) === 1 && preg_match_all('/([\'"])(.*?)\1/', $import[1], $strings, PREG_SET_ORDER) > 0) {
                foreach ($strings as $string) {
                    $address = $string[2];
                    $isCss = preg_match('~\.css([?#].*)?$~i', $address) === 1;
                    if ($isCss && preg_match('~^(https?:|//)~i', $address) !== 1 && !str_contains($import[1], 'url(')) {
                        $found[$index + 1] ??= "@import {$string[1]}{$address}{$string[1]}";
                    }
                }
            }
        }
        return $found;
    }

    /**
     * 77. Ningún include ni require de src/ (sin vendor/ ni local-tests/) puede cargar código de una carpeta de
     * app/config/writable-dirs.txt (ADR 0094). Por tokens: el que solo lleva literales (con __DIR__, dirname(), basepath(),
     * app_basepath() o realpath()) se juzga solo, y falla si un literal nombra una carpeta escribible; el que lleva una
     * variable o una llamada tiene que estar revisado en WRITABLE_INCLUDES_RELATIVE_PATH, con su motivo y su número de
     * apariciones. Una entrada que ya no casa falla: la lista no se pudre. Lo de vendor/ no se mira.
     *
     * @param array<string,string>|null $sources Ruta relativa a src/ => código; null lee src/ del árbol.
     * @param array<int,array{file:string,expression:string,count:int,kind:string,motive:string}>|null $reviewed null lee el JSON.
     * @param string[]|null $writable Las carpetas escribibles; null, las de writable-dirs.txt.
     * @return string[]
     */
    protected static function checkWritableIncludes(?array $sources = null, ?array $reviewed = null, ?array $writable = null): array
    {
        $fromTree = $sources === null;
        $writable ??= SystemHealth::writableDirs();
        $sources ??= self::sourcesOutsideWritable('', $writable);
        if ($reviewed === null) {
            $json = json_decode((string) @file_get_contents(dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/' . self::WRITABLE_INCLUDES_RELATIVE_PATH), true);
            $reviewed = is_array($json) && is_array($json['reviewed'] ?? null) ? $json['reviewed'] : null;
            if ($reviewed === null) {
                return [self::WRITABLE_INCLUDES_RELATIVE_PATH . ' no existe o no es JSON con «reviewed»: sin la revisión, los include dinámicos no se pueden juzgar'];
            }
        }
        $safeCalls = ['dirname', 'basepath', 'app_basepath', 'realpath'];
        $failures = [];
        $found = [];
        $includes = 0;
        $literal = 0;
        foreach ($sources as $relative => $code) {
            if (stripos($code, 'include') === false && stripos($code, 'require') === false) {
                continue;
            }
            $tokens = \PhpToken::tokenize($code);
            $total = count($tokens);
            foreach ($tokens as $i => $token) {
                if (!$token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE])) {
                    continue;
                }
                $includes++;
                //La expresión llega hasta el ; o el cierre del paréntesis que la contiene.
                $expression = [];
                $depth = 0;
                for ($j = $i + 1; $j < $total; $j++) {
                    $part = $tokens[$j];
                    if ($part->text === '(' || $part->text === '[') {
                        $depth++;
                    } elseif ($part->text === ')' || $part->text === ']') {
                        if ($depth === 0) {
                            break;
                        }
                        $depth--;
                    }
                    if ($depth === 0 && in_array($part->text, [';', ',', '?', ':'], true)) {
                        break;
                    }
                    if (!$part->is([T_COMMENT, T_DOC_COMMENT])) {
                        $expression[] = $part;
                    }
                }
                $text = trim((string) preg_replace('/\s+/', ' ', implode('', array_map(fn(\PhpToken $part): string => $part->text, $expression))));
                $literals = '';
                $dynamic = false;
                //Lista blanca: solo literales y números, __DIR__/__FILE__, el punto, la coma, los paréntesis y las llamadas de $safeCalls. Cualquier
                //otro token (una variable, una constante, una función con espacio de nombres, eval…) hace la ruta dinámica.
                foreach ($expression as $part) {
                    if ($part->is(T_CONSTANT_ENCAPSED_STRING)) {
                        $literals .= ' ' . str_replace('\\', '/', substr($part->text, 1, -1));
                    } elseif ($part->is(T_STRING) && in_array(strtolower($part->text), $safeCalls, true)) {
                        continue;
                    } elseif (!$part->is([T_DIR, T_FILE, T_WHITESPACE, T_LNUMBER]) && !in_array($part->text, ['.', '(', ')', ','], true)) {
                        $dynamic = true;
                    }
                }
                $hit = null;
                foreach ($writable as $directory) {
                    if (preg_match('#(^|[\s/])' . preg_quote($directory, '#') . '(/|$|\s)#', $literals) === 1) {
                        $hit = $directory;
                        break;
                    }
                }
                if ($hit !== null || $dynamic) {
                    $found[$relative . "\0" . $text][] = ['line' => $token->line, 'hit' => $hit];
                } else {
                    $literal++;
                }
            }
        }
        $declared = [];
        foreach ($reviewed as $entry) {
            $declared[($entry['file'] ?? '') . "\0" . ($entry['expression'] ?? '')] = $entry;
        }
        foreach ($found as $key => $occurrences) {
            [$relative, $text] = explode("\0", $key, 2);
            $entry = $declared[$key] ?? null;
            $lines = implode(', ', array_column($occurrences, 'line'));
            $hit = $occurrences[0]['hit'];
            if ($entry === null) {
                $failures[] = $hit !== null
                    ? "src/{$relative}:{$lines} incluye «{$text}», que nombra {$hit}, una carpeta que escribe la web: el código va fuera de ella"
                    : "src/{$relative}:{$lines} incluye «{$text}», una ruta que no se puede juzgar sin ejecutarla: revisa de dónde sale y decláralo en " . self::WRITABLE_INCLUDES_RELATIVE_PATH . ' con su motivo';
            } elseif ((int) ($entry['count'] ?? 0) !== count($occurrences)) {
                $failures[] = "src/{$relative}: «{$text}» aparece " . count($occurrences) . " vez/veces (líneas {$lines}) y " . self::WRITABLE_INCLUDES_RELATIVE_PATH . " dice {$entry['count']}: revisa la nueva y ajusta la cuenta";
            } elseif ($hit !== null && ($entry['kind'] ?? '') !== 'excepcion') {
                $failures[] = "src/{$relative}:{$lines} incluye «{$text}», que nombra {$hit}, y su revisión no es una excepción";
            }
            unset($declared[$key]);
        }
        foreach ($declared as $entry) {
            $failures[] = self::WRITABLE_INCLUDES_RELATIVE_PATH . ": «{$entry['expression']}» en src/{$entry['file']} ya no existe: quita la entrada";
        }
        //El canario (LEY 16): en el árbol, sin include que mirar o sin el de app/config/config.php, que siempre está, el instrumento no ve.
        if ($fromTree && ($includes === 0 || $writable === [] || !isset($found["app/core/bootstrap.php\0\$directories['config']"]))) {
            $failures[] = "CANARIO: la comprobación 77 no vio ningún include, ni la lista de writable-dirs.txt, o no vio el de app/config/config.php (bootstrap.php): el instrumento no mide";
        }
        if ($fromTree && $failures === []) {
            $exceptions = count(array_filter($reviewed, fn(array $entry): bool => ($entry['kind'] ?? '') === 'excepcion'));
            echoTerminal("\e[94mINFO:\e[39m 77 código desde carpetas escribibles: " . count($sources) . " archivo(s) PHP de src/ (sin vendor/ ni local-tests/); {$includes} include/require: {$literal} solo con literales, juzgados aquí; " . ($includes - $literal) . ' con variable o llamada, revisados a mano en ' . self::WRITABLE_INCLUDES_RELATIVE_PATH . " ({$exceptions} excepción(es) con su motivo).");
        }
        return $failures;
    }

    /**
     * El código PHP propio bajo una carpeta de src/, sin vendor/, node_modules/ ni local-tests/, y sin lo que hay DENTRO de
     * las carpetas escribibles: son datos (restos de pruebas, vistas compiladas), no el código que se mira.
     *
     * @param string $prefix Relativo a src/, con barra final; vacío, src/ entero.
     * @param string[] $writable
     * @return array<string,string> Ruta relativa a src/ => código
     */
    private static function sourcesOutsideWritable(string $prefix, array $writable): array
    {
        $base = rtrim(str_replace('\\', '/', basepath('')), '/');
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(rtrim($base . '/' . $prefix, '/'), \RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = ltrim(substr(str_replace('\\', '/', (string) $file->getPathname()), strlen($base)), '/');
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || str_starts_with($relative, 'vendor/') || str_contains($relative, '/local-tests/') || str_contains('/' . $relative, '/node_modules/')) {
                continue;
            }
            foreach ($writable as $directory) {
                if (str_starts_with($relative, rtrim($directory, '/') . '/')) {
                    continue 2;
                }
            }
            $sources[$relative] = (string) @file_get_contents((string) $file->getPathname());
        }
        ksort($sources);
        return $sources;
    }

    /**
     * 86. Ninguna llamada a mkdir() en src/app fuera de InheritedDirectory sin estar revisada (ADR 0104 §6): una carpeta que
     * comparten la web y la terminal nace con los permisos de la que la contiene. Por tokens: `mkdir(` y `\mkdir(` como
     * función; ni métodos, ni definiciones, ni comentarios, ni cadenas. Una llamada indirecta ('mkdir' como callable, o un
     * alias de `use function`) no se ve. Una entrada que ya no casa falla: la lista no se pudre.
     *
     * @param array<string,string>|null $sources Ruta relativa a src/ => código; null lee src/app del árbol.
     * @param array<int,array{file:string,count:int,motive:string}>|null $reviewed null lee el JSON.
     * @param bool|null $canary El canario de la LEY 16; null: solo con el árbol.
     * @return string[]
     */
    protected static function checkLooseMkdir(?array $sources = null, ?array $reviewed = null, ?bool $canary = null): array
    {
        $fromTree = $sources === null;
        $canary ??= $fromTree;
        $sources ??= self::sourcesOutsideWritable('app/', SystemHealth::writableDirs());
        if ($reviewed === null) {
            $json = json_decode((string) @file_get_contents(dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/' . self::MKDIR_REVIEWED_RELATIVE_PATH), true);
            $reviewed = is_array($json) && is_array($json['reviewed'] ?? null) ? $json['reviewed'] : null;
            if ($reviewed === null) {
                return [self::MKDIR_REVIEWED_RELATIVE_PATH . ' no existe o no es JSON con «reviewed»: sin la revisión, los mkdir() no se pueden juzgar'];
            }
        }
        $found = [];
        foreach ($sources as $relative => $code) {
            $lines = stripos($code, 'mkdir') !== false ? self::mkdirCallLines($code) : [];
            if ($lines !== []) {
                $found[$relative] = $lines;
            }
        }
        $failures = [];
        //El canario (LEY 16): sin ver los de InheritedDirectory, el instrumento no mide.
        if ($canary && !isset($found[self::MKDIR_OWNER])) {
            $failures[] = 'CANARIO: la comprobación 86 no vio ningún mkdir() en src/' . self::MKDIR_OWNER . ', que los tiene: el instrumento no mide';
        }
        unset($found[self::MKDIR_OWNER]);
        $declared = [];
        foreach ($reviewed as $entry) {
            $declared[(string) ($entry['file'] ?? '')] = $entry;
        }
        foreach ($found as $relative => $lines) {
            $entry = $declared[$relative] ?? null;
            $where = implode(', ', $lines);
            if ($entry === null) {
                $failures[] = "src/{$relative}:{$where} crea una carpeta con mkdir(): usa InheritedDirectory::create(), que copia los permisos de la que la contiene, o decláralo en " . self::MKDIR_REVIEWED_RELATIVE_PATH . ' con su motivo';
            } elseif ((int) ($entry['count'] ?? 0) !== count($lines)) {
                $failures[] = "src/{$relative}: mkdir() aparece " . count($lines) . " vez/veces (líneas {$where}) y " . self::MKDIR_REVIEWED_RELATIVE_PATH . ' dice ' . (int) ($entry['count'] ?? 0) . ': revisa la diferencia y ajusta la cuenta';
            } elseif (trim((string) ($entry['motive'] ?? '')) === '') {
                $failures[] = self::MKDIR_REVIEWED_RELATIVE_PATH . ": src/{$relative} no tiene motivo";
            }
            unset($declared[$relative]);
        }
        foreach (array_keys($declared) as $relative) {
            $failures[] = self::MKDIR_REVIEWED_RELATIVE_PATH . ": src/{$relative} ya no llama a mkdir(): quita la entrada";
        }
        if ($fromTree && $failures === []) {
            echoTerminal("\e[94mINFO:\e[39m 86 carpetas que no heredan permisos: " . count($sources) . ' archivo(s) PHP de src/app (sin local-tests/); ' . array_sum(array_map('count', $found)) . ' mkdir() en ' . count($found) . ' archivo(s) fuera de InheritedDirectory, revisados en ' . self::MKDIR_REVIEWED_RELATIVE_PATH . '.');
        }
        return $failures;
    }

    /**
     * 87. src/permissions.sh es permissions-and-property.sh byte a byte (ADR 0106 §1): el que viaja dentro del sitio es una
     * copia, y dos guiones que divergen dejan permisos distintos. Los dos viajan: en un clon, que falte uno también es un fallo.
     *
     * @param string|null $root Otra raíz que la del repositorio: solo para las suites.
     * @return string[]
     */
    protected static function checkPermissionScriptCopy(?string $root = null): array
    {
        $root = rtrim($root ?? dirname(rtrim(str_replace('\\', '/', basepath('')), '/')), '/');
        [$source, $copy] = self::PERMISSION_SCRIPTS;
        $contents = [];
        foreach (self::PERMISSION_SCRIPTS as $relative) {
            $content = is_file("{$root}/{$relative}") ? @file_get_contents("{$root}/{$relative}") : false;
            if (!is_string($content) || $content === '') {
                return ["{$relative} no existe, está vacío o no se puede leer: tienen que estar los dos, {$source} y su copia, {$copy}"];
            }
            $contents[] = $content;
        }
        return $contents[0] === $contents[1] ? [] : ["{$copy} no es igual que {$source}. Se edita {$source}; rehaga la copia desde la raíz: cp {$source} {$copy}"];
    }

    /**
     * 89 y 90. Imprime los avisos del diseño del sitio público. No devuelve nada: un aviso no puede sumar un fallo.
     *
     * @param string|null $root Otra raíz que la del repositorio: solo para las suites.
     * @return void
     */
    protected static function reportPublicSiteDesign(?string $root = null): void
    {
        $result = self::publicSiteDesignNotices($root);
        foreach ($result['info'] as $line) {
            echoTerminal("\e[94mINFO:\e[39m {$line}");
        }
        foreach ($result['notices'] as $line) {
            echoTerminal("\e[33mAVISO:\e[39m {$line}");
        }
    }

    /**
     * Lo que dicen la 89 (PROJECT.md más viejo que la integración) y la 90 (los guiones y la guía del proyecto). Solo miran en
     * un proyecto con files/design/ y repositorio; si no, una línea dice por qué no. Una excepción sale como aviso.
     *
     * @param string|null $root Otra raíz que la del repositorio: solo para las suites.
     * @param bool|null $processes null, si este PHP puede lanzar git: solo para las suites.
     * @return array{info:string[],notices:string[]}
     */
    protected static function publicSiteDesignNotices(?string $root = null, ?bool $processes = null): array
    {
        $isThisProject = $root === null;
        $root = rtrim($root ?? Distribution::root(), '/');
        if (SiteProjectFiles::isFramework($root)) {
            return self::noPublicSiteDesign('este es el repositorio del framework y el diseño es de cada proyecto');
        }
        if (!is_dir($root . '/' . SiteExporter::DESIGN_DIRECTORY)) {
            return self::noPublicSiteDesign('este proyecto no tiene ' . SiteExporter::DESIGN_DIRECTORY . '/');
        }
        //Sin Shell::withoutShell(): esa cuenta hace salir con 1, y esto solo avisa.
        if (!($processes ?? Shell::available('proc_open'))) {
            return self::noPublicSiteDesign(Shell::reason('proc_open'));
        }
        if (!Repository::exists($root)) {
            return self::noPublicSiteDesign('aquí no hay un repositorio de git con algún commit');
        }
        $result = ['info' => [], 'notices' => []];
        foreach (['89 PROJECT.md contra la integración' => true, '90 archivos del proyecto' => false] as $name => $isProjectFile) {
            try {
                $found = $isProjectFile ? self::staleProjectFileNotices($root) : self::projectFilesNotices($root, $isThisProject ? PublicSite::activeSite() : null);
            } catch (\Throwable $e) {
                $found = ['info' => [], 'notices' => ["{$name}: no se pudo mirar. " . MarkRules::printable(explode("\n", (string) $e, 2)[0])]];
            }
            $result = ['info' => [...$result['info'], ...$found['info']], 'notices' => [...$result['notices'], ...$found['notices']]];
        }
        return $result;
    }

    /**
     * @param string $why
     * @return array{info:string[],notices:string[]}
     */
    private static function noPublicSiteDesign(string $why): array
    {
        return ['info' => ["89 y 90 diseño del sitio público: nada que mirar, {$why}."], 'notices' => []];
    }

    /**
     * 89. Lo que cambió después del último commit de PROJECT.md, que es lo que para o avisa al exportar.
     *
     * @param string $root
     * @return array{info:string[],notices:string[]}
     */
    private static function staleProjectFileNotices(string $root): array
    {
        $file = SiteExporter::DESIGN_DIRECTORY . '/' . SiteExporter::PROJECT_FILE;
        if (!is_file("{$root}/{$file}")) {
            return ['info' => ["89 PROJECT.md contra la integración: nada que mirar, no existe {$file}."], 'notices' => []];
        }
        $uncommitted = Repository::uncommitted($root, [$file]);
        if ($uncommitted === null) {
            throw new \RuntimeException('git no contesta');
        }
        if ($uncommitted !== []) {
            return ['info' => ["89 PROJECT.md contra la integración: nada que mirar, {$file} está sin commitear."], 'notices' => []];
        }
        $stale = SiteExporter::staleProjectFile($root);
        $notices = [];
        if ($stale['required'] !== []) {
            $notices[] = "89 {$file} es más viejo que la integración: después de su último commit cambió lo que el proyecto entrega al diseñador: " . self::listedFiles($stale['required'])
                . '. El siguiente paquete para el diseñador se parará. Revísalo y commitéalo; si no hay nada que cambiar en él, exporta con force=yes.';
        }
        if ($stale['declaring'] !== []) {
            $notices[] = "89 después del último commit de {$file} cambió el código que declara el contrato del diseño: " . self::listedFiles($stale['declaring'])
                . '. Puede haber cambiado por otra cosa, y no para el paquete: mira si PROJECT.md sigue diciendo la verdad. El aviso se va con su siguiente commit.';
        }
        $delivered = count(SiteContract::projectFiles()) + count(SiteContract::starterFiles());
        return $notices !== [] ? ['info' => [], 'notices' => $notices] : ['info' => ["89 PROJECT.md contra la integración: al día. Mirados, {$delivered} archivo(s) que el proyecto entrega y " . count(SiteContract::declaringFiles()) . ' que declaran el contrato.'], 'notices' => []];
    }

    /**
     * 90. Los dos guiones y la guía que escribe public-site-project-files. Sin un diseño adaptado ni importado no se mira: la
     * orden todavía no se puede lanzar.
     *
     * @param string $root
     * @param string|null $activeSite
     * @return array{info:string[],notices:string[]}
     */
    private static function projectFilesNotices(string $root, ?string $activeSite): array
    {
        $site = SiteProjectFiles::resolveSite($root, $activeSite);
        if ($site === null && (glob("{$root}/src/app/view/*/" . PublicSite::MANIFEST) ?: []) === []) {
            return ['info' => ['90 archivos del proyecto: nada que mirar, todavía no hay un diseño adaptado ni importado.'], 'notices' => []];
        }
        $byStatus = [];
        foreach (SiteProjectFiles::status($root, $site) as $file => $status) {
            $byStatus[$status][] = $file;
        }
        $command = InstallationCommands::action('public-site-project-files' . ($site === null ? ' site=<nombre>' : ''));
        $messages = [
            SiteProjectFiles::STATUS_MISSING => "faltan: [files]. Escríbelos con {$command} y commitéalos.",
            SiteProjectFiles::STATUS_OUTDATED => "quedaron viejos: [files]. Los dejó otra versión del framework u otro sitio, o no se pueden ejecutar. Rehazlos con {$command} y commitéalos.",
            SiteProjectFiles::STATUS_EDITED => "cambiados a mano: [files]. {$command} no los pisa: se para sin escribir ninguno. Si el cambio es a propósito, no hay nada que hacer; para volver al del framework, cámbiale el nombre al tuyo y lanza la orden.",
        ];
        $notices = [];
        foreach ($messages as $status => $message) {
            if (isset($byStatus[$status])) {
                $notices[] = '90 archivos del proyecto, ' . str_replace('[files]', self::listedFiles($byStatus[$status]), $message);
            }
        }
        return $notices !== [] ? ['info' => [], 'notices' => $notices] : ['info' => ['90 archivos del proyecto: al día, ' . self::listedFiles($byStatus[SiteProjectFiles::STATUS_OK] ?? []) . '.'], 'notices' => []];
    }

    /**
     * Los nombres de unos archivos para un aviso, con el tope de la exportación y sin caracteres de control.
     *
     * @param string[] $files
     * @return string
     */
    private static function listedFiles(array $files): string
    {
        $more = count($files) - SiteExporter::LISTED_FILES;
        return MarkRules::printable(implode(', ', array_slice($files, 0, SiteExporter::LISTED_FILES))) . ($more > 0 ? " y {$more} más" : '');
    }

    /**
     * Las líneas de un código donde se llama a la función mkdir() (comprobación 86).
     *
     * @param string $code
     * @return int[]
     */
    private static function mkdirCallLines(string $code): array
    {
        $lines = [];
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), fn(\PhpToken $token): bool => !$token->isIgnorable()));
        foreach ($tokens as $i => $token) {
            if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || strcasecmp(ltrim($token->text, '\\'), 'mkdir') !== 0 || ($tokens[$i + 1]->text ?? '') !== '(') {
                continue;
            }
            $previous = $tokens[$i - 1] ?? null;
            //Una definición por referencia (function &mkdir) lleva «&» entre medias.
            if ($previous !== null && $previous->text === '&' && isset($tokens[$i - 2]) && $tokens[$i - 2]->is(T_FUNCTION)) {
                continue;
            }
            if ($previous === null || !$previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW])) {
                $lines[] = $token->line;
            }
        }
        return $lines;
    }

    /**
     * 75. El conmutador de prueba de los módulos (`swapEnabledForTesting`) solo se LLAMA en las suites: fuera, un módulo
     * apagaría en silencio las aprobaciones, el registro de acciones u Organizaciones para todo el proceso (JPW). Por
     * tokens: la definición (`function swapEnabledForTesting`), los comentarios y las cadenas no cuentan. Una llamada
     * dinámica (`[$clase, 'swapEnabledForTesting']`) no se ve.
     *
     * @param array<string,string>|null $sources Ruta relativa a src/ => código; null lee app/ e index.php del árbol.
     * @param bool|null $canary El canario de la LEY 16 (sin archivos o sin llamadas en las suites, falla); null: solo
     * con el árbol. La suite lo pide con fuentes propias para verlo disparar.
     * @return string[]
     */
    protected static function checkTestingSwitchCalls(?array $sources = null, ?bool $canary = null): array
    {
        $fromTree = $sources === null;
        $canary ??= $fromTree;
        if ($sources === null) {
            $base = rtrim(str_replace('\\', '/', basepath('')), '/');
            $sources = [];
            if (is_file($base . '/index.php')) {
                $sources['index.php'] = (string) @file_get_contents($base . '/index.php');
            }
            if (is_dir($base . '/app')) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base . '/app', \RecursiveDirectoryIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                        $relative = ltrim((string) str_replace($base, '', str_replace('\\', '/', (string) $file->getPathname())), '/');
                        $sources[$relative] = (string) @file_get_contents((string) $file->getPathname());
                    }
                }
            }
            ksort($sources);
        }
        $failures = [];
        $inSuites = 0;
        foreach ($sources as $relative => $code) {
            //PHP no distingue mayúsculas en los nombres de método: SwapEnabledForTesting( también es una llamada.
            if (stripos($code, 'swapEnabledForTesting') === false) {
                continue;
            }
            $tokens = \PhpToken::tokenize($code);
            $total = count($tokens);
            foreach ($tokens as $i => $token) {
                if (!$token->is(T_STRING) || strcasecmp($token->text, 'swapEnabledForTesting') !== 0) {
                    continue;
                }
                $previous = $i - 1;
                //Una definición por referencia (function &swapEnabledForTesting) lleva «&» entre medias.
                while ($previous >= 0 && ($tokens[$previous]->isIgnorable() || $tokens[$previous]->text === '&')) {
                    $previous--;
                }
                if ($previous >= 0 && $tokens[$previous]->is(T_FUNCTION)) {
                    continue;
                }
                $next = $i + 1;
                while ($next < $total && $tokens[$next]->isIgnorable()) {
                    $next++;
                }
                if ($next >= $total || $tokens[$next]->text !== '(') {
                    continue;
                }
                //En las suites vale dentro de una función o un cierre. A nivel de archivo correría al incluirse la carpeta,
                //también en una petición web local (Test::registerRoutes), y apagaría el módulo de verdad.
                if (str_starts_with((string) $relative, 'app/core/system-controllers/local-tests/')) {
                    if (self::testingSwitchInsideFunction($tokens, $i)) {
                        $inSuites++;
                        continue;
                    }
                    $failures[] = "{$relative}:{$token->line} llama a swapEnabledForTesting() a nivel de archivo: en una suite, solo dentro de una función o un cierre.";
                    continue;
                }
                $failures[] = "{$relative}:{$token->line} llama a swapEnabledForTesting() fuera de local-tests/: solo las pruebas encienden o apagan un módulo en proceso.";
            }
        }
        //Canario (LEY 16): sin archivos o sin ninguna llamada en las suites, el instrumento no ve.
        if ($canary && (count($sources) === 0 || $inSuites === 0)) {
            $failures[] = 'el instrumento no ve: ' . count($sources) . " archivo(s) leídos y {$inSuites} llamada(s) en local-tests/ (tiene que haber alguna).";
        }
        if ($fromTree) {
            echoTerminal('INFO: 75 conmutador de prueba: ' . count($sources) . ' archivo(s) PHP de app/ e index.php mirados; ' . $inSuites . ' llamada(s) en local-tests/ (no cuentan); ' . count($failures) . ' fuera.');
        }
        return $failures;
    }

    /**
     * Si el token $position cae dentro del cuerpo de una función, un método, un cierre (`function`) o una flecha (`fn`).
     *
     * @param \PhpToken[] $tokens
     * @param int $position
     * @return bool
     */
    protected static function testingSwitchInsideFunction(array $tokens, int $position): bool
    {
        $total = count($tokens);
        $opens = ['{', '(', '['];
        foreach ($tokens as $i => $token) {
            if ($i >= $position) {
                break;
            }
            if ($token->is(T_FUNCTION)) {
                //El cuerpo: la primera «{» antes de un «;» (un método abstracto o un «use function» no tienen).
                $start = null;
                for ($j = $i + 1; $j < $total; $j++) {
                    if ($tokens[$j]->text === ';') {
                        break;
                    }
                    if ($tokens[$j]->text === '{') {
                        $start = $j;
                        break;
                    }
                }
                if ($start === null || $start > $position) {
                    continue;
                }
                $depth = 0;
                for ($j = $start; $j < $total; $j++) {
                    $text = $tokens[$j]->text;
                    if ($text === '{' || $tokens[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                        $depth++;
                    } elseif ($text === '}') {
                        $depth--;
                        if ($depth === 0) {
                            break;
                        }
                    }
                }
                if ($position > $start && $position < $j) {
                    return true;
                }
            } elseif ($token->is(T_FN)) {
                //La flecha: desde «=>» hasta que la expresión se cierra (una «,», un «;» o un cierre de más).
                $start = null;
                for ($j = $i + 1; $j < $total; $j++) {
                    if ($tokens[$j]->is(T_DOUBLE_ARROW)) {
                        $start = $j;
                        break;
                    }
                }
                if ($start === null || $start > $position) {
                    continue;
                }
                $depth = 0;
                for ($j = $start + 1; $j < $total; $j++) {
                    $text = $tokens[$j]->text;
                    if (in_array($text, $opens, true) || $tokens[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                        $depth++;
                    } elseif (in_array($text, ['}', ')', ']'], true)) {
                        if ($depth === 0) {
                            break;
                        }
                        $depth--;
                    } elseif ($depth === 0 && in_array($text, [',', ';'], true)) {
                        break;
                    }
                }
                if ($position > $start && $position < $j) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 81. El literal del nombre de sesión por defecto (`SessionToken::TOKEN_NAME`) no aparece, por tokens, fuera de
     * SessionToken ni de lo declarado en files/dev/session-name-literal-exemptions.json (H427): con un nombre propio
     * (`bin/cli session-name`), un literal escrito busca la sesión donde ya no está. Universo: el PHP de src/ y de bin/,
     * sin vendor/, node_modules/ ni la copia ignorada de phpstan-src/; comentarios y docblocks no cuentan; `HTTP_` delante y las mayúsculas, sí. El JS,
     * el Python y el bash no se miran: el valor por defecto del JS lo vigila la 33. La lista va por archivo con su número
     * exacto y solo encoge. La llama también `bin/cli session-name` al escribir.
     *
     * @param array<string,string>|null $sources Ruta relativa a la raíz del repositorio => código; null lee el árbol.
     * @param array<string,mixed>|null $exemptions Las entradas de la lista; null la lee del árbol.
     * @return string[]
     */
    public static function checkSessionNameLiterals(?array $sources = null, ?array $exemptions = null): array
    {
        $fromTree = $sources === null;
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $literal = SessionToken::TOKEN_NAME;
        $sourceFile = 'src/app/core/psr4/PiecesPHP/Core/SessionToken.php';

        //Canario de dos caras (LEY 16): ve el literal en una cadena y con HTTP_, y NO en un comentario ni dentro de otro nombre.
        $seeded = self::sessionNameLiteralLines("<?php\n\$a = '" . $literal . "';\n// " . $literal . "\n\$b = \$_SERVER['HTTP_" . strtoupper($literal) . "'];\n\$c = 'x" . $literal . "Name';\n");
        if ($seeded !== [2, 4]) {
            return ['canario muerto: el tokenizador no ve el literal sembrado, o cuenta un comentario o un nombre que lo contiene: la comprobación no miró nada'];
        }

        if ($exemptions === null) {
            $registry = json_decode((string) @file_get_contents($root . '/' . self::SESSION_NAME_LITERAL_EXEMPTIONS_RELATIVE_PATH), true);
            $exemptions = is_array($registry) && is_array($registry['files'] ?? null) ? $registry['files'] : null;
            if ($exemptions === null) {
                return ['no se pudo leer ' . self::SESSION_NAME_LITERAL_EXEMPTIONS_RELATIVE_PATH . ': la comprobación no miró nada'];
            }
        }

        if ($sources === null) {
            $sources = [];
            foreach (['src', 'bin'] as $top) {
                if (!is_dir($root . '/' . $top)) {
                    continue;
                }
                $directories = new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($root . '/' . $top, \FilesystemIterator::SKIP_DOTS),
                    //src/app/cache es generado: ahí deja la suite de clone-compare copias enteras del código mientras corre.
                    fn(\SplFileInfo $file): bool => !$file->isDir() || (!in_array($file->getFilename(), ['vendor', 'node_modules', 'phpstan-src'], true) && str_replace('\\', '/', (string) $file->getPathname()) !== $root . '/src/app/cache')
                );
                foreach (new \RecursiveIteratorIterator($directories) as $file) {
                    $path = str_replace('\\', '/', (string) $file->getPathname());
                    $relative = mb_substr($path, mb_strlen($root) + 1);
                    if ($file->isFile() && self::looksLikePhp($relative, $path)) {
                        $sources[$relative] = (string) @file_get_contents($path);
                    }
                }
            }
            ksort($sources);
        }

        $failures = [];
        $found = [];
        foreach ($sources as $relative => $code) {
            if (stripos($code, $literal) === false) {
                continue;
            }
            $lines = self::sessionNameLiteralLines($code);
            if ($lines !== []) {
                $found[(string) $relative] = $lines;
            }
        }

        $inSource = count($found[$sourceFile] ?? []);
        unset($found[$sourceFile]);
        if ($fromTree && $inSource !== 1) {
            $failures[] = $inSource === 0
                ? "CANARIO: {$sourceFile} no lleva el literal «{$literal}»: o la constante se movió o el instrumento no ve"
                : "{$sourceFile} lleva el literal «{$literal}» {$inSource} veces: solo en TOKEN_NAME; lo demás, por tokenName() o headerName()";
        }

        $declared = 0;
        foreach ($found as $relative => $lines) {
            $entry = $exemptions[$relative] ?? null;
            $allowed = is_array($entry) && is_int($entry['count'] ?? null) && trim((string) ($entry['why'] ?? '')) !== '' ? $entry['count'] : null;
            if ($allowed === count($lines)) {
                $declared += $allowed;
                continue;
            }
            $where = $relative . ':' . implode(',', $lines);
            $failures[] = $allowed === null
                ? "{$where} lleva el literal «{$literal}» fuera de SessionToken: usa SessionToken::tokenName() o headerName(); si es a propósito, declara el archivo con su número y su motivo en " . self::SESSION_NAME_LITERAL_EXEMPTIONS_RELATIVE_PATH
                : "{$where} lleva el literal «{$literal}» " . count($lines) . ' vez/veces y ' . self::SESSION_NAME_LITERAL_EXEMPTIONS_RELATIVE_PATH . " declara {$allowed}: la lista no crece, y si bajó, baja el número";
        }
        foreach ($exemptions as $relative => $entry) {
            if (!isset($found[(string) $relative])) {
                $failures[] = self::SESSION_NAME_LITERAL_EXEMPTIONS_RELATIVE_PATH . ": `{$relative}` ya no lleva el literal; la lista solo encoge: quita la entrada";
            }
        }

        if ($fromTree && $failures === []) {
            echoTerminal("\e[94mINFO:\e[39m 81 literal del nombre de sesión: " . count($sources) . " archivo(s) PHP de src/ y bin/ (sin vendor/, node_modules/ ni bin/tools/phpstan-src/); {$inSource} en SessionToken y {$declared} en " . count($found) . ' archivo(s) declarados en ' . self::SESSION_NAME_LITERAL_EXEMPTIONS_RELATIVE_PATH . '; el JS, el Python y el bash no se miran.');
        }
        return $failures;
    }

    /**
     * Las líneas, una por aparición, del literal del nombre de sesión en los tokens de texto (cadenas y HTML suelto).
     *
     * @return int[]
     */
    protected static function sessionNameLiteralLines(string $code): array
    {
        $pattern = '/(?<![A-Za-z0-9_])(?:HTTP_)?' . preg_quote(SessionToken::TOKEN_NAME, '/') . '(?![A-Za-z0-9_])/i';
        $lines = [];
        foreach (\PhpToken::tokenize($code) as $token) {
            //Solo texto: un identificador ($jwtAuth, un espacio de nombres de una biblioteca) no busca la sesión.
            if (!$token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML])) {
                continue;
            }
            $count = preg_match_all($pattern, $token->text);
            for ($i = 0; $i < (int) $count; $i++) {
                $lines[] = $token->line;
            }
        }
        return $lines;
    }

    /**
     * 82. Ninguna clase nueva sin estilo en las vistas: toda clase del marcado tiene un selector en el SCSS no ignorado,
     * en el CSS versionado (el del tema y el propio; también `[class*="…"]`) o en un <style> de una vista, es un gancho (selector o argumento de clase en el JS propio, en
     * un <script> de vista o selector en una suite), es la raíz de una vista (ADR 0069: `module-view-container` y las que
     * acaban en `-view`) o está declarada con su motivo. Las que hoy fallan, congeladas por archivo: solo bajan.
     *
     * Universo de usos: `class="…"` y `'class' => '…'` de los PHP y HTML de src/app no ignorados (sin local-tests, el kit
     * ni los sitios por marcas), y `class="…"`, `addClass()`, `classList.add()` y `className =` del JS propio. Lo que sale de PHP o de
     * una interpolación no cuenta, y tampoco lo que va pegado a ello. Solo el CSS versionado da estilo; el compilado, no.
     * Rehacer la lista: bin/cli verify-integrity update-unstyled-classes=yes
     *
     * @param array{markup:array<string,string>,js:array<string,string>,styles:array<string,string>,suites:array<string,string>,brandSites?:int}|null $sources Ruta relativa a la raíz => código; null lee el árbol.
     * @param array{declared:array<string,string>,frozen:array<string,string[]>}|null $baseline null lee la lista congelada.
     * @return string[]
     */
    public static function checkUnstyledClasses(?array $sources = null, ?array $baseline = null): array
    {
        $fromTree = $sources === null;
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));

        $canary = self::unstyledClassesCanary();
        if ($canary !== null) {
            return [$canary];
        }

        if ($baseline === null) {
            $baseline = self::readUnstyledClassesBaseline($root);
            if ($baseline === null) {
                return ['no se pudo leer ' . self::UNSTYLED_CLASSES_RELATIVE_PATH . ' (claves declared y frozen): la comprobación no miró nada'];
            }
        }

        $sources ??= self::unstyledClassesSources($root);
        if ($sources === null) {
            return ['git ls-files no listó nada en src/: la comprobación de clases sin estilo no miró nada'];
        }

        $census = self::unstyledClassesCensus($sources, $baseline['declared']);
        if ($census['problem'] !== null) {
            return [$census['problem']];
        }

        $failures = [];
        $frozenPairs = 0;
        $stillFrozen = 0;
        foreach ($baseline['frozen'] as $class => $files) {
            $frozenPairs += count($files);
        }
        foreach ($census['failing'] as $class => $byFile) {
            foreach ($byFile as $file => $lines) {
                if (in_array($file, $baseline['frozen'][$class] ?? [], true)) {
                    $stillFrozen++;
                    continue;
                }
                $failures[] = "{$file}:" . implode(',', $lines) . " la clase «{$class}» no tiene estilo ni es gancho: usa una clase del tema o dale su regla en el SCSS; si la usa el JS, que la seleccione; la raíz de la vista acaba en -view; si nombra una zona a propósito, declárala con su motivo en " . self::UNSTYLED_CLASSES_RELATIVE_PATH . ' (declared)';
            }
        }
        foreach ($baseline['declared'] as $class => $why) {
            if (!isset($census['used'][$class])) {
                $failures[] = self::UNSTYLED_CLASSES_RELATIVE_PATH . ": la clase declarada «{$class}» ya no aparece en el universo; la lista no se pudre: quita la entrada";
            }
        }

        if ($fromTree && $failures === []) {
            $gone = $frozenPairs - $stillFrozen;
            echoTerminal("\e[94mINFO:\e[39m 82 clases sin estilo: " . count($census['used']) . ' clase(s) en ' . $census['files']['markup'] . ' archivo(s) de marcado (PHP y HTML de src/app sin local-tests, el kit ni '
                . $census['brandSites'] . ' sitio(s) por marcas) y ' . $census['files']['js'] . ' de JS propio; estilo de ' . $census['files']['styles'] . ' hoja(s) (SCSS no ignorado y CSS versionado: el tema y lo propio, sin otros plugins ni los estáticos de los sitios por marcas) y los <style> de las vistas, ganchos de '
                . $census['files']['js'] . ' JS, los <script> de las vistas y ' . $census['files']['suites'] . " suite(s); {$stillFrozen} de {$frozenPairs} par(es) clase-archivo congelado(s) siguen, "
                . count($baseline['declared']) . ' declarada(s)' . ($gone > 0 ? "; BAJAN {$gone}: rehaz la lista con bin/cli verify-integrity update-unstyled-classes=yes" : '') . '.');
        }
        return $failures;
    }

    /**
     * Los archivos del universo de la comprobación 82, por papel: los no ignorados de src/; las hojas CSS, solo las del índice.
     *
     * @return array{markup:array<string,string>,js:array<string,string>,styles:array<string,string>,suites:array<string,string>,brandSites?:int}|null
     */
    public static function unstyledClassesSources(string $root): ?array
    {
        $git = 'git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -z ';
        $listed = self::nulSeparated($git . '--cached --others --exclude-standard -- src');
        $tracked = array_fill_keys(self::nulSeparated($git . '--cached -- src'), true);
        if ($listed === [] || $tracked === []) {
            return null;
        }
        $brandSites = [];
        foreach (glob($root . '/src/app/view/*/' . PublicSite::MANIFEST) ?: [] as $manifest) {
            $brandSites[] = basename(dirname($manifest));
        }

        $sources = ['markup' => [], 'js' => [], 'styles' => [], 'suites' => []];
        foreach ($listed as $relative) {
            $role = self::unstyledClassesRole($relative, $brandSites, isset($tracked[$relative]));
            if ($role !== null && is_file($root . '/' . $relative)) {
                $sources[$role][$relative] = (string) file_get_contents($root . '/' . $relative);
            }
        }
        $sources['brandSites'] = count($brandSites);
        return $sources;
    }

    /**
     * El papel de un archivo en la comprobación 82 (markup, js, styles, suites) o null si no entra.
     *
     * @param string[] $brandSites Los nombres de los sitios por marcas: fuera su vista y sus estáticos, en todos los papeles.
     * @param bool $tracked Si está en el índice: una hoja de estilo solo da estilo versionada; el marcado y el SCSS nuevos cuentan.
     * @return 'markup'|'js'|'styles'|'suites'|null
     */
    public static function unstyledClassesRole(string $relative, array $brandSites, bool $tracked): ?string
    {
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (str_starts_with($relative, 'src/vendor/') || str_contains($relative, '/node_modules/') || str_starts_with($relative, self::UNSTYLED_KIT_DIR)) {
            return null;
        }
        foreach ($brandSites as $site) {
            if (str_starts_with($relative, "src/app/view/{$site}/") || str_starts_with($relative, "src/statics/{$site}/")) {
                return null;
            }
        }
        if (str_starts_with($relative, self::UNSTYLED_SUITES_DIR)) {
            return $extension === 'php' ? 'suites' : null;
        }
        if ($extension === 'scss') {
            return str_starts_with($relative, 'src/statics/plugins/semantic/') ? null : 'styles';
        }
        if ($extension === 'css') {
            //Solo el CSS versionado: el compilado no lo está, y uno nuevo sin commitear tampoco da estilo todavía.
            return $tracked && !str_ends_with($relative, '.min.css') && (str_starts_with($relative, self::UNSTYLED_THEME_DIR) || !str_starts_with($relative, 'src/statics/plugins/')) ? 'styles' : null;
        }
        if (in_array($extension, ['js', 'ts'], true)) {
            return (str_starts_with($relative, 'src/app/') || str_starts_with($relative, 'src/statics/')) && !str_starts_with($relative, 'src/statics/plugins/')
                && !str_contains($relative, '/server-delegated/') && !str_ends_with($relative, '.min.js') && !str_ends_with($relative, '.d.ts') ? 'js' : null;
        }
        return in_array($extension, ['php', 'html'], true) && str_starts_with($relative, 'src/app/') ? 'markup' : null;
    }

    /**
     * Lo que falla en el universo dado: clase => archivo => líneas, más las clases usadas y el tamaño de cada parte.
     *
     * @param array{markup:array<string,string>,js:array<string,string>,styles:array<string,string>,suites:array<string,string>,brandSites?:int} $sources
     * @param array<string,string> $declared
     * @return array{problem:?string,failing:array<string,array<string,int[]>>,used:array<string,true>,files:array<string,int>,brandSites:int}
     */
    public static function unstyledClassesCensus(array $sources, array $declared): array
    {
        $files = [];
        foreach (['markup', 'js', 'styles', 'suites'] as $role) {
            $files[$role] = count($sources[$role] ?? []);
        }
        $result = ['problem' => null, 'failing' => [], 'used' => [], 'files' => $files, 'brandSites' => (int) ($sources['brandSites'] ?? 0)];

        $styled = [];
        $patterns = [];
        $themeSeen = false;
        foreach ($sources['styles'] ?? [] as $relative => $code) {
            [$exact, $wild] = self::unstyledStyledClasses((string) $code);
            $styled += $exact;
            $patterns = array_merge($patterns, $wild);
            $themeSeen = $themeSeen || (str_starts_with((string) $relative, self::UNSTYLED_THEME_DIR) && isset($exact['ui'], $exact['primary'], $exact['button']) && str_contains((string) $code, '.ui.primary.button'));
        }
        //Sin el tema, todo parece sin estilo, y con un universo vacío nada falla: los dos se leen como un cero (LEY 16).
        if (!$themeSeen) {
            $result['problem'] = 'canario: ninguna hoja del tema (' . self::UNSTYLED_THEME_DIR . ') con .ui.primary.button entre las ' . $files['styles'] . ' de estilo: la comprobación no miró nada';
            return $result;
        }

        $hooks = [];
        $uses = [];
        foreach ($sources['js'] ?? [] as $relative => $code) {
            $hooks += self::unstyledScriptHooks((string) $code);
            foreach (self::unstyledMarkupUses((string) $code, false) as [$class, $line]) {
                $uses[$class][(string) $relative][$line] = $line;
            }
        }
        foreach ($sources['suites'] ?? [] as $code) {
            $hooks += self::unstyledSuiteHooks((string) $code);
        }
        foreach ($sources['markup'] ?? [] as $relative => $code) {
            $code = (string) $code;
            //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
            preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $code, $scripts);
            foreach ($scripts[1] as $script) {
                $hooks += self::unstyledScriptHooks($script);
            }
            //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
            preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $code, $styleBlocks);
            foreach ($styleBlocks[1] as $styleBlock) {
                [$exact, $wild] = self::unstyledStyledClasses((string) preg_replace('/<\?(?:php|=)?.*?(?:\?>|$)/s', ' ', $styleBlock));
                $styled += $exact;
                $patterns = array_merge($patterns, $wild);
            }
            foreach (self::unstyledMarkupUses($code, str_ends_with((string) $relative, '.php')) as [$class, $line]) {
                $uses[$class][(string) $relative][$line] = $line;
            }
        }
        if ($uses === [] || $hooks === []) {
            $result['problem'] = 'canario: el universo no dio ninguna clase en el marcado o ningún gancho en el JS (' . $files['markup'] . ' archivo(s) de marcado, ' . $files['js'] . ' de JS): la comprobación no miró nada';
            return $result;
        }

        ksort($uses);
        foreach ($uses as $class => $byFile) {
            $class = (string) $class;
            $result['used'][$class] = true;
            if (isset($styled[$class]) || isset($hooks[$class]) || isset($declared[$class]) || $class === self::UNSTYLED_ZONE_ROOT || str_ends_with($class, self::UNSTYLED_ZONE_SUFFIX)) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $class) === 1) {
                    continue 2;
                }
            }
            ksort($byFile);
            foreach ($byFile as $file => $lines) {
                $result['failing'][$class][(string) $file] = array_values($lines);
            }
        }
        return $result;
    }

    /**
     * Las clases que nombran los selectores de una hoja (CSS o SCSS): las exactas y, de `.#{$x}-sufijo`, un patrón.
     *
     * @return array{0:array<string,true>,1:string[]}
     */
    public static function unstyledStyledClasses(string $css): array
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $css = (string) preg_replace('#(^|[\s;{}])//[^\n]*#', '$1', $css);
        //Una variable con un solo valor literal en la misma hoja se resuelve; lo demás queda como hueco.
        //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
        preg_match_all('/^\s*\$([\w-]+)\s*:\s*[\'"]?([\w-]+)[\'"]?\s*(?:!default\s*)?;/m', $css, $definitions, PREG_SET_ORDER);
        $values = [];
        foreach ($definitions as $definition) {
            $values[$definition[1]][$definition[2]] = true;
        }
        $css = (string) preg_replace_callback('/#\{\s*\$([\w-]+)\s*\}/', fn (array $m): string => count($values[$m[1]] ?? []) === 1 ? (string) array_key_first($values[$m[1]]) : $m[0], $css);
        //La interpolación de SCSS lleva llaves: fuera antes de partir por ellas.
        $css = (string) preg_replace('/#\{[^}]*\}/', "\x01", $css);
        $exact = [];
        $patterns = [];
        //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
        preg_match_all('/([^{};]*)\{/', $css, $preludes);
        foreach ($preludes[1] as $prelude) {
            $prelude = trim($prelude);
            if ($prelude === '' || $prelude[0] === '@') {
                continue;
            }
            //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
            preg_match_all('/\[class\s*[*~^|$]?=\s*["\']?([^"\'\]]+)/', $prelude, $attributes);
            foreach ($attributes[1] as $words) {
                foreach (preg_split('/\s+/', trim($words)) ?: [] as $word) {
                    if (preg_match(self::UNSTYLED_CLASS_PATTERN, $word) === 1) {
                        $exact[$word] = true;
                    }
                }
            }
            //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
            preg_match_all('/\.(-?(?:[A-Za-z_]|\x01)(?:[\w-]|\x01)*)/', (string) preg_replace('/\[[^\]]*\]/', '', $prelude), $classes);
            foreach ($classes[1] as $class) {
                if (!str_contains($class, "\x01")) {
                    $exact[$class] = true;
                } elseif (mb_strlen(explode("\x01", $class)[0]) >= 3) {
                    //Sin prefijo fijo, «.#{$x}-box» casaría con cualquier «*-box»: solo vale con tres letras delante.
                    $patterns[] = '/^' . implode('.+', array_map(fn (string $part): string => preg_quote($part, '/'), explode("\x01", $class))) . '$/';
                }
            }
        }
        return [$exact, $patterns];
    }

    /**
     * Los usos de clase de un archivo con sus líneas: `class="…"`, `'class' => '…'` (PHP), `addClass()`, `classList.add()` y `className =`.
     *
     * @return array<int,array{0:string,1:int}>
     */
    public static function unstyledMarkupUses(string $code, bool $php): array
    {
        $uses = [];
        //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
        preg_match_all('/(?<![\w-])class\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $code, $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($attributes as $match) {
            $value = isset($match[2]) && $match[2][1] >= 0 ? $match[2] : ($match[1] ?? ['', 0]);
            foreach (self::unstyledStaticTokens($value[0]) as $class) {
                $uses[] = [$class, self::unstyledLineAt($code, $value[1])];
            }
        }
        if ($php) {
            //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
            preg_match_all('/[\'"]class[\'"]\s*=>\s*([\'"])([^\'"$]*)\1/', $code, $arrays, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($arrays as $match) {
                foreach (self::unstyledStaticTokens($match[2][0]) as $class) {
                    $uses[] = [$class, self::unstyledLineAt($code, $match[2][1])];
                }
            }
        }
        //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
        preg_match_all('/\b(?:addClass|classList\.add)\s*\(([^()]*)\)|\bclassName\s*=\s*([\'"`][^\n;]*)/', $code, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($calls as $match) {
            $arguments = isset($match[2]) && $match[2][1] >= 0 ? $match[2] : ($match[1] ?? ['', 0]);
            //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
            preg_match_all('/([\'"`])((?:(?!\1).)*)\1/s', $arguments[0], $literals);
            foreach ($literals[2] as $literal) {
                foreach (self::unstyledStaticTokens($literal) as $class) {
                    $uses[] = [$class, self::unstyledLineAt($code, $arguments[1])];
                }
            }
        }
        return $uses;
    }

    /**
     * La línea de un desplazamiento en bytes.
     */
    protected static function unstyledLineAt(string $code, int $offset): int
    {
        return substr_count($code, "\n", 0, $offset) + 1;
    }

    /**
     * Las clases fijas de un valor de `class`: lo que sale de PHP, de `${…}` o de una concatenación no cuenta, ni lo pegado.
     *
     * @return string[]
     */
    public static function unstyledStaticTokens(string $value): array
    {
        $value = (string) preg_replace('/<\?(?:php|=)?.*?(?:\?>|$)/s', "\x00", $value);
        $value = (string) preg_replace('/\$\{[^}]*\}?|\{\$[^}]*\}?|\$[A-Za-z_]\w*(?:->\w+|\[[^\]]*\])*/', "\x00", $value);
        //Una comilla dentro del valor es una concatenación de JS o de PHP: lo de en medio es dinámico.
        $value = (string) preg_replace('/[\'"`+].*[\'"`+]|[\'"`+]/s', "\x00", $value);
        $classes = [];
        foreach (preg_split('/\s+/', $value) ?: [] as $token) {
            if (preg_match(self::UNSTYLED_CLASS_PATTERN, $token) === 1) {
                $classes[] = $token;
            }
        }
        return $classes;
    }

    /**
     * Los ganchos de un JS: las clases que nombran sus cadenas como selector y los argumentos de hasClass() y compañía.
     *
     * @return array<string,true>
     */
    public static function unstyledScriptHooks(string $js): array
    {
        $js = (string) preg_replace('#/\*.*?\*/#s', '', $js);
        $js = (string) preg_replace('#(^|[\s;{}()])//[^\n]*#', '$1', $js);
        $hooks = [];
        //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
        preg_match_all('/\'((?:[^\'\\\\\n]|\\\\.)*)\'|"((?:[^"\\\\\n]|\\\\.)*)"|`((?:[^`\\\\]|\\\\.)*)`/s', $js, $literals, PREG_SET_ORDER);
        foreach ($literals as $literal) {
            $hooks += self::unstyledSelectorClasses(($literal[1] ?? '') . ($literal[2] ?? '') . ($literal[3] ?? ''));
        }
        //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
        preg_match_all('/\b(?:hasClass|removeClass|toggleClass|getElementsByClassName|classList\.(?:contains|remove|toggle))\s*\(\s*([\'"`])((?:(?!\1).)*)\1/', $js, $calls);
        foreach ($calls[2] as $words) {
            foreach (preg_split('/\s+/', $words) ?: [] as $word) {
                if (preg_match(self::UNSTYLED_CLASS_PATTERN, $word) === 1) {
                    $hooks[$word] = true;
                }
            }
        }
        return $hooks;
    }

    /**
     * Los ganchos de una suite: las clases que sus cadenas nombran como selector (`.clase`), no las de un `class="…"`.
     *
     * @return array<string,true>
     */
    public static function unstyledSuiteHooks(string $php): array
    {
        $hooks = [];
        foreach (\PhpToken::tokenize($php) as $token) {
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $hooks += self::unstyledSelectorClasses($token->text);
            }
        }
        return $hooks;
    }

    /**
     * Las clases que un texto nombra como selector CSS: un punto tras el inicio, un espacio, un combinador o un nombre.
     *
     * @return array<string,true>
     */
    protected static function unstyledSelectorClasses(string $text): array
    {
        $classes = [];
        //RETORNO-IGNORADO: el número no importa; sin coincidencias, la lista queda vacía.
        preg_match_all('/(?:^|(?<=[\s>+~,(\[\])*:\w-]))\.(-?[A-Za-z_][\w-]*)/', $text, $found);
        foreach ($found[1] as $class) {
            $classes[$class] = true;
        }
        return $classes;
    }

    /**
     * La lista congelada de la comprobación 82, o null si no se puede leer.
     *
     * @return array{declared:array<string,string>,frozen:array<string,string[]>}|null
     */
    public static function readUnstyledClassesBaseline(string $root): ?array
    {
        $registry = json_decode((string) @file_get_contents($root . '/' . self::UNSTYLED_CLASSES_RELATIVE_PATH), true);
        if (!is_array($registry) || !is_array($registry['declared'] ?? null) || !is_array($registry['frozen'] ?? null)) {
            return null;
        }
        $declared = [];
        foreach ($registry['declared'] as $class => $why) {
            if (!is_string($why) || trim($why) === '') {
                return null;
            }
            $declared[(string) $class] = $why;
        }
        $frozen = [];
        foreach ($registry['frozen'] as $class => $files) {
            if (!is_array($files)) {
                return null;
            }
            $frozen[(string) $class] = array_values(array_map('strval', $files));
        }
        return ['declared' => $declared, 'frozen' => $frozen];
    }

    /**
     * Rehace la lista congelada con lo que falla hoy, conservando las declaradas. Sin canario vivo no escribe.
     */
    protected static function writeUnstyledClassesBaseline(): bool
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $canary = self::unstyledClassesCanary();
        $previous = self::readUnstyledClassesBaseline($root);
        //Un JSON que existe y no se entiende se reescribiría perdiendo sus declaradas: no se toca.
        if ($previous === null && is_file($root . '/' . self::UNSTYLED_CLASSES_RELATIVE_PATH)) {
            echoTerminal("\e[31mCLASE SIN ESTILO:\e[39m " . self::UNSTYLED_CLASSES_RELATIVE_PATH . ' existe pero no se lee (JSON inválido, o declared y frozen ausentes, o una declarada sin motivo): arréglalo a mano. La lista NO se escribe.');
            return false;
        }
        $previous ??= ['declared' => [], 'frozen' => []];
        $sources = self::unstyledClassesSources($root);
        $census = $sources !== null && $canary === null ? self::unstyledClassesCensus($sources, $previous['declared']) : null;
        if ($census === null || $census['problem'] !== null) {
            echoTerminal("\e[31mCLASE SIN ESTILO:\e[39m " . ($canary ?? $census['problem'] ?? 'git ls-files no listó nada en src/') . '. La lista NO se escribe.');
            return false;
        }
        $frozen = [];
        foreach ($census['failing'] as $class => $byFile) {
            $frozen[$class] = array_keys($byFile);
        }
        $document = [
            '_doc' => 'Comprobación 82 de verify-integrity: las clases del marcado sin estilo ni gancho que ya estaban, congeladas por archivo. Una nueva falla; quitar una baja la cuenta. declared: clases que nombran una zona a propósito, con su motivo. Se rehace con: bin/cli verify-integrity update-unstyled-classes=yes',
            'declared' => (object) $previous['declared'],
            'frozen' => (object) $frozen,
        ];
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || @file_put_contents($root . '/' . self::UNSTYLED_CLASSES_RELATIVE_PATH, $json . "\n") === false) {
            echoTerminal("\e[31mCLASE SIN ESTILO:\e[39m no se pudo escribir " . self::UNSTYLED_CLASSES_RELATIVE_PATH . '.');
            return false;
        }
        $pairs = array_sum(array_map('count', $frozen));
        echoTerminal("\e[34mLista de clases sin estilo rehecha:\e[39m " . count($frozen) . " clase(s) en {$pairs} par(es) clase-archivo; " . count($previous['declared']) . ' declarada(s).');
        return true;
    }

    /**
     * Canario de dos caras de la comprobación 82 (LEY 16): los lectores ven lo sembrado y no lo dinámico. Null si vive.
     */
    protected static function unstyledClassesCanary(): ?string
    {
        $attribute = 'cla' . 'ss';
        $uses = array_column(self::unstyledMarkupUses("<div {$attribute}=\"ui zz-a <?= \$x; ?> zz-b-<?= \$y; ?>\">\n<?php \$o = ['{$attribute}' => 'zz-c']; ?>\n", true), 0);
        $added = array_column(self::unstyledMarkupUses('el.classList' . ".add('zz-d', 'zz-e');\n\$(x).addCl" . "ass('zz-f ' + y);\nb.class" . "Name = 'zz-q';\n", false), 0);
        [$styled, $patterns] = self::unstyledStyledClasses(".ui.zz-g > .zz-h:not(.zz-i) { a: b; }\n[{$attribute}*=\"zz-j zz-k\"] { a: b; }\n.#{\$p}-zz-l { a: b; }\n.zz-#{\$p}-n { a: b; }\n\$q: 'zz-r';\n.#{\$q}-s { a: b; }\n// .zz-m {\n");
        $hooks = self::unstyledScriptHooks("\$('div.zz-n > .zz-o'); x.hasClass('zz-p'); // \$('.zz-q')\n");
        $ok = $uses === ['ui', 'zz-a', 'zz-c'] && $added === ['zz-d', 'zz-e', 'zz-f', 'zz-q']
            && array_keys($styled) === ['ui', 'zz-g', 'zz-h', 'zz-i', 'zz-j', 'zz-k', 'zz-r-s'] && count($patterns) === 1 && preg_match($patterns[0], 'zz-x-n') === 1 && preg_match($patterns[0], 'x-zz-l') !== 1
            && array_keys($hooks) === ['zz-n', 'zz-o', 'zz-p'];
        return $ok ? null : 'canario muerto: los lectores de clases no ven lo sembrado o cuentan lo dinámico (' . json_encode([$uses, $added, array_keys($styled), $patterns, array_keys($hooks)]) . '): la comprobación no miró nada';
    }

    /**
     * 80. Toda plantilla con su propio <html> lleva los atributos del cargador en esa etiqueta: sin ellos, los
     * interruptores de «Qué enseña el cargador» no mandan en esa página (H654 (c)). Universo:
     * app/view/ (salvo mailing/) y los Views/ de app/classes/. Viaja: no lee nada del repositorio de desarrollo.
     *
     * @param array<string,string>|null $sources Ruta relativa a src/ => código; null lee el árbol.
     * @param bool|null $canary Sin ninguna etiqueta <html> en el universo, falla (LEY 16); null: solo con el árbol.
     * @return string[]
     */
    protected static function checkHtmlLoaderAttributes(?array $sources = null, ?bool $canary = null): array
    {
        $fromTree = $sources === null;
        $canary ??= $fromTree;

        //Canario de dos caras (LEY 16): una etiqueta pelada cae y una con la llamada no.
        $bare = self::htmlLoaderProblems("<!DOCTYPE html>\n<html lang=\"es\">\n");
        $dressed = self::htmlLoaderProblems("<html lang=\"es\"<?= \\Zz\\ZzController::loaderHtmlAttributes(); ?>>\n");
        if (count($bare['problems']) !== 1 || $bare['tags'] !== 1 || $dressed['problems'] !== [] || $dressed['tags'] !== 1) {
            return ['canario muerto: el lector de <html> no distingue una etiqueta sin los atributos del cargador de una con ellos; la comprobación no miró nada'];
        }

        if ($sources === null) {
            $base = rtrim(str_replace('\\', '/', basepath('')), '/');
            $sources = [];
            foreach (['app/view', 'app/classes'] as $folder) {
                if (!is_dir($base . '/' . $folder)) {
                    continue;
                }
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base . '/' . $folder, \RecursiveDirectoryIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                        continue;
                    }
                    $relative = ltrim((string) str_replace($base, '', str_replace('\\', '/', (string) $file->getPathname())), '/');
                    if (self::isHtmlLoaderTemplate($relative)) {
                        $sources[$relative] = (string) @file_get_contents((string) $file->getPathname());
                    }
                }
            }
            ksort($sources);
        }

        $failures = [];
        $withHtml = 0;
        $tags = 0;
        $exempt = 0;
        foreach ($sources as $relative => $code) {
            if (!self::isHtmlLoaderTemplate((string) $relative) || stripos($code, '<html') === false) {
                continue;
            }
            $result = self::htmlLoaderProblems($code);
            if ($result['tags'] === 0) {
                continue;
            }
            $withHtml++;
            $tags += $result['tags'];
            $exempt += $result['exempt'];
            foreach ($result['problems'] as $problem) {
                $failures[] = "{$relative}:{$problem['line']} {$problem['problem']}";
            }
        }
        if ($canary && $tags === 0) {
            $failures[] = 'el instrumento no ve: ' . count($sources) . ' plantilla(s) leídas y ninguna etiqueta <html> (tiene que haber alguna).';
        }
        if ($fromTree) {
            echoTerminal("\e[94mINFO:\e[39m 80 cargador en <html>: " . count($sources) . " plantilla(s) PHP de app/view/ (sin mailing/) y de los Views/ miradas; {$withHtml} con su propio <html> ({$tags} etiqueta(s)), {$exempt} eximida(s) con @sin-cargador y " . count($failures) . ' sin los atributos.');
        }
        return $failures;
    }

    /**
     * Si una ruta relativa a src/ es del universo de la comprobación 80.
     *
     * @param string $relative
     * @return bool
     */
    protected static function isHtmlLoaderTemplate(string $relative): bool
    {
        if (!str_ends_with($relative, '.php')) {
            return false;
        }
        if (str_starts_with($relative, 'app/view/')) {
            return !str_starts_with($relative, 'app/view/mailing/');
        }
        return str_starts_with($relative, 'app/classes/') && str_contains($relative, '/Views/');
    }

    /**
     * Si el token $index es una llamada a loaderHtmlAttributes(, htmlPreferenceAttributes( o SiteRenderer::htmlAttributes(.
     *
     * @param \PhpToken[] $tokens
     * @param int $index
     * @return bool
     */
    protected static function isHtmlLoaderCall(array $tokens, int $index): bool
    {
        $count = count($tokens);
        $token = $tokens[$index];
        if (!$token->is(T_STRING)) {
            return false;
        }
        $next = $index + 1;
        while ($next < $count && $tokens[$next]->isIgnorable()) {
            $next++;
        }
        if ($next >= $count || $tokens[$next]->text !== '(') {
            return false;
        }
        $name = strtolower($token->text);
        if ($name === 'loaderhtmlattributes' || $name === 'htmlpreferenceattributes') {
            return true;
        }
        if ($name !== 'htmlattributes') {
            return false;
        }
        $previous = $index - 1;
        while ($previous >= 0 && $tokens[$previous]->isIgnorable()) {
            $previous--;
        }
        if ($previous < 0 || !$tokens[$previous]->is(T_DOUBLE_COLON)) {
            return false;
        }
        $previous--;
        while ($previous >= 0 && $tokens[$previous]->isIgnorable()) {
            $previous--;
        }
        if ($previous < 0 || !$tokens[$previous]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            return false;
        }
        $class = $tokens[$previous]->text;
        $slash = strrpos($class, '\\');
        return strcasecmp($slash === false ? $class : substr($class, $slash + 1), 'SiteRenderer') === 0;
    }

    /**
     * Las etiquetas <html> de una plantilla y las que no llevan los atributos del cargador (comprobación 80).
     *
     * Solo cuenta el HTML literal de la plantilla (fuera de `<?php`) y fuera de un comentario `<!-- -->`: un <html> en un
     * comentario o en una cadena de PHP no es la etiqueta que se pinta. Una plantilla que imprima su <html> desde PHP
     * (`echo '<html>'`) no se ve. Dentro de la etiqueta vale una LLAMADA, por tokens (no en un comentario ni en una cadena),
     * a `loaderHtmlAttributes(`, `htmlPreferenceAttributes(` o `SiteRenderer::htmlAttributes(`. Exime
     * `@sin-cargador <motivo>` en la línea del <html> o en la anterior; sin motivo, falla.
     *
     * @param string $code
     * @return array{tags:int,exempt:int,problems:list<array{line:int,problem:string}>}
     */
    public static function htmlLoaderProblems(string $code): array
    {
        $tokens = \PhpToken::tokenize($code);
        $count = count($tokens);
        $lines = preg_split('/\r\n|\n|\r/', $code) ?: [];
        $result = ['tags' => 0, 'exempt' => 0, 'problems' => []];

        $inComment = false;
        for ($i = 0; $i < $count; $i++) {
            if (!$tokens[$i]->is(T_INLINE_HTML)) {
                continue;
            }
            $text = $tokens[$i]->text;
            $length = strlen($text);
            $offset = 0;
            while ($offset < $length) {
                if ($inComment) {
                    $end = strpos($text, '-->', $offset);
                    if ($end === false) {
                        break;
                    }
                    $inComment = false;
                    $offset = $end + 3;
                    continue;
                }
                if (preg_match('/<!--|<html(?=[\s>\/]|$)/i', $text, $match, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                    break;
                }
                [$found, $at] = $match[0];
                $offset = $at + strlen($found);
                if ($found === '<!--') {
                    $inComment = true;
                    continue;
                }
                $result['tags']++;
                $line = $tokens[$i]->line + substr_count($text, "\n", 0, $at);

                //La etiqueta acaba en el primer «>» del HTML literal; lo que haya de PHP entre medias es lo que la viste.
                $hasCall = false;
                $closed = strpos($text, '>', $offset) !== false;
                for ($j = $i + 1; !$closed && $j < $count; $j++) {
                    if ($tokens[$j]->is(T_INLINE_HTML)) {
                        $closed = str_contains($tokens[$j]->text, '>');
                        continue;
                    }
                    $hasCall = $hasCall || self::isHtmlLoaderCall($tokens, $j);
                }

                $mark = null;
                foreach ([$line - 1, $line - 2] as $index) {
                    if ($index >= 0 && isset($lines[$index]) && preg_match('/@sin-cargador\b(.*)$/u', $lines[$index], $markMatch) === 1) {
                        $mark = trim((string) preg_replace('/(?:\s*(?:\?>|\*\/|-->))+\s*$/', '', $markMatch[1]));
                        break;
                    }
                }
                if ($mark === '') {
                    $result['problems'][] = ['line' => $line, 'problem' => 'lleva @sin-cargador sin motivo: la marca exime solo con su motivo detrás («@sin-cargador <motivo>»).'];
                } elseif ($mark !== null) {
                    $result['exempt']++;
                } elseif (!$hasCall) {
                    $result['problems'][] = ['line' => $line, 'problem' => 'abre <html> sin los atributos del cargador: añade <?= \\PiecesPHP\\Settings\\Controllers\\SettingsController::loaderHtmlAttributes(); ?> dentro de la etiqueta (htmlPreferenceAttributes() en el panel) o exímela con «@sin-cargador <motivo>» en esa línea o la anterior. Sin ellos, los interruptores de «Qué enseña el cargador» no mandan en esa página.'];
                }
            }
        }
        return $result;
    }

    /**
     * 83. Donde el tema tiene el componente, el panel no pinta el control nativo (decisión del PO): ningún `<input>` de
     * tipo date, datetime-local, time, month o week (se usa la pieza date-field.php o el atributo calendar-js), y un
     * `<input type="file">` solo dentro de una pieza del panel, dentro de un elemento con `attach-placeholder` o
     * `data-dynamic-attachment`, o en un archivo de NATIVE_INPUTS_FILE_EXCEPTIONS. Universo: los .php y .html de
     * app/ (sin las suites, el kit ni los sitios por marcas, como la 82). Viaja: recorre el disco, no git ni files/dev/.
     *
     * @param array<string,string>|null $sources Ruta relativa a src/ => código; null lee el árbol.
     * @param bool|null $canary Sin ningún `<input` en el universo, falla (LEY 16); null: solo con el árbol.
     * @return string[]
     */
    protected static function checkNativeInputs(?array $sources = null, ?bool $canary = null): array
    {
        $fromTree = $sources === null;
        $canary ??= $fromTree;

        //Canario de dos caras (LEY 16): lo nativo cae y lo del tema no.
        $input = '<inp' . 'ut';
        $bare = self::nativeInputProblems("{$input} type=\"date\">\n{$input} type=\"file\">\n", false);
        $dressed = self::nativeInputProblems("<div calendar-js calendar-type=\"date\">{$input} type=\"text\"></div>\n<div class=\"attach-placeholder\">{$input} type=\"file\"></div>\n", false);
        if (count($bare['problems']) !== 2 || $dressed['problems'] !== [] || $dressed['inputs'] !== 2) {
            return ['canario muerto: el lector de <input> no distingue el control nativo de fecha o de archivo del que va en su componente; la comprobación no miró nada'];
        }

        if ($sources === null) {
            $base = rtrim(str_replace('\\', '/', basepath('')), '/');
            $sources = [];
            if (is_dir($base . '/app')) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base . '/app', \RecursiveDirectoryIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if (!$file->isFile() || !in_array(strtolower($file->getExtension()), ['php', 'html'], true)) {
                        continue;
                    }
                    $relative = ltrim((string) str_replace($base, '', str_replace('\\', '/', (string) $file->getPathname())), '/');
                    $sources[$relative] = (string) @file_get_contents((string) $file->getPathname());
                }
            }
            ksort($sources);
        }

        $brandSites = [];
        foreach (array_keys($sources) as $relative) {
            if (preg_match('#^app/view/([^/]+)/' . preg_quote(PublicSite::MANIFEST, '#') . '$#', (string) $relative, $match) === 1) {
                $brandSites[] = "app/view/{$match[1]}/";
            }
        }
        if ($fromTree) {
            $base = rtrim(str_replace('\\', '/', basepath('')), '/');
            foreach (glob($base . '/app/view/*/' . PublicSite::MANIFEST) ?: [] as $manifest) {
                $brandSites[] = 'app/view/' . basename(dirname($manifest)) . '/';
            }
        }
        $kit = substr(self::UNSTYLED_KIT_DIR, strlen('src/'));
        $suites = substr(self::UNSTYLED_SUITES_DIR, strlen('src/'));

        $failures = [];
        $files = 0;
        $inputs = 0;
        $exempted = 0;
        foreach ($sources as $relative => $code) {
            $relative = (string) $relative;
            if (!preg_match('/\.(php|html)$/i', $relative) || !str_starts_with($relative, 'app/') || str_starts_with($relative, $suites) || str_starts_with($relative, $kit) || str_contains($relative, '/node_modules/')) {
                continue;
            }
            foreach ($brandSites as $site) {
                if (str_starts_with($relative, $site)) {
                    continue 2;
                }
            }
            $files++;
            if (stripos($code, '<input') === false) {
                continue;
            }
            $fileAllowed = str_starts_with($relative, self::NATIVE_INPUTS_PIECES_DIR) || isset(self::NATIVE_INPUTS_FILE_EXCEPTIONS[$relative]);
            $result = self::nativeInputProblems($code, $fileAllowed);
            $inputs += $result['inputs'];
            $exempted += isset(self::NATIVE_INPUTS_FILE_EXCEPTIONS[$relative]) ? 1 : 0;
            foreach ($result['problems'] as $problem) {
                $failures[] = "{$relative}:{$problem['line']} {$problem['problem']}";
            }
        }
        if ($canary && $inputs === 0) {
            $failures[] = "el instrumento no ve: {$files} archivo(s) leídos y ningún <input> (tiene que haber alguno).";
        }
        if ($fromTree) {
            echoTerminal("\e[94mINFO:\e[39m 83 controles nativos: {$files} archivo(s) PHP y HTML de app/ mirados (sin las suites, el kit ni " . count(array_unique($brandSites)) . " sitio(s) por marcas); {$inputs} <input>, "
                . count(self::NATIVE_INPUTS_FILE_EXCEPTIONS) . " archivo(s) con el de archivo suelto decidido ({$exempted} con <input> en el árbol) y " . count($failures) . ' fallo(s).');
        }
        return $failures;
    }

    /**
     * Los `<input>` de una plantilla y los que son el control nativo que el tema sustituye (comprobación 83).
     *
     * Solo cuenta el HTML literal (fuera de `<?php` y de `<!-- -->`): un `<input>` que PHP imprime desde una cadena no
     * se ve. El tipo es el atributo `type` de la etiqueta `<input`, no `calendar-type` ni otro que acabe en `type`. Un
     * `type="file"` vale dentro de un elemento cuya etiqueta de apertura lleva `attach-placeholder` (clase o atributo) o
     * `data-dynamic-attachment`, o en todo el archivo si $fileAllowed.
     *
     * @param string $code
     * @param bool $fileAllowed Si el archivo es una pieza o está en la lista de excepciones del de archivo.
     * @return array{inputs:int,problems:list<array{line:int,problem:string}>}
     */
    public static function nativeInputProblems(string $code, bool $fileAllowed = false): array
    {
        //El PHP y los comentarios HTML se vuelven espacios con sus saltos: las líneas no se mueven.
        $html = '';
        foreach (\PhpToken::tokenize($code) as $token) {
            $html .= $token->is(T_INLINE_HTML) ? $token->text : (string) preg_replace('/[^\n]/', ' ', $token->text);
        }
        $html = (string) preg_replace_callback('/<!--.*?(?:-->|\z)/s', fn(array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]), $html);

        $void = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
        $dates = ['date', 'datetime-local', 'time', 'month', 'week'];
        $result = ['inputs' => 0, 'problems' => []];
        //Cada elemento abierto: [nombre, si es contenedor de adjunto].
        $stack = [];
        if (preg_match_all('/<(\/?)([a-zA-Z][\w:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return $result;
        }
        foreach ($tags as $tag) {
            $name = strtolower($tag[2][0]);
            $attributes = $tag[3][0];
            if ($tag[1][0] === '/') {
                for ($i = count($stack) - 1; $i >= 0; $i--) {
                    if ($stack[$i][0] === $name) {
                        array_splice($stack, $i);
                        break;
                    }
                }
                continue;
            }
            if ($name !== 'input') {
                if (!in_array($name, $void, true) && !str_ends_with(rtrim($attributes), '/')) {
                    $stack[] = [$name, preg_match('/(?<![\w-])(?:attach-placeholder|data-dynamic-attachment)(?![\w-])/i', $attributes) === 1];
                }
                continue;
            }
            $result['inputs']++;
            if (preg_match('/(?<![\w:.-])type\s*=\s*(?:"\s*([^"]*)"|\'\s*([^\']*)\'|([^\s>"\']+))/i', $attributes, $typeMatch) !== 1) {
                continue;
            }
            $type = strtolower(trim(($typeMatch[1] ?? '') . ($typeMatch[2] ?? '') . ($typeMatch[3] ?? '')));
            $line = substr_count($html, "\n", 0, $tag[0][1]) + 1;
            if (in_array($type, $dates, true)) {
                $result['problems'][] = ['line' => $line, 'problem' => "<input type=\"{$type}\">: el panel no pinta el control nativo de fecha; usa la pieza date-field.php o el atributo calendar-js"];
            } elseif ($type === 'file' && !$fileAllowed && !in_array(true, array_column($stack, 1), true)) {
                $result['problems'][] = ['line' => $line, 'problem' => '<input type="file"> suelto: va dentro de una pieza del panel (' . self::NATIVE_INPUTS_PIECES_DIR . ') o de un elemento con attach-placeholder o data-dynamic-attachment; si es decidido, al archivo en NATIVE_INPUTS_FILE_EXCEPTIONS de VerifyIntegrityTask, con su motivo'];
            }
        }
        return $result;
    }

    /**
     * 84. Un «Guardar» del panel va en la barra común (H787): ningún `type="submit"` (en `<button>` o `<input>`) y ningún
     * `<button>` sin `type` dentro de un `<form>` (envía al pulsarlo) en las vistas del panel, salvo en las piezas de
     * LOOSE_SUBMIT_PIECES, en las zonas de LOOSE_SUBMIT_ZONES, en una etiqueta con `form="…"` (el pie de una ventana) o con
     * `hidden`, y con el marcador `<?php //@envio-propio <motivo> ?>` en la línea anterior. Universo: los .php de
     * app/classes/…/Views/ y de app/view/panel/. Viaja: recorre el disco y las excepciones viven en el código.
     *
     * @param array<string,string>|null $sources Ruta relativa a src/ => código; null lee el árbol.
     * @param bool|null $canary Sin ningún `<button` ni `<form` en el universo, falla (LEY 16); null: solo con el árbol.
     * @return string[]
     */
    protected static function checkLooseSubmits(?array $sources = null, ?bool $canary = null): array
    {
        $fromTree = $sources === null;
        $canary ??= $fromTree;

        //Canario de dos caras (LEY 16): el envío suelto cae y el de la barra, la ventana o el marcado no.
        $button = '<butt' . 'on';
        $bare = self::looseSubmitProblems("<form>\n{$button} type=\"submit\">a</button>\n{$button}>b</button>\n</form>\n");
        $dressed = self::looseSubmitProblems("<form>\n{$button} type=\"button\">a</button>\n</form>\n{$button} type=\"submit\" form=\"f\">b</button>\n<?php //" . self::LOOSE_SUBMIT_MARK . " canario ?>\n{$button} type=\"submit\">c</button>\n");
        if (count($bare['problems']) !== 2 || $dressed['problems'] !== [] || $dressed['buttons'] !== 3 || $dressed['marked'] !== 1) {
            return ['canario muerto: el lector de botones no distingue el envío suelto del de la barra común, la ventana o el marcador; la comprobación no miró nada'];
        }

        if ($sources === null) {
            $base = rtrim(str_replace('\\', '/', basepath('')), '/');
            $sources = [];
            foreach (['/app/classes', '/app/view/panel'] as $dir) {
                if (!is_dir($base . $dir)) {
                    continue;
                }
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base . $dir, \RecursiveDirectoryIterator::SKIP_DOTS)) as $path => $file) {
                    $path = str_replace('\\', '/', (string) $path);
                    if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php' || !is_file($path)) {
                        continue;
                    }
                    $sources[ltrim(substr($path, strlen($base)), '/')] = (string) @file_get_contents($path);
                }
            }
            ksort($sources);
        }
        $kit = substr(self::UNSTYLED_KIT_DIR, strlen('src/'));

        $failures = [];
        $files = 0;
        $buttons = 0;
        $forms = 0;
        $marked = 0;
        $zoned = 0;
        foreach ($sources as $relative => $code) {
            $relative = (string) $relative;
            $inUniverse = str_ends_with($relative, '.php') && !str_starts_with($relative, $kit) && !str_contains($relative, '/node_modules/')
                && ((str_starts_with($relative, 'app/classes/') && str_contains($relative, '/Views/')) || str_starts_with($relative, 'app/view/panel/'));
            if (!$inUniverse) {
                continue;
            }
            $files++;
            $inZone = in_array($relative, self::LOOSE_SUBMIT_PIECES, true);
            foreach (array_keys(self::LOOSE_SUBMIT_ZONES) as $zone) {
                $inZone = $inZone || $relative === $zone || (str_ends_with($zone, '/') && str_starts_with($relative, $zone));
            }
            if ($inZone) {
                $zoned++;
                continue;
            }
            if (stripos($code, '<button') === false && stripos($code, '<input') === false) {
                continue;
            }
            $result = self::looseSubmitProblems($code);
            $buttons += $result['buttons'];
            $forms += $result['forms'];
            $marked += $result['marked'];
            foreach ($result['problems'] as $problem) {
                $failures[] = "{$relative}:{$problem['line']} {$problem['problem']}";
            }
        }
        if ($canary && ($buttons === 0 || $forms === 0)) {
            $failures[] = "el instrumento no ve: {$files} vista(s) leídas, {$buttons} <button> y {$forms} <form> (tiene que haber de los dos).";
        }
        if ($fromTree) {
            echoTerminal("\e[94mINFO:\e[39m 84 envíos fuera de la barra: {$files} vista(s) PHP del panel mirada(s) ({$zoned} en piezas o zonas exentas); {$forms} <form>, {$buttons} <button>, "
                . "{$marked} envío(s) propio(s) marcado(s) con " . self::LOOSE_SUBMIT_MARK . ' y ' . count($failures) . ' fallo(s).');
        }
        return $failures;
    }

    /**
     * Los envíos sueltos de una plantilla (comprobación 84).
     *
     * Solo cuenta el HTML literal (fuera de `<?php` y de `<!-- -->`), como la 83; la etiqueta se lee entera hasta su `>`,
     * también en varias líneas, y su línea es la de su `<`. El marcador se lee en el código original, en la línea anterior.
     *
     * @param string $code
     * @return array{buttons:int,forms:int,marked:int,problems:list<array{line:int,problem:string}>}
     */
    public static function looseSubmitProblems(string $code): array
    {
        $html = '';
        foreach (\PhpToken::tokenize($code) as $token) {
            $html .= $token->id === T_INLINE_HTML ? $token->text : (string) preg_replace('/[^\n]/', ' ', $token->text);
        }
        $html = (string) preg_replace_callback('/<!--.*?(?:-->|\z)/s', fn(array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]), $html);
        $lines = explode("\n", $code);

        $result = ['buttons' => 0, 'forms' => 0, 'marked' => 0, 'problems' => []];
        if (preg_match_all('/<(\/?)(button|input|form)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return $result;
        }
        $formDepth = 0;
        foreach ($tags as $tag) {
            $name = strtolower($tag[2][0]);
            $attributes = $tag[3][0];
            if ($name === 'form') {
                if ($tag[1][0] === '/') {
                    $formDepth = max(0, $formDepth - 1);
                } else {
                    $result['forms']++;
                    $formDepth++;
                }
                continue;
            }
            if ($tag[1][0] === '/') {
                continue;
            }
            $hasType = preg_match('/(?<![\w:.-])type\s*=\s*(?:"\s*([^"]*)"|\'\s*([^\']*)\'|([^\s>"\']+))/i', $attributes, $typeMatch) === 1;
            $type = $hasType ? strtolower(trim(($typeMatch[1] ?? '') . ($typeMatch[2] ?? '') . ($typeMatch[3] ?? ''))) : '';
            if ($name === 'button') {
                $result['buttons']++;
            }
            $submit = $type === 'submit';
            $untyped = $name === 'button' && !$hasType && $formDepth > 0;
            if (!$submit && !$untyped) {
                continue;
            }
            //Los nombres de atributo, sin los valores entre comillas: un `type="hidden"` no es el atributo `hidden`.
            $names = (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '""', $attributes);
            if (preg_match('/(?<![\w:.-])(?:form\s*=|hidden(?![\w-]))/i', $names) === 1) {
                continue;
            }
            $line = substr_count($html, "\n", 0, $tag[0][1]) + 1;
            $previous = $lines[$line - 2] ?? '';
            if (preg_match('/\/\/\s*' . preg_quote(self::LOOSE_SUBMIT_MARK, '/') . '(?![\w-])(.*?)(?:\?>|$)/', $previous, $mark) === 1) {
                if (trim($mark[1]) !== '') {
                    $result['marked']++;
                    continue;
                }
                $result['problems'][] = ['line' => $line, 'problem' => 'el marcador ' . self::LOOSE_SUBMIT_MARK . ' de la línea anterior no dice su motivo: escríbelo tras el marcador (<?php //' . self::LOOSE_SUBMIT_MARK . ' <motivo> ?>)'];
                continue;
            }
            $result['problems'][] = ['line' => $line, 'problem' => $submit
                ? "<{$name} type=\"submit\"> fuera de la barra común: usa la pieza form-action-bar.php; si este envío es propio, márcalo con <?php //" . self::LOOSE_SUBMIT_MARK . ' <motivo> ?> en la línea anterior'
                : '<button> sin type dentro de un <form> (envía el formulario al pulsarlo): ponle type="button" (o type="submit" si es el guardar, con la pieza form-action-bar.php)'];
        }
        return $result;
    }

    /**
     * 85. Cada ruta `-forms-add` y `-forms-edit` registrada (H787): su `Clase:método` existe, pinta una plantilla que existe
     * y esa plantilla pinta la barra común (FORM_ROUTE_PIECES), directa o por una plantilla que incluya. Los pintados salen
     * del censo de la 36 (bin/censo-plantillas): una ruta cuyo método no pinta con cadena literal se cuenta «sin resolver»,
     * con su nombre, y no falla. Las de un módulo apagado no se registran, y si apareciera alguna, no aplica.
     *
     * @return string[]
     */
    protected static function checkFormRoutesRender(): array
    {
        $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $census = self::$templateCensus;
        if ($census === null) {
            $output = [];
            $status = 0;
            //RETORNO-IGNORADO: `exec()` devuelve la última línea, y aquí lo que se lee es $output entero.
            exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($root . '/bin/censo-plantillas') . ' --json 2>/dev/null', $output, $status);
            $decoded = json_decode(implode("\n", $output), true);
            $census = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($census) || !is_array($census['resueltas'] ?? null)) {
            return ['el censo de plantillas (bin/censo-plantillas --json) no devolvió sus llamadas resueltas: los formularios de alta y edición NO se han comprobado'];
        }

        $routes = [];
        $off = [];
        foreach (get_routes() as $name => $route) {
            if (!is_string($name) || preg_match('/-forms-(?:add|edit)$/', $name) !== 1) {
                continue;
            }
            if (self::offModuleOfRoute($name) !== null) {
                $off[] = $name;
                continue;
            }
            $routes[$name] = is_array($route) ? $route : [];
        }
        $spans = [];
        foreach ($routes as $route) {
            $controller = $route['controller'] ?? null;
            if (is_string($controller) && substr_count($controller, ':') === 1) {
                [$class, $method] = explode(':', $controller);
                $spans[$controller] = self::formRouteMethodSpan($class, $method, $root);
            }
        }
        //Las plantillas que puede pintar o incluir un formulario: las vistas de los módulos y las de app/view/.
        $templates = [];
        foreach (['/src/app/classes', '/src/app/view'] as $dir) {
            if (!is_dir($root . $dir)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . $dir, \RecursiveDirectoryIterator::SKIP_DOTS)) as $path => $file) {
                $path = str_replace('\\', '/', (string) $path);
                if (str_ends_with($path, '.php') && is_file($path)) {
                    $templates[ltrim(substr($path, strlen($root)), '/')] = (string) file_get_contents($path);
                }
            }
        }

        $result = self::formRouteProblems($routes, $census['resueltas'], $spans, $templates);
        $failures = $result['failures'];
        if (count($routes) === 0) {
            $failures[] = 'el instrumento no ve: ninguna ruta -forms-add ni -forms-edit registrada (con los módulos de hoy hay más de diez).';
        }
        echoTerminal("\e[94mINFO:\e[39m 85 formularios de alta y edición: " . count($routes) . ' ruta(s) -forms-add|-forms-edit registrada(s)'
            . (count($off) > 0 ? ' (y ' . count($off) . ' de módulos apagados, que no aplican)' : '') . "; {$result['checked']} con su barra común comprobada, "
            . count($result['unresolved']) . ' sin resolver (el método no pinta con cadena literal' . (count($result['unresolved']) > 0 ? ': ' . implode(', ', $result['unresolved']) : '') . ') y '
            . count($failures) . ' fallo(s).');
        return $failures;
    }

    /**
     * Dónde está el método de una ruta de formulario y cuántos pintados escribe, sin sus comentarios (comprobación 85): si
     * son más que los que resolvió el censo, alguno es dinámico. Null si la clase o el método no existen.
     *
     * @param string $class
     * @param string $method
     * @param string $root La raíz del repositorio, para dar el archivo relativo a ella.
     * @return array{file:string,start:int,end:int,renders:int}|null
     */
    protected static function formRouteMethodSpan(string $class, string $method, string $root): ?array
    {
        if (!class_exists($class) || !method_exists($class, $method)) {
            return null;
        }
        $reflection = new \ReflectionMethod($class, $method);
        $file = str_replace('\\', '/', (string) $reflection->getFileName());
        $start = (int) $reflection->getStartLine();
        $end = (int) $reflection->getEndLine();
        $lines = is_file($file) ? (file($file) ?: []) : [];
        $source = '';
        foreach (\PhpToken::tokenize('<?php ' . implode('', array_slice($lines, $start - 1, $end - $start + 1))) as $token) {
            $source .= in_array($token->id, [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token->text;
        }
        return [
            'file' => ltrim(str_starts_with($file, $root) ? substr($file, strlen($root)) : $file, '/'),
            'start' => $start,
            'end' => $end,
            'renders' => (int) preg_match_all('/(?:->|::)(?:\w*[rR]ender|view)\s*\(/', $source),
        ];
    }

    /**
     * Lo que falla de cada ruta de formulario (comprobación 85), sin tocar el disco ni el registro: todo entra por argumento.
     *
     * @param array<string,array<string,mixed>> $routes Nombre => la ruta, con su `controller` (`Clase:método`).
     * @param array<int,mixed> $resolved Las llamadas resueltas del censo: `archivo` y `linea` de la llamada, `resuelta` y `existe`.
     * @param array<string,array{file:string,start:int,end:int,renders:int}|null> $spans `Clase:método` => dónde está (archivo
     *        relativo a la raíz y sus líneas) y cuántos pintados (`render(`, `_render(`, `localRender(`, `view(`…) escribe; null o
     *        sin clave, no existe. Lo da formRouteMethodSpan().
     * @param array<string,string> $sources Plantilla relativa a la raíz => su código.
     * @return array{failures:list<string>,unresolved:list<string>,checked:int}
     */
    public static function formRouteProblems(array $routes, array $resolved, array $spans, array $sources): array
    {
        $result = ['failures' => [], 'unresolved' => [], 'checked' => 0];
        ksort($routes);
        foreach ($routes as $name => $route) {
            $controller = $route['controller'] ?? null;
            if (!is_string($controller) || substr_count($controller, ':') !== 1) {
                $result['failures'][] = "{$name}: no apunta a un Clase:método (" . (is_string($controller) ? $controller : gettype($controller)) . ')';
                continue;
            }
            [$class, $method] = explode(':', $controller);
            $span = $spans[$controller] ?? null;
            if (!is_array($span)) {
                $result['failures'][] = "{$name}: {$class}::{$method}() no existe";
                continue;
            }
            $templates = [];
            $calls = 0;
            foreach ($resolved as $call) {
                if (is_array($call) && ($call['archivo'] ?? null) === $span['file'] && (int) ($call['linea'] ?? 0) >= $span['start'] && (int) ($call['linea'] ?? 0) <= $span['end']) {
                    $templates[(string) ($call['resuelta'] ?? '')] = ($call['existe'] ?? false) === true;
                    $calls++;
                }
            }
            //Un pintado que el censo no resolvió (cadena compuesta) puede ser el del formulario: sin resolver, no fallo.
            $dynamic = (int) ($span['renders'] ?? 0) > $calls;
            if ($templates === []) {
                $result['unresolved'][] = (string) $name;
                continue;
            }
            $own = array_filter($templates, static fn (string $template): bool => !str_starts_with($template, self::FORM_ROUTE_FRAME_DIR), ARRAY_FILTER_USE_KEY);
            $existing = array_keys(array_filter($own));
            if ($own !== [] && $existing === []) {
                $result['failures'][] = "{$name}: {$class}::{$method}() pinta " . implode(', ', array_keys($own)) . ', que no existe(n)';
                continue;
            }
            $withPiece = array_filter($existing, static fn (string $template): bool => self::templatePaintsPiece($template, $sources, 0, []));
            if ($withPiece === [] && $dynamic) {
                $result['unresolved'][] = (string) $name;
                continue;
            }
            $result['checked']++;
            if ($withPiece === []) {
                $result['failures'][] = "{$name}: {$class}::{$method}() pinta " . ($existing !== [] ? implode(', ', $existing) : 'solo el marco del panel (' . self::FORM_ROUTE_FRAME_DIR . ')') . ' y ninguna lleva la barra común: el formulario de alta o edición usa la pieza '
                    . implode(' o ', self::FORM_ROUTE_PIECES) . ' (panel/built-in/content/), directa o desde una plantilla que incluya';
            }
        }
        return $result;
    }

    /**
     * Si una plantilla (relativa a la raíz) nombra en una cadena de PHP una de FORM_ROUTE_PIECES, o una plantilla que la
     * nombre, hasta dos saltos. Una cadena con barra se busca junto a la plantilla, en la carpeta Views/ de su módulo y en
     * src/app/view/, con `.php` o sin él. Los comentarios no cuentan, ni el marco del panel (FORM_ROUTE_FRAME_DIR).
     *
     * @param string $template
     * @param array<string,string> $templates Plantilla relativa a la raíz => su código.
     * @param int $depth
     * @param array<string,bool> $seen
     * @return bool
     */
    protected static function templatePaintsPiece(string $template, array $templates, int $depth, array $seen): bool
    {
        $code = str_starts_with($template, self::FORM_ROUTE_FRAME_DIR) ? null : ($templates[$template] ?? null);
        if (!is_string($code) || isset($seen[$template])) {
            return false;
        }
        $seen[$template] = true;
        $strings = [];
        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
                $strings[] = substr($token->text, 1, -1);
            } elseif ($token->id === T_ENCAPSED_AND_WHITESPACE) {
                $strings[] = $token->text;
            }
        }
        foreach ($strings as $string) {
            foreach (self::FORM_ROUTE_PIECES as $piece) {
                if (preg_match('#(?:^|/)' . preg_quote($piece, '#') . '$#', $string) === 1) {
                    return true;
                }
            }
        }
        if ($depth >= 2) {
            return false;
        }
        $moduleViews = str_contains($template, '/Views/') ? explode('/Views/', $template, 2)[0] . '/Views/' : null;
        foreach ($strings as $string) {
            if (preg_match('#^/?[\w.-]+(?:/[\w.-]+)+$#', $string) !== 1) {
                continue;
            }
            $relative = ltrim($string, '/');
            foreach (array_filter([dirname($template) . '/', $moduleViews, 'src/app/view/']) as $dir) {
                foreach (str_ends_with($relative, '.php') ? [$relative] : [$relative . '.php'] as $candidate) {
                    if (self::templatePaintsPiece($dir . $candidate, $templates, $depth + 1, $seen)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * 53. Cada `//@areas` de cada suite nombra una ruta que existe y que cae dentro de una carpeta de
     * GatesTask::AREA_MODULES (ADR 0062): un área muerta no elige nunca su suite, y una del núcleo no hace falta, porque
     * un cambio en el núcleo ya las corre todas. «nucleo» es la excepción declarada (ADR 0066).
     *
     * @return string[]
     */
    protected static function checkSuiteAreas(): array
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('..')), '/');
        $failures = [];
        $suites = glob($repoRoot . '/src/' . GatesTask::SUITES_DIRECTORY . '/*.php') ?: [];
        $declaring = 0;
        $areas = 0;
        foreach ($suites as $file) {
            $declared = GatesTask::areasOf($file);
            if ($declared !== []) {
                $declaring++;
            }
            $relative = ltrim(str_replace($repoRoot, '', str_replace('\\', '/', $file)), '/');
            foreach ($declared as $area) {
                $areas++;
                if ($area === GatesTask::AREA_CORE) {
                    continue;
                }
                $exists = str_ends_with($area, '/') ? is_dir($repoRoot . '/' . $area) : is_file($repoRoot . '/' . $area);
                if (!$exists) {
                    $failures[] = $relative . ' — //@areas ' . $area . ' no existe: esa área no elegiría nunca la suite.';
                    continue;
                }
                $inModule = count(array_filter(GatesTask::AREA_MODULES, static fn (string $folder): bool => str_starts_with($area, $folder))) > 0;
                if (!$inModule) {
                    $failures[] = $relative . ' — //@areas ' . $area . ' no cae en ninguna carpeta de GatesTask::AREA_MODULES: un cambio'
                        . ' ahí ya corre todas las suites, así que esa área no sirve.';
                }
            }
        }
        echoTerminal("\e[94mINFO:\e[39m áreas de las suites: " . count($suites) . ' suite(s), ' . $declaring . ' con //@areas, '
            . $areas . ' área(s) declarada(s); las demás corren siempre con changed-since.');
        return $failures;
    }

    /**
     * 52. Nadie llama desde el código a un método que decide la operación por la ruta: uno cuyo cuerpo llama a
     * isEditRoute() saca alta o edición del NOMBRE de la ruta, y llamado desde otro código, con otra ruta, se equivoca en
     * silencio. «Mi organización» no guardaba desde la v8.0.0 por eso (#1447: saveProfileAction llamaba a action()).
     *
     * Se resuelve el receptor por tokens: `new Clase(…)`, `Clase::`, `$this`/`self`/`static`/`parent` y una variable
     * asignada con `new Clase` en la misma función. Lo que no se resuelve NO falla, pero se cuenta (LEY 15).
     *
     * @return string[]
     */
    protected static function checkRouteDecidedOperationCalls(): array
    {
        $start = hrtime(true);
        $base = rtrim(str_replace('\\', '/', basepath('')), '/');
        $universe = [];
        foreach (['app/classes', 'app/core'] as $folder) {
            if (!is_dir($base . '/' . $folder)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base . '/' . $folder, \RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                    $universe[] = ltrim((string) str_replace($base, '', str_replace('\\', '/', (string) $file->getPathname())), '/');
                }
            }
        }
        sort($universe);

        //Primera pasada: los métodos guardados, solo en los archivos que nombran isEditRoute.
        /** @var array<string,string[]> $guarded nombre del método => clases que lo guardan */
        $guarded = [];
        $sources = [];
        foreach ($universe as $relative) {
            $sources[$relative] = (string) @file_get_contents($base . '/' . $relative);
            if (mb_strpos($sources[$relative], 'isEditRoute') === false) {
                continue;
            }
            self::walkRouteDecidedTokens($sources[$relative], static function (array $tokens, int $i, ?string $class, ?string $method) use (&$guarded): void {
                if ($class === null || $method === null || $tokens[$i]->text !== 'isEditRoute' || !self::routeDecidedIsCall($tokens, $i)) {
                    return;
                }
                $previous = self::routeDecidedPrevious($tokens, $i);
                if ($previous === null || !$previous->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                    return;
                }
                $guarded[$method] = array_values(array_unique(array_merge($guarded[$method] ?? [], [$class])));
            });
        }

        //Segunda pasada: las llamadas a esos nombres, con su receptor. Las suites no cuentan: llaman a propósito, con la
        //ruta que toca, para probar la guarda (operation-from-route), y si se equivocan fallan en voz alta en su balance.
        $failures = [];
        $resolved = 0;
        $unresolved = 0;
        $suites = 0;
        foreach ($universe as $relative) {
            if (str_starts_with($relative, 'app/core/system-controllers/local-tests/')) {
                $suites++;
                continue;
            }
            $source = $sources[$relative];
            $mentions = false;
            foreach (array_keys($guarded) as $name) {
                if (mb_strpos($source, $name) !== false) {
                    $mentions = true;
                    break;
                }
            }
            if (!$mentions) {
                continue;
            }
            self::walkRouteDecidedTokens($source, static function (array $tokens, int $i, ?string $class, ?string $method, array $variables, array $uses, string $namespace) use ($guarded, $relative, &$failures, &$resolved, &$unresolved): void {
                $name = $tokens[$i]->text;
                if (!isset($guarded[$name]) || !self::routeDecidedIsCall($tokens, $i)) {
                    return;
                }
                $operator = self::routeDecidedPrevious($tokens, $i);
                if ($operator === null || !$operator->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                    return;
                }
                $position = array_search($operator, $tokens, true);
                $receiver = self::routeDecidedReceiver($tokens, is_int($position) ? $position : false, $class, $variables, $uses, $namespace);
                if ($receiver === null || !class_exists($receiver)) {
                    $unresolved++;
                    return;
                }
                $resolved++;
                foreach ($guarded[$name] as $owner) {
                    if (is_a($receiver, $owner, true)) {
                        $failures[] = $relative . ':' . $tokens[$i]->line . ' — llama a ' . $owner . '::' . $name . '(), que decide alta o'
                            . ' edición por el NOMBRE de la ruta (isEditRoute()): desde otro código, con otra ruta, se equivoca en'
                            . ' silencio. Llama al método que hace el trabajo con la operación explícita (como saveOrganization()).';
                        return;
                    }
                }
            });
        }

        $list = [];
        foreach ($guarded as $name => $owners) {
            foreach ($owners as $owner) {
                $list[] = $owner . '::' . $name;
            }
        }
        sort($list);
        $seconds = number_format((hrtime(true) - $start) / 1e9, 2, ',', '');
        echoTerminal("\e[94mINFO:\e[39m operación por la ruta: " . count($universe) . ' archivo(s) en src/app/classes y src/app/core;'
            . ' ' . count($list) . ' método(s) que deciden por isEditRoute(); ' . $resolved . ' llamada(s) a esos nombres resueltas, '
            . count($failures) . ' prohibida(s); ' . $unresolved . ' sin resolver (no cuentan); ' . $suites . ' archivo(s) de local-tests/'
            . ' fuera del universo de llamadas (las suites llaman a propósito); ' . $seconds . ' s.');
        echoTerminal("\e[94mINFO:\e[39m operación por la ruta, los guardados: " . implode(', ', $list) . '.');

        return $failures;
    }

    /**
     * Recorre los tokens de un archivo y llama a $visit en cada T_STRING con la clase, el método y las variables
     * asignadas con `new` de la función en curso.
     *
     * @param string $source
     * @param callable $visit
     * @return void
     */
    protected static function walkRouteDecidedTokens(string $source, callable $visit): void
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($source), static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $total = count($tokens);
        $namespace = '';
        $uses = [];
        //Cada entrada: [tipo, nombre, variables]. Tipo: class, method, function u other.
        $stack = [];
        $pending = null;
        $class = null;
        $method = null;
        $variables = [];
        for ($i = 0; $i < $total; $i++) {
            $token = $tokens[$i];
            if ($token->is(T_NAMESPACE) && $stack === []) {
                $name = $tokens[$i + 1] ?? null;
                $namespace = $name !== null && $name->is([T_STRING, T_NAME_QUALIFIED]) ? $name->text : '';
                continue;
            }
            if ($token->is(T_USE) && $stack === [] && isset($tokens[$i + 1]) && $tokens[$i + 1]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $full = ltrim($tokens[$i + 1]->text, '\\');
                $alias = (isset($tokens[$i + 2], $tokens[$i + 3]) && $tokens[$i + 2]->is(T_AS)) ? $tokens[$i + 3]->text : substr((string) strrchr('\\' . $full, '\\'), 1);
                $uses[$alias] = $full;
                continue;
            }
            if ($token->is([T_CLASS, T_TRAIT, T_ENUM, T_INTERFACE])) {
                $before = $tokens[$i - 1] ?? null;
                $name = $tokens[$i + 1] ?? null;
                if (($before === null || !$before->is([T_DOUBLE_COLON, T_NEW])) && $name !== null && $name->is(T_STRING)) {
                    $pending = ['class', ($namespace !== '' ? $namespace . '\\' : '') . $name->text];
                }
                continue;
            }
            if ($token->is(T_FUNCTION)) {
                $name = $tokens[$i + 1] ?? null;
                if ($name !== null && $name->text === '&') {
                    $name = $tokens[$i + 2] ?? null;
                }
                $top = end($stack);
                $isMethod = $top !== false && $top[0] === 'class' && $name !== null && $name->is(T_STRING);
                $pending = [$isMethod ? 'method' : 'function', $isMethod ? $name->text : null];
                continue;
            }
            if ($token->text === ';' && $pending !== null && $pending[0] === 'method') {
                $pending = null;
                continue;
            }
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $entry = $pending ?? ['other', null];
                $entry[2] = $variables;
                $stack[] = $entry;
                if ($entry[0] === 'class') {
                    $class = $entry[1];
                } elseif ($entry[0] === 'method') {
                    $method = $entry[1];
                    $variables = [];
                } elseif ($entry[0] === 'function') {
                    $variables = [];
                }
                $pending = null;
                continue;
            }
            if ($token->text === '}') {
                $entry = array_pop($stack);
                if ($entry !== null) {
                    if ($entry[0] === 'class') {
                        $class = null;
                    } elseif ($entry[0] === 'method') {
                        $method = null;
                    }
                    if ($entry[0] === 'method' || $entry[0] === 'function') {
                        $variables = $entry[2];
                    }
                }
                continue;
            }
            //`$x = new Clase`: la variable queda con su clase en esta función.
            if ($token->is(T_VARIABLE) && ($tokens[$i + 1]->text ?? '') === '=' && isset($tokens[$i + 2], $tokens[$i + 3]) && $tokens[$i + 2]->is(T_NEW)
                && $tokens[$i + 3]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $variables[$token->text] = self::routeDecidedName($tokens[$i + 3]->text, $uses, $namespace);
                continue;
            }
            if ($token->is(T_STRING)) {
                $visit($tokens, $i, $class, $method, $variables, $uses, $namespace);
            }
        }
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $i
     * @return bool Si el nombre va seguido de un paréntesis: una llamada
     */
    protected static function routeDecidedIsCall(array $tokens, int $i): bool
    {
        return ($tokens[$i + 1]->text ?? '') === '(';
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $i
     * @return \PhpToken|null El token anterior (los espacios y comentarios ya no están)
     */
    protected static function routeDecidedPrevious(array $tokens, int $i): ?\PhpToken
    {
        return $tokens[$i - 1] ?? null;
    }

    /**
     * @param string $name
     * @param array<string,string> $uses
     * @param string $namespace
     * @return string La clase con su espacio de nombres
     */
    protected static function routeDecidedName(string $name, array $uses, string $namespace): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $first = explode('\\', $name)[0];
        if (isset($uses[$first])) {
            return $uses[$first] . substr($name, strlen($first));
        }
        return ($namespace !== '' ? $namespace . '\\' : '') . $name;
    }

    /**
     * La clase del receptor de una llamada, o null si no se sabe.
     *
     * @param \PhpToken[] $tokens
     * @param int|false $operator La posición del `->` o el `::`
     * @param string|null $class La clase en curso
     * @param array<string,string> $variables
     * @param array<string,string> $uses
     * @param string $namespace
     * @return string|null
     */
    protected static function routeDecidedReceiver(array $tokens, int|false $operator, ?string $class, array $variables, array $uses, string $namespace): ?string
    {
        if ($operator === false || $operator < 1) {
            return null;
        }
        $before = $tokens[$operator - 1];
        if ($before->is(T_VARIABLE)) {
            return $before->text === '$this' ? $class : ($variables[$before->text] ?? null);
        }
        if ($before->is(T_STATIC) || in_array(strtolower($before->text), ['self', 'static'], true)) {
            return $class;
        }
        if (strtolower($before->text) === 'parent') {
            $parent = $class !== null && class_exists($class) ? get_parent_class($class) : false;
            return $parent !== false ? $parent : null;
        }
        if ($before->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && $tokens[$operator]->is(T_DOUBLE_COLON)) {
            return self::routeDecidedName($before->text, $uses, $namespace);
        }
        //`(new Clase(…))->`: se busca el paréntesis que abre y se mira si empieza por `new`.
        if ($before->text === ')') {
            $depth = 0;
            for ($j = $operator - 1; $j >= 0; $j--) {
                $text = $tokens[$j]->text;
                if ($text === ')') {
                    $depth++;
                } elseif ($text === '(') {
                    $depth--;
                    if ($depth === 0) {
                        $new = $tokens[$j + 1] ?? null;
                        $name = $tokens[$j + 2] ?? null;
                        if ($new !== null && $new->is(T_NEW) && $name !== null && $name->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                            return self::routeDecidedName($name->text, $uses, $namespace);
                        }
                        return null;
                    }
                }
            }
        }
        return null;
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new VerifyIntegrityTask($startRoute, $namePrefix);
        $route = new Route(
            $instance->route,
            $instance->controller,
            $instance->name,
            $instance->method,
            $instance->requireLogin,
            null,
            $instance->rolesAllowed->getArrayCopy(),
            $instance->defaultParamsValues,
            $instance->middlewares
        );
        return $route;
    }

}
