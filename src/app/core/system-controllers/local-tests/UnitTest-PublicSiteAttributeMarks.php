<?php

//Las marcas por atributo (data-pcs-link, data-pcs-text…): dan el mismo HTML que la marca de siempre, servido y en la vista
//previa, y los mismos problemas en las dos puertas. Sin navegador se dice qué se omite; lo demás corre igual.
//@areas nucleo

use PiecesPHP\PublicSite\CompiledView;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\FormActionRegistry;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteLint;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/public-site-attribute-marks', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteAttributeMarks] Las marcas por atributo del sitio por marcas\e[39m");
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
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $kit = DesignerKit::KIT_DIRECTORY;
    $checkSource = (string) file_get_contents("{$kit}/pcs/check.js");
    //Los problemas de CHECK de unos archivos, y si algo lanza, el error.
    $runCheck = function (array $files, ?array $rules = null) use ($checkSource): array {
        $script = 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};let r;try{new Function("module",a.check)(m);r=m.exports.run(a.files,a.rules).problems}catch(e){r=[{level:"error",file:"-",line:0,message:String(e),fix:""}]}process.stdout.write(JSON.stringify(r))})';
        $process = proc_open(['node', '-e', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return [];
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y se lanza abajo.
        fwrite($pipes[0], (string) json_encode(['check' => $checkSource, 'files' => $files, 'rules' => $rules ?? MarkRules::rules()], JSON_UNESCAPED_UNICODE));
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y se lanza abajo.
        fclose($pipes[0]);
        $decoded = json_decode((string) stream_get_contents($pipes[1]), true);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y se lanza abajo.
        proc_close($process);
        if (!is_array($decoded)) {
            throw new \RuntimeException('check.js no devolvió nada con node');
        }
        return $decoded;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-attributes-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $write = fn (string $file, string $content) => SiteImporter::write("{$root}/{$file}", $content);
    //La página va igual en las dos formas; lo que cambia es $body. Los scripts miran qué está ya pintado, y cuándo.
    $page = fn (string $body): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script>\n"
        . "<script>document.addEventListener('DOMContentLoaded', function () { document.body.setAttribute('data-zz-ready', [document.querySelectorAll('a.zz-link:not([data-pcs-link])').length, document.querySelectorAll('form').length, document.querySelectorAll('[data-pcs-link], [data-pcs-form], [data-pcs-text], [data-pcs-image]').length].join()) })</script>\n"
        . "</head>\n<body>\n<pcs-part name=\"menu\"></pcs-part>\n<script>document.body.setAttribute('data-zz-early', document.querySelectorAll('nav a.zz-link:not([data-pcs-link])').length)</script>\n<main>\n{$body}\n<script>document.body.setAttribute('data-zz-inline', document.querySelectorAll('main a.zz-link:not([data-pcs-link])').length)</script>\n</main>\n</body>\n</html>\n";
    $partScript = "<script>document.body.setAttribute('data-zz-part', document.querySelectorAll('nav a.zz-link:not([data-pcs-link])').length)</script>";
    $menu = [
        '<nav><pcs-link page="index" class="zz-link" current-class="zz-on"><pcs-text key="zz-home">Inicio</pcs-text></pcs-link></nav>' . $partScript,
        '<nav><a href="index.html" class="zz-link" data-pcs-link="index" data-pcs-current-class="zz-on" data-pcs-text="zz-home">Inicio</a></nav>' . $partScript,
    ];

    $previousMarks = MarkRegistry::swapForTesting(null);
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = SiteContract::swapForTesting(null);
    $previousHandled = SiteContract::swapHandledForTesting(null);
    try {
        SiteImporter::ensureDirectory($root);
        $write('box.js', "PCSPreview.define('pcs-zz-box', function (element) {\n\tvar box = document.createElement('section')\n\tbox.className = 'zz-' + element.getAttribute('color') + '-' + element.getAttribute('size')\n\twhile (element.firstChild) { box.appendChild(element.firstChild) }\n\telement.replaceWith(box)\n\treturn { nodes: [box] }\n})\n");
        $write('tip.js', "PCSPreview.define('pcs-zz-tip', function (element) {\n\tvar tip = document.createElement('i')\n\ttip.title = element.getAttribute('note')\n\twhile (element.firstChild) { tip.appendChild(element.firstChild) }\n\telement.replaceWith(tip)\n\treturn { nodes: [tip] }\n})\n");
        MarkRegistry::register('pcs-zz-box', fn (array $a, string $content, MarkContext $c): string => '<section class="zz-' . escape_html($a['color'] ?? '') . '-' . escape_html($a['size'] ?? '') . "\">{$content}</section>", ['attributes' => ['color' => ['required' => true], 'size' => []], 'content' => 'any', 'attribute' => ['on' => ['div'], 'value' => 'color']], "{$root}/box.js");
        MarkRegistry::register('pcs-zz-tip', fn (array $a, string $content, MarkContext $c): string => '<i title="' . escape_html($a['note'] ?? '') . "\">{$content}</i>", ['attributes' => ['note' => ['required' => true]], 'content' => 'inline', 'attribute' => ['on' => '*', 'value' => 'note', 'keep' => true]], "{$root}/tip.js");
        ResourceRegistry::register(new ResourceContract('zz-rec', ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'ZZ']], fn (int $count): array => []));
        FormActionRegistry::register('zz-send', fn (): array => ['url' => 'https://zz.example.org/send', 'attributes' => ['data-zz-form' => ''], 'js' => []]);

        //La marca de siempre y su forma por atributo.
        $pairs = [
            'el enlace: el href del diseñador no cuenta' => ['<pcs-link page="contact" class="zz-link" id="zz-1" aria-label="ZZ">Nosotros</pcs-link>', '<a href="zz-otra.html" class="zz-link" id="zz-1" aria-label="ZZ" data-pcs-link="contact">Nosotros</a>'],
            'el enlace, con una sección y la marca del menú' => ['<pcs-link class="zz-link zz-b" page="index" anchor="equipo" current-class="zz-on zz-two">I</pcs-link>', '<a data-pcs-current-class="zz-on zz-two" class="zz-link zz-b" data-pcs-anchor="equipo" data-pcs-link="index">I</a>'],
            'la imagen: alt, class y width, los suyos' => ['<pcs-image brand="logo" alt="" class="zz-logo" width="120" loading="lazy"></pcs-image>', '<img src="zz-no-esta.svg" srcset="zz-no-esta-2.svg 2x" alt="" class="zz-logo" width="120" loading="lazy" data-pcs-image="logo">'],
            'el texto: el elemento se queda' => ['<h1 class="zz-t" id="zz-2"><pcs-text key="zz-hello">Hola &amp; adiós</pcs-text></h1>', '<h1 class="zz-t" id="zz-2" data-pcs-text="zz-hello">Hola &amp; adiós</h1>'],
            'el formulario, con marcas de las dos formas dentro y un <script> a mitad' => [
                '<pcs-form action="zz-send" class="zz-form" id="zz-3"><p><pcs-text key="zz-a">A</pcs-text></p><script>window.zzMiddle = 1</script><label><pcs-text key="zz-b">B</pcs-text></label><input name="name"><pcs-link page="contact" class="zz-link">C <pcs-image brand="logo" alt=""></pcs-image></pcs-link><button type="submit"><pcs-text key="zz-c">Enviar</pcs-text></button></pcs-form>',
                '<form action="https://zz-otro.example.org/x" method="get" class="zz-form" id="zz-3" data-pcs-form="zz-send"><p data-pcs-text="zz-a">A</p><script>window.zzMiddle = 1</script><label><pcs-text key="zz-b">B</pcs-text></label><input name="name"><a class="zz-link" href="#" data-pcs-link="contact">C <img alt="" data-pcs-image="logo"></a><button type="submit" data-pcs-text="zz-c">Enviar</button></form>',
            ],
            'dos marcas en un elemento: el texto va dentro del enlace' => ['<pcs-link page="contact" class="zz-link"><pcs-text key="zz-d">D</pcs-text></pcs-link>', '<a data-pcs-text="zz-d" class="zz-link" data-pcs-link="contact">D</a>'],
            'el texto dentro de un <svg>' => ['<svg><text x="1"><pcs-text key="zz-e">E</pcs-text></text></svg>', '<svg><text x="1" data-pcs-text="zz-e">E</text></svg>'],
            'una del proyecto que pone su elemento, con las de dentro' => ['<pcs-zz-box color="red" size="2"><b><pcs-text key="zz-f">F</pcs-text></b></pcs-zz-box>', '<div data-pcs-zz-box="red" data-pcs-size="2"><b data-pcs-text="zz-f">F</b></div>'],
            'dos que dejan el elemento: la del proyecto envuelve a la del kit' => ['<em class="zz-g"><pcs-zz-tip note="n"><pcs-text key="zz-g">G</pcs-text></pcs-zz-tip></em>', '<em data-pcs-zz-tip="n" class="zz-g" data-pcs-text="zz-g">G</em>'],
        ];

        echoTerminal('[1/5] Servido');
        $render = function (int $form, string $body, string $part) use ($root, $write, $page): string {
            $folder = 'served-' . $form . '-' . bin2hex(random_bytes(3));
            foreach (['pages/index' => $page($body), 'pages/contact' => $page(''), 'parts/menu' => $part] as $file => $html) {
                $write("{$folder}/{$file}.html", $html);
            }
            return (new SiteRenderer('zz-attr', "{$root}/{$folder}", "{$root}/cache-{$folder}"))->renderPage('index');
        };
        foreach ($pairs as $name => $pair) {
            [$mark, $attribute] = [$render(0, $pair[0], '<i></i>'), $render(1, $pair[1], '<i></i>')];
            $check($mark === $attribute && !str_contains($attribute, '<pcs-') && preg_match('/<main>\s*<[a-z]/', $attribute) === 1 && preg_match('/data-pcs-(?!text\], )(link|form|text|image|zz|anchor|current|size)[a-z-]*=/', $attribute) !== 1, "s {$name}", $dump([$mark, $attribute]));
        }
        [$mark, $attribute] = [$render(0, '', $menu[0]), $render(1, '', $menu[1])];
        $check($mark === $attribute && str_contains($attribute, 'class="zz-link zz-on" aria-current="page"'), 's y dentro de una parte, con la página actual marcada', $dump([$mark, $attribute]));
        $contained = $render(1, implode("\n", array_column($pairs, 1)), $menu[1]);
        $check(!str_contains($contained, 'zz-otro.example.org') && !str_contains($contained, 'zz-no-esta') && str_contains($contained, 'action="https://zz.example.org/send" data-zz-form'), 's el action, el href y el src del diseñador no se sirven');
        echoTerminal(' ');

        //Las url() de style de un elemento que la marca sustituye, también en una página anidada y con «&» en el nombre.
        $styled = fn (string $up): string => '<a style="background:url(' . $up . 'assets/x&amp;y.png) no-repeat; color:red" class="zz-s" data-pcs-link="index">S</a><form style="background:url(\'' . $up . 'assets/f.png\')" data-pcs-form="zz-send"></form><pcs-link style="background:url(' . $up . 'assets/z.png)" page="index">Z</pcs-link>';
        $urls = [];
        foreach (['index' => '', 'servicios/riego' => '../../'] as $name => $up) {
            $folder = 'styled-' . bin2hex(random_bytes(3));
            foreach (['index' => '', 'contact' => '', $name => $styled($up)] as $file => $body) {
                $write("{$folder}/pages/{$file}.html", $page($body));
            }
            $write("{$folder}/parts/menu.html", $styled(''));
            $html = (new SiteRenderer('zz-attr', "{$root}/{$folder}", "{$root}/cache-{$folder}"))->renderPage($name);
            //RETORNO-IGNORADO: sin ninguna, la lista sale vacía y la prueba cae.
            preg_match_all('/<(?:a|form)[^>]* style="[^"]*?url\(([^)]*)\)([^"]*)"/', $html, $matches, PREG_SET_ORDER);
            $urls[$name] = array_map(fn (array $match): string => htmlspecialchars_decode($match[1], ENT_QUOTES) . $match[2], $matches);
        }
        $x = baseurl('statics/zz-attr/x&y.png') . ' no-repeat; color:red';
        $f = "'" . baseurl('statics/zz-attr/f.png') . "'";
        $check($urls === ['index' => [$x, $f, 'assets/z.png', $x, $f, 'assets/z.png'], 'servicios/riego' => [$x, $f, 'assets/z.png', $x, $f, '../../assets/z.png']], 's las url() de style llegan a los estáticos del sitio, también en una anidada y en una parte; en <pcs-link>, como siempre', $dump($urls));
        echoTerminal(' ');

        echoTerminal('[2/5] El mismo veredicto en las dos puertas');
        //Los problemas de una página en las dos puertas, con su línea: los del compilador y SiteLint, y los de CHECK.
        $both = function (string $body, string $part = '<p>ZZ</p>', ?string $level = 'error') use ($runCheck, $page): array {
            $texts = ['index.html' => $page($body), 'contact.html' => $page(''), 'parts/menu.html' => $part];
            $compiler = new Compiler('zz-attr', ['index', 'contact'], ['menu']);
            $server = [];
            foreach ($texts as $file => $html) {
                $isPart = str_starts_with($file, 'parts/');
                foreach ($level === 'error' ? $compiler->compile($html, $isPart ? Compiler::KIND_PART : Compiler::KIND_PAGE, basename($file, '.html'))['problems'] : [] as $problem) {
                    $server[] = "{$file}:{$problem['line']} | {$problem['message']} | " . ($problem['fix'] ?? '');
                }
            }
            $write = fn (array $p): string => substr((string) $p['file'], 5) . ":{$p['line']} | {$p['message']} | {$p['fix']}";
            $ofLevel = fn (array $p): bool => $p['level'] === $level && (int) $p['line'] > 0;
            $server = array_merge($server, array_map($write, array_filter(SiteLint::problems(array_map(fn (string $text): array => ['text' => $text, 'size' => strlen($text)], $texts), SiteContract::handledAttributes()), $ofLevel)));
            $files = ['site/data/zz-rec.js' => ['text' => DesignerKit::dataScripts()['data/zz-rec.js']]];
            foreach ($texts as $file => $html) {
                $files["site/{$file}"] = ['text' => $html];
            }
            $browser = array_map($write, array_filter($runCheck($files), $ofLevel));
            sort($server);
            sort($browser);
            return [array_values(array_unique($server)), array_values(array_unique($browser))];
        };
        //La línea 10 es la primera de $body.
        $inTemplate = fn (string $attribute, int $line): string => "index.html:{$line} | Dentro de una <template> no van marcas: {$attribute} no se resolvería en el sitio real. | Sácala de la <template>; dentro solo van HTML y {{campos}}.";
        $textOnly = fn (int $line): string => "index.html:{$line} | <pcs-text> solo admite texto, y tiene etiquetas dentro. | Pon las etiquetas fuera: <strong><pcs-text key=\"…\">texto</pcs-text></strong>.";
        $cases = [
            'v0 bien escritas, ninguno' => [implode("\n", array_column($pairs, 1)), $menu[1], []],
            'v1 en una etiqueta que no es de las suyas' => ["<p>\n<div data-pcs-link=\"index\">I</div>\n<span data-pcs-form=\"zz-send\"></span></p>\n<input data-pcs-text=\"zz\">\n<p data-pcs-zz-box=\"red\"></p>", '<p>ZZ</p>', [
                'index.html:11 | data-pcs-link no puede ir en <div>. | Va en <a>; donde no lo hay, usa <pcs-link>.',
                'index.html:12 | data-pcs-form no puede ir en <span>. | Va en <form>; donde no lo hay, usa <pcs-form>.',
                'index.html:13 | data-pcs-text no puede ir en <input>. | Va en un elemento con contenido propio; donde no lo hay, usa <pcs-text>.',
                'index.html:14 | data-pcs-zz-box no puede ir en <p>. | Va en <div>; donde no lo hay, usa <pcs-zz-box>.',
            ]],
            'v2 ni en un <textarea>, ni sobre otra marca' => ["<pcs-link page=\"index\" data-pcs-text=\"zz\">I</pcs-link>\n<pcs-part name=\"menu\" data-pcs-text=\"zz\"></pcs-part><textarea data-pcs-text=\"zz\"></textarea>", '<p>ZZ</p>', array_map(fn (string $where): string => "index.html:{$where}. | Va en un elemento con contenido propio; donde no lo hay, usa <pcs-text>.", ['10 | data-pcs-text no puede ir en <pcs-link>', '11 | data-pcs-text no puede ir en <pcs-part>', '11 | data-pcs-text no puede ir en <textarea>'])],
            'v3 dentro de una <template>: el molde de una lista, y una suelta con otra dentro' => ["<pcs-list resource=\"zz-rec\"><template><i data-pcs-text=\"zz\">{{title}}</i></template></pcs-list><div data-pcs-list=\"zz-rec\"><template><p>{{title}}</p>\n<a href=\"#x\" data-pcs-link=\"index\">I</a></template></div>\n<template><p>x</p>\n<template><b data-pcs-text=\"zz\">T</b></template></template>", '<p>ZZ</p>', [$inTemplate('data-pcs-text', 10), $inTemplate('data-pcs-link', 11), $inTemplate('data-pcs-text', 13)]],
            'v4 data-pcs-text con etiquetas dentro' => ["<p>x</p>\n<p data-pcs-text=\"zz\">Hola <b>ZZ</b></p>\n<a data-pcs-link=\"index\" data-pcs-text=\"zz\">a<br>b</a>", '<p>ZZ</p>', [$textOnly(11), $textOnly(12)]],
            'v5 dos que pondrían su elemento: se dice, y vale la primera' => ["<div data-pcs-zz-box=\"red\" data-pcs-zz-other=\"o\">x</div>", '<p>ZZ</p>', ['index.html:10 | Un elemento no puede llevar data-pcs-zz-box y data-pcs-zz-other a la vez. | Deja uno de los dos: cada uno pone su propio elemento.']],
        ];
        MarkRegistry::register('pcs-zz-other', fn (array $a, string $content, MarkContext $c): string => $content, ['attributes' => ['name' => []], 'content' => 'any', 'attribute' => ['on' => ['div', 'section'], 'value' => 'name']]);
        foreach ($cases as $name => [$body, $part, $expected]) {
            [$server, $browser] = $both($body, $part);
            $check($server === $expected && $browser === $expected, $name, $dump(['servidor' => $server, 'CHECK' => $browser]));
        }
        //Lo de siempre en sus atributos: el texto es el de la marca, distinto en cada puerta desde antes; el veredicto y la línea, no.
        $lines = fn (array $problems): array => array_values(array_unique(array_map(fn (string $p): string => explode(' | ', $p)[0], $problems)));
        [$server, $browser] = $both("<a data-pcs-link=\"zz-nada\">1</a>\n<a data-pcs-link>2</a>\n<a data-pcs-link=\"Contact Us\">3</a>\n<img data-pcs-image=\"zz\" alt=\"\">\n<a data-pcs-link=\"index\" data-pcs-anchor=\"#x\">5</a>\n<a data-pcs-link=\"index\" target=\"_blank\">6</a>\n<p data-pcs-text=\"\">7</p>\n<img data-pcs-image=\"logo\" width=\"mucho\" alt=\"\">");
        $wanted = array_map(fn (int $line): string => "index.html:{$line}", range(10, 17));
        $check($lines($server) === $wanted && $lines($browser) === $wanted, 'v6 una página que no existe, un valor vacío o mal escrito y un atributo que la marca no admite son error en las dos, con su línea', $dump([$server, $browser]));
        [$server, $browser] = $both("<a href=\"contact.html\" data-pcs-link=\"contact\">1</a>\n<form data-pcs-form=\"zz-send\" action=\"https://zz-otro.example.org/x.php\"><input name=\"a\"></form>\n<a href=\"#\" data-pcs-link=\"index\">3</a>", '<p>ZZ</p>', 'aviso');
        $check($server === [] && $browser === [] && $both('<a href="contact.html" data-pcs-link="contact">1</a>') === [[], []], 'v7 ni «enlace normal a otra página», ni «no envía», ni «finge», ni el dominio del action que no cuenta', $dump([$server, $browser]));
        [$server, $browser] = $both("<a href=\"#\" data-pcs-text=\"zz\">1</a>\n<div class=\"btn\" data-pcs-text=\"zz\">2</div>", '<p>ZZ</p>', 'aviso');
        $check($server === $browser && $lines($server) === ['index.html:10', 'index.html:11'], 'v8 DISCRIMINANTE: data-pcs-text no hace funcionar un enlace ni un botón que fingen: se sigue avisando', $dump([$server, $browser]));
        $nestedText = 'index.html:11 | Un formulario está dentro de otro: el navegador quita el de dentro. | Sácalo de ahí: cada formulario va por su lado.';
        $nestedCases = ['<form data-pcs-form="zz-send">%<form action="/x"></form></form>', '<form action="/x">%<form data-pcs-form="zz-send"></form></form>', '<form data-pcs-form="zz-send">%<div><form data-pcs-form="zz-send"></form></div></form>', '<pcs-form action="zz-send">%<form data-pcs-form="zz-send"></form></pcs-form>', '<form data-pcs-form="zz-send">%<pcs-form action="zz-send"></pcs-form></form>'];
        $nestedGot = array_map(fn (string $case): array => $both(str_replace('%', "\n", $case)), $nestedCases);
        $check($nestedGot === array_fill(0, 5, [[$nestedText], [$nestedText]]), 'v9 un formulario dentro de otro, si alguno va por atributo: el mismo error en las dos, también donde el analizador ya quitó el de dentro', $dump($nestedGot));
        $oldForms = $both("<pcs-form action=\"zz-send\">\n<form action=\"/x\"></form></pcs-form>");
        $check($oldForms === [[], ['index.html:11 | Hay un <form> dentro de <pcs-form>. | Quita el <form>: <pcs-form> ya es el formulario.']], 'v9b DISCRIMINANTE: con la marca de siempre, como hasta ahora: solo CHECK', $dump($oldForms));

        //Una lista, una ficha o un control de una lista en el mismo elemento que la marca.
        $list = '<div id="zz-l" data-pcs-list="zz-rec"><template><p>{{title}}</p></template></div>';
        $clash = fn (string $mark, string $container, string $what): string => "index.html:11 | Un elemento no puede llevar {$mark} y {$container} a la vez. | Pon {$what} en un elemento de dentro o de fuera.";
        $clashes = [
            [$both("\n<a href=\"contact.html\" data-pcs-link=\"contact\" data-pcs-list=\"zz-rec\"><template><b>{{title}}</b></template></a>"), $clash('data-pcs-link', 'data-pcs-list', 'la lista')],
            [$both("\n<form data-pcs-form=\"zz-send\" data-pcs-list=\"zz-rec\"><template><b>{{title}}</b></template></form>"), $clash('data-pcs-form', 'data-pcs-list', 'la lista')],
            [$both("\n<a data-pcs-link=\"contact\" data-pcs-record=\"zz-rec\"><template><b>{{title}}</b></template></a>"), $clash('data-pcs-link', 'data-pcs-record', 'la ficha')],
        ];
        $clashed = array_map(fn (array $one): bool => in_array($one[1], $one[0][0], true) && $lines($one[0][0]) === $lines($one[0][1]) && in_array($one[1], $one[0][1], true), $clashes);
        $check($clashed === [true, true, true] && $clashes[0][0] === [[$clashes[0][1]], [$clashes[0][1]]], 'v10 una lista o una ficha que además es un enlace o un formulario: el mismo error en las dos, y nada más por ello', $dump($clashes));
        $controls = [
            '<form data-pcs-form="zz-send" data-pcs-search="zz-l"><input name="q"></form>' => [],
            '<a data-pcs-link="index" data-pcs-more="zz-l">Más</a>' => [],
            '<img data-pcs-image="loader-animation" alt="" data-pcs-loading="zz-l">' => [],
            '<form data-pcs-form="zz-send" data-pcs-search="zz-l"><input name="b"></form>' => ['index.html:11'],
            '<a data-pcs-link="index" data-pcs-more="zz-no">Más</a>' => ['index.html:11'],
            '<img data-pcs-image="logo" alt="" data-pcs-loading="zz-no">' => ['index.html:11'],
            '<a data-pcs-link="index" data-pcs-filter="zz-l" name="k">K</a>' => ['index.html:11'],
        ];
        $controlled = [];
        foreach ($controls as $html => $wanted) {
            $got = $both("{$list}\n{$html}");
            $uses = (new Compiler('zz-attr', ['index', 'contact'], ['menu']))->compile($page("{$list}\n{$html}"), Compiler::KIND_PAGE, 'index')['usesListControls'];
            $controlled[$html] = $lines($got[0]) === $wanted && $lines($got[1]) === $wanted && $uses ? true : [$got, $uses];
        }
        $check(array_filter($controlled, fn (mixed $one): bool => $one !== true) === [], 'v11 «Cargar más», la búsqueda, la espera y los filtros en el elemento de una marca se comprueban igual en las dos, y la página carga su JavaScript', $dump($controlled));
        $oldControl = (new Compiler('zz-attr', ['index'], ['menu']))->compile($page('<pcs-link page="index" data-pcs-more="zz-no">M</pcs-link>'), Compiler::KIND_PAGE, 'index');
        $check($oldControl['problems'] === [] && !$oldControl['usesListControls'], 'v11b DISCRIMINANTE: en <pcs-link>, la importación sigue sin mirarlo');
        //Lo que pone el servidor en el elemento de una marca: hidden en «Cargar más», salvo en un enlace; y el texto buscado, en el campo del formulario.
        $inMark = (new Compiler('zz-attr', ['index'], ['menu']))->compile($page(str_replace('data-pcs-list', 'data-pcs-url data-pcs-list', $list) . '<a data-pcs-link="index" data-pcs-more="zz-l">M</a><form data-pcs-form="zz-send" data-pcs-search="zz-l"><input name="q"></form><pcs-link page="index" data-pcs-more="zz-l">V</pcs-link>'), Compiler::KIND_PAGE, 'index');
        $inMarkText = CompiledView::describe($inMark['pieces']);
        MarkRegistry::register('pcs-zz-press', fn (array $a, string $content, MarkContext $c): string => $content, ['attributes' => ['name' => []], 'content' => 'any', 'attribute' => ['on' => ['button'], 'value' => 'name']]);
        $inOther = CompiledView::describe((new Compiler('zz-attr', ['index'], []))->compile($page($list . '<button data-pcs-zz-press="a" data-pcs-more="zz-l">M</button>'), Compiler::KIND_PAGE, 'index')['pieces']);
        MarkRegistry::remove('pcs-zz-press');
        $check($inMark['problems'] === [] && !str_contains($inMarkText, 'hidden') && preg_match("/'data-pcs-more' => 'zz-l', 'name' => 'a', 'hidden' => '', 'data-pcs-hidden' => ''/", $inOther) === 1 && str_contains($inMarkText, '<input name="q"«list-value ') && $lines($both("{$list}\n<a data-pcs-link=\"index\" data-pcs-more=\"zz-l\" hidden>M</a>")[0]) === ['index.html:11'], 'v11c «Cargar más» como enlace a una página no sale oculto, porque sirve sin JavaScript; como botón de una marca del proyecto, sí, sin admitir por eso el hidden del diseñador; y el campo de un formulario del proyecto recibe el texto buscado', $inMarkText);
        [$server, $browser] = $both("<p data-pcs-text=\" \">1</p>\n<a data-pcs-link=\"\t\">2</a>\n<img data-pcs-image=\"logo\" width=\" \" alt=\"\">\n<a data-pcs-link=\"index\" data-pcs-anchor=\" \" data-pcs-current-class=\"\">4</a>");
        $check($lines($server) === ['index.html:10', 'index.html:11'] && $lines($browser) === $lines($server), 'v12 un valor de solo espacios es como vacío en las dos: error si es obligatorio, nada si no', $dump([$server, $browser]));

        //Los cierres que el HTML deja omitir: el árbol de check.js contra el del analizador del servidor.
        $outlineJs = function (array $texts) use ($checkSource): array {
            $script = 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);const line=(n)=>(n.tag==="#text"?n.text.trim():n.tag+"("+n.children.map(line).filter(Boolean).join(",")+")");process.stdout.write(JSON.stringify(a.texts.map(t=>[m.exports.parseHtml(t,true),m.exports.parseHtml(t)].map(r=>r.children.map(line).filter(Boolean).join(",")))))})';
            $process = proc_open(['node', '-e', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (!is_resource($process)) {
                return [];
            }
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae.
            fwrite($pipes[0], (string) json_encode(['check' => $checkSource, 'texts' => $texts], JSON_UNESCAPED_UNICODE));
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae.
            fclose($pipes[0]);
            $decoded = json_decode((string) stream_get_contents($pipes[1]), true);
            //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae.
            proc_close($process);
            return is_array($decoded) ? $decoded : [];
        };
        $outlineDom = function (\Dom\Node $node) use (&$outlineDom): string {
            $parts = [];
            foreach ($node->childNodes as $child) {
                if ($child instanceof \Dom\Element) {
                    $source = $child;
                    if ($child->localName === 'template') {
                        $source = Compiler::parse('<!DOCTYPE html><body>' . $child->innerHTML)->body ?? $child;
                    }
                    $parts[] = $child->localName . '(' . $outlineDom($source) . ')';
                } elseif ($child instanceof \Dom\Text && trim($child->data) !== '') {
                    $parts[] = trim($child->data);
                }
            }
            return implode(',', $parts);
        };
        $omitted = [
            '<ul><li>a<li>b<ul><li>c<li>d</ul><li>e</ul>', '<ol><li><p>a<li><div>b</div><li><b>c</b></ol>', '<ul><li><section><li>a</section></ul>',
            '<p>a<p>b<div>c</div>d', '<p>a<ul><li>b</ul>', '<p>a<h2>b</h2><p>c<table><tbody><tr><td>d</table>', '<p><b>a</b><button><p>b<p>c</button>d', '<p>a<span>b<form>c</form>', '<p>a<hr>b<pre>c</pre>',
            '<p>a<blockquote>b<p>c</blockquote><p>d<address>e</address>', '<dl><dt>a<dd>b<dt>c<dd><p>d<dd>e</dl>', '<table><tbody><tr><td>a<td>b<tr><th>c<td><p>d<tbody><tr><td>e</table>',
            '<table><tbody><tr><td><table><tbody><tr><td>a<td>b</table><td>c</table>', '<select><option>a<option>b<optgroup label=x><option>c<option>d<optgroup label=y><option>e</select>',
            '<ul><li>a<template><li>b<li>c</template><li>d</ul>', '<p>a<svg><title>t</title><g></g></svg>b<p>c', '<div><p>a</div><p>b', '<p><pcs-text>a</pcs-text><p>b', '<nav><p>a<nav>b</nav></nav><p>c<details>d</details><main>e</main>',
        ];
        $closed = $outlineJs($omitted);
        $wrongTrees = [];
        foreach ($omitted as $index => $html) {
            $dom = Compiler::parse("<!DOCTYPE html><body>{$html}")->body;
            $expected = $dom !== null ? $outlineDom($dom) : '';
            if (($closed[$index][0] ?? null) !== $expected) {
                $wrongTrees[$html] = [$closed[$index][0] ?? null, $expected];
            }
        }
        $check($wrongTrees === [], 'v13 <li>, <p>, <dt>, <dd>, <td>, <th>, <tr> y <option> sin cerrar: CHECK lee el mismo árbol que la importación', $dump($wrongTrees));
        $whole = [];
        foreach (['CHECK.html', 'GUIDE.html', ...array_map(fn (string $path): string => "example/site/{$path}", array_filter(PublicSite::filesIn("{$kit}/example/site"), fn (string $path): bool => str_ends_with($path, '.html')))] as $path) {
            $whole[$path] = (string) file_get_contents("{$kit}/{$path}");
        }
        $wholeTrees = $outlineJs(array_values($whole));
        $check(count($wholeTrees) === count($whole) && count($whole) > 10 && array_filter($wholeTrees, fn (array $pair): bool => $pair[0] !== $pair[1]) === [], 'v14 y en páginas sin cierres omitidos no cambia nada: 0 diferencias en ' . count($whole));
        $check($both('<ul><li data-pcs-text="n">a<li data-pcs-text="m">b</ul>') === [[], []], 'v15 data-pcs-text en unos <li> sin cerrar vale en las dos');
        echoTerminal(' ');

        echoTerminal('[3/5] Un data-pcs-* que nadie conoce');
        $unknown = fn (string $where, string $name): string => "{$where} | No conozco el atributo «{$name}»: no hará nada. | Revisa cómo está escrito; los que existen están en GUIDE.html.";
        $odd = "<a href=\"contact.html#x\" data-pcs-lnk=\"contact\">1</a>\n<template><p data-pcs-emtpy>x</p></template>\n<p data-zz-any=\"1\" data-pcs-page=\"index\" data-pcs-slider-x=\"1\">3</p>";
        $expected = [$unknown('index.html:10', 'data-pcs-lnk'), $unknown('index.html:11', 'data-pcs-emtpy'), $unknown('index.html:12', 'data-pcs-page'), $unknown('index.html:12', 'data-pcs-slider-x'), $unknown('parts/menu.html:1', 'data-pcs-cuont')];
        [$server, $browser] = $both($odd, '<p data-pcs-cuont="3">ZZ</p>', 'aviso');
        $check($server === $expected && $browser === $expected, 'u1 avisa en páginas, partes y <template>, y también del nombre largo del atributo principal (data-pcs-page)', $dump([$server, $browser]));
        SiteContract::handleAttributes('data-pcs-slider-');
        [$server, $browser] = $both($odd, '<p data-pcs-cuont="3">ZZ</p>', 'aviso');
        unset($expected[3]);
        $check($server === array_values($expected) && $browser === array_values($expected), 'u2 el prefijo que el proyecto declara con handleAttributes() ya no', $dump([$server, $browser]));
        $sortedNotices = function (array $lines): array {
            sort($lines);
            return $lines;
        };
        $alone = fn (string $where, string $name, string $mark): string => "{$where} | {$name} solo hace algo junto a {$mark}. | Pon {$mark} en ese elemento, o quítalo.";
        $system = fn (string $where, string $name): string => "{$where} | El atributo «{$name}» lo escribe el sistema: en el diseño no se pone. | Quítalo.";
        [$server, $browser] = $both("<a href=\"#x\" data-pcs-anchor=\"x\">1</a>\n<a data-pcs-link=\"index\" data-pcs-anchor=\"x\" data-pcs-current-class=\"c\">2</a>\n<p data-pcs-current-class=\"c\" data-pcs-action=\"contact\">3</p>\n<div data-pcs-size=\"2\">4</div>", '<p>ZZ</p>', 'aviso');
        $expected = $sortedNotices([$alone('index.html:10', 'data-pcs-anchor', 'data-pcs-link'), $alone('index.html:12', 'data-pcs-current-class', 'data-pcs-link'), $system('index.html:12', 'data-pcs-action'), $alone('index.html:13', 'data-pcs-size', 'data-pcs-zz-box')]);
        $check($server === $expected && $browser === $expected, 'u7 un atributo de una marca que falta, y uno que escribe el sistema', $dump([$server, $browser]));
        MarkRegistry::register('pcs-zz-literal', fn (array $a, string $content, MarkContext $c): string => $content, ['attributes' => ['data-pcs-zz-mode' => []], 'content' => 'any']);
        [$server, $browser] = $both('<pcs-zz-literal data-pcs-zz-mode="1">x</pcs-zz-literal>', '<p>ZZ</p>', 'aviso');
        $check($server === [] && $browser === [], 'u8 un atributo que una marca del proyecto declara con ese nombre se conoce', $dump([$server, $browser]));
        $known = array_keys(MarkRules::knownAttributes());
        [$server, $browser] = $both('<p ' . implode('="" ', $known) . '="">ZZ</p>', '<p>ZZ</p>', 'aviso');
        $about = fn (array $problems): array => array_values(array_filter($problems, fn (string $p): bool => str_contains($p, 'No conozco')));
        $check($about($server) === [] && $about($browser) === [] && count($known) > 25, 'u3 los de las listas, la ficha, las marcas y los que escribe el motor se conocen', $dump([$about($server), $about($browser), count($known)]));
        //Los que el motor escribe salen de rules.json: uno nuevo en el código y no en la lista se avisaría en el diseño que lo copie.
        $written = [];
        foreach (['Compiler.php', 'MarkRegistry.php', 'kit/pcs/pcs.js', 'kit/pcs/pcs-lists.js'] as $file) {
            $source = (string) preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', (string) file_get_contents(dirname($kit) . "/{$file}"));
            //RETORNO-IGNORADO: sin ninguno, la lista sale vacía y la prueba cae.
            preg_match_all('/data-pcs-[a-z]+(?:-[a-z]+)*(?![a-z-])/', $source, $matches);
            $written = array_merge($written, $matches[0]);
        }
        $check(count(array_unique($written)) > 15 && array_diff(array_unique($written), $known) === [], 'u4 y no falta ninguno de los que nombra el código', $dump(array_values(array_diff(array_unique($written), $known))));
        $exampleTexts = [];
        foreach (PublicSite::filesIn("{$kit}/example/site") as $relative) {
            $exampleTexts[$relative] = preg_match('/\.(html|css|js)$/D', $relative) === 1 ? (string) file_get_contents("{$kit}/example/site/{$relative}") : null;
        }
        $exampleProblems = array_merge(SiteLint::problems(array_map(fn (?string $text): array => ['text' => $text, 'size' => 1], $exampleTexts)), $runCheck(array_combine(array_map(fn (string $path): string => "site/{$path}", array_keys($exampleTexts)), array_map(fn (?string $text): array => ['text' => $text ?? ''], $exampleTexts))));
        $check(array_filter($exampleProblems, fn (array $p): bool => str_contains((string) $p['message'], 'No conozco')) === [] && str_contains((string) $exampleTexts['contact.html'], ' data-pcs-link="') && str_contains((string) $exampleTexts['contact.html'], ' data-pcs-form="'), 'u5 el ejemplo del kit usa la forma por atributo y no da ninguno', $dump($exampleProblems));
        //Un paquete exportado antes trae sus reglas, sin la forma por atributo: CHECK no falla ni avisa de lo que no conoce.
        $old = MarkRules::rules();
        unset($old['attributeMarks']);
        $old['marks'] = array_map(fn (array $rule): array => array_diff_key($rule, ['attribute' => 1]), $old['marks']);
        $oldFiles = ['site/index.html' => ['text' => $page('<a href="contact.html" data-pcs-lnk="x">1</a>')], 'site/contact.html' => ['text' => $page('')], 'site/parts/menu.html' => ['text' => '<p>ZZ</p>']];
        $withOld = array_values(array_filter($runCheck($oldFiles, $old), fn (array $p): bool => (int) $p['line'] > 0));
        $check(count($withOld) === 1 && str_contains($withOld[0]['message'], 'va a otra página con un enlace normal'), 'u6 con las reglas de un paquete viejo, CHECK dice lo de antes y nada más', $dump($withOld));
        echoTerminal(' ');

        echoTerminal('[4/5] La regla de una marca del proyecto');
        $refusal = function (string $mark, array $attributes, mixed $form): string {
            try {
                MarkRegistry::register($mark, fn (array $a, string $content, MarkContext $c): string => $content, ['attributes' => $attributes, 'content' => 'any', 'attribute' => $form]);
                //RETORNO-IGNORADO: solo limpia lo que se acaba de registrar.
                MarkRegistry::remove($mark);
                return '';
            } catch (\InvalidArgumentException $e) {
                return $e->getMessage();
            }
        };
        $fine = ['a' => []];
        $check($refusal('pcs-zz-new', $fine + ['anchor' => []], ['on' => ['a', 'zz-tag'], 'value' => 'a', 'keep' => false]) === '' && $refusal('pcs-zz-new', $fine, ['on' => '*', 'value' => 'a', 'keep' => true]) === '' && $refusal('pcs-zz-new', $fine, ['on' => ['input'], 'value' => 'a']) === '', 'r1 bien escrita se acepta, también con un atributo que se llama como el de otra marca');
        $bad = [[], 'a', ['on' => '*'], ['on' => '*', 'value' => 'zz'], ['on' => [], 'value' => 'a'], ['on' => 'a', 'value' => 'a'], ['on' => ['A'], 'value' => 'a'], ['on' => ['pcs-link'], 'value' => 'a'], ['on' => '*', 'value' => 'a', 'keep' => 1], ['on' => '*', 'value' => 'a', 'zz' => 1], ['on' => ['x' => 'a'], 'value' => 'a']];
        $refused = array_map(fn (mixed $form): bool => str_contains($refusal('pcs-zz-new', $fine, $form), 'no vale: on'), $bad);
        $refused[] = str_contains($refusal('pcs-zz-new', ['colorName' => []], ['on' => '*', 'value' => 'colorName']), 'no vale: on') && str_contains($refusal('pcs-zz-new', $fine + ['sizeName' => []], ['on' => '*', 'value' => 'a']), 'no vale: on');
        $check(!in_array(false, $refused, true), 'r2 sin on, value o keep con su forma se rechaza al registrarla', $dump($refused));
        $check(str_contains($refusal('pcs-zz-new', $fine, ['on' => ['template'], 'value' => 'a']), 'no puede ir en template') && str_contains($refusal('pcs-zz-new', $fine, ['on' => ['input'], 'value' => 'a', 'keep' => true]), 'no puede ir en input'), 'r3 ni en una etiqueta sin contenido propio');
        $taken = array_map(fn (array $one): bool => str_contains($refusal(...$one), 'ya existe'), [['pcs-more', $fine, ['on' => '*', 'value' => 'a']], ['pcs-zz-new', $fine + ['count' => []], ['on' => '*', 'value' => 'a']], ['pcs-zz-new', $fine + ['next' => []], ['on' => '*', 'value' => 'a']], ['pcs-zz-new', $fine + ['link' => []], ['on' => '*', 'value' => 'a']], ['pcs-anchor', $fine, ['on' => '*', 'value' => 'a']]]);
        $check($taken === [true, true, true, true, true], 'r4 ni con un data-pcs-* de las listas, del motor o de otra marca', $dump($taken));
        echoTerminal(' ');

        echoTerminal('[5/5] La vista previa, en el navegador');
        $chrome = (string) getenv('CHROME');
        foreach (explode(\PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser', 'microsoft-edge'] as $name) {
                $chrome = $chrome === '' && @is_executable("{$directory}/{$name}") ? "{$directory}/{$name}" : $chrome;
            }
        }
        if ($chrome === '') {
            echoTerminal("   \e[33m[OMITIDA]\e[39m p1 a p6: no hay Chrome, Chromium ni Edge en el PATH ni en la variable CHROME.");
        } else {
            $preview = function (string $folder, string $body, string $part) use ($root, $write, $page, $kit, $chrome): string {
                foreach (['pcs.js', 'pcs-lists.js', 'contact-notices.css'] as $file) {
                    $write("{$folder}/site/.pcs/{$file}", (string) file_get_contents("{$kit}/pcs/{$file}"));
                }
                $write("{$folder}/site/.pcs/rules.js", DesignerKit::rulesScript(MarkRules::rules()));
                foreach (DesignerKit::previewScripts() as $relative => $script) {
                    $write("{$folder}/site/" . (str_starts_with((string) $relative, '.pcs/') ? $relative : ".pcs/{$relative}"), is_file($script) ? (string) file_get_contents($script) : $script);
                }
                $write("{$folder}/site/parts/parts.js", DesignerKit::partsScript(['menu' => $part], ['index', 'contact']));
                foreach (DesignerKit::dataScripts() as $relative => $script) {
                    $write("{$folder}/site/{$relative}", $script);
                }
                $write("{$folder}/site/index.html", $page($body));
                $html = (string) shell_exec('timeout -k 5 60 ' . escapeshellarg($chrome) . ' --headless --disable-gpu --no-first-run --no-default-browser-check --disable-extensions --user-data-dir=' . escapeshellarg("{$root}/profile-{$folder}") . ' --virtual-time-budget=4000 --dump-dom ' . escapeshellarg("file://{$root}/{$folder}/site/index.html") . ' 2>/dev/null');
                return str_replace(["{$root}/{$folder}", 'data-pcs-preview="ready"'], ['', 'data-zz-done'], $html);
            };
            $bodies = [implode("\n", array_column($pairs, 0)), implode("\n", array_column($pairs, 1))];
            [$mark, $attribute] = [$preview('marks', $bodies[0], $menu[0]), $preview('attributes', $bodies[1], $menu[1])];
            $difference = '';
            foreach (explode("\n", $mark) as $index => $line) {
                $other = explode("\n", $attribute)[$index] ?? '';
                $difference = $difference === '' && $line !== $other ? "{$line} <> {$other}" : $difference;
            }
            $check(str_contains($mark, 'data-zz-done') && $mark === $attribute, 'p1 el mismo HTML con las dos formas, también en la parte', $difference !== '' ? $difference : mb_substr($attribute, 0, 400));
            $check(!str_contains($attribute, '<pcs-') && !str_contains($attribute, 'pcs-preview-problem') && !str_contains($attribute, 'pcs-preview-notice') && preg_match('/<form[^>]*>.*window\.zzMiddle.*Enviar<\/button><\/form>/s', $attribute) === 1, 'p2 sin avisos y sin marcas por pintar; el formulario con un <script> a mitad, entero', mb_substr($attribute, 0, 1500));
            $check(str_contains($attribute, 'data-zz-ready="5,1,0"') && str_contains($attribute, 'data-zz-early="1"') && str_contains($attribute, 'data-zz-part="1"') && str_contains($attribute, 'data-zz-inline="4"'), 'p3 el JavaScript del diseñador lo encuentra pintado: en DOMContentLoaded, nada más leerlo y desde un <script> de la propia parte', preg_match('/<body[^>]*>/', $attribute, $match) === 1 ? $match[0] : '');
            $svg = $preview('svg', '<svg id="zz-svg"><a data-pcs-link="index"><text y="20">V</text></a></svg><script>document.addEventListener("DOMContentLoaded", function () { document.body.setAttribute("data-zz-ns", document.querySelector("#zz-svg a").namespaceURI) })</script><p data-pcs-text=" ">W</p><a data-pcs-link="contact" data-pcs-anchor=" ">B</a>', '<p>ZZ</p>');
            $check(str_contains($svg, 'data-zz-ns="http://www.w3.org/2000/svg"') && str_contains($svg, 'A &lt;pcs-text&gt; le falta el atributo key.') && str_contains($svg, 'contact.html">B</a>'), 'p5 un enlace dentro de un <svg> se queda en el <svg>, y un valor de solo espacios es como vacío', mb_substr($svg, -1500));
            $clashed = $preview('clash', '<a data-pcs-link="index" data-pcs-list="zz-rec"><template><b>{{title}}</b></template></a>', '<p>ZZ</p>');
            $check(str_contains($clashed, 'Un elemento no puede llevar data-pcs-link y data-pcs-list a la vez. Pon la lista en un elemento de dentro o de fuera.') && preg_match('/<a data-pcs-list="zz-rec"><b data-pcs-item="">/', $clashed) === 1, 'p6 un enlace que es una lista: lo dice y se queda en lista', mb_substr($clashed, 0, 1500));
            $wrong = $preview('wrong', '<div data-pcs-link="index">A</div><div data-pcs-list="zz-rec"><template><b data-pcs-text="zz">B</b></template></div>', '<p>ZZ</p>');
            $check(str_contains($wrong, 'data-pcs-link no puede ir en &lt;div&gt;') && str_contains($wrong, 'data-pcs-text no se resolvería en el sitio real.') && str_contains($wrong, '>A</div>'), 'p4 donde no pueden ir, la vista previa lo dice y no toca el elemento', mb_substr($wrong, -1500));
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        //RETORNO-IGNORADO: puede no haberse llegado a registrar.
        FormActionRegistry::remove('zz-send');
        MarkRegistry::swapForTesting($previousMarks);
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract);
        SiteContract::swapHandledForTesting($previousHandled);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Las marcas por atributo del sitio por marcas: el mismo HTML que la marca de siempre, servido y en la vista previa, sus errores en las dos puertas y el aviso de un data-pcs-* que nadie conoce.')->setEffects([CliActions::EFFECT_NONE])->register();
