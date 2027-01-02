<?php

//El contrato que el proyecto amplía (ADR 0099 §3): el mismo veredicto en la importación y en CHECK.html (check.js, con
//node), con un contrato genérico sobre el sitio de ejemplo del kit.
//@areas nucleo

use PiecesPHP\PublicSite\FormActionRegistry;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/contract', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteContract] El contrato del proyecto: el mismo veredicto en la importación y en CHECK.html\e[39m");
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

    $example = basepath('app/classes/PiecesPHP/PublicSite/kit/example');
    $checkJs = (string) @file_get_contents(basepath('app/classes/PiecesPHP/PublicSite/kit/pcs/check.js'));
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-contract-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $textPattern = SiteImporter::TEXT_FILES_PATTERN;
    $mark = 'pcs-zz-tone';
    $projectFile = 'assets/zz-project.js';
    $projectSource = "{$root}/project/zz-project.js";
    $starterSource = "{$root}/project/zz-starter.html";
    $previewSource = "{$root}/project/{$mark}.preview.js";

    //Una copia del ejemplo (site/ y pcs.json) con la integración del proyecto y la marca, y un cambio: archivo relativo a
    //site/ => [buscar, poner] («» añade al final; null en «poner» borra el archivo).
    $makePackage = function (string $name, array $edits) use ($example, $root, $projectFile, $projectSource, $mark): string {
        $folder = "{$root}/{$name}";
        foreach (PublicSite::filesIn("{$example}/site") as $relative) {
            SiteImporter::copyFile("{$example}/site/{$relative}", "{$folder}/site/{$relative}");
        }
        SiteImporter::copyFile("{$example}/pcs.json", "{$folder}/pcs.json");
        SiteImporter::copyFile($projectSource, "{$folder}/site/{$projectFile}");
        $index = "{$folder}/site/index.html";
        SiteImporter::write($index, str_replace('<main class="wrap">', "<main class=\"wrap\">\n        <{$mark} tone=\"calm\"></{$mark}>", (string) file_get_contents($index)));
        foreach ($edits as $relative => [$search, $replace]) {
            $path = "{$folder}/site/{$relative}";
            if ($replace === null) {
                if (!unlink($path)) {
                    throw new \RuntimeException("el caso «{$name}» no pudo quitar {$relative}");
                }
                continue;
            }
            $text = (string) file_get_contents($path);
            if ($search !== '' && !str_contains($text, $search)) {
                throw new \RuntimeException("el caso «{$name}» no encuentra en {$relative} lo que cambia");
            }
            SiteImporter::write($path, $search === '' ? $text . $replace : (string) preg_replace('/' . preg_quote($search, '/') . '/', $replace, $text, 1));
        }
        return $folder;
    };

    //Los problemas de la importación (PHP), sin tocar nada fuera del temporal.
    $phpProblems = function (string $folder) use ($root): array {
        return (new SiteImporter($folder, 'zz-contrato', "{$root}/view", "{$root}/statics"))->check();
    };

    //Los problemas de check.js sobre los mismos archivos, con las mismas reglas (las del kit y las del proyecto).
    $jsProblems = function (string $folder, string $source, ?string $manifest = null) use ($textPattern): ?array {
        $files = [];
        foreach (PublicSite::filesIn("{$folder}/site") as $relative) {
            $files["site/{$relative}"] = ['text' => preg_match($textPattern, $relative) === 1 ? (string) file_get_contents("{$folder}/site/{$relative}") : ''];
        }
        if ($manifest !== null) {
            $files['pcs.json'] = ['text' => $manifest];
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

    $level = fn (?array $problems, string $wanted): array => array_values(array_filter($problems ?? [], fn (array $p): bool => $p['level'] === $wanted));
    //Lo que es del contrato, de un nivel: archivo, mensaje y qué hacer, iguales en los dos lados.
    $contractOf = function (?array $problems, string $wanted = 'error') use ($level): array {
        $found = [];
        foreach ($level($problems, $wanted) as $problem) {
            if (str_ends_with((string) $problem['fix'], SiteContract::FIX_SUFFIX)) {
                $found[] = $problem['file'] . ' | ' . $problem['message'] . ' | ' . $problem['fix'];
            }
        }
        sort($found);
        return $found;
    };
    $mentions = fn (?array $problems, string $file, string $text): bool => array_filter($problems ?? [], fn (array $p): bool => $p['level'] === 'error' && $p['file'] === $file && str_contains($p['message'], $text)) !== [];

    $savedMarks = MarkRegistry::swapForTesting(null);
    $savedContract = SiteContract::swapForTesting([]);
    $savedFiles = SiteContract::swapFilesForTesting(null);
    $savedHandled = SiteContract::swapHandledForTesting([]);
    //El ejemplo del kit pide <pcs-form action="contact">, que el framework registra solo con PUBLIC_AREA_CONTACT_FORMS:
    //en un clon que lo apaga, una acción contact de prueba mientras corre (aquí solo cuenta que exista).
    $contactStandIn = !FormActionRegistry::has('contact');
    if ($contactStandIn) {
        FormActionRegistry::register('contact', fn (): array => ['url' => 'https://zz-contacto.invalid/zz-contract', 'attributes' => [], 'js' => []]);
        echoTerminal("   \e[33mAVISO:\e[39m esta instalación no registra la acción contact (PUBLIC_AREA_CONTACT_FORMS apagado): la suite registra una de prueba mientras corre.");
    }
    try {
        SiteImporter::write($projectSource, "//La integración de un proyecto de prueba.\n");
        SiteImporter::write($starterSource, "<div id=\"zz-starter\"></div>\n");
        SiteImporter::write($previewSource, "window.PCSPreview && window.PCSPreview.define('{$mark}', function () {})\n");

        echoTerminal('[1/5] El registro del proyecto: lo que acepta y lo que rechaza');
        $rule = ['attributes' => ['tone' => ['required' => true, 'values' => ['calm', 'loud']]], 'content' => MarkRules::CONTENT_EMPTY];
        MarkRegistry::register($mark, fn (array $attributes, string $inner, $context): string => '<span></span>', $rule, $previewSource);
        SiteContract::requireElement(SiteContract::ALL_PAGES, 'pcs-part[name="menu"]', 1, 1, 'Cada página lleva el menú, una vez.');
        SiteContract::requireText('index', '<pcs-meta>', 'La portada lleva sus metadatos.');
        SiteContract::requireText('contact', 'zz-solo-aviso', 'Un texto que el proyecto no puede dictar al pie de la letra.', true);
        SiteContract::forbidText(SiteContract::ALL_PAGES, 'zz-prohibido', 'Un texto que el proyecto no admite.');
        SiteContract::requireFile('assets/site.css', 'La hoja de estilos del sitio.');
        SiteContract::requireFile($projectFile, 'La integración del proyecto.', $projectSource);
        SiteContract::starterFile('parts/zz-starter.html', $starterSource);
        SiteContract::handleAttributes('data-zz-');
        $rules = MarkRules::rules();
        $check(($rules['contract'] ?? null) === SiteContract::all() && count(SiteContract::all()) === 6, 'a1 las seis exigencias van en las reglas (`contract`), en su orden', (string) json_encode($rules['contract'] ?? null, JSON_UNESCAPED_UNICODE));
        $check(($rules['marks'][$mark] ?? null) === $rule && ($rules['previews'][$mark] ?? null) === MarkRules::PREVIEW_DIRECTORY . "/{$mark}.js", 'a2 la marca del proyecto va en las reglas con su regla y su vista previa');
        $check(($rules['handledAttributes'] ?? null) === ['data-zz-'] && SiteContract::projectFiles() === [$projectFile => $projectSource] && SiteContract::starterFiles() === ['parts/zz-starter.html' => $starterSource], 'a3 los prefijos manejados, los archivos del proyecto y las piezas de partida quedan registrados');
        $check(MarkRules::fingerprint() !== (string) sha1(json_encode(MarkRules::kitRules()) ?: ''), 'a4 la huella de las reglas cambia con lo del proyecto (las vistas compiladas se rehacen)');
        $rejects = [
            'selector con espacio' => fn () => SiteContract::requireElement('*', 'div p'),
            'destino que sube' => fn () => SiteContract::requireFile('../fuera.txt'),
            'límites al revés' => fn () => SiteContract::requireElement('*', 'p', 2, 1),
            'texto vacío' => fn () => SiteContract::requireText('*', ''),
            'origen que no existe' => fn () => SiteContract::requireFile('assets/x.js', '', "{$root}/no-existe.js"),
            'pieza sin origen' => fn () => SiteContract::starterFile('parts/x.html', "{$root}/no-existe.html"),
            'prefijo mal formado' => fn () => SiteContract::handleAttributes('zz-'),
            'regla de una marca del kit' => fn () => MarkRegistry::replace('pcs-part', fn (): string => '', ['attributes' => [], 'content' => 'empty']),
            'regla con otra forma' => fn () => MarkRegistry::register('pcs-zz-otra', fn (): string => '', ['attributes' => [], 'content' => 'cualquiera']),
            'vista previa que no es .js' => fn () => MarkRegistry::register('pcs-zz-otra', fn (): string => '', null, $starterSource),
        ];
        $accepted = [];
        foreach ($rejects as $name => $call) {
            try {
                $call();
                $accepted[] = $name;
            } catch (\InvalidArgumentException $e) {
            }
        }
        $check($accepted === [] && count(SiteContract::all()) === 6, 'a5 lo que no vale se rechaza al registrarlo, sin dejar nada a medias', implode(', ', $accepted));
        $check($checkJs !== '' && trim((string) shell_exec('node --version 2>/dev/null')) !== '', 'a6 hay check.js y node para ejecutarlo');
        echoTerminal(' ');

        echoTerminal('[2/5] El mismo paquete, en las dos puertas: un caso por regla');
        $good = $makePackage('bueno', []);
        $phpGood = $phpProblems($good);
        $jsGood = $jsProblems($good, $checkJs);
        $check($level($phpGood, 'error') === [] && $level($jsGood, 'error') === [] && $jsGood !== null, 'b1 el ejemplo con lo que el contrato pide: 0 errores en la importación y en CHECK.html', (string) json_encode(['php' => $level($phpGood, 'error'), 'js' => $level($jsGood, 'error')], JSON_UNESCAPED_UNICODE));
        $check($contractOf($phpGood, 'aviso') !== [] && $contractOf($phpGood, 'aviso') === $contractOf($jsGood, 'aviso'), 'b2 requireText(…, warningOnly): aviso, el mismo en las dos puertas, y no error', (string) json_encode(['php' => $contractOf($phpGood, 'aviso'), 'js' => $contractOf($jsGood, 'aviso')], JSON_UNESCAPED_UNICODE));
        $cases = [
            'elemento-falta' => [['news.html' => ['<pcs-part name="menu"></pcs-part>', '']], 'site/news.html', 'menú'],
            'elemento-sobra' => [['news.html' => ['<pcs-part name="menu"></pcs-part>', '<pcs-part name="menu"></pcs-part><pcs-part name="menu"></pcs-part>']], 'site/news.html', 'menú'],
            'texto-falta' => [['index.html' => ['<pcs-meta></pcs-meta>', '']], 'site/index.html', 'metadatos'],
            'texto-prohibido' => [['contact.html' => ['', "\n<!-- zz-prohibido -->\n"]], 'site/contact.html', 'no admite'],
            'archivo-falta' => [['assets/site.css' => ['', null]], 'site/assets/site.css', 'hoja de estilos'],
        ];
        $folders = [];
        foreach ($cases as $name => [$edits, $file, $text]) {
            $folders[$name] = $makePackage($name, $edits);
            $php = $phpProblems($folders[$name]);
            $js = $jsProblems($folders[$name], $checkJs);
            $same = $contractOf($php) === $contractOf($js) && $contractOf($php) !== [];
            $check($js !== null && $mentions($php, $file, $text) && $mentions($js, $file, $text) && $same, "b-{$name} error en las dos puertas, con el mismo archivo, mensaje y «qué hacer»", (string) json_encode(['php' => $contractOf($php), 'js' => $contractOf($js)], JSON_UNESCAPED_UNICODE));
        }
        $badMark = $makePackage('marca-mal', ['index.html' => ["<{$mark} tone=\"calm\">", "<{$mark} tone=\"otro\">"]]);
        $phpMark = $level($phpProblems($badMark), 'error');
        $jsMark = $level($jsProblems($badMark, $checkJs), 'error');
        $check(array_filter($phpMark, fn (array $e): bool => $e['file'] === 'site/index.html' && str_contains($e['message'], 'otro')) !== [] && array_filter($jsMark, fn (array $e): bool => $e['file'] === 'site/index.html' && str_contains($e['message'], 'otro')) !== [], "b-marca la regla de la marca del proyecto ({$mark} tone=\"otro\"): error en la importación y en CHECK.html", (string) json_encode(['php' => $phpMark, 'js' => $jsMark], JSON_UNESCAPED_UNICODE));
        $changed = $makePackage('integracion-cambiada', [$projectFile => ['', "\n//cambiado\n"]]);
        $manifest = (string) json_encode(['name' => 'zz-contrato', 'formatVersion' => MarkRules::formatVersion(), 'files' => new \stdClass(), 'protected' => ["site/{$projectFile}" => (string) hash_file('sha256', $projectSource)]]);
        $phpChanged = $phpProblems($changed);
        $jsChanged = $jsProblems($changed, $checkJs, $manifest);
        $check($mentions($phpChanged, "site/{$projectFile}", 'es del proyecto') && $mentions($jsChanged, "site/{$projectFile}", 'es del proyecto') && !$mentions($phpGood, "site/{$projectFile}", 'es del proyecto'), 'b-integracion un archivo del proyecto cambiado: error en la importación y en CHECK.html («es del proyecto»); el bueno, no', (string) json_encode(['php' => $level($phpChanged, 'error'), 'js' => $level($jsChanged, 'error')], JSON_UNESCAPED_UNICODE));
        $fake = $makePackage('manejado', ['contact.html' => ['', "\n<a data-zz-open>Abrir</a>\n<a>Sin destino</a>\n"]]);
        $fakes = array_values(array_filter($jsProblems($fake, $checkJs) ?? [], fn (array $p): bool => $p['file'] === 'site/contact.html' && str_contains($p['message'], 'sin href')));
        $check(count($fakes) === 1, 'b-manejado en CHECK.html un enlace con un prefijo manejado por el proyecto (data-zz-) no finge; el otro, sí', (string) json_encode($fakes, JSON_UNESCAPED_UNICODE));
        $textMissing = (string) ($folders['texto-falta'] ?? '');
        echoTerminal(' ');

        echoTerminal('[3/5] La exportación: el origen es un punto de partida');
        $asWarnings = SiteExporter::contractAsWarnings($phpProblems($textMissing), "{$textMissing}/site");
        $asWarningsChanged = SiteExporter::contractAsWarnings($phpChanged, "{$changed}/site");
        $check($contractOf($asWarnings) === [] && !$mentions($asWarningsChanged, "site/{$projectFile}", 'es del proyecto'), 'e1 al exportar, lo que el contrato pide y el origen no cumple baja a aviso, y un archivo del proyecto distinto también (el paquete lleva el suyo)');
        echoTerminal(' ');

        echoTerminal('[4/5] Qué cuenta un selector: las rutas de una página de carpeta y las marcas por atributo');
        $counted = "{$root}/cuenta";
        $scripts = "<script src=\"../../assets/p.js\"></script>\n<script src=\"./assets/p.js\"></script>\n<img src=\"../../assets/a.png\" alt=\"\">\n";
        SiteImporter::write("{$counted}/site/index.html", "<script src=\"assets/p.js\"></script>\n");
        SiteImporter::write("{$counted}/site/otra.html", $scripts);
        SiteImporter::write("{$counted}/site/parts/pie.html", $scripts);
        SiteImporter::write("{$counted}/site/pages/temas/riego.html", implode("\n", [
            '<script src="../../assets/p.js"></script>',
            '<script src="../../../assets/p.js"></script>',
            '<script src="assets/tal-cual.js"></script>',
            '<img srcset="../../assets/a.webp 1x,  ../../assets/b.webp   2x" src="foto.jpg" alt="">',
            '<a href="../../contact.html?x=1#y">x</a>',
            '<p title="../../assets/p.js">x</p>',
            '<form data-pcs-form="contact" class="caja ancha" id="zz" action="#" method="get"></form>',
            '<pcs-form action="contact"></pcs-form>',
            '<div data-pcs-form="contact"></div>',
            '<form data-pcs-form="contact" data-pcs-list="zz"></form>',
            '<h1 class="t" data-pcs-text="lema">Hola</h1>',
            '<p><pcs-text key="lema">Hola</pcs-text></p>',
            '<a data-pcs-link="index" data-pcs-anchor="pie" href="index.html">x</a>',
            '<div data-pcs-link="index">x</div>',
            '<img data-pcs-image="logo" src="x.png" alt="Logo">',
        ]) . "\n");
        //Destino y selector => cuántas veces está en cada página.
        $riego = 'site/pages/temas/riego.html';
        $counts = [
            ['*', 'script[src="assets/p.js"]', ['site/index.html' => 1, 'site/otra.html' => 0, $riego => 1]],
            ['parts/pie', 'script[src="assets/p.js"]', ['site/parts/pie.html' => 0]],
            ['otra', 'script[src="./assets/p.js"]', ['site/otra.html' => 1]],
            ['temas/riego', 'script[src="./assets/p.js"]', [$riego => 1]],
            ['temas/riego', 'script[src="../../../assets/p.js"]', [$riego => 1]],
            ['temas/riego', 'script[src="assets/tal-cual.js"]', [$riego => 1]],
            ['temas/riego', 'img[srcset="assets/a.webp 1x, assets/b.webp 2x"]', [$riego => 1]],
            ['temas/riego', 'img[srcset="assets/a.webp 1x"]', [$riego => 0]],
            ['temas/riego', 'img[src="pages/temas/foto.jpg"]', [$riego => 1]],
            ['temas/riego', 'a[href="contact.html?x=1#y"]', [$riego => 1]],
            ['temas/riego', 'a[href="contact.html"]', [$riego => 0]],
            ['temas/riego', 'p[title="assets/p.js"]', [$riego => 0]],
            ['temas/riego', 'pcs-form[action="contact"]', [$riego => 2]],
            ['temas/riego', 'form', [$riego => 2]],
            ['temas/riego', 'form[data-pcs-form="contact"]', [$riego => 2]],
            ['temas/riego', '[action="contact"]', [$riego => 1]],
            ['temas/riego', 'pcs-form[class="caja ancha"]', [$riego => 1]],
            ['temas/riego', 'pcs-form.ancha#zz[action="contact"]', [$riego => 1]],
            ['temas/riego', 'pcs-form#zz[action="otra"]', [$riego => 0]],
            ['temas/riego', 'pcs-form[method]', [$riego => 0]],
            ['temas/riego', 'h1', [$riego => 1]],
            ['temas/riego', 'pcs-text[key="lema"]', [$riego => 2]],
            ['temas/riego', 'pcs-text.t[key="lema"]', [$riego => 1]],
            ['temas/riego', 'pcs-link[page="index"][anchor="pie"]', [$riego => 1]],
            ['temas/riego', 'pcs-link', [$riego => 1]],
            ['temas/riego', 'pcs-link[href]', [$riego => 0]],
            ['temas/riego', 'pcs-image[brand="logo"][alt="Logo"]', [$riego => 1]],
            ['temas/riego', 'pcs-image[src]', [$riego => 0]],
        ];
        $expectedCounts = ["{$riego} h1 o pcs-text" => 2];
        //Un límite que nada cumple: cada exigencia dice su cuenta. La última, con dos selectores: el <h1> cuenta una vez.
        $savedCounts = SiteContract::swapForTesting([['type' => SiteContract::TYPE_ELEMENT, 'target' => 'temas/riego', 'selector' => 'h1 o pcs-text', 'matches' => [SiteContract::parseSelector('h1'), SiteContract::parseSelector('pcs-text')], 'min' => 99, 'max' => 99, 'message' => 'ZZ']]);
        $countsOf = function (?array $problems): array {
            $found = [];
            foreach ($problems ?? [] as $p) {
                if (preg_match('/^Hay (\d+) «(.*)» y tiene que haber exactamente 99\./', (string) $p['fix'], $m) === 1) {
                    $found["{$p['file']} {$m[2]}"] = (int) $m[1];
                }
            }
            ksort($found);
            return $found;
        };
        try {
            foreach ($counts as [$target, $selector, $byFile]) {
                SiteContract::requireElement($target, $selector, 99, 99, 'ZZ');
                foreach ($byFile as $file => $count) {
                    $expectedCounts["{$file} {$selector}"] = $count;
                }
            }
            ksort($expectedCounts);
            $phpCounts = $countsOf($phpProblems($counted));
            $jsCounts = $countsOf($jsProblems($counted, $checkJs));
            $differs = fn (array $got): string => (string) json_encode(array_diff_assoc($got, $expectedCounts) + array_diff_key($expectedCounts, $got), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            $check($phpCounts === $expectedCounts, 'k1 en la importación, cada selector cuenta lo suyo: la ruta desde site/ vale en una página de carpeta (no en la raíz ni en una parte), y la marca por atributo cuenta como la marca', $differs($phpCounts));
            $check($jsCounts === $expectedCounts, 'k2 y en CHECK.html, lo mismo', $differs($jsCounts));
            $withoutPages = str_replace("return contractMatches(node, match, base) || asMark !== null && contractMatches(asMark, match, base)", "return contractMatches(node, match, '') || asMark !== null && contractMatches(asMark, match, '')", $checkJs);
            $withoutMarks = str_replace(' || asMark !== null && contractMatches(asMark, match, base)', '', $checkJs);
            $noPages = $countsOf($jsProblems($counted, $withoutPages));
            $noMarks = $countsOf($jsProblems($counted, $withoutMarks));
            $check($withoutPages !== $checkJs && $withoutMarks !== $checkJs && ($noPages["{$riego} script[src=\"assets/p.js\"]"] ?? null) === 0 && ($noMarks["{$riego} pcs-form[action=\"contact\"]"] ?? null) === 1, 'k9 CANARIO: check.js sin la carpeta de la página, o sin la forma por atributo, cuenta de menos y k2 caería', (string) json_encode([$noPages, $noMarks], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        } finally {
            SiteContract::swapForTesting($savedCounts);
        }
        echoTerminal(' ');

        echoTerminal('[5/5] Canarios');
        $withoutCheck = str_replace('checkContract(Array.isArray(rules.contract) ? rules.contract : [])', '', $checkJs);
        $canary = $withoutCheck !== $checkJs ? $contractOf($jsProblems($textMissing, $withoutCheck)) : ['sin cambio'];
        $check($canary === [] && $contractOf($phpProblems($textMissing)) !== [], 'c1 CANARIO: check.js sin checkContract() deja de ver lo que la importación sí ve, y b-texto-falta caería', (string) json_encode($canary, JSON_UNESCAPED_UNICODE));
        $saved = SiteContract::swapForTesting([]);
        try {
            $check($contractOf($phpProblems($textMissing)) === [], 'c2 CANARIO: sin exigencias registradas, la importación no da el error: lo da el contrato, no otra cosa');
        } finally {
            SiteContract::swapForTesting($saved);
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        if ($contactStandIn) {
            FormActionRegistry::remove('contact');
        }
        MarkRegistry::swapForTesting($savedMarks);
        SiteContract::swapForTesting($savedContract);
        SiteContract::swapFilesForTesting($savedFiles);
        SiteContract::swapHandledForTesting($savedHandled);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró y el registro vuelve a como estaba', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El contrato que el proyecto amplía: el mismo veredicto en la importación (PHP) y en CHECK.html (check.js), un caso por regla; y qué cuenta un selector en una página de carpeta y con una marca por atributo.')->setEffects([CliActions::EFFECT_NONE])->register();
