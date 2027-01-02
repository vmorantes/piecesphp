<?php

//El mapa del código, R5 (ADR 0091): text_origin, la 74 y la 78 de los textos y el Markdown de los grupos, sobre fuentes
//sintéticas, un corpus propio y el árbol. Escribe solo en su temporal, que borra.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasChecks;
use PiecesPHP\Core\Atlas\AtlasMarkdown;
use PiecesPHP\Core\Atlas\AtlasMarks;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\Dictionaries;
use PiecesPHP\Core\Atlas\JsTexts;
use PiecesPHP\Core\Atlas\SymbolIndex;
use PiecesPHP\Core\Atlas\TextIndex;
use PiecesPHP\Core\Mcp\DevServer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-text-origin', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasTextOrigin] De dónde sale un texto: text_origin, la 74, la 78 y el Markdown de los textos\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 900);
    $prefix = SymbolIndex::MARK_PREFIX;

    //Las fuentes sintéticas: dos idiomas (es el base), un grupo con un texto de framework pisado por proyecto y por la
    //dinámica, uno con «default», uno que el JS pide al servidor, uno del JS y una clave que nadie pide.
    $entry = fn(string $lang, string $group, string $key, string $value, string $source, string $step, string $file, int $line): array => ['lang' => $lang, 'group' => $group, 'key' => $key, 'value' => $value, 'source' => $source, 'step' => $step, 'file' => $file, 'line' => $line, 'injector' => null];
    $request = fn(string $file, int $line, string $symbol, ?string $group, ?string $key, string $precision, array $extra = []): array => ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'form' => '__', 'group' => $group, 'key' => $key, 'precision' => $precision, 'groupFrom' => null, 'keyFrom' => null] + $extra;
    $jsRequest = fn(string $file, int $line, ?string $group, ?string $key, string $precision): array => ['file' => $file, 'line' => $line, 'group' => $group, 'key' => $key, 'precision' => $precision, 'groupVia' => 'literal', 'groupAt' => null, 'wrapperAt' => null, 'reason' => null];
    $entries = [
        $entry('en', 'zz-g', 'Hola', 'Hello', Dictionaries::SOURCE_FRAMEWORK, Dictionaries::STEP_BASE, 'app/lang/en.php', 3),
        $entry('en', 'zz-g', 'Hola', 'Hi there', Dictionaries::SOURCE_PROJECT, Dictionaries::STEP_PROJECT, 'app/lang/project-translations/en/zz-g.php', 2),
        $entry('en', 'zz-g', 'Adiós', 'Bye', Dictionaries::SOURCE_MODULE, Dictionaries::STEP_ROUTES, 'app/classes/Zz/lang/en.php', 4),
        $entry('en', 'zz-g', 'Adiós', 'Goodbye', Dictionaries::SOURCE_DYNAMIC, Dictionaries::STEP_DYNAMIC, Dictionaries::DYNAMIC_FILE, 0),
        $entry('en', 'zz-g', 'Sola', 'Alone', Dictionaries::SOURCE_FRAMEWORK, Dictionaries::STEP_BASE, 'app/lang/en.php', 5),
        $entry('default', 'zz-d', 'Título', 'Por defecto', Dictionaries::SOURCE_FRAMEWORK, Dictionaries::STEP_BASE, 'app/lang/default.php', 7),
        $entry('en', 'zz-s', 'Guardar', 'Save', Dictionaries::SOURCE_MODULE, Dictionaries::STEP_ROUTES, 'app/classes/Zz/lang/en.php', 9),
        $entry('en', 'zz-h', 'Con HTML', "<script>zzHostil('x')</script>", Dictionaries::SOURCE_FRAMEWORK, Dictionaries::STEP_BASE, 'app/lang/en.php', 11),
        $entry('en', 'zz-h', 'Clave secreta', 'sk-abcdefghijklmnopqrstuvwx', Dictionaries::SOURCE_FRAMEWORK, Dictionaries::STEP_BASE, 'app/lang/en.php', 12),
    ];
    $sources = [
        'requests' => [
            'universe' => 6,
            'coverage' => [TextIndex::EXACT => 4, TextIndex::WRAPPER => 0, TextIndex::ANNOTATED => 0, TextIndex::DYNAMIC_GROUP => 1, TextIndex::DYNAMIC_KEY => 1, TextIndex::NOT_SEEN => 0],
            'requests' => [
                $request('app/z.php', 10, 'Zz\\A::run', 'zz-g', 'Hola', TextIndex::EXACT),
                $request('app/z.php', 11, 'Zz\\A::run', 'zz-g', 'Adiós', TextIndex::EXACT),
                $request('app/z.php', 12, 'Zz\\A::run', 'zz-d', 'Título', TextIndex::EXACT),
                $request('app/z.php', 13, 'Zz\\A::run', 'zz-g', 'Pedida sin traducir', TextIndex::EXACT),
                $request('app/v.php', 3, 'app/v.php', null, 'Sin dueño', TextIndex::DYNAMIC_GROUP, ['reason' => '$langGroup no se asigna en el archivo']),
                $request('app/z.php', 20, 'Zz\\A::dyn', 'zz-k', null, TextIndex::DYNAMIC_KEY, ['reason' => 'clave de un arreglo']),
            ],
            'ambiguous' => [],
            'marks' => [],
        ],
        'dictionaries' => [
            'langs' => ['allowed' => ['es', 'en']],
            'entries' => $entries,
            'overlaps' => [],
            'coverage' => ['bySource' => []],
            'precedence' => [
                'rule' => 'regla',
                'verified' => true,
                'changeHint' => 'pista',
                'lookup' => ['at' => 'app/core/Config.php:1'],
                'exceptions' => [['group' => 'zz-s', 'injector' => 'app/classes/Zz/ZzLang.php:30', 'calledFrom' => [], 'what' => 'se inyecta en petición']],
            ],
        ],
        'js' => [
            'status' => JsTexts::STATUS_APPLIES,
            'requests' => [
                $jsRequest('statics/z.js', 5, 'zz-s', 'Guardar', JsTexts::EXACT),
                $jsRequest('statics/z.js', 6, 'zz-js', 'Solo JS', JsTexts::EXACT),
                $jsRequest('statics/z.js', 7, 'zz-g', 'Hola', JsTexts::EXACT),
            ],
            'entries' => [['file' => 'statics/z.js', 'line' => 40, 'lang' => 'en', 'group' => 'zz-js', 'key' => 'Solo JS', 'value' => 'Only JS', 'form' => JsTexts::FORM_STATIC, 'via' => 'x']],
            'serverGroups' => [['file' => 'statics/z.js', 'line' => 2, 'group' => 'zz-s', 'precision' => JsTexts::EXACT, 'groupVia' => 'literal', 'wrapperAt' => null, 'reason' => null]],
            'counts' => ['requests' => []],
        ],
        'allowed' => ['es', 'en'],
        'baseLang' => 'es',
        'lookup' => ['php' => ['at' => 'app/core/Config.php:1'], 'js' => ['at' => 'statics/core/js/configurations.js:1'], 'jsServer' => ['at' => null]],
    ];
    $one = function (?array $origin, string $group, string $key): ?array {
        foreach ((array) ($origin['results'] ?? []) as $result) {
            if ($result['group'] === $group && $result['key'] === $key) {
                return $result;
            }
        }
        return null;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-text-origin-' . bin2hex(random_bytes(4));
    $remove = function (string $path) use (&$remove): void {
        if (is_link($path)) {
            //RETORNO-IGNORADO: la limpieza; un enlace se quita sin seguirlo, y el último check comprueba el temporal.
            @unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $item) {
                if ($item !== '.' && $item !== '..') {
                    $remove($path . '/' . $item);
                }
            }
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @rmdir($path);
        } elseif (is_file($path)) {
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @unlink($path);
        }
    };

    try {
        echoTerminal("\e[36m[a] La gramática de -texto\e[39m");
        $withComma = SymbolIndex::parseMarkLine("//{$prefix}texto zz-g › Hola, con coma");
        $check(is_array($withComma) && $withComma['error'] === null && $withComma['values'] === ['zz-g › Hola, con coma'], 'a1 DISCRIMINANTE: «grupo › clave» con coma es un solo valor bien formado', $show($withComma));
        $groupOnly = SymbolIndex::parseMarkLine("//{$prefix}texto zz-g");
        $check(is_array($groupOnly) && $groupOnly['error'] === null && $groupOnly['values'] === ['zz-g'], 'a2 «grupo» solo, bien formado');
        $check(is_string(SymbolIndex::parseMarkLine("//{$prefix}texto zz mal")['error'] ?? null) && is_string(SymbolIndex::parseMarkLine("//{$prefix}texto zz-g ›")['error'] ?? null) && is_string(SymbolIndex::parseMarkLine("//{$prefix}texto ›x")['error'] ?? null), 'a3 un grupo con espacio, una clave vacía o sin grupo: mal formadas');
        $check((SymbolIndex::parseMarkLine("//{$prefix}llama \\A\\B, \\C\\D")['values'] ?? null) === ['\\A\\B', '\\C\\D'], 'a4 las otras marcas se siguen partiendo por comas');

        echoTerminal("\e[36m[b] La 78: las marcas de texto\e[39m");
        $mark = fn(string $group, ?string $key, int $applied, ?string $error = null): array => ['file' => 'app/m.php', 'line' => 5, 'text' => 'x', 'group' => $group, 'key' => $key, 'error' => $error, 'applied' => $applied];
        $check(AtlasMarks::textMarks([$mark('zz-g', 'Hola', 1), $mark('zz-g', null, 2)], $entries) === [], 'b1 grupo y clave que existen y anotan algo: sin fallos');
        $unknownGroup = AtlasMarks::textMarks([$mark('zz-nada', null, 1)], $entries);
        $check(count($unknownGroup) === 1 && str_contains($unknownGroup[0], 'zz-nada'), 'b2 DISCRIMINANTE: un grupo que no está en ningún diccionario falla', $show($unknownGroup));
        $unknownKey = AtlasMarks::textMarks([$mark('zz-g', 'No existe', 1)], $entries);
        $check(count($unknownKey) === 1 && str_contains($unknownKey[0], 'No existe'), 'b3 DISCRIMINANTE: una clave que no está en su grupo falla', $show($unknownKey));
        $unapplied = AtlasMarks::textMarks([$mark('zz-g', 'Hola', 0)], $entries);
        $check(count($unapplied) === 1 && str_contains($unapplied[0], 'no anota'), 'b4 DISCRIMINANTE: una marca que no anota ninguna petición dinámica falla', $show($unapplied));
        $check(AtlasMarks::textMarks([$mark('zz-nada', null, 0, 'mal formada')], $entries) === [], 'b5 una mal formada no se juzga aquí (la cuenta check() como mal formada)');

        echoTerminal("\e[36m[c] text_origin sobre fuentes sintéticas\e[39m");
        $hola = Atlas::textOrigin('hola', null, null, null, $sources);
        $pair = $one($hola, 'zz-g', 'Hola');
        $check(($hola['match'] ?? null) === 'igual' && $pair !== null && $pair['status'] === 'pedida' && count($pair['requests']['php']['items']) === 1 && count($pair['requests']['js']['items']) === 1, 'c1 por la clave, sin distinguir mayúsculas: pedida en PHP y en el JS', $show($pair));
        $wins = array_values(array_filter($pair['entries']['php'] ?? [], fn(array $item): bool => $item['wins']));
        $check(count($wins) === 1 && $wins[0]['source'] === Dictionaries::SOURCE_PROJECT && ($pair['resolves']['en']['php']['value'] ?? null) === 'Hi there' && ($pair['resolves']['es']['php']['from'] ?? null) === 'clave', 'c2 DISCRIMINANTE: gana proyecto sobre framework en en; en es (el base) cae a la clave', $show($pair['resolves'] ?? null));
        $byValue = Atlas::textOrigin('GOODBYE', null, null, null, $sources);
        $adios = $one($byValue, 'zz-g', 'Adiós');
        $check($adios !== null && ($adios['resolves']['en']['php']['value'] ?? null) === 'Goodbye' && count($adios['change']['overriddenBy']) === 1 && str_contains($adios['change']['overriddenBy'][0]['what'], 'dinámica'), 'c3 por el valor ganador (la dinámica): la dinámica gana y pisaría a project-translations', $show($adios));
        $contains = Atlas::textOrigin('ell', null, null, null, $sources);
        $check(($contains['match'] ?? null) === 'contiene' && $one($contains, 'zz-g', 'Hola') !== null, 'c4 si nada es igual, lo que lo contiene («ell» en Hello)', $show($contains['results'] ?? null));
        $check(Atlas::textOrigin('Hello', null, null, 'es', $sources) === null && Atlas::textOrigin('Hello', null, null, 'en', $sources) !== null, 'c5 DISCRIMINANTE: con idioma, los valores solo de ese idioma');
        $title = $one(Atlas::textOrigin(null, 'zz-d', 'Título', null, $sources), 'zz-d', 'Título');
        $check(($title['resolves']['en']['php']['from'] ?? null) === 'default' && ($title['resolves']['en']['php']['value'] ?? null) === 'Por defecto', 'c6 DISCRIMINANTE: la caída de PHP, idioma → «default» → clave', $show($title['resolves'] ?? null));
        $save = $one(Atlas::textOrigin(null, 'zz-s', 'Guardar', null, $sources), 'zz-s', 'Guardar');
        $check(($save['resolves']['en']['js']['from'] ?? null) === 'servidor, idioma' && ($save['resolves']['en']['js']['value'] ?? null) === 'Save' && str_contains((string) ($save['change']['js'] ?? ''), 'pide este grupo al servidor') && count((array) ($save['change']['overriddenBy'] ?? [])) === 1, 'c7 DISCRIMINANTE: un grupo que el JS pide al servidor resuelve en el JS con el texto de PHP; su inyector en petición lo pisaría', $show($save));
        $onlyJs = $one(Atlas::textOrigin('Only JS', null, null, null, $sources), 'zz-js', 'Solo JS');
        $check(($onlyJs['resolves']['en']['js']['from'] ?? null) === 'JS, idioma' && ($onlyJs['resolves']['en']['php']['from'] ?? null) === 'clave' && ($onlyJs['untranslated']['php'] ?? null) === [] && str_contains((string) ($onlyJs['change']['js'] ?? ''), 'manda la entrada del JS'), 'c8 una clave solo del JS: resuelve en el JS y no sale «sin traducir» en PHP', $show($onlyJs));
        $untranslated = $one(Atlas::textOrigin('Pedida sin traducir', null, null, null, $sources), 'zz-g', 'Pedida sin traducir');
        $check(($untranslated['untranslated']['php'] ?? null) === ['en'] && ($untranslated['entries']['noEntry'] ?? null) === true, 'c9 DISCRIMINANTE: pedida sin entrada: «sin traducir» en en (no en es, el base)', $show($untranslated));
        $alone = $one(Atlas::textOrigin('Sola', null, null, null, $sources), 'zz-g', 'Sola');
        $check(($alone['status'] ?? null) === 'huérfana', 'c10 DISCRIMINANTE: una clave que nadie pide ni puede pedir: huérfana', $show($alone));
        $withDynamic = $sources;
        $withDynamic['requests']['requests'][] = $request('app/v.php', 4, 'app/v.php', null, 'Sola', TextIndex::DYNAMIC_GROUP);
        $check(($one(Atlas::textOrigin('Sola', null, null, null, $withDynamic), 'zz-g', 'Sola')['status'] ?? null) === 'no se sabe', 'c11 DISCRIMINANTE: la misma, con una vista de $langGroup que pide esa clave: «no se sabe», no huérfana');
        $html = $one(Atlas::textOrigin(null, 'zz-h', 'Clave secreta', null, $sources), 'zz-h', 'Clave secreta');
        $check(!str_contains((string) json_encode($html), 'sk-abcdef') && str_contains((string) ($html['entries']['php'][0]['value'] ?? ''), 'credencial'), 'c12 DISCRIMINANTE: un valor con forma de credencial no se enseña', $show($html['entries'] ?? null));
        $check(Atlas::textOrigin('zz-nada-de-nada', null, null, null, $sources) === null && Atlas::textOrigin(null, 'zz-g', 'No existe', null, $sources) === null && Atlas::textOrigin(null, 'zz-nada', null, null, $sources) === null, 'c13 lo que no casa: null');
        $many = $sources;
        for ($i = 0; $i < Atlas::TEXT_ORIGIN_LIMIT + 5; $i++) {
            $many['dictionaries']['entries'][] = $entry('en', 'zz-many', "Clave {$i}", "Valor {$i}", Dictionaries::SOURCE_FRAMEWORK, Dictionaries::STEP_BASE, 'app/lang/en.php', 100 + $i);
        }
        $group = Atlas::textOrigin(null, 'zz-many', null, null, $many);
        $check(($group['total'] ?? 0) === Atlas::TEXT_ORIGIN_LIMIT + 5 && count($group['results'] ?? []) === Atlas::TEXT_ORIGIN_LIMIT && ($group['truncated'] ?? false) === true, 'c14 un grupo entero, con su tope y su total');
        $dynamicEntry = array_values(array_filter($adios['entries']['php'] ?? [], fn(array $item): bool => $item['source'] === Dictionaries::SOURCE_DYNAMIC));
        $moduleEntry = array_values(array_filter($adios['entries']['php'] ?? [], fn(array $item): bool => $item['source'] === Dictionaries::SOURCE_MODULE));
        $check(($dynamicEntry[0]['untrusted'] ?? null) === true && is_string($dynamicEntry[0]['untrustedWhy'] ?? null) && ($adios['resolves']['en']['php']['untrusted'] ?? null) === true && !isset($moduleEntry[0]['untrusted']) && !isset(($pair['resolves']['en']['php'] ?? [])['untrusted']), 'c15 DISCRIMINANTE: la entrada de la fuente dinámica y la resolución que sale de ella van marcadas no confiables (untrusted, con su motivo); las del código, no', $show([$dynamicEntry, $adios['resolves']['en']['php'] ?? null]));
        $byView = $sources;
        $byView['requests']['requests'][] = $request('app/view/zz.php', 3, 'app/view/zz.php', 'zz-g', 'Por vista', TextIndex::VIEW, ['groups' => ['zz-d', 'zz-g'], 'via' => [['site' => 's1', 'at' => 'a.php:1'], ['site' => 's2', 'at' => 'b.php:2']]]);
        $inG = $one(Atlas::textOrigin(null, 'zz-g', 'Por vista', null, $byView), 'zz-g', 'Por vista');
        $inD = $one(Atlas::textOrigin(null, 'zz-d', 'Por vista', null, $byView), 'zz-d', 'Por vista');
        $check(($inG['status'] ?? null) === 'pedida' && ($inD['status'] ?? null) === 'pedida' && ($inD['requests']['php']['items'][0]['precision'] ?? null) === TextIndex::VIEW, 'c16 DISCRIMINANTE: una petición «por vista» con dos grupos la piden los dos: pedida en zz-g y en zz-d, resuelta', $show([$inG['status'] ?? null, $inD['requests'] ?? null]));
        $dynamicOnly = $sources;
        $dynamicOnly['dictionaries']['entries'][] = $entry('en', 'zz-dyn', 'Solo dinámica', 'Only dynamic', Dictionaries::SOURCE_DYNAMIC, Dictionaries::STEP_DYNAMIC, Dictionaries::DYNAMIC_FILE, 0);
        $dynamicOnly['dictionaries']['entries'][] = $entry('en', 'zz-dyn', 'ghp_zz1234567890abcdef', 'Otra', Dictionaries::SOURCE_DYNAMIC, Dictionaries::STEP_DYNAMIC, Dictionaries::DYNAMIC_FILE, 0);
        $dynamicGroup = Atlas::textOrigin(null, 'zz-dyn', null, null, $dynamicOnly);
        $plain = $one($dynamicGroup, 'zz-dyn', 'Solo dinámica');
        $results = (array) ($dynamicGroup['results'] ?? []);
        $codeResult = $one(Atlas::textOrigin(null, 'zz-g', 'Adiós', null, $sources), 'zz-g', 'Adiós');
        $check(count($results) === 2 && array_filter($results, fn(array $result): bool => ($result['untrusted'] ?? null) !== true || !is_string($result['untrustedWhy'] ?? null)) === [] && ($plain['resolves']['es']['php']['untrusted'] ?? null) === true && ($plain['resolves']['es']['php']['from'] ?? null) === 'clave' && !str_contains((string) json_encode($dynamicGroup['results'] ?? null), 'ghp_zz') && !isset($codeResult['untrusted']), 'c17 DISCRIMINANTE: un par que solo trae la fuente dinámica va marcado no confiable entero (el resultado y la resolución que cae a la clave), y su clave con forma de credencial no se enseña; uno que pide el código, no', $show([$plain, array_column($results, 'key')]));

        echoTerminal("\e[36m[d] La 74: el cotejo de textos, el trinquete\e[39m");
        $live = ['en' => ['zz-g' => ['Hola' => 'Hi there', 'Adiós' => 'Goodbye', 'Sola' => 'Alone'], 'zz-s' => ['Guardar' => 'Save'], 'zz-h' => ['Con HTML' => "<script>zzHostil('x')</script>", 'Clave secreta' => 'sk-abcdefghijklmnopqrstuvwx']], 'default' => ['zz-d' => ['Título' => 'Por defecto']]];
        $same = AtlasChecks::texts($sources['dictionaries'], $live);
        $check($same['failures'] === [] && $same['compared'] === 7 && $same['equal'] === 7, 'd1 lo cargado igual al índice: sin fallos (7 de 7)', $show($same));
        $changed = $live;
        $changed['en']['zz-g']['Hola'] = 'Otro';
        $check(count(AtlasChecks::texts($sources['dictionaries'], $changed)['failures']) === 1, 'd2 DISCRIMINANTE: un valor cargado distinto falla');
        $missing = $live;
        unset($missing['en']['zz-g']['Sola']);
        $check(count(AtlasChecks::texts($sources['dictionaries'], $missing)['failures']) === 1, 'd3 DISCRIMINANTE: uno del índice que no está cargado falla');
        $extra = $live;
        $extra['en']['zz-x'] = ['De la base' => 'From the database'];
        $extraResult = AtlasChecks::texts($sources['dictionaries'], $extra);
        $check(count($extraResult['failures']) === 1 && str_contains($extraResult['failures'][0], 'zz-x'), 'd4 DISCRIMINANTE: uno cargado que no sale de ningún archivo falla, dicho', $show($extraResult['failures']));
        $explained = AtlasChecks::texts($sources['dictionaries'], $extra, ["en\0zz-x\0De la base" => true]);
        $check($explained['failures'] === [] && $explained['explained'] === 1, 'd5 el mismo, explicado (tipos de usuario): no falla y se cuenta');
        $coverage = AtlasChecks::textCoverage($sources['requests']);
        $check($coverage['textsDynamicUnannotated'] === 2 && $coverage['textsUnresolvedGroup'] === 1 && $coverage['textsResolvedPercent'] === 66.66, 'd6 las cifras: 2 sin resolver ni anotar, 1 de grupo dinámico, 66,66 % (hacia abajo)', $show($coverage));
        $baseline = ['textsDynamicUnannotated' => 2, 'textsUnresolvedGroup' => 1, 'textsResolvedPercent' => 66.66];
        $notice = null;
        $check(AtlasChecks::textRatchet($coverage, $baseline, 'b.json', $notice) === [] && $notice === null, 'd7 igual a la línea base: nada');
        $worse = ['textsDynamicUnannotated' => 3, 'textsUnresolvedGroup' => 2, 'textsResolvedPercent' => 50.0];
        $check(count(AtlasChecks::textRatchet($worse, $baseline, 'b.json')) === 2, 'd8 DISCRIMINANTE: suben las dos cuentas y baja el porcentaje: dos fallos, el porcentaje no falla');
        $today = ['textsDynamicUnannotated' => 972, 'textsUnresolvedGroup' => 839, 'textsResolvedPercent' => 80.45];
        $oneMore = AtlasChecks::textRatchet(['textsDynamicUnannotated' => 973, 'textsUnresolvedGroup' => 839, 'textsResolvedPercent' => 80.43], $today, 'b.json');
        $check(count($oneMore) === 1 && str_contains($oneMore[0], 'de 972 a 973'), 'd8a DISCRIMINANTE: una petición sin resolver nueva (972 a 973) falla', $show($oneMore));
        $groupMore = AtlasChecks::textRatchet(['textsDynamicUnannotated' => 972, 'textsUnresolvedGroup' => 840, 'textsResolvedPercent' => 80.45], $today, 'b.json');
        $check(count($groupMore) === 1 && str_contains($groupMore[0], 'grupo dinámico suben de 839 a 840'), 'd8b DISCRIMINANTE: una de grupo dinámico nueva falla', $show($groupMore));
        $notice = null;
        $fewerResolved = AtlasChecks::textRatchet(['textsDynamicUnannotated' => 972, 'textsUnresolvedGroup' => 839, 'textsResolvedPercent' => 80.43], $today, 'b.json', $notice);
        $check($fewerResolved === [] && $notice === null, 'd8c DISCRIMINANTE: quitar resueltas (baja el porcentaje, sin resolver igual) no falla ni pide guardar', $show($fewerResolved));
        $notice = null;
        $better = ['textsDynamicUnannotated' => 1, 'textsUnresolvedGroup' => 1, 'textsResolvedPercent' => 70.0];
        $check(AtlasChecks::textRatchet($better, $baseline, 'b.json', $notice) === [] && is_string($notice), 'd9 mejora: sin fallo y con el aviso de guardar');
        $check(count(AtlasChecks::textRatchet($coverage, ['textsDynamicUnannotated' => 2], 'b.json')) === 1, 'd10 sin las tres cifras en la línea base: falla');

        echoTerminal("\e[36m[e] El árbol: canarios, cotejo vivo, marcas y text_origin\e[39m");
        $real = Atlas::textSources();
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $canaries = AtlasChecks::textCanaries($real['requests'], $real['dictionaries'], $real['js'], $src);
        $check($canaries['failures'] === [], 'e1 los canarios de textos del árbol', $show($canaries));
        //Los canarios de diccionario son del inglés: aquí se lee aunque la instalación no lo ofrezca.
        $withEnglish = Dictionaries::build($src, ['en']);
        $withoutEnglish = $withEnglish;
        $withoutEnglish['langs']['allowed'] = ['es'];
        $withoutEnglish['entries'] = array_values(array_filter($withoutEnglish['entries'], fn(array $item): bool => $item['lang'] !== 'en'));
        $offCanaries = AtlasChecks::textCanaries($real['requests'], $withoutEnglish, $real['js'], $src);
        $offNotes = array_filter($offCanaries['notApplicable'], fn(string $item): bool => str_contains($item, 'no ofrece el idioma «en»'));
        $check($offCanaries['failures'] === [] && count($offNotes) === count(AtlasChecks::CANARY_TEXT_ENTRIES), 'e1b sin el inglés entre los idiomas, sus canarios no aplican y se dice', $show($offCanaries));
        $withoutEnglish['langs']['allowed'] = [];
        $check(count(AtlasChecks::textCanaries($real['requests'], $withoutEnglish, $real['js'], $src)['failures']) === count(AtlasChecks::CANARY_TEXT_ENTRIES), 'e1c DISCRIMINANTE: sin la lista de idiomas, los canarios se buscan y caen');
        $broken = $real['requests'];
        $broken['requests'] = array_values(array_filter($broken['requests'], fn(array $item): bool => $item['symbol'] !== AtlasChecks::CANARY_TEXT_REQUESTS[TextIndex::WRAPPER]['symbol']));
        $brokenDictionaries = $withEnglish;
        $brokenDictionaries['entries'] = array_values(array_filter($brokenDictionaries['entries'], fn(array $item): bool => $item['file'] !== AtlasChecks::CANARY_TEXT_ENTRIES[Dictionaries::SOURCE_MODULE]['file']));
        $brokenCanaries = AtlasChecks::textCanaries($broken, $brokenDictionaries, $real['js'], $src);
        $check(count($brokenCanaries['failures']) === 2, 'e2 DISCRIMINANTE: sin la petición del canario de envoltorio y sin el diccionario del de módulo, caen esos dos', $show($brokenCanaries['failures']));
        $checks = Atlas::textChecks(false, null, 'b.json');
        $noBaseline = Atlas::textChecks(true, null, 'b.json');
        $check($checks['failures'] === [], 'e3 la parte de R5 de la 74 sobre el árbol: sin fallos', $show($checks));
        $check(count($noBaseline['failures']) === 1 && str_contains($noBaseline['failures'][0], 'b.json'), 'e3b DISCRIMINANTE: con trinquete y sin línea base que leer, falla', $show($noBaseline['failures']));
        $check(Atlas::textMarkFailures() === [], 'e4 la parte de R5 de la 78 sobre el árbol: sin fallos');
        $marks = (array) $real['requests']['marks'];
        $spanishOnly = array_values(array_filter($withEnglish['entries'], fn(array $item): bool => $item['lang'] !== 'en'));
        $check(Atlas::textMarkFailuresOf($marks, $withEnglish['entries']) === [] && Atlas::textMarkFailuresOf($marks, $spanishOnly) !== [], 'e4b DISCRIMINANTE: hay marcas cuyo grupo solo tiene texto en inglés; por eso la 78 mira también los idiomas que no se ofrecen');
        $inEnglish = ['dictionaries' => $withEnglish, 'allowed' => $withEnglish['langs']['allowed']] + $real;
        $cropper = $one(Atlas::textOrigin('Agregar imagen', null, null, null, $inEnglish), 'cropper', 'Agregar imagen');
        $check($cropper !== null && $cropper['status'] === 'pedida' && $cropper['entries']['php'] !== [] && $cropper['entries']['js'] !== [] && ($cropper['resolves']['en']['js']['from'] ?? null) === 'JS, idioma', 'e5 text_origin de «Agregar imagen»: cropper, pedida, con su entrada de PHP y la del JS (que manda en el navegador)', $show($cropper['resolves'] ?? null));
        $month = $one(Atlas::textOrigin(null, 'calendar', 'Enero', 'en', $inEnglish), 'calendar', 'Enero');
        $check(($month['resolves']['en']['php']['value'] ?? null) === 'January' && str_starts_with((string) ($month['resolves']['en']['php']['at'] ?? ''), 'app/lang/en.php:') && in_array('app/core/AppHelpers.php', array_map(fn(array $item): string => explode(':', $item['at'])[0], $month['requests']['php']['items'] ?? []), true), 'e6 text_origin de calendar › Enero en en: January, de app/lang/en.php, pedida en AppHelpers.php', $show($month));
        $check(preg_match('/^app\/core\/Config\.php:\d+$/', (string) ($real['lookup']['php']['at'] ?? '')) === 1 && preg_match('/^statics\/core\/js\/configurations\.js:\d+$/', (string) ($real['lookup']['js']['at'] ?? '')) === 1, 'e7 las dos caídas citan su archivo:línea', $show($real['lookup']));

        echoTerminal("\e[36m[f] El MCP\e[39m");
        $call = function (array $arguments): array {
            $response = DevServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'text_origin', 'arguments' => $arguments]]);
            return is_array($response) ? $response : [];
        };
        $ok = $call(['group' => 'calendar', 'key' => 'Enero']);
        $data = json_decode((string) ($ok['result']['content'][0]['text'] ?? ''), true);
        $check(($ok['result']['isError'] ?? null) === false && ($data['results'][0]['key'] ?? null) === 'Enero', 'f1 text_origin por el MCP: calendar › Enero');
        $check(($call([])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && ($call(['text' => 'x', 'group' => 'y'])['error']['code'] ?? null) === DevServer::INVALID_PARAMS && ($call(['key' => 'x'])['error']['code'] ?? null) === DevServer::INVALID_PARAMS, 'f2 sin argumentos, con texto y grupo, o con clave sin grupo: -32602');
        $check(($call(['text' => 'zz-texto-que-no-esta-en-ningun-diccionario'])['result']['isError'] ?? null) === true, 'f3 un texto que no está: isError');

        echoTerminal("\e[36m[g] El Markdown de los textos\e[39m");
        $code = "<?php\nnamespace Zz\\M;\n\nclass Page {\n    public function show(): string {\n        return __('zz-g', 'Hola') . __('zz-h', 'Con HTML');\n    }\n}\n";
        if (!mkdir($root . '/app', 0777, true) || file_put_contents($root . '/app/Page.php', $code) === false) {
            throw new \RuntimeException("no se pudo preparar {$root}");
        }
        $graph = (new AtlasStore($root . '/app', $root))->graph();
        $corpusSources = $sources;
        $corpusSources['requests'] = TextIndex::build($graph, $root);
        $pages = (new AtlasMarkdown($graph, [], [], null, null, null, [], [], $corpusSources))->pages();
        $groupPage = $pages[AtlasMarkdown::textPage('zz-h')] ?? '';
        $check(str_contains($groupPage, '&lt;script&gt;') && !str_contains($groupPage, '<script>'), 'g1 DISCRIMINANTE: el HTML de un diccionario sale escapado', mb_substr($groupPage, 0, 400));
        $typePage = $pages['types/Zz/M/Page.md'] ?? '';
        $check(str_contains($typePage, '**Pide textos** (2)') && str_contains($typePage, '](../../../texts/zz-g.md)'), 'g2 la página del tipo enlaza los grupos que pide su método', mb_substr($typePage, -600));
        $check(isset($pages[AtlasMarkdown::TEXTS_INDEX]) && str_contains($pages[AtlasMarkdown::TEXTS_INDEX], '(texts/zz-g.md)') && str_contains($pages[AtlasMarkdown::README] ?? '', AtlasMarkdown::TEXTS_INDEX), 'g3 el índice de textos y su enlace desde el README');
        $check(str_contains($pages[AtlasMarkdown::textPage('zz-g')] ?? '', '| `Sola` | nadie con su grupo |') && str_contains($pages[AtlasMarkdown::textPage('zz-g')] ?? '', '## Huérfanas (2)') && str_contains($pages[AtlasMarkdown::textPage('zz-g')] ?? '', "- `Sola`"), 'g4 la página del grupo: las huérfanas (Sola y Adiós: el corpus no las pide) en su tabla y en su sección', mb_substr($pages[AtlasMarkdown::textPage('zz-g')] ?? '', 0, 600));
        $check(!isset((new AtlasMarkdown($graph))->pages()[AtlasMarkdown::TEXTS_INDEX]), 'g5 sin fuentes de textos, sin páginas de textos');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
    }
    $check(!file_exists($root), 'z1 el temporal ya no existe', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R5 (ADR 0091): text_origin (búsqueda, caídas de PHP y del JS, huérfanas, sin traducir, punto de cambio), el cotejo de textos de la 74 con sus canarios y su trinquete, las marcas de texto de la 78 y el Markdown de los grupos.')->setEffects([CliActions::EFFECT_FILES])->register();
