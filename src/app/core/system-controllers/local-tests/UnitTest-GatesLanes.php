<?php

//Los carriles de gates (lanes=yes): qué suite va en cada uno, las marcas //@lane y //@shares, y que se cumplen al correr. Lo que
//corre aquí son órdenes de mentira que anotan su inicio y su fin en un temporal propio: ninguna suite.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\LaneObserver;
use Terminal\Shell;
use Terminal\Tasks\GatesTask;

CliActions::make('unit-tests:core/gates-lanes', function ($args) {

    echoTerminal("\e[33m[TEST:GatesLanes] el reparto de gates en carriles, y que se respeta al correr\e[39m");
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
    //La cabecera de una suite de mentira; el @ va aparte para que estas líneas no se lean como marcas de esta.
    $head = fn(string ...$lines): string => "<?php\n" . implode("\n", array_map(fn(string $line): string => '//' . '@' . $line, $lines)) . "\nCliActions" . "::make('zz', fn() => null);\n";

    echoTerminal('[a] Las marcas de la cabecera');
    $check(GatesTask::laneMarksOf($head('areas nucleo')) === ['lane' => null, 'shares' => [], 'invalid' => []], 'a1 sin marcas, nada');
    $marks = GatesTask::laneMarksOf($head('lane alone mira el árbol entero', 'shares atlas', 'shares zz-otro', 'shares atlas'));
    $check($marks === ['lane' => GatesTask::LANE_ALONE, 'shares' => ['atlas', 'zz-otro'], 'invalid' => []], 'a2 alone con su motivo y dos recursos', $show($marks));
    $marks = GatesTask::laneMarksOf(str_replace("\n", "\r\n", $head('lane base escribe en el registro')));
    $check($marks['lane'] === GatesTask::LANE_BASE && $marks['invalid'] === [], 'a3 base, también con finales de línea CRLF', $show($marks));
    foreach ([
        'a4 sin motivo' => ['lane alone'], 'a5 otro valor' => ['lane free porque sí'], 'a6 sin valor' => ['lane'], 'a7 dos veces' => ['lane alone uno', 'lane base dos'],
        'a8 shares sin nombre' => ['shares'], 'a9 shares con dos palabras' => ['shares atlas y más'], 'a10 en plural' => ['lanes alone motivo'], 'a11 en mayúsculas' => ['Lane alone motivo'],
    ] as $name => $lines) {
        $marks = GatesTask::laneMarksOf($head(...$lines));
        $check(count($marks['invalid']) === 1, "{$name}: no vale, y se dice", $show($marks));
    }
    $marks = GatesTask::laneMarksOf($head() . '//' . "@lane alone tras el registro\n");
    $check($marks['lane'] === null && $marks['invalid'] === [], 'a12 una marca después de CliActions::make no es de la cabecera', $show($marks));

    echoTerminal(' ');
    echoTerminal('[b] El carril: la marca manda; sin ella, los efectos');
    $none = ['lane' => null, 'shares' => [], 'invalid' => []];
    foreach ([
        [[CliActions::EFFECT_NONE], GatesTask::LANE_FREE], [[CliActions::EFFECT_FILES], GatesTask::LANE_FREE],
        [[CliActions::EFFECT_DATABASE], GatesTask::LANE_BASE], [[CliActions::EFFECT_FILES, CliActions::EFFECT_DATABASE], GatesTask::LANE_BASE],
        [[CliActions::EFFECT_SESSIONS], GatesTask::LANE_BASE], [[CliActions::EFFECT_NETWORK], GatesTask::LANE_BASE], [[CliActions::EFFECT_EMAIL], GatesTask::LANE_BASE],
        [['zz-desconocido'], GatesTask::LANE_BASE], [[], GatesTask::LANE_BASE],
    ] as [$effects, $lane]) {
        $got = GatesTask::laneFor($effects, $none);
        $check($got === $lane, 'b1 ' . ($effects === [] ? '(sin efectos)' : implode(', ', $effects)) . " → {$lane}", $got);
    }
    $check(GatesTask::laneFor([CliActions::EFFECT_DATABASE], ['lane' => GatesTask::LANE_ALONE] + $none) === GatesTask::LANE_ALONE
        && GatesTask::laneFor([CliActions::EFFECT_NONE], ['lane' => GatesTask::LANE_BASE] + $none) === GatesTask::LANE_BASE, 'b2 la marca manda sobre los efectos');

    $directory = rtrim(str_replace('\\', '/', basepath('')), '/') . '/' . GatesTask::SUITES_DIRECTORY . '/';
    $lanes = [];
    $wrong = [];
    foreach (CliActions::listActionNames() as $name) {
        $action = CliActions::get($name);
        if ($action === null || !str_starts_with($action->definedIn(), $directory)) {
            continue;
        }
        $marks = GatesTask::laneMarksOf((string) file_get_contents($action->definedIn()));
        if ($marks['invalid'] !== []) {
            $wrong[$name] = $marks['invalid'];
        }
        $lanes[$name] = GatesTask::laneFor($action->getEffects() ?? [], $marks);
    }
    $count = array_count_values($lanes);
    $check($wrong === [], 'b3 ninguna suite real lleva una marca mal escrita', $show($wrong));
    $check(count($lanes) > 0 && array_diff(array_keys($count), [GatesTask::LANE_BASE, GatesTask::LANE_FREE, GatesTask::LANE_ALONE]) === [] && count($count) === 3 && array_sum($count) === count($lanes),
        'b4 las ' . count($lanes) . ' suites reales caen cada una en un carril: ' . $show($count));

    echoTerminal(' ');
    echoTerminal('[c] Al correr, con órdenes de mentira');
    $unavailable = !Shell::processes() ? Shell::processesReason() : (!is_executable('/usr/bin/setsid') || !function_exists('posix_kill') ? 'faltan setsid o posix' : null);
    if ($unavailable !== null) {
        echoTerminal("   \e[33m" . Shell::NOT_APPLICABLE . " c: {$unavailable}\e[39m");
        return $balance();
    }
    $temporal = sys_get_temp_dir() . '/gates-lanes-prueba-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $log = "{$temporal}/orden.txt";
    try {
        if (!$check(mkdir($temporal, 0700), 'c0 el temporal propio se pudo crear', $temporal)) {
            return $balance();
        }
        $job = fn(string $suite, string $lane, string ...$shares): array => ['suite' => $suite, 'lane' => $lane, 'shares' => array_values($shares)];
        //Cada orden anota «+ nombre» al empezar y «- nombre» al acabar; en una sola escritura, así no se mezclan.
        $order = fn(string $suite): array => ['/bin/bash', '-c', 'echo "+ $1" >> "$2"; sleep "$3"; echo "- $1" >> "$2"; echo " BALANCE FINAL: 1/1 PASADAS "', 'zz', $suite, $log, str_starts_with($suite, 'larga') ? '0.9' : '0.3'];
        $run = function (array $jobs, ?\Closure $commandOf = null, ?\Closure $stop = null, float $grace = 90.0) use ($log, $order): array {
            //RETORNO-IGNORADO: si no se vacía, las comprobaciones de orden caen.
            file_put_contents($log, '');
            $observer = new class($commandOf ?? $order, $stop ?? fn(): int => 0) implements LaneObserver {
                /** @var array<string,array{verdict:array<string,mixed>,slot:string}> */
                public array $done = [];
                /** @var string[] */
                public array $before = [];
                /** @var string[] */
                public array $waited = [];
                public function __construct(private \Closure $command, private \Closure $stop)
                {
                }
                public function commandOf(string $suite): array
                {
                    return ($this->command)($suite);
                }
                public function finished(array $job, string $output, int $status, float $elapsed, string $slot): void
                {
                    $this->done[$job['suite']] = ['verdict' => GatesTask::verdictOf($output, $status), 'slot' => $slot];
                }
                public function beforeSerial(string $suite): void
                {
                    $this->before[] = $suite;
                }
                public function interruptions(): int
                {
                    return ($this->stop)();
                }
                public function waiting(array $suites, float $grace): void
                {
                    $this->waited = $suites;
                }
            };
            $outcome = GatesTask::runInLanes($jobs, $observer, $grace);
            $events = array_values(array_filter(explode("\n", (string) file_get_contents($log)), fn(string $line): bool => $line !== ''));
            //Con quién coincidió cada una: las que estaban vivas mientras ella lo estaba.
            $alive = [];
            $together = [];
            foreach ($events as $event) {
                [$sign, $suite] = explode(' ', $event, 2);
                if ($sign === '-') {
                    unset($alive[$suite]);
                    continue;
                }
                $together[$suite] ??= [];
                foreach (array_keys($alive) as $other) {
                    $together[$suite][] = $other;
                    $together[$other][] = $suite;
                }
                $alive[$suite] = true;
            }
            return ['done' => $observer->done, 'before' => $observer->before, 'waited' => $observer->waited, 'events' => $events, 'together' => $together, 'outcome' => $outcome];
        };

        $jobs = [
            $job('base-1', GatesTask::LANE_BASE), $job('sola-1', GatesTask::LANE_ALONE), $job('larga-a', GatesTask::LANE_FREE, 'atlas'), $job('libre-b', GatesTask::LANE_FREE, 'atlas'),
            $job('libre-c', GatesTask::LANE_FREE), $job('base-2', GatesTask::LANE_BASE), $job('sola-2', GatesTask::LANE_ALONE), $job('libre-d', GatesTask::LANE_FREE, 'atlas', 'zz-otro'), $job('base-3', GatesTask::LANE_BASE),
        ];
        $result = $run($jobs);
        $together = $result['together'];
        $check(count($result['done']) === count($jobs) && $result['outcome'] === ['notRun' => [], 'cut' => [], 'interrupted' => false]
            && array_filter($result['done'], fn(array $one): bool => !$one['verdict']['ran'] || $one['verdict']['exit'] !== 0) === [], 'c1 corren todas, cada una con su veredicto', $show($result['done']));
        $check(array_filter(['larga-a', 'libre-b', 'libre-d'], fn(string $suite): bool => array_intersect($together[$suite] ?? [], ['larga-a', 'libre-b', 'libre-d']) !== []) === [],
            'c2 dos con el mismo «shares» nunca a la vez', $show($together));
        $check(($together['sola-1'] ?? null) === [] && ($together['sola-2'] ?? null) === [], 'c3 las «alone», sin nadie más vivo', $show($together));
        $check(count(array_intersect($together['larga-a'] ?? [], ['base-1', 'base-2', 'base-3'])) > 0 && in_array('libre-c', $together['larga-a'] ?? [], true),
            'c4 CANARIO: la base y dos libres sí coinciden (si no, c2 y c3 no probarían nada)', $show($together));
        $check($result['before'] === ['base-1', 'base-2', 'base-3', 'sola-1', 'sola-2'], 'c5 las de la base y las solas, en su orden, y se mide antes de cada una', $show($result['before']));
        $check(array_intersect($together['base-2'] ?? [], ['base-1', 'base-3']) === [], 'c6 las de la base, de una en una', $show($together));

        $jobs = [$job('muere', GatesTask::LANE_FREE), $job('no-existe', GatesTask::LANE_BASE), $job('libre-e', GatesTask::LANE_FREE)];
        $result = $run($jobs, fn(string $suite): array => match ($suite) {
            'muere' => ['/bin/bash', '-c', 'echo antes de morir; kill -9 $$'],
            'no-existe' => ['/zz/no-existe'],
            default => $order($suite),
        });
        $dead = $result['done']['muere']['verdict'] ?? null;
        $check($dead !== null && $dead['ran'] === false && $dead['exit'] === 137 && str_contains($dead['reason'], 'antes de morir'), 'c7 la que muere sin balance queda sin veredicto, con su última línea', $show($result['done']));
        $check(($result['done']['no-existe']['verdict']['ran'] ?? null) === false && ($result['done']['libre-e']['verdict']['ran'] ?? null) === true, 'c8 y la que no arranca también, sin parar a las demás', $show($result['done']));

        //Una interrupción: el nieto (el sleep) es quien quedaría huérfano si solo se matara al hijo directo.
        $pidFile = "{$temporal}/nietos.txt";
        //Un zombi aún sin recoger ya está muerto, y posix_kill() lo daría por vivo.
        $isAlive = fn(int $pid): bool => preg_match('/\) [^ZX]/', (string) @file_get_contents("/proc/{$pid}/stat")) === 1;
        $startedAt = hrtime(true);
        $result = $run([$job('base-larga', GatesTask::LANE_BASE), $job('libre-larga', GatesTask::LANE_FREE), $job('libre-sorda', GatesTask::LANE_FREE), $job('no-llega', GatesTask::LANE_ALONE)],
            fn(string $suite): array => ['/bin/bash', '-c', ($suite === 'libre-larga' ? 'trap "" TERM; ' : '') . ($suite === 'libre-sorda' ? 'setsid ' : '') . 'sleep 60 & echo $! >> "$1"; wait; sleep 60', 'zz', $pidFile],
            fn(): int => is_file($pidFile) && count(file($pidFile) ?: []) === 3 && hrtime(true) - $startedAt > 5e8 ? 2 : 0);
        $pids = array_map('intval', file($pidFile, \FILE_IGNORE_NEW_LINES) ?: []);
        $check(count($pids) === 3 && array_filter($pids, $isAlive) === [], 'c9 al cortar (dos señales) no queda nadie vivo: ni el nieto, ni el que ignora SIGTERM, ni el que se fue a otro grupo', $show($pids));
        $check($result['outcome']['interrupted'] && count($result['outcome']['notRun']) === 4 && $result['done'] === []
            && array_diff($result['outcome']['cut'], ['base-larga', 'libre-larga', 'libre-sorda']) === [] && count($result['outcome']['cut']) === 3, 'c10 y las cuatro constan como no corridas, y las tres vivas como cortadas', $show($result['outcome']));
        //Una sola señal: las vivas acaban y limpian lo suyo; las que no habían empezado ya no empiezan.
        $jobs = [$job('larga-base', GatesTask::LANE_BASE), $job('base-despues', GatesTask::LANE_BASE), $job('larga-libre', GatesTask::LANE_FREE), $job('sola-despues', GatesTask::LANE_ALONE)];
        $started = fn(): int => count(array_filter(explode("\n", (string) file_get_contents($log)), fn(string $line): bool => str_starts_with($line, '+'))) >= 2 ? 1 : 0;
        $result = $run($jobs, null, $started);
        $finished = array_keys($result['done']);
        sort($finished);
        $check($finished === ['larga-base', 'larga-libre'] && array_filter($result['done'], fn(array $one): bool => !$one['verdict']['ran']) === [] && in_array('- larga-base', $result['events'], true),
            'c12 con una señal se espera a las vivas, que llegan a su final con su veredicto', $show($result['done']));
        $check($result['outcome'] === ['notRun' => ['base-despues', 'sola-despues'], 'cut' => [], 'interrupted' => true] && count($result['waited']) === 2, 'c13 no empieza ninguna más, ninguna consta como cortada y se avisa de a quién se espera', $show($result['outcome'] + ['waited' => $result['waited']]));
        $result = $run([$job('eterna', GatesTask::LANE_FREE)], fn(string $suite): array => ['/bin/bash', '-c', 'echo "+ $1" >> "$2"; sleep 60', 'zz', $suite, $log],
            fn(): int => (string) file_get_contents($log) !== '' ? 1 : 0, 0.5);
        $check($result['outcome'] === ['notRun' => ['eterna'], 'cut' => ['eterna'], 'interrupted' => true], 'c14 y si vence el plazo, se corta y se dice cuál', $show($result['outcome']));
        $check(glob(sys_get_temp_dir() . '/gates-carriles-' . getmypid() . '-*') === [], 'c11 los temporales de las salidas se borran');
    } finally {
        foreach ([$log, "{$temporal}/nietos.txt"] as $file) {
            if (is_file($file)) {
                //RETORNO-IGNORADO: si queda algo, rmdir() falla y z1 lo dice.
                unlink($file);
            }
        }
        if (is_dir($temporal)) {
            //RETORNO-IGNORADO: z1 comprueba que ya no está.
            rmdir($temporal);
        }
    }
    $check(!is_dir($temporal), 'z1 el temporal propio se borró');

    return $balance();

})->setDescription('Los carriles de gates (lanes=yes): cada suite cae en uno y solo en uno, una marca mal escrita se dice, dos con el mismo //@shares no coinciden, las //@lane alone van sin nadie, y al interrumpir no queda ningún proceso vivo.')->setEffects([CliActions::EFFECT_FILES])->register();
