<?php

/**
 * Dictionaries.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * Dictionaries - Los diccionarios de PHP en el mapa del código (ADR 0091, R5): cada texto (idioma, grupo, clave) con su
 * archivo:línea y su fuente, y el orden en que se cargan, que es el que decide qué texto gana. Todo por tokens: ningún
 * diccionario se incluye ni se evalúa, y la base de datos no se lee (la dinámica sale del JSON versionado).
 *
 * Las cuatro fuentes:
 *  - framework: app/lang/<idioma>.php y default.php (agrupados, `Config::initAppTranslations()` con `inject()`), sus
 *    files/<grupo>/*.html, y las subcarpetas de app/lang que carga `final-configurations.php` con `injectGroup()`;
 *  - modulo: cada `new LangInjector(<carpeta>, <idiomas>)` + `->injectGroup(<grupo>)` de app/classes, con su files/*.html;
 *  - proyecto: app/lang/project-translations/<idioma>/<grupo>.php (ADR 0094, `ProjectTranslations::load()`);
 *  - dinamica: app/lang/dynamic-translations/current-translations.json (claves y valores; lo pendiente en la base, no).
 *
 * API:
 *  - build(?string $root = null): array — $root es la carpeta src/ (con app/ dentro); null, la de la aplicación. Devuelve
 *    un arreglo serializable:
 *    - langs: {allowed, allowedAt, onDisk, notAllowed, policy}.
 *    - entries: [{lang, group, key, value, source, step, file, line, injector, seq, switches}] los textos que gana cada
 *      archivo (una clave repetida en un archivo sale una vez, con la línea de la última). `seq` es el orden de carga
 *      dentro de una misma fase; `switches`, los interruptores de módulo que tienen que estar encendidos para que se cargue.
 *    - injectors: [{at, constructedAt, class, function, method, directory, directoryExists, group, langs, withDefault,
 *      source, step, calledFrom, files, entries, switches}]. `switches`: [{constant, enabled, at}] los interruptores de
 *      módulo (ModuleSwitches::DEFINE_PATTERN o una `Clase::ENABLE`) que exige un `if` que envuelve el inyector, o un
 *      retorno temprano anterior (`if (!X) return;`) o, en un injectLang(), todas sus llamadas; `enabled`, su valor leído
 *      por tokens (null si no se lee).
 *    - switchedOff: [{injector, constant, at, entries}] los inyectores con un interruptor apagado: no se cargan.
 *    - precedence: {rule, overwrites, steps, verified, lookup, withinInjector, exceptions, changeHint}.
 *    - duplicates: [{file, path, key, lines, winnerLine}] claves repetidas en un mismo archivo (gana la última).
 *    - overlaps: [{lang, group, key, candidates, winner, reason}] una misma clave desde dos o más archivos.
 *    - skipped: [{file, line, path, reason}] valores que el cargador salta (no escalares, o no texto en proyecto).
 *    - coverage: {files: {read, total}, injectors: {total, directoryMissing: [{at, directory}]}, bySource, byLang,
 *      bySourceLang, sources: {fuente: {files, entries, empty}}}. Una carpeta de inyector que no existe no es un fallo
 *      (LangInjector la salta): sale en directoryMissing.
 *    - notRead: [{file, reason}]; notSeen: [{file, line, reason}]; stats: {milliseconds, files}.
 *  - winners(array $built): array — (idioma => grupo => clave => entrada) la que gana en ejecución, sin las fases
 *    indeterminadas ni lo de un interruptor apagado.
 *  - compareLive(array $built, array $live): array — coteja winners() con `Config::get_translations()`.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class Dictionaries
{
    const SOURCE_FRAMEWORK = 'framework';
    const SOURCE_MODULE = 'modulo';
    const SOURCE_PROJECT = 'proyecto';
    const SOURCE_DYNAMIC = 'dinamica';

    const STEP_BASE = 'base';
    const STEP_ROUTES = 'rutas';
    const STEP_FINAL = 'final-configurations';
    const STEP_USER_TYPES = 'tipos-de-usuario';
    const STEP_PROJECT = 'proyecto';
    const STEP_DYNAMIC = 'dinamica';
    const STEP_EXTENSION = 'extension';
    const STEP_REQUEST = 'peticion';

    /**
     * El orden de carga: a más rango, más tarde, y gana. `extension` empata con la dinámica a propósito: depende del
     * nombre del archivo.
     */
    const STEP_RANK = [
        self::STEP_BASE => 1,
        self::STEP_ROUTES => 2,
        self::STEP_FINAL => 3,
        self::STEP_USER_TYPES => 4,
        self::STEP_PROJECT => 5,
        self::STEP_DYNAMIC => 6,
        self::STEP_EXTENSION => 6,
        self::STEP_REQUEST => 7,
    ];

    /**
     * Las fases en que dos inyectores distintos no tienen orden conocido entre sí (routes.php no se indexa).
     */
    const UNORDERED_STEPS = [self::STEP_ROUTES, self::STEP_REQUEST, self::STEP_EXTENSION];

    const LANG_DIR = 'app/lang';
    const CLASSES_DIR = 'app/classes';
    const LANG_CONFIG = 'app/config/lang.php';
    const CONFIG_DIR = 'app/config';
    const PROJECT_DIR = 'app/lang/project-translations';
    const DYNAMIC_DIR = 'app/lang/dynamic-translations';
    const DYNAMIC_FILE = 'app/lang/dynamic-translations/current-translations.json';
    const MISSING_DIR = 'app/lang/missing-lang-messages';
    const CONFIG_FILE = 'app/core/Config.php';
    const FINAL_FILE = 'app/config/final-configurations.php';
    const DYNAMIC_EXTENSION = 'app/core/extensions/add-dynamic-translations.php';
    const EXTENSION_DIRS = ['app/core/extensions', 'app/config/extensions', 'app/config/final-configurations-includes'];
    const INJECTOR_CLASS = 'piecesphp\\langinjector';
    const INJECTOR_FILE = 'app/core/psr4/PiecesPHP/LangInjector.php';
    const PROJECT_LOADER = 'app/classes/PiecesPHP/LocalizationSystem/Util/ProjectTranslations.php';
    const MAX_DEPTH = 10;

    private string $root;

    /**
     * @var string[]
     */
    private array $allowed = [];

    private string $allowedAt = '';

    /**
     * @var string[]
     */
    private array $alsoLangs = [];

    /**
     * @var string[] relativas a $root
     */
    private array $phpFiles = [];

    /**
     * @var array<string,string[]> nombre corto en minúsculas => archivos
     */
    private array $classFiles = [];

    /**
     * @var array<string,array<string,mixed>>
     */
    private array $analyzed = [];

    /**
     * @var array<string,?string> clase en minúsculas => archivo
     */
    private array $classFileCache = [];

    /**
     * @var array<string,array{file:string,start:int,end:int,line:int}>|null
     */
    private ?array $defines = null;

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $entries = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $injectors = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $duplicates = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $skipped = [];

    /**
     * @var array<int,array{file:string,line:int,reason:string}>
     */
    private array $notSeen = [];

    /**
     * @var array<string,bool> archivos leídos, relativos
     */
    private array $read = [];

    /**
     * @var array<string,array<int,array<string,mixed>>> clase en minúsculas => sitios de `::injectLang(`
     */
    private array $injectLangCalls = [];

    /**
     * @var array<string,array{items:array<int|string,array<string,mixed>>}|null> los diccionarios ya leídos (null: ilegible)
     */
    private array $parsedFiles = [];

    private int $sequence = 0;

    /**
     * @param string|null $root
     */
    private function __construct(?string $root)
    {
        $this->root = rtrim(str_replace('\\', '/', $root ?? basepath('')), '/');
    }

    /**
     * @param string|null $root La carpeta src/ (con app/ dentro); null, la de la aplicación.
     * @param string[] $alsoLangs Idiomas que se leen además de los permitidos: para saber si un texto existe en el árbol, no si se carga.
     * @return array<string,mixed>
     */
    public static function build(?string $root = null, array $alsoLangs = []): array
    {
        $started = hrtime(true);
        $self = new self($root);
        $self->alsoLangs = $alsoLangs;
        $result = $self->run();
        $result['stats'] = ['milliseconds' => round((hrtime(true) - $started) / 1e6, 1), 'files' => count($self->read)];
        return $result;
    }

    /**
     * La entrada que gana cada (idioma, grupo, clave) en ejecución. Quedan fuera las que no tienen ganador por tokens
     * (dos inyectores en una fase sin orden conocido), las de un inyector al que nadie llama y las de un interruptor de
     * módulo apagado (switchedOff).
     *
     * @param array<string,mixed> $built
     * @return array<string,array<string,array<string,array<string,mixed>>>>
     */
    public static function winners(array $built): array
    {
        $winners = [];
        $ambiguous = [];
        foreach ($built['overlaps'] as $overlap) {
            if ($overlap['winner'] === null) {
                $ambiguous[$overlap['lang'] . "\0" . $overlap['group'] . "\0" . $overlap['key']] = true;
            }
        }
        foreach ($built['entries'] as $entry) {
            if ($entry['step'] === null || self::switchedOff($entry)) {
                continue;
            }
            $id = $entry['lang'] . "\0" . $entry['group'] . "\0" . $entry['key'];
            if (isset($ambiguous[$id])) {
                continue;
            }
            $current = $winners[$entry['lang']][$entry['group']][$entry['key']] ?? null;
            if ($current === null || self::beats($entry, $current)) {
                $winners[$entry['lang']][$entry['group']][$entry['key']] = $entry;
            }
        }
        return $winners;
    }

    /**
     * Coteja lo que el índice da por ganador con las traducciones cargadas (`Config::get_translations()`). Una medida: lo
     * que el índice no ve (tipos de usuario, inyectores en petición) sale en `extraLive`.
     *
     * @param array<string,mixed> $built
     * @param array<mixed> $live
     * @return array{compared:int,equal:int,different:array<int,array<string,mixed>>,missingLive:array<int,array<string,mixed>>,missingLiveCount:int,extraLive:int,extraLiveSample:array<int,string>,skippedRequest:int}
     */
    public static function compareLive(array $built, array $live): array
    {
        $compared = 0;
        $equal = 0;
        $different = [];
        $missing = [];
        $missingCount = 0;
        $skippedRequest = 0;
        $expected = [];
        foreach (self::winners($built) as $lang => $groups) {
            foreach ($groups as $group => $keys) {
                foreach ($keys as $key => $entry) {
                    $expected[$lang . "\0" . $group . "\0" . $key] = true;
                    if ($entry['step'] === self::STEP_REQUEST) {
                        $skippedRequest++;
                        continue;
                    }
                    $compared++;
                    $liveGroup = is_array($live[$lang] ?? null) ? $live[$lang][$group] ?? null : null;
                    if (!is_array($liveGroup) || !array_key_exists($key, $liveGroup)) {
                        $missingCount++;
                        if (count($missing) < 20) {
                            $missing[] = ['lang' => $lang, 'group' => $group, 'key' => (string) $key, 'at' => $entry['file'] . ':' . $entry['line']];
                        }
                        continue;
                    }
                    if ((string) $liveGroup[$key] === $entry['value']) {
                        $equal++;
                    } elseif (count($different) < 20) {
                        $different[] = ['lang' => $lang, 'group' => $group, 'key' => (string) $key, 'at' => $entry['file'] . ':' . $entry['line'], 'step' => $entry['step']];
                    }
                }
            }
        }
        $extra = 0;
        $extraSample = [];
        foreach ($live as $lang => $groups) {
            foreach (is_array($groups) ? $groups : [] as $group => $keys) {
                foreach (is_array($keys) ? $keys : [] as $key => $value) {
                    if (!isset($expected[$lang . "\0" . $group . "\0" . $key])) {
                        $extra++;
                        if (count($extraSample) < 10) {
                            $extraSample[] = "{$lang} › {$group} › {$key}";
                        }
                    }
                }
            }
        }
        return ['compared' => $compared, 'equal' => $equal, 'different' => $different, 'missingLive' => $missing, 'missingLiveCount' => $missingCount, 'extraLive' => $extra, 'extraLiveSample' => $extraSample, 'skippedRequest' => $skippedRequest];
    }

    /**
     * @return array<string,mixed>
     */
    private function run(): array
    {
        $this->readAllowedLangs();
        $this->allowed = array_values(array_unique([...$this->allowed, ...$this->alsoLangs]));
        $this->listPhpFiles();
        $this->collectInjectLangCalls();
        foreach ($this->phpFiles as $rel) {
            $content = (string) @file_get_contents($this->root . '/' . $rel);
            if (str_contains($content, 'LangInjector') && $rel !== self::INJECTOR_FILE) {
                $this->collectInjectors($rel);
            }
        }
        foreach ($this->injectors as $index => $injector) {
            $this->injectors[$index] = $this->loadInjector($injector);
        }
        $projectFiles = $this->loadProject();
        $this->loadDynamic();
        $precedence = $this->precedence();
        $overlaps = $this->overlaps();
        [$notRead, $total] = $this->universe();
        $entries = array_map(function (array $entry): array {
            unset($entry['injectorId']);
            return $entry;
        }, $this->entries);
        $injectors = array_map(function (array $injector): array {
            unset($injector['ctorArgs'], $injector['groupRange'], $injector['ctorFile']);
            return $injector;
        }, $this->injectors);
        return [
            'langs' => $this->langsSummary($projectFiles),
            'entries' => $entries,
            'injectors' => $injectors,
            'precedence' => $precedence,
            'duplicates' => $this->duplicates,
            'overlaps' => $overlaps,
            'switchedOff' => $this->switchedOffInjectors(),
            'skipped' => $this->skipped,
            'coverage' => $this->coverage(count($this->read), $total, $projectFiles),
            'notRead' => $notRead,
            'notSeen' => $this->notSeen,
        ];
    }

    //──── Idiomas y archivos ───────────────────────────────────────────────────────────

    /**
     * @return void
     */
    private function readAllowedLangs(): void
    {
        $info = $this->analyze(self::LANG_CONFIG);
        $sig = $info['sig'];
        $count = count($sig);
        for ($i = 0; $i < $count - 4; $i++) {
            if ($sig[$i]->is(T_STRING) && strtolower($sig[$i]->text) === 'set_config' && $sig[$i + 1]->text === '(' && $sig[$i + 2]->is(T_CONSTANT_ENCAPSED_STRING)
                && self::literal($sig[$i + 2]->text) === 'allowed_langs' && $sig[$i + 3]->text === ',') {
                $node = $this->parseValue(self::LANG_CONFIG, $sig, $i + 4);
                if ($node['node']['kind'] === 'array') {
                    foreach ($node['node']['items'] as $item) {
                        if ($item['kind'] === 'scalar') {
                            $this->allowed[] = $item['value'];
                        }
                    }
                    $this->allowedAt = self::LANG_CONFIG . ':' . $sig[$i]->line;
                    return;
                }
            }
        }
        $this->allowed = ['es'];
        $this->notSeen[] = ['file' => self::LANG_CONFIG, 'line' => 0, 'reason' => "no se lee set_config('allowed_langs', [...]) por tokens: se toma ['es'], el valor de Config::initAppAllowedLangsConfig() sin la opción"];
    }

    /**
     * @return void
     */
    private function listPhpFiles(): void
    {
        $base = $this->root . '/app';
        if (!is_dir($base)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo || strtolower($item->getExtension()) !== 'php') {
                continue;
            }
            $rel = substr(str_replace('\\', '/', $item->getPathname()), strlen($this->root) + 1);
            //El mismo universo que el resto del atlas (sin vendor, pruebas ni caché).
            foreach (AtlasStore::APP_EXCLUDED as $skipped) {
                if (str_contains('/' . $rel, $skipped)) {
                    continue 2;
                }
            }
            $this->phpFiles[] = $rel;
            $this->classFiles[strtolower(basename($rel, '.php'))][] = $rel;
        }
        sort($this->phpFiles, \SORT_STRING);
    }

    /**
     * Los tokens significativos de un archivo, su espacio de nombres, sus `use`, sus clases (con constantes y métodos) y
     * sus funciones.
     *
     * @param string $rel
     * @return array<string,mixed>
     */
    private function analyze(string $rel): array
    {
        if (isset($this->analyzed[$rel])) {
            return $this->analyzed[$rel];
        }
        $content = @file_get_contents($this->root . '/' . $rel);
        $sig = [];
        foreach ($content === false ? [] : \PhpToken::tokenize($content) as $token) {
            if (!$token->isIgnorable()) {
                $sig[] = $token;
            }
        }
        $namespace = '';
        $uses = [];
        $classes = [];
        $functions = [];
        $stack = [];
        $pendingClass = null;
        $pendingFunction = null;
        $count = count($sig);
        for ($i = 0; $i < $count; $i++) {
            $t = $sig[$i];
            if ($t->is(T_NAMESPACE) && isset($sig[$i + 1]) && $sig[$i + 1]->is([T_STRING, T_NAME_QUALIFIED])) {
                $namespace = $sig[$i + 1]->text;
                continue;
            }
            if ($t->is(T_USE) && $stack === [] && $classes === []) {
                $i = $this->readUse($sig, $i, $uses);
                continue;
            }
            if ($t->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && !($sig[$i - 1] ?? null)?->is(T_DOUBLE_COLON)) {
                $anonymous = ($sig[$i - 1] ?? null)?->is(T_NEW) ?? false;
                $name = !$anonymous && isset($sig[$i + 1]) && $sig[$i + 1]->is(T_STRING) ? $sig[$i + 1]->text : null;
                $parent = null;
                for ($j = $i + 1; $j < $count && $sig[$j]->text !== '{'; $j++) {
                    if ($sig[$j]->is(T_EXTENDS) && isset($sig[$j + 1])) {
                        $parent = $sig[$j + 1]->text;
                    }
                }
                $pendingClass = ['name' => $name === null ? null : ltrim($namespace . '\\' . $name, '\\'), 'parent' => $parent];
                continue;
            }
            if ($t->is(T_FUNCTION)) {
                $next = $sig[$i + 1] ?? null;
                if ($next !== null && $next->text === '&') {
                    $next = $sig[$i + 2] ?? null;
                }
                $pendingFunction = ['name' => $next !== null && $next->is(T_STRING) ? $next->text : null];
                continue;
            }
            if ($t->text === ';' && $pendingFunction !== null) {
                $pendingFunction = null;
                continue;
            }
            if ($t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                if ($t->text === '{' && $pendingClass !== null) {
                    $stack[] = ['type' => 'class', 'start' => $i] + $pendingClass;
                    $pendingClass = null;
                } elseif ($t->text === '{' && $pendingFunction !== null) {
                    $class = null;
                    foreach (array_reverse($stack) as $scope) {
                        if ($scope['type'] === 'class') {
                            $class = $scope['name'];
                            break;
                        }
                    }
                    $direct = $stack !== [] && end($stack)['type'] === 'class';
                    $stack[] = ['type' => 'function', 'start' => $i, 'name' => $pendingFunction['name'], 'class' => $class, 'method' => $direct];
                    $pendingFunction = null;
                } else {
                    $stack[] = ['type' => 'block', 'start' => $i];
                }
                continue;
            }
            if ($t->text === '}' && $stack !== []) {
                $scope = array_pop($stack);
                if ($scope['type'] === 'class') {
                    $classes[] = ['name' => $scope['name'], 'parent' => $scope['parent'], 'start' => $scope['start'], 'end' => $i];
                } elseif ($scope['type'] === 'function') {
                    $functions[] = ['name' => $scope['name'], 'class' => $scope['class'], 'method' => $scope['method'], 'start' => $scope['start'], 'end' => $i];
                }
            }
        }
        $info = ['sig' => $sig, 'namespace' => $namespace, 'uses' => $uses, 'classes' => $classes, 'functions' => $functions];
        $this->analyzed[$rel] = $info;
        return $info;
    }

    /**
     * @param \PhpToken[] $sig
     * @param int $i
     * @param array<string,string> $uses
     * @return int
     */
    private function readUse(array $sig, int $i, array &$uses): int
    {
        $count = count($sig);
        $j = $i + 1;
        if (isset($sig[$j]) && $sig[$j]->is([T_FUNCTION, T_CONST])) {
            while ($j < $count && $sig[$j]->text !== ';') {
                $j++;
            }
            return $j;
        }
        while ($j < $count && $sig[$j]->text !== ';') {
            if ($sig[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $name = ltrim($sig[$j]->text, '\\');
                $alias = substr($name, (int) strrpos('\\' . $name, '\\'));
                if (isset($sig[$j + 1]) && $sig[$j + 1]->is(T_AS) && isset($sig[$j + 2])) {
                    $alias = $sig[$j + 2]->text;
                    $j += 2;
                }
                $uses[strtolower($alias)] = $name;
            }
            $j++;
        }
        return $j;
    }

    /**
     * @param array<string,mixed> $info
     * @param int $index
     * @return array<string,mixed>|null La función más interna que contiene el token.
     */
    private static function functionAt(array $info, int $index): ?array
    {
        $found = null;
        foreach ($info['functions'] as $function) {
            if ($function['start'] < $index && $index < $function['end'] && ($found === null || $function['start'] > $found['start'])) {
                $found = $function;
            }
        }
        return $found;
    }

    /**
     * @param array<string,mixed> $info
     * @param int $index
     * @return string|null
     */
    private static function classAt(array $info, int $index): ?string
    {
        $found = null;
        foreach ($info['classes'] as $class) {
            if ($class['start'] < $index && $index < $class['end'] && ($found === null || $class['start'] > $found['start'])) {
                $found = $class;
            }
        }
        return $found['name'] ?? null;
    }

    /**
     * @param string $name
     * @param array<string,mixed> $info
     * @param string|null $class
     * @return string|null
     */
    private function resolveClass(string $name, array $info, ?string $class): ?string
    {
        $lower = strtolower($name);
        if ($lower === 'self' || $lower === 'static') {
            return $class;
        }
        if ($lower === 'parent') {
            return $class === null ? null : $this->parentOf($class);
        }
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }
        $first = strtolower(explode('\\', $name)[0]);
        if (isset($info['uses'][$first])) {
            $rest = substr($name, strlen($first));
            return $info['uses'][$first] . $rest;
        }
        return ltrim($info['namespace'] . '\\' . $name, '\\');
    }

    /**
     * @param string $class
     * @return string|null
     */
    private function classFile(string $class): ?string
    {
        $lower = strtolower(ltrim($class, '\\'));
        if (array_key_exists($lower, $this->classFileCache)) {
            return $this->classFileCache[$lower];
        }
        $short = substr($lower, (int) strrpos('\\' . $lower, '\\'));
        $this->classFileCache[$lower] = null;
        foreach ($this->classFiles[$short] ?? [] as $rel) {
            foreach ($this->analyze($rel)['classes'] as $declared) {
                if ($declared['name'] !== null && strtolower($declared['name']) === $lower) {
                    $this->classFileCache[$lower] = $rel;
                    return $rel;
                }
            }
        }
        return null;
    }

    /**
     * @param string $class
     * @return string|null
     */
    private function parentOf(string $class): ?string
    {
        $file = $this->classFile($class);
        if ($file === null) {
            return null;
        }
        $info = $this->analyze($file);
        foreach ($info['classes'] as $declared) {
            if ($declared['name'] !== null && strtolower($declared['name']) === strtolower($class) && $declared['parent'] !== null) {
                return $this->resolveClass($declared['parent'], $info, $class);
            }
        }
        return null;
    }

    //──── Evaluación de expresiones ────────────────────────────────────────────────────

    /**
     * Evalúa el tramo [$start, $end) de los tokens significativos de un archivo: literales, `__DIR__`, constantes (de
     * clase, con sus padres, y de `define`), concatenación, `&&` de booleanos (los interruptores), `dirname()`, `basepath()`
     * y un método estático sin argumentos
     * cuyo cuerpo es un solo `return`. Nada más.
     *
     * @param string $rel
     * @param int $start
     * @param int $end
     * @param string|null $class
     * @param int $depth
     * @return array{ok:bool,value:mixed,text:string,reason:string}
     */
    private function evaluate(string $rel, int $start, int $end, ?string $class, int $depth = 0): array
    {
        $info = $this->analyze($rel);
        $sig = $info['sig'];
        $text = trim(implode(' ', array_map(fn(\PhpToken $t): string => $t->text, array_slice($sig, $start, max(0, $end - $start)))));
        if ($start >= $end) {
            return self::failed($text, 'vacía');
        }
        if ($depth > self::MAX_DEPTH) {
            return self::failed($text, 'demasiadas indirecciones');
        }
        $conjunction = self::splitTopLevel($sig, $start, $end, '&&');
        if (count($conjunction) > 1) {
            $value = true;
            foreach ($conjunction as [$from, $to]) {
                $piece = $this->evaluate($rel, $from, $to, $class, $depth + 1);
                if (!$piece['ok'] || !is_bool($piece['value'])) {
                    return self::failed($text, 'un término de la conjunción no es un booleano que se lea: ' . $piece['text']);
                }
                $value = $value && $piece['value'];
            }
            return ['ok' => true, 'value' => $value, 'text' => $text, 'reason' => ''];
        }
        $parts = self::splitTopLevel($sig, $start, $end, '.');
        if (count($parts) > 1) {
            $value = '';
            foreach ($parts as [$from, $to]) {
                $piece = $this->evaluate($rel, $from, $to, $class, $depth + 1);
                if (!$piece['ok'] || !is_scalar($piece['value'])) {
                    return self::failed($text, 'un trozo de la concatenación no se resuelve: ' . $piece['text'] . ' (' . $piece['reason'] . ')');
                }
                $value .= (string) $piece['value'];
            }
            return ['ok' => true, 'value' => $value, 'text' => $text, 'reason' => ''];
        }
        $count = $end - $start;
        $first = $sig[$start];
        if ($first->text === '(' && $sig[$end - 1]->text === ')' && self::closing($sig, $start) === $end - 1) {
            return $this->evaluate($rel, $start + 1, $end - 1, $class, $depth + 1);
        }
        if ($count === 1) {
            if ($first->is(T_CONSTANT_ENCAPSED_STRING)) {
                return ['ok' => true, 'value' => self::literal($first->text), 'text' => $text, 'reason' => ''];
            }
            if ($first->is(T_LNUMBER)) {
                return ['ok' => true, 'value' => (int) $first->text, 'text' => $text, 'reason' => ''];
            }
            if ($first->is(T_DIR)) {
                return ['ok' => true, 'value' => dirname($this->root . '/' . $rel), 'text' => $text, 'reason' => ''];
            }
            if ($first->is(T_STRING)) {
                $lower = strtolower($first->text);
                if (in_array($lower, ['true', 'false', 'null'], true)) {
                    return ['ok' => true, 'value' => $lower === 'true' ? true : ($lower === 'false' ? false : null), 'text' => $text, 'reason' => ''];
                }
                $define = $this->defines()[$first->text] ?? null;
                if ($define === null) {
                    return self::failed($text, "constante global sin define() en app/config: {$first->text}");
                }
                return $this->evaluate($define['file'], $define['start'], $define['end'], null, $depth + 1);
            }
            return self::failed($text, 'forma no soportada');
        }
        $isName = $first->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC]);
        if ($isName && $count === 3 && $sig[$start + 1]->is(T_DOUBLE_COLON) && $sig[$start + 2]->is(T_STRING)) {
            $target = $this->resolveClass($first->text, $info, $class);
            return $target === null ? self::failed($text, 'clase sin resolver') : $this->classConstant($target, $sig[$start + 2]->text, $depth, $text);
        }
        if ($isName && $count === 5 && $sig[$start + 1]->is(T_DOUBLE_COLON) && $sig[$start + 2]->is(T_STRING) && $sig[$start + 3]->text === '(' && $sig[$start + 4]->text === ')') {
            $target = $this->resolveClass($first->text, $info, $class);
            return $target === null ? self::failed($text, 'clase sin resolver') : $this->staticReturn($target, $sig[$start + 2]->text, $depth, $text);
        }
        if ($first->is(T_STRING) && in_array(strtolower($first->text), ['dirname', 'basepath'], true) && ($sig[$start + 1] ?? null)?->text === '(' && self::closing($sig, $start + 1) === $end - 1) {
            $arguments = self::splitTopLevel($sig, $start + 2, $end - 1, ',');
            $argument = $arguments === [] ? null : $this->evaluate($rel, $arguments[0][0], $arguments[0][1], $class, $depth + 1);
            if (strtolower($first->text) === 'basepath') {
                $value = $argument === null ? '' : $argument['value'];
                if ($argument !== null && (!$argument['ok'] || !is_string($value))) {
                    return self::failed($text, 'el argumento de basepath() no se resuelve');
                }
                return ['ok' => true, 'value' => str_replace('//', '/', $this->root . '/' . $value), 'text' => $text, 'reason' => ''];
            }
            if ($argument === null || !$argument['ok'] || !is_string($argument['value'])) {
                return self::failed($text, 'el argumento de dirname() no se resuelve');
            }
            $levels = 1;
            if (isset($arguments[1])) {
                $level = $this->evaluate($rel, $arguments[1][0], $arguments[1][1], $class, $depth + 1);
                $levels = $level['ok'] && is_int($level['value']) && $level['value'] > 0 ? $level['value'] : 0;
                if ($levels === 0) {
                    return self::failed($text, 'los niveles de dirname() no se resuelven');
                }
            }
            return ['ok' => true, 'value' => dirname($argument['value'], $levels), 'text' => $text, 'reason' => ''];
        }
        return self::failed($text, 'forma no soportada');
    }

    /**
     * Lo que devuelve evaluate() cuando no se resuelve.
     *
     * @param string $text
     * @param string $reason
     * @return array{ok:bool,value:mixed,text:string,reason:string}
     */
    private static function failed(string $text, string $reason): array
    {
        return ['ok' => false, 'value' => null, 'text' => $text, 'reason' => $reason];
    }

    /**
     * @param string $class
     * @param string $name
     * @param int $depth
     * @param string $text
     * @return array{ok:bool,value:mixed,text:string,reason:string}
     */
    private function classConstant(string $class, string $name, int $depth, string $text): array
    {
        $seen = [];
        $current = $class;
        while ($current !== null && !isset($seen[strtolower($current)])) {
            $seen[strtolower($current)] = true;
            $file = $this->classFile($current);
            if ($file === null) {
                return ['ok' => false, 'value' => null, 'text' => $text, 'reason' => "clase fuera de src/app o sin archivo: {$current}"];
            }
            $range = $this->constantRange($file, $current, $name);
            if ($range !== null) {
                return $this->evaluate($file, $range[0], $range[1], $current, $depth + 1);
            }
            $current = $this->parentOf($current);
        }
        return ['ok' => false, 'value' => null, 'text' => $text, 'reason' => "constante no encontrada: {$class}::{$name}"];
    }

    /**
     * @param string $file
     * @param string $class
     * @param string $name
     * @return array{0:int,1:int}|null
     */
    private function constantRange(string $file, string $class, string $name): ?array
    {
        $info = $this->analyze($file);
        $sig = $info['sig'];
        foreach ($info['classes'] as $declared) {
            if ($declared['name'] === null || strtolower($declared['name']) !== strtolower($class)) {
                continue;
            }
            $depth = 0;
            for ($i = $declared['start'] + 1; $i < $declared['end']; $i++) {
                $text = $sig[$i]->text;
                if ($text === '{' || $sig[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                } elseif ($text === '}') {
                    $depth--;
                } elseif ($depth === 0 && $sig[$i]->is(T_CONST)) {
                    $j = $i + 1;
                    while ($j < $declared['end']) {
                        $equals = $j;
                        while ($equals < $declared['end'] && $sig[$equals]->text !== '=') {
                            $equals++;
                        }
                        $stop = $equals + 1;
                        $nesting = 0;
                        while ($stop < $declared['end']) {
                            $s = $sig[$stop]->text;
                            if (in_array($s, ['(', '['], true)) {
                                $nesting++;
                            } elseif (in_array($s, [')', ']'], true)) {
                                $nesting--;
                            } elseif ($nesting === 0 && ($s === ',' || $s === ';')) {
                                break;
                            }
                            $stop++;
                        }
                        if ($sig[$equals - 1]->text === $name) {
                            return [$equals + 1, $stop];
                        }
                        if ($sig[$stop]->text === ';') {
                            break;
                        }
                        $j = $stop + 1;
                    }
                }
            }
        }
        return null;
    }

    /**
     * @param string $class
     * @param string $method
     * @param int $depth
     * @param string $text
     * @return array{ok:bool,value:mixed,text:string,reason:string}
     */
    private function staticReturn(string $class, string $method, int $depth, string $text): array
    {
        $file = $this->classFile($class);
        if ($file === null) {
            return ['ok' => false, 'value' => null, 'text' => $text, 'reason' => "clase fuera de src/app o sin archivo: {$class}"];
        }
        $info = $this->analyze($file);
        foreach ($info['functions'] as $function) {
            if ($function['method'] && $function['class'] !== null && strtolower($function['class']) === strtolower($class) && strtolower((string) $function['name']) === strtolower($method)) {
                $sig = $info['sig'];
                $start = $function['start'] + 1;
                if ($sig[$start]->is(T_RETURN) && $sig[$function['end'] - 1]->text === ';') {
                    $semicolons = 0;
                    for ($i = $start; $i < $function['end']; $i++) {
                        $semicolons += $sig[$i]->text === ';' ? 1 : 0;
                    }
                    if ($semicolons === 1) {
                        return $this->evaluate($file, $start + 1, $function['end'] - 1, $class, $depth + 1);
                    }
                }
                return ['ok' => false, 'value' => null, 'text' => $text, 'reason' => "el método {$class}::{$method}() no es un solo return"];
            }
        }
        return ['ok' => false, 'value' => null, 'text' => $text, 'reason' => "método no encontrado: {$class}::{$method}()"];
    }

    /**
     * @return array<string,array{file:string,start:int,end:int,line:int}>
     */
    private function defines(): array
    {
        if ($this->defines !== null) {
            return $this->defines;
        }
        $this->defines = [];
        foreach ($this->phpFiles as $rel) {
            if (dirname($rel) !== self::CONFIG_DIR) {
                continue;
            }
            $sig = $this->analyze($rel)['sig'];
            $count = count($sig);
            for ($i = 0; $i < $count - 4; $i++) {
                if ($sig[$i]->is(T_STRING) && strtolower($sig[$i]->text) === 'define' && $sig[$i + 1]->text === '(' && $sig[$i + 2]->is(T_CONSTANT_ENCAPSED_STRING) && $sig[$i + 3]->text === ',') {
                    $close = self::closing($sig, $i + 1);
                    $this->defines[(string) self::literal($sig[$i + 2]->text)] = ['file' => $rel, 'start' => $i + 4, 'end' => $close, 'line' => $sig[$i]->line];
                }
            }
        }
        return $this->defines;
    }

    //──── Inyectores ───────────────────────────────────────────────────────────────────

    /**
     * Los sitios de `Clase::injectLang(`: de ellos sale la fase de un inyector que vive en un `injectLang()`.
     *
     * @return void
     */
    private function collectInjectLangCalls(): void
    {
        foreach ($this->phpFiles as $rel) {
            $content = (string) @file_get_contents($this->root . '/' . $rel);
            if (!str_contains($content, 'injectLang')) {
                continue;
            }
            $info = $this->analyze($rel);
            $sig = $info['sig'];
            $count = count($sig);
            for ($i = 1; $i < $count - 2; $i++) {
                if ($sig[$i]->is(T_DOUBLE_COLON) && $sig[$i + 1]->is(T_STRING) && $sig[$i + 1]->text === 'injectLang' && $sig[$i + 2]->text === '('
                    && $sig[$i - 1]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC])) {
                    $class = $this->resolveClass($sig[$i - 1]->text, $info, self::classAt($info, $i));
                    if ($class === null) {
                        continue;
                    }
                    $function = self::functionAt($info, $i);
                    $this->injectLangCalls[strtolower($class)][] = [
                        'at' => $rel . ':' . $sig[$i]->line,
                        'switches' => $this->guardsOf($rel, $i),
                        'function' => $function === null ? null : ($function['name'] === null ? 'closure' : ($function['class'] !== null ? $function['class'] . '::' : '') . $function['name']),
                        'boot' => $function !== null && $function['name'] !== null && strtolower($function['name']) === 'routes',
                    ];
                }
            }
        }
    }

    /**
     * @param string $rel
     * @return void
     */
    private function collectInjectors(string $rel): void
    {
        $info = $this->analyze($rel);
        $sig = $info['sig'];
        $count = count($sig);
        $ctors = [];
        $used = [];
        $bindings = [];
        $arrays = [];
        $foreach = [];
        for ($i = 0; $i < $count; $i++) {
            if ($sig[$i]->is(T_NEW) && isset($sig[$i + 2]) && $sig[$i + 2]->text === '(' && $sig[$i + 1]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && strtolower((string) $this->resolveClass($sig[$i + 1]->text, $info, self::classAt($info, $i))) === self::INJECTOR_CLASS) {
                $close = self::closing($sig, $i + 2);
                $ctors[$i] = ['args' => self::splitTopLevel($sig, $i + 3, $close, ','), 'line' => $sig[$i]->line, 'close' => $close];
            }
        }
        for ($i = 0; $i < $count; $i++) {
            $t = $sig[$i];
            if ($t->is(T_VARIABLE) && ($sig[$i + 1] ?? null)?->text === '=' && isset($ctors[$i + 2])) {
                $bindings[$t->text] = ['ctor' => $i + 2, 'function' => self::functionAt($info, $i)['start'] ?? -1];
                continue;
            }
            if ($t->is(T_VARIABLE) && ($sig[$i + 1] ?? null)?->text === '=' && ($sig[$i + 2] ?? null)?->text === '[') {
                $close = self::closing($sig, $i + 2);
                $elements = [];
                foreach (self::splitTopLevel($sig, $i + 3, $close, ',') as [$from, $to]) {
                    for ($k = $from; $k < $to; $k++) {
                        if ($sig[$k]->is(T_DOUBLE_ARROW) && isset($ctors[$k + 1]) && $ctors[$k + 1]['close'] === $to - 1) {
                            $elements[] = ['key' => [$from, $k], 'ctor' => $k + 1];
                            break;
                        }
                    }
                }
                if ($elements !== []) {
                    $arrays[$t->text] = $elements;
                }
                continue;
            }
            if ($t->is(T_FOREACH) && ($sig[$i + 2] ?? null)?->is(T_VARIABLE) && ($sig[$i + 3] ?? null)?->is(T_AS) && ($sig[$i + 4] ?? null)?->is(T_VARIABLE)
                && ($sig[$i + 5] ?? null)?->is(T_DOUBLE_ARROW) && ($sig[$i + 6] ?? null)?->is(T_VARIABLE)) {
                $foreach[$sig[$i + 6]->text] = ['array' => $sig[$i + 2]->text, 'key' => $sig[$i + 4]->text];
                continue;
            }
            $receiver = null;
            $arrow = null;
            if ($t->is(T_VARIABLE) && ($sig[$i + 1] ?? null)?->is(T_OBJECT_OPERATOR)) {
                $receiver = $t->text;
                $arrow = $i + 1;
            } elseif (isset($ctors[$i]) && ($sig[$ctors[$i]['close'] + 1] ?? null)?->is(T_OBJECT_OPERATOR)) {
                $arrow = $ctors[$i]['close'] + 1;
            }
            if ($arrow === null || !($sig[$arrow + 1] ?? null)?->is(T_STRING) || ($sig[$arrow + 2] ?? null)?->text !== '(') {
                continue;
            }
            $method = $sig[$arrow + 1]->text;
            if ($method !== 'injectGroup' && $method !== 'inject') {
                continue;
            }
            $close = self::closing($sig, $arrow + 2);
            $args = self::splitTopLevel($sig, $arrow + 3, $close, ',');
            $line = $sig[$arrow + 1]->line;
            if ($receiver === null) {
                $this->addPairing($rel, $i, $ctors[$i], $method, $args[0] ?? null, $line, $arrow);
                $used[$i] = true;
                continue;
            }
            if (isset($foreach[$receiver], $arrays[$foreach[$receiver]['array']])) {
                $argText = isset($args[0]) && $args[0][1] - $args[0][0] === 1 ? $sig[$args[0][0]]->text : null;
                foreach ($arrays[$foreach[$receiver]['array']] as $element) {
                    $groupRange = $method === 'inject' ? null : ($argText === $foreach[$receiver]['key'] ? $element['key'] : ($args[0] ?? null));
                    $this->addPairing($rel, $element['ctor'], $ctors[$element['ctor']], $method, $groupRange, $line, $arrow);
                    $used[$element['ctor']] = true;
                }
                continue;
            }
            $binding = $bindings[$receiver] ?? null;
            if ($binding !== null && $binding['ctor'] < $i && $binding['function'] === (self::functionAt($info, $i)['start'] ?? -1)) {
                $this->addPairing($rel, $binding['ctor'], $ctors[$binding['ctor']], $method, $args[0] ?? null, $line, $arrow);
                $used[$binding['ctor']] = true;
            } elseif ($method === 'injectGroup') {
                $this->notSeen[] = ['file' => $rel, 'line' => $line, 'reason' => "->injectGroup() sobre {$receiver}, que no se une a ningún new LangInjector del mismo método"];
            }
        }
        foreach ($ctors as $index => $ctor) {
            if (!isset($used[$index])) {
                $this->notSeen[] = ['file' => $rel, 'line' => $ctor['line'], 'reason' => 'new LangInjector sin inject()/injectGroup() que se le pueda unir por tokens'];
            }
        }
    }

    /**
     * @param string $rel
     * @param int $ctorIndex
     * @param array<string,mixed> $ctor
     * @param string $method
     * @param array{0:int,1:int}|null $groupRange
     * @param int $line
     * @param int $callIndex
     * @return void
     */
    private function addPairing(string $rel, int $ctorIndex, array $ctor, string $method, ?array $groupRange, int $line, int $callIndex): void
    {
        $info = $this->analyze($rel);
        $class = self::classAt($info, $callIndex);
        $function = self::functionAt($info, $callIndex);
        $directory = isset($ctor['args'][0]) ? $this->evaluate($rel, $ctor['args'][0][0], $ctor['args'][0][1], $class) : null;
        $group = $method === 'inject' ? null : ($groupRange === null ? null : $this->evaluate($rel, $groupRange[0], $groupRange[1], $class));
        $langs = $this->evaluateLangs($rel, $ctor['args'][1] ?? null, $ctorIndex);
        [$step, $calledFrom] = $this->stepOf($rel, $class, $function);
        $switches = $this->guardsOf($rel, $callIndex);
        //Un injectLang() solo depende de un interruptor si TODAS sus llamadas lo exigen.
        $common = null;
        foreach ($calledFrom as $call) {
            $byConstant = array_column((array) $call['switches'], null, 'constant');
            $common = $common === null ? $byConstant : array_intersect_key($common, $byConstant);
        }
        foreach ($common ?? [] as $constant => $guard) {
            if (!in_array($constant, array_column($switches, 'constant'), true)) {
                $switches[] = $guard;
            }
        }
        $dir = null;
        if ($directory !== null && $directory['ok'] && is_string($directory['value'])) {
            $dir = self::normalize($directory['value']);
            $dir = str_starts_with($dir, $this->root . '/') ? substr($dir, strlen($this->root) + 1) : $dir;
        }
        $at = $rel . ':' . $line;
        if ($dir === null) {
            $this->notSeen[] = ['file' => $rel, 'line' => $line, 'reason' => 'la carpeta del LangInjector no se resuelve: ' . ($directory['text'] ?? '') . ' (' . ($directory['reason'] ?? 'sin argumento') . ')'];
        }
        if ($method === 'injectGroup' && ($group === null || !$group['ok'] || !is_scalar($group['value']))) {
            $this->notSeen[] = ['file' => $rel, 'line' => $line, 'reason' => 'el grupo de injectGroup() no se resuelve: ' . ($group['text'] ?? '') . ' (' . ($group['reason'] ?? 'sin argumento') . ')'];
        }
        if (!$langs['resolved']) {
            $this->notSeen[] = ['file' => $rel, 'line' => $line, 'reason' => 'los idiomas del LangInjector no se resuelven: ' . $langs['text'] . "; se leen los permitidos y 'default'"];
        }
        $this->injectors[] = [
            'at' => $at,
            'constructedAt' => $rel . ':' . $ctor['line'],
            'class' => $class,
            'function' => $function === null ? null : ($function['name'] ?? 'closure'),
            'method' => $method,
            'directory' => $dir,
            'directoryExists' => $dir !== null && is_dir($this->absolute($dir)),
            'group' => $group !== null && $group['ok'] && is_scalar($group['value']) ? (string) $group['value'] : null,
            'langs' => $langs['langs'],
            'withDefault' => $langs['withDefault'],
            'source' => $dir !== null && str_starts_with($dir . '/', self::LANG_DIR . '/') ? self::SOURCE_FRAMEWORK : self::SOURCE_MODULE,
            'step' => $step,
            'calledFrom' => array_map(function (array $call): array {
                unset($call['switches']);
                return $call;
            }, $calledFrom),
            'files' => [],
            'entries' => 0,
            'switches' => $switches,
        ];
    }

    /**
     * @param string $rel
     * @param array{0:int,1:int}|null $range
     * @param int $ctorIndex
     * @return array{langs:string[],withDefault:bool,resolved:bool,text:string}
     */
    private function evaluateLangs(string $rel, ?array $range, int $ctorIndex): array
    {
        $info = $this->analyze($rel);
        $sig = $info['sig'];
        if ($range === null) {
            return ['langs' => $this->langsWithDefault(true), 'withDefault' => true, 'resolved' => false, 'text' => '(sin argumento)'];
        }
        $text = implode(' ', array_map(fn(\PhpToken $t): string => $t->text, array_slice($sig, $range[0], $range[1] - $range[0])));
        $texts = [$text];
        if ($range[1] - $range[0] === 1 && $sig[$range[0]]->is(T_VARIABLE)) {
            $variable = $sig[$range[0]]->text;
            $function = self::functionAt($info, $ctorIndex);
            $from = $function === null ? 0 : $function['start'];
            $texts = [];
            for ($i = $from; $i < $ctorIndex; $i++) {
                if ($sig[$i]->is(T_VARIABLE) && $sig[$i]->text === $variable && (($sig[$i + 1] ?? null)?->text === '=' || (($sig[$i + 1] ?? null)?->text === '[' && ($sig[$i + 2] ?? null)?->text === ']'))) {
                    $j = $i;
                    $statement = [];
                    while ($j < $ctorIndex && $sig[$j]->text !== ';') {
                        $statement[] = $sig[$j]->text;
                        $j++;
                    }
                    $texts[] = implode(' ', $statement);
                }
            }
        }
        $joined = implode(' ', $texts);
        $resolved = (bool) preg_match('/get_allowed_langs|appAllowedLangs/', $joined);
        $default = str_contains($joined, "'default'") || str_contains($joined, '"default"');
        return ['langs' => $this->langsWithDefault($default || !$resolved), 'withDefault' => $default, 'resolved' => $resolved, 'text' => $text];
    }

    /**
     * La fase de un inyector: dónde corre respecto a los demás.
     *
     * @param string $rel
     * @param string|null $class
     * @param array<string,mixed>|null $function
     * @return array{0:?string,1:array<int,array<string,mixed>>}
     */
    private function stepOf(string $rel, ?string $class, ?array $function): array
    {
        if ($rel === self::CONFIG_FILE) {
            return [self::STEP_BASE, []];
        }
        if ($rel === self::FINAL_FILE) {
            return [self::STEP_FINAL, []];
        }
        foreach (self::EXTENSION_DIRS as $directory) {
            if (str_starts_with($rel, $directory . '/')) {
                $this->notSeen[] = ['file' => $rel, 'line' => 0, 'reason' => 'un inyector en una extensión: corre en el orden alfabético de su carpeta, que no se compara con la dinámica'];
                return [self::STEP_EXTENSION, []];
            }
        }
        $name = $function['name'] ?? null;
        if ($name !== null && strtolower($name) === 'routes') {
            return [self::STEP_ROUTES, []];
        }
        if ($name !== null && strtolower($name) === 'injectlang' && $class !== null) {
            $calls = $this->injectLangCalls[strtolower($class)] ?? [];
            if ($calls === []) {
                $this->notSeen[] = ['file' => $rel, 'line' => 0, 'reason' => "nadie llama a {$class}::injectLang(): su diccionario no se carga"];
                return [null, []];
            }
            $boot = array_filter($calls, fn(array $call): bool => $call['boot']);
            return [$boot !== [] ? self::STEP_ROUTES : self::STEP_REQUEST, $calls];
        }
        $this->notSeen[] = ['file' => $rel, 'line' => 0, 'reason' => 'un inyector fuera de Config, final-configurations, routes() o injectLang(): fase desconocida'];
        return [null, []];
    }

    /**
     * Los interruptores de módulo que exige una posición: cada `if (…)` o `elseif (…)` que la envuelve dentro de su función
     * (con llaves o sin ellas) y cuya condición pide, como término de una conjunción, un interruptor encendido
     * (`self::ENABLE`, `Clase::ENABLE` o un define de ModuleSwitches::DEFINE_PATTERN, solos o `=== true`). Un `||` en la
     * condición la deja fuera: ningún término es necesario. También el retorno temprano (earlyReturns()).
     *
     * @param string $rel
     * @param int $index
     * @return array<int,array{constant:string,enabled:?bool,at:string}>
     */
    private function guardsOf(string $rel, int $index): array
    {
        $info = $this->analyze($rel);
        $sig = $info['sig'];
        $function = self::functionAt($info, $index);
        $from = $function === null ? -1 : (int) $function['start'];
        $class = self::classAt($info, $index);
        $conditions = [];
        //Sin llaves: la sentencia que contiene la posición empieza por `if (…)`.
        $start = $index;
        for ($i = $index - 1; $i > $from; $i--) {
            $text = $sig[$i]->text;
            if ($text === ')' || $text === ']') {
                $i = self::opening($sig, $i);
                $start = $i;
                continue;
            }
            if ($text === ';' || $text === '{' || $text === '}' || $sig[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_OPEN_TAG])) {
                break;
            }
            $start = $i;
        }
        if ($sig[$start]->is([T_IF, T_ELSEIF]) && ($sig[$start + 1] ?? null)?->text === '(' && self::closing($sig, $start + 1) < $index) {
            $conditions[] = [$start + 2, self::closing($sig, $start + 1), $sig[$start]->line];
        }
        $depth = 0;
        for ($i = $index - 1; $i > $from; $i--) {
            $text = $sig[$i]->text;
            if ($text === '}') {
                $depth++;
            } elseif ($text === '{' || $sig[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                if ($depth > 0) {
                    $depth--;
                } elseif (($sig[$i - 1] ?? null)?->text === ')') {
                    $open = self::opening($sig, $i - 1);
                    if (($sig[$open - 1] ?? null)?->is([T_IF, T_ELSEIF])) {
                        $conditions[] = [$open + 1, $i - 1, $sig[$open - 1]->line];
                    }
                }
            }
        }
        $guards = [];
        foreach ($conditions as [$a, $b, $line]) {
            foreach ($this->switchesIn($rel, $a, $b, $class, $line) as $guard) {
                if (!in_array($guard['constant'], array_column($guards, 'constant'), true)) {
                    $guards[] = $guard;
                }
            }
        }
        foreach ($this->earlyReturns($rel, $index, $from, $class) as $guard) {
            if (!in_array($guard['constant'], array_column($guards, 'constant'), true)) {
                $guards[] = $guard;
            }
        }
        return $guards;
    }

    /**
     * Los interruptores que exige un retorno temprano anterior a la posición, en su misma función y en un bloque que la
     * envuelve: `if (!X) return …;`, `if (!X) { return …; }`, `if (X === false)`, `if (false === X)` o `if (X !== true)`.
     * Una condición con `||` exige cada interruptor negado de sus términos; un término con `&&` no exige nada. Un `elseif`
     * o un `else if` no cuentan: pudo entrar otra rama sin retornar.
     *
     * @param string $rel
     * @param int $index
     * @param int $from El `{` de la función que contiene la posición, o -1.
     * @param string|null $class
     * @return array<int,array{constant:string,enabled:?bool,at:string}>
     */
    private function earlyReturns(string $rel, int $index, int $from, ?string $class): array
    {
        $sig = $this->analyze($rel)['sig'];
        $open = [];
        $candidates = [];
        for ($i = $from + 1; $i < $index; $i++) {
            $text = $sig[$i]->text;
            if ($text === '{' || $sig[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $open[] = $i;
            } elseif ($text === '}') {
                array_pop($open);
            } elseif ($sig[$i]->is(T_IF) && !($sig[$i - 1] ?? null)?->is(T_ELSE) && ($sig[$i + 1] ?? null)?->text === '(') {
                $candidates[] = [$i, $open];
            }
        }
        $found = [];
        foreach ($candidates as [$if, $blocks]) {
            //El `if` tiene que estar en un bloque que siga abierto en la posición.
            if (array_slice($open, 0, count($blocks)) !== $blocks) {
                continue;
            }
            $close = self::closing($sig, $if + 1);
            $body = $close + 1;
            $braced = ($sig[$body] ?? null)?->text === '{';
            if (!($sig[$braced ? $body + 1 : $body] ?? null)?->is(T_RETURN)) {
                continue;
            }
            $end = $braced ? $body + 1 : $body;
            for ($depth = 0; $end < $index; $end++) {
                $text = $sig[$end]->text;
                if (in_array($text, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif (in_array($text, [')', ']', '}'], true)) {
                    $depth--;
                } elseif ($text === ';' && $depth === 0) {
                    break;
                }
            }
            if ($end >= $index || ($braced && (($sig[$end + 1] ?? null)?->text !== '}' || $end + 1 >= $index))) {
                continue;
            }
            foreach ($this->negatedSwitches($rel, $if + 2, $close, $class, $sig[$if]->line) as $guard) {
                $found[] = $guard;
            }
        }
        return $found;
    }

    /**
     * Los interruptores que tienen que estar encendidos cuando la condición [$start, $end) es falsa: los de cada término
     * negado de su disyunción de primer nivel.
     *
     * @param string $rel
     * @param int $start
     * @param int $end
     * @param string|null $class
     * @param int $line
     * @return array<int,array{constant:string,enabled:?bool,at:string}>
     */
    private function negatedSwitches(string $rel, int $start, int $end, ?string $class, int $line): array
    {
        $sig = $this->analyze($rel)['sig'];
        $terms = [];
        $depth = 0;
        $from = $start;
        $conjunction = [];
        for ($i = $start; $i < $end; $i++) {
            $text = $sig[$i]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && $sig[$i]->is([T_LOGICAL_OR, T_LOGICAL_AND, T_LOGICAL_XOR])) {
                return [];
            } elseif ($depth === 0 && $sig[$i]->is(T_BOOLEAN_OR)) {
                $terms[] = [$from, $i];
                $from = $i + 1;
            } elseif ($depth === 0 && $sig[$i]->is(T_BOOLEAN_AND)) {
                $conjunction[count($terms)] = true;
            }
        }
        $terms[] = [$from, $end];
        $found = [];
        foreach ($terms as $position => [$a, $b]) {
            if (isset($conjunction[$position])) {
                continue;
            }
            [$a, $b] = self::unwrap($sig, $a, $b);
            $positive = null;
            if ($b - $a > 1 && $sig[$a]->text === '!') {
                $positive = [$a + 1, $b];
            } elseif ($b - $a > 2 && (($sig[$b - 2]->is([T_IS_IDENTICAL, T_IS_EQUAL]) && strtolower($sig[$b - 1]->text) === 'false') || ($sig[$b - 2]->is([T_IS_NOT_IDENTICAL, T_IS_NOT_EQUAL]) && strtolower($sig[$b - 1]->text) === 'true'))) {
                $positive = [$a, $b - 2];
            } elseif ($b - $a > 2 && strtolower($sig[$a]->text) === 'false' && $sig[$a + 1]->is([T_IS_IDENTICAL, T_IS_EQUAL])) {
                $positive = [$a + 2, $b];
            }
            if ($positive === null) {
                continue;
            }
            $unwrapped = self::unwrap($sig, $positive[0], $positive[1]);
            //Sin paréntesis solo un nombre, `Clase::ENABLE` o `Clase::enabled()`: `!X === false` niega X antes de comparar.
            $byMethod = $positive[1] - $positive[0] === 5 && $sig[$positive[0] + 2]->text === 'enabled' && $sig[$positive[0] + 3]->text === '(';
            if ($unwrapped === $positive && !in_array($positive[1] - $positive[0], [1, 3], true) && !$byMethod) {
                continue;
            }
            $positive = $unwrapped;
            foreach ($this->switchesIn($rel, $positive[0], $positive[1], $class, $line) as $guard) {
                $found[] = $guard;
            }
        }
        return $found;
    }

    /**
     * El tramo [$a, $b) sin los paréntesis que lo envuelven enteros.
     *
     * @param \PhpToken[] $sig
     * @param int $a
     * @param int $b
     * @return array{0:int,1:int}
     */
    private static function unwrap(array $sig, int $a, int $b): array
    {
        while ($b - $a > 2 && $sig[$a]->text === '(' && self::closing($sig, $a) === $b - 1) {
            $a++;
            $b--;
        }
        return [$a, $b];
    }

    /**
     * Los interruptores que una condición [$start, $end) exige encendidos: los términos de su conjunción de primer nivel.
     *
     * @param string $rel
     * @param int $start
     * @param int $end
     * @param string|null $class
     * @param int $line
     * @return array<int,array{constant:string,enabled:?bool,at:string}>
     */
    private function switchesIn(string $rel, int $start, int $end, ?string $class, int $line): array
    {
        $info = $this->analyze($rel);
        $sig = $info['sig'];
        $terms = [];
        $depth = 0;
        $from = $start;
        for ($i = $start; $i < $end; $i++) {
            $text = $sig[$i]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && $sig[$i]->is([T_BOOLEAN_OR, T_LOGICAL_OR, T_LOGICAL_XOR])) {
                return [];
            } elseif ($depth === 0 && $sig[$i]->is([T_BOOLEAN_AND, T_LOGICAL_AND])) {
                $terms[] = [$from, $i];
                $from = $i + 1;
            }
        }
        $terms[] = [$from, $end];
        $found = [];
        foreach ($terms as [$a, $b]) {
            while ($b - $a > 2 && $sig[$a]->text === '(' && self::closing($sig, $a) === $b - 1) {
                $a++;
                $b--;
            }
            if ($b - $a > 2 && $sig[$b - 2]->is([T_IS_IDENTICAL, T_IS_EQUAL]) && strtolower($sig[$b - 1]->text) === 'true') {
                $b -= 2;
            }
            $key = null;
            $value = null;
            //`Clase::enabled()` (SystemApprovalsRoutes) es el interruptor de su `const ENABLE`: su cuerpo no se evalúa.
            $byMethod = $b - $a === 5 && $sig[$a]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC]) && $sig[$a + 1]->is(T_DOUBLE_COLON)
                && $sig[$a + 2]->text === 'enabled' && $sig[$a + 3]->text === '(' && $sig[$a + 4]->text === ')';
            if ($b - $a === 1 && $sig[$a]->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && preg_match(ModuleSwitches::DEFINE_PATTERN, ltrim($sig[$a]->text, '\\')) === 1) {
                $key = ltrim($sig[$a]->text, '\\');
            } elseif (($byMethod || ($b - $a === 3 && $sig[$a]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC]) && $sig[$a + 1]->is(T_DOUBLE_COLON) && $sig[$a + 2]->text === 'ENABLE'))) {
                $target = $this->resolveClass($sig[$a]->text, $info, $class);
                if ($target === null) {
                    continue;
                }
                $key = $target . '::ENABLE';
                //Como ModuleSwitches: la `const ENABLE` que copia un define tal cual se nombra por el define.
                $file = $this->classFile($target);
                $range = $file !== null ? $this->constantRange($file, $target, 'ENABLE') : null;
                if ($byMethod) {
                    if ($range === null) {
                        continue;
                    }
                    $value = $this->classConstant($target, 'ENABLE', 0, $sig[$a]->text . '::enabled()');
                }
                $copied = $file !== null && $range !== null && $range[1] - $range[0] === 1 ? $this->analyze($file)['sig'][$range[0]] : null;
                if ($copied !== null && $copied->is(T_STRING) && preg_match(ModuleSwitches::DEFINE_PATTERN, $copied->text) === 1) {
                    $key = $copied->text;
                }
            }
            if ($key === null) {
                continue;
            }
            $value = $value ?? $this->evaluate($rel, $a, $b, $class);
            $found[] = ['constant' => $key, 'enabled' => $value['ok'] && is_bool($value['value']) ? $value['value'] : null, 'at' => $rel . ':' . $line];
        }
        return $found;
    }

    /**
     * Si una entrada depende de un interruptor que está apagado (no se carga).
     *
     * @param array<string,mixed> $entry
     * @return bool
     */
    public static function switchedOff(array $entry): bool
    {
        foreach ((array) ($entry['switches'] ?? []) as $switch) {
            if (is_array($switch) && ($switch['enabled'] ?? null) === false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Los inyectores con un interruptor apagado, con cuántas entradas dejan sin cargar.
     *
     * @return array<int,array{injector:string,constant:string,at:string,entries:int}>
     */
    private function switchedOffInjectors(): array
    {
        $found = [];
        foreach ($this->injectors as $injector) {
            foreach ((array) ($injector['switches'] ?? []) as $switch) {
                if (($switch['enabled'] ?? null) === false) {
                    $found[] = ['injector' => (string) $injector['at'], 'constant' => (string) $switch['constant'], 'at' => (string) $switch['at'], 'entries' => (int) $injector['entries']];
                    break;
                }
            }
        }
        return $found;
    }

    //──── Carga de los diccionarios ────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $injector
     * @return array<string,mixed>
     */
    private function loadInjector(array $injector): array
    {
        if ($injector['directory'] === null || !$injector['directoryExists'] || ($injector['method'] === 'injectGroup' && $injector['group'] === null)) {
            return $injector;
        }
        $id = count($this->entries) . ':' . $injector['at'];
        $before = count($this->entries);
        $dir = $injector['directory'];
        foreach ($injector['langs'] as $lang) {
            $file = "{$dir}/{$lang}.php";
            if (!is_file($this->absolute($file))) {
                continue;
            }
            $parsed = $this->parseDictionary($file);
            $injector['files'][] = $file;
            if ($parsed === null) {
                continue;
            }
            if ($injector['method'] === 'inject') {
                foreach ($parsed['items'] as $group => $node) {
                    if ($node['kind'] !== 'array') {
                        $this->skipped[] = ['file' => $file, 'line' => $node['line'], 'path' => [(string) $group], 'reason' => 'un grupo que no es arreglo: inject() lo salta'];
                        continue;
                    }
                    $this->addItems($file, $lang, (string) $group, $node['items'], $injector, $id, false);
                }
            } else {
                $this->addItems($file, $lang, (string) $injector['group'], $parsed['items'], $injector, $id, false);
            }
        }
        $filesDir = $this->absolute("{$dir}/files");
        if (is_dir($filesDir)) {
            if ($injector['method'] === 'inject') {
                foreach (self::scan($filesDir) as $name) {
                    $path = "{$filesDir}/{$name}";
                    if (is_dir($path) && !is_link($path)) {
                        foreach (self::scan($path) as $file) {
                            $this->addHtml("{$dir}/files/{$name}/{$file}", $file, $name, $injector, $id);
                        }
                    }
                }
            } else {
                foreach (self::scan($filesDir) as $file) {
                    $path = "{$filesDir}/{$file}";
                    if (!is_dir($path) || is_link($path)) {
                        $this->addHtml("{$dir}/files/{$file}", $file, (string) $injector['group'], $injector, $id);
                    }
                }
            }
        }
        $injector['entries'] = count($this->entries) - $before;
        return $injector;
    }

    /**
     * @param string $file
     * @param string $lang
     * @param string $group
     * @param array<int|string,array<string,mixed>> $items
     * @param array<string,mixed> $injector
     * @param string $id
     * @param bool $onlyStrings
     * @return void
     */
    private function addItems(string $file, string $lang, string $group, array $items, array $injector, string $id, bool $onlyStrings): void
    {
        foreach ($items as $key => $node) {
            if ($node['kind'] !== 'scalar' || ($onlyStrings && $node['type'] !== 'string')) {
                $this->skipped[] = ['file' => $file, 'line' => $node['line'], 'path' => [$group, (string) $key], 'reason' => $onlyStrings ? 'no es texto: ProjectTranslations::load() solo toma cadenas' : 'valor no escalar: el inyector lo salta'];
                continue;
            }
            $this->addEntry($lang, $group, (string) $key, (string) $node['value'], $injector['source'], $injector['step'], $file, $node['line'], $injector['at'], $id, (array) ($injector['switches'] ?? []));
        }
    }

    /**
     * Un .html de files/ como lo lee LangInjector: el sufijo -<idioma> si es uno de los suyos; si no, 'default'.
     *
     * @param string $rel
     * @param string $filename
     * @param string $group
     * @param array<string,mixed> $injector
     * @param string $id
     * @return void
     */
    private function addHtml(string $rel, string $filename, string $group, array $injector, string $id): void
    {
        if (!str_contains(mb_strtolower($filename), '.html')) {
            return;
        }
        $key = (string) preg_replace('|^(.*)\.html$|i', '$1', $filename);
        $lang = mb_strtolower((string) preg_replace('|^.*\-(.*)\.html$|i', '$1', $filename));
        if (in_array($lang, $injector['langs'], true)) {
            $key = (string) preg_replace("|^(.*)\-{$lang}$|i", '$1', $key);
        } else {
            $lang = 'default';
        }
        $this->read[$rel] = true;
        $this->addEntry($lang, $group, $key, (string) @file_get_contents($this->absolute($rel)), $injector['source'], $injector['step'], $rel, 1, $injector['at'], $id, (array) ($injector['switches'] ?? []));
    }

    /**
     * @param string $lang
     * @param string $group
     * @param string $key
     * @param string $value
     * @param string $source
     * @param string|null $step
     * @param string $file
     * @param int $line
     * @param string|null $injector
     * @param string $injectorId
     * @param array<int,array{constant:string,enabled:?bool,at:string}> $switches
     * @return void
     */
    private function addEntry(string $lang, string $group, string $key, string $value, string $source, ?string $step, string $file, int $line, ?string $injector, string $injectorId, array $switches = []): void
    {
        $this->entries[] = [
            'lang' => $lang,
            'group' => $group,
            'key' => $key,
            'value' => $value,
            'source' => $source,
            'step' => $step,
            'file' => $file,
            'line' => $line,
            'injector' => $injector,
            'seq' => $this->sequence++,
            'switches' => $switches,
            'injectorId' => $injectorId,
        ];
    }

    /**
     * Lee un diccionario por tokens: el arreglo del último `return` de primer nivel, o el de la última asignación de la
     * variable que devuelve.
     *
     * @param string $rel
     * @return array{items:array<int|string,array<string,mixed>>}|null
     */
    private function parseDictionary(string $rel): ?array
    {
        if (array_key_exists($rel, $this->parsedFiles)) {
            return $this->parsedFiles[$rel];
        }
        $this->parsedFiles[$rel] = null;
        $this->read[$rel] = true;
        $info = $this->analyze($rel);
        $sig = $info['sig'];
        $count = count($sig);
        $return = null;
        $depth = 0;
        for ($i = 0; $i < $count; $i++) {
            $text = $sig[$i]->text;
            if (in_array($text, ['{', '(', '['], true) || $sig[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, ['}', ')', ']'], true)) {
                $depth--;
            } elseif ($depth === 0 && $sig[$i]->is(T_RETURN)) {
                $return = $i;
            }
        }
        if ($return === null) {
            $this->notSeen[] = ['file' => $rel, 'line' => 0, 'reason' => 'el diccionario no tiene return de primer nivel'];
            return null;
        }
        $start = $return + 1;
        if ($sig[$start]->is(T_VARIABLE) && ($sig[$start + 1] ?? null)?->text === ';') {
            $variable = $sig[$start]->text;
            $assigned = null;
            for ($i = 0; $i < $return; $i++) {
                if ($sig[$i]->is(T_VARIABLE) && $sig[$i]->text === $variable) {
                    if (($sig[$i + 1] ?? null)?->text === '=') {
                        $assigned = $i + 2;
                    } else {
                        $this->notSeen[] = ['file' => $rel, 'line' => $sig[$i]->line, 'reason' => "{$variable} se usa o se modifica fuera de su asignación: se toma solo el arreglo asignado"];
                    }
                }
            }
            if ($assigned === null) {
                $this->notSeen[] = ['file' => $rel, 'line' => $sig[$start]->line, 'reason' => "devuelve {$variable} sin asignación por tokens"];
                return null;
            }
            $start = $assigned;
        }
        $parsed = $this->parseValue($rel, $sig, $start, []);
        if ($parsed['node']['kind'] !== 'array') {
            $this->notSeen[] = ['file' => $rel, 'line' => $sig[$start]->line, 'reason' => 'el diccionario no devuelve un arreglo literal: ' . ($parsed['node']['reason'] ?? '')];
            return null;
        }
        $result = ['items' => $parsed['node']['items']];
        $this->parsedFiles[$rel] = $result;
        return $result;
    }

    /**
     * Un valor de diccionario: arreglo literal, cadena, número, booleano o nulo; lo demás, «unresolved».
     *
     * @param string $rel
     * @param \PhpToken[] $sig
     * @param int $start
     * @param string[] $path
     * @return array{node:array<string,mixed>,end:int}
     */
    private function parseValue(string $rel, array $sig, int $start, array $path = []): array
    {
        $first = $sig[$start] ?? null;
        if ($first === null) {
            return ['node' => ['kind' => 'unresolved', 'line' => 0, 'reason' => 'fin del archivo'], 'end' => $start];
        }
        $line = $first->line;
        $open = null;
        if ($first->text === '[') {
            $open = $start;
        } elseif ($first->is(T_ARRAY) && ($sig[$start + 1] ?? null)?->text === '(') {
            $open = $start + 1;
        }
        if ($open !== null) {
            $close = self::closing($sig, $open);
            $items = [];
            $lines = [];
            $next = 0;
            foreach (self::splitTopLevel($sig, $open + 1, $close, ',') as [$from, $to]) {
                $arrow = null;
                $nesting = 0;
                for ($k = $from; $k < $to; $k++) {
                    $s = $sig[$k]->text;
                    if (in_array($s, ['(', '['], true)) {
                        $nesting++;
                    } elseif (in_array($s, [')', ']'], true)) {
                        $nesting--;
                    } elseif ($nesting === 0 && $sig[$k]->is(T_DOUBLE_ARROW)) {
                        $arrow = $k;
                        break;
                    }
                }
                if ($arrow === null) {
                    $key = $next;
                } else {
                    $keyValue = $arrow - $from === 1 ? self::scalarToken($sig[$from]) : null;
                    if ($keyValue === null) {
                        $this->notSeen[] = ['file' => $rel, 'line' => $sig[$from]->line, 'reason' => 'clave que no es un literal: ' . $sig[$from]->text];
                        continue;
                    }
                    $key = $keyValue['value'];
                    if (is_string($key) && preg_match('/^(0|-?[1-9][0-9]*)$/', $key) === 1 && (string) (int) $key === $key) {
                        $key = (int) $key;
                    } elseif (is_bool($key)) {
                        $key = (int) $key;
                    }
                }
                if (is_int($key) && $key >= $next) {
                    $next = $key + 1;
                }
                $valueStart = $arrow === null ? $from : $arrow + 1;
                $child = $this->parseValue($rel, $sig, $valueStart, [...$path, (string) $key]);
                if ($child['node']['kind'] !== 'array' && $child['end'] !== $to) {
                    $child['node'] = ['kind' => 'unresolved', 'line' => $sig[$valueStart]->line, 'reason' => 'expresión que no es un literal'];
                    $this->notSeen[] = ['file' => $rel, 'line' => $sig[$valueStart]->line, 'reason' => 'valor que no es un literal en ' . implode(' › ', [...$path, (string) $key]) . ': no se indexa'];
                }
                if (isset($items[$key])) {
                    $lines[$key][] = $child['node']['line'];
                    unset($items[$key]);
                } else {
                    $lines[$key] = [$child['node']['line']];
                }
                $items[$key] = $child['node'];
            }
            foreach ($lines as $key => $keyLines) {
                if (count($keyLines) > 1) {
                    $this->duplicates[] = ['file' => $rel, 'path' => $path, 'key' => (string) $key, 'lines' => $keyLines, 'winnerLine' => end($keyLines)];
                }
            }
            return ['node' => ['kind' => 'array', 'line' => $line, 'items' => $items], 'end' => $close + 1];
        }
        $scalar = self::scalarToken($first);
        if ($first->text === '-' && isset($sig[$start + 1]) && $sig[$start + 1]->is([T_LNUMBER, T_DNUMBER])) {
            $scalar = self::scalarToken($sig[$start + 1]);
            if ($scalar !== null) {
                $scalar['value'] = -$scalar['value'];
                return ['node' => ['kind' => 'scalar', 'type' => $scalar['type'], 'value' => (string) $scalar['value'], 'line' => $line], 'end' => $start + 2];
            }
        }
        if ($scalar !== null) {
            $kind = $scalar['value'] === null ? 'null' : 'scalar';
            $value = $scalar['value'];
            return ['node' => ['kind' => $kind, 'type' => $scalar['type'], 'value' => $value === null ? null : (is_bool($value) ? ($value ? '1' : '') : (string) $value), 'line' => $line], 'end' => $start + 1];
        }
        return ['node' => ['kind' => 'unresolved', 'line' => $line, 'reason' => 'forma no literal: ' . $first->text], 'end' => $start + 1];
    }

    /**
     * @param \PhpToken $token
     * @return array{type:string,value:mixed}|null
     */
    private static function scalarToken(\PhpToken $token): ?array
    {
        if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
            return ['type' => 'string', 'value' => self::literal($token->text)];
        }
        if ($token->is(T_LNUMBER)) {
            return ['type' => 'int', 'value' => intval($token->text, 0)];
        }
        if ($token->is(T_DNUMBER)) {
            return ['type' => 'float', 'value' => (float) $token->text];
        }
        if ($token->is(T_STRING)) {
            $lower = strtolower($token->text);
            if ($lower === 'true' || $lower === 'false') {
                return ['type' => 'bool', 'value' => $lower === 'true'];
            }
            if ($lower === 'null') {
                return ['type' => 'null', 'value' => null];
            }
        }
        return null;
    }

    /**
     * @return array<int,string> Los archivos de proyecto leídos.
     */
    private function loadProject(): array
    {
        $files = [];
        $directory = $this->absolute(self::PROJECT_DIR);
        if (!is_dir($directory)) {
            return [];
        }
        if (is_link($directory)) {
            $this->notSeen[] = ['file' => self::PROJECT_DIR, 'line' => 0, 'reason' => 'la carpeta es un enlace: ProjectTranslations::load() no la lee'];
            return [];
        }
        $langs = array_values(array_unique([...$this->allowed, 'default']));
        $injector = ['source' => self::SOURCE_PROJECT, 'step' => self::STEP_PROJECT, 'at' => null, 'langs' => $langs];
        foreach ($langs as $lang) {
            $langDirectory = "{$directory}/{$lang}";
            if (!is_dir($langDirectory) || is_link($langDirectory)) {
                continue;
            }
            foreach (self::scan($langDirectory) as $file) {
                $path = "{$langDirectory}/{$file}";
                $rel = self::PROJECT_DIR . "/{$lang}/{$file}";
                if (!str_ends_with($file, '.php') || is_link($path) || !is_file($path)) {
                    continue;
                }
                $files[] = $rel;
                $parsed = $this->parseDictionary($rel);
                if ($parsed !== null) {
                    $this->addItems($rel, $lang, substr($file, 0, -4), $parsed['items'], $injector, 'proyecto', true);
                }
            }
        }
        return $files;
    }

    /**
     * @return void
     */
    private function loadDynamic(): void
    {
        $path = $this->absolute(self::DYNAMIC_FILE);
        if (!is_file($path)) {
            $this->notSeen[] = ['file' => self::DYNAMIC_FILE, 'line' => 0, 'reason' => 'no existe: la dinámica no aporta textos'];
            return;
        }
        $this->read[self::DYNAMIC_FILE] = true;
        $content = (string) file_get_contents($path);
        $json = json_decode($content, true);
        if (!is_array($json) || !is_array($json['data'] ?? null)) {
            $this->notSeen[] = ['file' => self::DYNAMIC_FILE, 'line' => 0, 'reason' => 'JSON ilegible o sin «data»'];
            return;
        }
        foreach ($json['data'] as $lang => $groups) {
            $langOffset = self::offsetOf($content, (string) $lang, 0);
            foreach (is_array($groups) ? $groups : [] as $group => $keys) {
                $groupOffset = self::offsetOf($content, (string) $group, $langOffset);
                foreach (is_array($keys) ? $keys : [] as $key => $value) {
                    $offset = self::offsetOf($content, (string) $key, $groupOffset);
                    if (!is_scalar($value)) {
                        $this->skipped[] = ['file' => self::DYNAMIC_FILE, 'line' => substr_count($content, "\n", 0, $offset) + 1, 'path' => [(string) $lang, (string) $group, (string) $key], 'reason' => 'valor no escalar en el JSON'];
                        continue;
                    }
                    $this->addEntry((string) $lang, (string) $group, (string) $key, is_bool($value) ? ($value ? '1' : '') : (string) $value, self::SOURCE_DYNAMIC, self::STEP_DYNAMIC, self::DYNAMIC_FILE, substr_count($content, "\n", 0, $offset) + 1, null, 'dinamica');
                }
            }
        }
    }

    /**
     * Dónde está la clave JSON `"$key":` desde $from (el desplazamiento de su padre); si no se encuentra, el del padre.
     *
     * @param string $content
     * @param string $key
     * @param int $from
     * @return int
     */
    private static function offsetOf(string $content, string $key, int $from): int
    {
        foreach ([\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES, 0] as $flags) {
            $needle = json_encode($key, $flags) . ':';
            $position = strpos($content, $needle, $from);
            if ($position === false) {
                $position = strpos($content, json_encode($key, $flags) . ' :', $from);
            }
            if ($position !== false) {
                return $position;
            }
        }
        return $from;
    }

    //──── Precedencia ──────────────────────────────────────────────────────────────────

    /**
     * Los idiomas de un inyector: los permitidos y, si $default, también «default».
     *
     * @param bool $default
     * @return string[]
     */
    private function langsWithDefault(bool $default): array
    {
        return $default ? array_values(array_unique([...$this->allowed, 'default'])) : $this->allowed;
    }

    /**
     * Un paso de precedence(), buscado por su texto; si no se encuentra, lo dice en notSeen y deja $verified en false.
     *
     * @param string $file
     * @param string $needle
     * @param bool $verified
     * @return array{at:?string,line:int}
     */
    private function locateStep(string $file, string $needle, bool &$verified): array
    {
        $line = $this->lineOf($file, $needle);
        if ($line === null) {
            $verified = false;
            $this->notSeen[] = ['file' => $file, 'line' => 0, 'reason' => "precedencia: no se encuentra «{$needle}»; el paso puede haber cambiado"];
        }
        return ['at' => $line === null ? null : "{$file}:{$line}", 'line' => $line ?? 0];
    }

    /**
     * El orden de carga leído en el código: cada paso con su archivo:línea, buscado por su texto. Un paso que no se
     * encuentra o un orden que no cuadra deja `verified` en false.
     *
     * @return array<string,mixed>
     */
    private function precedence(): array
    {
        $verified = true;
        $bootstrap = $this->locateStep('app/core/bootstrap.php', 'Config::init();', $verified);
        $base = $this->locateStep(self::CONFIG_FILE, '$this->initAppTranslations();', $verified);
        $baseInject = $this->locateStep(self::CONFIG_FILE, '$langInjector->inject();', $verified);
        $routes = $this->locateStep('index.php', 'require_once basepath("app/config/routes.php");', $verified);
        $final = $this->locateStep('index.php', 'require_once basepath("app/config/final-configurations.php");', $verified);
        $finalLoop = $this->locateStep(self::FINAL_FILE, '$injector->injectGroup($group);', $verified);
        $userTypes = $this->locateStep(self::FINAL_FILE, 'UserTypes::injectTranslations();', $verified);
        $extensions = $this->locateStep(self::FINAL_FILE, "basepath('app/core/extensions')", $verified);
        $project = $this->locateStep(self::DYNAMIC_EXTENSION, 'ProjectTranslations::load();', $verified);
        $projectAdd = $this->locateStep(self::PROJECT_LOADER, 'Config::addLangMessage(', $verified);
        $dynamic = $this->locateStep(self::DYNAMIC_EXTENSION, 'Config::addLangMessage(', $verified);
        $orders = [[$routes, $final], [$finalLoop, $userTypes], [$userTypes, $extensions], [$project, $dynamic]];
        foreach ($orders as [$before, $after]) {
            if ($before['line'] === 0 || $after['line'] === 0 || $before['line'] >= $after['line']) {
                $verified = false;
                $this->notSeen[] = ['file' => (string) ($before['at'] ?? ''), 'line' => 0, 'reason' => 'precedencia: el orden de ' . ($before['at'] ?? '?') . ' y ' . ($after['at'] ?? '?') . ' no es el esperado'];
            }
        }
        //La dinámica tiene que ser la primera extensión (orden de scandir) y la única que añade textos.
        foreach (self::EXTENSION_DIRS as $directory) {
            foreach ($this->phpFiles as $rel) {
                if (dirname($rel) !== $directory || $rel === self::DYNAMIC_EXTENSION) {
                    continue;
                }
                $content = (string) @file_get_contents($this->absolute($rel));
                if (preg_match('/addLangMessage|LangInjector|ProjectTranslations::load|injectLang\s*\(/', $content) === 1) {
                    $this->notSeen[] = ['file' => $rel, 'line' => 0, 'reason' => 'otra extensión añade textos: corre en el orden alfabético de las extensiones (núcleo y después proyecto) y puede pisar la dinámica'];
                }
            }
        }
        $overwrites = $this->overwrites();
        $verified = $verified && $overwrites['value'] === true;
        $i18n = $this->lineOf(self::CONFIG_FILE, 'public static function i18n(');
        $injectGroupLine = $this->lineOf(self::INJECTOR_FILE, 'public function injectGroup(') ?? 0;
        $phpAdd = $this->lineOf(self::INJECTOR_FILE, 'Config::addLangMessage($langName', $injectGroupLine);
        $htmlAdd = $this->lineOf(self::INJECTOR_FILE, 'Config::addLangMessage($belongToLang', $injectGroupLine);
        $exceptions = [];
        foreach ($this->injectors as $injector) {
            if ($injector['step'] === self::STEP_REQUEST) {
                $exceptions[] = [
                    'group' => $injector['group'],
                    'injector' => $injector['at'],
                    'calledFrom' => array_column($injector['calledFrom'], 'at'),
                    'what' => "el grupo «{$injector['group']}» se inyecta al usarse (fuera de routes()): si eso ocurre después del arranque, su diccionario de módulo pisa al de proyecto y a la dinámica para las mismas claves",
                ];
            }
        }
        $steps = [
            ['step' => self::STEP_BASE, 'source' => self::SOURCE_FRAMEWORK, 'what' => 'Config::init() → initAppConfigs() → initAppTranslations(): LangInjector::inject() sobre app/lang (cada <idioma>.php y default.php, agrupados, y files/<grupo>/*.html)', 'at' => [$bootstrap['at'], $base['at'], $baseInject['at']]],
            ['step' => self::STEP_ROUTES, 'source' => self::SOURCE_MODULE, 'what' => 'index.php incluye las rutas; cada routes() llama a su *Lang::injectLang() o a su LangInjector (el orden entre módulos es el de routes.php, que no se indexa)', 'at' => [$routes['at']]],
            ['step' => self::STEP_FINAL, 'source' => self::SOURCE_FRAMEWORK, 'what' => 'final-configurations.php: injectGroup() de las subcarpetas de app/lang, en el orden de su arreglo', 'at' => [$final['at'], $finalLoop['at']]],
            ['step' => self::STEP_USER_TYPES, 'source' => null, 'what' => 'UserTypes::injectTranslations(): las etiquetas y descripciones de config/user-types.php (no se indexan aquí)', 'at' => [$userTypes['at']]],
            ['step' => self::STEP_PROJECT, 'source' => self::SOURCE_PROJECT, 'what' => 'las extensiones de app/core/extensions en orden alfabético; add-dynamic-translations.php llama a ProjectTranslations::load()', 'at' => [$extensions['at'], $project['at'], $projectAdd['at']]],
            ['step' => self::STEP_DYNAMIC, 'source' => self::SOURCE_DYNAMIC, 'what' => 'el mismo archivo, después: los textos de current-translations.json (tras volcar lo pendiente de la base, que aquí no se lee)', 'at' => [$dynamic['at']]],
            ['step' => self::STEP_REQUEST, 'source' => self::SOURCE_MODULE, 'what' => 'un *Lang::injectLang() que se llama fuera de routes(): corre al usarse, después de todo lo anterior', 'at' => array_values(array_unique(array_merge([], ...array_column($exceptions, 'calledFrom'))))],
        ];
        foreach ($steps as $order => $step) {
            $steps[$order] = ['order' => $order + 1, 'rank' => self::STEP_RANK[$step['step']]] + $step;
        }
        return [
            'rule' => 'Config::addLangMessage() sobrescribe: para una misma (idioma, grupo, clave) gana la fuente que se carga la ÚLTIMA. De menos a más: framework (app/lang) → módulos (rutas) → subcarpetas de app/lang (final-configurations) → tipos de usuario → proyecto (project-translations) → dinámica (current-translations.json) → inyectores en petición.',
            'overwrites' => $overwrites,
            'steps' => $steps,
            'verified' => $verified,
            'lookup' => ['at' => $i18n === null ? null : self::CONFIG_FILE . ":{$i18n}", 'what' => '__() busca la clave en el idioma actual, después en «default», y si no está devuelve la clave'],
            'withinInjector' => ['what' => 'en un inyector, cada <idioma>.php en el orden de sus idiomas y después los .html de files/: el .html pisa al .php con la misma clave e idioma', 'at' => array_values(array_filter([$phpAdd === null ? null : self::INJECTOR_FILE . ":{$phpAdd}", $htmlAdd === null ? null : self::INJECTOR_FILE . ":{$htmlAdd}"]))],
            'exceptions' => $exceptions,
            'changeHint' => 'Para cambiar un texto en un proyecto: app/lang/project-translations/<idioma>/<grupo>.php (el grupo es el nombre del archivo). Solo lo pisan la dinámica y un inyector en petición (ver exceptions).',
        ];
    }

    /**
     * Si addLangMessage() asigna sin mirar lo que había: la asignación a `[$messageKey]` y nada que la condicione.
     *
     * @return array{value:?bool,at:?string}
     */
    private function overwrites(): array
    {
        $info = $this->analyze(self::CONFIG_FILE);
        foreach ($info['functions'] as $function) {
            if (strtolower((string) $function['name']) !== 'addlangmessage') {
                continue;
            }
            $sig = $info['sig'];
            $at = null;
            $guarded = false;
            for ($i = $function['start']; $i < $function['end']; $i++) {
                if ($sig[$i]->is(T_VARIABLE) && $sig[$i]->text === '$messageKey' && ($sig[$i + 1] ?? null)?->text === ']' && ($sig[$i + 2] ?? null)?->text === '=') {
                    $at = self::CONFIG_FILE . ':' . $sig[$i]->line;
                }
                if ($sig[$i]->is(T_COALESCE_EQUAL) || ($sig[$i]->text === '$messageKey' && ($sig[$i - 2] ?? null)?->text === 'array_key_exists')) {
                    $guarded = true;
                }
            }
            return ['value' => $at === null ? null : !$guarded, 'at' => $at];
        }
        $this->notSeen[] = ['file' => self::CONFIG_FILE, 'line' => 0, 'reason' => 'no se encuentra addLangMessage()'];
        return ['value' => null, 'at' => null];
    }

    /**
     * @param string $file
     * @param string $needle
     * @param int $after
     * @return int|null
     */
    private function lineOf(string $file, string $needle, int $after = 0): ?int
    {
        $content = @file_get_contents($this->absolute($file));
        if ($content === false) {
            return null;
        }
        foreach (explode("\n", $content) as $index => $line) {
            if ($index + 1 > $after && str_contains($line, $needle)) {
                return $index + 1;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     * @return bool Si $a se carga después que $b.
     */
    private static function beats(array $a, array $b): bool
    {
        $rankA = self::STEP_RANK[$a['step']] ?? 0;
        $rankB = self::STEP_RANK[$b['step']] ?? 0;
        return $rankA !== $rankB ? $rankA > $rankB : ($a['seq'] ?? 0) > ($b['seq'] ?? 0);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function overlaps(): array
    {
        $byKey = [];
        foreach ($this->entries as $entry) {
            $byKey[$entry['lang'] . "\0" . $entry['group'] . "\0" . $entry['key']][] = $entry;
        }
        $overlaps = [];
        foreach ($byKey as $candidates) {
            if (count($candidates) < 2) {
                continue;
            }
            $loaded = array_values(array_filter($candidates, fn(array $entry): bool => $entry['step'] !== null && !self::switchedOff($entry)));
            usort($loaded, fn(array $a, array $b): int => self::beats($a, $b) ? -1 : (self::beats($b, $a) ? 1 : 0));
            $winner = $loaded[0] ?? null;
            $reason = $winner === null ? 'ninguna se carga' : "fase «{$winner['step']}»";
            if ($winner !== null && isset($loaded[1]) && $loaded[1]['step'] === $winner['step'] && in_array($winner['step'], self::UNORDERED_STEPS, true) && $loaded[1]['injectorId'] !== $winner['injectorId']) {
                $reason = "dos inyectores en la fase «{$winner['step']}», sin orden conocido entre sí";
                $winner = null;
            } elseif ($winner !== null && isset($loaded[1]) && $loaded[1]['step'] === $winner['step']) {
                $reason .= ', cargada después en la misma fase';
            }
            $overlaps[] = [
                'lang' => $candidates[0]['lang'],
                'group' => $candidates[0]['group'],
                'key' => $candidates[0]['key'],
                'candidates' => array_map(fn(array $entry): array => ['at' => $entry['file'] . ':' . $entry['line'], 'source' => $entry['source'], 'step' => $entry['step'], 'switches' => array_column($entry['switches'], 'constant')], $candidates),
                'winner' => $winner === null ? null : $winner['file'] . ':' . $winner['line'],
                'reason' => $reason,
            ];
        }
        return $overlaps;
    }

    //──── Universo y cobertura ─────────────────────────────────────────────────────────

    /**
     * Los diccionarios en disco (.php, .html y el JSON de la dinámica en app/lang y en los lang/ de app/classes) y, de
     * los que no se leyeron, el motivo.
     *
     * @return array{0:array<int,array{file:string,reason:string}>,1:int}
     */
    private function universe(): array
    {
        $candidates = [];
        foreach ([self::LANG_DIR, self::CLASSES_DIR] as $base) {
            $absolute = $this->absolute($base);
            if (!is_dir($absolute)) {
                continue;
            }
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                if (!$item instanceof \SplFileInfo || !$item->isFile()) {
                    continue;
                }
                $rel = substr(str_replace('\\', '/', $item->getPathname()), strlen($this->root) + 1);
                $extension = strtolower($item->getExtension());
                if (str_starts_with($rel, self::MISSING_DIR . '/')) {
                    continue;
                }
                if ($base === self::CLASSES_DIR && !str_contains($rel, '/lang/')) {
                    continue;
                }
                if (in_array($extension, ['php', 'html'], true) || ($extension === 'json' && str_starts_with($rel, self::DYNAMIC_DIR . '/'))) {
                    $candidates[$rel] = true;
                }
            }
        }
        $byDirectory = [];
        foreach ($this->injectors as $injector) {
            if ($injector['directory'] !== null) {
                $byDirectory[$injector['directory']][] = $injector;
            }
        }
        $notRead = [];
        foreach (array_keys($candidates) as $rel) {
            if (isset($this->read[$rel])) {
                continue;
            }
            $notRead[] = ['file' => $rel, 'reason' => $this->notReadReason($rel, $byDirectory)];
        }
        foreach (array_keys($this->read) as $rel) {
            $candidates[$rel] = true;
        }
        return [$notRead, count($candidates)];
    }

    /**
     * @param string $rel
     * @param array<string,array<int,array<string,mixed>>> $byDirectory
     * @return string
     */
    private function notReadReason(string $rel, array $byDirectory): string
    {
        if (str_starts_with($rel, self::DYNAMIC_DIR . '/')) {
            return str_ends_with($rel, '.json') ? 'copia fechada que escribe la dinámica: no se carga' : 'carpeta vieja (ADR 0094): un .php aquí ya no se carga';
        }
        $directory = dirname($rel);
        $name = basename($rel);
        if (str_starts_with($rel, self::PROJECT_DIR . '/')) {
            $lang = basename($directory);
            return in_array($lang, $this->allowed, true) || $lang === 'default' ? 'no es un .php regular de primer nivel' : "idioma «{$lang}» fuera de allowed_langs: ProjectTranslations::load() no lo lee";
        }
        if (isset($byDirectory[$directory]) && str_ends_with($name, '.php')) {
            $lang = substr($name, 0, -4);
            if ($lang === 'default') {
                return "el inyector de esta carpeta no pide 'default'";
            }
            return in_array($lang, $this->allowed, true) ? 'el inyector no lo lee' : "idioma «{$lang}» fuera de allowed_langs: el inyector no lo lee";
        }
        if (basename($directory) === 'files' && isset($byDirectory[dirname($directory)])) {
            return 'no es .html';
        }
        if (basename(dirname($directory)) === 'files' && isset($byDirectory[dirname($directory, 2)])) {
            return 'injectGroup() no recorre subcarpetas de files/';
        }
        return 'ningún LangInjector apunta a su carpeta';
    }

    /**
     * @param array<int,string> $projectFiles
     * @return array<string,mixed>
     */
    private function langsSummary(array $projectFiles): array
    {
        $onDisk = [];
        foreach ($this->injectors as $injector) {
            if ($injector['directory'] === null || !is_dir($this->absolute($injector['directory']))) {
                continue;
            }
            foreach (self::scan($this->absolute($injector['directory'])) as $file) {
                if (str_ends_with($file, '.php')) {
                    $onDisk[substr($file, 0, -4)] = true;
                }
            }
        }
        if (is_dir($this->absolute(self::PROJECT_DIR))) {
            foreach (self::scan($this->absolute(self::PROJECT_DIR)) as $lang) {
                if (is_dir($this->absolute(self::PROJECT_DIR . "/{$lang}"))) {
                    $onDisk[$lang] = true;
                }
            }
        }
        foreach ($this->entries as $entry) {
            if ($entry['source'] === self::SOURCE_DYNAMIC) {
                $onDisk[$entry['lang']] = true;
            }
        }
        $dynamic = @json_decode((string) @file_get_contents($this->absolute(self::DYNAMIC_FILE)), true);
        foreach (is_array($dynamic['data'] ?? null) ? array_keys($dynamic['data']) : [] as $lang) {
            $onDisk[(string) $lang] = true;
        }
        $onDisk = array_keys($onDisk);
        sort($onDisk, \SORT_STRING);
        return [
            'allowed' => $this->allowed,
            'allowedAt' => $this->allowedAt,
            'onDisk' => $onDisk,
            'notAllowed' => array_values(array_diff($onDisk, [...$this->allowed, 'default'])),
            'policy' => 'Un <idioma>.php fuera de allowed_langs no lo carga ni LangInjector ni ProjectTranslations: va a notRead con su motivo y no da entradas. La dinámica sí inyecta todo idioma del JSON (add-dynamic-translations.php no filtra): sus entradas salen con su idioma.',
        ];
    }

    /**
     * @param int $read
     * @param int $total
     * @param array<int,string> $projectFiles
     * @return array<string,mixed>
     */
    private function coverage(int $read, int $total, array $projectFiles): array
    {
        $bySource = [self::SOURCE_FRAMEWORK => 0, self::SOURCE_MODULE => 0, self::SOURCE_PROJECT => 0, self::SOURCE_DYNAMIC => 0];
        $byLang = [];
        $bySourceLang = [];
        $filesBySource = [self::SOURCE_FRAMEWORK => [], self::SOURCE_MODULE => [], self::SOURCE_PROJECT => [], self::SOURCE_DYNAMIC => []];
        foreach ($this->entries as $entry) {
            $bySource[$entry['source']]++;
            $byLang[$entry['lang']] = ($byLang[$entry['lang']] ?? 0) + 1;
            $bySourceLang[$entry['source']][$entry['lang']] = ($bySourceLang[$entry['source']][$entry['lang']] ?? 0) + 1;
            $filesBySource[$entry['source']][$entry['file']] = true;
        }
        ksort($byLang);
        $sources = [];
        foreach ($bySource as $source => $count) {
            $files = $source === self::SOURCE_PROJECT ? count($projectFiles) : ($source === self::SOURCE_DYNAMIC ? (isset($this->read[self::DYNAMIC_FILE]) ? 1 : 0) : count($filesBySource[$source]));
            $sources[$source] = [
                'files' => $files,
                'entries' => $count,
                'empty' => $count === 0 ? ($files === 0 ? 'universo vacío: no hay archivos de esta fuente' : 'los archivos no traen textos') : null,
            ];
        }
        $injectors = count($this->injectors);
        $missing = array_values(array_map(fn(array $injector): array => ['at' => $injector['at'], 'directory' => $injector['directory']], array_filter($this->injectors, fn(array $injector): bool => $injector['directory'] !== null && !$injector['directoryExists'])));
        return [
            'files' => ['read' => $read, 'total' => $total],
            'injectors' => ['total' => $injectors, 'directoryMissing' => $missing],
            'bySource' => $bySource,
            'byLang' => $byLang,
            'bySourceLang' => $bySourceLang,
            'sources' => $sources,
        ];
    }

    //──── Utilidades ───────────────────────────────────────────────────────────────────

    /**
     * @param string $rel
     * @return string
     */
    private function absolute(string $rel): string
    {
        return str_starts_with($rel, '/') ? $rel : $this->root . '/' . $rel;
    }

    /**
     * @param string $directory
     * @return string[] Ordenados como scandir(), sin «.» ni «..».
     */
    private static function scan(string $directory): array
    {
        $items = @scandir($directory);
        return array_values(array_filter($items === false ? [] : $items, fn(string $item): bool => $item !== '.' && $item !== '..'));
    }

    /**
     * Quita «.» y «..» de una ruta sin tocar el disco.
     *
     * @param string $path
     * @return string
     */
    private static function normalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $index => $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && ($part !== '' || $index === 0)) {
                $parts[] = $part;
            }
        }
        return rtrim(implode('/', $parts), '/');
    }

    /**
     * @param \PhpToken[] $sig
     * @param int $close
     * @return int El índice de la apertura que empareja con $close (o 0 si no abre).
     */
    private static function opening(array $sig, int $close): int
    {
        $depth = 0;
        for ($i = $close; $i >= 0; $i--) {
            $text = $sig[$i]->text;
            if (in_array($text, [')', ']', '}'], true)) {
                $depth++;
            } elseif (in_array($text, ['(', '[', '{'], true) || $sig[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return 0;
    }

    /**
     * @param \PhpToken[] $sig
     * @param int $open
     * @return int El índice del cierre que empareja con $open (o el último si no cierra).
     */
    private static function closing(array $sig, int $open): int
    {
        $depth = 0;
        $count = count($sig);
        for ($i = $open; $i < $count; $i++) {
            $text = $sig[$i]->text;
            if (in_array($text, ['(', '[', '{'], true) || $sig[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return $count - 1;
    }

    /**
     * @param \PhpToken[] $sig
     * @param int $start
     * @param int $end
     * @param string $separator
     * @return array<int,array{0:int,1:int}>
     */
    private static function splitTopLevel(array $sig, int $start, int $end, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $from = $start;
        for ($i = $start; $i < $end; $i++) {
            $text = $sig[$i]->text;
            if (in_array($text, ['(', '[', '{'], true) || $sig[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && $text === $separator) {
                $parts[] = [$from, $i];
                $from = $i + 1;
            }
        }
        if ($from < $end) {
            $parts[] = [$from, $end];
        }
        return $parts;
    }

    /**
     * El valor de un literal de cadena de PHP sin evaluarlo: comillas simples (solo \\ y \') o dobles (las secuencias de
     * escape de PHP; una interpolación no llega aquí: el tokenizador no la da como literal).
     *
     * @param string $text
     * @return string
     */
    public static function literal(string $text): string
    {
        if ($text !== '' && ($text[0] === 'b' || $text[0] === 'B')) {
            $text = substr($text, 1);
        }
        $quote = $text[0] ?? '';
        $inner = substr($text, 1, -1);
        if ($quote === "'") {
            return (string) preg_replace('/\\\\([\\\\\'])/', '$1', $inner);
        }
        return (string) preg_replace_callback('/\\\\(?:([nrtvef\\\\$"])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\})/', function (array $m): string {
            if (($m[1] ?? '') !== '') {
                return ['n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$', '"' => '"'][$m[1]];
            }
            if (($m[2] ?? '') !== '') {
                return chr(((int) octdec($m[2])) & 255);
            }
            if (($m[3] ?? '') !== '') {
                return chr(((int) hexdec($m[3])) & 255);
            }
            return (string) mb_chr((int) hexdec((string) ($m[4] ?? '0')), 'UTF-8');
        }, $inner);
    }
}
