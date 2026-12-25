<?php

/**
 * Flow.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * Flow - La herramienta `flow` del mapa del código (ADR 0091, R6b): el recorrido de una ruta, un símbolo, un evento o un
 * flujo anotado por el grafo, paso a paso y en el orden en que está escrito, con lo que hace cada paso (qué escribe, qué
 * opciones toca, qué textos pide, qué vistas pinta, qué activos carga, qué eventos emite y qué encola). Todo se deriva de
 * los índices; nada se ejecuta, nada se carga y nada se persiste.
 *
 * El recorrido:
 *  - sigue las aristas exactas y anotadas (todos sus destinos) hacia código que se ejecuta (método, función, closure o
 *    flecha); las closures y flechas escritas dentro de un paso son parte de él (`closures` dice cuántas), salvo las que
 *    atienden un evento, una cola o una tarea, que corren después y se alcanzan por su evento;
 *  - despliega un evento emitido en sus escuchadores (un par sin escuchador no se despliega: se cuenta), un trabajo
 *    encolado en su manejador y una tarea programada en el suyo, si el escuchador o el manejador es una closure escrita
 *    en la propia llamada (LISTENER_LINES); un evento «por clase» toma el contexto de la clase del receptor de la
 *    cadena de llamadas (parent::, self::, static:: y $this-> lo conservan);
 *  - la profundidad cuenta los saltos de llamada desde el último punto de entrada: la ruta, el símbolo, el escuchador o
 *    el manejador (un evento o una cola no gastan profundidad, ni una llamada que sube por la herencia del mismo método:
 *    `parent::`, o el mismo nombre en un ancestro); si la profundidad corta un camino desde el que se llega a un evento
 *    con escuchador, notSeen lo dice («evento cortado por profundidad»);
 *  - cada símbolo sale una vez: la segunda, «ya visto en el paso N», sin desplegarse; un padre da cada destino una vez;
 *  - con MAX_STEPS pasos se corta, y counts lo dice.
 * Lo que no se sigue (llamadas por nombre, dinámicas, externas, escrituras y opciones sin resolver, escuchadores que no
 * son una closure) va a notSeen con el paso y el motivo. Todo texto que copia código pasa por AtlasSecrets.
 *
 * API:
 *  - Flow::trace(string $kind, string $target, int $depth = 3, ?array $sources = null): array
 *    $kind: route | symbol | event | flujo. `event` acepta «contexto:evento», «evento» solo (da sus candidatos y no
 *    despliega), o el nombre de una cola o de una tarea programada. $sources: lo que ya se tenga
 *    (graph, tokens, views, texts, events, assets, config, writes; opcional marks, para flujo); lo que falte sale de
 *    Atlas, solo si el grafo es el de src/app.
 *    Devuelve {target, kind, entry, access, module, steps[], notSeen[], precision, counts, milliseconds} (más
 *    `emitters` o `candidates` según la entrada), o {target, kind, error}.
 *  - Flow::writesThroughEvents(string $route, ?array $sources = null): array — lo que escribe una ruta siguiendo también
 *    los eventos y la cola, por tabla.
 *  - Flow::callbackIds(?array $sources = null): string[] — las closures que atienden un escuchador, una cola o una tarea
 *    (no son de quien las registra: WriteSinks::writesFrom() las salta).
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class Flow
{
    const KIND_ROUTE = 'route';
    const KIND_SYMBOL = 'symbol';
    const KIND_EVENT = 'event';
    const KIND_FLOW = 'flujo';

    const KINDS = [self::KIND_ROUTE, self::KIND_SYMBOL, self::KIND_EVENT, self::KIND_FLOW];

    const VIA_CALL = 'llamada';
    const VIA_EVENT = 'evento';
    const VIA_QUEUE = 'cola';
    const VIA_TASK = 'tarea';

    const MIN_DEPTH = 1;
    const MAX_DEPTH = 4;
    const DEFAULT_DEPTH = 3;

    /**
     * Cuántos pasos da como mucho trace() (los «ya visto» cuentan).
     */
    const MAX_STEPS = 400;

    /**
     * Cuántos pasos recorre writesThroughEvents(): lo que escribe no se puede cortar a la vista.
     */
    const WRITES_MAX_STEPS = 5000;

    /**
     * Cuántos símbolos se fijan como mucho antes de pintar (counts dice si se llegó).
     */
    const MAX_NODES = 20000;

    /**
     * Cuántas entradas da como mucho cada faceta de un paso y notSeen (el total va siempre).
     */
    const FACET_LIMIT = 50;
    const NOT_SEEN_LIMIT = 200;

    /**
     * Cuántas líneas después de un listen(), un make() o un dispatch() de cola puede empezar su closure.
     */
    const LISTENER_LINES = 3;

    const PRECISION = 'orden de escritura, no de ejecución: ramas, bucles y excepciones no se distinguen';

    const EXECUTABLE_KINDS = [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION, SymbolIndex::KIND_CLOSURE, SymbolIndex::KIND_ARROW];

    const FACETS = ['writes', 'options', 'texts', 'renders', 'assets', 'emits', 'queues'];

    /**
     * Las formas escritas de una llamada que conserva el objeto de la cadena (y su clase).
     */
    const SAME_RECEIVER_PATTERN = '/^(?:parent|self|static)::|^\$this->/i';

    /**
     * La forma escrita de una llamada que sube por la herencia: no gasta profundidad.
     */
    const PARENT_CALL_PATTERN = '/^parent::/i';

    /**
     * Cuántos símbolos mira como mucho la búsqueda de eventos tras un corte por profundidad (por paso).
     */
    const CUT_SEARCH_NODES = 300;

    /**
     * Cómo empieza el no visto de un evento al que no se llega por la profundidad.
     */
    const CUT_EVENT = 'evento cortado por profundidad';

    private CallGraph $graph;

    /**
     * @var array<string,mixed>
     */
    private array $sources;

    /**
     * @var array<string,array<int,array{0:int,1:int,2:string}>>|null archivo => [desde, hasta, id] del código que se ejecuta
     */
    private ?array $ranges = null;

    /**
     * @var array<string,array<string,array<int,array<string,mixed>>>> faceta => dueño => sus entradas
     */
    private array $byOwner = [];

    /**
     * @var array<string,array<int,array{at:string,what:string,precision:?string,reason:string}>>|null dueño => sus no vistos
     */
    private ?array $unseenByOwner = null;

    /**
     * @var array<string,bool>|null
     */
    private ?array $callbacks = null;

    /**
     * @var array<string,string[]>|null id => las closures y flechas escritas directamente dentro
     */
    private ?array $nested = null;

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $steps = [];

    /**
     * @var array<string,int> id => su paso
     */
    private array $stepOf = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $notSeen = [];

    /**
     * @var array<string,int>
     */
    private array $counts = [];

    private int $maxSteps = self::MAX_STEPS;

    /**
     * Cuántos símbolos se fijan como mucho (lo alcanzable antes de pintar).
     */
    private int $maxNodes = self::MAX_NODES;

    /**
     * @var array<string,array<string,mixed>> id => {budget, receiver, parent, via, units, emits, queues, candidates}
     */
    private array $nodes = [];

    private int $depth = self::DEFAULT_DEPTH;

    /**
     * @param array<string,mixed> $sources
     */
    private function __construct(array $sources)
    {
        $graph = $sources['graph'] ?? null;
        $this->graph = $graph instanceof CallGraph ? $graph : AtlasStore::app()->graph();
        $this->sources = $sources;
        $this->counts = ['steps' => 0, 'seen' => 0, 'skipped' => 0, 'notExpanded' => 0, 'notSeen' => 0, 'eventsWithoutListeners' => 0];
    }

    //──── API ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * flow: el recorrido de una entrada del índice, paso a paso.
     *
     * @param string $kind route, symbol, event o flujo.
     * @param string $target El nombre de la ruta, el id del símbolo, el par (o el evento, la cola o la tarea) o el flujo.
     * @param int $depth De MIN_DEPTH a MAX_DEPTH: saltos de llamada desde el último punto de entrada.
     * @param array<string,mixed>|null $sources Los índices ya construidos; lo que falte sale de Atlas.
     * @return array<string,mixed> Con `error` si la entrada no vale.
     */
    public static function trace(string $kind, string $target, int $depth = self::DEFAULT_DEPTH, ?array $sources = null): array
    {
        $started = hrtime(true);
        $flow = new Flow($sources ?? []);
        $result = $flow->traceFrom($kind, trim($target), $depth, self::MAX_STEPS);
        $result['milliseconds'] = round((hrtime(true) - $started) / 1e6, 1);
        return $result;
    }

    /**
     * Lo que escribe una ruta por su árbol hasta profundidad 3, siguiendo también los eventos que emite y lo que encola.
     *
     * @param string $route
     * @param array<string,mixed>|null $sources
     * @return array<string,mixed> Con `error` si la ruta no existe.
     */
    public static function writesThroughEvents(string $route, ?array $sources = null): array
    {
        $started = hrtime(true);
        $flow = new Flow($sources ?? []);
        $traced = $flow->traceFrom(self::KIND_ROUTE, trim($route), self::DEFAULT_DEPTH, self::WRITES_MAX_STEPS);
        if (isset($traced['error'])) {
            return ['route' => $route, 'error' => $traced['error']];
        }
        $steps = [];
        foreach ((array) $traced['steps'] as $step) {
            $steps[(int) $step['number']] = $step;
        }
        $tables = [];
        $total = 0;
        $throughEvents = 0;
        foreach ($steps as $number => $step) {
            $through = $flow->reachedThrough($steps, $number);
            foreach ((array) ($step['writes'] ?? []) as $write) {
                $total++;
                $throughEvents += $through !== self::VIA_CALL ? 1 : 0;
                foreach (is_array($write['tables'] ?? null) && $write['tables'] !== [] ? $write['tables'] : [$write['table'] ?? WriteSinks::NO_TABLE] as $table) {
                    $tables[(string) $table][] = ['at' => $write['at'], 'operation' => $write['operation'], 'precision' => $write['precision'], 'caller' => $step['id'], 'step' => $number, 'through' => $through, 'why' => $write['why'] ?? null];
                }
            }
        }
        ksort($tables);
        $unseen = array_values(array_filter((array) $traced['notSeen'], fn(array $item): bool => ($item['what'] ?? null) === 'escritura'));
        return [
            'route' => $route,
            'start' => $traced['entry']['handler'] ?? null,
            'depth' => self::DEFAULT_DEPTH,
            'tables' => $tables,
            'total' => $total,
            'throughEvents' => $throughEvents,
            'unseen' => $unseen,
            'counts' => $traced['counts'],
            'precision' => 'R6b: los sumideros de escritura (WriteSinks) de cada paso de flow: las aristas exactas y anotadas hasta profundidad 3 desde el manejador, y además los escuchadores de los eventos que emite (también los «por clase», por el receptor de la cadena) y los manejadores de lo que encola, con su propia profundidad. «through» dice si el paso se alcanzó por una llamada, un evento o la cola. ' . self::PRECISION . '.',
            'notSeen' => array_values(array_unique(array_map(fn(array $item): string => $item['at'] . ': ' . $item['reason'], array_filter((array) $traced['notSeen'], fn(array $item): bool => in_array($item['what'] ?? null, ['llamada', 'escuchador', 'evento'], true))))),
            'milliseconds' => round((hrtime(true) - $started) / 1e6, 1),
        ];
    }

    /**
     * Las closures que atienden un escuchador, una cola o una tarea del índice de eventos: el criterio con que un paso no
     * las cuenta como suyas.
     *
     * @param array<string,mixed>|null $sources
     * @return string[]
     */
    public static function callbackIds(?array $sources = null): array
    {
        return array_map('strval', array_keys((new Flow($sources ?? []))->callbacks()));
    }

    /**
     * Lo que alcanza el árbol de una ruta, el mismo que recorren flow y writes (settleNodes, sin pintar ni tope de pasos):
     * cada símbolo con su archivo, el símbolo desde el que se llega y por qué vía. Para elegir qué recorridos corren (ADR 0098).
     *
     * @param string $route
     * @param int $depth De MIN_DEPTH a MAX_DEPTH.
     * @param array<string,mixed>|null $sources Basta con graph y events; lo que falte sale de Atlas.
     * @return array{route:string,handler?:string,nodes?:array<string,array{file:string,parent:?string,via:string}>,capped?:bool,error?:string}
     */
    public static function reach(string $route, int $depth = self::DEFAULT_DEPTH, ?array $sources = null): array
    {
        $route = trim($route);
        if ($depth < self::MIN_DEPTH || $depth > self::MAX_DEPTH) {
            return ['route' => $route, 'error' => 'La profundidad va de ' . self::MIN_DEPTH . ' a ' . self::MAX_DEPTH . "; se pidió {$depth}."];
        }
        $registry = get_routes();
        if (!is_array($registry) || !isset($registry[$route])) {
            return ['route' => $route, 'error' => "No hay ninguna ruta registrada con el nombre «{$route}»."];
        }
        $flow = new Flow($sources ?? []);
        $flow->depth = $depth;
        $handler = $flow->routeHandler(((array) $registry[$route])['controller'] ?? null);
        if ($handler === null) {
            return ['route' => $route, 'error' => 'el manejador de la ruta no está en el índice'];
        }
        $flow->settleNodes([[$handler, ['type' => self::VIA_CALL, 'precision' => 'manejador de la ruta', 'at' => null]]]);
        $nodes = [];
        foreach ($flow->nodes as $id => $node) {
            $parent = is_string($node['parent'] ?? null) ? (string) $node['parent'] : null;
            $via = (string) (((array) ($node['via'] ?? []))['type'] ?? self::VIA_CALL);
            foreach ((array) ($node['units'] ?? []) as $unit) {
                $file = (string) ($flow->graph->symbol((string) $unit)['file'] ?? '');
                if ($file !== '' && !isset($nodes[(string) $unit])) {
                    $nodes[(string) $unit] = ['file' => $file, 'parent' => $unit === $id ? $parent : (string) $id, 'via' => $unit === $id ? $via : self::VIA_CALL];
                }
            }
        }
        return ['route' => $route, 'handler' => $handler, 'nodes' => $nodes, 'capped' => count($flow->nodes) >= $flow->maxNodes];
    }

    //──── Recorrido ────────────────────────────────────────────────────────────────────────────────

    /**
     * @param string $kind
     * @param string $target
     * @param int $depth
     * @param int $maxSteps
     * @return array<string,mixed>
     */
    private function traceFrom(string $kind, string $target, int $depth, int $maxSteps): array
    {
        $head = ['target' => $target, 'kind' => $kind];
        if (!in_array($kind, self::KINDS, true)) {
            return $head + ['error' => "«{$kind}» no es un tipo de entrada: route, symbol, event o flujo."];
        }
        if ($depth < self::MIN_DEPTH || $depth > self::MAX_DEPTH) {
            return $head + ['error' => 'La profundidad va de ' . self::MIN_DEPTH . ' a ' . self::MAX_DEPTH . "; se pidió {$depth}."];
        }
        if ($target === '') {
            return $head + ['error' => 'Falta la entrada.'];
        }
        $this->depth = $depth;
        $this->maxSteps = $maxSteps;
        $entry = null;
        $access = null;
        $module = null;
        $extra = [];
        $roots = [];
        if ($kind === self::KIND_ROUTE) {
            $registry = get_routes();
            if (!is_array($registry) || !isset($registry[$target])) {
                return $head + ['error' => "No hay ninguna ruta registrada con el nombre «{$target}»."];
            }
            $route = (array) $registry[$target];
            $handler = $this->routeHandler($route['controller'] ?? null);
            $method = $route['method'] ?? null;
            $entry = [
                'route' => $target,
                'pattern' => $route['route'] ?? null,
                'method' => is_array($method) ? implode('|', array_map('strval', $method)) : $method,
                'requireLogin' => (bool) ($route['require_login'] ?? false),
                'handler' => $handler,
                'at' => $handler !== null ? $this->declaredAt($handler) : null,
            ];
            $access = $this->accessSummary($target);
            $module = $this->moduleSummary($target);
            if ($handler !== null) {
                $roots[] = [$handler, ['type' => self::VIA_CALL, 'precision' => 'manejador de la ruta', 'at' => null]];
            }
        } elseif ($kind === self::KIND_SYMBOL) {
            $id = $this->graph->canonicalId($target) ?? $this->graph->canonicalId('\\' . ltrim($target, '\\'));
            $symbol = $id !== null ? $this->graph->symbol($id) : null;
            if ($id === null || $symbol === null) {
                return $head + ['error' => "«{$target}» no es un símbolo del índice de src/app; solo se contesta sobre lo indexado (nada se carga)."];
            }
            if (in_array($symbol['kind'] ?? '', SymbolIndex::TYPE_KINDS, true)) {
                foreach ($this->graph->membersOf($id) as $member) {
                    if (in_array($this->graph->symbol($member)['kind'] ?? '', self::EXECUTABLE_KINDS, true)) {
                        $roots[] = [$member, ['type' => self::VIA_CALL, 'precision' => 'método de ' . $id, 'at' => null]];
                    }
                }
            } elseif (in_array($symbol['kind'] ?? '', self::EXECUTABLE_KINDS, true)) {
                $roots[] = [$id, ['type' => self::VIA_CALL, 'precision' => 'entrada', 'at' => null]];
            } else {
                return $head + ['error' => "«{$id}» es un(a) {$symbol['kind']}: no es código que se ejecute."];
            }
        } elseif ($kind === self::KIND_EVENT) {
            $resolved = $this->eventRoots($target);
            if (isset($resolved['error'])) {
                return $head + ['error' => $resolved['error']];
            }
            $roots = $resolved['roots'];
            unset($resolved['roots']);
            $extra = $resolved;
        } else {
            if (preg_match(SymbolIndex::MARK_PATTERNS['flujo'], $target) !== 1) {
                return $head + ['error' => "«{$target}» no tiene la forma de un flujo (" . SymbolIndex::MARK_PATTERNS['flujo'] . ').'];
            }
            $resolved = $this->flowRoots($target);
            $roots = $resolved['roots'];
            unset($resolved['roots']);
            $extra = $resolved;
        }
        $this->settleNodes($roots);
        foreach ($roots as [$id]) {
            if (isset($this->nodes[$id]) && !isset($this->stepOf[$id])) {
                $this->renderStep($id, 0, null);
            }
        }
        foreach ($this->steps as $index => $step) {
            if (array_key_exists('seenAt', $step)) {
                $seenAt = $this->stepOf[(string) $step['id']] ?? null;
                $this->steps[$index]['seenAt'] = $seenAt;
                $this->steps[$index]['summary'] = $seenAt === null ? 'no se llegó a pintar: tope de pasos' : ($seenAt < (int) $step['number'] ? 'ya visto en el paso ' . $seenAt : 'se despliega en el paso ' . $seenAt);
            }
        }
        foreach ($this->notSeen as $index => $item) {
            $this->notSeen[$index]['step'] = is_string($item['symbol']) ? $this->stepOf[$item['symbol']] ?? null : null;
        }
        $this->notSeen[] = ['step' => null, 'symbol' => null, 'at' => null, 'what' => 'universo', 'precision' => null, 'reason' => 'fuera del universo: ' . implode(', ', array_map(fn(string $folder): string => trim($folder, '/'), AtlasStore::APP_EXCLUDED)) . ' y src/' . EventIndex::OUTSIDE_FILE . ' no se recorren (los emisores de src/' . EventIndex::OUTSIDE_FILE . ' cuentan en el índice de eventos)'];
        $this->notSeen[] = ['step' => null, 'symbol' => null, 'at' => null, 'what' => 'vistas', 'precision' => null, 'reason' => 'lo que hacen las vistas que pinta un paso (sus textos, activos e include) no se suma al paso: va en view de cada una'];
        $byFacet = array_fill_keys(self::FACETS, 0);
        $byVia = [];
        foreach ($this->steps as $step) {
            $byVia[(string) $step['via']['type']] = ($byVia[(string) $step['via']['type']] ?? 0) + 1;
            foreach (self::FACETS as $facet) {
                $byFacet[$facet] += (int) ($step['totals'][$facet] ?? count((array) ($step[$facet] ?? [])));
            }
        }
        $counts = $this->counts;
        $counts['steps'] = count($this->steps);
        $counts['truncated'] = $this->counts['skipped'] > 0;
        $counts['notSeen'] = count($this->notSeen);
        $counts['notSeenTruncated'] = count($this->notSeen) > self::NOT_SEEN_LIMIT;
        $counts['byVia'] = $byVia;
        $counts['facets'] = $byFacet;
        $counts['maxSteps'] = $maxSteps;
        $counts['nodes'] = count($this->nodes);
        $counts['nodesCapped'] = count($this->nodes) >= $this->maxNodes;
        $counts['depth'] = $depth;
        return $head + [
            'entry' => $entry,
            'access' => $access,
            'module' => $module,
            'steps' => $this->steps,
            'notSeen' => array_slice($this->notSeen, 0, self::NOT_SEEN_LIMIT),
            'precision' => self::PRECISION,
            'counts' => $counts,
        ] + $extra;
    }

    /**
     * Qué alcanza cada símbolo y con cuánta profundidad: se procesa primero lo que más profundidad conserva (un evento o
     * una cola la reponen entera), y cada símbolo se fija una vez, con el camino que más le deja (y el receptor de ese
     * camino). Así, un símbolo que aparece hondo y luego cerca de la entrada se despliega igual.
     *
     * @param array<int,array{0:string,1:array<string,mixed>}> $roots
     * @return void
     */
    private function settleNodes(array $roots): void
    {
        $buckets = array_fill(0, $this->depth + 1, []);
        foreach ($roots as [$id, $via]) {
            $buckets[$this->depth][] = ['id' => $id, 'budget' => $this->depth, 'receiver' => null, 'guessed' => false, 'parent' => null, 'via' => $via];
        }
        for ($budget = $this->depth; $budget >= 0; $budget--) {
            while ($buckets[$budget] !== []) {
                $item = array_shift($buckets[$budget]);
                if (isset($this->nodes[$item['id']]) || count($this->nodes) >= $this->maxNodes) {
                    continue;
                }
                $candidates = $this->settleOne((string) $item['id'], $item['budget'], $item['receiver'], (bool) $item['guessed'], $item['parent'], (array) $item['via']);
                foreach ($candidates as $candidate) {
                    $free = (bool) ($candidate['free'] ?? false);
                    if (isset($this->nodes[$candidate['id']]) || (!$candidate['reset'] && !$free && $item['budget'] === 0)) {
                        continue;
                    }
                    $next = $candidate['reset'] ? $this->depth : ($free ? $item['budget'] : $item['budget'] - 1);
                    $buckets[$next][] = ['id' => $candidate['id'], 'budget' => $next, 'receiver' => $candidate['receiver'], 'guessed' => $candidate['guessed'] ?? false, 'parent' => $item['id'], 'via' => $candidate['via']];
                    //Un evento repone la profundidad: hay que volver a mirar desde arriba.
                    $budget = max($budget, $next);
                }
            }
        }
    }

    /**
     * Fija un símbolo: sus piezas, lo que emite y encola, y lo que puede alcanzar (en el orden de su línea).
     *
     * @param string $id
     * @param int $budget
     * @param string|null $receiver
     * @param bool $guessed Si el receptor es la clase de un método de entrada y no el de la cadena.
     * @param string|null $parent
     * @param array<string,mixed> $via
     * @return array<int,array<string,mixed>>
     */
    private function settleOne(string $id, int $budget, ?string $receiver, bool $guessed, ?string $parent, array $via): array
    {
        $units = $this->unitsOf($id);
        $candidates = [];
        $emits = [];
        $queues = [];
        //Sin receptor de la cadena, $this es al menos de la clase del método (una subclase daría otro par).
        $symbol = $this->graph->symbol($id) ?? [];
        if ($receiver === null && ($symbol['kind'] ?? null) === SymbolIndex::KIND_METHOD && is_string($symbol['owner'] ?? null)) {
            $receiver = (string) $symbol['owner'];
            $guessed = true;
        }
        foreach ($units as $unit) {
            [$unitEmits, $unitQueues] = $this->emitsOf($unit, $receiver, $id, $candidates, $guessed);
            array_push($emits, ...$unitEmits);
            array_push($queues, ...$unitQueues);
        }
        $this->callChildren($units, $id, $receiver, $guessed, $candidates);
        usort($candidates, fn(array $a, array $b): int => [$a['line'], $a['order']] <=> [$b['line'], $b['order']]);
        $unique = [];
        foreach ($candidates as $candidate) {
            if ($candidate['id'] !== $id && !isset($unique[$candidate['id']])) {
                $unique[$candidate['id']] = $candidate;
            }
        }
        $this->nodes[$id] = ['budget' => $budget, 'receiver' => $receiver, 'parent' => $parent, 'via' => $via, 'units' => $units, 'emits' => $emits, 'queues' => $queues, 'candidates' => array_values($unique)];
        return array_values($unique);
    }

    /**
     * Pinta un paso fijado y, en preorden por la línea en que se escribe cada cosa, lo que fijó él; lo que fijó otro
     * camino sale como «ya visto en el paso N».
     *
     * @param string $id
     * @param int $level El nivel en el árbol.
     * @param int|null $parent El paso padre.
     * @return void
     */
    private function renderStep(string $id, int $level, ?int $parent): void
    {
        if (count($this->steps) >= $this->maxSteps) {
            $this->counts['skipped']++;
            return;
        }
        $node = $this->nodes[$id];
        $number = count($this->steps) + 1;
        $this->stepOf[$id] = $number;
        $symbol = $this->graph->symbol($id) ?? [];
        $step = ['number' => $number, 'id' => $id, 'at' => $this->declaredAt($id), 'depth' => $level, 'parent' => $parent, 'summary' => $this->firstSentence((string) ($symbol['summary'] ?? '')), 'via' => $node['via']];
        if (count($node['units']) > 1) {
            $step['closures'] = count($node['units']) - 1;
        }
        if (($symbol['kind'] ?? null) === SymbolIndex::KIND_METHOD && (in_array('abstract', (array) ($symbol['modifiers'] ?? []), true) || ($this->graph->symbol((string) ($symbol['owner'] ?? ''))['kind'] ?? null) === SymbolIndex::KIND_INTERFACE)) {
            $this->addNotSeen($id, $this->declaredAt($id), 'llamada', null, 'método abstracto o de interfaz: lo que corre es una implementación que el grafo no elige');
        }
        $totals = [];
        foreach (['writes', 'options', 'texts', 'renders', 'assets'] as $facet) {
            $items = [];
            foreach ($node['units'] as $unit) {
                array_push($items, ...$this->facetOf($facet, $unit));
            }
            //Los capítulos del manual, detrás: son decenas de una sola llamada y llenarían FACET_LIMIT.
            usort($items, fn(array $a, array $b): int => [$facet === 'renders' && $a['precision'] === ViewIndex::BY_CONVENTION, $this->lineOf((string) $a['at'])] <=> [$facet === 'renders' && $b['precision'] === ViewIndex::BY_CONVENTION, $this->lineOf((string) $b['at'])]);
            $totals[$facet] = count($items);
            $step[$facet] = array_slice($items, 0, self::FACET_LIMIT);
        }
        foreach ($node['units'] as $unit) {
            foreach ($this->unseenOf($unit) as $item) {
                $this->addNotSeen($id, (string) $item['at'], (string) $item['what'], $item['precision'] ?? null, (string) $item['reason']);
            }
        }
        foreach ($node['emits'] as $emit) {
            $this->counts['eventsWithoutListeners'] += $emit['pair'] !== null && $emit['listeners'] === [] ? 1 : 0;
        }
        $totals['emits'] = count($node['emits']);
        $totals['queues'] = count($node['queues']);
        $step['emits'] = array_slice($node['emits'], 0, self::FACET_LIMIT);
        $step['queues'] = array_slice($node['queues'], 0, self::FACET_LIMIT);
        $step['totals'] = $totals;
        $this->steps[] = $step;
        $beyond = 0;
        $cutPairs = [];
        foreach ($node['candidates'] as $candidate) {
            $target = (string) $candidate['id'];
            if (!isset($this->nodes[$target])) {
                $beyond++;
                $seen = [];
                foreach ($this->pairsBeyond($target, is_string($candidate['receiver'] ?? null) ? $candidate['receiver'] : null, self::MAX_DEPTH, $seen) as $pair) {
                    $cutPairs[$pair] ??= $target;
                }
                continue;
            }
            if ($this->nodes[$target]['parent'] === $id && !isset($this->stepOf[$target])) {
                $this->renderStep($target, $level + 1, $number);
                continue;
            }
            if (count($this->steps) >= $this->maxSteps) {
                $this->counts['skipped']++;
                continue;
            }
            $this->counts['seen']++;
            $this->steps[] = ['number' => count($this->steps) + 1, 'id' => $target, 'at' => $this->declaredAt($target), 'depth' => $level + 1, 'parent' => $number, 'seenAt' => null, 'summary' => '', 'via' => $candidate['via']];
        }
        if ($beyond > 0) {
            $this->counts['notExpanded'] += $beyond;
            $this->addNotSeen($id, (string) $step['at'], 'profundidad', null, $beyond . ' llamada(s) más allá de la profundidad ' . $this->depth . ' no se despliegan');
        }
        ksort($cutPairs);
        foreach ($cutPairs as $pair => $through) {
            $this->addNotSeen($id, (string) $step['at'], 'evento', null, self::CUT_EVENT . ': ' . $this->shown((string) $pair) . ' (se llega por ' . $through . '; pide más profundidad o flow del evento)');
        }
    }

    /**
     * Si una llamada sube por la herencia del mismo método: `parent::`, o un método del mismo nombre en un ancestro de la
     * clase del paso.
     *
     * @param array<string,mixed> $edge
     * @param string $owner
     * @param string $target
     * @return bool
     */
    private function climbsInheritance(array $edge, string $owner, string $target): bool
    {
        if (preg_match(self::PARENT_CALL_PATTERN, (string) ($edge['written'] ?? '')) === 1) {
            return true;
        }
        $from = $this->graph->symbol($owner) ?? [];
        $to = $this->graph->symbol($target) ?? [];
        if (($from['kind'] ?? null) !== SymbolIndex::KIND_METHOD || ($to['kind'] ?? null) !== SymbolIndex::KIND_METHOD || strcasecmp((string) ($from['name'] ?? ''), (string) ($to['name'] ?? '')) !== 0) {
            return false;
        }
        $ancestor = strtolower(ltrim((string) ($to['owner'] ?? ''), '\\'));
        $class = (string) ($from['owner'] ?? '');
        for ($hops = 0; $class !== '' && $hops < 50; $hops++) {
            $type = $this->graph->typeId($class);
            $class = $type !== null ? (string) ($this->graph->symbol($type)['extends'] ?? '') : '';
            if ($class !== '' && strtolower(ltrim($class, '\\')) === $ancestor) {
                return true;
            }
        }
        return false;
    }

    /**
     * Los pares con escuchador que emite lo que alcanza un símbolo no desplegado (por aristas exactas y anotadas, hasta
     * $hops saltos y CUT_SEARCH_NODES símbolos), con el receptor de la cadena para los «por clase». No toca el recorrido.
     *
     * @param string $id
     * @param string|null $receiver
     * @param int $hops
     * @param array<string,bool> $seen
     * @return string[]
     */
    private function pairsBeyond(string $id, ?string $receiver, int $hops, array &$seen): array
    {
        if (isset($seen[$id]) || count($seen) >= self::CUT_SEARCH_NODES) {
            return [];
        }
        $seen[$id] = true;
        $events = $this->flowEvents();
        $symbol = $this->graph->symbol($id) ?? [];
        if ($receiver === null && ($symbol['kind'] ?? null) === SymbolIndex::KIND_METHOD && is_string($symbol['owner'] ?? null)) {
            $receiver = (string) $symbol['owner'];
        }
        $pairs = [];
        $units = $this->unitsOf($id);
        foreach ($units as $unit) {
            foreach ($this->facetOf('emitters', $unit) as $site) {
                if (($site['kind'] ?? null) === EventIndex::KIND_QUEUE) {
                    continue;
                }
                $candidates = (array) ($site['pairs'] ?? []);
                if (($site['precision'] ?? null) === EventIndex::BY_CLASS && is_string($site['byClass'] ?? null)) {
                    $family = array_map('strtolower', [$site['byClass'], ...(array) ($events['byClass'][$site['byClass']] ?? [])]);
                    $candidates = $receiver !== null && in_array(strtolower($receiver), $family, true) ? [$receiver . ':' . $site['event']] : [];
                }
                foreach ($candidates as $pair) {
                    if ((array) ($events['pairs'][(string) $pair]['listeners'] ?? []) !== []) {
                        $pairs[] = (string) $pair;
                    }
                }
            }
        }
        if ($hops <= 0) {
            return $pairs;
        }
        foreach ($units as $unit) {
            foreach ($this->graph->callees($unit) as $edge) {
                if (!in_array($edge['precision'] ?? null, [CallGraph::EXACT, CallGraph::ANNOTATED], true)) {
                    continue;
                }
                $targets = is_array($edge['targets'] ?? null) && $edge['targets'] !== [] ? array_map('strval', $edge['targets']) : (is_string($edge['to'] ?? null) ? [(string) $edge['to']] : []);
                foreach ($targets as $target) {
                    $target = $this->graph->canonicalId($target) ?? '';
                    if ($target !== '' && in_array($this->graph->symbol($target)['kind'] ?? null, self::EXECUTABLE_KINDS, true)) {
                        array_push($pairs, ...$this->pairsBeyond($target, $this->receiverAfter($edge, $receiver), $this->climbsInheritance($edge, $id, $target) ? $hops : $hops - 1, $seen));
                    }
                }
            }
        }
        return array_values(array_unique($pairs));
    }

    /**
     * Las llamadas exactas y anotadas que salen de un paso (de su símbolo y de las closures escritas dentro, salvo las
     * que atienden un evento, una cola o una tarea); lo demás, a notSeen.
     *
     * @param string[] $units
     * @param string $owner
     * @param string|null $receiver
     * @param bool $guessed
     * @param array<int,array<string,mixed>> $children
     * @return void
     */
    private function callChildren(array $units, string $owner, ?string $receiver, bool $guessed, array &$children): void
    {
        $taken = array_fill_keys($units, true);
        $edges = [];
        foreach ($units as $unit) {
            array_push($edges, ...$this->graph->callees($unit));
        }
        foreach ($edges as $edge) {
            $precision = (string) ($edge['precision'] ?? '');
            $at = (string) ($edge['at'] ?? '');
            if (in_array($precision, [CallGraph::BY_NAME, CallGraph::DYNAMIC], true)) {
                $candidates = (int) ($edge['candidateCount'] ?? count((array) ($edge['candidates'] ?? [])));
                $reason = $precision === CallGraph::BY_NAME ? "por nombre ({$candidates} candidato(s)): no se sigue" : 'dinámica: el destino lo da una variable; no se sigue';
                $this->addNotSeen($owner, $at, 'llamada', $precision, $this->shown((string) ($edge['written'] ?? '')) . ': ' . $reason . (isset($edge['reason']) ? ' (' . $this->shown((string) $edge['reason']) . ')' : ''));
                continue;
            }
            if ($precision === CallGraph::EXTERNAL) {
                $this->addNotSeen($owner, $at, 'llamada', $precision, $this->shown((string) ($edge['written'] ?? '')) . ': fuera del universo' . (is_string($edge['to'] ?? null) ? ' (' . $edge['to'] . ')' : ''));
                continue;
            }
            if (!in_array($precision, [CallGraph::EXACT, CallGraph::ANNOTATED], true)) {
                continue;
            }
            $targets = is_array($edge['targets'] ?? null) && $edge['targets'] !== [] ? array_map('strval', $edge['targets']) : (is_string($edge['to'] ?? null) ? [(string) $edge['to']] : []);
            foreach ($targets as $target) {
                $target = $this->graph->canonicalId($target) ?? '';
                if ($target === '' || isset($taken[$target]) || !in_array($this->graph->symbol($target)['kind'] ?? null, self::EXECUTABLE_KINDS, true)) {
                    continue;
                }
                $taken[$target] = true;
                $next = $this->receiverAfter($edge, $receiver);
                $children[] = ['id' => $target, 'line' => $this->lineOf($at), 'order' => count($children), 'reset' => false, 'free' => $this->climbsInheritance($edge, $owner, $target), 'receiver' => $next, 'guessed' => $guessed && $next === $receiver, 'via' => ['type' => self::VIA_CALL, 'precision' => $precision, 'at' => $at, 'written' => $this->shown((string) ($edge['written'] ?? ''))]];
            }
        }
    }

    /**
     * Lo que forma un paso: el símbolo y, por dentro, sus closures y flechas, salvo las que atienden un evento, una cola o
     * una tarea (esas corren después y se alcanzan por su evento).
     *
     * @param string $id
     * @return string[]
     */
    private function unitsOf(string $id): array
    {
        $units = [$id];
        for ($next = 0; $next < count($units); $next++) {
            foreach ($this->nestedOf($units[$next]) as $closure) {
                if (!isset($this->callbacks()[$closure]) && !in_array($closure, $units, true)) {
                    $units[] = $closure;
                }
            }
        }
        return $units;
    }

    /**
     * Las closures que atienden un escuchador, una cola o una tarea del índice de eventos.
     *
     * @return array<string,bool>
     */
    private function callbacks(): array
    {
        if ($this->callbacks === null) {
            $this->callbacks = [];
            $events = $this->flowEvents();
            foreach ((array) ($events['listeners'] ?? []) as $site) {
                $callback = ($site['outside'] ?? false) === true ? null : $this->callbackAt((string) ($site['at'] ?? ''));
                if ($callback !== null) {
                    $this->callbacks[$callback] = true;
                }
            }
        }
        return $this->callbacks;
    }

    /**
     * Los eventos que emite y lo que encola un símbolo, con sus escuchadores y manejadores, que se añaden a $children.
     *
     * @param string $id
     * @param string|null $receiver
     * @param string $owner El paso al que se anota lo no visto.
     * @param array<int,array<string,mixed>> $children
     * @param bool $guessed Si el receptor es la clase del método y no el de la cadena.
     * @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>}
     */
    private function emitsOf(string $id, ?string $receiver, string $owner, array &$children, bool $guessed = false): array
    {
        $events = $this->flowEvents();
        $emits = [];
        $queues = [];
        foreach ($this->facetOf('emitters', $id) as $site) {
            $at = (string) $site['at'];
            $line = $this->lineOf($at);
            if (($site['kind'] ?? null) === EventIndex::KIND_QUEUE) {
                $name = (string) ($site['event'] ?? '');
                if (($site['precision'] ?? null) === EventIndex::DYNAMIC) {
                    $this->addNotSeen($owner, $at, 'evento', EventIndex::DYNAMIC, 'el nombre del trabajo encolado no se resuelve: ' . $this->shown((string) ($site['reason'] ?? '')));
                    continue;
                }
                $handlers = (array) ($events['queues'][$name]['handlers'] ?? []);
                $queues[] = ['at' => $at, 'queue' => $this->shown($name), 'precision' => $site['precision'], 'handlers' => array_map(fn(array $handler): array => ['at' => $handler['at'], 'symbol' => $handler['symbol']], $handlers)];
                foreach ($handlers as $handler) {
                    $this->addCallback((array) $handler, self::VIA_QUEUE, $name, $line, $owner, $children);
                }
                continue;
            }
            $pairs = [];
            $contextFrom = null;
            $precision = (string) ($site['precision'] ?? '');
            if ($precision === EventIndex::BY_CLASS && is_string($site['byClass'] ?? null)) {
                $family = array_map('strtolower', [$site['byClass'], ...(array) ($events['byClass'][$site['byClass']] ?? [])]);
                if ($receiver === null || !in_array(strtolower($receiver), $family, true)) {
                    $this->addNotSeen($owner, $at, 'evento', $precision, 'el contexto de «' . $this->shown((string) $site['event']) . '» es la clase del objeto, y por este camino no se sabe cuál: no se despliega');
                    $emits[] = ['at' => $at, 'api' => $site['api'], 'pair' => null, 'event' => $this->shown((string) $site['event']), 'precision' => $precision, 'listeners' => [], 'reason' => 'clase del receptor desconocida'];
                    continue;
                }
                $pairs[] = $receiver . ':' . $site['event'];
                $contextFrom = $guessed ? 'la clase del método de entrada (una subclase daría otro par)' : 'el receptor de la cadena de llamadas';
            } elseif ($precision === EventIndex::DYNAMIC) {
                $this->addNotSeen($owner, $at, 'evento', $precision, 'el par del evento no se resuelve: ' . $this->shown((string) ($site['reason'] ?? '')));
                continue;
            } else {
                $pairs = array_map('strval', (array) ($site['pairs'] ?? []));
            }
            foreach ($pairs as $pair) {
                $listeners = (array) ($events['pairs'][$pair]['listeners'] ?? []);
                $emits[] = ['at' => $at, 'api' => $site['api'], 'pair' => $this->shown($pair), 'event' => $this->shown((string) $site['event']), 'precision' => $precision, 'listeners' => array_map(fn(array $listener): array => ['at' => $listener['at'], 'symbol' => $listener['symbol'], 'precision' => $listener['precision']], $listeners)] + ($contextFrom !== null ? ['contextFrom' => $contextFrom] : []);
                foreach ($listeners as $listener) {
                    $this->addCallback((array) $listener, self::VIA_EVENT, $pair, $line, $owner, $children);
                }
            }
        }
        return [$emits, $queues];
    }

    /**
     * Añade a $children la closure de un escuchador o un manejador, o lo deja en notSeen si no es una closure en su llamada.
     *
     * @param array<string,mixed> $site {at, symbol, precision}
     * @param string $type
     * @param string $name El par, la cola o la tarea.
     * @param int $line La línea de quien emite (para el orden).
     * @param string|null $owner El paso al que se anota lo no visto.
     * @param array<int,array<string,mixed>> $children
     * @return void
     */
    private function addCallback(array $site, string $type, string $name, int $line, ?string $owner, array &$children): void
    {
        $callback = $this->callbackAt((string) ($site['at'] ?? ''));
        if ($callback === null) {
            $this->addNotSeen($owner, (string) ($site['at'] ?? ''), 'escuchador', $site['precision'] ?? null, "el {$type} «{$name}» lo atiende algo que no es una closure escrita en su llamada: no se sigue");
            return;
        }
        $children[] = ['id' => $callback, 'line' => $line, 'order' => count($children), 'reset' => true, 'receiver' => null, 'via' => ['type' => $type, 'precision' => (string) ($site['precision'] ?? ''), 'at' => (string) ($site['at'] ?? ''), 'name' => $name]];
    }

    /**
     * Los puntos de entrada de un evento, una cola o una tarea.
     *
     * @param string $target
     * @return array<string,mixed> {roots, …} o {error}
     */
    private function eventRoots(string $target): array
    {
        $events = $this->flowEvents();
        $roots = [];
        $separator = strrpos($target, ':');
        if ($separator !== false) {
            $context = ltrim(substr($target, 0, $separator), '\\');
            $event = substr($target, $separator + 1);
            $pair = $context . ':' . $event;
            $entry = $events['pairs'][$pair] ?? null;
            $emitted = EventIndex::emits($events, $context, $event);
            if (!is_array($entry) && !$emitted) {
                return ['error' => "«{$pair}» no es un par del índice: nadie lo emite ni lo escucha." . $this->candidatesText($this->eventCandidates($event))];
            }
            $children = [];
            foreach ((array) ($entry['listeners'] ?? []) as $listener) {
                $this->addCallback((array) $listener, self::VIA_EVENT, $pair, 0, null, $children);
            }
            if ((array) ($entry['listeners'] ?? []) === []) {
                $this->counts['eventsWithoutListeners']++;
                $this->addNotSeen(null, null, 'evento', null, "«{$pair}» no tiene escuchador: no se despliega");
            }
            foreach ($children as $child) {
                $roots[] = [(string) $child['id'], (array) $child['via']];
            }
            $emitters = [];
            foreach ((array) ($entry['emitters'] ?? []) as $emitter) {
                $emitters[] = ['at' => $emitter['at'], 'symbol' => $emitter['symbol'], 'precision' => $emitter['precision'], 'calls' => count((array) ($emitter['calls'] ?? []))];
            }
            return ['roots' => $roots, 'emitters' => $emitters, 'emitted' => $emitted];
        }
        foreach ([self::VIA_QUEUE => (array) ($events['queues'][$target]['handlers'] ?? []), self::VIA_TASK => (array) ($events['cronjobs'][$target] ?? [])] as $type => $handlers) {
            if ($handlers === []) {
                continue;
            }
            $children = [];
            foreach ($handlers as $handler) {
                $this->addCallback((array) $handler, $type, $target, 0, null, $children);
            }
            foreach ($children as $child) {
                $roots[] = [(string) $child['id'], (array) $child['via']];
            }
            $emitters = [];
            foreach ((array) ($events['queues'][$target]['emitters'] ?? []) as $emitter) {
                $emitters[] = ['at' => $emitter['at'], 'symbol' => $emitter['symbol'], 'precision' => $emitter['precision']];
            }
            return ['roots' => $roots, 'emitters' => $emitters];
        }
        $candidates = $this->eventCandidates($target);
        if ($candidates === []) {
            return ['error' => "«{$target}» no es un evento, una cola ni una tarea del índice."];
        }
        $this->addNotSeen(null, null, 'evento', null, 'un evento sin contexto no se despliega: pide uno de sus candidatos como «contexto:evento»');
        return ['roots' => [], 'candidates' => $candidates];
    }

    /**
     * Los pares con ese evento (con cuántos emisores y escuchadores) y los emisores «por clase» que lo emiten.
     *
     * @param string $event
     * @return array<int,array<string,mixed>>
     */
    private function eventCandidates(string $event): array
    {
        $events = $this->flowEvents();
        $candidates = [];
        foreach ((array) ($events['pairs'] ?? []) as $pair => $entry) {
            $separator = strrpos((string) $pair, ':');
            if ($separator !== false && substr((string) $pair, $separator + 1) === $event) {
                $candidates[] = ['pair' => $this->shown((string) $pair), 'emitters' => count((array) ($entry['emitters'] ?? [])), 'listeners' => count((array) ($entry['listeners'] ?? []))];
            }
        }
        foreach ((array) ($events['emitters'] ?? []) as $site) {
            if (($site['precision'] ?? null) === EventIndex::BY_CLASS && ($site['event'] ?? null) === $event && is_string($site['byClass'] ?? null)) {
                $candidates[] = ['pair' => '\\' . $site['byClass'] . ' (o una subclase):' . $event, 'at' => $site['at'], 'byClass' => $site['byClass'], 'subclasses' => count((array) ($events['byClass'][$site['byClass']] ?? []))];
            }
        }
        return $candidates;
    }

    /**
     * @param array<int,array<string,mixed>> $candidates
     * @return string
     */
    private function candidatesText(array $candidates): string
    {
        return $candidates === [] ? '' : ' Con ese evento: ' . implode(', ', array_map(fn(array $candidate): string => (string) $candidate['pair'], array_slice($candidates, 0, 10))) . '.';
    }

    /**
     * Los puntos de entrada de un flujo: el código que contiene cada sentencia con `@pcsphp-flujo <nombre>`.
     *
     * @param string $name
     * @return array<string,mixed>
     */
    private function flowRoots(string $name): array
    {
        $marks = $this->sources['marks'] ?? null;
        $marks = is_array($marks) ? $marks : AtlasMarks::collect(AtlasStore::app());
        $roots = [];
        $total = 0;
        foreach ($marks as $file => $fileMarks) {
            foreach ((array) $fileMarks as $mark) {
                if (($mark['type'] ?? null) !== 'flujo' || ($mark['error'] ?? null) !== null) {
                    continue;
                }
                $total++;
                if (!in_array($name, array_map('strval', (array) ($mark['values'] ?? [])), true)) {
                    continue;
                }
                $owner = $this->ownerAt((string) $file, (int) ($mark['line'] ?? 0));
                if ($owner === null) {
                    $this->addNotSeen(null, $file . ':' . (int) ($mark['line'] ?? 0), 'flujo', null, 'la marca está fuera de un método, una función o una closure: no hay paso que la contenga');
                    continue;
                }
                $roots[] = [$owner, ['type' => self::VIA_CALL, 'precision' => '@pcsphp-flujo ' . $name, 'at' => $file . ':' . (int) ($mark['line'] ?? 0)]];
            }
        }
        if ($roots === []) {
            $this->addNotSeen(null, null, 'flujo', null, "ninguna sentencia de src/app lleva @pcsphp-flujo {$name} (marcas de flujo en el árbol: {$total})");
        }
        return ['roots' => $roots, 'flows' => $total];
    }

    //──── Facetas ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Las entradas de una faceta cuyo dueño (el código más interior que contiene su línea) es $id.
     *
     * @param string $facet writes, options, texts, renders, assets o emitters.
     * @param string $id
     * @return array<int,array<string,mixed>>
     */
    private function facetOf(string $facet, string $id): array
    {
        if (!isset($this->byOwner[$facet])) {
            $this->byOwner[$facet] = [];
            foreach ($this->facetItems($facet) as $item) {
                $owner = $this->ownerAt((string) $item['file'], (int) $item['line']);
                if ($owner !== null) {
                    unset($item['file'], $item['line']);
                    $this->byOwner[$facet][$owner][] = $item;
                }
            }
        }
        return $this->byOwner[$facet][$id] ?? [];
    }

    /**
     * Todas las entradas de una faceta, con su archivo y su línea, ya limpias de valores.
     *
     * @param string $facet
     * @return array<int,array<string,mixed>>
     */
    private function facetItems(string $facet): array
    {
        $items = [];
        if ($facet === 'writes') {
            $writes = $this->flowWrites();
            foreach ($writes !== null ? $this->sinksOf($writes) : [] as $sink) {
                $item = ['file' => (string) $sink['file'], 'line' => (int) $sink['line'], 'at' => $sink['file'] . ':' . $sink['line'], 'table' => $sink['table'] ?? null, 'operation' => $sink['operation'], 'precision' => $sink['precision']];
                if (is_array($sink['tables'] ?? null)) {
                    $item['tables'] = array_map('strval', $sink['tables']);
                }
                if (isset($sink['why']) && is_string($sink['why']) && $sink['why'] !== '') {
                    $item['why'] = $this->shown($sink['why']);
                }
                $items[] = $item;
            }
        } elseif ($facet === 'options') {
            $config = $this->flowConfig();
            foreach ($config !== null ? $this->optionsOf($config) : [] as $name => $option) {
                foreach (['lee' => (array) ($option['reads'] ?? []), 'escribe' => (array) ($option['writes'] ?? [])] as $operation => $sites) {
                    foreach ($sites as $site) {
                        $items[] = ['file' => (string) $site['file'], 'line' => (int) $site['line'], 'at' => $site['file'] . ':' . $site['line'], 'option' => (string) $name, 'operation' => $operation, 'precision' => $site['precision'] ?? null, 'form' => $site['form'] ?? null, 'secret' => (bool) ($option['secret'] ?? false)];
                    }
                }
            }
        } elseif ($facet === 'texts') {
            foreach ((array) ($this->flowTexts()['requests'] ?? []) as $request) {
                $key = $request['key'] ?? null;
                $item = ['file' => (string) $request['file'], 'line' => (int) $request['line'], 'at' => $request['file'] . ':' . $request['line'], 'group' => $request['group'] ?? null, 'key' => is_string($key) && AtlasSecrets::credentialLike($key) ? '…' : $key, 'precision' => $request['precision'] ?? null];
                if (isset($request['reason']) && is_string($request['reason'])) {
                    $item['reason'] = $this->shown($request['reason']);
                }
                $items[] = $item;
            }
        } elseif ($facet === 'renders') {
            foreach ((array) ($this->flowViews()['sites'] ?? []) as $site) {
                $item = ['file' => (string) $site['file'], 'line' => (int) $site['line'], 'at' => $site['file'] . ':' . $site['line'], 'family' => $site['family'] ?? null, 'view' => $site['resolved'] ?? null, 'precision' => $site['precision'] ?? null];
                if (isset($site['reason']) && is_string($site['reason'])) {
                    $item['reason'] = $this->shown($site['reason']);
                }
                $items[] = $item;
            }
        } elseif ($facet === 'assets') {
            foreach ((array) ($this->flowAssets()['sites'] ?? []) as $site) {
                $asset = is_string($site['resolved'] ?? null) ? (string) $site['resolved'] : (string) ($site['written'] ?? '');
                $item = ['file' => (string) $site['file'], 'line' => (int) $site['line'], 'at' => $site['file'] . ':' . $site['line'], 'function' => $site['function'] ?? null, 'mode' => $site['mode'] ?? null, 'type' => $site['type'] ?? null, 'asset' => $this->shown(AtlasSecrets::url($asset)), 'precision' => $site['precision'] ?? null, 'exists' => $site['exists'] ?? null];
                if (isset($site['reason']) && is_string($site['reason'])) {
                    $item['reason'] = $this->shown($site['reason']);
                }
                $items[] = $item;
            }
        } elseif ($facet === 'emitters') {
            foreach ((array) ($this->flowEvents()['emitters'] ?? []) as $site) {
                if (($site['outside'] ?? false) !== true) {
                    $items[] = $site + ['file' => (string) $site['file'], 'line' => (int) $site['line']];
                }
            }
        }
        return $items;
    }

    /**
     * Lo que no se ve de un símbolo: escrituras y opciones sin resolver y emisores que no se juzgan.
     *
     * @param string $id
     * @return array<int,array{at:string,what:string,precision:?string,reason:string}>
     */
    private function unseenOf(string $id): array
    {
        if ($this->unseenByOwner === null) {
            $this->unseenByOwner = [];
            $writes = $this->flowWrites();
            foreach ($writes !== null ? $this->unseenWritesOf($writes) : [] as $item) {
                $this->unseenByOwner[(string) $this->ownerAt((string) $item['file'], (int) $item['line'])][] = ['at' => $item['file'] . ':' . $item['line'], 'what' => 'escritura', 'precision' => null, 'reason' => $this->shown((string) $item['written']) . ': ' . $this->shown((string) $item['why'])];
            }
            $config = $this->flowConfig();
            foreach ($config !== null ? $this->unseenOptionsOf($config) : [] as $item) {
                $this->unseenByOwner[(string) $this->ownerAt((string) $item['file'], (int) $item['line'])][] = ['at' => $item['file'] . ':' . $item['line'], 'what' => 'opción', 'precision' => ConfigIndex::DYNAMIC, 'reason' => $this->shown((string) ($item['reason'] ?? ''))];
            }
            foreach ((array) ($this->flowEvents()['notSeen'] ?? []) as $item) {
                [$file, $line] = $this->splitAt((string) ($item['at'] ?? ''));
                $this->unseenByOwner[(string) $this->ownerAt($file, $line)][] = ['at' => (string) $item['at'], 'what' => 'evento', 'precision' => null, 'reason' => $this->shown((string) ($item['reason'] ?? ''))];
            }
        }
        return $this->unseenByOwner[$id] ?? [];
    }

    /**
     * @param WriteSinks $writes
     * @return array<int,array<string,mixed>>
     */
    private function sinksOf(WriteSinks $writes): array
    {
        return $writes->sinks();
    }

    /**
     * @param WriteSinks $writes
     * @return array<int,array{file:string,line:int,caller:string,written:string,why:string}>
     */
    private function unseenWritesOf(WriteSinks $writes): array
    {
        return $writes->unseen();
    }

    /**
     * @param ConfigIndex $config
     * @return array<string,array<string,mixed>>
     */
    private function optionsOf(ConfigIndex $config): array
    {
        return $config->options();
    }

    /**
     * @param ConfigIndex $config
     * @return array<int,array<string,mixed>>
     */
    private function unseenOptionsOf(ConfigIndex $config): array
    {
        return $config->unseen();
    }

    //──── Fuentes ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Si el grafo es el de src/app (entonces lo que falte sale de Atlas).
     *
     * @return bool
     */
    private function isAppGraph(): bool
    {
        return !(($this->sources['graph'] ?? null) instanceof CallGraph) || $this->graph === AtlasStore::app()->graph();
    }

    /**
     * @return array<string,mixed>
     */
    private function flowEvents(): array
    {
        if (!is_array($this->sources['events'] ?? null)) {
            $this->sources['events'] = $this->isAppGraph() ? Atlas::events() : [];
        }
        return (array) $this->sources['events'];
    }

    /**
     * @return array<string,mixed>
     */
    private function flowTexts(): array
    {
        if (!is_array($this->sources['texts'] ?? null)) {
            $this->sources['texts'] = $this->isAppGraph() ? Atlas::textRequests() : [];
        }
        return (array) $this->sources['texts'];
    }

    /**
     * @return array<string,mixed>
     */
    private function flowViews(): array
    {
        if (!is_array($this->sources['views'] ?? null)) {
            $this->sources['views'] = $this->isAppGraph() ? Atlas::views() : [];
        }
        return (array) $this->sources['views'];
    }

    /**
     * @return array<string,mixed>
     */
    private function flowAssets(): array
    {
        if (!is_array($this->sources['assets'] ?? null)) {
            $this->sources['assets'] = $this->isAppGraph() ? Atlas::assets() : [];
        }
        return (array) $this->sources['assets'];
    }

    /**
     * @return ConfigIndex|null
     */
    private function flowConfig(): ?ConfigIndex
    {
        if (!(($this->sources['config'] ?? null) instanceof ConfigIndex) && $this->isAppGraph()) {
            $this->sources['config'] = Atlas::configIndex();
        }
        $config = $this->sources['config'] ?? null;
        return $config instanceof ConfigIndex ? $config : null;
    }

    /**
     * @return WriteSinks|null
     */
    private function flowWrites(): ?WriteSinks
    {
        if (!(($this->sources['writes'] ?? null) instanceof WriteSinks) && $this->isAppGraph()) {
            $this->sources['writes'] = Atlas::writeSinks();
        }
        $writes = $this->sources['writes'] ?? null;
        return $writes instanceof WriteSinks ? $writes : null;
    }

    //──── Entrada de una ruta ──────────────────────────────────────────────────────────────────────

    /**
     * El id del método o de la closure que atiende una ruta (como Atlas::routeHandler), o null con el motivo en notSeen.
     *
     * @param mixed $controller
     * @return string|null
     */
    private function routeHandler(mixed $controller): ?string
    {
        if (is_string($controller) && preg_match('/^([\w\\\\]+)::?(\w+)$/', $controller, $match) === 1) {
            $id = $this->graph->canonicalId($match[1] . '::' . $match[2]);
            if ($id === null) {
                $typeID = $this->graph->typeId($match[1]);
                $id = $typeID !== null ? $this->graph->findMethod($typeID, $match[2]) : null;
            }
            if ($id === null) {
                $this->addNotSeen(null, null, 'llamada', null, 'el método que atiende la ruta no está en el índice: ' . $controller);
            }
            return $id;
        }
        if ($controller instanceof \Closure) {
            //Reflexión sobre la closure ya registrada: archivo y línea, sin ejecutarla.
            $reflection = new \ReflectionFunction($controller);
            $src = rtrim(str_replace('\\', '/', basepath('')), '/');
            $file = str_replace('\\', '/', (string) $reflection->getFileName());
            $id = str_starts_with($file, $src . '/') ? $this->graph->canonicalId(mb_substr($file, mb_strlen($src) + 1) . ':' . $reflection->getStartLine()) : null;
            if ($id === null) {
                $this->addNotSeen(null, null, 'llamada', null, 'la closure que atiende la ruta no está en el índice');
            }
            return $id;
        }
        $this->addNotSeen(null, null, 'llamada', null, 'el controlador de la ruta no es «Clase:metodo» ni una closure');
        return null;
    }

    /**
     * El resumen del acceso de route_explain: sesión, roles registrados, declaración y a qué tipos concede.
     *
     * @param string $route
     * @return array<string,mixed>|null
     */
    private function accessSummary(string $route): ?array
    {
        $explained = Atlas::routeExplain($route);
        if ($explained === null) {
            return null;
        }
        $granted = [];
        foreach ((array) ($explained['types'] ?? []) as $type) {
            $granted[] = ['userType' => $type['userType'], 'name' => $type['name'], 'granted' => $type['granted']];
        }
        return [
            'requireLogin' => $explained['requireLogin'] ?? null,
            'anonymous' => $explained['anonymous'] ?? null,
            'rolesRegistered' => $explained['rolesRegistered'] ?? [],
            'declaration' => is_array($explained['declaration'] ?? null) ? $explained['declaration']['at'] : null,
            'roles' => is_array($explained['roles'] ?? null) ? ['text' => $this->shown((string) $explained['roles']['text']), 'symbol' => $explained['roles']['symbol'], 'at' => $explained['roles']['at']] : null,
            'types' => $granted,
            'more' => 'route_explain da las vías y los puntos de cambio de cada tipo',
        ];
    }

    /**
     * El interruptor de módulo que guarda la ruta (como module_off), o null si su declaración no es de un módulo.
     *
     * @param string $route
     * @return array<string,mixed>|null
     */
    private function moduleSummary(string $route): ?array
    {
        $module = PermissionModel::moduleOfRoute($route);
        if ($module === null) {
            return null;
        }
        $switch = null;
        foreach (Atlas::moduleSwitches()->modules() as $key => $entry) {
            if (strcasecmp((string) ($entry['routesClass'] ?? ''), (string) $module['class']) === 0) {
                $switch = ['switch' => (string) $key, 'declaredAt' => $entry['declaredAt'] ?? null, 'enabled' => $entry['enabled'] ?? null, 'origin' => is_array($entry['origin'] ?? null) ? array_intersect_key($entry['origin'], array_flip(['kind', 'constant', 'file', 'line'])) : null];
                break;
            }
        }
        return ['routesClass' => $module['class'], 'constant' => $module['constant'], 'at' => $module['at']] + ($switch ?? ['switch' => null]);
    }

    //──── Piezas ───────────────────────────────────────────────────────────────────────────────────

    /**
     * El código más interior (método, función, closure o flecha) que contiene una línea de un archivo.
     *
     * @param string $file
     * @param int $line
     * @return string|null
     */
    private function ownerAt(string $file, int $line): ?string
    {
        if ($this->ranges === null) {
            $this->ranges = [];
            foreach ($this->graph->symbols() as $id => $symbol) {
                if (in_array($symbol['kind'] ?? null, self::EXECUTABLE_KINDS, true)) {
                    $this->ranges[(string) $symbol['file']][] = [(int) $symbol['line'], (int) ($symbol['endLine'] ?? $symbol['line']), (string) $id];
                }
            }
        }
        $best = null;
        foreach ($this->ranges[$file] ?? [] as $range) {
            if ($line >= $range[0] && $line <= $range[1] && ($best === null || $range[0] > $best[0] || ($range[0] === $best[0] && $range[1] < $best[1]))) {
                $best = $range;
            }
        }
        return $best !== null ? $best[2] : null;
    }

    /**
     * Las closures y flechas escritas directamente dentro de un símbolo.
     *
     * @param string $id
     * @return string[]
     */
    private function nestedOf(string $id): array
    {
        if ($this->nested === null) {
            $this->nested = [];
            $this->ownerAt('', 0);
            foreach ($this->graph->symbols() as $closure => $symbol) {
                if (!in_array($symbol['kind'] ?? null, [SymbolIndex::KIND_CLOSURE, SymbolIndex::KIND_ARROW], true)) {
                    continue;
                }
                $owner = $this->ownerOutside((string) $symbol['file'], (string) $closure, (int) $symbol['line'], (int) ($symbol['endLine'] ?? $symbol['line']));
                if ($owner !== null) {
                    $this->nested[$owner][] = (string) $closure;
                }
            }
        }
        return $this->nested[$id] ?? [];
    }

    /**
     * El código más interior que contiene entero el rango de otro (para el padre de una closure).
     *
     * @param string $file
     * @param string $self
     * @param int $from
     * @param int $to
     * @return string|null
     */
    private function ownerOutside(string $file, string $self, int $from, int $to): ?string
    {
        $best = null;
        foreach ($this->ranges[$file] ?? [] as $range) {
            if ($range[2] !== $self && $range[0] <= $from && $range[1] >= $to && ($best === null || $range[0] > $best[0] || ($range[0] === $best[0] && $range[1] < $best[1]))) {
                $best = $range;
            }
        }
        return $best !== null ? $best[2] : null;
    }

    /**
     * La closure o flecha que empieza en la línea de una llamada (o hasta LISTENER_LINES después).
     *
     * @param string $at
     * @return string|null
     */
    private function callbackAt(string $at): ?string
    {
        [$file, $line] = $this->splitAt($at);
        $this->ownerAt($file, $line);
        $best = null;
        foreach ($this->ranges[$file] ?? [] as $range) {
            $kind = $this->graph->symbol($range[2])['kind'] ?? null;
            if (in_array($kind, [SymbolIndex::KIND_CLOSURE, SymbolIndex::KIND_ARROW], true) && $range[0] >= $line && $range[0] <= $line + self::LISTENER_LINES && ($best === null || $range[0] < $best[0])) {
                $best = $range;
            }
        }
        return $best !== null ? $best[2] : null;
    }

    /**
     * La clase del objeto tras seguir una arista: la misma si la llamada la conserva, la del receptor si no.
     *
     * @param array<string,mixed> $edge
     * @param string|null $receiver
     * @return string|null
     */
    private function receiverAfter(array $edge, ?string $receiver): ?string
    {
        if ($receiver !== null && preg_match(self::SAME_RECEIVER_PATTERN, (string) ($edge['written'] ?? '')) === 1) {
            return $receiver;
        }
        if (is_string($edge['receiverClass'] ?? null)) {
            return (string) $edge['receiverClass'];
        }
        return ($edge['kind'] ?? null) === 'new' && is_string($edge['class'] ?? null) ? (string) $edge['class'] : null;
    }

    /**
     * Cómo se llegó a un paso: «llamada», o el primer evento, cola o tarea del camino desde su raíz.
     *
     * @param array<int,array<string,mixed>> $steps número => paso
     * @param int $number
     * @return string
     */
    private function reachedThrough(array $steps, int $number): string
    {
        $through = self::VIA_CALL;
        for ($current = $number; isset($steps[$current]); $current = (int) ($steps[$current]['parent'] ?? 0)) {
            $type = (string) ($steps[$current]['via']['type'] ?? self::VIA_CALL);
            $through = $type !== self::VIA_CALL ? $type : $through;
        }
        return $through;
    }

    /**
     * @param string|null $symbol El símbolo del paso (el número se pone al pintar).
     * @param string|null $at
     * @param string $what
     * @param string|null $precision
     * @param string $reason
     * @return void
     */
    private function addNotSeen(?string $symbol, ?string $at, string $what, ?string $precision, string $reason): void
    {
        $this->notSeen[] = ['step' => null, 'symbol' => $symbol, 'at' => $at, 'what' => $what, 'precision' => $precision, 'reason' => $reason];
    }

    /**
     * @param string $id
     * @return string|null
     */
    private function declaredAt(string $id): ?string
    {
        $symbol = $this->graph->symbol($id);
        return $symbol !== null && isset($symbol['file']) ? $symbol['file'] . ':' . (int) ($symbol['line'] ?? 0) : null;
    }

    /**
     * @param string $at `archivo:línea`
     * @return int
     */
    private function lineOf(string $at): int
    {
        return $this->splitAt($at)[1];
    }

    /**
     * @param string $at
     * @return array{0:string,1:int}
     */
    private function splitAt(string $at): array
    {
        $separator = strrpos($at, ':');
        return $separator === false ? [$at, 0] : [substr($at, 0, $separator), (int) substr($at, $separator + 1)];
    }

    /**
     * La primera frase de un resumen, sin valores.
     *
     * @param string $summary
     * @return string
     */
    private function firstSentence(string $summary): string
    {
        $summary = trim((string) preg_replace('/\s+/', ' ', $summary));
        $first = preg_split('/(?<=[.!?])\s/', $summary, 2);
        return $this->shown(is_array($first) && isset($first[0]) ? $first[0] : $summary);
    }

    /**
     * Un texto que copia código, sin valores: AtlasSecrets::hideValues() y, además, «…» en cada palabra con forma de
     * credencial (un resumen no lleva comillas).
     *
     * @param string $text
     * @return string
     */
    private function shown(string $text): string
    {
        $text = AtlasSecrets::hideValues($text);
        return (string) preg_replace_callback('/[^\s\'"(),;]+/', fn(array $match): string => AtlasSecrets::credentialLike($match[0]) ? '…' : $match[0], $text);
    }
}
