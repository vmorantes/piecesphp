<?php

//El orden aleatorio del listado de publicaciones llega a _all() como argumento (no lee ?random=yes de la petición), y su
//búsqueda por título lee % y _ como texto. Siembra ocho publicaciones zz- y las retira.
//@areas src/app/classes/Organizations/
//@areas src/app/classes/Publications/
//@areas src/app/classes/SystemApprovals/
//@requires-module Publications\PublicationsRoutes
//@lane alone aprobaciones pendientes en el arranque

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Terminal\CliActions;
use Publications\Controllers\PublicationsController;
use Publications\Controllers\PublicationsPublicController;
use Publications\Mappers\PublicationMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\Util\SystemApprovalManager;

CliActions::make('unit-tests:core/publications-random-order', function ($args) {

    echoTerminal("\e[33m[TEST:PublicationsRandomOrder] El aleatorio del listado llega por argumento, no por la petición\e[39m");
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
    $prefijoBase = rtrim((string) parse_url($base, \PHP_URL_PATH), '/');
    $pedir = function (string $url) use ($base, $prefijoBase): array {
        $path = str_contains($url, '://') ? (string) parse_url($url, \PHP_URL_PATH) : $url;
        $path = $prefijoBase !== '' && str_starts_with($path, $prefijoBase) ? substr($path, strlen($prefijoBase)) : $path;
        $query = (string) parse_url($url, \PHP_URL_QUERY);
        $handle = \Terminal\TestRun::curlInit();
        \Terminal\TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => $base . '/' . ltrim($path, '/') . ($query !== '' ? "?{$query}" : ''),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($handle);
        //Sin curl_close(): deprecado desde PHP 8.5, y aquí una deprecación aborta.
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
    };

    $prefijo = 'zz-prueba-pubrandom-' . bin2hex(random_bytes(3));
    $tablaPublicaciones = PublicationMapper::TABLE;
    $publicaciones = [];
    //Ocho filas: la probabilidad de que RAND() repita el orden de preferencia es 1/8! por llamada.
    $filas = 8;
    $intentos = 5;
    $preferencia = [];
    for ($i = 0; $i < $filas; $i++) {
        $preferencia[] = "{$prefijo}-r{$i}";
    }
    $titulos = fn (iterable $elementos): array => array_values(array_map(fn ($e) => (string) (is_array($e) ? ($e['title'] ?? '') : ($e->title ?? '')), is_array($elementos) ? $elementos : iterator_to_array($elementos)));
    $getOriginal = $_GET;

    try {
        $categoria = $database->query('SELECT id FROM `' . \Publications\Mappers\PublicationCategoryMapper::TABLE . '` ORDER BY id LIMIT 1')->fetchColumn();
        if (!$check($categoria !== false, 'c2 hay una categoría de publicaciones en la que sembrar')) {
            return $balance();
        }
        //La fecha pública decreciente fija el orden de preferencia: r0, r1… r7.
        $momento = time() - 3600;
        foreach ($preferencia as $indice => $titulo) {
            $fecha = date('Y-m-d H:i:s', $momento - $indice * 60);
            $database->prepare("INSERT INTO `{$tablaPublicaciones}` (title, content, seoDescription, author, category, mainImage, thumbImage, ogImage, folder, visits, publicDate, createdAt, createdBy, status, featured, meta)"
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?)')
                ->execute([$titulo, 'zz-', 'zz-', 1, (int) $categoria, '', '', '', $titulo, $fecha, $fecha, 1, PublicationMapper::ACTIVE, json_encode(['baseLang' => \PiecesPHP\Core\Config::get_lang(), 'langData' => new \stdClass])]);
            $publicaciones[] = (int) $database->lastInsertId();
        }
        //El listado solo enseña lo aprobado: init() les crea su fila y se aprueban aquí.
        SystemApprovalManager::init();
        foreach ($publicaciones as $idPublicacion) {
            $database->prepare('UPDATE `' . SystemApprovalsMapper::TABLE . '` SET status = ? WHERE referenceTable = ? AND referenceValue = ?')->execute([SystemApprovalsMapper::STATUS_APPROVED, $tablaPublicaciones, (string) $idPublicacion]);
        }

        echoTerminal('[a] El método, llamado directamente');
        $_GET['random'] = 'yes';
        $sinArgumento = [];
        for ($i = 0; $i < $intentos; $i++) {
            $sinArgumento[] = $titulos(PublicationsController::_all(1, 50, null, null, null, $prefijo)->elements());
        }
        $check($sinArgumento[0] === $preferencia, 'a1 CANARIO: el listado trae las ocho sembradas en orden de preferencia', implode(', ', $sinArgumento[0]));
        $check(count(array_unique(array_map('json_encode', $sinArgumento))) === 1 && $sinArgumento[0] === $preferencia, "a2 sin el argumento, orden de preferencia en {$intentos} llamadas aunque la petición traiga ?random=yes");
        $_GET = $getOriginal;
        $conArgumento = [];
        for ($i = 0; $i < $intentos; $i++) {
            $conArgumento[] = $titulos(PublicationsController::_all(1, 50, null, null, null, $prefijo, false, false, [], null, true)->elements());
        }
        $mismas = array_filter($conArgumento, fn (array $orden): bool => count($orden) === $filas && !array_diff($preferencia, $orden));
        $check(count($mismas) === $intentos, 'a3 con el argumento salen las mismas ocho filas');
        $check(count(array_filter($conArgumento, fn (array $orden): bool => $orden !== $preferencia)) > 0, "a4 con el argumento el orden se aparta del de preferencia en al menos una de {$intentos} llamadas");

        //La búsqueda por título lee % y _ como texto (ESCAPE '|'): como comodines, las dos encontrarían filas.
        $guionBajo = str_replace('-', '_', $prefijo);
        $porcentaje = "{$prefijo}%r1";
        $check($titulos(PublicationsController::_all(1, 50, null, null, null, $guionBajo)->elements()) === [] && $titulos(PublicationsController::_all(1, 50, null, null, null, $porcentaje)->elements()) === [] && $titulos(PublicationsController::_all(1, 50, null, null, null, "{$prefijo}-r3")->elements()) === ["{$prefijo}-r3"], 'a5 el título buscado con _ o % no casa como comodín; el literal, sí');

        echoTerminal('');
        echoTerminal('[b] La ruta del JSON público, la que pide listing.js');
        $sinPublicas = \Terminal\ConfigConditions::unmet('public-data');
        if ($sinPublicas !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m b1-b3: {$sinPublicas}.");
        } elseif (!$check($base !== '', 'b0 hay una base HTTP para pedir')) {
            return $balance();
        } else {
            $url = PublicationsPublicController::routeName('ajax-all', [], true);
            $consulta = 'page=1&perPage=50&title=' . rawurlencode($prefijo);
            $leer = function (string $consultaCompleta) use ($pedir, $url, $titulos): array {
                $respuesta = $pedir($url . '?' . $consultaCompleta);
                $datos = json_decode($respuesta['body'], true);
                return [$respuesta['status'], is_array($datos) ? $titulos((array) ($datos['elements'] ?? [])) : []];
            };
            [$estado, $orden] = $leer($consulta);
            $check($estado === 200 && $orden === $preferencia, 'b1 CANARIO: sin ?random=yes la ruta da el orden de preferencia', "HTTP {$estado}: " . implode(', ', $orden));
            $estados = [];
            $ordenes = [];
            for ($i = 0; $i < $intentos; $i++) {
                [$estados[], $ordenes[]] = $leer($consulta . '&random=yes');
            }
            $check(array_unique($estados) === [200] && count(array_filter($ordenes, fn (array $o): bool => count($o) === $filas && !array_diff($preferencia, $o))) === $intentos, 'b2 con ?random=yes responde 200 con las mismas ocho filas', 'HTTP ' . implode(', ', array_unique($estados)));
            $check(count(array_filter($ordenes, fn (array $o): bool => $o !== $preferencia)) > 0, "b3 con ?random=yes la ruta sigue desordenando: se aparta del orden de preferencia en al menos una de {$intentos} peticiones");
        }
    } finally {
        $_GET = $getOriginal;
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

})->setDescription('El orden aleatorio del listado de publicaciones llega a _all() como argumento y no se lee de la petición; la ruta del JSON público lo sigue pasando con ?random=yes.')->setEffects([CliActions::EFFECT_DATABASE])->register();
