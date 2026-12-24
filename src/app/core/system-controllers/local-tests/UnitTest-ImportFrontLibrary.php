<?php

//import_front_library() quita al reimportar los archivos de los plugins que salen: si quita uno que otro plugin importado
//sigue pidiendo, la página pierde esa hoja (P173: las páginas de acceso perdían ui-pcs.css).
//@areas nucleo

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/import-front-library', function ($args) {

    echoTerminal("\e[33m[TEST:ImportFrontLibrary] Reimportar una librería no quita lo que otro plugin importado sigue pidiendo\e[39m");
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

    //Los archivos de verdad del panel: el compartido (ui-pcs.css) y el exclusivo de adminStyle (admin_app_base.css).
    $adminStyle = get_config('default_assets')['app_libraries']['plugins']['adminStyle']['css'] ?? [];
    $shared = 'statics/core/css/ui-pcs.css';
    $exclusive = 'statics/core/css/admin_app_base.css';
    $expected = in_array($shared, $adminStyle, true) && in_array($exclusive, $adminStyle, true);
    $check($expected, 'p0 adminStyle trae ui-pcs.css y admin_app_base.css', json_encode($adminStyle) ?: '');
    if (!$expected) {
        echoTerminal("\e[31m BALANCE FINAL: {$passed}/" . ($passed + $failed) . " PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => false, 'message' => 'adminStyle no es el esperado'];
    }

    //Librerías propias de la suite (la guarda vale para cualquier librería), y todo se restaura al final.
    $savedDefaults = get_config('default_assets');
    $savedGlobals = get_config('global_assets');
    $savedImported = get_config('imported_assets');
    $savedRequireds = get_config('global_requireds_assets');
    $defaults = $savedDefaults;
    $defaults['zz-gates-panel'] = ['plugins' => [
        'wide' => ['css' => $adminStyle],
        'base' => ['css' => [$shared]],
    ]];
    $defaults['zz-gates-other'] = ['plugins' => [
        'base' => ['css' => [$shared]],
    ]];
    //Un plugin que se llama como otra librería: con $all, el bucle pisaba $name y el borrado miraba la lista de ESA otra.
    $defaults['zz-gates-all'] = ['plugins' => [
        'wide' => ['css' => [$exclusive]],
        'zz-gates-other' => ['css' => [$exclusive]],
    ]];
    $reset = function () use ($defaults, $savedGlobals, $savedImported): void {
        set_config('default_assets', $defaults);
        $globals = is_array($savedGlobals) ? $savedGlobals : [];
        foreach (['css', 'js', 'font'] as $type) {
            $globals[$type] = array_values(array_filter($globals[$type] ?? [], fn($file) => !in_array($file, ['statics/core/css/ui-pcs.css', 'statics/core/css/admin_app_base.css'], true)));
        }
        set_config('global_assets', $globals);
        $imported = is_array($savedImported) ? $savedImported : [];
        unset($imported['zz-gates-panel'], $imported['zz-gates-other'], $imported['zz-gates-all']);
        set_config('imported_assets', $imported);
    };
    $has = fn(string $file): bool => has_global_asset($file, 'css') !== false;
    $count = fn(string $file): int => count(array_filter(get_config('global_assets')['css'] ?? [], fn($item) => $item === $file));

    try {

        echoTerminal('[1/9] Del panel a la base');
        $reset();
        import_front_library('zz-gates-panel', ['wide']);
        import_front_library('zz-gates-panel', ['base']);
        $check($has($shared), 'a1 ui-pcs.css SIGUE en los globales: lo pide el plugin que queda');
        $check(!$has($exclusive), 'a2 admin_app_base.css NO: era exclusivo del que sale');
        echoTerminal(' ');

        echoTerminal('[2/9] De la base al panel, y la misma lista dos veces');
        $reset();
        import_front_library('zz-gates-panel', ['base']);
        import_front_library('zz-gates-panel', ['wide']);
        $check($has($shared) && $has($exclusive), 'b1 el orden inverso deja los dos');
        $reset();
        import_front_library('zz-gates-panel', ['wide']);
        import_front_library('zz-gates-panel', ['wide']);
        $check($count($shared) === 1 && $count($exclusive) === 1, 'c1 importar dos veces la misma lista no duplica ningún archivo', "{$count($shared)} y {$count($exclusive)}");
        echoTerminal(' ');

        echoTerminal('[3/9] Otra librería que pide el mismo archivo');
        $reset();
        import_front_library('zz-gates-other', ['base']);
        import_front_library('zz-gates-panel', ['wide']);
        import_front_library('zz-gates-panel', []);
        $check($has($shared), 'd1 ui-pcs.css sigue: lo pide un plugin de OTRA librería');
        $check(!$has($exclusive), 'd2 y el exclusivo se quita');
        echoTerminal(' ');

        echoTerminal('[4/9] Quitar a mano un archivo de un plugin y reimportar');
        $reset();
        import_front_library('zz-gates-panel', ['wide']);
        remove_global_asset($exclusive, 'css');
        $quitado = !$has($exclusive);
        import_front_library('zz-gates-panel', ['wide']);
        $check($quitado && $has($exclusive), 'e1 el archivo vuelve: reimportar pasa otra vez los del plugin por add_global_assets()');
        echoTerminal(' ');

        echoTerminal('[5/9] Con $all, un plugin que se llama como otra librería');
        $reset();
        import_front_library('zz-gates-other', ['base']);
        import_front_library('zz-gates-all', [], true);
        $check(in_array('base', get_config('imported_assets')['zz-gates-other'] ?? [], true) && $has($shared), 'f1 la otra librería conserva su plugin y su archivo: el borrado mira la lista de la que se importa');
        echoTerminal(' ');

        echoTerminal('[6/9] import_datatables() con un plugin que no existe');
        set_config('default_assets', $savedDefaults);
        $entriesFile = rtrim((string) constant('LOG_ERRORS_PATH'), '/\\') . '/' . \PiecesPHP\Core\CustomErrorsHandlers\GenericHandler::FILE_ENTRIES;
        $before = is_file($entriesFile) ? (int) filesize($entriesFile) : 0;
        import_datatables(['zz-plugin-inexistente']);
        $after = is_file($entriesFile) ? (string) file_get_contents($entriesFile, false, null, $before) : '';
        $check(str_contains($after, 'InvalidArgumentException') && str_contains($after, 'zz-plugin-inexistente'), 'g1 deja constancia en el registro de errores (InvalidArgumentException con el nombre), sin romper', mb_substr($after, 0, 200));
        $before = is_file($entriesFile) ? (int) filesize($entriesFile) : 0;
        import_datatables(['responsive']);
        $after = is_file($entriesFile) ? (string) file_get_contents($entriesFile, false, null, $before) : '';
        $check(!str_contains($after, 'import_datatables()'), 'g2 con un plugin que existe, nada');
        echoTerminal(' ');

        echoTerminal('[7/9] import_datatables() con RowReorder y ColReorder');
        set_config('default_assets', $savedDefaults);
        //La lista esperada va escrita aquí: si assets.php pierde un archivo o un plugin, la suite cae.
        $reorderPlugins = [
            'rowReorder' => [
                'header' => 'RowReorder 2.1.1 for DataTables',
                'css' => ['statics/plugins/datatables/rowReorder.semanticui.min.css'],
                'js' => ['statics/plugins/datatables/dataTables.rowReorder.min.js', 'statics/plugins/datatables/rowReorder.semanticui.min.js'],
            ],
            'colReorder' => [
                'header' => 'ColReorder 3.1.2 for DataTables',
                'css' => ['statics/plugins/datatables/colReorder.semanticui.min.css'],
                'js' => ['statics/plugins/datatables/dataTables.colReorder.min.js', 'statics/plugins/datatables/colReorder.semanticui.min.js'],
            ],
        ];
        //Una vez, no por plugin: encadenar las dos importaciones es lo que pisaba archivos antes de H803.
        set_config('global_assets', $savedGlobals);
        set_config('imported_assets', $savedImported);
        foreach ($reorderPlugins as $plugin => $expectedFiles) {
            $declared = $savedDefaults['datatables']['plugins'][$plugin] ?? null;
            $declaredCss = is_array($declared) ? ($declared['css'] ?? []) : [];
            $declaredJs = is_array($declared) ? ($declared['js'] ?? []) : [];
            $check($declaredCss === $expectedFiles['css'] && $declaredJs === $expectedFiles['js'], "h1 {$plugin}: assets.php declara sus archivos", json_encode($declared) ?: 'null');
            $missing = array_filter(array_merge($expectedFiles['css'], $expectedFiles['js']), fn($file) => !is_file(basepath($file)));
            $check($missing === [], "h2 {$plugin}: sus archivos están en disco", implode(', ', $missing));
            $mainJs = basepath($expectedFiles['js'][0]);
            $head = is_file($mainJs) ? (string) file_get_contents($mainJs, false, null, 0, 80) : '';
            $check(str_contains($head, $expectedFiles['header']), "h3 {$plugin}: la cabecera del archivo dice «{$expectedFiles['header']}»", trim($head));
            $before = is_file($entriesFile) ? (int) filesize($entriesFile) : 0;
            import_datatables([$plugin]);
            $after = is_file($entriesFile) ? (string) file_get_contents($entriesFile, false, null, $before) : '';
            $notLoaded = [];
            foreach (['css', 'js'] as $type) {
                foreach ($expectedFiles[$type] as $file) {
                    if (has_global_asset($file, $type) === false) {
                        $notLoaded[] = $file;
                    }
                }
            }
            $check($notLoaded === [], "h4 {$plugin}: import_datatables(['{$plugin}']) los pone en los globales", implode(', ', $notLoaded));
            $check(!str_contains($after, 'import_datatables()'), "h5 {$plugin}: sin aviso en el registro de errores", mb_substr($after, 0, 200));
        }
        $lostAfterChain = [];
        foreach (['css', 'js', 'font'] as $type) {
            $lostAfterChain = array_merge($lostAfterChain, array_values(array_diff($savedGlobals[$type] ?? [], get_config('global_assets')[$type] ?? [])));
        }
        $check($lostAfterChain === [], 'h6 tras las dos importaciones, ninguno de los globales de partida se ha perdido', implode(', ', $lostAfterChain));
        echoTerminal(' ');

        echoTerminal('[8/9] Quitar uno y añadir otro no pisa a nadie (H803)');
        $mine = ['statics/zz-gates/a.js', 'statics/zz-gates/b.js', 'statics/zz-gates/c.js', 'statics/zz-gates/d.js'];
        foreach (['js', 'css', 'font'] as $type) {
            set_config('global_assets', $savedGlobals);
            $files = array_map(fn(string $file): string => mb_substr($file, 0, -2) . $type, $mine);
            [$a, $b, $c, $d] = $files;
            add_global_asset($a, $type);
            add_global_asset($b, $type);
            add_global_asset($c, $type);
            remove_global_asset($b, $type);
            add_global_asset($d, $type);
            $painted = get_config('global_assets')[$type] ?? [];
            //El pintado ordena por clave (ksort): el orden de la página ES el número.
            ksort($painted);
            $order = array_values(array_filter($painted, fn($file) => in_array($file, $files, true)));
            $check($order === [$a, $c, $d], "i1 {$type}: A, C y D siguen, en ese orden, y B no", json_encode($order) ?: '');
            $lost = array_values(array_diff($savedGlobals[$type] ?? [], $painted));
            $check($lost === [], "i2 {$type}: ninguno de los de partida se pierde", implode(', ', $lost));
        }
        set_config('global_assets', $savedGlobals);
        echoTerminal(' ');

        echoTerminal('[9/9] Quitar un requerido');
        $required = 'statics/zz-gates/requerido.js';
        add_global_required_asset($required, 'js');
        $wasThere = has_global_asset($required, 'js') !== false && is_global_required_asset($required, 'js');
        remove_global_required_asset($required, 'js');
        $check($wasThere && has_global_asset($required, 'js') === false && !is_global_required_asset($required, 'js'), 'j1 remove_global_required_asset() lo quita de los globales y de los requeridos',
            'antes=' . var_export($wasThere, true) . ' en globales=' . var_export(has_global_asset($required, 'js'), true) . ' requerido=' . var_export(is_global_required_asset($required, 'js'), true));
        set_config('global_requireds_assets', $savedRequireds);
        echoTerminal(' ');

    } catch (\Throwable $e) {
        $check(false, 'x1 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        set_config('default_assets', $savedDefaults);
        set_config('global_assets', $savedGlobals);
        set_config('imported_assets', $savedImported);
        set_config('global_requireds_assets', $savedRequireds);
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Reimportar una librería con otra lista no quita un archivo que otro plugin importado sigue pidiendo (P173).')->setEffects([CliActions::EFFECT_NONE])->register();
