<?php

//bin/cli pone tope de memoria a las suites y a gates, y a ninguna otra acción. El PHP que arranca es uno de mentira: apunta con
//qué se le llama y, en m2, pide memoria hasta 200 MB y se detiene solo, así que sin la guarda no ahoga el equipo.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Shell;

CliActions::make('unit-tests:core/cli-memory-limit', function ($args) {

    echoTerminal("\e[33m[TEST:CliMemoryLimit] Las suites arrancan con tope de memoria\e[39m");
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

    if (!Shell::processes()) {
        echoTerminal("   \e[33m" . Shell::NOT_APPLICABLE . ': ' . Shell::processesReason() . "\e[39m");
    } else {
        $folder = rtrim((string) realpath(sys_get_temp_dir()), '/') . '/zz-cli-memory-' . bin2hex(random_bytes(4));
        $fake = "{$folder}/php";
        $bomb = "{$folder}/bomb.php";
        try {
            $isReady = mkdir($folder, 0700)
                && file_put_contents($bomb, '<?php $held = []; for ($i = 0; $i < 200; $i++) { $held[] = str_repeat("x", 1048576); } echo "NO MURIO";') !== false
            //Lo que va delante de index.php son las opciones de PHP; con ZZ_BOMB, se las pasa a uno de verdad.
                && file_put_contents($fake, "#!/bin/bash\noptions=()\nwhile [ \$# -gt 0 ] && [ \"\$1\" != index.php ]; do options+=(\"\$1\"); shift; done\nif [ -n \"\$ZZ_BOMB\" ]; then exec " . escapeshellarg(\PHP_BINARY) . " -d display_errors=1 -d log_errors=0 \"\${options[@]}\" " . escapeshellarg($bomb) . "; fi\necho \"[\${options[*]}] \$*\"\n") !== false
                && chmod($fake, 0700);
            $check($isReady, 'm0 el PHP de mentira está listo');
            $run = function (string $arguments, string $environment = '') use ($fake): string {
                return trim((string) shell_exec('env -u PCSPHP_CLI_MEMORY PCSPHP_PHP_BIN=' . escapeshellarg($fake) . " {$environment} " . escapeshellarg(dirname(basepath()) . '/bin/cli') . " {$arguments} 2>&1"));
            };
            $cases = [
                'una suite' => ['unit-tests:zz a=1', '', '[-d memory_limit=2G] index.php cli --local unit-tests:zz a=1'],
                'gates' => ['gates only=zz', '', '[-d memory_limit=2G] index.php cli --local gates only=zz'],
                'con otro tope' => ['unit-tests:zz', 'PCSPHP_CLI_MEMORY=64M', '[-d memory_limit=64M] index.php cli --local unit-tests:zz'],
                'con el tope vacío, el de siempre' => ['unit-tests:zz', 'PCSPHP_CLI_MEMORY=', '[-d memory_limit=2G] index.php cli --local unit-tests:zz'],
                'otra acción, sin tope' => ['db-backup gz=no', '', '[] index.php cli --local db-backup gz=no'],
                'otra acción que nombra una suite, sin tope' => ['zz only=unit-tests:zz', 'PCSPHP_CLI_MEMORY=64M', '[] index.php cli --local zz only=unit-tests:zz'],
                'sin acción, sin tope' => ['', '', '[] index.php cli --local'],
                'un argumento con espacios llega entero' => ["unit-tests:zz 'a=1  2'", '', '[-d memory_limit=2G] index.php cli --local unit-tests:zz a=1  2'],
            ];
            foreach ($cases as $name => [$arguments, $environment, $expected]) {
                $found = $run($arguments, $environment);
                $check($found === $expected, "m1 {$name}", $found);
            }
            $said = $run('unit-tests:zz', 'ZZ_BOMB=1 PCSPHP_CLI_MEMORY=64M');
            $check(str_contains($said, 'Allowed memory size of 67108864 bytes exhausted') && !str_contains($said, 'NO MURIO'), 'm2 DISCRIMINANTE: una suite que pide memoria sin parar muere sola y lo dice', mb_substr($said, 0, 200));
            $said = $run('unit-tests:zz', 'ZZ_BOMB=1 PCSPHP_CLI_MEMORY=512M');
            $check($said === 'NO MURIO', 'm3 CANARIO: con sitio de sobra, la misma termina', mb_substr($said, 0, 200));
        } catch (\Throwable $e) {
            $check(false, 'x9 la suite terminó sin excepciones', $e->getMessage());
        } finally {
            foreach ([$fake, $bomb] as $file) {
                //RETORNO-IGNORADO: z1 comprueba que la carpeta ya no está.
                @unlink($file);
            }
            //RETORNO-IGNORADO: como la anterior.
            @rmdir($folder);
            $check(!is_dir($folder), 'z1 el temporal se borró');
        }
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('bin/cli arranca las suites y gates con un tope de memoria, que se cambia con PCSPHP_CLI_MEMORY, y las demás acciones sin él.')->setEffects([CliActions::EFFECT_FILES])->register();
