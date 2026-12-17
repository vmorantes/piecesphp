<?php

//Root cambia el tipo de un usuario (H184, fase 2): cada guarda con su caso, el cambio entero con organización y sin ella,
//el archivo y su lectura, las sesiones cerradas, el registro y el camino de fallo. En proceso y por HTTP; siembra zz- y lo retira.
//@areas nucleo
//@requires-module Organizations\OrganizationsRoutes
//@requires-module EventsLog\LogsRoutes

use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\ORM\UserTypeArchiveMapper;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypeChange;
use PiecesPHP\UserSystem\UserTypes;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/user-type-change', function ($args) {

    echoTerminal("\e[33m[TEST:UserTypeChange] Root cambia el tipo de un usuario: guardas, archivo, sesiones, registro y transacción\e[39m");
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

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que users-listing-scope.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $cabeceraToken = SessionToken::headerName();
    $camino = function (string $url) use ($prefijoBase): string {
        $path = '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $pedir = function (string $metodo, string $url, string $jwt, array $datos = []) use ($base, $camino, $cabeceraToken): array {
        $query = (string) parse_url($url, \PHP_URL_QUERY);
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . $camino($url) . ($query !== '' ? "?{$query}" : ''),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => array_merge(["{$cabeceraToken}: {$jwt}"], $metodo === 'POST' ? ['X-Requested-With: XMLHttpRequest'] : []),
        ]);
        if ($metodo === 'POST') {
            \Terminal\TestRun::curlSetopt($handle, CURLOPT_POST, true);
            \Terminal\TestRun::curlSetopt($handle, CURLOPT_POSTFIELDS, http_build_query($datos));
        }
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        $body = is_string($body) ? $body : '';
        $json = json_decode($body, true);
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'json' => is_array($json) ? $json : []];
    };

    $database = (new BaseModel())->getDatabase();
    $familia = 'zz-prueba-user-type-change-';
    $prefijo = $familia . bin2hex(random_bytes(3));
    $crearUsuario = function (string $sufijo, int $tipo, ?int $organizacion, int $estado = UsersModel::STATUS_USER_ACTIVE) use ($prefijo): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Cambio de tipo';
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
        return (int) $u->id;
    };
    $crearOrganizacion = function (string $sufijo) use ($prefijo): int {
        $o = new OrganizationMapper();
        $o->name = "{$prefijo}-org-{$sufijo}";
        $o->nit = "{$prefijo}-nit-{$sufijo}";
        $o->folder = "{$prefijo}-{$sufijo}";
        $o->status = OrganizationMapper::ACTIVE;
        $o->activitySector = 'Sector de prueba';
        $o->informativeEmail = "{$prefijo}-org-{$sufijo}@example.com";
        $o->save();
        return (int) $o->id;
    };
    $fila = function (int $id) use ($database): array {
        $s = $database->prepare('SELECT type, organization, status, meta, modifiedAt, sessionsValidFrom FROM `' . UsersModel::TABLE . '` WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch(\PDO::FETCH_ASSOC);
        return is_array($r) ? $r : [];
    };
    $archivos = fn (int $id): int => count(UserTypeArchiveMapper::forUser($id));
    $registros = function (int $id) use ($database): array {
        $s = $database->prepare('SELECT textMessage, textMessageVariables, createdBy FROM `' . LogsMapper::TABLE . '` WHERE referenceSource = ? AND referenceValue = ? AND textMessage = ?');
        $s->execute([UsersModel::TABLE, (string) $id, LogsMapper::MESSAGES[LogsMapper::MSG_USER_TYPE_CHANGED]]);
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    };
    $sesionesAbiertas = function (int $id) use ($database): int {
        $s = $database->prepare('SELECT COUNT(*) FROM `' . UserSessions::TABLE . '` WHERE userID = ? AND closedAt IS NULL');
        $s->execute([$id]);
        return (int) $s->fetchColumn();
    };
    $cerradasPorTipo = function (int $id) use ($database): int {
        $s = $database->prepare('SELECT COUNT(*) FROM `' . UserSessions::TABLE . '` WHERE userID = ? AND closeReason = ?');
        $s->execute([$id, UserSessions::REASON_TYPE_CHANGED]);
        return (int) $s->fetchColumn();
    };
    //Una guarda rechaza sin tocar nada: ni el tipo, ni la organización, ni el archivo.
    $intacto = function (int $id, array $antes) use ($fila, $archivos): bool {
        $ahora = $fila($id);
        return $ahora['type'] === $antes['type'] && $ahora['organization'] === $antes['organization'] && $archivos($id) === 0;
    };

    //Dos subclases: una sin otros root activos (el «último root») y otra que falla después de archivar (el camino de fallo).
    $sinOtrosRoot = new class extends UserTypeChange {
        protected static function remainingRoots(int $userID): int
        {
            return 0;
        }
    };
    $fallaTrasArchivar = new class extends UserTypeChange {
        protected static function applyProjectTypeRules(\PDO $pdo, int $userID, int $fromType, int $toType): void
        {
            throw new \RuntimeException('zz-prueba-user-type-change: fallo provocado tras archivar');
        }
    };

    $interruptor = OrganizationsRoutes::swapEnabledForTesting(null);

    try {
        //──── 0. Datos y canarios ───────────────────────────────────────────────────────────────
        $orgA = $crearOrganizacion('a');
        $rootActor = $crearUsuario('root-actor', UsersModel::TYPE_USER_ROOT, null);
        $adminGral = $crearUsuario('admin-gral', UsersModel::TYPE_USER_ADMIN_GRAL, null);
        $check($rootActor > 0 && $adminGral > 0 && $orgA > 0, '0 CANARIO: usuarios y organización de la prueba existen');
        $pdo = UsersModel::model()::getDb(Config::app_db('default')['db']);
        $mismaConexion = false;
        if ($pdo !== null) {
            $pdo->beginTransaction();
            $mismaConexion = UsersModel::model()->getDatabase()->inTransaction();
            $pdo->rollBack();
        }
        $check($mismaConexion, '0.1 CANARIO: el modelo de usuarios usa la conexión de la transacción (el FOR UPDATE del último root va dentro)');

        //──── 1. Guardas, en proceso ────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[1] Guardas (en proceso)');
        OrganizationsRoutes::swapEnabledForTesting(true);
        $general = $crearUsuario('general', UsersModel::TYPE_USER_GENERAL, $orgA);
        $antes = $fila($general);
        $r = UserTypeChange::change($general, 77, null, $rootActor);
        $check($r['code'] === UserTypeChange::TYPE_MISSING && $intacto($general, $antes), '1a destino inexistente (77): TYPE_MISSING, nada cambia', $r['code']);
        foreach ([UsersModel::TYPE_USER_SYSTEM, UsersModel::TYPE_USER_GOOGLE_PLAY] as $reservado) {
            $r = UserTypeChange::change($general, $reservado, null, $rootActor);
            $check($r['code'] === UserTypeChange::TYPE_RESERVED && $intacto($general, $antes), "1b destino reservado ({$reservado}): TYPE_RESERVED, nada cambia", $r['code']);
        }
        $r = UserTypeChange::change($general, UsersModel::TYPE_USER_GENERAL, $orgA, $rootActor);
        $check($r['code'] === UserTypeChange::SAME_TYPE && $intacto($general, $antes), '1c destino igual al actual: SAME_TYPE, nada cambia', $r['code']);
        $check(UserTypes::isCreatable(UsersModel::TYPE_USER_INSTITUCIONAL), '1d.0 CANARIO: el institucional se crea desde el panel con la configuración real');
        UserTypes::fromArray(['types' => [['id' => UsersModel::TYPE_USER_INSTITUCIONAL, 'creatable' => false]], 'retire' => []]);
        try {
            $r = UserTypeChange::change($general, UsersModel::TYPE_USER_INSTITUCIONAL, $orgA, $rootActor);
        } finally {
            UserTypes::reload();
        }
        $check($r['code'] === UserTypeChange::TYPE_NOT_CREATABLE && $intacto($general, $antes), '1d destino no creable (institucional con creatable false): TYPE_NOT_CREATABLE, nada cambia', $r['code']);
        $antesSistema = $fila(UsersModel::SYSTEM_USER_ID);
        $r = UserTypeChange::change(UsersModel::SYSTEM_USER_ID, UsersModel::TYPE_USER_GENERAL, $orgA, $rootActor);
        $sistemaIntacto = $intacto(UsersModel::SYSTEM_USER_ID, $antesSistema);
        //Sin la guarda, el cambio se haría sobre el usuario de sistema real: se deshace aquí, no en la limpieza de la familia.
        if (!$sistemaIntacto) {
            $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET type = ?, organization = ? WHERE id = ?')->execute([$antesSistema['type'], $antesSistema['organization'], UsersModel::SYSTEM_USER_ID]);
            $database->prepare('DELETE FROM `' . UserTypeArchiveMapper::TABLE . '` WHERE user = ?')->execute([UsersModel::SYSTEM_USER_ID]);
        }
        $check($r['code'] === UserTypeChange::SYSTEM_USER && $sistemaIntacto, '1e el usuario de sistema: SYSTEM_USER, nada cambia', $r['code']);
        $antesActor = $fila($rootActor);
        $r = UserTypeChange::change($rootActor, UsersModel::TYPE_USER_ADMIN_GRAL, null, $rootActor);
        $check($r['code'] === UserTypeChange::SELF_CHANGE && $intacto($rootActor, $antesActor), '1f root a sí mismo: SELF_CHANGE, nada cambia', $r['code']);
        $r = UserTypeChange::change(PHP_INT_MAX, UsersModel::TYPE_USER_GENERAL, $orgA, $rootActor);
        $check($r['code'] === UserTypeChange::USER_MISSING, '1g un usuario que no existe: USER_MISSING', $r['code']);
        $r = UserTypeChange::change($general, UsersModel::TYPE_USER_INSTITUCIONAL, null, $rootActor);
        $check($r['code'] === UserTypeChange::ORGANIZATION_REQUIRED && $intacto($general, $antes), '1h destino con organización, sin ella (encendido): ORGANIZATION_REQUIRED', $r['code']);
        $r = UserTypeChange::change($general, UsersModel::TYPE_USER_INSTITUCIONAL, 2147483000, $rootActor);
        $check($r['code'] === UserTypeChange::ORGANIZATION_MISSING && $intacto($general, $antes), '1i destino con una organización que no existe: ORGANIZATION_MISSING', $r['code']);

        //El último root: la cuenta, medida aparte, y la guarda con una subclase que no ve otros root.
        $rootZ = $crearUsuario('root-z', UsersModel::TYPE_USER_ROOT, null);
        $base0 = UsersModel::otherActiveRootsCount(-999);
        $check(UsersModel::otherActiveRootsCount($rootZ) === $base0 - 1, '1j.0 otherActiveRootsCount() no cuenta al propio usuario', "{$base0}");
        $crearUsuario('root-inactivo', UsersModel::TYPE_USER_ROOT, null, UsersModel::STATUS_USER_INACTIVE);
        $crearUsuario('root-eliminado', UsersModel::TYPE_USER_ROOT, null, UsersModel::STATUS_USER_DELETED);
        $check(UsersModel::otherActiveRootsCount(-999) === $base0, '1j.1 DISCRIMINANTE: un root inactivo y uno eliminado no cuentan');
        $crearUsuario('root-bloqueado', UsersModel::TYPE_USER_ROOT, null, UsersModel::STATUS_USER_ATTEMPTS_BLOCK);
        $check(UsersModel::otherActiveRootsCount(-999) === $base0 + 1, '1j.2 un root bloqueado por intentos sí cuenta (no es inactivo)');
        $antesRoot = $fila($rootZ);
        $r = $sinOtrosRoot::change($rootZ, UsersModel::TYPE_USER_ADMIN_GRAL, null, $rootActor);
        $check($r['code'] === UserTypeChange::LAST_ROOT && $intacto($rootZ, $antesRoot), '1j el último root no deja de serlo: LAST_ROOT, nada cambia', $r['code']);
        $r = $sinOtrosRoot::change($general, UsersModel::TYPE_USER_ROOT, null, $rootActor);
        $check($r['success'] && (int) $fila($general)['type'] === UsersModel::TYPE_USER_ROOT, '1j.3 la guarda solo frena a quien DEJA de ser root: sin otros root, uno pasa a root', $r['code']);
        $r = UserTypeChange::change($general, UsersModel::TYPE_USER_GENERAL, $orgA, $rootActor);
        $check($r['success'], '1j.4 CANARIO: con otros root activos (la cuenta real), un root sí deja de serlo', $r['code']);

        //1a: el encargado de una organización, con el módulo encendido; apagado, no se mira.
        $encargado = $crearUsuario('encargado', UsersModel::TYPE_USER_GENERAL, $orgA);
        $org = new OrganizationMapper($orgA);
        $org->administrator = $encargado;
        $org->update();
        $antesEnc = $fila($encargado);
        $r = UserTypeChange::change($encargado, UsersModel::TYPE_USER_INSTITUCIONAL, $orgA, $rootActor);
        $nombres = array_column($r['organizations'], 'id');
        $check($r['code'] === UserTypeChange::ORGANIZATION_ADMINISTRATOR && $nombres === [$orgA] && str_contains($r['message'], "{$prefijo}-org-a") && $intacto($encargado, $antesEnc), '1k el encargado (encendido): ORGANIZATION_ADMINISTRATOR, nombra la organización y nada cambia', $r['code'] . ' · ' . $r['message']);
        $check(OrganizationMapper::grantsAdministratorPermissions($encargado, new OrganizationMapper($orgA)), '1k.1 CANARIO: el encargado general recibe los permisos de encargado');
        OrganizationsRoutes::swapEnabledForTesting(false);
        $check(OrganizationMapper::administeredBy($encargado) === [], '1l.0 apagado, administeredBy() no lee la tabla: ninguna');
        $r = UserTypeChange::change($encargado, UsersModel::TYPE_USER_ADMIN_GRAL, null, $rootActor);
        $check($r['success'] && (int) $fila($encargado)['type'] === UsersModel::TYPE_USER_ADMIN_GRAL, '1l apagado, el encargado no se mira: el cambio pasa', $r['code']);
        OrganizationsRoutes::swapEnabledForTesting(true);
        $check(!OrganizationMapper::grantsAdministratorPermissions($encargado, new OrganizationMapper($orgA)), '1m DISCRIMINANTE (red de 1a): ya administrador general, grantsAdministratorPermissions() no le da los permisos de encargado');

        //──── 2. El cambio entero ───────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[2] El cambio entero (en proceso)');
        $sinOrg = $crearUsuario('sin-org', UsersModel::TYPE_USER_ADMIN_GRAL, null);
        UsersModel::setMetaValue($sinOrg, 'zzMarca', 'de-admin-general');
        UserSessions::issueToken($sinOrg);
        $antes2 = $fila($sinOrg);
        $check($sesionesAbiertas($sinOrg) === 1 && $antes2['sessionsValidFrom'] === null, '2.0 CANARIO: el usuario tiene una sesión abierta y ninguna revocación');
        $logsAntes = count($registros($sinOrg));
        sleep(1);
        $r = UserTypeChange::change($sinOrg, UsersModel::TYPE_USER_GENERAL, $orgA, $rootActor);
        $despues = $fila($sinOrg);
        $check($r['success'] && (int) $despues['type'] === UsersModel::TYPE_USER_GENERAL && (int) $despues['organization'] === $orgA && $despues['modifiedAt'] !== $antes2['modifiedAt'], '2a con organización: administrador general → general de A, con modifiedAt nuevo', $r['code'] . ' · ' . json_encode($despues));
        $check((int) $despues['status'] === (int) $antes2['status'] && $despues['meta'] === $antes2['meta'], '2a.1 ni el estado ni el meta del usuario cambian (el archivo es una copia)');
        $archivado = UserTypeArchiveMapper::forUser($sinOrg);
        $check(count($archivado) === 1 && $archivado[0]['id'] === $r['archiveID'] && $archivado[0]['fromType'] === UsersModel::TYPE_USER_ADMIN_GRAL && $archivado[0]['toType'] === UsersModel::TYPE_USER_GENERAL && $archivado[0]['archivedBy'] === $rootActor && $archivado[0]['restoredAt'] === null, '2b una fila en user_type_archive, con su origen, su destino y quién', (string) json_encode($archivado));
        $check(($archivado[0]['payload']['meta']['zzMarca'] ?? null) === 'de-admin-general' && array_key_exists('organization', $archivado[0]['payload']) && $archivado[0]['payload']['organization'] === null, '2c el payload guarda el meta entero y la organización que tenía (ninguna)', (string) json_encode($archivado[0]['payload'] ?? null));
        $check(UserProfileMapper::getProfile($sinOrg) !== null, '2d el destino lleva perfil (general): existe');
        $check($sesionesAbiertas($sinOrg) === 0 && $cerradasPorTipo($sinOrg) === 1 && $despues['sessionsValidFrom'] !== null, '2e sus sesiones se cierran con el motivo type-changed y la marca de revocación', "abiertas {$sesionesAbiertas($sinOrg)}");
        $logs = $registros($sinOrg);
        $variables = json_decode((string) ($logs[count($logs) - 1]['textMessageVariables'] ?? ''), true);
        $check(count($logs) === $logsAntes + 1 && ($variables['%target%'] ?? null) === "{$prefijo}-sin-org" && ($variables['%username%'] ?? null) === "{$prefijo}-root-actor", '2f el registro de acciones lo anota, con quién y a quién', (string) json_encode($variables));

        $conOrg = $crearUsuario('con-org', UsersModel::TYPE_USER_INSTITUCIONAL, $orgA);
        $r = UserTypeChange::change($conOrg, UsersModel::TYPE_USER_ADMIN_GRAL, $orgA, $rootActor);
        $despues = $fila($conOrg);
        $archivado = UserTypeArchiveMapper::forUser($conOrg);
        $check($r['success'] && (int) $despues['type'] === UsersModel::TYPE_USER_ADMIN_GRAL && $despues['organization'] === null, '2g sin organización: institucional de A → administrador general, organización NULL aunque llegue una', (string) json_encode($despues));
        $check(count($archivado) === 1 && ($archivado[0]['payload']['organization'] ?? null) === $orgA, '2h el payload guarda la organización que tenía (A)', (string) json_encode($archivado));
        OrganizationsRoutes::swapEnabledForTesting(false);
        $r = UserTypeChange::change($conOrg, UsersModel::TYPE_USER_COMUNICACIONES, $orgA, $rootActor);
        $check($r['success'] && (int) $fila($conOrg)['organization'] === OrganizationMapper::INITIAL_ID_GLOBAL && count(UserTypeArchiveMapper::forUser($conOrg)) === 2, '2i apagado: el destino con organización va a la global (-10), llegue lo que llegue; segunda fila de archivo', (string) json_encode($fila($conOrg)));
        $check(UserTypeArchiveMapper::forUser($conOrg)[0]['fromType'] === UsersModel::TYPE_USER_ADMIN_GRAL, '2j forUser() da primero el más reciente');
        OrganizationsRoutes::swapEnabledForTesting(true);

        //──── 3. El camino de fallo ─────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[3] Un fallo tras archivar no deja nada');
        $fallo = $crearUsuario('fallo', UsersModel::TYPE_USER_GENERAL, $orgA);
        UserSessions::issueToken($fallo);
        $antesFallo = $fila($fallo);
        $r = $fallaTrasArchivar::change($fallo, UsersModel::TYPE_USER_ADMIN_GRAL, null, $rootActor);
        $check($r['code'] === UserTypeChange::ERROR && $intacto($fallo, $antesFallo), '3a fallo provocado tras archivar: ERROR, ni el tipo cambiado ni la fila de archivo', $r['code'] . ' · ' . json_encode($fila($fallo)) . ' · archivos ' . $archivos($fallo));
        $check($sesionesAbiertas($fallo) === 1 && count($registros($fallo)) === 0 && ($pdo === null || !$pdo->inTransaction()), '3b ni sesiones cerradas ni registro, y la transacción no queda abierta');

        //──── 4. Por HTTP ───────────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[4] Por HTTP');
        OrganizationsRoutes::swapEnabledForTesting(null);
        if (!$check($base !== '', '4.0 CANARIO: hay base HTTP', $base)) {
            throw new \RuntimeException('Sin base HTTP: lo de HTTP no mide nada.');
        }
        $jwtRoot = UserSessions::issueToken($rootActor);
        $jwtAdmin = UserSessions::issueToken($adminGral);
        $objetivo = $crearUsuario('objetivo', UsersModel::TYPE_USER_INSTITUCIONAL, OrganizationsRoutes::enabled() ? $orgA : OrganizationMapper::INITIAL_ID_GLOBAL);
        $formulario = (string) UsersController::routeName('change-type-form', ['id' => $objetivo]);
        $accion = (string) UsersController::routeName('change-type-request');

        $g = $pedir('GET', $formulario, $jwtRoot);
        $check($g['status'] === 200 && str_contains($g['body'], '?type=' . UsersModel::TYPE_USER_GENERAL) && !str_contains($g['body'], '?type=' . UsersModel::TYPE_USER_INSTITUCIONAL), '4a root: sin ?type=, la lista de tipos destino (sin el actual)', "HTTP {$g['status']}");
        $g = $pedir('GET', $formulario . '?type=' . UsersModel::TYPE_USER_GENERAL, $jwtRoot);
        $check($g['status'] === 200 && str_contains($g['body'], 'data-change-type') && str_contains($g['body'], $camino($accion)) && str_contains($g['body'], 'name="type" value="' . UsersModel::TYPE_USER_GENERAL . '"') && str_contains($g['body'], 'data-change-type-target data-action="') && str_contains($g['body'], 'data-type="' . UsersModel::TYPE_USER_GENERAL . '"'), '4b root: con ?type=, el formulario del destino manda a users-change-type-request con el tipo, y el envoltorio lo dice para un formulario reescrito', "HTTP {$g['status']}");
        //4b.1: el formulario del cambio solo deja editar lo que el POST usa (id, type, organization).
        $anteriorLibxml = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $g['body']);
        libxml_clear_errors();
        libxml_use_internal_errors($anteriorLibxml);
        $xpath = new \DOMXPath($dom);
        $formHallado = ($xpath->query('//*[@data-change-type-target]//form') ?: null)?->item(0);
        $formCambio = $formHallado instanceof \DOMElement ? $formHallado : null;
        //Los elementos del formulario del cambio que casan con la expresión; sin formulario, ninguno.
        $buscar = function (string $expresion) use ($xpath, $formCambio): array {
            $nodos = $formCambio !== null ? $xpath->query($expresion, $formCambio) : false;
            return $nodos === false ? [] : array_values(array_filter(iterator_to_array($nodos), fn($nodo) => $nodo instanceof \DOMElement));
        };
        $controlDe = fn(string $nombre): ?\DOMElement => $buscar('.//*[@name="' . $nombre . '"]')[0] ?? null;
        $estaOculto = function (\DOMElement $nodo) use ($formCambio): bool {
            for ($padre = $nodo->parentNode; $padre instanceof \DOMElement && $padre !== $formCambio; $padre = $padre->parentNode) {
                if ($padre->hasAttribute('hidden')) {
                    return true;
                }
            }
            return false;
        };
        $check($formCambio instanceof \DOMElement, '4b.1 CANARIO: el formulario del cambio de tipo está dentro del envoltorio', "HTTP {$g['status']}");
        $sinDeshabilitar = [];
        foreach (['firstname', 'email', 'username', 'status'] as $nombre) {
            $control = $controlDe($nombre);
            if ($control === null || !$control->hasAttribute('disabled')) {
                $sinDeshabilitar[] = $nombre . ($control === null ? ' (no está)' : '');
            }
        }
        $check($sinDeshabilitar === [], '4b.1 nombre, correo, usuario y estado se enseñan deshabilitados', implode(', ', $sinDeshabilitar));
        $obligatorios = [];
        foreach ($buscar('.//*[@required]') as $nodo) {
            if ($nodo->getAttribute('name') !== 'organization') {
                $obligatorios[] = $nodo->getAttribute('name') !== '' ? $nodo->getAttribute('name') : $nodo->nodeName;
            }
        }
        $check($obligatorios === [], '4b.1 ningún campo obligatorio salvo la organización', implode(', ', $obligatorios));
        $contrasenas = $buscar('.//input[@type="password"]');
        $contrasenasMal = array_filter($contrasenas, fn(\DOMElement $nodo) => !$nodo->hasAttribute('disabled') || !$estaOculto($nodo));
        $check($contrasenas !== [] && $contrasenasMal === [], '4b.1 las contraseñas van ocultas y deshabilitadas', count($contrasenasMal) . ' de ' . count($contrasenas) . ' sin ocultar o sin deshabilitar');
        $campoId = $controlDe('id');
        $campoTipo = $controlDe('type');
        $check($campoId !== null && $campoTipo !== null && !$campoId->hasAttribute('disabled') && !$campoTipo->hasAttribute('disabled'), '4b.1 id y type siguen habilitados: un campo deshabilitado no se envía');
        foreach (['a sí mismo' => (string) UsersController::routeName('change-type-form', ['id' => $rootActor]), 'al de sistema' => (string) UsersController::routeName('change-type-form', ['id' => UsersModel::SYSTEM_USER_ID]), 'a un tipo reservado' => $formulario . '?type=' . UsersModel::TYPE_USER_SYSTEM, 'a su mismo tipo' => $formulario . '?type=' . UsersModel::TYPE_USER_INSTITUCIONAL] as $caso => $url) {
            $g = $pedir('GET', $url, $jwtRoot);
            $check($g['status'] === 404, "4c root: la pantalla {$caso} responde 404", "HTTP {$g['status']}");
        }
        $g = $pedir('GET', $formulario, $jwtAdmin);
        $p = $pedir('POST', $accion, $jwtAdmin, ['id' => $objetivo, 'type' => UsersModel::TYPE_USER_GENERAL, 'organization' => $orgA]);
        $check($g['status'] === 403 && $p['status'] === 403 && (int) $fila($objetivo)['type'] === UsersModel::TYPE_USER_INSTITUCIONAL, '4d un administrador general (no root): 403 en la pantalla y en la petición, y nada cambia', "{$g['status']}/{$p['status']}");
        $e = $pedir('GET', (string) UsersController::routeName('form-edit', ['id' => $objetivo]), $jwtRoot);
        $eAdmin = $pedir('GET', (string) UsersController::routeName('form-edit', ['id' => $objetivo]), $jwtAdmin);
        $check($e['status'] === 200 && str_contains($e['body'], $camino($formulario)) && $eAdmin['status'] === 200 && !str_contains($eAdmin['body'], $camino($formulario)), '4e la edición del usuario enlaza «Cambiar tipo» para root, y no para el administrador general', "{$e['status']}/{$eAdmin['status']}");
        $p = $pedir('POST', $accion, $jwtRoot, ['id' => $rootActor, 'type' => UsersModel::TYPE_USER_ADMIN_GRAL]);
        $check($p['status'] === 403 && ($p['json']['message'] ?? '') === UserTypeChange::message(UserTypeChange::SELF_CHANGE) && (int) $fila($rootActor)['type'] === UsersModel::TYPE_USER_ROOT, '4f root a sí mismo por POST: 403 con su mensaje', "HTTP {$p['status']} · " . mb_substr($p['body'], 0, 200));
        $p = $pedir('POST', $accion, $jwtRoot, ['id' => $objetivo, 'type' => 77]);
        $check($p['status'] === 400 && ($p['json']['success'] ?? null) === false, '4g destino inexistente por POST: 400', "HTTP {$p['status']}");
        $p = $pedir('POST', $accion, $jwtRoot, ['id' => $objetivo, 'type' => UsersModel::TYPE_USER_GENERAL, 'organization' => $orgA]);
        $redir = (string) ($p['json']['values']['redirect_to'] ?? '');
        $logsHttp = $registros($objetivo);
        $check($p['status'] === 200 && ($p['json']['success'] ?? null) === true && $redir !== '' && $camino($redir) === $camino((string) UsersController::routeName('form-edit', ['id' => $objetivo])) && (int) $fila($objetivo)['type'] === UsersModel::TYPE_USER_GENERAL && count(UserTypeArchiveMapper::forUser($objetivo)) === 1, '4h root cambia el tipo por POST: 200, redirige a la edición, tipo cambiado y archivado', "HTTP {$p['status']} · " . mb_substr($p['body'], 0, 300));
        $check(count($logsHttp) === 1 && (int) $logsHttp[0]['createdBy'] === $rootActor, '4i el registro lo firma el root que lo pidió', (string) json_encode($logsHttp));

        //──── 5. Sin la tabla del archivo ───────────────────────────────────────────────────────
        //La costura solo cambia lo que pregunta tableState(): sin la guarda de precheck(), archive() escribiría en la real.
        echoTerminal('');
        echoTerminal('[5] Sin la tabla del archivo');
        $sinTabla = $crearUsuario('sin-tabla', UsersModel::TYPE_USER_GENERAL, OrganizationsRoutes::enabled() ? $orgA : OrganizationMapper::INITIAL_ID_GLOBAL);
        $antesSinTabla = $fila($sinTabla);
        $aviso = SystemAlertRegistry::get('user-type-archive-sin-tabla');
        $avisoSinCostura = $aviso !== null ? SystemAlertRegistry::isActive($aviso) : null;
        $previoUsuario = get_config('current_user');
        $previoGuardado = get_config('pcsphp_current_user_stored');
        $costura = UserTypeArchiveMapper::swapTableForTesting("{$prefijo}-no-existe");
        try {
            $check(UserTypeArchiveMapper::tableState() === false, '5.0 CANARIO: con la costura en una tabla zz- que no existe, tableState() da false');
            $codigo = UserTypeChange::precheck($sinTabla, UsersModel::TYPE_USER_ADMIN_GRAL, $rootActor);
            $check($codigo === UserTypeChange::TABLE_MISSING, '5a precheck() da TABLE_MISSING', (string) $codigo);
            $check(UserTypeChange::precheck($rootActor, UsersModel::TYPE_USER_ADMIN_GRAL, $rootActor) === UserTypeChange::SELF_CHANGE && UserTypeChange::precheck($sinTabla, 77, $rootActor) === UserTypeChange::TYPE_MISSING, '5a.1 las guardas de la petición van antes: a sí mismo sigue dando SELF_CHANGE y un destino inexistente TYPE_MISSING');
            $r = UserTypeChange::change($sinTabla, UsersModel::TYPE_USER_ADMIN_GRAL, null, $rootActor);
            $check($r['code'] === UserTypeChange::TABLE_MISSING && $intacto($sinTabla, $antesSinTabla), '5b change() da TABLE_MISSING y no escribe nada: ni el tipo ni la fila de archivo', $r['code'] . ' · ' . json_encode($fila($sinTabla)) . ' · archivos ' . $archivos($sinTabla));
            $check((UserTypeChange::HTTP_STATUS[UserTypeChange::TABLE_MISSING] ?? null) === 503 && str_contains(UserTypeChange::message(UserTypeChange::TABLE_MISSING), UserTypeArchiveMapper::UPDATE_FILE) && $r['message'] === UserTypeChange::message(UserTypeChange::TABLE_MISSING), '5c HTTP_STATUS lo da en 503 y el mensaje nombra el archivo que falta aplicar', $r['message']);

            //El borde en proceso: por HTTP, Apache es otro proceso y la costura no llega.
            set_config('current_user', (object) ['id' => $rootActor]);
            set_config('pcsphp_current_user_stored', null);
            $peticion = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-user-type-change'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody([
                'id' => (string) $sinTabla,
                'type' => (string) UsersModel::TYPE_USER_ADMIN_GRAL,
            ]);
            $respuesta = (new UsersController())->changeTypeRequest($peticion, new ResponseRoute());
            $cuerpo = json_decode((string) $respuesta->getBody(), true);
            $cuerpo = is_array($cuerpo) ? $cuerpo : [];
            $check($respuesta->getStatusCode() === 503 && ($cuerpo['success'] ?? null) === false && ($cuerpo['message'] ?? null) === UserTypeChange::message(UserTypeChange::TABLE_MISSING) && $intacto($sinTabla, $antesSinTabla), '5d el borde (changeTypeRequest, en proceso): 503 con el mensaje, y nada cambia', $respuesta->getStatusCode() . ' · ' . mb_substr((string) $respuesta->getBody(), 0, 300));

            $check($aviso !== null && SystemAlertRegistry::isActive($aviso), '5e el aviso user-type-archive-sin-tabla se enciende sin la tabla');

            //La pantalla, en proceso; la terminal no trae idiomas ni menús del panel (como UnitTest-ApiKeysScreens).
            $alternativasAntes = get_config('alternatives_url');
            $menusAntes = get_config('menus');
            $rolActual = new \ReflectionProperty(Roles::class, 'currentRole');
            $rolAntes = $rolActual->getValue();
            set_config('alternatives_url', []);
            Roles::setCurrentRole(UsersModel::TYPE_USER_ROOT);
            $silencio = Roles::getSilentMode();
            Roles::setSilentMode(true);
            try {
                include basepath('app/config/menu.php');
            } finally {
                Roles::setSilentMode($silencio);
            }
            foreach (['sin ?type=' => '', 'con ?type=' => 'type=' . UsersModel::TYPE_USER_ADMIN_GRAL] as $caso => $consulta) {
                $pantalla = (new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/zz-prueba-user-type-change' . ($consulta !== '' ? "?{$consulta}" : '')), new Headers(), [], [], (new StreamFactory())->createStream('')))->withAttribute('id', (string) $sinTabla);
                $respuesta = null;
                $lanzo = '';
                $html = '';
                ob_start();
                try {
                    $respuesta = (new UsersController())->changeTypeForm($pantalla, new ResponseRoute());
                } catch (\Throwable $e) {
                    $lanzo = get_class($e) . ': ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine();
                } finally {
                    $html = (string) ob_get_clean();
                }
                $check($respuesta !== null && $respuesta->getStatusCode() === 200 && str_contains($html, 'ui negative message') && str_contains($html, UserTypeChange::message(UserTypeChange::TABLE_MISSING)) && !str_contains($html, 'data-change-type') && !str_contains($html, '?type='), "5h la pantalla sin la tabla ({$caso}): 200 con el mensaje, sin tarjetas ni formulario", ($lanzo !== '' ? $lanzo : ($respuesta?->getStatusCode() . ' · ' . mb_substr(strip_tags($html), 0, 200))));
            }
        } finally {
            UserTypeArchiveMapper::swapTableForTesting($costura);
            if (isset($rolActual)) {
                set_config('alternatives_url', $alternativasAntes ?? null);
                set_config('menus', $menusAntes ?? null);
                $rolActual->setValue(null, $rolAntes ?? null);
            }
            set_config('current_user', $previoUsuario);
            set_config('pcsphp_current_user_stored', $previoGuardado);
        }
        $check(UserTypeArchiveMapper::tableState() === true, '5.1 CANARIO: sin la costura, tableState() da true (la tabla real existe)');
        $check($avisoSinCostura === false && $aviso !== null && !SystemAlertRegistry::isActive($aviso), '5f DISCRIMINANTE: con la tabla, el aviso está apagado (antes y después de la costura)', (string) json_encode($avisoSinCostura));
        $r = UserTypeChange::change($sinTabla, UsersModel::TYPE_USER_ADMIN_GRAL, null, $rootActor);
        $check($r['success'] && (int) $fila($sinTabla)['type'] === UsersModel::TYPE_USER_ADMIN_GRAL && $archivos($sinTabla) === 1, '5g quitada la costura, el mismo cambio pasa y archiva', $r['code']);
    } catch (\Throwable $e) {
        $check(false, 'sin excepciones', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        OrganizationsRoutes::swapEnabledForTesting($interruptor);
        UserTypes::reload();
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        $quedan = null;
        try {
            $soltar = OrganizationMapper::model();
            $soltar->resetAll();
            //RETORNO-IGNORADO: si no soltara, el borrado de usuarios lanzaría y lo diría z0.
            $soltar->update(['modifiedBy' => null])->where(new WhereSegment([WhereItem::like('name', "{$familia}%")]))->execute();
            $buscar = $database->prepare('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?');
            $buscar->execute(["{$familia}%"]);
            $ids = array_map('intval', $buscar->fetchAll(\PDO::FETCH_COLUMN));
            $quedan = 0;
            foreach ($ids as $id) {
                foreach ([
                    'DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?' => [UsersModel::TABLE, (string) $id],
                    'DELETE FROM `' . LogsMapper::TABLE . '` WHERE (referenceSource = ? AND referenceValue = ?) OR createdBy = ?' => [UsersModel::TABLE, (string) $id, $id],
                    'DELETE FROM `' . UserTypeArchiveMapper::TABLE . '` WHERE `user` = ? OR archivedBy = ?' => [$id, $id],
                    'DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?' => [$id],
                    'DELETE FROM `' . UserSessions::TABLE . '` WHERE userID = ?' => [$id],
                    'DELETE FROM `' . LoginAttemptsModel::TABLE . '` WHERE userID = ?' => [$id],
                ] as $sql => $valores) {
                    $database->prepare($sql)->execute($valores);
                }
                foreach (['SELECT COUNT(*) FROM `' . UserSessions::TABLE . '` WHERE userID = ?', 'SELECT COUNT(*) FROM `' . UserTypeArchiveMapper::TABLE . '` WHERE `user` = ? OR archivedBy = ?'] as $sql) {
                    $cuenta = $database->prepare($sql);
                    $cuenta->execute(str_contains($sql, 'archivedBy') ? [$id, $id] : [$id]);
                    $quedan += (int) $cuenta->fetchColumn();
                }
            }
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute(["{$familia}%"]);
            $buscarOrg = $database->prepare('SELECT id FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ?');
            $buscarOrg->execute(["{$familia}%"]);
            foreach (array_map('intval', $buscarOrg->fetchAll(\PDO::FETCH_COLUMN)) as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([OrganizationMapper::TABLE, (string) $id]);
            }
            $database->prepare('DELETE FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ?')->execute(["{$familia}%"]);
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $restos = $database->prepare('SELECT (SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?) + (SELECT COUNT(*) FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ?)');
        $restos->execute(["{$familia}%", "{$familia}%"]);
        $check((int) $restos->fetchColumn() === 0 && $quedan === 0, 'z1 no queda usuario, organización, sesión ni fila de archivo de la prueba');
        $check(OrganizationsRoutes::enabled() === (bool) OrganizationsRoutes::ENABLE, 'z2 el interruptor vuelve a ENABLE');
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Root cambia el tipo de un usuario (H184, fase 2): destino inexistente, reservado, igual o no creable, el usuario de sistema, root a sí mismo, el último root y el encargado de una organización se rechazan sin tocar nada; el cambio con organización y sin ella (y apagado, a la global), el archivo en user_type_archive con su payload y su lectura, las sesiones cerradas con type-changed, el registro y un fallo tras archivar que no deja nada. Por HTTP, la pantalla y la petición con root, 403 a otro tipo y el enlace desde la edición. Sin la tabla del archivo (una costura en tableState()), TABLE_MISSING sin escribir nada, 503 en el borde (en proceso) y el aviso encendido. Siembra zz- y lo retira.')->setEffects([CliActions::EFFECT_DATABASE])->register();
