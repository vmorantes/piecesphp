<?php

//bin/navegador para con su mensaje antes de lanzar node: sin la plana, que la distribución no lleva, y con --base sin
//valor (H716 B6). Corre una copia del guion en un temporal propio que imita un clon, con un puppeteer-core de mentira.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/navegador-arguments', function ($args) {

    echoTerminal("\e[33m[TEST:NavegadorArguments] bin/navegador dice qué falta en vez de caer en node\e[39m");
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

    $proyecto = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $guion = "{$proyecto}/bin/navegador";
    $nodo = trim((string) shell_exec('command -v node 2>/dev/null'));
    if (!$check(is_file($guion) && $nodo !== '', '0a CANARIO: hay bin/navegador y node', $nodo === '' ? 'sin node en el PATH' : '')) {
        return $balance();
    }

    $temporal = tempnam(sys_get_temp_dir(), 'pcs-navegador-');
    if (!$check(is_string($temporal) && unlink($temporal) && mkdir($temporal, 0700), '0b CANARIO: hay un temporal propio')) {
        return $balance();
    }
    //Corre la copia con el entorno limpio de las variables que cambiarían el camino; devuelve código y salida juntas.
    $corre = function (array $argumentos) use ($temporal): array {
        $orden = 'env -u PCSPHP_WALK_BASE PCSPHP_NAVEGADOR_PERFIL=' . escapeshellarg("{$temporal}/perfil") . ' '
            . escapeshellarg("{$temporal}/bin/navegador") . ' ' . implode(' ', array_map('escapeshellarg', $argumentos)) . ' 2>&1';
        $salida = [];
        $codigo = 0;
        //RETORNO-IGNORADO: lo que decide es el código de salida y la salida entera, que llegan por referencia.
        exec($orden, $salida, $codigo);
        return [$codigo, implode("\n", $salida)];
    };

    try {
        //El clon de mentira: el guion, recorrer.js y lo que carga, sin la plana, y un puppeteer-core que no lanza nada.
        $montado = true;
        foreach (['bin/tools/navegador', 'node_modules/puppeteer-core'] as $carpeta) {
            $montado = $montado && mkdir("{$temporal}/{$carpeta}", 0700, true);
        }
        $montado = $montado && copy($guion, "{$temporal}/bin/navegador") && chmod("{$temporal}/bin/navegador", 0700);
        foreach (['recorrer.js', 'recetas.js', 'enmascarado.js', 'marca.js'] as $archivo) {
            $montado = $montado && copy("{$proyecto}/bin/tools/navegador/{$archivo}", "{$temporal}/bin/tools/navegador/{$archivo}");
        }
        $montado = $montado
            && file_put_contents("{$temporal}/node_modules/puppeteer-core/package.json", '{"name":"puppeteer-core","main":"index.js"}') !== false
            && file_put_contents("{$temporal}/node_modules/puppeteer-core/index.js", "module.exports = { launch: () => { throw new Error('puppeteer de mentira') } }\n") !== false
            && file_put_contents("{$temporal}/.piecesphp-distribution", '') !== false;
        if ($check($montado, '0c CANARIO: el clon de mentira queda montado')) {
            [$codigo, $salida] = $corre(['--help']);
            $check($codigo === 0 && str_contains($salida, 'Uso: bin/navegador'), '0d CANARIO: la copia arranca y da su ayuda', "código {$codigo}");

            echoTerminal('');
            echoTerminal('[a] --por-secciones sin la plana dice qué falta y cómo tenerla');
            [$codigo, $salida] = $corre(['--por-secciones', "{$temporal}/plana"]);
            $check($codigo === 2 && str_contains($salida, 'recorrido-por-secciones.js') && str_contains($salida, 'no viaja en la distribución'), 'a1 sale con 2 y nombra el archivo que falta y de dónde sacarlo', "código {$codigo}: {$salida}");
            $check(!str_contains($salida, 'Cannot find module'), 'a2 sin el volcado de node', $salida);

            echoTerminal('');
            echoTerminal('[b] --base sin valor para con su mensaje');
            foreach (['b1' => ['--base'], 'b2' => ['--base', '--pantallas', './'], 'b3' => ['--base', '']] as $caso => $argumentos) {
                [$codigo, $salida] = $corre($argumentos);
                $check($codigo === 2 && str_contains($salida, '--base necesita un valor'), "{$caso} «" . implode(' ', $argumentos) . "» sale con 2 y lo dice", "código {$codigo}: {$salida}");
            }
            [$codigo, $salida] = $corre(['--por-secciones', '--base', 'http://127.0.0.1:9/', "{$temporal}/plana"]);
            $check(!str_contains($salida, '--base necesita un valor') && str_contains($salida, 'recorrido-por-secciones.js'), 'b4 con valor no se queja y sigue hasta la plana que falta', $salida);
        }
    } finally {
        //RETORNO-IGNORADO: lo comprueba z1, que mira si el temporal sigue ahí.
        exec('rm -rf ' . escapeshellarg($temporal));
    }
    $check(!file_exists($temporal), 'z1 el temporal se retira');

    return $balance();

})->setDescription('bin/navegador, en una copia que imita un clon: --por-secciones sin la plana sale con 2 y dice qué falta y cómo tenerla, sin el «Cannot find module» de node; --base sin valor sale con 2 con su mensaje. Escribe y retira un temporal propio.')->setEffects([CliActions::EFFECT_FILES])->register();
