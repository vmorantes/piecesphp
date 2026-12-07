<?php

//Lo que manda cada petición del JS de src/app contra lo que exige el servidor de su ruta (require_keys, Parameter obligatorio).
//Canario sintético, el árbol de hoy y la forma del fallo de user-problem-list.js, reproducida en memoria.
//@areas nucleo

use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\CliActions;
use Terminal\JsRequestFields;

CliActions::make('unit-tests:core/js-request-fields', function ($args) {

    echoTerminal("\e[33m[TEST:js-request-fields] Lo que manda cada petición del JS contra lo que exige su servidor\e[39m");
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
    $has = static fn (array $failures, string $needle): bool => count(array_filter($failures, static fn (string $line): bool => str_contains($line, $needle))) > 0;

    $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $routes = is_array(get_routes()) ? get_routes() : [];
    $declared = JsRequestFields::loadDeclaredJs($root);
    $script = 'src/app/classes/PiecesPHP/UserSystem/Statics/js/user-problem-list.js';

    echoTerminal('[1] El canario sintético y el árbol de hoy');
    $check(JsRequestFields::canaryJs() === null, '1a el canario sintético ve URL, cuerpo y exigencias', (string) JsRequestFields::canaryJs());
    $check($declared !== null, '1b el archivo de excepciones se lee y trae sus secciones: ' . JsRequestFields::DECLARED_RELATIVE_PATH);
    $census = JsRequestFields::censusJs($root);
    $today = JsRequestFields::compareJs($census['requests'], $declared ?? [], $routes);
    $stats = $today['stats'];
    echoTerminal("   universo: {$census['files']} archivos JS · {$stats['requests']} peticiones · {$stats['urlResolved']} con su ruta resuelta · {$stats['crossed']} cruzadas ({$stats['pairs']} pares) · {$stats['out']} fuera · {$stats['mismatches']} desajustes (declarados incluidos)");
    foreach ($today['outReasons'] as $reason => $count) {
        echoTerminal("   fuera · {$count} · {$reason}");
    }
    if (TerminalData::instance()->getArgument('list', 'no') === 'yes') {
        foreach ($today['crossed'] as $line) {
            echoTerminal("   cruzada · {$line}");
        }
        foreach ($today['readsOnly'] as $line) {
            echoTerminal("   solo lecturas (informa, no cae) · {$line}");
        }
        foreach ($today['failures'] as $line) {
            echoTerminal("   · {$line}");
        }
    }
    $check($today['failures'] === [], '1c el árbol de hoy no tiene nada sin declarar (' . count($today['failures']) . ')', implode(' | ', array_slice($today['failures'], 0, 5)));
    $check($census['files'] > 50 && $stats['requests'] > 50 && $stats['crossed'] > 5, '1d el universo no está vacío', (string) json_encode($stats));
    echoTerminal(' ');

    echoTerminal('[2] La forma del fallo de la v8.0.0: el paso 3 de user-problem-list.js sin «username»');
    $original = is_file($root . '/' . $script) ? (string) file_get_contents($root . '/' . $script) : '';
    //El paso 3 manda su petición con la URL de `data-create-password-code` (la pinta problems-list.php).
    $broken = (string) preg_replace('/^[ \t]*formData\.set\("username", passwordUsername\(\)\)\R(?=(?:[^\n]*\n){0,4}[^\n]*data-create-password-code)/m', '', $original, 1);
    $check($broken !== $original, '2a la copia en memoria pierde el set de «username» del paso 3');
    $mutated = JsRequestFields::compareJs(JsRequestFields::censusJs($root, [$script => $broken])['requests'], $declared ?? [], $routes);
    $check($has($mutated['failures'], 'no manda `username` y `users-new-password-create-code` lo exige'), '2b cae nombrando la ruta y el campo', implode(' | ', $mutated['failures']));
    $check(count($mutated['failures']) === 1, '2c y solo por él', implode(' | ', $mutated['failures']));
    $check((string) file_get_contents($root . '/' . $script) === $original, '2d el archivo real no se tocó');
    echoTerminal(' ');

    echoTerminal('[2bis] El user-problem-list.js real de antes del arreglo (107bf8ce7^)');
    $before = is_dir($root . '/.git') ? shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg('107bf8ce7^:' . $script) . ' 2>/dev/null') : null;
    if (!is_string($before) || !str_contains($before, 'postRequest')) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m 2e-2g: sin .git o sin el commit 107bf8ce7 no hay JS de antes que leer.");
    } else {
        $old = JsRequestFields::compareJs(JsRequestFields::censusJs($root, [$script => $before])['requests'], $declared ?? [], $routes);
        $check($has($old['failures'], 'no manda `username` y `users-new-password-verify-code` lo exige'), '2e cae por «username» en el paso 2', implode(' | ', $old['failures']));
        $check($has($old['failures'], 'no manda `username` y `users-new-password-create-code` lo exige'), '2f cae por «username» en el paso 3', implode(' | ', $old['failures']));
        $check(count(array_filter($old['failures'], static fn (string $line): bool => str_contains($line, 'no manda'))) === 2, '2g y no inventa otro campo que falte', implode(' | ', $old['failures']));
    }
    echoTerminal(' ');

    echoTerminal('[3] Las declaraciones: una que sobra cae, y quitar una de «fuera» también');
    if ($declared !== null && count($declared['fuera']) > 0) {
        $extra = $declared;
        $extra['fuera']['src/app/zz-no-existe.js#1'] = 'prueba';
        $check($has(JsRequestFields::compareJs($census['requests'], $extra, $routes)['failures'], '`src/app/zz-no-existe.js#1` ya no casa'), '3a una petición fuera que no existe cae');
        $without = $declared;
        $outKey = (string) array_key_first($without['fuera']);
        unset($without['fuera'][$outKey]);
        $check($has(JsRequestFields::compareJs($census['requests'], $without, $routes)['failures'], "declara `{$outKey}` en `fuera`"), '3b sin la declaración de una petición fuera cae');
        $extra = $declared;
        $extra['desajustes']['zz → zz'] = ['zz_sobra' => 'prueba'];
        $check($has(JsRequestFields::compareJs($census['requests'], $extra, $routes)['failures'], '`zz_sobra` ya no casa con nada'), '3c un desajuste declarado que no casa con nada cae');
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Lo que manda cada petición del JS de src/app contra lo que exige el servidor de su ruta; cae con el user-problem-list.js de la v8.0.0.')->setEffects([CliActions::EFFECT_NONE])->register();
