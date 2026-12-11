<?php

//«Otros problemas» sin destino (H656): el aviso, la pestaña de Registros y los textos del formulario. Opciones solo en
//memoria; crea y borra tres usuarios zz-agente-opl- y sus filas de pcsphp_tickets_log. No envía ningún correo.
//@areas nucleo
//@areas src/app/classes/EventsLog/
//@areas src/app/classes/Organizations/
//@areas src/app/classes/PiecesPHP/Logs/
//@areas src/app/classes/PiecesPHP/SystemStatus/

use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Logs\LogTabRegistry;
use PiecesPHP\SystemStatus\SystemAlert;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\OtherProblemsLogController;
use PiecesPHP\UserSystem\Controllers\UserProblemsController;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\TicketsLogModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserSystemFeaturesLang;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/other-problems-log', function ($args) {

    echoTerminal("\e[33m[TEST:OtherProblemsLog] «Otros problemas»: el aviso sin destino, la pestaña de Registros y los textos\e[39m");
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
    $describir = fn($valor): string => json_encode($valor, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';

    $database = (new BaseModel())->getDatabase();
    if (!$check($database !== null, 'e0 hay conexión a la base')) {
        return $balance();
    }

    //Idempotente: en el terminal el módulo puede no haber registrado todavía su aviso.
    OtherProblemsLogController::registerAlert();
    $alerta = SystemAlertRegistry::get(OtherProblemsLogController::ALERT_NO_DESTINATION);
    $check($alerta !== null, 'banco: el aviso other-problems-no-destination está registrado');
    if ($alerta === null) {
        return $balance();
    }

    $marca = bin2hex(random_bytes(3));
    $prefijo = "zz-agente-opl-{$marca}";
    $marcaComun = 'zz-agente-opl-';
    $ip = '198.51.100.140';
    $tablaUsuarios = UsersModel::TABLE;
    $tablaTickets = (new TicketsLogModel())->getModel()->getTable();
    $tablaIntentos = LoginAttemptsModel::TABLE;
    $opciones = ['osTicketAPI', 'osTicketAPIKey', 'other_problems_recipients'];
    $antes = [];
    foreach ($opciones as $nombre) {
        $antes[$nombre] = get_config($nombre);
    }
    $poner = function (string $api, string $clave, $destinatarios): void {
        set_config('osTicketAPI', $api);
        set_config('osTicketAPIKey', $clave);
        set_config('other_problems_recipients', $destinatarios);
    };
    $usuarios = [];

    $limpiar = function () use ($database, $tablaUsuarios, $tablaTickets, $tablaIntentos, $marcaComun, $ip): array {
        $patron = "{$marcaComun}%";
        $borradas = [];
        $ids = $database->prepare("SELECT id FROM `{$tablaUsuarios}` WHERE username LIKE ?");
        $ids->execute([$patron]);
        $ids = array_map('intval', $ids->fetchAll(\PDO::FETCH_COLUMN));
        $ejecutar = function (string $sql, array $valores) use ($database): int {
            $statement = $database->prepare($sql);
            $statement->execute($valores);
            return $statement->rowCount();
        };
        $borradas['tickets'] = $ejecutar("DELETE FROM `{$tablaTickets}` WHERE email LIKE ?", [$patron]);
        $borradas['intentos'] = $ejecutar("DELETE FROM `{$tablaIntentos}` WHERE ip = ? OR usernameAttempt LIKE ?", [$ip, $patron]);
        foreach ($ids as $id) {
            $borradas['intentos'] += $ejecutar("DELETE FROM `{$tablaIntentos}` WHERE userID = ?", [$id]);
            $borradas['sesiones'] = ($borradas['sesiones'] ?? 0) + $ejecutar('DELETE FROM `' . UserSessions::TABLE . '` WHERE userID = ?', [$id]);
            $borradas['registro'] = ($borradas['registro'] ?? 0) + $ejecutar('DELETE FROM `' . LogsMapper::TABLE . '` WHERE createdBy = ? OR (referenceSource = ? AND referenceValue = ?)', [$id, $tablaUsuarios, (string) $id]);
            $borradas['aprobaciones'] = ($borradas['aprobaciones'] ?? 0) + $ejecutar('DELETE FROM `system_approvals_elements` WHERE referenceTable = ? AND referenceValue = ?', [$tablaUsuarios, (string) $id]);
            $borradas['perfiles'] = ($borradas['perfiles'] ?? 0) + $ejecutar('DELETE FROM `user_system_profile` WHERE belongsTo = ?', [$id]);
            $borradas['usuarios'] = ($borradas['usuarios'] ?? 0) + $ejecutar("DELETE FROM `{$tablaUsuarios}` WHERE id = ?", [$id]);
        }
        return array_filter($borradas);
    };
    $restosPrevios = $limpiar();
    if ($restosPrevios !== []) {
        echoTerminal('[0] Restos de una pasada anterior, borrados al empezar: ' . $describir($restosPrevios));
    }

    try {
        //─── a · El aviso ───────────────────────────────────────────────────────────────────────────
        echoTerminal('[a] El aviso other-problems-no-destination');
        $check($alerta->severity() === SystemAlert::SEVERITY_WARNING && $alerta->audience() === [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL]
            && $alerta->isDismissible() && $alerta->showAsNag() && $alerta->fixRoute() === 'configurations-integrations-osticket',
            'a1 warning, root y administración general, ocultable, flotante y con el arreglo en Integraciones › OsTicket');
        $poner('', '', []);
        $check(SystemAlertRegistry::isActive($alerta), 'a2 DISCRIMINANTE: sin osTicket y sin destinatarios, el aviso está activo');
        $check(str_contains($alerta->message(), 'other_problems_recipients') && str_contains($alerta->message(), __(UserSystemFeaturesLang::LANG_GROUP, 'Otros problemas')), 'a3 el mensaje nombra la opción de config.php y la pestaña de Registros', $alerta->message());
        $poner('https://zz-osticket.example.invalid/api/tickets.json', 'zz-clave', []);
        $check(!SystemAlertRegistry::isActive($alerta), 'a4 DISCRIMINANTE: con osTicket configurado (dirección y clave), inactivo');
        $poner('https://zz-osticket.example.invalid/api/tickets.json', '', []);
        $check(SystemAlertRegistry::isActive($alerta), 'a5 osTicket sin clave no envía: el aviso sigue activo');
        $poner('', '', ['zz-prueba-opl@mailinator.com']);
        $check(!SystemAlertRegistry::isActive($alerta), 'a6 DISCRIMINANTE: con un destinatario válido, inactivo');
        $poner('', '', ['zz-prueba-opl@mailinator.com', 'no-es-un-correo']);
        $check(SystemAlertRegistry::isActive($alerta), 'a7 un destinatario inválido deja la lista vacía (otherProblemsRecipients() falla cerrado): activo');
        $poner('', '', 'zz-prueba-opl@mailinator.com');
        $check(SystemAlertRegistry::isActive($alerta), 'a8 una cadena en vez de una lista cuenta como vacía: activo');

        //─── t · Los textos del formulario ──────────────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[t] Los textos del formulario');
        $enviado = __(UserSystemFeaturesLang::LANG_GROUP, 'Recibimos tu mensaje. Te responderemos al correo que indicaste.');
        $guardado = __(UserSystemFeaturesLang::LANG_GROUP, 'Recibimos tu mensaje. Si no te respondemos pronto, escríbenos por otro medio.');
        $fallo = __(UserProblemsController::LANG_GROUP, 'No se ha podido enviar el mensaje, intente más tarde.');
        $check(UserProblemsController::otherProblemsResponse(true, true) === ['success' => true, 'message' => $enviado]
            && UserProblemsController::otherProblemsResponse(true, false) === ['success' => true, 'message' => $enviado],
            't1 enviado por osTicket o por correo: «Recibimos tu mensaje. Te responderemos…», con success (también si no se guardó)');
        $check(UserProblemsController::otherProblemsResponse(false, true) === ['success' => true, 'message' => $guardado],
            't2 DISCRIMINANTE: guardado sin enviar: «Si no te respondemos pronto…», con success');
        $check(UserProblemsController::otherProblemsResponse(false, false) === ['success' => false, 'message' => $fallo],
            't3 sin enviar ni guardar: el de siempre, sin success');

        //De punta a punta, sin destino: no envía nada, guarda la fila y lo dice.
        $poner('', '', []);
        $_SERVER['REMOTE_ADDR'] = $ip;
        $request = new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-otros'), new Headers(), [], [], (new StreamFactory())->createStream(''));
        $request = $request->withParsedBody(['name' => 'Zz', 'email' => "{$prefijo}-e2e@example.invalid", 'message' => 'zz-agente-opl: sin destino']);
        $respuesta = $request instanceof RequestRoute ? (new UserProblemsController())->sendMailOtherProblems($request, new ResponseRoute()) : null;
        $cuerpo = $respuesta !== null ? json_decode((string) $respuesta->getBody(), true) : null;
        $cuerpo = is_array($cuerpo) ? $cuerpo : [];
        $filas = $database->prepare("SELECT COUNT(*) FROM `{$tablaTickets}` WHERE email = ? AND type = ?");
        $filas->execute(["{$prefijo}-e2e@example.invalid", __(UserProblemsController::LANG_GROUP, UserProblemsController::OTHER_PROBLEMS_LOG_TYPE)]);
        $check(($cuerpo['success'] ?? null) === true && ($cuerpo['send_mail'] ?? null) === false && ($cuerpo['message'] ?? null) === $guardado && (int) $filas->fetchColumn() === 1,
            't4 DISCRIMINANTE: sin destino, el formulario responde success, send_mail falso (la verdad) y el texto de guardado, y deja su fila', $describir($cuerpo));

        //─── j · Los dos formularios leen success ───────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[j] Los formularios tratan «guardado sin enviar» como recibido');
        $leer = fn(string $relativa): string => (string) @file_get_contents(basepath("app/classes/PiecesPHP/UserSystem/Statics/js/{$relativa}"));
        $ventana = $leer('user-problem-list.js');
        $pantalla = $leer('other-problems.js');
        $check(preg_match('/if \(res\.send_mail\) \{.*?\} else if \(res\.success === true\) \{\s*(?:\/\/[^\n]*\s*)?supportForm\.get\(0\)\.reset\(\)\s*userProblemModal\.modal\("hide"\)\s*successMessage\(res\.message,[^\n]*\s*\} else \{\s*openNotice\(res\.error, res\.message\)/s', $ventana) === 1,
            'j1 DISCRIMINANTE: la ventana de acceso, con success y sin send_mail, vacía el formulario y avisa con éxito; sin success, el error de siempre');
        $check(preg_match('/if \(res\.send_mail === true\) \{.*?\} else if \(res\.success === true\) \{\s*(?:\/\/[^\n]*\s*)?messageBox\.text\(res\.message\)\s*form\[0\]\.reset\(\)\s*\} else \{\s*messageBox\.html\(res\.message\)/s', $pantalla) === 1,
            'j2 DISCRIMINANTE: la pantalla aparte, con success y sin send_mail, pone el texto del servidor y vacía el formulario');
        $check(preg_match('/dataTableServerProccesing\([^;]*exportButton:\s*false/', $leer('other-problems-log.js')) === 1,
            'j3 DISCRIMINANTE: la pestaña no ofrece exportar lo que escribe un anónimo');

        //─── p · La pestaña ─────────────────────────────────────────────────────────────────────────
        echoTerminal(' ');
        echoTerminal('[p] La pestaña Registros › Otros problemas');
        $pestana = LogTabRegistry::get(OtherProblemsLogController::TAB);
        $check($pestana !== null && $pestana->permissionRoute() === 'other-problems-log-datatables', 'p0 la pestaña está registrada y su permiso es el de su ruta de datos');
        $check(Roles::hasPermissions('other-problems-log-datatables', UsersModel::TYPE_USER_ROOT, true) && Roles::hasPermissions('other-problems-log-datatables', UsersModel::TYPE_USER_ADMIN_GRAL, true)
            && !Roles::hasPermissions('other-problems-log-datatables', UsersModel::TYPE_USER_ADMIN_ORG, true) && !Roles::hasPermissions('other-problems-log-datatables', UsersModel::TYPE_USER_GENERAL, true),
            'p1 la ruta de datos: root y administración general, nadie más');

        $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
        $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        if ($base === '') {
            $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
            $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
        }
        $base = rtrim($base, '/');
        if ($check($base !== '', 'p2 PRE: hay una base HTTP para pedir', $base)) {
            $crear = function (string $sufijo, int $tipo) use ($prefijo, &$usuarios): int {
                $u = new UsersModel();
                $u->username = "{$prefijo}-{$sufijo}";
                $u->email = "{$prefijo}-{$sufijo}@example.invalid";
                $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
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
                $usuarios[$sufijo] = (int) $u->id;
                return (int) $u->id;
            };
            $sesion = function (int $userID): string {
                $sid = UserSessions::open($userID);
                return SessionToken::generateToken(['id' => $userID, 'sid' => $sid], null, SessionToken::DURATION_MAX, false);
            };
            $cabeceraToken = SessionToken::headerName();
            $url = get_route('other-problems-log-datatables', [], true);
            $ruta = is_string($url) && $url !== '' ? '/' . ltrim(str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url, '/') : '';
            $pedir = function (string $jwt) use ($base, $ruta, $cabeceraToken): array {
                $handle = \Terminal\TestRun::curlInit();
                \Terminal\TestRun::curlSetoptArray($handle, [
                    CURLOPT_URL => $base . $ruta . '?' . http_build_query(['draw' => 1, 'start' => 0, 'length' => 5000]),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_TIMEOUT => 60,
                    CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', "{$cabeceraToken}: {$jwt}"],
                ]);
                $body = curl_exec($handle);
                $body = is_string($body) ? $body : '';
                return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'json' => json_decode($body, true)];
            };
            $insertar = $database->prepare("INSERT INTO `{$tablaTickets}` (name, email, message, type, information, created) VALUES (?, ?, ?, ?, ?, ?)");
            $plantar = function (string $sufijo, string $mensaje, string $tipo, bool $enviado, string $creado) use ($insertar, $prefijo, $ip): string {
                $correo = "{$prefijo}-{$sufijo}@example.invalid";
                $insertar->execute(['Zz Fila', $correo, $mensaje, $tipo, json_encode(['email_sended' => $enviado, 'ip' => $ip], JSON_THROW_ON_ERROR), $creado]);
                return $correo;
            };
            $correoVieja = $plantar('vieja', '<b>zz</b> mensaje viejo', UserProblemsController::OTHER_PROBLEMS_LOG_TYPE, false, date('Y-m-d H:i:s', time() - 7200));
            $correoNueva = $plantar('nueva', str_repeat('zz largo ', 40), UserProblemsController::OTHER_PROBLEMS_LOG_TYPE, true, date('Y-m-d H:i:s', time() - 60));
            $correoIngles = $plantar('ingles', 'zz in english', 'Other inconveniences (osTicket).', false, date('Y-m-d H:i:s', time() - 3600));
            $correoOtroTipo = $plantar('otro-tipo', 'zz no es de otros problemas', 'Solicitud de desbloqueo de usuario.', false, date('Y-m-d H:i:s', time() - 30));

            $jwtRoot = $sesion($crear('root', UsersModel::TYPE_USER_ROOT));
            $jwtGral = $sesion($crear('gral', UsersModel::TYPE_USER_ADMIN_GRAL));
            $jwtGeneral = $sesion($crear('general', UsersModel::TYPE_USER_GENERAL));
            sleep(1);

            $deRoot = $pedir($jwtRoot);
            $filasRoot = is_array($deRoot['json']['data'] ?? null) ? $deRoot['json']['data'] : [];
            $porCorreo = [];
            $orden = [];
            foreach ($filasRoot as $fila) {
                $correo = html_entity_decode((string) ($fila[2] ?? ''), \ENT_QUOTES | \ENT_HTML5);
                if (str_starts_with($correo, $prefijo)) {
                    $porCorreo[$correo] = $fila;
                    $orden[] = $correo;
                }
            }
            $check($deRoot['status'] === 200 && isset($porCorreo[$correoVieja]), 'p3 DISCRIMINANTE: root ve la fila zz- de otros problemas', $deRoot['status'] . ' ' . mb_substr($deRoot['body'], 0, 200));
            $vieja = $porCorreo[$correoVieja] ?? [];
            $check(count($vieja) === 6 && str_contains((string) ($vieja[3] ?? ''), '&lt;b&gt;zz&lt;/b&gt;') && !str_contains((string) ($vieja[3] ?? ''), '<b>zz</b>'),
                'p4 DISCRIMINANTE: seis columnas y el mensaje sale escapado: <b>zz</b> como texto', $describir($vieja));
            $check(str_contains((string) ($vieja[4] ?? ''), __(UserSystemFeaturesLang::LANG_GROUP, 'Sin enviar')) && ($vieja[5] ?? null) === $ip
                && str_contains((string) (($porCorreo[$correoNueva] ?? [])[4] ?? ''), __(UserSystemFeaturesLang::LANG_GROUP, 'Enviado')),
                'p5 la columna de envío sale de email_sended y la IP de information');
            $check(str_contains((string) (($porCorreo[$correoNueva] ?? [])[3] ?? ''), '<details'), 'p6 un mensaje largo sale recortado, con «Ver más»');
            $check(isset($porCorreo[$correoIngles]) && !isset($porCorreo[$correoOtroTipo]), 'p7 DISCRIMINANTE: lista la fila guardada en inglés y no la de otro tipo del mismo registro');
            $check(array_search($correoNueva, $orden, true) !== false && array_search($correoVieja, $orden, true) !== false && array_search($correoNueva, $orden, true) < array_search($correoVieja, $orden, true),
                'p8 de lo más nuevo a lo más viejo', $describir($orden));
            $deGral = $pedir($jwtGral);
            $check($deGral['status'] === 200 && str_contains($deGral['body'], 'mensaje viejo'), 'p9 administración general también la ve', (string) $deGral['status']);
            $deGeneral = $pedir($jwtGeneral);
            $check($deGeneral['status'] === 403 && !str_contains($deGeneral['body'], 'mensaje viejo'), 'p10 DISCRIMINANTE: un usuario general recibe 403 y nada de la tabla', (string) $deGeneral['status']);
        }
    } catch (\Throwable $e) {
        $check(false, 'sin excepciones', get_class($e) . ': ' . $e->getMessage());
    } finally {
        foreach ($antes as $nombre => $valor) {
            set_config($nombre, $valor === false ? null : $valor);
        }
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        $borradas = $limpiar();
        echoTerminal('   borradas: ' . $describir($borradas));
    }

    $sinReponer = array_filter($antes, fn($valor, string $nombre): bool => get_config($nombre) !== $valor, \ARRAY_FILTER_USE_BOTH);
    $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaTickets}` WHERE email LIKE '{$marcaComun}%'")->fetchColumn();
    $quedan += (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE '{$marcaComun}%'")->fetchColumn();
    $quedan += (int) $database->query("SELECT COUNT(*) FROM `{$tablaIntentos}` WHERE ip = '{$ip}'")->fetchColumn();
    $check($sinReponer === [] && $quedan === 0, 'z1 las opciones vuelven a su valor y no queda ningún usuario, fila ni intento de la prueba', implode(',', array_keys($sinReponer)) . " quedan {$quedan}");

    return $balance();
})->setDescription('«Otros problemas» sin destino (H656): el aviso activo sin osTicket ni destinatarios e inactivo con cualquiera de los dos; los tres textos del formulario y, sin destino, success con send_mail falso y la fila guardada; la pestaña de Registros lista sus filas (también las guardadas en otro idioma, no las de otro tipo), escapa el mensaje, ordena de lo nuevo a lo viejo, y un usuario general recibe 403. Opciones solo en memoria; crea y borra tres usuarios zz-agente-opl- y sus filas; no envía correo.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_SESSIONS])->register();
