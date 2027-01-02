<?php

//La ficha de un registro con el diseño del sitio (data-pcs-record): la fila limpia, el HTML solo por {{!campo}}, el
//servido desde el módulo con su SEO, la ficha sin ruta propia y sus enlaces «#x», que no salen del registro.
//@areas nucleo
//@lane alone planta o borra carpetas en src/app mientras otras la recorren

use PiecesPHP\Core\Config;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Utilities\Helpers\MetaTags;
use PiecesPHP\PublicSite\CompiledView;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/record-serve', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteRecordServe] La ficha de un registro: fila limpia, HTML solo por {{!campo}}, SEO del módulo y sin ruta propia\e[39m");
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

    $resource = 'zz-ficha';
    $fields = [
        'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título ZZ'],
        'body' => ['type' => ResourceContract::TYPE_HTML, 'example' => '<p>Cuerpo ZZ</p>'],
        'note' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Nota ZZ'],
        'url' => ['type' => ResourceContract::TYPE_URL, 'example' => '#'],
    ];
    $record = fn (array $row): array => ['resource' => $resource, 'row' => $row];
    $template = '<h1>{{title}}</h1><div class="c">{{!body}}</div><p>{{!note}}</p><span>{{body}}</span><a href="{{@url}}">ver</a>';

    $site = 'zz-jtl-ficha-' . getmypid();
    $view = PublicSite::viewDirectory($site);
    $cache = PublicSite::cacheDirectory() . '/' . $site;
    $savedConfig = array_combine(['public_site', 'title', 'global_assets', 'custom_assets', 'title_app'], array_map(fn (string $name): mixed => get_config($name), [PublicSite::CONFIG_KEY, 'title', 'global_assets', 'custom_assets', 'title_app']));
    //MetaTags guarda el título en estáticas: cada caso del <title> parte de cero, como una petición nueva.
    $metaClass = new \ReflectionClass(MetaTags::class);
    $metaSaved = $metaClass->getStaticProperties();
    $metaDefaults = $metaClass->getDefaultProperties();
    $metaReset = function () use ($metaClass, $metaDefaults): void {
        foreach (array_keys($metaClass->getStaticProperties()) as $name) {
            $metaClass->setStaticPropertyValue($name, $metaDefaults[$name] ?? null);
        }
    };
    $config = (new \ReflectionProperty(Config::class, 'instance'))->getValue();
    $appURL = new \ReflectionProperty(Config::class, 'appURL');
    $appURLSaved = $appURL->getValue($config);
    $serverSaved = $_SERVER;
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousMarks = MarkRegistry::swapForTesting(null);
    try {
        //─── 1 · El contrato: el tipo html y la fila de la ficha ─────────────────────────────────────────
        echoTerminal('[1/5] El contrato: el tipo html y la fila limpia');
        $contract = new ResourceContract($resource, $fields, fn (int $count): array => []);
        ResourceRegistry::register($contract);
        $check(in_array(ResourceContract::TYPE_HTML, ResourceContract::TYPES, true) && ResourceContract::TYPE_HTML === 'html' && ($contract->fields['body']['type'] ?? '') === 'html', 'a1 ResourceContract admite el tipo html en sus campos');
        $clean = $contract->cleanRow(['title' => 'T', 'body' => 7, 'extra' => 'fuera', 'url' => ['no'], 'note' => null]);
        $check($clean === ['title' => 'T', 'body' => '7', 'note' => '', 'url' => ''], 'a2 cleanRow(): solo los campos declarados, en su orden y como texto (lo que no es escalar, vacío)', (string) json_encode($clean));
        $full = ['title' => 'T', 'body' => '<p>CUERPO</p>', 'note' => 'N', 'url' => '/u'];
        $listed = new ResourceContract('zz-ficha-lista', $fields, fn (int $count): array => [$full], [], fn (int $offset, int $limit, string $query): array => [$full]);
        $rows = $listed->rows(5, new MarkContext($site, 'x'));
        $page = $listed->page(0, 5, '', new MarkContext($site, 'x'));
        $check($rows === [['title' => 'T', 'note' => 'N', 'url' => '/u']] && $page['rows'] === $rows && $listed->cleanRow($full)['body'] === '<p>CUERPO</p>', 'a3 los campos html van solo en la fila de la ficha: rows() y page() (las listas y su ruta anónima) no los llevan', (string) json_encode([$rows, $page]));
        echoTerminal(' ');

        //─── 2 · El relleno de la ficha y el de la lista ──────────────────────────────────────────────────
        echoTerminal('[2/5] El HTML sale crudo solo por {{!campo}} de tipo html, y solo en la ficha');
        $rowA = $contract->cleanRow(['title' => '<b>T-A</b>', 'body' => '<em>CUERPO-A</em>', 'note' => '<i>NOTA-A</i>', 'url' => 'javascript:zz()']);
        $painted = MarkRegistry::renderRecord($resource, $template, new MarkContext($site, 'ficha', null, null, $record($rowA)));
        $check(str_contains($painted, '<div class="c"><em>CUERPO-A</em></div>'), 'b1 un campo html con {{!campo}} sale sin escapar', $painted);
        $check(str_contains($painted, '<p>&lt;i&gt;NOTA-A&lt;/i&gt;</p>') && !str_contains($painted, '<i>NOTA-A'), 'b2 un campo de texto con {{!campo}} sale escapado', $painted);
        $check(str_contains($painted, '<span>&lt;em&gt;CUERPO-A&lt;/em&gt;</span>') && str_contains($painted, '<h1>&lt;b&gt;T-A&lt;/b&gt;</h1>'), 'b3 un campo html con {{campo}} sale escapado, como el texto', $painted);
        $check(str_contains($painted, '<a href="">ver</a>'), 'b4 {{@campo}} pasa por safeUrl(): un javascript: se queda vacío', $painted);
        $listed = MarkRegistry::fillRow($template, $rowA, $contract);
        $check(str_contains($listed, '<div class="c">&lt;em&gt;CUERPO-A&lt;/em&gt;</div>') && !str_contains($listed, '<em>'), 'b5 en una lista (fillRow) {{!campo}} sale escapado aunque sea html', $listed);
        $check(MarkRegistry::renderRecord($resource, $template, new MarkContext($site, 'ficha')) === '', 'b6 sin registro en el contexto, la ficha se pinta vacía');
        $check(MarkRegistry::renderRecord($resource, $template, new MarkContext($site, 'ficha', null, null, ['resource' => 'zz-otro', 'row' => $rowA])) === '', 'b7 con el registro de otro recurso, vacía');
        $check(MarkRegistry::renderRecord('zz-nadie', $template, new MarkContext($site, 'ficha', null, null, ['resource' => 'zz-nadie', 'row' => $rowA])) === '', 'b8 con un recurso que no está registrado, vacía');
        $rowB = $contract->cleanRow(['title' => 'T-B', 'body' => '<u>CUERPO-B</u>', 'note' => 'NOTA-B', 'url' => '/zz/b']);
        $first = MarkRegistry::renderRecord($resource, $template, new MarkContext($site, 'ficha', null, null, $record($rowA)));
        $second = MarkRegistry::renderRecord($resource, $template, new MarkContext($site, 'ficha', null, null, $record($rowB)));
        $check($first === $painted && str_contains($second, '<u>CUERPO-B</u>') && !str_contains($second, 'A<') && !str_contains($second, '-A'), 'b9 dos pintados seguidos con registros distintos no se mezclan', $second);
        echoTerminal(' ');

        //─── 3 · Servida desde el módulo, con el sitio activo ─────────────────────────────────────────────
        echoTerminal('[3/5] Servida desde el módulo: PublicSite::renderRecord()');
        $head = '<meta charset="utf-8"><title>Diseño ZZ</title><meta name="description" content="Desc diseño ZZ"><script src=".pcs/pcs.js"></script>';
        $pageOf = fn (string $extraHead, string $body): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head>{$extraHead}{$head}</head>\n<body>\n{$body}\n</body>\n</html>\n";
        SiteImporter::write("{$view}/" . PublicSite::MANIFEST, '{"name":"' . $site . '","formatVersion":3,"files":{}}');
        SiteImporter::write("{$view}/pages/index.html", $pageOf('', '<p>PORTADA-ZZ</p>'));
        SiteImporter::write("{$view}/pages/ficha.html", $pageOf('<meta name="pcs-record" content="zz-ficha">', '<article class="zz-r" data-pcs-record="zz-ficha"><template><h1>{{title}}</h1><div class="c">{{body}}</div><p>{{note}}</p><a href="{{url}}">ver</a></template></article>'));
        SiteImporter::write("{$view}/pages/rota.html", $pageOf('<meta name="pcs-record" content="zz-rota">', '<article data-pcs-record="zz-rota"><template><p>{{title}}</p></template></article><pcs-zz-rompe></pcs-zz-rompe>'));
        //«mala» compila con un problema (un {{!campo}} del diseñador en un atributo): al servir no se pinta.
        SiteImporter::write("{$view}/pages/mala.html", $pageOf('<meta name="pcs-record" content="zz-mala">', '<article data-pcs-record="zz-mala"><template><img src="assets/{{!body}}.png" alt=""><div>{{body}}</div></template></article>'));
        SiteImporter::write("{$view}/" . PublicSite::RECORDS_FILE, '{"zz-ficha":"ficha","zz-mala":"mala","zz-rota":"rota"}');
        ResourceRegistry::register(new ResourceContract('zz-rota', $fields, fn (int $count): array => []));
        ResourceRegistry::register(new ResourceContract('zz-mala', $fields, fn (int $count): array => []));

        //Una marca que cierra los búferes de la página: su vista falla al pintarse, también recién compilada.
        MarkRegistry::register('pcs-zz-rompe', function (): string {
            foreach (['imported_assets', 'as_modules_assets', 'global_requireds_assets'] as $name) {
                set_config($name, ['zz' => ['zz-rompe']]);
            }
            ob_end_clean();
            ob_end_clean();
            return 'ZZ-ROTA';
        });

        $renderer = new SiteRenderer($site);
        $fichaFile = $renderer->compiled(Compiler::KIND_PAGE, 'ficha')['file'] ?? '';
        $fichaText = CompiledView::describe(CompiledView::read($fichaFile)['pieces'] ?? []);
        $rotaFile = $renderer->compiled(Compiler::KIND_PAGE, 'rota')['file'] ?? '';
        $check($fichaFile !== '' && $rotaFile !== '' && str_contains($fichaText, "«record 'zz-ficha', ") && !str_contains($fichaText, '<template>'), 'c0 la vista compilada de la ficha lleva la operación record y no conserva el <template>');

        set_config(PublicSite::CONFIG_KEY, '');
        $check(PublicSite::renderRecord($resource, ['title' => 'x'], new ResponseRoute()) === null, 'c1 sin sitio activo, renderRecord() devuelve null');
        set_config(PublicSite::CONFIG_KEY, $site);
        $check(PublicSite::recordPages($site) === ['zz-ficha' => 'ficha', 'zz-mala' => 'mala', 'zz-rota' => 'rota'] && PublicSite::renderRecord('zz-sin-ficha', ['title' => 'x'], new ResponseRoute()) === null, 'c2 records.json se lee; un recurso sin ficha da null');
        SiteImporter::write("{$view}/" . PublicSite::RECORDS_FILE, '{"zz-ficha":');
        $broken = PublicSite::recordPages($site);
        SiteImporter::write("{$view}/" . PublicSite::RECORDS_FILE, '{"zz-ficha":"ficha","zz-mala":"mala","zz-rota":"rota"}');
        $check($broken === [] && PublicSite::recordPages('zz-jtl-no-existe') === [], 'c3 records.json roto o ausente: ninguna ficha');

        $controller = (string) file_get_contents(basepath('app/controller/PublicAreaController.php'));
        $registrable = PublicSite::registrablePages(PublicSite::servablePages($site), '', []);
        $check(PublicSite::servablePages($site) === ['index'] && PublicSite::servePage('mala', new ResponseRoute()) === null && $registrable['pages'] === [] && PublicSite::servePage('ficha', new ResponseRoute()) === null && PublicSite::servePage('rota', new ResponseRoute()) === null, 'c4 la ficha no se sirve suelta: fuera de las páginas servibles y servePage() da null', (string) json_encode([PublicSite::servablePages($site), $registrable]));
        $check(str_contains($controller, 'PublicSite::registrablePages($site !== null ? PublicSite::servablePages($site)') && str_contains($controller, 'return PublicSite::servePage($page, $res);'), 'c5 las rutas del sitio salen de servablePages() y publicSitePage() es servePage(): la ficha no recibe ruta');

        PublicSite::resetGlobals();
        set_title('ZZ título del módulo');
        $responseA = PublicSite::renderRecord($resource, ['title' => '<b>T-A</b>', 'body' => '<em>CUERPO-A</em>', 'note' => 'NOTA-A', 'url' => '/zz/a', 'extra' => 'FUERA-ZZ'], new ResponseRoute());
        $htmlA = $responseA !== null ? (string) $responseA->getBody() : '';
        $check(str_contains($htmlA, '<article class="zz-r" data-pcs-record="zz-ficha"><h1>&lt;b&gt;T-A&lt;/b&gt;</h1><div class="c"><em>CUERPO-A</em></div><p>NOTA-A</p><a href="/zz/a">ver</a></article>') && !str_contains($htmlA, 'FUERA-ZZ'), 'c6 la ficha servida: el contenedor con la fila limpia, el html sin escapar y el texto escapado', substr($htmlA, (int) strpos($htmlA, '<article'), 300));
        $check(str_contains($htmlA, 'ZZ título del módulo') && !str_contains($htmlA, 'Diseño ZZ') && !str_contains($htmlA, 'Desc diseño ZZ') && get_config('title') === 'ZZ título del módulo', 'c7 el título y las metas son los del módulo: los del diseñador no se pintan', (string) strstr($htmlA, '</head>', true));
        PublicSite::excludeGlobals('seo');
        $responseSeo = PublicSite::renderRecord($resource, ['title' => 'T-S'], new ResponseRoute());
        $htmlSeo = $responseSeo !== null ? (string) $responseSeo->getBody() : '';
        $check(str_contains($htmlSeo, 'ZZ título del módulo') && !str_contains($htmlSeo, 'Diseño ZZ') && !str_contains($htmlSeo, 'Desc diseño ZZ') && PublicSite::isGlobalExcluded('seo'), 'c8 también con excludeGlobals(\'seo\'), y la exclusión sigue puesta después', (string) strstr($htmlSeo, '</head>', true));
        PublicSite::resetGlobals();
        $responseB = PublicSite::renderRecord($resource, ['title' => 'T-B', 'body' => '<u>CUERPO-B</u>'], new ResponseRoute());
        $htmlB = $responseB !== null ? (string) $responseB->getBody() : '';
        $check(str_contains($htmlB, '<u>CUERPO-B</u>') && !str_contains($htmlB, 'CUERPO-A') && !str_contains($htmlB, 'T-A') && !str_contains($htmlB, 'NOTA-A'), 'c9 dos fichas servidas seguidas no se mezclan');
        //La canónica de una ficha pedida sin la barra final de su dirección; la de otro servidor con el mismo camino no vale.
        $request = array_intersect_key($_SERVER, ['HTTP_HOST' => 1, 'REQUEST_URI' => 1]);
        $metas = new \ReflectionClass(MetaTags::class);
        $state = $metas->getStaticProperties();
        $own = baseurl('zz/a');
        $parts = (array) parse_url($own);
        $canonicals = [];
        foreach (['propia' => "{$own}/", 'ajena' => 'https://otro.test' . ($parts['path'] ?? '') . '/', 'ajena sin esquema' => '//otro.test' . ($parts['path'] ?? '') . '/', 'esquema raro' => 'javascript:/' . ($parts['path'] ?? '') . '/', 'otro camino' => "{$own}-b/"] as $case => $url) {
            $_SERVER['HTTP_HOST'] = (string) ($parts['host'] ?? '');
            $_SERVER['REQUEST_URI'] = (string) ($parts['path'] ?? '');
            $metas->setStaticPropertyValue('url', null);
            $html = (string) PublicSite::renderRecord($resource, ['title' => 'T-C', 'url' => $url], new ResponseRoute())?->getBody();
            $canonicals[$case] = [preg_match("/rel='canonical' href='([^'?]*)/", $html, $one) === 1 ? $one[1] : '', preg_match("/og:url' content='([^'?]*)/", $html, $two) === 1 ? $two[1] : ''];
        }
        unset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI']);
        $_SERVER = $request + $_SERVER;
        foreach ($state as $name => $value) {
            $metas->setStaticPropertyValue($name, $value);
        }
        $check($canonicals === ['propia' => ["{$own}/", "{$own}/"]] + array_fill_keys(array_keys($canonicals), [$own, $own]), 'c9b la canónica y og:url de la ficha llevan la barra final de su dirección; con la de otro servidor, otro esquema u otro camino, la de la petición', (string) json_encode($canonicals));
        $assetsBefore = [get_config('global_assets'), get_config('custom_assets')];
        $broken = PublicSite::renderRecord('zz-rota', ['title' => 'x'], new ResponseRoute());
        $check($broken === null && [get_config('global_assets'), get_config('custom_assets')] === $assetsBefore, 'c10 si la vista de la ficha falla al pintarse: null y los estáticos como estaban (el módulo pinta lo suyo)');
        $malaMeta = $renderer->compiled(Compiler::KIND_PAGE, 'mala')['meta'] ?? [];
        $logDirectory = rtrim(defined('LOG_ERRORS_PATH') ? (string) LOG_ERRORS_PATH : basepath('app/logs'), '/');
        $malaNotice = "Sitio público «{$site}»: la ficha «mala» tiene";
        $noticeCount = fn (string $file): int => substr_count((string) @file_get_contents("{$logDirectory}/{$file}"), $malaNotice);
        //Dos visitas desde la misma línea, como el controlador: la firma del registro único lleva la traza.
        $visits = [];
        foreach ([1, 2] as $visit) {
            $visits[] = PublicSite::renderRecord('zz-mala', ['title' => 'x', 'body' => '<p>" onerror="zz()</p>'], new ResponseRoute());
        }
        $mala = $visits[0];
        $check($visits[1] === null && $noticeCount('error.unique.message.log') === 1 && $noticeCount('error.plain.log') === 0, 'c11b la ficha con problemas avisa UNA vez en el registro de errores (el único), no en cada visita', (string) json_encode([$noticeCount('error.unique.message.log'), $noticeCount('error.plain.log'), $logDirectory]));
        $check(($malaMeta['problems'] ?? 0) > 0 && $mala === null && [get_config('global_assets'), get_config('custom_assets')] === $assetsBefore, 'c11 una ficha que compila con problemas no se pinta al servir (falla cerrado, como la importación): null y los estáticos como estaban', (string) json_encode($malaMeta));
        $check(PublicSite::hasRecordPage($resource) && !PublicSite::hasRecordPage('zz-sin-ficha'), 'c12 hasRecordPage(): el sitio activo trae la ficha del recurso, o no');
        set_config(PublicSite::CONFIG_KEY, '');
        $check(!PublicSite::hasRecordPage($resource), 'c13 sin sitio activo, hasRecordPage() es false (el módulo no monta la fila)');
        set_config(PublicSite::CONFIG_KEY, $site);
        echoTerminal(' ');

        //Una vista guardada que se lee bien y no se puede pintar: se compila otra vez, una sola, y se sirve.
        $tampered = CompiledView::write(['ZZ-TOCADA', ['zz-inventada']], '', ['title' => 'ZZ tocado', 'css' => ['zz/tocado.css']]);
        $before = SiteRenderer::compilations();
        SiteImporter::write($fichaFile, $tampered);
        $cured = PublicSite::renderRecord($resource, ['title' => 'T-C'], new ResponseRoute());
        $check(str_contains((string) $cured?->getBody(), '<h1>T-C</h1>') && SiteRenderer::compilations() === $before + 1 && CompiledView::read($fichaFile) !== null && file_get_contents($fichaFile) !== $tampered, 'c14 una ficha con su vista guardada manipulada se rehace y se sirve en la misma petición', substr((string) $cured?->getBody(), 0, 200));
        $renderer->renderPage('index'); //RETORNO-IGNORADO: deja la vista en la caché
        $indexFile = (new SiteRenderer($site))->compiled(Compiler::KIND_PAGE, 'index')['file'] ?? '';
        SiteImporter::write($indexFile, $tampered);
        $before = SiteRenderer::compilations();
        $served = (string) PublicSite::servePage('index', new ResponseRoute())?->getBody();
        $servedAgain = (string) PublicSite::servePage('index', new ResponseRoute())?->getBody();
        $check(str_contains($served, 'PORTADA-ZZ') && str_contains($servedAgain, 'PORTADA-ZZ') && !str_contains($served, 'TOCADA') && !str_contains($served, 'tocado') && SiteRenderer::compilations() === $before + 1, 'c15 y una página también: con su título y sus estáticos, no los del archivo tocado; la siguiente visita ya no compila', substr($served, 0, 300));
        //Una que falla también recién compilada: servePage() da null y no deja nada suyo puesto.
        SiteImporter::write("{$view}/pages/zz-falla.html", str_replace('</head>', '<link rel="stylesheet" href="assets/zz.css"></head>', $pageOf('', '<p>ZZ-FALLA</p><pcs-zz-rompe></pcs-zz-rompe>')));
        $metaReset();
        set_title('ZZ título del framework');
        $stateOf = fn (): array => [get_config('title'), get_config('global_assets'), get_config('custom_assets'), get_config('imported_assets'), get_config('as_modules_assets'), get_config('global_requireds_assets'), $metaClass->getStaticProperties()];
        $importNames = ['imported_assets', 'as_modules_assets', 'global_requireds_assets'];
        $importsBefore = array_map(fn (string $name): mixed => get_config($name), $importNames);
        foreach ($importNames as $name) {
            set_config($name, ['zz' => ['limpio']]);
        }
        $level = ob_get_level();
        $cleanBefore = $stateOf();
        $firstVisit = PublicSite::servePage('zz-falla', new ResponseRoute());
        $state = $stateOf();
        $metaReset();
        set_title('ZZ título del framework');
        $clean = $stateOf();
        $before = SiteRenderer::compilations();
        $fallaFile = (string) current(glob("{$cache}/page-zz-falla-*") ?: ['']);
        $fileState = fn (): array => [fileinode($fallaFile), sha1_file($fallaFile)];
        $fallaEntries = fn (): int => substr_count((string) @file_get_contents("{$logDirectory}/error.plain.log"), "Sitio público «{$site}», página «zz-falla»");
        clearstatcache();
        $fileBefore = $fileState();
        $entriesBefore = $fallaEntries();
        $secondVisit = PublicSite::servePage('zz-falla', new ResponseRoute());
        clearstatcache();
        $check($firstVisit === null && $secondVisit === null && SiteRenderer::compilations() === $before + 1 && $state === $clean && $state === $cleanBefore && $stateOf() === $clean && ob_get_level() === $level, 'c16 si también falla recién compilada, servePage() da null con el título, las metas, los estáticos y los búferes como estaban: el controlador sirve la del framework, o su 404', (string) json_encode([$firstVisit === null, $secondVisit === null, SiteRenderer::compilations() - $before, $state === $clean, $stateOf() === $clean, ob_get_level() - $level]));

        foreach ($importNames as $index => $name) {
            set_config($name, $importsBefore[$index]);
        }
        $check($fileState() === $fileBefore && $fallaEntries() === $entriesBefore + 1, 'c17 y como sale igual no se reescribe ni se pinta otra vez: una entrada por visita', (string) json_encode([$fallaEntries() - $entriesBefore, $fileState() === $fileBefore]));
        //El menú: una parte guardada que se lee bien y no se puede pintar, con otros estáticos en sus metadatos.
        SiteImporter::write("{$view}/parts/zz-menu.html", '<link rel="stylesheet" href="../assets/zz-menu.css"><nav>MENU-ZZ</nav>');
        SiteImporter::write("{$view}/pages/zz-con-menu.html", $pageOf('', '<pcs-part name="zz-menu"></pcs-part><p>CON-MENU</p>'));
        $menuFile = (new SiteRenderer($site))->compiled(Compiler::KIND_PART, 'zz-menu')['file'] ?? '';
        $menuGood = (string) PublicSite::servePage('zz-con-menu', new ResponseRoute())?->getBody();
        SiteImporter::write($menuFile, $tampered);
        $before = SiteRenderer::compilations();
        $menuCured = (string) PublicSite::servePage('zz-con-menu', new ResponseRoute())?->getBody();
        $menuAgain = (string) PublicSite::servePage('zz-con-menu', new ResponseRoute())?->getBody();
        $check(str_contains($menuGood, 'MENU-ZZ') && str_contains($menuGood, "statics/{$site}/zz-menu.css") && $menuCured === $menuGood && $menuAgain === $menuGood && SiteRenderer::compilations() === $before + 1, 'c18 una parte guardada que no se puede pintar se rehace en la misma visita, y la página lleva sus estáticos y no los del archivo tocado', (string) json_encode([str_contains($menuCured, 'MENU-ZZ'), str_contains($menuCured, 'zz-menu.css'), str_contains($menuCured, 'tocado'), SiteRenderer::compilations() - $before]));

        //─── 4 · Lo que no cambia para una página que no es ficha ─────────────────────────────────────────
        echoTerminal('[4/5] Una página que no es ficha se sirve como antes');
        set_title('ZZ título previo');
        $index = PublicSite::servePage('index', new ResponseRoute());
        $indexHtml = $index !== null ? (string) $index->getBody() : '';
        $check(str_contains($indexHtml, 'PORTADA-ZZ') && get_config('title') === __(PublicSite::langGroup($site), 'Diseño ZZ'), 'd1 servePage() de una página normal pinta y pone el título del diseñador, como hacía publicSitePage()', (string) json_encode(get_config('title')));
        set_config('title_app', 'ZZ Sitio');
        $metaReset();
        $served = PublicSite::servePage('index', new ResponseRoute());
        $titleOf = fn (string $html): string => (string) preg_replace('/^.*?(<title>[^<]*<\/title>).*$/s', '$1', $html);
        $designTitle = '<title>' . htmlspecialchars(__(PublicSite::langGroup($site), 'Diseño ZZ'), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '</title>';
        $check($titleOf($served !== null ? (string) $served->getBody() : '') === $designTitle, 'd2 DISCRIMINANTE: el <title> de una página del diseño sale tal cual, sin « - title_app» (H747)', $titleOf($served !== null ? (string) $served->getBody() : ''));
        $metaReset();
        set_title('ZZ vista normal');
        $check($titleOf(MetaTags::getMetaTagsGeneric()) === '<title>ZZ vista normal - ZZ Sitio</title>', 'd3 una vista que no es del sitio por marcas sigue con su sufijo', $titleOf(MetaTags::getMetaTagsGeneric()));
        echoTerminal(' ');

        //─── 5 · «#x» en la ficha ─────────────────────────────────────────────────────────────────────────
        echoTerminal('[5/5] En la ficha, un enlace «#x» se queda en el registro');
        SiteImporter::write("{$view}/parts/menu.html", '<nav><a class="zz-part" href="#menu">M</a></nav>');
        $anchors = '<a class="zz-page" href="#content">S</a><pcs-part name="menu"></pcs-part>';
        SiteImporter::write("{$view}/pages/index.html", $pageOf('', $anchors));
        SiteImporter::write("{$view}/pages/anclas.html", $pageOf('<meta name="pcs-record" content="zz-anclas">', $anchors . '<article data-pcs-record="zz-anclas"><template><a class="zz-mold" href="#mold">{{title}}</a><div>{{body}}</div></template></article>'));
        SiteImporter::write("{$view}/" . PublicSite::RECORDS_FILE, '{"zz-anclas":"anclas"}');
        ResourceRegistry::register(new ResourceContract('zz-anclas', $fields, fn (int $count): array => []));
        $hrefs = function (?string $html): array {
            $found = preg_match_all('/<a class="zz-(page|part|mold)" href="([^"]*)">/', (string) $html, $matches) > 0 ? array_combine($matches[1], $matches[2]) : [];
            ksort($found);
            return $found;
        };
        $all = fn (string $url): array => ['mold' => "{$url}#mold", 'page' => "{$url}#content", 'part' => "{$url}#menu"];
        $open = function (string $request, array $row): ?string {
            $_SERVER['HTTP_HOST'] = 'zz.test';
            $_SERVER['REQUEST_URI'] = $request;
            $response = PublicSite::renderRecord('zz-anclas', ['title' => 'T'] + $row, new ResponseRoute());
            return $response !== null ? (string) $response->getBody() : null;
        };
        $here = '/sub/noticias/abierta?zz=1&b=2';
        $hereOut = 'http://zz.test/sub/noticias/abierta?zz=1&amp;b=2';
        $appURL->setValue($config, 'http://zz.test/sub/');
        $got = $hrefs($open($here, ['url' => 'http://zz.test/sub/noticias/una']));
        $check($got === $all('http://zz.test/sub/noticias/una'), 'e1 en una subcarpeta, «#x» va a la dirección del registro: en la página, en una parte y en el molde', (string) json_encode($got));
        $got = $hrefs($open($here, ['url' => '/sub/noticias/una?v=1#zz']));
        $check($got === $all('http://zz.test/sub/noticias/una?v=1'), 'e2 también con la dirección desde la raíz; su propio «#» no se repite', (string) json_encode($got));
        $got = $hrefs($open($here, []));
        $check($got === $all($hereOut), 'e3 un registro sin url: la dirección de la petición, no la portada', (string) json_encode($got));
        $foreign = ['otro sitio' => 'https://otro.test/sub/x', 'sin protocolo' => '//otro.test/sub/x', 'usuario delante' => 'http://zz.test@otro.test/sub/x', 'otro puerto' => 'http://zz.test:81/sub/x', 'otro esquema' => 'javascript:zz()', 'fuera de la carpeta' => '/otra/x', 'carpeta parecida' => '/subir/x', 'sube' => '/sub/../x', 'sube codificado' => '/sub/%2E%2e/x', 'sube con barra inversa' => '/sub/a\\..\\..\\x', 'solo «#»' => '#', 'relativa' => 'noticias/una', 'ilegible' => 'http:///x'];
        foreach ($foreign as $case => $url) {
            $got = $hrefs($open($here, ['url' => $url]));
            $check($got === $all($hereOut), "e4 una url que no es de este sitio ({$case}) no se usa: la de la petición", (string) json_encode($got));
        }
        $html = (string) $open($here, ['url' => '/sub/"><b>zz</b>?q={{!body}}{{title}}\'<i>', 'body' => '<em>CUERPO</em>']);
        $got = $hrefs($html);
        $check($got === $all('http://zz.test/sub/&quot;&gt;&lt;b&gt;zz&lt;/b&gt;?q=%7B%7B!body%7D%7D%7B%7Btitle%7D%7D&#039;&lt;i&gt;') && !str_contains($html, '<b>zz') && substr_count($html, '<em>CUERPO</em>') === 1, 'e5 la dirección del registro sale escapada y un {{campo}} dentro de ella no se rellena', (string) json_encode($got));
        $html = (string) $open('/sub/x"><b>zz</b>?q={{!body}}', ['body' => '<em>CUERPO</em>']);
        $got = $hrefs($html);
        $check($got === $all('http://zz.test/sub/x&quot;&gt;&lt;b&gt;zz&lt;/b&gt;?q=%7B%7B!body%7D%7D') && !str_contains($html, '<b>zz') && substr_count($html, '<em>CUERPO</em>') === 1, 'e6 y la de la petición, igual', (string) json_encode($got));
        $appURL->setValue($config, 'http://zz.test/');
        $got = $hrefs($open('/abierta', []));
        $check($got === $all('http://zz.test/abierta'), 'e3b y con la aplicación en la raíz del servidor, tampoco la portada', (string) json_encode($got));
        $got = $hrefs($open('//otro.test/x', []));
        $check($got === $all('http://zz.test//otro.test/x'), 'e7 una petición que empieza por «//» conserva el servidor propio', (string) json_encode($got));
        $got = $hrefs($open('/abierta', ['url' => 'https://ZZ.test/una']));
        $check($got === $all('http://zz.test/una'), 'e8 en la raíz del servidor, la del registro con el origen de la aplicación', (string) json_encode($got));
        $appURL->setValue($config, $appURLSaved);
        $_SERVER = $serverSaved;
        $index = PublicSite::servePage('index', new ResponseRoute());
        $indexURL = escape_html(PublicSite::pageURL('index'));
        $got = $hrefs($index !== null ? (string) $index->getBody() : '');
        $check($indexURL !== '' && $got === ['page' => "{$indexURL}#content", 'part' => "{$indexURL}#menu"], 'e9 en una página que no es ficha, «#x» sigue yendo a la dirección de la página', (string) json_encode($got));
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        $appURL->setValue($config, $appURLSaved);
        $_SERVER = $serverSaved;
        foreach ($savedConfig as $name => $value) {
            set_config($name, $value);
        }
        foreach ($metaSaved as $name => $value) {
            $metaClass->setStaticPropertyValue($name, $value);
        }
        PublicSite::resetGlobals();
        ResourceRegistry::swapForTesting($previousResources);
        //RETORNO-IGNORADO: devuelve las de la prueba; aquí se reponen las que había.
        MarkRegistry::swapForTesting($previousMarks);
        $left = SiteImporter::removeTree($view) + SiteImporter::removeTree($cache);
        $check($left === 0 && !file_exists($view) && !file_exists($cache) && get_config(PublicSite::CONFIG_KEY) === $savedConfig['public_site'], 'z1 la vista, la caché y la configuración de la prueba quedan como estaban', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La ficha de un registro (data-pcs-record): fila limpia, HTML solo por {{!campo}}, SEO del módulo y sin ruta propia.')->setEffects([CliActions::EFFECT_NONE])->register();
