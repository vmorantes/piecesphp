<?php

/**
 * WriteSinks.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * WriteSinks - Los sumideros de escritura: las llamadas que escriben en una tabla (ADR 0091, R3), sobre el grafo de
 * llamadas y releyendo por tokens el SQL de cada una. Cada sumidero lleva su PRECISIÓN:
 *  - «exacta»: save(), update() o delete() sobre un objeto cuyo tipo es un mapper; insert(), update() o delete() sobre
 *    su getModel() (en la cadena o en una variable asignada con él), o sobre un ActiveRecord con setTable() en la misma
 *    función o con su propio `$table`;
 *  - «sql»: prepare(), query() o exec() cuyo SQL (literal, concatenación, cadena interpolada, heredoc, la última
 *    asignación de una variable y lo que resuelve Expression, como `UsersModel::TABLE`) empieza por INSERT INTO,
 *    REPLACE INTO, UPDATE, DELETE FROM o TRUNCATE con la tabla resuelta;
 *  - «dinámica»: la forma es de escritura y la tabla no se resuelve; `why` dice por qué;
 *  - «anotada»: una dinámica, o una posible escritura, cubierta por una marca `@pcsphp-escribe tabla` de su sentencia.
 * Lo que puede escribir y no se sabe (el SQL no se resuelve lo bastante para saberlo, o el receptor de un save() no se
 * conoce y entre sus candidatos hay algo que no es un mapper) va en unseen(), con su motivo: nunca se calla.
 *
 * API:
 *  - new WriteSinks(CallGraph $graph, callable $tableOfMapper, string $root, ?array $knownTables = null, ?TokenIndex $tokens = null)
 *    `$tableOfMapper(string $fqcn): ?string` da la tabla de un mapper, o de un ActiveRecord con `$table` (null si no se
 *    resuelve); `$root` es la carpeta
 *    respecto de la que el grafo nombra los archivos (para src/app, src/); `$knownTables`, si se da, marca con
 *    `unknownTable` lo que no esté en ella; `$tokens` es el índice para Expression (por omisión, TokenIndex::get()).
 *  - sinks(): list<array{file:string,line:int,caller:string,table:?string,operation:string,precision:string,why:string}>
 *    con `operation` en insert, update, delete, replace, truncate, save o write (la de una marca sobre una posible
 *    escritura sin forma conocida); opcionales `tables` (una marca con varias), `receiver` y `unknownTable`.
 *  - unseen(): list<array{file:string,line:int,caller:string,written:string,why:string}>.
 *  - byTable(): tabla => sus sumideros; los que no tienen tabla van bajo `*`.
 *  - bySymbol(): id del símbolo que llama => sus sumideros.
 *  - writesFrom(string $id, int $depth, array $callbacks = []): lo que escribe un símbolo y lo que llama por aristas exactas
 *    o anotadas, con `via`; en una llamada que ya es un sumidero entra solo si el destino es una sobrescritura de src/app,
 *    no la base del ORM. Las closures de $callbacks (las que atienden un evento, una cola o una tarea: Flow::callbackIds())
 *    y lo que llevan dentro no son del símbolo que las registra: se alcanzan por su evento.
 *  - visitedFrom(string $id, int $depth, array $callbacks = []): los símbolos de ese recorrido, con sus closures (para
 *    filtrar unseen()).
 *  - coverage(): cuántos por precisión, el total y cuántos sin ver.
 *  - marks(): las marcas de escritura leídas, con cuántos sumideros anotó cada una.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class WriteSinks
{
    const EXACT = 'exacta';
    const SQL = 'sql';
    const DYNAMIC = 'dinámica';
    const ANNOTATED = 'anotada';

    const PRECISIONS = [self::EXACT, self::SQL, self::DYNAMIC, self::ANNOTATED];

    /**
     * La clave de byTable() para los sumideros sin tabla.
     */
    const NO_TABLE = '*';

    /**
     * Las clases de las que desciende todo mapper (las de src/app también, para un índice que no las contiene).
     */
    const MAPPER_BASES = ['PiecesPHP\\Core\\Database\\EntityMapper', 'PiecesPHP\\Core\\BaseEntityMapper', 'PiecesPHP\\Core\\Database\\EntityMapperExtensible'];

    /**
     * Las clases de las que desciende todo ActiveRecord.
     */
    const RECORD_BASES = ['PiecesPHP\\Core\\Database\\ORM\\ActiveRecord', 'PiecesPHP\\Core\\Database\\ActiveRecordModel', 'PiecesPHP\\Core\\BaseModel'];

    const MAPPER_METHODS = ['save', 'update', 'delete'];
    const RECORD_METHODS = ['insert', 'update', 'delete'];
    const SQL_METHODS = ['prepare', 'query', 'exec'];

    /**
     * Las clases de base de datos sobre las que prepare(), query() o exec() pueden escribir, con sus hijas; además, todo
     * lo que esté (o descienda de algo que esté) bajo DATABASE_NAMESPACE.
     */
    const DATABASE_BASES = ['PDO', 'PDOStatement', ...self::MAPPER_BASES, ...self::RECORD_BASES];

    /**
     * El espacio de nombres del paquete piecesphp/database y de las clases del núcleo que envuelven la base de datos.
     */
    const DATABASE_NAMESPACE = 'PiecesPHP\\Core\\Database\\';

    /**
     * Cuántos archivos tokenizados se guardan a la vez.
     */
    const TOKEN_CACHE_SIZE = 8;

    /**
     * Cuántas indirecciones sigue al resolver el SQL.
     */
    const MAX_DEPTH = 8;

    /**
     * @var array<string,array<int,array<string,mixed>>>|null
     */
    private ?array $bySymbolCache = null;

    /**
     * @var array<string,array<int,array{0:string,1:int}>>|null archivo => [id, línea] de sus closures y arrows
     */
    private ?array $anonymousByFile = null;

    private CallGraph $graph;

    private \Closure $tableOfMapper;

    private string $root;

    /**
     * @var array<string,bool>|null tabla en minúsculas => true
     */
    private ?array $knownTables;

    private ?TokenIndex $tokens;

    /**
     * @var array<int,array<string,mixed>>|null
     */
    private ?array $sinks = null;

    /**
     * @var array<int,array{file:string,line:int,caller:string,written:string,why:string}>
     */
    private array $unseen = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $marks = [];

    /**
     * @var array<string,int[]> `archivo:línea` => aristas
     */
    private array $edgesAt = [];

    /**
     * @var array<string,bool> `archivo:línea|método` de cada sumidero
     */
    private array $sinkCalls = [];

    /**
     * @var array<string,?string> clase => tabla
     */
    private array $mapperTables = [];

    /**
     * @var array<string,bool> `base|clase` => si desciende
     */
    private array $descends = [];

    /**
     * @var array<string,array{tokens:\PhpToken[],match:array<int,int>,bodies:array<int,array{0:int,1:int}>}>
     */
    private array $fileCache = [];

    /**
     * @param CallGraph $graph
     * @param callable $tableOfMapper fn(string $fqcn): ?string
     * @param string $root La carpeta respecto de la que el grafo nombra los archivos.
     * @param string[]|null $knownTables
     * @param TokenIndex|null $tokens El índice que usa Expression; null, el de src/.
     */
    public function __construct(CallGraph $graph, callable $tableOfMapper, string $root, ?array $knownTables = null, ?TokenIndex $tokens = null)
    {
        $this->graph = $graph;
        $this->tableOfMapper = \Closure::fromCallable($tableOfMapper);
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->knownTables = $knownTables !== null ? array_fill_keys(array_map('strtolower', $knownTables), true) : null;
        $this->tokens = $tokens;
    }

    //──── Consultas ────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<int,array<string,mixed>>
     */
    public function sinks(): array
    {
        if ($this->sinks === null) {
            $this->build();
        }
        return $this->sinks ?? [];
    }

    /**
     * Lo que puede escribir y no se sabe, con su motivo.
     *
     * @return array<int,array{file:string,line:int,caller:string,written:string,why:string}>
     */
    public function unseen(): array
    {
        $this->sinks();
        return $this->unseen;
    }

    /**
     * Las marcas de escritura leídas: archivo, línea, valores, el error si está mal formada y cuántos sumideros anotó.
     *
     * @return array<int,array<string,mixed>>
     */
    public function marks(): array
    {
        $this->sinks();
        return $this->marks;
    }

    /**
     * @return array<string,array<int,array<string,mixed>>>
     */
    public function byTable(): array
    {
        $tables = [];
        foreach ($this->sinks() as $sink) {
            $names = is_array($sink['tables'] ?? null) ? $sink['tables'] : [$sink['table'] ?? self::NO_TABLE];
            foreach ($names as $name) {
                $tables[is_string($name) ? $name : self::NO_TABLE][] = $sink;
            }
        }
        ksort($tables);
        return $tables;
    }

    /**
     * @return array<string,array<int,array<string,mixed>>>
     */
    public function bySymbol(): array
    {
        if ($this->bySymbolCache !== null) {
            return $this->bySymbolCache;
        }
        $symbols = [];
        foreach ($this->sinks() as $sink) {
            $symbols[(string) $sink['caller']][] = $sink;
        }
        ksort($symbols);
        $this->bySymbolCache = $symbols;
        return $symbols;
    }

    /**
     * Lo que escribe un símbolo (también sus closures) y lo que llama por aristas exactas o anotadas, hasta $depth saltos.
     * Cada sumidero lleva `via`: los símbolos desde $id hasta el que escribe.
     *
     * @param string $id
     * @param int $depth
     * @param string[] $callbacks Las closures que no son del símbolo que las contiene (Flow::callbackIds()).
     * @return array<int,array<string,mixed>>
     */
    public function writesFrom(string $id, int $depth = 4, array $callbacks = []): array
    {
        return $this->traverse($id, $depth, $callbacks)['writes'];
    }

    /**
     * Los símbolos que recorre writesFrom(), con las closures y flechas que contienen: para filtrar unseen() por ellos.
     *
     * @param string $id
     * @param int $depth
     * @param string[] $callbacks
     * @return string[]
     */
    public function visitedFrom(string $id, int $depth = 4, array $callbacks = []): array
    {
        return $this->traverse($id, $depth, $callbacks)['visited'];
    }

    /**
     * @param string $id
     * @param int $depth
     * @param string[] $callbacks
     * @return array{writes:array<int,array<string,mixed>>,visited:string[]}
     */
    private function traverse(string $id, int $depth, array $callbacks = []): array
    {
        $callbacks = array_fill_keys($callbacks, true);
        $start = $this->graph->canonicalId($id);
        if ($start === null) {
            return ['writes' => [], 'visited' => []];
        }
        $bySymbol = $this->bySymbol();
        $found = [];
        $visited = [];
        $seen = [$start => true];
        $queue = [[$start, [$start]]];
        for ($next = 0; $next < count($queue); $next++) {
            [$current, $path] = $queue[$next];
            $owned = array_merge([$current], $this->ownNested($current, $callbacks));
            foreach ($owned as $symbol) {
                $visited[$symbol] = true;
                foreach ($bySymbol[$symbol] ?? [] as $sink) {
                    $found[] = $sink + ['via' => $path];
                }
            }
            if (count($path) > $depth) {
                continue;
            }
            foreach ($owned as $symbol) {
                foreach ($this->graph->callees($symbol) as $edge) {
                    if (!in_array($edge['precision'] ?? null, [CallGraph::EXACT, CallGraph::ANNOTATED], true)) {
                        continue;
                    }
                    $isSink = isset($this->sinkCalls[$edge['at'] . '|' . strtolower((string) ($edge['method'] ?? ''))]);
                    foreach (is_array($edge['targets'] ?? null) ? $edge['targets'] : [$edge['to'] ?? null] as $target) {
                        //Dentro de un sumidero solo se entra si el destino es una sobrescritura propia, no el ORM.
                        if (!is_string($target) || isset($seen[$target]) || $this->graph->symbol($target) === null || ($isSink && $this->isOrmMethod($target))) {
                            continue;
                        }
                        $seen[$target] = true;
                        $queue[] = [$target, [...$path, $target]];
                    }
                }
            }
        }
        return ['writes' => $found, 'visited' => array_keys($visited)];
    }

    /**
     * Si un método es de las clases base del ORM (MAPPER_BASES o RECORD_BASES), no de un mapper concreto.
     *
     * @param string $id
     * @return bool
     */
    private function isOrmMethod(string $id): bool
    {
        $owner = $this->ownerOf($id);
        return $owner === null || in_array(strtolower($owner), array_map('strtolower', [...self::MAPPER_BASES, ...self::RECORD_BASES]), true);
    }

    /**
     * @return array{total:int,unseen:int,byPrecision:array<string,int>}
     */
    public function coverage(): array
    {
        $byPrecision = array_fill_keys(self::PRECISIONS, 0);
        foreach ($this->sinks() as $sink) {
            $byPrecision[(string) $sink['precision']]++;
        }
        return ['total' => count($this->sinks ?? []), 'unseen' => count($this->unseen), 'byPrecision' => $byPrecision];
    }

    //──── Construcción ─────────────────────────────────────────────────────────────────────────────

    /**
     * @return void
     */
    private function build(): void
    {
        $edges = $this->graph->edges();
        foreach ($edges as $index => $edge) {
            $this->edgesAt[(string) $edge['at']][] = $index;
        }
        $sinks = [];
        $occurrence = [];
        foreach ($edges as $edge) {
            $method = strtolower((string) ($edge['method'] ?? ''));
            $kind = (string) ($edge['kind'] ?? '');
            if ($method === '' || $kind === 'function' || $kind === 'new' || $kind === 'dynamic' || !empty($edge['callable'])) {
                continue;
            }
            $isSql = in_array($method, self::SQL_METHODS, true);
            if (!$isSql && !in_array($method, self::MAPPER_METHODS, true) && !in_array($method, self::RECORD_METHODS, true)) {
                continue;
            }
            [$file, $line] = self::splitAt((string) $edge['at']);
            $key = $edge['at'] . '|' . $method;
            $occurrence[$key] = ($occurrence[$key] ?? -1) + 1;
            $base = ['file' => $file, 'line' => $line, 'caller' => (string) $edge['from']];
            $result = $isSql ? $this->sqlSink($edge, $file, $line, $method, $occurrence[$key]) : $this->objectSink($edge, $file, $line, $method, $occurrence[$key]);
            if ($result === null) {
                continue;
            }
            if (isset($result['unseen'])) {
                $this->unseen[] = $base + ['written' => (string) ($edge['written'] ?? $method), 'why' => (string) $result['unseen']];
                continue;
            }
            $sinks[] = $base + $result;
            $this->sinkCalls[$key] = true;
        }
        $this->sinks = $this->applyMarks($sinks);
        if ($this->knownTables !== null) {
            foreach ($this->sinks as $position => $sink) {
                if (is_string($sink['table'] ?? null) && !isset($this->knownTables[strtolower($sink['table'])])) {
                    $this->sinks[$position]['unknownTable'] = true;
                }
            }
        }
    }

    /**
     * Un save(), update(), delete() o insert() sobre un objeto: sumidero, posible escritura (`unseen`) o null.
     *
     * @param array<string,mixed> $edge
     * @param string $file
     * @param int $line
     * @param string $method
     * @param int $occurrence
     * @return array<string,mixed>|null
     */
    private function objectSink(array $edge, string $file, int $line, string $method, int $occurrence): ?array
    {
        $receiver = is_string($edge['receiverClass'] ?? null) ? $edge['receiverClass'] : null;
        $written = (string) ($edge['written'] ?? '');
        if ($receiver === null && str_starts_with(strtolower($written), 'parent::')) {
            $receiver = $this->ownerOf((string) $edge['from']);
        }
        $call = $this->findCall($file, $line, $method, $occurrence);
        if ($receiver === null && $call !== null) {
            $receiver = $this->newSelfReceiver($file, $call, (string) $edge['from']);
        }
        $operation = $method;
        if ($receiver !== null && $this->descendsFrom($receiver, self::MAPPER_BASES)) {
            if (!in_array($method, self::MAPPER_METHODS, true)) {
                return null;
            }
            return $this->mapperSink($receiver, $method === 'save' ? 'save' : $method, 'sobre un ' . $receiver);
        }
        if (!in_array($method, self::RECORD_METHODS, true)) {
            return $receiver !== null ? null : $this->unknownReceiver($edge, $method);
        }
        //insert(), update() o delete() sobre el modelo de un mapper: en la cadena o en una variable asignada con getModel().
        $modelOf = $call !== null ? $this->modelOwner($file, $call) : null;
        if (is_array($modelOf)) {
            return $modelOf['mapper'] !== null
                ? $this->mapperSink($modelOf['mapper'], $operation, 'sobre el modelo (getModel()) de un ' . $modelOf['mapper'])
                : ['table' => null, 'operation' => $operation, 'precision' => self::DYNAMIC, 'why' => 'sobre un getModel() de un objeto cuyo tipo no se sabe'];
        }
        if ($receiver !== null && $this->descendsFrom($receiver, self::RECORD_BASES)) {
            $table = $call !== null ? $this->setTableOf($file, $call, (string) $edge['from']) : ['table' => null, 'why' => 'no se encontró la llamada al releer el archivo'];
            if ($table['table'] !== null) {
                return ['table' => $table['table'], 'operation' => $operation, 'precision' => self::EXACT, 'why' => 'sobre un ' . $receiver . ' con ' . $table['why'], 'receiver' => $receiver];
            }
            $own = $this->tableOf($receiver);
            if ($own !== null) {
                return ['table' => $own, 'operation' => $operation, 'precision' => self::EXACT, 'why' => 'sobre un ' . $receiver . ', con su propia tabla', 'receiver' => $receiver];
            }
            return ['table' => null, 'operation' => $operation, 'precision' => self::DYNAMIC, 'why' => 'sobre un ' . $receiver . ': ' . $table['why'], 'receiver' => $receiver];
        }
        return $receiver !== null ? null : $this->unknownReceiver($edge, $method);
    }

    /**
     * @param string $mapper
     * @param string $operation
     * @param string $why
     * @return array<string,mixed>
     */
    private function mapperSink(string $mapper, string $operation, string $why): array
    {
        $table = $this->tableOf($mapper);
        if ($table !== null) {
            return ['table' => $table, 'operation' => $operation, 'precision' => self::EXACT, 'why' => $why, 'receiver' => $mapper];
        }
        return ['table' => null, 'operation' => $operation, 'precision' => self::DYNAMIC, 'why' => $why . ', cuya tabla no se resuelve (¿una base abstracta o una tabla calculada?)', 'receiver' => $mapper];
    }

    /**
     * Un save(), update(), delete() o insert() sobre un objeto de tipo desconocido: dinámica si todos los candidatos son de
     * mappers; si no, posible escritura.
     *
     * @param array<string,mixed> $edge
     * @param string $method
     * @return array<string,mixed>|null
     */
    private function unknownReceiver(array $edge, string $method): ?array
    {
        $candidates = is_array($edge['candidates'] ?? null) ? $edge['candidates'] : [];
        $count = is_int($edge['candidateCount'] ?? null) ? $edge['candidateCount'] : count($candidates);
        if (($edge['precision'] ?? null) === CallGraph::BY_NAME && $candidates !== [] && $count === count($candidates) && in_array($method, self::MAPPER_METHODS, true)) {
            $owners = array_map(fn(mixed $candidate): ?string => is_string($candidate) ? $this->ownerOf($candidate) : null, $candidates);
            $mappers = array_filter($owners, fn(?string $owner): bool => $owner !== null && $this->descendsFrom($owner, self::MAPPER_BASES));
            if (count($mappers) === count($owners)) {
                return ['table' => null, 'operation' => $method === 'save' ? 'save' : $method, 'precision' => self::DYNAMIC, 'why' => 'el tipo del objeto no se sabe; los ' . $count . ' candidatos son de mappers'];
            }
        }
        return ['unseen' => 'el tipo del objeto no se sabe (' . ($edge['reason'] ?? $edge['precision'] ?? '') . ')'];
    }

    /**
     * prepare(), query() o exec(): sumidero si su SQL es de escritura, posible escritura si no se sabe, null si no escribe.
     *
     * @param array<string,mixed> $edge
     * @param string $file
     * @param int $line
     * @param string $method
     * @param int $occurrence
     * @return array<string,mixed>|null
     */
    private function sqlSink(array $edge, string $file, int $line, string $method, int $occurrence): ?array
    {
        //Solo un receptor CONOCIDO que no es de base de datos se descarta (p. ej. Route::prepare()): uno desconocido sigue contando.
        $receiver = is_string($edge['receiverClass'] ?? null) ? $edge['receiverClass'] : null;
        if ($receiver !== null && !$this->descendsFrom($receiver, self::DATABASE_BASES, self::DATABASE_NAMESPACE)) {
            return null;
        }
        $call = $this->findCall($file, $line, $method, $occurrence);
        if ($call === null) {
            return ['unseen' => 'la aparición ' . ($occurrence + 1) . ' de ->' . $method . '( en la línea ' . $line . ' no se encontró al releer el archivo'];
        }
        $data = $this->fileData($file);
        $open = $this->nextSignificant($data['tokens'], $call);
        if ($open === null || !isset($data['match'][$open])) {
            return ['unseen' => 'la llamada no tiene argumentos legibles'];
        }
        $end = $this->argumentEnd($data, $open);
        $first = $this->nextSignificant($data['tokens'], $open);
        if ($first === null || $first >= $end) {
            //Sin argumento no hay SQL: query() sin nada no escribe (o es de otra clase).
            return null;
        }
        $head = $this->headOf($file, $open + 1, $end, (string) $edge['from'], 0);
        $parsed = self::parseHead($head['text'], $head['complete']);
        if ($parsed === null) {
            if (trim($head['text']) !== '' && ($head['complete'] || preg_match('/^\s*[A-Za-z]+[\s(]/', $head['text']) === 1)) {
                return null;
            }
            $raw = $this->rawStrings($data['tokens'], $open + 1, $end);
            if (preg_match('/\b(INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|DELETE\s+FROM|TRUNCATE\s+TABLE)\b|^\s*UPDATE\s/i', $raw, $match) === 1) {
                return ['table' => null, 'operation' => self::operationOf($match[0]), 'precision' => self::DYNAMIC, 'why' => 'SQL de escritura cuyo comienzo no se resuelve: ' . ($head['reason'] ?? 'forma que no se evalúa')];
            }
            return ['unseen' => 'el SQL de ' . $method . '() no se resuelve: ' . ($head['reason'] ?? 'forma que no se evalúa')];
        }
        if ($parsed['table'] !== null) {
            return ['table' => $parsed['table'], 'operation' => $parsed['operation'], 'precision' => self::SQL, 'why' => $method . '() con «' . self::excerpt($head['text']) . '»'];
        }
        return ['table' => null, 'operation' => $parsed['operation'], 'precision' => self::DYNAMIC, 'why' => $method . '() con «' . self::excerpt($head['text']) . '»: ' . $parsed['why']];
    }

    /**
     * Las marcas `@pcsphp-escribe` de todos los archivos del grafo: anotan las dinámicas y las posibles escrituras que
     * cubren, y cada una queda en marks() con cuántas anotó (una que no anota nada es una marca rota).
     *
     * @param array<int,array<string,mixed>> $sinks
     * @return array<int,array<string,mixed>>
     */
    private function applyMarks(array $sinks): array
    {
        $files = [];
        foreach ($this->graph->symbols() as $symbol) {
            $files[(string) ($symbol['file'] ?? '')] = true;
        }
        foreach ($this->graph->edges() as $edge) {
            $files[self::splitAt((string) $edge['at'])[0]] = true;
        }
        unset($files['']);
        ksort($files);
        foreach (array_keys($files) as $file) {
            $code = (string) @file_get_contents($this->root . '/' . $file);
            if (!str_contains($code, SymbolIndex::MARK_PREFIX . 'escribe')) {
                continue;
            }
            foreach (SymbolIndex::marks($code, $file) as $mark) {
                if (($mark['type'] ?? null) !== 'escribe') {
                    continue;
                }
                $values = is_array($mark['values'] ?? null) ? array_values(array_map('strval', $mark['values'])) : [];
                $target = is_array($mark['target'] ?? null) ? $mark['target'] : [0, -1];
                $applied = 0;
                if (($mark['error'] ?? null) === null && $values !== []) {
                    $note = 'anotada con la marca de ' . $file . ':' . (int) ($mark['line'] ?? 0);
                    foreach ($sinks as $position => $sink) {
                        if ($sink['file'] === $file && $sink['precision'] === self::DYNAMIC && $sink['line'] >= $target[0] && $sink['line'] <= $target[1]) {
                            $sinks[$position] = self::annotated($sink, $values, $note);
                            $applied++;
                        }
                    }
                    foreach ($this->unseen as $position => $item) {
                        if ($item['file'] === $file && $item['line'] >= $target[0] && $item['line'] <= $target[1]) {
                            $sink = ['file' => $item['file'], 'line' => $item['line'], 'caller' => $item['caller'], 'operation' => 'write', 'why' => $item['why']];
                            $sinks[] = self::annotated($sink, $values, $note);
                            unset($this->unseen[$position]);
                            $applied++;
                        }
                    }
                }
                $this->marks[] = ['file' => $file, 'line' => $mark['line'] ?? 0, 'values' => $values, 'target' => $target, 'error' => $mark['error'] ?? null, 'applied' => $applied];
            }
        }
        $this->unseen = array_values($this->unseen);
        usort($sinks, fn(array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
        return $sinks;
    }

    /**
     * @param array<string,mixed> $sink
     * @param string[] $values
     * @param string $note
     * @return array<string,mixed>
     */
    private static function annotated(array $sink, array $values, string $note): array
    {
        //`tabla.columna`: el sumidero es de la tabla.
        $tables = array_values(array_unique(array_map(fn(string $value): string => explode('.', $value, 2)[0], $values)));
        $sink['table'] = $tables[0];
        if (count($tables) > 1) {
            $sink['tables'] = $tables;
        }
        $sink['precision'] = self::ANNOTATED;
        $sink['why'] = $note . ' (sin la marca: ' . $sink['why'] . ')';
        return $sink;
    }

    //──── Tipos ────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param string $mapper
     * @return string|null
     */
    private function tableOf(string $mapper): ?string
    {
        if (!array_key_exists($mapper, $this->mapperTables)) {
            $table = $this->tableOfMapper->__invoke($mapper);
            $this->mapperTables[$mapper] = is_string($table) && $table !== '' ? $table : null;
        }
        return $this->mapperTables[$mapper];
    }

    /**
     * Si $class es, o desciende de, alguna de $bases o algo bajo el espacio de nombres $namespace (por el índice y, al
     * salir de él, por el nombre del padre).
     *
     * @param string $class
     * @param string[] $bases
     * @param string $namespace Prefijo con la barra final; vacío, ninguno.
     * @return bool
     */
    private function descendsFrom(string $class, array $bases, string $namespace = ''): bool
    {
        $key = implode(',', $bases) . '|' . strtolower($namespace) . '|' . strtolower($class);
        if (isset($this->descends[$key])) {
            return $this->descends[$key];
        }
        $lowerBases = array_map('strtolower', $bases);
        $current = ltrim($class, '\\');
        $seen = [];
        $result = false;
        while ($current !== '' && !isset($seen[strtolower($current)])) {
            $seen[strtolower($current)] = true;
            if (in_array(strtolower($current), $lowerBases, true) || ($namespace !== '' && str_starts_with(strtolower($current), strtolower($namespace)))) {
                $result = true;
                break;
            }
            $id = $this->graph->typeId($current);
            $parent = $id !== null ? ($this->graph->symbol($id)['extends'] ?? null) : null;
            $current = is_string($parent) ? ltrim($parent, '\\') : '';
        }
        $this->descends[$key] = $result;
        return $result;
    }

    /**
     * El tipo dueño de un símbolo: el de un método, o el del método que contiene una closure.
     *
     * @param string $id
     * @return string|null
     */
    private function ownerOf(string $id): ?string
    {
        $symbol = $this->graph->symbol($id);
        if ($symbol === null) {
            return null;
        }
        if (is_string($symbol['owner'] ?? null)) {
            return $symbol['owner'];
        }
        $best = null;
        foreach ($this->graph->symbols() as $candidate) {
            if (($candidate['kind'] ?? null) === SymbolIndex::KIND_METHOD && ($candidate['file'] ?? null) === ($symbol['file'] ?? '')
                && $candidate['line'] <= $symbol['line'] && ($candidate['endLine'] ?? 0) >= ($symbol['endLine'] ?? $symbol['line'])
                && ($best === null || $candidate['line'] > $best['line'])) {
                $best = $candidate;
            }
        }
        return $best !== null && is_string($best['owner'] ?? null) ? $best['owner'] : null;
    }

    /**
     * Las closures y flechas de un símbolo, sin las de $callbacks ni lo que va dentro de ellas.
     *
     * @param string $id
     * @param array<string,bool> $callbacks
     * @return string[]
     */
    private function ownNested(string $id, array $callbacks): array
    {
        $nested = $this->nestedFunctions($id);
        if ($callbacks === []) {
            return $nested;
        }
        $skipped = [];
        foreach ($nested as $closure) {
            if (isset($callbacks[$closure])) {
                $symbol = (array) $this->graph->symbol($closure);
                $skipped[] = [(int) ($symbol['line'] ?? 0), (int) ($symbol['endLine'] ?? $symbol['line'] ?? 0)];
            }
        }
        $own = [];
        foreach ($nested as $closure) {
            $line = (int) ($this->graph->symbol($closure)['line'] ?? 0);
            $inside = false;
            foreach ($skipped as [$from, $to]) {
                $inside = $inside || ($line >= $from && $line <= $to);
            }
            if (!$inside) {
                $own[] = $closure;
            }
        }
        return $own;
    }

    /**
     * Las closures y funciones flecha declaradas dentro de un símbolo.
     *
     * @param string $id
     * @return string[]
     */
    private function nestedFunctions(string $id): array
    {
        $symbol = $this->graph->symbol($id);
        if ($symbol === null || !isset($symbol['endLine'])) {
            return [];
        }
        //Las closures y arrows por archivo, una sola vez: recorrer el grafo en cada nodo de writesFrom() costaba ~28 s.
        if ($this->anonymousByFile === null) {
            $this->anonymousByFile = [];
            foreach ($this->graph->symbols() as $candidateId => $candidate) {
                if (in_array($candidate['kind'] ?? null, [SymbolIndex::KIND_CLOSURE, SymbolIndex::KIND_ARROW], true)) {
                    $this->anonymousByFile[(string) ($candidate['file'] ?? '')][] = [(string) $candidateId, (int) $candidate['line']];
                }
            }
        }
        $nested = [];
        foreach ($this->anonymousByFile[(string) ($symbol['file'] ?? '')] ?? [] as [$candidateId, $line]) {
            if ($line >= $symbol['line'] && $line <= $symbol['endLine'] && $candidateId !== $id) {
                $nested[] = $candidateId;
            }
        }
        return $nested;
    }

    //──── Tokens ───────────────────────────────────────────────────────────────────────────────────

    /**
     * @param string $file
     * @return array{tokens:\PhpToken[],match:array<int,int>,bodies:array<int,array{0:int,1:int}>}
     */
    private function fileData(string $file): array
    {
        if (isset($this->fileCache[$file])) {
            return $this->fileCache[$file];
        }
        if (count($this->fileCache) >= self::TOKEN_CACHE_SIZE) {
            array_shift($this->fileCache);
        }
        $code = @file_get_contents($this->root . '/' . $file);
        $tokens = is_string($code) ? \PhpToken::tokenize($code) : [];
        foreach ($tokens as $token) {
            //Un trozo de cadena que es solo «(» o «.» no es código (como en SymbolIndex).
            if (in_array($token->id, [T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true) && mb_strlen($token->text) === 1 && !ctype_alnum($token->text)) {
                $token->text = SymbolIndex::TEXT_MARK . $token->text;
            }
        }
        $match = [];
        $stack = [];
        $count = count($tokens);
        $quote = false;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->text === '"' || $token->id === T_START_HEREDOC || $token->id === T_END_HEREDOC) {
                //Las comillas de una cadena interpolada se emparejan como un bloque más.
                if ($token->text === '"' && $quote) {
                    $opened = array_pop($stack);
                    if ($opened !== null) {
                        $match[$opened] = $i;
                    }
                    $quote = false;
                } elseif ($token->text === '"' || $token->id === T_START_HEREDOC) {
                    $stack[] = $i;
                    $quote = true;
                } else {
                    $opened = array_pop($stack);
                    if ($opened !== null) {
                        $match[$opened] = $i;
                    }
                    $quote = false;
                }
                continue;
            }
            if ($token->text === '(' || $token->text === '[' || $token->text === '{' || in_array($token->id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $stack[] = $i;
            } elseif ($token->text === ')' || $token->text === ']' || $token->text === '}') {
                $opened = array_pop($stack);
                if ($opened !== null) {
                    $match[$opened] = $i;
                }
            }
        }
        $bodies = [];
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]->id !== T_FUNCTION) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                if ($tokens[$j]->text === ';') {
                    break;
                }
                if ($tokens[$j]->text === '{' && isset($match[$j])) {
                    $bodies[] = [$j, $match[$j]];
                    break;
                }
                if (isset($match[$j]) && $tokens[$j]->text === '(') {
                    $j = $match[$j];
                }
            }
        }
        return $this->fileCache[$file] = ['tokens' => $tokens, 'match' => $match, 'bodies' => $bodies];
    }

    /**
     * El token del nombre de la llamada `->metodo(` o `::metodo(` número $occurrence de esa línea.
     *
     * @param string $file
     * @param int $line
     * @param string $method En minúsculas.
     * @param int $occurrence
     * @return int|null
     */
    private function findCall(string $file, int $line, string $method, int $occurrence): ?int
    {
        $tokens = $this->fileData($file)['tokens'];
        $found = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->line > $line) {
                break;
            }
            if ($token->line !== $line || $token->id !== T_STRING || strtolower($token->text) !== $method) {
                continue;
            }
            $before = $this->previousSignificant($tokens, $i);
            $after = $this->nextSignificant($tokens, $i);
            if ($before !== null && in_array($tokens[$before]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true) && $after !== null && $tokens[$after]->text === '(') {
                $found[] = $i;
            }
        }
        //Si la aparición no casa, ninguna: tomar otra de la línea daría el SQL de otra llamada.
        return $found[$occurrence] ?? null;
    }

    /**
     * Si la llamada de $call es sobre un getModel() (en la cadena, o en una variable asignada con él): el mapper (null si no
     * se sabe de cuál es); si no, false.
     *
     * @param string $file
     * @param int $call
     * @return array{mapper:?string}|false
     */
    private function modelOwner(string $file, int $call): array|false
    {
        $data = $this->fileData($file);
        $tokens = $data['tokens'];
        $arrow = $this->previousSignificant($tokens, $call);
        $before = $arrow !== null ? $this->previousSignificant($tokens, $arrow) : null;
        if ($before === null) {
            return false;
        }
        if ($tokens[$before]->text === ')') {
            return $this->getModelAt($file, $before);
        }
        if ($tokens[$before]->id !== T_VARIABLE || $tokens[$before]->text === '$this') {
            return false;
        }
        $assignment = $this->lastAssignment($data, $before);
        if ($assignment === null) {
            return false;
        }
        $last = $this->previousSignificant($tokens, $assignment[1]);
        return $last !== null && $tokens[$last]->text === ')' ? $this->getModelAt($file, $last) : false;
    }

    /**
     * Si el `)` de $close cierra un `getModel()`: el receptor de esa arista.
     *
     * @param string $file
     * @param int $close
     * @return array{mapper:?string}|false
     */
    private function getModelAt(string $file, int $close): array|false
    {
        $data = $this->fileData($file);
        $tokens = $data['tokens'];
        $open = array_search($close, $data['match'], true);
        $name = is_int($open) ? $this->previousSignificant($tokens, $open) : null;
        if ($name === null || strtolower($tokens[$name]->text) !== 'getmodel') {
            return false;
        }
        foreach ($this->edgesAt[$file . ':' . $tokens[$name]->line] ?? [] as $index) {
            $edge = $this->graph->edges()[$index];
            if (strtolower((string) ($edge['method'] ?? '')) !== 'getmodel') {
                continue;
            }
            $receiver = is_string($edge['receiverClass'] ?? null) ? $edge['receiverClass'] : null;
            if ($receiver === null && str_starts_with(strtolower((string) ($edge['written'] ?? '')), 'parent::')) {
                $receiver = $this->ownerOf((string) $edge['from']);
            }
            return ['mapper' => $receiver !== null && $this->descendsFrom($receiver, self::MAPPER_BASES) ? $receiver : null];
        }
        return ['mapper' => null];
    }

    /**
     * La clase de `$variable` si su última asignación es `new static(…)` o `new self(…)`: la dueña de quien llama.
     *
     * @param string $file
     * @param int $call
     * @param string $caller
     * @return string|null
     */
    private function newSelfReceiver(string $file, int $call, string $caller): ?string
    {
        $data = $this->fileData($file);
        $tokens = $data['tokens'];
        $arrow = $this->previousSignificant($tokens, $call);
        $variable = $arrow !== null ? $this->previousSignificant($tokens, $arrow) : null;
        if ($variable === null || $tokens[$variable]->id !== T_VARIABLE || $tokens[$variable]->text === '$this') {
            return null;
        }
        $assignment = $this->lastAssignment($data, $variable);
        $new = $assignment !== null ? $this->nextSignificant($tokens, $assignment[0] - 1) : null;
        $class = $new !== null && $tokens[$new]->id === T_NEW ? $this->nextSignificant($tokens, $new) : null;
        return $class !== null && in_array(strtolower($tokens[$class]->text), ['static', 'self'], true) ? $this->ownerOf($caller) : null;
    }

    /**
     * La tabla de `…->getTable()`: la del receptor de esa arista o, si va tras un getModel(), la del mapper.
     *
     * @param string $file
     * @param int[] $part
     * @return string|null
     */
    private function getTableOf(string $file, array $part): ?string
    {
        $tokens = $this->fileData($file)['tokens'];
        $count = count($part);
        if ($count < 5 || strtolower($tokens[$part[$count - 3]]->text) !== 'gettable' || $tokens[$part[$count - 4]]->id !== T_OBJECT_OPERATOR || $tokens[$part[$count - 2]]->text !== '(') {
            return null;
        }
        $before = $part[$count - 5];
        if ($tokens[$before]->text === ')') {
            $model = $this->getModelAt($file, $before);
            if (is_array($model)) {
                return $model['mapper'] !== null ? $this->tableOf($model['mapper']) : null;
            }
        }
        foreach ($this->edgesAt[$file . ':' . $tokens[$part[$count - 3]]->line] ?? [] as $index) {
            $edge = $this->graph->edges()[$index];
            if (strtolower((string) ($edge['method'] ?? '')) === 'gettable' && is_string($edge['receiverClass'] ?? null)) {
                return $this->tableOf($edge['receiverClass']);
            }
        }
        return null;
    }

    /**
     * La tabla de un ActiveRecord por el `$variable->setTable(...)` anterior en la misma función.
     *
     * @param string $file
     * @param int $call
     * @param string $caller
     * @return array{table:?string,why:string}
     */
    private function setTableOf(string $file, int $call, string $caller): array
    {
        $data = $this->fileData($file);
        $tokens = $data['tokens'];
        $arrow = $this->previousSignificant($tokens, $call);
        $variable = $arrow !== null ? $this->previousSignificant($tokens, $arrow) : null;
        if ($variable === null || $tokens[$variable]->id !== T_VARIABLE) {
            return ['table' => null, 'why' => 'el objeto no es una variable: no se busca su setTable()'];
        }
        $body = $this->bodyOf($data, $variable);
        for ($i = $variable - 1; $i > $body[0]; $i--) {
            if ($tokens[$i]->id !== T_VARIABLE || $tokens[$i]->text !== $tokens[$variable]->text) {
                continue;
            }
            $op = $this->nextSignificant($tokens, $i);
            $name = $op !== null ? $this->nextSignificant($tokens, $op) : null;
            $open = $name !== null ? $this->nextSignificant($tokens, $name) : null;
            if ($op === null || $name === null || $open === null || $tokens[$op]->id !== T_OBJECT_OPERATOR || strtolower($tokens[$name]->text) !== 'settable' || !isset($data['match'][$open])) {
                continue;
            }
            $head = $this->headOf($file, $open + 1, $this->argumentEnd($data, $open), $caller, 0);
            $line = $tokens[$name]->line;
            if ($head['complete'] && preg_match('/^`?([A-Za-z0-9_$]+)`?$/', trim($head['text']), $match) === 1) {
                return ['table' => $match[1], 'why' => "setTable() en la línea {$line}"];
            }
            return ['table' => null, 'why' => "el argumento de setTable() de la línea {$line} no se resuelve" . ($head['reason'] !== null ? ': ' . $head['reason'] : '')];
        }
        return ['table' => null, 'why' => 'no hay setTable() antes en la misma función'];
    }

    /**
     * El cuerpo de la función más interna que contiene $position (o todo el archivo).
     *
     * @param array{tokens:\PhpToken[],match:array<int,int>,bodies:array<int,array{0:int,1:int}>} $data
     * @param int $position
     * @param int|null $inside Solo cuerpos que empiezan antes de este (para salir a la función que envuelve).
     * @return array{0:int,1:int}
     */
    private function bodyOf(array $data, int $position, ?int $inside = null): array
    {
        $best = [-1, count($data['tokens'])];
        foreach ($data['bodies'] as $body) {
            if ($body[0] < $position && $position <= $body[1] && $body[0] > $best[0] && ($inside === null || $body[0] < $inside)) {
                $best = $body;
            }
        }
        return $best;
    }

    /**
     * La última asignación `$variable = …;` antes de $position, en su función o en las que la envuelven: [inicio, fin) del
     * valor asignado.
     *
     * @param array{tokens:\PhpToken[],match:array<int,int>,bodies:array<int,array{0:int,1:int}>} $data
     * @param int $position
     * @return array{0:int,1:int}|null
     */
    private function lastAssignment(array $data, int $position): ?array
    {
        $tokens = $data['tokens'];
        $name = $tokens[$position]->text;
        $inside = null;
        for ($level = 0; $level < self::MAX_DEPTH; $level++) {
            $body = $this->bodyOf($data, $position, $inside);
            for ($i = $position - 1; $i > $body[0]; $i--) {
                if ($tokens[$i]->id !== T_VARIABLE || $tokens[$i]->text !== $name) {
                    continue;
                }
                $equals = $this->nextSignificant($tokens, $i);
                if ($equals !== null && $tokens[$equals]->text === '=') {
                    return [$equals + 1, $this->statementEnd($data, $equals + 1)];
                }
            }
            if ($body[0] < 0) {
                return null;
            }
            $inside = $body[0];
        }
        return null;
    }

    /**
     * Donde acaba una expresión que empieza en $start: el `;`, la `,` o el cierre que no abrió ella.
     *
     * @param array{tokens:\PhpToken[],match:array<int,int>,bodies:array<int,array{0:int,1:int}>} $data
     * @param int $start
     * @return int
     */
    private function statementEnd(array $data, int $start): int
    {
        $count = count($data['tokens']);
        for ($i = $start; $i < $count; $i++) {
            if (isset($data['match'][$i])) {
                $i = $data['match'][$i];
                continue;
            }
            $text = $data['tokens'][$i]->text;
            if ($text === ';' || $text === ',' || $text === ')' || $text === ']' || $text === '}') {
                return $i;
            }
        }
        return $count;
    }

    /**
     * El fin del primer argumento de la llamada cuyo `(` es $open.
     *
     * @param array{tokens:\PhpToken[],match:array<int,int>,bodies:array<int,array{0:int,1:int}>} $data
     * @param int $open
     * @return int
     */
    private function argumentEnd(array $data, int $open): int
    {
        return min($this->statementEnd($data, $open + 1), $data['match'][$open] ?? count($data['tokens']));
    }

    //──── El SQL ───────────────────────────────────────────────────────────────────────────────────

    /**
     * El comienzo del texto de la expresión [$start, $end): los trozos se resuelven en orden hasta el primero que no;
     * `complete` dice si se resolvió entera.
     *
     * @param string $file
     * @param int $start
     * @param int $end
     * @param string $caller
     * @param int $depth
     * @return array{text:string,complete:bool,reason:?string}
     */
    private function headOf(string $file, int $start, int $end, string $caller, int $depth): array
    {
        $data = $this->fileData($file);
        $tokens = $data['tokens'];
        if ($depth > self::MAX_DEPTH) {
            return ['text' => '', 'complete' => false, 'reason' => 'demasiadas indirecciones'];
        }
        $parts = [];
        $current = [];
        for ($i = $start; $i < $end; $i++) {
            if ($tokens[$i]->isIgnorable()) {
                continue;
            }
            if ($tokens[$i]->text === '.') {
                $parts[] = $current;
                $current = [];
                continue;
            }
            $current[] = $i;
            if (isset($data['match'][$i]) && $data['match'][$i] < $end) {
                $current[] = $data['match'][$i];
                $i = $data['match'][$i];
            }
        }
        $parts[] = $current;
        $text = '';
        foreach ($parts as $part) {
            if ($part === []) {
                return ['text' => $text, 'complete' => false, 'reason' => 'expresión vacía'];
            }
            $piece = $this->pieceOf($file, $part, $caller, $depth);
            $text .= $piece['text'];
            if (!$piece['complete']) {
                return ['text' => $text, 'complete' => false, 'reason' => $piece['reason']];
            }
        }
        return ['text' => $text, 'complete' => true, 'reason' => null];
    }

    /**
     * Un trozo de una concatenación (sus tokens significativos; un bloque emparejado va como apertura y cierre).
     *
     * @param string $file
     * @param int[] $part
     * @param string $caller
     * @param int $depth
     * @return array{text:string,complete:bool,reason:?string}
     */
    private function pieceOf(string $file, array $part, string $caller, int $depth): array
    {
        $data = $this->fileData($file);
        $tokens = $data['tokens'];
        $first = $part[0];
        $last = (int) end($part);
        $written = trim(implode('', array_map(fn(int $i): string => $tokens[$i]->text, $part)));
        if (count($part) === 1 && $tokens[$first]->id === T_CONSTANT_ENCAPSED_STRING) {
            return ['text' => self::unquote($tokens[$first]->text), 'complete' => true, 'reason' => null];
        }
        if (count($part) === 2 && ($tokens[$first]->text === '"' || $tokens[$first]->id === T_START_HEREDOC) && ($data['match'][$first] ?? null) === $last) {
            return $this->interpolated($file, $first + 1, $last, $caller, $depth);
        }
        if (count($part) === 2 && $tokens[$first]->text === '(' && ($data['match'][$first] ?? null) === $last) {
            return $this->headOf($file, $first + 1, $last, $caller, $depth + 1);
        }
        if (count($part) === 1 && $tokens[$first]->id === T_VARIABLE && $tokens[$first]->text !== '$this') {
            $assignment = $this->lastAssignment($data, $first);
            if ($assignment === null) {
                return ['text' => '', 'complete' => false, 'reason' => "{$written} sin asignación en la función"];
            }
            return $this->headOf($file, $assignment[0], $assignment[1], $caller, $depth + 1);
        }
        if (count($part) === 3 && $tokens[$first]->text === '$this' && $tokens[$part[1]]->id === T_OBJECT_OPERATOR && $tokens[$part[2]]->text === 'table') {
            $owner = $this->ownerOf($caller);
            $table = $owner !== null && $this->descendsFrom($owner, self::MAPPER_BASES) ? $this->tableOf($owner) : null;
            if ($table !== null) {
                return ['text' => $table, 'complete' => true, 'reason' => null];
            }
        }
        $table = $this->getTableOf($file, $part);
        if ($table !== null) {
            return ['text' => $table, 'complete' => true, 'reason' => null];
        }
        if ($this->tokenIndex()->file($file) === null) {
            return ['text' => '', 'complete' => false, 'reason' => "{$written} no se evalúa (el archivo no está en el índice de tokens)"];
        }
        $value = Expression::evaluate($this->tokenIndex(), $file, $first, $last + 1);
        if ($value['resolved'] && is_scalar($value['value'])) {
            return ['text' => (string) $value['value'], 'complete' => true, 'reason' => null];
        }
        return ['text' => '', 'complete' => false, 'reason' => $written . ': ' . ($value['reason'] ?? 'no se resuelve')];
    }

    /**
     * El texto de una cadena interpolada o de un heredoc, con sus variables resueltas hasta la primera que no.
     *
     * @param string $file
     * @param int $start
     * @param int $end
     * @param string $caller
     * @param int $depth
     * @return array{text:string,complete:bool,reason:?string}
     */
    private function interpolated(string $file, int $start, int $end, string $caller, int $depth): array
    {
        $data = $this->fileData($file);
        $tokens = $data['tokens'];
        $text = '';
        for ($i = $start; $i < $end; $i++) {
            $token = $tokens[$i];
            if ($token->id === T_ENCAPSED_AND_WHITESPACE) {
                $text .= str_replace(SymbolIndex::TEXT_MARK, '', $token->text);
                continue;
            }
            $piece = null;
            if ($token->id === T_CURLY_OPEN && isset($data['match'][$i])) {
                $piece = $this->headOf($file, $i + 1, $data['match'][$i], $caller, $depth + 1);
                $i = $data['match'][$i];
            } elseif ($token->id === T_VARIABLE) {
                $next = $tokens[$i + 1] ?? null;
                $last = $i;
                if ($next !== null && $next->id === T_OBJECT_OPERATOR && isset($tokens[$i + 2]) && $tokens[$i + 2]->id === T_STRING) {
                    $last = $i + 2;
                } elseif ($next !== null && $next->text === '[') {
                    $last = $i + 1;
                    while ($last < $end && $tokens[$last]->text !== ']') {
                        $last++;
                    }
                }
                $piece = $this->pieceOf($file, range($i, $last), $caller, $depth + 1);
                $i = $last;
            }
            if ($piece === null) {
                return ['text' => $text, 'complete' => false, 'reason' => 'una interpolación que no se evalúa: ' . $token->text];
            }
            $text .= $piece['text'];
            if (!$piece['complete']) {
                return ['text' => $text, 'complete' => false, 'reason' => $piece['reason']];
            }
        }
        return ['text' => $text, 'complete' => true, 'reason' => null];
    }

    /**
     * El texto de las cadenas literales del tramo (para reconocer un SQL de escritura cuyo comienzo no se resuelve).
     *
     * @param \PhpToken[] $tokens
     * @param int $start
     * @param int $end
     * @return string
     */
    private function rawStrings(array $tokens, int $start, int $end): string
    {
        $text = '';
        for ($i = $start; $i < $end; $i++) {
            if ($tokens[$i]->id === T_CONSTANT_ENCAPSED_STRING) {
                $text .= ' ' . self::unquote($tokens[$i]->text);
            } elseif ($tokens[$i]->id === T_ENCAPSED_AND_WHITESPACE) {
                $text .= ' ' . str_replace(SymbolIndex::TEXT_MARK, '', $tokens[$i]->text);
            }
        }
        return $text;
    }

    /**
     * La operación y la tabla del comienzo de un SQL; null si no es de escritura (o no se sabe todavía).
     *
     * @param string $sql
     * @param bool $complete Si el texto es el SQL entero (si no, la tabla puede seguir en lo que falta).
     * @return array{operation:string,table:?string,why:string}|null
     */
    public static function parseHead(string $sql, bool $complete): ?array
    {
        $sql = (string) preg_replace('#^(?:\s+|/\*.*?\*/|--[^\n]*(?:\n|$)|\#[^\n]*(?:\n|$))+#s', '', $sql);
        $heads = [
            '/^(INSERT|REPLACE)\b(?:\s+(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\b)*\s+(?:INTO\s+)?/i',
            '/^(UPDATE)\b(?:\s+(?:LOW_PRIORITY|IGNORE)\b)*\s+/i',
            '/^(DELETE)\b(?:\s+(?:LOW_PRIORITY|QUICK|IGNORE)\b)*\s+FROM\s+/i',
            '/^(TRUNCATE)\b(?:\s+TABLE\b)?\s+/i',
        ];
        foreach ($heads as $pattern) {
            if (preg_match($pattern, $sql, $head) !== 1) {
                continue;
            }
            $operation = strtolower($head[1]);
            $rest = mb_substr($sql, mb_strlen($head[0]));
            if (preg_match('/^(`?)([A-Za-z0-9_$]+)\1(?:\.(`?)([A-Za-z0-9_$]+)\3)?(?=[\s(,;]|$)/', $rest, $name) === 1) {
                $closed = $name[1] === '`' || mb_strlen($rest) > mb_strlen($name[0]) || $complete;
                if ($closed) {
                    return ['operation' => $operation, 'table' => ($name[4] ?? '') !== '' ? $name[4] : $name[2], 'why' => ''];
                }
            }
            return ['operation' => $operation, 'table' => null, 'why' => 'la tabla sigue en un trozo que no se resuelve'];
        }
        //`DELETE s FROM tabla s …`: borra solo de la tabla con ese alias.
        if (preg_match('/^DELETE\s+(\w+)\s+FROM\s+`?([A-Za-z0-9_$]+)`?\s+(?:AS\s+)?`?\1`?(?=[\s;]|$)/i', $sql, $alias) === 1) {
            return ['operation' => 'delete', 'table' => $alias[2], 'why' => ''];
        }
        if (preg_match('/^DELETE\s+[\w`.]+(?:\s*,\s*[\w`.]+)*\s+FROM\b/i', $sql) === 1) {
            return ['operation' => 'delete', 'table' => null, 'why' => 'DELETE de varias tablas o con alias'];
        }
        return null;
    }

    /**
     * @param string $keyword
     * @return string
     */
    private static function operationOf(string $keyword): string
    {
        $word = strtolower((string) strtok(trim($keyword), " \t\r\n"));
        return in_array($word, ['insert', 'replace', 'update', 'delete', 'truncate'], true) ? $word : 'write';
    }

    /**
     * @param string $literal
     * @return string
     */
    private static function unquote(string $literal): string
    {
        $quote = $literal[0] ?? '';
        $inner = mb_substr($literal, 1, -1);
        return $quote === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $inner) : stripcslashes($inner);
    }

    /**
     * @param string $sql
     * @return string
     */
    private static function excerpt(string $sql): string
    {
        $sql = trim((string) preg_replace('/\s+/', ' ', $sql));
        return mb_strlen($sql) > 80 ? mb_substr($sql, 0, 80) . '…' : $sql;
    }

    /**
     * @param string $at `archivo:línea`
     * @return array{0:string,1:int}
     */
    private static function splitAt(string $at): array
    {
        $colon = (int) strrpos($at, ':');
        return [substr($at, 0, $colon), (int) substr($at, $colon + 1)];
    }

    /**
     * El índice de tokens para Expression: el dado o el de src/.
     *
     * @return TokenIndex
     */
    private function tokenIndex(): TokenIndex
    {
        return $this->tokens ?? TokenIndex::get();
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $index
     * @return int|null
     */
    private function nextSignificant(array $tokens, int $index): ?int
    {
        $count = count($tokens);
        for ($i = $index + 1; $i < $count; $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }
        return null;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $index
     * @return int|null
     */
    private function previousSignificant(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }
        return null;
    }
}
