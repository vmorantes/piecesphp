<?php

//El mapa del código, R3 (ADR 0091): los sumideros de escritura con sus cuatro precisiones sobre un corpus propio, y lo que
//escriben de verdad el inicio de sesión y el registro de intentos. Escribe solo en su temporal, que borra. Lee el índice.
//@areas nucleo
//@shares atlas

use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Core\Atlas\SymbolIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Core\Atlas\WriteSinks;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;

CliActions::make('unit-tests:core/atlas-writes', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasWrites] Los sumideros de escritura: exacta, sql, dinámica y anotada\e[39m");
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
    $prefix = SymbolIndex::MARK_PREFIX;

    //Cada sitio lleva al final de su línea una etiqueta para localizarlo: E exacta, S sql, D dinámica, A anotada,
    //U sin ver y NO lo que no es sumidero.
    $corpus = <<<'CORPUS'
<?php
namespace Zz\W;

use PiecesPHP\Core\BaseEntityMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\UserSystem\ORM\UsersModel;

class ZzMapper extends BaseEntityMapper {
    const TABLE = 'zz_items';
    protected $table = self::TABLE;
    public function touch(): void {
        $this->update(); //E2
    }
    public function purge(int $id): void {
        $this->getModel()->delete(['id' => $id]); //E3
    }
    public function bump(): void {
        $model = $this->getModel();
        $model->update(['n' => 1]); //E4
    }
}

abstract class ZzAbstractMapper extends BaseEntityMapper {
    public function persist(): void {
        $this->save(); //D1
    }
}

class ZzOwnSaveMapper extends BaseEntityMapper {
    public function save(): bool {
        $this->getModel()->insert(['x' => 1]); //E7
        return true;
    }
}

class ZzRoute {
    public function go(ZzHelper $helper, array $things): void {
        $helper->work($things);
    }
}

class ZzHelper {
    public function work(array $things): void {
        array_map(fn($thing) => $thing->save(), $things); //U2
    }
}

class NotAMapper {
    public function save(): bool { return true; }
}

class ZzService {
    public function create(): void {
        $mapper = new ZzMapper();
        $mapper->save(); //E1
        $other = new NotAMapper();
        $other->save(); //NO-1
        $own = new ZzOwnSaveMapper();
        $own->save(); //E6
    }
    public function record(): void {
        $model = new BaseModel();
        $model->setTable('zz_log');
        $model->insert(['a' => 1]); //E5
    }
    public function raw(\PDO $pdo, string $prefix): void {
        $table = 'zz_raw';
        $pdo->prepare("INSERT INTO `{$table}` (a) VALUES (?)"); //S1
        $pdo->exec('DELETE FROM ' . UsersModel::TABLE . ' WHERE id = 0'); //S2
        $sql = 'UPDATE zz_two'
            . ' SET a = 1';
        $pdo->prepare($sql); //S3
        $pdo->query('SELECT * FROM zz_raw'); //NO-2
        $pdo->query("SELECT 1 FROM `{$table}`"); //NO-3
        $pdo->query('INSERT INTO ' . $prefix . 'zz_dyn VALUES (1)'); //D2
        $pdo->prepare($this->build()); //U1
        //PREFIXescribe zz_annotated
        $pdo->exec('TRUNCATE TABLE ' . $prefix . 'x'); //A1
        //PREFIXescribe zz_unseen_marked
        $pdo->prepare($this->build()); //A2
        //PREFIXescribe zz_col.name, zz_col.other, zz_more.x
        $pdo->exec('DELETE FROM ' . $prefix . 'y'); //A3
        $pdo->query(); //NO-4
    }
    private function build(): string { return 'x'; }
}

class ZzGate {
    public function pass(\Slim\Interfaces\RouteInterface $route, \PDO $pdo, \PiecesPHP\Core\Database\Database $db, $thing): void {
        $route->prepare('DELETE FROM zz_raw'); //NO-5
        $pdo->prepare('DELETE FROM zz_raw'); //S4
        $thing->prepare('DELETE FROM zz_raw'); //S5
        $db->exec('DELETE FROM zz_raw'); //S6
    }
}
CORPUS;
    $corpus = str_replace('PREFIX', $prefix, $corpus);
    //Un archivo sin dinámicas ni «sin ver» con una marca de escritura que no anota nada: marks() la lista igual.
    $quiet = "<?php\nnamespace Zz\\W2;\n\nfunction noop(): int {\n    //{$prefix}escribe zz_nothing\n    \$a = 1;\n    return \$a;\n}\n";
    $lines = explode("\n", $corpus);
    $lineOf = function (string $needle) use ($lines): int {
        foreach ($lines as $number => $text) {
            if (str_ends_with(rtrim($text), '//' . $needle)) {
                return $number + 1;
            }
        }
        return 0;
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-atlas-writes-' . bin2hex(random_bytes(4));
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
        if (!mkdir($root . '/app', 0777, true) || file_put_contents($root . '/app/w.php', $corpus) === false || file_put_contents($root . '/app/q.php', $quiet) === false) {
            throw new \RuntimeException("no se pudo escribir el corpus en {$root}");
        }

        //─── a · El receptor en la arista (B2) ──────────────────────────────────────────────────────────
        echoTerminal('[a] El grafo guarda el tipo del receptor aunque el método se herede de fuera');
        $graph = (new AtlasStore($root . '/app', $root))->graph();
        $atLine = fn(string $needle): array => array_values(array_filter($graph->edges(), fn(array $edge): bool => $edge['at'] === 'app/w.php:' . $lineOf($needle)));
        $saveEdge = array_values(array_filter($atLine('E1'), fn(array $edge): bool => ($edge['method'] ?? '') === 'save'));
        $check(($saveEdge[0]['precision'] ?? null) === CallGraph::EXTERNAL && ($saveEdge[0]['receiverClass'] ?? null) === 'Zz\\W\\ZzMapper', 'a1 $mapper->save(): externa (BaseEntityMapper no está en el corpus) y con receiverClass Zz\\W\\ZzMapper', $show($saveEdge));
        $notEdge = array_values(array_filter($atLine('NO-1'), fn(array $edge): bool => ($edge['method'] ?? '') === 'save'));
        $check(($notEdge[0]['precision'] ?? null) === CallGraph::EXACT && ($notEdge[0]['receiverClass'] ?? null) === 'Zz\\W\\NotAMapper', 'a2 $other->save() sobre un objeto que no es mapper: exacta, con su receptor', $show($notEdge));

        //─── b · Las precisiones sobre el corpus ────────────────────────────────────────────────────────
        echoTerminal('[b] Los sumideros del corpus, con un tableOfMapper falso');
        //Un índice de tokens del corpus para Expression: el de src/ no lo contiene.
        $reflection = new \ReflectionClass(TokenIndex::class);
        $tokenIndex = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($tokenIndex, $root);
        $fakeTables = ['Zz\\W\\ZzMapper' => 'zz_items', 'Zz\\W\\ZzOwnSaveMapper' => 'zz_own'];
        $sinks = new WriteSinks($graph, fn(string $fqcn): ?string => $fakeTables[$fqcn] ?? null, $root, ['zz_items', 'zz_log', 'zz_raw', 'zz_two'], $tokenIndex);
        $all = $sinks->sinks();
        $at = function (string $needle) use ($all, $lineOf): ?array {
            foreach ($all as $sink) {
                if ($sink['file'] === 'app/w.php' && $sink['line'] === $lineOf($needle)) {
                    return $sink;
                }
            }
            return null;
        };
        $is = fn(?array $sink, string $precision, ?string $table, string $operation): bool => $sink !== null && $sink['precision'] === $precision && $sink['table'] === $table && $sink['operation'] === $operation;
        $check($is($at('E1'), WriteSinks::EXACT, 'zz_items', 'save') && ($at('E1')['caller'] ?? null) === 'Zz\\W\\ZzService::create', 'b1 $mapper->save() de un new: exacta, save en zz_items, desde ZzService::create', $show($at('E1')));
        $check($is($at('E2'), WriteSinks::EXACT, 'zz_items', 'update'), 'b2 $this->update() dentro del mapper: exacta', $show($at('E2')));
        $check($is($at('E3'), WriteSinks::EXACT, 'zz_items', 'delete'), 'b3 $this->getModel()->delete(): exacta, por el receptor del getModel()', $show($at('E3')));
        $check($is($at('E4'), WriteSinks::EXACT, 'zz_items', 'update'), 'b4 $model = $this->getModel(); $model->update(): exacta, por la asignación', $show($at('E4')));
        $check($is($at('E5'), WriteSinks::EXACT, 'zz_log', 'insert'), 'b5 new BaseModel + setTable(\'zz_log\') + insert(): exacta en zz_log', $show($at('E5')));
        $check($is($at('S1'), WriteSinks::SQL, 'zz_raw', 'insert'), 'b6 prepare() con una cadena interpolada y la variable asignada antes: sql, zz_raw', $show($at('S1')));
        $check($is($at('S2'), WriteSinks::SQL, UsersModel::TABLE, 'delete'), 'b7 exec() con DELETE FROM concatenado con UsersModel::TABLE (Expression): sql', $show($at('S2')));
        $check($is($at('S3'), WriteSinks::SQL, 'zz_two', 'update'), 'b8 prepare($sql) con el UPDATE concatenado en dos líneas: sql, zz_two', $show($at('S3')));
        $check($is($at('D1'), WriteSinks::DYNAMIC, null, 'save'), 'b9 $this->save() en un mapper abstracto sin tabla: dinámica, con su motivo', $show($at('D1')));
        $check($is($at('D2'), WriteSinks::DYNAMIC, null, 'insert') && str_contains((string) ($at('D2')['why'] ?? ''), 'la tabla sigue'), 'b10 INSERT INTO con un prefijo calculado: dinámica, «la tabla sigue en un trozo que no se resuelve»', $show($at('D2')));
        $check($is($at('A1'), WriteSinks::ANNOTATED, 'zz_annotated', 'truncate'), 'b11 la marca de escritura vuelve anotada la dinámica de su sentencia', $show($at('A1')));
        $check($is($at('A2'), WriteSinks::ANNOTATED, 'zz_unseen_marked', 'write'), 'b12 la marca vuelve sumidero anotado una posible escritura de su sentencia', $show($at('A2')));
        $check($at('NO-1') === null, 'b13 DISCRIMINANTE: save() sobre un objeto que no es mapper no es sumidero', $show($at('NO-1')));
        $check($at('NO-2') === null && $at('NO-3') === null, 'b14 DISCRIMINANTE: un SELECT sobre la misma tabla, literal o interpolado, no es sumidero', $show([$at('NO-2'), $at('NO-3')]));
        $unseen = $sinks->unseen();
        $unseenLines = array_column($unseen, 'line');
        sort($unseenLines);
        $check($unseenLines === [$lineOf('U2'), $lineOf('U1')], 'b15 prepare($this->build()) sin marca y un save() de tipo desconocido en una flecha quedan «sin ver», con su motivo', $show($unseen));
        $coverage = $sinks->coverage();
        $check($coverage['byPrecision'] === [WriteSinks::EXACT => 7, WriteSinks::SQL => 6, WriteSinks::DYNAMIC => 2, WriteSinks::ANNOTATED => 3] && $coverage['total'] === 18 && $coverage['unseen'] === 2, 'b16 la cobertura: 7 exactas, 6 sql, 2 dinámicas, 3 anotadas y 2 sin ver', $show($coverage));
        $check($at('NO-5') === null && !in_array($lineOf('NO-5'), array_column($unseen, 'line'), true), 'b27 DISCRIMINANTE: prepare() con SQL de escritura sobre un receptor conocido que no es de base de datos (RouteInterface) no es sumidero ni «sin ver»', $show($at('NO-5')));
        $check($is($at('S4'), WriteSinks::SQL, 'zz_raw', 'delete'), 'b28 el mismo prepare() sobre un PDO sí es sumidero sql en zz_raw', $show($at('S4')));
        $check($is($at('S5'), WriteSinks::SQL, 'zz_raw', 'delete'), 'b29 y sobre un receptor de tipo desconocido también: se cuenta como antes', $show($at('S5')));
        $check($is($at('S6'), WriteSinks::SQL, 'zz_raw', 'delete'), 'b30 exec() sobre una clase del espacio PiecesPHP\\Core\\Database\\ (Database) es sumidero sql', $show($at('S6')));
        $byTable = $sinks->byTable();
        $check(count($byTable['zz_items'] ?? []) === 4 && count($byTable[WriteSinks::NO_TABLE] ?? []) === 2, 'b17 byTable(): 4 en zz_items y 2 sin tabla bajo «*»', $show(array_map('count', $byTable)));
        $check(count($sinks->bySymbol()['Zz\\W\\ZzService::raw'] ?? []) === 7, 'b18 bySymbol(): ZzService::raw escribe en 7 sitios', $show(array_map('count', $sinks->bySymbol())));
        $check(!empty($at('S2')['unknownTable']) && empty($at('S1')['unknownTable']), 'b19 con la lista de tablas conocidas, la que no está lleva unknownTable', $show([$at('S1'), $at('S2')]));
        $marks = $sinks->marks();
        $check(array_column($marks, 'file') === ['app/q.php', 'app/w.php', 'app/w.php', 'app/w.php'] && array_column($marks, 'applied') === [0, 1, 1, 1], 'b20 DISCRIMINANTE: marks() lee las marcas de todos los archivos; la de q.php, sin sumidero en su sentencia, con applied 0', $show($marks));
        $check(($at('A3')['table'] ?? null) === 'zz_col' && ($at('A3')['tables'] ?? null) === ['zz_col', 'zz_more'], 'b23 DISCRIMINANTE: «tabla.columna» en la marca: el sumidero es de la tabla, sin repetirla', $show($at('A3')));
        $check($at('NO-4') === null && !in_array($lineOf('NO-4'), array_column($unseen, 'line'), true), 'b24 DISCRIMINANTE: query() sin argumento no es sumidero ni «sin ver»');
        $created = array_map(fn(array $sink): int => $sink['line'], $sinks->writesFrom('Zz\\W\\ZzService::create'));
        sort($created);
        $expected = [$lineOf('E1'), $lineOf('E6'), $lineOf('E7')];
        sort($expected);
        $check($created === $expected, 'b25 DISCRIMINANTE: writesFrom() entra en un save() que es una sobrescritura de src/app (E7, el insert de ZzOwnSaveMapper::save)', $show($created));
        $visited = $sinks->visitedFrom('Zz\\W\\ZzRoute::go');
        $reached = array_values(array_filter($unseen, fn(array $item): bool => in_array($item['caller'], $visited, true)));
        $check($sinks->writesFrom('Zz\\W\\ZzRoute::go') === [] && count($reached) === 1 && $reached[0]['line'] === $lineOf('U2'), 'b26 DISCRIMINANTE: visitedFrom() incluye la flecha de ZzHelper::work, así que su «sin ver» se ve desde la ruta aunque no escriba nada seguro', $show(['visited' => $visited, 'reached' => $reached]));
        //La tabla de una cabecera; «sin cabecera» si parseHead() no ve una escritura (distinto de una tabla nula).
        $headTable = fn(string $sql, bool $complete): ?string => ($head = WriteSinks::parseHead($sql, $complete)) === null ? 'sin cabecera' : $head['table'];
        $check($headTable('INSERT INTO `zz', false) === null && $headTable('INSERT INTO zz', true) === 'zz' && $headTable('  /* x */ REPLACE INTO db.zz (a)', true) === 'zz', 'b21 parseHead(): la tabla a medias no cuenta; la completa y la de otra base, sí');
        $check(WriteSinks::parseHead('SELECT 1', true) === null && $headTable('DELETE a FROM zz a JOIN y', true) === 'zz' && $headTable('DELETE a, b FROM zz a JOIN y b', true) === null, 'b22 parseHead(): un SELECT no escribe; DELETE con alias, su tabla; de varias tablas, dinámica');

        //─── c · src/app de verdad ──────────────────────────────────────────────────────────────────────
        echoTerminal('[c] src/app: los sumideros por precisión, y lo que escriben el inicio de sesión y el registro de intentos');
        $appGraph = AtlasStore::app()->graph();
        $real = Atlas::writeSinks();
        $realCoverage = $real->coverage();
        echoTerminal('   sumideros en src/app: ' . $show($realCoverage));
        $check($realCoverage['total'] > 0 && $realCoverage['byPrecision'][WriteSinks::EXACT] > 0 && $realCoverage['byPrecision'][WriteSinks::SQL] > 0, 'c1 src/app tiene sumideros exactos y sql', $show($realCoverage));
        foreach ($real->unseen() as $item) {
            echoTerminal('   sin ver: ' . $item['file'] . ':' . $item['line'] . ' ' . $item['written'] . ' · ' . $item['why']);
        }
        $tables = array_keys($real->byTable());
        echoTerminal('   tablas escritas: ' . count($tables) . ' · ' . implode(', ', array_slice($tables, 0, 60)));
        $describe = fn(array $sink): string => $sink['file'] . ':' . $sink['line'] . ' · ' . ($sink['table'] ?? '?') . ' · ' . $sink['operation'] . ' · ' . $sink['precision'] . ' · ' . $sink['why'] . (isset($sink['via']) ? ' · vía ' . implode(' > ', $sink['via']) : '');
        foreach (['PiecesPHP\\UserSystem\\ORM\\LoginAttemptsModel::addLogin', 'PiecesPHP\\UserSystem\\Controllers\\UsersController::login'] as $symbol) {
            $writes = $real->writesFrom($symbol, 4);
            echoTerminal("   {$symbol}: " . count($writes) . ' sumidero(s) hasta 4 saltos');
            foreach ($writes as $sink) {
                echoTerminal('     ' . $describe($sink));
            }
        }
        $addLogin = $real->writesFrom('PiecesPHP\\UserSystem\\ORM\\LoginAttemptsModel::addLogin', 1);
        $direct = array_values(array_filter($addLogin, fn(array $sink): bool => count($sink['via']) === 1));
        $check(count($direct) === 1 && $direct[0]['precision'] === WriteSinks::EXACT && $direct[0]['table'] === 'login_attempts' && $direct[0]['operation'] === 'save', 'c2 addLogin escribe directamente un save() exacto en login_attempts (el receptor es LoginAttemptsModel)', $show($direct));
        $trim = array_values(array_filter($addLogin, fn(array $sink): bool => $sink['caller'] === 'PiecesPHP\\UserSystem\\ORM\\LoginAttemptsModel::trim'));
        $check(count($trim) === 1 && $trim[0]['precision'] === WriteSinks::SQL && $trim[0]['table'] === 'login_attempts' && $trim[0]['operation'] === 'delete', 'c3 y, por self::trim(), un DELETE FROM interpolado con $table = self::TABLE: sql en login_attempts', $show($trim));
        $login = $real->writesFrom('PiecesPHP\\UserSystem\\Controllers\\UsersController::login', 4);
        $check(in_array('login_attempts', array_column($login, 'table'), true), 'c4 el inicio de sesión llega a escribir en login_attempts', $show(array_column($login, 'table')));
        $deleteToken = array_values(array_filter($real->sinks(), fn(array $sink): bool => $sink['file'] === 'app/classes/PiecesPHP/Tokens/Controllers/GenericTokenController.php' && $sink['operation'] === 'delete'));
        $check(count($deleteToken) === 1 && $deleteToken[0]['precision'] === WriteSinks::EXACT && $deleteToken[0]['table'] === 'pcsphp_tokens', 'c6 DISCRIMINANTE: el delete() sobre un TokenModel (ActiveRecord con su $table) es exacto en pcsphp_tokens', $show($deleteToken));
        $orm = array_filter($real->writesFrom('PiecesPHP\\UserSystem\\ORM\\LoginAttemptsModel::addLogin', 4), fn(array $sink): bool => str_ends_with($sink['file'], '/BaseEntityMapper.php') || str_ends_with($sink['file'], '/EntityMapperExtensible.php'));
        $check($orm === [], 'c7 DISCRIMINANTE: writesFrom() no entra en el save() de la base del ORM (sus dinámicas no se suman a addLogin)', $show($orm));
        $receivers = count(array_filter($appGraph->edges(), fn(array $edge): bool => isset($edge['receiverClass'])));
        $check($receivers > 0, "c5 el grafo de src/app guarda receiverClass ({$receivers} aristas)");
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

})->setDescription('El mapa del código, R3 (ADR 0091): los sumideros de escritura (exacta, sql, dinámica y anotada) sobre un corpus propio, con sus discriminantes, y lo que escriben el inicio de sesión y el registro de intentos en src/app.')->setEffects([CliActions::EFFECT_FILES])->register();
