<?php

//El mapa del código, R2b (ADR 0091): más llamadas exactas (el tipo por @var y @param, la llamada encadenada por el tipo
//de retorno), el valor por defecto de un parámetro secreto y los métodos de los enums. Escribe solo en su temporal.
//@areas nucleo

use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-precision', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasPrecision] Las llamadas que se resuelven por docblock y por encadenado, los secretos y los enums\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 700);

    //Cada llamada que se comprueba lleva al final de su línea un «L-nombre» para localizarla.
    $corpus = <<<'CORPUS'
<?php
namespace Zz\P;

enum Color: string {
    case Red = 'r';
    public static function pick(): self { return self::from('r'); } //L-self-from
    public static function all(): array { return static::cases(); } //L-static-cases
}

enum Plain {
    case One;
}

class Item {
    public function save(): bool { return true; }
}

class Repo {
    public function find(): Item { return new Item(); }
    /** @return Item */
    public function findDoc() { return new Item(); }
    public static function make(): static { return new static(); }
    public function same(): self { return $this; }
}

class Service {
    /** @var Repo */
    private $repo;

    /**
     * @param Repo $loose
     * @var Item $local
     */
    public function run($loose, string $apiToken = 'zz-secreto', string $label = 'zz-visible'): void {
        $loose->find(); //L-param
        /** @var Item $item */
        $item = $this->pick();
        $item->save(); //L-var-named
        /** @var Item */
        $other = $this->pick();
        $other->save(); //L-var-alone
        $local->save(); //L-var-function
        $this->repo->find(); //L-var-property
        $loose->find()->save(); //L-chain-native
        $loose->findDoc()->save(); //L-chain-doc
        Repo::make()->same()->find()->save(); //L-chain-static
        (new Repo())->find(); //L-new-parens
        $mystery->save(); //L-unknown
        Color::from('r'); //L-from
        Color::tryFrom('x'); //L-tryfrom
        Plain::cases(); //L-cases
    }

    private function pick(): mixed { return null; }
}

class Base {
    public function set(): static { return $this; }
    public function m(): int { return 1; }
}

class Derived extends Base {
    public function m(): int { return 2; }
    public function go(): void {
        $this->set()->m(); //L-late
    }
}

class Wrap {
    public function __construct(Repo $r) {}
    public function m(): int { return 3; }
}

class Extra {
    /** @var Repo $a */
    public $a, $b;

    /** @return Repo */
    public function scalar(): array { return []; }

    /**
     * @param Repo $s
     */
    public function run(string $s, callable $cb, object $obj, string $method): void {
        $s->find(); //L-param-scalar
        $this->scalar()->find(); //L-return-scalar
        $mystery->find()->save(); //L-after-byname
        new Wrap(new Repo())->m(); //L-new-args
        $cb(new Repo())->find(); //L-cb-args
        $obj->$method(new Repo())->find(); //L-dyn-args
        /** @var Repo $y */
        $y = $this->pick();
        $y->find(); //L-var-kept
        $y = $this->pick();
        $y->find(); //L-reassign
    }

    private function pick(): mixed { return null; }
}
CORPUS;
    $lines = explode("\n", $corpus);
    $lineOf = function (string $needle) use ($lines): int {
        foreach ($lines as $number => $text) {
            if (str_contains($text, $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-precision-' . bin2hex(random_bytes(4));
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
        if (!mkdir($root . '/app', 0777, true) || file_put_contents($root . '/app/p.php', $corpus) === false) {
            throw new \RuntimeException("no se pudo escribir el corpus en {$root}");
        }
        $store = new AtlasStore($root . '/app', $root, $root . '/atlas');
        $graph = $store->graph();
        //Las aristas de una línea, como «escrito -> destino [precisión]».
        $at = function (string $label) use ($graph, $lineOf): array {
            $edges = array_values(array_filter($graph->edges(), fn(array $edge): bool => $edge['at'] === 'app/p.php:' . $lineOf("//{$label}")));
            return array_map(fn(array $edge): string => "{$edge['written']} -> " . ($edge['to'] ?? '-') . " [{$edge['precision']}]", $edges);
        };

        //─── a · El tipo de una variable por su docblock ────────────────────────────────────────────────
        echoTerminal('[a] El tipo de una variable por @param y @var');
        $check($at('L-param') === ['$loose->find -> Zz\\P\\Repo::find [exacta]'], 'a1 un parámetro sin tipo nativo, por su @param', $show($at('L-param')));
        $check($at('L-var-named') === ['$item->save -> Zz\\P\\Item::save [exacta]'], 'a2 un /** @var Clase $v */ suelto en la función', $show($at('L-var-named')));
        $check($at('L-var-alone') === ['$other->save -> Zz\\P\\Item::save [exacta]'], 'a3 un /** @var Clase */ sin variable, sobre la asignación', $show($at('L-var-alone')));
        $check($at('L-var-function') === ['$local->save -> Zz\\P\\Item::save [exacta]'], 'a4 un @var con variable en el docblock de la función', $show($at('L-var-function')));
        $check($at('L-var-property') === ['$this->repo->find -> Zz\\P\\Repo::find [exacta]'], 'a5 una propiedad sin tipo nativo, por su @var', $show($at('L-var-property')));
        $unknown = array_values(array_filter($graph->edges(), fn(array $edge): bool => $edge['written'] === '$mystery->save'));
        $check(($unknown[0]['precision'] ?? null) === CallGraph::BY_NAME && ($unknown[0]['candidates'] ?? null) === ['Zz\\P\\Item::save'], 'a6 DISCRIMINANTE: una variable sin tipo ni docblock sigue «por nombre»', $show($unknown));
        echoTerminal(' ');

        //─── b · La llamada encadenada ──────────────────────────────────────────────────────────────────
        echoTerminal('[b] La llamada encadenada, por el tipo de retorno de la anterior');
        $check($at('L-chain-native') === ['$loose->find -> Zz\\P\\Repo::find [exacta]', '…->save -> Zz\\P\\Item::save [exacta]'], 'b1 por el tipo de retorno nativo', $show($at('L-chain-native')));
        $check($at('L-chain-doc') === ['$loose->findDoc -> Zz\\P\\Repo::findDoc [exacta]', '…->save -> Zz\\P\\Item::save [exacta]'], 'b2 por el @return del docblock', $show($at('L-chain-doc')));
        $check($at('L-chain-static') === ['Repo::make -> Zz\\P\\Repo::make [exacta]', '…->same -> Zz\\P\\Repo::same [exacta]', '…->find -> Zz\\P\\Repo::find [exacta]', '…->save -> Zz\\P\\Item::save [exacta]'], 'b3 una cadena desde un estático: static, self y una clase', $show($at('L-chain-static')));
        $check($at('L-new-parens') === ['new Repo -> Zz\\P\\Repo [exacta]', '(new …)->find -> Zz\\P\\Repo::find [exacta]'], 'b4 sobre (new Clase())', $show($at('L-new-parens')));
        $make = $graph->symbol('Zz\\P\\Repo::make') ?? [];
        $doc = $graph->symbol('Zz\\P\\Repo::findDoc') ?? [];
        $check(($make['returnClass'] ?? null) === 'Zz\\P\\Repo' && ($doc['returnClass'] ?? null) === 'Zz\\P\\Item' && ($doc['returnClassFrom'] ?? null) === 'docblock', 'b5 el índice guarda la clase de retorno y de dónde sale', $show([$make['returnClass'] ?? null, $doc]));
        echoTerminal(' ');

        //─── e · Lo que no debe resolverse de más ────────────────────────────────────────────────────────
        echoTerminal('[e] Lo que no debe resolverse de más (revisión de JRC)');
        $byName = fn(string $label, string $written): bool => in_array("{$written} -> - [por nombre]", $at($label), true);
        $check($byName('L-param-scalar', '$s->find'), 'e1 DISCRIMINANTE: un @param contra un tipo nativo escalar no cuenta: por nombre', $show($at('L-param-scalar')));
        $check($byName('L-return-scalar', '…->find'), 'e2 DISCRIMINANTE: un @return contra un retorno nativo escalar no cuenta: la encadenada, por nombre', $show($at('L-return-scalar')));
        $scalar = $graph->symbol('Zz\\P\\Extra::scalar') ?? [];
        $check(array_key_exists('returnClass', $scalar) && $scalar['returnClass'] === null, 'e3 y el índice no le da clase de retorno', $show($scalar));
        $check($byName('L-after-byname', '…->save'), 'e4 DISCRIMINANTE: una encadenada tras una por nombre sigue por nombre', $show($at('L-after-byname')));
        $check($at('L-late') === ['$this->set -> Zz\\P\\Base::set [exacta]', '…->m -> Zz\\P\\Derived::m [exacta]'], 'e5 DISCRIMINANTE: un retorno static da la clase del receptor (Derived::m), no la que declara set() (Base::m)', $show($at('L-late')));
        $check(in_array('(new …)->m -> Zz\\P\\Wrap::m [exacta]', $at('L-new-args'), true), 'e6 DISCRIMINANTE: new Wrap(new Repo())->m() es Wrap::m, no Repo::m', $show($at('L-new-args')));
        $check($byName('L-cb-args', '…->find') && $byName('L-dyn-args', '…->find'), 'e7 DISCRIMINANTE: $cb(new Repo())->find() y $obj->$method(new Repo())->find(): por nombre, no Repo::find', $show([$at('L-cb-args'), $at('L-dyn-args')]));
        $check($at('L-var-kept') === ['$y->find -> Zz\\P\\Repo::find [exacta]'] && $byName('L-reassign', '$y->find'), 'e8 DISCRIMINANTE: el @var vale hasta que la variable se reasigna sin @var ni new; después, por nombre', $show([$at('L-var-kept'), $at('L-reassign')]));
        $propertyA = $graph->symbol('Zz\\P\\Extra::$a') ?? [];
        $propertyB = $graph->symbol('Zz\\P\\Extra::$b') ?? [];
        $check(($propertyA['classType'] ?? null) === 'Zz\\P\\Repo' && array_key_exists('classType', $propertyB) && $propertyB['classType'] === null, 'e9 DISCRIMINANTE: en `public $a, $b;` el @var de $a no se aplica a $b', $show([$propertyA, $propertyB]));
        echoTerminal(' ');

        //─── c · Lo que no se enseña ────────────────────────────────────────────────────────────────────
        echoTerminal('[c] El valor por defecto de un parámetro con nombre de secreto');
        $saved = (string) @file_get_contents($root . '/atlas/files/app/p.php.json');
        $run = $graph->symbol('Zz\\P\\Service::run') ?? [];
        $defaults = array_column($run['params'] ?? [], 'default', 'name');
        $check($saved !== '' && !str_contains($saved, 'zz-secreto') && ($defaults['$apiToken'] ?? null) === '…', 'c1 el de $apiToken sale «…» en el índice guardado', $show($defaults));
        $check(str_contains($saved, 'zz-visible') && ($defaults['$label'] ?? null) === "'zz-visible'", 'c2 DISCRIMINANTE: el de un nombre no secreto ($label) sale como texto', $show($defaults));
        echoTerminal(' ');

        //─── d · Los métodos de un enum ─────────────────────────────────────────────────────────────────
        echoTerminal('[d] from, tryFrom y cases de un enum son de PHP');
        $check($at('L-from') === ['Color::from -> BackedEnum::from [nativa]'] && $at('L-tryfrom') === ['Color::tryFrom -> BackedEnum::tryFrom [nativa]'] && $at('L-cases') === ['Plain::cases -> UnitEnum::cases [nativa]'], 'd1 Enum::from, Enum::tryFrom y Enum::cases', $show([$at('L-from'), $at('L-tryfrom'), $at('L-cases')]));
        $check($at('L-self-from') === ['self::from -> BackedEnum::from [nativa]'] && $at('L-static-cases') === ['static::cases -> UnitEnum::cases [nativa]'], 'd2 self::from y static::cases dentro del enum', $show([$at('L-self-from'), $at('L-static-cases')]));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $remove($root);
    }
    $check(!file_exists($root), 'el temporal de la suite queda borrado', $root);

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código, R2b (ADR 0091): el tipo de una variable por @var y @param, la llamada encadenada por el tipo de retorno, el valor por defecto de un parámetro secreto y los métodos de los enums, sobre un corpus propio.')->setEffects([CliActions::EFFECT_FILES])->register();
