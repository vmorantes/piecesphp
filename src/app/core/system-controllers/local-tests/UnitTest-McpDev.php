<?php

//bin/mcp (ADR 0075, punto 5): el servidor MCP de solo lectura para quien desarrolla. Sobre DevServer::handle(), puro, y
//una pasada de punta a punta por bin/mcp con tres líneas. No escribe nada.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Mcp\DevServer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/mcp-dev', function ($args) {

    echoTerminal("\e[33m[TEST:McpDev] bin/mcp: el servidor MCP de solo lectura para quien desarrolla\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
    };
    $pedir = fn (string $method, array $params = [], int $id = 1): ?array => DevServer::handle(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
    $llamar = function (string $tool, array $arguments) use ($pedir): array {
        $respuesta = $pedir('tools/call', ['name' => $tool, 'arguments' => $arguments]);
        $resultado = is_array($respuesta['result'] ?? null) ? $respuesta['result'] : [];
        $texto = (string) ($resultado['content'][0]['text'] ?? '');
        return ['isError' => $resultado['isError'] ?? null, 'datos' => json_decode($texto, true), 'texto' => $texto, 'error' => $respuesta['error'] ?? null];
    };

    try {
        //─── a · El protocolo ───────────────────────────────────────────────────────────────────────────
        echoTerminal('[a] El protocolo');
        $inicio = $pedir('initialize', ['protocolVersion' => '2025-03-26', 'capabilities' => [], 'clientInfo' => ['name' => 'zz', 'version' => '0']]);
        $check(($inicio['result']['protocolVersion'] ?? null) === '2025-03-26' && is_object($inicio['result']['capabilities']['tools'] ?? null) && ($inicio['result']['serverInfo']['name'] ?? null) === DevServer::SERVER_NAME, 'a1 initialize con una versión soportada: responde con esa');
        $inicio = $pedir('initialize', ['protocolVersion' => '1999-01-01']);
        $check(($inicio['result']['protocolVersion'] ?? null) === DevServer::PROTOCOL_VERSION, 'a2 initialize con una versión desconocida: responde con la suya', (string) json_encode($inicio));
        $check(DevServer::handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) === null, 'a3 la notificación (sin id) no se responde');
        $lista = $pedir('tools/list');
        $herramientas = $lista['result']['tools'] ?? null;
        $herramientas = is_array($herramientas) ? $herramientas : [];
        $nombres = array_column($herramientas, 'name');
        $conEsquema = array_filter($herramientas, fn (array $t): bool => ($t['inputSchema']['type'] ?? null) === 'object' && is_string($t['description'] ?? null) && $t['description'] !== '');
        $check($nombres === ['routes', 'permissions', 'openapi', 'route_explain', 'symbol_uses', 'symbol', 'search', 'atlas_status', 'table_uses', 'writes', 'config_option', 'module_off', 'text_origin', 'view', 'flow', 'docs_search'] && count($conEsquema) === 16, 'a4 tools/list: las dieciséis, cada una con su descripción y su inputSchema', implode(', ', $nombres));
        $check(($pedir('zz/nada')['error']['code'] ?? null) === DevServer::METHOD_NOT_FOUND, 'a5 un método desconocido: -32601');
        $check(($pedir('tools/call', ['name' => 'zz-no-existe'])['error']['code'] ?? null) === DevServer::INVALID_PARAMS, 'a6 una herramienta desconocida: -32602');
        $check(($llamar('docs_search', [])['error']['code'] ?? null) === DevServer::INVALID_PARAMS, 'a7 docs_search sin query: -32602');
        $check(($llamar('permissions', ['userType' => 0, 'route' => 'admin'])['error']['code'] ?? null) === DevServer::INVALID_PARAMS, 'a8 permissions con los dos argumentos: -32602');
        $check((DevServer::parseError()['error']['code'] ?? null) === DevServer::PARSE_ERROR, 'a9 JSON roto: -32700');
        echoTerminal(' ');

        //─── b · Las herramientas ───────────────────────────────────────────────────────────────────────
        echoTerminal('[b] Cada herramienta, un acierto y un fallo');
        $rutas = $llamar('routes', ['filter' => 'admin']);
        $check($rutas['isError'] === false && in_array('admin', array_column($rutas['datos']['routes'] ?? [], 'name'), true), 'b1 routes con «admin»: está la ruta admin');
        $rutas = $llamar('routes', ['filter' => 'zz-ninguna-ruta-se-llama-asi']);
        $check($rutas['isError'] === false && ($rutas['datos']['total'] ?? null) === 0, 'b2 routes con un filtro que no casa: ninguna');
        $root = $llamar('permissions', ['userType' => 0]);
        $check($root['isError'] === false && ($root['datos']['userType'] ?? null) === 0 && in_array('system-status-health', $root['datos']['routes'] ?? [], true), 'b3 permissions de root: concede system-status-health');
        $ruta = $llamar('permissions', ['route' => 'system-status-health']);
        $check($ruta['isError'] === false && array_column($ruta['datos']['userTypes'] ?? [], 'code') === [0], 'b4 permissions de system-status-health: solo root', $ruta['texto']);
        $check($llamar('permissions', ['userType' => 9999])['isError'] === true, 'b5 permissions de un tipo que no existe: isError');
        $api = $llamar('openapi', ['path' => '/core/api/publications/publications/list/', 'method' => 'get']);
        $check($api['isError'] === false && is_array($api['datos']['/core/api/publications/publications/list/']['get'] ?? null), 'b6 openapi de una ruta que existe: su operación');
        $check($llamar('openapi', ['path' => '/zz/no-existe/'])['isError'] === true, 'b7 openapi de una que no existe: isError');
        $docs = $llamar('docs_search', ['query' => 'allowed_hosts']);
        $archivos = array_column($docs['datos']['results'] ?? [], 'file');
        $check($docs['isError'] === false && in_array('piecesphp/content/configuration.md', $archivos, true), 'b8 docs_search de «allowed_hosts»: sale configuration.md', implode(', ', $archivos));
        $docs = $llamar('docs_search', ['query' => 'zz-texto-que-no-esta-en-ninguna-guia']);
        $check($docs['isError'] === false && ($docs['datos']['total'] ?? null) === 0, 'b9 docs_search de un texto que no está: ninguno');
        $explica = $llamar('route_explain', ['route' => 'configurations-system-security', 'userType' => 1]);
        $tipo = $explica['datos']['types'][0] ?? [];
        $check($explica['isError'] === false && ($explica['datos']['roles']['symbol'] ?? null) === 'PiecesPHP\\Settings\\Controllers\\SettingsController::ROLES_SECURITY_AND_AI' && ($tipo['granted'] ?? null) === true, 'b10 route_explain de configurations-system-security para el 1: concede por ROLES_SECURITY_AND_AI', mb_substr($explica['texto'], 0, 300));
        $check($llamar('route_explain', ['route' => 'zz-no-existe'])['isError'] === true && ($llamar('route_explain', [])['error']['code'] ?? null) === DevServer::INVALID_PARAMS, 'b11 route_explain de una ruta que no existe: isError; sin route: -32602');
        $usos = $llamar('symbol_uses', ['symbol' => 'PiecesPHP\\Settings\\Controllers\\SettingsController::ROLES_SECURITY_AND_AI']);
        $check($usos['isError'] === false && ($usos['datos']['value'] ?? null) === [0, 1] && count($usos['datos']['routes'] ?? []) >= 1, 'b12 symbol_uses de ROLES_SECURITY_AND_AI: [0, 1] y sus rutas', mb_substr($usos['texto'], 0, 300));
        $check($llamar('symbol_uses', ['symbol' => 'Zz\\NoExiste::NADA'])['isError'] === true, 'b13 symbol_uses de una constante que no existe: isError');
        $tabla = $llamar('table_uses', ['table' => 'pcsphp_users']);
        $check($tabla['isError'] === false && ($tabla['datos']['mappers'] ?? null) === ['PiecesPHP\\UserSystem\\ORM\\UsersModel'] && isset($tabla['datos']['columns']['username']) && ($tabla['datos']['writes']['update'] ?? []) !== [], 'b14 table_uses de pcsphp_users: su mapper UsersModel, sus columnas y quién la actualiza', mb_substr($tabla['texto'], 0, 300));
        $check($llamar('table_uses', ['table' => 'zz_no_existe'])['isError'] === true && ($llamar('table_uses', [])['error']['code'] ?? null) === DevServer::INVALID_PARAMS, 'b15 table_uses de una tabla que no existe: isError; sin table: -32602');
        $escribe = $llamar('writes', ['target' => 'users-login-request']);
        $check($escribe['isError'] === false && ($escribe['datos']['start'] ?? null) === 'PiecesPHP\\UserSystem\\Controllers\\UsersController::login' && ($escribe['datos']['tables']['login_attempts'] ?? []) !== [], 'b16 writes de users-login-request: desde UsersController::login, escribe en login_attempts', mb_substr($escribe['texto'], 0, 300));
        $check($llamar('writes', ['target' => 'zz-no-existe'])['isError'] === true && ($llamar('writes', ['target' => ''])['error']['code'] ?? null) === DevServer::INVALID_PARAMS, 'b17 writes de algo que no es símbolo ni ruta: isError; vacío: -32602');
        $titulo = $llamar('config_option', ['name' => 'title_app']);
        $panel = array_values(array_filter($titulo['datos']['layers'] ?? [], fn (array $capa): bool => ($capa['layer'] ?? null) === 'panel'));
        $check($titulo['isError'] === false && ($titulo['datos']['declared']['source'] ?? null) === 'vivo' && ($panel[0]['applies'] ?? null) === true && array_column($titulo['datos']['layers'] ?? [], 'layer') === ['archivo de claves', 'panel', 'archivos de configuración'] && ($titulo['datos']['reads']['total'] ?? 0) > 0, 'b18 config_option de title_app: declarada en vivo, la capa del panel aplicada y sus lecturas', mb_substr($titulo['texto'], 0, 300));
        //Ninguna clave que lleve un valor, a ninguna profundidad.
        $claves = function (mixed $dato) use (&$claves): array {
            $todas = [];
            foreach (is_array($dato) ? $dato : [] as $clave => $valor) {
                $todas[] = (string) $clave;
                array_push($todas, ...$claves($valor));
            }
            return $todas;
        };
        $clave = $llamar('config_option', ['name' => 'app_key']);
        $conValor = array_values(array_filter($claves($clave['datos']), fn (string $nombre): bool => preg_match('/value|valor|default$|text$/i', $nombre) === 1));
        $check($clave['isError'] === false && ($clave['datos']['secret'] ?? null) === true && ($clave['datos']['defaults'] ?? []) !== [] && $conValor === [], 'b19 config_option de app_key: secreta, con sus sitios de fábrica y sin ningún campo de valor', implode(', ', $conValor));
        $publicaciones = $llamar('module_off', ['constant' => 'PUBLICATIONS_MODULE']);
        $cron = array_values(array_filter($publicaciones['datos']['sites']['items'] ?? [], fn (array $sitio): bool => ($sitio['file'] ?? null) === 'app/core/extensions/cronjobs.php'));
        $tareas = array_filter($cron[0]['contents'] ?? [], fn (array $contenido): bool => ($contenido['kind'] ?? null) === 'tarea programada');
        $check($publicaciones['isError'] === false && ($publicaciones['datos']['switch'] ?? null) === 'PUBLICATIONS_MODULE' && ($publicaciones['datos']['origin']['kind'] ?? null) === 'define' && count($cron) >= 1 && count($tareas) >= 1, 'b20 module_off de PUBLICATIONS_MODULE: su define, y su sitio de app/core/extensions/cronjobs.php con su tarea programada', mb_substr((string) json_encode($cron, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 300));
        //Lo que cuelga del escuchador de SystemApprovalManager: sin el módulo no se registra y el caso no se mide.
        $sinAprobaciones = \Terminal\ConfigConditions::unmet('constant:SYSTEM_APPROVALS_MODULE');
        $checkAprobaciones = function (bool $condition, string $name, string $detail = '') use ($check, $sinAprobaciones): void {
            if ($sinAprobaciones !== null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m " . explode(' ', $name)[0] . ": {$sinAprobaciones}.");
                return;
            }
            $check($condition, $name, $detail);
        };
        //R6b: flow de la acción de editar de Publicaciones llega, por el evento updated, al escuchador de SystemApprovals.
        $flujo = $llamar('flow', ['route' => 'publications-admin-actions-edit']);
        $pasos = array_column((array) ($flujo['datos']['steps'] ?? []), 'id');
        $escuchador = array_filter((array) ($flujo['datos']['steps'] ?? []), fn(mixed $paso): bool => is_array($paso) && ($paso['via']['type'] ?? null) === 'evento' && str_starts_with((string) ($paso['id'] ?? ''), 'app/classes/SystemApprovals/Util/SystemApprovalManager.php:'));
        $checkAprobaciones($flujo['isError'] === false && in_array('PiecesPHP\\Core\\BaseEntityMapper::update', $pasos, true) && $escuchador !== [], 'b23 flow de publications-admin-actions-edit: pasa por BaseEntityMapper::update y, por el evento, por el escuchador de SystemApprovalManager', mb_substr((string) json_encode(array_slice($pasos, 0, 5), \JSON_UNESCAPED_SLASHES), 0, 300));
        $check(($llamar('flow', ['route' => 'publications-admin-list', 'symbol' => '\\get_config'])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && ($llamar('flow', ['route' => 'publications-admin-list', 'depth' => 9])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && $llamar('flow', ['route' => 'zz-no-existe'])['isError'] === true, 'b24 flow con dos entradas o depth fuera de 1..4: -32602; una ruta que no existe: isError');
        $escrituras = $llamar('writes', ['target' => 'publications-admin-actions-edit']);
        $porEvento = [];
        foreach ((array) ($escrituras['datos']['tables'] ?? []) as $filas) {
            foreach ((array) $filas as $fila) {
                if (is_array($fila) && ($fila['through'] ?? null) === 'evento') {
                    $porEvento[] = $fila['at'] ?? null;
                }
            }
        }
        $checkAprobaciones($escrituras['isError'] === false && (int) ($escrituras['datos']['throughEvents'] ?? 0) >= 1 && in_array('app/classes/SystemApprovals/Util/SystemApprovalManager.php:84', $porEvento, true), 'b25 DISCRIMINANTE: writes de la ruta sigue también el evento updated hasta la escritura del escuchador de SystemApprovals', (string) json_encode($porEvento, \JSON_UNESCAPED_SLASHES));
        $sitios = [];
        foreach ((array) ($escrituras['datos']['tables'] ?? []) as $tabla => $filas) {
            foreach ((array) $filas as $fila) {
                $sitios[] = $tabla . '|' . (is_array($fila) ? ($fila['at'] ?? '') . '|' . ($fila['operation'] ?? '') : '');
            }
        }
        $checkAprobaciones(count($sitios) === count(array_unique($sitios)) && count(array_filter($sitios, fn(string $sitio): bool => str_contains($sitio, '|app/classes/SystemApprovals/Util/SystemApprovalManager.php:84|'))) === 1, 'b26 DISCRIMINANTE: writes da cada sitio una vez (la escritura del escuchador, solo por el evento, no además como closure de quien la registra)', (string) json_encode(array_count_values($sitios), \JSON_UNESCAPED_SLASHES));
        $logs = $llamar('module_off', ['module' => 'Logs']);
        $check($logs['isError'] === false && count($logs['datos']['candidates'] ?? []) >= 2 && !isset($logs['datos']['sites']), 'b21 module_off de «Logs», ambiguo: sus candidatos y nada más', $logs['texto']);
        $check($llamar('config_option', ['name' => 'zz_no_existe'])['isError'] === true && ($llamar('config_option', [])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && $llamar('module_off', ['module' => 'ZzNoExiste'])['isError'] === true && ($llamar('module_off', [])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && ($llamar('module_off', ['constant' => 'PUBLICATIONS_MODULE', 'module' => 'Publications'])['error']['code'] ?? null) === DevServer::INVALID_PARAMS, 'b22 config_option y module_off de algo que no existe: isError; sin argumento o module_off con los dos: -32602');
        echoTerminal(' ');

        //─── c · De punta a punta, por bin/mcp ─────────────────────────────────────────────────────────
        echoTerminal('[c] bin/mcp con tres líneas: dos respuestas y nada más');
        $entrada = implode("\n", [
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"zz","version":"0"}}}',
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            '{"jsonrpc":"2.0","id":2,"method":"tools/list"}',
        ]) . "\n";
        $bin = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/bin/mcp';
        $proceso = proc_open([$bin], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos);
        $salida = '';
        $errores = '';
        $codigo = -1;
        if (is_resource($proceso)) {
            //RETORNO-IGNORADO: si no se escribe, bin/mcp no responde y c1 lo dice.
            fwrite($tubos[0], $entrada);
            //RETORNO-IGNORADO: cerrar la entrada es la señal de fin para bin/mcp; un fallo lo verían c1 y c2.
            fclose($tubos[0]);
            $salida = (string) stream_get_contents($tubos[1]);
            $errores = (string) stream_get_contents($tubos[2]);
            //RETORNO-IGNORADO: tubos propios de la prueba, ya leídos.
            fclose($tubos[1]);
            //RETORNO-IGNORADO: tubos propios de la prueba, ya leídos.
            fclose($tubos[2]);
            $codigo = proc_close($proceso);
        }
        $lineas = array_values(array_filter(explode("\n", $salida), fn (string $l): bool => $l !== ''));
        $decodificadas = array_map(fn (string $l): mixed => json_decode($l, true), $lineas);
        $validas = array_filter($decodificadas, fn (mixed $d): bool => is_array($d) && ($d['jsonrpc'] ?? null) === '2.0');
        $check($codigo === 0 && count($lineas) === 2 && count($validas) === 2, 'c1 dos líneas JSON-RPC válidas en la salida', "salida {$codigo}, " . count($lineas) . ' línea(s): ' . mb_substr($salida, 0, 200));
        $check(($decodificadas[0]['id'] ?? null) === 1 && ($decodificadas[1]['id'] ?? null) === 2 && count($decodificadas[1]['result']['tools'] ?? []) === 16, 'c2 la de initialize y la de tools/list, en orden; la notificación, sin respuesta');
        $check($errores === '', 'c3 y nada en la salida de error', mb_substr($errores, 0, 200));

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('bin/mcp (ADR 0075): DevServer::handle() con initialize, la notificación, tools/list, sus herramientas (también table_uses, writes, config_option y module_off del mapa del código) y los errores JSON-RPC; y bin/mcp de punta a punta con tres líneas.')->setEffects([CliActions::EFFECT_FILES])->register();
