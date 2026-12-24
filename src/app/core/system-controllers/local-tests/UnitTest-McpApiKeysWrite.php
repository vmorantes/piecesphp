<?php

//Claves de API del MCP en E2 (ADR 0097, DE10-DE17): emisión, política, escritura externa y revocación con las sesiones.
//Crea zz-agente-jsh-w-* (usuarios, claves, publicaciones, sesiones, recuperación) y lo borra todo.
//@areas nucleo
//@areas src/app/classes/PiecesPHP/Mcp/
//@areas src/app/classes/Publications/
//@requires-module PiecesPHP\Mcp\McpRoutes
//@requires-module Publications\PublicationsRoutes
//@requires-config type:2

use EventsLog\LogsRoutes;
use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Database\Database;
use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Mcp\ExternalServer;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Mcp\McpRouteDispatcher;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Mcp\Controllers\McpExternalController;
use PiecesPHP\Mcp\Mappers\McpApiKeyUsageMapper;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpApiKeysPolicy;
use PiecesPHP\Mcp\McpExternalAccess;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\RecoveryPasswordModel;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsMcp;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/mcp-api-keys-write', function ($args) {

    echoTerminal("\e[33m[TEST:McpApiKeysWrite] Claves de API del MCP: reglas de emisión, política, escritura externa y revocación con las sesiones\e[39m");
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
    if (!$check($base !== '' && $database instanceof \PDO && McpApiKeys::tableExists() && McpToolRegistry::get(PublicationsMcp::TOOL_EDIT) !== null, 'c0 hay base HTTP, conexión, la tabla de claves y las puertas de Publicaciones', $base)) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $ruta = function (string $nombre, array $parametros = []) use ($prefijoBase): string {
        $url = (string) get_route($nombre, $parametros, true);
        $path = '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/');
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $cabeceraToken = SessionToken::headerName();
    $pedir = function (string $metodo, string $path, ?string $jwt = null, array $datos = []) use ($base, $cabeceraToken): array {
        $cabeceras = ['X-Requested-With: XMLHttpRequest'];
        if ($jwt !== null) {
            $cabeceras[] = "{$cabeceraToken}: {$jwt}";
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
        if ($metodo === 'POST') {
            \Terminal\TestRun::curlSetopt($handle, CURLOPT_POST, true);
            \Terminal\TestRun::curlSetopt($handle, CURLOPT_POSTFIELDS, http_build_query($datos));
        }
        $body = curl_exec($handle);
        $body = is_string($body) ? $body : '';
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => mb_substr($body, 0, 300), 'json' => json_decode($body, true)];
    };

    $familia = 'zz-agente-jsh-w-';
    $sello = bin2hex(random_bytes(3));
    $prefijo = "{$familia}{$sello}";
    $tablaClaves = McpApiKeys::TABLE;
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $maxIntento = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LoginAttemptsModel::TABLE . '`')->fetchColumn();
    $usuarios = [];
    $publicaciones = [];
    $carpetas = [];
    $secretos = [];
    $usuarioAntes = [get_config('current_user'), get_config(ExternalServer::STORED_USER_CONFIG)];
    $politicaAntes = get_config(McpApiKeysPolicy::CONFIG_NAME);
    $mantenimientoAntes = [get_config(MaintenanceMode::ENABLED_CONFIG), get_config(MaintenanceMode::ALLOWED_ROLES_CONFIG)];
    $memoEstado = new \ReflectionProperty(McpApiKeys::class, 'tableStateMemo');
    $memoAntes = $memoEstado->getValue();
    $avisosPolitica = new \ReflectionProperty(McpApiKeysPolicy::class, 'invalidLogged');
    $proceso = false;
    $puerto = 0;
    $temporal = sys_get_temp_dir() . "/{$prefijo}-e2e";

    $crearUsuario = function (string $sufijo, int $tipo, int $estado = UsersModel::STATUS_USER_ACTIVE, ?string $clave = null) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Aleatoria y solo en memoria, salvo la de quien cambia la suya desde su perfil.
        $u->password = password_hash($clave ?? bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Prueba';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = $estado;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios[] = (int) $u->id;
        return (int) $u->id;
    };
    $sinSesion = function (): void {
        set_config('current_user', null);
        set_config(ExternalServer::STORED_USER_CONFIG, null);
    };
    $emitir = function (int $duenio, string $sufijo, array $herramientas, ?\DateTimeInterface $caduca = null) use ($prefijo, &$secretos, $sinSesion): array {
        $sinSesion();
        $emitida = McpApiKeys::issue($duenio, "{$prefijo}-{$sufijo}", $herramientas, $caduca ?? new \DateTimeImmutable('+1 day'));
        $secretos[] = $emitida['key'];
        return $emitida;
    };
    $soloAsistente = 'zz_jtv_w_solo_asistente';
    $rechazo = function (callable $emision): ?string {
        try {
            $emision();
            return null;
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
    };
    $filaClave = function (int $id) use ($database, $tablaClaves): array {
        $consulta = $database->prepare("SELECT id, owner, createdBy, expiresAt, revokedAt, revokedBy FROM `{$tablaClaves}` WHERE id = ?");
        $consulta->execute([$id]);
        $fila = $consulta->fetch(\PDO::FETCH_ASSOC);
        return is_array($fila) ? $fila : [];
    };
    $contarClaves = fn(): int => (int) $database->query("SELECT COUNT(*) FROM `{$tablaClaves}`")->fetchColumn();
    $lang = Config::get_default_lang();
    $categoria = (int) ($database->query('SELECT id FROM `' . PublicationCategoryMapper::TABLE . '` ORDER BY id LIMIT 1')->fetchColumn() ?: PublicationCategoryMapper::UNCATEGORIZED_ID);
    $directorioPublicaciones = append_to_path_system((string) get_config('upload_dir'), PublicationsController::UPLOAD_DIR);
    $sembrar = function (string $sufijo, int $autor) use ($database, $categoria, $prefijo, $lang, $directorioPublicaciones, &$publicaciones, &$carpetas): int {
        $carpeta = "{$prefijo}-pub-{$sufijo}";
        $hoy = date('Y-m-d H:i:s');
        $database->prepare('INSERT INTO `' . PublicationMapper::TABLE . '` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, createdBy, status, featured, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?)')
            ->execute([$carpeta, '<p>zz contenido</p>', 'zz-seo', $autor, $categoria, "statics/uploads/publications/{$carpeta}/m.jpg", "statics/uploads/publications/{$carpeta}/t.jpg", '', $carpeta, $hoy, $hoy, $autor, PublicationMapper::DRAFT, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $id = (int) $database->lastInsertId();
        $database->prepare('UPDATE `' . PublicationMapper::TABLE . '` SET preferSlug = ? WHERE id = ?')->execute([PublicationMapper::getEncryptIDForSlug($id), $id]);
        $publicaciones[$sufijo] = $id;
        $directorio = append_to_path_system($directorioPublicaciones, $carpeta);
        $carpetas[] = $directorio;
        //RETORNO-IGNORADO: si no se crea, el caso del archivo lo delata.
        @mkdir($directorio, 0755, true);
        //RETORNO-IGNORADO: el archivo de la publicación sembrada; si no se escribe, X6 lo delata.
        @file_put_contents("{$directorio}/m.jpg", 'zz');
        return $id;
    };
    $fila = function (int $id) use ($database): array {
        $f = $database->query('SELECT id, title, status, author, modifiedBy FROM `' . PublicationMapper::TABLE . '` WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        return is_array($f) ? $f : [];
    };
    $externo = function (array $emitida, string $metodo, array $params = []) use ($sinSesion): ?array {
        $sinSesion();
        $clave = McpApiKeys::verify($emitida['key']);
        $duenio = $clave !== null ? McpExternalAccess::ownerRow($clave['owner']) : null;
        if ($clave === null || $duenio === null) {
            return ['zz' => 'clave o dueño rechazados'];
        }
        return ExternalServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $metodo, 'params' => $params], new UserDataPackage((int) $duenio->id), $duenio, $clave['tools'], $clave['id']);
    };
    $llamar = fn(array $emitida, string $herramienta, array $argumentos): ?array => $externo($emitida, 'tools/call', ['name' => $herramienta, 'arguments' => $argumentos]);
    $nombres = fn(?array $r): array => array_column((array) ($r['result']['tools'] ?? []), 'name');
    $datos = fn(?array $r): mixed => json_decode((string) ($r['result']['content'][0]['text'] ?? ''), true);
    $desconocida = fn(?array $r, string $herramienta): bool => json_encode($r) === json_encode(McpProtocol::unknownTool(1, $herramienta));
    //Apagado el registro de acciones, registros() da -1: lo que cuenta sus filas no se exige y el resto se mide (H381).
    $deRegistro = fn(bool $condicion): bool => !LogsRoutes::enabled() || $condicion;
    if (!LogsRoutes::enabled()) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m las filas del registro en W5, W7, R1 y X3: el registro de acciones está apagado; se mide el resto de cada caso.");
    }
    $registros = function (string $tipo, string $aguja) use ($database, $maxLog): int {
        if (!LogsRoutes::enabled()) {
            return -1;
        }
        $consulta = $database->prepare('SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND textMessage LIKE ? AND textMessageVariables LIKE ?');
        $consulta->execute([$maxLog, '%' . $tipo . '%', '%' . $aguja . '%']);
        return (int) $consulta->fetchColumn();
    };
    $textoTipo = function (string $codigo): string {
        $mensajes = LogsMapper::messages();
        return is_string($mensajes[$codigo] ?? null) ? mb_substr($mensajes[$codigo], 0, 30) : "?{$codigo}";
    };

    try {
        McpRouteDispatcher::registerLogMessages();
        McpApiKeys::registerLogMessages();
        //Lo de fábrica, y que además cree el administrador general (de fábrica solo root, P530): casi todos los casos usan claves
        //suyas. La política de la base de esta instalación no cuenta aquí.
        $conAdmin = function (): void {
            set_config(McpApiKeysPolicy::CONFIG_NAME, null);
            $concedibles = [];
            foreach (UserTypes::codes() as $codigo) {
                $concedibles[(string) $codigo] = McpApiKeysPolicy::effectiveFor($codigo)['tools'];
            }
            set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], 'grantable' => $concedibles]);
        };
        $conAdmin();
        $ids = [
            'root' => $crearUsuario('root', UsersModel::TYPE_USER_ROOT),
            'admin' => $crearUsuario('admin', UsersModel::TYPE_USER_ADMIN_GRAL),
            'autor' => $crearUsuario('autor', UsersModel::TYPE_USER_COMUNICACIONES),
            'general' => $crearUsuario('general', UsersModel::TYPE_USER_GENERAL),
            'rootInactivo' => $crearUsuario('root-inactivo', UsersModel::TYPE_USER_ROOT, UsersModel::STATUS_USER_INACTIVE),
        ];

        //─── [E] issue() ────────────────────────────────────────────────────────────────────────────
        echoTerminal('[E] issue(): las reglas al emitir (DE11, DE12)');
        $antes = $contarClaves();
        //Ninguna herramienta de fábrica escribe solo para el asistente (ADR 0102): una de la prueba, a la misma acción del alta.
        McpToolRegistry::register(\PiecesPHP\Core\Mcp\McpTool::forRoute($soloAsistente, 'Zz', 'Zz de prueba', ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title'], 'additionalProperties' => false], PublicationsMcp::ACTION_ROUTE_ADD, \PiecesPHP\Core\Mcp\McpTool::EFFECT_WRITE, [\PiecesPHP\Core\Mcp\McpTool::AUDIENCE_ASSISTANT]));
        $buscar = [PublicationsMcp::TOOL_SEARCH];
        $motivos = [
            'sin caducidad' => [$rechazo(function () use ($sinSesion, $ids, $prefijo, $buscar) {
                $sinSesion();
                McpApiKeys::issue($ids['root'], "{$prefijo}-e", $buscar, null);
            }), __(McpLang::LANG_GROUP, 'La clave necesita una fecha de caducidad.')],
            'caducidad pasada' => [$rechazo(fn() => $emitir($ids['root'], 'e', $buscar, new \DateTimeImmutable('-1 minute'))), __(McpLang::LANG_GROUP, 'La fecha de caducidad de la clave ya pasó.')],
            'creador fuera de la política (comunicaciones)' => [$rechazo(fn() => $emitir($ids['autor'], 'e', $buscar)), __(McpLang::LANG_GROUP, 'La política de claves no deja crear claves de API a tu tipo de usuario.')],
            'dueño inservible (root inactivo)' => [$rechazo(fn() => $emitir($ids['rootInactivo'], 'e', $buscar)), __(McpLang::LANG_GROUP, 'El dueño de la clave está inactivo o eliminado.')],
            'una que escribe sin ser externa (zz_jtv_w_solo_asistente)' => [$rechazo(fn() => $emitir($ids['admin'], 'e', [$soloAsistente])), strReplaceTemplate(__(McpLang::LANG_GROUP, 'La herramienta «%tool%» no existe o no es para programas externos.'), ['%tool%' => $soloAsistente])],
        ];
        McpToolRegistry::remove($soloAsistente);
        //Con una sesión abierta (con su fila), la de otro: el dueño es quien la crea.
        $hashSesion = new \ReflectionProperty(UserSessions::class, 'currentHash');
        $hashAntes = $hashSesion->getValue();
        $motivos['para otro usuario (sesión de admin, dueño root)'] = [$rechazo(function () use ($ids, $prefijo, $buscar, $hashSesion, $hashAntes) {
            set_config('current_user', (object) ['id' => $ids['admin']]);
            set_config(ExternalServer::STORED_USER_CONFIG, null);
            $hashSesion->setValue(null, UserSessions::hash(UserSessions::open($ids['admin'])));
            try {
                McpApiKeys::issue($ids['root'], "{$prefijo}-e", $buscar, new \DateTimeImmutable('+1 day'));
            } finally {
                $hashSesion->setValue(null, $hashAntes);
            }
        }), __(McpLang::LANG_GROUP, 'Cada persona crea sus propias claves: no se puede crear una para otro usuario ni suplantando.')];
        //El general puede crear con esta política, pero su tipo no tiene la ruta del listado.
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL, UsersModel::TYPE_USER_GENERAL]]);
        $motivos['herramienta sin permiso del dueño (general)'] = [$rechazo(fn() => $emitir($ids['general'], 'e', $buscar)), strReplaceTemplate(__(McpLang::LANG_GROUP, 'El dueño de la clave no tiene permiso para la herramienta «%tool%».'), ['%tool%' => PublicationsMcp::TOOL_SEARCH])];
        //El administrador solo puede llevar publications_search (y la política guardada dice quién crea: sin eso, nadie).
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], 'grantable' => [(string) UsersModel::TYPE_USER_ADMIN_GRAL => [PublicationsMcp::TOOL_SEARCH]]]);
        $motivos['herramienta no permitida a su tipo por la política'] = [$rechazo(fn() => $emitir($ids['admin'], 'e', [PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_EDIT])), strReplaceTemplate(__(McpLang::LANG_GROUP, 'La política de claves no permite la herramienta «%tool%» a tu tipo de usuario.'), ['%tool%' => PublicationsMcp::TOOL_EDIT])];
        $soloBuscar = $rechazo(fn() => $emitir($ids['admin'], 'e-solo-buscar', $buscar));
        $conAdmin();
        foreach ($motivos as $caso => [$obtenido, $esperado]) {
            $check($obtenido === $esperado, "E DISCRIMINANTE: issue() rechaza {$caso}, con su mensaje", 'obtenido: ' . var_export($obtenido, true) . " · esperado: {$esperado}");
        }
        $check($soloBuscar === null, 'E.1 CANARIO: con esa política, el administrador sí emite una clave con publications_search', (string) $soloBuscar);
        $borradorExterno = $emitir($ids['admin'], 'e-borrador', [PublicationsMcp::TOOL_CREATE_DRAFT]);
        $check((McpApiKeys::verify($borradorExterno['key'])['tools'] ?? null) === [PublicationsMcp::TOOL_CREATE_DRAFT], 'E.5 (ADR 0102) publications_create_draft ya es de la entrada externa: el administrador emite una clave con ella');
        $check($contarClaves() === $antes + 2, 'E.2 los rechazos no dejan fila (solo las del canario y de E.5)', ($contarClaves() - $antes) . ' filas nuevas');
        $cincuenta = new \DateTimeImmutable('+50 years');
        $kLarga = $emitir($ids['root'], 'cincuenta-anios', $buscar, $cincuenta);
        $filaLarga = $filaClave($kLarga['id']);
        $check(($filaLarga['expiresAt'] ?? null) === $cincuenta->format('Y-m-d H:i:s') && (int) ($filaLarga['createdBy'] ?? 0) === $ids['root'] && (int) ($filaLarga['owner'] ?? 0) === $ids['root'], 'E.3 sin techo: una caducidad a 50 años vale, y createdBy es el dueño', (string) json_encode($filaLarga));
        $kTodo = $emitir($ids['admin'], 'todo', [PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_EDIT, PublicationsMcp::TOOL_DELETE]);
        $check((McpApiKeys::verify($kTodo['key'])['tools'] ?? null) === [PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_EDIT, PublicationsMcp::TOOL_DELETE], 'E.4 el administrador emite una clave con publications_edit y publications_delete (las de escritura externas)');

        //─── [S] La sesión al emitir ───────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[S] issue() mira la sesión antes de guardar y después; sin sesión, solo en la terminal; nunca en una transacción (DE19, DE24, DE26-DE28)');
        $conSesion = function (int $id, ?string $hash) use ($hashSesion): void {
            set_config('current_user', (object) ['id' => $id]);
            set_config(ExternalServer::STORED_USER_CONFIG, null);
            $hashSesion->setValue(null, $hash);
        };
        $emitirConSesion = function (string $sufijo) use ($ids, $prefijo, $buscar, &$secretos, $rechazo): ?string {
            return $rechazo(function () use ($ids, $prefijo, $buscar, $sufijo, &$secretos): void {
                $secretos[] = McpApiKeys::issue($ids['admin'], "{$prefijo}-{$sufijo}", $buscar, new \DateTimeImmutable('+1 day'))['key'];
            });
        };
        $filasDeEtiqueta = function (string $sufijo) use ($database, $tablaClaves, $prefijo): array {
            $consulta = $database->prepare("SELECT id, revokedAt, revokedBy FROM `{$tablaClaves}` WHERE label = ?");
            $consulta->execute(["{$prefijo}-{$sufijo}"]);
            return $consulta->fetchAll(\PDO::FETCH_ASSOC);
        };
        $enganche = ['corrio' => 0];
        //Una política que solo cuenta cuántas veces se lee: canCreate() y validTools() la leen después de la comprobación
        //previa y antes del INSERT, así que si no se lee, no se llegó a escribir.
        $contador = new class () implements \JsonSerializable {
            public int $lecturas = 0;
            public function jsonSerialize(): mixed
            {
                $this->lecturas++;
                return ['creators' => [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], 'grantable' => [(string) UsersModel::TYPE_USER_ADMIN_GRAL => [PublicationsMcp::TOOL_SEARCH]]];
            }
        };
        $lecturasAntes = -1;
        $idAntesDe2b = 0;
        $idTrasDe2b = 0;
        $lecturasAjena = -1;
        $sTransaccion = 'sin medir';
        try {
            $conSesion($ids['admin'], UserSessions::hash(UserSessions::open($ids['admin'])));
            $filaSesion = UserSessions::current();
            $sViva = $emitirConSesion('s-viva');
            //Antes de guardar: la sesión ya cerrada no escribe nada.
            $conSesion($ids['admin'], UserSessions::hash(UserSessions::open($ids['admin'])));
            $filaAntes = UserSessions::current();
            UserSessions::close((int) ($filaAntes['id'] ?? 0), $ids['admin'], UserSessions::REASON_CLOSED_BY_USER);
            set_config(McpApiKeysPolicy::CONFIG_NAME, $contador);
            try {
                $sAntes = $emitirConSesion('s-antes');
            } finally {
                $conAdmin();
            }
            $lecturasAntes = $contador->lecturas;
            //La política, serializada en canCreate() entre las dos comprobaciones, cierra la sesión: un cierre en medio.
            //Sin el INSERT borrado, los id de las claves de antes y de después serían seguidos.
            $sinSesion();
            $idAntesDe2b = $emitir($ids['admin'], 's-antes-de-2b', $buscar)['id'];
            $conSesion($ids['admin'], UserSessions::hash(UserSessions::open($ids['admin'])));
            $filaDespues = UserSessions::current();
            set_config(McpApiKeysPolicy::CONFIG_NAME, new class ((int) ($filaDespues['id'] ?? 0), $ids['admin'], $enganche) implements \JsonSerializable {
                /** @param array{corrio:int} $enganche */
                public function __construct(private int $sesion, private int $usuario, private array &$enganche)
                {
                }
                public function jsonSerialize(): mixed
                {
                    $this->enganche['corrio']++;
                    UserSessions::close($this->sesion, $this->usuario, UserSessions::REASON_CLOSED_BY_USER);
                    return ['creators' => [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], 'grantable' => [(string) UsersModel::TYPE_USER_ADMIN_GRAL => [PublicationsMcp::TOOL_SEARCH]]];
                }
            });
            try {
                $sDespues = $emitirConSesion('s-despues');
            } finally {
                $conAdmin();
            }
            $idTrasDe2b = $emitir($ids['admin'], 's-tras-de-2b', $buscar)['id'];
            //La fila de sesión de otro usuario no vale para el dueño.
            $conSesion($ids['admin'], UserSessions::hash(UserSessions::open($ids['root'])));
            $contador->lecturas = 0;
            set_config(McpApiKeysPolicy::CONFIG_NAME, $contador);
            try {
                $sAjena = $emitirConSesion('s-ajena');
            } finally {
                $conAdmin();
            }
            $lecturasAjena = $contador->lecturas;
            //En la terminal, un usuario sin fila de sesión (el del terminalToken) cuenta como sin sesión.
            $conSesion($ids['admin'], null);
            $sTerminal = $emitirConSesion('s-terminal');
            $sinSesion();
            //Dentro de una transacción, nunca.
            $database->beginTransaction();
            try {
                McpApiKeys::issue($ids['admin'], "{$prefijo}-s-transaccion", $buscar, new \DateTimeImmutable('+1 day'));
                $sTransaccion = 'emitió';
            } catch (\LogicException $e) {
                $sTransaccion = get_class($e);
            } finally {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
            }
        } finally {
            $hashSesion->setValue(null, $hashAntes);
            $sinSesion();
        }
        $msgCerrada = __(McpLang::LANG_GROUP, 'Tu sesión se cerró mientras se creaba la clave: no se ha creado.');
        $vivaS = $filasDeEtiqueta('s-viva');
        $check(is_array($filaSesion) && $sViva === null && count($vivaS) === 1 && $vivaS[0]['revokedAt'] === null, 'S1 CANARIO: con su sesión abierta (fila viva), el administrador emite su clave', (string) json_encode([$sViva, $vivaS]));
        $check($sAntes === $msgCerrada && $lecturasAntes === 0 && $filasDeEtiqueta('s-antes') === [], 'S2 DISCRIMINANTE: con su sesión ya cerrada, issue() rechaza con su mensaje ANTES de guardar (ni llega a la política, que va justo antes del INSERT): no queda fila', (string) json_encode([$sAntes, $lecturasAntes, $filasDeEtiqueta('s-antes')]));
        $check($enganche['corrio'] > 0 && $sDespues === $msgCerrada && $idTrasDe2b >= $idAntesDe2b + 2 && $filasDeEtiqueta('s-despues') === [] && $registros($textoTipo(McpApiKeys::LOG_ISSUED), "{$prefijo}-s-despues") <= 0, 'S2b DISCRIMINANTE: si la sesión se cierra mientras se crea (tras la primera comprobación), issue() rechaza tras guardar (el INSERT dejó su hueco de id) y la fila se BORRA: no queda ni revocada, y no se anota la emisión', (string) json_encode([$enganche, $sDespues, $idAntesDe2b, $idTrasDe2b, $filasDeEtiqueta('s-despues')]));
        $check($sAjena === $msgCerrada && $lecturasAjena === 0 && $filasDeEtiqueta('s-ajena') === [], 'S3 DISCRIMINANTE: con la fila de sesión de otro usuario, se rechaza antes de guardar', (string) json_encode([$sAjena, $lecturasAjena]));
        $check($sTerminal === null && count($filasDeEtiqueta('s-terminal')) === 1, 'S3b en la terminal, un usuario sin fila de sesión (terminalToken) cuenta como sin sesión: emite', var_export($sTerminal, true));
        $check($sTransaccion === \LogicException::class && $filasDeEtiqueta('s-transaccion') === [], 'S5 DISCRIMINANTE: dentro de una transacción, issue() lanza LogicException y no escribe', $sTransaccion);
        $necesitaSesion = new \ReflectionMethod(McpApiKeys::class, 'needsSession');
        $usuarioS = (object) ['id' => $ids['admin']];
        $porSapi = [$necesitaSesion->invoke(null, null, null, 'cli'), $necesitaSesion->invoke(null, $usuarioS, null, 'cli'), $necesitaSesion->invoke(null, null, null, 'apache2handler'), $necesitaSesion->invoke(null, null, null, 'fpm-fcgi'), $necesitaSesion->invoke(null, $usuarioS, null, 'fpm-fcgi'), $necesitaSesion->invoke(null, $usuarioS, 'zz-hash', 'apache2handler')];
        $fuenteClaves = (string) file_get_contents((string) (new \ReflectionClass(McpApiKeys::class))->getFileName());
        $check($porSapi === [false, false, true, true, true, false] && str_contains($fuenteClaves, 'self::needsSession($session, $sessionHash, \\PHP_SAPI)'), 'S4 DISCRIMINANTE: en la terminal nunca pide sesión; fuera de ella (apache2handler, fpm-fcgi) la pide sin usuario o sin fila de sesión; issue() lo mira con PHP_SAPI', (string) json_encode($porSapi));

        //─── [P] La política ────────────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[P] La política falla cerrada: solo sin nada guardado rige lo de fábrica (DE13, DE20)');
        //ADR 0102 §3: los dos topes de las subidas van en toda política; sin guardarlos, los de omisión (el MB, recortado a PHP).
        $limitesFabrica = ['maxUploadMegabytes' => min(McpApiKeysPolicy::DEFAULT_MAX_UPLOAD_MEGABYTES, McpApiKeysPolicy::phpUploadCeilingMegabytes()), 'ticketTtlMinutes' => McpApiKeysPolicy::DEFAULT_TICKET_TTL_MINUTES];
        $deFabrica = ['factory' => true, 'creators' => McpApiKeysPolicy::DEFAULT_CREATORS, 'grantable' => []] + $limitesFabrica;
        $cerrada = ['factory' => false, 'creators' => [], 'grantable' => []] + $limitesFabrica;
        set_config(McpApiKeysPolicy::CONFIG_NAME, null);
        $check(McpApiKeysPolicy::current() === $deFabrica && McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ROOT) && !McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ADMIN_GRAL) && !McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_COMUNICACIONES) && McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ADMIN_GRAL, PublicationsMcp::TOOL_EDIT), 'P0 sin nada guardado: lo de fábrica (crea solo root, y cada tipo lleva lo que sus permisos le den)', (string) json_encode(McpApiKeysPolicy::current()));
        $avisosPolitica->setValue(null, []);
        $vacias = [];
        foreach (['objeto vacío' => new \stdClass(), 'lista vacía' => [], 'texto «{}»' => '{}'] as $caso => $valor) {
            set_config(McpApiKeysPolicy::CONFIG_NAME, $valor);
            $vacias[$caso] = McpApiKeysPolicy::current() === $cerrada && !McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ROOT) && !McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ROOT, PublicationsMcp::TOOL_SEARCH);
        }
        $vaciasAnotadas = $avisosPolitica->getValue();
        $ausencias = [];
        foreach (['null' => null, 'false' => false, 'texto vacío' => ''] as $caso => $valor) {
            set_config(McpApiKeysPolicy::CONFIG_NAME, $valor);
            $ausencias[$caso] = McpApiKeysPolicy::current() === $deFabrica;
        }
        $check(!in_array(false, $vacias, true) && $vaciasAnotadas === [], 'P0b DISCRIMINANTE: una política guardada vacía (objeto, lista o texto «{}») manda tal cual: nadie crea y nada se concede, sin anotarse como inválida (DE25)', (string) json_encode([$vacias, $vaciasAnotadas]));
        $check(!in_array(false, $ausencias, true), 'P0c solo la ausencia (null, false o el texto vacío) es lo de fábrica', (string) json_encode($ausencias));
        set_config(McpApiKeysPolicy::CONFIG_NAME, 'zz-no-es-json');
        $basura = [McpApiKeysPolicy::current(), McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ROOT), McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ROOT, PublicationsMcp::TOOL_SEARCH)];
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => ['zz'], 'grantable' => [(string) UsersModel::TYPE_USER_COMUNICACIONES => [PublicationsMcp::TOOL_GET]]]);
        $creadoresMalos = McpApiKeysPolicy::current();
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => ['999999' => [PublicationsMcp::TOOL_GET], (string) UsersModel::TYPE_USER_ADMIN_GRAL => 'no-es-lista', (string) UsersModel::TYPE_USER_COMUNICACIONES => [PublicationsMcp::TOOL_GET]]]);
        $parcial = McpApiKeysPolicy::current();
        $permiteParcial = [McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ADMIN_GRAL, PublicationsMcp::TOOL_EDIT), McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_COMUNICACIONES, PublicationsMcp::TOOL_EDIT), McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_COMUNICACIONES, PublicationsMcp::TOOL_GET)];
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => [UsersModel::TYPE_USER_ROOT]]);
        $sinGrantable = [McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ROOT), McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ROOT, PublicationsMcp::TOOL_SEARCH)];
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => [(string) UsersModel::TYPE_USER_ROOT => [], (string) UsersModel::TYPE_USER_ADMIN_GRAL => [PublicationsMcp::TOOL_SEARCH]]]);
        $listaVacia = [McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ROOT, PublicationsMcp::TOOL_SEARCH), McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_GENERAL, PublicationsMcp::TOOL_SEARCH), McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ADMIN_GRAL, PublicationsMcp::TOOL_SEARCH)];
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => 'zz-no-es-objeto']);
        $grantableMalo = [McpApiKeysPolicy::current(), McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ROOT, PublicationsMcp::TOOL_SEARCH)];
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['grantable' => [(string) UsersModel::TYPE_USER_ROOT => [PublicationsMcp::TOOL_SEARCH]]]);
        $sinCreadores = McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ROOT);
        //Como la decodifica SettingsModel: un número que desborda queda en INF y json_encode() ya no puede escribirlo.
        $avisosAntesDesborda = $avisosPolitica->getValue();
        $avisosPolitica->setValue(null, []);
        set_config(McpApiKeysPolicy::CONFIG_NAME, json_decode('{"creators":[],"grantable":{},"n":1e400}'));
        $desborda = [McpApiKeysPolicy::current(), McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ROOT), McpApiKeysPolicy::allowsTool(UsersModel::TYPE_USER_ROOT, PublicationsMcp::TOOL_SEARCH)];
        $anotadoDesborda = array_keys($avisosPolitica->getValue());
        $avisosPolitica->setValue(null, $avisosAntesDesborda + $avisosPolitica->getValue());
        set_config(McpApiKeysPolicy::CONFIG_NAME, (object) ['creators' => []]);
        $nadie = McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ROOT);
        $conAdmin();
        $anotados = array_keys($avisosPolitica->getValue());
        sort($anotados);
        $check($basura === [$cerrada, false, false], 'P1 DISCRIMINANTE: un texto que no es JSON → nadie crea y nada se concede', (string) json_encode($basura));
        $check($creadoresMalos === ['factory' => false, 'creators' => [], 'grantable' => [UsersModel::TYPE_USER_COMUNICACIONES => [PublicationsMcp::TOOL_GET]]] + $limitesFabrica, 'P2 DISCRIMINANTE: «creators» con algo que no es un tipo → nadie crea; «grantable», que vale, se queda', (string) json_encode($creadoresMalos));
        $check($parcial === ['factory' => false, 'creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => [UsersModel::TYPE_USER_COMUNICACIONES => [PublicationsMcp::TOOL_GET]]] + $limitesFabrica && $permiteParcial === [false, false, true], 'P3 DISCRIMINANTE: en «grantable», un tipo que no existe y una lista que no es lista se descartan y ese tipo no lleva NADA; la entrada buena manda', (string) json_encode([$parcial, $permiteParcial]));
        $check($sinGrantable === [true, false], 'P3b DISCRIMINANTE: una política guardada sin «grantable» → nada se concede (root crea y no puede llevar publications_search)', (string) json_encode($sinGrantable));
        $check($listaVacia === [false, false, true], 'P3c DISCRIMINANTE: un tipo con la lista vacía, o ausente de «grantable», no lleva ninguna herramienta; el que la tiene, sí', (string) json_encode($listaVacia));
        $check($grantableMalo === [['factory' => false, 'creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => []] + $limitesFabrica, false], 'P3d DISCRIMINANTE: «grantable» inválido entero → nada se concede', (string) json_encode($grantableMalo));
        $check($sinCreadores === false, 'P3e DISCRIMINANTE: una política guardada sin «creators» → nadie crea', var_export($sinCreadores, true));
        $check($desborda === [$cerrada, false, false] && $anotadoDesborda === [''], 'P3f DISCRIMINANTE: una política guardada que no se puede leer (un número que desborda a INF) no concede nada y se anota', (string) json_encode([$desborda, $anotadoDesborda], \JSON_PARTIAL_OUTPUT_ON_ERROR));
        $check($nadie === false, 'P4 «creators» vacía (guardada como objeto): nadie crea claves', var_export($nadie, true));
        $check($anotados === ['', 'creators', 'grantable', 'grantable.' . UsersModel::TYPE_USER_ADMIN_GRAL, 'grantable.999999'], 'P5 cada parte inválida se anota en el registro de errores una vez', (string) json_encode($anotados));

        //─── [P6] Los topes de las subidas (ADR 0102 §3) ────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[P6] maxUploadMegabytes y ticketTtlMinutes: sus límites y el techo de PHP');
        $techo = McpApiKeysPolicy::phpUploadCeilingMegabytes();
        //El techo, medido aparte: lo menor de upload_max_filesize y post_max_size, en MB de 1000 × 1000 bytes.
        $aBytes = function (string $valor): int {
            $valor = trim($valor);
            $unidad = mb_strtolower(substr($valor, -1));
            $numero = (float) $valor;
            return (int) min(\PHP_INT_MAX, $numero * match ($unidad) { 'k' => 1024, 'm' => 1024 * 1024, 'g' => 1024 * 1024 * 1024, default => 1 });
        };
        $topesPhp = array_filter([$aBytes((string) ini_get('upload_max_filesize')), $aBytes((string) ini_get('post_max_size'))], fn (int $b): bool => $b > 0);
        $techoMedido = max(1, intdiv($topesPhp !== [] ? min($topesPhp) : \PHP_INT_MAX, 1000 * 1000));
        $check($techo === $techoMedido, "P6a el techo de PHP de este proceso es {$techo} MB, lo menor de upload_max_filesize y post_max_size", (string) json_encode([ini_get('upload_max_filesize'), ini_get('post_max_size'), $techoMedido]));
        $base = ['creators' => [UsersModel::TYPE_USER_ROOT], 'grantable' => [(string) UsersModel::TYPE_USER_ROOT => [PublicationsMcp::TOOL_SEARCH]]];
        $bajo = min(3, $techo);
        set_config(McpApiKeysPolicy::CONFIG_NAME, $base + ['maxUploadMegabytes' => $bajo, 'ticketTtlMinutes' => 60]);
        $leida = McpApiKeysPolicy::current();
        $check($leida['maxUploadMegabytes'] === $bajo && $leida['ticketTtlMinutes'] === 60 && McpApiKeysPolicy::maxUploadMegabytes() === $bajo && McpApiKeysPolicy::ticketTtlMinutes() === 60 && $leida['creators'] === [UsersModel::TYPE_USER_ROOT], "P6b los guardados mandan: {$bajo} MB y 60 minutos, junto a creators y grantable", (string) json_encode($leida));
        set_config(McpApiKeysPolicy::CONFIG_NAME, $base + ['maxUploadMegabytes' => $techo + 100]);
        $check(McpApiKeysPolicy::current()['maxUploadMegabytes'] === $techo, 'P6c DISCRIMINANTE: un tope guardado por encima del techo de PHP se recorta al techo', (string) McpApiKeysPolicy::current()['maxUploadMegabytes']);
        $avisosAntesTopes = $avisosPolitica->getValue();
        $avisosPolitica->setValue(null, []);
        $malos = [];
        foreach ([[0, 4], ['1.5', 1441], [-3, 'zz'], [[], null]] as [$mb, $min]) {
            set_config(McpApiKeysPolicy::CONFIG_NAME, $base + ['maxUploadMegabytes' => $mb, 'ticketTtlMinutes' => $min]);
            $leida = McpApiKeysPolicy::current();
            if (array_intersect_key($leida, $limitesFabrica) !== $limitesFabrica || $leida['creators'] !== [UsersModel::TYPE_USER_ROOT]) {
                $malos[] = json_encode([$mb, $min, $leida]);
            }
        }
        $anotadosTopes = array_keys($avisosPolitica->getValue());
        sort($anotadosTopes);
        $avisosPolitica->setValue(null, $avisosAntesTopes + $avisosPolitica->getValue());
        $check($malos === [] && $anotadosTopes === ['maxUploadMegabytes', 'ticketTtlMinutes'], 'P6d DISCRIMINANTE: un tope que no vale (0, «1.5», -3, una lista; 4, 1441, un texto, null) vuelve al de omisión, se anota una vez y no tumba el resto de la política', (string) json_encode([$malos, $anotadosTopes]));
        set_config(McpApiKeysPolicy::CONFIG_NAME, $base + ['ticketTtlMinutes' => McpApiKeysPolicy::MIN_TICKET_TTL_MINUTES]);
        $vidaMinima = McpApiKeysPolicy::ticketTtlMinutes();
        set_config(McpApiKeysPolicy::CONFIG_NAME, $base + ['ticketTtlMinutes' => McpApiKeysPolicy::MAX_TICKET_TTL_MINUTES]);
        $vidaMaxima = McpApiKeysPolicy::ticketTtlMinutes();
        $conAdmin();
        $check([$vidaMinima, $vidaMaxima] === [5, 1440], 'P6e la vida del ticket admite sus extremos, 5 y 1440 minutos', (string) json_encode([$vidaMinima, $vidaMaxima]));
        $validaMb = function (mixed $valor): string {
            try {
                return (string) McpApiKeysPolicy::validMaxUploadMegabytes($valor);
            } catch (\InvalidArgumentException $e) {
                return 'rechazo';
            }
        };
        $validaVida = function (mixed $valor): string {
            try {
                return (string) McpApiKeysPolicy::validTicketTtlMinutes($valor);
            } catch (\InvalidArgumentException $e) {
                return 'rechazo';
            }
        };
        $mbs = array_map($validaMb, [0, $techo + 1, '2.5', null, -1, 1, $techo, '1']);
        $check($mbs === ['rechazo', 'rechazo', 'rechazo', 'rechazo', 'rechazo', '1', (string) $techo, '1'], "P6f DISCRIMINANTE: al guardar, el tope de archivo es un entero de 1 a {$techo} (el techo de PHP); 0, techo + 1, «2.5», null o -1 se rechazan", (string) json_encode($mbs));
        $vidas = array_map($validaVida, [4, 1441, 'zz', null, 5, 1440, '30']);
        $check($vidas === ['rechazo', 'rechazo', 'rechazo', 'rechazo', '5', '1440', '30'], 'P6g DISCRIMINANTE: al guardar, la vida del ticket es un entero de 5 a 1440 minutos', (string) json_encode($vidas));

        //─── [U] La política al USAR la clave ───────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[U] La política se mira también al usar la clave (DE21)');
        $kU = $emitir($ids['admin'], 'u', [PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_EDIT]);
        //Como McpExternalController::server(): las herramientas de la clave pasan por grantedTools() antes de ExternalServer.
        $externoUso = function (array $emitida, string $metodo, array $params = []) use ($sinSesion): ?array {
            $sinSesion();
            $clave = McpApiKeys::verify($emitida['key']);
            $duenio = $clave !== null ? McpExternalAccess::ownerRow($clave['owner']) : null;
            if ($clave === null || $duenio === null) {
                return ['zz' => 'clave o dueño rechazados'];
            }
            return ExternalServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $metodo, 'params' => $params], new UserDataPackage((int) $duenio->id), $duenio, McpExternalController::grantedTools($duenio, $clave['tools']), $clave['id']);
        };
        $idU = $sembrar('u', $ids['autor']);
        $antesU = $fila($idU);
        $listaAbierta = $nombres($externoUso($kU, 'tools/list'));
        //De fábrica el administrador general no crea; la que ya tenía sigue valiendo: crear se mira al crear.
        set_config(McpApiKeysPolicy::CONFIG_NAME, null);
        try {
            $deFabricaU = [McpApiKeysPolicy::canCreate(UsersModel::TYPE_USER_ADMIN_GRAL), $rechazo(fn() => $emitir($ids['admin'], 'u-fabrica', $buscar)) !== null, $nombres($externoUso($kU, 'tools/list')) === $listaAbierta, isset($externoUso($kU, 'tools/call', ['name' => PublicationsMcp::TOOL_SEARCH, 'arguments' => ['query' => 'zz']])['result'])];
        } finally {
            $conAdmin();
        }
        $check($deFabricaU === [false, true, true, true] && $listaAbierta !== [], 'U0b DISCRIMINANTE: de fábrica el administrador general no crea claves, y la viva que ya tenía sigue listando y llamando sus herramientas', (string) json_encode($deFabricaU));
        set_config(McpApiKeysPolicy::CONFIG_NAME, ['creators' => [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], 'grantable' => [(string) UsersModel::TYPE_USER_ADMIN_GRAL => [PublicationsMcp::TOOL_SEARCH]]]);
        try {
            $listaDura = $nombres($externoUso($kU, 'tools/list'));
            $rU = $externoUso($kU, 'tools/call', ['name' => PublicationsMcp::TOOL_EDIT, 'arguments' => ['id' => $idU, 'title' => "{$prefijo}-pub-u-no"]]);
        } finally {
            $conAdmin();
        }
        $listaVuelve = $nombres($externoUso($kU, 'tools/list'));
        $check(in_array(PublicationsMcp::TOOL_EDIT, $listaAbierta, true), 'U0 CANARIO: con la política de la prueba, la clave lista publications_edit', implode(',', $listaAbierta));
        $check(!in_array(PublicationsMcp::TOOL_EDIT, $listaDura, true) && in_array(PublicationsMcp::TOOL_SEARCH, $listaDura, true) && $desconocida($rU, PublicationsMcp::TOOL_EDIT) && $fila($idU) === $antesU && ($filaClave($kU['id'])['revokedAt'] ?? null) === null, 'U1 DISCRIMINANTE: endurecida la política, publications_edit deja de listarse, su llamada es «desconocida», la fila no cambia y la clave NO se revoca', implode(',', $listaDura) . ' · ' . json_encode($rU));
        $check(in_array(PublicationsMcp::TOOL_EDIT, $listaVuelve, true), 'U2 restaurada la política, vuelve a listarse', implode(',', $listaVuelve));
        //Y que server() de verdad pasa por grantedTools(): su única llamada a ExternalServer::handle lleva el filtro.
        $fuenteControlador = (string) file_get_contents((string) (new \ReflectionClass(McpExternalController::class))->getFileName());
        $cuerpoServer = (string) substr($fuenteControlador, (int) strpos($fuenteControlador, 'public function server('), (int) strpos($fuenteControlador, 'public function methodNotAllowed(') - (int) strpos($fuenteControlador, 'public function server('));
        $check(substr_count($cuerpoServer, 'ExternalServer::handle(') === 1 && preg_match('/ExternalServer::handle\([^;]*self::grantedTools\(\$ownerRow, \$key\[\'tools\'\]\)/', $cuerpoServer) === 1, 'U3 McpExternalController::server() entrega a ExternalServer las herramientas de grantedTools(), no las de la clave tal cual');

        //─── [W] La escritura por la entrada externa, en proceso ────────────────────────────────────
        echoTerminal('');
        echoTerminal('[W] Escritura por clave (DE14), en proceso con ExternalServer');
        $kLee = $emitir($ids['admin'], 'lee', $buscar);
        $kEdita = $emitir($ids['admin'], 'edita', [PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_EDIT]);
        $idW = $sembrar('w', $ids['autor']);
        $antesW = $fila($idW);
        $r = $llamar($kLee, PublicationsMcp::TOOL_EDIT, ['id' => $idW, 'title' => "{$prefijo}-pub-w-no"]);
        $check(!in_array(PublicationsMcp::TOOL_EDIT, $nombres($externo($kLee, 'tools/list')), true) && $desconocida($r, PublicationsMcp::TOOL_EDIT) && $fila($idW) === $antesW, 'W1 DISCRIMINANTE: una clave sin la herramienta de escritura no la lista y su llamada es «desconocida»; la fila no cambia', (string) json_encode($r));
        $listaEdita = $nombres($externo($kEdita, 'tools/list'));
        $r = $llamar($kEdita, PublicationsMcp::TOOL_DELETE, ['id' => $idW]);
        $check(in_array(PublicationsMcp::TOOL_EDIT, $listaEdita, true) && !in_array(PublicationsMcp::TOOL_DELETE, $listaEdita, true) && $desconocida($r, PublicationsMcp::TOOL_DELETE) && $fila($idW) === $antesW, 'W2 DISCRIMINANTE: con publications_edit, publications_delete no se lista y es «desconocida»: no borra', implode(',', $listaEdita) . ' · ' . json_encode($r));
        $r = $llamar($kEdita, PublicationsMcp::TOOL_EDIT, ['id' => $idW]);
        $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && ($r['error']['message'] ?? null) === __(PublicationsController::LANG_GROUP, 'Propón al menos un cambio: el título, el contenido o la descripción para buscadores.') && $fila($idW) === $antesW, 'W3 la comprobación propia de la herramienta (al menos un cambio) también vale por la entrada externa', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $llamar($kEdita, PublicationsMcp::TOOL_EDIT, ['id' => $idW, 'title' => "{$prefijo}-pub-w-editado"]);
        $despuesW = $fila($idW);
        echoTerminal('      edición: ' . json_encode($datos($r), \JSON_UNESCAPED_UNICODE));
        $check(($r['result']['isError'] ?? null) === false && ($datos($r)['ok'] ?? null) === true && ($datos($r)['status'] ?? null) === McpRouteDispatcher::STATUS_DONE && ($despuesW['title'] ?? null) === "{$prefijo}-pub-w-editado" && (int) ($despuesW['status'] ?? -1) === PublicationMapper::DRAFT, 'W4 DISCRIMINANTE: con publications_edit en la clave, edita sin tarjeta: título nuevo, sigue en borrador', (string) json_encode([$r['result']['isError'] ?? null, $despuesW], \JSON_UNESCAPED_UNICODE));
        $huellaClave = McpRouteDispatcher::LAYER_EXTERNAL . ", clave {$kEdita['id']}\"";
        if (LogsRoutes::enabled()) {
            $check(($registros($textoTipo(McpRouteDispatcher::LOG_DONE), $huellaClave) === 1), 'W5 DISCRIMINANTE: el registro de eventos anota la ejecución con la clave (' . $huellaClave . ')', 'filas: ' . $registros($textoTipo(McpRouteDispatcher::LOG_DONE), $huellaClave));
        }

        $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET type = ? WHERE id = ?')->execute([UsersModel::TYPE_USER_GENERAL, $ids['admin']]);
        $antesW = $fila($idW);
        $r = $llamar($kEdita, PublicationsMcp::TOOL_EDIT, ['id' => $idW, 'title' => "{$prefijo}-pub-w-sin-permiso"]);
        $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET type = ? WHERE id = ?')->execute([UsersModel::TYPE_USER_ADMIN_GRAL, $ids['admin']]);
        $check($desconocida($r, PublicationsMcp::TOOL_EDIT) && $fila($idW) === $antesW, 'W6 DISCRIMINANTE: un dueño que pierde el permiso (pasa a general) no escribe: «desconocida», la fila igual', (string) json_encode($r));

        set_config(MaintenanceMode::ENABLED_CONFIG, true);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, [UsersModel::TYPE_USER_ROOT]);
        try {
            $r = $llamar($kEdita, PublicationsMcp::TOOL_EDIT, ['id' => $idW, 'title' => "{$prefijo}-pub-w-mantenimiento"]);
        } finally {
            set_config(MaintenanceMode::ENABLED_CONFIG, $mantenimientoAntes[0]);
            set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $mantenimientoAntes[1]);
        }
        $check(($r['result']['isError'] ?? null) === true && ($datos($r)['status'] ?? null) === McpRouteDispatcher::STATUS_REJECTED && $fila($idW) === $antesW && $deRegistro($registros($textoTipo(McpRouteDispatcher::LOG_REJECTED), $huellaClave) === 1), 'W7 DISCRIMINANTE: con el mantenimiento encendido (solo root pasa), la escritura del administrador se rechaza, la fila igual, y el rechazo se anota con la clave', (string) json_encode([$datos($r), $registros($textoTipo(McpRouteDispatcher::LOG_REJECTED), $huellaClave)], \JSON_UNESCAPED_UNICODE));

        //─── [R] Revocación con las sesiones ────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[R] Cerrar las sesiones del dueño revoca sus claves; cerrar UNA o salir, no (DE10)');
        $revocada = fn(array $emitida): bool => ($filaClave($emitida['id'])['revokedAt'] ?? null) !== null && McpApiKeys::verify($emitida['key']) === null;
        $porQuien = fn(array $emitida): ?int => ($v = $filaClave($emitida['id'])['revokedBy'] ?? null) === null ? null : (int) $v;
        $tipoRevocada = $textoTipo(McpApiKeys::LOG_REVOKED_BY_SESSIONS);
        $editar = $ruta('users-edit-request');
        $clave = 'Zz-Clave-' . bin2hex(random_bytes(4)) . '-9a';
        $nueva = 'Zz-Nueva-' . bin2hex(random_bytes(4)) . '-9b';
        $token = fn(int $id): string => UserSessions::issueToken($id);

        //r1 · el propio dueño cambia su contraseña desde su perfil
        $ids['r1'] = $crearUsuario('r1', UsersModel::TYPE_USER_ADMIN_GRAL, UsersModel::STATUS_USER_ACTIVE, $clave);
        $k1 = $emitir($ids['r1'], 'r1', $buscar);
        $r = $pedir('POST', $editar, $token($ids['r1']), ['id' => $ids['r1'], 'is_profile' => 'yes', 'firstname' => 'Zz', 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL, 'password' => $nueva, 'password2' => $nueva, 'current-password' => $clave]);
        $check(($r['json']['success'] ?? null) === true && $revocada($k1) && $porQuien($k1) === $ids['r1'] && $deRegistro($registros($tipoRevocada, '"%id%":"' . $k1['id'] . '"') >= 1), 'R1 DISCRIMINANTE: cambiar la propia contraseña (perfil, por HTTP) revoca su clave, a su nombre, y se anota', "HTTP {$r['status']} " . $r['body'] . ' · ' . json_encode($filaClave($k1['id'])));

        //r2 · root cambia la contraseña de otro
        $ids['r2'] = $crearUsuario('r2', UsersModel::TYPE_USER_ADMIN_GRAL);
        $k2 = $emitir($ids['r2'], 'r2', $buscar);
        $r = $pedir('POST', $editar, $token($ids['root']), ['id' => $ids['r2'], 'username' => "{$prefijo}-r2", 'email' => "{$prefijo}-r2@example.com", 'firstname' => 'Zz', 'first_lastname' => 'Prueba', 'status' => UsersModel::STATUS_USER_ACTIVE, 'organization' => OrganizationMapper::INITIAL_ID_GLOBAL, 'password' => $nueva, 'password2' => $nueva]);
        $check(($r['json']['success'] ?? null) === true && $revocada($k2) && $porQuien($k2) === $ids['root'], 'R2 DISCRIMINANTE: root cambia la contraseña de otro (por HTTP) → la clave del otro, revocada a nombre de root', "HTTP {$r['status']} " . $r['body'] . ' · ' . json_encode($filaClave($k2['id'])));

        //r3 · la recuperación, sin sesión
        $ids['r3'] = $crearUsuario('r3', UsersModel::TYPE_USER_ADMIN_GRAL);
        $k3 = $emitir($ids['r3'], 'r3', $buscar);
        $codigo = (string) random_int(100000, 999999);
        $recuperacion = new RecoveryPasswordModel();
        $recuperacion->email = "{$prefijo}-r3@example.com";
        $recuperacion->code = $codigo;
        $recuperacion->created = new \DateTime();
        $recuperacion->expired = (new \DateTime())->modify('+10 minutes');
        $recuperacion->save();
        $r = $pedir('POST', $ruta('users-new-password-create-code'), null, ['username' => "{$prefijo}-r3@example.com", 'code' => $codigo, 'password' => $nueva, 'repassword' => $nueva]);
        RecoveryPasswordModel::deleteByEmail("{$prefijo}-r3@example.com");
        $check(($r['json']['success'] ?? null) === true && $revocada($k3) && $porQuien($k3) === null, 'R3 DISCRIMINANTE: la recuperación de contraseña (por HTTP) revoca la clave, sin autor', "HTTP {$r['status']} " . $r['body'] . ' · ' . json_encode($filaClave($k3['id'])));

        //r4 · «cerrar las demás»
        $ids['r4'] = $crearUsuario('r4', UsersModel::TYPE_USER_ADMIN_GRAL);
        $k4 = $emitir($ids['r4'], 'r4', $buscar);
        $r = $pedir('POST', $ruta('user-sessions-close-others'), $token($ids['r4']));
        $check(($r['json']['success'] ?? null) === true && $revocada($k4) && $porQuien($k4) === $ids['r4'], 'R4 DISCRIMINANTE: «cerrar las demás sesiones» (por HTTP) revoca la clave', "HTTP {$r['status']} " . $r['body'] . ' · ' . json_encode($filaClave($k4['id'])));

        //r5 · cerrar UNA sesión y salir: no la tocan
        $ids['r5'] = $crearUsuario('r5', UsersModel::TYPE_USER_ADMIN_GRAL);
        $k5 = $emitir($ids['r5'], 'r5', $buscar);
        $jwtUna = $token($ids['r5']);
        $jwtOtra = $token($ids['r5']);
        $filasR5 = $database->prepare('SELECT id FROM `' . UserSessions::TABLE . '` WHERE userID = ? ORDER BY id');
        $filasR5->execute([$ids['r5']]);
        $sesionesR5 = array_map('intval', $filasR5->fetchAll(\PDO::FETCH_COLUMN));
        $cerrarUna = $pedir('POST', $ruta('user-sessions-close', ['id' => $sesionesR5[1] ?? 0]), $jwtUna);
        $salir = $pedir('POST', $ruta('user-sessions-logout'), $jwtUna);
        unset($jwtOtra);
        $check(count($sesionesR5) === 2 && ($cerrarUna['json']['success'] ?? null) === true && ($salir['json']['success'] ?? null) === true && !$revocada($k5) && McpApiKeys::verify($k5['key']) !== null, 'R5 DISCRIMINANTE: cerrar UNA sesión y salir (por HTTP) NO revocan la clave', 'cerrar una HTTP ' . $cerrarUna['status'] . ' ' . $cerrarUna['body'] . ' · salir HTTP ' . $salir['status'] . ' · ' . json_encode($filaClave($k5['id'])));

        //r6 · revokeSessions() (cerrar todas las mías, un administrador las de otro, pasar a inactivo)
        $ids['r6'] = $crearUsuario('r6', UsersModel::TYPE_USER_ADMIN_GRAL);
        $k6 = $emitir($ids['r6'], 'r6', $buscar);
        $kOtro = $emitir($ids['r5'], 'r6-otro', $buscar);
        $sinSesion();
        $marcada = (new UsersModel())->revokeSessions($ids['r6']);
        $check($marcada && $revocada($k6) && $porQuien($k6) === null && !$revocada($kOtro), 'R6 DISCRIMINANTE: revokeSessions() revoca las claves del dueño (sin sesión, sin autor) y no las de otro', (string) json_encode([$filaClave($k6['id']), $filaClave($kOtro['id'])]));

        //r7 · sin la tabla no hace nada; con la base rota no lanza
        $ids['r7'] = $crearUsuario('r7', UsersModel::TYPE_USER_ADMIN_GRAL);
        $k7 = $emitir($ids['r7'], 'r7', $buscar);
        $memoEstado->setValue(null, array_merge($memoEstado->getValue(), [McpApiKeys::TABLE => false]));
        $sinTabla = McpApiKeys::onOwnerSessionsClosed($ids['r7'], UserSessions::REASON_PASSWORD_CHANGED);
        $memoEstado->setValue(null, $memoAntes);
        $pool = new \ReflectionProperty(ActiveRecordModel::class, 'db');
        $poolAntes = $pool->getValue();
        $conBaseRota = 'sin medir';
        try {
            $doble = new Database('sqlite::memory:');
            $pool->setValue(null, array_map(fn($conexion) => $doble, is_array($poolAntes) ? $poolAntes : []));
            $memoEstado->setValue(null, [McpApiKeys::TABLE => true]);
            $conBaseRota = McpApiKeys::onOwnerSessionsClosed($ids['r7'], UserSessions::REASON_PASSWORD_CHANGED);
        } catch (\Throwable $e) {
            $conBaseRota = 'lanzó ' . get_class($e);
        } finally {
            $pool->setValue(null, $poolAntes);
            $memoEstado->setValue(null, $memoAntes);
        }
        $check($sinTabla === 0 && !$revocada($k7), 'R7 DISCRIMINANTE: con tableState() en false, onOwnerSessionsClosed() no hace nada (0) y la clave sigue viva', var_export($sinTabla, true));
        //Con el módulo apagado también revoca (DE22): ENABLE es una constante, así que se mira que revokeLive() no la consulta.
        $metodoRevocar = new \ReflectionMethod(McpApiKeys::class, 'revokeLive');
        $lineasRevocar = implode("\n", array_slice(explode("\n", (string) file_get_contents((string) $metodoRevocar->getFileName())), $metodoRevocar->getStartLine() - 1, $metodoRevocar->getEndLine() - $metodoRevocar->getStartLine() + 1));
        $miraModulo = array_filter(\PhpToken::tokenize("<?php {$lineasRevocar}"), fn(\PhpToken $t): bool => $t->is(T_STRING) && in_array($t->text, ['McpRoutes', 'ENABLE'], true));
        $check(str_contains($lineasRevocar, 'function revokeLive(') && $miraModulo === [], 'R7b DISCRIMINANTE: revokeLive() no mira McpRoutes::ENABLE: con el módulo apagado las claves también caen', implode(',', array_map(fn(\PhpToken $t): string => $t->text, $miraModulo)));
        //closeAfterPasswordChange(): la revocación va en el finally del cierre (DE19): después de cerrar y aunque cerrar falle.
        $metodoCambio = new \ReflectionMethod(UserSessions::class, 'closeAfterPasswordChange');
        $tokensCambio = \PhpToken::tokenize('<?php ' . implode("\n", array_slice(explode("\n", (string) file_get_contents((string) $metodoCambio->getFileName())), $metodoCambio->getStartLine() - 1, $metodoCambio->getEndLine() - $metodoCambio->getStartLine() + 1)));
        $orden = [];
        foreach ($tokensCambio as $t) {
            if ($t->is([T_FINALLY]) || ($t->is(T_STRING) && in_array($t->text, ['closeAllOfUser', 'onOwnerSessionsClosed'], true))) {
                $orden[] = $t->is(T_FINALLY) ? 'finally' : $t->text;
            }
        }
        $check($orden === ['closeAllOfUser', 'closeAllOfUser', 'finally', 'onOwnerSessionsClosed'], 'R7c DISCRIMINANTE: closeAfterPasswordChange() cierra las sesiones y revoca las claves DESPUÉS, en un finally', implode(' → ', $orden));
        //closeOthers(): igual, la revocación en el finally del cierre.
        $metodoOtras = new \ReflectionMethod(\PiecesPHP\UserSystem\Controllers\UserSessionsController::class, 'closeOthers');
        $ordenOtras = [];
        foreach (\PhpToken::tokenize('<?php ' . implode("\n", array_slice(explode("\n", (string) file_get_contents((string) $metodoOtras->getFileName())), $metodoOtras->getStartLine() - 1, $metodoOtras->getEndLine() - $metodoOtras->getStartLine() + 1))) as $t) {
            if ($t->is([T_TRY, T_FINALLY]) || ($t->is(T_STRING) && in_array($t->text, ['closeAllOfUser', 'onOwnerSessionsClosed'], true))) {
                $ordenOtras[] = $t->is(T_TRY) ? 'try' : ($t->is(T_FINALLY) ? 'finally' : $t->text);
            }
        }
        $check($ordenOtras === ['try', 'closeAllOfUser', 'finally', 'onOwnerSessionsClosed'], 'R7d DISCRIMINANTE: «cerrar las demás» (closeOthers) cierra en un try y revoca las claves en su finally', implode(' → ', $ordenOtras));
        $check($conBaseRota === 0 && !$revocada($k7), 'R8 con la base rota, onOwnerSessionsClosed() no lanza: devuelve 0 (el fallo va al registro de errores)', var_export($conBaseRota, true));

        //r9 · sessions-revoke-all: la tarea termina con exit(), así que se mira su llamada por tokens y el método en proceso.
        $tokens = \PhpToken::tokenize((string) file_get_contents(basepath('app/classes/Terminal/Tasks/SessionsRevokeAllTask.php')));
        $enMain = false;
        $profundidad = 0;
        $llamaTodas = false;
        foreach ($tokens as $i => $t) {
            if ($t->is(T_STRING) && $t->text === 'main' && ($tokens[$i - 2] ?? null)?->is(T_FUNCTION) === true) {
                $enMain = true;
                $profundidad = 0;
            }
            //Solo dentro del cuerpo de main(): al cerrar su última llave, una llamada en otro método ya no cuenta.
            if ($enMain && ($t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]))) {
                $profundidad++;
            } elseif ($enMain && $t->text === '}' && --$profundidad === 0) {
                $enMain = false;
            }
            if ($enMain && $t->is(T_STRING) && $t->text === 'onAllSessionsClosed' && ($tokens[$i - 1] ?? null)?->is(T_DOUBLE_COLON) === true && ($tokens[$i - 2] ?? null)?->text === 'McpApiKeys') {
                $llamaTodas = true;
            }
        }
        $check($llamaTodas, 'R9 SessionsRevokeAllTask::main() llama a McpApiKeys::onAllSessionsClosed()');
        $ajenas = $database->prepare("SELECT COUNT(*) FROM `{$tablaClaves}` WHERE revokedAt IS NULL AND label NOT LIKE ?");
        $ajenas->execute(["{$familia}%"]);
        $nAjenas = (int) $ajenas->fetchColumn();
        if ($nAjenas > 0) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m R10: hay {$nAjenas} clave(s) vivas que no son de esta prueba; revocar todas las tocaría.");
        } else {
            $sinSesion();
            $todas = McpApiKeys::onAllSessionsClosed(UserSessions::REASON_REVOKE_ALL_GLOBAL);
            $vivasPrueba = $database->prepare("SELECT COUNT(*) FROM `{$tablaClaves}` WHERE revokedAt IS NULL AND (expiresAt IS NULL OR expiresAt > NOW()) AND label LIKE ?");
            $vivasPrueba->execute(["{$familia}%"]);
            $check($todas > 0 && (int) $vivasPrueba->fetchColumn() === 0 && $revocada($k5) && $revocada($kTodo), 'R10 DISCRIMINANTE: onAllSessionsClosed() (la de sessions-revoke-all) revoca todas las claves vivas', "revocadas {$todas}");
        }

        //─── [X] De punta a punta: la entrada externa por un servidor php -S propio ────────────────
        echoTerminal('');
        echoTerminal('[X] De punta a punta: POST mcp/ con una clave real, sin JWT, a un servidor php -S propio (DE16, DE17)');
        //RETORNO-IGNORADO: la carpeta de las sesiones del servidor; si falla, X0 lo delata.
        @mkdir("{$temporal}/sesiones", 0700, true);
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
        $proceso = $puerto > 0 ? proc_open([PHP_BINARY, '-d', "session.save_path={$temporal}/sesiones", '-S', "127.0.0.1:{$puerto}", '-t', $raiz, "{$raiz}/index.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias) : false;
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
        if (!$check($vivo, "X0 CANARIO: el servidor propio escucha en 127.0.0.1:{$puerto} (" . PHP_BINARY . ')')) {
            throw new \RuntimeException('Sin servidor propio no hay punta a punta.');
        }
        $prefijoCli = rtrim((string) parse_url(baseurl(), \PHP_URL_PATH), '/');
        $rutaMcp = (string) parse_url((string) get_route(McpExternalController::ROUTE_NAME, [], true), \PHP_URL_PATH);
        $rutaMcp = '/' . ltrim($prefijoCli !== '' && str_starts_with($rutaMcp, $prefijoCli) ? substr($rutaMcp, strlen($prefijoCli)) : $rutaMcp, '/');
        $mcp = function (string $clave, array $mensaje) use ($puerto, $rutaMcp): array {
            $handle = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => "http://127.0.0.1:{$puerto}{$rutaMcp}",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$clave}"],
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => (string) json_encode($mensaje),
            ]);
            $body = curl_exec($handle);
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'json' => is_string($body) ? json_decode($body, true) : null, 'body' => is_string($body) ? mb_substr($body, 0, 400) : ''];
        };
        $llamada = fn(string $herramienta, array $argumentos): array => ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => $herramienta, 'arguments' => (object) $argumentos]];
        $datosX = fn(array $r): mixed => json_decode((string) ($r['json']['result']['content'][0]['text'] ?? ''), true);
        $kX = $emitir($ids['admin'], 'x', [PublicationsMcp::TOOL_SEARCH, PublicationsMcp::TOOL_EDIT, PublicationsMcp::TOOL_DELETE]);
        $kXEdita = $emitir($ids['admin'], 'x-edita', [PublicationsMcp::TOOL_EDIT]);
        $idX = $sembrar('x', $ids['autor']);
        $carpetaX = append_to_path_system($directorioPublicaciones, "{$prefijo}-pub-x");

        $lista = $mcp($kX['key'], ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list']);
        $listaNombres = array_column(is_array($lista['json']['result']['tools'] ?? null) ? $lista['json']['result']['tools'] : [], 'name');
        echoTerminal('      tools/list: HTTP ' . $lista['status'] . ' ' . implode(', ', $listaNombres));
        //Un programa lee esta descripción: no puede prometerle una confirmación humana que por aquí no ocurre.
        $descripciones = array_column(is_array($lista['json']['result']['tools'] ?? null) ? $lista['json']['result']['tools'] : [], 'description', 'name');
        $dicenEnElActo = array_map(fn (string $nombre): bool => preg_match('/en el acto|right away/u', (string) ($descripciones[$nombre] ?? '')) === 1, [PublicationsMcp::TOOL_EDIT, PublicationsMcp::TOOL_DELETE]);
        $check($dicenEnElActo === [true, true], 'X1b DISCRIMINANTE: la descripción de publications_edit y publications_delete en la entrada externa dice que se ejecutan en el acto, sin confirmación', (string) json_encode($descripciones, \JSON_UNESCAPED_UNICODE));
        $check($lista['status'] === 200 && in_array(PublicationsMcp::TOOL_EDIT, $listaNombres, true) && in_array(PublicationsMcp::TOOL_DELETE, $listaNombres, true) && !in_array(PublicationsMcp::TOOL_CREATE_DRAFT, $listaNombres, true), 'X1 tools/list trae publications_edit y publications_delete; publications_create_draft no, que esta clave no la lleva', $lista['body']);

        $antesX = $fila($idX);
        $r = $mcp($kX['key'], $llamada(PublicationsMcp::TOOL_EDIT, ['id' => $idX, 'title' => "{$prefijo}-pub-x-editado"]));
        $despuesX = $fila($idX);
        echoTerminal('      editar: HTTP ' . $r['status'] . ' ' . json_encode($datosX($r), \JSON_UNESCAPED_UNICODE));
        echoTerminal('      fila antes:   ' . json_encode($antesX, \JSON_UNESCAPED_UNICODE));
        echoTerminal('      fila después: ' . json_encode($despuesX, \JSON_UNESCAPED_UNICODE));
        $check($r['status'] === 200 && ($r['json']['result']['isError'] ?? null) === false && ($datosX($r)['ok'] ?? null) === true && ($despuesX['title'] ?? null) === "{$prefijo}-pub-x-editado" && (int) ($despuesX['status'] ?? -1) === PublicationMapper::DRAFT && (int) ($despuesX['modifiedBy'] ?? 0) === $ids['admin'], 'X2 DISCRIMINANTE: una clave real edita por POST mcp/ sin JWT: título nuevo, sigue en borrador, y modifiedBy es el dueño (la acción vio al dueño como usuario actual)', $r['body']);
        if (LogsRoutes::enabled()) {
            $check(($registros($textoTipo(McpRouteDispatcher::LOG_DONE), McpRouteDispatcher::LAYER_EXTERNAL . ", clave {$kX['id']}\"") === 1), 'X3 el registro de eventos del servidor anota la edición con su clave');
        }

        $r = $mcp($kXEdita['key'], $llamada(PublicationsMcp::TOOL_DELETE, ['id' => $idX]));
        $check(($r['json']['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && (int) ($fila($idX)['status'] ?? -1) === PublicationMapper::DRAFT, 'X4 DISCRIMINANTE: una clave con solo publications_edit no borra por HTTP: «desconocida», sigue en borrador', $r['body']);

        //La cuota de E3 cuenta igual para lo que escribe: con el minuto lleno, 429 y nada borrado. Llenos el minuto actual y
        //el siguiente, como los calcula consumeQuota(): si el reloj cruza el minuto antes de pedir, sigue lleno.
        $mcp($kX['key'], ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list']);
        $ahoraX5 = time();
        $minutoX5 = $ahoraX5 - $ahoraX5 % 60;
        $llenar = $database->prepare('INSERT INTO `' . McpApiKeys::USAGE_TABLE . '` (keyId, period, periodStart, calls) VALUES (?, ?, ?, ?), (?, ?, ?, ?) ON DUPLICATE KEY UPDATE calls = VALUES(calls)');
        $llenar->execute([$kX['id'], McpApiKeyUsageMapper::PERIOD_MINUTE, date('Y-m-d H:i:s', $minutoX5), McpApiKeys::MAX_CALLS_PER_MINUTE, $kX['id'], McpApiKeyUsageMapper::PERIOD_MINUTE, date('Y-m-d H:i:s', $minutoX5 + 60), McpApiKeys::MAX_CALLS_PER_MINUTE]);
        $r = $mcp($kX['key'], $llamada(PublicationsMcp::TOOL_DELETE, ['id' => $idX]));
        $database->prepare('UPDATE `' . McpApiKeys::USAGE_TABLE . '` SET calls = 0 WHERE keyId = ?')->execute([$kX['id']]);
        $check($r['status'] === 429 && ($r['json']['error'] ?? null) === McpExternalController::ERROR_QUOTA_EXCEEDED && (int) ($fila($idX)['status'] ?? -1) === PublicationMapper::DRAFT, 'X5 DISCRIMINANTE: con el tope por minuto lleno, la escritura da 429 QUOTA_EXCEEDED y no borra', "HTTP {$r['status']} " . $r['body']);

        $r = $mcp($kX['key'], $llamada(PublicationsMcp::TOOL_DELETE, ['id' => $idX]));
        echoTerminal('      borrar: HTTP ' . $r['status'] . ' ' . json_encode($datosX($r), \JSON_UNESCAPED_UNICODE));
        $sufijoPrivado = ProtectedUploads::suffix();
        $check($r['status'] === 200 && ($datosX($r)['ok'] ?? null) === true && (int) ($fila($idX)['status'] ?? -1) === PublicationMapper::INACTIVE && !is_file("{$carpetaX}/m.jpg") && is_file("{$carpetaX}/m.jpg{$sufijoPrivado}"), 'X6 DISCRIMINANTE: con publications_delete, la borra por HTTP: inactiva y su archivo, privado', $r['body']);

        //ADR 0102: publicar es una herramienta aparte, y la clave que la lleva publica en el acto por HTTP.
        $kPublica = $emitir($ids['admin'], 'x-publica', [PublicationsMcp::TOOL_PUBLISH]);
        $idPublicar = $sembrar('x-publicar', $ids['autor']);
        $antesPublicar = $fila($idPublicar);
        $r = $mcp($kPublica['key'], $llamada(PublicationsMcp::TOOL_PUBLISH, ['id' => $idPublicar]));
        $despuesPublicar = $fila($idPublicar);
        echoTerminal('      publicar: HTTP ' . $r['status'] . ' ' . json_encode($datosX($r), \JSON_UNESCAPED_UNICODE));
        $check((int) ($antesPublicar['status'] ?? -1) === PublicationMapper::DRAFT && $r['status'] === 200 && ($datosX($r)['ok'] ?? null) === true && !array_key_exists('redirect_to', (array) ($datosX($r)['values'] ?? [])) && (int) ($despuesPublicar['status'] ?? -1) === PublicationMapper::ACTIVE && ($despuesPublicar['title'] ?? null) === ($antesPublicar['title'] ?? '') && (int) ($despuesPublicar['author'] ?? 0) === $ids['autor'], 'X7 DISCRIMINANTE (ADR 0102): una clave con publications_publish publica por HTTP un borrador: pasa a publicada, el título y el autor no cambian, y la respuesta no trae redirect_to', $r['body']);
    } catch (\Throwable $e) {
        $check(false, 'la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        McpToolRegistry::remove($soloAsistente);
        if (is_resource($proceso)) {
            //RETORNO-IGNORADO: matar al servidor propio; si ya murió, no hay nada que hacer.
            proc_terminate($proceso);
            //RETORNO-IGNORADO: cerrar el proceso del servidor propio ya terminado; su código de salida no cambia la prueba.
            proc_close($proceso);
        }
        foreach (is_dir("{$temporal}/sesiones") ? (glob("{$temporal}/sesiones/*") ?: []) : [] as $archivo) {
            //RETORNO-IGNORADO: temporal propio de la prueba.
            @unlink($archivo);
        }
        //RETORNO-IGNORADO: temporal propio de la prueba; si queda, no afecta a nada.
        @rmdir("{$temporal}/sesiones");
        //RETORNO-IGNORADO: temporal propio de la prueba; si queda, no afecta a nada.
        @rmdir($temporal);
        set_config(McpApiKeysPolicy::CONFIG_NAME, $politicaAntes);
        set_config(MaintenanceMode::ENABLED_CONFIG, $mantenimientoAntes[0]);
        set_config(MaintenanceMode::ALLOWED_ROLES_CONFIG, $mantenimientoAntes[1]);
        set_config('current_user', $usuarioAntes[0]);
        set_config(ExternalServer::STORED_USER_CONFIG, $usuarioAntes[1]);
        $memoEstado->setValue(null, $memoAntes);

        echoTerminal('');
        echoTerminal('[z] Limpieza');
        $patron = "{$familia}%";
        try {
            foreach ($database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $usuarios[] = (int) $id;
            }
            foreach ($database->query('SELECT id FROM `' . PublicationMapper::TABLE . '` WHERE title LIKE ' . $database->quote($patron))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $publicaciones[] = (int) $id;
            }
            $usuarios = array_values(array_unique($usuarios));
            $publicaciones = array_values(array_unique(array_map('intval', $publicaciones)));
            $marcas = $usuarios !== [] ? implode(', ', array_fill(0, count($usuarios), '?')) : 'NULL';
            $database->prepare("DELETE FROM `{$tablaClaves}` WHERE label LIKE ? OR owner IN ({$marcas})")->execute(array_merge([$patron], $usuarios));
            $database->prepare('DELETE FROM `' . LogsMapper::TABLE . "` WHERE id > ? AND (createdBy IN ({$marcas}) OR textMessageVariables LIKE ? OR referenceSource = ?)")->execute(array_merge([$maxLog], $usuarios, ["%{$familia}%", $tablaClaves]));
            $database->prepare('DELETE FROM `' . LoginAttemptsModel::TABLE . "` WHERE id > ? AND userID IN ({$marcas})")->execute(array_merge([$maxIntento], $usuarios));
            foreach ($publicaciones as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([PublicationMapper::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . PublicationMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
            if (\PiecesPHP\Notifications\NotificationsRoutes::ENABLE) {
                $database->prepare('DELETE FROM `' . \PiecesPHP\Notifications\Mappers\NotificationMapper::TABLE . "` WHERE `user` IN ({$marcas})")->execute($usuarios);
            }
            foreach ($usuarios as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            }
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute([$patron]);
            RecoveryPasswordModel::deleteByEmail("{$prefijo}-r3@example.com");
            foreach ($carpetas as $carpeta) {
                foreach (glob("{$carpeta}/*") ?: [] as $archivo) {
                    //RETORNO-IGNORADO: archivos de la prueba; lo que quede lo cuenta z1.
                    @unlink($archivo);
                }
                //RETORNO-IGNORADO: carpeta de la prueba; si queda, z1 la cuenta.
                @rmdir($carpeta);
            }
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $restos = [];
        $contarResto = function (string $nombre, string $sql, array $valores = []) use ($database, &$restos): void {
            $consulta = $database->prepare($sql);
            $consulta->execute($valores);
            $n = (int) $consulta->fetchColumn();
            if ($n > 0) {
                $restos[] = "{$nombre}: {$n}";
            }
        };
        $marcas = $usuarios !== [] ? implode(', ', array_fill(0, count($usuarios), '?')) : 'NULL';
        $contarResto('usuarios', 'SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?', [$patron]);
        $contarResto('publicaciones', 'SELECT COUNT(*) FROM `' . PublicationMapper::TABLE . '` WHERE title LIKE ?', [$patron]);
        $contarResto('claves', "SELECT COUNT(*) FROM `{$tablaClaves}` WHERE label LIKE ?", [$patron]);
        $contarResto('sesiones', 'SELECT COUNT(*) FROM `' . UserSessionsModel::TABLE . "` WHERE userID IN ({$marcas})", $usuarios);
        $contarResto('eventos', 'SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND textMessageVariables LIKE ?', [$maxLog, "%{$familia}%"]);
        $contarResto('recuperación', 'SELECT COUNT(*) FROM `' . (new RecoveryPasswordModel())->getModel()->getTable() . '` WHERE email LIKE ?', [$patron]);
        $carpetasQuedan = array_filter($carpetas, 'is_dir');
        $check($restos === [] && $carpetasQuedan === [], 'z1 no queda ninguna fila ni carpeta de la prueba (usuarios, publicaciones, claves, sesiones, eventos, recuperación)', implode(', ', $restos) . ' ' . implode(', ', $carpetasQuedan));
        $check(get_config('current_user') === $usuarioAntes[0] && get_config(McpApiKeysPolicy::CONFIG_NAME) === $politicaAntes, 'z2 el usuario actual y la política del proceso son los de antes');
    }

    return $balance();

})->setDescription('ADR 0097, E2: issue() rechaza sin caducidad, con caducidad pasada, a un creador fuera de la política, una herramienta sin permiso del dueño o no permitida a su tipo, un dueño que no puede usarla y una clave para otro; acepta 50 años y las puertas externas de Publicaciones. La política inválida cae a la de omisión, por partes. Por la entrada externa, una clave sin la herramienta no escribe, con editar no borra, un dueño sin permiso no escribe, el mantenimiento corta y el registro lleva la clave. Cambiar la contraseña (propia, por root, por recuperación), «cerrar las demás», revokeSessions() y sessions-revoke-all revocan las claves del dueño; cerrar una sesión o salir, no. De punta a punta con un servidor php -S propio: una clave real edita y borra por POST mcp/, sin JWT, con la cuota contando. Crea y borra usuarios, claves, publicaciones y sesiones zz-agente-jsh-w-.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
