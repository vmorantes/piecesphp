<?php

//«Actualizar modelos» de un proveedor SIN GUARDAR (Configuración › IA), con un cliente HTTP simulado: sin red. Escribe la
//caché de modelos (la repone por sha1) y crea dos usuarios zz-agente-modelos-* que borra.
//@areas nucleo
//@requires-config type:2

use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\AI\AIGateway;
use PiecesPHP\AI\Providers\AIProviderCatalog;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/ai-unsaved-models', function ($args) {

    echoTerminal("\e[33m[TEST:AIUnsavedModels] Los modelos de un proveedor sin guardar, con un cliente HTTP simulado\e[39m");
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

    /** @var \ArrayObject<string,mixed> $captura */
    $captura = new \ArrayObject();
    $cliente = new class ($captura) implements \Psr\Http\Client\ClientInterface {
        public int $status = 200;
        public string $body = '';

        public function __construct(private \ArrayObject $captura)
        {
        }

        public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
        {
            $this->captura['url'] = (string) $request->getUri();
            $this->captura['headers'] = array_change_key_case($request->getHeaders(), \CASE_LOWER);
            return new \GuzzleHttp\Psr7\Response($this->status, ['Content-Type' => 'application/json'], $this->body);
        }
    };

    $database = (new BaseModel())->getDatabase();
    if (!$check($database !== null, 'c0 hay conexión a la base')) {
        return ['success' => false, 'message' => "{$passed}/" . ($passed + $failed)];
    }
    $leerFilaModelos = function () use ($database): ?array {
        $consulta = $database->prepare('SELECT * FROM `pcsphp_app_config` WHERE BINARY `name` = ?');
        $consulta->execute([AIGateway::MODELS_CONFIG_NAME]);
        $leida = $consulta->fetch(\PDO::FETCH_ASSOC);
        return $leida === false ? null : $leida;
    };
    $filaModelos = $leerFilaModelos();
    $cacheAntes = AIGateway::modelsCache();
    $configAntes = get_config(AIGateway::MODELS_CONFIG_NAME);
    $registroErrores = rtrim((string) (defined('LOG_ERRORS_PATH') ? LOG_ERRORS_PATH : ''), '/') . '/' . GenericHandler::FILE_ENTRIES;
    $tamRegistro = function () use ($registroErrores): int {
        clearstatcache();
        return is_file($registroErrores) ? (int) filesize($registroErrores) : 0;
    };
    $nuevoEnRegistro = function (int $desde) use ($registroErrores): string {
        clearstatcache();
        return is_file($registroErrores) ? (string) file_get_contents($registroErrores, false, null, $desde) : '';
    };
    $peticion = fn(array $cuerpo): RequestRoute => (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-modelos'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody($cuerpo)->withAttribute('route', null);
    $modelos = function (array $cuerpo) use ($peticion): array {
        $respuesta = (new SettingsController())->aiProviderModels($peticion($cuerpo), new ResponseRoute());
        $crudo = (string) $respuesta->getBody();
        $json = json_decode($crudo, true);
        return ['json' => is_array($json) ? $json : [], 'crudo' => $crudo];
    };

    try {
        AIGateway::setProviderHttpClientForTesting($cliente);

        //─── 1 · La lista con la clave escrita ───────────────────────────────────────────────────
        echoTerminal('[1] Sin id, con el tipo y la clave escrita: la lista del proveedor, sin la clave y sin dejar nada');
        $clave = 'zz-clave-sin-guardar-' . bin2hex(random_bytes(4));
        $cliente->status = 200;
        $cliente->body = (string) json_encode(['object' => 'list', 'data' => [['id' => 'zz-modelo-b'], ['id' => 'zz-modelo-a']]]);
        $captura->exchangeArray([]);
        $tamAntes = $tamRegistro();
        $bien = $modelos(['id' => '', 'type' => 'openai', 'keySource' => 'stored', 'key' => $clave]);
        $vista = $captura->getArrayCopy();
        $check(($bien['json']['ok'] ?? null) === true && ($bien['json']['models'] ?? null) === ['zz-modelo-a', 'zz-modelo-b'] && array_key_exists('fetchedAt', $bien['json']) && $bien['json']['fetchedAt'] === null, '1a ok, con los modelos del proveedor ordenados', $bien['crudo']);
        $check(($vista['url'] ?? null) === 'https://api.openai.com/v1/models' && ($vista['headers']['authorization'][0] ?? null) === "Bearer {$clave}", '1b la petición sale con ESA clave a la dirección de su tipo', (string) ($vista['url'] ?? ''));
        $check(mb_strpos($bien['crudo'], $clave) === false && mb_strpos($nuevoEnRegistro($tamAntes), $clave) === false, '1c la clave no está en la respuesta ni en lo nuevo del registro de errores');
        $check(AIGateway::modelsCache() === $cacheAntes, '1d DISCRIMINANTE: la caché de modelos queda como estaba (la lista de paso se quita)', (string) json_encode(array_keys(AIGateway::modelsCache())));

        //─── 2 · La clave mala ───────────────────────────────────────────────────────────────────
        echoTerminal('[2] Un 401: «el proveedor rechazó la clave», sin la clave ni el cuerpo');
        $marcador = 'zz-marcador-' . bin2hex(random_bytes(4));
        $cliente->status = 401;
        $cliente->body = (string) json_encode(['error' => ['message' => "Incorrect API key {$marcador}"]]);
        $tamAntes = $tamRegistro();
        $mala = $modelos(['type' => 'openai', 'key' => $clave]);
        $check(($mala['json']['ok'] ?? null) === false && ($mala['json']['message'] ?? null) === __('ai', 'El proveedor rechazó la clave.') && ($mala['json']['models'] ?? null) === [], '2a ok false con su motivo y sin modelos', $mala['crudo']);
        $check(mb_strpos($mala['crudo'], $clave) === false && mb_strpos($mala['crudo'], $marcador) === false && mb_strpos($nuevoEnRegistro($tamAntes), $clave) === false && AIGateway::modelsCache() === $cacheAntes, '2b ni la clave ni el cuerpo del proveedor en la respuesta ni en el registro; la caché como estaba');

        //─── 3 · Las defensas de «Probar», antes de la red ───────────────────────────────────────
        echoTerminal('[3] Las mismas defensas que «Probar»: dirección, clave del archivo, sin clave, sin tipo');
        $cliente->status = 200;
        $sinRed = [
            'direccion' => [['type' => AIProviderCatalog::TYPE_CUSTOM, 'baseUrl' => 'http://otro.example/v1', 'key' => $clave], __('appConfig', 'La dirección base no vale: https://, o http://localhost o http://127.0.0.1.')],
            'archivo' => [['type' => AIProviderCatalog::TYPE_CUSTOM, 'baseUrl' => 'https://zz-ajeno.example/v1', 'keySource' => 'file', 'keyFile' => 'openai'], __('appConfig', 'Guarda el proveedor para pedir sus modelos con la clave del archivo.')],
            'sinClave' => [['type' => 'openai', 'key' => '  '], __('appConfig', 'Escribe la clave para pedir sus modelos.')],
            'sinTipo' => [['type' => 'zz-no-existe', 'key' => $clave], __('appConfig', 'Elige el tipo del proveedor.')],
            'cabecera' => [['type' => AIProviderCatalog::TYPE_CUSTOM, 'baseUrl' => 'https://zz.example/v1', 'keyHeader' => "X-Zz\nOtra", 'key' => $clave], __('appConfig', 'Los datos del proveedor no valen: revisa la cabecera de la clave.')],
        ];
        $malos = [];
        foreach ($sinRed as $caso => [$cuerpo, $esperado]) {
            $captura->exchangeArray([]);
            $respuesta = $modelos($cuerpo);
            if (($respuesta['json']['ok'] ?? null) !== false || ($respuesta['json']['message'] ?? null) !== $esperado || $captura->getArrayCopy() !== [] || mb_strpos($respuesta['crudo'], $clave) !== false) {
                $malos[] = "{$caso}: " . $respuesta['crudo'];
            }
        }
        $check($malos === [], '3a dirección ajena por http, clave del archivo, sin clave, tipo desconocido y cabecera mala: su motivo y el cliente simulado NO recibe nada', implode(' · ', $malos));
        $captura->exchangeArray([]);
        $cliente->body = (string) json_encode(['data' => [['id' => 'zz-local']]]);
        $propio = $modelos(['type' => AIProviderCatalog::TYPE_CUSTOM, 'baseUrl' => 'https://zz-propio.example/v1/', 'keyHeader' => 'X-Zz-Key', 'key' => $clave]);
        $vistaPropia = $captura->getArrayCopy();
        $check(($propio['json']['ok'] ?? null) === true && ($vistaPropia['url'] ?? null) === 'https://zz-propio.example/v1/models' && ($vistaPropia['headers']['x-zz-key'][0] ?? null) === $clave && !isset($vistaPropia['headers']['authorization']) && AIGateway::modelsCache() === $cacheAntes, '3b un «Personalizado» sin guardar: su dirección + /models y la clave en su cabecera; la caché como estaba', (string) ($vistaPropia['url'] ?? ''));
        $desconocido = $modelos(['id' => 'zz-no-guardado', 'type' => 'openai', 'key' => $clave]);
        $check(($desconocido['json']['message'] ?? null) === __('appConfig', 'Guarda el proveedor para actualizar sus modelos.'), '3c con un id que no está guardado, lo de siempre: «guarda el proveedor»', $desconocido['crudo']);

        //─── 4 · Una clave con un salto: el registro de errores no la lleva ──────────────────────
        echoTerminal('[4] Una clave con «\n»: el mensaje genérico, y ni la respuesta ni el registro de errores la llevan');
        $marcadorSalto = 'zz-clave-salto-' . bin2hex(random_bytes(4));
        $tamAntes = $tamRegistro();
        $conSalto = $modelos(['type' => 'openai', 'key' => "{$marcadorSalto}\nresto"]);
        $nuevo = $nuevoEnRegistro($tamAntes);
        $check(($conSalto['json']['ok'] ?? null) === false && mb_strpos($conSalto['crudo'], $marcadorSalto) === false && $nuevo !== '' && mb_strpos($nuevo, $marcadorSalto) === false && AIGateway::modelsCache() === $cacheAntes, '4a ok false; lo nuevo del registro de errores existe y no lleva la clave', 'nuevo en el registro: ' . strlen($nuevo) . ' bytes');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        AIGateway::setProviderHttpClientForTesting(null);
        set_config(AIGateway::MODELS_CONFIG_NAME, $configAntes);
        //RETORNO-IGNORADO: se repone la fila tal cual; lo comprueba z0.
        $database->prepare('DELETE FROM `pcsphp_app_config` WHERE BINARY `name` = ?')->execute([AIGateway::MODELS_CONFIG_NAME]);
        if ($filaModelos !== null) {
            $columnas = implode('`, `', array_keys($filaModelos));
            $marcas = implode(', ', array_fill(0, count($filaModelos), '?'));
            //RETORNO-IGNORADO: se repone la fila tal cual; lo comprueba z0.
            $database->prepare("INSERT INTO `pcsphp_app_config` (`{$columnas}`) VALUES ({$marcas})")->execute(array_values($filaModelos));
        }
    }
    $check($leerFilaModelos() === $filaModelos, 'z0 la fila de la caché de modelos, como estaba');

    //─── 5 · Por HTTP: el permiso de la pantalla, sin salir a la red ─────────────────────────────
    echoTerminal('[5] Por HTTP: con el permiso de la pantalla responde; sin él, o sin sesión, no; y la clave no queda en ningún sitio');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    if ($check($base !== '', '5 hay una base HTTP', $base)) {
        $camino = fn(string $url): string => '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
        $http = function (string $path, array $cabeceras, ?array $formulario = null) use ($base): array {
            $handle = \Terminal\TestRun::curlInit();
            $opciones = [
                CURLOPT_URL => $base . '/' . ltrim($path, '/'),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => $cabeceras,
            ];
            if ($formulario !== null) {
                $opciones[CURLOPT_POST] = true;
                $opciones[CURLOPT_POSTFIELDS] = http_build_query($formulario);
            }
            \Terminal\TestRun::curlSetoptArray($handle, $opciones);
            $respuesta = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $tamCabecera = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
            //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
            $respuesta = is_string($respuesta) ? $respuesta : '';
            $cuerpo = substr($respuesta, $tamCabecera);
            return ['status' => $status, 'body' => $cuerpo, 'json' => json_decode($cuerpo, true)];
        };
        $prefijo = 'zz-agente-modelos-' . bin2hex(random_bytes(3));
        $contrasena = bin2hex(random_bytes(12)) . 'Aa1!';
        $usuarios = [];
        $tablaUsuarios = UsersModel::TABLE;
        $tablaIntentos = LoginAttemptsModel::TABLE;
        $maxIntento = (int) $database->query("SELECT COALESCE(MAX(id), 0) FROM `{$tablaIntentos}`")->fetchColumn();
        $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
        try {
            $tokens = [];
            foreach (['admin' => UsersModel::TYPE_USER_ADMIN_GRAL, 'general' => UsersModel::TYPE_USER_GENERAL] as $quien => $tipo) {
                $u = new UsersModel();
                $u->username = "{$prefijo}-{$quien}";
                $u->email = "{$prefijo}-{$quien}@example.com";
                $u->password = password_hash($contrasena, \PASSWORD_DEFAULT);
                $u->firstname = 'Zz';
                $u->secondname = '';
                $u->firstLastname = 'Agente';
                $u->secondLastname = '';
                $u->type = $tipo;
                $u->status = UsersModel::STATUS_USER_ACTIVE;
                $u->failedAttempts = 0;
                $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
                $u->createdAt = new \DateTime();
                $u->modifiedAt = $u->createdAt;
                $u->save();
                $usuarios[] = (int) $u->id;
                $acceso = $http($camino((string) UsersController::routeName('login-request')), ['X-Requested-With: XMLHttpRequest'], ['username' => "{$prefijo}-{$quien}", 'password' => $contrasena, 'twoFactor' => '']);
                $tokens[$quien] = is_string($acceso['json']['token'] ?? null) ? SessionToken::headerName() . ': ' . $acceso['json']['token'] : '';
            }
            $check($tokens['admin'] !== '' && $tokens['general'] !== '', '5a CANARIO: los dos usuarios de la prueba entran');
            $ruta = $camino((string) SettingsController::routeName('integrations-ai-provider-models'));
            $claveHttp = 'zz-clave-http-' . bin2hex(random_bytes(4));
            //Una dirección que no vale: la ruta responde sin salir a la red (el servidor no tiene el cliente simulado).
            $sinSalir = ['id' => '', 'type' => AIProviderCatalog::TYPE_CUSTOM, 'baseUrl' => 'http://otro.example/v1', 'key' => $claveHttp];
            $tamAntes = $tamRegistro();
            $conPermiso = $http($ruta, [$tokens['admin'], 'X-Requested-With: XMLHttpRequest'], $sinSalir);
            $check($conPermiso['status'] === 200 && ($conPermiso['json']['ok'] ?? null) === false && ($conPermiso['json']['message'] ?? null) === __('appConfig', 'La dirección base no vale: https://, o http://localhost o http://127.0.0.1.') && mb_strpos($conPermiso['body'], $claveHttp) === false, '5b con el permiso de la pantalla: 200 y {ok: false} con el motivo de la dirección, sin la clave', "HTTP {$conPermiso['status']} · " . mb_substr($conPermiso['body'], 0, 160));
            $sinPermiso = $http($ruta, [$tokens['general'], 'X-Requested-With: XMLHttpRequest'], $sinSalir);
            $check(in_array($sinPermiso['status'], [302, 403, 404], true) && ($sinPermiso['json']['ok'] ?? null) !== false, '5c un usuario general (sin el permiso de la pantalla): denegado', "HTTP {$sinPermiso['status']}");
            $sinSesion = $http($ruta, ['X-Requested-With: XMLHttpRequest'], $sinSalir);
            $check(in_array($sinSesion['status'], [302, 401, 403, 404], true) && ($sinSesion['json']['ok'] ?? null) !== false, '5d sin sesión (lo que manda otro sitio: la cookie es SameSite=Lax y no viaja): denegado', "HTTP {$sinSesion['status']}");
            $pantalla = $http($camino((string) SettingsController::routeName('integrations-ai')), [$tokens['admin']]);
            $logs = $database->prepare('SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND (CAST(`textMessage` AS CHAR) LIKE ? OR CAST(`textMessageVariables` AS CHAR) LIKE ? OR CAST(`meta` AS CHAR) LIKE ?)');
            $logs->execute([$maxLog, "%{$claveHttp}%", "%{$claveHttp}%", "%{$claveHttp}%"]);
            $check($pantalla['status'] === 200 && mb_strpos($pantalla['body'], 'data-ai-type-models="') !== false && mb_strpos($pantalla['body'], $claveHttp) === false && mb_strpos($nuevoEnRegistro($tamAntes), $claveHttp) === false && (int) $logs->fetchColumn() === 0, '5e la clave no está en el HTML de la pantalla, ni en lo nuevo del registro de errores, ni en el de acciones; la plantilla lleva las listas de respaldo por tipo');
        } catch (\Throwable $e) {
            $check(false, 'la parte HTTP corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
        } finally {
            try {
                if ($usuarios !== []) {
                    $marcas = implode(',', array_fill(0, count($usuarios), '?'));
                    $database->prepare('DELETE FROM `' . UserSessions::TABLE . "` WHERE userID IN ({$marcas})")->execute($usuarios);
                    $database->prepare("DELETE FROM `{$tablaIntentos}` WHERE id > ? AND (userID IN ({$marcas}) OR usernameAttempt LIKE ?)")->execute(array_merge([$maxIntento], $usuarios, ["{$prefijo}%"]));
                    $database->prepare('DELETE FROM `' . LogsMapper::TABLE . "` WHERE id > ? AND createdBy IN ({$marcas})")->execute(array_merge([$maxLog], $usuarios));
                    //Crear el usuario abre su aprobación: sin esto quedaría una fila huérfana por corrida.
                    $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . "` WHERE referenceTable = ? AND referenceValue IN ({$marcas})")->execute(array_merge([$tablaUsuarios], array_map('strval', $usuarios)));
                    $database->prepare("DELETE FROM `{$tablaUsuarios}` WHERE id IN ({$marcas})")->execute($usuarios);
                }
            } catch (\Throwable $e) {
                $check(false, 'z1 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
            }
            $consulta = $database->prepare("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE ?");
            $consulta->execute(["{$prefijo}%"]);
            $check((int) $consulta->fetchColumn() === 0, 'z2 no quedan los usuarios de la prueba');
        }
    }
    echoTerminal('');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('«Actualizar modelos» de un proveedor sin guardar, sin red: la lista con la clave escrita, un 401, las defensas de «Probar» antes de la red, la clave fuera de la respuesta, del registro de errores, del de acciones y del HTML, y el permiso de la pantalla por HTTP. Repone la caché de modelos y borra sus usuarios zz-agente-modelos-*.')->setEffects([CliActions::EFFECT_DATABASE])->register();
