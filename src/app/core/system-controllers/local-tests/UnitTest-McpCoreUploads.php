<?php

//El núcleo del MCP para uso real (ADR 0102): wireSchema(), instructions, el ticket y las guardas que abre solo completeWithFiles().
//En proceso: crea herramientas zz_jtv_, una ruta zz-jtv- y un temporal, y lo borra todo con sus filas del registro de eventos.
//@areas nucleo

use EventsLog\Mappers\LogsMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Mcp\ExternalServer;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Mcp\McpRouteDispatcher;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Mcp\McpUploadTicketIssuer;
use PiecesPHP\Core\Mcp\PanelServer;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;

CliActions::make('unit-tests:core/mcp-core-uploads', function ($args) {

    echoTerminal("\e[33m[TEST:McpCoreUploads] El núcleo del MCP para uso real: esquema, instrucciones, tickets y las guardas de archivos\e[39m");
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
    $lanza = function (callable $accion): ?\Throwable {
        try {
            $accion();
        } catch (\Throwable $e) {
            return $e;
        }
        return null;
    };

    $database = (new BaseModel())->getDatabase();
    $rootId = $database instanceof \PDO ? (int) $database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE type = ' . UsersModel::TYPE_USER_ROOT . ' AND status = ' . UsersModel::STATUS_USER_ACTIVE . ' ORDER BY id LIMIT 1')->fetchColumn() : 0;
    if (!$check($database instanceof \PDO && McpRouteDispatcher::routesAreRegistered() && $rootId > 0, 'c0 hay conexión, las rutas están registradas y hay un root activo (solo se lee su id)')) {
        return $balance();
    }

    $sello = bin2hex(random_bytes(3));
    $marca = "zz_jtv_{$sello}";
    $ruta = "zz-jtv-{$sello}-accion";
    $claveArchivos = "{$marca}_archivos";
    $claveSin = "{$marca}_sin";
    $claveLectura = "{$marca}_lectura";
    $claves = [$claveArchivos, $claveSin, $claveLectura];
    $instrucciones = ["{$marca}_general", "{$marca}_archivos", "{$marca}_otra", "{$marca}_panel", "{$marca}_d", "{$marca}_e", "{$marca}_f", "{$marca}_larga"];
    $keyId = 987654;
    $temporal = rtrim(sys_get_temp_dir(), '/') . "/{$marca}-archivos";
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $antes = ['current_user' => get_config('current_user'), 'stored' => get_config('pcsphp_current_user_stored'), 'routes' => get_config('_routes_')];
    $rolesPropiedad = new \ReflectionProperty(Roles::class, 'roles');
    $rolesAntes = $rolesPropiedad->getValue();
    $ejecuciones = 0;

    try {
        //─── s · wireSchema() ─────────────────────────────────────────────────────────────────────
        echoTerminal('[s] wireSchema(): properties vacío viaja como objeto');
        $vacio = ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
        $lectura = new McpTool($claveLectura, 'Zz lectura', 'Zz', $vacio, 'admin', fn(UserDataPackage $u, array $a): array => ['zz' => 1], McpTool::EFFECT_READ, [McpTool::AUDIENCE_EXTERNAL]);
        $enCable = (string) json_encode($lectura->definition());
        $check(str_contains($enCable, '"properties":{}') && (string) json_encode(McpProtocol::wireSchema($vacio)) === '{"type":"object","properties":{},"additionalProperties":false}', 's1 DISCRIMINANTE: definition() y wireSchema() emiten "properties":{} (objeto), no []', $enCable);
        $conPropiedad = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => false];
        $check(McpProtocol::wireSchema($conPropiedad) === $conPropiedad, 's2 con propiedades, el esquema sale tal cual');
        $conObjeto = ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
        $check(McpProtocol::schemaProblem($conObjeto) === null && (new McpTool("{$marca}_obj", 'Zz', 'Zz', $conObjeto, 'admin', fn(UserDataPackage $u, array $a): array => []))->inputSchema()['properties'] === [], 's3 schemaProblem() acepta un {} vacío y la herramienta lo guarda como []');
        $check(McpProtocol::schemaProblem(['type' => 'object', 'properties' => new \stdClass(), 'required' => ['x'], 'additionalProperties' => false]) !== null, 's4 con {} vacío, un required que nombra algo sigue siendo un error (sin TypeError)');
        echoTerminal(' ');

        //─── f · fileField() sin tope en PHP ──────────────────────────────────────────────────────
        echoTerminal('[f] fileField() con PHP sin tope (post_max_size y upload_max_filesize a 0) y sin maxMegabytes');
        //En otro proceso: los dos topes no se cambian en tiempo de ejecución. Sin el tope propio lanzaba y tumbaba el arranque.
        $codigo = 'require ' . var_export(basepath('vendor/autoload.php'), true) . '; try { echo json_encode(["topes" => [ini_get("post_max_size"), ini_get("upload_max_filesize")], "maxBytes" => \PiecesPHP\Core\Mcp\McpTool::fileField("document", "Zz", true, [\PiecesPHP\Core\Forms\FileValidator::TYPE_ANY])["maxBytes"]]); } catch (\Throwable $e) { echo json_encode(["lanza" => $e->getMessage()]); }';
        $proceso = proc_open([PHP_BINARY, '-d', 'post_max_size=0', '-d', 'upload_max_filesize=0', '-r', $codigo], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias);
        $salidaHijo = is_resource($proceso) ? (string) stream_get_contents($tuberias[1]) : '';
        if (is_resource($proceso)) {
            //RETORNO-IGNORADO: tubo propio de la prueba, ya leído.
            fclose($tuberias[1]);
            //RETORNO-IGNORADO: lo que cuenta es la salida, que comprueba f1.
            proc_close($proceso);
        }
        $hijo = json_decode($salidaHijo, true);
        $check(is_array($hijo) && ($hijo['topes'] ?? null) === ['0', '0'] && ($hijo['maxBytes'] ?? null) === McpTool::DEFAULT_FILE_MAX_MEGABYTES * 1000 * 1000 && McpTool::DEFAULT_FILE_MAX_MEGABYTES * 1000 * 1000 === 64000000, 'f1 DISCRIMINANTE: no lanza y el tope es el propio de McpTool (64 MB = 64000000 bytes)', $salidaHijo);
        echoTerminal(' ');

        //─── i · Las instrucciones ───────────────────────────────────────────────────────────────
        echoTerminal('[i] registerInstructions() e instructionsFor(): solo lo de las herramientas visibles, con tope');
        McpToolRegistry::registerInstructions("{$marca}_general", McpTool::AUDIENCE_EXTERNAL, fn(): string => "ZZ-GENERAL-{$sello}", []);
        McpToolRegistry::registerInstructions("{$marca}_archivos", McpTool::AUDIENCE_EXTERNAL, fn(): string => "ZZ-ARCHIVOS-{$sello}", [$claveArchivos]);
        McpToolRegistry::registerInstructions("{$marca}_otra", McpTool::AUDIENCE_EXTERNAL, fn(): string => "ZZ-OTRA-{$sello}", ["{$marca}_no_existe"]);
        McpToolRegistry::registerInstructions("{$marca}_panel", McpTool::AUDIENCE_ASSISTANT, fn(): string => "ZZ-PANEL-{$sello}", [$claveArchivos]);
        $soloMias = fn(string $texto): string => implode('|', array_values(array_filter(explode("\n\n", $texto), fn(string $p): bool => str_contains($p, $sello))));
        $check($soloMias(McpToolRegistry::instructionsFor(McpTool::AUDIENCE_EXTERNAL, [$claveArchivos])) === "ZZ-GENERAL-{$sello}|ZZ-ARCHIVOS-{$sello}", 'i1 DISCRIMINANTE: con la herramienta visible, el general y el suyo; ni el de otra herramienta ni el del panel');
        $check($soloMias(McpToolRegistry::instructionsFor(McpTool::AUDIENCE_EXTERNAL, [])) === "ZZ-GENERAL-{$sello}", 'i2 sin herramientas visibles, solo el general');
        $check($lanza(fn() => McpToolRegistry::registerInstructions("{$marca}_general", McpTool::AUDIENCE_EXTERNAL, fn(): string => 'x', [])) instanceof \InvalidArgumentException && $lanza(fn() => McpToolRegistry::registerInstructions("{$marca}_x", 'zz-publico', fn(): string => 'x', [])) instanceof \InvalidArgumentException, 'i3 un id repetido o un público que no existe lanzan');
        //El tope, solo con textos de la prueba: los registrados por los módulos se apartan y vuelven en el finally.
        $propiedadInstrucciones = new \ReflectionProperty(McpToolRegistry::class, 'instructions');
        $instruccionesModulos = $propiedadInstrucciones->getValue();
        $propiedadInstrucciones->setValue(null, []);
        try {
            McpToolRegistry::registerInstructions("{$marca}_d", McpTool::AUDIENCE_EXTERNAL, fn(): string => str_repeat('d', 3000), ['zz_d']);
            McpToolRegistry::registerInstructions("{$marca}_e", McpTool::AUDIENCE_EXTERNAL, fn(): string => str_repeat('e', 2000), ['zz_d']);
            McpToolRegistry::registerInstructions("{$marca}_f", McpTool::AUDIENCE_EXTERNAL, fn(): string => str_repeat('f', 500), ['zz_d']);
            $topado = McpToolRegistry::instructionsFor(McpTool::AUDIENCE_EXTERNAL, ['zz_d']);
            $check(mb_strlen($topado) <= McpToolRegistry::INSTRUCTIONS_MAX_CHARS && $topado === str_repeat('d', 3000) . "\n\n" . str_repeat('f', 500), 'i4 DISCRIMINANTE: tope de ' . McpToolRegistry::INSTRUCTIONS_MAX_CHARS . ' caracteres; el texto que no cabe entero se omite y el siguiente que cabe entra', 'largo ' . mb_strlen($topado));
            $propiedadInstrucciones->setValue(null, []);
            McpToolRegistry::registerInstructions("{$marca}_larga", McpTool::AUDIENCE_EXTERNAL, fn(): string => str_repeat('palabra ', 700), []);
            $cortado = McpToolRegistry::instructionsFor(McpTool::AUDIENCE_EXTERNAL, []);
            $check(mb_strlen($cortado) <= McpToolRegistry::INSTRUCTIONS_MAX_CHARS && str_ends_with($cortado, 'palabra…'), 'i5 un primer texto de más de ' . McpToolRegistry::INSTRUCTIONS_MAX_CHARS . ' se corta en el último espacio, con «…»', 'largo ' . mb_strlen($cortado));
        } finally {
            $propiedadInstrucciones->setValue(null, $instruccionesModulos);
        }
        echoTerminal(' ');

        //─── Las puertas de la prueba: una ruta POST con sesión, solo para root ───────────────────
        (new Route("/{$ruta}[/]", function ($req, $res) use (&$ejecuciones, $sello) {
            $ejecuciones++;
            $res->getBody()->write((string) json_encode(['success' => true, 'message' => "zz-jtv {$sello} hecho", 'values' => ['id' => 41, 'redirect' => true, 'redirect_to' => '/zz-jtv', 'zz' => $sello]]));
            return $res->withHeader('Content-Type', 'application/json');
        }, $ruta, 'POST', true, null, [UsersModel::TYPE_USER_ROOT]))->register(get_router());
        $esquemaNota = ['type' => 'object', 'properties' => ['note' => ['type' => 'string', 'maxLength' => 40]], 'required' => ['note'], 'additionalProperties' => false];
        $campos = [McpTool::fileField('document', 'Zz documento', true, [FileValidator::TYPE_ANY])];
        $declarar = fn(): McpTool => McpTool::forRoute($claveArchivos, 'Zz con archivos', 'Zz', $esquemaNota, $ruta, McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_EXTERNAL], null, [], $campos);
        $errorDeclarar = $lanza($declarar);
        $check($errorDeclarar === null, 'g0 una puerta con archivos ya puede servir a programas externos (la guarda de la declaración pasa a la ejecución)', $errorDeclarar !== null ? $errorDeclarar->getMessage() : '');
        $puertaArchivos = $declarar();
        $puertaSin = McpTool::forRoute($claveSin, 'Zz sin archivos', 'Zz', $esquemaNota, $ruta, McpTool::EFFECT_DESTRUCTIVE, [McpTool::AUDIENCE_EXTERNAL]);
        McpToolRegistry::register($puertaArchivos);
        McpToolRegistry::register($puertaSin);
        McpToolRegistry::register($lectura);
        $owner = new UserDataPackage($rootId);
        $ownerRow = (object) ['id' => $rootId, 'type' => UsersModel::TYPE_USER_ROOT];
        $todas = $claves;

        //RETORNO-IGNORADO: si ya existe da false; lo comprueba el file_put_contents de abajo.
        @mkdir($temporal, 0700, true);
        $pdf = "{$temporal}/zz.pdf";
        $check(file_put_contents($pdf, "%PDF-1.4\nzz\n") !== false, 'g0b el archivo de prueba se escribe en el temporal propio');
        $subidas = ['document' => ['name' => 'zz.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdf, 'error' => \UPLOAD_ERR_OK, 'size' => (int) filesize($pdf)]];

        //─── g · Las guardas de archivos: solo completeWithFiles() ───────────────────────────────
        echoTerminal('[g] Las guardas de McpTool::call() y McpRouteDispatcher::run(): archivos en la capa externa solo desde ExternalServer::completeWithFiles()');
        $e = $lanza(fn() => $puertaArchivos->call($owner, ['note' => 'x'], $subidas, $keyId));
        $check($e instanceof \LogicException && str_contains($e->getMessage(), 'solo se ejecuta desde PanelServer o ExternalServer'), 'g1 desde otra clase (la prueba), McpTool::call() con archivos lanza', $e !== null ? $e->getMessage() : 'no lanzó');
        $desdeOtraFuncion = \Closure::bind(fn(array $archivos) => $puertaArchivos->call($owner, ['note' => 'x'], $archivos, $keyId), null, ExternalServer::class);
        $e = $lanza(fn() => $desdeOtraFuncion($subidas));
        $check($e instanceof \LogicException && str_contains($e->getMessage(), 'ExternalServer solo la ejecuta desde completeWithFiles()'), 'g2 DISCRIMINANTE: desde ExternalServer pero otra función (un cierre con su ámbito), McpTool::call() rechaza los archivos', $e !== null ? $e->getMessage() : 'no lanzó');
        $e = $lanza(fn() => $desdeOtraFuncion([]));
        $check($e instanceof \LogicException && str_contains($e->getMessage(), 'completeWithFiles()'), 'g3 DISCRIMINANTE: y una puerta con archivos sin archivos tampoco: solo se completa con su ticket', $e !== null ? $e->getMessage() : 'no lanzó');
        $e = $lanza(fn() => McpRouteDispatcher::run($puertaArchivos, $owner, ['note' => 'x'], null, McpRouteDispatcher::LAYER_EXTERNAL, $subidas, $keyId));
        $check($e instanceof \LogicException && str_contains($e->getMessage(), 'solo lo llama McpTool::call()'), 'g4 McpRouteDispatcher::run() desde otra clase lanza (su segunda red, la de completeWithFiles(), solo se ve quitando la de McpTool: provocación del reporte)', $e !== null ? $e->getMessage() : 'no lanzó');
        //ADR 0102 §1: completeWithFiles() solo la llama la subida que gasta el ticket; su camino bueno, en mcp-external-uploads.
        $esperadoLlamante = 'ExternalServer::completeWithFiles() solo la llama ' . implode('::', ExternalServer::COMPLETING_CALLER) . '(), después de gastar el ticket.';
        $directa = $lanza(fn() => ExternalServer::completeWithFiles($claveArchivos, ['note' => "{$marca}-g5"], $owner, $ownerRow, $todas, $keyId, $subidas));
        $check($directa instanceof \LogicException && $directa->getMessage() === $esperadoLlamante && $ejecuciones === 0, 'g5 DISCRIMINANTE: una llamada directa a completeWithFiles() (desde la prueba) lanza, y la acción no corre', $directa !== null ? $directa->getMessage() : 'no lanzó');
        $desdeElControlador = \Closure::bind(fn(): array => ExternalServer::completeWithFiles($claveArchivos, ['note' => "{$marca}-g5b"], $owner, $ownerRow, $todas, $keyId, $subidas), null, ExternalServer::COMPLETING_CALLER[0]);
        $mismaClase = $lanza($desdeElControlador);
        $check($mismaClase instanceof \LogicException && $mismaClase->getMessage() === $esperadoLlamante && $ejecuciones === 0, 'g5b DISCRIMINANTE: desde la clase del controlador pero no desde upload() (un cierre con su ámbito), también lanza: la guarda mira clase Y función', $mismaClase !== null ? $mismaClase->getMessage() : 'no lanzó');
        echoTerminal(' ');

        //─── e · ExternalServer: el ticket, mcp_upload_status, instructions y sin redirecciones ─────
        echoTerminal('[e] ExternalServer: una puerta con archivos emite un ticket y no se ejecuta');
        $emisor = new class($sello) implements McpUploadTicketIssuer {
            /** @var list<array<mixed>> */
            public array $emitidos = [];
            /** @var list<array<mixed>> */
            public array $consultas = [];
            public ?string $motivo = null;
            public bool $incompleto = false;
            public function __construct(private string $sello) {}
            public function issue(int $keyId, UserDataPackage $owner, McpTool $tool, array $arguments): array|string
            {
                $this->emitidos[] = [$keyId, (int) $owner->id, $tool->key(), $arguments];
                if ($this->motivo !== null) {
                    return $this->motivo;
                }
                return $this->incompleto ? ['ticketId' => 'zz', 'uploadUrl' => '', 'uploadPage' => '', 'expiresAt' => ''] : ['ticketId' => "zz-ticket-{$this->sello}", 'uploadUrl' => 'https://zz.invalid/mcp/upload', 'uploadPage' => 'https://zz.invalid/mcp/upload#zz', 'expiresAt' => '2099-01-01T00:00:00+00:00'];
            }
            public function status(int $keyId, string $ticketId): ?array
            {
                $this->consultas[] = [$keyId, $ticketId];
                return $ticketId === "zz-ticket-{$this->sello}" ? ['ticketId' => $ticketId, 'state' => 'awaiting_files'] : null;
            }
        };
        $pedir = fn(string $metodo, array $params, ?McpUploadTicketIssuer $conEmisor): ?array => ExternalServer::handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => $metodo, 'params' => $params], $owner, $ownerRow, $todas, $keyId, $conEmisor);
        $nombres = function (?array $r): array {
            $herramientas = $r['result']['tools'] ?? null;
            return array_column(is_array($herramientas) ? $herramientas : [], 'name');
        };
        $llamar = fn(string $nombre, array $argumentos, ?McpUploadTicketIssuer $conEmisor): ?array => $pedir('tools/call', ['name' => $nombre, 'arguments' => $argumentos], $conEmisor);
        $sinEmisor = $nombres($pedir('tools/list', [], null));
        $check(!in_array($claveArchivos, $sinEmisor, true) && in_array($claveSin, $sinEmisor, true) && !in_array(ExternalServer::UPLOAD_STATUS_TOOL, $sinEmisor, true), 'e1 DISCRIMINANTE: sin emisor, la puerta con archivos no se lista, ni mcp_upload_status; la otra sí', (string) json_encode($sinEmisor));
        $r = $llamar($claveArchivos, ['note' => 'x'], null);
        $check(($r['error']['message'] ?? null) === McpProtocol::text('Herramienta desconocida: ${name}.', ['${name}' => $claveArchivos]) && $ejecuciones === 0, 'e2 sin emisor, llamarla responde como una desconocida (lo que ya daba la capa externa)', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $conEmisor = $nombres($pedir('tools/list', [], $emisor));
        $check(in_array($claveArchivos, $conEmisor, true) && in_array(ExternalServer::UPLOAD_STATUS_TOOL, $conEmisor, true), 'e3 con emisor se listan la puerta con archivos y mcp_upload_status', (string) json_encode($conEmisor));
        $r = $llamar($claveArchivos, ['note' => "{$marca}-e4"], $emisor);
        $datos = $r['result']['structuredContent'] ?? null;
        $datos = is_object($datos) ? json_decode((string) json_encode($datos), true) : null;
        $esperado = ['status' => ExternalServer::AWAITING_FILES, 'ticketId' => "zz-ticket-{$sello}", 'uploadUrl' => 'https://zz.invalid/mcp/upload', 'uploadPage' => 'https://zz.invalid/mcp/upload#zz', 'fields' => $puertaArchivos->fileFields(), 'expiresAt' => '2099-01-01T00:00:00+00:00'];
        $check(($r['result']['isError'] ?? null) === false && $datos === $esperado && $emisor->emitidos === [[$keyId, $rootId, $claveArchivos, ['note' => "{$marca}-e4"]]] && $ejecuciones === 0, 'e4 DISCRIMINANTE: tools/call no ejecuta: llama al emisor con (clave, dueño, herramienta, argumentos) y responde awaiting_files con sus campos', (string) json_encode([$datos, $emisor->emitidos, $ejecuciones], \JSON_UNESCAPED_UNICODE));
        $r = $llamar($claveArchivos, ['note' => str_repeat('x', 41)], $emisor);
        $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && count($emisor->emitidos) === 1, 'e5 con argumentos que no cumplen el esquema no hay ticket', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $emisor->motivo = 'Zz: demasiados tickets vivos.';
        $r = $llamar($claveArchivos, ['note' => 'x'], $emisor);
        $check(($r['result']['isError'] ?? null) === true && str_contains((string) ($r['result']['content'][0]['text'] ?? ''), 'demasiados tickets vivos'), 'e6 si el emisor se niega con un motivo, vuelve como error de la herramienta', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $emisor->motivo = null;
        $emisor->incompleto = true;
        $r = $llamar($claveArchivos, ['note' => 'x'], $emisor);
        $check(($r['result']['isError'] ?? null) === true && $ejecuciones === 0, 'e7 un ticket incompleto del emisor es el error genérico, sin ejecutar', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $emisor->incompleto = false;
        $r = $llamar(ExternalServer::UPLOAD_STATUS_TOOL, ['ticketId' => "zz-ticket-{$sello}"], $emisor);
        $r2 = $llamar(ExternalServer::UPLOAD_STATUS_TOOL, ['ticketId' => 'zz-de-otra-clave'], $emisor);
        $check(($r['result']['structuredContent']->state ?? null) === 'awaiting_files' && ($r2['result']['isError'] ?? null) === true && $emisor->consultas === [[$keyId, "zz-ticket-{$sello}"], [$keyId, 'zz-de-otra-clave']], 'e8 mcp_upload_status pregunta al emisor con la clave de la petición; uno que no da es un error', (string) json_encode([$r, $emisor->consultas], \JSON_UNESCAPED_UNICODE));
        $r = $llamar(ExternalServer::UPLOAD_STATUS_TOOL, ['ticketId' => 'x'], null);
        $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS, 'e9 sin emisor, mcp_upload_status es desconocida');
        $inicio = $pedir('initialize', ['protocolVersion' => McpProtocol::PROTOCOL_VERSION], $emisor);
        $inicioSin = $pedir('initialize', ['protocolVersion' => McpProtocol::PROTOCOL_VERSION], null);
        $texto = (string) ($inicio['result']['instructions'] ?? '');
        $textoSin = (string) ($inicioSin['result']['instructions'] ?? '');
        $check($soloMias($texto) === "ZZ-GENERAL-{$sello}|ZZ-ARCHIVOS-{$sello}" && $soloMias($textoSin) === "ZZ-GENERAL-{$sello}", 'e10 DISCRIMINANTE: initialize manda instructions con lo de las herramientas que la clave ve: sin emisor, la puerta con archivos no se ve y su texto tampoco', (string) json_encode([$soloMias($texto), $soloMias($textoSin)]));
        $r = $llamar($claveSin, ['note' => "{$marca}-e11"], $emisor);
        $valores = $r['result']['structuredContent']->values ?? null;
        $check(($r['result']['isError'] ?? null) === false && $ejecuciones === 1 && is_object($valores) && ($valores->id ?? null) === 41 && ($valores->zz ?? null) === $sello && !property_exists($valores, 'redirect') && !property_exists($valores, 'redirect_to'), 'e11 DISCRIMINANTE: una puerta sin archivos se ejecuta y su respuesta sale sin redirect ni redirect_to (el id se queda)', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $check(ExternalServer::withoutRedirects(['redirect' => 1, 'redirect_to' => 'x', 'id' => 2]) === ['id' => 2], 'e12 withoutRedirects() quita las dos y deja lo demás');
        $panel = PanelServer::handle(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'initialize', 'params' => []], $owner);
        $check(!str_contains((string) ($panel['result']['instructions'] ?? ''), "ZZ-ARCHIVOS-{$sello}") && !str_contains((string) ($panel['result']['instructions'] ?? ''), "ZZ-GENERAL-{$sello}"), 'e13 el servidor del panel no recibe las instrucciones de la capa externa');
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x0 la prueba corre sin excepciones', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        echoTerminal('[z] Limpieza');
        foreach ($claves as $clave) {
            McpToolRegistry::remove($clave);
        }
        foreach ($instrucciones as $id) {
            McpToolRegistry::removeInstructions($id);
        }
        get_router()->getRouteCollector()->removeNamedRoute($ruta);
        set_config('_routes_', $antes['routes']);
        $rolesPropiedad->setValue(null, $rolesAntes);
        set_config('current_user', $antes['current_user']);
        set_config('pcsphp_current_user_stored', $antes['stored']);
        if (is_file("{$temporal}/zz.pdf")) {
            //RETORNO-IGNORADO: lo comprueba z1.
            unlink("{$temporal}/zz.pdf");
        }
        if (is_dir($temporal)) {
            //RETORNO-IGNORADO: lo comprueba z1.
            rmdir($temporal);
        }
        try {
            $database->prepare('DELETE FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND textMessageVariables LIKE ?')->execute([$maxLog, "%{$marca}%"]);
            $restos = (int) $database->query('SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ' . $maxLog . ' AND textMessageVariables LIKE ' . $database->quote("%{$marca}%"))->fetchColumn();
        } catch (\Throwable $e) {
            $restos = -1;
        }
        $quedan = array_filter($claves, fn(string $c): bool => McpToolRegistry::get($c) !== null);
        $check($restos === 0 && $quedan === [] && !is_dir($temporal) && get_route_info($ruta) === null, 'z1 no quedan filas del registro, herramientas, ruta ni temporal de la prueba', "registro {$restos}");
    }

    return $balance();

})->setDescription('El núcleo del MCP para uso real (ADR 0102): wireSchema() emite properties vacío como objeto; registerInstructions()/instructionsFor() filtran por herramienta visible con tope de 4.000 caracteres; ExternalServer emite un ticket (awaiting_files) en vez de ejecutar una puerta con archivos, da mcp_upload_status por el emisor inyectado, manda instructions y quita redirect/redirect_to; las guardas de McpTool::call() y McpRouteDispatcher::run() solo dejan pasar archivos desde ExternalServer::completeWithFiles(). Escribe y borra sus filas del registro de eventos.')->setEffects([CliActions::EFFECT_DATABASE])->register();
