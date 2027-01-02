<?php

//Las dos órdenes de Node del paquete del diseñador (kit/tools/): sus códigos de salida y lo que miden. Los sitios son de juguete,
//en un temporal que se retira. Sin Node 22 o sin navegador se dice qué se omite; lo demás corre igual.
//@areas nucleo

use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\TraceScanner;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/public-site-tools', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteTools] site-census.mjs y site-compare.mjs\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $skipped = 0;
    $check = function (bool $condition, string $name, mixed $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            $text = is_string($detail) ? $detail : (string) json_encode($detail, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($text !== '' ? ' — ' . mb_substr($text, 0, 2500) : ''));
        }
    };
    $skip = function (string $what, string $reason) use (&$skipped): void {
        $skipped++;
        echoTerminal("   \e[33m[OMITIDA]\e[39m {$what}: {$reason}");
    };

    $tools = DesignerKit::KIT_DIRECTORY . '/tools';
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-public-site-tools-' . getmypid() . '-' . bin2hex(random_bytes(3));
    //El temporal de las herramientas, propio: lo que quede aquí lo dejaron ellas.
    $temporary = "{$root}/tmp";
    $write = fn (string $file, string $content) => SiteImporter::write($file, $content);
    $entries = fn (string $directory): array => is_dir($directory) ? array_values(array_diff(scandir($directory) ?: [], ['.', '..'])) : [];
    $inPath = function (array $names): ?string {
        foreach (array_filter(explode(\PATH_SEPARATOR, (string) getenv('PATH'))) as $directory) {
            foreach ($names as $name) {
                if (@is_file("{$directory}/{$name}") && @is_executable("{$directory}/{$name}")) {
                    return "{$directory}/{$name}";
                }
            }
        }
        return null;
    };
    /** @var resource[] $processes */
    $processes = [];
    $start = function (array $command, array $environment = []) use (&$processes, $temporary, $root): mixed {
        $log = "{$root}/out-" . bin2hex(random_bytes(4)) . '.txt';
        $base = array_filter(['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME'), 'CHROME' => (string) getenv('CHROME'), 'TMPDIR' => $temporary, 'LANG' => 'C.UTF-8'], fn (string $value): bool => $value !== '');
        $process = proc_open(array_values(array_map('strval', $command)), [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, array_filter($environment + $base, fn (?string $value): bool => $value !== null));
        if (!is_resource($process)) {
            throw new \RuntimeException('no se pudo lanzar ' . implode(' ', $command));
        }
        $processes[$log] = $process;
        return $log;
    };
    //Espera a que termine; pasado el plazo lo para (SIGTERM: así la herramienta cierra su navegador).
    $finish = function (string $log, int $seconds = 180) use (&$processes): array {
        $process = $processes[$log];
        $until = microtime(true) + $seconds;
        $code = null;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $until) {
                proc_terminate($process);
                $until = microtime(true) + 15;
                $code = 'plazo agotado';
            }
            usleep(50000);
        }
        unset($processes[$log]);
        //RETORNO-IGNORADO: el código de salida ya se leyó con proc_get_status().
        proc_close($process);
        return ['code' => $code ?? $status['exitcode'], 'output' => (string) file_get_contents($log)];
    };
    //Los procesos que llevan el temporal de esta corrida en su orden: el navegador de la herramienta.
    $browsers = function () use ($temporary): array {
        $found = [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            if (str_contains((string) @file_get_contents($file), "{$temporary}/pcs-")) {
                $found[] = basename(dirname($file));
            }
        }
        return $found;
    };

    try {
        SiteImporter::ensureDirectory($temporary);

        //─── e · Los archivos ────────────────────────────────────────────────────────────────────────────
        echoTerminal('[e] Lo que viaja');
        $sources = [];
        foreach (['site-census.mjs', 'site-compare.mjs'] as $tool) {
            $sources[$tool] = (string) @file_get_contents("{$tools}/{$tool}");
            SiteImporter::copyFile("{$tools}/{$tool}", "{$root}/scan/tools/{$tool}");
        }
        $imports = [];
        foreach ($sources as $source) {
            //RETORNO-IGNORADO: se miran las coincidencias.
            preg_match_all('/^import\b.*?\bfrom\s+[\'"]([^\'"]+)[\'"]|\bimport\(\s*[\'"]([^\'"]+)/m', $source, $matches);
            array_push($imports, ...array_filter(array_merge($matches[1], $matches[2])));
        }
        $check(count($imports) >= 5 && array_filter($imports, fn (string $module): bool => !str_starts_with($module, 'node:')) === [], 'e1 solo usan módulos de Node: nada que instalar', $imports);
        $scan = TraceScanner::scan("{$root}/scan", []);
        $check($scan['clean'], 'e2 no llevan rastro de la metodología del proyecto, tampoco sin la exención de `protected`', $scan['findings']);
        $check(!str_contains($sources['site-compare.mjs'], "'--ignore-certificate-errors"), 'e3 el navegador no se abre con --ignore-certificate-errors, que valdría también para el lado remoto');

        $settings = json_decode((string) @file_get_contents(DesignerKit::KIT_DIRECTORY . '/agent-settings/settings.json'), true);
        $check(in_array('Edit(/tools/**)', $settings['permissions']['deny'] ?? [], true), 'e4 el agente del diseñador no puede cambiarlas');

        $node = $inPath(['node', 'node.exe']);
        $version = $node !== null ? trim((string) shell_exec(escapeshellarg($node) . ' --version 2>/dev/null')) : '';
        if ($node === null || (int) ltrim($version, 'v') < 22) {
            $skip('todo lo que ejecuta las herramientas', $node === null ? 'no hay node en el PATH' : "node es {$version}, y piden 22");
        } else {
            $run = fn (string $tool, array $arguments = [], array $environment = [], array $flags = []): array => $finish($start([$node, ...$flags, "{$tools}/{$tool}.mjs", ...$arguments], $environment));
            $isTwo = fn (array $result, string $says): bool => $result['code'] === 2 && str_contains($result['output'], 'NO SE PUDO MEDIR') && str_contains($result['output'], $says);
            //Un Node que dice ser el 20.
            $oldNode = "{$root}/old-node.cjs";
            $write($oldNode, "Object.defineProperty(process, 'versions', { value: { ...process.versions, node: '20.19.0' } })\n");

            //─── Los sitios de juguete ───────────────────────────────────────────────────────────────────
            $rules = ['formatVersion' => 4, 'lists' => ['item' => 'data-pcs-item', 'empty' => 'data-pcs-empty', 'more' => 'data-pcs-more', 'loading' => 'data-pcs-loading', 'error' => 'data-pcs-error', 'search' => 'data-pcs-search', 'searchInput' => 'q', 'filter' => 'data-pcs-filter', 'options' => 'data-pcs-options', 'url' => 'data-pcs-url'], 'handledAttributes' => ['data-zz-']];
            //Una lista mínima con los atributos y los avisos del kit; data-break dice qué hace mal.
            $listScript = <<<'JS'
                document.addEventListener('DOMContentLoaded', function () {
                	var list = document.getElementById('rows')
                	var broken = (document.body.getAttribute('data-break') || '').split(' ')
                	var more = document.querySelector('[data-pcs-more]')
                	var paint = function (count, reset, error, empty) {
                		setTimeout(function () {
                			if (reset) Array.from(list.children).forEach(function (row) { if (row.hasAttribute('data-pcs-item')) row.remove() })
                			for (var i = 0; i < count; i++) list.insertAdjacentHTML('beforeend', '<li data-pcs-item><a class="row" href="other.html">Fila</a></li>')
                			if (empty) list.insertAdjacentHTML('beforeend', '<li data-pcs-item class="empty">Nada</li>')
                			list.dispatchEvent(new CustomEvent('pcs:loaded', { bubbles: true, detail: { nodes: [], count: count, final: false, error: error } }))
                		}, 20)
                	}
                	more.addEventListener('click', function () { paint(broken.includes('more') ? 0 : 2, false, broken.includes('more-error'), false) })
                	document.querySelector('[name=q]').addEventListener('input', function (event) {
                		if (broken.includes('sends')) {
                			event.target.form.submit()
                			event.target.form.requestSubmit()
                			fetch('/sent-by-fetch', { method: 'POST' }).catch(function () { })
                			location.href = '/gone.html'
                		}
                		if (event.target.value && !broken.includes('search')) paint(0, true, false, !broken.includes('empty'))
                		else paint(2, true, false, false)
                	})
                	document.querySelectorAll('[data-pcs-filter]').forEach(function (control) {
                		control.addEventListener(control.localName === 'button' ? 'click' : 'change', function () {
                			if (broken.includes('mute')) return
                			paint(1, true, broken.includes('filter') && control.value !== '', false)
                		})
                	})
                })
                JS;
            $index = <<<'HTML'
                <!DOCTYPE html>
                <html lang="es"><head><meta charset="utf-8"><title>Portada</title><script src="assets/lists.js"></script></head>
                <body>
                <pcs-part name="menu"></pcs-part>
                <form data-pcs-search="rows" action="/sent-by-form"><input name="q" placeholder="Buscar">
                <select name="category" data-pcs-filter="rows"><option value="">Todas</option><option value="1">Una</option></select>
                <button type="submit" class="send">Enviar</button><button type="reset" class="clear">Quitar</button></form>
                <button type="button" name="kind" value="" data-pcs-filter="rows" aria-pressed="true">Todos</button>
                <button type="button" name="kind" value="a" data-pcs-filter="rows">Tipo A</button>
                <ul id="rows" data-pcs-list="zz-items" data-pcs-url><li data-pcs-item><a class="row" href="other.html">Fila</a></li></ul>
                <p data-pcs-loading="rows" hidden>Espera</p>
                <button type="button" class="more" data-pcs-more="rows">Cargar más</button>
                <a href="other.html" class="go">Otra</a> <a href="https://externo.invalid/">Fuera</a> <a href="documentos/uno/">Servido</a>
                </body></html>
                HTML;
            $other = "<!DOCTYPE html>\n<html lang=\"es\"><head><meta charset=\"utf-8\"><title>Otra</title></head><body><a href=\"index.html\">Portada</a><article data-pcs-record=\"zz-items\"><template><h1>{{title}}</h1></template></article></body></html>\n";
            $dataFile = fn (array $filters, string $end = ";\n"): string => "window.PCS_DATA = window.PCS_DATA || {};\nwindow.PCS_DATA[\"zz-items\"] = " . json_encode(['fields' => ['title' => ['type' => 'text']], 'items' => [['title' => 'https://zz.invalid/}//x']]] + $filters, \JSON_UNESCAPED_SLASHES) . $end;
            $bothFilters = ['filters' => ['category' => ['field' => 'title'], 'kind' => ['field' => 'title']]];
            $makeSite = function (string $name, array $changes = [], array $extra = []) use ($root, $write, $rules, $listScript, $index, $other, $dataFile, $bothFilters): string {
                $site = "{$root}/{$name}/site";
                $write("{$site}/index.html", strtr($index, $changes));
                $write("{$site}/other.html", $other);
                $write("{$site}/parts/menu.html", "<nav><a href=\"other.html\">Menú</a></nav>\n");
                $write("{$site}/assets/lists.js", $listScript);
                $write("{$site}/.pcs/rules.json", (string) json_encode($rules));
                $write("{$site}/data/zz-items.js", $dataFile($bothFilters));
                $write("{$root}/{$name}/pcs.json", (string) json_encode(['name' => $name, 'served' => ['documentos/']]));
                foreach ($extra as $file => $content) {
                    $write("{$site}/{$file}", $content);
                }
                return $site;
            };
            $good = $makeSite('good');

            //─── c · El censo ────────────────────────────────────────────────────────────────────────────
            echoTerminal('[c] site-census.mjs');
            $census = $run('site-census', [$good]);
            $check($census['code'] === 0 && str_contains($census['output'], '· FALSO 0 ·'), 'c1 un sitio sin nada falso: 0', $census);
            $json = $run('site-census', [$good, '--json']);
            $data = json_decode($json['output'], true);
            $rowsOf = fn (mixed $data, string $page): string => implode("\n", array_map(fn (array $row): string => "{$row['state']} {$row['tag']} {$row['text']}: {$row['why']}", array_values(array_filter(is_array($data) ? $data['pages'] : [], fn (array $p): bool => $p['page'] === $page))[0]['rows'] ?? []));
            $rows = $rowsOf($data, 'index.html');
            $says = fn (string $text, string ...$expected): array => array_values(array_filter($expected, fn (string $line): bool => !str_contains($text, $line)));
            $missing = $says($rows, 'FUNCIONA select category: filtro «category» de la lista #rows', 'FUNCIONA button Tipo A: filtro «kind» de la lista #rows', 'FUNCIONA button Cargar más: «Cargar más» de la lista #rows', 'FUNCIONA p (sin texto): aviso de espera de la lista #rows', 'con sus filtros en la dirección', 'PENDIENTE a Servido: lo sirve el proyecto (documentos/)', 'FUNCIONA button Enviar: aplica la búsqueda', 'FUNCIONA button Quitar: vacía el formulario');
            $check($json['code'] === 0 && $missing === [] && str_contains($rowsOf($data, 'other.html'), 'FUNCIONA article (sin texto): ficha de «zz-items»'), 'c2 con --json: los filtros, la ficha, los avisos y lo que sirve el proyecto', [$missing, $rows]);
            $fakes = $makeSite('fakes', ['<select name="category"' => '<select', 'name="kind" value="a" data-pcs-filter="rows"' => 'name="kind" value="a" data-pcs-filter="no-esta"', '<a href="other.html" class="go"' => '<a href="#" class="go"']);
            $fake = $run('site-census', [$fakes]);
            $check($fake['code'] === 1 && $says($fake['output'], 'sin name: no dice qué filtra', 'filtro «kind» de la lista #no-esta, que no está en la página', 'href «#» sin manejador', '· FALSO 3 ·') === [], 'c3 DISCRIMINANTE: un filtro sin name, uno de una lista que no está y un enlace a «#»: 1', $fake);
            $oldRules = $rules;
            unset($oldRules['lists']['filter'], $oldRules['lists']['options'], $oldRules['lists']['url']);
            $oldKit = $run('site-census', [$makeSite('old-kit', [], ['assets/lists.js' => "//\n", '.pcs/rules.json' => (string) json_encode(['formatVersion' => 3] + $oldRules)])]);
            $check($oldKit['code'] === 1 && str_contains($oldKit['output'], 'botón sin manejador conocido') && !str_contains($oldKit['output'], 'filtro «'), 'c4 DISCRIMINANTE: con unas reglas que no traen los filtros, un botón de filtrar no hace nada: FALSO', $oldKit);

            //Las marcas por atributo, con la forma que traen en las reglas y una del proyecto.
            $markRules = $rules + ['attributeMarks' => ['notOn' => ['img', 'input', 'template']], 'marks' => [
                'pcs-link' => ['attributes' => ['page' => [], 'anchor' => []], 'attribute' => ['on' => ['a'], 'value' => 'page']],
                'pcs-form' => ['attributes' => ['action' => []], 'attribute' => ['on' => ['form'], 'value' => 'action']],
                'pcs-image' => ['attributes' => ['brand' => ['values' => ['logo', 'partners']]], 'attribute' => ['on' => ['img'], 'value' => 'brand']],
                'pcs-text' => ['attributes' => ['key' => []], 'attribute' => ['on' => '*', 'value' => 'key', 'keep' => true]],
                'zz-map' => ['attributes' => ['place' => []], 'attribute' => ['on' => ['div', 'button'], 'value' => 'place']],
            ]];
            $marks = <<<'HTML'
                <a href="#" data-pcs-link="other" data-pcs-anchor="x">Marca buena</a> <a href="other.html" data-pcs-link="no-esta">Marca rota</a>
                <form data-pcs-form="contact"><input name="mail"><button>Mandar</button></form>
                <img src="no-esta.svg" data-pcs-image="logo"><img src="no-esta.svg" alt="Marca de imagen rota" data-pcs-image="logotipo">
                <button type="button" data-zz-map="a">Mapa</button><div data-zz-map="b"></div>
                <button type="button" data-pcs-text="Pulsa">Solo texto</button><h2 data-pcs-text="Hola">Hola</h2>
                <button type="button" data-pcs-link="other">Mal puesta</button><input name="z" type="hidden" data-pcs-text="Mal">
                </body>
                HTML;
            $marked = $run('site-census', [$makeSite('marked', ['</body>' => $marks], ['.pcs/rules.json' => (string) json_encode($markRules)]), '--json']);
            $rows = $rowsOf(json_decode($marked['output'], true), 'index.html');
            $missing = $says($rows, 'FALSO pcs-link Marca rota: página «no-esta», que no existe', 'FUNCIONA pcs-form (sin texto): formulario del sistema «contact»', 'PENDIENTE input mail: campo de un formulario', 'PENDIENTE button Mandar: envía un formulario', 'FALSO pcs-image Marca de imagen rota: data-pcs-image="logotipo", que no existe: vale logo, partners', 'FUNCIONA zz-map Mapa: marca «zz-map»', 'FUNCIONA zz-map (sin texto): marca «zz-map»', 'FALSO button Solo texto: botón sin manejador conocido', 'FALSO button Mal puesta: data-pcs-link no hace nada en un <button>: va en <a>', 'FALSO input z: data-pcs-text no hace nada en un <input>');
            $check($marked['code'] === 1 && $missing === [] && !str_contains($rows, 'Marca buena') && !str_contains($rows, 'Hola') && !str_contains($rows, 'sin alt') && substr_count($rows, 'FALSO') === 5, 'c4b DISCRIMINANTE: las marcas por atributo cuentan como la marca: el destino que no existe y la etiqueta que no es la suya, FALSO', [$missing, $rows]);
            $unmarked = $run('site-census', [$makeSite('unmarked', ['</body>' => $marks]), '--json']);
            $rows = $rowsOf(json_decode($unmarked['output'], true), 'index.html');
            $check($unmarked['code'] === 1 && $says($rows, 'FALSO a Marca buena: href «#» sin manejador', 'FALSO form (sin texto): formulario sin action ni manejador') === [] && !str_contains($rows, 'Marca rota') && !str_contains($rows, 'marca «'), 'c4c DISCRIMINANTE: con unas reglas que no las traen, no hacen nada: cuenta el elemento', $rows);

            $declared = $run('site-census', [$makeSite('declared', [], ['data/zz-items.js' => $dataFile($bothFilters, "; // Generado\r\n// No se edita: //\n\n")])]);
            $undeclared = $run('site-census', [$makeSite('undeclared', [], ['data/zz-items.js' => $dataFile(['filters' => ['category' => ['field' => 'title']]])])]);
            $none = $run('site-census', [$makeSite('no-filters', [], ['data/zz-items.js' => $dataFile([])])]);
            $check($declared['code'] === 0 && str_contains($declared['output'], 'FUNCIONA  | select') && !str_contains($declared['output'], 'no se sabe') && $undeclared['code'] === 1 && $says($undeclared['output'], 'filtro «kind» de la lista #rows: el recurso «zz-items» no lo tiene (tiene category)', '· FALSO 2 ·') === [] && $none['code'] === 1 && $says($none['output'], 'filtro «category» de la lista #rows: el recurso «zz-items» no lo tiene (no tiene ninguno)', '· FALSO 3 ·') === [], 'c4d DISCRIMINANTE: un filtro que el recurso no declara: FALSO; y un comentario al final de los datos no impide leerlos', [$declared, $undeclared, $none]);
            $untyped = $run('site-census', [$makeSite('untyped', ['<button type="button" name="kind" value="a"' => '<button name="kind" value="a"', '<a href="other.html" class="go"' => '<a href="?category=Eventos" class="go"'])]);
            $check($untyped['code'] === 1 && $says($untyped['output'], 'filtro «kind» de la lista #rows en un <button> sin type="button": al pulsarlo enviaría su formulario', 'esta misma página, con otra búsqueda o filtro', '· FALSO 1 ·') === [], 'c4e DISCRIMINANTE: un botón de filtrar sin type="button": FALSO; y un enlace a la misma página con su filtro funciona', $untyped);

            //Las páginas de site/pages/: sus rutas salen de su carpeta, y las de una parte, de site/.
            $deep = <<<'HTML'
                <!DOCTYPE html>
                <html lang="es"><head><meta charset="utf-8"><title>Honda</title><script src="../../../assets/lists.js"></script></head><body>
                <pcs-part name="menu"></pcs-part>
                <a href="../../../index.html" class="up">Subir</a> <a href="../b.html">Hermana</a> <a href="c.html">Ella</a>
                <a href="../../../documentos/uno/">Servido</a> <a href="../../../assets/lists.js">Archivo</a>
                <!--extra-->
                </body></html>
                HTML;
            $flat = "<!DOCTYPE html>\n<title>B</title><a href=\"sub/c.html\">C</a>\n";
            $deepList = str_replace('</body>', '<ul id="rows" data-pcs-list="zz-items"><li data-pcs-item><a href="../../../other.html">Fila</a></li></ul><input name="q"><button type="button" class="more" data-pcs-more="rows">Más</button></body>', $deep);
            $nestedFiles = ['pages/a/b.html' => $flat, 'pages/a/sub/c.html' => $deepList, 'pages/loose.html' => '<a href="#">Suelta</a>', 'pages/.borrador/x.html' => '<a href="#">Oculta</a>'];
            $nested = $makeSite('nested', ['class="go"' => 'class="go" title="x"', '</body>' => '<a href="pages/a/sub/c.html">Honda</a></body>'], $nestedFiles);
            $nestedCensus = $run('site-census', [$nested, '--json']);
            $nestedData = json_decode($nestedCensus['output'], true);
            $byPage = array_column($nestedData['pages'] ?? [], 'linksOk', 'page');
            $deepRows = $rowsOf($nestedData, 'pages/a/sub/c.html');
            $check(array_keys($byPage) === ['index.html', 'other.html', 'pages/a/b.html', 'pages/a/sub/c.html'] && $byPage['pages/a/b.html'] === 1 && $byPage['pages/a/sub/c.html'] === 5 && $says($deepRows, 'PENDIENTE a Servido: lo sirve el proyecto (documentos/)', 'FUNCIONA a Archivo: archivo «lists.js»') === [] && !str_contains($deepRows, 'FALSO a'), 'c4f DISCRIMINANTE: las páginas de site/pages/, con sus rutas desde su carpeta y las de una parte desde site/', [$nestedCensus['code'], $byPage, $deepRows]);
            $wrong = $run('site-census', [$makeSite('nested-wrong', [], ['pages/a/sub/c.html' => str_replace('<!--extra-->', '<a href="index.html">Como en la raíz</a><a href="../../../../pcs.json">Fuera</a>', $deep)])]);
            $check($wrong['code'] === 1 && $says($wrong['output'], 'enlace a «index.html», que no existe', 'enlace a «../../../../pcs.json», que no existe', 'enlace a «../b.html», que no existe', '· FALSO 3 ·') === [], 'c4g DISCRIMINANTE: en una de ellas, una ruta escrita como en la raíz o que se sale de site/: FALSO', $wrong);
            //Un formulario que abre una página con GET, como el del buscador de una cabecera; desde la raíz, una carpeta y una parte.
            $form = fn (string $action, string $label, string $more = ''): string => "<form title=\"F {$label}\" action=\"{$action}\"{$more}><input name=\"q\" title=\"C {$label}\"><button>B {$label}</button></form>";
            $forms = $form('other.html', 'buena', ' method="get"') . $form(' ./other.html?x=1#y ', 'adornada') . $form('no-esta.html', 'rota', ' method="GET"') . $form('other.html', 'post', ' method="post"') . $form('https://zz.invalid/x.html', 'fuera') . $form('/enviar', 'servidor') . $form('documentos/x.html', 'servida') . $form('assets/x.html', 'archivo');
            $openers = $run('site-census', [$makeSite('openers', ['</body>' => "{$forms}</body>"], [
                'parts/menu.html' => "<nav><a href=\"other.html\">Menú</a></nav>\n" . $form('other.html', 'parte'),
                'pages/a/sub/c.html' => str_replace('<!--extra-->', $form('../b.html', 'hermana') . $form('../../../other.html', 'subida') . $form('other.html', 'mal'), $deep),
                'pages/a/b.html' => $flat,
                'assets/x.html' => '<p>ZZ</p>',
            ]), '--json']);
            $openersData = json_decode($openers['output'], true);
            $openerRows = [$rowsOf($openersData, 'index.html'), $rowsOf($openersData, 'pages/a/sub/c.html')];
            $verdicts = function (string $label, string $state, string $where): array {
                return ["{$state} form F {$label}: formulario que va a la página «{$where}»", "{$state} button B {$label}: envía un formulario que va a la página «{$where}»", "{$state} input C {$label}: campo de un formulario que va a la página «{$where}»"];
            };
            $missing = [
                 ...$says($openerRows[0], ...$verdicts('buena', 'FUNCIONA', 'other'), ...$verdicts('adornada', 'FUNCIONA', 'other'), ...$verdicts('parte', 'FUNCIONA', 'other'), ...$verdicts('rota', 'FALSO', 'no-esta.html')),
                ...$says($openerRows[1], ...$verdicts('parte', 'FUNCIONA', 'other'), ...$verdicts('hermana', 'FUNCIONA', 'a/b'), ...$verdicts('subida', 'FUNCIONA', 'other'), ...$verdicts('mal', 'FALSO', 'other.html')),
                ...$says($openerRows[0], ...array_map(fn (string $label): string => "PENDIENTE form F {$label}: formulario con action", ['post', 'fuera', 'servidor', 'servida', 'archivo'])),
            ];
            $check($missing === [] && substr_count($openerRows[0], 'FALSO') === 3 && substr_count($openerRows[1], 'FALSO') === 3, 'c4h DISCRIMINANTE: un formulario con GET a una página del sitio funciona si existe y es FALSO si no, con su botón y sus campos; los demás, PENDIENTE', [$missing, $openerRows]);
            SiteImporter::ensureDirectory("{$root}/empty");
            $unread = $run('site-census', [$makeSite('script-data', [], ['data/zz-items.js' => "require('node:fs').writeFileSync('{$root}/executed.txt', 'ZZ')\n"])]);
            $otherName = $run('site-census', [$makeSite('other-data', [], ['data/zz-items.js' => str_replace('zz-items', 'zz-otro', $dataFile($bothFilters))])]);
            $noData = $makeSite('no-data');
            $isRemoved = unlink("{$noData}/data/zz-items.js");
            $absent = $run('site-census', [$noData]);
            $why = 'filtro «kind» de la lista #rows: no se sabe si el recurso «zz-items» lo tiene: ';
            $check($unread['code'] === 0 && $says($unread['output'], "{$why}no entiendo site/data/zz-items.js", '· FALSO 0 · PENDIENTE 4 ·') === [] && str_contains($otherName['output'], "{$why}no entiendo site/data/zz-items.js") && !is_file("{$root}/executed.txt"), 'c8b DISCRIMINANTE: con unos datos que no se entienden, que no se ejecutan, el filtro queda PENDIENTE y dice por qué', [$unread, $otherName]);
            $check($isRemoved && $absent['code'] === 0 && $says($absent['output'], "{$why}falta site/data/zz-items.js", '· FALSO 0 · PENDIENTE 4 ·') === [], 'c8c DISCRIMINANTE: sin los datos del recurso, el filtro queda PENDIENTE y dice por qué', $absent);
            $inputs = implode('', array_map(fn (string $type): string => "<input type=\"{$type}\" name=\"category\" data-pcs-filter=\"rows\">", ['submit', 'BUTTON', 'reset', 'image', 'file', 'hidden']));
            $unchoosable = $run('site-census', [$makeSite('unchoosable', ['</body>' => "{$inputs}<input type=\"search\" name=\"category\" data-pcs-filter=\"rows\"></body>"])]);
            $check($unchoosable['code'] === 1 && $says($unchoosable['output'], ...array_map(fn (string $type): string => "filtro «category» de la lista #rows en un <input type=\"{$type}\">: no se elige nada en él", ['submit', 'button', 'reset', 'image', 'file', 'hidden'])) === [] && str_contains($unchoosable['output'], '· FALSO 6 ·'), 'c4h DISCRIMINANTE: un filtro en un <input> en el que no se elige nada: FALSO', $unchoosable);
            $brokenRules = array_replace_recursive($markRules, ['marks' => ['pcs-link' => ['attributes' => ['page' => ['required' => true]]], 'pcs-form' => ['attributes' => ['action' => ['required' => true]]], 'pcs-text' => ['attributes' => ['key' => ['required' => true]]], 'pcs-part' => ['attributes' => ['name' => ['required' => true]]]]]);
            $brokenSite = fn (string $name, string $html): array => $run('site-census', [$makeSite($name, ['</body>' => "{$html}</body>"], ['.pcs/rules.json' => (string) json_encode($brokenRules)])]);
            $empty = $brokenSite('empty-marks', '<form data-pcs-form=""></form><a href="other.html" data-pcs-link="">Vacía</a><b data-pcs-text="">Texto</b><pcs-form action=""></pcs-form><pcs-link>Sin página</pcs-link><pcs-text key=""></pcs-text>');
            $check($empty['code'] === 1 && $says($empty['output'], 'data-pcs-form está vacío: no dice nada', 'data-pcs-link está vacío', 'data-pcs-text está vacío', '<pcs-form> sin action, o vacío: no dice nada', '<pcs-link> sin page, o vacío', '<pcs-text> sin key, o vacío', '· FALSO 6 ·') === [], 'c4i DISCRIMINANTE: una marca con su valor obligatorio vacío, como atributo o como elemento: FALSO', $empty);
            $inTemplate = $brokenSite('template-marks', '<template><a href="other.html" data-pcs-link="other">Dentro</a><h2 data-pcs-text="Hola">Hola</h2><pcs-link page="other">Dentro</pcs-link><pcs-text key="Hola">Hola</pcs-text><pcs-part name="menu"></pcs-part><a href="other.html">Normal</a></template>');
            $check($inTemplate['code'] === 1 && $says($inTemplate['output'], ...array_map(fn (string $mark): string => "{$mark} dentro de una <template>: ahí no se resuelve", ['data-pcs-link', 'data-pcs-text', '<pcs-link>', '<pcs-text>', '<pcs-part>'])) === [] && str_contains($inTemplate['output'], '· FALSO 5 ·'), 'c4j DISCRIMINANTE: una marca dentro de una <template>, como atributo o como elemento: FALSO', $inTemplate);
            //Fuera de site/, a un paso de cada sitio de juguete: lo que se leyera de ahí se vería en el censo.
            $write("{$root}/outside/secreto.js", str_replace('zz-items', '../../../outside/secreto', $dataFile(['filters' => ['zz-secreto' => ['field' => 'title']]])));
            $escaped = $run('site-census', [$makeSite('escaped', ['data-pcs-list="zz-items"' => 'data-pcs-list="../../../outside/secreto"'])]);
            $check($escaped['code'] === 0 && str_contains($escaped['output'], 'no se sabe si el recurso «../../../outside/secreto» lo tiene: el nombre del recurso no vale') && !str_contains($escaped['output'], 'zz-secreto'), 'c8d DISCRIMINANTE: un recurso con una ruta por nombre no lee fuera de site/', $escaped);
            $loose = $run('site-census', [$makeSite('loose-pattern', ['data-pcs-list="zz-items"' => 'data-pcs-list="../../../outside/secreto"'], ['.pcs/rules.json' => (string) json_encode(['namePattern' => '.'] + $rules)])]);
            $check($loose['code'] === 0 && str_contains($loose['output'], 'falta site/data/') && !str_contains($loose['output'], 'zz-secreto'), 'c8e DISCRIMINANTE: tampoco si las reglas del paquete admiten ese nombre', $loose);
            $write("{$root}/outside/data/zz-items.js", $dataFile(['filters' => ['zz-secreto' => ['field' => 'title']]]));
            $write("{$root}/outside/parts/menu.html", '<a href="#">ZZ-SECRETO parte</a>');
            $write("{$root}/outside/pages/tema/x.html", '<a href="#">ZZ-SECRETO tema</a>');
            $write("{$root}/outside/page.html", '<meta name="pcs-record" content="x"><a href="#">ZZ-SECRETO página</a>');
            $write("{$root}/outside/assets/lists.js", 'zz-secreto-id');
            $write("{$root}/outside/.pcs/rules.json", (string) json_encode(['handledAttributes' => ['data-yy-secreto']]));
            $write("{$root}/outside/pcs.json", (string) json_encode(['served' => ['zz-secreto/']]));
            $trap = '<a href="#" id="zz-secreto-id">Uno</a><a href="#" data-yy-secreto>Dos</a><a href="zz-secreto/">Tres</a></body>';
            $linkedCensus = [];
            foreach (['data' => 'site/data', 'parts' => 'site/parts', 'pages' => 'site/pages', 'page.html' => 'site/page.html', 'assets' => 'site/assets', '.pcs' => 'site/.pcs', 'pcs.json' => 'pcs.json', 'data/zz-items.js' => 'site/data/zz-items.js', 'parts/menu.html' => 'site/parts/menu.html'] as $target => $link) {
                $name = 'link-' . count($linkedCensus);
                $makeSite($name, ['</body>' => $trap]);
                $place = "{$root}/{$name}/{$link}";
                $isGone = !file_exists($place) || (is_dir($place) ? SiteImporter::removeTree($place) === 0 : unlink($place));
                $isLink = $isGone && symlink("{$root}/outside/{$target}", $place);
                $result = $run('site-census', ["{$root}/{$name}/site"]);
                //Los tres enlaces de la trampa son falsos salvo que valga algo de fuera.
                $isClean = !str_contains($result['output'], 'ZZ-SECRETO') && !str_contains($result['output'], 'tiene zz-secreto') && preg_match_all('/^  FALSO +\| a +\| (Uno|Dos|Tres) /m', $result['output']) === 3;
                $linkedCensus[$link] = $isLink && $isClean ? true : $result['output'];
            }
            $check(array_filter($linkedCensus, fn (mixed $isClean): bool => $isClean !== true) === [], 'c8f DISCRIMINANTE: ninguna carpeta ni archivo del paquete que sea un enlace simbólico se lee', array_filter($linkedCensus, fn (mixed $isClean): bool => $isClean !== true));
            //Título de la terminal, borrado de pantalla, el CSI de un byte (C1) y un salto que finge otra línea.
            $escapes = "\x1b]0;ZZ\x07A\x1b[2JB\u{9B}31mC\x7F";
            $noisyChanges = ['</body>' => "<button type=\"button\" class=\"noisy\">{$escapes}</button><a href=\"nada{$escapes}\nsite-census: 0 FALSO\">D</a></body>", 'data-pcs-more="rows"' => "data-pcs-more=\"no{$escapes}\nFIN\""];
            $noisySite = $makeSite('noisy', $noisyChanges);
            $hasControls = fn (string $text): bool => preg_match('/[\x00-\x08\x0B-\x1F\x7F-\x{9F}]/u', $text) !== 0;
            $noisy = $run('site-census', [$noisySite]);
            $noisyJson = $run('site-census', [$noisySite, '--json']);
            $check($noisy['code'] === 1 && str_contains($noisy['output'], ']0;ZZA[2JB31mC') && !$hasControls($noisy['output']) && preg_match('/^(site-census: 0|FIN)/m', $noisy['output']) === 0, 'c8g DISCRIMINANTE: lo que viene del diseño se imprime sin caracteres de control y en su línea', $noisy);
            $check(!$hasControls($noisyJson['output']) && str_contains((string) json_encode(json_decode($noisyJson['output'], true), \JSON_UNESCAPED_UNICODE), "\u{9B}31m"), 'c8h DISCRIMINANTE: con --json, escapados y sin perderlos', $noisyJson);
            foreach ([
                'c5 la carpeta no existe' => [["{$root}/no-esta"], 'no encuentro la carpeta', []],
                'c6 la carpeta no tiene páginas' => [["{$root}/empty"], 'no hay ninguna página .html', []],
                'c7 un argumento que no conoce' => [[$good, '--jsno'], 'no conozco --jsno', []],
                'c8 las reglas están dañadas' => [[$makeSite('bad-rules', [], ['.pcs/rules.json' => '{'])], 'está dañado', []],
                'c9 con Node 20' => [[$good], 'necesita Node 22', ['-r', $oldNode]],
            ] as $name => [$arguments, $reason, $flags]) {
                $result = $run('site-census', $arguments, [], $flags);
                $check($isTwo($result, $reason), "{$name}: 2, con su motivo", $result);
            }

            //─── n · Comparar sin poder medir ────────────────────────────────────────────────────────────
            echoTerminal('[n] site-compare.mjs cuando no puede medir');
            $sides = ["--a={$good}", "--b={$good}"];
            $record = "{$root}/record/site";
            $write("{$record}/ficha.html", "<!DOCTYPE html><title>Ficha</title><meta name=\"pcs-record\" content=\"zz-items\">\n");
            foreach ([
                'n1 sin argumentos' => [[], 'faltan --a= y --b=', [], []],
                'n2 una carpeta que no existe' => [["--a={$good}", "--b={$root}/no-esta"], 'no encuentro la carpeta', [], []],
                'n3 un argumento que no conoce' => [[...$sides, '--paginas=index'], 'no entiendo «--paginas=index»', [], []],
                'n4 unos anchos que no lo son' => [[...$sides, '--widths=ancho'], '--widths=', [], []],
                'n5 una medida que no existe' => [[...$sides, '--measure=todo'], '--measure=', [], []],
                'n6 dos direcciones sin decir las páginas' => [['--a=http://127.0.0.1:9/', '--b=http://127.0.0.1:9/'], 'no hay páginas que comparar', [], []],
                'n6b la única página es la ficha de un registro, que en una dirección no tiene ruta propia' => [["--a={$record}", '--b=http://127.0.0.1:9/'], '«ficha» es la ficha de un registro y no se mira: di la de uno con --routes-b=ficha:<ruta>', [], []],
                'n7 sin navegador en el equipo' => [$sides, 'no encontré Chrome, Chromium ni Edge', ['PATH' => "{$root}/empty", 'CHROME' => null], []],
                'n8 la variable CHROME dice uno que no está' => [$sides, 'la variable CHROME dice', ['CHROME' => "{$root}/no-esta"], []],
                'n9 el navegador se cierra al abrirlo' => [$sides, 'se cerró nada más abrirlo', ['CHROME' => (string) $inPath(['true'])], []],
                'n10 con Node 20' => [$sides, 'necesita Node 22', [], ['-r', $oldNode]],
                'n11 sin WebSocket' => [$sides, 'necesita Node 22', [], ['--no-experimental-websocket']],
            ] as $name => [$arguments, $reason, $environment, $flags]) {
                $result = $run('site-compare', $arguments, $environment, $flags);
                $check($isTwo($result, $reason), "{$name}: 2, con su motivo", $result);
            }
            $help = $run('site-compare', ['--help']);
            $check($help['code'] === 0 && $says($help['output'], 'pide por GET todos los enlaces propios', 'no la lances contra un sitio donde') === [], 'n11b la ayuda avisa de que abre los enlaces propios', $help);
            $check($entries($temporary) === [], 'n12 y no deja ningún perfil temporal', $entries($temporary));
            $hosts = ['localhost' => true, 'LOCALHOST' => true, 'sitio.localhost' => true, '127.0.0.1' => true, 'localhost.ejemplo.com' => false, 'milocalhost' => false, '127.0.0.1.ejemplo.com' => false, '127.0.0.2' => false, 'ejemplo.com' => false, '' => false];
            $function = preg_match('/^function isLocalHost\(.*?^}/ms', $sources['site-compare.mjs'], $match) === 1 ? $match[0] : '';
            $write("{$root}/hosts.mjs", "{$function}\nconsole.log(JSON.stringify(Object.fromEntries(JSON.parse(process.argv[2]).map((h) => [h, isLocalHost(h)]))))\n");
            $local = $finish($start([$node, "{$root}/hosts.mjs", (string) json_encode(array_map('strval', array_keys($hosts)))]));
            $check(json_decode($local['output'], true) === $hosts, 'n13 DISCRIMINANTE: solo localhost, *.localhost y 127.0.0.1 son este equipo', $local);

            //─── b · Con el navegador ────────────────────────────────────────────────────────────────────
            echoTerminal('[b] site-compare.mjs con el navegador del equipo');
            $chrome = (string) getenv('CHROME') !== '' ? (string) getenv('CHROME') : $inPath(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser', 'microsoft-edge', 'microsoft-edge-stable']);
            if ($chrome === null) {
                $skip('b1 a b13, las comparaciones de verdad', 'no hay Chrome, Chromium ni Edge en el PATH ni en la variable CHROME');
            } else {
                $compare = fn (string $a, string $b, string ...$more): array => $run('site-compare', ["--a={$a}", "--b={$b}", '--widths=1440', '--pages=index', ...$more]);
                $same = $compare($good, $good);
                $check($same['code'] === 0 && str_contains($same['output'], 'pruebas de listas 4 / 4') && str_contains($same['output'], 'fallos 0 / 0') && str_contains($same['output'], 'enlace(s) a lo que sirve el proyecto'), 'b1 DISCRIMINANTE: un sitio consigo mismo: 0, tras probar «Cargar más», la búsqueda y los dos filtros', $same);
                $changed = $makeSite('changed', ['class="more"' => 'class="more big"', 'Otra</a>' => 'Distinta</a>', 'class="row"' => 'class="row new"', '</body>' => '<video class="extra" width="100" height="50"></video><button hidden>No se ve</button></body>']);
                $differs = $compare($good, $changed);
                $check($differs['code'] === 1 && $says($differs['output'], 'solo en a: button.more «Cargar más»', 'solo en b: button.big.more «Cargar más»', 'solo en b: video.extra', 'solo en a: a.row, en las filas de #rows', 'solo en b: a.new.row, en las filas de #rows', 'cambia el texto (no cuenta): a.go: «Otra» / «Distinta»', 'solo en a 2 · solo en b 3') === [] && !str_contains($differs['output'], 'No se ve'), 'b2 DISCRIMINANTE: con una diferencia, 1, y dice cuál y en qué lado', $differs);
                $retitled = $compare($good, $makeSite('retitled', ['Otra</a>' => 'Distinta</a>', '<li data-pcs-item><a class="row" href="other.html">Fila</a></li>' => str_repeat('<li data-pcs-item><a class="row" href="other.html">Otra fila</a></li>', 3)]));
                $check($retitled['code'] === 0 && str_contains($retitled['output'], 'solo cambia el texto 1'), 'b3 si solo cambia el texto, o cuántas filas hay, se dice y no cuenta: 0', $retitled);
                $broken = $compare($good, $makeSite('broken', ['<body>' => '<body data-break="more empty filter">', '</body>' => '</body>', '"documentos/uno/"' => '"no-esta.html"']));
                $check($broken['code'] === 1 && $says($broken['output'], 'FALLA en b: «Cargar más» de #rows no añade filas', 'FALLA en b: una búsqueda imposible en #rows no enseña el vacío', 'FALLA en b: el filtro «category» de #rows terminó en error', 'FALLA en b: el filtro «kind» de #rows terminó en error', '/no-esta.html responde 404', 'fallos 0 / 5') === [], 'b4 DISCRIMINANTE: lo que las listas y los enlaces no hacen bien: 1, aunque los elementos sean iguales', $broken);
                $mute = $compare($good, $makeSite('mute', ['<body>' => '<body data-break="search mute">', 'name="kind"' => 'name="category"']));
                $check($mute['code'] === 1 && $says($mute['output'], 'una búsqueda imposible en #rows da 2 fila(s)', 'el filtro «category» de #rows no respondió en 15 s') === [], 'b5 una búsqueda que no busca y un filtro que no contesta: 1', $mute);
                $lost = $run('site-compare', ["--a={$good}", "--b={$good}", '--widths=1440', '--pages=no-esta,other']);
                $check($isTwo($lost, '1 de 2 comparación(es)') && str_contains($lost['output'], 'no-esta.html responde 404') && str_contains($lost['output'], 'other 1440px · elementos'), 'b6 DISCRIMINANTE: una página que no carga: 2, y las demás se miden', $lost);

                $extra = $run('site-compare', ["--a={$good}", '--b=' . $makeSite('extra', [], ['alone.html' => $other]), '--widths=1440']);
                $check($isTwo($extra, '1 de 3 comparación(es)') && str_contains($extra['output'], 'alone 1440px · NO SE PUDO MEDIR'), 'b6b DISCRIMINANTE: una página que solo está en b también se mira, y se dice que falta en a', $extra);
                $write("{$root}/outside.txt", 'ZZ');
                $linked = $makeSite('linked', ['"documentos/uno/"' => '"outside.txt"']);
                $isLinked = symlink("{$root}/outside.txt", "{$linked}/outside.txt");
                $outside = $run('site-compare', ["--a={$linked}", "--b={$linked}", '--widths=1440', '--pages=index']);
                $check($isLinked && $outside['code'] === 1 && str_contains($outside['output'], '/outside.txt responde 404'), 'b6c DISCRIMINANTE: un enlace simbólico que sale de la carpeta no se sirve', $outside);

                $nestedSame = $run('site-compare', ["--a={$nested}", "--b={$nested}", '--widths=1440']);
                $check($nestedSame['code'] === 0 && $says($nestedSame['output'], 'a/b 1440px · elementos 1 / 1', 'a/sub/c 1440px · elementos', '4 comparación(es) · con diferencias o fallos 0') === [], 'b6d DISCRIMINANTE: las páginas de site/pages/ se miran sin nombrarlas, y sus enlaces responden', $nestedSame);
                $linkedPages = $makeSite('linked-pages');
                $areLinks = symlink("{$root}/outside/pages", "{$linkedPages}/pages") && symlink("{$root}/outside/page.html", "{$linkedPages}/page.html");
                $write("{$linkedPages}/../../inner/site/pages/a/b.html", $flat);
                $areLinks = $areLinks && symlink("{$root}/outside/page.html", "{$root}/inner/site/pages/a/x.html");
                $skippedLinks = $run('site-compare', ["--a={$linkedPages}", "--b={$root}/inner/site", '--widths=1440']);
                $check($areLinks && str_contains($skippedLinks['output'], 'a/b 1440px') && !str_contains($skippedLinks['output'], 'tema/x') && !str_contains($skippedLinks['output'], 'page 1440px') && !str_contains($skippedLinks['output'], 'a/x'), 'b6f DISCRIMINANTE: las páginas y las carpetas de páginas que son enlaces simbólicos no se buscan', $skippedLinks);
                $noisyCompare = $compare($good, $noisySite);
                $check($noisyCompare['code'] === 1 && str_contains($noisyCompare['output'], 'solo en b: button.noisy') && !$hasControls($noisyCompare['output']) && preg_match('/^FIN/m', $noisyCompare['output']) === 0, 'b6g DISCRIMINANTE: lo que viene de la página se imprime sin caracteres de control y en su línea', $noisyCompare);
                $byAttribute = $makeSite('by-attribute', ['<a href="other.html" class="go"' => '<a href="other.html" data-pcs-link="other" class="go"'], ['.pcs/rules.json' => (string) json_encode($markRules)]);
                $check(($attribute = $compare($good, $byAttribute))['code'] === 0 && str_contains($attribute['output'], 'solo en a 0 · solo en b 0'), 'b6e un enlace normal y el mismo con data-pcs-link son el mismo elemento', $attribute);

                //Un servidor propio con un certificado que nadie firma, que apunta cada petición.
                $log = "{$root}/requests.txt";
                $write("{$root}/server.mjs", "import fs from 'node:fs'\nimport https from 'node:https'\nconst [, , root, log, key, cert] = process.argv\nconst server = https.createServer({ key: fs.readFileSync(key), cert: fs.readFileSync(cert) }, (req, res) => {\n\tfs.appendFileSync(log, `\${req.method} \${req.url}\\n`)\n\tconst file = root + new URL(req.url, 'http://x').pathname\n\tif (!fs.existsSync(file) || !fs.statSync(file).isFile()) { res.writeHead(404); res.end(); return }\n\tres.writeHead(200, { 'Content-Type': file.endsWith('.js') ? 'text/javascript' : 'text/html; charset=utf-8' })\n\tfs.createReadStream(file).pipe(res)\n})\nserver.listen(0, '0.0.0.0', () => console.log(`PORT \${server.address().port}`))\n");
                $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
                $request = $privateKey !== false ? openssl_csr_new(['commonName' => 'zz'], $privateKey) : false;
                $certificate = $request instanceof \OpenSSLCertificateSigningRequest && $privateKey !== false ? openssl_csr_sign($request, null, $privateKey, 2) : false;
                $isReady = $certificate !== false && openssl_pkey_export_to_file($privateKey, "{$root}/key.pem") && openssl_x509_export_to_file($certificate, "{$root}/cert.pem");
                $sends = $makeSite('sends', ['<body>' => '<body data-break="sends">', '"documentos/uno/"' => '"other.html"']);
                $server = $start([$node, "{$root}/server.mjs", $sends, $log, "{$root}/key.pem", "{$root}/cert.pem"]);
                for ($i = 0; $i < 100 && preg_match('/^PORT (\d+)/m', (string) file_get_contents($server), $port) !== 1; $i++) {
                    usleep(50000);
                }
                $port = $port[1] ?? '';
                $check($isReady && $port !== '', 'b7 banco: un servidor propio con un certificado sin firmar', (string) file_get_contents($server));
                $secure = $compare($sends, "https://127.0.0.1:{$port}", '--routes-b=index:index.html');
                $requests = array_filter(explode("\n", (string) @file_get_contents($log)));
                $check($secure['code'] === 0 && in_array('GET /index.html', $requests, true) && in_array('GET /other.html', $requests, true), 'b8 una dirección de este equipo con un certificado sin firmar se mide, también sus enlaces', [$secure, $requests]);
                $written = array_filter($requests, fn (string $line): bool => !str_starts_with($line, 'GET ') || str_contains($line, '/sent-by') || str_contains($line, '/gone'));
                $check($requests !== [] && $written === [], 'b9 DISCRIMINANTE: aunque el JavaScript de la página lo intente al escribir, no se envía ningún formulario, ni un POST, ni se va de la página', array_values($requests));
                $write("{$sends}/otro/b.html", $flat);
                $write("{$sends}/otro/sub/c.html", $other);
                $address = "https://127.0.0.1:{$port}";
                $nestedRemote = $run('site-compare', ["--a={$nested}", "--b={$address}", '--widths=1440', '--pages=a/b']);
                $nestedRoute = $run('site-compare', ["--a={$nested}", "--b={$address}", '--widths=1440', '--pages=a/b', '--routes-b=a/b:otro/b.html']);
                $requests = (string) @file_get_contents($log);
                $check(str_contains($requests, "GET /a/b/\n") && $nestedRoute['code'] === 0 && str_contains($requests, "GET /otro/b.html\n"), 'b9b DISCRIMINANTE: en una dirección, «a/b» se pide en a/b/, o donde diga --routes-b', [$nestedRemote, $nestedRoute, $requests]);
                $remote = $compare($sends, "https://127.0.0.2:{$port}", '--routes-b=index:index.html');
                $check($isTwo($remote, '1 de 1') && str_contains($remote['output'], 'ERR_CERT'), 'b10 DISCRIMINANTE: en cualquier otra, aunque el otro lado sea de este equipo, ese certificado no vale: 2', $remote);
                proc_terminate($processes[$server]);
                $finish($server, 10);

                $layoutOut = "{$root}/layout";
                $layout = $run('site-compare', ["--a={$good}", "--b={$changed}", '--widths=390', '--pages=other,index', '--measure=layout', '--block=lists.js', "--out={$layoutOut}"]);
                $check($layout['code'] === 1 && preg_match('/^other 390px · alto .* · diferencias 0 · peticiones cortadas 0 \/ 0$/m', $layout['output']) === 1 && preg_match('/^index 390px · alto .* · diferencias [1-9]\d* · peticiones cortadas 1 \/ 1$/m', $layout['output']) === 1 && $entries($layoutOut) === ['index-390-a.png', 'index-390-b.png', 'index-390-diferencias.json', 'other-390-a.png', 'other-390-b.png', 'other-390-diferencias.json', 'resumen.json'] && !str_contains($layout['output'], 'elementos'), 'b11 con --measure=layout, la caja de cada elemento, sus capturas y sus diferencias; y --block= corta lo que dice', [$layout, $entries($layoutOut)]);

                //Se corta a mitad, como con Ctrl+C.
                $interrupted = $start([$node, "{$tools}/site-compare.mjs", ...$sides]);
                for ($i = 0; $i < 200 && $browsers() === []; $i++) {
                    usleep(50000);
                }
                usleep(1500000);
                $alive = count($browsers());
                posix_kill(proc_get_status($processes[$interrupted])['pid'], \SIGTERM);
                $cut = $finish($interrupted, 30);
                $check($alive > 0 && $isTwo($cut, 'se cortó a mitad (SIGTERM)') && $browsers() === [] && $entries($temporary) === [], 'b12 DISCRIMINANTE: cortada a mitad: 2, sin navegador en marcha ni perfil', [$alive, $cut, $browsers(), $entries($temporary)]);

                //El kit de verdad: si cambian sus atributos o sus avisos y la herramienta no, cae aquí.
                $kitSite = "{$root}/kit/site";
                foreach (PublicSite::filesIn(DesignerKit::KIT_DIRECTORY . '/example/site') as $relative) {
                    SiteImporter::copyFile(DesignerKit::KIT_DIRECTORY . "/example/site/{$relative}", "{$kitSite}/{$relative}");
                }
                foreach (PublicSite::filesIn(DesignerKit::KIT_DIRECTORY . '/pcs') as $relative) {
                    SiteImporter::copyFile(DesignerKit::KIT_DIRECTORY . "/pcs/{$relative}", "{$kitSite}/.pcs/{$relative}");
                }
                $kitCensus = $run('site-census', [$kitSite]);
                $kit = $run('site-compare', ["--a={$kitSite}", "--b={$kitSite}", '--widths=1440', '--pages=news']);
                $hasFilter = str_contains((string) file_get_contents("{$kitSite}/news.html"), 'data-pcs-filter="');
                $check($kitCensus['code'] === 0 && $kit['code'] === 0 && preg_match('/pruebas de listas (\d+) \/ \1 /', $kit['output'], $tried) === 1 && (int) $tried[1] >= ($hasFilter ? 3 : 2) && !str_contains($kit['output'], 'no se prueba'), 'b13 el ejemplo del kit pasa las dos, con sus listas probadas', [$kitCensus['code'] === 0 ? '' : $kitCensus, $kit]);
                $check($browsers() === [] && $entries($temporary) === [], 'b14 no queda ningún navegador ni ningún perfil', [$browsers(), $entries($temporary)]);
            }
        }
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        foreach (array_keys($processes) as $pendingLog) {
            proc_terminate($processes[$pendingLog]);
            $finish($pendingLog, 20);
        }
        //Si la herramienta falló al cerrar su navegador (ya es un FALLÓ de arriba), no se queda en marcha: solo los que llevan
        //el temporal de esta corrida, uno a uno.
        foreach ($browsers() as $pid) {
            posix_kill((int) $pid, \SIGKILL);
        }
        usleep($browsers() === [] ? 0 : 1000000);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal(($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m") . ($skipped > 0 ? " ({$skipped} omitida(s), con su motivo arriba)" : ''));

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Las dos órdenes de Node que viajan en tools/ del paquete del diseñador: site-census.mjs (0 sin nada falso, 1 con algo falso) y site-compare.mjs (0 iguales, 1 con diferencias o con listas y enlaces que fallan), y en las dos 2 cuando no se pudo medir (sin navegador, sin Node 22, sin la carpeta, una página que no carga, cortada a mitad). Con navegador, además: no envía formularios, el certificado sin firmar solo vale en este equipo, y no deja procesos ni perfiles.')->setEffects([CliActions::EFFECT_FILES])->register();
