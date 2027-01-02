<?php

//El mapa del código, R2a (ADR 0091): índice y grafo de un corpus difícil (esperado a mano), incrementalidad y canarios.
//Escribe en su temporal propio, que borra al acabar, y en files/atlas/ (sin versionar).
//@areas nucleo
//@lane alone planta en src/app y exige que el índice no cambie por nada más

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasChecks;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Core\Atlas\SymbolCensus;
use PiecesPHP\Core\Atlas\SymbolIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-symbols', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasSymbols] El índice de símbolos y el grafo de llamadas: exactos, incrementales y con sus canarios\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 600);
    $diff = fn(array $expected, array $got): string => 'faltan ' . $show(array_values(array_diff($expected, $got))) . '; sobran ' . $show(array_values(array_diff($got, $expected)));

    //El corpus: lo difícil de leer con tokens, en tres archivos y uno de app/config/ (sus valores no van al índice).
    $corpus = [
        'app/a.php' => <<<'CORPUS_A'
<?php
namespace Zz\A;

use Zz\B\Helper as H;
use function Zz\B\tool;

#[\Attribute]
final class Attr { public function __construct(public string $name = 'x') {} }

interface Shape { public function area(): float; }

enum Suit: string implements Shape {
    case Hearts = 'H';
    case Spades = 'S';
    const WILD = self::Spades;
    public function area(): float { return 1.0; }
    public static function pick(): self { return self::from('H'); }
}

trait Greets {
    public function hello(): string { return 'hi'; }
    public function callParent(): string { return parent::describe(); }
}

trait Waves {
    public function hello(): string { return 'wave'; }
}

abstract class Base {
    protected ?H $helper = null;
    public function describe(): string { return 'base'; }
    abstract protected function make(int $n, string ...$rest): static;
}

#[Attr(name: 'child')]
class Child extends Base implements Shape {
    use Greets, Waves { Greets::hello insteadof Waves; Waves::hello as protected wave; }
    public const LIMIT = 3, OTHER = 4;
    private static int $count = 0;
    public function __construct(private readonly H $tool, public int $size = 2) {}
    public function area(): float { return $this->describe() === 'base' ? 2.0 : 0.0; }
    protected function make(int $n, string ...$rest): static { return new static(new H(), $n); }
    /** Ejecuta todo. Y más. */
    public function run(H $h, $loose): string {
        $local = new H();
        $h->assist();
        $local->assist();
        $loose->assist();
        $this->helper->assist();
        $this->tool->assist();
        $fn = fn(int $x): int => $x + strlen("{$this->describe()}(");
        $closure = function () use ($h) { return $h->assist(); };
        $nested = function () { return fn() => fn() => $this->describe(); };
        $anon = new class(1) extends Base { public function __construct(public int $v) {} protected function make(int $n, string ...$rest): static { return $this; } };
        $first = strlen(...);
        $method = H::make(...);
        $dyn = 'strlen';
        $dyn('x');
        $this->{$dyn}();
        $text = <<<EOT
            Not::code() and $h->notCall (
            EOT;
        $now = <<<'EOT'
            Nor::this() -> that()
            EOT;
        $result = match (true) { $loose === 1 => tool(), default => \Zz\B\tool() };
        call_user_func('Zz\B\tool');
        call_user_func([H::class, 'make']);
        call_user_func($dyn);
        return self::LIMIT . $text . $now . $this->wave() . $first('ab') . $method() . $closure() . $fn(1) . $anon->v . $result . $nested()()();
    }
}
CORPUS_A,
        'app/b.php' => <<<'CORPUS_B'
<?php
namespace Zz\B;

function tool(): string { return 'b'; }

class Helper {
    public function assist(): string { return tool(); }
    public static function make(): self { return new self(); }
}

if (!function_exists('Zz\B\maybe')) {
    function maybe(): int { return 1; }
}
CORPUS_B,
        'app/c.php' => <<<'CORPUS_C'
<?php
namespace Zz\C;

function tool(): string { return 'c'; }

function useBoth(): string { return tool() . \Zz\B\tool(); }
CORPUS_C,
        'app/config/values.php' => <<<'CORPUS_CONFIG'
<?php
function zz_config_reader($secret = 'abc-not-a-key'): string { return $secret; }
CORPUS_CONFIG,
    ];
    //Lo esperado, revisado a mano: «S tipo id línea-fin» y «E desde -> hacia [precisión] archivo:línea escrito».
    $expectedSymbols = [
        'S class Zz\\A\\Attr 8-8',
        'S method Zz\\A\\Attr::__construct 8-8',
        'S property Zz\\A\\Attr::$name 8-8',
        'S interface Zz\\A\\Shape 10-10',
        'S method Zz\\A\\Shape::area 10-10',
        'S enum Zz\\A\\Suit 12-18',
        'S method Zz\\A\\Suit::area 16-16',
        'S method Zz\\A\\Suit::pick 17-17',
        'S trait Zz\\A\\Greets 20-23',
        'S method Zz\\A\\Greets::hello 21-21',
        'S method Zz\\A\\Greets::callParent 22-22',
        'S trait Zz\\A\\Waves 25-27',
        'S method Zz\\A\\Waves::hello 26-26',
        'S class Zz\\A\\Base 29-33',
        'S method Zz\\A\\Base::describe 31-31',
        'S method Zz\\A\\Base::make 32-32',
        'S class Zz\\A\\Child 36-72',
        'S method Zz\\A\\Child::__construct 40-40',
        'S property Zz\\A\\Child::$tool 40-40',
        'S property Zz\\A\\Child::$size 40-40',
        'S method Zz\\A\\Child::area 41-41',
        'S method Zz\\A\\Child::make 42-42',
        'S method Zz\\A\\Child::run 44-71',
        'S arrow app/a.php:51 51-51',
        'S closure app/a.php:52 52-52',
        'S closure app/a.php:53 53-53',
        'S arrow app/a.php:53#2 53-53',
        'S arrow app/a.php:53#3 53-53',
        'S anonymous-class app/a.php:54 54-54',
        'S method app/a.php:54::__construct 54-54',
        'S property app/a.php:54::$v 54-54',
        'S method app/a.php:54::make 54-54',
        'S case Zz\\A\\Suit::Hearts 13-13',
        'S case Zz\\A\\Suit::Spades 14-14',
        'S constant Zz\\A\\Suit::WILD 15-15',
        'S property Zz\\A\\Base::$helper 30-30',
        'S constant Zz\\A\\Child::LIMIT 38-38',
        'S constant Zz\\A\\Child::OTHER 38-38',
        'S property Zz\\A\\Child::$count 39-39',
        'S function \\Zz\\B\\tool 4-4',
        'S class Zz\\B\\Helper 6-9',
        'S method Zz\\B\\Helper::assist 7-7',
        'S method Zz\\B\\Helper::make 8-8',
        'S function \\Zz\\B\\maybe 12-12',
        'S function \\Zz\\C\\tool 4-4',
        'S function \\Zz\\C\\useBoth 6-6',
        'S function \\zz_config_reader 2-2',
    ];
    $expectedEdges = [
        'E Zz\\A\\Suit::pick -> BackedEnum::from [nativa] app/a.php:17 self::from',
        'E Zz\\A\\Greets::callParent -> - [por nombre] app/a.php:22 parent::describe c=1',
        'E Zz\\A\\Child::area -> Zz\\A\\Base::describe [exacta] app/a.php:41 $this->describe',
        'E Zz\\A\\Child::make -> Zz\\A\\Child::__construct [por nombre] app/a.php:42 new static c=1',
        'E Zz\\A\\Child::make -> Zz\\B\\Helper [exacta] app/a.php:42 new H',
        'E Zz\\A\\Child::run -> Zz\\B\\Helper [exacta] app/a.php:45 new H',
        'E Zz\\A\\Child::run -> Zz\\B\\Helper::assist [exacta] app/a.php:46 $h->assist',
        'E Zz\\A\\Child::run -> Zz\\B\\Helper::assist [exacta] app/a.php:47 $local->assist',
        'E Zz\\A\\Child::run -> - [por nombre] app/a.php:48 $loose->assist c=1',
        'E Zz\\A\\Child::run -> Zz\\B\\Helper::assist [exacta] app/a.php:49 $this->helper->assist',
        'E Zz\\A\\Child::run -> Zz\\B\\Helper::assist [exacta] app/a.php:50 $this->tool->assist',
        'E app/a.php:51 -> \\strlen [nativa] app/a.php:51 strlen',
        'E app/a.php:51 -> Zz\\A\\Base::describe [exacta] app/a.php:51 $this->describe',
        'E app/a.php:52 -> Zz\\B\\Helper::assist [exacta] app/a.php:52 $h->assist',
        'E app/a.php:53#3 -> Zz\\A\\Base::describe [exacta] app/a.php:53 $this->describe',
        'E Zz\\A\\Child::run -> app/a.php:54::__construct [exacta] app/a.php:54 new class',
        'E Zz\\A\\Child::run -> \\strlen [nativa] app/a.php:55 strlen',
        'E Zz\\A\\Child::run -> Zz\\B\\Helper::make [exacta] app/a.php:56 H::make',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:58 $dyn(…)',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:59 ->{…}(…)',
        'E Zz\\A\\Child::run -> \\Zz\\B\\tool [exacta] app/a.php:66 tool',
        'E Zz\\A\\Child::run -> \\Zz\\B\\tool [exacta] app/a.php:66 \\Zz\\B\\tool',
        'E Zz\\A\\Child::run -> \\call_user_func [nativa] app/a.php:67 call_user_func',
        'E Zz\\A\\Child::run -> \\Zz\\B\\tool [exacta] app/a.php:67 call_user_func(\'Zz\\B\\tool\')',
        'E Zz\\A\\Child::run -> \\call_user_func [nativa] app/a.php:68 call_user_func',
        'E Zz\\A\\Child::run -> Zz\\B\\Helper::make [exacta] app/a.php:68 call_user_func([…::class, …])',
        'E Zz\\A\\Child::run -> \\call_user_func [nativa] app/a.php:69 call_user_func',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:69 call_user_func($dyn…)',
        'E Zz\\A\\Child::run -> Zz\\A\\Waves::hello [exacta] app/a.php:70 $this->wave',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:70 $first(…)',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:70 $method(…)',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:70 $closure(…)',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:70 $fn(…)',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:70 $nested(…)',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:70 expresión(…)',
        'E Zz\\A\\Child::run -> - [dinámica] app/a.php:70 expresión(…)',
        'E Zz\\B\\Helper::assist -> \\Zz\\B\\tool [exacta] app/b.php:7 tool',
        'E Zz\\B\\Helper::make -> Zz\\B\\Helper [exacta] app/b.php:8 new self',
        'E app/b.php -> \\function_exists [nativa] app/b.php:11 function_exists',
        'E \\Zz\\C\\useBoth -> \\Zz\\C\\tool [exacta] app/c.php:6 tool',
        'E \\Zz\\C\\useBoth -> \\Zz\\B\\tool [exacta] app/c.php:6 \\Zz\\B\\tool',
    ];

    $render = function (CallGraph $graph): array {
        $symbols = [];
        foreach ($graph->symbols() as $id => $symbol) {
            $symbols[] = "S {$symbol['kind']} {$id} {$symbol['line']}-{$symbol['endLine']}";
        }
        $edges = [];
        foreach ($graph->edges() as $edge) {
            $edges[] = "E {$edge['from']} -> " . ($edge['to'] ?? '-') . " [{$edge['precision']}] {$edge['at']} {$edge['written']}" . (isset($edge['candidateCount']) ? " c={$edge['candidateCount']}" : '');
        }
        return [$symbols, $edges];
    };
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-corpus-' . bin2hex(random_bytes(4));
    $write = function (string $file, string $code) use ($root): void {
        $folder = dirname($root . '/' . $file);
        if ((!is_dir($folder) && !mkdir($folder, 0777, true)) || file_put_contents($root . '/' . $file, $code) === false) {
            throw new \RuntimeException("no se pudo escribir el corpus en {$root}/{$file}");
        }
    };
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

    $plantedSuffix = bin2hex(random_bytes(4));
    $planted = [basepath("app/cache/zz-atlas-symbols-{$plantedSuffix}"), basepath("app/zz-prueba-atlas-symbols-{$plantedSuffix}")];
    //Si el proceso muere a mitad (un fatal, un exit), lo plantado en src/app no se queda.
    register_shutdown_function(static function () use ($planted, $remove): void {
        foreach ($planted as $folder) {
            $remove($folder);
        }
    });

    try {
        foreach ($corpus as $file => $code) {
            $write($file, $code);
        }
        $memory = new AtlasStore($root . '/app', $root);
        [$symbols, $edges] = $render($memory->graph());
        sort($symbols);
        sort($edges);
        $wantSymbols = $expectedSymbols;
        $wantEdges = $expectedEdges;
        sort($wantSymbols);
        sort($wantEdges);

        //─── a · El índice, exacto ──────────────────────────────────────────────────────────────────────
        echoTerminal('[a] El índice de símbolos del corpus, exacto');
        $check($symbols === $wantSymbols, 'a1 ' . count($wantSymbols) . ' símbolos con su tipo, su id y sus líneas: idénticos a lo esperado', $diff($wantSymbols, $symbols));
        $graph = $memory->graph();
        $make = $graph->symbol('Zz\\A\\Child::make') ?? [];
        $check(array_map(fn(array $p): array => [$p['name'], $p['type'], $p['variadic']], $make['params'] ?? []) === [['$n', 'int', false], ['$rest', 'string', true]] && ($make['returnType'] ?? null) === 'static' && ($make['modifiers'] ?? null) === ['protected'], 'a2 los parámetros (tipo y variádico), el retorno y los modificadores de Child::make', $show($make));
        $run = $graph->symbol('Zz\\A\\Child::run') ?? [];
        $child = $graph->symbol('Zz\\A\\Child') ?? [];
        $check(($run['summary'] ?? null) === 'Ejecuta todo.' && ($child['attributes'] ?? null) === ["#[Attr(name: 'child')]"] && ($graph->symbol('Zz\\A\\Attr')['attributes'] ?? null) === ['#[\\Attribute]'], 'a3 la primera frase del docblock y los atributos como texto', $show([$run['summary'] ?? null, $child['attributes'] ?? null]));
        $check(($child['extends'] ?? null) === 'Zz\\A\\Base' && ($child['implements'] ?? null) === ['Zz\\A\\Shape'] && ($child['traits'] ?? null) === ['Zz\\A\\Greets', 'Zz\\A\\Waves'] && ($child['traitRules'] ?? null) === ['Greets::hello insteadof Waves', 'Waves::hello as protected wave'], 'a4 extends, implements, los traits y sus reglas insteadof y as', $show($child));
        $suit = $graph->symbol('Zz\\A\\Suit') ?? [];
        $tool = $graph->symbol('Zz\\A\\Child::$tool') ?? [];
        $helper = $graph->symbol('Zz\\A\\Base::$helper') ?? [];
        $check(($suit['backingType'] ?? null) === 'string' && ($suit['implements'] ?? null) === ['Zz\\A\\Shape'] && ($tool['promoted'] ?? null) === true && ($tool['modifiers'] ?? null) === ['private', 'readonly'] && ($helper['type'] ?? null) === '?H' && ($helper['classType'] ?? null) === 'Zz\\B\\Helper', 'a5 el enum respaldado con su interfaz, la propiedad promovida y el tipo de clase de una propiedad', $show([$suit, $tool, $helper]));
        $check(($graph->symbol('\\Zz\\B\\maybe')['conditional'] ?? null) === true && ($graph->symbol('\\Zz\\B\\tool')['conditional'] ?? null) === false, 'a6 la función declarada dentro de un if es condicional; la otra, no');
        $config = $graph->symbol('\\zz_config_reader') ?? [];
        $check(($config['params'][0]['default'] ?? null) === '…' && !str_contains((string) json_encode($config), 'abc-not-a-key'), 'a7 en app/config/ el valor por defecto de un parámetro no entra en el índice', $show($config));
        foreach ($corpus as $file => $code) {
            $extracted = SymbolIndex::extract($code, $file);
            $check(SymbolCensus::count($code) === SymbolCensus::fromSymbols($extracted['symbols']) && $extracted['unindexed'] === [], "a8 {$file}: el censo token a token y el índice cuentan lo mismo, sin nada sin indexar", $show([SymbolCensus::count($code), SymbolCensus::fromSymbols($extracted['symbols'])]));
        }
        echoTerminal(' ');

        //─── b · El grafo, exacto ───────────────────────────────────────────────────────────────────────
        echoTerminal('[b] El grafo de llamadas del corpus, exacto (cada arista con su precisión)');
        $check($edges === $wantEdges, 'b1 ' . count($wantEdges) . ' aristas: idénticas a lo esperado', $diff($wantEdges, $edges));
        $byName = array_values(array_filter($graph->callees('Zz\\A\\Child::run'), fn(array $edge): bool => $edge['written'] === '$loose->assist'));
        $check(($byName[0]['precision'] ?? null) === CallGraph::BY_NAME && ($byName[0]['candidates'] ?? null) === ['Zz\\B\\Helper::assist'], 'b2 $loose->assist (sin tipo): por nombre, con su candidato', $show($byName));
        $inTrait = array_values(array_filter($graph->callees('Zz\\A\\Greets::callParent'), fn(array $edge): bool => $edge['written'] === 'parent::describe'));
        $check(($inTrait[0]['precision'] ?? null) === CallGraph::BY_NAME && ($inTrait[0]['candidates'] ?? null) === ['Zz\\A\\Base::describe'], 'b3 parent:: en un trait: por nombre (lo da la clase que lo usa)', $show($inTrait));
        $callers = array_column($graph->callers('Zz\\B\\Helper::assist'), 'precision');
        $check(count(array_filter($callers, fn(string $p): bool => $p === CallGraph::EXACT)) === 5 && in_array(CallGraph::BY_NAME, $callers, true), 'b4 los llamantes de Helper::assist: 5 exactos (parámetro, new, dos propiedades, closure) y el por nombre', $show($callers));
        echoTerminal(' ');

        //─── c · Incrementalidad ────────────────────────────────────────────────────────────────────────
        echoTerminal('[c] Cambiar, añadir y borrar un archivo da lo mismo que una pasada entera');
        $saved = new AtlasStore($root . '/app', $root, $root . '/atlas');
        $first = $saved->refresh();
        $check($first['reindexed'] === count($corpus) && $first['full'] === true && is_file($root . '/atlas/index.json') && is_file($root . '/atlas/.gitignore') && (string) file_get_contents($root . '/atlas/.gitignore') === AtlasStore::GITIGNORE, 'c1 la primera pasada lee los ' . count($corpus) . ' archivos y guarda el índice con su .gitignore', $show($first));
        $again = (new AtlasStore($root . '/app', $root, $root . '/atlas'))->refresh();
        $check($again['reindexed'] === 0 && $again['full'] === false, 'c2 otro proceso con lo guardado no vuelve a leer nada', $show($again));
        $write('app/b.php', $corpus['app/b.php'] . "\nfunction extra(): string { return tool(); }\n");
        $write('app/d.php', "<?php\nnamespace Zz\\D;\n\nfunction useHelper(\\Zz\\B\\Helper \$h): string { return \$h->assist(); }\n");
        $removed = unlink($root . '/app/c.php');
        $check($removed && !$saved->check()['upToDate'] && $saved->check()['changed'] === ['app/b.php'] && $saved->check()['added'] === ['app/d.php'] && $saved->check()['removed'] === ['app/c.php'], 'c3 check() ve el cambiado, el nuevo y el borrado sin escribir', $show($saved->check()));
        $incremental = $saved->refresh();
        $check($incremental['reindexed'] === 2 && $incremental['removed'] === 1, 'c4 la incremental vuelve a leer 2 (el cambiado y el nuevo) y retira 1', $show($incremental));
        $full = new AtlasStore($root . '/app', $root);
        $check($render($saved->graph()) === $render($full->graph()), 'c5 DISCRIMINANTE: el índice y el grafo incrementales son idénticos a los de una pasada entera', $diff($render($full->graph())[1], $render($saved->graph())[1]));
        $check(!is_file($root . '/atlas/files/app/c.php.json') && is_file($root . '/atlas/files/app/d.php.json') && $saved->check()['upToDate'], 'c6 el JSON del borrado se retira, el del nuevo se guarda y queda al día');
        $fresh = (new AtlasStore($root . '/app', $root, $root . '/atlas'));
        $check($render($fresh->graph()) === $render($full->graph()) && $fresh->lastRun()['reindexed'] === 0, 'c7 un proceso nuevo lee lo guardado (sin releer nada) y da lo mismo que la pasada entera', $show($fresh->lastRun()));
        //R7: el MCP tiene el grafo en memoria; otro proceso pone al día lo guardado tras una edición; atlas_status no puede servir el viejo.
        $mcp = new AtlasStore($root . '/app', $root, $root . '/atlas');
        $mcp->graph();
        $appStore = new \ReflectionProperty(AtlasStore::class, 'app');
        $previousApp = $appStore->getValue();
        $appStore->setValue(null, $mcp);
        try {
            $write('app/d.php', "<?php\nnamespace Zz\\D;\n\nfunction useHelper(\\Zz\\B\\Helper \$h): string { return \$h->assist(); }\nfunction zzStatusNew(): void {}\n");
            (new AtlasStore($root . '/app', $root, $root . '/atlas'))->refresh();
            $status = Atlas::status();
            $known = $mcp->graph()->canonicalId('Zz\\D\\zzStatusNew') ?? $mcp->graph()->canonicalId('\\Zz\\D\\zzStatusNew');
            $check($known !== null && $status['upToDateBeforeAsking'] === false && $status['saved']['upToDate'] === true, 'c8 DISCRIMINANTE: atlas_status con lo guardado al día por otro proceso y la memoria vieja: refresca, ve la función nueva y dice que no estaba al día (R7)', $show(['nueva' => $known, 'antes' => $status['upToDateBeforeAsking'], 'stale' => $status['staleBeforeAsking']]));
        } finally {
            $appStore->setValue(null, $previousApp);
            Atlas::reset();
        }
        echoTerminal(' ');

        //─── d · src/app: canarios, symbol_uses y lo que no se enseña ─────────────────────────────────────
        echoTerminal('[d] src/app: los canarios por símbolo, symbol_uses ampliado y los valores que no se enseñan');
        $app = AtlasStore::app()->graph();
        $canaries = AtlasChecks::canaries($app, basepath(''));
        $check($canaries === [], 'd1 los siete canarios (clase, trait, enum, función global, método estático con sus llamantes, llamada por nombre y $this heredado)', $show($canaries));
        $security = SettingsController::class . '::ROLES_SECURITY_AND_AI';
        $constant = Atlas::symbolUses($security);
        $check(is_array($constant) && array_keys($constant) === ['symbol', 'declaredAt', 'owner', 'value', 'valueNote', 'comment', 'uses', 'routes', 'precision'], 'd2 symbol_uses de una constante: la respuesta de R1, con sus mismas claves', $show(is_array($constant) ? array_keys($constant) : null));
        $method = Atlas::symbolUses(AtlasChecks::CANARY_STATIC);
        $froms = array_column($method['callers']['items'] ?? [], 'from');
        $check(in_array('PiecesPHP\\UserSystem\\Controllers\\UsersController::login', $froms, true), 'd3 symbol_uses de un método: sus llamantes, entre ellos el acceso', $show($froms));
        $class = Atlas::symbolUses('PiecesPHP\\Core\\Atlas\\AtlasStore');
        $check(($class['new']['total'] ?? 0) >= 1 && ($class['staticCalls']['total'] ?? 0) >= 1, 'd4 symbol_uses de una clase: sus new y sus Clase::', $show([$class['new']['total'] ?? null, $class['staticCalls']['total'] ?? null]));
        $secret = Atlas::symbol(\PiecesPHP\Core\Config::class . '::DEFAULT_APP_KEY');
        $check(is_array($secret) && !array_key_exists('value', $secret['declaration']) && !str_contains((string) json_encode($secret), (string) \PiecesPHP\Core\Config::DEFAULT_APP_KEY), 'd5 symbol de una constante con nombre de secreto no enseña su valor (el índice no guarda valores)');
        $search = Atlas::search('resolveByIdentifier', 'method');
        $check(($search['total'] ?? 0) === 1 && ($search['results'][0]['id'] ?? null) === AtlasChecks::CANARY_STATIC, 'd6 search por nombre y tipo', $show($search));
        $check(Atlas::symbol('Zz\\No\\Existe') === null && Atlas::symbolUses('Zz\\No\\Existe::nada') === null, 'd7 lo que no existe: null');

        //Lo que otra suite planta en src/app mientras corre: ni entra en los índices ni hace reescribir files/atlas/.
        AtlasStore::app()->refresh();
        $indexFile = dirname(rtrim(basepath(''), '/')) . '/files/atlas/' . AtlasStore::INDEX_FILE;
        $indexBefore = sha1_file($indexFile);
        //Con una constante: TokenIndex descarta un archivo sin `::`, `const ` ni `Route(`.
        foreach ($planted as $number => $folder) {
            if (!mkdir($folder) || file_put_contents("{$folder}/a.php", "<?php\nclass ZzPlanted{$plantedSuffix}N{$number} { const PLANTED = 1; }\n") === false) {
                throw new \RuntimeException("no se pudo plantar en {$folder}");
            }
        }
        $seenByStore = array_values(array_filter(array_keys(AtlasStore::app()->currentHashes()), fn(string $file): bool => str_contains($file, $plantedSuffix)));
        $run = AtlasStore::app()->refresh();
        $check($seenByStore === [] && $run['reindexed'] === 0 && $run['written'] === false && $indexBefore !== false && sha1_file($indexFile) === $indexBefore,
            'd8 DISCRIMINANTE: un PHP en una carpeta de prueba de src/app/cache y otro en src/app/zz-prueba-…: AtlasStore no los ve y files/atlas/ no se reescribe', $show([$seenByStore, $run]));
        TokenIndex::reset();
        $seenByTokens = array_values(array_filter(array_keys($planted), fn(int $number): bool => TokenIndex::get()->declaresClass("ZzPlanted{$plantedSuffix}N{$number}")));
        $check($seenByTokens === [], 'd9 DISCRIMINANTE: TokenIndex tampoco los ve', $show($seenByTokens));

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
        foreach ($planted as $folder) {
            $remove($folder);
        }
        TokenIndex::reset();
    }
    $check(!file_exists($root) && array_filter($planted, 'file_exists') === [], 'los temporales de la suite quedan borrados', $show([$root, ...$planted]));

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R2a (ADR 0091): el índice de símbolos y el grafo de llamadas de un corpus difícil, exactos; la incrementalidad contra una pasada entera; los canarios por símbolo de src/app.')->setEffects([CliActions::EFFECT_FILES])->register();
