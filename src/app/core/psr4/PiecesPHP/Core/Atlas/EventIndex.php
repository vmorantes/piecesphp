<?php

/**
 * EventIndex.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * EventIndex - Los eventos, la cola y las tareas programadas del mapa del código (ADR 0091, R6b), derivados del grafo y
 * leídos por tokens sin ejecutar nada.
 *
 * Un SITIO es una llamada exacta (o anotada) del grafo a una de estas API, fuera de su propia clase:
 *  - «despachador»: BaseEventDispatcher::dispatch() y defaultDispatch() emiten; listen() y defaultListen() escuchan;
 *  - «cola»: QueueTask::dispatch() emite y QueueTask::make() (o `new QueueTask`) es el manejador;
 *  - «tarea»: CronJobTask::make() (o `new CronJobTask`), un punto de entrada que lanza el ejecutor de tareas.
 * Una llamada «por nombre» a make() o dispatch() no es un sitio (el grafo no sabe de qué clase es): va a notSeen.
 *
 * Precisión del par contexto:evento de un sitio: «literal»; «constante» (también la de DEFAULT_EVENTS por su nombre);
 * «por clase» (`get_class($this)` o `static::class`: el contexto es la clase del receptor; un emisor así se despliega,
 * solo para los pares con escuchador, por el `receiverClass` de las aristas que llaman a su método o a uno que lo
 * sobrescribe en una subclase, que se da por que llama a parent); «vivo» (un escuchador dinámico que casa, sin
 * ambigüedad, con lo registrado al arrancar, leído por reflexión sin invocar nada: live()); «anotada»
 * (`@pcsphp-escucha contexto:evento` sobre un listen dinámico); «dinámica» (con su motivo). Un listen() sin contexto
 * toma uniqid() y nunca se despacha: sale con `noContext`.
 *
 * Los emisores de src/index.php están fuera del universo del atlas: se leen por tokens SOLO de ese archivo
 * (outsideUniverse) y cuentan como emisores de su par.
 *
 * API: EventIndex::build(CallGraph $graph, string $root, ?TokenIndex $tokens = null, ?array $live = null): array con
 *  - emitters[] y listeners[] = {file, line, at, symbol, kind, api, context, event, pairs[], precision, reason, dynamic,
 *    noContext, conditional, outside}; los emisores «por clase», además, `byClass` (la clase del método que despacha);
 *  - pairs[contexto:evento] = {emitters[], listeners[]}: un emisor «por clase» lleva `class` y `calls[]` ({at, symbol});
 *  - queues[nombre] = {emitters[], handlers[]}; cronjobs[nombre] = [sitios];
 *  - catalog (DEFAULT_EVENTS por tokens: nombre => {event, context}) y catalogReason; byClass[clase] = sus subclases;
 *  - outsideUniverse[], unresolved[], notSeen[], marks[], coverage, milliseconds.
 * live() lee lo registrado al arrancar; failures() da los fallos de la comprobación 74 de eventos. Nada se persiste.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class EventIndex
{
    const LITERAL = 'literal';
    const CONSTANT = 'constante';
    const BY_CLASS = 'por clase';
    const LIVE = 'vivo';
    const ANNOTATED = 'anotada';
    const DYNAMIC = 'dinámica';

    const PRECISIONS = [self::LITERAL, self::CONSTANT, self::BY_CLASS, self::LIVE, self::ANNOTATED, self::DYNAMIC];

    const KIND_DISPATCHER = 'despachador';
    const KIND_QUEUE = 'cola';
    const KIND_TASK = 'tarea';

    const ROLE_EMITTER = 'emisor';
    const ROLE_LISTENER = 'escuchador';

    const DISPATCHER_CLASS = 'PiecesPHP\\Core\\BaseEventDispatcher';
    const QUEUE_CLASS = 'PiecesPHP\\Terminal\\QueueTask';
    const CRON_CLASS = 'PiecesPHP\\Terminal\\CronJobTask';

    /**
     * Las API que son sitios: clase => método en minúsculas => [rol, tipo, parámetros en su orden].
     */
    const APIS = [
        self::DISPATCHER_CLASS => [
            'dispatch' => [self::ROLE_EMITTER, self::KIND_DISPATCHER, ['context', 'event', 'payload']],
            'defaultdispatch' => [self::ROLE_EMITTER, self::KIND_DISPATCHER, ['defaultEventName', 'payload']],
            'listen' => [self::ROLE_LISTENER, self::KIND_DISPATCHER, ['event', 'callback', 'context']],
            'defaultlisten' => [self::ROLE_LISTENER, self::KIND_DISPATCHER, ['defaultEventName', 'callback']],
        ],
        self::QUEUE_CLASS => [
            'dispatch' => [self::ROLE_EMITTER, self::KIND_QUEUE, ['name', 'data', 'maxAttempts', 'scheduledAt']],
            'make' => [self::ROLE_LISTENER, self::KIND_QUEUE, ['name', 'taskHandler']],
            '__construct' => [self::ROLE_LISTENER, self::KIND_QUEUE, ['name', 'taskHandler']],
        ],
        self::CRON_CLASS => [
            'make' => [self::ROLE_LISTENER, self::KIND_TASK, ['name', 'taskHandler']],
            '__construct' => [self::ROLE_LISTENER, self::KIND_TASK, ['name', 'taskHandler']],
        ],
    ];

    /**
     * La constante con el catálogo de eventos por defecto.
     */
    const CATALOG_CONSTANT = self::DISPATCHER_CLASS . '::DEFAULT_EVENTS';

    /**
     * El archivo de fuera del universo cuyos emisores se leen por tokens, relativo a la raíz.
     */
    const OUTSIDE_FILE = 'index.php';

    /**
     * El tipo de marca que anota un escuchador.
     */
    const MARK_TYPE = 'escucha';

    /**
     * La forma de un valor de `@pcsphp-escucha`: `contexto:evento`, con el contexto de clase como `\Clase`.
     */
    const MARK_VALUE_PATTERN = '/^(\\\\[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*|[\w.-]+):([\w.-]+)$/';

    /**
     * Las formas escritas de un contexto que es la clase del objeto (sin espacios).
     */
    const BY_CLASS_FORMS = ['get_class($this)', 'static::class', '$this::class', 'get_called_class()'];

    /**
     * Un contexto que da uniqid() (13 hexadecimales): el de un listen() sin contexto.
     */
    const UNIQID_PATTERN = '/^[0-9a-f]{13}$/';

    /**
     * Los canarios, por símbolo: la 74 y la suite comprueban que el índice del árbol los sigue dando así.
     */
    const CANARY_LITERAL = ['symbol' => 'Terminal\\Tasks\\DbBackupTask::main', 'role' => self::ROLE_EMITTER, 'pair' => 'Backups:BackupCreated', 'precision' => self::LITERAL];
    const CANARY_DEFAULT = ['file' => 'app/core/extensions/add-dynamic-translations.php', 'role' => self::ROLE_EMITTER, 'pair' => 'AddDynamicTransaltions:added', 'precision' => self::CONSTANT];
    const CANARY_BY_CLASS = ['symbol' => 'PiecesPHP\\Core\\BaseEntityMapper::update', 'role' => self::ROLE_EMITTER, 'pair' => 'Publications\\Mappers\\PublicationMapper:updated', 'precision' => self::BY_CLASS, 'call' => 'Publications\\Controllers\\PublicationsController::action'];
    const CANARY_INIT_ROUTES = ['file' => 'app/config/config.php', 'role' => self::ROLE_LISTENER, 'pair' => 'AppRoutes:InitRoutes', 'precision' => self::CONSTANT, 'emitterFile' => self::OUTSIDE_FILE];
    const CANARY_LIVE = ['symbol' => 'SystemApprovals\\Util\\SystemApprovalManager::__construct', 'role' => self::ROLE_LISTENER, 'event' => 'updated', 'precision' => self::LIVE, 'configurations' => 'app/classes/SystemApprovals/Util/configurations.php'];
    const CANARY_QUEUE = ['emitter' => 'PiecesPHP\\Core\\TestQueueRequest::handle', 'handlerFile' => 'app/core/extensions/queues.php', 'name' => 'PiecesPHP\\Core\\TestQueueRequest::QUEUE_NAME'];

    /**
     * Los canarios, en el orden en que canaryFailures() los mira.
     */
    const CANARIES = ['literal' => self::CANARY_LITERAL, 'default' => self::CANARY_DEFAULT, 'byClass' => self::CANARY_BY_CLASS, 'initRoutes' => self::CANARY_INIT_ROUTES, 'live' => self::CANARY_LIVE, 'queue' => self::CANARY_QUEUE];

    private CallGraph $graph;

    private string $root;

    private ?TokenIndex $tokens;

    /**
     * @var array<string,mixed>|null
     */
    private ?array $live;

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $sites = [];

    /**
     * @var array<string,array{at:string,symbol:string,apis:string[],reason:string}> archivo:línea y método => lo no visto
     */
    private array $notSeen = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $marks = [];

    /**
     * @var array<string,array{event:string,context:string}>
     */
    private array $catalog = [];

    private ?string $catalogReason = null;

    /**
     * @var array<string,array<string,mixed>> archivo => tokens y emparejamiento
     */
    private array $fileData = [];

    /**
     * @param CallGraph $graph
     * @param string $root
     * @param TokenIndex|null $tokens
     * @param array<string,mixed>|null $live
     */
    private function __construct(CallGraph $graph, string $root, ?TokenIndex $tokens, ?array $live)
    {
        $this->graph = $graph;
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->tokens = $tokens;
        $this->live = $live;
    }

    /**
     * Los eventos, la cola y las tareas de `$root/app` (más los emisores de `$root/index.php`), sin persistir nada.
     *
     * @param CallGraph $graph El grafo de los mismos archivos (AtlasStore), nombrados respecto de $root.
     * @param string $root La carpeta respecto de la que se nombran los archivos (src/ en la app).
     * @param TokenIndex|null $tokens El índice de tokens de esa misma carpeta, para las constantes; sin él solo se
     *                                resuelven los literales.
     * @param array<string,mixed>|null $live Lo de live(): sin él no hay precisión «vivo».
     * @return array<string,mixed>
     */
    public static function build(CallGraph $graph, string $root, ?TokenIndex $tokens = null, ?array $live = null): array
    {
        $started = hrtime(true);
        $index = new self($graph, $root, $tokens, $live);
        $index->readCatalog();
        $index->readSites();
        $index->readOutside();
        $index->applyMarks();
        $index->applyLive();
        return $index->result((hrtime(true) - $started) / 1e6);
    }

    /**
     * Lo registrado al arrancar, sin invocar nada: los escuchadores de BaseEventDispatcher (por reflexión, solo cuántos),
     * DEFAULT_EVENTS, y los nombres de los manejadores de la cola y de las tareas programadas.
     *
     * @return array{listeners:array<string,array<string,int>>,defaultEvents:array<string,mixed>,queues:string[],cronjobs:string[]}
     */
    public static function live(): array
    {
        $listeners = [];
        $registered = (new \ReflectionProperty(\PiecesPHP\Core\BaseEventDispatcher::class, 'listeners'))->getValue();
        foreach (is_array($registered) ? $registered : [] as $context => $events) {
            foreach (is_array($events) ? $events : [] as $event => $callbacks) {
                $listeners[(string) $context][(string) $event] = is_array($callbacks) ? count($callbacks) : 0;
            }
        }
        return [
            'listeners' => $listeners,
            'defaultEvents' => \PiecesPHP\Core\BaseEventDispatcher::DEFAULT_EVENTS,
            'queues' => array_map('strval', array_keys(\PiecesPHP\Terminal\QueueTask::getQueueHandlers())),
            'cronjobs' => array_map('strval', array_keys(\PiecesPHP\Terminal\CronJobTask::getCronJobs())),
        ];
    }

    /**
     * Los fallos de la comprobación 74 de eventos: un escuchador vivo sin sitio, un listen() sin contexto,
     * DEFAULT_EVENTS distinto del vivo, y la cola o las tareas distintas de lo registrado. Una tarea o un manejador
     * dentro de una condición que no se registró es INFO (un módulo apagado). Pura: no lee el disco.
     *
     * @param array<string,mixed> $index Lo de build(), hecho con lo vivo.
     * @param array<string,mixed> $live Lo de live().
     * @return array{failures:string[],info:string[]}
     */
    public static function failures(array $index, array $live): array
    {
        $failures = [];
        $info = [];
        $listeners = array_values(array_filter((array) ($index['listeners'] ?? []), fn($site): bool => is_array($site) && ($site['kind'] ?? null) === self::KIND_DISPATCHER));
        $covered = [];
        $noContextEvents = [];
        foreach ($listeners as $site) {
            foreach ((array) ($site['pairs'] ?? []) as $pair) {
                $covered[(string) $pair] = true;
            }
            if (!empty($site['noContext'])) {
                $noContextEvents[(string) ($site['event'] ?? '')] = true;
                $failures[] = "{$site['at']}: listen() sin contexto: toma uniqid() y nunca se despacha";
            }
        }
        foreach ((array) ($live['listeners'] ?? []) as $context => $events) {
            foreach ((array) $events as $event => $count) {
                $pair = $context . ':' . $event;
                if (isset($covered[$pair]) || (preg_match(self::UNIQID_PATTERN, (string) $context) === 1 && isset($noContextEvents[(string) $event]))) {
                    continue;
                }
                $failures[] = "escuchador vivo sin sitio: {$pair} ({$count}); ningún listen() del árbol lo registra por tokens, por marca ni por lo vivo";
            }
        }
        $catalog = self::normalizeCatalog($index['catalog'] ?? null);
        $liveCatalog = self::normalizeCatalog($live['defaultEvents'] ?? null);
        if ($catalog === null || $liveCatalog === null || $catalog !== $liveCatalog) {
            $reason = is_string($index['catalogReason'] ?? null) ? ' (' . $index['catalogReason'] . ')' : '';
            $failures[] = 'DEFAULT_EVENTS por tokens no es el vivo' . $reason . ': índice ' . json_encode($catalog, \JSON_UNESCAPED_UNICODE) . ', vivo ' . json_encode($liveCatalog, \JSON_UNESCAPED_UNICODE);
        }
        foreach (['queues' => ['handlers', 'manejador de la cola'], 'cronjobs' => ['', 'tarea programada']] as $key => [$list, $what]) {
            $sitesByName = [];
            foreach ((array) ($index[$key] ?? []) as $name => $entry) {
                $sitesByName[(string) $name] = $list !== '' ? (array) ($entry[$list] ?? []) : (array) $entry;
            }
            $sitesByName = array_filter($sitesByName, fn(array $sites): bool => $sites !== []);
            $liveNames = array_map('strval', (array) ($live[$key] ?? []));
            foreach ($liveNames as $name) {
                if (!isset($sitesByName[$name])) {
                    $failures[] = "{$what} viva sin sitio: «{$name}»";
                }
            }
            foreach ($sitesByName as $name => $sites) {
                if (in_array($name, $liveNames, true)) {
                    continue;
                }
                $conditional = array_filter($sites, fn($site): bool => is_array($site) && !empty($site['conditional'])) !== [];
                $where = implode(', ', array_map(fn($site): string => (string) (is_array($site) ? ($site['at'] ?? '') : ''), $sites));
                if ($conditional) {
                    $info[] = "{$what} «{$name}» ({$where}) no está registrada: va dentro de una condición";
                } else {
                    $failures[] = "{$what} «{$name}» ({$where}) no está entre las registradas al arrancar";
                }
            }
            foreach ((array) ($index['unresolved'] ?? []) as $site) {
                if (is_array($site) && ($site['kind'] ?? null) === ($key === 'queues' ? self::KIND_QUEUE : self::KIND_TASK) && ($site['role'] ?? null) === self::ROLE_LISTENER) {
                    $failures[] = "{$site['at']}: {$what} con nombre que no se resuelve: " . (string) ($site['reason'] ?? '');
                }
            }
        }
        return ['failures' => $failures, 'info' => $info];
    }

    /**
     * Los canarios que no aplican con lo vivo, con su motivo: «byClass» si su par no tiene escuchador registrado al
     * arrancar (Publications o SystemApprovals apagados), y «live» si nadie escucha su evento. Pura.
     *
     * @param array<string,mixed>|null $live Lo de live(); null, todos aplican.
     * @return array<string,string> canario => motivo
     */
    public static function canariesNotApplicable(?array $live): array
    {
        if ($live === null) {
            return [];
        }
        $listeners = (array) ($live['listeners'] ?? []);
        $notApplicable = [];
        $separator = (int) strrpos(self::CANARY_BY_CLASS['pair'], ':');
        $context = substr(self::CANARY_BY_CLASS['pair'], 0, $separator);
        $event = substr(self::CANARY_BY_CLASS['pair'], $separator + 1);
        if ((int) ($listeners[$context][$event] ?? 0) === 0) {
            $notApplicable['byClass'] = 'NO APLICA: el par ' . self::CANARY_BY_CLASS['pair'] . ' no tiene escuchador registrado al arrancar (su módulo o el que lo escucha, apagado)';
        }
        $heard = false;
        foreach ($listeners as $events) {
            $heard = $heard || (int) (((array) $events)[self::CANARY_LIVE['event']] ?? 0) > 0;
        }
        if (!$heard) {
            $notApplicable['live'] = 'NO APLICA: nadie escucha «' . self::CANARY_LIVE['event'] . '» al arrancar (' . self::CANARY_LIVE['symbol'] . ' no registra nada: su módulo, apagado)';
        }
        return $notApplicable;
    }

    /**
     * Los canarios que no da el índice: cada uno, por símbolo (o por archivo, si el sitio es de una closure), con su par
     * y su precisión. Pura. Lo que no aplica con lo vivo (canariesNotApplicable(): el par de byClass y el vivo) no se mira;
     * el emisor «por clase» de BaseEntityMapper sí.
     *
     * @param array<string,mixed> $index Lo de build(), hecho con lo vivo.
     * @param string|null $queueName El valor de TestQueueRequest::QUEUE_NAME; null no mira la cola.
     * @param string[]|null $configuredMappers Los mappers de los manejadores de configurations.php; null no los coteja.
     * @param array<string,mixed>|null $live Lo de live(); null, todos los canarios aplican.
     * @return string[]
     */
    public static function canaryFailures(array $index, ?string $queueName = null, ?array $configuredMappers = null, ?array $live = null): array
    {
        $failures = [];
        $skip = self::canariesNotApplicable($live);
        foreach (['literal', 'default', 'byClass', 'initRoutes'] as $name) {
            $canary = self::CANARIES[$name];
            $where = $canary['symbol'] ?? $canary['file'] ?? '';
            $found = array_filter(self::canarySites($index, $canary), fn(array $site): bool => $site['precision'] === $canary['precision'] && ($canary['precision'] === self::BY_CLASS ? $site['event'] === explode(':', $canary['pair'])[1] : in_array($canary['pair'], (array) $site['pairs'], true)));
            if ($found === []) {
                $failures[] = "canario {$name}: {$where} ya no da el par {$canary['pair']} con precisión «{$canary['precision']}»";
            }
        }
        $byClass = array_filter((array) ($index['pairs'][self::CANARY_BY_CLASS['pair']]['emitters'] ?? []), fn($emitter): bool => is_array($emitter) && ($emitter['symbol'] ?? null) === self::CANARY_BY_CLASS['symbol']
            && in_array(self::CANARY_BY_CLASS['call'], array_column((array) ($emitter['calls'] ?? []), 'symbol'), true));
        if ($byClass === [] && !isset($skip['byClass'])) {
            $failures[] = 'canario byClass: ' . self::CANARY_BY_CLASS['call'] . ' ya no llega por su update() al par ' . self::CANARY_BY_CLASS['pair'];
        }
        $outside = array_filter((array) ($index['pairs'][self::CANARY_INIT_ROUTES['pair']]['emitters'] ?? []), fn($emitter): bool => is_array($emitter) && !empty($emitter['outside']) && str_starts_with((string) ($emitter['at'] ?? ''), self::CANARY_INIT_ROUTES['emitterFile'] . ':'));
        if ($outside === []) {
            $failures[] = 'canario initRoutes: el par ' . self::CANARY_INIT_ROUTES['pair'] . ' ya no tiene su emisor fuera del universo (src/' . self::CANARY_INIT_ROUTES['emitterFile'] . ')';
        }
        $liveSites = array_values(array_filter(self::canarySites($index, self::CANARY_LIVE), fn(array $site): bool => $site['precision'] === self::LIVE && $site['event'] === self::CANARY_LIVE['event']));
        if (isset($skip['live'])) {
            $liveSites = null;
        }
        if ($liveSites === []) {
            $failures[] = 'canario live: ' . self::CANARY_LIVE['symbol'] . ' ya no se resuelve por lo vivo';
        } elseif ($liveSites !== null && $configuredMappers !== null) {
            $expected = array_map(fn(string $mapper): string => ltrim($mapper, '\\') . ':' . self::CANARY_LIVE['event'], $configuredMappers);
            $pairs = (array) $liveSites[0]['pairs'];
            sort($expected);
            sort($pairs);
            if ($expected !== $pairs) {
                $failures[] = 'canario live: sus pares ' . json_encode($pairs, \JSON_UNESCAPED_SLASHES) . ' no son los mappers de ' . self::CANARY_LIVE['configurations'] . ' ' . json_encode($expected, \JSON_UNESCAPED_SLASHES);
            }
        }
        if ($queueName !== null) {
            $queue = (array) ($index['queues'][$queueName] ?? []);
            $emitter = in_array(self::CANARY_QUEUE['emitter'], array_column((array) ($queue['emitters'] ?? []), 'symbol'), true);
            $handler = array_filter(array_column((array) ($queue['handlers'] ?? []), 'at'), fn($at): bool => str_starts_with((string) $at, self::CANARY_QUEUE['handlerFile'] . ':')) !== [];
            if (!$emitter || !$handler) {
                $failures[] = "canario queue: la cola «{$queueName}» ya no une " . self::CANARY_QUEUE['emitter'] . ' con su manejador de ' . self::CANARY_QUEUE['handlerFile'];
            }
        }
        return $failures;
    }

    /**
     * Los sitios de un canario: por su símbolo o, si no lo tiene, por su archivo.
     *
     * @param array<string,mixed> $index
     * @param array<string,string> $canary
     * @return array<int,array<string,mixed>>
     */
    private static function canarySites(array $index, array $canary): array
    {
        return array_values(array_filter(
            (array) ($index[$canary['role'] === self::ROLE_EMITTER ? 'emitters' : 'listeners'] ?? []),
            fn($site): bool => is_array($site) && (isset($canary['symbol']) ? ($site['symbol'] ?? null) === $canary['symbol'] : ($site['file'] ?? null) === ($canary['file'] ?? null))
        ));
    }

    /**
     * Un valor de `@pcsphp-escucha` partido en contexto (sin la `\` de una clase) y evento, o null si está mal formado.
     *
     * @param string $value
     * @return array{context:string,event:string,class:bool}|null
     */
    public static function parseMarkValue(string $value): ?array
    {
        if (preg_match(self::MARK_VALUE_PATTERN, $value, $match) !== 1) {
            return null;
        }
        return ['context' => ltrim($match[1], '\\'), 'event' => $match[2], 'class' => str_starts_with($match[1], '\\')];
    }

    /**
     * Si alguien emite el par: un emisor del par (también fuera del universo) o uno «por clase» de una clase de la que
     * el contexto es subclase. Pura.
     *
     * @param array<string,mixed> $index Lo de build().
     * @param string $context
     * @param string $event
     * @return bool
     */
    public static function emits(array $index, string $context, string $event): bool
    {
        if (((array) ($index['pairs'][$context . ':' . $event]['emitters'] ?? [])) !== []) {
            return true;
        }
        foreach ((array) ($index['emitters'] ?? []) as $site) {
            if (!is_array($site) || ($site['precision'] ?? null) !== self::BY_CLASS || ($site['event'] ?? null) !== $event || !is_string($site['byClass'] ?? null)) {
                continue;
            }
            $family = array_map('strtolower', [$site['byClass'], ...(array) ($index['byClass'][$site['byClass']] ?? [])]);
            if (in_array(strtolower($context), $family, true)) {
                return true;
            }
        }
        return false;
    }

    //──── Construcción ────────────────────────────────────────────────────────────────────────────

    /**
     * DEFAULT_EVENTS por tokens: nombre => {event, context}.
     *
     * @return void
     */
    private function readCatalog(): void
    {
        $value = $this->constantValue(self::CATALOG_CONSTANT);
        $catalog = self::normalizeCatalog($value['resolved'] ? $value['value'] : null);
        if ($catalog === null) {
            $this->catalogReason = $value['resolved'] ? 'no tiene la forma nombre => {event, context}' : (string) $value['reason'];
            return;
        }
        $this->catalog = $catalog;
    }

    /**
     * Los sitios: las aristas exactas o anotadas hacia las API, fuera de su propia clase.
     *
     * @return void
     */
    private function readSites(): void
    {
        $seen = [];
        foreach (self::APIS as $class => $methods) {
            foreach ($methods as $method => [$role, $kind, $parameters]) {
                $id = $this->graph->canonicalId($class . '::' . $method);
                if ($id === null) {
                    continue;
                }
                foreach ($this->graph->callers($id) as $edge) {
                    $from = (string) ($edge['from'] ?? '');
                    if (str_starts_with(strtolower($from), strtolower($class) . '::')) {
                        continue;
                    }
                    $precision = (string) ($edge['precision'] ?? '');
                    if (!in_array($precision, [CallGraph::EXACT, CallGraph::ANNOTATED], true) || ($edge['to'] ?? null) !== $id && !in_array($id, (array) ($edge['targets'] ?? []), true)) {
                        $at = (string) ($edge['at'] ?? '');
                        $this->notSeen[$at . "\0" . $method] ??= ['at' => $at, 'symbol' => $from, 'apis' => [], 'reason' => "llamada {$precision} a {$method}(): el grafo no sabe de qué clase es; no se cuenta"];
                        $this->notSeen[$at . "\0" . $method]['apis'][] = $this->apiName($class, $method);
                        continue;
                    }
                    $key = $edge['at'] . "\0" . $from . "\0" . $method;
                    $seen[$key] = ($seen[$key] ?? 0) + 1;
                    $this->sites[] = $this->site($edge, $class, $method, $role, $kind, $parameters, $seen[$key] - 1);
                }
            }
        }
    }

    /**
     * Un sitio desde su arista.
     *
     * @param array<string,mixed> $edge
     * @param string $class
     * @param string $method
     * @param string $role
     * @param string $kind
     * @param string[] $parameters
     * @param int $nth Cuántas llamadas iguales hay antes en la misma línea.
     * @return array<string,mixed>
     */
    private function site(array $edge, string $class, string $method, string $role, string $kind, array $parameters, int $nth): array
    {
        [$file, $line] = self::splitAt((string) $edge['at']);
        $site = [
            'file' => $file,
            'line' => $line,
            'at' => $file . ':' . $line,
            'symbol' => (string) $edge['from'],
            'kind' => $kind,
            'role' => $role,
            'api' => $this->apiName($class, $method),
            'context' => null,
            'event' => null,
            'pairs' => [],
            'precision' => self::DYNAMIC,
            'reason' => null,
            'dynamic' => false,
            'noContext' => false,
            'conditional' => false,
            'outside' => false,
        ];
        $data = $this->data($file);
        $call = $data !== null ? $this->locateCall($data, $line, $method === '__construct' ? null : $method, $nth) : null;
        if ($data === null || $call === null) {
            return $this->unresolvedSite($site, 'no se encontró la llamada en los tokens de su línea');
        }
        $arguments = $this->arguments($data, $call['open'], $parameters);
        $site['conditional'] = $this->insideCondition($data, $call['name']);
        return $this->resolve($site, $file, $data, $arguments, $method, $this->ownerClass((string) $edge['from']));
    }

    /**
     * Resuelve el contexto y el evento de un sitio por sus argumentos.
     *
     * @param array<string,mixed> $site
     * @param string $file
     * @param array<string,mixed> $data
     * @param array<string,array{0:int,1:int}> $arguments nombre => [inicio, fin)
     * @param string $method
     * @param string|null $owner La clase del método que llama.
     * @return array<string,mixed>
     */
    private function resolve(array $site, string $file, array $data, array $arguments, string $method, ?string $owner): array
    {
        $kind = $site['kind'];
        if ($kind !== self::KIND_DISPATCHER) {
            $name = $this->value($file, $data, $arguments['name'] ?? null);
            $site['context'] = $kind;
            $site['contextText'] = $kind;
            $site['eventText'] = $name['text'];
            if ($name['precision'] === null) {
                return $this->unresolvedSite($site, 'el nombre: ' . $name['reason']);
            }
            $site['event'] = $name['value'];
            $site['precision'] = $name['precision'];
            return $site;
        }
        if ($method === 'defaultdispatch' || $method === 'defaultlisten') {
            $name = $this->value($file, $data, $arguments['defaultEventName'] ?? null);
            $site['eventText'] = $name['text'];
            if ($name['precision'] === null) {
                return $this->unresolvedSite($site, 'el nombre del evento por defecto: ' . $name['reason']);
            }
            $entry = $this->catalog[$name['value']] ?? null;
            if ($entry === null) {
                return $this->unresolvedSite($site, "«{$name['value']}» no está en DEFAULT_EVENTS" . ($this->catalogReason !== null ? " ({$this->catalogReason})" : '') . ': en ejecución no hace nada');
            }
            $site['context'] = $entry['context'];
            $site['event'] = $entry['event'];
            $site['defaultEvent'] = $name['value'];
            $site['pairs'] = [$entry['context'] . ':' . $entry['event']];
            $site['precision'] = self::CONSTANT;
            return $site;
        }
        $event = $this->value($file, $data, $arguments['event'] ?? null);
        $site['eventText'] = $event['text'];
        if ($method === 'listen' && !isset($arguments['context'])) {
            $site['noContext'] = true;
            $site['contextText'] = '';
            $site['event'] = $event['value'];
            return $this->unresolvedSite($site, 'sin contexto: listen() toma uniqid() y este escuchador nunca se despacha');
        }
        $context = $this->value($file, $data, $arguments['context'] ?? null, $owner);
        $site['contextText'] = $context['text'];
        $site['event'] = $event['value'];
        $site['context'] = $context['value'];
        if ($context['precision'] === null || $event['precision'] === null) {
            $site['dynamic'] = true;
            return $this->unresolvedSite($site, implode('; ', array_filter([
                $context['precision'] === null ? 'el contexto: ' . $context['reason'] : null,
                $event['precision'] === null ? 'el evento: ' . $event['reason'] : null,
            ])));
        }
        if ($context['precision'] === self::BY_CLASS) {
            $site['byClass'] = $context['value'];
            $site['context'] = null;
            $site['precision'] = self::BY_CLASS;
            return $site;
        }
        $site['pairs'] = [$context['value'] . ':' . $event['value']];
        $site['precision'] = in_array(self::CONSTANT, [$context['precision'], $event['precision']], true) ? self::CONSTANT : self::LITERAL;
        return $site;
    }

    /**
     * Los emisores y escuchadores de src/index.php, por tokens de ese archivo solo (fuera del universo del atlas).
     *
     * @return void
     */
    private function readOutside(): void
    {
        $code = @file_get_contents($this->root . '/' . self::OUTSIDE_FILE);
        if (!is_string($code)) {
            return;
        }
        $data = self::tokenData(\PhpToken::tokenize($code));
        $tokens = $data['tokens'];
        $count = count($tokens);
        $uses = [];
        $namespace = '';
        $depth = 0;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            } elseif ($token->is(T_NAMESPACE)) {
                $next = TokenIndex::nextSignificant($tokens, $i);
                $namespace = $next !== null && $tokens[$next]->is([T_STRING, T_NAME_QUALIFIED]) ? $tokens[$next]->text : '';
            } elseif ($token->is(T_USE) && $depth === 0) {
                TokenIndex::readUseStatement($tokens, $i, $uses);
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $colon = TokenIndex::nextSignificant($tokens, $i);
                $name = $colon !== null && $tokens[$colon]->is(T_DOUBLE_COLON) ? TokenIndex::nextSignificant($tokens, $colon) : null;
                $open = $name !== null ? TokenIndex::nextSignificant($tokens, $name) : null;
                if ($name === null || $open === null || $tokens[$open]->text !== '(' || !$tokens[$name]->is(T_STRING)) {
                    continue;
                }
                if (strtolower(TokenIndex::resolveClass($token->text, $namespace, $uses)) !== strtolower(self::DISPATCHER_CLASS)) {
                    continue;
                }
                $method = strtolower($tokens[$name]->text);
                $api = self::APIS[self::DISPATCHER_CLASS][$method] ?? null;
                if ($api === null) {
                    continue;
                }
                $line = $tokens[$name]->line;
                $site = [
                    'file' => self::OUTSIDE_FILE,
                    'line' => $line,
                    'at' => self::OUTSIDE_FILE . ':' . $line,
                    'symbol' => self::OUTSIDE_FILE,
                    'kind' => self::KIND_DISPATCHER,
                    'role' => $api[0],
                    'api' => $this->apiName(self::DISPATCHER_CLASS, $method),
                    'context' => null,
                    'event' => null,
                    'pairs' => [],
                    'precision' => self::DYNAMIC,
                    'reason' => null,
                    'dynamic' => false,
                    'noContext' => false,
                    'conditional' => false,
                    'outside' => true,
                ];
                $arguments = $this->arguments($data, $open, $api[2]);
                $this->sites[] = $this->resolveOutside($site, $data, $arguments, $method, $namespace, $uses);
            }
        }
    }

    /**
     * Resuelve un sitio de src/index.php: literales y `Clase::CONSTANTE` (el valor, por los tokens del universo).
     *
     * @param array<string,mixed> $site
     * @param array<string,mixed> $data
     * @param array<string,array{0:int,1:int}> $arguments
     * @param string $method
     * @param string $namespace
     * @param array<string,string> $uses
     * @return array<string,mixed>
     */
    private function resolveOutside(array $site, array $data, array $arguments, string $method, string $namespace, array $uses): array
    {
        if ($method === 'defaultdispatch' || $method === 'defaultlisten') {
            $name = $this->outsideValue($data, $arguments['defaultEventName'] ?? null, $namespace, $uses);
            $site['eventText'] = $name['text'];
            $entry = $name['precision'] !== null ? ($this->catalog[$name['value']] ?? null) : null;
            if ($entry === null) {
                return $this->unresolvedSite($site, 'fuera del universo; el nombre del evento por defecto no se resuelve en DEFAULT_EVENTS: ' . (string) ($name['reason'] ?? $name['value']));
            }
            $site['context'] = $entry['context'];
            $site['event'] = $entry['event'];
            $site['defaultEvent'] = $name['value'];
            $site['pairs'] = [$entry['context'] . ':' . $entry['event']];
            $site['precision'] = self::CONSTANT;
            return $site;
        }
        $event = $this->outsideValue($data, $arguments['event'] ?? null, $namespace, $uses);
        $context = $this->outsideValue($data, $arguments['context'] ?? null, $namespace, $uses);
        $site['eventText'] = $event['text'];
        $site['contextText'] = $context['text'];
        if ($event['precision'] === null || $context['precision'] === null) {
            $site['noContext'] = $method === 'listen' && !isset($arguments['context']);
            return $this->unresolvedSite($site, 'fuera del universo: ' . ($context['precision'] === null ? 'el contexto: ' . $context['reason'] : 'el evento: ' . $event['reason']));
        }
        $site['context'] = $context['value'];
        $site['event'] = $event['value'];
        $site['pairs'] = [$context['value'] . ':' . $event['value']];
        $site['precision'] = in_array(self::CONSTANT, [$context['precision'], $event['precision']], true) ? self::CONSTANT : self::LITERAL;
        return $site;
    }

    /**
     * El valor de un argumento de src/index.php: un literal o `Clase::CONSTANTE` (el valor, por los tokens del universo).
     *
     * @param array<string,mixed> $data
     * @param array{0:int,1:int}|null $range
     * @param string $namespace
     * @param array<string,string> $uses
     * @return array{precision:string,value:string,text:string,reason:null}|array{precision:null,value:null,text:string,reason:string}
     */
    private function outsideValue(array $data, ?array $range, string $namespace, array $uses): array
    {
        if ($range === null) {
            return ['precision' => null, 'value' => null, 'text' => '', 'reason' => 'no se pasa'];
        }
        $positions = self::significant($data['tokens'], $range[0], $range[1]);
        $text = self::text($data['tokens'], $positions);
        $tokens = $data['tokens'];
        if (count($positions) === 1 && $tokens[$positions[0]]->is(T_CONSTANT_ENCAPSED_STRING)) {
            return ['precision' => self::LITERAL, 'value' => Dictionaries::literal($tokens[$positions[0]]->text), 'text' => $text, 'reason' => null];
        }
        if (count($positions) === 3 && $tokens[$positions[1]]->is(T_DOUBLE_COLON) && $tokens[$positions[2]]->is(T_STRING)) {
            $class = TokenIndex::resolveClass($tokens[$positions[0]]->text, $namespace, $uses);
            $value = $this->constantValue($class . '::' . $tokens[$positions[2]]->text);
            return $value['resolved'] && is_string($value['value'])
                ? ['precision' => self::CONSTANT, 'value' => $value['value'], 'text' => $text, 'reason' => null]
                : ['precision' => null, 'value' => null, 'text' => $text, 'reason' => (string) ($value['reason'] ?? 'no es una cadena')];
        }
        return ['precision' => null, 'value' => null, 'text' => $text, 'reason' => 'forma que no se lee fuera del universo'];
    }

    /**
     * Las marcas `@pcsphp-escucha` de los archivos con escuchadores: la bien formada anota los listen() dinámicos de su
     * sentencia.
     *
     * @return void
     */
    private function applyMarks(): void
    {
        $files = [];
        foreach ($this->sites as $site) {
            if ($site['role'] === self::ROLE_LISTENER && !$site['outside']) {
                $files[$site['file']] = true;
            }
        }
        foreach (array_keys($files) as $file) {
            $code = @file_get_contents($this->root . '/' . $file);
            if (!is_string($code) || !str_contains($code, SymbolIndex::MARK_PREFIX . self::MARK_TYPE)) {
                continue;
            }
            foreach (SymbolIndex::marks($code, $file) as $mark) {
                if (($mark['type'] ?? null) !== self::MARK_TYPE) {
                    continue;
                }
                $pairs = [];
                $error = is_string($mark['error'] ?? null) ? $mark['error'] : null;
                foreach ((array) ($mark['values'] ?? []) as $value) {
                    $parsed = self::parseMarkValue((string) $value);
                    if ($parsed === null) {
                        $error ??= 'valor mal formado «' . SymbolIndex::printable((string) $value) . '»: se espera contexto:evento';
                        continue;
                    }
                    $pairs[] = $parsed['context'] . ':' . $parsed['event'];
                }
                [$start, $end] = is_array($mark['target'] ?? null) ? $mark['target'] : [0, -1];
                $applied = 0;
                if ($error === null) {
                    foreach ($this->sites as $k => $site) {
                        if ($site['file'] !== $file || $site['role'] !== self::ROLE_LISTENER || !$site['dynamic'] || $site['line'] < $start || $site['line'] > $end) {
                            continue;
                        }
                        $this->sites[$k]['precision'] = self::ANNOTATED;
                        $this->sites[$k]['pairs'] = $pairs;
                        $this->sites[$k]['annotatedBy'] = $file . ':' . (int) $mark['line'];
                        $applied++;
                    }
                }
                $this->marks[] = ['file' => $file, 'line' => (int) ($mark['line'] ?? 0), 'text' => (string) ($mark['text'] ?? ''), 'values' => $pairs, 'error' => $error, 'target' => [$start, $end], 'applied' => $applied];
            }
        }
    }

    /**
     * «vivo»: lo registrado al arrancar que ningún escuchador resuelto explica se asigna al escuchador dinámico que
     * casa por su evento (o su contexto) resuelto, si es uno solo. Por el evento solo casa un contexto que es una clase de
     * src/app y, si algún emisor «por clase» emite ese evento, de su familia (liveContextFits()); lo demás queda sin sitio
     * y la 74 falla.
     *
     * @return void
     */
    private function applyLive(): void
    {
        if ($this->live === null) {
            return;
        }
        $covered = [];
        foreach ($this->sites as $site) {
            if ($site['role'] === self::ROLE_LISTENER && $site['kind'] === self::KIND_DISPATCHER) {
                foreach ($site['pairs'] as $pair) {
                    $covered[$pair] = true;
                }
            }
        }
        $assigned = [];
        foreach ((array) ($this->live['listeners'] ?? []) as $context => $events) {
            foreach ((array) $events as $event => $count) {
                $context = (string) $context;
                $event = (string) $event;
                if (isset($covered[$context . ':' . $event]) || preg_match(self::UNIQID_PATTERN, $context) === 1) {
                    continue;
                }
                $candidates = [];
                foreach ($this->sites as $k => $site) {
                    if ($site['role'] !== self::ROLE_LISTENER || $site['kind'] !== self::KIND_DISPATCHER || !$site['dynamic'] || $site['precision'] !== self::DYNAMIC) {
                        continue;
                    }
                    if (($site['event'] !== null && $site['event'] === $event && $site['context'] === null && $this->liveContextFits($context, $event)) || ($site['context'] !== null && $site['context'] === $context && $site['event'] === null)) {
                        $candidates[] = $k;
                    }
                }
                if (count($candidates) === 1) {
                    $assigned[$candidates[0]][] = $context . ':' . $event;
                } elseif (count($candidates) > 1) {
                    foreach ($candidates as $k) {
                        $this->sites[$k]['liveAmbiguous'][] = $context . ':' . $event;
                    }
                }
            }
        }
        foreach ($assigned as $k => $pairs) {
            sort($pairs);
            $this->sites[$k]['pairs'] = $pairs;
            $this->sites[$k]['precision'] = self::LIVE;
        }
    }

    /**
     * Si el contexto de un par vivo puede ser el de un escuchador que solo casa por el evento: una clase que src/app
     * declara y, si un emisor «por clase» emite ese evento, esa clase o una subclase suya.
     *
     * @param string $context
     * @param string $event
     * @return bool
     */
    private function liveContextFits(string $context, string $event): bool
    {
        if ($this->graph->typeId($context) === null) {
            return false;
        }
        $families = [];
        foreach ($this->sites as $site) {
            if ($site['role'] === self::ROLE_EMITTER && $site['precision'] === self::BY_CLASS && $site['event'] === $event && is_string($site['byClass'] ?? null)) {
                $families[$site['byClass']] ??= array_map('strtolower', [$site['byClass'], ...$this->descendants($site['byClass'])]);
            }
        }
        foreach ($families as $family) {
            if (in_array(strtolower(ltrim($context, '\\')), $family, true)) {
                return true;
            }
        }
        return $families === [];
    }

    /**
     * @param float $milliseconds
     * @return array<string,mixed>
     */
    private function result(float $milliseconds): array
    {
        usort($this->sites, fn(array $a, array $b): int => [$a['file'], $a['line'], $a['api']] <=> [$b['file'], $b['line'], $b['api']]);
        $emitters = [];
        $listeners = [];
        $pairs = [];
        $queues = [];
        $cronjobs = [];
        $outside = [];
        $unresolved = [];
        foreach ($this->sites as $site) {
            if ($site['precision'] === self::DYNAMIC) {
                $unresolved[] = ['at' => $site['at'], 'symbol' => $site['symbol'], 'kind' => $site['kind'], 'role' => $site['role'], 'api' => $site['api'], 'reason' => (string) $site['reason']];
            } else {
                $site['reason'] = null;
            }
            if ($site['outside']) {
                $outside[] = $site;
            }
            if ($site['role'] === self::ROLE_EMITTER) {
                $emitters[] = $site;
            } else {
                $listeners[] = $site;
            }
            $short = ['at' => $site['at'], 'symbol' => $site['symbol'], 'precision' => $site['precision'], 'outside' => $site['outside']];
            if ($site['kind'] === self::KIND_DISPATCHER) {
                foreach ($site['pairs'] as $pair) {
                    $pairs[$pair] ??= ['emitters' => [], 'listeners' => []];
                    $pairs[$pair][$site['role'] === self::ROLE_EMITTER ? 'emitters' : 'listeners'][] = $short;
                }
            } elseif ($site['precision'] !== self::DYNAMIC) {
                $name = (string) $site['event'];
                if ($site['kind'] === self::KIND_QUEUE) {
                    $queues[$name] ??= ['emitters' => [], 'handlers' => []];
                    $queues[$name][$site['role'] === self::ROLE_EMITTER ? 'emitters' : 'handlers'][] = $short + ['conditional' => $site['conditional']];
                } else {
                    $cronjobs[$name][] = $short + ['conditional' => $site['conditional']];
                }
            }
        }
        $byClass = $this->deployByClass($emitters, $pairs);
        ksort($pairs);
        ksort($queues);
        ksort($cronjobs);
        $coverage = ['emitters' => array_fill_keys(self::PRECISIONS, 0), 'listeners' => array_fill_keys(self::PRECISIONS, 0)];
        $byKind = [];
        foreach ([...$emitters, ...$listeners] as $site) {
            $coverage[$site['role'] === self::ROLE_EMITTER ? 'emitters' : 'listeners'][$site['precision']]++;
            $byKind[$site['kind']][$site['role']] = ($byKind[$site['kind']][$site['role']] ?? 0) + 1;
        }
        $total = count($emitters) + count($listeners);
        $coverage += [
            'total' => $total,
            'resolved' => $total - count($unresolved),
            'outside' => count($outside),
            'live' => $coverage['listeners'][self::LIVE],
            'noContext' => count(array_filter($listeners, fn(array $site): bool => $site['noContext'])),
            'notSeen' => count($this->notSeen),
            'byKind' => $byKind,
        ];
        return [
            'emitters' => $emitters,
            'listeners' => $listeners,
            'pairs' => $pairs,
            'queues' => $queues,
            'cronjobs' => $cronjobs,
            'catalog' => $this->catalog,
            'catalogReason' => $this->catalogReason,
            'byClass' => $byClass,
            'outsideUniverse' => array_map(fn(array $site): string => 'fuera del universo: src/' . $site['at'], $outside),
            'unresolved' => $unresolved,
            'notSeen' => array_values($this->notSeen),
            'marks' => $this->marks,
            'coverage' => $coverage,
            'milliseconds' => round($milliseconds, 1),
        ];
    }

    /**
     * Despliega los emisores «por clase» en los pares con escuchador cuyo contexto es su clase o una subclase, con las
     * llamadas del grafo cuyo receptor es esa clase. Devuelve, por clase de emisor, sus subclases.
     *
     * @param array<int,array<string,mixed>> $emitters
     * @param array<string,array{emitters:array<int,array<string,mixed>>,listeners:array<int,array<string,mixed>>}> $pairs
     * @return array<string,string[]>
     */
    private function deployByClass(array $emitters, array &$pairs): array
    {
        $byClass = [];
        $edges = null;
        foreach ($emitters as $site) {
            if ($site['precision'] !== self::BY_CLASS || !is_string($site['byClass'] ?? null)) {
                continue;
            }
            $class = $site['byClass'];
            $byClass[$class] ??= $this->descendants($class);
            $family = array_fill_keys(array_map('strtolower', [$class, ...$byClass[$class]]), true);
            $symbol = $this->graph->symbol($site['symbol']);
            $method = ($symbol['kind'] ?? null) === SymbolIndex::KIND_METHOD ? strtolower((string) $symbol['name']) : null;
            foreach ($pairs as $pair => $entry) {
                if ($entry['listeners'] === []) {
                    continue;
                }
                $at = strrpos($pair, ':');
                $context = $at !== false ? substr($pair, 0, $at) : '';
                if ($at === false || substr($pair, $at + 1) !== $site['event'] || !isset($family[strtolower($context)])) {
                    continue;
                }
                $calls = [];
                if ($method !== null) {
                    $edges ??= $this->graph->edges();
                    foreach ($edges as $edge) {
                        if (!in_array($edge['precision'] ?? null, [CallGraph::EXACT, CallGraph::ANNOTATED], true) || strtolower((string) ($edge['receiverClass'] ?? '')) !== strtolower($context)) {
                            continue;
                        }
                        $to = is_string($edge['to'] ?? null) ? $edge['to'] : '';
                        $separator = strrpos($to, '::');
                        if ($separator === false || strtolower(substr($to, $separator + 2)) !== $method || !isset($family[strtolower(substr($to, 0, $separator))])) {
                            continue;
                        }
                        $calls[] = ['at' => (string) $edge['at'], 'symbol' => (string) $edge['from']];
                    }
                }
                $pairs[$pair]['emitters'][] = ['at' => $site['at'], 'symbol' => $site['symbol'], 'precision' => self::BY_CLASS, 'outside' => false, 'class' => $context, 'calls' => $calls];
            }
        }
        return $byClass;
    }

    //──── Lectura ─────────────────────────────────────────────────────────────────────────────────

    /**
     * El valor de un argumento: precisión (null si no se resuelve), valor, texto y motivo.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param array{0:int,1:int}|null $range
     * @param string|null $owner La clase del método que llama, para `get_class($this)`.
     * @return array{precision:string,value:string,text:string,reason:null}|array{precision:null,value:null,text:string,reason:string}
     */
    private function value(string $file, array $data, ?array $range, ?string $owner = null): array
    {
        if ($range === null) {
            return ['precision' => null, 'value' => null, 'text' => '', 'reason' => 'no se pasa'];
        }
        $tokens = $data['tokens'];
        $positions = self::significant($tokens, $range[0], $range[1]);
        $text = self::text($tokens, $positions);
        if (in_array(str_replace(' ', '', $text), self::BY_CLASS_FORMS, true)) {
            return $owner !== null
                ? ['precision' => self::BY_CLASS, 'value' => $owner, 'text' => $text, 'reason' => null]
                : ['precision' => null, 'value' => null, 'text' => $text, 'reason' => 'la clase del objeto, fuera de un método de clase'];
        }
        if (count($positions) === 1 && $tokens[$positions[0]]->is(T_CONSTANT_ENCAPSED_STRING)) {
            return ['precision' => self::LITERAL, 'value' => Dictionaries::literal($tokens[$positions[0]]->text), 'text' => $text, 'reason' => null];
        }
        if ($this->tokens === null || $positions === []) {
            return ['precision' => null, 'value' => null, 'text' => $text, 'reason' => $positions === [] ? 'vacío' : 'sin índice de tokens solo se leen literales'];
        }
        $result = Expression::evaluate($this->tokens, $file, $range[0], $range[1]);
        if (!$result['resolved'] || !is_string($result['value']) || $result['value'] === Expression::HIDDEN) {
            return ['precision' => null, 'value' => null, 'text' => $text, 'reason' => $result['resolved'] ? 'no es una cadena que se pueda enseñar' : (string) $result['reason']];
        }
        return ['precision' => $result['kind'] === 'literal' && !str_contains($text, '::') ? self::LITERAL : self::CONSTANT, 'value' => $result['value'], 'text' => $text, 'reason' => null];
    }

    /**
     * El valor declarado de una constante de clase, por tokens (Expression sobre su inicializador).
     *
     * @param string $symbol `Clase\Completa::NOMBRE`
     * @return array{resolved:bool,value:mixed,reason:?string}
     */
    private function constantValue(string $symbol): array
    {
        if ($this->tokens === null) {
            return ['resolved' => false, 'value' => null, 'reason' => 'sin índice de tokens'];
        }
        $declared = $this->tokens->constant(ltrim($symbol, '\\'));
        $data = $declared !== null ? $this->tokens->file($declared['file']) : null;
        if ($declared === null || $data === null) {
            return ['resolved' => false, 'value' => null, 'reason' => "la constante {$symbol} no está en el índice de tokens"];
        }
        $tokens = $data['tokens'];
        $name = (string) substr($symbol, (int) strrpos($symbol, '::') + 2);
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_STRING) || $token->line !== $declared['line'] || $token->text !== $name) {
                continue;
            }
            $equals = TokenIndex::nextSignificant($tokens, $i);
            if ($equals === null || $tokens[$equals]->text !== '=') {
                continue;
            }
            $end = self::expressionEnd($tokens, $equals + 1);
            $result = Expression::evaluate($this->tokens, $declared['file'], $equals + 1, $end);
            return ['resolved' => $result['resolved'], 'value' => $result['value'], 'reason' => $result['reason']];
        }
        return ['resolved' => false, 'value' => null, 'reason' => "no se encontró la declaración de {$symbol}"];
    }

    /**
     * Los tokens de un archivo del universo, con sus aperturas emparejadas.
     *
     * @param string $file
     * @return array<string,mixed>|null
     */
    private function data(string $file): ?array
    {
        if (!isset($this->fileData[$file])) {
            $indexed = $this->tokens?->file($file);
            if ($indexed !== null) {
                $tokens = $indexed['tokens'];
            } else {
                $code = @file_get_contents($this->root . '/' . $file);
                if (!is_string($code)) {
                    return null;
                }
                $tokens = \PhpToken::tokenize($code);
            }
            $this->fileData[$file] = self::tokenData($tokens);
        }
        return $this->fileData[$file];
    }

    /**
     * Los tokens con sus `(`, `[` y `{` emparejados.
     *
     * @param \PhpToken[] $tokens
     * @return array{tokens:\PhpToken[],match:array<int,int>}
     */
    private static function tokenData(array $tokens): array
    {
        $match = [];
        $stack = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = $token->text;
            if ($text === '(' || $text === '[' || $text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $stack[] = $i;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $open = array_pop($stack);
                if ($open !== null) {
                    $match[$open] = $i;
                }
            }
        }
        return ['tokens' => $tokens, 'match' => $match];
    }

    /**
     * La n-ésima llamada de su línea: `metodo(` tras `::` o `->`, o `new Clase(` si $method es null.
     *
     * @param array<string,mixed> $data
     * @param int $line
     * @param string|null $method En minúsculas.
     * @param int $nth
     * @return array{name:int,open:int}|null
     */
    private function locateCall(array $data, int $line, ?string $method, int $nth): ?array
    {
        $tokens = $data['tokens'];
        $found = [];
        foreach ($tokens as $i => $token) {
            if ($token->line !== $line) {
                continue;
            }
            if ($method !== null) {
                if (!$token->is(T_STRING) || strtolower($token->text) !== $method) {
                    continue;
                }
                $before = TokenIndex::previousSignificant($tokens, $i);
                if ($before === null || !$tokens[$before]->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                    continue;
                }
                $name = $i;
            } else {
                if (!$token->is(T_NEW)) {
                    continue;
                }
                $name = TokenIndex::nextSignificant($tokens, $i);
                if ($name === null) {
                    continue;
                }
            }
            $open = TokenIndex::nextSignificant($tokens, $name);
            if ($open !== null && $tokens[$open]->text === '(' && isset($data['match'][$open])) {
                $found[] = ['name' => $name, 'open' => $open];
            }
        }
        return $found[$nth] ?? null;
    }

    /**
     * Los argumentos de una llamada por nombre de parámetro (posicionales en su orden, o con nombre): [inicio, fin).
     *
     * @param array<string,mixed> $data
     * @param int $open
     * @param string[] $parameters
     * @return array<string,array{0:int,1:int}>
     */
    private function arguments(array $data, int $open, array $parameters): array
    {
        $tokens = $data['tokens'];
        $close = $data['match'][$open] ?? $open;
        $ranges = [];
        $start = $open + 1;
        for ($i = $open + 1; $i < $close; $i++) {
            if (isset($data['match'][$i])) {
                $i = $data['match'][$i];
                continue;
            }
            if ($tokens[$i]->text === ',') {
                $ranges[] = [$start, $i];
                $start = $i + 1;
            }
        }
        $ranges[] = [$start, $close];
        $arguments = [];
        $position = 0;
        foreach ($ranges as [$from, $to]) {
            $positions = self::significant($tokens, $from, $to);
            if ($positions === []) {
                continue;
            }
            $first = $positions[0];
            if (count($positions) > 2 && $tokens[$first]->is(T_STRING) && $tokens[$positions[1]]->text === ':') {
                $arguments[$tokens[$first]->text] = [$positions[1] + 1, $to];
                continue;
            }
            if ($tokens[$first]->is(T_ELLIPSIS)) {
                break;
            }
            if (isset($parameters[$position])) {
                $arguments[$parameters[$position]] = [$from, $to];
            }
            $position++;
        }
        return $arguments;
    }

    /**
     * Si una posición va dentro del bloque de un if, else, switch o bucle (una tarea de un módulo que puede apagarse).
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return bool
     */
    private function insideCondition(array $data, int $position): bool
    {
        $tokens = $data['tokens'];
        foreach ($data['match'] as $open => $close) {
            if ($tokens[$open]->text !== '{' || $open > $position || $close < $position) {
                continue;
            }
            $before = TokenIndex::previousSignificant($tokens, $open);
            if ($before === null) {
                continue;
            }
            if ($tokens[$before]->is([T_ELSE, T_DO])) {
                return true;
            }
            if ($tokens[$before]->text === ')') {
                $opener = array_search($before, $data['match'], true);
                $keyword = is_int($opener) ? TokenIndex::previousSignificant($tokens, $opener) : null;
                if ($keyword !== null && $tokens[$keyword]->is([T_IF, T_ELSEIF, T_SWITCH, T_FOREACH, T_FOR, T_WHILE])) {
                    return true;
                }
            }
        }
        return false;
    }

    //──── Utilidades ──────────────────────────────────────────────────────────────────────────────

    /**
     * Las subclases (directas e indirectas) de una clase del grafo.
     *
     * @param string $class
     * @return string[]
     */
    private function descendants(string $class): array
    {
        $found = [];
        $pending = [$class];
        while ($pending !== []) {
            $current = (string) array_shift($pending);
            foreach ($this->graph->subtypes($this->graph->typeId($current) ?? $current)['extends'] as $child) {
                if (!in_array($child, $found, true)) {
                    $found[] = $child;
                    $pending[] = $child;
                }
            }
        }
        sort($found);
        return $found;
    }

    /**
     * La clase dueña del método o de la función de un símbolo del grafo, o null.
     *
     * @param string $id
     * @return string|null
     */
    private function ownerClass(string $id): ?string
    {
        $symbol = $this->graph->symbol($id);
        return ($symbol['kind'] ?? null) === SymbolIndex::KIND_METHOD && is_string($symbol['owner'] ?? null) ? $symbol['owner'] : null;
    }

    /**
     * @param array<string,mixed> $site
     * @param string $reason
     * @return array<string,mixed>
     */
    private function unresolvedSite(array $site, string $reason): array
    {
        $site['precision'] = self::DYNAMIC;
        $site['reason'] = $reason;
        return $site;
    }

    /**
     * @param string $class
     * @param string $method En minúsculas.
     * @return string
     */
    private function apiName(string $class, string $method): string
    {
        $short = (string) substr($class, (int) strrpos($class, '\\') + 1);
        $names = ['defaultdispatch' => 'defaultDispatch', 'defaultlisten' => 'defaultListen', '__construct' => 'new'];
        if ($method === '') {
            return $short;
        }
        return $method === '__construct' ? 'new ' . $short : $short . '::' . ($names[$method] ?? $method);
    }

    /**
     * DEFAULT_EVENTS ordenado y con solo event y context, o null si no tiene esa forma.
     *
     * @param mixed $catalog
     * @return array<string,array{event:string,context:string}>|null
     */
    private static function normalizeCatalog(mixed $catalog): ?array
    {
        if (!is_array($catalog)) {
            return null;
        }
        $normalized = [];
        foreach ($catalog as $name => $entry) {
            if (!is_array($entry) || !is_string($entry['event'] ?? null) || !is_string($entry['context'] ?? null)) {
                return null;
            }
            $normalized[(string) $name] = ['event' => $entry['event'], 'context' => $entry['context']];
        }
        ksort($normalized);
        return $normalized;
    }

    /**
     * @param string $at `archivo:línea`
     * @return array{0:string,1:int}
     */
    private static function splitAt(string $at): array
    {
        $colon = strrpos($at, ':');
        return $colon !== false ? [substr($at, 0, $colon), (int) substr($at, $colon + 1)] : [$at, 0];
    }

    /**
     * Las posiciones no ignorables de [inicio, fin).
     *
     * @param \PhpToken[] $tokens
     * @param int $start
     * @param int $end
     * @return int[]
     */
    private static function significant(array $tokens, int $start, int $end): array
    {
        $positions = [];
        for ($i = $start; $i < $end; $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                $positions[] = $i;
            }
        }
        return $positions;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int[] $positions
     * @return string
     */
    private static function text(array $tokens, array $positions): string
    {
        return trim((string) preg_replace('/\s+/', ' ', implode('', array_map(fn(int $i): string => $tokens[$i]->text, $positions))));
    }

    /**
     * El final de un inicializador de constante: el `;` o la `,` de primer nivel.
     *
     * @param \PhpToken[] $tokens
     * @param int $from
     * @return int
     */
    private static function expressionEnd(array $tokens, int $from): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($text === '(' || $text === '[' || $text === '{') {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
                if ($depth < 0) {
                    return $i;
                }
            } elseif (($text === ';' || $text === ',') && $depth === 0) {
                return $i;
            }
        }
        return $count;
    }
}
