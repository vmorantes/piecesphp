<?php

//La ficha de una publicación con el sitio por marcas: la fila que recibe es la de las listas, su {{url}} es la dirección
//de la ficha, la lista no consulta por fila y lo de siempre (404, 301, borrador oculto) no cambia. Siembra dos zz-.
//@areas src/app/classes/Publications/
//@areas nucleo
//@areas src/app/classes/SystemApprovals/
//@requires-module Publications\PublicationsRoutes
//@requires-config public-pages
//@lane alone aprobaciones pendientes en el arranque

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\Terminal\CliActions;
use Publications\Controllers\PublicationsController;
use Publications\Controllers\PublicationsPublicController;
use Publications\Mappers\PublicationMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\Util\SystemApprovalManager;

CliActions::make('unit-tests:core/publications-record', function ($args) {

    echoTerminal("\e[33m[TEST:PublicationsRecord] La ficha de una publicación: su fila, su URL y su visibilidad\e[39m");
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
    if (!$check($database !== null, 'c1 hay conexión a la base')) {
        return $balance();
    }

    //`base_url` en el terminal es `http://localhost`: no sirve. Igual que la pantalla de respaldos.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    if ($base === '') {
        $matrix = is_file("{$proyecto}/files/dev/permissions-matrix.json") ? json_decode((string) file_get_contents("{$proyecto}/files/dev/permissions-matrix.json"), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $base = rtrim($base, '/');
    if (!$check($base !== '', 'c2 hay una base HTTP para pedir', $base)) {
        return $balance();
    }
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    //El camino de una URL, sin el `http://localhost` del terminal ni la base del servidor.
    $camino = function (?string $url) use ($prefijoBase): string {
        $path = (string) parse_url((string) $url, \PHP_URL_PATH);
        $path = $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
        return '/' . ltrim($path, '/');
    };
    $pedir = function (string $url) use ($base, $camino): array {
        $location = null;
        $query = (string) parse_url($url, \PHP_URL_QUERY);
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . $camino($url) . ($query !== '' ? "?{$query}" : ''),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => function ($h, string $linea) use (&$location): int {
                if (stripos($linea, 'location:') === 0) {
                    $location = trim(substr($linea, 9));
                }
                return strlen($linea);
            },
        ]);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : '', 'location' => $location];
    };

    $prefijo = 'zz-agente-jtl-' . bin2hex(random_bytes(3));
    $tablaPublicaciones = PublicationMapper::TABLE;
    $publicaciones = [];

    try {
        $categoria = $database->query('SELECT id FROM `' . \Publications\Mappers\PublicationCategoryMapper::TABLE . '` ORDER BY id LIMIT 1')->fetchColumn();
        $autor = $database->query('SELECT id FROM `' . \PiecesPHP\UserSystem\ORM\UsersModel::TABLE . '` ORDER BY id LIMIT 1')->fetchColumn();
        if (!$check($categoria !== false && $autor !== false, 'c3 hay una categoría y un usuario con los que sembrar')) {
            return $balance();
        }
        $fecha = date('Y-m-d H:i:s', time() - 3600);
        $contenido = "<p>Contenido de {$prefijo} con <strong>formato</strong>.</p>";
        foreach (['visible' => PublicationMapper::ACTIVE, 'borrador' => PublicationMapper::DRAFT] as $clave => $estado) {
            $titulo = "{$prefijo} {$clave}";
            $database->prepare("INSERT INTO `{$tablaPublicaciones}` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, createdBy, status, featured, meta)"
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?)')
                ->execute([$titulo, $contenido, 'zz-', (int) $autor, (int) $categoria, 'statics/images/open_graph.jpg', 'statics/images/logo.png', '', str_replace(' ', '-', $titulo), $fecha, $fecha, (int) $autor, $estado, json_encode(['baseLang' => \PiecesPHP\Core\Config::get_lang(), 'langData' => new \stdClass])]);
            $id = (int) $database->lastInsertId();
            $publicaciones[$clave] = $id;
            //Con el slug fijo: sin preferSlug, getSlug() acuña uno distinto en cada llamada.
            $database->prepare("UPDATE `{$tablaPublicaciones}` SET preferSlug = ? WHERE id = ?")->execute([PublicationMapper::getEncryptIDForSlug($id), $id]);
        }
        echoTerminal('   publicaciones sembradas: ' . json_encode($publicaciones));
        //Las listas solo enseñan lo aprobado: init() les crea su fila y se aprueba la visible.
        SystemApprovalManager::init();
        $database->prepare('UPDATE `' . SystemApprovalsMapper::TABLE . '` SET status = ? WHERE referenceTable = ? AND referenceValue = ?')->execute([SystemApprovalsMapper::STATUS_APPROVED, $tablaPublicaciones, (string) $publicaciones['visible']]);

        $visible = new PublicationMapper($publicaciones['visible']);
        $fila = ResourceRegistry::publicationRow(ResourceRegistry::publicationItem($visible));
        $urlFicha = PublicationsPublicController::routeName('single', ['slug' => $visible->getSlug()], true);

        echoTerminal('[a] La fila de la publicación');
        $check($fila['url'] === $urlFicha && $urlFicha !== '', 'a1 el {{url}} de la fila es la ruta publications-single de su slug', "{$fila['url']} · {$urlFicha}");
        $check($fila['title'] === "{$prefijo} visible" && $fila['content'] === $contenido && $fila['author'] === $visible->authorFullName(), 'a2 la fila trae título, contenido en HTML y el nombre visible del autor', json_encode(array_intersect_key($fila, ['title' => 1, 'author' => 1]), \JSON_UNESCAPED_UNICODE) ?: '');
        $check($fila['mainImage'] === baseurl('statics/images/open_graph.jpg') && $fila['image'] === baseurl('statics/images/logo.png'), 'a2b mainImage es la imagen principal e image la miniatura', "{$fila['mainImage']} · {$fila['image']}");
        $contrato = ResourceRegistry::get('publications');
        if ($check($contrato !== null, 'a3 el recurso publications está registrado')) {
            $campos = array_keys($contrato->fields);
            sort($campos);
            $deFila = array_keys($fila);
            sort($deFila);
            $check($campos === $deFila, 'a4 la fila tiene exactamente los campos del contrato', implode(', ', $deFila) . ' · ' . implode(', ', $campos));
            $pagina = $contrato->page(0, 10, $prefijo, new MarkContext('zz', 'index'));
            $deLista = array_values(array_filter($pagina['rows'], fn (array $r): bool => ($r['title'] ?? '') === "{$prefijo} visible"));
            $check(count($pagina['rows']) === 1 && count($deLista) === 1, 'a5 la lista buscada por el prefijo trae la visible y no el borrador', (string) count($pagina['rows']));
            //La lista no lleva los campos html (la ruta anónima de las listas no sirve el HTML de cada fila); lo demás, igual.
            $sinHtml = array_diff_key($fila, array_filter($contrato->fields, fn (array $campo): bool => $campo['type'] === ResourceContract::TYPE_HTML));
            $diferentes = array_keys(array_diff_assoc($sinHtml, $deLista[0] ?? []) + array_diff_assoc($deLista[0] ?? [], $sinHtml));
            $check(isset($deLista[0]) && $diferentes === [] && !array_key_exists('content', $deLista[0]) && ($fila['content'] ?? '') !== '', 'a6 la fila de la lista y la de la ficha son la misma, campo a campo (mainImage incluido), salvo el content (html), que solo lleva la ficha', implode(', ', $diferentes));

            echoTerminal(' ');
            echoTerminal('[d] La lista no consulta por fila');
            //Questions es de la sesión: el listado tiene que ir por la misma conexión que la suite.
            $preguntas = fn (): int => (int) $database->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1];
            $consultas = function (callable $hacer) use ($preguntas): int {
                $antes = $preguntas();
                $hacer();
                return $preguntas() - $antes - 1;
            };
            $mismaConexion = PublicationMapper::model()->getDatabase() === $database && (new BaseModel())->getDatabase() === $database;
            $check($mismaConexion, 'd1 CANARIO: el listado usa la misma conexión que la suite');
            //page(0, 10) pide al proveedor 11 filas: la página 1 de _all() con 11 por página y el mismo título.
            $soloAll = $consultas(fn () => PublicationsController::_all(1, 11, null, null, null, $prefijo, withItemHTML: false)->elements());
            $conFilas = $consultas(fn () => $contrato->page(0, 10, $prefijo, new MarkContext('zz', 'index')));
            $porFila = $consultas(fn () => new PublicationMapper($publicaciones['visible']));
            echoTerminal("   _all() solo: {$soloAll} · la página del recurso: {$conFilas} · releer una fila como mapper: {$porFila}");
            $check($mismaConexion && $soloAll > 0 && $porFila > 0 && $conFilas === $soloAll, 'd2 DISCRIMINANTE: la página del recurso hace las mismas consultas que _all() solo, sin la vista de cada una (releer cada fila sumaría al menos una)', "{$conFilas} / {$soloAll}");
        }

        echoTerminal(' ');
        echoTerminal('[b] La ficha por HTTP');
        $ficha = $pedir($fila['url']);
        $check($ficha['status'] === 200 && str_contains($ficha['body'], "{$prefijo} visible"), 'b1 CANARIO: el {{url}} de la fila responde 200 sin redirigir, con su título', "HTTP {$ficha['status']}");
        $tokenDe = fn (string $slug): string => (string) substr($slug, (int) strrpos($slug, '-') + 1);
        $otroSlug = PublicationsPublicController::routeName('single', ['slug' => 'otra-cosa-' . $tokenDe($visible->getSlug())], true);
        $redirige = $pedir($otroSlug);
        $check($redirige['status'] === 301 && $camino($redirige['location']) === $camino($fila['url']), 'b2 otro slug con el token bueno: 301 a la URL de la fila', "HTTP {$redirige['status']} → " . (string) $redirige['location']);
        $noExiste = $pedir(PublicationsPublicController::routeName('single', ['slug' => "{$prefijo}-no-existe"], true));
        $check($noExiste['status'] === 404, 'b3 un slug que no existe: 404', "HTTP {$noExiste['status']}");
        $borrador = new PublicationMapper($publicaciones['borrador']);
        $sinSesion = $pedir(PublicationsPublicController::routeName('single', ['slug' => $borrador->getSlug()], true));
        $check($sinSesion['status'] === 404 && !str_contains($sinSesion['body'], "{$prefijo} borrador"), 'b4 el borrador sin sesión: 404 y sin su título', "HTTP {$sinSesion['status']}");

        echoTerminal(' ');
        echoTerminal('[c] Sin sitio activo, la vista de siempre');
        $sitio = PublicSite::activeSite();
        if ($sitio !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m c1: hay un sitio activo («{$sitio}»); la ficha con el sitio la comprueba el censo de la integración.");
        } else {
            $check($ficha['status'] === 200 && str_contains($ficha['body'], 'publications-regular-section-detail') && str_contains($ficha['body'], 'class="post-content"'), 'c1 la ficha es public/single de siempre (su bloque de relacionadas y su contenido)');
        }
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        echoTerminal(' ');
        echoTerminal('[z] Limpieza');
        try {
            $aprobaciones = SystemApprovalsMapper::model();
            foreach ($publicaciones as $id) {
                $aprobaciones->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $aprobaciones->delete(new WhereSegment([
                    new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, $tablaPublicaciones),
                    new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                ]))->execute();
                $database->exec("DELETE FROM `{$tablaPublicaciones}` WHERE id = " . (int) $id);
            }
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaPublicaciones}` WHERE title LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        $quedanAprobaciones = 0;
        foreach ($publicaciones as $id) {
            $quedanAprobaciones += (int) $database->query('SELECT COUNT(*) FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ' . $database->quote($tablaPublicaciones) . ' AND referenceValue = ' . $database->quote((string) $id))->fetchColumn();
        }
        $check($quedan === 0 && $quedanAprobaciones === 0, 'z1 no queda ninguna publicación ni aprobación de la prueba', "publicaciones {$quedan}, aprobaciones {$quedanAprobaciones}");
    }

    return $balance();

})->setDescription('La ficha de una publicación: la fila del recurso publications es la misma en la lista y en la ficha, su {{url}} es la URL de la ficha, y el 404, el 301 al slug y el borrador oculto no cambian.')->setEffects([CliActions::EFFECT_DATABASE])->register();
