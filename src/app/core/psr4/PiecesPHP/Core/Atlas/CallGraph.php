<?php

/**
 * CallGraph.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * CallGraph - El índice de símbolos de todos los archivos y el grafo de llamadas resuelto (ADR 0091, R2a).
 *
 * Recibe lo que SymbolIndex extrajo de cada archivo y decide a quién llama cada llamada, con su PRECISIÓN:
 *  - «exacta»: el destino se conoce (nombre resuelto por `use` y espacio de nombres; self, static y parent; $this por la
 *    herencia y los traits; una variable cuyo tipo sale de un parámetro tipado, de un `new` en la misma función o de un
 *    `@var`/`@param`; una llamada encadenada por el tipo de retorno, nativo o `@return`, de la anterior si fue exacta);
 *  - «por nombre»: solo se sabe el nombre del método; van sus candidatos (todos los métodos indexados con ese nombre);
 *  - «dinámica»: el destino lo da una variable (`$fn()`, `$obj->$m()`, `new $clase`, `call_user_func($x)`);
 *  - «anotada»: una dinámica cuya marca de llamada nombra destinos que existen (`targets`); si uno no existe, sigue
 *    dinámica y lleva `brokenMark`;
 *  - «nativa»: una función o una clase de PHP (también `from`, `tryFrom` y `cases` de un enum);
 *  - «externa»: el destino está fuera de src/app (vendor u otro sitio) o no se declara en ningún sitio que se vea.
 * Cada arista sobre un objeto de tipo conocido lleva `receiverClass`, también si el método se hereda de fuera de src/app.
 * No carga ninguna clase por un nombre leído: function_exists() y class_exists() van sin autocarga.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class CallGraph
{
    const EXACT = 'exacta';
    const BY_NAME = 'por nombre';
    const DYNAMIC = 'dinámica';
    const NATIVE = 'nativa';
    const EXTERNAL = 'externa';
    const ANNOTATED = 'anotada';

    const PRECISIONS = [self::EXACT, self::BY_NAME, self::DYNAMIC, self::NATIVE, self::EXTERNAL, self::ANNOTATED];

    /**
     * Los métodos que PHP da a todo enum (`cases`) y a los respaldados (`from`, `tryFrom`), con su interfaz.
     */
    const ENUM_METHODS = ['cases' => 'UnitEnum::cases', 'from' => 'BackedEnum::from', 'tryfrom' => 'BackedEnum::tryFrom'];

    /**
     * Cuántos candidatos se copian en una arista «por nombre» (el número total va siempre).
     */
    const CANDIDATES_IN_EDGE = 20;

    /**
     * @var array<string,array<string,mixed>> id => símbolo (con `file`)
     */
    private array $symbols = [];

    /**
     * @var array<string,string> id en minúsculas => id, de los tipos y sus miembros (los nombres de PHP no distinguen
     * mayúsculas)
     */
    private array $lowerIds = [];

    /**
     * @var array<string,string> `\funcion` o `\CONSTANTE` en minúsculas => id: aparte, para que una clase y una función
     * con el mismo nombre no se pisen
     */
    private array $lowerGlobals = [];

    /**
     * @var array<string,array<string,string>> id del tipo => [método en minúsculas => id del método]
     */
    private array $methods = [];

    /**
     * @var array<string,array<string,string>> id del tipo => [propiedad sin $ => id]
     */
    private array $properties = [];

    /**
     * @var array<string,string[]> nombre de método en minúsculas => ids
     */
    private array $methodsByName = [];

    /**
     * @var array<string,string[]> id de un trait => ids de los tipos que lo usan
     */
    private array $traitUsers = [];

    /**
     * @var array<string,string[]> id => los ids de los símbolos que contiene (miembros de un tipo)
     */
    private array $members = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $edges = [];

    /**
     * @var array<string,int[]> destino => aristas
     */
    private array $incoming = [];

    /**
     * @var array<string,int[]> origen => aristas
     */
    private array $outgoing = [];

    /**
     * @var array<string,int[]> método en minúsculas => aristas «por nombre» de ese nombre
     */
    private array $byNameEdges = [];

    /**
     * @var array<int,string> arista => la clase del objeto sobre el que se llamó (para un retorno self, static o $this)
     */
    private array $receivers = [];

    /**
     * @var array<string,int[]> tipo => aristas `new` y llamadas `Clase::` hacia él
     */
    private array $classEdges = [];

    /**
     * @var array<int,array{file:string,line:int,reason:string}>
     */
    private array $unindexed = [];

    /**
     * @param array<string,array{symbols:array<int,array<string,mixed>>,calls:array<int,array<string,mixed>>,unindexed:array<int,array{line:int,reason:string}>}> $files archivo => lo que extrajo SymbolIndex
     */
    public function __construct(array $files)
    {
        foreach ($files as $file => $extracted) {
            foreach ($extracted['symbols'] as $symbol) {
                $symbol['file'] = $file;
                $this->addSymbol($symbol);
            }
            foreach ($extracted['unindexed'] as $item) {
                $this->unindexed[] = ['file' => $file] + $item;
            }
        }
        foreach ($this->symbols as $id => $symbol) {
            if (($symbol['kind'] ?? '') === SymbolIndex::KIND_METHOD) {
                $owner = (string) $symbol['owner'];
                $this->methods[$owner][strtolower((string) $symbol['name'])] = $id;
                $this->methodsByName[strtolower((string) $symbol['name'])][] = $id;
            } elseif (($symbol['kind'] ?? '') === SymbolIndex::KIND_PROPERTY) {
                $this->properties[(string) $symbol['owner']][(string) $symbol['name']] = $id;
            }
            if (isset($symbol['owner'])) {
                $this->members[(string) $symbol['owner']][] = $id;
            }
            foreach ($symbol['traits'] ?? [] as $trait) {
                $this->traitUsers[strtolower((string) $trait)][] = $id;
            }
        }
        foreach ($files as $file => $extracted) {
            //Posición de la llamada en su archivo => su arista: una encadenada mira la de la anterior.
            $local = [];
            foreach ($extracted['calls'] as $position => $call) {
                $after = is_int($call['after'] ?? null) && isset($local[$call['after']]) ? $local[$call['after']] : null;
                $local[$position] = $this->addEdge($file, $call, $after);
            }
        }
    }

    //──── Consultas ────────────────────────────────────────────────────────────────────────────────

    /**
     * Un símbolo por su id (sin distinguir mayúsculas en los nombres de PHP), o null.
     *
     * @param string $id
     * @return array<string,mixed>|null
     */
    public function symbol(string $id): ?array
    {
        $id = $this->canonicalId($id);
        return $id !== null ? $this->symbols[$id] : null;
    }

    /**
     * El id tal como se indexó, o null.
     *
     * @param string $id
     * @return string|null
     */
    public function canonicalId(string $id): ?string
    {
        $id = trim($id);
        if (isset($this->symbols[$id])) {
            return $id;
        }
        $key = strtolower(ltrim($id, '\\'));
        return $this->lowerIds[$key] ?? $this->lowerGlobals['\\' . $key] ?? null;
    }

    /**
     * El id de un tipo (clase, interfaz, trait o enum) por su nombre, o null si src/app no lo declara.
     *
     * @param string $class
     * @return string|null
     */
    public function typeId(string $class): ?string
    {
        $id = $this->lowerIds[strtolower(ltrim(trim($class), '\\'))] ?? null;
        return $id !== null && in_array($this->symbols[$id]['kind'] ?? '', SymbolIndex::TYPE_KINDS, true) ? $id : null;
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public function symbols(): array
    {
        return $this->symbols;
    }

    /**
     * Los miembros de un tipo (métodos, propiedades, constantes y casos).
     *
     * @param string $id
     * @return string[]
     */
    public function membersOf(string $id): array
    {
        return $this->members[$id] ?? [];
    }

    /**
     * Las aristas que llegan a un símbolo: las exactas y, si es un método, las «por nombre» que lo tienen de candidato.
     *
     * @param string $id
     * @return array<int,array<string,mixed>>
     */
    public function callers(string $id): array
    {
        $edges = array_map(fn(int $edge): array => $this->edges[$edge], $this->incoming[$id] ?? []);
        $symbol = $this->symbols[$id] ?? null;
        if ($symbol !== null && ($symbol['kind'] ?? '') === SymbolIndex::KIND_METHOD) {
            foreach ($this->byNameEdges[strtolower((string) $symbol['name'])] ?? [] as $edge) {
                $edges[] = $this->edges[$edge];
            }
        }
        return $edges;
    }

    /**
     * Las aristas que salen de un símbolo (sus llamadas directas; las de sus closures salen de la closure).
     *
     * @param string $id
     * @return array<int,array<string,mixed>>
     */
    public function callees(string $id): array
    {
        return array_map(fn(int $edge): array => $this->edges[$edge], $this->outgoing[$id] ?? []);
    }

    /**
     * Los `new` y las llamadas `Clase::metodo(` hacia un tipo.
     *
     * @param string $id
     * @return array<int,array<string,mixed>>
     */
    public function classEdges(string $id): array
    {
        return array_map(fn(int $edge): array => $this->edges[$edge], $this->classEdges[strtolower($id)] ?? []);
    }

    /**
     * Los tipos que extienden o implementan uno.
     *
     * @param string $id
     * @return array{extends:string[],implements:string[],usesTrait:string[]}
     */
    public function subtypes(string $id): array
    {
        $lower = strtolower($id);
        $extends = [];
        $implements = [];
        foreach ($this->symbols as $symbolId => $symbol) {
            if (!in_array($symbol['kind'] ?? '', SymbolIndex::TYPE_KINDS, true)) {
                continue;
            }
            if (strtolower((string) ($symbol['extends'] ?? '')) === $lower) {
                $extends[] = $symbolId;
            }
            foreach ($symbol['implements'] ?? [] as $interface) {
                if (strtolower((string) $interface) === $lower) {
                    $implements[] = $symbolId;
                }
            }
        }
        return ['extends' => $extends, 'implements' => $implements, 'usesTrait' => $this->traitUsers[$lower] ?? []];
    }

    /**
     * Todas las aristas.
     *
     * @return array<int,array<string,mixed>>
     */
    public function edges(): array
    {
        return $this->edges;
    }

    /**
     * Lo que no se pudo indexar, con su motivo.
     *
     * @return array<int,array{file:string,line:int,reason:string}>
     */
    public function unindexed(): array
    {
        return $this->unindexed;
    }

    /**
     * Cuántos símbolos por tipo de entidad, y cuántas llamadas por precisión.
     *
     * @return array{symbols:array<string,int>,calls:array<string,int>}
     */
    public function coverage(): array
    {
        $symbols = [];
        foreach ($this->symbols as $symbol) {
            $kind = (string) ($symbol['kind'] ?? '');
            $symbols[$kind] = ($symbols[$kind] ?? 0) + 1;
        }
        ksort($symbols);
        $calls = array_fill_keys(self::PRECISIONS, 0);
        foreach ($this->edges as $edge) {
            $calls[(string) $edge['precision']]++;
        }
        return ['symbols' => $symbols, 'calls' => ['total' => count($this->edges)] + $calls];
    }

    /**
     * El método que se ejecuta al llamar $method sobre $class: el suyo, el de sus traits (con sus alias) o el de sus
     * ancestros. Si la cadena sale de src/app antes de encontrarlo, $external dice a qué clase.
     *
     * @param string $class
     * @param string $method
     * @param string|null $external
     * @return string|null
     */
    public function findMethod(string $class, string $method, ?string &$external = null): ?string
    {
        $seen = [];
        $lower = strtolower($method);
        $current = $this->typeId($class);
        if ($current === null) {
            $external = ltrim($class, '\\');
            return null;
        }
        $queue = [$current];
        while ($queue !== []) {
            $type = array_shift($queue);
            if (isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            if (isset($this->methods[$type][$lower])) {
                return $this->methods[$type][$lower];
            }
            $symbol = $this->symbols[$type];
            foreach ($symbol['traitRules'] ?? [] as $rule) {
                //`Trait::metodo as alias`, `metodo as protected alias`
                if (preg_match('/^(?:([\w\\\\]+)::)?(\w+)\s+as\s+(?:(?:public|protected|private)\s+)?(\w+)$/i', (string) $rule, $match) === 1 && strtolower($match[3]) === $lower) {
                    foreach ($symbol['traits'] ?? [] as $trait) {
                        if ($match[1] === '' || str_ends_with(strtolower((string) $trait), strtolower(ltrim($match[1], '\\')))) {
                            $found = $this->findMethod((string) $trait, $match[2]);
                            if ($found !== null) {
                                return $found;
                            }
                        }
                    }
                }
            }
            foreach ($symbol['traits'] ?? [] as $trait) {
                $traitId = $this->typeId((string) $trait);
                if ($traitId !== null) {
                    $queue[] = $traitId;
                } else {
                    $external ??= (string) $trait;
                }
            }
            $parents = ($symbol['kind'] ?? '') === SymbolIndex::KIND_INTERFACE ? ($symbol['implements'] ?? []) : array_filter([$symbol['extends'] ?? null]);
            foreach ($parents as $parent) {
                $parentId = $this->typeId((string) $parent);
                if ($parentId !== null) {
                    $queue[] = $parentId;
                } else {
                    $external ??= (string) $parent;
                }
            }
        }
        return null;
    }

    /**
     * La propiedad $name vista desde $class (la suya, la de sus traits o la de sus ancestros).
     *
     * @param string $class
     * @param string $name
     * @return array<string,mixed>|null
     */
    public function findProperty(string $class, string $name): ?array
    {
        $current = $this->typeId($class);
        $seen = [];
        while ($current !== null && !isset($seen[$current])) {
            $seen[$current] = true;
            if (isset($this->properties[$current][$name])) {
                return $this->symbols[$this->properties[$current][$name]];
            }
            foreach ($this->symbols[$current]['traits'] ?? [] as $trait) {
                $traitId = $this->typeId((string) $trait);
                if ($traitId !== null && isset($this->properties[$traitId][$name])) {
                    return $this->symbols[$this->properties[$traitId][$name]];
                }
            }
            $parent = $this->symbols[$current]['extends'] ?? null;
            $current = is_string($parent) ? $this->typeId($parent) : null;
        }
        return null;
    }

    /**
     * Los métodos indexados con ese nombre.
     *
     * @param string $method
     * @return string[]
     */
    public function methodsNamed(string $method): array
    {
        return $this->methodsByName[strtolower($method)] ?? [];
    }

    //──── Construcción ─────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $symbol
     * @return void
     */
    private function addSymbol(array $symbol): void
    {
        $id = (string) $symbol['id'];
        if (isset($this->symbols[$id])) {
            //Dos declaraciones con el mismo id (una función condicional repetida, dos clases iguales en archivos distintos).
            $symbol['id'] = $id . '@' . $symbol['file'] . ':' . $symbol['line'];
            $id = (string) $symbol['id'];
            $symbol['duplicateOf'] = (string) explode('@', $id)[0];
        }
        $this->symbols[$id] = $symbol;
        if (str_starts_with($id, '\\')) {
            $this->lowerGlobals[strtolower($id)] ??= $id;
        } else {
            $this->lowerIds[strtolower($id)] ??= $id;
        }
    }

    /**
     * @param string $file
     * @param array<string,mixed> $call
     * @param int|null $after La posición de la arista de la llamada de la que sale una encadenada.
     * @return int La posición de la arista.
     */
    private function addEdge(string $file, array $call, ?int $after = null): int
    {
        $receiver = null;
        $instantiated = null;
        $edge = [
            'from' => (string) $call['from'],
            'to' => null,
            'precision' => self::DYNAMIC,
            'at' => $file . ':' . $call['line'],
            'written' => (string) ($call['written'] ?? $call['form'] ?? ''),
            'kind' => (string) $call['kind'],
        ];
        if (!empty($call['callable'])) {
            $edge['callable'] = true;
        }
        $kind = (string) $call['kind'];
        if ($kind === 'dynamic') {
            $edge['reason'] = 'el destino lo da una variable o una expresión';
            $edge = $this->annotate($edge, $call);
        } elseif ($kind === 'new') {
            $edge = $this->resolveNew($edge, $call);
            if ($edge['precision'] === self::DYNAMIC) {
                $edge = $this->annotate($edge, $call);
                $instantiated = $this->annotatedClasses($edge);
                if ($instantiated !== []) {
                    $edge['class'] = $instantiated[0];
                }
            }
        } elseif ($kind === 'chain') {
            $receiver = $this->returnClassOf($after);
            $edge = $receiver !== null ? $this->resolveOnClass($edge, $call, $receiver) : $this->byName($edge, (string) ($call['method'] ?? ''), 'el objeto sale de una llamada encadenada sin tipo de retorno de clase conocido');
        } elseif ($kind === 'function') {
            $edge = $this->resolveFunction($edge, $call);
        } elseif ($kind === 'static' || $kind === 'this') {
            $receiver = empty($call['parent']) && is_string($call['class'] ?? null) ? $call['class'] : null;
            $edge = $this->resolveOnClass($edge, $call, isset($call['class']) && is_string($call['class']) ? $call['class'] : null);
        } elseif ($kind === 'this-property') {
            $property = is_string($call['class'] ?? null) ? $this->findProperty($call['class'], (string) $call['property']) : null;
            $receiver = is_array($property) && is_string($property['classType'] ?? null) ? $property['classType'] : null;
            $edge = $receiver !== null ? $this->resolveOnClass($edge, $call, $receiver) : $this->byName($edge, (string) $call['method'], 'la propiedad no tiene un tipo de clase declarado');
        } elseif ($kind === 'variable') {
            $receiver = is_string($call['type'] ?? null) ? $call['type'] : null;
            $edge = $receiver !== null ? $this->resolveOnClass($edge, $call, $receiver) : $this->byName($edge, (string) $call['method'], 'el tipo de la variable no se conoce');
        } else {
            $edge = $this->byName($edge, (string) ($call['method'] ?? ''), 'el objeto sale de una expresión encadenada');
        }
        $index = count($this->edges);
        if ($receiver !== null) {
            //El tipo del objeto, aunque el método sea heredado de fuera: el save() de un mapper dice de qué mapper es.
            $edge['receiverClass'] = $this->typeId($receiver) ?? ltrim($receiver, '\\');
        }
        $this->edges[] = $edge;
        if ($receiver !== null) {
            $this->receivers[$index] = $receiver;
        }
        $this->outgoing[$edge['from']][] = $index;
        foreach (is_array($edge['targets'] ?? null) ? $edge['targets'] : [$edge['to']] as $target) {
            if (is_string($target)) {
                $this->incoming[$target][] = $index;
            }
        }
        if ($edge['precision'] === self::BY_NAME && isset($edge['method'])) {
            $this->byNameEdges[strtolower((string) $edge['method'])][] = $index;
        }
        foreach ($instantiated ?? [$edge['class'] ?? null] as $class) {
            if (is_string($class)) {
                $this->classEdges[strtolower($class)][] = $index;
            }
        }
        return $index;
    }

    /**
     * El destino de un valor de una marca de llamada: `\Clase::metodo` (también heredado), `\funcion` o `\Clase`; null si
     * src/app no lo declara.
     *
     * @param string $value
     * @return string|null
     */
    public function resolveMarkTarget(string $value): ?string
    {
        $value = trim($value);
        if (!str_starts_with($value, '\\')) {
            return null;
        }
        if (str_contains($value, '::')) {
            [$class, $method] = explode('::', $value, 2);
            return $this->typeId($class) !== null ? $this->findMethod($class, $method) : null;
        }
        $function = $this->lowerGlobals[strtolower($value)] ?? null;
        if ($function !== null && ($this->symbols[$function]['kind'] ?? '') === SymbolIndex::KIND_FUNCTION) {
            return $function;
        }
        return $this->typeId($value);
    }

    /**
     * Una arista dinámica con marca de llamada: «anotada» si todos sus destinos existen; si no, sigue dinámica y lo dice.
     *
     * @param array<string,mixed> $edge
     * @param array<string,mixed> $call
     * @return array<string,mixed>
     */
    private function annotate(array $edge, array $call): array
    {
        $values = is_array($call['annotated'] ?? null) ? array_map('strval', $call['annotated']) : [];
        if ($values === []) {
            return $edge;
        }
        $targets = array_map(fn(string $value): ?string => $this->resolveMarkTarget($value), $values);
        $broken = array_values(array_filter($values, fn(string $value, int $position): bool => $targets[$position] === null, \ARRAY_FILTER_USE_BOTH));
        if ($broken !== []) {
            $edge['brokenMark'] = $broken;
            return $edge;
        }
        $targets = array_values(array_unique(array_filter($targets, 'is_string')));
        $edge['precision'] = self::ANNOTATED;
        $edge['to'] = $targets[0];
        $edge['targets'] = $targets;
        $edge['reason'] = 'anotada con una marca de llamada';
        return $edge;
    }

    /**
     * La clase del objeto que devuelve una arista exacta o anotada: su tipo de retorno de clase o, si es self, static o
     * $this, la clase sobre la que se llamó (la del receptor, no la que declara el método). Null si no se sabe.
     *
     * @param int|null $index
     * @return string|null
     */
    private function returnClassOf(?int $index): ?string
    {
        $position = $index ?? -1;
        $edge = $this->edges[$position] ?? null;
        if ($edge === null || !in_array($edge['precision'] ?? null, [self::EXACT, self::ANNOTATED], true) || !is_string($edge['to'] ?? null)) {
            return null;
        }
        $symbol = $this->symbols[$edge['to']] ?? null;
        if ($symbol === null || !in_array($symbol['kind'] ?? '', [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION], true)) {
            return null;
        }
        if (!empty($symbol['returnLate'])) {
            return $this->receivers[$position] ?? null;
        }
        return is_string($symbol['returnClass'] ?? null) ? $symbol['returnClass'] : null;
    }

    /**
     * Las clases que instancia un `new` anotado: las de sus destinos (una clase, o la dueña de un método).
     *
     * @param array<string,mixed> $edge
     * @return string[]
     */
    private function annotatedClasses(array $edge): array
    {
        $classes = [];
        foreach (is_array($edge['targets'] ?? null) ? $edge['targets'] : [] as $target) {
            $symbol = is_string($target) ? ($this->symbols[$target] ?? null) : null;
            if ($symbol !== null && in_array($symbol['kind'] ?? '', SymbolIndex::TYPE_KINDS, true)) {
                $classes[] = (string) $target;
            } elseif ($symbol !== null && is_string($symbol['owner'] ?? null)) {
                $classes[] = $symbol['owner'];
            }
        }
        return array_values(array_unique($classes));
    }

    /**
     * @param array<string,mixed> $edge
     * @param array<string,mixed> $call
     * @return array<string,mixed>
     */
    private function resolveNew(array $edge, array $call): array
    {
        $class = is_string($call['class'] ?? null) ? $call['class'] : null;
        if ($class === null) {
            $edge['reason'] = 'la clase de `new` sale de static, de un trait o de una expresión';
            return $edge;
        }
        $id = $this->typeId($class);
        $edge['class'] = $id ?? $class;
        if ($id !== null) {
            $external = null;
            $constructor = $this->findMethod($id, '__construct', $external);
            $edge['to'] = $constructor ?? $id;
            $edge['precision'] = !empty($call['late']) ? self::BY_NAME : self::EXACT;
            if (!empty($call['late'])) {
                $edge['reason'] = '`new static`: la clase concreta puede ser una hija';
                $edge['candidates'] = [$id];
                $edge['candidateCount'] = 1;
            }
            return $edge;
        }
        return $this->outsideClass($edge, $class);
    }

    /**
     * @param array<string,mixed> $edge
     * @param array<string,mixed> $call
     * @return array<string,mixed>
     */
    private function resolveFunction(array $edge, array $call): array
    {
        $candidates = is_array($call['candidates'] ?? null) ? $call['candidates'] : [];
        foreach ($candidates as $candidate) {
            $id = $this->lowerGlobals[strtolower('\\' . ltrim((string) $candidate, '\\'))] ?? null;
            if ($id !== null && ($this->symbols[$id]['kind'] ?? '') === SymbolIndex::KIND_FUNCTION) {
                $edge['to'] = $id;
                $edge['precision'] = self::EXACT;
                return $edge;
            }
        }
        $global = (string) end($candidates);
        $edge['to'] = '\\' . ltrim($global, '\\');
        if ($global !== '' && function_exists($global)) {
            $edge['precision'] = (new \ReflectionFunction($global))->isInternal() ? self::NATIVE : self::EXTERNAL;
            return $edge;
        }
        $edge['precision'] = self::EXTERNAL;
        $edge['reason'] = 'no se declara en src/app ni está cargada';
        return $edge;
    }

    /**
     * Una llamada sobre una clase conocida por su nombre: `Clase::m(`, self, static, parent, $this o una variable tipada.
     *
     * @param array<string,mixed> $edge
     * @param array<string,mixed> $call
     * @param string|null $class
     * @return array<string,mixed>
     */
    private function resolveOnClass(array $edge, array $call, ?string $class): array
    {
        $method = (string) ($call['method'] ?? '');
        $edge['method'] = $method;
        if ($class === null) {
            return $this->byName($edge, $method, !empty($call['parent']) ? 'parent:: dentro de un trait o de una clase sin padre' : 'self o $this fuera de una clase');
        }
        $id = $this->typeId($class);
        if (($call['kind'] ?? '') === 'static') {
            $edge['class'] = $id ?? $class;
        }
        if ($id === null) {
            $edge['to'] = ltrim($class, '\\') . '::' . $method;
            return $this->outsideClass($edge, $class);
        }
        $external = null;
        $found = $this->findMethod($id, $method, $external);
        if ($found !== null) {
            $edge['to'] = $found;
            $edge['precision'] = self::EXACT;
            //`static::` y $this pueden acabar en una hija que lo redefine: la arista es al que se ve desde aquí.
            return $edge;
        }
        $lower = strtolower($method);
        if (($this->symbols[$id]['kind'] ?? '') === SymbolIndex::KIND_ENUM && isset(self::ENUM_METHODS[$lower]) && ($lower === 'cases' || isset($this->symbols[$id]['backingType']))) {
            $edge['to'] = self::ENUM_METHODS[$lower];
            $edge['precision'] = self::NATIVE;
            return $edge;
        }
        if (($this->symbols[$id]['kind'] ?? '') === SymbolIndex::KIND_TRAIT) {
            //En un trait, $this y self son la clase que lo usa: los candidatos son sus métodos con ese nombre.
            $users = $this->traitUsers[strtolower($id)] ?? [];
            $candidates = [];
            foreach ($users as $user) {
                $candidate = $this->findMethod($user, $method);
                if ($candidate !== null) {
                    $candidates[] = $candidate;
                }
            }
            return $this->byName($edge, $method, 'dentro de un trait: lo da la clase que lo usa', array_values(array_unique($candidates)));
        }
        if ($external !== null) {
            $edge['to'] = ltrim($external, '\\') . '::' . $method;
            $edge['precision'] = $this->isNativeClass($external) ? self::NATIVE : self::EXTERNAL;
            $edge['reason'] = 'heredado de ' . ltrim($external, '\\') . ', fuera de src/app';
            return $edge;
        }
        return $this->byName($edge, $method, 'la clase ' . $id . ' no declara ese método ni lo hereda (¿__call o __callStatic?)');
    }

    /**
     * @param array<string,mixed> $edge
     * @param string $class
     * @return array<string,mixed>
     */
    private function outsideClass(array $edge, string $class): array
    {
        $class = ltrim($class, '\\');
        $edge['precision'] = $this->isNativeClass($class) ? self::NATIVE : self::EXTERNAL;
        if ($edge['to'] === null) {
            $edge['to'] = $class;
        }
        if ($edge['precision'] === self::EXTERNAL) {
            $edge['reason'] = 'la clase ' . $class . ' no se declara en src/app';
        }
        return $edge;
    }

    /**
     * Si una clase, interfaz o enum es de PHP (sin autocargar: un nombre no cargado no lo es).
     *
     * @param string $class
     * @return bool
     */
    private function isNativeClass(string $class): bool
    {
        $class = ltrim($class, '\\');
        if (!class_exists($class, false) && !interface_exists($class, false) && !enum_exists($class, false)) {
            return false;
        }
        return (new \ReflectionClass($class))->isInternal();
    }

    /**
     * @param array<string,mixed> $edge
     * @param string $method
     * @param string $reason
     * @param string[]|null $candidates
     * @return array<string,mixed>
     */
    private function byName(array $edge, string $method, string $reason, ?array $candidates = null): array
    {
        $candidates ??= $this->methodsNamed($method);
        $edge['method'] = $method;
        if ($candidates === []) {
            //Ningún método de src/app se llama así: el destino está fuera (o lo atiende un __call).
            $edge['precision'] = self::EXTERNAL;
            $edge['reason'] = 'ningún método de src/app se llama ' . $method . ': es de fuera (' . $reason . ')';
            return $edge;
        }
        $edge['precision'] = self::BY_NAME;
        $edge['candidateCount'] = count($candidates);
        $edge['candidates'] = array_slice($candidates, 0, self::CANDIDATES_IN_EDGE);
        $edge['reason'] = $reason;
        return $edge;
    }
}
