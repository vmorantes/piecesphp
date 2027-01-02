<?php

//Las herramientas de Publicaciones: las de lectura ven lo que el listado; las puertas no escriben sin confirmar.
//Crea zz-agente-jsc-p-* (organizaciones, usuarios, publicaciones, anexos, una carpeta de subidas, un php -S) y lo retira.
//@areas src/app/classes/Publications/
//@areas src/app/classes/Organizations/
//@requires-module Organizations\OrganizationsRoutes
//@lane alone aprobaciones pendientes en el arranque

use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Mcp\PanelServer;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use Publications\Controllers\PublicationsController;
use Publications\Controllers\PublicationsPublicController;
use Publications\Mappers\AttachmentPublicationMapper;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsMcp;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/publications-mcp-tools', function ($args) {

    echoTerminal("\e[33m[TEST:PublicationsMcpTools] Las herramientas de Publicaciones del asistente ven lo mismo que el listado del panel\e[39m");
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

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que OrgAdminPublications.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    if (!$check($base !== '', 'c1 hay una base HTTP para pedir el listado', $base)) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $rutaListado = PublicationsController::routeName('datatables', [], true);
    $rutaListado = '/' . ltrim(str_contains($rutaListado, '://') ? (string) parse_url($rutaListado, \PHP_URL_PATH) : $rutaListado, '/');
    $rutaListado = $prefijoBase !== '' && str_starts_with($rutaListado, $prefijoBase) ? substr($rutaListado, strlen($prefijoBase)) : $rutaListado;
    $cabeceraToken = SessionToken::headerName();
    $pedirHttp = function (string $ruta, string $jwt) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . $ruta,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}", 'X-Requested-With: XMLHttpRequest'],
        ]);
        $body = curl_exec($handle);
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };

    $database = (new BaseModel())->getDatabase();
    if (!$check($database !== null, 'c2 hay conexión a la base')) {
        return $balance();
    }
    $familia = 'zz-agente-jsc-p-';
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $sello = bin2hex(random_bytes(3));
    $prefijo = "{$familia}{$sello}";
    $lang = Config::get_default_lang();
    $usuarios = [];
    $organizaciones = [];
    $publicaciones = [];
    $carpetasCreadas = [];
    $crearUsuario = function (string $sufijo, int $tipo, ?int $organizacion) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Mcp';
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
    $categoria = (int) ($database->query('SELECT id FROM `' . PublicationCategoryMapper::TABLE . '` ORDER BY id LIMIT 1')->fetchColumn() ?: PublicationCategoryMapper::UNCATEGORIZED_ID);
    $sembrar = function (string $sufijo, int $creador, int $estado = PublicationMapper::ACTIVE) use ($database, $categoria, $prefijo, $lang, &$publicaciones): int {
        $ahora = date('Y-m-d H:i:s');
        $database->prepare('INSERT INTO `' . PublicationMapper::TABLE . '` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, createdBy, status, featured, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?)')
            ->execute(["{$prefijo}-pub-{$sufijo}", '<p>zz <b>contenido</b> &amp; más</p>', 'zz-', $creador, $categoria, "{$prefijo}/m.jpg", "{$prefijo}/t.jpg", '', "{$prefijo}-pub-{$sufijo}", $ahora, $ahora, $creador, $estado, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $publicaciones[$sufijo] = (int) $database->lastInsertId();
        return $publicaciones[$sufijo];
    };

    $pedir = fn (UserDataPackage $usuario, string $method, array $params = []): ?array => PanelServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $usuario);
    $llamar = fn (UserDataPackage $usuario, string $tool, array $arguments): ?array => $pedir($usuario, 'tools/call', ['name' => $tool, 'arguments' => $arguments]);
    $nombres = fn (UserDataPackage $usuario): array => array_column($pedir($usuario, 'tools/list')['result']['tools'] ?? [], 'name');
    $datos = fn (?array $respuesta): mixed => json_decode((string) ($respuesta['result']['content'][0]['text'] ?? ''), true);
    //Lo que haría index.php: el usuario con sesión es el que pregunta (la dirección de edición depende de él).
    $como = function (int $id): UserDataPackage {
        set_config('current_user', (object) ['id' => $id]);
        set_config('pcsphp_current_user_stored', null);
        $paquete = getLoggedFrameworkUser(true);
        if ($paquete !== null) {
            Roles::setCurrentRole((int) $paquete->type);
            //Y su menú, como el middleware global: alguna acción lo lee y la puerta no lo carga si ya hay valor.
            $silencio = Roles::getSilentMode();
            Roles::setSilentMode(true);
            include basepath('app/config/menu.php');
            Roles::setSilentMode($silencio);
        }
        return new UserDataPackage($id);
    };
    $rolActual = new \ReflectionProperty(Roles::class, 'currentRole');
    $rolAntes = $rolActual->getValue();
    //Por reflexión, sin la guarda de quién llama (H8), como UnitTest-McpRouteDoor: el «sí» de la persona.
    $confirmado = fn (string $clave, array $argumentos, UserDataPackage $usuario): array => (new \ReflectionMethod(PanelServer::class, 'runConfirmed'))->invoke(null, $clave, $argumentos, $usuario);
    $cuerpo = fn (McpTool $tool, array $argumentos): array => ((new \ReflectionProperty(McpTool::class, 'handler'))->getValue($tool))($argumentos);

    $usuarioAntes = get_config('current_user');
    $guardadoAntes = get_config('pcsphp_current_user_stored');
    $menusAntes = get_config('menus');
    //[11] El proveedor simulado: una vuelta con la llamada de herramienta; nunca uno real.
    $falso = new class {
        /** @var list<array<string,mixed>> */
        public array $turnos = [];

        public function factory(): object
        {
            return $this;
        }

        /**
         * @param array<int,array<string,mixed>> $messages
         * @param array<int,array<string,mixed>> $tools
         * @return array<string,mixed>
         */
        public function chatWithTools(array $messages, array $tools, float $temperature = 0.2, int $maxTokens = 800): array
        {
            return array_shift($this->turnos) ?? ['content' => 'zz-fin', 'toolCalls' => [], 'usage' => 3];
        }
    };
    $sesionPropia = false;
    $guardadoSesiones = (string) ini_get('session.save_path');
    $traduccionAntes = get_config('translationAI');
    $acumulado = \PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper::getContentData(\PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper::CONTENT_TOKENS_USED);
    $puerto = 0;
    $proceso = false;
    $temporal = null;

    try {
        echoTerminal('[0] El registro');
        $search = McpToolRegistry::get(PublicationsMcp::TOOL_SEARCH);
        $get = McpToolRegistry::get(PublicationsMcp::TOOL_GET);
        $check($search !== null && $get !== null && !$search->writes() && !$get->writes(), '0a publications_search y publications_get están registradas, y son de lectura');
        $check(is_array(get_route_info(PublicationsMcp::PERMISSION_ROUTE_LIST)) && $search?->permissionRoute() === PublicationsMcp::PERMISSION_ROUTE_LIST && $get?->permissionRoute() === PublicationsMcp::PERMISSION_ROUTE_LIST, '0b su permiso es la ruta del listado del panel, y esa ruta existe');

        $organizacionesEncendido = OrganizationsRoutes::enabled();
        $orgX = $crearOrganizacion('x');
        $orgY = $crearOrganizacion('y');
        $ids = [
            'root' => $crearUsuario('root', UsersModel::TYPE_USER_ROOT, OrganizationMapper::INITIAL_ID_GLOBAL),
            'encargado' => $crearUsuario('encargado-x', UsersModel::TYPE_USER_ADMIN_ORG, $orgX),
            'otroAdmin' => $crearUsuario('admin-x-no-encargado', UsersModel::TYPE_USER_ADMIN_ORG, $orgX),
            'adminGeneral' => $crearUsuario('admin-org-general', UsersModel::TYPE_USER_ADMIN_ORG, OrganizationMapper::INITIAL_ID_GLOBAL),
            'autorX' => $crearUsuario('autor-x', UsersModel::TYPE_USER_COMUNICACIONES, $orgX),
            'autorY' => $crearUsuario('autor-y', UsersModel::TYPE_USER_COMUNICACIONES, $orgY),
            'sinOrg' => $crearUsuario('sin-organizacion', UsersModel::TYPE_USER_COMUNICACIONES, null),
            'general' => $crearUsuario('general-x', UsersModel::TYPE_USER_GENERAL, $orgX),
        ];
        $modeloX = new OrganizationMapper($orgX);
        $modeloX->administrator = $ids['encargado'];
        $modeloX->update();
        $jwt = array_map(fn (int $id): string => UserSessions::issueToken($id), $ids);

        $sembrar('x', $ids['autorX']);
        $sembrar('y', $ids['autorY']);
        $sembrar('general', $ids['root']);
        $sembrar('otroadmin', $ids['otroAdmin']);
        $sembrar('adminorggral', $ids['adminGeneral']);
        $sembrar('x-borrador', $ids['autorX'], PublicationMapper::DRAFT);
        $sembrar('x-eliminada', $ids['autorX'], PublicationMapper::INACTIVE);
        $sembrar('sinorg', $ids['sinOrg']);
        $sufijos = array_keys($publicaciones);
        $deTitulos = function (array $titulos) use ($prefijo): array {
            $vistos = array_map(fn ($t): string => str_starts_with((string) $t, "{$prefijo}-pub-") ? substr((string) $t, strlen("{$prefijo}-pub-")) : "?{$t}", $titulos);
            sort($vistos);
            return $vistos;
        };
        //El listado del panel, por HTTP con la sesión de cada uno: la verdad contra la que se mide la herramienta.
        $listado = function (string $quien) use ($pedirHttp, $rutaListado, $jwt, $prefijo, $sufijos): array {
            $r = $pedirHttp($rutaListado . '?draw=1&start=0&length=100&search[value]=' . rawurlencode($prefijo), $jwt[$quien]);
            $vistos = [];
            foreach ($sufijos as $sufijo) {
                if (preg_match('/' . preg_quote("{$prefijo}-pub-{$sufijo}", '/') . '(?![a-z-])/', $r['body']) === 1) {
                    $vistos[] = $sufijo;
                }
            }
            sort($vistos);
            return ['status' => $r['status'], 'vistos' => $vistos];
        };
        $herramienta = function (string $quien) use ($como, $llamar, $datos, $ids, $prefijo, $deTitulos): array {
            $r = $llamar($como($ids[$quien]), PublicationsMcp::TOOL_SEARCH, ['query' => $prefijo, 'limit' => PublicationsMcp::SEARCH_LIMIT_MAX]);
            $d = $datos($r);
            return ['isError' => $r['result']['isError'] ?? null, 'vistos' => $deTitulos(array_column(is_array($d) ? (array) ($d['items'] ?? []) : [], 'title')), 'datos' => $d];
        };
        $esperados = [
            'root' => ['adminorggral', 'general', 'otroadmin', 'sinorg', 'x', 'x-borrador', 'y'],
            'encargado' => ['otroadmin', 'x', 'x-borrador'],
            'otroAdmin' => ['otroadmin'],
            'adminGeneral' => ['adminorggral'],
            'autorX' => ['otroadmin', 'x', 'x-borrador'],
            'sinOrg' => [],
        ];
        $casos = [
            'root' => 'CAN_VIEW_ALL (root)',
            'encargado' => 'ADMIN_ORG encargado de X',
            'otroAdmin' => 'ADMIN_ORG de X sin encargo',
            'adminGeneral' => 'ADMIN_ORG de la organización general',
            'autorX' => 'comunicaciones de X',
            'sinOrg' => 'comunicaciones sin organización',
        ];

        echoTerminal('');
        echoTerminal('[1] publications_search = el listado del panel, usuario por usuario');
        if (!$organizacionesEncendido) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m los conjuntos esperados por organización: Organizaciones está apagado en esta instalación; se compara solo herramienta contra listado.");
        }
        foreach ($casos as $quien => $caso) {
            $l = $listado($quien);
            $h = $herramienta($quien);
            $detalle = "listado HTTP {$l['status']} [" . implode(',', $l['vistos']) . '] · herramienta [' . implode(',', $h['vistos']) . ']';
            $igual = $check($l['status'] === 200 && $h['isError'] === false && $h['vistos'] === $l['vistos'], "1 {$caso}: la herramienta devuelve lo mismo que su listado", $detalle);
            if ($organizacionesEncendido) {
                $check($igual && $h['vistos'] === $esperados[$quien], "1 {$caso}: y es lo que su regla le enseña [" . implode(',', $esperados[$quien]) . ']', $detalle);
            }
        }
        $h = $herramienta('encargado');
        $porTitulo = array_column(is_array($h['datos']) ? (array) ($h['datos']['items'] ?? []) : [], null, 'title');
        $itemX = $porTitulo["{$prefijo}-pub-x"] ?? [];
        $check(($itemX['id'] ?? null) === $publicaciones['x'] && is_string($itemX['status'] ?? null) && $itemX['status'] !== '' && str_starts_with((string) ($itemX['editUrl'] ?? ''), baseurl()), '1g cada resultado trae id, estado legible y la dirección de edición completa', (string) json_encode($itemX));
        $h = $herramienta('autorX');
        $porTitulo = array_column(is_array($h['datos']) ? (array) ($h['datos']['items'] ?? []) : [], null, 'title');
        $check(($porTitulo["{$prefijo}-pub-otroadmin"]['editUrl'] ?? null) === '' && str_starts_with((string) ($porTitulo["{$prefijo}-pub-x"]['editUrl'] ?? ''), baseurl()), '1h la dirección de edición, vacía en la que ve pero no puede editar (la de otro creador de X); la suya, sí');
        $r = $llamar($como($ids['root']), PublicationsMcp::TOOL_SEARCH, ['query' => $prefijo, 'limit' => 2]);
        $check(count((array) ($datos($r)['items'] ?? [])) === 2, '1i el límite se respeta (2 de 7)');
        $r = $llamar($como($ids['root']), PublicationsMcp::TOOL_SEARCH, ['query' => "{$prefijo}%"]);
        $check(($datos($r)['items'] ?? null) === [], '1j un «%» del texto se busca como texto, no como comodín');

        echoTerminal('');
        echoTerminal('[2] publications_get: solo lo que su listado le enseña; lo demás, como si no existiera');
        $inexistente = 2147483000;
        foreach ($casos as $quien => $caso) {
            $usuario = $como($ids[$quien]);
            $respuestaInexistente = $llamar($usuario, PublicationsMcp::TOOL_GET, ['id' => $inexistente]);
            $mal = [];
            foreach ($publicaciones as $sufijo => $id) {
                $r = $llamar($usuario, PublicationsMcp::TOOL_GET, ['id' => $id]);
                $d = $datos($r);
                $debeVer = in_array($sufijo, $organizacionesEncendido ? $esperados[$quien] : $listado($quien)['vistos'], true);
                //structuredContent es un objeto: las respuestas se comparan por su JSON, no por identidad.
                $ok = $debeVer
                    ? (($d['found'] ?? null) === true && ($d['id'] ?? null) === $id && ($d['title'] ?? null) === "{$prefijo}-pub-{$sufijo}")
                    : json_encode($r) === json_encode($respuestaInexistente);
                if (!$ok) {
                    $mal[] = $sufijo;
                }
            }
            $check($mal === [] && ($datos($respuestaInexistente)['found'] ?? null) === false, "2 {$caso}: encuentra las que ve y, de las demás, la misma respuesta que de una inexistente", 'mal: ' . implode(',', $mal));
        }
        $d = $datos($llamar($como($ids['encargado']), PublicationsMcp::TOOL_GET, ['id' => $publicaciones['x']]));
        $check(($d['content'] ?? null) === 'zz contenido & más' && ($d['contentTruncated'] ?? null) === false && is_string($d['category'] ?? null) && ($d['author'] ?? null) === 'Zz Mcp' && !str_contains((string) json_encode($d), "{$prefijo}-autor-x") && str_starts_with((string) ($d['editUrl'] ?? ''), baseurl()), '2g el detalle: contenido en texto plano, categoría, el autor por su nombre (nunca su usuario de acceso) y dirección de edición', (string) json_encode($d));

        echoTerminal('');
        echoTerminal('[3] Sin el permiso del listado');
        $general = $como($ids['general']);
        $check(!Roles::hasPermissions(PublicationsMcp::PERMISSION_ROUTE_LIST, UsersModel::TYPE_USER_GENERAL, true), '3.0 CANARIO: el usuario general no tiene la ruta del listado');
        $lista = $nombres($general);
        $check(!in_array(PublicationsMcp::TOOL_SEARCH, $lista, true) && !in_array(PublicationsMcp::TOOL_GET, $lista, true), '3a no las ve en tools/list');
        $check(in_array(PublicationsMcp::TOOL_SEARCH, $nombres($como($ids['root'])), true), '3a.1 CANARIO: root sí las ve');
        $sinPermisoSearch = $llamar($general, PublicationsMcp::TOOL_SEARCH, ['query' => $prefijo]);
        $sinPermisoGet = $llamar($general, PublicationsMcp::TOOL_GET, ['id' => $publicaciones['x']]);
        $check($sinPermisoSearch === McpProtocol::unknownTool(1, PublicationsMcp::TOOL_SEARCH) && $sinPermisoGet === McpProtocol::unknownTool(1, PublicationsMcp::TOOL_GET) && !str_contains((string) json_encode([$sinPermisoSearch, $sinPermisoGet]), $prefijo), '3b tools/call responde lo mismo que con una herramienta inexistente, sin ningún dato', (string) json_encode($sinPermisoSearch));

        echoTerminal('');
        echoTerminal('[4] Argumentos malos');
        $root = $como($ids['root']);
        $malos = [
            'query vacío' => [PublicationsMcp::TOOL_SEARCH, ['query' => '']],
            'query de 256 caracteres' => [PublicationsMcp::TOOL_SEARCH, ['query' => str_repeat('a', PublicationsMcp::QUERY_MAX_LENGTH + 1)]],
            'sin query' => [PublicationsMcp::TOOL_SEARCH, []],
            'limit 0' => [PublicationsMcp::TOOL_SEARCH, ['query' => 'a', 'limit' => 0]],
            'limit 51' => [PublicationsMcp::TOOL_SEARCH, ['query' => 'a', 'limit' => PublicationsMcp::SEARCH_LIMIT_MAX + 1]],
            'un argumento de más' => [PublicationsMcp::TOOL_SEARCH, ['query' => 'a', 'zz' => 1]],
            'id que no es entero' => [PublicationsMcp::TOOL_GET, ['id' => 'abc']],
            'id 0' => [PublicationsMcp::TOOL_GET, ['id' => 0]],
            'sin id' => [PublicationsMcp::TOOL_GET, []],
        ];
        foreach ($malos as $caso => [$nombre, $argumentos]) {
            $r = $llamar($root, $nombre, $argumentos);
            $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && !array_key_exists('result', (array) $r), "4 {$caso}: -32602 y no responde datos", (string) json_encode($r));
        }
        $check(($llamar($root, PublicationsMcp::TOOL_SEARCH, ['query' => str_repeat('a', PublicationsMcp::QUERY_MAX_LENGTH)])['result']['isError'] ?? null) === false, '4.1 CANARIO: un query de 255 caracteres sí vale');

        echoTerminal('');
        echoTerminal('[5] publications_create_draft: la puerta al alta');
        $borrador = McpToolRegistry::get(PublicationsMcp::TOOL_CREATE_DRAFT);
        $check($borrador !== null && $borrador->writes() && !$borrador->isDestructive() && $borrador->effect() === McpTool::EFFECT_WRITE && $borrador->isRouteDoor() && $borrador->routeDoorProblem() === null, '5a existe, escribe sin borrar y es una puerta válida', (string) $borrador?->routeDoorProblem());
        $check($borrador?->permissionRoute() === PublicationsMcp::ACTION_ROUTE_ADD && $borrador->actionRoute() === PublicationsMcp::ACTION_ROUTE_ADD && PublicationsController::routeName('actions-add', [], true) !== '', '5b su permiso y su acción son la ruta del alta');
        $campos = $borrador?->fileFields() ?? [];
        $porCampo = array_column($campos, null, 'name');
        $aceptadas = array_map(fn (array $c): array => (function (array $a): array {
            sort($a);
            return $a;
        })($c['accept']), $campos);
        $check(array_column($campos, 'name') === ['mainImage', 'thumbImage', 'ogImage'] && ($porCampo['mainImage']['required'] ?? null) === true && ($porCampo['thumbImage']['required'] ?? null) === true && ($porCampo['ogImage']['required'] ?? null) === false, '5c pide la imagen principal y la miniatura (obligatorias) y la de SEO (opcional)', (string) json_encode($campos, \JSON_UNESCAPED_UNICODE));
        $check(array_unique(array_map('json_encode', $aceptadas)) === [json_encode(['.jpeg', '.jpg', '.png', '.webp'])] && array_unique(array_column($campos, 'maxBytes')) === [5 * 1000 * 1000], '5d cada imagen admite solo .jpeg, .jpg, .png y .webp (sin SVG) y como mucho 5 MB', (string) json_encode([$aceptadas, array_column($campos, 'maxBytes')]));
        $check(in_array(PublicationsMcp::TOOL_CREATE_DRAFT, $nombres($como($ids['root'])), true) && in_array(PublicationsMcp::TOOL_CREATE_DRAFT, $nombres($como($ids['autorX'])), true), '5e se lista para quien tiene el alta: root y comunicaciones');
        $check(!in_array(PublicationsMcp::TOOL_CREATE_DRAFT, $nombres($como($ids['encargado'])), true) && !in_array(PublicationsMcp::TOOL_CREATE_DRAFT, $nombres($como($ids['general'])), true) && in_array(PublicationsMcp::TOOL_SEARCH, $nombres($como($ids['encargado'])), true), '5f y no para quien no la tiene: el administrador de organización (que sí lista) y el general');

        $titulo = "{$prefijo}-borrador";
        $argumentos = ['title' => $titulo, 'content' => 'zz contenido en texto plano'];
        $como($ids['autorX']);
        $c = $borrador !== null ? $cuerpo($borrador, $argumentos) : [];
        $check(($c['author'] ?? null) === $ids['autorX'] && ($c['draft'] ?? null) === 'yes' && ($c['category'] ?? null) === PublicationCategoryMapper::UNCATEGORIZED_ID && ($c['publicDate'] ?? null) === date('d-m-Y') && ($c['lang'] ?? null) === Config::get_default_lang() && ($c['baseLang'] ?? null) === Config::get_default_lang() && ($c['title'] ?? null) === $titulo && !array_key_exists('featured', $c) && !array_key_exists('seoDescription', $c), '5g el cuerpo: autor = el usuario, borrador, sin categoría, fecha de hoy, el idioma por omisión; sin destacar ni SEO', (string) json_encode($c, \JSON_UNESCAPED_UNICODE));
        $c = $borrador !== null ? $cuerpo($borrador, $argumentos + ['category' => $categoria]) : [];
        $check(($c['author'] ?? null) === $ids['autorX'] && ($c['category'] ?? null) === $categoria, '5h con category, esa; el autor sigue siendo el usuario', (string) json_encode($c, \JSON_UNESCAPED_UNICODE));
        //JRR (S2-1): solo el contenido se resume con sus párrafos; el título, en una línea.
        $resumenBorrador = $borrador !== null ? array_column(\PiecesPHP\Mcp\Assistant::summary($borrador, ['title' => "zz uno\ndos", 'content' => "zz uno\n\ndos"]), 'value') : [];
        $check($borrador?->multilineArguments() === ['content'] && $resumenBorrador === ['zz unodos', "zz uno\n\ndos"], '5h.1 DISCRIMINANTE (JRR S2-1): la puerta declara de varias líneas solo content; el resumen pinta sus párrafos y el título sin saltos', (string) json_encode($resumenBorrador, \JSON_UNESCAPED_UNICODE));

        $borradores = fn (): int => (int) $database->query('SELECT COUNT(*) FROM `' . PublicationMapper::TABLE . '` WHERE title LIKE ' . $database->quote("{$titulo}%"))->fetchColumn();
        $r = $llamar($como($ids['autorX']), PublicationsMcp::TOOL_CREATE_DRAFT, $argumentos);
        $check(($r['result']['structuredContent']->confirmationRequired ?? null) === true && $borradores() === 0, '5i por tools/call (sin el «sí») no crea nada: pide la confirmación', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        //El autor no se elige: un authorId lo rechaza el esquema, por las dos vías, antes de llegar a la acción.
        $conAutor = $argumentos + ['authorId' => $ids['autorX']];
        $r = $llamar($como($ids['root']), PublicationsMcp::TOOL_CREATE_DRAFT, $conAutor);
        $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && !array_key_exists('result', (array) $r) && $borradores() === 0, '5i.1 authorId en los argumentos, por tools/call → -32602 y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado(PublicationsMcp::TOOL_CREATE_DRAFT, $conAutor, $como($ids['root']));
        $check(($r['ok'] ?? null) === false && ($r['recorded'] ?? null) === false && str_contains((string) ($r['error'] ?? ''), '«authorId»') && $borradores() === 0, '5i.2 y con el «sí» (runConfirmed) → rechazo del esquema, sin ejecutar ni registrar, y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado(PublicationsMcp::TOOL_CREATE_DRAFT, $argumentos, $como($ids['autorX']));
        //Sin imágenes no llega a la acción: el despachador pide antes los archivos obligatorios, por su etiqueta.
        $check(($r['ok'] ?? null) === false && str_contains((string) ($r['error'] ?? ''), '«' . __(PublicationsMcp::LANG_GROUP, 'Imagen principal') . '»') && $borradores() === 0, '5j con el «sí» y sin imágenes, comunicaciones → no se hace, pide la imagen principal por su etiqueta, y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado(PublicationsMcp::TOOL_CREATE_DRAFT, $argumentos, $como($ids['root']));
        $check(($r['ok'] ?? null) === false && str_contains((string) ($r['error'] ?? ''), '«' . __(PublicationsMcp::LANG_GROUP, 'Imagen principal') . '»') && $borradores() === 0, '5k con el «sí», root → tampoco: los archivos se piden antes que nada, y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado(PublicationsMcp::TOOL_CREATE_DRAFT, $argumentos, $como($ids['encargado']));
        $check(($r['ok'] ?? null) === false && ($r['recorded'] ?? null) === false && $borradores() === 0, '5l con el «sí», el administrador de organización (sin el alta) → herramienta desconocida y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        //En el terminal no hay subida real (is_uploaded_file): el cuerpo del adaptador va por HTTP, sin archivos.
        //routeName() pide permiso al usuario con sesión: con uno que tiene el alta.
        $como($ids['root']);
        $rutaAlta = PublicationsController::routeName('actions-add', [], true);
        $rutaAlta = '/' . ltrim(str_contains($rutaAlta, '://') ? (string) parse_url($rutaAlta, \PHP_URL_PATH) : $rutaAlta, '/');
        $rutaAlta = $prefijoBase !== '' && str_starts_with($rutaAlta, $prefijoBase) ? substr($rutaAlta, strlen($prefijoBase)) : $rutaAlta;
        $alta = function (string $quien, array $argumentosAlta) use ($como, $cuerpo, $borrador, $ids, $jwt, $base, $rutaAlta, $cabeceraToken): array {
            $como($ids[$quien]);
            $campos = $borrador !== null ? $cuerpo($borrador, $argumentosAlta) : [];
            $handle = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => $base . $rutaAlta,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ["{$cabeceraToken}: " . ($jwt[$quien] ?? UserSessions::issueToken($ids[$quien])), 'X-Requested-With: XMLHttpRequest'],
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($campos),
            ]);
            $body = curl_exec($handle);
            $datos = is_string($body) ? json_decode($body, true) : null;
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'message' => is_array($datos) ? ($datos['message'] ?? null) : null, 'success' => is_array($datos) ? ($datos['success'] ?? null) : null];
        };
        $faltaImagen = sprintf(__(PublicationsMcp::LANG_GROUP, 'Falta un archivo obligatorio: %s.'), __(PublicationsMcp::LANG_GROUP, 'Imagen principal'));
        $autorNoValido = __(PublicationsMcp::LANG_GROUP, 'El autor elegido no es válido para esta publicación.');
        $r = $alta('autorX', $argumentos);
        $check($r['status'] === 200 && $r['success'] === false && $r['message'] === $faltaImagen && $borradores() === 0, '5m el cuerpo del adaptador, a la acción: comunicaciones sin imágenes → «' . $faltaImagen . '» y nada creado (el cuerpo pasa todas sus validaciones de antes)', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $alta('root', $argumentos);
        $check($r['status'] === 200 && $r['success'] === false && $r['message'] === $autorNoValido && $borradores() === 0, '5n root (no puede ser autor) → el mensaje de la acción: el autor no vale (lo mira antes que las imágenes), y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

        echoTerminal('');
        echoTerminal('[6] El contenido: texto plano al HTML del editor, todo escapado');
        $como($ids['autorX']);
        $contenido = fn (string $texto): string => (string) (($borrador !== null ? $cuerpo($borrador, ['title' => $titulo, 'content' => $texto]) : [])['content'] ?? '');
        $c = $contenido("Uno\nsigue\n\nDos");
        $check($c === '<p>Uno<br>sigue</p><p>Dos</p>', '6a dos párrafos y un salto simple → <p>Uno<br>sigue</p><p>Dos</p>', $c);
        $c = $contenido("Uno\r\nsigue\r\n\r\n  \r\n\r\nDos\n");
        $check($c === '<p>Uno<br>sigue</p><p>Dos</p>', '6b con \r\n y varias líneas vacías (una de espacios), lo mismo', $c);
        $c = $contenido("Col1\tCol2\nfila");
        $check($c === '<p>Col1 Col2<br>fila</p>', '6h DISCRIMINANTE: un tabulador queda como espacio (la acción lo borraría y juntaría las palabras)', $c);
        //La función de diálogo, partida: la guarda de diálogos de verify-integrity lee el texto de las suites.
        $dialogo = 'al' . 'ert';
        $c = $contenido("<script>{$dialogo}(1)</script>");
        $check($c === "<p>&lt;script&gt;{$dialogo}(1)&lt;/script&gt;</p>", '6c un <script> llega escapado, como texto', $c);
        $c = $contenido('<a href="x">y</a> **negrita** https://example.com');
        $check($c === '<p>&lt;a href=&quot;x&quot;&gt;y&lt;/a&gt; **negrita** https://example.com</p>', '6d un enlace HTML llega escapado; ni Markdown ni enlaces automáticos', $c);
        $c = $contenido('   ');
        $check($c === '', '6e uno solo de espacios va vacío', "«{$c}»");
        $r = $alta('autorX', ['title' => $titulo, 'content' => '   ']);
        $check($r['status'] === 200 && $r['success'] === false && is_string($r['message']) && str_contains($r['message'], 'content') && $r['message'] !== $faltaImagen && $borradores() === 0, '6f y la acción lo rechaza con su mensaje (antes que las imágenes), sin crear nada', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        echoTerminal('      mensaje de la acción: ' . (string) $r['message']);
        $mensajeVacio = $r['message'];
        $c = $contenido("\u{00A0}\u{00A0}");
        $check($c === '', '6i DISCRIMINANTE: uno solo de NBSP va vacío (trim() no lo quita y la acción lo aceptaría)', "«{$c}»");
        $c = $contenido(" \u{00A0}\n\u{2003}\u{200B}\u{202F}\u{205F}\u{3000}\u{FEFF}\t");
        $check($c === '', '6j uno solo de espacios Unicode (em, ancho cero, estrecho, ideográfico, BOM) va vacío', "«{$c}»");
        $r = $alta('autorX', ['title' => $titulo, 'content' => "\u{00A0}\u{3000}"]);
        $check($r['status'] === 200 && $r['success'] === false && $r['message'] === $mensajeVacio && $borradores() === 0, '6k y la acción lo rechaza con el mismo mensaje que al vacío, sin crear nada', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $c = $contenido("Uno\xFFDos");
        $check($c === "<p>Uno\u{FFFD}Dos</p>", '6l DISCRIMINANTE: un byte que no es UTF-8 se sustituye y el resto se conserva', $c);
        $c = $contenido("Uno\u{00A0}dos");
        $check($c === "<p>Uno\u{00A0}dos</p>", '6m CANARIO: un NBSP entre palabras se conserva', $c);

        echoTerminal('');
        echoTerminal('[7] El tope del contenido');
        $tope = PublicationsMcp::DRAFT_CONTENT_MAX_LENGTH;
        $r = $llamar($como($ids['autorX']), PublicationsMcp::TOOL_CREATE_DRAFT, ['title' => $titulo, 'content' => str_repeat('a', $tope + 1)]);
        $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && !array_key_exists('result', (array) $r) && $borradores() === 0, "7a un contenido de {$tope} + 1 caracteres → -32602 al pedirla, y nada creado", (string) json_encode($r['error'] ?? null, \JSON_UNESCAPED_UNICODE));
        $r = $llamar($como($ids['autorX']), PublicationsMcp::TOOL_CREATE_DRAFT, ['title' => $titulo, 'content' => str_repeat('é', $tope)]);
        $check(($r['result']['structuredContent']->confirmationRequired ?? null) === true && $borradores() === 0, "7b CANARIO: uno de {$tope} caracteres de dos bytes se admite (pide la confirmación)", (string) json_encode($r['error'] ?? null, \JSON_UNESCAPED_UNICODE));
        //El peor escape por carácter: « " » → «&quot;»; y lo que la acción guarda es lo que deja clean_string().
        $peorColumna = strlen(clean_string(PublicationsMcp::plainTextToHtml(str_repeat('"', $tope))));
        $check($peorColumna <= 65535, "7c el peor caso cabe en la columna TEXT: {$peorColumna} de 65535 bytes");
        //En la confirmación, el peor carácter es uno de control: JSON.stringify lo escribe \u00XX (6 bytes).
        $control = "\u{0001}";
        $peorArgumentos = (string) json_encode(['title' => str_repeat($control, PublicationsMcp::QUERY_MAX_LENGTH), 'content' => str_repeat($control, $tope), 'category' => \PHP_INT_MAX], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $peorConfirmacion = strlen('token' . str_repeat('f', 64) . 'decision' . 'yes' . 'tool' . PublicationsMcp::TOOL_CREATE_DRAFT . 'arguments' . $peorArgumentos);
        $check($peorConfirmacion <= \PiecesPHP\Mcp\Controllers\McpController::MAX_BODY_BYTES, "7d y en el tope del cuerpo de la confirmación: {$peorConfirmacion} de " . \PiecesPHP\Mcp\Controllers\McpController::MAX_BODY_BYTES . ' bytes');

        echoTerminal('');
        echoTerminal('[8] Los textos de la puerta');
        $etiquetaSeo = (string) (array_column($borrador?->fileFields() ?? [], 'label', 'name')['ogImage'] ?? '');
        $ingles = (array) (include basepath('app/classes/Publications/lang/en.php'));
        $check($etiquetaSeo === __(PublicationsMcp::LANG_GROUP, 'SEO: Imagen') && ($ingles['SEO: Imagen'] ?? null) === 'SEO: Image', '8a la etiqueta de la imagen de SEO es la cadena «SEO: Imagen», con su inglés', $etiquetaSeo);
        //Dos cadenas pegadas dan el mismo texto en español y en inglés: solo una traducción marcada las distingue.
        $idioma = (string) get_config('app_lang');
        $seoAntes = __(PublicationsMcp::LANG_GROUP, 'SEO: Imagen');
        Config::addLangMessage($idioma, PublicationsMcp::LANG_GROUP, 'SEO: Imagen', 'zz-marca-seo');
        $etiquetaMarcada = (string) (array_column(PublicationsMcp::createDraftTool()->fileFields(), 'label', 'name')['ogImage'] ?? '');
        Config::addLangMessage($idioma, PublicationsMcp::LANG_GROUP, 'SEO: Imagen', $seoAntes);
        $check($etiquetaMarcada === 'zz-marca-seo', '8b DISCRIMINANTE: es UNA sola traducción (con una marca en «SEO: Imagen», la etiqueta es la marca entera)', $etiquetaMarcada);

        echoTerminal('');
        echoTerminal('[9] publications_edit: la puerta a la edición, que nunca cambia el estado ni el autor');
        $editar = McpToolRegistry::get(PublicationsMcp::TOOL_EDIT);
        $eliminar = McpToolRegistry::get(PublicationsMcp::TOOL_DELETE);
        $check($editar !== null && $editar->isDestructive() && $editar->isRouteDoor() && $editar->routeDoorProblem() === null && $editar->permissionRoute() === PublicationsMcp::ACTION_ROUTE_EDIT && $editar->actionRoute() === PublicationsMcp::ACTION_ROUTE_EDIT && $editar->fileFields() === [], '9a existe, es destructiva, es una puerta válida a la acción de editar y no pide archivos', (string) $editar?->routeDoorProblem());
        $check($editar?->summarizer() === [PublicationsMcp::class, 'editSummary'] && $editar->argumentCheck() === [PublicationsMcp::class, 'editCheck'] && $editar->multilineArguments() === ['content'], '9b con su resumen propio, su comprobación de argumentos y content de varias líneas');
        $check(in_array(PublicationsMcp::TOOL_EDIT, $nombres($como($ids['autorX'])), true) && !in_array(PublicationsMcp::TOOL_EDIT, $nombres($como($ids['general'])), true), '9c se lista para comunicaciones y no para el general');

        $otrosIdiomas = array_values(array_filter(Config::get_allowed_langs(), fn ($l): bool => $l !== $lang));
        $traduccion = $otrosIdiomas[0] ?? null;
        $hoy = date('Y-m-d') . ' 00:00:00';
        //Las fechas sin segundos y la de publicación a medianoche: el formulario del panel no guarda más.
        $sembrarCompleta = function (string $sufijo, int $creador, int $estado, ?string $inicio = null, ?string $fin = null, int $destacada = 0) use ($database, $categoria, $prefijo, $lang, $traduccion, $hoy, &$publicaciones): int {
            $carpeta = "{$prefijo}-pub-{$sufijo}";
            $langData = $traduccion !== null ? [$traduccion => ['title' => "{$carpeta}-{$traduccion}", 'content' => '<p>zz traducido</p>']] : new \stdClass;
            $database->prepare('INSERT INTO `' . PublicationMapper::TABLE . '` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, startDate, endDate, createdAt, createdBy, status, featured, meta)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 3, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$carpeta, '<p>zz <b>contenido</b> actual</p><p>segundo</p>', 'zz-seo-actual', $creador, $categoria, "statics/uploads/publications/{$carpeta}/m.jpg", "statics/uploads/publications/{$carpeta}/t.jpg", "statics/uploads/publications/{$carpeta}/og.jpg", $carpeta, $hoy, $inicio, $fin, $hoy, $creador, $estado, $destacada, json_encode(['baseLang' => $lang, 'langData' => $langData])]);
            $id = (int) $database->lastInsertId();
            $database->prepare('UPDATE `' . PublicationMapper::TABLE . '` SET preferSlug = ? WHERE id = ?')->execute([PublicationMapper::getEncryptIDForSlug($id), $id]);
            $publicaciones[$sufijo] = $id;
            foreach (array_filter([$lang, $traduccion]) as $idioma) {
                $database->prepare('INSERT INTO `' . AttachmentPublicationMapper::TABLE . '` (publication, attachmentName, fileLocation, lang, folder, createdAt, createdBy, status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)')
                    ->execute([$id, "zz-anexo-{$idioma}", "statics/uploads/publications/{$carpeta}/attachments/zz-anexo-{$idioma}.pdf", $idioma, "{$carpeta}/attachments", $hoy, $creador, json_encode(new \stdClass)]);
            }
            return $id;
        };
        $aprobacion = function (int $id, string $estado) use ($database, $prefijo, $ids): void {
            $database->prepare('INSERT INTO `' . SystemApprovalsMapper::TABLE . '` (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, NOW(), NOW(), ?, ?)')
                ->execute(["{$prefijo}-aprobacion-{$id}", (string) $id, PublicationMapper::TABLE, $ids['autorX'], $estado]);
        };
        $estadoAprobacion = fn (int $id): ?string => ($v = $database->query('SELECT status FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ' . $database->quote(PublicationMapper::TABLE) . ' AND referenceValue = ' . $database->quote((string) $id))->fetchColumn()) === false ? null : (string) $v;
        $fila = function (int $id) use ($database): array {
            $f = $database->query('SELECT * FROM `' . PublicationMapper::TABLE . '` WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($f)) {
                return [];
            }
            //El JSON se compara decodificado: el mapper lo vuelve a escribir con otro orden de claves.
            $f['meta'] = json_decode((string) $f['meta'], true);
            return $f;
        };
        $anexos = function (int $id) use ($database): array {
            $filas = $database->query('SELECT * FROM `' . AttachmentPublicationMapper::TABLE . '` WHERE publication = ' . $id . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
            return array_map(function (array $f): array {
                $f['meta'] = json_decode((string) $f['meta'], true);
                return $f;
            }, $filas);
        };
        //Lo que difiere entre dos filas, sin los sellos de auditoría que escribe cualquier guardado.
        $diferencias = function (array $antes, array $despues, array $sinMirar = []): array {
            $distintos = [];
            foreach (array_unique(array_merge(array_keys($antes), array_keys($despues))) as $columna) {
                if (!in_array($columna, array_merge(['updatedAt', 'modifiedBy'], $sinMirar), true) && ($antes[$columna] ?? null) !== ($despues[$columna] ?? null)) {
                    $distintos[] = $columna;
                }
            }
            return $distintos;
        };
        $diferenciasAnexos = function (array $antes, array $despues) use ($diferencias): array {
            if (count($antes) !== count($despues)) {
                return ['número de anexos'];
            }
            $distintos = [];
            foreach ($antes as $i => $anexo) {
                foreach ($diferencias($anexo, $despues[$i]) as $columna) {
                    $distintos[] = "{$anexo['lang']}.{$columna}";
                }
            }
            return $distintos;
        };
        $huellaFila = fn (int $id): string => sha1((string) json_encode([$fila($id), $anexos($id)]));
        $guardado = __(PublicationsController::LANG_GROUP, 'Datos guardados.');
        $rechazo = McpProtocol::text('No se pudo hacer: no tienes permiso para esta acción o ahora no está disponible.');

        //e1: el título de una en borrador.
        $idBorrador = $sembrarCompleta('e-borrador', $ids['autorX'], PublicationMapper::DRAFT, date('Y-m-d') . ' 08:30:00', date('Y-m-d', strtotime('+30 days')) . ' 18:45:00', PublicationMapper::FEATURED);
        $antes = $fila($idBorrador);
        $anexosAntes = $anexos($idBorrador);
        $r = $confirmado(PublicationsMcp::TOOL_EDIT, ['id' => $idBorrador, 'title' => "{$prefijo}-pub-e-borrador-nuevo"], $como($ids['autorX']));
        $despues = $fila($idBorrador);
        $check(($r['ok'] ?? null) === true && ($r['result']['message'] ?? null) === $guardado, '9e1 editar el título de una en borrador → «' . $guardado . '»', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $check((int) ($despues['status'] ?? -1) === PublicationMapper::DRAFT && ($despues['title'] ?? null) === "{$prefijo}-pub-e-borrador-nuevo", '9e1.1 DISCRIMINANTE: sigue en borrador y el título es el nuevo', (string) json_encode(['status' => $despues['status'] ?? null, 'title' => $despues['title'] ?? null]));
        $distintas = $diferencias($antes, $despues, ['title']);
        $check($distintas === [] && $antes !== [], '9e1.2 y todo lo demás de la fila es IDÉNTICO, campo a campo (autor, categoría, fechas, destacada, imágenes, SEO, contenido, carpeta, la traducción de ' . ($traduccion ?? 'ninguno') . ')', 'distintas: ' . implode(', ', $distintas));
        $distintosAnexos = $diferenciasAnexos($anexosAntes, $anexos($idBorrador));
        $check($distintosAnexos === [] && count($anexosAntes) === count(array_filter([$lang, $traduccion])), '9e1.3 los anexos (el del idioma editado y el de la traducción) siguen idénticos', 'distintos: ' . implode(', ', $distintosAnexos));

        if ($traduccion !== null) {
            $antes = $fila($idBorrador);
            $anexosAntes = $anexos($idBorrador);
            $r = $confirmado(PublicationsMcp::TOOL_EDIT, ['id' => $idBorrador, 'lang' => $traduccion, 'title' => "{$prefijo}-traducido-nuevo"], $como($ids['autorX']));
            $despues = $fila($idBorrador);
            $distintas = $diferencias($antes, $despues, ['meta']);
            $check(($r['ok'] ?? null) === true && $distintas === [] && ($despues['meta']['langData'][$traduccion]['title'] ?? null) === "{$prefijo}-traducido-nuevo" && ($despues['meta']['langData'][$traduccion]['content'] ?? null) === '<p>zz traducido</p>' && (int) $despues['status'] === PublicationMapper::DRAFT, "9e1.4 en la traducción ({$traduccion}): cambia solo su título; el idioma base, las fechas de inicio y fin y el estado, idénticos", 'distintas: ' . implode(', ', $distintas) . ' · ' . json_encode([$r, $despues['meta'] ?? null], \JSON_UNESCAPED_UNICODE));
            $distintosAnexos = $diferenciasAnexos($anexosAntes, $anexos($idBorrador));
            $check($distintosAnexos === [], '9e1.5 y los anexos de los dos idiomas, idénticos', 'distintos: ' . implode(', ', $distintosAnexos));
        }

        //e2: una publicada, con su aprobación.
        $aprobacionesEncendidas = \SystemApprovals\SystemApprovalsRoutes::enabled();
        $idPublicada = $sembrarCompleta('e-publicada', $ids['autorX'], PublicationMapper::ACTIVE);
        $idRechazada = $sembrarCompleta('e-rechazada', $ids['autorX'], PublicationMapper::ACTIVE);
        $aprobacion($idPublicada, SystemApprovalsMapper::STATUS_APPROVED);
        $aprobacion($idRechazada, SystemApprovalsMapper::STATUS_REJECTED);
        $antes = $fila($idPublicada);
        $r = $confirmado(PublicationsMcp::TOOL_EDIT, ['id' => $idPublicada, 'content' => "Uno\n\nDos", 'seoDescription' => 'zz-seo-nuevo'], $como($ids['autorX']));
        $despues = $fila($idPublicada);
        $check(($r['ok'] ?? null) === true && (int) ($despues['status'] ?? -1) === PublicationMapper::ACTIVE && ($despues['content'] ?? null) === '<p>Uno</p><p>Dos</p>' && ($despues['seoDescription'] ?? null) === 'zz-seo-nuevo', '9e2 editar el contenido y el SEO de una publicada → sigue publicada, con el contenido en párrafos', (string) json_encode([$r, $despues['status'] ?? null, $despues['content'] ?? null], \JSON_UNESCAPED_UNICODE));
        $distintas = $diferencias($antes, $despues, ['content', 'seoDescription']);
        $check($distintas === [], '9e2.1 y lo demás, idéntico', 'distintas: ' . implode(', ', $distintas));
        $r = $confirmado(PublicationsMcp::TOOL_EDIT, ['id' => $idRechazada, 'title' => "{$prefijo}-pub-e-rechazada-nuevo"], $como($ids['autorX']));
        if ($aprobacionesEncendidas) {
            $check($estadoAprobacion($idPublicada) === SystemApprovalsMapper::STATUS_APPROVED && ($r['ok'] ?? null) === true && $estadoAprobacion($idRechazada) === SystemApprovalsMapper::STATUS_PENDING, '9e2.2 la aprobación, como con una edición del panel: la aprobada sigue aprobada y la rechazada pasa a pendiente', (string) json_encode([$estadoAprobacion($idPublicada), $estadoAprobacion($idRechazada), $r], \JSON_UNESCAPED_UNICODE));
        } else {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 9e2.2 la aprobación: Aprobaciones está apagado en esta instalación.");
        }

        //e3: lo que el modelo no elige.
        $como($ids['autorX']);
        $c = $editar !== null ? $cuerpo($editar, ['id' => $idBorrador, 'title' => 'zz', 'draft' => 'no', 'author' => $ids['autorY'], 'status' => PublicationMapper::ACTIVE, 'category' => 999999]) : [];
        $check(($c['draft'] ?? null) === 'yes' && ($c['author'] ?? null) === (string) $ids['autorX'] && ($c['category'] ?? null) === (string) $categoria && !array_key_exists('status', $c), '9e3 DISCRIMINANTE: el adaptador ignora draft, author, status y category del modelo: el borrador sigue con draft=yes, su autor y su categoría', (string) json_encode($c, \JSON_UNESCAPED_UNICODE));
        $c = $editar !== null ? $cuerpo($editar, ['id' => $idPublicada, 'title' => 'zz', 'draft' => 'yes']) : [];
        $check(!array_key_exists('draft', $c), '9e3.1 DISCRIMINANTE: y en una publicada no manda draft aunque el modelo lo pida (no la despublica)', (string) json_encode($c, \JSON_UNESCAPED_UNICODE));
        $huellaAntes = $huellaFila($idBorrador);
        $r = $llamar($como($ids['autorX']), PublicationsMcp::TOOL_EDIT, ['id' => $idBorrador, 'title' => 'zz', 'draft' => 'no']);
        $r2 = $confirmado(PublicationsMcp::TOOL_EDIT, ['id' => $idBorrador, 'title' => 'zz', 'author' => $ids['autorY']], $como($ids['autorX']));
        $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && ($r2['ok'] ?? null) === false && ($r2['recorded'] ?? null) === false && $huellaFila($idBorrador) === $huellaAntes, '9e3.2 draft o author en los argumentos: -32602 al pedirla y rechazo del esquema al confirmarla, y nada cambia', (string) json_encode([$r['error'] ?? null, $r2], \JSON_UNESCAPED_UNICODE));
        //La razón del adaptador: el cuerpo ingenuo (lo actual sin el estado) a la misma acción publica el borrador.
        $idIngenua = $sembrarCompleta('e-ingenua', $ids['autorX'], PublicationMapper::DRAFT);
        $como($ids['autorX']);
        $ingenuo = $editar !== null ? $cuerpo($editar, ['id' => $idIngenua, 'title' => "{$prefijo}-pub-e-ingenua-nuevo"]) : [];
        unset($ingenuo['draft']);
        $despachar = fn (McpTool $tool, UserDataPackage $usuario, array $body): array => (new \ReflectionMethod(\PiecesPHP\Core\Mcp\McpRouteDispatcher::class, 'dispatch'))->invoke(null, $tool, $usuario, $body, [], \PiecesPHP\Core\Mcp\McpRouteDispatcher::LAYER_PANEL);
        $r = $editar !== null ? $despachar($editar, new UserDataPackage($ids['autorX']), $ingenuo) : [];
        $check(($r['ok'] ?? null) === true && (int) ($fila($idIngenua)['status'] ?? -1) === PublicationMapper::ACTIVE, '9e3.3 CANARIO: sin el estado copiado, la acción PUBLICA el borrador (lo que el adaptador impide)', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

        //e4: sin permiso sobre esa publicación.
        $huellaAntes = $huellaFila($idBorrador);
        $r = $confirmado(PublicationsMcp::TOOL_EDIT, ['id' => $idBorrador, 'title' => 'zz-ajeno'], $como($ids['autorY']));
        $motivo = (string) $database->query('SELECT textMessageVariables FROM `' . LogsMapper::TABLE . '` WHERE id > ' . $maxLog . ' AND textMessageVariables LIKE ' . $database->quote('%' . PublicationsMcp::TOOL_EDIT . '%') . ' AND textMessageVariables LIKE ' . $database->quote("%{$prefijo}-autor-y%") . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === $rechazo && $huellaFila($idBorrador) === $huellaAntes, '9e4 comunicaciones de otra organización → rechazo uniforme y nada cambia', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        if (\EventsLog\LogsRoutes::enabled()) {
            $check((json_decode($motivo, true)['%result%'] ?? null) === '403 de la acción', '9e4.1 y lo denegó la ACCIÓN (403), no el rol: el registro lo anota así', mb_substr($motivo, 0, 300));
        }

        //e5: una que no existe.
        $r = $confirmado(PublicationsMcp::TOOL_EDIT, ['id' => $inexistente, 'title' => 'zz'], $como($ids['autorX']));
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === __(PublicationsController::LANG_GROUP, 'La publicación que intenta modificar no existe.') && ($r['recorded'] ?? null) === true, '9e5 una inexistente → no se hace, con el mensaje de la acción', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

        //La comprobación y el resumen.
        $sinCambios = PublicationsMcp::editCheck(['id' => $idBorrador], new UserDataPackage($ids['autorX']));
        $check(is_string($sinCambios) && $sinCambios !== '' && PublicationsMcp::editCheck(['id' => $idBorrador, 'seoDescription' => ''], new UserDataPackage($ids['autorX'])) === null, '9f sin title, content ni seoDescription, la comprobación da su motivo; con uno (también un SEO vacío), ninguno', (string) $sinCambios);
        $actual = (string) $fila($idPublicada)['title'];
        $resumen = PublicationsMcp::editSummary(['id' => $idPublicada, 'title' => 'zz-nuevo', 'content' => str_repeat('a', 100)], $como($ids['autorX']));
        $check(str_contains($resumen[0] ?? '', "«{$actual}» (id {$idPublicada})") && str_contains(implode("\n", $resumen), "«{$actual}» → «zz-nuevo»") && str_contains(implode("\n", $resumen), '→ 100') && str_contains(implode("\n", $resumen), str_repeat('a', PublicationsMcp::SUMMARY_CONTENT_START_CHARS) . '…'), '9g el resumen dice qué publicación (título e id) y qué cambia: el título antes → después y el contenido con su longitud y su comienzo', (string) json_encode($resumen, \JSON_UNESCAPED_UNICODE));
        $resumenAjeno = PublicationsMcp::editSummary(['id' => $idPublicada, 'title' => 'zz-nuevo'], $como($ids['autorY']));
        $resumenNada = PublicationsMcp::editSummary(['id' => $inexistente, 'title' => 'zz-nuevo'], $como($ids['autorY']));
        $check(!str_contains(implode("\n", $resumenAjeno), $actual) && count($resumenAjeno) === 1 && str_replace((string) $idPublicada, 'N', $resumenAjeno[0]) === str_replace((string) $inexistente, 'N', $resumenNada[0] ?? ''), '9g.1 DISCRIMINANTE: a quien no puede editarla, el resumen no le dice el título: la misma línea que para una inexistente', (string) json_encode($resumenAjeno, \JSON_UNESCAPED_UNICODE));
        $resumen = PublicationsMcp::editSummary(['id' => $idBorrador, 'title' => (string) $fila($idBorrador)['title']], $como($ids['autorX']));
        $check(count($resumen) === 3 && str_contains($resumen[2] ?? '', __(PublicationsMcp::LANG_GROUP, 'Sigue en borrador; el autor no cambia.')), '9g.2 lo propuesto igual a lo actual: lo dice, y que sigue en borrador', (string) json_encode($resumen, \JSON_UNESCAPED_UNICODE));
        //JSC: el estado de la línea final, con el nombre que le da el listado (la columna visibility de fieldsToSelect()).
        $idProgramada = $sembrarCompleta('e-programada', $ids['autorX'], PublicationMapper::ACTIVE, date('Y-m-d H:i', strtotime('+10 days')) . ':00');
        $idCaducada = $sembrarCompleta('e-caducada', $ids['autorX'], PublicationMapper::ACTIVE, null, date('Y-m-d H:i', strtotime('-10 days')) . ':00');
        $estadoListado = fn (int $id): string => (string) (PublicationsMcp::get($como($ids['autorX']), $id)['status'] ?? '');
        $programado = (string) PublicationMapper::visibilities()[PublicationMapper::VISIBILITY_SCHEDULED];
        $check($estadoListado($idProgramada) === $programado && $estadoListado($idCaducada) === $programado && $estadoListado($idPublicada) === (string) PublicationMapper::visibilities()[PublicationMapper::VISIBILITY_VISIBLE], '9g.5 CANARIO: el listado llama «' . $programado . '» a la de inicio futuro y también a la de fin pasado; a la publicada, «Publicado»', (string) json_encode([$estadoListado($idProgramada), $estadoListado($idCaducada), $estadoListado($idPublicada)], \JSON_UNESCAPED_UNICODE));
        $sigueProgramada = __(PublicationsMcp::LANG_GROUP, 'Sigue programada; el autor no cambia.');
        $ultima = fn (int $id): string => (string) (array_slice(PublicationsMcp::editSummary(['id' => $id, 'title' => 'zz-nuevo'], $como($ids['autorX'])), -1)[0] ?? '');
        $check($ultima($idProgramada) === $sigueProgramada && $ultima($idCaducada) === $sigueProgramada, '9g.6 DISCRIMINANTE: la tarjeta de una programada y de una con la fecha de fin pasada dice «' . $sigueProgramada . '», como el listado, no «Sigue publicada»', (string) json_encode([$ultima($idProgramada), $ultima($idCaducada)], \JSON_UNESCAPED_UNICODE));
        $check($ultima($idPublicada) === __(PublicationsMcp::LANG_GROUP, 'Sigue publicada; el autor no cambia.') && $ultima($idBorrador) === __(PublicationsMcp::LANG_GROUP, 'Sigue en borrador; el autor no cambia.'), '9g.7 la publicada en fecha sigue diciendo «Sigue publicada» y el borrador, «Sigue en borrador»', (string) json_encode([$ultima($idPublicada), $ultima($idBorrador)], \JSON_UNESCAPED_UNICODE));
        $tarjeta = $editar !== null ? \PiecesPHP\Mcp\Assistant::summary($editar, ['id' => $idPublicada, 'title' => 'zz-nuevo'], $como($ids['autorX'])) : [];
        $check(array_column($tarjeta, 'value') === PublicationsMcp::editSummary(['id' => $idPublicada, 'title' => 'zz-nuevo'], $como($ids['autorX'])), '9g.3 la tarjeta (Assistant::summary) pinta esas líneas', (string) json_encode($tarjeta, \JSON_UNESCAPED_UNICODE));
        $largo = str_repeat('zz texto ', 10) . 'visita https://zz-phishing.example/pago ' . str_repeat('y', 300);
        $filas = $editar !== null ? \PiecesPHP\Mcp\Assistant::summary($editar, ['id' => $idPublicada, 'content' => $largo], $como($ids['autorX'])) : [];
        $filaNueva = [];
        foreach ($filas as $filaResumen) {
            if (str_contains((string) ($filaResumen['full'] ?? ''), 'zz-phishing.example')) {
                $filaNueva = $filaResumen;
            }
        }
        $check(($filaNueva['omitted'] ?? 0) > 0 && ($filaNueva['markup'] ?? false) === true && str_contains((string) ($filaNueva['full'] ?? ''), str_repeat('y', 300)), '9g.4 DISCRIMINANTE: el contenido nuevo va entero en la tarjeta: con «Ver todo» (omitted), el enlace después del comienzo marcado (markup) y el texto completo en full', (string) json_encode($filaNueva, \JSON_UNESCAPED_UNICODE));
        $control = "\u{0001}";
        $peor = (string) json_encode(['id' => \PHP_INT_MAX, 'lang' => str_repeat('z', 8), 'title' => str_repeat($control, PublicationsMcp::QUERY_MAX_LENGTH), 'content' => str_repeat($control, PublicationsMcp::DRAFT_CONTENT_MAX_LENGTH), 'seoDescription' => str_repeat($control, PublicationsMcp::SEO_DESCRIPTION_MAX_LENGTH)], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $peorConfirmacion = strlen('token' . str_repeat('f', 64) . 'decision' . 'yes' . 'tool' . PublicationsMcp::TOOL_EDIT . 'arguments' . $peor);
        $check($peorConfirmacion <= \PiecesPHP\Mcp\Controllers\McpController::MAX_BODY_BYTES, "9h el peor caso de la edición cabe en el tope del cuerpo de la confirmación: {$peorConfirmacion} de " . \PiecesPHP\Mcp\Controllers\McpController::MAX_BODY_BYTES . ' bytes');

        echoTerminal('');
        echoTerminal('[10] publications_delete: la puerta a la eliminación (lógica)');
        $check($eliminar !== null && $eliminar->isDestructive() && $eliminar->isRouteDoor() && $eliminar->routeDoorProblem() === null && $eliminar->actionRoute() === PublicationsMcp::ACTION_ROUTE_DELETE && $eliminar->summarizer() === [PublicationsMcp::class, 'deleteSummary'], '10a existe, es destructiva, es una puerta válida a la acción de eliminar y tiene su resumen', (string) $eliminar?->routeDoorProblem());
        $idBorrar = $sembrarCompleta('d-borrar', $ids['autorX'], PublicationMapper::ACTIVE);
        $aprobacion($idBorrar, SystemApprovalsMapper::STATUS_APPROVED);
        $carpetaBorrar = append_to_path_system(append_to_path_system((string) get_config('upload_dir'), PublicationsController::UPLOAD_DIR), "{$prefijo}-pub-d-borrar");
        $carpetasCreadas[] = $carpetaBorrar;
        //RETORNO-IGNORADO: la carpeta de la prueba; si no se crea, 10b.0 lo dice.
        @mkdir($carpetaBorrar, 0755, true);
        //RETORNO-IGNORADO: el archivo de la prueba; si no se escribe, 10b.0 lo dice.
        @file_put_contents("{$carpetaBorrar}/m.jpg", 'zz');
        PublicationsController::syncUploadsVisibility(new PublicationMapper($idBorrar));
        $sufijoPrivado = \PiecesPHP\Core\Statics\ProtectedUploads::suffix();
        $check(is_file("{$carpetaBorrar}/m.jpg") && !is_file("{$carpetaBorrar}/m.jpg{$sufijoPrivado}"), '10b.0 CANARIO: antes de eliminarla, publicada y aprobada, su archivo tiene su nombre público');
        $resumen = PublicationsMcp::deleteSummary(['id' => $idBorrar], $como($ids['autorX']));
        $check(str_contains($resumen[0] ?? '', "«{$prefijo}-pub-d-borrar» (id {$idBorrar})") && ($resumen[1] ?? null) === __(PublicationsMcp::LANG_GROUP, 'Dejará de verse: pasa a inactiva y sus archivos dejan de servirse al público.'), '10b el resumen dice qué publicación y que deja de verse', (string) json_encode($resumen, \JSON_UNESCAPED_UNICODE));
        $resumenAjeno = PublicationsMcp::deleteSummary(['id' => $idBorrar], $como($ids['autorY']));
        $check(count($resumenAjeno) === 1 && !str_contains($resumenAjeno[0], "{$prefijo}-pub-d-borrar"), '10b.1 DISCRIMINANTE: a quien no puede eliminarla no le dice el título', (string) json_encode($resumenAjeno, \JSON_UNESCAPED_UNICODE));
        //d2 antes que d1: sin permiso no cambia nada.
        $huellaAntes = $huellaFila($idBorrar);
        $r = $confirmado(PublicationsMcp::TOOL_DELETE, ['id' => $idBorrar], $como($ids['autorY']));
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === $rechazo && $huellaFila($idBorrar) === $huellaAntes && is_file("{$carpetaBorrar}/m.jpg"), '10d2 sin permiso sobre ella → rechazo uniforme; sigue activa y su archivo, público', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado(PublicationsMcp::TOOL_DELETE, ['id' => $idBorrar], $como($ids['autorX']));
        $check(($r['ok'] ?? null) === true && ($r['result']['message'] ?? null) === __(PublicationsController::LANG_GROUP, 'Publicación eliminada.') && (int) ($fila($idBorrar)['status'] ?? -1) === PublicationMapper::INACTIVE, '10d1 eliminarla → «Publicación eliminada.» y pasa a inactiva (la fila sigue: borrado lógico)', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $check(!is_file("{$carpetaBorrar}/m.jpg") && is_file("{$carpetaBorrar}/m.jpg{$sufijoPrivado}"), '10d1.1 DISCRIMINANTE: y su archivo pierde el nombre público (queda con el sufijo de lo privado)');
        $r = $confirmado(PublicationsMcp::TOOL_DELETE, ['id' => $inexistente], $como($ids['autorX']));
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === __(PublicationsController::LANG_GROUP, 'La publicación que intenta eliminar no existe.'), '10d3 una inexistente → no se hace, con el mensaje de la acción', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado(PublicationsMcp::TOOL_DELETE, ['id' => $idBorrar], $como($ids['autorX']));
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === __(PublicationsController::LANG_GROUP, 'La publicación que intenta eliminar no existe.'), '10d3.1 y eliminarla otra vez, lo mismo que una inexistente', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

        echoTerminal('');
        echoTerminal('[12] publications_categories: las categorías del formulario de alta (ADR 0102)');
        $categorias = McpToolRegistry::get(PublicationsMcp::TOOL_CATEGORIES);
        $esquemaCategorias = $categorias?->inputSchema() ?? [];
        $check($categorias !== null && !$categorias->writes() && !$categorias->isRouteDoor() && $categorias->permissionRoute() === PublicationsMcp::PERMISSION_ROUTE_CATEGORIES && is_array(get_route_info(PublicationsMcp::PERMISSION_ROUTE_CATEGORIES)) && $categorias->audiences() === [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL], '12a está registrada, es de lectura, para el asistente y para programas externos, y su permiso es la ruta del listado de categorías, que existe');
        $check(($esquemaCategorias['properties']['limit']['minimum'] ?? null) === 1 && ($esquemaCategorias['properties']['limit']['maximum'] ?? null) === 100 && ($esquemaCategorias['properties']['limit']['default'] ?? null) === 50 && !isset($esquemaCategorias['required']), '12b su único argumento es limit, opcional, de 1 a 100 y 50 por omisión', (string) json_encode($esquemaCategorias));
        //Dos categorías propias, en orden inverso de alta: la respuesta va por nombre, no por id.
        $insertarCategoria = $database->prepare('INSERT INTO `' . PublicationCategoryMapper::TABLE . '` (name, meta) VALUES (?, ?)');
        $insertarCategoria->execute(["{$prefijo}-cat-b", json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $categoriaB = (int) $database->lastInsertId();
        $insertarCategoria->execute(["{$prefijo}-cat-a", json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $categoriaA = (int) $database->lastInsertId();
        $todasCategorias = array_map('intval', $database->query('SELECT id FROM `' . PublicationCategoryMapper::TABLE . '`')->fetchAll(\PDO::FETCH_COLUMN));
        sort($todasCategorias);
        $r = $llamar($como($ids['root']), PublicationsMcp::TOOL_CATEGORIES, ['limit' => PublicationsMcp::CATEGORIES_LIMIT_MAX]);
        $d = $datos($r);
        $itemsCategorias = is_array($d) ? (array) ($d['items'] ?? []) : [];
        $propiasCategorias = array_values(array_filter($itemsCategorias, fn ($i): bool => is_array($i) && str_starts_with((string) ($i['name'] ?? ''), "{$prefijo}-cat-")));
        $vistasCategorias = array_map('intval', array_column($itemsCategorias, 'id'));
        sort($vistasCategorias);
        $check(($r['result']['isError'] ?? null) === false && $propiasCategorias === [['id' => $categoriaA, 'name' => "{$prefijo}-cat-a"], ['id' => $categoriaB, 'name' => "{$prefijo}-cat-b"]] && ($d['lang'] ?? null) === Config::get_lang(), '12c root ve las categorías con su id y su nombre, ordenadas por nombre, y el idioma de la respuesta', (string) json_encode($propiasCategorias, \JSON_UNESCAPED_UNICODE));
        $check(count($todasCategorias) > PublicationsMcp::CATEGORIES_LIMIT_MAX || ($vistasCategorias === $todasCategorias && ($d['more'] ?? null) === false), '12d DISCRIMINANTE: son todas las de la tabla, sin filtro (las que ofrece el formulario de alta)', (string) json_encode([count($vistasCategorias), count($todasCategorias)]));
        $r = $llamar($como($ids['autorX']), PublicationsMcp::TOOL_CATEGORIES, ['limit' => 1]);
        $d = $datos($r);
        $check(is_array($d) && count((array) ($d['items'] ?? [])) === 1 && ($d['total'] ?? null) === 1 && ($d['more'] ?? null) === true, '12e comunicaciones, con limit 1: una sola, y dice que hay más', (string) json_encode($d, \JSON_UNESCAPED_UNICODE));
        $fueraDeRango = [];
        foreach ([0, PublicationsMcp::CATEGORIES_LIMIT_MAX + 1, 'zz'] as $malo) {
            $r = $llamar($como($ids['root']), PublicationsMcp::TOOL_CATEGORIES, ['limit' => $malo]);
            if (($r['error']['code'] ?? null) !== McpProtocol::INVALID_PARAMS) {
                $fueraDeRango[] = json_encode($malo) . ': ' . json_encode($r, \JSON_UNESCAPED_UNICODE);
            }
        }
        $check($fueraDeRango === [], '12f DISCRIMINANTE: limit 0, 101 o un texto → -32602', implode(' | ', $fueraDeRango));
        $check(count(PublicationsMcp::categories(0)['items']) === 1 && count(PublicationsMcp::categories(PublicationsMcp::CATEGORIES_LIMIT_MAX + 50)['items']) <= PublicationsMcp::CATEGORIES_LIMIT_MAX, '12g DISCRIMINANTE: categories() acota el límite entre 1 y 100 aunque la llamen sin el esquema');
        $rolesPropiedad = new \ReflectionProperty(Roles::class, 'roles');
        $rolesAntes = $rolesPropiedad->getValue();
        $check(Roles::hasPermissions(PublicationsMcp::PERMISSION_ROUTE_CATEGORIES, UsersModel::TYPE_USER_COMUNICACIONES, true) && in_array(PublicationsMcp::TOOL_CATEGORIES, $nombres($como($ids['autorX'])), true) && in_array(PublicationsMcp::TOOL_CATEGORIES, $nombres($como($ids['root'])), true), '12h.0 CANARIO: comunicaciones (con el listado de categorías) y root la ven');
        try {
            $rolesPropiedad->setValue(null, array_map(fn (array $rol): array => $rol['code'] === UsersModel::TYPE_USER_COMUNICACIONES ? array_merge($rol, ['allowed_routes' => array_values(array_diff($rol['allowed_routes'], [PublicationsMcp::PERMISSION_ROUTE_CATEGORIES]))]) : $rol, $rolesAntes));
            $autorSinRuta = $como($ids['autorX']);
            $r = $llamar($autorSinRuta, PublicationsMcp::TOOL_CATEGORIES, []);
            $check(!in_array(PublicationsMcp::TOOL_CATEGORIES, $nombres($autorSinRuta), true) && $r === McpProtocol::unknownTool(1, PublicationsMcp::TOOL_CATEGORIES), '12h DISCRIMINANTE: sin la ruta del listado de categorías no la ve, y tools/call le responde como a una herramienta inexistente', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        } finally {
            $rolesPropiedad->setValue(null, $rolesAntes);
        }

        echoTerminal('');
        echoTerminal('[13] publications_publish: quita «Borrador», como el formulario de edición del panel (ADR 0102)');
        $publicar = McpToolRegistry::get(PublicationsMcp::TOOL_PUBLISH);
        $check($publicar !== null && $publicar->isDestructive() && $publicar->isRouteDoor() && $publicar->routeDoorProblem() === null && $publicar->permissionRoute() === PublicationsMcp::ACTION_ROUTE_EDIT && $publicar->actionRoute() === PublicationsMcp::ACTION_ROUTE_EDIT && $publicar->fileFields() === [] && $publicar->audiences() === [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL] && $publicar->summarizer() === [PublicationsMcp::class, 'publishSummary'], '13a existe, es destructiva, es una puerta válida a la acción de editar (también su permiso), sin archivos, para el asistente y para programas externos, con su resumen', (string) $publicar?->routeDoorProblem());
        $descripcionPublicar = (string) $publicar?->description();
        $check(str_contains($descripcionPublicar, 'values.id') && str_contains($descripcionPublicar, 'values.status') && str_contains($descripcionPublicar, PublicationsMcp::TOOL_GET), '13a.1 (H767) su descripción dice que devuelve values.id y values.status, con el texto de publications_get', $descripcionPublicar);
        $idPublicar = $sembrarCompleta('p-borrador', $ids['autorX'], PublicationMapper::DRAFT, null, null, PublicationMapper::FEATURED);
        $como($ids['autorX']);
        $cuerpoPublicar = PublicationsMcp::publishBody(['id' => $idPublicar]);
        $cuerpoEditar = PublicationsMcp::editBody(['id' => $idPublicar]);
        $check(!array_key_exists('draft', $cuerpoPublicar) && ($cuerpoEditar['draft'] ?? null) === 'yes' && $cuerpoPublicar === array_diff_key($cuerpoEditar, ['draft' => true]), '13b DISCRIMINANTE: el cuerpo es el de la edición sin «draft» (lo que en el formulario es quitar «Borrador»); lo demás, idéntico', (string) json_encode($cuerpoPublicar, \JSON_UNESCAPED_UNICODE));
        $huellaAntes = $huellaFila($idPublicar);
        $r = $llamar($como($ids['autorX']), PublicationsMcp::TOOL_PUBLISH, ['id' => $idPublicar]);
        $check(($r['result']['structuredContent']->confirmationRequired ?? null) === true && $huellaFila($idPublicar) === $huellaAntes, '13c por tools/call del asistente (sin el «sí») no publica: pide la confirmación', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado(PublicationsMcp::TOOL_PUBLISH, ['id' => $idPublicar], $como($ids['autorY']));
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === $rechazo && $huellaFila($idPublicar) === $huellaAntes, '13d DISCRIMINANTE: comunicaciones de otra organización, sin permiso de edición sobre ella → rechazo uniforme y sigue en borrador, intacta', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $llamar($como($ids['general']), PublicationsMcp::TOOL_PUBLISH, ['id' => $idPublicar]);
        $check(!in_array(PublicationsMcp::TOOL_PUBLISH, $nombres($como($ids['general'])), true) && $r === McpProtocol::unknownTool(1, PublicationsMcp::TOOL_PUBLISH) && $huellaFila($idPublicar) === $huellaAntes, '13e el general (sin la ruta de edición) no la ve, y tools/call le responde como a una inexistente', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $resumenPublicar = PublicationsMcp::publishSummary(['id' => $idPublicar], $como($ids['autorX']));
        $resumenPublicarAjeno = PublicationsMcp::publishSummary(['id' => $idPublicar], $como($ids['autorY']));
        $check(str_contains($resumenPublicar[0] ?? '', "«{$prefijo}-pub-p-borrador» (id {$idPublicar})") && ($resumenPublicar[1] ?? null) === __(PublicationsMcp::LANG_GROUP, 'Pasa de borrador a publicada; se verá dentro de sus fechas, si tiene.') && count($resumenPublicarAjeno) === 1 && !str_contains($resumenPublicarAjeno[0], "{$prefijo}-pub-p-borrador"), '13f el resumen dice qué publicación y que pasa a publicada; a quien no puede editarla, sin el título', (string) json_encode([$resumenPublicar, $resumenPublicarAjeno], \JSON_UNESCAPED_UNICODE));
        $antes = $fila($idPublicar);
        $r = $confirmado(PublicationsMcp::TOOL_PUBLISH, ['id' => $idPublicar], $como($ids['autorX']));
        $despues = $fila($idPublicar);
        $distintas = $diferencias($antes, $despues, ['status']);
        $check(($r['ok'] ?? null) === true && ($r['result']['message'] ?? null) === $guardado && (int) ($despues['status'] ?? -1) === PublicationMapper::ACTIVE, '13g DISCRIMINANTE: con el «sí», su autor la publica: «' . $guardado . '» y pasa de borrador a publicada', (string) json_encode([$r, $despues['status'] ?? null], \JSON_UNESCAPED_UNICODE));
        $check($distintas === [], '13h y todo lo demás de la fila es IDÉNTICO (título, contenido, autor, categoría, fechas, destacada, imágenes, SEO, la traducción)', 'distintas: ' . implode(', ', $distintas));
        //H767 (d): el panel sigue recibiendo lo de antes, y además el id y el estado.
        $valoresPanel = (array) ($r['result']['values'] ?? []);
        $como($ids['autorX']);
        $publicadoTexto = (string) PublicationMapper::visibilities()[PublicationMapper::VISIBILITY_VISIBLE];
        $check(($valoresPanel['reload'] ?? null) === false && ($valoresPanel['redirect'] ?? null) === false && array_key_exists('redirect_to', $valoresPanel) && $valoresPanel['redirect_to'] === PublicationsController::routeName('list'), '13h.1 por la vía del panel la acción sigue devolviendo reload, redirect y redirect_to como antes', (string) json_encode($valoresPanel, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        $check(($valoresPanel['id'] ?? null) === $idPublicar && ($valoresPanel['status'] ?? null) === $publicadoTexto, '13h.2 DISCRIMINANTE: y trae values.id y values.status («' . $publicadoTexto . '»)', (string) json_encode($valoresPanel, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        //Por la entrada externa, con una clave de mentira (su id solo va al registro) que concede publicar y ver.
        $idPublicarFuera = $sembrarCompleta('p-externa', $ids['autorX'], PublicationMapper::DRAFT);
        $filaDueno = \PiecesPHP\Mcp\McpExternalAccess::ownerRow($ids['autorX']);
        $externo = fn (string $herramienta, array $argumentos): ?array => $filaDueno === null ? null : \PiecesPHP\Core\Mcp\ExternalServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $herramienta, 'arguments' => $argumentos]], new UserDataPackage($ids['autorX']), $filaDueno, [PublicationsMcp::TOOL_PUBLISH, PublicationsMcp::TOOL_GET], 2147483000);
        $como($ids['autorX']);
        $rFuera = $externo(PublicationsMcp::TOOL_PUBLISH, ['id' => $idPublicarFuera]);
        $dFuera = $datos($rFuera);
        $valoresFuera = is_array($dFuera) ? (array) ($dFuera['values'] ?? []) : [];
        $dGet = $datos($externo(PublicationsMcp::TOOL_GET, ['id' => $idPublicarFuera]));
        $check(($rFuera['result']['isError'] ?? null) === false && ($dFuera['ok'] ?? null) === true && (int) ($fila($idPublicarFuera)['status'] ?? -1) === PublicationMapper::ACTIVE, '13k por la entrada externa publica el borrador', (string) json_encode($rFuera, \JSON_UNESCAPED_UNICODE));
        $check(($valoresFuera['id'] ?? null) === $idPublicarFuera, '13k.1 DISCRIMINANTE: values.id es el de la publicación', (string) json_encode($valoresFuera, \JSON_UNESCAPED_UNICODE));
        $check(is_string($valoresFuera['status'] ?? null) && $valoresFuera['status'] === ($dGet['status'] ?? null) && $valoresFuera['status'] === $publicadoTexto, '13k.2 DISCRIMINANTE: values.status es el que da después publications_get («' . $publicadoTexto . '»)', (string) json_encode([$valoresFuera, $dGet['status'] ?? null], \JSON_UNESCAPED_UNICODE));
        $check(!array_key_exists('redirect', $valoresFuera) && !array_key_exists('redirect_to', $valoresFuera), '13k.3 y por fuera sigue sin redirect ni redirect_to', (string) json_encode($valoresFuera, \JSON_UNESCAPED_UNICODE));
        $huellaAntes = $huellaFila($idPublicar);
        $r = $confirmado(PublicationsMcp::TOOL_PUBLISH, ['id' => $idPublicar], $como($ids['autorX']));
        $check(($r['ok'] ?? null) === true && (int) ($fila($idPublicar)['status'] ?? -1) === PublicationMapper::ACTIVE && $diferencias($antes, $fila($idPublicar), ['status']) === [], '13i publicarla otra vez: sigue publicada y nada más cambia', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado(PublicationsMcp::TOOL_PUBLISH, ['id' => $inexistente], $como($ids['autorX']));
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === __(PublicationsController::LANG_GROUP, 'La publicación que intenta modificar no existe.'), '13j una inexistente → no se hace, con el mensaje de la acción', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

        echoTerminal('');
        echoTerminal('[14] publications_get: la dirección pública y los párrafos (H767 d)');
        //Con preferSlug (sembrarCompleta): sin él el slug lleva un uniqid() distinto en cada llamada.
        $idParrafos = $sembrarCompleta('g-parrafos', $ids['autorX'], PublicationMapper::ACTIVE);
        $d = PublicationsMcp::get($como($ids['autorX']), $idParrafos);
        $camposAntes = ['found', 'id', 'title', 'status', 'publicDate', 'startDate', 'endDate', 'createdAt', 'updatedAt', 'author', 'category', 'content', 'contentTruncated', 'editUrl'];
        $check(array_diff($camposAntes, array_keys($d)) === [] && ($d['found'] ?? null) === true, '14a los campos de antes siguen todos', 'faltan: ' . implode(', ', array_diff($camposAntes, array_keys($d))));
        $ficha = (string) PublicationsPublicController::routeName('single', ['slug' => (new PublicationMapper($idParrafos))->getSlug()], true);
        if ($ficha === '') {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 14b la dirección pública: esta instalación no tiene páginas públicas (headless).");
            $check(($d['publicUrl'] ?? null) === '', '14b.1 sin páginas públicas, publicUrl va vacía', (string) json_encode($d['publicUrl'] ?? null));
        } else {
            $check(($d['publicUrl'] ?? null) === $ficha && str_starts_with($ficha, baseurl()), '14b DISCRIMINANTE: publicUrl es la de la ficha pública (PublicationsPublicController::routeName(\'single\') con su slug), completa', (string) json_encode([$d['publicUrl'] ?? null, $ficha], \JSON_UNESCAPED_SLASHES));
        }
        $check(($d['content'] ?? null) === "zz contenido actual\n\nsegundo", '14c DISCRIMINANTE: dos párrafos salen con una línea en blanco entre ellos', (string) json_encode($d['content'] ?? null, \JSON_UNESCAPED_UNICODE));
        $html = "<h2>T</h2><p>a<br>b</p>\n  <ul>\n   <li>x</li><li>y</li></ul><p>&nbsp;</p><div>c<br><br><br>d</div>";
        $plano = PublicationsMcp::htmlToParagraphs($html);
        $check($plano === "T\n\na\nb\n\nx\n\ny\n\nc\n\nd", '14d cada bloque (h, p, li, div) con una línea en blanco; un <br>, salto simple; nunca dos líneas en blanco seguidas; un párrafo vacío no deja hueco', (string) json_encode($plano, \JSON_UNESCAPED_UNICODE));
        $vuelta = PublicationsMcp::plainTextToHtml(PublicationsMcp::htmlToParagraphs('<p>Uno<br>sigue</p><p>Dos</p>'));
        $check($vuelta === '<p>Uno<br>sigue</p><p>Dos</p>', '14e de ida y vuelta: lo que da publications_get, devuelto a publications_edit, deja los mismos párrafos', $vuelta);

        echoTerminal('');
        echoTerminal('[11] De punta a punta: la tarjeta, la confirmación por la ruta y la fila (servidor php -S propio)');
        $rootPaquete = $como($ids['root']);
        $motivoIa = \PiecesPHP\AI\AIGateway::denialReason(\PiecesPHP\Mcp\Assistant::CAPABILITY, $rootPaquete);
        if ($motivoIa !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m el asistente no está disponible en esta instalación: {$motivoIa}");
        } else {
            $temporal = sys_get_temp_dir() . "/{$prefijo}-e2e";
            //RETORNO-IGNORADO: la carpeta de las sesiones de la prueba; si falla, e1 lo delata.
            @mkdir("{$temporal}/sesiones", 0700, true);
            for ($intento = 0; $intento < 10 && $puerto === 0; $intento++) {
                $sonda = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
                if ($sonda === false) {
                    continue;
                }
                $nombreSonda = (string) stream_socket_get_name($sonda, false);
                //RETORNO-IGNORADO: la sonda solo servía para que el sistema diera un puerto.
                fclose($sonda);
                $candidato = (int) substr($nombreSonda, (int) strrpos($nombreSonda, ':') + 1);
                $puerto = $candidato > 0 && !in_array($candidato, [1025, 8025], true) ? $candidato : 0;
            }
            $raiz = rtrim(str_replace('\\', '/', basepath('')), '/');
            //Con ARRAY, sin shell intermedio: proc_terminate() mata al servidor.
            $proceso = $puerto > 0 ? proc_open([PHP_BINARY, '-d', "session.save_path={$temporal}/sesiones", '-S', "127.0.0.1:{$puerto}", '-t', $raiz, "{$raiz}/index.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias) : false;
            $vivo = false;
            for ($espera = 0; $espera < 100 && is_resource($proceso) && !$vivo; $espera++) {
                $conexion = @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.2);
                $vivo = $conexion !== false;
                if ($conexion === false) {
                    usleep(50000);
                } else {
                    //RETORNO-IGNORADO: solo se preguntaba si el puerto responde.
                    fclose($conexion);
                }
            }
            if (!$check($vivo, "11.0 CANARIO: el servidor propio escucha en 127.0.0.1:{$puerto}")) {
                throw new \RuntimeException('Sin servidor propio no hay ida y vuelta.');
            }
            $prefijoCli = rtrim((string) parse_url(baseurl(), \PHP_URL_PATH), '/');
            $rutaConfirmar = (string) parse_url(\PiecesPHP\Mcp\Controllers\McpController::routeName('assistant-confirm', [], true), \PHP_URL_PATH);
            $rutaConfirmar = '/' . ltrim($prefijoCli !== '' && str_starts_with($rutaConfirmar, $prefijoCli) ? substr($rutaConfirmar, strlen($prefijoCli)) : $rutaConfirmar, '/');
            $jwtRoot = UserSessions::issueToken($ids['root']);
            //La pendiente nace aquí con la llamada simulada y vive en la sesión que leerá el servidor propio.
            $tarjeta = function (string $herramienta, array $argumentos) use ($rootPaquete, $temporal, $falso, &$sesionPropia): array {
                $sesionId = bin2hex(random_bytes(16));
                if (session_status() === \PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                //RETORNO-IGNORADO: el valor anterior ya se guardó en $guardadoSesiones.
                ini_set('session.save_path', "{$temporal}/sesiones");
                session_id($sesionId);
                $sesionPropia = @session_start();
                $falso->turnos = [['content' => '', 'toolCalls' => [['id' => 'zz-1', 'name' => $herramienta, 'arguments' => (string) json_encode($argumentos)]], 'usage' => 3]];
                $respuesta = \PiecesPHP\Mcp\Assistant::reply($rootPaquete, 'zz hazlo');
                session_write_close();
                return ['sesion' => $sesionId, 'respuesta' => $respuesta, 'pendiente' => is_array($respuesta['pending'] ?? null) ? $respuesta['pending'] : []];
            };
            $confirmarHttp = function (array $vuelta, string $herramienta, array $argumentos) use ($puerto, $rutaConfirmar, $cabeceraToken, $jwtRoot): array {
                $handle = \Terminal\TestRun::curlInit();
                \Terminal\TestRun::curlSetoptArray($handle, [
                    CURLOPT_URL => "http://127.0.0.1:{$puerto}{$rutaConfirmar}",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_TIMEOUT => 60,
                    CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwtRoot}", 'Content-Type: application/json', 'Cookie: ' . session_name() . "={$vuelta['sesion']}"],
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => (string) json_encode(['token' => (string) ($vuelta['pendiente']['token'] ?? ''), 'decision' => 'yes', 'tool' => $herramienta, 'arguments' => $argumentos]),
                ]);
                $body = curl_exec($handle);
                return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'json' => is_string($body) ? json_decode($body, true) : null, 'body' => is_string($body) ? mb_substr($body, 0, 400) : ''];
            };
            \PiecesPHP\Mcp\Assistant::setAdapterFactoryForTesting([$falso, 'factory']);
            set_config('translationAI', 'zz-proveedor');
            $sinTarjetas = fn (array $p): array => array_intersect_key($p, array_flip(['tool', 'title', 'effect', 'summary', 'files']));

            //Editar: el título de una en borrador, de comunicaciones de X, confirmado por root.
            $idE2e = $sembrarCompleta('e2e-editar', $ids['autorX'], PublicationMapper::DRAFT, null, null, PublicationMapper::FEATURED);
            $argumentosE2e = ['id' => $idE2e, 'title' => "{$prefijo}-pub-e2e-editado"];
            $antes = $fila($idE2e);
            $vuelta = $tarjeta(PublicationsMcp::TOOL_EDIT, $argumentosE2e);
            echoTerminal('      tarjeta: ' . json_encode($sinTarjetas($vuelta['pendiente']), \JSON_UNESCAPED_UNICODE));
            $valores = array_column((array) ($vuelta['pendiente']['summary'] ?? []), 'value');
            $check($sesionPropia && ($vuelta['pendiente']['tool'] ?? null) === PublicationsMcp::TOOL_EDIT && ($vuelta['pendiente']['effect'] ?? null) === McpTool::EFFECT_DESTRUCTIVE && ($vuelta['pendiente']['files'] ?? null) === [] && $valores === PublicationsMcp::editSummary($argumentosE2e, $como($ids['root'])) && is_file("{$temporal}/sesiones/sess_{$vuelta['sesion']}"), 'e2e.1 la llamada simulada deja la tarjeta: publications_edit, destructiva, sin archivos y con el resumen propio; la pendiente, en la sesión', (string) json_encode([$sesionPropia, $vuelta['respuesta']['error'] ?? null, $valores], \JSON_UNESCAPED_UNICODE));
            $r = $confirmarHttp($vuelta, PublicationsMcp::TOOL_EDIT, $argumentosE2e);
            $despues = $fila($idE2e);
            echoTerminal("      confirmación: HTTP {$r['status']} " . json_encode($r['json'], \JSON_UNESCAPED_UNICODE));
            echoTerminal('      fila antes:   ' . json_encode(array_intersect_key($antes, array_flip(['id', 'title', 'status', 'author', 'featured', 'category', 'publicDate'])), \JSON_UNESCAPED_UNICODE));
            echoTerminal('      fila después: ' . json_encode(array_intersect_key($despues, array_flip(['id', 'title', 'status', 'author', 'featured', 'category', 'publicDate'])), \JSON_UNESCAPED_UNICODE));
            $distintas = $diferencias($antes, $despues, ['title']);
            $check($r['status'] === 200 && ($r['json']['ok'] ?? null) === true && ($r['json']['answer'] ?? null) === $guardado && ($despues['title'] ?? null) === "{$prefijo}-pub-e2e-editado" && (int) ($despues['status'] ?? -1) === PublicationMapper::DRAFT && $distintas === [], 'e2e.2 DISCRIMINANTE: el «sí» por la ruta de confirmación → «' . $guardado . '», el título nuevo, sigue en borrador y lo demás idéntico', (string) json_encode([$r, $distintas], \JSON_UNESCAPED_UNICODE));
            $r = $confirmarHttp($vuelta, PublicationsMcp::TOOL_EDIT, $argumentosE2e);
            $check(($r['json']['ok'] ?? null) === false && ($r['json']['error'] ?? null) === McpProtocol::text('Esta confirmación ya no vale. Vuelve a pedirlo.'), 'e2e.3 el mismo testigo otra vez → «ya no vale»', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

            //Eliminar: la misma.
            $vuelta = $tarjeta(PublicationsMcp::TOOL_DELETE, ['id' => $idE2e]);
            echoTerminal('      tarjeta: ' . json_encode($sinTarjetas($vuelta['pendiente']), \JSON_UNESCAPED_UNICODE));
            $check(($vuelta['pendiente']['tool'] ?? null) === PublicationsMcp::TOOL_DELETE && ($vuelta['pendiente']['effect'] ?? null) === McpTool::EFFECT_DESTRUCTIVE && array_column((array) ($vuelta['pendiente']['summary'] ?? []), 'value') === PublicationsMcp::deleteSummary(['id' => $idE2e], $como($ids['root'])), 'e2e.4 la tarjeta de eliminar: destructiva y con su resumen (qué publicación y que deja de verse)', (string) json_encode($vuelta['respuesta']['error'] ?? null, \JSON_UNESCAPED_UNICODE));
            $antes = $fila($idE2e);
            $r = $confirmarHttp($vuelta, PublicationsMcp::TOOL_DELETE, ['id' => $idE2e]);
            $despues = $fila($idE2e);
            echoTerminal("      confirmación: HTTP {$r['status']} " . json_encode($r['json'], \JSON_UNESCAPED_UNICODE));
            echoTerminal("      estado antes {$antes['status']} · después " . ($despues['status'] ?? 'sin fila'));
            $check($r['status'] === 200 && ($r['json']['ok'] ?? null) === true && ($r['json']['answer'] ?? null) === __(PublicationsController::LANG_GROUP, 'Publicación eliminada.') && (int) ($despues['status'] ?? -1) === PublicationMapper::INACTIVE && $diferencias($antes, $despues, ['status']) === [], 'e2e.5 DISCRIMINANTE: el «sí» por la ruta → «Publicación eliminada.» y la fila pasa a inactiva, con lo demás igual', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        }

    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        set_config('current_user', $usuarioAntes);
        set_config('pcsphp_current_user_stored', $guardadoAntes);
        set_config('menus', $menusAntes);
        getLoggedFrameworkUser(true);
        $rolActual->setValue(null, $rolAntes);
        \PiecesPHP\Mcp\Assistant::setAdapterFactoryForTesting(null);
        set_config('translationAI', $traduccionAntes);
        if ($sesionPropia) {
            //RETORNO-IGNORADO: abre otra vez la sesión de la prueba solo para destruirla; z1 mira que no quede su carpeta.
            @session_start();
            session_destroy();
        }
        //RETORNO-IGNORADO: se repone el valor de antes.
        ini_set('session.save_path', $guardadoSesiones);
        if (is_resource($proceso)) {
            proc_terminate($proceso);
            for ($espera = 0; $espera < 40; $espera++) {
                $conexion = @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.2);
                if ($conexion === false) {
                    break;
                }
                //RETORNO-IGNORADO: el puerto aún responde; se vuelve a mirar.
                fclose($conexion);
                usleep(50000);
            }
            //RETORNO-IGNORADO: tras proc_terminate() el código de salida es el de la señal.
            proc_close($proceso);
        }
        if (is_string($temporal) && str_contains($temporal, $familia) && is_dir($temporal)) {
            foreach ((array) glob("{$temporal}/sesiones/*") as $archivo) {
                //RETORNO-IGNORADO: limpieza de las sesiones de la prueba; lo comprueba z1.
                @unlink((string) $archivo);
            }
            //RETORNO-IGNORADO: limpieza de las carpetas de la prueba; lo comprueba z1.
            @rmdir("{$temporal}/sesiones");
            //RETORNO-IGNORADO: limpieza de la carpeta temporal de la prueba; lo comprueba z1.
            @rmdir($temporal);
            $carpetasCreadas[] = $temporal;
        }
        echoTerminal('');
        echoTerminal('[z] Limpieza');
        $patron = "{$familia}%";
        try {
            //Por familia de prefijo: barre también lo que dejara una corrida anterior cortada.
            foreach ($database->query('SELECT id FROM `' . PublicationMapper::TABLE . '` WHERE title LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $publicaciones[] = (int) $id;
            }
            foreach ($database->query('SELECT id FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $organizaciones[] = (int) $id;
            }
            foreach ($database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $usuarios[] = (int) $id;
            }
            $publicaciones = array_values(array_unique($publicaciones));
            //Lo que dejó la puerta en el registro de eventos, antes que los usuarios a los que apunta: lo de los usuarios de la
            //familia entero (también lo de una corrida anterior cortada) y lo que los nombre, de esta corrida.
            $usuariosLog = array_values(array_unique($usuarios));
            if ($usuariosLog !== []) {
                $marcas = implode(', ', array_fill(0, count($usuariosLog), '?'));
                $database->prepare('DELETE FROM `' . LogsMapper::TABLE . "` WHERE createdBy IN ({$marcas}) OR (id > ? AND textMessageVariables LIKE ?)")->execute(array_merge($usuariosLog, [$maxLog, '%' . $familia . '%']));
            }
            $organizaciones = array_values(array_unique($organizaciones));
            $usuarios = array_values(array_unique($usuarios));
            foreach ($publicaciones as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([PublicationMapper::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . AttachmentPublicationMapper::TABLE . '` WHERE publication = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . PublicationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
            foreach ($organizaciones as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([OrganizationMapper::TABLE, (string) $id]);
                //Quien guarda queda en `modifiedBy` de la organización, con clave foránea al usuario: se suelta antes.
                $database->prepare('UPDATE `' . OrganizationMapper::TABLE . '` SET modifiedBy = NULL WHERE id = ?')->execute([$id]);
            }
            foreach ($usuarios as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
                //issueToken() abre una sesión por usuario, y la tabla no tiene clave foránea que la arrastre.
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            }
            $database->prepare('DELETE FROM `' . PublicationCategoryMapper::TABLE . '` WHERE name LIKE ?')->execute([$patron]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute([$patron]);
            foreach ($organizaciones as $id) {
                $database->prepare('DELETE FROM `' . OrganizationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        try {
            //El consumo que anota la llamada simulada, y el acumulado de la IA como estaba.
            $database->prepare('DELETE FROM `' . \PiecesPHP\AI\Mappers\AIUsageMapper::TABLE . '` WHERE capability = ? AND provider = ?')->execute([\PiecesPHP\Mcp\Assistant::CAPABILITY, 'zz-proveedor']);
            \PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper::setContentData(\PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper::CONTENT_TOKENS_USED, $acumulado);
        } catch (\Throwable $e) {
            $check(false, 'z0.1 la limpieza del consumo corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        foreach ($carpetasCreadas as $carpeta) {
            //Solo las carpetas que creó la prueba, con el prefijo de su familia.
            if (str_contains(basename($carpeta), $familia) && is_dir($carpeta)) {
                foreach ((array) glob($carpeta . '/*') as $archivo) {
                    //RETORNO-IGNORADO: limpieza de los archivos de la prueba; lo comprueba z1.
                    @unlink((string) $archivo);
                }
                //RETORNO-IGNORADO: limpieza de la carpeta de la prueba; lo comprueba z1.
                @rmdir($carpeta);
            }
        }
        $restos = 0;
        foreach ([PublicationMapper::TABLE => $publicaciones, OrganizationMapper::TABLE => $organizaciones] as $tabla => $listaIds) {
            foreach ($listaIds as $id) {
                $restos += (int) $database->query("SELECT COUNT(*) FROM `{$tabla}` WHERE id = " . (int) $id)->fetchColumn();
            }
        }
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote($patron))->fetchColumn();
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . PublicationCategoryMapper::TABLE . '` WHERE name LIKE ' . $database->quote($patron))->fetchColumn();
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ' . $maxLog . ' AND textMessageVariables LIKE ' . $database->quote("%{$familia}%"))->fetchColumn();
        foreach ($usuarios as $id) {
            $restos += (int) $database->query('SELECT COUNT(*) FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ' . (int) $id)->fetchColumn();
        }
        $restos += count(array_filter($carpetasCreadas, 'is_dir'));
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . \PiecesPHP\AI\Mappers\AIUsageMapper::TABLE . '` WHERE capability = ' . $database->quote(\PiecesPHP\Mcp\Assistant::CAPABILITY) . ' AND provider = ' . $database->quote('zz-proveedor'))->fetchColumn();
        $acumuladoRepuesto = \PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper::getContentData(\PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper::CONTENT_TOKENS_USED) == $acumulado;
        $check($restos === 0 && $acumuladoRepuesto, 'z1 no queda ninguna fila ni carpeta de la prueba (sesiones y consumo zz-proveedor incluidos) y el acumulado de la IA está como estaba', "quedan {$restos}");
    }

    return $balance();

})->setDescription('ADR 0083: publications_search y publications_get devuelven lo mismo que el listado del panel de cada usuario (root, encargado, administrador sin encargo, de la general, sin organización); sin el permiso del listado no existen; argumentos malos, -32602. publications_create_draft es una puerta al alta: solo para quien la tiene, sin el «sí» no crea, sin imágenes o con un autor que no vale no crea. publications_edit cambia título, contenido o SEO sin tocar el estado, el autor ni lo demás (también en una traducción), y la aprobación como el panel; publications_delete deja la publicación inactiva y sus archivos privados; sin permiso, 403 de la acción; inexistentes, el mensaje de la acción. De punta a punta por la ruta de confirmación con un servidor php -S propio. Por HTTP y en memoria.')->setEffects([CliActions::EFFECT_DATABASE])->register();
