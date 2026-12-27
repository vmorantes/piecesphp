<?php

//Lo que se envía tiene que ser texto legible: qué se mira, qué responde, los campos de contraseña de cada ruta y un CSV entero.
//En memoria, con temporales propios y un servidor propio para una petición sin sesión. No escribe en la base.
//@areas nucleo
//@areas src/app/classes/DataImportExportUtility/

use DataImportExportUtility\Controllers\DataTransferController;
use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use Terminal\TestRun;

CliActions::make('unit-tests:core/utf8-input', function ($args) {

    echoTerminal("\e[33m[TEST:Utf8Input] Lo que se envía tiene que ser texto legible\e[39m");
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

    $bad = "zz\xE1";
    $previousPost = $_POST;
    $previousGet = $_GET;
    $files = [];
    $process = null;
    $csv = function (string $content) use (&$files): string {
        $path = (string) tempnam(sys_get_temp_dir(), 'zz-utf8-');
        $files[] = $path;
        if (file_put_contents($path, $content) === false) {
            throw new \RuntimeException("No se pudo escribir {$path}");
        }
        return $path;
    };

    try {
        //──── 1. Qué se mira ───────────────────────────────────────────────────────────────────────
        echoTerminal('[1/4] El recorrido');
        $deep = ['a' => ['b' => [1, null, 2.5, true, ['c' => 'ñandú 😀']]], 7 => 'x', '' => ''];
        $check(Utf8InputMiddleware::firstInvalid($deep) === null && Utf8InputMiddleware::firstInvalid([]) === null, 'a1 CANARIO: texto con tildes, emojis, números, nulos y listas anidadas vale');
        $cases = [
            'un valor' => [['ok' => 'x', 'name' => $bad], 'name'],
            'un valor anidado' => [['name' => ['x' => [['y' => $bad]]]], 'name'],
            'una clave anidada' => [['name' => [$bad => 'x']], 'name'],
            'una clave del primer nivel: no se dice' => [[$bad => 'x'], ''],
            'un nombre con signos: no se dice' => [['<b>' => $bad], ''],
            'una lista' => [[$bad], ''],
        ];
        foreach ($cases as $label => [$data, $expected]) {
            $check(Utf8InputMiddleware::firstInvalid($data) === $expected, "a2 {$label}", var_export(Utf8InputMiddleware::firstInvalid($data), true));
        }
        $check(Utf8InputMiddleware::firstInvalid(['password' => $bad], ['password']) === null, 'a3 un campo exceptuado no se mira');
        $check(Utf8InputMiddleware::firstInvalid(['x' => ['password' => $bad]], ['password']) === 'x' && Utf8InputMiddleware::firstInvalid(['password' => [$bad]], ['password']) === 'password', 'a4 la excepción es solo del primer nivel y solo de un texto');
        $object = new \stdClass();
        $check(Utf8InputMiddleware::firstInvalid(['o' => $object]) === null && Utf8InputMiddleware::firstInvalid(['o' => $object, 'z' => $bad]) === 'z', 'a5 un objeto no se mira, y no tapa lo que sí');

        //──── 2. La petición ───────────────────────────────────────────────────────────────────────
        echoTerminal('[2/4] La petición');
        $_POST = $_GET = [];
        $handler = new class implements RequestHandlerInterface {
            public int $calls = 0;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;
                return new ResponseRoute();
            }
        };
        $middleware = new Utf8InputMiddleware();
        $routeNamed = fn (string $name, array $arguments = []): \Slim\Interfaces\RouteInterface => (clone get_router()->getRouteCollector()->getNamedRoute($name))->prepare($arguments);
        $send = function (string $method, mixed $body = null, string $query = '', ?string $route = null, array $arguments = []) use ($middleware, $handler, $routeNamed): array {
            $request = new RequestRoute($method, (new UriFactory())->createUri('http://localhost/zz' . ($query !== '' ? "?{$query}" : '')), new Headers(), [], [], (new StreamFactory())->createStream(''));
            $request = $request->withParsedBody($body);
            $request = $request->withAttribute('route', $route !== null ? $routeNamed($route, $arguments) : null);
            $before = $handler->calls;
            $response = $middleware->process($request, $handler);
            return [$response->getStatusCode(), $handler->calls - $before, json_decode((string) $response->getBody(), true), (string) $response->getBody()];
        };
        $rejected = fn (array $r): bool => $r[0] === 400 && $r[1] === 0 && ($r[2]['success'] ?? null) === false && ($r[2]['error'] ?? null) === Utf8InputMiddleware::ERROR_CODE && trim((string) ($r[2]['message'] ?? '')) !== '';
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'post'] as $method) {
            $r = $send($method, ['name' => $bad]);
            $check($rejected($r) && ($r[2]['field'] ?? null) === 'name' && !str_contains($r[3], 'zz'), "b1 {$method}: 400, dice el campo, no el valor, y no llega al controlador", $r[3]);
        }
        $r = $send('POST', ['name' => 'ñ'], 'q=%C3%B1');
        $check($r[0] === 200 && $r[1] === 1, 'b2 CANARIO: con texto legible pasa');
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $r = $send($method, ['name' => $bad], 'q=%E1');
            $check($r[0] === 200 && $r[1] === 1, "b3 {$method}: no se mira");
        }
        $r = $send('POST', [], 'q=%E1');
        $check($rejected($r) && !isset($r[2]['field']), 'b4 en la consulta de un envío: 400, sin decir campo', $r[3]);
        $r = $send('POST', null, '', 'users-login-request', ['id' => $bad]);
        $check($rejected($r) && !isset($r[2]['field']), 'b5 en un parámetro de ruta: 400, sin decir campo', $r[3]);
        $_POST = ['name' => $bad];
        $check($rejected($send('POST')), 'b6 en $_POST, aunque el cuerpo analizado no lo traiga');
        $_POST = [];
        $_GET = ['q' => $bad];
        $check($rejected($send('POST')), 'b7 en $_GET, aunque la consulta analizada no lo traiga');
        $_GET = [];
        $check($send('POST', new \SimpleXMLElement('<a>ñ</a>'))[0] === 200, 'b8 un cuerpo XML pasa');

        $json = function (string $raw, string $type = 'application/json', string $route = 'users-login-request') use ($middleware, $handler, $routeNamed): array {
            $body = (new StreamFactory())->createStream($raw);
            $request = new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz'), new Headers(['Content-Type' => $type]), [], [], $body);
            $parsed = json_decode($raw, true);
            $request = $request->withParsedBody(is_array($parsed) ? $parsed : null)->withAttribute('route', $routeNamed($route));
            $before = $handler->calls;
            $response = $middleware->process($request, $handler);
            return [$response->getStatusCode(), $handler->calls - $before, json_decode((string) $response->getBody(), true), (string) $response->getBody(), (string) $body];
        };
        foreach (['application/json', 'Application/JSON; charset=utf-8', 'application/zz+json'] as $type) {
            $r = $json("{\"name\":\"{$bad}\"}", $type);
            $check($rejected($r) && !isset($r[2]['field']), "b9 un {$type} con un byte que no es UTF-8: 400, sin decir campo", $r[3]);
        }
        foreach (['roto pero legible' => '{"name":"ñ"', 'vacío' => '', 'que no es un objeto' => '"ñ"'] as $label => $raw) {
            $r = $json($raw);
            $check($r[0] === 200 && $r[1] === 1 && $r[4] === $raw, "b10 un JSON {$label}: lo contesta el controlador, y puede leer el cuerpo entero", $r[3]);
        }
        $check($json("{$bad}", 'text/plain')[0] === 200, 'b11 un cuerpo crudo que no es JSON no se mira');

        //El orden de src/index.php: el último registrado corre primero, así que tiene que ir antes que el que analiza el cuerpo.
        $index = implode('', array_map(fn (\PhpToken $token): string => $token->isIgnorable() ? '' : $token->text, \PhpToken::tokenize((string) file_get_contents(basepath('index.php')))));
        $barrier = strpos($index, '$app->add(newUtf8InputMiddleware())');
        $parser = strpos($index, '$app->addBodyParsingMiddleware()');
        $check($barrier !== false && $parser !== false && $barrier < $parser, 'b12 src/index.php la registra, y antes que el que analiza el cuerpo', var_export([$barrier, $parser], true));

        //Y servida, con PUT y un formulario: PHP no lo analiza solo, así que solo se ve si la barrera corre después del analizador.
        $put = 'mcp-external-server-other-methods';
        if (get_route_info($put) === null) {
            echoTerminal("   \e[33m" . \Terminal\Distribution::NOT_APPLICABLE . " b13: esta instalación no tiene ninguna ruta PUT sin sesión\e[39m");
        } else {
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            $port = $probe !== false ? (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1) : 0;
            if ($probe !== false) {
                //RETORNO-IGNORADO: la sonda solo servía para que el sistema diera un puerto.
                fclose($probe);
            }
            $public = rtrim(str_replace('\\', '/', basepath('')), '/');
            $router = $csv("<?php\n\$_SERVER['SCRIPT_NAME'] = \$_SERVER['PHP_SELF'] = '/index.php';\nrequire " . var_export("{$public}/index.php", true) . ";\n");
            //Con ARRAY, sin shell intermedio: proc_terminate() mata al servidor.
            $started = $port > 0 ? proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $public, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes) : false;
            $process = $started !== false ? $started : null;
            for ($wait = 0; $wait < 100; $wait++) {
                $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if ($connection !== false) {
                    //RETORNO-IGNORADO: solo se preguntaba si el puerto responde.
                    fclose($connection);
                    break;
                }
                usleep(50000);
            }
            $prefix = rtrim((string) parse_url(baseurl(), \PHP_URL_PATH), '/');
            $path = (string) parse_url((string) get_route($put), \PHP_URL_PATH);
            $path = '/' . ltrim($prefix !== '' && str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path, '/');
            $served = function (string $body) use ($port, $path): array {
                $handle = TestRun::curlInit();
                TestRun::curlSetoptArray($handle, [
                    CURLOPT_URL => "http://127.0.0.1:{$port}{$path}",
                    CURLOPT_CUSTOMREQUEST => 'PUT',
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 60,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
                ]);
                $answer = curl_exec($handle);
                return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), is_string($answer) ? json_decode($answer, true) : null, is_string($answer) ? $answer : ''];
            };
            $r = $served('name=%C3%B1');
            $check($r[0] === 405, 'b13 CANARIO: servida, un PUT legible llega a su ruta (405)', "HTTP {$r[0]} " . substr($r[2], 0, 200));
            $r = $served('name=%E1');
            $check($r[0] === 400 && ($r[1]['error'] ?? null) === Utf8InputMiddleware::ERROR_CODE && ($r[1]['field'] ?? null) === 'name', 'b14 servida, un PUT con un formulario ilegible: 400', "HTTP {$r[0]} " . substr($r[2], 0, 200));
        }

        //──── 3. Los campos de contraseña ──────────────────────────────────────────────────────────
        echoTerminal('[3/4] Los campos de contraseña');
        $declared = Utf8InputMiddleware::declaredPasswordFields();
        //Lo del framework, a mano. Un proyecto puede declarar rutas y campos de más; lo que falte de aquí, falla.
        $expected = [
            'users-login-request' => [['password'], []],
            'users-register-request' => [[], ['password', 'password2']],
            'users-edit-request' => [['current-password'], ['password', 'password2']],
            'users-new-password-create-code' => [[], ['password', 'repassword']],
            'user-system-features-configure-totp' => [['password'], []],
            'api-keys-mine-actions-add' => [['password'], []],
            'api-admin-users-actions' => [['current-password'], ['password', 'password2', 'passwordConfirm', 'repassword']],
        ];
        $expected = array_filter($expected, fn (string $name): bool => get_route_info($name) !== null, \ARRAY_FILTER_USE_KEY);
        $check(isset($expected['users-login-request'], $expected['users-edit-request']), 'p0 CANARIO: las rutas de usuarios están');
        foreach ($expected as $name => [$compared, $new]) {
            $check(array_diff($compared, $declared[$name]['compared'] ?? []) === [] && array_diff($new, $declared[$name]['new'] ?? []) === [], "p2 {$name}: sus campos", (string) json_encode($declared[$name] ?? null));
            foreach ($compared as $field) {
                $check($send('POST', [$field => $bad], '', $name)[0] === 200, "p3 {$name}: la que se compara ({$field}) pasa tal cual");
            }
            foreach ($new as $field) {
                $r = $send('POST', [$field => $bad], '', $name);
                $check($rejected($r) && $r[2]['message'] === Utf8InputMiddleware::message(true) && $r[2]['message'] !== Utf8InputMiddleware::message(), "p4 {$name}: la nueva ({$field}) se rechaza y el mensaje dice que es la contraseña", $r[3]);
            }
            $r = $send('POST', ['zzotro' => $bad] + array_fill_keys($compared, $bad), '', $name);
            $check($rejected($r) && $r[2]['message'] === Utf8InputMiddleware::message() && ($r[2]['field'] ?? null) === 'zzotro', "p5 {$name}: cualquier otro campo se mira igual", $r[3]);
        }
        //Quién compara o fija una contraseña, por tokens. La propia de un proyecto lleva, en su línea o sola en la de encima,
        //un comentario «//CAMPO-DE-CONTRASEÑA: <motivo>»: qué ruta la declaró, o por qué no llega de un formulario.
        $callsIn = function (string $content): array {
            $lines = explode("\n", $content);
            $calls = ['unmarked' => 0, 'marked' => 0];
            $found = [];
            $onLine = [];
            $alone = [];
            foreach (\PhpToken::tokenize($content) as $token) {
                if ($token->is(\T_COMMENT) && preg_match('~^//[ \t]*CAMPO-DE-CONTRASEÑA:[ \t]*\S~u', $token->text) === 1) {
                    $onLine[$token->line] = true;
                    //Al final de otra instrucción es de esa instrucción, no de la siguiente.
                    if (trim($lines[$token->line - 1]) === trim($token->text)) {
                        $alone[$token->line] = true;
                    }
                } elseif ($token->is([\T_STRING, \T_NAME_FULLY_QUALIFIED]) && in_array(mb_strtolower(ltrim($token->text, '\\')), ['password_hash', 'password_verify'], true)) {
                    $found[] = $token->line;
                }
            }
            foreach ($found as $line) {
                $calls[isset($onLine[$line]) || isset($alone[$line - 1]) ? 'marked' : 'unmarked']++;
            }
            return $calls;
        };
        $mark = '//CAMPO-DE-CONTRASEÑA: zz-ruta';
        $forms = [
            'marcada en la línea de encima' => ["{$mark}\n\\password_verify(\$a, \$b);", 0, 1],
            'marcada en su línea' => ["password_hash(\$a, 1); {$mark}", 0, 1],
            'sin marca' => ['password_hash($a, 1);', 1, 0],
            'marca sin motivo' => ["//CAMPO-DE-CONTRASEÑA:\npassword_hash(\$a, 1);", 1, 0],
            'marca al final de la llamada anterior' => ["password_hash(\$a, 1); {$mark}\npassword_hash(\$b, 1);", 1, 1],
            'marca dentro de una cadena, en su línea' => ["\$x = '{$mark}' . password_hash(\$a, 1);", 1, 0],
            'marca dentro de una cadena, encima' => ["\$x = '\n{$mark}\n' . password_hash(\$a, 1);", 1, 0],
            'llamada en un comentario' => ['//password_hash(1)', 0, 0],
        ];
        foreach ($forms as $label => [$code, $unmarked, $marked]) {
            $check($callsIn("<?php\n{$code}\n") === ['unmarked' => $unmarked, 'marked' => $marked], "p6 {$label}", (string) json_encode($callsIn("<?php\n{$code}\n")));
        }
        //Las del framework, por archivo. En el acceso, la segunda comparación es la del usuario que no existe.
        $known = [
            'classes/PiecesPHP/UserSystem/Controllers/UsersController.php' => 5,
            'classes/PiecesPHP/UserSystem/Controllers/RecoveryPasswordController.php' => 1,
            'classes/PiecesPHP/UserSystem/Controllers/UserSystemFeaturesController.php' => 1,
            'classes/PiecesPHP/Mcp/McpReauth.php' => 1,
            //El código de seguridad del doble factor: lo genera el sistema, en ASCII.
            'classes/PiecesPHP/UserSystem/Authentication/OTPHandler.php' => 1,
            'classes/PiecesPHP/UserSystem/ORM/OTPSecretsUsersMapper.php' => 1,
            //De un archivo importado, que se comprueba entero, y al azar.
            'classes/DataImportExportUtility/Definitions/UsersImportDefinition.php' => 1,
            'classes/Terminal/Tasks/GeoLoadFixtureTask.php' => 1,
            'classes/Terminal/Seeding/SeedContext.php' => 1,
            'core/psr4/PiecesPHP/Core/StringManipulate.php' => 1,
            'core/Utilities.php' => 1,
            'core/extensions/recorridos-datos.php' => 1,
        ];
        $root = rtrim(str_replace('\\', '/', app_basepath('')), '/') . '/';
        $undeclared = [];
        $missing = [];
        $seen = 0;
        foreach (['classes', 'controller', 'core', 'config', 'view'] as $directory) {
            if (!is_dir($root . $directory)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = str_replace('\\', '/', (string) $file);
                if (!str_ends_with($path, '.php') || str_contains($path, '/local-tests/')) {
                    continue;
                }
                $relative = substr($path, strlen($root));
                $content = (string) file_get_contents($path);
                if (stripos($content, 'password_') === false && !isset($known[$relative])) {
                    continue;
                }
                $calls = $callsIn($content);
                $seen += $calls['unmarked'] + $calls['marked'];
                if ($calls['unmarked'] > ($known[$relative] ?? 0)) {
                    $undeclared[] = $relative;
                }
                if ($calls['unmarked'] + $calls['marked'] < ($known[$relative] ?? 0)) {
                    $missing[] = $relative;
                }
            }
        }
        $check($seen > 0 && $undeclared === [], 'p7 ninguna llamada sin declarar: declara su campo con passwordFields() y márcala', implode(', ', $undeclared));
        $check($missing === [], 'p8 las del framework siguen donde se conocen', implode(', ', $missing));

        //──── 4. Un CSV entero ─────────────────────────────────────────────────────────────────────
        echoTerminal('[4/4] Un CSV se comprueba entero');
        $size = DataTransferController::CSV_CHUNK_BYTES;
        $notText = DataTransferController::csvProblem($csv("a,b\n\0"));
        $notUTF8 = DataTransferController::csvProblem($csv("a,b\n\xE1"));
        $check($notText !== null && $notUTF8 !== null && $notText !== $notUTF8 && str_contains($notUTF8, 'UTF-8'), 'v1 CANARIO: un byte nulo y una codificación que no es UTF-8 son dos mensajes', "{$notText} / {$notUTF8}");
        foreach (['vacío' => '', 'corto' => "a,ñ\n", 'con BOM' => "\xEF\xBB\xBFa,ñ\n", 'largo' => str_repeat("ñandú,x\n", 40000)] as $label => $content) {
            $check(DataTransferController::csvProblem($csv($content)) === null, "v2 {$label}: vale");
        }
        foreach (['é' => 2, '€' => 3, '😀' => 4] as $letter => $bytes) {
            for ($cut = 1; $cut < $bytes; $cut++) {
                $content = str_repeat('a', $size - $cut) . $letter . 'fin';
                $check(DataTransferController::csvProblem($csv($content)) === null, "v3 «{$letter}» partida tras {$cut} byte(s) entre dos trozos: vale");
            }
        }
        foreach (['tras 8 KB' => str_repeat('a', 9000) . "\xE1b", 'en el segundo trozo' => str_repeat('a', $size + 10) . "\xE1b", 'en el último byte' => str_repeat('a', $size * 2) . "\xE1",
            'justo en el corte' => str_repeat('a', $size - 1) . "\xE1" . 'bc', 'tras una letra buena partida' => str_repeat('a', $size - 1) . "é\xE1b", 'en UTF-16' => "\xFF\xFEa\0"] as $label => $content) {
            $check(DataTransferController::csvProblem($csv($content)) === $notUTF8, "v4 {$label}: se rechaza y dice cómo guardarlo");
        }
        $check(DataTransferController::csvProblem($csv(str_repeat('a', $size + 10) . "\0")) === $notText && !DataTransferController::isTextCsv($csv(str_repeat('a', $size + 10) . "\0")), 'v5 un byte nulo en el segundo trozo: se rechaza');
        $big = $csv(str_repeat(str_repeat('a', 1023) . "\n", 12 * 1024));
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $valid = DataTransferController::isTextCsv($big);
        $used = memory_get_peak_usage() - $before;
        $check($valid && $used < 2 * 1024 * 1024, 'v6 12 MB se comprueban sin cargarlos en memoria', round($used / 1024) . ' KB');

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        if (is_resource($process)) {
            //RETORNO-IGNORADO: si no muere, el temporal del enrutador se borra igual y el puerto era de usar y tirar.
            proc_terminate($process);
            //RETORNO-IGNORADO: tras proc_terminate() el código de salida es el de la señal.
            proc_close($process);
        }
        $_POST = $previousPost;
        $_GET = $previousGet;
        foreach ($files as $file) {
            //RETORNO-IGNORADO: un temporal propio; la comprobación de abajo dice si queda.
            @unlink($file);
        }
        $check(array_filter($files, 'file_exists') === [], 'z no queda ningún temporal');
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];
})->setDescription('Lo que se envía tiene que ser texto legible: qué se mira, los campos de contraseña y un CSV entero')->setEffects([CliActions::EFFECT_FILES])->register();
