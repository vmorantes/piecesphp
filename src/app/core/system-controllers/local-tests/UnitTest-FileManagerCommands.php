<?php

//Los conectores del gestor de archivos ejecutan solo su lista cerrada de comandos: lo demás responde como comando desconocido y no se ejecuta.
//Por HTTP, con usuarios zz-agente-comandos-* (general y root contra el editor, root contra la pantalla) y archivos zz-cmd-* en documents, que se retiran.
//@areas src/app/classes/PiecesPHP/FileManager/
//@requires-config constant:FILE_MANAGER_RICH_EDITOR_MODULE
//@requires-config type:2

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\FileManager\Controllers\FileManagerController;
use PiecesPHP\FileManager\FileManagerRoutes;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;

CliActions::make('unit-tests:core/file-manager-commands', function ($args) {

    echoTerminal("\e[33m[TEST:FileManagerCommands] Cada conector del gestor ejecuta solo su lista cerrada de comandos\e[39m");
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

    //─── e · El código: los dos métodos aplican su lista antes de run() ──────────────────────────────
    echoTerminal('[e] El código: cada conector aplica su lista después de construirse y antes de run()');
    $reflexion = new \ReflectionClass(FileManagerController::class);
    $lineas = file((string) $reflexion->getFileName()) ?: [];
    /** Cuerpo de un método sin comentarios y con los espacios colapsados: una mención en un comentario no es una guarda. */
    $cuerpo = function (string $metodo) use ($reflexion, $lineas): string {
        $m = $reflexion->getMethod($metodo);
        $fuente = '<?php ' . implode('', array_slice($lineas, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
        $limpio = '';
        foreach (token_get_all($fuente) as $token) {
            if (is_array($token)) {
                if ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                    $limpio .= $token[1];
                }
            } else {
                $limpio .= $token;
            }
        }
        return (string) preg_replace('/\s+/', ' ', $limpio);
    };
    foreach (['fileManagerConfiguration' => 'self::SCREEN_ALLOWED_COMMANDS', 'fileManagerConfigurationRichEditor' => '$allowedCommands'] as $metodo => $lista) {
        $codigo = $cuerpo($metodo);
        $construye = strpos($codigo, '$connector = new elFinderConnector($elFinder);');
        $restringe = strpos($codigo, "self::allowOnlyCommands(\$elFinder, {$lista});");
        $ejecuta = strpos($codigo, '$connector->run();');
        $check($construye !== false && $restringe !== false && $ejecuta !== false && $construye < $restringe && $restringe < $ejecuta, "e1 {$metodo}() aplica {$lista} entre construir el conector y run()", (string) json_encode([$construye, $restringe, $ejecuta]));
        $sufijo = strpos($codigo, 'self::rejectDuplicateSuffix($elFinder);');
        $check($sufijo !== false && $construye !== false && $ejecuta !== false && $construye < $sufijo && $sufijo < $ejecuta, "e4 {$metodo}() rechaza el sufijo de duplicate entre construir el conector y run()", (string) json_encode([$construye, $sufijo, $ejecuta]));
    }
    $fuera = ['callback', 'netmount', 'chmod', 'editor', 'url'];
    $check(array_intersect($fuera, FileManagerController::SCREEN_ALLOWED_COMMANDS) === [] && array_intersect($fuera, FileManagerController::EDITOR_ALLOWED_COMMANDS) === [], 'e2 ninguna lista contiene callback, netmount, chmod, editor ni url');
    $check(array_intersect(['put', 'mkfile', 'archive', 'extract'], FileManagerController::EDITOR_ALLOWED_COMMANDS) === [], 'e3 la del editor no contiene put, mkfile, archive ni extract');
    //Quien no tiene la pantalla sube y elige: lo que crea carpetas, renombra, mueve, copia, redimensiona o borra queda fuera.
    $escrituras = ['mkdir', 'rename', 'paste', 'duplicate', 'resize', 'rm'];
    $colaborador = FileManagerController::EDITOR_CONTRIBUTOR_COMMANDS;
    $check(array_intersect($escrituras, $colaborador) === [] && array_diff($colaborador, FileManagerController::EDITOR_ALLOWED_COMMANDS) === [] && array_diff(['open', 'ls', 'file', 'get', 'tmb', 'upload', 'abort'], $colaborador) === [],
        'e5 la del colaborador es parte de la del editor, sin mkdir, rename, paste, duplicate, resize ni rm, y con lo que piden subir y elegir', (string) json_encode($colaborador));
    $porTipo = [];
    foreach (UserTypes::codes() as $tipo) {
        $porTipo[$tipo] = FileManagerController::editorAllowedCommands((int) $tipo) === (in_array($tipo, FileManagerController::SCREEN_ROLES, true) ? FileManagerController::EDITOR_ALLOWED_COMMANDS : $colaborador);
    }
    $check(FileManagerController::SCREEN_ROLES === [UsersModel::TYPE_USER_ROOT] && $porTipo !== [] && !in_array(false, $porTipo, true), 'e6 editorAllowedCommands(): todo a los tipos con la pantalla (root), subir y elegir a los demás', (string) json_encode($porTipo));
    //Un tipo que no es un entero no da la lista completa, aunque convertido a entero diera 0 (root).
    $dudosos = [null, '', 'abc', '0abc', ' 0', "0\n", '-0', 0.0, false, true, [], [0]];
    $completa = array_filter($dudosos, fn ($tipo): bool => FileManagerController::editorAllowedCommands($tipo) !== $colaborador);
    $check($completa === [] && FileManagerController::editorAllowedCommands('0') === FileManagerController::EDITOR_ALLOWED_COMMANDS && FileManagerController::editorAllowedCommands(0) === FileManagerController::EDITOR_ALLOWED_COMMANDS,
        'e10 DISCRIMINANTE: un tipo nulo, vacío, con texto, decimal, booleano o lista da la del colaborador; 0 y «0», la completa', (string) json_encode(array_keys($completa)));
    $editor = $cuerpo('fileManagerConfigurationRichEditor');
    $decide = strpos($editor, '$allowedCommands = self::editorAllowedCommands(getLoggedFrameworkUserOrFail()->type);');
    $apaga = strpos($editor, '$disabled = array_values(array_unique(array_merge(self::EDITOR_DISABLED_COMMANDS, array_diff(self::EDITOR_ALLOWED_COMMANDS, $allowedCommands))));');
    $check($decide !== false && $apaga !== false && $decide < $apaga && str_contains($editor, "'disabled' => \$disabled,") && str_contains($editor, "'disabled' => array_values(array_unique(array_merge(\$disabled, self::trashDriverDisabledCommands()))),"),
        'e7 el editor decide por el tipo del usuario y apaga en el cliente, en el volumen y en su papelera, lo que queda fuera', (string) json_encode([$decide, $apaga]));
    //La decisión sale de la lista de roles de la pantalla, no de que su ruta esté registrada: vale con la pantalla apagada.
    $rutas = $cuerpo('routes');
    $decision = $cuerpo('editorAllowedCommands') . $editor;
    $check(str_contains($rutas, '$totalManagement = self::SCREEN_ROLES;') && preg_match_all('/\'-filemanager(?:-configuration)?\', \'[A-Z|]+\', true, null, \$totalManagement \)/', $rutas) === 2
        && preg_match('/FILE_MANAGER_ENABLE|FILE_MANAGER_MODULE|routeName|allowedRoute|hasPermissions/', $decision) === 0,
        'e8 DISCRIMINANTE: la pantalla y su conector usan SCREEN_ROLES, y la decisión del editor no mira si la pantalla está encendida');
    $check(str_contains($editor, "'uploadOverwrite' => false,") && str_contains($editor, "'copyOverwrite' => false,") && str_contains($editor, 'self::rejectReplace($elFinder);'), 'e9 los volúmenes del editor no sobrescriben al subir ni al pegar, y upload y paste no aceptan overwrite, renames ni hashes');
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
    $camino = function (string $url) use ($prefijoBase): string {
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $cabeceraToken = SessionToken::headerName();

    //Un cliente del conector con su sesión PHP y su token CSRF: el token se manda siempre, para que lo que se mida sea la lista y no la guarda CSRF.
    $cliente = function (string $conector, string $jwt) use ($base, $cabeceraToken): \Closure {
        $handle = \Terminal\TestRun::curlInit();
        $csrf = '';
        return function (string $metodo, array $consulta = [], array|string|null $cuerpo = null, string $sufijo = '', array $extra = []) use ($handle, $base, $conector, $jwt, $cabeceraToken, &$csrf): array {
            $cabeceras = array_merge(['X-Requested-With: XMLHttpRequest', "{$cabeceraToken}: {$jwt}"], $extra);
            if ($csrf !== '') {
                $cabeceras[] = "X-elFinder-CSRF: {$csrf}";
            }
            $opciones = [
                CURLOPT_URL => $base . '/' . trim($conector, '/') . $sufijo . ($consulta !== [] ? '?' . http_build_query($consulta) : ''),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => $cabeceras,
                CURLOPT_COOKIEFILE => '',
                CURLOPT_HTTPGET => $metodo === 'GET',
                CURLOPT_POST => $metodo === 'POST',
            ];
            if ($metodo === 'POST') {
                //Con un archivo, multipart: como lo manda el cliente al subir.
                $multipart = is_array($cuerpo) && array_filter($cuerpo, fn ($v): bool => $v instanceof \CURLStringFile) !== [];
                $opciones[CURLOPT_POSTFIELDS] = is_array($cuerpo) ? ($multipart ? $cuerpo : http_build_query($cuerpo)) : (string) $cuerpo;
            }
            \Terminal\TestRun::curlSetoptArray($handle, $opciones);
            $body = curl_exec($handle);
            $body = is_string($body) ? $body : '';
            $datos = json_decode($body, true);
            if (is_array($datos) && isset($datos['csrf']) && is_string($datos['csrf'])) {
                $csrf = $datos['csrf'];
            }
            return [
                'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                'type' => (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE),
                'body' => $body,
                'json' => is_array($datos) ? $datos : [],
            ];
        };
    };
    //Rechazada como desconocida: JSON con errUnknownCmd y sin marcado. El marcador de la petición no vuelve en la respuesta.
    $rechazada = function (array $r, string $marcador = ''): bool {
        $error = $r['json']['error'] ?? null;
        return $r['status'] === 200 && str_contains($r['type'], 'application/json') && is_array($error) && ($error[0] ?? '') === 'errUnknownCmd'
            && !str_contains($r['body'], '<') && ($marcador === '' || !str_contains($r['body'], $marcador));
    };
    $resumen = fn (array $r): string => "HTTP {$r['status']} · {$r['type']} · " . mb_substr($r['body'], 0, 160);
    //Las entradas que esta corrida deja en el registro de errores: una petición rechazada no escribe ninguna.
    $corrida = (string) getenv(\PiecesPHP\Core\CustomErrorsHandlers\GenericHandler::TEST_RUN_ENV);
    $registro = basepath('app/logs/error.log.jsonl');
    $errores = function () use ($corrida, $registro): int {
        clearstatcache(true, $registro);
        $lineas = is_file($registro) ? (file($registro) ?: []) : [];
        return $corrida === '' ? count($lineas) : count(array_filter($lineas, fn (string $l): bool => str_contains($l, $corrida)));
    };
    //Rechazada sin error del servidor: errUnknownCmd en JSON y nada nuevo en el registro.
    $limpia = function (array $r, int $antes) use ($rechazada, $errores): bool {
        $despues = $errores();
        echoTerminal('      medido: HTTP ' . $r['status'] . ', entradas nuevas en el registro de errores: ' . ($despues - $antes));
        return $rechazada($r) && $despues === $antes;
    };

    $prefijo = 'zz-agente-comandos-' . bin2hex(random_bytes(3));
    $usuarios = [];
    //Archivos de la prueba: en documents y su papelera, por el prefijo, para recoger también lo que dejara una pasada cortada.
    $marcaArchivos = 'zz-cmd-' . bin2hex(random_bytes(3));
    $documentos = basepath('statics/filemanager/documents');
    $papelera = basepath('statics/filemanager/.trash-documents');
    $restos = fn (): array => array_merge(glob("{$documentos}/zz-cmd-*") ?: [], glob("{$papelera}/zz-cmd-*") ?: []);
    $miniaturas = fn (): int => count(glob("{$documentos}/.tmb/*") ?: []) + count(glob("{$papelera}/.tmb/*") ?: []);
    $miniaturasAntes = $miniaturas();
    $png = function (int $tono): string {
        $imagen = imagecreatetruecolor(4, 4);
        imagefill($imagen, 0, 0, (int) imagecolorallocate($imagen, match ($tono) { 1 => 10, 2 => 120, 3 => 240, 4 => 60, 5 => 200, 6 => 30, 7 => 90, default => 180 }, 0, 0));
        ob_start();
        imagepng($imagen);
        return (string) ob_get_clean();
    };
    $pedirRoot = null;
    $hashesRoot = [];
    try {
        $crear = function (string $nombre, int $tipo) use ($prefijo, &$usuarios): string {
            $usuario = new UsersModel();
            $usuario->username = "{$prefijo}-{$nombre}";
            $usuario->email = "{$prefijo}-{$nombre}@example.com";
            $usuario->password = password_hash(bin2hex(random_bytes(12)), \PASSWORD_DEFAULT);
            $usuario->firstname = 'Zz';
            $usuario->secondname = '';
            $usuario->firstLastname = 'Comandos';
            $usuario->secondLastname = '';
            $usuario->type = $tipo;
            $usuario->status = UsersModel::STATUS_USER_ACTIVE;
            $usuario->failedAttempts = 0;
            $usuario->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
            $usuario->createdAt = new \DateTime();
            $usuario->modifiedAt = $usuario->createdAt;
            $usuario->save();
            $usuarios[] = (int) $usuario->id;
            return UserSessions::issueToken((int) $usuario->id);
        };

        $conectorEditor = FileManagerController::routeName('filemanager-configuration-rich-editor', [], true);
        $jwtRoot = $crear('root', UsersModel::TYPE_USER_ROOT);
        //«editor»: un usuario general, colaborador; «editor-root»: quien tiene la pantalla, aunque esté apagada.
        $conectores = ['editor' => [$conectorEditor, $crear('general', UsersModel::TYPE_USER_GENERAL)], 'editor-root' => [$conectorEditor, $jwtRoot]];
        if (FileManagerRoutes::FILE_MANAGER_ENABLE) {
            $conectores['pantalla'] = [FileManagerController::routeName('filemanager-configuration', [], true), $jwtRoot];
        } else {
            echoTerminal("   \e[33m[OMITIDA]\e[39m la pantalla está apagada en esta instalación: solo se mide el conector del editor.");
        }

        foreach ($conectores as $capa => [$url, $jwt]) {
            $pedir = $cliente($camino($url), $jwt);
            $marcador = 'zzcmd' . bin2hex(random_bytes(4));
            if ($capa === 'editor-root') {
                $pedirRoot = $pedir;
            }

            echoTerminal("[a · {$capa}] Un comando de la lista responde normal");
            $inicio = $pedir('GET', ['cmd' => 'open', 'init' => 1, 'target' => '', 'tree' => 1]);
            $cwd = (string) ($inicio['json']['cwd']['hash'] ?? '');
            $check($inicio['status'] === 200 && $cwd !== '' && is_string($inicio['json']['csrf'] ?? null) && !isset($inicio['json']['error']), "a1 CANARIO ({$capa}): open con init abre y trae «csrf»", $resumen($inicio));
            echoTerminal(' ');

            echoTerminal("[b · {$capa}] Lo que no está en la lista se rechaza sin ejecutarse");
            $r = $pedir('GET', ['cmd' => 'callback', 'node' => $marcador]);
            $check($rechazada($r, $marcador), "b1 DISCRIMINANTE ({$capa}): callback por la consulta responde errUnknownCmd en JSON, no HTML", $resumen($r));
            $r = $pedir('GET', ['cmd' => 'netmount', 'protocol' => 'netunmount', 'host' => $marcador, 'user' => $marcador]);
            $check($rechazada($r), "b2 DISCRIMINANTE ({$capa}): netmount responde errUnknownCmd (ejecutado daría otro error)", $resumen($r));
            $r = $pedir('GET', ['cmd' => 'chmod', 'targets' => ["{$cwd}{$marcador}"], 'mode' => '777']);
            $check($rechazada($r), "b3 DISCRIMINANTE ({$capa}): chmod responde errUnknownCmd (ejecutado daría otro error)", $resumen($r));
            echoTerminal(' ');

            echoTerminal("[c · {$capa}] Igual por las otras vías por las que llega el comando");
            $r = $pedir('POST', [], ['cmd' => 'callback', 'node' => $marcador]);
            $check($rechazada($r, $marcador), "c1 DISCRIMINANTE ({$capa}): callback por el cuerpo del POST se rechaza", $resumen($r));
            $r = $pedir('POST', [], "cmd=callback&node={$marcador}", '', ['Content-Type: text/plain']);
            $check($rechazada($r, $marcador), "c2 DISCRIMINANTE ({$capa}): callback por el cuerpo crudo se rechaza", $resumen($r));
            $r = $pedir('POST', ['cmd' => 'open'], ['cmd' => 'callback', 'node' => $marcador]);
            $check($rechazada($r, $marcador), "c3 ({$capa}): con «open» en la consulta y callback en el cuerpo, gana el cuerpo y se rechaza", $resumen($r));
            //La ruta del conector no admite segmentos detrás; si un día los admite, el comando que llegue por ahí también tiene que caer.
            $r = $pedir('GET', [], null, "/callback/{$marcador}");
            echoTerminal("      medido: por la ruta, HTTP {$r['status']}");
            $check($r['status'] === 404 || $rechazada($r, $marcador), "c4 ({$capa}): por la ruta (PATH_INFO) no llega al conector (404) o se rechaza", $resumen($r));
            echoTerminal(' ');

            if ($capa === 'editor') {
                echoTerminal("[f · {$capa}] duplicate, con o sin sufijo, no es del colaborador");
                $r = $pedir('POST', [], ['cmd' => 'duplicate', 'targets' => ["{$cwd}{$marcador}"], 'suffix' => $marcador]);
                $check($rechazada($r, $marcador), "f3 DISCRIMINANTE ({$capa}): duplicate con suffix responde errUnknownCmd", $resumen($r));
                $r = $pedir('POST', [], ['cmd' => 'duplicate', 'targets' => ["{$cwd}{$marcador}"]]);
                $check($rechazada($r), "f4 DISCRIMINANTE ({$capa}): duplicate sin suffix responde errUnknownCmd", $resumen($r));
            } else {
                echoTerminal("[f · {$capa}] duplicate con un sufijo propio se rechaza como nombre no válido, sin ejecutarse");
                //Sobre un destino que no existe: ejecutado, respondería con un aviso de copia y no con errInvName.
                $r = $pedir('POST', [], ['cmd' => 'duplicate', 'targets' => ["{$cwd}{$marcador}"], 'suffix' => $marcador]);
                $check($r['status'] === 200 && (($r['json']['error'] ?? [])[0] ?? '') === 'errInvName' && !isset($r['json']['added']), "f1 DISCRIMINANTE ({$capa}): duplicate con suffix responde errInvName", $resumen($r));
                $r = $pedir('POST', [], ['cmd' => 'duplicate', 'targets' => ["{$cwd}{$marcador}"]]);
                $check($r['status'] === 200 && !in_array('errInvName', (array) ($r['json']['error'] ?? []), true) && !$rechazada($r), "f2 ({$capa}): duplicate sin suffix se ejecuta (no responde errInvName ni errUnknownCmd)", $resumen($r));
            }
            echoTerminal(' ');

            echoTerminal("[g · {$capa}] Un comando o un parámetro que no es una cadena simple se rechaza como comando desconocido, sin error del servidor");
            $antes = $errores();
            $r = $pedir('GET', ['cmd' => ['open'], 'target' => $cwd]);
            $check($limpia($r, $antes), "g1 DISCRIMINANTE ({$capa}): cmd como lista por la consulta responde errUnknownCmd", $resumen($r));
            $antes = $errores();
            $r = $pedir('POST', [], ['cmd' => ['open'], 'target' => $cwd]);
            $check($limpia($r, $antes), "g2 DISCRIMINANTE ({$capa}): cmd como lista por el cuerpo responde errUnknownCmd", $resumen($r));
            $antes = $errores();
            $r = $pedir('POST', [], 'cmd%5B%5D=open&target=' . rawurlencode($cwd), '', ['Content-Type: text/plain']);
            $check($limpia($r, $antes), "g3 DISCRIMINANTE ({$capa}): cmd como lista por el cuerpo crudo responde errUnknownCmd", $resumen($r));
            $antes = $errores();
            $r = $pedir('GET', ['cmd' => 'open', 'target' => $cwd, 'reqid' => ['ab']]);
            $check($limpia($r, $antes), "g4 DISCRIMINANTE ({$capa}): reqid como lista responde errUnknownCmd", $resumen($r));
            $antes = $errores();
            $r = $pedir('GET', ['cmd' => 'open', 'target' => $cwd], null, '', ['X-elFinderReqid: ab;c']);
            $check($limpia($r, $antes), "g5 DISCRIMINANTE ({$capa}): reqid en la cabecera con otra cosa que dígitos hexadecimales responde errUnknownCmd", $resumen($r));
            $antes = $errores();
            $r = $pedir('GET', ['cmd' => 'file', 'target' => "{$cwd}{$marcador}", 'cpath' => '/', 'reqid' => 'ab;c']);
            $check($limpia($r, $antes), "g6 DISCRIMINANTE ({$capa}): file con un reqid que no es hexadecimal responde errUnknownCmd", $resumen($r));
            $antes = $errores();
            $r = $pedir('GET', ['cmd' => 'file', 'target' => "{$cwd}{$marcador}", 'cpath' => ['/'], 'reqid' => 'ab']);
            $check($limpia($r, $antes), "g7 DISCRIMINANTE ({$capa}): file con cpath como lista responde errUnknownCmd", $resumen($r));
            //Otros parámetros con otra forma que la esperada, en comandos que no piden token.
            $antes = $errores();
            $r = $pedir('POST', [], ['cmd' => 'open', 'target' => ['x' => ['y']]]);
            $check($limpia($r, $antes), "g9 DISCRIMINANTE ({$capa}): open con target como lista anidada responde errUnknownCmd", $resumen($r));
            $antes = $errores();
            $r = $pedir('POST', [], ['cmd' => 'search', 'target' => $cwd, 'q' => ['x' => ['y']]]);
            $check($limpia($r, $antes), "g10 DISCRIMINANTE ({$capa}): search con q como lista anidada responde errUnknownCmd", $resumen($r));
            $antes = $errores();
            $r = $pedir('POST', [], ['cmd' => 'abort', 'id' => ['x' => ['y']]]);
            $check($limpia($r, $antes), "g11 DISCRIMINANTE ({$capa}): abort con id como lista anidada responde errUnknownCmd", $resumen($r));
            //Un multipart con el tipo en mayúsculas: el conector lo lee igual.
            $limite = 'zz' . bin2hex(random_bytes(6));
            $multipart = "--{$limite}\r\nContent-Disposition: form-data; name=\"cmd[]\"\r\n\r\nopen\r\n--{$limite}\r\nContent-Disposition: form-data; name=\"target\"\r\n\r\n{$cwd}\r\n--{$limite}--\r\n";
            $antes = $errores();
            $r = $pedir('POST', [], $multipart, '', ["Content-Type: MULTIPART/FORM-DATA; boundary={$limite}"]);
            $check($limpia($r, $antes), "g12 DISCRIMINANTE ({$capa}): cmd como lista en un multipart con el tipo en mayúsculas responde errUnknownCmd", $resumen($r));
            //Sin error que capturar: solo la comprobación previa lo frena.
            $multipart = "--{$limite}\r\nContent-Disposition: form-data; name=\"cmd\"\r\n\r\nopen\r\n--{$limite}\r\nContent-Disposition: form-data; name=\"target\"\r\n\r\n{$cwd}\r\n--{$limite}\r\nContent-Disposition: form-data; name=\"reqid\"\r\n\r\nab;c\r\n--{$limite}--\r\n";
            $antes = $errores();
            $r = $pedir('POST', [], $multipart, '', ["Content-Type: MULTIPART/FORM-DATA; boundary={$limite}"]);
            $check($limpia($r, $antes), "g13 DISCRIMINANTE ({$capa}): reqid que no es hexadecimal en un multipart con el tipo en mayúsculas responde errUnknownCmd", $resumen($r));
            $r = $pedir('GET', ['cmd' => 'open', 'target' => $cwd, 'reqid' => bin2hex(random_bytes(6))]);
            $check($r['status'] === 200 && isset($r['json']['cwd']) && !isset($r['json']['error']), "g8 CANARIO ({$capa}): open con un reqid hexadecimal, como el del cliente, responde normal", $resumen($r));
            echoTerminal(' ');

            if ($capa !== 'pantalla') {
                echoTerminal("[d · {$capa}] Lo que solo tiene la pantalla, en el editor se rechaza");
                //get sí entra: la vista previa de un .txt o un .csv lo pide y, sin él, se queda cargando.
                $r = $pedir('GET', ['cmd' => 'get', 'target' => "{$cwd}{$marcador}"]);
                $check($r['status'] === 200 && !$rechazada($r), 'd1 DISCRIMINANTE: get se atiende (no responde errUnknownCmd)', $resumen($r));
                $r = $pedir('POST', [], ['cmd' => 'put', 'target' => "{$cwd}{$marcador}", 'content' => $marcador]);
                $check($rechazada($r, $marcador), 'd2 DISCRIMINANTE: put responde errUnknownCmd', $resumen($r));
                $r = $pedir('POST', [], ['cmd' => 'mkfile', 'target' => $cwd, 'name' => "{$marcador}.txt"]);
                $check($rechazada($r, $marcador) && !is_file(basepath("statics/filemanager/documents/{$marcador}.txt")), 'd3 DISCRIMINANTE: mkfile responde errUnknownCmd y no crea nada', $resumen($r));
                echoTerminal(' ');

                $esColaborador = $capa === 'editor';
                $nombre = "{$marcaArchivos}-{$capa}.png";
                $subir = function (string $contenido, array $extra = []) use ($pedir, $cwd, $nombre): array {
                    return $pedir('POST', [], ['cmd' => 'upload', 'target' => $cwd, 'upload[]' => new \CURLStringFile($contenido, $nombre, 'image/png')] + $extra);
                };
                $añadido = fn (array $r): array => is_array($r['json']['added'][0] ?? null) ? $r['json']['added'][0] : [];

                echoTerminal("[h · {$capa}] Sube y lista; un nombre repetido se guarda con otro nombre y el primero queda intacto");
                $primero = $png(1);
                $r = $subir($primero);
                $a = $añadido($r);
                $hash = (string) ($a['hash'] ?? '');
                $hashesRoot[] = $hash;
                $check(($a['name'] ?? '') === $nombre && is_file("{$documentos}/{$nombre}"), "h1 CANARIO ({$capa}): sube {$nombre}", $resumen($r));
                $sha1 = (string) @sha1_file("{$documentos}/{$nombre}");
                $r = $pedir('GET', ['cmd' => 'ls', 'target' => $cwd]);
                $check(in_array($nombre, (array) ($r['json']['list'] ?? []), true), "h2 ({$capa}): ls lo lista", $resumen($r));
                //Sin «overwrite», como el explorador; con overwrite=0, como el botón de imagen de CKEditor; y forjado, con overwrite=1 o renames[].
                //Un hash que apunta a una ruta que no existe esquivaría la comprobación de que el nombre ya está.
                $falso = substr($cwd, 0, 3) . rtrim(strtr(base64_encode("{$marcaArchivos}-no-existe.png"), '+/=', '-_.'), '.');
                //Por trozos, como el cliente: el trozo con nombre «blob» y luego la confirmación con el nombre.
                $porTrozos = function (string $contenido, array $extra) use ($pedir, $cwd, $nombre): array {
                    $largo = strlen($contenido);
                    $trozo = $pedir('POST', [], ['cmd' => 'upload', 'target' => $cwd, 'chunk' => "{$nombre}.0_0.part", 'cid' => '1', 'range' => "0,{$largo},{$largo}", 'upload[]' => new \CURLStringFile($contenido, 'blob', 'application/octet-stream')]);
                    $unido = (string) ($trozo['json']['_chunkmerged'] ?? '');
                    return $unido === '' ? $trozo : $pedir('POST', [], ['cmd' => 'upload', 'target' => $cwd, 'chunk' => $unido, 'upload' => [$nombre]] + $extra);
                };
                $variantes = [
                    'sin overwrite' => [2, []],
                    'overwrite=0' => [3, ['overwrite' => '0']],
                    'forjado overwrite=1' => [4, ['overwrite' => '1']],
                    'forjado renames[]' => [5, ['renames[]' => $nombre]],
                    'forjado hashes' => [6, ["hashes[{$falso}]" => $nombre]],
                    'por trozos, forjado overwrite=1, renames[] y hashes' => [7, ['overwrite' => '1', 'renames' => [$nombre], 'hashes' => [$falso => $nombre]]],
                ];
                foreach ($variantes as $como => [$tono, $extra]) {
                    $otro = $png($tono);
                    $r = str_starts_with($como, 'por trozos') ? $porTrozos($otro, $extra) : $subir($otro, $extra);
                    $b = $añadido($r);
                    $hashesRoot[] = (string) ($b['hash'] ?? '');
                    $nuevo = (string) ($b['name'] ?? '');
                    //Con renames[], elFinder apartaría el viejo y el nuevo ocuparía su nombre: lo delata el sha1 del primero.
                    $check($nuevo !== '' && $nuevo !== $nombre && sha1_file("{$documentos}/{$nuevo}") === sha1($otro) && sha1_file("{$documentos}/{$nombre}") === $sha1 && $sha1 === sha1($primero),
                        "h3 DISCRIMINANTE ({$capa}, {$como}): el mismo nombre otra vez deja otro archivo ({$nuevo}) y el primero intacto (sha1)", $resumen($r));
                }

                $r = $pedir('GET', ['cmd' => 'open', 'target' => $cwd]);
                $apagadosCwd = (array) ($r['json']['cwd']['options']['disabled'] ?? []);
                $r = $pedir('GET', ['cmd' => 'open', 'target' => 't2_Lw']);
                $apagadosPapelera = (array) ($r['json']['cwd']['options']['disabled'] ?? []);
                if ($esColaborador) {
                    echoTerminal("[i · {$capa}] Lo que no es suyo se rechaza sin tocar el archivo, y el cliente no lo ofrece");
                    $intento = [
                        'rm' => ['cmd' => 'rm', 'targets' => [$hash]],
                        'rename' => ['cmd' => 'rename', 'target' => $hash, 'name' => "{$marcaArchivos}-r.png"],
                        'paste' => ['cmd' => 'paste', 'dst' => 't2_Lw', 'targets' => [$hash], 'cut' => '1'],
                        'duplicate' => ['cmd' => 'duplicate', 'targets' => [$hash]],
                        'resize' => ['cmd' => 'resize', 'target' => $hash, 'width' => '2', 'height' => '2', 'mode' => 'resize'],
                        'mkdir' => ['cmd' => 'mkdir', 'target' => $cwd, 'name' => "{$marcaArchivos}-dir"],
                    ];
                    foreach ($intento as $orden => $cuerpoOrden) {
                        $r = $pedir('POST', [], $cuerpoOrden);
                        $check($rechazada($r) && sha1_file("{$documentos}/{$nombre}") === $sha1 && glob("{$documentos}/{$marcaArchivos}-r.png") === [] && !is_dir("{$documentos}/{$marcaArchivos}-dir"),
                            "i1 DISCRIMINANTE ({$capa}): {$orden} responde errUnknownCmd y el archivo sigue igual", $resumen($r));
                    }
                    $check(array_diff($escrituras, $apagadosCwd) === [], "i2 ({$capa}): Documentos apaga en el cliente mkdir, rename, paste, duplicate, resize y rm", (string) json_encode($apagadosCwd));
                    $check(array_diff($escrituras, $apagadosPapelera) === [], "i3 ({$capa}): su papelera también", (string) json_encode($apagadosPapelera));
                    $check(in_array('copy', $apagadosCwd, true) && in_array('copy', $apagadosPapelera, true), "i3b DISCRIMINANTE ({$capa}): sin pegar, el cliente tampoco ofrece copiar ni restaurar de la papelera", (string) json_encode([$apagadosCwd, $apagadosPapelera]));
                } else {
                    echoTerminal("[i · {$capa}] Quien tiene la pantalla lo puede todo desde el editor");
                    $check(array_intersect($escrituras, $apagadosCwd) === [] && array_intersect(['mkdir', 'paste', 'rm', 'copy'], $apagadosPapelera) === [] && !in_array('copy', $apagadosCwd, true), "i4 ({$capa}): el cliente ofrece las seis y copiar en Documentos, y mkdir, paste, rm y restaurar en la papelera", (string) json_encode([$apagadosCwd, $apagadosPapelera]));
                    $r = $pedir('POST', [], ['cmd' => 'resize', 'target' => $hash, 'width' => '2', 'height' => '2', 'mode' => 'resize']);
                    $check(!$rechazada($r) && isset($r['json']['changed']) && sha1_file("{$documentos}/{$nombre}") !== $sha1, "i5 ({$capa}): resize se ejecuta", $resumen($r));
                    $r = $pedir('POST', [], ['cmd' => 'rename', 'target' => $hash, 'name' => "{$marcaArchivos}-r.png"]);
                    $renombrado = (string) ($añadido($r)['hash'] ?? '');
                    $hashesRoot[] = $renombrado;
                    $check(!$rechazada($r) && is_file("{$documentos}/{$marcaArchivos}-r.png"), "i6 ({$capa}): rename se ejecuta", $resumen($r));
                    $r = $pedir('POST', [], ['cmd' => 'duplicate', 'targets' => [$renombrado]]);
                    $copia = (string) ($añadido($r)['hash'] ?? '');
                    $hashesRoot[] = $copia;
                    $check(!$rechazada($r) && $copia !== '', "i7 ({$capa}): duplicate se ejecuta", $resumen($r));
                    $r = $pedir('POST', [], ['cmd' => 'mkdir', 'target' => $cwd, 'name' => "{$marcaArchivos}-dir"]);
                    $carpeta = (string) ($añadido($r)['hash'] ?? '');
                    $hashesRoot[] = $carpeta;
                    $check(!$rechazada($r) && is_dir("{$documentos}/{$marcaArchivos}-dir"), "i8 ({$capa}): mkdir se ejecuta", $resumen($r));
                    $r = $pedir('POST', [], ['cmd' => 'paste', 'dst' => $carpeta, 'targets' => [$copia], 'cut' => '1']);
                    $check(!$rechazada($r) && count(glob("{$documentos}/{$marcaArchivos}-dir/*") ?: []) === 1, "i9 ({$capa}): paste se ejecuta", $resumen($r));
                    //Pegar con un nombre que ya está en el destino: la copia sale con otro nombre y el original no cambia.
                    $enCarpeta = "{$documentos}/{$marcaArchivos}-dir/{$marcaArchivos}-r.png";
                    $r = $pedir('POST', [], ['cmd' => 'paste', 'dst' => $carpeta, 'targets' => [$renombrado], 'cut' => '0']);
                    $sha1Copia = (string) @sha1_file($enCarpeta);
                    $r2 = $pedir('POST', [], ['cmd' => 'resize', 'target' => $renombrado, 'width' => '1', 'height' => '1', 'mode' => 'resize']);
                    $sha1Nuevo = (string) @sha1_file("{$documentos}/{$marcaArchivos}-r.png");
                    $r = $pedir('POST', [], ['cmd' => 'paste', 'dst' => $carpeta, 'targets' => [$renombrado], 'cut' => '0']);
                    $segunda = (string) ($añadido($r)['name'] ?? '');
                    $check($sha1Copia !== '' && $sha1Nuevo !== $sha1Copia && $segunda !== '' && $segunda !== "{$marcaArchivos}-r.png" && sha1_file($enCarpeta) === $sha1Copia && sha1_file("{$documentos}/{$marcaArchivos}-dir/{$segunda}") === $sha1Nuevo,
                        "i11 DISCRIMINANTE ({$capa}): paste con un nombre que ya está deja la copia como {$segunda} y el original intacto (sha1)", $resumen($r) . ' · resize: ' . $resumen($r2));
                    //Con renames[], elFinder apartaría el destino y la copia ocuparía su nombre: lo delata el sha1 del destino.
                    $r = $pedir('POST', [], ['cmd' => 'paste', 'dst' => $carpeta, 'targets' => [$renombrado], 'cut' => '0', 'renames' => ["{$marcaArchivos}-r.png"]]);
                    $tercera = (string) ($añadido($r)['name'] ?? '');
                    $check($tercera !== '' && $tercera !== "{$marcaArchivos}-r.png" && sha1_file($enCarpeta) === $sha1Copia && sha1_file("{$documentos}/{$marcaArchivos}-dir/{$tercera}") === $sha1Nuevo,
                        "i12 DISCRIMINANTE ({$capa}): paste con renames[] y un nombre que ya está no aparta el destino y deja la copia como {$tercera}", $resumen($r));
                    //Con hashes hacia una ruta que no existe, elFinder no vería el nombre ocupado y lo reemplazaría (copyJoin), al copiar y al mover.
                    $falsoCarpeta = substr($cwd, 0, 3) . rtrim(strtr(base64_encode("{$marcaArchivos}-dir/{$marcaArchivos}-no-existe.png"), '+/=', '-_.'), '.');
                    foreach (['copiar' => '0', 'mover' => '1'] as $como => $mover) {
                        $r = $pedir('POST', [], ['cmd' => 'paste', 'dst' => $carpeta, 'targets' => [$renombrado], 'cut' => $mover, 'hashes' => [$falsoCarpeta => "{$marcaArchivos}-r.png"]]);
                        $pegada = (string) ($añadido($r)['name'] ?? '');
                        $check($pegada !== '' && $pegada !== "{$marcaArchivos}-r.png" && sha1_file($enCarpeta) === $sha1Copia && sha1_file("{$documentos}/{$marcaArchivos}-dir/{$pegada}") === $sha1Nuevo,
                            "i13 DISCRIMINANTE ({$capa}, {$como}): paste con hashes hacia una ruta que no existe no reemplaza el destino y deja la copia como {$pegada}", $resumen($r));
                    }
                    $r = $pedir('POST', [], ['cmd' => 'rm', 'targets' => [$carpeta]]);
                    $check(!$rechazada($r) && !is_dir("{$documentos}/{$marcaArchivos}-dir"), "i10 ({$capa}): rm se ejecuta", $resumen($r));
                }
                echoTerminal(' ');
            }
        }
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        echoTerminal('[z] Limpieza');
        //Lo que escribe el servidor es de su usuario: se borra por el conector, como root, uno a uno; luego, lo que quede, del disco.
        if ($pedirRoot !== null) {
            foreach (['', 't2_Lw'] as $raiz) {
                $lista = $pedirRoot('GET', array_filter(['cmd' => 'open', 'target' => $raiz, 'init' => $raiz === '' ? 1 : null]));
                $actual = (string) ($lista['json']['cwd']['hash'] ?? '');
                foreach ($lista['json']['files'] ?? [] as $f) {
                    if (is_array($f) && ($f['phash'] ?? '') === $actual && str_starts_with((string) ($f['name'] ?? ''), 'zz-cmd-')) {
                        $hashesRoot[] = (string) ($f['hash'] ?? '');
                    }
                }
            }
            foreach (array_reverse(array_values(array_unique(array_filter($hashesRoot)))) as $hash) {
                //RETORNO-IGNORADO: lo comprueba z2 mirando el disco.
                $pedirRoot('POST', [], ['cmd' => 'rm', 'targets' => [$hash]]);
            }
        }
        foreach ($restos() as $resto) {
            foreach (is_dir($resto) ? (glob("{$resto}/*") ?: []) : [] as $dentro) {
                //RETORNO-IGNORADO: lo comprueba z2 mirando el disco.
                @unlink($dentro);
            }
            //RETORNO-IGNORADO: lo comprueba z2 mirando el disco.
            is_dir($resto) ? @rmdir($resto) : @unlink($resto);
        }
        $check($restos() === [] && $miniaturas() <= $miniaturasAntes, 'z2 no queda ningún archivo ni carpeta de la prueba, ni miniaturas nuevas', (string) json_encode(array_map('basename', $restos())) . " miniaturas {$miniaturasAntes}→" . $miniaturas());
        foreach ($usuarios as $id) {
            $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
            $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            $database->prepare('DELETE FROM `' . \SystemApprovals\Mappers\SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$id]);
        }
        $quedan = (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z1 no queda ningún usuario de la prueba', "usuarios {$quedan}");
    }

    return $balance();

})->setDescription('Los conectores del gestor de archivos ejecutan solo su lista cerrada de comandos: lo demás responde errUnknownCmd en JSON sin ejecutarse, por la consulta, el cuerpo, el cuerpo crudo y la ruta; duplicate con sufijo propio responde errInvName; un comando o un parámetro que no es una cadena simple, errUnknownCmd sin error del servidor. En el editor, quien no tiene la pantalla solo sube y elige (y el cliente no le ofrece el resto), root lo puede todo, y un nombre repetido se guarda con otro nombre sin tocar el primero.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
