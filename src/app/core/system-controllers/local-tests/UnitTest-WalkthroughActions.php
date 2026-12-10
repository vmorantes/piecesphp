<?php

//Los caminos de fallo de la comprobación 79 (ADR 0098): piezas y línea base sintéticas en un temporal propio, sin tocar
//las del repositorio. Cada caso lleva su contraste: sin el defecto, el mismo método no falla.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\WalkthroughActions;

CliActions::make('unit-tests:core/walkthrough-actions', function ($args) {

    echoTerminal("\e[33m[TEST:walkthrough-actions] Los caminos de fallo de la comprobación 79\e[39m");
    echoTerminal('');

    //Cada resultado: [pasó, nombre, detalle], o [null, título]; se imprimen al final (sin closures llamadas por variable).
    $results = [];
    $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    $temporal = sys_get_temp_dir() . '/zz-suite-walkthrough-actions-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $runner = "'use strict'\nconst NO_SON_RECORRIDOS = new Set(['corredor.js', 'ayudante.js'])\n";
    $files = [
        'buena/corredor.js' => $runner,
        'buena/ayudante.js' => "module.exports = { duerme }\n",
        'buena/pieza-corta.js' => "const pieza = 'zz-corta'\nconst archivos = []\n//const acciones = ['zz-comentada']\nconst acciones = [\n    'zz-uno',\n    \"zz-dos\",\n]\nconst casos = []\nmodule.exports = { pieza, archivos, acciones, casos }\n",
        'buena/pieza-otra.js' => "const acciones = ['zz-no']\nconst otras = ['zz-si']\nmodule.exports = { pieza: 'zz-otra', archivos: [], acciones: otras, casos: [] }\n",
        'rota/corredor.js' => $runner,
        'rota/pieza-corta.js' => "const pieza = 'zz-corta'\nconst acciones = ['zz-uno']\nmodule.exports = { pieza, acciones }\n",
        'rota/pieza-rota.js' => "module.exports = { pieza: 'zz-rota', acciones: lista() }\n",
        'sin-ayudante/corredor.js' => "const NO_SON_RECORRIDOS = new Set(['corredor.js'])\n",
        'sin-ayudante/ayudante.js' => "module.exports = { duerme }\n",
        'sin-ayudante/pieza-corta.js' => "const pieza = 'zz-corta'\nconst acciones = ['zz-uno']\nmodule.exports = { pieza, acciones }\n",
        'base-mal.json' => json_encode(['count' => 2, 'missing' => ['zz-accion-vieja']]),
        'base-bien.json' => json_encode(['count' => 1, 'missing' => ['zz-accion-vieja']]),
    ];
    $written = mkdir($temporal, 0700);
    foreach (['buena', 'rota', 'sin-ayudante'] as $folder) {
        $written = $written && mkdir($temporal . '/' . $folder, 0700);
    }
    foreach ($files as $relative => $content) {
        $written = $written && file_put_contents($temporal . '/' . $relative, (string) $content) !== false;
    }
    $results[] = [$written, '0a el temporal propio se escribe: ' . $temporal, ''];
    $results[] = [WalkthroughActions::canary() === null, '0b el canario del lector ve', (string) WalkthroughActions::canary()];

    $action = ['methods' => ['POST'], 'why' => 'método POST', 'origins' => ['zz.js:1 (petición JS)']];
    $actions = ['zz-accion-nueva' => $action, 'zz-accion-vieja' => $action];
    $registered = ['zz-accion-nueva', 'zz-accion-vieja', 'zz-ruta-real'];
    $both = ['count' => 2, 'missing' => ['zz-accion-nueva', 'zz-accion-vieja']];
    $old = ['count' => 1, 'missing' => ['zz-accion-vieja']];

    $results[] = [null, '[1] Una acción nueva sin recorrido, fuera de la línea base', ''];
    $new = WalkthroughActions::compare($actions, [], $old, $registered);
    $results[] = [count(array_filter($new['failures'], static fn (string $line): bool => str_contains($line, 'acción sin recorrido: `zz-accion-nueva`'))) === 1, '1a DISCRIMINANTE: cae por `zz-accion-nueva`', implode(' | ', $new['failures'])];
    $known = WalkthroughActions::compare($actions, [], $both, $registered);
    $results[] = [$known['failures'] === [], '1b contraste: con las dos en la línea base, no cae', implode(' | ', $known['failures'])];

    $results[] = [null, '[2] Una pieza que nombra una ruta que no existe', ''];
    $missingRoute = WalkthroughActions::compare($actions, ['p.js' => ['zz-no-existe']], $both, $registered);
    $results[] = [count(array_filter($missingRoute['failures'], static fn (string $line): bool => str_contains($line, '`zz-no-existe`, que no es una ruta registrada'))) === 1, '2a DISCRIMINANTE: cae por `zz-no-existe`', implode(' | ', $missingRoute['failures'])];
    $realRoute = WalkthroughActions::compare($actions, ['p.js' => ['zz-ruta-real']], $both, $registered);
    $results[] = [$realRoute['failures'] === [], '2b contraste: con una ruta registrada, no cae', implode(' | ', $realRoute['failures'])];

    $results[] = [null, '[3] Una línea base cuyo «count» no es el tamaño de su lista', ''];
    $error = null;
    WalkthroughActions::loadBaseline($root, $error, $temporal . '/base-mal.json');
    $results[] = [is_string($error) && str_contains($error, '«count» dice 2 y «missing» tiene 1'), '3a DISCRIMINANTE: count 2 con una acción cae', (string) $error];
    $error = null;
    $loaded = WalkthroughActions::loadBaseline($root, $error, $temporal . '/base-bien.json');
    $results[] = [$error === null && $loaded === $old, '3b contraste: count 1 con una acción se lee sin error', (string) $error];

    $results[] = [null, '[4] La forma abreviada, la constante exportada y el criterio del corredor', ''];
    $good = WalkthroughActions::pieces($root, $temporal . '/buena');
    $short = WalkthroughActions::PIECES_RELATIVE_DIR . '/pieza-corta.js';
    $other = WalkthroughActions::PIECES_RELATIVE_DIR . '/pieza-otra.js';
    $results[] = [($good['pieces'][$short] ?? null) === ['zz-uno', 'zz-dos'], '4a DISCRIMINANTE: `module.exports = { pieza, archivos, acciones, casos }` da sus dos acciones, no la comentada', json_encode($good['pieces'][$short] ?? null)];
    $results[] = [($good['pieces'][$other] ?? null) === ['zz-si'], '4b DISCRIMINANTE: `acciones: otras` lee la constante exportada, no `acciones`', json_encode($good['pieces'][$other] ?? null)];
    $results[] = [$good['failures'] === [] && count($good['pieces']) === 2, '4c el ayudante que el corredor excluye no es una pieza ni un fallo', implode(' | ', $good['failures'])];
    $noHelper = WalkthroughActions::pieces($root, $temporal . '/sin-ayudante');
    $results[] = [count(array_filter($noHelper['failures'], static fn (string $line): bool => str_contains($line, 'ayudante.js: no se lee como pieza'))) === 1, '4d contraste: si el corredor no lo excluye, el ayudante se lee como pieza y cae', implode(' | ', $noHelper['failures'])];

    $results[] = [null, '[5] Una pieza que no se lee', ''];
    $broken = WalkthroughActions::pieces($root, $temporal . '/rota');
    $results[] = [count(array_filter($broken['failures'], static fn (string $line): bool => str_contains($line, 'pieza-rota.js: no se lee como pieza'))) === 1, '5a DISCRIMINANTE: `acciones: lista()` cae, no se salta', implode(' | ', $broken['failures'])];
    $results[] = [array_keys($broken['pieces']) === [$short], '5b contraste: la pieza legible de la misma carpeta se lee', json_encode(array_keys($broken['pieces']))];

    $results[] = [null, '[6] Una acción de la línea base que gana recorrido', ''];
    $gained = WalkthroughActions::compare($actions, ['p.js' => ['zz-accion-vieja']], $both, $registered);
    $results[] = [$gained['failures'] === [] && count(array_filter($gained['notices'], static fn (string $line): bool => str_contains($line, 'zz-accion-vieja'))) === 1, '6a DISCRIMINANTE: avisa por `zz-accion-vieja` y no falla', implode(' | ', [...$gained['failures'], ...$gained['notices']])];
    $results[] = [$known['notices'] === [], '6b contraste: sin ganar recorrido no avisa', implode(' | ', $known['notices'])];

    $cleaned = true;
    foreach (array_reverse(array_keys($files)) as $relative) {
        $cleaned = $cleaned && (!is_file($temporal . '/' . $relative) || unlink($temporal . '/' . $relative));
    }
    foreach (['buena', 'rota', 'sin-ayudante', ''] as $folder) {
        $path = rtrim($temporal . '/' . $folder, '/');
        $cleaned = $cleaned && (!is_dir($path) || rmdir($path));
    }
    $results[] = [$cleaned && !file_exists($temporal), '7 el temporal propio se borra entero', $temporal];

    $passed = 0;
    $failed = 0;
    foreach ($results as [$ok, $name, $detail]) {
        if ($ok === null) {
            echoTerminal($name);
        } elseif ($ok) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
    }
    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La comprobación 79 (ADR 0098): una acción nueva sin recorrido, una ruta inexistente, un count que no cuadra y una pieza ilegible caen; la forma abreviada se lee y lo que gana recorrido avisa.')->setEffects([CliActions::EFFECT_FILES])->register();
