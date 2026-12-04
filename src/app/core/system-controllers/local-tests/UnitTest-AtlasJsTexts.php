<?php

//El mapa del código, R5 (ADR 0091): los textos del JS. Peticiones a _i18n() y diccionarios del árbol, por clave; un src
//de juguete en el temporal para lo que el árbol no tiene, el NO APLICA, el tope de tiempo y la validación del JSON.
//@areas nucleo

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\JsTexts;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-js-texts', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasJsTexts] Los textos del JS: _i18n(), diccionarios, NO APLICA y tope de tiempo\e[39m");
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
    $find = fn(array $list, array $where): array => array_values(array_filter($list, function (array $item) use ($where): bool {
        foreach ($where as $field => $value) {
            if (($item[$field] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }));

    $typescript = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/node_modules/typescript';
    $tmp = sys_get_temp_dir() . '/pcsphp-atlas-js-texts-' . bin2hex(random_bytes(6));
    $write = function (string $path, string $content) use ($tmp): void {
        $full = $tmp . '/' . $path;
        if ((!is_dir(dirname($full)) && !mkdir(dirname($full), 0777, true)) || file_put_contents($full, $content) === false) {
            throw new \RuntimeException("no se pudo escribir el src de prueba: {$full}");
        }
    };

    try {
        echoTerminal("\e[36m[a] El árbol: universo y peticiones por precisión\e[39m");
        $tree = JsTexts::scan();
        if ($tree['status'] === JsTexts::STATUS_NOT_APPLICABLE) {
            echoTerminal("   \e[33m[NO APLICA]\e[39m {$tree['reason']}");
        } else {
            $check($tree['status'] === JsTexts::STATUS_APPLIES, 'a1 el escáner aplica sobre el árbol', $show($tree['reason']));
            $files = $tree['universe']['files'];
            $excluded = array_column($tree['universe']['excluded'], 'reason', 'file');
            $check($tree['universe']['count'] > 0 && in_array('statics/core/js/configurations.js', $files, true) && in_array('app/classes/News/Statics/js/news/delete-config.js', $files, true), "a2 universo: {$tree['universe']['count']} archivos, con configurations.js y los de los módulos");
            $check(array_filter($files, fn(string $file): bool => str_ends_with($file, '.min.js')) === [] && isset($excluded['statics/core/js/configurations.min.js']), 'a3 ningún *.min.js en el universo; configurations.min.js, excluido con su motivo');
            $check(!in_array('statics/core/js/helpers-lib/UtilPieces.js', $files, true) && str_contains($excluded['statics/core/js/helpers-lib/UtilPieces.js'] ?? '', 'ts-vendor'), 'a4 UtilPieces.js, compilado por ts-vendor, fuera del universo', $show($excluded['statics/core/js/helpers-lib/UtilPieces.js'] ?? null));
            $total = array_sum($tree['counts']['requests']);
            $check($total === count($tree['requests']) && $total > 0, "a5 las cuentas por precisión suman las {$total} peticiones", $show($tree['counts']['requests']));

            $literal = $find($tree['requests'], ['file' => 'statics/core/js/helpers.js', 'group' => 'confirmAction', 'key' => 'Aceptar']);
            $check($literal !== [] && $literal[0]['precision'] === JsTexts::EXACT && $literal[0]['groupVia'] === 'literal', 'a6 exacta, grupo literal: helpers.js confirmAction «Aceptar»', $show($literal));
            $variable = $find($tree['requests'], ['file' => 'app/classes/News/Statics/js/news/delete-config.js', 'group' => 'appNewsLang', 'key' => 'Confirmación']);
            $check($variable !== [] && $variable[0]['precision'] === JsTexts::EXACT && $variable[0]['groupVia'] === 'variable' && str_starts_with((string) $variable[0]['groupAt'], 'app/classes/News/Statics/js/news/delete-config.js:'), 'a7 exacta, grupo por variable: news/delete-config.js appNewsLang «Confirmación», con el sitio de la variable', $show($variable));
            $wrapped = $find($tree['requests'], ['file' => 'statics/core/js/helpers-lib/confirmAction.js', 'key' => '¿Está seguro de realizar esta acción?']);
            $check($wrapped !== [] && $wrapped[0]['precision'] === JsTexts::WRAPPER && $wrapped[0]['group'] === 'confirmAction' && str_starts_with((string) $wrapped[0]['wrapperAt'], 'statics/core/js/helpers-lib/confirmAction.js:') && $wrapped[0]['wrapperAt'] !== 'statics/core/js/helpers-lib/confirmAction.js:' . $wrapped[0]['line'], 'a8 por envoltorio: confirmAction.js text(«¿Está seguro…?»), en la llamada y con el _i18n del envoltorio', $show($wrapped));
            $keyDynamic = $find($tree['requests'], ['file' => 'statics/core/own-plugins/RichEditorAdapterComponent.js', 'group' => 'filemanager-lang', 'key' => null]);
            $check($keyDynamic !== [] && $keyDynamic[0]['precision'] === JsTexts::KEY_DYNAMIC && is_string($keyDynamic[0]['reason']), 'a9 clave dinámica: RichEditorAdapterComponent.js filemanager-lang, con su motivo', $show($keyDynamic));
            $dynamic = $find($tree['requests'], ['file' => 'statics/core/js/configurations.js', 'precision' => JsTexts::DYNAMIC]);
            $check($dynamic !== [] && $dynamic[0]['group'] === null && $dynamic[0]['key'] === null && str_contains((string) $dynamic[0]['reason'], 'langGroup'), 'a10 dinámica: la traducción por lang-group de configurations.js, con su motivo', $show($dynamic));
            $typeofs = array_filter($tree['notSeen'], fn(array $item): bool => $item['file'] === 'statics/core/js/helpers.js' && $item['what'] === 'petición');
            $check($typeofs === [], 'a11 «typeof _i18n == \'function\'» no cuenta como petición no vista', $show(array_values($typeofs)));

            echoTerminal("\e[36m[b] El árbol: diccionarios por forma\e[39m");
            $static = $find($tree['entries'], ['form' => JsTexts::FORM_STATIC, 'lang' => 'es', 'group' => 'lang', 'key' => 'es']);
            $check($static !== [] && $static[0]['value'] === 'Español' && $static[0]['file'] === 'statics/core/js/translations/es.js' && $static[0]['via'] === 'PCSPHP_TRANSLATIONS_ES', 'b1 translations: es.js lang.es = «Español»', $show($static));
            $loop = $find($tree['entries'], ['form' => JsTexts::FORM_LOOP, 'lang' => 'en', 'group' => 'appNewsLang', 'key' => 'Sí', 'file' => 'app/classes/News/Statics/js/news/delete-config.js']);
            $check($loop !== [] && $loop[0]['value'] === 'Yes', 'b2 registro por bucle: News appNewsLang en «Sí» = «Yes», con el grupo sacado de la llamada', $show($loop));
            $identity = $find($tree['entries'], ['form' => JsTexts::FORM_LOOP, 'lang' => 'es', 'group' => 'appNewsLang', 'key' => 'Sí', 'file' => 'app/classes/News/Statics/js/news/delete-config.js']);
            $check($identity !== [] && $identity[0]['value'] === 'Sí', 'b3 registro por bucle con valor = clave: el español sale de las claves del inglés', $show($identity));
            $assign = $find($tree['entries'], ['form' => JsTexts::FORM_ASSIGN, 'lang' => 'en', 'group' => 'semantic_form', 'key' => 'prompt']);
            $check($assign !== [] && $assign[0]['value'] === null && $assign[0]['file'] === 'statics/core/js/configurations.js', 'b4 asignación: configurations.js messages.en.semantic_form.prompt (un objeto: sin valor)', $show($assign));
            $server = $find($tree['serverGroups'], ['file' => 'statics/core/js/configurations.js', 'group' => 'global']);
            $check($server !== [] && $server[0]['precision'] === JsTexts::EXACT, 'b5 grupos pedidos al servidor: configurations.js [\'global\', \'general\']', $show($server));
            $duplicate = $find($tree['duplicates'], ['lang' => 'es', 'group' => 'appNewsLang', 'key' => 'Confirmación']);
            $check($duplicate !== [] && count($duplicate[0]['sites']) >= 2, 'b6 clave repetida listada: appNewsLang «Confirmación» en las dos delete-config de News', $show($duplicate));
            $check($find($tree['notSeen'], ['file' => 'statics/core/js/configurations.js', 'what' => 'diccionario']) !== [], 'b7 lo que el servidor registra en ejecución (configurations.js) va a «no visto» con su motivo');
        }

        echoTerminal("\e[36m[c] Un src de juguete: lo que el árbol no tiene\e[39m");
        $write('statics/core/js/zz-fixture.js', implode("\n", [
            "var zzGroup = 'zzGrupo'",
            "var zzMutable = 'a'",
            "zzMutable = 'b'",
            'function zzRun(dynamicGroup) {',
            "\t_i18n('zzLiteral', 'Hola')",
            "\t_i18n(zzGroup, 'Adiós')",
            "\t_i18n(zzMutable, 'Reasignada')",
            "\t_i18n(dynamicGroup, 'Sin llamadas')",
            "\tconst t = (text) => _i18n('zzWrap', text)",
            "\tt('Envuelto')",
            '}',
            'function zzRegister(name) {',
            "\tlet en = { 'Hola': 'Hello' }",
            "\tfor (let i in en) { pcsphpGlobals.messages.en[name][i] = en[i] }",
            '}',
            "zzRegister('zzDic')",
            "pcsphpGlobals.messages.fr.zzAsignado = { 'Clave': 'Valeur' }",
            '',
        ]));
        $write('statics/core/js/translations/zz.js', "var PCSPHP_TRANSLATIONS_ZZ = { zzG: { 'k': 'v' } }\n");
        $write('statics/core/js/zz-compiled.js', "_i18n('zzCompilado', 'No')\n");
        $write('statics/core/ts/zz-compiled.ts', "_i18n('zzCompilado', 'No')\n");
        $write('statics/core/own-plugins/zz.min.js', "_i18n('zzMin', 'No')\n");
        $fixture = JsTexts::scan($tmp, 'node', $typescript);
        if ($fixture['status'] === JsTexts::STATUS_NOT_APPLICABLE) {
            echoTerminal("   \e[33m[NO APLICA]\e[39m {$fixture['reason']}");
        } else {
            $toy = fn(string $key): array => $find($fixture['requests'], ['key' => $key]);
            $check(($toy('Hola')[0]['precision'] ?? null) === JsTexts::EXACT && ($toy('Adiós')[0]['group'] ?? null) === 'zzGrupo', 'c1 exacta por literal y por variable de un solo valor', $show([$toy('Hola'), $toy('Adiós')]));
            $check(($toy('Reasignada')[0]['precision'] ?? null) === JsTexts::GROUP_DYNAMIC && str_contains((string) ($toy('Reasignada')[0]['reason'] ?? ''), 'reasignada'), 'c2 DISCRIMINANTE: una variable reasignada a otro literal da grupo dinámico, no el primer valor', $show($toy('Reasignada')));
            $check(($toy('Sin llamadas')[0]['precision'] ?? null) === JsTexts::GROUP_DYNAMIC, 'c3 grupo dinámico: un parámetro sin llamadas en el archivo', $show($toy('Sin llamadas')));
            $check(($toy('Envuelto')[0]['precision'] ?? null) === JsTexts::WRAPPER && ($toy('Envuelto')[0]['line'] ?? null) === 10 && ($toy('Envuelto')[0]['wrapperAt'] ?? null) === 'statics/core/js/zz-fixture.js:9', 'c4 por envoltorio: la petición está en la llamada a t() y apunta al _i18n', $show($toy('Envuelto')));
            $check($find($fixture['entries'], ['lang' => 'en', 'group' => 'zzDic', 'key' => 'Hola', 'value' => 'Hello']) !== [], 'c5 bucle con el grupo de un parámetro resuelto por su llamada', $show($fixture['entries']));
            $check($find($fixture['entries'], ['lang' => 'fr', 'group' => 'zzAsignado', 'key' => 'Clave', 'value' => 'Valeur', 'form' => JsTexts::FORM_ASSIGN]) !== [], 'c6 asignación de un grupo con objeto literal');
            $check($find($fixture['entries'], ['lang' => 'zz', 'group' => 'zzG', 'key' => 'k', 'form' => JsTexts::FORM_STATIC]) !== [], 'c7 translations/zz.js: el idioma sale del nombre de la variable');
            $check($find($fixture['requests'], ['group' => 'zzCompilado']) === [] && $find($fixture['requests'], ['group' => 'zzMin']) === [], 'c8 DISCRIMINANTE: el .js con su .ts de ts-vendor y el *.min.js no se leen', $show($fixture['universe']));
        }

        echoTerminal("\e[36m[g] Las raíces: una sola fuente, JsTexts::ROOTS, que el escáner recibe por argv\e[39m");
        $write('zz-otra-raiz/zz.js', "_i18n('zzOtraRaiz', 'Sí')\n");
        $otherRoot = JsTexts::scan($tmp, 'node', $typescript, JsTexts::TIMEOUT, null, ['zz-otra-raiz']);
        if ($otherRoot['status'] === JsTexts::STATUS_NOT_APPLICABLE && !str_contains((string) $otherRoot['reason'], 'raíces')) {
            echoTerminal("   \e[33m[NO APLICA]\e[39m {$otherRoot['reason']}");
        } else {
            $byDefault = JsTexts::scan($tmp, 'node', $typescript);
            $check($otherRoot['universe']['files'] === ['zz-otra-raiz/zz.js'] && $find($otherRoot['requests'], ['group' => 'zzOtraRaiz', 'key' => 'Sí']) !== [] && !in_array('zz-otra-raiz/zz.js', $byDefault['universe']['files'], true) && in_array('statics/core/js/zz-fixture.js', $byDefault['universe']['files'], true),
                'g1 DISCRIMINANTE: la raíz pasada por argv es el universo entero; con JsTexts::ROOTS no se ve y sí lo de statics/core/js', $show([$otherRoot['universe'], $byDefault['universe']['files']]));
            $noRoots = JsTexts::scan($tmp, 'node', $typescript, JsTexts::TIMEOUT, null, []);
            $check($noRoots['status'] === JsTexts::STATUS_NOT_APPLICABLE && str_contains((string) $noRoots['reason'], 'sin raíces') && $noRoots['requests'] === [],
                'g2 DISCRIMINANTE: sin raíces el escáner no inventa las suyas: NO APLICA con su motivo', $show([$noRoots['status'], $noRoots['reason']]));
        }

        echoTerminal("\e[36m[d] NO APLICA, sin excepción\e[39m");
        $noNode = JsTexts::scan($tmp, $tmp . '/zz-no-existe/node');
        $check($noNode['status'] === JsTexts::STATUS_NOT_APPLICABLE && str_contains((string) $noNode['reason'], 'Node.js') && $noNode['requests'] === [], 'd1 un node que no existe (por ruta): NO APLICA con su motivo', $show($noNode['reason']));
        $noPath = JsTexts::scan($tmp, 'zz-no-existe-node-' . bin2hex(random_bytes(3)));
        $check($noPath['status'] === JsTexts::STATUS_NOT_APPLICABLE && str_contains((string) $noPath['reason'], 'Node.js'), 'd2 un node que no está en el PATH: NO APLICA', $show($noPath['reason']));
        $noTs = JsTexts::scan($tmp, 'node', $tmp . '/zz-no-hay-typescript');
        $check($noTs['status'] === JsTexts::STATUS_NOT_APPLICABLE && str_contains((string) $noTs['reason'], 'no hay typescript'), 'd3 sin typescript en node_modules: NO APLICA', $show($noTs['reason']));
        $write('zz-ts-roto/package.json', '{"name":"typescript","main":"no-existe.js"}');
        $brokenTs = JsTexts::scan($tmp, 'node', $tmp . '/zz-ts-roto');
        $check($brokenTs['status'] === JsTexts::STATUS_NOT_APPLICABLE && str_contains((string) $brokenTs['reason'], 'no se pudo cargar typescript'), 'd4 un typescript que no carga: NO APLICA desde el escáner', $show($brokenTs['reason']));

        echoTerminal("\e[36m[e] El tope de tiempo y la validación del JSON\e[39m");
        $write('zz-lento.cjs', "setTimeout(() => process.stdout.write('{}'), 8000)\n");
        $start = microtime(true);
        $slow = JsTexts::scan($tmp, 'node', $typescript, 1.0, $tmp . '/zz-lento.cjs');
        $elapsed = microtime(true) - $start;
        $check($slow['status'] === JsTexts::STATUS_ERROR && str_contains((string) $slow['reason'], 'tope') && $elapsed < 4.0, 'e1 DISCRIMINANTE: un escáner que no termina se mata al pasar el tope (' . round($elapsed, 2) . ' s)', $show($slow['reason']));
        $write('zz-basura.cjs', "process.stdout.write('esto no es JSON')\n");
        $garbage = JsTexts::scan($tmp, 'node', $typescript, 10.0, $tmp . '/zz-basura.cjs');
        $check($garbage['status'] === JsTexts::STATUS_ERROR && str_contains((string) $garbage['reason'], 'JSON'), 'e2 una salida que no es JSON: error, no «todo bien»', $show($garbage['reason']));
        $lie = ['status' => 'aplica', 'universe' => ['files' => [], 'excluded' => []], 'requests' => [['file' => 'a.js', 'line' => 1, 'group' => null, 'key' => 'x', 'precision' => 'exacta']], 'entries' => [], 'duplicates' => [], 'serverGroups' => [], 'notSeen' => [], 'versions' => [], 'ms' => 1];
        $write('zz-miente.cjs', 'process.stdout.write(' . json_encode(json_encode($lie)) . ")\n");
        $lying = JsTexts::scan($tmp, 'node', $typescript, 10.0, $tmp . '/zz-miente.cjs');
        $check($lying['status'] === JsTexts::STATUS_ERROR && str_contains((string) $lying['reason'], 'precisión'), 'e3 DISCRIMINANTE: una petición «exacta» sin grupo no pasa la validación', $show($lying['reason']));
        $write('zz-falla.cjs', "process.stderr.write('roto'); process.exit(3)\n");
        $crash = JsTexts::scan($tmp, 'node', $typescript, 10.0, $tmp . '/zz-falla.cjs');
        $check($crash['status'] === JsTexts::STATUS_ERROR && str_contains((string) $crash['reason'], 'salió con 3'), 'e4 un escáner que sale con error: error con su código', $show($crash['reason']));

        //R5: Atlas::jsTexts() no guarda un escaneo que no aplica, y su huella mira las raíces enteras.
        Atlas::reset();
        $path = getenv('PATH');
        //RETORNO-IGNORADO: quitar el PATH del propio proceso de la suite; si no se quita, la prueba siguiente lo delata.
        putenv('PATH=');
        try {
            $without = Atlas::jsTexts();
        } finally {
            //RETORNO-IGNORADO: devolver el PATH del propio proceso; las pruebas con node que siguen lo comprueban.
            putenv('PATH=' . (is_string($path) ? $path : ''));
        }
        $withNode = Atlas::jsTexts();
        $check($without['status'] === JsTexts::STATUS_NOT_APPLICABLE && $withNode['status'] === JsTexts::STATUS_APPLIES, 'f1 DISCRIMINANTE: sin node en el PATH no aplica; con node de vuelta, el siguiente jsTexts() vuelve a escanear (no se queda con el NO APLICA)', $show([$without['reason'], $withNode['status']]));
        $fingerprint = new \ReflectionMethod(Atlas::class, 'jsFingerprint');
        $src = $tmp . '/zz-src';
        foreach (['statics/core/js', 'statics/core/own-plugins', 'app/classes/Zz'] as $directory) {
            if (!is_dir("{$src}/{$directory}") && !mkdir("{$src}/{$directory}", 0777, true)) {
                throw new \RuntimeException("no se pudo crear {$src}/{$directory}");
            }
        }
        $write('zz-src/statics/core/js/a.js', "_i18n('zz', 'a')\n");
        $seen = ['status' => JsTexts::STATUS_APPLIES, 'universe' => ['files' => ['statics/core/js/a.js']]];
        $before = $fingerprint->invoke(null, $seen, $src);
        if (!mkdir("{$src}/app/classes/Zz/Statics/js", 0777, true)) {
            throw new \RuntimeException('no se pudo crear el módulo nuevo');
        }
        $check($fingerprint->invoke(null, $seen, $src) !== $before, 'f2 DISCRIMINANTE: un módulo nuevo con su Statics/js (sin archivos vistos) cambia la huella', $before);
        Atlas::reset();
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        if (is_dir($tmp)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                //RETORNO-IGNORADO: limpieza del temporal propio; lo que quede lo dice la línea siguiente.
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            //RETORNO-IGNORADO: limpieza del temporal propio; z1, la línea siguiente, comprueba que ya no existe.
            rmdir($tmp);
        }
        $check(!is_dir($tmp), 'z1 el temporal de la suite queda borrado');
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R5 (ADR 0091): los textos del JS (_i18n y diccionarios) por precisión, el NO APLICA sin node o sin typescript, el tope de tiempo y la validación del JSON del escáner.')->setEffects([CliActions::EFFECT_FILES])->register();
