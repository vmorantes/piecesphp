<?php

/**
 * ViewIndex.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * ViewIndex - Las vistas del mapa del código (ADR 0091, R6a), leídas por tokens sin ejecutar nada: quién pinta cada
 * vista, con qué variables, y qué pinta o incluye cada vista a su vez.
 *
 * Un SITIO es una llamada que carga una vista. Familias:
 *  - «render» y «_render»: los dos cargadores de BaseController (render() añade la extensión; _render() no), llamados
 *    sobre un objeto cuyo tipo es BaseController o una subclase (el receptor del grafo y, por tokens, `$this`,
 *    `$this->propiedad`, una variable o `(new Clase)`); un render() de otra clase (MailDefinition, MenuItem…) es AJENO;
 *  - «view»: `Clase::view('nombre')`, un método estático que pasa el nombre a un cargador;
 *  - «tabla»: la cadena escrita como `'view' => 'literal'` en la clase cuyo cargador recibe `$x['view']`;
 *  - «include»: un include o require desde una vista (comparte sus variables).
 * Un cargador cuyo nombre depende de un parámetro de su método (el render() propio que antepone su carpeta, view(),
 * localRender()…) es una PLANTILLA: no es un sitio, y se resuelve en cada llamada exacta a ese método.
 *
 * La ruta son tres piezas, leídas del código: la CARPETA (el setInstanceViewDir() que domina la llamada en su función;
 * si no, el de la construcción del objeto, por la cadena de constructores con parent::__construct; si no, la global de
 * bootstrap.php; uno en su función que no la domina —un if, otro `case`— la deja sin resolver), el PREFIJO (lo que antepone la plantilla: constantes y trim() por patrón) y la EXTENSIÓN (la de
 * BaseController para render(), ninguna para _render()). Las claves de `$data` salen del arreglo literal, de
 * `$data['k'] = …` y de setVariables(), en el orden de extract(): lo global va DESPUÉS y pisa (`overridden`). Un `$data`
 * que no se lee (compact, array_merge, un parámetro sin quien lo dé) se lista con su motivo, no se resuelve.
 *
 * `$this` de una vista se tipa por los objetos que la pintan (con tope de profundidad), y `$this->propiedad` por el `new`
 * que se le asigna; con eso se resuelven sus parciales. Una variable receptora de una vista que nadie pinta (o a la que
 * no le llega un objeto) se tipa también por su `@var` de controlador, sin carpeta propia: la del constructor.
 *
 * Los capítulos del manual son la única convención: `'manual/' . $x['idioma'] . '/' . $x['slug'] . '.php'` da un sitio por
 * cada capítulo que declara `manual/index.php` (lo genera bin/manual) en la carpeta del cargador. Un archivo de esa carpeta
 * que el índice no declara no lo pinta nadie, y sin índice el sitio queda sin resolver.
 *
 * Precisión de un sitio: «exacta» (todo sale de la llamada y su clase), «por vista» (el receptor se tipa por quien pinta
 * la vista que llama), «por convención» (un capítulo del manual) o «dinámica» (el nombre o la carpeta no se resuelven;
 * `reason` dice por qué).
 *
 * No enseña el valor de una clave de `$data` que no sea un literal o una constante resuelta, ni el de una con nombre o
 * forma de secreto (AtlasSecrets): «…». Nunca el cuerpo de una vista.
 *
 * API: ViewIndex::build(CallGraph $graph, string $root, ?TokenIndex $tokens = null, array $limits = []): array con
 *  - views[archivo] = {kind, renderedBy[], uses[], assigns[], assignedAt{variable => línea de la primera}, docVars{variable => tipo},
 *    partials[]};
 *  - sites[] = {id, file, line, symbol, family, receiverClass, dir{value,at}, prefix{value,at}, name, resolved, exists,
 *    precision, reason?, data{clave => {value?, from, at}}, globals{}}; opcionales `via` (plantillas), `alternatives`
 *    (según quién pinte la vista que llama), `dataReason` y `globalsReason`;
 *  - bound[archivo][variable] = [{value?, site, from, at}], con `from` en data, global o incluye; opcionales `symbol`,
 *    `class`, `overridden` (lo pisa una global del mismo sitio) y `conditional`;
 *  - coverage {families{familia => {total, resolved}}, precision, views{universe, rendered}, langGroup{single, multiple,
 *    unknown}, multipleLangGroups, notSeen, foreign}, unresolved, notSeen (también los topes alcanzados: objetos por
 *    vista, MAX_CONTEXTS, y vueltas), milliseconds;
 *  - y además `foreign` (los render() ajenos), `templates`, `dynamicData` (los `$data` que no se leen),
 *    `multipleLangGroups` (las vistas con más de un langGroup), `globalDir` y `extension`.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ViewIndex
{
    const FAMILY_RENDER = 'render';
    const FAMILY_UNDERSCORE = '_render';
    const FAMILY_VIEW = 'view';
    const FAMILY_TABLE = 'tabla';
    const FAMILY_INCLUDE = 'include';

    const FAMILIES = [self::FAMILY_RENDER, self::FAMILY_UNDERSCORE, self::FAMILY_VIEW, self::FAMILY_TABLE, self::FAMILY_INCLUDE];

    const EXACT = 'exacta';
    const BY_VIEW = 'por vista';
    const BY_CONVENTION = 'por convención';
    const DYNAMIC = 'dinámica';

    const MANUAL_DIR = 'manual/';

    /**
     * Lo que MySpaceController::manualChapters() exige como texto a un capítulo: sin una de ellas, no lo pinta.
     */
    const MANUAL_KEYS = ['slug', 'titulo', 'idioma', 'origen', 'fecha'];

    const BASE_CONTROLLER = 'PiecesPHP\\Core\\BaseController';

    const BOOTSTRAP_FILE = 'app/core/bootstrap.php';

    const KIND_GLOBAL = 'global';
    const KIND_MODULE = 'módulo';
    const KIND_OTHER = 'otra';

    /**
     * Tope de saltos: plantilla dentro de plantilla, vista que pinta vista, constructores encadenados.
     */
    const MAX_DEPTH = 4;

    /**
     * Cuántos objetos distintos pueden pintar una vista antes de dejar de tiparla por ellos.
     */
    const MAX_CONTEXTS = 12;

    const LOADER_NAMES = ['render', '_render', 'view'];

    const IGNORABLE = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG];

    const NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    const SUPERGLOBALS = ['$this', '$GLOBALS', '$_GET', '$_POST', '$_REQUEST', '$_SERVER', '$_COOKIE', '$_FILES', '$_ENV', '$_SESSION', '$http_response_header', '$argv', '$argc'];

    const FILE_CACHE_SIZE = 64;

    const OUTSIDE_ROOT = 'la ruta sale de src/ con «..» o dirname()';

    private CallGraph $graph;

    private string $root;

    private ?TokenIndex $tokens;

    /**
     * @var array<string,array<string,mixed>|null> archivo => tokens y estructura (los últimos pedidos)
     */
    private array $files = [];

    /**
     * @var array{value:?string,at:?string,reason:?string}
     */
    private array $globalDir = ['value' => null, 'at' => null, 'reason' => null];

    /**
     * @var array{value:?string,at:?string,reason:?string}
     */
    private array $extension = ['value' => null, 'at' => null, 'reason' => null];

    /**
     * @var array<string,array<int,int>> id de la plantilla en minúsculas => aristas de sus cargadores internos
     */
    private array $templates = [];

    /**
     * @var array<string,string> id en minúsculas => id
     */
    private array $templateIds = [];

    /**
     * @var array<int,true> aristas que son el cargador interno de una plantilla
     */
    private array $innerEdges = [];

    /**
     * @var array<string,array<string,mixed>> clase => su objeto recién construido (sin argumentos)
     */
    private array $classObjects = [];

    /**
     * @var array<string,bool>
     */
    private array $isController = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $sites = [];

    /**
     * @var array<string,array<int,array<string,mixed>>> vista => los sitios que salen de ella (se rehacen en cada vuelta)
     */
    private array $viewSites = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $notSeen = [];

    /**
     * @var array<string,array<int,array<string,mixed>>>
     */
    private array $viewNotSeen = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $foreign = [];

    /**
     * @var array<string,array<string,array<string,mixed>>> vista => firma => objeto que la pinta (su `$this`)
     */
    private array $viewThis = [];

    /**
     * @var array<string,array<string,array<int,array<string,mixed>>>> vista => variable => lo que le llega
     */
    private array $viewBound = [];

    /**
     * @var array<string,true> los archivos del universo de vistas
     */
    private array $universe = [];

    /**
     * @var array<string,int[]> archivo:línea|método => las aristas candidatas de esa línea, en su orden
     */
    private array $byAt = [];

    /**
     * @var array<string,array<string,mixed>|null> clase|propiedad => su objeto
     */
    private array $propertyObjects = [];

    private int $maxContexts = self::MAX_CONTEXTS;

    private int $maxRounds = self::MAX_DEPTH + 1;

    /**
     * @var array<string,array<string,mixed>> los topes alcanzados, para notSeen (clave: qué tope y dónde)
     */
    private array $capped = [];

    /**
     * @param CallGraph $graph
     * @param string $root
     * @param TokenIndex|null $tokens
     */
    private function __construct(CallGraph $graph, string $root, ?TokenIndex $tokens)
    {
        $this->graph = $graph;
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->tokens = $tokens;
    }

    /**
     * Las vistas de `$root/app` (app/view y las carpetas Views/, sin vendor, pruebas ni caché), quién las pinta y con qué.
     *
     * @param CallGraph $graph El grafo de los mismos archivos (AtlasStore), nombrados respecto de $root.
     * @param string $root La carpeta respecto de la que se nombran los archivos (src/ en la app).
     * @param TokenIndex|null $tokens El índice de tokens de esa misma carpeta, para Expression.
     * @param array{contexts?:int,rounds?:int} $limits Solo para las pruebas: otros topes de objetos por vista y de vueltas.
     * @return array<string,mixed>
     */
    public static function build(CallGraph $graph, string $root, ?TokenIndex $tokens = null, array $limits = []): array
    {
        $started = hrtime(true);
        $index = new ViewIndex($graph, $root, $tokens);
        $index->maxContexts = max(1, (int) ($limits['contexts'] ?? self::MAX_CONTEXTS));
        $index->maxRounds = max(1, (int) ($limits['rounds'] ?? self::MAX_DEPTH + 1));
        $index->readUniverse();
        $index->readGlobalDir();
        $index->readExtension();
        $candidates = $index->candidateEdges();
        $index->findTemplates($candidates);
        $candidates = $index->templateCallers($candidates);
        foreach ($candidates as $position => $edge) {
            if (!isset($index->innerEdges[$position]) && !$index->inView((string) $edge['at'])) {
                $index->handleEdge($position, $edge, 0);
            }
        }
        $index->viewRounds($candidates);
        return $index->result((hrtime(true) - $started) / 1e6);
    }

    //──── Universo y piezas fijas ─────────────────────────────────────────────────────────────────

    /**
     * @return void
     */
    private function readUniverse(): void
    {
        $directory = $this->root . '/app';
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $entry->getPathname());
            $relative = mb_substr($path, mb_strlen($this->root) + 1);
            if (!str_ends_with($path, '.php') || $entry->isLink()) {
                continue;
            }
            //El mismo universo que el resto del atlas (sin vendor, pruebas ni caché).
            foreach (AtlasStore::APP_EXCLUDED as $excluded) {
                if (str_contains($path, $excluded)) {
                    continue 2;
                }
            }
            if (str_starts_with($relative, 'app/view/') || str_contains($relative, '/Views/')) {
                $this->universe[$relative] = true;
            }
        }
        ksort($this->universe);
    }

    /**
     * La carpeta global de vistas: el `BaseController::setViewDir(...)` de bootstrap.php.
     *
     * @return void
     */
    private function readGlobalDir(): void
    {
        $data = $this->fileData(self::BOOTSTRAP_FILE);
        if ($data === null) {
            $this->globalDir['reason'] = self::BOOTSTRAP_FILE . ' no existe: la carpeta global no se lee';
            return;
        }
        $tokens = $data['tokens'];
        foreach ($tokens as $i => $token) {
            if ($token->id !== T_STRING || strtolower($token->text) !== 'setviewdir') {
                continue;
            }
            $open = TokenIndex::nextSignificant($tokens, $i);
            if ($open === null || !self::char($tokens[$open], '(') || !isset($data['match'][$open])) {
                continue;
            }
            $arguments = self::arguments($data, $open);
            if (!isset($arguments[0])) {
                continue;
            }
            $value = $this->stringValue($this->context(self::BOOTSTRAP_FILE, $data, $i), $arguments[0]['positions'], 0);
            $at = self::BOOTSTRAP_FILE . ':' . $token->line;
            $this->globalDir = $value['value'] !== null
                ? self::directory($value['value'], $at)
                : ['value' => null, 'at' => $at, 'reason' => 'la carpeta global no se resuelve: ' . (string) $value['reason']];
            return;
        }
        $this->globalDir['reason'] = 'no se encontró setViewDir() en ' . self::BOOTSTRAP_FILE;
    }

    /**
     * La extensión de render(): el `'extension' => '.php'` del constructor de BaseController.
     *
     * @return void
     */
    private function readExtension(): void
    {
        $symbol = $this->graph->symbol(self::BASE_CONTROLLER);
        $file = is_string($symbol['file'] ?? null) ? $symbol['file'] : null;
        $data = $file !== null ? $this->fileData($file) : null;
        if ($file === null || $data === null) {
            $this->extension['reason'] = self::BASE_CONTROLLER . ' no está en el grafo: la extensión no se lee';
            return;
        }
        $tokens = $data['tokens'];
        foreach ($tokens as $i => $token) {
            if ($token->id !== T_CONSTANT_ENCAPSED_STRING || self::unquote($token->text) !== 'extension') {
                continue;
            }
            $arrow = TokenIndex::nextSignificant($tokens, $i);
            $value = $arrow !== null && $tokens[$arrow]->id === T_DOUBLE_ARROW ? TokenIndex::nextSignificant($tokens, $arrow) : null;
            if ($value !== null && $tokens[$value]->id === T_CONSTANT_ENCAPSED_STRING) {
                $this->extension = ['value' => self::unquote($tokens[$value]->text), 'at' => $file . ':' . $tokens[$value]->line, 'reason' => null];
                return;
            }
        }
        $this->extension['reason'] = "no se encontró 'extension' => '…' en {$file}";
    }

    /**
     * Las aristas que llaman a un método render, _render o view.
     *
     * @return array<int,array<string,mixed>>
     */
    private function candidateEdges(): array
    {
        $candidates = [];
        foreach ($this->graph->edges() as $position => $edge) {
            $name = strtolower(self::edgeName($edge));
            if (in_array($name, self::LOADER_NAMES, true) && in_array($edge['kind'] ?? '', ['this', 'this-property', 'variable', 'chain', 'static', 'expression'], true)) {
                $candidates[$position] = $edge;
                $this->byAt[(string) $edge['at'] . '|' . $name][] = $position;
            }
        }
        return $candidates;
    }

    /**
     * Añade las llamadas exactas a una plantilla que no se llama render, _render ni view (`securityOrAI(…, 'ai')`).
     *
     * @param array<int,array<string,mixed>> $candidates
     * @return array<int,array<string,mixed>>
     */
    private function templateCallers(array $candidates): array
    {
        foreach ($this->graph->edges() as $position => $edge) {
            if (isset($candidates[$position]) || ($edge['precision'] ?? null) !== CallGraph::EXACT || !is_string($edge['to'] ?? null) || !isset($this->templates[strtolower($edge['to'])])) {
                continue;
            }
            $candidates[$position] = $edge;
            $this->byAt[(string) $edge['at'] . '|' . strtolower(self::edgeName($edge))][] = $position;
        }
        ksort($candidates);
        foreach ($this->byAt as $key => $positions) {
            sort($positions);
            $this->byAt[$key] = $positions;
        }
        return $candidates;
    }

    /**
     * Las plantillas: un render() o _render() cuyo nombre depende de un parámetro del método o la función que lo contiene.
     *
     * @param array<int,array<string,mixed>> $candidates
     * @return void
     */
    private function findTemplates(array $candidates): void
    {
        foreach ($candidates as $position => $edge) {
            $name = strtolower(self::edgeName($edge));
            if ($name === 'view') {
                continue;
            }
            $from = $this->graph->symbol((string) $edge['from']);
            if ($from === null || !in_array($from['kind'] ?? null, [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION], true)) {
                continue;
            }
            $located = $this->locate($position, $edge);
            if ($located === null) {
                continue;
            }
            [, $data, $call] = $located;
            $open = TokenIndex::nextSignificant($data['tokens'], $call);
            if ($open === null || !isset($data['match'][$open])) {
                continue;
            }
            $arguments = self::arguments($data, $open);
            $nameArgument = self::argument($arguments, 0, 'name');
            $params = array_map(fn(mixed $param): string => is_array($param) ? (string) ($param['name'] ?? '') : '', (array) ($from['params'] ?? []));
            $usesParam = false;
            foreach ($nameArgument['positions'] ?? [] as $i) {
                if ($data['tokens'][$i]->id === T_VARIABLE && in_array($data['tokens'][$i]->text, $params, true)) {
                    $usesParam = true;
                }
            }
            if (!$usesParam) {
                continue;
            }
            $id = (string) $from['id'];
            $this->templates[strtolower($id)][] = $position;
            $this->templateIds[strtolower($id)] = $id;
            $this->innerEdges[$position] = true;
        }
    }

    //──── Sitios ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Una arista candidata: un sitio, una llamada ajena, algo no visto, o nada (un view() que no es plantilla).
     *
     * @param int $position
     * @param array<string,mixed> $edge
     * @param int $round La vuelta de las vistas (0, fuera de una vista).
     * @return void
     */
    private function handleEdge(int $position, array $edge, int $round): void
    {
        $method = strtolower(self::edgeName($edge));
        $at = (string) $edge['at'];
        [$file, $line] = self::splitAt($at);
        $inView = $round > 0;
        $located = $this->locate($position, $edge);
        if ($located === null) {
            if ($method !== 'view') {
                $this->addNotSeen($inView, $file, ['file' => $file, 'line' => $line, 'symbol' => (string) $edge['from'], 'written' => (string) $edge['written'], 'reason' => 'la llamada no se localiza por tokens en su línea']);
            }
            return;
        }
        [, $data, $call] = $located;
        $tokens = $data['tokens'];
        $operator = TokenIndex::previousSignificant($tokens, $call);
        if ($operator === null) {
            return;
        }
        $context = $this->context($file, $data, $call);
        if ($tokens[$operator]->id === T_DOUBLE_COLON) {
            $before = TokenIndex::previousSignificant($tokens, $operator);
            $target = is_string($edge['to'] ?? null) ? $this->graph->canonicalId($edge['to']) : null;
            if ($target === null || !isset($this->templates[strtolower($target)]) || ($before !== null && strtolower($tokens[$before]->text) === 'parent')) {
                return;
            }
            $static = in_array('static', (array) ($this->graph->symbol($target)['modifiers'] ?? []), true);
            $object = $static ? null : $this->objectsOf(['kind' => 'this'], $context)['objects'][0] ?? null;
            $results = $this->viaTemplate($target, $context, $call, [], 0, $object);
            $this->emit($edge, $file, $line, $call, $method === 'view' ? self::FAMILY_VIEW : self::familyOf($results), $results, $inView, $context);
            return;
        }
        if ($method === 'view') {
            return;
        }
        $receiver = $this->receiverAt($data, (int) TokenIndex::previousSignificant($tokens, $operator));
        $objects = $this->objectsOf($receiver, $context);
        if ($objects['objects'] === [] && isset($edge['receiverClass']) && is_string($edge['receiverClass'])) {
            $objects = ['objects' => [$this->bareObject($edge['receiverClass'], 'el receptor no se sigue por tokens: ' . (string) $edge['written'])], 'reason' => null, 'byView' => false];
        }
        if ($objects['objects'] === []) {
            $this->addNotSeen($inView, $file, ['file' => $file, 'line' => $line, 'symbol' => (string) $edge['from'], 'written' => (string) $edge['written'], 'reason' => 'el receptor no se tipa: ' . (string) ($objects['reason'] ?? '?')]);
            return;
        }
        $results = [];
        $foreign = [];
        foreach ($objects['objects'] as $object) {
            $class = (string) $object['class'];
            if (!$this->isBaseController($class)) {
                $foreign[$class] = true;
                continue;
            }
            $target = $this->graph->findMethod($class, $method);
            if ($target === null) {
                continue;
            }
            foreach ($this->resolveOn($target, $object, $context, $call, [], 0, $objects['byView']) as $result) {
                $results[] = $result;
            }
        }
        if ($results === []) {
            if ($foreign !== []) {
                $this->foreign[] = ['file' => $file, 'line' => $line, 'symbol' => (string) $edge['from'], 'written' => (string) $edge['written'], 'receiverClass' => array_keys($foreign)];
            } else {
                $this->addNotSeen($inView, $file, ['file' => $file, 'line' => $line, 'symbol' => (string) $edge['from'], 'written' => (string) $edge['written'], 'reason' => 'el método ' . $method . '() del receptor no pasa el nombre a un cargador de BaseController']);
            }
            return;
        }
        $family = in_array($method, ['render', '_render'], true) ? ($method === '_render' ? self::FAMILY_UNDERSCORE : self::FAMILY_RENDER) : self::familyOf($results);
        $tables = [];
        $chapters = [];
        foreach ($results as $k => $result) {
            if (isset($result['table'])) {
                $tables[] = $result;
                unset($results[$k]);
            } elseif (isset($result['chapter'])) {
                $chapters[(int) $result['chapter']][] = $result;
                unset($results[$k]);
            }
        }
        if ($results !== []) {
            $this->emit($edge, $file, $line, $call, $family, array_values($results), $inView, $context);
        }
        foreach ($tables as $result) {
            $this->emit($edge, $file, (int) $result['table'], $call, self::FAMILY_TABLE, [$result], $inView, $context);
        }
        foreach ($chapters as $chapter => $ofChapter) {
            $this->emit($edge, $file, $line, $call, $family, $ofChapter, $inView, $context, $chapter);
        }
    }

    /**
     * Resuelve una llamada a $target (el cargador o una plantilla) sobre un objeto: la carpeta, el nombre, los datos.
     *
     * @param string $target
     * @param array<string,mixed> $object
     * @param array<string,mixed> $context El de la llamada.
     * @param int $call El nombre del método llamado, en los tokens de $context.
     * @param string[] $via
     * @param int $depth
     * @param bool $byView
     * @return array<int,array<string,mixed>>
     */
    private function resolveOn(string $target, array $object, array $context, int $call, array $via, int $depth, bool $byView): array
    {
        $canonical = $this->graph->canonicalId($target) ?? $target;
        $lower = strtolower($canonical);
        if (isset($this->templates[$lower])) {
            $open = TokenIndex::nextSignificant($context['data']['tokens'], $call);
            $outer = $open !== null && isset($context['data']['match'][$open]) ? self::argument(self::arguments($context['data'], $open), 0, 'name') : null;
            $table = $outer !== null ? $this->tableNames($context, $outer['positions']) : null;
            if ($table === null) {
                return $this->viaTemplate($canonical, $context, $call, $via, $depth, $object, $byView);
            }
            $results = [];
            foreach ($table as $item) {
                foreach ($this->viaTemplate($canonical, $context, $call, $via, $depth, $object, $byView, $item['value'] ?? '', $item['reason'] ?? null) as $result) {
                    $result['table'] = $item['line'];
                    $result['tableValue'] = $item['value'];
                    $results[] = $result;
                }
            }
            return $results;
        }
        $leaf = match ($lower) {
            strtolower(self::BASE_CONTROLLER . '::render') => 'render',
            strtolower(self::BASE_CONTROLLER . '::_render') => '_render',
            default => null,
        };
        if ($leaf === null) {
            return [];
        }
        $data = $context['data'];
        $open = TokenIndex::nextSignificant($data['tokens'], $call);
        $arguments = $open !== null && isset($data['match'][$open]) ? self::arguments($data, $open) : [];
        $nameArgument = self::argument($arguments, 0, 'name');
        $dataArgument = self::argument($arguments, 1, 'data');
        $results = [];
        $names = [];
        if ($nameArgument === null) {
            $names[] = ['value' => $this->defaultName($canonical), 'reason' => null, 'line' => null];
        } else {
            $table = $this->tableNames($context, $nameArgument['positions']);
            $chapters = $table === null && $leaf === '_render' ? $this->manualNames($context, $nameArgument['positions'], $object['dir']['value']) : null;
            if ($table !== null) {
                foreach ($table as $item) {
                    $names[] = ['value' => $item['value'], 'reason' => $item['reason'] ?? null, 'line' => $item['line']];
                }
            } elseif ($chapters !== null) {
                foreach ($chapters as $chapter => $item) {
                    $names[] = ['value' => $item['value'], 'reason' => $item['reason'], 'line' => null] + ($item['value'] !== null ? ['chapter' => $chapter] : []);
                }
            } else {
                $value = $this->stringValue($context, $nameArgument['positions'], 0);
                $names[] = ['value' => $value['value'], 'reason' => $value['reason'], 'line' => null];
            }
        }
        $keys = $this->dataKeys($context, $dataArgument['positions'] ?? null, $dataArgument['positions'][0] ?? $call);
        foreach ($names as $name) {
            $result = [
                'class' => (string) $object['class'],
                'object' => $object,
                'leaf' => $leaf,
                'dir' => $object['dir'],
                'name' => $name['value'],
                'nameReason' => $name['reason'],
                'data' => $keys['entries'],
                'dataReason' => $keys['reason'],
                'via' => $via,
                'byView' => $byView,
            ];
            if ($name['line'] !== null) {
                $result['table'] = $name['line'];
            }
            if (isset($name['chapter'])) {
                $result['chapter'] = $name['chapter'];
            }
            $results[] = $result;
        }
        return $results;
    }

    /**
     * Una llamada a una plantilla: se entra en ella con sus parámetros atados a los argumentos de la llamada.
     *
     * @param string $template
     * @param array<string,mixed> $context
     * @param int $call
     * @param string[] $via
     * @param int $depth
     * @param array<string,mixed>|null $object El objeto sobre el que se llamó (null en un view() estático).
     * @param bool $byView
     * @param string|null $name El nombre de la tabla, que sustituye al primer argumento.
     * @param string|null $nameReason Por qué ese nombre de tabla no se ata (entonces, sin valor).
     * @return array<int,array<string,mixed>>
     */
    private function viaTemplate(string $template, array $context, int $call, array $via, int $depth, ?array $object = null, bool $byView = false, ?string $name = null, ?string $nameReason = null): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [];
        }
        $data = $context['data'];
        $open = TokenIndex::nextSignificant($data['tokens'], $call);
        $arguments = $open !== null && isset($data['match'][$open]) ? self::arguments($data, $open) : [];
        $bindings = $this->bind($template, $arguments, $context);
        $first = ((array) ($this->graph->symbol($template)['params'] ?? []))[0] ?? null;
        if ($name !== null && is_array($first) && is_string($first['name'] ?? null)) {
            $bindings[$first['name']] = $nameReason !== null ? ['value' => null, 'reason' => $nameReason] : ['value' => $name];
        }
        $via[] = $template;
        $results = [];
        $candidates = $this->graph->edges();
        foreach ($this->templates[strtolower($template)] as $position) {
            $edge = $candidates[$position];
            $located = $this->locate($position, $edge);
            if ($located === null) {
                continue;
            }
            [$file, $innerData, $innerCall] = $located;
            $inner = $this->context($file, $innerData, $innerCall);
            $inner['bindings'] = $bindings;
            $inner['this'] = $object !== null ? [$object] : null;
            $method = strtolower(self::edgeName($edge));
            $operator = TokenIndex::previousSignificant($innerData['tokens'], $innerCall);
            if ($operator === null) {
                continue;
            }
            if ($innerData['tokens'][$operator]->id === T_DOUBLE_COLON) {
                $owner = $object ?? $this->bareObject((string) ($this->graph->symbol($template)['owner'] ?? ''), 'una llamada estática sin objeto');
                $target = is_string($edge['to'] ?? null) ? $edge['to'] : null;
                if ($target !== null) {
                    foreach ($this->resolveOn($target, $owner, $inner, $innerCall, $via, $depth + 1, $byView) as $result) {
                        $results[] = $result;
                    }
                }
                continue;
            }
            $receiver = $this->receiverAt($innerData, (int) TokenIndex::previousSignificant($innerData['tokens'], $operator));
            $objects = $this->objectsOf($receiver, $inner);
            foreach ($objects['objects'] as $innerObject) {
                $class = (string) $innerObject['class'];
                if (!$this->isBaseController($class)) {
                    continue;
                }
                $target = $this->graph->findMethod($class, $method);
                if ($target !== null) {
                    foreach ($this->resolveOn($target, $innerObject, $inner, $innerCall, $via, $depth + 1, $byView || $objects['byView']) as $result) {
                        $results[] = $result;
                    }
                }
            }
        }
        return $results;
    }

    /**
     * Ata los parámetros de un método a los argumentos de una llamada (por posición o por nombre).
     *
     * @param string $method
     * @param array<int,array{name:?string,spread:bool,positions:int[]}> $arguments
     * @param array<string,mixed> $context
     * @return array<string,array<string,mixed>>
     */
    private function bind(string $method, array $arguments, array $context): array
    {
        $params = (array) ($this->graph->symbol($method)['params'] ?? []);
        $bindings = [];
        foreach ($arguments as $k => $argument) {
            if ($argument['spread']) {
                break;
            }
            $param = null;
            if ($argument['name'] !== null) {
                $param = '$' . $argument['name'];
            } elseif (is_array($params[$k] ?? null)) {
                $param = (string) ($params[$k]['name'] ?? '');
            }
            if ($param !== null && $param !== '') {
                $bindings[$param] = ['context' => $context, 'positions' => $argument['positions']];
            }
        }
        foreach ($params as $param) {
            if (!is_array($param) || isset($bindings[(string) ($param['name'] ?? '')]) || !is_string($param['default'] ?? null)) {
                continue;
            }
            $default = trim($param['default']);
            if (preg_match('/^([\'"])(.*)\1$/s', $default, $match) === 1 && !str_contains($match[2], '$')) {
                $bindings[(string) $param['name']] = ['value' => $match[2]];
            }
        }
        return $bindings;
    }

    /**
     * El nombre por omisión del primer parámetro de un cargador («index», «index.php»).
     *
     * @param string $method
     * @return string|null
     */
    private function defaultName(string $method): ?string
    {
        $param = ((array) ($this->graph->symbol($method)['params'] ?? []))[0] ?? null;
        $default = is_array($param) && is_string($param['default'] ?? null) ? trim($param['default']) : '';
        return preg_match('/^([\'"])(.*)\1$/s', $default, $match) === 1 ? $match[2] : null;
    }

    /**
     * La familia «tabla»: el nombre es `$fila['view']`, `$fila` es la variable de un foreach que contiene la llamada, y lo
     * que recorre es un arreglo literal (escrito ahí o asignado una vez a una variable) cuyas filas dan `'view' => 'literal'`.
     * Null si no es esa forma; si lo es y no se ata con certeza, una sola entrada sin valor y con su motivo.
     *
     * @param array<string,mixed> $context
     * @param int[] $positions
     * @return array<int,array{value:?string,line:int,reason?:string}>|null
     */
    private function tableNames(array $context, array $positions): ?array
    {
        $data = $context['data'];
        $tokens = $data['tokens'];
        if (count($positions) !== 4 || $tokens[$positions[0]]->id !== T_VARIABLE || $tokens[$positions[1]]->text !== '[' || $tokens[$positions[2]]->id !== T_CONSTANT_ENCAPSED_STRING || self::unquote($tokens[$positions[2]]->text) !== 'view') {
            return null;
        }
        $variable = $tokens[$positions[0]]->text;
        $line = $tokens[$positions[0]]->line;
        $loop = self::foreachOf($data, $variable, $positions[0]);
        if ($loop === null) {
            return self::tableFailure($line, "{$variable} no es la variable de un foreach que contenga la llamada");
        }
        $iterated = $loop['iterated'];
        $literal = null;
        if (self::isArrayLiteral($data, $iterated)) {
            $literal = $iterated;
        } elseif (count($iterated) === 1 && $tokens[$iterated[0]]->id === T_VARIABLE) {
            $scope = $context['scope'];
            $reaching = Expression::reachingAssignments($tokens, $tokens[$iterated[0]]->text, is_array($scope) ? (int) $scope['start'] : -1, $loop['keyword'], $scope === null ? self::functionPositions($data) : []);
            if ($reaching['reason'] === null && count($reaching['assignments']) === 1) {
                $equals = $reaching['assignments'][0]['equals'];
                $assigned = self::significant($data, $equals + 1, self::statementEnd($data, $equals + 1));
                $literal = self::isArrayLiteral($data, $assigned) ? $assigned : null;
            }
        }
        if ($literal === null) {
            return self::tableFailure($line, 'lo que recorre el foreach no es un arreglo literal ni una variable asignada una vez con uno');
        }
        $found = [];
        $rows = $tokens[$literal[0]]->text === '[' ? array_slice($literal, 1, -1) : array_slice($literal, 2, -1);
        foreach (self::splitTopLevel($data, $rows, ',') as $row) {
            if ($row === []) {
                continue;
            }
            $value = $row;
            foreach (self::topLevel($data, $row) as $k => $i) {
                if ($tokens[$i]->id === T_DOUBLE_ARROW) {
                    $value = array_slice($row, $k + 1);
                    break;
                }
            }
            if ($value === [] || !self::isArrayLiteral($data, $value)) {
                return self::tableFailure($line, 'la fila de la línea ' . $tokens[$row[0]]->line . ' no es un arreglo literal');
            }
            $name = null;
            $cells = $tokens[$value[0]]->text === '[' ? array_slice($value, 1, -1) : array_slice($value, 2, -1);
            foreach (self::splitTopLevel($data, $cells, ',') as $cell) {
                $cell = array_values($cell);
                if (count($cell) === 3 && $tokens[$cell[0]]->id === T_CONSTANT_ENCAPSED_STRING && self::unquote($tokens[$cell[0]]->text) === 'view' && $tokens[$cell[1]]->id === T_DOUBLE_ARROW && $tokens[$cell[2]]->id === T_CONSTANT_ENCAPSED_STRING && $tokens[$cell[2]]->text[0] === "'") {
                    $name = ['value' => self::unquote($tokens[$cell[2]]->text), 'line' => $tokens[$cell[2]]->line];
                }
            }
            if ($name === null) {
                return self::tableFailure($line, 'la fila de la línea ' . $tokens[$value[0]]->line . " no da 'view' con un literal");
            }
            $found[] = $name;
        }
        return $found !== [] ? $found : self::tableFailure($line, 'el arreglo que recorre el foreach está vacío');
    }

    /**
     * La tabla que no se ata: una sola entrada sin valor, con su motivo.
     *
     * @param int $line
     * @param string $why
     * @return array<int,array{value:?string,line:int,reason?:string}>
     */
    private static function tableFailure(int $line, string $why): array
    {
        return [['value' => null, 'line' => $line, 'reason' => "tabla: {$why}"]];
    }

    /**
     * Los capítulos del manual que pinta `'manual/' . $x['idioma'] . '/' . $x['slug'] . '.php'`: los que declara el índice de
     * esa carpeta, leído por tokens. Null si no es esa forma exacta; si lo es y no hay capítulos, una entrada con su motivo.
     *
     * @param array<string,mixed> $context
     * @param int[] $positions
     * @param string|null $dir La carpeta del cargador.
     * @return array<int,array{value:?string,reason:?string}>|null
     */
    private function manualNames(array $context, array $positions, ?string $dir): ?array
    {
        $tokens = $context['data']['tokens'];
        if ($dir === null || !isset($positions[2])) {
            return null;
        }
        $variable = $tokens[$positions[2]];
        $written = implode('', array_map(fn(int $i): string => $tokens[$i]->text, $positions));
        if ($variable->id !== T_VARIABLE || $written !== "'" . self::MANUAL_DIR . "'.{$variable->text}['idioma'].'/'.{$variable->text}['slug'].'.php'") {
            return null;
        }
        $file = self::normalize($dir . '/' . self::MANUAL_DIR . 'index.php');
        $data = $file !== null ? $this->fileData($file) : null;
        if ($data === null) {
            return [['value' => null, 'reason' => 'el índice del manual (' . self::MANUAL_DIR . 'index.php) no existe']];
        }
        $names = [];
        foreach (self::returnedRows($data) as $row) {
            $texts = self::literalTexts($data, $row);
            if (array_diff(self::MANUAL_KEYS, array_keys($texts)) === []) {
                $names[] = ['value' => self::MANUAL_DIR . $texts['idioma'] . '/' . $texts['slug'] . '.php', 'reason' => null];
            }
        }
        return $names !== [] ? $names : [['value' => null, 'reason' => 'el índice del manual (' . $file . ') no declara ningún capítulo']];
    }

    /**
     * Las filas del arreglo literal que devuelve un archivo (`return [ [...], … ];`); las que no son un arreglo literal, no.
     *
     * @param array<string,mixed> $data
     * @return array<int,int[]>
     */
    private static function returnedRows(array $data): array
    {
        $functions = self::functionPositions($data);
        foreach ($data['tokens'] as $i => $token) {
            if ($token->id !== T_RETURN || isset($functions[$i])) {
                continue;
            }
            $returned = self::significant($data, $i + 1, self::statementEnd($data, $i + 1));
            return array_values(array_filter(self::arrayElements($data, $returned), fn(array $row): bool => self::isArrayLiteral($data, $row)));
        }
        return [];
    }

    /**
     * Los elementos de un arreglo literal; ninguno si no lo es.
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @return array<int,int[]>
     */
    private static function arrayElements(array $data, array $positions): array
    {
        if (!self::isArrayLiteral($data, $positions)) {
            return [];
        }
        $inner = array_slice($positions, $data['tokens'][$positions[0]]->text === '[' ? 1 : 2, -1);
        return array_map(array_values(...), self::splitTopLevel($data, $inner, ','));
    }

    /**
     * Las claves de un arreglo literal cuyo valor es una cadena entre comillas simples.
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @return array<string,string>
     */
    private static function literalTexts(array $data, array $positions): array
    {
        $tokens = $data['tokens'];
        $texts = [];
        foreach (self::arrayElements($data, $positions) as $cell) {
            if (count($cell) === 3 && $tokens[$cell[1]]->id === T_DOUBLE_ARROW && str_starts_with($tokens[$cell[0]]->text, "'") && str_starts_with($tokens[$cell[2]]->text, "'")) {
                $texts[self::unquote($tokens[$cell[0]]->text)] = self::unquote($tokens[$cell[2]]->text);
            }
        }
        return $texts;
    }

    /**
     * El foreach más interno que da valor a $variable (`as $variable` o `as $k => $variable`) y cuyo cuerpo contiene
     * $position: su palabra clave y lo que recorre.
     *
     * @param array<string,mixed> $data
     * @param string $variable
     * @param int $position
     * @return array{keyword:int,iterated:int[]}|null
     */
    private static function foreachOf(array $data, string $variable, int $position): ?array
    {
        $tokens = $data['tokens'];
        for ($i = $position - 1; $i >= 0; $i--) {
            if ($tokens[$i]->id !== T_FOREACH) {
                continue;
            }
            $open = TokenIndex::nextSignificant($tokens, $i);
            if ($open === null || !self::char($tokens[$open], '(') || !isset($data['match'][$open])) {
                continue;
            }
            $close = (int) $data['match'][$open];
            $inner = self::significant($data, $open + 1, $close);
            $as = null;
            foreach (self::topLevel($data, $inner) as $k => $j) {
                if ($tokens[$j]->id === T_AS) {
                    $as = $k;
                }
            }
            $last = end($inner);
            if ($as === null || $last === false || $tokens[$last]->id !== T_VARIABLE || $tokens[$last]->text !== $variable) {
                continue;
            }
            $body = TokenIndex::nextSignificant($tokens, $close);
            if ($body === null) {
                continue;
            }
            if (self::char($tokens[$body], '{') && isset($data['match'][$body])) {
                $end = (int) $data['match'][$body];
            } elseif (self::char($tokens[$body], ':')) {
                $end = null;
                $nested = 0;
                $count = count($tokens);
                for ($j = $body + 1; $j < $count && $end === null; $j++) {
                    $paren = $tokens[$j]->id === T_FOREACH ? TokenIndex::nextSignificant($tokens, $j) : null;
                    $after = $paren !== null && isset($data['match'][$paren]) ? TokenIndex::nextSignificant($tokens, (int) $data['match'][$paren]) : null;
                    if ($after !== null && self::char($tokens[$after], ':')) {
                        $nested++;
                    } elseif ($tokens[$j]->id === T_ENDFOREACH) {
                        if ($nested === 0) {
                            $end = $j;
                        } else {
                            $nested--;
                        }
                    }
                }
                $end ??= $count;
            } else {
                $end = self::statementEnd($data, $body);
            }
            if ($body < $position && $position <= $end) {
                return ['keyword' => $i, 'iterated' => array_slice($inner, 0, $as)];
            }
        }
        return null;
    }

    /**
     * Apunta un sitio con sus resoluciones (una por cada objeto que puede ser el receptor).
     *
     * @param array<string,mixed> $edge
     * @param string $file
     * @param int $line
     * @param int $call
     * @param string $family
     * @param array<int,array<string,mixed>> $results
     * @param bool $inView
     * @param array<string,mixed> $context
     * @param int|null $chapter Cuál de los capítulos del manual que pinta esa llamada.
     * @return void
     */
    private function emit(array $edge, string $file, int $line, int $call, string $family, array $results, bool $inView, array $context, ?int $chapter = null): void
    {
        if ($results === []) {
            $this->addNotSeen($inView, $file, ['file' => $file, 'line' => $line, 'symbol' => (string) $edge['from'], 'written' => (string) $edge['written'], 'reason' => 'la plantilla no llega a un cargador de BaseController']);
            return;
        }
        $id = $file . ':' . $line . '#' . $call . ($family === self::FAMILY_TABLE ? 't' : '') . ($chapter !== null ? sprintf('c%03d', $chapter) : '');
        $original = null;
        if ($family !== self::FAMILY_TABLE) {
            $open = TokenIndex::nextSignificant($context['data']['tokens'], $call);
            $nameArgument = $open !== null ? self::argument(self::arguments($context['data'], $open), 0, 'name') : null;
            $original = $nameArgument !== null ? $this->stringValue($context, $nameArgument['positions'], 0)['value'] : null;
        }
        $resolutions = [];
        foreach ($results as $result) {
            $result['original'] = $result['tableValue'] ?? $original ?? $result['name'];
            $resolutions[] = $this->finish($result);
        }
        $first = $resolutions[0];
        $paths = array_values(array_unique(array_map(fn(array $r): string => (string) ($r['resolved'] ?? '?'), $resolutions)));
        $site = [
            'id' => $id,
            'file' => $file,
            'line' => $line,
            'symbol' => (string) $edge['from'],
            'family' => $family,
            'receiverClass' => $first['class'],
            'dir' => ['value' => $first['dir']['value'], 'at' => $first['dir']['at']],
            'prefix' => $first['prefix'],
            'name' => $first['name'],
            'resolved' => count($paths) === 1 ? $first['resolved'] : null,
            'exists' => count($paths) === 1 && $first['exists'],
            'precision' => $first['precision'],
            'data' => self::publicEntries($first['data']),
            'globals' => self::publicEntries($first['globals']),
        ];
        if ($first['via'] !== []) {
            $site['via'] = $first['via'];
        }
        if ($first['reason'] !== null) {
            $site['reason'] = $first['reason'];
        }
        if (count($paths) > 1) {
            $site['alternatives'] = $paths;
            $site['reason'] = 'según quién pinte la vista que llama, ' . count($paths) . ' archivos distintos';
            $site['precision'] = self::DYNAMIC;
        }
        if ($first['dataReason'] !== null) {
            $site['dataReason'] = $first['dataReason'];
        }
        if ($first['globalsReason'] !== null) {
            $site['globalsReason'] = $first['globalsReason'];
        }
        if ($inView) {
            $this->viewSites[$file][] = $site;
        } else {
            $this->sites[] = $site;
        }
        foreach ($resolutions as $resolution) {
            if ($resolution['resolved'] !== null) {
                $this->renders($resolution['resolved'], $id, $resolution);
            }
        }
    }

    /**
     * Las piezas de una resolución juntas: el prefijo, la ruta, si existe y la precisión.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function finish(array $result): array
    {
        $object = $result['object'];
        $dir = $result['dir'];
        $extension = $result['leaf'] === 'render' ? $this->extension['value'] : '';
        $prefix = ['value' => '', 'at' => null];
        if ($result['via'] !== []) {
            $prefix['at'] = $this->templateAt((string) end($result['via']));
        }
        $reason = null;
        $resolved = null;
        $name = $result['name'];
        if ($name === null) {
            $reason = 'el nombre no se resuelve: ' . (string) $result['nameReason'];
        } elseif ($dir['value'] === null) {
            $reason = 'la carpeta no se resuelve: ' . (string) $dir['reason'];
        } elseif ($extension === null) {
            $reason = 'la extensión no se lee: ' . (string) $this->extension['reason'];
        } else {
            $resolved = self::normalize($dir['value'] . '/' . $name . $extension);
            if ($resolved === null) {
                $reason = self::OUTSIDE_ROOT . ': ' . SymbolIndex::printable(mb_substr($dir['value'] . '/' . $name . $extension, 0, 120));
            }
        }
        $original = $result['original'] ?? null;
        $shown = is_string($original) ? $original : $name;
        if (is_string($original) && is_string($name)) {
            $cut = strrpos($name, trim($original, '/'));
            $prefix['value'] = $cut !== false ? ltrim(mb_substr($name, 0, $cut), '/') : '';
        }
        return [
            'class' => (string) $object['class'],
            'object' => $object,
            'dir' => $dir,
            'prefix' => $prefix,
            'name' => $shown,
            'resolved' => $resolved,
            'exists' => $resolved !== null && is_file($this->root . '/' . $resolved),
            'precision' => match (true) {
                $reason !== null => self::DYNAMIC,
                isset($result['chapter']) => self::BY_CONVENTION,
                default => $result['byView'] ? self::BY_VIEW : self::EXACT,
            },
            'reason' => $reason,
            'data' => $result['data'],
            'dataReason' => $result['dataReason'],
            'globals' => $object['globals'],
            'globalsReason' => $object['globalsReason'],
            'via' => $result['via'],
        ];
    }

    /**
     * Dónde está el cargador interno de una plantilla (el que pone el prefijo).
     *
     * @param string $template
     * @return string|null
     */
    private function templateAt(string $template): ?string
    {
        $position = $this->templates[strtolower($template)][0] ?? null;
        $edges = $this->graph->edges();
        return $position !== null && isset($edges[$position]) ? (string) $edges[$position]['at'] : null;
    }

    /**
     * Una vista pintada: quién la pinta, con qué objeto (`$this`) y qué variables le llegan, en el orden de extract().
     *
     * @param string $view
     * @param string $site
     * @param array<string,mixed> $resolution
     * @return void
     */
    private function renders(string $view, string $site, array $resolution): void
    {
        $object = $resolution['object'];
        $signature = (string) $object['class'] . '|' . (string) ($object['dir']['value'] ?? '?');
        $this->addContext($view, $signature, $object);
        $globals = (array) $resolution['globals'];
        foreach ((array) $resolution['data'] as $key => $entry) {
            $entry['site'] = $site;
            $entry['from'] = 'data';
            if (isset($globals[$key])) {
                $entry['overridden'] = true;
            }
            $this->bindVariable($view, '$' . $key, $entry);
        }
        foreach ($globals as $key => $entry) {
            $entry['site'] = $site;
            $entry['from'] = 'global';
            $this->bindVariable($view, '$' . $key, $entry);
        }
    }

    /**
     * Un objeto más que pinta una vista (su `$this`), hasta el tope; el que no cabe se dice en notSeen.
     *
     * @param string $view
     * @param string $signature
     * @param array<string,mixed> $object
     * @return void
     */
    private function addContext(string $view, string $signature, array $object): void
    {
        if (isset($this->viewThis[$view][$signature])) {
            return;
        }
        if (count($this->viewThis[$view] ?? []) >= $this->maxContexts) {
            $this->capped['contexts|' . $view] = ['file' => $view, 'line' => 0, 'symbol' => $view, 'written' => '', 'reason' => "más de {$this->maxContexts} objetos distintos pintan la vista: los demás no tipan su \$this ni sus parciales"];
            return;
        }
        $this->viewThis[$view][$signature] = $object;
    }

    /**
     * @param string $view
     * @param string $variable
     * @param array<string,mixed> $entry
     * @return void
     */
    private function bindVariable(string $view, string $variable, array $entry): void
    {
        //El mismo sitio en una vuelta posterior sustituye: lo que le llega a la vista que pinta pudo crecer entre vueltas.
        foreach ($this->viewBound[$view][$variable] ?? [] as $k => $existing) {
            if (($existing['site'] ?? null) === $entry['site'] && ($existing['from'] ?? null) === $entry['from'] && ($existing['at'] ?? null) === ($entry['at'] ?? null)) {
                $this->viewBound[$view][$variable][$k] = $entry;
                return;
            }
        }
        $this->viewBound[$view][$variable][] = $entry;
    }

    /**
     * Las vistas, por vueltas: cada vuelta rehace los sitios de las vistas ya tipadas hasta que nada cambia.
     *
     * @param array<int,array<string,mixed>> $candidates
     * @return void
     */
    private function viewRounds(array $candidates): void
    {
        $byFile = [];
        foreach ($candidates as $position => $edge) {
            [$file] = self::splitAt((string) $edge['at']);
            if (!isset($this->innerEdges[$position]) && $this->inView((string) $edge['at'])) {
                $byFile[$file][$position] = $edge;
            }
        }
        $includes = [];
        foreach (array_keys($this->universe) as $view) {
            $includes[$view] = true;
        }
        $previous = '';
        $stable = false;
        for ($round = 1; $round <= $this->maxRounds; $round++) {
            $this->viewSites = [];
            $this->viewNotSeen = [];
            foreach (array_keys($byFile + $includes) as $view) {
                foreach ($byFile[$view] ?? [] as $position => $edge) {
                    $this->handleEdge($position, $edge, $round);
                }
                $this->includesOf($view);
            }
            $signature = md5(serialize([array_map(fn(array $objects): array => array_keys($objects), $this->viewThis), $this->viewBound]));
            if ($signature === $previous) {
                $stable = true;
                break;
            }
            $previous = $signature;
        }
        if (!$stable) {
            $this->capped['rounds'] = ['file' => '', 'line' => 0, 'symbol' => '', 'written' => '', 'reason' => "las vistas no se estabilizan en {$this->maxRounds} vueltas: lo que pintan las más anidadas puede quedar incompleto"];
        }
    }

    /**
     * Los include y require de una vista: comparten su `$this` y sus variables.
     *
     * @param string $view
     * @return void
     */
    private function includesOf(string $view): void
    {
        $data = $this->fileData($view);
        if ($data === null) {
            return;
        }
        $tokens = $data['tokens'];
        foreach ($tokens as $i => $token) {
            if (!in_array($token->id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                continue;
            }
            $context = $this->context($view, $data, $i);
            $positions = [];
            $end = self::statementEnd($data, $i + 1);
            for ($j = $i + 1; $j < $end; $j++) {
                if (!in_array($tokens[$j]->id, self::IGNORABLE, true)) {
                    $positions[] = $j;
                }
            }
            if ($positions !== [] && $tokens[$positions[0]]->text === '(' && ($data['match'][$positions[0]] ?? null) === end($positions)) {
                $positions = array_slice($positions, 1, -1);
            }
            $value = $this->stringValue($context, $positions, 0);
            $resolved = $value['value'] !== null ? self::normalize($value['value']) : null;
            if ($value['value'] !== null && $resolved === null) {
                $value['reason'] = self::OUTSIDE_ROOT . ': ' . SymbolIndex::printable(mb_substr($value['value'], 0, 120));
            }
            $id = $view . ':' . $token->line . '#' . $i;
            $site = [
                'id' => $id,
                'file' => $view,
                'line' => $token->line,
                'symbol' => $this->symbolAt($view, $token->line),
                'family' => self::FAMILY_INCLUDE,
                'receiverClass' => null,
                'dir' => ['value' => null, 'at' => null],
                'prefix' => ['value' => '', 'at' => null],
                'name' => $resolved,
                'resolved' => $resolved,
                'exists' => $resolved !== null && is_file($this->root . '/' . $resolved),
                'precision' => $resolved !== null ? self::EXACT : self::DYNAMIC,
                'data' => [],
                'globals' => [],
            ];
            if ($resolved === null) {
                $site['reason'] = 'la ruta no se resuelve: ' . (string) $value['reason'];
            }
            $this->viewSites[$view][] = $site;
            if ($resolved === null || $resolved === $view) {
                continue;
            }
            foreach ($this->viewThis[$view] ?? [] as $signature => $object) {
                $this->addContext($resolved, $signature, $object);
            }
            foreach ($this->viewBound[$view] ?? [] as $variable => $entries) {
                foreach ($entries as $entry) {
                    if (($entry['from'] ?? null) !== 'incluye') {
                        $entry['from'] = 'incluye';
                        $entry['site'] = $id;
                        $this->bindVariable($resolved, $variable, $entry);
                    }
                }
            }
            foreach (self::assignedVariables($data) as $variable => $line) {
                $this->bindVariable($resolved, $variable, ['site' => $id, 'from' => 'incluye', 'at' => $view . ':' . $line]);
            }
        }
    }

    //──── Objetos ─────────────────────────────────────────────────────────────────────────────────

    /**
     * La expresión que acaba en $end, leída hacia atrás: `$this`, `$this->prop`, `$var`, `new Clase(...)`, una llamada
     * a un método sobre otra de estas, o algo que no se sigue.
     *
     * @param array<string,mixed> $data
     * @param int $end
     * @return array<string,mixed>
     */
    private function receiverAt(array $data, int $end): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        if ($end < 0 || !isset($tokens[$end])) {
            return ['kind' => 'unknown', 'text' => ''];
        }
        $token = $tokens[$end];
        if ($token->id === T_VARIABLE) {
            return $token->text === '$this' ? ['kind' => 'this'] : ['kind' => 'var', 'name' => $token->text, 'pos' => $end];
        }
        $before = TokenIndex::previousSignificant($tokens, $end);
        if (in_array($token->id, self::NAME_TOKENS, true) && $before !== null) {
            if ($tokens[$before]->id === T_NEW) {
                return ['kind' => 'new', 'class' => $this->className($data, $end), 'open' => null];
            }
            if ($token->id === T_STRING && in_array($tokens[$before]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                $owner = $this->receiverAt($data, (int) TokenIndex::previousSignificant($tokens, $before));
                return $owner['kind'] === 'this' ? ['kind' => 'prop', 'name' => $token->text] : ['kind' => 'unknown', 'text' => '…->' . $token->text];
            }
        }
        if (self::char($token, ')') && isset($data['back'][$end])) {
            $open = (int) $data['back'][$end];
            $name = TokenIndex::previousSignificant($tokens, $open);
            if ($name !== null && in_array($tokens[$name]->id, self::NAME_TOKENS, true)) {
                $operator = TokenIndex::previousSignificant($tokens, $name);
                if ($operator !== null && in_array($tokens[$operator]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                    return ['kind' => 'call', 'method' => $tokens[$name]->text, 'open' => $open, 'inner' => $this->receiverAt($data, (int) TokenIndex::previousSignificant($tokens, $operator))];
                }
                if ($operator !== null && $tokens[$operator]->id === T_NEW) {
                    return ['kind' => 'new', 'class' => $this->className($data, $name), 'open' => $open];
                }
                return ['kind' => 'unknown', 'text' => $tokens[$name]->text . '(…)'];
            }
            $first = TokenIndex::nextSignificant($tokens, $open);
            if ($name !== null && !in_array($tokens[$name]->id, [T_VARIABLE, T_STRING], true) && !self::char($tokens[$name], ']') && !self::char($tokens[$name], ')') && $first !== null && $tokens[$first]->id === T_NEW) {
                return $this->receiverAt($data, (int) TokenIndex::previousSignificant($tokens, $end));
            }
        }
        return ['kind' => 'unknown', 'text' => $token->text];
    }

    /**
     * Los objetos que puede ser un receptor, con su carpeta y sus variables globales.
     *
     * @param array<string,mixed> $receiver
     * @param array<string,mixed> $context
     * @return array{objects:array<int,array<string,mixed>>,reason:?string,byView:bool}
     */
    private function objectsOf(array $receiver, array $context): array
    {
        $kind = (string) $receiver['kind'];
        if ($kind === 'this') {
            if (is_array($context['this'])) {
                return ['objects' => array_values($context['this']), 'reason' => null, 'byView' => (bool) $context['thisByView']];
            }
            if ($context['class'] === null) {
                return ['objects' => [], 'reason' => '$this fuera de una clase y de una vista que alguien pinte', 'byView' => false];
            }
            $object = $this->applySetters($this->classObject((string) $context['class']), $context, ['$this']);
            return ['objects' => [$object], 'reason' => null, 'byView' => false];
        }
        if ($kind === 'prop') {
            $owners = $this->objectsOf(['kind' => 'this'], $context);
            $objects = [];
            $reason = $owners['reason'];
            foreach ($owners['objects'] as $owner) {
                $object = $this->propertyObject((string) $owner['class'], (string) $receiver['name']);
                if ($object === null) {
                    $reason = 'la propiedad $this->' . (string) $receiver['name'] . ' no se asigna con new en ' . (string) $owner['class'] . ' ni en sus padres';
                    continue;
                }
                $objects[] = $this->applySetters($object, $context, ['$this', '->', (string) $receiver['name']]);
            }
            return ['objects' => $objects, 'reason' => $objects === [] ? $reason : null, 'byView' => $owners['byView']];
        }
        if ($kind === 'new') {
            $class = $receiver['class'];
            if (!is_string($class)) {
                return ['objects' => [], 'reason' => 'new con una clase que no se resuelve', 'byView' => false];
            }
            return ['objects' => [$this->newObject($class, is_int($receiver['open']) ? $receiver['open'] : null, $context)], 'reason' => null, 'byView' => false];
        }
        if ($kind === 'call') {
            $inner = $this->objectsOf((array) $receiver['inner'], $context);
            $method = strtolower((string) $receiver['method']);
            if (!in_array($method, ['setinstanceviewdir', 'setvariables'], true)) {
                return ['objects' => [], 'reason' => 'el receptor sale de ->' . (string) $receiver['method'] . '()', 'byView' => false];
            }
            $arguments = self::arguments($context['data'], (int) $receiver['open']);
            $objects = [];
            foreach ($inner['objects'] as $object) {
                $objects[] = $this->applyCall($object, $method, $arguments[0]['positions'] ?? [], $context, (int) $receiver['open']);
            }
            return ['objects' => $objects, 'reason' => $inner['reason'], 'byView' => $inner['byView']];
        }
        if ($kind === 'var') {
            return $this->variableObjects((string) $receiver['name'], (int) $receiver['pos'], $context);
        }
        return ['objects' => [], 'reason' => 'forma del receptor que no se sigue: ' . SymbolIndex::printable((string) ($receiver['text'] ?? '')), 'byView' => false];
    }

    /**
     * Los objetos de una variable: su asignación en la función (o en la vista), lo que le llega a la vista, o el tipo de
     * su parámetro.
     *
     * @param string $name
     * @param int $position
     * @param array<string,mixed> $context
     * @return array{objects:array<int,array<string,mixed>>,reason:?string,byView:bool}
     */
    private function variableObjects(string $name, int $position, array $context): array
    {
        $data = $context['data'];
        $tokens = $data['tokens'];
        $scope = $context['scope'];
        $start = is_array($scope) ? (int) $scope['start'] : -1;
        $depth = (int) ($context['depth'] ?? 0);
        if ($depth > self::MAX_DEPTH * 2) {
            return ['objects' => [], 'reason' => "demasiadas indirecciones al seguir {$name}", 'byView' => false];
        }
        $context['depth'] = $depth + 1;
        $reaching = Expression::reachingAssignments($tokens, $name, $start, $position, $scope === null ? self::functionPositions($data) : []);
        if ($reaching['reason'] !== null) {
            return ['objects' => [], 'reason' => $reaching['reason'], 'byView' => false];
        }
        //La asignación de la propia sentencia (`$x = $x->algo()`) no da el valor de lo que se lee a su derecha.
        $reaching['assignments'] = array_values(array_filter($reaching['assignments'], fn(array $a): bool => self::statementEnd($data, $a['equals'] + 1) < $position));
        if (count($reaching['assignments']) === 1) {
            $assignment = $reaching['assignments'][0];
            $end = self::statementEnd($data, $assignment['equals'] + 1);
            $last = TokenIndex::previousSignificant($tokens, $end);
            $assignContext = $context;
            $assignContext['position'] = $assignment['equals'] + 1;
            $objects = $last !== null && $last > $assignment['equals'] ? $this->objectsOf($this->receiverAt($data, $last), $assignContext) : ['objects' => [], 'reason' => 'asignación vacía', 'byView' => false];
            $applied = [];
            foreach ($objects['objects'] as $object) {
                $applied[] = $this->applySetters($object, $context, [$name], $assignment['equals']);
            }
            return ['objects' => $applied, 'reason' => $objects['reason'], 'byView' => $objects['byView']];
        }
        if ($reaching['assignments'] !== []) {
            return ['objects' => [], 'reason' => "{$name} se asigna más de una vez antes de la llamada", 'byView' => false];
        }
        if ($scope === null && $this->inView($context['file'] . ':0')) {
            $objects = [];
            foreach ($this->viewBound[$context['file']][$name] ?? [] as $entry) {
                foreach ((array) ($entry['objects'] ?? []) as $object) {
                    if (is_array($object)) {
                        $objects[(string) $object['class'] . '|' . (string) ($object['dir']['value'] ?? '?')] = $object;
                    }
                }
            }
            if ($objects === []) {
                $declared = $this->docVarClass($data, $name);
                if ($declared !== null && $this->isBaseController($declared)) {
                    $object = $this->classObject($declared);
                    $object['docVar'] = true;
                    $objects[] = $object;
                }
            }
            return ['objects' => array_values($objects), 'reason' => $objects === [] ? "{$name} no se asigna en la vista, no le llega un objeto de quien la pinta y no tiene un @var de controlador" : null, 'byView' => true];
        }
        if (is_array($scope) && in_array($name, (array) $scope['uses'], true)) {
            $outer = $context;
            $outer['position'] = (int) $scope['keyword'];
            $outer['scope'] = self::scopeAt($data, (int) $scope['keyword']);
            return $this->variableObjects($name, (int) $scope['keyword'], $outer);
        }
        if (isset($context['bindings'][$name]) && isset($context['bindings'][$name]['context'])) {
            $binding = $context['bindings'][$name];
            $positions = (array) $binding['positions'];
            if ($positions !== []) {
                return $this->objectsOf($this->receiverAt($binding['context']['data'], (int) end($positions)), $binding['context']);
            }
        }
        if (is_array($scope)) {
            $symbol = $this->graph->symbol($this->symbolAt($context['file'], (int) $scope['line']));
            foreach ((array) ($symbol['params'] ?? []) as $param) {
                if (is_array($param) && ($param['name'] ?? null) === $name && is_string($param['classType'] ?? null)) {
                    return ['objects' => [$this->bareObject($param['classType'], "{$name} es un parámetro: su carpeta la da quien llama")], 'reason' => null, 'byView' => false];
                }
            }
        }
        return ['objects' => [], 'reason' => "{$name} no se asigna en su función", 'byView' => false];
    }

    /**
     * La clase del `@var Clase $variable` de una vista, resuelta como en su archivo; null si no hay o no es una clase.
     *
     * @param array<string,mixed> $data
     * @param string $name
     * @return string|null
     */
    private function docVarClass(array $data, string $name): ?string
    {
        foreach ($data['tokens'] as $i => $token) {
            if ($token->id !== T_DOC_COMMENT && $token->id !== T_COMMENT) {
                continue;
            }
            if (preg_match('/@var\s+(\\\\?[A-Za-z_][\w\\\\]*)\s+' . preg_quote($name, '/') . '\b/', $token->text, $match) === 1) {
                return TokenIndex::resolveClass($match[1], (string) self::lastAt((array) $data['namespaces'], $i, ''), (array) self::lastAt((array) $data['usesSnapshots'], $i, []));
            }
        }
        return null;
    }

    /**
     * El objeto de una propiedad: el `$this->prop = …` de su clase o de sus padres (antes el del constructor).
     *
     * @param string $class
     * @param string $property
     * @return array<string,mixed>|null
     */
    private function propertyObject(string $class, string $property): ?array
    {
        $key = strtolower($class) . '|' . $property;
        if (!array_key_exists($key, $this->propertyObjects)) {
            $this->propertyObjects[$key] = null;
            $this->propertyObjects[$key] = $this->findPropertyObject($class, $property);
        }
        return $this->propertyObjects[$key];
    }

    /**
     * @param string $class
     * @param string $property
     * @return array<string,mixed>|null
     */
    private function findPropertyObject(string $class, string $property): ?array
    {
        $current = $this->graph->typeId($class);
        $seen = [];
        while ($current !== null && !isset($seen[$current])) {
            $seen[$current] = true;
            $symbol = $this->graph->symbol($current);
            $file = is_string($symbol['file'] ?? null) ? $symbol['file'] : null;
            $data = $file !== null ? $this->fileData($file) : null;
            if ($file !== null && $data !== null) {
                $range = self::classRange($data, $current);
                $found = null;
                if ($range !== null) {
                    $tokens = $data['tokens'];
                    for ($i = $range['start']; $i < $range['end']; $i++) {
                        if ($tokens[$i]->id !== T_VARIABLE || $tokens[$i]->text !== '$this') {
                            continue;
                        }
                        $arrow = TokenIndex::nextSignificant($tokens, $i);
                        $name = $arrow !== null ? TokenIndex::nextSignificant($tokens, $arrow) : null;
                        $equals = $name !== null ? TokenIndex::nextSignificant($tokens, $name) : null;
                        if ($equals === null || $tokens[(int) $arrow]->id !== T_OBJECT_OPERATOR || $tokens[(int) $name]->text !== $property || !self::char($tokens[$equals], '=')) {
                            continue;
                        }
                        $scope = self::scopeAt($data, $i);
                        $inConstructor = $scope !== null && strtolower((string) $scope['name']) === '__construct';
                        if ($found === null || $inConstructor) {
                            $found = $equals;
                        }
                        if ($inConstructor) {
                            break;
                        }
                    }
                }
                if ($found !== null) {
                    $end = self::statementEnd($data, $found + 1);
                    $last = TokenIndex::previousSignificant($data['tokens'], $end);
                    $context = $this->context($file, $data, $found + 1);
                    $context['class'] = $class;
                    $objects = $last !== null ? $this->objectsOf($this->receiverAt($data, $last), $context) : ['objects' => []];
                    return $objects['objects'][0] ?? null;
                }
            }
            $parent = $symbol['extends'] ?? null;
            $current = is_string($parent) ? $this->graph->typeId($parent) : null;
        }
        $declared = $this->graph->findProperty($class, $property);
        return is_array($declared) && is_string($declared['classType'] ?? null) ? $this->bareObject($declared['classType'], 'la propiedad solo declara su tipo: su carpeta no se lee') : null;
    }

    /**
     * Los `->setInstanceViewDir(…)` y `->setVariables(…)` sobre el mismo receptor que dominan la llamada en su función. Un
     * setInstanceViewDir() que no la domina (en un if, en un `case`) deja la carpeta sin resolver, con las dos posibles.
     *
     * @param array<string,mixed> $object
     * @param array<string,mixed> $context
     * @param string[] $receiver Los textos de los tokens del receptor (`$this`, `->`, `prop`).
     * @param int|null $after Desde dónde mirar (la asignación de una variable).
     * @return array<string,mixed>
     */
    private function applySetters(array $object, array $context, array $receiver, ?int $after = null): array
    {
        $data = $context['data'];
        $tokens = $data['tokens'];
        $scope = $context['scope'];
        $start = $after ?? (is_array($scope) ? (int) $scope['start'] : 0);
        $call = (int) $context['position'];
        for ($i = $start + 1; $i < $call; $i++) {
            if ($tokens[$i]->text !== $receiver[0] || self::scopeAt($data, $i) !== $scope) {
                continue;
            }
            $j = $i;
            $matches = true;
            foreach (array_slice($receiver, 1) as $text) {
                $j = TokenIndex::nextSignificant($tokens, $j);
                if ($j === null || $tokens[$j]->text !== $text) {
                    $matches = false;
                    break;
                }
            }
            $arrow = $matches && $j !== null ? TokenIndex::nextSignificant($tokens, $j) : null;
            $method = $arrow !== null && $tokens[$arrow]->id === T_OBJECT_OPERATOR ? TokenIndex::nextSignificant($tokens, $arrow) : null;
            $open = $method !== null ? TokenIndex::nextSignificant($tokens, $method) : null;
            if ($open === null || !self::char($tokens[$open], '(') || !isset($data['match'][$open])) {
                continue;
            }
            $name = strtolower($tokens[(int) $method]->text);
            if (!in_array($name, ['setinstanceviewdir', 'setvariables'], true)) {
                continue;
            }
            $arguments = self::arguments($data, $open);
            if (self::dominates($data, $i, $call)) {
                $object = $this->applyCall($object, $name, $arguments[0]['positions'] ?? [], $context, $open);
            } elseif ($name === 'setinstanceviewdir') {
                $maybe = $this->applyCall($object, $name, $arguments[0]['positions'] ?? [], $context, $open);
                $before = $object['dir']['value'] ?? null;
                if ($maybe['dir']['value'] !== $before || $before === null) {
                    $object['dir'] = ['value' => null, 'at' => $maybe['dir']['at'], 'reason' => 'el setInstanceViewDir() de ' . (string) $maybe['dir']['at'] . ' no domina la llamada: la carpeta es ' . ($before ?? '?') . ' o ' . ($maybe['dir']['value'] ?? '?') . ' según el camino'];
                }
            }
        }
        return $object;
    }

    /**
     * setInstanceViewDir() o setVariables() sobre un objeto.
     *
     * @param array<string,mixed> $object
     * @param string $method En minúsculas.
     * @param int[] $positions El argumento.
     * @param array<string,mixed> $context
     * @param int $open
     * @return array<string,mixed>
     */
    private function applyCall(array $object, string $method, array $positions, array $context, int $open): array
    {
        $at = $context['file'] . ':' . $context['data']['tokens'][$open]->line;
        if ($method === 'setinstanceviewdir') {
            $value = $this->stringValue($context, $positions, 0);
            $object['dir'] = $value['value'] !== null
                ? self::directory($value['value'], $at)
                : ['value' => null, 'at' => $at, 'reason' => (string) $value['reason']];
            return $object;
        }
        $keys = $this->dataKeys($context, $positions, $positions[0] ?? $open);
        $object['globals'] = $keys['entries'];
        $object['globalsReason'] = $keys['reason'];
        return $object;
    }

    /**
     * Un objeto del que solo se sabe la clase.
     *
     * @param string $class
     * @param string $reason Por qué no se sabe su carpeta.
     * @return array<string,mixed>
     */
    private function bareObject(string $class, string $reason): array
    {
        return ['class' => $this->graph->typeId($class) ?? ltrim($class, '\\'), 'dir' => ['value' => null, 'at' => null, 'reason' => $reason], 'globals' => [], 'globalsReason' => null];
    }

    /**
     * El objeto de `new Clase` sin argumentos que importen, por su cadena de constructores.
     *
     * @param string $class
     * @return array<string,mixed>
     */
    private function classObject(string $class): array
    {
        $key = strtolower($class);
        if (!isset($this->classObjects[$key])) {
            //Mientras se construye, el que pida su propio objeto (`$this->getGlobalVariables()`) recibe el de partida.
            $this->classObjects[$key] = ['class' => $this->graph->typeId($class) ?? ltrim($class, '\\'), 'dir' => $this->globalDir, 'globals' => [], 'globalsReason' => null];
            $this->classObjects[$key] = $this->construct($class, [], 0);
        }
        return $this->classObjects[$key];
    }

    /**
     * El objeto de `new Clase(args)`: los argumentos se atan a los parámetros del constructor.
     *
     * @param string $class
     * @param int|null $open
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function newObject(string $class, ?int $open, array $context): array
    {
        if ($open === null || ($context['data']['match'][$open] ?? null) === TokenIndex::nextSignificant($context['data']['tokens'], $open)) {
            return $this->classObject($class);
        }
        $constructor = $this->graph->findMethod($class, '__construct');
        if ($constructor === null) {
            return $this->classObject($class);
        }
        return $this->construct($class, $this->bind($constructor, self::arguments($context['data'], $open), $context), 0);
    }

    /**
     * La construcción de un objeto: lo que su constructor (y los de sus padres por parent::__construct, y los métodos de
     * la clase que llama) hace con setInstanceViewDir() y setVariables().
     *
     * @param string $class
     * @param array<string,array<string,mixed>> $bindings
     * @param int $depth
     * @return array<string,mixed>
     */
    private function construct(string $class, array $bindings, int $depth): array
    {
        $object = [
            'class' => $this->graph->typeId($class) ?? ltrim($class, '\\'),
            'dir' => $this->globalDir,
            'globals' => [],
            'globalsReason' => null,
        ];
        $constructor = $this->graph->findMethod($class, '__construct');
        if ($constructor !== null) {
            $object = $this->scanInitializer($constructor, $class, $bindings, $depth, $object);
        }
        return $object;
    }

    /**
     * Recorre un constructor o un método que él llama, en orden, aplicando sus efectos al objeto.
     *
     * @param string $method
     * @param string $class La clase que se construye.
     * @param array<string,array<string,mixed>> $bindings
     * @param int $depth
     * @param array<string,mixed> $object
     * @return array<string,mixed>
     */
    private function scanInitializer(string $method, string $class, array $bindings, int $depth, array $object): array
    {
        if ($depth > self::MAX_DEPTH + 2) {
            return $object;
        }
        $symbol = $this->graph->symbol($method);
        $file = is_string($symbol['file'] ?? null) ? $symbol['file'] : null;
        $data = $file !== null ? $this->fileData($file) : null;
        if ($file === null || $data === null || $symbol === null) {
            return $object;
        }
        $function = self::functionAtLine($data, (int) ($symbol['line'] ?? 0), (string) ($symbol['name'] ?? ''));
        if ($function === null) {
            return $object;
        }
        $tokens = $data['tokens'];
        for ($i = (int) $function['start'] + 1; $i < (int) $function['end']; $i++) {
            $token = $tokens[$i];
            if ($token->id === T_VARIABLE && $token->text === '$this') {
                $arrow = TokenIndex::nextSignificant($tokens, $i);
                $name = $arrow !== null && $tokens[$arrow]->id === T_OBJECT_OPERATOR ? TokenIndex::nextSignificant($tokens, $arrow) : null;
                $open = $name !== null ? TokenIndex::nextSignificant($tokens, $name) : null;
                if ($open === null || !self::char($tokens[$open], '(') || !isset($data['match'][$open]) || self::scopeAt($data, $i) !== $function) {
                    continue;
                }
                $called = strtolower($tokens[(int) $name]->text);
                $context = $this->context($file, $data, $i);
                $context['class'] = $class;
                $context['bindings'] = $bindings;
                $arguments = self::arguments($data, $open);
                if (in_array($called, ['setinstanceviewdir', 'setvariables'], true)) {
                    $object = $this->applyCall($object, $called, $arguments[0]['positions'] ?? [], $context, $open);
                } elseif ($depth < 2 && !in_array($called, ['render', '_render'], true)) {
                    $target = $this->graph->findMethod($class, $tokens[(int) $name]->text);
                    if ($target !== null && ($this->graph->symbol($target)['kind'] ?? null) === SymbolIndex::KIND_METHOD) {
                        $object = $this->scanInitializer($target, $class, $this->bind($target, $arguments, $context), $depth + 1, $object);
                    }
                }
                continue;
            }
            if ($token->id === T_STRING && strtolower($token->text) === 'parent') {
                $colon = TokenIndex::nextSignificant($tokens, $i);
                $name = $colon !== null && $tokens[$colon]->id === T_DOUBLE_COLON ? TokenIndex::nextSignificant($tokens, $colon) : null;
                $open = $name !== null ? TokenIndex::nextSignificant($tokens, $name) : null;
                if ($open === null || strtolower($tokens[(int) $name]->text) !== '__construct' || !self::char($tokens[$open], '(') || !isset($data['match'][$open])) {
                    continue;
                }
                $owner = $this->graph->symbol((string) ($symbol['owner'] ?? ''));
                $parent = is_string($owner['extends'] ?? null) ? $owner['extends'] : null;
                $parentConstructor = $parent !== null ? $this->graph->findMethod($parent, '__construct') : null;
                if ($parentConstructor !== null) {
                    $context = $this->context($file, $data, $i);
                    $context['class'] = $class;
                    $context['bindings'] = $bindings;
                    $object = $this->scanInitializer($parentConstructor, $class, $this->bind($parentConstructor, self::arguments($data, $open), $context), $depth + 1, $object);
                }
            }
        }
        return $object;
    }

    /**
     * Si la clase es BaseController o desciende de ella, por el grafo.
     *
     * @param string $class
     * @return bool
     */
    private function isBaseController(string $class): bool
    {
        $key = strtolower(ltrim($class, '\\'));
        if (isset($this->isController[$key])) {
            return $this->isController[$key];
        }
        $current = $this->graph->typeId($class);
        $seen = [];
        $found = false;
        while ($current !== null && !isset($seen[$current])) {
            $seen[$current] = true;
            if (strtolower($current) === strtolower(self::BASE_CONTROLLER)) {
                $found = true;
                break;
            }
            $parent = $this->graph->symbol($current)['extends'] ?? null;
            $current = is_string($parent) ? $this->graph->typeId($parent) : null;
        }
        $this->isController[$key] = $found;
        return $found;
    }

    //──── Valores ─────────────────────────────────────────────────────────────────────────────────

    /**
     * El valor de texto de una expresión: literales, `__DIR__`, `dirname()`, `Config::app_path()`, trim(), constantes
     * (también las que usan `__DIR__`), parámetros atados, variables asignadas una vez y un ternario cuyas ramas dan lo
     * mismo; lo demás, por Expression.
     *
     * @param array<string,mixed> $context
     * @param int[] $positions
     * @param int $depth
     * @return array{value:?string,reason:?string}
     */
    private function stringValue(array $context, array $positions, int $depth): array
    {
        $data = $context['data'];
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        if ($positions === []) {
            return ['value' => null, 'reason' => 'vacío'];
        }
        if ($depth > self::MAX_DEPTH * 2) {
            return ['value' => null, 'reason' => 'demasiadas indirecciones'];
        }
        $text = self::text($tokens, $positions);
        $question = null;
        $colon = null;
        foreach (self::topLevel($data, $positions) as $k => $i) {
            if (self::char($tokens[$i], '?') && $question === null) {
                $question = $k;
            } elseif (self::char($tokens[$i], ':') && $question !== null && $colon === null) {
                $colon = $k;
            }
        }
        if ($question !== null && $colon !== null) {
            $yes = $this->stringValue($context, array_slice($positions, $question + 1, $colon - $question - 1), $depth + 1);
            $no = $this->stringValue($context, array_slice($positions, $colon + 1), $depth + 1);
            if ($yes['value'] !== null && $no['value'] !== null && self::normalize($yes['value']) !== null && self::normalize($yes['value']) === self::normalize($no['value'])) {
                return ['value' => $yes['value'], 'reason' => null];
            }
            return ['value' => null, 'reason' => 'un ternario con ramas distintas o sin resolver: ' . $text];
        }
        $parts = self::splitTopLevel($data, $positions, '.');
        if (count($parts) > 1) {
            $value = '';
            foreach ($parts as $part) {
                $piece = $this->stringValue($context, $part, $depth + 1);
                if ($piece['value'] === null) {
                    return ['value' => null, 'reason' => (string) $piece['reason']];
                }
                $value .= $piece['value'];
            }
            return ['value' => $value, 'reason' => null];
        }
        $first = $tokens[$positions[0]];
        $last = $tokens[(int) end($positions)];
        $count = count($positions);
        if (self::char($first, '(') && ($data['match'][$positions[0]] ?? null) === end($positions)) {
            return $this->stringValue($context, array_slice($positions, 1, -1), $depth + 1);
        }
        if ($count === 1) {
            if ($first->id === T_CONSTANT_ENCAPSED_STRING) {
                return $first->text[0] === '"' && (str_contains($first->text, '$') || str_contains($first->text, '{'))
                    ? ['value' => null, 'reason' => 'interpolación: ' . $text]
                    : ['value' => self::unquote($first->text), 'reason' => null];
            }
            if ($first->id === T_LNUMBER) {
                return ['value' => (string) intval(str_replace('_', '', $first->text), 0), 'reason' => null];
            }
            if ($first->id === T_DIR) {
                return ['value' => dirname($context['file']), 'reason' => null];
            }
            if ($first->id === T_FILE) {
                return ['value' => $context['file'], 'reason' => null];
            }
            if ($first->id === T_VARIABLE) {
                return $this->variableString($context, $positions[0], $depth);
            }
        }
        if (self::char($first, '"') && self::char($last, '"')) {
            return $this->interpolated($context, $positions, $depth);
        }
        if ($first->id === T_START_HEREDOC) {
            return ['value' => null, 'reason' => 'interpolación: ' . SymbolIndex::printable(mb_substr($text, 0, 80))];
        }
        if (self::char($last, ')') && isset($data['back'][(int) end($positions)])) {
            $open = (int) $data['back'][(int) end($positions)];
            $name = TokenIndex::previousSignificant($tokens, $open);
            $whole = $name !== null && ($name === $positions[0] || ($count > 2 && $name === $positions[2] && $tokens[$positions[1]]->id === T_DOUBLE_COLON));
            if ($name !== null && $whole && in_array($tokens[$name]->id, self::NAME_TOKENS, true)) {
                $function = strtolower(ltrim($tokens[$name]->text, '\\'));
                $arguments = self::arguments($data, $open);
                $operator = TokenIndex::previousSignificant($tokens, $name);
                $static = $operator !== null && $tokens[$operator]->id === T_DOUBLE_COLON;
                if ($function === 'app_path' && $static && $arguments === []) {
                    return ['value' => '', 'reason' => null];
                }
                if (!$static && $function === 'app_basepath') {
                    return $arguments === [] ? ['value' => 'app', 'reason' => null] : self::prefixed('app/', $this->stringValue($context, $arguments[0]['positions'], $depth + 1));
                }
                if (!$static && $function === 'basepath') {
                    return $arguments === [] ? ['value' => '', 'reason' => null] : $this->stringValue($context, $arguments[0]['positions'], $depth + 1);
                }
                if (!$static && in_array($function, ['dirname', 'trim', 'ltrim', 'rtrim', 'realpath'], true) && isset($arguments[0])) {
                    $inner = $this->stringValue($context, $arguments[0]['positions'], $depth + 1);
                    if ($inner['value'] === null) {
                        return $inner;
                    }
                    $second = isset($arguments[1]) ? $this->stringValue($context, $arguments[1]['positions'], $depth + 1) : ['value' => null, 'reason' => null];
                    if (isset($arguments[1]) && $second['value'] === null) {
                        return ['value' => null, 'reason' => 'el segundo argumento de ' . $function . '() no se resuelve'];
                    }
                    $pure = self::pure($function, $inner['value'], $second['value']);
                    return $pure !== null ? ['value' => $pure, 'reason' => null] : ['value' => null, 'reason' => self::OUTSIDE_ROOT . ': ' . SymbolIndex::printable(mb_substr($text, 0, 120))];
                }
            }
        }
        if ($count === 3 && $tokens[$positions[1]]->id === T_DOUBLE_COLON && $tokens[$positions[2]]->id === T_STRING) {
            $declared = $this->constantValue($context, $positions[0], $tokens[$positions[2]]->text, $depth);
            if ($declared !== null) {
                return $declared;
            }
        }
        if ($this->tokens !== null && $this->tokens->file($context['file']) !== null) {
            $result = Expression::evaluate($this->tokens, $context['file'], $positions[0], (int) end($positions) + 1);
            if ($result['resolved'] && (is_string($result['value']) || is_int($result['value'])) && $result['value'] !== Expression::HIDDEN) {
                return ['value' => (string) $result['value'], 'reason' => null];
            }
            return ['value' => null, 'reason' => (string) ($result['reason'] ?? 'no se resuelve') . ': ' . SymbolIndex::printable(mb_substr($text, 0, 120))];
        }
        return ['value' => null, 'reason' => 'no es literal ni constante que se lea: ' . SymbolIndex::printable(mb_substr($text, 0, 120))];
    }

    /**
     * Una cadena con comillas dobles e interpolación de variables sueltas (`"$a/b"`, `"{$a}/b"`).
     *
     * @param array<string,mixed> $context
     * @param int[] $positions
     * @param int $depth
     * @return array{value:?string,reason:?string}
     */
    private function interpolated(array $context, array $positions, int $depth): array
    {
        $tokens = $context['data']['tokens'];
        $value = '';
        $inner = array_slice($positions, 1, -1);
        $count = count($inner);
        for ($k = 0; $k < $count; $k++) {
            $token = $tokens[$inner[$k]];
            if ($token->id === T_ENCAPSED_AND_WHITESPACE) {
                $value .= stripcslashes($token->text);
                continue;
            }
            if ($token->id === T_CURLY_OPEN && isset($inner[$k + 2]) && $tokens[$inner[$k + 1]]->id === T_VARIABLE && self::char($tokens[$inner[$k + 2]], '}')) {
                $k++;
                $token = $tokens[$inner[$k]];
                $piece = $this->variableString($context, $inner[$k], $depth + 1);
                $k++;
            } elseif ($token->id === T_VARIABLE && !(isset($inner[$k + 1]) && in_array($tokens[$inner[$k + 1]]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) && !(isset($inner[$k + 1]) && self::char($tokens[$inner[$k + 1]], '['))) {
                $piece = $this->variableString($context, $inner[$k], $depth + 1);
            } else {
                return ['value' => null, 'reason' => 'interpolación que no se sigue: ' . SymbolIndex::printable(mb_substr(self::text($tokens, $positions), 0, 80))];
            }
            if ($piece['value'] === null) {
                return ['value' => null, 'reason' => 'interpolación: ' . (string) $piece['reason']];
            }
            $value .= $piece['value'];
        }
        return ['value' => $value, 'reason' => null];
    }

    /**
     * @param string $prefix
     * @param array{value:?string,reason:?string} $value
     * @return array{value:?string,reason:?string}
     */
    private static function prefixed(string $prefix, array $value): array
    {
        return $value['value'] !== null ? ['value' => $prefix . ltrim($value['value'], '/'), 'reason' => null] : $value;
    }

    /**
     * Una variable dentro de stringValue(): un parámetro atado o su única asignación en el ámbito.
     *
     * @param array<string,mixed> $context
     * @param int $position
     * @param int $depth
     * @return array{value:?string,reason:?string}
     */
    private function variableString(array $context, int $position, int $depth): array
    {
        $data = $context['data'];
        $tokens = $data['tokens'];
        $name = $tokens[$position]->text;
        $scope = $context['scope'];
        $reaching = Expression::reachingAssignments($tokens, $name, is_array($scope) ? (int) $scope['start'] : -1, $position, $scope === null ? self::functionPositions($data) : []);
        if ($reaching['reason'] !== null) {
            return ['value' => null, 'reason' => $reaching['reason']];
        }
        $reaching['assignments'] = array_values(array_filter($reaching['assignments'], fn(array $a): bool => self::statementEnd($data, $a['equals'] + 1) < $position));
        if ($reaching['assignments'] !== []) {
            $values = [];
            foreach ($reaching['assignments'] as $assignment) {
                $end = self::statementEnd($data, $assignment['equals'] + 1);
                $value = $this->stringValue($context, self::significant($data, $assignment['equals'] + 1, $end), $depth + 1);
                if ($value['value'] === null) {
                    return ['value' => null, 'reason' => "{$name} (línea {$assignment['line']}): " . (string) $value['reason']];
                }
                $values[] = ['value' => $value['value']];
            }
            $differ = Expression::branchesDiffer($values, $reaching['assignments'], $name);
            return $differ === null ? ['value' => (string) $values[0]['value'], 'reason' => null] : ['value' => null, 'reason' => $differ];
        }
        $binding = $context['bindings'][$name] ?? null;
        if (is_array($binding)) {
            if (array_key_exists('value', $binding)) {
                return ['value' => is_string($binding['value']) ? $binding['value'] : null, 'reason' => is_string($binding['value']) ? null : (is_string($binding['reason'] ?? null) ? $binding['reason'] : "{$name} sin valor")];
            }
            return $this->stringValue($binding['context'], (array) $binding['positions'], $depth + 1);
        }
        return ['value' => null, 'reason' => "la variable {$name} no se resuelve (sin asignación ni argumento que la dé)"];
    }

    /**
     * El valor declarado de `Clase::CONSTANTE` leído en su archivo (con `__DIR__` del archivo que la declara), o null si
     * no se encuentra la declaración.
     *
     * @param array<string,mixed> $context
     * @param int $classPosition
     * @param string $constant
     * @param int $depth
     * @return array{value:?string,reason:?string}|null
     */
    private function constantValue(array $context, int $classPosition, string $constant, int $depth): ?array
    {
        $class = $this->className($context['data'], $classPosition);
        $current = $class !== null ? $this->graph->typeId($class) : null;
        $seen = [];
        $hidden = ['value' => null, 'reason' => "{$constant}: una constante con nombre de secreto, o que nombra una, no se lee"];
        while ($current !== null && !isset($seen[$current])) {
            $seen[$current] = true;
            $symbol = $this->graph->symbol($current . '::' . $constant);
            if ($symbol !== null && ($symbol['kind'] ?? null) === SymbolIndex::KIND_CONSTANT && is_string($symbol['file'] ?? null)) {
                if (AtlasSecrets::constantName($constant)) {
                    return $hidden;
                }
                $data = $this->fileData($symbol['file']);
                if ($data === null) {
                    return null;
                }
                $tokens = $data['tokens'];
                foreach ($tokens as $i => $token) {
                    if ($token->id !== T_STRING || $token->text !== $constant || $token->line !== ($symbol['line'] ?? -1)) {
                        continue;
                    }
                    $equals = TokenIndex::nextSignificant($tokens, $i);
                    if ($equals === null || !self::char($tokens[$equals], '=')) {
                        continue;
                    }
                    $end = self::statementEnd($data, $equals + 1, true);
                    $initializer = self::significant($data, $equals + 1, $end);
                    if (AtlasSecrets::textNamesSecret(self::text($tokens, $initializer))) {
                        return $hidden;
                    }
                    $inner = $this->context($symbol['file'], $data, $equals + 1);
                    return $this->stringValue($inner, $initializer, $depth + 1);
                }
                return null;
            }
            $parent = $this->graph->symbol($current)['extends'] ?? null;
            $current = is_string($parent) ? $this->graph->typeId($parent) : null;
        }
        return null;
    }

    /**
     * Las claves de un `$data`: un arreglo literal, o una variable con su asignación y sus `$data['k'] = …` en el ámbito,
     * o un parámetro atado. Lo demás, con su motivo.
     *
     * @param array<string,mixed> $context
     * @param int[]|null $positions
     * @param int $until La posición hasta la que se miran las asignaciones.
     * @param int $depth
     * @return array{entries:array<string,array<string,mixed>>,reason:?string}
     */
    private function dataKeys(array $context, ?array $positions, int $until, int $depth = 0): array
    {
        if ($positions === null || $positions === []) {
            return ['entries' => [], 'reason' => null];
        }
        if ($depth > self::MAX_DEPTH) {
            return ['entries' => [], 'reason' => 'demasiadas indirecciones'];
        }
        $data = $context['data'];
        $tokens = $data['tokens'];
        $first = $tokens[$positions[0]];
        $text = SymbolIndex::printable(mb_substr(self::text($tokens, $positions), 0, 120));
        if (self::isArrayLiteral($data, $positions)) {
            return $this->arrayEntries($context, $positions);
        }
        //`[...] + $otro`: la unión conserva la primera clave.
        $union = self::splitTopLevel($data, $positions, '+');
        if (count($union) > 1) {
            $entries = [];
            $reason = null;
            foreach ($union as $part) {
                $inner = $this->dataKeys($context, $part, $until, $depth + 1);
                $entries += $inner['entries'];
                $reason ??= $inner['reason'];
            }
            return ['entries' => $entries, 'reason' => $reason];
        }
        if (count($positions) === 5 && $first->text === '$this' && strtolower($tokens[$positions[2]]->text) === 'getglobalvariables' && $tokens[$positions[3]]->text === '(') {
            $owners = $this->objectsOf(['kind' => 'this'], $context);
            $owner = $owners['objects'][0] ?? null;
            return $owner !== null ? ['entries' => (array) $owner['globals'], 'reason' => $owner['globalsReason']] : ['entries' => [], 'reason' => 'datos dinámicos: ' . $text];
        }
        if (count($positions) !== 1 || $first->id !== T_VARIABLE || $first->text === '$this') {
            return ['entries' => [], 'reason' => 'datos dinámicos: ' . $text];
        }
        $name = $first->text;
        $scope = $context['scope'];
        $start = is_array($scope) ? (int) $scope['start'] : -1;
        $skip = $scope === null ? self::functionPositions($data) : [];
        $reaching = Expression::reachingAssignments($tokens, $name, $start, $until, $skip);
        if ($reaching['reason'] !== null) {
            return ['entries' => [], 'reason' => 'datos dinámicos: ' . $reaching['reason']];
        }
        $entries = [];
        $reason = null;
        $from = $start;
        if ($reaching['assignments'] === []) {
            $binding = $context['bindings'][$name] ?? null;
            if (is_array($binding) && isset($binding['context'])) {
                $bound = (array) $binding['positions'];
                $inner = $this->dataKeys($binding['context'], $bound, $bound[0] ?? 0, $depth + 1);
                $entries = $inner['entries'];
                $reason = $inner['reason'];
            } elseif ($this->isParameter($context, $name)) {
                $reason = "datos dinámicos: {$name} es un parámetro y nadie lo da en una llamada que se siga";
            }
        } else {
            foreach (array_reverse($reaching['assignments']) as $assignment) {
                $end = self::statementEnd($data, $assignment['equals'] + 1);
                $assigned = self::significant($data, $assignment['equals'] + 1, $end);
                if (!self::isArrayLiteral($data, $assigned)) {
                    return ['entries' => [], 'reason' => "datos dinámicos: {$name} se asigna en la línea {$assignment['line']} con " . SymbolIndex::printable(mb_substr(self::text($tokens, $assigned), 0, 100))];
                }
                $inner = $this->arrayEntries($context, $assigned);
                foreach ($inner['entries'] as $key => $entry) {
                    if (count($reaching['assignments']) > 1) {
                        $entry['conditional'] = true;
                    }
                    $entries[$key] = $entry;
                }
                $reason ??= $inner['reason'];
                $from = max($from, $assignment['equals']);
            }
        }
        for ($i = $from + 1; $i < $until; $i++) {
            if ($tokens[$i]->id !== T_VARIABLE || $tokens[$i]->text !== $name || ($skip !== [] && isset($skip[$i])) || self::scopeAt($data, $i) !== $scope) {
                continue;
            }
            $bracket = TokenIndex::nextSignificant($tokens, $i);
            if ($bracket === null || !self::char($tokens[$bracket], '[') || !isset($data['match'][$bracket])) {
                continue;
            }
            $close = (int) $data['match'][$bracket];
            $after = TokenIndex::nextSignificant($tokens, $close);
            while ($after !== null && self::char($tokens[$after], '[') && isset($data['match'][$after])) {
                $after = TokenIndex::nextSignificant($tokens, (int) $data['match'][$after]);
            }
            if ($after === null || !self::char($tokens[$after], '=')) {
                continue;
            }
            $keyPositions = self::significant($data, $bracket + 1, $close);
            if ($keyPositions === []) {
                continue;
            }
            $key = $this->stringValue($context, $keyPositions, 0);
            if ($key['value'] === null) {
                $reason ??= 'una clave calculada en la línea ' . $tokens[$i]->line . ': ' . (string) $key['reason'];
                continue;
            }
            $end = self::statementEnd($data, $after + 1);
            $entry = $this->entry($context, $key['value'], self::significant($data, $after + 1, $end), $tokens[$i]->line, 'índice');
            if (!self::dominates($data, $i, $until)) {
                $entry['conditional'] = true;
            }
            $entries[$key['value']] = $entry;
        }
        return ['entries' => $entries, 'reason' => $reason];
    }

    /**
     * Las claves de un arreglo literal.
     *
     * @param array<string,mixed> $context
     * @param int[] $positions
     * @return array{entries:array<string,array<string,mixed>>,reason:?string}
     */
    private function arrayEntries(array $context, array $positions): array
    {
        $data = $context['data'];
        $tokens = $data['tokens'];
        $inner = $tokens[$positions[0]]->text === '[' ? array_slice($positions, 1, -1) : array_slice($positions, 2, -1);
        $entries = [];
        $reason = null;
        foreach (self::splitTopLevel($data, $inner, ',') as $element) {
            if ($element === []) {
                continue;
            }
            if ($tokens[$element[0]]->id === T_ELLIPSIS) {
                $reason ??= 'despliega otro arreglo: ' . SymbolIndex::printable(mb_substr(self::text($tokens, $element), 0, 80));
                continue;
            }
            $arrow = null;
            foreach (self::topLevel($data, $element) as $k => $i) {
                if ($tokens[$i]->id === T_DOUBLE_ARROW) {
                    $arrow = $k;
                    break;
                }
            }
            if ($arrow === null) {
                continue;
            }
            $key = $this->stringValue($context, array_slice($element, 0, $arrow), 0);
            if ($key['value'] === null) {
                $reason ??= 'una clave calculada: ' . (string) $key['reason'];
                continue;
            }
            $entries[$key['value']] = $this->entry($context, $key['value'], array_slice($element, $arrow + 1), $tokens[$element[0]]->line, 'literal');
        }
        return ['entries' => $entries, 'reason' => $reason];
    }

    /**
     * Una clave de `$data` con su valor si es un literal o una constante resuelta (y no un secreto), y los objetos que
     * puede ser si es uno (para tipar las variables de la vista).
     *
     * @param array<string,mixed> $context
     * @param string $key
     * @param int[] $positions
     * @param int $line
     * @param string $from
     * @return array<string,mixed>
     */
    private function entry(array $context, string $key, array $positions, int $line, string $from): array
    {
        $entry = ['from' => $from, 'at' => $context['file'] . ':' . $line];
        if ($positions === []) {
            return $entry;
        }
        $tokens = $context['data']['tokens'];
        $secret = AtlasSecrets::constantName($key) || AtlasSecrets::parameterName($key, false);
        $value = $this->literalValue($context, $positions);
        if ($value !== null) {
            $entry['value'] = $secret || AtlasSecrets::credentialLike($value['value']) ? Expression::HIDDEN : $value['value'];
            if ($value['symbol'] !== null) {
                $entry['symbol'] = $value['symbol'];
            }
        }
        $last = $tokens[(int) end($positions)];
        $object = $last->id === T_VARIABLE || self::char($last, ')') || in_array($last->id, self::NAME_TOKENS, true);
        if ($object && count($positions) <= 40) {
            $receiver = $this->receiverAt($context['data'], (int) end($positions));
            if ($receiver['kind'] !== 'unknown' && ($receiver['kind'] !== 'var' || count($positions) === 1)) {
                $objects = $this->objectsOf($receiver, $context);
                $controllers = array_values(array_filter($objects['objects'], fn(array $o): bool => $this->isBaseController((string) $o['class'])));
                if ($controllers !== []) {
                    $entry['objects'] = $controllers;
                    $entry['class'] = (string) $controllers[0]['class'];
                }
            }
        }
        return $entry;
    }

    /**
     * El valor de una expresión si es un literal o una constante resuelta; en una vista, una variable sin asignar cuyo valor
     * le llega igual de todos los que la pintan.
     *
     * @param array<string,mixed> $context
     * @param int[] $positions
     * @return array{value:mixed,symbol:?string}|null
     */
    private function literalValue(array $context, array $positions): ?array
    {
        $tokens = $context['data']['tokens'];
        $first = $tokens[$positions[0]];
        if (count($positions) === 1) {
            if ($first->id === T_CONSTANT_ENCAPSED_STRING && !($first->text[0] === '"' && str_contains($first->text, '$'))) {
                return ['value' => self::unquote($first->text), 'symbol' => null];
            }
            if ($first->id === T_LNUMBER) {
                return ['value' => intval(str_replace('_', '', $first->text), 0), 'symbol' => null];
            }
            if ($first->id === T_STRING && in_array(strtolower($first->text), ['true', 'false', 'null'], true)) {
                return ['value' => ['true' => true, 'false' => false, 'null' => null][strtolower($first->text)], 'symbol' => null];
            }
            if ($first->id === T_VARIABLE && $context['scope'] === null && $first->text !== '$this' && isset($this->viewBound[$context['file']][$first->text])) {
                $assigned = Expression::reachingAssignments($tokens, $first->text, -1, $positions[0], self::functionPositions($context['data']));
                if ($assigned['reason'] === null && $assigned['assignments'] === []) {
                    $values = [];
                    foreach ($this->viewBound[$context['file']][$first->text] as $bound) {
                        if (!empty($bound['overridden'])) {
                            continue;
                        }
                        if (!array_key_exists('value', $bound)) {
                            return null;
                        }
                        $values[serialize($bound['value'])] = ['value' => $bound['value'], 'symbol' => $bound['symbol'] ?? null];
                    }
                    return count($values) === 1 ? array_values($values)[0] : null;
                }
            }
        }
        if ($this->tokens === null || $this->tokens->file($context['file']) === null) {
            return null;
        }
        $result = Expression::evaluate($this->tokens, $context['file'], $positions[0], (int) end($positions) + 1);
        if (!$result['resolved'] || !(is_scalar($result['value']) || $result['value'] === null)) {
            return null;
        }
        $kindAllowed = in_array($result['kind'], ['literal', 'constante', 'otro'], true) || $result['symbol'] !== null;
        return $kindAllowed ? ['value' => $result['value'], 'symbol' => $result['symbol']] : null;
    }

    //──── Vistas ──────────────────────────────────────────────────────────────────────────────────

    /**
     * @param float $milliseconds
     * @return array<string,mixed>
     */
    private function result(float $milliseconds): array
    {
        $sites = $this->sites;
        foreach ($this->viewSites as $list) {
            foreach ($list as $site) {
                $sites[] = $site;
            }
        }
        $notSeen = [...$this->notSeen, ...array_values($this->capped)];
        foreach ($this->viewNotSeen as $list) {
            foreach ($list as $item) {
                $notSeen[] = $item;
            }
        }
        //Los motivos copian código: sin los valores que pueden ser una credencial.
        foreach ($sites as $k => $site) {
            foreach (['reason', 'dataReason', 'globalsReason'] as $field) {
                if (is_string($site[$field] ?? null)) {
                    $sites[$k][$field] = AtlasSecrets::hideValues($site[$field]);
                }
            }
        }
        foreach ($notSeen as $k => $item) {
            foreach (['reason', 'written'] as $field) {
                if (is_string($item[$field] ?? null)) {
                    $notSeen[$k][$field] = AtlasSecrets::hideValues($item[$field]);
                }
            }
        }
        //Los capítulos del manual, al final: son decenas de una sola llamada y llenarían el tope de quien recorta la lista.
        usort($sites, fn(array $a, array $b): int => [$a['precision'] === self::BY_CONVENTION, $a['file'], $a['line'], $a['id']] <=> [$b['precision'] === self::BY_CONVENTION, $b['file'], $b['line'], $b['id']]);
        usort($notSeen, fn(array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
        $views = [];
        $files = $this->universe;
        foreach ($sites as $site) {
            if ($site['resolved'] !== null && $site['exists']) {
                $files[(string) $site['resolved']] = true;
            }
        }
        foreach (array_keys($files) as $file) {
            $views[$file] = $this->describeView($file);
        }
        $families = [];
        foreach (self::FAMILIES as $family) {
            $families[$family] = ['total' => 0, 'resolved' => 0];
        }
        $coverage = ['families' => $families, 'precision' => array_fill_keys([self::EXACT, self::BY_VIEW, self::BY_CONVENTION, self::DYNAMIC], 0)];
        $unresolved = [];
        $dynamicData = [];
        foreach ($sites as $site) {
            $family = (string) $site['family'];
            $families[$family] = ['total' => ($families[$family]['total'] ?? 0) + 1, 'resolved' => ($families[$family]['resolved'] ?? 0) + ($site['resolved'] !== null ? 1 : 0)];
            $coverage['families'] = $families;
            $coverage['precision'][$site['precision']]++;
            if ($site['resolved'] !== null) {
                if (isset($views[$site['resolved']])) {
                    $views[$site['resolved']]['renderedBy'][] = $site['id'];
                }
            } else {
                $unresolved[] = ['id' => $site['id'], 'file' => $site['file'], 'line' => $site['line'], 'family' => $site['family'], 'symbol' => $site['symbol'], 'reason' => $site['reason'] ?? '?'];
            }
            foreach ((array) ($site['alternatives'] ?? []) as $alternative) {
                if (isset($views[$alternative])) {
                    $views[$alternative]['renderedBy'][] = $site['id'];
                }
            }
            if (isset($views[$site['file']])) {
                $views[$site['file']]['partials'][] = $site['id'];
            }
            if (isset($site['dataReason'])) {
                $dynamicData[] = ['id' => $site['id'], 'file' => $site['file'], 'line' => $site['line'], 'reason' => $site['dataReason']];
            }
        }
        $bound = [];
        foreach ($this->viewBound as $file => $variables) {
            ksort($variables);
            foreach ($variables as $variable => $entries) {
                foreach ($entries as $entry) {
                    unset($entry['objects']);
                    $bound[$file][$variable][] = $entry;
                }
            }
        }
        ksort($bound);
        $rendered = 0;
        $multiGroup = [];
        $langGroup = ['single' => 0, 'multiple' => 0, 'unknown' => 0];
        foreach ($views as $file => $view) {
            if (isset($this->universe[$file]) && $view['renderedBy'] !== []) {
                $rendered++;
            }
            $groups = [];
            $unknown = false;
            foreach ($bound[$file]['$langGroup'] ?? [] as $entry) {
                if (!empty($entry['overridden'])) {
                    continue;
                }
                if (array_key_exists('value', $entry)) {
                    $groups[(string) json_encode($entry['value'])] = true;
                } else {
                    $unknown = true;
                }
            }
            if (count($groups) > 1) {
                $multiGroup[] = $file;
                $langGroup['multiple']++;
            } elseif ($unknown) {
                $langGroup['unknown']++;
            } elseif (count($groups) === 1) {
                $langGroup['single']++;
            }
        }
        $coverage['views'] = ['universe' => count($this->universe), 'rendered' => $rendered];
        $coverage['langGroup'] = $langGroup;
        $coverage['multipleLangGroups'] = count($multiGroup);
        $coverage['notSeen'] = count($notSeen);
        $coverage['foreign'] = count($this->foreign);
        $templates = [];
        foreach ($this->templates as $lower => $positions) {
            $templates[] = ['id' => $this->templateIds[$lower], 'at' => $this->templateAt($this->templateIds[$lower])];
        }
        return [
            'views' => $views,
            'sites' => $sites,
            'bound' => $bound,
            'coverage' => $coverage,
            'unresolved' => $unresolved,
            'notSeen' => $notSeen,
            'foreign' => $this->foreign,
            'templates' => $templates,
            'dynamicData' => $dynamicData,
            'multipleLangGroups' => $multiGroup,
            'globalDir' => ['value' => $this->globalDir['value'], 'at' => $this->globalDir['at']],
            'extension' => ['value' => $this->extension['value'], 'at' => $this->extension['at']],
            'milliseconds' => round($milliseconds, 1),
        ];
    }

    /**
     * Lo que se lee de una vista sin ejecutarla: las variables que usa y no asigna, las que asigna y sus `@var`.
     *
     * @param string $file
     * @return array<string,mixed>
     */
    private function describeView(string $file): array
    {
        $kind = str_starts_with($file, 'app/view/') ? self::KIND_GLOBAL : (str_contains($file, '/Views/') ? self::KIND_MODULE : self::KIND_OTHER);
        $view = ['kind' => $kind, 'renderedBy' => [], 'uses' => [], 'assigns' => [], 'assignedAt' => [], 'docVars' => [], 'partials' => []];
        $data = $this->fileData($file);
        if ($data === null) {
            return $view;
        }
        $tokens = $data['tokens'];
        $assigned = self::assignedVariables($data);
        $functions = self::functionPositions($data);
        $used = [];
        foreach ($tokens as $i => $token) {
            if ($token->id === T_DOC_COMMENT || $token->id === T_COMMENT) {
                if (preg_match_all('/@var\s+(\S+)\s+(\$\w+)/', $token->text, $matches, PREG_SET_ORDER) > 0) {
                    foreach ($matches as $match) {
                        $view['docVars'][$match[2]] = $match[1];
                    }
                }
                continue;
            }
            if ($token->id !== T_VARIABLE || isset($functions[$i]) || in_array($token->text, self::SUPERGLOBALS, true) || isset($assigned[$token->text])) {
                continue;
            }
            $used[$token->text] = true;
        }
        ksort($used);
        ksort($assigned);
        $view['uses'] = array_keys($used);
        $view['assigns'] = array_keys($assigned);
        $view['assignedAt'] = $assigned;
        return $view;
    }

    /**
     * Las variables que un archivo asigna fuera de toda función: `=`, los operadores compuestos, foreach, list/[...] y
     * catch; con la línea de la primera.
     *
     * @param array<string,mixed> $data
     * @return array<string,int>
     */
    private static function assignedVariables(array $data): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $functions = self::functionPositions($data);
        $assigned = [];
        $foreach = [];
        foreach ($tokens as $i => $token) {
            if ($token->id === T_FOREACH) {
                $open = TokenIndex::nextSignificant($tokens, $i);
                if ($open !== null && isset($data['match'][$open])) {
                    $as = null;
                    for ($j = $open + 1; $j < $data['match'][$open]; $j++) {
                        if ($tokens[$j]->id === T_AS) {
                            $as = $j;
                        } elseif ($as !== null && $tokens[$j]->id === T_VARIABLE) {
                            $foreach[$j] = true;
                        }
                    }
                }
            }
            if ($token->id !== T_VARIABLE || isset($functions[$i]) || in_array($token->text, self::SUPERGLOBALS, true)) {
                continue;
            }
            $next = TokenIndex::nextSignificant($tokens, $i);
            $previous = TokenIndex::previousSignificant($tokens, $i);
            $isAssigned = isset($foreach[$i])
                || ($next !== null && in_array($tokens[$next]->text, ['=', '.=', '??=', '+=', '-=', '*=', '/='], true))
                || ($next !== null && in_array($tokens[$next]->id, [T_CONCAT_EQUAL, T_COALESCE_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL], true))
                || ($previous !== null && in_array($tokens[$previous]->id, [T_GLOBAL, T_STATIC], true))
                || ($previous !== null && $tokens[$previous]->id === T_STRING && $next !== null && self::char($tokens[$next], ')'));
            if (!$isAssigned && $next !== null && in_array($tokens[$next]->text, [',', ']'], true)) {
                $isAssigned = self::insideDestructuring($data, $i);
            }
            if ($isAssigned) {
                $assigned[$token->text] ??= $token->line;
            }
        }
        return $assigned;
    }

    /**
     * Si una variable está dentro de un `[...]` o `list(...)` que se asigna.
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return bool
     */
    private static function insideDestructuring(array $data, int $position): bool
    {
        $tokens = $data['tokens'];
        foreach ($data['match'] as $open => $close) {
            if ($open < $position && $position < $close && in_array($tokens[$open]->text, ['[', '('], true)) {
                $next = TokenIndex::nextSignificant($tokens, $close);
                if ($next !== null && self::char($tokens[$next], '=')) {
                    return true;
                }
            }
        }
        return false;
    }

    //──── Tokens ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Los tokens de un archivo con sus paréntesis emparejados, sus funciones (con su cuerpo) y sus clases.
     *
     * @param string $file
     * @return array<string,mixed>|null
     */
    private function fileData(string $file): ?array
    {
        if (array_key_exists($file, $this->files)) {
            return $this->files[$file];
        }
        if (count($this->files) >= self::FILE_CACHE_SIZE) {
            array_shift($this->files);
        }
        $code = @file_get_contents($this->root . '/' . $file);
        if (!is_string($code)) {
            $this->files[$file] = null;
            return null;
        }
        $tokens = \PhpToken::tokenize($code);
        $match = [];
        $back = [];
        $stack = [];
        $namespaces = [];
        $uses = [];
        $usesSnapshots = [];
        $depth = 0;
        $namespace = '';
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = $token->id < 256 ? $token->text : '';
            if ($text === '(' || $text === '[' || $text === '{' || in_array($token->id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true)) {
                $stack[] = $i;
                if ($text === '{' || in_array($token->id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $depth++;
                }
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $open = array_pop($stack);
                if ($open !== null) {
                    $match[$open] = $i;
                    $back[$i] = $open;
                }
                if ($text === '}') {
                    $depth--;
                }
            } elseif ($token->id === T_NAMESPACE) {
                $next = TokenIndex::nextSignificant($tokens, $i);
                if ($next !== null && in_array($tokens[$next]->id, [T_STRING, T_NAME_QUALIFIED], true)) {
                    $namespace = $tokens[$next]->text;
                    $namespaces[] = [$i, $namespace];
                    $uses = [];
                    $usesSnapshots[] = [$i, $uses];
                }
            } elseif ($token->id === T_USE && $depth === 0) {
                TokenIndex::readUseStatement($tokens, $i, $uses);
                $usesSnapshots[] = [$i, $uses];
            }
        }
        $data = ['tokens' => $tokens, 'match' => $match, 'back' => $back, 'namespaces' => $namespaces, 'usesSnapshots' => $usesSnapshots, 'functions' => [], 'classes' => []];
        for ($i = 0; $i < $count; $i++) {
            $id = $tokens[$i]->id;
            if ($id === T_FUNCTION) {
                $before = TokenIndex::previousSignificant($tokens, $i);
                if ($before !== null && $tokens[$before]->id === T_USE) {
                    continue;
                }
                $j = TokenIndex::nextSignificant($tokens, $i);
                if ($j !== null && self::char($tokens[$j], '&')) {
                    $j = TokenIndex::nextSignificant($tokens, $j);
                }
                $name = null;
                if ($j !== null && $tokens[$j]->id === T_STRING) {
                    $name = $tokens[$j]->text;
                    $j = TokenIndex::nextSignificant($tokens, $j);
                }
                if ($j === null || !self::char($tokens[$j], '(') || !isset($match[$j])) {
                    continue;
                }
                $params = [];
                for ($k = $j + 1; $k < $match[$j]; $k++) {
                    if ($tokens[$k]->id === T_VARIABLE) {
                        $params[] = $tokens[$k]->text;
                    }
                }
                $closureUses = [];
                for ($k = $match[$j] + 1; $k < $count && !self::char($tokens[$k], '{') && !self::char($tokens[$k], ';'); $k++) {
                    if (self::char($tokens[$k], '(') && isset($match[$k])) {
                        for ($u = $k + 1; $u < $match[$k]; $u++) {
                            if ($tokens[$u]->id === T_VARIABLE) {
                                $closureUses[] = $tokens[$u]->text;
                            }
                        }
                        $k = $match[$k];
                    }
                }
                if ($k < $count && self::char($tokens[$k], '{') && isset($match[$k])) {
                    $data['functions'][] = ['start' => $k, 'end' => $match[$k], 'name' => $name, 'line' => $tokens[$i]->line, 'keyword' => $i, 'params' => array_merge($params, $closureUses), 'uses' => $closureUses];
                }
            } elseif (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                $before = TokenIndex::previousSignificant($tokens, $i);
                $next = TokenIndex::nextSignificant($tokens, $i);
                if (($before !== null && in_array($tokens[$before]->id, [T_DOUBLE_COLON, T_NEW], true)) || $next === null || $tokens[$next]->id !== T_STRING) {
                    continue;
                }
                for ($k = $next; $k < $count && !self::char($tokens[$k], '{'); $k++) {
                }
                if ($k < $count && isset($match[$k])) {
                    $data['classes'][] = ['name' => ltrim(self::lastAt($namespaces, $i, '') . '\\' . $tokens[$next]->text, '\\'), 'start' => $k, 'end' => $match[$k]];
                }
            }
        }
        $this->files[$file] = $data;
        return $data;
    }

    /**
     * El contexto de una posición: el archivo, su función (o null, fuera de toda función), su clase.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $position
     * @return array<string,mixed>
     */
    private function context(string $file, array $data, int $position): array
    {
        $scope = self::scopeAt($data, $position);
        $class = self::classAt($data, $position);
        $context = ['file' => $file, 'data' => $data, 'position' => $position, 'scope' => $scope, 'class' => $class !== null ? $class['name'] : null, 'bindings' => [], 'this' => null, 'thisByView' => false];
        if ($class === null && $this->inView($file . ':0') && isset($this->viewThis[$file])) {
            $context['this'] = array_values($this->viewThis[$file]);
            $context['thisByView'] = true;
        }
        return $context;
    }

    /**
     * La llamada de una arista en los tokens de su archivo: el nombre del método, en el orden de las aristas de esa línea.
     *
     * @param int $position
     * @param array<string,mixed> $edge
     * @return array{0:string,1:array<string,mixed>,2:int}|null
     */
    private function locate(int $position, array $edge): ?array
    {
        [$file, $line] = self::splitAt((string) $edge['at']);
        $data = $this->fileData($file);
        if ($data === null) {
            return null;
        }
        $name = strtolower(self::edgeName($edge));
        $tokens = $data['tokens'];
        $calls = [];
        foreach ($tokens as $i => $token) {
            if ($token->line < $line) {
                continue;
            }
            if ($token->line > $line) {
                break;
            }
            if ($token->id !== T_STRING || strtolower($token->text) !== $name) {
                continue;
            }
            $open = TokenIndex::nextSignificant($tokens, $i);
            $before = TokenIndex::previousSignificant($tokens, $i);
            if ($open !== null && self::char($tokens[$open], '(') && $before !== null && in_array($tokens[$before]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                $calls[] = $i;
            }
        }
        $same = $this->byAt[(string) $edge['at'] . '|' . $name] ?? [];
        $nth = array_search($position, $same, true);
        if ($nth === false || count($calls) !== count($same) || !isset($calls[$nth])) {
            return null;
        }
        return [$file, $data, $calls[$nth]];
    }

    /**
     * Si una arista (o un archivo:línea) está en un archivo del universo de vistas.
     *
     * @param string $at
     * @return bool
     */
    private function inView(string $at): bool
    {
        return isset($this->universe[self::splitAt($at)[0]]);
    }

    /**
     * @param bool $inView
     * @param string $file
     * @param array<string,mixed> $item
     * @return void
     */
    private function addNotSeen(bool $inView, string $file, array $item): void
    {
        if ($inView) {
            $this->viewNotSeen[$file][] = $item;
        } else {
            $this->notSeen[] = $item;
        }
    }

    /**
     * Si $name es un parámetro de la función del contexto.
     *
     * @param array<string,mixed> $context
     * @param string $name
     * @return bool
     */
    private function isParameter(array $context, string $name): bool
    {
        return is_array($context['scope']) && in_array($name, (array) $context['scope']['params'], true);
    }

    /**
     * El método, la función o el archivo que contiene una línea (como el `from` del grafo).
     *
     * @param string $file
     * @param int $line
     * @return string
     */
    private function symbolAt(string $file, int $line): string
    {
        $found = null;
        foreach ($this->graph->symbols() as $id => $symbol) {
            if (($symbol['file'] ?? null) !== $file || !in_array($symbol['kind'] ?? null, [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION, SymbolIndex::KIND_CLOSURE], true)) {
                continue;
            }
            $start = is_int($symbol['line'] ?? null) ? $symbol['line'] : 0;
            $end = is_int($symbol['endLine'] ?? null) ? $symbol['endLine'] : 0;
            if ($start <= $line && $line <= $end && ($found === null || $start >= $found[0])) {
                $found = [$start, (string) $id];
            }
        }
        return $found !== null ? $found[1] : $file;
    }

    /**
     * La clase nombrada en una posición, como la resolvería PHP (self, static y parent incluidos).
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return string|null
     */
    private function className(array $data, int $position): ?string
    {
        $text = $data['tokens'][$position]->text;
        $lower = strtolower($text);
        if (in_array($lower, ['self', 'static'], true)) {
            $class = self::classAt($data, $position);
            return $class !== null ? $class['name'] : null;
        }
        if ($lower === 'parent') {
            $class = self::classAt($data, $position);
            $parent = $class !== null ? ($this->graph->symbol($class['name'])['extends'] ?? null) : null;
            return is_string($parent) ? $parent : null;
        }
        if (!in_array($data['tokens'][$position]->id, self::NAME_TOKENS, true)) {
            return null;
        }
        return TokenIndex::resolveClass($text, (string) self::lastAt((array) $data['namespaces'], $position, ''), (array) self::lastAt((array) $data['usesSnapshots'], $position, []));
    }

    /**
     * La función más interna que contiene una posición, o null (fuera de toda función).
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return array<string,mixed>|null
     */
    private static function scopeAt(array $data, int $position): ?array
    {
        $found = null;
        foreach ((array) $data['functions'] as $function) {
            if ($function['start'] < $position && $position <= $function['end'] && ($found === null || $function['start'] > $found['start'])) {
                $found = $function;
            }
        }
        return $found;
    }

    /**
     * La función de una línea con ese nombre.
     *
     * @param array<string,mixed> $data
     * @param int $line
     * @param string $name
     * @return array<string,mixed>|null
     */
    private static function functionAtLine(array $data, int $line, string $name): ?array
    {
        foreach ((array) $data['functions'] as $function) {
            if ($function['line'] === $line && strtolower((string) $function['name']) === strtolower($name)) {
                return $function;
            }
        }
        return null;
    }

    /**
     * Las posiciones que están dentro de alguna función (para saltarlas en lo de primer nivel de una vista).
     *
     * @param array<string,mixed> $data
     * @return array<int,true>
     */
    private static function functionPositions(array $data): array
    {
        $inside = [];
        foreach ((array) $data['functions'] as $function) {
            for ($i = (int) $function['start']; $i <= (int) $function['end']; $i++) {
                $inside[$i] = true;
            }
        }
        return $inside;
    }

    /**
     * La clase con nombre más interna que contiene una posición.
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return array{name:string,start:int,end:int}|null
     */
    private static function classAt(array $data, int $position): ?array
    {
        $found = null;
        foreach ((array) $data['classes'] as $class) {
            if ($class['start'] <= $position && $position <= $class['end']) {
                $found = $class;
            }
        }
        return $found;
    }

    /**
     * El cuerpo de una clase por su nombre.
     *
     * @param array<string,mixed> $data
     * @param string $class
     * @return array{name:string,start:int,end:int}|null
     */
    private static function classRange(array $data, string $class): ?array
    {
        foreach ((array) $data['classes'] as $range) {
            if (strtolower($range['name']) === strtolower(ltrim($class, '\\'))) {
                return $range;
            }
        }
        return null;
    }

    /**
     * Si una sentencia en $statement se ejecuta siempre antes de $call: misma función, el bloque `{}` que la contiene
     * contiene también la llamada, y entre las dos no hay un `case` ni un `default` de ese bloque.
     *
     * @param array<string,mixed> $data
     * @param int $statement
     * @param int $call
     * @return bool
     */
    private static function dominates(array $data, int $statement, int $call): bool
    {
        $tokens = $data['tokens'];
        $block = null;
        foreach ($data['match'] as $open => $close) {
            if ($open < $statement && $statement < $close && self::char($tokens[$open], '{') && ($block === null || $open > $block)) {
                $block = $open;
            }
        }
        if ($block === null) {
            return !self::alternativeBlockBetween($data, $statement, $call);
        }
        if ($data['match'][$block] <= $call) {
            return false;
        }
        //Un `case` o `default` del mismo bloque entre las dos es otra entrada al switch: se puede llegar sin pasar por $statement.
        for ($i = $statement + 1; $i < $call; $i++) {
            if (!in_array($tokens[$i]->id, [T_CASE, T_DEFAULT], true)) {
                continue;
            }
            $inner = null;
            foreach ($data['match'] as $open => $close) {
                if ($open < $i && $i < $close && self::char($tokens[$open], '{') && ($inner === null || $open > $inner)) {
                    $inner = $open;
                }
            }
            if ($inner === $block) {
                return false;
            }
        }
        return true;
    }

    /**
     * Si entre dos posiciones de primer nivel se abre un `if (…):` o un `foreach (…):` (sintaxis alternativa) que no se
     * cierra antes de la segunda.
     *
     * @param array<string,mixed> $data
     * @param int $from
     * @param int $to
     * @return bool
     */
    private static function alternativeBlockBetween(array $data, int $from, int $to): bool
    {
        $tokens = $data['tokens'];
        $open = 0;
        for ($i = 0; $i < $from; $i++) {
            if (in_array($tokens[$i]->id, [T_IF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH], true)) {
                $paren = TokenIndex::nextSignificant($tokens, $i);
                $colon = $paren !== null && isset($data['match'][$paren]) ? TokenIndex::nextSignificant($tokens, (int) $data['match'][$paren]) : null;
                if ($colon !== null && self::char($tokens[$colon], ':')) {
                    $open++;
                }
            } elseif (in_array($tokens[$i]->id, [T_ENDIF, T_ENDFOREACH, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH], true)) {
                $open--;
            }
        }
        if ($open > 0) {
            for ($i = $from; $i < $to; $i++) {
                if (in_array($tokens[$i]->id, [T_ENDIF, T_ENDFOREACH, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH, T_ELSE, T_ELSEIF], true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Los argumentos de una llamada: su nombre (si va con nombre), si se despliega y sus tokens significativos.
     *
     * @param array<string,mixed> $data
     * @param int $open
     * @return array<int,array{name:?string,spread:bool,positions:int[]}>
     */
    private static function arguments(array $data, int $open): array
    {
        if (!isset($data['match'][$open])) {
            return [];
        }
        $inner = self::significant($data, $open + 1, (int) $data['match'][$open]);
        $tokens = $data['tokens'];
        $result = [];
        foreach (self::splitTopLevel($data, $inner, ',') as $positions) {
            if ($positions === []) {
                continue;
            }
            $name = null;
            if (count($positions) > 2 && $tokens[$positions[1]]->text === ':' && preg_match('/^[A-Za-z_]\w*$/', $tokens[$positions[0]]->text) === 1) {
                $name = $tokens[$positions[0]]->text;
                $positions = array_slice($positions, 2);
            }
            $result[] = ['name' => $name, 'spread' => $positions !== [] && $tokens[$positions[0]]->id === T_ELLIPSIS, 'positions' => $positions];
        }
        return $result;
    }

    /**
     * Un argumento por posición o por nombre.
     *
     * @param array<int,array{name:?string,spread:bool,positions:int[]}> $arguments
     * @param int $index
     * @param string $name
     * @return array{name:?string,spread:bool,positions:int[]}|null
     */
    private static function argument(array $arguments, int $index, string $name): ?array
    {
        foreach ($arguments as $argument) {
            if ($argument['name'] === $name) {
                return $argument;
            }
        }
        $argument = $arguments[$index] ?? null;
        return $argument !== null && $argument['name'] === null && !$argument['spread'] ? $argument : null;
    }

    /**
     * La familia de unas resoluciones por su cargador final.
     *
     * @param array<int,array<string,mixed>> $results
     * @return string
     */
    private static function familyOf(array $results): string
    {
        return ($results[0]['leaf'] ?? 'render') === '_render' ? self::FAMILY_UNDERSCORE : self::FAMILY_RENDER;
    }

    /**
     * Si un token es ese carácter suelto (no un trozo de una cadena que lo contenga).
     *
     * @param \PhpToken $token
     * @param string $char
     * @return bool
     */
    private static function char(\PhpToken $token, string $char): bool
    {
        return $token->id < 256 && $token->text === $char;
    }

    /**
     * Las posiciones significativas de [$from, $to).
     *
     * @param array<string,mixed> $data
     * @param int $from
     * @param int $to
     * @return int[]
     */
    private static function significant(array $data, int $from, int $to): array
    {
        $positions = [];
        for ($i = $from; $i < $to; $i++) {
            if (!in_array($data['tokens'][$i]->id, self::IGNORABLE, true)) {
                $positions[] = $i;
            }
        }
        return $positions;
    }

    /**
     * Las posiciones de primer nivel de una lista (sin entrar en paréntesis, corchetes ni llaves), con su índice en ella.
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @return array<int,int>
     */
    private static function topLevel(array $data, array $positions): array
    {
        $top = [];
        $skipUntil = -1;
        foreach ($positions as $k => $i) {
            if ($i <= $skipUntil) {
                continue;
            }
            $top[$k] = $i;
            if (isset($data['match'][$i])) {
                $skipUntil = (int) $data['match'][$i];
            }
        }
        return $top;
    }

    /**
     * Parte una lista de posiciones por un separador de primer nivel.
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @param string $separator
     * @return array<int,int[]>
     */
    private static function splitTopLevel(array $data, array $positions, string $separator): array
    {
        $parts = [[]];
        $skipUntil = -1;
        foreach ($positions as $i) {
            if ($i > $skipUntil && $data['tokens'][$i]->text === $separator) {
                $parts[] = [];
                continue;
            }
            $parts[count($parts) - 1][] = $i;
            if ($i > $skipUntil && isset($data['match'][$i])) {
                $skipUntil = (int) $data['match'][$i];
            }
        }
        return $parts;
    }

    /**
     * Si unas posiciones son un arreglo literal entero (`[...]` o `array(...)`).
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @return bool
     */
    private static function isArrayLiteral(array $data, array $positions): bool
    {
        if ($positions === []) {
            return false;
        }
        $tokens = $data['tokens'];
        $first = $positions[0];
        $last = (int) end($positions);
        if (self::char($tokens[$first], '[')) {
            return ($data['match'][$first] ?? null) === $last;
        }
        return $tokens[$first]->id === T_ARRAY && isset($positions[1]) && ($data['match'][$positions[1]] ?? null) === $last;
    }

    /**
     * El final de la sentencia que empieza en $from: el primer `;` (o `,`, si se pide) de primer nivel, o `?>`.
     *
     * @param array<string,mixed> $data
     * @param int $from
     * @param bool $atComma
     * @return int
     */
    private static function statementEnd(array $data, int $from, bool $atComma = false): int
    {
        $tokens = $data['tokens'];
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            if (self::char($tokens[$i], ';') || $tokens[$i]->id === T_CLOSE_TAG || ($atComma && self::char($tokens[$i], ','))) {
                return $i;
            }
            if ($tokens[$i]->id < 256 && in_array($tokens[$i]->text, [')', ']', '}'], true)) {
                return $i;
            }
            if (isset($data['match'][$i])) {
                $i = (int) $data['match'][$i];
            }
        }
        return $count;
    }

    /**
     * El texto de unas posiciones.
     *
     * @param \PhpToken[] $tokens
     * @param int[] $positions
     * @return string
     */
    private static function text(array $tokens, array $positions): string
    {
        $text = '';
        foreach ($positions as $i) {
            $text .= $tokens[$i]->text;
        }
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * dirname(), trim(), ltrim(), rtrim() y realpath() (esta, solo como normalización) sobre un texto ya resuelto.
     *
     * @param string $function
     * @param string $value
     * @param string|null $second
     * @return string|null Null si dirname() o realpath() salen de la raíz.
     */
    private static function pure(string $function, string $value, ?string $second): ?string
    {
        return match ($function) {
            'dirname' => self::dirnameOf($value, $second !== null ? max(1, (int) $second) : 1),
            'trim' => $second !== null ? trim($value, $second) : trim($value),
            'ltrim' => $second !== null ? ltrim($value, $second) : ltrim($value),
            'rtrim' => $second !== null ? rtrim($value, $second) : rtrim($value),
            default => self::normalize($value),
        };
    }

    /**
     * @param string $path
     * @param int $levels
     * @return string|null Null si sube más allá de la raíz.
     */
    private static function dirnameOf(string $path, int $levels): ?string
    {
        $normalized = self::normalize($path);
        for ($i = 0; $i < $levels && $normalized !== null; $i++) {
            if ($normalized === '') {
                return null;
            }
            $cut = strrpos($normalized, '/');
            $normalized = $cut !== false ? mb_substr($normalized, 0, $cut) : '';
        }
        return $normalized;
    }

    /**
     * Una ruta relativa a la raíz, sin `//`, `./` ni `..` y sin barra al principio ni al final; null si un `..` sale de
     * la raíz (src/), que no es una ruta que el índice pueda nombrar.
     *
     * @param string $path
     * @return string|null
     */
    private static function normalize(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    /**
     * La carpeta de un valor resuelto, o el motivo por el que no se nombra.
     *
     * @param string $value
     * @param string|null $at
     * @return array{value:?string,at:?string,reason:?string}
     */
    private static function directory(string $value, ?string $at): array
    {
        $normalized = self::normalize($value);
        return $normalized !== null
            ? ['value' => $normalized, 'at' => $at, 'reason' => null]
            : ['value' => null, 'at' => $at, 'reason' => self::OUTSIDE_ROOT . ': ' . SymbolIndex::printable(mb_substr($value, 0, 120))];
    }

    /**
     * Las entradas de `$data` sin los objetos internos.
     *
     * @param array<string,array<string,mixed>> $entries
     * @return array<string,array<string,mixed>>
     */
    private static function publicEntries(array $entries): array
    {
        foreach ($entries as $key => $entry) {
            unset($entries[$key]['objects']);
        }
        return $entries;
    }

    /**
     * El nombre al que llama una arista: su método o lo último de su destino.
     *
     * @param array<string,mixed> $edge
     * @return string
     */
    private static function edgeName(array $edge): string
    {
        if (is_string($edge['method'] ?? null)) {
            return $edge['method'];
        }
        $to = is_string($edge['to'] ?? null) ? $edge['to'] : '';
        $parts = preg_split('/::|\\\\/', $to) ?: [];
        return (string) end($parts);
    }

    /**
     * `archivo:línea` en sus dos piezas.
     *
     * @param string $at
     * @return array{0:string,1:int}
     */
    private static function splitAt(string $at): array
    {
        $separator = strrpos($at, ':');
        return $separator === false ? [$at, 0] : [mb_substr($at, 0, $separator), (int) mb_substr($at, $separator + 1)];
    }

    /**
     * El último valor de una lista [posición, valor] cuya posición no pasa de $position.
     *
     * @param array<mixed> $list
     * @param int $position
     * @param mixed $default
     * @return mixed
     */
    private static function lastAt(array $list, int $position, mixed $default): mixed
    {
        $found = $default;
        foreach ($list as [$at, $value]) {
            if ($at > $position) {
                break;
            }
            $found = $value;
        }
        return $found;
    }

    /**
     * @param string $literal Con sus comillas.
     * @return string
     */
    private static function unquote(string $literal): string
    {
        $quote = $literal[0] ?? '';
        $inner = mb_substr($literal, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }
        return stripcslashes(str_replace('\\$', '$', $inner));
    }
}
