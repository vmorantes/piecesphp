<?php

//El mapa del código, R6b (ADR 0091): los activos de cada pantalla (hojas, scripts y librerías), sobre un corpus propio
//y sobre el árbol, con canarios fijados por símbolo. Escribe solo en su temporal, que borra.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\AssetIndex;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-assets', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasAssets] Los activos: acumula, reemplaza e importa, con su precisión y si existen\e[39m");
    echoTerminal('');

    $detail = is_array($args) && in_array($args['detalle'] ?? null, ['yes', '1', 'si'], true);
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

    $helpers = <<<'PHP'
<?php
function add_global_asset(string $asset, string $type)
{
    return true;
}
function add_global_assets(array $custom_assets, string $type)
{
    foreach ($custom_assets as $asset) {
        add_global_asset($asset, $type);
    }
}
function set_custom_assets(array $custom_assets, string $type)
{
}
function set_global_assets(array $assets, string $type)
{
}
function import_front_library(string $name = '', array $plugins = [], bool $all = false)
{
}
function import_zzlib(array $plugins = [], bool $all = false)
{
    import_front_library('zzlib', $plugins, $all);
}
function import_zzbad(string $name = 'zzlib')
{
    import_front_library($name);
}
function get_router()
{
    return null;
}
PHP;
    $catalog = <<<'PHP'
<?php
$assets = [];
$assets['zzlib']['css'] = [
    'statics/zz/lib.css',
];
$assets['zzlib']['js'] = [
    'statics/zz/lib.js',
    'https://cdn.zz.test/lib.js',
    ...array_map(fn(string $path): string => 'statics/zz/' . basename($path), []),
];
$assets['zzlib']['plugins'] = [
    'zzplugin' => [
        'js' => [
            'statics/zz/plugin.js',
            'statics/zz/plugin-falta.js',
        ],
    ],
];
$zzName = 'zzlib';
$assets['zzcopy']['js'] = $assets[$zzName]['js'];
$zzStyle = 'statics/zz/lib.css';
$assets['zzvar']['css'] = [
    $zzStyle,
];
function zz_inside()
{
    $assets['zzfalsa']['js'] = ['statics/zz/no-es-catalogo.js'];
}
set_config('default_assets', $assets);
PHP;
    $routes = <<<'PHP'
<?php
namespace Zz\ZzMod;

class ZzModRoutes
{
    const ENABLE = true;

    public static function staticRoute(string $segment = '')
    {
        return get_router()->getContainer()->get('staticRouteModulesResolver')(self::class, $segment, __DIR__ . '/Statics', self::ENABLE);
    }
}
PHP;
    $controller = <<<'PHP'
<?php
namespace Zz\ZzMod\Controllers;

use Zz\ZzMod\ZzModRoutes;

class ZzController
{
    const CSS_DIR = 'css';

    public function accumulate($dynamicVar)
    {
        add_global_asset('statics/zz/lit.css', 'css');
        add_global_asset('statics/zz/../zz/lit.css', 'css');
        add_global_asset('statics/../../fuera.css', 'css');
        add_global_asset(ZzModRoutes::staticRoute('css/zz.css'), 'css');
        add_global_asset(ZzModRoutes::staticRoute(self::CSS_DIR . '/zz.css'), 'css');
        add_global_asset(ZzModRoutes::staticRoute('vars.css'), 'css');
        add_global_asset(ZzModRoutes::staticRoute('nada.css'), 'css');
        add_global_asset(strtoupper($dynamicVar), 'css');
        add_global_assets(['statics/zz/lit.css'], 'css');
        add_global_asset('https://zz-usuario:Sup3rS3cret@cdn.zz.test/k.js?key=AIzaSyAbCdEfGhIjKlMnOpQrStUvWxYz', 'js');
    }

    public function replace($dynamicVar, bool $flag)
    {
        set_custom_assets([
            'statics/zz/a.js',
            self::pathAdapter(),
            'https://cdn.zz.test/x.js',
            '//cdn.zz.test/y.js',
            $dynamicVar . '.js',
            self::twoReturns(true),
        ], 'js');
        set_custom_assets(array_merge(['statics/zz/b.js'], $flag ? ['statics/zz/c.js'] : []), 'js');
        set_custom_assets([], 'css');
    }

    public function import()
    {
        import_zzlib();
        import_front_library('zznot');
        import_zzbad();
    }

    public static function pathAdapter()
    {
        $unused = function () {
            return 'statics/zz/closure.js';
        };
        return ZzModRoutes::staticRoute('js/adapter.js');
    }

    public static function twoReturns(bool $x)
    {
        if ($x) {
            return 'statics/zz/a.js';
        }
        return 'statics/zz/b.js';
    }
}
PHP;
    $files = [
        'app/core/Helpers.php' => $helpers,
        'app/config/assets.php' => $catalog,
        'app/classes/ZzMod/ZzModRoutes.php' => $routes,
        'app/classes/ZzMod/Controllers/ZzController.php' => $controller,
        'app/classes/ZzMod/Statics/css/zz.css' => "/* zz */\n",
        'app/classes/ZzMod/Statics/js/adapter.js' => "//zz\n",
        'statics/zz/lit.css' => "/* zz */\n",
        'statics/zz/lib.css' => "/* zz */\n",
        'statics/zz/lib.js' => "//zz\n",
        'statics/zz/plugin.js' => "//zz\n",
        'statics/zz/a.js' => "//zz\n",
        'statics/zz/b.js' => "//zz\n",
        'statics/zz/c.js' => "//zz\n",
    ];
    $corpusRoutes = [
        'Zz\\ZzMod\\ZzModRoutes' => ['route' => '/zz/statics/[{params:.*}]', 'name' => 'Zz\\ZzMod\\ZzModRoutes'],
        'Zz\\ZzMod\\ZzModRoutes-vars' => ['route' => '/zz/statics/vars.css', 'name' => 'Zz\\ZzMod\\ZzModRoutes-vars'],
    ];

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-assets-' . bin2hex(random_bytes(4));
    $remove = function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . '/' . $entry);
                }
            }
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @rmdir($path);
        } elseif (is_file($path) || is_link($path)) {
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @unlink($path);
        }
    };

    try {
        foreach ($files as $file => $code) {
            $directory = dirname($root . '/' . $file);
            if (!is_dir($directory) && !mkdir($directory, 0777, true)) {
                throw new \RuntimeException("no se pudo crear {$directory}");
            }
            if (file_put_contents($root . '/' . $file, $code) === false) {
                throw new \RuntimeException("no se pudo escribir {$file}");
            }
        }
        $graph = (new AtlasStore($root . '/app', $root))->graph();
        //Un índice de tokens del corpus para Expression: el de src/ no lo contiene.
        $reflection = new \ReflectionClass(TokenIndex::class);
        $tokenIndex = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($tokenIndex, $root);
        $index = AssetIndex::build($graph, $root, $tokenIndex, $corpusRoutes);
        $unchecked = AssetIndex::build($graph, $root, $tokenIndex);
        $site = function (array $built, string $written, ?string $function = null): ?array {
            foreach ($built['sites'] as $item) {
                if ($item['written'] === $written && ($function === null || $item['function'] === $function)) {
                    return $item;
                }
            }
            return null;
        };
        $controllerFile = 'app/classes/ZzMod/Controllers/ZzController.php';
        if ($detail) {
            foreach ($index['sites'] as $item) {
                echoTerminal("   {$item['line']} {$item['function']} [{$item['written']}] {$item['precision']} " . $show($item['resolved']) . ' ' . $show($item['exists']) . (isset($item['reason']) ? " — {$item['reason']}" : ''));
            }
        }

        echoTerminal("\e[36m[a] Precisión de cada forma\e[39m");
        $literal = $site($index, "'statics/zz/lit.css'", 'add_global_asset');
        $check($literal !== null && $literal['precision'] === AssetIndex::FILE && $literal['resolved'] === 'statics/zz/lit.css' && $literal['exists'] === true && $literal['symbol'] === 'Zz\\ZzMod\\Controllers\\ZzController::accumulate', 'a1 un literal relativo a src/ es «archivo», existe y lleva su símbolo', $show($literal));
        $inside = $site($index, "'statics/zz/../zz/lit.css'");
        $check($inside !== null && $inside['precision'] === AssetIndex::FILE && $inside['resolved'] === 'statics/zz/lit.css' && $inside['exists'] === true, 'a2 una ruta con «..» que NO sale de src/ se normaliza y se resuelve', $show($inside));
        $outside = $site($index, "'statics/../../fuera.css'");
        $check($outside !== null && $outside['resolved'] === null && $outside['precision'] === AssetIndex::DYNAMIC && str_starts_with((string) ($outside['reason'] ?? ''), AssetIndex::OUTSIDE_ROOT), 'a3 DISCRIMINANTE: una ruta que sale de src/ queda sin resolver con OUTSIDE_ROOT', $show($outside));
        $module = $site($index, "ZzModRoutes::staticRoute('css/zz.css')");
        $check($module !== null && $module['precision'] === AssetIndex::FILE && $module['resolved'] === 'app/classes/ZzMod/Statics/css/zz.css' && $module['exists'] === true && ($module['via'] ?? null) === 'Zz\\ZzMod\\ZzModRoutes::staticRoute', 'a4 staticRoute(segmento) que es un archivo de la carpeta Statics de su clase: «archivo»', $show($module));
        $constant = $site($index, "ZzModRoutes::staticRoute(self::CSS_DIR . '/zz.css')");
        $check($constant !== null && $constant['precision'] === AssetIndex::FILE && $constant['resolved'] === 'app/classes/ZzMod/Statics/css/zz.css', 'a5 el segmento con una constante concatenada se resuelve (Expression)', $show($constant));
        $served = $site($index, "ZzModRoutes::staticRoute('vars.css')");
        $check($served !== null && $served['precision'] === AssetIndex::ROUTE && $served['resolved'] === 'Zz\\ZzMod\\ZzModRoutes-vars' && $served['exists'] === true && ($served['url'] ?? null) === '/zz/statics/vars.css', 'a6 DISCRIMINANTE: staticRoute() que no es un archivo pero casa con el patrón de una ruta: «ruta servida»', $show($served));
        $servedUnchecked = $site($unchecked, "ZzModRoutes::staticRoute('vars.css')");
        $check($servedUnchecked !== null && $servedUnchecked['precision'] === AssetIndex::ROUTE_UNCHECKED && $servedUnchecked['exists'] === null, 'a7 sin las rutas, «ruta servida sin cotejar» y sin existencia', $show($servedUnchecked));
        $nothing = $site($index, "ZzModRoutes::staticRoute('nada.css')");
        $check($nothing !== null && $nothing['precision'] === AssetIndex::FILE && $nothing['exists'] === false, 'a8 DISCRIMINANTE: ni archivo ni ruta: «archivo» que NO existe', $show($nothing));
        $method = $site($index, 'self::pathAdapter()');
        $check($method !== null && $method['precision'] === AssetIndex::FILE && $method['resolved'] === 'app/classes/ZzMod/Statics/js/adapter.js' && ($method['via'] ?? null) === 'Zz\\ZzMod\\ZzModRoutes::staticRoute', 'a9 un método con un único return se sigue (el return de su closure no cuenta)', $show($method));
        $twoReturns = $site($index, 'self::twoReturns(true)');
        $check($twoReturns !== null && $twoReturns['precision'] === AssetIndex::DYNAMIC && str_contains((string) ($twoReturns['reason'] ?? ''), 'único return'), 'a10 un método con dos return es «dinámica» con su motivo', $show($twoReturns));
        $external = [$site($index, "'https://cdn.zz.test/x.js'"), $site($index, "'//cdn.zz.test/y.js'")];
        $check(array_filter($external, fn(?array $item): bool => $item === null || $item['precision'] !== AssetIndex::EXTERNAL || $item['exists'] !== null) === [], 'a11 http(s) y // son «externa», sin existencia', $show($external));
        $keyed = array_values(array_filter($index['sites'], fn(array $item): bool => str_starts_with((string) ($item['resolved'] ?? ''), 'https://cdn.zz.test/k.js')));
        $keyedText = (string) json_encode([$keyed, $index['unresolved']], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $check(count($keyed) === 1 && $keyed[0]['precision'] === AssetIndex::EXTERNAL && $keyed[0]['resolved'] === 'https://cdn.zz.test/k.js?key=…' && !str_contains($keyedText, 'Sup3rS3cret') && !str_contains($keyedText, 'zz-usuario') && !str_contains($keyedText, 'AIzaSyAbCdEfGhIjKlMnOpQrStUvWxYz'), 'a11b DISCRIMINANTE: una dirección externa con usuario:clave@ y ?key= se guarda sin ellos, en resolved y en written (AtlasSecrets::url())', $show($keyed));
        $dynamic = [$site($index, "\$dynamicVar . '.js'"), $site($index, 'strtoupper($dynamicVar)')];
        $check(array_filter($dynamic, fn(?array $item): bool => $item === null || $item['precision'] !== AssetIndex::DYNAMIC || $item['resolved'] !== null || trim((string) ($item['reason'] ?? '')) === '') === [], 'a12 lo que no se lee es «dinámica», sin resolver y con motivo', $show($dynamic));

        echoTerminal("\e[36m[b] Modos y listas\e[39m");
        $replaced = $site($index, "'statics/zz/a.js'", 'set_custom_assets');
        $check(($literal['mode'] ?? null) === AssetIndex::MODE_ACCUMULATE && ($replaced['mode'] ?? null) === AssetIndex::MODE_REPLACE && ($replaced['type'] ?? null) === 'js', 'b1 DISCRIMINANTE: add_global_asset acumula, set_custom_assets reemplaza (con su tipo)', $show([$literal['mode'] ?? null, $replaced]));
        $replaceSites = array_values(array_filter($index['sites'], fn(array $item): bool => $item['file'] === $controllerFile && $item['line'] === ($replaced['line'] ?? null)));
        $check(count($replaceSites) === 6, 'b2 un arreglo de varios activos da un sitio por elemento (6)', (string) count($replaceSites));
        $merged = [$site($index, "'statics/zz/b.js'", 'set_custom_assets'), $site($index, "'statics/zz/c.js'", 'set_custom_assets')];
        $check($merged[0] !== null && $merged[1] !== null && empty($merged[0]['conditional']) && !empty($merged[1]['conditional']) && $merged[1]['exists'] === true, 'b3 array_merge() de listas y un ternario: cada rama, marcada como condicional', $show($merged));
        $empty = array_values(array_filter($index['emptyLists'], fn(array $item): bool => $item['function'] === 'set_custom_assets' && $item['type'] === 'css'));
        $check(count($empty) === 1 && $empty[0]['mode'] === AssetIndex::MODE_REPLACE, 'b4 set_custom_assets([]) se lista en emptyLists: vacía la lista de su tipo', $show($index['emptyLists']));
        $plural = $site($index, "'statics/zz/lit.css'", 'add_global_assets');
        $check($plural !== null && $plural['mode'] === AssetIndex::MODE_ACCUMULATE, 'b5 add_global_assets acumula elemento a elemento', $show($plural));
        $inHelpers = array_filter($index['sites'], fn(array $item): bool => $item['file'] === 'app/core/Helpers.php');
        $check($inHelpers === [], 'b6 DISCRIMINANTE: las llamadas dentro de las propias funciones de activos no son sitios', $show($inHelpers));

        echoTerminal("\e[36m[c] Librerías\e[39m");
        $imported = $site($index, 'import_zzlib()');
        $check($imported !== null && $imported['mode'] === AssetIndex::MODE_IMPORT && $imported['precision'] === AssetIndex::LIBRARY && $imported['resolved'] === 'zzlib' && $imported['exists'] === true, 'c1 import_zzlib() importa la librería que nombra a import_front_library()', $show($imported));
        $notInCatalog = $site($index, "'zznot'");
        $check($notInCatalog !== null && $notInCatalog['precision'] === AssetIndex::LIBRARY && $notInCatalog['exists'] === false, 'c2 DISCRIMINANTE: import_front_library() de una librería que no está en el catálogo: no existe', $show($notInCatalog));
        $bad = $site($index, 'import_zzbad()');
        $check($bad !== null && $bad['precision'] === AssetIndex::DYNAMIC && str_contains((string) ($bad['reason'] ?? ''), 'literal'), 'c3 una import_* que no nombra un literal es «dinámica» con su motivo', $show($bad));
        $libraries = $index['libraries'];
        $check(array_keys($libraries) === ['zzlib', 'zzcopy', 'zzvar'], 'c4 DISCRIMINANTE: el catálogo es lo de primer nivel (lo de dentro de una función no cuenta)', $show(array_keys($libraries)));
        $js = $libraries['zzlib']['lists']['js'] ?? [];
        $check(($js[0]['value'] ?? null) === 'statics/zz/lib.js' && ($js[0]['exists'] ?? null) === true && ($js[1]['external'] ?? null) === true && !empty($js[2]['dynamic']) && str_contains((string) ($js[2]['reason'] ?? ''), 'expansión'), 'c5 las entradas: archivo con existencia, externa y la expansión que se calcula al cargar', $show($js));
        $check(($libraries['zzcopy']['copiedFrom'] ?? null) === 'zzlib' && count($libraries['zzcopy']['lists']['js'] ?? []) === 3 && ($libraries['zzvar']['lists']['css'][0]['value'] ?? null) === 'statics/zz/lib.css', 'c6 la copia por variable y el literal por variable de primer nivel', $show([$libraries['zzcopy'], $libraries['zzvar']]));
        $missing = array_map(fn(array $item): string => (string) $item['resolved'], $index['missing']);
        sort($missing);
        $check($missing === ['app/classes/ZzMod/Statics/nada.css', 'statics/zz/plugin-falta.js', 'zznot'], 'c7 DISCRIMINANTE: missing junta los sitios y los archivos de librería que no existen', $show($missing));

        echoTerminal("\e[36m[d] La función de la 74 y la cobertura\e[39m");
        $live = [
            'zzlib' => ['css' => ['statics/zz/lib.css'], 'js' => ['statics/zz/lib.js', 'https://cdn.zz.test/lib.js', 'statics/zz/i18n.js'], 'plugins' => ['zzplugin' => ['js' => ['statics/zz/plugin.js', 'statics/zz/plugin-falta.js']]]],
            'zzcopy' => ['js' => ['statics/zz/lib.js', 'https://cdn.zz.test/lib.js']],
            'zzvar' => ['css' => ['statics/zz/lib.css', '']],
        ];
        $same = AssetIndex::problems($index, $live);
        $check($same['librariesDiffer'] === [] && $same['liveEmpty'] === ['zzvar.css'] && count($same['missing']) === 3, 'd1 con lo vivo igual (y lo calculado al cargar admitido): nada distinto; las vacías, aparte', $show($same));
        $live['zzvar']['css'] = ['statics/zz/otra.css'];
        $live['zzextra'] = ['js' => []];
        unset($live['zzcopy']);
        $differ = AssetIndex::problems($index, $live);
        $lists = array_map(fn(array $item): string => $item['library'] . '.' . ($item['list'] ?? '*'), $differ['librariesDiffer']);
        sort($lists);
        $check($lists === ['zzcopy.*', 'zzextra.*', 'zzvar.css'], 'd2 DISCRIMINANTE: una librería de más, una de menos y una lista distinta', $show($differ['librariesDiffer']));
        $live['zzvar']['css'] = ['https://zz-usuario:p4ssW0rdZz@cdn.zz.test/v.css?token=Zq8LmWnPtRsVbXc'];
        $liveText = (string) json_encode(AssetIndex::problems($index, $live)['librariesDiffer'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $check(!str_contains($liveText, 'p4ssW0rdZz') && !str_contains($liveText, 'Zq8LmWnPtRsVbXc') && str_contains($liveText, 'https://cdn.zz.test/v.css?token=…'), 'd2b DISCRIMINANTE: lo vivo que difiere sale en el mensaje de la 74 sin usuario:clave@ ni valores de la consulta', $liveText);
        $coverage = $index['coverage'];
        $check(array_sum($coverage['precision']) === $coverage['sites'] && array_sum($coverage['byMode']) === $coverage['sites'] && $coverage['resolved'] === $coverage['sites'] - count($index['unresolved']), 'd3 las precisiones y los modos suman los sitios (' . $coverage['sites'] . ')', $show($coverage));
        $check(is_string(json_encode($index)), 'd4 el resultado se serializa a JSON');

        echoTerminal("\e[36m[r] El árbol, con canarios por símbolo\e[39m");
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $routesLive = get_routes();
        $real = AssetIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get(), is_array($routesLive) ? $routesLive : null);
        $realCoverage = $real['coverage'];
        echoTerminal("   {$real['milliseconds']} ms; llamadas {$realCoverage['calls']}; sitios {$realCoverage['sites']}, resueltos {$realCoverage['resolved']}; existen {$realCoverage['existence']['exist']} de {$realCoverage['existence']['checked']}; librerías {$realCoverage['libraries']['total']}, archivos {$realCoverage['libraries']['exist']} de {$realCoverage['libraries']['files']}");
        echoTerminal('   precisión: ' . $show($realCoverage['precision']) . '; modos: ' . $show($realCoverage['byMode']));
        if ($detail) {
            foreach ($real['unresolved'] as $item) {
                echoTerminal("   {$item['file']}:{$item['line']} {$item['function']} [{$item['written']}]: {$item['reason']}");
            }
        }
        foreach (AssetIndex::canaries($real) as $name => $canary) {
            $check($canary['ok'], "r1 canario «{$name}»: {$canary['expected']['symbol']} {$canary['expected']['written']} → {$canary['expected']['precision']}", $show($canary['found']));
        }
        $problems = AssetIndex::problems($real, (array) get_config('default_assets'));
        $check($problems['librariesDiffer'] === [], 'r2 las librerías del catálogo leídas por tokens cuadran con default_assets vivo', $show($problems['librariesDiffer']));
        $check($realCoverage['libraries']['total'] === count((array) get_config('default_assets')), 'r3 tantas librerías como en lo vivo (' . $realCoverage['libraries']['total'] . ')');
        echoTerminal('   activos que no existen hoy: ' . count($problems['missing']) . '; vacías en lo vivo: ' . $show($problems['liveEmpty']));
        $check(is_string(json_encode($real)), 'r4 el resultado del árbol se serializa a JSON');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
    }
    $check(!file_exists($root), 'z1 el temporal ya no existe', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R6b (ADR 0091): los activos de cada pantalla (acumula, reemplaza e importa; archivo, ruta servida, librería, externa y dinámica), sobre un corpus propio y con canarios del árbol fijados por símbolo.')->setEffects([CliActions::EFFECT_FILES])->register();
