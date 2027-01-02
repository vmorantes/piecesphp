<?php

/**
 * @pcsphp-config ambos
 * Qué conviene editar aquí: el nombre, la zona horaria, los colores, la llave de la aplicación, los destinatarios, la seguridad y las claves de tu instalación. Lo que calcula el dominio y las rutas de estáticos es del framework.
 */

defined('BASEPATH') or die();

//========================================================================================
/*                                                                                      *
 *                           CONFIGURACIONES DE LA APLICACIÓN                           *
 *                                                                                      */
//========================================================================================
/**
 * Las claves de este archivo, su tipo y su efecto: source-docs/project/docs/piecesphp/content/configuration.md, «config.php».
 */

//──── Arranque del proyecto ─────────────────────────────────────────────────────────────

//── Del clon ──
//true: todo; 'headless': sin páginas públicas HTML, con sus datos (JSON) y la API; false: solo el panel y el acceso.
$config['public_area'] = true;
//Dónde vive el panel: 'admin', 'gestion'… (vacío, en la raíz, aún no está soportado). Las rutas conservan sus nombres.
$config['admin_path'] = 'admin';
//Adónde lleva el acceso a quien ya tiene sesión: el NOMBRE de una ruta. Sustituye a admin_url de roles.php.
$config['login_redirect_route'] = 'admin';
//Direcciones viejas que ya no reclama ninguna ruta: exacta => nombre de ruta, o prefijo viejo => prefijo nuevo, con 301.
//En desuso desde que nace, se retira en la 12.0.0. Ejemplo: 'prefixes' => ['/admin' => '/gestion'].
$config['legacy_redirects'] = [
    'enabled' => false,
    'paths' => [],
    'prefixes' => [],
];

//──── Generales ─────────────────────────────────────────────────────────────────────────

//── Del clon ──
date_default_timezone_set('America/Bogota');

/**
 * @var array $config
 * */

//── Del framework: no lo edites ──
$config['domain'] = $_SERVER['HTTP_HOST'];
$config['domain_protocol'] = (isset($_SERVER['HTTPS']) ? "https://" : "http://");
$config['base_domain_path'] = str_replace(basename($_SERVER['SCRIPT_NAME']), "", $_SERVER['SCRIPT_NAME']);
$config['base_domain_url'] = $config['domain_protocol'] . $config['domain'];
$config['base_url'] = $config['base_domain_url'] . $config['base_domain_path'];

//── Del clon ──
$config['default_lang'] = "es";
//Locale de Open Graph por idioma (og:locale). Un idioma sin entrada emite su código solo.
$config['og_locales'] = ['es' => 'es_CO', 'en' => 'en_US'];
$config['cache_stamp_render_files'] = true;

$config['title_app'] = "Nombre Plataforma";
$config['owner'] = "Nombre Plataforma";

$config['keywords'] = [
    'Website',
    'Application',
];

$config['description'] = "Descripción de la página.";

//Colors and fonts
$config['main_brand_color'] = "#00008B";
//Vacío: automático (con el acento de fábrica, el oscuro del logo; con uno propio, lo deriva el tema).
$config['main_brand_color_dark'] = "";
$config['second_brand_color'] = "#0B7A77";
$config['third_brand_color'] = "#E8730C";
$config['meta_theme_color'] = "#00008B";
//Vacío, no se publica y manda el tema: la serie 5 es light-dark(), y fijarla rompería el modo oscuro.
$config['data_color_2'] = "";
$config['data_color_3'] = "";
$config['data_color_4'] = "";
$config['data_color_5'] = "";
$config['theme_font'] = "atkinson-hyperlegible-next";
$config['theme_font_size'] = 14;
$config['theme_radius'] = 8;

//Varios

//Destinatarios del formulario de contacto, del correo de «otros problemas» (si osTicket falta o falla) y del formulario
//de soporte del panel. Vacíos: no se envía. Nunca una dirección real en el código: todo clon la heredaría.
$config['contact_form_recipients'] = [];
$config['other_problems_recipients'] = [];
//La de soporte es de EJEMPLO (dominio reservado, RFC 2606: nadie la recibe) para que el botón se vea; un aviso pide
//cambiarla (support-recipients-placeholder). Vacía, el botón de soporte no sale.
$config['support_form_recipients'] = ['help@example.org'];
$config['LabsMobileAPIKey'] = "correo@domain.tld:API_KEY";
$config['LabsMobileSendInLocal'] = true;
//Rutas públicas del framework que tu proyecto sustituye, por nombre (public-index, public-generic…); vacía, ninguna.
$config['public_area_ignore_routes'] = [];
//Categorías de publicaciones que no se pueden eliminar, por id (las que tu proyecto busca por id); vacía, solo «Sin categoría».
$config['publications_protected_categories'] = [];
//Tipos de archivo de Documentos: claves de FileValidator. Vacía o con una que no exista, rigen estos y queda un aviso.
//Con 'any', cualquiera: por el formulario un .php se guarda, pero no se ejecuta; la entrada MCP lo rechaza.
$config['documents_allowed_types'] = [
    'pdf',
    'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
    'odt', 'ods', 'odp',
    'txt', 'csv',
    'jpg', 'jpeg', 'png', 'webp', 'gif',
    'zip', 'rar', '7z',
];
//El sitio público hecho con marcas (ADR 0084): la carpeta de app/view/ que importó `bin/cli public-site-import`; vacío, ninguno.
$config['public_site'] = '';
//Publicar el diseño del sitio (ADR 0110). Encendido, el programador del servidor lanza `public-site-inbox` cada minuto, con el dueño
//de los archivos. sftp: la carpeta del diseñador, absoluta, ya creada y FUERA de lo que sirve la web; vacía, solo desde el panel.
$config['public_site_publish'] = [
    'enabled' => false,
    'inbox' => 'tmp/public-site-inbox',
    'sftp' => '',
    'state' => 'app/public-site-state',
    'max_files' => 5000,
    'max_bytes' => 314572800,
    'max_upload' => 104857600,
    'pending' => 10,
];
//La llave del cron (CronJobKey) no va aquí: la pone secure-keys/cronjob (core/extensions/api-keys.php). Sin ella, la ruta
//del cron no acepta ninguna.

//──── Seguridad ─────────────────────────────────────────────────────────────────────────

$config['app_key'] = 'TODO:secret';
//El nombre de la sesión (cookie y cabecera) de ESTA instalación: letras, dígitos y _, hasta 64. Cambiarlo cierra todas las
//sesiones abiertas. Lo propone y lo escribe `bin/cli session-name` (@codigo-comentado: la plantilla, debajo).
//$config['session_token_name'] = 'JWTAuth';
$config['check_aud_on_auth'] = true;
//Orígenes exactos —esquema, host y puerto, como `https://app.ejemplo.com:8443`— que reciben CORS CON credenciales.
//Cada uno recibe las cookies del usuario en sus peticiones: el propio de la instalación ya va incluido.
$config['cors_credentials_origins'] = [];
//Dominios que sirven esta instalación (".dominio" incluye sus subdominios); vacía, cualquiera.
$config['allowed_hosts'] = [];
//Con true, «example.org» en la lista admite también «www.example.org»; con false, cada uno se escribe.
$config['allowed_hosts_infer_www'] = true;
//Límite de intentos de generate-otp, check-totp, two-factor-auth-status, del segundo factor y de la contraseña del login (OTPRateLimiter).
//uniformResponse: generate-otp responde lo mismo exista o no el usuario. oneUseCodeMinutes: la validez del código de un uso.
$config['otp_security'] = [
    'maxFailuresPerUser' => 5,
    'maxFailuresPerIP' => 20,
    'windowMinutes' => 15,
    'lockMinutes' => 15,
    'uniformResponse' => true,
    'oneUseCodeMinutes' => 20,
    //Login con contraseña: una IP con tantos fallos en windowMinutes queda frenada lockMinutes, sin mirar el usuario.
    'loginMaxFailuresPerIP' => 5,
    //La cuenta solo se bloquea (con failedAttempts al tope) si sus fallos vienen de al menos tantas IP distintas…
    'loginAccountDistinctIPs' => 3,
    //…dentro de esta ventana, en minutos.
    'loginAccountWindowMinutes' => 1440,
];

//── Del framework: no lo edites ──
//──── Statics ───────────────────────────────────────────────────────────────────────────
$config['statics_path'] = __DIR__ . '/../../statics';
//Sufijo en disco de lo privado de uploads (ProtectedUploads): foto.jpg.protected. La URL nunca lo lleva.
$config['protected_uploads_suffix'] = '.protected';

//── Del clon ──
//──── Extras ────────────────────────────────────────────────────────────────────────────

//Claves de reCAPTCHA v3 de PRUEBA del propietario: solo valen en sus dominios de prueba y en localhost.
//En producción, las reales van en las claves seguras (ver api-keys.php), que tienen prioridad.
$config['GoogleReCaptchaV3TestSiteKey'] = '6Le1Zb8tAAAAAOmAjR_AV6Pinr4D3OTRqAh_7ws-';
$config['GoogleReCaptchaV3TestSecretKey'] = '6Le1Zb8tAAAAACveNPehd0WXtX6NkK7P915giuWG';

//Inteligencia artificial
$config['translationAIEnable'] = true;

//──── Azure ─────────────────────────────────────────────────────────────────────────────
$config['Azure'] = [
    'BASE_STORAGE_ACCOUNT_NAME' => '',
    'BASE_STORAGE_ACCOUNT_KEY' => '',
    //Asociada al contenedor: X
    'BASE_STORAGE_ACCESS_QUERY_PARAMS' => '',
    //Speech to text
    'SPEECH_SUBSCRIPTION_KEY' => '',
    'SPEECH_REGION' => 'eastus',
];

//──── Geolozalización ───────────────────────────────────────────────────────────────────
//GeoIP
$config['GEO_IP'] = [
    'custom_directory' => realpath(__DIR__ . '/../../geoip'),
];
ini_set('geoip.custom_directory', $config['GEO_IP']['custom_directory']);

//======Información complementaria para mostrar en la aplicación========

//Desarrollador: el crédito del pie del menú del panel (P263). Fijo por clon, aquí y no en el panel; vacío no se pinta.
//Ejemplo: 'developer' => 'Mi Empresa S.A.S.', 'developer_logo' => 'statics/images/mi-empresa.svg', 'developer_url' => 'https://mi-empresa.example'
$config['developer'] = 'Nombre Desarrollador';
$config['developer_logo'] = 'statics/images/developer-logo.png';
//Su logo en blanco en modo oscuro (un PNG con fondo transparente): 1 sí, 0 no; sin poner o false, solo el de fábrica.
// $config['developer_logo_invert_on_dark'] = 1;
$config['developer_url'] = '';
//Las preguntas frecuentes del proyecto, si las tiene; vacío, la entrada no sale.
$config['help_faq_url'] = '';
//El manual de usuario del panel (ADR 0072): si lo ven las cuentas que aún no están aprobadas.
$config['manual_for_pending'] = true;

//Listeners
\PiecesPHP\Core\BaseEventDispatcher::defaultListen(\PiecesPHP\Core\BaseEventDispatcher::EVENT_INIT_ROUTES_NAME, function () {
    //Cuando se registran las rutas
    //Do something
});
