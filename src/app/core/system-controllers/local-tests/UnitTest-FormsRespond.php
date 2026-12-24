<?php

//Cada alta y edición de un módulo responde por HTTP con su <form> y la barra común, y un id que no existe da 404 (H787).
//Crea un root efímero zz-agente-frm-* con su sesión, y los borra.
//@areas nucleo

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/forms-respond', function ($args) {

    echoTerminal("\e[33m[TEST:forms-respond] Los formularios de alta y de edición responden con su barra común\e[39m");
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
    //Sin base HTTP o sin conexión, la suite NO CORRE y lo dice como fallo: nunca un verde sin haber pedido nada.
    if (!$check($base !== '', 'NO CORRE si falta: una base HTTP (PCSPHP_WALK_BASE o medido.base de files/dev/permissions-matrix.json)', 'sin base HTTP')) {
        return $balance();
    }
    if (!$check($database instanceof \PDO, 'NO CORRE si falta: la conexión a la base (la sesión root efímera se escribe en ella)', 'sin conexión')) {
        return $balance();
    }

    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $ruta = function (string $nombre, array $parametros = []) use ($prefijoBase): ?string {
        $url = get_route($nombre, $parametros, true);
        if (!is_string($url) || $url === '') {
            return null;
        }
        $path = '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $cabeceraToken = SessionToken::headerName();
    $pedir = function (string $path, ?string $jwt = null, bool $ajax = false) use ($base, $cabeceraToken): array {
        $cabeceras = $jwt !== null ? ["{$cabeceraToken}: {$jwt}"] : [];
        if ($ajax) {
            $cabeceras[] = 'X-Requested-With: XMLHttpRequest';
        }
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $cabeceras,
        ]);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        $body = is_string($body) ? $body : '';
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'error' => curl_error($handle)];
    };
    $sonda = $pedir('/');
    if (!$check($sonda['status'] > 0, 'NO CORRE si falta: el servidor de la base HTTP responde', "{$base}: " . ($sonda['error'] !== '' ? $sonda['error'] : 'sin respuesta'))) {
        return $balance();
    }

    //Las dos formas de los cuadros del panel lateral de la cuenta (topbar.php) llevan su barra común en TODA pantalla del
    //panel: se quitan antes de buscar la del formulario, o cualquier página daría verde.
    $marco = '/<form\b[^>]*\b(?:profile-information-form|user-password-form)\b.*?<\/form>/is';
    $tieneBarra = function (string $html) use ($marco): array {
        $sinMarco = (string) preg_replace($marco, '', $html, -1, $quitadas);
        $conForm = preg_match('/<form\b/i', $sinMarco) === 1;
        $conBarra = preg_match('/\bclass="[^"]*\b(?:form-action-bar|content-form-modal)\b/', $sinMarco) === 1;
        return ['form' => $conForm, 'barra' => $conBarra, 'marco' => (int) $quitadas];
    };
    //El primer id de un listado JSON: la primera lista de filas con `id` numérico, hasta tres niveles.
    $primerId = function (mixed $json, int $nivel = 0) use (&$primerId): ?int {
        if (!is_array($json) || $nivel > 3) {
            return null;
        }
        if (array_is_list($json)) {
            foreach ($json as $fila) {
                if (is_array($fila) && isset($fila['id']) && is_numeric($fila['id']) && (int) $fila['id'] > 0) {
                    return (int) $fila['id'];
                }
            }
        }
        foreach ($json as $valor) {
            $id = $primerId($valor, $nivel + 1);
            if ($id !== null) {
                return $id;
            }
        }
        return null;
    };

    //Las rutas: las registradas, sin las de un módulo apagado (la misma regla que verify-integrity).
    $apagada = new \ReflectionMethod(VerifyIntegrityTask::class, 'offModuleOfRoute');
    $rutas = [];
    $apagadas = [];
    foreach (get_routes() as $nombre => $datos) {
        if (!is_string($nombre) || preg_match('/-forms-(add|edit)$/', $nombre) !== 1) {
            continue;
        }
        if ($apagada->invoke(null, $nombre) !== null) {
            $apagadas[] = $nombre;
            continue;
        }
        $rutas[$nombre] = is_array($datos) ? $datos : [];
    }
    ksort($rutas);
    echoTerminal('INFO: ' . count($rutas) . ' ruta(s) -forms-add|-forms-edit registradas' . ($apagadas !== [] ? '; ' . count($apagadas) . ' de módulos apagados, fuera' : '') . '.');
    if (!$check(count($rutas) > 0, 'CANARIO: hay rutas de formulario que pedir')) {
        return $balance();
    }

    $familia = 'zz-agente-frm-';
    $prefijo = $familia . bin2hex(random_bytes(3));
    $usuarios = [];
    $idioma = (string) get_config('default_lang');

    try {
        $u = new UsersModel();
        $u->username = "{$prefijo}-root";
        $u->email = "{$prefijo}-root@example.com";
        //Aleatoria y solo en memoria.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Prueba';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_ROOT;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios[] = (int) $u->id;
        $jwt = UserSessions::issueToken((int) $u->id);

        echoTerminal('');
        echoTerminal('[a] Alta: 200, con su <form> y la barra común');
        foreach ($rutas as $nombre => $datos) {
            if (!str_ends_with($nombre, '-forms-add')) {
                continue;
            }
            $path = $ruta($nombre);
            if ($path === null) {
                $check(false, "a {$nombre}: se compone su dirección");
                continue;
            }
            $r = $pedir($path, $jwt);
            $visto = $tieneBarra($r['body']);
            $check($r['status'] === 200 && $visto['form'] && $visto['barra'], "a {$nombre}: 200 con <form> y form-action-bar o form-modal", "HTTP {$r['status']} {$path}; form " . var_export($visto['form'], true) . ', barra ' . var_export($visto['barra'], true) . ", marco quitado {$visto['marco']}");
        }

        echoTerminal('');
        echoTerminal('[e] Edición: el primer elemento de su -ajax-all, y un id que no existe da 404');
        foreach ($rutas as $nombre => $datos) {
            if (!str_ends_with($nombre, '-forms-edit')) {
                continue;
            }
            $baseNombre = substr($nombre, 0, -strlen('-forms-edit'));
            $parametros = array_keys(is_array($datos['parameters'] ?? null) ? $datos['parameters'] : []);
            $conIdioma = in_array('lang', $parametros, true) ? ['lang' => $idioma] : [];
            $listado = $ruta("{$baseNombre}-ajax-all");
            $id = null;
            $motivo = "no hay ruta {$baseNombre}-ajax-all";
            if ($listado !== null) {
                $lista = $pedir($listado . '?page=1&per_page=1&perPage=1&status=ANY', $jwt, true);
                $id = $lista['status'] === 200 ? $primerId(json_decode($lista['body'], true)) : null;
                $motivo = $lista['status'] !== 200 ? "{$baseNombre}-ajax-all respondió HTTP {$lista['status']}" : "{$baseNombre}-ajax-all no trae ningún elemento con id";
            }
            if ($id === null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m e {$nombre}: sin dato, omitida ({$motivo}).");
            } else {
                $path = $ruta($nombre, ['id' => $id] + $conIdioma);
                $r = $path !== null ? $pedir($path, $jwt) : ['status' => 0, 'body' => ''];
                $visto = $tieneBarra($r['body']);
                $check($r['status'] === 200 && $visto['form'] && $visto['barra'], "e {$nombre} (id {$id}): 200 con <form> y form-action-bar o form-modal", "HTTP {$r['status']} {$path}; form " . var_export($visto['form'], true) . ', barra ' . var_export($visto['barra'], true));
            }
            $inexistente = 2000000000 + random_int(0, 99999999);
            $path = $ruta($nombre, ['id' => $inexistente] + $conIdioma);
            $r = $path !== null ? $pedir($path, $jwt) : ['status' => 0, 'body' => ''];
            $check($r['status'] === 404, "e {$nombre}: DISCRIMINANTE, el id {$inexistente}, que no existe, da 404", "HTTP {$r['status']} {$path}");
        }
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        echoTerminal('');
        echoTerminal('[z] Limpieza');
        $patron = "{$familia}%";
        try {
            foreach ($database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $usuarios[] = (int) $id;
            }
            foreach (array_unique($usuarios) as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            }
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute([$patron]);
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $consulta = $database->prepare('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?');
        $consulta->execute([$patron]);
        $quedan = (int) $consulta->fetchColumn();
        $marcas = $usuarios !== [] ? implode(', ', array_fill(0, count($usuarios), '?')) : 'NULL';
        $consulta = $database->prepare('SELECT COUNT(*) FROM `' . UserSessionsModel::TABLE . "` WHERE userID IN ({$marcas})");
        $consulta->execute($usuarios);
        $sesiones = (int) $consulta->fetchColumn();
        $check($quedan === 0 && $sesiones === 0, "z1 no queda nada de la prueba ({$familia}*: usuarios y sesiones)", "usuarios {$quedan}, sesiones {$sesiones}");
    }

    return $balance();

})->setDescription('H787 (L4): cada ruta -forms-add y -forms-edit registrada (sin las de módulos apagados) responde por HTTP a una sesión root efímera con 200, su <form> y la barra común (form-action-bar o form-modal, quitadas las del panel lateral de la cuenta); la edición, con el primer id de su -ajax-all u omitida con su motivo; un id que no existe da 404. Sin base HTTP, sin conexión o sin servidor, NO CORRE y falla. Crea y borra el usuario zz-agente-frm-* y su sesión.')->setEffects([CliActions::EFFECT_DATABASE])->register();
