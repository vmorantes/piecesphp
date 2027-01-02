<?php

//El kit del diseñador (ADR 0084): sin Shadow DOM, reglas por .pcs/rules.js desde rules.json, {{campos}} como texto,
//el ejemplo al día y los permisos que niegan a su agente tocar lo protegido y borrar en masa.

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/kit', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteKit] El kit del diseñador: vista previa, reglas compartidas y escapado\e[39m");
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

    $kit = rtrim(str_replace('\\', '/', basepath('')), '/') . '/app/classes/PiecesPHP/PublicSite/kit';
    $read = function (string $relative) use ($kit): string {
        $path = "{$kit}/{$relative}";
        return is_file($path) ? (string) file_get_contents($path) : '';
    };

    //Lo que la suite exige del lector, sobre un texto: así el canario prueba que cada regla caza su contraejemplo.
    $previewProblems = function (string $source, array $marks): array {
        $source = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $source);
        $problems = [];
        if (preg_match('/attachShadow|shadowRoot/', $source) === 1) {
            $problems[] = 'shadow';
        }
        if (!str_contains($source, "loadScript('.pcs/rules.js')") || !str_contains($source, 'window.PCS_RULES')) {
            $problems[] = 'rules-route';
        }
        if (preg_match('/rules\.json[\'"]/', $source) === 1 || preg_match('/\bfetch\(\s*[^)]*rules/', $source) === 1) {
            $problems[] = 'rules-fetch';
        }
        $start = strpos($source, 'function fillNode(');
        $end = $start === false ? false : strpos($source, 'function renderList(', $start);
        $fill = $start === false || $end === false ? '' : substr($source, $start, $end - $start);
        if ($fill === '' || !str_contains($fill, 'node.textContent = fill(') || !str_contains($fill, 'node.setAttribute(attribute.name, value)')) {
            $problems[] = 'escape-missing';
        }
        if (preg_match('/innerHTML|outerHTML|insertAdjacentHTML|document\.write/', $fill) === 1) {
            $problems[] = 'escape-html';
        }
        if (preg_match_all('/innerHTML|outerHTML|insertAdjacentHTML/', $source) !== 1 || !str_contains($source, 'holder.innerHTML = parts[name]')) {
            $problems[] = 'html-sink';
        }
        //document.write, solo uno: un <script src> con la URL escapada o la llamada fija que reanuda la carga.
        if (preg_match_all('/document\.write/', $source) !== 1 || !str_contains($source, 'document.write(tag)') || !str_contains($source, "var tag = url ? '<script src=\"' + url.replace(/&/g, '&amp;').replace(/\"/g, '&quot;') + '\"><\\/script>' : '<script>window.PCSPreview.resume()<\\/script>'")) {
            $problems[] = 'write-sink';
        }
        //D1: un <script> normal escribe rules.js, parts.js y los datos, que paran la lectura; cada marca se pinta al leerse.
        if (preg_match("/!script\.async && !script\.defer\) \{.*?writing = true\s*loadScript\('\.pcs\/rules\.js'\)\s*loadScript\('parts\/parts\.js'\)\s*writeScript\(null\)/s", $source) !== 1
            || preg_match("/window\.PCS_RESOURCES.*?loadScript\('data\/' \+ resource \+ '\.js'\)/s", $source) !== 1
            || preg_match('/connectedCallback\(\) \{\s*if \(!painting\) \{\s*pending\.push\(this\)\s*flush\(\)/', $source) !== 1
            || !str_contains($source, 'new MutationObserver(flush)')) {
            $problems[] = 'parse-time';
        }
        if (preg_match('/function markInTemplate\([a-z]++\) \{.*?problemBox\(inner\[i\]/s', $source) !== 1 || preg_match('/var copy = document\.importNode\(template\.content, true\)\s*markInTemplate\(copy\)/', $source) !== 1) {
            $problems[] = 'template-marks';
        }
        if (!str_contains($source, "|| (all ? all.marks['pcs-list'].attributes.count.default : 0)") || preg_match('/for \(var i = 0; i < count; i\+\+\) \{\s*repeated\.push\(items\[i % items\.length\]\)/', $source) !== 1) {
            $problems[] = 'default-count';
        }
        foreach ($marks as $mark) {
            if (preg_match('/\'' . preg_quote($mark, '/') . '\':\s*render[A-Z]/', $source) !== 1) {
                $problems[] = "behavior:{$mark}";
            }
        }
        return $problems;
    };

    echoTerminal('[1/6] Archivos del kit');
    $required = ['CHECK.html', 'GUIDE.html', 'pcs/pcs.js', 'pcs/check.js', 'pcs/rules.json', 'pcs/rules.js', 'pcs/kit.css', 'package-map.json', 'agent-settings/settings.json'];
    $missing = array_values(array_filter($required, fn (string $file): bool => !is_file("{$kit}/{$file}")));
    $check($missing === [], 'k1 están los archivos del kit', implode(', ', $missing));
    $external = [];
    foreach (['CHECK.html', 'GUIDE.html', 'pcs/pcs.js', 'pcs/check.js'] as $file) {
        if (preg_match('/<(script|link)[^>]+(src|href)\s*=\s*["\']?(https?:)?\/\//i', $read($file)) === 1) {
            $external[] = $file;
        }
    }
    $check($external === [], 'k2 nada se carga de internet: funciona sin conexión y con doble clic', implode(', ', $external));
    echoTerminal(' ');

    echoTerminal('[2/6] Reglas: una sola fuente');
    $rules = json_decode($read('pcs/rules.json'), true);
    $check(is_array($rules) && isset($rules['marks']) && is_array($rules['marks']), 'r1 pcs/rules.json se lee y trae marks');
    $marks = is_array($rules) && is_array($rules['marks'] ?? null) ? array_keys($rules['marks']) : [];
    $generated = $read('pcs/rules.js');
    $prefix = "window.PCS_RULES = ";
    $at = strpos($generated, $prefix);
    $embedded = $at === false ? null : json_decode(substr($generated, $at + strlen($prefix)), true);
    $check($embedded !== null && $embedded === $rules, 'r2 pcs/rules.js es rules.json tal cual (si falla: abre CHECK.html sobre el kit, o regenera con check.js buildRulesJs)');
    $floors = [\PiecesPHP\PublicSite\MarkRules::EXECUTABLE_FILES_FLOOR, \PiecesPHP\PublicSite\MarkRules::UNSERVED_FILES_FLOOR, \PiecesPHP\PublicSite\MarkRules::PAGE_MAX_BYTES];
    $check([$rules['forbiddenFilesPattern'] ?? null, $rules['unservedFilesPattern'] ?? null, $rules['pageMaxBytes'] ?? null] === $floors, 'r2b los archivos prohibidos y el tope de una página de rules.json son los de MarkRules');
    $checkJs = $read('pcs/check.js');
    $check(str_contains($checkJs, 'var PAGE_MAX_BYTES = ' . \PiecesPHP\PublicSite\MarkRules::PAGE_MAX_BYTES . "\n"), 'r2c y el tope que usa check.js si las reglas no lo traen, también');
    $check(str_contains($checkJs, "var RULES_FILE = READER + 'rules.json'") && str_contains($checkJs, 'files[RULES_FILE]') && preg_match('/\bmarks\s*=\s*\[|var\s+KNOWN_MARKS/', $checkJs) !== 1, 'r3 el comprobador toma las marcas de rules.json, sin lista propia');
    $checkHtml = $read('CHECK.html');
    $check(str_contains($checkHtml, '<script src="site/.pcs/rules.js"></script>') && str_contains($checkHtml, '<script src="site/.pcs/check.js"></script>'), 'r4 CHECK.html carga las reglas y el comprobador con <script>, que vale con doble clic');
    echoTerminal(' ');

    $validatesValues = function (string $source): bool {
        $source = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $source);
        return preg_match('/Array\.isArray\(spec\.values\)\s*&&\s*spec\.values\.indexOf\(value\)\s*===\s*-1\)\s*\{\s*(report\(\s*\'error\'|return\s+\')/', $source) === 1;
    };
    $withValues = array_keys(array_filter(array_map(fn (array $mark): array => array_filter($mark['attributes'] ?? [], fn ($spec): bool => is_array($spec) && is_array($spec['values'] ?? null)), is_array($rules) ? ($rules['marks'] ?? []) : [])));
    $check($withValues !== [] && $validatesValues($checkJs) && $validatesValues($read('pcs/pcs.js')), 'r5 «values» de las reglas se valida igual para cualquier atributo, en el comprobador y en la vista previa (hoy en: ' . implode(', ', $withValues) . ')');
    $mutatedValues = str_replace('spec.values.indexOf(value) === -1', 'false', $checkJs);
    $check($mutatedValues !== $checkJs && !$validatesValues($mutatedValues), 'r6 CANARIO: sin la validación de «values», r5 cae');
    echoTerminal(' ');

    echoTerminal('[3/6] El lector de vista previa');
    $pcs = $read('pcs/pcs.js');
    $problems = $previewProblems($pcs, $marks);
    $check(!in_array('shadow', $problems, true), 'p1 pcs.js no usa Shadow DOM');
    $check(!in_array('rules-route', $problems, true) && !in_array('rules-fetch', $problems, true), 'p2 pcs.js lee las reglas por .pcs/rules.js (window.PCS_RULES), nunca pidiendo rules.json');
    $check(!in_array('escape-missing', $problems, true) && !in_array('escape-html', $problems, true), 'p3 {{campo}} se sustituye con textContent y setAttribute, sin innerHTML');
    $check(!in_array('html-sink', $problems, true), 'p4 el único innerHTML es el de las partes del diseñador, nunca con datos');
    $check(!in_array('write-sink', $problems, true), 'p10 el único document.write escribe un <script src> con la URL escapada o la llamada fija que reanuda la carga');
    $check(!in_array('parse-time', $problems, true), 'p11 desde <head>, pcs.js para la lectura hasta tener reglas, partes y datos, y pinta cada marca al leerla: antes que los scripts del diseñador');
    $noBehavior = array_values(array_filter($problems, fn (string $problem): bool => str_starts_with($problem, 'behavior:')));
    $check($marks !== [] && $noBehavior === [], 'p5 cada marca de rules.json tiene su vista previa en pcs.js', implode(', ', $noBehavior));
    $check(!in_array('template-marks', $problems, true), 'p8 una marca dentro del molde de una lista no se pinta en la vista previa: queda su recuadro rojo, como en el servidor');
    $check(!in_array('default-count', $problems, true), 'p9 sin count, la vista previa pinta el «default» de count de las reglas, repitiendo los ejemplos si son menos');
    $check(str_contains($checkHtml, 'webkitdirectory') && str_contains($checkHtml, 'showDirectoryPicker'), 'p6 CHECK.html elige la carpeta con showDirectoryPicker y, si no, con webkitdirectory');

    $canaries = [
        'shadow' => str_replace('var holder = document.createElement(\'template\')', 'element.attachShadow({ mode: \'open\' }); var holder = document.createElement(\'template\')', $pcs),
        'escape-missing' => str_replace('node.textContent = fill(', 'node.parentNode.innerHTML = fill(', $pcs),
        'rules-fetch' => str_replace("loadScript('.pcs/rules.js')", "fetch('.pcs/rules.json')", $pcs),
        'behavior:pcs-form' => str_replace("'pcs-form': renderForm,", '', $pcs),
        'template-marks' => str_replace("\t\t\tmarkInTemplate(copy)\n", '', $pcs),
        'default-count' => str_replace("|| (all ? all.marks['pcs-list'].attributes.count.default : 0)", '|| 3', $pcs),
        'write-sink' => str_replace("url.replace(/&/g, '&amp;').replace(/\"/g, '&quot;')", 'url', $pcs),
        'parse-time' => str_replace("\t\t\tloadScript('parts/parts.js')\n", '', $pcs),
    ];
    $caught = [];
    foreach ($canaries as $expected => $mutated) {
        if ($mutated !== $pcs && in_array($expected, $previewProblems($mutated, $marks), true)) {
            $caught[] = $expected;
        }
    }
    $check(count($caught) === count($canaries), 'p7 CANARIO: quitar el escapado, usar Shadow DOM, pedir rules.json, quitar una vista previa, pintar marcas del molde, fijar el count, escribir la URL sin escapar o no esperar a parts.js hace caer la suite', 'cazados: ' . implode(', ', $caught));
    echoTerminal(' ');

    echoTerminal('[4/6] Paridad con el servidor: datos en URL y en sitios donde el escapado no protege');
    $parity = function (string $pcsSource, string $checkSource): array {
        $strip = fn (string $source): string => (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $source);
        $pcsSource = $strip($pcsSource);
        $checkSource = $strip($checkSource);
        $function = function (string $source): string {
            return preg_match('/\tfunction safeUrl\(value\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
        };
        $list = function (string $source): ?array {
            return preg_match("/var URL_ATTRIBUTES = (\\[[^\\]]*\\])/", $source, $match) === 1 ? json_decode(str_replace("'", '"', $match[1]), true) : null;
        };
        $problems = [];
        $safe = $function($pcsSource);
        $whitelist = ["replace(/^[\\x00-\\x20]+/, '')", "replace(/[\\t\\r\\n]/g, '')", '/^(https?:\\/\\/|mailto:|tel:|\\/|\\.\\/|\\.\\.\\/|#|\\?)/i', 'colon === -1 || (slash !== -1 && slash < colon)'];
        if ($safe === '' || $safe !== $function($checkSource) || count(array_filter($whitelist, fn (string $piece): bool => !str_contains($safe, $piece))) > 0) {
            $problems[] = 'm1-safeurl';
        }
        if ($list($pcsSource) !== \PiecesPHP\PublicSite\Compiler::URL_FIELD_ATTRIBUTES || $list($checkSource) !== \PiecesPHP\PublicSite\Compiler::URL_FIELD_ATTRIBUTES) {
            $problems[] = 'm1-attributes';
        }
        if (!str_contains($pcsSource, "asUrl || type === 'url' || type === 'image' ? safeUrl(value) : value") || !str_contains($pcsSource, 'URL_ATTRIBUTES.indexOf(attribute.name.toLowerCase()) !== -1') || preg_match('/javascript:\//i', $pcsSource) === 1) {
            $problems[] = 'm1-preview';
        }
        if (!str_contains($checkSource, 'safeUrl(value) === \'\'') || !str_contains($checkSource, 'URL_ATTRIBUTES.indexOf(attribute) !== -1')) {
            $problems[] = 'm1-check';
        }
        if (!str_contains($pcsSource, "element.localName === 'script' || element.localName === 'style'") || !str_contains($pcsSource, "name.indexOf('on') === 0 || name === 'style'") || preg_match('/var unsafe = unsafePlaceholder\(template\.content\)\s*if \(unsafe\) \{\s*problemBox\(/', $pcsSource) !== 1) {
            $problems[] = 'm2-preview';
        }
        if (!str_contains($checkSource, "/^on/i.test(attribute) || attribute === 'style'") || preg_match("/node\\.parent\\.tag === 'script' \\|\\| node\\.parent\\.tag === 'style'\\) && node\\.text\\.indexOf\\('\\{\\{'\\) !== -1\\) \\{\\s*report\\('error'/", $checkSource) !== 1) {
            $problems[] = 'm2-check';
        }
        return $problems;
    };
    $parityProblems = $parity($pcs, $checkJs);
    $check(!in_array('m1-safeurl', $parityProblems, true), 'm1 safeUrl() es el mismo en pcs.js y check.js, con la lista blanca del servidor (C0 y \\t\\r\\n fuera; http(s), mailto, tel, /, ./, ../, #, ? o sin «:» antes de «/»)');
    $check(!in_array('m1-attributes', $parityProblems, true), 'm2 los atributos de URL de pcs.js y check.js son los de Compiler::URL_FIELD_ATTRIBUTES');
    $check(!in_array('m1-preview', $parityProblems, true) && !in_array('m1-check', $parityProblems, true), 'm3 la vista previa pasa por safeUrl() los atributos de URL y los campos url/image, y CHECK avisa del dato de ejemplo que no pasaría');
    $check(!in_array('m2-preview', $parityProblems, true) && !in_array('m2-check', $parityProblems, true), 'm4 un {{campo}} en on*, style, <script> o <style>: la vista previa no sustituye y pinta el recuadro, y CHECK da error');
    $parityCanaries = [
        'm1-safeurl' => str_replace("replace(/[\\t\\r\\n]/g, '')", "replace(/^\\s*javascript:/i, '')", $pcs),
        'm1-preview' => str_replace("asUrl || type === 'url' || type === 'image' ? safeUrl(value) : value", 'value', $pcs),
        'm2-preview' => str_replace("name.indexOf('on') === 0 || name === 'style'", "name.indexOf('on') === 0", $pcs),
        'm2-check' => str_replace("/^on/i.test(attribute) || attribute === 'style'", '/^on/i.test(attribute)', $checkJs),
    ];
    $caughtParity = [];
    foreach ($parityCanaries as $expected => $mutated) {
        $mutatedProblems = $expected === 'm2-check' ? $parity($pcs, $mutated) : $parity($mutated, $checkJs);
        if (($mutated !== $pcs && $mutated !== $checkJs) && in_array($expected, $mutatedProblems, true)) {
            $caughtParity[] = $expected;
        }
    }
    $check(count($caughtParity) === count($parityCanaries), 'm5 CANARIO: quitar el \\t\\r\\n de safeUrl, no pasar por safeUrl, aceptar style o no dar error por style hace caer m1-m4', 'cazados: ' . implode(', ', $caughtParity));

    //Los mismos casos, ejecutados: safeUrl() de PHP, de check.js y de pcs.js, y el comprobador sobre un molde con marcas.
    $node = function (string $checkSource, string $pcsSource, array $cases, array $files) use ($rules): ?array {
        $script = 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);'
            . 'const f=a.pcs.match(/\\tfunction safeUrl\\(value\\) \\{[\\s\\S]*?\\n\\t\\}\\n/),p=f?new Function(f[0]+";return safeUrl")():()=>null;'
            . 'process.stdout.write(JSON.stringify({check:a.cases.map(m.exports.safeUrl),pcs:a.cases.map(p),problems:m.exports.run(a.files,a.rules).problems}))})';
        $process = proc_open('node -e ' . escapeshellarg($script), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fwrite($pipes[0], (string) json_encode(['check' => $checkSource, 'pcs' => $pcsSource, 'cases' => $cases, 'files' => $files, 'rules' => $rules], JSON_UNESCAPED_UNICODE));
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
    $cases = ['mailto:a@b.co', 'tel:+573001234567', 'MAILTO:A@B.CO', "mail\tto:a@b.co", "\x01tel:1", 'mailtox:a@b.co', 'tele:1', 'javascript:zz(1)', "java\tscript:zz(1)", 'data:text/html,zz', 'https://example.org/a', '/a', '#a', 'pagina.html', 'a/b:c'];
    $expected = array_map(fn (string $url): string => \PiecesPHP\PublicSite\MarkRegistry::safeUrl($url), $cases);
    $moldFiles = ['site/index.html' => ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><pcs-list resource="zz"><template><p><pcs-link page="index">a</pcs-link><pcs-text key="k">b</pcs-text></p></template></pcs-list><template><pcs-image brand="logo"></pcs-image></template></body></html>']];
    $moldErrors = function (?array $result): array {
        $tags = [];
        foreach ($result['problems'] ?? [] as $problem) {
            if (($problem['level'] ?? '') === 'error' && str_contains((string) ($problem['message'] ?? ''), 'Dentro de una <template> no van marcas') && preg_match('/<(pcs-[a-z-]+)>/', (string) $problem['message'], $match) === 1) {
                $tags[] = $match[1];
            }
        }
        sort($tags);
        return $tags;
    };
    $ran = $node($checkJs, $pcs, $cases, $moldFiles);
    $allowsMailTel = $expected[0] === 'mailto:a@b.co' && $expected[1] === 'tel:+573001234567' && $expected[6] === '' && $expected[7] === '';
    $check($ran !== null && $allowsMailTel && ($ran['check'] ?? null) === $expected && ($ran['pcs'] ?? null) === $expected, 'm6 safeUrl() da lo mismo en PHP, check.js y pcs.js sobre los mismos casos (mailto: y tel: pasan; javascript:, no)', (string) json_encode(['php' => $expected, 'node' => $ran === null ? 'sin node o sin salida' : [$ran['check'] ?? null, $ran['pcs'] ?? null]], JSON_UNESCAPED_UNICODE));
    $check($moldErrors($ran) === ['pcs-image', 'pcs-link', 'pcs-text'], 'm7 CHECK da error por cualquier marca dentro de una <template>: la de una lista (también pcs-link y pcs-text) y cualquier otra', (string) json_encode($moldErrors($ran)));
    $mutatedPcs = str_replace('|mailto:|tel:', '', $pcs);
    $mutatedCheck = str_replace("if (inTemplate) {\n\t\t\t\t\treport('error'", "if (inTemplate) {\n\t\t\t\t\treport('aviso'", $checkJs);
    $ranMutated = $node($mutatedCheck, $mutatedPcs, $cases, $moldFiles);
    $check($mutatedPcs !== $pcs && $mutatedCheck !== $checkJs && $ranMutated !== null && ($ranMutated['pcs'] ?? null) !== $expected && $moldErrors($ranMutated) === [], 'm8 CANARIO: sin mailto/tel en pcs.js o con aviso en vez de error, m6 y m7 caen');

    //Los valores de anchor, current-class, imagen y structured-data: una página por caso, error en CHECK si PHP lo rechaza.
    $valueCases = [
        ['pcs-link', 'anchor', 'team'], ['pcs-link', 'anchor', 'sec-2_a:b.c'], ['pcs-link', 'anchor', '#team'], ['pcs-link', 'anchor', '2team'], ['pcs-link', 'anchor', 'a b'],
        ['pcs-link', 'current-class', 'w--current'], ['pcs-link', 'current-class', 'w--current is-on'], ['pcs-link', 'current-class', 'a "b'], ['pcs-link', 'current-class', '1a'], ['pcs-link', 'current-class', 'a  '],
        ['pcs-image', 'width', '120'], ['pcs-image', 'width', '0'], ['pcs-image', 'width', '12px'], ['pcs-image', 'height', '10001'], ['pcs-image', 'loading', 'lazy'], ['pcs-image', 'loading', 'later'],
        ['pcs-image', 'decoding', 'auto'], ['pcs-image', 'decoding', 'fast'], ['pcs-image', 'sizes', '(max-width: 600px) 100vw, calc(50vw - 2rem)'], ['pcs-image', 'sizes', '100vw" onload="x'], ['pcs-image', 'sizes', "100vw'"],
        ['pcs-meta', 'structured-data', 'off'], ['pcs-meta', 'structured-data', 'on'],
    ];
    $valueFiles = ['site/.pcs/pcs.js' => ['text' => '']];
    $phpAccepts = [];
    foreach ($valueCases as $index => [$mark, $attribute, $value]) {
        $required = ['pcs-link' => ' page="v0"', 'pcs-image' => ' brand="logo"', 'pcs-meta' => ''][$mark];
        $valueFiles["site/v{$index}.html"] = ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><' . $mark . $required . ' ' . $attribute . '="' . htmlspecialchars($value, ENT_QUOTES) . '"></' . $mark . '></body></html>'];
        $phpAccepts["site/v{$index}.html"] = \PiecesPHP\PublicSite\MarkRules::acceptsValue($mark, $attribute, $value);
    }
    $valueFiles['site/base.html'] = ['text' => "<!DOCTYPE html><html><head><title>t</title>\n<base href=\"/\"><script src=\".pcs/pcs.js\"></script></head><body><pcs-list resource=\"zz-nope\"><template><p>x</p></template></pcs-list></body></html>"];
    $valueRun = function (string $checkSource) use ($node, $pcs, $valueFiles): array {
        $errors = [];
        foreach ($node($checkSource, $pcs, [], $valueFiles)['problems'] ?? [] as $problem) {
            if (($problem['level'] ?? '') === 'error') {
                $errors[(string) $problem['file']][] = $problem;
            }
        }
        return $errors;
    };
    $valueErrors = $valueRun($checkJs);
    $checkAccepts = array_map(fn (string $file): bool => !isset($valueErrors[$file]), array_combine(array_keys($phpAccepts), array_keys($phpAccepts)));
    $expectedAccepts = [true, true, false, false, false, true, true, false, false, false, true, false, false, false, true, false, true, false, true, false, false, true, false];
    $check($checkAccepts === $phpAccepts && array_values($phpAccepts) === $expectedAccepts, 'm9 anchor, current-class, width, height, loading, decoding, sizes y structured-data: PHP y CHECK aceptan y rechazan los mismos valores', (string) json_encode(['php' => $phpAccepts, 'check' => $checkAccepts]));
    $fixes = array_map(fn (array $problems): string => (string) ($problems[0]['fix'] ?? ''), $valueErrors);
    $check(str_contains($fixes['site/v2.html'] ?? '', 'anchor="equipo"') && str_contains($fixes['site/v7.html'] ?? '', 'current-class="w--current"') && str_contains($fixes['site/v19.html'] ?? '', 'sizes="'), 'm10 el «Qué hacer» de un anchor, un current-class o un sizes que no valen dice cómo escribirlos', (string) json_encode($fixes, JSON_UNESCAPED_UNICODE));
    $baseErrors = array_values(array_filter($valueErrors['site/base.html'] ?? [], fn (array $p): bool => ($p['message'] ?? '') === 'Tu página trae su propio <base>.'));
    $check(count($baseErrors) === 1 && $baseErrors[0]['line'] === 2 && $baseErrors[0]['fix'] === 'Quita tu <base>; el sitio pone el suyo.', 'm11 CHECK da error por un <base> propio, con su línea y el mismo «Qué hacer» que la importación', (string) json_encode($valueErrors['site/base.html'] ?? [], JSON_UNESCAPED_UNICODE));
    $resourceFix = implode(' ', array_map(fn (array $p): string => (string) $p['fix'], array_filter($valueErrors['site/base.html'] ?? [], fn (array $p): bool => str_contains((string) $p['message'], 'zz-nope'))));
    $check(str_contains($resourceFix, 'pídeselo al equipo del proyecto') && str_contains($resourceFix, 'registra el recurso'), 'm12 un recurso sin datos de ejemplo: CHECK dice que lo pida al equipo del proyecto, que lo registra', $resourceFix);

    //srcdoc y el data de <object>: un {{campo}} ahí es error, como en on* y style; y lo que pcs-image no lleva al sitio, aviso.
    $embedFiles = [
        'site/.pcs/pcs.js' => ['text' => ''],
        'site/data/zz.js' => ['text' => "window.PCS_DATA['zz'] = { fields: { title: { type: 'text', example: 'T' }, url: { type: 'url', example: '/a' } }, items: [] }"],
        'site/srcdoc.html' => ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><pcs-list resource="zz"><template><iframe srcdoc="{{title}}"></iframe></template></pcs-list></body></html>'],
        'site/object.html' => ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><pcs-list resource="zz"><template><object data="{{url}}"></object></template></pcs-list></body></html>'],
        'site/fine.html' => ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><pcs-list resource="zz"><template><div data="{{title}}"><iframe src="https://www.youtube.com/embed/{{url}}"></iframe></div></template></pcs-list><pcs-image brand="logo" class="a" alt="b" width="1" height="1" loading="lazy" decoding="async" sizes="1px"></pcs-image></body></html>'],
        'site/image.html' => ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><pcs-image brand="logo" id="i" style="x" data-zz="1" title="t" class="c"></pcs-image></body></html>'],
    ];
    $embedRun = function (string $checkSource) use ($node, $pcs, $embedFiles): array {
        $found = [];
        foreach ($node($checkSource, $pcs, [], $embedFiles)['problems'] ?? [] as $problem) {
            $found[(string) $problem['file']][] = $problem['level'] . ': ' . $problem['message'] . ' | ' . $problem['fix'];
        }
        return $found;
    };
    $embedFound = $embedRun($checkJs);
    $unsafeError = fn (array $found, string $file, string $attribute): bool => array_filter($found[$file] ?? [], fn (string $p): bool => str_starts_with($p, 'error: ') && str_contains($p, 'atributo ' . $attribute . '.')) !== [];
    //El {{url}} de fine.html da el aviso de la lista sin ficha (H763), que no es de lo que mide m13.
    $fineFound = array_filter($embedFound['site/fine.html'] ?? [], fn (string $p): bool => !str_contains($p, 'no trae la ficha'));
    $check($unsafeError($embedFound, 'site/srcdoc.html', 'srcdoc') && $unsafeError($embedFound, 'site/object.html', 'data') && $fineFound === [], 'm13 CHECK da error por un {{campo}} en srcdoc o en el data de <object>; el data de otro elemento, el src de un iframe con su dominio y una pcs-image con lo suyo, nada', (string) json_encode($embedFound, JSON_UNESCAPED_UNICODE));
    $droppedAviso = array_values(array_filter($embedFound['site/image.html'] ?? [], fn (string $p): bool => str_contains($p, 'en el sitio real no llegan')));
    $check(count($droppedAviso) === 1 && str_starts_with($droppedAviso[0], 'aviso: <pcs-image> lleva id, style, data-zz, title: en el sitio real no llegan.') && str_contains($droppedAviso[0], 'elemento que envuelva la imagen') && count($embedFound['site/image.html'] ?? []) === 1, 'm14 CHECK avisa (no da error) de los atributos de <pcs-image> que no llegan al sitio, y dice qué hacer; class no', (string) json_encode($embedFound['site/image.html'] ?? [], JSON_UNESCAPED_UNICODE));
    $previewStripped = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $pcs);
    $renderImage = (string) substr($previewStripped, (int) strpos($previewStripped, 'function renderImage('), 700);
    $unsafeFunction = (string) substr($previewStripped, (int) strpos($previewStripped, 'function unsafePlaceholder('), 2000);
    $check(str_contains($renderImage, "Object.keys(rules().marks['pcs-image'].attributes") && !str_contains($renderImage, 'copyAttributes(') && str_contains($unsafeFunction, "name === 'srcdoc'") && str_contains($unsafeFunction, "name === 'data' && element.localName === 'object'") && ($rules['marks']['pcs-image']['passesGlobalAttributes'] ?? null) === false, 'm15 la vista previa copia a la <img> solo lo que declara rules.json, y no pinta la lista con un {{campo}} en srcdoc o en el data de <object>');

    //El resto de la clase de srcdoc: el href de MathML, <meta http-equiv=refresh> y los valores de las animaciones SVG.
    $f1Cases = [
        'math-href' => ['<math><mi href="{{url}}">x</mi></math>', true], 'math-xlink' => ['<math><mrow><mi xlink:href="{{url}}">x</mi></mrow></math>', true], 'math-self' => ['<math href="{{url}}"><mi>x</mi></math>', true],
        'meta-refresh' => ['<meta http-equiv="Refresh" content="0;url={{url}}">', true], 'svg-set' => ['<svg><a><set attributeName="href" to="{{url}}"></set></a></svg>', true], 'svg-animate-values' => ['<svg><animate attributeName="href" values="{{url}}"></animate></svg>', true],
        'svg-animate-from' => ['<svg><animate attributeName="x" from="{{title}}"></animate></svg>', true], 'svg-transform' => ['<svg><animateTransform attributeName="transform" to="{{title}}"></animateTransform></svg>', true], 'svg-motion' => ['<svg><animateMotion values="{{title}}"></animateMotion></svg>', true], 'svg-by' => ['<svg><animate attributeName="x" by="{{title}}"></animate></svg>', true],
        'meta-name' => ['<meta name="description" content="{{title}}">', false], 'a-href' => ['<a href="{{url}}">x</a>', false], 'svg-rect' => ['<svg><rect width="{{title}}"></rect></svg>', false],
    ];
    $f1Files = ['site/.pcs/pcs.js' => $embedFiles['site/.pcs/pcs.js'], 'site/data/zz.js' => $embedFiles['site/data/zz.js']];
    foreach ($f1Cases as $case => [$inner]) {
        $f1Files["site/{$case}.html"] = ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><pcs-list resource="zz"><template>' . $inner . '</template></pcs-list></body></html>'];
    }
    $f1Run = function (string $checkSource) use ($node, $pcs, $f1Files, $f1Cases): array {
        $refused = array_fill_keys(array_keys($f1Cases), false);
        foreach ($node($checkSource, $pcs, [], $f1Files)['problems'] ?? [] as $problem) {
            $case = basename((string) $problem['file'], '.html');
            if (($problem['level'] ?? '') === 'error' && ($problem['fix'] ?? '') !== '' && str_contains((string) $problem['message'], 'está dentro del atributo') && array_key_exists($case, $refused)) {
                $refused[$case] = true;
            }
        }
        return $refused;
    };
    $f1Got = $f1Run($checkJs);
    $check($f1Got === array_map(fn (array $case): bool => $case[1], $f1Cases), 'm16 CHECK da error por un {{campo}} en el href de MathML, el content de <meta http-equiv=refresh> o to/from/values/by de set/animate/animateTransform/animateMotion; el content de otro meta, el href de un <a> o el width de un <rect>, no', (string) json_encode($f1Got));
    $animationLists = fn (string $source): bool => str_contains($source, "var ANIMATION_ELEMENTS = ['" . implode("', '", \PiecesPHP\PublicSite\Compiler::ANIMATION_ELEMENTS) . "']") && str_contains($source, "var ANIMATION_VALUE_ATTRIBUTES = ['" . implode("', '", \PiecesPHP\PublicSite\Compiler::ANIMATION_VALUE_ATTRIBUTES) . "']");
    $unsafeElsewhere = (string) substr($previewStripped, (int) strpos($previewStripped, 'function unsafeElsewhere('), 700);
    $check(str_contains($unsafeFunction . $previewStripped, '|| unsafeElsewhere(element, name)') && str_contains($unsafeElsewhere, "=== 'refresh'") && str_contains($unsafeElsewhere, "element.closest('math')") && $animationLists($previewStripped) && $animationLists($checkJs), 'm17 la vista previa no pinta la lista en esos mismos casos (unsafeElsewhere), y pcs.js y check.js usan las listas de animaciones de Compiler');
    //El estado vacío (ADR 0087, precisión 6): exampleItems() de pcs.js, ejecutado con node, con ?pcs-vacio y con items: [].
    $emptyRows = function (string $pcsSource): ?array {
        $functions = '';
        foreach (['emptyRequested', 'exampleItems'] as $name) {
            $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsSource, $match) === 1 ? $match[0] : '';
        }
        $row = ['title' => 'a'];
        $full = ['fields' => ['title' => ['type' => 'text', 'example' => 'x']], 'items' => [$row]];
        $data = ['zz-a' => $full, 'zz-b' => $full, 'zz-c' => $full, 'zz-empty' => ['fields' => $full['fields'], 'items' => []], 'zz-nokey' => ['fields' => $full['fields']]];
        $cases = [['', 'zz-empty'], ['', 'zz-nokey'], ['?pcs-vacio=zz-a', 'zz-a'], ['?pcs-vacio=zz-a', 'zz-b'], ['?pcs-vacio', 'zz-a'], ['?x=1&pcs-vacio', 'zz-b'], ['?pcs-vacio=zz-a,zz-b', 'zz-a'], ['?pcs-vacio=zz-a,zz-b', 'zz-b'], ['?pcs-vacio=zz-a,zz-b', 'zz-c']];
        $script = 'const a=JSON.parse(process.argv[1]);process.stdout.write(JSON.stringify(a.cases.map(([search,resource])=>{'
            . 'const r=new Function("window",a.functions+";return exampleItems")({PCS_DATA:a.data,location:{search}})(resource,1);return r?r.items.length:null})))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions, 'data' => $data, 'cases' => $cases], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
        return is_array($decoded) ? $decoded : null;
    };
    $rows = $emptyRows($pcs);
    $rowsDetail = (string) json_encode($rows);
    $check($rows !== null && $rows[0] === 0, 'm18 un data/<recurso>.js con items: [] pinta cero filas, no una fabricada con los example', $rowsDetail);
    $check($rows !== null && $rows[1] === 1, 'm19 sin la clave items, la vista previa fabrica la fila con los example, como antes', $rowsDetail);
    $check($rows !== null && $rows[2] === 0 && $rows[3] === 1, 'm20 ?pcs-vacio=<recurso> pinta cero filas en ese recurso y no en otro', $rowsDetail);
    $check($rows !== null && $rows[4] === 0 && $rows[5] === 0, 'm21 ?pcs-vacio sin valor pinta cero filas en todas las listas', $rowsDetail);
    $check($rows !== null && array_slice($rows, 6) === [0, 0, 1], 'm22 ?pcs-vacio=a,b vacía los dos recursos y deja el resto', $rowsDetail);
    $mutatedRows = $emptyRows(str_replace('(Array.isArray(data.items) && data.items.length === 0) || ', '', $pcs));
    $check($mutatedRows !== null && $mutatedRows[0] === 1 && $mutatedRows[2] === 0, 'm23 CANARIO: volver a fabricar la fila con items: [] hace caer m18', (string) json_encode($mutatedRows));
    //Una marca dentro de CUALQUIER <template> (la de una lista, otra suelta y una anidada): la vista previa la cambia por su
    //recuadro con el mensaje de CHECK. markInTemplate() y marksInTemplates() de pcs.js, ejecutados con node sobre un DOM falso.
    $templateBoxes = function (string $pcsSource): ?array {
        //Sin reglas, ninguna marca va como atributo (UnitTest-PublicSiteAttributeMarks.php las mira en un navegador).
        $functions = 'function attributeMarks() { return [] }function translateMarks() { return [] }';
        foreach (['markInTemplate', 'marksInTemplates'] as $name) {
            $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsSource, $match) === 1 ? $match[0] : '';
        }
        $script = 'const a=JSON.parse(process.argv[1]),boxes=[],gone=new Set();'
            . 'const content=list=>({querySelectorAll:()=>list,contains:e=>!gone.has(e)});const el=(localName,inner)=>({localName,content:inner?content(inner):null});'
            . 'const doc={querySelectorAll:()=>[el("template",[el("p"),el("pcs-link")]),el("template",[el("div"),el("template",[el("pcs-image")])])]};'
            . 'const run=new Function("problemBox",a.functions+";return marksInTemplates")((e,t)=>{gone.add(e);boxes.push(t)});'
            . 'try{run(doc)}catch(e){}process.stdout.write(JSON.stringify(boxes))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
        return is_array($decoded) ? $decoded : null;
    };
    $templateMessage = fn (string $tag): string => "Dentro de una <template> no van marcas: <{$tag}> no se resolvería en el sitio real.";
    $boxes = $templateBoxes($pcs);
    $checkTemplateMessages = [];
    foreach ($ran['problems'] ?? [] as $problem) {
        if (str_contains((string) ($problem['message'] ?? ''), 'no van marcas')) {
            $checkTemplateMessages[] = (string) $problem['message'];
        }
    }
    sort($checkTemplateMessages);
    $finishFunction = (string) substr($previewStripped, (int) strpos($previewStripped, 'function finish('), 200);
    $boxesWant = array_map(fn (string $tag): string => $templateMessage($tag), ['pcs-link', 'pcs-image']);
    $check($boxes === $boxesWant && str_contains($finishFunction, 'marksInTemplates(document)') && $checkTemplateMessages === array_map($templateMessage, ['pcs-image', 'pcs-link', 'pcs-text']), 'm24 DISCRIMINANTE: la vista previa marca una marca dentro de cualquier <template> del documento (también una anidada), al terminar de leer la página, con el mismo mensaje que CHECK', (string) json_encode([$boxes, $checkTemplateMessages], JSON_UNESCAPED_UNICODE));
    //Con pcs.js en async/defer o cargado tarde, las partes se pintan DESPUÉS de marksInTemplates(document): renderPart()
    //ejecutado con node sobre un DOM falso, y luego otra pasada sobre la misma <template>, que no debe duplicar el recuadro.
    $partTemplateBoxes = function (string $pcsSource): ?array {
        $functions = 'function attributeMarks() { return [] }function translateMarks() { return [] }function rebasePart() {}';
        foreach (['markInTemplate', 'marksInTemplates', 'renderPart'] as $name) {
            $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsSource, $match) === 1 ? $match[0] : '';
        }
        $script = 'const a=JSON.parse(process.argv[1]),boxes=[],gone=new Set(),out={};'
            . 'const content=list=>({querySelectorAll:()=>list,contains:e=>!gone.has(e)});const el=(localName,inner)=>({localName,content:inner?content(inner):null});'
            . 'const inPart=el("template",[el("p"),el("pcs-text")]);'
            . 'const fragment={childNodes:[],querySelectorAll:s=>s==="template"?[inPart]:[]};'
            . 'const document={createElement:()=>({set innerHTML(v){},content:fragment})};'
            . 'const part={getAttribute:()=>"zz-parte",replaceWith:()=>{}};'
            . 'try{const f=new Function("window","document","problemBox","renderSync","checkPartFreshness","copyAttributes",a.functions+";return [renderPart,marksInTemplates]")'
            . '({PCS_PARTS:{"zz-parte":"<template><p></p><pcs-text></pcs-text></template>"}},document,(e,t)=>{gone.add(e);boxes.push(t)},()=>[],()=>{},()=>{});'
            . 'f[0](part,0);out.part=boxes.slice();f[1]({querySelectorAll:()=>[inPart]});}catch(e){}out.all=boxes;process.stdout.write(JSON.stringify(out))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
        return is_array($decoded) ? $decoded : null;
    };
    $partBoxes = $partTemplateBoxes($pcs);
    $partBoxesWant = [$templateMessage('pcs-text')];
    $check($partBoxes !== null && ($partBoxes['part'] ?? null) === $partBoxesWant && ($partBoxes['all'] ?? null) === $partBoxesWant, 'm25 DISCRIMINANTE: una marca dentro de una <template> de una parte recibe su recuadro al pintar la parte (camino de respaldo: pcs.js async, defer o tarde), y otra pasada sobre la misma <template> no lo duplica', (string) json_encode($partBoxes, JSON_UNESCAPED_UNICODE));
    //Los datos del molde, en su sitio: las mismas reglas en el compilador, check.js y pcs.js (funciones y listas copiadas,
    //comparadas aquí), ejecutadas con la misma tabla; y lo que cada uno rechaza sobre un molde.
    $jsFunction = fn (string $source, string $name): string => preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $source), $match) === 1 ? $match[0] : '';
    $jsList = fn (string $source, string $name): ?array => preg_match('/var ' . $name . " = (\\[[^\\]]*\\])/", $source, $match) === 1 ? json_decode(str_replace("'", '"', $match[1]), true) : null;
    $sharedFunctions = ['urlStartIsFixed', 'originIsFixed', 'loadingFieldProblem'];
    $sameFunctions = array_filter($sharedFunctions, fn (string $name): bool => $jsFunction($pcs, $name) !== '' && $jsFunction($pcs, $name) === $jsFunction($checkJs, $name));
    $compilerLists = ['LOADING_ELEMENTS' => \PiecesPHP\PublicSite\Compiler::LOADING_ELEMENTS, 'EMBED_ELEMENTS' => \PiecesPHP\PublicSite\Compiler::EMBED_ELEMENTS, 'EMBED_FIELD_ATTRIBUTES' => \PiecesPHP\PublicSite\Compiler::EMBED_FIELD_ATTRIBUTES, 'RAW_CONTEXT_ELEMENTS' => \PiecesPHP\PublicSite\Compiler::RAW_CONTEXT_ELEMENTS];
    $sameLists = array_filter(array_keys($compilerLists), fn (string $name): bool => $jsList($pcs, $name) === $compilerLists[$name] && $jsList($checkJs, $name) === $compilerLists[$name]);
    //El nombre de un campo, el de rules.json; y los blancos dentro de {{ }}, los de \s de PCRE (sin NBSP), como el pintor.
    $fieldName = trim((string) $rules['fieldPattern'], '^$');
    $blanks = '[\t\n\v\f\r ]*';
    $fieldTexts = ['check.js urlStartIsFixed' => str_contains($jsFunction($checkJs, 'urlStartIsFixed'), '/\{\{' . $blanks . '@?' . $fieldName . $blanks . '\}\}/'), 'pcs.js urlStartIsFixed' => str_contains($jsFunction($pcs, 'urlStartIsFixed'), '/\{\{' . $blanks . '@?' . $fieldName . $blanks . '\}\}/'), 'pcs.js PLACEHOLDER' => str_contains($pcs, 'var PLACEHOLDER = /\{\{' . $blanks . '(' . $fieldName . ')' . $blanks . '\}\}/g'), 'check.js blancos' => str_contains($checkJs, "match[1].replace(/^[\\t\\n\\v\\f\\r ]+|[\\t\\n\\v\\f\\r ]+$/g, '')")];
    $check(count($sameFunctions) === count($sharedFunctions) && count($sameLists) === count($compilerLists) && !in_array(false, $fieldTexts, true), 'm26 urlStartIsFixed(), originIsFixed() y loadingFieldProblem() son las mismas en pcs.js y check.js; sus listas, las de Compiler; el nombre del campo, el de rules.json, y sus blancos, los del servidor', (string) json_encode([array_values($sameFunctions), array_values($sameLists), $fieldTexts]));
    $urlStartTable = [
        'javascript:{{x}}' => false, '{{a}}://{{b}}' => false, 'data:{{x}}' => false, 'x:{{x}}' => false, 'java{{x}}:zz(1)' => false, 'foto{{x}}:x' => false, '{{x}}:foo' => false, " \tjava\nscript:{{x}}" => false, "{{\vx}}:a" => false,
        '{{url}}' => true, '{{ url }}' => true, ' {{url}} ' => true, '{{@url}}' => true, 'https://x.org/{{s}}' => true, '/noticias/{{s}}' => true, './{{s}}' => true, '#{{i}}' => true, '?q={{q}}' => true,
        'assets/{{t}}.jpg' => true, 'mailto:{{e}}' => true, 'TEL:{{e}}' => true, 'foto-{{t}}.jpg' => true, 'sin-campo:x' => true, '{{a}}{{b}}' => true, '{{x}}?ref=1' => true, '{{t}}.html' => true, '{{url}}?w=300' => true, '{{url}}#c' => true,
        "a{{\u{a0}x}}:b" => true, "{{\u{a0}x}}?a" => true,
    ];
    $originTable = ['https://www.youtube.com/embed/{{id}}' => true, '/videos/{{x}}' => true, './{{x}}' => true, '../{{x}}' => true, 'https://e.example?{{x}}' => true, '{{x}}' => false, '/{{x}}' => false, '//e.example/{{x}}' => false, '/\\e.example/{{x}}' => false, 'https://e.example{{x}}' => false, 'https://{{x}}.example/' => false];
    $loadingTable = [['script', 'src', '{{x}}', 'carga'], ['link', 'rel', '{{x}}', 'carga'], ['meta', 'content', '{{x}}', 'carga'], ['object', 'data-x', '{{x}}', 'carga'], ['iframe', 'src', '{{x}}', 'origen'], ['iframe', 'src', '/videos/{{x}}', ''], ['iframe', 'name', '{{x}}', 'atributo'], ['embed', 'type', '{{x}}', 'atributo'], ['iframe', 'aria-label', '{{x}}', ''], ['iframe', 'width', '{{x}}', ''], ['a', 'href', '{{x}}', ''], ['script', 'src', '/a.js', '']];
    $sharedRun = function (string $checkSource, string $pcsSource) use ($jsFunction, $jsList, $urlStartTable, $originTable, $loadingTable): ?array {
        $pcsCode = '';
        foreach (['LOADING_ELEMENTS', 'EMBED_ELEMENTS', 'EMBED_FIELD_ATTRIBUTES', 'RAW_CONTEXT_ELEMENTS'] as $list) {
            $pcsCode .= 'var ' . $list . ' = ' . json_encode($jsList($pcsSource, $list)) . ";\n";
        }
        foreach (['urlStartIsFixed', 'originIsFixed', 'loadingFieldProblem'] as $name) {
            $pcsCode .= $jsFunction($pcsSource, $name);
        }
        $script = 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};const run=f=>({url:a.url.map(f[0]),origin:a.origin.map(f[1]),loading:a.loading.map(c=>f[2](c[0],c[1],c[2]))});let c=null,p=null;'
            . 'try{new Function("module",a.check)(m);c=run([m.exports.urlStartIsFixed,m.exports.originIsFixed,m.exports.loadingFieldProblem])}catch(e){}'
            . 'try{p=run(new Function(a.pcs+";return [urlStartIsFixed,originIsFixed,loadingFieldProblem]")())}catch(e){}'
            . 'process.stdout.write(JSON.stringify({check:c,pcs:p}))})';
        $process = proc_open('node -e ' . escapeshellarg($script), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fwrite($pipes[0], (string) json_encode(['check' => $checkSource, 'pcs' => $pcsCode, 'url' => array_map('strval', array_keys($urlStartTable)), 'origin' => array_map('strval', array_keys($originTable)), 'loading' => $loadingTable], JSON_UNESCAPED_UNICODE));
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
    $compilerMethod = fn (string $method, array $arguments): mixed => (new \ReflectionMethod(\PiecesPHP\PublicSite\Compiler::class, $method))->invoke(null, ...$arguments);
    $sharedWant = ['url' => array_values($urlStartTable), 'origin' => array_values($originTable), 'loading' => array_column($loadingTable, 3)];
    $sharedPhp = [
        'url' => array_map(fn (string $value): bool => (bool) $compilerMethod('urlStartIsFixed', [$value]), array_map('strval', array_keys($urlStartTable))),
        'origin' => array_map(fn (string $value): bool => (bool) $compilerMethod('originIsFixed', [$value]), array_map('strval', array_keys($originTable))),
        'loading' => array_map(fn (array $case): string => $compilerMethod('loadingFieldProblem', [$case[0], $case[1], $case[2]]) === null ? '' : $case[3], $loadingTable),
    ];
    $sharedGot = $sharedRun($checkJs, $pcs);
    $check($sharedPhp === $sharedWant && ($sharedGot['check'] ?? null) === $sharedWant && ($sharedGot['pcs'] ?? null) === $sharedWant, 'm27 DISCRIMINANTE: las mismas tablas en el compilador, check.js y pcs.js: el esquema de una dirección no lo elige un dato; el origen de un iframe, escrito; y lo que carga o incrusta, sin datos salvo donde se admite', (string) json_encode(['php' => $sharedPhp, 'js' => $sharedGot]));
    //CHECK sobre un molde: lo que rechaza con su arreglo, una vez por sitio, y nada fuera del molde de una lista.
    $moldCases = [
        'zz-attr' => ['<input {{title}}>', 'nombre del atributo'], 'zz-tag' => ['<b{{title}}>x</b{{title}}>', 'nombre de una etiqueta'], 'zz-nested' => ['<div><template><i{{title}}>x</i{{title}}></template></div>', 'nombre de una etiqueta'],
        'zz-url' => ['<a href="javascript:{{title}}">x</a>', 'decidir el esquema'], 'zz-script' => ['<script src="{{title}}"></script>', 'no va ningún dato'], 'zz-iframe' => ['<iframe src="/{{title}}"></iframe>', 'de dónde se carga'],
        'zz-comment' => ['<p>x</p><!-- {{title}} -->', 'en un comentario del molde'], 'zz-bogus' => ['<p>x</p><!{{title}}>', 'en un comentario del molde'], 'zz-noscript' => ['<noscript><p>{{title}}</p></noscript>', 'en el molde de una lista'],
        'zz-noscript-solo' => ['<noscript>x</noscript><p>{{title}}</p>', 'en el molde de una lista'], 'zz-annotation' => ['<math><annotation-xml encoding="{{title}}"><mi>x</mi></annotation-xml></math>', 'dentro del atributo encoding'],
        'zz-svgtitle' => ['<svg><title><!-- {{title}} --></title></svg>', 'en un comentario del molde'],
        'zz-annotation-html' => ['<math><annotation-xml encoding="text/html"><title><p title="</title><img src=\'#\' onerror={{title}}>"></p></title></annotation-xml></math>', 'dentro del atributo onerror'],
        'zz-ok' => ['<a href="#{{title}}" class="{{title}}">{{title}}</a><a href="/n/{{title}}">n</a><a href="{{title}}.html">h</a><iframe src="https://www.youtube.com/embed/{{title}}" title="{{title}}"></iframe><!-- nota -->', ''],
    ];
    $moldNeedles = ['en el molde de una lista', 'dentro del atributo encoding', 'dentro del atributo onerror', 'está dentro de <math>', 'nombre del atributo', 'nombre de una etiqueta', 'decidir el esquema', 'no va ningún dato', 'de dónde se carga', 'en un comentario del molde', 'dentro de <noscript>', 'no existe', 'dentro de <svg>', 'nombre de campo válido'];
    $moldFiles = ['site/.pcs/rules.json' => ['text' => (string) json_encode($rules)], 'site/data/zz.js' => ['text' => 'window.PCS_DATA = window.PCS_DATA || {}; window.PCS_DATA["zz"] = {fields: {title: {type: "text", example: "x"}}, items: []}']];
    foreach ($moldCases as $file => $case) {
        $moldFiles["site/{$file}.html"] = ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><pcs-list resource="zz"><template>' . $case[0] . '</template></pcs-list><template><a href="javascript:{{title}}" {{title}}>fuera</a><!-- {{title}} --></template></body></html>'];
    }
    $moldCases['zz-svg'] = ['', 'dentro de <svg>'];
    $moldFiles['site/zz-svg.html'] = ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><svg><pcs-list resource="zz"><template><text>{{title}}</text></template></pcs-list></svg></body></html>'];
    $moldCases['zz-list-noscript'] = ['', 'dentro de <noscript>'];
    $moldFiles['site/zz-list-noscript.html'] = ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><noscript><pcs-list resource="zz"><template><p>{{title}}</p></template></pcs-list></noscript></body></html>'];
    $moldCases['zz-part-math'] = ['', 'está dentro de <math>'];
    $moldFiles['site/zz-part-math.html'] = ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><math><mi><pcs-part name="zz-menu"></pcs-part></mi></math></body></html>'];
    $moldFiles['site/parts/zz-menu.html'] = ['text' => '<p>m</p>'];
    $moldCases['zz-foreign'] = ['', 'dentro de <svg>'];
    $moldFiles['site/zz-foreign.html'] = ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body><svg><foreignObject><div><pcs-list resource="zz"><template><p>{{title}}</p></template></pcs-list></div></foreignObject></svg></body></html>'];
    $moldCases['zz-nbsp'] = ['', 'nombre de campo válido'];
    $moldFiles['site/zz-nbsp.html'] = ['text' => "<!DOCTYPE html><html><head><title>t</title><script src=\".pcs/pcs.js\"></script></head><body><pcs-list resource=\"zz\"><template><p>{{\u{a0}title}}</p></template></pcs-list></body></html>"];
    $moldRun = function (string $checkSource) use ($node, $pcs, $moldFiles, $moldCases, $moldNeedles): array {
        $got = array_fill_keys(array_keys($moldCases), '');
        foreach ($node($checkSource, $pcs, [], $moldFiles)['problems'] ?? [] as $problem) {
            $case = basename((string) $problem['file'], '.html');
            foreach ($moldNeedles as $needle) {
                if (($problem['level'] ?? '') === 'error' && array_key_exists($case, $got) && str_contains((string) $problem['message'], $needle) && ($problem['fix'] ?? '') !== '') {
                    $got[$case] .= $needle;
                }
            }
        }
        return $got;
    };
    $moldGot = $moldRun($checkJs);
    $check($moldGot === array_map(fn (array $case): string => $case[1], $moldCases), 'm28 DISCRIMINANTE: CHECK da un error, con su arreglo y una vez, por un dato en un nombre, en una dirección cuyo esquema decide, en <script>, en el src de un iframe sin su origen, en un comentario (también <!…>), dentro de <noscript>, con un blanco que el servidor no admite, o por una lista dentro de <svg> (también en su <foreignObject>); nada fuera del molde, y un enlace con {{campo}} no se da por roto', (string) json_encode($moldGot, JSON_UNESCAPED_UNICODE));
    //La vista previa: unsafePlaceholder() de pcs.js con node sobre un DOM falso; lo que devuelve decide su recuadro.
    $previewUnsafe = function (string $pcsSource): ?array {
        $source = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $pcsSource);
        $code = '';
        foreach (['URL_ATTRIBUTES', 'ANIMATION_ELEMENTS', 'ANIMATION_VALUE_ATTRIBUTES', 'LOADING_ELEMENTS', 'EMBED_ELEMENTS', 'EMBED_FIELD_ATTRIBUTES', 'RAW_CONTEXT_ELEMENTS'] as $list) {
            $code .= preg_match('/\tvar ' . $list . ' = \[[^\]]*\]\n/', $source, $match) === 1 ? $match[0] : '';
        }
        foreach (['urlStartIsFixed', 'originIsFixed', 'loadingFieldProblem', 'unsafeElsewhere', 'contextField', 'commentField', 'unsafePlaceholder', 'unsafeMessage'] as $name) {
            $code .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
        }
        $script = 'const a=JSON.parse(process.argv[1]);let out=null;'
            . 'const el=(localName,attrs,inner,kids,text)=>({nodeType:1,localName,textContent:text||"",attributes:Object.entries(attrs||{}).map(([name,value])=>({name,value})),getAttribute:()=>null,closest:()=>null,querySelectorAll:()=>kids||[],childNodes:kids||[],content:inner?{querySelectorAll:()=>inner,childNodes:inner}:undefined});'
            . 'const comment=data=>({nodeType:8,data});const frag=(list,nodes)=>({querySelectorAll:()=>list,childNodes:nodes||list});'
            . 'try{const f=new Function(a.code+";return [unsafePlaceholder,unsafeMessage]")();'
            . 'const cases={attr:frag([el("input",{"{{title}}":""})]),tag:frag([el("b{{title}}")]),nested:frag([el("div"),el("template",{},[el("i",{"{{title}}":""})])]),url:frag([el("a",{href:"javascript:{{title}}"})]),'
            . 'script:frag([el("script",{src:"{{title}}"})]),iframe:frag([el("iframe",{src:"/{{title}}"})]),iframeName:frag([el("iframe",{src:"/v/x",name:"{{title}}"})]),noscript:frag([el("noscript",{},null,[],"<p>{{title}}</p>")]),noscriptSolo:frag([el("noscript",{},null,[],"x")]),annotation:frag([el("annotation-xml",{encoding:"{{title}}"})]),'
            . 'comment:frag([el("p")],[el("p"),comment(" {{title}} ")]),ok:frag([el("a",{href:"{{title}}.html",class:"{{title}}"}),el("iframe",{src:"https://www.youtube.com/embed/{{title}}",title:"{{title}}"})],[comment(" nota ")])};'
            . 'out={};for(const k in cases){const u=f[0](cases[k]);out[k]=[u,u?f[1]("zz",u):""]}}catch(e){out={error:String(e)}}process.stdout.write(JSON.stringify(out))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['code' => $code]))), true);
        return is_array($decoded) ? $decoded : null;
    };
    $previewGot = $previewUnsafe($pcs);
    $previewKinds = is_array($previewGot) && !isset($previewGot['error']) ? array_map(fn (array $row): string => (string) $row[0], $previewGot) : null;
    $previewTexts = is_array($previewGot) && !isset($previewGot['error']) ? implode(' ', array_map(fn (array $row): string => (string) $row[1], $previewGot)) : '';
    $previewWant = ['attr' => 'nombre', 'tag' => 'nombre', 'nested' => 'nombre', 'url' => 'dirección:href', 'script' => 'carga:script:src', 'iframe' => 'origen:iframe:src', 'iframeName' => 'atributo:iframe:name', 'noscript' => 'noscript', 'noscriptSolo' => 'noscript', 'annotation' => 'encoding', 'comment' => 'comentario', 'ok' => ''];
    $check($previewKinds === $previewWant && str_contains($previewTexts, 'atributo="{{campo}}"') && str_contains($previewTexts, 'escribe el dominio') && str_contains($previewTexts, 'lo escribe el diseñador') && str_contains($previewTexts, 'sácalo del comentario') && str_contains($pcs, 'problemBox(element, unsafeMessage(resource, unsafe))') && str_contains($pcs, "|| element.closest('svg, math')"), 'm29 DISCRIMINANTE: la vista previa no pinta la lista y pone su recuadro por lo mismo que el compilador (nombre, esquema, lo que carga, el origen del iframe, el contexto, un comentario, una lista en <svg>); el molde bueno, sí', (string) json_encode($previewGot, JSON_UNESCAPED_UNICODE));
    //Una lista dentro de <svg>: su <template> no tiene content y la vista previa no puede caerse al recorrerla.
    $foreignTemplate = function (string $pcsSource): string {
        $source = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $pcsSource);
        $code = '';
        foreach (['markInTemplate', 'marksInTemplates'] as $name) {
            $code .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
        }
        $script = 'const a=JSON.parse(process.argv[1]);let out="sin-funciones";try{const f=new Function("problemBox",a.code+";return marksInTemplates")(()=>{});'
            . 'f({querySelectorAll:()=>[{localName:"template"}]});out="ok"}catch(e){out="cae: "+e.message}process.stdout.write(out)';
        return (string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['code' => $code])));
    };
    $foreignGot = $foreignTemplate($pcs);
    $foreignMutated = $foreignTemplate(str_replace("\t\tif (!content) {\n\t\t\treturn\n\t\t}\n", '', $pcs));
    $check($foreignGot === 'ok' && str_starts_with($foreignMutated, 'cae'), 'm31 DISCRIMINANTE: una <template> sin content (la de una lista dentro de <svg>) no tumba la vista previa; sin la guarda, cae', (string) json_encode([$foreignGot, $foreignMutated]));
    //Una parte dentro de <svg> o <math>: la vista previa no la pinta y pone su recuadro, como el servidor.
    $partInForeign = function (string $pcsSource): ?array {
        $source = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $pcsSource);
        $code = preg_match('/\tfunction renderPart\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
        $script = 'const a=JSON.parse(process.argv[1]);const boxes=[];let out=null;try{const f=new Function("window","document","problemBox","renderSync","checkPartFreshness","copyAttributes",a.code+";return renderPart")'
            . '({PCS_PARTS:{"zz":"<p>x</p>"}},{createElement:()=>{throw new Error("pintó")}},(e,t)=>boxes.push(t),()=>[],()=>{},()=>{});'
            . 'f({getAttribute:()=>"zz",closest:s=>s==="svg, math"?{}:null},0);out=boxes}catch(e){out=["cae: "+e.message]}process.stdout.write(JSON.stringify(out))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['code' => $code]))), true);
        return is_array($decoded) ? $decoded : null;
    };
    $partBoxes = $partInForeign($pcs);
    $partMutated = $partInForeign(str_replace("if (element.closest && element.closest('svg, math')) {", 'if (false) {', $pcs));
    $check(is_array($partBoxes) && count($partBoxes) === 1 && str_contains((string) $partBoxes[0], 'dentro de <svg> o de <math>') && ($partMutated[0] ?? '') === 'cae: pintó', 'm32 DISCRIMINANTE: una parte dentro de <svg> o de <math> no se pinta en la vista previa y pone su recuadro; sin la guarda, se pinta', (string) json_encode([$partBoxes, $partMutated], JSON_UNESCAPED_UNICODE));
    //Un <noscript> que lleva «</noscript» dentro: CHECK da el error con su línea; la vista previa, que ya lo ve cortado, avisa.
    $noscriptPage = fn (string $head, string $body): array => ['text' => '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script>' . $head . '</head><body>' . $body . '</body></html>'];
    $noscriptFiles = ['site/.pcs/rules.json' => ['text' => (string) json_encode($rules)],
        'site/zz-ns-gtm.html' => $noscriptPage('', '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-X" height="0" width="0" style="display:none"></iframe></noscript>'),
        'site/zz-ns-style.html' => $noscriptPage('', '<noscript><style>.zz{display:none}</style></noscript>'), 'site/zz-ns-texto.html' => $noscriptPage('', '<noscript><p>Usa &lt;/noscript&gt; si quieres</p></noscript>'),
        'site/zz-ns-link.html' => $noscriptPage('<noscript><link rel="stylesheet" href="https://x.org/a.css"></noscript>', ''),
        'site/zz-ns-atributo.html' => $noscriptPage('', '<noscript><p title="</noscript><img src=x title="></p></noscript>'), 'site/zz-ns-comentario.html' => $noscriptPage('', '<noscript><!--</noscript><img src=x title="--></noscript>')];
    $noscriptRun = function (string $checkSource) use ($node, $pcs, $noscriptFiles): array {
        $got = [];
        foreach ($node($checkSource, $pcs, [], $noscriptFiles)['problems'] ?? [] as $problem) {
            if (($problem['level'] ?? '') === 'error' && str_contains((string) $problem['message'], 'lleva «</noscript» dentro')) {
                $got[] = basename((string) $problem['file'], '.html');
            }
        }
        sort($got);
        return $got;
    };
    $noscriptChecked = $noscriptRun($checkJs);
    $noscriptMutated = $noscriptRun(str_replace("if (node.tag === 'noscript' && node.closesNoscript) {", 'if (false) {', $checkJs));
    $brokenNoscripts = function (string $pcsSource): ?array {
        $source = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $pcsSource);
        $code = preg_match('/\tfunction brokenNoscripts\([^)]*\) \{.*?\n\t\}\n/s', $source, $match) === 1 ? $match[0] : '';
        $script = 'const a=JSON.parse(process.argv[1]);const out=[];let avisos=0;try{const f=new Function("notice",a.code+";return brokenNoscripts")(()=>avisos++);'
            . 'for(const t of a.texts){const antes=avisos;f({querySelectorAll:()=>[{textContent:t}]});out.push(avisos>antes)}}catch(e){out.push("cae")}process.stdout.write(JSON.stringify(out))';
        $texts = ['<iframe src="https://x" height="0"></iframe>', '.zz{display:none}', '<p>Usa &lt;/noscript&gt; si quieres</p>', '<link rel="stylesheet" href="a.css">', '<p title="', '<!--'];
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['code' => $code, 'texts' => $texts]))), true);
        return is_array($decoded) ? $decoded : null;
    };
    $previewNoscripts = $brokenNoscripts($pcs);
    $check($noscriptChecked === ['zz-ns-atributo', 'zz-ns-comentario'] && $noscriptMutated === [] && $previewNoscripts === [false, false, false, false, true, true], 'm33 DISCRIMINANTE: un <noscript> con «</noscript» dentro: CHECK da error (en un atributo o un comentario) y la vista previa avisa al verlo cortado; GTM, <style>, texto escapado y <link>, nada; sin la comprobación de CHECK, cae', (string) json_encode([$noscriptChecked, $noscriptMutated, $previewNoscripts]));
    $moldCanaries = [
        'm27' => fn (): bool => ($sharedRun(str_replace("return !delimiter || delimiter[0] !== ':'", 'return true', $checkJs), $pcs)['check'] ?? null) !== $sharedWant,
        'm28' => fn (): bool => $moldRun(str_replace("if (comment.text.indexOf('{{') !== -1) {", 'if (false) {', $checkJs)) !== array_map(fn (array $case): string => $case[1], $moldCases),
        'm29' => fn (): bool => array_map(fn (array $row): string => (string) $row[0], $previewUnsafe(str_replace("return commentField(content) ? 'comentario' : ''", "return ''", $pcs)) ?? []) !== $previewKinds,
    ];
    $moldCaught = array_keys(array_filter(array_map(fn (callable $canary): bool => $canary(), $moldCanaries)));
    $check($moldCaught === array_keys($moldCanaries), 'm30 CANARIO: dejar que un «:» fijo tras un campo pase en check.js, no mirar los comentarios en CHECK o en la vista previa hace caer m27, m28 y m29', 'cazados: ' . implode(', ', $moldCaught));
    echoTerminal(' ');

    echoTerminal('[5/6] El sitio de ejemplo');
    $partsJs = $read('example/site/parts/parts.js');
    $packaged = [];
    $partsBlock = preg_match('/^window\.PCS_PARTS = \{\n(.*?)^\}$/ms', $partsJs, $block) === 1 ? $block[1] : '';
    foreach (preg_split('/\R/', $partsBlock) ?: [] as $line) {
        if (preg_match('/^\t"([a-z0-9-]+)": (".*"),?$/', $line, $match) === 1) {
            $packaged[$match[1]] = json_decode($match[2]);
        }
    }
    $onDisk = [];
    foreach (glob("{$kit}/example/site/parts/*.html") ?: [] as $file) {
        $onDisk[basename($file, '.html')] = (string) file_get_contents($file);
    }
    ksort($packaged);
    ksort($onDisk);
    $check($onDisk !== [] && $packaged === $onDisk, 'e1 el paquete de partes del ejemplo coincide con parts/*.html (si falla: CHECK.html sobre el ejemplo)');
    $pages = array_merge(array_map(fn (string $file): string => basename($file, '.html'), glob("{$kit}/example/site/*.html") ?: []), array_map(fn (string $file): string => substr($file, strlen("{$kit}/example/site/pages/"), -5), glob("{$kit}/example/site/pages/*/*.html") ?: []));
    sort($pages);
    $expectedPages = 'window.PCS_PAGES = [' . implode(', ', array_map(fn (string $page): string => (string) json_encode($page, JSON_UNESCAPED_SLASHES), $pages)) . ']';
    $check($pages !== [] && str_contains($partsJs, $expectedPages), 'e2 la lista de páginas del paquete es la de pages/', $expectedPages);
    $used = '';
    foreach (array_merge(glob("{$kit}/example/site/*.html") ?: [], glob("{$kit}/example/site/parts/*.html") ?: []) as $file) {
        $used .= (string) file_get_contents($file);
    }
    $absent = array_values(array_filter($marks, fn (string $mark): bool => !str_contains($used, "<{$mark}") && !str_contains($used, " data-{$mark}=\"")));
    $check($absent === [], 'e3 el ejemplo usa todas las marcas de las reglas, como etiqueta o como atributo', implode(', ', $absent));
    $withoutReader = [];
    foreach (glob("{$kit}/example/site/*.html") ?: [] as $file) {
        if (!str_contains((string) file_get_contents($file), '<script src=".pcs/pcs.js"></script>')) {
            $withoutReader[] = basename($file);
        }
    }
    $check($withoutReader === [], 'e4 cada página del ejemplo carga .pcs/pcs.js', implode(', ', $withoutReader));

    //El comprobador ejecutado con node sobre unos archivos: problemas, lo que cambiaría y, si se pide, un parts.js.
    $runCheck = function (string $checkSource, array $files, ?array $parts = null) use ($rules): ?array {
        $script = 'let s="";process.stdin.setEncoding("utf8").on("data",d=>s+=d).on("end",()=>{const a=JSON.parse(s),m={exports:{}};new Function("module",a.check)(m);'
            . 'for(const f of Object.values(a.files))if(typeof f.bytes==="string")f.bytes=new Uint8Array(Buffer.from(f.bytes,"base64"));const r=m.exports.run(a.files,a.rules);'
            . 'process.stdout.write(JSON.stringify({problems:r.problems,changed:r.changed,parts:a.parts?m.exports.buildPartsJs(a.parts.parts,a.parts.pages,a.parts.formatVersion,a.parts.resources):null}))})';
        $input = (string) json_encode(['check' => $checkSource, 'files' => $files, 'rules' => $rules, 'parts' => $parts], JSON_UNESCAPED_UNICODE);
        //Por la entrada y no como argumento: Linux corta cada argumento en 131.072 bytes. Los errores, a /dev/null: una tubería sin leer bloquea.
        $process = proc_open('node -e ' . escapeshellarg($script), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y la prueba cae con null.
        fwrite($pipes[0], $input);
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
    //Como CHECK.html: todo site/, y un binario va con sus bytes (en base64 hasta node) y el texto vacío.
    $exampleFiles = [];
    foreach (\PiecesPHP\PublicSite\PublicSite::filesIn("{$kit}/example/site") as $relative) {
        $content = (string) file_get_contents("{$kit}/example/site/{$relative}");
        $isText = preg_match(\PiecesPHP\PublicSite\SiteImporter::TEXT_FILES_PATTERN, $relative) === 1;
        $exampleFiles["site/{$relative}"] = $isText ? ['text' => $content] : ['bytes' => base64_encode($content), 'text' => ''];
    }
    $errorsOf = fn (?array $result): array => array_values(array_map(fn (array $p): string => "{$p['file']}: {$p['message']}", array_filter($result['problems'] ?? [['level' => 'error', 'file' => '-', 'message' => 'sin node o sin salida']], fn (array $p): bool => ($p['level'] ?? '') === 'error')));
    $exampleRun = $runCheck($checkJs, $exampleFiles);
    $check($exampleRun !== null && $errorsOf($exampleRun) === [] && !in_array('site/parts/parts.js', $exampleRun['changed'] ?? ['site/parts/parts.js'], true), 'e5 CHECK sobre el ejemplo: sin errores (site/.pcs/ es del lector y lo vigila `protected`) y su parts.js al día', (string) json_encode([$errorsOf($exampleRun), $exampleRun['changed'] ?? null], JSON_UNESCAPED_UNICODE));
    //El ejemplo es el origen de un sitio nuevo (ADR 0086 §3): con su pcs.json, CHECK no da ni un aviso.
    $exampleWithManifest = $exampleFiles + ['pcs.json' => ['text' => (string) file_get_contents("{$kit}/example/pcs.json")]];
    $exampleFull = $runCheck($checkJs, $exampleWithManifest);
    $check($exampleFull !== null && ($exampleFull['problems'] ?? null) === [], 'e5b CHECK sobre el ejemplo con su pcs.json: ningún error ni aviso', (string) json_encode($exampleFull['problems'] ?? null, JSON_UNESCAPED_UNICODE));
    $mutatedReader = str_replace('return (SITE + target).indexOf(READER) === 0 ? null : target', 'return target', $checkJs);
    $check($mutatedReader !== $checkJs && str_contains(implode("\n", $errorsOf($runCheck($mutatedReader, $exampleFiles))), '«.pcs/pcs.js» no existe'), 'e6 CANARIO: si CHECK comprobara site/.pcs/ como archivos del diseñador, el ejemplo daría error por .pcs/pcs.js');
    $registered = array_map('strval', array_keys(\PiecesPHP\PublicSite\ResourceRegistry::all()));
    $sampleParts = ['b-zz' => "<p>b</p>\n", 'a-zz' => '<i>"a"</i>'];
    $partsRun = $runCheck($checkJs, $exampleFiles, ['parts' => $sampleParts, 'pages' => ['index', 'about-zz'], 'formatVersion' => \PiecesPHP\PublicSite\MarkRules::formatVersion(), 'resources' => $registered]);
    $phpParts = \PiecesPHP\PublicSite\DesignerKit::partsScript($sampleParts, ['index', 'about-zz']);
    $sortedRegistered = $registered;
    sort($sortedRegistered, SORT_STRING);
    if (!\Publications\PublicationsRoutes::ENABLE) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m e7: esta instalación tiene Publicaciones apagado (PublicationsRoutes::ENABLE); el registro no tiene el recurso publications.");
    } else {
        $check($registered !== [] && ($partsRun['parts'] ?? null) === $phpParts && str_contains($phpParts, "\nwindow.PCS_RESOURCES = " . \PiecesPHP\PublicSite\DesignerKit::literal($sortedRegistered) . "\n"), 'e7 parts.js trae PCS_RESOURCES (los recursos con data/) y sale igual byte a byte de PHP y de CHECK');
    }
    $placement = [
        'site/bien.html' => '<!DOCTYPE html><html><head><title>t</title><script type="application/ld+json">{}</script><script src=".pcs/pcs.js"></script></head><body><script>var a = 1</script></body></html>',
        'site/antes.html' => '<!DOCTYPE html><html><head><title>t</title><script>var a = 1</script><script src=".pcs/pcs.js"></script></head><body></body></html>',
        'site/tarde.html' => '<!DOCTYPE html><html><head><title>t</title><script defer src=".pcs/pcs.js"></script></head><body></body></html>',
        'site/modulo.html' => '<!DOCTYPE html><html><head><title>t</title><script type="module" src=".pcs/pcs.js"></script></head><body></body></html>',
    ];
    $placementOf = function (?array $result): array {
        $found = [];
        foreach ($result['problems'] ?? [] as $problem) {
            if (str_contains((string) $problem['message'], 'antes de la vista previa') || str_contains((string) $problem['message'], 'async, defer o type="module"')) {
                $found[] = basename((string) $problem['file'], '.html');
            }
        }
        sort($found);
        return $found;
    };
    $placementFiles = array_map(fn (string $html): array => ['text' => $html], $placement);
    $check($placementOf($runCheck($checkJs, $placementFiles)) === ['antes', 'modulo', 'tarde'], 'c1 CHECK avisa, con su «Qué hacer», si pcs.js va con async, defer o module, o tras otro <script>: así las partes no llegan antes que el JS del diseñador', (string) json_encode($placementOf($runCheck($checkJs, $placementFiles))));
    $mutatedPlacement = str_replace("!hasScript && !scriptBefore && /^(", "false && /^(", $checkJs);
    $check($mutatedPlacement !== $checkJs && $placementOf($runCheck($mutatedPlacement, $placementFiles)) === ['modulo', 'tarde'], 'c2 CANARIO: sin el aviso del <script> anterior, c1 cae');
    //Más de lo que cabe en un argumento de Linux (131.072 bytes) y de lo que cabe en una tubería (65.536).
    $largeFiles = ['site/antes.html' => ['text' => str_replace('</body>', '<!--' . str_repeat('ñ', 131072) . '--></body>', $placement['site/antes.html'])]];
    $largeRun = $runCheck($checkJs, $largeFiles);
    $check($placementOf($largeRun) === ['antes'], 'c3 CHECK recibe por la entrada un sitio de más de 131.072 bytes y da su resultado: como argumento de node, no llegaría a arrancar', $largeRun === null ? 'sin resultado de node' : (string) json_encode($placementOf($largeRun)));
    echoTerminal(' ');

    echoTerminal('[6/6] Salvaguardas del agente del diseñador');
    $integrity = (string) substr($checkJs, (int) strpos($checkJs, 'function checkIntegrity('));
    $check(str_contains($checkJs, 'manifest.protected = protectedFiles') && str_contains($integrity, 'Se cambió una pieza que no se toca') && preg_match('/protected\s*\[[^\]]+\]\s*=/', $checkJs) !== 1, 's1 CHECK comprueba `protected` y lo copia tal cual, sin reescribirlo');
    $map = json_decode($read('package-map.json'), true);
    $mapped = is_array($map) && is_array($map['files'] ?? null) ? $map['files'] : [];
    $check(($mapped['.claude/settings.json'] ?? null) === 'agent-settings/settings.json', 's2 package-map.json lleva los ajustes a .claude/settings.json');
    $settings = json_decode($read('agent-settings/settings.json'), true);
    $deny = is_array($settings) ? ($settings['permissions']['deny'] ?? []) : [];
    $needed = ['Edit(/site/.pcs/**)', 'Edit(/pcs.json)', 'Edit(/AGENTS.md)', 'Edit(/CLAUDE.md)', 'Edit(/PROJECT.md)', 'Edit(/.agents/**)', 'Edit(/.claude/**)', 'Edit(/.cursor/**)', 'Bash(rm -rf *)', 'Bash(rm -r *)', 'Bash(git reset --hard *)', 'Bash(git clean *)', 'Bash(git push --force *)'];
    $absentRules = array_values(array_diff($needed, is_array($deny) ? $deny : []));
    $check(is_array($settings) && $absentRules === [] && !array_key_exists('hooks', $settings), 's3 settings.json es JSON, niega lo que no se toca y lo destructivo, y no lleva hooks', implode(', ', $absentRules));
    echoTerminal(' ');

    //─── Lo que finge, las URL ajenas y los bloques copiados (ADR 0087, puntos 4, 8 y 10) ────────────────────────
    echoTerminal('[7/7] CHECK avisa de lo que finge, de las URL absolutas ajenas y de los bloques copiados');
    $head = '<!DOCTYPE html><html><head><title>t</title><script src=".pcs/pcs.js"></script></head><body>';
    $lint = [
        'site/.pcs/pcs.js' => ['text' => ''],
        'site/assets/img/logo.png' => ['text' => 'png'],
        'site/finge.html' => ['text' => $head . "\n<a href=\"#\">uno</a>\n<a>dos</a>\n<a href=\"javascript:void(0)\">tres</a>\n<a href=\"https://www.google.com/maps\">bien</a>\n"
            . "<img src=\"assets/img/logo.png\">\n<img src=\"assets/img/logo.png\" alt=\"\">\n<form><input name=\"q\"></form>\n<form action=\"/buscar\"><input name=\"q\"></form>\n"
            . "<pcs-form action=\"contact\"><form><input name=\"n\"></form></pcs-form>\n<div role=\"button\">x</div>\n<span class=\"w-button\">y</span>\n<button type=\"button\">bien</button>\n"
            . "<div class=\"search-box\">buscar</div>\n<div class=\"search-box\"><input name=\"q\"></div>\n</body></html>"],
        'site/urls.html' => ['text' => $head . "\n<script src=\"https://cdn.ajeno-zz.com/x.js\"></script>\n<link rel=\"stylesheet\" href=\"https://fonts.googleapis.com/css2?family=X\">\n"
            . "<img src=\"https://cdn.ajeno-zz.com/img/logo.png\" alt=\"\">\n<div style=\"background:url(//cdn.ajeno-zz.com/fondo.jpg)\"></div>\n<script>\nfetch('https://api.ajeno-zz.com/datos')\n</script>\n"
            . "<img srcset=\"assets/img/logo.png 1x, https://cdn.ajeno-zz.com/b.png 2x\" alt=\"\">\n</body></html>"],
        'site/assets/site.css' => ['text' => "body{}\n@font-face{src:url(\"https://cdn.ajeno-zz.com/f.woff2\")}\n.a{background:url(https://fonts.gstatic.com/x.woff2)}\n"],
        'site/assets/app.js' => ['text' => "//Comentario: esto no es una dirección\nconst api = 'https://api.ajeno-zz.com/v1'\ndocument.createElementNS('http://www.w3.org/2000/svg', 'svg')\nfetch('http://localhost:3000/a')\n"],
        'site/mas.html' => ['text' => $head . "\n<a href=\"https://www.instagram.com/zz\">red</a>\n<a href=\"https://cdn.ajeno-zz.com/img/logo.png\">logo</a>\n<link rel=\"canonical\" href=\"https://proyecto-zz.co/\">\n"
            . "<link rel=\"stylesheet\" href=\"https://cdn.ajeno-zz.com/s.css\">\n<script type=\"application/ld+json\">{\"@context\":\"https://schema.org\",\"logo\":\"https://proyecto-zz.co/logo.png\"}</script>\n"
            . "<style>.x{background:url(https://cdn.ajeno-zz.com/st.png)}</style>\n<video poster=\"https://cdn.ajeno-zz.com/p.jpg\" data-src=\"https://cdn.ajeno-zz.com/v.mp4\"></video>\n"
            . "<div data-bg=\"https://cdn.ajeno-zz.com/bg.jpg\"></div>\n<script src=\"https://u:p@CDN.Ajeno-zz.com:8080/a.js\"></script>\n<div role=\"button\" tabindex=\"0\">menú</div>\n<a id=\"destino\"></a>\n"
            . "<div class=\"btn\">x</div>\n<div class=\"field-wrap\">campo</div>\n<div class=\"research-section\">r</div>\n<form action=\"#\"><input name=\"q\"></form>\n</body></html>"],
    ];
    //Con ñ, un emoji y un espacio duro: los blancos son solo ASCII y la longitud, en caracteres, en PHP y en CHECK.
    $bigBlock = "<section class=\"zz-bloque\"><h2>Un bloque largo copiado, año 🙂</h2><p>" . str_repeat("Texto que se repite en las páginas\u{00A0}sin ser una parte. ", 8) . '</p></section>';
    $twoBlock = '<aside class="zz-solo-dos"><p>' . str_repeat('Este solo está en dos páginas y no es una parte todavía. ', 8) . '</p></aside>';
    foreach (['b1', 'b2', 'b3'] as $index => $page) {
        $lint["site/{$page}.html"] = ['text' => $head . "\n<main>\n" . $bigBlock . "\n" . ($index < 2 ? $twoBlock : '') . "\n</main>\n</body></html>"];
    }
    $lintRun = $runCheck($checkJs, $lint);
    $lintProblems = $lintRun['problems'] ?? [];
    $has = function (string $level, string $file, int $line, string $text) use ($lintProblems): bool {
        foreach ($lintProblems as $p) {
            if (($p['level'] ?? '') === $level && ($p['file'] ?? '') === $file && (int) ($p['line'] ?? 0) === $line && str_contains((string) ($p['message'] ?? ''), $text)) {
                return true;
            }
        }
        return false;
    };
    //Solo los avisos de este bloque: el mismo marcado puede tener otros (un <form> dentro de <pcs-form> ya es error).
    $lintMessage = '/no lleva a ninguna parte|sin alt|no envía|finge ser un botón|parece un campo|servicio que el proyecto no conoce|ruta local disfrazada|parece una parte/';
    $at = function (string $file, int $line) use ($lintProblems, $lintMessage): array {
        return array_values(array_filter(array_map(fn (array $p): string => (string) $p['message'], array_filter($lintProblems, fn (array $p): bool => ($p['file'] ?? '') === $file && (int) ($p['line'] ?? 0) === $line)), fn (string $m): bool => preg_match($lintMessage, $m) === 1));
    };
    $f = 'site/finge.html';
    $check($has('aviso', $f, 2, 'href="#"') && $has('aviso', $f, 3, 'sin href') && $has('aviso', $f, 4, 'javascript:void(0)') && $at($f, 5) === [], 'l1 un enlace con href="#", sin href o con javascript: avisa; uno con destino, no', (string) json_encode($lintProblems, JSON_UNESCAPED_UNICODE));
    $check($has('aviso', $f, 6, 'sin alt') && $at($f, 7) === [], 'l2 una imagen sin alt avisa; con alt="" no');
    $check($has('aviso', $f, 8, 'no envía') && $at($f, 9) === [] && $at($f, 10) === [], 'l3 un <form> sin action avisa; con action, o dentro de <pcs-form>, no');
    $check($has('aviso', $f, 11, 'finge ser un botón') && $has('aviso', $f, 12, 'finge ser un botón') && $at($f, 13) === [], 'l4 un div con role="button" o un span con clase de botón avisan; un <button>, no');
    $check($has('aviso', $f, 14, 'parece un campo') && $at($f, 15) === [], 'l5 un div con aspecto de campo sin <input> avisa; con <input> dentro, no');
    $u = 'site/urls.html';
    $check($has('aviso', $u, 2, 'cdn.ajeno-zz.com') && $at($u, 3) === [], 'l6 una URL absoluta a un servicio que no está en la lista avisa; fonts.googleapis.com (en knownHosts de rules.json), no');
    $check($has('error', $u, 4, 'ruta local disfrazada'), 'l7 ERROR: una URL absoluta cuyo archivo está en el paquete (logo.png) es una ruta local disfrazada');
    $check($has('aviso', $u, 5, 'cdn.ajeno-zz.com') && $has('aviso', $u, 7, 'api.ajeno-zz.com') && $has('aviso', $u, 9, 'cdn.ajeno-zz.com'), 'l8 también en style con url(), en el texto de un <script> en línea (con su línea) y en un srcset');
    $check($has('aviso', 'site/assets/site.css', 2, 'cdn.ajeno-zz.com') && $at('site/assets/site.css', 3) === [] && $has('aviso', 'site/assets/app.js', 2, 'api.ajeno-zz.com') && $at('site/assets/app.js', 1) === [], 'l9 y en los .css y .js de site/assets/ (un «//comentario» no es una dirección)');
    $blocks = array_values(array_filter($lintProblems, fn (array $p): bool => str_contains((string) ($p['message'] ?? ''), 'parece una parte')));
    //Una segunda «var URL_ATTRIBUTES» pisaba la de los {{campos}} y dejaba sin vigilar formaction, xlink:href y data-srcset.
    $check(preg_match_all('/\bvar URL_ATTRIBUTES\b/', $checkJs) === 1 && preg_match('/var URL_ATTRIBUTES = \[[^\]]*\'formaction\'[^\]]*\'xlink:href\'[^\]]*\'data-srcset\'/', $checkJs) === 1, 'l0 URL_ATTRIBUTES (la de los {{campos}}) se declara una vez y sigue con formaction, xlink:href y data-srcset');
    $m = 'site/mas.html';
    $check($at($m, 2) === [] && $has('error', $m, 3, 'ruta local disfrazada') && $at($m, 4) === [] && $has('aviso', $m, 5, 'cdn.ajeno-zz.com'), 'l13 en la navegación (<a>, <link rel=canonical>) solo cuenta la ruta disfrazada; un <link rel=stylesheet> ajeno avisa', (string) json_encode($lintProblems, JSON_UNESCAPED_UNICODE));
    $check($at($m, 6) === [] && $has('aviso', $m, 7, 'cdn.ajeno-zz.com') && $has('aviso', 'site/assets/app.js', 4, 'localhost') && $at('site/assets/app.js', 3) === [], 'l14 un JSON-LD no se mira (sus URL son del sitio); un <style> en línea sí; localhost también; el espacio de nombres de w3.org, no');
    $check($has('aviso', $m, 8, 'cdn.ajeno-zz.com') && $has('aviso', $m, 9, 'cdn.ajeno-zz.com') && $has('aviso', $m, 10, 'cdn.ajeno-zz.com'), 'l15 poster, data-src y data-bg; y el host sin credenciales, sin puerto y en minúsculas', (string) json_encode($at($m, 10), JSON_UNESCAPED_UNICODE));
    $check($at($m, 11) === [] && $at($m, 12) === [] && $has('aviso', $m, 13, 'finge ser un botón') && $has('aviso', $m, 14, 'parece un campo') && $at($m, 15) === [] && $has('aviso', $m, 16, 'no envía'), 'l16 role="button" con tabindex y un <a id> no avisan; class="btn" y field-wrap sí; research-section no; un form con action="#" sí');
    $check(count($blocks) === 1 && ($blocks[0]['file'] ?? '') === 'site/b1.html' && (int) ($blocks[0]['line'] ?? 0) === 3 && str_contains((string) $blocks[0]['message'], '3 páginas'), 'l10 un bloque largo idéntico en 3 páginas avisa una vez (el más externo: <section>, no su <p>); en 2 páginas, no', (string) json_encode($blocks, JSON_UNESCAPED_UNICODE));

    //Paridad: SiteLint.php (la importación) da las mismas URL y los mismos bloques que check.js.
    $lintInputs = [];
    $lintPages = [];
    foreach ($lint as $path => $file) {
        if (preg_match('#^site/([^/]+|parts/[^/]+)\.html$#', $path) === 1) {
            $lintInputs[] = ['file' => $path, 'text' => $file['text'], 'kind' => 'html'];
            if (preg_match('#^site/[^/]+\.html$#', $path) === 1) {
                $lintPages[$path] = $file['text'];
            }
        } elseif (preg_match('#^site/assets/.+\.(css|js)$#', $path) === 1) {
            $lintInputs[] = ['file' => $path, 'text' => $file['text'], 'kind' => str_ends_with($path, '.js') ? 'js' : 'css'];
        }
    }
    $lintPaths = [];
    $lintAll = array_keys($lint);
    sort($lintAll, SORT_STRING);
    foreach ($lintAll as $path) {
        if (!str_starts_with($path, 'site/.pcs/')) {
            $lintPaths[] = substr($path, strlen('site/'));
        }
    }
    //check.js, por su ruta: entero no cabe en un argumento de la orden (128 KB).
    $paritySource = 'const a=JSON.parse(process.argv[1]),m={exports:{}};new Function("module",require("fs").readFileSync(a.check,"utf8"))(m);'
        . 'process.stdout.write(JSON.stringify({urls:m.exports.externalUrls(a.inputs,m.exports.knownHostList(a.rules),a.names),blocks:m.exports.repeatedBlocks(a.pages)}))';
    $parityJs = json_decode((string) shell_exec('node -e ' . escapeshellarg($paritySource) . ' ' . escapeshellarg((string) json_encode(['check' => "{$kit}/pcs/check.js", 'inputs' => $lintInputs, 'rules' => $rules, 'names' => $lintPaths, 'pages' => $lintPages], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
    $parityPhp = ['urls' => \PiecesPHP\PublicSite\SiteLint::externalUrls($lintInputs, \PiecesPHP\PublicSite\MarkRules::knownHosts(), $lintPaths), 'blocks' => \PiecesPHP\PublicSite\SiteLint::repeatedBlocks($lintPages)];
    $check(is_array($parityJs) && count($parityPhp['urls']) >= 12 && count($parityPhp['blocks']) === 1 && $parityJs === $parityPhp, 'l11 PARIDAD: SiteLint.php y check.js dan las mismas URL (archivo, línea, host, ruta disfrazada y si es exacta) y los mismos bloques, también con texto no ASCII', (string) json_encode(['js' => $parityJs, 'php' => $parityPhp], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $check(\PiecesPHP\PublicSite\MarkRules::knownHosts() === (function () use ($rules): array {
        $hosts = [];
        foreach ($rules['knownHosts'] ?? [] as $group) {
            foreach ($group as $host) {
                $hosts[] = strtolower((string) $host);
            }
        }
        return $hosts;
    })() && in_array('fonts.googleapis.com', \PiecesPHP\PublicSite\MarkRules::knownHosts(), true), 'l12 la lista de servicios sale de rules.json (knownHosts), la misma en PHP y en CHECK');
    echoTerminal(' ');

    echoTerminal('[8/8] La ficha de un recurso: <meta name="pcs-record">, data-pcs-record y ?pcs-item');
    //T1-T10 del contrato de JTL, tal cual: check.js tiene que dar estos textos, y ninguno más, sobre estas páginas.
    $recordHead = fn (string $metas): string => '<!DOCTYPE html><html><head><title>t</title>' . $metas . '<script src=".pcs/pcs.js"></script></head><body>';
    $recordMeta = fn (string $resource): string => '<meta name="pcs-record" content="' . $resource . '">';
    $recordData = 'window.PCS_DATA = window.PCS_DATA || {}; window.PCS_DATA["zz-r"] = {"fields": {"title": {"type": "text", "example": "x"}, "url": {"type": "url", "example": "a.html"}, "content": {"type": "html", "example": "<p>x</p>"}}, "items": [{"title": "a"}]}';
    $recordFiles = array_map(fn (string $text): array => ['text' => $text], [
        'site/data/zz-r.js' => $recordData,
        'site/f.html' => $recordHead($recordMeta('zz-r') . $recordMeta('zz-r')) . "\n" . '<article data-pcs-record="zz-r"><template><h1>{{title}}</h1><div>{{content}}</div><p>a {{content}}</p><a title="{{content}}" href="#x">x</a></template></article></body></html>',
        'site/g.html' => $recordHead($recordMeta('zz-r')) . "\n" . '<div>sin elemento</div></body></html>',
        'site/h.html' => $recordHead($recordMeta('zz-nada')) . "\n" . '<article data-pcs-record="zz-nada"><template>x</template></article></body></html>',
        'site/index.html' => $recordHead($recordMeta('zz-r')) . "\n" . '<div data-pcs-record="zz-r"><template>{{title}}</template></div><pcs-link page="f">f</pcs-link><a href="f.html?x=1">f</a><ul data-pcs-list="zz-r"><template><li><a href="{{url}}">{{title}}</a><div>{{content}}</div></li></template></ul></body></html>',
        'site/k.html' => $recordHead('') . "\n" . '<div data-pcs-record="zz-r"><template>{{title}}</template></div></body></html>',
        'site/parts/p.html' => '<div data-pcs-record="zz-r"><template>{{title}}</template></div>',
    ]);
    $recordTexts = [
        'T1' => ['Esta página declara dos veces de qué recurso es la ficha.', 'Deja una sola <meta name="pcs-record">.'],
        'T2' => ['Dos páginas son la ficha de «zz-r»: «f» y «g».', 'Deja la meta pcs-record en una sola.'],
        'T3' => ['No hay datos de ejemplo para «zz-nada».', 'Los recursos que hay son: zz-r.'],
        'T4' => ['La portada y la página de contacto no pueden ser la ficha de un recurso.', 'Pon la meta pcs-record en una página propia.'],
        'T5' => ['Esta página es la ficha de «zz-r», pero no tiene ningún elemento con data-pcs-record.', 'Marca dónde van los datos: <article data-pcs-record="zz-r"><template>…</template></article>.'],
        'T6' => ['data-pcs-record="zz-r" solo puede ir en la página que es la ficha de «zz-r».', 'Añade <meta name="pcs-record" content="zz-r"> en su <head>, o quita el atributo.'],
        'T7' => ['data-pcs-record no puede ir en una parte: una parte se pinta en todas las páginas.', 'Llévalo a la página de la ficha.'],
        'T8' => ['Un enlace a la ficha de un recurso no lleva a ningún registro.', 'Enlaza la ficha desde una lista, con {{url}}.'],
        'T9' => ['El campo «{{content}}» lleva HTML: solo puede ser el único contenido de un elemento.', 'Ponlo solo dentro de un elemento: <div>{{content}}</div>.'],
        'T10' => ['El campo «{{content}}» lleva HTML y no se pinta en una lista.', 'Úsalo en la ficha, no en el molde de la lista.'],
    ];
    //Dónde y cuántas veces: T8 por la <pcs-link> y por el <a href>; T9 por el texto con más cosas y por el atributo.
    $recordWant = [];
    foreach ([['T1', 'site/f.html'], ['T2', 'site/g.html'], ['T3', 'site/h.html'], ['T4', 'site/index.html'], ['T5', 'site/g.html'], ['T6', 'site/k.html'], ['T7', 'site/parts/p.html'], ['T8', 'site/index.html'], ['T8', 'site/index.html'], ['T9', 'site/f.html'], ['T9', 'site/f.html'], ['T10', 'site/index.html']] as [$text, $file]) {
        $recordWant[] = "error {$file}: {$recordTexts[$text][0]} | {$recordTexts[$text][1]}";
    }
    sort($recordWant);
    $recordGot = function (string $checkSource) use ($runCheck, $recordFiles): array {
        $got = [];
        foreach ($runCheck($checkSource, $recordFiles)['problems'] ?? [] as $problem) {
            if (!in_array($problem['file'], ['site/parts/parts.js', 'pcs.json'], true)) {
                $got[] = "{$problem['level']} {$problem['file']}: {$problem['message']} | {$problem['fix']}";
            }
        }
        sort($got);
        return $got;
    };
    $recordProblems = $recordGot($checkJs);
    $check($recordProblems === $recordWant, 'f1 DISCRIMINANTE: check.js da T1-T10 con los textos del contrato, donde tocan y solo esos (la ficha sin cerrar en su <div> única, el campo html en una lista, el enlace a la ficha)', (string) json_encode(array_values(array_diff($recordProblems, $recordWant)) + ['falta' => array_values(array_diff($recordWant, $recordProblems))], JSON_UNESCAPED_UNICODE));
    $recordCanaries = [
        'T5' => str_replace('&& recordElements === 0) {', '&& false) {', $checkJs),
        'T9' => str_replace("return !attribute && node.tag === '#text'", "return true || node.tag === '#text'", $checkJs),
        'T8' => str_replace("if (node.tag === 'pcs-link' && recordPages.indexOf(node.attrs.page || '') !== -1) {", 'if (false) {', $checkJs),
    ];
    $recordCaught = [];
    foreach ($recordCanaries as $name => $mutated) {
        if ($mutated !== $checkJs && $recordGot($mutated) !== $recordWant) {
            $recordCaught[] = $name;
        }
    }
    $check($recordCaught === array_keys($recordCanaries), 'f2 CANARIO: sin la comprobación de T5, de T9 o de T8 en check.js, f1 cae', 'cazados: ' . implode(', ', $recordCaught));
    //PCS_RECORDS: los mismos bytes en check.js y en DesignerKit::partsScript(), vacío y con dos fichas desordenadas.
    $recordsSample = ['zz-b' => 'b-page', 'zz-a' => 'a-page'];
    $recordsScript = 'const a=JSON.parse(process.argv[1]),m={exports:{}};new Function("module",require("fs").readFileSync(a.check,"utf8"))(m);'
        . 'process.stdout.write(JSON.stringify([m.exports.buildPartsJs(a.parts,a.pages,a.fv,a.resources),m.exports.buildPartsJs(a.parts,a.pages,a.fv,a.resources,a.records)]))';
    $recordsJs = json_decode((string) shell_exec('node -e ' . escapeshellarg($recordsScript) . ' ' . escapeshellarg((string) json_encode(['check' => "{$kit}/pcs/check.js", 'parts' => $sampleParts, 'pages' => ['index', 'about-zz'], 'fv' => \PiecesPHP\PublicSite\MarkRules::formatVersion(), 'resources' => $registered, 'records' => $recordsSample], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
    $recordsLine = "\nwindow.PCS_RECORDS = {\n\t\"zz-a\": \"a-page\",\n\t\"zz-b\": \"b-page\"\n}\nwindow.PCS_PARTS_INFO";
    $phpRecordsEmpty = \PiecesPHP\PublicSite\DesignerKit::partsScript($sampleParts, ['index', 'about-zz']);
    $phpRecords = \PiecesPHP\PublicSite\DesignerKit::partsScript($sampleParts, ['index', 'about-zz'], $recordsSample);
    if (!\Publications\PublicationsRoutes::ENABLE) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m f3: esta instalación tiene Publicaciones apagado (PublicationsRoutes::ENABLE); el registro no tiene el recurso publications.");
    } else {
        $check(is_array($recordsJs) && $recordsJs[0] === $phpRecordsEmpty && $recordsJs[1] === $phpRecords && str_contains($phpRecordsEmpty, "]\nwindow.PCS_RECORDS = {}\nwindow.PCS_PARTS_INFO") && str_contains($phpRecords, "]{$recordsLine}"), 'f3 parts.js trae window.PCS_RECORDS justo tras PCS_RESOURCES ({} sin fichas; si no, las claves ordenadas) y sale igual byte a byte de check.js y de DesignerKit::partsScript()', (string) json_encode(['js' => $recordsJs, 'php' => [$phpRecordsEmpty, $phpRecords]], JSON_UNESCAPED_UNICODE));
    }
    $check(str_contains($partsJs, "\nwindow.PCS_RECORDS = {\n\t\"publications\": \"news-item\"\n}\n") && str_contains($read('example/site/news-item.html'), '<meta name="pcs-record" content="publications">') && str_contains($read('example/site/news-item.html'), '<article class="record" data-pcs-record="publications">') && str_contains($read('example/site/news.html'), '<a href="{{url}}">'), 'f4 el ejemplo trae una ficha (news-item.html) que su lista de noticias enlaza con {{url}}, y su parts.js la anuncia en PCS_RECORDS (e5b: sin un aviso)');
    //La vista previa, con node: ?pcs-item elige el registro, y el {{url}} de una fila lleva a la ficha con su índice en los
    //ejemplos, también tras «Cargar más» (que repite) y con búsqueda.
    $previewRecords = function (string $pcsSource): ?array {
        $functions = "var PREVIEW_LIST_ROWS = 20\n";
        foreach (['recordIndex', 'recordPageOf', 'withRecordUrls', 'emptyRequested', 'exampleItems', 'valueOf', 'searchField', 'normalized', 'needsText', 'searchWords', 'searchTest', 'activeFilters', 'listRows'] as $name) {
            $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsSource, $match) === 1 ? $match[0] : '';
        }
        $data = ['zz-r' => ['fields' => ['title' => ['type' => 'text', 'example' => 'x'], 'url' => ['type' => 'url', 'example' => 'a.html']], 'items' => [['title' => 'Uno'], ['title' => 'Dos'], ['title' => 'Tres']]]];
        $script = 'const a=JSON.parse(process.argv[1]);const make=records=>new Function("window",a.functions+";return {recordIndex,listRows}")({PCS_DATA:a.data,PCS_RECORDS:records,location:{search:""}});'
            . 'const w=make({"zz-r":"zz-ficha"}),n=make({});const urls=p=>p.items.map(i=>i.url===undefined?null:i.url);'
            . 'process.stdout.write(JSON.stringify({index:["?pcs-item=2","","?pcs-item=7","?pcs-item=x","?a=1&pcs-item=1"].map(s=>w.recordIndex(s,3)),'
            . 'first:urls(w.listRows("zz-r",0,3,"")),more:urls(w.listRows("zz-r",3,2,"")),search:urls(w.listRows("zz-r",0,1,"dos")),none:urls(n.listRows("zz-r",0,1,""))}))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions, 'data' => $data], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
        return is_array($decoded) ? $decoded : null;
    };
    $recordUrl = fn (int $index): string => "zz-ficha.html?pcs-item={$index}";
    $previewWant = ['index' => [2, 0, 0, 0, 1], 'first' => [$recordUrl(0), $recordUrl(1), $recordUrl(2)], 'more' => [$recordUrl(0), $recordUrl(1)], 'search' => [$recordUrl(1)], 'none' => [null]];
    $previewGot = $previewRecords($pcs);
    $check($previewGot === $previewWant, 'f5 DISCRIMINANTE: la vista previa elige el registro por ?pcs-item (0 si falta o no vale) y el {{url}} de cada fila lleva a <ficha>.html?pcs-item=<su índice en data/>, también tras «Cargar más» y con búsqueda; sin ficha, el url no cambia', (string) json_encode($previewGot));
    $previewMutated = $previewRecords(str_replace('Math.max(0, items.indexOf(row))', '0', $pcs));
    $check($previewMutated !== null && $previewMutated !== $previewWant, 'f6 CANARIO: con el índice fijo a 0, f5 cae');
    //El campo html: DOMParser y, sobre un DOM falso, cleanHtml() quita lo que carga (C2), on*, srcdoc, las URL malas y el
    //<iframe> sin un src bueno; <style> se queda. Que DOMParser no ejecuta ni carga es del estándar; no se mide aquí.
    $cleanHtml = function (string $pcsSource): ?array {
        $functions = preg_match('/\tvar URL_ATTRIBUTES = \[[^\]]*\]\n/', $pcsSource, $match) === 1 ? $match[0] : '';
        $functions .= preg_match('/\tvar HTML_REMOVED_ELEMENTS = \[[^\]]*\]\n/', $pcsSource, $match) === 1 ? $match[0] : '';
        $functions .= preg_match('/\tvar HTML_REMOVED_NAMES = \[[^\]]*\]\n/', $pcsSource, $match) === 1 ? $match[0] : '';
        foreach (['safeUrl', 'cleanHtml'] as $name) {
            $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsSource, $match) === 1 ? $match[0] : '';
        }
        $script = 'const a=JSON.parse(process.argv[1]);'
            . 'const el=(tag,attrs)=>({nodeType:1,tag,get localName(){return this.tag},attributes:Object.entries(attrs).map(([name,value])=>({name,value})),getAttribute(n){const x=this.attributes.find(x=>x.name===n);return x?x.value:null},removeAttribute(n){this.attributes=this.attributes.filter(x=>x.name!==n)},remove(){this.removed=true}});'
            . 'const nodes=[el("p",{class:"c"}),el("script",{}),el("img",{src:"x.png",onerror:"al' . 'ert(1)"}),el("a",{href:"javascript:al' . 'ert(1)",OnClick:"x"}),el("a",{href:"https://ok.example/"}),el("iframe",{src:" java\tscript:x"}),'
            . 'el("object",{data:"x.swf"}),el("embed",{src:"x.swf"}),el("base",{href:"/"}),el("meta",{"http-equiv":"refresh"}),el("link",{rel:"stylesheet",href:"a.css"}),'
            . 'el("iframe",{src:"https://ok.example/v",srcdoc:"<b>x</b>"}),el("iframe",{}),el("div",{srcdoc:"x"}),el("style",{}),'
            . 'el("template",{}),el("pcs-list",{resource:"x"}),el("set",{attributeName:"href",to:"javascript:x"}),el("animateMotion",{}),el("div",{"data-pcs-list":"x",class:"d"})];'
            . 'const live=()=>nodes.filter(n=>!n.removed);const doc={querySelectorAll:s=>{const t=s.split(/,\s*/);return live().filter(n=>t.includes(n.tag))},body:{querySelectorAll:()=>live(),get childNodes(){return live()}}};'
            . 'let mime="";const DOMParser=function(){};DOMParser.prototype.parseFromString=(t,m)=>{mime=m;return doc};'
            . 'const document={importNode:n=>n,createDocumentFragment:()=>({kids:[],appendChild(c){this.kids.push(c)}})};'
            . 'const out=new Function("DOMParser","document",a.functions+";return cleanHtml")(DOMParser,document)("<p>x</p>");'
            . 'process.stdout.write(JSON.stringify({mime,kept:out.kids.map(n=>n.tag+JSON.stringify(Object.fromEntries(n.attributes.map(x=>[x.name,x.value]))))}))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
        return is_array($decoded) ? $decoded : null;
    };
    $cleanWant = ['mime' => 'text/html', 'kept' => ['p{"class":"c"}', 'img{"src":"x.png"}', 'a{}', 'a{"href":"https://ok.example/"}', 'iframe{"src":"https://ok.example/v"}', 'div{}', 'style{}', 'div{"class":"d"}']];
    $cleanGot = $cleanHtml($pcs);
    $paintRecord = (string) substr($pcs, (int) strpos($pcs, 'function fillRecord('), 3000);
    $check($cleanGot === $cleanWant && str_contains($paintRecord, 'fillNode(root, item, fields, resource)') && str_contains($paintRecord, 'replaceWith(cleanHtml(valueOf(item, fields, target.field)))') && str_contains($paintRecord, "fields[match[1]].type === 'html' && parent && (parent.nodeType === 1 || parent === root) && parent.childNodes.length === 1"), 'f7 DISCRIMINANTE: un campo html se pinta por DOMParser sin <script>, <object>, <embed>, <base>, <meta> ni <link>, sin on* (en cualquier caja), sin srcdoc, sin las URL que safeUrl() rechaza y sin el <iframe> cuyo src no pasa safeUrl(); <style> se queda; solo si es el único contenido de un elemento (o de la <template> de la ficha), y lo demás, como texto', (string) json_encode($cleanGot, JSON_UNESCAPED_UNICODE));
    $cleanMutated = $cleanHtml(str_replace("name.indexOf('on') === 0 || ", '', $pcs));
    $check($cleanMutated !== null && $cleanMutated !== $cleanWant, 'f8 CANARIO: sin quitar los on*, el onerror sobrevive y f7 cae', (string) json_encode($cleanMutated, JSON_UNESCAPED_UNICODE));
    $cleanCanaries = [
        'elementos' => str_replace("var HTML_REMOVED_ELEMENTS = ['script', 'object', 'embed', 'base', 'meta', 'link']", "var HTML_REMOVED_ELEMENTS = ['script']", $pcs),
        'srcdoc' => str_replace("|| name === 'srcdoc' ", '', $pcs),
        'iframe' => str_replace("if (source === null || source.trim() === '' || safeUrl(source) === '') {", 'if (false) {', $pcs),
        'template-y-animaciones' => str_replace("var HTML_REMOVED_NAMES = ['template', 'set', 'animate', 'animatemotion', 'animatetransform']", 'var HTML_REMOVED_NAMES = []', $pcs),
        'marcas' => str_replace("|| tag.indexOf('pcs-') === 0", '', $pcs),
        'data-pcs' => str_replace("|| name.indexOf('data-pcs') === 0 ", '', $pcs),
    ];
    $cleanCaught = [];
    foreach ($cleanCanaries as $name => $mutated) {
        $result = $mutated !== $pcs ? $cleanHtml($mutated) : null;
        if ($result !== null && $result !== $cleanWant) {
            $cleanCaught[] = $name;
        }
    }
    $check($cleanCaught === array_keys($cleanCanaries), 'f8b CANARIO: sin quitar <object>/<embed>/<base>/<meta>/<link>, sin quitar srcdoc, dejando el <iframe> de src malo, o sin quitar <template>, las animaciones de SVG, las marcas o los data-pcs-* (H3 de JTL), f7 cae', 'cazados: ' . implode(', ', $cleanCaught));
    //Anexo #3948: T11-T16, la meta fuera del <head> (se acepta), S5 en los textos del molde de una ficha y S6 (el campo html
    //único en la <template> de una ficha). Mismo método que f1: estos textos, donde tocan, y ninguno más.
    $annexFiles = array_map(fn (string $text): array => ['text' => $text], [
        'site/data/zz-r.js' => $recordData,
        'site/m.html' => $recordHead('') . "\n" . $recordMeta('zz-r') . "\n"
            . '<article data-pcs-record="zz-r"></article>' . "\n"
            . '<section data-pcs-record="zz-r"><template> {{content}} </template></section>' . "\n"
            . '<div data-pcs-record="zz-r"><template><h1>{{title}}</h1><ul data-pcs-list="zz-r"><template><li>{{title}}</li></template></ul><pcs-list resource="zz-r"><template><p>{{title}}</p></template></pcs-list><noscript>x</noscript><style>{{title}}</style></template></div>' . "\n"
            . '<div data-pcs-list="zz-r" data-pcs-record="zz-r"><template><p>{{title}}</p></template></div>' . "\n"
            . '<ul data-pcs-list="zz-r"><template><li data-pcs-record="zz-r"><template>{{title}}</template></li></template></ul></body></html>',
        'site/n.html' => $recordHead('<meta name="pcs-record" content=" ">') . "\n" . '<p>n</p></body></html>',
        'site/parts/q.html' => '<meta name="pcs-record" content="zz-r"><p>q</p>',
    ]);
    $annexTexts = [
        'T11' => ['El elemento data-pcs-record="zz-r" no tiene una <template> dentro: es el molde con el que se pinta la ficha.', 'Pon dentro una <template> con los {{campos}}.'],
        'T12' => ['Hay una lista dentro del molde de una ficha: el molde pinta un solo registro.', 'Saca la lista del molde.'],
        'T13' => ['data-pcs-record no puede ir dentro del molde de una lista ni de otra ficha.', 'Sácalo del molde.'],
        'T14' => ['Un elemento no puede ser lista y ficha a la vez.', 'Usa data-pcs-list o data-pcs-record, no los dos.'],
        'T15' => ['La meta pcs-record no dice de qué recurso es la ficha.', 'Escribe el recurso: <meta name="pcs-record" content="publications">.'],
        'T16' => ['La meta pcs-record no puede ir en una parte.', 'Llévala a la página de la ficha.'],
        'S5-noscript' => ['Hay un <noscript> en el molde de una ficha.', 'Sácalo: el navegador lo lee distinto que la importación.'],
        'S5-style' => ['Hay un {{campo}} dentro de <style> en el molde de una ficha.', 'Un dato no puede ir dentro de un evento, un estilo o un script; ponlo en el texto o en un atributo normal (class, href, src, alt…).'],
    ];
    $annexWant = [];
    foreach ([['T11', 'site/m.html'], ['T12', 'site/m.html'], ['T12', 'site/m.html'], ['T13', 'site/m.html'], ['T14', 'site/m.html'], ['T15', 'site/n.html'], ['T16', 'site/parts/q.html'], ['S5-noscript', 'site/m.html'], ['S5-style', 'site/m.html']] as [$text, $file]) {
        $annexWant[] = "error {$file}: {$annexTexts[$text][0]} | {$annexTexts[$text][1]}";
    }
    sort($annexWant);
    $annexGot = function (string $checkSource) use ($runCheck, $annexFiles): array {
        $got = [];
        foreach ($runCheck($checkSource, $annexFiles)['problems'] ?? [] as $problem) {
            if (!in_array($problem['file'], ['site/parts/parts.js', 'pcs.json'], true)) {
                $got[] = "{$problem['level']} {$problem['file']}: {$problem['message']} | {$problem['fix']}";
            }
        }
        sort($got);
        return $got;
    };
    $annexProblems = $annexGot($checkJs);
    $check($annexProblems === $annexWant, 'f9 DISCRIMINANTE: check.js da T11-T16 y los textos del molde con S5 (ficha en lugar de lista), acepta la meta fuera del <head> y el campo html solo en la <template> de una ficha (S6), y nada más', (string) json_encode(array_values(array_diff($annexProblems, $annexWant)) + ['falta' => array_values(array_diff($annexWant, $annexProblems))], JSON_UNESCAPED_UNICODE));
    $annexCanaries = [
        'T11' => str_replace('if (molds.length === 0) {', 'if (false) {', $checkJs),
        'T12-atributo' => str_replace('if (inRecordMoldHere && isList) {', 'if (false) {', $checkJs),
        'T12-pcs-list' => str_replace("if (inRecordMoldHere && node.tag === 'pcs-list') {", 'if (false) {', $checkJs),
        'T13' => str_replace('if (inTemplate && isRecord) {', 'if (false) {', $checkJs),
        'T14' => str_replace('if (isList && isRecord) {', 'if (false) {', $checkJs),
        'T15' => str_replace("if (resource === '') {", 'if (false) {', $checkJs),
        'T16' => str_replace('if (isPart && isRecordMeta(node, inTemplate)) {', 'if (false) {', $checkJs),
        'head' => str_replace("return node.tag === 'meta' && !inTemplate &&", "return node.tag === 'meta' && !inTemplate && !!closest(node, 'head') &&", $checkJs),
        'S5' => str_replace("(inRecordMold ? 'ficha' : 'lista')", "'lista'", $checkJs),
        'S6' => str_replace("(parent.tag !== 'template' || isRecordMold(parent))", "parent.tag !== 'template'", $checkJs),
    ];
    $annexCaught = [];
    foreach ($annexCanaries as $name => $mutated) {
        if ($mutated !== $checkJs && $annexGot($mutated) !== $annexWant) {
            $annexCaught[] = $name;
        }
    }
    $check($annexCaught === array_keys($annexCanaries), 'f10 CANARIO: sin cada comprobación de T11-T16, con la meta exigida en <head>, sin S5 o sin S6 en check.js, f9 cae', 'cazados: ' . implode(', ', $annexCaught));
    //S5 en la vista previa: cada recuadro de un molde inseguro de una ficha es el de la lista con «La ficha «R»»; T11 en el
    //recuadro de una ficha sin <template>, y S6 en fillRecord(): la <template> entera cuenta como el elemento.
    $previewS5 = function (string $pcsSource): ?array {
        $functions = '';
        foreach (['unsafeMessage'] as $name) {
            $functions .= preg_match('/\tfunction ' . $name . '\([^)]*\) \{.*?\n\t\}\n/s', $pcsSource, $match) === 1 ? $match[0] : '';
        }
        $kinds = ['nombre', 'dirección:href', 'carga:meta:content', 'origen:iframe:src', 'atributo:iframe:srcdoc', 'contexto:xmp', 'noscript', 'comentario', 'onclick'];
        $script = 'const a=JSON.parse(process.argv[1]);const f=new Function(a.functions+";return unsafeMessage")();'
            . 'process.stdout.write(JSON.stringify(a.kinds.map(k=>[f("zz-r",k),f("zz-r",k,true)])))';
        $decoded = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) json_encode(['functions' => $functions, 'kinds' => $kinds], JSON_UNESCAPED_UNICODE)) . ' 2>/dev/null'), true);
        return is_array($decoded) && count($decoded) === count($kinds) ? $decoded : null;
    };
    $s5Holds = fn (?array $pairs): bool => $pairs !== null && array_filter($pairs, fn (array $pair): bool => !str_starts_with($pair[0], 'La lista «zz-r»') || $pair[1] !== 'La ficha «zz-r»' . substr($pair[0], strlen('La lista «zz-r»')) || str_contains($pair[1], 'lista')) === [];
    $s5Pairs = $previewS5($pcs);
    $fillRecord = $jsFunction($pcs, 'fillRecord');
    $paintRecordBody = $jsFunction($pcs, 'paintRecord');
    $check($s5Holds($s5Pairs) && str_contains($paintRecordBody, 'place(unsafeMessage(resource, unsafe, true))') && str_contains($paintRecordBody, "place('El elemento data-pcs-record=\"' + resource + '\" no tiene una <template> dentro: es el molde con el que se pinta la ficha. Pon dentro una <template> con los {{campos}}.')") && !str_contains($pcs, 'es el molde que se pinta.') && str_contains($fillRecord, "(parent.nodeType === 1 || parent === root) && parent.childNodes.length === 1"), 'f11 la vista previa: S5 en los nueve recuadros de un molde inseguro de una ficha, T11 en el de una ficha sin <template> y S6 en fillRecord()', (string) json_encode($s5Pairs, JSON_UNESCAPED_UNICODE));
    $check(!$s5Holds($previewS5(str_replace("(record ? 'La ficha «' : 'La lista «')", "'La lista «'", $pcs))), 'f12 CANARIO: sin la sustitución de S5, f11 cae');
    //La revisión de JTL: T17 (data-pcs-record o data-pcs-list dentro de <svg>, <math> o <noscript>), la <template> del vacío
    //no es el molde de una ficha (M2), la meta con espacios (B1) y un recurso con un nombre no válido (B2).
    $reviewFiles = array_map(fn (string $text): array => ['text' => $text], [
        'site/data/zz-r.js' => $recordData,
        'site/r.html' => $recordHead($recordMeta('zz-r')) . "\n"
            . '<article data-pcs-record="zz-r"><template data-pcs-empty>v</template><template><h1>{{title}}</h1></template></article>' . "\n"
            . '<svg><g data-pcs-record="zz-r"><template><text>{{title}}</text></template></g></svg>' . "\n"
            . '<noscript><ul data-pcs-list="zz-r"><template><li>x</li></template></ul></noscript>' . "\n"
            . '<math><mrow data-pcs-list="zz-r"><template><mi>{{title}}</mi></template></mrow></math></body></html>',
        'site/s.html' => $recordHead('<meta name="pcs-record" content="A B">') . "\n" . '<p>s</p></body></html>',
        'site/u.html' => $recordHead('<meta name="pcs-record" content="constructor">') . "\n" . '<ul data-pcs-list="constructor"><template><li>{{title}}</li></template></ul></body></html>',
        'site/t.html' => $recordHead('<meta name="pcs-record" content=" zz-x ">') . "\n" . '<article data-pcs-record="zz-x"><template><h1>{{title}}</h1></template></article></body></html>',
        'site/data/zz-x.js' => str_replace('"zz-r"', '"zz-x"', $recordData),
    ]);
    $reviewWant = [
        'error site/r.html: data-pcs-record está dentro de <svg>: el navegador lo lee distinto que la importación. | Sácalo de ahí.',
        'error site/r.html: data-pcs-list está dentro de <noscript>: el navegador lo lee distinto que la importación. | Sácalo de ahí.',
        'error site/r.html: data-pcs-list está dentro de <math>: el navegador lo lee distinto que la importación. | Sácalo de ahí.',
        'error site/s.html: No hay datos de ejemplo para «A B». | Los recursos que hay son: zz-r, zz-x.',
        'error site/s.html: Esta página es la ficha de «A B», pero no tiene ningún elemento con data-pcs-record. | Marca dónde van los datos: <article data-pcs-record="A B"><template>…</template></article>.',
        'error site/u.html: No hay datos de ejemplo para «constructor». | Los recursos que hay son: zz-r, zz-x.',
        'error site/u.html: No hay datos de ejemplo para «constructor». | Los recursos que hay son: zz-r, zz-x.',
        'error site/u.html: Esta página es la ficha de «constructor», pero no tiene ningún elemento con data-pcs-record. | Marca dónde van los datos: <article data-pcs-record="constructor"><template>…</template></article>.',
    ];
    sort($reviewWant);
    $reviewGot = function (string $checkSource) use ($runCheck, $reviewFiles): array {
        $got = [];
        foreach ($runCheck($checkSource, $reviewFiles)['problems'] ?? [] as $problem) {
            if ($problem['level'] === 'error' && !in_array($problem['file'], ['site/parts/parts.js', 'pcs.json'], true)) {
                $got[] = "{$problem['level']} {$problem['file']}: {$problem['message']} | {$problem['fix']}";
            }
        }
        sort($got);
        return $got;
    };
    $reviewProblems = $reviewGot($checkJs);
    $check($reviewProblems === $reviewWant, 'f13 DISCRIMINANTE: check.js da T17 en <svg>, <math> y <noscript>, salta la <template> del vacío en una ficha, quita los espacios de la meta, no calla un recurso con un nombre no válido ni toma «constructor» por un recurso; y nada más', (string) json_encode(array_values(array_diff($reviewProblems, $reviewWant)) + ['falta' => array_values(array_diff($reviewWant, $reviewProblems))], JSON_UNESCAPED_UNICODE));
    $reviewCanaries = [
        'T17' => str_replace('if (where) {', 'if (false) {', $checkJs),
        'B2' => str_replace("if (resource !== '' && !hasData(resource)) {", 'if (namePattern.test(resource) && !hasData(resource)) {', $checkJs),
        'r5' => str_replace('return Object.prototype.hasOwnProperty.call(data, resource)', 'return !!data[resource]', $checkJs),
    ];
    $reviewCaught = [];
    foreach ($reviewCanaries as $name => $mutated) {
        if ($mutated !== $checkJs && $reviewGot($mutated) !== $reviewWant) {
            $reviewCaught[] = $name;
        }
    }
    $check($reviewCaught === array_keys($reviewCanaries), 'f14 CANARIO: sin T17, callando el nombre no válido o tomando por recurso lo que data hereda («constructor») en check.js, f13 cae', 'cazados: ' . implode(', ', $reviewCaught));
    echoTerminal(' ');

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El kit del diseñador: sin Shadow DOM, reglas desde rules.json, {{campos}} escapados y el ejemplo al día.')->setEffects([CliActions::EFFECT_NONE])->register();
