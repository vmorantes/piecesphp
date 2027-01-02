<?php

//La vista compilada del sitio público son datos (ADR 0108): el conjunto cerrado de operaciones, un archivo manipulado, los
//bytes de una página y el coste de sus url().
//@areas nucleo

use PiecesPHP\PublicSite\CompiledView;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/compiled-view', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteCompiledView] La vista compilada son datos: nada de su archivo se ejecuta\e[39m");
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
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $logFile = rtrim(defined('LOG_ERRORS_PATH') ? (string) LOG_ERRORS_PATH : basepath('app/logs'), '/') . '/error.plain.log';
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-compiled-view-' . getmypid() . '-' . bin2hex(random_bytes(3));
    //Con el proceso en el nombre: otra corrida a la vez escribe y poda el mismo registro.
    $site = 'zz-compiled-' . getmypid();
    $logLines = fn (): array => array_values(array_filter(explode("\n", is_file($logFile) ? (string) file_get_contents($logFile) : ''), fn (string $line): bool => str_contains($line, "Sitio público «{$site}»")));
    $logged = function (callable $run) use ($logLines): array {
        $before = count($logLines());
        $run();
        return array_slice($logLines(), $before);
    };
    $view = "{$root}/site";
    $cache = "{$root}/cache";
    $page = fn (string $body, string $head = '<title>ZZ</title>', string $attributes = ''): string => "<!DOCTYPE html>\n<html{$attributes}>\n<head>{$head}</head>\n<body>{$body}</body>\n</html>\n";
    $renderer = fn (): SiteRenderer => new SiteRenderer($site, $view, $cache);
    $fileOf = fn (string $name): string => $renderer()->compiled(Compiler::KIND_PAGE, $name)['file'] ?? '';
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousMarks = MarkRegistry::swapForTesting(null);
    try {
        ResourceRegistry::register(new ResourceContract('zz-rows', [
            'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'ZZ'],
            'url' => ['type' => ResourceContract::TYPE_URL, 'example' => '#'],
        ], fn (int $count): array => array_slice([['title' => 'Uno & <dos>', 'url' => '/zz?a=1&b=2'], ['title' => 'Tres', 'url' => '#']], 0, $count), [], fn (): array => [], ['kind' => ['field' => 'title', 'options' => fn (): array => ['a' => 'A & B']]]));

        echoTerminal('[1/6] Lo que haya en la caché');
        $marker = "{$root}/ejecutado";
        $planted = "<?php file_put_contents('{$marker}', 'x'); ?>PLANTADO-ZZ";
        SiteImporter::write("{$view}/pages/index.html", $page('<p>PORTADA-ZZ</p>'));
        $file = $fileOf('index');
        $php = substr($file, 0, -5) . '.php';
        SiteImporter::write($php, $planted);
        $withValid = $renderer()->renderPage('index');
        $check(str_ends_with($file, '.json') && str_contains($withValid, 'PORTADA-ZZ') && !str_contains($withValid, 'PLANTADO-ZZ') && !file_exists($marker), 'a1 un .php puesto en la caché con el nombre de la vista no se ejecuta', $dump([$file, substr($withValid, 0, 200)]));
        //La caché de un motor anterior con la misma huella: metadatos sin piezas, y su .php.
        $before = SiteRenderer::compilations();
        SiteImporter::write($file, '{"css":[],"js":[],"parts":[],"formActions":[],"usesImage":false,"usesListControls":false,"title":"","description":"","problems":0}');
        $oldPhp = "{$cache}/{$site}/page-index-" . str_repeat('0', 24) . '.php';
        $other = "{$cache}/{$site}/page-index-otra-" . str_repeat('0', 24) . '.php';
        SiteImporter::write($oldPhp, $planted);
        SiteImporter::write($other, $planted);
        $rebuilt = $renderer()->renderPage('index');
        $again = $renderer()->renderPage('index');
        $check($rebuilt === $withValid && $again === $withValid && SiteRenderer::compilations() === $before + 1 && !file_exists($marker), 'a2 un .json sin piezas (el de un motor anterior) se recompila, una sola vez', $dump([SiteRenderer::compilations() - $before, substr($rebuilt, 0, 200)]));
        $check(!file_exists($php) && !file_exists($oldPhp) && is_file($other), 'a3 al rehacer la vista se borran sus .php, también el de su misma huella, y no los de otra página', $dump(glob("{$cache}/{$site}/*")));
        $repaired = [];
        foreach (['roto' => '{"pieces":[', 'vacío' => '', 'otra forma' => '[1,2]', 'pieces no es una lista' => '{"pieces":"x","parent":""}', 'sin parent' => '{"pieces":["x"]}', 'demasiado hondo' => '{"parent":"","pieces":' . str_repeat('[', 40) . str_repeat(']', 40) . '}'] as $case => $content) {
            SiteImporter::write($file, $content);
            $repaired[$case] = $renderer()->renderPage('index') === $withValid && CompiledView::read($file) !== null;
        }
        $check(!in_array(false, $repaired, true), 'a4 un .json que no se puede leer se recompila', $dump($repaired));
        echoTerminal(' ');

        echoTerminal('[2/6] El compilador solo da operaciones del conjunto, y las da todas');
        $rich = "<pcs-text key=\"zz\">Hola</pcs-text><pcs-link page=\"index\">a <b>b</b></pcs-link><a href=\"index.html#x\">p</a><a href=\"#y\">h</a><img src=\"assets/a.png\">\xe9"
            . '<div id="l" data-pcs-list="zz-rows" data-pcs-url><template><p><a href="{{url}}">{{title}}</a><img src="assets/b.png"></p></template><template data-pcs-empty><i>nada</i></template></div>'
            . '<select data-pcs-filter="l" name="kind" data-pcs-options></select><form data-pcs-search="l"><input name="q"></form><button type="button" name="kind" value="a" data-pcs-filter="l">A</button>'
            . '<div id="m" data-pcs-list="zz-rows"><template><p>{{title}}</p></template></div><select data-pcs-filter="m" name="kind" data-pcs-options></select><article data-pcs-record="zz-rows"><template><h1>{{title}}</h1></template></article><script src="assets/a.js"></script>';
        $compiled = (new Compiler($site, ['index', 'ficha'], [], ['zz-rows' => 'ficha']))->compile($page($rich, '<meta charset="iso-8859-1"><title>T</title><meta name="pcs-record" content="zz-rows">'), Compiler::KIND_PAGE, 'ficha');
        $found = [];
        $wrong = [];
        $visit = function (array $pieces) use (&$visit, &$found, &$wrong): void {
            foreach ($pieces as $piece) {
                if (is_string($piece)) {
                    continue;
                }
                $operation = is_array($piece) ? ($piece[0] ?? null) : null;
                if (!is_array($piece) || !is_string($operation) || (CompiledView::OPERATIONS[$operation] ?? null) !== count($piece) - 1) {
                    $wrong[] = $piece;
                    continue;
                }
                $found[$operation] = true;
                foreach (array_slice($piece, 1) as $argument) {
                    if (is_array($argument) && array_is_list($argument)) {
                        $visit($argument);
                    }
                }
            }
        };
        $visit($compiled['pieces']);
        $missing = array_values(array_diff(array_keys(CompiledView::OPERATIONS), array_keys($found)));
        $check($compiled['problems'] === [] && $wrong === [] && $missing === [], 'b1 ninguna pieza lleva una operación fuera del conjunto ni con otros argumentos, y salen todas', $dump(['problemas' => $compiled['problems'], 'mal' => $wrong, 'faltan' => $missing]));
        $context = new MarkContext($site, 'ficha', null, null, ['resource' => 'zz-rows', 'row' => ['title' => 'R & R', 'url' => '#']]);
        $painted = (new CompiledView($compiled['pieces'], $compiled['parent']))->paint($context);
        $check($painted !== null && str_contains($painted, '<h1>R &amp; R</h1>') && str_contains($painted, 'data-pcs-next="2"') && str_contains($painted, 'data-pcs-params="q kind"') && str_contains($painted, '<option value="a">A &amp; B</option>') && str_contains($painted, '<a href="/zz?a=1&amp;b=2">Uno &amp; &lt;dos&gt;</a>'), 'b2 y pintadas dan su HTML: la lista va antes de que se lea dónde sigue', $dump(substr((string) strstr((string) $painted, '<body'), 0, 1500)));
        echoTerminal(' ');

        echoTerminal('[3/6] Un archivo manipulado');
        $paint = function (mixed $pieces) use ($file, $renderer): ?string {
            SiteImporter::write($file, (string) json_encode(['parent' => '', 'pieces' => $pieces]));
            return $renderer()->paintPage('index');
        };
        $good = [
            CompiledView::LANG => [],
            CompiledView::DEFAULT_LANG => [],
            CompiledView::BASE => [],
            CompiledView::URL => ['statics/a.png'],
            CompiledView::PAGE => ['index', '#x'],
            CompiledView::HERE => ['#x'],
            CompiledView::LIST_NEXT => ['k'],
            CompiledView::LIST_FINAL => ['k'],
            CompiledView::LIST_SOURCE => ['zz-rows'],
            CompiledView::LIST_PARAMS => ['zz-rows'],
            CompiledView::LIST_TEXTS => ['zz-rows'],
            CompiledView::HTML_ATTRIBUTES => [['data-theme' => 'dark']],
            CompiledView::DESIGNER_HEAD => [SiteRenderer::DESIGNER_FAVICON, ['<link>', [CompiledView::BASE]], SiteRenderer::SEO_DEFAULT],
            CompiledView::HEAD => [SiteRenderer::SEO_DEFAULT],
            CompiledView::BODY_START => [],
            CompiledView::BODY_END => [],
            CompiledView::CSS => [],
            CompiledView::JS => [],
            CompiledView::MARK => ['pcs-text', ['key' => 'zz'], [], ['Hola']],
            CompiledView::LISTING => ['zz-rows', ['data-pcs-list' => 'zz-rows'], ['{{title}}'], [], [], 'k'],
            CompiledView::RECORD => ['zz-rows', ['{{title}}']],
            CompiledView::FILTER_OPTIONS => ['zz-rows', 'kind'],
            CompiledView::FILTER_OPTIONS_CHOSEN => ['zz-rows', 'kind', ['']],
            CompiledView::LIST_VALUE => ['zz-rows', 'q', ' value="x"'],
            CompiledView::LIST_CHOICE => ['zz-rows', 'kind', 'selected', 'a', ' selected=""', ['b'], CompiledView::CHOICES_WRITTEN],
            CompiledView::BYTES => ['6Q=='],
        ];
        $refused = [];
        $accepted = [];
        $level = ob_get_level();
        foreach ($good as $operation => $arguments) {
            $accepted[$operation] = $paint([[$operation, ...$arguments]]) !== null;
            $refused["{$operation}: uno de más"] = $paint(['ZZ', [$operation, ...$arguments, 'x']]) === null;
            foreach (array_keys($arguments) as $index) {
                $refused["{$operation}: sin el {$index}"] = $paint(['ZZ', [$operation, ...array_values(array_diff_key($arguments, [$index => true]))]]) === null;
                foreach (['número' => 7, 'nulo' => null, 'lista de números' => [7], 'mapa de números' => ['key' => 7], 'operación' => [['system', 'id']]] as $type => $value) {
                    $refused["{$operation}: {$type} en el {$index}"] = $paint(['ZZ', [$operation, ...array_replace($arguments, [$index => $value])]]) === null;
                }
            }
        }
        $left = array_values(array_diff(array_keys(CompiledView::OPERATIONS), array_keys($good)));
        $check(!in_array(false, $accepted, true) && $left === [CompiledView::OPEN, CompiledView::CLOSE], 'c1 cada operación con sus argumentos se pinta (el control de c2)', $dump([$left, array_keys($accepted, false, true)]));
        $check(!in_array(false, $refused, true) && ob_get_level() === $level, 'c2 con un argumento de más, de menos o de otro tipo, ninguna: la vista no se pinta y no queda ningún búfer abierto (' . count($refused) . ' casos)', $dump(array_keys($refused, false, true)));
        $dirty = "file_put_contents('{$marker}', 'x')";
        $hostile = [
            'una operación inventada' => [['zz-inventada']],
            'una función nativa' => [['file_put_contents', $marker, 'x']],
            'otra función nativa, sin argumentos' => [['phpinfo']],
            'una función del framework' => [['set_config', 'title', 'x']],
            'un método' => [['PiecesPHP\\PublicSite\\SiteImporter::write', $marker, 'x']],
            'el nombre de una constante' => [['LANG']],
            'una operación con mayúsculas' => [['Base']],
            'la operación, un número' => [[0]],
            'la operación, una lista' => [[['SiteImporter', 'write'], $marker, 'x']],
            'una pieza vacía' => [[]],
            'una pieza que es un número' => [7],
            'una pieza que es un mapa' => [['base' => 'x']],
            'una marca sin abrir' => [[CompiledView::CLOSE, 'pcs-link', ['page' => 'index'], []]],
            'una marca sin cerrar' => ['a', [CompiledView::OPEN], 'b'],
            'una marca que se cierra dos veces' => [[CompiledView::OPEN], [CompiledView::CLOSE, 'pcs-link', ['page' => 'index'], []], [CompiledView::CLOSE, 'pcs-link', ['page' => 'index'], []]],
            'cerrar antes de abrir' => [[CompiledView::CLOSE, 'pcs-link', ['page' => 'index'], []], [CompiledView::OPEN]],
            'más marcas abiertas de la cuenta' => [...array_fill(0, CompiledView::MAX_OPENED + 1, [CompiledView::OPEN]), ...array_fill(0, CompiledView::MAX_OPENED + 1, [CompiledView::CLOSE, 'pcs-link', ['page' => 'index'], []])],
            'cerrar fuera lo abierto dentro de un argumento' => [[CompiledView::RECORD, 'zz-rows', [[CompiledView::OPEN]]], [CompiledView::CLOSE, 'pcs-link', ['page' => 'index'], []]],
            'una página fuera de su carpeta' => [[CompiledView::PAGE, '../../config', '']],
            'un style con HTML de otra operación' => [[CompiledView::MARK, 'pcs-link', ['page' => 'index'], [[CompiledView::HEAD, SiteRenderer::SEO_DEFAULT]], []]],
            'un value escrito con otro atributo detrás' => [[CompiledView::LIST_VALUE, 'zz-rows', 'q', ' value="x" onfocus="zz(1)"']],
            'un value escrito que se cierra antes' => [[CompiledView::LIST_VALUE, 'zz-rows', 'q', ' value="x"><b a="']],
            'un value escrito que es otro atributo' => [[CompiledView::LIST_VALUE, 'zz-rows', 'q', ' onfocus="zz(1)"']],
            'un value escrito con un salto detrás' => [[CompiledView::LIST_VALUE, 'zz-rows', 'q', " value=\"x\"\n"]],
            'una elección con otro atributo' => [[CompiledView::LIST_CHOICE, 'zz-rows', 'kind', 'onclick', 'a', '', [], '']],
            'una elección con un origen inventado' => [[CompiledView::LIST_CHOICE, 'zz-rows', 'kind', 'selected', 'a', '', [], 'system']],
            'una elección escrita con otro atributo' => [[CompiledView::LIST_CHOICE, 'zz-rows', 'kind', 'selected', 'a', ' checked=""', [], '']],
            'bytes que no son base64' => [[CompiledView::BYTES, '*']],
        ];
        $executed = [];
        foreach ($hostile as $case => $pieces) {
            /** @var \ArrayObject<int,mixed> */
            $results = new \ArrayObject();
            $log = implode("\n", $logged(fn () => $results->append($paint(['ZZ-ANTES', ...$pieces, 'ZZ-DESPUES']))));
            $html = $results[0];
            clearstatcache(true, $marker);
            if ($html !== null || file_exists($marker) || get_config('title') === 'x' || ob_get_level() !== $level || !str_contains($log, "Sitio público «{$site}», página «index»: la vista compilada ")) {
                $executed[$case] = [$html, file_exists($marker), substr($log, 0, 200)];
            }
        }
        $check($executed === [], 'c3 ni una operación inventada, ni el nombre de una función, de un método o de una constante, ni una marca mal abierta o cerrada: no se ejecuta nada, no se pinta y se anota (' . count($hostile) . ' casos)', $dump($executed));
        $nested = fn (int $levels): array => [...array_fill(0, $levels, [CompiledView::OPEN]), ...array_fill(0, $levels, [CompiledView::CLOSE, 'pcs-link', ['page' => 'index'], []])];
        $written = (new Compiler($site, ['index'], []))->compile($page(str_repeat('<pcs-link page="index">', 512) . 'HONDO' . str_repeat('</pcs-link>', 512)), Compiler::KIND_PAGE, 'index');
        $check($paint($nested(CompiledView::MAX_OPENED)) !== null && $written['problems'] === [] && str_contains((string) (new CompiledView($written['pieces']))->paint(new MarkContext($site, 'index')), 'HONDO'), 'c3b 512 marcas escritas una dentro de otra se compilan y se pintan');
        SiteImporter::write("{$root}/secreto.html", 'SECRETO-ZZ');
        $foreign = $paint(['A', [CompiledView::MARK, 'system', ['id' => 'x'], [], [$dirty]], [CompiledView::MARK, 'pcs-part', ['name' => '../../secreto'], [], []], [CompiledView::LISTING, 'system', [], ['x'], ['VACÍA'], [], 'k'], [CompiledView::FILTER_OPTIONS, 'zz-rows', 'system'], 'B']);
        $check($foreign === 'AVACÍAB' && !file_exists($marker), 'c4 una marca o un recurso que no está registrado sale vacío, y una parte con «..» no lee ningún archivo', $dump($foreign));
        $previousGet = $_GET;
        $_GET = ['q' => '"><script>zz(1)</script>', 'kind' => '"><script>zz(1)</script>'];
        $visited = $paint(['<input', [CompiledView::LIST_VALUE, 'zz-rows', 'q', ''], '><input', [CompiledView::LIST_VALUE, 'zz-rows', 'zz-otro', ''], '><option', [CompiledView::LIST_CHOICE, 'zz-rows', 'kind', 'selected', '"><script>zz(1)</script>', '', [], ''], '><option', [CompiledView::LIST_VALUE, 'zz-nadie', 'q', ''], '>', [CompiledView::FILTER_OPTIONS_CHOSEN, 'zz-rows', 'kind', []]]);
        $_GET = $previousGet;
        $check($visited === '<input value="&quot;&gt;&lt;script&gt;zz(1)&lt;/script&gt;" data-pcs-default=""><input><option selected="" data-pcs-default="0"><option><option value="a">A &amp; B</option>', 'c4b lo que trae la dirección, pedido por una vista manipulada, sale escapado, y solo de un parámetro que la lista lee', $dump($visited));
        SiteImporter::write($file, '{"parent":7,"pieces":["x"]}');
        $check($renderer()->renderPage('index') === $withValid, 'c5 y la vista vuelve sola al recompilarse');
        echoTerminal(' ');

        echoTerminal('[4/6] Los bytes que salen');
        $body = function (string $name, string $html) use ($view, $renderer): string {
            SiteImporter::write("{$view}/pages/{$name}.html", $html);
            //La primera vez, recién compilada; la segunda, leída del archivo.
            $first = $renderer()->renderPage($name);
            return $first === $renderer()->renderPage($name) ? (preg_match('/<body[^>]*>.*?(?=<script|<\/body>)/s', $first, $match) === 1 ? rtrim($match[0], "\n") : '') : 'DISTINTAS';
        };
        $latin = $body('latin', $page("Ol\xe9 <i title=\"<?\xe9\">\xed</i><pcs-text key=\"zz-\xe9\">\xe1</pcs-text> \xed<!-- \xf3 -->", '<meta charset="iso-8859-1"><title>T</title><link rel="icon" href="assets/' . "\xf1" . '.png">'));
        //El texto de la marca lo pinta su pintor, en UTF-8.
        $check($latin === "<body>Ol\xe9 <i title=\"<?\xe9\">\xed</i>\xc3\xa1 \xed<!-- \xf3 -->", 'd1 una página en Latin-1 sale con sus bytes', bin2hex($latin));
        $tags = $body('tags', $page('<p title="<? a <% b ?>">1 &lt;?</p>' . "<script>var a = '<?php x ?>\\n<% y %>'</script>"));
        $check(str_starts_with($tags, '<body><p title="<? a <% b ?>">1 &lt;?</p>'), 'd2 «<?» y «<%» en el texto del diseñador salen como texto', $tags);
        $newLines = $body('saltos', $page("\n<pcs-text key=\"zz\">a</pcs-text>\n\nb<pcs-text key=\"zz\">c</pcs-text> \nd<a title=\"<?\n\ne<%\nf\">g</a>\n"));
        $check($newLines === "<body>\na\n\nbc \nd<a title=\"<?\n\ne<%\nf\">g</a>", 'd3 los saltos de línea de detrás de una marca, de «<?» y de «<%» se sirven como los escribió el diseñador', $dump($newLines));
        $links = $body('enlaces', $page("<p>.</p><pcs-link page=\"index\">A</pcs-link>\n<a data-pcs-link=\"index\">B</a>\n<pre>1\n<pcs-text key=\"zz\">2</pcs-text>\n\n3</pre><i><pcs-text key=\"zz\"></pcs-text>\n</i>"));
        $check(preg_replace('/<a [^>]*>/', '<a>', $links) === "<body><p>.</p><a>A</a>\n<a>B</a>\n<pre>1\n2\n\n3</pre><i>\n</i>", 'd3b dos enlaces en dos renglones salen separados, y un <pre> con una marca conserva sus renglones', $dump($links));
        //Los controles de una lista que lee la dirección, compilados y pintados con ella.
        $at = function (string $html, array $query, string $head = '') use ($page, $site): array {
            $view = (new Compiler($site, ['index'], []))->compile($page($html, "<title>ZZ</title>{$head}"), Compiler::KIND_PAGE, 'index');
            $painted = (string) (new CompiledView($view['pieces']))->paint(new MarkContext($site, 'index', null, null, null, '', $query));
            return [CompiledView::describe($view['pieces']), $painted, \Dom\HTMLDocument::createFromString($painted, \LIBXML_NOERROR)];
        };
        $reading = '<div id="l" data-pcs-list="zz-rows" data-pcs-url><template><p>{{title}}</p></template></div>';
        [, $inData, $inDataTree] = $at("{$reading}<svg><script type=\"application/ld+json\"><input name=\"kind\" data-pcs-filter=\"l\"></script></svg>", ['kind' => 'x onfocus=zz(1)'], '<pcs-meta structured-data="off"></pcs-meta>');
        $check(str_contains($inData, ' value="x onfocus=zz(1)" data-pcs-default=""') && !str_contains($inData, 'PCSATTR') && $inDataTree->querySelector('[onfocus]') === null, 'd3c un campo dentro de lo que el framework puede sustituir (un <script> de datos): lo que trae la dirección sigue entre comillas', $dump(strstr($inData, '<svg')));
        $send = $at($reading . implode('', array_map(fn (string $type): string => "<input type=\"{$type}\" name=\"kind\" data-pcs-filter=\"l\">", ['submit', 'button', 'reset', 'image', 'file'])) . '<input type="date" name="kind" data-pcs-filter="l">', ['kind' => 'zz'])[1];
        $check(substr_count($send, ' value="zz"') === 1 && str_contains($send, '<input type="date" name="kind" data-pcs-filter="l" value="zz"'), 'd3d un botón con data-pcs-filter no recibe lo que pide la dirección; un campo en el que se escribe, sí', $dump(strstr($send, '<input')));
        $spaced = $at("{$reading}<select name=\"kind\" data-pcs-filter=\"l\"><option>Todos</option><option>&nbsp;&nbsp;Eventos</option></select>", ['kind' => 'Eventos'])[1];
        $check(str_contains($spaced, '<option selected="" data-pcs-default="0">&nbsp;&nbsp;Eventos</option>'), 'd3e una opción sangrada con &nbsp; y sin value se elige por su texto', $dump(strstr($spaced, '<select')));
        $field = '<form data-pcs-search="l"><input name="q"></form>';
        $twice = $at(str_replace(' data-pcs-url', '', $reading) . $reading . $field, ['q' => 'zz']);
        $check(!str_contains($twice[0], 'list-value') && !str_contains($twice[1], ' value="zz"') && str_contains($at($reading . $field, ['q' => 'zz'])[1], ' value="zz"'), 'd3f con dos listas del mismo id manda la primera, como en el JavaScript: si no lee la dirección, su campo no la enseña', $dump($twice[0]));
        $unicode = $body('unicode', $page("a\u{2028}b\u{2029}c 1.0 \u{1F600} \\u0041 \"x\""));
        $check($unicode === "<body>a\u{2028}b\u{2029}c 1.0 \u{1F600} \\u0041 \"x\"", 'd4 ni un separador de línea de Unicode, ni una barra, ni un número cambian al guardarse', $dump($unicode));
        $escaped = $body('escapes', $page('<a href="#a&amp;b\'c&quot;" title="&amp;\'">1</a><a data-pcs-link="index" class="k" style="background:url(\'assets/a&amp;b.png\'); content:\'&amp;amp;\'">2</a>'));
        $url = escape_html(baseurl("statics/{$site}/a&b.png"));
        $check(str_contains($escaped, '#a&amp;b&#039;c&quot;" title="&amp;\'">1</a>') && str_contains($escaped, " style=\"background:url(&#039;{$url}&#039;); content:&#039;&amp;amp;&#039;\" class=\"k\">2</a>"), 'd5 una dirección se escapa una vez, también dentro del style que escapa el pintor', $escaped);
        //Los blancos de los extremos de un texto traducible, fuera de la marca: con ellos dentro no casaría con su traducción.
        /** @var \ArrayObject<int,mixed> */
        $keys = new \ArrayObject();
        MarkRegistry::replace('pcs-text', function (array $attributes, string $content) use ($keys): string {
            $keys->append([$attributes['key'] ?? '', $content]);
            return "[{$content}]";
        });
        $written = [
            'atributo' => ['<span data-pcs-text="a">Hola </span><b>mundo</b>', '<span>[Hola] </span><b>mundo</b>', ['a', 'Hola']],
            'elemento' => ['<i>x</i><pcs-text key="b"> Hola </pcs-text><b>mundo</b>', '<i>x</i> [Hola] <b>mundo</b>', ['b', 'Hola']],
            'saltos tras otra marca' => ["<pcs-text key=\"c\">A\n</pcs-text><pcs-text key=\"c\">\n\tB C\n</pcs-text>\n<b>d</b>", "[A]\n\n\t[B C]\n\n<b>d</b>", ['c', 'A']],
            'solo blancos' => ["<i>x</i><pcs-text key=\"d\"> \n </pcs-text><b>y</b>", "<i>x</i> \n []<b>y</b>", ['d', '']],
            'un espacio duro es texto' => ["<i>x</i><pcs-text key=\"e\">\u{00A0}Hola\u{00A0}</pcs-text><b>y</b>", "<i>x</i>[&nbsp;Hola&nbsp;]<b>y</b>", ['e', "\u{00A0}Hola\u{00A0}"]],
            'sin blancos' => ["<i>x</i><pcs-text key=\"f\">Hola</pcs-text>\n<b>y</b>", "<i>x</i>[Hola]\n<b>y</b>", ['f', 'Hola']],
        ];
        $blanks = [];
        foreach (array_values($written) as $index => [$html, $expected, $call]) {
            $keys->exchangeArray([]);
            $got = str_replace("\u{00A0}", '&nbsp;', $body("blancos-{$index}", $page("<p>.</p>{$html}")));
            if ($got !== "<body><p>.</p>{$expected}" || array_slice($keys->getArrayCopy(), 0, 1) !== [$call]) {
                $blanks[array_keys($written)[$index]] = [$got, $keys->getArrayCopy()];
            }
        }
        $check($blanks === [], 'd6 los blancos de los extremos de un texto traducible se conservan fuera de la marca, en las dos formas; a la marca le llega recortado', $dump($blanks));
        echoTerminal(' ');

        echoTerminal('[5/6] Lo que hace una vista con la caché, el registro y los búferes');
        $siteCache = "{$cache}/{$site}";
        $hash = str_repeat('a', 24);
        $views = ["page-index-{$hash}.json", "page-index-{$hash}.php", "part-menu-{$hash}.json", "page-a--b-{$hash}.json.tmp-0123abcd"];
        $others = ['nota.txt', 'page-index.json', "otra-{$hash}.json", "page-index-{$hash}.json.bak"];
        $left = SiteImporter::removeTree($siteCache);
        foreach ([...$views, ...$others] as $name) {
            SiteImporter::write("{$siteCache}/{$name}", 'zz');
        }
        SiteImporter::write("{$siteCache}/carpeta/x", 'zz');
        $count = $renderer()->clearCache();
        $names = array_map(basename(...), glob("{$siteCache}/*") ?: []);
        $expected = [...$others, 'carpeta'];
        sort($expected);
        sort($names);
        $check($left === 0 && $count === 1 && $names === $expected, 'f1 vaciar la caché borra las vistas y sus temporales; lo demás se queda, y solo una carpeta cuenta como no borrada', $dump([$count, $names]));
        $left = SiteImporter::removeTree($siteCache);
        SiteImporter::write("{$root}/ajena/page-index-{$hash}.json", 'AJENO');
        $linked = symlink("{$root}/ajena", $siteCache);
        $linkCount = $renderer()->clearCache();
        $linkPage = $renderer()->paintPage('index');
        $check($left === 0 && $linked && $linkCount === 1 && $linkPage === null && array_map(basename(...), glob("{$root}/ajena/*") ?: []) === ["page-index-{$hash}.json"], 'f2 si la caché de un sitio es un enlace simbólico no se borra ni se escribe nada donde apunta, y cuenta como no vaciada', $dump([$linkCount, glob("{$root}/ajena/*")]));
        $check(unlink($siteCache), 'f3 el enlace de la prueba se quitó');
        //Una parte que se llama a sí misma muchas veces.
        SiteImporter::write("{$view}/pages/index.html", $page('<pcs-part name="bucle"></pcs-part>'));
        SiteImporter::write("{$view}/parts/bucle.html", '<p>x</p>');
        $partFile = $renderer()->compiled(Compiler::KIND_PART, 'bucle')['file'] ?? '';
        SiteImporter::write($partFile, CompiledView::write(array_fill(0, 500, [CompiledView::MARK, 'pcs-part', ['name' => 'bucle'], [], []]), '', []));
        $loop = $logged(fn (): string => $renderer()->renderPage('index'));
        $check(count($loop) === 1 && str_contains($loop[0], 'la parte «bucle» pasa de ' . SiteRenderer::MAX_PART_DEPTH . ' niveles o de ' . SiteRenderer::MAX_PART_RENDERS), 'f4 pasado el límite de partes, una sola entrada por página pintada', $dump([count($loop), array_slice($loop, 0, 2)]));
        $long = str_repeat('ñ', 5000);
        $flood = $logged(fn (): mixed => $renderer()->renderPart('bucle', new MarkContext($site, 'index')) . implode('', array_map(fn (int $i): string => MarkRegistry::render("{$long}{$i}", [], '', new MarkContext($site, 'index')), range(1, 200))));
        $check(count($flood) === MarkRegistry::MAX_REPORTS + 1 && str_contains($flood[MarkRegistry::MAX_REPORTS], 'hay más de ' . MarkRegistry::MAX_REPORTS . ' avisos en esta petición: los demás no se anotan.'), 'f5 en una petición se anotan ' . MarkRegistry::MAX_REPORTS . ' avisos, y uno que dice que hay más', $dump([count($flood), substr((string) end($flood), 0, 300)]));
        $check(str_contains($flood[0], '<' . str_repeat('ñ', MarkRegistry::REPORTED_NAME_LENGTH) . '…>') && !str_contains($flood[0], str_repeat('ñ', MarkRegistry::REPORTED_NAME_LENGTH + 1)), 'f6 un nombre largo se anota recortado', substr($flood[0], 0, 400));
        //Los estáticos de las partes, sin repetidas: el mismo orden que recorriéndolas una a una.
        foreach (['uno' => 'dos', 'dos' => 'uno', 'tres' => 'dos'] as $name => $inner) {
            SiteImporter::write("{$view}/parts/{$name}.html", "<link rel=\"stylesheet\" href=\"../assets/{$name}.css\"><pcs-part name=\"{$inner}\"></pcs-part>");
        }
        SiteImporter::write("{$view}/pages/index.html", $page('<pcs-part name="tres"></pcs-part><pcs-part name="uno"></pcs-part><pcs-part name="tres"></pcs-part>'));
        $wantedCss = array_map(fn (string $name): string => "statics/{$site}/{$name}.css", ['tres', 'uno', 'dos']);
        $goodInfo = $renderer()->pageInfo('index');
        $indexFile = $fileOf('index');
        $stored = CompiledView::read($indexFile);
        SiteImporter::write($indexFile, CompiledView::write(['x'], '', ['parts' => array_merge(array_fill(0, 120000, 'tres'), ['uno'])]));
        $start = hrtime(true);
        $slowInfo = $renderer()->pageInfo('index');
        $seconds = (hrtime(true) - $start) / 1e9;
        $check($stored !== null && ($goodInfo['css'] ?? null) === $wantedCss && ($slowInfo['css'] ?? null) === $wantedCss && $seconds < 1, 'f7 120.000 partes repetidas en los metadatos no gastan tiempo, y los estáticos salen en su orden', $dump([$goodInfo['css'] ?? null, $slowInfo['css'] ?? null, round($seconds, 2)]));
        //Un pintor de un proyecto que descuadra los búferes.
        $painters = [
            'lanza con uno abierto' => [function (): string {
                echo 'antes ';
                ob_start();
                echo 'dentro';
                throw new \RuntimeException('ZZ pintor');
            }, 'antes '],
            'deja uno abierto' => [function (): string {
                ob_start();
                echo 'dentro';
                return 'M';
            }, 'M'],
            'cierra uno de más' => [function (): string {
                ob_end_clean();
                return 'M';
            }, 'M'],
            'imprime y devuelve' => [function (): string {
                echo 'E';
                return 'M';
            }, 'EM'],
            'cierra el de la página' => [function (): string {
                ob_end_clean();
                ob_end_clean();
                return 'M';
            }, null],
            'cierra hasta los de fuera' => [function (): string {
                ob_end_clean();
                ob_end_clean();
                ob_end_clean();
                ob_end_clean();
                return 'M';
            }, null],
        ];
        $unbalanced = [];
        foreach ($painters as $case => [$painter, $expected]) {
            $name = 'pcs-zz-' . count($unbalanced) . '-' . substr(md5($case), 0, 6);
            MarkRegistry::register($name, $painter);
            ob_start();
            $inside = ob_get_level();
            $html = (new CompiledView(['A', [CompiledView::OPEN], 'B', [CompiledView::MARK, $name, [], [], []], 'C', [CompiledView::CLOSE, 'pcs-link', ['page' => 'index'], []], 'D']))->paint(new MarkContext($site, 'index'));
            $isLevel = ob_get_level() === $inside;
            $leaked = ob_get_clean();
            $got = $html !== null && preg_match('/^A<a href="[^"]*" aria-current="page">B(.*)C<\/a>D$/s', $html, $match) === 1 ? $match[1] : $html;
            $unbalanced[$case] = $got === $expected && $isLevel && $leaked === '' ? null : [$got, $isLevel, $leaked];
        }
        $blamed = array_filter($logLines(), fn (string $line): bool => str_contains($line, 'cierra búferes de salida que no son suyos'));
        $check(array_filter($unbalanced) === [] && count($blamed) === 2, 'f8 un pintor que lanza con un búfer abierto, lo deja o cierra uno de más no descuadra la página; si cierra el de la página, no se pinta y los de fuera siguen', $dump([array_filter($unbalanced), count($blamed)]));
        ResourceRegistry::register(new ResourceContract('zz-abre', ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'x']], function (int $count): array {
            ob_start();
            return [];
        }));
        $level = ob_get_level();
        $check((new CompiledView(['A', [CompiledView::LISTING, 'zz-abre', [], [], [], [], 'k'], 'B']))->paint(new MarkContext($site, 'index')) === null && ob_get_level() === $level, 'f9 y si lo descuadra otra cosa, la vista lo ve al acabar: no se pinta a medias');
        //Lo más hondo que se guarda se puede leer.
        $deepest = ['x'];
        for ($depth = 2; $depth < CompiledView::MAX_DEPTH; $depth++) {
            $deepest = [$deepest];
        }
        SiteImporter::write("{$root}/hondo.json", CompiledView::write($deepest, '', []));
        $tooDeep = false;
        try {
            CompiledView::write([$deepest], '', []); //RETORNO-IGNORADO: tiene que lanzar
        } catch (\JsonException) {
            $tooDeep = true;
        }
        $check((CompiledView::read("{$root}/hondo.json")['pieces'] ?? null) === $deepest && $tooDeep, 'f10 lo más hondo que se deja guardar se puede leer');
        $tooBig = false;
        try {
            CompiledView::write([str_repeat('x', CompiledView::MAX_BYTES)], '', []); //RETORNO-IGNORADO: tiene que lanzar
        } catch (\RuntimeException) {
            $tooBig = true;
        }
        SiteImporter::write("{$root}/grande.json", '{"parent":"","pieces":["' . str_repeat('x', CompiledView::MAX_BYTES) . '"]}');
        $check($tooBig && CompiledView::read("{$root}/grande.json") === null, 'f11 una vista de más de MAX_BYTES ni se guarda ni se lee');
        $largest = '<div class="zz"><h2>Título</h2><p>Un párrafo & «texto».</p><a href="index.html">Ver</a><img src="assets/a.png"></div>' . "\n";
        $sizes = [];
        foreach (['utf-8' => $largest, 'iso-8859-1' => mb_convert_encoding($largest, 'ISO-8859-1', 'UTF-8'), 'solo &' => '&', 'solo comillas en un atributo' => '"', 'solo caracteres de control' => "\x01"] as $charset => $block) {
            $block = str_contains($charset, 'atributo') ? "<p title='" . str_repeat('"', 4096) . "'>x</p>" : $block;
            $html = '<!DOCTYPE html><html><head><meta charset="' . ($charset === 'iso-8859-1' ? $charset : 'utf-8') . "\"><title>t</title></head><body>" . str_repeat($block, intdiv(\PiecesPHP\PublicSite\MarkRules::PAGE_MAX_BYTES, strlen($block))) . '</body></html>';
            $sizes[$charset] = round(strlen(CompiledView::write((new Compiler($site, ['index'], []))->compile($html, Compiler::KIND_PAGE, 'index')['pieces'], '', [])) / 1048576, 2);
        }
        $check(array_filter($sizes, fn (float $size): bool => $size > 16) === [], 'f12 la página más grande que se importa cabe, también en el peor caso: todo se sirve', $dump($sizes));
        echoTerminal(' ');

        //Un pintor que cierra de más dentro de una parte: sus dos búferes, el de la marca de la parte y el de la página.
        SiteImporter::write("{$view}/parts/cierra.html", 'P<pcs-zz-cierra></pcs-zz-cierra>Q');
        $closes = new \ArrayObject([0]);
        MarkRegistry::register('pcs-zz-cierra', function () use ($closes): string {
            for ($i = 0; $i < $closes[0]; $i++) {
                ob_end_clean();
            }
            return 'M';
        });
        $inPart = [];
        foreach ([0 => 'APMQB', 1 => 'APMQB', 2 => 'AB', 3 => 'AB', 4 => null, 5 => null] as $count => $expected) {
            $closes[0] = $count;
            ob_start();
            $level = ob_get_level();
            $html = (new CompiledView(['A', [CompiledView::MARK, 'pcs-part', ['name' => 'cierra'], [], []], 'B']))->paint(new MarkContext($site, 'index', $renderer()));
            $isLevel = ob_get_level() === $level;
            $leaked = ob_get_clean();
            if ($html !== $expected || !$isLevel || $leaked !== '') {
                $inPart[$count] = [$html, $isLevel, $leaked];
            }
        }
        $closes[0] = 4;
        $cutEntries = $logged(function () use ($renderer, $site): void {
            ob_start();
            (new CompiledView([[CompiledView::MARK, 'pcs-part', ['name' => 'cierra'], [], []]]))->paint(new MarkContext($site, 'index', $renderer())); //RETORNO-IGNORADO: aquí se mira el registro
            ob_end_clean();
        });
        $check($inPart === [] && count($cutEntries) === 1 && str_contains($cutEntries[0], 'la marca <pcs-zz-cierra> cierra búferes'), 'g1 si un pintor cierra los búferes de la página desde una parte, falla la página entera, con una sola entrada que dice qué marca fue: nunca sale cortada', $dump([$inPart, $cutEntries]));
        $closes[0] = 2;
        $sameFile = $renderer()->compiled(Compiler::KIND_PART, 'cierra')['file'] ?? '';
        $inode = fn (string $path): array => [fileinode($path), sha1_file($path)];
        clearstatcache();
        $inodeBefore = $inode($sameFile);
        $before = SiteRenderer::compilations();
        $painter = $renderer();
        $many = $logged(fn (): string => implode('', array_map(fn (): string => $painter->renderPart('cierra', new MarkContext($site, 'index', $painter)), range(1, 150))));
        clearstatcache();
        $check(count($many) === MarkRegistry::MAX_REPORTS + 1 && SiteRenderer::compilations() === $before + 1 && $inode($sameFile) === $inodeBefore, 'g2 una parte que falla siempre: se compila una vez por petición, no se reescribe si sale igual, y sus entradas tienen el mismo tope', $dump([count($many), SiteRenderer::compilations() - $before]));
        SiteImporter::write("{$view}/parts/problemas.html", implode("\n", array_map(fn (int $i): string => "<a href=\"zz-no-{$i}.html\">x</a>", range(1, 70))));
        $problems = $logged(function () use ($renderer, $site): void {
            $painter = $renderer();
            foreach (range(1, 60) as $i) {
                MarkRegistry::render('pcs-zz-nadie', [], '', new MarkContext($site, 'index')); //RETORNO-IGNORADO: gasta el tope
            }
            $painter->renderPart('problemas', new MarkContext($site, 'index', $painter)); //RETORNO-IGNORADO: compila la parte
        });
        $check(count(array_filter($problems, fn (string $line): bool => str_contains($line, 'problemas.html, línea'))) === 70, 'g3 los problemas de compilación se anotan todos aunque la petición ya haya llegado al tope: no se vuelven a decir', $dump(count($problems)));
        echoTerminal(' ');

        echoTerminal('[6/6] Las url() de un CSS');
        $compiler = new Compiler($site, ['index'], []);
        $rewrite = new \ReflectionMethod(Compiler::class, 'rewriteCssUrls');
        $rewriteOne = new \ReflectionMethod(Compiler::class, 'rewriteUrl');
        $argument = new \ReflectionMethod(Compiler::class, 'argumentPieces');
        $pattern = fn (string $css): string => (string) preg_replace_callback('/url\(\s*+([\'"]?)([^\'")]++)\1\s*+\)/i', fn (array $match): string => 'url(' . $match[1] . $rewriteOne->invoke($compiler, $match[2], false) . $match[1] . ')', $css);
        $different = [];
        $pieces = ['url(', 'URL( ', 'url', '(', ')', "'", '"', ' ', "\n", "\v", 'assets/a.png', 'x', '', 'assets/b.png)', "'assets/c.png'", '"assets/d.png" )', "\xa0", ';'];
        mt_srand(108);
        for ($i = 0; $i < 20000; $i++) {
            $css = '';
            for ($j = mt_rand(1, 14); $j > 0; $j--) {
                $css .= $pieces[mt_rand(0, count($pieces) - 1)];
            }
            if ($argument->invoke($compiler, $rewrite->invoke($compiler, $css)) !== $argument->invoke($compiler, $pattern($css))) {
                $different[] = $css;
            }
        }
        $check($different === [], 'e1 dan lo mismo que la expresión de siempre en 20.000 combinaciones', $dump(array_slice($different, 0, 5)));
        $times = [];
        foreach (['sin cerrar' => str_repeat('url(', 200000), 'comilla lejana' => str_repeat('url(x ', 130000) . "'", 'con comilla' => str_repeat("url('x ", 110000), 'blancos' => 'url(' . str_repeat(' ', 800000)] as $case => $css) {
            $start = hrtime(true);
            $same = $rewrite->invoke($compiler, $css) === $css;
            $times[$case] = [$same, round((hrtime(true) - $start) / 1e9, 2)];
        }
        $check(array_filter($times, fn (array $time): bool => !$time[0] || $time[1] > 2) === [], 'e2 800 KB de «url(» sin cerrar se reescriben en menos de 2 s (antes, 27)', $dump($times));
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        ResourceRegistry::swapForTesting($previousResources);
        //RETORNO-IGNORADO: devuelve las de la prueba; aquí se reponen las que había.
        MarkRegistry::swapForTesting($previousMarks);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal(" BALANCE FINAL: {$passed}/{$total} PASADAS ");
    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La vista compilada del sitio público son datos (ADR 0108): un .php en la caché no se ejecuta, un JSON manipulado no pinta nada, el compilador solo da las operaciones del conjunto, los bytes de una página no cambian y las url() de un CSS se leen de una pasada.')->setEffects([CliActions::EFFECT_NONE])->register();
