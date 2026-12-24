<?php

//Editar por la acción lo inexistente o lo eliminado responde 404 sin escribir (H809), en categorías y tipos de documento de
//Formularios; lo vivo se sigue guardando. Por HTTP. Crea usuarios y registros, zz-, y los retira.
//@areas nucleo
//@areas src/app/classes/Forms/
//@areas src/app/classes/Organizations/
//@requires-module Forms\Categories\CategoriesRoutes
//@requires-module Forms\DocumentTypes\DocumentTypesRoutes
//@requires-module Organizations\OrganizationsRoutes

use Forms\Categories\Controllers\CategoriesController;
use Forms\Categories\Mappers\CategoriesMapper;
use Forms\DocumentTypes\Controllers\DocumentTypesController;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;

CliActions::make('unit-tests:core/forms-point-not-found-edit', function ($args) {

    echoTerminal("\e[33m[TEST:FormsPointNotFoundEdit] Editar lo inexistente o lo eliminado responde 404 sin escribir\e[39m");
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

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que la pantalla de respaldos.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $database = (new BaseModel())->getDatabase();
    if (!$check($base !== '' && $database !== null, 'p1 hay una base HTTP para pedir y conexión a la base', $base)) {
        return $balance();
    }

    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $camino = function (string $url) use ($prefijoBase): string {
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $cabeceraToken = SessionToken::headerName();
    $pedir = function (string $ruta, string $jwt, array $post) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($ruta, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($post),
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}", 'X-Requested-With: XMLHttpRequest'],
        ]);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        $body = is_string($body) ? $body : '';
        $datos = json_decode($body, true);
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'data' => is_array($datos) ? $datos : []];
    };
    $resumen = fn (array $r): string => "HTTP {$r['status']} «" . mb_substr((string) ($r['data']['message'] ?? trim(strip_tags($r['body']))), 0, 120) . '»';
    $exito = fn (array $r): bool => $r['status'] === 200 && ($r['data']['success'] ?? null) === true;
    //La huella de la fila entera: si la acción escribió, cambia. Sin fila, «sin-fila».
    $huella = function (string $tabla, int $id) use ($database): string {
        $consulta = $database->prepare("SELECT * FROM `{$tabla}` WHERE id = ?");
        $consulta->execute([$id]);
        $fila = $consulta->fetch(\PDO::FETCH_ASSOC);
        return is_array($fila) ? sha1((string) json_encode($fila)) : 'sin-fila';
    };

    $sello = bin2hex(random_bytes(3));
    $prefijo = "zz-prueba-404-editar-{$sello}";
    $lang = Config::get_default_lang();
    $usuarios = [];
    $filas = [CategoriesMapper::TABLE => [], DocumentTypesMapper::TABLE => []];

    try {
        $u = new UsersModel();
        $u->username = "{$prefijo}-root";
        $u->email = "{$prefijo}-root@example.invalid";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Editar inexistente';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_ROOT;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $rootID = (int) $u->id;
        $usuarios[] = $rootID;
        $root = UserSessions::issueToken($rootID);

        $ahora = date('Y-m-d H:i:s');
        $meta = json_encode(['baseLang' => $lang, 'langData' => new \stdClass]);
        $insertar = function (string $tabla, string $columnaNombre, string $nombre) use ($database, $ahora, $meta, $rootID, &$filas): int {
            $columnas = [$columnaNombre => $nombre, 'folder' => $nombre, 'status' => 1, 'createdAt' => $ahora, 'createdBy' => $rootID, 'meta' => $meta];
            $marcadores = implode(', ', array_fill(0, count($columnas), '?'));
            $database->prepare("INSERT INTO `{$tabla}` (`" . implode('`, `', array_keys($columnas)) . "`) VALUES ({$marcadores})")->execute(array_values($columnas));
            $id = (int) $database->lastInsertId();
            $filas[$tabla][] = $id;
            return $id;
        };

        $modulos = [
            'a' => [
                'titulo' => 'Categorías',
                'clase' => CategoriesController::class,
                'tabla' => CategoriesMapper::TABLE,
                'columna' => 'categoryName',
                //Borrar lo inexistente: el método responde 404 (P380, H489).
                'borrarInexistente' => 404,
            ],
            'b' => [
                'titulo' => 'Tipos de documento',
                'clase' => DocumentTypesController::class,
                'tabla' => DocumentTypesMapper::TABLE,
                'columna' => 'documentTypeName',
                //Su puerta de borrar niega lo inexistente con 403, y se queda así (H809).
                'borrarInexistente' => 403,
            ],
        ];

        foreach ($modulos as $letra => $config) {
            echoTerminal('');
            echoTerminal("[{$letra}] {$config['titulo']}");
            $clase = $config['clase'];
            $tabla = $config['tabla'];
            $columna = $config['columna'];
            $rutaEditar = $camino($clase::routeName('actions-edit', [], true));
            $editar = fn (string $id, string $nombre): array => $pedir($rutaEditar, $root, ['id' => $id, 'lang' => $lang, $columna => $nombre]);
            $borrar = fn (int $id): array => $pedir($camino($clase::routeName('actions-delete', ['id' => $id], true)), $root, ['id' => (string) $id]);

            $viva = $insertar($tabla, $columna, "{$prefijo}-{$letra}-viva");
            $eliminada = $insertar($tabla, $columna, "{$prefijo}-{$letra}-eliminada");
            $inexistente = (int) $database->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM `{$tabla}`")->fetchColumn();

            $antesViva = $huella($tabla, $viva);
            $guardar = $editar((string) $viva, "{$prefijo}-{$letra}-viva-cambiada");
            $check($exito($guardar) && $huella($tabla, $viva) !== $antesViva, "{$letra}1 CONTROL: lo vivo se edita y se guarda", $resumen($guardar));

            $borrado = $borrar($eliminada);
            $check($exito($borrado) && (int) $database->query("SELECT status FROM `{$tabla}` WHERE id = " . $eliminada)->fetchColumn() === 0, "{$letra}2 CANARIO: borrar la deja inactiva (0)", $resumen($borrado));

            $antesEliminada = $huella($tabla, $eliminada);
            $editarNada = $editar((string) $inexistente, "{$prefijo}-{$letra}-nada");
            $editarBorrada = $editar((string) $eliminada, "{$prefijo}-{$letra}-eliminada-cambiada");
            $check($editarNada['status'] === 404 && $huella($tabla, $inexistente) === 'sin-fila', "{$letra}3 DISCRIMINANTE: editar un id inexistente da 404 y no crea fila", $resumen($editarNada));
            $check($editarBorrada['status'] === 404 && $huella($tabla, $eliminada) === $antesEliminada, "{$letra}4 DISCRIMINANTE: editar una eliminada da 404 y la fila no cambia", $resumen($editarBorrada));
            $check(($editarBorrada['data']['message'] ?? null) === ($editarNada['data']['message'] ?? '') && ($editarNada['data']['success'] ?? null) === false, "{$letra}5 y las dos con el mismo mensaje de «no existe», sin éxito", $resumen($editarNada) . ' / eliminada ' . $resumen($editarBorrada));

            $sinID = $editar('-1', "{$prefijo}-{$letra}-menos-uno");
            $check($sinID['status'] === 400, "{$letra}6 CONTROL: editar con id -1 sigue con el 400 de la operación que no casa", $resumen($sinID));

            $borrarNada = $borrar($inexistente);
            $check($borrarNada['status'] === $config['borrarInexistente'], "{$letra}7 CONTROL: borrar un id inexistente da {$config['borrarInexistente']}, como hoy", $resumen($borrarNada));
        }
    } catch (\Throwable $e) {
        $check(false, 'x1 la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            $tablaAprobaciones = 'system_approvals_elements';
            $hayAprobaciones = (int) $database->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$tablaAprobaciones}'")->fetchColumn() > 0;
            foreach (array_merge($filas, [UsersModel::TABLE => $usuarios]) as $tabla => $listaIds) {
                foreach ($listaIds as $id) {
                    if ($hayAprobaciones) {
                        $database->prepare("DELETE FROM `{$tablaAprobaciones}` WHERE referenceTable = ? AND referenceValue = ?")->execute([$tabla, (string) $id]);
                    }
                    if ($tabla !== UsersModel::TABLE) {
                        $database->prepare("DELETE FROM `{$tabla}` WHERE id = ?")->execute([$id]);
                    }
                }
            }
            $referencias = $database->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = '" . UsersModel::TABLE . "' AND REFERENCED_COLUMN_NAME = 'id'")->fetchAll(\PDO::FETCH_NUM);
            foreach ($usuarios as $id) {
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                foreach ($referencias as [$tablaReferencia, $columna]) {
                    $database->prepare("DELETE FROM `{$tablaReferencia}` WHERE `{$columna}` = ?")->execute([$id]);
                }
                $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$id]);
            }
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $quedan = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query('SELECT COUNT(*) FROM `' . CategoriesMapper::TABLE . '` WHERE folder LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query('SELECT COUNT(*) FROM `' . DocumentTypesMapper::TABLE . '` WHERE folder LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z1 no quedan usuarios, categorías ni tipos de la prueba', "quedan {$quedan}");
    }

    return $balance();

})->setDescription('Editar por la acción una categoría o un tipo de documento inexistente o eliminado responde 404 sin escribir; lo vivo se sigue guardando, el -1 y borrar siguen como hoy. Crea usuarios y registros zz-prueba- y los retira.')->setEffects([CliActions::EFFECT_DATABASE])->register();
