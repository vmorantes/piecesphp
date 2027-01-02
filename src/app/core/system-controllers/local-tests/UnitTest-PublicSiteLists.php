<?php

//Las listas por atributo (ADR 0099, P486, P487): el mismo veredicto en la importación y en CHECK.html, el pintado del
//servidor y la ruta de datos.
//@areas nucleo

use PiecesPHP\PublicSite\CompiledView;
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
            //El aviso de fallo (data-pcs-error): las mismas comprobaciones que el indicador de espera.
            'con-fallo' => ['<div id="zz-l" data-pcs-list="zz-paged" data-pcs-count="3"><p class="zz-dentro" data-pcs-error="zz-l" hidden>ZZ falló</p>'
                . '<template><a class="zz-card" href="{{url}}">{{title}}</a></template></div><a href="#" data-pcs-more="zz-l">Más</a><p data-pcs-error="zz-l" role="alert" hidden>ZZ falló</p>', 'bien', 'zz-paged'],
            'fallo-a-id-que-no-existe' => ['<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template></div><div data-pcs-error="zz-otra" hidden>ZZ</div>', 'error'],
            'fallo-sin-paginador' => ['<div id="zz-l" data-pcs-list="zz-flat"><template><b>{{title}}</b></template></div><div data-pcs-error="zz-l" hidden>ZZ</div>', 'aviso'],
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
        $check(str_contains($html, 'class="zz-grid" id="zz-l" data-pcs-list="zz-paged"') && str_contains($html, '<h2>ZZ cabecera</h2>') && preg_match('/ZZ fila 3<\/a><template data-pcs-next="4" data-pcs-final="0" data-pcs-source="[^"]*" data-pcs-texts="[^"]*"><a class="zz-card" href="\{\{@url\}\}" data-pcs-item="">\{\{title\}\}<\/a><\/template>/', $html) === 1, 'b2 el contenedor se queda con lo suyo; las filas, justo antes del molde, que dice dónde sigue (4) y que no es la última', substr($html, (int) strpos($html, 'zz-grid'), 600));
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
        //El aviso de fallo se queda en la página servida, con hidden y sin data-pcs-item; y basta él para cargar el guion.
        $failSite = 'zz-lists-fallo';
        $failImport = (new SiteImporter($folder('con-fallo'), $failSite, "{$root}/view", "{$root}/statics", "{$root}/backups"))->import();
        $failHtml = $failImport['ok'] ? (new SiteRenderer($failSite, "{$root}/view/{$failSite}", "{$root}/cache"))->renderPage('index') : '';
        $onlyFailure = (new Compiler($failSite, ['index'], [], []))->compile($page('<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template></div><div data-pcs-error="zz-l" hidden>ZZ</div>'), Compiler::KIND_PAGE, 'index');
        $check($failImport['ok'] && preg_match('/<p class="zz-dentro" data-pcs-error="zz-l" hidden(="")?>ZZ falló<\/p>(<a class="zz-card" [^>]*data-pcs-item="">ZZ fila \d+<\/a>){3}<template /', $failHtml) === 1 && preg_match('/<p data-pcs-error="zz-l" role="alert" hidden(="")?>ZZ falló<\/p>/', $failHtml) === 1 && $onlyFailure['problems'] === [] && $onlyFailure['usesListControls'] === true, 'b9 data-pcs-error: llega a la página con su hidden, el de dentro sin data-pcs-item, y él solo marca usesListControls', $failImport['ok'] ? substr($failHtml, (int) strpos($failHtml, 'zz-dentro') - 60, 900) : (string) json_encode($failImport['problems'], JSON_UNESCAPED_UNICODE));
        //El mismo texto para los dos atributos en cada puerta: solo cambia el nombre.
        $messages = fn (?array $problems, string $attribute): array => array_map(fn (array $p): string => str_ireplace($attribute, '@', $p['message']), array_merge($of($problems, 'error'), $of($problems, 'aviso')));
        $sameTexts = [];
        foreach (['a-id-que-no-existe', 'sin-paginador'] as $kind) {
            foreach (['PHP' => $phpProblems, 'CHECK' => fn (string $path): ?array => $jsProblems($path, $checkJs)] as $door => $run) {
                $wait = $messages($run($folder("espera-{$kind}")), 'data-pcs-loading');
                $sameTexts["{$door} {$kind}"] = $wait !== [] && $wait === $messages($run($folder("fallo-{$kind}")), 'data-pcs-error');
            }
        }
        $check(!in_array(false, $sameTexts, true), 'b12 data-pcs-error da los mismos textos que data-pcs-loading en la importación y en CHECK.html', (string) json_encode($sameTexts));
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
        $previewFunctions = function (string $source): string {
            $functions = '';
            foreach (['emptyRequested', 'exampleItems', 'valueOf', 'normalized', 'searchField', 'recordPageOf', 'withRecordUrls', 'needsText', 'searchWords', 'searchTest', 'activeFilters', 'listRows'] as $name) {
                $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
            }
            return $functions;
        };
        $previewSearch = function (string $source, array $data, array $cases) use ($previewFunctions): ?array {
            $functions = $previewFunctions($source);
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
        $expected = [['Informe anual'], [], ['Resolución 12'], ['', '']];
        $check($found === $expected, 'b6 la vista previa busca por título, sin mayúsculas ni tildes, como el servidor (no en el resumen); sin title, en el primer campo de texto; sin ninguno, no filtra', (string) json_encode($found, JSON_UNESCAPED_UNICODE));
        //La paginación entera de la vista previa, de 2 en 2, con ficha: con texto, cada fila propia una vez y con su índice en
        //data/; sin texto, los ejemplos repetidos hasta PREVIEW_LIST_ROWS (4 aquí).
        $previewPages = function (string $source, string $query) use ($previewFunctions): ?array {
            $items = [['title' => 'Taller de huerta'], ['title' => 'Informe'], ['title' => 'Taller de lectura'], ['title' => 'Talleres de enero']];
            $data = ['zz-r' => ['fields' => ['title' => ['type' => 'text', 'example' => 'x']], 'items' => $query === '' ? array_slice($items, 0, 3) : $items]];
            $script = 'const a=JSON.parse(process.argv[1]);'
                . 'const f=new Function("window","PREVIEW_LIST_ROWS",a.functions+";return listRows")({PCS_DATA:a.data,PCS_RECORDS:{"zz-r":"zz-ficha"},location:{search:""}},a.query?20:4);'
                . 'const pages=[];let offset=0,page;do{page=f("zz-r",offset,2,a.query);pages.push([page.items.map(i=>i.url),page.isFinal]);offset+=page.items.length}while(!page.isFinal&&pages.length<20);'
                . 'process.stdout.write(JSON.stringify(pages))';
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $previewFunctions($source), 'data' => $data, 'query' => $query], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
            return is_array($decoded) ? $decoded : null;
        };
        $recordUrl = fn (int $index): string => "zz-ficha.html?pcs-item={$index}";
        $searchedPages = $previewPages($pcsJs, 'taller');
        $check($searchedPages === [[[$recordUrl(0), $recordUrl(2)], false], [[$recordUrl(3)], true]], 'b10 la búsqueda de la vista previa no repite filas: tres coincidencias, de 2 en 2, son dos páginas, la segunda es la última y cada una lleva a su ficha', (string) json_encode($searchedPages));
        $unsearchedPages = $previewPages($pcsJs, '');
        $check($unsearchedPages === [[[$recordUrl(0), $recordUrl(1)], false], [[$recordUrl(2), $recordUrl(0)], true]], 'b11 sin texto buscado, los ejemplos se repiten para que «Cargar más» tenga qué añadir', (string) json_encode($unsearchedPages));
        //data-pcs-exclude-current en la vista previa: listRows() con la ficha abierta (?pcs-item), encadenando con next. $meta,
        //el recurso de <meta name="pcs-record">; '' en una página que no es ficha.
        $previewExcluded = function (string $source, int $examples, string $search, string $meta, int $limit, string $query = '') use ($previewFunctions): ?array {
            $functions = $previewFunctions($source);
            foreach (['namedMeta', 'openRecord', 'recordIndex'] as $name) {
                $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
            }
            $data = ['zz-r' => ['fields' => ['title' => ['type' => 'text', 'example' => 'x']], 'items' => array_map(fn (int $i): array => ['title' => "Fila {$i}"], range(0, $examples - 1))]];
            $script = 'const a=JSON.parse(process.argv[1]);const document={querySelectorAll:()=>a.meta===""?[]:[{getAttribute:n=>n==="name"?"PCS-Record\u00a0":a.meta}]};'
                . 'const f=new Function("window","document","PREVIEW_LIST_ROWS",a.functions+";return listRows")({PCS_DATA:a.data,PCS_RECORDS:{"zz-r":"zz-ficha"},location:{search:a.search}},document,20);'
                . 'const pages=[];let offset=0,page;do{page=f("zz-r",offset,a.limit,a.query,true);pages.push([page.items.map(i=>Number(i.url.split("=")[1])),page.isFinal]);offset=page.next}while(!page.isFinal&&pages.length<40);'
                . 'process.stdout.write(JSON.stringify(pages))';
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions, 'data' => $data, 'search' => $search, 'meta' => $meta, 'limit' => $limit, 'query' => $query], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
            return is_array($decoded) ? $decoded : null;
        };
        $flat = fn (?array $pages): array => array_merge([], ...array_column($pages ?? [], 0));
        $openOne = $previewExcluded($pcsJs, 8, '?pcs-item=1', 'zz-r', 3);
        $openNone = $previewExcluded($pcsJs, 8, '', 'zz-r', 3);
        $check($openOne !== null && $openOne[0] === [[0, 2, 3], false] && $openOne[1][0] === [4, 5, 6] && !in_array(1, $flat($openOne), true) && count($flat($openOne)) === 20 && $openNone !== null && $openNone[0] === [[1, 2, 3], false] && !in_array(0, $flat($openNone), true) && count($flat($openNone)) === 20, 'b13 en la vista previa de la ficha, data-pcs-exclude-current deja fuera la abierta (la 0 sin ?pcs-item) en las primeras filas y al pedir más, también al repetir los ejemplos, sin perder filas (3 y 20)', (string) json_encode([$openOne, $openNone]));
        $notRecord = $previewExcluded($pcsJs, 8, '?pcs-item=1', '', 3);
        $otherRecord = $previewExcluded($pcsJs, 8, '?pcs-item=1', 'zz-otro', 3);
        $check($notRecord !== null && $notRecord === $otherRecord && $notRecord[0] === [[0, 1, 2], false] && count($flat($notRecord)) === 20, 'b14 en una página que no es ficha, o en la ficha de otro recurso, no excluye nada', (string) json_encode([$notRecord, $otherRecord]));
        $check($previewExcluded($pcsJs, 1, '', 'zz-r', 3) === [[[], true]] && $previewExcluded($pcsJs, 8, '?pcs-item=2', 'zz-r', 3, 'fila') === [[[0, 1, 3], false], [[4, 5, 6], false], [[7], true]] && $previewExcluded($pcsJs, 2, '', 'zz-r', 12) === [[array_fill(0, 12, 1), false], [array_fill(0, 8, 1), true]], 'b15 con un solo ejemplo, el abierto, la lista queda vacía; buscando, las demás una vez cada una; con dos ejemplos, las 12 pedidas', (string) json_encode([$previewExcluded($pcsJs, 1, '', 'zz-r', 3), $previewExcluded($pcsJs, 8, '?pcs-item=2', 'zz-r', 3, 'fila'), $previewExcluded($pcsJs, 2, '', 'zz-r', 12)]));
        //Quién lo pide: paintList() para las primeras filas (el salto cuenta sin la abierta) y fetch() de pcs-lists.js para las demás.
        $firstRows = function (string $source, bool $exclude) use ($previewFunctions): ?array {
            $functions = $previewFunctions($source);
            foreach (['namedMeta', 'openRecord', 'recordIndex', 'childTemplate', 'listNumber', 'paintList'] as $name) {
                $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
            }
            $script = 'const a=JSON.parse(process.argv[1]),state={},shown=[];const mold={localName:"template",content:{},hasAttribute:()=>false,setAttribute:(n,v)=>{state[n]=v}};'
                . 'const attrs=Object.assign({"data-pcs-list":"zz-r","data-pcs-count":"3","data-pcs-skip":"1"},a.exclude?{"data-pcs-exclude-current":""}:{});'
                . 'const box={children:[mold],getAttribute:n=>n in attrs?attrs[n]:null,hasAttribute:n=>n in attrs,insertBefore(){}};'
                . 'const items=[0,1,2,3,4,5,6,7].map(i=>({title:"Fila "+i}));'
                . 'new Function("window","document","PREVIEW_LIST_ROWS","paintedLists","rules","unsafePlaceholder","problemBox","listRow","renderSync",a.functions+";return paintList")'
                . '({PCS_DATA:{"zz-r":{fields:{title:{type:"text"}},items}},location:{search:"?pcs-item=0"}},{querySelectorAll:()=>[{getAttribute:n=>n==="name"?"pcs-record":"zz-r"}]},20,new WeakSet(),()=>null,()=>"",()=>{},(t,row)=>{shown.push(row.title);return {childNodes:[]}},()=>{})(box);'
                . 'process.stdout.write(JSON.stringify([shown,state]))';
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions, 'exclude' => $exclude], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
            return is_array($decoded) ? $decoded : null;
        };
        $paintedRows = [$firstRows($pcsJs, true), $firstRows($pcsJs, false)];
        $check($paintedRows === [[['Fila 2', 'Fila 3', 'Fila 4'], ['data-pcs-next' => '5', 'data-pcs-final' => '0']], [['Fila 1', 'Fila 2', 'Fila 3'], ['data-pcs-next' => '4', 'data-pcs-final' => '0']]], 'b17 las primeras filas de la vista previa: con la 0 abierta y data-pcs-skip="1", de la 2 a la 4 y sigue en 5, como el servidor; sin data-pcs-exclude-current, de la 1 a la 3', (string) json_encode($paintedRows));
        $moreScript = 'const a=JSON.parse(process.argv[1]);function List(){}let got=[];new Function("List","window",a.fetch)(List,{PCSPreview:{listRows:(...x)=>{got.push(x);return {}}}});'
            . 'for(const e of [true,false]){Object.assign(new List(),{resource:"zz-r",container:{hasAttribute:n=>e&&n==="data-pcs-exclude-current"}}).fetch(3,2,"zz")}process.stdout.write(JSON.stringify(got))';
        $moreFetch = preg_match('/\tList\.prototype\.fetch = function \([a-z, ]*\) \{.*?\n\t\}\n/s', (string) @file_get_contents(basepath('app/classes/PiecesPHP/PublicSite/kit/pcs/pcs-lists.js')), $match) === 1 ? $match[0] : '';
        $moreAsked = json_decode((string) shell_exec('node -e ' . escapeshellarg($moreScript) . ' ' . escapeshellarg((string) json_encode(['fetch' => $moreFetch], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
        $check($moreAsked === [['zz-r', 3, 2, 'zz', true, []], ['zz-r', 3, 2, 'zz', false, []]], 'b18 al pedir más, pcs-lists.js le dice a la vista previa si la lista lleva data-pcs-exclude-current', (string) json_encode($moreAsked));
        //El contrato con el servidor: con 8 filas, la misma primera página y el mismo desplazamiento siguiente.
        $serverFirst = SiteLists::data('zz-paged', ['offset' => '0', 'limit' => '3', 'exclude' => '/zz/fila-1'], $context);
        $check(array_map(fn (string $t): int => (int) substr($t, 8), array_column($serverFirst['body']['items'], 'title')) === ($openOne[0][0] ?? null) && ($serverFirst['body']['next'] ?? null) === 4, 'b16 excluyendo la 1, la vista previa y la ruta de datos dan las mismas tres filas', (string) json_encode($serverFirst['body']));
        $title = SiteLists::data('zz-paged', ['offset' => '0', 'limit' => '50', 'q' => 'fila 11'], $context);
        $check(count($title['body']['items']) === 11, 'b7 y el paginador del servidor, con la misma consulta, también busca en el título', (string) count($title['body']['items']));
        echoTerminal(' ');

        //H771: con un total múltiplo exacto de la página, «Cargar más» no puede salir si el siguiente clic no trae nada.
        echoTerminal('[4/5] La última página cuando el total es múltiplo de la página');
        $sized = function (int $total) use ($all, $fields): string {
            $name = "zz-total-{$total}";
            $rows = array_slice($all, 0, $total);
            if (ResourceRegistry::get($name) === null) {
                ResourceRegistry::register(new ResourceContract($name, $fields, fn (int $count): array => array_slice($rows, 0, $count), [], fn (int $offset, int $limit, string $query): array => array_slice($query === '' ? $rows : array_values(array_filter($rows, fn (array $r): bool => str_contains($r['title'], $query))), $offset, $limit)));
            }
            return $name;
        };
        //La primera página del servidor: las filas pintadas y el estado que el compilador deja en el molde.
        $first = function (int $total, string $here, bool $exclude) use ($sized, $site): array {
            $attributes = ['data-pcs-count' => '3'] + ($exclude ? ['data-pcs-exclude-current' => ''] : []);
            $key = "zz-h771-{$total}-" . md5($here . (int) $exclude);
            $html = MarkRegistry::renderAttributeList($sized($total), $attributes, '<b>{{title}}</b>', '<i>ZZ vacía</i>', '', $key, new MarkContext($site, 'zz', null, "https://zz.invalid{$here}"));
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
        //Las funciones sueltas que usa load().
        $loadHelpers = implode('', array_map(fn (string $name): string => preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $listsJs, $match) === 1 ? $match[0] : '', ['filled', 'keyOf']));
        $jsOffset = function (string $source, int $offset, array $page) use ($loadHelpers): ?int {
            if (preg_match('/\tList\.prototype\.load = function \(reset, query, filters, limit\) \{.*?\n\t\}\n/s', $source, $match) !== 1) {
                return null;
            }
            $script = 'const a=JSON.parse(process.argv[1]);function List(){}'
                . 'new Function("List","document","fillNode","CustomEvent","visit",a.load)(List,{importNode:()=>({})},()=>{},function(){},{save(){}});'
                . 'const l=Object.assign(new List(),{template:{content:{}},final:false,offset:a.offset,count:9,request:0,skip:0,container:{dispatchEvent(){}},'
                . 'insert:()=>[],clear(){},update(){},waiting(){},failed(){},hideEmpty(){},announce(){},restore(){},controls:[],shown:0,fetch:()=>Promise.resolve(a.page)});'
                . 'l.load(false).then(()=>process.stdout.write(JSON.stringify(l.offset)))';
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['load' => $loadHelpers . $match[0], 'offset' => $offset, 'page' => $page], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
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
            new Function('List', 'document', 'fillNode', 'CustomEvent', 'window', 'fetch', 'location', 'URL', 'visit', a.source)(List, { importNode: () => ({}), baseURI: 'https://zz.invalid/' }, () => {}, CustomEvent, {}, fetchStub, { pathname: '/zz' }, URL, { save() {} });
            const make = (pages) => {
                const log = [];
                const indicator = { hidden: true };
                const l = Object.assign(new List(), {
                    template: { content: {}, getAttribute: () => '/zz/datos' }, empty: null, final: false, offset: 0, count: 3, request: 0, skip: 0, query: '', controls: [], indicators: [indicator], failures: [], blank: [], displays: null,
                    container: {
                        setAttribute: (n, v) => log.push('set ' + n + '=' + v), removeAttribute: (n) => log.push('remove ' + n), hasAttribute: () => false,
                        dispatchEvent: (e) => log.push(e.type + ' ' + JSON.stringify(Object.assign({}, e.detail, e.detail.nodes ? { nodes: e.detail.nodes.length } : {})) + ' hidden=' + indicator.hidden),
                    },
                    insert: () => [{}], clear() {}, update() {}, share() {}, announce() {}, restore() {}, shown: 0,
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
        $waitSource = $loadHelpers . $method('waiting') . $method('failed') . $method('hideEmpty') . $method('load') . $method('fetch');
        $waited = $waitSource !== '' ? json_decode((string) shell_exec('node -e ' . escapeshellarg($waitScript) . ' ' . escapeshellarg((string) json_encode(['source' => $waitSource, 'fetchMode' => 'ok'], JSON_UNESCAPED_UNICODE)) . ' 2>&1'), true) : null;
        $waited = is_array($waited) ? $waited : [];
        $check(($waited['rows'] ?? null) === ['set aria-busy=true', 'pcs:loading {"reset":false} hidden=false', 'busy-during hidden=false', 'pcs:items {"nodes":2} hidden=false', 'remove aria-busy', 'pcs:loaded {"nodes":2,"count":2,"final":false,"error":false} hidden=true'], 'h1 con filas: aria-busy y el indicador mientras espera; pcs:items antes de pcs:loaded, que dice cuántas y que no es la última', (string) json_encode($waited['rows'] ?? $waited));
        $check(($waited['none'] ?? null) === ['set aria-busy=true', 'pcs:loading {"reset":true} hidden=false', 'busy-during hidden=false', 'remove aria-busy', 'pcs:loaded {"nodes":0,"count":0,"final":true,"error":false} hidden=true'], 'h2 una búsqueda sin resultados: pcs:loaded sale igual (0 filas, final), sin pcs:items', (string) json_encode($waited['none'] ?? null));
        $check(($waited['failed'] ?? null) === ['set aria-busy=true', 'pcs:loading {"reset":false} hidden=false', 'busy-during hidden=false', 'remove aria-busy', 'pcs:loaded {"nodes":0,"count":0,"final":false,"error":true} hidden=true'], 'h3 con error: la espera se cierra y pcs:loaded lo dice (error: true), con el final de verdad: quedaban filas', (string) json_encode($waited['failed'] ?? null));
        $check(($waited['superseded'] ?? null) === ['set aria-busy=true', 'pcs:loading {"reset":true} hidden=false', 'set aria-busy=true', 'pcs:loading {"reset":true} hidden=false', 'tras-la-sustituida', 'pcs:items {"nodes":1} hidden=false', 'remove aria-busy', 'pcs:loaded {"nodes":1,"count":1,"final":true,"error":false} hidden=true'], 'h4 una búsqueda sustituida no quita aria-busy ni emite pcs:loaded: lo hace solo la vigente', (string) json_encode($waited['superseded'] ?? null));
        $check(($waited['fetch'] ?? null) === ['ok' => ['items' => [[]], 'isFinal' => true], 'notok' => ['items' => [], 'isFinal' => true, 'error' => true], 'reject' => ['items' => [], 'isFinal' => true, 'error' => true]], 'h5 fetch() marca error con una respuesta no OK y con un fallo de red; con una buena, lo del servidor tal cual', (string) json_encode($waited['fetch'] ?? null));
        echoTerminal(' ');

        echoTerminal('[4d/5] Si la petición falla: el guion entero sobre una página de mentira');
        //pcs-lists.js tal cual, con un DOM mínimo: una lista con dos filas, «Cargar más», búsqueda, indicador y aviso. Cada caso
        //dice qué responde la red y anota las filas, el botón, el aviso y lo pedido.
        $failScript = <<<'JS'
            const a = JSON.parse(process.argv[1]);
            //Un molde que lanza deja su error en la consola del navegador; aquí, sin esto, tumbaría node.
            process.on('unhandledRejection', () => {});
            const el = (attrs) => ({
                attrs: Object.assign({}, attrs), listeners: {}, style: {}, children: [], hidden: true, localName: 'div',
                getAttribute(n) { return n in this.attrs ? this.attrs[n] : null }, setAttribute(n, v) { this.attrs[n] = String(v) },
                removeAttribute(n) { delete this.attrs[n] }, hasAttribute(n) { return n in this.attrs },
                addEventListener(n, f) { this.listeners[n] = f }, remove() { this.parent.children = this.parent.children.filter((c) => c !== this) },
            });
            const page = () => {
                const rows = (list) => ({ nodeType: 11, children: list, attributes: [] });
                const mold = Object.assign(el({ 'data-pcs-next': '2', 'data-pcs-final': '0', 'data-pcs-source': '/zz/datos' }), { localName: 'template', content: 'fila' });
                const empty = Object.assign(el({ 'data-pcs-empty': '' }), { localName: 'template', content: 'vacio' });
                const list = el({ 'data-pcs-list': 'zz', 'data-pcs-count': '2' });
                const own = (text) => Object.assign(el({ 'data-pcs-item': '' }), { text, parent: list });
                list.children = [own('A0'), own('A1'), mold, empty];
                list.events = [];
                list.dispatchEvent = (e) => list.events.push(e);
                list.insertBefore = (fragment, before) => { fragment.children.forEach((c) => { c.parent = list }); list.children.splice(list.children.indexOf(before), 0, ...fragment.children) };
                const more = el({ 'data-pcs-more': 'l', 'data-pcs-hidden': '' }), loading = el({ 'data-pcs-loading': 'l' }), failure = el({ 'data-pcs-error': 'l' });
                const input = Object.assign(el({}), { value: '' });
                const form = Object.assign(el({ 'data-pcs-search': 'l' }), { querySelector: () => input });
                const document = {
                    readyState: 'complete', baseURI: 'https://zz.invalid/', getElementById: (id) => id === 'l' ? list : null,
                    querySelectorAll: (s) => s === '[data-pcs-more]' ? [more] : s === '[data-pcs-loading]' ? [loading] : s === '[data-pcs-error]' ? [failure] : s === 'form[data-pcs-search]' ? [form] : [],
                    importNode: (content) => { if (broken && content === 'fila') throw new Error('zz'); return rows([Object.assign(el({}), { text: content })]) },
                    createTreeWalker: (root) => ({ currentNode: root, nextNode() { return null } }),
                };
                const asked = [], waiting = [];
                let broken = false;
                const fetchStub = (url) => { const u = new URL(url); asked.push((u.searchParams.get('q') || '') + '@' + u.searchParams.get('offset')); return new Promise((resolve, reject) => waiting.push({ resolve, reject })) };
                class CustomEvent { constructor(type, init) { this.type = type; this.detail = init.detail } }
                const window = { addEventListener() {} };
                new Function('window', 'document', 'NodeFilter', 'CustomEvent', 'fetch', 'location', 'URL', a.source)(window, document, {}, CustomEvent, fetchStub, { pathname: '/zz' }, URL);
                const settle = () => new Promise((r) => setTimeout(r, 0));
                const reply = async (kind, index) => {
                    const w = waiting.splice(index || 0, 1)[0];
                    if (!w) return;
                    if (kind === 'red') w.reject(new Error('zz'));
                    else if (kind === '500') w.resolve({ ok: false, status: 500 });
                    else if (kind === '404') w.resolve({ ok: false, status: 404, json: () => Promise.resolve({ items: [], isFinal: true }) });
                    else if (kind === 'html') w.resolve({ ok: true, json: () => Promise.reject(new SyntaxError('zz')) });
                    else w.resolve({ ok: true, json: () => Promise.resolve(kind) });
                    await settle();
                };
                const texts = () => list.children.filter((c) => c.hasAttribute('data-pcs-item')).map((c) => c.text);
                return {
                    more: () => more.listeners.click({ preventDefault() {} }), type: (t) => { input.value = t }, submit: () => form.listeners.submit({ preventDefault() {} }), breakMold: (b) => { broken = b }, reply, asked,
                    state: () => { const last = list.events[list.events.length - 1]; return [texts().join(' '), more.style.display === 'none' ? 'sin botón' : more.hidden ? 'oculto' : 'con botón', failure.hidden ? 'sin aviso' : 'con aviso', list.hasAttribute('aria-busy') ? 'espera' : 'quieta', last ? last.type + (last.type === 'pcs:loaded' ? ' final=' + last.detail.final + ' error=' + last.detail.error : '') : ''].join(' | ') },
                };
            };
            (async () => {
                const out = {}, good = { items: [{}, {}], isFinal: false, next: 4 }, last = { items: [{}], isFinal: true, next: 5 };
                for (const kind of ['red', '500', 'html', {}, null]) {
                    const p = page(), log = [];
                    p.more(); log.push(p.state()); await p.reply(kind); log.push(p.state());
                    p.more(); log.push(p.state()); await p.reply(last); log.push(p.state());
                    out['more-' + (typeof kind === 'string' ? kind : JSON.stringify(kind))] = [log, p.asked];
                }
                for (const kind of ['red', { items: 'x' }]) {
                    const p = page(), log = [];
                    p.type('x'); p.submit(); await p.reply(kind); log.push(p.state());
                    p.submit(); log.push(p.state()); await p.reply({ items: [{}], isFinal: true, next: 1 }); log.push(p.state());
                    p.submit();
                    out['search-' + (typeof kind === 'string' ? kind : JSON.stringify(kind))] = [log, p.asked];
                }
                {
                    const p = page(), log = [];
                    p.type('x'); p.submit(); await p.reply('red'); p.more(); await p.reply(good); log.push(p.state());
                    p.submit(); await p.reply({ items: [], isFinal: true, next: 0 }); log.push(p.state());
                    out.moreAfterSearch = [log, p.asked];
                }
                {
                    const p = page(), log = [];
                    p.type('x'); p.submit(); p.more(); p.more(); log.push(p.state()); await p.reply({ items: [{}], isFinal: true, next: 1 }); log.push(p.state());
                    out.moreDuringSearch = [log, p.asked];
                }
                for (const order of [0, 1]) {
                    const p = page(), log = [];
                    p.type('x'); p.submit(); p.type('y'); p.submit();
                    await p.reply(order ? { items: [{}], isFinal: true, next: 1 } : 'red', order); log.push(p.state());
                    await p.reply(order ? 'red' : { items: [{}], isFinal: true, next: 1 }); log.push(p.state());
                    out['order-' + order] = [log, p.asked];
                }
                {
                    const p = page();
                    p.more(); p.more(); await p.reply(good); await p.reply(good);
                    out.doubleClick = [[p.state()], p.asked];
                }
                {
                    const p = page(), log = [];
                    p.more(); await p.reply(good); p.more(); await p.reply('red'); p.submit(); log.push(p.state());
                    out.submitAfterMore = [log, p.asked];
                }
                {
                    const p = page(), log = [];
                    p.breakMold(true); p.type('x'); p.submit(); await p.reply(good); log.push(p.state());
                    p.breakMold(false); p.submit(); await p.reply(last); log.push(p.state());
                    out.brokenMold = [log, p.asked];
                }
                {
                    const p = page(), log = [];
                    p.more(); await p.reply('404'); log.push(p.state()); p.more(); log.push(p.state());
                    out.missingMore = [log, p.asked];
                }
                {
                    const p = page(), log = [];
                    p.type('x'); p.submit(); await p.reply('404'); log.push(p.state()); p.submit(); p.more();
                    p.type('y'); p.submit(); log.push(p.state()); await p.reply('404'); log.push(p.state());
                    out.missingSearch = [log, p.asked];
                }
                {
                    const p = page(), log = [];
                    p.more(); await p.reply('404'); p.type('x'); p.submit(); await p.reply('red'); log.push(p.state());
                    p.submit(); await p.reply(good); log.push(p.state()); p.more(); await p.reply(last); log.push(p.state());
                    out.missingThenBack = [log, p.asked];
                }
                {
                    const p = page(), log = [];
                    p.type('x'); p.submit(); p.type('y'); p.submit(); await p.reply('404'); log.push(p.state()); await p.reply(good); log.push(p.state());
                    out.missingSuperseded = [log, p.asked];
                }
                process.stdout.write(JSON.stringify(out));
            })();
            JS;
        $runFailures = function (string $source) use ($failScript): array {
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($failScript) . ' ' . escapeshellarg((string) json_encode(['source' => $source], JSON_UNESCAPED_UNICODE)) . ' 2>&1'), true);
            return is_array($decoded) ? $decoded : [];
        };
        $failures = $runFailures($listsJs);
        $moreWant = [['A0 A1 | con botón | sin aviso | espera | pcs:loading', 'A0 A1 | con botón | con aviso | quieta | pcs:loaded final=false error=true', 'A0 A1 | con botón | sin aviso | espera | pcs:loading', 'A0 A1 fila | sin botón | sin aviso | quieta | pcs:loaded final=true error=false'], ['@2', '@2']];
        $searchWant = [['A0 A1 | con botón | con aviso | quieta | pcs:loaded final=false error=true', 'A0 A1 | con botón | sin aviso | espera | pcs:loading', 'fila | sin botón | sin aviso | quieta | pcs:loaded final=true error=false'], ['x@0', 'x@0']];
        foreach (['red' => 'la red', '500' => 'un 500', 'html' => 'algo que no es JSON', '{}' => 'un JSON sin items', 'null' => 'un null'] as $kind => $label) {
            $check(($failures["more-{$kind}"] ?? null) === $moreWant, "i1-{$kind} «Cargar más» falla ({$label}): las filas, el botón y el desplazamiento siguen, sale el aviso y se reintenta", (string) json_encode($failures["more-{$kind}"] ?? $failures, JSON_UNESCAPED_UNICODE));
        }
        foreach (['red' => 'la red', '{"items":"x"}' => 'unos items que no son una lista'] as $kind => $label) {
            $check(($failures["search-{$kind}"] ?? null) === $searchWant, "i2 la búsqueda falla ({$label}): las filas siguen, sin el estado vacío, y el mismo texto se vuelve a pedir; tras acertar, repetirlo ya no pide", (string) json_encode($failures["search-{$kind}"] ?? null, JSON_UNESCAPED_UNICODE));
        }
        $check(($failures['moreAfterSearch'] ?? null) === [['A0 A1 fila fila | con botón | sin aviso | quieta | pcs:loaded final=false error=false', 'vacio | sin botón | sin aviso | quieta | pcs:loaded final=true error=false'], ['x@0', '@2', 'x@0']], 'i3 «Cargar más» tras una búsqueda fallida sigue con el texto de las filas que se ven (sin texto, desde la 2), no con el que falló; y la búsqueda se puede repetir después, con su estado vacío si no hay nada', (string) json_encode($failures['moreAfterSearch'] ?? null, JSON_UNESCAPED_UNICODE));
        $check(($failures['moreDuringSearch'] ?? null) === [['A0 A1 | con botón | sin aviso | espera | pcs:loading', 'fila | sin botón | sin aviso | quieta | pcs:loaded final=true error=false'], ['x@0']], 'i4 «Cargar más» mientras se busca no pide nada: no mezcla filas de dos búsquedas ni cancela la que espera', (string) json_encode($failures['moreDuringSearch'] ?? null, JSON_UNESCAPED_UNICODE));
        $check(($failures['order-0'] ?? null) === [['A0 A1 | con botón | sin aviso | espera | pcs:loading', 'fila | sin botón | sin aviso | quieta | pcs:loaded final=true error=false'], ['x@0', 'y@0']] && ($failures['order-1'] ?? null) === [['fila | sin botón | sin aviso | quieta | pcs:loaded final=true error=false', 'fila | sin botón | sin aviso | quieta | pcs:loaded final=true error=false'], ['x@0', 'y@0']], 'i5 dos búsquedas seguidas y falla la sustituida, llegue antes o después: ni aviso ni cambio, manda la última', (string) json_encode([$failures['order-0'] ?? null, $failures['order-1'] ?? null], JSON_UNESCAPED_UNICODE));
        $check(($failures['submitAfterMore'] ?? null) === [['A0 A1 fila fila | con botón | con aviso | quieta | pcs:loaded final=false error=true'], ['@2', '@4']], 'i7 si lo que falló fue «Cargar más», «Buscar» sin cambiar el texto no pide nada: no recorta las filas cargadas', (string) json_encode($failures['submitAfterMore'] ?? null, JSON_UNESCAPED_UNICODE));
        $check(($failures['brokenMold'] ?? null) === [['A0 A1 | con botón | con aviso | quieta | pcs:loaded final=false error=true', 'fila | sin botón | sin aviso | quieta | pcs:loaded final=true error=false'], ['x@0', 'x@0']], 'i8 un molde que falla al rellenarse es un error más: las filas que había siguen y se puede repetir', (string) json_encode($failures['brokenMold'] ?? null, JSON_UNESCAPED_UNICODE));
        $check(($failures['doubleClick'] ?? null) === [['A0 A1 fila fila | con botón | sin aviso | quieta | pcs:loaded final=false error=false'], ['@2', '@2']], 'i6 pulsar dos veces «Cargar más» no duplica filas', (string) json_encode($failures['doubleClick'] ?? null, JSON_UNESCAPED_UNICODE));
        $missing = fn (string $rows): string => "{$rows} | sin botón | sin aviso | quieta | pcs:loaded final=true error=true";
        $check(($failures['missingMore'] ?? null) === [[$missing('A0 A1'), $missing('A0 A1')], ['@2']], 'i9 un 404 al cargar más es final: las filas siguen, «Cargar más» se retira y ya no pide, sin aviso; pcs:loaded con error y final', (string) json_encode($failures['missingMore'] ?? $failures, JSON_UNESCAPED_UNICODE));
        $check(($failures['missingSearch'] ?? null) === [[$missing('A0 A1'), 'A0 A1 | sin botón | sin aviso | espera | pcs:loading', $missing('A0 A1')], ['x@0', 'y@0']], 'i10 un 404 al buscar, igual y sin el estado vacío; el mismo texto no se repite y uno distinto sí se pide', (string) json_encode($failures['missingSearch'] ?? null, JSON_UNESCAPED_UNICODE));
        $check(($failures['missingThenBack'] ?? null) === [['A0 A1 | sin botón | con aviso | quieta | pcs:loaded final=true error=true', 'fila fila | con botón | sin aviso | quieta | pcs:loaded final=false error=false', 'fila fila fila | sin botón | sin aviso | quieta | pcs:loaded final=true error=false'], ['@2', 'x@0', 'x@0', 'x@4']], 'i11 tras un 404, una búsqueda que falla por la red avisa y se repite; si responde, la lista vuelve entera, con «Cargar más»', (string) json_encode($failures['missingThenBack'] ?? null, JSON_UNESCAPED_UNICODE));
        $check(($failures['missingSuperseded'] ?? null) === [['A0 A1 | con botón | sin aviso | espera | pcs:loading', 'fila fila | con botón | sin aviso | quieta | pcs:loaded final=false error=false'], ['x@0', 'y@0']], 'i12 el 404 de una búsqueda sustituida no toca nada: manda la última', (string) json_encode($failures['missingSuperseded'] ?? null, JSON_UNESCAPED_UNICODE));
        echoTerminal(' ');

        echoTerminal('[4d2/5] «Cargar más», oculto hasta que su JavaScript lo enseña');
        //Cómo queda el botón al arrancar y tras tres búsquedas: con más filas, sin más y otra vez con más.
        $hiddenScript = <<<'JS'
            const a = JSON.parse(process.argv[1]);
            const el = (attrs) => ({
                attrs: Object.assign({}, attrs), listeners: {}, style: {}, children: [], hidden: false, localName: 'div',
                getAttribute(n) { return n in this.attrs ? this.attrs[n] : null }, setAttribute(n, v) { this.attrs[n] = String(v) },
                removeAttribute(n) { delete this.attrs[n] }, hasAttribute(n) { return n in this.attrs }, addEventListener(n, f) { this.listeners[n] = f },
            });
            const run = async (o) => {
                const mold = Object.assign(el({ 'data-pcs-next': '2', 'data-pcs-final': o.final, 'data-pcs-source': '/zz' }), { localName: 'template', content: {} });
                const list = Object.assign(el({ 'data-pcs-list': 'zz', 'data-pcs-count': '2' }), { children: [mold], dispatchEvent() {}, insertBefore() {} });
                const more = Object.assign(el(Object.assign({ 'data-pcs-more': 'l' }, o.attrs)), { hidden: o.hidden }), input = Object.assign(el({}), { value: '' });
                const form = Object.assign(el({ 'data-pcs-search': 'l' }), { querySelector: () => input });
                const found = { '[data-pcs-more]': [more], 'form[data-pcs-search]': [form] };
                let isFinal = false, ready = () => {};
                const document = {
                    readyState: o.loading ? 'loading' : 'complete', baseURI: 'https://zz.invalid/', getElementById: (id) => id === 'l' ? list : null, querySelectorAll: (s) => found[s] || [],
                    importNode: () => ({ children: [] }), createTreeWalker: (root) => ({ currentNode: root, nextNode: () => null }), addEventListener(n, f) { ready = f },
                };
                const answer = () => Promise.resolve({ ok: true, json: () => Promise.resolve({ items: [{}], isFinal }) });
                new Function('window', 'document', 'NodeFilter', 'CustomEvent', 'fetch', 'location', 'URL', a.source)({ addEventListener() {} }, document, {}, class {}, answer, { pathname: '/zz' }, URL);
                const state = () => [more.hidden ? 'oculto' : 'visible', more.style.display === 'none' ? 'sin display' : '', 'data-pcs-hidden' in more.attrs ? 'marcado' : ''].filter(Boolean).join(' ');
                const log = [state()];
                ready();
                for (const final of [false, true, false]) {
                    isFinal = final; input.value += 'x'; form.listeners.submit({ preventDefault() {} });
                    await new Promise((r) => setTimeout(r, 5)); log.push(state());
                }
                return log;
            };
            (async () => { const out = {}; for (const name in a.cases) out[name] = await run(a.cases[name]); process.stdout.write(JSON.stringify(out)) })();
            JS;
        $runMore = fn (string $script, array $input): mixed => json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode($input, JSON_UNESCAPED_UNICODE)) . ' 2>&1'), true);
        $marked = ['data-pcs-hidden' => ''];
        $moreStates = $runMore($hiddenScript, ['source' => $listsJs, 'cases' => [
            'con más' => ['final' => '0', 'hidden' => true, 'attrs' => $marked],
            'sin más' => ['final' => '1', 'hidden' => true, 'attrs' => $marked],
            'un enlace' => ['final' => '0', 'hidden' => false, 'attrs' => []],
            'oculto por el diseño' => ['final' => '0', 'hidden' => true, 'attrs' => []],
            'leyéndose, con más' => ['final' => '0', 'hidden' => true, 'attrs' => $marked, 'loading' => true],
            'leyéndose, sin más' => ['final' => '1', 'hidden' => true, 'attrs' => $marked, 'loading' => true],
            'leyéndose, oculto por el diseño' => ['final' => '0', 'hidden' => true, 'attrs' => [], 'loading' => true],
        ]]);
        $check(($moreStates['con más'] ?? null) === ['visible', 'visible', 'visible sin display', 'visible'] && ($moreStates['un enlace'] ?? null) === $moreStates['con más'], 'm1 con más filas se enseña, se retira al acabarse y vuelve con otra búsqueda; un enlace con destino, igual, sin haber estado oculto', (string) json_encode($moreStates, JSON_UNESCAPED_UNICODE));
        $check(($moreStates['sin más'] ?? null) === ['oculto sin display marcado', 'visible', 'visible sin display', 'visible'], 'm2 si no hay más sigue oculto, y otra búsqueda que sí tiene lo enseña', (string) json_encode($moreStates, JSON_UNESCAPED_UNICODE));
        $check(($moreStates['oculto por el diseño'] ?? null) === ['oculto', 'oculto', 'oculto sin display', 'oculto'], 'm3 el que ya traía hidden del diseño no se enseña nunca', (string) json_encode($moreStates, JSON_UNESCAPED_UNICODE));
        $check(($moreStates['leyéndose, con más'] ?? null) === ['visible', 'visible', 'visible sin display', 'visible'] && ($moreStates['leyéndose, sin más'] ?? null) === ['oculto marcado', 'visible', 'visible sin display', 'visible'], 'm3b mientras la página se lee, el de una lista con más filas ya se enseña, sin esperar al resto; el de una sin más, no', (string) json_encode($moreStates, JSON_UNESCAPED_UNICODE));
        $check(($moreStates['leyéndose, oculto por el diseño'] ?? null) === ['oculto', 'oculto', 'oculto sin display', 'oculto'], 'm3c ni entonces ni después se enseña el que ya traía hidden del diseño', (string) json_encode($moreStates, JSON_UNESCAPED_UNICODE));
        //La vista previa oculta los mismos que el servidor.
        $previewSource = (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/pcs/pcs.js');
        $hiddenFunctions = '';
        foreach (['hidesMore', 'paintLists'] as $name) {
            $hiddenFunctions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $previewSource, $match) === 1 ? $match[0] : '';
        }
        $forms = [
            'botón' => ['button', null, true], 'enlace sin href' => ['a', null, true], 'enlace vacío' => ['a', ' ', true], 'enlace a #' => ['a', '#mas', true], 'enlace a javascript' => ['a', "java\nScript:void(0)", true],
            'enlace a una página' => ['a', 'about.html', false], 'enlace con parámetros' => ['a', '?pagina=2', false],
        ];
        $paintScript = 'const a=JSON.parse(process.argv[1]),c={localName:a.tag,attrs:a.attrs,getAttribute(n){return n in this.attrs?this.attrs[n]:null},hasAttribute(n){return n in this.attrs},setAttribute(n,v){this.attrs[n]=v}};'
            . 'const f=new Function("window","document","paintList",a.functions+";return paintLists")({},{readyState:"complete",querySelectorAll:(s)=>s==="[data-pcs-more]"?[c]:[]});f();f();process.stdout.write(JSON.stringify(["hidden" in c.attrs,"data-pcs-hidden" in c.attrs]))';
        $formCompiler = new Compiler('zz-lists', ['index', 'about'], []);
        $wrongForms = [];
        foreach ($forms as $name => [$tag, $href, $isHidden]) {
            foreach ([false, true] as $byDesigner) {
                $body = '<div id="zz-l" data-pcs-list="zz-paged"><template><b>{{title}}</b></template></div><' . $tag . ($href !== null ? ' href="' . $href . '"' : '') . ' data-pcs-more="zz-l"' . ($byDesigner ? ' hidden' : '') . ">Más</{$tag}>";
                $text = CompiledView::describe($formCompiler->compile("<!DOCTYPE html><html><head><title>ZZ</title></head><body>{$body}</body></html>", Compiler::KIND_PAGE, 'index')['pieces']);
                $server = [str_contains($text, ' data-pcs-more="zz-l" hidden=""'), str_contains($text, ' data-pcs-hidden=""')];
                $browser = $runMore($paintScript,
                    ['functions' => $hiddenFunctions, 'tag' => $tag, 'attrs' => (object) (['data-pcs-more' => 'zz-l'] + ($href !== null ? ['href' => $href] : []) + ($byDesigner ? ['hidden' => ''] : []))]);
                $wanted = $byDesigner ? [true, false] : [$isHidden, $isHidden];
                if ($server !== $wanted || $browser !== $wanted) {
                    $wrongForms[$name . ($byDesigner ? ', con hidden' : '')] = [$server, $browser];
                }
            }
        }
        $check($wrongForms === [], 'm4 el servidor y la vista previa ocultan un botón o un enlace sin destino, y lo marcan; no un enlace que lleva a algún sitio, ni marcan el que ya ocultó el diseño', (string) json_encode($wrongForms, JSON_UNESCAPED_UNICODE));
        //Antes de que pcs.js les ponga su href, un enlace a una página del sitio todavía no dice a dónde va.
        $links = array_map(fn (array $link): mixed => $runMore($paintScript, ['functions' => $hiddenFunctions, 'tag' => $link[0], 'attrs' => ['data-pcs-more' => 'zz-l'] + $link[1]]), [['a', ['data-pcs-link' => 'about']], ['pcs-link', ['page' => 'about']], ['a', []]]);
        $check($links === [[false, false], [false, false], [true, true]], 'm4b la vista previa tampoco oculta <a data-pcs-link> ni <pcs-link> cuando aún no tienen href; un <a> sin destino, sí', (string) json_encode($links));
        echoTerminal(' ');

        echoTerminal('[4e/5] Borrar la búsqueda, y el estado vacío junto al aviso');
        //El guion entero sobre una lista ya pintada. Lo que pide se contesta con lo que dan de verdad la ruta de datos o la vista
        //previa: node dice qué le falta, se le contesta y se repite, hasta que no falte nada.
        $listScript = <<<'JS'
            const a = JSON.parse(process.argv[1]);
            const node = (text, item) => ({
                attrs: item ? { 'data-pcs-item': '' } : {}, listeners: {}, style: { display: 'grid' }, hidden: true, localName: 'div', nodeType: 1, attributes: [], textContent: text,
                getAttribute(n) { return n in this.attrs ? this.attrs[n] : null }, setAttribute(n, v) { this.attrs[n] = String(v) }, removeAttribute(n) { delete this.attrs[n] }, hasAttribute(n) { return n in this.attrs },
                addEventListener(n, f) { this.listeners[n] = f }, remove() { list.children = list.children.filter((c) => c !== this) },
            });
            const list = node('');
            const mold = Object.assign(node(''), { localName: 'template', content: 'fila', attrs: { 'data-pcs-next': String(a.first.next), 'data-pcs-final': a.first.final ? '1' : '0', 'data-pcs-source': '/zz/datos' } });
            const empty = Object.assign(node(''), { localName: 'template', content: { children: [{ textContent: 'vacío' }] }, attrs: { 'data-pcs-empty': '' } });
            const initial = Object.assign(node(''), { localName: 'template', content: { children: [{ textContent: 'antes' }] }, attrs: { 'data-pcs-initial': '' } });
            list.attrs = Object.assign({ 'data-pcs-list': 'zz' }, a.attributes);
            list.children = a.first.shown.map((text) => node(text, true)).concat(a.initial ? [initial] : [], mold, a.initial === 'solo' ? [] : [empty]);
            list.dispatchEvent = () => {};
            list.insertBefore = (fragment, before) => list.children.splice(list.children.indexOf(before), 0, ...fragment.children);
            const more = Object.assign(node(''), { attrs: { 'data-pcs-more': 'l' } }), failure = Object.assign(node(''), { attrs: { 'data-pcs-error': 'l' } });
            const input = Object.assign(node(''), { value: '' }), form = Object.assign(node(''), { attrs: { 'data-pcs-search': 'l' }, querySelector: () => input });
            const found = { '[data-pcs-more]': [more], '[data-pcs-error]': a.notice ? [failure] : [], 'form[data-pcs-search]': [form] };
            const document = {
                readyState: 'complete', baseURI: 'https://zz.invalid/', getElementById: (id) => id === 'l' ? list : null, querySelectorAll: (s) => found[s] || [],
                importNode: (content) => ({ children: [node(content === 'fila' ? '{{title}}' : content.children[0].textContent)] }),
                createTreeWalker: (root) => { const own = root.children[0]; const all = [root, { nodeType: 3, nodeValue: own.textContent, set textContent(v) { own.textContent = v } }]; return { currentNode: all[0], nextNode() { return all[1] ? all.splice(1, 1)[0] : null } } },
            };
            const asked = [];
            let broken = '';
            const answer = (offset, limit, query) => { const key = offset + ',' + limit + ',' + query; asked.push(key); if (!(key in a.answers)) { process.stdout.write(JSON.stringify({ need: [offset, limit, query] })); process.exit(0) } return a.answers[key] };
            const window = a.preview ? { PCSPreview: { listRows: (resource, offset, limit, query) => { if (broken) throw new Error('zz'); return answer(offset, limit, query) } } } : {};
            window.addEventListener = () => {};
            const fetchStub = (url) => { const u = new URL(url).searchParams; if (broken) return Promise.resolve({ ok: false, status: Number(broken) }); const page = answer(Number(u.get('offset')), Number(u.get('limit')), u.get('q') || ''); return Promise.resolve({ ok: true, json: () => Promise.resolve(page) }) };
            new Function('window', 'document', 'NodeFilter', 'CustomEvent', 'fetch', 'location', 'URL', a.source)(window, document, {}, class {}, fetchStub, { pathname: a.here }, URL);
            const settle = () => new Promise((r) => setTimeout(r, 5));
            const seen = () => [list.children.filter((c) => c.hasAttribute('data-pcs-item') && c.style.display !== 'none').map((c) => c.textContent), a.notice && !failure.hidden, more.style.display !== 'none'];
            (async () => {
                const out = [seen()];
                for (const step of a.steps) {
                    if (step[0] === 'más') more.listeners.click({ preventDefault() {} });
                    else { broken = step[1] || ''; input.value = step[0]; form.listeners.submit({ preventDefault() {} }) }
                    if (step[2]) out.push(seen());
                    await settle();
                    out.push(seen());
                }
                process.stdout.write(JSON.stringify({ out, asked, displays: list.children.filter((c) => c.hasAttribute('data-pcs-item')).map((c) => c.style.display) }));
            })();
            JS;
        $runList = function (string $source, array $input, \Closure $respond) use ($listScript): array {
            $answers = [];
            for ($round = 0; $round < 40; $round++) {
                $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($listScript) . ' ' . escapeshellarg((string) json_encode(['source' => $source, 'answers' => (object) $answers] + $input, JSON_UNESCAPED_UNICODE)) . ' 2>&1'), true);
                if (!is_array($decoded) || !isset($decoded['need'])) {
                    return is_array($decoded) ? $decoded : [];
                }
                $answers[implode(',', $decoded['need'])] = $respond(...$decoded['need']);
            }
            return [];
        };
        //La lista servida: la primera página de renderAttributeList() y las respuestas de SiteLists::data().
        $served = function (string $source, int $total, int $skip, int $count, ?int $open, array $steps, bool $next = true) use ($runList, $sized, $site, $context): array {
            $attributes = ['data-pcs-count' => (string) $count, 'data-pcs-skip' => (string) $skip] + ($open !== null ? ['data-pcs-exclude-current' => ''] : []);
            $here = "/zz/fila-{$open}";
            $key = "zz-clear-{$total}-{$skip}-{$count}-{$open}";
            $html = MarkRegistry::renderAttributeList($sized($total), $attributes, '<b>{{title}}</b>', '<b>vacío</b>', '', $key, new MarkContext($site, 'zz', null, "https://zz.invalid{$here}"));
            //RETORNO-IGNORADO: sin filas, la lista sale vacía y el caso cae.
            preg_match_all('/<b>([^<]*)<\/b>/', $html, $shown);
            return $runList($source, ['first' => ['shown' => $shown[1]] + MarkRegistry::listState($key), 'attributes' => $attributes, 'notice' => true, 'preview' => false, 'here' => $here, 'steps' => $steps], function (int $offset, int $limit, string $query) use ($sized, $total, $here, $open, $context, $next): array {
                $body = SiteLists::data($sized($total), ['offset' => (string) $offset, 'limit' => (string) $limit, 'q' => $query] + ($open !== null ? ['exclude' => $here] : []), $context)['body'];
                return $next ? $body : array_diff_key($body, ['next' => true]);
            });
        };
        //Lo que tiene que verse al principio, tras borrar la búsqueda y tras cargar todo: las filas desde el salto, sin la abierta.
        $rowsFrom = fn (int $total, int $skip, ?int $open): array => array_map(fn (int $i): string => "ZZ fila {$i}", array_slice(array_values(array_diff(range(0, $total - 1), $open !== null ? [$open] : [])), $skip));
        $clearing = fn (int $more): array => array_merge([['ZZ', '', false], ['', '', false]], array_fill(0, $more, ['más']));
        $clearProblems = function (string $source) use ($served, $rowsFrom, $clearing): array {
            $wrong = [];
            foreach ([[9, 1, 3, 0], [9, 1, 3, 1], [9, 1, 3, 5], [9, 2, 3, 0], [9, 2, 3, 1], [4, 3, 3, 1], [9, 1, 3, 99], [120, 40, 20, 7], [120, 50, 50, 0], [9, 0, 3, 0], [9, 2, 3, null]] as [$total, $skip, $count, $open]) {
                $all = $rowsFrom($total, $skip, $open);
                $first = array_slice($all, 0, $count);
                foreach ([[], [['más']]] as $before) {
                    $ran = $served($source, $total, $skip, $count, $open, array_merge($before, $clearing(6)))['out'] ?? [];
                    $cleared = $ran[count($before) + 2][0] ?? null;
                    $last = end($ran);
                    $found = array_slice($rowsFrom($total, 0, $open), 0, $count);
                    if (($ran[0][0] ?? null) !== ($first ?: ['vacío']) || ($ran[count($before) + 1][0] ?? null) !== $found || $cleared !== $ran[0][0] || ($last[0] ?? null) !== ($all ?: ['vacío']) || ($last[2] ?? null) !== false) {
                        $wrong[] = "{$total}/{$skip}/{$count}/" . ($open ?? '-') . '/' . count($before) . ': ' . json_encode([$ran[0][0] ?? null, $cleared, $last[0] ?? null], JSON_UNESCAPED_UNICODE);
                    }
                }
            }
            return $wrong;
        };
        $clearWrong = $clearProblems($listsJs);
        $check($clearWrong === [], 'j1 buscar enseña desde el primer resultado, sin el salto; borrar la búsqueda devuelve la primera página que se sirvió, y «Cargar más», antes o después, trae cada fila una vez: con la ficha abierta dentro del salto, justo en él, detrás o fuera, con más de 50 filas que pedir, y con uno solo de los dos atributos', implode(' ; ', $clearWrong));
        $oneOnly = array_map(fn (array $list): mixed => $served($listsJs, 9, $list[0], 3, $list[1], [['ZZ'], ['']])['asked'] ?? null, [[2, null], [0, 0], [2, 0]]);
        $check($oneOnly === [['0,3,ZZ', '2,3,'], ['0,3,ZZ', '0,3,'], ['0,3,ZZ', '0,5,']], 'j2 buscando se pide desde el principio; sin texto, desde el salto, y con los dos atributos, desde el principio y también las que se saltan', (string) json_encode($oneOnly));
        $oldServer = $served($listsJs, 9, 1, 3, 0, [['ZZ'], [''], ['más'], ['más'], ['más']], false)['out'] ?? [];
        $check(($oldServer[2][0] ?? null) === ($oldServer[0][0] ?? 0) && array_values(array_unique(end($oldServer)[0] ?? [])) === $rowsFrom(9, 1, 0), 'j3 con un servidor anterior, sin next, tampoco se rompe: la misma primera página y no falta ninguna', (string) json_encode($oldServer, JSON_UNESCAPED_UNICODE));
        //La vista previa: la primera página de paintList() y las respuestas de listRows(), con la 0 abierta y ocho ejemplos.
        $previewRows = function (int $offset, int $limit, string $query) use ($pcsJs, $previewFunctions): array {
            $functions = $previewFunctions($pcsJs);
            foreach (['namedMeta', 'openRecord', 'recordIndex'] as $name) {
                $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsJs, $match) === 1 ? $match[0] : '';
            }
            $script = 'const a=JSON.parse(process.argv[1]);const items=[0,1,2,3,4,5,6,7].map(i=>({title:"Fila "+i}));process.stdout.write(JSON.stringify(new Function("window","document","PREVIEW_LIST_ROWS",a.functions+";return listRows")'
                . '({PCS_DATA:{"zz-r":{fields:{title:{type:"text"}},items}},location:{search:"?pcs-item=0"}},{querySelectorAll:()=>[{getAttribute:n=>n==="name"?"pcs-record":"zz-r"}]},20)("zz-r",a.offset,a.limit,a.query,true)))';
            $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions, 'offset' => $offset, 'limit' => $limit, 'query' => $query], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
            return is_array($decoded) ? $decoded : [];
        };
        [$previewShown, $previewState] = $firstRows($pcsJs, true) ?? [[], []];
        $previewCleared = fn (string $source, array $steps = [['fila 6'], [''], ['más']]): array => $runList($source, ['first' => ['shown' => $previewShown, 'next' => (int) ($previewState['data-pcs-next'] ?? 0), 'final' => false], 'attributes' => ['data-pcs-count' => '3', 'data-pcs-skip' => '1', 'data-pcs-exclude-current' => ''], 'notice' => true, 'preview' => true, 'here' => '/zz', 'steps' => $steps], $previewRows)['out'] ?? [];
        $previewRan = $previewCleared($listsJs);
        $check(array_column($previewRan, 0) === [['Fila 2', 'Fila 3', 'Fila 4'], ['Fila 6'], ['Fila 2', 'Fila 3', 'Fila 4'], ['Fila 2', 'Fila 3', 'Fila 4', 'Fila 5', 'Fila 6', 'Fila 7']], 'j4 igual en la vista previa: un solo resultado también sale', (string) json_encode($previewRan, JSON_UNESCAPED_UNICODE));
        $noTogether = str_replace('together ? ', 'false ? ', $listsJs);
        $check($noTogether !== $listsJs && $clearProblems($noTogether) !== [] && array_column($previewCleared($noTogether), 0)[2] !== $previewShown, 'j5 CANARIO: con el salto como desplazamiento en bruto, j1 y j4 caen');
        //«Cargar más» dentro de una búsqueda: cada resultado una vez y en orden, sin el salto y sin la ficha abierta.
        $searchProblems = function (string $source) use ($served, $rowsFrom): array {
            $wrong = [];
            foreach ([[30, 1, 3, null], [30, 1, 3, 1], [30, 1, 3, 12], [30, 4, 3, 1], [30, 20, 3, 14], [30, 2, 3, 0]] as [$total, $skip, $count, $open]) {
                $ran = $served($source, $total, $skip, $count, $open, [['fila 1'], ['más'], ['más'], ['más'], ['']])['out'] ?? [];
                $wanted = array_values(array_filter($rowsFrom($total, 0, $open), fn (string $title): bool => str_contains($title, 'fila 1')));
                if (($ran[1][0] ?? null) !== array_slice($wanted, 0, $count) || ($ran[4][0] ?? null) !== $wanted || ($ran[4][2] ?? null) !== false || ($ran[5][0] ?? null) !== ($ran[0][0] ?? 0)) {
                    $wrong[] = "{$total}/{$skip}/{$count}/" . ($open ?? '-') . ': ' . json_encode(array_column($ran, 0), JSON_UNESCAPED_UNICODE);
                }
            }
            return $wrong;
        };
        $searchWrong = $searchProblems($listsJs);
        $check($searchWrong === [], 'j6 «Cargar más» dentro de una búsqueda trae cada resultado una vez y en orden, y al borrarla vuelve la primera página', implode(' ; ', $searchWrong));
        $previewMore = array_column($previewCleared($listsJs, [['fila'], ['más'], ['más'], ['']]), 0);
        $check([$previewMore[1] ?? null, $previewMore[3] ?? null, $previewMore[4] ?? null] === [['Fila 1', 'Fila 2', 'Fila 3'], ['Fila 1', 'Fila 2', 'Fila 3', 'Fila 4', 'Fila 5', 'Fila 6', 'Fila 7'], $previewShown], 'j6b y en la vista previa', (string) json_encode($previewMore, JSON_UNESCAPED_UNICODE));
        $nothingFound = array_column($served($listsJs, 9, 2, 3, 0, [['zz-nada'], ['']])['out'] ?? [], 0);
        $check($nothingFound === [['ZZ fila 3', 'ZZ fila 4', 'ZZ fila 5'], ['vacío'], ['ZZ fila 3', 'ZZ fila 4', 'ZZ fila 5']], 'j7 el vacío sale solo si no hay ningún resultado', (string) json_encode($nothingFound, JSON_UNESCAPED_UNICODE));
        $alwaysSkips = str_replace('text || Object.keys(chosen).length > 0 ? 0 : self.skip', 'self.skip', $listsJs);
        $check($alwaysSkips !== $listsJs && $clearProblems($alwaysSkips) !== [] && $searchProblems($alwaysSkips) !== [] && (array_column($previewCleared($alwaysSkips), 0)[1] ?? null) === ['vacío'], 'j8 CANARIO: si la búsqueda también salta, j1, j4 y j6 caen');

        //Un recurso que sin texto no da filas: lo de antes de buscar, con lo que da de verdad la ruta de datos.
        ResourceRegistry::register(new ResourceContract('zz-needs', $fields, fn (int $count): array => [], [], fn (int $offset, int $limit, string $query): array => array_slice(array_values(array_filter($all, fn (array $r): bool => str_contains($r['title'], $query))), $offset, $limit), [], ['required' => true]));
        $beforeSearch = fn (string $source, array $steps, array $input = []): mixed => $runList($source, $input + ['initial' => true, 'first' => ['shown' => ['antes'], 'next' => 0, 'final' => true], 'attributes' => ['data-pcs-count' => '2'], 'notice' => true, 'preview' => false, 'here' => '/zz', 'steps' => $steps], fn (int $offset, int $limit, string $query): array => SiteLists::data('zz-needs', ['offset' => (string) $offset, 'limit' => (string) $limit, 'q' => $query], $context)['body'])['out'] ?? null;
        $before = [['antes'], false, false];
        $twoRows = fn (bool $more): array => [['ZZ fila 11', 'ZZ fila 110'], false, $more];
        $searched = $beforeSearch($listsJs, [['fila 11'], ['zz-nada'], [''], ['fila 119'], ['']]);
        $check($searched === [$before, $twoRows(true), [['vacío'], false, false], $before, [['ZZ fila 119'], false, false], $before], 'l1 antes de buscar, su molde y sin «Cargar más»; sin resultados, el vacío; y al borrar el texto, otra vez lo de antes', (string) json_encode($searched, JSON_UNESCAPED_UNICODE));
        $failedFirst = $beforeSearch($listsJs, [['x', '500', true], ['fila 11'], ['x', '500'], ['']]);
        $check($failedFirst === [$before, [['antes'], false, false], [[], true, false], $twoRows(true), [['ZZ fila 11', 'ZZ fila 110'], true, true], $before], 'l2 un fallo lo oculta y deja el aviso, como al vacío; y vuelve al borrar', (string) json_encode($failedFirst, JSON_UNESCAPED_UNICODE));
        $skipping = ['attributes' => ['data-pcs-count' => '2', 'data-pcs-skip' => '1', 'data-pcs-exclude-current' => '']];
        $without = [$beforeSearch($listsJs, [['fila 11'], ['']], ['initial' => 'solo']), $beforeSearch($listsJs, [['fila 11'], ['']], ['initial' => false, 'first' => ['shown' => [], 'next' => 0, 'final' => true]]), $beforeSearch($listsJs, [['fila 11'], ['']], $skipping), $beforeSearch($listsJs, [['x', '500']], ['initial' => 'solo'])];
        $check($without === [[$before, $twoRows(true), $before], [[[], false, false], $twoRows(true), [[], false, false]], [$before, $twoRows(true), $before], [$before, [[], true, false]]], 'l3 sin molde del vacío; sin ninguno de los dos, nada, nunca «sin resultados»; y con salto y sin la ficha abierta', (string) json_encode($without, JSON_UNESCAPED_UNICODE));
        $ignoring = str_replace('page.initial === true ? self.initial : self.empty', 'self.empty', $listsJs);
        $check($ignoring !== $listsJs && ($beforeSearch($ignoring, [['fila 11'], ['']])[2][0] ?? null) === ['vacío'], 'l4 CANARIO: sin mirar `initial`, al borrar saldría «sin resultados»');

        //El estado vacío y el aviso: qué se ve en cada paso, [textos visibles, aviso, botón].
        $blankRun = fn (string $source, array $steps, array $input = []): array => $runList($source, $input + ['first' => ['shown' => ['vacío'], 'next' => 0, 'final' => true], 'attributes' => ['data-pcs-count' => '3'], 'notice' => true, 'preview' => false, 'here' => '/zz', 'steps' => $steps], fn (int $offset, int $limit, string $query): array => ['items' => $query === 'nada' ? [] : [['title' => 'Fila']], 'isFinal' => true, 'next' => 1]);
        $emptyRow = [['vacío'], false, false];
        $noticeRow = [[], true, false];
        $blankCases = [
            'k1 con la lista vacía de entrada, el fallo deja solo el aviso; si repite, sigue; mientras se espera, ninguno; y si sale bien, las filas' => [[['x', '500'], ['x', '500', true], ['x']], [$emptyRow, $noticeRow, [[], false, false], $noticeRow, [['Fila'], false, false]], []],
            'k2 lo mismo con el vacío de una búsqueda, y vuelve si la siguiente tampoco encuentra nada' => [[['nada'], ['x', '500'], ['nada']], [[['A', 'B'], false, true], $emptyRow, $noticeRow, $emptyRow], ['first' => ['shown' => ['A', 'B'], 'next' => 2, 'final' => false]]],
            'k3 un 404 no tiene aviso: el vacío sigue, también tras un fallo' => [[['x', '404'], ['y', '500'], ['z', '404']], [$emptyRow, $emptyRow, $noticeRow, $emptyRow], []],
            'k4 sin data-pcs-error en el diseño, el vacío se queda' => [[['x', '500']], [$emptyRow, $emptyRow], ['notice' => false]],
            'k5 con filas a la vista, el fallo no las toca' => [[['x', '500']], [[['A'], false, false], [['A'], true, false]], ['first' => ['shown' => ['A'], 'next' => 1, 'final' => true]]],
            'k6 el vacío de una lista con salto, y el de otra en la que solo estaba la ficha abierta' => [[['x', '500']], [$emptyRow, $noticeRow], ['first' => ['shown' => ['vacío'], 'next' => 2, 'final' => true], 'attributes' => ['data-pcs-count' => '3', 'data-pcs-skip' => '1', 'data-pcs-exclude-current' => '']]],
            'k7 una sola fila que no es la ficha abierta no se toma por el vacío' => [[['x', '500']], [[['A'], false, false], [['A'], true, false]], ['first' => ['shown' => ['A'], 'next' => 1, 'final' => true], 'attributes' => ['data-pcs-count' => '3', 'data-pcs-exclude-current' => '']]],
        ];
        $blankGot = fn (string $source): array => array_map(fn (array $case): mixed => $blankRun($source, $case[0], $case[2])['out'] ?? null, $blankCases);
        $blanks = $blankGot($listsJs);
        foreach ($blankCases as $name => $case) {
            $check($blanks[$name] === $case[1], $name, (string) json_encode($blanks[$name], JSON_UNESCAPED_UNICODE));
        }
        $check(($blankRun($listsJs, [['x', '500'], ['x', '404']])['displays'] ?? null) === ['grid'], 'k8 al volver, el vacío recupera el display que tenía');
        $bothSeen = $blankGot(str_replace('self.hideEmpty(error && !missing)', '', $listsJs));
        $check(array_keys(array_filter($blankCases, fn (array $case, string $name): bool => $bothSeen[$name] !== $case[1], ARRAY_FILTER_USE_BOTH)) === array_values(array_filter(array_keys($blankCases), fn (string $name): bool => in_array(substr($name, 0, 2), ['k1', 'k2', 'k3', 'k6'], true))), 'k9 CANARIO: sin ocultarlo, k1, k2, k3 y k6 caen');
        echoTerminal(' ');

        echoTerminal('[5/5] Canarios');
        $withoutControls = str_replace('checkListControls(path, controls, listIds)', '', $checkJs);
        $check($withoutControls !== $checkJs && $verdict($jsProblems($folder('mas-a-id-que-no-existe'), $withoutControls)) === 'bien', 'd1 CANARIO: check.js sin checkListControls() no ve el «Cargar más» a un id que no existe, y a-mas-a-id-que-no-existe caería');
        $withoutTemplate = str_replace("if (templates.length === 0) {", 'if (false) {', $checkJs);
        $check($withoutTemplate !== $checkJs && $verdict($jsProblems($folder('sin-molde'), $withoutTemplate)) !== 'error', 'd2 CANARIO: check.js sin la comprobación del molde no ve la lista sin <template>, y a-sin-molde caería');
        $withoutNested = str_replace('} else if (inTemplate && isList) {', '} else if (false) {', $checkJs);
        $allFields = str_replace("field === null || normalized(valueOf(item, fields, field)).indexOf(wanted) !== -1", "Object.keys(fields).some(function (f) { return normalized(valueOf(item, fields, f)).indexOf(wanted) !== -1 })", $pcsJs);
        $check($allFields !== $pcsJs && ($previewSearch($allFields, $searchData, [['zz-con-titulo', 'trimestre']]) ?? [[]])[0] !== [], 'd4 CANARIO: una vista previa que busque en todos los campos encuentra «trimestre» en el resumen, y b6 caería');
        $repeated = str_replace('var total = narrowed ? own : Math.max(', 'var total = Math.max(', $pcsJs);
        $check($repeated !== $pcsJs && count($previewPages($repeated, 'taller') ?? []) > 2, 'd7 CANARIO: una vista previa que repite los ejemplos antes de buscar da más de dos páginas, y b10 caería');
        $check($withoutNested !== $checkJs && array_filter($jsProblems($folder('anidada'), $withoutNested) ?? [], fn (array $p): bool => str_contains($p['message'], 'dentro del molde')) === [], 'd3 CANARIO: check.js sin la comprobación de la lista anidada no la ve, y a-anidada perdería su error en CHECK.html');
        $withoutLoading = str_replace(';[lists.more, lists.search, lists.loading, lists.error].forEach(', ';[lists.more, lists.search, lists.error].forEach(', $checkJs);
        $check($withoutLoading !== $checkJs && $verdict($jsProblems($folder('espera-a-id-que-no-existe'), $withoutLoading)) === 'bien', 'd5 CANARIO: check.js sin data-pcs-loading en checkListControls() no ve el indicador a un id que no existe, y a-espera-a-id-que-no-existe caería');
        $withoutError = str_replace(';[lists.more, lists.search, lists.loading, lists.error].forEach(', ';[lists.more, lists.search, lists.loading].forEach(', $checkJs);
        $check($withoutError !== $checkJs && $verdict($jsProblems($folder('fallo-a-id-que-no-existe'), $withoutError)) === 'bien', 'd8 CANARIO: check.js sin data-pcs-error en checkListControls() no ve el aviso a un id que no existe, y a-fallo-a-id-que-no-existe caería');
        //Cada parte del arreglo, quitada por separado: los casos que caen.
        $failCanaries = [
            'el error como página buena' => ['page.error !== true && ', '', 'more-red'],
            'sin liberar el texto' => ['self.asked = null', '', 'search-red'],
            'el texto que falló manda' => ["reset ? query || '' : self.query", "reset ? (self.query = query || '') : self.query", 'moreAfterSearch'],
            'pedir más mientras se busca' => ['(self.final || self.searching)', 'self.final', 'moreDuringSearch'],
            'sin aviso' => ['self.failed(error && !missing)', '', 'more-red'],
            'el 404 como otro fallo' => ['response.status === 404', 'false', 'missingMore'],
            'el 404 no es final' => ['self.final = true', '', 'missingMore'],
            'el 404 deja el botón' => ["self.final = true\n\t\t\t\t\tself.update()", 'self.final = true', 'missingMore'],
            'el 404 con aviso' => ['self.failed(error && !missing)', 'self.failed(error)', 'missingMore'],
            'el 404 repite el mismo texto' => ['error && reset && !missing', 'error && reset', 'missingSearch'],
        ];
        $failMissed = [];
        foreach ($failCanaries as $name => [$from, $to, $case]) {
            $mutated = str_replace($from, $to, $listsJs);
            $ran = $mutated !== $listsJs ? $runFailures($mutated) : [];
            if (!isset($ran[$case]) || $ran[$case] === $failures[$case]) {
                $failMissed[] = $name;
            }
        }
        $check($failMissed === [], 'd9 CANARIO: sin cada parte del arreglo de los fallos y del 404, i1-i4, i9 e i10 caen', 'sin cazar: ' . implode(', ', $failMissed));
        $keepsOpen = str_replace('return !open || item !== open', 'return true', $pcsJs);
        $check($keepsOpen !== $pcsJs && in_array(1, $flat($previewExcluded($keepsOpen, 8, '?pcs-item=1', 'zz-r', 3)), true), 'd10 CANARIO: una vista previa que no salta la ficha abierta la repite, y b13 caería');
        //Sin waiting(false) tras la respuesta, aria-busy se queda puesto: h1 lo ve.
        $loadWithoutWait = str_replace("\t\t\t\tself.waiting(false)\n", '', $method('load'));
        $broken = $loadWithoutWait !== $method('load') ? json_decode((string) shell_exec('node -e ' . escapeshellarg($waitScript) . ' ' . escapeshellarg((string) json_encode(['source' => $loadHelpers . $method('waiting') . $method('failed') . $method('hideEmpty') . $loadWithoutWait . $method('fetch'), 'fetchMode' => 'ok'], JSON_UNESCAPED_UNICODE)) . ' 2>&1'), true) : null;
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
