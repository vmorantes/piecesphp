<?php

//El mapa del código, R6a (ADR 0091): las vistas, quién las pinta y con qué variables, sobre un corpus propio y sobre el
//árbol, con canarios fijados por símbolo y el cotejo con bin/censo-plantillas. Escribe solo en su temporal, que borra.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Core\Atlas\ViewIndex;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-views', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasViews] Las vistas: render, _render, view, tabla e include, con sus variables\e[39m");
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

    //El corpus nombra sus cargadores con marcadores: escritos tal cual, bin/censo-plantillas los tomaría por plantillas reales.
    $unmask = fn(string $code): string => strtr($code, ['RNDR(' => 'render(', '::VW(' => '::view(', "'VW'" => "'view'"]);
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
    public function render(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        return '';
    }
    public function _render($name = "index.php", $data = [], bool $mode = true, bool $format = true)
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
    public function getGlobalVariables()
    {
        return $this->global_variables;
    }
}
PHP;
    $bootstrap = "<?php\nuse PiecesPHP\\Core\\BaseController;\nuse PiecesPHP\\Core\\Config;\n\nBaseController::setViewDir(Config::app_path() . \"/app/view/\");\n";
    $helper = <<<'PHP'
<?php
namespace Zz\Controllers;

use PiecesPHP\Core\BaseController;

class ZzHelper extends BaseController
{
    public function __construct($user = null, array $globalVariables = [])
    {
        parent::__construct(false);
        $this->setVariables($globalVariables);
    }
}
PHP;
    $controller = <<<'PHP'
<?php
namespace Zz\Controllers;

use PiecesPHP\Core\BaseController;

interface ZzSecrets
{
    const API_TOKEN = 'zz-dir-oculta';
}

class ZzController extends BaseController implements ZzSecrets
{
    const LANG_GROUP = 'zz-lang';
    const BASE_VIEW_DIR = 'zz';
    const OTHER_DIR = __DIR__ . '/../Other/';
    const API_KEY = 'zz-dir-oculta';
    const VIEWS_DIR = self::API_TOKEN . '/v';

    protected $helper;

    public function __construct()
    {
        parent::__construct();
        $this->setVariables(['user' => 'zz-global-user', 'langGroup' => 'zz-global-lang']);
        $this->helper = new ZzHelper(null, $this->getGlobalVariables());
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    public function listView()
    {
        $data = [];
        $data['langGroup'] = self::LANG_GROUP;
        $data['title'] = 'Zz título';
        $data['helper'] = $this->helper;
        $data['apiKey'] = 'zz-valor-que-no-se-ensena';
        $this->helper->RNDR('panel/header');
        $this->RNDR('list', $data);
    }

    public function methodDir()
    {
        $this->setInstanceViewDir(self::OTHER_DIR);
        $this->_RNDR('method.php', ['zzKey' => 'zz-en-metodo']);
    }

    public function conditionalDir(bool $x)
    {
        if ($x) {
            $this->setInstanceViewDir(__DIR__ . '/../Other/');
        }
        $this->_RNDR('conditional.php');
    }

    public function switchDir(int $x)
    {
        switch ($x) {
            case 1:
                $this->setInstanceViewDir(__DIR__ . '/../Other/');
            case 2:
                $this->_RNDR('switch.php');
                break;
        }
    }

    public function outside()
    {
        $this->_RNDR('../../../../../../zz-fuera.php');
    }

    public function secretDir()
    {
        $this->_RNDR(self::API_KEY . '/a.php');
        $this->_RNDR(self::VIEWS_DIR . '/b.php');
    }

    public function leaky(array $a)
    {
        $data = array_merge($a, ['apiKey' => 'zz-valor-secreto']);
        $this->RNDR('pub', $data);
    }

    public function leakyUnion(array $extra)
    {
        $data = ['zzPlain' => 'ghp_zz1234567890abcdef'] + $extra;
        $this->RNDR('pub', $data);
    }

    public function dynamicData(array $extra)
    {
        $this->RNDR('list', compact('extra'));
    }

    public function dynamicName()
    {
        $name = $this->pick();
        $this->RNDR($name);
    }

    public function pick(): string
    {
        return 'list';
    }

    public function foreign()
    {
        $mail = new ZzMail();
        $mail->RNDR(['k' => 'v']);
    }

    public function RNDR(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        return parent::RNDR(self::BASE_VIEW_DIR . '/' . trim($name, '/'), $data, $mode, $format);
    }

    public static function view(string $name, array $data = [])
    {
        return (new ZzController)->RNDR($name, $data);
    }
}

class ZzMail
{
    public function RNDR(array $data): string
    {
        return '';
    }
}

class ZzTable extends ZzController
{
    public function zz()
    {
        $tabla = ['a' => ['VW' => 'tabla-a']];
        foreach ($tabla as $fila) {
            $this->RNDR($fila['VW']);
        }
    }

    public function rows(): array
    {
        return [['VW' => 'zz-ajena']];
    }

    public function zzDynamic()
    {
        foreach ($this->rows() as $fila) {
            $this->RNDR($fila['VW']);
        }
    }
}

class ZzChain extends BaseController
{
    public function c1()
    {
        $this->_RNDR('chain/a1.php', ['langGroup' => 'zz-g1']);
        $this->_RNDR('chain/m.php', ['langGroup' => 'zz-g2']);
        $this->_RNDR('panel/card.php');
    }
}

class ZzNoCtor
{
    public function show()
    {
        $c = new BaseController();
        $c->_RNDR('panel/card.php');
    }
}

class ZzNewOnly
{
    public function make()
    {
        return new ZzNoCtor();
    }
}

class ZzPublic
{
    public function show()
    {
        ZzController::VW('pub', ['langGroup' => 'zz-pub']);
    }
}

class ZzManual extends BaseController
{
    public function __construct()
    {
        parent::__construct();
        $this->setInstanceViewDir(__DIR__ . '/../Manual/Views/');
    }

    public function chapter()
    {
        $chapter = $this->current();
        $this->_RNDR('manual/' . $chapter['idioma'] . '/' . $chapter['slug'] . '.php');
    }

    public function lookalike()
    {
        $chapter = $this->current();
        $this->_RNDR('otra/' . $chapter['idioma'] . '/' . $chapter['slug'] . '.php');
    }
}

class ZzManualNoIndex extends BaseController
{
    public function __construct()
    {
        parent::__construct();
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    public function chapter()
    {
        $chapter = $this->current();
        $this->_RNDR('manual/' . $chapter['idioma'] . '/' . $chapter['slug'] . '.php');
    }
}

class ZzManualEmpty extends BaseController
{
    public function __construct()
    {
        parent::__construct();
        $this->setInstanceViewDir(__DIR__ . '/../Empty/Views/');
    }

    public function chapter()
    {
        $chapter = $this->current();
        $this->_RNDR('manual/' . $chapter['idioma'] . '/' . $chapter['slug'] . '.php');
    }
}

function zzCard(array $data = [])
{
    $controller = new BaseController();
    return $controller->_RNDR('panel/card.php', $data);
}
PHP;
    $controller = $unmask($controller);
    $list = $unmask("<?php\n/**\n * @var string \$langGroup\n * @var string \$title\n */\n?>\n<div>\n<?php \$this->helper->_RNDR('panel/part.php', ['title' => \$title, 'langGroup' => \$langGroup]); ?>\n<?php \$helper->_RNDR('panel/part2.php'); ?>\n<?php include __DIR__ . '/inc/row.php'; ?>\n<?= \$zzSinAsignar ?>\n</div>\n");
    $chapterRow = fn(string $slug, string $lang, string $date = ", 'fecha' => '2026-01-01'"): string => "    ['slug' => '{$slug}', 'titulo' => 'Zz', 'rutas' => 'todos', 'secciones' => [['id' => 'zz', 'titulo' => 'Zz']], 'idioma' => '{$lang}', 'origen' => 'framework'{$date}],\n";
    $manualIndex = "<?php\n//Zz\nreturn [\n" . $chapterRow('00-zz', 'es') . $chapterRow('00-zz', 'en') . $chapterRow('10-sin-fecha', 'es', '') . "];\n";
    $manualDir = 'app/classes/Zz/Manual/Views/manual/';
    $files = [
        $manualDir . 'index.php' => $manualIndex,
        $manualDir . 'es/00-zz.php' => "<p>es</p>\n",
        $manualDir . 'en/00-zz.php' => "<p>en</p>\n",
        $manualDir . 'es/10-sin-fecha.php' => "<p>sin fecha</p>\n",
        $manualDir . 'es/99-suelto.php' => "<p>suelto</p>\n",
        'app/classes/Zz/Manual/Views/otra/index.php' => $manualIndex,
        'app/classes/Zz/Manual/Views/otra/es/00-zz.php' => "<p>otra</p>\n",
        'app/classes/Zz/Empty/Views/manual/index.php' => "<?php\nreturn [\n];\n",
        'app/core/bootstrap.php' => $bootstrap,
        'app/core/BaseController.php' => $base,
        'app/classes/Zz/Controllers/ZzHelper.php' => $helper,
        'app/classes/Zz/Controllers/ZzController.php' => $controller,
        'app/classes/Zz/Views/zz/list.php' => $list,
        'app/classes/Zz/Views/zz/inc/row.php' => "<p><?= \$title ?></p>\n",
        'app/classes/Zz/Views/zz/pub.php' => "<p><?= \$langGroup ?></p>\n",
        'app/classes/Zz/Views/zz/tabla-a.php' => "<p>a</p>\n",
        'app/classes/Zz/Views/conditional.php' => "<p>c</p>\n",
        'app/classes/Zz/Other/method.php' => "<p><?= \$zzKey ?></p>\n",
        'app/view/panel/header.php' => "<p>h</p>\n",
        'app/view/panel/part.php' => "<p><?= \$title ?></p>\n",
        'app/view/panel/part2.php' => "<p>p2</p>\n",
        'app/view/panel/card.php' => "<p>card</p>\n",
        'app/view/orphan.php' => $unmask("<?php \$this->_RNDR('panel/part.php'); ?>\n"),
        'app/view/chain/a1.php' => $unmask("<?php \$this->_RNDR('chain/b.php', ['langGroup' => \$langGroup]); ?>\n"),
        'app/view/chain/m.php' => $unmask("<?php \$this->_RNDR('chain/zz.php', ['langGroup' => \$langGroup]); ?>\n"),
        'app/view/chain/zz.php' => $unmask("<?php \$this->_RNDR('chain/b.php', ['langGroup' => \$langGroup]); ?>\n"),
        'app/view/chain/b.php' => $unmask("<?php \$this->_RNDR('chain/c.php', ['langGroup' => \$langGroup]); ?>\n"),
        'app/view/chain/c.php' => "<p><?= \$langGroup ?></p>\n",
    ];

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-views-' . bin2hex(random_bytes(4));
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
        //Un enlace simbólico con forma de vista: no entra en el universo (como en AtlasStore::sourceFiles()).
        if (!symlink($root . '/app/view/panel/header.php', $root . '/app/view/zz-enlace.php')) {
            throw new \RuntimeException('no se pudo crear el enlace del corpus');
        }
        $graph = (new AtlasStore($root . '/app', $root))->graph();
        //Un índice de tokens del corpus para Expression: el de src/ no lo contiene.
        $reflection = new \ReflectionClass(TokenIndex::class);
        $tokenIndex = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($tokenIndex, $root);
        $index = ViewIndex::build($graph, $root, $tokenIndex);
        $bySymbol = fn(array $built, string $symbol): array => array_values(array_filter($built['sites'], fn(array $site): bool => $site['symbol'] === $symbol));
        $ofFile = fn(array $built, string $file): array => array_values(array_filter($built['sites'], fn(array $site): bool => $site['file'] === $file));

        echoTerminal("\e[36m[a] Las tres piezas de la ruta\e[39m");
        $listView = $bySymbol($index, 'Zz\\Controllers\\ZzController::listView');
        $resolved = array_column($listView, 'resolved');
        $check($resolved === ['app/view/panel/header.php', 'app/classes/Zz/Views/zz/list.php'], 'a1 listView: la cabecera en la carpeta global (el ayudante no fija carpeta) y la vista con la carpeta y el prefijo de su clase', $show($listView));
        $own = $listView[1] ?? [];
        $check(($own['prefix']['value'] ?? null) === 'zz/' && str_ends_with((string) ($own['prefix']['at'] ?? ''), 'ZzController.php:' . (substr_count(explode('return parent::render', $controller)[0], "\n") + 1)) && ($own['name'] ?? null) === 'list' && ($own['family'] ?? null) === ViewIndex::FAMILY_RENDER, 'a2 DISCRIMINANTE: el prefijo sale del render() propio (constante y trim() por patrón), con su línea', $show($own));
        $check(($own['dir']['value'] ?? null) === 'app/classes/Zz/Views' && ($own['precision'] ?? null) === ViewIndex::EXACT && ($own['exists'] ?? false) === true, 'a3 la carpeta, del setInstanceViewDir() del constructor; exacta y existe', $show($own));
        $method = $bySymbol($index, 'Zz\\Controllers\\ZzController::methodDir');
        $check(count($method) === 1 && $method[0]['resolved'] === 'app/classes/Zz/Other/method.php' && $method[0]['family'] === ViewIndex::FAMILY_UNDERSCORE, 'a4 DISCRIMINANTE: un setInstanceViewDir() en el método domina la llamada y gana al del constructor; su valor es una constante con __DIR__; _render() no añade extensión', $show($method));
        $conditional = $bySymbol($index, 'Zz\\Controllers\\ZzController::conditionalDir');
        $check(count($conditional) === 1 && $conditional[0]['resolved'] === null && $conditional[0]['precision'] === ViewIndex::DYNAMIC && str_contains((string) ($conditional[0]['reason'] ?? ''), 'no domina') && str_contains((string) ($conditional[0]['reason'] ?? ''), 'app/classes/Zz/Views o app/classes/Zz/Other'), 'a5 DISCRIMINANTE: un setInstanceViewDir() dentro de un if no domina la llamada: la carpeta queda sin resolver, con las dos posibles (no la del constructor, en silencio)', $show($conditional));
        $switch = $bySymbol($index, 'Zz\\Controllers\\ZzController::switchDir');
        $check(count($switch) === 1 && $switch[0]['resolved'] === null && str_contains((string) ($switch[0]['reason'] ?? ''), 'no domina'), 'a7 DISCRIMINANTE: un setInstanceViewDir() en un `case` del switch que contiene la llamada en otro `case` no la domina', $show($switch));
        $outside = $bySymbol($index, 'Zz\\Controllers\\ZzController::outside');
        $check(count($outside) === 1 && $outside[0]['resolved'] === null && $outside[0]['precision'] === ViewIndex::DYNAMIC && str_contains((string) ($outside[0]['reason'] ?? ''), 'sale de src/'), 'a8 DISCRIMINANTE: un «..» de más que sale de src/ no se come: sin resolver, con su motivo', $show($outside));
        $card = $bySymbol($index, '\\Zz\\Controllers\\zzCard');
        $check(count($card) === 1 && $card[0]['resolved'] === 'app/view/panel/card.php' && str_contains((string) ($card[0]['dataReason'] ?? ''), 'parámetro'), 'a6 fuera de un controlador: new BaseController() y _render(); $data de un parámetro se lista con su motivo', $show($card));

        echoTerminal("\e[36m[b] Las otras familias\e[39m");
        $view = $bySymbol($index, 'Zz\\Controllers\\ZzPublic::show');
        $check(count($view) === 1 && $view[0]['family'] === ViewIndex::FAMILY_VIEW && $view[0]['resolved'] === 'app/classes/Zz/Views/zz/pub.php' && $view[0]['receiverClass'] === 'Zz\\Controllers\\ZzController' && ($view[0]['data']['langGroup']['value'] ?? null) === 'zz-pub', 'b1 DISCRIMINANTE: Clase::view() desde otra clase: la carpeta y el prefijo son de la clase del view(), y los datos los da quien llama', $show($view));
        $table = $bySymbol($index, 'Zz\\Controllers\\ZzTable::zz');
        $check(count($table) === 1 && $table[0]['family'] === ViewIndex::FAMILY_TABLE && $table[0]['resolved'] === 'app/classes/Zz/Views/zz/tabla-a.php', 'b2 DISCRIMINANTE: tabla: solo la cadena `\'view\' => …` del arreglo que recorre el foreach (no la de otro método de la clase)', $show($table));
        $tableDynamic = $bySymbol($index, 'Zz\\Controllers\\ZzTable::zzDynamic');
        $check(count($tableDynamic) === 1 && $tableDynamic[0]['family'] === ViewIndex::FAMILY_TABLE && $tableDynamic[0]['resolved'] === null && str_contains((string) ($tableDynamic[0]['reason'] ?? ''), 'tabla:'), 'b5 DISCRIMINANTE: un foreach sobre lo que devuelve un método: la tabla no se ata, sin resolver y con su motivo', $show($tableDynamic));
        $foreign = array_values(array_filter($index['foreign'], fn(array $item): bool => $item['symbol'] === 'Zz\\Controllers\\ZzController::foreign'));
        $check(count($foreign) === 1 && $bySymbol($index, 'Zz\\Controllers\\ZzController::foreign') === [] && array_filter($index['notSeen'], fn(array $item): bool => $item['symbol'] === 'Zz\\Controllers\\ZzController::foreign') === [], 'b3 DISCRIMINANTE: un render() de una clase que no es BaseController es ajeno: ni sitio ni «no visto»', $show(['foreign' => $foreign, 'notSeen' => $index['notSeen']]));
        $templates = array_column($index['templates'], 'id');
        $check(in_array('Zz\\Controllers\\ZzController::render', $templates, true) && in_array('Zz\\Controllers\\ZzController::view', $templates, true) && array_filter($index['sites'], fn(array $site): bool => $site['symbol'] === 'Zz\\Controllers\\ZzController::render') === [], 'b4 el render() propio y view() son plantillas, no sitios', $show($templates));

        echoTerminal("\e[36m[m] Los capítulos del manual, por convención\e[39m");
        $chapters = $bySymbol($index, 'Zz\\Controllers\\ZzManual::chapter');
        $renderedBy = fn(string $file): ?array => $index['views'][$file]['renderedBy'] ?? null;
        $ids = array_column($chapters, 'id');
        $check(array_column($chapters, 'resolved') === [$manualDir . 'es/00-zz.php', $manualDir . 'en/00-zz.php'] && array_unique(array_column($chapters, 'precision')) === [ViewIndex::BY_CONVENTION] && count(array_unique($ids)) === 2 && $renderedBy($manualDir . 'es/00-zz.php') === [$ids[0]] && $renderedBy($manualDir . 'en/00-zz.php') === [$ids[1]], 'm1 un sitio por capítulo declarado, todos en la línea del _render(), por convención', $show($chapters));
        $check($renderedBy($manualDir . 'es/99-suelto.php') === [], 'm2 DISCRIMINANTE: un archivo de la carpeta que el índice del manual no declara sigue sin pintar', $show($renderedBy($manualDir . 'es/99-suelto.php')));
        $check($renderedBy($manualDir . 'es/10-sin-fecha.php') === [], 'm3 DISCRIMINANTE: una fila sin uno de los textos que exige manualChapters() no se pinta, tampoco aquí', $show($renderedBy($manualDir . 'es/10-sin-fecha.php')));
        $check(array_slice(array_column($index['sites'], 'precision'), -2) === [ViewIndex::BY_CONVENTION, ViewIndex::BY_CONVENTION] && !in_array(ViewIndex::BY_CONVENTION, array_slice(array_column($index['sites'], 'precision'), 0, -2), true), 'm7 los capítulos van al final de los sitios: no desplazan a los demás de una lista con tope', $show(array_column($index['sites'], 'precision')));
        $lookalike = $bySymbol($index, 'Zz\\Controllers\\ZzManual::lookalike');
        $check(count($lookalike) === 1 && $lookalike[0]['resolved'] === null && $lookalike[0]['precision'] === ViewIndex::DYNAMIC && $renderedBy('app/classes/Zz/Manual/Views/otra/es/00-zz.php') === [], 'm4 DISCRIMINANTE: la misma concatenación sobre otra carpeta, aunque tenga un índice igual, no se resuelve', $show($lookalike));
        $noIndex = $bySymbol($index, 'Zz\\Controllers\\ZzManualNoIndex::chapter');
        $check(count($noIndex) === 1 && $noIndex[0]['precision'] === ViewIndex::DYNAMIC && str_contains((string) ($noIndex[0]['reason'] ?? ''), 'no existe'), 'm5 un clon sin manual: un sitio sin resolver, con su motivo', $show($noIndex));
        $emptyIndex = $bySymbol($index, 'Zz\\Controllers\\ZzManualEmpty::chapter');
        $check(count($emptyIndex) === 1 && $emptyIndex[0]['precision'] === ViewIndex::DYNAMIC && str_contains((string) ($emptyIndex[0]['reason'] ?? ''), 'ningún capítulo'), 'm6 un índice sin capítulos: igual, con el suyo', $show($emptyIndex));

        echoTerminal("\e[36m[c] Lo que no se resuelve, con su motivo\e[39m");
        $dynamicName = $bySymbol($index, 'Zz\\Controllers\\ZzController::dynamicName');
        $check(count($dynamicName) === 1 && $dynamicName[0]['resolved'] === null && $dynamicName[0]['precision'] === ViewIndex::DYNAMIC && str_contains((string) ($dynamicName[0]['reason'] ?? ''), 'nombre'), 'c1 el nombre de una llamada a un método: dinámica, con su motivo', $show($dynamicName));
        $dynamicData = $bySymbol($index, 'Zz\\Controllers\\ZzController::dynamicData');
        $check(count($dynamicData) === 1 && $dynamicData[0]['resolved'] === 'app/classes/Zz/Views/zz/list.php' && $dynamicData[0]['data'] === [] && str_contains((string) ($dynamicData[0]['dataReason'] ?? ''), 'compact') && in_array($dynamicData[0]['id'], array_column($index['dynamicData'], 'id'), true), 'c2 DISCRIMINANTE: compact() se lista como dinámico, sin inventar claves', $show($dynamicData));
        $orphan = array_values(array_filter($index['notSeen'], fn(array $item): bool => $item['file'] === 'app/view/orphan.php'));
        $check(count($orphan) === 1 && str_contains($orphan[0]['reason'], '$this'), 'c3 $this en una vista que nadie pinta: no visto, con su motivo', $show($orphan));
        $check(array_filter($index['unresolved'], fn(array $item): bool => $item['reason'] === '') === [] && array_filter($index['notSeen'], fn(array $item): bool => $item['reason'] === '') === [], 'c4 todo lo no resuelto y lo no visto lleva motivo');

        echoTerminal("\e[36m[d] Las variables, en el orden de extract()\e[39m");
        $listBound = $index['bound']['app/classes/Zz/Views/zz/list.php'] ?? [];
        $langGroups = $listBound['$langGroup'] ?? [];
        $listSite = (string) ($own['id'] ?? '');
        $fromData = array_values(array_filter($langGroups, fn(array $entry): bool => $entry['from'] === 'data' && $entry['site'] === $listSite));
        $fromGlobal = array_values(array_filter($langGroups, fn(array $entry): bool => $entry['from'] === 'global' && $entry['site'] === $listSite));
        $check(count($fromData) === 1 && ($fromData[0]['value'] ?? null) === 'zz-lang' && ($fromData[0]['symbol'] ?? null) === 'Zz\\Controllers\\ZzController::LANG_GROUP' && ($fromData[0]['overridden'] ?? false) === true && count($fromGlobal) === 1 && ($fromGlobal[0]['value'] ?? null) === 'zz-global-lang', 'd1 DISCRIMINANTE: lo global va después de $data y lo pisa: la clave de $data sale marcada `overridden`', $show($langGroups));
        $check(($listBound['$apiKey'][0]['value'] ?? null) === '…' && !str_contains((string) json_encode($index), 'zz-valor-que-no-se-ensena'), 'd2 DISCRIMINANTE: el valor de una clave con nombre de secreto no se enseña («…»)', $show($listBound['$apiKey'] ?? null));
        $check(($listBound['$title'][0]['value'] ?? null) === 'Zz título' && ($listBound['$user'][0]['from'] ?? null) === 'global' && ($listBound['$helper'][0]['class'] ?? null) === 'Zz\\Controllers\\ZzHelper', 'd3 $data[\'k\'] = literal, setVariables() del constructor y el objeto de $this->prop', $show($listBound));
        $partials = $ofFile($index, 'app/classes/Zz/Views/zz/list.php');
        $byName = array_column($partials, null, 'name');
        $part = $byName['panel/part.php'] ?? null;
        $check($part !== null && $part['resolved'] === 'app/view/panel/part.php' && $part['precision'] === ViewIndex::BY_VIEW && $part['receiverClass'] === 'Zz\\Controllers\\ZzHelper' && ($part['data']['langGroup']['value'] ?? null) === 'zz-global-lang', 'd4 DISCRIMINANTE: $this->helper->_render() desde la vista: $this tipado por quien la pinta, $this->helper por su new; y el langGroup que pasa es el global que pisó', $show($part));
        $part2 = $byName['panel/part2.php'] ?? null;
        $check($part2 !== null && $part2['resolved'] === 'app/view/panel/part2.php' && $part2['precision'] === ViewIndex::BY_VIEW, 'd5 $helper->_render() desde la vista: la variable, por el objeto que le llega en $data', $show($part2));
        $include = array_values(array_filter($partials, fn(array $site): bool => $site['family'] === ViewIndex::FAMILY_INCLUDE));
        $rowBound = $index['bound']['app/classes/Zz/Views/zz/inc/row.php'] ?? [];
        $check(count($include) === 1 && $include[0]['resolved'] === 'app/classes/Zz/Views/zz/inc/row.php' && isset($rowBound['$title']) && ($rowBound['$title'][0]['from'] ?? null) === 'incluye', 'd6 include __DIR__ . …: comparte las variables de la vista que incluye', $show(['include' => $include, 'row' => $rowBound]));
        $listView = $index['views']['app/classes/Zz/Views/zz/list.php'] ?? [];
        $check(in_array('$zzSinAsignar', $listView['uses'] ?? [], true) && !in_array('$this', $listView['uses'] ?? [], true) && ($listView['docVars']['$langGroup'] ?? null) === 'string' && count($listView['partials'] ?? []) === 3 && count($listView['renderedBy'] ?? []) === 2 && ($listView['kind'] ?? null) === ViewIndex::KIND_MODULE, 'd7 la vista: lo que usa y no asigna, sus @var, sus parciales y quién la pinta (listView y dynamicData)', $show($listView));

        echoTerminal("\e[36m[f] Vueltas, topes, enlaces y secretos\e[39m");
        $cBound = array_values(array_filter($index['bound']['app/view/chain/c.php']['$langGroup'] ?? [], fn(array $entry): bool => $entry['from'] === 'data'));
        $cValues = array_values(array_unique(array_map(fn(array $entry): string => array_key_exists('value', $entry) ? (string) $entry['value'] : '?', $cBound)));
        sort($cValues);
        $check($cBound !== [] && ($cValues === ['zz-g1', 'zz-g2'] || in_array('?', $cValues, true)), 'f1 DISCRIMINANTE: C→a1(g1), C→m(g2), a1→b, m→zz→b, b→c: c recibe los dos grupos o ninguno (dinámico), no el g1 de la primera vuelta', $show($cBound));
        $capped = ViewIndex::build($graph, $root, $tokenIndex, ['contexts' => 1, 'rounds' => 1]);
        $cappedReasons = array_column($capped['notSeen'], 'reason', 'file');
        $check(str_contains((string) ($cappedReasons['app/view/panel/card.php'] ?? ''), 'más de 1 objetos') && array_filter($capped['notSeen'], fn(array $item): bool => str_contains($item['reason'], 'no se estabilizan en 1 vueltas')) !== [], 'f2 DISCRIMINANTE: con topes de 1 objeto por vista y 1 vuelta, los dos se dicen en notSeen (card.php la pintan ZzChain y BaseController)', $show($capped['notSeen']));
        $check(array_filter($index['notSeen'], fn(array $item): bool => str_contains($item['reason'], 'objetos distintos') || str_contains($item['reason'], 'vueltas')) === [], 'f3 con los topes de serie, el corpus no los alcanza', $show($index['notSeen']));
        $check(!isset($index['views']['app/view/zz-enlace.php']) && isset($index['views']['app/view/panel/header.php']), 'f4 DISCRIMINANTE: un enlace simbólico con forma de vista no entra en el universo', $show(array_keys($index['views'])));
        $sitesFrom = new \ReflectionMethod(\PiecesPHP\Core\Atlas\Atlas::class, 'sitesFrom');
        $fromNew = $sitesFrom->invoke(null, $graph, $index, 'Zz\\Controllers\\ZzNewOnly::make');
        $fromShow = $sitesFrom->invoke(null, $graph, $index, 'Zz\\Controllers\\ZzNoCtor::show');
        $check($fromNew === [] && count($fromShow) === 1, 'f5 DISCRIMINANTE: Atlas::sitesFrom(): un `new` de una clase sin constructor (arista exacta a la clase) no trae los sitios de sus métodos', $show(['make' => $fromNew, 'show' => array_column($fromShow, 'id')]));
        $encoded = (string) json_encode($index, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $leaky = [...$bySymbol($index, 'Zz\\Controllers\\ZzController::leaky'), ...$bySymbol($index, 'Zz\\Controllers\\ZzController::leakyUnion')];
        $pubView = \PiecesPHP\Core\Atlas\Atlas::viewExplain($index, 'app/classes/Zz/Views/zz/pub.php', ['requests' => []]);
        $explained = (string) json_encode($pubView, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $check(count($leaky) === 2 && array_filter($leaky, fn(array $site): bool => !str_contains((string) ($site['dataReason'] ?? ''), "'…'")) === [] && !str_contains($encoded, 'zz-valor-secreto') && !str_contains($encoded, 'ghp_zz1234567890abcdef') && !str_contains($explained, 'zz-valor-secreto') && !str_contains($explained, 'ghp_zz1234567890abcdef') && str_contains($explained, 'leaky'), 'f6 DISCRIMINANTE: el motivo de un $data dinámico copia el código sin el valor de una clave secreta ni el de un literal con forma de credencial: ni en el índice ni en view()', $show(array_column($leaky, 'dataReason')));
        $secretSites = $bySymbol($index, 'Zz\\Controllers\\ZzController::secretDir');
        $check(count($secretSites) === 2 && array_filter($secretSites, fn(array $site): bool => $site['resolved'] !== null || !str_contains((string) ($site['reason'] ?? ''), 'nombre de secreto')) === [] && !str_contains($encoded, 'zz-dir-oculta'), 'f7 DISCRIMINANTE: Clase::CONSTANTE con nombre de secreto, o cuyo inicializador nombra una (la de una interfaz), no se lee: sin resolver y sin su valor en el índice', $show($secretSites));

        echoTerminal("\e[36m[e] Cobertura\e[39m");
        $families = $index['coverage']['families'];
        $check(array_sum(array_column($families, 'total')) === count($index['sites']) && array_sum($index['coverage']['precision']) === count($index['sites']), 'e1 las familias y las precisiones suman los sitios (' . count($index['sites']) . ')', $show($index['coverage']));
        $check(is_string(json_encode($index)), 'e2 el resultado se serializa a JSON');

        echoTerminal("\e[36m[r] El árbol, con canarios por símbolo\e[39m");
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $real = ViewIndex::build(AtlasStore::app()->graph(), $src, TokenIndex::get());
        echoTerminal("   {$real['milliseconds']} ms; vistas pintadas: {$real['coverage']['views']['rendered']} de {$real['coverage']['views']['universe']}; no vistos: " . count($real['notSeen']) . '; ajenos: ' . count($real['foreign']));
        foreach ($real['coverage']['families'] as $family => $count) {
            echoTerminal(sprintf('   %-8s %4d de %4d resueltos', $family, $count['resolved'], $count['total']));
        }
        echoTerminal('   precisión: ' . $show($real['coverage']['precision']) . '; langGroup por vista: ' . $show($real['coverage']['langGroup']));
        if ($detail) {
            foreach ($real['unresolved'] as $item) {
                echoTerminal("   {$item['file']}:{$item['line']} [{$item['family']}] {$item['symbol']}: {$item['reason']}");
            }
            foreach ($real['notSeen'] as $item) {
                echoTerminal("   NO VISTO {$item['file']}:{$item['line']} {$item['symbol']}: {$item['reason']}");
            }
        }
        $publications = 'Publications\\Controllers\\PublicationsController';
        $list = array_values(array_filter($bySymbol($real, $publications . '::listView'), fn(array $site): bool => $site['resolved'] === 'app/classes/Publications/Views/publications/list.php'));
        $listGroups = $real['bound']['app/classes/Publications/Views/publications/list.php']['$langGroup'] ?? [];
        $check(count($list) === 1 && $list[0]['precision'] === ViewIndex::EXACT && $list[0]['prefix']['value'] === 'publications/' && array_filter($listGroups, fn(array $entry): bool => ($entry['value'] ?? null) === \Publications\Controllers\PublicationsController::LANG_GROUP && ($entry['symbol'] ?? null) === $publications . '::LANG_GROUP') !== [], 'r1 PublicationsController::listView pinta publications/list.php, con langGroup = PublicationsController::LANG_GROUP (cotejado con la constante viva)', $show(['sitio' => $list, 'langGroup' => $listGroups]));
        $header = array_values(array_filter($ofFile($real, 'app/classes/Publications/Views/publications/list.php'), fn(array $site): bool => $site['family'] === ViewIndex::FAMILY_UNDERSCORE && $site['name'] === 'panel/built-in/content/page-header.php'));
        $check(count($header) === 1 && $header[0]['resolved'] === 'app/view/panel/built-in/content/page-header.php' && $header[0]['exists'], 'r2 DISCRIMINANTE: publications/list.php pinta con $this->helpController->_render() la cabecera de app/view, no la de su módulo', $show($header));
        $uploader = $bySymbol($real, '\\imageUploaderForCropperAdminViews');
        $check(count($uploader) === 1 && $uploader[0]['resolved'] === 'app/view/panel/built-in/utilities/image-upload-card/workspace.php' && $uploader[0]['exists'], 'r3 \\imageUploaderForCropperAdminViews: new BaseController() y _render() en la carpeta global', $show($uploader));
        $components = array_values(array_filter($ofFile($real, 'app/classes/PiecesPHP/Components/Views/publications/components.php'), fn(array $site): bool => $site['family'] === ViewIndex::FAMILY_VIEW));
        $check(count($components) === 1 && $components[0]['resolved'] === 'app/classes/Publications/Views/publications/public/util/components.php' && $components[0]['receiverClass'] === 'Publications\\Controllers\\PublicationsPublicController', 'r4 DISCRIMINANTE: la familia view cruza de módulo: PublicationsPublicController::view() desde una vista de Components pinta en Publications', $show($components));
        $tables = array_values(array_filter($real['sites'], fn(array $site): bool => $site['family'] === ViewIndex::FAMILY_TABLE));
        echoTerminal('   familia tabla en el árbol: ' . count($tables) . ' sitio(s); la prueba es b2, sobre el corpus');
        $check(array_filter($tables, fn(array $site): bool => !$site['exists']) === [], 'r5 los sitios de la familia tabla del árbol, si los hay, existen', $show($tables));
        $city = array_values(array_filter($bySymbol($real, 'PiecesPHP\\App\\Locations\\Controllers\\City::addForm'), fn(array $site): bool => in_array('PiecesPHP\\App\\Locations\\Controllers\\HelperController::localRender', (array) ($site['via'] ?? []), true)));
        $cityData = (array) ($city[0]['data'] ?? []);
        $check(count($city) === 1 && $cityData !== [] && array_diff(array_keys($cityData), array_keys((array) $city[0]['globals'])) === [] && $city[0]['resolved'] === null && str_contains((string) ($city[0]['reason'] ?? ''), 'carpeta'), 'r6 localRender() de Locations: setVariables($data) hace globales las mismas claves de $data (lo global pisa); su carpeta (`?? __DIR__`) no se resuelve y lo dice', $show($city));

        $manual = 'app/classes/MySpace/Views/manual/';
        if (is_file($src . '/' . $manual . 'index.php')) {
            //La lista de la app, por su propio require, contra lo que el índice leyó por tokens.
            $declared = array_map(fn(array $chapter): string => $manual . $chapter['idioma'] . '/' . $chapter['slug'] . '.php', require $src . '/' . $manual . 'index.php');
            $painted = array_column($bySymbol($real, 'MySpace\\Controllers\\MySpaceController::manual'), 'precision', 'resolved');
            $painted = array_keys($painted, ViewIndex::BY_CONVENTION, true);
            sort($declared);
            sort($painted);
            $check($declared === $painted, 'r7 MySpaceController::manual() pinta los capítulos que declara el índice del manual, y ninguno más (' . count($painted) . ')', $show(array_merge(array_diff($declared, $painted), array_diff($painted, $declared))));
        } else {
            echoTerminal('   r7 NO APLICA: el árbol no tiene manual generado');
        }

        echoTerminal("\e[36m[s] El cotejo con bin/censo-plantillas\e[39m");
        //En la distribución, sin el censo (no viaja), s1 y s2 no aplican; aquí, que falte es su fallo.
        if (\Terminal\Distribution::applies('s1 y s2', ['bin/censo-plantillas'])) {
            $repository = dirname($src);
            $output = [];
            $status = 0;
            //RETORNO-IGNORADO: `exec()` devuelve la última línea; lo que se lee es $output entero.
            exec('cd ' . escapeshellarg($repository) . ' && bin/censo-plantillas --json 2>/dev/null', $output, $status);
            $census = json_decode(implode("\n", $output), true);
            $censusSites = is_array($census) && is_array($census['resueltas'] ?? null) ? $census['resueltas'] : [];
            $check($status === 0 && count($censusSites) > 200, 's1 el censo responde y ve más de 200 llamadas (' . count($censusSites) . ')', "código {$status}");
            $mine = [];
            foreach ($real['sites'] as $site) {
                $mine[$site['file'] . ':' . $site['line'] . ':' . $site['family']][] = $site['resolved'];
            }
            $same = 0;
            $outside = 0;
            $different = [];
            foreach ($censusSites as $item) {
                $file = mb_substr((string) $item['archivo'], 4);
                if (str_contains($file, '/local-tests/')) {
                    $outside++;
                    continue;
                }
                $expected = mb_substr((string) $item['resuelta'], 4);
                if (in_array($expected, $mine[$file . ':' . $item['linea'] . ':' . $item['familia']] ?? [], true)) {
                    $same++;
                } else {
                    $different[] = $file . ':' . $item['linea'] . ' ' . $item['familia'] . ' → censo ' . $expected . ', índice ' . $show($mine[$file . ':' . $item['linea'] . ':' . $item['familia']] ?? null);
                }
            }
            echoTerminal("   iguales: {$same}; distintos: " . count($different) . "; del censo en local-tests (fuera del universo del índice): {$outside}");
            $check($different === [] && $same > 200, "s2 DISCRIMINANTE: todo sitio que el censo resuelve fuera de local-tests, el índice lo resuelve igual, al mismo archivo ({$same})", implode(' | ', array_slice($different, 0, 5)));
        }
        $check(is_string(json_encode($real)), 's3 el resultado del árbol se serializa a JSON');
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

})->setDescription('El mapa del código, R6a (ADR 0091): las vistas (render, _render, view, tabla e include), quién las pinta y con qué variables, sobre un corpus propio, con canarios del árbol fijados por símbolo y el cotejo con bin/censo-plantillas.')->setEffects([CliActions::EFFECT_FILES])->register();
