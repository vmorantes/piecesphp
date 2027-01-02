<?php

//Editar por la acción una publicación o una categoría que no existe, o una eliminada, da 404 antes de guardar (H809).
//Por HTTP. Crea un principal, publicaciones y categorías, zz-, y los retira.
//@areas nucleo
//@areas src/app/classes/Organizations/
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/
//@requires-module Organizations\OrganizationsRoutes
//@requires-module Publications\PublicationsRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes
//@lane alone aprobaciones pendientes en el arranque

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use Publications\Controllers\PublicationsCategoryController;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;

CliActions::make('unit-tests:core/publications-not-found-edit', function ($args) {

    echoTerminal("\e[33m[TEST:PublicationsNotFoundEdit] Editar lo que no existe o está eliminado da 404 antes de guardar\e[39m");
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
    if (!$check($base !== '' && $database !== null, 'p1 hay una base HTTP para pedir y conexión a la base', $base)) {
        return $balance();
    }

    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $cabeceraToken = SessionToken::headerName();
    $camino = function (string $sufijo, array $parametros = [], string $controlador = PublicationsController::class) use ($prefijoBase): string {
        $url = $controlador::routeName($sufijo, $parametros, true);
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        return $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
    };
    $pedir = function (string $path, string $jwt, ?array $post = null, bool $json = false) use ($base, $cabeceraToken): array {
        $handle = \Terminal\TestRun::curlInit();
        $cabeceras = ["{$cabeceraToken}: {$jwt}", 'X-Requested-With: XMLHttpRequest'];
        $opciones = [
            CURLOPT_URL => $base . '/' . ltrim($path, '/'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($post !== null) {
            $opciones[CURLOPT_POST] = true;
            $opciones[CURLOPT_POSTFIELDS] = $json ? (string) json_encode($post) : http_build_query($post);
            if ($json) {
                $cabeceras[] = 'Content-Type: application/json';
            }
        }
        $opciones[CURLOPT_HTTPHEADER] = $cabeceras;
        \Terminal\TestRun::curlSetoptArray($handle, $opciones);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };
    $mensaje = fn (array $r): string => (string) (json_decode($r['body'], true)['message'] ?? '');
    $exito = fn (array $r): bool => $r['status'] === 200 && (json_decode($r['body'], true)['success'] ?? null) === true;
    $resumen = fn (array $r): string => "HTTP {$r['status']} «" . ($mensaje($r) !== '' ? $mensaje($r) : mb_substr(trim(strip_tags($r['body'])), 0, 80)) . '»';

    $prefijo = 'zz-prueba-pub-404-' . bin2hex(random_bytes(3));
    $tablaPublicaciones = PublicationMapper::TABLE;
    $tablaCategorias = PublicationCategoryMapper::TABLE;
    $tablaUsuarios = UsersModel::TABLE;
    $lang = Config::get_default_lang();
    $usuarios = [];
    $publicaciones = [];
    $categorias = [];
    $carpetas = [];

    try {
        $u = new UsersModel();
        $u->username = "{$prefijo}-root";
        $u->email = "{$prefijo}-root@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $u->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Publicaciones 404';
        $u->secondLastname = '';
        $u->type = UsersModel::TYPE_USER_ROOT;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios['root'] = (int) $u->id;
        $root = UserSessions::issueToken((int) $u->id);

        $categoria = $database->query("SELECT id FROM `{$tablaCategorias}` ORDER BY id LIMIT 1")->fetchColumn();
        if (!$check($categoria !== false, 'p2 hay una categoría de publicaciones en la que sembrar')) {
            return $balance();
        }
        $ahora = date('Y-m-d H:i:s');
        $sembrar = function (string $sufijo) use ($database, $tablaPublicaciones, $prefijo, $categoria, $ahora, $usuarios, $lang, &$publicaciones, &$carpetas): int {
            $database->prepare("INSERT INTO `{$tablaPublicaciones}` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, createdBy, status, featured, meta)"
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?)')
                ->execute(["{$prefijo}-{$sufijo}", 'zz-contenido', 'zz-', $usuarios['root'], (int) $categoria, '', '', '', "{$prefijo}-{$sufijo}", $ahora, $ahora, $usuarios['root'], PublicationMapper::DRAFT, json_encode(['baseLang' => $lang, 'langData' => new \stdClass])]);
            $publicaciones[$sufijo] = (int) $database->lastInsertId();
            $carpetas[] = append_to_path_system(append_to_path_system((string) get_config('upload_dir'), PublicationsController::UPLOAD_DIR), "{$prefijo}-{$sufijo}");
            return $publicaciones[$sufijo];
        };
        $filaPublicacion = function (int $id) use ($database, $tablaPublicaciones): array {
            $consulta = $database->prepare("SELECT title, status FROM `{$tablaPublicaciones}` WHERE id = ?");
            $consulta->execute([$id]);
            $resultado = $consulta->fetch(\PDO::FETCH_ASSOC);
            return is_array($resultado) ? ['title' => (string) $resultado['title'], 'status' => (int) $resultado['status']] : ['title' => '', 'status' => -1];
        };
        $cuerpoPublicacion = fn (int $id, string $titulo): array => [
            'id' => (string) $id,
            'lang' => $lang,
            'baseLang' => $lang,
            'author' => (string) $usuarios['root'],
            'title' => $titulo,
            'content' => 'zz-contenido-editado',
            'category' => (string) (int) $categoria,
            'publicDate' => date('d-m-Y'),
            'featured' => '0',
            'draft' => 'yes',
        ];
        $editarPublicacion = fn (array $cuerpo, bool $json = false): array => $pedir($camino('actions-edit'), $root, $cuerpo, $json);

        $viva = $sembrar('viva');
        $eliminada = $sembrar('eliminada');
        $inexistente = (int) $database->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM `{$tablaPublicaciones}`")->fetchColumn();

        echoTerminal('[a] Publicaciones');
        $control = $editarPublicacion($cuerpoPublicacion($viva, "{$prefijo}-viva-editada"));
        $check($exito($control) && $filaPublicacion($viva)['title'] === "{$prefijo}-viva-editada", 'a1 CONTROL: editar por la acción una viva sigue dando 200 y la cambia', $resumen($control) . ', título ' . $filaPublicacion($viva)['title']);

        $borrada = $pedir($camino('actions-delete', ['id' => $eliminada]), $root, ['id' => (string) $eliminada]);
        $check($exito($borrada) && $filaPublicacion($eliminada)['status'] === PublicationMapper::INACTIVE, 'a2 CANARIO: eliminarla la deja INACTIVE', $resumen($borrada) . ', estado ' . $filaPublicacion($eliminada)['status']);

        $nada = $editarPublicacion($cuerpoPublicacion($inexistente, "{$prefijo}-nada"));
        $check($nada['status'] === 404 && !$exito($nada) && $mensaje($nada) !== '', 'a3 DISCRIMINANTE: editar un id inexistente da 404 con su mensaje', $resumen($nada));
        $check($filaPublicacion($inexistente)['status'] === -1, 'a4 y no aparece ninguna fila con ese id', 'estado ' . $filaPublicacion($inexistente)['status']);

        $antesEliminada = $filaPublicacion($eliminada);
        $resucitar = $editarPublicacion($cuerpoPublicacion($eliminada, "{$prefijo}-resucitada"));
        $check($resucitar['status'] === 404 && $mensaje($resucitar) === $mensaje($nada), 'a5 DISCRIMINANTE: editar una eliminada da 404, como un id inexistente', $resumen($resucitar) . ' / inexistente ' . $resumen($nada));
        $check($filaPublicacion($eliminada) === $antesEliminada && $antesEliminada['status'] === PublicationMapper::INACTIVE, 'a6 y sigue INACTIVE, sin el título enviado', 'título ' . $filaPublicacion($eliminada)['title'] . ', estado ' . $filaPublicacion($eliminada)['status']);

        //Solo el id: sin la comprobación de action() la validación respondería antes, con 200 y otro mensaje.
        $soloId = $editarPublicacion(['id' => (string) $inexistente]);
        $check($soloId['status'] === 404 && $mensaje($soloId) === $mensaje($nada), 'a7 DISCRIMINANTE: el 404 llega antes de validar el resto del cuerpo', $resumen($soloId));
        $soloIdJson = $editarPublicacion(['id' => $eliminada], true);
        $check($soloIdJson['status'] === 404 && $filaPublicacion($eliminada) === $antesEliminada, 'a8 DISCRIMINANTE: con cuerpo JSON, una eliminada también da 404 y no cambia', $resumen($soloIdJson));

        $sinId = $cuerpoPublicacion(0, "{$prefijo}-sin-id");
        unset($sinId['id']);
        $faltaId = $editarPublicacion($sinId);
        $menosUno = $editarPublicacion($cuerpoPublicacion(-1, "{$prefijo}-menos-uno"));
        $creadas = (int) $database->query("SELECT COUNT(*) FROM `{$tablaPublicaciones}` WHERE title IN (" . $database->quote("{$prefijo}-sin-id") . ', ' . $database->quote("{$prefijo}-menos-uno") . ')')->fetchColumn();
        $check($faltaId['status'] === 400 && $menosUno['status'] === 400 && $creadas === 0, 'a9 CONTROL: sin id o con -1 sigue el 400 de la operación, y no se crea nada', $resumen($faltaId) . ' / -1 ' . $resumen($menosUno) . ", creadas {$creadas}");

        $borrarNada = $pedir($camino('actions-delete', ['id' => $inexistente]), $root, ['id' => (string) $inexistente]);
        $borrarOtraVez = $pedir($camino('actions-delete', ['id' => $eliminada]), $root, ['id' => (string) $eliminada]);
        $check($borrarNada['status'] === 404 && $borrarOtraVez['status'] === 404, 'a10 CONTROL: borrar un id inexistente o una eliminada sigue dando 404', $resumen($borrarNada) . ' / eliminada ' . $resumen($borrarOtraVez));

        echoTerminal('');
        echoTerminal('[b] Categorías (borrado físico: la eliminada ya no existe)');
        $caminoCategoria = fn (string $sufijo, array $parametros = []): string => $camino($sufijo, $parametros, PublicationsCategoryController::class);
        $idCategoria = function (string $nombre) use ($database, $tablaCategorias): int {
            $consulta = $database->prepare("SELECT id FROM `{$tablaCategorias}` WHERE name = ? ORDER BY id DESC LIMIT 1");
            $consulta->execute([$nombre]);
            return (int) $consulta->fetchColumn();
        };
        $nombreCategoria = function (int $id) use ($database, $tablaCategorias): ?string {
            $consulta = $database->prepare("SELECT name FROM `{$tablaCategorias}` WHERE id = ?");
            $consulta->execute([$id]);
            $nombre = $consulta->fetchColumn();
            return $nombre === false ? null : (string) $nombre;
        };
        $crearCategoria = function (string $sufijo) use ($pedir, $caminoCategoria, $root, $prefijo, $lang, $idCategoria, &$categorias): int {
            //RETORNO-IGNORADO: lo comprueba b1 por el id que deja en la base.
            $pedir($caminoCategoria('actions-add'), $root, ['name' => [$lang => "{$prefijo}-{$sufijo}"], 'baseLang' => $lang]);
            $categorias[$sufijo] = $idCategoria("{$prefijo}-{$sufijo}");
            return $categorias[$sufijo];
        };
        $editarCategoria = fn (array $cuerpo): array => $pedir($caminoCategoria('actions-edit'), $root, $cuerpo);
        $cuerpoCategoria = fn (int $id, string $nombre): array => ['id' => (string) $id, 'name' => [$lang => $nombre], 'baseLang' => $lang];

        $categoriaViva = $crearCategoria('cat-viva');
        $categoriaEliminada = $crearCategoria('cat-eliminada');
        $check($categoriaViva > 0 && $categoriaEliminada > 0, 'b1 CANARIO: las dos categorías se crean por la acción', "viva {$categoriaViva}, eliminada {$categoriaEliminada}");
        $categoriaInexistente = (int) $database->query("SELECT COALESCE(MAX(id), 0) + 1000 FROM `{$tablaCategorias}`")->fetchColumn();

        $controlCategoria = $editarCategoria($cuerpoCategoria($categoriaViva, "{$prefijo}-cat-viva-editada"));
        $check($exito($controlCategoria) && $nombreCategoria($categoriaViva) === "{$prefijo}-cat-viva-editada", 'b2 CONTROL: editar por la acción una viva sigue dando 200 y la cambia', $resumen($controlCategoria) . ', nombre ' . ($nombreCategoria($categoriaViva) ?? '(ninguno)'));

        $borradaCategoria = $pedir($caminoCategoria('actions-delete', ['id' => $categoriaEliminada]), $root, ['id' => (string) $categoriaEliminada]);
        $check($exito($borradaCategoria) && $nombreCategoria($categoriaEliminada) === null, 'b3 CANARIO: eliminarla la quita de la tabla', $resumen($borradaCategoria));

        $nadaCategoria = $editarCategoria($cuerpoCategoria($categoriaInexistente, "{$prefijo}-cat-nada"));
        $check($nadaCategoria['status'] === 404 && !$exito($nadaCategoria) && $mensaje($nadaCategoria) !== '' && $nombreCategoria($categoriaInexistente) === null, 'b4 DISCRIMINANTE: editar un id inexistente da 404 con su mensaje, y no aparece fila', $resumen($nadaCategoria));
        $resucitarCategoria = $editarCategoria($cuerpoCategoria($categoriaEliminada, "{$prefijo}-cat-resucitada"));
        $check($resucitarCategoria['status'] === 404 && $mensaje($resucitarCategoria) === $mensaje($nadaCategoria) && $nombreCategoria($categoriaEliminada) === null && $idCategoria("{$prefijo}-cat-resucitada") === 0, 'b5 DISCRIMINANTE: editar una eliminada da 404, como un id inexistente, y no vuelve', $resumen($resucitarCategoria));
        $soloIdCategoria = $editarCategoria(['id' => (string) $categoriaInexistente]);
        $check($soloIdCategoria['status'] === 404 && $mensaje($soloIdCategoria) === $mensaje($nadaCategoria), 'b6 DISCRIMINANTE: el 404 llega antes de validar el resto del cuerpo', $resumen($soloIdCategoria));

        $sinIdCategoria = $cuerpoCategoria(0, "{$prefijo}-cat-sin-id");
        unset($sinIdCategoria['id']);
        $faltaIdCategoria = $editarCategoria($sinIdCategoria);
        $menosUnoCategoria = $editarCategoria($cuerpoCategoria(-1, "{$prefijo}-cat-menos-uno"));
        $check($faltaIdCategoria['status'] === 400 && $menosUnoCategoria['status'] === 400 && $idCategoria("{$prefijo}-cat-sin-id") === 0 && $idCategoria("{$prefijo}-cat-menos-uno") === 0, 'b7 CONTROL: sin id o con -1 sigue el 400 de la operación, y no se crea nada', $resumen($faltaIdCategoria) . ' / -1 ' . $resumen($menosUnoCategoria));

        $borrarNadaCategoria = $pedir($caminoCategoria('actions-delete', ['id' => $categoriaInexistente]), $root, ['id' => (string) $categoriaInexistente]);
        $borrarOtraVezCategoria = $pedir($caminoCategoria('actions-delete', ['id' => $categoriaEliminada]), $root, ['id' => (string) $categoriaEliminada]);
        $check($borrarNadaCategoria['status'] === 404 && $borrarOtraVezCategoria['status'] === 404 && $mensaje($borrarNadaCategoria) !== '' && $mensaje($borrarOtraVezCategoria) === $mensaje($borrarNadaCategoria), 'b8 DISCRIMINANTE: borrar un id inexistente o una eliminada da 404 con su mensaje', $resumen($borrarNadaCategoria) . ' / eliminada ' . $resumen($borrarOtraVezCategoria));
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            $aprobaciones = SystemApprovalsMapper::model();
            foreach ([[$tablaPublicaciones, $publicaciones], [$tablaUsuarios, $usuarios]] as [$tablaReferencia, $ids]) {
                foreach ($ids as $id) {
                    $aprobaciones->resetAll();
                    //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                    $aprobaciones->delete(new WhereSegment([
                        new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, $tablaReferencia),
                        new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                    ]))->execute();
                }
            }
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
            foreach ($publicaciones as $id) {
                $database->exec("DELETE FROM `{$tablaPublicaciones}` WHERE id = " . (int) $id);
            }
            $database->prepare("DELETE FROM `{$tablaCategorias}` WHERE name LIKE ?")->execute(["{$prefijo}%"]);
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
        $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaPublicaciones}` WHERE title LIKE " . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query("SELECT COUNT(*) FROM `{$tablaCategorias}` WHERE name LIKE " . $database->quote("{$prefijo}%"))->fetchColumn()
         + (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        $quedanAprobaciones = 0;
        foreach ($publicaciones as $id) {
            $quedanAprobaciones += (int) $database->query('SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ' . $database->quote($tablaPublicaciones) . ' AND referenceValue = ' . $database->quote((string) $id))->fetchColumn();
        }
        $check($quedan === 0 && $quedanAprobaciones === 0, 'z1 no queda ninguna publicación, categoría, aprobación ni usuario de la prueba', "quedan {$quedan}, aprobaciones {$quedanAprobaciones}");
        $quedanCarpetas = array_filter($carpetas, 'is_dir');
        $check($quedanCarpetas === [], 'z2 no queda ninguna carpeta de archivos de la prueba', implode(', ', $quedanCarpetas));
    }

    return $balance();

})->setDescription('Editar por la acción una publicación o una categoría con un id que no existe, o una eliminada, da 404 antes de validar y guardar, y la fila no aparece ni cambia; borrar lo inexistente da 404; lo vivo se sigue editando (200) y sin id o con -1 sigue el 400 de la operación (H809). Por HTTP.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
