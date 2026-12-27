<?php

//Un texto nombra a una sola cuenta: el alta, la edición y la importación no crean cruces, y los que existan se resuelven igual.
//Crea usuarios zz-prueba-idcol-* y los retira en el finally.
//@areas nucleo
//@requires-config type:2

use DataImportExportUtility\Definitions\UsersImportDefinition;
use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\DataTransfer\Import\ImportRunner;
use PiecesPHP\Core\DataTransfer\Source\ArrayRowSource;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\OTPHandler;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\InvalidIdentityUsersAlert;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\OTPSecretsUsersMapper;
use PiecesPHP\UserSystem\ORM\RecoveryPasswordModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserIdentity;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/identity-collisions', function ($args) {

    echoTerminal("\e[33m[TEST:identity-collisions] Un nombre de usuario o un correo nombra a una sola cuenta\e[39m");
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
    $sinError = function (callable $paso) {
        try {
            return ['ok' => true, 'valor' => $paso(), 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'valor' => null, 'error' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200)];
        }
    };

    $database = (new BaseModel())->getDatabase();
    $prefijo = 'zz-prueba-idcol-' . bin2hex(random_bytes(3));
    $ip = '198.51.100.232';
    $ipPrevia = $_SERVER['REMOTE_ADDR'] ?? null;
    $usuarioPrevio = get_config('current_user');
    $guardadoPrevio = get_config('pcsphp_current_user_stored');
    $clave = 'Zz-' . bin2hex(random_bytes(10));
    $claveB = 'Zz-' . bin2hex(random_bytes(10));
    $compartido = "{$prefijo}-compartido@example.com";

    //Coste 4 y no el de producción: password_verify() acepta cualquier coste y en src/app no hay password_needs_rehash(), así que el acceso sigue el mismo camino; solo se ahorra el hash lento.
    //Uno por contraseña: la suite crea muchas cuentas con las mismas dos.
    $hashes = [];
    $hashDe = function (string $contrasena) use (&$hashes): string {
        return $hashes[$contrasena] ??= password_hash($contrasena, \PASSWORD_BCRYPT, ['cost' => 4]);
    };
    $crear = function (string $usuario, string $correo, string $contrasena) use ($database, $hashDe): int {
        $u = new UsersModel();
        $u->username = $usuario;
        $u->email = $correo;
        $u->password = $hashDe($contrasena);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Colision';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_GENERAL;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        return (int) $database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username = ' . $database->quote($usuario))->fetchColumn();
    };
    $peticion = fn (array $cuerpo): RequestRoute => (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-idcol'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody($cuerpo);
    $cuerpoDe = fn ($respuesta): array => (array) json_decode((string) $respuesta->getBody(), true);
    $entrar = function (string $texto, string $contrasena) use ($peticion, $cuerpoDe, $ip): array {
        $_SERVER['REMOTE_ADDR'] = $ip;
        return $cuerpoDe((new UsersController())->login($peticion(['username' => $texto, 'password' => $contrasena, 'overwriteSession' => true]), new ResponseRoute()));
    };
    $comoRaiz = function (): void {
        $raiz = UsersModel::getBy(UsersModel::TYPE_USER_ROOT, 'type');
        set_config('current_user', $raiz);
        set_config('pcsphp_current_user_stored', null);
    };
    $errorLog = rtrim((string) constant('LOG_ERRORS_PATH'), '/\\') . '/error.log.jsonl';
    $ultimasLineas = function (int $desde) use ($errorLog): string {
        clearstatcache();
        $lineas = is_file($errorLog) ? (file($errorLog) ?: []) : [];
        return implode('', array_slice($lineas, $desde));
    };
    $lineasAhora = function () use ($errorLog): int {
        clearstatcache();
        return is_file($errorLog) ? count(file($errorLog) ?: []) : 0;
    };
    //Por el prefijo de la suite, no el de la corrida: también retira lo que dejara una corrida rota.
    $limpiar = function () use ($database, $ip): void {
        $ids = array_map('intval', $database->query('SELECT id FROM `' . UsersModel::TABLE . "` WHERE LOWER(username) LIKE 'zz-prueba-idcol-%' OR LOWER(email) LIKE 'zz-prueba-idcol-%'")->fetchAll(\PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $lista = implode(',', $ids);
            $database->exec('DELETE FROM `' . UserSessions::TABLE . "` WHERE userID IN ({$lista})");
            $database->exec('DELETE FROM `' . LoginAttemptsModel::TABLE . "` WHERE userID IN ({$lista})");
            $database->exec('DELETE FROM `' . OTPSecretsUsersMapper::TABLE . "` WHERE user IN ({$lista})");
            //Los eventos de códigos pedidos y rechazados (TokenEvents) van referidos a la cuenta.
            $database->exec('DELETE FROM `' . LogsMapper::TABLE . '` WHERE referenceSource = ' . $database->quote(UsersModel::TABLE) . " AND referenceValue IN ('" . implode("','", $ids) . "')");
            $database->exec('DELETE FROM `' . UserProfileMapper::TABLE . "` WHERE belongsTo IN ({$lista})");
            try {
                $database->exec('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ' . $database->quote(UsersModel::TABLE) . " AND referenceValue IN ('" . implode("','", $ids) . "')");
            } catch (\Throwable) {
            }
            $database->exec('DELETE FROM `' . UsersModel::TABLE . "` WHERE id IN ({$lista})");
        }
        //Los códigos pedidos y su registro de envíos van por el correo, y se borran aunque no quede ninguna cuenta.
        $database->exec("DELETE FROM `pcsphp_recovery_password` WHERE LOWER(email) LIKE 'zz-prueba-idcol-%'");
        $database->exec("DELETE FROM `pcsphp_tickets_log` WHERE LOWER(email) LIKE 'zz-prueba-idcol-%'");
        $database->exec('DELETE FROM `' . LoginAttemptsModel::TABLE . '` WHERE ip IN (' . $database->quote($ip) . ", '198.51.100.233', '198.51.100.241', '198.51.100.242', '198.51.100.243') OR ip LIKE '198.51.100.1__' OR ip LIKE '198.18.1.%' OR ip LIKE '198.18.2.%' OR ip LIKE '198.18.3.%' OR ip LIKE '198.18.4.%' OR ip LIKE '198.18.5.%' OR ip LIKE '198.18.6.%' OR LOWER(usernameAttempt) LIKE 'zz-prueba-idcol-%'");
    };

    try {
        //Lo que dejara una corrida rota cambiaría las cifras: se retira antes de medir.
        $limpiar();
        //Las cifras se miden por diferencia: la base puede traer coincidencias propias.
        $cifraInicial = InvalidIdentityUsersAlert::collisionCount(true);
        echoTerminal('[B] Lo que ya exista: dos cuentas que un mismo texto nombra');
        //Sembradas por la base, como en una instalación de antes: el usuario de B es el correo de A.
        $a = $crear("{$prefijo}-a", $compartido, $clave);
        $b = $crear($compartido, "{$prefijo}-b@example.com", $claveB);
        $check($a > 0 && $b > $a, 'c1 las dos cuentas existen y A es la más antigua', "A {$a}, B {$b}");

        $antes = $lineasAhora();
        $resuelta = UserIdentity::resolveByIdentifier($compartido);
        $check($resuelta !== null && (int) $resuelta->id === $a, 'b1 el texto compartido resuelve la más antigua (A)', $resuelta !== null ? (string) $resuelta->id : 'null');
        $anotado = $ultimasLineas($antes);
        $check(str_contains($anotado, 'nombra a más de una cuenta') && str_contains($anotado, (string) $a) && str_contains($anotado, (string) $b) && !str_contains($anotado, $compartido), 'b1 y queda anotado con los dos ids, sin el texto', mb_substr($anotado, 0, 200));
        $r = $sinError(fn () => $entrar($compartido, $clave));
        $check($r['ok'] && ($r['valor']['auth'] ?? null) === true, 'b1 el acceso con el texto compartido y la contraseña de A entra', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));
        $r = $sinError(fn () => $entrar($compartido, $claveB));
        $check($r['ok'] && ($r['valor']['auth'] ?? null) !== true, 'b1 con la contraseña de B no entra: el texto es de A', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));
        $recuperacion = (new \PiecesPHP\UserSystem\Controllers\RecoveryPasswordController())->resolveUser($compartido);
        $check($recuperacion !== null && (int) $recuperacion->id === $a, 'b1 la recuperación resuelve la misma cuenta que el acceso (A)');

        //El código de un uso de B no abre A aunque el texto lleve a A.
        $codigoB = (string) random_int(100000, 999999);
        OTPSecretsUsersMapper::setOTP($b, $codigoB, OTPSecretsUsersMapper::METHOD_ONE_USE_CODE, 20);
        $check(OTPHandler::checkValidityOTPForUser($codigoB, $b) && !OTPHandler::checkValidityOTPForUser($codigoB, $a), 'b2 el código de un uso es de su cuenta: vale para B y no para A');
        $r = $sinError(fn () => $entrar($compartido, $codigoB));
        $check($r['ok'] && ($r['valor']['auth'] ?? null) !== true, 'b2 el acceso con el texto compartido y el código de B no entra', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));

        echoTerminal('');
        echoTerminal('[C] La cifra');
        $delta = fn (): int => InvalidIdentityUsersAlert::collisionCount(true) - $cifraInicial;
        $check($delta() === 1, 'c1 la cifra cuenta la coincidencia de A y B (una)', 'diferencia ' . $delta());
        $sistema = UsersModel::getBy(UsersModel::SYSTEM_USER_ID, 'id');
        if (is_object($sistema)) {
            $database->exec('INSERT INTO `' . UsersModel::TABLE . '` (username, email, password, firstname, secondname, firstLastname, secondLastname, type, status, failedAttempts, organization, createdAt, modifiedAt) VALUES (' . implode(',', array_map(fn($v) => $database->quote((string) $v), ["{$prefijo}-sys3", mb_strtoupper((string) $sistema->email), 'x', 'Zz', '', 'Sistema', '', UsersModel::TYPE_USER_GENERAL, UsersModel::STATUS_USER_ACTIVE, 0, OrganizationMapper::INITIAL_ID_GLOBAL])) . ',NOW(),NOW())');
            $check($delta() === 1, 'c2 una cuenta con el correo del usuario de sistema no hace pareja con él: la cifra no sube', 'diferencia ' . $delta());
        } else {
            echoTerminal("   \e[33m[OMITIDA]\e[39m c2: esta instalación no tiene el usuario de sistema.");
        }
        $crear("{$prefijo}-sin-correo-1", '', $clave);
        $crear("{$prefijo}-sin-correo-2", '', $clave);
        $check($delta() === 1, 'c3 dos cuentas sin correo no son una coincidencia: la cifra no sube', 'diferencia ' . $delta());
        $crear("{$prefijo}-yo@example.com", "{$prefijo}-yo@example.com", $clave);
        $check($delta() === 1, 'c6 una cuenta cuyo usuario es su propio correo no coincide consigo misma: la cifra no sube', 'diferencia ' . $delta());
        //Muchas filas con un mismo correo de relleno: la cifra sale de la base, sin traerlas a PHP.
        $relleno = "{$prefijo}-relleno@example.com";
        $hash = $hashDe($clave);
        $valores = [];
        for ($i = 0; $i < 300; $i++) {
            $valores[] = '(' . implode(',', array_map(fn($v) => $database->quote((string) $v), ["{$prefijo}-masa-{$i}", $relleno, $hash, 'Zz', '', 'Masa', '', UsersModel::TYPE_USER_GENERAL, UsersModel::STATUS_USER_ACTIVE, 0, OrganizationMapper::INITIAL_ID_GLOBAL])) . ',NOW(),NOW())';
        }
        $database->exec('INSERT INTO `' . UsersModel::TABLE . '` (username, email, password, firstname, secondname, firstLastname, secondLastname, type, status, failedAttempts, organization, createdAt, modifiedAt) VALUES ' . implode(',', $valores));
        $memoria = memory_get_usage();
        $cifra = InvalidIdentityUsersAlert::collisionCount(true);
        $crecio = memory_get_usage() - $memoria;
        $check($cifra - $cifraInicial >= 300 * 299 / 2 && $crecio < 1048576, 'c4 con 300 cuentas que repiten un correo, la cifra (≥ 44.850) sale sin traer filas a PHP', "cifra {$cifra}, memoria +{$crecio} B");
        $check(count(InvalidIdentityUsersAlert::collisionPairs(100)) === 100, 'c5 la lista se corta en el tope pedido (100)');

        echoTerminal('');
        echoTerminal('[A] No se crean más, en ninguna columna ni con otras mayúsculas');
        //D: su usuario es un correo que no es el correo de nadie, así que solo el cruce entre columnas lo protege.
        $usuarioD = "{$prefijo}-d@example.com";
        $crear($usuarioD, "{$prefijo}-d-real@example.com", $clave);
        $comoRaiz();
        $mensajeUsuario = __(UsersController::LANG_GROUP, 'Ya existe un usuario con ese nombre de usuario.');
        $mensajeCorreo = __(UsersController::LANG_GROUP, 'Ya existe un usuario con ese email.');
        $alta = fn (string $usuario, string $correo): array => $cuerpoDe((new UsersController())->createUserFromRequest($peticion([
            'username' => $usuario, 'email' => $correo, 'password' => $clave, 'password2' => $clave,
            'firstname' => 'Zz', 'first_lastname' => 'Alta', 'type' => (string) UsersModel::TYPE_USER_GENERAL,
            'status' => (string) UsersModel::STATUS_USER_ACTIVE, 'organization' => (string) OrganizationMapper::INITIAL_ID_GLOBAL,
        ]), new ResponseRoute()));
        $r = $sinError(fn () => $alta(mb_strtoupper("{$prefijo}-b@example.com"), "{$prefijo}-a1@example.com"));
        $check($r['ok'] && ($r['valor']['success'] ?? null) !== true && ($r['valor']['message'] ?? '') === $mensajeUsuario, 'a1 alta: un usuario que es el correo de otra cuenta, con mayúsculas → «ya existe»', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
        $r = $sinError(fn () => $alta("{$prefijo}-a2", mb_strtoupper($usuarioD)));
        $check($r['ok'] && ($r['valor']['success'] ?? null) !== true && in_array($r['valor']['message'] ?? '', [$mensajeCorreo], true), 'a2 alta: un correo que es el usuario de otra cuenta, con mayúsculas → «ya existe»', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));

        //El usuario de sistema cuenta: su nombre y su correo no se reutilizan.
        $sistema = UsersModel::getBy(UsersModel::SYSTEM_USER_ID, 'id');
        if (!is_object($sistema)) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m a7: esta instalación no tiene el usuario de sistema.");
        } else {
            foreach ([(string) $sistema->username, mb_strtoupper((string) $sistema->username)] as $nombreSistema) {
                $r = $sinError(fn () => $alta($nombreSistema, "{$prefijo}-sys@example.com"));
                $check($r['ok'] && ($r['valor']['success'] ?? null) !== true && ($r['valor']['message'] ?? '') === $mensajeUsuario, "a7 alta: «{$nombreSistema}», el usuario de sistema → «ya existe»", $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
            }
            $r = $sinError(fn () => $alta("{$prefijo}-sys", (string) $sistema->email));
            $check($r['ok'] && ($r['valor']['success'] ?? null) !== true && ($r['valor']['message'] ?? '') === $mensajeCorreo, 'a7 alta: el correo del usuario de sistema → «ya existe»', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
            $informeSistema = (new ImportRunner())->run(new UsersImportDefinition(), new ArrayRowSource(['username', 'email', 'firstname', 'first_lastname'], [
                [mb_strtoupper((string) $sistema->username), "{$prefijo}-sys1@example.com", 'Zz', 'Importado'],
                ["{$prefijo}-sys2", (string) $sistema->email, 'Zz', 'Importado'],
            ]));
            $erroresSistema = array_map(fn($fila) => implode(' | ', $fila->errors()), $informeSistema->rowResults());
            $check(!$informeSistema->persisted() && str_contains($erroresSistema[0] ?? '', 'ya existe') && str_contains($erroresSistema[1] ?? '', 'ya existe'), 'a7 importación: el usuario y el correo del usuario de sistema → «ya existe»', json_encode($erroresSistema, \JSON_UNESCAPED_UNICODE) ?: '');
        }

        //Lo guardado con mayúsculas antes de la regla también ocupa su nombre: el LOWER es de los dos lados.
        $crear(mb_strtoupper("{$prefijo}-mayus"), "{$prefijo}-mayus@example.com", $clave);
        $check(UserIdentity::identifierTaken("{$prefijo}-mayus"), 'a8 un usuario guardado con mayúsculas ocupa su versión en minúsculas');

        //Recortado, como antes: generate-otp, check-totp y el estado del doble factor encuentran la cuenta con espacios o «\n».
        $conBordes = OTPHandler::getUserDataByUsernameForAccessGates(" {$prefijo}-a\n");
        $check($conBordes !== null && (int) $conBordes->id === $a, 'a9 un identificador con espacio delante y «\\n» detrás encuentra su cuenta en las puertas del código de un uso');

        //Olvidé mi usuario y desbloqueo: el mismo resolutor (mirado en el código, sin comentarios: envía correo).
        $problemas = implode('', array_map(fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all((string) file_get_contents(basepath('app/classes/PiecesPHP/UserSystem/Controllers/UserProblemsController.php')))));
        $check(str_contains($problemas, '$usuario = UserIdentity::resolveByIdentifier((string) $username);') && !preg_match('/\'username\'\s*=>\s*\[\s*\'=\'\s*=>\s*\$username/', $problemas), 'a10 olvidé mi usuario y el desbloqueo resuelven con UserIdentity::resolveByIdentifier()');

        $c = $crear("{$prefijo}-c", "{$prefijo}-c@example.com", $clave);
        $editarCuenta = fn (int $id, string $usuario, string $correo): array => $cuerpoDe((new UsersController())->edit($peticion([
            'id' => $id, 'username' => $usuario, 'email' => $correo, 'firstname' => 'Zz', 'first_lastname' => 'Colision',
            'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL,
        ]), new ResponseRoute()));
        //P442: la pareja de antes (el usuario de B es el correo de A) sigue editándose si no cambia ninguno de los dos.
        $r = $sinError(fn () => $editarCuenta($b, $compartido, "{$prefijo}-b@example.com"));
        $check($r['ok'] && ($r['valor']['success'] ?? null) === true, 'a11 edición: B, de una pareja de antes, guarda sin cambiar usuario ni correo', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
        //Un cambio solo de mayúsculas no puede convertir una pareja de antes en una colisión exacta.
        $parejaA = $crear(mb_strtoupper("{$prefijo}-ana@example.com"), "{$prefijo}-ana-a@example.com", $clave);
        $crear("{$prefijo}-ana-b", "{$prefijo}-ana@example.com", $clave);
        $r = $sinError(fn () => $editarCuenta($parejaA, "{$prefijo}-ana@example.com", "{$prefijo}-ana-a@example.com"));
        $guardadoA12 = (string) $database->query('SELECT username FROM `' . UsersModel::TABLE . '` WHERE id = ' . (int) $parejaA)->fetchColumn();
        $check($r['ok'] && ($r['valor']['success'] ?? null) === true && $guardadoA12 === mb_strtoupper("{$prefijo}-ana@example.com"), 'a12 edición: un usuario que en minúsculas sería el correo exacto de otra cuenta se guarda CONSERVANDO sus mayúsculas (no se vuelve una colisión exacta)', $r['error'] ?: (string) ($r['valor']['message'] ?? '') . " · guardado {$guardadoA12}");
        //Solo mayúsculas y otra cuenta dueña del texto sin mayúsculas: se guarda, conservando lo guardado.
        $otroMayus = mb_strtoupper("{$prefijo}-otro@example.com");
        $crear("{$prefijo}-otro-x", $otroMayus, $clave);
        $y = $crear($otroMayus, "{$prefijo}-otro-y@example.com", $clave);
        $r = $sinError(fn () => $editarCuenta($y, "{$prefijo}-otro@example.com", "{$prefijo}-otro-y@example.com"));
        $guardadoA13 = (string) $database->query('SELECT username FROM `' . UsersModel::TABLE . '` WHERE id = ' . (int) $y)->fetchColumn();
        $check($r['ok'] && ($r['valor']['success'] ?? null) === true && $guardadoA13 === $otroMayus, 'a13 edición: un usuario que solo casa sin mayúsculas con el correo de otra cuenta se guarda conservando lo guardado', $r['error'] ?: (string) ($r['valor']['message'] ?? '') . " · guardado {$guardadoA13}");

        //El usuario de sistema no resuelve por ningún camino, y no tapa a una cuenta real «system» de antes.
        if (is_object($sistema)) {
            $database->exec('INSERT INTO `' . UsersModel::TABLE . '` (username, email, password, firstname, secondname, firstLastname, secondLastname, type, status, failedAttempts, organization, createdAt, modifiedAt) VALUES (' . implode(',', array_map(fn($v) => $database->quote((string) $v), [(string) $sistema->username, "{$prefijo}-realsys@example.com", 'x', 'Zz', '', 'Real', '', UsersModel::TYPE_USER_GENERAL, UsersModel::STATUS_USER_ACTIVE, 0, OrganizationMapper::INITIAL_ID_GLOBAL])) . ',NOW(),NOW())');
            $real = UserIdentity::resolveByIdentifier((string) $sistema->username);
            $check($real !== null && (int) $real->id !== UsersModel::SYSTEM_USER_ID && (string) $real->email === "{$prefijo}-realsys@example.com", 'a14 una cuenta real con el nombre del usuario de sistema resuelve a ella, no al -10');
            //c2 sembró «-sys3» con el correo del usuario de sistema en mayúsculas: sin distinguir mayúsculas (P442) es suyo.
            $porCorreo = UserIdentity::resolveByIdentifier((string) $sistema->email);
            $check($porCorreo !== null && (int) $porCorreo->id !== UsersModel::SYSTEM_USER_ID && (string) $porCorreo->username === "{$prefijo}-sys3", 'a14 el correo del usuario de sistema no resuelve al -10, sino a la cuenta real que lo tiene con mayúsculas (-sys3, de c2)', $porCorreo !== null ? (string) $porCorreo->id . ' ' . $porCorreo->username : 'null');
        } else {
            echoTerminal("   \e[33m[OMITIDA]\e[39m a14: esta instalación no tiene el usuario de sistema.");
        }

        //Los frenos cuentan « v», «\tv» y «v\n» en el mismo contador que «v».
        $victima = "{$prefijo}-victima";
        $_SERVER['REMOTE_ADDR'] = '198.51.100.233';
        OTPRateLimiter::record(OTPRateLimiter::VIA_GENERATE_OTP, $a, " {$victima}", true, 'zz-prueba-idcol envío');
        $check(OTPRateLimiter::sendLimitReached([$victima]), 'a15 un envío pedido como « victima» cuenta en el tope de envíos de «victima»');
        $bordes = [' %s', "\t%s", "%s\n", '  %s', "\t%s "];
        $tope = OTPRateLimiter::config()['maxFailuresPerUser'];
        for ($i = 0; $i < $tope; $i++) {
            OTPRateLimiter::record(OTPRateLimiter::VIA_CHECK_TOTP, null, sprintf($bordes[$i % count($bordes)], $victima), false, 'zz-prueba-idcol fallo');
        }
        $check(OTPRateLimiter::secondsToUnlock($victima, '203.0.113.77') > 0, "a16 {$tope} fallos con variantes de espacios frenan a «victima» desde otra IP (un solo contador)");

        //La recuperación: solo vale el último código no caducado, y nombre y correo comparten un solo contador.
        $v = $crear("{$prefijo}-v", "{$prefijo}-v@example.com", $clave);
        $recuperacion = new class extends \PiecesPHP\UserSystem\Controllers\RecoveryPasswordController {
            public function mailRecoveryPasswordCode(string $code, \stdClass $usuario, bool $onlyCode = false)
            {
                return true;
            }
        };
        //Dos vigentes de hace unos minutos (entre dos pedidos hay al menos 60 s) y el tercero, pedido de verdad.
        //Con la hora de PHP, la misma con la que comparan codeLimitReached() y findValid().
        $sembrarCodigo = function (string $correo, string $codigo, int $minutos) use ($database): void {
            $database->prepare('INSERT INTO `pcsphp_recovery_password` (email, code, created, expired) VALUES (?, ?, ?, ?)')->execute([$correo, $codigo, date('Y-m-d H:i:s', time() - $minutos * 60), date('Y-m-d H:i:s', time() + 86400)]);
        };
        foreach ([3, 2] as $minutos) {
            $sembrarCodigo("{$prefijo}-v@example.com", (string) random_int(100000, 999999), $minutos);
        }
        $recuperacion->requestRecoveryCode("{$prefijo}-v");
        $codigos = $database->query('SELECT code FROM `pcsphp_recovery_password` WHERE email = ' . $database->quote("{$prefijo}-v@example.com") . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $vigentes = array_values(array_filter($codigos, fn ($codigo) => RecoveryPasswordModel::findValid("{$prefijo}-v@example.com", (string) $codigo) !== null));
        $check(count($codigos) === 3 && $vigentes === [end($codigos)], 'a18 tres códigos pedidos: solo vale el último', 'códigos ' . count($codigos) . ', vigentes ' . count($vigentes));
        $w = $crear("{$prefijo}-w", "{$prefijo}-w@example.com", $clave);
        $sembrarCodigo("{$prefijo}-w@example.com", '424242', 3);
        $sinEnvio = new class extends \PiecesPHP\UserSystem\Controllers\RecoveryPasswordController {
            public function mailRecoveryPasswordCode(string $code, \stdClass $usuario, bool $onlyCode = false)
            {
                return false;
            }
        };
        $sinEnvio->requestRecoveryCode("{$prefijo}-w");
        $filasW = fn (): array => $database->query('SELECT code, created, expired FROM `pcsphp_recovery_password` WHERE email = ' . $database->quote("{$prefijo}-w@example.com") . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $tras = $filasW();
        $nuevo = end($tras) ?: [];
        $check(count($tras) === 2 && (string) ($nuevo['code'] ?? '') !== '424242' && ($nuevo['expired'] ?? '') === RecoveryPasswordModel::EXPIRED_UNSENT, 'a18b precondición: el pedido creó el código nuevo y, al fallar su envío, quedó caducado (no borrado)', json_encode($tras) ?: '');
        $check(RecoveryPasswordModel::findValid("{$prefijo}-w@example.com", '424242') !== null && RecoveryPasswordModel::findValid("{$prefijo}-w@example.com", (string) ($nuevo['code'] ?? '')) === null, 'a18b si el envío del código nuevo falla, el anterior sigue valiendo y el nuevo no');
        $sinEnvio->requestRecoveryCode("{$prefijo}-w");
        $check(count($filasW()) === 2, 'a18c con el envío fallando, un segundo pedido inmediato no crea otro código: el caducado sigue contando para la espera entre pedidos');

        $verificar = fn (string $texto): array => [(int) ($respuesta = $recuperacion->verifyCode((new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-idcol'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody(['code' => '000000', 'username' => $texto]), new ResponseRoute(), ['code' => '000000', 'username' => $texto]))->getStatusCode()];
        //Una IP distinta por intento: solo el contador de la cuenta puede frenar (el de IP tiene su propio tope, mayor).
        $check($tope < OTPRateLimiter::config()['maxFailuresPerIP'], 'a19 precondición: el tope por usuario es menor que el de IP');
        $estados = [];
        for ($i = 0; $i < $tope; $i++) {
            $_SERVER['REMOTE_ADDR'] = '198.18.1.' . ($i + 1);
            $estados[] = $verificar($i % 2 === 0 ? "{$prefijo}-v" : "{$prefijo}-v@example.com")[0];
        }
        $_SERVER['REMOTE_ADDR'] = '198.18.1.' . ($tope + 1);
        $sexto = $verificar("{$prefijo}-v@example.com")[0];
        $check(!in_array(429, $estados, true) && $sexto === 429, "a19 {$tope} fallos alternando nombre y correo frenan el siguiente intento (un solo contador, no {$tope} + {$tope})", json_encode([$estados, $sexto]) ?: '');

        //El acceso: una cuenta guardada con mayúsculas acumula sus fallos aunque se guarden normalizados.
        $mayusL = mb_strtoupper("{$prefijo}-mayus-l");
        $l = $crear($mayusL, "{$prefijo}-mayus-l@example.com", $clave);
        for ($i = 0; $i < OTPRateLimiter::config()['loginAccountDistinctIPs']; $i++) {
            $_SERVER['REMOTE_ADDR'] = '198.18.2.' . ($i + 1);
            \PiecesPHP\UserSystem\ORM\LoginAttemptsModel::addLogin($l, $mayusL, false, 'zz-prueba-idcol fallo', [OTPRateLimiter::EXTRA_DATA_VIA => OTPRateLimiter::VIA_LOGIN_PASSWORD]);
        }
        $check(OTPRateLimiter::loginShouldBlockAccount($mayusL), 'a20 una cuenta con mayúsculas guardadas se bloquea por fallos desde varias IP, aunque se guarden normalizados');

        //Contar por cuenta, SOLO en la recuperación: check-totp, por su controlador, anota sin cuenta y frena solo por el nombre tecleado.
        $x = $crear("{$prefijo}-x", "{$prefijo}-x@example.com", $clave);
        //Se llama como sentencia (checkTOTP() declara void) y la respuesta se lee en su fila: la bloqueada va marcada.
        $comprobarTOTP = function (string $texto): void {
            (new \PiecesPHP\UserSystem\Controllers\UserSystemFeaturesController())->checkTOTP((new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-idcol'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody(['username' => $texto, 'totp' => '000000']), new ResponseRoute());
        };
        $respondioSinBloqueo = function (string $texto) use ($database): bool {
            $fila = $database->prepare('SELECT extraData FROM `' . LoginAttemptsModel::TABLE . '` WHERE usernameAttempt = ? AND ip = ? ORDER BY id DESC LIMIT 1');
            $fila->execute([$texto, (string) $_SERVER['REMOTE_ADDR']]);
            $extra = $fila->fetchColumn();
            return is_string($extra) && str_contains($extra, OTPRateLimiter::VIA_CHECK_TOTP) && !str_contains($extra, OTPRateLimiter::EXTRA_DATA_LOCKED);
        };
        for ($i = 0; $i < $tope; $i++) {
            $_SERVER['REMOTE_ADDR'] = '198.18.3.' . ($i + 1);
            $comprobarTOTP("{$prefijo}-x@example.com");
        }
        $filasX = $database->query('SELECT userID FROM `' . LoginAttemptsModel::TABLE . '` WHERE usernameAttempt = ' . $database->quote("{$prefijo}-x@example.com") . " AND ip LIKE '198.18.3.%'")->fetchAll(\PDO::FETCH_COLUMN);
        $check(count($filasX) === $tope && OTPRateLimiter::secondsToUnlock("{$prefijo}-x@example.com", '203.0.113.79') > 0, "a21 canario: check-totp anotó {$tope} fallos con el correo y frenan el correo", (string) count($filasX));
        $check(count(array_filter($filasX, fn ($id) => $id !== null)) === 0, 'a21 check-totp anota sus fallos sin cuenta (userID nulo), como producción');
        $_SERVER['REMOTE_ADDR'] = '198.18.3.' . ($tope + 1);
        $comprobarTOTP("{$prefijo}-x");
        $check($respondioSinBloqueo("{$prefijo}-x"), 'a21 por el controlador, esos fallos con el correo no frenan el nombre de la misma cuenta (no hay oráculo ni bloqueo por correo)');
        //Contraste: fallos anotados CON la cuenta (la recuperación lo hace) tampoco frenan el nombre en check-totp.
        for ($i = 0; $i < $tope; $i++) {
            $_SERVER['REMOTE_ADDR'] = '198.18.3.' . (100 + $i);
            OTPRateLimiter::recordProvisionalFailure(OTPRateLimiter::VIA_RECOVERY_CODE, $x, "{$prefijo}-x@example.com", 'zz-prueba-idcol fallo');
        }
        $check(OTPRateLimiter::secondsToUnlock("{$prefijo}-x", '203.0.113.79', null, $x) > 0, "a21 canario: {$tope} fallos de la recuperación con la cuenta sí frenan a quien cuenta por la cuenta");
        $_SERVER['REMOTE_ADDR'] = '198.18.3.' . (100 + $tope);
        $comprobarTOTP("{$prefijo}-x");
        $check($respondioSinBloqueo("{$prefijo}-x"), 'a21 y check-totp, que no pasa la cuenta al freno, sigue respondiendo al nombre');

        //Ráfaga simulada: el fallo provisional va antes de comparar, así que no se comparan más de maxFailuresPerUser.
        $z = $crear("{$prefijo}-z", "{$prefijo}-z@example.com", $clave);
        $comparan = 0;
        for ($i = 0; $i < $tope + 3; $i++) {
            $_SERVER['REMOTE_ADDR'] = '198.18.4.' . ($i + 1);
            OTPRateLimiter::recordProvisionalFailure(OTPRateLimiter::VIA_RECOVERY_CODE, $z, "{$prefijo}-z", 'zz-prueba-idcol provisional');
            $comparan += OTPRateLimiter::exceedsAfterProvisional("{$prefijo}-z", (string) $_SERVER['REMOTE_ADDR'], $z) ? 0 : 1;
        }
        $check($comparan === $tope, "a22 una ráfaga de " . ($tope + 3) . " intentos intercalados solo compara {$tope}", "compararon {$comparan}");
        $z2 = $crear("{$prefijo}-z2", "{$prefijo}-z2@example.com", $clave);
        for ($i = 0; $i < $tope + 3; $i++) {
            $_SERVER['REMOTE_ADDR'] = '198.18.5.' . ($i + 1);
            OTPRateLimiter::recordProvisionalFailure(OTPRateLimiter::VIA_RECOVERY_CODE, $z2, "{$prefijo}-z2", 'zz-prueba-idcol provisional');
        }
        $check(OTPRateLimiter::exceedsAfterProvisional("{$prefijo}-z2", '198.18.5.250', $z2), 'a22 y si todos se anotan antes de comparar ninguno, ninguno compara');
        $recuperacionCodigo = implode('', array_map(fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all((string) file_get_contents(basepath('app/classes/PiecesPHP/UserSystem/Controllers/RecoveryPasswordController.php')))));
        $todas = function (string $aguja) use ($recuperacionCodigo): array {
            $posiciones = [];
            $desde = 0;
            while (($pos = strpos($recuperacionCodigo, $aguja, $desde)) !== false) {
                $posiciones[] = $pos;
                $desde = $pos + 1;
            }
            return $posiciones;
        };
        //El i-ésimo provisional con la i-ésima comparación, y entre los dos el rechazo de la ráfaga con su return.
        $provisionales = $todas('OTPRateLimiter::recordProvisionalFailure(');
        $comparaciones = $todas('RecoveryPasswordModel::findValid(');
        $rechazos = $todas('if (OTPRateLimiter::exceedsAfterProvisional(');
        $ordenado = count($provisionales) === 2 && count($comparaciones) === 2 && count($rechazos) === 2;
        for ($i = 0; $ordenado && $i < 2; $i++) {
            $retorno = strpos($recuperacionCodigo, 'return OTPRateLimiter::lockedResponse(', $rechazos[$i]);
            $ordenado = $provisionales[$i] < $rechazos[$i] && $retorno !== false && $retorno < $comparaciones[$i] && ($i === 0 || $comparaciones[$i - 1] < $provisionales[$i]);
        }
        $check($ordenado, 'a23 en cada ruta de verificación: el fallo provisional, luego el rechazo de la ráfaga con su return, y solo después la comparación del código (mirado en el código)', json_encode([$provisionales, $rechazos, $comparaciones]) ?: '');

        //Un acierto cierra su intento provisional como éxito: no gasta presupuesto ni sale como fallo en el registro.
        $y = $crear("{$prefijo}-y", "{$prefijo}-y@example.com", $clave);
        $recuperacion->requestRecoveryCode("{$prefijo}-y");
        $codigoY = (string) $database->query('SELECT code FROM `pcsphp_recovery_password` WHERE email = ' . $database->quote("{$prefijo}-y@example.com") . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        for ($i = 0; $i < $tope - 1; $i++) {
            $_SERVER['REMOTE_ADDR'] = '198.18.6.' . ($i + 1);
            OTPRateLimiter::record(OTPRateLimiter::VIA_RECOVERY_CODE, $y, "{$prefijo}-y", false, 'zz-prueba-idcol fallo');
        }
        $_SERVER['REMOTE_ADDR'] = '198.18.6.' . $tope;
        $estadoY = (int) $recuperacion->verifyCode((new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-idcol'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody(['code' => $codigoY, 'username' => "{$prefijo}-y"]), new ResponseRoute(), ['code' => $codigoY, 'username' => "{$prefijo}-y"])->getStatusCode();
        $ultimaY = $database->query('SELECT success, message FROM `' . LoginAttemptsModel::TABLE . '` WHERE userID = ' . (int) $y . " AND ip = '198.18.6.{$tope}' ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC) ?: [];
        $check($codigoY !== '' && $estadoY === 200 && (int) ($ultimaY['success'] ?? 0) === 1 && ($ultimaY['message'] ?? null) === '', 'a24 con el código bueno, la fila de ese intento queda como éxito y sin mensaje', json_encode([$estadoY, $ultimaY]) ?: '');
        $check(OTPRateLimiter::secondsToUnlock("{$prefijo}-y", '203.0.113.80', null, $y) === 0, 'a24 y no gasta presupuesto: ' . ($tope - 1) . ' fallos más el acierto no bloquean la cuenta');
        $entradas = implode('', array_map(fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all((string) file_get_contents(basepath('app/classes/PiecesPHP/UserSystem/Controllers/UserSystemFeaturesController.php')))));
        $check(preg_match_all('/\$username = is_string\(\$username\) \? trim\((?:\$username|mb_scrub\(\$username, \'UTF-8\'\))\) : \'\';/', $entradas) === 3, 'a17 generate-otp, check-totp y el estado del doble factor recortan el nombre al entrar (mirado en el código)');

        $editar = fn (string $usuario, string $correo): array => $cuerpoDe((new UsersController())->edit($peticion([
            'id' => $c, 'username' => $usuario, 'email' => $correo, 'firstname' => 'Zz', 'first_lastname' => 'Colision',
            'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL,
        ]), new ResponseRoute()));
        $r = $sinError(fn () => $editar(mb_strtoupper("{$prefijo}-b@example.com"), "{$prefijo}-c@example.com"));
        $check($r['ok'] && ($r['valor']['success'] ?? null) !== true && str_contains((string) ($r['valor']['message'] ?? ''), 'nombre de usuario'), 'a3 edición: cambiar el usuario al correo de otra cuenta, con mayúsculas → rechazado', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
        $r = $sinError(fn () => $editar("{$prefijo}-c", mb_strtoupper($usuarioD)));
        $check($r['ok'] && ($r['valor']['success'] ?? null) !== true && str_contains((string) ($r['valor']['message'] ?? ''), 'email'), 'a4 edición: cambiar el correo al usuario de otra cuenta, con mayúsculas → rechazado', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
        $r = $sinError(fn () => $editar("{$prefijo}-c", "{$prefijo}-c@example.com"));
        $check($r['ok'] && ($r['valor']['success'] ?? null) === true, 'a5 edición: sin cambiar usuario ni correo, guarda', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));

        $informe = (new ImportRunner())->run(new UsersImportDefinition(), new ArrayRowSource(['username', 'email', 'firstname', 'first_lastname'], [
            [mb_strtoupper("{$prefijo}-b@example.com"), "{$prefijo}-i1@example.com", 'Zz', 'Importado'],
            ["{$prefijo}-i2", mb_strtoupper($usuarioD), 'Zz', 'Importado'],
            ["{$prefijo}-i3@example.com", "{$prefijo}-i4@example.com", 'Zz', 'Importado'],
            ["{$prefijo}-i5", "{$prefijo}-i3@example.com", 'Zz', 'Importado'],
            ["{$prefijo}-i6@example.com", "{$prefijo}-i6@example.com", 'Zz', 'Importado'],
            ["{$prefijo}-i4@example.com", "{$prefijo}-i7@example.com", 'Zz', 'Importado'],
        ]));
        $errores = [];
        foreach ($informe->rowResults() as $fila) {
            $errores[$fila->position()] = implode(' | ', $fila->errors());
        }
        $check(!$informe->persisted(), 'a6 importación: no se guarda nada', json_encode($errores, \JSON_UNESCAPED_UNICODE) ?: '');
        $check(str_contains($errores[1] ?? '', 'Usuario: «') && str_contains($errores[1] ?? '', 'ya existe'), 'a6 importación: un usuario que es el correo de otra cuenta → «ya existe»', $errores[1] ?? '');
        $check(str_contains($errores[2] ?? '', 'Correo: «') && str_contains($errores[2] ?? '', 'ya existe'), 'a6 importación: un correo que es el usuario de otra cuenta → «ya existe»', $errores[2] ?? '');
        $check(($errores[5] ?? '') === '', 'a6 importación: una fila cuyo usuario es su propio correo es válida', $errores[5] ?? '');
        $check(str_contains($errores[6] ?? '', 'Usuario: «') && str_contains($errores[6] ?? '', 'se repite en la fila 4'), 'a6 importación: dentro del archivo, un usuario que es el correo de otra fila → «se repite»', $errores[6] ?? '');
        $check(str_contains($errores[4] ?? '', 'se repite en la fila 4'), 'a6 importación: dentro del archivo, un correo que es el usuario de otra fila → «se repite»', $errores[4] ?? '');

        echoTerminal('');
        echoTerminal('[m] P442: el acceso no distingue mayúsculas, y la coincidencia exacta gana');
        //Al final, después de [C]: la pareja de m4 podría contar en la cifra que [C] mide por diferencia.
        //Guardadas con mayúsculas por el mapper, saltando los Parameter, como las cuentas de antes de la regla.
        $m1Usuario = "{$prefijo}-m1";
        $m1Correo = "{$prefijo}-m1@example.com";
        $m1 = $crear(mb_strtoupper($m1Usuario), mb_strtoupper($m1Correo), $clave);
        $r = $sinError(fn () => $entrar($m1Usuario, $clave));
        $check($r['ok'] && ($r['valor']['auth'] ?? null) === true, 'm1 una cuenta guardada con mayúsculas entra escribiendo su usuario en minúsculas', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));
        $r = $sinError(fn () => $entrar($m1Correo, $clave));
        $check($r['ok'] && ($r['valor']['auth'] ?? null) === true, 'm1 y también escribiendo su correo en minúsculas', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));
        $mixto = fn (string $texto): string => implode('', array_map(fn (string $letra, int $i): string => $i % 2 === 0 ? mb_strtoupper($letra) : $letra, mb_str_split($texto), array_keys(mb_str_split($texto))));
        foreach (['mayúsculas' => mb_strtoupper($m1Usuario), 'minúsculas' => $m1Usuario, 'mezclado' => $mixto($m1Usuario), 'correo mezclado' => $mixto($m1Correo)] as $como => $texto) {
            $hallada = UserIdentity::resolveByIdentifier($texto);
            $check($hallada !== null && (int) $hallada->id === $m1, "m2 resolveByIdentifier encuentra la cuenta con el texto en {$como}", $hallada !== null ? (string) $hallada->id : 'null');
        }
        $recuperada = (new \PiecesPHP\UserSystem\Controllers\RecoveryPasswordController())->resolveUser($m1Usuario);
        $check($recuperada !== null && (int) $recuperada->id === $m1, 'm3 la recuperación resuelve esa cuenta con el texto en minúsculas', $recuperada !== null ? (string) $recuperada->id : 'null');

        //Una pareja que solo se distingue por las mayúsculas: la antigua con mayúsculas, la nueva en minúsculas.
        $m4Texto = "{$prefijo}-m4";
        $m4Antigua = $crear(mb_strtoupper($m4Texto), "{$prefijo}-m4-antigua@example.com", $clave);
        $m4Nueva = $crear($m4Texto, "{$prefijo}-m4-nueva@example.com", $claveB);
        $check($m4Antigua > 0 && $m4Nueva > $m4Antigua, 'm4 precondición: las dos cuentas existen y la de mayúsculas es la más antigua', "antigua {$m4Antigua}, nueva {$m4Nueva}");
        $hallada = UserIdentity::resolveByIdentifier($m4Texto);
        $check($hallada !== null && (int) $hallada->id === $m4Nueva, 'm4 DISCRIMINANTE: el texto en minúsculas resuelve la NUEVA, que coincide exacta', $hallada !== null ? (string) $hallada->id : 'null');
        $hallada = UserIdentity::resolveByIdentifier(mb_strtoupper($m4Texto));
        $check($hallada !== null && (int) $hallada->id === $m4Antigua, 'm4 el texto en mayúsculas resuelve la ANTIGUA, que coincide exacta', $hallada !== null ? (string) $hallada->id : 'null');
        //Un suave se anota una vez por corrida (lo escribió b1) y sus repeticiones solo suben su contador (ADR 0060).
        $claveSuave = null;
        clearstatcache();
        foreach (array_reverse(is_file($errorLog) ? (file($errorLog) ?: []) : []) as $linea) {
            $entrada = json_decode($linea, true);
            if (is_array($entrada) && str_contains((string) ($entrada['message'] ?? ''), 'nombra a más de una cuenta') && is_string($entrada['softKey'] ?? null)) {
                $claveSuave = $entrada['softKey'];
                break;
            }
        }
        $repeticiones = fn (): int => $claveSuave === null ? -1 : (int) (\PiecesPHP\Core\CustomErrorsHandlers\GenericHandler::softCounter((string) constant('LOG_ERRORS_PATH'), $claveSuave)['count'] ?? -1);
        $repeticionesAntes = $repeticiones();
        $m4Mixto = 'Zz' . mb_substr($m4Texto, 2);
        $hallada = UserIdentity::resolveByIdentifier($m4Mixto);
        $check($hallada !== null && (int) $hallada->id === $m4Antigua, 'm4 un texto mezclado, sin coincidencia exacta, resuelve la más antigua', $hallada !== null ? (string) $hallada->id : 'null');
        $check($claveSuave !== null && $repeticionesAntes > 0 && $repeticiones() === $repeticionesAntes + 1, 'm4 y queda anotado: la anotación de b1 suma una repetición', "clave {$claveSuave}, {$repeticionesAntes} → " . $repeticiones());
        //Lo que llega a login tras su mb_strtolower: la cuenta es la nueva.
        $r = $sinError(fn () => $entrar($m4Texto, $claveB));
        $check($r['ok'] && ($r['valor']['auth'] ?? null) === true, 'm5 DISCRIMINANTE: el acceso con el texto de la pareja entra con la contraseña de la NUEVA', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));
        $r = $sinError(fn () => $entrar($m4Texto, $clave));
        $check($r['ok'] && ($r['valor']['auth'] ?? null) !== true, 'm5 y con la de la antigua no entra', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));

        //Sin m6-m7, guardar la nueva de una pareja por mayúsculas le quitaría a la antigua el texto en minúsculas.
        $comoRaiz();
        $usuarioDe = fn (int $id): string => (string) $database->query('SELECT username FROM `' . UsersModel::TABLE . '` WHERE id = ' . $id)->fetchColumn();
        $correoDe = fn (int $id): string => (string) $database->query('SELECT email FROM `' . UsersModel::TABLE . '` WHERE id = ' . $id)->fetchColumn();
        $m6Texto = "{$prefijo}-m6";
        $m6A = $crear(mb_strtoupper($m6Texto), "{$prefijo}-m6-a@example.com", $clave);
        $m6C = $crear('Zz' . mb_substr($m6Texto, 2), "{$prefijo}-m6-c@example.com", $claveB);
        $r = $sinError(fn () => $editarCuenta($m6C, 'Zz' . mb_substr($m6Texto, 2), "{$prefijo}-m6-c@example.com"));
        $hallada = UserIdentity::resolveByIdentifier($m6Texto);
        $check($r['ok'] && ($r['valor']['success'] ?? null) === true, 'm6 editar la nueva de una pareja por mayúsculas, con su mismo usuario, responde success', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
        $check($usuarioDe($m6C) === 'Zz' . mb_substr($m6Texto, 2), 'm6 DISCRIMINANTE: conserva su usuario «Zz-…» tal cual, sin pasarlo a minúsculas', $usuarioDe($m6C));
        $check($hallada !== null && (int) $hallada->id === $m6A, 'm6 DISCRIMINANTE: el texto en minúsculas sigue resolviendo la antigua (A)', $hallada !== null ? (string) $hallada->id : 'null');

        $m7Correo = "{$prefijo}-m7@example.com";
        $m7A = $crear("{$prefijo}-m7-a", mb_strtoupper($m7Correo), $clave);
        $m7C = $crear("{$prefijo}-m7-c", 'Zz' . mb_substr($m7Correo, 2), $claveB);
        $r = $sinError(fn () => $editarCuenta($m7C, "{$prefijo}-m7-c", 'Zz' . mb_substr($m7Correo, 2)));
        $hallada = UserIdentity::resolveByIdentifier($m7Correo);
        $check($r['ok'] && ($r['valor']['success'] ?? null) === true, 'm7 lo mismo con el correo: editar la nueva con su mismo correo responde success', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
        $check($correoDe($m7C) === 'Zz' . mb_substr($m7Correo, 2), 'm7 DISCRIMINANTE: conserva su correo «Zz-…» tal cual', $correoDe($m7C));
        $check($hallada !== null && (int) $hallada->id === $m7A, 'm7 DISCRIMINANTE: el correo en minúsculas sigue resolviendo la antigua (A)', $hallada !== null ? (string) $hallada->id : 'null');

        $m8Texto = "{$prefijo}-m8-sola";
        $m8 = $crear(mb_strtoupper($m8Texto), "{$prefijo}-m8@example.com", $clave);
        $r = $sinError(fn () => $editarCuenta($m8, mb_strtoupper($m8Texto), "{$prefijo}-m8@example.com"));
        $check($r['ok'] && ($r['valor']['success'] ?? null) === true && $usuarioDe($m8) === $m8Texto, 'm8 una cuenta antigua sin pareja, editada con su usuario, queda en minúsculas', ($r['error'] ?: (string) ($r['valor']['message'] ?? '')) . ' · ' . $usuarioDe($m8));
        $r = $sinError(fn () => $entrar($m8Texto, $clave));
        $check($r['ok'] && ($r['valor']['auth'] ?? null) === true, 'm8 y entra con el texto en minúsculas', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));

        //Fuera de ASCII LOWER() de la base y mb_strtolower() difieren (medido: «İ» da «i» y «i̇»); el texto tal cual la encuentra.
        $m9Texto = "{$prefijo}-m9-İ";
        $m9 = $crear($m9Texto, "{$prefijo}-m9@example.com", $clave);
        $hallada = UserIdentity::resolveByIdentifier($m9Texto);
        $check($hallada !== null && (int) $hallada->id === $m9, 'm9 DISCRIMINANTE: una cuenta antigua con «İ» en el usuario se resuelve escribiéndolo tal cual', $hallada !== null ? (string) $hallada->id : 'null');

        //Los duplicados se miran sobre el valor final: con lo guardado conservado, la antigua de «ZZ-…»/«zz-…» sigue
        //guardándose, y dos «ZZ-…» exactas reciben su «ya existe» (sin esto: un error interno con el usuario, nada con el correo).
        $sembrar = function (string $usuario, string $correo) use ($database, $clave, $hashDe): int {
            $database->prepare('INSERT INTO `' . UsersModel::TABLE . '` (username, email, password, firstname, secondname, firstLastname, secondLastname, type, status, failedAttempts, organization, createdAt, modifiedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())')
                ->execute([$usuario, $correo, $hashDe($clave), 'Zz', '', 'Colision', '', UsersModel::TYPE_USER_GENERAL, UsersModel::STATUS_USER_ACTIVE, 0, OrganizationMapper::INITIAL_ID_GLOBAL]);
            return (int) $database->lastInsertId();
        };
        $casos = [
            'usuario' => fn (string $n): array => [mb_strtoupper("{$prefijo}-{$n}"), "{$prefijo}-{$n}-x@example.com", $n],
            'correo' => fn (string $n): array => ["{$prefijo}-{$n}-x", mb_strtoupper("{$prefijo}-{$n}@example.com"), $n],
        ];
        foreach ($casos as $columna => $datos) {
            $leer = $columna === 'usuario' ? $usuarioDe : $correoDe;
            $mensaje = $columna === 'usuario' ? $mensajeUsuario : $mensajeCorreo;
            //m10: la antigua con mayúsculas y otra con la minúscula EXACTA en la misma columna.
            [$u10, $c10] = $datos("m10{$columna[0]}");
            $antigua = $sembrar($u10, $c10);
            $columna === 'usuario' ? $sembrar(mb_strtolower($u10), "{$prefijo}-m10u-y@example.com") : $sembrar("{$prefijo}-m10c-y", mb_strtolower($c10));
            $r = $sinError(fn () => $editarCuenta($antigua, $u10, $c10));
            $guardado = $leer($antigua);
            $esperado = $columna === 'usuario' ? $u10 : $c10;
            $check($r['ok'] && ($r['valor']['success'] ?? null) === true && $guardado === $esperado, "m10 DISCRIMINANTE ({$columna}): la antigua de una pareja con la minúscula exacta en la misma columna se guarda y conserva sus mayúsculas", ($r['error'] ?: (string) ($r['valor']['message'] ?? '')) . " · guardado {$guardado}");
            //m11: dos exactas con mayúsculas (de antes de que save() lo vetara).
            [$u11, $c11] = $datos("m11{$columna[0]}");
            $primera = $sembrar($u11, $c11);
            $columna === 'usuario' ? $sembrar($u11, "{$prefijo}-m11u-y@example.com") : $sembrar("{$prefijo}-m11c-y", $c11);
            $r = $sinError(fn () => $editarCuenta($primera, $u11, $c11));
            $check($r['ok'] && ($r['valor']['success'] ?? null) !== true && ($r['valor']['message'] ?? '') === $mensaje, "m11 DISCRIMINANTE ({$columna}): editar una de dos cuentas con el mismo texto exacto responde «ya existe», no el error genérico", $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
        }
    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        set_config('current_user', $usuarioPrevio);
        set_config('pcsphp_current_user_stored', $guardadoPrevio);
        if ($ipPrevia === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $ipPrevia;
        }
        $limpieza = $sinError($limpiar);
        $quedan = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . "` WHERE LOWER(username) LIKE 'zz-prueba-idcol-%' OR LOWER(email) LIKE 'zz-prueba-idcol-%'")->fetchColumn();
        $check($limpieza['ok'] && $quedan === 0, 'z1 no queda ningún usuario zz-prueba-idcol-*', $limpieza['error'] ?: "quedan {$quedan}");
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Un nombre de usuario o un correo nombra a una sola cuenta: el alta, la edición y la importación rechazan el cruce entre columnas y mayúsculas; el acceso, la recuperación y el código de un uso resuelven sin distinguir mayúsculas, con la coincidencia exacta y si no la más antigua, y lo anotan; la cifra de los pares.')->setEffects([CliActions::EFFECT_DATABASE])->register();
