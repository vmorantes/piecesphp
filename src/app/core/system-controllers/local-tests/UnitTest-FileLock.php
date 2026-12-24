<?php

//El cerrojo por archivo que comparten las tareas programadas y la cola: sustituye el que dejó otro usuario, y nunca hay dos
//dentro. Un archivo ajeno se imita con el modo 0444 (no se abre para escribir); el de root de verdad se prueba en un servidor.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use PiecesPHP\Terminal\CronJobTask;
use PiecesPHP\Terminal\FileLock;
use PiecesPHP\Terminal\TaskRunMapper;
use Terminal\Tasks\ProcessQueueTask;
use Terminal\Tasks\RunCronjobsTask;

CliActions::make('unit-tests:core/file-lock', function ($args) {

    echoTerminal("\e[33m[TEST:FileLock] Un cerrojo que dejó otro usuario se sustituye si nadie lo tiene\e[39m");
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
    $must = function (bool $done, string $what): void {
        if (!$done) {
            throw new \RuntimeException("no se pudo {$what}");
        }
    };

    $bench = sys_get_temp_dir() . '/zz-cerrojo-' . bin2hex(random_bytes(5));
    $path = "{$bench}/zz.lock";
    //Un archivo con ese modo exacto.
    $leave = function (string $file, int $mode) use ($must): void {
        $must((!file_exists($file) || unlink($file)) && touch($file) && chmod($file, $mode), "dejar {$file}");
        clearstatcache();
    };
    //Lo toma, dice cómo le fue y lo suelta.
    $try = function (string $file): string {
        [$state, $handle] = FileLock::acquire($file);
        if ($handle !== null) {
            //RETORNO-IGNORADO: si no se soltara, la comprobación siguiente lo vería ocupado.
            fclose($handle);
        }
        clearstatcache();
        return $state;
    };
    /** @return resource */
    $hold = function (string $file, string $mode) {
        $handle = fopen($file, $mode);
        if ($handle === false || !flock($handle, \LOCK_EX)) {
            throw new \RuntimeException("no se pudo ocupar {$file}");
        }
        return $handle;
    };
    $caught = [];
    set_error_handler(function (int $level, string $message) use (&$caught): bool {
        if ((error_reporting() & $level) !== 0) {
            $caught[] = $message;
        }
        return true;
    });

    try {
        $must(mkdir($bench, 0700), 'preparar el banco');
        $leave($path, 0444);
        if (is_writable($path)) {
            throw new \RuntimeException('esta suite no vale como root: abre para escribir un archivo 0444');
        }

        echoTerminal('[a] Un cerrojo');
        $must(unlink($path), 'quitar el archivo');
        $check($try($path) === FileLock::TAKEN && is_file($path), 'a1 si no hay archivo, lo crea y lo toma');
        [$state, $holder] = FileLock::acquire($path);
        $check($state === FileLock::TAKEN && $try($path) === FileLock::BUSY, 'a2 tomado por otro: ocupado');
        $must($holder !== null && fclose($holder), 'soltar el cerrojo');
        $check($try($path) === FileLock::TAKEN, 'a3 suelto, se vuelve a tomar');
        $leave($path, 0444);
        $before = fileinode($path);
        $check($try($path) === FileLock::TAKEN && is_writable($path) && (fileperms($path) & 0777) !== 0444, 'a4 el que no se abre para escribir, libre: se sustituye por uno propio', "{$before} → " . fileinode($path));
        $leave($path, 0444);
        $before = fileinode($path);
        $holder = $hold($path, 'r');
        $check($try($path) === FileLock::BUSY && fileinode($path) === $before, 'a5 el mismo, con alguien dentro: ocupado, y no se toca');
        $must(fclose($holder), 'soltar el ajeno');
        $leave($path, 0000);
        $check($try($path) === FileLock::UNUSABLE && file_exists($path), 'a6 ilegible: no se sabe si hay alguien dentro, y no se toca');
        $must(unlink($path) && touch("{$bench}/destino") && symlink("{$bench}/destino", $path), 'preparar el enlace');
        $check($try($path) === FileLock::UNUSABLE && FileLock::removeIfFree($path) === FileLock::UNUSABLE && is_link($path) && file_exists("{$bench}/destino"), 'a7 un enlace no se sigue ni se borra');
        $must(unlink($path) && symlink("{$bench}/no-existe", $path), 'preparar el enlace roto');
        $check($try($path) === FileLock::UNUSABLE && is_link($path) && !file_exists("{$bench}/no-existe"), 'a8 uno roto, tampoco, y no crea su destino');
        $must(unlink($path) && mkdir("{$bench}/cerrada", 0700), 'preparar la carpeta cerrada');
        $leave("{$bench}/cerrada/ajeno.lock", 0444);
        $must(chmod("{$bench}/cerrada", 0500), 'cerrar la carpeta');
        $check($try("{$bench}/cerrada/ajeno.lock") === FileLock::UNUSABLE && is_file("{$bench}/cerrada/ajeno.lock") && $try("{$bench}/cerrada/nuevo.lock") === FileLock::UNUSABLE, 'a9 en una carpeta sin escritura no se puede sustituir ni crear');
        $check($try("{$bench}/no-existe/zz.lock") === FileLock::UNUSABLE, 'a10 sin la carpeta, tampoco');
        $must(mkdir("{$bench}/carpeta.lock"), 'preparar la carpeta');
        $check($try("{$bench}/carpeta.lock") === FileLock::UNUSABLE && is_dir("{$bench}/carpeta.lock"), 'a11 una carpeta en su sitio no se toca');
        if (function_exists('posix_mkfifo')) {
            $must(posix_mkfifo("{$bench}/tuberia.lock", 0600), 'crear la tubería');
            $started = microtime(true);
            //En otro proceso y con tope: si se quedara esperando, la suite no terminaría.
            $code = 1;
            $output = [];
            //RETORNO-IGNORADO: `exec()` devuelve la última línea; lo que se lee es $output y $code.
            exec('timeout 5 ' . escapeshellarg(\PHP_BINARY) . ' -r ' . escapeshellarg('require $argv[1]; echo PiecesPHP\Terminal\FileLock::acquire($argv[2])[0], " ", PiecesPHP\Terminal\FileLock::removeIfFree($argv[2]);') . ' ' . escapeshellarg((string) (new \ReflectionClass(FileLock::class))->getFileName()) . ' ' . escapeshellarg("{$bench}/tuberia.lock"), $output, $code);
            $check($code === 0 && $output === ['unusable unusable'] && microtime(true) - $started < 4, 'a11b una tubería con nombre no cuelga la orden, ni se borra', "código {$code}: " . implode(' ', $output));
        }
        $refusal = new \ReflectionMethod(FileLock::class, 'refusal');
        $check($refusal->invoke(null, 1) === FileLock::BUSY && $refusal->invoke(null, 0) === FileLock::UNUSABLE && substr_count((string) file_get_contents((string) (new \ReflectionClass(FileLock::class))->getFileName()), 'LOCK_NB, $wouldBlock)') === 2, 'a13 un flock() que falla por el sistema de archivos no es «ocupado»');
        $check($caught === [], 'a12 ninguno de estos casos deja un aviso de PHP', implode(' | ', $caught));
        echoTerminal(' ');

        echoTerminal('[b] Concurrencia: varios procesos sobre un cerrojo que hay que sustituir en cada turno');
        $workers = 8;
        $seconds = 4;
        //Dentro, crea un testigo con «x», que falla si ya está: otro proceso está dentro a la vez. Al salir deja el cerrojo en
        //0444, así que el siguiente lo tiene que sustituir.
        $worker = "{$bench}/obrero.php";
        $must(file_put_contents($worker, <<<'PHP'
            <?php
            require $argv[1];
            [$lock, $witness, $until] = [$argv[2] . '/turno.lock', $argv[2] . '/testigo', (float) $argv[3]];
            $entered = $clashes = $lost = 0;
            while (microtime(true) < $until) {
                [$state, $handle] = PiecesPHP\Terminal\FileLock::acquire($lock);
                if ($handle === null) {
                    $lost += $state === PiecesPHP\Terminal\FileLock::UNUSABLE ? 1 : 0;
                    continue;
                }
                $entered++;
                $mine = @fopen($witness, 'x');
                $clashes += $mine === false ? 1 : 0;
                usleep(random_int(0, 60));
                if ($mine !== false) {
                    fclose($mine);
                    @unlink($witness);
                }
                @chmod($lock, 0444);
                fclose($handle);
            }
            echo json_encode([$entered, $clashes, $lost]);
            PHP) !== false, 'escribir el obrero');
        $must(mkdir("{$bench}/carrera", 0700), 'preparar la carrera');
        $source = (string) (new \ReflectionClass(FileLock::class))->getFileName();
        $until = microtime(true) + $seconds;
        $running = [];
        for ($i = 0; $i < $workers; $i++) {
            $process = proc_open([\PHP_BINARY, $worker, $source, "{$bench}/carrera", (string) $until], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if ($process === false) {
                throw new \RuntimeException('no se pudo lanzar un obrero');
            }
            $running[] = [$process, $pipes[1]];
        }
        $entered = [];
        $clashes = 0;
        $lost = 0;
        foreach ($running as [$process, $pipe]) {
            $counts = json_decode((string) stream_get_contents($pipe), true);
            //RETORNO-IGNORADO: ya se leyó entero.
            fclose($pipe);
            //RETORNO-IGNORADO: si un obrero murió, su recuento no llega y la comprobación de abajo cae.
            proc_close($process);
            if (is_array($counts) && count($counts) === 3) {
                $entered[] = (int) $counts[0];
                $clashes += (int) $counts[1];
                $lost += (int) $counts[2];
            }
        }
        echoTerminal("      | {$workers} procesos, {$seconds} s: " . array_sum($entered) . " turnos, {$clashes} choque(s), {$lost} sin poder usarlo");
        $check($clashes === 0, 'b1 nunca hay dos dentro', "{$clashes} choque(s)");
        //Uno de estos haría fallar run-cronjobs sin motivo. Con todos sustituyéndolo sin parar puede colarse alguno.
        $check($lost * 1000 < array_sum($entered), 'b3 y casi nunca se confunde «lo cambió otro» con «no se puede usar»', "{$lost} de " . array_sum($entered));
        $check(count($entered) === $workers && min($entered) > 0 && array_sum($entered) > 1000, 'b2 CANARIO: todos entraron, y muchas veces', (string) json_encode($entered));
        echoTerminal(' ');

        echoTerminal('[c] Las tareas programadas');
        $runs = new \ArrayObject();
        $task = function (string $name, string $directory, bool $success = true) use ($runs): CronJobTask {
            return CronJobTask::make("zz-cerrojo {$name}", function () use ($runs, $name, $success): array {
                $runs->append($name);
                return ['success' => $success, 'message' => 'zz'];
            })->setStateDirectory($directory);
        };
        $now = new \DateTime('2026-09-15 00:00');
        $must(mkdir("{$bench}/estado", 0700), 'preparar el estado');
        $foreign = $task('ajeno', "{$bench}/estado")->dailyAt('00:00');
        $leave($foreign->getLockPath(), 0444);
        $leave($foreign->getStatePath(), 0444);
        $result = $foreign->run($now);
        $check($result['status'] === CronJobTask::STATUS_EXECUTED && $runs->getArrayCopy() === ['ajeno'] && $foreign->getState()['lastResult'] === 'success', 'c1 con el cerrojo y el estado de otro, corre y guarda su estado', $result['status']);
        $must(chmod("{$bench}/estado", 0700) && mkdir("{$bench}/sin-escritura", 0500), 'preparar la carpeta sin escritura');
        $closed = $task('cerrada', "{$bench}/sin-escritura")->dailyAt('00:00');
        $good = $task('buena', "{$bench}/estado")->dailyAt('00:00');
        $bad = $task('fallida', "{$bench}/estado", false)->dailyAt('00:00');
        $all = RunCronjobsTask::runAll([$closed, $good, $bad], $now);
        $text = implode("\n", $all['lines']);
        foreach ($all['lines'] as $line) {
            echoTerminal("      | {$line}");
        }
        $check($runs->getArrayCopy() === ['ajeno', 'buena', 'fallida'] && str_contains($text, 'zz-cerrojo cerrada: sin estado escribible, no se ejecuta. No se puede escribir en ' . "{$bench}/sin-escritura:"), 'c2 la que no puede escribir su estado dice la ruta, y las demás corren igual', $text);
        $check($all['problem'] === '1 de 3 tareas no pueden escribir su estado y no se ejecutan: zz-cerrojo cerrada.', 'c3 y la orden falla, con esa línea', (string) $all['problem']);
        $check(RunCronjobsTask::runAll([$bad], $now)['problem'] === null && RunCronjobsTask::runAll([$good], $now)['problem'] === null && RunCronjobsTask::runAll([], $now)['problem'] === null, 'c4 una fallida, una ya hecha o ninguna no hacen fallar la orden');
        $unable = CronJobTask::make('zz-cerrojo cola', fn(): array => ['success' => false, 'message' => 'zz carpeta de turnos ajena', CronJobTask::RESULT_NO_PERMISSION => true])->setStateDirectory("{$bench}/estado");
        $all = RunCronjobsTask::runAll([$unable, $bad], $now);
        $check($all['problem'] === 'zz-cerrojo cola no pudo trabajar: zz carpeta de turnos ajena' && str_contains($all['lines'][0], 'zz-cerrojo cola: no pudo trabajar · zz carpeta de turnos ajena') && str_contains(implode("\n", $all['lines']), 'Se ejecutaron 1.'), 'c4b una que no pudo trabajar por permisos hace fallar la orden, dice por qué y no cuenta como ejecutada', implode("\n", $all['lines']));
        $check((string) RunCronjobsTask::runAll([$closed, $unable], $now)['problem'] === '1 de 2 tareas no pueden escribir su estado y no se ejecutan: zz-cerrojo cerrada. zz-cerrojo cola no pudo trabajar: zz carpeta de turnos ajena', 'c4c con las dos cosas, dice las dos');
        $holder = $hold($bad->getLockPath(), 'c');
        $check(RunCronjobsTask::runAll([$bad], $now)['problem'] === null, 'c5 una en curso, tampoco');
        $must(fclose($holder), 'soltarlo');
        $broken = new class('zz-cerrojo rota', fn(): array => []) extends CronJobTask {
            public function run(\DateTime $now): array
            {
                throw new \RuntimeException('zz-general');
            }
        };
        $check(RunCronjobsTask::runAll([$broken], $now)['problem'] === 'Ha ocurrido un error general: zz-general', 'c6 una excepción general, sí');
        $http = $closed->run($now);
        $check($http['status'] === CronJobTask::STATUS_NO_STATE && $http['message'] === 'Sin directorio de estado escribible: no se ejecuta.' && !str_contains((string) json_encode($http), $bench), 'c7 el resultado, que es también la respuesta de cron-jobs/run, no cambia ni lleva la ruta', (string) json_encode($http, \JSON_UNESCAPED_UNICODE));
        $warnings = count($caught);
        $absent = $task('sin carpeta', "{$bench}/sin-escritura/estado")->dailyAt('00:00')->run($now);
        $check($absent['status'] === CronJobTask::STATUS_NO_STATE && count($caught) === $warnings, 'c7b sin poder crear la carpeta de estado, igual, y sin el aviso de mkdir(), que en local corta las demás', implode(' | ', $caught));
        $main = (string) file_get_contents((string) (new \ReflectionClass(RunCronjobsTask::class))->getFileName());
        $check(preg_match('/if \(\$result\[\'problem\'\] !== null\) \{.*?STDERR.*?exit\(1\);/s', $main) === 1, 'c8 y sale con 1, diciéndolo también por la salida de error (por su código)');
        echoTerminal(' ');

        echoTerminal('[d] Los turnos de la cola');
        $aborted = ProcessQueueTask::processPending(0, null, "{$bench}/sin-escritura/turnos");
        $check($aborted['aborted'] && $aborted['reason'] === ProcessQueueTask::ABORTED_NO_TURN, 'd1 sin poder crear la carpeta de turnos: aborta y dice que es por eso', (string) json_encode($aborted));
        $aborted = ProcessQueueTask::processPending(0, null, "{$bench}/sin-escritura");
        $check($aborted['aborted'] && $aborted['reason'] === ProcessQueueTask::ABORTED_NO_TURN, 'd2 sin poder escribir en ella, igual');
        $must(mkdir("{$bench}/turnos", 0700) && symlink("{$bench}/turnos", "{$bench}/turnos-enlace") && touch("{$bench}/turnos/composer.lock"), 'preparar los turnos');
        $aborted = ProcessQueueTask::processPending(0, null, "{$bench}/turnos-enlace");
        $check($aborted['reason'] === ProcessQueueTask::ABORTED_NO_TURN && glob("{$bench}/turnos/*") === ["{$bench}/turnos/composer.lock"], 'd2b si la carpeta de turnos es un enlace a otra, no se usa ni se borra nada en ella');
        [$dead, $living, $mine] = ["{$bench}/turnos/1.lock", "{$bench}/turnos/2.lock", "{$bench}/turnos/3.lock"];
        foreach ([$dead, $living, $mine] as $turn) {
            $leave($turn, $turn === $mine ? 0664 : 0444);
        }
        $holder = $hold($living, 'r');
        $alive = (new \ReflectionMethod(ProcessQueueTask::class, 'withoutDeadTurns'))->invoke(null, [$dead, $living, $mine], $mine);
        clearstatcache();
        $check($alive === [$living, $mine] && !file_exists($dead) && file_exists($living), 'd3 un turno ajeno sin nadie se retira; uno con alguien, espera', (string) json_encode($alive));
        $must(fclose($holder), 'soltar el turno');
        $must(symlink("{$bench}/no-existe", "{$bench}/turnos/0_0.lock") && mkdir("{$bench}/turnos/0_1.lock"), 'preparar lo que no es un turno');
        $alive = (new \ReflectionMethod(ProcessQueueTask::class, 'withoutDeadTurns'))->invoke(null, ["{$bench}/turnos/0_0.lock", "{$bench}/turnos/0_1.lock", $mine], $mine);
        $check($alive === [$mine] && is_link("{$bench}/turnos/0_0.lock"), 'd3a un enlace o una carpeta con nombre de turno no bloquean la cola, ni se borran', (string) json_encode($alive));
        //El turno, desde que se ve: siempre tomado. Un observador que lo encuentre libre lo borraría, y habría dos colas.
        $turn = "{$bench}/turnos/9.lock";
        $observer = "{$bench}/observador.php";
        $must(file_put_contents($observer, '<?php while (!is_file($argv[2])) { $h = @fopen($argv[1], "r"); if ($h !== false) { if (flock($h, LOCK_EX | LOCK_NB) && fstat($h)["ino"] === (@stat($argv[1])["ino"] ?? null)) { echo "libre\n"; } fclose($h); } clearstatcache(); }') !== false, 'escribir el observador');
        $process = proc_open([\PHP_BINARY, $observer, $turn, "{$bench}/fin"], [1 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new \RuntimeException('no se pudo lanzar el observador');
        }
        usleep(150000);
        $take = new \ReflectionMethod(ProcessQueueTask::class, 'takeTurn');
        $release = new \ReflectionMethod(ProcessQueueTask::class, 'releaseTurn');
        $taken = 0;
        for ($i = 0; $i < 4000; $i++) {
            $handle = $take->invoke(null, $turn);
            $taken += $handle !== null && (fileperms($turn) & 0777) === 0664 ? 1 : 0;
            $release->invoke(null, $handle, $turn);
            clearstatcache();
        }
        $must(touch("{$bench}/fin"), 'parar el observador');
        $seen = substr_count((string) stream_get_contents($pipes[1]), 'libre');
        //RETORNO-IGNORADO: ya se leyó entero.
        fclose($pipes[1]);
        //RETORNO-IGNORADO: el observador ya dijo lo suyo; su código no aporta nada.
        proc_close($process);
        $check($taken === 4000 && $seen === 0 && glob("{$bench}/turnos/*.nuevo") === [], 'd3b un turno propio nunca se ve libre, nace en 0664 y no deja restos', "{$taken} tomados, {$seen} vistos libres");
        $check($caught === [], 'd4 y ningún aviso de PHP, que en local cortaría la orden', implode(' | ', $caught));
        $queue = (string) file_get_contents((string) (new \ReflectionClass(ProcessQueueTask::class))->getFileName());
        $check(preg_match('/[^>:\w]chmod\(\$/', $queue) === 0 && str_contains($queue, 'glob("{$lockDir}/[0-9]*_[0-9]*.lock")'), 'd4b la cola no hace chmod() de una ruta que otro pudo cambiar por un enlace, y solo mira sus propios turnos (por su código)');
        $check(preg_match('/\[\'reason\'\] === self::ABORTED_NO_TURN\) \{.{0,400}STDERR.{0,200}turnProblem\(\).{0,60}exit\(1\);\s*\}\s*if \(\$result\[\'aborted\'\]\) \{\s*return;/s', $queue) === 1 && str_contains(ProcessQueueTask::turnProblem(), basepath(ProcessQueueTask::TURNS_DIRECTORY)), 'd4c process-queue sale con 1, diciéndolo por la salida de error, solo si no hay dónde tomar turno; con demasiadas o sin que le llegue el turno, como antes (por su código)', ProcessQueueTask::turnProblem());
        $cronjobs = (string) file_get_contents(basepath('app/core/extensions/cronjobs.php'));
        $check(preg_match('/\$noTurn = \$result\[\'reason\'\] === [^\n]*ABORTED_NO_TURN;/', $cronjobs) === 1 && str_contains($cronjobs, 'CronJobTask::RESULT_NO_PERMISSION => $noTurn,'), 'd5b y solo eso lo declara como falta de permisos: con demasiadas o sin que le llegue el turno, como antes (por su código)');
        $check(preg_match('/\$aborted = \$noTurn\s*\? __\([^\n]*No se pudo tomar turno/', $cronjobs) === 1, 'd5 la tarea del cron no dice «otra ejecución tenía la cola» cuando no hay dónde tomar turno');
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        restore_error_handler();
        if (is_dir($bench)) {
            shell_exec('chmod -R u+rwX ' . escapeshellarg($bench) . ' && rm -rf ' . escapeshellarg($bench));
        }
        clearstatcache();
        $check(!file_exists($bench), 'z1 el banco se retiró');
        //Cada pasada de una tarea de prueba deja su línea en el libro de la instalación.
        $database = TaskRunMapper::tableExists() ? TaskRunMapper::model()->getDatabase() : null;
        if ($database !== null) {
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o borra o lanza. Lo que queda lo dice z2.
            $database->prepare('DELETE FROM `' . TaskRunMapper::TABLE . "` WHERE taskName LIKE 'zz-cerrojo %'")->execute();
            $left = $database->query('SELECT COUNT(*) FROM `' . TaskRunMapper::TABLE . "` WHERE taskName LIKE 'zz-cerrojo %'");
            $check($left !== false && (int) $left->fetchColumn() === 0, 'z2 y sus líneas del libro de tareas, también');
        }
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El cerrojo de las tareas programadas y de la cola: el que dejó otro usuario se sustituye si nadie lo tiene, y con ocho procesos a la vez nunca hay dos dentro. run-cronjobs falla si una tarea no puede escribir su estado, y la cola dice por qué no tomó turno.')->setEffects([CliActions::EFFECT_FILES, CliActions::EFFECT_DATABASE])->register();
