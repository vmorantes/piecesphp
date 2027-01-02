<?php

//gates con un argumento que no conoce no corre ninguna suite (H846) y su ayuda tampoco (H830 f). Las órdenes de verdad van
//siempre con un only= que no casa con ninguna suite, o con areas: si la guarda faltara, gates saldría con 1 sin correr nada.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Shell;
use Terminal\Tasks\GatesTask;

CliActions::make('unit-tests:core/gates-arguments', function ($args) {

    echoTerminal("\e[33m[TEST:GatesArguments] gates rechaza lo que no conoce, y su ayuda no corre nada\e[39m");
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
    $balance = function () use (&$passed, &$failed): array {
        $total = $passed + $failed;
        echoTerminal(' ');
        echoTerminal($failed === 0
            ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];
    };
    $show = fn(array $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

    echoTerminal('[a] La decisión: GatesTask::unknownArguments(), pura');
    foreach ([
        'a1 sin argumentos (bin/verify entera)' => [],
        'a2 changed-since=<commit> (bin/verify parcial)' => ['changed-since' => 'abc'],
        'a3 areas changed-since= unchanged= (bin/navegador)' => ['areas' => true, 'changed-since' => 'abc', 'unchanged' => '/zz.json'],
        'a4 only= con with=external' => ['only' => 'core/zz', 'with' => 'external'],
        'a5 leftovers=rebase motivo=' => ['leftovers' => 'rebase', 'motivo' => 'zz'],
        'a6 help, --help y -h' => ['help' => true, '--help' => true, '-h' => true],
    ] as $name => $arguments) {
        $unknown = GatesTask::unknownArguments($arguments);
        $check($unknown === [], "{$name}: lo conoce", $show($unknown));
    }
    $unknown = GatesTask::unknownArguments(['only' => 'zz', '--only' => 'zz', 'core/zz' => true, 'olny' => 'zz', '' => true, 7 => true, 'Areas' => true]);
    $check($unknown === ['--only', 'core/zz', 'olny', '', '7', 'Areas'], 'a7 DISCRIMINANTE: con guiones, suelto, mal escrito, vacío, un número o en mayúsculas: no lo conoce, y dice cuáles', $show($unknown));

    foreach ([
        'a8 sin argumentos' => [],
        'a9 changed-since=<commit>' => ['changed-since' => 'abc'],
        'a10 areas, sin valor, con changed-since= y unchanged=' => ['areas' => true, 'changed-since' => 'abc', 'unchanged' => '/zz.json'],
        'a11 only= con with=external' => ['only' => 'core/zz', 'with' => 'external'],
        'a12 leftovers=rebase motivo=' => ['leftovers' => 'rebase', 'motivo' => 'zz'],
        'a13 leftovers=rebase sin motivo: lo pide la propia reescritura' => ['leftovers' => 'rebase'],
        'a14 areas sin commit: lo pide areas' => ['areas' => true],
        'a22 lanes=yes, solo y con lo demás' => ['lanes' => 'yes', 'only' => 'core/zz', 'with' => 'external'],
    ] as $name => $arguments) {
        $problems = GatesTask::invalidValues($arguments);
        $check($problems === [], "{$name}: valores buenos", $show($problems));
    }
    foreach ([
        'a15 only' => ['only', [['only' => ''], ['only' => '  '], ['only' => true]]],
        'a16 changed-since' => ['changed-since', [['changed-since' => ''], ['changed-since' => ' '], ['changed-since' => true], ['areas' => true, 'changed-since' => '']]],
        'a21 unchanged con areas' => ['unchanged', [['areas' => true, 'changed-since' => 'abc', 'unchanged' => ''], ['areas' => true, 'changed-since' => 'abc', 'unchanged' => true]]],
        'a17 with' => ['with', [['with' => ''], ['with' => true], ['with' => 'extrenal'], ['with' => 'External']]],
        'a18 leftovers' => ['leftovers', [['leftovers' => ''], ['leftovers' => true], ['leftovers' => 'yes', 'motivo' => 'zz']]],
        'a23 lanes' => ['lanes', [['lanes' => ''], ['lanes' => true], ['lanes' => 'no'], ['lanes' => '3'], ['lanes' => 'YES']]],
        'a19 unchanged sin areas' => ['unchanged', [['unchanged' => '/zz.json'], ['unchanged' => '/zz.json', 'changed-since' => 'abc']]],
        'a20 motivo sin leftovers' => ['motivo', [['motivo' => 'zz'], ['motivo' => true, 'only' => 'zz']]],
    ] as $name => [$argument, $cases]) {
        $wrong = array_values(array_filter($cases, function (array $arguments) use ($argument): bool {
            $problems = GatesTask::invalidValues($arguments);
            return count($problems) !== 1 || !str_starts_with($problems[0], "«{$argument}» ");
        }));
        $check($wrong === [], "{$name}: lo rechaza y lo nombra, en " . count($cases) . ' formas', $show($wrong));
    }

    echoTerminal(' ');
    echoTerminal('[b] La lista es la de los argumentos que lee el código');
    //Sin comentarios: uno que nombre una lectura no puede contar como tal.
    $source = '';
    foreach (token_get_all((string) file_get_contents((string) (new \ReflectionClass(GatesTask::class))->getFileName())) as $token) {
        $source .= is_array($token) ? (in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
    }
    $found = preg_match_all('/(?|getArgument\(\s*\'([^\']+)\'|array_key_exists\(\s*\'([^\']+)\'\s*,\s*\$arguments|\$arguments\[\s*\'([^\']+)\')/', $source, $matches);
    $read = array_values(array_unique([...$matches[1], 'help']));
    sort($read);
    $declared = GatesTask::ARGUMENTS;
    sort($declared);
    $check($found > 0 && $read === $declared, 'b1 GatesTask::ARGUMENTS y las lecturas de GatesTask son los mismos', $show(['lee' => $read, 'declara' => $declared]));
    $help = implode('', GatesTask::HELP_LINES);
    $missing = array_values(array_filter([...GatesTask::ARGUMENTS, ...GatesTask::HELP_ALIASES], fn(string $name): bool => preg_match('/(?<![\w-])' . preg_quote($name, '/') . '(?![\w-])/', $help) !== 1));
    $check($missing === [], 'b2 la ayuda los nombra todos', $show($missing));

    echoTerminal(' ');
    echoTerminal('[c] bin/cli gates de verdad: su código de salida y lo que imprime');
    if (!Shell::processes()) {
        echoTerminal("   \e[33m" . Shell::NOT_APPLICABLE . ' c: ' . Shell::processesReason() . "\e[39m");
        return $balance();
    }
    $binary = rtrim(str_replace('\\', '/', basepath('..')), '/') . '/bin/cli';
    $noSuite = 'only=zz-ninguna-suite-se-llama-asi';
    $run = function (array $arguments, ?string $brake = null) use ($binary, $noSuite): array {
        $command = escapeshellcmd($binary) . ' gates ' . implode(' ', array_map('escapeshellarg', [...$arguments, $brake ?? $noSuite]));
        $output = [];
        $status = -1;
        //RETORNO-IGNORADO: lo que cuenta es el código de salida y las líneas, y se comprueban.
        exec("{$command} 2>/dev/null", $output, $status);
        $errors = [];
        //RETORNO-IGNORADO: aquí solo cuenta la salida de error, y se comprueba.
        exec("{$command} 2>&1 >/dev/null", $errors);
        return ['status' => $status, 'output' => implode("\n", $output), 'errors' => implode("\n", $errors)];
    };
    $title = 'Corredor de puertas';
    $usage = 'Corre todas las suites y FALLA';

    $canary = $run([]);
    $check($canary['status'] === 1 && str_contains($canary['output'], $title), 'c1 CANARIO: sin nada raro, gates arranca (y sale con 1: ninguna suite casa)', $show($canary));
    foreach (['c2 un argumento mal escrito' => ['zz-raro=1'], 'c3 --only, con guiones' => ['--only=core/zz'], 'c4 areas y uno que no conoce' => ['areas', 'zz-raro']] as $name => $arguments) {
        $result = $run($arguments);
        $check($result['status'] === 2 && $result['output'] === '' && str_contains($result['errors'], '«' . explode('=', (string) end($arguments))[0] . '»') && str_contains($result['errors'], $usage),
            "{$name}: sale con 2, dice cuál es, enseña la ayuda por la salida de error y no arranca", $show($result));
    }
    //Con only o changed-since vacíos el freno es «areas»: sin la guarda pide su commit y sale con 1, sin correr nada.
    foreach ([
        'c6 with=extrenal' => ['with=extrenal', null], 'c7 leftovers=si' => ['leftovers=si', null], 'c14 lanes=si' => ['lanes=si', null], 'c8 motivo sin leftovers' => ['motivo=zz', null],
        'c9 unchanged sin areas' => ['unchanged=/zz.json', null], 'c10 changed-since sin valor' => ['changed-since', null],
        'c11 changed-since vacío' => ['changed-since=', 'areas'], 'c12 only vacío' => ['only=', 'areas'], 'c13 only sin valor' => ['only', 'areas'],
    ] as $name => [$argument, $brake]) {
        $result = $run([$argument], $brake);
        $check($result['status'] === 2 && $result['output'] === '' && str_contains($result['errors'], '«' . explode('=', $argument)[0] . '»') && str_contains($result['errors'], $usage),
            "{$name}: sale con 2, dice cuál es, enseña la ayuda por la salida de error y no arranca", $show($result));
    }
    foreach (GatesTask::HELP_ALIASES as $alias) {
        $result = $run([$alias, 'zz-raro', 'with=extrenal']);
        $check($result['status'] === 0 && str_contains($result['output'], $usage) && !str_contains($result['output'], $title), "c5 {$alias}: enseña la ayuda, sale con 0 y no arranca", $show($result));
    }

    return $balance();

})->setDescription('gates con un argumento que no conoce, o con un valor que no le vale, no corre ninguna suite: dice cuál es, enseña su ayuda y sale con 2; help, --help y -h enseñan la ayuda y salen con 0. La lista de los que conoce es la de los que lee su código, y la ayuda los nombra todos.')->setEffects([CliActions::EFFECT_NONE])->register();
