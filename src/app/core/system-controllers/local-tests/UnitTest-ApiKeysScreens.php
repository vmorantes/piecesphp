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

        $r = $crear($jwt['autor'], 'p-autor', ['password' => $clave]);
        $check($r['status'] !== 200 && !$etiquetaExiste('p-autor'), 'P3 DISCRIMINANTE: de fábrica, comunicaciones no crea clave (fuera de los creadores), aun con su contraseña buena', $corto($r));
        $r = $crear($jwt['admin'], 'p-admin', ['password' => $clave]);
        $check($r['status'] === 200 && ($r['json']['success'] ?? null) === true && $etiquetaExiste('p-admin'), 'P4 CANARIO: de fábrica, el administrador general crea su clave con su contraseña', $corto($r));

        //Una política guardada que deja crear solo a root.
        $guardarPolitica((object) ['creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => (object) [(string) UsersModel::TYPE_USER_ROOT => [PublicationsMcp::TOOL_SEARCH]]]);
        $r = $crear($jwt['admin'], 'p-admin-sin', ['password' => $clave]);
        $rRoot = $crear($jwt['root'], 'p-root-con', ['password' => $clave]);
        $check($r['status'] !== 200 && !$etiquetaExiste('p-admin-sin'), 'P5 DISCRIMINANTE: con una política guardada que lo quita, el administrador general ya no crea', $corto($r));
        $check($rRoot['status'] === 200 && $etiquetaExiste('p-root-con'), 'P6 CANARIO: con esa política, root sí crea', $corto($rRoot));
        $sinPolitica();

        //Root suplantando al administrador: la petición es del administrador, que de fábrica sí crea.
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
        $dryAdmin = $pedir('POST', $politicaRuta, $jwt['admin'], $matrizSinAdmin);
        $filasTrasDry = $filasPolitica();
        $nombradas = fn(array $r): array => array_map('intval', array_column((array) ($r['json']['losing'] ?? []), 'id'));
        $check($filasAntesDry === [] && $filasTrasDry === [], 'D1 DISCRIMINANTE: el dryRun no escribe la opción (sin fila antes y sin fila después)', (string) json_encode($filasTrasDry));
        $check($dryRoot['status'] === 200 && ($dryRoot['json']['dryRun'] ?? null) === true && in_array($idCreada, $nombradas($dryRoot), true) && in_array($k['org'], $nombradas($dryRoot), true) === false, 'D2 CANARIO: lista la clave viva del administrador que perdería publications_search (y no la de organización, que no la pierde)', $corto($dryRoot));
        //Con D1, el administrador no cambia su fila ni las superiores: en su ensayo ni sus claves ni las de root pierden nada.
        $check($dryAdmin['status'] === 200 && !in_array($idCreada, $nombradas($dryAdmin), true) && !in_array($k['root'], $nombradas($dryAdmin), true) && (int) ($dryAdmin['json']['others'] ?? -1) === 0, 'D3 el ensayo del administrador no nombra sus claves ni cuenta las de root: esas filas no las cambia (D1)', $corto($dryAdmin));
        $sinOrg = $matrizSinAdmin;
        $sinOrg['grantable'][(string) UsersModel::TYPE_USER_ADMIN_ORG] = [];
        $dryAdminOrg = $pedir('POST', $politicaRuta, $jwt['admin'], $sinOrg);
        $check($dryAdminOrg['status'] === 200 && in_array($k['org'], $nombradas($dryAdminOrg), true) && $filasPolitica() === [], 'D3b y sí nombra la clave de un tipo inferior (administrador de organización) que perdería sus herramientas, sin escribir', $corto($dryAdminOrg));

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

        //─── [D1] Quien no es root no cambia su fila ni las superiores, ni repone ───────────────────
        echoTerminal('');
        echoTerminal('[D1] El administrador general no cambia la fila de root ni la suya, ni vuelve a lo de fábrica; root, sí');
        $sinPolitica();
        $codigos = UserTypes::codes();
        $enviarPolitica = fn(string $quien, array $creadores, array $concedibles): array => $pedir('POST', $ruta('api-keys-admin-actions-policy'), $jwt[$quien], ['types' => array_map('strval', $codigos), 'creators' => array_map('strval', $creadores), 'grantable' => $concedibles]);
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
        $check($rAdmin['status'] === 200 && in_array(UsersModel::TYPE_USER_ROOT, $creadoresAdmin, true) && in_array(UsersModel::TYPE_USER_ADMIN_GRAL, $creadoresAdmin, true) && $fabricaRoot !== [] && $ordenada($concedidasAdmin[(string) UsersModel::TYPE_USER_ROOT] ?? null) === $fabricaRoot && $ordenada($concedidasAdmin[(string) UsersModel::TYPE_USER_ADMIN_GRAL] ?? null) === $fabricaAdmin, 'D1a DISCRIMINANTE: el administrador general manda vacías la fila de root y la suya, y quedan como estaban (de fábrica: crean y llevan sus herramientas)', $corto($rAdmin) . ' · ' . json_encode($trasAdmin));
        $check(in_array(UsersModel::TYPE_USER_COMUNICACIONES, $creadoresAdmin, true) && ($concedidasAdmin[(string) UsersModel::TYPE_USER_COMUNICACIONES] ?? null) === [PublicationsMcp::TOOL_SEARCH], 'D1b CANARIO: la fila de un tipo de rango inferior (comunicaciones) sí cambia', (string) json_encode($trasAdmin));
        $antesDelReset = $filasPolitica();
        $rReset = $pedir('POST', $ruta('api-keys-admin-actions-policy-reset'), $jwt['admin']);
        $check($rReset['status'] === 403 && $filasPolitica() === $antesDelReset, 'D1c DISCRIMINANTE: el administrador general no puede volver a lo de fábrica (403) y la política sigue igual', $corto($rReset));
        $paginaAdmin = $pedir('GET', $lista, $jwt['admin'])['body'];
        $paginaRoot = $pedir('GET', $lista, $jwt['root'])['body'];
        $nota = __(McpLang::LANG_GROUP, 'Solo root cambia esta fila.');
        $check(str_contains($paginaAdmin, $nota) && !str_contains($paginaAdmin, 'data-api-keys-policy-reset') && !str_contains($paginaRoot, $nota) && str_contains($paginaRoot, 'data-api-keys-policy-reset'), 'D1d la pantalla del administrador pinta esas filas de solo lectura y sin «Volver a lo de fábrica»; la de root, todo editable y con el botón');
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

        //─── [T] Sin las tablas: aviso, nunca un 500 ──────────────────────────────────────────────
        echoTerminal('');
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

})->setDescription('ADR 0097, E2b y P474: la pantalla de claves solo para root y el administrador general; crear según la política guardada y nunca suplantando; el administrador ve, consulta y revoca las suyas y las de rango menor, y las de root y otro administrador dan 404 como una inexistente; crear pide la contraseña o, con doble factor, el código; «mías» no revoca una ajena; save() conserva tipos y herramientas desconocidos y resetToFactory() deja la ausencia de la fila; el dryRun no escribe; el secreto no vuelve a salir y va con no-store; sin la tabla, aviso y no 500. Crea y borra usuarios, claves, sesiones e intentos zz-agente-jsk- y deja la fila de la política como estaba.')->setEffects([CliActions::EFFECT_DATABASE])->register();
