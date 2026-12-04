<?php

/**
 * AssetIndex.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * AssetIndex - Los activos de cada pantalla del mapa del código (ADR 0091, R6b): las hojas de estilo, los scripts y las
 * librerías que pide el código, leídos por tokens sin ejecutar nada ni persistir.
 *
 * Un SITIO es un activo pedido en una llamada a una de las funciones de activos (las declara src/app; sus propias
 * definiciones no cuentan). El MODO dice qué hace la función con la lista de su tipo: «acumula» (add_global_asset y
 * compañía), «reemplaza» (set_custom_assets y set_global_assets: la lista de ese tipo pasa a ser la del sitio) o
 * «importa» (import_front_library y las import_* que la llaman con un nombre literal). Un arreglo de varios activos da un
 * sitio por elemento.
 *
 * Precisión de un sitio:
 *  - «archivo»: una cadena relativa a src/ (o un `XRoutes::staticRoute(segmento)` que da un archivo de la carpeta que
 *    nombra el staticRoute() de esa clase: su `__DIR__ . '/Statics'`), con `exists` si el archivo está;
 *  - «ruta servida»: un staticRoute() cuyo segmento no es un archivo pero casa con el patrón de una ruta registrada (la
 *    que sirve la hoja de variables, por ejemplo); «ruta servida sin cotejar» si no se pasaron las rutas;
 *  - «librería»: una librería de `default_assets` (config/assets.php, leído por tokens);
 *  - «externa»: http, https o `//`;
 *  - «dinámica»: lo que no se lee por tokens; `reason` dice por qué.
 * Un método que devuelve la ruta se sigue si tiene un único return. La ruta normalizada no puede salir de src/: si sale,
 * el sitio queda sin resolver con OUTSIDE_ROOT.
 *
 * API: AssetIndex::build(CallGraph $graph, string $root, ?TokenIndex $tokens = null, ?array $routes = null): array con
 *  - sites[] = {id, file, line, symbol, function, mode, type, written, precision, resolved, exists, reason?, at?, via?,
 *    route?, url?, conditional? (una rama de un ternario de la lista)};
 *  - libraries[nombre] = {line, lists{css|js|font => entradas}, plugins{plugin => {css|js|font => entradas}},
 *    copiedFrom?}, con cada entrada {value, line, exists} o {dynamic, text, line, reason};
 *  - byPrecision, missing (sitios y archivos de librería que se resuelven a algo que no existe), unresolved, notSeen,
 *    emptyLists (las llamadas con una lista vacía: con «reemplaza», vacían la de su tipo), coverage, milliseconds, y
 *    `catalog` (el archivo de las librerías y si se leyó).
 * $routes es el arreglo de get_routes() (nombre => {route, …}) o una lista de {name, route}.
 *
 * Las funciones puras problems() (para la 74: lo que falta y las librerías distintas de lo vivo) y canaries() trabajan
 * sobre el resultado de build().
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AssetIndex
{
    const MODE_ACCUMULATE = 'acumula';
    const MODE_REPLACE = 'reemplaza';
    const MODE_IMPORT = 'importa';

    const FILE = 'archivo';
    const ROUTE = 'ruta servida';
    const ROUTE_UNCHECKED = 'ruta servida sin cotejar';
    const LIBRARY = 'librería';
    const EXTERNAL = 'externa';
    const DYNAMIC = 'dinámica';

    const PRECISIONS = [self::FILE, self::ROUTE, self::ROUTE_UNCHECKED, self::LIBRARY, self::EXTERNAL, self::DYNAMIC];

    /**
     * Función => [modo, si su primer argumento es una lista].
     */
    const FUNCTIONS = [
        'add_global_asset' => [self::MODE_ACCUMULATE, false],
        'add_global_assets' => [self::MODE_ACCUMULATE, true],
        'add_global_required_asset' => [self::MODE_ACCUMULATE, false],
        'add_global_requireds_assets' => [self::MODE_ACCUMULATE, true],
        'set_custom_assets' => [self::MODE_REPLACE, true],
        'set_global_assets' => [self::MODE_REPLACE, true],
        'import_front_library' => [self::MODE_IMPORT, false],
    ];

    const IMPORT_FUNCTION = 'import_front_library';

    /**
     * Las import_* que cuentan son las funciones con este prefijo declaradas junto a import_front_library.
     */
    const IMPORT_PREFIX = 'import_';

    const TYPES = ['css', 'js', 'font'];

    const CATALOG_FILE = 'app/config/assets.php';

    const CATALOG_VARIABLE = '$assets';

    const STATIC_ROUTE_METHOD = 'staticroute';

    /**
     * La clave del contenedor que da la URL de un staticRoute() (config/containers.php).
     */
    const STATIC_RESOLVER = 'staticRouteModulesResolver';

    /**
     * Lo que staticRouteModulesResolver quita del patrón de la ruta de la clase para anteponerlo al segmento.
     */
    const CATCH_ALL = '/[{params:.*}]';

    const OUTSIDE_ROOT = ViewIndex::OUTSIDE_ROOT;

    const MAX_DEPTH = 4;

    const FILE_CACHE_SIZE = 64;

    const IGNORABLE = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML];

    /**
     * Los sitios del árbol que una puerta comprueba, fijados por símbolo y argumento (no por línea).
     */
    const CANARIES = [
        'literal' => [
            'symbol' => 'Publications\\Controllers\\PublicationsPublicController::listView',
            'function' => 'set_custom_assets',
            'written' => "'statics/css/style.css'",
            'precision' => self::FILE,
            'mode' => self::MODE_REPLACE,
            'exists' => true,
        ],
        'módulo' => [
            'symbol' => 'Publications\\Controllers\\PublicationsController::__construct',
            'function' => 'add_global_asset',
            'written' => "PublicationsRoutes::staticRoute(self::BASE_CSS_DIR . '/publications.css')",
            'precision' => self::FILE,
            'mode' => self::MODE_ACCUMULATE,
            'exists' => true,
        ],
        'ruta' => [
            'symbol' => 'Publications\\Controllers\\PublicationsController::__construct',
            'function' => 'add_global_asset',
            'written' => "PublicationsRoutes::staticRoute('globals-vars.css')",
            'precision' => self::ROUTE,
            'mode' => self::MODE_ACCUMULATE,
            'exists' => true,
        ],
        'reemplaza' => [
            'symbol' => 'Publications\\Controllers\\PublicationsPublicController::listView',
            'function' => 'set_custom_assets',
            'written' => "'statics/js/main.js'",
            'precision' => self::FILE,
            'mode' => self::MODE_REPLACE,
            'exists' => true,
        ],
    ];

    private CallGraph $graph;

    private string $root;

    private ?TokenIndex $tokens;

    /**
     * @var array<string,array<string,mixed>>|null nombre de la ruta => su entrada
     */
    private ?array $routes = null;

    /**
     * @var array<string,array{tokens:\PhpToken[],match:array<int,int>,back:array<int,int>}|null>
     */
    private array $files = [];

    /**
     * @var array<string,array{mode:string,list:bool,library:?string,reason:?string}> función en minúsculas => cómo se trata
     */
    private array $functions = [];

    /**
     * @var array<string,true> archivos que declaran las funciones de activos (sus llamadas internas no son sitios)
     */
    private array $helperFiles = [];

    /**
     * @var array<string,array<string,mixed>>
     */
    private array $libraries = [];

    /**
     * @var array{file:string,read:bool,reason:?string}
     */
    private array $catalog = ['file' => self::CATALOG_FILE, 'read' => false, 'reason' => null];

    /**
     * @var array<string,array<int,array<string,mixed>>> archivo:línea => sus aristas, en orden
     */
    private array $byAt = [];

    /**
     * @var array<string,array{dir:?string,reason:?string}> id del staticRoute() => su carpeta
     */
    private array $staticDirs = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $sites = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $notSeen = [];

    /**
     * @var array<int,array<string,mixed>> las llamadas con una lista vacía
     */
    private array $emptyLists = [];

    private int $calls = 0;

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
     * Los activos de `$root/app`, sin persistir nada.
     *
     * @param CallGraph $graph El grafo de los mismos archivos (AtlasStore), nombrados respecto de $root.
     * @param string $root La carpeta respecto de la que se nombran los archivos (src/ en la app).
     * @param TokenIndex|null $tokens El índice de tokens de esa misma carpeta, para Expression.
     * @param array<int|string,mixed>|null $routes get_routes() o el inventario de rutas; null: sin cotejar.
     * @return array<string,mixed>
     */
    public static function build(CallGraph $graph, string $root, ?TokenIndex $tokens = null, ?array $routes = null): array
    {
        $started = hrtime(true);
        $index = new AssetIndex($graph, $root, $tokens);
        $index->readRoutes($routes);
        $index->readCatalog();
        $index->readFunctions();
        $index->readSites();
        return $index->result((hrtime(true) - $started) / 1e6);
    }

    /**
     * Para la 74, sin tocar el disco: los activos que se resuelven a algo que no existe y las librerías del catálogo leído
     * por tokens que no cuadran con las de `get_config('default_assets')` vivo. Una lista con un elemento que se calcula al
     * cargar admite en lo vivo lo que no está en el índice; las cadenas vacías de lo vivo se cuentan aparte.
     *
     * @param array<string,mixed> $index El resultado de build().
     * @param array<mixed> $live get_config('default_assets').
     * @return array{missing:array<int,array<string,mixed>>,librariesDiffer:array<int,array<string,mixed>>,liveEmpty:array<int,string>}
     */
    public static function problems(array $index, array $live): array
    {
        $differ = [];
        $empty = [];
        $libraries = is_array($index['libraries'] ?? null) ? $index['libraries'] : [];
        foreach (array_keys($libraries) as $name) {
            if (!array_key_exists($name, $live)) {
                $differ[] = ['library' => (string) $name, 'list' => null, 'onlyInIndex' => ['(la librería)'], 'onlyLive' => []];
            }
        }
        foreach ($live as $name => $library) {
            $name = (string) $name;
            if (!isset($libraries[$name])) {
                $differ[] = ['library' => $name, 'list' => null, 'onlyInIndex' => [], 'onlyLive' => ['(la librería)']];
                continue;
            }
            $indexed = is_array($libraries[$name]) ? $libraries[$name] : [];
            $liveLibrary = is_array($library) ? $library : [];
            $pairs = [];
            foreach (self::TYPES as $type) {
                $pairs[$type] = [$indexed['lists'][$type] ?? [], $liveLibrary[$type] ?? []];
            }
            $plugins = array_unique(array_merge(array_keys(is_array($indexed['plugins'] ?? null) ? $indexed['plugins'] : []), array_keys(is_array($liveLibrary['plugins'] ?? null) ? $liveLibrary['plugins'] : [])));
            foreach ($plugins as $plugin) {
                foreach (self::TYPES as $type) {
                    $pairs["plugins.{$plugin}.{$type}"] = [$indexed['plugins'][$plugin][$type] ?? [], $liveLibrary['plugins'][$plugin][$type] ?? []];
                }
            }
            foreach ($pairs as $list => [$entries, $values]) {
                $literals = [];
                $dynamic = 0;
                foreach (is_array($entries) ? $entries : [] as $entry) {
                    if (is_array($entry) && is_string($entry['value'] ?? null)) {
                        $literals[] = $entry['value'];
                    } else {
                        $dynamic++;
                    }
                }
                $liveValues = [];
                foreach (is_array($values) ? $values : [$values] as $value) {
                    if ($value === '' || $value === null) {
                        $empty[] = "{$name}.{$list}";
                    } elseif (is_string($value)) {
                        $liveValues[] = $value;
                    }
                }
                //Lo vivo va al mensaje de la 74: sin credenciales en la dirección.
                $onlyInIndex = array_map(fn(string $value): string => AtlasSecrets::url($value), array_values(array_diff($literals, $liveValues)));
                $onlyLive = $dynamic === 0 ? array_map(fn(string $value): string => AtlasSecrets::url($value), array_values(array_diff($liveValues, $literals))) : [];
                if ($onlyInIndex !== [] || $onlyLive !== []) {
                    $differ[] = ['library' => $name, 'list' => $list, 'onlyInIndex' => $onlyInIndex, 'onlyLive' => $onlyLive];
                }
            }
        }
        return ['missing' => is_array($index['missing'] ?? null) ? array_values($index['missing']) : [], 'librariesDiffer' => $differ, 'liveEmpty' => $empty];
    }

    /**
     * Los canarios contra un resultado de build(): por cada uno, el sitio que casa por símbolo, función y argumento, y si
     * tiene la precisión, el modo y la existencia esperados.
     *
     * @param array<string,mixed> $index
     * @return array<string,array{expected:array<string,mixed>,found:?array<string,mixed>,ok:bool}>
     */
    public static function canaries(array $index): array
    {
        $result = [];
        foreach (self::CANARIES as $name => $canary) {
            $found = null;
            foreach (is_array($index['sites'] ?? null) ? $index['sites'] : [] as $site) {
                if (is_array($site) && ($site['symbol'] ?? null) === $canary['symbol'] && ($site['function'] ?? null) === $canary['function'] && ($site['written'] ?? null) === $canary['written']) {
                    $found = $site;
                    break;
                }
            }
            $ok = $found !== null && $found['precision'] === $canary['precision'] && $found['mode'] === $canary['mode'] && $found['exists'] === $canary['exists'];
            $result[$name] = ['expected' => $canary, 'found' => $found, 'ok' => $ok];
        }
        return $result;
    }

    //──── Piezas fijas ──────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<int|string,mixed>|null $routes
     * @return void
     */
    private function readRoutes(?array $routes): void
    {
        if ($routes === null) {
            return;
        }
        $this->routes = [];
        foreach ($routes as $key => $route) {
            if (!is_array($route) || !is_string($route['route'] ?? null)) {
                continue;
            }
            $name = is_string($route['name'] ?? null) ? $route['name'] : (is_string($key) ? $key : null);
            if ($name !== null) {
                $this->routes[$name] = $route;
            }
        }
    }

    /**
     * Las librerías de config/assets.php: las asignaciones `$assets['lib']['tipo'] = …` de primer nivel.
     *
     * @return void
     */
    private function readCatalog(): void
    {
        $data = $this->fileData(self::CATALOG_FILE);
        if ($data === null) {
            $this->catalog['reason'] = self::CATALOG_FILE . ' no existe: las librerías no se leen';
            return;
        }
        $this->catalog['read'] = true;
        $tokens = $data['tokens'];
        $match = $data['match'];
        $count = count($tokens);
        $variables = [];
        for ($i = 0; $i < $count; $i++) {
            //Solo el primer nivel: lo de dentro de una llamada, un arreglo o una función no es el catálogo.
            if (isset($match[$i])) {
                $i = (int) $match[$i];
                continue;
            }
            if ($tokens[$i]->id !== T_VARIABLE) {
                continue;
            }
            $text = $tokens[$i]->text;
            $end = $this->statementEnd($data, $i);
            $positions = self::significant($data, $i, $end);
            $assign = null;
            foreach (self::topLevel($data, $positions) as $k => $position) {
                if ($tokens[$position]->id < 256 && $tokens[$position]->text === '=') {
                    $assign = $k;
                    break;
                }
            }
            if ($assign === null) {
                $i = $end;
                continue;
            }
            $left = array_slice($positions, 0, $assign);
            $right = array_slice($positions, $assign + 1);
            $line = $tokens[$i]->line;
            if ($text !== self::CATALOG_VARIABLE) {
                if (count($left) === 1 && count($right) === 1 && $tokens[$right[0]]->id === T_CONSTANT_ENCAPSED_STRING) {
                    $variables[$text] = self::unquote($tokens[$right[0]]->text);
                }
                $i = $end;
                continue;
            }
            $keys = $this->keys($data, array_slice($left, 1), $variables);
            if ($keys === null || count($keys) !== 2) {
                $i = $end;
                continue;
            }
            [$library, $kind] = $keys;
            if (!isset($this->libraries[$library])) {
                $this->libraries[$library] = ['line' => $line, 'lists' => [], 'plugins' => []];
            }
            $copy = $this->catalogCopy($data, $right, $variables);
            if ($copy !== null) {
                $source = $this->libraries[$copy[0]] ?? null;
                $value = $source === null ? null : ($copy[1] === 'plugins' ? $source['plugins'] : ($source['lists'][$copy[1]] ?? []));
                $this->libraries[$library]['copiedFrom'] = $copy[0];
                if ($kind === 'plugins') {
                    $this->libraries[$library]['plugins'] = is_array($value) ? $value : [];
                } else {
                    $this->libraries[$library]['lists'][$kind] = is_array($value) ? $value : [self::dynamicEntry($this->text($data, $right), $line, 'copia de una librería que no se leyó')];
                }
            } elseif ($kind === 'plugins') {
                $plugins = [];
                foreach ($this->catalogItems($data, $right, $variables) as $item) {
                    if (is_string($item['key']) && is_array($item['items'])) {
                        foreach ($item['items'] as $sub) {
                            if (is_string($sub['key']) && is_array($sub['items'])) {
                                $plugins[$item['key']][$sub['key']] = array_map(fn(array $entry): array => $this->entry($entry), $sub['items']);
                            }
                        }
                        $plugins[$item['key']] = $plugins[$item['key']] ?? [];
                    }
                }
                $this->libraries[$library]['plugins'] = $plugins;
            } else {
                $this->libraries[$library]['lists'][$kind] = array_map(fn(array $entry): array => $this->entry($entry), $this->catalogItems($data, $right, $variables));
            }
            $i = $end;
        }
    }

    /**
     * Las claves literales de `['a']['b']` (o `[$variable]` con un literal de primer nivel), o null.
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @param array<string,string> $variables
     * @return string[]|null
     */
    private function keys(array $data, array $positions, array $variables): ?array
    {
        $tokens = $data['tokens'];
        $keys = [];
        $k = 0;
        $count = count($positions);
        while ($k < $count) {
            $open = $positions[$k];
            if ($tokens[$open]->text !== '[' || !isset($data['match'][$open]) || $k + 2 >= $count || $positions[$k + 2] !== $data['match'][$open]) {
                return null;
            }
            $key = $tokens[$positions[$k + 1]];
            if ($key->id === T_CONSTANT_ENCAPSED_STRING) {
                $keys[] = self::unquote($key->text);
            } elseif ($key->id === T_VARIABLE && isset($variables[$key->text])) {
                $keys[] = $variables[$key->text];
            } else {
                return null;
            }
            $k += 3;
        }
        return $keys;
    }

    /**
     * `$assets[X]['tipo']` a la derecha: [librería, tipo] de la que se copia, o null.
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @param array<string,string> $variables
     * @return array{0:string,1:string}|null
     */
    private function catalogCopy(array $data, array $positions, array $variables): ?array
    {
        if ($positions === [] || $data['tokens'][$positions[0]]->text !== self::CATALOG_VARIABLE) {
            return null;
        }
        $keys = $this->keys($data, array_slice($positions, 1), $variables);
        return $keys !== null && count($keys) === 2 ? [$keys[0], $keys[1]] : null;
    }

    /**
     * Los elementos de un arreglo literal del catálogo: {key, value?, items?, text, line, reason?}.
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @param array<string,string> $variables
     * @return array<int,array{key:?string,value:?string,items:?array<int,mixed>,text:string,line:int,reason:?string}>
     */
    private function catalogItems(array $data, array $positions, array $variables): array
    {
        $tokens = $data['tokens'];
        $line = $positions !== [] ? $tokens[$positions[0]]->line : 0;
        $inner = $this->arrayInner($data, $positions);
        if ($inner === null) {
            return [['key' => null, 'value' => null, 'items' => null, 'text' => $this->text($data, $positions), 'line' => $line, 'reason' => 'se calcula al cargar']];
        }
        $items = [];
        foreach (self::splitTopLevel($data, $inner, ',') as $element) {
            if ($element === []) {
                continue;
            }
            $key = null;
            $arrow = null;
            foreach (self::topLevel($data, $element) as $k => $position) {
                if ($tokens[$position]->id === T_DOUBLE_ARROW) {
                    $arrow = $k;
                    break;
                }
            }
            if ($arrow !== null) {
                $keyToken = $tokens[$element[0]];
                $key = $arrow === 1 && $keyToken->id === T_CONSTANT_ENCAPSED_STRING ? self::unquote($keyToken->text) : null;
                $element = array_slice($element, $arrow + 1);
            }
            $first = $tokens[$element[0]];
            $itemLine = $first->line;
            if (count($element) === 1 && $first->id === T_CONSTANT_ENCAPSED_STRING) {
                $items[] = ['key' => $key, 'value' => self::unquote($first->text), 'items' => null, 'text' => $first->text, 'line' => $itemLine, 'reason' => null];
            } elseif (count($element) === 1 && $first->id === T_VARIABLE && isset($variables[$first->text])) {
                $items[] = ['key' => $key, 'value' => $variables[$first->text], 'items' => null, 'text' => $first->text, 'line' => $itemLine, 'reason' => null];
            } elseif ($this->arrayInner($data, $element) !== null) {
                $items[] = ['key' => $key, 'value' => null, 'items' => $this->catalogItems($data, $element, $variables), 'text' => '', 'line' => $itemLine, 'reason' => null];
            } else {
                $reason = $first->id === T_ELLIPSIS ? 'una expansión (...) que se calcula al cargar' : 'se calcula al cargar';
                $items[] = ['key' => $key, 'value' => null, 'items' => null, 'text' => $this->text($data, $element), 'line' => $itemLine, 'reason' => $reason];
            }
        }
        return $items;
    }

    /**
     * Una entrada de una lista del catálogo: su archivo y si existe, o lo que se calcula al cargar.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private function entry(array $item): array
    {
        $line = (int) $item['line'];
        if (!is_string($item['value'])) {
            return self::dynamicEntry((string) $item['text'], $line, is_string($item['reason']) ? $item['reason'] : 'un arreglo donde se espera un archivo');
        }
        $value = $item['value'];
        if (self::isExternal($value)) {
            return ['value' => $value, 'line' => $line, 'exists' => null, 'external' => true];
        }
        $path = self::normalizePath($value);
        if ($path === null) {
            return ['value' => $value, 'line' => $line, 'exists' => null, 'reason' => self::OUTSIDE_ROOT];
        }
        return ['value' => $value, 'line' => $line, 'exists' => is_file($this->root . '/' . $path)];
    }

    /**
     * Qué función es de activos y cómo se trata: las de FUNCTIONS que src/app declara y las import_* de su archivo.
     *
     * @return void
     */
    private function readFunctions(): void
    {
        foreach (self::FUNCTIONS as $name => [$mode, $list]) {
            $symbol = $this->graph->symbol('\\' . $name);
            if ($symbol === null || ($symbol['kind'] ?? '') !== SymbolIndex::KIND_FUNCTION) {
                continue;
            }
            $this->functions[$name] = ['mode' => $mode, 'list' => $list, 'library' => null, 'reason' => null];
            $this->helperFiles[(string) $symbol['file']] = true;
        }
        $importer = $this->graph->symbol('\\' . self::IMPORT_FUNCTION);
        if ($importer === null) {
            return;
        }
        foreach ($this->graph->symbols() as $id => $symbol) {
            $name = strtolower((string) ($symbol['name'] ?? ''));
            if (($symbol['kind'] ?? '') !== SymbolIndex::KIND_FUNCTION || !str_starts_with($name, self::IMPORT_PREFIX) || $name === self::IMPORT_FUNCTION || ($symbol['file'] ?? null) !== $importer['file']) {
                continue;
            }
            $library = null;
            foreach ($this->graph->callees((string) $id) as $edge) {
                if (strtolower((string) $edge['to']) !== '\\' . self::IMPORT_FUNCTION) {
                    continue;
                }
                [$file, $line] = self::splitAt((string) $edge['at']);
                $data = $this->fileData($file);
                $open = $data !== null ? $this->callOpen($data, $line, self::IMPORT_FUNCTION, 0) : null;
                $arguments = $data !== null && $open !== null ? self::callArguments($data, $open) : [];
                $first = $arguments[0] ?? [];
                if ($data !== null && count($first) === 1 && $data['tokens'][$first[0]]->id === T_CONSTANT_ENCAPSED_STRING) {
                    $library = self::unquote($data['tokens'][$first[0]]->text);
                    break;
                }
            }
            $this->functions[$name] = ['mode' => self::MODE_IMPORT, 'list' => false, 'library' => $library, 'reason' => $library === null ? "{$symbol['name']}() no llama a " . self::IMPORT_FUNCTION . '() con un nombre literal' : null];
        }
    }

    //──── Sitios ────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return void
     */
    private function readSites(): void
    {
        $candidates = [];
        foreach ($this->graph->edges() as $edge) {
            $at = (string) $edge['at'];
            $this->byAt[$at][] = $edge;
            if (($edge['kind'] ?? '') !== 'function' || !is_string($edge['to'])) {
                continue;
            }
            $name = strtolower(ltrim($edge['to'], '\\'));
            if (!isset($this->functions[$name])) {
                continue;
            }
            [$file] = self::splitAt($at);
            if (isset($this->helperFiles[$file])) {
                continue;
            }
            $candidates[] = [$name, $edge];
        }
        $seen = [];
        foreach ($candidates as [$name, $edge]) {
            $at = (string) $edge['at'];
            $occurrence = $seen[$at . '|' . $name] ?? 0;
            $seen[$at . '|' . $name] = $occurrence + 1;
            $this->calls++;
            $this->handleCall($name, $edge, $occurrence);
        }
    }

    /**
     * @param string $name
     * @param array<string,mixed> $edge
     * @param int $occurrence Cuántas llamadas a la misma función hay antes en esa línea.
     * @return void
     */
    private function handleCall(string $name, array $edge, int $occurrence): void
    {
        [$file, $line] = self::splitAt((string) $edge['at']);
        $base = ['file' => $file, 'line' => $line, 'symbol' => (string) $edge['from'], 'function' => $name, 'mode' => $this->functions[$name]['mode']];
        if (!empty($edge['callable'])) {
            $this->notSeen[] = $base + ['reason' => 'la función se pasa como callable: los activos los da quien la invoque'];
            return;
        }
        $data = $this->fileData($file);
        $open = $data !== null ? $this->callOpen($data, $line, $name, $occurrence) : null;
        if ($data === null || $open === null) {
            $this->notSeen[] = $base + ['reason' => 'la llamada no se encuentra por tokens en su línea'];
            return;
        }
        $arguments = self::callArguments($data, $open);
        $function = $this->functions[$name];
        if ($function['mode'] === self::MODE_IMPORT) {
            $this->importSite($base, $data, $arguments, $function);
            return;
        }
        $type = null;
        if (isset($arguments[1])) {
            $typeValue = $this->element($file, $data, $arguments[1], 0);
            $type = $typeValue['kind'] === 'string' ? (string) $typeValue['value'] : null;
        }
        $base['type'] = $type;
        $first = $arguments[0] ?? [];
        if ($first === []) {
            $this->addSite($base, '', ['kind' => 'dynamic', 'reason' => 'sin argumento']);
            return;
        }
        if (!$function['list']) {
            $this->addSite($base, $this->text($data, $first), $this->element($file, $data, $first, 0));
            return;
        }
        $before = count($this->sites);
        $this->listSites($base, $file, $data, $first, 0);
        if (count($this->sites) === $before) {
            //Una lista vacía: con «reemplaza», vacía la lista de su tipo.
            $this->emptyLists[] = $base + ['written' => AtlasSecrets::url(AtlasSecrets::hideValues($this->text($data, $first)))];
        }
    }

    /**
     * Un sitio por cada activo de una lista: un arreglo literal (con sus `...`), un array_merge() de listas o lo que
     * Expression dé como lista de cadenas.
     *
     * @param array<string,mixed> $base
     * @param string $file
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @param int $depth
     * @return void
     */
    private function listSites(array $base, string $file, array $data, array $positions, int $depth): void
    {
        $tokens = $data['tokens'];
        $inner = $this->arrayInner($data, $positions);
        if ($inner !== null) {
            foreach (self::splitTopLevel($data, $inner, ',') as $element) {
                if ($element === []) {
                    continue;
                }
                if ($tokens[$element[0]]->id === T_ELLIPSIS) {
                    $this->listSites($base, $file, $data, array_slice($element, 1), $depth + 1);
                    continue;
                }
                $this->addSite($base, $this->text($data, $element), $this->element($file, $data, $element, 0));
            }
            return;
        }
        $last = (int) end($positions);
        //Un ternario de primer nivel: las dos ramas, marcadas como condicionales.
        $question = null;
        $colon = null;
        foreach (self::topLevel($data, $positions) as $k => $position) {
            if ($tokens[$position]->id < 256 && $tokens[$position]->text === '?' && $question === null) {
                $question = $k;
            } elseif ($question !== null && $tokens[$position]->id < 256 && $tokens[$position]->text === ':') {
                $colon = $k;
                break;
            }
        }
        if ($depth < self::MAX_DEPTH && $question !== null && $colon !== null && $colon > $question + 1) {
            $this->listSites($base + ['conditional' => true], $file, $data, array_slice($positions, $question + 1, $colon - $question - 1), $depth + 1);
            $this->listSites($base + ['conditional' => true], $file, $data, array_slice($positions, $colon + 1), $depth + 1);
            return;
        }
        if ($depth < self::MAX_DEPTH && count($positions) > 2 && $tokens[$positions[0]]->id === T_STRING && strtolower($tokens[$positions[0]]->text) === 'array_merge' && $tokens[$positions[1]]->text === '(' && ($data['match'][$positions[1]] ?? null) === $last) {
            foreach (self::callArguments($data, $positions[1]) as $argument) {
                $this->listSites($base, $file, $data, $argument, $depth + 1);
            }
            return;
        }
        $value = $this->element($file, $data, $positions, 0);
        if ($value['kind'] === 'list') {
            foreach ((array) $value['value'] as $k => $item) {
                $this->addSite($base, $this->text($data, $positions) . "[{$k}]", ['kind' => 'string', 'value' => $item, 'at' => $value['at'] ?? null]);
            }
            return;
        }
        $this->addSite($base, $this->text($data, $positions), $value['kind'] === 'dynamic' ? $value : ['kind' => 'dynamic', 'reason' => 'se esperaba una lista']);
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $data
     * @param array<int,int[]> $arguments
     * @param array{mode:string,list:bool,library:?string,reason:?string} $function
     * @return void
     */
    private function importSite(array $base, array $data, array $arguments, array $function): void
    {
        $base['type'] = null;
        if ($base['function'] !== self::IMPORT_FUNCTION) {
            $written = $base['function'] . '(' . $this->text($data, $arguments[0] ?? []) . ')';
            $value = $function['library'] !== null ? ['kind' => 'library', 'value' => $function['library']] : ['kind' => 'dynamic', 'reason' => (string) $function['reason']];
            $this->addSite($base, $written, $value);
            return;
        }
        $first = $arguments[0] ?? [];
        $value = $first !== [] ? $this->element((string) $base['file'], $data, $first, 0) : ['kind' => 'dynamic', 'reason' => 'sin nombre de librería'];
        $this->addSite($base, $this->text($data, $first), $value['kind'] === 'string' ? ['kind' => 'library', 'value' => $value['value']] : ($value['kind'] === 'dynamic' ? $value : ['kind' => 'dynamic', 'reason' => 'el nombre de la librería no es una cadena']));
    }

    /**
     * Clasifica un valor evaluado y añade el sitio.
     *
     * @param array<string,mixed> $base
     * @param string $written
     * @param array<string,mixed> $value
     * @return void
     */
    private function addSite(array $base, string $written, array $value): void
    {
        $site = ['id' => count($this->sites)] + $base + ['written' => AtlasSecrets::url(AtlasSecrets::hideValues($written)), 'precision' => self::DYNAMIC, 'resolved' => null, 'exists' => null];
        if (is_string($value['at'] ?? null)) {
            $site['at'] = $value['at'];
        }
        if (is_string($value['via'] ?? null)) {
            $site['via'] = $value['via'];
        }
        $kind = (string) $value['kind'];
        if ($kind === 'library') {
            $name = (string) $value['value'];
            $site['precision'] = self::LIBRARY;
            $site['resolved'] = $name;
            $site['exists'] = $this->catalog['read'] ? isset($this->libraries[$name]) : null;
            if ($site['exists'] === false) {
                $site['reason'] = 'la librería no está en ' . self::CATALOG_FILE;
            } elseif ($site['exists'] === null) {
                $site['reason'] = (string) $this->catalog['reason'];
            }
        } elseif ($kind === 'string') {
            $site = $this->classifyString($site, (string) $value['value']);
        } elseif ($kind === 'static') {
            $site = $this->classifyStatic($site, $value);
        } elseif ($kind === 'list') {
            $site['reason'] = 'se esperaba un activo y es una lista';
        } else {
            $site['reason'] = (string) ($value['reason'] ?? 'no se lee por tokens');
        }
        $this->sites[] = $site;
    }

    /**
     * @param array<string,mixed> $site
     * @param string $value
     * @return array<string,mixed>
     */
    private function classifyString(array $site, string $value): array
    {
        if ($value === '') {
            $site['reason'] = 'una cadena vacía: la función la descarta';
            return $site;
        }
        if (self::isExternal($value)) {
            $site['precision'] = self::EXTERNAL;
            $site['resolved'] = AtlasSecrets::url($value);
            return $site;
        }
        $path = self::normalizePath($value);
        if ($path === null) {
            $site['reason'] = self::OUTSIDE_ROOT . ': ' . SymbolIndex::printable(mb_substr($value, 0, 120));
            return $site;
        }
        $site['precision'] = self::FILE;
        $site['resolved'] = $path;
        $site['exists'] = is_file($this->root . '/' . $path);
        return $site;
    }

    /**
     * Un `XRoutes::staticRoute(segmento)`: el archivo de la carpeta que nombra ese staticRoute() o, si no es un archivo,
     * la ruta registrada que lo sirve.
     *
     * @param array<string,mixed> $site
     * @param array<string,mixed> $value
     * @return array<string,mixed>
     */
    private function classifyStatic(array $site, array $value): array
    {
        $method = (string) $value['method'];
        $owner = (string) $value['class'];
        $segment = (string) $value['segment'];
        $site['via'] = $method;
        $dir = $this->staticDir($method);
        if ($dir['dir'] === null) {
            $site['reason'] = (string) $dir['reason'];
            return $site;
        }
        $path = self::normalizePath($dir['dir'] . '/' . $segment);
        if ($path === null) {
            $site['reason'] = self::OUTSIDE_ROOT . ': ' . SymbolIndex::printable(mb_substr($segment, 0, 120));
            return $site;
        }
        if ($segment !== '' && is_file($this->root . '/' . $path)) {
            $site['precision'] = self::FILE;
            $site['resolved'] = $path;
            $site['exists'] = true;
            return $site;
        }
        if ($this->routes === null) {
            $site['precision'] = self::ROUTE_UNCHECKED;
            $site['resolved'] = $segment;
            $site['reason'] = "no es un archivo de {$dir['dir']} y no se pasaron las rutas: sin cotejar";
            return $site;
        }
        $route = $this->routes[$owner]['route'] ?? null;
        if (!is_string($route)) {
            $site['precision'] = self::ROUTE;
            $site['reason'] = "no es un archivo de {$dir['dir']} y {$owner} no tiene su ruta registrada (con el módulo apagado staticRoute() da una cadena vacía)";
            return $site;
        }
        $url = rtrim(str_replace(self::CATCH_ALL, '', $route), '/') . '/' . ltrim($segment, '/');
        foreach ($this->routes as $name => $candidate) {
            if (trim((string) $candidate['route'], '/') === trim($url, '/')) {
                $site['precision'] = self::ROUTE;
                $site['resolved'] = $name;
                $site['exists'] = true;
                $site['route'] = $name;
                $site['url'] = $url;
                return $site;
            }
        }
        $site['precision'] = self::FILE;
        $site['resolved'] = $path;
        $site['exists'] = false;
        $site['reason'] = "no es un archivo de {$dir['dir']} ni casa con el patrón de una ruta registrada ({$url})";
        return $site;
    }

    /**
     * La carpeta que un staticRoute() pasa a staticRouteModulesResolver: `__DIR__`, `dirname(__DIR__[, n])` y literales.
     *
     * @param string $method
     * @return array{dir:?string,reason:?string}
     */
    private function staticDir(string $method): array
    {
        if (isset($this->staticDirs[$method])) {
            return $this->staticDirs[$method];
        }
        $result = ['dir' => null, 'reason' => "{$method}() no pasa una carpeta legible a " . self::STATIC_RESOLVER];
        $symbol = $this->graph->symbol($method);
        $file = is_array($symbol) ? (string) $symbol['file'] : '';
        $data = $file !== '' ? $this->fileData($file) : null;
        if ($data !== null && is_array($symbol)) {
            $tokens = $data['tokens'];
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                if ($tokens[$i]->line < (int) $symbol['line'] || $tokens[$i]->line > (int) $symbol['endLine']) {
                    continue;
                }
                if ($tokens[$i]->id !== T_CONSTANT_ENCAPSED_STRING || self::unquote($tokens[$i]->text) !== self::STATIC_RESOLVER) {
                    continue;
                }
                $close = TokenIndex::nextSignificant($tokens, $i);
                $open = $close !== null ? TokenIndex::nextSignificant($tokens, $close) : null;
                if ($open === null || $tokens[$open]->text !== '(' || !isset($data['match'][$open])) {
                    break;
                }
                $arguments = self::callArguments($data, $open);
                $dir = isset($arguments[2]) ? $this->dirValue($data, $arguments[2], dirname($file)) : null;
                if ($dir !== null) {
                    $normalized = self::normalizePath($dir);
                    $result = $normalized !== null ? ['dir' => $normalized, 'reason' => null] : ['dir' => null, 'reason' => self::OUTSIDE_ROOT . ': ' . $dir];
                }
                break;
            }
        }
        $this->staticDirs[$method] = $result;
        return $result;
    }

    /**
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @param string $directory La carpeta del archivo, relativa a $root.
     * @return string|null
     */
    private function dirValue(array $data, array $positions, string $directory): ?string
    {
        $tokens = $data['tokens'];
        $value = '';
        foreach (self::splitTopLevel($data, $positions, '.') as $part) {
            $first = $part !== [] ? $tokens[$part[0]] : null;
            if ($first === null) {
                return null;
            }
            if (count($part) === 1 && $first->id === T_DIR) {
                $value .= $directory;
            } elseif (count($part) === 1 && $first->id === T_CONSTANT_ENCAPSED_STRING) {
                $value .= self::unquote($first->text);
            } elseif ($first->id === T_STRING && strtolower($first->text) === 'dirname' && count($part) >= 4 && $tokens[$part[2]]->id === T_DIR) {
                $levels = count($part) === 6 && $tokens[$part[4]]->id === T_LNUMBER ? (int) $tokens[$part[4]]->text : (count($part) === 4 ? 1 : 0);
                if ($levels < 1) {
                    return null;
                }
                $value .= dirname($directory, $levels);
            } else {
                return null;
            }
        }
        return $value;
    }

    //──── Evaluación de un argumento ────────────────────────────────────────────────────────────────

    /**
     * Lo que da una expresión de activo: {kind: string|list|static|dynamic, value?, reason?, at?, via?, …}.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @param int $depth
     * @return array<string,mixed>
     */
    private function element(string $file, array $data, array $positions, int $depth): array
    {
        if ($positions === []) {
            return ['kind' => 'dynamic', 'reason' => 'vacía'];
        }
        if ($depth > self::MAX_DEPTH) {
            return ['kind' => 'dynamic', 'reason' => 'demasiadas indirecciones'];
        }
        $tokens = $data['tokens'];
        $first = $tokens[$positions[0]];
        $last = (int) end($positions);
        $count = count($positions);
        if ($count === 1 && $first->id === T_CONSTANT_ENCAPSED_STRING) {
            return ['kind' => 'string', 'value' => self::unquote($first->text)];
        }
        if ($first->text === '(' && ($data['match'][$positions[0]] ?? null) === $last) {
            return $this->element($file, $data, array_slice($positions, 1, -1), $depth + 1);
        }
        $parts = self::splitTopLevel($data, $positions, '.');
        if (count($parts) > 1) {
            $value = '';
            foreach ($parts as $part) {
                $piece = $this->element($file, $data, $part, $depth + 1);
                if ($piece['kind'] !== 'string') {
                    return ['kind' => 'dynamic', 'reason' => 'un trozo de la concatenación no es una cadena: ' . $this->text($data, $part)];
                }
                $value .= (string) $piece['value'];
            }
            return ['kind' => 'string', 'value' => $value];
        }
        $call = $this->callTarget($file, $data, $positions, $depth);
        if ($call !== null) {
            return $call;
        }
        return $this->expression($file, $positions);
    }

    /**
     * Una llamada `X::m(…)`, `$this->m(…)` o `f(…)` que es toda la expresión: staticRoute() o un método con un solo return.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @param int $depth
     * @return array<string,mixed>|null null si la expresión no es una llamada.
     */
    private function callTarget(string $file, array $data, array $positions, int $depth): ?array
    {
        $tokens = $data['tokens'];
        $last = (int) end($positions);
        $count = count($positions);
        if ($count < 3 || $tokens[$last]->text !== ')') {
            return null;
        }
        $open = $data['back'][$last] ?? null;
        $nameAt = array_search($open, $positions, true);
        if (!is_int($nameAt) || $nameAt < 1 || !in_array($tokens[$positions[$nameAt - 1]]->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            return null;
        }
        //Toda la expresión es la llamada: nada antes, o un receptor y `::` o `->`.
        $prefix = array_slice($positions, 0, $nameAt - 1);
        if ($prefix !== [] && (count($prefix) !== 2 || !in_array($tokens[$prefix[1]]->id, [T_DOUBLE_COLON, T_OBJECT_OPERATOR], true) || !in_array($tokens[$prefix[0]]->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC, T_VARIABLE], true))) {
            return null;
        }
        $nameToken = $tokens[$positions[$nameAt - 1]];
        $method = strtolower(ltrim($nameToken->text, '\\'));
        $edge = $this->edgeAt($file, $nameToken->line, $method, $data, $positions[$nameAt - 1]);
        if ($edge === null || !is_string($edge['to']) || ($edge['precision'] ?? '') !== CallGraph::EXACT) {
            return ['kind' => 'dynamic', 'reason' => "la llamada a {$nameToken->text}() no se resuelve a un símbolo de src/app"];
        }
        $target = (string) $edge['to'];
        $symbol = $this->graph->symbol($target);
        if ($method === self::STATIC_ROUTE_METHOD && is_array($symbol) && isset($symbol['owner'])) {
            $arguments = self::callArguments($data, (int) $open);
            $segment = isset($arguments[0]) ? $this->element($file, $data, $arguments[0], $depth + 1) : ['kind' => 'string', 'value' => ''];
            if ($segment['kind'] !== 'string') {
                return ['kind' => 'dynamic', 'reason' => 'el segmento de staticRoute() no se resuelve: ' . ($segment['reason'] ?? ''), 'via' => $target];
            }
            return ['kind' => 'static', 'method' => $target, 'class' => (string) $symbol['owner'], 'segment' => (string) $segment['value']];
        }
        if (!is_array($symbol)) {
            return ['kind' => 'dynamic', 'reason' => "{$target} no es un símbolo de src/app"];
        }
        $return = $this->singleReturn($symbol);
        if ($return === null) {
            return ['kind' => 'dynamic', 'reason' => "{$target}() no tiene un único return que leer", 'via' => $target];
        }
        $targetFile = (string) $symbol['file'];
        $targetData = $this->fileData($targetFile);
        if ($targetData === null) {
            return ['kind' => 'dynamic', 'reason' => "{$targetFile} no se lee", 'via' => $target];
        }
        $value = $this->element($targetFile, $targetData, $return, $depth + 1);
        $value['via'] = $target;
        if ($value['kind'] !== 'dynamic' && !isset($value['at'])) {
            $value['at'] = $targetFile . ':' . $targetData['tokens'][$return[0]]->line;
        }
        return $value;
    }

    /**
     * Lo que Expression da de una expresión escalar o de una lista de cadenas.
     *
     * @param string $file
     * @param int[] $positions
     * @return array<string,mixed>
     */
    private function expression(string $file, array $positions): array
    {
        if ($this->tokens === null) {
            return ['kind' => 'dynamic', 'reason' => 'no es un literal y no hay índice de tokens para Expression'];
        }
        $result = Expression::evaluate($this->tokens, $file, $positions[0], (int) end($positions) + 1);
        $at = $result['at']['file'] . ':' . $result['at']['line'];
        if (!$result['resolved']) {
            return ['kind' => 'dynamic', 'reason' => (string) ($result['reason'] ?? 'no se resuelve')];
        }
        if (is_string($result['value'])) {
            return $result['value'] === Expression::HIDDEN ? ['kind' => 'dynamic', 'reason' => 'un valor con nombre de secreto'] : ['kind' => 'string', 'value' => $result['value'], 'at' => $at];
        }
        if (is_array($result['value']) && array_filter($result['value'], fn(mixed $item): bool => !is_string($item)) === []) {
            return ['kind' => 'list', 'value' => array_values($result['value']), 'at' => $at];
        }
        return ['kind' => 'dynamic', 'reason' => 'el valor no es una cadena ni una lista de cadenas'];
    }

    /**
     * La expresión del único return de una función o un método (sin contar los de sus closures), o null.
     *
     * @param array<string,mixed> $symbol
     * @return int[]|null
     */
    private function singleReturn(array $symbol): ?array
    {
        $data = $this->fileData((string) $symbol['file']);
        if ($data === null) {
            return null;
        }
        $tokens = $data['tokens'];
        $count = count($tokens);
        $from = (int) $symbol['line'];
        $to = (int) $symbol['endLine'];
        $body = null;
        for ($i = 0; $i < $count && $body === null; $i++) {
            if ($tokens[$i]->id !== T_FUNCTION || $tokens[$i]->line < $from || $tokens[$i]->line > $to) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                if ($tokens[$j]->text === ';') {
                    break;
                }
                if ($tokens[$j]->text === '{' && isset($data['match'][$j])) {
                    $body = [$j, (int) $data['match'][$j]];
                    break;
                }
                if (isset($data['match'][$j]) && $tokens[$j]->text === '(') {
                    $j = (int) $data['match'][$j];
                }
            }
        }
        if ($body === null) {
            return null;
        }
        $returns = [];
        for ($i = $body[0] + 1; $i < $body[1]; $i++) {
            $id = $tokens[$i]->id;
            if ($id === T_FUNCTION) {
                //Lo de una closure no es el return del método: se salta su cuerpo.
                for ($j = $i + 1; $j < $body[1]; $j++) {
                    if ($tokens[$j]->text === '{' && isset($data['match'][$j])) {
                        $i = (int) $data['match'][$j];
                        break;
                    }
                    if ($tokens[$j]->text === '(' && isset($data['match'][$j])) {
                        $j = (int) $data['match'][$j];
                    }
                }
                continue;
            }
            if ($id === T_FN) {
                for ($j = $i + 1; $j < $body[1]; $j++) {
                    if ($tokens[$j]->id === T_DOUBLE_ARROW) {
                        $i = $this->statementEnd($data, $j + 1) - 1;
                        break;
                    }
                }
                continue;
            }
            if ($id === T_RETURN) {
                $returns[] = $i;
            }
        }
        if (count($returns) !== 1) {
            return null;
        }
        $positions = self::significant($data, $returns[0] + 1, $this->statementEnd($data, $returns[0]));
        return $positions !== [] ? $positions : null;
    }

    //──── Tokens ────────────────────────────────────────────────────────────────────────────────────

    /**
     * La arista de esa línea que llama a ese nombre, contando las que hay antes en la misma línea.
     *
     * @param string $file
     * @param int $line
     * @param string $name En minúsculas.
     * @param array<string,mixed> $data
     * @param int $position La posición del nombre.
     * @return array<string,mixed>|null
     */
    private function edgeAt(string $file, int $line, string $name, array $data, int $position): ?array
    {
        $occurrence = 0;
        foreach ($data['tokens'] as $i => $token) {
            if ($i >= $position) {
                break;
            }
            if ($token->line === $line && in_array($token->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && self::shortName($token->text) === $name) {
                $next = TokenIndex::nextSignificant($data['tokens'], $i);
                if ($next !== null && $data['tokens'][$next]->text === '(') {
                    $occurrence++;
                }
            }
        }
        $found = 0;
        foreach ($this->byAt[$file . ':' . $line] ?? [] as $edge) {
            $edgeName = strtolower(is_string($edge['method'] ?? null) ? $edge['method'] : self::shortName((string) ($edge['written'] ?? '')));
            if ($edgeName !== $name) {
                continue;
            }
            if ($found === $occurrence) {
                return $edge;
            }
            $found++;
        }
        return null;
    }

    /**
     * El `(` de la llamada número $occurrence a $name en esa línea, o null.
     *
     * @param array<string,mixed> $data
     * @param int $line
     * @param string $name En minúsculas.
     * @param int $occurrence
     * @return int|null
     */
    private function callOpen(array $data, int $line, string $name, int $occurrence): ?int
    {
        $tokens = $data['tokens'];
        $seen = 0;
        foreach ($tokens as $i => $token) {
            if ($token->line !== $line || !in_array($token->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) || strtolower(ltrim($token->text, '\\')) !== $name) {
                continue;
            }
            $before = TokenIndex::previousSignificant($tokens, $i);
            if ($before !== null && in_array($tokens[$before]->id, [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW], true)) {
                continue;
            }
            $next = TokenIndex::nextSignificant($tokens, $i);
            if ($next === null || $tokens[$next]->text !== '(' || !isset($data['match'][$next])) {
                continue;
            }
            if ($seen === $occurrence) {
                return $next;
            }
            $seen++;
        }
        return null;
    }

    /**
     * Los argumentos de una llamada, por posición (las posiciones significativas de cada uno).
     *
     * @param array<string,mixed> $data
     * @param int $open
     * @return array<int,int[]>
     */
    private static function callArguments(array $data, int $open): array
    {
        $inner = self::significant($data, $open + 1, (int) $data['match'][$open]);
        if ($inner === []) {
            return [];
        }
        $result = [];
        foreach (self::splitTopLevel($data, $inner, ',') as $positions) {
            if (count($positions) > 2 && $data['tokens'][$positions[1]]->text === ':' && $data['tokens'][$positions[0]]->id === T_STRING) {
                $positions = array_slice($positions, 2);
            }
            $result[] = $positions;
        }
        return $result;
    }

    /**
     * Lo de dentro de un arreglo literal (`[...]` o `array(...)`), o null si las posiciones no son uno entero.
     *
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @return int[]|null
     */
    private function arrayInner(array $data, array $positions): ?array
    {
        if ($positions === []) {
            return null;
        }
        $tokens = $data['tokens'];
        $first = $positions[0];
        $last = (int) end($positions);
        if ($tokens[$first]->text === '[' && ($data['match'][$first] ?? null) === $last) {
            return array_slice($positions, 1, -1);
        }
        if ($tokens[$first]->id === T_ARRAY && count($positions) > 2 && $tokens[$positions[1]]->text === '(' && ($data['match'][$positions[1]] ?? null) === $last) {
            return array_slice($positions, 2, -1);
        }
        return null;
    }

    /**
     * El `;` (o el cierre de la llave que contiene) que acaba la sentencia que empieza en $from.
     *
     * @param array<string,mixed> $data
     * @param int $from
     * @return int
     */
    private function statementEnd(array $data, int $from): int
    {
        $tokens = $data['tokens'];
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            if (isset($data['match'][$i])) {
                $i = (int) $data['match'][$i];
                continue;
            }
            $text = $tokens[$i]->id < 256 ? $tokens[$i]->text : '';
            if ($text === ';' || ($i > $from && in_array($text, [')', ']', '}', ','], true))) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * Los tokens de un archivo de $root con sus pares de paréntesis, corchetes y llaves.
     *
     * @param string $file
     * @return array{tokens:\PhpToken[],match:array<int,int>,back:array<int,int>}|null
     */
    private function fileData(string $file): ?array
    {
        if (array_key_exists($file, $this->files)) {
            return $this->files[$file];
        }
        if (count($this->files) >= self::FILE_CACHE_SIZE) {
            array_shift($this->files);
        }
        $code = is_file($this->root . '/' . $file) ? @file_get_contents($this->root . '/' . $file) : false;
        if (!is_string($code)) {
            $this->files[$file] = null;
            return null;
        }
        $tokens = \PhpToken::tokenize($code);
        $match = [];
        $back = [];
        $stack = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = $token->id < 256 ? $token->text : '';
            if ($text === '(' || $text === '[' || $text === '{' || in_array($token->id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true)) {
                $stack[] = $i;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $open = array_pop($stack);
                if ($open !== null) {
                    $match[$open] = $i;
                    $back[$i] = $open;
                }
            }
        }
        $this->files[$file] = ['tokens' => $tokens, 'match' => $match, 'back' => $back];
        return $this->files[$file];
    }

    /**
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
     * Las posiciones de primer nivel, con su índice en la lista.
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
            if ($i > $skipUntil && $data['tokens'][$i]->id < 256 && $data['tokens'][$i]->text === $separator) {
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
     * @param array<string,mixed> $data
     * @param int[] $positions
     * @return string
     */
    private function text(array $data, array $positions): string
    {
        if ($positions === []) {
            return '';
        }
        $text = '';
        for ($i = $positions[0]; $i <= (int) end($positions); $i++) {
            $text .= $data['tokens'][$i]->text;
        }
        return SymbolIndex::printable(trim((string) preg_replace('/\s+/', ' ', $text)));
    }

    //──── Utilidades puras ──────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $site
     * @return bool
     */
    private static function isMissing(array $site): bool
    {
        return ($site['exists'] ?? null) === false;
    }

    /**
     * @param string $text
     * @param int $line
     * @param string $reason
     * @return array<string,mixed>
     */
    private static function dynamicEntry(string $text, int $line, string $reason): array
    {
        return ['dynamic' => true, 'text' => AtlasSecrets::hideValues($text), 'line' => $line, 'reason' => $reason];
    }

    /**
     * @param string $value
     * @return bool
     */
    private static function isExternal(string $value): bool
    {
        return preg_match('#^(?:https?:)?//#i', $value) === 1;
    }

    /**
     * La ruta relativa a $root sin consulta ni fragmento, o null si sale de él.
     *
     * @param string $value
     * @return string|null
     */
    private static function normalizePath(string $value): ?string
    {
        $value = (string) preg_replace('/[?#].*$/s', '', $value);
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $value)) as $part) {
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
     * @param string $text Un T_CONSTANT_ENCAPSED_STRING.
     * @return string
     */
    private static function unquote(string $text): string
    {
        $inner = mb_substr($text, 1, -1);
        return $text[0] === "'" ? strtr($inner, ["\\'" => "'", '\\\\' => '\\']) : stripcslashes($inner);
    }

    /**
     * @param string $name `\Ns\f`, `Clase::m` o `$this->m`.
     * @return string En minúsculas, lo último.
     */
    private static function shortName(string $name): string
    {
        $name = (string) preg_replace('/^.*(?:::|->|\\\\)/', '', $name);
        return strtolower($name);
    }

    /**
     * @param string $at archivo:línea
     * @return array{0:string,1:int}
     */
    private static function splitAt(string $at): array
    {
        $colon = (int) strrpos($at, ':');
        return [mb_substr($at, 0, $colon), (int) mb_substr($at, $colon + 1)];
    }

    //──── Resultado ─────────────────────────────────────────────────────────────────────────────────

    /**
     * @param float $milliseconds
     * @return array<string,mixed>
     */
    private function result(float $milliseconds): array
    {
        $byPrecision = array_fill_keys(self::PRECISIONS, 0);
        $byMode = [self::MODE_ACCUMULATE => 0, self::MODE_REPLACE => 0, self::MODE_IMPORT => 0];
        $byFunction = [];
        $missing = [];
        $unresolved = [];
        $checked = 0;
        $existing = 0;
        foreach ($this->sites as $site) {
            $byPrecision[(string) $site['precision']]++;
            $byMode[(string) $site['mode']]++;
            $byFunction[(string) $site['function']] = ($byFunction[(string) $site['function']] ?? 0) + 1;
            if ($site['resolved'] === null) {
                $unresolved[] = $site;
            }
            if (is_bool($site['exists'])) {
                $checked++;
                $existing += $site['exists'] ? 1 : 0;
            }
            if (self::isMissing($site)) {
                $missing[] = ['kind' => 'sitio'] + $site;
            }
        }
        ksort($byFunction);
        $libraryFiles = 0;
        $libraryExisting = 0;
        $libraryDynamic = 0;
        foreach ($this->libraries as $name => $library) {
            $lists = [];
            foreach ($library['lists'] as $type => $entries) {
                $lists[(string) $type] = $entries;
            }
            foreach ($library['plugins'] as $plugin => $pluginLists) {
                foreach ($pluginLists as $type => $entries) {
                    $lists["plugins.{$plugin}.{$type}"] = $entries;
                }
            }
            foreach ($lists as $list => $entries) {
                foreach ($entries as $entry) {
                    if (!empty($entry['dynamic'])) {
                        $libraryDynamic++;
                        continue;
                    }
                    if (is_bool($entry['exists'] ?? null)) {
                        $libraryFiles++;
                        $libraryExisting += $entry['exists'] ? 1 : 0;
                        if ($entry['exists'] === false) {
                            $missing[] = ['kind' => 'librería', 'library' => $name, 'list' => $list, 'file' => self::CATALOG_FILE, 'line' => $entry['line'], 'resolved' => $entry['value']];
                        }
                    }
                }
            }
        }
        $total = count($this->sites);
        return [
            'sites' => $this->sites,
            'libraries' => $this->libraries,
            'catalog' => $this->catalog,
            'byPrecision' => $byPrecision,
            'missing' => $missing,
            'unresolved' => $unresolved,
            'notSeen' => $this->notSeen,
            'emptyLists' => $this->emptyLists,
            'coverage' => [
                'calls' => $this->calls,
                'sites' => $total,
                'resolved' => $total - count($unresolved),
                'existence' => ['checked' => $checked, 'exist' => $existing],
                'byMode' => $byMode,
                'byFunction' => $byFunction,
                'precision' => $byPrecision,
                'libraries' => ['total' => count($this->libraries), 'files' => $libraryFiles, 'exist' => $libraryExisting, 'dynamic' => $libraryDynamic],
                'notSeen' => count($this->notSeen),
                'emptyLists' => count($this->emptyLists),
                'routesChecked' => $this->routes !== null,
            ],
            'milliseconds' => round($milliseconds, 1),
        ];
    }
}
