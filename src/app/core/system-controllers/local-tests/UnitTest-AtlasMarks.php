<?php

//El mapa del código, R2b (ADR 0091, Decisión 4): la gramática de las marcas, la llamada anotada y la lógica de la
//comprobación 78 sobre un corpus propio con marcas buenas, rotas y mal formadas. Escribe solo en su temporal, que borra.
//@areas nucleo

use PiecesPHP\Core\Atlas\AtlasMarks;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Core\Atlas\SymbolIndex;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-marks', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasMarks] Las marcas del mapa del código: su gramática, la llamada anotada y la comprobación 78\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 700);
    $prefix = SymbolIndex::MARK_PREFIX;

    //El corpus: cada marca rota o mal formada lleva al final de su línea de código un «ROTA-n» para localizarla.
    $corpus = <<<'CORPUS'
<?php
namespace Zz\M;

function target(): int { return 1; }

class Svc {
    const ROLES = [1];
    public function go(): int { return 2; }
}

class Child extends Svc {}

/** Corre lo que le pasan; la marca de abajo es prosa: `PREFIXllama \Zz\M\Nope` no empieza la línea. */
function run(callable $fn, string $method, Svc $svc): void {
    //PREFIXllama \Zz\M\target
    $fn();
    $svc->$method(); //PREFIXllama \Zz\M\Svc::go
    /** PREFIXllama \Zz\M\Child::go, \Zz\M\target */
    $x = $fn()
        + $fn();
    //PREFIXllama \Zz\M\Nope::go
    $fn(); //ROTA-1
    //PREFIXllama \Zz\M\target
    strlen('x'); //ROTA-2
    //PREFIXruta zz-ruta-buena
    $a = 1;
    //PREFIXruta zz-ruta-mala
    $b = 2; //ROTA-3
    //PREFIXroles \Zz\M\Svc::ROLES
    $c = 3;
    //PREFIXroles \Zz\M\Svc::NOPE
    $d = 4; //ROTA-4
    //PREFIXflujo alta-de-usuario
    $e = 5;
    //PREFIXflujo Alta_Mal
    $f = 6; //ROTA-5
    //PREFIXvuela algo
    $g = 7; //ROTA-6
    //PREFIXllama
    $h = 8; //ROTA-7
    //PREFIXllama Zz\M\target
    $fn(); //ROTA-8
    //PREFIXescribe zz_table
    // PREFIXlee zz_table, zz_other
    $i = 9;
}
CORPUS;
    $corpus = str_replace('PREFIX', $prefix, $corpus);
    $config = "<?php\n\n/**\n * {$prefix}config framework\n */\n\$zz = 1;\n";
    $lines = explode("\n", $corpus);
    $lineOf = function (string $needle) use ($lines): int {
        foreach ($lines as $number => $text) {
            if (str_contains($text, $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-marks-' . bin2hex(random_bytes(4));
    $remove = function (string $path) use (&$remove): void {
        if (is_link($path)) {
            //RETORNO-IGNORADO: la limpieza; un enlace se quita sin seguirlo, y el último check comprueba el temporal.
            @unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . '/' . $entry);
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
        if (!mkdir($root . '/app/config', 0777, true) || file_put_contents($root . '/app/m.php', $corpus) === false || file_put_contents($root . '/app/config/zz.php', $config) === false) {
            throw new \RuntimeException("no se pudo escribir el corpus en {$root}");
        }

        //─── a · La gramática ───────────────────────────────────────────────────────────────────────────
        echoTerminal('[a] La gramática: una línea de comentario que empieza por la marca');
        $parsed = SymbolIndex::parseMarkLine("     * {$prefix}llama \\Zz\\M\\Svc::go, \\Zz\\M\\target */");
        $check(($parsed['type'] ?? null) === 'llama' && ($parsed['values'] ?? null) === ['\\Zz\\M\\Svc::go', '\\Zz\\M\\target'] && is_array($parsed) && $parsed['error'] === null, 'a1 dentro de un docblock, con dos valores separados por coma', $show($parsed));
        $check(SymbolIndex::parseMarkLine("// texto con {$prefix}llama \\Zz\\M\\target en medio") === null && SymbolIndex::parseMarkLine(" * {$prefix}config framework") === null, 'a2 la marca en medio de la prosa y la de dueño de configuración no son de esta gramática');
        $unknown = SymbolIndex::parseMarkLine("//{$prefix}vuela algo");
        $empty = SymbolIndex::parseMarkLine("//{$prefix}flujo");
        $badValue = SymbolIndex::parseMarkLine("//{$prefix}roles Zz\\M\\Svc::ROLES");
        $check(is_string($unknown['error'] ?? null) && is_string($empty['error'] ?? null) && is_string($badValue['error'] ?? null), 'a3 un tipo desconocido, una marca sin valor y un valor sin su forma llevan su error', $show([$unknown, $empty, $badValue]));
        $marks = SymbolIndex::marks($corpus, 'app/m.php');
        $check(count($marks) === 16 && SymbolIndex::marks($config, 'app/config/zz.php') === [], 'a4 el corpus tiene 16 marcas (la de la prosa no cuenta) y el archivo de configuración ninguna', $show(array_column($marks, 'text')));
        $trailing = array_values(array_filter($marks, fn(array $mark): bool => ($mark['values'] ?? []) === ['\\Zz\\M\\Svc::go']));
        $multi = array_values(array_filter($marks, fn(array $mark): bool => count($mark['values'] ?? []) === 2 && $mark['type'] === 'llama'));
        $sum = $lineOf('$x = $fn()');
        $check(($trailing[0]['target'] ?? null) === [$lineOf('$svc->$method()'), $lineOf('$svc->$method()')] && ($multi[0]['target'] ?? null) === [$sum, $sum + 1] && ($multi[0]['applied'] ?? null) === 2 && ($multi[0]['symbol'] ?? null) === '\\Zz\\M\\run', 'a5 al final de una línea marca esa línea; encima, la sentencia entera (dos líneas, dos llamadas), dentro de su función', $show([$trailing, $multi]));
        echoTerminal(' ');

        //─── b · La llamada anotada ─────────────────────────────────────────────────────────────────────
        echoTerminal('[b] La llamada anotada en el grafo');
        $store = new AtlasStore($root . '/app', $root);
        $graph = $store->graph();
        $at = fn(string $needle): array => array_values(array_filter($graph->edges(), fn(array $edge): bool => $edge['at'] === 'app/m.php:' . $lineOf($needle)));
        $first = array_values(array_filter($graph->callees('\\Zz\\M\\run'), fn(array $edge): bool => $edge['at'] === 'app/m.php:' . ($lineOf('//' . $prefix . 'llama \\Zz\\M\\target') + 1)));
        $check(($first[0]['precision'] ?? null) === CallGraph::ANNOTATED && ($first[0]['to'] ?? null) === '\\Zz\\M\\target', 'b1 $fn() con su marca: «anotada», hacia la función que nombra', $show($first));
        $method = $at('$svc->$method()');
        $check(($method[0]['precision'] ?? null) === CallGraph::ANNOTATED && ($method[0]['to'] ?? null) === 'Zz\\M\\Svc::go', 'b2 $svc->$method() con la marca al final de su línea: anotada hacia Svc::go', $show($method));
        $sumEdges = [...$at('$x = $fn()'), ...array_values(array_filter($graph->edges(), fn(array $edge): bool => $edge['at'] === 'app/m.php:' . ($sum + 1)))];
        $check(count($sumEdges) === 2 && array_column($sumEdges, 'precision') === [CallGraph::ANNOTATED, CallGraph::ANNOTATED] && ($sumEdges[0]['targets'] ?? null) === ['Zz\\M\\Svc::go', '\\Zz\\M\\target'], 'b3 dos destinos, uno heredado (Child::go es Svc::go): las dos llamadas de la sentencia, anotadas con los dos', $show($sumEdges));
        $broken = $at('ROTA-1');
        $check(($broken[0]['precision'] ?? null) === CallGraph::DYNAMIC && ($broken[0]['brokenMark'] ?? null) === ['\\Zz\\M\\Nope::go'], 'b4 DISCRIMINANTE: si la marca nombra lo que no existe, la llamada sigue dinámica y lo dice', $show($broken));
        $malformed = $at('ROTA-8');
        $check(($malformed[0]['precision'] ?? null) === CallGraph::DYNAMIC && !isset($malformed[0]['brokenMark']), 'b5 una marca mal formada no anota', $show($malformed));
        $callers = array_column($graph->callers('Zz\\M\\Svc::go'), 'precision');
        $check(count(array_filter($callers, fn(string $precision): bool => $precision === CallGraph::ANNOTATED)) === 3, 'b6 Svc::go tiene entre sus llamantes las tres llamadas anotadas hacia él', $show($callers));
        $coverage = $graph->coverage()['calls'];
        $check(($coverage[CallGraph::ANNOTATED] ?? null) === 4 && ($coverage[CallGraph::DYNAMIC] ?? null) === 2, 'b7 la cobertura cuenta 4 anotadas y 2 dinámicas', $show($coverage));
        echoTerminal(' ');

        //─── c · La lógica de la 78 ─────────────────────────────────────────────────────────────────────
        echoTerminal('[c] La lógica de la comprobación 78, sobre el corpus');
        $collected = AtlasMarks::collect($store);
        $check(array_keys($collected) === ['app/m.php'] && count($collected['app/m.php']) === 16, 'c1 collect() relee solo lo que tiene marcas: el corpus, no la configuración', $show(array_map('count', $collected)));
        $routes = ['zz-ruta-buena'];
        $result = AtlasMarks::check($collected, $graph, $routes);
        $expected = [];
        foreach (range(1, 8) as $n) {
            $expected[] = 'app/m.php:' . ($lineOf("//ROTA-{$n}") - 1);
        }
        $got = array_map(fn(string $failure): string => (string) explode(': ', $failure, 2)[0], $result['failures']);
        $check($got === $expected, 'c2 DISCRIMINANTE: un fallo por cada marca rota o mal formada (8), en su línea, y ninguno por las buenas', $show($result['failures']));
        $check($result['total'] === 16 && $result['broken'] === 4 && $result['malformed'] === 4 && $result['byType']['llama'] === 5 && $result['byType']['ruta'] === 2 && $result['byType']['lee'] === 1 && $result['annotated'] === 4 && $result['dynamic'] === 2, 'c3 las cifras: 16 marcas, 4 rotas, 4 mal formadas, por tipo, y las llamadas anotadas y sin anotar', $show(array_diff_key($result, ['failures' => 1])));
        foreach (range(1, 8) as $n) {
            $line = $lineOf("//ROTA-{$n}") - 1;
            $alone = array_values(array_filter($collected['app/m.php'], fn(array $mark): bool => $mark['line'] === $line));
            $one = AtlasMarks::check(['app/m.php' => $alone], $graph, $routes)['failures'];
            $check(count($alone) === 1 && count($one) === 1, "c4.{$n} la marca rota {$n} sola: un fallo", $show([$alone, $one]));
        }
        $good = array_values(array_filter($collected['app/m.php'], fn(array $mark): bool => !in_array('app/m.php:' . $mark['line'], $expected, true)));
        $check(count($good) === 8 && AtlasMarks::check(['app/m.php' => $good], $graph, $routes)['failures'] === [], 'c5 DISCRIMINANTE: las 8 buenas solas no dan ningún fallo', $show($good));
        $check(count(AtlasMarks::check(['app/m.php' => $good], $graph, [])['failures']) === 1, 'c6 sin la ruta registrada, la marca de ruta buena cae');
        echoTerminal(' ');

        //─── d · El trinquete ───────────────────────────────────────────────────────────────────────────
        echoTerminal('[d] El trinquete de las dinámicas sin anotar');
        $notice = null;
        $same = AtlasMarks::ratchet(2, [AtlasMarks::BASELINE_KEY => 2], 'linea-base.json', $notice);
        $check($same === null && $notice === null, 'd1 igual que la línea base: pasa sin aviso');
        $check(is_string(AtlasMarks::ratchet(3, [AtlasMarks::BASELINE_KEY => 2], 'linea-base.json')), 'd2 si sube, falla');
        $lower = AtlasMarks::ratchet(1, [AtlasMarks::BASELINE_KEY => 2], 'linea-base.json', $notice);
        $check($lower === null && is_string($notice), 'd3 si baja, pasa y avisa de bajar la línea base', (string) $notice);
        $check(is_string(AtlasMarks::ratchet(0, ['callsExactPercent' => 80], 'linea-base.json')) && is_string(AtlasMarks::ratchet(0, null, 'linea-base.json')), 'd4 sin la clave o sin línea base, falla');

        //─── e · A qué se aplica una marca: por tokens, no por líneas ──────────────────────────────────
        echoTerminal('[e] A qué se aplica una marca: su sentencia o su elemento, por tokens (revisión de JRC)');
        $scoped = str_replace('PREFIX', $prefix, <<<'SCOPED'
<?php
namespace Zz\N;

function target(): int { return 1; }
function other(): int { return 2; }

function run(callable $fn, callable $g): void {
    $list = [
        //PREFIXllama \Zz\N\target
        $fn(), //E-element
        $g(), //E-sibling
    ];
    $fn(); $g(); //PREFIXllama \Zz\N\other
    //PREFIXllama \Zz\N\target
    if ($fn()) { $g(); } //E-if
    strlen(
        'x',
        //PREFIXllama \Zz\N\other
        array_map(
            fn() => 1,
            [$fn()] //E-last
        )
    );
}
SCOPED);
        $scopedLines = explode("\n", $scoped);
        $scopedLine = function (string $needle) use ($scopedLines): int {
            foreach ($scopedLines as $number => $text) {
                if (str_contains($text, $needle)) {
                    return $number + 1;
                }
            }
            return 0;
        };
        if (!mkdir($root . '/e/app', 0777, true) || file_put_contents($root . '/e/app/n.php', $scoped) === false) {
            throw new \RuntimeException("no se pudo escribir el corpus en {$root}/e");
        }
        $scopedGraph = (new AtlasStore($root . '/e/app', $root . '/e'))->graph();
        $edgeAt = function (string $needle, string $written) use ($scopedGraph, $scopedLine): ?string {
            foreach ($scopedGraph->edges() as $edge) {
                if ($edge['at'] === 'app/n.php:' . $scopedLine($needle) && $edge['written'] === $written) {
                    return $edge['precision'] . ' ' . ($edge['to'] ?? '-');
                }
            }
            return null;
        };
        $check($edgeAt('//E-element', '$fn(…)') === 'anotada \\Zz\\N\\target' && $edgeAt('//E-sibling', '$g(…)') === 'dinámica -', 'e1 DISCRIMINANTE: la marca sobre un elemento de un arreglo no anota a su hermano (la coma cierra)', $show([$edgeAt('//E-element', '$fn(…)'), $edgeAt('//E-sibling', '$g(…)')]));
        $twoOnOneLine = '$fn(); $g(); //' . $prefix;
        $check($edgeAt($twoOnOneLine, '$fn(…)') === 'dinámica -' && $edgeAt($twoOnOneLine, '$g(…)') === 'anotada \\Zz\\N\\other', 'e2 DISCRIMINANTE: al final de `$fn(); $g();` anota solo la última sentencia de la línea', $show([$edgeAt($twoOnOneLine, '$fn(…)'), $edgeAt($twoOnOneLine, '$g(…)')]));
        $check($edgeAt('//E-if', '$fn(…)') === 'anotada \\Zz\\N\\target' && $edgeAt('//E-if', '$g(…)') === 'dinámica -', 'e3 DISCRIMINANTE: sobre `if ($fn()) { $g(); }` en una línea, solo la cabecera', $show([$edgeAt('//E-if', '$fn(…)'), $edgeAt('//E-if', '$g(…)')]));
        $scopedMarks = SymbolIndex::marks($scoped, 'app/n.php');
        $last = array_values(array_filter($scopedMarks, fn(array $mark): bool => $mark['line'] === $scopedLine('//E-last') - 3));
        $check($edgeAt('//E-last', '$fn(…)') === 'anotada \\Zz\\N\\other' && ($last[0]['applied'] ?? null) === 1 && ($last[0]['target'] ?? null) === [$scopedLine('//E-last') - 2, $scopedLine('//E-last') + 1], 'e4 DISCRIMINANTE: el último argumento, de varias líneas y sin coma: la marca llega hasta su cierre y anota', $show($last));
        $check(AtlasMarks::check(['app/n.php' => $scopedMarks], $scopedGraph, [])['failures'] === [] && count($scopedMarks) === 4, 'e5 las cuatro marcas bien puestas no dan ningún fallo en la 78', $show(AtlasMarks::check(['app/n.php' => $scopedMarks], $scopedGraph, [])['failures']));
        echoTerminal(' ');

        //─── f · Lo que se imprime ──────────────────────────────────────────────────────────────────────
        echoTerminal('[f] Una marca con caracteres de control no los lleva a la salida');
        $escaped = SymbolIndex::parseMarkLine("//{$prefix}ll\e[31mama \\Zz\\N\\tar\e[0mget");
        $badEscape = SymbolIndex::parseMarkLine("//{$prefix}llama \\Zz\\N\\tar\e[0mget");
        $printed = AtlasMarks::check(['app/n.php' => [($escaped ?? []) + ['line' => 1], ($badEscape ?? []) + ['line' => 2]]], $scopedGraph, [])['failures'];
        $check(is_array($escaped) && is_array($badEscape) && is_string($escaped['error']) && is_string($badEscape['error']) && count($printed) === 2 && preg_match('/[\x00-\x1F\x7F]/', json_encode([$escaped, $badEscape], \JSON_UNESCAPED_UNICODE) . implode('', $printed)) === 0, 'f1 DISCRIMINANTE: el tipo, el valor y el texto se guardan e imprimen sin ESC (y la marca sigue mal formada)', $show($printed));

        //─── g · Las marcas de escritura que no anotan nada ─────────────────────────────────────────────
        echoTerminal('[g] Una marca de escritura que no anota nada falla (la mitad de la 78 que vive en AtlasMarks)');
        $writeMarks = [
            ['file' => 'app/q.php', 'line' => 3, 'values' => ['zz_t'], 'error' => null, 'applied' => 0],
            ['file' => 'app/w.php', 'line' => 5, 'values' => ['zz_t'], 'error' => null, 'applied' => 1],
            ['file' => 'app/w.php', 'line' => 7, 'values' => [], 'error' => 'sin valor', 'applied' => 0],
            ['file' => "app/z\e[31m.php", 'line' => 9, 'values' => ['zz_t'], 'error' => null, 'applied' => 0],
        ];
        $unapplied = AtlasMarks::unappliedWrites($writeMarks);
        $check(count($unapplied) === 2 && str_starts_with($unapplied[0], 'app/q.php:3: ') && str_contains($unapplied[0], 'no anota ninguna escritura'), 'g1 DISCRIMINANTE: falla la de applied 0, no la que anota (applied 1) ni la mal formada (esa la cuenta check())', $show($unapplied));
        $check(isset($unapplied[1]) && preg_match('/[\x00-\x1F\x7F]/', $unapplied[1]) === 0 && str_starts_with($unapplied[1], 'app/z[31m.php:9: '), 'g2 el archivo se imprime sin caracteres de control', $show($unapplied));
        $check(AtlasMarks::unappliedWrites([]) === [] && AtlasMarks::unappliedWrites([$writeMarks[1]]) === [], 'g3 sin marcas, o solo con la que anota: ningún fallo');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
    }
    $check(!file_exists($root), 'el temporal de la suite queda borrado', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R2b (ADR 0091): la gramática de las marcas, la llamada anotada y la lógica de la comprobación 78 (marcas rotas y mal formadas, el trinquete de las dinámicas sin anotar) sobre un corpus propio.')->setEffects([CliActions::EFFECT_FILES])->register();
