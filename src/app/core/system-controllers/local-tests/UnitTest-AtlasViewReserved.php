<?php

//El mapa del código, R6b (ADR 0091): las variables reservadas de render() y _render() ($mode y $format), sobre un corpus
//propio y sobre el árbol, con el canario de image-card.php. Escribe solo en su temporal, que borra.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Core\Atlas\ViewIndex;
use PiecesPHP\Core\Atlas\ViewReserved;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-view-reserved', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasViewReserved] Las variables reservadas de render(): \$mode y \$format\e[39m");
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

    //El corpus nombra sus cargadores con marcadores: escritos tal cual, bin/censo-plantillas los tomaría por plantillas reales.
    $unmask = fn(string $code): string => strtr($code, ['RNDR(' => 'render(']);
    $base = <<<'PHP'
<?php
namespace PiecesPHP\Core;

class BaseController
{
    protected $config = [];
    protected $global_variables = [];
    public function __construct(bool $auto = true)
    {
        $this->config = [
            "extension" => ".php",
        ];
    }
    public function RNDR(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        return '';
    }
    public function _RNDR($name = "index.php", $data = [], bool $mode = true, bool $format = true)
    {
        return '';
    }
    public function setInstanceViewDir(string $dir): static
    {
        return $this;
    }
    public function setVariables(array $variables = []): void
    {
        $this->global_variables = $variables;
    }
}
PHP;
    $bootstrap = "<?php\nuse PiecesPHP\\Core\\BaseController;\nuse PiecesPHP\\Core\\Config;\n\nBaseController::setViewDir(Config::app_path() . \"/app/view/\");\n";
    $controller = <<<'PHP'
<?php
namespace Zz\Controllers;

use PiecesPHP\Core\BaseController;

class ZzController extends BaseController
{
    public function __construct()
    {
        parent::__construct();
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    public function assigns()
    {
        return $this->RNDR('zz/assigns', ['title' => 'zz'], false);
    }

    public function passesData()
    {
        $data = ['title' => 'zz'];
        $data['mode'] = 'zz-modo';
        return $this->RNDR('zz/clean', $data, false);
    }

    public function passesFormat()
    {
        return $this->_RNDR('zz/clean.php', ['format' => 'image/png', 'output' => 'zz']);
    }

    public function clean()
    {
        return $this->RNDR('zz/clean', ['title' => 'zz', 'outputs' => 'zz'], false);
    }
}

class ZzGlobals extends BaseController
{
    public function __construct()
    {
        parent::__construct();
        $this->setVariables(['mode' => 'zz-global']);
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    public function show()
    {
        return $this->RNDR('zz/clean', ['title' => 'zz'], false);
    }
}
PHP;
    $files = [
        'app/core/bootstrap.php' => $bootstrap,
        'app/core/BaseController.php' => $unmask($base),
        'app/classes/Zz/Controllers/ZzController.php' => $unmask($controller),
        'app/classes/Zz/Views/zz/assigns.php' => "<?php\n\$title = \$title ?? '';\n\$output = 'zz';\n\$mode = false;\nfunction zzInner()\n{\n    \$format = 1;\n    return \$format;\n}\n\$format ??= 'zz';\n\$mode = true;\n?>\n<p><?= \$title ?></p>\n",
        'app/classes/Zz/Views/zz/clean.php' => "<?php\n\$modes = 1;\n\$formatted = 2;\n?>\n<p><?= \$title ?? '' ?></p>\n",
    ];

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-view-reserved-' . bin2hex(random_bytes(4));
    $remove = function (string $path) use (&$remove): void {
        if (is_link($path)) {
            //RETORNO-IGNORADO: la limpieza; un enlace se quita sin seguirlo, y el último check comprueba el temporal.
            @unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . '/' . $entry);
                }
            }
            //RETORNO-IGNORADO: la limpieza; el último check de la suite comprueba que el temporal ya no existe.
            @rmdir($path);
        } elseif (is_file($path)) {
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
        $reflection = new \ReflectionClass(TokenIndex::class);
        $tokenIndex = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($tokenIndex, $root);
        $index = ViewIndex::build($graph, $root, $tokenIndex);
        $reserved = ViewReserved::build($index);
        $sitesOf = fn(array $built, string $symbol): array => array_values(array_filter($built['sites'], fn(array $item): bool => $item['symbol'] === $symbol));

        echoTerminal("\e[36m[a] Las vistas que asignan una reservada\e[39m");
        $assigns = 'app/classes/Zz/Views/zz/assigns.php';
        $check(($index['views'][$assigns]['assignedAt']['$mode'] ?? null) === 4 && ($index['views'][$assigns]['assignedAt']['$format'] ?? null) === 10, 'a1 ViewIndex da la línea de la primera asignación de cada variable (assignedAt)', $show($index['views'][$assigns] ?? null));
        $at = array_column($reserved['views'], 'at');
        $check($at === [$assigns . ':4', $assigns . ':10'], 'a2 DISCRIMINANTE: $mode en su primera asignación (4) y $format en la de fuera de la función (10, `??=`); la de dentro de zzInner() no cuenta', $show($reserved['views']));
        $check(array_filter($reserved['views'], fn(array $item): bool => $item['variable'] === '$output') === [], 'a3 DISCRIMINANTE: $output no sale (se pisa con la salida antes de leerse)', $show($reserved['views']));
        $check(array_filter($reserved['views'], fn(array $item): bool => str_ends_with($item['file'], 'clean.php')) === [], 'a4 DISCRIMINANTE: $modes y $formatted no son reservadas', $show($reserved['views']));

        echoTerminal("\e[36m[b] Los sitios que pasan la clave en sus datos o en sus globales\e[39m");
        $data = $sitesOf($reserved, 'Zz\\Controllers\\ZzController::passesData');
        $check(count($data) === 1 && $data[0]['variable'] === '$mode' && $data[0]['from'] === 'data' && ($data[0]['value'] ?? null) === 'zz-modo' && str_ends_with((string) $data[0]['keyAt'], 'ZzController.php:22'), 'b1 $data[\'mode\'] = …: la clave mode en los datos, con su línea', $show($data));
        $format = $sitesOf($reserved, 'Zz\\Controllers\\ZzController::passesFormat');
        $check(count($format) === 1 && $format[0]['variable'] === '$format' && $format[0]['family'] === ViewIndex::FAMILY_UNDERSCORE, 'b2 DISCRIMINANTE: la clave format en el arreglo literal de _render(); la clave output no sale', $show($format));
        $global = $sitesOf($reserved, 'Zz\\Controllers\\ZzGlobals::show');
        $check(count($global) === 1 && $global[0]['variable'] === '$mode' && $global[0]['from'] === 'global' && ($global[0]['value'] ?? null) === 'zz-global', 'b3 DISCRIMINANTE: la clave mode en las globales (setVariables() del constructor)', $show($global));
        $check($sitesOf($reserved, 'Zz\\Controllers\\ZzController::clean') === [] && $sitesOf($reserved, 'Zz\\Controllers\\ZzController::assigns') === [], 'b4 DISCRIMINANTE: title y outputs no son reservadas', $show($reserved['sites']));
        $check($reserved['coverage']['viewsAssigning'] === 1 && $reserved['coverage']['sitesPassing'] === 3 && $reserved['coverage']['sites'] === count($index['sites']), 'b5 la cobertura: 1 vista y 3 sitios, de ' . count($index['sites']) . ' sitios mirados', $show($reserved['coverage']));
        $check(is_string(json_encode($reserved)), 'b6 el resultado se serializa a JSON');

        echoTerminal("\e[36m[r] El árbol\e[39m");
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $real = ViewReserved::build(ViewIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get()));
        echoTerminal("   {$real['milliseconds']} ms; cobertura: " . $show($real['coverage']));
        foreach ($real['views'] as $item) {
            echoTerminal("   VISTA {$item['at']} asigna {$item['variable']}");
        }
        foreach ($real['sites'] as $item) {
            echoTerminal("   SITIO {$item['at']} {$item['symbol']} [{$item['family']}] pasa '{$item['key']}' en sus " . ($item['from'] === 'data' ? 'datos' : 'globales') . " ({$item['keyAt']}) → " . ($item['resolved'] ?? 'sin resolver'));
        }
        $check(in_array('app/view/panel/built-in/content/image-card.php:64', array_column(array_filter($real['views'], fn(array $item): bool => $item['variable'] === '$format'), 'at'), true), 'r1 CANARIO: image-card.php:64 asigna $format', $show($real['views']));
        $formatSites = array_filter($real['sites'], fn(array $item): bool => $item['key'] === 'format');
        $check($formatSites !== [], 'r2 el árbol tiene sitios que pasan la clave format (' . count($formatSites) . ')', $show($real['sites']));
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

})->setDescription('El mapa del código, R6b (ADR 0091): las variables reservadas de render() y _render() ($mode y $format) que asigna una vista o pasan los datos o las globales de un sitio, sobre un corpus propio y sobre el árbol, con el canario de image-card.php.')->setEffects([CliActions::EFFECT_FILES])->register();
