<?php

//La sección de una página en el sitio por marcas (<meta name="pcs-parent">): el enlace del menú que se marca, igual al servir
//y en la vista previa (pcs.js con node), y sus errores, con el mismo texto y la misma línea en la importación y en CHECK.
//@areas nucleo

use PiecesPHP\PublicSite\CompiledView;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/parent', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteParent] La sección de una página: el enlace que marca y sus errores\e[39m");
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
    $node = function (string $script, array $input): ?array {
        $process = proc_open(['node', '-e', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fwrite($pipes[0], (string) json_encode($input, JSON_UNESCAPED_UNICODE));
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fclose($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        proc_close($process);
        $decoded = json_decode($output, true);
        return is_array($decoded) ? $decoded : null;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-parent-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $page = fn (string $head = '', string $body = ''): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script>\n{$head}\n</head>\n<body>\n<pcs-part name=\"menu\"></pcs-part>\n{$body}\n</body>\n</html>\n";
    $parent = fn (string $name): string => "<meta name=\"pcs-parent\" content=\"{$name}\">";
    $recordMeta = '<meta name="pcs-record" content="zz-rec">';
    $mold = '<article data-pcs-record="zz-rec"><template><h1>{{title}}</h1></template></article>';
    $menu = '<nav><pcs-link page="index" class="zz-link" current-class="zz-on zz-two">I</pcs-link><pcs-link page="contact" class="zz-link" current-class="zz-on zz-two" aria-current="step">C</pcs-link></nav>' . "\n";

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = SiteContract::swapForTesting(null);
    try {
        ResourceRegistry::register(new ResourceContract('zz-rec', ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'ZZ']], fn (int $count): array => []));

        echoTerminal('[1/3] Al servir');
        //Cada enlace del menú: [clases, aria-current].
        $links = function (string $html): array {
            $found = [];
            //RETORNO-IGNORADO: sin enlaces, la lista sale vacía y la prueba cae.
            preg_match_all('/<a ([^>]*)>([IC])<\/a>/', $html, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $value = fn (string $name): ?string => preg_match("/ {$name}=\"([^\"]*)\"/", " {$match[1]}", $attribute) === 1 ? $attribute[1] : null;
                $found[$match[2]] = [$value('class'), $value('aria-current')];
            }
            return $found;
        };
        $write = function (string $name, string $html) use ($root): void {
            SiteImporter::write("{$root}/site/{$name}.html", $html);
        };
        $write('parts/menu', $menu);
        $write('pages/index', $page());
        $write('pages/contact', $page($parent('index')));
        $write('pages/zz-item', $page($recordMeta . $parent('contact'), $mold));
        $write('pages/zz-tarde', $page('', $parent(' contact ')));
        $write('pages/zz-sola', $page());
        SiteImporter::write("{$root}/site/records.json", '{"zz-rec":"zz-item"}');
        $renderer = new SiteRenderer('zz-parent', "{$root}/site", "{$root}/cache");
        $item = $renderer->renderPage('zz-item', ['resource' => 'zz-rec', 'row' => ['title' => 'ZZ registro']]);
        $off = 'zz-link';
        $on = 'zz-link zz-on zz-two';
        $check($links($item) === ['I' => [$off, null], 'C' => [$on, 'true']] && str_contains($item, '<h1>ZZ registro</h1>'), 's1 en una ficha con pcs-parent, el menú (una parte) marca su sección: las clases de current-class y aria-current="true"', $dump($links($item)));
        $check($links($renderer->renderPage('contact')) === ['I' => [$on, 'true'], 'C' => [$on, 'page']], 's2 la propia página sigue con "page", y su sección, con "true"', $dump($links($renderer->renderPage('contact'))));
        $check($links($renderer->renderPage('zz-tarde')) === ['I' => [$off, null], 'C' => [$on, 'true']], 's3 la meta vale también en el <body>, tras el menú, y con espacios alrededor', $dump($links($renderer->renderPage('zz-tarde'))));
        $alone = $renderer->renderPage('zz-sola');
        $check($links($alone) === ['I' => [$off, null], 'C' => [$off, 'step']], 's4 sin la meta no se marca nada, y lo de una página no pasa a la siguiente', $dump($links($alone)));
        //Un enlace a la sección que no es del menú («Volver»): sin current-class, o con uno que no vale, queda como si no lo fuera.
        $link = fn (array $attributes, string $here, string $section): string => MarkRegistry::render('pcs-link', ['page' => 'contact'] + $attributes, 'V', new MarkContext('zz-parent', $here, null, null, null, $section));
        $bare = [];
        foreach ([['class' => 'zz-back'], ['class' => 'zz-back', 'aria-current' => 'step'], ['class' => 'zz-back', 'current-class' => ''], ['class' => 'zz-back', 'current-class' => '9 no']] as $attributes) {
            $bare[] = $link($attributes, 'zz-item', 'contact') === $link($attributes, 'zz-item', '') && !str_contains($link($attributes, 'zz-item', 'contact'), 'aria-current="true"');
        }
        $check($bare === [true, true, true, true] && str_contains($link(['current-class' => 'zz-on'], 'zz-item', 'contact'), ' class="zz-on" aria-current="true"'), 's6 sin un current-class válido, el enlace a la sección queda igual que sin sección: ni clases ni aria-current', $dump([$bare, $link(['class' => 'zz-back'], 'zz-item', 'contact')]));
        $check(str_contains($link(['class' => 'zz-back'], 'contact', ''), ' class="zz-back" aria-current="page"') && str_contains($link([], 'contact', 'contact'), ' aria-current="page"'), 's7 el enlace a la propia página lleva aria-current="page" también sin current-class', $link(['class' => 'zz-back'], 'contact', ''));
        $check(!str_contains($item . $renderer->renderPage('contact') . $renderer->renderPage('zz-tarde'), 'pcs-parent'), 's5 la meta no se sirve');
        echoTerminal(' ');

        echoTerminal('[2/3] Los errores, iguales en la importación y en CHECK');
        $rules = MarkRules::rules();
        $checkSource = (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/pcs/check.js');
        $runCheck = fn (array $files): ?array => $node('let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);process.stdout.write(JSON.stringify(m.exports.run(a.files,a.rules).problems))})', ['check' => $checkSource, 'files' => $files, 'rules' => $rules]);
        //Los problemas de una meta pcs-parent en un sitio: los del compilador y los de CHECK, con archivo, línea, texto y qué hacer.
        $both = function (array $pages, string $part) use ($runCheck): array {
            $records = SiteImporter::recordMap(array_map(Compiler::declaredRecords(...), $pages));
            $compiler = new Compiler('zz-parent', array_map(strval(...), array_keys($pages)), ['menu', 'zz'], $records);
            $server = [];
            $files = ['site/data/zz-rec.js' => ['text' => DesignerKit::dataScripts()['data/zz-rec.js']], 'site/parts/menu.html' => ['text' => '<p>ZZ</p>'], 'site/parts/zz.html' => ['text' => $part]];
            foreach ($pages as $name => $html) {
                $files["site/{$name}.html"] = ['text' => $html];
                foreach ($compiler->compile($html, Compiler::KIND_PAGE, (string) $name)['problems'] as $problem) {
                    $server[] = "site/{$name}.html:{$problem['line']} | {$problem['message']} | " . ($problem['fix'] ?? '');
                }
            }
            foreach ($compiler->compile($part, Compiler::KIND_PART, 'zz')['problems'] as $problem) {
                $server[] = "site/parts/zz.html:{$problem['line']} | {$problem['message']} | " . ($problem['fix'] ?? '');
            }
            $browser = array_map(fn (array $p): string => "{$p['file']}:{$p['line']} | {$p['message']} | {$p['fix']}", array_values(array_filter($runCheck($files) ?? [['level' => 'error', 'file' => '-', 'line' => 0, 'message' => 'sin node', 'fix' => '']], fn (array $p): bool => $p['level'] === 'error')));
            return [$server, $browser];
        };
        $base = ['index' => $page(), 'news' => $page()];
        $missingFix = 'Escribe el nombre de una página de site/, sin .html.';
        $cases = [
            'e0 bien: ninguno, tampoco en la portada ni en una <template>' => [['index' => $page($parent('news'), '<template>' . $parent('zz-nada') . '</template>'), 'news' => $page(), 'zz-a' => $page($recordMeta . $parent('news'), $mold)], '<p>ZZ</p>', []],
            'e0b bien: un espacio, también duro, pegado al nombre' => [$base + ['zz-a' => $page($parent(" news\u{00A0}"))], '<p>ZZ</p>', []],
            'e1 una página que no existe' => [$base + ['zz-a' => $page($parent('zz-nada'))], '<p>ZZ</p>', ["site/zz-a.html:4 | La sección de esta página es «zz-nada», una página que no existe. | {$missingFix}"]],
            'e2 con .html o en mayúsculas tampoco existe' => [$base + ['zz-a' => $page($parent('news.html')), 'zz-b' => $page($parent('News'))], '<p>ZZ</p>', ["site/zz-a.html:4 | La sección de esta página es «news.html», una página que no existe. | {$missingFix}", "site/zz-b.html:4 | La sección de esta página es «News», una página que no existe. | {$missingFix}"]],
            'e3 ella misma' => [$base + ['zz-a' => $page($parent('zz-a'))], '<p>ZZ</p>', ['site/zz-a.html:4 | La sección de esta página es ella misma. | Nombra otra página, o quita la meta pcs-parent.']],
            'e4 dos metas' => [$base + ['zz-a' => $page($parent('news') . "\n" . $parent('index'))], '<p>ZZ</p>', ['site/zz-a.html:5 | Esta página declara dos veces cuál es su sección. | Deja una sola <meta name="pcs-parent">.']],
            'e5 sin content, o vacío' => [$base + ['zz-a' => $page('<meta name="pcs-parent">'), 'zz-b' => $page($parent(' '))], '<p>ZZ</p>', array_map(fn (string $n): string => "site/{$n}.html:4 | La meta pcs-parent no dice cuál es la sección de la página. | Escribe el nombre de su página, sin .html: <meta name=\"pcs-parent\" content=\"news\">.", ['zz-a', 'zz-b'])],
            'e6 en una parte' => [$base, "<p>ZZ</p>\n" . $parent('news'), ['site/parts/zz.html:2 | La meta pcs-parent no puede ir en una parte. | Llévala a cada página de esa sección.']],
            'e7 una ficha: ningún <pcs-link> puede ir a ella' => [$base + ['zz-a' => $page($recordMeta, $mold), 'zz-b' => $page($parent('zz-a'))], '<p>ZZ</p>', ['site/zz-b.html:4 | La sección de esta página es «zz-a», la ficha de un recurso, y ningún enlace del menú puede ir a ella. | Nombra la página que lleva la lista de ese recurso.']],
        ];
        //Un espacio duro pegado al NOMBRE de la meta: las dos puertas la ven, y también la de la ficha (pcs-record).
        $hard = fn (string $meta): string => (string) preg_replace('/name="([^"]+)"/', "name=\"\u{00A0}$1\u{00A0}\"", $meta);
        $cases['e10 un espacio duro en el nombre de pcs-parent no la esconde'] = [$base + ['zz-a' => $page($hard($parent('zz-nada')))], '<p>ZZ</p>', ["site/zz-a.html:4 | La sección de esta página es «zz-nada», una página que no existe. | {$missingFix}"]];
        $cases['e11 ni en el de pcs-record, ni en su content: la página sigue siendo la ficha'] = [$base + ['zz-a' => $page($hard("<meta name=\"PCS-Record\" content=\"zz-rec\u{00A0}\">"), $mold), 'zz-b' => $page($parent('zz-a'))], '<p>ZZ</p>', ['site/zz-b.html:4 | La sección de esta página es «zz-a», la ficha de un recurso, y ningún enlace del menú puede ir a ella. | Nombra la página que lleva la lista de ese recurso.']];
        foreach ($cases as $case => [$pages, $part, $expected]) {
            [$server, $browser] = $both($pages, $part);
            sort($server);
            sort($browser);
            $check($server === $expected && $browser === $expected, $case, $dump(['servidor' => $server, 'CHECK' => $browser]));
        }
        $check(Compiler::declaredRecords($page($hard("<meta name=\"pcs-record\" content=\"zz-rec\u{00A0}\">"))) === ['zz-rec'], 'e12 el espacio duro tampoco entra en el nombre del recurso al listar las fichas del sitio');
        $inPart = (new Compiler('zz-parent', ['news'], []))->compile($parent('news') . '<p>ZZ</p>', Compiler::KIND_PART, 'zz');
        $wrong = (new Compiler('zz-parent', ['news'], []))->compile($page($parent('zz-nada')), Compiler::KIND_PAGE, 'zz-a');
        $check(!str_contains(CompiledView::describe($inPart['pieces']) . CompiledView::describe($wrong['pieces']), 'pcs-parent') && $wrong['parent'] === '', 'e8 con un error, la meta tampoco se sirve y no se marca nada');
        $compiler = new Compiler('zz-parent', ['news'], ['zz']);
        $compiled = $compiler->compile($page($parent('news')), Compiler::KIND_PAGE, 'zz-a')['parent'];
        $check($compiled === 'news' && $compiler->compile('<p>ZZ</p>', Compiler::KIND_PART, 'zz')['parent'] === '', 'e8b la sección de una página no pasa a la vista que se compila después');
        $check(MarkRules::formatVersion() === 4, 'e9 el formato vigente es el 4: esta meta no lo sube', (string) MarkRules::formatVersion());
        echoTerminal(' ');

        echoTerminal('[3/3] En la vista previa (pcs.js)');
        $source = (string) file_get_contents(DesignerKit::KIT_DIRECTORY . '/pcs/pcs.js');
        $code = '';
        foreach (['copyAttributes', 'moveChildren', 'currentPage', 'namedMeta', 'currentSection', 'markCurrent', 'markSectionLinks', 'renderLink'] as $function) {
            $code .= preg_match("/\n\tfunction {$function}\(.*?\n\t\}\n/s", $source, $match) === 1 ? $match[0] : '';
        }
        $script = <<<'JS'
let s=''
process.stdin.on('data', (d) => s += d).on('end', () => {
	const input = JSON.parse(s)
	const element = (attrs) => ({
		get attributes() { return Object.entries(attrs).map(([name, value]) => ({ name, value })) },
		getAttribute: (name) => name in attrs ? attrs[name] : null,
		setAttribute: (name, value) => { attrs[name] = value },
		classList: { add: (name) => { attrs.class = [...new Set((attrs.class || '').split(' ').filter(Boolean).concat(name))].join(' ') } },
		replaceWith: () => { },
		attrs,
	})
	const out = input.cases.map(([file, before, after]) => {
		let meta = before
		const document = { createElementNS: () => element({}), querySelectorAll: () => [element({ name: 'viewport', content: 'index' })].concat(meta === null ? [] : [element({ name: ' PCS-Parent\u00a0', content: meta })]) }
		const api = new Function('document', 'openFile', 'siteUrl', 'var otherLinks = [];' + input.code + 'return { renderLink: renderLink, markSectionLinks: markSectionLinks }')(document, () => file, (path) => path)
		const links = ['index', 'contact'].map((page) => api.renderLink(element({ page, class: 'zz-link', 'current-class': 'zz-on zz-two' })).nodes[0])
		//Los mismos enlaces sin current-class, y con uno vacío: un «Volver», fuera del menú.
		const bare = ['index', 'contact'].map((page) => api.renderLink(element({ page, class: 'zz-back' })).nodes[0]).concat(api.renderLink(element({ page: 'contact', class: 'zz-back', 'current-class': '' })).nodes[0])
		const state = (all) => all.map((link) => [link.attrs.class, link.attrs['aria-current'] || null])
		const early = state(links)
		meta = after
		api.markSectionLinks()
		return [early, state(links), state(bare)]
	})
	process.stdout.write(JSON.stringify(out))
})
JS;
        $preview = $node($script, ['code' => $code, 'cases' => [['zz-item.html', 'contact', 'contact'], ['contact.html', 'index', 'index'], ['zz-tarde.html', null, ' contact '], ['zz-sola.html', null, null]]]);
        $last = is_array($preview) ? array_column($preview, 1) : [];
        $check($last === [[[$off, null], [$on, 'true']], [[$on, 'true'], [$on, 'page']], [[$off, null], [$on, 'true']], [[$off, null], [$off, null]]], 'p1 los mismos enlaces marcados que al servir (s1 a s4), también con la meta leída después que el menú', $dump($preview));
        $check(($preview[0][0] ?? null) === [[$off, null], [$on, 'true']], 'p1b con la meta en el <head>, ya al pintar el enlace: los scripts del diseño lo ven marcado', $dump($preview));
        $back = fn (?string $index, ?string $contact): array => [['zz-back', $index], ['zz-back', $contact], ['zz-back', $contact]];
        $bareLinks = is_array($preview) ? array_column($preview, 2) : [];
        $check($bareLinks === [$back(null, null), $back(null, 'page'), $back(null, null), $back(null, null)], 'p3 sin current-class, el enlace a la sección tampoco se marca en la vista previa, llegue la meta antes o después; el de la propia página, con "page"', $dump($bareLinks));
        $check(preg_match('/settle\(\)\.then\(function \(\) \{\s*markSectionLinks\(\)/', $source) === 1, 'p2 y se vuelven a mirar cuando la página ya está entera');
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

})->setDescription('La sección de una página en el sitio por marcas (pcs-parent): el enlace que marca, servido y en la vista previa, y sus errores.')->setEffects([CliActions::EFFECT_NONE])->register();
