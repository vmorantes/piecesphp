<?php

//Las listas por atributo (ADR 0099, P486, P487): el mismo veredicto en la importación y en CHECK.html, el pintado del
//servidor y la ruta de datos.
//@areas nucleo

use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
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

    //Un paquete con una sola página (más una parte vacía), y los data/<recurso>.js de los recursos registrados. Con
    //$record, también la ficha de ese recurso: una lista con {{url}} sin ficha en el paquete da aviso (H763).
    $makePackage = function (string $name, string $body, string $record = '') use ($root, $page): string {
        $folder = "{$root}/{$name}";
        SiteImporter::write("{$folder}/site/index.html", $page($body));
        if ($record !== '') {
            SiteImporter::write("{$folder}/site/ficha.html", str_replace('<head>', "<head><meta name=\"pcs-record\" content=\"{$record}\">", $page("<article data-pcs-record=\"{$record}\"><template><h1>{{title}}</h1></template></article>")));
        }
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
            'buena' => [$good, 'bien', 'zz-paged'],
            'sin-molde' => ['<div id="zz-l" data-pcs-list="zz-paged"><p>sin molde</p></div>', 'error'],
            'campo-que-no-existe' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><a href="{{url}}">{{titulo}}</a></template></div>', 'error'],
            'mas-a-id-que-no-existe' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template></div><a href="#" data-pcs-more="zz-otra">Más</a>', 'error'],
            'recurso-sin-paginador' => ['<div id="zz-l" data-pcs-list="zz-flat"><template><b>{{title}}</b></template></div><a href="#" data-pcs-more="zz-l">Más</a>', 'aviso'],
            'tabla' => ['<table><tbody id="zz-l" data-pcs-list="zz-paged" data-pcs-count="2"><template><tr><td><a href="{{url}}">{{title}}</a></td></tr></template></tbody></table>', 'bien', 'zz-paged'],
            'molde-anidado' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b><template><a onclick="{{title}}">x</a></template></template></div>', 'error'],
            'vacio-con-noscript' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template><template data-pcs-empty><noscript><p>ZZ sin JavaScript</p></noscript></template></div>', 'bien'],
            'anidada' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b><div data-pcs-list="zz-paged"><template><i>{{title}}</i></template></div></template></div>', 'error'],
            //El indicador de espera (data-pcs-loading): fuera de la lista, con la imagen de marca, y también dentro de ella.
            'con-espera' => ['<div id="zz-l" data-pcs-list="zz-paged" data-pcs-count="3"><p class="zz-dentro" data-pcs-loading="zz-l" hidden>ZZ cargando</p>'
                . '<template><a class="zz-card" href="{{url}}">{{title}}</a></template></div><a href="#" data-pcs-more="zz-l">Más</a>'
                . '<div class="zz-fuera" data-pcs-loading="zz-l" hidden><pcs-image brand="loader-animation" alt="ZZ"></pcs-image></div>', 'bien', 'zz-paged'],
            'espera-a-id-que-no-existe' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template></div><div data-pcs-loading="zz-otra" hidden>ZZ</div>', 'error'],
            'espera-sin-paginador' => ['<div id="zz-l" data-pcs-list="zz-flat"><template><b>{{title}}</b></template></div><div data-pcs-loading="zz-l" hidden>ZZ</div>', 'aviso'],
        ];

        echoTerminal('[1/5] El mismo veredicto en la importación y en CHECK.html');
        $check($checkJs !== '' && trim((string) shell_exec('node --version 2>/dev/null')) !== '', 'a0 hay check.js y node para ejecutarlo');
        $folders = [];
        foreach ($cases as $name => $case) {
            [$body, $expected] = $case;
            $folders[$name] = $makePackage($name, $body, $case[2] ?? '');
            $php = $phpProblems($folders[$name]);
            $js = $jsProblems($folders[$name], $checkJs);
            $check($js !== null && $verdict($php) === $expected && $verdict($js) === $expected, "a-{$name}: «{$expected}» en las dos", (string) json_encode(['php' => $of($php, 'error') ?: $of($php, 'aviso'), 'js' => $of($js, 'error') ?: $of($js, 'aviso')], JSON_UNESCAPED_UNICODE));
        }
        $folder = fn (string $name): string => (string) ($folders[$name] ?? '');
        $placeholders = array_filter($jsProblems($folder('buena'), $checkJs) ?? [], fn (array $p): bool => str_contains($p['message'], 'fuera de una lista'));
        $check($placeholders === [], 'a6 un {{campo}} en el molde de una lista por atributo no da el aviso «fuera de una lista»');
        echoTerminal(' ');

        echoTerminal('[2/5] La primera página la pinta el servidor, con el contenedor y el molde');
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

        //Dentro de la lista, el indicador no lleva data-pcs-item y clear() no lo quita. Sin sitio activo la URL del guion sale
        //vacía: se mide usesListControls.
        $waitSite = 'zz-lists-espera';
        $waitImport = (new SiteImporter($folder('con-espera'), $waitSite, "{$root}/view", "{$root}/statics", "{$root}/backups"))->import();
        $waitHtml = $waitImport['ok'] ? (new SiteRenderer($waitSite, "{$root}/view/{$waitSite}", "{$root}/cache"))->renderPage('index') : '';
        $outside = preg_match('/<div class="zz-fuera" data-pcs-loading="zz-l" hidden(="")?>(.*?)<\/div>/s', $waitHtml, $outsideMatch) === 1 ? $outsideMatch[2] : '';
        $onlyIndicator = (new Compiler($waitSite, ['index'], [], []))->compile($page('<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template></div><div data-pcs-loading="zz-l" hidden>ZZ</div>'), Compiler::KIND_PAGE, 'index');
        $check($waitImport['ok'] && preg_match('/<p class="zz-dentro" data-pcs-loading="zz-l" hidden(="")?>ZZ cargando<\/p>(<a class="zz-card" [^>]*data-pcs-item="">ZZ fila \d+<\/a>){3}<template /', $waitHtml) === 1 && !str_contains($outside, 'pcs-image') && str_contains($outside, '<img ') && $onlyIndicator['problems'] === [] && $onlyIndicator['usesListControls'] === true, 'b8 data-pcs-loading: el de dentro se queda antes de las filas y sin data-pcs-item, el de fuera resuelve <pcs-image>, y un indicador solo marca usesListControls', $waitImport['ok'] ? substr($waitHtml, (int) strpos($waitHtml, 'zz-dentro') - 60, 900) : (string) json_encode($waitImport['problems'], JSON_UNESCAPED_UNICODE));
        echoTerminal(' ');

        echoTerminal('[3/5] La ruta de datos');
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
            foreach (['emptyRequested', 'exampleItems', 'valueOf', 'normalized', 'searchField', 'recordPageOf', 'withRecordUrls', 'listRows'] as $name) {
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

        //H771: con un total múltiplo exacto de la página, «Cargar más» no puede salir si el siguiente clic no trae nada.
        echoTerminal('[4/5] La última página cuando el total es múltiplo de la página');
        $sized = function (int $total) use ($all, $fields): string {
            $name = "zz-total-{$total}";
            $rows = array_slice($all, 0, $total);
            if (ResourceRegistry::get($name) === null) {
                ResourceRegistry::register(new ResourceContract($name, $fields, fn (int $count): array => array_slice($rows, 0, $count), [], fn (int $offset, int $limit): array => array_slice($rows, $offset, $limit)));
            }
            return $name;
        };
        //La primera página del servidor: las filas pintadas y el estado que el compilador deja en el molde.
        $first = function (int $total, string $here, bool $exclude) use ($sized, $site): array {
            $attributes = ['data-pcs-count' => '3'] + ($exclude ? ['data-pcs-exclude-current' => ''] : []);
            $key = "zz-h771-{$total}-" . md5($here . (int) $exclude);
            $html = MarkRegistry::renderAttributeList($sized($total), $attributes, '<b>{{title}}</b>', '<i>ZZ vacía</i>', $key, new MarkContext($site, 'zz', null, "https://zz.invalid{$here}"));
            //RETORNO-IGNORADO: lo que cuenta son las filas en $shown, que comprueban e1-e6.
            preg_match_all('/<b>ZZ fila (\d+)<\/b>/', $html, $shown);
            $state = MarkRegistry::listState($key);
            return ['shown' => array_map('intval', $shown[1]), 'next' => $state['next'], 'final' => $state['final']];
        };
        $titles = fn (array $data): array => array_map(fn (string $t): int => (int) substr($t, 8), array_column($data['body']['items'], 'title'));
        $e1 = $first(3, '/zz/otra', false);
        $check($e1 === ['shown' => [0, 1, 2], 'next' => 3, 'final' => true], 'e1 total = página (3 de 3): la primera página ya es la última', (string) json_encode($e1));
        $e2 = $first(4, '/zz/otra', false);
        $e2b = SiteLists::data($sized(4), ['offset' => (string) $e2['next'], 'limit' => '3'], $context);
        $check($e2 === ['shown' => [0, 1, 2], 'next' => 3, 'final' => false] && $titles($e2b) === [3] && $e2b['body']['isFinal'] === true, 'e2 total = página + 1: la primera no es la última (sigue en 3, no en 4) y la segunda trae 1 y lo es', (string) json_encode([$e2, $e2b['body']]));
        $e3 = $first(4, '/zz/fila-1', true);
        $check($e3 === ['shown' => [0, 2, 3], 'next' => 4, 'final' => true], 'e3 excluyendo la ficha actual (1), 4 filas dan 3 y la página es la última', (string) json_encode($e3));
        $e4 = $first(4, '/zz/fila-3', true);
        $check($e4 === ['shown' => [0, 1, 2], 'next' => 3, 'final' => true], 'e4 si la fila de más es la ficha excluida, no hay siguiente', (string) json_encode($e4));
        $e5 = $first(5, '/zz/fila-1', true);
        $e5b = SiteLists::data($sized(5), ['offset' => (string) $e5['next'], 'limit' => '3', 'exclude' => '/zz/fila-1'], $context);
        $check($e5 === ['shown' => [0, 2, 3], 'next' => 4, 'final' => false] && $titles($e5b) === [4] && $e5b['body']['isFinal'] === true, 'e5 excluyendo la ficha, total = página + 2: la primera no es la última y la segunda trae 1 y lo es', (string) json_encode([$e5, $e5b['body']]));
        $e6 = $first(4, '/zz/otra', true);
        $check($e6 === ['shown' => [0, 1, 2], 'next' => 3, 'final' => false], 'e6 con exclusión pero sin la ficha en la lista, la fila de más sigue contando', (string) json_encode($e6));
        $f1 = SiteLists::data($sized(3), ['offset' => '0', 'limit' => '3'], $context);
        $check($titles($f1) === [0, 1, 2] && $f1['body']['isFinal'] === true, 'f1 la ruta de datos: 3 de 3 es la última', (string) json_encode($f1['body']));
        $f2 = SiteLists::data($sized(6), ['offset' => '3', 'limit' => '3'], $context);
        $check($titles($f2) === [3, 4, 5] && $f2['body']['isFinal'] === true, 'f2 la ruta de datos: la segunda página de 6 con páginas de 3 es la última', (string) json_encode($f2['body']));
        $f3 = SiteLists::data($sized(4), ['offset' => '0', 'limit' => '3', 'exclude' => '/zz/fila-3'], $context);
        $check($titles($f3) === [0, 1, 2] && $f3['body']['isFinal'] === true, 'f3 la ruta de datos: si la fila de más es la excluida, es la última', (string) json_encode($f3['body']));
        $f4 = SiteLists::data($sized(5), ['offset' => '0', 'limit' => '3', 'exclude' => '/zz/fila-1'], $context);
        $check($titles($f4) === [0, 2, 3] && $f4['body']['isFinal'] === false, 'f4 la ruta de datos: excluyendo una, 5 filas no caben en 3 y no es la última', (string) json_encode($f4['body']));
        echoTerminal(' ');

        //H774: con exclude dentro de una página, el siguiente desplazamiento cuenta la fila descartada (next).
        echoTerminal('[4b/5] El desplazamiento que sigue (next) con la ficha excluida dentro de la página');
        $g1 = SiteLists::data($sized(30), ['offset' => '9', 'limit' => '9', 'exclude' => '/zz/fila-12'], $context);
        $check($titles($g1) === [9, 10, 11, 13, 14, 15, 16, 17, 18] && ($g1['body']['next'] ?? null) === 19 && $g1['body']['isFinal'] === false, 'g1 offset 9, límite 9, la ficha excluida en la 12: nueve filas hasta la 18 y next 19 (no 18)', (string) json_encode($g1['body']));
        //Encadenando con next hasta la última: cada fila una vez y ninguna falta (salvo la excluida).
        $chain = function (bool $useNext) use ($sized, $context, $titles): array {
            $seen = [];
            $offset = 0;
            for ($round = 0; $round < 20; $round++) {
                $data = SiteLists::data($sized(30), ['offset' => (string) $offset, 'limit' => '9', 'exclude' => '/zz/fila-12'], $context);
                $seen = array_merge($seen, $titles($data));
                if ($data['body']['isFinal'] || $data['body']['items'] === []) {
                    break;
                }
                $offset = $useNext ? (int) ($data['body']['next'] ?? -1) : $offset + count($data['body']['items']);
            }
            return $seen;
        };
        $expectedChain = array_values(array_diff(range(0, 29), [12]));
        $withNext = $chain(true);
        $withoutNext = $chain(false);
        $check($withNext === $expectedChain && $withoutNext !== $expectedChain, 'g2 de 30 filas, páginas de 9 excluyendo la 12: con next salen las 29 una vez y en orden; sumando lo recibido (lo de antes), alguna se repite', (string) json_encode(['next' => $withNext, 'suma' => $withoutNext]));
        $g3 = SiteLists::data('zz-paged', ['offset' => '4', 'limit' => '3'], $context);
        $g3b = SiteLists::data('zz-paged', ['offset' => '117', 'limit' => '9'], $context);
        $check(($g3['body']['next'] ?? null) === 4 + count($g3['body']['items']) && ($g3b['body']['next'] ?? null) === 117 + count($g3b['body']['items']) && $g3b['body']['next'] === 120, 'g3 sin exclude, next = offset + las filas devueltas (7; y 120 en la última)', (string) json_encode([$g3['body']['next'] ?? null, $g3b['body']['next'] ?? null]));
        $g4 = SiteLists::data($sized(4), ['offset' => '0', 'limit' => '3', 'exclude' => '/zz/fila-3'], $context);
        $check(($g4['body']['next'] ?? null) === 3 && $g4['body']['isFinal'] === true, 'g4 la fila de más que se pide para saber si hay siguiente no se consume, aunque sea la excluida: next 3', (string) json_encode($g4['body']));
        //El load() de pcs-lists.js con node, sin DOM: lo que importa es el desplazamiento que deja.
        $listsJs = (string) @file_get_contents(basepath('app/classes/PiecesPHP/PublicSite/kit/pcs/pcs-lists.js'));
        $jsOffset = function (string $source, int $offset, array $page): ?int {
            if (preg_match('/\tList\.prototype\.load = function \(reset\) \{.*?\n\t\}\n/s', $source, $match) !== 1) {
                return null;
            }
            $script = 'const a=JSON.parse(process.argv[1]);function List(){}'
                . 'new Function("List","document","fillNode","CustomEvent",a.load)(List,{importNode:()=>({})},()=>{},function(){});'
                . 'const l=Object.assign(new List(),{template:{content:{}},final:false,offset:a.offset,count:9,request:0,skip:0,container:{dispatchEvent(){}},'
                . 'insert:()=>[],clear(){},update(){},waiting(){},fetch:()=>Promise.resolve(a.page)});'
                . 'l.load(false).then(()=>process.stdout.write(JSON.stringify(l.offset)))';
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['load' => $match[0], 'offset' => $offset, 'page' => $page], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
            return is_int($decoded) ? $decoded : null;
        };
        $legacy = $g1['body'];
        unset($legacy['next']);
        $check($jsOffset($listsJs, 9, $g1['body']) === 19, 'g5 pcs-lists.js usa next cuando llega: tras la página de g1 sigue en 19', (string) json_encode($jsOffset($listsJs, 9, $g1['body'])));
        $check($jsOffset($listsJs, 9, $legacy) === 18, 'g6 sin next (un servidor anterior), pcs-lists.js sigue sumando lo recibido: 18', (string) json_encode($jsOffset($listsJs, 9, $legacy)));
        echoTerminal(' ');

        echoTerminal('[4c/5] La espera: aria-busy, pcs:loading, pcs:loaded y el indicador');
        //waiting(), load() y fetch() de pcs-lists.js con node y un contenedor de mentira que anota lo que le hacen.
        $method = fn (string $name): string => preg_match('/\tList\.prototype\.' . $name . ' = function \([a-z, ]*\) \{.*?\n\t\}\n/s', $listsJs, $found) === 1 ? $found[0] : '';
        $waitScript = <<<'JS'
            const a = JSON.parse(process.argv[1]);
            function List() {}
            function CustomEvent(type, init) { this.type = type; this.detail = init.detail }
            let pending = [];
            const fetchStub = (url) => a.fetchMode === 'reject' ? Promise.reject(new Error('zz')) : Promise.resolve({ ok: a.fetchMode === 'ok', json: () => Promise.resolve({ items: [{}], isFinal: true }) });
            new Function('List', 'document', 'fillNode', 'CustomEvent', 'window', 'fetch', 'location', 'URL', a.source)(List, { importNode: () => ({}), baseURI: 'https://zz.invalid/' }, () => {}, CustomEvent, {}, fetchStub, { pathname: '/zz' }, URL);
            const make = (pages) => {
                const log = [];
                const indicator = { hidden: true };
                const l = Object.assign(new List(), {
                    template: { content: {}, getAttribute: () => '/zz/datos' }, empty: null, final: false, offset: 0, count: 3, request: 0, skip: 0, query: '', controls: [], indicators: [indicator],
                    container: {
                        setAttribute: (n, v) => log.push('set ' + n + '=' + v), removeAttribute: (n) => log.push('remove ' + n), hasAttribute: () => false,
                        dispatchEvent: (e) => log.push(e.type + ' ' + JSON.stringify(Object.assign({}, e.detail, e.detail.nodes ? { nodes: e.detail.nodes.length } : {})) + ' hidden=' + indicator.hidden),
                    },
                    insert: () => [{}], clear() {}, update() {},
                    fetch: () => new Promise((resolve) => pending.push(() => resolve(pages.shift()))),
                });
                return { l, log };
            };
            const flush = () => new Promise((r) => setTimeout(r, 0));
            (async () => {
                const out = {};
                for (const [name, page] of Object.entries({ rows: { items: [{}, {}], isFinal: false }, none: { items: [], isFinal: true }, failed: { items: [], isFinal: true, error: true } })) {
                    const { l, log } = make([page]);
                    const done = l.load(name === 'none');
                    log.push('busy-during hidden=' + l.indicators[0].hidden);
                    pending.shift()();
                    await done;
                    out[name] = log;
                }
                //Dos búsquedas seguidas: la primera vuelve después de que la segunda empezó; solo la segunda cierra la espera.
                const { l, log } = make([{ items: [{}], isFinal: true }, { items: [{}], isFinal: true }]);
                const first = l.load(true);
                const second = l.load(true);
                pending.shift()();
                await first;
                await flush();
                log.push('tras-la-sustituida');
                pending.shift()();
                await second;
                out.superseded = log;
                const real = Object.assign(new List(), { template: { getAttribute: () => '/zz/datos' }, container: { hasAttribute: () => false }, query: '', resource: 'zz' });
                out.fetch = {};
                for (const mode of ['ok', 'notok', 'reject']) {
                    a.fetchMode = mode;
                    out.fetch[mode] = await real.fetch(0, 3);
                }
                process.stdout.write(JSON.stringify(out));
            })();
            JS;
        $waitSource = $method('waiting') . $method('load') . $method('fetch');
        $waited = $waitSource !== '' ? json_decode((string) shell_exec('node -e ' . escapeshellarg($waitScript) . ' ' . escapeshellarg((string) json_encode(['source' => $waitSource, 'fetchMode' => 'ok'], JSON_UNESCAPED_UNICODE)) . ' 2>&1'), true) : null;
        $waited = is_array($waited) ? $waited : [];
        $check(($waited['rows'] ?? null) === ['set aria-busy=true', 'pcs:loading {"reset":false} hidden=false', 'busy-during hidden=false', 'pcs:items {"nodes":2} hidden=false', 'remove aria-busy', 'pcs:loaded {"nodes":2,"count":2,"final":false,"error":false} hidden=true'], 'h1 con filas: aria-busy y el indicador mientras espera; pcs:items antes de pcs:loaded, que dice cuántas y que no es la última', (string) json_encode($waited['rows'] ?? $waited));
        $check(($waited['none'] ?? null) === ['set aria-busy=true', 'pcs:loading {"reset":true} hidden=false', 'busy-during hidden=false', 'remove aria-busy', 'pcs:loaded {"nodes":0,"count":0,"final":true,"error":false} hidden=true'], 'h2 una búsqueda sin resultados: pcs:loaded sale igual (0 filas, final), sin pcs:items', (string) json_encode($waited['none'] ?? null));
        $check(($waited['failed'] ?? null) === ['set aria-busy=true', 'pcs:loading {"reset":false} hidden=false', 'busy-during hidden=false', 'remove aria-busy', 'pcs:loaded {"nodes":0,"count":0,"final":true,"error":true} hidden=true'], 'h3 con error: la espera se cierra y pcs:loaded lo dice (error: true)', (string) json_encode($waited['failed'] ?? null));
        $check(($waited['superseded'] ?? null) === ['set aria-busy=true', 'pcs:loading {"reset":true} hidden=false', 'set aria-busy=true', 'pcs:loading {"reset":true} hidden=false', 'tras-la-sustituida', 'pcs:items {"nodes":1} hidden=false', 'remove aria-busy', 'pcs:loaded {"nodes":1,"count":1,"final":true,"error":false} hidden=true'], 'h4 una búsqueda sustituida no quita aria-busy ni emite pcs:loaded: lo hace solo la vigente', (string) json_encode($waited['superseded'] ?? null));
        $check(($waited['fetch'] ?? null) === ['ok' => ['items' => [[]], 'isFinal' => true], 'notok' => ['items' => [], 'isFinal' => true, 'error' => true], 'reject' => ['items' => [], 'isFinal' => true, 'error' => true]], 'h5 fetch() marca error con una respuesta no OK y con un fallo de red; con una buena, lo del servidor tal cual', (string) json_encode($waited['fetch'] ?? null));
        echoTerminal(' ');

        echoTerminal('[5/5] Canarios');
        $withoutControls = str_replace('checkListControls(path, controls, listIds)', '', $checkJs);
        $check($withoutControls !== $checkJs && $verdict($jsProblems($folder('mas-a-id-que-no-existe'), $withoutControls)) === 'bien', 'd1 CANARIO: check.js sin checkListControls() no ve el «Cargar más» a un id que no existe, y a-mas-a-id-que-no-existe caería');
        $withoutTemplate = str_replace("if (templates.length === 0) {", 'if (false) {', $checkJs);
        $check($withoutTemplate !== $checkJs && $verdict($jsProblems($folder('sin-molde'), $withoutTemplate)) !== 'error', 'd2 CANARIO: check.js sin la comprobación del molde no ve la lista sin <template>, y a-sin-molde caería');
        $withoutNested = str_replace('} else if (inTemplate && isList) {', '} else if (false) {', $checkJs);
        $allFields = str_replace("return !wanted || field === null || normalized(valueOf(item, source.fields, field)).indexOf(wanted) !== -1", "return !wanted || Object.keys(source.fields).some(function (f) { return normalized(valueOf(item, source.fields, f)).indexOf(wanted) !== -1 })", $pcsJs);
        $check($allFields !== $pcsJs && ($previewSearch($allFields, $searchData, [['zz-con-titulo', 'trimestre']]) ?? [[]])[0] !== [], 'd4 CANARIO: una vista previa que busque en todos los campos encuentra «trimestre» en el resumen, y b6 caería');
        $check($withoutNested !== $checkJs && array_filter($jsProblems($folder('anidada'), $withoutNested) ?? [], fn (array $p): bool => str_contains($p['message'], 'dentro del molde')) === [], 'd3 CANARIO: check.js sin la comprobación de la lista anidada no la ve, y a-anidada perdería su error en CHECK.html');
        $withoutLoading = str_replace(';[lists.more, lists.search, lists.loading].forEach(', ';[lists.more, lists.search].forEach(', $checkJs);
        $check($withoutLoading !== $checkJs && $verdict($jsProblems($folder('espera-a-id-que-no-existe'), $withoutLoading)) === 'bien', 'd5 CANARIO: check.js sin data-pcs-loading en checkListControls() no ve el indicador a un id que no existe, y a-espera-a-id-que-no-existe caería');
        //Sin waiting(false) tras la respuesta, aria-busy se queda puesto: h1 lo ve.
        $loadWithoutWait = str_replace("\t\t\t\tself.waiting(false)\n", '', $method('load'));
        $broken = $loadWithoutWait !== $method('load') ? json_decode((string) shell_exec('node -e ' . escapeshellarg($waitScript) . ' ' . escapeshellarg((string) json_encode(['source' => $method('waiting') . $loadWithoutWait . $method('fetch'), 'fetchMode' => 'ok'], JSON_UNESCAPED_UNICODE)) . ' 2>&1'), true) : null;
        $check(is_array($broken) && !in_array('remove aria-busy', $broken['rows'] ?? ['remove aria-busy'], true), 'd6 CANARIO: un load() sin waiting(false) deja aria-busy puesto, y h1 caería', (string) json_encode($broken['rows'] ?? $broken));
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
