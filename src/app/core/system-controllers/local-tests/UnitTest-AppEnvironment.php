<?php

//P58: el entorno sale de environment.php y la cabecera Host ya no decide si la instalación es local.
//Los archivos de entorno de prueba viven en un temporal propio; el real no se toca.
//@areas nucleo

use PiecesPHP\Core\AppEnvironment;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/app-environment', function ($args) {

    //PAPEL SONDA: un arranque entero por `cli` en otro proceso; dice qué responde is_local() ahí.
    if (($args['papel'] ?? '') === 'sonda') {
        echoTerminal('SONDA ' . json_encode(['is_local' => is_local(), 'display_errors' => (bool) ini_get('display_errors')]));
        return ['success' => true, 'message' => 'sonda'];
    }

    echoTerminal("\e[33m[TEST:AppEnvironment] El entorno sale de la configuración, no de la cabecera Host\e[39m");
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

    $base = sys_get_temp_dir() . '/zz-app-environment-' . bin2hex(random_bytes(4));
    $write = function (string $name, string $content) use ($base): string {
        $path = "{$base}/{$name}";
        if (file_put_contents($path, $content) === false) {
            throw new \RuntimeException("No se puede escribir «{$path}».");
        }
        return $path;
    };
    $previousHost = $_SERVER['HTTP_HOST'] ?? null;
    $previousTerminal = $_SERVER['PCSPHP_TERMINAL_DATA'];
    //Fuera de la terminal: así es como decide una petición web.
    $asWeb = function (?string $host): void {
        $_SERVER['PCSPHP_TERMINAL_DATA']['isTerminal'] = false;
        if ($host === null) {
            unset($_SERVER['HTTP_HOST']);
        } else {
            $_SERVER['HTTP_HOST'] = $host;
        }
    };

    try {
        if (!mkdir($base, 0775, true)) {
            throw new \RuntimeException("No se puede crear «{$base}».");
        }
        $production = $write('production.php', "<?php\nreturn 'production';\n");
        $local = $write('local.php', "<?php\nreturn 'local';\n");
        $garbage = $write('garbage.php', "<?php\nreturn 'dev';\n");
        $notString = $write('not-string.php', "<?php\nreturn 1;\n");
        $throws = $write('throws.php', "<?php\nthrow new \\RuntimeException('zz');\n");

        //─── a · La cabecera Host no decide ─────────────────────────────────────────────────────────────
        echoTerminal('[a] La cabecera Host no decide');
        AppEnvironment::useForTesting($production);
        $asWeb('x.localhost');
        $check(is_local() === false, 'a1 entorno production + Host «x.localhost» → no es local');
        $asWeb('localhost');
        $check(is_local() === false, 'a2 entorno production + Host «localhost» → no es local');
        AppEnvironment::useForTesting($local);
        $asWeb('example.com');
        $check(is_local() === true, 'a3 entorno local + Host cualquiera → local');
        $asWeb(null);
        $check(is_local() === true, 'a4 entorno local sin Host → local');
        echoTerminal(' ');

        //─── b · Sin archivo o con basura: producción ───────────────────────────────────────────────────
        echoTerminal('[b] Sin archivo, o con un valor que no vale: producción');
        AppEnvironment::useForTesting("{$base}/no-existe.php");
        $check(app_environment() === 'production' && AppEnvironment::isConfigured() === false, 'b1 archivo ausente → production y «sin configurar»');
        foreach (['b2 «dev»' => $garbage, 'b3 un entero' => $notString, 'b4 un archivo que lanza' => $throws] as $name => $path) {
            AppEnvironment::useForTesting($path);
            $check(app_environment() === 'production' && AppEnvironment::isConfigured() === true, "{$name} → production");
        }
        echoTerminal(' ');

        //─── c · La terminal, como antes ────────────────────────────────────────────────────────────────
        echoTerminal('[c] En la terminal manda --local, como antes');
        AppEnvironment::useForTesting($production);
        $_SERVER['PCSPHP_TERMINAL_DATA'] = $previousTerminal;
        $_SERVER['PCSPHP_TERMINAL_DATA']['isTerminal'] = true;
        $_SERVER['PCSPHP_TERMINAL_DATA']['local'] = true;
        $check(is_local() === true, 'c1 terminal con --local → local aunque el entorno sea production');
        $_SERVER['PCSPHP_TERMINAL_DATA']['local'] = false;
        AppEnvironment::useForTesting($local);
        $check(is_local() === false, 'c2 terminal sin --local → no es local aunque el entorno sea local');
        echoTerminal(' ');

        //─── d · El manejador de errores no diverge ─────────────────────────────────────────────────────
        echoTerminal('[d] CustomSlimErrorHandler::isLocal() dice lo mismo que is_local()');
        $same = true;
        foreach ([[$production, 'x.localhost'], [$local, 'example.com'], ["{$base}/no-existe.php", 'localhost']] as [$path, $host]) {
            AppEnvironment::useForTesting($path);
            $asWeb($host);
            $same = $same && CustomSlimErrorHandler::isLocal() === is_local();
        }
        $check($same, 'd1 las dos respuestas coinciden en los tres casos');
        echoTerminal(' ');

        //─── f · El arranque (H272) ────────────────────────────────────────────────────────────────────
        echoTerminal('[f] El arranque decide display_errors por el entorno, no por el Host');
        AppEnvironment::useForTesting($production);
        $asWeb('zz.localhost');
        $check(AppEnvironment::isLocalAtBoot(false, false) === false, 'f1 web, entorno production + Host «zz.localhost» → no es local');
        AppEnvironment::useForTesting($local);
        $asWeb('example.com');
        $check(AppEnvironment::isLocalAtBoot(false, false) === true, 'f2 web, entorno local → local');
        $check(AppEnvironment::isLocalAtBoot(true, true) === true, 'f3 terminal con --local → local');
        $check(AppEnvironment::isLocalAtBoot(true, false) === false, 'f4 terminal sin --local → no es local aunque el archivo diga local');
        echoTerminal(' ');

        //─── g · Un guion de terminal (P493), en otro proceso: el arranque corre una vez por proceso; el hijo fija su
        //entorno con useForTesting() ANTES del arranque, que ya no relee otro archivo.
        echoTerminal('[g] Con el Host fijado antes del arranque decide el entorno; por `cli`, --local');
        $read = function (string $output): ?array {
            $found = preg_match('/^SONDA (\{.*\})$/m', $output, $match) === 1 ? json_decode($match[1], true) : null;
            return is_array($found) && is_bool($found['is_local'] ?? null) && is_bool($found['display_errors'] ?? null) ? $found : null;
        };
        $probe = "echo PHP_EOL . 'SONDA ' . json_encode(['is_local' => is_local(), 'display_errors' => (bool) ini_get('display_errors')]) . PHP_EOL;\n";
        $index = 0;
        foreach (['local' => $local, 'production' => $production, 'ausente' => "{$base}/no-existe.php"] as $envName => $envPath) {
            foreach ([[true, true], [true, false], [false, true], [false, false]] as [$withHost, $withFlag]) {
                $index++;
                $argv = $withHost ? ['guion.php', 'x'] : ['index.php', 'cli'];
                if ($withFlag) {
                    $argv[] = '--local';
                }
                $code = "<?php\n"
                    . 'require_once ' . var_export(basepath('app/core/psr4/PiecesPHP/Core/AppEnvironment.php'), true) . ";\n"
                    . '\\PiecesPHP\\Core\\AppEnvironment::useForTesting(' . var_export($envPath, true) . ");\n"
                    . 'chdir(' . var_export(basepath(''), true) . ");\n";
                if ($withHost) {
                    $code .= "\$_SERVER['HTTP_HOST'] = 'zz-guion.localhost';\n\$_SERVER['REQUEST_URI'] = '';\n\$_SERVER['SCRIPT_NAME'] = '';\n"
                        . '$argv = ' . var_export($argv, true) . ";\n"
                        . 'require ' . var_export(basepath('app/core/bootstrap.php'), true) . ";\n" . $probe;
                } else {
                    //`_list-actions` vuelve antes de despachar (como bin/check-routes). Sin --local la base no conecta y el
                    //arranque sale con un error: por eso la sonda va al cierre del proceso.
                    $argv[] = '_list-actions';
                    $code .= '$argv = ' . var_export($argv, true) . ";\n\$_SERVER['argv'] = \$argv;\n\$_SERVER['argc'] = count(\$argv);\n"
                        . "\$_SERVER['PHP_SELF'] = 'index.php';\n\$_SERVER['SCRIPT_NAME'] = 'index.php';\n\$_SERVER['SCRIPT_FILENAME'] = 'index.php';\n"
                        . 'register_shutdown_function(function () { ' . trim($probe) . " });\nob_start();\nrequire 'index.php';\nob_end_clean();\n";
                }
                $script = $write("guion-{$index}.php", $code);
                $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
                $found = $read($output);
                $expected = $withHost ? $envName === 'local' : $withFlag;
                $name = sprintf('g%d entorno %s, %s, %s → %s', $index, $envName, $withHost ? 'Host fijado' : '`index.php cli`', $withFlag ? 'con --local' : 'sin --local', $expected ? 'local' : 'no es local');
                $detail = $found === null ? 'sin respuesta: ' . mb_substr(trim($output), -300) : json_encode($found);
                $check($found !== null && $found['is_local'] === $expected && $found['display_errors'] === $expected, "{$name}, y display_errors igual", (string) $detail);
            }
        }
        $cliOutput = (string) shell_exec('cd ' . escapeshellarg(basepath('')) . ' && ' . escapeshellarg(PHP_BINARY) . ' index.php cli --local unit-tests:core/app-environment papel=sonda 2>&1');
        $cli = $read($cliOutput);
        $check(($cli['is_local'] ?? null) === true, 'g13 `cli --local` por la rama normal, sin guion → local', var_export($cli, true) . ' ' . mb_substr(trim($cliOutput), -200));
        echoTerminal(' ');

        //─── e · Esta instalación ───────────────────────────────────────────────────────────────────────
        echoTerminal('[e] Esta instalación');
        AppEnvironment::useForTesting(null);
        $check(app_environment() === 'local' && AppEnvironment::isConfigured(), 'e1 environment.php de esta máquina dice local', app_environment());
        $check(get_config('environment') === app_environment(), 'e2 el arranque lo dejó en la configuración (environment)', var_export(get_config('environment'), true));

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        AppEnvironment::useForTesting(null);
        $_SERVER['PCSPHP_TERMINAL_DATA'] = $previousTerminal;
        if ($previousHost === null) {
            unset($_SERVER['HTTP_HOST']);
        } else {
            $_SERVER['HTTP_HOST'] = $previousHost;
        }
        foreach (['production.php', 'local.php', 'garbage.php', 'not-string.php', 'throws.php', ...array_map(fn(int $i) => "guion-{$i}.php", range(1, 12))] as $name) {
            if (is_file("{$base}/{$name}")) {
                //RETORNO-IGNORADO: limpieza del temporal propio de la prueba.
                @unlink("{$base}/{$name}");
            }
        }
        if (is_dir($base)) {
            //RETORNO-IGNORADO: limpieza del temporal propio de la prueba.
            @rmdir($base);
        }
        $check(!is_dir($base), 'z1 limpieza del temporal propio');
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('P58: el entorno sale de environment.php; la cabecera Host ya no decide si la instalación es local.')->setEffects([CliActions::EFFECT_FILES])->register();
