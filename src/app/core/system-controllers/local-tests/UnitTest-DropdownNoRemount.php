<?php

//Un desplegable del tema no se desmonta para volver a montarlo: dropdown('destroy') deja su envoltura y su menú, y el
//siguiente montaje añade un segundo .menu que ya no cierra ni al elegir ni al pulsar fuera (JRS, el centro de IA).
//@areas src/app/ src/statics/
//@lane alone recorre src/ entero, también donde otras crean y borran carpetas

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/dropdown-no-remount', function ($args) {

    echoTerminal("\e[33m[TEST:DropdownNoRemount] Ningún desplegable del tema se desmonta para montarlo otra vez\e[39m");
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

    $pattern = '/\.dropdown\(\s*[\'"]destroy[\'"]/';
    $src = rtrim(str_replace('\\', '/', (string) realpath(basepath(''))), '/');
    $roots = [$src . '/app', $src . '/statics'];
    //El componente del tema y las librerías de terceros usan destroy por dentro; solo se mira el código propio.
    $skip = '#/(vendor|node_modules|plugins|fomantic[^/]*|semantic)/|\.min\.js$#';

    $canaryHits = preg_match($pattern, "$('.x').dropdown('destroy')") + preg_match($pattern, '$(s).dropdown( "destroy" )');
    $check($canaryHits === 2 && preg_match($pattern, "dropdown('set selected', 'destroy')") === 0, 'c0 canario: el patrón ve las dos formas de comillas y no confunde un valor llamado «destroy»');

    $files = 0;
    $hits = [];
    foreach ($roots as $root) {
        if (!is_dir($root)) {
            continue;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (!$file->isFile() || $file->isLink() || !preg_match('/\.(js|php)$/', $path) || preg_match($skip, $path) || str_contains($path, '/local-tests/')) {
                continue;
            }
            $files++;
            $content = (string) file_get_contents($path);
            if (preg_match($pattern, $content) === 1) {
                foreach (explode("\n", $content) as $number => $line) {
                    if (preg_match($pattern, $line) === 1) {
                        $hits[] = substr($path, strlen($src) + 1) . ':' . ($number + 1);
                    }
                }
            }
        }
    }
    echoTerminal("   universo: {$files} archivo(s) .js y .php propios de src/app y src/statics (sin vendor, plugins, el tema ni local-tests)");
    $check($files > 100, 'c1 el universo no está vacío (el instrumento ve archivos)', (string) $files);
    $check($hits === [], 'c2 DISCRIMINANTE: ningún dropdown(\'destroy\') en el código propio (se cambian las opciones del <select> y el componente rehace su menú solo)', implode(', ', $hits));

    echoTerminal('');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Ningún desplegable del tema se desmonta (dropdown(\'destroy\')) para volver a montarlo: deja un segundo .menu y ya no cierra. Lee el código propio de src/app y src/statics, sin escribir nada.')->setEffects([CliActions::EFFECT_NONE])->register();
