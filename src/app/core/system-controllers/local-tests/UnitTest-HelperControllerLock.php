<?php

//P324 (H276): construir un HelperController deja lock_assets como estaba, sea true o false. Se descubren por el nombre
//del archivo bajo src/app/classes, no por una lista escrita; el total esperado va abajo y la suite lo comprueba.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Distribution;
use Terminal\Shell;

CliActions::make('unit-tests:core/helper-controller-lock', function ($args) {

    echoTerminal("\e[33m[TEST:HelperControllerLock] Los HelperController dejan el candado de los estáticos como lo encontraron\e[39m");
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

    //Si cambia, se cambia a sabiendas: un módulo nuevo con su HelperController, o uno retirado.
    $expected = 25;
    $previous = get_config('lock_assets');
    //En un clon, los del framework son los del árbol de su etiqueta en el repositorio de distribución; los del proyecto, aparte.
    $frameworkOwn = function (): array {
        $root = Distribution::root();
        $mark = (string) @file_get_contents($root . '/' . Distribution::MARK_FILE);
        $project = (string) @file_get_contents($root . '/.piecesphp-proyecto');
        $tag = preg_match('/^etiqueta: (v\S+)$/m', $mark, $t) === 1 ? $t[1] : null;
        $dist = preg_match('/^repositorio de distribución: (.+)$/m', $project, $d) === 1 ? trim($d[1]) : null;
        if ($tag === null || $dist === null || !is_dir($dist . '/.git')) {
            return ['paths' => null, 'reason' => 'sin la etiqueta en ' . Distribution::MARK_FILE . ' o sin el repositorio de distribución de .piecesphp-proyecto en esta máquina'];
        }
        if (!Shell::processes()) {
            return ['paths' => null, 'reason' => Shell::processesReason()];
        }
        $out = [];
        $code = 1;
        //RETORNO-IGNORADO: lo que cuenta es el código y la lista que deja en $out.
        exec('git --no-optional-locks -C ' . escapeshellarg($dist) . ' ls-tree -r --name-only ' . escapeshellarg("refs/tags/{$tag}") . ' -- src/app/classes 2>/dev/null', $out, $code);
        $paths = array_values(array_map(fn(string $p): string => substr($p, strlen('src/')), array_filter($out, fn(string $p): bool => str_ends_with($p, '/HelperController.php'))));
        return $code === 0 && $paths !== [] ? ['paths' => $paths, 'reason' => null] : ['paths' => null, 'reason' => "la etiqueta {$tag} no está en el repositorio de distribución {$dist}"];
    };

    try {
        $classes = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(basepath('app/classes'), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getFilename() !== 'HelperController.php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) === 1) {
                $classes[str_replace('\\', '/', substr($file->getPathname(), strlen(basepath(''))))] = trim($namespace[1]) . '\\HelperController';
            }
        }
        ksort($classes);
        if (!Distribution::isDistribution()) {
            $check(count($classes) === $expected, "a0 se descubren {$expected} HelperController", (string) count($classes));
        } else {
            $own = $frameworkOwn();
            if ($own['paths'] === null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m a0: no se sabe cuáles son del framework ({$own['reason']}).");
            } else {
                $missing = array_values(array_diff($own['paths'], array_map(fn(string $p): string => ltrim($p, '/'), array_keys($classes))));
                $check($missing === [], 'a0 están los ' . count($own['paths']) . ' HelperController del framework de esta etiqueta (los del proyecto, ' . (count($classes) - count($own['paths']) + count($missing)) . ', aparte)', implode(', ', $missing));
            }
        }

        foreach ($classes as $path => $class) {
            $results = [];
            foreach ([true, false] as $state) {
                set_config('lock_assets', $state);
                new $class();
                $results[] = get_config('lock_assets') === $state;
            }
            $check($results === [true, true], "{$path}: true sigue true y false sigue false", json_encode($results) ?: '');
        }
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    } finally {
        set_config('lock_assets', $previous);
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('P324 (H276): construir cada HelperController de src/app/classes deja lock_assets como estaba (true y false); descubiertos por nombre de archivo, con el total esperado comprobado.')->setEffects([CliActions::EFFECT_NONE])->register();
