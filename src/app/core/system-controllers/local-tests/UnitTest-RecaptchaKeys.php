<?php

//Qué clave elige secretKey(), qué anota una petición mal formada y qué guarda action() según lo que contesta el servicio.
//No sale a la red: Google es aquí un servidor local. La fila de los tokens se cambia unos instantes y se repone tal como estaba.
//@areas src/app/classes/PiecesPHP/GoogleReCaptchaV3/

use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\CustomErrorsHandlers\ErrorSeverity;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\CustomErrorsHandlers\PhpErrorHandler;
use PiecesPHP\Core\Http\HttpClient;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Validation\Parameters\Parameters;
use PiecesPHP\GoogleReCaptchaV3\Controllers\GoogleReCaptchaV3Controller;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/recaptcha-keys', function ($args) {

    echoTerminal("\e[33m[TEST:RecaptchaKeys] reCAPTCHA v3 elige la clave real, luego la de prueba, y sin ninguna rechaza; y una petición mal formada deja un aviso leve; y el servicio que no contesta, ningún resultado\e[39m");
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

    $realOriginal = get_config('GoogleReCaptchaV3SecretKey');
    $pruebaOriginal = get_config('GoogleReCaptchaV3TestSecretKey');

    try {
        echoTerminal('[1/3] GoogleReCaptchaV3Controller::secretKey()');
        set_config('GoogleReCaptchaV3SecretKey', '');
        set_config('GoogleReCaptchaV3TestSecretKey', '');
        $usada = GoogleReCaptchaV3Controller::secretKey();
        $check($usada === null, "q1'. sin la real ni la de prueba, secretKey() da null", var_export($usada, true));
        $check(GoogleReCaptchaV3Controller::verifyTokenCaptcha('zz-token-sin-claves') === false, "q1'. sin claves, verifyTokenCaptcha() rechaza");

        set_config('GoogleReCaptchaV3TestSecretKey', 'zz-secreta-de-prueba-ficticia');
        $usada = GoogleReCaptchaV3Controller::secretKey();
        $check($usada === 'zz-secreta-de-prueba-ficticia', 'q3. sin la real, secretKey() usa la de prueba', var_export($usada, true));

        set_config('GoogleReCaptchaV3SecretKey', 'zz-secreta-real-ficticia');
        $usada = GoogleReCaptchaV3Controller::secretKey();
        $check($usada === 'zz-secreta-real-ficticia', 'q4. con las dos, secretKey() usa la real', var_export($usada, true));
    } catch (\Throwable $exception) {
        $check(false, 'secretKey() sin excepciones', get_class($exception) . ': ' . $exception->getMessage());
    } finally {
        set_config('GoogleReCaptchaV3SecretKey', $realOriginal === false ? null : $realOriginal);
        set_config('GoogleReCaptchaV3TestSecretKey', $pruebaOriginal === false ? null : $pruebaOriginal);
    }

    echoTerminal(' ');

    echoTerminal('[2/3] Una petición mal formada a action()');
    $logDirectory = rtrim((string) constant('LOG_ERRORS_PATH'), '/\\');
    $testRun = GenericHandler::testRun();
    //Las líneas de esta corrida, también en los rotados, por si otro proceso rota a la vez.
    $entries = function () use ($logDirectory, $testRun): array {
        $found = [];
        foreach (array_merge([$logDirectory . '/' . GenericHandler::FILE_ENTRIES], glob($logDirectory . '/olds/error.log.*.jsonl') ?: []) as $file) {
            foreach (explode("\n", (string) @file_get_contents($file)) as $line) {
                $entry = $line !== '' ? json_decode($line, true) : null;
                if (is_array($entry) && ($entry['context']['test'] ?? null) === $testRun) {
                    $found[] = $entry + ['raw' => $line];
                }
            }
        }
        return $found;
    };
    $before = count($entries());
    $mark = 'zz-valor-' . bin2hex(random_bytes(4));
    $answers = [];
    foreach ([[], ['token' => ''], ['token' => '  '], ['token' => [$mark]], ['zzOther' => $mark]] as $body) {
        $request = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-verify'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody($body);
        $response = (new GoogleReCaptchaV3Controller())->action($request, new ResponseRoute());
        $answers[] = [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }
    $required = [200, ['message' => strReplaceTemplate((string) __(Parameters::LANG_GROUP, 'El parámetro %PARAMS% es obligatorio'), ['%PARAMS%' => 'token']), 'verify' => []]];
    $wrongType = fn(string $type): array => [200, ['message' => "El parámetro token ha recibido un tipo no permitido ({$type})", 'verify' => []]];
    $json = fn($value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    $check($answers === [$required, $required, $wrongType('string'), $wrongType('array'), $required], 'm1 responde lo de siempre: 200, el mensaje del parámetro y verify vacío', $json($answers));
    $mine = $entries();
    $new = array_values(array_filter($mine, fn(array $entry): bool => ($entry['type'] ?? null) === 'recaptcha-verify:malformed'));
    $count = GenericHandler::softCounter($logDirectory, (string) ($new[0]['softKey'] ?? ''))['count'] ?? 0;
    $check($testRun !== null && count($new) === 1 && $count === 5 && ($new[0]['level'] ?? null) === ErrorSeverity::LEVEL_SOFT && count($mine) === $before + 1, 'm2 una petición sin token de texto se anota como leve, en un aviso con su cuenta, y no como error grave', $json([$count, count($mine) - $before, array_column($mine, 'type')]));
    $check($new !== [] && str_contains($new[0]['raw'], ' token ') && !str_contains($new[0]['raw'], $mark), 'm3 la línea dice qué parámetro y no el valor recibido', $json($new[0]['raw'] ?? null));

    echoTerminal(' ');

    echoTerminal('[3/3] action() y el servicio: cuánto espera y qué guarda');
    //Contesta según el token; con «zz-mute» acepta y no contesta nunca.
    $serverCode = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
$held = [];
while (($connection = @stream_socket_accept($server, 30)) !== false) {
    $request = '';
    while (!str_contains($request, 'response=zz-') && ($chunk = fread($connection, 8192)) !== false && $chunk !== '') {
        $request .= $chunk;
    }
    if (str_contains($request, 'response=zz-mute')) {
        $held[] = $connection;
        continue;
    }
    $odd = ['zz-html' => '<html>zz</html>', 'zz-text' => '"zz"', 'zz-list' => '[]', 'zz-shape' => '{"score":0.9}', 'zz-refuse' => '{"success":false}'];
    $asked = preg_match('/response=(zz-[a-z]+)/', $request, $match) === 1 ? $match[1] : '';
    $body = isset($odd[$asked]) ? $odd[$asked] : (str_contains($request, 'response=zz-good') ? '{"success":true,"score":0.9}' : (str_contains($request, 'response=zz-low') ? '{"success":true,"score":0.1}' : '{"success":false,"error-codes":["timeout-or-duplicate"]}'));
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
    fclose($connection);
}
PHP;
    $pipes = [];
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=64M', '-r', $serverCode], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $address = is_resource($process) ? trim((string) fgets($pipes[1])) : '';
    $settingsTable = (new SettingsModel())->getModel()->getTable();
    $database = SettingsModel::model()->getDatabase();
    $readRow = function () use ($database, $settingsTable): ?string {
        $statement = $database->prepare("SELECT value FROM `{$settingsTable}` WHERE name = ?");
        $statement->execute([GoogleReCaptchaV3Controller::CONFIG_NAME]);
        $value = $statement->fetchColumn();
        return is_string($value) ? $value : null;
    };
    $writeRow = function (?string $value) use ($database, $settingsTable, $readRow): void {
        if ($value === null) {
            $database->prepare("DELETE FROM `{$settingsTable}` WHERE name = ?")->execute([GoogleReCaptchaV3Controller::CONFIG_NAME]);
        } elseif ($readRow() === null) {
            $database->prepare("INSERT INTO `{$settingsTable}` (name, value) VALUES (?, ?)")->execute([GoogleReCaptchaV3Controller::CONFIG_NAME, $value]);
        } else {
            $database->prepare("UPDATE `{$settingsTable}` SET value = ? WHERE name = ?")->execute([$value, GoogleReCaptchaV3Controller::CONFIG_NAME]);
        }
    };
    //Cuántas sentencias que escriben lleva esta conexión: una escritura con el mismo contenido no se ve en la fila.
    $writes = function () use ($database): int {
        $statement = $database->prepare("SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert', 'Com_update', 'Com_delete', 'Com_replace')");
        $statement->execute();
        return (int) array_sum(array_column($statement->fetchAll(\PDO::FETCH_ASSOC), 'Value'));
    };
    //El controlador de verdad; solo cambia adónde pregunta y cuánto espera.
    $controller = new class($address) extends GoogleReCaptchaV3Controller {
        public ?int $timeout = null;
        public string $baseURL = '';
        public function __construct(private string $address)
        {
            parent::__construct();
        }
        protected function verificationClient(): HttpClient
        {
            $client = parent::verificationClient();
            $timeout = $client->timeout(null);
            $this->timeout = is_int($timeout) ? $timeout : null;
            $property = new \ReflectionProperty(HttpClient::class, 'baseURL');
            $this->baseURL = (string) $property->getValue($client);
            $property->setValue($client, "http://{$this->address}/");
            if ($this->timeout !== null) {
                //RETORNO-IGNORADO: devuelve el propio cliente.
                $client->timeout(1);
            }
            return $client;
        }
    };
    $verify = function (string $token) use ($controller, $writes): array {
        $request = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-verify'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody(['token' => $token]);
        $before = $writes();
        $start = microtime(true);
        $body = json_decode((string) $controller->action($request, new ResponseRoute())->getBody(), true);
        return ['body' => $body, 'success' => $body['verify']['success'] ?? null, 'token' => $body['verify']['token'] ?? null, 'writes' => $writes() - $before, 'seconds' => microtime(true) - $start];
    };
    $names = fn(): array => array_column((array) json_decode((string) $readRow(), true), 'token');
    $rowBefore = $readRow();
    $idStatement = $database->prepare("SELECT id FROM `{$settingsTable}` WHERE name = ?");
    $readId = function () use ($idStatement): int {
        $idStatement->execute([GoogleReCaptchaV3Controller::CONFIG_NAME]);
        return (int) $idStatement->fetchColumn();
    };
    $idBefore = $readId();
    try {
        set_config('GoogleReCaptchaV3SecretKey', 'zz-secreta-ficticia');
        if ($address === '') {
            throw new \RuntimeException('el servidor local no arranca');
        }
        $graves = fn(): int => count(array_filter($entries(), fn(array $entry): bool => ($entry['level'] ?? null) !== ErrorSeverity::LEVEL_SOFT));
        $gravesBefore = $graves();
        $local = $verify('zz-mute-local');
        //Fuera de local un aviso de PHP no aborta: se anota como leve y sigue.
        set_error_handler(fn(int $type, string $message, string $file, int $line): bool => PhpErrorHandler::handle($type, $message, $file, $line, false));
        try {
            $remote = $verify('zz-mute-remote');
        } finally {
            restore_error_handler();
        }
        $check($controller->timeout === 8 && $controller->baseURL === 'https://www.google.com/recaptcha/api/', 't1 pregunta a Google y le espera 8 s, menos que los 10 del adaptador', $json([$controller->timeout, $controller->baseURL]));
        $nothing = ['message' => '', 'verify' => []];
        $check([$local['body'], $remote['body']] === [$nothing, $nothing] && $local['writes'] + $remote['writes'] === 0 && max($local['seconds'], $remote['seconds']) < 3, 't2 si no contesta, a su tope responde con `verify` vacío, que no es un rechazo, en local y fuera (aquí, con el tope en 1 s)', $json([$local, $remote]));
        $check($graves() === $gravesBefore, 't3 y no deja un error grave', (string) ($graves() - $gravesBefore));

        $date = fn(string $when): string => (new \DateTime())->modify($when)->format('Y-m-d H:i:s');
        $fresh = ['date' => $date('-10 minutes'), 'token' => 'zz-fresh'];
        $writeRow((string) json_encode([$fresh]));
        $row = $readRow();
        $rejected = [$verify('zz-low'), $verify('zz-error')];
        $check(array_column($rejected, 'success') === [false, false] && array_column($rejected, 'writes') === [0, 0] && $readRow() === $row, 't4 un token rechazado no escribe: la fila queda igual', $json([$rejected, $readRow()]));
        $odd = [];
        foreach (['zz-html', 'zz-text', 'zz-list', 'zz-shape'] as $token) {
            $odd[$token] = $verify($token);
        }
        $check(array_column($odd, 'body') === array_fill(0, 4, $nothing) && array_sum(array_column($odd, 'writes')) === 0 && $readRow() === $row, 't9 lo que no es un resultado (una página, un texto, una lista, un objeto sin `success`) va igual, y no guarda el token', $json($odd));
        $refused = $verify('zz-refuse');
        $check([$rejected[0]['token'], $rejected[1]['token'], $refused['success'], $refused['token']] === ['zz-low', 'zz-error', false, 'zz-refuse'], 't10 y un rechazo de verdad lleva `success` false y su token, también si no trae puntuación', $json([$rejected, $refused]));
        $good = $verify('zz-good');
        $check($good['success'] === true && $good['writes'] > 0 && $names() === ['zz-fresh', 'zz-good'], 't5 uno bueno entra, junto a los que había', $json([$good, $readRow()]));
        $writeRow((string) json_encode([['date' => $date('-61 minutes'), 'token' => 'zz-expired'], $fresh]));
        $expired = $verify('zz-low');
        $check($expired['success'] === false && $expired['writes'] > 0 && $names() === ['zz-fresh'], 't6 y uno caducado sale, aunque el que llega se rechace', $json([$expired, $readRow()]));
        //Una fila que action() no puede leer: su excepción llega al `catch` general.
        $secret = 'zz-fecha-' . bin2hex(random_bytes(4));
        $writeRow((string) json_encode([['date' => $secret, 'token' => 'zz-x']]));
        $gravesBefore = $graves();
        $broken = $verify('zz-low')['body'];
        $raw = $json(array_column($entries(), 'raw'));
        $pattern = '/^' . str_replace('zz\-ref', '\S+', preg_quote(CustomSlimErrorHandler::genericMessage('zz-ref'), '/')) . '$/u';
        $message = (string) ($broken['message'] ?? '');
        $check($broken === ['message' => $message, 'verify' => []] && preg_match($pattern, $message) === 1 && !str_contains($message, $secret), 't11 un error interno responde con el mensaje genérico y su referencia, sin el texto de la excepción', $json($broken));
        $check($graves() === $gravesBefore + 1 && str_contains($raw, $secret), 't12 y queda anotado como grave, con su texto', $json([$graves() - $gravesBefore, str_contains($raw, $secret)]));
        $writeRow(null);
        $absent = [$verify('zz-low'), $readRow()];
        $created = [$verify('zz-good'), $names()];
        $check($absent[0]['writes'] === 0 && $absent[1] === null && $created[1] === ['zz-good'], 't7 sin fila, un rechazo no la crea y uno bueno sí', $json([$absent, $created]));
    } catch (\Throwable $exception) {
        $check(false, 'action() sin excepciones', get_class($exception) . ': ' . $exception->getMessage());
    } finally {
        $writeRow($rowBefore);
        if ($rowBefore !== null) {
            $database->prepare("UPDATE `{$settingsTable}` SET id = ? WHERE name = ?")->execute([$idBefore, GoogleReCaptchaV3Controller::CONFIG_NAME]);
        }
        SettingsModel::forgetCache();
        set_config('GoogleReCaptchaV3SecretKey', $realOriginal === false ? null : $realOriginal);
        if (is_resource($process)) {
            //RETORNO-IGNORADO: si ya había terminado, no queda nada que parar.
            proc_terminate($process);
        }
    }
    $check($readRow() === $rowBefore && $readId() === $idBefore, 't8 la fila de los tokens queda tal como estaba');

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('reCAPTCHA v3 elige la clave real, luego la de prueba, y sin ninguna rechaza; y una petición mal formada deja un solo aviso leve; si el servicio no contesta, a su tope va sin resultado; y solo se guarda lo que cambia.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
