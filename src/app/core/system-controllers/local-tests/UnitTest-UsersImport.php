<?php

//Importación de usuarios sobre DataTransfer: todo o nada en transacción, prioridad de tipos y contraseñas que solo salen una vez.
//Escribe usuarios zz-prueba-imp-* y sus perfiles, y los borra en el finally: db-backup antes.
//@areas src/app/classes/DataImportExportUtility/
//@requires-module Organizations\OrganizationsRoutes
//@requires-config type:2

use DataImportExportUtility\Definitions\UsersImportDefinition;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\DataTransfer\Import\ImportReport;
use PiecesPHP\Core\DataTransfer\Import\ImportRunner;
use PiecesPHP\Core\DataTransfer\Source\ArrayRowSource;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;

CliActions::make('unit-tests:core/users-import', function ($args) {

    echoTerminal("\e[33m[TEST:UsersImport] Importador de usuarios sobre DataTransfer\e[39m");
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

    $marca = bin2hex(random_bytes(3));
    $prefijo = "zz-prueba-imp-{$marca}";
    $previoUsuario = get_config('current_user');
    $previoGuardado = get_config('pcsphp_current_user_stored');

    $usuariosDelPrefijo = function (string $patron): array {
        $modelo = UsersModel::model();
        $modelo->resetAll();
        $modelo->select()->where(new WhereSegment([WhereItem::like('username', "{$patron}%")]))->execute();
        return array_values((array) $modelo->result());
    };
    //Sin distinguir mayúsculas (la columna sí distingue): un usuario guardado con mayúsculas también es de la prueba.
    $idsDelPrefijo = fn(string $patron): array => array_map('intval', UsersModel::model()->getDatabase()->query('SELECT id FROM `' . UsersModel::TABLE . '` WHERE LOWER(username) LIKE ' . UsersModel::model()->getDatabase()->quote(mb_strtolower($patron) . '%'))->fetchAll(\PDO::FETCH_COLUMN));
    $borrarPrefijo = function (?string $patron = null) use ($prefijo, $idsDelPrefijo): void {
        //Los perfiles PRIMERO: su `createdBy` apunta a quien importó, que también es un usuario de la prueba.
        $ids = $idsDelPrefijo($patron ?? $prefijo);
        if (count($ids) === 0) {
            return;
        }
        $perfiles = UserProfileMapper::model();
        $perfiles->resetAll();
        $perfiles->delete(new WhereSegment([new WhereItem('belongsTo', WhereItem::IN_OPERATOR, '(' . implode(',', $ids) . ')')]))->execute();
        //El acceso de p9 deja su sesión y su intento, que apuntan al usuario.
        $database = UsersModel::model()->getDatabase();
        $database->exec('DELETE FROM `' . UserSessions::TABLE . '` WHERE userID IN (' . implode(',', $ids) . ')');
        $database->exec('DELETE FROM `' . LoginAttemptsModel::TABLE . '` WHERE userID IN (' . implode(',', $ids) . ')');
        $database->exec('DELETE FROM `' . UsersModel::TABLE . '` WHERE id IN (' . implode(',', $ids) . ')');
    };
    $como = function (?int $id): void {
        set_config('current_user', $id === null ? null : (object) ['id' => $id]);
        set_config('pcsphp_current_user_stored', null);
    };
    $correr = function (array $headers, array $rows): ImportReport {
        return (new ImportRunner())->run(new UsersImportDefinition(), new ArrayRowSource($headers, $rows));
    };
    $cabeceras = ['Usuario', 'correo electrónico', 'nombre', 'Primer apellido', 'Contraseña', 'id', 'zz_desconocida', 'código de organización'];
    //El código entra por el ALIAS de la columna, que es como lo escribirá quien rellene la plantilla.
    $fila = null;

    try {
        $root = UsersModel::model();
        $root->resetAll();
        $root->select()->where(new WhereSegment([new WhereItem('type', WhereItem::EQUAL_OPERATOR, UsersModel::TYPE_USER_ROOT)]))->execute();
        $filasRoot = (array) $root->result();
        $idRoot = isset($filasRoot[0]->id) ? (int) $filasRoot[0]->id : null;
        $check($idRoot !== null, 'banco: hay un usuario root para importar como él');
        $como($idRoot);

        //P62: las filas nombran su organización por CÓDIGO. El banco crea una para no depender de la global.
        $organizacionPrueba = \Organizations\Controllers\OrganizationsController::createOrganization([
            'name' => "{$prefijo}-org",
            'nit' => "{$prefijo}-nit",
        ]);
        $idOrganizacion = $organizacionPrueba !== null && $organizacionPrueba->id !== null ? (int) $organizacionPrueba->id : 0;
        $codigoOrganizacion = $organizacionPrueba !== null ? (string) $organizacionPrueba->code : '';
        $check($idOrganizacion > 0 && \Organizations\Mappers\OrganizationMapper::codeIsWellFormed($codigoOrganizacion), 'banco: hay una organización de prueba con su código', $codigoOrganizacion);
        $fila = fn(string $sufijo, ?string $clave = null, array $extra = []) => array_merge(["{$prefijo}-{$sufijo}", "{$prefijo}-{$sufijo}@example.com", 'Zz', 'Prueba', $clave, '999999', 'x', $codigoOrganizacion], $extra);

        //─── 1/6 + 2/6 · Cabeceras y archivo válido ─────────────────────────────────────────────────────
        echoTerminal('[1-2/6] Cabeceras por etiqueta y alias; archivo válido de tres filas');
        $antesLogs = [];
        foreach (['error.plain.log', 'error.log.jsonl', 'error.unique.message.log'] as $log) {
            $ruta = basepath("app/logs/{$log}");
            $antesLogs[$log] = is_file($ruta) ? (int) filesize($ruta) : 0;
        }
        $informe = $correr($cabeceras, [$fila('a', 'zz-Clave-Dada-1'), $fila('b'), $fila('c')]);
        $creados = $usuariosDelPrefijo($prefijo);
        $json = (string) json_encode($informe, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $check($informe->persisted() && count($creados) === 3, 'p1-p2 persisted y 3 usuarios creados (id y columna desconocida ignoradas)', $json);
        $porUsuario = [];
        foreach ($creados as $creado) {
            $porUsuario[$creado->username] = $creado;
        }
        $check(isset($porUsuario["{$prefijo}-a"]) && password_verify('zz-Clave-Dada-1', (string) $porUsuario["{$prefijo}-a"]->password) && (int) $porUsuario["{$prefijo}-a"]->id !== 999999, 'p2 la contraseña dada se guarda como hash verificable y el id del archivo no se usa');
        $conPerfil = count(array_filter($creados, fn($u) => UserProfileMapper::getProfile((int) $u->id) !== null));
        //P62: ya no caen en la organización global. Están en la del CÓDIGO que traen las filas, y eso es b1.
        $sinOrganizacionGeneral = \Terminal\ConfigConditions::unmet('general-organization');
        $sinPerfilNiOrganizacion = \Terminal\ConfigConditions::unmet('general-profile') ?? $sinOrganizacionGeneral;
        if ($sinPerfilNiOrganizacion !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m p2/b1: {$sinPerfilNiOrganizacion}.");
        } else {
            $check($conPerfil === 3 && count(array_filter($creados, fn($u) => (int) $u->type === UsersModel::TYPE_USER_GENERAL && (int) $u->organization === $idOrganizacion)) === 3, 'p2/b1 los 3 tienen perfil, tipo general y la organización del código que traían');
        }
        $artefacto = $informe->artifacts();
        $fichas = $artefacto !== null ? $artefacto->content() : '';
        $check($artefacto !== null && substr_count($fichas, 'class="card"') === 2 && str_contains($fichas, "{$prefijo}-b") && str_contains($fichas, "{$prefijo}-c") && !str_contains($fichas, "{$prefijo}-a<"), 'p2 el artefacto trae 2 fichas: las de b y c, que no traían contraseña', $artefacto !== null ? $artefacto->filename() : 'sin artefacto');
        $generadasValidas = 0;
        $generadas = [];
        foreach (['b', 'c'] as $s) {
            $usuario = "{$prefijo}-{$s}";
            if (preg_match('#<dd>' . preg_quote($usuario, '#') . '</dd><dt>[^<]*</dt><dd>([^<]+)</dd>#u', $fichas, $m) === 1) {
                $clave = htmlspecialchars_decode($m[1], ENT_QUOTES);
                $generadas[] = $clave;
                if (isset($porUsuario[$usuario]) && password_verify($clave, (string) $porUsuario[$usuario]->password)) {
                    $generadasValidas++;
                }
            }
        }
        $check($generadasValidas === 2, 'p2 cada contraseña de las fichas la acepta password_verify contra el hash guardado', "válidas {$generadasValidas}");
        $check(count($generadas) === 2 && count(array_filter($generadas, fn($c) => str_contains($json, $c))) === 0 && !str_contains($json, 'zz-Clave-Dada-1') && !str_contains($json, 'credenciales'), 'p2 el JSON del informe no contiene ninguna contraseña ni el artefacto');
        echoTerminal(' ');

        //─── 5/6 · Logs ─────────────────────────────────────────────────────────────────────────────────
        echoTerminal('[5/6] Las contraseñas generadas no llegan a los logs');
        $enLogs = [];
        foreach ($antesLogs as $log => $tamano) {
            $ruta = basepath("app/logs/{$log}");
            $nuevo = is_file($ruta) ? (string) file_get_contents($ruta, false, null, $tamano) : '';
            foreach ($generadas as $clave) {
                if ($clave !== '' && str_contains($nuevo, $clave)) {
                    $enLogs[] = $log;
                }
            }
        }
        $check(count($generadas) === 2 && count($enLogs) === 0, 'p5 ninguna contraseña generada en error.plain.log, error.log.jsonl ni error.unique.message.log', implode(', ', $enLogs));
        echoTerminal(' ');

        //─── 3/6 · Todo o nada ──────────────────────────────────────────────────────────────────────────
        echoTerminal('[3/6] Todo o nada: la tercera fila se rechaza y no queda ninguna');
        //La tercera trae una organización que no existe. Antes lo rechazaba la clave ajena de la base; desde P62 lo
        //rechaza persist() antes de llegar a ella. Se llama a persist() directamente, sin validación, como siempre.
        $parseada = fn(int $pos, string $s, ?string $org) => new \PiecesPHP\Core\DataTransfer\Import\ParsedRow($pos, ['username' => "{$prefijo}-{$s}", 'email' => "{$prefijo}-{$s}@example.com", 'firstname' => 'Zz', 'secondname' => null, 'first_lastname' => 'Prueba', 'second_lastname' => null, 'password' => null, 'type' => null, 'organization' => $org]);
        if ($sinOrganizacionGeneral !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m p3: {$sinOrganizacionGeneral}.");
        } else {
            $mensaje = null;
            try {
                (new UsersImportDefinition())->persist([$parseada(1, 't1', $codigoOrganizacion), $parseada(2, 't2', $codigoOrganizacion), $parseada(3, 't3', '987654321')]);
            } catch (\PiecesPHP\Core\DataTransfer\Import\ImportPersistException $e) {
                $mensaje = $e->getMessage();
            }
            $check($mensaje === 'No se pudo guardar la importación; no se guardó ningún usuario.' && count($usuariosDelPrefijo("{$prefijo}-t")) === 0, 'p3 la tercera se rechaza: ImportPersistException y 0 usuarios de las tres filas', var_export($mensaje, true) . ' · creados ' . count($usuariosDelPrefijo("{$prefijo}-t")));
        }
        echoTerminal(' ');

        //─── 4/6 · Filas inválidas ──────────────────────────────────────────────────────────────────────
        echoTerminal('[4/6] Filas inválidas');
        $cabecerasCompletas = ['username', 'email', 'firstname', 'first_lastname', 'type', 'organization'];
        $base = fn(string $s, array $extra = []) => array_replace(["{$prefijo}-v{$s}", "{$prefijo}-v{$s}@example.com", 'Zz', 'Prueba', null, $codigoOrganizacion], $extra);
        $informe = $correr($cabecerasCompletas, [
            $base('1'),
            $base('2', [1 => 'no-es-correo']),
            $base('3', [0 => "{$prefijo}-a"]),
            $base('4', [1 => "{$prefijo}-v1@example.com"]),
            $base('5', [4 => (string) UsersModel::TYPE_USER_ADMIN_GRAL]),
            $base('6', [5 => '987654321']),
            $base('7', [4 => 'usuario general']),
            $base('9', [0 => "{$prefijo}-v9 con espacio"]),
            $base('10', [1 => '"zz-v10"@example.com']),
            $base('11', [0 => mb_strtoupper("{$prefijo}-a")]),
        ]);
        $errores = [];
        foreach ($informe->rowResults() as $r) {
            $errores[$r->position()] = implode(' | ', $r->errors());
        }
        $check(!$informe->persisted() && count($usuariosDelPrefijo("{$prefijo}-v")) === 0, 'p4 persisted false y 0 creados', json_encode($errores, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $sinEtiqueta = \Terminal\ConfigConditions::unmet('factory-label:' . UsersModel::TYPE_USER_GENERAL);
        if ($sinEtiqueta !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m p4 filas 1 y 7: {$sinEtiqueta}.");
        } else {
            $check(($errores[1] ?? '') === '' && ($errores[7] ?? '') === '', 'p4 las filas 1 y 7 (tipo por nombre) son válidas');
        }
        $mensajeUsuario = fn(string $valor): string => sprintf(__(UsersImportDefinition::LANG_GROUP, 'Usuario: «%s» solo admite letras sin tildes, números y los signos . _ @ + -, de 3 a 255 caracteres.'), $valor);
        $mensajeCorreo = fn(string $valor): string => sprintf(__(UsersImportDefinition::LANG_GROUP, 'Correo: «%s» no es válido: sin comillas, espacios ni los signos < y >.'), $valor);
        $check(str_contains($errores[2] ?? '', $mensajeCorreo('no-es-correo')), 'p4 fila 2: correo mal formado, con su etiqueta y su valor', $errores[2] ?? '');
        $check(str_contains($errores[8] ?? '', $mensajeUsuario("{$prefijo}-v9 con espacio")), 'p4 fila 8: un nombre de usuario con espacio se rechaza, con su etiqueta y su valor (H542)', $errores[8] ?? '');
        $check(str_contains($errores[9] ?? '', $mensajeCorreo('"zz-v10"@example.com')), 'p4 fila 9: un correo con comillas dobles, que FILTER_VALIDATE_EMAIL acepta, se rechaza (H542)', $errores[9] ?? '');
        $check(str_contains($errores[10] ?? '', 'ya existe') && str_contains($errores[10] ?? '', 'se repite en la fila 4'), 'p4 fila 10: un usuario que solo difiere en mayúsculas es duplicado, de la base y de la fila 3 del archivo (H542)', $errores[10] ?? '');
        $check(str_contains($errores[3] ?? '', 'ya existe'), 'p4 fila 3: usuario duplicado en la base');
        $check(str_contains($errores[4] ?? '', 'se repite en la fila 2'), 'p4 fila 4: correo duplicado dentro del archivo, citando la fila del ARCHIVO (la 1 son los títulos)');
        $check(str_contains($errores[5] ?? '', 'no se puede importar'), 'p4 fila 5: tipo administrador, fuera de IMPORTABLE_TYPES');
        if ($sinOrganizacionGeneral !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m p4/b2: {$sinOrganizacionGeneral}.");
        } else {
            $check(str_contains($errores[6] ?? '', 'Organización: «987654321» no es el código ni el id de ninguna organización') && !str_contains($errores[6] ?? '', 'la fila'), 'p4/b2 fila 6: la organización no existe; el mensaje nombra el código y no la fila (la dice la tabla)', $errores[6] ?? '');
        }

        //Quien importa es un usuario general: el tipo general tiene su misma prioridad.
        $general = $porUsuario["{$prefijo}-b"] ?? null;
        $como($general !== null ? (int) $general->id : null);
        $informe = $correr($cabecerasCompletas, [$base('8', [4 => (string) UsersModel::TYPE_USER_GENERAL])]);
        $errorPrioridad = implode(' | ', ($informe->rowResults()[0] ?? null)?->errors() ?? []);
        $check($general !== null && !$informe->persisted() && str_contains($errorPrioridad, 'no tienes permiso'), 'p4 tipo con la misma prioridad que quien importa → error de fila', $errorPrioridad);

        //p7 (H522 n): la contraseña, con las reglas del alta (sin byte nulo, como mucho 72 bytes), y las iniciales con tilde.
        $cabecerasClave = ['username', 'email', 'firstname', 'first_lastname', 'password', 'organization'];
        $informe = $correr($cabecerasClave, [
            ["{$prefijo}-n1", "{$prefijo}-n1@example.com", 'Zz', 'Prueba', "zz\0nula", $codigoOrganizacion],
            ["{$prefijo}-n2", "{$prefijo}-n2@example.com", 'Zz', 'Prueba', str_repeat('a', 73), $codigoOrganizacion],
        ]);
        $erroresClave = [];
        foreach ($informe->rowResults() as $r) {
            $erroresClave[$r->position()] = implode(' | ', $r->errors());
        }
        $check(!$informe->persisted() && count($usuariosDelPrefijo("{$prefijo}-n")) === 0 && str_contains($erroresClave[1] ?? '', 'Contraseña') && str_contains($erroresClave[2] ?? '', 'Contraseña'), 'p7 DISCRIMINANTE: una contraseña con un byte nulo o de más de 72 bytes es un error de su fila y no se importa nada', json_encode($erroresClave, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $informe = $correr($cabecerasClave, [["{$prefijo}-n3", "{$prefijo}-n3@example.com", 'josé ñúñez', 'MCDONALD', str_repeat('a', 72), $codigoOrganizacion]]);
        $importado = $usuariosDelPrefijo("{$prefijo}-n3");
        $check($informe->persisted() && count($importado) === 1 && $importado[0]->firstname === 'José Ñúñez' && $importado[0]->firstLastname === 'MCDONALD', 'p8 DISCRIMINANTE: «josé ñúñez» se importa «José Ñúñez» y «MCDONALD» se queda; 72 bytes sí caben', count($importado) === 1 ? "{$importado[0]->firstname} · {$importado[0]->firstLastname}" : 'creados ' . count($importado));

        //p10: un usuario de antes guardado con mayúsculas tampoco admite un gemelo en minúsculas.
        $deAntes = new UsersModel();
        $deAntes->username = mb_strtoupper("{$prefijo}-antes");
        $deAntes->email = mb_strtoupper("{$prefijo}-antes@example.com");
        $deAntes->password = password_hash('zz-Clave-Antes-1', \PASSWORD_DEFAULT);
        $deAntes->firstname = 'Zz';
        $deAntes->firstLastname = 'Antes';
        $deAntes->type = UsersModel::TYPE_USER_GENERAL;
        $deAntes->status = UsersModel::STATUS_USER_ACTIVE;
        $deAntes->failedAttempts = 0;
        $deAntes->organization = $idOrganizacion;
        $deAntes->createdAt = new \DateTime();
        $deAntes->modifiedAt = $deAntes->createdAt;
        $deAntes->save();
        $informe = $correr($cabecerasClave, [["{$prefijo}-antes", "{$prefijo}-antes@example.com", 'Zz', 'Prueba', null, $codigoOrganizacion]]);
        $erroresAntes = implode(' | ', ($informe->rowResults()[0] ?? null)?->errors() ?? []);
        $check(!$informe->persisted() && str_contains($erroresAntes, 'Usuario: «') && str_contains($erroresAntes, 'Correo: «'), 'p10 un usuario y un correo guardados con mayúsculas antes de la regla son duplicados de su versión en minúsculas', $erroresAntes);

        //p9 (H542): con mayúsculas en el archivo se guarda en minúsculas, y entra escribiéndolo como venía (el acceso baja la entrada).
        $comoMayusculas = mb_strtoupper("{$prefijo}-may");
        $informe = $correr($cabecerasClave, [[$comoMayusculas, mb_strtoupper("{$prefijo}-may@example.com"), 'Zz', 'Prueba', 'zz-Clave-May-1', $codigoOrganizacion]]);
        $importado = $usuariosDelPrefijo("{$prefijo}-may");
        $check($informe->persisted() && count($importado) === 1 && $importado[0]->username === "{$prefijo}-may" && $importado[0]->email === "{$prefijo}-may@example.com", 'p9 un usuario y un correo con mayúsculas se guardan en minúsculas', count($importado) === 1 ? "{$importado[0]->username} · {$importado[0]->email}" : 'creados ' . count($importado));
        $ipPrevia = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '198.51.100.231';
        try {
            $peticion = (new \PiecesPHP\Core\Routing\RequestRoute('POST', (new \Slim\Psr7\Factory\UriFactory())->createUri('http://localhost/zz-prueba-imp'), new \Slim\Psr7\Headers(), [], [], (new \Slim\Psr7\Factory\StreamFactory())->createStream('')))->withParsedBody(['username' => $comoMayusculas, 'password' => 'zz-Clave-May-1', 'overwriteSession' => true]);
            $acceso = (array) json_decode((string) (new UsersController())->login($peticion, new \PiecesPHP\Core\Routing\ResponseRoute())->getBody(), true);
        } finally {
            if ($ipPrevia === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $ipPrevia;
            }
            UsersModel::model()->getDatabase()->exec("DELETE FROM `" . LoginAttemptsModel::TABLE . "` WHERE ip = '198.51.100.231'");
        }
        $check(($acceso['auth'] ?? null) === true, 'p9 y entra escribiendo el usuario con las mayúsculas del archivo', mb_substr(json_encode($acceso) ?: '', 0, 160));
        $como($idRoot);
        echoTerminal(' ');

        //─── 6/6 · Fichas ───────────────────────────────────────────────────────────────────────────────
        echoTerminal('[6/6] Las fichas escapan');
        $html = UsersImportDefinition::credentialsSheet([['name' => 'zz"<b>', 'username' => 'zz<i>', 'password' => 'a&b']]);
        $check(str_contains($html, 'zz&quot;&lt;b&gt;') && str_contains($html, 'zz&lt;i&gt;') && str_contains($html, 'a&amp;b') && !str_contains($html, '<b>') && !str_contains($html, 'http-equiv') && !preg_match('#(src|href)\s*=#i', $html), 'p6 nombre, usuario y contraseña escapados; sin recursos externos');

        echoTerminal(' ');

        //─── P62 · La organización, por código ──────────────────────────────────────────────────────────
        echoTerminal('[P62] La organización se exige, y se nombra por su código');
        //b3: la fila no la trae y quien importa SÍ tiene: la hereda.
        if ($sinOrganizacionGeneral !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b3: {$sinOrganizacionGeneral}.");
        } else {
            $conOrganizacion = $porUsuario["{$prefijo}-a"] ?? null;
            $como($conOrganizacion !== null ? (int) $conOrganizacion->id : null);
            $informe = $correr($cabecerasCompletas, [$base('h1', [5 => null])]);
            $heredado = $usuariosDelPrefijo("{$prefijo}-vh1");
            $check(
                $conOrganizacion !== null && $informe->persisted() && count($heredado) === 1 && (int) $heredado[0]->organization === $idOrganizacion,
                'b3 sin organización en la fila, hereda la de quien importa',
                count($heredado) === 1 ? 'organización ' . var_export($heredado[0]->organization, true) : 'creados ' . count($heredado)
            );
            $como($idRoot);
        }

        //b4: la fila no la trae y quien importa TAMPOCO tiene: la fila falla, y lo dice.
        //Se fabrica el importador: el root de esta base tiene la organización global, así que no sirve de ejemplo.
        $sinOrganizacion = new UsersModel();
        $sinOrganizacion->username = "{$prefijo}-importador";
        $sinOrganizacion->email = "{$prefijo}-importador@example.com";
        $sinOrganizacion->password = password_hash('zz-Clave-Imp-1', \PASSWORD_DEFAULT);
        $sinOrganizacion->firstname = 'Zz';
        $sinOrganizacion->secondname = '';
        $sinOrganizacion->firstLastname = 'Prueba';
        $sinOrganizacion->secondLastname = '';
        $sinOrganizacion->type = UsersModel::TYPE_USER_ADMIN_GRAL;
        $sinOrganizacion->status = UsersModel::STATUS_USER_ACTIVE;
        $sinOrganizacion->failedAttempts = 0;
        $sinOrganizacion->createdAt = new \DateTime();
        $sinOrganizacion->modifiedAt = $sinOrganizacion->createdAt;
        $sinOrganizacion->save();
        $como((int) $sinOrganizacion->id);
        $check($sinOrganizacion->id !== null && getLoggedFrameworkUser(true)?->organization === null, 'b4 el importador de la prueba no tiene organización', var_export(getLoggedFrameworkUser()?->organization, true));
        if ($sinOrganizacionGeneral !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b4 (sin herencia no se importa): {$sinOrganizacionGeneral}.");
        } else {
            $informe = $correr($cabecerasCompletas, [$base('h2', [5 => null])]);
            $errorSinOrganizacion = implode(' | ', ($informe->rowResults()[0] ?? null)?->errors() ?? []);
            $check(!$informe->persisted() && count($usuariosDelPrefijo("{$prefijo}-vh2")) === 0, 'b4 sin organización y sin herencia: no se importa nada');
            $check(
                str_contains($errorSinOrganizacion, 'Organización: no trae ninguna') && str_contains($errorSinOrganizacion, 'hay que poner su código') && !str_contains($errorSinOrganizacion, 'la fila'),
                'b4 y el mensaje dice qué hacer, sin la fila (la dice la tabla)',
                $errorSinOrganizacion
            );
        }
        $como($idRoot);

        //b5: un tipo que NO requiere organización no la necesita. Por la vía normal es inalcanzable —IMPORTABLE_TYPES
        //solo deja el usuario general—, así que se comprueba donde vive la regla: persist().
        if ($sinOrganizacionGeneral !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b5 (el tipo importable la requiere): {$sinOrganizacionGeneral}.");
        } else {
            $check(UserTypes::requiresOrganization(UsersModel::TYPE_USER_GENERAL) && UsersImportDefinition::IMPORTABLE_TYPES === [UsersModel::TYPE_USER_GENERAL], 'b5 el único tipo importable SÍ requiere organización: por la vía normal no hay caso exento');
        }
        $sinRequerir = new \PiecesPHP\Core\DataTransfer\Import\ParsedRow(1, ['username' => "{$prefijo}-tr1", 'email' => "{$prefijo}-tr1@example.com", 'firstname' => 'Zz', 'secondname' => null, 'first_lastname' => 'Prueba', 'second_lastname' => null, 'password' => null, 'type' => (string) UsersModel::TYPE_USER_ROOT, 'organization' => null]);
        $errorExento = null;
        try {
            (new UsersImportDefinition())->persist([$sinRequerir]);
        } catch (\Throwable $e) {
            $errorExento = $e;
        }
        $exento = $usuariosDelPrefijo("{$prefijo}-tr1");
        $check($errorExento === null && count($exento) === 1 && $exento[0]->organization === null, 'b5 un tipo exento se guarda sin organización y sin quejarse', $errorExento !== null ? get_class($errorExento) . ': ' . mb_substr($errorExento->getMessage(), 0, 120) : 'organización ' . var_export(count($exento) === 1 ? $exento[0]->organization : 'sin fila', true));

        //─── H797 · El tipo, con la regla de «Agregar usuario» ───────────────────────────────────────────
        //Lo que «Agregar usuario» no ofrecería (UsersController::offersTypeToCreate()) tampoco se importa, con tipo o sin él.
        echoTerminal('[H797] Lo que no ofrece «Agregar usuario» no se importa');
        $erroresDe = function (ImportReport $informe): array {
            $errores = [];
            foreach ($informe->rowResults() as $r) {
                $errores[$r->position()] = implode(' | ', $r->errors());
            }
            return $errores;
        };
        $como($idRoot);
        try {
            UserTypes::fromArray(['types' => [], 'retire' => []]);
            $informe = $correr($cabecerasCompletas, [$base('k1'), $base('k2', [4 => (string) UsersModel::TYPE_USER_GENERAL])]);
            $check($informe->persisted() && count($usuariosDelPrefijo("{$prefijo}-vk1")) === 1 && count($usuariosDelPrefijo("{$prefijo}-vk2")) === 1, 'h797a CONTROL: con los tipos de fábrica, root importa un general sin tipo en la fila y otro con el tipo escrito', json_encode($erroresDe($informe), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            //El general deja de crearse: ni escrito ni por omisión.
            UserTypes::fromArray(['types' => [['id' => UsersModel::TYPE_USER_GENERAL, 'creatable' => false]], 'retire' => []]);
            $check(UserTypes::errors() === [] && !UserTypes::isCreatable(UsersModel::TYPE_USER_GENERAL), 'h797b CANARIO: el juguete aplica (el general no se crea)', implode(' | ', UserTypes::errors()));
            $informe = $correr($cabecerasCompletas, [$base('k3'), $base('k4', [4 => (string) UsersModel::TYPE_USER_GENERAL])]);
            $errores = $erroresDe($informe);
            $check(
                !$informe->persisted() && count($usuariosDelPrefijo("{$prefijo}-vk3")) === 0 && count($usuariosDelPrefijo("{$prefijo}-vk4")) === 0
                    && str_contains($errores[1] ?? '', 'no se puede crear en esta instalación') && str_contains($errores[2] ?? '', 'no se puede crear en esta instalación'),
                'h797b DISCRIMINANTE: un tipo que no se crea se rechaza, sin tipo en la fila (el de omisión) y con él escrito',
                json_encode($errores, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            );
        } finally {
            UserTypes::reload();
        }

        //Quien importa no tiene autoridad sobre el general: su tipo tiene MENOS prioridad (Google Play, -50). Escrito, ya
        //lo frenaba la prioridad; sin tipo en la fila, no lo frenaba nada.
        $sinAutoridad = new UsersModel();
        $sinAutoridad->username = "{$prefijo}-gp";
        $sinAutoridad->email = "{$prefijo}-gp@example.com";
        $sinAutoridad->password = password_hash('zz-Clave-Gp-1', \PASSWORD_DEFAULT);
        $sinAutoridad->firstname = 'Zz';
        $sinAutoridad->secondname = '';
        $sinAutoridad->firstLastname = 'Prueba';
        $sinAutoridad->secondLastname = '';
        $sinAutoridad->type = UsersModel::TYPE_USER_GOOGLE_PLAY;
        $sinAutoridad->status = UsersModel::STATUS_USER_ACTIVE;
        $sinAutoridad->failedAttempts = 0;
        $sinAutoridad->createdAt = new \DateTime();
        $sinAutoridad->modifiedAt = $sinAutoridad->createdAt;
        $sinAutoridad->save();
        $como($sinAutoridad->id !== null ? (int) $sinAutoridad->id : null);
        $check($sinAutoridad->id !== null && !(new UsersModel((int) $sinAutoridad->id))->hasAuthorityOver(UsersModel::TYPE_USER_GENERAL), 'h797c CANARIO: el importador de la prueba no tiene autoridad sobre el general');
        $informe = $correr($cabecerasCompletas, [$base('k5')]);
        $errores = $erroresDe($informe);
        $check(
            !$informe->persisted() && count($usuariosDelPrefijo("{$prefijo}-vk5")) === 0 && str_contains($errores[1] ?? '', 'no tienes permiso'),
            'h797c DISCRIMINANTE: sin autoridad sobre el tipo de omisión, la fila sin tipo se rechaza',
            json_encode($errores, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );
        $como($idRoot);
        echoTerminal(' ');

        //b6: la exportación nombra la organización por su código, y su archivo se reimporta sin tocarlo. Las etiquetas
        //y los valores son los del archivo —eso lo prueba core/data-transfer-export—, sin depender del formato.
        if ($sinOrganizacionGeneral !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b6: {$sinOrganizacionGeneral}.");
        } else {
            $exportador = new \DataImportExportUtility\Definitions\UsersExportDefinition();
            $contexto = new \PiecesPHP\Core\DataTransfer\Export\ExportContext([], null);
            $columnasExport = $exportador->columns($contexto);
            $etiquetasExport = array_map(fn($c) => $c->label(), $columnasExport);
            $delViaje = ["{$prefijo}-a", "{$prefijo}-b", "{$prefijo}-c"];
            $filasExportadas = [];
            foreach ($exportador->rows($contexto) as $filaExport) {
                if (in_array((string) ($filaExport['username'] ?? ''), $delViaje, true)) {
                    $filasExportadas[] = array_map(fn($c) => $filaExport[$c->key()] ?? null, $columnasExport);
                }
            }
            $indiceOrganizacion = array_search('organization', array_map(fn($c) => $c->key(), $columnasExport), true);
            $celdasOrganizacion = array_map(fn(array $f) => $f[$indiceOrganizacion] ?? null, $filasExportadas);
            $check(count($filasExportadas) > 0 && count(array_filter($celdasOrganizacion, fn($c) => $c === $codigoOrganizacion)) === count($filasExportadas), 'b6 la exportación escribe el CÓDIGO en la columna de organización', (string) json_encode(array_values(array_unique($celdasOrganizacion))));
            $check($indiceOrganizacion !== false && !in_array('organizationCode', array_map(fn($c) => $c->key(), $columnasExport), true), 'b6 y no hay columna aparte: es la misma, con el código dentro');

            //Se retira TODO lo que creó la prueba y se vuelve a importar SU MISMO archivo.
            $exportados = array_map(fn(array $f) => (string) $f[0], $filasExportadas);
            $borrarPrefijo();
            $borrados = count($usuariosDelPrefijo($prefijo));
            $check($borrados === 0 && count($filasExportadas) === 3, 'b6 los usuarios exportados se retiran para el viaje de vuelta', "quedan {$borrados}, filas " . count($filasExportadas));
            $informe = $correr($etiquetasExport, $filasExportadas);
            $devueltos = array_filter($usuariosDelPrefijo($prefijo), fn($u) => in_array((string) $u->username, $exportados, true));
            $enSuOrganizacion = count(array_filter($devueltos, fn($u) => (int) $u->organization === $idOrganizacion));
            $erroresVuelta = [];
            foreach ($informe->rowResults() as $r) {
                if (count($r->errors()) > 0) {
                    $erroresVuelta[] = $r->position() . ': ' . implode(' | ', $r->errors());
                }
            }
            $check($informe->persisted() && count($devueltos) === count($filasExportadas), 'b6 el archivo exportado se reimporta sin tocarlo', implode(' · ', $erroresVuelta) . ' · devueltos ' . count($devueltos) . ' de ' . count($filasExportadas));
            $check($enSuOrganizacion === count($filasExportadas) && count($filasExportadas) > 0, 'b6 y vuelven a la misma organización, por el código del archivo', "en la organización {$enSuOrganizacion} de " . count($filasExportadas));
        }

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        set_config('current_user', $previoUsuario);
        set_config('pcsphp_current_user_stored', $previoGuardado);
        //Antes que las organizaciones de la prueba, sus usuarios de cualquier corrida: si no, la clave foránea lo impide.
        $borrarPrefijo('zz-prueba-imp-');
        $organizaciones = \Organizations\Mappers\OrganizationMapper::model();
        $organizaciones->resetAll();
        $organizaciones->delete(new WhereSegment([WhereItem::like('name', 'zz-prueba-imp-%')]))->execute();
        $restos = count($idsDelPrefijo('zz-prueba-imp-'));
        $organizaciones->resetAll();
        $organizaciones->select()->where(new WhereSegment([WhereItem::like('name', 'zz-prueba-imp-%')]))->execute();
        $restosOrganizaciones = count((array) $organizaciones->result());
        $check($restos === 0 && $restosOrganizaciones === 0, 'z1 limpieza: 0 usuarios zz-prueba-imp-* (y sus perfiles) y 0 organizaciones de la prueba', "usuarios {$restos}, organizaciones {$restosOrganizaciones}");
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El importador de usuarios guarda todo o nada, respeta los tipos importables y entrega las contraseñas generadas una sola vez.')->setEffects([CliActions::EFFECT_DATABASE])->register();
