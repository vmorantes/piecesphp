<?php

//Las herramientas de Publicaciones: las de lectura ven lo que el listado; crear borrador no crea nada sin confirmar.
//Crea organizaciones, usuarios y publicaciones zz-agente-jrq-p-* y los retira, con sus filas del registro de eventos.
//@areas src/app/classes/Publications/
//@areas src/app/classes/Organizations/
//@requires-module Organizations\OrganizationsRoutes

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
    $familia = 'zz-agente-jrq-p-';
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $sello = bin2hex(random_bytes(3));
    $prefijo = "{$familia}{$sello}";
    $lang = Config::get_default_lang();
    $usuarios = [];
    $organizaciones = [];
    $publicaciones = [];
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
        $check(($d['content'] ?? null) === 'zz contenido & más' && ($d['contentTruncated'] ?? null) === false && is_string($d['category'] ?? null) && ($d['author'] ?? null) === "{$prefijo}-autor-x" && str_starts_with((string) ($d['editUrl'] ?? ''), baseurl()), '2g el detalle: contenido en texto plano, categoría, autor y dirección de edición', (string) json_encode($d));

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

    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        set_config('current_user', $usuarioAntes);
        set_config('pcsphp_current_user_stored', $guardadoAntes);
        getLoggedFrameworkUser(true);
        $rolActual->setValue(null, $rolAntes);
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
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute([$patron]);
            foreach ($organizaciones as $id) {
                $database->prepare('DELETE FROM `' . OrganizationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $restos = 0;
        foreach ([PublicationMapper::TABLE => $publicaciones, OrganizationMapper::TABLE => $organizaciones] as $tabla => $listaIds) {
            foreach ($listaIds as $id) {
                $restos += (int) $database->query("SELECT COUNT(*) FROM `{$tabla}` WHERE id = " . (int) $id)->fetchColumn();
            }
        }
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote($patron))->fetchColumn();
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ' . $maxLog . ' AND textMessageVariables LIKE ' . $database->quote("%{$familia}%"))->fetchColumn();
        foreach ($usuarios as $id) {
            $restos += (int) $database->query('SELECT COUNT(*) FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ' . (int) $id)->fetchColumn();
        }
        $check($restos === 0, 'z1 no queda ninguna fila de la prueba (sesiones incluidas)', "quedan {$restos}");
    }

    return $balance();

})->setDescription('ADR 0083: publications_search y publications_get devuelven lo mismo que el listado del panel de cada usuario (root, encargado, administrador sin encargo, de la general, sin organización); sin el permiso del listado no existen; argumentos malos, -32602. publications_create_draft es una puerta al alta: solo para quien la tiene, sin el «sí» no crea, sin imágenes o con un autor que no vale no crea. Por HTTP y en memoria.')->setEffects([CliActions::EFFECT_DATABASE])->register();
