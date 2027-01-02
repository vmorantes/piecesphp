<?php

//Las pantallas de las claves de API (ADR 0097, E2b, P474): permisos, alcance, reautenticación, política y secreto.
//Crea zz-agente-jsk-* (usuarios, claves, sesiones, intentos, doble factor) y lo borra todo; la política queda como estaba.
//@areas nucleo
//@areas src/app/classes/PiecesPHP/Mcp/
//@areas src/app/classes/MySpace/
//@areas src/app/classes/PiecesPHP/Settings/
//@requires-module PiecesPHP\Mcp\McpRoutes

use EventsLog\Mappers\LogsMapper;
use MySpace\Controllers\MySpaceController;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\BaseToken;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Core\Mcp\ExternalServer;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Mcp\Controllers\McpApiKeysAdminController;
use PiecesPHP\Mcp\Controllers\McpApiKeysMineController;
use PiecesPHP\Mcp\Mappers\McpApiKeyMapper;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpApiKeysPolicy;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\Mcp\McpReauth;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Authentication\TOTPStandard;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\OTPSecretsUsersMapper;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserTypes;
use Publications\PublicationsMcp;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/api-keys-screens', function ($args) {

    echoTerminal("\e[33m[TEST:ApiKeysScreens] Las pantallas de las claves de API: permisos, alcance, reautenticación, política y secreto\e[39m");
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

    //`base_url` en el terminal es `http://localhost`: la base HTTP (la instalación servida) sale del entorno o de la matriz.
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $database = (new BaseModel())->getDatabase();
    $fijadaPorArchivo = ConfigOptions::isFixedByFile(McpApiKeysPolicy::CONFIG_NAME);
    if (!$check($base !== '' && $database instanceof \PDO && McpApiKeys::tableExists() && McpToolRegistry::get(PublicationsMcp::TOOL_SEARCH) !== null && !$fijadaPorArchivo, 'c0 hay base HTTP, conexión, la tabla de claves, publications_search y la política no la fija el archivo', $base . ($fijadaPorArchivo ? ' (fijada por archivo)' : ''))) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $ruta = function (string $nombre, array $parametros = []) use ($prefijoBase): string {
        $url = (string) get_route($nombre, $parametros, true);
        $path = '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $cabeceraToken = SessionToken::headerName();
    /**
     * @return array{status:int, body:string, json:mixed, headers:array<string,string>}
     */
    $pedir = function (string $metodo, string $path, ?string $jwt = null, array $datos = [], array $cookies = []) use ($base, $cabeceraToken): array {
        $cabeceras = ['X-Requested-With: XMLHttpRequest'];
        if ($jwt !== null) {
            $cabeceras[] = "{$cabeceraToken}: {$jwt}";
        }
        $recibidas = [];
        $handle = \Terminal\TestRun::curlInit();
        $opciones = [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $cabeceras,
            CURLOPT_HEADERFUNCTION => function (\CurlHandle $h, string $linea) use (&$recibidas): int {
                $partes = explode(':', $linea, 2);
                if (count($partes) === 2) {
                    $recibidas[strtolower(trim($partes[0]))] = trim($partes[1]);
                }
                return strlen($linea);
            },
        ];
        if ($cookies !== []) {
            $opciones[CURLOPT_COOKIE] = implode('; ', array_map(fn($n, $v) => "{$n}={$v}", array_keys($cookies), $cookies));
        }
        if ($metodo === 'POST') {
            $opciones[CURLOPT_POST] = true;
            $opciones[CURLOPT_POSTFIELDS] = http_build_query($datos);
        }
        \Terminal\TestRun::curlSetoptArray($handle, $opciones);
        $body = curl_exec($handle);
        $body = is_string($body) ? $body : '';
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'json' => json_decode($body, true), 'headers' => $recibidas];
    };
    //Un secreto devuelto no se imprime nunca, ni en el detalle de un fallo.
    $corto = fn(array $r): string => "HTTP {$r['status']} " . mb_substr((string) preg_replace('/pcmcp_[A-Za-z0-9_-]{16}_[0-9a-f]{64}/', 'pcmcp_…', $r['body']), 0, 200);

    $familia = 'zz-agente-jsk-';
    $sello = bin2hex(random_bytes(3));
    $prefijo = "{$familia}{$sello}";
    $tablaClaves = McpApiKeys::TABLE;
    $tablaOpciones = (new SettingsModel())->getModel()->getTable();
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $maxIntento = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LoginAttemptsModel::TABLE . '`')->fetchColumn();
    $usuarios = [];
    $usuarioAntes = [get_config('current_user'), get_config(ExternalServer::STORED_USER_CONFIG)];
    $politicaAntes = get_config(McpApiKeysPolicy::CONFIG_NAME);
    //La fila de la política tal cual: si no existía, tiene que seguir sin existir.
    $filasPolitica = function () use ($database, $tablaOpciones): array {
        $consulta = $database->prepare("SELECT id, name, value FROM `{$tablaOpciones}` WHERE name = ? ORDER BY id");
        $consulta->execute([McpApiKeysPolicy::CONFIG_NAME]);
        return $consulta->fetchAll(\PDO::FETCH_ASSOC);
    };
    $filasPoliticaAntes = $filasPolitica();
    //Sin fila guardada rige la de config.php: un proyecto que fija la suya no deja ver lo de fábrica (D1, E).
    $politicaDelProyecto = $filasPoliticaAntes === [] && !McpApiKeysPolicy::equalsFactory();
    $memoEstado = new \ReflectionProperty(McpApiKeys::class, 'tableStateMemo');
    $memoAntes = $memoEstado->getValue();
    $rolActual = new \ReflectionProperty(Roles::class, 'currentRole');
    $rolAntes = $rolActual->getValue();
    $mensajesPolitica = [];

    $crearUsuario = function (string $sufijo, int $tipo, ?string $clave = null) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Aleatoria y solo en memoria.
        $u->password = password_hash($clave ?? bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Prueba';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios[] = (int) $u->id;
        return (int) $u->id;
    };
    //Una clave sembrada sin pasar por issue(): el alcance no depende de qué herramientas pueda llevar cada tipo.
    $sembrarClave = function (int $duenio, string $sufijo) use ($database, $tablaClaves, $prefijo): int {
        $ahora = time();
        $database->prepare("INSERT INTO `{$tablaClaves}` (owner, label, selector, verifierHash, tools, createdAt, createdBy, expiresAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$duenio, "{$prefijo}-{$sufijo}", substr(bin2hex(random_bytes(8)), 0, 16), hash('sha256', bin2hex(random_bytes(32))), json_encode([PublicationsMcp::TOOL_SEARCH]), date('Y-m-d H:i:s', $ahora), $duenio, date('Y-m-d H:i:s', $ahora + 86400)]);
        return (int) $database->lastInsertId();
    };
    $filaClave = function (int $id) use ($database, $tablaClaves): array {
        $consulta = $database->prepare("SELECT id, owner, selector, verifierHash, revokedAt, revokedBy FROM `{$tablaClaves}` WHERE id = ?");
        $consulta->execute([$id]);
        $fila = $consulta->fetch(\PDO::FETCH_ASSOC);
        return is_array($fila) ? $fila : [];
    };
    $viva = fn(int $id): bool => ($fila = $filaClave($id)) !== [] && $fila['revokedAt'] === null;
    $contarMias = function () use ($database, $tablaClaves, $prefijo): int {
        $consulta = $database->prepare("SELECT COUNT(*) FROM `{$tablaClaves}` WHERE label LIKE ?");
        $consulta->execute(["{$prefijo}-%"]);
        return (int) $consulta->fetchColumn();
    };
    $idsTabla = function (array $r): array {
        $ids = [];
        foreach ((array) ($r['json']['data'] ?? []) as $fila) {
            if (is_array($fila) && preg_match('/#(\d+)<\/span>/', (string) ($fila[0] ?? ''), $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }
        return $ids;
    };
    $caduca = date('Y-m-d', strtotime('+30 days'));
    $crear = fn(string $jwt, string $sufijo, array $extra = [], array $cookies = []): array => $pedir('POST', $ruta('api-keys-mine-actions-add'), $jwt, $extra + ['label' => "{$prefijo}-{$sufijo}", 'tools' => [PublicationsMcp::TOOL_SEARCH], 'expiresAt' => $caduca], $cookies);
    $etiquetaExiste = function (string $sufijo) use ($database, $tablaClaves, $prefijo): bool {
        $consulta = $database->prepare("SELECT COUNT(*) FROM `{$tablaClaves}` WHERE label = ?");
        $consulta->execute(["{$prefijo}-{$sufijo}"]);
        return (int) $consulta->fetchColumn() > 0;
    };
    $guardarPolitica = function (mixed $valor): void {
        SettingsModel::setConfigValue(McpApiKeysPolicy::CONFIG_NAME, $valor, true);
    };
    $sinPolitica = function () use ($database, $tablaOpciones): void {
        $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE name = ?")->execute([McpApiKeysPolicy::CONFIG_NAME]);
        SettingsModel::forgetCache();
        set_config(McpApiKeysPolicy::CONFIG_NAME, null);
    };

    //Lo de fábrica, y que además cree el administrador general (de fábrica solo root, P530): los casos de crear usan los suyos.
    $conAdmin = function () use ($sinPolitica, $guardarPolitica): void {
        $sinPolitica();
        $concedibles = [];
        foreach (UserTypes::codes() as $codigo) {
            $concedibles[(string) $codigo] = McpApiKeysPolicy::effectiveFor($codigo)['tools'];
        }
        $guardarPolitica((object) ['creators' => [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], 'grantable' => (object) $concedibles]);
    };

    try {
        McpApiKeys::registerLogMessages();
        McpApiKeysPolicy::registerLogMessages();
        $mensajes = LogsMapper::messages();
        foreach ([McpApiKeysPolicy::LOG_SAVED, McpApiKeysPolicy::LOG_RESET] as $codigo) {
            if (is_string($mensajes[$codigo] ?? null)) {
                $mensajesPolitica[] = mb_substr($mensajes[$codigo], 0, 30);
            }
        }
        //Lo de fábrica en la base durante la prueba: la política de esta instalación no cuenta aquí.
        $sinPolitica();
        $clave = 'Zz-Clave-' . bin2hex(random_bytes(4)) . '-9a';
        $ids = [
            'root' => $crearUsuario('root', UsersModel::TYPE_USER_ROOT, $clave),
            'admin' => $crearUsuario('admin', UsersModel::TYPE_USER_ADMIN_GRAL, $clave),
            'admin2' => $crearUsuario('admin2', UsersModel::TYPE_USER_ADMIN_GRAL),
            'org' => $crearUsuario('org', UsersModel::TYPE_USER_ADMIN_ORG),
            'general' => $crearUsuario('general', UsersModel::TYPE_USER_GENERAL, $clave),
            'autor' => $crearUsuario('autor', UsersModel::TYPE_USER_COMUNICACIONES, $clave),
            'dosf' => $crearUsuario('dosf', UsersModel::TYPE_USER_ADMIN_GRAL, $clave),
        ];
        $jwt = [];
        foreach ($ids as $nombre => $id) {
            $jwt[$nombre] = UserSessions::issueToken($id);
        }

        //─── [P] Permisos por tipo y por política ──────────────────────────────────────────────────
        echoTerminal('[P] La pantalla, por tipo; crear, por la política y nunca suplantando');
        $lista = $ruta('api-keys-admin-list');
        $porTipo = [];
        foreach (['root', 'admin', 'org', 'general', 'autor'] as $nombre) {
            $porTipo[$nombre] = $pedir('GET', $lista, $jwt[$nombre])['status'];
        }
        $check($porTipo['root'] === 200 && $porTipo['admin'] === 200, 'P1 CANARIO: api-keys-admin-list da 200 a root y al administrador general', (string) json_encode($porTipo));
        $check($porTipo['org'] !== 200 && $porTipo['general'] !== 200 && $porTipo['autor'] !== 200, 'P2 DISCRIMINANTE: api-keys-admin-list no da 200 al administrador de organización, al general ni a comunicaciones', (string) json_encode($porTipo));

        //Sin fila rige lo de fábrica o, en un clon, lo que fije su config.php: la servida lo lee igual. Con una fila al
        //empezar, lo del archivo quedó pisado y no se puede saber: se supone lo de fábrica (si no lo es, P3 cae en rojo).
        set_config(McpApiKeysPolicy::CONFIG_NAME, $filasPoliticaAntes === [] ? $politicaAntes : null);
        $rige = McpApiKeysPolicy::current();
        set_config(McpApiKeysPolicy::CONFIG_NAME, null);
        $origenRige = $rige['factory'] ? 'de fábrica' : 'la de config.php';
        $tipoDe = ['autor' => UsersModel::TYPE_USER_COMUNICACIONES, 'org' => UsersModel::TYPE_USER_ADMIN_ORG, 'general' => UsersModel::TYPE_USER_GENERAL];
        $noCreador = null;
        foreach ($tipoDe as $nombre => $tipo) {
            if (!in_array($tipo, $rige['creators'], true)) {
                $noCreador = $nombre;
                break;
            }
        }
        if ($noCreador === null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m P3: la política que rige ({$origenRige}) deja crear a comunicaciones, al administrador de organización y al general: no queda un tipo fuera de los creadores.");
        } else {
            $r = $crear($jwt[$noCreador], "p-{$noCreador}", ['password' => $clave]);
            $check($r['status'] !== 200 && !$etiquetaExiste("p-{$noCreador}"), "P3 DISCRIMINANTE: con la política que rige ({$origenRige}), {$noCreador} (tipo {$tipoDe[$noCreador]}, fuera de los creadores) no crea clave, aun con su contraseña buena", $corto($r));
        }
        if (in_array(UsersModel::TYPE_USER_ADMIN_GRAL, $rige['creators'], true)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m P4a: la política que rige ({$origenRige}) deja crear al administrador general.");
        } else {
            $r = $crear($jwt['admin'], 'p-admin-fabrica', ['password' => $clave]);
            $pagina = $pedir('GET', $ruta(MySpaceController::securityRouteName()), $jwt['admin'])['body'];
            $check($r['status'] === 403 && !$etiquetaExiste('p-admin-fabrica'), "P4a DISCRIMINANTE: con la política que rige ({$origenRige}), el administrador general no crea claves", $corto($r));
            $check(str_contains($pagina, 'data-api-keys-mine') && str_contains($pagina, 'data-api-keys-cannot-create') && !str_contains($pagina, 'data-api-keys-add') && str_contains($pagina, escape_html(__(McpLang::LANG_GROUP, 'Qué tipos pueden lo decide quien administra la política de claves de la plataforma.'))), 'P4b ve sus claves sin el formulario, con quién lo decide');
            $paginaGeneral = $pedir('GET', $ruta(MySpaceController::securityRouteName()), $jwt['general'])['body'];
            $check(in_array(UsersModel::TYPE_USER_GENERAL, $rige['creators'], true) || !str_contains($paginaGeneral, 'data-api-keys-mine'), 'P4d un tipo que ni crea ni administra, sin claves, sigue sin ver la pestaña');
        }
        $conAdmin();
        $r = $crear($jwt['admin'], 'p-admin', ['password' => $clave]);
        $check($r['status'] === 200 && ($r['json']['success'] ?? null) === true && $etiquetaExiste('p-admin'), 'P4 CANARIO: con una política que lo permite, el administrador general crea su clave con su contraseña', $corto($r));
        $secretoAdmin = (string) ($r['json']['values']['key'] ?? '');
        $sinPolitica();
        $listar = function (string $secreto) use ($base, $ruta): array {
            $h = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($h, [
                CURLOPT_URL => $base . '/' . ltrim($ruta('mcp-external-server'), '/'),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json, text/event-stream', "Authorization: Bearer {$secreto}"],
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []]),
            ]);
            $cuerpo = json_decode((string) curl_exec($h), true);
            return [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), array_column((array) ($cuerpo['result']['tools'] ?? []), 'name')];
        };
        [$codigoViva, $herramientasViva] = $listar($secretoAdmin);
        $check(!$politicaDelProyecto && !McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ADMIN_GRAL) ? $codigoViva === 200 && $herramientasViva === [PublicationsMcp::TOOL_SEARCH] : $codigoViva === 200, 'P4c DISCRIMINANTE: de vuelta a lo de fábrica, la clave viva del administrador general sigue entrando por HTTP con su herramienta', $codigoViva . ' ' . json_encode($herramientasViva));

        //Una política guardada que deja crear solo a root.
        $guardarPolitica((object) ['creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => (object) [(string) UsersModel::TYPE_USER_ROOT => [PublicationsMcp::TOOL_SEARCH]]]);
        $r = $crear($jwt['admin'], 'p-admin-sin', ['password' => $clave]);
        $rRoot = $crear($jwt['root'], 'p-root-con', ['password' => $clave]);
        $check($r['status'] !== 200 && !$etiquetaExiste('p-admin-sin'), 'P5 DISCRIMINANTE: con una política guardada que lo quita, el administrador general ya no crea', $corto($r));
        $check($rRoot['status'] === 200 && $etiquetaExiste('p-root-con'), 'P6 CANARIO: con esa política, root sí crea', $corto($rRoot));
        $conAdmin();

        //Root suplantando al administrador: la petición es del administrador, que con esta política sí crea.
        $datosRoot = BaseToken::getData($jwt['root']);
        $sidRoot = $datosRoot instanceof \stdClass && is_string($datosRoot->sid ?? null) ? $datosRoot->sid : '';
        $cookieSuplantar = [CONNECT_AS_ANOTHER_USER_ID_COOKIE_NAME => rawurlencode(Impersonation::cookieValue($sidRoot, $ids['root'], $ids['admin']))];
        $r = $crear($jwt['root'], 'p-suplantando', ['password' => $clave], $cookieSuplantar);
        $paginaSuplantada = $pedir('GET', $ruta(MySpaceController::securityRouteName()), $jwt['root'], [], $cookieSuplantar);
        $check($sidRoot !== '' && $r['status'] !== 200 && !$etiquetaExiste('p-suplantando'), 'P7 DISCRIMINANTE: suplantando al administrador (que sí crea), crear se rechaza', $corto($r));
        $check($paginaSuplantada['status'] === 200 && str_contains($paginaSuplantada['body'], 'impersonation-band') && !str_contains($paginaSuplantada['body'], 'data-api-keys-mine'), 'P8 suplantando, Mi espacio › Seguridad no enseña las claves (la suplantación sí está puesta)', "HTTP {$paginaSuplantada['status']}");

        //─── [A] El alcance del administrador (P474) ───────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[A] El administrador alcanza las suyas y las de rango menor; root, todas');
        $k = [
            'root' => $sembrarClave($ids['root'], 'a-root'),
            'admin2' => $sembrarClave($ids['admin2'], 'a-admin2'),
            'org' => $sembrarClave($ids['org'], 'a-org'),
            'general' => $sembrarClave($ids['general'], 'a-general'),
            'propia' => $sembrarClave($ids['admin'], 'a-propia'),
            'propia2' => $sembrarClave($ids['admin'], 'a-propia2'),
        ];
        $inexistente = (int) $database->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM `{$tablaClaves}`")->fetchColumn();
        $tabla = $ruta('api-keys-admin-datatables') . '?draw=1&start=0&length=10000';
        $deAdmin = $idsTabla($pedir('GET', $tabla, $jwt['admin']));
        $deRoot = $idsTabla($pedir('GET', $tabla, $jwt['root']));
        $check(count(array_intersect([$k['propia'], $k['org'], $k['general']], $deAdmin)) === 3, 'A1 CANARIO: el administrador ve en la tabla las suyas y las de organización y general', (string) json_encode(array_values(array_intersect($k, $deAdmin))));
        $check(!in_array($k['root'], $deAdmin, true) && !in_array($k['admin2'], $deAdmin, true), 'A2 DISCRIMINANTE: el administrador NO ve la de root ni la de otro administrador general', (string) json_encode(array_values(array_intersect($k, $deAdmin))));
        $check(count(array_intersect(array_values($k), $deRoot)) === count($k), 'A3 root ve todas', (string) json_encode(array_values(array_intersect($k, $deRoot))));
        //La frase de la pantalla dice lo mismo que enseña la tabla (A1 a A3).
        $frases = [escape_html(__(McpLang::LANG_GROUP, 'Ves las claves de todos los usuarios.')), escape_html(__(McpLang::LANG_GROUP, 'Ves tus claves y las de los usuarios de rango inferior al tuyo.'))];
        $dice = fn(string $quien): array => array_map(fn(string $frase): bool => str_contains($pedir('GET', $ruta('api-keys-admin-list'), $jwt[$quien])['body'], $frase), $frases);
        [$diceRoot, $diceAdmin] = [$dice('root'), $dice('admin')];
        $check($diceRoot === [true, false] && $diceAdmin === [false, true], 'A3b DISCRIMINANTE: a root se le dice que ve las de todos; al administrador, las suyas y las de rango inferior', (string) json_encode([$diceRoot, $diceAdmin]));
        $check(lang(McpLang::LANG_GROUP, 'Ves las claves de todos los usuarios.', 'en') === 'You see the keys of all users.', 'A3c la frase de root, también en inglés');

        $actividad = fn(string $quien, int $id): array => $pedir('GET', $ruta('api-keys-admin-ajax-activity', ['id' => $id]), $jwt[$quien]);
        $aRoot = $actividad('admin', $k['root']);
        $aAdmin2 = $actividad('admin', $k['admin2']);
        $aNada = $actividad('admin', $inexistente);
        $aOrg = $actividad('admin', $k['org']);
        $check($aOrg['status'] === 200 && ($aOrg['json']['success'] ?? null) === true, 'A4 CANARIO: el administrador ve la actividad de la de organización', $corto($aOrg));
        $check($aRoot['status'] === 404 && $aAdmin2['status'] === 404 && $aNada['status'] === 404 && $aRoot['body'] === $aNada['body'] && $aAdmin2['body'] === $aNada['body'], 'A5 DISCRIMINANTE: la actividad de la de root y la de otro administrador da 404, igual que una que no existe', $corto($aRoot) . ' · ' . $corto($aAdmin2));

        $revocar = fn(string $quien, int $id): array => $pedir('POST', $ruta('api-keys-admin-actions-revoke', ['id' => $id]), $jwt[$quien]);
        $rRoot = $revocar('admin', $k['root']);
        $rAdmin2 = $revocar('admin', $k['admin2']);
        $rNada = $revocar('admin', $inexistente);
        $check($rRoot['status'] === 404 && $rAdmin2['status'] === 404 && $rNada['status'] === 404 && $rRoot['body'] === $rNada['body'] && $viva($k['root']) && $viva($k['admin2']), 'A6 DISCRIMINANTE: el administrador no revoca la de root ni la de otro administrador (404 como una inexistente) y siguen vivas', $corto($rRoot) . ' · ' . $corto($rAdmin2));
        $rGeneral = $revocar('admin', $k['general']);
        $rPropia = $revocar('admin', $k['propia']);
        $check($rGeneral['status'] === 200 && !$viva($k['general']) && (int) ($filaClave($k['general'])['revokedBy'] ?? 0) === $ids['admin'], 'A7 CANARIO: el administrador revoca la de un general, a su nombre', $corto($rGeneral));
        $check($rPropia['status'] === 200 && !$viva($k['propia']), 'A8 el administrador revoca una suya desde la administración', $corto($rPropia));
        $rAdmin2Root = $revocar('root', $k['admin2']);
        $check($rAdmin2Root['status'] === 200 && !$viva($k['admin2']), 'A9 root revoca la de un administrador general', $corto($rAdmin2Root));

        //─── [R] La reautenticación ───────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[R] Crear pide la contraseña; con el doble factor activo, el código');
        $antes = $contarMias();
        $r = $crear($jwt['admin'], 'r-mala', ['password' => $clave . 'x']);
        $check($r['status'] === 400 && ($r['json']['success'] ?? null) === false && $contarMias() === $antes && !$etiquetaExiste('r-mala'), 'R1 DISCRIMINANTE: con la contraseña mala, rechazado y sin clave nueva', $corto($r));
        $r = $crear($jwt['admin'], 'r-vacia', ['password' => '']);
        $check($r['status'] === 400 && !$etiquetaExiste('r-vacia'), 'R2 sin contraseña, rechazado', $corto($r));
        $creada = $crear($jwt['admin'], 'r-buena', ['password' => $clave]);
        $secreto = (string) ($creada['json']['values']['key'] ?? '');
        $idCreada = (int) ($creada['json']['values']['id'] ?? 0);
        $verificada = McpApiKeys::verify($secreto);
        $check($creada['status'] === 200 && $etiquetaExiste('r-buena') && ($verificada['id'] ?? null) === $idCreada && ($verificada['owner'] ?? null) === $ids['admin'], 'R3 CANARIO: con la buena, la clave se crea, es suya y el secreto devuelto la abre', $corto($creada));
        $check(str_contains(strtolower($creada['headers']['cache-control'] ?? ''), 'no-store'), 'R4 la respuesta con el secreto lleva Cache-Control: no-store', (string) ($creada['headers']['cache-control'] ?? 'sin cabecera'));

        $codigoSeguridad = (string) random_int(10000000, 99999999);
        OTPSecretsUsersMapper::toggle2FA($ids['dosf'], true, $codigoSeguridad);
        OTPSecretsUsersMapper::confirm2FA($ids['dosf']);
        $paqueteDosf = new UserDataPackage($ids['dosf']);
        $totp = $paqueteDosf->TOTPData !== null ? (string) (new TOTPStandard($paqueteDosf->TOTPData->plainSecret()))->generateTOTP() : '';
        $r2fConClave = $crear($jwt['dosf'], 'r-2f-clave', ['password' => $clave]);
        $r2fMalo = $crear($jwt['dosf'], 'r-2f-malo', ['password' => $clave, 'totp' => 'zz-no-vale']);
        $check($totp !== '' && $r2fConClave['status'] === 400 && $r2fMalo['status'] === 400 && !$etiquetaExiste('r-2f-clave') && !$etiquetaExiste('r-2f-malo'), 'R5 DISCRIMINANTE: con doble factor, la contraseña buena sola no basta, y un código malo se rechaza', $corto($r2fConClave) . ' · ' . $corto($r2fMalo));
        $r2fBueno = $crear($jwt['dosf'], 'r-2f-bueno', ['totp' => $totp]);
        $r2fSeguridad = $crear($jwt['dosf'], 'r-2f-seguridad', ['totp' => $codigoSeguridad]);
        $check($r2fBueno['status'] === 200 && $etiquetaExiste('r-2f-bueno'), 'R6 CANARIO: con doble factor, el código de la aplicación crea la clave', $corto($r2fBueno));
        $check($r2fSeguridad['status'] === 200 && $etiquetaExiste('r-2f-seguridad'), 'R7 con doble factor, el código de seguridad también vale', $corto($r2fSeguridad));
        $consultaIntentos = $database->prepare('SELECT COUNT(*) FROM `' . LoginAttemptsModel::TABLE . '` WHERE id > ? AND userID IN (?, ?) AND extraData LIKE ?');
        $consultaIntentos->execute([$maxIntento, $ids['admin'], $ids['dosf'], '%api-key-reauth%']);
        $check((int) $consultaIntentos->fetchColumn() === 2, 'R8 los dos fallos (contraseña mala, código malo) se anotan en su vía; los campos vacíos, no', 'intentos anotados en la vía');

        //─── [M] Revocar una ajena por «mías» ─────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[M] «Mías» solo revoca las propias');
        $rAjena = $pedir('POST', $ruta('api-keys-mine-actions-revoke', ['id' => $k['org']]), $jwt['admin']);
        $check($rAjena['status'] === 404 && $viva($k['org']), 'M1 DISCRIMINANTE: el administrador revoca por «mías» la de organización (que sí alcanza en administración): 404 y sigue viva', $corto($rAjena));
        $rMia = $pedir('POST', $ruta('api-keys-mine-actions-revoke', ['id' => $k['propia2']]), $jwt['admin']);
        $check($rMia['status'] === 200 && !$viva($k['propia2']), 'M2 CANARIO: por «mías», la suya sí se revoca', $corto($rMia));

        //─── [S] El secreto no vuelve a salir ──────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[S] Tras crear, ninguna lista enseña el verificador ni su resumen');
        $verificador = preg_match(McpApiKeys::KEY_PATTERN, $secreto, $partes) === 1 ? $partes[2] : '';
        $resumen = (string) ($filaClave($idCreada)['verifierHash'] ?? '');
        $respuestasLista = [
            'tabla de root' => $pedir('GET', $tabla, $jwt['root']),
            'tabla del administrador' => $pedir('GET', $tabla, $jwt['admin']),
            'Mi espacio › Seguridad' => $pedir('GET', $ruta(MySpaceController::securityRouteName()), $jwt['admin']),
            'actividad' => $actividad('admin', $idCreada),
        ];
        $selector = (string) ($filaClave($idCreada)['selector'] ?? '');
        $fugas = [];
        foreach ($respuestasLista as $nombre => $respuesta) {
            if ($respuesta['status'] !== 200 || $verificador === '' || $resumen === '' || str_contains($respuesta['body'], $verificador) || str_contains($respuesta['body'], $resumen)) {
                $fugas[] = "{$nombre} (HTTP {$respuesta['status']})";
            }
        }
        $check($resumen === hash('sha256', $verificador) && str_contains($respuestasLista['Mi espacio › Seguridad']['body'], McpApiKeys::PREFIX . $selector) && in_array($idCreada, $idsTabla($respuestasLista['tabla de root']), true), 'S1 CANARIO: la clave creada sale en Mi espacio (pcmcp_<selector>) y en la tabla de root', $selector);
        $check($fugas === [], 'S2 DISCRIMINANTE: ni la tabla (root y administrador), ni Mi espacio › Seguridad, ni la actividad contienen el verificador ni su resumen', implode(', ', $fugas));

        //─── [D] El cálculo previo no escribe ──────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[D] dryRun calcula, no guarda');
        $politicaRuta = $ruta('api-keys-admin-actions-policy');
        $tipos = UserTypes::codes();
        $matrizSinAdmin = ['dryRun' => 'yes', 'types' => array_map('strval', $tipos), 'creators' => [(string) UsersModel::TYPE_USER_ROOT, (string) UsersModel::TYPE_USER_ADMIN_GRAL], 'grantable' => [(string) UsersModel::TYPE_USER_ROOT => [PublicationsMcp::TOOL_SEARCH], (string) UsersModel::TYPE_USER_ADMIN_ORG => [PublicationsMcp::TOOL_SEARCH]]];
        $filasAntesDry = $filasPolitica();
        $dryRoot = $pedir('POST', $politicaRuta, $jwt['root'], $matrizSinAdmin);
        //La ruta es solo de root (P530). La regla de las filas (D1) sigue para el tipo que añada un proyecto a POLICY_ALLOWED: el
        //mismo método, llamado como lo llamaría esa ruta.
        $rutaAdmin = $pedir('POST', $politicaRuta, $jwt['admin'], ['dryRun' => 'no'] + $matrizSinAdmin);
        $rutaReset = $pedir('POST', $ruta('api-keys-admin-actions-policy-reset'), $jwt['admin']);
        $comoAnadido = function (array $cuerpo) use ($ids): array {
            $antes = [get_config('current_user'), get_config(ExternalServer::STORED_USER_CONFIG)];
            set_config('current_user', (object) ['id' => $ids['admin']]);
            set_config(ExternalServer::STORED_USER_CONFIG, null);
            try {
                $peticion = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-api-keys-policy'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                    ->withParsedBody($cuerpo)->withAttribute('route', null);
                $respuesta = (new McpApiKeysAdminController())->savePolicy($peticion, new ResponseRoute());
                SettingsModel::forgetCache();
                return ['status' => $respuesta->getStatusCode(), 'json' => json_decode((string) $respuesta->getBody(), true), 'body' => (string) $respuesta->getBody(), 'headers' => []];
            } finally {
                set_config('current_user', $antes[0]);
                set_config(ExternalServer::STORED_USER_CONFIG, $antes[1]);
            }
        };
        $dryAdmin = $comoAnadido($matrizSinAdmin);
        $filasTrasDry = $filasPolitica();
        $nombradas = fn(array $r): array => array_map('intval', array_column((array) ($r['json']['losing'] ?? []), 'id'));
        $check($rutaAdmin['status'] === 403 && $rutaReset['status'] === 403 && $filasTrasDry === $filasAntesDry, 'D0 DISCRIMINANTE: el administrador general no guarda ni restablece la política por sus rutas (403), y no cambia nada', $corto($rutaAdmin) . ' · ' . $corto($rutaReset));
        $check(count($filasAntesDry) === 1 && $filasTrasDry === $filasAntesDry, 'D1 DISCRIMINANTE: el dryRun no escribe la opción (la misma fila antes y después)', (string) json_encode($filasTrasDry));
        $check($dryRoot['status'] === 200 && ($dryRoot['json']['dryRun'] ?? null) === true && in_array($idCreada, $nombradas($dryRoot), true) && in_array($k['org'], $nombradas($dryRoot), true) === false, 'D2 CANARIO: lista la clave viva del administrador que perdería publications_search (y no la de organización, que no la pierde)', $corto($dryRoot));
        //Con D1, el administrador no cambia su fila ni las superiores: en su ensayo ni sus claves ni las de root pierden nada.
        $check($dryAdmin['status'] === 200 && !in_array($idCreada, $nombradas($dryAdmin), true) && !in_array($k['root'], $nombradas($dryAdmin), true) && (int) ($dryAdmin['json']['others'] ?? -1) === 0, 'D3 el ensayo del administrador no nombra sus claves ni cuenta las de root: esas filas no las cambia (D1)', $corto($dryAdmin));
        $sinOrg = $matrizSinAdmin;
        $sinOrg['grantable'][(string) UsersModel::TYPE_USER_ADMIN_ORG] = [];
        $dryAdminOrg = $comoAnadido($sinOrg);
        //Solo pierde lo que hoy tiene: si la política que rige ya no le concede publications_search, no hay qué nombrar.
        if (!McpApiKeysPolicy::allowsToolIn($rige, UsersModel::TYPE_USER_ADMIN_ORG, PublicationsMcp::TOOL_SEARCH)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m D3b: la política que rige ({$origenRige}) no concede publications_search al administrador de organización, así que su clave no tiene nada que perder.");
        } else {
            $check($dryAdminOrg['status'] === 200 && in_array($k['org'], $nombradas($dryAdminOrg), true) && $filasPolitica() === $filasAntesDry, 'D3b y sí nombra la clave de un tipo inferior (administrador de organización) que perdería sus herramientas, sin escribir', $corto($dryAdminOrg));
        }

        //─── [G] save() conserva lo desconocido; resetToFactory() deja la ausencia ────────────────
        echoTerminal('');
        echoTerminal('[G] save() conserva lo que el formulario no enseña; resetToFactory() borra la fila');
        //Como lo dejaría un clon con otro módulo y otro tipo de usuario: una herramienta y un tipo que aquí no existen.
        $tipoAjeno = max([0, ...$tipos]) + 777;
        $guardarPolitica((object) ['creators' => [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], 'grantable' => (object) [
            (string) UsersModel::TYPE_USER_ADMIN_GRAL => [PublicationsMcp::TOOL_SEARCH, 'zz_otro_modulo_tool'],
            (string) $tipoAjeno => ['zz_tool_ajena'],
        ]]);
        McpApiKeysPolicy::save([UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], [(string) UsersModel::TYPE_USER_ADMIN_GRAL => []]);
        $guardada = json_decode((string) ($filasPolitica()[0]['value'] ?? ''), true);
        $grantableGuardado = is_array($guardada['grantable'] ?? null) ? $guardada['grantable'] : [];
        $check(($grantableGuardado[(string) UsersModel::TYPE_USER_ADMIN_GRAL] ?? null) === ['zz_otro_modulo_tool'], 'G1 DISCRIMINANTE: save() quita lo que el formulario desmarcó y conserva la herramienta que hoy no existe', (string) json_encode($grantableGuardado));
        $check(($grantableGuardado[(string) $tipoAjeno] ?? null) === ['zz_tool_ajena'], 'G2 DISCRIMINANTE: save() conserva el tipo de usuario que hoy no existe', (string) json_encode($grantableGuardado));
        $existiaAntesDeReset = SettingsModel::optionExists(McpApiKeysPolicy::CONFIG_NAME);
        $reset = McpApiKeysPolicy::resetToFactory();
        $check($existiaAntesDeReset && $reset === true && !SettingsModel::optionExists(McpApiKeysPolicy::CONFIG_NAME) && $filasPolitica() === [] && McpApiKeysPolicy::current()['factory'] === true, 'G3 DISCRIMINANTE: resetToFactory() deja la AUSENCIA de la fila (había fila antes) y rige lo de fábrica', var_export($reset, true));

        //─── [R9] Una ráfaga en paralelo no salta el tope de la reautenticación ─────────────────────
        echoTerminal('');
        echoTerminal('[R9] 16 intentos a la vez con la contraseña mala: como mucho ' . McpReauth::MAX_FAILURES_PER_IP_PER_HOUR . ' llegan a comparar');
        $conAdmin();
        $multi = curl_multi_init();
        $rafaga = [];
        for ($i = 0; $i < 16; $i++) {
            $h = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($h, [
                CURLOPT_URL => $base . '/' . ltrim($ruta('api-keys-mine-actions-add'), '/'),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', "{$cabeceraToken}: {$jwt['admin']}"],
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query(['label' => "{$prefijo}-r9-{$i}", 'tools' => [PublicationsMcp::TOOL_SEARCH], 'expiresAt' => $caduca, 'password' => $clave . 'x']),
            ]);
            curl_multi_add_handle($multi, $h);
            $rafaga[] = $h;
        }
        do {
            $estado = curl_multi_exec($multi, $activas);
            if ($activas > 0) {
                //RETORNO-IGNORADO: solo espera actividad; el bucle vuelve a preguntar.
                curl_multi_select($multi, 1.0);
            }
        } while ($activas > 0 && $estado === CURLM_OK);
        $mensajeMala = __(McpLang::LANG_GROUP, 'La contraseña no es correcta.');
        $compararon = 0;
        foreach ($rafaga as $h) {
            $json = json_decode((string) curl_multi_getcontent($h), true);
            $compararon += is_array($json) && ($json['message'] ?? null) === $mensajeMala ? 1 : 0;
            curl_multi_remove_handle($multi, $h);
        }
        curl_multi_close($multi);
        $trasRafaga = $crear($jwt['admin'], 'r9-buena', ['password' => $clave]);
        $borrarReautenticacion = $database->prepare('DELETE FROM `' . LoginAttemptsModel::TABLE . '` WHERE id > ? AND extraData LIKE ?');
        $borrarReautenticacion->execute([$maxIntento, '%' . OTPRateLimiter::VIA_API_KEY_REAUTH . '%']);
        $check($compararon <= McpReauth::MAX_FAILURES_PER_IP_PER_HOUR && $compararon > 0, 'R9 DISCRIMINANTE: de 16 intentos simultáneos con la contraseña mala, como mucho ' . McpReauth::MAX_FAILURES_PER_IP_PER_HOUR . ' llegan a comparar (el fallo se anota antes de comparar)', "compararon {$compararon}");
        $check($trasRafaga['status'] === 400 && !$etiquetaExiste('r9-buena'), 'R9b con el tope lleno, ni la contraseña buena crea la clave', $corto($trasRafaga));
        $sinPolitica();

        //─── [D1] Quien no es root no cambia su fila ni las superiores, ni repone ───────────────────
        echoTerminal('');
        echoTerminal('[D1] Un tipo añadido por el proyecto no cambia la fila de root ni la suya; la política la guarda quien diga la ruta y la restablece solo root');
        if ($politicaDelProyecto) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m D1: esta instalación fija su política de claves en config.php, distinta de la de fábrica, y estos casos miden lo de fábrica");
        } else {
            $sinPolitica();
            $codigos = UserTypes::codes();
            $enviarPolitica = function (string $quien, array $creadores, array $concedibles) use ($pedir, $ruta, $jwt, $codigos, $comoAnadido): array {
                $cuerpo = ['types' => array_map('strval', $codigos), 'creators' => array_map('strval', $creadores), 'grantable' => $concedibles];
                return $quien === 'admin' ? $comoAnadido($cuerpo) : $pedir('POST', $ruta('api-keys-admin-actions-policy'), $jwt[$quien], $cuerpo);
            };
            $guardadaD1 = function () use ($filasPolitica): array {
                $valor = json_decode((string) ($filasPolitica()[0]['value'] ?? ''), true);
                return is_array($valor) ? $valor : [];
            };
            $ordenada = function (mixed $lista): array {
                $lista = is_array($lista) ? array_values($lista) : [];
                sort($lista);
                return $lista;
            };
            $deFabrica = McpApiKeysPolicy::current();
            $fabricaRoot = $ordenada(McpApiKeysPolicy::effectiveFor(UsersModel::TYPE_USER_ROOT, $deFabrica)['tools']);
            $fabricaAdmin = $ordenada(McpApiKeysPolicy::effectiveFor(UsersModel::TYPE_USER_ADMIN_GRAL, $deFabrica)['tools']);
            $rAdmin = $enviarPolitica('admin', [UsersModel::TYPE_USER_COMUNICACIONES], [
                UsersModel::TYPE_USER_ROOT => [],
                UsersModel::TYPE_USER_ADMIN_GRAL => [],
                UsersModel::TYPE_USER_COMUNICACIONES => [PublicationsMcp::TOOL_SEARCH],
            ]);
            $trasAdmin = $guardadaD1();
            $creadoresAdmin = array_map('intval', (array) ($trasAdmin['creators'] ?? []));
            $concedidasAdmin = (array) ($trasAdmin['grantable'] ?? []);
            $check($rAdmin['status'] === 200 && in_array(UsersModel::TYPE_USER_ROOT, $creadoresAdmin, true) && !in_array(UsersModel::TYPE_USER_ADMIN_GRAL, $creadoresAdmin, true) && $fabricaRoot !== [] && $ordenada($concedidasAdmin[(string) UsersModel::TYPE_USER_ROOT] ?? null) === $fabricaRoot && $ordenada($concedidasAdmin[(string) UsersModel::TYPE_USER_ADMIN_GRAL] ?? null) === $fabricaAdmin, 'D1a DISCRIMINANTE: el administrador general manda vacías la fila de root y la suya, y quedan como estaban (de fábrica: crea solo root y cada uno lleva sus herramientas)', $corto($rAdmin) . ' · ' . json_encode($trasAdmin));
            $check(in_array(UsersModel::TYPE_USER_COMUNICACIONES, $creadoresAdmin, true) && ($concedidasAdmin[(string) UsersModel::TYPE_USER_COMUNICACIONES] ?? null) === [PublicationsMcp::TOOL_SEARCH], 'D1b CANARIO: la fila de un tipo de rango inferior (comunicaciones) sí cambia', (string) json_encode($trasAdmin));
            $antesDelReset = $filasPolitica();
            $rReset = $pedir('POST', $ruta('api-keys-admin-actions-policy-reset'), $jwt['admin']);
            $check($rReset['status'] === 403 && $filasPolitica() === $antesDelReset, 'D1c DISCRIMINANTE: el administrador general no puede volver a lo de fábrica (403) y la política sigue igual', $corto($rReset));
            $paginaAdmin = $pedir('GET', $lista, $jwt['admin'])['body'];
            $paginaRoot = $pedir('GET', $lista, $jwt['root'])['body'];
            $soloLectura = 'data-api-keys-policy-read-only';
            $formularioAdmin = (string) preg_replace('/^.*data-api-keys-policy-form/s', '', $paginaAdmin);
            $formularioAdmin = (string) preg_replace('/<\/form>.*$/s', '', $formularioAdmin);
            $check(substr_count($formularioAdmin, 'type="checkbox"') > 3 && str_contains($paginaAdmin, $soloLectura) && str_contains($paginaAdmin, 'data-tab="policy"') && !str_contains($paginaAdmin, 'data-api-keys-policy-reset') && !str_contains($formularioAdmin, 'type="submit"') && preg_match('/<input type="(checkbox|number)"(?![^>]*disabled)/', $formularioAdmin) === 0
                && !str_contains($paginaRoot, $soloLectura) && str_contains($paginaRoot, 'data-api-keys-policy-reset') && str_contains($paginaRoot, 'type="submit"'), 'D1d la pestaña de la política: de solo lectura, sin botones y diciendo quién lo decide para el administrador general; root, todo editable y con «Volver a lo de fábrica»');
            $accion = 'permite crear claves a';
            //Una política en la que nadie que crea puede llevar una herramienta: así el aviso sale seguro.
            $guardarPolitica((object) ['creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => (object) [(string) UsersModel::TYPE_USER_ROOT => [PublicationsMcp::TOOL_SEARCH]]]);
            $paginaAdmin = $pedir('GET', $lista, $jwt['admin'])['body'];
            $paginaRoot = $pedir('GET', $lista, $jwt['root'])['body'];
            $check(str_contains($paginaRoot, 'data-api-keys-uncovered') && str_contains($paginaRoot, $accion) && str_contains($paginaAdmin, 'data-api-keys-uncovered') && !str_contains($paginaAdmin, $accion), 'D1h el aviso de lo que nadie puede usar solo propone el arreglo a quien puede hacerlo');
            //La vista de un tipo añadido por el proyecto: el formulario se edita, y su fila y las superiores no, con su nota.
            $nota = __(McpLang::LANG_GROUP, 'Solo root cambia esta fila.');
            $matrizAnadido = (new \ReflectionMethod(McpApiKeysAdminController::class, 'policyMatrix'))->invoke(null, new UserDataPackage($ids['admin']));
            $pintar = function (array $datos): string {
                extract($datos);
                ob_start();
                try {
                    include basepath('app/classes/PiecesPHP/Mcp/Views/api-keys/admin.php');
                } finally {
                    $html = (string) ob_get_clean();
                }
                return $html;
            };
            $vistaAnadido = $pintar(['langGroup' => McpLang::LANG_GROUP, 'title' => 'zz', 'description' => 'zz', 'helpController' => new \PiecesPHP\AdminPanel\Controllers\HelperController(), 'hasTable' => false, 'seesAll' => false, 'updateFile' => 'zz', 'processTableLink' => '', 'policyURL' => '/zz-guardar', 'policyResetURL' => '/zz-restablecer', 'policy' => $matrizAnadido, 'readOnly' => false, 'uncovered' => [], 'uploadLimits' => ['maxUploadMegabytes' => 1, 'ticketTtlMinutes' => 5, 'ceilingMegabytes' => 2, 'minMegabytes' => 1, 'minMinutes' => 5, 'maxMinutes' => 10]]);
            $filaDe = fn(int $tipo): string => preg_match('/<input type="checkbox" id="api-keys-creator-' . $tipo . '"[^>]*>/', $vistaAnadido, $m) === 1 ? $m[0] : '';
            $check(substr_count($vistaAnadido, escape_html($nota)) === 2 && str_contains($filaDe(UsersModel::TYPE_USER_ROOT), 'disabled') && str_contains($filaDe(UsersModel::TYPE_USER_ADMIN_GRAL), 'disabled') && $filaDe(UsersModel::TYPE_USER_COMUNICACIONES) !== '' && !str_contains($filaDe(UsersModel::TYPE_USER_COMUNICACIONES), 'disabled') && str_contains($vistaAnadido, 'data-api-keys-policy-reset') && str_contains($vistaAnadido, 'type="submit"'), 'D1j a un tipo añadido se le pinta el formulario con sus dos acciones, y su fila y la de root, de solo lectura con su nota', $filaDe(UsersModel::TYPE_USER_ROOT));
            $bloqueadas = (new \ReflectionMethod(McpApiKeysAdminController::class, 'lockedTypes'))->invoke(null, new UserDataPackage($ids['admin']));
            $check(in_array(UsersModel::TYPE_USER_ROOT, $bloqueadas, true) && in_array(UsersModel::TYPE_USER_ADMIN_GRAL, $bloqueadas, true) && !in_array(UsersModel::TYPE_USER_COMUNICACIONES, $bloqueadas, true) && McpApiKeysAdminController::POLICY_ALLOWED === [UsersModel::TYPE_USER_ROOT], 'D1i de fábrica solo root en la constante; a un tipo añadido se le bloquean su fila y las superiores', (string) json_encode($bloqueadas));
            //Las rutas como quedarían en un proyecto que añade un tipo a POLICY_ALLOWED: el mismo archivo, con otra constante.
            $fuente = (string) file_get_contents((string) (new \ReflectionClass(McpApiKeysAdminController::class))->getFileName());
            $ampliada = (string) preg_replace(['/^<\?php/', '/^class McpApiKeysAdminController /m', '/(const POLICY_ALLOWED = \[UsersModel::TYPE_USER_ROOT)\]/'], ['', 'class ZzPolicyAllowedCopy ', '$1, UsersModel::TYPE_USER_ADMIN_GRAL]'], $fuente, -1, $cambios);
            eval($ampliada);
            $grupo = new class() extends \PiecesPHP\Core\RouteGroup {
                /** @var array<string,int[]> */
                public array $rolesByName = [];
                public function __construct()
                {
                }
                public function register($routes)
                {
                    foreach (is_array($routes) ? $routes : [$routes] as $route) {
                        $name = $route->name();
                        $roles = $route->rolesAllowed();
                        if (is_string($name) && is_array($roles)) {
                            $this->rolesByName[$name] = $roles;
                        }
                    }
                    return $this;
                }
                public function addMiddleware($callable)
                {
                    return $this;
                }
                public function getGroupSegment()
                {
                    return 'zz';
                }
            };
            ('PiecesPHP\\Mcp\\Controllers\\ZzPolicyAllowedCopy')::routes($grupo);
            $check($cambios === 3 && $grupo->rolesByName['api-keys-admin-actions-policy'] === [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL] && $grupo->rolesByName['api-keys-admin-actions-policy-reset'] === [UsersModel::TYPE_USER_ROOT], 'D1k DISCRIMINANTE: un tipo añadido a POLICY_ALLOWED guarda la política, pero volver a lo de fábrica sigue siendo solo de root', (string) json_encode($grupo->rolesByName));
            $rRoot = $enviarPolitica('root', [UsersModel::TYPE_USER_ROOT], [UsersModel::TYPE_USER_ROOT => [PublicationsMcp::TOOL_SEARCH]]);
            $trasRoot = $guardadaD1();
            $check($rRoot['status'] === 200 && array_map('intval', (array) ($trasRoot['creators'] ?? [])) === [UsersModel::TYPE_USER_ROOT] && ($trasRoot['grantable'][(string) UsersModel::TYPE_USER_ROOT] ?? null) === [PublicationsMcp::TOOL_SEARCH] && ($trasRoot['grantable'][(string) UsersModel::TYPE_USER_ADMIN_GRAL] ?? null) === [], 'D1e CANARIO: root cambia la fila de root y la del administrador general', $corto($rRoot) . ' · ' . json_encode($trasRoot));
            //Con política guardada: la fila de root lleva una herramienta que hoy no está en el catálogo (un módulo apagado).
            $guardarPolitica((object) ['creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => (object) [
                (string) UsersModel::TYPE_USER_ROOT => [PublicationsMcp::TOOL_SEARCH, 'zz_modulo_apagado_tool'],
                (string) UsersModel::TYPE_USER_ADMIN_GRAL => [PublicationsMcp::TOOL_GET],
            ]]);
            $rGuardada = $enviarPolitica('admin', [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL, UsersModel::TYPE_USER_COMUNICACIONES], [
                UsersModel::TYPE_USER_ROOT => [],
                UsersModel::TYPE_USER_ADMIN_GRAL => [PublicationsMcp::TOOL_SEARCH],
                UsersModel::TYPE_USER_COMUNICACIONES => [PublicationsMcp::TOOL_SEARCH],
            ]);
            $trasGuardada = $guardadaD1();
            $check($rGuardada['status'] === 200 && $ordenada(array_map('intval', (array) ($trasGuardada['creators'] ?? []))) === $ordenada([UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_COMUNICACIONES]) && $ordenada($trasGuardada['grantable'][(string) UsersModel::TYPE_USER_ROOT] ?? null) === $ordenada([PublicationsMcp::TOOL_SEARCH, 'zz_modulo_apagado_tool']) && ($trasGuardada['grantable'][(string) UsersModel::TYPE_USER_ADMIN_GRAL] ?? null) === [PublicationsMcp::TOOL_GET] && ($trasGuardada['grantable'][(string) UsersModel::TYPE_USER_COMUNICACIONES] ?? null) === [PublicationsMcp::TOOL_SEARCH], 'D1g DISCRIMINANTE: con política guardada (y una herramienta de un módulo apagado en la fila de root), el administrador guarda; las filas de root y la suya quedan idénticas y la inferior cambia', $corto($rGuardada) . ' · ' . json_encode($trasGuardada));
            $rResetRoot = $pedir('POST', $ruta('api-keys-admin-actions-policy-reset'), $jwt['root']);
            $check($rResetRoot['status'] === 200 && !SettingsModel::optionExists(McpApiKeysPolicy::CONFIG_NAME), 'D1f root vuelve a lo de fábrica: la fila desaparece', $corto($rResetRoot));
            $sinPolitica();

            //─── [E] El aviso de la pestaña distingue los tres estados (H767) ──────────────────────────
            echoTerminal('');
        }
        echoTerminal('[E] «Qué puede cada tipo»: sin guardar, guardada igual que la de fábrica y guardada distinta');
        if ($politicaDelProyecto) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m E: esta instalación fija su política de claves en config.php, distinta de la de fábrica: sin fila no se ve «sin guardar»");
        } else {
            $textoSinGuardar = escape_html(__(McpLang::LANG_GROUP, 'Sin guardar: rige lo de fábrica.'));
            $textoIgual = escape_html(__(McpLang::LANG_GROUP, 'Guardada: hoy concede lo mismo que la de fábrica.'));
            $textoDistinta = escape_html(__(McpLang::LANG_GROUP, 'Guardada: distinta de la de fábrica.'));
            $estadoPintado = function () use ($pedir, $lista, $jwt, $textoSinGuardar, $textoIgual, $textoDistinta): string {
                $pagina = $pedir('GET', $lista, $jwt['root'])['body'];
                $vistos = array_keys(array_filter(['sin-guardar' => $textoSinGuardar, 'igual' => $textoIgual, 'distinta' => $textoDistinta], fn(string $texto): bool => str_contains($pagina, $texto)));
                return implode('+', $vistos);
            };
            $fabrica = McpApiKeysPolicy::current();
            $concedibleFabrica = [];
            foreach ($codigos as $codigo) {
                $concedibleFabrica[(string) $codigo] = McpApiKeysPolicy::effectiveFor($codigo, $fabrica)['tools'];
            }
            $estadoFabrica = $estadoPintado();
            $check($estadoFabrica === 'sin-guardar' && McpApiKeysPolicy::equalsFactory(), 'E1 CANARIO: sin fila, la pestaña dice solo «sin guardar»', $estadoFabrica);
            McpApiKeysPolicy::save(McpApiKeysPolicy::DEFAULT_CREATORS, $concedibleFabrica);
            $estadoIgual = $estadoPintado();
            $check(SettingsModel::optionExists(McpApiKeysPolicy::CONFIG_NAME) && McpApiKeysPolicy::current()['factory'] === false && McpApiKeysPolicy::equalsFactory() && $estadoIgual === 'igual', 'E2 DISCRIMINANTE: guardada con lo mismo que concede la fábrica, la pestaña dice «igual que la de fábrica» (y sigue habiendo fila)', $estadoIgual);
            $topeOtro = $fabrica['ticketTtlMinutes'] < McpApiKeysPolicy::MAX_TICKET_TTL_MINUTES ? $fabrica['ticketTtlMinutes'] + 1 : $fabrica['ticketTtlMinutes'] - 1;
            McpApiKeysPolicy::save(McpApiKeysPolicy::DEFAULT_CREATORS, $concedibleFabrica, null, $topeOtro);
            $soloTope = McpApiKeysPolicy::equalsFactory();
            $menos = $concedibleFabrica;
            $menos[(string) UsersModel::TYPE_USER_ROOT] = array_slice($menos[(string) UsersModel::TYPE_USER_ROOT], 1);
            McpApiKeysPolicy::save(McpApiKeysPolicy::DEFAULT_CREATORS, $menos, null, $fabrica['ticketTtlMinutes']);
            $soloHerramienta = McpApiKeysPolicy::equalsFactory();
            McpApiKeysPolicy::save([UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], $concedibleFabrica);
            $soloCreadores = McpApiKeysPolicy::equalsFactory();
            $estadoDistinta = $estadoPintado();
            $check($concedibleFabrica[(string) UsersModel::TYPE_USER_ROOT] !== [] && !$soloTope && !$soloHerramienta && !$soloCreadores && $estadoDistinta === 'distinta', 'E3 DISCRIMINANTE: un tope, una herramienta de root o los creadores distintos bastan para «distinta de la de fábrica», y la pestaña lo dice', var_export([$soloTope, $soloHerramienta, $soloCreadores], true) . ' · ' . $estadoDistinta);
            $sinPolitica();

            //─── [H] Los tipos que ya no se crean (H784) ─────────────────────────────────────────────
            echoTerminal('');
        }
        echoTerminal('[H] «Qué puede cada tipo»: el que no se crea y no tiene usuarios se oculta; con usuarios, solo lectura; root, siempre editable');
        if (!in_array(UsersModel::TYPE_USER_GENERAL, UserTypes::codes(), true) || !in_array(UsersModel::TYPE_USER_INSTITUCIONAL, UserTypes::codes(), true)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m H: esta instalación no tiene el tipo general (2) o el institucional (3), con los que se arman sus casos (user-types.php)");
        } else {
            $show = fn(mixed $valor): string => (string) json_encode($valor);
            $comunicaciones = UsersModel::TYPE_USER_COMUNICACIONES;
            $institucional = UsersModel::TYPE_USER_INSTITUCIONAL;
            $raiz = UsersModel::TYPE_USER_ROOT;
            $buscar = PublicationsMcp::TOOL_SEARCH;
            $matriz = new \ReflectionMethod(McpApiKeysAdminController::class, 'policyMatrix');
            $conUsuarios = \PiecesPHP\UserSystem\UserTypesInUse::typesWithUsers();
            //Un tipo propio de juguete, sin usuarios: un código libre que nadie usa en la base ni en los tipos de hoy.
            $oculto = 900;
            while (in_array($oculto, $conUsuarios, true) || in_array($oculto, UserTypes::codes(), true) || in_array($oculto, UserTypes::RESERVED, true)) {
                $oculto++;
            }
            $filas = function () use ($matriz, $ids): array {
                $porCodigo = [];
                foreach ($matriz->invoke(null, new UserDataPackage($ids['root']))['types'] as $tipo) {
                    $porCodigo[$tipo['code']] = $tipo;
                }
                return $porCodigo;
            };
            $enviar = function (array $cuerpo): array {
                $peticion = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-api-keys-policy'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                    ->withParsedBody($cuerpo)->withAttribute('route', null);
                $respuesta = (new McpApiKeysAdminController())->savePolicy($peticion, new ResponseRoute());
                SettingsModel::forgetCache();
                return [$respuesta->getStatusCode(), json_decode((string) $respuesta->getBody(), true)];
            };
            $rolesAntesH = Roles::getRoles();
            set_config('current_user', (object) ['id' => $ids['root']]);
            set_config(ExternalServer::STORED_USER_CONFIG, null);
            try {
                UserTypes::fromArray(['types' => [], 'retire' => []]);
                $todosActivos = $filas();
                $check(isset($todosActivos[$comunicaciones], $todosActivos[$institucional], $todosActivos[UsersModel::TYPE_USER_GENERAL]) && !$todosActivos[$comunicaciones]['frozen'] && !$todosActivos[$raiz]['locked'], 'H1 CANARIO: con todos los tipos activos se pintan comunicaciones, institucional y general, ninguno de solo lectura por H784', $show(array_keys($todosActivos)));

                //El juguete: un tipo propio que no se crea y sin usuarios; comunicaciones no se crea y tiene usuarios (el
                //«autor» de la suite); root no se crea; institucional, retirado.
                Roles::registerRole("{$prefijo}-oculto", $oculto, []);
                UserTypes::fromArray(['types' => [
                    ['id' => $oculto, 'label' => "{$prefijo}-oculto", 'priority' => 3, 'creatable' => false],
                    ['id' => $comunicaciones, 'creatable' => false],
                    ['id' => $raiz, 'creatable' => false],
                ], 'retire' => [$institucional]]);
                $check(UserTypes::errors() === [] && UserTypes::retired() === [$institucional] && in_array($oculto, UserTypes::codes(), true) && !UserTypes::isCreatable($oculto) && !UserTypes::isCreatable($comunicaciones) && !UserTypes::isCreatable($raiz) && in_array($comunicaciones, \PiecesPHP\UserSystem\UserTypesInUse::typesWithUsers(), true), "H2 CANARIO: el juguete aplica (el {$oculto} vigente, sin crearse y sin usuarios; comunicaciones sin crearse y con usuarios; root sin crearse; institucional retirado)", $show([UserTypes::errors(), UserTypes::retired(), UserTypes::codes()]));
                //Lo que rige antes de guardar desde la pantalla: los tres crean y llevan publications_search.
                McpApiKeysPolicy::save([$raiz, $comunicaciones, $oculto], [(string) $raiz => [$buscar], (string) $comunicaciones => [$buscar], (string) $oculto => [$buscar]]);

                $conJuguete = $filas();
                $check(!isset($conJuguete[$oculto]) && !isset($conJuguete[$institucional]), "H3 DISCRIMINANTE: no se pinta el tipo que no se crea y no tiene usuarios (el {$oculto}) ni el retirado", $show(array_keys($conJuguete)));
                $check(isset($conJuguete[$comunicaciones]) && $conJuguete[$comunicaciones]['frozen'] && $conJuguete[$comunicaciones]['locked'], 'H4 DISCRIMINANTE: comunicaciones, que no se crea pero tiene usuarios, se pinta de solo lectura', $show($conJuguete[$comunicaciones] ?? null));
                $check(isset($conJuguete[$raiz]) && !$conJuguete[$raiz]['frozen'] && !$conJuguete[$raiz]['locked'], 'H5 DISCRIMINANTE: root se pinta y es editable aunque el proyecto lo declare no creable', $show($conJuguete[$raiz] ?? null));

                //La página, como la ve root: la nota sale una vez, en la fila de comunicaciones.
                $paginaH = 'sin medir';
                $alternativasAntesH = get_config('alternatives_url');
                $menusAntesH = get_config('menus');
                set_config('alternatives_url', []);
                Roles::setCurrentRole($raiz);
                $silencioH = Roles::getSilentMode();
                Roles::setSilentMode(true);
                try {
                    include basepath('app/config/menu.php');
                } finally {
                    Roles::setSilentMode($silencioH);
                }
                ob_start();
                try {
                    $peticionGet = (new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/zz-api-keys'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withAttribute('route', null);
                    (new McpApiKeysAdminController())->listView($peticionGet, new ResponseRoute());
                } finally {
                    $paginaH = (string) ob_get_clean();
                    set_config('alternatives_url', $alternativasAntesH);
                    set_config('menus', $menusAntesH);
                    $rolActual->setValue(null, $rolAntes);
                }
                $notaH = escape_html(__(McpLang::LANG_GROUP, 'Tipo que el proyecto ya no crea: sus claves conservan lo que tienen'));
                $check(substr_count($paginaH, $notaH) === 1 && str_contains($paginaH, 'id="api-keys-creator-' . $comunicaciones . '" name="creators[]" value="' . $comunicaciones . '" checked disabled') && !str_contains($paginaH, 'id="api-keys-creator-' . $oculto . '"'), 'H6 la página pinta la nota una vez, la fila de comunicaciones deshabilitada y ninguna fila del oculto', mb_substr(strip_tags($paginaH), 0, 200));

                //Un POST que intenta cambiar las dos filas protegidas (y quitarles crear), y cambia las editables.
                $cuerpo = [
                    'types' => array_map('strval', array_merge(array_keys($conJuguete), [$oculto])),
                    'creators' => [(string) $raiz],
                    'grantable' => [(string) $raiz => [], (string) $comunicaciones => [], (string) $oculto => [], (string) UsersModel::TYPE_USER_GENERAL => [$buscar]],
                ];
                $ensayo = $enviar($cuerpo + ['dryRun' => 'yes']);
                $check($ensayo[0] === 200 && ($ensayo[1]['dryRun'] ?? null) === true && McpApiKeysPolicy::current()['grantable'][$comunicaciones] === [$buscar], 'H7 el ensayo del mismo POST responde y no escribe', $show($ensayo));
                $guardado = $enviar($cuerpo);
                $tras = McpApiKeysPolicy::current();
                $check($guardado[0] === 200 && in_array($comunicaciones, $tras['creators'], true) && ($tras['grantable'][$comunicaciones] ?? null) === [$buscar], 'H8 DISCRIMINANTE: el POST no cambia la fila de solo lectura (comunicaciones sigue creando y con publications_search)', $show([$guardado, $tras]));
                $check(in_array($oculto, $tras['creators'], true) && ($tras['grantable'][$oculto] ?? null) === [$buscar], "H9 DISCRIMINANTE: ni la oculta (el {$oculto} sigue creando y con publications_search)", $show($tras));
                $check(($tras['grantable'][$raiz] ?? null) === [] && in_array($raiz, $tras['creators'], true) && ($tras['grantable'][UsersModel::TYPE_USER_GENERAL] ?? null) === [$buscar], 'H10 CANARIO: las editables sí cambian: root pierde publications_search y general la gana', $show($tras['grantable']));
            } finally {
                UserTypes::reload();
                Roles::registerRoles($rolesAntesH, true);
                set_config('current_user', $usuarioAntes[0]);
                set_config(ExternalServer::STORED_USER_CONFIG, $usuarioAntes[1]);
            }
            $sinPolitica();

            //─── [T] Sin las tablas: aviso, nunca un 500 ──────────────────────────────────────────────
            echoTerminal('');
        }
        echoTerminal('[T] Sin la tabla (la memoria de tableState() en false, en este proceso): vacío o aviso, sin lanzar');
        set_config('current_user', (object) ['id' => $ids['admin']]);
        set_config(ExternalServer::STORED_USER_CONFIG, null);
        $paqueteAdmin = new UserDataPackage($ids['admin']);
        $conTabla = McpApiKeysMineController::myKeysHTML($paqueteAdmin);
        $sinTablaHTML = 'sin medir';
        $sinTablaJSON = null;
        $sinTablaAdd = null;
        $sinTablaVista = 'sin medir';
        $antesSinTabla = $contarMias();
        try {
            $memoEstado->setValue(null, [McpApiKeys::TABLE => false, McpApiKeys::USAGE_TABLE => false]);
            $sinTablaHTML = McpApiKeysMineController::myKeysHTML($paqueteAdmin);
            $peticion = (new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/zz-api-keys'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                ->withQueryParams(['draw' => 3, 'start' => 0, 'length' => 10])->withAttribute('route', null);
            $respuesta = (new McpApiKeysAdminController())->dataTables($peticion, new ResponseRoute());
            $sinTablaJSON = [$respuesta->getStatusCode(), json_decode((string) $respuesta->getBody(), true)];
            $alta = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-api-keys'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                ->withParsedBody(['label' => "{$prefijo}-t-sin-tabla", 'tools' => [PublicationsMcp::TOOL_SEARCH], 'expiresAt' => $caduca, 'password' => $clave])->withAttribute('route', null);
            $respuesta = (new McpApiKeysMineController())->add($alta, new ResponseRoute());
            $sinTablaAdd = [$respuesta->getStatusCode(), json_decode((string) $respuesta->getBody(), true)];
            //En la terminal no hay enlaces a los otros idiomas: la barra superior los recorre.
            $alternativasAntes = get_config('alternatives_url');
            $menusAntes = get_config('menus');
            set_config('alternatives_url', []);
            //Los menús del panel los arma el arranque web, con el usuario de la sesión: aquí, como UnitTest-Assistant.
            Roles::setCurrentRole(UsersModel::TYPE_USER_ADMIN_GRAL);
            $silencio = Roles::getSilentMode();
            Roles::setSilentMode(true);
            try {
                include basepath('app/config/menu.php');
            } finally {
                Roles::setSilentMode($silencio);
            }
            ob_start();
            try {
                (new McpApiKeysAdminController())->listView($peticion, new ResponseRoute());
            } finally {
                $sinTablaVista = (string) ob_get_clean();
                set_config('alternatives_url', $alternativasAntes);
                set_config('menus', $menusAntes);
            }
        } catch (\Throwable $e) {
            $sinTablaVista .= ' lanzó ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200) . ' @' . basename($e->getFile()) . ':' . $e->getLine();
        } finally {
            $memoEstado->setValue(null, $memoAntes);
            $rolActual->setValue(null, $rolAntes);
        }
        $check(str_contains($conTabla, 'data-api-keys-mine') && $sinTablaHTML === '', 'T1 DISCRIMINANTE: myKeysHTML() pinta la pestaña con tabla (CANARIO) y nada sin ella', 'con tabla ' . strlen($conTabla) . ' bytes; sin tabla ' . var_export(mb_substr((string) $sinTablaHTML, 0, 60), true));
        $check(($sinTablaJSON[0] ?? 0) === 200 && ($sinTablaJSON[1]['recordsTotal'] ?? null) === 0 && ($sinTablaJSON[1]['data'] ?? null) === [] && ($sinTablaJSON[1]['draw'] ?? null) === 3, 'T2 sin tabla, la tabla de administración responde vacía (200), no un 500', (string) json_encode($sinTablaJSON));
        $check(($sinTablaAdd[0] ?? 0) === 404 && ($sinTablaAdd[1]['success'] ?? null) === false && $contarMias() === $antesSinTabla, 'T3 sin tabla, crear responde su aviso (404) y no escribe', (string) json_encode($sinTablaAdd));
        $check(str_contains($sinTablaVista, 'ui warning message') && str_contains($sinTablaVista, escape_html(McpApiKeyMapper::UPDATE_FILE)) && !str_contains($sinTablaVista, ' lanzó '), 'T4 sin tabla, la pantalla de administración pinta el aviso y no lanza', mb_substr(strip_tags($sinTablaVista), -200));
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        $memoEstado->setValue(null, $memoAntes);
        set_config('current_user', $usuarioAntes[0]);
        set_config(ExternalServer::STORED_USER_CONFIG, $usuarioAntes[1]);

        echoTerminal('');
        echoTerminal('[z] Limpieza');
        $patron = "{$familia}%";
        try {
            //La política, fila a fila como estaba (o sin fila).
            $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE name = ?")->execute([McpApiKeysPolicy::CONFIG_NAME]);
            foreach ($filasPoliticaAntes as $filaOriginal) {
                $database->prepare("INSERT INTO `{$tablaOpciones}` (id, name, value) VALUES (?, ?, ?)")->execute([$filaOriginal['id'], $filaOriginal['name'], $filaOriginal['value']]);
            }
            SettingsModel::forgetCache();
            set_config(McpApiKeysPolicy::CONFIG_NAME, $politicaAntes);

            foreach ($database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $usuarios[] = (int) $id;
            }
            $usuarios = array_values(array_unique($usuarios));
            $marcas = $usuarios !== [] ? implode(', ', array_fill(0, count($usuarios), '?')) : 'NULL';
            $clavesPrueba = $database->prepare("SELECT id FROM `{$tablaClaves}` WHERE label LIKE ? OR owner IN ({$marcas})");
            $clavesPrueba->execute(array_merge([$patron], $usuarios));
            $idsClaves = array_map('intval', $clavesPrueba->fetchAll(\PDO::FETCH_COLUMN));
            if ($idsClaves !== []) {
                $database->exec('DELETE FROM `' . McpApiKeys::USAGE_TABLE . '` WHERE keyId IN (' . implode(', ', $idsClaves) . ')');
            }
            $database->prepare("DELETE FROM `{$tablaClaves}` WHERE label LIKE ? OR owner IN ({$marcas})")->execute(array_merge([$patron], $usuarios));
            $database->prepare('DELETE FROM `' . LogsMapper::TABLE . "` WHERE id > ? AND (createdBy IN ({$marcas}) OR textMessageVariables LIKE ?)")->execute(array_merge([$maxLog], $usuarios, ["%{$familia}%"]));
            foreach ($mensajesPolitica as $mensaje) {
                $database->prepare('DELETE FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND textMessage LIKE ?')->execute([$maxLog, $mensaje . '%']);
            }
            $database->prepare('DELETE FROM `' . LoginAttemptsModel::TABLE . "` WHERE id > ? AND userID IN ({$marcas})")->execute(array_merge([$maxIntento], $usuarios));
            $database->prepare('DELETE FROM `' . OTPSecretsUsersMapper::TABLE . "` WHERE `user` IN ({$marcas})")->execute($usuarios);
            if (\PiecesPHP\Notifications\NotificationsRoutes::ENABLE) {
                $database->prepare('DELETE FROM `' . \PiecesPHP\Notifications\Mappers\NotificationMapper::TABLE . "` WHERE `user` IN ({$marcas})")->execute($usuarios);
            }
            foreach ($usuarios as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            }
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute([$patron]);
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
        $contarResto('claves', "SELECT COUNT(*) FROM `{$tablaClaves}` WHERE label LIKE ? OR owner IN ({$marcas})", array_merge([$patron], $usuarios));
        $contarResto('sesiones', 'SELECT COUNT(*) FROM `' . UserSessionsModel::TABLE . "` WHERE userID IN ({$marcas})", $usuarios);
        $contarResto('intentos', 'SELECT COUNT(*) FROM `' . LoginAttemptsModel::TABLE . "` WHERE id > ? AND userID IN ({$marcas})", array_merge([$maxIntento], $usuarios));
        $contarResto('doble factor', 'SELECT COUNT(*) FROM `' . OTPSecretsUsersMapper::TABLE . "` WHERE `user` IN ({$marcas})", $usuarios);
        $contarResto('eventos', 'SELECT COUNT(*) FROM `' . LogsMapper::TABLE . "` WHERE id > ? AND (createdBy IN ({$marcas}) OR textMessageVariables LIKE ?)", array_merge([$maxLog], $usuarios, ["%{$familia}%"]));
        foreach ($mensajesPolitica as $mensaje) {
            $contarResto('eventos de la política', 'SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND textMessage LIKE ?', [$maxLog, $mensaje . '%']);
        }
        $check($restos === [], 'z1 no queda nada de la prueba (usuarios, claves, sesiones, intentos, doble factor, eventos)', implode(', ', $restos));
        $filasPoliticaDespues = $filasPolitica();
        $check($filasPoliticaDespues === $filasPoliticaAntes && SettingsModel::optionExists(McpApiKeysPolicy::CONFIG_NAME) === ($filasPoliticaAntes !== []), 'z2 la fila de la política, idéntica a la de antes (y si no existía, sigue sin existir)', count($filasPoliticaAntes) . ' antes, ' . count($filasPoliticaDespues) . ' después');
        $check(get_config('current_user') === $usuarioAntes[0] && get_config(McpApiKeysPolicy::CONFIG_NAME) === $politicaAntes && $memoEstado->getValue() === $memoAntes && $rolActual->getValue() === $rolAntes, 'z3 el usuario actual, el rol, la política del proceso y la memoria de las tablas son los de antes');
    }

    return $balance();

})->setDescription('ADR 0097, E2b y P474: la pantalla de claves solo para root y el administrador general; crear según la política guardada y nunca suplantando; el administrador ve, consulta y revoca las suyas y las de rango menor, y las de root y otro administrador dan 404 como una inexistente; crear pide la contraseña o, con doble factor, el código; «mías» no revoca una ajena; save() conserva tipos y herramientas desconocidos y resetToFactory() deja la ausencia de la fila; el dryRun no escribe; «Qué puede cada tipo» pinta los tipos de «Agregar usuario» y guardar conserva la fila de los que no pinta (H784); el secreto no vuelve a salir y va con no-store; sin la tabla, aviso y no 500. Crea y borra usuarios, claves, sesiones e intentos zz-agente-jsk- y deja la fila de la política como estaba.')->setEffects([CliActions::EFFECT_DATABASE])->register();
