<?php

//H740 e: el alta pública por API solo da tipos de UserTypes::assignableCodes(); sin ninguno, se niega. En proceso, con un
//user-types.php de juguete en una carpeta temporal propia y el alta en una transacción que se deshace.
//@areas src/app/classes/API/
//@areas nucleo

use API\Controllers\APIController;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/api-register-types', function ($args) {

    echoTerminal("\e[33m[TEST:ApiRegisterTypes] El alta pública por API no da un tipo retirado ni sin rol\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
    };
    $show = fn(mixed $value): string => (string) json_encode($value);

    $general = UsersModel::TYPE_USER_GENERAL;
    $adminOrg = UsersModel::TYPE_USER_ADMIN_ORG;
    $marca = 'zz-prueba-apitipos-' . bin2hex(random_bytes(3));
    $tmpDirectory = sys_get_temp_dir() . '/zz-suite-api-register-types-' . getmypid();
    $tmpFile = $tmpDirectory . '/user-types.php';
    $pdo = UsersModel::model()::getDb(Config::app_db('default')['db']);
    $organizationsBefore = UserTypes::swapOrganizationsForTesting(null);
    UserTypes::swapOrganizationsForTesting($organizationsBefore);

    $useTypes = function (array $data) use ($tmpDirectory, $tmpFile): void {
        if (!is_dir($tmpDirectory) && !mkdir($tmpDirectory, 0700, true)) {
            throw new \RuntimeException("No se pudo crear {$tmpDirectory}");
        }
        if (file_put_contents($tmpFile, "<?php\nreturn " . var_export($data, true) . ";\n") === false) {
            throw new \RuntimeException("No se pudo escribir {$tmpFile}");
        }
        UserTypes::useFiles($tmpFile, $tmpDirectory);
    };
    $peticion = function (array $cuerpo): RequestRoute {
        $peticion = new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-apitipos'), new Headers(), [], [], (new StreamFactory())->createStream(''));
        return $peticion->withAttribute('actionType', 'register')->withParsedBody($cuerpo);
    };
    $usuario = function (string $sufijo) use ($marca): ?\stdClass {
        $modelo = UsersModel::model();
        $modelo->resetAll();
        $modelo->select()->where(['username' => "{$marca}-{$sufijo}@example.com"])->execute();
        $filas = (array) $modelo->result();
        return $filas[0] ?? null;
    };

    try {

        //──── a) Con los tipos de fábrica: el pedido o el general ─────────────────────────────────────
        echoTerminal('[a] Archivo vacío: el 2 siempre; el 12 solo con Organizaciones, y si no, el 2');
        $useTypes(['types' => [], 'retire' => []]);
        UserTypes::swapOrganizationsForTesting(true);
        $a = [APIController::publicSignupAssignableType(null, false), APIController::publicSignupAssignableType((string) $adminOrg, true), APIController::publicSignupAssignableType('1', true)];
        $check($a === [$general, $adminOrg, $general], 'a1 sin retirar nada: el 2 por omisión, el 12 si se pide con Organizaciones, el 1 pedido queda en 2', $show($a));
        UserTypes::swapOrganizationsForTesting(false);
        $check(!in_array($adminOrg, UserTypes::assignableCodes(), true), 'a2 CANARIO: sin Organizaciones el 12 no es asignable', $show(UserTypes::assignableCodes()));
        $a3 = APIController::publicSignupAssignableType((string) $adminOrg, true);
        $check(APIController::publicSignupType((string) $adminOrg, true) === $adminOrg && $a3 === $general, 'a3 DISCRIMINANTE: el 12 sin rol no se da aunque el alta lo pida; queda el 2', $show($a3));

        //──── b) El 2 retirado ────────────────────────────────────────────────────────────────────────
        echoTerminal('[b] retire [2]: el alta no tiene general que dar');
        $useTypes(['types' => [], 'retire' => [$general]]);
        UserTypes::swapOrganizationsForTesting(true);
        $check(UserTypes::errors() === [] && UserTypes::retired() === [$general] && !in_array($general, UserTypes::assignableCodes(), true), 'b0 CANARIO: el 2 está retirado y no es asignable', $show([UserTypes::errors(), UserTypes::retired(), UserTypes::assignableCodes()]));
        $b = [APIController::publicSignupAssignableType(null, false), APIController::publicSignupAssignableType(null, true), APIController::publicSignupAssignableType((string) $general, true), APIController::publicSignupAssignableType((string) $adminOrg, true)];
        $check($b === [null, null, null, $adminOrg], 'b1 DISCRIMINANTE: por omisión o pidiendo el 2, ninguno (se niega); el 12 pedido con Organizaciones, sí', $show($b));
        $check(APIController::publicSignupType(null, false) === $general, 'b2 publicSignupType() sigue diciendo el 2: el aviso de moduleConflicts() no se pierde');
        UserTypes::swapOrganizationsForTesting(false);
        $check(APIController::publicSignupAssignableType((string) $adminOrg, true) === null, 'b3 retire [2] y sin rol el 12: ninguno');

        //──── c) De punta a punta: el alta con el 2 retirado se niega sin crear nada ──────────────────
        echoTerminal('[c] usersActions() con el 2 retirado: responde que no, con el mensaje genérico, y no crea usuario');
        UserTypes::swapOrganizationsForTesting($organizationsBefore);
        $controlador = new class extends APIController {
            protected static function publicSignupEnabled(): bool
            {
                return true;
            }
        };
        $pdo->beginTransaction();
        try {
            $respuesta = $controlador->usersActions($peticion([
                'email' => "{$marca}-c1@example.com",
                'password' => 'zz-Clave-Api-1',
                'passwordConfirm' => 'zz-Clave-Api-1',
                'firstName' => 'Zz',
                'firstLastName' => 'Prueba',
            ]), new ResponseRoute());
            $texto = (string) $respuesta->getBody();
            $cuerpo = json_decode($texto, true);
            $mensaje = is_array($cuerpo) ? (string) ($cuerpo['message'] ?? '') : '';
            $check(is_array($cuerpo) && ($cuerpo['success'] ?? null) === false, 'c1 responde que no', mb_substr($texto, 0, 200));
            $check(preg_match('~ERR-\d{8}-[A-Z0-9]{6}~', $mensaje) === 1 && !str_contains($mensaje, 'retir') && !str_contains($mensaje, 'asignable'), 'c2 con el mensaje genérico y su referencia, sin contar el motivo', mb_substr($mensaje, 0, 200));
            $check($usuario('c1') === null, 'c3 y no crea el usuario');
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $check($usuario('c1') === null, 'c4 la transacción se deshizo: ningún usuario de la prueba');
        $check(OrganizationsRoutes::enabled() === OrganizationsRoutes::ENABLE, 'c5 la suite no cambió el interruptor de Organizaciones');

        //──── d) Crear su organización con el 12 retirado: se niega antes de crearla ───────────────────
        echoTerminal('[d] retire [12] y Organizaciones encendido: crear la organización se niega, sin dejar a un general de encargado');
        if (!OrganizationsRoutes::enabled()) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m d1-d4: esta instalación tiene Organizaciones apagado.");
        } else {
            $useTypes(['types' => [], 'retire' => [$adminOrg]]);
            UserTypes::swapOrganizationsForTesting(null);
            $check(!in_array($adminOrg, UserTypes::assignableCodes(), true) && in_array($general, UserTypes::assignableCodes(), true), 'd0 CANARIO: el 12 retirado y el 2 asignable', $show(UserTypes::assignableCodes()));
            $organizaciones = function () use ($pdo, $marca): int {
                $consulta = $pdo->prepare('SELECT COUNT(*) FROM `organizations_elements` WHERE `name` LIKE ?');
                $consulta->execute(['%' . $marca . '-d%']);
                return (int) $consulta->fetchColumn();
            };
            $pdo->beginTransaction();
            try {
                $respuesta = $controlador->usersActions($peticion([
                    'email' => "{$marca}-d1@example.com",
                    'password' => 'zz-Clave-Api-1',
                    'passwordConfirm' => 'zz-Clave-Api-1',
                    'firstName' => 'Zz',
                    'firstLastName' => 'Prueba',
                    'organizationID' => 'NONE',
                    'organizationName' => "{$marca}-d organización",
                ]), new ResponseRoute());
                $cuerpo = json_decode((string) $respuesta->getBody(), true);
                $check(is_array($cuerpo) && ($cuerpo['success'] ?? null) === false, 'd1 DISCRIMINANTE: responde que no', mb_substr((string) $respuesta->getBody(), 0, 200));
                $check($organizaciones() === 0, 'd2 y no crea la organización');
                $check($usuario('d1') === null, 'd3 ni el usuario');
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
            $check($organizaciones() === 0 && $usuario('d1') === null, 'd4 la transacción se deshizo: nada de la prueba');
        }

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        UserTypes::swapOrganizationsForTesting($organizationsBefore);
        UserTypes::useFiles(null, null);
        $leftovers = array_values(array_filter(glob($tmpDirectory . '/*') ?: [], fn(string $leftover): bool => !unlink($leftover)));
        $removed = $leftovers === [] && (!is_dir($tmpDirectory) || rmdir($tmpDirectory));
        $check($removed && !is_dir($tmpDirectory), 'z1 la carpeta temporal de la suite se borra', $show($leftovers));
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('H740 e: el alta pública por API solo da tipos asignables (UserTypes::assignableCodes()); con el general retirado se niega con el mensaje genérico. En proceso, con un user-types.php de juguete y el alta en una transacción que se deshace.')->setEffects([CliActions::EFFECT_DATABASE])->register();
