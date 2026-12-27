<?php

/**
 * McpRouteDispatcher.php
 */

namespace PiecesPHP\Core\Mcp;

use EventsLog\LogsRoutes;
use EventsLog\Mappers\LogsMapper;
use FastRoute\RouteParser\Std;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\RouteGroupAdapter;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\UserDataPackage;
use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

/**
 * McpRouteDispatcher - La puerta del MCP a las acciones (ADR 0097, Decisión 4): ejecuta la ruta POST de una herramienta
 * declarada con McpTool::forRoute(), como si la persona pulsara «Guardar» en el panel. En la capa del panel llega YA
 * CONFIRMADA por la persona en su tarjeta; en la externa (LAYER_EXTERNAL) no hay tarjeta: la herramienta estaba en la
 * lista de la clave, que es el alcance expreso de escritura que dio su dueño (P469), y el dueño es el usuario actual.
 *
 * `getNamedRoute()->prepare()->run()` ejecuta la ruta con su middleware de grupo y de ruta y NADA del global de
 * src/index.php (M1): lo que ese global decide lo repite aquí, en este orden, y cualquier duda niega:
 * 1. el usuario de la herramienta es el de la sesión (getLoggedFrameworkUser(), el mismo id);
 * 2. la ruta existe, es POST, pide sesión y es la del permiso de la herramienta;
 * 3. Roles::hasPermissions(ruta, tipo del usuario), con el registro de roles que el global ya ajustó en esta petición
 *    (encargado de organización, aprobaciones, recorte por estado); siempre, aunque el control de roles esté apagado;
 * 4. el mantenimiento para la ruta destino, con el rol que cuenta (suplantando, root: MaintenanceMode::roleThatCounts()).
 * La ruta no puede estar vetada (VETOED_ROUTES, VETOED_SEGMENT_PATTERN): lo de la seguridad no se hace por una puerta.
 *
 * Los archivos (ADR 0097 §5) solo en los campos que la puerta declara, cada uno con su extensión y su tamaño, y solo si
 * son subidas reales de la persona (is_uploaded_file()): todo se comprueba antes de ejecutar, y llega a la acción en $_FILES.
 * En la capa externa, solo por la subida que completa un ticket (ExternalServer::completeWithFiles(), ADR 0102).
 *
 * Después arma la petición: el atributo `route`, el cuerpo en withParsedBody(), en $_POST y en $_REQUEST (M2: `_allowedRoute`
 * lee el `id` de $_POST y concede con $_POST vacío) como lo manda un formulario, todo en texto (formBody()), $_GET y $_FILES
 * vacíos, y el nombre de la ruta en curso. Cada marcador del patrón ({id:\d+}) sale del cuerpo y tiene que cumplir su
 * expresión, o no se ejecuta. Las cuatro globales, el nombre de la ruta y el modo silencioso de Roles se restauran en el
 * finally, también si la acción lanza. Un 403 (lanzado o devuelto) es un rechazo, igual que los de arriba;
 * `success=false` es un fallo con el mensaje de la acción, nunca «Hecho». Una respuesta sin el JSON de ResultOperations
 * (redirección, HTML, cuerpo vacío, el 500 del manejador de errores) o una excepción ya dentro de la acción es
 * STATUS_UNKNOWN: pudo hacerse, y «falló» invitaría a repetirlo. La salida suelta se descarta y se anota.
 *
 * Cada ejecución, rechazada o no, queda en el registro de eventos: quién, capa (en la externa, con el número de la
 * clave), herramienta, ruta, los argumentos de la lista blanca del esquema (nunca los sensibles) y el resultado.
 *
 * @package     PiecesPHP\Core\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class McpRouteDispatcher
{
    /**
     * La capa del asistente y del servidor del panel (admin/mcp/).
     */
    const LAYER_PANEL = 'panel';
    /**
     * La entrada de los programas externos (`POST mcp/`), con una clave de API: sin tarjeta de confirmación.
     */
    const LAYER_EXTERNAL = 'external';
    const LAYERS = [self::LAYER_PANEL, self::LAYER_EXTERNAL];

    /**
     * Se ejecutó y la acción dijo que sí.
     */
    const STATUS_DONE = 'done';
    /**
     * Se ejecutó y la acción dijo que no (success=false).
     */
    const STATUS_FAILED = 'failed';
    /**
     * La acción corrió y no se sabe si hizo algo: no devolvió su JSON de ResultOperations o lanzó dentro. No se repite a
     * ciegas.
     */
    const STATUS_UNKNOWN = 'unknown';
    /**
     * No se ejecutó, o la acción respondió 403: sin sesión, sin permiso, en mantenimiento, ruta que no vale.
     */
    const STATUS_REJECTED = 'rejected';
    /**
     * Lanzó algo inesperado: queda en el registro de errores.
     */
    const STATUS_ERROR = 'error';

    const LOG_DONE = 'MCP_ROUTE_DOOR_DONE';
    const LOG_FAILED = 'MCP_ROUTE_DOOR_FAILED';
    const LOG_REJECTED = 'MCP_ROUTE_DOOR_REJECTED';
    const LOG_UNKNOWN = 'MCP_ROUTE_DOOR_UNKNOWN';

    const LOG_ARGUMENT_VALUE_CHARS = 200;
    const LOG_ARGUMENTS_TOTAL_CHARS = 2000;
    const LOG_RESULT_CHARS = 300;

    /**
     * La tabla de las claves de la capa externa, para que cada escritura quede referida a su clave en el registro de
     * eventos; la fija el módulo que da las claves (useApiKeyReference()), así que el núcleo no la nombra.
     *
     * @var string|null
     */
    private static $apiKeyReferenceSource = null;

    /**
     * La clave de la escritura externa en curso (solo dentro de run()).
     *
     * @var int|null
     */
    private static $currentApiKeyId = null;

    /**
     * Las rutas que no son puerta aunque sean POST con sesión, por familia: un nombre exacto, o un prefijo con «*» al final.
     * Medido sobre files/dev/route-inventory.json (las 92 POST con require_login): veta 39 y admite 53.
     */
    const VETOED_ROUTES = [
        //Suplantar: la puerta actuaría como otra persona.
        'impersonation' => ['user-impersonation-*'],
        //Tokens: revelarlos, invalidarlos o quitar el segundo factor de alguien.
        'tokens' => ['user-tokens-*'],
        //Sesiones: cerrarlas, extenderlas o revocarlas, propias o ajenas.
        'sessions' => ['user-sessions-*', 'my-space-admin-revoke-my-sessions', 'users-revoke-sessions-request'],
        //TOTP y segundo factor.
        'two-factor' => ['user-system-features-*'],
        //Cuentas, contraseñas de otros y quién administra: crear, editar, borrar o importar usuarios, cambiar el encargado,
        //crear o editar una organización (su encargado y su estado).
        'accounts' => ['users-register-request', 'users-edit-request', 'users-delete-account-request', 'data-transfer-import-users-action', 'my-organization-profile-admin-actions-change-administrator', 'organizations-admin-actions-add', 'organizations-admin-actions-edit'],
        //Aprobar contenido: lo decide una persona en su pantalla, no una puerta.
        'approvals' => ['system-approval-admin-actions-approval'],
        //Integraciones: claves de API, credenciales de correo y los scripts del sitio.
        'integrations' => ['configurations-integrations-*'],
        //Correo a un destino que elige quien escribe: la prueba de «Catálogo de correos» manda a la dirección que se le dé.
        'outgoing-mail' => ['mail-catalog-send-test'],
        //Archivos y código que sirve el sitio (robots.txt, security.txt…).
        'site-code' => ['configurations-appearance-site-files-save'],
        //Sistema y seguridad: respaldos, caché, mantenimiento, alertas, y abrir o cerrar la exportación de datos.
        'system' => ['configurations-system-*', 'system-status-*', 'data-transfer-toggle'],
        //El propio MCP y el asistente: una puerta no se llama a sí misma.
        'mcp' => ['mcp-*'],
    ];

    /**
     * Lo mismo por segmento, para las rutas que un módulo añada después: un segmento del nombre o del patrón de la ruta.
     */
    const VETOED_SEGMENT_PATTERN = '/(?:^|[-\/_.])(?:impersonat[a-z]*|tokens?|sessions?|totp|otp|two-factor|2fa|mfa|passwords?|backups?|maintenance|mcp|scripts?|api-keys?|credentials?|secrets?|users?|roles?|permissions?|auth|oauth|login|logs?|audit)(?=$|[-\/_.\[{])/i';

    /**
     * Un nombre de archivo que el servidor podría ejecutar (las extensiones de ProtectedUploads::SERVER_SCRIPT_EXTENSIONS,
     * en cualquier punto del nombre: «shell.php.png»): nunca llega a una acción, aunque el campo admita cualquier tipo.
     */
    const SERVER_SCRIPT_NAME_PATTERN_FORMAT = '/\.(?:%s)(?:\.|$)/i';

    /**
     * Ejecuta la acción de una puerta. Solo la llama McpTool::call() de una puerta (McpTool::forRoute()), a la que llegan
     * PanelServer tras la confirmación de la persona (H8) y ExternalServer con la clave que la lleva: llamada desde fuera
     * lanza.
     *
     * @internal
     * @param McpTool $tool Una puerta (forRoute())
     * @param UserDataPackage $user El usuario de la herramienta: tiene que ser el de la sesión (en la externa, el dueño de
     * la clave, que ExternalServer fija como usuario actual)
     * @param array<string,mixed> $body El cuerpo de la acción (lo que devuelve su adaptador)
     * @param array<string,mixed>|null $arguments Los argumentos confirmados, para el registro; null si son el cuerpo
     * @param string $layer La capa que llama (LAYERS)
     * @param array<string,array<string,mixed>> $files Las subidas de la persona, por campo, como en $_FILES; en la externa,
     * solo si McpTool::call() llega desde ExternalServer::completeWithFiles()
     * @param int|null $apiKeyId La clave de la capa externa, que va al registro; obligatoria en ella y prohibida en la del panel
     * @return array{ok:bool,status:string,message:string,values:array<string,mixed>}
     * @throws \LogicException si no la llama McpTool::call(), la capa no existe, la clave no casa con la capa, o en la
     * externa hay archivos o la puerta los pide y McpTool::call() no viene de ExternalServer::completeWithFiles()
     */
    public static function run(McpTool $tool, UserDataPackage $user, array $body, ?array $arguments = null, string $layer = self::LAYER_PANEL, array $files = [], ?int $apiKeyId = null): array
    {
        $trace = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $caller = $trace[1] ?? [];
        if (($caller['class'] ?? null) !== McpTool::class || ($caller['function'] ?? null) !== 'call') {
            throw new \LogicException('McpRouteDispatcher::run() solo lo llama McpTool::call() en una puerta MCP (McpTool::forRoute()).');
        }
        $external = $layer === self::LAYER_EXTERNAL;
        //Quien llamó a McpTool::call(), por clase Y función: la segunda red si la guarda de McpTool se cae.
        $completing = ($trace[2]['class'] ?? null) === ExternalServer::class && ($trace[2]['function'] ?? null) === ExternalServer::COMPLETING_METHOD;
        if (!in_array($layer, self::LAYERS, true) || $external !== ($apiKeyId !== null && $apiKeyId > 0) || ($external && !$completing && ($files !== [] || $tool->fileFields() !== []))) {
            throw new \LogicException("McpRouteDispatcher::run(): la capa «{$layer}» no existe, o su clave o sus archivos no son los de esa capa.");
        }
        //La capa solo va al registro: con la clave en ella, cada fila dice qué clave hizo la escritura.
        $previousApiKeyId = self::$currentApiKeyId;
        self::$currentApiKeyId = $external ? $apiKeyId : null;
        try {
            return self::dispatch($tool, $user, $body, $arguments ?? $body, $external ? "{$layer}, clave {$apiKeyId}" : $layer, $files);
        } finally {
            self::$currentApiKeyId = $previousApiKeyId;
        }
    }

    /**
     * Fija la tabla de las claves de la capa externa: desde entonces, cada escritura externa se anota con la referencia
     * (`id`, la clave) a esa tabla, y la actividad de una clave se puede leer por su referencia.
     *
     * @param string $source El nombre de la tabla de las claves
     * @return void
     */
    public static function useApiKeyReference(string $source): void
    {
        self::$apiKeyReferenceSource = $source !== '' ? $source : null;
    }

    /**
     * Si las rutas ya están registradas (RouteGroup::initRoutes()): antes, ninguna ruta existe todavía.
     *
     * @return bool
     */
    public static function routesAreRegistered(): bool
    {
        return (new \ReflectionProperty(RouteGroupAdapter::class, 'isInit'))->getValue() === true;
    }

    /**
     * Por qué una ruta no vale como puerta; null si vale. Con las rutas sin registrar, no existe.
     *
     * @param string $actionRoute
     * @param string $permissionRoute
     * @return string|null
     */
    public static function routeProblem(string $actionRoute, string $permissionRoute): ?string
    {
        if ($actionRoute !== $permissionRoute) {
            return "su ruta de permiso «{$permissionRoute}» no es la de su acción «{$actionRoute}»";
        }
        $info = get_route_info($actionRoute);
        if (!is_array($info)) {
            return "la ruta «{$actionRoute}» no existe";
        }
        $vetoed = self::vetoedFamily($actionRoute, is_string($info['route'] ?? null) ? $info['route'] : '');
        if ($vetoed !== null) {
            return "la ruta «{$actionRoute}» está vetada como puerta ({$vetoed})";
        }
        $methods = is_array($info['method'] ?? null) ? $info['method'] : explode('|', (string) ($info['method'] ?? ''));
        $methods = array_values(array_unique(array_map(fn($method): string => mb_strtoupper(trim((string) $method)), $methods)));
        if ($methods !== ['POST']) {
            return "la ruta «{$actionRoute}» tiene que ser solo POST, y es " . implode(', ', $methods);
        }
        if (($info['require_login'] ?? false) !== true) {
            return "la ruta «{$actionRoute}» tiene que pedir sesión (require_login)";
        }
        return null;
    }

    /**
     * La familia vetada de una ruta (VETOED_ROUTES, o «segment» si la veta VETOED_SEGMENT_PATTERN); null si no lo está.
     *
     * @param string $routeName
     * @param string $routePattern El patrón de la ruta, sin el del grupo
     * @return string|null
     */
    public static function vetoedFamily(string $routeName, string $routePattern = ''): ?string
    {
        foreach (self::VETOED_ROUTES as $family => $names) {
            foreach ($names as $name) {
                if ($name === $routeName || (str_ends_with($name, '*') && str_starts_with($routeName, substr($name, 0, -1)))) {
                    return $family;
                }
            }
        }
        if (preg_match(self::VETOED_SEGMENT_PATTERN, $routeName) === 1 || preg_match(self::VETOED_SEGMENT_PATTERN, $routePattern) === 1) {
            return 'segment';
        }
        return null;
    }

    /**
     * Los argumentos que pueden ir al registro: solo las propiedades que declara el esquema, sin las marcadas como
     * sensibles ni las que lo parecen por su nombre (McpTool::isSensitiveName(): forRoute() ya no las admite, y esto
     * cubre una puerta forjada), y cada texto recortado. Lista blanca: lo que el esquema no nombra no se anota nunca.
     *
     * @param McpTool $tool
     * @param array<mixed> $arguments
     * @return array<string,mixed>
     */
    public static function loggableArguments(McpTool $tool, array $arguments): array
    {
        $declared = $tool->inputSchema()['properties'] ?? [];
        $declared = is_array($declared) ? $declared : [];
        $clean = [];
        foreach ($declared as $name => $property) {
            if (!is_string($name) || !array_key_exists($name, $arguments) || in_array($name, $tool->sensitiveArguments(), true) || McpTool::isSensitiveName($name)) {
                continue;
            }
            $value = $arguments[$name];
            if (is_string($value)) {
                $clean[$name] = mb_substr($value, 0, self::LOG_ARGUMENT_VALUE_CHARS);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $clean[$name] = $value;
            }
        }
        return $clean;
    }

    /**
     * Declara los tipos del registro de eventos de la puerta, si el módulo de eventos está encendido y aún no lo están.
     *
     * @return void
     */
    public static function registerLogMessages(): void
    {
        if (!LogsRoutes::enabled()) {
            return;
        }
        $messages = [
            self::LOG_DONE => 'MCP (%layer%): %username% ejecutó «%tool%» por la ruta %route%. Resultado: %result%. Argumentos: %arguments%',
            self::LOG_FAILED => 'MCP (%layer%): «%tool%» de %username% por la ruta %route% no se completó. Resultado: %result%. Argumentos: %arguments%',
            self::LOG_REJECTED => 'MCP (%layer%): se rechazó sin ejecutar «%tool%» de %username% por la ruta %route%. Motivo: %result%. Argumentos: %arguments%',
            self::LOG_UNKNOWN => 'MCP (%layer%): «%tool%» de %username% por la ruta %route% corrió sin decir si se hizo; hay que revisarlo. Resultado: %result%. Argumentos: %arguments%',
        ];
        foreach ($messages as $code => $text) {
            if (!array_key_exists($code, LogsMapper::messages())) {
                LogsMapper::registerMessage($code, $text);
            }
        }
    }

    /**
     * El trabajo de run(), sin la comprobación de quién llama.
     *
     * @param McpTool $tool
     * @param UserDataPackage $user
     * @param array<string,mixed> $body
     * @param array<string,mixed> $arguments Para el registro
     * @param string $layer
     * @param array<string,array<string,mixed>> $files
     * @return array{ok:bool,status:string,message:string,values:array<string,mixed>}
     */
    private static function dispatch(McpTool $tool, UserDataPackage $user, array $body, array $arguments, string $layer, array $files = []): array
    {
        $routeName = (string) $tool->actionRoute();
        //1. El usuario de la herramienta es el de la sesión.
        $sessionUser = getLoggedFrameworkUser();
        if (!$sessionUser instanceof UserDataPackage || (int) $sessionUser->id !== (int) $user->id) {
            return self::reject($tool, $user, $layer, $arguments, $sessionUser === null ? 'sin sesión' : 'el usuario no es el de la sesión');
        }

        //2. Una puerta, y su ruta vale: existe, es POST, pide sesión, no está vetada y es la de su permiso.
        if (!$tool->isRouteDoor()) {
            return self::reject($tool, $user, $layer, $arguments, 'no es una puerta');
        }
        $problem = self::routeProblem($routeName, $tool->permissionRoute());
        if ($problem !== null) {
            log_exception(new \UnexpectedValueException("La puerta MCP «{$tool->key()}» no vale: {$problem}."));
            return self::reject($tool, $user, $layer, $arguments, 'la ruta no vale');
        }

        //3. El permiso del rol, con el mismo criterio que el global (index.php §8).
        if (!Roles::hasPermissions($routeName, (int) $sessionUser->type, true)) {
            return self::reject($tool, $user, $layer, $arguments, 'sin permiso');
        }

        //4. El mantenimiento para la ruta destino (index.php §7bis): suplantando, cuenta root.
        $maintenanceRole = MaintenanceMode::roleThatCounts((int) $sessionUser->type, true, Impersonation::isImpersonating());
        if (MaintenanceMode::blocks($routeName, $maintenanceRole)) {
            return self::reject($tool, $user, $layer, $arguments, 'mantenimiento');
        }

        //5. Los archivos, todos antes de ejecutar nada.
        $checkedFiles = self::checkedFiles($tool, $files);
        if (is_array($checkedFiles['rejection'])) {
            return self::finish(self::STATUS_REJECTED, $checkedFiles['rejection']['message'], [], $tool, $user, $layer, $arguments, $checkedFiles['rejection']['reason']);
        }

        $formBody = self::formBody($body);
        if ($formBody === null) {
            log_exception(new \UnexpectedValueException("El adaptador de la puerta MCP «{$tool->key()}» devolvió en el cuerpo algo que un formulario no puede mandar (un objeto)."));
            return self::finish(self::STATUS_ERROR, McpProtocol::text('La herramienta no pudo responder. El error quedó en el registro de errores de la instalación.'), [], $tool, $user, $layer, $arguments, 'cuerpo que no es de formulario');
        }

        //La misma comprobación que la petición del panel: el middleware global no corre aquí.
        if (Utf8InputMiddleware::firstInvalid($formBody) !== null) {
            return self::finish(self::STATUS_FAILED, Utf8InputMiddleware::message(), [], $tool, $user, $layer, $arguments, 'texto que no es UTF-8');
        }

        /** @var \Slim\Interfaces\RouteInterface $route */
        $route = get_router()->getRouteCollector()->getNamedRoute($routeName);
        $routeArguments = [];
        $routeVariants = (new Std())->parse($route->getPattern());
        foreach ((array) end($routeVariants) as $part) {
            if (!is_array($part)) {
                continue;
            }
            [$placeholder, $expression] = $part;
            $value = $formBody[$placeholder] ?? null;
            if (!is_string($value) || $value === '') {
                return self::finish(self::STATUS_FAILED, McpProtocol::text('Falta el argumento «${name}».', ['${name}' => $placeholder]), [], $tool, $user, $layer, $arguments, "falta {$placeholder} en el cuerpo");
            }
            //La misma expresión con la que el router despacharía la ruta: lo que no la cumple no llega a la acción.
            if (preg_match('~^(?:' . $expression . ')$~D', $value) !== 1) {
                return self::finish(self::STATUS_FAILED, McpProtocol::text('Argumento no admitido: «${name}».', ['${name}' => $placeholder]), [], $tool, $user, $layer, $arguments, "{$placeholder} no cumple la expresión de la ruta");
            }
            $routeArguments[$placeholder] = $value;
        }

        $previousPost = $_POST;
        $previousGet = $_GET;
        $previousRequest = $_REQUEST;
        $previousFiles = $_FILES;
        $previousSilent = Roles::getSilentMode();
        $previousRouteName = GenericHandler::requestContext()['route'];
        $obLevel = ob_get_level();
        $stray = '';
        $started = false;
        try {
            //El menú: el middleware global lo carga antes del controlador (§9) y algún beforeCall lo necesita (M1). Sin poner,
            //get_config() da false, no null.
            if (!is_array(get_config('menus'))) {
                Roles::setSilentMode(true);
                include basepath('app/config/menu.php');
                Roles::setSilentMode($previousSilent);
            }
            $_POST = $formBody;
            $_GET = [];
            $_REQUEST = $formBody;
            $_FILES = $checkedFiles['files'];
            GenericHandler::setRouteName($routeName);
            $url = (string) get_route($routeName, $routeArguments);
            $request = new RequestRoute(
                'POST',
                (new UriFactory())->createUri(str_contains($url, '://') ? $url : baseurl(ltrim($url, '/'))),
                new Headers(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']),
                [],
                ['REQUEST_METHOD' => 'POST'],
                (new StreamFactory())->createStream('')
            );
            $request = $request->withParsedBody($formBody)->withAttribute('route', $route);
            ob_start();
            try {
                $started = true;
                $response = $route->prepare($routeArguments)->run($request);
            } finally {
                //Lo que imprima la acción, y los búferes que deje abiertos si lanza (InvocationStrategy abre uno).
                while (ob_get_level() > $obLevel) {
                    $stray = (string) ob_get_clean() . $stray;
                }
            }
        } catch (HttpForbiddenException $e) {
            return self::reject($tool, $user, $layer, $arguments, '403 de la acción');
        } catch (HttpNotFoundException|HttpMethodNotAllowedException $e) {
            //Lo que la acción no encuentra (también NotFoundException) no es «no sé si se hizo»: no hizo nada.
            return self::reject($tool, $user, $layer, $arguments, get_class($e) === HttpMethodNotAllowedException::class ? '405 de la acción' : '404 de la acción');
        } catch (\Throwable $e) {
            log_exception($e);
            //Dentro de la acción, lo que lanzó pudo haber escrito antes: no se sabe si se hizo.
            if ($started) {
                return self::finish(self::STATUS_UNKNOWN, self::unknownMessage(), [], $tool, $user, $layer, $arguments, 'excepción en la acción: ' . get_class($e));
            }
            return self::finish(self::STATUS_ERROR, McpProtocol::text('La herramienta no pudo responder. El error quedó en el registro de errores de la instalación.'), [], $tool, $user, $layer, $arguments, 'excepción: ' . get_class($e));
        } finally {
            $_POST = $previousPost;
            $_GET = $previousGet;
            $_REQUEST = $previousRequest;
            $_FILES = $previousFiles;
            Roles::setSilentMode($previousSilent);
            GenericHandler::setRouteName($previousRouteName);
        }

        if ($stray !== '') {
            //Solo cuánto: el contenido puede llevar datos del usuario.
            log_exception(new \UnexpectedValueException('La acción de la ruta «' . $routeName . '» imprimió ' . strlen($stray) . ' bytes fuera de su respuesta por la puerta MCP; se descartaron.'));
        }
        return self::read($response, $tool, $user, $layer, $arguments);
    }

    /**
     * El cuerpo como lo manda un formulario: cada escalar en texto (true «1», false «0», null vacío) y los arreglos igual
     * por dentro, con sus claves. Null si trae algo que un formulario no puede mandar (un objeto).
     *
     * @param array<mixed> $body
     * @return array<mixed>|null
     */
    public static function formBody(array $body): ?array
    {
        $form = [];
        foreach ($body as $key => $value) {
            if (is_array($value)) {
                $value = self::formBody($value);
                if ($value === null) {
                    return null;
                }
            } elseif (is_bool($value)) {
                $value = $value ? '1' : '0';
            } elseif ($value === null) {
                $value = '';
            } elseif (is_scalar($value)) {
                $value = (string) $value;
            } else {
                return null;
            }
            $form[$key] = $value;
        }
        return $form;
    }

    /**
     * Lee la respuesta de la acción: un 403 es un rechazo; el JSON de ResultOperations decide lo demás.
     *
     * @param ResponseInterface $response
     * @param McpTool $tool
     * @param UserDataPackage $user
     * @param string $layer
     * @param array<string,mixed> $arguments
     * @return array{ok:bool,status:string,message:string,values:array<string,mixed>}
     */
    private static function read(ResponseInterface $response, McpTool $tool, UserDataPackage $user, string $layer, array $arguments): array
    {
        $status = $response->getStatusCode();
        if ($status === 403) {
            return self::finish(self::STATUS_REJECTED, self::rejectionMessage(), [], $tool, $user, $layer, $arguments, '403 de la acción');
        }
        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data) || !is_bool($data['success'] ?? null)) {
            log_exception(new \UnexpectedValueException('La acción de la ruta «' . $tool->actionRoute() . "» respondió {$status} sin el JSON de ResultOperations por la puerta MCP."));
            $location = $response->getHeaderLine('Location') !== '' ? ', con redirección' : '';
            return self::finish(self::STATUS_UNKNOWN, self::unknownMessage(), [], $tool, $user, $layer, $arguments, "HTTP {$status} sin ResultOperations{$location}");
        }
        $message = is_string($data['message'] ?? null) ? trim(strip_tags($data['message'])) : '';
        $values = is_array($data['values'] ?? null) && !array_is_list($data['values']) ? $data['values'] : [];
        if ($data['success'] !== true || $status >= 400) {
            $message = $message !== '' ? $message : McpProtocol::text('Algo salió mal. Inténtalo de nuevo.');
            return self::finish(self::STATUS_FAILED, $message, $values, $tool, $user, $layer, $arguments, "HTTP {$status}: {$message}");
        }
        $message = $message !== '' ? $message : McpProtocol::text('Hecho.');
        return self::finish(self::STATUS_DONE, $message, $values, $tool, $user, $layer, $arguments, "HTTP {$status}: {$message}");
    }

    /**
     * El resultado para el registro, recortado y sin su punto final: las plantillas LOG_* ya ponen el suyo tras %result%
     * («Publicación creada..»). Se toca el valor y no la plantilla porque una fila se reconoce por el texto de su tipo.
     *
     * @param string $result
     * @return string
     */
    public static function loggedResult(string $result): string
    {
        $result = rtrim(mb_substr($result, 0, self::LOG_RESULT_CHARS));
        return str_ends_with($result, '.') ? substr($result, 0, -1) : $result;
    }

    /**
     * Un rechazo: anotado con su motivo, y con el mensaje uniforme.
     *
     * @param McpTool $tool
     * @param UserDataPackage $user
     * @param string $layer
     * @param array<string,mixed> $arguments
     * @param string $reason Solo para el registro
     * @return array{ok:bool,status:string,message:string,values:array<string,mixed>}
     */
    private static function reject(McpTool $tool, UserDataPackage $user, string $layer, array $arguments, string $reason): array
    {
        return self::finish(self::STATUS_REJECTED, self::rejectionMessage(), [], $tool, $user, $layer, $arguments, $reason);
    }

    /**
     * Lo que se responde cuando no se sabe si la acción se hizo.
     *
     * @return string
     */
    public static function unknownMessage(): string
    {
        return McpProtocol::text('No sé si se hizo: revísalo antes de repetir.');
    }

    /**
     * Los archivos de la persona contra los campos de la puerta: solo campos declarados, los obligatorios presentes, cada
     * uno dentro de su tamaño, sin nombre de script del servidor ni oculto, con su extensión y su contenido (FileValidator),
     * y una subida real (is_uploaded_file(), lo último: lo anterior se puede probar desde el terminal). Un campo vacío del
     * formulario (UPLOAD_ERR_NO_FILE) cuenta como no elegido.
     *
     * @param McpTool $tool
     * @param array<mixed> $files
     * @param bool $requireUpload false solo para filesRejection(): antes de consumir el testigo
     * @return array{files:array<string,array{name:string,type:string,tmp_name:string,error:int,size:int}>,rejection:array{message:string,reason:string}|null}
     */
    private static function checkedFiles(McpTool $tool, array $files, bool $requireUpload = true): array
    {
        $fields = [];
        foreach ($tool->fileFields() as $field) {
            $fields[$field['name']] = $field;
        }
        $chosen = [];
        foreach ($files as $name => $file) {
            if (!is_string($name) || !array_key_exists($name, $fields)) {
                return self::fileRejection(self::rejectionMessage(), 'archivo en un campo no declarado: ' . mb_substr((string) $name, 0, 64));
            }
            if (!is_array($file) || !is_string($file['name'] ?? null) || !is_string($file['tmp_name'] ?? null) || !is_int($file['error'] ?? null) || !is_int($file['size'] ?? null)) {
                return self::fileRejection(self::rejectionMessage(), "archivo mal formado en {$name}");
            }
            if ($file['error'] === \UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $chosen[$name] = $file;
        }
        foreach ($fields as $name => $field) {
            if ($field['required'] && !array_key_exists($name, $chosen)) {
                return self::fileRejection(McpProtocol::text('Elige el archivo «${label}» antes de confirmar.', ['${label}' => $field['label']]), "falta el archivo {$name}");
            }
        }
        $checked = [];
        foreach ($chosen as $name => $file) {
            $field = $fields[$name];
            $label = $field['label'];
            $size = max($file['size'], is_file($file['tmp_name']) ? (int) filesize($file['tmp_name']) : 0);
            if (in_array($file['error'], [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) || $size > $field['maxBytes']) {
                return self::fileRejection(McpProtocol::text('El archivo «${label}» pasa del tamaño máximo (${limit}).', ['${label}' => $label, '${limit}' => self::readableBytes($field['maxBytes'])]), "tamaño de {$name}: {$size} > {$field['maxBytes']}");
            }
            if ($file['error'] !== \UPLOAD_ERR_OK) {
                return self::fileRejection(self::rejectionMessage(), "error de subida {$file['error']} en {$name}");
            }
            $notAllowed = $field['accept'] !== [] ? McpProtocol::text('El archivo «${label}» no es de un tipo admitido (${accept}).', ['${label}' => $label, '${accept}' => implode(', ', $field['accept'])]) : McpProtocol::text('El archivo «${label}» no se admite.', ['${label}' => $label]);
            $basename = basename(str_replace('\\', '/', $file['name']));
            //Antes que lo que el campo admite: ni un script del servidor ni un archivo oculto (.htaccess, .user.ini), nunca.
            if (str_starts_with($basename, '.') || preg_match(sprintf(self::SERVER_SCRIPT_NAME_PATTERN_FORMAT, implode('|', ProtectedUploads::SERVER_SCRIPT_EXTENSIONS)), $basename) === 1) {
                return self::fileRejection($notAllowed, "nombre no admitido en {$name}: " . mb_substr($basename, 0, 40));
            }
            $extension = '.' . mb_strtolower((string) pathinfo($basename, \PATHINFO_EXTENSION));
            if ($field['accept'] !== [] && !in_array($extension, $field['accept'], true)) {
                return self::fileRejection($notAllowed, "extensión de {$name}: " . mb_substr($extension, 0, 20));
            }
            //El contenido, con el mismo validador que la acción (finfo): un PHP con nombre de imagen no pasa.
            if (!(new FileValidator($tool->fileTypes($name)))->validate($file['tmp_name'], $basename)) {
                return self::fileRejection($notAllowed, "contenido de {$name} no admitido por FileValidator");
            }
            $checked[$name] = ['name' => $file['name'], 'type' => is_string($file['type'] ?? null) ? $file['type'] : '', 'tmp_name' => $file['tmp_name'], 'error' => $file['error'], 'size' => $file['size']];
        }
        foreach ($requireUpload ? $checked : [] as $name => $file) {
            //Solo lo que la persona subió en ESTA petición: ni una ruta del servidor ni un archivo ya guardado.
            if (!is_uploaded_file($file['tmp_name'])) {
                return self::fileRejection(self::rejectionMessage(), "{$name} no es una subida real");
            }
        }
        return ['files' => $checked, 'rejection' => null];
    }

    /**
     * Por qué unos archivos no valen para una puerta, sin mirar si son subidas reales: lo mismo que el despachador
     * comprobará al ejecutar, para que quien confirma pueda rechazarlos ANTES de gastar el testigo. Null si valen.
     *
     * @param McpTool $tool
     * @param array<mixed> $files Como en $_FILES, por campo
     * @return array{message:string,reason:string}|null
     */
    public static function filesRejection(McpTool $tool, array $files): ?array
    {
        return self::checkedFiles($tool, $files, false)['rejection'];
    }

    /**
     * Lo que devuelve checkedFiles() al rechazar: sin archivos, con el mensaje para la persona y el motivo para el registro.
     *
     * @param string $message
     * @param string $reason
     * @return array{files:array<string,array{name:string,type:string,tmp_name:string,error:int,size:int}>,rejection:array{message:string,reason:string}}
     */
    private static function fileRejection(string $message, string $reason): array
    {
        return ['files' => [], 'rejection' => ['message' => $message, 'reason' => $reason]];
    }

    /**
     * Un tamaño en bytes para la persona: «2 MB», «1.5 MB», «512 KB». En base 1000, la de FileValidator, y con un decimal
     * redondeado en enteros: PanelAssistant.size() (panel-assistant.js) da el mismo texto para el mismo tamaño.
     *
     * @param int $bytes
     * @return string
     */
    public static function readableBytes(int $bytes): string
    {
        $unit = $bytes >= 1000 * 1000 ? 1000 * 1000 : 1000;
        $tenths = max(1, intdiv($bytes * 10 + intdiv($unit, 2), $unit));
        return intdiv($tenths, 10) . ($tenths % 10 === 0 ? '' : '.' . ($tenths % 10)) . ($unit === 1000 * 1000 ? ' MB' : ' KB');
    }

    /**
     * El rechazo uniforme: no dice cuál de las comprobaciones falló.
     *
     * @return string
     */
    private static function rejectionMessage(): string
    {
        return McpProtocol::text('No se pudo hacer: no tienes permiso para esta acción o ahora no está disponible.');
    }

    /**
     * La referencia de la escritura externa en curso para addLogSafe(): columna, valor y tabla; vacía si no la hay.
     *
     * @return array{0?:string,1?:string,2?:string}
     */
    private static function apiKeyReference(): array
    {
        if (self::$currentApiKeyId === null || self::$apiKeyReferenceSource === null) {
            return [];
        }
        return ['id', (string) self::$currentApiKeyId, self::$apiKeyReferenceSource];
    }

    /**
     * Anota la ejecución y devuelve su resultado.
     *
     * @param string $status Un STATUS_*
     * @param string $message
     * @param array<string,mixed> $values
     * @param McpTool $tool
     * @param UserDataPackage $user
     * @param string $layer
     * @param array<string,mixed> $arguments
     * @param string $result Lo que va al registro como resultado o motivo
     * @return array{ok:bool,status:string,message:string,values:array<string,mixed>}
     */
    private static function finish(string $status, string $message, array $values, McpTool $tool, UserDataPackage $user, string $layer, array $arguments, string $result): array
    {
        $type = match ($status) {
            self::STATUS_DONE => self::LOG_DONE,
            self::STATUS_REJECTED => self::LOG_REJECTED,
            self::STATUS_UNKNOWN => self::LOG_UNKNOWN,
            default => self::LOG_FAILED,
        };
        try {
            self::registerLogMessages();
            if (LogsRoutes::enabled()) {
                $json = (string) json_encode(self::loggableArguments($tool, $arguments), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
                LogsMapper::addLogSafe($type, [
                    '%layer%' => mb_substr($layer, 0, 60),
                    '%username%' => (string) $user->username,
                    '%tool%' => mb_substr($tool->key(), 0, 100),
                    '%route%' => mb_substr((string) $tool->actionRoute(), 0, 200),
                    '%result%' => self::loggedResult($result),
                    '%arguments%' => mb_substr($json, 0, self::LOG_ARGUMENTS_TOTAL_CHARS),
                ], ...self::apiKeyReference());
            }
        } catch (\Throwable $e) {
            //Anotar no puede cambiar el resultado de lo que ya se hizo.
            log_exception($e);
        }
        return ['ok' => $status === self::STATUS_DONE, 'status' => $status, 'message' => $message, 'values' => $values];
    }
}
