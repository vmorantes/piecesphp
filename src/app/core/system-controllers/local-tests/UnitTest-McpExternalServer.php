<?php

//La entrada MCP de los programas externos (ADR 0097, E1): rechazos por HTTP en su orden, claves de API, ExternalServer y
//el freno por IP. La escritura por clave y las reglas de issue() (E2) las prueba UnitTest-McpApiKeysWrite. Crea zz-agente-jsd-ext-* (organizaciones, usuarios, claves, publicaciones, notificaciones) y herramientas zz_jsd_; lo borra todo.
//@areas nucleo
//@areas src/app/classes/PiecesPHP/Mcp/
//@areas src/app/classes/PiecesPHP/Notifications/
//@areas src/app/classes/Publications/
//@requires-module PiecesPHP\Mcp\McpRoutes
//@requires-module Publications\PublicationsRoutes
//@requires-config type:2
//@lane alone aprobaciones pendientes en el arranque

use Documents\DocumentsMcp;
use EventsLog\LogsRoutes;
use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Database\Database;
use PiecesPHP\Core\Mcp\ExternalServer;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Mcp\Controllers\McpExternalController;
use PiecesPHP\Mcp\Mappers\McpApiKeyUsageMapper;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpApiKeysPolicy;
use PiecesPHP\Mcp\McpExternalAccess;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\Mcp\McpRoutes;
use PiecesPHP\Notifications\Mappers\NotificationMapper;
use PiecesPHP\Notifications\NotificationMessage;
use PiecesPHP\Notifications\Notifications;
use PiecesPHP\Notifications\NotificationsLang;
use PiecesPHP\Notifications\NotificationsRoutes;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsMcp;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/mcp-external-server', function ($args) {

    echoTerminal("\e[33m[TEST:McpExternalServer] La entrada MCP externa: claves de API, rechazos en orden, ExternalServer y el freno por IP\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
        return $condition;
    };
    $balance = function () use (&$passed, &$failed): array {
        $total = $passed + $failed;
        echoTerminal(' ');
        echoTerminal($failed === 0
            ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];
    };

    //`base_url` en el terminal es `http://localhost`: la base HTTP sale del entorno o de la matriz, como en las vecinas.
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $database = (new BaseModel())->getDatabase();
    if (!$check($base !== '' && $database instanceof \PDO && McpApiKeys::tableExists(), 'c0 hay base HTTP, conexión y la tabla de claves', $base)) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $relativa = function (string $url) use ($prefijoBase): string {
        $ruta = '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
        return $prefijoBase !== '' && str_starts_with($ruta, $prefijoBase) ? substr($ruta, strlen($prefijoBase)) : $ruta;
    };
    $urlMcp = $base . $relativa((string) get_route(McpExternalController::ROUTE_NAME, [], true));
    $rutaListado = $relativa((string) PublicationsController::routeName('datatables', [], true));

    $http = function (string $metodo, string $url, array $cabeceras, ?string $cuerpo = null): array {
        $handle = \Terminal\TestRun::curlInit();
        $opciones = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $cabeceras,
            CURLOPT_CUSTOMREQUEST => $metodo,
        ];
        if ($cuerpo !== null) {
            $opciones[CURLOPT_POSTFIELDS] = $cuerpo;
        }
        \Terminal\TestRun::curlSetoptArray($handle, $opciones);
        $respuesta = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $tamCabecera = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        $respuesta = is_string($respuesta) ? $respuesta : '';
        $bloques = array_values(array_filter(preg_split('/\r?\n\r?\n/', substr($respuesta, 0, $tamCabecera)) ?: [], fn(string $b): bool => trim($b) !== ''));
        $cabecerasRespuesta = [];
        foreach (array_slice(preg_split('/\r?\n/', (string) end($bloques)) ?: [], 1) as $linea) {
            $partes = explode(':', $linea, 2);
            if (count($partes) === 2) {
                $cabecerasRespuesta[strtolower(trim($partes[0]))] = trim($partes[1]);
            }
        }
        $cuerpoRespuesta = substr($respuesta, $tamCabecera);
        return ['status' => $status, 'headers' => $cabecerasRespuesta, 'body' => $cuerpoRespuesta, 'json' => json_decode($cuerpoRespuesta, true)];
    };
    $json = 'Content-Type: application/json';
    $mensajeLista = '{"jsonrpc":"2.0","id":7,"method":"tools/list"}';
    $mensajeLlamada = fn(string $herramienta, array $argumentos): string => (string) json_encode(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => ['name' => $herramienta, 'arguments' => (object) $argumentos]]);
    $portador = fn(string $clave): string => "Authorization: Bearer {$clave}";
    $postMcp = fn(array $cabeceras, string $cuerpo, string $sufijo = ''): array => $http('POST', $urlMcp . $sufijo, array_merge([$json], $cabeceras), $cuerpo);
    $nombresHttp = fn(array $r): array => array_column(is_array($r['json']['result']['tools'] ?? null) ? $r['json']['result']['tools'] : [], 'name');
    $datosHttp = fn(array $r): mixed => json_decode((string) ($r['json']['result']['content'][0]['text'] ?? ''), true);
    $error = fn(array $r): string => is_string($r['json']['error'] ?? null) ? $r['json']['error'] : '';
    $resumen = fn(array $r): string => "HTTP {$r['status']} · " . mb_substr($r['body'], 0, 160);
    $claveFalsa = fn(): string => McpApiKeys::PREFIX . substr(rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '='), 0, 16) . '_' . bin2hex(random_bytes(32));

    $familia = 'zz-agente-jsd-ext-';
    $sello = bin2hex(random_bytes(3));
    $prefijo = "{$familia}{$sello}";
    $tablaClaves = McpApiKeys::TABLE;
    $tablaIntentos = LoginAttemptsModel::TABLE;
    $maxIntento = (int) $database->query("SELECT COALESCE(MAX(id), 0) FROM `{$tablaIntentos}`")->fetchColumn();
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $patronVia = '%"' . OTPRateLimiter::EXTRA_DATA_VIA . '":"' . McpExternalAccess::VIA . '"%';
    $previas = $database->prepare("SELECT id, `date` FROM `{$tablaIntentos}` WHERE `date` >= DATE_SUB(NOW(), INTERVAL 1 HOUR) AND extraData LIKE ?");
    $previas->execute([$patronVia]);
    $filasPrevias = array_map(fn(array $f): string => "{$f['id']} ({$f['date']})", $previas->fetchAll(\PDO::FETCH_ASSOC));
    echoTerminal('   [INFO] intentos previos de la vía ' . McpExternalAccess::VIA . ' en la última hora (se cuenta desde ellos, no se borran): ' . count($filasPrevias) . ($filasPrevias !== [] ? ' — ' . implode(', ', $filasPrevias) : ''));

    $usuarios = [];
    $organizaciones = [];
    $publicaciones = [];
    $secretos = [];
    $herramientasPrueba = ['zz_jsd_usuarios', 'zz_jsd_escribe', 'zz_jsd_lanza', 'zz_jsd_mira'];
    $corridas = array_fill_keys($herramientasPrueba, 0);
    $vistos = [];
    $secretoExcepcion = 'zz-secreto-de-la-excepcion-' . bin2hex(random_bytes(3));
    $organizacionesEncendido = OrganizationsRoutes::enabled();
    $usuarioAntes = [get_config('current_user'), get_config(ExternalServer::STORED_USER_CONFIG)];
    $rolActual = new \ReflectionProperty(Roles::class, 'currentRole');
    $rolAntes = $rolActual->getValue();
    $remotoAntes = array_key_exists('REMOTE_ADDR', $_SERVER) ? [$_SERVER['REMOTE_ADDR']] : null;
    //La marca global de sesiones vive en un estático de SessionToken: la prueba la cambia solo en este proceso y la repone.
    $marcaGlobal = new \ReflectionProperty(SessionToken::class, 'minimumDateCreated');
    $marcaGlobalAntes = $marcaGlobal->getValue();

    $crearUsuario = function (string $sufijo, int $tipo, ?int $organizacion, int $estado = UsersModel::STATUS_USER_ACTIVE) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: el JWT lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Externo';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = $estado;
        $u->failedAttempts = 0;
        if ($organizacion !== null) {
            $u->organization = $organizacion;
        }
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios[] = (int) $u->id;
        return (int) $u->id;
    };
    $crearOrganizacion = function (string $sufijo, int $estado) use ($prefijo, &$organizaciones): int {
        $o = new OrganizationMapper();
        $o->name = "{$prefijo}-org-{$sufijo}";
        $o->nit = "{$prefijo}-nit-{$sufijo}";
        $o->folder = "{$prefijo}-{$sufijo}";
        $o->status = $estado;
        $o->save();
        $organizaciones[] = (int) $o->id;
        return (int) $o->id;
    };
    $lang = Config::get_default_lang();
    $categoria = (int) ($database->query('SELECT id FROM `' . PublicationCategoryMapper::TABLE . '` ORDER BY id LIMIT 1')->fetchColumn() ?: PublicationCategoryMapper::UNCATEGORIZED_ID);
    $sembrar = function (string $sufijo, int $creador, int $estado = PublicationMapper::ACTIVE) use ($database, $categoria, $prefijo, $lang, &$publicaciones): int {
        $ahora = date('Y-m-d H:i:s');
        $database->prepare('INSERT INTO `' . PublicationMapper::TABLE . '` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, createdBy, status, featured, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?)')
            ->execute(["{$prefijo}-pub-{$sufijo}", '<p>zz contenido</p>', 'zz-', $creador, $categoria, "{$prefijo}/m.jpg", "{$prefijo}/t.jpg", '', "{$prefijo}-pub-{$sufijo}", $ahora, $ahora, $creador, $estado, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $publicaciones[$sufijo] = (int) $database->lastInsertId();
        return $publicaciones[$sufijo];
    };
    $idsClaves = [];
    //issue() la emite su propio dueño (DE12): sin sesión en el proceso, y con la política de la prueba, que deja crear a
    //todos los tipos (aquí se prueba la entrada; las reglas de issue() las prueba mcp-api-keys-write).
    $emitir = function (int $duenio, string $sufijo, array $herramientas) use ($prefijo, &$secretos, &$idsClaves): array {
        $emitida = McpApiKeys::issue($duenio, "{$prefijo}-{$sufijo}", $herramientas, new \DateTimeImmutable('+1 day'));
        $secretos[] = $emitida['key'];
        $idsClaves[] = $emitida['id'];
        return $emitida;
    };
    $ultimoUsoDe = function (int $id) use ($database, $tablaClaves): ?string {
        $consulta = $database->prepare("SELECT lastUsedAt FROM `{$tablaClaves}` WHERE id = ?");
        $consulta->execute([$id]);
        $valor = $consulta->fetchColumn();
        return is_string($valor) ? $valor : null;
    };
    $reciente = fn(?string $fecha): bool => $fecha !== null && abs((int) strtotime($fecha) - time()) <= 60;
    $herramientasDeFila = function (int $id, array $herramientas) use ($database, $tablaClaves): void {
        //issue() no deja meterlas: se escriben en la fila, como haría alguien con acceso a la base.
        $database->prepare("UPDATE `{$tablaClaves}` SET tools = ? WHERE id = ?")->execute([json_encode(array_values($herramientas)), $id]);
    };

    //En proceso: el mensaje, con la fila del dueño y las herramientas que verify() saca de la clave.
    $externo = function (array $clave, string $metodo, array $params = []): ?array {
        $fila = McpExternalAccess::ownerRow((int) $clave['owner']);
        if ($fila === null) {
            return null;
        }
        return ExternalServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $metodo, 'params' => $params], new UserDataPackage((int) $clave['owner']), $fila, $clave['tools'], (int) $clave['id']);
    };
    $nombres = function (?array $r): array {
        $herramientas = $r['result']['tools'] ?? null;
        return is_array($herramientas) ? array_column($herramientas, 'name') : [];
    };
    $llamar = fn(array $clave, string $herramienta, array $argumentos): ?array => $externo($clave, 'tools/call', ['name' => $herramienta, 'arguments' => $argumentos]);
    $datos = fn(?array $r): mixed => json_decode((string) ($r['result']['content'][0]['text'] ?? ''), true);
    $desconocida = fn(?array $r, string $herramienta): bool => json_encode($r) === json_encode(McpProtocol::unknownTool(1, $herramienta));
    $verificada = function (string $clave): array {
        $fila = McpApiKeys::verify($clave);
        return $fila ?? ['id' => 0, 'owner' => 0, 'label' => '', 'tools' => [], 'selector' => ''];
    };
    $contar = function (string $key) use (&$corridas): callable {
        return function () use (&$corridas, $key): array {
            $corridas[$key]++;
            return ['hecho' => $key];
        };
    };
    $esquemaVacio = ['type' => 'object', 'properties' => [], 'additionalProperties' => false];

    $politicaAntes = get_config(McpApiKeysPolicy::CONFIG_NAME);
    try {
        //─── Datos ──────────────────────────────────────────────────────────────────────────────────
        McpToolRegistry::register(new McpTool('zz_jsd_usuarios', 'Zz', 'Zz de prueba', $esquemaVacio, 'users-list', $contar('zz_jsd_usuarios'), McpTool::EFFECT_READ, [McpTool::AUDIENCE_EXTERNAL]));
        McpToolRegistry::register(new McpTool('zz_jsd_escribe', 'Zz', 'Zz de prueba', $esquemaVacio, PublicationsMcp::PERMISSION_ROUTE_LIST, $contar('zz_jsd_escribe'), McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_EXTERNAL]));
        McpToolRegistry::register(new McpTool('zz_jsd_lanza', 'Zz', 'Zz de prueba', $esquemaVacio, PublicationsMcp::PERMISSION_ROUTE_LIST, function (UserDataPackage $u) use (&$vistos, &$corridas, $secretoExcepcion): array {
            $corridas['zz_jsd_lanza']++;
            $vistos['lanza'] = [(int) (get_config('current_user')->id ?? 0), (int) (getLoggedFrameworkUser()->id ?? 0)];
            throw new \RuntimeException($secretoExcepcion);
        }, McpTool::EFFECT_READ, [McpTool::AUDIENCE_EXTERNAL]));
        McpToolRegistry::register(new McpTool('zz_jsd_mira', 'Zz', 'Zz de prueba', $esquemaVacio, PublicationsMcp::PERMISSION_ROUTE_LIST, function (UserDataPackage $u) use (&$corridas): array {
            $corridas['zz_jsd_mira']++;
            return ['current' => (int) (get_config('current_user')->id ?? 0), 'logged' => (int) (getLoggedFrameworkUser()->id ?? 0)];
        }, McpTool::EFFECT_READ, [McpTool::AUDIENCE_EXTERNAL]));
        //Una política guardada solo concede lo que dice (DE20): todos los tipos crean y llevan cualquier herramienta externa.
        $externas = array_keys(array_filter(McpToolRegistry::all(), fn(McpTool $t): bool => $t->servesAudience(McpTool::AUDIENCE_EXTERNAL)));
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => UserTypes::codes(), 'grantable' => array_fill_keys(UserTypes::codes(), $externas)]);

        $global = OrganizationMapper::INITIAL_ID_GLOBAL;
        $orgX = $crearOrganizacion('x', OrganizationMapper::ACTIVE);
        $orgY = $crearOrganizacion('y', OrganizationMapper::ACTIVE);
        $orgZ = $crearOrganizacion('z-inactiva', OrganizationMapper::INACTIVE);
        $ids = [
            'root' => $crearUsuario('root', UsersModel::TYPE_USER_ROOT, $global),
            'autorX' => $crearUsuario('autor-x', UsersModel::TYPE_USER_COMUNICACIONES, $orgX),
            'autorY' => $crearUsuario('autor-y', UsersModel::TYPE_USER_COMUNICACIONES, $orgY),
            //Administrador al emitir; general después, en la fila: un dueño que pierde el permiso de lo que su clave lleva.
            'general' => $crearUsuario('general', UsersModel::TYPE_USER_ADMIN_GRAL, $global),
            'encargado' => $crearUsuario('encargado-x', UsersModel::TYPE_USER_ADMIN_ORG, $orgX),
            //Activos al emitir (issue() no deja emitir para un dueño que no puede usarla): se estropean después, en la fila.
            'inactivo' => $crearUsuario('inactivo', UsersModel::TYPE_USER_COMUNICACIONES, $global),
            'eliminado' => $crearUsuario('eliminado', UsersModel::TYPE_USER_COMUNICACIONES, $global),
            'pendiente' => $crearUsuario('pendiente', UsersModel::TYPE_USER_COMUNICACIONES, $global),
            'bloqueado' => $crearUsuario('bloqueado', UsersModel::TYPE_USER_COMUNICACIONES, $global),
            'orgInactiva' => $crearUsuario('org-inactiva', UsersModel::TYPE_USER_COMUNICACIONES, $global),
            'revocado' => $crearUsuario('revocado', UsersModel::TYPE_USER_COMUNICACIONES, $global),
            'duenioQ10' => $crearUsuario('duenio-q10', UsersModel::TYPE_USER_COMUNICACIONES, $global),
            'emisor' => $crearUsuario('emisor', UsersModel::TYPE_USER_COMUNICACIONES, $global),
            'revocador' => $crearUsuario('revocador', UsersModel::TYPE_USER_COMUNICACIONES, $global),
        ];
        $modeloX = new OrganizationMapper($orgX);
        $modeloX->administrator = $ids['encargado'];
        $modeloX->update();
        $sembrar('x', $ids['autorX']);
        $sembrar('x-borrador', $ids['autorX'], PublicationMapper::DRAFT);
        $sembrar('y', $ids['autorY']);
        $sembrar('root', $ids['root']);

        $buscar = [PublicationsMcp::TOOL_SEARCH];
        $k = [
            'root' => $emitir($ids['root'], 'root', [PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_GET]),
            'revocada' => $emitir($ids['root'], 'revocada', $buscar),
            'caducada' => $emitir($ids['root'], 'caducada', $buscar),
            'soloGet' => $emitir($ids['root'], 'solo-get', [PublicationsMcp::TOOL_GET]),
            'escribe' => $emitir($ids['root'], 'escribe', $buscar),
            'principal' => $emitir($ids['root'], 'principal', ['zz_jsd_mira', 'zz_jsd_lanza']),
            'general' => $emitir($ids['general'], 'general', $buscar),
            'autorX' => $emitir($ids['autorX'], 'autor-x', $buscar),
            'encargado' => $emitir($ids['encargado'], 'encargado', [PublicationsMcp::TOOL_SEARCH]),
            'inactivo' => $emitir($ids['inactivo'], 'inactivo', $buscar),
            'eliminado' => $emitir($ids['eliminado'], 'eliminado', $buscar),
            'pendiente' => $emitir($ids['pendiente'], 'pendiente', $buscar),
            'bloqueado' => $emitir($ids['bloqueado'], 'bloqueado', $buscar),
            'orgInactiva' => $emitir($ids['orgInactiva'], 'org-inactiva', $buscar),
        ];
        $estropear = $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET status = ? WHERE id = ?');
        foreach (['inactivo' => UsersModel::STATUS_USER_INACTIVE, 'eliminado' => UsersModel::STATUS_USER_DELETED, 'pendiente' => UsersModel::STATUS_USER_APPROVED_PENDING, 'bloqueado' => UsersModel::STATUS_USER_ATTEMPTS_BLOCK] as $quien => $estado) {
            $estropear->execute([$estado, $ids[$quien]]);
        }
        $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET organization = ? WHERE id = ?')->execute([$orgZ, $ids['orgInactiva']]);
        $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET type = ? WHERE id = ?')->execute([UsersModel::TYPE_USER_GENERAL, $ids['general']]);
        //issue() no deja dar al encargado una herramienta de users-list, que su tipo no tiene: se escribe en la fila.
        $herramientasDeFila($k['encargado']['id'], [PublicationsMcp::TOOL_SEARCH, 'zz_jsd_usuarios']);
        $revocadaAhora = McpApiKeys::revoke($k['revocada']['id'], $ids['root']);
        //issue() no deja emitir una caducada: se caduca en la fila.
        $database->prepare("UPDATE `{$tablaClaves}` SET expiresAt = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', time() - 3600), $k['caducada']['id']]);
        $herramientasDeFila($k['escribe']['id'], [PublicationsMcp::TOOL_SEARCH, McpRoutes::TOOL_PANEL_FIND, 'zz_jsd_escribe']);
        $check($revocadaAhora && count($secretos) === count($k), 'c1 las claves de la prueba se emiten y una se revoca', count($secretos) . ' claves');
        //notifications_mine (ADR 0102 §4): una clave que la lleva, y una notificación del dueño y otra del centinela.
        $kNotificaciones = null;
        $avisosSembrados = ['duenio' => 0, 'otro' => 0];
        $motivoNotificaciones = '';
        if (NotificationsRoutes::ENABLE) {
            try {
                $kNotificaciones = $emitir($ids['root'], 'notificaciones', [NotificationsRoutes::TOOL_NOTIFICATIONS_MINE]);
            } catch (\InvalidArgumentException $e) {
                $motivoNotificaciones = $e->getMessage();
            }
            $sembrarNotificacion = function (int $usuario) use ($database): int {
                Notifications::notify($usuario, new NotificationMessage(kind: 'zz-jsd-ext', level: NotificationMessage::LEVEL_INFO, langGroup: NotificationsLang::LANG_GROUP, titleKey: 'Notificaciones'));
                $consulta = $database->prepare('SELECT MAX(id) FROM `' . NotificationMapper::TABLE . '` WHERE `user` = ? AND kind = ?');
                $consulta->execute([$usuario, 'zz-jsd-ext']);
                return (int) $consulta->fetchColumn();
            };
            $avisosSembrados = ['duenio' => $sembrarNotificacion($ids['root']), 'otro' => $sembrarNotificacion($ids['general'])];
        }
        $idsNotificaciones = fn(mixed $d): array => array_map(fn(array $i): string => "{$i['source']}:{$i['id']}", is_array($d['page']['items'] ?? null) ? $d['page']['items'] : []);

        //─── Por HTTP ───────────────────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[H] Por HTTP contra la instalación local: ' . $urlMcp);
        $canario = $postMcp([$portador($k['root']['key'])], $mensajeLista);
        $check($canario['status'] === 200 && str_starts_with((string) ($canario['headers']['content-type'] ?? ''), 'application/json') && ($canario['json']['id'] ?? null) === 7 && in_array(PublicationsMcp::TOOL_SEARCH, $nombresHttp($canario), true) && in_array(PublicationsMcp::TOOL_GET, $nombresHttp($canario), true), 'H0 CANARIO: con una clave buena, tools/list responde 200 con las dos de Publicaciones', $resumen($canario));

        echoTerminal('');
        echoTerminal('[1] Toda clave mala, el mismo 401');
        $firma = function (array $r): string {
            $nombresCabeceras = array_keys(array_diff_key($r['headers'], ['date' => true]));
            sort($nombresCabeceras);
            return (string) json_encode([$r['status'], $r['body'], $r['headers']['www-authenticate'] ?? null, $r['headers']['content-type'] ?? null, $nombresCabeceras]);
        };
        $malas = [
            'sin Authorization' => [],
            'mal formada' => ['Authorization: Bearer zz-mal-formada'],
            'otro esquema' => ['Authorization: Basic ' . base64_encode('zz:zz')],
            'selector inexistente' => [$portador($claveFalsa())],
            'verificador malo' => [$portador(McpApiKeys::PREFIX . substr($k['root']['key'], strlen(McpApiKeys::PREFIX), 16) . '_' . bin2hex(random_bytes(32)))],
            'revocada' => [$portador($k['revocada']['key'])],
            'caducada' => [$portador($k['caducada']['key'])],
        ];
        $respuestasMalas = array_map(fn(array $cabeceras): array => $postMcp($cabeceras, $mensajeLista), $malas);
        $referencia = $respuestasMalas['sin Authorization'];
        $check($referencia['status'] === 401 && $error($referencia) === McpExternalController::ERROR_UNAUTHORIZED && ($referencia['headers']['www-authenticate'] ?? null) === 'Bearer', '1a sin Authorization: 401 UNAUTHORIZED con WWW-Authenticate: Bearer', $resumen($referencia));
        $distintas = array_keys(array_filter($respuestasMalas, fn(array $r): bool => $firma($r) !== $firma($referencia)));
        $check($distintas === [], '1b DISCRIMINANTE: mal formada, otro esquema, selector inexistente, verificador malo, revocada y caducada → el MISMO 401 (estado, cuerpo, WWW-Authenticate, tipo y cabeceras)', implode(' | ', array_map(fn(string $c): string => "{$c}: " . $resumen($respuestasMalas[$c]), $distintas)));
        $check(McpApiKeys::verify($k['revocada']['key']) === null && McpApiKeys::verify($k['caducada']['key']) === null && McpApiKeys::verify(null) === null && McpApiKeys::verify('zz') === null, '1c en proceso, verify() da null a la revocada, la caducada, null y una sin forma');

        echoTerminal('');
        echoTerminal('[2] La sesión del panel no vale aquí');
        $jwt = UserSessions::issueToken($ids['root']);
        $cabeceraSesion = SessionToken::headerName() . ": {$jwt}";
        $cookieSesion = 'Cookie: ' . SessionToken::tokenName() . "={$jwt}";
        $conSesion = [
            'JWT sin clave' => [$cabeceraSesion],
            'JWT y clave buena' => [$cabeceraSesion, $portador($k['root']['key'])],
            'cookie sin clave' => [$cookieSesion],
            'cookie y clave buena' => [$cookieSesion, $portador($k['root']['key'])],
        ];
        $noRechazadas = [];
        foreach ($conSesion as $caso => $cabeceras) {
            $r = $postMcp($cabeceras, $mensajeLista);
            if ($r['status'] !== 401 || $error($r) !== McpExternalController::ERROR_SESSION_NOT_ALLOWED || ($r['headers']['www-authenticate'] ?? null) !== 'Bearer' || isset($r['json']['result'])) {
                $noRechazadas[] = "{$caso}: " . $resumen($r);
            }
        }
        $check($noRechazadas === [], '2 DISCRIMINANTE: JWT o cookie de sesión, con o sin clave buena → 401 SESSION_NOT_ALLOWED, sin respuesta JSON-RPC', implode(' | ', $noRechazadas));

        echoTerminal('');
        echoTerminal('[3-6] Consulta, Origin, método y versión');
        $consulta = $postMcp([$portador($k['root']['key'])], $mensajeLista, '?zz=1');
        $check($consulta['status'] === 400 && $error($consulta) === McpExternalController::ERROR_QUERY_NOT_ALLOWED && !isset($consulta['json']['result']), '3 DISCRIMINANTE: con clave buena y ?zz=1 en la dirección → 400 QUERY_NOT_ALLOWED', $resumen($consulta));
        $origenes = ['https://zz-otro-sitio.example', (string) parse_url($base, \PHP_URL_SCHEME) . '://' . (string) parse_url($base, \PHP_URL_HOST)];
        $noFrenados = [];
        foreach ($origenes as $origen) {
            $r = $postMcp([$portador($k['root']['key']), "Origin: {$origen}"], $mensajeLista);
            if ($r['status'] !== 403 || $error($r) !== McpExternalController::ERROR_ORIGIN_NOT_ALLOWED || isset($r['json']['result'])) {
                $noFrenados[] = "{$origen}: " . $resumen($r);
            }
        }
        $check($noFrenados === [], '4 DISCRIMINANTE: con clave buena y cualquier Origin (ajeno o el propio) → 403 ORIGIN_NOT_ALLOWED', implode(' | ', $noFrenados));
        $noPost = [];
        foreach (['GET', 'DELETE', 'PUT'] as $metodo) {
            $r = $http($metodo, $urlMcp, [$portador($k['root']['key'])]);
            if ($r['status'] !== 405 || $error($r) !== McpExternalController::ERROR_METHOD_NOT_ALLOWED || ($r['headers']['allow'] ?? null) !== 'POST') {
                $noPost[] = "{$metodo}: " . $resumen($r);
            }
        }
        $check($noPost === [], '5 GET, DELETE y PUT con clave buena → 405 METHOD_NOT_ALLOWED con Allow: POST', implode(' | ', $noPost));
        $versionMala = $postMcp([$portador($k['root']['key']), McpExternalController::PROTOCOL_VERSION_HEADER . ': 1999-01-01'], $mensajeLista);
        $versionBuena = $postMcp([$portador($k['root']['key']), McpExternalController::PROTOCOL_VERSION_HEADER . ': ' . McpProtocol::PROTOCOL_VERSION], $mensajeLista);
        $check($versionMala['status'] === 400 && $error($versionMala) === McpExternalController::ERROR_UNSUPPORTED_PROTOCOL_VERSION && $versionBuena['status'] === 200 && ($versionBuena['json']['id'] ?? null) === 7, '6 DISCRIMINANTE: MCP-Protocol-Version 1999-01-01 → 400 UNSUPPORTED_PROTOCOL_VERSION; ' . McpProtocol::PROTOCOL_VERSION . ' → 200', $resumen($versionMala) . ' / ' . $resumen($versionBuena));

        echoTerminal('');
        echoTerminal('[7H] Por HTTP, lo del asistente no existe para la clave');
        $listaEscribe = $postMcp([$portador($k['escribe']['key'])], $mensajeLista);
        $panelHttp = $postMcp([$portador($k['escribe']['key'])], $mensajeLlamada(McpRoutes::TOOL_PANEL_FIND, ['query' => 'a']));
        $check($listaEscribe['status'] === 200 && in_array(PublicationsMcp::TOOL_SEARCH, $nombresHttp($listaEscribe), true) && !in_array(McpRoutes::TOOL_PANEL_FIND, $nombresHttp($listaEscribe), true) && ($panelHttp['json']['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && ($panelHttp['json']['error']['message'] ?? null) === McpProtocol::unknownTool(8, McpRoutes::TOOL_PANEL_FIND)['error']['message'], '7H DISCRIMINANTE: con panel_find metido en la fila de la clave, tools/list no la trae y tools/call responde «Herramienta desconocida»', $resumen($listaEscribe) . ' / ' . $resumen($panelHttp));

        echoTerminal('');
        echoTerminal('[21H] Por HTTP, notifications_mine con una clave que la lleva');
        if (!NotificationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 21H: Notificaciones está apagado en esta instalación y no hay notifications_mine.");
        } else {
            $listaNotificaciones = $kNotificaciones !== null ? $postMcp([$portador($kNotificaciones['key'])], $mensajeLista) : null;
            $notificacionesHttp = $kNotificaciones !== null ? $postMcp([$portador($kNotificaciones['key'])], $mensajeLlamada(NotificationsRoutes::TOOL_NOTIFICATIONS_MINE, ['filter' => Notifications::FILTER_ALL, 'limit' => Notifications::MAX_PER_PAGE])) : null;
            $deHttp = $notificacionesHttp !== null ? $idsNotificaciones($datosHttp($notificacionesHttp)) : [];
            $check($listaNotificaciones !== null && $notificacionesHttp !== null && $nombresHttp($listaNotificaciones) === [NotificationsRoutes::TOOL_NOTIFICATIONS_MINE] && ($notificacionesHttp['json']['result']['isError'] ?? null) === false && $avisosSembrados['duenio'] > 0 && $avisosSembrados['otro'] > 0 && in_array("system:{$avisosSembrados['duenio']}", $deHttp, true) && !in_array("system:{$avisosSembrados['otro']}", $deHttp, true), '21H DISCRIMINANTE: con una clave que lleva notifications_mine, tools/list la trae y tools/call devuelve la notificación del dueño y no la de otro usuario (las dos sembradas)', $motivoNotificaciones !== '' ? "issue(): {$motivoNotificaciones}" : ($notificacionesHttp !== null ? $resumen($notificacionesHttp) : 'sin clave'));
        }

        echoTerminal('');
        echoTerminal('[10] Dueño que no puede: el mismo 401');
        $duenios = ['inactivo' => 'inactivo', 'eliminado' => 'eliminado', 'pendiente' => 'pendiente', 'bloqueado' => 'bloqueado (sin estado previo guardado)'];
        if ($organizacionesEncendido) {
            $duenios['orgInactiva'] = 'de una organización inactiva';
        } else {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 10 organización inactiva: Organizaciones está apagado en esta instalación.");
        }
        $aceptados = [];
        foreach ($duenios as $quien => $caso) {
            $r = $postMcp([$portador($k[$quien]['key'])], $mensajeLista);
            if ($firma($r) !== $firma($referencia) || McpApiKeys::verify($k[$quien]['key']) === null || McpExternalAccess::ownerRow($ids[$quien]) !== null) {
                $aceptados[] = "{$caso}: " . $resumen($r);
            }
        }
        $check($aceptados === [], '10 DISCRIMINANTE: con su clave válida, el dueño ' . implode(', ', $duenios) . ' → el mismo 401 de una clave mala; ownerRow() null', implode(' | ', $aceptados));

        echoTerminal('');
        echoTerminal('[15] publications_search por la entrada externa = el listado del panel del dueño');
        $sufijos = array_keys($publicaciones);
        $deTitulos = function (array $titulos) use ($prefijo): array {
            $titulos = array_map(fn($t): string => str_starts_with((string) $t, "{$prefijo}-pub-") ? substr((string) $t, strlen("{$prefijo}-pub-")) : "?{$t}", $titulos);
            sort($titulos);
            return $titulos;
        };
        $listado = function (int $id) use ($http, $base, $rutaListado, $prefijo, $sufijos): array {
            $r = $http('GET', $base . $rutaListado . '?draw=1&start=0&length=100&search[value]=' . rawurlencode($prefijo), [SessionToken::headerName() . ': ' . UserSessions::issueToken($id), 'X-Requested-With: XMLHttpRequest']);
            $vistas = array_values(array_filter($sufijos, fn(string $s): bool => preg_match('/' . preg_quote("{$prefijo}-pub-{$s}", '/') . '(?![a-z-])/', $r['body']) === 1));
            sort($vistas);
            return ['status' => $r['status'], 'vistas' => $vistas];
        };
        $porClave = function (string $clave) use ($postMcp, $portador, $mensajeLlamada, $datosHttp, $prefijo, $deTitulos): array {
            $r = $postMcp([$portador($clave)], $mensajeLlamada(PublicationsMcp::TOOL_SEARCH, ['query' => $prefijo, 'limit' => PublicationsMcp::SEARCH_LIMIT_MAX]));
            $d = $datosHttp($r);
            return ['status' => $r['status'], 'isError' => $r['json']['result']['isError'] ?? null, 'vistas' => $deTitulos(array_column(is_array($d) ? (array) ($d['items'] ?? []) : [], 'title'))];
        };
        $porDuenio = [];
        foreach (['root' => 'root', 'autorX' => 'comunicaciones de X'] as $quien => $caso) {
            $l = $listado($ids[$quien]);
            $e = $porClave($k[$quien]['key']);
            $porDuenio[$quien] = $e['vistas'];
            $check($l['status'] === 200 && $e['status'] === 200 && $e['isError'] === false && $e['vistas'] !== [] && $e['vistas'] === $l['vistas'], "15 {$caso}: la entrada externa devuelve lo mismo que su listado del panel, y no es vacío", "listado HTTP {$l['status']} [" . implode(',', $l['vistas']) . "] · externa HTTP {$e['status']} [" . implode(',', $e['vistas']) . ']');
        }
        $check(array_diff($porDuenio['autorX'], $porDuenio['root']) === [] && count($porDuenio['root']) > count($porDuenio['autorX']), '15c DISCRIMINANTE: los dos dueños ven conjuntos distintos (root más que comunicaciones de X)', (string) json_encode($porDuenio));
        if ($organizacionesEncendido) {
            $check($porDuenio['autorX'] === ['x', 'x-borrador'], '15d comunicaciones de X ve justo lo de su organización', implode(',', $porDuenio['autorX']));
        }
        $encargadoHttp = $postMcp([$portador($k['encargado']['key'])], $mensajeLista);
        $check($encargadoHttp['status'] === 200 && in_array(PublicationsMcp::TOOL_SEARCH, $nombresHttp($encargadoHttp), true), '12H el encargado, por HTTP, ve publications_search (de su tipo base)', $resumen($encargadoHttp));

        echoTerminal('');
        echoTerminal('[18H] Por HTTP, el uso se anota solo si la petición se sirve');
        $database->prepare("UPDATE `{$tablaClaves}` SET lastUsedAt = NULL, lastUsedIp = NULL WHERE id IN (?, ?)")->execute([$k['root']['id'], $k['inactivo']['id']]);
        $servida = $postMcp([$portador($k['root']['key'])], $mensajeLista);
        $rechazada = $postMcp([$portador($k['inactivo']['key'])], $mensajeLista);
        $usoServida = $ultimoUsoDe($k['root']['id']);
        $usoRechazada = $ultimoUsoDe($k['inactivo']['id']);
        $check($servida['status'] === 200 && $reciente($usoServida) && $rechazada['status'] === 401 && $usoRechazada === null, '18H DISCRIMINANTE: una petición servida anota lastUsedAt; una con la clave de un dueño inactivo (401), no', 'servida HTTP ' . $servida['status'] . ' → ' . ($usoServida ?? 'NULL') . ' · rechazada HTTP ' . $rechazada['status'] . ' → ' . ($usoRechazada ?? 'NULL'));

        echoTerminal('');
        echoTerminal('[19] Cerrar las sesiones del dueño revoca las claves emitidas antes');
        $k19Antes = $emitir($ids['revocado'], 'revocado-antes', $buscar);
        $antesDeCerrar = $postMcp([$portador($k19Antes['key'])], $mensajeLista);
        $cerradas = (new UsersModel())->revokeSessions($ids['revocado']);
        $consultaMarca = $database->prepare('SELECT sessionsValidFrom FROM `' . UsersModel::TABLE . '` WHERE id = ?');
        $consultaMarca->execute([$ids['revocado']]);
        $marcaDuenio = (string) $consultaMarca->fetchColumn();
        $trasCerrar = $postMcp([$portador($k19Antes['key'])], $mensajeLista);
        //La regla es «<=»: la clave nueva tiene que nacer en un segundo posterior a la marca.
        $limite = microtime(true) + 3;
        while (time() <= (int) strtotime($marcaDuenio) && microtime(true) < $limite) {
            usleep(100000);
        }
        $k19Despues = $emitir($ids['revocado'], 'revocado-despues', $buscar);
        $trasEmitir = $postMcp([$portador($k19Despues['key'])], $mensajeLista);
        $check($antesDeCerrar['status'] === 200 && $cerradas && $marcaDuenio !== '', '19.0 CANARIO: la clave valía antes y revokeSessions() fija sessionsValidFrom del dueño', $resumen($antesDeCerrar) . " · marca {$marcaDuenio}");
        $check($firma($trasCerrar) === $firma($referencia), '19a DISCRIMINANTE: tras cerrar las sesiones del dueño, su clave de antes da el 401 único', $resumen($trasCerrar));
        $check($trasEmitir['status'] === 200 && ($trasEmitir['json']['id'] ?? null) === 7, '19b una clave emitida después de la marca sigue valiendo', $resumen($trasEmitir));
        $verificadaDespues = $verificada($k19Despues['key']);
        $filaRevocado = McpExternalAccess::ownerRow($ids['revocado']);
        $valeSinGlobal = $filaRevocado !== null && McpExternalAccess::keyOutlivesRevocations($filaRevocado, $verificadaDespues['createdAt'] ?? null);
        SessionToken::setMinimumDateCreated(new \DateTime('@' . (int) ($verificadaDespues['createdAt'] ?? 0)));
        $valeConGlobal = $filaRevocado !== null && McpExternalAccess::keyOutlivesRevocations($filaRevocado, $verificadaDespues['createdAt'] ?? null);
        $marcaGlobal->setValue(null, $marcaGlobalAntes);
        $check($valeSinGlobal && !$valeConGlobal && $marcaGlobal->getValue() === $marcaGlobalAntes, '19c DISCRIMINANTE: en proceso, con la marca global en el segundo de la clave, keyOutlivesRevocations() la niega; sin ella, la acepta (la marca se repone)', 'sin global ' . var_export($valeSinGlobal, true) . ', con global ' . var_export($valeConGlobal, true));

        echoTerminal('');
        echoTerminal('[Q] Los topes de uso de cada clave');
        $tablaUso = McpApiKeys::USAGE_TABLE;
        $filasUso = function (int $id) use ($database, $tablaUso): array {
            $consulta = $database->prepare("SELECT period, periodStart, calls FROM `{$tablaUso}` WHERE keyId = ? ORDER BY period, periodStart");
            $consulta->execute([$id]);
            return array_map(fn(array $f): array => ['period' => (string) $f['period'], 'periodStart' => (string) $f['periodStart'], 'calls' => (int) $f['calls']], $consulta->fetchAll(\PDO::FETCH_ASSOC));
        };
        $sumaUso = function () use ($database, $tablaUso, &$idsClaves): int {
            if ($idsClaves === []) {
                return 0;
            }
            $consulta = $database->prepare("SELECT COALESCE(SUM(calls), 0) FROM `{$tablaUso}` WHERE keyId IN (" . implode(', ', array_fill(0, count($idsClaves), '?')) . ')');
            $consulta->execute($idsClaves);
            return (int) $consulta->fetchColumn();
        };
        $sembrarUso = function (int $id, string $periodo, int $llamadas) use ($database, $tablaUso): int {
            //La fila la crea la petición anterior (con la hora de Apache); aquí solo se le cambia la cuenta.
            $cambio = $database->prepare("UPDATE `{$tablaUso}` SET calls = ? WHERE keyId = ? AND period = ?");
            $cambio->execute([$llamadas, $id, $periodo]);
            return $cambio->rowCount();
        };
        $buscarExterno = $mensajeLlamada(PublicationsMcp::TOOL_SEARCH, ['query' => $prefijo]);
        $kQ1 = $emitir($ids['root'], 'q1', $buscar);
        $kQ2 = $emitir($ids['root'], 'q2', $buscar);
        $kQ3 = $emitir($ids['root'], 'q3', $buscar);
        //Q1 y Q2 tienen que caer en el mismo minuto que la siembra: si quedan menos de 10 s, se espera al siguiente.
        $limiteEspera = microtime(true) + 12;
        while (time() % 60 >= 50 && microtime(true) < $limiteEspera) {
            usleep(200000);
        }
        $primeraQ1 = $postMcp([$portador($kQ1['key'])], $buscarExterno);
        $sembradas = $sembrarUso($kQ1['id'], McpApiKeyUsageMapper::PERIOD_MINUTE, McpApiKeys::MAX_CALLS_PER_MINUTE);
        $database->prepare("UPDATE `{$tablaClaves}` SET lastUsedAt = NULL WHERE id = ?")->execute([$kQ1['id']]);
        $usoQ1Antes = $filasUso($kQ1['id']);
        $rechazoMinuto = $postMcp([$portador($kQ1['key'])], $buscarExterno);
        $usoQ1Despues = $filasUso($kQ1['id']);
        $otraDelDuenio = $postMcp([$portador($kQ2['key'])], $buscarExterno);
        $retryMinuto = (int) ($rechazoMinuto['headers']['retry-after'] ?? 0);
        $check($primeraQ1['status'] === 200 && $sembradas === 1 && count($usoQ1Antes) === 2, 'Q1.0 CANARIO: la primera petición se sirve y crea sus dos filas de uso; la de minuto se siembra con ' . McpApiKeys::MAX_CALLS_PER_MINUTE, $resumen($primeraQ1) . ' · ' . (string) json_encode($usoQ1Antes));
        $check($rechazoMinuto['status'] === 429 && $error($rechazoMinuto) === McpExternalController::ERROR_QUOTA_EXCEEDED && $retryMinuto >= 1 && $retryMinuto <= 60 && !isset($rechazoMinuto['json']['result']) && !isset($rechazoMinuto['json']['jsonrpc']) && $ultimoUsoDe($kQ1['id']) === null, 'Q1 DISCRIMINANTE: con ' . McpApiKeys::MAX_CALLS_PER_MINUTE . ' en el minuto, la siguiente da 429 QUOTA_EXCEEDED con Retry-After entre 1 y 60, sin respuesta JSON-RPC ni uso anotado', $resumen($rechazoMinuto) . " · Retry-After {$retryMinuto}");
        $check($otraDelDuenio['status'] === 200 && ($otraDelDuenio['json']['result']['isError'] ?? null) === false, 'Q2 DISCRIMINANTE: otra clave del mismo dueño, en ese mismo minuto, se sirve', $resumen($otraDelDuenio));

        $primeraQ3 = $postMcp([$portador($kQ3['key'])], $buscarExterno);
        $sembradasDia = $sembrarUso($kQ3['id'], McpApiKeyUsageMapper::PERIOD_DAY, McpApiKeys::MAX_CALLS_PER_DAY);
        $usoQ3Antes = $filasUso($kQ3['id']);
        $rechazoDia = $postMcp([$portador($kQ3['key'])], $buscarExterno);
        $usoQ3Despues = $filasUso($kQ3['id']);
        $inicioDia = array_values(array_filter($usoQ3Antes, fn(array $f): bool => $f['period'] === McpApiKeyUsageMapper::PERIOD_DAY))[0]['periodStart'] ?? '';
        $hastaMedianoche = (int) strtotime('+1 day', (int) strtotime($inicioDia)) - time();
        $retryDia = (int) ($rechazoDia['headers']['retry-after'] ?? 0);
        $check($primeraQ3['status'] === 200 && $sembradasDia === 1 && $inicioDia !== '', 'Q3.0 CANARIO: la primera se sirve y la fila del día se siembra con ' . McpApiKeys::MAX_CALLS_PER_DAY, $resumen($primeraQ3) . " · día {$inicioDia}");
        $check($rechazoDia['status'] === 429 && $error($rechazoDia) === McpExternalController::ERROR_QUOTA_EXCEEDED && abs($retryDia - $hastaMedianoche) <= 5 && !isset($rechazoDia['json']['result']), 'Q3 DISCRIMINANTE: con ' . McpApiKeys::MAX_CALLS_PER_DAY . ' en el día, la siguiente da 429 QUOTA_EXCEEDED con Retry-After hasta medianoche (±5 s)', $resumen($rechazoDia) . " · Retry-After {$retryDia}, esperado {$hastaMedianoche}");
        $check($usoQ1Despues === $usoQ1Antes && $usoQ3Despues === $usoQ3Antes, 'Q4 DISCRIMINANTE: las rechazadas por cuota no suman: calls sigue igual en las dos filas de cada clave', (string) json_encode([$usoQ1Antes, $usoQ1Despues, $usoQ3Antes, $usoQ3Despues]));

        $sumaAntesMala = $sumaUso();
        $mala = $postMcp([$portador(McpApiKeys::PREFIX . substr($kQ2['key'], strlen(McpApiKeys::PREFIX), 16) . '_' . bin2hex(random_bytes(32)))], $buscarExterno);
        $sumaDespuesMala = $sumaUso();
        $check($firma($mala) === $firma($referencia) && $sumaDespuesMala === $sumaAntesMala && $sumaAntesMala > 0, 'Q5 DISCRIMINANTE: una clave mala (selector de otra buena) da el 401 único y no suma en ninguna clave', $resumen($mala) . " · suma {$sumaAntesMala} → {$sumaDespuesMala}");

        $notificacion = $postMcp([$portador($k['root']['key'])], '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $check($notificacion['status'] === 202 && !array_key_exists('content-type', $notificacion['headers']) && $notificacion['body'] === '', 'Q8 DISCRIMINANTE: una notificación, por HTTP, da 202 sin cuerpo y SIN cabecera Content-Type', 'HTTP ' . $notificacion['status'] . ' · cabeceras ' . implode(',', array_keys($notificacion['headers'])));

        //Q6: filas viejas y actuales de una clave propia; pruneUsage() es global y solo borra lo pasado de fecha.
        $kQ6 = $emitir($ids['root'], 'q6', $buscar);
        $ahora = time();
        $viejas = [
            [McpApiKeyUsageMapper::PERIOD_MINUTE, date('Y-m-d H:i:00', $ahora - McpApiKeys::USAGE_KEEP_MINUTE_SECONDS - 3600)],
            [McpApiKeyUsageMapper::PERIOD_DAY, date('Y-m-d 00:00:00', (int) strtotime('-' . (McpApiKeys::USAGE_KEEP_DAY_DAYS + 1) . ' days', $ahora))],
            [McpApiKeyUsageMapper::PERIOD_MINUTE, date('Y-m-d H:i:s', $ahora - $ahora % 60)],
            [McpApiKeyUsageMapper::PERIOD_DAY, date('Y-m-d 00:00:00', $ahora)],
        ];
        foreach ($viejas as [$periodo, $inicio]) {
            $database->prepare("INSERT INTO `{$tablaUso}` (keyId, period, periodStart, calls) VALUES (?, ?, ?, 1)")->execute([$kQ6['id'], $periodo, $inicio]);
        }
        $podadas = McpApiKeys::pruneUsage($ahora);
        $quedanQ6 = array_map(fn(array $f): string => "{$f['period']} {$f['periodStart']}", $filasUso($kQ6['id']));
        $esperadasQ6 = ["{$viejas[3][0]} {$viejas[3][1]}", "{$viejas[2][0]} {$viejas[2][1]}"];
        sort($quedanQ6);
        sort($esperadasQ6);
        $check($podadas >= 2 && $quedanQ6 === $esperadasQ6, 'Q6 DISCRIMINANTE: pruneUsage() borra la fila de minuto de hace más de un día y la de día de hace más de ' . McpApiKeys::USAGE_KEEP_DAY_DAYS . ' días, y deja las actuales', "podadas {$podadas} · quedan " . implode(' | ', $quedanQ6));

        $kQ7 = $emitir($ids['root'], 'q7', $buscar);
        $cuotaQ7 = McpApiKeys::consumeQuota($kQ7['id']);
        $filasQ7Antes = count($filasUso($kQ7['id']));
        $database->prepare("DELETE FROM `{$tablaClaves}` WHERE id = ?")->execute([$kQ7['id']]);
        $filasQ7Despues = count($filasUso($kQ7['id']));
        $check($cuotaQ7 === null && $filasQ7Antes === 2 && $filasQ7Despues === 0, 'Q7 borrar una clave borra sus filas de uso (ON DELETE CASCADE)', "filas {$filasQ7Antes} → {$filasQ7Despues}");

        //Q9: un doble de la conexión (SQLite en memoria, sin information_schema) hace fallar la consulta sin tocar la base.
        $pool = new \ReflectionProperty(ActiveRecordModel::class, 'db');
        $poolAntes = $pool->getValue();
        $memoEstado = new \ReflectionProperty(McpApiKeys::class, 'tableStateMemo');
        $memoAntes = $memoEstado->getValue();
        $avisoUso = SystemAlertRegistry::get('mcp-api-key-usage-sin-tabla');
        $avisoClaves = SystemAlertRegistry::get('mcp-api-keys-sin-tabla');
        $estadoUso = 'sin medir';
        $estadoClaves = 'sin medir';
        $avisosConError = [];
        try {
            $doble = new Database('sqlite::memory:');
            $pool->setValue(null, array_map(fn($conexion) => $doble, is_array($poolAntes) ? $poolAntes : []));
            $memoEstado->setValue(null, []);
            $estadoUso = McpApiKeys::tableState(McpApiKeys::USAGE_TABLE);
            $estadoClaves = McpApiKeys::tableState(McpApiKeys::TABLE);
            $memoEstado->setValue(null, []);
            $avisosConError = [$avisoUso?->evaluateActive(), $avisoClaves?->evaluateActive()];
        } finally {
            $pool->setValue(null, $poolAntes);
            $memoEstado->setValue(null, []);
        }
        $estadoReal = McpApiKeys::tableState(McpApiKeys::USAGE_TABLE);
        $memoEstado->setValue(null, $memoAntes);
        $check($estadoUso === null && $estadoClaves === null && $avisosConError === [false, false] && $estadoReal === true, 'Q9 DISCRIMINANTE: con la consulta fallando, tableState() da null (no false) y los avisos «sin tabla» no saltan; con la base de verdad, true', (string) json_encode(['uso' => $estadoUso, 'claves' => $estadoClaves, 'avisos' => $avisosConError, 'real' => $estadoReal]));

        //Q10: el emisor y el que revoca se borran de verdad. issue() ya no emite para otro (DE12): el emisor ajeno se pone en
        //la fila, como una clave de antes o escrita en la base, para seguir probando la clave foránea de createdBy.
        $kQ10 = $emitir($ids['duenioQ10'], 'q10', $buscar);
        $database->prepare("UPDATE `{$tablaClaves}` SET createdBy = ? WHERE id = ?")->execute([$ids['emisor'], $kQ10['id']]);
        $kQ10r = $emitir($ids['duenioQ10'], 'q10-revocada', $buscar);
        $revocadaQ10 = McpApiKeys::revoke($kQ10r['id'], $ids['revocador']);
        $borrarUsuario = function (int $id) use ($database): void {
            $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
            $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
            $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$id]);
        };
        $borrarUsuario($ids['emisor']);
        $borrarUsuario($ids['revocador']);
        $filaQ10 = $database->query("SELECT id, createdBy, revokedBy, revokedAt FROM `{$tablaClaves}` WHERE id IN (" . (int) $kQ10['id'] . ', ' . (int) $kQ10r['id'] . ')')->fetchAll(\PDO::FETCH_ASSOC);
        $porId = array_column($filaQ10, null, 'id');
        $sigueQ10 = $postMcp([$portador($kQ10['key'])], $mensajeLista);
        $check($revocadaQ10 && array_key_exists($kQ10['id'], $porId) && $porId[$kQ10['id']]['createdBy'] === null && McpApiKeys::verify($kQ10['key']) !== null && $sigueQ10['status'] === 200, 'Q10a borrar de verdad al emisor (puesto en la fila) de la clave de otro usuario deja createdBy nulo, y la clave sigue valiendo (200)', (string) json_encode($filaQ10) . ' · ' . $resumen($sigueQ10));
        $check(array_key_exists($kQ10r['id'], $porId) && $porId[$kQ10r['id']]['revokedBy'] === null && $porId[$kQ10r['id']]['revokedAt'] !== null && McpApiKeys::verify($kQ10r['key']) === null, 'Q10b borrar a quien revocó deja revokedBy nulo; la clave sigue existiendo y sigue revocada', (string) json_encode($porId[$kQ10r['id']] ?? null));

        echoTerminal('');
        echoTerminal('[13] El freno por IP: 20 fallos en una hora');
        $ipLocal = (string) $database->query("SELECT ip FROM `{$tablaIntentos}` WHERE id > {$maxIntento} AND extraData LIKE " . $database->quote($patronVia) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $pasos = [];
        $frenada = null;
        for ($i = 0; $i < McpExternalAccess::MAX_FAILURES_PER_IP_PER_HOUR + 5 && $ipLocal !== ''; $i++) {
            $hasta19 = OTPRateLimiter::ipSendLimitReached(McpExternalAccess::VIA, $ipLocal, McpExternalAccess::MAX_FAILURES_PER_IP_PER_HOUR - 1);
            $hasta20 = OTPRateLimiter::ipSendLimitReached(McpExternalAccess::VIA, $ipLocal, McpExternalAccess::MAX_FAILURES_PER_IP_PER_HOUR);
            $r = $postMcp([$portador($claveFalsa())], $mensajeLista);
            $pasos[] = ['status' => $r['status'], '19' => $hasta19, '20' => $hasta20];
            if ($r['status'] === 429) {
                $frenada = $r;
                break;
            }
        }
        $ultimo = count($pasos) - 1;
        $antesDelFreno = array_slice($pasos, 0, max(0, $ultimo));
        $check($ipLocal !== '' && $frenada !== null && $ultimo >= 1 && $pasos[$ultimo]['20'] && !$pasos[$ultimo - 1]['20'] && $pasos[$ultimo - 1]['19'] && array_filter($antesDelFreno, fn(array $p): bool => $p['status'] !== 401) === [], '13a DISCRIMINANTE: el 429 llega justo cuando la IP suma 20 fallos; con 19, aún 401', "IP {$ipLocal} · " . (string) json_encode($pasos));
        $check($frenada !== null && ($frenada['headers']['retry-after'] ?? null) === (string) McpExternalAccess::LOCK_RETRY_SECONDS && ($frenada['json']['error'] ?? null) === OTPRateLimiter::ERROR_TOO_MANY_ATTEMPTS, '13b el 429 trae Retry-After: ' . McpExternalAccess::LOCK_RETRY_SECONDS . ' y TOO_MANY_ATTEMPTS', $frenada !== null ? $resumen($frenada) . ' · Retry-After ' . ($frenada['headers']['retry-after'] ?? '-') : 'sin 429');
        $filasVia = fn(): int => (int) $database->query("SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE id > {$maxIntento} AND extraData LIKE " . $database->quote($patronVia))->fetchColumn();
        $filasAntes = $filasVia();
        $otroFallo = $postMcp([$portador($claveFalsa())], $mensajeLista);
        $filasTrasFallo = $filasVia();
        $check($otroFallo['status'] === 429 && ($otroFallo['headers']['retry-after'] ?? null) === (string) McpExternalAccess::LOCK_RETRY_SECONDS && $filasTrasFallo === $filasAntes, 'A-V2 DISCRIMINANTE: con la IP ya frenada, otro fallo da 429 y NO añade filas a login_attempts', "HTTP {$otroFallo['status']} · filas de la vía {$filasAntes} → {$filasTrasFallo}");
        $buenaFrenada = $postMcp([$portador($k['root']['key'])], $mensajeLista);
        $filasTrasBuena = $filasVia();
        $check($buenaFrenada['status'] === 200 && ($buenaFrenada['json']['id'] ?? null) === 7 && in_array(PublicationsMcp::TOOL_SEARCH, $nombresHttp($buenaFrenada), true) && $filasTrasBuena === $filasTrasFallo, '13c DISCRIMINANTE: con la IP frenada, una clave buena con dueño válido se sirve (200, tools/list) y no cuenta como fallo', $resumen($buenaFrenada) . " · filas {$filasTrasFallo} → {$filasTrasBuena}");
        $_SERVER['REMOTE_ADDR'] = $ipLocal;
        $localFrenada = McpExternalAccess::ipLocked();
        $_SERVER['REMOTE_ADDR'] = '198.51.100.23';
        $otraFrenada = McpExternalAccess::ipLocked();
        $check($localFrenada && !$otraFrenada, '13d DISCRIMINANTE: en proceso, McpExternalAccess::ipLocked() frena la IP local y no otra (198.51.100.23): una clave mala desde esa otra IP va al 401', 'local ' . var_export($localFrenada, true) . ', otra ' . var_export($otraFrenada, true));
        if ($remotoAntes === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $remotoAntes[0];
        }

        $intentosVia = (int) $database->query("SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE id > {$maxIntento} AND extraData LIKE " . $database->quote($patronVia))->fetchColumn();
        $conNombre = (int) $database->query("SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE id > {$maxIntento} AND extraData LIKE " . $database->quote($patronVia) . " AND usernameAttempt IS NOT NULL AND usernameAttempt <> ''")->fetchColumn();
        $check($intentosVia > 0 && $conNombre === 0, "R4 DISCRIMINANTE: los {$intentosVia} fallos anotados de la vía llevan usernameAttempt vacío (nada de la clave)", "{$conNombre} con usernameAttempt");

        //─── En proceso ─────────────────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[7-12] ExternalServer en proceso, con lo que verify() saca de cada clave');
        $centinela = (object) ['id' => $ids['general']];
        set_config('current_user', $centinela);
        set_config(ExternalServer::STORED_USER_CONFIG, null);
        $guardadoCentinela = getLoggedFrameworkUser(true);
        Roles::setCurrentRole(UsersModel::TYPE_USER_GENERAL);
        $rolCentinela = Roles::getCurrentRole();

        $escribe = $verificada($k['escribe']['key']);
        $check(in_array(McpRoutes::TOOL_PANEL_FIND, $escribe['tools'], true) && in_array('zz_jsd_escribe', $escribe['tools'], true), '7.0 CANARIO: verify() devuelve las herramientas metidas en la fila (panel_find y zz_jsd_escribe)', implode(',', $escribe['tools']));
        $listaEscribeProceso = $nombres($externo($escribe, 'tools/list'));
        $check(!in_array(McpRoutes::TOOL_PANEL_FIND, $listaEscribeProceso, true) && $desconocida($llamar($escribe, McpRoutes::TOOL_PANEL_FIND, ['query' => 'a']), McpRoutes::TOOL_PANEL_FIND) && in_array(PublicationsMcp::TOOL_SEARCH, $listaEscribeProceso, true), '7 DISCRIMINANTE: panel_find (solo del asistente) no sale en tools/list y tools/call responde igual que una que no existe', implode(',', $listaEscribeProceso));

        $soloGet = $verificada($k['soloGet']['key']);
        $check($nombres($externo($soloGet, 'tools/list')) === [PublicationsMcp::TOOL_GET] && $desconocida($llamar($soloGet, PublicationsMcp::TOOL_SEARCH, ['query' => 'a']), PublicationsMcp::TOOL_SEARCH) && ($llamar($soloGet, PublicationsMcp::TOOL_GET, ['id' => $publicaciones['root']])['result']['isError'] ?? null) === false, '8 DISCRIMINANTE: una clave con solo publications_get: tools/list trae solo esa, publications_search es desconocida y publications_get responde', implode(',', $nombres($externo($soloGet, 'tools/list'))));

        $general = $verificada($k['general']['key']);
        $check($general['owner'] === $ids['general'] && McpExternalAccess::ownerRow($ids['general']) !== null && !Roles::hasPermissions(PublicationsMcp::PERMISSION_ROUTE_LIST, UsersModel::TYPE_USER_GENERAL, true), '9.0 CANARIO: la clave del general vale, su dueño pasa y su tipo no tiene la ruta del listado');
        $check($nombres($externo($general, 'tools/list')) === [] && $desconocida($llamar($general, PublicationsMcp::TOOL_SEARCH, ['query' => 'a']), PublicationsMcp::TOOL_SEARCH), '9 DISCRIMINANTE: sin el permiso de la ruta, publications_search no se lista y es desconocida aunque esté en la clave', implode(',', $nombres($externo($general, 'tools/list'))));

        //La llamada va antes del check: dentro del && no se haría si la lista ya falla, y su función no correría nunca.
        $llamadaEscribe = $llamar($escribe, 'zz_jsd_escribe', []);
        $check(!in_array('zz_jsd_escribe', $listaEscribeProceso, true) && $desconocida($llamadaEscribe, 'zz_jsd_escribe') && $corridas['zz_jsd_escribe'] === 0, '11 DISCRIMINANTE: una write que no es puerta, marcada externa y metida en la fila de la clave, ni se lista ni se ejecuta (desconocida; su función no corre)', 'corridas: ' . $corridas['zz_jsd_escribe']);

        if (!$organizacionesEncendido) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 12: Organizaciones está apagado en esta instalación y no hay encargado.");
        } else {
            $encargado = $verificada($k['encargado']['key']);
            $check(OrganizationMapper::grantsAdministratorPermissions($ids['encargado'], new OrganizationMapper($orgX)) && !Roles::hasPermissions('users-list', UsersModel::TYPE_USER_ADMIN_ORG, true) && in_array('users-list', OrganizationMapper::PERMISSIONS_ON_ADMINISTRATOR, true) && in_array('zz_jsd_usuarios', $encargado['tools'], true), '12.0 CANARIO: es el encargado de X, users-list es de PERMISSIONS_ON_ADMINISTRATOR y no de su tipo, y la clave la trae');
            $rootUsuarios = ExternalServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], new UserDataPackage($ids['root']), McpExternalAccess::ownerRow($ids['root']) ?? new \stdClass(), ['zz_jsd_usuarios'], $k['root']['id']);
            $listaEncargado = $nombres($externo($encargado, 'tools/list'));
            $check($listaEncargado === [PublicationsMcp::TOOL_SEARCH] && $desconocida($llamar($encargado, 'zz_jsd_usuarios', []), 'zz_jsd_usuarios') && $corridas['zz_jsd_usuarios'] === 0 && $nombres($rootUsuarios) === ['zz_jsd_usuarios'], '12 DISCRIMINANTE: el encargado ve lo de su tipo base (publications_search) y no una herramienta de users-list; root sí la ve', implode(',', $listaEncargado));
        }

        echoTerminal('');
        echoTerminal('[16] El principal vuelve a lo de antes');
        $principal = $verificada($k['principal']['key']);
        $mira = $llamar($principal, 'zz_jsd_mira', []);
        $restaurado = fn(): bool => get_config('current_user') === $centinela && get_config(ExternalServer::STORED_USER_CONFIG) === $guardadoCentinela && (int) (getLoggedFrameworkUser()->id ?? 0) === $ids['general'] && Roles::getCurrentRole() === $rolCentinela;
        $check(($mira['result']['isError'] ?? null) === false && $datos($mira) === ['current' => $ids['root'], 'logged' => $ids['root']], '16a durante la llamada, el usuario actual es el dueño (current_user y getLoggedFrameworkUser)', (string) json_encode($datos($mira)));
        $check($restaurado(), '16b DISCRIMINANTE: tras la llamada, current_user, el usuario guardado y el rol son los de antes', 'current_user ' . (get_config('current_user')->id ?? '-') . ', getLoggedFrameworkUser ' . (getLoggedFrameworkUser()->id ?? '-'));
        $lanzada = $llamar($principal, 'zz_jsd_lanza', []);
        $check(($lanzada['result']['isError'] ?? null) === true && $datos($lanzada) === __(McpLang::LANG_GROUP, 'La herramienta no pudo responder. El error quedó en el registro de errores de la instalación.') && !str_contains((string) json_encode($lanzada), $secretoExcepcion) && ($vistos['lanza'] ?? null) === [$ids['root'], $ids['root']], '16c una que lanza: isError con el texto genérico, sin el mensaje, y corrió como el dueño', (string) json_encode($vistos['lanza'] ?? null));
        $check($restaurado(), '16d DISCRIMINANTE: tras una que lanza, current_user, el usuario guardado y el rol son los de antes', 'current_user ' . (get_config('current_user')->id ?? '-') . ', getLoggedFrameworkUser ' . (getLoggedFrameworkUser()->id ?? '-'));

        echoTerminal('');
        echoTerminal('[21] notifications_mine en proceso: las del dueño, nunca más');
        if (!NotificationsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 21a-21c: Notificaciones está apagado en esta instalación y no hay notifications_mine.");
        } else {
            $conNotificaciones = $kNotificaciones !== null ? $verificada($kNotificaciones['key']) : null;
            $mias = $conNotificaciones !== null ? $llamar($conNotificaciones, NotificationsRoutes::TOOL_NOTIFICATIONS_MINE, ['filter' => Notifications::FILTER_ALL, 'limit' => Notifications::MAX_PER_PAGE]) : null;
            $deMias = $idsNotificaciones($datos($mias));
            $check($conNotificaciones !== null && $nombres($externo($conNotificaciones, 'tools/list')) === [NotificationsRoutes::TOOL_NOTIFICATIONS_MINE] && ($mias['result']['isError'] ?? null) === false, '21a DISCRIMINANTE: una clave que la lleva la ve en tools/list y la ejecuta', $motivoNotificaciones !== '' ? "issue(): {$motivoNotificaciones}" : (string) json_encode($mias));
            $pagina = Notifications::page($ids['root'], Notifications::FILTER_ALL, 1, Notifications::MAX_PER_PAGE);
            $esperadas = array_map(fn(array $i): string => "{$i['source']}:{$i['id']}", $pagina['items']);
            $check($deMias === $esperadas && $avisosSembrados['duenio'] > 0 && $avisosSembrados['otro'] > 0 && in_array("system:{$avisosSembrados['duenio']}", $deMias, true) && !in_array("system:{$avisosSembrados['otro']}", $deMias, true) && $restaurado(), '21b DISCRIMINANTE: corre con el dueño como principal: lo mismo que Notifications::page() del dueño, con la suya y sin la del usuario actual de antes (el centinela), que vuelve al terminar; las dos, sembradas', count($deMias) . ' de ' . count($esperadas) . ' · sembradas ' . json_encode($avisosSembrados));
            $sinElla = $verificada($k['root']['key']);
            $check(!in_array(NotificationsRoutes::TOOL_NOTIFICATIONS_MINE, $nombres($externo($sinElla, 'tools/list')), true) && $desconocida($llamar($sinElla, NotificationsRoutes::TOOL_NOTIFICATIONS_MINE, []), NotificationsRoutes::TOOL_NOTIFICATIONS_MINE), '21c DISCRIMINANTE: una clave que no la lleva, del mismo dueño, no la ve y la llamada responde como una que no existe');
        }

        echoTerminal('');
        echoTerminal('[17-18] issue() y verify()');
        $antesDeRechazos = (int) $database->query("SELECT COUNT(*) FROM `{$tablaClaves}`")->fetchColumn();
        $rechazos = [
            'del asistente (panel_find)' => [McpRoutes::TOOL_PANEL_FIND],
            'que escribe (zz_jsd_escribe)' => ['zz_jsd_escribe'],
            'una buena y una del asistente' => [PublicationsMcp::TOOL_SEARCH, McpRoutes::TOOL_PANEL_FIND],
            'inexistente' => ['zz_jsd_no_existe'],
            'ninguna' => [],
        ];
        $aceptadas = [];
        //Sin el centinela: con una sesión ajena, issue() rechazaría por eso y no por la herramienta.
        set_config('current_user', $usuarioAntes[0]);
        set_config(ExternalServer::STORED_USER_CONFIG, $usuarioAntes[1]);
        $motivosHerramienta = [];
        foreach ($rechazos as $caso => $herramientas) {
            try {
                $emitida = McpApiKeys::issue($ids['root'], "{$prefijo}-rechazo", $herramientas, new \DateTimeImmutable('+1 day'));
                $secretos[] = $emitida['key'];
                $aceptadas[] = $caso;
            } catch (\InvalidArgumentException $e) {
                $motivosHerramienta[$caso] = $e->getMessage();
                continue;
            }
        }
        $deHerramienta = array_filter($motivosHerramienta, fn(string $m): bool => str_contains($m, '«') || str_starts_with($m, __(McpLang::LANG_GROUP, 'La clave tiene que permitir al menos una herramienta.')));
        $check($aceptadas === [] && count($deHerramienta) === count($rechazos) && (int) $database->query("SELECT COUNT(*) FROM `{$tablaClaves}`")->fetchColumn() === $antesDeRechazos, '17 DISCRIMINANTE: issue() rechaza por la herramienta (InvalidArgumentException, sin fila) ' . implode(', ', array_keys($rechazos)), 'aceptadas: ' . implode(', ', $aceptadas) . ' · motivos: ' . json_encode($motivosHerramienta, \JSON_UNESCAPED_UNICODE));
        //ADR 0102: la puerta del alta, que antes era solo del asistente, ya se concede a una clave.
        $borradorExterno = null;
        try {
            $borradorExterno = $emitir($ids['root'], 'borrador-externo', [PublicationsMcp::TOOL_CREATE_DRAFT]);
        } catch (\InvalidArgumentException $e) {
            $motivosHerramienta['borrador-externo'] = $e->getMessage();
        }
        $check($borradorExterno !== null && (McpApiKeys::verify((string) ($borradorExterno['key'] ?? ''))['tools'] ?? null) === [PublicationsMcp::TOOL_CREATE_DRAFT], '17b (ADR 0102) issue() acepta publications_create_draft, que ya es de la entrada externa', (string) json_encode($motivosHerramienta['borrador-externo'] ?? null, \JSON_UNESCAPED_UNICODE));
        //Las instrucciones de initialize con los textos reales de los módulos: por lo que la clave deja VER a su dueño.
        echoTerminal('');
        echoTerminal('[20] initialize: las instrucciones de los módulos, por las herramientas que la clave ve, con tope');
        $conDocumentos = McpToolRegistry::get(DocumentsMcp::TOOL_TYPES) !== null;
        $deModulos = array_values(array_filter(array_merge([PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_GET, PublicationsMcp::TOOL_CATEGORIES, PublicationsMcp::TOOL_CREATE_DRAFT, PublicationsMcp::TOOL_PUBLISH, PublicationsMcp::TOOL_EDIT, PublicationsMcp::TOOL_DELETE], $conDocumentos ? [DocumentsMcp::TOOL_TYPES, DocumentsMcp::TOOL_CREATE, DocumentsMcp::TOOL_EDIT, DocumentsMcp::TOOL_DELETE] : []), fn(string $h): bool => McpToolRegistry::get($h) !== null));
        $todas = $emitir($ids['root'], 'instrucciones', $deModulos);
        $instrucciones = fn(array $clave): ?string => ($r = $externo($clave, 'initialize', ['protocolVersion' => McpProtocol::PROTOCOL_VERSION, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'zz', 'version' => '1']])) !== null && array_key_exists('instructions', (array) ($r['result'] ?? [])) ? (string) $r['result']['instructions'] : null;
        $textoPublicaciones = PublicationsMcp::externalInstructions();
        $textoDocumentos = $conDocumentos ? DocumentsMcp::externalInstructions() : "\0zz-sin-documentos";
        $deRoot = (string) $instrucciones($verificada($k['root']['key']));
        $check(str_contains($deRoot, $textoPublicaciones) && !str_contains($deRoot, $textoDocumentos) && mb_strlen($deRoot) <= McpToolRegistry::INSTRUCTIONS_MAX_CHARS, '20a DISCRIMINANTE: una clave con publications_search y publications_get recibe el texto de Publicaciones y no el de Documentos', 'largo ' . mb_strlen($deRoot) . ': ' . mb_substr($deRoot, 0, 200));
        $deGeneral = (string) $instrucciones($verificada($k['general']['key']));
        $check(!str_contains($deGeneral, $textoPublicaciones), '20b DISCRIMINANTE: con publications_search en la clave pero sin el permiso del dueño, el texto de Publicaciones no se manda', mb_substr($deGeneral, 0, 200));
        $deTodas = (string) $instrucciones($verificada($todas['key']));
        $check(str_contains($deTodas, $textoPublicaciones) && ($conDocumentos ? str_contains($deTodas, $textoDocumentos) : true) && mb_strlen($deTodas) <= McpToolRegistry::INSTRUCTIONS_MAX_CHARS, '20c con todas las de los módulos, los textos de los dos caben enteros dentro del tope de ' . McpToolRegistry::INSTRUCTIONS_MAX_CHARS . ' caracteres' . ($conDocumentos ? '' : ' (Documentos, apagado)'), 'largo ' . mb_strlen($deTodas));
        set_config('current_user', $centinela);
        set_config(ExternalServer::STORED_USER_CONFIG, $guardadoCentinela);
        $database->prepare("UPDATE `{$tablaClaves}` SET lastUsedAt = NULL, lastUsedIp = NULL WHERE id = ?")->execute([$k['root']['id']]);
        $buena = McpApiKeys::verify($k['root']['key']);
        $usoTrasVerificar = $ultimoUsoDe($k['root']['id']);
        $check(is_array($buena) && $buena['id'] === $k['root']['id'] && $buena['owner'] === $ids['root'] && $buena['tools'] === [PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_GET] && $buena['selector'] === substr($k['root']['key'], strlen(McpApiKeys::PREFIX), 16) && is_int($buena['createdAt']) && abs($buena['createdAt'] - time()) <= 3600 && $usoTrasVerificar === null, '18a DISCRIMINANTE: verify() acepta la buena (id, dueño, herramientas, selector, createdAt) y NO escribe: lastUsedAt sigue vacío', (string) json_encode([$buena, $usoTrasVerificar]));
        McpApiKeys::markUsed($k['root']['id']);
        $usoTrasMarcar = $ultimoUsoDe($k['root']['id']);
        $check($reciente($usoTrasMarcar), '18b markUsed() anota lastUsedAt', $usoTrasMarcar ?? 'NULL');

        //─── 14 · El secreto no aparece en ningún registro ──────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[14] Ni la clave ni su verificador quedan en la base ni en el registro de errores');
        $agujas = [];
        foreach ($secretos as $secreto) {
            $agujas[] = $secreto;
            $agujas[] = substr($secreto, -64);
        }
        $volcado = fn(string $sql): string => (string) json_encode($database->query($sql)->fetchAll(\PDO::FETCH_ASSOC));
        $fuentes = [
            $tablaClaves => $volcado("SELECT * FROM `{$tablaClaves}`"),
            $tablaIntentos => $volcado("SELECT * FROM `{$tablaIntentos}` WHERE id > {$maxIntento}"),
            'error.log.jsonl' => (string) @file_get_contents(basepath('app/logs/error.log.jsonl')),
        ];
        if (LogsRoutes::enabled()) {
            $fuentes[LogsMapper::TABLE] = $volcado('SELECT * FROM `' . LogsMapper::TABLE . "` WHERE id > {$maxLog}");
        } else {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 14 en el registro de eventos: EventsLog está apagado en esta instalación.");
        }
        $hallados = [];
        foreach ($fuentes as $fuente => $contenido) {
            $veces = 0;
            foreach ($agujas as $aguja) {
                $veces += substr_count($contenido, $aguja);
            }
            if ($veces > 0) {
                $hallados[] = "{$fuente}: {$veces}";
            }
        }
        $filasNuevasIntentos = (int) $database->query("SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE id > {$maxIntento} AND extraData LIKE " . $database->quote($patronVia))->fetchColumn();
        $check(count($agujas) === 2 * count($secretos) && count($secretos) >= count($k) && $filasNuevasIntentos > 0 && $hallados === [], '14 DISCRIMINANTE: ' . count($secretos) . ' claves y sus verificadores, 0 veces en ' . implode(', ', array_keys($fuentes)) . " ({$filasNuevasIntentos} intentos nuevos mirados)", implode(' | ', $hallados));
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        foreach ($herramientasPrueba as $key) {
            McpToolRegistry::remove($key);
        }
        set_config(McpApiKeysPolicy::CONFIG_NAME, $politicaAntes);
        set_config('current_user', $usuarioAntes[0]);
        set_config(ExternalServer::STORED_USER_CONFIG, $usuarioAntes[1]);
        $rolActual->setValue(null, $rolAntes);
        $marcaGlobal->setValue(null, $marcaGlobalAntes);
        if ($remotoAntes === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $remotoAntes[0];
        }

        echoTerminal('');
        echoTerminal('[z] Limpieza');
        $patron = "{$familia}%";
        try {
            //Por familia de prefijo: barre también lo que dejara una corrida anterior cortada.
            foreach ($database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $usuarios[] = (int) $id;
            }
            foreach ($database->query('SELECT id FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $organizaciones[] = (int) $id;
            }
            foreach ($database->query('SELECT id FROM `' . PublicationMapper::TABLE . '` WHERE title LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $publicaciones[] = (int) $id;
            }
            $usuarios = array_values(array_unique($usuarios));
            $organizaciones = array_values(array_unique($organizaciones));
            $publicaciones = array_values(array_unique($publicaciones));
            $marcas = $usuarios !== [] ? implode(', ', array_fill(0, count($usuarios), '?')) : 'NULL';
            $database->prepare("DELETE FROM `{$tablaClaves}` WHERE label LIKE ? OR owner IN ({$marcas}) OR createdBy IN ({$marcas})")->execute(array_merge([$patron], $usuarios, $usuarios));
            //Los fallos de esta corrida (la vía, después de su id) y los que nombran a sus usuarios.
            $database->prepare("DELETE FROM `{$tablaIntentos}` WHERE id > ? AND (extraData LIKE ? OR userID IN ({$marcas}))")->execute(array_merge([$maxIntento, $patronVia], $usuarios));
            $database->prepare('DELETE FROM `' . LogsMapper::TABLE . "` WHERE id > ? AND (createdBy IN ({$marcas}) OR textMessageVariables LIKE ? OR referenceSource = ?)")->execute(array_merge([$maxLog], $usuarios, ["%{$familia}%", $tablaClaves]));
            foreach ($publicaciones as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([PublicationMapper::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . PublicationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
            foreach ($organizaciones as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([OrganizationMapper::TABLE, (string) $id]);
                //Quien guarda queda en `modifiedBy`, con clave foránea al usuario: se suelta antes.
                $database->prepare('UPDATE `' . OrganizationMapper::TABLE . '` SET modifiedBy = NULL WHERE id = ?')->execute([$id]);
            }
            foreach ($usuarios as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
                //issueToken() abre una sesión por llamada, y la tabla no tiene clave foránea que la arrastre.
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . NotificationMapper::TABLE . '` WHERE `user` = ?')->execute([$id]);
            }
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute([$patron]);
            foreach ($organizaciones as $id) {
                $database->prepare('DELETE FROM `' . OrganizationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $restos = [];
        $contarResto = function (string $nombre, string $sql, array $valores = []) use ($database, &$restos): void {
            $consulta = $database->prepare($sql);
            $consulta->execute($valores);
            $n = (int) $consulta->fetchColumn();
            if ($n > 0) {
                $restos[] = "{$nombre}: {$n}";
            }
        };
        $marcas = $usuarios !== [] ? implode(', ', array_fill(0, count($usuarios), '?')) : 'NULL';
        $contarResto('usuarios', 'SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?', [$patron]);
        $contarResto('organizaciones', 'SELECT COUNT(*) FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ?', [$patron]);
        $contarResto('publicaciones', 'SELECT COUNT(*) FROM `' . PublicationMapper::TABLE . '` WHERE title LIKE ?', [$patron]);
        $contarResto('claves', "SELECT COUNT(*) FROM `{$tablaClaves}` WHERE label LIKE ? OR owner IN ({$marcas})", array_merge([$patron], $usuarios));
        $contarResto('uso de claves', 'SELECT COUNT(*) FROM `' . McpApiKeys::USAGE_TABLE . '` WHERE keyId IN (' . ($idsClaves !== [] ? implode(', ', array_map('intval', $idsClaves)) : 'NULL') . ')');
        $contarResto('intentos de la vía', "SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE id > ? AND extraData LIKE ?", [$maxIntento, $patronVia]);
        $contarResto('notificaciones', 'SELECT COUNT(*) FROM `' . NotificationMapper::TABLE . "` WHERE `user` IN ({$marcas})", $usuarios);
        $contarResto('sesiones', 'SELECT COUNT(*) FROM `' . UserSessionsModel::TABLE . "` WHERE userID IN ({$marcas})", $usuarios);
        $contarResto('eventos', 'SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND (textMessageVariables LIKE ? OR referenceSource = ?)', [$maxLog, "%{$familia}%", $tablaClaves]);
        $contarResto('aprobaciones', 'SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . "` WHERE referenceTable = ? AND referenceValue IN ({$marcas})", array_merge([UsersModel::TABLE], array_map('strval', $usuarios)));
        $check($restos === [], 'z1 no queda ninguna fila de la prueba (usuarios, organizaciones, publicaciones, claves, intentos, notificaciones, sesiones, eventos, aprobaciones)', implode(', ', $restos));
        $check(array_intersect($herramientasPrueba, array_keys(McpToolRegistry::all())) === [] && get_config('current_user') === $usuarioAntes[0] && $rolActual->getValue() === $rolAntes, 'z2 no queda ninguna herramienta zz_jsd_ y el usuario y el rol del proceso son los de antes');
    }

    return $balance();

})->setDescription('ADR 0097, E1: la entrada MCP externa por HTTP (toda clave mala y todo dueño que no puede, el mismo 401; sesión del panel, 401; consulta, 400; Origin, 403; otro método, 405; versión no admitida, 400; 20 fallos por IP, 429 con Retry-After y sin anotar más filas, la clave buena se sirve igual y otra IP no se frena; cerrar las sesiones del dueño revoca sus claves de antes) y ExternalServer en proceso (solo lo externo de la clave, de lectura o una puerta, y con permiso del tipo del dueño; el encargado, lo de su tipo base; el usuario actual vuelve aunque la herramienta lance). issue() rechaza lo que no es externo (una que escribe sin ser puerta, una del asistente); verify() no escribe y el uso lo anota markUsed() solo en lo servido; los fallos van sin usernameAttempt; ni la clave ni su verificador aparecen en la base ni en el registro de errores; publications_search por la entrada externa = el listado del panel de dos dueños; notifications_mine, por HTTP y en proceso, solo con una clave que la lleva y con las del dueño. Crea y borra organizaciones, usuarios, claves, publicaciones e intentos zz-agente-jsd-ext-.')->setEffects([CliActions::EFFECT_DATABASE])->register();
