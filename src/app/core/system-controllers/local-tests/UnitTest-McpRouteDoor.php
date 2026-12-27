<?php

//La puerta del MCP a las acciones (ADR 0097), en proceso. Crea datos zz-agente-jrq, herramientas zz_jr*_, rutas zz-jr*-
//y archivos en un temporal propio, y lo borra todo en el finally.
//@areas nucleo
//@areas src/app/classes/Publications/
//@areas src/app/classes/Documents/
//@requires-module Publications\PublicationsRoutes
//@requires-config type:2

use Documents\DocumentsRoutes;
use Documents\Mappers\DocumentsMapper;
use EventsLog\Mappers\LogsMapper;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Mcp\ExternalServer;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Mcp\McpRouteDispatcher;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Mcp\PanelServer;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use Publications\Mappers\PublicationCategoryMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/mcp-route-door', function ($args) {

    echoTerminal("\e[33m[TEST:McpRouteDoor] La puerta del MCP a las acciones: forRoute() y el despachador\e[39m");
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
    $lanza = function (callable $accion, string $clase): bool {
        try {
            $accion();
        } catch (\Throwable $e) {
            return $e instanceof $clase;
        }
        return false;
    };

    $database = (new BaseModel())->getDatabase();
    if (!$check($database !== null, 'c0 hay conexión a la base')) {
        return $balance();
    }
    $check(McpRouteDispatcher::routesAreRegistered(), 'c1 en el terminal las rutas ya están registradas: forRoute() comprueba la ruta al construir');

    $sello = bin2hex(random_bytes(3));
    $prefijo = "zz-agente-jrq-{$sello}";
    $lang = Config::get_default_lang();
    $ahora = date('Y-m-d H:i:s');
    $meta = json_encode(['baseLang' => $lang, 'langData' => new \stdClass]);
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $usuarios = [];
    $organizaciones = [];
    $filas = [DocumentsMapper::TABLE => [], DocumentTypesMapper::TABLE => []];
    $claves = ['zz_jrq_borra', 'zz_jro_categoria', 'zz_jro_categoria_edita', 'zz_jro_categoria_con_id', 'zz_jro_documento_edita', 'zz_jro_no_puerta', 'zz_jro_aplazada', 'zz_jrp_vetada'];
    //Las rutas de prueba (V3) y lo que cambian del proceso: el inventario de rutas, los permisos de los roles y el router.
    $rutasAntes = get_config('_routes_');
    $rolesPropiedad = new \ReflectionProperty(Roles::class, 'roles');
    $rolesAntes = $rolesPropiedad->getValue();
    $rutasPrueba = [];
    $registrarRuta = function (string $nombre, callable $accion) use (&$rutasPrueba): void {
        (new Route("/{$nombre}[/]", $accion, $nombre, 'POST', true, null, [UsersModel::TYPE_USER_ROOT]))->register(get_router());
        $rutasPrueba[] = $nombre;
    };
    //Los archivos de G7, en un temporal propio.
    $temporal = rtrim(sys_get_temp_dir(), '/') . "/{$prefijo}-archivos";

    //Lo que la suite cambia del proceso, para dejarlo como estaba.
    $antes = [
        'current_user' => get_config('current_user'),
        'stored' => get_config('pcsphp_current_user_stored'),
        'menus' => get_config('menus'),
        'maintenance' => get_config(MaintenanceMode::ENABLED_CONFIG),
        'maintenanceRoles' => get_config(MaintenanceMode::ALLOWED_ROLES_CONFIG),
    ];
    $rolActual = new \ReflectionProperty(Roles::class, 'currentRole');
    $rolAntes = $rolActual->getValue();

    //Lo que hace index.php en una petición con sesión: el usuario, su rol y su menú; null deja la petición sin sesión.
    $como = function (?int $id, ?int $tipo): void {
        set_config('current_user', $id === null ? null : (object) ['id' => $id]);
        set_config('pcsphp_current_user_stored', null);
        if ($tipo !== null) {
            Roles::setCurrentRole($tipo);
            $silencio = Roles::getSilentMode();
            Roles::setSilentMode(true);
            include basepath('app/config/menu.php');
            Roles::setSilentMode($silencio);
        }
    };
    //Por reflexión, sin la guarda de quién llama (H8), para probar cada guarda sola; el flujo real va por runConfirmed().
    $cuerpo = fn(McpTool $tool, array $argumentos): array => ((new \ReflectionProperty(McpTool::class, 'handler'))->getValue($tool))($argumentos);
    $despachar = fn(McpTool $tool, UserDataPackage $usuario, array $argumentos): array => (new \ReflectionMethod(McpRouteDispatcher::class, 'dispatch'))->invoke(null, $tool, $usuario, $cuerpo($tool, $argumentos), $argumentos, McpRouteDispatcher::LAYER_PANEL);
    $confirmado = fn(string $clave, array $argumentos, UserDataPackage $usuario): array => (new \ReflectionMethod(PanelServer::class, 'runConfirmed'))->invoke(null, $clave, $argumentos, $usuario);
    $categorias = fn(string $nombre): int => (int) $database->query('SELECT COUNT(*) FROM `' . PublicationCategoryMapper::TABLE . '` WHERE name = ' . $database->quote($nombre))->fetchColumn();
    $huella = function (string $tabla, int $id) use ($database): string {
        $fila = $database->query("SELECT * FROM `{$tabla}` WHERE id = " . $id)->fetch(\PDO::FETCH_ASSOC);
        return is_array($fila) ? sha1((string) json_encode($fila)) : 'sin-fila';
    };
    //Con el registro de acciones apagado no se anota: lo que cuenta sus filas no se exige y el resto se mide (H381).
    $conRegistro = \EventsLog\LogsRoutes::enabled();
    $deRegistro = fn(bool $condicion): bool => !$conRegistro || $condicion;
    if (!$conRegistro) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m las filas del registro en V1c, V3b, Q3a, OK3, OK5, G10b, G3, G7a, G7c, G7e, G7f, Q8a y Q8b: el registro de acciones está apagado; se mide el resto de cada caso.");
    }
    $filasRegistro = function (string $tipo, string $contiene) use ($database, &$maxLog): array {
        $texto = LogsMapper::messages()[$tipo] ?? null;
        if ($texto === null) {
            return [];
        }
        $consulta = $database->prepare('SELECT * FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND textMessage = ? AND textMessageVariables LIKE ?');
        $consulta->execute([$maxLog, $texto, '%' . $contiene . '%']);
        return $consulta->fetchAll(\PDO::FETCH_ASSOC);
    };
    $rechazo = McpProtocol::text('No se pudo hacer: no tienes permiso para esta acción o ahora no está disponible.');
    $esRechazo = fn(array $r): bool => ($r['ok'] ?? null) === false && ($r['status'] ?? null) === McpRouteDispatcher::STATUS_REJECTED && ($r['message'] ?? null) === $rechazo;

    $crearUsuario = function (string $sufijo, int $tipo, ?int $organizacion) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: la sesión la pone la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Puerta';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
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
    $crearOrganizacion = function (string $sufijo) use ($prefijo, &$organizaciones): int {
        $o = new OrganizationMapper();
        $o->name = "{$prefijo}-org-{$sufijo}";
        $o->nit = "{$prefijo}-nit-{$sufijo}";
        $o->folder = "{$prefijo}-{$sufijo}";
        $o->status = OrganizationMapper::ACTIVE;
        $o->save();
        $organizaciones[] = (int) $o->id;
        return (int) $o->id;
    };
    $insertar = function (string $tabla, string $columnaNombre, string $nombre, int $creador, array $extra = []) use ($database, $ahora, $meta, &$filas): int {
        $columnas = array_merge([$columnaNombre => $nombre, 'folder' => $nombre, 'status' => 1, 'createdAt' => $ahora, 'createdBy' => $creador, 'meta' => $meta], $extra);
        $marcadores = implode(', ', array_fill(0, count($columnas), '?'));
        $database->prepare("INSERT INTO `{$tabla}` (`" . implode('`, `', array_keys($columnas)) . "`) VALUES ({$marcadores})")->execute(array_values($columnas));
        $id = (int) $database->lastInsertId();
        $filas[$tabla][] = $id;
        return $id;
    };

    //Las puertas de la suite, sobre rutas EXISTENTES de Publicaciones (categorías: una de las 18 sin
    //DefaultAccessControlModules, M2) y de Documentos.
    $rutaAlta = 'publications-category-admin-actions-add';
    $rutaEdita = 'publications-category-admin-actions-edit';
    $esquemaAlta = [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
            'nota' => ['type' => 'string'],
            'author' => ['type' => 'string'],
            'keywords' => ['type' => 'string'],
        ],
        'required' => ['name'],
        'additionalProperties' => false,
    ];
    $alta = fn(array $a): array => ['name' => [$lang => (string) $a['name']], 'baseLang' => $lang];
    $puertaAlta = fn(): McpTool => McpTool::forRoute('zz_jro_categoria', 'Zz crear categoría', 'Zz de prueba', $esquemaAlta, $rutaAlta, McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_ASSISTANT], $alta, ['nota']);

    try {
        //─── Los datos ─────────────────────────────────────────────────────────────────────────────
        $ids = [
            'root' => $crearUsuario('root', UsersModel::TYPE_USER_ROOT, OrganizationMapper::INITIAL_ID_GLOBAL),
            'adminGral' => $crearUsuario('admin-gral', UsersModel::TYPE_USER_ADMIN_GRAL, OrganizationMapper::INITIAL_ID_GLOBAL),
            'general' => $crearUsuario('general', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL),
        ];
        $root = new UserDataPackage($ids['root']);
        $adminGral = new UserDataPackage($ids['adminGral']);
        $general = new UserDataPackage($ids['general']);

        //─── G11 · Lo que no es una puerta no se construye ─────────────────────────────────────────
        echoTerminal('[G11] Una ruta GET, sin require_login o inexistente, o un efecto read, no se declaran como puerta');
        $malas = [
            'ruta GET' => fn() => McpTool::forRoute('zz_jro_mala', 'Zz', 'Zz', $esquemaAlta, 'publications-category-admin-ajax-all', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]),
            'ruta POST sin require_login' => fn() => McpTool::forRoute('zz_jro_mala', 'Zz', 'Zz', $esquemaAlta, 'users-login-request', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]),
            'ruta inexistente' => fn() => McpTool::forRoute('zz_jro_mala', 'Zz', 'Zz', $esquemaAlta, 'zz-jro-no-existe', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]),
            'efecto read' => fn() => McpTool::forRoute('zz_jro_mala', 'Zz', 'Zz', $esquemaAlta, $rutaAlta, McpTool::EFFECT_READ, [McpTool::AUDIENCE_ASSISTANT]),
            'sensible no declarado' => fn() => McpTool::forRoute('zz_jro_mala', 'Zz', 'Zz', $esquemaAlta, $rutaAlta, McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_ASSISTANT], null, ['zz_no_esta']),
        ];
        $aceptadas = array_keys(array_filter($malas, fn(callable $f): bool => !$lanza($f, \InvalidArgumentException::class)));
        $check($aceptadas === [], 'G11 DISCRIMINANTE: ' . implode(', ', array_keys($malas)) . ' → InvalidArgumentException al construir', 'aceptadas: ' . implode(', ', $aceptadas));
        $check(!$lanza($puertaAlta, \Throwable::class) && !$lanza(fn() => McpTool::forRoute('zz_jro_bien', 'Zz', 'Zz', $esquemaAlta, $rutaAlta, McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]), \Throwable::class), 'G11b una ruta POST con require_login, write o destructive, se construye');
        //Una puerta construida antes de registrar las rutas no se comprobó al construir: el despachador la comprueba.
        $deGet = $puertaAlta();
        foreach (['actionRoute', 'permissionRoute'] as $propiedad) {
            (new \ReflectionProperty(McpTool::class, $propiedad))->setValue($deGet, 'publications-category-admin-ajax-all');
        }
        $como($ids['root'], UsersModel::TYPE_USER_ROOT);
        $r = $despachar($deGet, $root, ['name' => "{$prefijo}-get"]);
        $check($esRechazo($r) && $deGet->routeDoorProblem() !== null, 'G11c DISCRIMINANTE: una puerta cuya ruta resulta GET la rechaza el despachador sin ejecutarla, y routeDoorProblem() lo dice', (string) json_encode($r));
        echoTerminal(' ');

        //─── G15 · Una puerta declarada antes de registrar las rutas falla cerrada ───────────────────
        echoTerminal('[G15] Una puerta construida con las rutas aún sin registrar (lo de [Módulo]Mcp.php) sobre una ruta mala');
        $iniciadas = new \ReflectionProperty(\PiecesPHP\Core\Routing\RouteGroupAdapter::class, 'isInit');
        $iniciadas->setValue(null, false);
        try {
            $aplazada = McpTool::forRoute('zz_jro_aplazada', 'Zz aplazada', 'Zz', $esquemaAlta, 'publications-category-admin-ajax-all', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT], $alta);
        } finally {
            $iniciadas->setValue(null, true);
        }
        McpToolRegistry::register($aplazada);
        $como($ids['root'], UsersModel::TYPE_USER_ROOT);
        $listadas = array_column(PanelServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $root)['result']['tools'] ?? [], 'name');
        $pideAplazada = PanelServer::handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'zz_jro_aplazada', 'arguments' => ['name' => "{$prefijo}-g15"]]], $root);
        $confirmadaAplazada = $confirmado('zz_jro_aplazada', ['name' => "{$prefijo}-g15"], $root);
        $despachadaAplazada = $despachar($aplazada, $root, ['name' => "{$prefijo}-g15"]);
        $check($aplazada->routeDoorProblem() !== null && !in_array('zz_jro_aplazada', $listadas, true), 'G15a DISCRIMINANTE: se construye sin lanzar, pero no sale en tools/list', implode(', ', $listadas));
        $check(($pideAplazada['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && str_contains((string) ($pideAplazada['error']['message'] ?? ''), 'zz_jro_aplazada') && ($confirmadaAplazada['ok'] ?? null) === false && ($confirmadaAplazada['error'] ?? null) === McpProtocol::text('Herramienta desconocida: ${name}.', ['${name}' => 'zz_jro_aplazada']), 'G15b DISCRIMINANTE: tools/call y la confirmación responden como a una herramienta desconocida', (string) json_encode([$pideAplazada, $confirmadaAplazada]));
        $check($esRechazo($despachadaAplazada) && $categorias("{$prefijo}-g15") === 0, 'G15c despachada, rechazo sin ejecutar', (string) json_encode($despachadaAplazada));
        McpToolRegistry::remove('zz_jro_aplazada');
        echoTerminal(' ');

        //─── V2 · Una puerta no recibe secretos ────────────────────────────────────────────────────
        echoTerminal('[V2] forRoute() rechaza una propiedad que parece un secreto (McpTool::SENSITIVE_NAME_PATTERN)');
        $conPropiedad = fn(string $propiedad): callable => fn() => McpTool::forRoute('zz_jrp_secreto', 'Zz', 'Zz', ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], $propiedad => ['type' => 'string']], 'required' => ['name'], 'additionalProperties' => false], $rutaAlta, McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_ASSISTANT], $alta);
        $secretos = ['password', 'token', 'otpCode', 'apiKey', 'api_key', 'userPassword', 'clientSecret', 'sessionId', 'verificationCode', 'card_number', 'contraseña', 'pin', 'authToken', 'authorization', 'jwt', 'cvv', 'iban', 'nonce', 'seed', 'salt', 'hash', 'signature', 'cookie', 'bearer', 'mfa', 'totp', 'credential', 'clave', 'pwd'];
        //JRQ (H5): las raíces que no tienen otro sentido, en cualquier posición, y los compuestos de key, pass y los códigos.
        $secretos = array_merge($secretos, ['accessToken', 'accesstoken', 'sessionid', 'csrftoken', 'csrf_token', 'refreshTokenValue', 'oauthState', 'privateKey', 'signing_key', 'encryptionKey', 'dbPass', 'smtp_pass', 'adminpass', 'recoveryCodes', 'backup_code', 'twoFactorCode', 'reset_code', 'creditCard', 'credit_card_number', 'cc_num', 'ccNumber', 'cvc', 'mySecretValue', 'userCookies']);
        $noSecretos = ['author', 'keywords', 'title', 'name', 'description', 'documentName', 'spin', 'monkey', 'keyboard', 'authority', 'passenger', 'compass', 'keynote', 'hashtag', 'pinned', 'salty'];
        $colados = array_values(array_filter($secretos, fn(string $nombre): bool => !$lanza($conPropiedad($nombre), \InvalidArgumentException::class)));
        $check($colados === [], 'V2a DISCRIMINANTE: ' . count($secretos) . ' nombres de secreto (password, token, otpCode, apiKey…) → InvalidArgumentException al construir', 'aceptados: ' . implode(', ', $colados));
        $rechazados = array_values(array_filter($noSecretos, fn(string $nombre): bool => $lanza($conPropiedad($nombre), \Throwable::class)));
        $check($rechazados === [], 'V2b author, keywords, title y otros ' . (count($noSecretos) - 3) . ' nombres corrientes se aceptan', 'rechazados: ' . implode(', ', $rechazados));
        //La medida de los falsos positivos: lo que rechaza ahora frente a la expresión de JRP (sin aserto: es una medida).
        $patronJrp = '/(?:password|passwd|passphrase|passcode|pincode|contrase|credential|secret|apikey|cvv)|(?<![a-z])(?:pass|pwd|clave|claves|tokens?|keys?|auth|pin|otp|totp|mfa|jwt|bearer|cookies?|sessions?|signature|hash|salt|iban|nonce|seed)(?![a-z])|(?<![a-z])authori[sz]|verification_?code|card_?number/u';
        $normalizado = fn(string $nombre): string => mb_strtolower((string) preg_replace('/(?<=[\p{Ll}\d])(?=\p{Lu})|(?<=\p{Lu})(?=\p{Lu}\p{Ll})/u', '_', $nombre));
        $medida = [];
        foreach (['primaryKey', 'sort_key', 'max_tokens', 'content_hash', 'email_signature', 'pin_location', 'session_date', 'cookieConsent', 'authMethod', 'tokenizer', 'sessionLength', 'tokenCount', 'oauthProvider', 'cookiePolicy', 'secretary'] as $nombre) {
            $medida[] = $nombre . ' ' . (preg_match($patronJrp, $normalizado($nombre)) === 1 ? 'sí' : 'no') . '→' . (McpTool::isSensitiveName($nombre) ? 'sí' : 'no');
        }
        echoTerminal('      falsos positivos (rechazado en JRP → en JRQ): ' . implode(' · ', $medida));
        echoTerminal(' ');

        //─── V1 · Las rutas vetadas ────────────────────────────────────────────────────────────────
        echoTerminal('[V1] Una ruta vetada (McpRouteDispatcher::VETOED_ROUTES) no es puerta: ni se construye ni se despacha');
        $rutasSesion = array_filter((array) get_routes(), fn($info): bool => is_array($info) && ($info['require_login'] ?? false) === true && array_map('mb_strtoupper', (array) ($info['method'] ?? [])) === ['POST']);
        $vetadas = array_filter($rutasSesion, fn(array $info, string $nombre): bool => McpRouteDispatcher::vetoedFamily($nombre, (string) ($info['route'] ?? '')) !== null, \ARRAY_FILTER_USE_BOTH);
        echoTerminal('      POST con sesión en esta instalación: ' . count($rutasSesion) . ' · vetadas: ' . count($vetadas) . ' · admitidas: ' . (count($rutasSesion) - count($vetadas)));
        $unaPorFamilia = [];
        foreach (McpRouteDispatcher::VETOED_ROUTES as $familia => $nombres) {
            foreach (array_keys($vetadas) as $nombre) {
                if (McpRouteDispatcher::vetoedFamily($nombre) === $familia) {
                    $unaPorFamilia[$familia] = $nombre;
                    break;
                }
            }
        }
        $construidas = array_keys(array_filter($unaPorFamilia, fn(string $ruta): bool => !$lanza(fn() => McpTool::forRoute('zz_jrp_vetada', 'Zz', 'Zz', ['type' => 'object', 'properties' => [], 'additionalProperties' => false], $ruta, McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]), \InvalidArgumentException::class)));
        //Aprobaciones y «Correos del sitio» se apagan: sin ellos, su familia no tiene ruta en esta instalación.
        $familiasEsperadas = count(McpRouteDispatcher::VETOED_ROUTES) - (\SystemApprovals\SystemApprovalsRoutes::enabled() ? 0 : 1) - (\PiecesPHP\MailCatalog\MailCatalogRoutes::ENABLE ? 0 : 1);
        $check(count($unaPorFamilia) === $familiasEsperadas && $construidas === [], 'V1a DISCRIMINANTE: una ruta de cada una de las ' . $familiasEsperadas . ' familias (' . implode(', ', $unaPorFamilia) . ') → InvalidArgumentException al construir', 'construidas: ' . implode(', ', $construidas) . ' · familias con ruta: ' . count($unaPorFamilia));
        $nuevosSegmentos = ['zz-modulo-users-save' => '', 'zz-modulo-save' => '/zz-modulo/roles/save[/]', 'zz-modulo-permissions' => '', 'zz-auth-save' => '', 'zz-oauth-callback' => '', 'zz-login-x' => '', 'zz-modulo-logs-clean' => '', 'zz-modulo-audit' => '', 'zz-modulo-user-edit' => ''];
        $sinVeto = array_keys(array_filter($nuevosSegmentos, fn(string $patron, string $nombre): bool => McpRouteDispatcher::vetoedFamily($nombre, $patron) !== 'segment', \ARRAY_FILTER_USE_BOTH));
        $check(McpRouteDispatcher::vetoedFamily('mail-catalog-send-test') === 'outgoing-mail', 'V1e DISCRIMINANTE (JRR S2-4): la prueba de «Correos del sitio», que manda a cualquier dirección, está vetada (outgoing-mail)', (string) McpRouteDispatcher::vetoedFamily('mail-catalog-send-test'));
        $check(McpRouteDispatcher::vetoedFamily('organizations-admin-actions-edit') === 'accounts' && McpRouteDispatcher::vetoedFamily('organizations-admin-actions-add') === 'accounts' && McpRouteDispatcher::vetoedFamily('system-approval-admin-actions-approval') === 'approvals' && $sinVeto === [] && McpRouteDispatcher::vetoedFamily('zz-modulo-author-save', '/zz-modulo/authors/save[/]') === null, 'V1d DISCRIMINANTE (JRQ, JRR): crear o editar una organización está vetada (accounts), aprobar contenido también (approvals), y los segmentos users, roles, permissions, auth, oauth, login, logs, audit y user también; «author(s)» no', 'sin veto: ' . implode(', ', $sinVeto));
        $check(McpRouteDispatcher::vetoedFamily('zz-modulo-api-keys-save', '/zz-modulo/api-keys/save[/]') === 'segment' && McpRouteDispatcher::vetoedFamily('zz-modulo-guardar', '/zz-modulo/backups/save[/]') === 'segment' && McpRouteDispatcher::vetoedFamily($rutaAlta, '/publications/categories/action/add[/]') === null && McpRouteDispatcher::vetoedFamily('documents-admin-actions-edit') === null, 'V1b por segmento: una ruta nueva con «api-keys» o «backups» en el nombre o el patrón está vetada; la de categorías y la de documentos, no');
        //Construida con las rutas aún sin registrar (como desde [Módulo]Mcp.php): el despachador la rechaza sin ejecutarla.
        //La ruta: revocar las sesiones propias, inocua sobre el root de la prueba, que no tiene ninguna.
        $rutaVetada = 'my-space-admin-revoke-my-sessions';
        $iniciadas->setValue(null, false);
        try {
            $vetadaAplazada = McpTool::forRoute('zz_jrp_vetada', 'Zz vetada', 'Zz', ['type' => 'object', 'properties' => [], 'additionalProperties' => false], $rutaVetada, McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]);
        } finally {
            $iniciadas->setValue(null, true);
        }
        $como($ids['root'], UsersModel::TYPE_USER_ROOT);
        $r = $despachar($vetadaAplazada, $root, []);
        $filasVetada = $filasRegistro(McpRouteDispatcher::LOG_REJECTED, 'zz_jrp_vetada');
        $check(array_key_exists($rutaVetada, $vetadas) && $esRechazo($r) && $deRegistro(count($filasVetada) === 1 && str_contains((string) json_encode($filasVetada, \JSON_UNESCAPED_UNICODE), 'la ruta no vale')) && str_contains((string) $vetadaAplazada->routeDoorProblem(), 'vetada'), 'V1c DISCRIMINANTE: despachada igualmente, rechazo sin ejecutar, anotado como «la ruta no vale», y routeDoorProblem() dice que está vetada', (string) json_encode([$r, $vetadaAplazada->routeDoorProblem()], \JSON_UNESCAPED_UNICODE));
        echoTerminal(' ');

        //─── V3 · Una acción que no devuelve su JSON: «no sé si se hizo» ───────────────────────────
        echoTerminal('[V3] Una acción que responde HTML, redirige, lanza dentro o da un 500 vacío: estado unknown');
        //Ninguna ruta POST con sesión responde así (medido: todas las acciones devuelven ResultOperations o withJson):
        //cuatro rutas de prueba, solo para root, registradas aquí y retiradas en el finally.
        $corridas = [];
        $registrarRuta('zz-jrp-html', function ($req, $res) use (&$corridas) {
            $corridas[] = 'html';
            $res->getBody()->write('<!DOCTYPE html><html><body>zz</body></html>');
            return $res->withHeader('Content-Type', 'text/html');
        });
        $registrarRuta('zz-jrp-redirige', function ($req, $res) use (&$corridas) {
            $corridas[] = 'redirige';
            return $res->withStatus(302)->withHeader('Location', baseurl());
        });
        $registrarRuta('zz-jrp-lanza', function ($req, $res) use (&$corridas) {
            $corridas[] = 'lanza';
            throw new \RuntimeException('zz-jrp: la acción lanza a medias');
        });
        //Lo que devuelve el manejador de errores de index.php a un Error de la acción: un 500 vacío. En el terminal no se
        //puede provocar de verdad: InvocationStrategy llama al manejador por omisión de Slim con tres argumentos, y lanza.
        $registrarRuta('zz-jrp-500', function ($req, $res) use (&$corridas) {
            $corridas[] = '500';
            return $res->withStatus(500);
        });
        $puertaPrueba = fn(string $ruta): McpTool => McpTool::forRoute('zz_jrp_' . str_replace('-', '_', substr($ruta, 7)), 'Zz', 'Zz', ['type' => 'object', 'properties' => [], 'additionalProperties' => false], $ruta, McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]);
        $como($ids['root'], UsersModel::TYPE_USER_ROOT);
        $desconocidas = [];
        foreach (['zz-jrp-html', 'zz-jrp-redirige', 'zz-jrp-lanza', 'zz-jrp-500'] as $ruta) {
            $desconocidas[$ruta] = $despachar($puertaPrueba($ruta), $root, []);
        }
        $noDesconocidas = array_keys(array_filter($desconocidas, fn(array $r): bool => ($r['ok'] ?? null) !== false || ($r['status'] ?? null) !== McpRouteDispatcher::STATUS_UNKNOWN || ($r['message'] ?? null) !== McpRouteDispatcher::unknownMessage()));
        $check($corridas === ['html', 'redirige', 'lanza', '500'] && $noDesconocidas === [], 'V3a DISCRIMINANTE: las cuatro corren y las cuatro dan ok false, status unknown y «No sé si se hizo: revísalo antes de repetir.» (ni error ni failed)', 'corridas ' . implode(',', $corridas) . ' · ' . (string) json_encode($desconocidas, \JSON_UNESCAPED_UNICODE));
        $filasDesconocidas = $filasRegistro(McpRouteDispatcher::LOG_UNKNOWN, 'zz-jrp-');
        $textoDesconocidas = (string) json_encode($filasDesconocidas, \JSON_UNESCAPED_UNICODE);
        $check($deRegistro(count($filasDesconocidas) === 4 && str_contains($textoDesconocidas, 'con redirecci') && str_contains($textoDesconocidas, 'HTTP 500 sin') && str_contains($textoDesconocidas, 'RuntimeException')) && count($filasRegistro(McpRouteDispatcher::LOG_FAILED, 'zz-jrp-')) === 0, 'V3b cuatro filas MCP_ROUTE_DOOR_UNKNOWN (la redirección y la excepción con su motivo) y ninguna de fallo', count($filasDesconocidas) . ' filas · motivos: ' . implode(' | ', array_map(fn(array $f): string => (string) (json_decode((string) $f['textMessageVariables'], true)['%result%'] ?? ''), $filasDesconocidas)));

        //─── H3 · Lo que la acción no encuentra es un rechazo, no «no sé si se hizo» ───────────────
        echoTerminal('[Q3] HttpNotFoundException, NotFoundException y HttpMethodNotAllowedException dentro de la acción: rechazo uniforme, sin ruido en el registro de errores');
        $registrarRuta('zz-jrq-404', function ($req, $res) {
            throw new \Slim\Exception\HttpNotFoundException($req);
        });
        $registrarRuta('zz-jrq-404b', function ($req, $res) {
            throw new \PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException($req, $res);
        });
        $registrarRuta('zz-jrq-405', function ($req, $res) {
            throw new \Slim\Exception\HttpMethodNotAllowedException($req);
        });
        $registroErrores = rtrim((string) constant('LOG_ERRORS_PATH'), '/\\') . '/error.log.jsonl';
        $lineasErrores = fn(): int => is_file($registroErrores) ? count((array) file($registroErrores)) : 0;
        $erroresAntes = $lineasErrores();
        $noEncontradas = [];
        foreach (['zz-jrq-404', 'zz-jrq-404b', 'zz-jrq-405'] as $ruta) {
            $noEncontradas[$ruta] = $despachar(McpTool::forRoute('zz_jrq_' . substr($ruta, 7), 'Zz', 'Zz', ['type' => 'object', 'properties' => [], 'additionalProperties' => false], $ruta, McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]), $root, []);
        }
        $erroresDespues = $lineasErrores();
        $noRechazos = array_keys(array_filter($noEncontradas, fn(array $r): bool => !$esRechazo($r)));
        $textoNoEncontradas = (string) json_encode($filasRegistro(McpRouteDispatcher::LOG_REJECTED, 'zz-jrq-4'), \JSON_UNESCAPED_UNICODE);
        $check($noRechazos === [] && $deRegistro(substr_count($textoNoEncontradas, '404 de la acci') === 2 && substr_count($textoNoEncontradas, '405 de la acci') === 1) && count($filasRegistro(McpRouteDispatcher::LOG_UNKNOWN, 'zz-jrq-')) === 0, 'Q3a DISCRIMINANTE (JRQ H3): las tres → rechazo uniforme, anotadas como 404 (dos) y 405, ninguna «desconocida»', (string) json_encode($noEncontradas, \JSON_UNESCAPED_UNICODE));
        $check($erroresDespues === $erroresAntes, 'Q3b y ninguna escribe en error.log.jsonl', "{$erroresAntes} → {$erroresDespues}");

        //─── D4 · El cuerpo como un formulario, las globales y el modo silencioso, y el marcador con su expresión ──
        echoTerminal('[D4] El cuerpo llega en texto a $_POST, $_REQUEST y getParsedBody(); las cuatro globales y el modo silencioso vuelven también si la acción lanza; un marcador cumple su expresión');
        $vistas = [];
        $registrarRuta('zz-jsb-globales', function ($req, $res) use (&$vistas) {
            $vistas[] = ['post' => $_POST, 'get' => $_GET, 'request' => $_REQUEST, 'files' => $_FILES, 'parsed' => $req->getParsedBody()];
            $res->getBody()->write((string) json_encode(['success' => true, 'message' => 'zz-jsb hecho', 'values' => ['zz' => 1]]));
            return $res->withHeader('Content-Type', 'application/json');
        });
        $registrarRuta('zz-jsb-lanza', function ($req, $res) {
            Roles::setSilentMode(!Roles::getSilentMode());
            $_POST['zz_dentro'] = 'x';
            $_REQUEST['zz_dentro'] = 'x';
            $_FILES['zz_dentro'] = ['name' => 'x'];
            throw new \RuntimeException('zz-jsb: la acción lanza tras tocar las globales');
        });
        $esquemaVacio = ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
        $cuerpoMixto = ['n' => 7, 'f' => 1.5, 't' => true, 'z' => false, 'nada' => null, 'lista' => [1, true, ['x' => 2]], 's' => 'texto'];
        $comoFormulario = ['n' => '7', 'f' => '1.5', 't' => '1', 'z' => '0', 'nada' => '', 'lista' => ['1', '1', ['x' => '2']], 's' => 'texto'];
        $puertaGlobales = McpTool::forRoute('zz_jsb_globales', 'Zz', 'Zz', $esquemaVacio, 'zz-jsb-globales', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => $cuerpoMixto);
        $como($ids['root'], UsersModel::TYPE_USER_ROOT);
        $centinelas = ['post' => ['zz_post' => $sello], 'get' => ['zz_get' => $sello], 'request' => ['zz_request' => $sello], 'files' => ['zz_files' => ['name' => $sello]]];
        $ponerCentinelas = function () use ($centinelas): void {
            $_POST = $centinelas['post'];
            $_GET = $centinelas['get'];
            $_REQUEST = $centinelas['request'];
            $_FILES = $centinelas['files'];
        };
        $globalesAhora = fn(): array => ['post' => $_POST, 'get' => $_GET, 'request' => $_REQUEST, 'files' => $_FILES];
        $ponerCentinelas();
        $r = $despachar($puertaGlobales, $root, []);
        $vista = $vistas[0] ?? [];
        $check(($r['ok'] ?? null) === true && ($vista['post'] ?? null) === $comoFormulario && ($vista['request'] ?? null) === $comoFormulario && ($vista['parsed'] ?? null) === $comoFormulario, 'D4a DISCRIMINANTE: un cuerpo con entero, decimal, true, false, null y una lista anidada llega a $_POST, $_REQUEST y getParsedBody() todo en texto (true «1», false «0», null vacío)', (string) json_encode([$r, $vista], \JSON_UNESCAPED_UNICODE));
        $check(($vista['get'] ?? null) === [] && ($vista['files'] ?? null) === [] && $globalesAhora() === $centinelas, 'D4b la acción ve $_GET y $_FILES vacíos, y al terminar bien las cuatro globales son las de antes', (string) json_encode([$vista['get'] ?? null, $vista['files'] ?? null, $globalesAhora()]));
        $silencioAntes = Roles::getSilentMode();
        $ponerCentinelas();
        $r = $despachar($puertaPrueba('zz-jsb-lanza'), $root, []);
        $check(($r['status'] ?? null) === McpRouteDispatcher::STATUS_UNKNOWN && $globalesAhora() === $centinelas, 'D4c DISCRIMINANTE: la acción toca $_POST, $_REQUEST y $_FILES y LANZA → «no sé si se hizo», y las cuatro globales vuelven a las de antes', (string) json_encode([$r, $globalesAhora()]));
        $check(Roles::getSilentMode() === $silencioAntes, 'D4d DISCRIMINANTE: la acción cambia el modo silencioso de Roles y lanza → el modo vuelve al de antes', 'antes ' . json_encode($silencioAntes) . ', después ' . json_encode(Roles::getSilentMode()));
        Roles::setSilentMode($silencioAntes);
        $ponerCentinelas();
        $conObjeto = McpTool::forRoute('zz_jsb_objeto', 'Zz', 'Zz', $esquemaVacio, 'zz-jsb-globales', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => ['o' => new \stdClass()]);
        $antesObjeto = count($vistas);
        $r = $despachar($conObjeto, $root, []);
        $check(($r['status'] ?? null) === McpRouteDispatcher::STATUS_ERROR && count($vistas) === $antesObjeto && $globalesAhora() === $centinelas, 'D4e un cuerpo con un objeto (que un formulario no manda) no se ejecuta: error, sin correr la acción', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $ponerCentinelas();
        $ilegible = McpTool::forRoute('zz_jsb_ilegible', 'Zz', 'Zz', $esquemaVacio, 'zz-jsb-globales', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => ['lista' => [['x' => "zz\xE1"]]]);
        $antesIlegible = count($vistas);
        $erroresAntes = $lineasErrores();
        $r = $despachar($ilegible, $root, []);
        $check(($r['status'] ?? null) === McpRouteDispatcher::STATUS_FAILED && ($r['message'] ?? null) === Utf8InputMiddleware::message() && count($vistas) === $antesIlegible && $lineasErrores() === $erroresAntes && $globalesAhora() === $centinelas, 'D4e2 un cuerpo con un texto que no es UTF-8 no se ejecuta: lo dice, sin correr la acción y sin anotarlo como error', (string) json_encode($r, \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE));
        //El marcador: una ruta de prueba con {id:\d+}.
        $marcadas = [];
        (new Route('/zz-jsb-marcador/{id:\d+}[/]', function ($req, $res, $args = []) use (&$marcadas) {
            $marcadas[] = is_array($args) ? ($args['id'] ?? null) : null;
            $res->getBody()->write((string) json_encode(['success' => true, 'message' => 'zz-jsb marcado', 'values' => ['zz' => 1]]));
            return $res->withHeader('Content-Type', 'application/json');
        }, 'zz-jsb-marcador', 'POST', true, null, [UsersModel::TYPE_USER_ROOT]))->register(get_router());
        $rutasPrueba[] = 'zz-jsb-marcador';
        $puertaMarcador = McpTool::forRoute('zz_jsb_marcador', 'Zz', 'Zz', ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id'], 'additionalProperties' => false], 'zz-jsb-marcador', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => ['id' => $a['id']]);
        $bueno = $despachar($puertaMarcador, $root, ['id' => 42]);
        $check(($bueno['ok'] ?? null) === true && $marcadas === ['42'], 'D4f un id que cumple {id:\\d+} (42, entero) se ejecuta y la acción lo recibe como «42»', (string) json_encode([$bueno, $marcadas]));
        $malos = [];
        foreach (['abc', '4/2', '42 ', "42\n", '-1'] as $valor) {
            $r = $despachar($puertaMarcador, $root, ['id' => $valor]);
            if (($r['status'] ?? null) !== McpRouteDispatcher::STATUS_FAILED || ($r['message'] ?? null) !== McpProtocol::text('Argumento no admitido: «${name}».', ['${name}' => 'id'])) {
                $malos[] = $valor . ' ' . json_encode($r, \JSON_UNESCAPED_UNICODE);
            }
        }
        $check($malos === [] && $marcadas === ['42'], 'D4g DISCRIMINANTE: «abc», «4/2», «42 », «42» con salto de línea final y «-1» no cumplen la expresión → failed con «Argumento no admitido: «id».» y la acción NO corre', implode(' | ', $malos) . ' · corridas ' . json_encode($marcadas));
        $vacio = $despachar($puertaMarcador, $root, ['id' => '']);
        $check(($vacio['status'] ?? null) === McpRouteDispatcher::STATUS_FAILED && ($vacio['message'] ?? null) === McpProtocol::text('Falta el argumento «${name}».', ['${name}' => 'id']) && $marcadas === ['42'], 'D4h un id vacío → «Falta el argumento «id».», sin correr', (string) json_encode($vacio, \JSON_UNESCAPED_UNICODE));
        //Fuera de D4 (hallazgo del lote A): sin el menú cargado, la puerta lo carga antes de la acción.
        $registrarRuta('zz-jsb-menu', function ($req, $res) {
            if (!is_array(get_config('menus'))) {
                throw new \RuntimeException('zz-jsb: la acción no tiene el menú');
            }
            $res->getBody()->write((string) json_encode(['success' => true, 'message' => 'zz-jsb con menú', 'values' => ['zz' => 1]]));
            return $res->withHeader('Content-Type', 'application/json');
        });
        set_config('menus', null);
        $sinMenu = get_config('menus');
        $r = $despachar(McpTool::forRoute('zz_jsb_menu', 'Zz', 'Zz', $esquemaVacio, 'zz-jsb-menu', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT]), $root, []);
        $check($sinMenu === false && ($r['ok'] ?? null) === true && is_array(get_config('menus')), 'D4i DISCRIMINANTE: con el menú sin cargar (get_config() da false, no null), la puerta lo carga y la acción que lo usa termina bien, no «no sé si se hizo»', (string) json_encode([$sinMenu, $r], \JSON_UNESCAPED_UNICODE));
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        $_FILES = [];
        echoTerminal(' ');

        //─── H1 · Una ruta que borra pide una puerta destructive ──────────────────────────────────
        echoTerminal('[Q1] forRoute(): write solo sobre una ruta de alta, de marcar o de enviar (McpTool::WRITE_ROUTE_SEGMENT_PATTERN)');
        $conEfecto = fn(string $ruta, string $efecto): callable => fn() => McpTool::forRoute('zz_jrr_efecto', 'Zz', 'Zz', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id'], 'additionalProperties' => false], $ruta, $efecto, [McpTool::AUDIENCE_ASSISTANT]);
        $check($lanza($conEfecto('publications-category-admin-actions-delete', McpTool::EFFECT_WRITE), \InvalidArgumentException::class) && !$lanza($conEfecto('publications-category-admin-actions-delete', McpTool::EFFECT_DESTRUCTIVE), \Throwable::class) && $lanza($conEfecto('publications-category-admin-actions-edit', McpTool::EFFECT_WRITE), \InvalidArgumentException::class) && !$lanza($conEfecto('publications-category-admin-actions-edit', McpTool::EFFECT_DESTRUCTIVE), \Throwable::class) && !$lanza($conEfecto('publications-admin-actions-add', McpTool::EFFECT_WRITE), \Throwable::class), 'Q1a DISCRIMINANTE: write sobre publications-category-admin-actions-delete y -edit lanza y destructive se construye; write sobre publications-admin-actions-add, también');
        //Con las rutas aún sin registrar no se comprueba la ruta: así se prueba la regla sobre nombres que no existen.
        $iniciadas->setValue(null, false);
        try {
            $deAlta = ['zz-modulo-add', 'zz-modulo-actions-create', 'zz-modulo-send', 'zz-modulo-mark-read', 'zz-modulo-mark', 'zz-modulo-mark-all-read'];
            $deCambio = ['zz-modulo-save', 'zz-modulo-edit', 'zz-modulo-set', 'zz-modulo-toggle', 'zz-modulo-approve', 'zz-modulo-publish', 'push-avatars', 'zz-modulo-update', 'zz-addresses-save', 'zz-modulo-sender', 'zz-markdown-save', 'zz-modulo-marker', 'zz-modulo-delete'];
            $altaRechazada = array_values(array_filter($deAlta, fn(string $ruta): bool => $lanza($conEfecto($ruta, McpTool::EFFECT_WRITE), \Throwable::class)));
            $cambioAdmitido = array_values(array_filter($deCambio, fn(string $ruta): bool => !$lanza($conEfecto($ruta, McpTool::EFFECT_WRITE), \InvalidArgumentException::class)));
            $destructivaRechazada = array_values(array_filter(array_merge($deAlta, $deCambio), fn(string $ruta): bool => $lanza($conEfecto($ruta, McpTool::EFFECT_DESTRUCTIVE), \Throwable::class)));
        } finally {
            $iniciadas->setValue(null, true);
        }
        $check($altaRechazada === [], 'Q1b write sobre add, create, send y mark(-…) se construye', 'rechazadas: ' . implode(', ', $altaRechazada));
        $check($cambioAdmitido === [], 'Q1c DISCRIMINANTE (JRR S2-4): write sobre save, edit, set, toggle, approve, publish, push-avatars, update, «addresses», «sender» y delete lanza', 'admitidas: ' . implode(', ', $cambioAdmitido));
        $check($destructivaRechazada === [], 'Q1d destructive se construye sobre cualquiera de ellas', 'rechazadas: ' . implode(', ', $destructivaRechazada));
        echoTerminal(' ');

        //─── G1 · El permiso ES la ruta despachada ─────────────────────────────────────────────────
        echoTerminal('[G1] La ruta del permiso y la despachada son la misma');
        $puerta = $puertaAlta();
        $check($puerta->isRouteDoor() && $puerta->permissionRoute() === $rutaAlta && $puerta->actionRoute() === $rutaAlta, 'G1a forRoute(): la ruta del permiso es la de la acción');
        $noPuerta = new McpTool('zz_jro_no_puerta', 'Zz', 'Zz', $esquemaAlta, $rutaAlta, fn() => [], McpTool::EFFECT_WRITE);
        $r = $despachar($noPuerta, $root, ['name' => "{$prefijo}-no-puerta"]);
        $check($esRechazo($r) && $categorias("{$prefijo}-no-puerta") === 0, 'G1b una herramienta que no es puerta no se despacha', (string) json_encode($r));
        $forjada = $puertaAlta();
        (new \ReflectionProperty(McpTool::class, 'permissionRoute'))->setValue($forjada, 'admin');
        $r = $despachar($forjada, $root, ['name' => "{$prefijo}-forjada"]);
        $check($esRechazo($r) && $categorias("{$prefijo}-forjada") === 0, 'G1c DISCRIMINANTE: una puerta forjada con otra ruta de permiso se rechaza sin ejecutar', (string) json_encode($r));
        echoTerminal(' ');

        //─── Una ejecución con éxito, por el flujo real ────────────────────────────────────────────
        echoTerminal('[OK] Una puerta que crea una categoría, por PanelServer y la función de la puerta');
        McpToolRegistry::register($puertaAlta());
        $nombreOk = "{$prefijo}-categoria";
        $secretoNota = 'zz-nota-' . bin2hex(random_bytes(4));
        $argumentosOk = ['name' => $nombreOk, 'nota' => $secretoNota, 'author' => 'zz-autor-visible', 'keywords' => 'zz-claves-visibles'];
        $pide = PanelServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'zz_jro_categoria', 'arguments' => $argumentosOk]], $root);
        $check(($pide['result']['structuredContent']->{PanelServer::CONFIRMATION_REQUIRED} ?? null) === true && $categorias($nombreOk) === 0, 'OK1 DISCRIMINANTE: sin el «sí» (tools/call) no corre: pide la confirmación y no crea nada', mb_substr((string) json_encode($pide), 0, 200));
        $hecho = $confirmado('zz_jro_categoria', $argumentosOk, $root);
        $check(($hecho['ok'] ?? null) === true && is_string($hecho['result']['message'] ?? null) && $hecho['result']['message'] !== '' && $categorias($nombreOk) === 1, 'OK2 confirmada: ok, con el mensaje de la acción, y la categoría existe', (string) json_encode($hecho));
        $filaOk = $filasRegistro(McpRouteDispatcher::LOG_DONE, $nombreOk);
        $textoOk = (string) json_encode($filaOk, \JSON_UNESCAPED_UNICODE);
        if ($conRegistro) {
            $check((count($filaOk) === 1 && str_contains($textoOk, 'zz_jro_categoria') && str_contains($textoOk, $rutaAlta) && str_contains($textoOk, 'zz-autor-visible') && str_contains($textoOk, 'zz-claves-visibles') && str_contains($textoOk, "{$prefijo}-root") && str_contains($textoOk, 'panel')), 'OK3 su fila en el registro: quién, capa, herramienta, ruta y los argumentos de la lista blanca', mb_substr($textoOk, 0, 400));
        }
        $check(!str_contains($textoOk, $secretoNota), 'OK4 DISCRIMINANTE: el argumento marcado como sensible (sin ser secreto: los secretos no se declaran, V2) no llega al registro');
        $leidaOk = strReplaceTemplate((string) ($filaOk[0]['textMessage'] ?? ''), (array) json_decode((string) ($filaOk[0]['textMessageVariables'] ?? ''), true));
        $finales = array_map(fn(string $r): string => McpRouteDispatcher::loggedResult($r), ['HTTP 200: Creada.', 'sin sesión', 'HTTP 200: ¡Hecho!', 'a…']);
        $check($deRegistro(str_contains($leidaOk, 'Resultado: HTTP 200') && !str_contains($leidaOk, '..')) && $finales === ['HTTP 200: Creada', 'sin sesión', 'HTTP 200: ¡Hecho!', 'a…'], 'OK5 DISCRIMINANTE (JRR S-2): la fila leída no tiene «..» tras el mensaje de la acción; loggedResult() quita solo el punto final', mb_substr($leidaOk, 0, 300) . ' · ' . json_encode($finales, \JSON_UNESCAPED_UNICODE));
        echoTerminal('      petición: ' . (string) json_encode(McpRouteDispatcher::loggableArguments($puertaAlta(), $argumentosOk), \JSON_UNESCAPED_UNICODE));
        echoTerminal('      respuesta: ' . (string) json_encode($hecho, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        echoTerminal('      fila: ' . (string) json_encode(array_intersect_key($filaOk[0] ?? [], array_flip(['textMessageVariables', 'createdBy'])), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        echoTerminal(' ');

        //─── H8 · Fuera de su flujo no se ejecuta ──────────────────────────────────────────────────
        echoTerminal('[H8] executeConfirmed(), McpTool::call() y McpRouteDispatcher::run() desde fuera de su flujo');
        $directa = McpToolRegistry::get('zz_jro_categoria');
        $check($directa !== null && $lanza(fn() => PanelServer::executeConfirmed('zz_jro_categoria', ['name' => "{$prefijo}-h8a"], $root), \LogicException::class) && $categorias("{$prefijo}-h8a") === 0, 'H8a DISCRIMINANTE: executeConfirmed() llamado desde aquí lanza LogicException y no crea nada');
        $check($directa !== null && $lanza(fn() => $directa->call($root, ['name' => "{$prefijo}-h8b"]), \LogicException::class) && $categorias("{$prefijo}-h8b") === 0, 'H8b DISCRIMINANTE: McpTool::call() llamado desde aquí lanza LogicException y no crea nada');
        $check($directa !== null && $lanza(fn() => McpRouteDispatcher::run($directa, $root, ['name' => [$lang => "{$prefijo}-h8c"], 'baseLang' => $lang]), \LogicException::class) && $categorias("{$prefijo}-h8c") === 0, 'H8c DISCRIMINANTE: McpRouteDispatcher::run() llamado desde aquí lanza LogicException y no crea nada');
        echoTerminal(' ');

        //─── G4 · G12 · El usuario es el de la sesión ──────────────────────────────────────────────
        echoTerminal('[G4/G12] El usuario de la herramienta tiene que ser el de la sesión');
        $como($ids['root'], UsersModel::TYPE_USER_ROOT);
        $r = $despachar($puerta, $adminGral, ['name' => "{$prefijo}-g4"]);
        $check($esRechazo($r) && $categorias("{$prefijo}-g4") === 0, 'G4 DISCRIMINANTE: con la sesión de root y la herramienta a nombre de otro → rechazo y nada creado', (string) json_encode($r));
        $como(null, null);
        $r = $despachar($puerta, $root, ['name' => "{$prefijo}-g12"]);
        $check($esRechazo($r) && $categorias("{$prefijo}-g12") === 0, 'G12 DISCRIMINANTE: sin usuario de sesión → falla cerrada y nada creado', (string) json_encode($r));
        echoTerminal(' ');

        //─── G13 · El permiso del rol ──────────────────────────────────────────────────────────────
        echoTerminal('[G13] Un tipo de usuario sin la ruta (sin DefaultAccessControlModules en categorías)');
        $como($ids['general'], UsersModel::TYPE_USER_GENERAL);
        $r = $despachar($puerta, $general, ['name' => "{$prefijo}-g13"]);
        $check(!Roles::hasPermissions($rutaAlta, UsersModel::TYPE_USER_GENERAL, true) && $esRechazo($r) && $categorias("{$prefijo}-g13") === 0, 'G13 DISCRIMINANTE: el usuario general no tiene la ruta → rechazo y nada creado', (string) json_encode($r));
        echoTerminal(' ');

        //─── G14 · El mantenimiento ────────────────────────────────────────────────────────────────
        echoTerminal('[G14] Con el mantenimiento encendido para ese rol');
        $como($ids['adminGral'], UsersModel::TYPE_USER_ADMIN_GRAL);
        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT]);
        try {
            $r = $despachar($puerta, $adminGral, ['name' => "{$prefijo}-g14"]);
        } finally {
            set_config(MaintenanceMode::ENABLED_CONFIG, $antes['maintenance']);
            set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $antes['maintenanceRoles']);
        }
        $check(Roles::hasPermissions($rutaAlta, UsersModel::TYPE_USER_ADMIN_GRAL, true) && $esRechazo($r) && $categorias("{$prefijo}-g14") === 0, 'G14 DISCRIMINANTE: un administrador general con permiso, en mantenimiento → rechazo y nada creado', (string) json_encode($r));
        $r = $despachar($puerta, $adminGral, ['name' => "{$prefijo}-g14-apagado"]);
        $check(($r['ok'] ?? null) === true && $categorias("{$prefijo}-g14-apagado") === 1 && get_config(MaintenanceMode::ENABLED_CONFIG) === $antes['maintenance'], 'G14b con el mantenimiento como estaba, el mismo usuario sí crea (y la configuración quedó restaurada)', (string) json_encode($r));
        echoTerminal(' ');

        //─── G6 · Un id en un alta ─────────────────────────────────────────────────────────────────
        echoTerminal('[G6] Un id en el cuerpo de un alta no la convierte en edición');
        $como($ids['root'], UsersModel::TYPE_USER_ROOT);
        $existente = (int) $database->query('SELECT id FROM `' . PublicationCategoryMapper::TABLE . '` WHERE name = ' . $database->quote($nombreOk))->fetchColumn();
        $huellaExistente = $huella(PublicationCategoryMapper::TABLE, $existente);
        $conId = McpTool::forRoute('zz_jro_categoria_con_id', 'Zz', 'Zz', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']], 'required' => ['id', 'name'], 'additionalProperties' => false], $rutaAlta, McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => ['id' => $a['id'], 'name' => [$lang => $a['name']], 'baseLang' => $lang]);
        $r = $despachar($conId, $root, ['id' => $existente, 'name' => "{$prefijo}-g6"]);
        $check(($r['ok'] ?? null) === false && ($r['status'] ?? null) === McpRouteDispatcher::STATUS_FAILED && ($r['message'] ?? null) === __(\PiecesPHP\Core\BaseController::OPERATION_LANG_GROUP, 'La operación solicitada no corresponde con la ruta utilizada.') && $categorias("{$prefijo}-g6") === 0 && $huella(PublicationCategoryMapper::TABLE, $existente) === $huellaExistente, 'G6 DISCRIMINANTE: el alta con id → fallo con el mensaje de rejectOperationMismatch, nada creado y la existente intacta', (string) json_encode($r));
        echoTerminal(' ');

        //─── G10 · success=false es un fallo ───────────────────────────────────────────────────────
        echoTerminal('[G10] success=false de la acción es un fallo con su mensaje, nunca «Hecho»');
        McpToolRegistry::register(McpTool::forRoute('zz_jro_categoria_edita', 'Zz editar categoría', 'Zz', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']], 'required' => ['id', 'name'], 'additionalProperties' => false], $rutaEdita, McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => ['id' => $a['id'], 'name' => [$lang => $a['name']], 'baseLang' => $lang]));
        $nombreG10 = "{$prefijo}-g10";
        $fallo = $confirmado('zz_jro_categoria_edita', ['id' => 2000000000, 'name' => $nombreG10], $root);
        $mensajeNoExiste = __(\Publications\PublicationsLang::LANG_GROUP, 'La categoría que intenta modificar no existe.');
        $check(($fallo['ok'] ?? null) === false && ($fallo['error'] ?? null) === $mensajeNoExiste && array_key_exists('result', $fallo) && $fallo['result'] === null && $categorias($nombreG10) === 0, 'G10 DISCRIMINANTE: editar una que no existe → ok false con el mensaje de la acción, no «Hecho»', (string) json_encode($fallo));
        $check($deRegistro(count($filasRegistro(McpRouteDispatcher::LOG_FAILED, $nombreG10)) === 1) && count($filasRegistro(McpRouteDispatcher::LOG_DONE, $nombreG10)) === 0, 'G10b queda en el registro como fallo, y no como hecho');
        echoTerminal(' ');

        //─── G2 · G3 · G5 · Documentos: el encargado de otra organización ──────────────────────────
        echoTerminal('[G2/G3/G5] El encargado de otra organización edita un documento ajeno');
        if (!DocumentsRoutes::enabled() || !OrganizationsRoutes::enabled()) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m G2, G3 y G5: esta instalación tiene Documentos u Organizaciones apagado.");
        } else {
            $orgA = $crearOrganizacion('a');
            $orgB = $crearOrganizacion('b');
            $ids['encargado'] = $crearUsuario('encargado-a', UsersModel::TYPE_USER_ADMIN_ORG, $orgA);
            $ids['a'] = $crearUsuario('general-a', UsersModel::TYPE_USER_GENERAL, $orgA);
            $ids['b'] = $crearUsuario('general-b', UsersModel::TYPE_USER_GENERAL, $orgB);
            $modeloA = new OrganizationMapper($orgA);
            $modeloA->administrator = $ids['encargado'];
            $modeloA->update();
            $encargado = new UserDataPackage($ids['encargado']);
            $tipo = $insertar(DocumentTypesMapper::TABLE, 'documentTypeName', "{$prefijo}-tipo", $ids['root']);
            $extraDocumento = ['documentType' => $tipo, 'description' => '', 'document' => "{$prefijo}/sin-archivo.pdf", 'documentImage' => ''];
            $deB = $insertar(DocumentsMapper::TABLE, 'documentName', "{$prefijo}-doc-b", $ids['b'], $extraDocumento);
            $deA = $insertar(DocumentsMapper::TABLE, 'documentName', "{$prefijo}-doc-a", $ids['a'], $extraDocumento);
            $puertaDocumento = McpTool::forRoute('zz_jro_documento_edita', 'Zz editar documento', 'Zz', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'documentName' => ['type' => 'string']], 'required' => ['id', 'documentName'], 'additionalProperties' => false], 'documents-admin-actions-edit', McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => ['id' => $a['id'], 'lang' => $lang, 'documentType' => $tipo, 'documentName' => $a['documentName'], 'description' => '']);

            $como($ids['encargado'], UsersModel::TYPE_USER_ADMIN_ORG);
            $_POST = ['zz_post_antes' => $sello];
            $_GET = ['zz_get_antes' => $sello];
            GenericHandler::setRouteName('zz-jro-ruta-antes');
            $nivel = ob_get_level();
            $antesB = $huella(DocumentsMapper::TABLE, $deB);
            $r = $despachar($puertaDocumento, $encargado, ['id' => $deB, 'documentName' => "{$prefijo}-doc-b-tocado"]);
            $check($esRechazo($r) && $huella(DocumentsMapper::TABLE, $deB) === $antesB, 'G2 DISCRIMINANTE: el encargado de A edita el documento de alguien de B → rechazo y el documento intacto', (string) json_encode($r));
            if ($conRegistro) {
                $check((count($filasRegistro(McpRouteDispatcher::LOG_REJECTED, "{$prefijo}-encargado-a")) === 1 && str_contains((string) json_encode($filasRegistro(McpRouteDispatcher::LOG_REJECTED, "{$prefijo}-encargado-a")), '403 de la acci')), 'G3 DISCRIMINANTE: el 403 que lanza la acción (HttpForbiddenException) es el rechazo uniforme, anotado como 403, no un error');
            }
            $check($_POST === ['zz_post_antes' => $sello] && $_GET === ['zz_get_antes' => $sello] && GenericHandler::requestContext()['route'] === 'zz-jro-ruta-antes' && ob_get_level() === $nivel, 'G5 DISCRIMINANTE: tras una acción que LANZA, $_POST, $_GET, el nombre de la ruta y los búferes de salida quedan como estaban', (string) json_encode([$_POST, $_GET, GenericHandler::requestContext()['route'], ob_get_level(), $nivel]));
            $antesA = $huella(DocumentsMapper::TABLE, $deA);
            $r = $despachar($puertaDocumento, $encargado, ['id' => $deA, 'documentName' => "{$prefijo}-doc-a-por-encargado"]);
            $check(($r['ok'] ?? null) === true && $huella(DocumentsMapper::TABLE, $deA) !== $antesA, 'G2b el mismo encargado edita el de alguien de SU organización: hecho (la puerta no niega de más)', (string) json_encode($r));
            $check($_POST === ['zz_post_antes' => $sello] && $_GET === ['zz_get_antes' => $sello] && GenericHandler::requestContext()['route'] === 'zz-jro-ruta-antes' && ob_get_level() === $nivel, 'G5b y tras una que termina bien, igual');
            echoTerminal(' ');

            //─── G7 · Los archivos de una puerta ──────────────────────────────────────────────────
            echoTerminal('[G7] Una puerta con archivos: solo los campos declarados, con su extensión y su tamaño, y solo subidas reales');
            //Los campos y sus tipos, los de DocumentsController::action(): «document» obligatorio con TYPE_ANY y
            //«documentImage» con TYPE_JPEG y TYPE_JPG, los dos con el tamaño por omisión de FileValidator.
            $camposDocumento = [
                McpTool::fileField('document', 'Zz documento', true, [\PiecesPHP\Core\Forms\FileValidator::TYPE_ANY]),
                McpTool::fileField('documentImage', 'Zz imagen', false, [\PiecesPHP\Core\Forms\FileValidator::TYPE_JPEG, \PiecesPHP\Core\Forms\FileValidator::TYPE_JPG]),
            ];
            $aceptaImagen = array_values(array_unique(array_map(fn(string $e): string => '.' . $e, array_merge(\PiecesPHP\Core\Forms\FileValidator::EXTENSIONS[\PiecesPHP\Core\Forms\FileValidator::TYPE_JPEG], \PiecesPHP\Core\Forms\FileValidator::EXTENSIONS[\PiecesPHP\Core\Forms\FileValidator::TYPE_JPG]))));
            $esquemaDocumento = ['type' => 'object', 'properties' => ['documentName' => ['type' => 'string', 'maxLength' => 100]], 'required' => ['documentName'], 'additionalProperties' => false];
            $puertaArchivos = McpTool::forRoute('zz_jrp_documento_alta', 'Zz crear documento', 'Zz', $esquemaDocumento, 'documents-admin-actions-add', McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => ['lang' => $lang, 'documentType' => $tipo, 'documentName' => $a['documentName'], 'description' => ''], [], $camposDocumento);
            $check($puertaArchivos->fileFields()[1]['accept'] === $aceptaImagen && $puertaArchivos->fileFields()[0]['accept'] === [] && $puertaArchivos->fileFields()[0]['required'] === true && $puertaArchivos->fileFields()[1]['maxBytes'] > 0, 'G7.0 los campos salen de los tipos de la acción (' . implode(' ', $aceptaImagen) . ' para la imagen, cualquiera para el documento) y su tamaño máximo', (string) json_encode($puertaArchivos->fileFields()));
            $check($lanza(fn() => McpTool::forRoute('zz_jrp_mal', 'Zz', 'Zz', $esquemaDocumento, 'documents-admin-actions-add', McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_ASSISTANT], null, [], [McpTool::fileField('documentName', 'Zz', true, [\PiecesPHP\Core\Forms\FileValidator::TYPE_ANY])]), \InvalidArgumentException::class) && $lanza(fn() => McpTool::fileField('zz', 'Zz', true, ['zz-tipo-que-no-existe']), \InvalidArgumentException::class), 'G7.1 un campo de archivo que se llama como un argumento, o con un tipo que FileValidator no conoce, no se declara');
            //ADR 0102: la guarda pasa de la declaración a la ejecución; la ejecución la prueba G7.1c.
            $externaArchivos = null;
            $mensajeExterna = null;
            try {
                $externaArchivos = McpTool::forRoute('zz_jsi_externa_archivos', 'Zz', 'Zz', $esquemaDocumento, 'documents-admin-actions-add', McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL], fn(array $a): array => ['lang' => $lang, 'documentType' => $tipo, 'documentName' => $a['documentName'], 'description' => ''], [], $camposDocumento);
            } catch (\InvalidArgumentException $e) {
                $mensajeExterna = $e->getMessage();
            }
            $check($externaArchivos !== null && $externaArchivos->servesAudience(McpTool::AUDIENCE_EXTERNAL) && count($externaArchivos->fileFields()) === 2 && !$lanza(fn() => McpTool::forRoute('zz_jsi_externa_sin_archivos', 'Zz', 'Zz', $esquemaDocumento, 'documents-admin-actions-add', McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_EXTERNAL]), \Throwable::class), 'G7.1b (ADR 0102): una puerta con archivos ya se declara para programas externos; la misma sin archivos, también', var_export($mensajeExterna, true));
            //RETORNO-IGNORADO: si ya existe da false; lo que importa es poder escribir dentro.
            @mkdir($temporal, 0700, true);
            $archivo = function (string $nombre, string $contenido) use ($temporal): string {
                $ruta = "{$temporal}/{$nombre}";
                //RETORNO-IGNORADO: archivo temporal de la prueba; si falla, la limpieza del finally lo cubre.
                file_put_contents($ruta, $contenido);
                return $ruta;
            };
            $subida = fn(string $ruta, string $nombre, ?int $tamano = null): array => ['name' => $nombre, 'type' => 'application/octet-stream', 'tmp_name' => $ruta, 'error' => \UPLOAD_ERR_OK, 'size' => $tamano ?? (int) filesize($ruta)];
            $pdf = $archivo('zz.pdf', "%PDF-1.4\nzz\n");
            $jpg = $archivo('zz.jpg', "\xFF\xD8\xFF\xE0zz");
            $php = $archivo('zz.php', '<?php echo 1;');
            $documentos = fn(): int => (int) $database->query('SELECT COUNT(*) FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ' . $database->quote("{$prefijo}-g7%"))->fetchColumn();
            $despacharArchivos = fn(string $nombre, array $archivos): array => (new \ReflectionMethod(McpRouteDispatcher::class, 'dispatch'))->invoke(null, $puertaArchivos, $root, $cuerpo($puertaArchivos, ['documentName' => "{$prefijo}-{$nombre}"]), ['documentName' => "{$prefijo}-{$nombre}"], McpRouteDispatcher::LAYER_PANEL, $archivos);
            $como($ids['root'], UsersModel::TYPE_USER_ROOT);
            //Desde ExternalServer pero no desde completeWithFiles(): un cierre con su ámbito. La clave es ficticia: no se llega a usar.
            $fueraDelTicket = \Closure::bind(fn(array $archivos): array => $externaArchivos->call($root, ['documentName' => "{$prefijo}-g71c"], $archivos, \PHP_INT_MAX), null, ExternalServer::class);
            $esperadoFuera = 'La herramienta MCP «zz_jsi_externa_archivos»: con archivos, ExternalServer solo la ejecuta desde ' . ExternalServer::COMPLETING_METHOD . '().';
            $mensajesFuera = [];
            foreach (['con el archivo' => ['document' => $subida($pdf, 'zz.pdf')], 'sin archivos' => []] as $caso => $archivosFuera) {
                try {
                    $mensajesFuera[$caso] = 'no lanzó: ' . json_encode($externaArchivos !== null ? $fueraDelTicket($archivosFuera) : null, \JSON_UNESCAPED_UNICODE);
                } catch (\LogicException $e) {
                    $mensajesFuera[$caso] = $e->getMessage();
                }
            }
            $check(array_unique(array_values($mensajesFuera)) === [$esperadoFuera] && count($mensajesFuera) === 2 && $documentos() === 0, 'G7.1c DISCRIMINANTE (ADR 0102): la capa externa no ejecuta una puerta con archivos fuera de completeWithFiles(), con el archivo ni sin él: lo para McpTool::call(), y nada guardado', (string) json_encode($mensajesFuera, \JSON_UNESCAPED_UNICODE));
            $motivo = fn(string $nombre): string => (string) json_encode($filasRegistro(McpRouteDispatcher::LOG_REJECTED, "{$prefijo}-{$nombre}"), \JSON_UNESCAPED_UNICODE);
            $r = $despacharArchivos('g7a', ['document' => $subida($pdf, 'zz.pdf'), 'zzOtroCampo' => $subida($jpg, 'zz.jpg')]);
            $check($esRechazo($r) && $deRegistro(str_contains($motivo('g7a'), 'campo no declarado')) && $documentos() === 0, 'G7a DISCRIMINANTE: un archivo en un campo no declarado → rechazo uniforme, anotado como tal, nada guardado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
            $r = $despacharArchivos('g7b', ['document' => $subida($pdf, 'zz.pdf'), 'documentImage' => $subida($php, 'zz.php')]);
            $mensajeTipo = McpProtocol::text('El archivo «${label}» no es de un tipo admitido (${accept}).', ['${label}' => 'Zz imagen', '${accept}' => implode(', ', $aceptaImagen)]);
            $check(($r['status'] ?? null) === McpRouteDispatcher::STATUS_REJECTED && ($r['message'] ?? null) === $mensajeTipo && $documentos() === 0, 'G7b DISCRIMINANTE: un .php en la imagen → rechazo «no es de un tipo admitido», nada guardado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
            $r = $despacharArchivos('g7c', ['document' => $subida($pdf, 'zz.pdf'), 'documentImage' => $subida($jpg, 'zz.jpg', $camposDocumento[1]['maxBytes'] + 1)]);
            $check(($r['status'] ?? null) === McpRouteDispatcher::STATUS_REJECTED && str_contains((string) ($r['message'] ?? ''), 'Zz imagen') && ($r['message'] ?? null) !== $rechazo && $deRegistro(str_contains($motivo('g7c'), 'de documentImage: ' . ($camposDocumento[1]['maxBytes'] + 1) . ' > ')) && $documentos() === 0, 'G7c DISCRIMINANTE: una imagen de un byte más que su máximo → rechazo «pasa del tamaño máximo», anotado con su tamaño, nada guardado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
            $r = $despacharArchivos('g7d', ['documentImage' => $subida($jpg, 'zz.jpg')]);
            $check(($r['status'] ?? null) === McpRouteDispatcher::STATUS_REJECTED && ($r['message'] ?? null) === McpProtocol::text('Elige el archivo «${label}» antes de confirmar.', ['${label}' => 'Zz documento']) && $documentos() === 0, 'G7d DISCRIMINANTE: sin el archivo obligatorio → «Elige el archivo…», nada guardado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
            $r = $despacharArchivos('g7e', ['document' => $subida($pdf, 'zz.pdf'), 'documentImage' => $subida($jpg, 'zz.jpg')]);
            $check($esRechazo($r) && $deRegistro(str_contains($motivo('g7e'), 'no es una subida real')) && $documentos() === 0, 'G7e DISCRIMINANTE: archivos de disco con el campo, la extensión y el tamaño buenos, pero que no son una subida de esta petición → rechazo sin ejecutar, nada guardado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
            $r = (new \ReflectionMethod(PanelServer::class, 'runConfirmed'))->invoke(null, 'zz_jro_categoria', ['name' => "{$prefijo}-g7f"], $root, ['document' => $subida($pdf, 'zz.pdf')]);
            $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === $rechazo && $categorias("{$prefijo}-g7f") === 0 && $deRegistro(str_contains($motivo('g7f'), 'campo no declarado')), 'G7f por el flujo real (runConfirmed): un archivo a una puerta que no declara campos de archivo → rechazo y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

            //H8 (JRQ): nunca un script del servidor ni un archivo oculto, aunque el campo admita cualquier tipo; y el contenido,
            //con FileValidator. Una puerta de prueba con una imagen PNG (no corre: todo se rechaza antes de ejecutar).
            $puertaPng = McpTool::forRoute('zz_jrq_documento_png', 'Zz', 'Zz', $esquemaDocumento, 'documents-admin-actions-add', McpTool::EFFECT_WRITE, [McpTool::AUDIENCE_ASSISTANT], fn(array $a): array => ['lang' => $lang, 'documentType' => $tipo, 'documentName' => $a['documentName'], 'description' => ''], [], [McpTool::fileField('document', 'Zz documento', true, [\PiecesPHP\Core\Forms\FileValidator::TYPE_ANY]), McpTool::fileField('documentImage', 'Zz imagen', false, [\PiecesPHP\Core\Forms\FileValidator::TYPE_PNG])]);
            $check(!array_key_exists('types', $puertaPng->fileFields()[0]) && $puertaPng->fileTypes('documentImage') === [\PiecesPHP\Core\Forms\FileValidator::TYPE_PNG], 'Q8.0 (JRQ H8) fileFields() anuncia los cinco campos del contrato (sin los tipos), y fileTypes() da los de FileValidator');
            $pngPhp = $archivo('zz-png.png', "<?php echo 'zz'; ?>\n");
            $htaccess = $archivo('zz-htaccess', "Options +ExecCGI\n");
            $despacharPng = fn(string $nombre, array $archivos): array => (new \ReflectionMethod(McpRouteDispatcher::class, 'dispatch'))->invoke(null, $puertaPng, $root, $cuerpo($puertaPng, ['documentName' => "{$prefijo}-{$nombre}"]), ['documentName' => "{$prefijo}-{$nombre}"], McpRouteDispatcher::LAYER_PANEL, $archivos);
            $noSeAdmite = McpProtocol::text('El archivo «${label}» no se admite.', ['${label}' => 'Zz documento']);
            $casosH8 = [
                'h8php' => [['document' => $subida($php, 'zz.php')], $noSeAdmite, 'nombre no admitido'],
                'h8phtml' => [['document' => $subida($php, 'zz.phtml')], $noSeAdmite, 'nombre no admitido'],
                'h8doble' => [['document' => $subida($php, 'zz.php.pdf')], $noSeAdmite, 'nombre no admitido'],
                'h8htaccess' => [['document' => $subida($htaccess, '.htaccess')], $noSeAdmite, 'nombre no admitido'],
                'h8png' => [['document' => $subida($pdf, 'zz.pdf'), 'documentImage' => $subida($pngPhp, 'zz.png')], McpProtocol::text('El archivo «${label}» no es de un tipo admitido (${accept}).', ['${label}' => 'Zz imagen', '${accept}' => '.png']), 'contenido de documentImage'],
            ];
            $falloH8 = [];
            foreach ($casosH8 as $nombre => [$archivos, $mensaje, $motivoEsperado]) {
                $r = $despacharPng($nombre, $archivos);
                if (($r['status'] ?? null) !== McpRouteDispatcher::STATUS_REJECTED || ($r['message'] ?? null) !== $mensaje || !$deRegistro(str_contains($motivo($nombre), $motivoEsperado))) {
                    $falloH8[] = $nombre . ' ' . json_encode($r, \JSON_UNESCAPED_UNICODE) . ' ' . mb_substr($motivo($nombre), 0, 300);
                }
            }
            $check($falloH8 === [] && $documentos() === 0, 'Q8a DISCRIMINANTE (JRQ H8): .php, .phtml, .php.pdf y .htaccess en un campo que admite cualquier tipo, y un PNG que por dentro es PHP → rechazados antes de ejecutar, cada uno con su motivo', implode(' | ', $falloH8));
            $r = $despacharPng('h8bueno', ['document' => $subida($pdf, 'zz.pdf')]);
            $check($esRechazo($r) && $deRegistro(str_contains($motivo('h8bueno'), 'no es una subida real')), 'Q8b un PDF corriente en el mismo campo pasa todo eso y solo lo para la subida real (en el terminal)', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'c2 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        echoTerminal('[z] Limpieza');
        foreach ($claves as $clave) {
            McpToolRegistry::remove($clave);
        }
        foreach ($rutasPrueba as $nombre) {
            get_router()->getRouteCollector()->removeNamedRoute($nombre);
        }
        set_config('_routes_', $rutasAntes);
        $rolesPropiedad->setValue(null, $rolesAntes);
        foreach ((array) glob("{$temporal}/*") as $resto) {
            //RETORNO-IGNORADO: lo comprueba z2.
            if (is_string($resto) && is_file($resto)) { unlink($resto); }
        }
        if (is_dir($temporal)) {
            //RETORNO-IGNORADO: lo comprueba z2.
            rmdir($temporal);
        }
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        $_FILES = [];
        GenericHandler::setRouteName(null);
        set_config('current_user', $antes['current_user']);
        set_config('pcsphp_current_user_stored', $antes['stored']);
        set_config('menus', $antes['menus']);
        set_config(MaintenanceMode::ENABLED_CONFIG, $antes['maintenance']);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $antes['maintenanceRoles']);
        $rolActual->setValue(null, $rolAntes);
        try {
            $categoriasCreadas = $database->query('SELECT id FROM `' . PublicationCategoryMapper::TABLE . '` WHERE name LIKE ' . $database->quote("{$prefijo}%"))->fetchAll(\PDO::FETCH_COLUMN);
            $aprobaciones = SystemApprovalsMapper::model();
            $todas = [DocumentsMapper::TABLE => $filas[DocumentsMapper::TABLE], DocumentTypesMapper::TABLE => $filas[DocumentTypesMapper::TABLE], PublicationCategoryMapper::TABLE => array_map('intval', $categoriasCreadas), OrganizationMapper::TABLE => $organizaciones, UsersModel::TABLE => $usuarios];
            foreach ($todas as $tabla => $listaIds) {
                foreach ($listaIds as $id) {
                    $aprobaciones->resetAll();
                    //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                    $aprobaciones->delete(new WhereSegment([
                        new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, $tabla),
                        new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                    ]))->execute();
                    //Los documentos antes que los tipos: su clave foránea apunta al tipo.
                    if ($tabla !== UsersModel::TABLE && $tabla !== OrganizationMapper::TABLE) {
                        $database->prepare("DELETE FROM `{$tabla}` WHERE id = ?")->execute([$id]);
                    }
                }
            }
            //El registro de eventos: lo que anotaron la puerta y las acciones con estos usuarios (createdBy tiene clave
            //foránea al usuario) y lo anotado sin sesión a su nombre.
            if ($usuarios !== []) {
                $marcas = implode(', ', array_fill(0, count($usuarios), '?'));
                $database->prepare('DELETE FROM `' . LogsMapper::TABLE . "` WHERE id > ? AND (createdBy IN ({$marcas}) OR textMessageVariables LIKE ?)")->execute(array_merge([$maxLog], $usuarios, ['%' . $prefijo . '%']));
            }
            foreach ($organizaciones as $id) {
                $database->prepare('UPDATE `' . OrganizationMapper::TABLE . '` SET modifiedBy = NULL WHERE id = ?')->execute([$id]);
            }
            foreach ($usuarios as $id) {
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $perfiles = UserProfileMapper::model();
                $perfiles->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $perfiles->delete(['belongsTo' => $id])->execute();
            }
            //Las organizaciones apuntan a sus usuarios (createdBy) y los usuarios a su organización: primero se sacan los
            //usuarios de las de la prueba, luego se borran ellas y al final ellos.
            $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET organization = ? WHERE username LIKE ?')->execute([OrganizationMapper::INITIAL_ID_GLOBAL, "{$prefijo}%"]);
            foreach ($organizaciones as $id) {
                $database->prepare('DELETE FROM `' . OrganizationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
            $usuariosModelo = UsersModel::model();
            $usuariosModelo->resetAll();
            //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
            $usuariosModelo->delete(new WhereSegment([WhereItem::like('username', "{$prefijo}%")]))->execute();
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $restos = 0;
        foreach (array_merge($filas, [OrganizationMapper::TABLE => $organizaciones]) as $tabla => $listaIds) {
            foreach ($listaIds as $id) {
                $restos += (int) $database->query("SELECT COUNT(*) FROM `{$tabla}` WHERE id = " . (int) $id)->fetchColumn();
            }
        }
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . PublicationCategoryMapper::TABLE . '` WHERE name LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ' . $maxLog . ' AND textMessageVariables LIKE ' . $database->quote("%{$prefijo}%"))->fetchColumn();
        $check($restos === 0, 'z1 no queda ninguna fila de la prueba (categorías, documentos, organizaciones, usuarios y registro)', "quedan {$restos}");
        $restosRutas = array_filter($rutasPrueba, fn(string $nombre): bool => get_route_info($nombre) !== null);
        $check(!is_dir($temporal) && $restosRutas === [] && !Roles::hasPermissions('zz-jrp-html', UsersModel::TYPE_USER_ROOT, true), 'z2 no quedan los archivos temporales, ni las rutas de prueba, ni su permiso');
    }

    return $balance();

})->setDescription('La puerta del MCP a las acciones (ADR 0097): forRoute() rechaza al construir una ruta GET, sin require_login o inexistente y el efecto read (G11); la ruta del permiso es la despachada (G1); el despachador exige el usuario de la sesión (G4, G12), el permiso del rol (G13) y el mantenimiento (G14); sincroniza y restaura $_POST/$_GET y el nombre de la ruta (G2, G5); el 403 de la acción es el rechazo uniforme (G3); un id en un alta y success=false son fallos con su mensaje (G6, G10); una ejecución real con su fila de registro sin secretos; y fuera de su flujo no se ejecuta (H8). Crea y borra usuarios, organizaciones, documentos, categorías y sus filas del registro.')->setEffects([CliActions::EFFECT_DATABASE])->register();
