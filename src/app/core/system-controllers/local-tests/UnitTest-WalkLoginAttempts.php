<?php

//Crea cuatro usuarios de prueba (uno sin prefijo zz-, que debe quedar) y sus intentos, y los retira. Viaja con
//bin/navegador, que usa la acción para el censo de un clon.
//@areas nucleo

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;

CliActions::make('unit-tests:core/walk-login-attempts', function ($args) {

    echoTerminal("\e[33m[TEST:WalkLoginAttempts] El recorrido borra sus intentos de inicio de sesión y nada más\e[39m");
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

    $database = (new BaseModel())->getDatabase();
    $cli = escapeshellcmd(basepath('../bin/cli'));
    $aleatorio = bin2hex(random_bytes(3));
    $usuarios = [];
    $filas = [];
    $crearUsuario = function (string $username) use (&$usuarios): int {
        $u = new UsersModel();
        $u->username = $username;
        $u->email = "{$username}@example.invalid";
        //Nadie entra con contraseña: las filas de intentos las escribe la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Prueba';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_GENERAL;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        if (!$u->save()) {
            throw new \RuntimeException("no se pudo crear {$username}");
        }
        $usuarios[] = (int) $u->id;
        return (int) $u->id;
    };
    $intento = function (?int $userID, string $username) use ($database, &$filas): int {
        $statement = $database->prepare('INSERT INTO login_attempts (userID, usernameAttempt, success, ip, ipGroup, date) VALUES (?, ?, 1, ?, ?, ?)');
        $statement->execute([$userID, $username, '127.0.0.1', '127.0.0.1', date('Y-m-d H:i:s')]);
        $id = (int) $database->lastInsertId();
        $filas[] = $id;
        return $id;
    };
    $existe = function (int $id) use ($database): bool {
        $statement = $database->prepare('SELECT COUNT(*) FROM login_attempts WHERE id = ?');
        $statement->execute([$id]);
        return (int) $statement->fetchColumn() === 1;
    };

    try {
        $agente = "zz-agente-prueba-walk-{$aleatorio}";
        $ajeno = "zz-prueba-walk-{$aleatorio}";
        $idAgente = $crearUsuario($agente);
        $idAjeno = $crearUsuario($ajeno);

        echoTerminal('[1] mark');
        $salida = [];
        //RETORNO-IGNORADO: lo que decide es el código de salida y la salida entera, que llegan por referencia.
        exec("{$cli} walk-login-attempts mark=yes 2>&1", $salida, $codigo);
        $marca = null;
        foreach ($salida as $linea) {
            if (preg_match('/walk-login-attempts mark: (\d+)/', $linea, $m) === 1) {
                $marca = (int) $m[1];
            }
        }
        $maximo = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM login_attempts')->fetchColumn();
        $check($codigo === 0 && $marca === $maximo, '1a imprime el último id de login_attempts', var_export($marca, true) . " / {$maximo}");
        echoTerminal(' ');

        echoTerminal('[2] prune tras la marca');
        $delAgente = [$intento($idAgente, $agente), $intento($idAgente, $agente)];
        $delAjeno = $intento($idAjeno, $ajeno);
        $salida = [];
        //RETORNO-IGNORADO: lo que decide es el código de salida y la salida entera, que llegan por referencia.
        exec("{$cli} walk-login-attempts prune=yes after-id=" . (int) $marca . ' 2>&1', $salida, $codigo);
        $linea = implode(' | ', array_filter($salida, fn ($l) => str_contains($l, 'login_attempts de esta pasada')));
        $check($codigo === 0 && !$existe($delAgente[0]) && !$existe($delAgente[1]), '2a borra los dos intentos del usuario del recorrido', $linea);
        $check($existe($delAjeno), '2b deja el del usuario ajeno', $linea);
        $check(str_contains($linea, 'login_attempts de esta pasada: 2 borradas'), '2c y dice cuántas', $linea);
        $check(!str_contains(implode("\n", $salida), $agente), '2d sin el nombre del usuario en la salida');
        echoTerminal(' ');

        echoTerminal('[3] prune alcanza a los sembrados y a los que no existen, solo por encima de la marca');
        $sembrado = "zz-siembra-prueba-walk-{$aleatorio}";
        $sinZz = "prueba-walk-{$aleatorio}";
        $idSembrado = $crearUsuario($sembrado);
        $idSinZz = $crearUsuario($sinZz);
        $casos = [
            'sembrado' => [$idSembrado, $sembrado],
            'agente que no existe' => [null, "zz-agente-noexiste-walk-{$aleatorio}"],
            'sembrado que no existe' => [null, "zz-siembra-noexiste-walk-{$aleatorio}"],
        ];
        $debajo = [];
        foreach ($casos as $nombre => [$id, $escrito]) {
            $debajo[$nombre] = $intento($id, $escrito);
        }
        $salida = [];
        //RETORNO-IGNORADO: lo que decide es el código de salida y la salida entera, que llegan por referencia.
        exec("{$cli} walk-login-attempts mark=yes 2>&1", $salida, $codigo);
        $marca3 = null;
        foreach ($salida as $linea) {
            if (preg_match('/walk-login-attempts mark: (\d+)/', $linea, $m) === 1) {
                $marca3 = (int) $m[1];
            }
        }
        $encima = [];
        foreach ($casos as $nombre => [$id, $escrito]) {
            $encima[$nombre] = $intento($id, $escrito);
        }
        //El usuario decide: sin prefijo zz- no se poda aunque lo escrito empiece por zz-agente-.
        $sinZzEncima = $intento($idSinZz, "zz-agente-escrito-walk-{$aleatorio}");
        $ajenoSinUsuario = $intento(null, "ajeno-walk-{$aleatorio}");
        $salida = [];
        //RETORNO-IGNORADO: lo que decide es el código de salida y la salida entera, que llegan por referencia.
        exec("{$cli} walk-login-attempts count=yes after-id=" . (int) $marca3 . ' 2>&1', $salida, $codigo);
        $lineaCuenta = implode(' | ', array_filter($salida, fn ($l) => str_contains($l, 'prune=yes borraría')));
        $intactas = array_filter(array_merge(array_values($encima), [$sinZzEncima, $ajenoSinUsuario]), $existe);
        $check($codigo === 0 && str_contains($lineaCuenta, 'prune=yes borraría 3'), '3f count=yes dice que la poda borraría 3', $lineaCuenta);
        $check(count($intactas) === 5, '3g y count=yes no borra nada: las 5 filas de encima siguen', count($intactas) . ' de 5');
        $salida = [];
        //RETORNO-IGNORADO: lo que decide es el código de salida y la salida entera, que llegan por referencia.
        exec("{$cli} walk-login-attempts prune=yes after-id=" . (int) $marca3 . ' 2>&1', $salida, $codigo);
        $linea = implode(' | ', array_filter($salida, fn ($l) => str_contains($l, 'login_attempts de esta pasada')));
        foreach ($encima as $nombre => $idEncima) {
            $check($codigo === 0 && !$existe($idEncima), "3a DISCRIMINANTE: por encima de la marca, borra el del {$nombre}", $linea);
        }
        foreach ($debajo as $nombre => $idDebajo) {
            $check($existe($idDebajo), "3b por debajo de la marca, deja el del {$nombre}");
        }
        $check($existe($sinZzEncima), '3c deja el de un usuario sin prefijo zz-, aunque lo escrito empiece por zz-agente-');
        $check($existe($ajenoSinUsuario), '3d deja el de un nombre ajeno sin usuario');
        $check(str_contains($linea, 'login_attempts de esta pasada: 3 borradas'), '3e y dice que fueron 3', $linea);
    } finally {
        foreach ($filas as $id) {
            $database->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$id]);
        }
        foreach ($usuarios as $id) {
            $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
            $database->prepare('DELETE FROM `system_approvals_elements` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
            $database->prepare('DELETE FROM `user_system_profile` WHERE belongsTo = ?')->execute([$id]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$id]);
        }
        $quedan = $database->prepare('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username IN (?, ?, ?, ?)');
        $quedan->execute(["zz-agente-prueba-walk-{$aleatorio}", "zz-prueba-walk-{$aleatorio}", "zz-siembra-prueba-walk-{$aleatorio}", "prueba-walk-{$aleatorio}"]);
        $intentos = 0;
        if (count($filas) > 0) {
            $statement = $database->prepare('SELECT COUNT(*) FROM login_attempts WHERE id IN (' . implode(', ', array_fill(0, count($filas), '?')) . ')');
            $statement->execute($filas);
            $intentos = (int) $statement->fetchColumn();
        }
        $check((int) $quedan->fetchColumn() === 0 && $intentos === 0, 'z1 no queda ni un usuario ni un intento de la prueba');
    }
    echoTerminal(' ');

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('walk-login-attempts: mark imprime el último id y prune borra lo posterior a la marca de los usuarios zz-agente- y zz-siembra- y, sin usuario, lo de ese nombre escrito, sin tocar lo de debajo de la marca ni lo ajeno. Crea cuatro usuarios de prueba y sus intentos, y los retira.')->setEffects([CliActions::EFFECT_DATABASE])->register();
