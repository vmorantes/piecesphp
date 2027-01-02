<?php

//El formulario de una aprobación: 404 si lo aprobado no existe o no tiene manejador, y se pinta sin perfil; la de un
//Eliminado no se lista y el aviso no va al usuario de sistema ni a .invalid; una organización eliminada no se resuelve. Por HTTP. Todo zz-, y se retira.
//@areas src/app/classes/Organizations/
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/
//@requires-module Organizations\OrganizationsRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes
//@lane alone aprobaciones pendientes en el arranque

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use Publications\Mappers\PublicationMapper;
use SystemApprovals\Controllers\SystemApprovalsController;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\Util\Packages\OrganizationApprovalHandler;

CliActions::make('unit-tests:core/approval-forms', function ($args) {

    echoTerminal("\e[33m[TEST:ApprovalForms] El formulario de una aprobación responde 404 o se pinta, nunca 500\e[39m");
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

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que la pantalla de respaldos.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    $database = (new BaseModel())->getDatabase();
    if (!$check($base !== '' && $database !== null, 'c1 hay una base HTTP para pedir y conexión a la base', $base)) {
        return $balance();
    }

    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $cabeceraToken = SessionToken::headerName();
    $formulario = function (int $id) use ($prefijoBase): string {
        $url = SystemApprovalsController::routeName('forms-approval', ['id' => $id], true);
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $pedir = function (string $path, string $jwt, ?array $post = null) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, ($post !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []) + [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}"],
        ]);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };

    $prefijo = 'zz-prueba-aprobaciones-' . bin2hex(random_bytes(3));
    $tabla = SystemApprovalsMapper::TABLE;
    $usuarios = [];
    $aprobaciones = [];
    $organizacion = 0;
    $organizacionesF = [];
    $crearUsuario = function (string $sufijo, int $tipo, ?int $organizacion) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Aprobaciones';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        //Sin organización se deja el campo sin asignar: la columna admite null y es su valor de partida.
        if ($organizacion !== null) {
            $u->organization = $organizacion;
        }
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios[$sufijo] = (int) $u->id;
        return (int) $u->id;
    };
    $sembrar = function (string $referenceTable, string $referenceValue) use ($database, $tabla, $prefijo, &$usuarios, &$aprobaciones): int {
        $ahora = date('Y-m-d H:i:s');
        $database->prepare("INSERT INTO `{$tabla}` (referenceAlias, referenceValue, referenceTable, referenceDate, createdAt, createdBy, status) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute(["{$prefijo}-aprobacion", $referenceValue, $referenceTable, $ahora, $ahora, $usuarios['root'], SystemApprovalsMapper::STATUS_PENDING]);
        $id = (int) $database->lastInsertId();
        $aprobaciones[] = $id;
        return $id;
    };

    try {
        $root = UserSessions::issueToken($crearUsuario('root', UsersModel::TYPE_USER_ROOT, OrganizationMapper::INITIAL_ID_GLOBAL));
        $completo = $crearUsuario('completo', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL);
        $sinOrganizacion = $crearUsuario('sin-org', UsersModel::TYPE_USER_GENERAL, null);
        $noExiste = '2147483000';

        //─── a · Lo aprobado ya no existe ─────────────────────────────────────────────────────────
        echoTerminal('[a] Lo aprobado ya no existe: 404');
        foreach ([PublicationMapper::TABLE => 'una publicación', UsersModel::TABLE => 'un usuario', OrganizationMapper::TABLE => 'una organización'] as $referencia => $que) {
            $respuesta = $pedir($formulario($sembrar($referencia, $noExiste)), $root);
            $check($respuesta['status'] === 404, "a la aprobación de {$que} que ya no existe responde 404", "HTTP {$respuesta['status']}");
        }
        $desconocida = $pedir($formulario($sembrar('zz_tabla_sin_manejador', '1')), $root);
        $check($desconocida['status'] === 404, 'a la de una tabla sin manejador responde 404', "HTTP {$desconocida['status']}");

        //─── b · Un usuario con sus datos a medias ────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[b] Usuarios: el completo es el canario, y el que no tiene organización ni perfil se pinta igual');
        $canario = $pedir($formulario($sembrar(UsersModel::TABLE, (string) $completo)), $root);
        $check($canario['status'] === 200 && str_contains($canario['body'], "{$prefijo}-completo"), 'b1 CANARIO: la de un usuario con organización se pinta', "HTTP {$canario['status']}");
        $sinOrg = $pedir($formulario($sembrar(UsersModel::TABLE, (string) $sinOrganizacion)), $root);
        $check($sinOrg['status'] === 200 && str_contains($sinOrg['body'], "{$prefijo}-sin-org"), 'b2 la de un usuario sin organización ni perfil guardado se pinta: 200', "HTTP {$sinOrg['status']}");

        //─── c · Mirar no escribe ─────────────────────────────────────────────────────────────────
        echoTerminal('');
        echoTerminal('[c] La aprobación de una organización sin encargado se mira sin cambiarla');
        $tablaOrganizaciones = OrganizationMapper::TABLE;
        $ahora = date('Y-m-d H:i:s');
        $database->prepare("INSERT INTO `{$tablaOrganizaciones}` (code, name, nit, folder, createdAt, createdBy, status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute(['zz' . bin2hex(random_bytes(4)), "{$prefijo}-organizacion", 'zz-', "{$prefijo}-organizacion", $ahora, $usuarios['root'], 1, json_encode(['baseLang' => 'es', 'langData' => new \stdClass])]);
        $organizacion = (int) $database->lastInsertId();
        $fila = fn (): array => (array) $database->query("SELECT * FROM `{$tablaOrganizaciones}` WHERE id = {$organizacion}")->fetch(\PDO::FETCH_ASSOC);
        $antes = $fila();
        $vista = $pedir($formulario($sembrar($tablaOrganizaciones, (string) $organizacion)), $root);
        $check($vista['status'] === 200 && str_contains($vista['body'], 'Sin encargado'), 'c1 se pinta, y dice que no tiene encargado', "HTTP {$vista['status']}");
        $check($fila() === $antes, 'c2 la fila de la organización es la misma antes y después del GET: mirar no escribe');

        //─── d · Un usuario Eliminado, y a quién no se avisa ───────────────────────────────────────
        echoTerminal('');
        echoTerminal('[d] La aprobación de un usuario Eliminado no se lista; el aviso no va al usuario de sistema ni a .invalid');
        $activo = $crearUsuario('activo', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL);
        $eliminado = $crearUsuario('eliminado', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL);
        $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET status = ? WHERE id = ?')->execute([UsersModel::STATUS_USER_DELETED, $eliminado]);
        $deActivo = $sembrar(UsersModel::TABLE, (string) $activo);
        $deEliminado = $sembrar(UsersModel::TABLE, (string) $eliminado);
        $columnas = [];
        for ($c = 0; $c < 5; $c++) {
            $columnas[] = ['data' => $c, 'name' => '', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']];
        }
        $listado = SystemApprovalsController::routeName('datatables', [], true);
        $listado = str_contains($listado, '://') ? (string) parse_url($listado, \PHP_URL_PATH) : $listado;
        $listado = $prefijoBase !== '' && str_starts_with($listado, $prefijoBase) ? substr($listado, strlen($prefijoBase)) : $listado;
        $datos = $pedir($listado . '?' . http_build_query(['draw' => 1, 'start' => 0, 'length' => 100000, 'columns' => $columnas, 'order' => [['column' => 0, 'dir' => 'asc']], 'search' => ['value' => '', 'regex' => 'false']]), $root);
        //El enlace al formulario de cada fila, tal como viaja en el JSON (con las barras escapadas).
        $enListado = fn (int $id): bool => str_contains($datos['body'], trim(json_encode($formulario($id), \JSON_THROW_ON_ERROR), '"'));
        $check($datos['status'] === 200 && $enListado($deActivo), 'd1 CANARIO: la de un usuario activo está en el listado (y en la cifra de la tarjeta, que sale de él)', "HTTP {$datos['status']}");
        $check(!$enListado($deEliminado), 'd2 la de un usuario Eliminado no está');
        $deSistema = new UsersModel(UsersModel::SYSTEM_USER_ID);
        $invalido = new UsersModel($activo);
        $invalido->email = "{$prefijo}-activo@example.invalid";
        $normal = new UsersModel($activo);
        $check($deSistema->id !== null && !SystemApprovalsController::noticeCanReach($deSistema), 'd3 al usuario de sistema no se le intenta el aviso');
        $check(!SystemApprovalsController::noticeCanReach($invalido), 'd4 ni a una dirección .invalid');
        $check(SystemApprovalsController::noticeCanReach($normal), 'd5 CANARIO: a una dirección normal, sí');

        //─── e · A quién va el aviso de una organización (P216) ───────────────────────────────────
        echoTerminal('');
        echoTerminal('[e] El aviso de una organización va a su encargado; sin él, o Eliminado, a quien la creó');
        $encargado = $crearUsuario('encargado', UsersModel::TYPE_USER_ADMIN_ORG, OrganizationMapper::INITIAL_ID_GLOBAL);
        $conEncargado = function (?int $administrador) use ($database, $prefijo, &$usuarios): int {
            $ahora = date('Y-m-d H:i:s');
            $database->prepare('INSERT INTO `' . OrganizationMapper::TABLE . '` (code, name, nit, folder, createdAt, createdBy, status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(['zz' . bin2hex(random_bytes(4)), "{$prefijo}-org-aviso", 'zz-' . bin2hex(random_bytes(4)), "{$prefijo}-org-aviso", $ahora, $usuarios['root'], 1, json_encode(['baseLang' => 'es', 'langData' => new \stdClass, 'administrator' => $administrador])]);
            return (int) $database->lastInsertId();
        };
        $contacto = fn (int $id): ?int => ($u = \SystemApprovals\Util\Packages\OrganizationApprovalHandler::getContactUser(new OrganizationMapper($id))) !== null ? (int) $u->id : null;
        $orgsAviso = [$conEncargado($encargado), $conEncargado(null)];
        $check($contacto($orgsAviso[0]) === $encargado, 'e1 con encargado, a él', var_export($contacto($orgsAviso[0]), true));
        $check($contacto($orgsAviso[1]) === $usuarios['root'], 'e2 sin encargado, a quien la creó', var_export($contacto($orgsAviso[1]), true));
        $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET status = ? WHERE id = ?')->execute([UsersModel::STATUS_USER_DELETED, $encargado]);
        $check($contacto($orgsAviso[0]) === $usuarios['root'], 'e3 con el encargado Eliminado, a quien la creó', var_export($contacto($orgsAviso[0]), true));
        foreach ($orgsAviso as $idAviso) {
            $database->exec('DELETE FROM `' . OrganizationMapper::TABLE . "` WHERE id = {$idAviso}");
        }

        //─── f · Una organización eliminada no se aprueba ni se rechaza ───────────────────────────
        echoTerminal('');
        echoTerminal('[f] Una organización eliminada cuenta como inexistente: ni formulario, ni acción, ni fila nueva');
        //Quien crea va a .invalid: aprobar la viva no intenta ningún correo.
        $creador = $crearUsuario('creador', UsersModel::TYPE_USER_ADMIN_GRAL, OrganizationMapper::INITIAL_ID_GLOBAL);
        $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET email = ? WHERE id = ?')->execute(["{$prefijo}-creador@example.invalid", $creador]);
        $institucional = UserSessions::issueToken($crearUsuario('institucional', UsersModel::TYPE_USER_INSTITUCIONAL, OrganizationMapper::INITIAL_ID_GLOBAL));
        $crearOrg = function (string $sufijo, int $estado) use ($database, $prefijo, $creador, &$organizacionesF): int {
            $database->prepare('INSERT INTO `' . OrganizationMapper::TABLE . '` (code, name, nit, folder, createdAt, createdBy, status, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(['zz' . bin2hex(random_bytes(4)), "{$prefijo}-{$sufijo}", 'zz-' . bin2hex(random_bytes(4)), "{$prefijo}-{$sufijo}", date('Y-m-d H:i:s'), $creador, $estado, json_encode(['baseLang' => 'es', 'langData' => new \stdClass])]);
            $id = (int) $database->lastInsertId();
            $organizacionesF[] = $id;
            return $id;
        };
        $estadoOrg = fn (int $id): int => (int) $database->query('SELECT status FROM `' . OrganizationMapper::TABLE . "` WHERE id = {$id}")->fetchColumn();
        $estadoUsuario = fn (int $id): int => (int) $database->query('SELECT status FROM `' . UsersModel::TABLE . "` WHERE id = {$id}")->fetchColumn();
        $ponerUsuario = fn (int $id, int $estado): bool => $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET status = ? WHERE id = ?')->execute([$estado, $id]);
        $estadoFila = fn (int $id): string => (string) $database->query("SELECT status FROM `{$tabla}` WHERE id = {$id}")->fetchColumn();
        $accion = function (int $id) use ($prefijoBase): string {
            $url = SystemApprovalsController::routeName('actions-approval', ['id' => $id], true);
            $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
            return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
        };
        $viva = $crearOrg('viva', OrganizationMapper::PENDING_APPROVAL);
        $borrada = $crearOrg('borrada', OrganizationMapper::DELETED);
        $filaViva = $sembrar(OrganizationMapper::TABLE, (string) $viva);
        $filaBorrada = $sembrar(OrganizationMapper::TABLE, (string) $borrada);
        $miembro = $crearUsuario('miembro-borrada', UsersModel::TYPE_USER_GENERAL, $borrada);
        $ponerUsuario($miembro, UsersModel::STATUS_USER_APPROVED_PENDING);
        $aprobar = ['approvalStatus' => SystemApprovalsMapper::STATUS_APPROVED, 'reason' => ''];
        foreach (['root' => $root, 'institucional' => $institucional] as $quien => $jwt) {
            $r = $pedir($formulario($filaViva), $jwt);
            $check($r['status'] === 200, "f CANARIO: {$quien} abre el formulario de una organización viva", "HTTP {$r['status']}");
            $r = $pedir($formulario($filaBorrada), $jwt);
            $check($r['status'] === 404, "f {$quien}: el formulario de una eliminada responde 404", "HTTP {$r['status']}");
            foreach ([SystemApprovalsMapper::STATUS_APPROVED, SystemApprovalsMapper::STATUS_REJECTED] as $resolucion) {
                $r = $pedir($accion($filaBorrada), $jwt, ['approvalStatus' => $resolucion, 'reason' => '']);
                $check($r['status'] === 404 && $estadoFila($filaBorrada) === SystemApprovalsMapper::STATUS_PENDING, "f {$quien}: resolverla ({$resolucion}) responde 404 y su fila no cambia", "HTTP {$r['status']}, fila {$estadoFila($filaBorrada)}");
            }
        }
        $check($estadoOrg($borrada) === OrganizationMapper::DELETED && $estadoUsuario($miembro) === UsersModel::STATUS_USER_APPROVED_PENDING, 'f la eliminada sigue eliminada, y su miembro, pendiente', $estadoOrg($borrada) . ' / ' . $estadoUsuario($miembro));
        $r = $pedir($accion($filaViva), $root, $aprobar);
        $check($r['status'] === 200 && $estadoOrg($viva) === OrganizationMapper::ACTIVE, 'f CANARIO: aprobar la viva la activa', "HTTP {$r['status']}, estado {$estadoOrg($viva)}");
        //El manejador, llamado con el objeto cargado ANTES de eliminarla: mira la base, no el objeto.
        $cargada = new OrganizationMapper($viva);
        $miembroViva = $crearUsuario('miembro-viva', UsersModel::TYPE_USER_GENERAL, $viva);
        $database->exec('UPDATE `' . OrganizationMapper::TABLE . '` SET status = ' . OrganizationMapper::DELETED . " WHERE id = {$viva}");
        $cargada->status = OrganizationMapper::PENDING_APPROVAL;
        $ponerUsuario($miembroViva, UsersModel::STATUS_USER_APPROVED_PENDING);
        OrganizationApprovalHandler::onApproved($cargada);
        $check($estadoOrg($viva) === OrganizationMapper::DELETED && $estadoUsuario($miembroViva) === UsersModel::STATUS_USER_APPROVED_PENDING, 'f onApproved() sobre una eliminada entretanto no escribe ni en ella ni en su miembro', $estadoOrg($viva) . ' / ' . $estadoUsuario($miembroViva));
        $ponerUsuario($miembroViva, UsersModel::STATUS_USER_ACTIVE);
        OrganizationApprovalHandler::onRejected($cargada);
        $check($estadoUsuario($miembroViva) === UsersModel::STATUS_USER_ACTIVE, 'f onRejected() sobre una eliminada no cambia a su miembro', (string) $estadoUsuario($miembroViva));
        //Eliminada MIENTRAS se aprueba: esta conexión tiene la fila, la acción espera en su bloqueo, y entonces se elimina.
        $enCarrera = $crearOrg('carrera', OrganizationMapper::PENDING_APPROVAL);
        $filaCarrera = $sembrar(OrganizationMapper::TABLE, (string) $enCarrera);
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($accion($filaCarrera), '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($aprobar),
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$root}"],
        ]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $handle);
        $espera = false;
        $database->beginTransaction();
        try {
            $database->query('SELECT id FROM `' . OrganizationMapper::TABLE . "` WHERE id = {$enCarrera} FOR UPDATE")->fetchAll();
            $procesos = $database->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE ? AND (INFO LIKE '%FOR UPDATE%' OR INFO LIKE 'UPDATE%')");
            $limite = microtime(true) + 10;
            do {
                curl_multi_exec($multi, $activas);
                curl_multi_select($multi, 0.05);
                $procesos->execute(['%' . OrganizationMapper::TABLE . '%']);
                $espera = (int) $procesos->fetchColumn() > 0;
            } while (!$espera && $activas > 0 && microtime(true) < $limite);
            $database->exec('UPDATE `' . OrganizationMapper::TABLE . '` SET status = ' . OrganizationMapper::DELETED . " WHERE id = {$enCarrera}");
            $database->commit();
        } catch (\Throwable $e) {
            $database->rollBack();
            throw $e;
        }
        do {
            curl_multi_exec($multi, $activas);
            curl_multi_select($multi, 0.05);
        } while ($activas > 0);
        curl_multi_remove_handle($multi, $handle);
        $check($espera && $estadoOrg($enCarrera) === OrganizationMapper::DELETED, 'f eliminada mientras se aprueba, sigue eliminada', 'esperó ' . var_export($espera, true) . ', estado ' . $estadoOrg($enCarrera));
        //init() corre en cada petición: crea la fila de la viva y no la de la eliminada.
        $nuevaViva = $crearOrg('nueva-viva', OrganizationMapper::ACTIVE);
        $nuevaBorrada = $crearOrg('nueva-borrada', OrganizationMapper::DELETED);
        \SystemApprovals\Util\SystemApprovalManager::init();
        $filasDe = fn (int $id): int => (int) $database->query("SELECT COUNT(*) FROM `{$tabla}` WHERE referenceTable = " . $database->quote(OrganizationMapper::TABLE) . ' AND referenceValue = ' . $database->quote((string) $id))->fetchColumn();
        $check($filasDe($nuevaViva) === 1, 'f CANARIO: init() crea la aprobación de una organización viva', (string) $filasDe($nuevaViva));
        $check($filasDe($nuevaBorrada) === 0, 'f init() no crea la de una eliminada', (string) $filasDe($nuevaBorrada));
        //Y ni la lee: sin fila, volvería en cada petición. La consulta de init(), con la condición del manejador.
        $leidas = array_map('intval', $database->query('SELECT id FROM `' . OrganizationMapper::TABLE . '` WHERE ' . OrganizationApprovalHandler::initCondition())->fetchAll(\PDO::FETCH_COLUMN));
        $check(in_array($nuevaViva, $leidas, true) && !in_array($nuevaBorrada, $leidas, true), 'f la condición del manejador trae la viva y no la eliminada');
        $contar = fn (): int => (int) $database->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
        $consultas = function () use ($contar): int {
            $antes = $contar();
            \SystemApprovals\Util\SystemApprovalManager::init();
            return $contar() - $antes;
        };
        $conUna = $consultas();
        $crearOrg('nueva-borrada-2', OrganizationMapper::DELETED);
        $conDos = $consultas();
        $check($conUna > 0 && $conDos === $conUna, 'f init() hace las mismas consultas con una eliminada sin fila más', "{$conUna} → {$conDos}");
        $check(OrganizationApprovalHandler::excludesElement(2147483000) && !OrganizationApprovalHandler::excludesElement(OrganizationMapper::INITIAL_ID_GLOBAL), 'f una que no existe queda excluida; la global, no');

        //─── g · Una organización desactivada la resuelve solo quien puede modificar organizaciones ────
        echoTerminal('');
        echoTerminal('[g] Una organización desactivada: el institucional no la resuelve; root sí; la pendiente, los dos');
        $listar = fn (string $jwt): string => $pedir($listado . '?' . http_build_query(['draw' => 1, 'start' => 0, 'length' => 100000, 'columns' => $columnas, 'order' => [['column' => 0, 'dir' => 'asc']], 'search' => ['value' => '', 'regex' => 'false']]), $jwt)['body'];
        $listada = fn (string $cuerpo, int $id): bool => str_contains($cuerpo, trim(json_encode($formulario($id), \JSON_THROW_ON_ERROR), '"'));
        $inactiva = $crearOrg('inactiva', OrganizationMapper::INACTIVE);
        $pendienteG = $crearOrg('pendiente', OrganizationMapper::PENDING_APPROVAL);
        $filaInactiva = $sembrar(OrganizationMapper::TABLE, (string) $inactiva);
        $filaPendienteG = $sembrar(OrganizationMapper::TABLE, (string) $pendienteG);
        $listaInstitucional = $listar($institucional);
        $listaRoot = $listar($root);
        $check($listada($listaInstitucional, $filaPendienteG) && !$listada($listaInstitucional, $filaInactiva), 'g1 el listado del institucional trae la pendiente y no la desactivada');
        $check($listada($listaRoot, $filaPendienteG) && $listada($listaRoot, $filaInactiva), 'g2 el de root, las dos');
        $r = $pedir($formulario($filaInactiva), $institucional);
        $check($r['status'] === 404, 'g3 el institucional no abre el formulario de la desactivada: 404', "HTTP {$r['status']}");
        foreach ([SystemApprovalsMapper::STATUS_REJECTED, SystemApprovalsMapper::STATUS_APPROVED] as $resolucion) {
            $r = $pedir($accion($filaInactiva), $institucional, ['approvalStatus' => $resolucion, 'reason' => '']);
            $check($r['status'] === 404 && $estadoOrg($inactiva) === OrganizationMapper::INACTIVE && $estadoFila($filaInactiva) === SystemApprovalsMapper::STATUS_PENDING, "g4 ni la resuelve ({$resolucion}): 404, sin escribir", "HTTP {$r['status']}, estado {$estadoOrg($inactiva)}");
        }
        $r = $pedir($formulario($filaInactiva), $root);
        $check($r['status'] === 200, 'g5 root abre el formulario de la desactivada', "HTTP {$r['status']}");
        $r = $pedir($accion($filaInactiva), $root, $aprobar);
        $check($r['status'] === 200 && $estadoOrg($inactiva) === OrganizationMapper::ACTIVE, 'g6 y al aprobarla la activa, como siempre', "HTTP {$r['status']}, estado {$estadoOrg($inactiva)}");
        $r = $pedir($accion($filaPendienteG), $institucional, $aprobar);
        $check($r['status'] === 200 && $estadoOrg($pendienteG) === OrganizationMapper::ACTIVE, 'g7 el institucional aprueba la pendiente, como siempre', "HTTP {$r['status']}, estado {$estadoOrg($pendienteG)}");

        //─── h · El número de la aprobación no es el del usuario ──────────────────────────────────
        echoTerminal('');
        echoTerminal('[h] Una aprobación con el mismo número que quien la abre; y lo propio sigue negado');
        $deOtro = $crearUsuario('h-de-otro', UsersModel::TYPE_USER_GENERAL, OrganizationMapper::INITIAL_ID_GLOBAL);
        //A .invalid: aprobarla no intenta ningún correo.
        $database->prepare('UPDATE `' . UsersModel::TABLE . '` SET email = ? WHERE id = ?')->execute(["{$prefijo}-h-de-otro@example.invalid", $deOtro]);
        $mismoNumero = 1 + max((int) $database->query('SELECT MAX(id) FROM `' . UsersModel::TABLE . '`')->fetchColumn(), (int) $database->query("SELECT MAX(id) FROM `{$tabla}`")->fetchColumn());
        $administrador = $crearUsuario('h-admin', UsersModel::TYPE_USER_ADMIN_GRAL, OrganizationMapper::INITIAL_ID_GLOBAL);
        $database->exec('UPDATE `' . UsersModel::TABLE . "` SET id = {$mismoNumero} WHERE id = {$administrador}");
        $usuarios['h-admin'] = $mismoNumero;
        $tokenAdministrador = UserSessions::issueToken($mismoNumero);
        $filaDeOtro = $sembrar(UsersModel::TABLE, (string) $deOtro);
        $database->exec("UPDATE `{$tabla}` SET id = {$mismoNumero} WHERE id = {$filaDeOtro}");
        $aprobaciones[] = $mismoNumero;
        $r = $pedir($formulario($mismoNumero), $tokenAdministrador);
        $check($r['status'] === 200, 'h1 abre su formulario', "HTTP {$r['status']}");
        $check($listada($listar($tokenAdministrador), $mismoNumero), 'h2 y el listado le pinta «Revisar»');
        $r = $pedir($accion($mismoNumero), $tokenAdministrador, $aprobar);
        $check($r['status'] === 200 && $estadoFila($mismoNumero) === SystemApprovalsMapper::STATUS_APPROVED, 'h3 y la resuelve', "HTTP {$r['status']}, fila {$estadoFila($mismoNumero)}");
        foreach (['administrador general' => [$mismoNumero, $tokenAdministrador], 'institucional' => [$usuarios['institucional'], $institucional]] as $quien => [$id, $jwt]) {
            $propia = $sembrar(UsersModel::TABLE, (string) $id);
            $f = $pedir($formulario($propia), $jwt);
            $a = $pedir($accion($propia), $jwt, $aprobar);
            $check($f['status'] === 404 && $a['status'] === 404 && $estadoFila($propia) === SystemApprovalsMapper::STATUS_PENDING, "h4 {$quien}: la suya, ni el formulario ni la acción: 404", "HTTP {$f['status']} y {$a['status']}");
        }
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            foreach ($aprobaciones as $id) {
                $database->exec("DELETE FROM `{$tabla}` WHERE id = " . (int) $id);
            }
            if ($organizacion > 0) {
                $database->exec("DELETE FROM `{$tabla}` WHERE referenceTable = " . $database->quote(OrganizationMapper::TABLE) . " AND referenceValue = " . $database->quote((string) $organizacion));
                $database->exec('DELETE FROM `' . OrganizationMapper::TABLE . "` WHERE id = {$organizacion}");
            }
            $modelo = SystemApprovalsMapper::model();
            foreach ($usuarios as $id) {
                $modelo->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $modelo->delete(new WhereSegment([
                    new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, UsersModel::TABLE),
                    new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                ]))->execute();
                $perfiles = UserProfileMapper::model();
                $perfiles->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $perfiles->delete(['belongsTo' => $id])->execute();
            }
            $usuariosModelo = UsersModel::model();
            $usuariosModelo->resetAll();
            foreach ($organizacionesF as $id) {
                $database->exec("DELETE FROM `{$tabla}` WHERE referenceTable = " . $database->quote(OrganizationMapper::TABLE) . ' AND referenceValue = ' . $database->quote((string) $id));
                $database->exec('UPDATE `' . UsersModel::TABLE . "` SET organization = NULL WHERE organization = {$id}");
                $database->exec('DELETE FROM `' . OrganizationMapper::TABLE . "` WHERE id = {$id}");
            }
            //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
            $usuariosModelo->delete(new WhereSegment([WhereItem::like('username', "{$prefijo}%")]))->execute();
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $quedanAprobaciones = (int) $database->query("SELECT COUNT(*) FROM `{$tabla}` WHERE referenceAlias = " . $database->quote("{$prefijo}-aprobacion"))->fetchColumn();
        $quedanUsuarios = UsersModel::model();
        $quedanUsuarios->resetAll();
        $quedanUsuarios->select()->where(new WhereSegment([WhereItem::like('username', "{$prefijo}%")]))->execute();
        $quedanOrganizaciones = (int) $database->query('SELECT COUNT(*) FROM `' . OrganizationMapper::TABLE . '` WHERE name LIKE ' . $database->quote("{$prefijo}-%"))->fetchColumn();
        $check($quedanAprobaciones === 0 && $quedanOrganizaciones === 0 && count((array) $quedanUsuarios->result()) === 0, 'z1 no queda ninguna aprobación, organización ni usuario de la prueba', "aprobaciones {$quedanAprobaciones}, organizaciones {$quedanOrganizaciones}");
    }

    return $balance();

})->setDescription('El formulario de una aprobación: si lo aprobado ya no existe o su tabla no tiene manejador, 404; un usuario sin organización ni perfil guardado se pinta. Nunca 500. Por HTTP.')->setEffects([CliActions::EFFECT_DATABASE])->register();
