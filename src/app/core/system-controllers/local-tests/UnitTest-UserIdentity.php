<?php

//P427 (d): el nombre de usuario y el correo, solo con caracteres válidos al crearse o al cambiar; los de antes se
//respetan mientras no cambien y los cuenta un aviso de root. Por HTTP. Crea usuarios zz-agente-jpy- y los retira.
//@areas nucleo
//@requires-config type:2

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\InvalidIdentityUsersAlert;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserIdentity;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/user-identity', function ($args) {

    echoTerminal("\e[33m[TEST:UserIdentity] El nombre de usuario y el correo, solo con caracteres válidos\e[39m");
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

    echoTerminal('[1] La regla, en memoria');
    $check(UserIdentity::usernameIsValid('zz-agente.ok_1+a@b') && !UserIdentity::usernameIsValid('zz agente') && !UserIdentity::usernameIsValid('zz<b>') && !UserIdentity::usernameIsValid('zz"x') && !UserIdentity::usernameIsValid('ab') && !UserIdentity::usernameIsValid('añoño'),
        '1a el nombre de usuario: letras sin tildes, números y . _ @ + -, al menos 3');
    $check(UserIdentity::emailIsValid('zz-agente@example.com') && filter_var('"zz<b>"@example.com', \FILTER_VALIDATE_EMAIL) !== false && !UserIdentity::emailIsValid('"zz<b>"@example.com') && !UserIdentity::emailIsValid('zz agente@example.com') && !UserIdentity::emailIsValid('zz@localhost'),
        '1b DISCRIMINANTE: el correo que FILTER_VALIDATE_EMAIL acepta entre comillas con «<» no vale; uno normal, sí');

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que la recomprobación de editar.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    if (!$check($base !== '', 'c1 hay una base HTTP para pedir', $base)) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $camino = function (string $sufijo) use ($prefijoBase): string {
        $url = UsersController::routeName($sufijo, [], true);
        $url = '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
        return $prefijoBase !== '' && str_starts_with($url, $prefijoBase) ? substr($url, strlen($prefijoBase)) : $url;
    };
    $cabeceraToken = SessionToken::headerName();
    $pedir = function (string $ruta, string $jwt, array $campos) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . $ruta,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($campos),
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}", 'X-Requested-With: XMLHttpRequest'],
        ]);
        $body = curl_exec($handle);
        $datos = is_string($body) ? json_decode($body, true) : null;
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'datos' => is_array($datos) ? $datos : [], 'body' => is_string($body) ? $body : ''];
    };
    $resumen = fn (array $r): string => "HTTP {$r['status']} · " . mb_substr(preg_replace('/\s+/', ' ', $r['body']) ?? '', 0, 160);

    $database = (new BaseModel())->getDatabase();
    $prefijo = 'zz-agente-jpy-' . bin2hex(random_bytes(3));
    $mensajeNombre = 'El nombre de usuario solo admite letras sin tildes, números y los signos . _ @ + -, de 3 a 255 caracteres.';
    $mensajeCorreo = 'El correo no es válido: sin comillas, espacios ni los signos < y >.';
    $crear = function (string $usuario, string $correo, int $tipo) use ($database): int {
        $database->prepare('INSERT INTO `' . UsersModel::TABLE . '` (username, email, password, firstname, secondname, firstLastname, secondLastname, type, status, failedAttempts, organization, createdAt, modifiedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, NOW(), NOW())')
            ->execute([$usuario, $correo, password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT), 'Zz', '', 'Identidad', '', $tipo, UsersModel::STATUS_USER_ACTIVE, OrganizationMapper::INITIAL_ID_GLOBAL]);
        return (int) $database->lastInsertId();
    };
    $alta = fn (string $usuario, string $correo): array => ['username' => $usuario, 'email' => $correo, 'password' => 'Zz-clave-1234', 'password2' => 'Zz-clave-1234', 'firstname' => 'Zz', 'first_lastname' => 'Identidad', 'type' => UsersModel::TYPE_USER_GENERAL, 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL];
    $fila = function (int $id) use ($database): array {
        $st = $database->prepare('SELECT username, email FROM `' . UsersModel::TABLE . '` WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: [];
    };

    try {
        $root = $crear("{$prefijo}-root", "{$prefijo}-root@example.com", UsersModel::TYPE_USER_ROOT);
        $jwt = UserSessions::issueToken($root);
        $avisoAntes = InvalidIdentityUsersAlert::count(true);

        echoTerminal('');
        echoTerminal('[2] Al crear, por HTTP');
        $r = $pedir($camino('register-request'), $jwt, $alta("{$prefijo} <b>", "{$prefijo}-a@example.com"));
        $check($r['status'] === 200 && ($r['datos']['success'] ?? null) !== true && ($r['datos']['message'] ?? null) === $mensajeNombre, '2a un nombre de usuario con espacio y «<» → el mensaje, no se crea', $resumen($r));
        $r = $pedir($camino('register-request'), $jwt, $alta("{$prefijo}-b", "\"{$prefijo}<b>\"@example.com"));
        $check($r['status'] === 200 && ($r['datos']['success'] ?? null) !== true && ($r['datos']['message'] ?? null) === $mensajeCorreo, '2b DISCRIMINANTE: un correo entre comillas con «<», que FILTER_VALIDATE_EMAIL acepta → el mensaje, no se crea', $resumen($r));
        $creados = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo} %") . ' OR email LIKE ' . $database->quote("%{$prefijo}<b>%"))->fetchColumn();
        $check($creados === 0, '2c ninguno de los dos llegó a la base', "filas {$creados}");
        $r = $pedir($camino('register-request'), $jwt, $alta("{$prefijo}-ok", "{$prefijo}-ok@example.com"));
        $check($r['status'] === 200 && ($r['datos']['success'] ?? null) === true, '2d uno válido se crea', $resumen($r));

        echoTerminal('');
        echoTerminal('[3] Al editar');
        //De antes de la regla: se crea por la base, como estaría en una instalación vieja.
        $viejo = $crear("{$prefijo}-viejo<b>", "{$prefijo}-viejo@localhost", UsersModel::TYPE_USER_GENERAL);
        $check(InvalidIdentityUsersAlert::count(true) === $avisoAntes + 1, '3a el aviso de root lo cuenta (uno más)', 'antes ' . $avisoAntes . ', ahora ' . InvalidIdentityUsersAlert::count(true));
        //H576: la misma lista por la terminal (bin/cli invalid-identity-users list=yes), solo con id y nombre de usuario.
        $lista = InvalidIdentityUsersAlert::invalidUsers();
        $check(($lista[$viejo] ?? null) === "{$prefijo}-viejo<b>" && count($lista) === InvalidIdentityUsersAlert::count(true), '3f invalidUsers() lo lista por su id, con su nombre de usuario, y son los que cuenta el aviso', json_encode($lista[$viejo] ?? null) ?: '');
        $check(array_key_exists('terminal-invalid-identity-users', (array) get_routes()), '3g la tarea invalid-identity-users está registrada en la terminal');
        $linea = \Terminal\Tasks\InvalidIdentityUsersTask::line(7, "zz\u{1b}[31m\u{202e}\u{9b}b");
        $check(str_starts_with($linea, '  7 "zz') && preg_match('/[^\x20-\x7E]/', $linea) !== 1, '3h la línea de list=yes solo lleva ASCII imprimible: ni ESC, ni C1, ni bidi', bin2hex($linea));
        $editar = fn (int $id, string $usuario, string $correo, string $nombre): array => ['id' => $id, 'username' => $usuario, 'email' => $correo, 'firstname' => $nombre, 'first_lastname' => 'Identidad', 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL];
        $r = $pedir($camino('edit-request'), $jwt, $editar($viejo, "{$prefijo}-viejo<b>", "{$prefijo}-viejo@localhost", 'Zzcambiado'));
        $check($r['status'] === 200 && ($r['datos']['success'] ?? null) === true, '3b DISCRIMINANTE: el de antes guarda sin cambiar su nombre ni su correo', $resumen($r));
        $antes = $fila($viejo);
        $r = $pedir($camino('edit-request'), $jwt, $editar($viejo, "{$prefijo} otro<i>", "{$prefijo}-viejo@localhost", 'Zz'));
        $check(($r['datos']['success'] ?? null) !== true && ($r['datos']['message'] ?? null) === $mensajeNombre && $fila($viejo) === $antes, '3c si cambia el nombre a otro no válido → el mensaje, y no cambia', $resumen($r));
        $r = $pedir($camino('edit-request'), $jwt, $editar($viejo, "{$prefijo}-viejo<b>", "{$prefijo} nuevo@example.com", 'Zz'));
        $check(($r['datos']['success'] ?? null) !== true && ($r['datos']['message'] ?? null) === $mensajeCorreo && $fila($viejo) === $antes, '3d si cambia el correo a uno no válido → el mensaje, y no cambia', $resumen($r));
        $r = $pedir($camino('edit-request'), $jwt, $editar($viejo, "{$prefijo}-arreglado", "{$prefijo}-arreglado@example.com", 'Zz'));
        $check(($r['datos']['success'] ?? null) === true && InvalidIdentityUsersAlert::count(true) === $avisoAntes, '3e al cambiarlos a válidos guarda, y el aviso vuelve a su cuenta', $resumen($r) . ' · aviso ' . InvalidIdentityUsersAlert::count(true));
    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        echoTerminal('');
        echoTerminal('[z] Limpieza');
        try {
            $ids = $database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote('zz-agente-jpy-%'))->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            }
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute(['zz-agente-jpy-%']);
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $restos = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote('zz-agente-jpy-%'))->fetchColumn();
        $check($restos === 0, 'z1 no queda ninguna fila de la prueba', "quedan {$restos}");
    }

    return $balance();

})->setDescription('P427 (d): el nombre de usuario y el correo solo con caracteres válidos al crearse o al cambiar; los de antes se respetan sin cambiar y los cuenta el aviso de root. Por HTTP.')->setEffects([CliActions::EFFECT_DATABASE])->register();
