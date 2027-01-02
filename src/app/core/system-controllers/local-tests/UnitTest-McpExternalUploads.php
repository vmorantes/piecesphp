<?php

//La subida que completa un ticket (ADR 0102 §1, §2): POST mcp/upload, mcp/upload/info y la página, contra un php -S propio.
//Crea zz-agente-jtv-* (usuarios, claves, tickets, un tipo y documentos con sus archivos) y lo retira todo en el finally.
//@areas nucleo
//@areas src/app/classes/PiecesPHP/Mcp/
//@areas src/app/classes/Documents/
//@requires-module PiecesPHP\Mcp\McpRoutes
//@requires-module Documents\DocumentsRoutes
//@lane alone enfrenta procesos a la vez: cae con el equipo cargado

use Documents\Controllers\DocumentsController;
use Documents\DocumentsMcp;
use Documents\Mappers\DocumentsMapper;
use EventsLog\Mappers\LogsMapper;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Mcp\ExternalServer;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Mcp\Controllers\McpExternalController;
use PiecesPHP\Mcp\Mappers\McpApiKeyUsageMapper;
use PiecesPHP\Mcp\Mappers\McpUploadTicketMapper;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpApiKeysPolicy;
use PiecesPHP\Mcp\McpExternalAccess;
use PiecesPHP\Mcp\McpUploadTickets;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/mcp-external-uploads', function ($args) {

    echoTerminal("\e[33m[TEST:McpExternalUploads] La subida de archivos que completa un ticket de la entrada externa\e[39m");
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

    $database = (new BaseModel())->getDatabase();
    if (!$check($database instanceof \PDO && McpApiKeys::tableExists() && McpUploadTickets::available() && \PiecesPHP\Core\Mcp\McpToolRegistry::get(DocumentsMcp::TOOL_CREATE) !== null, 'c0 hay conexión, las tablas de claves y de tickets, y la puerta del alta de documentos')) {
        return $balance();
    }
    $familia = 'zz-agente-jtv-';
    $sello = bin2hex(random_bytes(3));
    $prefijo = "{$familia}{$sello}";
    $tablaClaves = McpApiKeys::TABLE;
    $tablaTickets = McpUploadTickets::TABLE;
    $tablaUso = McpApiKeys::USAGE_TABLE;
    $tablaOpciones = (new SettingsModel())->getModel()->getTable();
    $tablaIntentos = LoginAttemptsModel::TABLE;
    $patronVia = '%"' . OTPRateLimiter::EXTRA_DATA_VIA . '":"' . McpExternalAccess::VIA . '"%';
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $maxIntento = (int) $database->query("SELECT COALESCE(MAX(id), 0) FROM `{$tablaIntentos}`")->fetchColumn();
    $lang = (string) get_config('default_lang');
    $usuarios = [];
    $clavesIds = [];
    $usuarioAntes = [get_config('current_user'), get_config(ExternalServer::STORED_USER_CONFIG)];
    $politicaAntes = get_config(McpApiKeysPolicy::CONFIG_NAME);
    //La fila de la política tal cual: si no existía, tiene que seguir sin existir.
    $filasPolitica = function () use ($database, $tablaOpciones): array {
        $consulta = $database->prepare("SELECT id, name, value FROM `{$tablaOpciones}` WHERE name = ? ORDER BY id");
        $consulta->execute([McpApiKeysPolicy::CONFIG_NAME]);
        return $consulta->fetchAll(\PDO::FETCH_ASSOC);
    };
    $filasPoliticaAntes = $filasPolitica();
    $temporal = sys_get_temp_dir() . "/{$prefijo}-subidas";
    $proceso = false;
    $puerto = 0;

    $crearUsuario = function (string $sufijo, int $tipo) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: la clave y el token los fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Subida';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios[] = (int) $u->id;
        return (int) $u->id;
    };
    //issue() la emite su propio dueño, sin sesión en el proceso (DE12).
    $emitir = function (int $duenio, string $sufijo, array $herramientas) use ($prefijo, &$clavesIds): array {
        set_config('current_user', null);
        set_config(ExternalServer::STORED_USER_CONFIG, null);
        $emitida = McpApiKeys::issue($duenio, "{$prefijo}-{$sufijo}", $herramientas, new \DateTimeImmutable('+1 day'));
        $clavesIds[] = $emitida['id'];
        return $emitida;
    };
    $fila = function (string $ticketId) use ($database, $tablaTickets): array {
        $consulta = $database->prepare("SELECT * FROM `{$tablaTickets}` WHERE ticketId = ?");
        $consulta->execute([$ticketId]);
        $f = $consulta->fetch(\PDO::FETCH_ASSOC);
        return is_array($f) ? $f : [];
    };
    $documentos = function () use ($database, $prefijo): array {
        return $database->query('SELECT id, documentName, folder FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ' . $database->quote("{$prefijo}%") . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    };
    //Solo la franja de día: consumeQuota() suma también en la de minuto, y sumar las dos contaría cada petición dos veces.
    $usoDe = function (int $keyId) use ($database, $tablaUso): int {
        $consulta = $database->prepare("SELECT COALESCE(SUM(calls), 0) FROM `{$tablaUso}` WHERE keyId = ? AND period = ?");
        $consulta->execute([$keyId, McpApiKeyUsageMapper::PERIOD_DAY]);
        return (int) $consulta->fetchColumn();
    };

    try {
        //RETORNO-IGNORADO: si ya existe da false; lo que importa es poder escribir dentro.
        @mkdir("{$temporal}/sesiones", 0700, true);
        $ids = ['root' => $crearUsuario('root', UsersModel::TYPE_USER_ROOT)];
        $database->prepare('INSERT INTO `' . DocumentTypesMapper::TABLE . '` (documentTypeName, folder, status, createdAt, createdBy, meta) VALUES (?, ?, 1, ?, ?, ?)')
            ->execute(["{$prefijo}-tipo", "{$prefijo}-tipo", date('Y-m-d H:i:s'), $ids['root'], json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $tipo = (int) $database->lastInsertId();
        //RETORNO-IGNORADO: archivos temporales de la prueba; si fallan, los casos de abajo lo delatan.
        file_put_contents("{$temporal}/zz.pdf", "%PDF-1.4\nzz documento {$prefijo}\n");
        //RETORNO-IGNORADO: el ejecutable que se intenta subir como imagen.
        file_put_contents("{$temporal}/zz.php", '<?php echo 1;');
        $imagen = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($imagen);
        //RETORNO-IGNORADO: la imagen de la prueba; si falla, u9 lo delata con su md5.
        file_put_contents("{$temporal}/zz.jpg", (string) ob_get_clean());

        //─── El servidor propio ──────────────────────────────────────────────────────────────────────
        for ($intento = 0; $intento < 10 && $puerto === 0; $intento++) {
            $sonda = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            if ($sonda === false) {
                continue;
            }
            $nombreSonda = (string) stream_socket_get_name($sonda, false);
            //RETORNO-IGNORADO: la sonda solo servía para que el sistema diera un puerto.
            fclose($sonda);
            $candidato = (int) substr($nombreSonda, (int) strrpos($nombreSonda, ':') + 1);
            $puerto = $candidato > 0 && !in_array($candidato, [1025, 8025], true) ? $candidato : 0;
        }
        $raiz = rtrim(str_replace('\\', '/', basepath('')), '/');
        //Con ARRAY, sin shell intermedio: proc_terminate() mata al servidor.
        $proceso = $puerto > 0 ? proc_open([PHP_BINARY, '-d', "session.save_path={$temporal}/sesiones", '-d', 'post_max_size=3M', '-d', 'upload_max_filesize=3M', '-S', "127.0.0.1:{$puerto}", '-t', $raiz, "{$raiz}/index.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias) : false;
        $vivo = false;
        for ($espera = 0; $espera < 100 && is_resource($proceso) && !$vivo; $espera++) {
            $conexion = @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.2);
            $vivo = $conexion !== false;
            if ($conexion === false) {
                usleep(50000);
            } else {
                //RETORNO-IGNORADO: solo se preguntaba si el puerto responde.
                fclose($conexion);
            }
        }
        if (!$check($vivo, "c1 CANARIO: el servidor propio escucha en 127.0.0.1:{$puerto}")) {
            throw new \RuntimeException('Sin servidor propio no hay subida real.');
        }
        $prefijoCli = rtrim((string) parse_url(baseurl(), \PHP_URL_PATH), '/');
        $camino = function (string $nombreRuta) use ($prefijoCli): string {
            $path = (string) parse_url((string) get_route($nombreRuta, [], true), \PHP_URL_PATH);
            return '/' . ltrim($prefijoCli !== '' && str_starts_with($path, $prefijoCli) ? substr($path, strlen($prefijoCli)) : $path, '/');
        };
        $rutaMcp = $camino(McpExternalController::ROUTE_NAME);
        $rutaSubida = $camino(McpExternalController::ROUTE_NAME_UPLOAD);
        $rutaInfo = $camino(McpExternalController::ROUTE_NAME_UPLOAD_INFO);
        $http = function (string $ruta, array|string|null $cuerpo, array $cabeceras = [], bool $conCabeceras = false) use ($puerto): array {
            $handle = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => "http://127.0.0.1:{$puerto}{$ruta}",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HEADER => $conCabeceras,
                CURLOPT_HTTPHEADER => $cabeceras,
            ]);
            if ($cuerpo !== null) {
                \Terminal\TestRun::curlSetopt($handle, CURLOPT_POST, true);
                \Terminal\TestRun::curlSetopt($handle, CURLOPT_POSTFIELDS, $cuerpo);
            }
            $respuesta = curl_exec($handle);
            $respuesta = is_string($respuesta) ? $respuesta : '';
            $tamCabeceras = $conCabeceras ? (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE) : 0;
            $cuerpoRespuesta = substr($respuesta, $tamCabeceras);
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'headers' => substr($respuesta, 0, $tamCabeceras), 'json' => json_decode($cuerpoRespuesta, true), 'body' => mb_substr($cuerpoRespuesta, 0, 400)];
        };
        $mcp = fn(string $clave, string $herramienta, array $argumentos): array => $http($rutaMcp, (string) json_encode(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => $herramienta, 'arguments' => (object) $argumentos]]), ['Content-Type: application/json', "Authorization: Bearer {$clave}"]);
        $datos = fn(array $r): mixed => json_decode((string) ($r['json']['result']['content'][0]['text'] ?? ''), true);
        //Los archivos, por campo: [ruta, tipo, nombre]. El secreto va en el campo del ticket, nunca en la dirección.
        $subir = function (?string $secreto, array $archivos, array $cabeceras = []) use ($http, $rutaSubida): array {
            $campos = $secreto !== null ? [McpExternalController::TICKET_FIELD => $secreto] : [];
            foreach ($archivos as $campo => [$ruta, $tipoMime, $nombre]) {
                $campos[$campo] = new \CURLFile($ruta, $tipoMime, $nombre);
            }
            return $http($rutaSubida, $campos, $cabeceras);
        };
        $pedirTicket = function (array $clave, string $sufijo) use ($mcp, $datos, $prefijo, $tipo): array {
            $r = $mcp($clave['key'], DocumentsMcp::TOOL_CREATE, ['documentName' => "{$prefijo}-{$sufijo}", 'documentType' => $tipo, 'description' => 'zz descripción']);
            $d = $datos($r);
            $d = is_array($d) ? $d : [];
            $pagina = (string) ($d['uploadPage'] ?? '');
            $d['secreto'] = str_contains($pagina, '#') ? substr($pagina, (int) strpos($pagina, '#') + 1) : '';
            $d['respuesta'] = $r;
            return $d;
        };
        $estado = fn(array $clave, string $ticketId): mixed => ($datos($mcp($clave['key'], ExternalServer::UPLOAD_STATUS_TOOL, ['ticketId' => $ticketId])) ?? [])['status'] ?? null;
        $pdf = ['document' => ["{$temporal}/zz.pdf", 'application/pdf', 'zz.pdf']];
        $sinGastar = fn(array $ticket): bool => ($f = $fila((string) ($ticket['ticketId'] ?? ''))) !== [] && $f['consumedAt'] === null;

        $herramientas = [DocumentsMcp::TOOL_CREATE, DocumentsMcp::TOOL_TYPES];
        $k = [
            'a' => $emitir($ids['root'], 'a', $herramientas),
            'revocada' => $emitir($ids['root'], 'revocada', $herramientas),
            'caducada' => $emitir($ids['root'], 'caducada', $herramientas),
            'retirada' => $emitir($ids['root'], 'retirada', $herramientas),
            'diez' => $emitir($ids['root'], 'diez', $herramientas),
            'gasto' => $emitir($ids['root'], 'gasto', $herramientas),
            'carrera' => $emitir($ids['root'], 'carrera', $herramientas),
        ];

        //─── [t] tools/call de una puerta con archivos: el ticket ─────────────────────────────────────
        echoTerminal('');
        echoTerminal('[t] tools/call de documents_create no crea nada: emite un ticket');
        $t1 = $pedirTicket($k['a'], 'u');
        $fila1 = $fila((string) ($t1['ticketId'] ?? ''));
        $check(($t1['respuesta']['json']['result']['isError'] ?? null) === false && ($t1['status'] ?? null) === ExternalServer::AWAITING_FILES && preg_match(McpUploadTickets::TICKET_ID_PATTERN, (string) ($t1['ticketId'] ?? '')) === 1 && preg_match(McpUploadTickets::SECRET_PATTERN, $t1['secreto']) === 1, 't1 DISCRIMINANTE: responde awaiting_files con su ticketId y un secreto de 43 caracteres', $t1['respuesta']['body']);
        $check(str_ends_with((string) ($t1['uploadUrl'] ?? ''), $rutaSubida) && ($t1['uploadPage'] ?? null) === ($t1['uploadUrl'] ?? '') . '#' . $t1['secreto'] && array_column((array) ($t1['fields'] ?? []), 'name') === ['document', 'documentImage'], 't2 uploadUrl es la de mcp/upload, uploadPage es esa más «#» y el secreto, y fields son los campos de la puerta', (string) json_encode($t1, \JSON_UNESCAPED_UNICODE));
        $topesTicket = array_column((array) ($t1['fields'] ?? []), 'maxBytes', 'name');
        //El servidor propio corre con post_max_size y upload_max_filesize en 3M: su techo es de 3 MB (3.000.000 bytes).
        $topeServidor = min(McpApiKeysPolicy::DEFAULT_MAX_UPLOAD_MEGABYTES, intdiv(3 * 1024 * 1024, 1000 * 1000)) * 1000 * 1000;
        $check($topesTicket !== [] && max($topesTicket) <= $topeServidor, "t2b DISCRIMINANTE (revisión 1): los fields del ticket traen el tope ya recortado a la política ({$topeServidor} bytes), no el de la herramienta en bruto", (string) json_encode($topesTicket));
        $caduca = strtotime((string) ($t1['expiresAt'] ?? ''));
        $check($caduca !== false && $caduca > time() && $caduca <= time() + McpApiKeysPolicy::ticketTtlMinutes() * 60 + 5, 't3 expiresAt está en el futuro y dentro de la vida de la política (' . McpApiKeysPolicy::ticketTtlMinutes() . ' minutos)', (string) ($t1['expiresAt'] ?? ''));
        $check($documentos() === [] && $fila1 !== [] && $fila1['consumedAt'] === null && $fila1['tokenHash'] === hash('sha256', $t1['secreto']) && !str_contains((string) json_encode($fila1), $t1['secreto']), 't4 DISCRIMINANTE: nada creado todavía; la fila del ticket guarda el resumen del secreto, nunca el secreto', (string) json_encode([$documentos(), $fila1['consumedAt'] ?? 'sin fila']));
        $check($estado($k['a'], (string) $t1['ticketId']) === McpUploadTickets::STATUS_AWAITING, 't5 mcp_upload_status lo da como awaiting_files');

        //La página, ejecutada con node: upload-page.js de verdad, en un contexto sin navegador, con lo que le dé mcp/upload/info.
        $arnesPagina = <<<'JS'
        const fs = require('fs'), vm = require('vm')
        class El {
          constructor(tag) { this.tag = tag; this.children = []; this.attrs = {}; this.hidden = false; this.disabled = false; this._t = ''; this.className = ''; this.classList = { toggle() {} } }
          get textContent() { return this._t + this.children.map((c) => c.textContent).join('') }
          set textContent(v) { this._t = String(v); this.children = [] }
          get childElementCount() { return this.children.length }
          appendChild(c) { this.children.push(c); return c }
          append(...cs) { cs.forEach((c) => this.children.push(c)) }
          setAttribute(k, v) { this.attrs[k] = String(v) }
          getAttribute(k) { return k in this.attrs ? this.attrs[k] : null }
          addEventListener() {}
          querySelector(sel) { return (this.parts || {})[sel] || null }
        }
        const code = fs.readFileSync(process.argv[1], 'utf8'), infos = JSON.parse(process.argv[2]), texts = JSON.parse(process.argv[3])
        const shape = (e) => ({ tag: e.tag, role: Object.keys(e.attrs).join(','), text: e.textContent, children: e.children.map(shape) })
        ;(async () => {
          const out = {}
          for (const [name, info] of Object.entries(infos)) {
            const root = new El('main')
            Object.entries(texts).forEach(([k, v]) => root.setAttribute('data-text-' + k, v))
            root.parts = {}
            ;['message', 'form', 'fields', 'summary', 'submit', 'title', 'expires'].forEach((k) => { root.parts['[data-mcp-upload-' + k + ']'] = new El(k) })
            let start = null
            const ctx = { console, Promise, Date, FormData: class { append() {} },
              window: { addEventListener(t, f) { start = f }, location: { hash: '#' + 'A'.repeat(43), pathname: '/zz', search: '' }, history: { replaceState() {} } },
              document: { querySelector: (s) => (s === '[data-mcp-upload]' ? root : null), createElement: (t) => new El(t) },
              fetch: () => Promise.resolve({ status: 200, json: () => Promise.resolve(info) }) }
            vm.createContext(ctx)
            vm.runInContext(code, ctx)
            start()
            await new Promise((r) => setTimeout(r, 30))
            const box = root.parts['[data-mcp-upload-summary]']
            out[name] = { hidden: box.hidden, items: box.children.map(shape) }
          }
          process.stdout.write(JSON.stringify(out))
        })()
        JS;
        $textoOmitidos = __(\PiecesPHP\Mcp\McpLang::LANG_GROUP, '… (+${n} caracteres)');
        $hayNode = trim((string) shell_exec('command -v node 2>/dev/null')) !== '';
        $pintar = function (array $infos) use ($arnesPagina, $textoOmitidos): array {
            $crudo = (string) shell_exec('node -e ' . escapeshellarg($arnesPagina) . ' ' . escapeshellarg(basepath('app/classes/PiecesPHP/Mcp/Statics/js/upload-page.js')) . ' ' . escapeshellarg((string) json_encode($infos, \JSON_UNESCAPED_UNICODE)) . ' ' . escapeshellarg((string) json_encode(['omitted' => $textoOmitidos], \JSON_UNESCAPED_UNICODE)) . ' 2>&1');
            $medida = json_decode($crudo, true);
            return is_array($medida) ? $medida : ['crudo' => mb_substr($crudo, 0, 400)];
        };
        $filasDe = fn(\PiecesPHP\Core\Mcp\McpTool $herramienta, array $argumentos): array => (new \ReflectionMethod(McpExternalController::class, 'ticketSummaryRows'))->invoke(null, $herramienta, $argumentos, $ids['root']);
        $lineasDe = fn(\PiecesPHP\Core\Mcp\McpTool $herramienta, array $argumentos): array => (new \ReflectionMethod(McpExternalController::class, 'summaryLines'))->invoke(null, $filasDe($herramienta, $argumentos));

        //─── [i] mcp/upload/info ──────────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[i] mcp/upload/info: lo que pinta la página, sin gastar el ticket ni la cuota');
        $usoAntes = $usoDe($k['a']['id']);
        $r = $http($rutaInfo, [McpExternalController::TICKET_FIELD => $t1['secreto']]);
        $textoInfo = (string) json_encode($r['json'], \JSON_UNESCAPED_UNICODE);
        $check($r['status'] === 200 && ($r['json']['success'] ?? null) === true && ($r['json']['ticketId'] ?? null) === $t1['ticketId'] && array_column((array) ($r['json']['fields'] ?? []), 'name') === ['document', 'documentImage'], 'i1 200 con el ticket, la herramienta y los campos', $r['body']);
        $check(!str_contains($textoInfo, "{$prefijo}-root") && !str_contains($textoInfo, '@example.com') && !array_key_exists('owner', (array) $r['json']) && !array_key_exists('apiKey', (array) $r['json']), 'i2 DISCRIMINANTE: sin datos del dueño ni de la clave', $textoInfo);
        $check($fila((string) $t1['ticketId'])['consumedAt'] === null && $usoDe($k['a']['id']) === $usoAntes, 'i3 DISCRIMINANTE: ni gasta el ticket ni cuenta para la cuota de la clave', (string) json_encode([$usoAntes, $usoDe($k['a']['id'])]));
        $resumen = $r['json']['summary'] ?? null;
        $check(is_array($resumen) && $resumen !== [] && array_is_list($resumen) && count(array_filter($resumen, 'is_string')) === count($resumen) && str_contains(implode("\n", $resumen), "{$prefijo}-u"), 'i4 (H767) summary: la página dice qué se va a crear (documents_create, con su resumen propio)', $textoInfo);
        //Sin resumen propio, las filas genéricas «etiqueta: valor», sin los argumentos sensibles: el enlace lo abre quien lo tenga.
        $publicaciones = \PiecesPHP\Core\Mcp\McpToolRegistry::get(\Publications\PublicationsMcp::TOOL_CREATE_DRAFT);
        if ($publicaciones === null) {
            echoTerminal('      i5 omitido: Publicaciones no registra publications_create_draft en esta instalación');
        } else {
            $ids['autor'] = $crearUsuario('autor', UsersModel::TYPE_USER_COMUNICACIONES);
            //Más de 200 caracteres y de 8 líneas: la página enseña el recortado de la tarjeta (`value`), nunca el entero.
            $contenidoLargo = "zz contenido {$sello}\n\n" . implode("\n", array_map(fn(int $n): string => "zz línea {$n} del contenido largo de la prueba", range(1, 12))) . "\n\nzz-final-{$sello}";
            McpApiKeysPolicy::save(array_values(array_unique(array_merge(McpApiKeysPolicy::DEFAULT_CREATORS, [UsersModel::TYPE_USER_COMUNICACIONES]))), [(string) UsersModel::TYPE_USER_ROOT => array_map(fn($t): string => $t->key(), McpApiKeys::externalTools()), (string) UsersModel::TYPE_USER_COMUNICACIONES => [\Publications\PublicationsMcp::TOOL_CREATE_DRAFT]]);
            try {
                $kAutor = $emitir($ids['autor'], 'autor', [\Publications\PublicationsMcp::TOOL_CREATE_DRAFT]);
                $rBorrador = $mcp($kAutor['key'], \Publications\PublicationsMcp::TOOL_CREATE_DRAFT, ['title' => "{$prefijo}-titulo", 'content' => $contenidoLargo]);
                $pagina = (string) (($datos($rBorrador) ?? [])['uploadPage'] ?? '');
                $secretoBorrador = str_contains($pagina, '#') ? substr($pagina, (int) strpos($pagina, '#') + 1) : '';
                $rInfo = $http($rutaInfo, [McpExternalController::TICKET_FIELD => $secretoBorrador]);
            } finally {
                $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE name = ?")->execute([McpApiKeysPolicy::CONFIG_NAME]);
                foreach ($filasPoliticaAntes as $filaOriginal) {
                    $database->prepare("INSERT INTO `{$tablaOpciones}` (id, name, value) VALUES (?, ?, ?)")->execute([$filaOriginal['id'], $filaOriginal['name'], $filaOriginal['value']]);
                }
                SettingsModel::forgetCache();
                set_config(McpApiKeysPolicy::CONFIG_NAME, $politicaAntes);
            }
            $resumen = $rInfo['json']['summary'] ?? null;
            $texto = is_array($resumen) ? implode("\n", array_filter($resumen, 'is_string')) : '';
            $check($rInfo['status'] === 200 && is_array($resumen) && count($resumen) === 2 && str_contains($texto, ": {$prefijo}-titulo") && str_contains($texto, ": zz contenido {$sello}"), 'i5 DISCRIMINANTE (H767): publications_create_draft, sin resumen propio, trae summary con «etiqueta: valor» de cada argumento', $rInfo['body'] . ' · ' . $rBorrador['body']);
            $filaContenido = '';
            foreach (is_array($resumen) ? $resumen : [] as $linea) {
                $filaContenido = is_string($linea) && str_contains($linea, ": zz contenido {$sello}") ? $linea : $filaContenido;
            }
            $valorContenido = (string) mb_substr($filaContenido, (int) mb_strpos($filaContenido, ': zz contenido') + 2);
            $check(str_contains($valorContenido, "\n") && mb_strlen($valorContenido) <= \PiecesPHP\Mcp\Assistant::SUMMARY_VALUE_CHARS && count(explode("\n", $valorContenido)) <= \PiecesPHP\Mcp\Assistant::SUMMARY_VALUE_LINES && !str_contains($texto, "zz-final-{$sello}") && !str_contains($texto, $contenidoLargo), 'i5.1 DISCRIMINANTE (H767): el contenido largo y de varias líneas sale recortado como en la tarjeta (value: ' . \PiecesPHP\Mcp\Assistant::SUMMARY_VALUE_CHARS . ' caracteres, ' . \PiecesPHP\Mcp\Assistant::SUMMARY_VALUE_LINES . ' líneas), con sus saltos, y sin el texto entero', (string) json_encode($resumen, \JSON_UNESCAPED_UNICODE));
            $check($texto !== '' && !str_contains($texto, '.:') && str_contains($texto, ": {$prefijo}-titulo"), 'i5.2 DISCRIMINANTE (H767): la etiqueta genérica (la descripción del esquema) va sin su punto final: nada de «.:»', $texto);
            $filas = $rInfo['json']['summaryRows'] ?? null;
            $filasBien = is_array($filas) && array_is_list($filas) && is_array($resumen) && count($filas) === count($resumen);
            foreach ($filasBien ? $filas : [] as $n => $filaR) {
                $filasBien = $filasBien && is_array($filaR) && array_keys($filaR) === ['label', 'value', 'omitted'] && is_string($filaR['label']) && is_string($filaR['value']) && is_int($filaR['omitted']) && $resumen[$n] === ($filaR['label'] !== '' ? "{$filaR['label']}: " : '') . $filaR['value'];
            }
            $filaLarga = $filasBien ? array_values(array_filter($filas, fn(array $f): bool => str_starts_with($f['value'], "zz contenido {$sello}")))[0] ?? null : null;
            $check($filasBien && $filaLarga !== null && $filaLarga['label'] !== '' && $filaLarga['omitted'] === mb_strlen($contenidoLargo) - mb_strlen($filaLarga['value']) && $filaLarga['omitted'] > 0, 'i5.3 DISCRIMINANTE: summaryRows trae {label, value, omitted} por fila, summary sigue siendo «etiqueta: valor» de esas mismas filas, y el contenido largo dice cuántos caracteres faltan', (string) json_encode([$filas, $resumen], \JSON_UNESCAPED_UNICODE));
            if (!$hayNode) {
                echoTerminal("   \e[33m[NO APLICA]\e[39m i5.4: no hay node en el PATH");
            } else {
                $pintada = $pintar(['real' => $rInfo['json']]);
                $avisoLargo = $filaLarga !== null ? str_replace('${n}', (string) $filaLarga['omitted'], $textoOmitidos) : '';
                $itemLargo = null;
                foreach ((array) ($pintada['real']['items'] ?? []) as $item) {
                    $itemLargo = is_array($item) && str_contains((string) ($item['text'] ?? ''), "zz contenido {$sello}") ? $item : $itemLargo;
                }
                $valorPintado = is_array($itemLargo) ? (array) ($itemLargo['children'][1] ?? []) : [];
                $check($filaLarga !== null && ($valorPintado['role'] ?? null) === 'data-mcp-upload-summary-value' && ($valorPintado['text'] ?? null) === $filaLarga['value'] . $avisoLargo && ($valorPintado['children'][0]['role'] ?? null) === 'data-mcp-upload-summary-omitted' && ($valorPintado['children'][0]['text'] ?? null) === $avisoLargo && str_starts_with($avisoLargo, '…') && str_contains($avisoLargo, (string) $filaLarga['omitted']), 'i5.4 DISCRIMINANTE: con lo que da el servidor, la página pinta el valor recortado seguido de «' . $avisoLargo . '»: nada se recorta en silencio', (string) json_encode($pintada, \JSON_UNESCAPED_UNICODE));
            }
        }
        //Ninguna puerta declara un nombre sensible (forRoute() lo rechaza): se mide con una herramienta forjada, en proceso.
        $forjada = new \PiecesPHP\Core\Mcp\McpTool("zz_jtv_{$sello}_sensible", 'Zz', 'Zz', ['type' => 'object', 'properties' => ['title' => ['type' => 'string', 'description' => 'Zz título'], 'apiKey' => ['type' => 'string'], 'otpCode' => ['type' => 'string']], 'additionalProperties' => false], 'admin', fn(): array => [], \PiecesPHP\Core\Mcp\McpTool::EFFECT_READ, [\PiecesPHP\Core\Mcp\McpTool::AUDIENCE_EXTERNAL]);
        $argumentosForjados = ['title' => "zz-titulo-{$sello}", 'apiKey' => "zz-secreto-clave-{$sello}", 'otpCode' => "zz-secreto-otp-{$sello}"];
        $enBruto = implode("\n", array_column(\PiecesPHP\Mcp\Assistant::summary($forjada, $argumentosForjados, new \PiecesPHP\UserSystem\UserDataPackage($ids['root'])), 'full'));
        $resumenForjado = implode("\n", $lineasDe($forjada, $argumentosForjados));
        $check(str_contains($enBruto, "zz-secreto-clave-{$sello}") && $resumenForjado === "Zz título: zz-titulo-{$sello}", 'i6 DISCRIMINANTE (H767): Assistant::summary() sí pinta los argumentos sensibles (canario); el summary de la página los quita (isSensitiveName())', (string) json_encode([$enBruto, $resumenForjado], \JSON_UNESCAPED_UNICODE));
        //Solo sale UN punto final de la etiqueta; los demás signos se quedan.
        $puntuada = new \PiecesPHP\Core\Mcp\McpTool("zz_jtz_{$sello}_puntos", 'Zz', 'Zz', ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => 'Zz uno. '], 'b' => ['type' => 'string', 'description' => 'Zz dos...'], 'c' => ['type' => 'string', 'description' => 'Zz ¿tres?']], 'additionalProperties' => false], 'admin', fn(): array => [], \PiecesPHP\Core\Mcp\McpTool::EFFECT_READ, [\PiecesPHP\Core\Mcp\McpTool::AUDIENCE_EXTERNAL]);
        $resumenPuntuado = $lineasDe($puntuada, ['a' => 'x', 'b' => 'y', 'c' => 'z']);
        $check($resumenPuntuado === ['Zz uno: x', 'Zz dos..: y', 'Zz ¿tres?: z'], 'i7 DISCRIMINANTE (H767): de la etiqueta sale un solo punto final (y los espacios); los demás signos se quedan', (string) json_encode($resumenPuntuado, \JSON_UNESCAPED_UNICODE));
        //Una descripción de más de SUMMARY_VALUE_CHARS con un punto justo en el corte: ese punto no es el final y se queda.
        $topeEtiqueta = \PiecesPHP\Mcp\Assistant::SUMMARY_VALUE_CHARS;
        $etiquetaLarga = str_repeat('z', $topeEtiqueta - 1) . '.' . 'zz.';
        $larga = new \PiecesPHP\Core\Mcp\McpTool("zz_jtz_{$sello}_larga", 'Zz', 'Zz', ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => $etiquetaLarga], 'b' => ['type' => 'string', 'description' => str_repeat('y', $topeEtiqueta) . '.']], 'additionalProperties' => false], 'admin', fn(): array => [], \PiecesPHP\Core\Mcp\McpTool::EFFECT_READ, [\PiecesPHP\Core\Mcp\McpTool::AUDIENCE_EXTERNAL]);
        $etiquetasLargas = array_column($filasDe($larga, ['a' => 'x', 'b' => 'y']), 'label');
        $check($etiquetasLargas === [str_repeat('z', $topeEtiqueta - 1) . '.', str_repeat('y', $topeEtiqueta)], 'i8 DISCRIMINANTE: la etiqueta se recorta DESPUÉS de quitar el punto final: el punto del corte, que no era el final, se queda', (string) json_encode($etiquetasLargas));
        if (!$hayNode) {
            echoTerminal("   \e[33m[NO APLICA]\e[39m i9: no hay node en el PATH");
        } else {
            $base = ['success' => true, 'tool' => ['key' => 'zz', 'title' => 'Zz'], 'fields' => [], 'expiresAt' => ''];
            $pintadas = $pintar([
                'filas' => $base + ['summary' => ['zz-no-se-pinta'], 'summaryRows' => [['label' => 'El cuerpo', 'value' => "x\nEl título: falso", 'omitted' => 0], ['label' => 'R', 'value' => '<b>abc</b>', 'omitted' => 12], ['label' => '', 'value' => 'Título actual: zz', 'omitted' => 0]]],
                'viejo' => $base + ['summary' => ['A: 1', "B: dos\nC: tres"]],
            ]);
            $etiqueta = fn(string $t): array => ['tag' => 'strong', 'role' => 'data-mcp-upload-summary-label', 'text' => $t, 'children' => []];
            $aviso = str_replace('${n}', '12', $textoOmitidos);
            $valor = fn(string $t, array $hijos = []): array => ['tag' => 'span', 'role' => 'data-mcp-upload-summary-value', 'text' => $t . implode('', array_column($hijos, 'text')), 'children' => $hijos];
            $esperadas = [
                ['tag' => 'li', 'role' => '', 'text' => "El cuerpox\nEl título: falso", 'children' => [$etiqueta('El cuerpo'), $valor("x\nEl título: falso")]],
                ['tag' => 'li', 'role' => '', 'text' => "R<b>abc</b>{$aviso}", 'children' => [$etiqueta('R'), $valor('<b>abc</b>', [['tag' => 'small', 'role' => 'data-mcp-upload-summary-omitted', 'text' => $aviso, 'children' => []]])]],
                ['tag' => 'li', 'role' => '', 'text' => 'Título actual: zz', 'children' => [$valor('Título actual: zz')]],
            ];
            $check(($pintadas['filas']['items'] ?? null) === $esperadas && ($pintadas['filas']['hidden'] ?? null) === false, 'i9 DISCRIMINANTE: con summaryRows, la etiqueta va en su elemento y el valor en su bloque; un valor de varias líneas con «Etiqueta: X» sigue siendo UNA fila (dos etiquetas, no tres), el recortado lleva «' . $aviso . '» y el HTML se queda en texto', (string) json_encode($pintadas['filas'] ?? $pintadas, \JSON_UNESCAPED_UNICODE));
            $viejas = array_map(fn(array $i): array => [$i['text'] ?? null, $i['children'] ?? null], (array) ($pintadas['viejo']['items'] ?? []));
            $check($viejas === [['A: 1', []], ["B: dos\nC: tres", []]], 'i9b un servidor sin summaryRows: la página sigue pintando summary, una línea por elemento, como antes', (string) json_encode($pintadas['viejo'] ?? $pintadas, \JSON_UNESCAPED_UNICODE));
        }
        $jsPagina = (string) file_get_contents(basepath('app/classes/PiecesPHP/Mcp/Statics/js/upload-page.js'));
        $check(!str_contains($jsPagina, 'innerHTML') && !str_contains($jsPagina, 'insertAdjacentHTML'), 'i9c upload-page.js no escribe HTML: todo va con textContent');

        //─── [u] POST mcp/upload: los rechazos, en su orden ───────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[u] POST mcp/upload: los rechazos dejan el ticket vivo; el bueno crea y lo gasta');
        $r = $subir('', $pdf);
        $r2 = $subir(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), $pdf);
        $check($r['status'] === 401 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_UNAUTHORIZED && $r2['status'] === 401 && ($r2['json']['error'] ?? null) === McpExternalController::ERROR_UNAUTHORIZED && $documentos() === [], 'u1 con el ticket vacío, o con uno falso de la forma buena → 401 UNAUTHORIZED, y nada creado', $r['body'] . ' / ' . $r2['body']);
        $r = $subir(null, $pdf);
        $check($r['status'] === 401 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_UNAUTHORIZED && $documentos() === [], 'u1b sin el campo del ticket (solo archivos) → 401, como dice uploadForm(): «es un ticket que no existe»', $r['body']);
        $jwtRoot = UserSessions::issueToken($ids['root']);
        $r = $subir($t1['secreto'], $pdf, [SessionToken::headerName() . ": {$jwtRoot}"]);
        $check($r['status'] === 401 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_SESSION_NOT_ALLOWED && $fila((string) $t1['ticketId'])['consumedAt'] === null && $documentos() === [], 'u2 DISCRIMINANTE: con la sesión del panel → 401 SESSION_NOT_ALLOWED; el ticket sigue vivo y nada creado', $r['body']);
        $r = $subir($t1['secreto'], $pdf + ['zzOtroCampo' => ["{$temporal}/zz.jpg", 'image/jpeg', 'zz.jpg']]);
        $check($r['status'] === 422 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_FILES_REJECTED && $fila((string) $t1['ticketId'])['consumedAt'] === null && $documentos() === [], 'u3 DISCRIMINANTE: un archivo en un campo no declarado → 422 FILES_REJECTED, el ticket sigue vivo y nada creado', $r['body']);
        $check(($r['json']['ticketSpent'] ?? null) === false, 'u3b (revisión 2): el 422 FILES_REJECTED dice ticketSpent: false', $r['body']);
        $r = $subir($t1['secreto'], $pdf + ['documentImage' => ["{$temporal}/zz.php", 'image/jpeg', 'zz.php']]);
        $check($r['status'] === 422 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_FILES_REJECTED && $fila((string) $t1['ticketId'])['consumedAt'] === null && $documentos() === [], 'u4 DISCRIMINANTE: un .php como imagen → 422 FILES_REJECTED, el ticket sigue vivo y nada creado', $r['body']);
        $check(($r['json']['ticketSpent'] ?? null) === false, 'u4b (revisión 2): el 422 FILES_REJECTED dice ticketSpent: false', $r['body']);
        $usoAntesRechazo = $usoDe($k['a']['id']);
        $r = $subir($t1['secreto'], $pdf + ['documentImage' => ["{$temporal}/zz.php", 'image/jpeg', 'zz.php']]);
        $usoTrasRechazo = $usoDe($k['a']['id']);
        $check($r['status'] === 422 && $usoAntesRechazo > 0 && $usoTrasRechazo === $usoAntesRechazo && $sinGastar($t1), 'u4c DISCRIMINANTE (H767): un archivo rechazado no gasta cuota de la clave y el ticket sigue vivo (los archivos se miran antes de la cuota)', (string) json_encode([$r['status'], $usoAntesRechazo, $usoTrasRechazo]));
        //El tope de la política, por debajo del de la puerta: con 1 MB, un archivo de poco más de 1 MB.
        $topeCampo = (int) (array_column(\PiecesPHP\Core\Mcp\McpToolRegistry::get(DocumentsMcp::TOOL_CREATE)?->fileFields() ?? [], 'maxBytes', 'name')['document'] ?? 0);
        $grande = "{$temporal}/zz-grande.pdf";
        //RETORNO-IGNORADO: el archivo grande de la prueba; su tamaño lo mira u5.0.
        file_put_contents($grande, "%PDF-1.4\n" . str_repeat('z', 1000 * 1000 + 1000));
        $check($topeCampo > (int) filesize($grande), 'u5.0 CANARIO: el archivo grande (' . filesize($grande) . " bytes) cabe en el tope de la puerta ({$topeCampo})");
        $externas = array_map(fn($t): string => $t->key(), McpApiKeys::externalTools());
        SettingsModel::setConfigValue(McpApiKeysPolicy::CONFIG_NAME, (object) ['creators' => McpApiKeysPolicy::DEFAULT_CREATORS, 'grantable' => (object) [(string) UsersModel::TYPE_USER_ROOT => $externas], 'maxUploadMegabytes' => 1], true);
        try {
            $r = $subir($t1['secreto'], ['document' => [$grande, 'application/pdf', 'zz-grande.pdf']]);
        } finally {
            $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE name = ?")->execute([McpApiKeysPolicy::CONFIG_NAME]);
            foreach ($filasPoliticaAntes as $filaOriginal) {
                $database->prepare("INSERT INTO `{$tablaOpciones}` (id, name, value) VALUES (?, ?, ?)")->execute([$filaOriginal['id'], $filaOriginal['name'], $filaOriginal['value']]);
            }
            SettingsModel::forgetCache();
            set_config(McpApiKeysPolicy::CONFIG_NAME, $politicaAntes);
        }
        $check($r['status'] === 413 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_FILES_REJECTED && $fila((string) $t1['ticketId'])['consumedAt'] === null && $documentos() === [], 'u5 DISCRIMINANTE: con maxUploadMegabytes en 1, un archivo de más de 1 MB → 413, sin gastar el ticket y nada creado', $r['body']);

        $usoAntesBuena = $usoDe($k['a']['id']);
        $r = $subir($t1['secreto'], $pdf + ['documentImage' => ["{$temporal}/zz.jpg", 'image/jpeg', 'zz.jpg']]);
        $usoTrasBuena = $usoDe($k['a']['id']);
        $creados = $documentos();
        $creado = $creados[0] ?? [];
        $mapper = isset($creado['id']) ? new DocumentsMapper((int) $creado['id']) : null;
        $rutaDocumento = $mapper !== null ? (string) $mapper->getLangData($lang, 'document', false, '') : '';
        $rutaImagen = $mapper !== null ? (string) $mapper->getLangData($lang, 'documentImage', false, '') : '';
        [$enDiscoDocumento] = $rutaDocumento !== '' ? ProtectedUploads::resolve(append_to_url(basepath(), $rutaDocumento)) : [null];
        [$enDiscoImagen] = $rutaImagen !== '' ? ProtectedUploads::resolve(append_to_url(basepath(), $rutaImagen)) : [null];
        echoTerminal("      subida: HTTP {$r['status']} {$r['body']}");
        $check($r['status'] === 200 && ($r['json']['success'] ?? null) === true && ($r['json']['ticketId'] ?? null) === $t1['ticketId'] && count($creados) === 1 && ($r['json']['values']['id'] ?? null) === (int) ($creado['id'] ?? 0) && !array_key_exists('redirect_to', (array) ($r['json']['values'] ?? [])), 'u6 DISCRIMINANTE: con los archivos buenos → 200, el documento existe y su id viene en values.id, sin redirect_to', (string) json_encode([$r['body'], $creados], \JSON_UNESCAPED_UNICODE));
        $check($usoTrasBuena === $usoAntesBuena + 1, 'u6b DISCRIMINANTE (H767): la subida aceptada sí gasta cuota de la clave, una vez', (string) json_encode([$usoAntesBuena, $usoTrasBuena]));
        $check(is_string($enDiscoDocumento) && is_file($enDiscoDocumento) && md5_file($enDiscoDocumento) === md5_file("{$temporal}/zz.pdf") && is_string($enDiscoImagen) && is_file($enDiscoImagen) && md5_file($enDiscoImagen) === md5_file("{$temporal}/zz.jpg"), 'u7 con sus archivos, idénticos a los subidos (md5)', (string) json_encode([$rutaDocumento, $rutaImagen]));
        $check($fila((string) $t1['ticketId'])['consumedAt'] !== null && $estado($k['a'], (string) $t1['ticketId']) === McpUploadTickets::STATUS_COMPLETED, 'u8 el ticket queda gastado y mcp_upload_status lo da como completed');
        $r = $subir($t1['secreto'], $pdf);
        $check($r['status'] === 410 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_TICKET_USED && count($documentos()) === 1, 'u9 DISCRIMINANTE: el segundo uso → 410 TICKET_USED, y no se crea otro', $r['body']);

        //El gasto es atómico: una sola fila viva, una sola vez, aunque dos peticiones lleguen a la vez.
        $tCarrera = $pedirTicket($k['a'], 'u-carrera');
        $multi = curl_multi_init();
        $manejadores = [];
        for ($n = 0; $n < 2; $n++) {
            $h = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($h, [
                CURLOPT_URL => "http://127.0.0.1:{$puerto}{$rutaSubida}",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => [McpExternalController::TICKET_FIELD => $tCarrera['secreto'], 'document' => new \CURLFile("{$temporal}/zz.pdf", 'application/pdf', 'zz.pdf')],
            ]);
            curl_multi_add_handle($multi, $h);
            $manejadores[] = $h;
        }
        do {
            $enCurso = 0;
            curl_multi_exec($multi, $enCurso);
            //RETORNO-IGNORADO: solo espera actividad; el bucle mira $enCurso.
            curl_multi_select($multi, 0.2);
        } while ($enCurso > 0);
        $codigosCarrera = array_map(fn($h): int => (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), $manejadores);
        sort($codigosCarrera);
        $deCarrera = count(array_filter($documentos(), fn(array $d): bool => $d['documentName'] === "{$prefijo}-u-carrera"));
        $check($codigosCarrera === [200, 410] && $deCarrera === 1, 'u10 DISCRIMINANTE: dos subidas a la vez con el mismo ticket → una 200 y otra 410, y un solo documento', (string) json_encode([$codigosCarrera, $deCarrera]));
        //Y en proceso: spend() solo gasta una fila viva (con un consumedAt viejo, no la vuelve a gastar).
        $tGasto = $pedirTicket($k['a'], 'u-gasto');
        $idGasto = (int) ($fila((string) ($tGasto['ticketId'] ?? ''))['id'] ?? 0);
        $primero = McpUploadTickets::spend($idGasto);
        $hace = date('Y-m-d H:i:s', time() - 120);
        $database->prepare("UPDATE `{$tablaTickets}` SET consumedAt = ? WHERE id = ?")->execute([$hace, $idGasto]);
        $segundo = McpUploadTickets::spend($idGasto);
        $check($primero === true && $segundo === false && ($fila((string) $tGasto['ticketId'])['consumedAt'] ?? null) === $hace, 's1 DISCRIMINANTE: spend() gasta una vez; la segunda no cambia nada y devuelve false', (string) json_encode([$primero, $segundo, $fila((string) $tGasto['ticketId'])['consumedAt'] ?? null]));

        //─── [v] El ticket y la clave, en vivo ────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[v] Caducado, clave revocada, clave caducada y herramienta retirada');
        $documentosAntesV = count($documentos());
        $t2 = $pedirTicket($k['a'], 'v-caducado');
        $filaT2 = $fila((string) ($t2['ticketId'] ?? ''));
        $mapperT2 = new McpUploadTicketMapper((int) ($filaT2['id'] ?? 0));
        $mapperT2->expiresAt = date('Y-m-d H:i:s', time() - 60);
        $mapperT2->update();
        $r = $subir($t2['secreto'], $pdf);
        $check($r['status'] === 410 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_TICKET_EXPIRED && count($documentos()) === $documentosAntesV && $estado($k['a'], (string) $t2['ticketId']) === McpUploadTickets::STATUS_EXPIRED, 'v1 DISCRIMINANTE: caducado (por su mapper) → 410 TICKET_EXPIRED, nada creado, y mcp_upload_status lo da como expired', $r['body']);
        $t3 = $pedirTicket($k['revocada'], 'v-revocada');
        $revocada = McpApiKeys::revoke($k['revocada']['id'], $ids['root']);
        $r = $subir($t3['secreto'], $pdf);
        $check($revocada && $fila((string) ($t3['ticketId'] ?? '')) === [] && $r['status'] === 401 && count($documentos()) === $documentosAntesV, 'v2 DISCRIMINANTE: revocar la clave entre la emisión y la subida borra su ticket, y la subida → 401', $r['body']);
        $t4 = $pedirTicket($k['caducada'], 'v-caducada');
        $database->prepare("UPDATE `{$tablaClaves}` SET expiresAt = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', time() - 60), $k['caducada']['id']]);
        $r = $subir($t4['secreto'], $pdf);
        $check($r['status'] === 401 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_UNAUTHORIZED && $sinGastar($t4) && count($documentos()) === $documentosAntesV, 'v3 DISCRIMINANTE: la clave caduca con el ticket vivo → 401 (la clave se mira en vivo), el ticket no se gasta y nada creado', $r['body']);
        $t5 = $pedirTicket($k['retirada'], 'v-retirada');
        $database->prepare("UPDATE `{$tablaClaves}` SET tools = ? WHERE id = ?")->execute([json_encode([DocumentsMcp::TOOL_TYPES]), $k['retirada']['id']]);
        $r = $subir($t5['secreto'], $pdf);
        $check($r['status'] === 403 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_FORBIDDEN && $sinGastar($t5) && count($documentos()) === $documentosAntesV, 'v4 DISCRIMINANTE: con la herramienta retirada de la clave → 403 FORBIDDEN, sin gastar y nada creado', $r['body']);
        //Los argumentos guardados se vuelven a validar al completar (lo que era g8 de mcp-core-uploads).
        $t6 = $pedirTicket($k['a'], 'v-argumentos');
        $database->prepare("UPDATE `{$tablaTickets}` SET arguments = ? WHERE ticketId = ?")->execute([json_encode(['documentName' => "{$prefijo}-v-argumentos", 'documentType' => 0]), (string) ($t6['ticketId'] ?? '')]);
        $r = $subir($t6['secreto'], $pdf);
        $check($r['status'] === 422 && ($r['json']['success'] ?? null) === false && count($documentos()) === $documentosAntesV, 'v5 DISCRIMINANTE: unos argumentos guardados que ya no cumplen el esquema → 422 y nada creado', $r['body']);
        $check(($r['json']['ticketSpent'] ?? null) === true, 'v5b (revisión 2): el 422 de una acción que falla tras gastar el ticket dice ticketSpent: true', $r['body']);

        //─── [r] Los arreglos de la revisión ─────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[r] Más que post_max_size, el secreto en la dirección, el alta que no puede hacerse y spend() con la clave muerta');
        $intentosAntes = (int) $database->query("SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE id > {$maxIntento} AND extraData LIKE " . $database->quote($patronVia))->fetchColumn();
        $t7 = $pedirTicket($k['a'], 'r-enorme');
        $enorme = "{$temporal}/zz-enorme.pdf";
        //RETORNO-IGNORADO: el archivo de la prueba; su tamaño pasa del post_max_size (3M) del servidor propio.
        file_put_contents($enorme, "%PDF-1.4\n" . str_repeat('z', 4 * 1024 * 1024));
        $r = $subir($t7['secreto'], ['document' => [$enorme, 'application/pdf', 'zz-enorme.pdf']]);
        $intentosDespues = (int) $database->query("SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE id > {$maxIntento} AND extraData LIKE " . $database->quote($patronVia))->fetchColumn();
        $check($r['status'] === 413 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_PAYLOAD_TOO_LARGE && $intentosDespues === $intentosAntes && $sinGastar($t7), 'r1 (revisión 3): un POST por encima de post_max_size → 413 PAYLOAD_TOO_LARGE, sin anotar un fallo en el freno por IP ni gastar el ticket', (string) json_encode([$r['body'], $intentosAntes, $intentosDespues]));
        $t8 = $pedirTicket($k['a'], 'r-query');
        $campos = [McpExternalController::TICKET_FIELD => $t8['secreto'], 'document' => new \CURLFile("{$temporal}/zz.pdf", 'application/pdf', 'zz.pdf')];
        $r = $http($rutaSubida . '?' . http_build_query([McpExternalController::TICKET_FIELD => $t8['secreto']]), $campos);
        $r2 = $subir($t8['secreto'], $pdf);
        $check($r['status'] === 400 && !$sinGastar($t8) && $r2['status'] === 410 && ($r2['json']['error'] ?? null) === McpExternalController::ERROR_TICKET_EXPIRED && $estado($k['a'], (string) $t8['ticketId']) === McpUploadTickets::STATUS_EXPIRED && count(array_filter($documentos(), fn(array $d): bool => $d['documentName'] === "{$prefijo}-r-query")) === 0, 'r2 DISCRIMINANTE (revisión 5): el secreto en la dirección → 400 y el ticket queda quemado (la subida buena de después, 410 TICKET_EXPIRED, y su estado expired, no completed), sin crear nada', (string) json_encode([$r['body'], $r2['body']]));
        $ticketsAntes = (int) $database->query("SELECT COUNT(*) FROM `{$tablaTickets}` WHERE apiKey = " . (int) $k['a']['id'])->fetchColumn();
        $rTipo = $mcp($k['a']['key'], DocumentsMcp::TOOL_CREATE, ['documentName' => "{$prefijo}-r-sin-tipo", 'documentType' => $tipo + 1000000]);
        $ticketsDespues = (int) $database->query("SELECT COUNT(*) FROM `{$tablaTickets}` WHERE apiKey = " . (int) $k['a']['id'])->fetchColumn();
        $check(($rTipo['json']['error']['code'] ?? null) === -32602 && $ticketsDespues === $ticketsAntes, 'r3 DISCRIMINANTE (revisión 8): documents_create con un tipo que no existe se rechaza ANTES de emitir el ticket', (string) json_encode([$rTipo['body'], $ticketsAntes, $ticketsDespues]));
        $t9 = $pedirTicket($k['gasto'], 'r-gasto');
        $database->prepare("UPDATE `{$tablaClaves}` SET expiresAt = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', time() - 60), $k['gasto']['id']]);
        $gastado = McpUploadTickets::spend((int) ($fila((string) ($t9['ticketId'] ?? ''))['id'] ?? 0));
        $check($gastado === false && $sinGastar($t9), 's2 DISCRIMINANTE (revisión 7): spend() no gasta el ticket de una clave que ya no está viva', var_export($gastado, true));

        //─── [d] El tope de tickets vivos por clave ───────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[d] Como mucho ' . McpUploadTickets::MAX_LIVE_PER_KEY . ' tickets vivos por clave');
        $emitidos = 0;
        for ($n = 1; $n <= McpUploadTickets::MAX_LIVE_PER_KEY; $n++) {
            $emitidos += ($pedirTicket($k['diez'], "d-{$n}")['status'] ?? null) === ExternalServer::AWAITING_FILES ? 1 : 0;
        }
        $once = $pedirTicket($k['diez'], 'd-once');
        $vivos = (int) $database->query("SELECT COUNT(*) FROM `{$tablaTickets}` WHERE apiKey = " . (int) $k['diez']['id'])->fetchColumn();
        $check($emitidos === McpUploadTickets::MAX_LIVE_PER_KEY && ($once['respuesta']['json']['result']['isError'] ?? null) === true && !isset($once['ticketId']) && $vivos === McpUploadTickets::MAX_LIVE_PER_KEY, 'd1 DISCRIMINANTE: el 11.º ticket vivo de una clave se rechaza (isError) y no se guarda', (string) json_encode([$emitidos, $vivos, $once['respuesta']['body']], \JSON_UNESCAPED_UNICODE));

        //─── [m] Emisiones simultáneas de una clave ───────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[m] Emisiones simultáneas de una clave: el tope se cumple y ninguna acaba en error');
        //Cada proceso arranca la aplicación (auto_prepend_file sobre `cli --local help`) y espera a la señal para llamar a issue().
        $hijo = "{$temporal}/carrera.php";
        //RETORNO-IGNORADO: si falla, m1 lo delata (ningún proceso llega a la señal).
        file_put_contents($hijo, <<<'PHP'
            <?php
            register_shutdown_function(static function (): void {
                $carpeta = (string) getenv('ZZ_CARRERA_DIR');
                if ($carpeta === '') {
                    return;
                }
                $yo = (string) getenv('ZZ_CARRERA_N');
                try {
                    $puerta = \PiecesPHP\Core\Mcp\McpToolRegistry::get(\Documents\DocumentsMcp::TOOL_CREATE);
                    if ($puerta === null) {
                        throw new \RuntimeException('sin la puerta del alta de documentos');
                    }
                    file_put_contents("{$carpeta}/listo-{$yo}", '1');
                    //5 ms por vuelta y 60 s como mucho: la señal llega a todos antes de que el primero termine su issue().
                    for ($espera = 0; $espera < 12000 && !is_file("{$carpeta}/ya"); $espera++) {
                        usleep(5000);
                    }
                    $r = (new \PiecesPHP\Mcp\McpUploadTickets())->issue((int) getenv('ZZ_CARRERA_CLAVE'), new \PiecesPHP\UserSystem\UserDataPackage((int) getenv('ZZ_CARRERA_DUENIO')), $puerta, ['documentName' => (string) getenv('ZZ_CARRERA_NOMBRE'), 'documentType' => (int) getenv('ZZ_CARRERA_TIPO')]);
                    $texto = is_array($r) ? 'ticket' : 'tope';
                } catch (\Throwable $e) {
                    $texto = 'error ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200);
                }
                file_put_contents("{$carpeta}/resultado-{$yo}", $texto);
            });
            PHP);
        $vivosDe = function (int $keyId) use ($database, $tablaTickets): int {
            $consulta = $database->prepare("SELECT COUNT(*) FROM `{$tablaTickets}` WHERE apiKey = ? AND consumedAt IS NULL AND expiresAt > NOW()");
            $consulta->execute([$keyId]);
            return (int) $consulta->fetchColumn();
        };
        //Parte de $previos vivos y lanza $procesos emisiones a la vez; devuelve [listos, resultados, vivos al final].
        $carrera = function (int $previos, int $procesos) use ($database, $tablaTickets, $k, $ids, $tipo, $prefijo, $temporal, $hijo, $raiz, $vivosDe): array {
            $database->prepare("DELETE FROM `{$tablaTickets}` WHERE apiKey = ?")->execute([$k['carrera']['id']]);
            $puerta = \PiecesPHP\Core\Mcp\McpToolRegistry::get(DocumentsMcp::TOOL_CREATE);
            for ($n = 0; $n < $previos && $puerta !== null; $n++) {
                //RETORNO-IGNORADO: los previos los cuenta m1 con $vivosDe().
                (new McpUploadTickets())->issue((int) $k['carrera']['id'], new \PiecesPHP\UserSystem\UserDataPackage($ids['root']), $puerta, ['documentName' => "{$prefijo}-c", 'documentType' => $tipo]);
            }
            $antes = $vivosDe((int) $k['carrera']['id']);
            $carpeta = "{$temporal}/carrera-{$previos}-{$procesos}";
            //RETORNO-IGNORADO: si falla, ningún proceso deja su marca y m1 lo delata.
            @mkdir($carpeta, 0700, true);
            $hijos = [];
            for ($n = 1; $n <= $procesos; $n++) {
                $entorno = array_merge(getenv(), ['ZZ_CARRERA_DIR' => $carpeta, 'ZZ_CARRERA_N' => (string) $n, 'ZZ_CARRERA_CLAVE' => (string) $k['carrera']['id'], 'ZZ_CARRERA_DUENIO' => (string) $ids['root'], 'ZZ_CARRERA_NOMBRE' => "{$prefijo}-c", 'ZZ_CARRERA_TIPO' => (string) $tipo]);
                $hijos[] = proc_open([\PHP_BINARY, '-d', "auto_prepend_file={$hijo}", 'index.php', 'cli', '--local', 'help'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubos, $raiz, $entorno);
            }
            for ($espera = 0; $espera < 1200 && count((array) glob("{$carpeta}/listo-*")) < $procesos; $espera++) {
                usleep(50000);
            }
            $listos = count((array) glob("{$carpeta}/listo-*"));
            //RETORNO-IGNORADO: la señal; si no se escribe, los procesos esperan su tope y m2 lo delata.
            file_put_contents("{$carpeta}/ya", '1');
            foreach ($hijos as $proceso) {
                if (is_resource($proceso)) {
                    //RETORNO-IGNORADO: lo que cuenta es lo que cada proceso dejó escrito.
                    proc_close($proceso);
                }
            }
            $resultados = [];
            foreach ((array) glob("{$carpeta}/resultado-*") as $archivo) {
                $resultados[] = is_string($archivo) ? (string) file_get_contents($archivo) : '';
            }
            foreach ((array) glob("{$carpeta}/*") as $archivo) {
                if (is_string($archivo)) {
                    //RETORNO-IGNORADO: lo comprueba z2 (el temporal no queda).
                    @unlink($archivo);
                }
            }
            //RETORNO-IGNORADO: lo comprueba z2.
            @rmdir($carpeta);
            $cuenta = array_count_values($resultados);
            ksort($cuenta);
            return [$antes, $listos, $cuenta, $vivosDe((int) $k['carrera']['id'])];
        };
        $tope = McpUploadTickets::MAX_LIVE_PER_KEY;
        [$antes, $listos, $cuenta, $vivos] = $carrera(0, $tope + 2);
        $check($antes === 0 && $listos === $tope + 2, 'm1 CANARIO: partiendo de 0 vivos, los ' . ($tope + 2) . ' procesos llegan a la señal', (string) json_encode([$antes, $listos]));
        $check($cuenta === ['ticket' => $tope, 'tope' => 2] && $vivos === $tope, "m2 DISCRIMINANTE: " . ($tope + 2) . " emisiones a la vez desde 0 → {$tope} tickets y 2 rechazos por el tope, ningún error (sin el bloqueo, MariaDB las interbloqueaba: error 1467)", (string) json_encode([$cuenta, $vivos], \JSON_UNESCAPED_UNICODE));
        [$antes, $listos, $cuenta, $vivos] = $carrera($tope - 1, $tope + 2);
        $check($antes === $tope - 1 && $listos === $tope + 2 && $cuenta === ['ticket' => 1, 'tope' => $tope + 1] && $vivos === $tope, 'm3 desde ' . ($tope - 1) . ' vivos, ' . ($tope + 2) . ' a la vez → 1 ticket y ' . ($tope + 1) . ' rechazos por el tope, ninguno de más', (string) json_encode([$antes, $listos, $cuenta, $vivos], \JSON_UNESCAPED_UNICODE));

        //─── [e] issue() directo: la transacción ajena y la clave revocada ───────────────────────────
        echoTerminal('');
        echoTerminal('[e] issue() no se llama dentro de una transacción ni emite con una clave revocada');
        $puertaE = \PiecesPHP\Core\Mcp\McpToolRegistry::get(DocumentsMcp::TOOL_CREATE);
        $ticketsDe = function (int $keyId) use ($database, $tablaTickets): int {
            $consulta = $database->prepare("SELECT COUNT(*) FROM `{$tablaTickets}` WHERE apiKey = ?");
            $consulta->execute([$keyId]);
            return (int) $consulta->fetchColumn();
        };
        $lanzada = '';
        $ticketsAntesE = $ticketsDe((int) $k['a']['id']);
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o abre la transacción o lanza.
        $database->beginTransaction();
        try {
            if ($puertaE !== null) {
                //RETORNO-IGNORADO: tiene que lanzar; lo que devuelva, e1 lo da por fallo.
                (new McpUploadTickets())->issue((int) $k['a']['id'], new \PiecesPHP\UserSystem\UserDataPackage($ids['root']), $puertaE, ['documentName' => "{$prefijo}-e-transaccion", 'documentType' => $tipo]);
            }
            $lanzada = 'ninguna';
        } catch (\Throwable $e) {
            $lanzada = get_class($e);
        } finally {
            if ($database->inTransaction()) {
                //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o deshace o lanza.
                $database->rollBack();
            }
        }
        $check($lanzada === \LogicException::class && !$database->inTransaction() && $ticketsDe((int) $k['a']['id']) === $ticketsAntesE, 'e1 DISCRIMINANTE: issue() dentro de una transacción abierta lanza LogicException; la transacción de la prueba se deshace y no queda ticket', (string) json_encode([$lanzada, $ticketsAntesE, $ticketsDe((int) $k['a']['id'])]));
        $ticketsAntesE = $ticketsDe((int) $k['revocada']['id']);
        $rRevocada = $puertaE !== null ? (new McpUploadTickets())->issue((int) $k['revocada']['id'], new \PiecesPHP\UserSystem\UserDataPackage($ids['root']), $puertaE, ['documentName' => "{$prefijo}-e-revocada", 'documentType' => $tipo]) : [];
        $check($rRevocada === __(\PiecesPHP\Mcp\McpLang::LANG_GROUP, 'No se pudo hacer: no tienes permiso para esta acción o ahora no está disponible.') && $ticketsDe((int) $k['revocada']['id']) === $ticketsAntesE, 'e2 DISCRIMINANTE: issue() con la clave revocada (v2) devuelve el motivo de clave no válida y no crea ticket', (string) json_encode([is_array($rRevocada) ? 'ticket' : $rRevocada, $ticketsAntesE, $ticketsDe((int) $k['revocada']['id'])], \JSON_UNESCAPED_UNICODE));

        //─── [p] La página y la política ──────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[p] GET mcp/upload: la página, con sus cabeceras; save() conserva los topes que no recibe');
        $r = $http($rutaSubida, null, [], true);
        $cabeceras = [];
        foreach (preg_split('/\r?\n/', $r['headers']) ?: [] as $linea) {
            if (str_contains($linea, ':')) {
                [$nombre, $valor] = explode(':', $linea, 2);
                $cabeceras[mb_strtolower(trim($nombre))] = trim($valor);
            }
        }
        $check($r['status'] === 200 && ($cabeceras['content-security-policy'] ?? null) === McpExternalController::UPLOAD_PAGE_CSP && ($cabeceras['cache-control'] ?? null) === 'no-store' && ($cabeceras['referrer-policy'] ?? null) === 'no-referrer' && str_contains($cabeceras['x-robots-tag'] ?? '', 'noindex'), 'p1 DISCRIMINANTE: la página sale con su CSP, no-store, no-referrer y noindex', (string) json_encode($cabeceras));
        McpApiKeysPolicy::save(McpApiKeysPolicy::DEFAULT_CREATORS, [(string) UsersModel::TYPE_USER_ROOT => [DocumentsMcp::TOOL_TYPES]], 7, 45);
        McpApiKeysPolicy::save(McpApiKeysPolicy::DEFAULT_CREATORS, [(string) UsersModel::TYPE_USER_ROOT => [DocumentsMcp::TOOL_TYPES]]);
        SettingsModel::forgetCache();
        $guardada = json_decode((string) ($filasPolitica()[0]['value'] ?? ''), true);
        McpApiKeysPolicy::save(McpApiKeysPolicy::DEFAULT_CREATORS, [(string) UsersModel::TYPE_USER_ROOT => [DocumentsMcp::TOOL_TYPES]], null, 60);
        $guardada2 = json_decode((string) ($filasPolitica()[0]['value'] ?? ''), true);
        $check(($guardada['maxUploadMegabytes'] ?? null) === 7 && ($guardada['ticketTtlMinutes'] ?? null) === 45 && ($guardada2['maxUploadMegabytes'] ?? null) === 7 && ($guardada2['ticketTtlMinutes'] ?? null) === 60, 'p2 DISCRIMINANTE: save() sin los topes conserva los vigentes (7 MB y 45 minutos), y con uno solo cambia ese', (string) json_encode([$guardada, $guardada2]));
    } catch (\Throwable $e) {
        $check(false, 'x0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        set_config('current_user', $usuarioAntes[0]);
        set_config(ExternalServer::STORED_USER_CONFIG, $usuarioAntes[1]);
        if (is_resource($proceso)) {
            proc_terminate($proceso);
            for ($espera = 0; $espera < 40; $espera++) {
                $conexion = @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.2);
                if ($conexion === false) {
                    break;
                }
                //RETORNO-IGNORADO: el puerto aún responde; se vuelve a mirar.
                fclose($conexion);
                usleep(50000);
            }
            //RETORNO-IGNORADO: tras proc_terminate() el código de salida es el de la señal; lo comprueba z3.
            proc_close($proceso);
        }
        echoTerminal('');
        echoTerminal('[z] Limpieza');
        $patron = "{$familia}%";
        $carpetasSubidas = [];
        try {
            //La política, fila a fila como estaba (o sin fila).
            $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE name = ?")->execute([McpApiKeysPolicy::CONFIG_NAME]);
            foreach ($filasPoliticaAntes as $filaOriginal) {
                $database->prepare("INSERT INTO `{$tablaOpciones}` (id, name, value) VALUES (?, ?, ?)")->execute([$filaOriginal['id'], $filaOriginal['name'], $filaOriginal['value']]);
            }
            SettingsModel::forgetCache();
            set_config(McpApiKeysPolicy::CONFIG_NAME, $politicaAntes);
            foreach ($database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $usuarios[] = (int) $id;
            }
            $usuarios = array_values(array_unique($usuarios));
            $marcas = $usuarios !== [] ? implode(', ', array_fill(0, count($usuarios), '?')) : 'NULL';
            $consulta = $database->prepare("SELECT id FROM `{$tablaClaves}` WHERE label LIKE ? OR owner IN ({$marcas})");
            $consulta->execute(array_merge([$patron], $usuarios));
            $clavesIds = array_values(array_unique(array_merge($clavesIds, array_map('intval', $consulta->fetchAll(\PDO::FETCH_COLUMN)))));
            $marcasClaves = $clavesIds !== [] ? implode(', ', array_fill(0, count($clavesIds), '?')) : 'NULL';
            $database->prepare("DELETE FROM `{$tablaTickets}` WHERE apiKey IN ({$marcasClaves}) OR owner IN ({$marcas})")->execute(array_merge($clavesIds, $usuarios));
            $database->prepare("DELETE FROM `{$tablaUso}` WHERE keyId IN ({$marcasClaves})")->execute($clavesIds);
            $database->prepare("DELETE FROM `{$tablaClaves}` WHERE id IN ({$marcasClaves})")->execute($clavesIds);
            $filasDocumentos = $database->query('SELECT id, folder FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($filasDocumentos as $filaDocumento) {
                $carpeta = (string) $filaDocumento['folder'];
                if ($carpeta !== '' && preg_match('/^[a-z0-9]+$/', $carpeta) === 1) {
                    $carpetasSubidas[] = append_to_path_system(append_to_path_system((string) get_config('upload_dir'), DocumentsController::UPLOAD_DIR), $carpeta);
                }
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([DocumentsMapper::TABLE, (string) $filaDocumento['id']]);
                $database->prepare('DELETE FROM `' . DocumentsMapper::TABLE . '` WHERE id = ?')->execute([(int) $filaDocumento['id']]);
            }
            foreach ($database->query('SELECT id FROM `' . DocumentTypesMapper::TABLE . '` WHERE documentTypeName LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([DocumentTypesMapper::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . DocumentTypesMapper::TABLE . '` WHERE id = ?')->execute([(int) $id]);
            }
            //Lo que anotó la prueba: lo de sus usuarios y claves, la política guardada y los fallos de su IP por esta entrada.
            $database->prepare('DELETE FROM `' . LogsMapper::TABLE . "` WHERE id > ? AND (createdBy IN ({$marcas}) OR textMessageVariables LIKE ? OR referenceSource = ? OR textMessage IN (?, ?))")->execute(array_merge([$maxLog], $usuarios, ["%{$familia}%", $tablaClaves, McpApiKeysPolicy::LOG_SAVED, LogsMapper::messages()[McpApiKeysPolicy::LOG_SAVED] ?? McpApiKeysPolicy::LOG_SAVED]));
            $database->prepare("DELETE FROM `{$tablaIntentos}` WHERE id > ? AND (extraData LIKE ? OR userID IN ({$marcas}))")->execute(array_merge([$maxIntento, $patronVia], $usuarios));
            foreach ($usuarios as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            }
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute([$patron]);
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        foreach (array_merge($carpetasSubidas, ["{$temporal}/sesiones", $temporal]) as $carpeta) {
            foreach ((array) glob("{$carpeta}/{,.}*", \GLOB_BRACE) as $resto) {
                if (is_string($resto) && is_file($resto)) {
                    //RETORNO-IGNORADO: lo comprueba z2.
                    @unlink($resto);
                }
            }
            if (is_dir($carpeta)) {
                //RETORNO-IGNORADO: lo comprueba z2.
                @rmdir($carpeta);
            }
        }
        $restos = [];
        $contar = function (string $nombre, string $sql, array $valores = []) use ($database, &$restos): void {
            $consulta = $database->prepare($sql);
            $consulta->execute($valores);
            $n = (int) $consulta->fetchColumn();
            if ($n > 0) {
                $restos[] = "{$nombre}: {$n}";
            }
        };
        $marcasClaves = $clavesIds !== [] ? implode(', ', array_fill(0, count($clavesIds), '?')) : 'NULL';
        $contar('usuarios', 'SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?', [$patron]);
        $contar('claves', "SELECT COUNT(*) FROM `{$tablaClaves}` WHERE label LIKE ?", [$patron]);
        $contar('tickets', "SELECT COUNT(*) FROM `{$tablaTickets}` WHERE apiKey IN ({$marcasClaves})", $clavesIds);
        $contar('uso', "SELECT COUNT(*) FROM `{$tablaUso}` WHERE keyId IN ({$marcasClaves})", $clavesIds);
        $contar('documentos', 'SELECT COUNT(*) FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ?', [$patron]);
        $contar('tipos', 'SELECT COUNT(*) FROM `' . DocumentTypesMapper::TABLE . '` WHERE documentTypeName LIKE ?', [$patron]);
        $contar('eventos', 'SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND textMessageVariables LIKE ?', [$maxLog, "%{$familia}%"]);
        $contar('intentos', "SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE id > ? AND extraData LIKE ?", [$maxIntento, $patronVia]);
        $check($restos === [], 'z1 no queda ninguna fila de la prueba (usuarios, claves, tickets, uso, documentos, tipos, eventos, intentos)', implode(', ', $restos));
        $quedanCarpetas = array_filter(array_merge($carpetasSubidas, [$temporal]), 'is_dir');
        $check($quedanCarpetas === [] && $filasPolitica() === $filasPoliticaAntes && get_config(McpApiKeysPolicy::CONFIG_NAME) === $politicaAntes, 'z2 no quedan los archivos subidos ni el temporal, y la fila de la política es la de antes', implode(', ', $quedanCarpetas));
        $sigue = $puerto > 0 ? @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.5) : false;
        $check($sigue === false, "z3 nada queda escuchando en 127.0.0.1:{$puerto}");
    }

    return $balance();

})->setDescription('ADR 0102 §1-§3, de punta a punta con un servidor php -S propio: tools/call de una puerta con archivos emite un ticket (awaiting_files) y no crea nada; mcp/upload/info no gasta ni cuenta; POST mcp/upload rechaza sin ticket, con uno falso, con sesión del panel, con un campo no declarado, con un tipo inválido y por encima del tope de la política SIN gastar el ticket; con los archivos buenos crea el documento con ellos y su id; el segundo uso, el ticket caducado, la clave revocada o caducada y la herramienta retirada se rechazan; el 11.º ticket vivo de una clave no se emite, tampoco con emisiones simultáneas (procesos a la vez), que acaban en ticket o en el rechazo del tope y nunca en error; la página sale con CSP, no-store, no-referrer y noindex; save() conserva los topes que no recibe.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
