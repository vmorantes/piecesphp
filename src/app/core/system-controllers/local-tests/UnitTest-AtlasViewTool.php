<?php

//El mapa del código, R6a (ADR 0091): `view` en el MCP y las páginas de las vistas, lo que se rechaza, ningún secreto,
//la huella del JS por contenido y atlas_status con una pasada. Escribe solo en su temporal, que borra.
//@areas nucleo
//@requires-module Publications\PublicationsRoutes
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasMarkdown;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Core\Atlas\Expression;
use PiecesPHP\Core\Atlas\JsTexts;
use PiecesPHP\Core\Atlas\TextIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Core\Atlas\ViewIndex;
use PiecesPHP\Core\Mcp\DevServer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-view-tool', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasViewTool] view: quién pinta una vista, con qué datos y sus textos; y sus páginas\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 900);
    $publications = 'Publications\\Controllers\\PublicationsController';
    $listFile = 'app/classes/Publications/Views/publications/list.php';
    $headerFile = 'app/view/panel/built-in/content/page-header.php';
    $workspaceFile = 'app/view/panel/built-in/utilities/image-upload-card/workspace.php';
    $symbolsOf = fn(array $view): array => array_column((array) ($view['renderedBy']['items'] ?? []), 'symbol');
    $one = function (array $answer, string $file): array {
        foreach ((array) ($answer['views'] ?? []) as $view) {
            if (($view['file'] ?? null) === $file) {
                return $view;
            }
        }
        return [];
    };
    //Todos los valores de una respuesta, a cualquier profundidad, bajo una clave «value».
    $values = function (mixed $data) use (&$values): array {
        $found = [];
        foreach (is_array($data) ? $data : [] as $key => $item) {
            if ($key === 'value') {
                $found[] = $item;
            }
            array_push($found, ...$values($item));
        }
        return $found;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-view-tool-' . bin2hex(random_bytes(4));
    $remove = function (string $path) use (&$remove): void {
        if (is_link($path)) {
            //RETORNO-IGNORADO: la limpieza; un enlace se quita sin seguirlo, y el último check comprueba el temporal.
            @unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $item) {
                if ($item !== '.' && $item !== '..') {
                    $remove($path . '/' . $item);
                }
            }
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @rmdir($path);
        } elseif (is_file($path)) {
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @unlink($path);
        }
    };

    try {
        Atlas::reset();
        echoTerminal("\e[36m[a] Atlas::views(): los canarios por símbolo y su caché\e[39m");
        $started = hrtime(true);
        $index = Atlas::views();
        $cold = round((hrtime(true) - $started) / 1e6);
        $started = hrtime(true);
        $again = Atlas::views();
        $warm = round((hrtime(true) - $started) / 1e6, 1);
        $sitesOf = fn(string $symbol): array => array_values(array_filter((array) $index['sites'], fn(array $site): bool => $site['symbol'] === $symbol));
        $list = array_column($sitesOf($publications . '::listView'), 'resolved');
        $check(in_array($listFile, $list, true), "a1 {$publications}::listView pinta {$listFile}", $show($list));
        $partials = array_values(array_filter((array) $index['sites'], fn(array $site): bool => $site['file'] === $listFile));
        $check(in_array($headerFile, array_column($partials, 'resolved'), true) && count((array) ($index['views'][$listFile]['partials'] ?? [])) === count($partials), "a2 {$listFile} pinta {$headerFile}", $show($partials));
        $check(array_column($sitesOf('\\imageUploaderForCropperAdminViews'), 'resolved') === [$workspaceFile], "a3 \\imageUploaderForCropperAdminViews pinta {$workspaceFile}");
        $check($again === $index && $warm < 50, "a4 views() se guarda por grafo: la segunda vez, lo mismo ({$cold} ms en frío, {$warm} ms en caliente)");
        $property = new \ReflectionProperty(Atlas::class, 'views');
        $property->setValue(null, ['graph' => new CallGraph([]), 'index' => []]);
        $oldTokens = \WeakReference::create(TokenIndex::get());
        $rebuilt = Atlas::views();
        $check($oldTokens->get() !== TokenIndex::get() && count((array) ($rebuilt['views'] ?? [])) === count((array) $index['views']), 'a5 DISCRIMINANTE: con otro grafo, views() se rehace con un índice de tokens nuevo');
        $requests = Atlas::textRequests();
        $byView = array_values(array_filter((array) $requests['requests'], fn(array $request): bool => $request['precision'] === TextIndex::VIEW));
        $check(count($byView) > 500 && array_filter($byView, fn(array $request): bool => !is_array($request['groups'] ?? null) || $request['groups'] === []) === [], 'a6 textRequests() se arma con las vistas: ' . count($byView) . ' peticiones «por vista», cada una con sus grupos');

        echoTerminal("\e[36m[b] Atlas::view(): las tres entradas y lo que se rechaza\e[39m");
        $byFile = Atlas::view($listFile);
        $listView = $one($byFile, $listFile);
        $langGroup = array_values(array_filter((array) ($listView['data']['items'] ?? []), fn(array $item): bool => $item['variable'] === '$langGroup'));
        $check(!isset($byFile['error']) && in_array($publications . '::listView', $symbolsOf($listView), true) && ($langGroup[0]['value'] ?? null) === \Publications\Controllers\PublicationsController::LANG_GROUP && isset($listView['texts']['byGroup'][\Publications\Controllers\PublicationsController::LANG_GROUP]) && in_array($headerFile, array_column((array) ($listView['partials']['items'] ?? []), 'resolved'), true) && in_array($headerFile, array_column((array) ($byFile['nested']['items'] ?? []), 'file'), true), 'b1 por archivo: la pinta listView, con $langGroup = LANG_GROUP (cotejado con la constante viva), sus textos en ese grupo y la cabecera de parcial', $show($listView));
        $byName = Atlas::view(null, 'list', $publications);
        $check(!isset($byName['error']) && $one($byName, $listFile) !== [], "b2 por nombre y clase: render('list') en {$publications} es {$listFile}", $show(array_column((array) ($byName['views'] ?? []), 'file')));
        $byRoute = Atlas::view(null, null, null, 'publications-admin-list');
        $check(!isset($byRoute['error']) && $one($byRoute, $listFile) !== [], 'b3 por ruta: publications-admin-list pinta la lista (y su cabecera, en nested)', $show([array_column((array) ($byRoute['views'] ?? []), 'file'), $byRoute['notSeen'] ?? null]));
        $workspace = $one(Atlas::view($workspaceFile), $workspaceFile);
        $check(in_array('\\imageUploaderForCropperAdminViews', $symbolsOf($workspace), true), 'b4 por archivo: workspace.php la pinta \\imageUploaderForCropperAdminViews');
        $outside = [];
        foreach (['app/core/bootstrap.php', '../../../etc/passwd', '/etc/passwd', 'app/view/zz-no-existe.php', 'app/classes/Publications/Views/publications/../../../../core/bootstrap.php'] as $path) {
            $answer = Atlas::view($path);
            if (!isset($answer['error']) || isset($answer['views'])) {
                $outside[] = $path;
            }
        }
        $check($outside === [], 'b5 DISCRIMINANTE: un archivo que no es una vista del índice (bootstrap.php, rutas con «..», absolutas o que no existen) se rechaza', $show($outside));
        //findFile() dice dónde está una clase sin cargarla.
        $loader = array_values(\Composer\Autoload\ClassLoader::getRegisteredLoaders())[0] ?? null;
        $foreign = null;
        foreach (['Mpdf\\Mpdf', 'PhpOffice\\PhpSpreadsheet\\Spreadsheet', 'Complex\\Complex', 'Matrix\\Matrix', 'DeepCopy\\DeepCopy'] as $candidate) {
            if ($foreign === null && !class_exists($candidate, false) && $loader !== null && $loader->findFile($candidate) !== false) {
                $foreign = $candidate;
            }
        }
        $indexed = null;
        foreach (AtlasStore::app()->graph()->symbols() as $id => $symbol) {
            if ($indexed === null && ($symbol['kind'] ?? null) === 'class' && str_starts_with((string) ($symbol['file'] ?? ''), 'app/classes/') && !class_exists((string) $id, false)) {
                $indexed = (string) $id;
            }
        }
        $foreignAnswer = $foreign !== null ? Atlas::view(null, 'list', $foreign) : [];
        $indexedAnswer = $indexed !== null ? Atlas::view(null, 'zz-no-existe', $indexed) : [];
        $check($foreign !== null && isset($foreignAnswer['error']) && !class_exists($foreign, false), "b6 DISCRIMINANTE: una clase que src/app no declara ({$foreign}, autocargable y sin cargar) se rechaza y sigue sin cargar", $show($foreignAnswer));
        $check($indexed !== null && isset($indexedAnswer['error']) && !class_exists($indexed, false), "b7 DISCRIMINANTE: una clase indexada sin cargar ({$indexed}) se contesta por el grafo y sigue sin cargar", $show($indexedAnswer));
        $check(isset(Atlas::view(null, null, null, 'zz-no-existe')['error']) && isset(Atlas::view()['error']), 'b8 una ruta que no existe, o ninguna entrada: error');
        $fake = [
            'views' => ['app/view/zz.php' => ['kind' => ViewIndex::KIND_GLOBAL, 'renderedBy' => [], 'uses' => ['$apiKey', '$password', '$titulo', '$token', '$suelta'], 'assigns' => [], 'docVars' => [], 'partials' => []]],
            'sites' => [],
            'bound' => ['app/view/zz.php' => [
                '$apiKey' => [['value' => 'abc', 'from' => 'data', 'at' => 'x.php:1', 'site' => 's']],
                '$password' => [['value' => 'hunter2', 'from' => 'data', 'at' => 'x.php:2', 'site' => 's']],
                '$titulo' => [['value' => 'sk-abcdefghijklmnopqrstuvwx', 'from' => 'data', 'at' => 'x.php:3', 'site' => 's']],
                '$token' => [['from' => 'data', 'at' => 'x.php:4', 'site' => 's']],
            ]],
            'notSeen' => [], 'unresolved' => [], 'dynamicData' => [],
        ];
        $secret = Atlas::viewExplain($fake, 'app/view/zz.php', ['requests' => []]);
        $shown = $values($secret);
        $check($shown === [Expression::HIDDEN, Expression::HIDDEN, Expression::HIDDEN] && !str_contains((string) json_encode($secret), 'hunter2') && $secret['unbound'] === ['$suelta'], 'b9 DISCRIMINANTE: un valor con nombre de secreto ($apiKey, $password) o con forma de credencial no se enseña; uno sin valor, sin valor; lo que nadie ata, en unbound', $show($secret['data'] ?? null));
        $leaks = [];
        foreach (array_keys((array) $index['views']) as $file) {
            foreach ($values(Atlas::viewExplain($index, (string) $file, $requests)) as $value) {
                if ($value !== Expression::HIDDEN && \PiecesPHP\Core\Atlas\AtlasSecrets::credentialLike($value)) {
                    $leaks[] = $file;
                }
            }
        }
        $check($leaks === [], 'b10 en las ' . count((array) $index['views']) . ' vistas del árbol, ningún valor con forma de credencial', $show($leaks));
        $header = $one(Atlas::view($headerFile), $headerFile);
        $check(($header['renderedBy']['truncated'] ?? false) === true && count((array) $header['renderedBy']['items']) === Atlas::VIEW_ITEMS_LIMIT && (int) $header['renderedBy']['total'] > Atlas::VIEW_ITEMS_LIMIT, 'b11 la cabecera común: sus ' . (int) ($header['renderedBy']['total'] ?? 0) . ' sitios, con tope de ' . Atlas::VIEW_ITEMS_LIMIT . ' y el total');
        $call = fn(array $arguments): array => (array) DevServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'view', 'arguments' => $arguments]]);
        $check(($call([])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && ($call(['name' => 'list'])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && ($call(['file' => $listFile, 'route' => 'x'])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && ($call(['file' => 'app/core/bootstrap.php'])['result']['isError'] ?? null) === true, 'b12 por el MCP: sin entrada, name sin class o dos entradas: -32602; fuera del índice: isError');

        echoTerminal("\e[36m[c] bin/mcp: tres entradas por la entrada estándar\e[39m");
        $requestsIn = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'zz', 'version' => '0']]],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'view', 'arguments' => ['file' => $listFile]]],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'view', 'arguments' => ['name' => 'list', 'class' => $publications]]],
            ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'view', 'arguments' => ['route' => 'publications-admin-list']]],
            ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'view', 'arguments' => ['file' => $workspaceFile]]],
        ];
        $bin = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/bin/mcp';
        $process = proc_open([$bin], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $answers = [];
        $times = [];
        $errors = '';
        if (is_resource($process)) {
            foreach ($requestsIn as $message) {
                $started = hrtime(true);
                //RETORNO-IGNORADO: si no se escribe, no hay respuesta y c1 lo dice.
                fwrite($pipes[0], json_encode($message) . "\n");
                $line = fgets($pipes[1]);
                $times[$message['id']] = round((hrtime(true) - $started) / 1e6);
                $answers[$message['id']] = is_string($line) ? json_decode($line, true) : null;
            }
            //RETORNO-IGNORADO: cerrar la entrada es la señal de fin para bin/mcp.
            fclose($pipes[0]);
            $errors = (string) stream_get_contents($pipes[2]);
            //RETORNO-IGNORADO: tubos propios de la prueba, ya leídos.
            fclose($pipes[1]);
            //RETORNO-IGNORADO: tubos propios de la prueba, ya leídos.
            fclose($pipes[2]);
            //RETORNO-IGNORADO: el código de salida no se juzga aquí; las respuestas sí.
            proc_close($process);
        }
        $data = fn(int $id): array => (array) json_decode((string) ($answers[$id]['result']['content'][0]['text'] ?? ''), true);
        echoTerminal('   tiempos (ms) por petición: ' . $show($times) . ' — la 2 es la primera de view (en frío: refresca y arma vistas y textos)');
        $check(in_array($publications . '::listView', $symbolsOf($one($data(2), $listFile)), true) && ($answers[2]['result']['isError'] ?? null) === false, 'c1 bin/mcp, por archivo: list.php la pinta listView');
        $check($one($data(3), $listFile) !== [] && ($answers[3]['result']['isError'] ?? null) === false, "c2 bin/mcp, por nombre y clase: render('list') en PublicationsController");
        $check($one($data(4), $listFile) !== [] && in_array($headerFile, array_column((array) ($data(4)['nested']['items'] ?? []), 'file'), true), 'c3 bin/mcp, por ruta: publications-admin-list pinta la lista y, dentro, la cabecera');
        $check(in_array('\\imageUploaderForCropperAdminViews', $symbolsOf($one($data(5), $workspaceFile)), true), 'c4 bin/mcp, workspace.php: la pinta \\imageUploaderForCropperAdminViews');
        $check($errors === '', 'c5 nada en la salida de error', mb_substr($errors, 0, 200));

        echoTerminal("\e[36m[d] La huella del JS y atlas_status\e[39m");
        $fingerprint = new \ReflectionMethod(Atlas::class, 'jsFingerprint');
        $src = $root . '/zz-src';
        if (!mkdir($src . '/statics/core/js', 0777, true) || file_put_contents($src . '/statics/core/js/a.js', "_i18n('zz', 'a')\n") === false || !touch($src . '/statics/core/js/a.js', 1700000000) || !touch($src . '/statics/core/js', 1700000000)) {
            throw new \RuntimeException("no se pudo preparar {$src}");
        }
        clearstatcache();
        $seen = ['status' => JsTexts::STATUS_APPLIES, 'universe' => ['files' => ['statics/core/js/a.js']]];
        $before = $fingerprint->invoke(null, $seen, $src);
        if (file_put_contents($src . '/statics/core/js/a.js', "_i18n('zz', 'b')\n") === false || !touch($src . '/statics/core/js/a.js', 1700000000) || !touch($src . '/statics/core/js', 1700000000)) {
            throw new \RuntimeException('no se pudo reescribir a.js');
        }
        clearstatcache();
        $check($fingerprint->invoke(null, $seen, $src) !== $before && filesize($src . '/statics/core/js/a.js') === 17, 'd1 DISCRIMINANTE: el mismo archivo, con la misma fecha y el mismo tamaño y otro contenido, cambia la huella');
        $store = AtlasStore::app();
        $passes = $store->hashPasses();
        $status = Atlas::status();
        $check($store->hashPasses() - $passes === 1 && is_bool($status['upToDateBeforeAsking']) && $status['saved']['upToDate'] === true, 'd2 DISCRIMINANTE: atlas_status mide el sha1 del árbol una sola vez (antes, tres) y deja lo guardado al día', $show(['pasadas' => $store->hashPasses() - $passes]));

        echoTerminal("\e[36m[e] El Markdown: una página por vista y «Pinta»\e[39m");
        $started = hrtime(true);
        $pages = AtlasMarkdown::app()->pages();
        $elapsed = round((hrtime(true) - $started) / 1e6);
        $viewPages = array_values(array_filter(array_keys($pages), fn(string $name): bool => str_starts_with($name, 'views/')));
        $check(count($viewPages) === count((array) $index['views']) && isset($pages[AtlasMarkdown::VIEWS_INDEX]) && str_contains($pages[AtlasMarkdown::README] ?? '', '(' . AtlasMarkdown::VIEWS_INDEX . ')'), 'e1 una página por vista (' . count($viewPages) . " de " . count($pages) . " páginas, {$elapsed} ms) y su índice, enlazado desde el README");
        $listPage = $pages[AtlasMarkdown::viewPage($listFile)] ?? '';
        $check(str_contains($listPage, '## Quién la pinta (1)') && str_contains($listPage, '::listView`](') && str_contains($listPage, '| `$langGroup` | data |') && str_contains($listPage, '`publications-lang`') && str_contains($listPage, '](' . AtlasMarkdown::relative(AtlasMarkdown::viewPage($listFile), AtlasMarkdown::viewPage($headerFile)) . ')') && str_contains($listPage, '](' . AtlasMarkdown::relative(AtlasMarkdown::viewPage($listFile), AtlasMarkdown::textPage('publications-lang')) . ')'), 'e2 la página de list.php: quién la pinta enlazado, $langGroup con su valor, la cabecera y el grupo de textos enlazados', mb_substr($listPage, 0, 700));
        $routePage = $pages[AtlasMarkdown::routePage('publications-admin-list')] ?? '';
        $typePage = $pages['types/Publications/Controllers/PublicationsController.md'] ?? '';
        $check(str_contains($routePage, '## Pinta (') && str_contains($routePage, '](' . AtlasMarkdown::relative(AtlasMarkdown::routePage('publications-admin-list'), AtlasMarkdown::viewPage($listFile)) . ')') && str_contains($typePage, '**Pinta** ('), 'e3 «Pinta» en la página de la ruta (con la lista enlazada) y en la del controlador', mb_substr($routePage, (int) strpos($routePage, '## Pinta'), 400));
        $broken = [];
        $links = 0;
        foreach ([...$viewPages, AtlasMarkdown::VIEWS_INDEX, AtlasMarkdown::routePage('publications-admin-list')] as $name) {
            if (preg_match_all('/\]\(([^)]+)\)/', $pages[$name], $matches) === false) {
                $broken[] = "{$name}: preg_match_all falló";
                continue;
            }
            foreach ($matches[1] as $target) {
                $links++;
                $parts = [];
                foreach (explode('/', dirname($name) . '/' . $target) as $part) {
                    if ($part === '..') {
                        array_pop($parts);
                    } elseif ($part !== '.' && $part !== '') {
                        $parts[] = $part;
                    }
                }
                if (!isset($pages[implode('/', $parts)])) {
                    $broken[] = "{$name} → {$target}";
                }
            }
        }
        $check($links > 1000 && $broken === [], "e4 DISCRIMINANTE: los {$links} enlaces de las páginas de vistas, de su índice y de la ruta van a una página que se genera", $show(array_slice($broken, 0, 5)));
        $graph = (new AtlasStore($root . '/zz-src/app', $root . '/zz-src'))->graph();
        $hostile = $fake;
        $hostile['bound']['app/view/zz.php']['$titulo'] = [['value' => "a|b`c<script>x</script>", 'from' => 'data', 'at' => 'x.php:3', 'site' => 's']];
        $hostilePage = (new AtlasMarkdown($graph, [], [], null, null, null, [], [], null, $hostile))->pages()[AtlasMarkdown::viewPage('app/view/zz.php')] ?? '';
        $row = array_values(array_filter(explode("\n", $hostilePage), fn(string $line): bool => str_starts_with($line, '| `$titulo`')));
        $check(count($row) === 1 && str_contains($row[0], "`a\\|b'c<script>x</script>`") && substr_count(str_replace('\\|', '', $row[0]), '|') === 5 && !str_contains($hostilePage, 'hunter2'), 'e5 DISCRIMINANTE: un valor con | y ` va escapado en su celda, como código; y el secreto, tampoco en la página', $show($row));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
        Atlas::reset();
    }
    $check(!file_exists($root), 'z1 el temporal ya no existe', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R6a (ADR 0091): la herramienta view (por archivo, por nombre y clase y por ruta) con canarios del árbol fijados por símbolo, el rechazo de lo que no está en el índice sin autocargar, ningún valor secreto, view por bin/mcp, la huella del JS por contenido, atlas_status con una pasada y las páginas de las vistas con «Pinta».')->setEffects([CliActions::EFFECT_FILES])->register();
