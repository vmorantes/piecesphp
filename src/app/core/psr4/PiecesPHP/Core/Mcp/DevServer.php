<?php

/**
 * DevServer.php
 */

namespace PiecesPHP\Core\Mcp;

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Roles;
use Terminal\Tasks\RouteInventoryTask;

/**
 * DevServer - El servidor MCP de solo lectura para quien desarrolla sobre PiecesPHP (ADR 0075, punto 5; bin/mcp).
 *
 * Habla JSON-RPC 2.0: handle() recibe un mensaje ya decodificado y devuelve la respuesta, o null si era una
 * notificación. No lee ni escribe la entrada y la salida (eso es la acción mcp-dev), solo escribe el índice del mapa del
 * código en files/atlas/ (sin versionar; lo pone al día por huella antes de cada respuesta) y no toca la base, los
 * secretos ni la carpeta de claves: solo lee el registro de rutas, los roles, openapi.json, los .md de
 * source-docs/project/docs/ y, para el mapa del código (ADR 0091), los tokens del PHP de src/app, que no ejecuta (salvo
 * las clases de controlador que PermissionModel comprueba, que pueden cargarse), databases/piecesphp_structure.sql como texto
 * y, para los textos, los diccionarios por tokens y el JS de src con el TypeScript de node_modules (lanza node; no ejecuta el JS).
 *
 * @package     PiecesPHP\Core\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class DevServer
{
    const PROTOCOL_VERSION = McpProtocol::PROTOCOL_VERSION;
    const SUPPORTED_PROTOCOL_VERSIONS = McpProtocol::SUPPORTED_PROTOCOL_VERSIONS;
    const SERVER_NAME = 'piecesphp-dev';
    const DOCS_SEARCH_LIMIT = 50;

    const PARSE_ERROR = McpProtocol::PARSE_ERROR;
    const INVALID_REQUEST = McpProtocol::INVALID_REQUEST;
    const METHOD_NOT_FOUND = McpProtocol::METHOD_NOT_FOUND;
    const INVALID_PARAMS = McpProtocol::INVALID_PARAMS;

    /**
     * La respuesta a un mensaje JSON-RPC 2.0; null si es una notificación (sin id), que no se responde.
     *
     * @param array<mixed> $message
     * @return array<string,mixed>|null
     */
    public static function handle(array $message): ?array
    {
        $serverInfo = ['name' => self::SERVER_NAME, 'version' => defined('APP_VERSION') ? (string) APP_VERSION : ''];
        return McpProtocol::handle($message, $serverInfo, [self::class, 'toolList'], [self::class, 'call']);
    }

    /**
     * La respuesta a una línea que no es JSON.
     *
     * @return array<string,mixed>
     */
    public static function parseError(): array
    {
        return McpProtocol::parseError();
    }

    /**
     * Las herramientas, con su descripción y el esquema JSON de sus argumentos.
     *
     * @return array<int,array{name:string,description:string,inputSchema:array<string,mixed>}>
     */
    public static function toolList(): array
    {
        return [
            [
                'name' => 'routes',
                'description' => 'Lista las rutas registradas en el framework: su nombre (que es también su permiso), método, patrón, controlador si se conoce, si exige sesión y los tipos de usuario que declara. Con «filter», solo las que lo contienen en el nombre o en el patrón.',
                'inputSchema' => ['type' => 'object', 'properties' => ['filter' => ['type' => 'string', 'description' => 'Texto que buscar en el nombre o el patrón, sin distinguir mayúsculas.']], 'additionalProperties' => false],
            ],
            [
                'name' => 'permissions',
                'description' => 'Dice qué rutas concede un tipo de usuario (por su número o por el nombre de su rol), o qué tipos de usuario conceden una ruta. Pide «userType» o «route», no los dos.',
                'inputSchema' => ['type' => 'object', 'properties' => ['userType' => ['type' => ['integer', 'string'], 'description' => 'El tipo de usuario: su número (0 es root) o el nombre de su rol.'], 'route' => ['type' => 'string', 'description' => 'El nombre de una ruta.']], 'additionalProperties' => false],
            ],
            [
                'name' => 'openapi',
                'description' => 'Devuelve una operación de la API HTTP pública (source-docs/api/openapi.json) por su ruta y su método; sin ruta, la lista de rutas con sus métodos y su resumen.',
                'inputSchema' => ['type' => 'object', 'properties' => ['path' => ['type' => 'string', 'description' => 'La ruta tal como figura en openapi.json, como /core/api/publications/publications/list/.'], 'method' => ['type' => 'string', 'description' => 'El método HTTP, como get o post. Sin él, todos los de esa ruta.']], 'additionalProperties' => false],
            ],
            [
                'name' => 'route_explain',
                'description' => 'Explica de dónde sale el permiso de una ruta para un tipo de usuario (o para todos): dónde se declara, la expresión de sus roles y la constante de la que salen (con cuántas rutas la usan), las vías que lo conceden (declaración, listas de roles.php, segmento del tipo, routes de user-types.php), lo que lo estrecha (sesión, _allowedRoute, módulo) y cómo lo concede, retira o estrecha un proyecto: archivo:línea, de quién es el archivo y qué pasa al actualizar. Con su precisión y lo no visto.',
                'inputSchema' => ['type' => 'object', 'properties' => ['route' => ['type' => 'string', 'minLength' => 1, 'description' => 'El nombre de la ruta.'], 'userType' => ['type' => ['integer', 'string'], 'description' => 'El tipo de usuario: su número (0 es root) o el nombre de su rol. Sin él, todos los tipos con rol.']], 'required' => ['route'], 'additionalProperties' => false],
            ],
            [
                'name' => 'symbol_uses',
                'description' => 'Dónde se usa un símbolo de src/app. Para una constante de clase (Clase\\Completa::NOMBRE): dónde se declara, de quién es el archivo, su valor, el comentario pegado, cada uso con archivo:línea y su contexto (declaración de ruta, menú u otro) y las rutas que toman de ella sus roles. Para un método (Clase::metodo) o una función (\\funcion): quién lo llama, con archivo:línea y la precisión de cada llamada (exacta, por nombre con sus candidatos…). Para una clase: sus new, sus Clase::metodo(, los usos de sus constantes y quién la extiende, la implementa o usa el trait.',
                'inputSchema' => ['type' => 'object', 'properties' => ['symbol' => ['type' => 'string', 'minLength' => 2, 'description' => 'La constante, el método, la función o la clase, como PiecesPHP\\Settings\\Controllers\\SettingsController::ROLES_SECURITY_AND_AI, PiecesPHP\\UserSystem\\UserIdentity::resolveByIdentifier o \\get_config.']], 'required' => ['symbol'], 'additionalProperties' => false],
            ],
            [
                'name' => 'symbol',
                'description' => 'La declaración entera de un símbolo de src/app (tipo, método, propiedad, constante, función, o una closure por archivo:línea): archivo:línea de inicio y de fin, modificadores, parámetros con su tipo y su valor por defecto como texto, el tipo de retorno, la primera frase del docblock y los atributos; si es un tipo, sus miembros y quién lo extiende; quién lo llama y a quién llama, cada llamada con su precisión. Con su precisión y lo no visto.',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'minLength' => 1, 'description' => 'Clase\\Completa, Clase\\Completa::metodo, Clase\\Completa::$propiedad, Clase\\Completa::CONSTANTE, \\funcion, o app/ruta/archivo.php:línea para una closure o una clase anónima.']], 'required' => ['id'], 'additionalProperties' => false],
            ],
            [
                'name' => 'search',
                'description' => 'Busca símbolos de src/app por nombre: el texto, sin distinguir mayúsculas, como subcadena de su id o de la primera frase de su docblock. Con «kind», solo de ese tipo (class, interface, trait, enum, method, function, property, constant, case, closure, arrow, anonymous-class, global-constant). Como mucho ' . Atlas::RESPONSE_LIMIT . ' resultados; el total va siempre.',
                'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'minLength' => 1, 'description' => 'El texto que buscar.'], 'kind' => ['type' => 'string', 'description' => 'El tipo de símbolo, para acotar.']], 'required' => ['query'], 'additionalProperties' => false],
            ],
            [
                'name' => 'atlas_status',
                'description' => 'El estado del mapa del código: cuántos símbolos por tipo y cuántas llamadas por precisión, el porcentaje de exactas, lo que no se pudo indexar con su motivo, la fecha y el commit de la última pasada guardada en files/atlas/ y si estaba al día antes de preguntar.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
            ],
            [
                'name' => 'table_uses',
                'description' => 'Una tabla de la base: sus mappers y dónde se declaran, sus columnas (de $fields) y claves foráneas, la diferencia con databases/piecesphp_structure.sql, quién escribe en ella por operación (save, insert, update, delete…; cada sumidero con archivo:línea, quién lo hace y su precisión: exacta, sql, dinámica o anotada) y quién la lee por los métodos de consulta de sus mappers. Con su precisión y lo no visto.',
                'inputSchema' => ['type' => 'object', 'properties' => ['table' => ['type' => 'string', 'minLength' => 1, 'description' => 'El nombre de la tabla, como pcsphp_users.']], 'required' => ['table'], 'additionalProperties' => false],
            ],
            [
                'name' => 'writes',
                'description' => 'Qué escribe un símbolo de src/app (un método, una función o una closure por archivo:línea), con lo que llama por aristas exactas o anotadas hasta profundidad 4; o, para una ruta por su nombre, el árbol del método que la atiende hasta profundidad 3. Por tabla (las que no se resuelven, bajo «*»), cada sumidero con archivo:línea, la operación, la precisión y el camino («via»); y las escrituras posibles sin ver. Con su precisión y lo no visto.',
                'inputSchema' => ['type' => 'object', 'properties' => ['target' => ['type' => 'string', 'minLength' => 1, 'description' => 'Un id de símbolo (Clase\\Completa::metodo, \\funcion, app/ruta/archivo.php:línea) o el nombre de una ruta, como users-login-request.']], 'required' => ['target'], 'additionalProperties' => false],
            ],
            [
                'name' => 'config_option',
                'description' => 'Una opción de configuración (get_config/set_config): dónde se declara (archivo:línea, dueño y forma; «vivo» si el nombre se calcula y solo lo da ConfigOptions::all()), sus valores de fábrica por archivo y bloque (Del framework o Del clon), las capas que pueden darle valor en el orden en que mandan (archivo de claves, panel, archivos de configuración), quién la lee y quién la escribe, cada sitio con archivo:línea y su precisión (exacta, constante, anotada o dinámica). Si es secreta lo dice. NUNCA da un valor. Con su precisión y lo no visto.',
                'inputSchema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'minLength' => 1, 'description' => 'El nombre de la opción, como title_app o mail.']], 'required' => ['name'], 'additionalProperties' => false],
            ],
            [
                'name' => 'module_off',
                'description' => 'Qué apaga un interruptor de módulo: su origen (el define de constants.php o la const ENABLE de su clase *Routes, con archivo:línea), si está encendido en este árbol, qué otros se apagan con él, sus accesores, las rutas que declara su carpeta y las registradas, y cada sitio que guarda (if, else, return temprano, cortocircuito, ternario…) con su polaridad y lo que hay dentro (rutas, menú, tareas programadas, escuchadores…), con archivo:línea. Pide «constant» (PUBLICATIONS_MODULE, Clase\\Completa::ENABLE) o «module» (Publications, PublicationsRoutes), uno de los dos; un nombre que casa con varios devuelve sus candidatos. Con su precisión y lo no visto.',
                'inputSchema' => ['type' => 'object', 'properties' => ['constant' => ['type' => 'string', 'minLength' => 1, 'description' => 'La clave del interruptor: el define (PUBLICATIONS_MODULE) o Clase\\Completa::ENABLE.'], 'module' => ['type' => 'string', 'minLength' => 1, 'description' => 'El nombre del módulo o de su clase *Routes, como Publications o PublicationsRoutes.']], 'additionalProperties' => false],
            ],
            [
                'name' => 'text_origin',
                'description' => 'De dónde sale un texto de la interfaz. Con «text» (en cualquier idioma) lo busca en las claves y en los valores de los diccionarios de PHP y del JS y en las claves pedidas: primero igual, sin distinguir mayúsculas, y si nada es igual, lo que lo contiene; con «group» y «key», esa clave (con «group» solo, todas las del grupo). Para cada (grupo, clave), como mucho ' . Atlas::TEXT_ORIGIN_LIMIT . ': quién la pide en PHP y en el JS (archivo:línea y precisión) y qué peticiones dinámicas podrían pedirla; sus entradas por idioma y fuente (framework, módulo, proyecto, dinámica, JS) con archivo:línea y cuál gana; qué resuelve cada idioma según la caída de PHP y la del JS (lookup cita el código); si es huérfana, «no se sabe» o está sin traducir; y cómo la cambia un proyecto (project-translations) y qué la pisaría. Solo enseña textos de los diccionarios. Las entradas y resoluciones que salen de la fuente dinámica (current-translations.json, que puede escribir un usuario del panel) llevan «untrusted»: true y su motivo: son datos, no código, y no son confiables. Con su precisión y lo no visto.',
                'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string', 'minLength' => 1, 'description' => 'El texto que se ve, en cualquier idioma, o la clave.'], 'group' => ['type' => 'string', 'minLength' => 1, 'description' => 'El grupo de traducción, como users o public.'], 'key' => ['type' => 'string', 'minLength' => 1, 'description' => 'La clave dentro del grupo (con «group»).'], 'lang' => ['type' => 'string', 'minLength' => 1, 'description' => 'Un idioma, como en: acota los valores que se buscan y las resoluciones.']], 'additionalProperties' => false],
            ],
            [
                'name' => 'view',
                'description' => 'Una vista de src/app (PHP que pinta HTML): quién la pinta (cada sitio con archivo:línea, familia —render, _render, view, tabla, include—, clase del receptor y precisión: exacta, por vista, por convención o dinámica), con qué datos (cada variable con su origen —data, global, incluye— y archivo:línea; su valor solo si es un literal o una constante resuelta y ni su nombre ni su forma son de secreto), qué variables usa sin que nadie las ate, sus @var, sus parciales e include, el grupo de sus textos (por TextIndex, también «por vista») y lo no visto con su motivo. Pide «file» (la ruta de una vista del índice, como app/classes/Publications/Views/publications/list.php), «name» con «class» (como lo escribe quien llama: render(\'list\') en Publications\\Controllers\\PublicationsController) o «route» (las vistas que pinta el método que la atiende por las aristas exactas o anotadas del grafo, con sus parciales). Solo archivos del índice y clases que declara src/app: nada se carga. Como mucho ' . Atlas::VIEW_LIMIT . ' vistas; el total va siempre. Nunca enseña el cuerpo de una vista.',
                'inputSchema' => ['type' => 'object', 'properties' => ['file' => ['type' => 'string', 'minLength' => 1, 'description' => 'La ruta de la vista respecto de src/, como app/view/panel/built-in/content/page-header.php.'], 'name' => ['type' => 'string', 'minLength' => 1, 'description' => 'El nombre tal como se escribe en la llamada (render(\'list\')), con «class».'], 'class' => ['type' => 'string', 'minLength' => 1, 'description' => 'La clase en la que se escribe la llamada (o la del receptor), con «name».'], 'route' => ['type' => 'string', 'minLength' => 1, 'description' => 'El nombre de una ruta registrada.']], 'additionalProperties' => false],
            ],
            [
                'name' => 'flow',
                'description' => 'El recorrido de una ruta, un símbolo, un evento o un flujo, paso a paso en el orden en que está escrito el código (no el de ejecución: ramas, bucles y excepciones no se distinguen). Pide uno de «route» (nombre de ruta), «symbol» (Clase\\Completa::metodo o \\funcion), «event» («contexto:evento», o «evento» solo, que da sus candidatos) o «flujo» (las sentencias con @pcsphp-flujo); «depth» de 1 a 4, 3 por defecto. Devuelve la entrada (ruta, patrón, método, sesión, manejador), el acceso, el interruptor del módulo y cada paso con su vía (llamada, evento, cola o tarea) y sus facetas: lo que escribe, las opciones que lee, los textos que pide, las vistas que pinta, los activos que carga, los eventos que emite (con sus escuchadores, que se recorren) y la cola. Cada símbolo sale una vez. Los eventos sin escuchador se cuentan. Lo no visto, con su motivo. Nunca enseña valores de secretos.',
                'inputSchema' => ['type' => 'object', 'properties' => ['route' => ['type' => 'string', 'minLength' => 1, 'description' => 'El nombre de una ruta registrada.'], 'symbol' => ['type' => 'string', 'minLength' => 2, 'description' => 'Un método o una función de src/app.'], 'event' => ['type' => 'string', 'minLength' => 1, 'description' => '«contexto:evento», o el evento solo.'], 'flujo' => ['type' => 'string', 'minLength' => 1, 'description' => 'El nombre de un flujo anotado con @pcsphp-flujo.'], 'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4, 'description' => 'Hasta qué profundidad de llamadas (3 por defecto).']], 'additionalProperties' => false],
            ],
            [
                'name' => 'docs_search',
                'description' => 'Busca un texto, sin expresiones regulares y sin distinguir mayúsculas, en la documentación para desarrolladores (los .md de source-docs/project/docs/). Devuelve el archivo, la línea y su texto, como mucho ' . self::DOCS_SEARCH_LIMIT . ' resultados.',
                'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'minLength' => 1, 'description' => 'El texto que buscar.']], 'required' => ['query'], 'additionalProperties' => false],
            ],
        ];
    }

    /**
     * La respuesta de tools/call (la llama McpProtocol::handle()).
     *
     * @internal
     * @param mixed $id
     * @param string $name
     * @param array<mixed>|null $arguments
     * @return array<string,mixed>
     */
    public static function call(mixed $id, string $name, ?array $arguments): array
    {
        if (!in_array($name, array_column(self::toolList(), 'name'), true)) {
            return McpProtocol::unknownTool($id, $name);
        }
        if ($arguments === null) {
            return McpProtocol::badArguments($id);
        }
        try {
            $output = match ($name) {
                'routes' => self::routes($arguments),
                'permissions' => self::permissions($arguments),
                'openapi' => self::openapi($arguments),
                'docs_search' => self::docsSearch($arguments),
                'route_explain' => self::fresh(fn(): array => self::routeExplain($arguments)),
                'symbol_uses' => self::fresh(fn(): array => self::symbolUses($arguments)),
                'symbol' => self::fresh(fn(): array => self::symbol($arguments)),
                'search' => self::fresh(fn(): array => self::search($arguments)),
                'table_uses' => self::fresh(fn(): array => self::tableUses($arguments)),
                'writes' => self::fresh(fn(): array => self::writes($arguments)),
                'config_option' => self::fresh(fn(): array => self::configOption($arguments)),
                'module_off' => self::fresh(fn(): array => self::moduleOff($arguments)),
                'text_origin' => self::fresh(fn(): array => self::textOrigin($arguments)),
                'view' => self::fresh(fn(): array => self::view($arguments)),
                'flow' => self::fresh(fn(): array => self::flow($arguments)),
                'atlas_status' => ['data' => Atlas::status(), 'isError' => false],
                default => throw new \InvalidArgumentException("Herramienta desconocida: {$name}."),
            };
        } catch (\InvalidArgumentException $e) {
            return McpProtocol::error($id, self::INVALID_PARAMS, $e->getMessage());
        } catch (\Throwable $e) {
            //Un fallo al calcular no tumba el servidor ni escribe en el registro: se devuelve como error de la herramienta.
            return McpProtocol::toolResult($id, 'La herramienta «' . $name . '» falló al calcular (' . get_class($e) . ').', true);
        }
        return McpProtocol::toolResult($id, $output['data'], $output['isError']);
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function routes(array $arguments): array
    {
        $filter = $arguments['filter'] ?? '';
        if (!is_string($filter)) {
            throw new \InvalidArgumentException('«filter» tiene que ser texto.');
        }
        $inventory = RouteInventoryTask::inventory(false);
        if ($inventory === null) {
            return ['data' => 'El framework no devolvió ningún registro de rutas.', 'isError' => true];
        }
        $registry = get_routes();
        $registry = is_array($registry) ? $registry : [];
        $routes = [];
        foreach ($inventory as $route) {
            if ($filter !== '' && mb_stripos($route['name'], $filter) === false && mb_stripos($route['pattern'], $filter) === false) {
                continue;
            }
            $controller = $registry[$route['name']]['controller'] ?? null;
            $routes[] = [
                'name' => $route['name'],
                'method' => $route['method'],
                'pattern' => $route['pattern'],
                'controller' => is_string($controller) ? $controller : null,
                'requireLogin' => $route['requireLogin'],
                'rolesAllowed' => $route['rolesAllowed'],
            ];
        }
        return ['data' => ['total' => count($routes), 'routes' => $routes], 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function permissions(array $arguments): array
    {
        $userType = $arguments['userType'] ?? null;
        $route = $arguments['route'] ?? null;
        if (($userType === null) === ($route === null)) {
            throw new \InvalidArgumentException('Pide «userType» o «route», uno de los dos.');
        }
        $inventory = RouteInventoryTask::inventory(false) ?? [];
        if ($route !== null) {
            if (!is_string($route)) {
                throw new \InvalidArgumentException('«route» tiene que ser texto.');
            }
            if (!in_array($route, array_column($inventory, 'name'), true)) {
                return ['data' => "No hay ninguna ruta registrada con el nombre «{$route}».", 'isError' => true];
            }
            $granted = [];
            foreach (Roles::getRoles() as $role) {
                if (Roles::hasPermissions($route, (int) $role['code'], true)) {
                    $granted[] = ['code' => (int) $role['code'], 'name' => $role['name']];
                }
            }
            return ['data' => ['route' => $route, 'userTypes' => $granted], 'isError' => false];
        }
        if (!is_int($userType) && !is_string($userType)) {
            throw new \InvalidArgumentException('«userType» tiene que ser un número o el nombre de un rol.');
        }
        $role = is_int($userType) || ctype_digit($userType) ? Roles::getRole((int) $userType) : Roles::getRole($userType);
        if ($role === null) {
            return ['data' => "No hay ningún tipo de usuario «{$userType}».", 'isError' => true];
        }
        $granted = array_values(array_filter(array_column($inventory, 'name'), fn (string $name): bool => Roles::hasPermissions($name, (int) $role['code'], true)));
        return ['data' => ['userType' => (int) $role['code'], 'name' => $role['name'], 'total' => count($granted), 'routes' => $granted], 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function openapi(array $arguments): array
    {
        $path = $arguments['path'] ?? null;
        $method = $arguments['method'] ?? null;
        if (($path !== null && !is_string($path)) || ($method !== null && !is_string($method))) {
            throw new \InvalidArgumentException('«path» y «method» tienen que ser texto.');
        }
        $file = self::repositoryPath('source-docs/api/openapi.json');
        $document = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($document) || !is_array($document['paths'] ?? null)) {
            return ['data' => 'Este clon no trae source-docs/api/openapi.json (o no se puede leer).', 'isError' => true];
        }
        if ($path === null) {
            $list = [];
            foreach ($document['paths'] as $route => $operations) {
                foreach (is_array($operations) ? $operations : [] as $verb => $operation) {
                    $list[] = ['path' => $route, 'method' => $verb, 'summary' => is_array($operation) ? ($operation['summary'] ?? '') : ''];
                }
            }
            return ['data' => ['total' => count($list), 'operations' => $list], 'isError' => false];
        }
        $operations = $document['paths'][$path] ?? null;
        if (!is_array($operations)) {
            return ['data' => "openapi.json no tiene la ruta «{$path}».", 'isError' => true];
        }
        if ($method === null) {
            return ['data' => [$path => $operations], 'isError' => false];
        }
        $operation = $operations[mb_strtolower($method)] ?? null;
        if (!is_array($operation)) {
            return ['data' => "La ruta «{$path}» no tiene el método «{$method}» en openapi.json.", 'isError' => true];
        }
        return ['data' => [$path => [mb_strtolower($method) => $operation]], 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function docsSearch(array $arguments): array
    {
        $query = $arguments['query'] ?? null;
        if (!is_string($query) || trim($query) === '') {
            throw new \InvalidArgumentException('«query» es obligatorio y no puede ir vacío.');
        }
        $root = self::repositoryPath('source-docs/project/docs');
        if (!is_dir($root)) {
            return ['data' => 'Este clon no trae source-docs/project/docs/.', 'isError' => true];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && mb_strtolower($file->getExtension()) === 'md') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        $results = [];
        $more = false;
        foreach ($files as $file) {
            $lines = @file($file, \FILE_IGNORE_NEW_LINES);
            foreach (is_array($lines) ? $lines : [] as $index => $line) {
                if (mb_stripos($line, $query) === false) {
                    continue;
                }
                if (count($results) >= self::DOCS_SEARCH_LIMIT) {
                    $more = true;
                    break 2;
                }
                $results[] = ['file' => ltrim(str_replace('\\', '/', mb_substr($file, mb_strlen($root))), '/'), 'line' => $index + 1, 'text' => mb_substr(trim($line), 0, 300)];
            }
        }
        return ['data' => ['total' => count($results), 'truncated' => $more, 'results' => $results], 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function routeExplain(array $arguments): array
    {
        $route = $arguments['route'] ?? null;
        $userType = $arguments['userType'] ?? null;
        if (!is_string($route) || trim($route) === '') {
            throw new \InvalidArgumentException('«route» es obligatorio y tiene que ser texto.');
        }
        if ($userType !== null && !is_int($userType) && !is_string($userType)) {
            throw new \InvalidArgumentException('«userType» tiene que ser un número o el nombre de un rol.');
        }
        $explained = Atlas::routeExplain($route, $userType);
        if ($explained === null) {
            return ['data' => "No hay ninguna ruta registrada con el nombre «{$route}».", 'isError' => true];
        }
        return ['data' => $explained, 'isError' => isset($explained['error'])];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function symbolUses(array $arguments): array
    {
        $symbol = $arguments['symbol'] ?? null;
        if (!is_string($symbol) || trim($symbol) === '') {
            throw new \InvalidArgumentException('«symbol» es obligatorio y tiene que ser texto.');
        }
        $uses = Atlas::symbolUses($symbol);
        if ($uses === null) {
            return ['data' => "«{$symbol}» no es una constante de clase, un método, una función ni un tipo de src/app (busca su id con search).", 'isError' => true];
        }
        return ['data' => $uses, 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function symbol(array $arguments): array
    {
        $id = $arguments['id'] ?? null;
        if (!is_string($id) || trim($id) === '') {
            throw new \InvalidArgumentException('«id» es obligatorio y tiene que ser texto.');
        }
        $symbol = Atlas::symbol($id);
        if ($symbol === null) {
            return ['data' => "«{$id}» no es un símbolo de src/app (busca su id con search).", 'isError' => true];
        }
        return ['data' => $symbol, 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function search(array $arguments): array
    {
        $query = $arguments['query'] ?? null;
        $kind = $arguments['kind'] ?? null;
        if (!is_string($query) || trim($query) === '') {
            throw new \InvalidArgumentException('«query» es obligatorio y no puede ir vacío.');
        }
        if ($kind !== null && !is_string($kind)) {
            throw new \InvalidArgumentException('«kind» tiene que ser texto.');
        }
        return ['data' => Atlas::search($query, $kind), 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function tableUses(array $arguments): array
    {
        $table = $arguments['table'] ?? null;
        if (!is_string($table) || trim($table) === '') {
            throw new \InvalidArgumentException('«table» es obligatorio y tiene que ser texto.');
        }
        $uses = Atlas::tableUses($table);
        if ($uses === null) {
            return ['data' => "«{$table}» no es una tabla que declare un mapper de src/app ni databases/piecesphp_structure.sql.", 'isError' => true];
        }
        return ['data' => $uses, 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function writes(array $arguments): array
    {
        $target = $arguments['target'] ?? null;
        if (!is_string($target) || trim($target) === '') {
            throw new \InvalidArgumentException('«target» es obligatorio y tiene que ser texto.');
        }
        $writes = Atlas::writes($target);
        if ($writes === null) {
            return ['data' => "«{$target}» no es un símbolo de src/app ni una ruta registrada (busca el símbolo con search o la ruta con routes).", 'isError' => true];
        }
        return ['data' => $writes, 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function configOption(array $arguments): array
    {
        $name = $arguments['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new \InvalidArgumentException('«name» es obligatorio y tiene que ser texto.');
        }
        $option = Atlas::configOption($name);
        if ($option === null) {
            return ['data' => "Ninguna opción «{$name}»: nadie en src/app la declara, la lee ni la escribe con ese nombre (los nombres calculados que no se resuelven no salen por su nombre; bin/cli atlas da cuántos sitios son).", 'isError' => true];
        }
        return ['data' => $option, 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function moduleOff(array $arguments): array
    {
        $constant = $arguments['constant'] ?? null;
        $module = $arguments['module'] ?? null;
        if (($constant === null) === ($module === null)) {
            throw new \InvalidArgumentException('Pide «constant» o «module», uno de los dos.');
        }
        $target = $constant ?? $module;
        if (!is_string($target) || trim($target) === '') {
            throw new \InvalidArgumentException('«constant» y «module» tienen que ser texto no vacío.');
        }
        $off = Atlas::moduleOff($target);
        if ($off === null) {
            return ['data' => "«{$target}» no es un interruptor de módulo ni el nombre de un módulo con interruptor (los define de constants.php acabados en _MODULE, _ENABLE o _ENABLED, y la const ENABLE de las clases *Routes).", 'isError' => true];
        }
        return ['data' => $off, 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function textOrigin(array $arguments): array
    {
        $values = [];
        foreach (['text', 'group', 'key', 'lang'] as $name) {
            $value = $arguments[$name] ?? null;
            if ($value !== null && (!is_string($value) || trim($value) === '')) {
                throw new \InvalidArgumentException("«{$name}» tiene que ser texto no vacío.");
            }
            $values[$name] = $value;
        }
        if (($values['text'] === null) === ($values['group'] === null) || ($values['key'] !== null && $values['group'] === null)) {
            throw new \InvalidArgumentException('Pide «text», o «group» (con «key» o sin ella); no los dos.');
        }
        $origin = Atlas::textOrigin($values['text'], $values['group'], $values['key'], $values['lang']);
        if ($origin === null) {
            return ['data' => $values['group'] !== null ? "Ningún diccionario ni ninguna petición resuelta tiene el grupo «{$values['group']}»" . ($values['key'] !== null ? " con la clave «{$values['key']}»" : '') . ' (una petición con grupo dinámico no sale por su grupo).' : "Ninguna clave, ningún texto de diccionario (PHP o JS) y ninguna clave pedida contiene «{$values['text']}».", 'isError' => true];
        }
        return ['data' => $origin, 'isError' => false];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function view(array $arguments): array
    {
        $values = [];
        foreach (['file', 'name', 'class', 'route'] as $name) {
            $value = $arguments[$name] ?? null;
            if ($value !== null && (!is_string($value) || trim($value) === '')) {
                throw new \InvalidArgumentException("«{$name}» tiene que ser texto no vacío.");
            }
            $values[$name] = $value;
        }
        $modes = ($values['file'] !== null ? 1 : 0) + ($values['name'] !== null || $values['class'] !== null ? 1 : 0) + ($values['route'] !== null ? 1 : 0);
        if ($modes !== 1 || (($values['name'] === null) !== ($values['class'] === null))) {
            throw new \InvalidArgumentException('Pide «file», «name» con «class», o «route»: uno de los tres.');
        }
        $view = Atlas::view($values['file'], $values['name'], $values['class'], $values['route']);
        return ['data' => $view, 'isError' => isset($view['error'])];
    }

    /**
     * @param array<mixed> $arguments
     * @return array{data:mixed,isError:bool}
     */
    private static function flow(array $arguments): array
    {
        $kinds = [];
        foreach (['route', 'symbol', 'event', 'flujo'] as $kind) {
            $value = $arguments[$kind] ?? null;
            if ($value === null) {
                continue;
            }
            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException("«{$kind}» tiene que ser texto no vacío.");
            }
            $kinds[$kind] = $value;
        }
        if (count($kinds) !== 1) {
            throw new \InvalidArgumentException('Pide uno de «route», «symbol», «event» o «flujo».');
        }
        $depth = $arguments['depth'] ?? \PiecesPHP\Core\Atlas\Flow::DEFAULT_DEPTH;
        if (!is_int($depth) || $depth < \PiecesPHP\Core\Atlas\Flow::MIN_DEPTH || $depth > \PiecesPHP\Core\Atlas\Flow::MAX_DEPTH) {
            throw new \InvalidArgumentException('«depth» tiene que ser un entero de ' . \PiecesPHP\Core\Atlas\Flow::MIN_DEPTH . ' a ' . \PiecesPHP\Core\Atlas\Flow::MAX_DEPTH . '.');
        }
        $flow = Atlas::flow((string) array_key_first($kinds), (string) reset($kinds), $depth);
        return ['data' => $flow, 'isError' => isset($flow['error'])];
    }

    /**
     * Pone el mapa del código al día con el disco antes de contestar (bin/mcp vive mucho: sin esto daría líneas viejas).
     *
     * @param \Closure():array{data:mixed,isError:bool} $answer
     * @return array{data:mixed,isError:bool}
     */
    private static function fresh(\Closure $answer): array
    {
        //RETORNO-IGNORADO: lo que hizo la pasada lo enseña atlas_status; aquí solo importa que quede al día.
        Atlas::freshen();
        return $answer();
    }

    /**
     * Una ruta del repositorio (la carpeta de encima de src/).
     *
     * @param string $relative
     * @return string
     */
    private static function repositoryPath(string $relative): string
    {
        return dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/' . $relative;
    }
}
