<?php

//Lo que se le dice al diseñador de un fallo: una vez, en su línea y lo mismo en la importación que en CHECK.html.
//@areas nucleo

use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteLint;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/public-site-designer', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteDesigner] Los fallos de un molde, los formularios y los recursos que no hay, en las dos puertas\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, mixed $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            $text = is_string($detail) ? $detail : (string) json_encode($detail, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($text !== '' ? ' — ' . mb_substr($text, 0, 1500) : ''));
        }
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-designer-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $checkJs = (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/pcs/check.js');
    $page = fn (string $body, string $up = ''): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\"{$up}.pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n";

    //El cuerpo empieza en la línea 5. Lo que dicen las dos de ese archivo: [nivel, línea, texto].
    $both = function (string $body, string $file = 'index.html') use ($root, $page, $checkJs): array {
        static $number = 0;
        $folder = "{$root}/p" . ++$number;
        SiteImporter::write("{$folder}/site/index.html", $page('<p>ZZ</p>'));
        SiteImporter::write("{$folder}/site/about.html", $page('<p>ZZ acerca</p>'));
        SiteImporter::write("{$folder}/site/{$file}", $page($body, str_repeat('../', substr_count($file, '/'))));
        SiteImporter::write("{$folder}/pcs.json", '{"name":"zz-designer","formatVersion":4,"served":["documentos/"],"files":{}}');
        foreach (DesignerKit::dataScripts() as $relative => $script) {
            SiteImporter::write("{$folder}/site/{$relative}", $script);
        }
        $server = (new SiteImporter($folder, 'zz-designer', "{$root}/view", "{$root}/statics", "{$root}/backups"))->check();
        $files = ['pcs.json' => ['text' => (string) file_get_contents("{$folder}/pcs.json")]];
        foreach (PublicSite::filesIn("{$folder}/site") as $relative) {
            $files["site/{$relative}"] = ['text' => (string) file_get_contents("{$folder}/site/{$relative}")];
        }
        $script = 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))})';
        $process = proc_open(['node', '-e', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $kit = null;
        if (is_resource($process)) {
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y cada caso cae.
            fwrite($pipes[0], (string) json_encode(['check' => $checkJs, 'files' => $files, 'rules' => MarkRules::rules()], \JSON_UNESCAPED_UNICODE));
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y cada caso cae.
            fclose($pipes[0]);
            $kit = json_decode((string) stream_get_contents($pipes[1]), true);
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y cada caso cae.
            fclose($pipes[1]);
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y cada caso cae.
            proc_close($process);
        }
        $of = fn (?array $problems): array => array_map(fn (array $p): array => [$p['level'], $p['line'], "{$p['message']} | {$p['fix']}"], array_values(array_filter($problems ?? [['level' => 'node no contestó', 'file' => "site/{$file}", 'line' => 0, 'message' => '', 'fix' => '']], fn (array $p): bool => $p['file'] === "site/{$file}")));
        return ['server' => $of($server), 'kit' => $of($kit)];
    };
    $lines = fn (array $problems): array => array_map(fn (array $p): string => "{$p[0]} {$p[1]}", $problems);

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = SiteContract::swapForTesting(null);
    try {
        $fields = ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'ZZ'], 'link' => ['type' => ResourceContract::TYPE_URL, 'example' => '#'], 'body' => ['type' => ResourceContract::TYPE_HTML, 'example' => '<p>ZZ</p>']];
        ResourceRegistry::register(new ResourceContract('zz-items', $fields, fn (int $count): array => [], [], fn (int $offset, int $limit, string $query): array => []));

        echoTerminal('[1/4] Un error en el molde de una lista: una vez, y en su línea');
        //Cada molde empieza en la línea 7, y el fallo está donde dice el número. Con una etiqueta partida en varios renglones delante.
        $split = "<b\n  class=\"zz\"\n  title=\"ZZ\"\n>a</b>\n";
        $molds = [
            'un dato en un evento' => ["{$split}<b onclick=\"{{title}}\">b</b>", 11],
            'en un estilo' => ["{$split}<b style=\"{{title}}\">b</b>", 11],
            'en srcdoc' => ["{$split}<iframe srcdoc=\"{{title}}\"></iframe>", 11],
            'en el src de un <iframe>' => ["{$split}<iframe src=\"{{link}}\"></iframe>", 11],
            'en un <script>' => ["{$split}<script>{{title}}</script>", 11],
            'en un <noscript>' => ["{$split}<noscript>{{title}}</noscript>", 11],
            'en un atributo dentro de un <noscript>' => ["{$split}<noscript><p title=\"{{title}}\">b</p></noscript>", 11],
            'dos datos en un evento' => ["{$split}<b onclick=\"{{title}}{{link}}\">b</b>", 11],
            'en un <xmp>' => ["{$split}<xmp>{{title}}</xmp>", 11],
            'decidiendo el esquema' => ["{$split}<a href=\"{{link}}:x\">b</a>", 11],
            'en el nombre de un atributo' => ["{$split}<b {{title}}=\"1\">b</b>", 11],
            'en un comentario' => ["{$split}<!-- x\n{{title}} --><b>b</b>", 11],
            'en un comentario mal escrito' => ["{$split}<!{{title}}><b>b</b>", 11],
            'un campo que no existe, en un texto' => ["{$split}<p>\n\n{{titulo}}</p>", 13],
            'un campo que no existe, en un atributo' => ["{$split}<p\n title=\"{{titulo}}\">b</p>", 11],
            'un campo que no existe, en una <template> de dentro' => ["{$split}<template>\n<i>{{titulo}}</i></template>", 12],
            'un campo que no existe, dos veces' => ["{$split}<i title=\"{{titulo}}\">{{titulo}}</i>\n<i>{{titulo}}</i>", 11],
            'un campo html' => ["{$split}<p>\n{{body}}</p>", 12],
            'una marca' => ["{$split}<pcs-link page=\"about\">b</pcs-link>", 11],
            'un enlace a una página que no existe' => ["{$split}<a href=\"zz-nada.html\">b</a>", 11],
            'en una <template> de dentro' => ["{$split}<template>\n<i\n title=\"ZZ\">i</i>\n<b onclick=\"{{title}}\">b</b></template>", 14],
        ];
        $forms = ['data-pcs-list' => ['<div data-pcs-list="zz-items">', '</div>'], 'pcs-list' => ['<pcs-list resource="zz-items">', '</pcs-list>']];
        foreach ($molds as $what => [$mold, $line]) {
            $got = [];
            foreach ($forms as $form => [$open, $close]) {
                $found = $both("{$open}\n<template>\n{$mold}\n</template>{$close}");
                $got[$form] = [$lines($found['server']), $lines($found['kit']), $found['server'], $found['kit']];
            }
            $wanted = ["error {$line}"];
            $check(array_filter($got, fn (array $one): bool => $one[0] !== $wanted || $one[1] !== $wanted) === [], "a {$what}: un error, en la {$line}, en las dos", $got);
        }
        $clean = $both("<div data-pcs-list=\"zz-items\">\n<template>\n{$split}<p title=\"{{title}}\">{{title}}</p></template></div>");
        $check($clean === ['server' => [], 'kit' => []], 'a2 el mismo molde sin fallo no dice nada', $clean);
        $two = $both("<div data-pcs-list=\"zz-items\">\n<template>\n{$split}<b onclick=\"{{title}}\">b</b>\n<b style=\"{{title}}\">b</b></template></div>");
        $check($lines($two['server']) === ['error 11', 'error 12'] && $lines($two['kit']) === ['error 11', 'error 12'], 'a3 dos fallos, dos errores', $two);
        //Las que no son el molde: la del vacío, la de antes de buscar y una suelta, con otra <template> dentro.
        $loose = "{$split}<a href=\"zz-nada.html\">b</a>\n<pcs-link page=\"about\">b</pcs-link>\n<template>\n<i\n title=\"ZZ\">i</i>\n<a data-pcs-link=\"about\">b</a></template>";
        $states = ['data-pcs-empty' => ['<div data-pcs-list="zz-items"><template><b>b</b></template>', '</div>'], 'data-pcs-initial' => ['<div data-pcs-list="zz-items"><template><b>b</b></template>', '</div>'], '' => ['<div>', '</div>']];
        foreach ($states as $state => [$open, $close]) {
            $found = (new Compiler('zz-designer', ['index', 'about'], []))->compile($page("{$open}\n<template {$state}>\n{$loose}\n</template>{$close}"), Compiler::KIND_PAGE, 'index')['problems'];
            $check(array_column($found, 'line') === [11, 12, 16], 'a5 en una <template ' . ($state !== '' ? $state : 'suelta') . '>, cada error en su línea', $found);
        }
        //Entradas y no memoria: con la suma de las de dentro serían 45.150.
        $levels = 300;
        $molds = SiteLint::molds(implode('', array_map(fn (int $i): string => "<template><b>{{f{$i}}}</b>", range(1, $levels))) . str_repeat('</template>', $levels))['molds'];
        $check(count($molds) === $levels && array_sum(array_map(fn (array $mold): int => count($mold['fields']), $molds)) === $levels, 'a6 con muchas <template> anidadas, cada una guarda solo sus campos', array_sum(array_map(fn (array $mold): int => count($mold['fields']), $molds)));
        $many = implode("\n", array_map(fn (int $i): string => "<template>{{title}}\n{{f{$i}}}</template>", range(1, 1500)));
        $start = microtime(true);
        $found = array_column((new Compiler('zz-designer', ['index'], []))->compile($page("<div data-pcs-list=\"zz-items\">\n<template>\n{$many}\n</template></div>"), Compiler::KIND_PAGE, 'index')['problems'], 'line');
        $check(count($found) === 1500 && array_unique(array_map(fn (int $i, int $line): int => $line - 2 * $i, array_keys($found), $found)) === [$found[0]], 'a7 con muchas <template> y un campo mal escrito en cada una, cada error en su línea', [count($found), round(microtime(true) - $start, 2)]);
        echoTerminal('      (' . round(microtime(true) - $start, 2) . ' s)');
        $record = (new Compiler('zz-designer', ['index', 'ficha'], [], ['zz-items' => 'ficha']))->compile(str_replace('<head>', '<head><meta name="pcs-record" content="zz-items">', $page("<div data-pcs-record=\"zz-items\">\n<template>\n{$split}<b onclick=\"{{title}}\">b</b></template></div>")), Compiler::KIND_PAGE, 'ficha')['problems'];
        $check(array_column($record, 'line') === [11], 'a4 en el molde de una ficha, igual', $record);
        echoTerminal(' ');

        echoTerminal('[2/4] A dónde va un formulario o su botón');
        $rootText = fn (string $what, string $value, string $attribute, string $written): string => "{$what} va a «{$value}»: con «/» delante, el sitio no la convierte en la dirección de la página y la vista previa no la abre. | Escribe la ruta desde esta página, como en un enlace: {$attribute}=\"{$written}\".";
        $serverText = fn (string $what, string $value): string => "{$what} va a «{$value}», una dirección del servidor: el sitio la deja tal cual y la vista previa no la abre. | Si es una página del sitio, escribe su archivo, como en un enlace. Si es un envío, usa <pcs-form> con la acción que te dé el equipo del proyecto; y si la dirección te la dio él, déjala.";
        $input = '<input name="q"><button>b</button>';
        $cases = [
            'action a una página, con «/»' => ["<form action=\"/about.html\">{$input}</form>", [['aviso', 5, $rootText('El formulario', '/about.html', 'action', 'about.html')]]],
            'action a la portada con «/»' => ["<form action=\"/?a=1\">{$input}</form>", [['aviso', 5, $rootText('El formulario', '/?a=1', 'action', 'index.html')]]],
            'action a una ruta del servidor' => ["<form action=\"/buscar\">{$input}</form>", [['aviso', 5, $serverText('El formulario', '/buscar')]]],
            'la búsqueda de una lista, que no navega' => ["<div id=\"zz-l\" data-pcs-list=\"zz-items\"><template><b>{{title}}</b></template></div><form data-pcs-search=\"zz-l\" action=\"/\">{$input}</form>", []],
            'action con POST' => ["<form method=\"post\" action=\"/about.html\">{$input}</form>", [['aviso', 5, $serverText('El formulario', '/about.html')]]],
            'action a lo que sirve el proyecto' => ["<form action=\"/documentos/x\">{$input}</form>", []],
            'action a otro dominio' => ["<form action=\"https://www.google.com/search\">{$input}</form>", []],
            'action bien' => ["<form action=\"about.html\">{$input}</form>", []],
            'formaction bien' => ["<form action=\"about.html\">{$input}<button formaction=\"index.html\">c</button></form>", []],
            'formaction a una página que no existe' => ["<form action=\"about.html\">\n<button formaction=\"zz-nada.html\">c</button></form>", [['error', 6, 'El formulario va a la página «zz-nada», que no existe. | Crea site/zz-nada.html o corrige el nombre.']]],
            'formaction con «/»' => ["<form action=\"about.html\">\n<input type=\"submit\" formaction=\"/about.html\"></form>", [['aviso', 6, $rootText('El botón', '/about.html', 'formaction', 'about.html')]]],
            'formaction de un formulario POST' => ["<form method=\"post\" action=\"https://zz.test/x\">\n<button formaction=\"/borrar\">c</button></form>", [['aviso', 6, $serverText('El botón', '/borrar')]]],
            'formaction con su formmethod' => ["<form method=\"post\" action=\"https://zz.test/x\">\n<button formmethod=\"get\" formaction=\"zz-nada.html\">c</button></form>", [['error', 6, 'El formulario va a la página «zz-nada», que no existe. | Crea site/zz-nada.html o corrige el nombre.']]],
        ];
        foreach ($cases as $what => [$body, $wanted]) {
            $found = $both($body);
            $found = array_map(fn (array $problems): array => array_values(array_filter($problems, fn (array $p): bool => !str_contains($p[2], 'zz.test'))), $found);
            $check($found === ['server' => $wanted, 'kit' => $wanted], "b {$what}", $found);
        }
        $nested = $both("<form action=\"/about.html\">{$input}</form>\n<form action=\"../../../about.html\">{$input}</form>\n<form action=\"../../about.html\">{$input}<button formaction=\"../../../about.html\">c</button></form>", 'pages/temas/uno.html');
        $check($nested['server'] === $nested['kit'] && $lines($nested['server']) === ['aviso 5', 'error 6', 'error 7'] && $nested['server'][0][2] === $rootText('El formulario', '/about.html', 'action', '../../about.html'), 'b2 en una página de carpeta, con su ruta; y un formaction que sube de más también se dice', $nested);
        $compiled = (new Compiler('zz-designer', ['index', 'about'], [], [], ['documentos/']))->compile($page("<form action=\"about.html\"><button id=\"a\" formaction=\"index.html?x=1\">c</button></form><form method=\"post\"><button id=\"b\" formaction=\"index.html\">c</button><button id=\"c\" formmethod=\"get\" formaction=\"about.html\">c</button></form><template><form><button formaction=\"about.html\">c</button></form></template>"), Compiler::KIND_PAGE, 'index');
        $text = \PiecesPHP\PublicSite\CompiledView::describe($compiled['pieces']);
        $check($compiled['problems'] === [] && str_contains($text, 'id="a" formaction="«page \'index\', \'\'»"') && str_contains($text, 'id="b" formaction="index.html"') && str_contains($text, 'formmethod="get" formaction="«page \'about\', \'\'»"') && str_contains($text, '<template><form><button formaction="«page \'about\', \'\'»"'), 'b3 el formaction que abre una página lleva su dirección, sin su «?…», también en una <template>; el de un envío con POST, tal cual', $text);
        echoTerminal(' ');

        echoTerminal('[3/4] La línea en blanco de un <pre>');
        $pre = (new Compiler('zz-designer', ['index'], []))->compile($page("<pre class=\"a>b\">\n\nuno</pre><pre>\ndos</pre><pre>tres</pre><textarea>\n\n\ncuatro</textarea><script>var zz = '<pre>\n'</script><!-- <pre>\n --><p title=\"<pre>\n\">p</p>"), Compiler::KIND_PAGE, 'index');
        $text = \PiecesPHP\PublicSite\CompiledView::describe($pre['pieces']);
        $check(str_contains($text, "<pre class=\"a>b\">\n\nuno</pre><pre>dos</pre><pre>tres</pre><textarea>\n\n\ncuatro</textarea>"), 'c1 sale como se escribió; la que no la tenía, sin ella', $text);
        $check(str_contains($text, "var zz = '<pre>\n'</script>") && str_contains($text, "<!-- <pre>\n -->") && str_contains($text, "title=\"<pre>\n\""), 'c2 y un «<pre>» dentro de un script, de un comentario o de un atributo no se toca', $text);
        $leading = new \ReflectionMethod(Compiler::class, 'withLeadingNewLines');
        $limits = array_map(ini_get(...), ['pcre.backtrack_limit' => 'pcre.backtrack_limit', 'pcre.jit' => 'pcre.jit']);
        ini_set('pcre.jit', '0'); //RETORNO-IGNORADO: con el JIT puesto, c5 no caería al quitar la guarda
        ini_set('pcre.backtrack_limit', '60'); //RETORNO-IGNORADO: si no bajara, c5 no caería al quitar la guarda
        $big = str_repeat('a', 200);
        $wanted = "<script>{$big}</script><style>{$big}</style><!--{$big}--><p title=\"{$big}\"></p><pre>\n\nx</pre>";
        $got = $leading->invoke(null, str_replace("<pre>\n\n", "<pre>\n", $wanted));
        foreach ($limits as $name => $value) {
            ini_set($name, (string) $value); //RETORNO-IGNORADO: es el que había
        }
        $check($got === $wanted, 'c5 un script, un estilo o un comentario más grandes que lo que aguanta una expresión regular no se llevan la línea', mb_substr((string) $got, -60));
        $custom = $leading->invoke(null, "<style-x><pre>\nx</pre></style-x><pre-x>\nx</pre-x>");
        $check($custom === "<style-x><pre>\n\nx</pre></style-x><pre-x>\nx</pre-x>", 'c6 <style-x> no es <style> ni <pre-x> es <pre>', $custom);
        $part = (new Compiler('zz-designer', ['index'], ['zz']))->compile("<pre>\n\nuno</pre>", Compiler::KIND_PART, 'zz');
        $check(\PiecesPHP\PublicSite\CompiledView::describe($part['pieces']) === "<pre>\n\nuno</pre>", 'c3 también en una parte', $part['pieces']);
        $state = (new Compiler('zz-designer', ['index'], []))->compile($page("<div data-pcs-list=\"zz-items\"><template><b>{{title}}</b></template><template data-pcs-empty><pre>\n\nnada</pre></template></div>"), Compiler::KIND_PAGE, 'index');
        $check(str_contains(\PiecesPHP\PublicSite\CompiledView::describe($state['pieces']), "<pre data-pcs-item=\"\">\n\nnada</pre>]"), 'c4 y en el vacío de una lista', \PiecesPHP\PublicSite\CompiledView::describe($state['pieces']));
        echoTerminal(' ');

        echoTerminal('[4/4] Un recurso que no existe');
        $asked = ['<div data-pcs-list="zz-nada"><template><b>b</b></template></div>', '<pcs-list resource="zz-nada"><template><b>b</b></template></pcs-list>'];
        $messages = fn (): array => array_map(fn (string $body): array => array_column((new Compiler('zz-designer', ['index'], []))->compile($page($body), Compiler::KIND_PAGE, 'index')['problems'], 'message'), $asked);
        $some = $messages();
        $check(array_filter($some, fn (array $one): bool => count($one) !== 1 || !str_contains($one[0], 'pide un recurso que no existe (') || !str_contains($one[0], 'zz-items')) === [], 'd1 con recursos, los nombra', $some);
        foreach (array_keys(ResourceRegistry::all()) as $name) {
            //RETORNO-IGNORADO: la lista vacía se comprueba debajo.
            ResourceRegistry::remove($name);
        }
        $none = $messages();
        $none[] = array_column((new Compiler('zz-designer', ['index', 'ficha'], [], ['zz-nada' => 'ficha']))->compile(str_replace('<head>', '<head><meta name="pcs-record" content="zz-nada">', $page('<div data-pcs-record="zz-nada"><template><b>b</b></template></div>')), Compiler::KIND_PAGE, 'ficha')['problems'], 'message');
        $check(ResourceRegistry::all() === [] && array_filter($none, fn (array $one): bool => count($one) !== 1 || !str_contains($one[0], 'no existe: este proyecto no tiene ninguno registrado') || str_contains($one[0], '()')) === [], 'd2 sin ninguno, lo dice con palabras, sin un paréntesis vacío', $none);
        $found = $both($asked[0]);
        $check(count($found['server']) === 1 && count($found['kit']) === 1 && !str_contains($found['server'][0][2] . $found['kit'][0][2], ' ()'), 'd3 y en las dos puertas', $found);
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

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Lo que se le dice al diseñador en la importación y en CHECK.html: un error de un molde, una vez y en su línea; a dónde va un formulario o su botón; la línea en blanco de un <pre>; y un recurso que no existe.')->setEffects([CliActions::EFFECT_NONE])->register();
