<?php

/**
 * @pcsphp-config framework
 * Qué conviene editar aquí: nada: es un instrumento de bin/navegador, que viaja con él para el censo de un clon.
 */

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Terminal\Seeding\SeedPlanner;

CliActions::make('walk-login-attempts', function ($args) {

    $prefijo = 'zz-agente-';
    //Los intentos de prueba que se podan: los de sus usuarios y, sin usuario (uno que no existe), los de su nombre escrito.
    //Solo estos dos prefijos y solo por encima de la marca: lo de debajo no es de la pasada.
    $prefijosIntentos = ['zz-agente-', 'zz-siembra-'];
    $condicionPrefijos = function (string $columna) use ($prefijosIntentos): string {
        return '(' . implode(' OR ', array_fill(0, count($prefijosIntentos), "{$columna} LIKE ?")) . ')';
    };
    $patrones = array_map(fn(string $p): string => "{$p}%", $prefijosIntentos);
    $sqlIntentos = 'SELECT la.id FROM login_attempts la LEFT JOIN `' . UsersModel::TABLE . '` u ON u.id = la.userID WHERE la.id > ? AND ('
        . '(u.id IS NOT NULL AND ' . $condicionPrefijos('u.username') . ') OR (u.id IS NULL AND ' . $condicionPrefijos('la.usernameAttempt') . ')) ORDER BY la.id';
    if (!SeedPlanner::isLocalInstallation()) {
        echoTerminal("\e[31mPARA: walk-login-attempts solo corre en la instalación LOCAL.\e[39m");
        return ['success' => false, 'message' => 'no es la instalación local'];
    }
    $database = (new BaseModel())->getDatabase();
    if ($database === null) {
        echoTerminal("\e[31mPARA: sin conexión a base de datos.\e[39m");
        return ['success' => false, 'message' => 'sin conexión'];
    }

    if (($args['mark'] ?? '') === 'yes') {
        $marca = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM login_attempts')->fetchColumn();
        $marcaSesiones = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . UserSessionsModel::TABLE . '`')->fetchColumn();
        echoTerminal("walk-login-attempts mark: {$marca}");
        echoTerminal("walk-login-attempts sessions-mark: {$marcaSesiones}");
        return ['success' => true, 'message' => (string) $marca];
    }

    //SOLO LECTURA: lo que hay por encima de la marca, por prefijo y por si la fila tiene usuario.
    if (($args['count'] ?? '') === 'yes') {
        $desde = $args['after-id'] ?? null;
        if (!is_string($desde) || !ctype_digit($desde)) {
            echoTerminal("\e[31mERROR:\e[39m count=yes necesita after-id=<n>.");
            return ['success' => false, 'message' => 'falta after-id'];
        }
        $leer = $database->prepare('SELECT CASE WHEN u.id IS NULL THEN \'sin usuario\' ELSE \'con usuario\' END AS clase, '
            . 'CASE WHEN COALESCE(u.username, la.usernameAttempt) LIKE \'zz-agente-%\' THEN \'zz-agente-\' WHEN COALESCE(u.username, la.usernameAttempt) LIKE \'zz-siembra-%\' THEN \'zz-siembra-\' '
            . 'WHEN COALESCE(u.username, la.usernameAttempt) LIKE \'zz%\' THEN \'otro zz\' ELSE \'sin zz\' END AS prefijo, COUNT(*) AS filas '
            . 'FROM login_attempts la LEFT JOIN `' . UsersModel::TABLE . '` u ON u.id = la.userID WHERE la.id > ? GROUP BY clase, prefijo ORDER BY clase, prefijo');
        $leer->execute([(int) $desde]);
        $total = 0;
        foreach ($leer->fetchAll(\PDO::FETCH_ASSOC) as $fila) {
            echoTerminal("walk-login-attempts count: {$fila['clase']} · {$fila['prefijo']} · {$fila['filas']}");
            $total += (int) $fila['filas'];
        }
        $leer = $database->prepare($sqlIntentos);
        $leer->execute(array_merge([(int) $desde], $patrones, $patrones));
        $podables = count($leer->fetchAll(\PDO::FETCH_COLUMN));
        echoTerminal("walk-login-attempts count: {$total} por encima de {$desde}; prune=yes borraría {$podables}");
        return ['success' => true, 'message' => (string) $podables];
    }

    if (($args['prune'] ?? '') === 'yes') {
        $desde = $args['after-id'] ?? null;
        if (!is_string($desde) || !ctype_digit($desde)) {
            echoTerminal("\e[31mERROR:\e[39m prune=yes necesita after-id=<n> (lo que imprimió mark=yes).");
            return ['success' => false, 'message' => 'falta after-id'];
        }
        $database->beginTransaction();
        try {
            $leer = $database->prepare($sqlIntentos);
            $leer->execute(array_merge([(int) $desde], $patrones, $patrones));
            $ids = array_map('intval', $leer->fetchAll(\PDO::FETCH_COLUMN));
            $borradas = 0;
            if (count($ids) > 0) {
                $borrar = $database->prepare('DELETE FROM login_attempts WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') AND id > ?');
                $borrar->execute(array_merge($ids, [(int) $desde]));
                $borradas = $borrar->rowCount();
            }
            if ($borradas !== count($ids)) {
                throw new \RuntimeException("se iban a borrar " . count($ids) . " y se borraron {$borradas}");
            }
            //Las sesiones que abrió la pasada: borradas, no cerradas, para no dejar una fila por pasada en el historial (H156).
            $sesiones = null;
            $idsSesiones = [];
            $desdeSesiones = $args['sessions-after-id'] ?? null;
            if (is_string($desdeSesiones) && ctype_digit($desdeSesiones)) {
                $tablaSesiones = UserSessionsModel::TABLE;
                $leer = $database->prepare("SELECT s.id FROM `{$tablaSesiones}` s INNER JOIN `" . UsersModel::TABLE . '` u ON u.id = s.userID WHERE s.id > ? AND u.username LIKE ? ORDER BY s.id');
                $leer->execute([(int) $desdeSesiones, "{$prefijo}%"]);
                $idsSesiones = array_map('intval', $leer->fetchAll(\PDO::FETCH_COLUMN));
                $sesiones = 0;
                if (count($idsSesiones) > 0) {
                    $borrar = $database->prepare("DELETE FROM `{$tablaSesiones}` WHERE id IN (" . implode(', ', array_fill(0, count($idsSesiones), '?')) . ') AND id > ?');
                    $borrar->execute(array_merge($idsSesiones, [(int) $desdeSesiones]));
                    $sesiones = $borrar->rowCount();
                }
                if ($sesiones !== count($idsSesiones)) {
                    throw new \RuntimeException("se iban a borrar " . count($idsSesiones) . " sesiones y se borraron {$sesiones}");
                }
            }
            $database->commit();
        } catch (\Throwable $e) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            echoTerminal("\e[31mPARA: no se borró nada: {$e->getMessage()}\e[39m");
            return ['success' => false, 'message' => 'no se borró nada'];
        }
        echoTerminal("login_attempts de esta pasada: {$borradas} borradas" . ($borradas > 0 ? ' (ids ' . implode(', ', $ids) . ')' : ''));
        if ($sesiones !== null) {
            echoTerminal("sesiones de esta pasada: {$sesiones} borradas" . ($sesiones > 0 ? ' (ids ' . implode(', ', $idsSesiones) . ')' : ''));
        }
        return ['success' => true, 'message' => (string) $borradas];
    }

    echoTerminal('Uso: bin/cli walk-login-attempts mark=yes · count=yes after-id=<n> · prune=yes after-id=<n> [sessions-after-id=<n>]');
    return ['success' => false, 'message' => 'sin acción'];

})->setDescription('Los intentos de inicio de sesión del recorrido de capturas: mark=yes imprime el último id; count=yes after-id=<n> cuenta los posteriores por prefijo, sin escribir; prune=yes after-id=<n> borra los posteriores de los usuarios zz-agente- y zz-siembra- y, sin usuario, los de ese nombre escrito, por id y en una transacción; con sessions-after-id=<n>, también las sesiones de los zz-agente-. Solo en local.')->setEffects([CliActions::EFFECT_DATABASE])->register();
