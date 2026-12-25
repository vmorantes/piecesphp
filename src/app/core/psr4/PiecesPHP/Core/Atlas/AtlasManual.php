<?php

/**
 * AtlasManual.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * AtlasManual - El manual del código (ADR 0091, R6b): capítulos que enseñan el framework en orden sobre un módulo real,
 * generados desde los mismos datos que el mapa. El primero, «Un módulo de verdad: Publicaciones».
 *
 * collect() reúne los datos de Publicaciones (module_off, route_explain, view, writes, Flow, las opciones y los textos);
 * build() es puro: recibe esos datos y devuelve las páginas (ruta relativa a manual/ => Markdown), las mismas bytes para
 * los mismos datos. La única prosa son los títulos y las frases fijas de PAGES y la primera frase del docblock de cada
 * símbolo; lo demás son datos. Cada enlace apunta a otra página del manual o a una página del mapa que existe
 * (mapPages), y nunca sale un valor de configuración ni el cuerpo de una vista.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AtlasManual
{
    /**
     * La carpeta del manual dentro de la del mapa (las rutas de build() son relativas a ella).
     */
    const ROOT = 'manual';

    const MODULE = 'Publications';

    const MODULE_DIR = 'app/classes/Publications';

    const CHAPTER = '01-un-modulo';

    const NOT_APPLICABLE = 'No aplica: este proyecto no tiene el módulo Publicaciones.';

    const README = 'README.md';

    const CHAPTER_README = self::CHAPTER . '/README.md';

    const PAGE_ENTER = self::CHAPTER . '/01-entrar.md';

    const PAGE_PAINT = self::CHAPTER . '/02-pintar.md';

    const PAGE_ASSETS = self::CHAPTER . '/03-estaticos.md';

    const PAGE_SAVE = self::CHAPTER . '/04-guardar.md';

    const PAGE_READ = self::CHAPTER . '/05-leer-y-traducir.md';

    const PAGE_OFF = self::CHAPTER . '/06-apagar.md';

    /**
     * Página => [título, frase]: los textos fijos, literales.
     */
    const PAGES = [
        self::README => ['El manual del código', 'Capítulos que enseñan el framework en orden, sobre un módulo real. Cada dato sale del código de esta instalación: si el código cambia, el capítulo cambia con él.'],
        self::CHAPTER_README => ['Un módulo de verdad: Publicaciones', 'Un módulo completo de principio a fin: cómo se entra, qué se pinta, qué carga, qué guarda, qué textos usa y qué pasa al apagarlo.'],
        self::PAGE_ENTER => ['Entrar: las rutas y quién puede usarlas', 'Cada pantalla es una ruta, y el nombre de la ruta es su permiso.'],
        self::PAGE_PAINT => ['Pintar: las vistas y sus datos', 'Qué vista pinta cada ruta, qué datos recibe y de dónde salen.'],
        self::PAGE_ASSETS => ['Cargar: hojas de estilo, scripts y librerías', 'Qué archivos carga cada pantalla, cuáles son del módulo y cuáles del framework.'],
        self::PAGE_SAVE => ['Guardar: lo que escribe en la base', 'Qué tablas escribe cada acción, y qué pasa después por los eventos.'],
        self::PAGE_READ => ['Leer y traducir: opciones y textos', 'Qué opciones de configuración lee el módulo y de dónde salen sus textos.'],
        self::PAGE_OFF => ['Apagar: el interruptor del módulo', 'Qué desaparece cuando el módulo se apaga.'],
    ];

    const NOT_SEEN_TITLE = 'Lo que el mapa no ve';

    const NOT_SEEN_PHRASE = 'Lo que el código decide al ejecutarse y el mapa no puede seguir. Cada línea dice dónde está y por qué.';

    /**
     * Qué no visto va en qué página, por su clase (`what` de Flow; «activo» es el motivo de un activo dinámico). Lo que
     * no está aquí (llamada, profundidad, flujo, universo…) es del recorrido entero: va en 01-entrar.
     */
    const NOT_SEEN_PAGES = [
        'vistas' => self::PAGE_PAINT,
        'activo' => self::PAGE_ASSETS,
        'escritura' => self::PAGE_SAVE,
        'evento' => self::PAGE_SAVE,
        'escuchador' => self::PAGE_SAVE,
        'opción' => self::PAGE_READ,
    ];

    const CHAPTER_PAGES = [self::PAGE_ENTER, self::PAGE_PAINT, self::PAGE_ASSETS, self::PAGE_SAVE, self::PAGE_READ, self::PAGE_OFF];

    /**
     * La clase del lote D (`flow`): sin ella no hay activos ni eventos, y collect() lo dice en flowReason.
     */
    const FLOW_CLASS = 'PiecesPHP\\Core\\Atlas\\Flow';

    /**
     * La vía de una escritura alcanzada por llamadas (Flow::VIA_CALL; sin Flow, todas lo son).
     */
    const THROUGH_CALL = 'llamada';

    const FLOW_DEPTH = 3;

    /**
     * Cómo usa el módulo una opción, en el orden en que se listan.
     */
    const OPTION_USES = ['declared' => 'declara', 'defaults' => 'valor de fábrica', 'reads' => 'lee', 'writes' => 'escribe'];

    private function __construct()
    {
    }

    //──── Datos ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Los datos de Publicaciones desde el mapa: el interruptor (module_off), cada ruta registrada del módulo
     * (route_explain, el docblock de quien la atiende, view, writes y Flow), las opciones y los textos que usan los
     * archivos del módulo, las líneas de cada archivo citado y las páginas que el mapa genera. Sin el módulo,
     * `applies` es false y solo van las páginas del mapa.
     *
     * @param array<string,mixed>|null $sources Lo que se pasa tal cual a Flow::trace().
     * @return array<string,mixed>
     */
    public static function collect(?array $sources = null): array
    {
        $src = rtrim(str_replace('\\', '/', basepath('')), '/');
        $registry = get_routes();
        $registry = is_array($registry) ? $registry : [];
        $collected = [
            'module' => self::MODULE,
            'moduleDir' => self::MODULE_DIR,
            'applies' => false,
            'reason' => null,
            'flowReason' => null,
            'switch' => null,
            'routes' => [],
            'options' => [],
            'texts' => [],
            'files' => [],
            'mapPages' => self::mapPages(array_map('strval', array_keys($registry))),
        ];
        $module = is_dir($src . '/' . self::MODULE_DIR) ? Atlas::moduleOff(self::MODULE) : null;
        if ($module === null || isset($module['candidates'])) {
            $collected['reason'] = $module === null ? 'sin la carpeta ' . self::MODULE_DIR . ' o sin interruptor' : 'varios interruptores casan con ' . self::MODULE;
            return $collected;
        }
        $collected['applies'] = true;
        $collected['switch'] = [
            'key' => (string) $module['switch'],
            'routesClass' => $module['routesClass'] ?? null,
            'declaredAt' => $module['declaredAt'] ?? null,
            'origin' => $module['origin'] ?? null,
            'sites' => (array) ($module['sites']['items'] ?? []),
        ];
        $flowExists = class_exists(self::FLOW_CLASS);
        if (!$flowExists) {
            $collected['flowReason'] = 'la clase ' . self::FLOW_CLASS . ' no existe: sin activos ni eventos';
        }
        $graph = AtlasStore::app()->graph();
        $names = array_map('strval', (array) ($module['registered']['items'] ?? []));
        sort($names, \SORT_STRING);
        foreach ($names as $name) {
            if (!isset($registry[$name])) {
                continue;
            }
            $collected['routes'][$name] = self::collectRoute($name, $registry[$name], $graph, $flowExists, $sources);
        }
        $collected['options'] = self::collectOptions();
        $collected['texts'] = self::collectTexts();
        $collected['files'] = self::lineCounts($src, self::locations(self::build($collected)));
        return $collected;
    }

    /**
     * Una ruta del módulo: lo de route_explain, quién la atiende con su docblock, las vistas, las escrituras y lo de Flow.
     *
     * @param string $name
     * @param array<string,mixed> $entry Su entrada de get_routes().
     * @param CallGraph $graph
     * @param bool $flowExists
     * @param array<string,mixed>|null $sources
     * @return array<string,mixed>
     */
    private static function collectRoute(string $name, array $entry, CallGraph $graph, bool $flowExists, ?array $sources): array
    {
        $explained = Atlas::routeExplain($name) ?? [];
        $handler = null;
        $controller = $entry['controller'] ?? null;
        if (is_string($controller) && preg_match('/^([\w\\\\]+)::?(\w+)$/', $controller, $match) === 1) {
            $handler = $graph->canonicalId($match[1] . '::' . $match[2]);
            if ($handler === null) {
                $type = $graph->typeId($match[1]);
                $handler = $type !== null ? $graph->findMethod($type, $match[2]) : null;
            }
        }
        $symbol = $handler !== null ? $graph->symbol($handler) : null;
        $granted = [];
        foreach ((array) ($explained['types'] ?? []) as $type) {
            $granted[(string) ($type['name'] ?? $type['userType'] ?? '')] = ($type['granted'] ?? false) === true;
        }
        $views = [];
        $viewAnswer = Atlas::view(null, null, null, $name);
        foreach ((array) ($viewAnswer['views'] ?? []) as $view) {
            $views[] = [
                'file' => (string) ($view['file'] ?? ''),
                'kind' => (string) ($view['kind'] ?? ''),
                'owner' => (string) ($view['owner'] ?? ''),
                'renderedAt' => array_map('strval', (array) ($view['reachedBy'] ?? [])),
                'data' => array_values(array_unique(array_map(fn(mixed $item): string => (string) ($item['variable'] ?? ''), (array) ($view['data']['items'] ?? [])))),
                'groups' => array_map('strval', array_keys((array) ($view['texts']['byGroup'] ?? []))),
            ];
        }
        foreach ((array) ($viewAnswer['nested']['items'] ?? []) as $nested) {
            $views[] = ['file' => (string) ($nested['file'] ?? ''), 'kind' => '', 'owner' => '', 'renderedAt' => array_map('strval', (array) ($nested['reachedBy'] ?? [])), 'data' => [], 'groups' => [], 'depth' => (int) ($nested['depth'] ?? 0)];
        }
        $writes = [];
        $notSeen = [];
        $written = Atlas::writes($name) ?? [];
        foreach ((array) ($written['unseen'] ?? []) as $item) {
            [$file, $line] = self::splitAt($item);
            $notSeen[] = ['what' => 'escritura', 'at' => $file . ':' . $line, 'reason' => (string) ($item['written'] ?? '') . ': ' . (string) ($item['why'] ?? '')];
        }
        //Atlas::writes() ya trae lo que llega por eventos y cola, una vez por sitio: «through» lo distingue.
        foreach ((array) ($written['tables'] ?? []) as $table => $rows) {
            foreach ((array) $rows as $row) {
                $writes[] = ['table' => (string) $table, 'at' => (string) ($row['at'] ?? ''), 'operation' => (string) ($row['operation'] ?? ''), 'precision' => (string) ($row['precision'] ?? ''), 'through' => (string) ($row['through'] ?? self::THROUGH_CALL)];
            }
        }
        $route = [
            'pattern' => (string) ($entry['route'] ?? ''),
            'method' => is_array($entry['method'] ?? null) ? implode('|', $entry['method']) : (string) ($entry['method'] ?? ''),
            'requireLogin' => (bool) ($entry['require_login'] ?? false),
            'handler' => $handler,
            'handlerAt' => $symbol !== null ? $symbol['file'] . ':' . $symbol['line'] : null,
            'summary' => $symbol !== null ? (string) ($symbol['summary'] ?? '') : '',
            'declaredAt' => $explained['declaration']['at'] ?? null,
            'roles' => isset($explained['roles']) ? ['text' => (string) $explained['roles']['text'], 'at' => (string) $explained['roles']['at']] : null,
            'granted' => $granted,
            'anonymous' => ($explained['anonymous']['enters'] ?? false) === true,
            'views' => $views,
            'writes' => $writes,
            'assets' => [],
            'emits' => [],
            'notSeen' => $notSeen,
        ];
        if ($flowExists) {
            $route = self::withFlow($route, $name, $sources);
        }
        return $route;
    }

    /**
     * Los activos y los eventos de una ruta, de Flow::trace(), pasados a la forma de build(). Lo que se escribe por los
     * eventos ya viene en writes (Atlas::writes()).
     *
     * @param array<string,mixed> $route
     * @param string $name
     * @param array<string,mixed>|null $sources
     * @return array<string,mixed>
     */
    private static function withFlow(array $route, string $name, ?array $sources): array
    {
        $trace = Flow::trace('route', $name, self::FLOW_DEPTH, $sources);
        if (isset($trace['error'])) {
            $route['flowError'] = (string) $trace['error'];
            return $route;
        }
        foreach ((array) ($trace['notSeen'] ?? []) as $item) {
            if (is_array($item)) {
                $route['notSeen'][] = ['what' => (string) ($item['what'] ?? ''), 'at' => is_string($item['at'] ?? null) ? $item['at'] : null, 'reason' => (string) ($item['reason'] ?? '')];
            }
        }
        foreach ((array) ($trace['steps'] ?? []) as $step) {
            foreach ((array) ($step['assets'] ?? []) as $asset) {
                [$file, $line] = self::splitAt($asset);
                $route['assets'][] = ['at' => $file . ':' . $line, 'function' => (string) ($asset['function'] ?? ''), 'type' => (string) ($asset['type'] ?? ''), 'mode' => (string) ($asset['mode'] ?? ''), 'precision' => (string) ($asset['precision'] ?? ''), 'asset' => (string) ($asset['asset'] ?? '')];
                if (is_string($asset['reason'] ?? null)) {
                    $route['notSeen'][] = ['what' => 'activo', 'at' => $file . ':' . $line, 'reason' => $asset['reason']];
                }
            }
            foreach ((array) ($step['emits'] ?? []) as $emit) {
                [$file, $line] = self::splitAt($emit);
                $events = is_array($emit['pairs'] ?? null) && $emit['pairs'] !== [] ? $emit['pairs'] : [$emit['pair'] ?? $emit['event'] ?? ''];
                $listeners = [];
                foreach ((array) ($emit['listeners'] ?? []) as $listener) {
                    [$listenerFile, $listenerLine] = self::splitAt($listener);
                    $listeners[] = ['at' => $listenerFile . ':' . $listenerLine, 'symbol' => (string) ($listener['symbol'] ?? '')];
                }
                foreach ($events as $event) {
                    $route['emits'][] = ['event' => (string) $event, 'at' => $file . ':' . $line, 'precision' => (string) ($emit['precision'] ?? ''), 'listeners' => $listeners];
                }
            }
        }
        return $route;
    }

    /**
     * Las opciones de configuración que declara, lee, escribe o a las que da valor de fábrica un archivo del módulo. Solo
     * nombres y sitios: nunca un valor.
     *
     * @return array<string,array<int,array{use:string,at:string,precision:string}>>
     */
    private static function collectOptions(): array
    {
        $options = [];
        foreach (Atlas::configIndex()->options() as $name => $option) {
            $declared = $option['declared'] ?? null;
            if (is_array($declared) && self::inModule((string) ($declared['file'] ?? ''))) {
                $options[(string) $name][] = ['use' => 'declared', 'at' => $declared['file'] . ':' . $declared['line'], 'precision' => ''];
            }
            foreach (['defaults', 'reads', 'writes'] as $use) {
                foreach ((array) ($option[$use] ?? []) as $site) {
                    if (is_array($site) && self::inModule((string) ($site['file'] ?? ''))) {
                        $options[(string) $name][] = ['use' => $use, 'at' => $site['file'] . ':' . $site['line'], 'precision' => (string) ($site['precision'] ?? '')];
                    }
                }
            }
        }
        return $options;
    }

    /**
     * Las peticiones de texto (PHP) de los archivos del módulo: por grupo, cuántas y qué claves; las de grupo sin resolver,
     * con su sitio.
     *
     * @return array{groups:array<string,array{requests:int,keys:string[]}>,unresolved:array<int,array{at:string,precision:string}>}
     */
    private static function collectTexts(): array
    {
        $texts = ['groups' => [], 'unresolved' => []];
        foreach ((array) (Atlas::textRequests()['requests'] ?? []) as $request) {
            if (!is_array($request) || !self::inModule((string) ($request['file'] ?? ''))) {
                continue;
            }
            $groups = is_string($request['group'] ?? null) ? [$request['group']] : array_map('strval', (array) ($request['groups'] ?? []));
            if ($groups === []) {
                $texts['unresolved'][] = ['at' => $request['file'] . ':' . $request['line'], 'precision' => (string) ($request['precision'] ?? '')];
                continue;
            }
            foreach ($groups as $group) {
                $texts['groups'][$group] ??= ['requests' => 0, 'keys' => []];
                $texts['groups'][$group]['requests']++;
                if (is_string($request['key'] ?? null)) {
                    $texts['groups'][$group]['keys'][] = $request['key'];
                }
            }
        }
        return $texts;
    }

    /**
     * Las páginas que genera el mapa (AtlasMarkdown) para rutas, vistas, tablas, opciones, interruptores y grupos de textos:
     * los únicos destinos de enlace del manual fuera de sí mismo.
     *
     * @param string[] $routes Los nombres de las rutas registradas.
     * @return string[]
     */
    private static function mapPages(array $routes): array
    {
        $pages = array_map([AtlasMarkdown::class, 'routePage'], $routes);
        foreach (array_keys((array) (Atlas::views()['views'] ?? [])) as $file) {
            $pages[] = AtlasMarkdown::viewPage((string) $file);
        }
        foreach (array_keys(Atlas::tableIndex()->tables()) as $table) {
            $pages[] = AtlasMarkdown::tablePage((string) $table);
        }
        foreach (array_unique([...array_keys(Atlas::configIndex()->options()), ...array_keys(\PiecesPHP\Core\ConfigHelpers\ConfigOptions::all())]) as $name) {
            $pages[] = AtlasMarkdown::optionPage((string) $name);
        }
        foreach (array_keys(Atlas::moduleSwitches()->modules()) as $key) {
            $pages[] = AtlasMarkdown::modulePage((string) $key);
        }
        foreach ((array) (Atlas::textMaps(Atlas::textSources())['groups'] ?? []) as $group) {
            $pages[] = AtlasMarkdown::textPage((string) $group);
        }
        $pages = array_values(array_unique($pages));
        sort($pages, \SORT_STRING);
        return $pages;
    }

    /**
     * Cuántas líneas tiene cada archivo citado (0 si no existe o no es de $src).
     *
     * @param string $src
     * @param array<int,array{file:string,line:int}> $locations
     * @return array<string,int>
     */
    private static function lineCounts(string $src, array $locations): array
    {
        $counts = [];
        foreach ($locations as $location) {
            $file = $location['file'];
            if (isset($counts[$file])) {
                continue;
            }
            $path = $src . '/' . $file;
            $lines = !str_contains($file, '..') && is_file($path) ? file($path) : false;
            $counts[$file] = is_array($lines) ? count($lines) : 0;
        }
        ksort($counts, \SORT_STRING);
        return $counts;
    }

    /**
     * @param string $file
     * @return bool
     */
    private static function inModule(string $file): bool
    {
        return str_starts_with($file, self::MODULE_DIR . '/');
    }

    /**
     * Archivo y línea de un elemento con `at` («archivo:línea») o con `file` y `line`.
     *
     * @param mixed $item
     * @return array{0:string,1:int}
     */
    private static function splitAt(mixed $item): array
    {
        $item = is_array($item) ? $item : [];
        if (is_string($item['at'] ?? null) && preg_match('/^(.+):(\d+)$/', $item['at'], $match) === 1) {
            return [$match[1], (int) $match[2]];
        }
        return [(string) ($item['file'] ?? ''), (int) ($item['line'] ?? 0)];
    }

    //──── Páginas ───────────────────────────────────────────────────────────────────────────────────

    /**
     * Las páginas del manual (ruta relativa a manual/ => Markdown), en orden de ruta. Puro y determinista: mismos datos,
     * mismos bytes. Un enlace solo se pone si su destino es una página del manual o una de `mapPages`.
     *
     * @param array<string,mixed> $collected Lo de collect() (o lo mismo, sintético).
     * @return array<string,string>
     */
    public static function build(array $collected): array
    {
        $mapPages = array_flip(array_map('strval', (array) ($collected['mapPages'] ?? [])));
        $chapters = array_map(fn(string $page): string => '- ' . self::link(self::PAGES[$page][0], self::relative(self::CHAPTER_README, $page)), self::CHAPTER_PAGES);
        $body = [
            self::README => ['- ' . self::link(self::PAGES[self::CHAPTER_README][0], self::relative(self::README, self::CHAPTER_README))],
            self::CHAPTER_README => $chapters,
        ];
        if (($collected['applies'] ?? false) !== true) {
            $body[self::README] = [...$body[self::README], ''];
            $body[self::CHAPTER_README] = [...$chapters, ''];
            $pages = [];
            foreach (self::PAGES as $page => [$title, $phrase]) {
                $pages[$page] = ['# ' . $title, '', $phrase, '', ...($body[$page] ?? []), self::NOT_APPLICABLE];
            }
            return self::finish($pages);
        }
        $routes = is_array($collected['routes'] ?? null) ? $collected['routes'] : [];
        ksort($routes, \SORT_STRING);
        $switch = is_array($collected['switch'] ?? null) ? $collected['switch'] : [];
        $key = (string) ($switch['key'] ?? '');
        $body[self::CHAPTER_README] = [...$chapters, '', '- ' . self::mapLink(self::code($key), AtlasMarkdown::modulePage($key), self::CHAPTER_README, $mapPages)];
        $body[self::PAGE_ENTER] = self::enterLines($routes, $mapPages);
        $body[self::PAGE_PAINT] = self::paintLines($routes, $mapPages);
        $body[self::PAGE_ASSETS] = self::assetLines($routes, (string) ($collected['moduleDir'] ?? self::MODULE_DIR), $mapPages);
        $body[self::PAGE_SAVE] = self::saveLines($routes, $mapPages);
        $body[self::PAGE_READ] = self::readLines(is_array($collected['options'] ?? null) ? $collected['options'] : [], is_array($collected['texts'] ?? null) ? $collected['texts'] : [], $mapPages);
        $body[self::PAGE_OFF] = self::offLines($switch, $routes, $mapPages);
        $notSeen = self::notSeenLines($routes);
        $pages = [];
        foreach (self::PAGES as $page => [$title, $phrase]) {
            $pages[$page] = ['# ' . $title, '', $phrase, '', ...($body[$page] ?? [])];
            if (isset($notSeen[$page])) {
                $pages[$page] = [...$pages[$page], '', '## ' . self::NOT_SEEN_TITLE, '', self::NOT_SEEN_PHRASE, '', ...$notSeen[$page]];
            }
        }
        return self::finish($pages);
    }

    /**
     * Lo no visto de todas las rutas, por página (NOT_SEEN_PAGES): una línea por cosa distinta, con su sitio y su motivo
     * escondidos los valores, en orden natural de sitio; las sin sitio, al final.
     *
     * @param array<string,mixed> $routes
     * @return array<string,string[]>
     */
    private static function notSeenLines(array $routes): array
    {
        $byPage = [];
        foreach ($routes as $route) {
            foreach ((array) (((array) $route)['notSeen'] ?? []) as $item) {
                $item = (array) $item;
                $page = self::NOT_SEEN_PAGES[(string) ($item['what'] ?? '')] ?? self::PAGE_ENTER;
                $at = is_string($item['at'] ?? null) && $item['at'] !== '' ? $item['at'] : null;
                $reason = AtlasSecrets::hideValues((string) ($item['reason'] ?? ''));
                $line = '- ' . ($at !== null ? self::code($at) . ' — ' : '') . self::prose($reason);
                $byPage[$page][$line] = [$at === null ? 1 : 0, (string) $at, $reason];
            }
        }
        $out = [];
        foreach ($byPage as $page => $lines) {
            uksort($lines, fn(string $a, string $b): int => self::compare($lines[$a], $lines[$b], [$a], [$b]));
            $out[$page] = array_map('strval', array_keys($lines));
        }
        return $out;
    }

    /**
     * @param array<string,array<int,string>> $pages
     * @return array<string,string>
     */
    private static function finish(array $pages): array
    {
        $out = [];
        foreach ($pages as $page => $lines) {
            while ($lines !== [] && end($lines) === '') {
                array_pop($lines);
            }
            $out[$page] = implode("\n", $lines) . "\n";
        }
        ksort($out, \SORT_STRING);
        return $out;
    }

    /**
     * 01-entrar: por ruta, su patrón, método, sesión, quién la atiende (con la primera frase de su docblock), dónde se
     * declara, sus roles y qué tipos entran.
     *
     * @param array<string,mixed> $routes
     * @param array<string,int> $mapPages
     * @return string[]
     */
    private static function enterLines(array $routes, array $mapPages): array
    {
        $page = self::PAGE_ENTER;
        $out = [];
        foreach ($routes as $name => $route) {
            $route = (array) $route;
            $granted = (array) ($route['granted'] ?? []);
            ksort($granted, \SORT_STRING);
            $enter = array_keys(array_filter($granted, fn(mixed $yes): bool => $yes === true));
            $out[] = '';
            $out[] = '## ' . self::mapLink(self::code((string) $name), AtlasMarkdown::routePage((string) $name), $page, $mapPages);
            $out[] = '';
            $out[] = '| | |';
            $out[] = '| :-- | :-- |';
            $out[] = '| Patrón | ' . self::cell(self::code((string) ($route['pattern'] ?? ''))) . ' |';
            $out[] = '| Método | ' . self::cell(self::code((string) ($route['method'] ?? ''))) . ' |';
            $out[] = '| Sesión obligatoria | ' . (($route['requireLogin'] ?? false) === true ? 'sí' : 'no') . ' |';
            $out[] = '| Atiende | ' . self::cell(is_string($route['handler'] ?? null) ? self::code($route['handler']) . (is_string($route['handlerAt'] ?? null) ? ' · ' . self::code($route['handlerAt']) : '') : '—') . ' |';
            if ((string) ($route['summary'] ?? '') !== '') {
                $out[] = '| Qué hace | ' . self::cell(self::prose(AtlasSecrets::hideValues((string) $route['summary']))) . ' |';
            }
            $out[] = '| Declarada en | ' . self::cell(is_string($route['declaredAt'] ?? null) ? self::code($route['declaredAt']) : '—') . ' |';
            $roles = is_array($route['roles'] ?? null) ? $route['roles'] : null;
            $out[] = '| Roles | ' . self::cell($roles !== null && (string) ($roles['text'] ?? '') !== '' ? self::code(AtlasSecrets::hideValues((string) ($roles['text'] ?? ''))) . ' · ' . self::code((string) ($roles['at'] ?? '')) : '—') . ' |';
            $out[] = '| Entran | ' . self::cell($enter !== [] ? implode(', ', array_map(fn(mixed $type): string => self::prose((string) $type), $enter)) : '—') . ' |';
            $out[] = '| Sin sesión | ' . (($route['anonymous'] ?? false) === true ? 'entra' : 'no entra') . ' |';
        }
        return $out;
    }

    /**
     * 02-pintar: por ruta, las vistas que pinta (y sus parciales), con el sitio que la pinta, sus variables y sus grupos
     * de textos. Nunca un valor ni el cuerpo de la vista.
     *
     * @param array<string,mixed> $routes
     * @param array<string,int> $mapPages
     * @return string[]
     */
    private static function paintLines(array $routes, array $mapPages): array
    {
        $page = self::PAGE_PAINT;
        $out = [];
        foreach ($routes as $name => $route) {
            $views = array_values(array_filter((array) (((array) $route)['views'] ?? []), 'is_array'));
            if ($views === []) {
                continue;
            }
            usort($views, fn(array $a, array $b): int => self::compare([(int) ($a['depth'] ?? 0), (string) $a['file']], [(int) ($b['depth'] ?? 0), (string) $b['file']], $a, $b));
            $out[] = '';
            $out[] = '## ' . self::mapLink(self::code((string) $name), AtlasMarkdown::routePage((string) $name), $page, $mapPages);
            $out[] = '';
            $out[] = '| Vista | Profundidad | Dueño | Pintada en | Datos | Grupos de textos |';
            $out[] = '| :-- | :-- | :-- | :-- | :-- | :-- |';
            foreach ($views as $view) {
                $file = (string) ($view['file'] ?? '');
                $at = array_map('strval', (array) ($view['renderedAt'] ?? []));
                $at = array_values(array_unique(array_map([self::class, 'siteAt'], $at)));
                sort($at, \SORT_NATURAL);
                $data = array_map('strval', (array) ($view['data'] ?? []));
                sort($data, \SORT_STRING);
                $groups = array_map('strval', (array) ($view['groups'] ?? []));
                sort($groups, \SORT_STRING);
                $out[] = '| ' . self::cell(self::mapLink(self::code($file), AtlasMarkdown::viewPage($file), $page, $mapPages))
                    . ' | ' . (int) ($view['depth'] ?? 0)
                    . ' | ' . self::cell(self::prose((string) ($view['owner'] ?? '')))
                    . ' | ' . self::cell(implode(' ', array_map([self::class, 'code'], $at)))
                    . ' | ' . self::cell(implode(' ', array_map([self::class, 'code'], $data)))
                    . ' | ' . self::cell(implode(' ', array_map(fn(string $group): string => self::mapLink(self::code($group), AtlasMarkdown::textPage($group), $page, $mapPages), $groups))) . ' |';
            }
        }
        return $out;
    }

    /**
     * 03-estaticos: por ruta, lo que carga cada paso de su flujo: archivo, tipo, función, modo, precisión, si es del módulo
     * (el archivo está en su carpeta o lo sirve una ruta del módulo) y dónde se pide.
     *
     * @param array<string,mixed> $routes
     * @param string $moduleDir
     * @param array<string,int> $mapPages
     * @return string[]
     */
    private static function assetLines(array $routes, string $moduleDir, array $mapPages): array
    {
        $page = self::PAGE_ASSETS;
        $out = [];
        foreach ($routes as $name => $route) {
            $assets = array_values(array_filter((array) (((array) $route)['assets'] ?? []), 'is_array'));
            if ($assets === []) {
                continue;
            }
            usort($assets, fn(array $a, array $b): int => self::compare([(string) $a['at'], (string) $a['function'], (string) $a['asset']], [(string) $b['at'], (string) $b['function'], (string) $b['asset']], $a, $b));
            $out[] = '';
            $out[] = '## ' . self::mapLink(self::code((string) $name), AtlasMarkdown::routePage((string) $name), $page, $mapPages);
            $out[] = '';
            $out[] = '| Archivo | Tipo | Función | Modo | Precisión | Del módulo | Sitio |';
            $out[] = '| :-- | :-- | :-- | :-- | :-- | :-- | :-- |';
            foreach ($assets as $asset) {
                $shown = (string) ($asset['asset'] ?? '');
                $out[] = '| ' . self::cell(self::code(AtlasSecrets::url(AtlasSecrets::hideValues($shown))))
                    . ' | ' . self::cell(self::prose((string) ($asset['type'] ?? '')))
                    . ' | ' . self::cell(self::code((string) ($asset['function'] ?? '')))
                    . ' | ' . self::cell(self::prose((string) ($asset['mode'] ?? '')))
                    . ' | ' . self::cell(self::prose((string) ($asset['precision'] ?? '')))
                    . ' | ' . (str_starts_with($shown, $moduleDir . '/') || isset($routes[$shown]) ? 'sí' : 'no')
                    . ' | ' . self::cell(self::code((string) ($asset['at'] ?? ''))) . ' |';
            }
        }
        return $out;
    }

    /**
     * 04-guardar: por ruta que escribe, una tabla con cada escritura (tabla, operación, precisión, sitio y vía: llamada,
     * evento, cola o tarea), una vez por sitio, y lo que emite con sus escuchadores.
     *
     * @param array<string,mixed> $routes
     * @param array<string,int> $mapPages
     * @return string[]
     */
    private static function saveLines(array $routes, array $mapPages): array
    {
        $page = self::PAGE_SAVE;
        $out = [];
        foreach ($routes as $name => $route) {
            $route = (array) $route;
            $writes = array_values(array_filter((array) ($route['writes'] ?? []), 'is_array'));
            $emits = array_values(array_filter((array) ($route['emits'] ?? []), 'is_array'));
            $unique = [];
            foreach ($writes as $write) {
                $unique[(string) $write['table'] . '|' . (string) $write['at'] . '|' . (string) $write['operation']] ??= $write;
            }
            $writes = array_values($unique);
            if ($writes === [] && $emits === []) {
                continue;
            }
            $out[] = '';
            $out[] = '## ' . self::mapLink(self::code((string) $name), AtlasMarkdown::routePage((string) $name), $page, $mapPages);
            $byRow = fn(array $a, array $b): int => self::compare([(string) $a['table'], (string) $a['at'], (string) $a['operation']], [(string) $b['table'], (string) $b['at'], (string) $b['operation']], $a, $b);
            if ($writes !== []) {
                usort($writes, $byRow);
                $out[] = '';
                $out[] = '| Tabla | Operación | Precisión | Sitio | Vía |';
                $out[] = '| :-- | :-- | :-- | :-- | :-- |';
                foreach ($writes as $write) {
                    $out[] = '| ' . self::cell(self::mapLink(self::code((string) $write['table']), AtlasMarkdown::tablePage((string) $write['table']), $page, $mapPages)) . ' | ' . self::cell(self::code((string) $write['operation'])) . ' | ' . self::cell(self::prose((string) $write['precision'])) . ' | ' . self::cell(self::code((string) $write['at'])) . ' | ' . self::cell(self::prose((string) ($write['through'] ?? self::THROUGH_CALL))) . ' |';
                }
            }
            if ($emits !== []) {
                usort($emits, fn(array $a, array $b): int => self::compare([(string) $a['event'], (string) $a['at']], [(string) $b['event'], (string) $b['at']], $a, $b));
                $out[] = '';
                $out[] = '| Evento | Precisión | Sitio | Escuchadores |';
                $out[] = '| :-- | :-- | :-- | :-- |';
                foreach ($emits as $emit) {
                    $listeners = array_map(fn(mixed $listener): string => self::code((string) (((array) $listener)['symbol'] ?? '')) . ' · ' . self::code((string) (((array) $listener)['at'] ?? '')), (array) ($emit['listeners'] ?? []));
                    sort($listeners, \SORT_STRING);
                    $out[] = '| ' . self::cell(self::code((string) $emit['event'])) . ' | ' . self::cell(self::prose((string) $emit['precision'])) . ' | ' . self::cell(self::code((string) $emit['at'])) . ' | ' . self::cell($listeners !== [] ? implode('<br>', $listeners) : '—') . ' |';
                }
            }
        }
        return $out;
    }

    /**
     * 05-leer-y-traducir: las opciones que usa el módulo (sin valor) y los grupos de sus textos; las peticiones de grupo
     * sin resolver, con su sitio.
     *
     * @param array<string,mixed> $options
     * @param array<string,mixed> $texts
     * @param array<string,int> $mapPages
     * @return string[]
     */
    private static function readLines(array $options, array $texts, array $mapPages): array
    {
        $page = self::PAGE_READ;
        $out = [];
        ksort($options, \SORT_STRING);
        if ($options !== []) {
            $out[] = '';
            $out[] = '| Opción | Uso | Precisión | Sitio |';
            $out[] = '| :-- | :-- | :-- | :-- |';
            foreach ($options as $name => $uses) {
                $uses = array_values(array_filter((array) $uses, 'is_array'));
                usort($uses, fn(array $a, array $b): int => self::compare([array_search($a['use'], array_keys(self::OPTION_USES), true), (string) $a['at']], [array_search($b['use'], array_keys(self::OPTION_USES), true), (string) $b['at']], $a, $b));
                foreach ($uses as $use) {
                    $out[] = '| ' . self::cell(self::mapLink(self::code((string) $name), AtlasMarkdown::optionPage((string) $name), $page, $mapPages)) . ' | ' . self::cell(self::OPTION_USES[(string) $use['use']] ?? self::prose((string) $use['use'])) . ' | ' . self::cell(self::prose((string) ($use['precision'] ?? ''))) . ' | ' . self::cell(self::code((string) $use['at'])) . ' |';
                }
            }
        }
        $groups = is_array($texts['groups'] ?? null) ? $texts['groups'] : [];
        ksort($groups, \SORT_STRING);
        if ($groups !== []) {
            $out[] = '';
            $out[] = '| Grupo de textos | Peticiones | Claves distintas |';
            $out[] = '| :-- | --: | --: |';
            foreach ($groups as $group => $data) {
                $data = (array) $data;
                $out[] = '| ' . self::cell(self::mapLink(self::code((string) $group), AtlasMarkdown::textPage((string) $group), $page, $mapPages)) . ' | ' . (int) ($data['requests'] ?? 0) . ' | ' . count(array_unique(array_map('strval', (array) ($data['keys'] ?? [])))) . ' |';
            }
        }
        $unresolved = array_values(array_filter((array) ($texts['unresolved'] ?? []), 'is_array'));
        usort($unresolved, fn(array $a, array $b): int => self::compare([(string) $a['at'], (string) $a['precision']], [(string) $b['at'], (string) $b['precision']], $a, $b));
        if ($unresolved !== []) {
            $out[] = '';
            $out[] = '| Petición de texto | Precisión |';
            $out[] = '| :-- | :-- |';
            foreach ($unresolved as $request) {
                $out[] = '| ' . self::cell(self::code((string) $request['at'])) . ' | ' . self::cell(self::prose((string) $request['precision'])) . ' |';
            }
        }
        return $out;
    }

    /**
     * 06-apagar: el interruptor (su define y su clase de rutas), las rutas que se van con él y cada sitio que lo lee, con
     * su polaridad y lo que guarda (los valores escondidos).
     *
     * @param array<string,mixed> $switch
     * @param array<string,mixed> $routes
     * @param array<string,int> $mapPages
     * @return string[]
     */
    private static function offLines(array $switch, array $routes, array $mapPages): array
    {
        $page = self::PAGE_OFF;
        $key = (string) ($switch['key'] ?? '');
        $origin = is_array($switch['origin'] ?? null) ? $switch['origin'] : [];
        $out = ['', '## ' . self::mapLink(self::code($key), AtlasMarkdown::modulePage($key), $page, $mapPages), ''];
        $out[] = '| | |';
        $out[] = '| :-- | :-- |';
        $out[] = '| ' . self::cell(self::code((string) ($origin['kind'] ?? ''))) . ' | ' . self::cell(self::code((string) ($origin['file'] ?? '') . ':' . (int) ($origin['line'] ?? 0))) . ' |';
        $out[] = '| ' . self::cell(self::code((string) ($switch['routesClass'] ?? ''))) . ' | ' . self::cell(self::code((string) ($switch['declaredAt'] ?? ''))) . ' |';
        $names = array_map('strval', array_keys($routes));
        sort($names, \SORT_STRING);
        if ($names !== []) {
            $out[] = '';
            foreach ($names as $name) {
                $out[] = '- ' . self::mapLink(self::code($name), AtlasMarkdown::routePage($name), $page, $mapPages);
            }
        }
        $sites = array_values(array_filter((array) ($switch['sites'] ?? []), 'is_array'));
        usort($sites, fn(array $a, array $b): int => self::compare([(string) $a['file'], implode('-', (array) $a['lines']), (string) $a['polarity']], [(string) $b['file'], implode('-', (array) $b['lines']), (string) $b['polarity']], $a, $b));
        if ($sites !== []) {
            $out[] = '';
            $out[] = '| Sitio | Corre con el módulo | Forma | Contenido |';
            $out[] = '| :-- | :-- | :-- | :-- |';
            foreach ($sites as $site) {
                $lines = array_map('intval', (array) ($site['lines'] ?? []));
                $contents = array_map(fn(mixed $content): string => self::prose((string) (((array) $content)['kind'] ?? '')) . ' ' . self::code(AtlasSecrets::hideValues((string) (((array) $content)['detail'] ?? ''))), (array) ($site['contents'] ?? []));
                $out[] = '| ' . self::cell(self::code($site['file'] . ':' . implode('-', array_unique($lines)))) . ' | ' . self::cell(self::prose((string) ($site['polarity'] ?? ''))) . ' | ' . self::cell(self::prose((string) ($site['kind'] ?? ''))) . ' | ' . self::cell(implode('<br>', $contents)) . ' |';
            }
        }
        return $out;
    }

    //──── Para quien comprueba ──────────────────────────────────────────────────────────────────────

    /**
     * Los destinos de los enlaces de una página, resueltos respecto de la carpeta del mapa (p. ej. `routes/x.md`).
     *
     * @param string $page Relativa a manual/.
     * @param string $content
     * @return string[]
     */
    public static function linksOf(string $page, string $content): array
    {
        //Un «\]» escapado no cierra un enlace (prose() lo escapa así).
        //Sin poder leerlos, se lanza: una lista vacía haría pasar en verde la comprobación de enlaces.
        if (preg_match_all('/(?<!\\\\)\]\(([^)\s]+)\)/', $content, $matches) === false) {
            throw new \RuntimeException("no se pudieron leer los enlaces de {$page}");
        }
        $base = explode('/', self::ROOT . '/' . $page);
        array_pop($base);
        $targets = [];
        foreach ($matches[1] as $target) {
            $parts = $base;
            foreach (explode('/', $target) as $part) {
                if ($part === '..') {
                    array_pop($parts);
                } elseif ($part !== '.' && $part !== '') {
                    $parts[] = $part;
                }
            }
            $targets[] = implode('/', $parts);
        }
        return $targets;
    }

    /**
     * Los «archivo:línea» (o «archivo:a-b») que citan unas páginas, en `código`.
     *
     * @param array<string,string> $pages
     * @return array<int,array{file:string,line:int}>
     */
    public static function locations(array $pages): array
    {
        $found = [];
        foreach ($pages as $content) {
            if (preg_match_all('/`([A-Za-z0-9_.\/-]+\.[A-Za-z0-9]+):(\d+)(?:-(\d+))?`/', $content, $matches, \PREG_SET_ORDER) === false) {
                throw new \RuntimeException('no se pudieron leer los archivo:línea de una página');
            }
            foreach ($matches as $match) {
                $found[] = ['file' => $match[1], 'line' => (int) $match[2]];
                if (isset($match[3]) && $match[3] !== '') {
                    $found[] = ['file' => $match[1], 'line' => (int) $match[3]];
                }
            }
        }
        return $found;
    }

    //──── Piezas ────────────────────────────────────────────────────────────────────────────────────

    /**
     * Compara dos filas elemento a elemento, en orden natural («:98» antes que «:109»), y por bytes si empatan: un orden
     * total, para que dos llamadas den los mismos bytes.
     *
     * @param array<int,mixed> $a
     * @param array<int,mixed> $b
     * @param array<mixed> $rowA La fila entera, para desempatar.
     * @param array<mixed> $rowB
     * @return int
     */
    private static function compare(array $a, array $b, array $rowA, array $rowB): int
    {
        foreach ($a as $i => $value) {
            $other = $b[$i] ?? '';
            $order = strnatcmp(is_scalar($value) ? (string) $value : '', is_scalar($other) ? (string) $other : '') ?: strcmp(is_scalar($value) ? (string) $value : '', is_scalar($other) ? (string) $other : '');
            if ($order !== 0) {
                return $order;
            }
        }
        return strcmp((string) json_encode($rowA), (string) json_encode($rowB));
    }

    /**
     * Un sitio de ViewIndex («archivo:línea#token») como «archivo:línea».
     *
     * @param string $site
     * @return string
     */
    private static function siteAt(string $site): string
    {
        return (string) preg_replace('/#\d+(?:t|c\d+)?$/', '', $site);
    }

    /**
     * El texto enlazado a una página del mapa si el mapa la genera; si no, el texto solo.
     *
     * @param string $text Ya en Markdown.
     * @param string $target Relativa a la carpeta del mapa.
     * @param string $from Relativa a manual/.
     * @param array<string,int> $mapPages
     * @return string
     */
    private static function mapLink(string $text, string $target, string $from, array $mapPages): string
    {
        return isset($mapPages[$target]) ? self::link($text, AtlasMarkdown::relative(self::ROOT . '/' . $from, $target)) : $text;
    }

    /**
     * De una página del manual a otra (las dos relativas a manual/).
     *
     * @param string $from
     * @param string $to
     * @return string
     */
    private static function relative(string $from, string $to): string
    {
        return AtlasMarkdown::relative(self::ROOT . '/' . $from, self::ROOT . '/' . $to);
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
     * Como AtlasMarkdown::code().
     *
     * @param string $text
     * @return string
     */
    private static function code(string $text): string
    {
        return '`' . str_replace(['`', "\r", "\n"], ["'", ' ', ' '], $text) . '`';
    }

    /**
     * Como AtlasMarkdown::prose(): sin saltos y, fuera de sus `código`, sin lo que Markdown leería como enlace o HTML.
     *
     * @param string $text
     * @return string
     */
    private static function prose(string $text): string
    {
        $text = str_replace(["\r", "\n"], ' ', $text);
        if (preg_match_all('/`+/', $text, $runs, \PREG_OFFSET_CAPTURE) === false) {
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
            $out .= self::escape(substr($text, $position, $offset - $position));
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
        return $out . self::escape(substr($text, $position));
    }

    /**
     * Lo de fuera de un `código` en prose(): sin lo que Markdown leería como enlace o como HTML.
     *
     * @param string $part
     * @return string
     */
    private static function escape(string $part): string
    {
        return str_replace(['\\', '[', ']', '<', '>'], ['\\\\', '\\[', '\\]', '&lt;', '&gt;'], $part);
    }

    /**
     * Como AtlasMarkdown::cell().
     *
     * @param string $text
     * @return string
     */
    private static function cell(string $text): string
    {
        return str_replace('|', '\\|', $text);
    }
}
