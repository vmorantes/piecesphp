<?php

/**
 * boostrap.php - Inicio de la aplicación
 *
 * @package     PiecesPHP\Core
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 */

use PiecesPHP\Cli;
use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\BaseHashEncryption;
use PiecesPHP\Core\BaseToken;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\CustomErrorsHandlers\PhpErrorHandler;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\RequestRouteFactory;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\TerminalData;

//Constantes críticas (primer archivo que se carga)
require_once __DIR__ . "/../config/critical-definitions.php";

//Preparación para solicitudes desde la terminal
require_once __DIR__ . "/psr4/PiecesPHP/Cli.php"; //Incluye la clase Cli
//El Host lo manda el cliente: el entorno sale de environment.php o de --local (P58). Se carga a mano: aún no hay autoloads.
require_once __DIR__ . "/psr4/PiecesPHP/Core/AppEnvironment.php";
require_once __DIR__ . "/psr4/PiecesPHP/Core/TerminalUser.php";
$cliHandler = new Cli($argv ?? [], [
    'addLines' => false,
    'skipArgs' => 2, //El nombre del script y el comando cli
]);
/**
 * @var array{
 *  isTerminal:bool,
 *  arguments:array<string,mixed>,
 *  route:string,
 *  local:bool,
 *  cli:Cli,
 * }
 */
$_SERVER['PCSPHP_TERMINAL_DATA'] = [
    'isTerminal' => defined('STDIN'),
    'arguments' => [],
    'route' => '',
    //Fuera de `index.php cli` (un guion con el Host fijado) decide environment.php, como en la web; ausente, no (P493).
    'local' => \PiecesPHP\Core\AppEnvironment::get() === \PiecesPHP\Core\AppEnvironment::LOCAL,
    'cli' => $cliHandler,
];
if (!isset($_SERVER['HTTP_HOST'])) {

    $fileEntry = basename($_SERVER['PHP_SELF']);

    if ($fileEntry == 'index.php') {

        $startScriptOK = $cliHandler->scriptName == $fileEntry;
        $commandIsCli = $cliHandler->getCommand() == 'cli';
        $isLocalMode = $cliHandler->getArgumentValue('--local') ?? false;
        $asRoot = in_array($cliHandler->getArgumentValue(\PiecesPHP\Core\TerminalUser::OPTION), [true, 'yes'], true);
        $isValidCli = $startScriptOK && $commandIsCli;

        if ($isValidCli) {
            $cliHandler->removeArgument('--local'); //Eliminar el argumento --local para limpiar el array de argumentos
            $cliHandler->removeArgument(\PiecesPHP\Core\TerminalUser::OPTION);
            $firstArgument = $cliHandler->getArgumentByPosition(0); //Obtener el primer argumento para usarlo como comando
            if ($firstArgument !== null) {
                //Eliminar el primer argumento para limpiar el array de argumentos y usarlo como comando
                $cliHandler->removeArgument($firstArgument['name']);
                $cliHandler->setCommand($firstArgument['name']);
            } else {
                $isValidCli = false; //No se especificó ningún comando
            }
        }

        if ($isValidCli) {

            //Antes del manejador de errores y de cualquier escritura: como root, lo creado no lo podría leer el sitio.
            \PiecesPHP\Core\TerminalUser::applyAtBoot(dirname(__DIR__, 2), $asRoot);

            $terminalData = $_SERVER['PCSPHP_TERMINAL_DATA'];
            $terminalData['local'] = $isLocalMode;
            $actionName = $cliHandler->getCommand();

            foreach ($cliHandler->getArguments() as $argument) {
                $terminalData['arguments'][$argument['name']] = $argument['value'];
            }

            $terminalData['route'] = $actionName;
            $_SERVER['HTTP_HOST'] = 'localhost';
            $_SERVER['REQUEST_URI'] = '';
            $_SERVER['SCRIPT_NAME'] = '';
            $_SERVER['PCSPHP_TERMINAL_DATA'] = $terminalData;

        } else {
            Cli::systemOutFormatted('No se ha especificado ninguna acción.', [
                'color' => 'red',
                'newLine' => true,
            ]);
            exit;
        }
    }
}

//Manejo de errores
error_reporting(E_ALL);
//Lo mismo que dirá is_local(): en la terminal, el 'local' ya resuelto arriba; en la web, el entorno.
$isLocalBootstrap = \PiecesPHP\Core\AppEnvironment::isLocalAtBoot((bool) $_SERVER['PCSPHP_TERMINAL_DATA']['isTerminal'], (bool) $_SERVER['PCSPHP_TERMINAL_DATA']['local']);
ini_set('display_errors', $isLocalBootstrap);
//El cuerpo vive en PhpErrorHandler para que las pruebas lo ejerzan fuera de local sin tocar la instalación. Se carga a
//mano: el manejador se registra antes que los autoloads y un aviso en medio no encontraría la clase.
require_once __DIR__ . "/psr4/PiecesPHP/Core/Logs/LogFile.php";
require_once __DIR__ . "/psr4/PiecesPHP/Core/CustomErrorsHandlers/ErrorSeverity.php";
require_once __DIR__ . "/psr4/PiecesPHP/Core/CustomErrorsHandlers/GenericHandler.php";
require_once __DIR__ . "/psr4/PiecesPHP/Core/CustomErrorsHandlers/PhpErrorHandler.php";
set_error_handler(function ($int_error_type, $string_error_message, $string_error_file, $int_error_line) use ($isLocalBootstrap) {
    return PhpErrorHandler::handle($int_error_type, $string_error_message, $string_error_file, $int_error_line, (bool) $isLocalBootstrap);
});
/**
 * @param \Exception|\Throwable $exception
 * @param string $context Información sobre el lugar de donde fue manejado
 */
function global_custom_exception_handler($exception, string $context = 'set_exception_handler')
{
    $request = RequestRouteFactory::createFromGlobals();
    $stopAndShowError = function (\Exception $exception, RequestRoute $request) use ($context) {
        // Limpiar todos los buffers de salida previos
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $customErrorHandler = new CustomSlimErrorHandler($exception, $context);
        $responseBody = $customErrorHandler->getResponse($request);
        $content = $responseBody->getLastWriteBodyData();
        $contentType = $responseBody->getHeaderLine('Content-Type');
        if ($contentType === 'application/json') {
            header('Content-Type: ' . $contentType);
            http_response_code(500);
        } else {
            header('Content-Type: text/html');
            http_response_code(500);
        }

        //CORS para API
        if (defined('API_MODULE') && API_MODULE) {
            //La misma decisión que el contenedor `cors`: una respuesta de error no puede dar lo que la normal no da.
            $origin = isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
            header('Access-Control-Allow-Origin: ' . ($origin !== '' ? $origin : '*'));
            $declared = function_exists('get_config') ? get_config('cors_credentials_origins') : [];
            $ownURL = function_exists('get_config') ? get_config('base_url') : '';
            if (function_exists('cors_origin_allows_credentials') && cors_origin_allows_credentials($origin, is_array($declared) ? $declared : [], url_origin(is_string($ownURL) ? $ownURL : ''))) {
                header('Access-Control-Allow-Credentials: true');
            }
            header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS, TRACE, CONNECT');
            header('Access-Control-Allow-Headers: Content-Type, Authorization, isWebApp, isExternalLogin, ' . \PiecesPHP\Core\SessionToken::tokenName() . ', ' . \PiecesPHP\Core\SessionToken::headerName());
            header('Vary: Origin');
        }
        //No vuelvas a die($string): sale con código 0 y toda puerta de bin/cli daría por buena una muerte.
        echo $content;
        exit(PHP_SAPI === 'cli' ? 1 : 0);
    };

    //Manejo de errores lanzados por throw
    if ($exception instanceof \Error) {
        $errorClass = $exception::class;
        $exception = new \ErrorException("({$errorClass}) " . $exception->getMessage(), $exception->getCode(), E_WARNING, $exception->getFile(), $exception->getLine(), $exception->getPrevious());
    }

    //Manejos de excepciones
    if (
        $exception instanceof \ErrorException ||
        $exception instanceof \Exception ||
        $exception instanceof \ClosedGeneratorException
    ) {
        ($stopAndShowError)($exception, $request);
    }

}

$directories = [
    'tools_vendor_autoload' => __DIR__ . "/../../../bin/tools/vendor/autoload.php",
    'vendor_autoload' => __DIR__ . "/../../vendor/autoload.php",
    'autoload' => __DIR__ . "/autoload.php",
    'utilities' => __DIR__ . "/Utilities.php",
    'config' => __DIR__ . "/../config/config.php",
    'database' => __DIR__ . "/../config/database.php",
    'cookies' => __DIR__ . "/../config/cookies.php",
    'roles' => __DIR__ . "/../config/roles.php",
    'config_class' => __DIR__ . "/Config.php",
    'app_helpers' => __DIR__ . "/AppHelpers.php",
    'config_lang' => __DIR__ . "/../config/lang.php",
    'custom_functions' => __DIR__ . "/../config/functions.php",
    'custom_constants' => __DIR__ . "/../config/constants.php",
    'module_constants_defaults' => __DIR__ . "/module-constants-defaults.php",
    'custom_autoloads' => __DIR__ . "/../config/autoloads.php",
    'custom_autoloads_config' => __DIR__ . "/custom-autoloads-config.php",
];

if (@file_exists($directories['tools_vendor_autoload'])) {
    @require_once $directories['tools_vendor_autoload'];
}
require_once $directories['vendor_autoload'];
require_once $directories['autoload'];

//Se registra el manejador de excepciones global luego de que se hayan registrado los autoloads
set_exception_handler('global_custom_exception_handler');

if (!defined('BASEPATH')) {
    /**
     * La ruta base de toda la aplicación
     */
    define('BASEPATH', realpath(__DIR__ . '/../../'));
}
if (!defined('APP_VERSION')) {
    /**
     * Versión de la aplicación
     */
    define('APP_VERSION', 'v10.86.2');
    /**
     * Fecha de la versión de la aplicación
     */
    define('APP_VERSION_DATE', (new \DateTime('2026-12-24'))->format('Y-m-d'));
}

require $directories['utilities'];

//EL ENTORNO, ANTES QUE NADA QUE LO USE: database.php elige las credenciales con is_local() (P58).
\PiecesPHP\Core\AppEnvironment::load();

require $directories['config'];
$config['environment'] = app_environment();
//Un config.php sin la bandera infiere el www (P415): se fija aquí porque luego get_config() no distingue «falta» de false.
$config['allowed_hosts_infer_www'] = filter_var($config['allowed_hosts_infer_www'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
//Aquí, antes de que nada construya una URL o una cookie con el Host: fuera de la lista, 400 sin cuerpo.
if (!$cliHandler->isCliPlatform && !\PiecesPHP\Core\AllowedHosts::allows(is_string($_SERVER['HTTP_HOST'] ?? null) ? $_SERVER['HTTP_HOST'] : '', is_array($config['allowed_hosts'] ?? null) ? $config['allowed_hosts'] : [], $config['allowed_hosts_infer_www'])) {
    http_response_code(400);
    exit;
}
require $directories['config_class'];
require $directories['database'];
require $directories['cookies'];
require $directories['roles'];

if (!isset($config) || !is_array($config)) {
    $config_pcs_php = [];
} else {
    $config_pcs_php = $config;
}
//Un config.php de antes no trae las claves del arranque (P399): reciben las de fábrica.
$config_pcs_php = \PiecesPHP\Core\ProjectStart::withDefaults($config_pcs_php);

if (is_array($config_pcs_php)) {
    foreach ($config_pcs_php as $name => $value) {
        Config::set_config($name, $value);
    }
}

require $directories['app_helpers'];
require $directories['config_lang'];

Config::init();

if (file_exists($directories['custom_functions'])) {
    require $directories['custom_functions'];
}

if (file_exists($directories['custom_constants'])) {
    require $directories['custom_constants'];
}
require $directories['module_constants_defaults'];

if (file_exists($directories['custom_autoloads'])) {

    require $directories['custom_autoloads_config'];

}

//El último cargador: un nombre de clase de la 7.1 solo se resuelve con su alias si nadie más lo resolvió (hasta la 11.0.0).
\PiecesPHP\Core\LegacyClassAliases::register();

if (get_config('statics_path') !== false && is_string(get_config('statics_path'))) {
    ServerStatics::setStaticPath(get_config('statics_path'));
}

//Configurar seguridad de tokens con la app_key general
BaseToken::setSecretKey(Config::app_key());

//Configurar seguridad de encriptación con la app_key general
BaseHashEncryption::setSecretKey(Config::app_key());

//Con la app_key de relleno se arranca igual y lo avisa Avisos del sistema (app-key-placeholder), no el registro de errores.
//Si este arranque generó la clave (ADR 0061 §9), deja la marca del aviso app-key-generated.
Config::announce_generated_app_key();

//La web dice quién es y qué clave usa: lo compara bin/cli app-key-status (ADR 0104 §5).
Config::note_web_process();

//Configurar directorio de vistas por defecto
BaseController::setViewDir(Config::app_path() . "/app/view/");

set_config('terminalData', TerminalData::getInstance()->setData($_SERVER['PCSPHP_TERMINAL_DATA']));
