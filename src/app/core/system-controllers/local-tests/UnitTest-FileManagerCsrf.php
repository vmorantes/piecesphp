<?php

//El contrato CSRF de elFinder del que depende el adaptador del editor: subir pide la cabecera X-elFinder-CSRF, el token sale de open&init=1 y uno falso pide recargar.
//Un usuario general zz-agente-csrf-*, una imagen zz- que retira en finally; por HTTP contra esta instalación.
//@areas src/app/classes/PiecesPHP/FileManager/
//@requires-config constant:FILE_MANAGER_RICH_EDITOR_MODULE
//@requires-config type:2

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\FileManager\Controllers\FileManagerController;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;

CliActions::make('unit-tests:core/file-manager-csrf', function ($args) {

    echoTerminal("\e[33m[TEST:FileManagerCsrf] El conector del editor pide el token CSRF para subir y lo entrega al abrir\e[39m");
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

    //Un cliente del conector: su sesión PHP; la cabecera CSRF la decide cada llamada (null, ninguna).
    $cliente = function (string $conector, string $jwt) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        $pedir = function (?array $post, string $query, ?string $csrf, bool $multipart = false) use ($handle, $base, $conector, $jwt, $cabeceraToken): array {
            $cabeceras = ['X-Requested-With: XMLHttpRequest', "{$cabeceraToken}: {$jwt}"];
            if ($csrf !== null) {
                $cabeceras[] = "X-elFinder-CSRF: {$csrf}";
            }
            $opciones = [
                CURLOPT_URL => $base . '/' . ltrim($conector, '/') . $query,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => $cabeceras,
                CURLOPT_COOKIEFILE => '',
                CURLOPT_HTTPGET => $post === null,
                CURLOPT_POST => $post !== null,
            ];
            if ($post !== null) {
                $opciones[CURLOPT_POSTFIELDS] = $multipart ? $post : http_build_query($post);
            }
            \Terminal\TestRun::curlSetoptArray($handle, $opciones);
            $body = curl_exec($handle);
            $datos = is_string($body) ? json_decode($body, true) : null;
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'json' => is_array($datos) ? $datos : []];
        };
        return ['init' => fn (): array => $pedir(null, '?' . http_build_query(['cmd' => 'open', 'init' => 1, 'target' => '', 'tree' => 1]), null),
            'upload' => fn (string $target, string $name, string $content, string $mime, ?string $csrf): array => $pedir(['cmd' => 'upload', 'target' => $target, 'upload[]' => new \CURLStringFile($content, $name, $mime)], '', $csrf, true),
            'rm' => fn (array $targets, ?string $csrf): array => $pedir(['cmd' => 'rm', 'targets' => $targets], '', $csrf)];
    };

    $prefijo = 'zz-agente-csrf-' . bin2hex(random_bytes(3));
    $marca = 'zz-csrf-' . bin2hex(random_bytes(3));
    $tablaUsuarios = UsersModel::TABLE;
    $carpetaDocumentos = basepath('statics/filemanager/documents');
    $subidos = [];
    $general = null;
    $token = '';

    try {
        $usuario = new UsersModel();
        $usuario->username = "{$prefijo}-general";
        $usuario->email = "{$prefijo}-general@example.com";
        $usuario->password = password_hash(bin2hex(random_bytes(12)), \PASSWORD_DEFAULT);
        $usuario->firstname = 'Zz';
        $usuario->secondname = '';
        $usuario->firstLastname = 'Csrf';
        $usuario->secondLastname = '';
        $usuario->type = UsersModel::TYPE_USER_GENERAL;
        $usuario->status = UsersModel::STATUS_USER_ACTIVE;
        $usuario->failedAttempts = 0;
        $usuario->organization = \Organizations\Mappers\OrganizationMapper::INITIAL_ID_GLOBAL;
        $usuario->createdAt = new \DateTime();
        $usuario->modifiedAt = $usuario->createdAt;
        $usuario->save();
        $general = $cliente($camino(FileManagerController::routeName('filemanager-configuration-rich-editor', [], true)), UserSessions::issueToken((int) $usuario->id));

        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        echoTerminal('[a] Abrir entrega el token');
        $inicio = ($general['init'])();
        $token = is_string($inicio['json']['csrf'] ?? null) ? $inicio['json']['csrf'] : '';
        $objetivo = (string) ($inicio['json']['cwd']['hash'] ?? '');
        $check($inicio['status'] === 200 && $token !== '' && $objetivo !== '', 'a1 CANARIO: open&init=1 devuelve «csrf» y el directorio de trabajo', "HTTP {$inicio['status']}");

        echoTerminal(' ');
        echoTerminal('[b] Subir sin la cabecera se rechaza aunque la sesión tenga un token');
        $sin = ($general['upload'])($objetivo, "{$marca}-sin.png", $png, 'image/png', null);
        $check($sin['status'] === 403 && ($sin['json']['csrfReload'] ?? null) === true, 'b1 DISCRIMINANTE: upload sin X-elFinder-CSRF da 403 con csrfReload', "HTTP {$sin['status']} " . json_encode($sin['json']));
        $check(($sin['json']['added'] ?? []) === [] && !is_file("{$carpetaDocumentos}/{$marca}-sin.png"), 'b2 y no llega al disco');

        echoTerminal(' ');
        echoTerminal('[c] Un token inventado pide recargar');
        $falso = ($general['upload'])($objetivo, "{$marca}-falso.png", $png, 'image/png', bin2hex(random_bytes(32)));
        $check($falso['status'] === 403 && ($falso['json']['csrfReload'] ?? null) === true, 'c1 DISCRIMINANTE: upload con un token falso da 403 con csrfReload', "HTTP {$falso['status']} " . json_encode($falso['json']));
        $check(($falso['json']['added'] ?? []) === [] && !is_file("{$carpetaDocumentos}/{$marca}-falso.png"), 'c2 y no llega al disco');

        echoTerminal(' ');
        echoTerminal('[d] Con el token de open&init=1, sube');
        $bueno = ($general['upload'])($objetivo, "{$marca}.png", $png, 'image/png', $token);
        $añadido = $bueno['json']['added'][0] ?? null;
        if (is_array($añadido) && isset($añadido['hash'])) {
            $subidos[] = (string) $añadido['hash'];
        }
        $check($bueno['status'] === 200 && is_array($añadido) && ($añadido['mime'] ?? '') === 'image/png' && !isset($bueno['json']['csrfReload']), 'd1 CANARIO: upload con el token entregado añade la imagen', "HTTP {$bueno['status']} " . json_encode($bueno['json']['error'] ?? $bueno['json']['warning'] ?? null));
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        if ($subidos !== [] && $general !== null) {
            //RETORNO-IGNORADO: lo comprueba z1 mirando el disco.
            ($general['rm'])($subidos, $token);
        }
        $restos = glob("{$carpetaDocumentos}/{$marca}*") ?: [];
        foreach ($restos as $resto) {
            //RETORNO-IGNORADO: lo comprueba z1 mirando el disco.
            @unlink($resto);
        }
        $check((glob("{$carpetaDocumentos}/{$marca}*") ?: []) === [], 'z1 no queda ningún archivo de la prueba');
        //`SystemApprovalManager::init()` anota cada usuario nuevo al servir, y el perfil nace con él: esas filas no caen solas.
        $tablaAprobaciones = \SystemApprovals\Mappers\SystemApprovalsMapper::TABLE;
        $consultaUsuarios = $database->query("SELECT id FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"));
        foreach ($consultaUsuarios->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $database->prepare('DELETE FROM `' . \PiecesPHP\UserSystem\ORM\UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([(int) $id]);
            $database->prepare("DELETE FROM `{$tablaAprobaciones}` WHERE referenceTable = ? AND referenceValue = ?")->execute([$tablaUsuarios, (string) $id]);
            $perfiles = UserProfileMapper::model();
            $perfiles->resetAll();
            //RETORNO-IGNORADO: lo comprueba z2 contando lo que queda.
            $perfiles->delete(['belongsTo' => (int) $id])->execute();
        }
        $database->exec("DELETE FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"));
        $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z2 no queda ningún usuario de la prueba', "quedan {$quedan}");
    }

    return $balance();

})->setDescription('El conector del editor pide X-elFinder-CSRF para subir: sin cabecera o con un token falso da 403 con csrfReload, y con el token de open&init=1 sube.')->setEffects([CliActions::EFFECT_DATABASE])->register();
