<?php

//El conector del editor solo deja poner nombres de archivo con una extensión de su lista cerrada, al subir y después; las carpetas se siguen creando.
//Por HTTP, con un usuario root zz-agente-nombres-* (el editor solo le deja renombrar, duplicar y pegar a quien tiene la pantalla) y archivos zz-l6-* en documents, que se retiran en finally.
//@areas src/app/classes/PiecesPHP/FileManager/
//@requires-config constant:FILE_MANAGER_RICH_EDITOR_MODULE

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\FileManager\Controllers\FileManagerController;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;

CliActions::make('unit-tests:core/file-manager-editor-names', function ($args) {

    echoTerminal("\e[33m[TEST:FileManagerEditorNames] El editor solo acepta nombres de archivo de su lista cerrada de extensiones\e[39m");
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

    //Una extensión que no está en la lista cerrada del editor.
    $fuera = 'xhtm';

    //─── e · El código: el volumen del editor usa la lista cerrada ───────────────────────────────────
    echoTerminal('[e] El volumen del editor usa la lista cerrada; las carpetas, el patrón común');
    $reflexion = new \ReflectionClass(FileManagerController::class);
    $lineas = file((string) $reflexion->getFileName()) ?: [];
    $metodo = $reflexion->getMethod('fileManagerConfigurationRichEditor');
    $limpio = '';
    foreach (token_get_all('<?php ' . implode('', array_slice($lineas, $metodo->getStartLine() - 1, $metodo->getEndLine() - $metodo->getStartLine() + 1))) as $token) {
        $limpio .= is_array($token) ? ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT ? $token[1] : '') : $token;
    }
    $limpio = (string) preg_replace('/\s+/', ' ', $limpio);
    $check(str_contains($limpio, "'acceptedName' => self::editorAcceptedNamePattern(),") && str_contains($limpio, "'acceptedDirname' => self::acceptedNamePattern(),"), 'e1 fileManagerConfigurationRichEditor() declara acceptedName con la lista cerrada y acceptedDirname con el patrón común');
    $patron = FileManagerController::editorAcceptedNamePattern();
    $check(preg_match($patron, '') !== false, 'e2 el patrón del editor es una expresión que preg_match acepta', $patron);
    $todasPasan = array_filter(FileManagerController::EDITOR_ACCEPTED_EXTENSIONS, fn (string $e): bool => preg_match($patron, "zz-a.{$e}") !== 1 || preg_match($patron, 'zz-a.' . strtoupper($e)) !== 1);
    $check($todasPasan === [], 'e3 cada extensión de la lista pasa, en minúsculas y en mayúsculas', implode(',', $todasPasan));
    $caen = ["zz-a.{$fuera}", 'zz-a.svg', 'zz-a.html', 'zz-a.xml', 'zz-a.js', 'zz-a.php.png', 'zz-a', ".zz-a.png", "zz-a.png\n", "zz-a.png.{$fuera}"];
    $noCaen = array_filter($caen, fn (string $n): bool => preg_match($patron, $n) !== 0);
    $check($noCaen === [], 'e4 caen las extensiones fuera de la lista, lo ejecutable en cualquier posición, lo oculto y un salto de línea final', (string) json_encode(array_values($noCaen)));
    $enMedio = ['zz-a.var.png', 'zz-a.VAR.png', 'zz-a.asis.png', 'zz-a.map.png'];
    $pasanEnMedio = array_filter($enMedio, fn (string $n): bool => preg_match(FileManagerController::acceptedNamePattern(), $n) !== 0 || preg_match($patron, $n) !== 0);
    $check($pasanEnMedio === [], 'e7 var, asis y map caen en cualquier posición, con el patrón común (los dos volúmenes) y con el del editor', (string) json_encode(array_values($pasanEnMedio)));
    //La tabla de tipos del sistema decide qué sirve el servidor web como documento: ninguna de la lista puede ser uno activo.
    if (is_readable('/etc/mime.types')) {
        $activos = [];
        foreach (file('/etc/mime.types') ?: [] as $linea) {
            $partes = preg_split('/\s+/', trim($linea)) ?: [];
            if (count($partes) < 2 || str_starts_with($partes[0], '#')) {
                continue;
            }
            if (preg_match('/^(text\/html|text\/xml|application\/xml|application\/xhtml\+xml|image\/svg\+xml|.*\+xml|.*(java|ecma)script.*)$/i', $partes[0]) === 1) {
                $activos = array_merge($activos, array_map('strtolower', array_slice($partes, 1)));
            }
        }
        $check(in_array($fuera, $activos, true), "e5 CANARIO: /etc/mime.types da «{$fuera}» como documento activo", (string) count($activos));
        $cruce = array_intersect(FileManagerController::EDITOR_ACCEPTED_EXTENSIONS, $activos);
        $check($cruce === [], 'e6 ninguna extensión de la lista es un documento activo en /etc/mime.types', implode(',', $cruce));
    } else {
        echoTerminal("   \e[33m[OMITIDA]\e[39m e5-e6: esta máquina no tiene /etc/mime.types.");
    }
    echoTerminal(' ');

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
    $conector = (string) parse_url(FileManagerController::routeName('filemanager-configuration-rich-editor', [], true), \PHP_URL_PATH);
    $conector = $prefijoBase !== '' && str_starts_with($conector, $prefijoBase) ? substr($conector, strlen($prefijoBase)) : $conector;
    $cabeceraToken = SessionToken::headerName();

    $handle = \Terminal\TestRun::curlInit();
    $csrf = '';
    $jwt = '';
    //El token CSRF se manda siempre: lo que se mide es el nombre, no la guarda CSRF.
    $pedir = function (array $cuerpo, bool $multipart = false, bool $get = false, array $extra = []) use ($handle, $base, $conector, $cabeceraToken, &$csrf, &$jwt): array {
        $cabeceras = ['X-Requested-With: XMLHttpRequest', "{$cabeceraToken}: {$jwt}"];
        if ($csrf !== '') {
            $cabeceras[] = "X-elFinder-CSRF: {$csrf}";
        }
        $recibidas = [];
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($conector, '/') . ($get ? '?' . http_build_query($cuerpo) : ''),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => array_merge($cabeceras, $extra),
            CURLOPT_HEADERFUNCTION => function ($ch, string $linea) use (&$recibidas): int {
                $partes = explode(':', $linea, 2);
                if (count($partes) === 2) {
                    $recibidas[strtolower(trim($partes[0]))] = trim($partes[1]);
                }
                return strlen($linea);
            },
            CURLOPT_COOKIEFILE => '',
            CURLOPT_HTTPGET => $get,
            CURLOPT_POST => !$get,
        ]);
        if (!$get) {
            \Terminal\TestRun::curlSetopt($handle, CURLOPT_POSTFIELDS, $multipart ? $cuerpo : http_build_query($cuerpo));
        }
        $body = curl_exec($handle);
        $body = is_string($body) ? $body : '';
        $datos = json_decode($body, true);
        if (is_array($datos) && isset($datos['csrf']) && is_string($datos['csrf'])) {
            $csrf = $datos['csrf'];
        }
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'json' => is_array($datos) ? $datos : [], 'body' => mb_substr($body, 0, 200), 'raw' => $body, 'headers' => $recibidas];
    };
    //Las entradas que esta corrida deja en el registro de errores: una petición rechazada no escribe ninguna.
    $corrida = (string) getenv(\PiecesPHP\Core\CustomErrorsHandlers\GenericHandler::TEST_RUN_ENV);
    $registro = basepath('app/logs/error.log.jsonl');
    $errores = function () use ($corrida, $registro): int {
        clearstatcache(true, $registro);
        $lineas = is_file($registro) ? (file($registro) ?: []) : [];
        return $corrida === '' ? count($lineas) : count(array_filter($lineas, fn (string $l): bool => str_contains($l, $corrida)));
    };
    $añadidos = fn (array $r): array => array_values(array_filter($r['json']['added'] ?? [], 'is_array'));
    //Rechazado por el nombre: elFinder lo dice con errInvName, en «error» o, al subir, en «warning».
    $porNombre = fn (array $r): bool => in_array('errInvName', array_merge((array) ($r['json']['error'] ?? []), (array) ($r['json']['warning'] ?? [])), true);

    $prefijo = 'zz-agente-nombres-' . bin2hex(random_bytes(3));
    $marca = 'zz-l6-' . bin2hex(random_bytes(3));
    $carpeta = basepath('statics/filemanager/documents');
    $papelera = basepath('statics/filemanager/.trash-documents');
    $hashes = [];
    $usuarioId = 0;
    $cwd = '';

    try {
        $usuario = new UsersModel();
        $usuario->username = "{$prefijo}-root";
        $usuario->email = "{$prefijo}-root@example.com";
        $usuario->password = password_hash(bin2hex(random_bytes(12)), \PASSWORD_DEFAULT);
        $usuario->firstname = 'Zz';
        $usuario->secondname = '';
        $usuario->firstLastname = 'Nombres';
        $usuario->secondLastname = '';
        $usuario->type = UsersModel::TYPE_USER_ROOT;
        $usuario->status = UsersModel::STATUS_USER_ACTIVE;
        $usuario->failedAttempts = 0;
        $usuario->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $usuario->createdAt = new \DateTime();
        $usuario->modifiedAt = $usuario->createdAt;
        $usuario->save();
        $usuarioId = (int) $usuario->id;
        $jwt = UserSessions::issueToken($usuarioId);

        $inicio = $pedir(['cmd' => 'open', 'init' => 1, 'target' => '', 'tree' => 1]);
        $cwd = (string) ($inicio['json']['cwd']['hash'] ?? '');
        $check($inicio['status'] === 200 && $cwd !== '' && $csrf !== '', 'p2 CANARIO: open con init abre el volumen del editor y entrega «csrf»', "HTTP {$inicio['status']} {$inicio['body']}");
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        echoTerminal(' ');

        echoTerminal('[a] Una imagen de la lista se sube');
        $r = $pedir(['cmd' => 'upload', 'target' => $cwd, 'upload[]' => new \CURLStringFile($png, "{$marca}.png", 'image/png')], true);
        $imagen = $añadidos($r)[0] ?? [];
        $hashImagen = (string) ($imagen['hash'] ?? '');
        if ($hashImagen !== '') {
            $hashes[] = $hashImagen;
        }
        $check($hashImagen !== '' && ($imagen['name'] ?? '') === "{$marca}.png" && is_file("{$carpeta}/{$marca}.png"), "a1 CANARIO: {$marca}.png queda en added y en disco", "HTTP {$r['status']} {$r['body']}");
        echoTerminal(' ');

        echoTerminal('[b] Un texto inocuo con una extensión fuera de la lista no se sube');
        $r = $pedir(['cmd' => 'upload', 'target' => $cwd, 'upload[]' => new \CURLStringFile("{$marca} texto de prueba", "{$marca}.{$fuera}", 'text/plain')], true);
        foreach ($añadidos($r) as $a) {
            $hashes[] = (string) ($a['hash'] ?? '');
        }
        $check($añadidos($r) === [] && $porNombre($r) && !is_file("{$carpeta}/{$marca}.{$fuera}"), "b1 DISCRIMINANTE: {$marca}.{$fuera} se rechaza por el nombre y no llega al disco", "HTTP {$r['status']} {$r['body']}");
        echoTerminal(' ');

        echoTerminal('[c] Renombrar la imagen a esa extensión se rechaza');
        //Otro nombre que el de [b]: si [b] dejó pasar su archivo, el rechazo aquí no puede venir de «ya existe».
        $r = $pedir(['cmd' => 'rename', 'target' => $hashImagen, 'name' => "{$marca}-r.{$fuera}"]);
        foreach ($añadidos($r) as $a) {
            $hashes[] = (string) ($a['hash'] ?? '');
        }
        $check($añadidos($r) === [] && $porNombre($r) && is_file("{$carpeta}/{$marca}.png") && !is_file("{$carpeta}/{$marca}-r.{$fuera}"), "c1 DISCRIMINANTE: rename a .{$fuera} se rechaza por el nombre y la imagen sigue con su nombre", "HTTP {$r['status']} {$r['body']}");
        echoTerminal(' ');

        echoTerminal('[f] Un nombre con una extensión vetada en medio, y duplicar con un sufijo propio, se rechazan');
        $r = $pedir(['cmd' => 'upload', 'target' => $cwd, 'upload[]' => new \CURLStringFile($png, "{$marca}-v.var.png", 'image/png')], true);
        foreach ($añadidos($r) as $a) {
            $hashes[] = (string) ($a['hash'] ?? '');
        }
        $check($añadidos($r) === [] && $porNombre($r) && !is_file("{$carpeta}/{$marca}-v.var.png"), "f1 DISCRIMINANTE: {$marca}-v.var.png se rechaza al subir por el nombre y no llega al disco", "HTTP {$r['status']} {$r['body']}");
        $r = $pedir(['cmd' => 'rename', 'target' => $hashImagen, 'name' => "{$marca}-rv.var.png"]);
        foreach ($añadidos($r) as $a) {
            $hashes[] = (string) ($a['hash'] ?? '');
        }
        $check($añadidos($r) === [] && $porNombre($r) && is_file("{$carpeta}/{$marca}.png") && !is_file("{$carpeta}/{$marca}-rv.var.png"), 'f2 DISCRIMINANTE: rename a un nombre con .var. en medio se rechaza y la imagen sigue con su nombre', "HTTP {$r['status']} {$r['body']}");
        $antes = glob("{$carpeta}/{$marca}*") ?: [];
        $r = $pedir(['cmd' => 'duplicate', 'targets' => [$hashImagen], 'suffix' => 'zz.var.zz']);
        foreach ($añadidos($r) as $a) {
            $hashes[] = (string) ($a['hash'] ?? '');
        }
        $despues = glob("{$carpeta}/{$marca}*") ?: [];
        $check($añadidos($r) === [] && in_array('errInvName', (array) ($r['json']['error'] ?? []), true) && $despues === $antes, 'f3 DISCRIMINANTE: duplicate con un sufijo propio responde errInvName y no crea nada', "HTTP {$r['status']} {$r['body']} · " . (string) json_encode(array_map('basename', array_diff($despues, $antes))));
        echoTerminal(' ');

        echoTerminal('[g] Descargar con un reqid que no es hexadecimal se rechaza sin error del servidor; con el del cliente, descarga');
        $antes = $errores();
        $r = $pedir(['cmd' => 'file', 'target' => $hashImagen, 'download' => 1, 'cpath' => '/', 'reqid' => 'ab;c'], false, true);
        $nuevos = $errores() - $antes;
        echoTerminal("      medido: HTTP {$r['status']}, entradas nuevas en el registro de errores: {$nuevos}");
        $check($r['status'] === 200 && (($r['json']['error'] ?? [])[0] ?? '') === 'errUnknownCmd' && $nuevos === 0, 'g1 DISCRIMINANTE: file con reqid «ab;c» sobre un archivo que existe responde errUnknownCmd, sin error del servidor', "HTTP {$r['status']} {$r['body']}");
        $antes = $errores();
        $r = $pedir(['cmd' => 'file', 'target' => $hashImagen, 'download' => 1, 'cpath' => ['/'], 'reqid' => 'ab'], false, true);
        $nuevos = $errores() - $antes;
        echoTerminal("      medido: HTTP {$r['status']}, entradas nuevas en el registro de errores: {$nuevos}");
        $check($r['status'] === 200 && (($r['json']['error'] ?? [])[0] ?? '') === 'errUnknownCmd' && $nuevos === 0, 'g3 DISCRIMINANTE: file con cpath como lista sobre un archivo que existe responde errUnknownCmd, sin error del servidor', "HTTP {$r['status']} {$r['body']}");
        $r = $pedir(['cmd' => 'file', 'target' => $hashImagen, 'download' => 1, 'cpath' => '/vicsen/piecesphp/src/admin/', 'reqid' => bin2hex(random_bytes(6))], false, true);
        $check($r['status'] === 200 && $r['raw'] === $png, 'g2 CANARIO: file con cpath y un reqid hexadecimal, como el del cliente, descarga la imagen', "HTTP {$r['status']}");
        //Un corte a medias de elFinder no deja en la respuesta de error las cabeceras del archivo ni su caché.
        $antes = $errores();
        $r = $pedir(['cmd' => 'file', 'target' => $hashImagen, 'reqid' => bin2hex(random_bytes(6))], false, true, ['Range: bytes=-']);
        $nuevos = $errores() - $antes;
        $cache = $r['headers']['cache-control'] ?? '';
        echoTerminal("      medido: HTTP {$r['status']}, Cache-Control «{$cache}», Content-Disposition «" . ($r['headers']['content-disposition'] ?? '') . "», entradas nuevas: {$nuevos}");
        $check($r['status'] === 200 && (($r['json']['error'] ?? [])[0] ?? '') === 'errUnknownCmd' && $nuevos === 0 && str_contains($cache, 'no-store') && !isset($r['headers']['content-disposition']), 'g4 DISCRIMINANTE: un corte a medias al servir un archivo responde el error sin las cabeceras del archivo y sin caché', "HTTP {$r['status']} · {$cache} · {$r['body']}");
        echoTerminal(' ');

        echoTerminal('[i] Subir por dirección en el editor se rechaza; lo suyo se sube desde el equipo');
        $antes = $errores();
        $r = $pedir(['cmd' => 'upload', 'target' => $cwd, 'upload' => ["http://127.0.0.1:9/{$marca}-url.png"]]);
        foreach ($añadidos($r) as $a) {
            $hashes[] = (string) ($a['hash'] ?? '');
        }
        $nuevos = $errores() - $antes;
        $check($añadidos($r) === [] && ($r['json']['error'] ?? null) === ['errUpload', 'errPerm'] && $nuevos === 0 && (glob("{$carpeta}/{$marca}-url*") ?: []) === [], 'i1 DISCRIMINANTE: upload con una dirección responde errUpload y errPerm y no crea nada', "HTTP {$r['status']} {$r['body']} · registro +{$nuevos}");
        echoTerminal(' ');

        echoTerminal('[d] Duplicar y crear carpetas siguen funcionando');
        $r = $pedir(['cmd' => 'duplicate', 'targets' => [$hashImagen]]);
        $copia = $añadidos($r)[0] ?? [];
        if (isset($copia['hash'])) {
            $hashes[] = (string) $copia['hash'];
        }
        $check(isset($copia['hash']) && str_starts_with((string) ($copia['name'] ?? ''), $marca) && str_ends_with((string) ($copia['name'] ?? ''), '.png'), 'd1 CANARIO: duplicate de la imagen añade su copia .png', "HTTP {$r['status']} {$r['body']}");
        $r = $pedir(['cmd' => 'mkdir', 'target' => $cwd, 'name' => "{$marca}-dir"]);
        $dir = $añadidos($r)[0] ?? [];
        if (isset($dir['hash'])) {
            $hashes[] = (string) $dir['hash'];
        }
        $check(($dir['mime'] ?? '') === 'directory' && is_dir("{$carpeta}/{$marca}-dir"), "d2 CANARIO: mkdir crea la carpeta {$marca}-dir, que no tiene extensión", "HTTP {$r['status']} {$r['body']}");
        //Así manda el cliente un archivo a la papelera: crea la carpeta en ella y pega cortando.
        $r = $pedir(['cmd' => 'mkdir', 'target' => 't2_Lw', 'name' => "{$marca}-papelera"]);
        $destino = (string) ($añadidos($r)[0]['hash'] ?? '');
        if ($destino !== '') {
            $hashes[] = $destino;
        }
        $r = $pedir(['cmd' => 'paste', 'targets' => [(string) ($copia['hash'] ?? '')], 'dst' => $destino, 'cut' => 1]);
        $enPapelera = $añadidos($r)[0] ?? [];
        if (isset($enPapelera['hash'])) {
            $hashes[] = (string) $enPapelera['hash'];
        }
        $check($destino !== '' && isset($enPapelera['hash']) && is_file("{$papelera}/{$marca}-papelera/" . (string) ($copia['name'] ?? '')), 'd3 CANARIO: la copia .png se manda a la papelera (mkdir en ella y paste con cut)', "HTTP {$r['status']} {$r['body']}");
        echoTerminal(' ');

        echoTerminal('[h] En la papelera del editor no se sube ni se renombra; tirar y restaurar siguen funcionando');
        $enDisco = "{$papelera}/{$marca}-papelera/" . (string) ($copia['name'] ?? '');
        $r = $pedir(['cmd' => 'open', 'target' => 't2_Lw']);
        $apagados = (array) ($r['json']['cwd']['options']['disabled'] ?? []);
        $check(array_diff(['upload', 'rename', 'duplicate', 'resize', 'chmod', 'put', 'mkfile'], $apagados) === [] && array_intersect(['mkdir', 'paste', 'rm'], $apagados) === [], 'h0 la papelera del editor apaga lo de su driver y lo del editor, y deja mkdir, paste y rm', (string) json_encode($apagados));
        $r = $pedir(['cmd' => 'upload', 'target' => $destino, 'upload[]' => new \CURLStringFile($png, "{$marca}-h.png", 'image/png')], true);
        foreach ($añadidos($r) as $a) {
            $hashes[] = (string) ($a['hash'] ?? '');
        }
        $check($añadidos($r) === [] && !is_file("{$papelera}/{$marca}-papelera/{$marca}-h.png"), "h1 DISCRIMINANTE: upload a la papelera se rechaza y {$marca}-h.png no llega al disco", "HTTP {$r['status']} {$r['body']}");
        $r = $pedir(['cmd' => 'rename', 'target' => (string) ($enPapelera['hash'] ?? ''), 'name' => "{$marca}-h-r.png"]);
        foreach ($añadidos($r) as $a) {
            $hashes[] = (string) ($a['hash'] ?? '');
        }
        $check($añadidos($r) === [] && is_file($enDisco) && !is_file("{$papelera}/{$marca}-papelera/{$marca}-h-r.png"), 'h2 DISCRIMINANTE: rename en la papelera se rechaza y el archivo sigue con su nombre', "HTTP {$r['status']} {$r['body']}");
        //Así restaura el cliente: pega cortando desde la papelera a la carpeta de origen.
        $r = $pedir(['cmd' => 'paste', 'targets' => [(string) ($enPapelera['hash'] ?? '')], 'dst' => $cwd, 'cut' => 1]);
        $restaurado = $añadidos($r)[0] ?? [];
        if (isset($restaurado['hash'])) {
            $hashes[] = (string) $restaurado['hash'];
        }
        $check(isset($restaurado['hash']) && is_file("{$carpeta}/" . (string) ($copia['name'] ?? '')) && !is_file($enDisco), 'h3 CANARIO: la copia se restaura desde la papelera a documents (paste con cut)', "HTTP {$r['status']} {$r['body']}");
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        //Lo que escribe el servidor es de su usuario: se borra por el conector, uno a uno (un hash ya movido no frena al resto).
        //Por el prefijo y no solo por la marca, para recoger lo que dejara una pasada cortada.
        if ($jwt !== '') {
            foreach (array_filter([$cwd, 't2_Lw']) as $raiz) {
                $lista = $pedir(['cmd' => 'open', 'target' => $raiz]);
                foreach ($lista['json']['files'] ?? [] as $f) {
                    if (is_array($f) && ($f['phash'] ?? '') === $raiz && str_starts_with((string) ($f['name'] ?? ''), 'zz-l6-')) {
                        $hashes[] = (string) ($f['hash'] ?? '');
                    }
                }
            }
            foreach (array_reverse(array_values(array_unique(array_filter($hashes)))) as $hash) {
                //RETORNO-IGNORADO: lo comprueba z1 mirando el disco.
                $pedir(['cmd' => 'rm', 'targets' => [$hash]]);
            }
        }
        foreach (array_merge(glob("{$papelera}/{$marca}*/*") ?: [], glob("{$carpeta}/{$marca}*") ?: [], glob("{$papelera}/{$marca}*") ?: []) as $resto) {
            //RETORNO-IGNORADO: lo comprueba z1 mirando el disco.
            is_dir($resto) ? @rmdir($resto) : @unlink($resto);
        }
        $check(array_merge(glob("{$carpeta}/{$marca}*") ?: [], glob("{$papelera}/{$marca}*") ?: []) === [], 'z1 no queda ningún archivo ni carpeta de la prueba, tampoco en la papelera');
        if ($usuarioId > 0) {
            $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$usuarioId]);
            $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$usuarioId]);
            $database->prepare('DELETE FROM `' . \SystemApprovals\Mappers\SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $usuarioId]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$usuarioId]);
        }
        $quedan = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z2 no queda ningún usuario de la prueba', "quedan {$quedan}");
    }

    return $balance();

})->setDescription('El conector del editor solo acepta nombres de archivo con una extensión de su lista cerrada, al subir, renombrar y pegar desde la papelera, sin una extensión vetada en ninguna posición y sin sufijo propio al duplicar; las carpetas se siguen creando. Además: file con un reqid que no es hexadecimal, subir por dirección y subir o renombrar en la papelera se rechazan, y tirar y restaurar siguen funcionando.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
