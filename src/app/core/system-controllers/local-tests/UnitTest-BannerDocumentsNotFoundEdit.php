<?php

//Editar un banner o un documento que no existe, o que está eliminado, responde 404 antes de guardar (H809, P380); borrar
//uno que no existe, también 404. Lo vivo se edita como siempre. Por HTTP, con usuarios y registros zz- que retira.
//@areas nucleo
//@areas src/app/classes/Documents/
//@areas src/app/classes/Forms/
//@areas src/app/classes/PiecesPHP/BuiltIn/
//@areas src/app/classes/Organizations/
//@areas src/app/classes/SystemApprovals/
//@requires-module Organizations\OrganizationsRoutes
//@requires-module PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes
//@requires-module Documents\DocumentsRoutes
//@requires-module Forms\DocumentTypes\DocumentTypesRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes
//@lane alone aprobaciones pendientes en el arranque

use Documents\Controllers\DocumentsController;
use Documents\Mappers\DocumentsMapper;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\BuiltIn\Banner\Controllers\BuiltInBannerController;
use PiecesPHP\BuiltIn\Banner\Mappers\BuiltInBannerMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/banner-documents-not-found-edit', function ($args) {

    echoTerminal("\e[33m[TEST:BannerDocumentsNotFoundEdit] Lo que no existe, o está eliminado, da 404 al editarlo\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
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
    if (!$check($base !== '' && $database !== null, 'a0 hay una base HTTP para pedir y conexión a la base', $base)) {
        return $balance();
    }

    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $cabeceraToken = SessionToken::headerName();
    $relativa = function (string $url) use ($prefijoBase): string {
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $caminoBanner = fn (string $sufijo, array $parametros = []): string => $relativa(BuiltInBannerController::routeName($sufijo, $parametros, true));
    $caminoDocumento = fn (string $sufijo, array $parametros = []): string => $relativa(DocumentsController::routeName($sufijo, $parametros, true));
    $pedir = function (string $path, string $jwt, ?array $campos = null) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        $opciones = [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ["{$cabeceraToken}: {$jwt}"],
        ];
        if ($campos !== null) {
            //Multipart, como el FormData del navegador.
            $opciones[CURLOPT_POST] = true;
            $opciones[CURLOPT_POSTFIELDS] = $campos;
        }
        \Terminal\TestRun::curlSetoptArray($handle, $opciones);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };
    $json = fn (array $r): array => (array) (json_decode($r['body'], true) ?: []);
    $mensaje = fn (array $r): string => (string) ($json($r)['message'] ?? '');
    $exito = fn (array $r): ?bool => isset($json($r)['success']) ? (bool) $json($r)['success'] : null;
    $resumen = fn (array $r): string => "HTTP {$r['status']} «" . ($mensaje($r) !== '' ? $mensaje($r) : mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 60)) . '»';

    $prefijo = 'zz-prueba-inexistente-editar-' . bin2hex(random_bytes(3));
    $lang = Config::get_default_lang();
    $ahora = date('Y-m-d H:i:s');
    $tablaBanners = BuiltInBannerMapper::TABLE;
    $tablaDocumentos = DocumentsMapper::TABLE;
    $tablaTipos = DocumentTypesMapper::TABLE;
    $tablaUsuarios = UsersModel::TABLE;
    $raizDocumentos = append_to_path_system((string) get_config('upload_dir'), DocumentsController::UPLOAD_DIR);
    $urlDocumentos = trim(str_replace(base_url(), '', append_to_url((string) get_config('upload_dir_url'), DocumentsController::UPLOAD_DIR)), '/');
    $usuarios = [];
    $banners = [];
    $documentos = [];
    $carpetas = [];
    $sembrados = [];
    $tipo = 0;

    try {
        $crearUsuario = function (string $sufijo, int $tipoUsuario) use ($prefijo, &$usuarios): string {
            $u = new UsersModel();
            $u->username = "{$prefijo}-{$sufijo}";
            $u->email = "{$prefijo}-{$sufijo}@example.com";
            //Nadie entra con contraseña: el token lo fabrica la prueba.
            $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
            $u->firstname = 'Zz';
            $u->secondname = '';
            $u->firstLastname = 'Inexistente';
            $u->secondLastname = '';
            $u->type = $tipoUsuario;
            $u->status = UsersModel::STATUS_USER_ACTIVE;
            $u->failedAttempts = 0;
            $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
            $u->createdAt = new \DateTime();
            $u->modifiedAt = $u->createdAt;
            $u->save();
            $usuarios[$sufijo] = (int) $u->id;
            return UserSessions::issueToken((int) $u->id);
        };
        $root = $crearUsuario('root', UsersModel::TYPE_USER_ROOT);
        $duenio = $crearUsuario('duenio', UsersModel::TYPE_USER_GENERAL);
        $ajeno = $crearUsuario('ajeno', UsersModel::TYPE_USER_GENERAL);
        $check(!in_array(UsersModel::TYPE_USER_GENERAL, DocumentsMapper::CAN_EDIT_ALL), 'p1 el tipo del dueño y del ajeno no edita todos los documentos: la autoría decide');

        //──── Banners ──────────────────────────────────────────────────────────────────────────
        $sembrarBanner = function (string $sufijo, int $estado) use ($database, $tablaBanners, $prefijo, $usuarios, $ahora, &$banners): int {
            $database->prepare("INSERT INTO `{$tablaBanners}` (title, content, link, desktopImage, mobileImage, orderPosition, folder, createdAt, createdBy, status, meta)"
                . ' VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?)')
                ->execute(["{$prefijo}-{$sufijo}", 'zz-', '', 'statics/images/open_graph.jpg', '', "{$prefijo}-{$sufijo}", $ahora, $usuarios['root'], $estado, json_encode(['langData' => new \stdClass])]);
            $banners[$sufijo] = (int) $database->lastInsertId();
            return $banners[$sufijo];
        };
        $filaBanner = fn (int $id): array => (array) ($database->query("SELECT title, status FROM `{$tablaBanners}` WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC) ?: []);
        $editarBanner = fn (int|string|null $id, string $titulo): array => $pedir($caminoBanner('actions-edit'), $root, array_filter([
            'id' => $id === null ? null : (string) $id,
            'lang' => $lang,
            'title' => $titulo,
            'content' => 'zz-contenido',
            'orderPosition' => '0',
            'link' => '',
        ], fn ($v) => $v !== null));
        $bannerVivo = $sembrarBanner('vivo', BuiltInBannerMapper::ACTIVE);
        $bannerEliminado = $sembrarBanner('eliminado', BuiltInBannerMapper::INACTIVE);
        $bannerInexistente = (int) $database->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM `{$tablaBanners}`")->fetchColumn();
        $noExisteBanner = __(BuiltInBannerController::LANG_GROUP, 'El banner que intenta modificar no existe.');

        echoTerminal('[a] Banners');
        $r = $editarBanner($bannerVivo, "{$prefijo}-vivo-editado");
        $check($r['status'] === 200 && $exito($r) === true && ($filaBanner($bannerVivo)['title'] ?? '') === "{$prefijo}-vivo-editado", 'a1 CONTROL: el vivo se edita', $resumen($r));
        $r = $editarBanner($bannerInexistente, "{$prefijo}-nada");
        $quedaInexistente = (int) $database->query("SELECT COUNT(*) FROM `{$tablaBanners}` WHERE id = {$bannerInexistente} OR title = " . $database->quote("{$prefijo}-nada"))->fetchColumn();
        $check($r['status'] === 404 && $mensaje($r) === $noExisteBanner && $exito($r) !== true && $quedaInexistente === 0, 'a2 DISCRIMINANTE: editar uno que no existe da 404 con «no existe» y no escribe', $resumen($r) . ", filas {$quedaInexistente}");
        $r = $editarBanner($bannerEliminado, "{$prefijo}-resucitado");
        $fila = $filaBanner($bannerEliminado);
        $check($r['status'] === 404 && $mensaje($r) === $noExisteBanner && (int) ($fila['status'] ?? -1) === BuiltInBannerMapper::INACTIVE && ($fila['title'] ?? '') === "{$prefijo}-eliminado", 'a3 DISCRIMINANTE: editar uno eliminado da 404 y sigue INACTIVE con su título', $resumen($r) . ' ' . (json_encode($fila) ?: ''));
        $r = $pedir($caminoBanner('actions-delete', ['id' => $bannerInexistente]), $root, ['id' => (string) $bannerInexistente]);
        $check($r['status'] === 404 && $exito($r) !== true, 'a4 borrar uno que no existe da 404', $resumen($r));
        $r = $editarBanner(-1, "{$prefijo}-menos-uno");
        $check($r['status'] === 400, 'a5 CONTROL: editar con id -1 sigue con el 400 de la operación que no casa', $resumen($r));
        $r = $editarBanner(null, "{$prefijo}-sin-id");
        $check($r['status'] === 400, 'a6 CONTROL: editar sin id sigue con el 400', $resumen($r));

        //──── Documentos ───────────────────────────────────────────────────────────────────────
        $meta = json_encode(['baseLang' => $lang, 'langData' => new \stdClass]);
        $database->prepare("INSERT INTO `{$tablaTipos}` (documentTypeName, folder, status, createdAt, createdBy, meta) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute(["{$prefijo}-tipo", "{$prefijo}-tipo", 1, $ahora, $usuarios['root'], $meta]);
        $tipo = (int) $database->lastInsertId();
        //Cada documento con su carpeta y un archivo privado, como los sube el panel.
        $sembrarDocumento = function (string $sufijo, int $estado) use ($database, $prefijo, $tablaDocumentos, $tipo, $ahora, $usuarios, $meta, $raizDocumentos, $urlDocumentos, &$documentos, &$carpetas, &$sembrados): int {
            $carpeta = "{$prefijo}-{$sufijo}";
            $disco = append_to_path_system($raizDocumentos, $carpeta);
            $carpetas[] = $disco;
            $sembrados[$sufijo] = (is_dir($disco) || mkdir($disco, 0775, true)) && file_put_contents(ProtectedUploads::privatePath(append_to_path_system($disco, 'zz.txt')), "{$prefijo}-{$sufijo}") !== false;
            $database->prepare("INSERT INTO `{$tablaDocumentos}` (documentType, documentName, description, document, documentImage, folder, status, createdAt, createdBy, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$tipo, "{$prefijo}-{$sufijo}", 'zz-descripcion', "{$urlDocumentos}/{$carpeta}/zz.txt", '', $carpeta, $estado, $ahora, $usuarios['duenio'], $meta]);
            $documentos[$sufijo] = (int) $database->lastInsertId();
            return $documentos[$sufijo];
        };
        $filaDocumento = fn (int $id): array => (array) ($database->query("SELECT documentName, status FROM `{$tablaDocumentos}` WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC) ?: []);
        $editarDocumento = fn (int $id, string $jwt, string $nombre): array => $pedir($caminoDocumento('actions-edit'), $jwt, ['id' => (string) $id, 'lang' => $lang, 'documentType' => (string) $tipo, 'documentName' => $nombre, 'description' => 'zz-descripcion']);
        $documentoVivo = $sembrarDocumento('vivo', DocumentsMapper::STATUS_ACTIVE);
        $documentoEliminado = $sembrarDocumento('eliminado', DocumentsMapper::STATUS_INACTIVE);
        $documentoInexistente = (int) $database->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM `{$tablaDocumentos}`")->fetchColumn();
        $noExisteDocumento = __(DocumentsController::LANG_GROUP, 'El documento que intenta modificar no existe.');
        $check(count($sembrados) === 2 && !in_array(false, $sembrados, true), 'p2 dos documentos sembrados, cada uno con su archivo privado');

        echoTerminal('');
        echoTerminal('[b] Documentos');
        $r = $editarDocumento($documentoVivo, $ajeno, "{$prefijo}-vivo-ajeno");
        $check($r['status'] === 403 && ($filaDocumento($documentoVivo)['documentName'] ?? '') === "{$prefijo}-vivo", 'b0 CONTROL: el vivo ajeno sigue negado (403) y no cambia', $resumen($r));
        $r = $editarDocumento($documentoVivo, $duenio, "{$prefijo}-vivo-editado");
        $check($r['status'] === 200 && $exito($r) === true && ($filaDocumento($documentoVivo)['documentName'] ?? '') === "{$prefijo}-vivo-editado", 'b1 CONTROL: el dueño edita su vivo', $resumen($r));
        foreach (['root' => $root, 'dueño' => $duenio] as $quien => $jwt) {
            $r = $editarDocumento($documentoInexistente, $jwt, "{$prefijo}-nada");
            $quedaInexistente = (int) $database->query("SELECT COUNT(*) FROM `{$tablaDocumentos}` WHERE id = {$documentoInexistente} OR documentName = " . $database->quote("{$prefijo}-nada"))->fetchColumn();
            $check($r['status'] === 404 && $mensaje($r) === $noExisteDocumento && $exito($r) !== true && $quedaInexistente === 0, "b2 DISCRIMINANTE {$quien}: editar uno que no existe da 404 con «no existe» y no escribe", $resumen($r) . ", filas {$quedaInexistente}");
            $r = $editarDocumento($documentoEliminado, $jwt, "{$prefijo}-resucitado");
            $fila = $filaDocumento($documentoEliminado);
            $check($r['status'] === 404 && $mensaje($r) === $noExisteDocumento && (int) ($fila['status'] ?? -1) === DocumentsMapper::STATUS_INACTIVE && ($fila['documentName'] ?? '') === "{$prefijo}-eliminado", "b3 DISCRIMINANTE {$quien}: editar uno eliminado da 404 y sigue INACTIVO con su nombre", $resumen($r) . ' ' . (json_encode($fila) ?: ''));
            $r = $pedir($caminoDocumento('actions-delete', ['id' => $documentoInexistente]), $jwt, ['id' => (string) $documentoInexistente]);
            $check($r['status'] === 404 && $exito($r) !== true, "b4 {$quien}: borrar uno que no existe da 404", $resumen($r));
        }
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            foreach ($carpetas as $carpeta) {
                if (is_dir($carpeta)) {
                    foreach (glob($carpeta . '/*') ?: [] as $archivo) {
                        //RETORNO-IGNORADO: lo comprueba z2 mirando si queda la carpeta.
                        unlink($archivo);
                    }
                    //RETORNO-IGNORADO: lo comprueba z2 mirando si queda la carpeta.
                    rmdir($carpeta);
                }
            }
            $aprobaciones = SystemApprovalsMapper::model();
            foreach ([[$tablaBanners, $banners], [$tablaDocumentos, $documentos], [$tablaUsuarios, $usuarios]] as [$tablaReferencia, $ids]) {
                foreach ($ids as $id) {
                    $aprobaciones->resetAll();
                    //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                    $aprobaciones->delete(new WhereSegment([
                        new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, $tablaReferencia),
                        new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                    ]))->execute();
                }
            }
            foreach ($banners as $id) {
                $database->exec("DELETE FROM `{$tablaBanners}` WHERE id = " . (int) $id);
            }
            foreach ($documentos as $id) {
                $database->exec("DELETE FROM `{$tablaDocumentos}` WHERE id = " . (int) $id);
            }
            if ($tipo > 0) {
                $database->exec("DELETE FROM `{$tablaTipos}` WHERE id = {$tipo}");
            }
            foreach ($usuarios as $id) {
                $perfiles = UserProfileMapper::model();
                $perfiles->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $perfiles->delete(['belongsTo' => $id])->execute();
            }
            $modeloUsuarios = UsersModel::model();
            $modeloUsuarios->resetAll();
            //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
            $modeloUsuarios->delete(new WhereSegment([WhereItem::like('username', "{$prefijo}%")]))->execute();
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $patron = $database->quote("{$prefijo}%");
        $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaBanners}` WHERE title LIKE {$patron} OR folder LIKE {$patron}")->fetchColumn()
         + (int) $database->query("SELECT COUNT(*) FROM `{$tablaDocumentos}` WHERE documentName LIKE {$patron} OR folder LIKE {$patron}")->fetchColumn()
         + (int) $database->query("SELECT COUNT(*) FROM `{$tablaTipos}` WHERE documentTypeName LIKE {$patron}")->fetchColumn()
         + (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE {$patron}")->fetchColumn();
        $quedanAprobaciones = 0;
        foreach ([[$tablaBanners, $banners], [$tablaDocumentos, $documentos], [$tablaUsuarios, $usuarios]] as [$tablaReferencia, $ids]) {
            foreach ($ids as $id) {
                $quedanAprobaciones += (int) $database->query('SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ' . $database->quote($tablaReferencia) . ' AND referenceValue = ' . $database->quote((string) $id))->fetchColumn();
            }
        }
        $check($quedan === 0 && $quedanAprobaciones === 0, 'z1 no queda ningún banner, documento, tipo, usuario ni aprobación de la prueba', "filas {$quedan}, aprobaciones {$quedanAprobaciones}");
        $check(array_filter($carpetas, 'is_dir') === [], 'z2 no queda ninguna carpeta de archivos de la prueba', implode(', ', array_filter($carpetas, 'is_dir')));
    }

    return $balance();

})->setDescription('Editar por la acción un banner o un documento que no existe, o que está eliminado, responde 404 con «no existe» y sin escribir, antes de guardar (H809); borrar uno que no existe, 404. Controles: lo vivo se edita, el documento ajeno sigue en 403 y el id -1 o ausente del banner sigue en 400. Por HTTP.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
