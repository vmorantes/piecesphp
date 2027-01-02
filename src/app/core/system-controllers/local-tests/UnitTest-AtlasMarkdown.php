<?php

//El mapa del código, R2b-R4 (ADR 0091): el Markdown de un corpus y el de src/app, con tablas, opciones e interruptores.
//Escribe en su temporal, que borra; AtlasStore::app() pone al día files/atlas/.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasMarkdown;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Core\Atlas\EventIndex;
use PiecesPHP\Core\Atlas\TableIndex;
use PiecesPHP\Core\Atlas\WriteSinks;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/atlas-markdown', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasMarkdown] El mapa del código en Markdown: páginas, enlaces, árbol de una ruta e incremental\e[39m");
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

    //El corpus: herencia, trait, enum, interfaz, closure en un método y de nivel superior, clase anónima, una clase
    //duplicada, llamadas exactas, por nombre y dinámicas. Las líneas importan: el árbol esperado las cita.
    $corpus = [
        'app/classes/Shop/Cart.php' => <<<'CORPUS_CART'
<?php
namespace Zz\Shop;

interface Priced { public function total(): int; }

trait Logs {
    public function log(string $m): void { helper(); }
}

enum Kind: string { case Book = 'b'; }

abstract class Base {
    /** Suma las líneas. */
    public function sum(array $items): int { $n = 0; foreach ($items as $item) { $n += $item->price(); } return $n + helper(); }
}

/** El carrito [con corchetes] y <b>html</b>. */
class Cart extends Base implements Priced {
    use Logs;
    const LIMIT = 3;
    private ?Item $first = null;
    public function total(): int {
        $item = new Item(2);
        $this->log('x');
        $fn = 'strlen';
        $fn('a'); //@pcsphp-llama \Zz\Shop\zz_deep, \Zz\Shop\Item::price
        $each = function () { return Item::make(); };
        return $this->sum([$item]) + $item->price() + $each(); //@pcsphp-llama \Zz\Shop\Nope::run
    }
}

class Item {
    public function __construct(private int $value) {}
    public function price(): int { return $this->value; }
    public static function make(): self { return new self(1); }
}
CORPUS_CART,
        'app/classes/Shop/functions.php' => <<<'CORPUS_FUNCTIONS'
<?php
namespace Zz\Shop;

function helper(array $list = []): int { Item::make(); foreach ($list as $one) { $one->price(); } return 1; }

function zz_deep(): int { return helper(); }
CORPUS_FUNCTIONS,
        'app/core/boot_file.php' => <<<'CORPUS_BOOT'
<?php
\Zz\Shop\helper();
$handler = function () { return \Zz\Shop\zz_deep(); };
$anon = new class { public function run(): int { return \Zz\Shop\helper(); } };
CORPUS_BOOT,
        'app/other/dup.php' => <<<'CORPUS_DUP'
<?php
namespace Zz\Shop;

class Item {
    /** Hace algo ```[aquí](https://evil.example)` fin */
    public function onlyHere(): int { return 1; }
    /** x ```<img src=x onerror=zz()>` y */
    public function other(): int { return 2; }
}
CORPUS_DUP,
        //R3: dos mappers con una clave foránea, un lector, y escrituras exacta, sql (en una closure), a una tabla sin página
        //y sin tabla resuelta.
        'app/classes/Shop/Orders.php' => <<<'CORPUS_ORDERS'
<?php
namespace Zz\Shop;

use PiecesPHP\Core\Database\EntityMapper;

class OrderMapper extends EntityMapper {
    protected $table = 'zz_orders';
    protected $fields = [
        'id' => ['type' => 'int', 'primary_key' => true],
        'cart' => ['type' => 'int', 'reference_table' => 'zz_carts', 'reference_field' => 'id'],
    ];
    public function findOpen(): array { return []; }
}

class CartMapper extends EntityMapper {
    protected $table = 'zz_carts';
    protected $fields = ['id' => ['type' => 'int', 'primary_key' => true]];
}

class Checkout {
    public function place(\PDO $pdo, string $prefix): void {
        $order = new OrderMapper();
        $order->findOpen();
        $order->save();
        $this->archive($pdo);
        $pdo->exec('INSERT INTO zz_ghost (a) VALUES (1)');
        $pdo->exec('DELETE FROM ' . $prefix . 'zz_tmp');
    }
    private function archive(\PDO $pdo): void {
        $later = function (\PDO $db): void { $db->exec('INSERT INTO zz_carts (id) VALUES (1)'); };
    }
}
CORPUS_ORDERS,
    ];
    $schema = <<<'SQL'
CREATE TABLE `zz_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `cart` int(11) NOT NULL,
  `extraCol` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `zz_orders_ibfk_1` FOREIGN KEY (`cart`) REFERENCES `zz_carts` (`id`)
) ENGINE=InnoDB;
CREATE TABLE `zz_carts` (`id` int(11) NOT NULL, PRIMARY KEY (`id`));
CREATE TABLE `zz_only_sql` (`id` int(11) NOT NULL, `code` char(3) NOT NULL, PRIMARY KEY (`id`));
SQL;
    $weird = 'zz_weird/../route';
    $routes = [
        'zz-cart-total' => ['method' => 'GET', 'pattern' => '/zz/total[/]', 'requireLogin' => true, 'controller' => 'Zz\\Shop\\Cart:total', 'access' => ['tipo 0 (Principal): por «declaración»'], 'notSeen' => []],
        $weird => ['method' => 'POST', 'pattern' => '/zz/sum', 'requireLogin' => false, 'controller' => 'Zz\\Shop\\Cart::sum', 'access' => [], 'notSeen' => []],
        'zz-closure' => ['method' => 'GET', 'pattern' => '/zz/closure', 'requireLogin' => false, 'controller' => 'closure@app/core/boot_file.php:3', 'access' => [], 'notSeen' => []],
        'zz-[x](https://evil.example)' => ['method' => 'GET', 'pattern' => '/zz/evil', 'requireLogin' => false, 'controller' => null, 'access' => [], 'notSeen' => []],
        'zz-missing' => ['method' => 'GET', 'pattern' => '/zz/missing', 'requireLogin' => false, 'controller' => 'Zz\\Shop\\Nope:run', 'access' => [], 'notSeen' => ['la declaración: no se localizó (corpus)']],
        'zz-checkout' => ['method' => 'POST', 'pattern' => '/zz/checkout', 'requireLogin' => true, 'controller' => 'Zz\\Shop\\Checkout:place', 'access' => [], 'notSeen' => []],
    ];
    //El árbol de zz-cart-total, revisado a mano contra el corpus.
    $expectedTree = [
        '- [`Zz\\Shop\\Cart::total`](../types/Zz/Shop/Cart.md) · `app/classes/Shop/Cart.php:22`',
        '  - [`Zz\\Shop\\Item::__construct`](../types/Zz/Shop/Item.md) · `app/classes/Shop/Cart.php:23`',
        '  - [`Zz\\Shop\\Logs::log`](../types/Zz/Shop/Logs.md) · `app/classes/Shop/Cart.php:24`',
        '    - [`\\Zz\\Shop\\helper`](../files/app/classes/Shop/functions.php.md) · `app/classes/Shop/Cart.php:7`',
        '      - [`Zz\\Shop\\Item::make`](../types/Zz/Shop/Item.md) · `app/classes/Shop/functions.php:4` (sigue: 1 destino(s) más)',
        '  - [`\\Zz\\Shop\\zz_deep`](../files/app/classes/Shop/functions.php.md) · `app/classes/Shop/Cart.php:26` (anotada)',
        '    - [`\\Zz\\Shop\\helper`](../files/app/classes/Shop/functions.php.md) · `app/classes/Shop/functions.php:6` (desarrollado más arriba)',
        '  - [`Zz\\Shop\\Item::price`](../types/Zz/Shop/Item.md) · `app/classes/Shop/Cart.php:26,28` (exacta y anotada)',
        '  - [`Zz\\Shop\\Base::sum`](../types/Zz/Shop/Base.md) · `app/classes/Shop/Cart.php:28`',
        '    - [`\\Zz\\Shop\\helper`](../files/app/classes/Shop/functions.php.md) · `app/classes/Shop/Cart.php:14` (desarrollado más arriba)',
        '  - [`Zz\\Shop\\Item::make`](../types/Zz/Shop/Item.md) · `app/classes/Shop/Cart.php:27`',
        '    - [`Zz\\Shop\\Item::__construct`](../types/Zz/Shop/Item.md) · `app/classes/Shop/Cart.php:35` (desarrollado más arriba)',
    ];
    $expectedPages = [
        'README.md',
        'rutas.md',
        'types/Zz/Shop/Priced.md',
        'types/Zz/Shop/Logs.md',
        'types/Zz/Shop/Kind.md',
        'types/Zz/Shop/Base.md',
        'types/Zz/Shop/Cart.md',
        'types/Zz/Shop/Item.md',
        'types/Zz/Shop/Item-40app-2fother-2fdup.php-3a4.md',
        'anonymous/app-2fcore-2fboot_file.php-3a4.md',
        'files/app/classes/Shop/functions.php.md',
        'files/app/core/boot_5ffile.php.md',
        'routes/zz-cart-total.md',
        'routes/zz_5fweird_2f._2e_2froute.md',
        'routes/zz-closure.md',
        'routes/zz-missing.md',
        'routes/zz-_5bx_5d_28https_3a_2f_2fevil.example_29.md',
        'routes/zz-checkout.md',
        'types/Zz/Shop/OrderMapper.md',
        'types/Zz/Shop/CartMapper.md',
        'types/Zz/Shop/Checkout.md',
        'tables/zz_carts.md',
        'tables/zz_only_sql.md',
        'tables/zz_orders.md',
    ];

    //Quita los `código` como CommonMark: una racha de N comillas invertidas (no escapada) hasta otra de exactamente N.
    $stripCode = fn(string $content): string => (string) preg_replace('/(?<![`\\\\])(`+)(?!`)(.*?)(?<!`)\\1(?!`)/s', '', $content);
    //Cada enlace `](destino)` de cada página: si resuelve, dentro de la carpeta, a una página que existe.
    $brokenLinks = function (array $pages, callable $exists) use ($stripCode): array {
        $broken = [];
        $links = 0;
        foreach ($pages as $page => $content) {
            //Lo de dentro de un `código` y un `\]` escapado no son un enlace aunque lo parezcan.
            if (preg_match_all('/(?<!\\\\)\]\(([^)]*)\)/', $stripCode((string) $content), $matches) === false) {
                $broken[] = "{$page}: la expresión de los enlaces falló";
                continue;
            }
            foreach ($matches[1] as $target) {
                $links++;
                $parts = explode('/', (string) $page);
                array_pop($parts);
                $ok = $target !== '' && !str_contains($target, ':') && !str_starts_with($target, '/');
                foreach (explode('/', $target) as $part) {
                    if ($part === '..') {
                        $ok = $ok && array_pop($parts) !== null;
                    } elseif ($part !== '.') {
                        $parts[] = $part;
                    }
                }
                if (!$ok || !$exists(implode('/', $parts))) {
                    $broken[] = "{$page} → {$target}";
                }
            }
        }
        return ['links' => $links, 'broken' => $broken];
    };
    $section = function (string $content, string $heading): array {
        $lines = explode("\n", $content);
        $start = array_search($heading, $lines, true);
        if ($start === false) {
            return [];
        }
        $out = [];
        for ($i = $start + 1; $i < count($lines) && !str_starts_with($lines[$i], '## '); $i++) {
            if (str_starts_with(ltrim($lines[$i]), '- ')) {
                $out[] = $lines[$i];
            }
        }
        return $out;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-markdown-' . bin2hex(random_bytes(4));
    $md = $root . '/md';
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

    //Las tablas y los sumideros del corpus, sobre su grafo y su esquema.
    $r3 = function (CallGraph $graph) use ($root): array {
        $tables = new TableIndex(TableIndex::mappersOf($graph), $root, $root . '/schema.sql');
        return [$tables, new WriteSinks($graph, [$tables, 'tableOfMapper'], $root, array_keys($tables->tables()))];
    };

    try {
        foreach ($corpus as $file => $code) {
            $write($file, $code);
        }
        $write('schema.sql', $schema);
        $graph = (new AtlasStore($root . '/app', $root))->graph();
        [$tables, $sinks] = $r3($graph);
        $markdown = new AtlasMarkdown($graph, $routes, ['Cobertura del corpus'], $tables, $sinks);
        $pages = $markdown->pages();

        //─── a · Las páginas ────────────────────────────────────────────────────────────────────────────
        echoTerminal('[a] Las páginas del corpus: las esperadas, con nombres seguros y deterministas');
        $names = array_keys($pages);
        $wanted = $expectedPages;
        sort($wanted);
        $check($names === $wanted, 'a1 ' . count($wanted) . ' páginas: idénticas a lo esperado (tipos, anónima, duplicada, archivos, rutas e índices)', 'faltan ' . $show(array_values(array_diff($wanted, $names))) . '; sobran ' . $show(array_values(array_diff($names, $wanted))));
        $unsafe = array_values(array_filter($names, fn(string $name): bool => !AtlasMarkdown::isSafePage($name) || preg_match('#^[A-Za-z0-9._/-]+$#', $name) !== 1 || str_contains($name, '..')));
        $check($unsafe === [], 'a2 toda página: solo [A-Za-z0-9._-] y «/», sin «..» (también la ruta «' . $weird . '»)', $show($unsafe));
        $check((new AtlasMarkdown($graph, $routes, ['Cobertura del corpus'], $tables, $sinks))->pages() === $pages, 'a3 otra instancia con la misma entrada da las mismas páginas, byte a byte');
        $check(AtlasMarkdown::encodeSegment('a-b') !== AtlasMarkdown::encodeSegment('a_2db') && AtlasMarkdown::encodeSegment('a_b', '-') !== AtlasMarkdown::encodeSegment('a-5fb', '-') && AtlasMarkdown::encodeSegment('..') === '_2e_2e', 'a4 el escape no confunde dos nombres y «..» no sobrevive');
        $cart = $pages['types/Zz/Shop/Cart.md'] ?? '';
        $check(str_contains($cart, '- Hereda de: [`Zz\\Shop\\Base`](Base.md)') && str_contains($cart, '- Implementa: [`Zz\\Shop\\Priced`](Priced.md)') && str_contains($cart, '- Usa los traits: [`Zz\\Shop\\Logs`](Logs.md)') && str_contains($cart, 'El carrito \\[con corchetes\\] y &lt;b&gt;html&lt;/b&gt;.') && str_contains($cart, '- Dónde: `app/classes/Shop/Cart.php`, líneas 18–30'), 'a5 la página de Cart: herencia, interfaz y trait enlazados, el resumen sin enlaces ni HTML colados, la ruta y las líneas', mb_substr($cart, 0, 600));
        $check(str_contains($cart, '| `LIMIT` |') && str_contains($cart, '| `$first` | `?Item` |') && str_contains($cart, '| `total` | `public function total(): int` | 22–29 |'), 'a6 las tablas de constantes, propiedades y métodos con su firma');
        $item = $pages['types/Zz/Shop/Item.md'] ?? '';
        $check(str_contains($item, '- [`Zz\\Shop\\Cart::total`](Cart.md) · `app/classes/Shop/Cart.php:28` · exacta · `$item->price`') && str_contains($item, '- [`Zz\\Shop\\Base::sum`](Base.md) · `app/classes/Shop/Cart.php:14` · por nombre · `$item->price` — uno de 1 candidato(s)'), 'a7 «quién lo llama» de Item::price: el exacto y el por nombre, con su precisión y su enlace', mb_substr($item, 0, 400));
        $check(str_contains($cart, '[`Zz\\Shop\\Item::make`](Item.md) · `app/classes/Shop/Cart.php:27` · exacta · `Item::make` — desde la closure `app/classes/Shop/Cart.php:27`'), 'a8 «a quién llama» de Cart::total incluye lo de su closure, dicho');
        $check(count($section($cart, '## Lo no visto')) === 2 && str_contains($cart, '- Llamada dinámica con marca rota (no existe: `\\Zz\\Shop\\Nope::run`): `$each(…)` · `app/classes/Shop/Cart.php:28` · dinámica'), 'a9 lo no visto de Cart: la dinámica con marca rota, dicha como tal (la anotada ya no es «no vista»)', $show($section($cart, '## Lo no visto')));
        $check(str_contains($cart, '- [`\\Zz\\Shop\\zz_deep`](../../../files/app/classes/Shop/functions.php.md), [`Zz\\Shop\\Item::price`](Item.md) · `app/classes/Shop/Cart.php:26` · anotada') && str_contains($item, '**Quién lo llama** (anotada 1 · exacta 1 · por nombre 2)'), 'a10 DISCRIMINANTE: la anotada enlaza todos sus destinos y no se cuenta como exacta', $show([$section($cart, '## Lo no visto'), mb_substr($item, 0, 300)]));
        $dup = $pages['types/Zz/Shop/Item-40app-2fother-2fdup.php-3a4.md'] ?? '';
        $check(str_contains($dup, '| `onlyHere` |') && !str_contains($item, 'onlyHere') && str_contains($item, '| `price` |'), 'a11 DISCRIMINANTE: los métodos de la clase duplicada van en su página, no en la de la original', mb_substr($dup, 0, 400));
        $unsafe = [];
        foreach ($pages as $name => $content) {
            if (preg_match('/(?<!\\\\)\\]\\(\\s*https?:|<img/i', $stripCode($content)) === 1) {
                $unsafe[] = $name;
            }
        }
        $check($unsafe === [] && str_contains($dup, '\\`\\`\\`\\[aquí\\](https://evil.example)\\` fin'), 'a12 DISCRIMINANTE: ni un resumen con rachas de comillas invertidas sin pareja ni el nombre de una ruta cuelan un enlace o HTML', $show($unsafe));
        echoTerminal(' ');

        //─── t · Las tablas y «Escribe en» (R3) ─────────────────────────────────────────────────────────
        echoTerminal('[t] Las tablas del corpus y «Escribe en» en la ruta y en el método');
        $orders = $pages['tables/zz_orders.md'] ?? '';
        $check(str_contains($orders, '- Mappers: [`Zz\\Shop\\OrderMapper`](../types/Zz/Shop/OrderMapper.md)') && str_contains($orders, '| `cart` | `int` | no | `null` |') && str_contains($orders, '- En el esquema: sí, `schema.sql:1`'), 't1 la página de zz_orders: su mapper enlazado, sus columnas y dónde está en el esquema', mb_substr($orders, 0, 700));
        $check($section($orders, '## Claves foráneas') === ['- `cart` → [`zz_carts`](zz_carts.md).`id` · vista por mapper y sql'] && $section($orders, '## Diferencia con el esquema') === ['- Solo en el esquema: `extraCol`'], 't2 la clave foránea enlaza la página de la otra tabla; la diferencia con el esquema, dicha', $show([$section($orders, '## Claves foráneas'), $section($orders, '## Diferencia con el esquema')]));
        $writers = $section($orders, '## Quién escribe (1)');
        $readers = $section($orders, '## Quién la lee por su mapper (2)');
        $check(count($writers) === 1 && str_starts_with($writers[0], '- [`Zz\\Shop\\Checkout::place`](../types/Zz/Shop/Checkout.md) · `app/classes/Shop/Orders.php:24` · exacta') && count($readers) === 2 && str_starts_with($readers[0], '- [`Zz\\Shop\\Checkout::place`](../types/Zz/Shop/Checkout.md) · `app/classes/Shop/Orders.php:22` · `new` · exacta') && str_starts_with($readers[1], '- [`Zz\\Shop\\Checkout::place`](../types/Zz/Shop/Checkout.md) · `app/classes/Shop/Orders.php:23` · `findOpen` · exacta'), 't3 quién escribe (el save, enlazado a su llamante) y quién la lee (su new y findOpen)', $show([$writers, $readers]));
        $carts = $pages['tables/zz_carts.md'] ?? '';
        $check(str_contains($carts, '- [`app/classes/Shop/Orders.php:30` (en `Zz\\Shop\\Checkout::archive`)](../types/Zz/Shop/Checkout.md) · `app/classes/Shop/Orders.php:30` · sql') && str_contains($pages['tables/zz_only_sql.md'] ?? '', '- Mappers: ninguno (solo está en el esquema)'), 't4 la escritura desde una closure enlaza la página de su método; la tabla solo del esquema, dicha', mb_substr($carts, 0, 900));
        $checkout = $section($pages['routes/zz-checkout.md'] ?? '', '## Escribe en');
        $expectedWrites = [
            '- [`zz_carts`](../tables/zz_carts.md) · insert 1',
            '- `zz_ghost` (sin página: ni un mapper ni el esquema la declaran) · insert 1',
            '- [`zz_orders`](../tables/zz_orders.md) · save 1',
            '- sin tabla resuelta (`*`) · delete 1',
        ];
        $check(array_values(array_filter($checkout, fn(string $line): bool => str_starts_with($line, '- '))) === $expectedWrites && count($checkout) === 8, 't5 DISCRIMINANTE: «Escribe en» de la ruta: cada tabla enlazada a su página, la que no tiene página y lo que no tiene tabla dichos sin enlace, con los sumideros debajo', $show($checkout));
        $placeSection = $pages['types/Zz/Shop/Checkout.md'] ?? '';
        $check(str_contains($placeSection, "**Escribe en** (3 sumidero(s))\n\n- `zz_ghost` (sin página") && str_contains($placeSection, '- [`zz_orders`](../../../tables/zz_orders.md) · save 1') && str_contains($placeSection, "**Escribe en** (1 sumidero(s))\n\n- [`zz_carts`](../../../tables/zz_carts.md) · insert 1\n  - `insert` · `app/classes/Shop/Orders.php:30` · sql · desde [`app/classes/Shop/Orders.php:30` (en `Zz\\Shop\\Checkout::archive`)](Checkout.md)"), 't6 «Escribe en» en cada método que escribe: place con sus tres, archive con la de su closure', mb_substr($placeSection, 0, 300));
        $check(str_contains($pages['types/Zz/Shop/Cart.md'] ?? '', '**Escribe en**') === false && $section($pages['routes/zz-cart-total.md'] ?? '', '## Escribe en') === ['- Ninguna escritura vista.'], 't7 lo que no escribe no lleva la sección en el método, y la ruta lo dice', $show($section($pages['routes/zz-cart-total.md'] ?? '', '## Escribe en')));
        $readme = $pages['README.md'] ?? '';
        $check(count($section($readme, '## Tablas')) === 3 && str_contains($readme, '- [`zz_orders`](tables/zz_orders.md) · 1 mapper(s)') && str_contains($readme, '- [`zz_only_sql`](tables/zz_only_sql.md) · solo en el esquema'), 't8 el índice lista las tres tablas', $show($section($readme, '## Tablas')));
        echoTerminal(' ');

        //─── v · «Dispara» y «Carga» (R6b) ──────────────────────────────────────────────────────────────
        echoTerminal('[v] «Dispara» y «Carga»: el emisor por clase sin par y los activos sin credenciales');
        $cartFile = (string) ($graph->symbol('Zz\\Shop\\Cart::total')['file'] ?? '');
        $events = ['emitters' => [
            ['symbol' => 'Zz\\Shop\\Cart::total', 'file' => $cartFile, 'line' => 60, 'at' => $cartFile . ':60', 'kind' => EventIndex::KIND_DISPATCHER, 'event' => 'zzSaved', 'pairs' => [], 'precision' => EventIndex::BY_CLASS, 'byClass' => 'Zz\\Shop\\Cart', 'reason' => null, 'outside' => false],
            ['symbol' => 'Zz\\Shop\\Cart::total', 'file' => $cartFile, 'line' => 61, 'at' => $cartFile . ':61', 'kind' => EventIndex::KIND_DISPATCHER, 'event' => null, 'pairs' => [], 'precision' => EventIndex::DYNAMIC, 'reason' => "el evento: dispatch(\$x, 'sk_live_51HxQzEVENT9876543210')", 'outside' => false],
        ], 'listeners' => [], 'pairs' => [], 'queues' => [], 'cronjobs' => []];
        $assets = ['sites' => [
            ['symbol' => 'Zz\\Shop\\Cart::total', 'file' => $cartFile, 'line' => 62, 'function' => 'add_global_asset', 'mode' => 'acumula', 'type' => 'js', 'precision' => 'externa', 'written' => "'…'", 'resolved' => 'https://zz-usuario:Sup3rS3cret@cdn.zz.test/k.js?key=AIzaSyAbCdEfGhIjKlMnOpQrStUvWxYz', 'exists' => null],
            ['symbol' => 'Zz\\Shop\\Cart::total', 'file' => $cartFile, 'line' => 63, 'function' => 'add_global_asset', 'mode' => 'acumula', 'type' => 'js', 'precision' => 'dinámica', 'written' => "\$base . '//cdn.zz.test/v.js?token=Zq8LmWnPtRsVbXc'", 'resolved' => null, 'exists' => null, 'reason' => "set_config('zz_option', 'zz-valor-secreto')"],
        ], 'libraries' => [], 'coverage' => []];
        $eventPages = (new AtlasMarkdown($graph, $routes, ['Cobertura del corpus'], $tables, $sinks, null, [], [], null, null, $events, $assets))->pages();
        $eventAll = implode("\n", $eventPages);
        $check(str_contains($eventAll, '`zzSaved` — [por clase: el par depende del receptor](') && !str_contains($eventAll, 'sin par'), 'v1 DISCRIMINANTE: un emisor «por clase» sin par fijo dice que el par depende del receptor y enlaza eventos.md, no «sin par»', $show(array_values(array_filter(explode("\n", $eventAll), fn(string $line): bool => str_contains($line, 'zzSaved')))));
        $leaked = array_filter(['Sup3rS3cret', 'zz-usuario', 'AIzaSyAbCdEfGhIjKlMnOpQrStUvWxYz', 'Zq8LmWnPtRsVbXc', 'zz-valor-secreto', 'sk_live_51HxQzEVENT9876543210'], fn(string $secret): bool => str_contains($eventAll, $secret));
        $check($leaked === [] && str_contains($eventAll, '`https://cdn.zz.test/k.js?key=…`'), 'v2 DISCRIMINANTE: «Carga» y activos.md sin usuario:clave@ ni valores de la consulta; los motivos de activos y eventos, sin valores (hideValues)', $show(array_values($leaked)));
        echoTerminal(' ');

        //─── b · Los enlaces ────────────────────────────────────────────────────────────────────────────
        echoTerminal('[b] Todo enlace de todas las páginas resuelve');
        $first = $markdown->write($md);
        $onDisk = [];
        foreach ($names as $name) {
            $onDisk[$name] = (string) @file_get_contents($md . '/' . $name);
        }
        $result = $brokenLinks($onDisk, fn(string $path): bool => is_file($md . '/' . $path));
        $check($result['links'] >= 60 && $result['broken'] === [], "b1 DISCRIMINANTE: los {$result['links']} enlaces de las páginas escritas resuelven a un archivo que existe", $show($result['broken']));
        $check($onDisk === $pages && $first['written'] === count($pages) && $first['removed'] === 0, 'b2 lo escrito es lo generado', $show($first));
        echoTerminal(' ');

        //─── c · El árbol de una ruta ───────────────────────────────────────────────────────────────────
        echoTerminal('[c] El árbol de llamadas de una ruta, escrito a mano');
        $route = $pages['routes/zz-cart-total.md'] ?? '';
        $tree = $section($route, '## Árbol de llamadas');
        $check($tree === $expectedTree, 'c1 zz-cart-total: el árbol exacto hasta profundidad 3, con lo desarrollado una vez y lo que sigue', 'esperado ' . $show($expectedTree) . ' · obtenido ' . $show($tree));
        $byName = $section($route, '## Llamadas por nombre (no seguidas)');
        $check(count($byName) === 2 && count(array_filter($byName, fn(string $line): bool => str_contains($line, '[`Zz\\Shop\\Item::price`](../types/Zz/Shop/Item.md)'))) === 2, 'c2 las llamadas por nombre, aparte y con su candidato enlazado', $show($byName));
        $notSeen = $section($route, '## Lo no visto');
        $check(count(array_filter($notSeen, fn(string $line): bool => str_contains($line, 'Llamada dinámica'))) === 1 && count(array_filter($notSeen, fn(string $line): bool => str_contains($line, 'marca rota'))) === 1 && str_contains($route, '- La atiende: [`Zz\\Shop\\Cart::total`](../types/Zz/Shop/Cart.md) (`Zz\\Shop\\Cart:total`)') && str_contains($route, '- tipo 0 (Principal): por «declaración»'), 'c3 lo no visto (la dinámica con marca rota), quién la atiende y quién entra', $show($notSeen));
        $closure = $pages['routes/zz-closure.md'] ?? '';
        $check(str_contains($closure, '- [`app/core/boot_file.php:3`](../files/app/core/boot_5ffile.php.md) · `app/core/boot_file.php:3`') && str_contains($closure, '  - [`\\Zz\\Shop\\zz_deep`](../files/app/classes/Shop/functions.php.md)'), 'c4 una ruta atendida por una closure: su árbol sale de la closure', $show($section($closure, '## Árbol de llamadas')));
        $missing = $pages['routes/zz-missing.md'] ?? '';
        $check(str_contains($missing, '— no localizado') && str_contains($missing, '- el método que la atiende: Zz\\\\Shop\\\\Nope:run: la clase Zz\\\\Shop\\\\Nope no se declara en src/app') && str_contains($missing, '- la declaración: no se localizó (corpus)'), 'c5 una ruta sin método localizado: lo dice, con el motivo, y lo no visto de la declaración', $show($section($missing, '## Lo no visto')));
        echoTerminal(' ');

        //─── d · Incremental ────────────────────────────────────────────────────────────────────────────
        echoTerminal('[d] La escritura solo toca lo que cambió y retira lo que sobra, sin salir de su carpeta');
        $again = $markdown->write($md);
        $check($again['written'] === 0 && $again['unchanged'] === count($pages) && $again['removed'] === 0, 'd1 sin cambios: no escribe nada', $show($again));
        $write('md/types/Zz/Old.md', "# vieja\n");
        $write('md/keep.txt', "no es una página\n");
        $write('outside.md', "fuera de la carpeta\n");
        $linked = symlink($root . '/outside.md', $md . '/routes/zz-link.md');
        $stale = $markdown->write($md);
        $check($linked && $stale['removed'] === 2 && !file_exists($md . '/types/Zz/Old.md') && !is_link($md . '/routes/zz-link.md') && is_file($md . '/keep.txt') && is_file($root . '/outside.md'), 'd2 retira la página vieja y el enlace (sin tocar su destino de fuera) y deja lo que no es .md', $show($stale));
        $write('app/classes/Shop/Cart.php', str_replace("enum Kind: string { case Book = 'b'; }", '', $corpus['app/classes/Shop/Cart.php']));
        $write('app/classes/Shop/more.php', "<?php\nnamespace Zz\\Shop;\n\nclass More { public function go(): int { return helper(); } }\n");
        $changedGraph = (new AtlasStore($root . '/app', $root))->graph();
        [$changedTables, $changedSinks] = $r3($changedGraph);
        $changed = new AtlasMarkdown($changedGraph, $routes, ['Cobertura del corpus'], $changedTables, $changedSinks);
        $changedPages = $changed->pages();
        $incremental = $changed->write($md);
        $expectedWritten = count(array_filter($changedPages, fn(string $content, string $name): bool => ($pages[$name] ?? null) !== $content, \ARRAY_FILTER_USE_BOTH));
        $check($incremental['removed'] === 1 && !file_exists($md . '/types/Zz/Shop/Kind.md') && is_file($md . '/types/Zz/Shop/More.md') && $incremental['written'] === $expectedWritten && $incremental['written'] < count($changedPages), "d3 borrar un enum y añadir una clase: retira 1, escribe {$expectedWritten} de " . count($changedPages) . ' (las que cambiaron)', $show($incremental));
        $after = [];
        foreach (array_keys($changedPages) as $name) {
            $after[$name] = (string) @file_get_contents($md . '/' . $name);
        }
        $result = $brokenLinks($after, fn(string $path): bool => is_file($md . '/' . $path));
        $check($after === $changedPages && $result['broken'] === [], "d4 tras la incremental, el disco es lo generado y los {$result['links']} enlaces resuelven", $show($result['broken']));
        $refused = false;
        try {
            $changed->write($root . '/md/../escape');
        } catch (\InvalidArgumentException $e) {
            $refused = true;
        }
        $check($refused && !file_exists($root . '/escape'), 'd5 una carpeta de salida con «..» se rechaza sin escribir');
        $write('victim.md', "víctima\n");
        $hardlinked = unlink($md . '/types/Zz/Shop/Base.md') && link($root . '/victim.md', $md . '/types/Zz/Shop/Base.md');
        $changed->write($md);
        $check($hardlinked && (string) file_get_contents($root . '/victim.md') === "víctima\n" && (string) file_get_contents($md . '/types/Zz/Shop/Base.md') === $changedPages['types/Zz/Shop/Base.md'], 'd6 DISCRIMINANTE: un enlace duro en el sitio de una página se sustituye; su otro nombre, fuera, queda intacto');
        $write('elsewhere/foreign.md', "ajena\n");
        $remove($md . '/routes');
        $folderLinked = symlink($root . '/elsewhere', $md . '/routes');
        $refusedFolder = false;
        try {
            $changed->write($md);
        } catch (\RuntimeException $e) {
            $refusedFolder = true;
        }
        $check($folderLinked && $refusedFolder && scandir($root . '/elsewhere') === ['.', '..', 'foreign.md'], 'd7 DISCRIMINANTE: una carpeta de dentro que es un enlace: se rechaza sin escribir ni borrar en su destino', $show(scandir($root . '/elsewhere')));
        //RETORNO-IGNORADO: quita el enlace de d7; d8 escribe en otra carpeta y el temporal se borra entero al acabar.
        @unlink($md . '/routes');
        $write('real/md/foreign.md', "ajena\n");
        $baseLinked = symlink($root . '/real', $root . '/via');
        $refusedBase = false;
        try {
            $changed->write($root . '/via/md', $root);
        } catch (\RuntimeException $e) {
            $refusedBase = true;
        }
        $check($baseLinked && $refusedBase && scandir($root . '/real/md') === ['.', '..', 'foreign.md'], 'd8 DISCRIMINANTE: una carpeta que la contiene (hasta la base) es un enlace: se rechaza sin escribir ni borrar en su destino', $show(scandir($root . '/real/md')));
        echoTerminal(' ');

        //─── e · src/app ────────────────────────────────────────────────────────────────────────────────
        echoTerminal('[e] src/app: las rutas registradas y los enlaces de todas sus páginas (en memoria)');
        $started = hrtime(true);
        $app = AtlasMarkdown::app();
        $appPages = $app->pages();
        $elapsed = round((hrtime(true) - $started) / 1e6);
        $appRoutes = AtlasMarkdown::appRoutes();
        $registry = get_routes();
        $check(is_array($registry) && count($appRoutes) === count($registry) && count(array_filter(array_keys($appPages), fn(string $name): bool => str_starts_with($name, 'routes/'))) === count($registry), 'e1 una página por ruta registrada (' . count($appRoutes) . ')');
        $reason = null;
        $check($app->handlerOf($appRoutes['users-login-request']['controller'] ?? null, $reason) === 'PiecesPHP\\UserSystem\\Controllers\\UsersController::login', 'e2 users-login-request la atiende UsersController::login', (string) $reason);
        $result = $brokenLinks($appPages, fn(string $path): bool => isset($appPages[$path]));
        $check($result['links'] > 10000 && $result['broken'] === [], "e3 DISCRIMINANTE: los {$result['links']} enlaces de las " . count($appPages) . " páginas de src/app resuelven ({$elapsed} ms en generarlas)", $show(array_slice($result['broken'], 0, 10)));
        $unsafe = array_values(array_filter(array_keys($appPages), fn(string $name): bool => !AtlasMarkdown::isSafePage($name)));
        $check($unsafe === [], 'e4 toda página de src/app tiene un nombre seguro', $show($unsafe));
        $appTables = Atlas::tableIndex()->tables();
        $check(count(array_filter(array_keys($appPages), fn(string $name): bool => str_starts_with($name, 'tables/'))) === count($appTables) && isset($appPages[AtlasMarkdown::tablePage('pcsphp_users')]), 'e5 una página por tabla (' . count($appTables) . '), también pcsphp_users');
        //Las dos vistas de lo mismo (la página y el MCP) no pueden divergir: se cotejan SITIO A SITIO, no por cabeceras ni
        //por conjuntos de tablas (con solo eso, una página que perdía sumideros o los citaba en otra línea pasaba).
        $tableOf = function (string $line): ?string {
            if (preg_match('/^- (?:\[`([^`]+)`\]|`([^`]+)`|sin tabla resuelta \(`(\*)`\))/u', $line, $match) !== 1) {
                return null;
            }
            return $match[1] !== '' ? $match[1] : (($match[2] ?? '') !== '' ? $match[2] : '*');
        };
        $loginSinks = [];
        $currentTable = null;
        foreach ($section($appPages[AtlasMarkdown::routePage('users-login-request')] ?? '', '## Escribe en') as $line) {
            if (str_starts_with($line, '- ')) {
                $currentTable = $tableOf($line);
            } elseif ($currentTable !== null && preg_match('/^  - `([^`]+)` · `([^`]+)` · (.+?)(?: · desde | · a \d| — |$)/u', $line, $match) === 1) {
                $loginSinks[] = "{$currentTable}|{$match[1]}|{$match[2]}|{$match[3]}";
            }
        }
        $byWrites = [];
        foreach (Atlas::writes('users-login-request')['tables'] ?? [] as $table => $tableSinks) {
            foreach ($tableSinks as $sink) {
                $byWrites[] = "{$table}|{$sink['operation']}|{$sink['at']}|{$sink['precision']}";
            }
        }
        sort($loginSinks);
        sort($byWrites);
        $check($loginSinks !== [] && $loginSinks === $byWrites && count(array_filter($loginSinks, fn(string $one): bool => str_starts_with($one, 'login_attempts|'))) > 0, 'e6 DISCRIMINANTE: «Escribe en» de users-login-request lista los mismos ' . count($byWrites) . ' sumideros que Atlas::writes(), uno a uno (tabla, operación, archivo:línea y precisión)', $show([array_values(array_diff($loginSinks, $byWrites)), array_values(array_diff($byWrites, $loginSinks))]));
        $users = $appPages[AtlasMarkdown::tablePage('pcsphp_users')] ?? '';
        $uses = Atlas::tableUses('pcsphp_users') ?? [];
        $pageWriters = [];
        $pageReaders = [];
        $operation = null;
        $part = null;
        foreach (explode("\n", $users) as $line) {
            if (str_starts_with($line, '## ')) {
                $part = str_starts_with($line, '## Quién escribe (') ? 'writes' : (str_starts_with($line, '## Quién la lee por su mapper (') ? 'reads' : null);
            } elseif ($part === 'writes' && preg_match('/^### `([^`]+)` \(/u', $line, $match) === 1) {
                $operation = $match[1];
            } elseif ($part === 'writes' && preg_match('/^- \[`([^`]+)`.*?\]\([^)]*\) · `([^`]+)` · (.+?)(?: — .*)?$/u', $line, $match) === 1) {
                $pageWriters[] = "{$operation}|{$match[2]}|{$match[3]}|{$match[1]}";
            } elseif ($part === 'reads' && preg_match('/^- \[`([^`]+)`.*?\]\([^)]*\) · `([^`]+)` · `([^`]*)` · (.+)$/u', $line, $match) === 1) {
                $pageReaders[] = "{$match[2]}|{$match[3]}|{$match[4]}|{$match[1]}";
            }
        }
        $apiWriters = [];
        foreach ((array) ($uses['writes'] ?? []) as $op => $sinks) {
            foreach ($sinks as $sink) {
                $apiWriters[] = "{$op}|{$sink['at']}|{$sink['precision']}|" . (AtlasStore::app()->graph()->canonicalId((string) $sink['caller']) ?? $sink['caller']);
            }
        }
        $apiReaders = array_map(fn(array $read): string => "{$read['at']}|{$read['method']}|{$read['precision']}|" . (AtlasStore::app()->graph()->canonicalId((string) $read['caller']) ?? $read['caller']), (array) ($uses['reads']['items'] ?? []));
        sort($pageWriters);
        sort($apiWriters);
        sort($pageReaders);
        sort($apiReaders);
        $check($apiWriters !== [] && $pageWriters === $apiWriters && $apiReaders !== [] && $pageReaders === $apiReaders && str_contains($users, '- Mappers: [`PiecesPHP\\UserSystem\\ORM\\UsersModel`]('), 'e7 DISCRIMINANTE: la página de pcsphp_users lista las mismas ' . count($apiWriters) . ' escrituras y ' . count($apiReaders) . ' lecturas que Atlas::tableUses(), una a una (operación o método, archivo:línea, precisión y quién)', $show([array_values(array_diff($pageWriters, $apiWriters)), array_values(array_diff($apiWriters, $pageWriters)), array_values(array_diff($pageReaders, $apiReaders)), array_values(array_diff($apiReaders, $pageReaders))]));
        $started = hrtime(true);
        $withoutR3 = new AtlasMarkdown(AtlasStore::app()->graph(), $appRoutes, AtlasMarkdown::appStatusLines());
        $plainPages = $withoutR3->pages();
        $plainElapsed = round((hrtime(true) - $started) / 1e6);
        $extraPages = array_keys(array_diff_key($appPages, $plainPages));
        $check($extraPages !== [] && $extraPages === array_values(array_filter(array_keys($appPages), fn(string $name): bool => str_starts_with($name, 'tables/') || str_starts_with($name, 'options/') || str_starts_with($name, 'modules/') || str_starts_with($name, 'texts/') || $name === AtlasMarkdown::TEXTS_INDEX || str_starts_with($name, 'views/') || $name === AtlasMarkdown::VIEWS_INDEX || str_starts_with($name, 'events/') || $name === AtlasMarkdown::EVENTS_INDEX || $name === AtlasMarkdown::ASSETS_INDEX || str_starts_with($name, AtlasMarkdown::MANUAL_DIR . '/'))), "e8 sin tablas, sumideros, opciones, interruptores, textos, vistas, eventos, activos ni manual: las mismas páginas menos las de tablas, opciones, módulos, textos, vistas, eventos, activos y manual ({$plainElapsed} ms en generarlas, frente a {$elapsed} ms con R3 y R4)");
        echoTerminal(' ');

        //─── o · Opciones e interruptores (R4) ──────────────────────────────────────────────────────────
        echoTerminal('[o] src/app: una página por opción y por interruptor, «Lee las opciones» y ningún valor');
        $config = Atlas::configIndex();
        //Las del índice y las del catálogo vivo con nombre calculado: config_option contesta las dos.
        $optionNames = array_values(array_unique(array_map('strval', [...array_keys($config->options()), ...array_keys(\PiecesPHP\Core\ConfigHelpers\ConfigOptions::all())])));
        $moduleKeys = array_map('strval', array_keys(Atlas::moduleSwitches()->modules()));
        $optionPages = array_values(array_filter(array_keys($appPages), fn(string $name): bool => str_starts_with($name, 'options/')));
        $modulePages = array_values(array_filter(array_keys($appPages), fn(string $name): bool => str_starts_with($name, 'modules/')));
        $wantedOptions = array_map([AtlasMarkdown::class, 'optionPage'], $optionNames);
        $wantedModules = array_map([AtlasMarkdown::class, 'modulePage'], $moduleKeys);
        sort($wantedOptions);
        sort($wantedModules);
        $check($optionNames !== [] && $optionPages === $wantedOptions && $moduleKeys !== [] && $modulePages === $wantedModules && count(array_unique($wantedOptions)) === count($optionNames), 'o1 una página por opción (' . count($optionNames) . ') y por interruptor (' . count($moduleKeys) . '), sin dos nombres en el mismo archivo', $show([array_diff($wantedOptions, $optionPages), array_diff($optionPages, $wantedOptions), array_diff($wantedModules, $modulePages)]));
        //Las páginas nuevas y las secciones «Lee las opciones», escritas a disco: cada enlace a un archivo que existe.
        $written = $app->write($root . '/app-md');
        $newPages = [];
        $readLinks = 0;
        foreach ($appPages as $name => $content) {
            if (str_starts_with($name, 'options/') || str_starts_with($name, 'modules/') || $name === AtlasMarkdown::README) {
                $newPages[$name] = (string) @file_get_contents($root . '/app-md/' . $name);
                continue;
            }
            //De las demás, solo las líneas de sus secciones «Lee las opciones».
            $lines = [];
            $inside = false;
            foreach (explode("\n", (string) @file_get_contents($root . '/app-md/' . $name)) as $line) {
                if (preg_match('/^(\*\*Lee las opciones\*\*|## Lee las opciones) \(/u', $line) === 1) {
                    $inside = true;
                } elseif ($inside && str_starts_with($line, '- ')) {
                    $lines[] = $line;
                    $readLinks++;
                } elseif ($line !== '' && !str_starts_with($line, 'Desde el código de nivel superior')) {
                    $inside = false;
                }
            }
            if ($lines !== []) {
                $newPages[$name] = implode("\n", $lines);
            }
        }
        $result = $brokenLinks($newPages, fn(string $path): bool => is_file($root . '/app-md/' . $path));
        $check($written['pages'] === count($appPages) && $readLinks > 100 && $result['links'] > 2000 && $result['broken'] === [], "o2 DISCRIMINANTE: escritas a disco, los {$result['links']} enlaces de las páginas de opciones y módulos, del índice y de las {$readLinks} líneas de «Lee las opciones» resuelven a un archivo que existe", $show(array_slice($result['broken'], 0, 10)));
        //«Lee las opciones»: una línea por cada par (símbolo o archivo con página, opción) que el índice ve, y en su página.
        $expectedPairs = [];
        $graph = AtlasStore::app()->graph();
        foreach ($config->options() as $name => $option) {
            foreach ((array) ($option['reads'] ?? []) as $read) {
                $symbol = is_string($read['symbol'] ?? null) ? ($graph->canonicalId($read['symbol']) ?? $read['symbol']) : null;
                $host = $symbol !== null ? $app->pageOf($symbol) : (isset($appPages[AtlasMarkdown::filePage((string) $read['file'])]) ? AtlasMarkdown::filePage((string) $read['file']) : null);
                if ($host !== null) {
                    $expectedPairs[($symbol ?? 'archivo ' . $read['file']) . ' → ' . $name] = $host;
                }
            }
        }
        $missingPairs = [];
        foreach ($expectedPairs as $pair => $host) {
            $name = substr($pair, (int) strrpos($pair, ' → ') + strlen(' → '));
            if (!str_contains($newPages[$host] ?? '', '[`' . $name . '`](' . AtlasMarkdown::relative($host, AtlasMarkdown::optionPage($name)) . ')')) {
                $missingPairs[] = $pair;
            }
        }
        $check(count($expectedPairs) > 100 && $missingPairs === [] && $readLinks === count($expectedPairs), 'o3 DISCRIMINANTE: cada lectura con símbolo (o de un archivo con página) sale en «Lee las opciones» de su página, enlazada a la opción: ' . count($expectedPairs) . ' pares, ' . $readLinks . ' líneas', $show([array_slice($missingPairs, 0, 5), $readLinks]));
        $configPage = $appPages[(string) $app->pageOf('PiecesPHP\\Core\\Config')] ?? '';
        $check(str_contains($configPage, "**Lee las opciones** (1)\n\n- [`app_key`](../../../options/app_key.md) · línea(s) "), 'o4 Config::initAppKeyConfig lee app_key, enlazada desde la página de Config', mb_substr($configPage, 0, 200));
        //Ningún valor: los literales de las líneas de fábrica de cada opción secreta no salen en su página, y la de al lado
        //(title_app) sí lleva lo suyo, sitio a sitio.
        $literals = 0;
        $leaks = [];
        foreach ($config->options() as $name => $option) {
            if (empty($option['secret'])) {
                continue;
            }
            $pageText = $appPages[AtlasMarkdown::optionPage((string) $name)] ?? '';
            foreach ((array) ($option['defaults'] ?? []) as $default) {
                $source = @file(basepath((string) $default['file']), \FILE_IGNORE_NEW_LINES);
                $sourceLine = is_array($source) ? (string) ($source[(int) $default['line'] - 1] ?? '') : '';
                foreach (\PhpToken::tokenize('<?php ' . $sourceLine) as $token) {
                    if ($token->id !== \T_CONSTANT_ENCAPSED_STRING || mb_strlen($token->text) < 5) {
                        continue;
                    }
                    $literal = substr($token->text, 1, -1);
                    if ($literal === (string) $name) {
                        continue;
                    }
                    $literals++;
                    if (str_contains($pageText, $literal)) {
                        $leaks[] = (string) $name;
                    }
                }
            }
        }
        $keyPage = $appPages[AtlasMarkdown::optionPage('app_key')] ?? '';
        $titlePage = $appPages[AtlasMarkdown::optionPage('title_app')] ?? '';
        $titleView = Atlas::configOption('title_app') ?? [];
        $titleSites = array_map(fn(array $read): string => '`' . $read['file'] . ':' . $read['line'] . '` · ' . $read['precision'] . ' · `' . $read['form'] . '`', (array) ($titleView['reads']['items'] ?? []));
        $titleMissing = array_values(array_filter($titleSites, fn(string $site): bool => !str_contains($titlePage, $site)));
        $check($literals > 0 && $leaks === [] && str_contains($keyPage, '- Secreta: sí') && str_contains($keyPage, '- `app/config/config.php:') && $titleSites !== [] && $titleMissing === [] && str_contains($titlePage, '- Secreta: no') && str_contains($titlePage, '2. **panel**: aplica'), "o5 DISCRIMINANTE: ninguno de los {$literals} literales de las líneas de fábrica de las opciones secretas sale en su página (app_key, secreta, sí da sus sitios); title_app lleva sus " . count($titleSites) . ' lecturas, sitio a sitio, y la capa del panel aplicada', $show(['fugas en' => $leaks, 'faltan' => $titleMissing]));
        $publications = $appPages[AtlasMarkdown::modulePage('PUBLICATIONS_MODULE')] ?? '';
        $off = Atlas::moduleOff('PUBLICATIONS_MODULE') ?? [];
        $viewSites = array_map(fn(array $site): string => '`' . $site['file'] . ':' . implode('-', array_unique(array_map('strval', $site['lines']))) . '` · ' . $site['kind'] . ' · si está **' . $site['polarity'] . '**', (array) ($off['sites']['items'] ?? []));
        $pageSites = array_values(array_filter(explode("\n", $publications), fn(string $line): bool => str_starts_with($line, '- `') && str_contains($line, ' · si está **')));
        $sitesMissing = array_values(array_filter($viewSites, fn(string $site): bool => !str_contains($publications, '- ' . $site . ' · lee ')));
        $check($viewSites !== [] && $sitesMissing === [] && count($pageSites) === count($viewSites) && str_contains($publications, "- `app/core/extensions/cronjobs.php:") && preg_match('/\n  - tarea programada · línea \d+ · /u', $publications) === 1 && str_contains($publications, '## Rutas que declara (' . (int) ($off['routes']['total'] ?? -1) . ')'), 'o6 DISCRIMINANTE: la página de PUBLICATIONS_MODULE lista los mismos ' . count($viewSites) . ' sitios que Atlas::moduleOff(), uno a uno, con el de cronjobs.php y su tarea programada', $show([$sitesMissing, count($pageSites)]));
        $readme = $appPages[AtlasMarkdown::README] ?? '';
        $check(count($section($readme, '## Opciones de configuración')) === count($optionNames) && count($section($readme, '## Interruptores de módulo')) === count($moduleKeys) && str_contains($readme, '- [`app_key`](options/app_key.md) · 1 lectura(s) · secreta'), 'o7 el índice lista las ' . count($optionNames) . ' opciones (las secretas, dichas) y los ' . count($moduleKeys) . ' interruptores', $show([count($section($readme, '## Opciones de configuración')), count($section($readme, '## Interruptores de módulo'))]));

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

})->setDescription('El mapa del código, R2b y R3 (ADR 0091): el Markdown de un corpus (páginas esperadas, todo enlace resuelve, el árbol de una ruta escrito a mano, las tablas y «Escribe en», la escritura incremental) y los enlaces de todas las páginas de src/app, con «Escribe en» y las tablas cotejados sitio a sitio con Atlas::writes() y Atlas::tableUses(); las páginas de opciones e interruptores (R4) escritas a disco con sus enlaces, «Lee las opciones», ningún valor de una opción secreta y los sitios de module_off.')->setEffects([CliActions::EFFECT_FILES])->register();
