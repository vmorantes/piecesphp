<?php

/**
 * AtlasMarkdown.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * AtlasMarkdown - El mapa del código en Markdown para personas (ADR 0091, R2b, R3 y R4): un índice por módulo, una página
 * por tipo, por archivo con código fuera de los tipos, por ruta, por tabla, por opción de configuración y por interruptor
 * de módulo, con enlaces relativos estándar y lo no visto dicho en cada página. Con las tablas y los sumideros (R3), cada
 * ruta y cada método que escribe dicen en qué tablas; con las opciones (R4), cada método o archivo que lee una, cuál.
 * Con los textos (R5), una página por grupo de textos (cada clave con quién la pide, su texto por idioma, las huérfanas y
 * las sin traducir, todo escapado) y «Pide textos» en cada método, archivo y ruta.
 *
 * Se genera del grafo (CallGraph), de una lista de rutas y, si se le pasan, del índice de tablas, de los sumideros de
 * escritura, del índice de opciones y de las vistas de config_option y module_off (las mismas del MCP: Atlas::configOption()
 * y Atlas::moduleOff()); no ejecuta nada de lo indexado y no enseña el valor de ninguna opción. Al escribir solo
 * reescribe lo que cambió y retira, dentro de su carpeta, las páginas que ya no se generan.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AtlasMarkdown
{
    /**
     * La profundidad del árbol de llamadas de una ruta: el método que la atiende es el nivel 0.
     */
    const TREE_DEPTH = 3;

    /**
     * Cuántas llamadas «por nombre» que lo tienen de candidato se listan bajo un método (el total va siempre).
     */
    const BY_NAME_LISTED = 30;

    /**
     * Cuántos candidatos de una llamada «por nombre» se enlazan (el total va siempre).
     */
    const CANDIDATES_LISTED = 10;

    /**
     * Lo más largo que se copia de un valor por defecto o de lo escrito en una llamada.
     */
    const TEXT_LIMIT = 80;

    const KIND_LABELS = [
        SymbolIndex::KIND_CLASS => 'Clase',
        SymbolIndex::KIND_INTERFACE => 'Interfaz',
        SymbolIndex::KIND_TRAIT => 'Trait',
        SymbolIndex::KIND_ENUM => 'Enum',
        SymbolIndex::KIND_ANONYMOUS_CLASS => 'Clase anónima',
    ];

    const README = 'README.md';
    const ROUTES_INDEX = 'rutas.md';
    const TEXTS_INDEX = 'textos.md';
    const VIEWS_INDEX = 'vistas.md';

    const EVENTS_INDEX = 'eventos.md';

    const ASSETS_INDEX = 'activos.md';

    const MANUAL_DIR = 'manual';

    /**
     * Cuántos sitios que piden una clave se enlazan en la tabla de su grupo (el total va siempre).
     */
    const TEXT_REQUESTERS_LISTED = 3;

    /**
     * Cuántas lecturas de una tabla se listan en su página (el total va siempre).
     */
    const READS_LISTED = Atlas::RESPONSE_LIMIT;

    /**
     * @var array<string,string> id de un símbolo con página propia o ajena => página
     */
    private array $pageCache = [];

    /**
     * @var array<string,string|null> id de una closure o arrow => el método o la función con nombre que la contiene
     */
    private array $enclosing = [];

    /**
     * @var array<string,string[]> id de un método o función => las closures y arrows que contiene (a cualquier nivel)
     */
    private array $nested = [];

    /**
     * @var array<string,bool> archivo => tiene página propia
     */
    private array $filePages = [];

    /**
     * @var array<string,string> id de un miembro => su tipo, por archivo y líneas (el `owner` de los miembros de una clase
     * duplicada nombra a la original)
     */
    private array $memberOwner = [];

    /**
     * @var array<string,string[]> id de un tipo => sus miembros
     */
    private array $members = [];

    /**
     * @var array<string,array<int,array<string,mixed>>>|null id del símbolo que llama => sus sumideros
     */
    private ?array $sinksBySymbol = null;

    /**
     * @var array<string,array<int,array<string,mixed>>>|null id del símbolo que llama => sus escrituras sin ver
     */
    private ?array $unseenBySymbol = null;

    /**
     * @var array<string,int[]>|null clase => los índices de las aristas que leen por ella (receptor o dueño del destino)
     */
    private ?array $readsByClass = null;

    /**
     * Las marcas de src/app, leídas una vez: las -lee de cada página de tabla.
     *
     * @var array<string,array<int,array<string,mixed>>>|null
     */
    private ?array $marks = null;

    /**
     * @var array{symbol:array<string,array<string,int[]>>,file:array<string,array<string,int[]>>}|null por símbolo y, el
     * código de nivel superior, por archivo => opción => líneas
     */
    private ?array $optionReads = null;

    /**
     * Los índices de R5 (Atlas::textMaps()) sobre $texts, una vez.
     *
     * @var array<string,mixed>|null
     */
    private ?array $textMaps = null;

    /**
     * @var array<string,array<int,array<string,mixed>>>|null id del símbolo (o archivo) => sus peticiones de texto de PHP
     */
    private ?array $textRequestsBySymbol = null;

    /**
     * @var array<string,array<int,array<string,mixed>>>|null id del símbolo (o archivo) => los sitios que pintan desde él
     */
    private ?array $viewSitesBySymbol = null;

    /**
     * @var array<string,array<int,array<string,mixed>>>|null R6b: los emisores de evento por el símbolo que los contiene.
     */
    private ?array $emittersBySymbol = null;

    /**
     * @var array<string,array<int,array<string,mixed>>>|null R6b: los activos por el símbolo que los carga.
     */
    private ?array $assetsBySymbol = null;

    /**
     * @param CallGraph $graph
     * @param array<string,array{method:string,pattern:string,requireLogin:bool,controller:string|null,access:string[],notSeen:string[]}> $routes nombre => ruta; `controller` es «Clase:metodo», «Clase::metodo» o «closure@archivo:línea»
     * @param string[] $statusLines Las líneas de cobertura que van arriba del índice (de Atlas::status()).
     * @param TableIndex|null $tables Sin él no hay páginas de tablas.
     * @param WriteSinks|null $sinks Sin él no hay «Escribe en» ni «Quién escribe»; sobre el mismo grafo que $graph.
     * @param ConfigIndex|null $config Sin él no hay «Lee las opciones»; sobre el mismo grafo que $graph.
     * @param array<string,array<string,mixed>> $options nombre => la vista de Atlas::configOption(): una página por opción.
     * @param array<string,array<string,mixed>> $modules clave => la vista de Atlas::moduleOff(): una página por interruptor.
     * @param array<string,mixed>|null $texts Lo de Atlas::textSources(), sobre el mismo grafo: una página por grupo de
     *                                        textos y «Pide textos» en cada método, archivo y ruta. Sin él, nada de eso.
     * @param array<string,mixed>|null $views Lo de Atlas::views() (ViewIndex), sobre el mismo grafo: una página por vista
     *                                        y «Pinta» en cada método, archivo y ruta. Sin él, nada de eso.
     * @param array<string,mixed>|null $events Lo de Atlas::events() (EventIndex): eventos.md, una página por par y «Dispara».
     * @param array<string,mixed>|null $assets Lo de Atlas::assets() (AssetIndex): activos.md y «Carga».
     * @param array<string,string>|null $manual Las páginas del manual (AtlasManual::build), relativas a manual/.
     */
    public function __construct(
        private CallGraph $graph,
        private array $routes = [],
        private array $statusLines = [],
        private ?TableIndex $tables = null,
        private ?WriteSinks $sinks = null,
        private ?ConfigIndex $config = null,
        private array $options = [],
        private array $modules = [],
        private ?array $texts = null,
        private ?array $views = null,
        private ?array $events = null,
        private ?array $assets = null,
        private ?array $manual = null
    ) {
        ksort($this->routes);
        ksort($this->options, \SORT_STRING);
        ksort($this->modules, \SORT_STRING);
        $this->mapCode();
    }

    /**
     * El de src/app: el grafo de AtlasStore::app(), las rutas registradas, la cobertura de Atlas::status(), las tablas y
     * los sumideros de Atlas, el índice de opciones y las vistas de config_option y module_off (los del mismo grafo).
     *
     * @return self
     */
    public static function app(): self
    {
        $graph = AtlasStore::app()->graph();
        $config = Atlas::configIndex();
        $options = [];
        //También las del catálogo vivo con nombre calculado, que el índice no localiza: config_option las contesta igual.
        foreach (array_unique([...array_keys($config->options()), ...array_keys(\PiecesPHP\Core\ConfigHelpers\ConfigOptions::all())]) as $name) {
            $view = Atlas::configOption((string) $name, $config);
            if ($view !== null) {
                $options[(string) $name] = $view;
            }
        }
        $modules = [];
        $switches = Atlas::moduleSwitches();
        foreach (array_keys($switches->modules()) as $key) {
            $view = Atlas::moduleOff((string) $key, $switches);
            if ($view !== null && !isset($view['candidates'])) {
                $modules[(string) $key] = $view;
            }
        }
        return new self($graph, self::appRoutes(), self::appStatusLines(), Atlas::tableIndex(), Atlas::writeSinks(), $config, $options, $modules, Atlas::textSources(), Atlas::views(), Atlas::events(), Atlas::assets(), Atlas::manualPages());
    }

    /**
     * La carpeta de las páginas de src/app: files/atlas/md (sin versionar: files/atlas/.gitignore).
     *
     * @return string
     */
    public static function appDirectory(): string
    {
        return dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/files/atlas/md';
    }

    /**
     * Las rutas registradas (get_routes()) con quién entra según Atlas::routeExplain(), resumido.
     *
     * @return array<string,array{method:string,pattern:string,requireLogin:bool,controller:string|null,access:string[],notSeen:string[]}>
     */
    public static function appRoutes(): array
    {
        $registry = get_routes();
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $routes = [];
        foreach (is_array($registry) ? $registry : [] as $name => $entry) {
            $name = (string) $name;
            $controller = $entry['controller'] ?? null;
            $notSeen = [];
            if (is_string($controller)) {
                $handler = $controller;
            } elseif ($controller instanceof \Closure) {
                //Reflexión sobre la closure ya registrada: da su archivo y su línea, no ejecuta nada.
                $reflection = new \ReflectionFunction($controller);
                $file = str_replace('\\', '/', (string) $reflection->getFileName());
                $handler = str_starts_with($file, $src . '/') ? 'closure@' . mb_substr($file, mb_strlen($src) + 1) . ':' . $reflection->getStartLine() : null;
                if ($handler === null) {
                    $notSeen[] = 'el controlador es una closure declarada fuera de src/: ' . $file;
                }
            } else {
                $handler = null;
                $notSeen[] = 'el controlador no es una cadena «Clase:metodo» ni una closure';
            }
            $explained = Atlas::routeExplain($name);
            $access = [];
            foreach ($explained['types'] ?? [] as $type) {
                if (!$type['granted']) {
                    continue;
                }
                $ways = array_map(fn(array $way): string => '«' . $way['way'] . '»' . (isset($way['at']) && is_string($way['at']) ? ' (' . $way['at'] . ')' : ''), $type['ways']);
                $access[] = 'tipo ' . $type['userType'] . (is_string($type['name']) ? ' (' . $type['name'] . ')' : '') . ': por ' . implode(', ', $ways);
            }
            if ($access === []) {
                $access[] = 'ningún tipo con rol';
            }
            $access[] = 'sin sesión: ' . (($explained['anonymous']['enters'] ?? false) ? 'entra' : 'no entra') . ' — ' . (string) ($explained['anonymous']['detail'] ?? '');
            foreach ($explained['notSeen'] ?? [] as $item) {
                $notSeen[] = (string) $item;
            }
            $method = $entry['method'] ?? '';
            $routes[$name] = [
                'method' => is_array($method) ? implode('|', array_map('strval', $method)) : (string) $method,
                'pattern' => (string) ($entry['route'] ?? ''),
                'requireLogin' => (bool) ($entry['require_login'] ?? false),
                'controller' => $handler,
                'access' => $access,
                'notSeen' => $notSeen,
            ];
        }
        return $routes;
    }

    /**
     * La cobertura de atlas_status en líneas, sin lo que cambia en cada pasada (hora, commit, milisegundos): el README
     * solo se reescribe si cambia la cobertura.
     *
     * @return string[]
     */
    public static function appStatusLines(): array
    {
        $status = Atlas::status();
        $saved = $status['saved'];
        $lines = [
            'Índice guardado: ' . ($saved['upToDate'] ? 'al día con el disco' : 'RANCIO: corre bin/cli atlas') . ' · ' . $saved['files'] . ' archivo(s)',
            'Símbolos: ' . implode(' · ', array_map(fn(int|string $kind, mixed $count): string => $kind . ' ' . (is_int($count) ? $count : 0), array_keys($status['symbols']), $status['symbols'])),
        ];
        $calls = $status['calls'];
        $lines[] = 'Llamadas: ' . implode(' · ', array_map(fn(int|string $precision, mixed $count): string => $precision . ' ' . (is_int($count) ? $count : 0), array_keys($calls), $calls)) . ' · exactas y anotadas sobre las resolubles ' . number_format($status['exactPercent'], 2, ',', '') . ' %';
        $lines[] = 'Sin indexar: ' . count($status['unindexed']);
        $lines[] = 'Precisión: ' . $status['precision'];
        return $lines;
    }

    //──── Páginas ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Todas las páginas: ruta relativa => contenido. La misma entrada da siempre las mismas rutas y el mismo contenido.
     *
     * @return array<string,string>
     */
    public function pages(): array
    {
        $pages = [];
        $types = [];
        foreach ($this->graph->symbols() as $id => $symbol) {
            if (in_array($symbol['kind'] ?? '', SymbolIndex::TYPE_KINDS, true)) {
                $types[] = (string) $id;
                $pages[$this->pageOf((string) $id) ?? ''] = $this->typeContent((string) $id);
            }
        }
        foreach (array_keys($this->filePages) as $file) {
            $pages[self::filePage($file)] = $this->fileContent($file);
        }
        foreach ($this->routes as $name => $route) {
            $pages[self::routePage($name)] = $this->routeContent($name, $route);
        }
        foreach ($this->tables !== null ? $this->tables->tables() : [] as $table => $info) {
            $pages[self::tablePage((string) $table)] = $this->tableContent((string) $table, $info);
        }
        foreach ($this->options as $name => $option) {
            $pages[self::optionPage((string) $name)] = $this->optionContent((string) $name, $option);
        }
        foreach ($this->modules as $key => $module) {
            $pages[self::modulePage((string) $key)] = $this->moduleContent((string) $key, $module);
        }
        if ($this->texts !== null) {
            foreach ($this->textMapsOf()['groups'] as $group) {
                $pages[self::textPage((string) $group)] = $this->textGroupContent((string) $group);
            }
            $pages[self::TEXTS_INDEX] = $this->textsIndex();
        }
        if ($this->views !== null) {
            foreach (array_keys((array) $this->views['views']) as $file) {
                $pages[self::viewPage((string) $file)] = $this->viewContent((string) $file);
            }
            $pages[self::VIEWS_INDEX] = $this->viewsIndex();
        }
        if ($this->events !== null) {
            foreach (array_keys((array) ($this->events['pairs'] ?? [])) as $pair) {
                $pages[self::eventPage((string) $pair)] = $this->eventContent((string) $pair);
            }
            $pages[self::EVENTS_INDEX] = $this->eventsIndex();
        }
        if ($this->assets !== null) {
            $pages[self::ASSETS_INDEX] = $this->assetsIndex();
        }
        foreach ($this->manual ?? [] as $path => $content) {
            if (self::isSafePage(self::MANUAL_DIR . '/' . $path)) {
                $pages[self::MANUAL_DIR . '/' . $path] = $content;
            }
        }
        $pages[self::ROUTES_INDEX] = $this->routesIndex();
        $pages[self::README] = $this->readme($types);
        unset($pages['']);
        ksort($pages);
        return $pages;
    }

    /**
     * Escribe las páginas en $directory: solo las que cambiaron, y retira los .md que ya no se generan. No sigue enlaces:
     * ni la carpeta, ni las que la contienen hasta $base, ni las de dentro pueden ser enlaces; cada página se escribe en un
     * temporal de su carpeta y se renombra (no escribe a través de un enlace duro).
     *
     * @param string $directory Absoluta y sin `..`.
     * @param string|null $base La carpeta de confianza que la contiene (el repositorio); null, solo se mira $directory.
     * @return array{pages:int,written:int,unchanged:int,removed:int,milliseconds:float}
     */
    public function write(string $directory, ?string $base = null): array
    {
        $started = hrtime(true);
        $directory = rtrim(str_replace('\\', '/', $directory), '/');
        $base = $base !== null ? rtrim(str_replace('\\', '/', $base), '/') : null;
        if (!str_starts_with($directory, '/') || preg_match('#(^|/)\.\.(/|$)#', $directory) === 1 || ($base !== null && !str_starts_with($directory, $base . '/'))) {
            throw new \InvalidArgumentException("la carpeta del Markdown debe ser absoluta, sin «..» y dentro de su base: {$directory}");
        }
        $chain = [$directory];
        for ($path = dirname($directory); $base !== null && strlen($path) > strlen($base); $path = dirname($path)) {
            $chain[] = $path;
        }
        foreach ($chain as $path) {
            if (is_link($path)) {
                throw new \RuntimeException("{$path} es un enlace: el Markdown no se escribe a través de él");
            }
        }
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException("no se pudo crear {$directory}");
        }
        $root = realpath($directory);
        if ($root === false) {
            throw new \RuntimeException("no se pudo resolver {$directory}");
        }
        $pages = $this->pages();
        //Antes de escribir nada: ninguna carpeta de destino que ya exista es un enlace ni otra cosa que una carpeta.
        $checked = [];
        foreach (array_keys($pages) as $path) {
            if (!self::isSafePage($path)) {
                throw new \RuntimeException("ruta de página no segura: {$path}");
            }
            $folder = $directory;
            foreach (array_slice(explode('/', $path), 0, -1) as $part) {
                $folder .= '/' . $part;
                if (isset($checked[$folder])) {
                    continue;
                }
                $checked[$folder] = true;
                if (is_link($folder) || (file_exists($folder) && !is_dir($folder))) {
                    throw new \RuntimeException("{$folder} es un enlace o no es una carpeta: el Markdown no se escribe ahí");
                }
            }
        }
        $written = 0;
        $unchanged = 0;
        foreach ($pages as $path => $content) {
            $target = $directory . '/' . $path;
            if (!is_link($target) && is_file($target) && file_get_contents($target) === $content) {
                $unchanged++;
                continue;
            }
            $folder = dirname($target);
            if (!is_dir($folder) && !mkdir($folder, 0777, true) && !is_dir($folder)) {
                throw new \RuntimeException("no se pudo crear {$folder}");
            }
            $real = realpath($folder);
            if ($real === false || !str_starts_with($real . '/', $root . '/')) {
                throw new \RuntimeException("{$folder} sale de {$root}: el Markdown no se escribe ahí");
            }
            $temporary = $folder . '/.tmp-' . bin2hex(random_bytes(6));
            if (file_put_contents($temporary, $content) === false) {
                throw new \RuntimeException("no se pudo escribir {$temporary}");
            }
            if (!rename($temporary, $target)) {
                //RETORNO-IGNORADO: la limpieza del temporal; el fallo que importa se lanza aquí debajo.
                @unlink($temporary);
                throw new \RuntimeException("no se pudo escribir {$target}");
            }
            $written++;
        }
        $removed = $this->removeStale($directory, $root, $pages);
        return ['pages' => count($pages), 'written' => $written, 'unchanged' => $unchanged, 'removed' => $removed, 'milliseconds' => round((hrtime(true) - $started) / 1e6, 1)];
    }

    /**
     * Si una ruta de página es de las que se escriben: relativa, solo [A-Za-z0-9._-] y «/», sin «..», acabada en .md.
     *
     * @param string $path
     * @return bool
     */
    public static function isSafePage(string $path): bool
    {
        return preg_match('#^[A-Za-z0-9_][A-Za-z0-9._/-]*\.md$#', $path) === 1 && !str_contains($path, '..') && !str_contains($path, '//');
    }

    /**
     * Un trozo de nombre de archivo: letras y cifras tal cual, el punto salvo al empezar o tras otro punto, y de `-` y `_`
     * el que no escapa; lo demás (también el que escapa) como el escape y su byte en hexadecimal: dos nombres, dos páginas.
     *
     * @param string $segment
     * @param string $escape `_` (rutas y archivos, que llevan guiones) o `-` (tipos, que llevan guiones bajos).
     * @return string
     */
    public static function encodeSegment(string $segment, string $escape = '_'): string
    {
        $raw = $escape === '_' ? '-' : '_';
        $out = '';
        $length = strlen($segment);
        for ($i = 0; $i < $length; $i++) {
            $char = $segment[$i];
            if (ctype_alnum($char) || $char === $raw || ($char === '.' && $i > 0 && $segment[$i - 1] !== '.')) {
                $out .= $char;
            } else {
                $out .= $escape . bin2hex($char);
            }
        }
        return $out === '' ? $escape : $out;
    }

    /**
     * @param string $file
     * @return string
     */
    public static function filePage(string $file): string
    {
        return 'files/' . implode('/', array_map([self::class, 'encodeSegment'], explode('/', $file))) . '.md';
    }

    /**
     * @param string $route
     * @return string
     */
    public static function routePage(string $route): string
    {
        return 'routes/' . self::encodeSegment($route) . '.md';
    }

    /**
     * La página de una tabla: con `-` de escape, que los nombres de tabla llevan guiones bajos.
     *
     * @param string $table
     * @return string
     */
    public static function tablePage(string $table): string
    {
        return 'tables/' . self::encodeSegment($table, '-') . '.md';
    }

    /**
     * La página de una opción de configuración: con `-` de escape, que los nombres llevan guiones bajos (y «|», «:»…).
     *
     * @param string $name
     * @return string
     */
    public static function optionPage(string $name): string
    {
        return 'options/' . self::encodeSegment($name, '-') . '.md';
    }

    /**
     * La página de un interruptor de módulo (`PUBLICATIONS_MODULE` o `Clase\Completa::ENABLE`), con `-` de escape.
     *
     * @param string $key
     * @return string
     */
    public static function modulePage(string $key): string
    {
        return 'modules/' . self::encodeSegment($key, '-') . '.md';
    }

    /**
     * La página de un grupo de textos, con `_` de escape (los grupos llevan guiones).
     *
     * @param string $group
     * @return string
     */
    public static function textPage(string $group): string
    {
        return 'texts/' . self::encodeSegment($group) . '.md';
    }

    /**
     * La página de una vista (por su archivo, como filePage(), bajo views/).
     *
     * @param string $file
     * @return string
     */
    public static function viewPage(string $file): string
    {
        return 'views/' . implode('/', array_map([self::class, 'encodeSegment'], explode('/', $file))) . '.md';
    }

    /**
     * La página donde se describe un símbolo, o null si no es de src/app.
     *
     * @param string $id
     * @return string|null
     */
    public function pageOf(string $id): ?string
    {
        if (isset($this->pageCache[$id])) {
            return $this->pageCache[$id];
        }
        $symbol = $this->graph->symbol($id);
        if ($symbol === null) {
            //El código de nivel superior de un archivo llama desde el propio archivo.
            return isset($this->filePages[$id]) ? self::filePage($id) : null;
        }
        $kind = (string) ($symbol['kind'] ?? '');
        $page = null;
        if ($kind === SymbolIndex::KIND_ANONYMOUS_CLASS) {
            $page = 'anonymous/' . self::encodeSegment((string) $symbol['id'], '-') . '.md';
        } elseif (in_array($kind, SymbolIndex::TYPE_KINDS, true)) {
            $page = 'types/' . implode('/', array_map(fn(string $part): string => self::encodeSegment($part, '-'), explode('\\', (string) $symbol['id']))) . '.md';
        } elseif (isset($symbol['owner'])) {
            $page = $this->pageOf($this->memberOwner[(string) $symbol['id']] ?? (string) $symbol['owner']);
        } elseif (in_array($kind, [SymbolIndex::KIND_CLOSURE, SymbolIndex::KIND_ARROW], true) && ($this->enclosing[(string) $symbol['id']] ?? null) !== null) {
            $page = $this->pageOf((string) $this->enclosing[(string) $symbol['id']]);
        } else {
            $page = self::filePage((string) $symbol['file']);
        }
        if ($page !== null) {
            $this->pageCache[$id] = $page;
        }
        return $page;
    }

    /**
     * Las llamadas que salen de un método o función: las suyas y las de sus closures (con `via`, la closure).
     *
     * @param string $id
     * @return array<int,array<string,mixed>>
     */
    public function outgoing(string $id): array
    {
        $edges = $this->graph->callees($id);
        foreach ($this->nested[$id] ?? [] as $closure) {
            foreach ($this->graph->callees($closure) as $edge) {
                $edges[] = $edge + ['via' => $closure];
            }
        }
        return $edges;
    }

    /**
     * El método o la función que atiende una ruta, o null con el motivo.
     *
     * @param string|null $controller
     * @param string|null $reason
     * @return string|null
     */
    public function handlerOf(?string $controller, ?string &$reason = null): ?string
    {
        if ($controller === null || $controller === '') {
            $reason = 'el controlador no se conoce';
            return null;
        }
        if (str_starts_with($controller, 'closure@')) {
            $id = mb_substr($controller, 8);
            if ($this->graph->symbol($id) !== null) {
                return $this->graph->canonicalId($id);
            }
            $reason = "la closure {$id} no está en el índice";
            return null;
        }
        $parts = str_contains($controller, '::') ? explode('::', $controller, 2) : explode(':', $controller, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            $reason = "«{$controller}» no tiene la forma Clase:metodo";
            return null;
        }
        $external = null;
        $found = $this->graph->findMethod($parts[0], $parts[1], $external);
        if ($found === null) {
            $reason = match (true) {
                $this->graph->typeId($parts[0]) === null => "{$controller}: la clase {$parts[0]} no se declara en src/app",
                $external !== null => "{$controller}: el método llega de {$external}, fuera de src/app",
                default => "{$controller}: la clase no declara ese método ni lo hereda",
            };
        }
        return $found;
    }

    //──── Construcción ─────────────────────────────────────────────────────────────────────────────

    /**
     * Qué closure cae dentro de qué método o función y qué miembro en qué tipo (por archivo y líneas), y qué archivos
     * llevan página.
     *
     * @return void
     */
    private function mapCode(): void
    {
        $named = [];
        $anonymous = [];
        foreach ($this->graph->symbols() as $id => $symbol) {
            $kind = (string) ($symbol['kind'] ?? '');
            $file = (string) ($symbol['file'] ?? '');
            if ($kind === SymbolIndex::KIND_METHOD || $kind === SymbolIndex::KIND_FUNCTION) {
                $named[$file][] = $symbol;
            } elseif ($kind === SymbolIndex::KIND_CLOSURE || $kind === SymbolIndex::KIND_ARROW) {
                $anonymous[$file][] = $symbol;
            }
            if ($kind === SymbolIndex::KIND_FUNCTION || $kind === SymbolIndex::KIND_GLOBAL_CONSTANT) {
                $this->filePages[$file] = true;
            }
        }
        $typesByBase = [];
        foreach ($this->graph->symbols() as $id => $symbol) {
            if (in_array($symbol['kind'] ?? '', SymbolIndex::TYPE_KINDS, true)) {
                $typesByBase[(string) ($symbol['duplicateOf'] ?? $id)][] = $symbol;
            }
        }
        foreach ($this->graph->symbols() as $id => $symbol) {
            if (!isset($symbol['owner'])) {
                continue;
            }
            $owner = (string) $symbol['owner'];
            foreach ($typesByBase[$owner] ?? [] as $type) {
                if ($type['file'] === $symbol['file'] && (int) $type['line'] <= (int) $symbol['line'] && (int) $type['endLine'] >= (int) $symbol['endLine']) {
                    $owner = (string) $type['id'];
                    break;
                }
            }
            $this->memberOwner[(string) $id] = $owner;
            $this->members[$owner][] = (string) $id;
        }
        foreach ($anonymous as $file => $closures) {
            foreach ($closures as $closure) {
                $best = null;
                foreach ($named[$file] ?? [] as $candidate) {
                    if ((int) $candidate['line'] > (int) $closure['line'] || (int) $candidate['endLine'] < (int) $closure['endLine']) {
                        continue;
                    }
                    //El más interno: el de menos líneas y, a igualdad, el que empieza más tarde.
                    $span = (int) $candidate['endLine'] - (int) $candidate['line'];
                    if ($best === null || $span < (int) $best['endLine'] - (int) $best['line'] || ($span === (int) $best['endLine'] - (int) $best['line'] && (int) $candidate['line'] > (int) $best['line'])) {
                        $best = $candidate;
                    }
                }
                $closureId = (string) $closure['id'];
                $this->enclosing[$closureId] = $best !== null ? (string) $best['id'] : null;
                if ($best !== null) {
                    $this->nested[(string) $best['id']][] = $closureId;
                } else {
                    $this->filePages[$file] = true;
                }
            }
        }
        foreach ($this->graph->edges() as $edge) {
            $from = (string) $edge['from'];
            if ($this->graph->symbol($from) === null) {
                $this->filePages[$from] = true;
            }
        }
        ksort($this->filePages);
    }

    /**
     * @param string $id
     * @return string
     */
    private function typeContent(string $id): string
    {
        $symbol = $this->graph->symbol($id) ?? [];
        $page = (string) $this->pageOf($id);
        $kind = (string) ($symbol['kind'] ?? '');
        $out = ['# ' . (self::KIND_LABELS[$kind] ?? $kind) . ' ' . self::code($id), ''];
        $out[] = (string) ($symbol['summary'] ?? '') !== '' ? self::prose((string) $symbol['summary']) : '_Sin docblock._';
        $out[] = '';
        $out[] = '- Dónde: ' . self::code((string) $symbol['file']) . ', líneas ' . $symbol['line'] . '–' . $symbol['endLine'];
        $out[] = '- Módulo: ' . self::module((string) $symbol['file']);
        if (($symbol['modifiers'] ?? []) !== []) {
            $out[] = '- Modificadores: ' . self::code(implode(' ', (array) $symbol['modifiers']));
        }
        if (is_string($symbol['extends'] ?? null)) {
            $out[] = '- Hereda de: ' . $this->linkTo((string) $symbol['extends'], $page);
        }
        if (($symbol['implements'] ?? []) !== []) {
            $label = $kind === SymbolIndex::KIND_INTERFACE ? 'Extiende' : 'Implementa';
            $out[] = "- {$label}: " . implode(', ', array_map(fn(mixed $type): string => $this->linkTo((string) $type, $page), (array) $symbol['implements']));
        }
        if (($symbol['traits'] ?? []) !== []) {
            $out[] = '- Usa los traits: ' . implode(', ', array_map(fn(mixed $type): string => $this->linkTo((string) $type, $page), (array) $symbol['traits']));
            foreach ((array) ($symbol['traitRules'] ?? []) as $rule) {
                $out[] = '  - ' . self::code((string) $rule);
            }
        }
        if (isset($symbol['backingType'])) {
            $out[] = '- Respaldado por: ' . self::code((string) $symbol['backingType']);
        }
        foreach ((array) ($symbol['attributes'] ?? []) as $attribute) {
            $out[] = '- Atributo: ' . self::code((string) $attribute);
        }
        $subtypes = $this->graph->subtypes($id);
        foreach (['extends' => 'Lo extienden', 'implements' => 'Lo implementan', 'usesTrait' => 'Lo usan'] as $key => $label) {
            if ($subtypes[$key] !== []) {
                $out[] = "- {$label}: " . implode(', ', array_map(fn(string $sub): string => $this->linkTo($sub, $page), $subtypes[$key]));
            }
        }
        $out[] = '';

        $members = ['constant' => [], 'case' => [], 'property' => [], 'method' => []];
        foreach ($this->members[$id] ?? [] as $member) {
            $data = $this->graph->symbol($member);
            if ($data !== null && isset($members[(string) $data['kind']])) {
                $members[(string) $data['kind']][$member] = $data;
            }
        }
        if ($members['constant'] !== [] || $members['case'] !== []) {
            $out[] = '## Constantes y casos';
            $out[] = '';
            $out[] = '| Nombre | Tipo | Línea | Resumen |';
            $out[] = '| :-- | :-- | --: | :-- |';
            foreach ([...array_values($members['case']), ...array_values($members['constant'])] as $data) {
                $out[] = '| ' . self::cell(self::code((string) $data['name'])) . ' | ' . ($data['kind'] === SymbolIndex::KIND_CASE ? 'caso' : self::cell(implode(' ', (array) ($data['modifiers'] ?? [])) ?: 'constante')) . ' | ' . $data['line'] . ' | ' . self::cell(self::prose((string) ($data['summary'] ?? ''))) . ' |';
            }
            $out[] = '';
        }
        if ($members['property'] !== []) {
            $out[] = '## Propiedades';
            $out[] = '';
            $out[] = '| Nombre | Tipo | Modificadores | Línea | Resumen |';
            $out[] = '| :-- | :-- | :-- | --: | :-- |';
            foreach ($members['property'] as $data) {
                $type = is_string($data['type'] ?? null) ? self::cell(self::code((string) $data['type'])) : '';
                $out[] = '| ' . self::cell(self::code('$' . $data['name'])) . " | {$type} | " . self::cell(implode(' ', (array) ($data['modifiers'] ?? [])) . (!empty($data['promoted']) ? ' (promovida)' : '')) . ' | ' . $data['line'] . ' | ' . self::cell(self::prose((string) ($data['summary'] ?? ''))) . ' |';
            }
            $out[] = '';
        }
        if (in_array($kind, [SymbolIndex::KIND_CLASS, SymbolIndex::KIND_ENUM, SymbolIndex::KIND_ANONYMOUS_CLASS], true)) {
            $uses = $this->graph->classEdges($id);
            $out[] = '## Quién la instancia o la llama por su nombre (' . count($uses) . ')';
            $out[] = '';
            foreach ($uses as $edge) {
                $out[] = '- ' . $this->callerLine($edge, $page);
            }
            if ($uses === []) {
                $out[] = '_Nadie en src/app con `new` ni `' . (string) ($symbol['name'] ?? '') . '::`._';
            }
            $out[] = '';
        }
        if ($members['method'] !== []) {
            $out[] = '## Métodos';
            $out[] = '';
            $out[] = '| Método | Firma | Líneas | Resumen |';
            $out[] = '| :-- | :-- | :-- | :-- |';
            foreach ($members['method'] as $data) {
                $out[] = '| ' . self::cell(self::code((string) $data['name'])) . ' | ' . self::cell(self::code(self::signature($data))) . ' | ' . $data['line'] . '–' . $data['endLine'] . ' | ' . self::cell(self::prose((string) ($data['summary'] ?? ''))) . ' |';
            }
            $out[] = '';
            foreach ($members['method'] as $member => $data) {
                array_push($out, ...$this->codeSection((string) $member, $data, $page, '###'));
            }
        }
        array_push($out, ...$this->notSeenSection(array_keys($members['method']), $page));
        return implode("\n", $out) . "\n";
    }

    /**
     * @param string $file
     * @return string
     */
    private function fileContent(string $file): string
    {
        $page = self::filePage($file);
        $out = ['# Archivo ' . self::code($file), ''];
        $out[] = '- Módulo: ' . self::module($file);
        if ($this->views !== null && isset($this->views['views'][$file])) {
            $out[] = '- Es una vista: ' . self::link('su página', self::relative($page, self::viewPage($file))) . ' dice quién la pinta y con qué.';
        }
        $functions = [];
        $constants = [];
        $closures = [];
        $types = [];
        foreach ($this->graph->symbols() as $id => $symbol) {
            if (($symbol['file'] ?? null) !== $file) {
                continue;
            }
            $kind = (string) ($symbol['kind'] ?? '');
            if ($kind === SymbolIndex::KIND_FUNCTION) {
                $functions[(string) $id] = $symbol;
            } elseif ($kind === SymbolIndex::KIND_GLOBAL_CONSTANT) {
                $constants[(string) $id] = $symbol;
            } elseif (in_array($kind, [SymbolIndex::KIND_CLOSURE, SymbolIndex::KIND_ARROW], true) && ($this->enclosing[(string) $id] ?? null) === null) {
                $closures[(string) $id] = $symbol;
            } elseif (in_array($kind, SymbolIndex::TYPE_KINDS, true)) {
                $types[] = (string) $id;
            }
        }
        if ($types !== []) {
            $out[] = '- Tipos que declara: ' . implode(', ', array_map(fn(string $type): string => $this->linkTo($type, $page), $types));
        }
        $out[] = '';
        if ($constants !== []) {
            $out[] = '## Constantes';
            $out[] = '';
            foreach ($constants as $id => $symbol) {
                $out[] = '- ' . self::code($id) . ' · línea ' . $symbol['line'] . ((string) ($symbol['summary'] ?? '') !== '' ? ' — ' . self::prose((string) $symbol['summary']) : '');
            }
            $out[] = '';
        }
        if ($functions !== []) {
            $out[] = '## Funciones';
            $out[] = '';
            $out[] = '| Función | Firma | Líneas | Resumen |';
            $out[] = '| :-- | :-- | :-- | :-- |';
            foreach ($functions as $id => $symbol) {
                $out[] = '| ' . self::cell(self::code($id)) . ' | ' . self::cell(self::code(self::signature($symbol))) . ' | ' . $symbol['line'] . '–' . $symbol['endLine'] . (!empty($symbol['conditional']) ? ' (condicional)' : '') . ' | ' . self::cell(self::prose((string) ($symbol['summary'] ?? ''))) . ' |';
            }
            $out[] = '';
            foreach ($functions as $id => $symbol) {
                array_push($out, ...$this->codeSection($id, $symbol, $page, '###'));
            }
        }
        $topLevel = $this->graph->callees($file);
        foreach ($closures as $id => $symbol) {
            foreach ($this->graph->callees($id) as $edge) {
                $topLevel[] = $edge + ['via' => $id];
            }
        }
        if ($topLevel !== []) {
            $out[] = '## Llamadas del código de nivel superior (' . count($topLevel) . ')';
            $out[] = '';
            $out[] = 'Lo que se ejecuta al incluir el archivo, y lo de sus closures de nivel superior.';
            $out[] = '';
            foreach ($topLevel as $edge) {
                $out[] = '- ' . $this->calleeLine($edge, $page);
            }
            $out[] = '';
        }
        array_push($out, ...$this->optionReadLines($this->optionReadsOf()['file'][$file] ?? [], $page, '## Lee las opciones', 'Desde el código de nivel superior del archivo (lo de sus funciones va en cada una).'));
        array_push($out, ...$this->textRequestLines([$file, ...array_keys($closures)], $page, '## Pide textos', 'Desde el código de nivel superior del archivo y sus closures (lo de sus funciones va en cada una).'));
        array_push($out, ...$this->paintLines([$file, ...array_keys($closures)], $page, '## Pinta', 'Desde el código de nivel superior del archivo y sus closures (lo de sus funciones va en cada una).'));
        array_push($out, ...$this->assetLines([$file, ...array_keys($closures)], $page, '## Carga', 'Desde el código de nivel superior del archivo y sus closures (lo de sus funciones va en cada una).'));
        array_push($out, ...$this->emitLines([$file, ...array_keys($closures)], $page, '## Dispara', 'Desde el código de nivel superior del archivo y sus closures (lo de sus funciones va en cada una).'));
        array_push($out, ...$this->notSeenSection([$file, ...array_keys($functions), ...array_keys($closures)], $page));
        return implode("\n", $out) . "\n";
    }

    /**
     * La sección de un método o una función: firma, quién lo llama y a quién llama.
     *
     * @param string $id
     * @param array<string,mixed> $symbol
     * @param string $page
     * @param string $heading
     * @return string[]
     */
    private function codeSection(string $id, array $symbol, string $page, string $heading): array
    {
        $out = ["{$heading} " . self::code((string) $symbol['name'] . '()'), ''];
        $out[] = self::code(self::signature($symbol)) . ' · ' . self::code((string) $symbol['file'] . ':' . $symbol['line']) . '–' . $symbol['endLine'];
        $out[] = '';
        if ((string) ($symbol['summary'] ?? '') !== '') {
            $out[] = self::prose((string) $symbol['summary']);
            $out[] = '';
        }
        $callers = $this->graph->callers($id);
        $exact = array_values(array_filter($callers, fn(array $edge): bool => $edge['precision'] !== CallGraph::BY_NAME));
        $byName = array_values(array_filter($callers, fn(array $edge): bool => $edge['precision'] === CallGraph::BY_NAME));
        $counts = array_count_values(array_map(fn(array $edge): string => (string) $edge['precision'], $callers));
        ksort($counts);
        $out[] = '**Quién lo llama** (' . ($counts === [] ? 'nadie' : implode(' · ', array_map(fn(string $precision, int $count): string => "{$precision} {$count}", array_keys($counts), $counts))) . ')';
        $out[] = '';
        foreach ($exact as $edge) {
            $out[] = '- ' . $this->callerLine($edge, $page);
        }
        foreach (array_slice($byName, 0, self::BY_NAME_LISTED) as $edge) {
            $out[] = '- ' . $this->callerLine($edge, $page);
        }
        if (count($byName) > self::BY_NAME_LISTED) {
            $out[] = '- … y ' . (count($byName) - self::BY_NAME_LISTED) . ' llamada(s) «por nombre» más con el mismo nombre de método (pueden ir a otro).';
        }
        if ($callers === []) {
            $out[] = '_Nadie en src/app lo llama de forma visible._';
        }
        $out[] = '';
        $callees = $this->outgoing($id);
        $out[] = '**A quién llama** (' . count($callees) . ')';
        $out[] = '';
        foreach ($callees as $edge) {
            $out[] = '- ' . $this->calleeLine($edge, $page);
        }
        if ($callees === []) {
            $out[] = '_No llama a nada._';
        }
        $out[] = '';
        array_push($out, ...$this->symbolWrites($id, $page));
        array_push($out, ...$this->optionReadLines($this->optionReadsOf()['symbol'][$id] ?? [], $page, '**Lee las opciones**'));
        array_push($out, ...$this->textRequestLines([$id, ...($this->nested[$id] ?? [])], $page, '**Pide textos**'));
        array_push($out, ...$this->paintLines([$id, ...($this->nested[$id] ?? [])], $page, '**Pinta**'));
        array_push($out, ...$this->assetLines([$id, ...($this->nested[$id] ?? [])], $page, '**Carga**'));
        array_push($out, ...$this->emitLines([$id, ...($this->nested[$id] ?? [])], $page, '**Dispara**'));
        return $out;
    }

    /**
     * «Escribe en» de un método o una función: sus sumideros y los de sus closures, y sus escrituras sin ver. Vacío si no
     * escribe o si no hay sumideros.
     *
     * @param string $id
     * @param string $page
     * @return string[]
     */
    private function symbolWrites(string $id, string $page): array
    {
        if ($this->sinks === null) {
            return [];
        }
        $this->indexSinks();
        $sinks = [];
        $unseen = [];
        foreach ([$id, ...($this->nested[$id] ?? [])] as $owned) {
            array_push($sinks, ...($this->sinksBySymbol[$owned] ?? []));
            array_push($unseen, ...($this->unseenBySymbol[$owned] ?? []));
        }
        if ($sinks === [] && $unseen === []) {
            return [];
        }
        $out = ['**Escribe en** (' . count($sinks) . ' sumidero(s)' . ($unseen !== [] ? ', ' . count($unseen) . ' sin ver' : '') . ')', ''];
        array_push($out, ...$this->writeLines($sinks, $unseen, $page, $id));
        $out[] = '';
        return $out;
    }

    /**
     * Los sumideros agrupados por tabla (la tabla enlazada si tiene página; lo que no tiene tabla, dicho) y las escrituras
     * sin ver.
     *
     * @param array<int,array<string,mixed>> $sinks
     * @param array<int,array<string,mixed>> $unseen
     * @param string $page
     * @param string|null $self El símbolo de la página: no se enlaza a sí mismo como «desde».
     * @return string[]
     */
    private function writeLines(array $sinks, array $unseen, string $page, ?string $self): array
    {
        $byTable = [];
        foreach ($sinks as $sink) {
            foreach (self::sinkTables($sink) as $table) {
                $byTable[$table][] = $sink;
            }
        }
        uksort($byTable, fn(int|string $a, int|string $b): int => [(string) $a === WriteSinks::NO_TABLE, (string) $a] <=> [(string) $b === WriteSinks::NO_TABLE, (string) $b]);
        $out = [];
        foreach ($byTable as $table => $tableSinks) {
            $operations = array_count_values(array_map(fn(array $sink): string => (string) ($sink['operation'] ?? 'write'), $tableSinks));
            ksort($operations);
            $out[] = '- ' . $this->tableLink((string) $table, $page) . ' · ' . implode(' · ', array_map(fn(string $operation, int $count): string => "{$operation} {$count}", array_keys($operations), $operations));
            foreach ($tableSinks as $sink) {
                $out[] = '  - ' . $this->sinkLine($sink, $page, $self);
            }
        }
        foreach ($unseen as $item) {
            $out[] = '- Escritura posible sin ver: ' . self::code((string) ($item['written'] ?? '')) . ' · ' . self::code($item['file'] . ':' . $item['line']) . ' — ' . self::prose(self::short((string) ($item['why'] ?? '')));
        }
        return $out;
    }

    /**
     * Un sumidero: operación, sitio, precisión, desde dónde (si no es el símbolo de la página) y su motivo.
     *
     * @param array<string,mixed> $sink
     * @param string $page
     * @param string|null $self
     * @return string
     */
    private function sinkLine(array $sink, string $page, ?string $self): string
    {
        $line = self::code((string) ($sink['operation'] ?? 'write')) . ' · ' . self::code($sink['file'] . ':' . $sink['line']) . ' · ' . (string) $sink['precision'];
        $caller = (string) ($sink['caller'] ?? '');
        if ($caller !== '' && $caller !== $self) {
            $line .= ' · desde ' . $this->linkTo($caller, $page);
        }
        $via = is_array($sink['via'] ?? null) ? $sink['via'] : [];
        if (count($via) > 1) {
            $line .= ' · a ' . (count($via) - 1) . ' salto(s) del método de la ruta';
        }
        if ((string) ($sink['why'] ?? '') !== '') {
            $line .= ' — ' . self::prose(self::short((string) $sink['why']));
        }
        return $line;
    }

    /**
     * Las tablas de un sumidero: las de una marca con varias, la suya, o la clave de «sin tabla».
     *
     * @param array<string,mixed> $sink
     * @return string[]
     */
    private static function sinkTables(array $sink): array
    {
        if (is_array($sink['tables'] ?? null) && $sink['tables'] !== []) {
            return array_values(array_map('strval', $sink['tables']));
        }
        return [is_string($sink['table'] ?? null) ? $sink['table'] : WriteSinks::NO_TABLE];
    }

    /**
     * Una tabla enlazada a su página si la tiene; sin tabla o sin página, dicho sin enlace.
     *
     * @param string $table
     * @param string $page
     * @return string
     */
    private function tableLink(string $table, string $page): string
    {
        if ($table === WriteSinks::NO_TABLE) {
            return 'sin tabla resuelta (' . self::code(WriteSinks::NO_TABLE) . ')';
        }
        if ($this->tables !== null && isset($this->tables->tables()[$table])) {
            return self::link(self::code($table), self::relative($page, self::tablePage($table)));
        }
        return self::code($table) . ' (sin página: ni un mapper ni el esquema la declaran)';
    }

    /**
     * Los sumideros y las escrituras sin ver por el símbolo que llama, una vez.
     *
     * @return void
     */
    private function indexSinks(): void
    {
        if ($this->sinksBySymbol !== null || $this->sinks === null) {
            return;
        }
        $this->sinksBySymbol = $this->sinks->bySymbol();
        $this->unseenBySymbol = [];
        foreach ($this->sinks->unseen() as $item) {
            $this->unseenBySymbol[(string) $item['caller']][] = $item;
        }
    }

    /**
     * Lo no visto de unos métodos o funciones: las llamadas dinámicas, que solo se resolverán con una marca.
     *
     * @param string[] $ids
     * @param string $page
     * @return string[]
     */
    private function notSeenSection(array $ids, string $page): array
    {
        $out = ['## Lo no visto', ''];
        $dynamic = [];
        foreach ($ids as $id) {
            foreach ($this->outgoing($id) as $edge) {
                if ($edge['precision'] === CallGraph::DYNAMIC) {
                    $dynamic[] = $edge;
                }
            }
        }
        foreach ($dynamic as $edge) {
            $out[] = '- ' . $this->dynamicLine($edge, $page);
        }
        if ($dynamic === []) {
            $out[] = '- Ninguna llamada dinámica sin anotar.';
        }
        $out[] = '- Lo que llega por `__call`/`__callStatic` o cambia en ejecución no se ve; las llamadas «por nombre» pueden ir a cualquiera de sus candidatos.';
        $out[] = '';
        return $out;
    }

    /**
     * @param string $name
     * @param array{method:string,pattern:string,requireLogin:bool,controller:string|null,access:string[],notSeen:string[]} $route
     * @return string
     */
    private function routeContent(string $name, array $route): string
    {
        $page = self::routePage($name);
        $out = ['# Ruta ' . self::code($name), ''];
        $out[] = '- Método: ' . self::code($route['method']);
        $out[] = '- Patrón: ' . self::code($route['pattern']);
        $out[] = '- Exige sesión: ' . ($route['requireLogin'] ? 'sí' : 'no');
        $reason = null;
        $handler = $this->handlerOf($route['controller'], $reason);
        $notSeen = $route['notSeen'];
        if ($handler !== null) {
            $out[] = '- La atiende: ' . $this->linkTo($handler, $page) . ' (' . self::code((string) $route['controller']) . ')';
        } else {
            $out[] = '- La atiende: ' . ($route['controller'] !== null ? self::code($route['controller']) : 'no se sabe') . ' — no localizado';
            $notSeen[] = 'el método que la atiende: ' . (string) $reason;
        }
        $out[] = '';
        $out[] = '## Quién entra';
        $out[] = '';
        foreach ($route['access'] as $line) {
            $out[] = '- ' . self::prose($line);
        }
        if ($route['access'] === []) {
            $out[] = '- No se calculó.';
        }
        $out[] = '';
        $out[] = '## Árbol de llamadas';
        $out[] = '';
        $out[] = 'Las aristas exactas y las anotadas (con todos sus destinos), hasta profundidad ' . self::TREE_DEPTH . '. Un nodo ya desarrollado no se repite.';
        $out[] = '';
        $byName = [];
        $dynamic = [];
        if ($handler !== null) {
            $expanded = [];
            array_push($out, ...$this->tree($handler, null, 0, $page, $expanded, $byName, $dynamic));
        } else {
            $out[] = '_Sin método que la atienda, no hay árbol._';
        }
        $out[] = '';
        if ($this->sinks !== null) {
            array_push($out, ...$this->routeWrites($handler, $page));
            $notSeen[] = 'en «Escribe en», lo que se escriba por llamadas por nombre o dinámicas del camino no sale';
        }
        if ($this->texts !== null) {
            $reached = $handler !== null ? $this->reachable($handler, self::TREE_DEPTH) : [];
            $ids = [];
            foreach ($reached as $one) {
                array_push($ids, $one, ...($this->nested[$one] ?? []));
            }
            $lines = $this->textRequestLines($ids, $page, '## Pide textos', 'Lo que piden el método que la atiende y lo que llama por aristas exactas o anotadas, hasta profundidad ' . self::TREE_DEPTH . ' (lo de las vistas que pinta va en la página de cada vista, en «Pinta»; lo de las llamadas por nombre no sale).');
            array_push($out, ...($lines !== [] ? $lines : ['## Pide textos', '', '- Ninguno visto por el camino exacto.', '']));
        }
        if ($this->views !== null) {
            $reached = $handler !== null ? $this->reachable($handler, self::TREE_DEPTH) : [];
            $ids = [];
            foreach ($reached as $one) {
                array_push($ids, $one, ...($this->nested[$one] ?? []));
            }
            $lines = $this->paintLines($ids, $page, '## Pinta', 'Las vistas que pintan el método que la atiende y lo que llama por aristas exactas o anotadas, hasta profundidad ' . self::TREE_DEPTH . '; lo que pinta cada vista, en su página.');
            array_push($out, ...($lines !== [] ? $lines : ['## Pinta', '', '- Ninguna vista vista por el camino exacto.', '']));
        }
        if ($this->assets !== null || $this->events !== null) {
            $reached = $handler !== null ? $this->reachable($handler, self::TREE_DEPTH) : [];
            $ids = [];
            foreach ($reached as $one) {
                array_push($ids, $one, ...($this->nested[$one] ?? []));
            }
            array_push($out, ...$this->assetLines($ids, $page, '## Carga', 'Los activos que cargan el método que la atiende y lo que llama por aristas exactas o anotadas, hasta profundidad ' . self::TREE_DEPTH . '.'));
            array_push($out, ...$this->emitLines($ids, $page, '## Dispara', 'Los eventos que emiten el método que la atiende y lo que llama por aristas exactas o anotadas, hasta profundidad ' . self::TREE_DEPTH . '; quién los escucha, en la página de cada par.'));
        }
        $out[] = '## Llamadas por nombre (no seguidas)';
        $out[] = '';
        foreach ($byName as $edge) {
            $out[] = '- ' . $this->calleeLine($edge, $page);
        }
        if ($byName === []) {
            $out[] = '- Ninguna.';
        }
        $out[] = '';
        $out[] = '## Lo no visto';
        $out[] = '';
        foreach ($dynamic as $edge) {
            $out[] = '- ' . $this->dynamicLine($edge, $page);
        }
        foreach ($notSeen as $item) {
            $out[] = '- ' . self::prose($item);
        }
        $out[] = '- Lo que llega por `__call`/`__callStatic`, los middlewares y lo que cambia en ejecución no se ve.';
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    /**
     * «Escribe en» de una ruta: lo que escribe su método y lo que llama por aristas exactas o anotadas hasta TREE_DEPTH
     * saltos, como Atlas::writes() de la ruta; y las escrituras sin ver de los símbolos que escriben.
     *
     * @param string|null $handler
     * @param string $page
     * @return string[]
     */
    private function routeWrites(?string $handler, string $page): array
    {
        $out = ['## Escribe en', ''];
        if ($handler === null || $this->sinks === null) {
            $out[] = '_Sin método que la atienda, no se sabe._';
            $out[] = '';
            return $out;
        }
        $this->indexSinks();
        $sinks = $this->sinks !== null ? $this->sinks->writesFrom($handler, self::TREE_DEPTH) : [];
        //Lo sin ver de todo lo visitado (con sus closures), no solo de los que escriben: si no, un helper que solo tiene un save() sin tipo se callaría.
        $visited = $this->sinks !== null ? $this->sinks->visitedFrom($handler, self::TREE_DEPTH) : [$handler];
        $unseen = [];
        foreach ($visited as $caller) {
            array_push($unseen, ...($this->unseenBySymbol[(string) $caller] ?? []));
        }
        $out[] = count($sinks) . ' sumidero(s) del método que la atiende y de lo que llama por aristas exactas o anotadas, hasta profundidad ' . self::TREE_DEPTH . '.';
        $out[] = '';
        array_push($out, ...$this->writeLines($sinks, $unseen, $page, null));
        if ($sinks === [] && $unseen === []) {
            $out[] = '- Ninguna escritura vista.';
        }
        $out[] = '';
        return $out;
    }

    /**
     * La página de una tabla: sus mappers, columnas y claves foráneas, la diferencia con el esquema, quién escribe y quién
     * la lee por su mapper (como Atlas::tableUses()) y lo no visto.
     *
     * @param string $table
     * @param array<string,mixed> $info
     * @return string
     */
    private function tableContent(string $table, array $info): string
    {
        $page = self::tablePage($table);
        $mappers = array_map('strval', (array) ($info['mappers'] ?? []));
        $out = ['# Tabla ' . self::code($table), ''];
        $out[] = '- Mappers: ' . ($mappers !== [] ? implode(', ', array_map(fn(string $mapper): string => $this->linkTo($mapper, $page), $mappers)) : 'ninguno (solo está en el esquema)');
        if (is_string($info['file'] ?? null)) {
            $lines = $info['lines'] ?? null;
            $out[] = '- Declarada en: ' . self::code($info['file'] . ':' . (is_array($lines) ? implode('-', $lines) : (string) $lines));
        }
        $schema = is_array($info['schema'] ?? null) ? $info['schema'] : null;
        $out[] = '- En el esquema: ' . ($schema !== null ? 'sí, ' . self::code(basename((string) ($schema['file'] ?? '')) . ':' . (string) ($schema['line'] ?? '')) : 'no');
        $out[] = '';
        $columns = (array) ($info['columns'] ?? []);
        if ($columns !== []) {
            $out[] = '## Columnas (' . count($columns) . ', del mapper)';
            $out[] = '';
            $out[] = '| Columna | Tipo | Nulo | Por defecto | Clave primaria | Meta | Línea |';
            $out[] = '| :-- | :-- | :-- | :-- | :-- | :-- | --: |';
            foreach ($columns as $name => $column) {
                $column = (array) $column;
                $out[] = '| ' . self::cell(self::code((string) $name)) . ' | ' . self::cell(self::code(self::valueText($column['type'] ?? null))) . ' | ' . (!empty($column['null']) ? 'sí' : 'no') . ' | ' . self::cell(self::code(self::valueText($column['default'] ?? null))) . ' | ' . (!empty($column['primary_key']) ? 'sí' : '') . ' | ' . (!empty($column['meta']) ? 'sí' : '') . ' | ' . (string) ($column['line'] ?? '') . ' |';
            }
            $out[] = '';
        } elseif ($schema !== null && is_array($schema['columns'] ?? null)) {
            $out[] = '## Columnas (' . count($schema['columns']) . ', del esquema)';
            $out[] = '';
            $out[] = '| Columna | Tipo | Nulo | Por defecto |';
            $out[] = '| :-- | :-- | :-- | :-- |';
            foreach ($schema['columns'] as $name => $column) {
                $column = (array) $column;
                $out[] = '| ' . self::cell(self::code((string) $name)) . ' | ' . self::cell(self::code(self::valueText($column['type'] ?? null))) . ' | ' . (!empty($column['null']) ? 'sí' : 'no') . ' | ' . self::cell(self::code(self::valueText($column['default'] ?? null))) . ' |';
            }
            $out[] = '';
        }
        $out[] = '## Claves foráneas';
        $out[] = '';
        foreach ((array) ($info['foreign'] ?? []) as $key) {
            $key = (array) $key;
            $other = (string) ($key['table'] ?? '');
            $out[] = '- ' . self::code((string) ($key['column'] ?? '')) . ' → ' . $this->tableLink($other, $page) . '.' . self::code((string) ($key['field'] ?? '')) . ' · vista por ' . implode(' y ', array_map('strval', (array) ($key['sources'] ?? [])));
        }
        if (($info['foreign'] ?? []) === []) {
            $out[] = '- Ninguna.';
        }
        $out[] = '';
        array_push($out, ...$this->schemaDiffLines($table, $mappers));
        array_push($out, ...$this->tableWriters($table, $page));
        array_push($out, ...$this->tableReaders($mappers, $page, $table));
        $out[] = '## Lo no visto';
        $out[] = '';
        foreach ((array) ($info['notSeen'] ?? []) as $item) {
            $out[] = '- ' . self::prose((string) $item);
        }
        foreach ($this->tables !== null ? $this->tables->unresolved() : [] as $item) {
            if (in_array((string) ($item['mapper'] ?? ''), $mappers, true)) {
                $out[] = '- ' . self::prose((string) $item['what'] . ' de ' . (string) $item['mapper'] . ' (' . $item['file'] . ':' . $item['line'] . '): ' . $item['reason']);
            }
        }
        $out[] = '- Las escrituras dinámicas sin tabla resuelta no se atribuyen a ninguna tabla: van en el «Escribe en» de quien las hace.';
        $out[] = '- Las lecturas por SQL escrito a mano (prepare o query con SELECT) no se cuentan; solo las llamadas a métodos de consulta de sus mappers.';
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    /**
     * @param string $table
     * @param string[] $mappers
     * @return string[]
     */
    private function schemaDiffLines(string $table, array $mappers): array
    {
        $out = ['## Diferencia con el esquema', ''];
        $diff = $this->tables !== null ? ($this->tables->schemaDiff()[$table] ?? null) : null;
        if ($mappers === []) {
            $out[] = '- No se coteja: ningún mapper la declara.';
        } elseif ($diff === null) {
            $out[] = '- Ninguna (o sin `$fields` leído: ver lo no visto).';
        } elseif (!$diff['inSchema']) {
            $out[] = '- La tabla no está en el esquema.';
        } else {
            if ($diff['onlyMapper'] !== []) {
                $out[] = '- Solo en el mapper: ' . implode(', ', array_map([self::class, 'code'], $diff['onlyMapper']));
            }
            if ($diff['onlySchema'] !== []) {
                $out[] = '- Solo en el esquema: ' . implode(', ', array_map([self::class, 'code'], $diff['onlySchema']));
            }
            foreach ($diff['types'] as $type) {
                $out[] = '- Tipo de ' . self::code($type['column']) . ': el mapper dice ' . self::code($type['mapper']) . ', el esquema ' . self::code($type['sql']) . ' (' . $type['kind'] . ')';
            }
            foreach ($diff['foreign'] as $foreign) {
                $out[] = '- Clave foránea de ' . self::code($foreign['column']) . ': el mapper dice ' . self::code($foreign['mapper'] ?? 'ninguna') . ', el esquema ' . self::code($foreign['sql'] ?? 'ninguna');
            }
        }
        $out[] = '';
        return $out;
    }

    /**
     * Quién escribe en una tabla, por operación.
     *
     * @param string $table
     * @param string $page
     * @return string[]
     */
    private function tableWriters(string $table, string $page): array
    {
        if ($this->sinks === null) {
            return [];
        }
        $byOperation = [];
        foreach ($this->sinks->byTable()[$table] ?? [] as $sink) {
            $byOperation[(string) ($sink['operation'] ?? 'write')][] = $sink;
        }
        ksort($byOperation);
        $total = array_sum(array_map('count', $byOperation));
        $out = ['## Quién escribe (' . $total . ')', ''];
        foreach ($byOperation as $operation => $sinks) {
            $out[] = '### ' . self::code((string) $operation) . ' (' . count($sinks) . ')';
            $out[] = '';
            foreach ($sinks as $sink) {
                $out[] = '- ' . $this->linkTo((string) $sink['caller'], $page) . ' · ' . self::code($sink['file'] . ':' . $sink['line']) . ' · ' . (string) $sink['precision'] . ((string) ($sink['why'] ?? '') !== '' ? ' — ' . self::prose(self::short((string) $sink['why'])) : '');
            }
            $out[] = '';
        }
        if ($byOperation === []) {
            $out[] = '- Nadie, que se vea.';
            $out[] = '';
        }
        return $out;
    }

    /**
     * Quién lee una tabla: la regla de Atlas::readEdgesByClass(), la misma que table_uses.
     *
     * @param string[] $mappers
     * @param string $page
     * @param string $table Para las lecturas anotadas con @pcsphp-lee (Atlas::readMarksOf(), como table_uses).
     * @return string[]
     */
    private function tableReaders(array $mappers, string $page, string $table): array
    {
        $this->readsByClass ??= Atlas::readEdgesByClass($this->graph);
        $indexes = [];
        foreach ($mappers as $mapper) {
            foreach ($this->readsByClass[$mapper] ?? [] as $index) {
                $indexes[$index] = true;
            }
        }
        ksort($indexes);
        $edges = $this->graph->edges();
        $this->marks ??= AtlasMarks::collect(AtlasStore::app());
        $annotated = Atlas::readMarksOf($table, $this->marks);
        $out = ['## Quién la lee por su mapper (' . count($indexes) . ')', ''];
        foreach (array_slice(array_keys($indexes), 0, self::READS_LISTED) as $index) {
            $edge = $edges[$index];
            $out[] = '- ' . $this->linkTo((string) $edge['from'], $page) . ' · ' . self::code((string) $edge['at']) . ' · ' . self::code(($edge['kind'] ?? '') === 'new' ? 'new' : (string) ($edge['method'] ?? '')) . ' · ' . $edge['precision'];
        }
        if (count($indexes) > self::READS_LISTED) {
            $out[] = '- … y ' . (count($indexes) - self::READS_LISTED) . ' más.';
        }
        foreach ($annotated as $read) {
            $out[] = '- ' . ($read['caller'] !== null ? $this->linkTo($read['caller'], $page) : 'nivel superior') . ' · ' . self::code($read['at']) . ' · ' . self::code($read['method']) . ' · ' . $read['precision'];
        }
        if ($indexes === [] && $annotated === []) {
            $out[] = '- Nadie, que se vea.';
        }
        $out[] = '';
        return $out;
    }

    /**
     * Un valor de una columna como texto: la cadena tal cual (la vacía, `''`: un `código` vacío no se ve); lo demás, en JSON.
     *
     * @param mixed $value
     * @return string
     */
    private static function valueText(mixed $value): string
    {
        if ($value === '') {
            return "''";
        }
        return is_string($value) ? self::short($value) : (string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * Un nodo del árbol y, si no se desarrolló antes y queda profundidad, sus llamadas exactas y anotadas por destino.
     *
     * @param string $id
     * @param string[]|null $lines Dónde se llama, desde el padre.
     * @param int $depth
     * @param string $page
     * @param array<string,bool> $expanded
     * @param array<int,array<string,mixed>> $byName
     * @param array<int,array<string,mixed>> $dynamic
     * @return string[]
     */
    private function tree(string $id, ?array $lines, int $depth, string $page, array &$expanded, array &$byName, array &$dynamic): array
    {
        $indent = str_repeat('  ', $depth);
        $symbol = $this->graph->symbol($id) ?? [];
        $label = $this->linkTo($id, $page) . ' · ' . ($lines !== null ? self::places($lines) : self::code((string) ($symbol['file'] ?? '') . ':' . ($symbol['line'] ?? '')));
        if (isset($expanded[$id])) {
            return ["{$indent}- {$label} (desarrollado más arriba)"];
        }
        $children = [];
        $annotated = [];
        foreach ($this->outgoing($id) as $edge) {
            if (in_array($edge['precision'], [CallGraph::EXACT, CallGraph::ANNOTATED], true)) {
                foreach (self::targetsOf($edge) as $to) {
                    if ($this->graph->symbol($to) !== null) {
                        $children[$to][] = (string) $edge['at'];
                        $annotated[$to][(string) $edge['precision']] = true;
                    }
                }
            } elseif ($depth < self::TREE_DEPTH && $edge['precision'] === CallGraph::BY_NAME) {
                $byName[] = $edge;
            } elseif ($depth < self::TREE_DEPTH && $edge['precision'] === CallGraph::DYNAMIC) {
                $dynamic[] = $edge;
            }
        }
        if ($depth >= self::TREE_DEPTH) {
            return ["{$indent}- {$label}" . ($children !== [] ? ' (sigue: ' . count($children) . ' destino(s) más)' : '')];
        }
        $expanded[$id] = true;
        $out = ["{$indent}- {$label}"];
        foreach ($children as $to => $at) {
            $child = $this->tree((string) $to, array_values(array_unique($at)), $depth + 1, $page, $expanded, $byName, $dynamic);
            if (isset($annotated[$to][CallGraph::ANNOTATED])) {
                //La marca va en la línea del nodo, antes de «(desarrollado…)» o «(sigue…)».
                $child[0] = preg_replace('/^(\s*- .*? · `[^`]*`(?:, `[^`]*`)*)/u', '$1 ' . (isset($annotated[$to][CallGraph::EXACT]) ? '(exacta y anotada)' : '(anotada)'), $child[0], 1) ?? $child[0];
            }
            array_push($out, ...$child);
        }
        return $out;
    }

    /**
     * Los sitios `archivo:línea` agrupados por archivo: `archivo:12,40`.
     *
     * @param string[] $places
     * @return string
     */
    private static function places(array $places): string
    {
        $byFile = [];
        foreach ($places as $place) {
            $colon = strrpos($place, ':');
            $file = $colon !== false ? substr($place, 0, $colon) : $place;
            $byFile[$file][] = $colon !== false ? substr($place, $colon + 1) : '';
        }
        return implode(', ', array_map(fn(string $file, array $lines): string => self::code($file . ':' . implode(',', $lines)), array_keys($byFile), $byFile));
    }

    /**
     * @return string
     */
    private function routesIndex(): string
    {
        $out = ['# Rutas', '', count($this->routes) . ' ruta(s) registradas. Cada una con quién entra, el método que la atiende y su árbol de llamadas.', ''];
        $out[] = '| Ruta | Método | Patrón | Sesión |';
        $out[] = '| :-- | :-- | :-- | :-- |';
        foreach ($this->routes as $name => $route) {
            $out[] = '| ' . self::cell(self::link(self::code($name), self::relative(self::ROUTES_INDEX, self::routePage($name)))) . ' | ' . self::cell(self::code($route['method'])) . ' | ' . self::cell(self::code($route['pattern'])) . ' | ' . ($route['requireLogin'] ? 'sí' : 'no') . ' |';
        }
        return implode("\n", $out) . "\n";
    }

    /**
     * @param string[] $types
     * @return string
     */
    private function readme(array $types): string
    {
        $out = ['# Mapa del código', '', 'Generado de src/app por `bin/cli atlas --md` (ADR 0091). No se edita: se regenera.', ''];
        $out[] = '## Cobertura';
        $out[] = '';
        foreach ($this->statusLines as $line) {
            $out[] = '- ' . self::prose($line);
        }
        $coverage = $this->graph->coverage();
        $out[] = '- Páginas: ' . count($types) . ' tipo(s), ' . count($this->filePages) . ' archivo(s) con código fuera de los tipos, ' . count($this->routes) . ' ruta(s), ' . count($this->options) . ' opción(es), ' . count($this->modules) . ' interruptor(es) de módulo.';
        $out[] = '- Llamadas en el grafo: ' . $coverage['calls']['total'] . '.';
        if ($this->sinks !== null) {
            $writes = $this->sinks->coverage();
            $out[] = '- Escrituras: ' . $writes['total'] . ' sumidero(s) (' . implode(' · ', array_map(fn(string $precision, int $count): string => "{$precision} {$count}", array_keys($writes['byPrecision']), $writes['byPrecision'])) . '), ' . $writes['unseen'] . ' posible(s) sin ver.';
        }
        $out[] = '';
        $out[] = '## Rutas';
        $out[] = '';
        $out[] = '- ' . self::link('Todas las rutas', self::ROUTES_INDEX);
        $out[] = '';
        if ($this->texts !== null) {
            $out[] = '## Textos de la interfaz';
            $out[] = '';
            $out[] = '- ' . self::link('Los grupos de textos', self::TEXTS_INDEX) . ': ' . count($this->textMapsOf()['groups']) . ' grupo(s), con quién pide cada clave, su traducción por idioma, las huérfanas y las sin traducir.';
            $out[] = '';
        }
        if ($this->events !== null) {
            $out[] = '## Eventos';
            $out[] = '';
            $out[] = '- ' . self::link('Los eventos', self::EVENTS_INDEX) . ': ' . count((array) ($this->events['pairs'] ?? [])) . ' par(es) contexto:evento, con quién los emite y quién los escucha, la cola y las tareas programadas.';
            $out[] = '';
        }
        if ($this->assets !== null) {
            $out[] = '## Activos';
            $out[] = '';
            $out[] = '- ' . self::link('Los activos', self::ASSETS_INDEX) . ': ' . count((array) ($this->assets['sites'] ?? [])) . ' sitio(s) que cargan hojas de estilo, scripts o librerías, con lo que nombra cada uno y si existe.';
            $out[] = '';
        }
        if ($this->manual !== null && $this->manual !== []) {
            $out[] = '## Manual';
            $out[] = '';
            $out[] = '- ' . self::link('El manual del código', self::MANUAL_DIR . '/README.md') . '.';
            $out[] = '';
        }
        if ($this->views !== null) {
            $out[] = '## Vistas';
            $out[] = '';
            $out[] = '- ' . self::link('Las vistas', self::VIEWS_INDEX) . ': ' . count((array) $this->views['views']) . ' vista(s), con quién pinta cada una, con qué datos, sus parciales y el grupo de sus textos.';
            $out[] = '';
        }
        if ($this->tables !== null) {
            $tables = $this->tables->tables();
            ksort($tables);
            $out[] = '## Tablas';
            $out[] = '';
            $out[] = count($tables) . ' tabla(s): las de los mappers y las que solo están en el esquema.';
            $out[] = '';
            foreach ($tables as $table => $info) {
                $mappers = (array) ($info['mappers'] ?? []);
                $out[] = '- ' . self::link(self::code((string) $table), self::tablePage((string) $table)) . ' · ' . ($mappers !== [] ? count($mappers) . ' mapper(s)' : 'solo en el esquema') . (empty($info['inSchema']) ? ' · no está en el esquema' : '');
            }
            $out[] = '';
        }
        if ($this->options !== []) {
            $out[] = '## Opciones de configuración';
            $out[] = '';
            $out[] = count($this->options) . ' opción(es): las que alguien declara, lee o escribe por su nombre. Ninguna página enseña un valor.';
            $out[] = '';
            foreach ($this->options as $name => $option) {
                $reads = is_array($option['reads'] ?? null) ? (int) ($option['reads']['total'] ?? 0) : 0;
                $out[] = '- ' . self::link(self::code((string) $name), self::optionPage((string) $name)) . ' · ' . $reads . ' lectura(s)' . (!empty($option['secret']) ? ' · secreta' : '') . (($option['declared'] ?? null) === null ? ' · sin declarar' : '');
            }
            $out[] = '';
        }
        if ($this->modules !== []) {
            $out[] = '## Interruptores de módulo';
            $out[] = '';
            $out[] = count($this->modules) . ' interruptor(es): qué apaga cada uno.';
            $out[] = '';
            foreach ($this->modules as $key => $module) {
                $out[] = '- ' . self::link(self::code((string) $key), self::modulePage((string) $key)) . ' · ' . (int) ($module['sites']['total'] ?? 0) . ' sitio(s) · ' . (int) ($module['routes']['total'] ?? 0) . ' ruta(s)' . (($module['enabled'] ?? null) === false ? ' · apagado' : '');
            }
            $out[] = '';
        }
        $modules = [];
        foreach ($types as $type) {
            $symbol = $this->graph->symbol($type) ?? [];
            $modules[self::moduleKey((string) ($symbol['file'] ?? ''))]['types'][] = $type;
        }
        foreach (array_keys($this->filePages) as $file) {
            $modules[self::moduleKey($file)]['files'][] = $file;
        }
        ksort($modules);
        $out[] = '## Módulos';
        $out[] = '';
        foreach ($modules as $key => $module) {
            $out[] = '### ' . self::prose(mb_substr((string) $key, 2));
            $out[] = '';
            $typesOf = $module['types'] ?? [];
            sort($typesOf);
            foreach ($typesOf as $type) {
                $symbol = $this->graph->symbol($type) ?? [];
                $out[] = '- ' . self::link(self::code($type), (string) $this->pageOf($type)) . ' · ' . strtolower(self::KIND_LABELS[(string) ($symbol['kind'] ?? '')] ?? '') . ((string) ($symbol['summary'] ?? '') !== '' ? ' — ' . self::prose((string) $symbol['summary']) : '');
            }
            foreach ($module['files'] ?? [] as $file) {
                $out[] = '- ' . self::link('Archivo ' . self::code($file), self::filePage($file));
            }
            $out[] = '';
        }
        return implode("\n", $out) . "\n";
    }

    //──── Vistas (R6a) ─────────────────────────────────────────────────────────────────────────────

    /**
     * Los sitios que pintan, por el símbolo que los contiene (o su archivo, para el nivel superior).
     *
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function viewSitesOf(): array
    {
        if ($this->viewSitesBySymbol === null) {
            $this->viewSitesBySymbol = [];
            foreach ((array) ($this->views['sites'] ?? []) as $site) {
                $symbol = (string) $site['symbol'];
                $this->viewSitesBySymbol[$this->graph->canonicalId($symbol) ?? $symbol][] = $site;
            }
        }
        return $this->viewSitesBySymbol;
    }

    /**
     * «Pinta» de unos símbolos: cada sitio con la vista enlazada (o lo escrito y por qué no se resuelve), su línea, su
     * familia y su precisión. Vacío si no pintan nada.
     *
     * @param string[] $ids
     * @param string $page
     * @param string $heading
     * @param string|null $note
     * @return string[]
     */
    private function paintLines(array $ids, string $page, string $heading, ?string $note = null): array
    {
        if ($this->views === null) {
            return [];
        }
        $sites = [];
        foreach (array_unique($ids) as $id) {
            array_push($sites, ...($this->viewSitesOf()[$id] ?? []));
        }
        if ($sites === []) {
            return [];
        }
        $out = [$heading . ' (' . count($sites) . ')', ''];
        if ($note !== null) {
            $out[] = $note;
            $out[] = '';
        }
        foreach ($sites as $site) {
            $out[] = '- ' . $this->viewSiteTarget($site, $page) . ' · ' . self::code($site['file'] . ':' . $site['line']) . ' · ' . $site['family'] . ' · ' . $site['precision'];
        }
        $out[] = '';
        return $out;
    }

    /**
     * La vista de un sitio enlazada a su página; si no se resuelve, lo escrito y el motivo.
     *
     * @param array<string,mixed> $site
     * @param string $page
     * @return string
     */
    private function viewSiteTarget(array $site, string $page): string
    {
        $resolved = $site['resolved'] ?? null;
        if (is_string($resolved) && isset($this->views['views'][$resolved])) {
            return self::link(self::code($resolved), self::relative($page, self::viewPage($resolved)));
        }
        return self::code(self::short((string) ($site['name'] ?? '?'))) . ' — ' . self::prose((string) ($site['reason'] ?? ($resolved !== null ? 'no existe: ' . $resolved : 'no se resuelve')));
    }

    /**
     * La página de una vista: quién la pinta, con qué datos, qué usa sin atar, sus @var, sus parciales, el grupo de sus
     * textos y lo no visto, como view del MCP (Atlas::viewExplain()). Nunca su cuerpo; los valores, escapados.
     *
     * @param string $file
     * @return string
     */
    private function viewContent(string $file): string
    {
        $page = self::viewPage($file);
        $view = Atlas::viewExplain((array) $this->views, $file, (array) ($this->texts['requests'] ?? []));
        $out = ['# Vista ' . self::code($file), ''];
        $out[] = '- Módulo: ' . self::module($file);
        $out[] = '- Tipo: ' . self::prose((string) ($view['kind'] ?? ''));
        if (isset($this->filePages[$file])) {
            $out[] = '- Su código de nivel superior: ' . self::link('archivo ' . self::code($file), self::relative($page, self::filePage($file)));
        }
        $out[] = '';
        $renderedBy = (array) $view['renderedBy'];
        $out[] = '## Quién la pinta (' . (int) $renderedBy['total'] . ')';
        $out[] = '';
        foreach ((array) $renderedBy['items'] as $site) {
            $symbol = (string) $site['symbol'];
            $who = $this->graph->symbol($symbol) !== null ? $this->linkTo($symbol, $page) : (isset($this->views['views'][$symbol]) ? self::link(self::code($symbol), self::relative($page, self::viewPage($symbol))) : self::code($symbol));
            $out[] = '- ' . $who . ' · ' . self::code((string) $site['at']) . ' · ' . $site['family'] . ' · ' . $site['precision'] . (isset($site['written']) ? ' · ' . self::code(self::short((string) $site['written'])) : '') . (isset($site['alternative']) ? ' — ' . self::prose((string) $site['alternative']) : '');
        }
        array_push($out, ...self::truncatedLine($renderedBy));
        if ($renderedBy['items'] === []) {
            $out[] = '- Nadie de forma visible.';
        }
        $out[] = '';
        $data = (array) $view['data'];
        $out[] = '## Con qué datos (' . (int) $data['total'] . ')';
        $out[] = '';
        $out[] = 'El valor solo si es un literal o una constante resuelta y no es un secreto.';
        $out[] = '';
        if ($data['items'] !== []) {
            $out[] = '| Variable | Origen | Dónde | Valor |';
            $out[] = '| :-- | :-- | :-- | :-- |';
            foreach ((array) $data['items'] as $item) {
                $value = array_key_exists('value', $item) ? self::code(self::valueText($item['value'])) : '';
                $notes = array_filter([!empty($item['overridden']) ? 'la pisa una global' : null, !empty($item['conditional']) ? 'condicional' : null]);
                $out[] = '| ' . self::cell(self::code((string) $item['variable'])) . ' | ' . self::cell(self::prose((string) ($item['from'] ?? '')) . ($notes !== [] ? ' (' . implode(', ', $notes) . ')' : '')) . ' | ' . self::cell(self::code((string) ($item['at'] ?? ''))) . ' | ' . self::cell($value) . ' |';
            }
        }
        array_push($out, ...self::truncatedLine($data));
        $out[] = '';
        $out[] = '## Variables que usa sin atar (' . count((array) $view['unbound']) . ')';
        $out[] = '';
        foreach ((array) $view['unbound'] as $variable) {
            $out[] = '- ' . self::code((string) $variable);
        }
        if ($view['unbound'] === []) {
            $out[] = '- Ninguna: todo lo que usa lo da quien la pinta, o lo asigna ella.';
        }
        $out[] = '';
        if ($view['docVars'] !== []) {
            $out[] = '## Tipos que declara (@var)';
            $out[] = '';
            foreach ((array) $view['docVars'] as $variable => $type) {
                $out[] = '- ' . self::code((string) $variable) . ': ' . self::code((string) $type);
            }
            $out[] = '';
        }
        $partials = (array) $view['partials'];
        $out[] = '## Parciales e include (' . (int) $partials['total'] . ')';
        $out[] = '';
        foreach ((array) $partials['items'] as $partial) {
            $out[] = '- ' . $this->viewSiteTarget(['resolved' => $partial['resolved'] ?? null, 'name' => $partial['written'] ?? '?', 'reason' => $partial['reason'] ?? null], $page) . ' · ' . self::code((string) $partial['at']) . ' · ' . $partial['family'] . ' · ' . $partial['precision'];
        }
        array_push($out, ...self::truncatedLine($partials));
        if ($partials['items'] === []) {
            $out[] = '- Ninguno.';
        }
        $out[] = '';
        $texts = (array) $view['texts'];
        if ($texts['byGroup'] !== [] || (int) $texts['dynamic']['total'] > 0) {
            $out[] = '## Textos';
            $out[] = '';
            foreach ((array) $texts['byGroup'] as $group => $keys) {
                $out[] = '- ' . $this->textLink((string) $group, $page) . ' (' . (int) $keys['total'] . '): ' . implode('; ', array_map(fn(array $key): string => self::code(self::short((string) ($key['key'] ?? '?'))) . ' · ' . $key['line'] . ($key['precision'] === TextIndex::VIEW ? ' (por vista)' : ''), (array) $keys['items'])) . (!empty($keys['truncated']) ? '; …' : '');
            }
            foreach ((array) $texts['dynamic']['items'] as $item) {
                $out[] = '- Sin grupo resuelto · línea ' . $item['line'] . (is_string($item['key'] ?? null) ? ' · ' . self::code(self::short($item['key'])) : '') . ' · ' . $item['precision'] . (is_string($item['reason'] ?? null) ? ' — ' . self::prose($item['reason']) : '');
            }
            array_push($out, ...self::truncatedLine((array) $texts['dynamic']));
            $out[] = '';
        }
        $out[] = '## Lo no visto';
        $out[] = '';
        foreach ((array) $view['notSeen'] as $item) {
            $out[] = '- ' . self::prose((string) $item);
        }
        $out[] = '- El cuerpo de la vista no se copia aquí; lo que llegue por un sitio dinámico (sin resolver) no sale entre quienes la pintan.';
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    /**
     * @return string
     */
    private function viewsIndex(): string
    {
        $views = (array) ($this->views['views'] ?? []);
        $out = ['# Vistas', '', count($views) . ' vista(s): las de app/view, las de las carpetas Views/ y lo que algún sitio pinta. Cada una con quién la pinta, con qué datos y sus parciales.', ''];
        $out[] = '| Vista | Tipo | La pintan | Usa sin atar |';
        $out[] = '| :-- | :-- | --: | --: |';
        foreach ($views as $file => $view) {
            $bound = array_map('strval', array_keys((array) ($this->views['bound'][$file] ?? [])));
            $unbound = count(array_diff(array_map('strval', (array) ($view['uses'] ?? [])), $bound));
            $out[] = '| ' . self::cell(self::link(self::code((string) $file), self::viewPage((string) $file))) . ' | ' . self::cell(self::prose((string) ($view['kind'] ?? ''))) . ' | ' . count(array_unique((array) ($view['renderedBy'] ?? []))) . ' | ' . $unbound . ' |';
        }
        return implode("\n", $out) . "\n";
    }

    //──── Eventos y activos (R6b) ──────────────────────────────────────────────────────────────────

    /**
     * La página de un par contexto:evento.
     *
     * @param string $pair
     * @return string
     */
    public static function eventPage(string $pair): string
    {
        return 'events/' . self::encodeSegment($pair) . '.md';
    }

    /**
     * Los emisores de evento por el símbolo que los contiene (o su archivo, para el nivel superior).
     *
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function emittersOf(): array
    {
        if ($this->emittersBySymbol === null) {
            $this->emittersBySymbol = [];
            foreach ((array) ($this->events['emitters'] ?? []) as $site) {
                if (!is_array($site) || !empty($site['outside'])) {
                    continue;
                }
                $symbol = (string) ($site['symbol'] ?? $site['file'] ?? '');
                $this->emittersBySymbol[$this->graph->canonicalId($symbol) ?? $symbol][] = $site;
            }
        }
        return $this->emittersBySymbol;
    }

    /**
     * Los activos por el símbolo que los carga (o su archivo, para el nivel superior).
     *
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function assetsOf(): array
    {
        if ($this->assetsBySymbol === null) {
            $this->assetsBySymbol = [];
            foreach ((array) ($this->assets['sites'] ?? []) as $site) {
                if (!is_array($site)) {
                    continue;
                }
                $symbol = (string) ($site['symbol'] ?? $site['file'] ?? '');
                $this->assetsBySymbol[$this->graph->canonicalId($symbol) ?? $symbol][] = $site;
            }
        }
        return $this->assetsBySymbol;
    }

    /**
     * «Carga» de unos símbolos: cada activo con su función, su modo (acumula, reemplaza o importa), lo que nombra y si
     * existe. Vacío si no cargan nada.
     *
     * @param string[] $ids
     * @param string $page
     * @param string $heading
     * @param string|null $note
     * @return string[]
     */
    private function assetLines(array $ids, string $page, string $heading, ?string $note = null): array
    {
        if ($this->assets === null) {
            return [];
        }
        $sites = [];
        foreach (array_unique($ids) as $id) {
            array_push($sites, ...($this->assetsOf()[$id] ?? []));
        }
        if ($sites === []) {
            return [];
        }
        $out = [$heading . ' (' . count($sites) . ')', ''];
        if ($note !== null) {
            $out[] = $note;
            $out[] = '';
        }
        foreach ($sites as $site) {
            $out[] = '- ' . $this->assetTarget($site) . ' · ' . self::code(($site['file'] ?? '') . ':' . ($site['line'] ?? '')) . ' · ' . self::prose((string) ($site['function'] ?? '')) . ' · ' . self::prose((string) ($site['mode'] ?? '')) . ' · ' . self::prose((string) ($site['precision'] ?? ''));
        }
        $out[] = '';
        return $out;
    }

    /**
     * Lo que nombra un activo: lo resuelto (y si no existe) o lo escrito y por qué no se resuelve.
     *
     * @param array<string,mixed> $site
     * @return string
     */
    private function assetTarget(array $site): string
    {
        $resolved = $site['resolved'] ?? null;
        if (is_string($resolved) && $resolved !== '') {
            return self::code(AtlasSecrets::url($resolved)) . (($site['exists'] ?? null) === false ? ' — no existe' : '');
        }
        return self::code(self::short(AtlasSecrets::url((string) ($site['written'] ?? '?')))) . ' — ' . self::prose(AtlasSecrets::hideValues((string) ($site['reason'] ?? 'no se resuelve')));
    }

    /**
     * «Dispara» de unos símbolos: cada emisor con sus pares enlazados a su página. Vacío si no emiten nada.
     *
     * @param string[] $ids
     * @param string $page
     * @param string $heading
     * @param string|null $note
     * @return string[]
     */
    private function emitLines(array $ids, string $page, string $heading, ?string $note = null): array
    {
        if ($this->events === null) {
            return [];
        }
        $sites = [];
        foreach (array_unique($ids) as $id) {
            array_push($sites, ...($this->emittersOf()[$id] ?? []));
        }
        if ($sites === []) {
            return [];
        }
        $out = [$heading . ' (' . count($sites) . ')', ''];
        if ($note !== null) {
            $out[] = $note;
            $out[] = '';
        }
        foreach ($sites as $site) {
            $pairs = [];
            foreach ((array) ($site['pairs'] ?? []) as $pair) {
                $pairs[] = self::link(self::code((string) $pair), self::relative($page, self::eventPage((string) $pair)));
            }
            if ($pairs === [] && ($site['precision'] ?? null) === EventIndex::BY_CLASS) {
                $pairs[] = self::code((string) ($site['event'] ?? '?')) . ' — ' . self::link('por clase: el par depende del receptor', self::relative($page, self::EVENTS_INDEX));
            }
            $out[] = '- ' . ($pairs !== [] ? implode(', ', $pairs) : self::code((string) ($site['event'] ?? '?')) . ' — ' . self::prose(AtlasSecrets::hideValues((string) ($site['reason'] ?? 'sin par')))) . ' · ' . self::code((string) ($site['at'] ?? '')) . ' · ' . self::prose((string) ($site['kind'] ?? '')) . ' · ' . self::prose((string) ($site['precision'] ?? ''));
        }
        $out[] = '';
        return $out;
    }

    /**
     * Un sitio de evento enlazado: su símbolo (si el índice lo tiene) y su archivo:línea.
     *
     * @param array<string,mixed> $site
     * @param string $page
     * @return string
     */
    private function eventSiteLine(array $site, string $page): string
    {
        $symbol = (string) ($site['symbol'] ?? '');
        $who = $symbol !== '' && $this->graph->symbol($symbol) !== null ? $this->linkTo($symbol, $page) : self::code($symbol !== '' ? $symbol : '?');
        return '- ' . $who . ' · ' . self::code((string) ($site['at'] ?? '')) . (!empty($site['outside']) ? ' · fuera del universo' : '') . (isset($site['precision']) ? ' · ' . self::prose((string) $site['precision']) : '');
    }

    /**
     * La página de un par contexto:evento: quién lo emite (también por clase, con sus llamadas a save o update) y quién
     * lo escucha.
     *
     * @param string $pair
     * @return string
     */
    private function eventContent(string $pair): string
    {
        $page = self::eventPage($pair);
        $info = (array) ($this->events['pairs'][$pair] ?? []);
        $out = ['# ' . self::code($pair), '', self::link('Eventos', self::relative($page, self::EVENTS_INDEX)), ''];
        $emitters = (array) ($info['emitters'] ?? []);
        $listeners = (array) ($info['listeners'] ?? []);
        $out[] = '## Lo emiten (' . count($emitters) . ')';
        $out[] = '';
        foreach ($emitters as $site) {
            if (!is_array($site)) {
                continue;
            }
            $out[] = $this->eventSiteLine($site, $page);
            foreach ((array) ($site['calls'] ?? []) as $call) {
                if (is_array($call)) {
                    $out[] = '  - por ' . self::code((string) ($call['symbol'] ?? '')) . ' · ' . self::code((string) ($call['at'] ?? ''));
                }
            }
        }
        if ($emitters === []) {
            $out[] = '- Nadie lo emite en el código leído.';
        }
        $out[] = '';
        $out[] = '## Lo escuchan (' . count($listeners) . ')';
        $out[] = '';
        foreach ($listeners as $site) {
            if (is_array($site)) {
                $out[] = $this->eventSiteLine($site, $page);
            }
        }
        if ($listeners === []) {
            $out[] = '- Nadie lo escucha: no pasa nada cuando se emite.';
        }
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    /**
     * @return string
     */
    private function eventsIndex(): string
    {
        $pairs = (array) ($this->events['pairs'] ?? []);
        ksort($pairs, \SORT_STRING);
        $out = ['# Eventos', '', count($pairs) . ' par(es) contexto:evento del despachador, con quién los emite y quién los escucha; la cola y las tareas programadas, abajo.', ''];
        $out[] = '| Par | Lo emiten | Lo escuchan |';
        $out[] = '| :-- | --: | --: |';
        foreach ($pairs as $pair => $info) {
            $out[] = '| ' . self::cell(self::link(self::code((string) $pair), self::eventPage((string) $pair))) . ' | ' . count((array) ($info['emitters'] ?? [])) . ' | ' . count((array) ($info['listeners'] ?? [])) . ' |';
        }
        $out[] = '';
        $out[] = '## La cola';
        $out[] = '';
        foreach ((array) ($this->events['queues'] ?? []) as $name => $queue) {
            $out[] = '- ' . self::code((string) $name) . ': ' . count((array) ($queue['emitters'] ?? [])) . ' emisor(es), ' . count((array) ($queue['handlers'] ?? [])) . ' manejador(es).';
        }
        $out[] = '';
        $out[] = '## Las tareas programadas';
        $out[] = '';
        foreach ((array) ($this->events['cronjobs'] ?? []) as $name => $sites) {
            $at = [];
            foreach ((array) $sites as $site) {
                if (is_array($site)) {
                    $at[] = self::code((string) ($site['at'] ?? ''));
                }
            }
            $out[] = '- ' . self::prose((string) $name) . ($at !== [] ? ' · ' . implode(', ', $at) : '');
        }
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    /**
     * @return string
     */
    private function assetsIndex(): string
    {
        $sites = (array) ($this->assets['sites'] ?? []);
        $out = ['# Activos', '', count($sites) . ' sitio(s) que cargan hojas de estilo, scripts o librerías: acumula (add_global_asset), reemplaza (set_custom_assets) o importa (import_*), con lo que nombran y si existe.', ''];
        $out[] = '| Sitio | Función | Modo | Nombra | Precisión |';
        $out[] = '| :-- | :-- | :-- | :-- | :-- |';
        foreach ($sites as $site) {
            if (!is_array($site)) {
                continue;
            }
            $symbol = (string) ($site['symbol'] ?? '');
            $who = $symbol !== '' && $this->graph->symbol($symbol) !== null ? $this->linkTo($symbol, self::ASSETS_INDEX) : self::code(($site['file'] ?? '') . ':' . ($site['line'] ?? ''));
            $out[] = '| ' . self::cell($who) . ' | ' . self::cell(self::prose((string) ($site['function'] ?? ''))) . ' | ' . self::cell(self::prose((string) ($site['mode'] ?? ''))) . ' | ' . self::cell($this->assetTarget($site)) . ' | ' . self::cell(self::prose((string) ($site['precision'] ?? ''))) . ' |';
        }
        $out[] = '';
        $out[] = '## Las librerías';
        $out[] = '';
        foreach ((array) ($this->assets['libraries'] ?? []) as $name => $library) {
            $out[] = '- ' . self::code((string) $name);
        }
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    //──── Textos (R5) ──────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string,mixed>
     */
    private function textMapsOf(): array
    {
        if ($this->textMaps === null) {
            $this->textMaps = $this->texts !== null ? Atlas::textMaps($this->texts) : ['groups' => []];
        }
        return $this->textMaps;
    }

    /**
     * Las peticiones de texto de PHP por el símbolo que las contiene (o su archivo, para el nivel superior).
     *
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function textRequestsOf(): array
    {
        if ($this->textRequestsBySymbol === null) {
            $this->textRequestsBySymbol = [];
            foreach ((array) ($this->texts['requests']['requests'] ?? []) as $request) {
                $symbol = (string) $request['symbol'];
                $this->textRequestsBySymbol[$this->graph->canonicalId($symbol) ?? $symbol][] = $request;
            }
        }
        return $this->textRequestsBySymbol;
    }

    /**
     * «Pide textos» de unos símbolos: por grupo enlazado a su página, las claves con su línea; las de grupo dinámico,
     * aparte. Vacío si no piden ninguno.
     *
     * @param string[] $ids
     * @param string $page
     * @param string $heading
     * @param string|null $note
     * @return string[]
     */
    private function textRequestLines(array $ids, string $page, string $heading, ?string $note = null): array
    {
        if ($this->texts === null) {
            return [];
        }
        $byGroup = [];
        $dynamic = [];
        $count = 0;
        foreach (array_unique($ids) as $id) {
            foreach ($this->textRequestsOf()[$id] ?? [] as $request) {
                $count++;
                if (is_string($request['group'])) {
                    //«por vista»: la piden todos los grupos que dan quienes pintan la vista.
                    foreach (array_unique(array_map('strval', (array) ($request['groups'] ?? [$request['group']]))) as $group) {
                        $byGroup[$group][] = $request;
                    }
                } else {
                    $dynamic[] = $request;
                }
            }
        }
        if ($count === 0) {
            return [];
        }
        ksort($byGroup, \SORT_STRING);
        $out = [$heading . ' (' . $count . ')', ''];
        if ($note !== null) {
            $out[] = $note;
            $out[] = '';
        }
        foreach ($byGroup as $group => $requests) {
            $keys = [];
            foreach ($requests as $request) {
                $keys[] = (is_string($request['key']) ? self::code(self::short($request['key'])) : (!empty($request['whole']) ? 'el grupo entero' : 'clave dinámica')) . ' · ' . $request['line'];
            }
            $out[] = '- ' . $this->textLink((string) $group, $page) . ': ' . implode('; ', array_unique($keys));
        }
        if ($dynamic !== []) {
            $out[] = '- Con grupo dinámico (' . count($dynamic) . '): ' . implode('; ', array_unique(array_map(fn(array $request): string => (is_string($request['key']) ? self::code(self::short($request['key'])) : '?') . ' · ' . $request['line'], $dynamic))) . ' — ' . self::prose((string) ($dynamic[0]['reason'] ?? ''));
        }
        $out[] = '';
        return $out;
    }

    /**
     * El símbolo y lo que alcanza por aristas exactas o anotadas hasta $depth saltos (con las de sus closures).
     *
     * @param string $id
     * @param int $depth
     * @return string[]
     */
    private function reachable(string $id, int $depth): array
    {
        $seen = [$id => true];
        $level = [$id];
        for ($i = 0; $i < $depth && $level !== []; $i++) {
            $next = [];
            foreach ($level as $one) {
                foreach ($this->outgoing($one) as $edge) {
                    if (!in_array($edge['precision'], [CallGraph::EXACT, CallGraph::ANNOTATED], true)) {
                        continue;
                    }
                    foreach (self::targetsOf($edge) as $to) {
                        if (!isset($seen[$to]) && $this->graph->symbol($to) !== null) {
                            $seen[$to] = true;
                            $next[] = $to;
                        }
                    }
                }
            }
            $level = $next;
        }
        return array_map('strval', array_keys($seen));
    }

    /**
     * Un grupo de textos enlazado a su página si la tiene; si no, dicho sin enlace.
     *
     * @param string $group
     * @param string $page
     * @return string
     */
    private function textLink(string $group, string $page): string
    {
        return in_array($group, $this->textMapsOf()['groups'], true) ? self::link(self::code($group), self::relative($page, self::textPage($group))) : self::code($group);
    }

    /**
     * Un sitio que pide un texto: el símbolo de PHP enlazado, o el archivo:línea del JS.
     *
     * @param array<string,mixed> $request
     * @param string $page
     * @param bool $js
     * @return string
     */
    private function textRequester(array $request, string $page, bool $js): string
    {
        if ($js) {
            return self::code((string) $request['at']) . ' (JS)';
        }
        $symbol = (string) $request['symbol'];
        return ($this->graph->symbol($symbol) !== null ? $this->linkTo($symbol, $page) : self::code($symbol)) . ' · ' . self::code((string) $request['at']);
    }

    /**
     * La página de un grupo de textos: cada clave con quién la pide, su texto por idioma (el que resuelve __()) y su
     * estado; las huérfanas y las sin traducir, aparte. Los textos van escapados: un diccionario puede llevar HTML.
     *
     * @param string $group
     * @return string
     */
    private function textGroupContent(string $group): string
    {
        $page = self::textPage($group);
        $maps = $this->textMapsOf();
        $sources = (array) $this->texts;
        $langs = array_map('strval', (array) ($sources['allowed'] ?? []));
        $explained = [];
        foreach (Atlas::textKeysOf($maps, $group) as [$pairGroup, $pairKey]) {
            $explained[$pairKey] = Atlas::textExplain($maps, $sources, $pairGroup, $pairKey);
        }
        $statuses = array_count_values(array_column($explained, 'status'));
        ksort($statuses);
        $out = ['# Grupo de textos ' . self::code($group), ''];
        $out[] = '- Claves: ' . count($explained) . ($statuses !== [] ? ' (' . implode(' · ', array_map(fn(int|string $status, int $count): string => "{$status} {$count}", array_keys($statuses), $statuses)) . ')' : '');
        $files = [];
        foreach ($maps['php'][$group] ?? [] as $entries) {
            foreach ($entries as $entry) {
                $files[$entry['file']][$entry['source'] . ', ' . $entry['lang']] = true;
            }
        }
        foreach ($maps['js'][$group] ?? [] as $entries) {
            foreach ($entries as $entry) {
                $files[$entry['file']]['JS ' . $entry['form'] . ', ' . $entry['lang']] = true;
            }
        }
        ksort($files);
        foreach ($files as $file => $kinds) {
            $out[] = '- Diccionario: ' . self::code((string) $file) . ' (' . implode('; ', array_keys($kinds)) . ')';
        }
        foreach ($maps['serverGroups'][$group] ?? [] as $site) {
            $out[] = '- El JS pide el grupo al servidor en ' . self::code($site['file'] . ':' . $site['line']);
        }
        foreach ($maps['phpWhole'][$group] ?? [] as $request) {
            $out[] = '- Pide el grupo entero: ' . $this->textRequester(['symbol' => $request['symbol'], 'at' => $request['file'] . ':' . $request['line']], $page, false);
        }
        $out[] = '- Para cambiar un texto en un proyecto: ' . self::code(Dictionaries::PROJECT_DIR . '/<idioma>/' . $group . '.php') . ' (gana sobre el framework y los módulos; lo pisan la dinámica y un inyector en petición).';
        $out[] = '';
        $out[] = '## Claves';
        $out[] = '';
        $out[] = 'El texto de cada idioma es el que resuelve `__()` (el idioma, después «default», después la clave); «—» es que cae a la clave.';
        $out[] = '';
        $out[] = '| Clave | Quién la pide | ' . implode(' | ', array_map(fn(string $lang): string => self::cell($lang), $langs)) . ' | Estado |';
        $out[] = '| :-- | :-- | ' . implode(' | ', array_fill(0, count($langs), ':--')) . ' | :-- |';
        $orphans = [];
        $untranslated = [];
        foreach ($explained as $key => $view) {
            $requesters = [];
            foreach ((array) $view['requests']['php']['items'] as $request) {
                $requesters[] = $this->textRequester($request, $page, false);
            }
            foreach ((array) $view['requests']['js']['items'] as $request) {
                $requesters[] = $this->textRequester($request, $page, true);
            }
            $total = (int) $view['requests']['php']['total'] + (int) $view['requests']['js']['total'];
            $who = $requesters === [] ? ($view['requests']['wholeGroup'] !== [] ? 'el grupo entero' : 'nadie con su grupo') : implode('<br>', array_slice($requesters, 0, self::TEXT_REQUESTERS_LISTED)) . ($total > self::TEXT_REQUESTERS_LISTED ? '<br>… y ' . ($total - self::TEXT_REQUESTERS_LISTED) . ' más' : '');
            $cells = [];
            foreach ($langs as $lang) {
                $php = $view['resolves'][$lang]['php'] ?? null;
                $js = $view['resolves'][$lang]['js'] ?? null;
                $cells[] = match (true) {
                    is_array($php) && in_array($php['from'], ['idioma', 'default'], true) => self::cell(self::prose(self::short((string) $php['value']))) . ($php['from'] === 'default' ? ' (default)' : ''),
                    is_array($js) && $js['from'] !== 'clave' && $view['entries']['php'] === [] => self::cell(self::prose(self::short((string) $js['value']))) . ' (JS)',
                    default => '—',
                };
            }
            $state = $view['status'];
            foreach (['php' => '', 'js' => ' (JS)'] as $side => $label) {
                if ($view['untranslated'][$side] !== []) {
                    $state .= '; sin traducir' . $label . ': ' . implode(', ', $view['untranslated'][$side]);
                    foreach ($view['untranslated'][$side] as $lang) {
                        $untranslated[$lang . $label][] = $key;
                    }
                }
            }
            if ($view['status'] === 'huérfana') {
                $orphans[] = $key;
            }
            $out[] = '| ' . self::cell(self::code((string) $key)) . ' | ' . self::cell($who) . ' | ' . implode(' | ', $cells) . ' | ' . self::cell($state) . ' |';
        }
        $out[] = '';
        $out[] = '## Huérfanas (' . count($orphans) . ')';
        $out[] = '';
        $out[] = 'Nadie las pide con su grupo y ninguna petición dinámica podría. Las «no se sabe» no van aquí: una vista que recibe $langGroup, o una clave calculada, podría pedirlas.';
        $out[] = '';
        foreach ($orphans as $key) {
            $out[] = '- ' . self::code((string) $key);
        }
        if ($orphans === []) {
            $out[] = '- Ninguna.';
        }
        $out[] = '';
        $out[] = '## Sin traducir';
        $out[] = '';
        ksort($untranslated);
        foreach ($untranslated as $lang => $keys) {
            $out[] = '- ' . self::prose((string) $lang) . ' (' . count($keys) . '): ' . implode(', ', array_map(fn(int|string $key): string => self::code(self::short((string) $key)), $keys));
        }
        if ($untranslated === []) {
            $out[] = '- Nada: cada clave pedida tiene texto en cada idioma, o es el idioma base.';
        }
        $out[] = '';
        $out[] = '## Lo no visto';
        $out[] = '';
        foreach (Atlas::textNotSeen($maps, $sources) as $item) {
            $out[] = '- ' . self::prose($item);
        }
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    /**
     * El índice de los grupos de textos, con sus cuentas.
     *
     * @return string
     */
    private function textsIndex(): string
    {
        $maps = $this->textMapsOf();
        $requests = (array) ($this->texts['requests'] ?? []);
        $coverage = (array) ($requests['coverage'] ?? []);
        $out = ['# Textos de la interfaz', ''];
        $out[] = '- Peticiones de PHP: ' . (int) ($requests['universe'] ?? 0) . ' (' . implode(' · ', array_map(fn(int|string $precision, mixed $count): string => $precision . ' ' . (int) $count, array_keys($coverage), $coverage)) . ').';
        $js = (array) ($this->texts['js'] ?? []);
        $out[] = '- Peticiones del JS: ' . (($js['status'] ?? null) === JsTexts::STATUS_APPLIES ? count((array) $js['requests']) . ', ' . count((array) $js['entries']) . ' entradas de diccionario y ' . count((array) $js['serverGroups']) . ' grupo(s) pedidos al servidor' : self::prose((string) ($js['status'] ?? '') . ': ' . (string) ($js['reason'] ?? ''))) . '.';
        $out[] = '- Entradas de diccionario de PHP: ' . count((array) ($this->texts['dictionaries']['entries'] ?? [])) . '.';
        $out[] = '';
        $out[] = '| Grupo | Claves | Peticiones resueltas |';
        $out[] = '| :-- | --: | --: |';
        foreach ($maps['groups'] as $group) {
            $keys = count(Atlas::textKeysOf($maps, (string) $group));
            $asked = array_sum(array_map('count', $maps['phpRequests'][$group] ?? [])) + array_sum(array_map('count', $maps['jsRequests'][$group] ?? []));
            $out[] = '| ' . self::cell(self::link(self::code((string) $group), self::textPage((string) $group))) . " | {$keys} | {$asked} |";
        }
        $out[] = '';
        $dynamic = array_filter((array) ($requests['requests'] ?? []), fn(array $request): bool => !is_string($request['group']));
        $byFile = array_count_values(array_map(fn(array $request): string => (string) $request['file'], $dynamic));
        arsort($byFile);
        $out[] = '## Con grupo dinámico (' . count($dynamic) . ')';
        $out[] = '';
        $out[] = 'No salen en ningún grupo: casi todas son vistas que reciben $langGroup de quien las pinta (R6 las unirá).';
        $out[] = '';
        foreach (array_slice($byFile, 0, Atlas::RESPONSE_LIMIT, true) as $file => $count) {
            $out[] = '- ' . self::code((string) $file) . ' · ' . $count;
        }
        if (count($byFile) > Atlas::RESPONSE_LIMIT) {
            $out[] = '- … y ' . (count($byFile) - Atlas::RESPONSE_LIMIT) . ' archivo(s) más.';
        }
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    //──── Opciones e interruptores (R4) ────────────────────────────────────────────────────────────

    /**
     * Las lecturas de opciones del índice, una vez: por el símbolo que las contiene y, sin símbolo, por archivo.
     *
     * @return array{symbol:array<string,array<string,int[]>>,file:array<string,array<string,int[]>>}
     */
    private function optionReadsOf(): array
    {
        if ($this->optionReads === null) {
            $bySymbol = [];
            $byFile = [];
            foreach ($this->config !== null ? $this->config->options() : [] as $name => $option) {
                foreach ((array) ($option['reads'] ?? []) as $read) {
                    $read = (array) $read;
                    $line = (int) ($read['line'] ?? 0);
                    if (is_string($read['symbol'] ?? null)) {
                        $bySymbol[$this->graph->canonicalId($read['symbol']) ?? $read['symbol']][(string) $name][] = $line;
                    } else {
                        $byFile[(string) ($read['file'] ?? '')][(string) $name][] = $line;
                    }
                }
            }
            $this->optionReads = ['symbol' => $bySymbol, 'file' => $byFile];
        }
        return $this->optionReads;
    }

    /**
     * «Lee las opciones» de un método, una función o el nivel superior de un archivo: cada opción enlazada a su página.
     * Vacío si no lee ninguna.
     *
     * @param array<string,int[]> $reads opción => líneas
     * @param string $page
     * @param string $heading
     * @param string|null $note
     * @return string[]
     */
    private function optionReadLines(array $reads, string $page, string $heading, ?string $note = null): array
    {
        if ($reads === []) {
            return [];
        }
        ksort($reads, \SORT_STRING);
        $out = [$heading . ' (' . count($reads) . ')', ''];
        if ($note !== null) {
            $out[] = $note;
            $out[] = '';
        }
        foreach ($reads as $name => $lines) {
            $lines = array_values(array_unique($lines));
            sort($lines);
            $out[] = '- ' . $this->optionLink((string) $name, $page) . ' · línea(s) ' . implode(', ', $lines);
        }
        $out[] = '';
        return $out;
    }

    /**
     * Una opción enlazada a su página si la tiene; si no, dicha sin enlace.
     *
     * @param string $name
     * @param string $page
     * @return string
     */
    private function optionLink(string $name, string $page): string
    {
        return isset($this->options[$name]) ? self::link(self::code($name), self::relative($page, self::optionPage($name))) : self::code($name) . ' (sin página)';
    }

    /**
     * Un sitio de una lectura o escritura de opción: el símbolo que lo contiene enlazado, o la página de su archivo.
     *
     * @param array<string,mixed> $site
     * @param string $page
     * @return string
     */
    private function siteLink(array $site, string $page): string
    {
        $file = (string) ($site['file'] ?? '');
        if (is_string($site['symbol'] ?? null)) {
            return $this->linkTo($site['symbol'], $page);
        }
        return isset($this->filePages[$file]) ? self::link('Archivo ' . self::code($file), self::relative($page, self::filePage($file))) : 'Archivo ' . self::code($file);
    }

    /**
     * La página de una opción: lo mismo que config_option (Atlas::configOption()), sin ningún valor.
     *
     * @param string $name
     * @param array<string,mixed> $option
     * @return string
     */
    private function optionContent(string $name, array $option): string
    {
        $page = self::optionPage($name);
        $out = ['# Opción ' . self::code($name), ''];
        $out[] = '- Secreta: ' . (!empty($option['secret']) ? 'sí (su nombre o su forma lo dicen)' : 'no') . '. Esta página no enseña ningún valor, ni el de fábrica.';
        $declared = is_array($option['declared'] ?? null) ? $option['declared'] : null;
        if ($declared === null) {
            $out[] = '- Declarada: no (nadie la declara con ConfigOptions::declare: el panel no la aplica)';
        } else {
            $owner = (string) ($declared['owner'] ?? '');
            $ownerText = $owner !== '' && $this->graph->symbol($owner) !== null ? $this->linkTo($owner, $page) : self::code($owner);
            $at = is_string($declared['file'] ?? null) ? self::code($declared['file'] . ':' . (string) ($declared['line'] ?? '')) : 'sin sitio (nombre calculado)';
            $out[] = '- Declarada: ' . $at . ' · dueño ' . $ownerText . ' · forma ' . self::code((string) ($declared['shape'] ?? '')) . ' · fuente ' . self::code((string) ($declared['source'] ?? ''));
        }
        $out[] = '';
        $out[] = '## Capas que pueden darle valor (en el orden en que mandan)';
        $out[] = '';
        $position = 0;
        foreach ((array) ($option['layers'] ?? []) as $layer) {
            $layer = (array) $layer;
            $position++;
            $at = array_map(fn(mixed $one): string => self::code((string) $one), (array) ($layer['at'] ?? []));
            $out[] = $position . '. **' . self::prose((string) ($layer['layer'] ?? '')) . '**: ' . (!empty($layer['applies']) ? 'aplica' : 'no aplica') . ($at !== [] ? ' · ' . implode(', ', $at) : '') . ' — ' . self::prose((string) ($layer['note'] ?? ''));
        }
        $out[] = '';
        $defaults = (array) ($option['defaults'] ?? []);
        $out[] = '## Valores de fábrica (' . count($defaults) . ')';
        $out[] = '';
        foreach ($defaults as $default) {
            $out[] = '- ' . $this->optionSiteLine((array) $default, $page, false);
        }
        if ($defaults === []) {
            $out[] = '- Ningún archivo con `@pcsphp-config` le da valor.';
        }
        $out[] = '';
        foreach (['reads' => 'Quién la lee', 'writes' => 'Quién la escribe'] as $key => $label) {
            $list = is_array($option[$key] ?? null) ? $option[$key] : [];
            $items = (array) ($list['items'] ?? []);
            $out[] = '## ' . $label . ' (' . (int) ($list['total'] ?? count($items)) . ')';
            $out[] = '';
            foreach ($items as $item) {
                $out[] = '- ' . $this->optionSiteLine((array) $item, $page, true);
            }
            if (!empty($list['truncated'])) {
                $out[] = '- … y ' . ((int) ($list['total'] ?? 0) - count($items)) . ' más (las primeras ' . (int) ($list['limit'] ?? 0) . ', como config_option).';
            }
            if ($items === []) {
                $out[] = '- Nadie, que se vea.';
            }
            $out[] = '';
        }
        $out[] = '## Precisión';
        $out[] = '';
        $out[] = self::prose((string) ($option['precision'] ?? ''));
        $out[] = '';
        $out[] = '## Lo no visto';
        $out[] = '';
        foreach ((array) ($option['notSeen'] ?? []) as $item) {
            $out[] = '- ' . self::prose((string) $item);
        }
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    /**
     * Un sitio de una opción: dónde, quién (si $who), la precisión, la forma y el bloque. Nunca lo escrito.
     *
     * @param array<string,mixed> $site
     * @param string $page
     * @param bool $who
     * @return string
     */
    private function optionSiteLine(array $site, string $page, bool $who): string
    {
        $line = self::code((string) ($site['file'] ?? '') . ':' . (string) ($site['line'] ?? ''));
        if ($who) {
            $line = $this->siteLink($site, $page) . ' · ' . $line;
        }
        $line .= ' · ' . (string) ($site['precision'] ?? '') . ' · ' . self::code((string) ($site['form'] ?? ''));
        $block = is_array($site['block'] ?? null) ? $site['block'] : null;
        if ($block !== null) {
            $line .= ' · bloque «Del ' . (string) ($block['owner'] ?? '') . '» (líneas ' . (string) ($block['from'] ?? '') . '–' . (string) ($block['to'] ?? '') . ')';
        } elseif (is_string($site['blockOwner'] ?? null)) {
            $line .= ' · archivo de ' . self::code($site['blockOwner']);
        }
        return $line;
    }

    /**
     * La página de un interruptor de módulo: lo mismo que module_off (Atlas::moduleOff()).
     *
     * @param string $key
     * @param array<string,mixed> $module
     * @return string
     */
    private function moduleContent(string $key, array $module): string
    {
        $page = self::modulePage($key);
        $out = ['# Interruptor de módulo ' . self::code($key), ''];
        $class = is_string($module['routesClass'] ?? null) ? $module['routesClass'] : null;
        $out[] = '- Clase de rutas: ' . ($class !== null ? $this->linkTo($class, $page) : 'ninguna');
        if (is_string($module['declaredAt'] ?? null)) {
            $out[] = '- Su `ENABLE`, en: ' . self::code($module['declaredAt']);
        }
        $out[] = '- Origen: ' . $this->originText(is_array($module['origin'] ?? null) ? $module['origin'] : [], $page);
        $enabled = $module['enabled'] ?? null;
        $out[] = '- Encendido en este árbol: ' . ($enabled === true ? 'sí' : ($enabled === false ? 'no' : 'no se lee por tokens'));
        $alsoOff = array_map('strval', (array) ($module['alsoOff'] ?? []));
        $out[] = '- Se apagan con él: ' . ($alsoOff !== [] ? implode(', ', array_map(fn(string $other): string => $this->moduleLink($other, $page), $alsoOff)) : 'ninguno');
        $accessors = array_map('strval', (array) ($module['accessors'] ?? []));
        if ($accessors !== []) {
            $out[] = '- Lo devuelven (llamarlos es leerlo): ' . implode(', ', array_map(fn(string $accessor): string => $this->linkTo($accessor, $page), $accessors));
        }
        $out[] = '';
        $sites = is_array($module['sites'] ?? null) ? $module['sites'] : [];
        $out[] = '## Lo que guarda (' . (int) ($sites['total'] ?? 0) . ' sitio(s))';
        $out[] = '';
        $out[] = 'Cada sitio se ejecuta SOLO si el interruptor está como dice su polaridad.';
        $out[] = '';
        foreach ((array) ($sites['items'] ?? []) as $site) {
            $site = (array) $site;
            $lines = array_map('strval', (array) ($site['lines'] ?? []));
            $read = (array) ($site['read'] ?? []);
            $out[] = '- ' . self::code((string) ($site['file'] ?? '') . ':' . implode('-', array_unique($lines))) . ' · ' . self::prose((string) ($site['kind'] ?? '')) . ' · si está **' . self::prose((string) ($site['polarity'] ?? '')) . '** · lee ' . self::code(self::short((string) ($read['text'] ?? ''))) . ' en la línea ' . (string) ($read['line'] ?? '');
            foreach ((array) ($site['contents'] ?? []) as $content) {
                $content = (array) $content;
                $out[] = '  - ' . self::prose((string) ($content['kind'] ?? '')) . ' · línea ' . (string) ($content['line'] ?? '') . ' · ' . self::code(self::short((string) ($content['detail'] ?? ''))) . (is_string($content['via'] ?? null) ? ' · por ' . self::code($content['via']) : '');
            }
        }
        array_push($out, ...self::truncatedLine($sites));
        $out[] = '';
        $routes = is_array($module['routes'] ?? null) ? $module['routes'] : [];
        $out[] = '## Rutas que declara (' . (int) ($routes['total'] ?? 0) . ')';
        $out[] = '';
        $out[] = 'Las de la carpeta de su clase de rutas («carpeta») y las de sus sitios («sitio»).';
        $out[] = '';
        foreach ((array) ($routes['items'] ?? []) as $route) {
            $route = (array) $route;
            $out[] = '- ' . (is_string($route['name'] ?? null) ? $this->routeLink($route['name'], $page) : 'nombre sin resolver') . ' · ' . self::code((string) ($route['file'] ?? '') . ':' . (string) ($route['line'] ?? '')) . ' · ' . self::prose((string) ($route['from'] ?? ''));
        }
        array_push($out, ...self::truncatedLine($routes));
        $out[] = '';
        $registered = is_array($module['registered'] ?? null) ? $module['registered'] : null;
        $out[] = '## Rutas registradas que se le atribuyen (' . ($registered !== null ? (int) ($registered['total'] ?? 0) : 'no se calcula') . ')';
        $out[] = '';
        foreach ($registered !== null ? (array) ($registered['items'] ?? []) : [] as $name) {
            $out[] = '- ' . $this->routeLink((string) $name, $page);
        }
        if ($registered !== null) {
            array_push($out, ...self::truncatedLine($registered));
        } else {
            $out[] = '- Sin clase de rutas: nada que unir.';
        }
        $out[] = '';
        $out[] = '## Precisión';
        $out[] = '';
        $out[] = self::prose((string) ($module['precision'] ?? ''));
        $out[] = '';
        $out[] = '## Lo no visto';
        $out[] = '';
        foreach ((array) ($module['unseen'] ?? []) as $item) {
            $item = (array) $item;
            $out[] = '- Lectura sin clasificar: ' . self::code((string) ($item['file'] ?? '') . ':' . (string) ($item['line'] ?? '')) . ' — ' . self::prose((string) ($item['reason'] ?? ''));
        }
        foreach ((array) ($module['notSeen'] ?? []) as $item) {
            $out[] = '- ' . self::prose((string) $item);
        }
        $out[] = '';
        return implode("\n", $out) . "\n";
    }

    /**
     * El origen de un interruptor: el define con su sitio, la constante que copia, el literal o la expresión.
     *
     * @param array<string,mixed> $origin
     * @param string $page
     * @return string
     */
    private function originText(array $origin, string $page): string
    {
        $at = is_string($origin['file'] ?? null) ? ' en ' . self::code($origin['file'] . ':' . (string) ($origin['line'] ?? '')) : '';
        return match ((string) ($origin['kind'] ?? '')) {
            'define' => 'el `define` ' . self::code((string) ($origin['constant'] ?? '')) . $at . ' (' . self::code(self::short((string) ($origin['value'] ?? ''))) . ')',
            'constant' => 'copia ' . $this->moduleLink((string) ($origin['constant'] ?? ''), $page) . $at,
            'literal' => 'el literal ' . self::code(self::short(is_string($origin['value'] ?? null) ? $origin['value'] : (string) json_encode($origin['value'] ?? null))),
            'expression' => 'la expresión ' . self::code(self::short((string) ($origin['text'] ?? ''))) . (($origin['constants'] ?? []) !== [] ? ' (con ' . implode(', ', array_map(fn(mixed $constant): string => $this->moduleLink((string) $constant, $page), (array) $origin['constants'])) . ')' : ''),
            default => 'no se sabe',
        };
    }

    /**
     * Un interruptor enlazado a su página si la tiene.
     *
     * @param string $key
     * @param string $page
     * @return string
     */
    private function moduleLink(string $key, string $page): string
    {
        return isset($this->modules[$key]) ? self::link(self::code($key), self::relative($page, self::modulePage($key))) : self::code($key);
    }

    /**
     * Una ruta enlazada a su página si está registrada.
     *
     * @param string $name
     * @param string $page
     * @return string
     */
    private function routeLink(string $name, string $page): string
    {
        return isset($this->routes[$name]) ? self::link(self::code($name), self::relative($page, self::routePage($name))) : self::code($name) . ' (no registrada)';
    }

    /**
     * «… y N más» de una lista con tope de Atlas, si se cortó.
     *
     * @param array<string,mixed> $list
     * @return string[]
     */
    private static function truncatedLine(array $list): array
    {
        $shown = count((array) ($list['items'] ?? []));
        return !empty($list['truncated']) ? ['- … y ' . ((int) ($list['total'] ?? 0) - $shown) . ' más (los primeros ' . (int) ($list['limit'] ?? 0) . ', como module_off).'] : [];
    }

    //──── Líneas y enlaces ─────────────────────────────────────────────────────────────────────────

    /**
     * Una arista vista desde su destino.
     *
     * @param array<string,mixed> $edge
     * @param string $page
     * @return string
     */
    private function callerLine(array $edge, string $page): string
    {
        $line = $this->linkTo((string) $edge['from'], $page) . ' · ' . self::code((string) $edge['at']) . ' · ' . $edge['precision'] . ' · ' . self::code(self::short((string) $edge['written']));
        if ($edge['precision'] === CallGraph::BY_NAME) {
            $line .= ' — uno de ' . (int) ($edge['candidateCount'] ?? 0) . ' candidato(s)';
        }
        return $line;
    }

    /**
     * Una arista vista desde su origen: el destino enlazado si es de src/app; los candidatos si es «por nombre».
     *
     * @param array<string,mixed> $edge
     * @param string $page
     * @return string
     */
    private function calleeLine(array $edge, string $page): string
    {
        $targets = self::targetsOf($edge);
        $to = $targets[0] ?? null;
        $target = $to !== null ? implode(', ', array_map(fn(string $one): string => $this->linkTo($one, $page), $targets)) : self::code(self::short((string) $edge['written']));
        $line = $target . ' · ' . self::code((string) $edge['at']) . ' · ' . $edge['precision'];
        if ($to !== null) {
            $line .= ' · ' . self::code(self::short((string) $edge['written']));
        }
        if ($edge['precision'] === CallGraph::BY_NAME) {
            $candidates = array_map('strval', (array) ($edge['candidates'] ?? []));
            $listed = array_map(fn(string $candidate): string => $this->linkTo($candidate, $page), array_slice($candidates, 0, self::CANDIDATES_LISTED));
            $line .= ' — ' . (int) ($edge['candidateCount'] ?? count($candidates)) . ' candidato(s): ' . implode(', ', $listed) . ((int) ($edge['candidateCount'] ?? 0) > count($listed) ? ', …' : '');
        }
        if (isset($edge['reason']) && $edge['precision'] !== CallGraph::EXACT) {
            $line .= ' (' . self::prose((string) $edge['reason']) . ')';
        }
        if (isset($edge['via'])) {
            $line .= ' — desde la closure ' . self::code((string) $edge['via']);
        }
        return $line;
    }

    /**
     * Una dinámica en «lo no visto»: sin anotar, o con una marca que nombra lo que no existe.
     *
     * @param array<string,mixed> $edge
     * @param string $page
     * @return string
     */
    private function dynamicLine(array $edge, string $page): string
    {
        $broken = is_array($edge['brokenMark'] ?? null) ? array_map('strval', $edge['brokenMark']) : [];
        return ($broken !== [] ? 'Llamada dinámica con marca rota (no existe: ' . implode(', ', array_map([self::class, 'code'], $broken)) . '): ' : 'Llamada dinámica sin anotar: ') . $this->calleeLine($edge, $page);
    }

    /**
     * Los destinos de una arista: todos los de una anotada, o el suyo.
     *
     * @param array<string,mixed> $edge
     * @return string[]
     */
    private static function targetsOf(array $edge): array
    {
        if (is_array($edge['targets'] ?? null) && $edge['targets'] !== []) {
            return array_values(array_map('strval', $edge['targets']));
        }
        return is_string($edge['to'] ?? null) ? [$edge['to']] : [];
    }

    /**
     * El id enlazado a su página si es de src/app; si no, solo el id. Una closure dice dentro de qué está.
     *
     * @param string $id
     * @param string $from La página desde la que se enlaza.
     * @return string
     */
    private function linkTo(string $id, string $from): string
    {
        $canonical = $this->graph->canonicalId($id) ?? $id;
        $text = self::code($canonical);
        $enclosing = $this->enclosing[$canonical] ?? null;
        if ($enclosing !== null) {
            $text .= ' (en ' . self::code($enclosing) . ')';
        }
        $target = $this->pageOf($canonical);
        return $target !== null ? self::link($text, self::relative($from, $target)) : $text;
    }

    /**
     * El camino relativo de una página a otra (las dos relativas a la carpeta del Markdown).
     *
     * @param string $from
     * @param string $to
     * @return string
     */
    public static function relative(string $from, string $to): string
    {
        $fromDir = explode('/', $from);
        array_pop($fromDir);
        $toParts = explode('/', $to);
        $common = 0;
        while ($common < count($fromDir) && $common < count($toParts) - 1 && $fromDir[$common] === $toParts[$common]) {
            $common++;
        }
        return str_repeat('../', count($fromDir) - $common) . implode('/', array_slice($toParts, $common));
    }

    /**
     * @param string $text Ya en Markdown.
     * @param string $target
     * @return string
     */
    private static function link(string $text, string $target): string
    {
        return '[' . $text . '](' . $target . ')';
    }

    /**
     * @param string $text
     * @return string
     */
    private static function code(string $text): string
    {
        return '`' . str_replace(['`', "\r", "\n"], ["'", ' ', ' '], $text) . '`';
    }

    /**
     * Texto libre: sin saltos y, fuera de sus `código`, sin lo que Markdown leería como enlace o como HTML.
     *
     * @param string $text
     * @return string
     */
    private static function prose(string $text): string
    {
        $text = str_replace(["\r", "\n"], ' ', $text);
        $escape = fn(string $part): string => str_replace(['\\', '[', ']', '<', '>'], ['\\\\', '\\[', '\\]', '&lt;', '&gt;'], $part);
        //Como CommonMark: una racha de N comillas invertidas abre código solo si otra racha de exactamente N la cierra.
        if (preg_match_all('/`+/', $text, $runs, \PREG_OFFSET_CAPTURE) === false) {
            //Sin poder leer las rachas, nada se toma por código: todo se escapa.
            return str_replace(['\\', '[', ']', '<', '>', '`'], ['\\\\', '\\[', '\\]', '&lt;', '&gt;', '\\`'], $text);
        }
        $out = '';
        $position = 0;
        $runs = $runs[0];
        for ($i = 0; $i < count($runs); $i++) {
            [$run, $offset] = $runs[$i];
            if ($offset < $position) {
                continue;
            }
            $close = null;
            for ($j = $i + 1; $j < count($runs); $j++) {
                if (strlen($runs[$j][0]) === strlen($run)) {
                    $close = $j;
                    break;
                }
            }
            $out .= $escape(substr($text, $position, $offset - $position));
            if ($close === null) {
                $out .= str_repeat('\\`', strlen($run));
                $position = $offset + strlen($run);
                continue;
            }
            $end = $runs[$close][1] + strlen($run);
            $out .= substr($text, $offset, $end - $offset);
            $position = $end;
            $i = $close;
        }
        return $out . $escape(substr($text, $position));
    }

    /**
     * @param string $text
     * @return string
     */
    private static function cell(string $text): string
    {
        return str_replace('|', '\\|', $text);
    }

    /**
     * @param string $text
     * @return string
     */
    private static function short(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        return mb_strlen($text) > self::TEXT_LIMIT ? mb_substr($text, 0, self::TEXT_LIMIT) . '…' : $text;
    }

    /**
     * @param array<string,mixed> $symbol
     * @return string
     */
    private static function signature(array $symbol): string
    {
        $params = [];
        foreach ((array) ($symbol['params'] ?? []) as $param) {
            $param = (array) $param;
            $params[] = (is_string($param['type'] ?? null) ? $param['type'] . ' ' : '') . (!empty($param['byReference']) ? '&' : '') . (!empty($param['variadic']) ? '...' : '') . (string) ($param['name'] ?? '') . (is_string($param['default'] ?? null) ? ' = ' . self::short($param['default']) : '');
        }
        $modifiers = implode(' ', array_map('strval', (array) ($symbol['modifiers'] ?? [])));
        $return = is_string($symbol['returnType'] ?? null) ? ': ' . trim($symbol['returnType']) : '';
        return trim($modifiers . ' function ' . (!empty($symbol['byReference']) ? '&' : '') . (string) ($symbol['name'] ?? '') . '(' . implode(', ', $params) . ')' . $return);
    }

    /**
     * El módulo de un archivo: la carpeta de primer nivel de app/classes, `core`, o la de app/ en el resto.
     *
     * @param string $file
     * @return string
     */
    private static function module(string $file): string
    {
        return mb_substr(self::moduleKey($file), 2);
    }

    /**
     * El módulo con un prefijo que ordena: primero los de app/classes, luego core, luego el resto.
     *
     * @param string $file
     * @return string
     */
    private static function moduleKey(string $file): string
    {
        $parts = explode('/', $file);
        if (($parts[0] ?? '') === 'app' && ($parts[1] ?? '') === 'classes' && count($parts) > 3) {
            return '1 ' . $parts[2];
        }
        if (($parts[0] ?? '') === 'app' && ($parts[1] ?? '') === 'core') {
            return '2 core';
        }
        return '3 ' . (count($parts) > 2 ? $parts[0] . '/' . $parts[1] : $file);
    }

    /**
     * Retira los .md (y los enlaces) que ya no se generan, los temporales que dejó una pasada rota y las carpetas que quedan
     * vacías, sin seguir enlaces y solo si su carpeta, resuelta, está dentro de $root.
     *
     * @param string $directory
     * @param string $root La carpeta resuelta con realpath().
     * @param array<string,string> $pages
     * @return int
     */
    private function removeStale(string $directory, string $root, array $pages): int
    {
        $removed = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $entry->getPathname());
            $parent = realpath(dirname($path));
            if (!str_starts_with($path, $directory . '/') || $parent === false || !str_starts_with($parent . '/', $root . '/')) {
                continue;
            }
            $relative = mb_substr($path, mb_strlen($directory) + 1);
            if ($entry->isLink()) {
                if (!isset($pages[$relative]) && unlink($path)) {
                    $removed++;
                }
            } elseif ($entry->isDir()) {
                if ((scandir($path) ?: ['.', '..', 'x']) === ['.', '..']) {
                    //RETORNO-IGNORADO: una carpeta vacía que no se borra no estorba; la siguiente pasada lo reintenta.
                    @rmdir($path);
                }
            } elseif ($entry->isFile() && preg_match('#(^|/)\.tmp-[0-9a-f]{12}$#', $relative) === 1) {
                //RETORNO-IGNORADO: un temporal de una pasada rota; no es una página y la siguiente lo reintenta.
                @unlink($path);
            } elseif ($entry->isFile() && str_ends_with($relative, '.md') && !isset($pages[$relative]) && unlink($path)) {
                $removed++;
            }
        }
        return $removed;
    }
}
