<?php

use App\Controller\PublicAreaController;
use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\BaseEventDispatcher;
use PiecesPHP\Core\BaseToken;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\Logs\ExpiredSessionsLog;
use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\DependenciesInjector;
use PiecesPHP\Core\Routing\InvocationStrategy;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\RequestRouteFactory;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Routing\ResponseRouteFactory;
use PiecesPHP\Core\Routing\Router;
use PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException;
use PiecesPHP\Core\Routing\Slim3Compatibility\Http\StatusCode;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Statics\ProtectFileMiddleware;
use PiecesPHP\Core\Validation\Parameters\Exceptions\InvalidParameterValueException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\MissingRequiredParameterException;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\Terminal\LoadFailures;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\Authentication\SessionCookie;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\ImpersonationController;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserSystemFeaturesLang;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Spatie\Url\Url as URLManager;
use SystemApprovals\SystemApprovalsMiddleware;
use SystemApprovals\SystemApprovalsRoutes;
use Terminal\Controllers\TerminalController;
use Terminal\Tasks\GatesTask;

/**
 * --------------------------------------------------------------------------
 * Inicialización del Núcleo (Core Bootstrap)
 * --------------------------------------------------------------------------
 * Carga el archivo principal de inicialización que prepara el entorno
 * de la aplicación (constantes, helpers, autoloaders, etc.).
 */
require __DIR__ . '/app/core/bootstrap.php';

/**
 * --------------------------------------------------------------------------
 * Registro de Assets Globales
 * --------------------------------------------------------------------------
 * Carga las definiciones de recursos estáticos globales (hojas de estilo y scripts).
 */
require_once basepath("app/config/assets.php");

/**
 * --------------------------------------------------------------------------
 * Inyección de Dependencias y Rutas
 * --------------------------------------------------------------------------
 * Define los contenedores base requeridos por Slim Framework.
 */
require_once basepath("app/config/containers.php");

/** @var array $container_configurations */
// Asignación de la instancia del inyector de dependencias (DI) al sistema
set_config(
    'slim_container',
    new DependenciesInjector($container_configurations)
);
/**
 * @var DependenciesInjector
 */
$globalDI = get_config('slim_container');

/**
 * --------------------------------------------------------------------------
 * Assets del Sistema de Sesión
 * --------------------------------------------------------------------------
 * Añade los scripts de control de sesión de usuario en el frontend si
 * el parámetro 'control_access_login' está habilitado.
 */
if (get_config('control_access_login') === true) {
    add_global_requireds_assets([
        base_url('statics/core/js/user-system/PiecesPHPSystemUserHelper.js'),
        base_url('statics/core/js/user-system/main_system_user.js'),
        base_url('statics/core/js/user-system/PiecesPHPGenericHandlerSession.js'),
    ], 'js');
}

/**
 * --------------------------------------------------------------------------
 * Configuración de la Aplicación por Defecto
 * --------------------------------------------------------------------------
 * Inicializa los parámetros visuales (favicons, logos) y valores por
 * defecto como correos y títulos de la aplicación.
 */
//Siempre: el interruptor solo oculta las pantallas (P429).
$default_configurations_values = [
    'favicon' => 'statics/images/favicon.png',
    'favicon-back' => 'statics/images/favicon-back.png',
    'logo' => 'statics/images/logo.png',
    'backgrounds' => [
        'statics/login-and-recovery/images/login/bg1.jpg',
        'statics/login-and-recovery/images/login/bg2.jpg',
        'statics/login-and-recovery/images/login/bg3.jpg',
        'statics/login-and-recovery/images/login/bg4.jpg',
        'statics/login-and-recovery/images/login/bg5.jpg',
    ],
    'backgoundProblems' => 'statics/login-and-recovery/images/login/problems-background.jpg',
    'partners' => 'statics/images/partners.png',
    'partnersVertical' => 'statics/images/partners-vertical.png',
    'open_graph_image' => 'statics/images/open_graph.jpg',
];

$default_configurations_values['title_app'] = get_config('title_app');
$default_configurations_values['mail'] = get_config('mail');
$default_configurations_values['mail'] = $default_configurations_values['mail'] !== false ? $default_configurations_values['mail'] : [
    'auto_tls' => true,
    'protocol' => 'ssl',
    'host' => 'smtp.zoho.com',
    'auth' => true,
    'user' => 'correo@correo.com',
    'password' => '123456',
    'port' => 465,
];
$default_configurations_values['owner'] = get_config('owner') !== false ? get_config('owner') : '';
$default_configurations_values['description'] = get_config('description') !== false ? get_config('description') : 'Descripción de la página.';
if (get_config('osTicketAPI') !== false) {
    $default_configurations_values['osTicketAPI'] = get_config('osTicketAPI');
}
if (get_config('osTicketAPIKey') !== false) {
    //Sellada como la guarda el panel (ConfigOptions::SHAPE_SECRET): aquí aún no la ha declarado nadie.
    $default_configurations_values['osTicketAPIKey'] = is_string(get_config('osTicketAPIKey')) ? ConfigOptions::sealSecret(get_config('osTicketAPIKey')) : get_config('osTicketAPIKey');
}
$default_configurations_values['meta_theme_color'] = get_config('meta_theme_color') !== false ? get_config('meta_theme_color') : '#13436C';
$default_configurations_values['keywords'] = get_config('keywords') !== false ? get_config('keywords') : [
    'Website',
];
$default_configurations_values['check_aud_on_auth'] = get_config('check_aud_on_auth') !== false ? get_config('check_aud_on_auth') : true;

ksort($default_configurations_values);
SettingsModel::initializateConfigurations($default_configurations_values);

//La carga de las opciones de la base va tras RouteGroup::initRoutes(false): hasta registrar las rutas ningún módulo ha
//declarado sus opciones, y sin declarar no se aplican (ADR 0055, segunda versión).

/**
 * --------------------------------------------------------------------------
 * Configuración del Enrutador (Router)
 * --------------------------------------------------------------------------
 * Crea la instancia principal de la aplicación enrutadora y ajusta
 * el BasePath de la URIs enviadas al servidor.
 */
$app = Router::createRouter(get_config('slim_container'));
$routerBasePath = appbase();
$routerBasePath = trim($routerBasePath, '/');
$routerBasePath = "/" . $routerBasePath;
$routerBasePath = $routerBasePath == '/' ? '' : $routerBasePath;
$app->setBasePath($routerBasePath);

/**
 * --------------------------------------------------------------------------
 * Lo que se envía tiene que ser texto legible (UTF-8)
 * --------------------------------------------------------------------------
 * ANTES del que analiza el cuerpo a propósito: el último registrado corre primero,
 * así que este corre después de él, de la sesión y de los permisos.
 */
$app->add(new Utf8InputMiddleware());

/**
 * --------------------------------------------------------------------------
 * Middleware de Parseo del Body (BodyParsingMiddleware)
 * --------------------------------------------------------------------------
 * Habilita la decodificación automática del cuerpo de la petición HTTP
 * para Content-Types como application/json, application/xml y
 * application/x-www-form-urlencoded. Sin esto, getParsedBody() devuelve
 * null para peticiones con payload JSON.
 */
$app->addBodyParsingMiddleware();

/**
 * --------------------------------------------------------------------------
 * MIDDLEWARE GLOBAL PRINCIPAL (PRE-ENRUTAMIENTO)
 * --------------------------------------------------------------------------
 * Intercepta toda petición HTTP. Contiene la lógica core de seguridad,
 * validación de sesiones, expiración por inactividad, control de idiomas (i18n)
 * y jerarquía de permisos de roles, previas al controlador de destino.
 */
$app->add(function (RequestRoute $request, RequestHandlerInterface $handler) use ($globalDI) {

    $handleCors = function (RequestRoute $request, ResponseRoute $response) use ($globalDI) {
        //Cabeceras CORS para peticiones desde otros orígenes (Solo en "modo API")
        if (API_MODULE) {
            if ($globalDI instanceof DependenciesInjector) {
                $response = $globalDI->get('cors')($request, $response);
            }
        }
        return $response;
    };

    // Atrapa mensajes 'flash' (sesiones volátiles de una sola vez) y excepciones previas al enrutamiento
    $flashMessagesExceptionRender = get_flash_messages(BaseController::class);
    /** @var \Throwable|null */
    $flashMessagesExceptionRender = $flashMessagesExceptionRender['render_exception'] ?? null;

    // Plantilla de respuesta HTTP vacía para mutarla y retornar en caso de rechazos 403 o 404
    $emptyResponse = new ResponseRoute();
    $emptyResponse = ($handleCors)($request, $emptyResponse);

    // Obtiene el objeto ruta resuelto tras machear la URI solicitada
    $route = $request->getRoute();

    if (empty($route)) {
        throw new NotFoundException($request, $emptyResponse);
    }
    //Para el contexto de un error que salte en esta petición (ADR 0060 §6).
    \PiecesPHP\Core\CustomErrorsHandlers\GenericHandler::setRouteName((string) $route->getName());

    if ($flashMessagesExceptionRender !== null) {
        throw $flashMessagesExceptionRender;
    }

    // --- 1. Gestión de Internacionalización y Multi-idioma (i18n) ---
    // Identifica el lenguaje actual y establece las alternativas URL para dicho idioma.
    $isGenericView = $route->getName() == 'public-generic';
    $allowedLangs = Config::get_allowed_langs();
    $currentLang = Config::get_lang();
    $alternativesURL = [];
    $alternativesURLIncludeCurrent = [];
    $setAlternativesLangsURLs = function (bool $isExternalCall = false) use ($route, $allowedLangs, &$currentLang, $isGenericView, &$alternativesURL, &$alternativesURLIncludeCurrent) {

        $currentLang = Config::get_lang();
        $alternativesURL = [];
        $alternativesURLIncludeCurrent = [];

        foreach ($allowedLangs as $lang) {

            $isDiffOfCurrentLang = $currentLang != $lang;
            $alternativesURLIncludeCurrent[$lang] = get_lang_url($currentLang, $lang);
            if ($isDiffOfCurrentLang) {
                $alternativesURL[$lang] = get_lang_url($currentLang, $lang);
            }

            if ($isGenericView) {
                $arguments = $route->getArguments();

                if (array_key_exists('name', $arguments)) {

                    $nameGenericView = $arguments['name'];

                    if (is_string($nameGenericView)) {
                        $nameGenericViewLang = lang(PublicAreaController::LANG_REPLACE_GENERIC_TITLES, $nameGenericView, $lang);
                        $alternativesURLIncludeCurrent[$lang] = str_replace($nameGenericView, $nameGenericViewLang, $alternativesURLIncludeCurrent[$lang]);
                        if ($isDiffOfCurrentLang) {
                            $alternativesURL[$lang] = str_replace($nameGenericView, $nameGenericViewLang, $alternativesURL[$lang]);
                        }
                    }
                }
            }
        }

        foreach ($alternativesURL as $lang => $url) {
            $urlNoParams = remove_url_params($url, []);
            $alternativesURL[$lang] = URLManager::fromString($urlNoParams)->withQueryParameter('i18n', $lang)->__toString();
        }

        foreach ($alternativesURLIncludeCurrent as $lang => $url) {
            $urlNoParams = remove_url_params($url, []);
            $alternativesURLIncludeCurrent[$lang] = URLManager::fromString($urlNoParams)->withQueryParameter('i18n', $lang)->__toString();
        }

        Config::set_config('alternatives_url', $alternativesURL);
        Config::set_config('alternatives_url_include_current', $alternativesURLIncludeCurrent);

    };
    ($setAlternativesLangsURLs)();
    Config::set_config('calculate_alternatives_langs_urls', function () use ($setAlternativesLangsURLs) {($setAlternativesLangsURLs)(true);});

    // --- 2. Preparación y Validación Inicial de Sesiones ---
    // Obtiene el token emitido y el nombre de la ruta solicitada
    $JWT = SessionToken::getJWTReceived();
    $name_route = $route->getName(); //Nombre de la ruta
    $methods = $route->getMethods(); //Métodos que acepta la ruta solicitada
    $arguments = $route->getArguments(); //Argumentos pasados en la url
    $user = null; // Variable principal que contendrá la entidad Usuario si este superó todas las validaciones

    //Control de acceso por login
    // Bandera maestra: Determina si el sistema exige autenticación de forma predeterminada para cualquier vista
    $control_access_login = get_config('control_access_login');

    //Verifica validez del JWT
    // Comprobación de P1 (Firma y Vigencia). ¿El token JWT provisto fue sellado por esta API y no ha caducado?
    $isActiveSession = SessionToken::isActiveSession($JWT);

    //En caso de ser desde la terminal conectarse al root

    // --- 3. Ejecución desde Consola ---
    // Fuerzo un login de ROOT si se está ejecutando en CLI (Terminal) sin sesión.
    $terminalSession = false;
    if (!$isActiveSession && get_config('terminalData')->isTerminal()) {
        $rootUser = new UsersModel(1);
        if ($rootUser->id !== null) {
            //EL TOKEN DICE QUIÉN, NUNCA QUÉ ES: lo que este usuario ES se lee de su fila en cada petición. Sin fila de
            //sesión y marcado: solo vale en el terminal (UserSessions::tokenIsValid()).
            $JWT = UserSessions::terminalToken((int) $rootUser->id);
            $_SERVER["HTTP_" . mb_strtoupper(SessionToken::tokenName())] = $JWT;
            //La terminal no es una sesión de un navegador: las marcas de revocación no se le aplican (H289).
            $terminalSession = true;
            $isActiveSession = SessionToken::isActiveSession($JWT, null, true);
        }
    }

    //Renueva un token caducado solo si la ruta lo declara con ->renewExpired(true); la revocación se decide abajo,
    //con el iat del token VIEJO, antes de fabricar el nuevo.
    $ignoreExpired = (get_route_info((string) $route->getName())['renew_expired'] ?? false) === true;

    // --- 4. Manejo de Expiración de Sesión ---
    // Una línea en app/logs/expired-sessions.log, sin el token y solo si la instalación lo
    // enciende (ADR 0039). Antes: un .json por petición con el JWT entero, y un recorrido de la
    // carpeta en cada caducidad.
    if (!$isActiveSession) {

        // Desencripta la info del token brincándose la validación de tiempo para rescatar qué usuario intentó operar.
        $expiredUserData = (object) BaseToken::getData($JWT, null, null, true);

        //Se decodifica SIEMPRE, no solo para el registro: la revocación de más abajo decide con la
        //fecha de ESTE token viejo, y sin ella esa lista sería la puerta trasera de un revocado.
        $expiredToken = BaseToken::decode($JWT, BaseToken::getSecretKey(), BaseToken::$encrypt, true);

        if (ExpiredSessionsLog::enabled()) {
            ExpiredSessionsLog::record(
                isset($expiredUserData->id) ? (int) $expiredUserData->id : null,
                $route->getName(),
                $request->getRequestTarget(),
                \PiecesPHP\Core\VisitorIP::get(),
                is_object($expiredToken) && isset($expiredToken->iat) ? (int) $expiredToken->iat : null,
                is_object($expiredToken) && isset($expiredToken->exp) ? (int) $expiredToken->exp : null,
                $ignoreExpired
            );
        }

        if ($ignoreExpired && is_object($expiredUserData) && isset($expiredUserData->id)) {
            $expiredUser = new UsersModel((int) $expiredUserData->id);
            //LA REVOCACIÓN SE DECIDE AQUÍ, con la fecha del token VIEJO: el que se fabrica abajo nace ahora, después de
            //cualquier marca, y la comprobación de más abajo lo daría por bueno. Sin esto, esta lista era la puerta
            //trasera de un usuario revocado y de la marca global.
            $expiredDecoded = $expiredToken;
            $expiredCreated = is_object($expiredDecoded) && isset($expiredDecoded->iat) && is_int($expiredDecoded->iat) ? $expiredDecoded->iat : null;
            $expiredUserMark = $expiredUser->sessionsValidFrom;
            $expiredUserMark = $expiredUserMark instanceof \DateTimeInterface ? $expiredUserMark->format('Y-m-d H:i:s') : (is_string($expiredUserMark) ? $expiredUserMark : null);
            //Y la sesión: el mismo identificador, y solo si su fila sigue abierta (ADR 0026, fase B).
            $expiredSessionID = $expiredUserData->sid ?? null;
            //Una fila app no se renueva aquí: su sid vive años y cualquier token viejo de esa sesión volvería a valer.
            if ($expiredUser->id !== null && SessionToken::isCreatedAfterMarks($expiredCreated, $expiredUserMark) && UserSessions::identifierIsRenewable($expiredSessionID, (int) $expiredUser->id)) {
                $JWT = SessionToken::generateToken([
                    'id' => $expiredUser->id,
                    'sid' => $expiredSessionID,
                ], null, UserSessions::tokenLifetime());
                $_SERVER["HTTP_" . mb_strtoupper(SessionToken::tokenName())] = $JWT;
                // Comprobación de P1 (Firma y Vigencia). ¿El token JWT provisto fue sellado por esta API y no ha caducado?
                $isActiveSession = SessionToken::isActiveSession($JWT);
            }
        }
    }

    //Verifica la validez del usuario activo si hay una sesion activa
    $organizationID = null;
    $organizationMapper = null;
    $user = null;
    $userIsOrganizationAdministrator = false;

    // --- 5. Extracción y Verificación Activa en Base de Datos ---
    // Si existe sesión validada internamente, se confirma extrae del
    // Token JWT y procede a comprobar en la Base de Datos que el
    // usuario no haya sido inhabilitado, borrado, etc.
    if ($isActiveSession) {

        $userJWTData = BaseToken::getData($JWT); //Información del usuario
        //Lo que dice el token ANTES de una suplantación: la fila de la sesión es de este usuario, no del suplantado.
        $tokenSessionData = $userJWTData instanceof \stdClass ? clone $userJWTData : null;
        $tokenUserID = $tokenSessionData !== null && isset($tokenSessionData->id) && Validator::isInteger($tokenSessionData->id) ? (int) $tokenSessionData->id : 0;
        // --- Clase Anónima de Validación DTO ---
        // Envuelve la data del token para asegurar que posee las propiedades 'id' y 'type' con valores enteros fiables
        // antes de cruzar los datos contra MySQL.
        $validationUserObject = new class($userJWTData)
        {
            /**
             * El usuario entrante
             *
             * @var \stdClass
             */
            private $element = null;
            /**
             * El usuario
             *
             * @param \stdClass $user
             */
            public function __construct(\stdClass $user)
            {
                $this->setUser($user);
            }
            /**
             * El usuario
             *
             * @param \stdClass $user
             */
            public function setUser(\stdClass $user): void
            {
                $this->element = $user;
            }
            /**
             * Consumo a Base de Datos: Comprueba si el ID desencriptado del token existe físicamente
             * en MySQL y arma su nombre completo. Esto blinda los casos donde un Token es válido
             * pero el usuario fue eliminado de la base de datos.
             *
             * @return \stdClass|null
             */
            public function getUserFromDatabase()
            {
                $user = null;

                if ($this->isValid()) {

                    $usersModel = UsersModel::model()->select()->where(['id' => $this->element->id]);
                    $usersModel->execute();
                    $user = $usersModel->result();
                    $user = count($user ?? []) > 0 ? $user[0] : null;

                    if ($user !== null) {
                        $fullname = [
                            trim(is_string($user->firstname) ? $user->firstname : ''),
                            trim(is_string($user->firstLastname) ? $user->firstLastname : ''),
                            trim(is_string($user->secondname) ? $user->secondname : ''),
                            trim(is_string($user->secondLastname) ? $user->secondLastname : ''),
                        ];
                        $user->fullName = trim(implode(' ', $fullname));
                    }
                }

                return $user;
            }
            /**
             * Valida que la variable de entrada sea un objeto con un id válido.
             *
             * EL TOKEN DICE QUIÉN, NUNCA QUÉ ES: lo que ese usuario es —su tipo, su estado, su
             * organización— se lee de la fila, releída unas líneas más abajo, en cada petición.
             *
             * @return bool
             */
            public function isValid(): bool
            {
                return $this->hasID();
            }
            /**
             * Valida que sea un objeto
             *
             * @return bool
             */
            public function isObject(): bool
            {
                return $this->element instanceof \stdClass;
            }
            /**
             * Valida que tenga un ID válido
             *
             * @return bool
             */
            public function hasID(): bool
            {
                $e = $this->element;
                return $this->isObject() && isset($e->id) && $this->isInteger($e->id);
            }
            /**
             * Valida que sea un entero válido
             *
             * @param string|int $value
             * @return bool
             */
            public function isInteger($value): bool
            {
                return (is_string($value) && ctype_digit((string) $value)) || is_int($value);
            }
        };

        $user = $validationUserObject->getUserFromDatabase();
        //Si su tipo ya no es un rol, no hay sesión y se cierra su fila; el usuario NO se borra (P290, fase 1): un aviso se
        //lo dice a root. El usuario de sistema no tiene rol a propósito: se le cierra la puerta igual.
        if (!Roles::roleExists($user->type ?? -999) && $user !== null) {
            if (!UsersModel::isSystemUser((int) $user->id) && UserSessions::tokenIsValid($tokenSessionData, $tokenUserID)) {
                $invalidTypeSession = UserSessions::current();
                if ($invalidTypeSession !== null) {
                    UserSessions::close((int) $invalidTypeSession['id'], null, UserSessions::REASON_INVALID_TYPE);
                }
                //Y su cookie fuera: es HttpOnly, el navegador no puede borrarla.
                SessionCookie::forget();
            }
            $isActiveSession = false;
            $user = null;
        }

        // --- 6. Impersonación (Login as) ---
        // Root puede actuar como otro usuario (P204 a). El estado vive en una cookie FIRMADA que solo escriben y borran
        // las rutas de ImpersonationController; aquí solo se lee. El GET CONNECT_AS_ANOTHER_USER_ID_GET_PARAM_NAME ya
        // no activa nada.
        set_config(ROOT_ORIGINAL_ID_CONFIG_NAME, null);
        $impersonatedID = null;
        //El principal tiene que valer POR SÍ MISMO antes de suplantar: después `$user` es el suplantado y su marca de
        //revocación y su estado ya no se miran (P160 a). Si no vale, no hay sesión, por el mismo camino que una revocada.
        if ($user !== null && $user->type == UsersModel::TYPE_USER_ROOT) {
            $rootValidFrom = $user->sessionsValidFrom ?? null;
            $rootTokenCreated = BaseToken::getCreated($JWT);
            if (in_array($user->status, UsersModel::STATUSES_INACTIVE_EQUIVALENT)
                || (is_string($rootValidFrom) && trim($rootValidFrom) !== '' && !SessionToken::revocationAllows(is_int($rootTokenCreated) ? $rootTokenCreated : null, $rootValidFrom, $terminalSession))) {
                $isActiveSession = false;
            }
        }
        // El privilegio ROOT es el único autorizado a intercambiar su variable en memoria y operar del lado del servidor simulando ser otro usuario de menor rango.
        if ($isActiveSession && $user !== null && $user->type == UsersModel::TYPE_USER_ROOT) {
            set_config(ROOT_ORIGINAL_ID_CONFIG_NAME, $user->id);
            $impersonationCookie = getCookie(CONNECT_AS_ANOTHER_USER_ID_COOKIE_NAME);
            if ($impersonationCookie !== null) {
                $rootSessionID = $tokenSessionData->sid ?? null;
                //Atada a la sesión de root: sin `sid` (el terminal), en claro, con firma mala o de otra sesión, no vale.
                $impersonation = is_string($rootSessionID) ? Impersonation::read($impersonationCookie, $rootSessionID, (int) $user->id) : null;
                $impersonationEnded = null;
                if ($impersonation !== null && Impersonation::isExpired($impersonation['startedAt'])) {
                    $impersonationEnded = sprintf(__(UserSystemFeaturesLang::LANG_GROUP, 'caducó a los %d minutos.'), Impersonation::MINUTES);
                    LogsMapper::addLog(LogsMapper::MSG_IMPERSONATION_EXPIRED, [
                        'username' => (string) ($user->username ?? $user->id),
                        'target' => (string) (UsersModel::getBy($impersonation['targetID'], 'id')->username ?? $impersonation['targetID']),
                    ], 'id', (string) $impersonation['targetID'], UsersModel::TABLE);
                } elseif ($impersonation !== null) {
                    //Lo que el objetivo es se relee en cada petición: si dejó de ser elegible, root sigue siendo root.
                    $impersonationEnded = Impersonation::refusalReason($impersonation['targetID']);
                    //«Cerrar sesiones» del objetivo tras empezar corta también esta suplantación (P325 d).
                    if ($impersonationEnded === null && Impersonation::endedBySessionRevoke($impersonation['targetID'], $impersonation['startedAt'])) {
                        $impersonationEnded = __(UserSystemFeaturesLang::LANG_GROUP, 'se cerraron las sesiones de ese usuario.');
                    }
                    if ($impersonationEnded === null) {
                        $userJWTData->id = $impersonation['targetID'];
                        $validationUserObject->setUser($userJWTData);
                        $impersonatedUser = $validationUserObject->getUserFromDatabase();
                        if ($impersonatedUser !== null) {
                            $user = $impersonatedUser;
                            $impersonatedID = $impersonation['targetID'];
                        }
                    }
                }
                if ($impersonatedID === null) {
                    ImpersonationController::clearCookie();
                    if ($impersonationEnded !== null) {
                        ImpersonationController::setNotice($impersonationEnded);
                    }
                }
            }
            set_config(ROOT_ID_AS_CONNECT_CONFIG_NAME, $impersonatedID ?? $user->id);
        }

        if ($user !== null) {

            //REVOCACIÓN POR USUARIO (ADR 0026): un token vale si nació DESPUÉS de esta marca. Va aquí porque `$user`
            //ya está leído de la base, así que no cuesta consulta. Suplantando, el token es de root y su marca ya se miró
            //arriba (P160 a): la del suplantado no lo echa.
            $sessionsValidFrom = $user->sessionsValidFrom ?? null;
            if ($isActiveSession && $impersonatedID === null && is_string($sessionsValidFrom) && trim($sessionsValidFrom) !== '') {
                $tokenCreated = BaseToken::getCreated($JWT);
                //La regla vive en un solo sitio: sin una fecha entera, o si no nació DESPUÉS de las marcas, se niega.
                if (!SessionToken::revocationAllows(is_int($tokenCreated) ? $tokenCreated : null, $sessionsValidFrom, $terminalSession)) {
                    $isActiveSession = false;
                }
            }

            //LA FILA DE LA SESIÓN (ADR 0026, fases B y C): existe, es de este usuario, no está cerrada ni caducada. Por el
            //MISMO camino que una revocada, sin decir por qué; un token sin identificador no entra (P130 a).
            if ($isActiveSession && !UserSessions::tokenIsValid($tokenSessionData, $tokenUserID)) {
                $isActiveSession = false;
            }

            //Verificar status de la organización si aplica
            $organizationID = $user->organization;
            // Verifica que si un usuario pertenece a una organización, dicha entidad tenga al menos un estatus ACTIVO/PENDIENTE.
            //Con Organizaciones apagado ni se lee su tabla ni cierra la sesión (P384 a, H381).
            $organizationMapper = OrganizationsRoutes::enabled() && $organizationID !== null ? OrganizationMapper::objectToMapper(OrganizationMapper::getBy($organizationID, 'id')) : null;
            if (!OrganizationMapper::statusAllowsSession($organizationMapper)) {
                $isActiveSession = false;
            }

            //Verificar el status del usuario
            // Suspensión Forzosa: Si la base de datos marca `inactivo`, destrozamos forzosamente la sesión desestimando la firma JWT.
            if (in_array($user->status, UsersModel::STATUSES_INACTIVE_EQUIVALENT)) {
                $isActiveSession = false;
            }

            //PRIMERO todas las comprobaciones, DESPUÉS el usuario actual: fijarlo antes deja que una sesión revocada o
            //suspendida sea «el usuario» para toda ruta sin `require_login` (P78).
            if ($isActiveSession) {
                set_config('current_user', $user);
                //Con el módulo de organizaciones apagado, ser encargado no concede nada (P384 a).
                $userIsOrganizationAdministrator = OrganizationMapper::grantsAdministratorPermissions((int) $user->id, $organizationMapper);
                Roles::setCurrentRole($user->type); //Se establece el rol
            }

        } else {
            $isActiveSession = false;
        }
    }

    // --- 7bis. Modo mantenimiento ---
    // VA AQUÍ, después de resolver el usuario y antes del control de acceso: la excepción es por
    // ROL, y sin usuario resuelto no hay rol que mirar. Y va ANTES de §8 a propósito: saltar el
    // mantenimiento no salta el control de acceso, que sigue corriendo después para lo que pasa.
    // El rol solo cuenta con sesión VIVA: si la revocación o el estado del usuario la tumbaron,
    // `$isActiveSession` es false y aquí no hay excepción que aplicar.
    //Suplantando, cuenta root (solo root suplanta): si no, suplantar a un tipo detenido le deja en la 503 sin volver.
    $maintenanceRole = MaintenanceMode::roleThatCounts($user !== null ? (int) $user->type : null, $isActiveSession && $user !== null, Impersonation::isImpersonating());

    //La redirección al acceso con la página pedida: la usan §7bis y §8, que tienen que mandar al MISMO sitio.
    $redirectToLogin = function () use ($emptyResponse): ResponseRoute {
        set_flash_message('requested_uri', get_current_url());
        //La URL pedida viaja también en la redirección (P145): el aviso es de un solo uso y una recarga lo pierde.
        //UsersController::safeNextURL() la valida como del mismo sitio antes de usarla.
        $loginURL = \PiecesPHP\UserSystem\Controllers\UsersController::routeName('form-login');
        $loginURL .= (str_contains($loginURL, '?') ? '&' : '?') . 'next=' . rawurlencode(get_current_url());
        return $emptyResponse->withRedirect($loginURL);
    };

    if (MaintenanceMode::blocks($name_route, $maintenanceRole)) {

        $maintenanceResponse = (new ResponseRoute())->withStatus(503);
        $maintenanceResponse = $maintenanceResponse->withHeader('Retry-After', (string) MaintenanceMode::retryAfter());
        $maintenanceResponse = ($handleCors)($request, $maintenanceResponse);

        //El MISMO criterio que ya usa este archivo para no mandar HTML a quien pide datos (§8) y que
        //usa el manejador del 404: XHR o `Accept: application/json` reciben JSON, el terminal texto. Y las rutas que siempre
        //responden datos, que lo declaran: su cliente puede mandar otro `Accept`.
        $maintenanceWantsData = $request->isXhr() || mb_strtolower($request->getHeaderLine('Accept')) === 'application/json' || MaintenanceMode::answersData($name_route);

        //Sin sesión, la pantalla que pide login va al acceso como con el modo apagado (P299): si no, tras «Salir» hasta
        //root acaba en la 503 y tiene que escribir la dirección del acceso a mano. El acceso pasa siempre (ALWAYS_ALLOWED).
        $maintenanceRouteInfo = $name_route !== null ? get_route_info($name_route) : null;
        $maintenanceRequiresLogin = is_array($maintenanceRouteInfo) && !empty($maintenanceRouteInfo['require_login']);
        if (MaintenanceMode::sendsToLogin(true, $maintenanceRole, (bool) $control_access_login, $maintenanceRequiresLogin, $maintenanceWantsData, TerminalData::getInstance()->isTerminal() === true)) {
            return ($redirectToLogin)();
        }

        if ($maintenanceWantsData) {
            return $maintenanceResponse->withJson([
                'success' => false,
                'error' => 'MAINTENANCE_MODE',
                'message' => __('page503', 'Mantenimiento'),
            ]);
        }

        if (TerminalData::getInstance()->isTerminal()) {
            return $maintenanceResponse->write("El sitio está en mantenimiento \r\n");
        }

        //Al cuerpo, nunca con eco, igual que el 404 de config/containers.php: con eco, una página mayor que el búfer sale con 200.
        $maintenanceResponse->getBody()->write((new BaseController(false))->render(MaintenanceMode::VIEW, [], false));

        return $maintenanceResponse;
    }

    //Verifica si el control automático de acceso por login está activado

    // --- 8. Capa de Restricción de Acceso y Reglas de Login ---
    // Cierre de puertas al sistema si la petición requiere logueo y
    // el usuario no posee la sesión activa.
    if ($control_access_login) {

        $info_route = get_route_info($name_route); //Información de la ruta actual

        //Verifica si la ruta requiere estar logueado
        if ($info_route['require_login']) {

            //Acciones en caso de no estar logueado
            if (!$isActiveSession) {

                if ($name_route != 'users-form-login') {

                    if ($request->isXhr()) {

                        //Sin sesión no hay excepciones: una cabecera de la petición no puede autorizar nada.
                        $emptyResponse = $emptyResponse->withStatus(401)->withHeader('WWW-Authenticate', 'Bearer');
                        $emptyResponse = ($handleCors)($request, $emptyResponse);
                        return $emptyResponse->withJson([
                            'error' => 'RESTRICTED_AREA',
                            'message' => __('errors', 'RESTRICTED_AREA'),
                        ]);
                    } else {

                        if (!TerminalData::getInstance()->isTerminal()) {
                            return ($redirectToLogin)();
                        } else {
                            return $emptyResponse->write("Esta ruta necesita autenticación \r\n");
                        }
                    }
                }
            }
        }

        //Con sesión, el formulario de acceso vuelve a la página pedida (`next`, si es de este sitio) o adonde diga
        //login_redirect_route; nunca a la portada (P291 a, P399). El orden, en ProjectStart::loginTarget().
        if ($isActiveSession && $name_route == 'users-form-login') {
            $nextURL = \PiecesPHP\UserSystem\Controllers\UsersController::safeNextURL($request->getQueryParams()['next'] ?? null);
            return $emptyResponse->withRedirect(\PiecesPHP\Core\ProjectStart::afterLoginURL($nextURL));
        }

        //Control de permisos por roles
        // --- Inicia Pipeline de Autorización Dinámica de Roles (RBAC) ---
        $roles_control = get_config('roles');
        $active_roles_control = $roles_control['active'] ?? false;
        $current_role = $user !== null ?Roles::getCurrentRole() : null;
        $has_permissions = null;

        //Modificación de permisos del usuario en caso de tener una organización encargada

        // Expanden los permisos y roles temporales del usuario si es el
        // encargado administrador de la organización en curso.
        if ($userIsOrganizationAdministrator && $current_role !== null) {

            // Recuperamos rutas especiales reservadas para roles gerenciales (organización)
            $addPermissionsRoutes = OrganizationMapper::PERMISSIONS_ON_ADMINISTRATOR;

            // Extrae el mapa global de Roles en RAM y le inyecta permisos de administrador temporales
            // si el usuario es el encargado designado de dicha organización.
            $allRolesConfig = Roles::getRoles();

            foreach ($allRolesConfig as $roleConfigKey => $roleConfig) {
                if ($current_role['code'] == $roleConfig['code']) {
                    $roleConfig['allowed_routes'] = array_merge($roleConfig['allowed_routes'], $addPermissionsRoutes);
                    $allRolesConfig[$roleConfigKey] = $roleConfig;
                }
            }

            Roles::registerRoles($allRolesConfig, true);
        }

        //Pendiente o rechazado: entra, pero solo a lo suyo (P103/P104), con el módulo de aprobaciones encendido o
        //apagado; y el bloqueado que lo era al bloquearse (pendientes.md 392). El principal no se recorta, como en
        //SystemApprovalsMiddleware. Después de la inyección del encargado, para que también la recorte.
        if ($user !== null && $current_role !== null && (int) $user->type !== UsersModel::TYPE_USER_ROOT && UsersModel::isRestrictedToOwn((int) $user->id, (int) $user->status)) {
            $allRolesConfig = Roles::getRoles();
            foreach ($allRolesConfig as $roleConfigKey => $roleConfig) {
                if ($current_role['code'] == $roleConfig['code']) {
                    $roleConfig['allowed_routes'] = UsersModel::restrictRoutes($roleConfig['allowed_routes']);
                    $allRolesConfig[$roleConfigKey] = $roleConfig;
                }
            }
            Roles::registerRoles($allRolesConfig, true);
        }

        //Acciones en caso de estar el sistema de aprobaciones activo
        if (SystemApprovalsRoutes::enabled()) {
            $systemApprovalsReturnValue = SystemApprovalsMiddleware::handle($request, (new ResponseRouteFactory())->createResponse(), [], $handler);
            if ($systemApprovalsReturnValue instanceof ResponseRoute) {
                $systemApprovalsReturnValue = ($handleCors)($request, $systemApprovalsReturnValue);
                return $systemApprovalsReturnValue;
            }
        }

        //Verifica si está activada la comprobación automática de roles
        if ($current_role !== null && $active_roles_control === true) {

            // Cruza el Identificador de ruta solicitada (Ej: 'users-delete') vs el catálogo de permisos concedidos de su Rol respectivo.
            $has_permissions = Roles::hasPermissions($name_route, $current_role['name']);
        }

        //Acciones en caso de no tener permisos

        // Retorno Forzado de HTTP 403 (Permiso Denegado) si la comprobación
        // de privilegios del rol del usuario arroja negativo.
        //Falla CERRADA: con require_login, o hay sesión con permiso, o se niega. Sin sesión $has_permissions
        //se queda en null (:706-707), y un null no puede leerse como permiso concedido.
        if ($info_route['require_login'] && (!$isActiveSession || ($has_permissions !== null && !$has_permissions))) {
            return (function ($request) {
                return throw403($request, []);
            })($request);
        }
    }

    // --- 9. Representación Final de Menú ---
    // Importa el mapa del Menú principal del Sistema filtrado sobre
    // los roles procesados anteriormente para esta instancia de usuario.
    $silentModeRolesSetted = Roles::getSilentMode();
    Roles::setSilentMode(true);
    require_once basepath("app/config/menu.php");
    Roles::setSilentMode($silentModeRolesSetted);

    /**
     * @var ResponseRoute $response
     */
    $response = $handler->handle($request);
    $response = ($handleCors)($request, $response);
    return $response;
});

/**
 * --------------------------------------------------------------------------
 * Ajustes Locales del Sistema
 * --------------------------------------------------------------------------
 */
set_config('upload_dir', basepath('statics/uploads'));
set_config('upload_dir_url', baseurl('statics/uploads'));
set_config('slim_app', $app);

/**
 * --------------------------------------------------------------------------
 * Carga e Inclusión de las Rutas Globales de la App
 * --------------------------------------------------------------------------
 */
require_once basepath("app/config/routes.php");

/**
 * --------------------------------------------------------------------------
 * Inclusión de Configuraciones Adicionales / Finales
 * --------------------------------------------------------------------------
 */
require_once basepath("app/config/final-configurations.php");

//Aquí ya se registraron todas las carpetas protegidas: si cambiaron, sus enlaces directos se retiran.
ProtectFileMiddleware::retireDelegatedLinksOnChange();

/**
 * --------------------------------------------------------------------------
 * Adición de Manejadores Base y Detección de Errores (ErrorMiddleware)
 * --------------------------------------------------------------------------
 */
$app->addRoutingMiddleware();
$errorMiddleware = $app->addErrorMiddleware(is_local(), false, false);
set_config('errorMiddleware', $errorMiddleware);

$routeCollector = $app->getRouteCollector();
$routeCollector->setDefaultInvocationStrategy(new InvocationStrategy());

/**
 * --------------------------------------------------------------------------
 * Middleware Pre/Post de Inserción de Cabeceras Custom (Idioma esperado)
 * --------------------------------------------------------------------------
 */
$app->add(function (RequestRoute $request, RequestHandlerInterface $handler) use ($globalDI) {
    //Obtener el idioma deseado de las solicitudes
    // Inspecciona si el cliente demandó una respuesta en idioma estricto por Cabecera HTTP (Práctico para integraciones API/Móvil)
    $responseExpectedLang = $request->getHeaderLine('PCSPHP-Response-Expected-Language');
    if (!is_string($responseExpectedLang) || mb_strlen(trim($responseExpectedLang)) < 1) {
        $responseExpectedLang = null;
    }
    //Solo un idioma de la lista, o el de por omisión: el valor acaba en <html lang> y en la API.
    if (is_string($responseExpectedLang) && !in_array($responseExpectedLang, Config::get_allowed_langs(), true)) {
        $responseExpectedLang = Config::get_default_lang();
    }
    set_config('responseExpectedLang', $responseExpectedLang);
    //Definir el idioma basado en la solicitud
    if (is_string($responseExpectedLang) && mb_strlen($responseExpectedLang) > 1) {
        set_config('app_lang', $responseExpectedLang);
    }
    //Lo que PHP ponía al abrir la sesión (session_cache_limiter 'nocache'), que desde la 9.1.0 no se abre al leer un
    //flash. Con header() y ANTES del controlador: una página sale por echo y Slim ya no emite sus cabeceras.
    $noCacheHeaders = ['Cache-Control' => 'no-store, no-cache, must-revalidate', 'Pragma' => 'no-cache', 'Expires' => 'Thu, 19 Nov 1981 08:52:00 GMT'];
    if (!headers_sent()) {
        foreach ($noCacheHeaders as $name => $value) {
            header("{$name}: {$value}");
        }
    }
    //Continuar
    $response = $handler->handle($request);
    //La que fija su Cache-Control lo conserva (Slim reemplaza el de arriba al emitir) y no hereda Pragma ni Expires.
    if ($response->hasHeader('Cache-Control') && !headers_sent()) {
        foreach (['Pragma', 'Expires'] as $name) {
            if (!$response->hasHeader($name)) {
                header_remove($name);
            }
        }
    }
    if (API_MODULE) {
        if ($globalDI instanceof DependenciesInjector) {
            $response = $globalDI->get('cors')($request, $response);
        }
    }
    return $response;
});

/**
 * --------------------------------------------------------------------------
 * Construcción Árbol de Rutas y Despacho de Evento (InitRoutes)
 * --------------------------------------------------------------------------
 */
RouteGroup::initRoutes(false);

/**
 * --------------------------------------------------------------------------
 * Sobrescritura de Configuraciones desde la Base de Datos
 * --------------------------------------------------------------------------
 * Carga y aplica los ajustes de sistema guardados en tiempo real
 * y configura el módulo de correos y título principal.
 */
//Siempre: el interruptor solo oculta las pantallas (P429).
//Configuraciones de la aplicación tomadas desde la base de datos
$configurations = SettingsModel::getConfigurations();

//ADR 0081: las órdenes que la terminal despacha sin usuario no sellan lo de antes; la misma regla que su gancho, más abajo.
$sealLegacy = PHP_SAPI !== 'cli' || \Terminal\SessionlessDatabaseTasks::sealsSecretsOnBoot(PHP_SAPI, TerminalData::getInstance()->isTerminal() === true, $actionName ?? '', get_route_info(TerminalController::routeID($actionName ?? '')));

//Solo lo declarado (ADR 0055, segunda versión); $configurations sigue entero para el aviso de lo no declarado.
ConfigOptions::applyDeclared($configurations, $sealLegacy);

//Configuración de correo
(function ($config) {
    if (!is_scalar($config)) {
        set_config('mail', (new MailConfig)->toArray());
    }
})(get_config('mail'));

//Configuración del título
if (mb_strlen(get_title()) == 0) {
    set_title(SettingsModel::getConfigValue('title_app'));
}

set_config('AppRoutesInit', true);
/**
 * @category GlobalMethodDispatch
 */
BaseEventDispatcher::defaultDispatch(BaseEventDispatcher::EVENT_INIT_ROUTES_NAME, null);

/**
 * --------------------------------------------------------------------------
 * Parche y Simulador de Peticiones para Terminal (CLI)
 * --------------------------------------------------------------------------
 * En caso de detectar entorno consola, permite resolver peticiones Web
 * mogueando variables nativas ($_SERVER, HTTP headers, URI)
 */
if (TerminalData::getInstance()->isTerminal()) {

    $terminalDataInstance = TerminalData::getInstance();

    //Suites y tareas que no cargaron: se saltaron para no tumbar la CLI, y se avisa por STDERR
    //para no romper a quien lee la salida estándar. El código de salida del comando no cambia.
    foreach (LoadFailures::all() as $loadFailure) {
        fwrite(STDERR, "AVISO: no se cargó {$loadFailure['file']}: {$loadFailure['class']}: {$loadFailure['message']}\n");
    }

    $routeName = TerminalController::routeID($terminalDataInstance->route());
    $routeInformation = get_route_info($routeName);

    //P358, ADR 0079: estas tres arrancan sin leer al usuario, que contra una base vieja cae; el exit, porque db-backup vuelve con true.
    $sessionlessTask = \Terminal\SessionlessDatabaseTasks::taskFor(PHP_SAPI, $terminalDataInstance->isTerminal() === true, $actionName ?? '', $routeInformation);
    if ($sessionlessTask !== null) {
        GenericHandler::setRouteName($routeName);
        $sessionlessTask::main(null, null, []);
        exit(0);
    }

    $_SERVER['REQUEST_URI'] = '';

    //Por sistema de rutas
    if ($routeInformation !== null) {

        $routeURLSegment = str_replace([
            'http://',
            'https://',
            'localhost',
        ], '', get_route($routeName));

        $container = $app->getDI();

        $basicServerVariables = $terminalDataInstance->basicServerVariables();

        $basicServerVariables['REQUEST_URI'] = $routeURLSegment;

        foreach ($basicServerVariables as $key => $value) {
            $_SERVER[$key] = $value;
        }

        $container->add('environment', \PiecesPHP\Core\Routing\Slim3Compatibility\Http\Environment::mock($basicServerVariables));
    } else {
        //Por otras acciones desacopladas del sistema de rutas
        //CONTRATO: bin/check-routes depende de que esta rama vuelva antes de $app->run(); así lee las
        //rutas sin despachar. Si deja de volver, el comprobador sale 2 en vez de aprobar.
        //$actionName lo fija app/core/bootstrap.php en la terminal; si faltara, es una acción vacía y no reconocida.
        $actionName = $actionName ?? '';
        if ($actionName === '_list-actions') {
            //Utilidad para autocompletado en CLI
            $cliActionsNames = [];

            //Se añaden tareas de CliActions
            $cliActionsNames = [ ...$cliActionsNames, ...CliActions::listActionNames()];
            //Tareas del sistema de rutas
            $routeSystemTerminalTasks = get_config('terminalTaskAvailablesVerbose');
            $routeSystemTerminalTasks = is_array($routeSystemTerminalTasks) ? $routeSystemTerminalTasks : [];
            $routeSystemTerminalTasks = array_map(function ($e) {
                return $e['name'];
            }, $routeSystemTerminalTasks);
            $cliActionsNames = [ ...$cliActionsNames, ...$routeSystemTerminalTasks];
            //Ordenar alfabéticamente
            sort($cliActionsNames);
            foreach ($cliActionsNames as $name) {
                echo "{$name}\n";
            }
            return;
        }
        $cliActionExists = CliActions::exists($actionName);
        $cliActions = CliActions::getActions();
        if ($cliActionExists || count($cliActions) > 0) {
            if ($cliActionExists) {
                //Una suite lanzada sola abre su corrida y poda lo que escribió en el registro de errores; dentro de gates,
                //la corrida es la de gates y la poda le toca a él (ADR 0063).
                $cliAction = CliActions::get($actionName);
                $isSuite = $cliAction !== null && str_contains(str_replace('\\', '/', $cliAction->definedIn()), '/' . GatesTask::SUITES_DIRECTORY . '/');
                //Una suite escribe en la base de esta instalación: suelta, la misma guarda que gates, sin interruptor.
                if ($isSuite) {
                    $environment = GatesTask::localOnly();
                    if (!$environment['ok']) {
                        echoTerminal($environment['line']);
                        exit(2);
                    }
                }
                $testRun = $isSuite ? GenericHandler::startTestRun() : null;
                try {
                    $cliActionResult = CliActions::run($actionName, TerminalData::instance()->arguments());
                } finally {
                    if ($testRun !== null && $testRun['created']) {
                        $pruned = GenericHandler::pruneTestRun($testRun['run']);
                        echoTerminal('errores de prueba podados: ' . $pruned['entries'] . ' (trazas ' . $pruned['traces'] . ', contadores de suaves '
                            . $pruned['soft'] . '; líneas del plano ' . $pruned['plain'] . ', bloques del único ' . $pruned['unique'] . ')'
                            . ($pruned['error'] !== null ? " ({$pruned['error']})" : ''));
                    }
                }
                //Un rojo sale con 1 porque quien encadena `bin/cli <suite> && …` no lee el balance.
                if (is_array($cliActionResult) && array_key_exists('success', $cliActionResult) && $cliActionResult['success'] === false) {
                    exit(1);
                }
            } else {
                //Quien escucha el evento decide qué hacer con lo desconocido, antes de la lista: si no, nunca se alcanzaría.
                if (BaseEventDispatcher::hasDefaultListeners(BaseEventDispatcher::EVENT_CLI_ROUTE_NOT_FOUND_NAME)) {
                    BaseEventDispatcher::defaultDispatch(BaseEventDispatcher::EVENT_CLI_ROUTE_NOT_FOUND_NAME, $actionName);
                    return;
                }
                echoTerminal("Acción no reconocida: {$actionName}", true, "\r\n", '33');
                foreach ($cliActions as $action) {
                    $name = $action->getName();
                    $description = $action->getDescription();
                    echoTerminal(" - {$name}\r\n\t{$description}", true, "\r\n\r\n", '32');
                }
                exit(1);
            }
            return;
        } elseif (BaseEventDispatcher::hasDefaultListeners(BaseEventDispatcher::EVENT_CLI_ROUTE_NOT_FOUND_NAME)) {
            //Por eventos desacoplados del sistema de rutas
            BaseEventDispatcher::defaultDispatch(BaseEventDispatcher::EVENT_CLI_ROUTE_NOT_FOUND_NAME, $actionName);
            return;
        } else {
            echoTerminal("No coincide ninguna ruta y no hay órdenes disponibles", true, "\r\n", '33');
            exit(1);
        }
    }
}

/**
 * --------------------------------------------------------------------------
 * Rutinas Personalizadas de Exceptions / HTTP Status Callbacks
 * --------------------------------------------------------------------------
 * Manejo decorativo de pantallas 404 (No Encontrado), 403 (Acceso Denegado),
 * 405 (Método no permitido) o en caso general un 500 (Internal Server Error).
 */
$handle404 = function (RequestRoute $request, Throwable $exception, bool $displayErrorDetails) {
    if ($exception instanceof HttpNotFoundException) {
        return get_router()->getDI()->get('notFoundHandler')($exception);
    }
};
$handle403 = function (RequestRoute $request, Throwable $exception, bool $displayErrorDetails) {
    if ($exception instanceof HttpForbiddenException) {
        return get_router()->getDI()->get('forbiddenHandler')($exception);
    }
};
$customGlobalExceptionHandler = function (RequestRoute $request, Throwable $exception, bool $displayErrorDetails) {
    $originalException = $exception;
    if ($originalException instanceof HttpNotFoundException || $originalException instanceof NotFoundException) {
        return get_router()->getDI()->get('notFoundHandler')($originalException);
    } elseif ($originalException instanceof HttpMethodNotAllowedException) {
        $exception = new NotFoundException($request, new ResponseRoute(StatusCode::HTTP_NOT_FOUND));
        return get_router()->getDI()->get('notFoundHandler')($exception, [
            'requestMethod' => $request->getMethod(),
            'allowedMethods' => $originalException->getAllowedMethods(),
        ]);
    } elseif ($originalException instanceof HttpForbiddenException) {
        return get_router()->getDI()->get('forbiddenHandler')($originalException);
    } elseif ($originalException instanceof MissingRequiredParameterException) {
        //UN PARÁMETRO OBLIGATORIO QUE FALTA ES ERROR DEL CLIENTE, no del servidor. Aquí, que es
        //donde el framework ya separa 404, 405 y 403 del 500, y no con un try/catch en cada una
        //de las 27 controladoras: eso sería esparcir el arreglo, no hacerlo. Ver T151.
        $response = new ResponseRoute(StatusCode::HTTP_BAD_REQUEST);
        return $response->withJson([
            'success' => false,
            'error' => 'MISSING_REQUIRED_PARAMETER',
            //El mensaje ya lo construye `Parameters::validate()`, traducido y con los nombres.
            'message' => $originalException->getMessage(),
        ]);
    } elseif ($originalException instanceof InvalidParameterValueException) {
        //UN VALOR QUE NO PASA LA VALIDACIÓN TAMBIÉN ES DEL CLIENTE. `ParsedValueException` NO
        //entra aquí y se queda en 500 a propósito: salta cuando el `parse()` del módulo devuelve
        //algo que su propio `validate()` rechaza, y las dos son código del servidor. Ver T152.
        $response = new ResponseRoute(StatusCode::HTTP_BAD_REQUEST);
        return $response->withJson([
            'success' => false,
            'error' => 'INVALID_PARAMETER_VALUE',
            'message' => $originalException->getMessage(),
        ]);
    } else {
        $errorContext = 'RouterSetErrorHandler';
        $contextsAvailables = [
            [
                'messageRegexp' => "/^.*must be of type Psr\\\\Http\\\\Message\\\\ResponseInterface.*$/",
                'errorContext' => 'MissingResponseInController',
            ],
        ];
        try {
            foreach ($contextsAvailables as $context) {
                if (preg_match($context['messageRegexp'], $originalException->getMessage())) {
                    $errorContext = $context['errorContext'];
                    break;
                }
            }
        } catch (\Throwable) {}

        global_custom_exception_handler($originalException, $errorContext);
        $response = new ResponseRoute();
        return $response->withStatus(500);
    }
};
$errorMiddleware->setErrorHandler(HttpNotFoundException::class, $handle404);
$errorMiddleware->setErrorHandler(HttpForbiddenException::class, $handle403);
$errorMiddleware->setErrorHandler(NotFoundException::class, $handle404);
$errorMiddleware->setErrorHandler([
    \ErrorException::class,
    \Error::class,
    \Exception::class,
    \TypeError::class,
    \Throwable::class,
    \BadFunctionCallException::class,
    \BadMethodCallException::class,
    \DomainException::class,
    \InvalidArgumentException::class,
    \LengthException::class,
    \LogicException::class,
    \OutOfBoundsException::class,
    \OutOfRangeException::class,
    \OverflowException::class,
    \RangeException::class,
    \RuntimeException::class,
    \UnderflowException::class,
    \UnexpectedValueException::class,
], $customGlobalExceptionHandler, true);

//Aquí y no al cargarlas: hasta registrar las rutas no ha declarado nadie. Lo no declarado ya no se aplica (applyDeclared);
//aquí solo se avisa, una vez por nombre.
if (isset($configurations) && is_array($configurations)) {
    ConfigOptions::warnUndeclared(array_keys($configurations));
}

/**
 * --------------------------------------------------------------------------
 * INICIALIZACIÓN MÁQUINA DE APP
 * --------------------------------------------------------------------------
 * Dispara finalmente el proceso de vida de la aplicación basándose en
 * los Globales del Servidor Web (Apache/Nginx)
 */
$app->run(RequestRouteFactory::createFromGlobals());
