<?php

//Las herramientas de lectura de Publicaciones (ADR 0083): ven lo mismo que el listado del panel, usuario por usuario.
//Crea organizaciones, usuarios y publicaciones zz-agente-jrl-w-* y los retira.
//@areas src/app/classes/Publications/
//@areas src/app/classes/Organizations/
//@requires-module Organizations\OrganizationsRoutes

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Mcp\McpProtocol;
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
use Publications\Mcp\PublicationsTools;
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
    $familia = 'zz-agente-jrl-w-';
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
        getLoggedFrameworkUser(true);
        return new UserDataPackage($id);
    };

    $usuarioAntes = get_config('current_user');
    $guardadoAntes = get_config('pcsphp_current_user_stored');

    try {
        echoTerminal('[0] El registro');
        $search = McpToolRegistry::get(PublicationsTools::TOOL_SEARCH);
        $get = McpToolRegistry::get(PublicationsTools::TOOL_GET);
        $check($search !== null && $get !== null && !$search->writes() && !$get->writes(), '0a publications_search y publications_get están registradas, y son de lectura');
        $check(is_array(get_route_info(PublicationsTools::PERMISSION_ROUTE_LIST)) && $search?->permissionRoute() === PublicationsTools::PERMISSION_ROUTE_LIST && $get?->permissionRoute() === PublicationsTools::PERMISSION_ROUTE_LIST, '0b su permiso es la ruta del listado del panel, y esa ruta existe');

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
            $r = $llamar($como($ids[$quien]), PublicationsTools::TOOL_SEARCH, ['query' => $prefijo, 'limit' => PublicationsTools::SEARCH_LIMIT_MAX]);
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
        $r = $llamar($como($ids['root']), PublicationsTools::TOOL_SEARCH, ['query' => $prefijo, 'limit' => 2]);
        $check(count((array) ($datos($r)['items'] ?? [])) === 2, '1i el límite se respeta (2 de 7)');
        $r = $llamar($como($ids['root']), PublicationsTools::TOOL_SEARCH, ['query' => "{$prefijo}%"]);
        $check(($datos($r)['items'] ?? null) === [], '1j un «%» del texto se busca como texto, no como comodín');

        echoTerminal('');
        echoTerminal('[2] publications_get: solo lo que su listado le enseña; lo demás, como si no existiera');
        $inexistente = 2147483000;
        foreach ($casos as $quien => $caso) {
            $usuario = $como($ids[$quien]);
            $respuestaInexistente = $llamar($usuario, PublicationsTools::TOOL_GET, ['id' => $inexistente]);
            $mal = [];
            foreach ($publicaciones as $sufijo => $id) {
                $r = $llamar($usuario, PublicationsTools::TOOL_GET, ['id' => $id]);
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
        $d = $datos($llamar($como($ids['encargado']), PublicationsTools::TOOL_GET, ['id' => $publicaciones['x']]));
        $check(($d['content'] ?? null) === 'zz contenido & más' && ($d['contentTruncated'] ?? null) === false && is_string($d['category'] ?? null) && ($d['author'] ?? null) === "{$prefijo}-autor-x" && str_starts_with((string) ($d['editUrl'] ?? ''), baseurl()), '2g el detalle: contenido en texto plano, categoría, autor y dirección de edición', (string) json_encode($d));

        echoTerminal('');
        echoTerminal('[3] Sin el permiso del listado');
        $general = $como($ids['general']);
        $check(!Roles::hasPermissions(PublicationsTools::PERMISSION_ROUTE_LIST, UsersModel::TYPE_USER_GENERAL, true), '3.0 CANARIO: el usuario general no tiene la ruta del listado');
        $lista = $nombres($general);
        $check(!in_array(PublicationsTools::TOOL_SEARCH, $lista, true) && !in_array(PublicationsTools::TOOL_GET, $lista, true), '3a no las ve en tools/list');
        $check(in_array(PublicationsTools::TOOL_SEARCH, $nombres($como($ids['root'])), true), '3a.1 CANARIO: root sí las ve');
        $sinPermisoSearch = $llamar($general, PublicationsTools::TOOL_SEARCH, ['query' => $prefijo]);
        $sinPermisoGet = $llamar($general, PublicationsTools::TOOL_GET, ['id' => $publicaciones['x']]);
        $check($sinPermisoSearch === McpProtocol::unknownTool(1, PublicationsTools::TOOL_SEARCH) && $sinPermisoGet === McpProtocol::unknownTool(1, PublicationsTools::TOOL_GET) && !str_contains((string) json_encode([$sinPermisoSearch, $sinPermisoGet]), $prefijo), '3b tools/call responde lo mismo que con una herramienta inexistente, sin ningún dato', (string) json_encode($sinPermisoSearch));

        echoTerminal('');
        echoTerminal('[4] Argumentos malos');
        $root = $como($ids['root']);
        $malos = [
            'query vacío' => [PublicationsTools::TOOL_SEARCH, ['query' => '']],
            'query de 256 caracteres' => [PublicationsTools::TOOL_SEARCH, ['query' => str_repeat('a', PublicationsTools::QUERY_MAX_LENGTH + 1)]],
            'sin query' => [PublicationsTools::TOOL_SEARCH, []],
            'limit 0' => [PublicationsTools::TOOL_SEARCH, ['query' => 'a', 'limit' => 0]],
            'limit 51' => [PublicationsTools::TOOL_SEARCH, ['query' => 'a', 'limit' => PublicationsTools::SEARCH_LIMIT_MAX + 1]],
            'un argumento de más' => [PublicationsTools::TOOL_SEARCH, ['query' => 'a', 'zz' => 1]],
            'id que no es entero' => [PublicationsTools::TOOL_GET, ['id' => 'abc']],
            'id 0' => [PublicationsTools::TOOL_GET, ['id' => 0]],
            'sin id' => [PublicationsTools::TOOL_GET, []],
        ];
        foreach ($malos as $caso => [$nombre, $argumentos]) {
            $r = $llamar($root, $nombre, $argumentos);
            $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && !array_key_exists('result', (array) $r), "4 {$caso}: -32602 y no responde datos", (string) json_encode($r));
        }
        $check(($llamar($root, PublicationsTools::TOOL_SEARCH, ['query' => str_repeat('a', PublicationsTools::QUERY_MAX_LENGTH)])['result']['isError'] ?? null) === false, '4.1 CANARIO: un query de 255 caracteres sí vale');

    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        set_config('current_user', $usuarioAntes);
        set_config('pcsphp_current_user_stored', $guardadoAntes);
        getLoggedFrameworkUser(true);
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
        foreach ($usuarios as $id) {
            $restos += (int) $database->query('SELECT COUNT(*) FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ' . (int) $id)->fetchColumn();
        }
        $check($restos === 0, 'z1 no queda ninguna fila de la prueba (sesiones incluidas)', "quedan {$restos}");
    }

    return $balance();

})->setDescription('ADR 0083 fase 1: publications_search y publications_get devuelven lo mismo que el listado del panel de cada usuario (root, encargado, administrador sin encargo, de la general, sin organización); sin el permiso del listado no existen; argumentos malos, -32602. Por HTTP y en memoria.')->setEffects([CliActions::EFFECT_DATABASE])->register();
