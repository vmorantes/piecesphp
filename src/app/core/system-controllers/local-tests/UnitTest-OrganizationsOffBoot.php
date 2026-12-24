<?php

//H381: apagado Organizaciones, nada de esto lee su tabla, tapada en esta conexión por una temporal; c4 prueba que encendido
//sí la leería. index.php no corre en proceso: su guarda se mira en el código (1k).
//@areas src/app/classes/Organizations/
//@areas src/app/classes/API/
//@areas src/app/classes/SystemApprovals/
//@areas src/app/classes/Directory/
//@areas src/app/classes/DataImportExportUtility/
//@areas src/app/classes/ReportsManage/
//@requires-config type:2

use API\Controllers\APIController;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use Organizations\Seeds\OrganizationsSeeder;
use PiecesPHP\Core\BaseHashEncryption;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\AppSessionRenewal;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\Seeds\UsersSeeder;
use PiecesPHP\UserSystem\UserDataPackage;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use Terminal\ConfigConditions;
use Terminal\Seeding\SeedPlanner;

CliActions::make('unit-tests:core/organizations-off-boot', function ($args) {

    echoTerminal("\e[33m[TEST:organizations-off-boot] Con Organizaciones apagado, sesión, acceso, vistas de usuarios, alta y siembra no leen su tabla\e[39m");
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
    $sinError = function (callable $paso) {
        try {
            return ['ok' => true, 'valor' => $paso(), 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'valor' => null, 'error' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200)];
        }
    };

    $database = (new BaseModel())->getDatabase();
    $pdoUsuarios = UsersModel::model()->getDatabase();
    $pdoOrganizaciones = OrganizationMapper::model()->getDatabase();
    if (!$check($database !== null && $pdoUsuarios !== null && $pdoOrganizaciones !== null, 'c1 hay conexión a la base')) {
        return $balance();
    }
    $conexion = fn ($pdo): int => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    //La temporal solo tapa en su conexión: los mapeadores y esta prueba tienen que compartirla.
    if (!$check($conexion($database) === $conexion($pdoUsuarios) && $conexion($database) === $conexion($pdoOrganizaciones), 'c2 CANARIO: los usuarios, las organizaciones y la prueba usan la misma conexión')) {
        return $balance();
    }

    $tabla = OrganizationMapper::TABLE;
    $global = OrganizationMapper::INITIAL_ID_GLOBAL;
    $prefijo = 'zz-prueba-org-boot-' . bin2hex(random_bytes(3));
    $clave = 'Zz-' . bin2hex(random_bytes(12));
    $ip = '198.51.100.230';
    $ipPrevia = $_SERVER['REMOTE_ADDR'] ?? null;
    $usuarioPrevio = get_config('current_user');
    $claveGuardado = 'pcsphp_current_user_stored';
    $guardadoPrevio = get_config($claveGuardado);
    $nombreOrganizacion = "{$prefijo}-org-del-alta";

    //Antes de tapar: el usuario con el que se entra, en la global (existe siempre y es la que el alta pone apagado).
    $existia = $sinError(fn () => $database->query("SELECT 1 FROM `{$tabla}` LIMIT 1")->fetchAll())['ok'];
    if (!$check($existia, 'c0 la tabla de organizaciones existe: sin ella el usuario de prueba no tiene organización a la que pertenecer')) {
        return $balance();
    }
    //Todo lo que crea esta suite empieza por zz-prueba-org-boot-: se borra por ese prefijo, también lo de una corrida rota.
    $limpiar = function (string $patron) use ($database, $ip, $sinError): void {
        $usuarios = UsersModel::model();
        $usuarios->resetAll();
        $usuarios->select()->where(new WhereSegment([WhereItem::like('username', "{$patron}%")]))->execute();
        foreach ((array) $usuarios->result() as $fila) {
            $id = (int) $fila->id;
            $database->exec('DELETE FROM `' . LoginAttemptsModel::TABLE . "` WHERE userID = {$id}");
            $database->exec('DELETE FROM `' . UserSessions::TABLE . "` WHERE userID = {$id}");
            //Con Aprobaciones apagado su tabla puede no existir: entonces no hay nada suyo que borrar.
            $sinError(fn () => $database->exec('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ' . $database->quote(UsersModel::TABLE) . ' AND referenceValue = ' . $database->quote((string) $id)));
            $perfiles = UserProfileMapper::model();
            $perfiles->resetAll();
            //RETORNO-IGNORADO: lo comprueba z3 contando lo que queda.
            $perfiles->delete(['belongsTo' => $id])->execute();
        }
        $sinError(fn () => $database->exec('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceAlias LIKE ' . $database->quote("{$patron}%")));
        //La organización se borra después de soltarla: sus usuarios la apuntan sin ON DELETE y ella apunta a quien la creó.
        $database->exec('UPDATE `' . UsersModel::TABLE . '` SET organization = NULL WHERE username LIKE ' . $database->quote("{$patron}%") . ' AND organization IN (SELECT id FROM (SELECT id FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ' . $database->quote("{$patron}%") . ') AS propias)');
        $database->exec('DELETE FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ' . $database->quote("{$patron}%"));
        $database->exec('DELETE FROM `' . LoginAttemptsModel::TABLE . '` WHERE ip = ' . $database->quote($ip) . ' OR usernameAttempt LIKE ' . $database->quote("{$patron}%"));
        $usuarios->resetAll();
        //RETORNO-IGNORADO: lo comprueba z3 contando lo que queda.
        $usuarios->delete(new WhereSegment([WhereItem::like('username', "{$patron}%")]))->execute();
    };
    $quedanCon = fn (string $patron): int => (int) $database->query('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $database->quote("{$patron}%"))->fetchColumn();
    $previos = $quedanCon('zz-prueba-org-boot-');
    $limpiezaPrevia = $previos > 0 ? $sinError(fn () => $limpiar('zz-prueba-org-boot-')) : ['ok' => true, 'error' => ''];
    if (!$check($limpiezaPrevia['ok'] && $quedanCon('zz-prueba-org-boot-') === 0, "c0c sin restos de corridas anteriores (borrados ahora: {$previos} usuario(s))", $limpiezaPrevia['error'] ?: 'quedan ' . $quedanCon('zz-prueba-org-boot-'))) {
        return $balance();
    }
    //Un clon cuyo usuario general no pertenece a una organización: sus casos no tienen qué medir.
    $sinOrganizacion = ConfigConditions::unmet('general-organization');
    $omitida = fn (string $casos) => echoTerminal("   \e[33m[OMITIDA]\e[39m {$casos}: {$sinOrganizacion}.");

    try {
        $u = new UsersModel();
        $u->username = "{$prefijo}-general";
        $u->email = "{$prefijo}-general@example.com";
        $u->password = password_hash($clave, \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Organizaciones apagado';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_GENERAL;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = $global;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $general = new UsersModel((int) $u->id);
        $filaGeneral = UsersModel::getBy((int) $u->id, 'id');
        $raiz = UsersModel::getBy(UsersModel::TYPE_USER_ROOT, 'type');
        //El usuario actual ya cargado, como lo deja index.php antes de la ruta: así verifySession() llega a mirar su organización.
        $paqueteGeneral = new UserDataPackage((int) $u->id);
        $u12 = new UsersModel();
        $u12->username = "{$prefijo}-encargado";
        $u12->email = "{$prefijo}-encargado@example.com";
        $u12->password = password_hash($clave, \PASSWORD_DEFAULT);
        $u12->firstname = 'Zz';
        $u12->secondname = '';
        $u12->firstLastname = 'Encargado';
        $u12->secondLastname = '';
        $u12->type = UsersModel::TYPE_USER_ADMIN_ORG;
        $u12->status = UsersModel::STATUS_USER_ACTIVE;
        $u12->failedAttempts = 0;
        $u12->organization = $global;
        $u12->createdAt = new \DateTime();
        $u12->modifiedAt = $u12->createdAt;
        $u12->save();
        $paquete12 = new UserDataPackage((int) $u12->id);
        $database->prepare('INSERT INTO `' . SystemApprovalsMapper::TABLE . '` (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, ?, NOW(), ?, ?)')
            ->execute([$prefijo, (string) $global, $tabla, date('Y-m-d H:i:s'), (int) $general->id, SystemApprovalsMapper::STATUS_PENDING]);
        $aprobacionOrg = (int) $database->lastInsertId();
        //Dos filas de la global más una aprobación PENDIENTE de un miembro: el duplicado tumbaba el listado de k2 (H681).
        $sembrarAprobacion = $database->prepare('INSERT INTO `' . SystemApprovalsMapper::TABLE . '` (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, ?, NOW(), ?, ?)');
        $sembrarAprobacion->execute([$prefijo, (string) $global, $tabla, date('Y-m-d H:i:s'), (int) $general->id, SystemApprovalsMapper::STATUS_APPROVED]);
        $sembrarAprobacion->execute([$prefijo, (string) $u12->id, UsersModel::TABLE, date('Y-m-d H:i:s'), (int) $u12->id, SystemApprovalsMapper::STATUS_PENDING]);

        $peticion = fn (array $cuerpo): RequestRoute => (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-org-boot'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody($cuerpo);
        $cuerpoDe = fn ($respuesta): array => (array) json_decode((string) $respuesta->getBody(), true);
        $entrar = function () use ($peticion, $cuerpoDe, $general, $clave, $ip): array {
            $_SERVER['REMOTE_ADDR'] = $ip;
            return $cuerpoDe((new UsersController())->login($peticion(['username' => (string) $general->username, 'password' => $clave, 'overwriteSession' => true]), new ResponseRoute()));
        };
        $verificar = function () use ($peticion, $cuerpoDe, $filaGeneral, $paqueteGeneral, $claveGuardado): array {
            set_config('current_user', $filaGeneral);
            set_config($claveGuardado, $paqueteGeneral);
            return $cuerpoDe((new UsersController())->verifySession($peticion([]), new ResponseRoute()));
        };
        //La fila de una sesión de la app que index.php aceptaría: abierta, sin caducar y nacida ahora.
        $filaApp = ['kind' => UserSessions::KIND_APP, 'closedAt' => null, 'expiresAt' => date('Y-m-d H:i:s', time() + 3600), 'createdAt' => date('Y-m-d H:i:s', time() + 1), 'userID' => (int) $general->id];
        $vista = function (string $nombre, array $datos) use ($raiz, $claveGuardado): string {
            set_config('current_user', $raiz);
            set_config($claveGuardado, null);
            return (string) (new UsersController())->render($nombre, $datos, false);
        };
        $tarjeta = fn (): string => $vista('usuarios/utils/user-card', ['mapper' => $general, 'data' => [], 'langGroup' => UsersController::LANG_GROUP]);
        $formulario = fn (): string => $vista('usuarios/form-by-type/user-form', [
            'formMode' => 'edit',
            'typeCode' => UsersModel::TYPE_USER_GENERAL,
            'status_options' => [],
            'edit_user' => $filaGeneral,
        ]);
        //El alta del panel: apagado, el servidor pone la global sin consultar (P384 a), llegue la que llegue. El formulario de
        //root la manda VACÍA (root no tiene organización), y la que no existe obligaría a leer la tabla para rechazarla.
        $altaPanel = function (string $sufijo, string $organizacion) use ($peticion, $cuerpoDe, $prefijo, $clave): array {
            return $cuerpoDe((new UsersController())->createUserFromRequest($peticion([
                'username' => "{$prefijo}-{$sufijo}",
                'email' => "{$prefijo}-{$sufijo}@example.com",
                'password' => $clave,
                'password2' => $clave,
                'firstname' => 'Zz',
                'first_lastname' => 'Alta',
                'type' => (string) UsersModel::TYPE_USER_GENERAL,
                'status' => (string) UsersModel::STATUS_USER_ACTIVE,
                'organization' => $organizacion,
            ]), new ResponseRoute()));
        };
        //El alta pública por API que pide crear su organización, con las contraseñas distintas: falla al crear el usuario y
        //no envía correo. Si llegara a crear la organización, contra la tapada fallaría con el código de referencia (P56).
        $altaApi = function () use ($cuerpoDe, $prefijo, $nombreOrganizacion): array {
            $controlador = new class extends APIController {
                protected static function publicSignupEnabled(): bool
                {
                    return true;
                }
            };
            $p = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-org-boot'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                ->withAttribute('actionType', 'register')
                ->withParsedBody([
                    'email' => "{$prefijo}-api@example.com",
                    'password' => 'zz-Clave-Api-1',
                    'passwordConfirm' => 'zz-Clave-Api-2',
                    'firstName' => 'Zz',
                    'firstLastName' => 'Api',
                    'organizationID' => BaseHashEncryption::encryptBidirectionalHash('NONE'),
                    'organizationName' => $nombreOrganizacion,
                ]);
            return $cuerpoDe($controlador->usersActions($p, new ResponseRoute()));
        };
        //La misma, con las contraseñas iguales: solo se usa sin la -10, donde la clave foránea la para antes del correo.
        $altaApiValida = function (string $sufijo) use ($cuerpoDe, $prefijo): array {
            $controlador = new class extends APIController {
                protected static function publicSignupEnabled(): bool
                {
                    return true;
                }
            };
            $p = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-org-boot'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                ->withAttribute('actionType', 'register')
                ->withParsedBody([
                    'email' => "{$prefijo}-{$sufijo}@example.com",
                    'password' => 'zz-Clave-Api-1',
                    'passwordConfirm' => 'zz-Clave-Api-1',
                    'firstName' => 'Zz',
                    'firstLastName' => 'Api',
                    'userType' => BaseHashEncryption::encryptBidirectionalHash((string) UsersModel::TYPE_USER_ADMIN_ORG),
                ]);
            return $cuerpoDe($controlador->usersActions($p, new ResponseRoute()));
        };
        $sinLaReferencia = fn (array $cuerpo): string => (string) preg_replace('~ERR-\d{8}-[A-Z0-9]{6}~', '', (string) ($cuerpo['message'] ?? ''));
        $sembradores = fn (): array => array_map('get_class', SeedPlanner::discover('all'));
        //El orden de la siembra: con Organizaciones apagado, el de usuarios no puede depender del que ya no corre.
        $orden = fn (): array => array_map('get_class', SeedPlanner::order(SeedPlanner::discover('all')));
        $mensajeP39 = __(UsersController::LANG_GROUP, 'Debe seleccionar una organización.');
        $conRaiz = function () use ($raiz, $claveGuardado): void {
            set_config('current_user', $raiz);
            set_config($claveGuardado, null);
        };
        $peticionGet = fn (array $query, array $atributos = []): RequestRoute => array_reduce(array_keys($atributos), fn ($p, $k) => $p->withAttribute($k, $atributos[$k]), (new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/zz-prueba-org-boot'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withQueryParams($query));
        $listado = ['draw' => '1', 'start' => '0', 'length' => '5', 'search' => ['value' => '', 'regex' => 'false'], 'columns' => [], 'order' => []];
        $conDatos = function (array $cuerpo): array {
            if (!array_key_exists('data', $cuerpo)) {
                throw new \RuntimeException('sin data: ' . mb_substr(json_encode($cuerpo) ?: '', 0, 200));
            }
            return $cuerpo;
        };
        $importaciones = 0;
        $caminos = [
            'k1 el texto del tipo de un usuario en Aprobaciones' => fn () => \SystemApprovals\Util\Packages\UsersApprovalHandler::getContentTypeSpecificMapper((int) $general->id),
            'k2 el listado de Aprobaciones' => function () use ($conRaiz, $peticionGet, $listado, $cuerpoDe, $conDatos) {
                $conRaiz();
                return $conDatos($cuerpoDe((new \SystemApprovals\Controllers\SystemApprovalsController())->dataTables($peticionGet($listado), new ResponseRoute())));
            },
            'k4 las opciones del filtro de organizaciones del mapa de personas' => fn () => (new \Directory\Geo\PersonsGeoSource())->filterOptions(\Directory\Geo\PersonsGeoSource::FILTER_ORGANIZATIONS, '', 5),
            'k5 el listado del Directorio' => function () use ($conRaiz, $peticionGet, $listado, $cuerpoDe, $conDatos) {
                $conRaiz();
                return $conDatos($cuerpoDe((new \Directory\Controllers\AllProfilesController())->dataTables($peticionGet($listado), new ResponseRoute())));
            },
            'k6 la exportación de usuarios' => function () {
                $filas = 0;
                foreach ((new \DataImportExportUtility\Definitions\UsersExportDefinition())->rows(new \PiecesPHP\Core\DataTransfer\Export\ExportContext([], null)) as $fila) {
                    $filas++;
                    if (array_key_exists('organization', $fila) && !OrganizationsRoutes::enabled()) {
                        throw new \RuntimeException('la fila trae la organización con el módulo apagado');
                    }
                }
                return $filas;
            },
            'k7 el informe de organizaciones por país' => fn () => \ReportsManage\Queries\ReportsManageQueries::getOrganizationsByCountry(),
            'k9 la carga del visor geográfico: cuántas filas suyas hay' => fn () => \Terminal\Tasks\GeoLoadFixtureTask::existingCount(),
            'k12 importar un usuario general, como un general de la global' => function () use ($prefijo, $clave, $general, $claveGuardado, &$importaciones) {
                $importado = "{$prefijo}-importado-" . (++$importaciones);
                set_config('current_user', (object) ['id' => (int) $general->id]);
                set_config($claveGuardado, null);
                $informe = (new \PiecesPHP\Core\DataTransfer\Import\ImportRunner())->run(new \DataImportExportUtility\Definitions\UsersImportDefinition(), new \PiecesPHP\Core\DataTransfer\Source\ArrayRowSource(['Usuario', 'correo electrónico', 'nombre', 'Primer apellido', 'Contraseña'], [[$importado, "{$importado}@example.com", 'Zz', 'Importado', $clave]]));
                if (!$informe->persisted()) {
                    $errores = [];
                    foreach ($informe->rowResults() as $fila) {
                        $errores = array_merge($errores, $fila->errors());
                    }
                    throw new \RuntimeException('no se importó: ' . implode(' | ', $errores));
                }
                return UsersModel::getBy($importado, 'username');
            },
            'k10 el aviso de alcance del registro para un administrador de organización' => fn () => (new \ReflectionMethod(\PiecesPHP\Logs\Controllers\LogsController::class, 'scopeNotice'))->invoke(null, $paquete12),
        ];
        //k3: la aprobación vieja de una organización. Apagado no se abre (404) sin leer su tabla.
        $abrirAprobacion = function () use ($conRaiz, $peticionGet, $aprobacionOrg) {
            $conRaiz();
            return (new \SystemApprovals\Controllers\SystemApprovalsController())->approvalForm($peticionGet([], ['id' => $aprobacionOrg]), new ResponseRoute());
        };
        $sinReferencia = fn (array $cuerpo): bool => preg_match('~ERR-\d{8}-[A-Z0-9]{6}~', (string) ($cuerpo['message'] ?? '')) !== 1;

        $tapada = false;
        $antes = OrganizationsRoutes::swapEnabledForTesting(null);
        try {
            $check($raiz instanceof \stdClass && $filaGeneral instanceof \stdClass, 'c0b hay un usuario principal para pintar las vistas del panel, y la fila del de prueba');
            $database->exec("CREATE TEMPORARY TABLE `{$tabla}` (zz_sin_columnas INT)");
            $tapada = true;
            $lectura = $sinError(fn () => $database->query("SELECT status FROM `{$tabla}` LIMIT 1")->fetchAll());
            $check(!$lectura['ok'], 'c3 CANARIO: con la tabla tapada, leerla falla', $lectura['ok'] ? 'no falló' : '');

            echoTerminal('');
            echoTerminal('[c4] CANARIOS: encendido, cada camino SÍ la lee (falla contra la tapada)');
            OrganizationsRoutes::swapEnabledForTesting(true);
            $r = $sinError(fn () => new UserDataPackage((int) $general->id));
            $check(!$r['ok'], 'c4a UserDataPackage', $r['ok'] ? 'no falló' : '');
            $r = $sinError(fn () => Impersonation::organizationAllowsSession($global));
            $check(!$r['ok'], 'c4b la suplantación (y los archivos protegidos)', $r['ok'] ? 'no falló' : '');
            $r = $sinError(fn () => AppSessionRenewal::rowMayRenew($filaApp));
            $check(!$r['ok'], 'c4c la renovación de la app', $r['ok'] ? 'no falló' : '');
            $r = $sinError($entrar);
            $check(!$r['ok'] || ($r['valor']['auth'] ?? null) !== true, 'c4d el acceso con contraseña', $r['ok'] ? mb_substr(json_encode($r['valor']) ?: '', 0, 160) : '');
            $r = $sinError($verificar);
            $check(!$r['ok'], 'c4e la verificación de la sesión', $r['ok'] ? 'no falló' : '');
            $r = $sinError($tarjeta);
            $check(!$r['ok'], 'c4f la tarjeta del listado de usuarios', $r['ok'] ? 'no falló' : '');
            if ($sinOrganizacion !== null) {
                $omitida('c4g y c4h');
            } else {
                $r = $sinError($formulario);
                $check(!$r['ok'], 'c4g el formulario de edición de usuario', $r['ok'] ? 'no falló' : '');
                $r = $sinError(fn () => $altaPanel('c4', '987654321'));
                //Sin leer la tabla respondería «no existe», también sin éxito: el canario exige el error interno, con su referencia.
                $check($r['ok'] && ($r['valor']['success'] ?? null) === false && !$sinReferencia($r['valor']), 'c4h el alta del panel comprueba la organización (y falla con su referencia)', $r['ok'] ? mb_substr((string) ($r['valor']['message'] ?? ''), 0, 160) : $r['error']);
            }
            $r = $sinError($altaApi);
            $check($r['ok'] && !$sinReferencia($r['valor']), 'c4i el alta por API intenta crear la organización (y falla con su referencia)', $r['ok'] ? mb_substr((string) ($r['valor']['message'] ?? ''), 0, 160) : $r['error']);
            $check(str_contains(\Directory\Controllers\DirectoryController::listDescription(), 'organizaciones') && str_contains(\ReportsManage\Controllers\ReportsManageController::figuresDescription(), 'organizaciones'), 'c4m encendido, el Directorio y el informe nombran las organizaciones en su descripción');
            $tipos = [APIController::publicSignupType((string) UsersModel::TYPE_USER_ADMIN_ORG, true), APIController::publicSignupType((string) UsersModel::TYPE_USER_GENERAL, true), APIController::publicSignupType('1', true), APIController::publicSignupType(null, true)];
            $check($tipos === [UsersModel::TYPE_USER_ADMIN_ORG, UsersModel::TYPE_USER_GENERAL, UsersModel::TYPE_USER_GENERAL, UsersModel::TYPE_USER_GENERAL], 'c4l encendido, el alta pública admite administrador de organización o general, y nada más', json_encode($tipos) ?: '');
            $r = $sinError($sembradores);
            $check($r['ok'] && in_array(OrganizationsSeeder::class, $r['valor'], true), 'c4j la siembra incluye la de organizaciones', $r['error']);
            $r = $sinError($orden);
            $posiciones = $r['ok'] ? array_flip($r['valor']) : [];
            $check($r['ok'] && isset($posiciones[OrganizationsSeeder::class], $posiciones[UsersSeeder::class]) && $posiciones[OrganizationsSeeder::class] < $posiciones[UsersSeeder::class], 'c4k y la ordena antes que la de usuarios, que depende de ella', $r['error']);
            foreach ($caminos as $nombre => $camino) {
                if ($sinOrganizacion !== null && strtok($nombre, ' ') === 'k12') {
                    $omitida('c4 k12');
                    continue;
                }
                $r = $sinError($camino);
                $check(!$r['ok'], 'c4 ' . $nombre . ': encendido, la lee', $r['ok'] ? 'no falló' : '');
            }
            $r = $sinError($abrirAprobacion);
            $check(!$r['ok'] && !str_contains($r['error'], 'NotFoundException'), 'c4 k3 la aprobación de una organización: encendido, la lee', $r['ok'] ? 'no falló' : $r['error']);
            $check(\Terminal\Tasks\OrganizationsAssignCodesTask::unavailableReason() === null, 'c4 k8 encendido, la tarea organizations-assign-codes corre');
            $check(str_contains(implode("\n", \Terminal\Tasks\GeoLoadFixtureTask::simulate(30)), OrganizationMapper::TABLE), 'c4 k9c encendido, la carga del visor escribiría organizaciones');
            $check(in_array(UsersModel::TYPE_USER_ADMIN_ORG, UsersSeeder::types(), true), 'c4 k11 encendido, la siembra de usuarios incluye el administrador de organización');

            OrganizationsRoutes::swapEnabledForTesting(false);
            echoTerminal('');
            echoTerminal('[1] Apagado: nada de eso la lee');
            $r = $sinError(fn () => new UserDataPackage((int) $general->id));
            $check($r['ok'] && $r['valor']->organizationMapper === null, '1a UserDataPackage se construye y su organizationMapper queda en null', $r['error']);
            $r = $sinError(fn () => Impersonation::organizationAllowsSession($global));
            $check($r['ok'] && $r['valor'] === true, '1b la suplantación y los archivos protegidos dejan la sesión', $r['error'] ?: var_export($r['valor'], true));
            $r = $sinError(fn () => AppSessionRenewal::rowMayRenew($filaApp));
            $check($r['ok'] && $r['valor'] === true, '1c la renovación de la app la acepta', $r['error'] ?: var_export($r['valor'], true));
            $r = $sinError($entrar);
            $check($r['ok'] && ($r['valor']['auth'] ?? null) === true, '1d el acceso con contraseña entra', $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));
            $r = $sinError($verificar);
            $check($r['ok'], '1e la verificación de la sesión responde', $r['error']);
            $r = $sinError($tarjeta);
            $check($r['ok'] && $r['valor'] !== '', '1f la tarjeta del listado de usuarios se pinta', $r['error']);
            $r = $sinError($formulario);
            if ($sinOrganizacion !== null) {
                //Sin organización en el tipo general, el campo puede no estar: se mide que el formulario se pinte.
                $check($r['ok'] && $r['valor'] !== '', "1g el formulario de edición se pinta (la organización, sin medir: {$sinOrganizacion})", $r['error']);
            } else {
                $check($r['ok'] && str_contains($r['valor'], 'name="organization"'), '1g el formulario de edición se pinta, con la organización oculta', $r['error'] ?: 'sin el campo organization');
            }
            foreach (['inexistente' => '987654321', 'vacia' => ''] as $caso => $valor) {
                $r = $sinError(fn () => $altaPanel("panel-{$caso}", $valor));
                $creado = $r['ok'] && ($r['valor']['success'] ?? null) === true;
                $check($creado, "1h el alta del panel con la organización {$caso} sale bien", $r['error'] ?: mb_substr(json_encode($r['valor']) ?: '', 0, 160));
                if ($creado && $sinOrganizacion !== null) {
                    $omitida("1i {$caso}");
                } elseif ($creado) {
                    $fila = UsersModel::getBy("{$prefijo}-panel-{$caso}", 'username');
                    $check(is_object($fila) && (int) $fila->organization === $global, "1i y queda en la global (P384 a): {$caso}", is_object($fila) ? (string) $fila->organization : 'no está');
                }
            }
            $r = $sinError($altaApi);
            //Ni la referencia (crear la organización contra la tapada) ni el rechazo de la global (P39, que solo vale encendido).
            $check($r['ok'] && ($r['valor']['success'] ?? null) === false && $sinReferencia($r['valor']) && ($r['valor']['message'] ?? '') !== $mensajeP39, '1j el alta por API ni crea la organización ni rechaza la global (falla por la contraseña)', $r['error'] ?: mb_substr((string) ($r['valor']['message'] ?? ''), 0, 160));
            $check(APIController::publicSignupType((string) UsersModel::TYPE_USER_ADMIN_ORG, false) === UsersModel::TYPE_USER_GENERAL, '1n el alta pública que pide administrador de organización queda en general: en la global ganaría autoridad sobre todas las altas al encender el módulo');
            $r = $sinError($sembradores);
            $check($r['ok'] && !in_array(OrganizationsSeeder::class, $r['valor'], true) && $r['valor'] !== [], '1l la siembra deja fuera la de organizaciones (y sigue con las demás)', $r['error'] ?: implode(', ', (array) $r['valor']));
            $r = $sinError($orden);
            $check($r['ok'] && in_array(UsersSeeder::class, $r['valor'], true), '1m y se puede ordenar: la de usuarios no depende de la que no corre', $r['error']);

            echoTerminal('');
            echoTerminal('[2] Apagado: los demás módulos tampoco la leen');
            //Los manejadores de Aprobaciones se eligen al arrancar por isEnabled(): apagado, el de organizaciones no estaría.
            $gestor = \SystemApprovals\Util\SystemApprovalManager::getInstance();
            $manejadores = new \ReflectionProperty(\SystemApprovals\Util\SystemApprovalManager::class, 'configurations');
            $manejadoresAntes = $manejadores->getValue($gestor);
            $manejadores->setValue($gestor, array_values(array_filter($manejadoresAntes, fn (string $clase): bool => $clase::isEnabled())));
            foreach ($caminos as $nombre => $camino) {
                $r = $sinError($camino);
                $esperado = match (strtok($nombre, ' ')) {
                    'k4', 'k7' => $r['valor'] === [],
                    'k9' => is_int($r['valor']),
                    //Sin organización en el tipo general, basta con que el usuario se lea; con ella, en la global.
                    'k12' => $r['valor'] instanceof \stdClass && ($sinOrganizacion !== null || (int) ($r['valor']->organization ?? 0) === $global),
                    //UserHierarchy recorta al 12 por su organización también apagado: el aviso lo dice, sin leer la tabla.
                    'k10' => $r['valor'] === __(\PiecesPHP\Logs\Controllers\LogsController::LANG_GROUP, 'Solo sus registros y los de los usuarios de menor rango de su organización.'),
                    default => true,
                };
                $check($r['ok'] && $esperado, '2 ' . $nombre . ': apagado, no la lee', $r['error'] ?: mb_substr(var_export($r['valor'], true), 0, 160));
            }
            $r = $sinError($abrirAprobacion);
            //Fuera del enrutador, construir el 404 pide un RouteContext: llegar ahí es llegar al 404.
            $al404 = str_contains($r['error'], 'NotFoundException') || str_contains($r['error'], 'RouteContext');
            $check(!$r['ok'] && $al404 && !str_contains($r['error'], 'PDOException'), '2 k3 la aprobación de una organización: apagado, no se abre (404) y no la lee', $r['error'] ?: 'se abrió');
            $filtros = array_map(fn ($f) => $f->key(), (new \Directory\Geo\PersonsGeoSource())->filters());
            $check(!in_array(\Directory\Geo\PersonsGeoSource::FILTER_ORGANIZATIONS, $filtros, true) && $filtros !== [], '2 k4b el mapa de personas no ofrece el filtro de organizaciones', implode(', ', $filtros));
            $columnas = array_map(fn ($c) => $c->key(), (new \DataImportExportUtility\Definitions\UsersImportDefinition())->columns());
            $check(!in_array('organization', $columnas, true) && in_array('username', $columnas, true), '2 k6b la plantilla de importación no lleva la columna de organización', implode(', ', $columnas));
            $check(\Terminal\Tasks\GeoLoadFixtureTask::split(30)[1] === 0, '2 k9b la carga del visor no crea organizaciones');
            $tiposDeLaCarga = array_unique(array_column(\Terminal\Tasks\GeoLoadFixtureTask::rows(30, ['city' => 0, 'country' => 0, 'author' => 0], 'x')['users'], 'type'));
            $check(!in_array(UsersModel::TYPE_USER_ADMIN_ORG, array_map('intval', $tiposDeLaCarga), true), '2 k9d ni administradores de organización, que en la global mandarían sobre todas las altas', implode(', ', $tiposDeLaCarga));
            $check(!str_contains(implode("\n", \Terminal\Tasks\GeoLoadFixtureTask::simulate(30)), OrganizationMapper::TABLE), '2 k9c y lo que escribiría no nombra su tabla');
            $check(!in_array(UsersModel::TYPE_USER_ADMIN_ORG, UsersSeeder::types(), true), '2 k11 la siembra de usuarios no incluye el administrador de organización (sin rol apagado)');
            $check(is_string(\Terminal\Tasks\OrganizationsAssignCodesTask::unavailableReason()), '2 k8 la tarea organizations-assign-codes no corre y lo dice');
            $descripcion = \Directory\Controllers\DirectoryController::listDescription();
            $check(mb_stripos($descripcion, 'organiza') === false && $descripcion !== '', '2 k5c la descripción del Directorio no nombra las organizaciones', $descripcion);
            $descripcion = \ReportsManage\Controllers\ReportsManageController::figuresDescription();
            $check(mb_stripos($descripcion, 'organiza') === false && $descripcion !== '', '2 k7b la del informe (pantalla y tarjeta del inicio) tampoco', $descripcion);
        } catch (\Throwable $e) {
            $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        } finally {
            if (isset($manejadores, $gestor, $manejadoresAntes)) {
                $manejadores->setValue($gestor, $manejadoresAntes);
            }
            OrganizationsRoutes::swapEnabledForTesting($antes);
            set_config('current_user', $usuarioPrevio);
            set_config($claveGuardado, $guardadoPrevio);
            if ($ipPrevia === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $ipPrevia;
            }
            if ($tapada) {
                $database->exec("DROP TEMPORARY TABLE IF EXISTS `{$tabla}`");
            }
            $real = $sinError(fn () => $database->query("SELECT COUNT(*) FROM `{$tabla}`")->fetchColumn());
            $check($real['ok'], 'z1 la tabla real vuelve a verse en esta conexión', $real['error']);
        }

        //index.php no corre en proceso: su guarda se exige en el código, con la misma forma que las de arriba.
        $index = (string) file_get_contents(basepath('index.php'));
        $check(str_contains($index, "OrganizationsRoutes::enabled() && \$organizationID !== null ? OrganizationMapper::objectToMapper(OrganizationMapper::getBy(\$organizationID, 'id')) : null;"), '1k index.php: con el módulo apagado no lee la organización de la sesión (mirado en el código)');
        //La vista de aprobación de un perfil mira el interruptor por enabled(), como el resto: así la apaga también esta prueba.
        //Sin comentarios: un comentario con el literal no es la guarda.
        $aprobacion = implode('', array_map(fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all((string) file_get_contents(basepath('app/classes/SystemApprovals/Views/forms/approval-profile-user.php')))));
        $check(substr_count($aprobacion, '$isBaseOrganization && OrganizationsRoutes::enabled()') === 2 && !str_contains($aprobacion, 'ORGANIZATIONS_MODULE'), '1o la vista de aprobación de un perfil mira OrganizationsRoutes::enabled(), no la constante (mirado en el código)');

        echoTerminal('');
        echoTerminal('[3] Sin la organización global, el alta dice qué falta (en una transacción que se deshace)');
        $filaGlobal = fn (): int => (int) $database->query("SELECT COUNT(*) FROM `{$tabla}` WHERE id = {$global}")->fetchColumn();
        $hayGlobal = $sinError($filaGlobal);
        if (!$hayGlobal['ok']) {
            $check(false, '3a la organización global se puede contar', $hayGlobal['error']);
        } elseif ($hayGlobal['valor'] !== 1) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 3a: esta instalación no tiene la organización global (-10).");
        } elseif ($sinOrganizacion !== null) {
            $omitida('3a y 3b');
        } else {
            $antesHf = OrganizationsRoutes::swapEnabledForTesting(false);
            try {
                $database->beginTransaction();
                $database->exec('SET FOREIGN_KEY_CHECKS=0');
                $database->exec("DELETE FROM `{$tabla}` WHERE id = {$global}");
                $database->exec('SET FOREIGN_KEY_CHECKS=1');
                set_config('current_user', null);
                set_config($claveGuardado, null);
                $anonima = $sinError(fn () => $altaPanel('sin-global-anonima', ''));
                $anonimaFallo = $check($anonima['ok'] && ($anonima['valor']['success'] ?? null) === false && !$sinReferencia($anonima['valor']), '3b sin sesión (el alta pública), el mensaje genérico con su referencia: no cuenta cómo está la instalación', $anonima['error'] ?: (string) ($anonima['valor']['message'] ?? ''));
                //Solo si la clave foránea paró la del panel: un alta por API que saliera bien enviaría el correo.
                if ($anonimaFallo) {
                    $api = $sinError(fn () => $altaApiValida('api-sin-global'));
                    $check($api['ok'] && ($api['valor']['success'] ?? null) === false && !$sinReferencia($api['valor']) && $sinLaReferencia($api['valor']) === $sinLaReferencia($anonima['valor']), '3c el alta pública por API sin la -10 responde lo mismo que la del panel (el genérico con su referencia)', $api['error'] ?: (string) ($api['valor']['message'] ?? ''));
                    $check(UsersModel::getBy("{$prefijo}-api-sin-global@example.com", 'username') === null, '3d y no deja usuario');
                } else {
                    echoTerminal("   \e[33m[OMITIDA]\e[39m 3c y 3d: el alta del panel no falló sin la -10, y la de la API enviaría correo.");
                }
                $conRaiz();
                $r = $sinError(fn () => $altaPanel('sin-global', ''));
                $esperado = __(UsersController::LANG_GROUP, 'No existe la organización global (-10), donde va toda alta con Organizaciones apagado. Restáurala (databases/piecesphp_data.sql) antes de dar altas.');
                $check($r['ok'] && ($r['valor']['success'] ?? null) === false && ($r['valor']['message'] ?? '') === $esperado, '3a sin la fila -10, el alta dice que falta la organización global, no un error interno', $r['error'] ?: (string) ($r['valor']['message'] ?? ''));
            } catch (\Throwable $e) {
                $check(false, '3a corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200));
            } finally {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
                $database->exec('SET FOREIGN_KEY_CHECKS=1');
                OrganizationsRoutes::swapEnabledForTesting($antesHf);
            }
            $check($filaGlobal() === 1, 'z4 la organización global vuelve a estar');
        }

        //La organización del alta por API no se creó (se mira ya sin tapar).
        $organizacion = OrganizationMapper::model();
        $organizacion->resetAll();
        $organizacion->select()->where(new WhereSegment([WhereItem::isEqual('name', $nombreOrganizacion)]))->execute();
        $check(count((array) $organizacion->result()) === 0, 'z2 el alta por API no dejó ninguna organización');
    } finally {
        //Lo creado se retira aunque un caso falle o lance.
        try {
            $limpiar($prefijo);
            $quedan = $quedanCon($prefijo);
            $check($quedan === 0, "z3 no queda ningún usuario {$prefijo}", "quedan {$quedan}");
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
    }

    return $balance();

})->setDescription('H381: con Organizaciones apagado y su tabla tapada en la sesión por una temporal, UserDataPackage, la suplantación, la renovación de la app, el acceso, la verificación de sesión, la tarjeta y el formulario de usuario, el alta del panel y la de la API, y la siembra no la leen; index.php, mirado en el código.')->setEffects([CliActions::EFFECT_DATABASE])->register();
