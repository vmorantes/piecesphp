<?php

//P37/P39: las altas por API que FALLAN. Un alta que falla NO envía correo: por eso esta mitad se queda en `gates`
//y las dos que salen bien viven en `core/api-register-mail`, con `email` declarado. 309.
//@areas src/app/classes/API/
//@areas src/app/classes/Organizations/
//@requires-module Organizations\OrganizationsRoutes

use API\Controllers\APIController;
use Organizations\Controllers\OrganizationsController;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseHashEncryption;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/api-register', function ($args) {

    echoTerminal("\e[33m[TEST:ApiRegister] El alta pública por API que falla: ni usuario, ni organización, ni -10\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $skipped = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
    };
    //Lo que depende de la instalación se omite a la vista y cuenta aparte: nunca como pasado.
    $omitir = function (string $caso, string $motivo) use (&$skipped): void {
        $skipped++;
        echoTerminal("   \e[33m[omitida]\e[39m {$caso}: {$motivo}");
    };

    $marca = 'zz-prueba-api-' . bin2hex(random_bytes(3));
    $pdo = UsersModel::model()::getDb(Config::app_db('default')['db']);
    $creados = ['usuarios' => [], 'organizaciones' => []];

    //El alta por API: el cuerpo viaja como lo manda el cliente, con organizationID y userType cifrados.
    $peticion = function (array $cuerpo): RequestRoute {
        $peticion = new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-prueba-api'), new Headers(), [], [], (new StreamFactory())->createStream(''));
        return $peticion->withAttribute('actionType', 'register')->withParsedBody($cuerpo);
    };
    $alta = function (array $extra) use ($peticion, $marca): array {
        $sufijo = $extra['__sufijo'];
        unset($extra['__sufijo']);
        $cuerpo = array_merge([
            'email' => "{$marca}-{$sufijo}@example.com",
            'password' => 'zz-Clave-Api-1',
            'passwordConfirm' => 'zz-Clave-Api-1',
            'firstName' => 'Zz',
            'firstLastName' => 'Prueba',
            'phoneCode' => '+57',
            'phoneNumber' => '3000000000',
        ], $extra);
        $controlador = new class extends APIController {
            protected static function publicSignupEnabled(): bool
            {
                return true;
            }
        };
        $respuesta = $controlador->usersActions($peticion($cuerpo), new ResponseRoute());
        $texto = (string) $respuesta->getBody();
        return [json_decode($texto, true), $texto];
    };
    $usuario = function (string $sufijo) use ($marca): ?\stdClass {
        $modelo = UsersModel::model();
        $modelo->resetAll();
        $modelo->select()->where(['username' => "{$marca}-{$sufijo}@example.com"])->execute();
        $filas = (array) $modelo->result();
        return $filas[0] ?? null;
    };
    $organizacionPorNombre = function (string $nombre): ?\stdClass {
        $modelo = OrganizationMapper::model();
        $modelo->resetAll();
        $modelo->select()->where(new WhereSegment([WhereItem::isEqual('name', $nombre)]))->execute();
        $filas = (array) $modelo->result();
        return $filas[0] ?? null;
    };

    $pdo->beginTransaction();
    try {

        //─── c · LOS CANARIOS: sin ellos, «no queda usuario» y «no queda organización» pasan gratis ─────
        echoTerminal('[c] Los canarios: los buscadores de esta suite encuentran lo que sí existe');
        //No puede ser un alta que salga bien: eso ENVIARÍA. Se prueba el DETECTOR, no el alta: se crea con
        //`createOrganization()`, que no envía, y se exige que el buscador lo VEA.
        $nombreCanario = "{$marca}-org-canario";
        $organizacionCanario = OrganizationsController::createOrganization([
            'name' => $nombreCanario,
            'nit' => "{$marca}-nit-canario",
        ]);
        if ($organizacionCanario !== null) { $creados['organizaciones'][] = $nombreCanario; }
        $check($organizacionCanario !== null && $organizacionPorNombre($nombreCanario) !== null, 'c1 CANARIO: el buscador de organizaciones encuentra una que existe, así que un «NO queda» significa algo', $organizacionCanario === null ? 'createOrganization() devolvió null' : 'el buscador no la vio');
        $modeloPrincipal = UsersModel::model();
        $modeloPrincipal->resetAll();
        $modeloPrincipal->select()->where(new WhereSegment([WhereItem::isEqual('type', UsersModel::TYPE_USER_ROOT)]))->execute();
        $cuantosPrincipales = count((array) $modeloPrincipal->result());
        $check($cuantosPrincipales > 0, 'c2 CANARIO: el mismo mecanismo de consulta de usuarios devuelve filas de la base', "principales encontrados: {$cuantosPrincipales}");
        echoTerminal(' ');

        //─── a2 · La organización que no se puede crear ─────────────────────────────────────────────────
        echoTerminal('[a2] Si la organización no se puede crear, no queda usuario ni organización');
        //El nombre no cabe en la columna: la base lo rechaza, createOrganization() lo propaga y el alta se corta ahí.
        //Sin tocar código: es un dato que el cliente podría mandar. El tope sale de la columna de esta instalación.
        $columnaNombre = $pdo->prepare('SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $columnaNombre->execute([OrganizationMapper::TABLE, 'name']);
        $maximoNombre = (int) $columnaNombre->fetchColumn();
        if ($maximoNombre <= 0 || $maximoNombre > 1000000) {
            $omitir('a2', "la columna admite {$maximoNombre} caracteres: no se puede provocar sin tocar el esquema");
        } else {
            $nombreImposible = str_repeat('Z', $maximoNombre + 1);
            [$cuerpoA2, $textoA2] = $alta([
                '__sufijo' => 'a2',
                'organizationID' => BaseHashEncryption::encryptBidirectionalHash('NONE'),
                'organizationName' => $nombreImposible,
            ]);
            $usuarioA2 = $usuario('a2');
            $organizacionA2 = $organizacionPorNombre($nombreImposible);
            if ($usuarioA2 !== null) { $creados['usuarios'][] = (string) $usuarioA2->username; }
            if ($organizacionA2 !== null) { $creados['organizaciones'][] = 'la del nombre imposible'; }
            $mensajeA2 = is_array($cuerpoA2) ? (string) ($cuerpoA2['message'] ?? '') : '';
            $check(($cuerpoA2['success'] ?? null) === false, 'a2 responde que no', mb_substr($textoA2, 0, 200));
            $check(preg_match('~ERR-\d{8}-[A-Z0-9]{6}~', $mensajeA2) === 1, 'a2 con el código de referencia del error (P56)', mb_substr($mensajeA2, 0, 200));
            $check($usuarioA2 === null, 'a2 NO queda usuario');
            $check($organizacionA2 === null, 'a2 NO queda organización');
        }
        echoTerminal(' ');

        //─── a4 · P39 ───────────────────────────────────────────────────────────────────────────────────
        echoTerminal('[a4] P39: a un tipo que requiere organización no se le queda el -10');
        $sinOrganizacion = \Terminal\ConfigConditions::unmet('general-organization');
        if ($sinOrganizacion !== null) {
            $omitir('a4', $sinOrganizacion);
        } else {
            $check(UserTypes::requiresOrganization(UsersModel::TYPE_USER_GENERAL), 'a4 el usuario general SÍ requiere organización');
            [$cuerpoA4, $textoA4] = $alta([
                '__sufijo' => 'a4',
                'userType' => BaseHashEncryption::encryptBidirectionalHash((string) UsersModel::TYPE_USER_GENERAL),
            ]);
            $usuarioA4 = $usuario('a4');
            if ($usuarioA4 !== null) { $creados['usuarios'][] = (string) $usuarioA4->username; }
            $check(($cuerpoA4['success'] ?? null) === false, 'a4 el alta sin organización falla', mb_substr($textoA4, 0, 200));
            //Por la organización, no por otra cosa: sin sesión, un alta que no llegara al núcleo también fallaría.
            $mensajeA4 = is_array($cuerpoA4) ? (string) ($cuerpoA4['message'] ?? '') : '';
            $check($mensajeA4 === __(\PiecesPHP\UserSystem\Controllers\UsersController::LANG_GROUP, 'Debe seleccionar una organización.'), 'a4 y falla por la organización obligatoria, con su mensaje', mb_substr($mensajeA4, 0, 200));
            $check($usuarioA4 === null, 'a4 y no queda usuario con el -10', $usuarioA4 !== null ? 'organización ' . var_export($usuarioA4->organization, true) : '');
            $conMenosDiez = UsersModel::model();
            $conMenosDiez->resetAll();
            $conMenosDiez->select()->where(new WhereSegment([
                WhereItem::like('username', "{$marca}%", WhereItem::AND_OPERATOR),
                WhereItem::isEqual('organization', OrganizationMapper::INITIAL_ID_GLOBAL),
            ]))->execute();
            $cuantosMenosDiez = count((array) $conMenosDiez->result());
            $check($cuantosMenosDiez === 0, 'a4 ningún usuario de esta prueba quedó en la organización global', "con -10: {$cuantosMenosDiez}");
        }

        //─── r · La organización la fija el servidor ───────────────────────────────────────────────────
        echoTerminal('[r] La organización solo la fijan el cifrado o la que se crea; la global y una inexistente se rechazan');
        $mensajeObligatoria = __(\PiecesPHP\UserSystem\Controllers\UsersController::LANG_GROUP, 'Debe seleccionar una organización.');
        $tipoGeneral = BaseHashEncryption::encryptBidirectionalHash((string) UsersModel::TYPE_USER_GENERAL);
        $mensajeDe = fn(mixed $cuerpo): string => is_array($cuerpo) ? (string) ($cuerpo['message'] ?? '') : '';
        //Sin cifrado, la organización del cuerpo no cuenta: una que existe se queda fuera.
        $check($organizacionCanario !== null && $organizacionCanario->id !== null, 'r0 CANARIO: hay una organización existente a la que apuntar');
        if ($sinOrganizacion !== null) {
            $omitir('r1 y r3', $sinOrganizacion);
        } else {
            [$cuerpoR1, $textoR1] = $alta(['__sufijo' => 'r1', 'userType' => $tipoGeneral, 'organization' => (string) ($organizacionCanario->id ?? '')]);
            $usuarioR1 = $usuario('r1');
            if ($usuarioR1 !== null) { $creados['usuarios'][] = (string) $usuarioR1->username; }
            $check(($cuerpoR1['success'] ?? null) === false && $mensajeDe($cuerpoR1) === $mensajeObligatoria, 'r1 DISCRIMINANTE: «organization» sin cifrar no cuenta: falla por organización obligatoria', mb_substr($textoR1, 0, 200));
            $check($usuarioR1 === null, 'r1 y no queda usuario', $usuarioR1 !== null ? 'en ' . var_export($usuarioR1->organization, true) : '');
            [$cuerpoR3, $textoR3] = $alta(['__sufijo' => 'r3', 'userType' => $tipoGeneral, 'organizationID' => BaseHashEncryption::encryptBidirectionalHash((string) OrganizationMapper::INITIAL_ID_GLOBAL)]);
            $usuarioR3 = $usuario('r3');
            if ($usuarioR3 !== null) { $creados['usuarios'][] = (string) $usuarioR3->username; }
            $check(($cuerpoR3['success'] ?? null) === false && $mensajeDe($cuerpoR3) === $mensajeObligatoria, 'r3 DISCRIMINANTE: la organización global, aunque llegue cifrada, falla por organización obligatoria', mb_substr($textoR3, 0, 200));
            $check($usuarioR3 === null, 'r3 y no queda usuario', $usuarioR3 !== null ? 'en ' . var_export($usuarioR3->organization, true) : '');
        }
        if ($sinOrganizacion !== null) {
            $omitir('r4', $sinOrganizacion);
        } else {
            $inexistente = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM ' . OrganizationMapper::TABLE)->fetchColumn();
            $registroErrores = rtrim((string) constant('LOG_ERRORS_PATH'), '/\\') . '/error.log.jsonl';
            $lineasRegistro = fn(): int => is_file($registroErrores) ? count(file($registroErrores) ?: []) : 0;
            $lineasAntes = $lineasRegistro();
            [$cuerpoR4, $textoR4] = $alta(['__sufijo' => 'r4', 'userType' => $tipoGeneral, 'organizationID' => BaseHashEncryption::encryptBidirectionalHash((string) $inexistente)]);
            $usuarioR4 = $usuario('r4');
            if ($usuarioR4 !== null) { $creados['usuarios'][] = (string) $usuarioR4->username; }
            $mensajeR4 = $mensajeDe($cuerpoR4);
            $check(($cuerpoR4['success'] ?? null) === false && $mensajeR4 === __(\PiecesPHP\UserSystem\Controllers\UsersController::LANG_GROUP, 'La organización indicada no existe.'), 'r4 DISCRIMINANTE: una organización que no existe da su mensaje de validación', mb_substr($textoR4, 0, 200));
            $check(preg_match('~ERR-\d{8}-[A-Z0-9]{6}~', $mensajeR4) !== 1 && $lineasRegistro() === $lineasAntes, 'r4 sin código de error y sin escribir en error.log.jsonl', "{$lineasAntes} → " . $lineasRegistro());
            $check($usuarioR4 === null, 'r4 y no queda usuario');
        }
        echoTerminal(' ');

        echoTerminal('[apagada] API_PUBLIC_SIGNUP de fábrica: la ruta no existe y no se crea nada');
        if ((bool) constant('API_PUBLIC_SIGNUP')) {
            $motivoApagada = 'el alta pública está encendida en esta instalación: estos casos miden el valor de fábrica';
            $omitir('a0', $motivoApagada);
            $omitir('a1', $motivoApagada);
            $omitir('a2 (apagada)', $motivoApagada);
        } else {
            $check(API_PUBLIC_SIGNUP === false, 'a0 de fábrica viene apagada');
            $rechazada = false;
            try {
                (new APIController())->usersActions($peticion([
                    'email' => "{$marca}-apagada@example.com", 'password' => 'zz-Clave-Api-1', 'passwordConfirm' => 'zz-Clave-Api-1',
                    'firstName' => 'Zz', 'firstLastName' => 'Prueba', 'phoneCode' => '+57', 'phoneNumber' => '3000000000',
                ]), new ResponseRoute());
            } catch (\Throwable $e) {
                //Fuera del enrutador, NotFoundException lanza al pedir el contexto de la ruta: lo que importa es que no sigue.
                $rechazada = true;
            }
            $check($rechazada, 'a1 apagada, responde como una ruta que no existe');
            $check($usuario('apagada') === null, 'a2 y no crea el usuario');
        }
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        echoTerminal(' ');
        echoTerminal('[z1] Los registros de la prueba');
        echoTerminal('   usuarios creados: ' . (count($creados['usuarios']) > 0 ? implode(', ', $creados['usuarios']) : 'ninguno'));
        echoTerminal('   organizaciones creadas: ' . (count($creados['organizaciones']) > 0 ? implode(', ', $creados['organizaciones']) : 'ninguna'));
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $restosUsuarios = UsersModel::model();
        $restosUsuarios->resetAll();
        $restosUsuarios->select()->where(new WhereSegment([WhereItem::like('username', "{$marca}%")]))->execute();
        $restosOrganizaciones = OrganizationMapper::model();
        $restosOrganizaciones->resetAll();
        $restosOrganizaciones->select()->where(new WhereSegment([WhereItem::like('name', "{$marca}%")]))->execute();
        $cuantosUsuarios = count((array) $restosUsuarios->result());
        $cuantasOrganizaciones = count((array) $restosOrganizaciones->result());
        $check($cuantosUsuarios === 0 && $cuantasOrganizaciones === 0, 'z1 la transacción se revirtió: 0 usuarios y 0 organizaciones de la prueba', "usuarios {$cuantosUsuarios}, organizaciones {$cuantasOrganizaciones}");
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS, {$skipped} OMITIDAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS, {$skipped} OMITIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('P37/P39: las dos altas por API que fallan —la organización que no se puede crear y el tipo que exige organización—, con sus canarios. NO envía correo: un alta que falla se corta antes del envío; las que salen bien están en core/api-register-mail.')->setEffects([CliActions::EFFECT_DATABASE])->register();
