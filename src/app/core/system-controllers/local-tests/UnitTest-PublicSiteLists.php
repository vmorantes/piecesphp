<?php

//Las listas por atributo (ADR 0099, P486, P487): el mismo veredicto en la importación y en CHECK.html, el pintado del
//servidor y la ruta de datos.
//@areas nucleo

use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteLists;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/lists', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteLists] Listas por atributo, «Cargar más» y búsqueda: las dos puertas y la ruta\e[39m");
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

    $checkJs = (string) @file_get_contents(basepath('app/classes/PiecesPHP/PublicSite/kit/pcs/check.js'));
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-lists-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-lists';
    $page = fn (string $body): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n";
    $row = fn (int $i): array => ['title' => "ZZ fila {$i}", 'url' => "/zz/fila-{$i}"];
    $all = array_map($row, range(0, 119));

    //Un paquete con una sola página (más una parte vacía), y los data/<recurso>.js de los recursos registrados.
    $makePackage = function (string $name, string $body) use ($root, $page): string {
        $folder = "{$root}/{$name}";
        SiteImporter::write("{$folder}/site/index.html", $page($body));
        SiteImporter::write("{$folder}/site/parts/vacia.html", "<p>ZZ</p>\n");
        //Formato 1 a propósito: un paquete anterior al formato 2 se sigue importando.
        SiteImporter::write("{$folder}/pcs.json", '{"name":"zz-lists","formatVersion":1,"files":{}}');
        foreach (DesignerKit::dataScripts() as $relative => $content) {
            SiteImporter::write("{$folder}/site/{$relative}", $content);
        }
        return $folder;
    };
    $phpProblems = function (string $folder) use ($root, $site): array {
        return (new SiteImporter($folder, $site, "{$root}/view", "{$root}/statics", "{$root}/backups"))->check();
    };
    $jsProblems = function (string $folder, string $source): ?array {
        $files = [];
        foreach (PublicSite::filesIn("{$folder}/site") as $relative) {
            $files["site/{$relative}"] = ['text' => (string) file_get_contents("{$folder}/site/{$relative}")];
        }
        $script = 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);'
            . 'process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))})';
        $process = proc_open('node -e ' . escapeshellarg($script), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fwrite($pipes[0], (string) json_encode(['check' => $source, 'files' => $files, 'rules' => MarkRules::rules()], JSON_UNESCAPED_UNICODE));
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[2]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        proc_close($process);
        $decoded = json_decode($output, true);
        return is_array($decoded) ? $decoded : null;
    };
    //Los problemas de site/index.html de un nivel; los avisos de la vista previa («no carga…», <title>) no cuentan.
    $of = fn (?array $problems, string $level): array => array_values(array_filter($problems ?? [], fn (array $p): bool => $p['level'] === $level && $p['file'] === 'site/index.html'));
    $verdict = fn (?array $problems): string => $of($problems, 'error') !== [] ? 'error' : ($of($problems, 'aviso') !== [] ? 'aviso' : 'bien');

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = SiteContract::swapForTesting(null);
    try {
        //─── Dos recursos de prueba: uno con paginador (120 filas) y otro sin él ───────────────────────────
        $fields = ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título ZZ'], 'url' => ['type' => ResourceContract::TYPE_URL, 'example' => '#']];
        ResourceRegistry::register(new ResourceContract('zz-paged', $fields, fn (int $count): array => array_slice($all, 0, $count), [], function (int $offset, int $limit, string $query) use ($all): array {
            $rows = $query === '' ? $all : array_values(array_filter($all, fn (array $r): bool => str_contains($r['title'], $query)));
            return array_slice($rows, $offset, $limit);
        }));
        ResourceRegistry::register(new ResourceContract('zz-flat', $fields, fn (int $count): array => array_slice($all, 0, $count)));
        //Un dato con lo que cerraría un <noscript> si el HTML relleno se volviera a leer y serializar.
        $payload = '</noscript><img src=x onerror=zz(document.domain)>';
        ResourceRegistry::register(new ResourceContract('zz-evil', $fields, fn (int $count): array => [['title' => $payload, 'url' => '/zz/mala']]));

        $good = '<div class="zz-grid" id="zz-l" data-pcs-list="zz-paged" data-pcs-count="3" data-pcs-skip="1"><h2>ZZ cabecera</h2>'
            . '<template><a class="zz-card" href="{{url}}">{{title}}</a></template><template data-pcs-empty><p>ZZ vacía</p></template></div>'
            . '<a href="#" data-pcs-more="zz-l">Más</a><form data-pcs-search="zz-l"><input type="search" name="q"></form>';
        $cases = [
            'buena' => [$good, 'bien'],
            'sin-molde' => ['<div id="zz-l" data-pcs-list="zz-paged"><p>sin molde</p></div>', 'error'],
            'campo-que-no-existe' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><a href="{{url}}">{{titulo}}</a></template></div>', 'error'],
            'mas-a-id-que-no-existe' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template></div><a href="#" data-pcs-more="zz-otra">Más</a>', 'error'],
            'recurso-sin-paginador' => ['<div id="zz-l" data-pcs-list="zz-flat"><template><b>{{title}}</b></template></div><a href="#" data-pcs-more="zz-l">Más</a>', 'aviso'],
            'tabla' => ['<table><tbody id="zz-l" data-pcs-list="zz-paged" data-pcs-count="2"><template><tr><td><a href="{{url}}">{{title}}</a></td></tr></template></tbody></table>', 'bien'],
            'molde-anidado' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b><template><a onclick="{{title}}">x</a></template></template></div>', 'error'],
            'vacio-con-noscript' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template><template data-pcs-empty><noscript><p>ZZ sin JavaScript</p></noscript></template></div>', 'bien'],
            'anidada' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b><div data-pcs-list="zz-paged"><template><i>{{title}}</i></template></div></template></div>', 'error'],
        ];

        echoTerminal('[1/4] El mismo veredicto en la importación y en CHECK.html');
        $check($checkJs !== '' && trim((string) shell_exec('node --version 2>/dev/null')) !== '', 'a0 hay check.js y node para ejecutarlo');
        $folders = [];
        foreach ($cases as $name => [$body, $expected]) {
            $folders[$name] = $makePackage($name, $body);
            $php = $phpProblems($folders[$name]);
            $js = $jsProblems($folders[$name], $checkJs);
            $check($js !== null && $verdict($php) === $expected && $verdict($js) === $expected, "a-{$name}: «{$expected}» en las dos", (string) json_encode(['php' => $of($php, 'error') ?: $of($php, 'aviso'), 'js' => $of($js, 'error') ?: $of($js, 'aviso')], JSON_UNESCAPED_UNICODE));
        }
        $folder = fn (string $name): string => (string) ($folders[$name] ?? '');
        $placeholders = array_filter($jsProblems($folder('buena'), $checkJs) ?? [], fn (array $p): bool => str_contains($p['message'], 'fuera de una lista'));
        $check($placeholders === [], 'a6 un {{campo}} en el molde de una lista por atributo no da el aviso «fuera de una lista»');
        echoTerminal(' ');

        echoTerminal('[2/4] La primera página la pinta el servidor, con el contenedor y el molde');
        $import = (new SiteImporter($folder('buena'), $site, "{$root}/view", "{$root}/statics", "{$root}/backups"))->import();
        $html = $import['ok'] ? (new SiteRenderer($site, "{$root}/view/{$site}", "{$root}/cache"))->renderPage('index') : '';
        $items = preg_match_all('/<a class="zz-card" href="[^"]*" data-pcs-item="">ZZ fila (\d+)<\/a>/', $html, $matches);
        $check($import['ok'] && $items === 3 && $matches[1] === ['1', '2', '3'], 'b1 tres filas, saltando la primera (data-pcs-skip="1"), con data-pcs-item', (string) json_encode([$import['problems'], $matches[1] ?? []], JSON_UNESCAPED_UNICODE));
        $check(str_contains($html, 'class="zz-grid" id="zz-l" data-pcs-list="zz-paged"') && str_contains($html, '<h2>ZZ cabecera</h2>') && preg_match('/ZZ fila 3<\/a><template data-pcs-next="4" data-pcs-final="0" data-pcs-source="[^"]*"><a class="zz-card" href="\{\{@url\}\}" data-pcs-item="">\{\{title\}\}<\/a><\/template>/', $html) === 1, 'b2 el contenedor se queda con lo suyo; las filas, justo antes del molde, que dice dónde sigue (4) y que no es la última', substr($html, (int) strpos($html, 'zz-grid'), 600));
        //Un molde de filas de tabla: se lee en su contexto (<tbody>), no en un <body>, que le quitaría <tr> y <td>.
        $tableSite = 'zz-lists-tabla';
        $tableImport = (new SiteImporter($folder('tabla'), $tableSite, "{$root}/view", "{$root}/statics", "{$root}/backups"))->import();
        $tableHtml = $tableImport['ok'] ? (new SiteRenderer($tableSite, "{$root}/view/{$tableSite}", "{$root}/cache"))->renderPage('index') : '';
        $check($tableImport['ok'] && preg_match_all('/<tr data-pcs-item=""><td><a href="\/zz\/fila-\d+">ZZ fila \d+<\/a><\/td><\/tr>/', $tableHtml) === 2 && preg_match('/<template data-pcs-next="2"[^>]*><tr data-pcs-item=""><td><a href="\{\{@url\}\}">\{\{title\}\}<\/a><\/td><\/tr><\/template>/', $tableHtml) === 1, 'b5 un molde de filas de tabla: dos <tr> con data-pcs-item y el molde que queda, entero', $tableImport['ok'] ? substr($tableHtml, (int) strpos($tableHtml, '<tbody'), 700) : (string) json_encode($tableImport['problems'], JSON_UNESCAPED_UNICODE));
        //Aquí <noscript> en el molde es error en las dos puertas (más estricto que escaparlo): el navegador lo lee distinto.
        $evil = $makePackage('noscript', '<div data-pcs-list="zz-evil"><template><noscript><img src="{{url}}" alt="{{title}}"></noscript></template></div>');
        $noscript = fn (?array $problems): bool => array_filter($problems ?? [], fn (array $p): bool => $p['level'] === 'error' && $p['file'] === 'site/index.html' && str_contains($p['message'], 'noscript')) !== [];
        $evilJs = $jsProblems($evil, $checkJs);
        $check($noscript($phpProblems($evil)) && $noscript($evilJs), 'b3 un <noscript> en el molde de una lista: error en la importación y en CHECK.html', (string) json_encode($evilJs, JSON_UNESCAPED_UNICODE));
        //El pcs.json de formato 1 se importó en b1; el instalado ya dice el formato vigente. Volver a mandar el mismo paquete
        //de formato 1 es un cambio de contrato, y lo dice (exportar de nuevo): nunca se importa a medias.
        $again = (new SiteImporter($folder('buena'), $site, "{$root}/view", "{$root}/statics", "{$root}/backups"))->import();
        $installed = json_decode((string) @file_get_contents("{$root}/view/{$site}/" . PublicSite::MANIFEST), true);
        $check(!$again['ok'] && str_contains((string) json_encode($again['problems'], JSON_UNESCAPED_UNICODE), 'cambia formatVersion') && ($installed['formatVersion'] ?? null) === MarkRules::formatVersion(), 'b4 el instalado guarda el formato vigente; el mismo paquete de formato 1 otra vez falla diciendo por qué (cambia formatVersion)', (string) json_encode($again['problems'], JSON_UNESCAPED_UNICODE));
        echoTerminal(' ');

        echoTerminal('[3/4] La ruta de datos');
        $context = new MarkContext($site, 'site-lists', null, 'https://zz.invalid/zz/otra');
        $ok = SiteLists::data('zz-paged', ['offset' => '4', 'limit' => '3'], $context);
        $check($ok['status'] === 200 && array_column($ok['body']['items'], 'title') === ['ZZ fila 4', 'ZZ fila 5', 'ZZ fila 6'] && $ok['body']['isFinal'] === false, 'c1 200 con el recurso bueno: las filas siguientes, solo con los campos del contrato', (string) json_encode($ok));
        $check(SiteLists::data('zz-nada', [], $context)['status'] === 404 && SiteLists::data('zz-flat', [], $context)['status'] === 404 && SiteLists::data('../zz', [], $context)['status'] === 404, 'c2 404 con un recurso desconocido, sin paginador o con un nombre que no vale');
        $capped = SiteLists::data('zz-paged', ['offset' => '0', 'limit' => '500'], $context);
        $check(count($capped['body']['items']) === MarkRules::listRules()['maxLimit'] && $capped['body']['isFinal'] === false, 'c3 el límite se recorta a ' . MarkRules::listRules()['maxLimit'], (string) count($capped['body']['items']));
        $excluded = SiteLists::data('zz-paged', ['offset' => '0', 'limit' => '3', 'exclude' => 'https://otro.invalid/zz/fila-1/'], $context);
        $check(array_column($excluded['body']['items'], 'title') === ['ZZ fila 0', 'ZZ fila 2', 'ZZ fila 3'], 'c4 exclude quita la fila de ese camino y completa el límite', (string) json_encode(array_column($excluded['body']['items'], 'title')));
        $searched = SiteLists::data('zz-paged', ['offset' => '0', 'limit' => '50', 'q' => 'fila 11'], $context);
        $check(array_column($searched['body']['items'], 'title') === ['ZZ fila 11', 'ZZ fila 110', 'ZZ fila 111', 'ZZ fila 112', 'ZZ fila 113', 'ZZ fila 114', 'ZZ fila 115', 'ZZ fila 116', 'ZZ fila 117', 'ZZ fila 118', 'ZZ fila 119'] && $searched['body']['isFinal'] === true, 'c5 q filtra y la última página dice isFinal', (string) json_encode($searched['body']));
        $check(SiteLists::data('zz-nada', ['offset' => '0'], $context)['body'] === ['items' => [], 'isFinal' => true], 'c6 el 404 no dice nada interno: la misma respuesta vacía para cualquier recurso que no se sirve');
        $huge = SiteLists::data('zz-paged', ['offset' => '999999999', 'limit' => 'x', 'q' => str_repeat('fila ', 100)], $context);
        $check($huge['status'] === 200 && $huge['body']['items'] === [] && $huge['body']['isFinal'] === true, 'c7 un desplazamiento enorme se recorta, un límite que no es un número vale el de por defecto y una búsqueda larga se corta: 200 vacía, sin error', (string) json_encode($huge));
        //Las rutas existen solo con un sitio activo: la CLI ve la misma configuración que la instalación servida.
        $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
        if ($base === '') {
            $matrixPath = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/files/dev/permissions-matrix.json';
            $matrix = is_file($matrixPath) ? json_decode((string) file_get_contents($matrixPath), true) : null;
            $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
        }
        $base = rtrim($base, '/');
        $http = function (string $url): array {
            $handle = \Terminal\TestRun::curlInit($url);
            \Terminal\TestRun::curlSetopt($handle, \CURLOPT_RETURNTRANSFER, true);
            \Terminal\TestRun::curlSetopt($handle, \CURLOPT_TIMEOUT, 20);
            \Terminal\TestRun::curlSetopt($handle, \CURLOPT_SSL_VERIFYPEER, false);
            \Terminal\TestRun::curlSetopt($handle, \CURLOPT_SSL_VERIFYHOST, 0);
            $body = curl_exec($handle);
            return ['status' => (int) curl_getinfo($handle, \CURLINFO_RESPONSE_CODE), 'body' => is_string($body) ? $body : ''];
        };
        $active = PublicSite::activeSite();
        if ($base === '') {
            $check(false, 'c8 hay una base HTTP con la que pedir', 'ni PCSPHP_WALK_BASE ni files/dev/permissions-matrix.json');
        } elseif ($active === null) {
            $script = $http("{$base}/site-lists/script.js");
            $check(PublicSite::listScriptURL() === '' && PublicSite::listDataURL('publications') === '' && $script['status'] === 404 && !str_contains($script['body'], 'PCS_LISTS_LOADED'), 'c8 sin sitio activo, las dos rutas no existen: ni dirección ni JavaScript (404 por HTTP)', (string) $script['status']);
        } else {
            $script = $http("{$base}/site-lists/script.js");
            $unknown = $http("{$base}/site-lists/zz-nada/");
            $check($script['status'] === 200 && str_contains($script['body'], 'PCS_LISTS_LOADED') && $unknown['status'] === 404 && json_decode($unknown['body'], true) === ['items' => [], 'isFinal' => true], "c8 con el sitio activo «{$active}», por HTTP: el JavaScript responde 200 y un recurso desconocido, 404 sin detalle", (string) json_encode([$script['status'], $unknown]));
        }
        echoTerminal(' ');

        //La búsqueda de la vista previa (listRows() de pcs.js, con node): solo el campo de búsqueda, como el paginador de
        //publications en el servidor (título). Sin title, el primer campo de texto; sin ninguno, no filtra.
        $pcsJs = (string) @file_get_contents(basepath('app/classes/PiecesPHP/PublicSite/kit/pcs/pcs.js'));
        $previewSearch = function (string $source, array $data, array $cases): ?array {
            $functions = '';
            foreach (['emptyRequested', 'exampleItems', 'valueOf', 'normalized', 'searchField', 'listRows'] as $name) {
                $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
            }
            $script = 'const a=JSON.parse(process.argv[1]);process.stdout.write(JSON.stringify(a.cases.map(([resource,query])=>{'
                . 'const f=new Function("window","PREVIEW_LIST_ROWS",a.functions+";return listRows")({PCS_DATA:a.data,location:{search:""}},4);'
                . 'return f(resource,0,50,query).items.map(i=>i.title||i.name||"")})))';
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions, 'data' => $data, 'cases' => $cases], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
            return is_array($decoded) ? $decoded : null;
        };
        $searchData = [
            'zz-con-titulo' => ['fields' => ['title' => ['type' => 'text', 'example' => 'x'], 'excerpt' => ['type' => 'text', 'example' => 'x']], 'items' => [['title' => 'Informe anual', 'excerpt' => 'trimestre'], ['title' => 'Boletín', 'excerpt' => 'otro']]],
            'zz-sin-titulo' => ['fields' => ['url' => ['type' => 'url', 'example' => '#'], 'name' => ['type' => 'text', 'example' => 'x'], 'excerpt' => ['type' => 'text', 'example' => 'x']], 'items' => [['name' => 'Resolución 12', 'excerpt' => 'informe'], ['name' => 'Aviso', 'excerpt' => 'resolución']]],
            'zz-sin-texto' => ['fields' => ['url' => ['type' => 'url', 'example' => '#']], 'items' => [['url' => '/a'], ['url' => '/b']]],
        ];
        $searchCases = [['zz-con-titulo', 'INFORME'], ['zz-con-titulo', 'trimestre'], ['zz-sin-titulo', 'resolucion'], ['zz-sin-texto', 'a']];
        $found = $previewSearch($pcsJs, $searchData, $searchCases);
        //Los ejemplos se repiten hasta PREVIEW_LIST_ROWS (4 aquí): cada coincidencia sale dos veces.
        $expected = [['Informe anual', 'Informe anual'], [], ['Resolución 12', 'Resolución 12'], ['', '', '', '']];
        $check($found === $expected, 'b6 la vista previa busca por título, sin mayúsculas ni tildes, como el servidor (no en el resumen); sin title, en el primer campo de texto; sin ninguno, no filtra', (string) json_encode($found, JSON_UNESCAPED_UNICODE));
        $title = SiteLists::data('zz-paged', ['offset' => '0', 'limit' => '50', 'q' => 'fila 11'], $context);
        $check(count($title['body']['items']) === 11, 'b7 y el paginador del servidor, con la misma consulta, también busca en el título', (string) count($title['body']['items']));
        echoTerminal(' ');

        echoTerminal('[4/4] Canarios');
        $withoutControls = str_replace('checkListControls(path, controls, listIds)', '', $checkJs);
        $check($withoutControls !== $checkJs && $verdict($jsProblems($folder('mas-a-id-que-no-existe'), $withoutControls)) === 'bien', 'd1 CANARIO: check.js sin checkListControls() no ve el «Cargar más» a un id que no existe, y a-mas-a-id-que-no-existe caería');
        $withoutTemplate = str_replace("if (templates.length === 0) {", 'if (false) {', $checkJs);
        $check($withoutTemplate !== $checkJs && $verdict($jsProblems($folder('sin-molde'), $withoutTemplate)) !== 'error', 'd2 CANARIO: check.js sin la comprobación del molde no ve la lista sin <template>, y a-sin-molde caería');
        $withoutNested = str_replace('if (inTemplate && Object.prototype.hasOwnProperty.call(node.attrs, lists.attribute)) {', 'if (false) {', $checkJs);
        $allFields = str_replace("return !wanted || field === null || normalized(valueOf(item, source.fields, field)).indexOf(wanted) !== -1", "return !wanted || Object.keys(source.fields).some(function (f) { return normalized(valueOf(item, source.fields, f)).indexOf(wanted) !== -1 })", $pcsJs);
        $check($allFields !== $pcsJs && ($previewSearch($allFields, $searchData, [['zz-con-titulo', 'trimestre']]) ?? [[]])[0] !== [], 'd4 CANARIO: una vista previa que busque en todos los campos encuentra «trimestre» en el resumen, y b6 caería');
        $check($withoutNested !== $checkJs && array_filter($jsProblems($folder('anidada'), $withoutNested) ?? [], fn (array $p): bool => str_contains($p['message'], 'dentro del molde')) === [], 'd3 CANARIO: check.js sin la comprobación de la lista anidada no la ve, y a-anidada perdería su error en CHECK.html');
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Listas por atributo, «Cargar más» y búsqueda: el mismo veredicto en PHP y en check.js, el pintado del servidor y la ruta.')->setEffects([CliActions::EFFECT_NONE])->register();
