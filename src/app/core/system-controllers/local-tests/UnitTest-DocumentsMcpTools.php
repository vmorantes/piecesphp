<?php

//documents_create, la puerta del asistente al alta de documentos (ADR 0097), y documents_types. Crea usuarios, tipos y
//documentos zz-agente-jsc-d-*, archivos en un temporal propio y un servidor php -S en 127.0.0.1, y lo retira todo en el finally.
//@areas src/app/classes/Documents/
//@requires-module Documents\DocumentsRoutes

use Documents\Controllers\DocumentsController;
use Documents\DocumentsMcp;
use Documents\DocumentsRoutes;
use Documents\Mappers\DocumentsMapper;
use Documents\Util\DocumentFileTypes;
use EventsLog\Mappers\LogsMapper;
use Forms\DocumentTypes\Controllers\DocumentTypesController;
use Forms\DocumentTypes\DocumentTypesRoutes;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\AI\AIGateway;
use PiecesPHP\AI\Mappers\AIUsageMapper;
use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Mcp\PanelServer;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Mcp\Assistant;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/documents-mcp-tools', function ($args) {

    echoTerminal("\e[33m[TEST:DocumentsMcpTools] documents_create (la puerta del asistente al alta de documentos) y documents_types\e[39m");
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
    if (!$check($database !== null, 'c0 hay conexión a la base')) {
        return $balance();
    }
    $familia = 'zz-agente-jsc-d-';
    $prefijo = $familia . bin2hex(random_bytes(3));
    $maxLog = (int) $database->query('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`')->fetchColumn();
    $lang = (string) get_config('default_lang');
    $ahora = date('Y-m-d H:i:s');
    $usuarios = [];
    $tipos = [];
    $temporal = sys_get_temp_dir() . '/' . $prefijo;
    $proceso = null;
    $puerto = 0;

    $crearUsuario = function (string $sufijo, int $tipo) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Mcp';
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
    $pedir = fn (UserDataPackage $usuario, string $method, array $params = []): ?array => PanelServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $usuario);
    $nombres = fn (UserDataPackage $usuario): array => array_column($pedir($usuario, 'tools/list')['result']['tools'] ?? [], 'name');
    //Lo que haría index.php: el usuario con sesión es el que pregunta.
    $como = function (int $id): UserDataPackage {
        set_config('current_user', (object) ['id' => $id]);
        set_config('pcsphp_current_user_stored', null);
        $paquete = getLoggedFrameworkUser(true);
        if ($paquete !== null) {
            Roles::setCurrentRole((int) $paquete->type);
        }
        return new UserDataPackage($id);
    };
    $rolActual = new \ReflectionProperty(Roles::class, 'currentRole');
    $rolAntes = $rolActual->getValue();
    //Por reflexión, sin la guarda de quién llama (H8), como UnitTest-McpRouteDoor: el «sí» de la persona.
    $confirmado = fn (array $argumentos, UserDataPackage $usuario, array $archivos = []): array => (new \ReflectionMethod(PanelServer::class, 'runConfirmed'))->invoke(null, DocumentsMcp::TOOL_CREATE, $argumentos, $usuario, $archivos);
    $documentos = fn (): array => $database->query('SELECT id, documentName, documentType, folder FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ' . $database->quote("{$prefijo}%"))->fetchAll(\PDO::FETCH_ASSOC);
    $subida = fn (string $ruta, string $nombre): array => ['name' => $nombre, 'type' => 'application/octet-stream', 'tmp_name' => $ruta, 'error' => \UPLOAD_ERR_OK, 'size' => (int) filesize($ruta)];

    $usuarioAntes = get_config('current_user');
    $guardadoAntes = get_config('pcsphp_current_user_stored');
    //[7] El proveedor simulado: una sola vuelta con la llamada de herramienta; nunca uno real.
    $falso = new class {
        /** @var list<array<string,mixed>> */
        public array $turnos = [];
        /** El nombre del tipo que se busca en la respuesta de documents_types; '' sin esa vuelta. */
        public string $tipoBuscado = '';
        /** @var array<string,mixed> */
        public array $alta = [];
        public int $tipoLeido = 0;

        public function factory(): object
        {
            return $this;
        }

        /**
         * @param array<int,array<string,mixed>> $messages
         * @param array<int,array<string,mixed>> $tools
         * @return array<string,mixed>
         */
        public function chatWithTools(array $messages, array $tools, float $temperature = 0.2, int $maxTokens = 800): array
        {
            if ($this->turnos === [] && $this->tipoBuscado !== '') {
                return $this->altaConElTipoLeido($messages);
            }
            return array_shift($this->turnos) ?? ['content' => 'zz-fin', 'toolCalls' => [], 'usage' => 3];
        }

        /**
         * La segunda vuelta: documents_create con el id que devolvió documents_types (el último mensaje de herramienta).
         *
         * @param array<int,array<string,mixed>> $messages
         * @return array<string,mixed>
         */
        private function altaConElTipoLeido(array $messages): array
        {
            $ultimaClave = array_key_last($messages);
            $ultimo = $ultimaClave !== null ? $messages[$ultimaClave] : [];
            $datos = ($ultimo['role'] ?? null) === 'tool' ? json_decode((string) ($ultimo['content'] ?? ''), true) : null;
            foreach (is_array($datos) ? (array) ($datos['items'] ?? []) : [] as $item) {
                if (is_array($item) && ($item['name'] ?? null) === $this->tipoBuscado) {
                    $this->tipoLeido = (int) ($item['id'] ?? 0);
                }
            }
            $this->tipoBuscado = '';
            return ['content' => '', 'toolCalls' => [['id' => 'zz-2', 'name' => DocumentsMcp::TOOL_CREATE, 'arguments' => (string) json_encode($this->alta + ['documentType' => $this->tipoLeido])]], 'usage' => 3];
        }
    };
    $rolesPropiedad = new \ReflectionProperty(Roles::class, 'roles');
    $rolesAntes = $rolesPropiedad->getValue();
    $rutasAntes = get_config('_routes_');
    $sesionPropia = false;
    $guardadoSesiones = (string) ini_get('session.save_path');
    $traduccionAntes = get_config('translationAI');
    $acumulado = GenericContentPseudoMapper::getContentData(GenericContentPseudoMapper::CONTENT_TOKENS_USED);

    try {
        //RETORNO-IGNORADO: si ya existe da false; lo que importa es poder escribir dentro.
        @mkdir("{$temporal}/sesiones", 0700, true);
        $ids = [
            'root' => $crearUsuario('root', UsersModel::TYPE_USER_ROOT),
            'general' => $crearUsuario('general', UsersModel::TYPE_USER_GENERAL),
            'institucional' => $crearUsuario('institucional', UsersModel::TYPE_USER_INSTITUCIONAL),
            'comunicaciones' => $crearUsuario('comunicaciones', UsersModel::TYPE_USER_COMUNICACIONES),
        ];
        $database->prepare('INSERT INTO `' . DocumentTypesMapper::TABLE . '` (documentTypeName, folder, status, createdAt, createdBy, meta) VALUES (?, ?, 1, ?, ?, ?)')
            ->execute(["{$prefijo}-tipo", "{$prefijo}-tipo", $ahora, $ids['root'], json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $tipo = (int) $database->lastInsertId();
        $tipos[] = $tipo;
        //Uno borrado (inactivo), que el listado de tipos no enseña, y otro activo más nuevo, para el orden y el límite.
        $insertarTipo = $database->prepare('INSERT INTO `' . DocumentTypesMapper::TABLE . '` (documentTypeName, folder, status, createdAt, createdBy, meta) VALUES (?, ?, ?, ?, ?, ?)');
        $insertarTipo->execute(["{$prefijo}-tipo-borrado", "{$prefijo}-tipo-borrado", DocumentTypesMapper::STATUS_INACTIVE, $ahora, $ids['root'], json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $tipoBorrado = (int) $database->lastInsertId();
        $tipos[] = $tipoBorrado;
        $insertarTipo->execute(["{$prefijo}-tipo-2", "{$prefijo}-tipo-2", DocumentTypesMapper::STATUS_ACTIVE, $ahora, $ids['root'], json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
        $tipoNuevo = (int) $database->lastInsertId();
        $tipos[] = $tipoNuevo;
        $tipoInexistente = (int) $database->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM `' . DocumentTypesMapper::TABLE . '`')->fetchColumn();

        echoTerminal('[0] El registro');
        $puerta = McpToolRegistry::get(DocumentsMcp::TOOL_CREATE);
        $check($puerta !== null && $puerta->writes() && !$puerta->isDestructive() && $puerta->isRouteDoor() && $puerta->routeDoorProblem() === null, '0a documents_create está registrada, escribe sin borrar y es una puerta válida', (string) $puerta?->routeDoorProblem());
        $check($puerta?->permissionRoute() === DocumentsMcp::ACTION_ROUTE_ADD && $puerta->actionRoute() === DocumentsMcp::ACTION_ROUTE_ADD && $puerta->audiences() === [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL], '0b su permiso y su acción son la ruta del alta; para el asistente y para programas externos (ADR 0102)');
        $campos = array_column($puerta?->fileFields() ?? [], null, 'name');
        $check(array_keys($campos) === ['document', 'documentImage'] && ($campos['document']['required'] ?? null) === true && ($campos['document']['accept'] ?? null) === array_map(fn (string $e): string => ".{$e}", DocumentFileTypes::extensions()) && $puerta?->fileTypes('document') === DocumentFileTypes::validatorTypes() && ($campos['documentImage']['required'] ?? null) === false && $puerta->fileTypes('documentImage') === [\PiecesPHP\Core\Forms\FileValidator::TYPE_JPEG, \PiecesPHP\Core\Forms\FileValidator::TYPE_JPG], '0c pide el documento (obligatorio, con los tipos que admite Documentos) y la imagen (opcional, solo JPEG)', (string) json_encode($puerta?->fileFields()));
        $propias = [DocumentsMcp::TOOL_CREATE, DocumentsMcp::TOOL_TYPES, DocumentsMcp::TOOL_EDIT, DocumentsMcp::TOOL_DELETE];
        $otras = array_filter(McpToolRegistry::all(), fn (McpTool $t): bool => !in_array($t->key(), $propias, true) && (str_starts_with($t->key(), 'documents_') || in_array($t->actionRoute(), [DocumentsMcp::ACTION_ROUTE_ADD, DocumentsMcp::ACTION_ROUTE_EDIT, DocumentsMcp::ACTION_ROUTE_DELETE], true)));
        $check($otras === [], '0d DISCRIMINANTE: ninguna otra herramienta de documentos que el alta, la lectura de tipos, la edición y el borrado', implode(', ', array_keys($otras)));
        $editar = McpToolRegistry::get(DocumentsMcp::TOOL_EDIT);
        $borrar = McpToolRegistry::get(DocumentsMcp::TOOL_DELETE);
        $puertaSinArchivos = fn (?McpTool $t, string $ruta): bool => $t !== null && $t->isDestructive() && $t->isRouteDoor() && $t->routeDoorProblem() === null && $t->actionRoute() === $ruta && $t->permissionRoute() === $ruta && $t->fileFields() === [] && $t->audiences() === [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL];
        $check($puertaSinArchivos($editar, DocumentsMcp::ACTION_ROUTE_EDIT) && $puertaSinArchivos($borrar, DocumentsMcp::ACTION_ROUTE_DELETE), '0d.1 (ADR 0102) documents_edit y documents_delete: puertas destructivas válidas a la edición y al borrado del panel, sin archivos, para el asistente y para programas externos', (string) json_encode([$editar?->routeDoorProblem(), $borrar?->routeDoorProblem()]));
        $lecturaTipos = McpToolRegistry::get(DocumentsMcp::TOOL_TYPES);
        $esquemaTipos = $lecturaTipos?->inputSchema() ?? [];
        $check($lecturaTipos !== null && !$lecturaTipos->writes() && !$lecturaTipos->isRouteDoor() && $lecturaTipos->permissionRoute() === DocumentsMcp::PERMISSION_ROUTE_TYPES && $lecturaTipos->audiences() === [McpTool::AUDIENCE_ASSISTANT, McpTool::AUDIENCE_EXTERNAL] && is_array(get_route_info(DocumentsMcp::PERMISSION_ROUTE_TYPES)), '0e documents_types está registrada, es de lectura, para el asistente y para programas externos, y su permiso es la ruta del listado de tipos, que existe');
        $check(($esquemaTipos['properties']['limit']['minimum'] ?? null) === 1 && ($esquemaTipos['properties']['limit']['maximum'] ?? null) === 100 && ($esquemaTipos['properties']['limit']['default'] ?? null) === 50 && !isset($esquemaTipos['required']), '0f su único argumento es limit, opcional, de 1 a 100 y 50 por omisión', (string) json_encode($esquemaTipos));
        $check(str_contains((string) $puerta?->description(), DocumentsMcp::TOOL_TYPES), '0g la descripción de documents_create dice que el id del tipo sale de documents_types');

        echoTerminal('');
        echoTerminal('[1] El adaptador: el cuerpo del formulario de alta, en cadenas');
        $cuerpo = DocumentsMcp::createBody(['documentName' => "{$prefijo}-a", 'documentType' => $tipo, 'description' => 'zz descripción']);
        $check($cuerpo === ['lang' => $lang, 'documentType' => (string) $tipo, 'documentName' => "{$prefijo}-a", 'description' => 'zz descripción'], '1a nombre, tipo y descripción como cadenas, en el idioma de la acción', (string) json_encode($cuerpo, \JSON_UNESCAPED_UNICODE));
        $cuerpo = DocumentsMcp::createBody(['documentName' => "{$prefijo}-a", 'documentType' => (string) $tipo, 'lang' => $lang]);
        $check($cuerpo === ['lang' => $lang, 'documentType' => (string) $tipo, 'documentName' => "{$prefijo}-a"], '1b con los valores ya en cadenas, lo mismo; sin descripción, no la envía (la acción rechaza la vacía)', (string) json_encode($cuerpo, \JSON_UNESCAPED_UNICODE));
        $cuerpo = DocumentsMcp::createBody(['documentName' => "\u{00A0} \u{3000}", 'documentType' => $tipo, 'description' => "\u{00A0}"]);
        $check(($cuerpo['documentName'] ?? null) === '' && !array_key_exists('description', $cuerpo), '1c DISCRIMINANTE: un nombre sin nada visible va vacío (la acción lo rechaza) y una descripción así no se envía', (string) json_encode($cuerpo, \JSON_UNESCAPED_UNICODE));

        echoTerminal('');
        echoTerminal('[2] El resumen de la tarjeta');
        $resumen = DocumentsMcp::summaryLines(['documentName' => "{$prefijo}-a", 'documentType' => $tipo], new UserDataPackage($ids['root']));
        $esperado = strReplaceTemplate(__(DocumentsMcp::LANG_GROUP, 'Documento «${name}», tipo ${type} (id ${id}), idioma ${lang}.'), ['${name}' => "{$prefijo}-a", '${type}' => "«{$prefijo}-tipo»", '${id}' => (string) $tipo, '${lang}' => $lang]);
        $check($resumen === [$esperado], '2a nombre, tipo por su nombre con su id, e idioma', (string) json_encode($resumen, \JSON_UNESCAPED_UNICODE));
        $check($puerta?->summarizer() === [DocumentsMcp::class, 'summaryLines'], '2.0 la puerta usa ese resumen en su tarjeta (withSummarizer)');
        $filasHtml = $puerta !== null ? Assistant::summary($puerta, ['documentName' => "<b>zz</b>\u{202E}x", 'documentType' => $tipo], new UserDataPackage($ids['root'])) : [];
        $check(count($filasHtml) === 1 && str_contains($filasHtml[0]['value'] ?? '', '«<b>zz</b>x»') && ($filasHtml[0]['markup'] ?? null) === true, '2c el nombre con HTML y una marca de dirección: la tarjeta lo lleva como texto, sin la marca y señalado como marcado (lo escapa la ventana)', (string) json_encode($filasHtml, \JSON_UNESCAPED_UNICODE));
        $resumen = DocumentsMcp::summaryLines(['documentName' => "{$prefijo}-a", 'documentType' => (string) $tipoInexistente, 'description' => str_repeat('d', DocumentsMcp::SUMMARY_DESCRIPTION_CHARS + 5)], new UserDataPackage($ids['root']));
        $check(str_contains($resumen[0] ?? '', __(DocumentsMcp::LANG_GROUP, 'que no existe')) && str_contains($resumen[0] ?? '', "(id {$tipoInexistente})") && ($resumen[1] ?? null) === strReplaceTemplate(__(DocumentsMcp::LANG_GROUP, 'Descripción: ${description}'), ['${description}' => str_repeat('d', DocumentsMcp::SUMMARY_DESCRIPTION_CHARS) . '…']), '2b DISCRIMINANTE: un tipo que no existe lo dice (sin inventar nombre); la descripción, recortada con «…»', (string) json_encode($resumen, \JSON_UNESCAPED_UNICODE));

        echoTerminal('');
        echoTerminal('[3] Quién la ve (c5)');
        $check(Roles::hasPermissions(DocumentsMcp::ACTION_ROUTE_ADD, UsersModel::TYPE_USER_ROOT, true) && Roles::hasPermissions(DocumentsMcp::ACTION_ROUTE_ADD, UsersModel::TYPE_USER_GENERAL, true) && !Roles::hasPermissions(DocumentsMcp::ACTION_ROUTE_ADD, UsersModel::TYPE_USER_INSTITUCIONAL, true) && !Roles::hasPermissions(DocumentsMcp::ACTION_ROUTE_ADD, UsersModel::TYPE_USER_COMUNICACIONES, true), '3.0 CANARIO: root y general tienen el alta; institucional y comunicaciones no');
        $check(in_array(DocumentsMcp::TOOL_CREATE, $nombres($como($ids['root'])), true) && in_array(DocumentsMcp::TOOL_CREATE, $nombres($como($ids['general'])), true), '3a la ven root y general');
        $check(!in_array(DocumentsMcp::TOOL_CREATE, $nombres($como($ids['institucional'])), true) && !in_array(DocumentsMcp::TOOL_CREATE, $nombres($como($ids['comunicaciones'])), true), 'c5 DISCRIMINANTE: institucional y comunicaciones (sin la ruta del alta) no la ven');
        $argumentos = ['documentName' => "{$prefijo}-c5", 'documentType' => $tipo];
        $r = $pedir($como($ids['institucional']), 'tools/call', ['name' => DocumentsMcp::TOOL_CREATE, 'arguments' => $argumentos]);
        $check($r === McpProtocol::unknownTool(1, DocumentsMcp::TOOL_CREATE) && $documentos() === [], 'c5b y tools/call le responde como a una herramienta inexistente, sin crear nada', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $confirmado($argumentos, $como($ids['institucional']));
        $check(($r['ok'] ?? null) === false && ($r['recorded'] ?? null) === false && $documentos() === [], 'c5c con el «sí» tampoco: herramienta desconocida y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

        echoTerminal('');
        echoTerminal('[3b] documents_types: los tipos del listado de tipos del panel');
        $tiposPropios = function (?array $respuesta) use ($prefijo): array {
            $d = json_decode((string) ($respuesta['result']['content'][0]['text'] ?? ''), true);
            $propios = array_values(array_filter(is_array($d) ? (array) ($d['items'] ?? []) : [], fn ($i): bool => is_array($i) && str_starts_with((string) ($i['name'] ?? ''), "{$prefijo}-")));
            return ['datos' => $d, 'propios' => $propios];
        };
        $r = $pedir($como($ids['root']), 'tools/call', ['name' => DocumentsMcp::TOOL_TYPES, 'arguments' => ['limit' => DocumentsMcp::TYPES_LIMIT_MAX]]);
        $vistos = $tiposPropios($r);
        $check(($r['result']['isError'] ?? null) === false && $vistos['propios'] === [['id' => $tipoNuevo, 'name' => "{$prefijo}-tipo-2"], ['id' => $tipo, 'name' => "{$prefijo}-tipo"]] && ($vistos['datos']['lang'] ?? null) === \PiecesPHP\Core\Config::get_lang(), 't1 root ve los tipos activos con su id y su nombre, el más nuevo primero, y el idioma de la respuesta', (string) json_encode($vistos, \JSON_UNESCAPED_UNICODE));
        $check(!in_array($tipoBorrado, array_column((array) ($vistos['datos']['items'] ?? []), 'id'), true), 't2 DISCRIMINANTE: el tipo borrado (inactivo), que el listado de tipos no enseña, tampoco sale', (string) json_encode($vistos['datos'], \JSON_UNESCAPED_UNICODE));
        $r = $pedir($como($ids['root']), 'tools/call', ['name' => DocumentsMcp::TOOL_TYPES, 'arguments' => ['limit' => 1]]);
        $d = json_decode((string) ($r['result']['content'][0]['text'] ?? ''), true);
        $check(is_array($d) && count((array) ($d['items'] ?? [])) === 1 && ($d['total'] ?? null) === 1 && ($d['more'] ?? null) === true, 't3 con limit 1, uno solo, y dice que hay más', (string) json_encode($d, \JSON_UNESCAPED_UNICODE));
        $r = $pedir($como($ids['root']), 'tools/call', ['name' => DocumentsMcp::TOOL_TYPES, 'arguments' => ['limit' => DocumentsMcp::TYPES_LIMIT_MAX + 1]]);
        $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS, 't4 limit por encima de 100 → -32602', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $check(in_array(DocumentsMcp::TOOL_TYPES, $nombres($como($ids['institucional'])), true) && !in_array(DocumentsMcp::TOOL_CREATE, $nombres($como($ids['institucional'])), true), 't5 institucional, con el listado de tipos y sin el alta, ve los tipos y no el alta');
        //Sin la ruta: todos los tipos de fábrica la tienen; se le quita a comunicaciones en el registro de roles de esta prueba.
        $check(Roles::hasPermissions(DocumentsMcp::PERMISSION_ROUTE_TYPES, UsersModel::TYPE_USER_COMUNICACIONES, true) && in_array(DocumentsMcp::TOOL_TYPES, $nombres($como($ids['comunicaciones'])), true), 't6.0 CANARIO: comunicaciones tiene el listado de tipos y ve documents_types');
        $rolesSinTipos = array_map(fn (array $rol): array => $rol['code'] === UsersModel::TYPE_USER_COMUNICACIONES ? array_merge($rol, ['allowed_routes' => array_values(array_diff($rol['allowed_routes'], [DocumentsMcp::PERMISSION_ROUTE_TYPES]))]) : $rol, $rolesAntes);
        $rolesPropiedad->setValue(null, $rolesSinTipos);
        $comunicaciones = $como($ids['comunicaciones']);
        $r = $pedir($comunicaciones, 'tools/call', ['name' => DocumentsMcp::TOOL_TYPES, 'arguments' => []]);
        $check(!Roles::hasPermissions(DocumentsMcp::PERMISSION_ROUTE_TYPES, UsersModel::TYPE_USER_COMUNICACIONES, true) && !in_array(DocumentsMcp::TOOL_TYPES, $nombres($comunicaciones), true) && $r === McpProtocol::unknownTool(1, DocumentsMcp::TOOL_TYPES), 't6 DISCRIMINANTE: sin la ruta del listado de tipos no la ve, y tools/call le responde como a una herramienta inexistente', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $rolesPropiedad->setValue(null, $rolesAntes);
        //Con el módulo de tipos apagado su ruta no existe (y Documentos tampoco se enciende): se quita del inventario.
        $check(!DocumentsRoutes::ENABLE || DocumentTypesRoutes::ENABLE, 't7.0 CANARIO: Documentos solo se enciende con el módulo de tipos (DocumentsRoutes::ENABLE)');
        $rutasSinTipos = $rutasAntes;
        unset($rutasSinTipos[DocumentsMcp::PERMISSION_ROUTE_TYPES]);
        set_config('_routes_', $rutasSinTipos);
        $r = $pedir($como($ids['root']), 'tools/call', ['name' => DocumentsMcp::TOOL_TYPES, 'arguments' => []]);
        $check(!in_array(DocumentsMcp::TOOL_TYPES, $nombres($como($ids['root'])), true) && $r === McpProtocol::unknownTool(1, DocumentsMcp::TOOL_TYPES), 't7 sin la ruta del listado de tipos en el inventario, ni root la ve ni responde', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        set_config('_routes_', $rutasAntes);

        echoTerminal('');
        echoTerminal('[4] El esquema y la confirmación');
        $root = $como($ids['root']);
        $malos = [
            'otro idioma' => $argumentos + ['lang' => $lang === 'en' ? 'es' : 'en'],
            'tipo 0' => ['documentName' => "{$prefijo}-x", 'documentType' => 0],
            'sin nombre' => ['documentType' => $tipo],
            'un argumento de más' => $argumentos + ['document' => 'zz.pdf'],
        ];
        foreach ($malos as $caso => $malo) {
            $r = $pedir($root, 'tools/call', ['name' => DocumentsMcp::TOOL_CREATE, 'arguments' => $malo]);
            $check(($r['error']['code'] ?? null) === McpProtocol::INVALID_PARAMS && $documentos() === [], "4 {$caso}: -32602 y nada creado", (string) json_encode($r['error'] ?? $r, \JSON_UNESCAPED_UNICODE));
        }
        $r = $pedir($root, 'tools/call', ['name' => DocumentsMcp::TOOL_CREATE, 'arguments' => $argumentos + ['lang' => $lang, 'description' => 'zz']]);
        $check(($r['result']['structuredContent']->confirmationRequired ?? null) === true && $documentos() === [], '4a por tools/call (sin el «sí») no crea nada: pide la confirmación', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

        echoTerminal('');
        echoTerminal('[5] Los archivos, en el despachador (c2, c3)');
        //RETORNO-IGNORADO: archivos temporales de la prueba; si fallan, los casos de abajo lo delatan.
        file_put_contents("{$temporal}/zz.pdf", "%PDF-1.4\nzz documento {$prefijo}\n");
        file_put_contents("{$temporal}/zz.php", '<?php echo 1;');
        $r = $confirmado($argumentos, $root);
        $eligeDocumento = McpProtocol::text('Elige el archivo «${label}» antes de confirmar.', ['${label}' => __(DocumentsMcp::LANG_GROUP, 'Documento')]);
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) === $eligeDocumento && $documentos() === [], 'c2 DISCRIMINANTE: con el «sí» y sin archivo → «' . $eligeDocumento . '», sin llegar a la acción, y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $noSeAdmite = McpProtocol::text('El archivo «${label}» no es de un tipo admitido (${accept}).', ['${label}' => __(DocumentsMcp::LANG_GROUP, 'Documento'), '${accept}' => (string) DocumentFileTypes::extensionsText()]);
        $fallosC3 = [];
        foreach (['zz.php', 'zz.phtml', 'zz.php.pdf', '.htaccess'] as $nombre) {
            $r = $confirmado($argumentos, $root, ['document' => $subida("{$temporal}/zz.php", $nombre)]);
            if (($r['ok'] ?? null) !== false || ($r['error'] ?? null) !== $noSeAdmite) {
                $fallosC3[] = "{$nombre}: " . json_encode($r, \JSON_UNESCAPED_UNICODE);
            }
        }
        $check($fallosC3 === [] && $documentos() === [], 'c3 DISCRIMINANTE: un ejecutable (.php, .phtml, .php.pdf, .htaccess) en el documento → «' . $noSeAdmite . '», y nada creado', implode(' | ', $fallosC3));
        $r = $confirmado($argumentos, $root, ['document' => $subida("{$temporal}/zz.pdf", 'zz.pdf')]);
        $check(($r['ok'] ?? null) === false && ($r['error'] ?? null) !== $noSeAdmite && ($r['error'] ?? null) !== $eligeDocumento && $documentos() === [], 'c3.1 CANARIO: un PDF de disco pasa el nombre y el tipo, y solo lo para la subida real (en el terminal)', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));

        echoTerminal('');
        echoTerminal('[6] Por HTTP, con un servidor propio (c1, c4)');
        for ($intento = 0; $intento < 10 && $puerto === 0; $intento++) {
            $sonda = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            if ($sonda === false) {
                continue;
            }
            $nombreSonda = (string) stream_socket_get_name($sonda, false);
            //RETORNO-IGNORADO: la sonda solo servía para que el sistema diera un puerto.
            fclose($sonda);
            $candidato = (int) substr($nombreSonda, (int) strrpos($nombreSonda, ':') + 1);
            if ($candidato > 0 && !in_array($candidato, [1025, 8025], true)) {
                $puerto = $candidato;
            }
        }
        $raiz = rtrim(str_replace('\\', '/', basepath('')), '/');
        //Con ARRAY, sin shell intermedio: proc_terminate() mata al servidor. Sesiones y subidas, de este usuario.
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
        if (!$check($vivo, "6.0 CANARIO: el servidor propio escucha en 127.0.0.1:{$puerto}")) {
            throw new \RuntimeException('Sin servidor propio no hay subida real.');
        }
        $como($ids['root']);
        $rutaAlta = DocumentsController::routeName('actions-add', [], true);
        $rutaAlta = (string) parse_url($rutaAlta, \PHP_URL_PATH);
        $prefijoCli = rtrim((string) parse_url(baseurl(), \PHP_URL_PATH), '/');
        $rutaAlta = '/' . ltrim($prefijoCli !== '' && str_starts_with($rutaAlta, $prefijoCli) ? substr($rutaAlta, strlen($prefijoCli)) : $rutaAlta, '/');
        $imagen = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($imagen);
        //RETORNO-IGNORADO: la imagen de la prueba; si falla, c1 lo delata con su md5.
        file_put_contents("{$temporal}/zz.jpg", (string) ob_get_clean());
        $cabeceraToken = SessionToken::headerName();
        $jwtRoot = UserSessions::issueToken($ids['root']);
        //La verdad de documents_types: el listado de tipos del panel, por HTTP con la sesión de root.
        $rutaTipos = (string) parse_url(DocumentTypesController::routeName('datatables', [], true), \PHP_URL_PATH);
        $rutaTipos = '/' . ltrim($prefijoCli !== '' && str_starts_with($rutaTipos, $prefijoCli) ? substr($rutaTipos, strlen($prefijoCli)) : $rutaTipos, '/');
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => "http://127.0.0.1:{$puerto}{$rutaTipos}?draw=1&start=0&length=100&search[value]=" . rawurlencode($prefijo),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwtRoot}", 'X-Requested-With: XMLHttpRequest'],
        ]);
        $cuerpoListado = curl_exec($handle);
        $cuerpoListado = is_string($cuerpoListado) ? $cuerpoListado : '';
        $enListado = array_values(array_filter(['tipo', 'tipo-2', 'tipo-borrado'], fn (string $sufijo): bool => preg_match('/' . preg_quote("{$prefijo}-{$sufijo}", '/') . '(?![a-z0-9-])/', $cuerpoListado) === 1));
        $deLaHerramienta = array_map(fn (array $i): string => substr((string) $i['name'], strlen("{$prefijo}-")), $tiposPropios($pedir($como($ids['root']), 'tools/call', ['name' => DocumentsMcp::TOOL_TYPES, 'arguments' => []]))['propios']);
        sort($deLaHerramienta);
        $check((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200 && $enListado === ['tipo', 'tipo-2'] && $deLaHerramienta === $enListado, 't8 DISCRIMINANTE: documents_types da los mismos tipos que el listado de tipos del panel (sin el borrado)', (string) json_encode([$enListado, $deLaHerramienta, mb_substr($cuerpoListado, 0, 200)], \JSON_UNESCAPED_UNICODE));
        $alta = function (array $argumentosAlta, array $archivos) use ($puerto, $rutaAlta, $cabeceraToken, $jwtRoot): array {
            $campos = DocumentsMcp::createBody($argumentosAlta);
            foreach ($archivos as $campo => [$ruta, $tipoMime, $nombre]) {
                $campos[$campo] = new \CURLFile($ruta, $tipoMime, $nombre);
            }
            $handle = \Terminal\TestRun::curlInit();
            \Terminal\TestRun::curlSetoptArray($handle, [
                CURLOPT_URL => "http://127.0.0.1:{$puerto}{$rutaAlta}",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwtRoot}", 'X-Requested-With: XMLHttpRequest'],
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $campos,
            ]);
            $body = curl_exec($handle);
            $datos = is_string($body) ? json_decode($body, true) : null;
            return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'success' => is_array($datos) ? ($datos['success'] ?? null) : null, 'message' => is_array($datos) ? ($datos['message'] ?? null) : null, 'values' => is_array($datos) ? ($datos['values'] ?? null) : null, 'body' => is_string($body) ? mb_substr($body, 0, 300) : ''];
        };
        $r = $alta(['documentName' => "{$prefijo}-c4", 'documentType' => $tipoInexistente], ['document' => ["{$temporal}/zz.pdf", 'application/pdf', 'zz.pdf']]);
        $tipoNoExiste = __(DocumentsMcp::LANG_GROUP, 'El tipo de documento no existe o fue eliminado.');
        $check($r['status'] === 200 && $r['success'] === false && $r['message'] === $tipoNoExiste && $documentos() === [], 'c4 DISCRIMINANTE: un tipo que no existe → el mensaje de la acción «' . $tipoNoExiste . '», y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $alta(['documentName' => "{$prefijo}-c2", 'documentType' => $tipo], []);
        $faltaDocumento = sprintf(__(DocumentsMcp::LANG_GROUP, 'Falta un archivo obligatorio: %s.'), __(DocumentsMcp::LANG_GROUP, 'Documento'));
        $check($r['status'] === 200 && $r['success'] === false && $r['message'] === $faltaDocumento && $documentos() === [], 'c2b y en la acción, sin archivo → «' . $faltaDocumento . '», y nada creado', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        $r = $alta(['documentName' => "{$prefijo}-c1", 'documentType' => $tipo, 'description' => 'zz descripción c1'], ['document' => ["{$temporal}/zz.pdf", 'application/pdf', 'zz-c1.pdf'], 'documentImage' => ["{$temporal}/zz.jpg", 'image/jpeg', 'zz-c1.jpg']]);
        $creados = $documentos();
        $fila = $creados[0] ?? [];
        $guardado = isset($fila['id']) ? new DocumentsMapper((int) $fila['id']) : null;
        $rutaDocumento = $guardado !== null ? (string) $guardado->getLangData($lang, 'document', false, '') : '';
        $rutaImagen = $guardado !== null ? (string) $guardado->getLangData($lang, 'documentImage', false, '') : '';
        [$enDiscoDocumento] = $rutaDocumento !== '' ? ProtectedUploads::resolve(append_to_url(basepath(), $rutaDocumento)) : [null];
        [$enDiscoImagen] = $rutaImagen !== '' ? ProtectedUploads::resolve(append_to_url(basepath(), $rutaImagen)) : [null];
        $check($r['status'] === 200 && $r['success'] === true && $r['message'] === __(DocumentsMcp::LANG_GROUP, 'Documento creado.') && count($creados) === 1 && (int) ($fila['documentType'] ?? 0) === $tipo, 'c1 con el documento y la imagen (subida real) → «Documento creado.» y una fila con su tipo', (string) json_encode([$r, $creados], \JSON_UNESCAPED_UNICODE));
        $check(is_string($enDiscoDocumento) && is_file($enDiscoDocumento) && md5_file($enDiscoDocumento) === md5_file("{$temporal}/zz.pdf") && is_string($enDiscoImagen) && is_file($enDiscoImagen) && md5_file($enDiscoImagen) === md5_file("{$temporal}/zz.jpg"), 'c1b DISCRIMINANTE: el documento existe con su archivo y su imagen, idénticos a los subidos (md5)', (string) json_encode([$rutaDocumento, $rutaImagen, $enDiscoDocumento, $enDiscoImagen]));
        $check(isset($fila['id']) && ($r['values']['id'] ?? null) === (int) $fila['id'], 'c1c DISCRIMINANTE (ADR 0102): la respuesta del alta trae el id del documento creado en values.id', (string) json_encode([$r['values'], $fila['id'] ?? null]));
        echoTerminal("      fila creada: id {$fila['id']} · carpeta {$fila['folder']} · " . basename((string) $enDiscoDocumento));

        echoTerminal('');
        echoTerminal('[7] De punta a punta: la tarjeta, la confirmación con el archivo y la fila');
        $rootPaquete = $como($ids['root']);
        $motivoIa = AIGateway::denialReason(Assistant::CAPABILITY, $rootPaquete);
        if ($motivoIa !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m el asistente no está disponible en esta instalación: {$motivoIa}");
        } else {
            //La sesión de la pendiente, en la carpeta del servidor propio: la que leerá la confirmación.
            $sesionId = bin2hex(random_bytes(16));
            //Una sesión que dejara abierta otra suite se guarda antes: cambiar la carpeta o el id con ella abierta avisa.
            if (session_status() === \PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            //RETORNO-IGNORADO: el valor anterior ya se guardó en $guardadoSesiones.
            ini_set('session.save_path', "{$temporal}/sesiones");
            session_id($sesionId);
            $sesionPropia = @session_start();
            Assistant::setAdapterFactoryForTesting([$falso, 'factory']);
            set_config('translationAI', 'zz-proveedor');
            //Primero documents_types; con el id de su respuesta, documents_create.
            $falso->alta = ['documentName' => "{$prefijo}-e2e", 'description' => 'zz descripción de punta a punta'];
            $falso->tipoBuscado = "{$prefijo}-tipo";
            $falso->turnos = [['content' => '', 'toolCalls' => [['id' => 'zz-1', 'name' => DocumentsMcp::TOOL_TYPES, 'arguments' => '{"limit":100}']], 'usage' => 3]];
            $respuesta = Assistant::reply($rootPaquete, 'zz crea el documento');
            $argumentosE2e = $falso->alta + ['documentType' => $falso->tipoLeido];
            $check($falso->tipoLeido === $tipo && in_array(DocumentsMcp::TOOL_TYPES, (array) ($respuesta['toolsUsed'] ?? []), true), 'e0 la primera vuelta lee los tipos con documents_types y la segunda toma de ahí el id del tipo', (string) json_encode([$falso->tipoLeido, $tipo, $respuesta['toolsUsed'] ?? null], \JSON_UNESCAPED_UNICODE));
            $pendiente = is_array($respuesta['pending'] ?? null) ? $respuesta['pending'] : [];
            session_write_close();
            echoTerminal('      tarjeta: ' . json_encode(array_intersect_key($pendiente, array_flip(['tool', 'title', 'effect', 'summary', 'files'])), \JSON_UNESCAPED_UNICODE));
            $valoresTarjeta = array_column((array) ($pendiente['summary'] ?? []), 'value');
            $lineaTarjeta = strReplaceTemplate(__(DocumentsMcp::LANG_GROUP, 'Documento «${name}», tipo ${type} (id ${id}), idioma ${lang}.'), ['${name}' => "{$prefijo}-e2e", '${type}' => "«{$prefijo}-tipo»", '${id}' => (string) $tipo, '${lang}' => $lang]);
            $check($sesionPropia && ($pendiente['tool'] ?? null) === DocumentsMcp::TOOL_CREATE && ($pendiente['effect'] ?? null) === McpTool::EFFECT_WRITE && array_column((array) ($pendiente['files'] ?? []), 'name') === ['document', 'documentImage'] && is_file("{$temporal}/sesiones/sess_{$sesionId}"), 'e1 la llamada simulada deja la tarjeta: documents_create, write, pide documento e imagen; la pendiente queda en la sesión', (string) json_encode([$sesionPropia, $respuesta['error'] ?? null], \JSON_UNESCAPED_UNICODE));
            $check($valoresTarjeta === [$lineaTarjeta, strReplaceTemplate(__(DocumentsMcp::LANG_GROUP, 'Descripción: ${description}'), ['${description}' => 'zz descripción de punta a punta'])] && array_unique(array_column((array) ($pendiente['summary'] ?? []), 'label')) === [''], 'e1b DISCRIMINANTE: la tarjeta dice qué se crea con el resumen propio (nombre, el tipo por su nombre, idioma y la descripción), no las filas genéricas', (string) json_encode($valoresTarjeta, \JSON_UNESCAPED_UNICODE));
            $filasE2e = fn (): int => (int) $database->query('SELECT COUNT(*) FROM `' . DocumentsMapper::TABLE . '` WHERE documentName = ' . $database->quote("{$prefijo}-e2e"))->fetchColumn();
            $antesE2e = $filasE2e();
            $rutaConfirmar = (string) parse_url(\PiecesPHP\Mcp\Controllers\McpController::routeName('assistant-confirm', [], true), \PHP_URL_PATH);
            $rutaConfirmar = '/' . ltrim($prefijoCli !== '' && str_starts_with($rutaConfirmar, $prefijoCli) ? substr($rutaConfirmar, strlen($prefijoCli)) : $rutaConfirmar, '/');
            $confirmarHttp = function (array $archivos) use ($puerto, $rutaConfirmar, $cabeceraToken, $jwtRoot, $sesionId, $pendiente, $argumentosE2e): array {
                $campos = ['token' => (string) ($pendiente['token'] ?? ''), 'decision' => 'yes', 'tool' => DocumentsMcp::TOOL_CREATE, 'arguments' => (string) json_encode($argumentosE2e)];
                foreach ($archivos as $campo => [$ruta, $tipoMime, $nombre]) {
                    $campos[$campo] = new \CURLFile($ruta, $tipoMime, $nombre);
                }
                $handle = \Terminal\TestRun::curlInit();
                \Terminal\TestRun::curlSetoptArray($handle, [
                    CURLOPT_URL => "http://127.0.0.1:{$puerto}{$rutaConfirmar}",
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_TIMEOUT => 60,
                    CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwtRoot}", 'Cookie: ' . session_name() . "={$sesionId}"],
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $campos,
                ]);
                $body = curl_exec($handle);
                return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'json' => is_string($body) ? json_decode($body, true) : null, 'body' => is_string($body) ? mb_substr($body, 0, 300) : ''];
            };
            //RETORNO-IGNORADO: el documento de la prueba; si falla, e2 lo delata con su md5.
            file_put_contents("{$temporal}/zz-e2e.pdf", "%PDF-1.4\nzz de punta a punta {$prefijo}\n");
            $r = $confirmarHttp(['document' => ["{$temporal}/zz-e2e.pdf", 'application/pdf', 'zz-e2e.pdf'], 'documentImage' => ["{$temporal}/zz.jpg", 'image/jpeg', 'zz-e2e.jpg']]);
            $despuesE2e = $filasE2e();
            $filaE2e = $database->query('SELECT id, documentType, folder FROM `' . DocumentsMapper::TABLE . '` WHERE documentName = ' . $database->quote("{$prefijo}-e2e"))->fetch(\PDO::FETCH_ASSOC);
            $guardadoE2e = is_array($filaE2e) ? new DocumentsMapper((int) $filaE2e['id']) : null;
            $rutaE2e = $guardadoE2e !== null ? (string) $guardadoE2e->getLangData($lang, 'document', false, '') : '';
            [$enDiscoE2e] = $rutaE2e !== '' ? ProtectedUploads::resolve(append_to_url(basepath(), $rutaE2e)) : [null];
            echoTerminal("      filas antes {$antesE2e} · después {$despuesE2e} · respuesta HTTP {$r['status']} " . json_encode($r['json'], \JSON_UNESCAPED_UNICODE));
            $check($r['status'] === 200 && ($r['json']['ok'] ?? null) === true && ($r['json']['answer'] ?? null) === __(DocumentsMcp::LANG_GROUP, 'Documento creado.') && $antesE2e === 0 && $despuesE2e === 1 && (int) ($filaE2e['documentType'] ?? 0) === $tipo, 'e2 DISCRIMINANTE: el «sí» con el archivo, por la ruta de confirmación → «Documento creado.» y la fila pasa de 0 a 1, con su tipo', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
            $check(is_string($enDiscoE2e) && md5_file($enDiscoE2e) === md5_file("{$temporal}/zz-e2e.pdf") && $guardadoE2e !== null && $guardadoE2e->getLangData($lang, 'description', false, '') === 'zz descripción de punta a punta', 'e3 el archivo guardado es el subido (md5) y la descripción, la propuesta', (string) json_encode([$rutaE2e, $enDiscoE2e]));
            $r = $confirmarHttp(['document' => ["{$temporal}/zz-e2e.pdf", 'application/pdf', 'zz-e2e.pdf']]);
            $check(($r['json']['ok'] ?? null) === false && ($r['json']['error'] ?? null) === McpProtocol::text('Esta confirmación ya no vale. Vuelve a pedirlo.') && $filasE2e() === 1, 'e4 el mismo testigo otra vez → «ya no vale» y sigue habiendo una fila', (string) json_encode($r, \JSON_UNESCAPED_UNICODE));
        }
    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        set_config('current_user', $usuarioAntes);
        set_config('pcsphp_current_user_stored', $guardadoAntes);
        getLoggedFrameworkUser(true);
        $rolActual->setValue(null, $rolAntes);
        $rolesPropiedad->setValue(null, $rolesAntes);
        set_config('_routes_', $rutasAntes);
        Assistant::setAdapterFactoryForTesting(null);
        set_config('translationAI', $traduccionAntes);
        if ($sesionPropia) {
            //RETORNO-IGNORADO: abre otra vez la sesión de la prueba solo para destruirla; z2 mira que no quede.
            @session_start();
            session_destroy();
        }
        //RETORNO-IGNORADO: se repone el valor de antes.
        ini_set('session.save_path', $guardadoSesiones);
        echoTerminal('');
        echoTerminal('[z] Limpieza');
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
        $carpetasSubidas = [];
        try {
            //Por familia de prefijo: barre también lo que dejara una corrida anterior cortada.
            $filasDocumentos = $database->query('SELECT id, folder FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ' . $database->quote("{$familia}%"))->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($filasDocumentos as $filaDocumento) {
                $carpeta = (string) $filaDocumento['folder'];
                if ($carpeta !== '' && preg_match('/^[a-z0-9]+$/', $carpeta) === 1) {
                    $carpetasSubidas[] = append_to_path_system(append_to_path_system((string) get_config('upload_dir'), DocumentsController::UPLOAD_DIR), $carpeta);
                }
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([DocumentsMapper::TABLE, (string) $filaDocumento['id']]);
                $database->prepare('DELETE FROM `' . DocumentsMapper::TABLE . '` WHERE id = ?')->execute([(int) $filaDocumento['id']]);
            }
            foreach ($database->query('SELECT id FROM `' . DocumentTypesMapper::TABLE . '` WHERE documentTypeName LIKE ' . $database->quote("{$familia}%"))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $tipos[] = (int) $id;
            }
            foreach (array_unique($tipos) as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([DocumentTypesMapper::TABLE, (string) $id]);
                $database->prepare('DELETE FROM `' . DocumentTypesMapper::TABLE . '` WHERE id = ?')->execute([$id]);
            }
            foreach ($database->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$familia}%"))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $usuarios[] = (int) $id;
            }
            $usuarios = array_values(array_unique($usuarios));
            if ($usuarios !== []) {
                $marcas = implode(', ', array_fill(0, count($usuarios), '?'));
                $database->prepare('DELETE FROM `' . LogsMapper::TABLE . "` WHERE createdBy IN ({$marcas}) OR (id > ? AND textMessageVariables LIKE ?)")->execute(array_merge($usuarios, [$maxLog, '%' . $familia . '%']));
            }
            foreach ($usuarios as $id) {
                $database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?')->execute([UsersModel::TABLE, (string) $id]);
                //issueToken() abre una sesión por usuario, y la tabla no tiene clave foránea que la arrastre.
                $database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$id]);
                $database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$id]);
            }
            $database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE username LIKE ?')->execute(["{$familia}%"]);
            $database->prepare('DELETE FROM `' . AIUsageMapper::TABLE . '` WHERE capability = ? AND provider = ?')->execute([Assistant::CAPABILITY, 'zz-proveedor']);
            GenericContentPseudoMapper::setContentData(GenericContentPseudoMapper::CONTENT_TOKENS_USED, $acumulado);
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        foreach (array_merge($carpetasSubidas, ["{$temporal}/sesiones", $temporal]) as $carpeta) {
            foreach ((array) glob("{$carpeta}/{,.}*", \GLOB_BRACE) as $resto) {
                //RETORNO-IGNORADO: lo comprueba z2.
                if (is_string($resto) && is_file($resto)) { unlink($resto); }
            }
            if (is_dir($carpeta)) {
                //RETORNO-IGNORADO: lo comprueba z2.
                @rmdir($carpeta);
            }
        }
        $restos = (int) $database->query('SELECT COUNT(*) FROM `' . DocumentsMapper::TABLE . '` WHERE documentName LIKE ' . $database->quote("{$familia}%"))->fetchColumn();
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . DocumentTypesMapper::TABLE . '` WHERE documentTypeName LIKE ' . $database->quote("{$familia}%"))->fetchColumn();
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$familia}%"))->fetchColumn();
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . LogsMapper::TABLE . '` WHERE id > ' . $maxLog . ' AND textMessageVariables LIKE ' . $database->quote("%{$familia}%"))->fetchColumn();
        foreach ($usuarios as $id) {
            $restos += (int) $database->query('SELECT COUNT(*) FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ' . (int) $id)->fetchColumn();
        }
        $restos += (int) $database->query('SELECT COUNT(*) FROM `' . AIUsageMapper::TABLE . '` WHERE capability = ' . $database->quote(Assistant::CAPABILITY) . ' AND provider = ' . $database->quote('zz-proveedor'))->fetchColumn();
        $check($restos === 0 && GenericContentPseudoMapper::getContentData(GenericContentPseudoMapper::CONTENT_TOKENS_USED) == $acumulado, 'z1 no queda ninguna fila de la prueba (sesiones y consumo zz-proveedor incluidos) y el acumulado de la IA está como estaba', "quedan {$restos}");
        $quedanCarpetas = array_filter(array_merge($carpetasSubidas, [$temporal]), 'is_dir');
        $check($quedanCarpetas === [], 'z2 no quedan los archivos subidos ni el temporal de la prueba', implode(', ', $quedanCarpetas));
        $sigue = $puerto > 0 ? @fsockopen('127.0.0.1', $puerto, $errno, $errstr, 0.5) : false;
        $check($sigue === false, "z3 nada queda escuchando en 127.0.0.1:{$puerto}");
    }

    return $balance();

})->setDescription('ADR 0097: documents_create es una puerta al alta de documentos, solo para quien la tiene; sin el «sí» no crea; sin documento, con un ejecutable o con un tipo que no existe no crea; con el archivo (subida real a un servidor php -S propio) crea el documento con sus archivos idénticos. documents_types da los tipos del listado de tipos del panel, solo a quien lo tiene, y su id es el que usa el alta. documents_edit y documents_delete son puertas sin archivos a la edición y al borrado; las cuatro sirven también a programas externos (ADR 0102), y el alta devuelve el id en values.id.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES, CliActions::EFFECT_NETWORK])->register();
