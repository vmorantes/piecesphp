<?php

//El mapa del código, R4 (ADR 0091): opciones y módulos en Atlas, la 74 y la 78 de R4 y el grafo en memoria de AtlasStore.
//Lee el índice; fuera de files/atlas/ solo escribe su temporal, que borra.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasChecks;
use PiecesPHP\Core\Atlas\AtlasMarks;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Terminal\CliActions;
use Terminal\ConfigConditions;

CliActions::make('unit-tests:core/atlas-r4', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasR4] Opciones y módulos en el mapa: config_option, module_off, la 74 y la 78\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 900);

    try {
        echoTerminal("\e[36m[a] config_option\e[39m");
        $title = Atlas::configOption('title_app');
        $layers = is_array($title) ? array_column($title['layers'], 'applies', 'layer') : [];
        $check(is_array($title) && ($title['declared']['source'] ?? null) === 'vivo' && ($title['declared']['owner'] ?? null) === \PiecesPHP\Settings\Controllers\SettingsController::class, 'a1 title_app: declarada con nombre calculado, su dueño sale del catálogo vivo', $show($title['declared'] ?? null));
        $check(($layers['panel'] ?? null) === true && ($layers['archivos de configuración'] ?? null) === true && ($layers['archivo de claves'] ?? null) === false, 'a2 title_app: puede venir del panel y tiene valor de fábrica; no del archivo de claves', $show($layers));
        $check(array_keys($layers) === ['archivo de claves', 'panel', 'archivos de configuración'], 'a3 las capas, en el orden en que mandan', $show(array_keys($layers)));
        $key = Atlas::configOption('app_key');
        $text = (string) json_encode($key, \JSON_UNESCAPED_UNICODE);
        $configured = get_config('app_key');
        $check(is_array($key) && $key['secret'] === true, 'a4 app_key es secreta', $show($key['secret'] ?? null));
        $check(!is_string($configured) || $configured === '' || !str_contains($text, $configured), 'a5 DISCRIMINANTE: el valor de app_key no aparece en la respuesta (sin imprimirlo)');
        $check(Atlas::configOption('zz_no_existe_r4') === null, 'a6 una opción que nadie nombra: null');
        $openAI = Atlas::configOption('OpenAIApiKey');
        $openLayers = is_array($openAI) ? array_column($openAI['layers'], 'applies', 'layer') : [];
        $check(($openLayers['archivo de claves'] ?? null) === true && ($openLayers['archivos de configuración'] ?? null) === false && ($openAI['secret'] ?? null) === true,
            'a7 DISCRIMINANTE: OpenAIApiKey viene del archivo de claves (set_configs_from_secure_keys en api-keys.php), que manda; no es un valor de fábrica', $show($openLayers));
        $english = Atlas::configOption('title_app_en');
        $withoutEnglish = ConfigConditions::unmet('lang:en');
        if ($withoutEnglish !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m a8: {$withoutEnglish}.");
        } else {
            $check(is_array($english) && ($english['declared']['source'] ?? null) === 'vivo', 'a8 title_app_en, solo en el catálogo vivo, también se contesta', $show($english['declared'] ?? $english));
        }

        echoTerminal("\e[36m[b] module_off\e[39m");
        $publications = Atlas::moduleOff('PUBLICATIONS_MODULE');
        $sites = is_array($publications) ? (array) ($publications['sites']['items'] ?? []) : [];
        $cron = array_filter($sites, fn(array $site): bool => $site['file'] === 'app/core/extensions/cronjobs.php');
        $check(is_array($publications) && ($publications['origin']['file'] ?? null) === 'app/config/constants.php' && $cron !== [], 'b1 PUBLICATIONS_MODULE: su define y el sitio de cronjobs.php', $show($publications['origin'] ?? null));
        $byName = Atlas::moduleOff('Publications');
        $check(is_array($byName) && ($byName['switch'] ?? null) === 'PUBLICATIONS_MODULE', 'b2 por el nombre del módulo, el mismo interruptor', $show($byName['switch'] ?? $byName));
        $ambiguous = Atlas::moduleOff('Logs');
        $check(is_array($ambiguous) && count((array) ($ambiguous['candidates'] ?? [])) > 1, 'b3 DISCRIMINANTE: un nombre con dos interruptores devuelve los candidatos, no uno al azar', $show($ambiguous));
        $check(Atlas::moduleOff('ZZ_NO_EXISTE_MODULE') === null, 'b4 un interruptor que no existe: null');

        echoTerminal("\e[36m[c] La 74 de R4: el índice de opciones frente a ConfigOptions::all()\e[39m");
        $live = ConfigOptions::all();
        $config = Atlas::configIndex();
        $base = AtlasChecks::configOptions($config, $live);
        $check($base['mismatches'] === [] && $base['compared'] > 0, "c1 sobre el árbol: {$base['compared']} cotejadas, ninguna distinta", $show($base['mismatches']));
        $declared = array_keys(array_filter($config->options(), fn(array $option): bool => $option['declared'] !== null));
        $one = $declared[0] ?? '';
        $changed = $live;
        $changed[$one] = ['owner' => 'Zz\\OtroDueno', 'shape' => $live[$one]['shape'] ?? null];
        $check(AtlasChecks::configOptions($config, $changed)['mismatches'] !== [], 'c2 DISCRIMINANTE: otro dueño en el catálogo, la 74 falla', $one);
        $without = $live;
        unset($without[$one]);
        $check(AtlasChecks::configOptions($config, $without)['mismatches'] !== [], 'c3 DISCRIMINANTE: el índice la declara y el catálogo no, la 74 falla', $one);
        $check(in_array('title_app', $base['notLocated'], true) && !in_array('title_app', $base['undeclaredReads'], true), 'c4 title_app va entre las de nombre calculado, no entre las leídas sin declarar', $show($base['notLocated']));

        echoTerminal("\e[36m[d] La 78 con -opcion, y las marcas -lee en table_uses\e[39m");
        $graph = AtlasStore::app()->graph();
        $marks = ['app/zz.php' => [
            ['type' => 'opcion', 'values' => ['title_app'], 'line' => 3, 'error' => null, 'text' => '@pcsphp-opcion title_app'],
            ['type' => 'opcion', 'values' => ['zz_no_existe_r4'], 'line' => 7, 'error' => null, 'text' => '@pcsphp-opcion zz_no_existe_r4'],
        ]];
        $result = AtlasMarks::check($marks, $graph, [], null, ['title_app']);
        $check(count($result['failures']) === 1 && str_contains($result['failures'][0], 'zz_no_existe_r4'), 'd1 DISCRIMINANTE: la -opcion conocida pasa y la que nadie declara ni usa falla', $show($result['failures']));
        $check(AtlasMarks::check($marks, $graph, [], null, null)['failures'] === [], 'd2 sin lista de opciones, -opcion no se coteja', $show(AtlasMarks::check($marks, $graph, [], null, null)['failures']));
        $leeMarks = ['app/zz.php' => [
            ['type' => 'lee', 'values' => ['pcsphp_users.email'], 'line' => 11, 'error' => null, 'symbol' => 'Zz\\A::b'],
            ['type' => 'lee', 'values' => ['pcsphp_users_zz'], 'line' => 12, 'error' => null, 'symbol' => 'Zz\\A::c'],
            ['type' => 'lee', 'values' => ['pcsphp_users'], 'line' => 13, 'error' => 'mal formada', 'symbol' => 'Zz\\A::d'],
        ]];
        $reads = Atlas::readMarksOf('pcsphp_users', $leeMarks);
        $check(count($reads) === 1 && $reads[0]['at'] === 'app/zz.php:11' && $reads[0]['precision'] === CallGraph::ANNOTATED && $reads[0]['caller'] === 'Zz\\A::b', 'd3 DISCRIMINANTE: -lee tabla.columna cuenta; otra tabla con el mismo prefijo y una mal formada, no', $show($reads));

        echoTerminal("\e[36m[e] Una ruta atendida por una closure\e[39m");
        $closure = Atlas::writes('admin-global-variables-css');
        $check(is_array($closure) && is_string($closure['start']) && str_contains($closure['start'], '.php:'), 'e1 writes de una ruta con closure arranca en la closure del índice (archivo:línea)', $show($closure['start'] ?? $closure));
        $method = Atlas::writes('users-login-request');
        $check(is_array($method) && is_string($method['start']) && str_contains($method['start'], '::'), 'e2 DISCRIMINANTE: la de Clase:metodo arranca en el método', $show($method['start'] ?? $method));

        echoTerminal("\e[36m[f] AtlasStore::graph() no rehace el sha1 del árbol en cada llamada, y se puede invalidar\e[39m");
        $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-r4-' . bin2hex(random_bytes(4));
        try {
            if (!mkdir($root . '/app', 0777, true) || file_put_contents($root . '/app/a.php', "<?php\nfunction zz_r4_a(): void {}\n") === false) {
                throw new \RuntimeException("no se pudo escribir el corpus en {$root}");
            }
            $memory = new AtlasStore($root . '/app', $root);
            $first = $memory->graph();
            $run = $memory->lastRun();
            //Otro archivo con otra longitud: el sha1 cambia aunque el reloj del disco no.
            $wrote = file_put_contents($root . '/app/a.php', "<?php\nfunction zz_r4_a(): void {}\nfunction zz_r4_b(): void {}\n");
            $again = $memory->graph();
            $check($wrote !== false && $again === $first && $memory->lastRun() === $run && $again->symbol('\\zz_r4_b') === null, 'f1 DISCRIMINANTE: un segundo graph() devuelve el mismo grafo sin otra pasada (no mira el disco)', $show($memory->lastRun()));
            $memory->invalidate();
            $after = $memory->graph();
            $check($after !== $first && $after->symbol('\\zz_r4_b') !== null && $memory->lastRun()['reindexed'] === 1, 'f2 tras invalidate(), graph() vuelve a mirar el disco y ve la función nueva', $show($memory->lastRun()));
            $wrote = file_put_contents($root . '/app/a.php', "<?php\nfunction zz_r4_c(): void {}\n");
            $checked = $memory->check();
            $viaCheck = $memory->graph();
            $check($wrote !== false && !$checked['upToDate'] && $viaCheck->symbol('\\zz_r4_c') !== null, 'f3 check() que ve un cambio invalida el grafo en memoria (atlas_status pregunta así)', $show($checked));
            $wrote = file_put_contents($root . '/app/a.php', "<?php\nfunction zz_r4_d(): void {}\n");
            $refreshed = $memory->refresh();
            $check($wrote !== false && $refreshed['reindexed'] === 1 && $memory->graph()->symbol('\\zz_r4_d') !== null, 'f4 refresh() (Atlas::freshen, antes de cada respuesta de bin/mcp) siempre mira el disco', $show($refreshed));
        } finally {
            foreach (['/app/a.php'] as $path) {
                //RETORNO-IGNORADO: la limpieza; el check de abajo comprueba que el temporal ya no existe.
                @unlink($root . $path);
            }
            //RETORNO-IGNORADO: la limpieza; el check de abajo comprueba que el temporal ya no existe.
            @rmdir($root . '/app');
            //RETORNO-IGNORADO: la limpieza; el check de abajo comprueba que el temporal ya no existe.
            @rmdir($root);
        }
        $check(!file_exists($root), 'f5 el temporal de [f] queda borrado', $root);
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R4 (ADR 0091): config_option, module_off, el cotejo de opciones de la 74, la 78 con -opcion, las marcas -lee y la ruta atendida por una closure.')->setEffects([CliActions::EFFECT_FILES])->register();
