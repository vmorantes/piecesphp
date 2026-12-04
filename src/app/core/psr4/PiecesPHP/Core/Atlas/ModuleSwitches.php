<?php

/**
 * ModuleSwitches.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * ModuleSwitches - Qué apaga cada módulo en el mapa del código (ADR 0091, R4): de cada interruptor (los `define` de
 * constants.php que acaban en _MODULE, _ENABLE o _ENABLED, más API_REPORTS, y la `const ENABLE` de cada clase *Routes),
 * su origen, los sitios que guarda y las rutas que declara su carpeta. Todo por tokens; solo `registered`, en la
 * aplicación, pregunta a PermissionModel::moduleOfRoute(), que no carga ninguna clase.
 *
 * API:
 *  - __construct(?string $root): la carpeta src/ (con app/ dentro); null es la de la aplicación, y solo entonces se
 *    evalúan los nombres de ruta con Expression y se añaden las rutas registradas (`registered`).
 *  - modules(): clave => {routesClass, declaredAt, origin, enabled, alsoOff, accessors, sites, routes, registered}.
 *    - La clave es el nombre del `define` si la `const ENABLE` lo copia tal cual (o si no hay clase *Routes), y
 *      `Clase::ENABLE` si su origen es un literal o una expresión (`A && B::ENABLE`).
 *    - origin: {kind: define, constant, file, line, value}, {kind: constant, constant, file, line},
 *      {kind: literal, value} o {kind: expression, text, constants, conjunction}.
 *    - enabled: el valor en este árbol si se lee por tokens (literal, o `CRITICAL_CONSTANTS[...]` literal), o null.
 *    - alsoOff: las claves que se apagan con esta (su origen es una conjunción que la incluye, también por cadena).
 *    - accessors: los métodos estáticos que devuelven el interruptor (`enabled()`); llamarlos es leerlo.
 *    - sites: [{file, lines: [desde, hasta], polarity (encendido|apagado: se ejecuta SOLO si), kind (if, else,
 *      return temprano, cortocircuito, ternario, valor, argumento), read: {line, text}, contents: [{kind, line, detail,
 *      via?}]}]. `kind` de un contenido: rutas, menú, tarea programada, escuchador, archivo protegido, tipo de usuario,
 *      registro, traducciones, valor u otro.
 *    - routes: [{name, file, line, from}] los `new Route(` de la carpeta de su clase *Routes (sin las subcarpetas de
 *      otra *Routes con ENABLE; `from` carpeta) y los de sus sitios (`from` sitio); `name` null si no se resuelve.
 *    - registered: las rutas registradas cuya declaración une PermissionModel::moduleOfRoute() con esa clase; null fuera
 *      de la aplicación o sin clase.
 *  - byConstant(string $key): el registro de modules(), o null.
 *  - bySite(): archivo => [sitio + {constant}].
 *  - unseen(): [{file, line, constant, reason}] lecturas que no se saben clasificar.
 *  - unclassifiedCount(): cuántas hay en unseen() (el trinquete).
 *  - genericReads(): [{file, line, text, reason}] las lecturas de la ENABLE de una clase calculada
 *    (`constant("{$clase}::ENABLE")`): leen el interruptor de cualquier módulo; no guardan sitios ni van a unseen().
 *  - subSwitches(): [{class, constant, file, line, origin, copies}] las otras `const ENABLE_*`/`*_ENABLE` de una *Routes
 *    con ENABLE propia (los subinterruptores de APIRoutes): no son módulos y sus lecturas no cuentan, aunque copien un
 *    define de módulo (`copies`). En una *Routes sin ENABLE, la que copia un define es el interruptor con otro nombre.
 *  - stats(): {milliseconds, files, passes, tokenized}: `tokenized`, cuántas veces se tokenizó un archivo (una por archivo
 *    como mucho, aunque haya varias pasadas).
 *
 * Una lectura cuenta si es el `define`, una `Clase::CONSTANTE` que lo copia (o `self::`/`static::` dentro de la clase), o
 * la llamada a un método estático que lo devuelve. Lo demás (una variable que lo guarda, `constant('…')`, un argumento de
 * una llamada que no se conoce) va a unseen() con su motivo.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ModuleSwitches
{
    const CONSTANTS_FILE = 'app/config/constants.php';
    const CRITICAL_FILE = 'app/config/critical-definitions.php';
    const DEFINE_PATTERN = '/(_MODULE|_ENABLE|_ENABLED)$|^API_REPORTS$/';
    const SUB_SWITCH_PATTERN = '/^ENABLE_|_ENABLE$/';
    const ROUTE_CLASS = 'PiecesPHP\\Core\\Route';
    const ROUTE_GROUP_CLASS = 'PiecesPHP\\Core\\RouteGroup';
    const MENU_CLASSES = ['PiecesPHP\\Core\\Menu\\MenuGroup', 'PiecesPHP\\Core\\Menu\\MenuItem', 'PiecesPHP\\Core\\Menu\\MenuItemCollection'];
    const MAX_OTHER = 25;
    const MAX_TEXT = 160;
    const MAX_PASSES = 6;
    const POLARITY_ON = 'encendido';
    const POLARITY_OFF = 'apagado';
    const SECRET_TEXT = '(texto omitido: nombra un secreto)';

    const NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC];

    /**
     * Lo que delimita una expresión por la izquierda o por la derecha (además de los cierres sin pareja).
     */
    const DELIMITER_TEXTS = [';', ',', '?', ':', '=', '{', '}', '[', '(', '@'];

    private string $root;

    private bool $live;

    private bool $built = false;

    private float $milliseconds = 0.0;

    private int $passes = 0;

    private int $tokenized = 0;

    /**
     * @var string[] relativas a $root
     */
    private array $files = [];

    /**
     * @var array<string,array{file:string,line:int,valueText:string,value:?bool}>
     */
    private array $defines = [];

    /**
     * @var array<string,array<int,array{file:string,line:int}>>
     */
    private array $alsoDefinedAt = [];

    /**
     * @var array<string,array{class:string,file:string,line:int,origin:array<string,mixed>,atoms:string[],conjunction:bool}> clase en minúsculas
     */
    private array $routesClasses = [];

    /**
     * @var array<int,array{class:string,constant:string,file:string,line:int,origin:array<string,mixed>,copies:?string}>
     */
    private array $subSwitches = [];

    /**
     * @var array<int,array{class:string,constant:string,file:string,line:int,origin:array<string,mixed>,copies:?string}>
     */
    private array $switchCandidates = [];

    /**
     * @var array<string,string> `clase::NOMBRE` en minúsculas => clave
     */
    private array $constSymbols = [];

    /**
     * @var array<string,array<string,string>> `clase::método` en minúsculas => clave => exact|on
     */
    private array $accessorSymbols = [];

    /**
     * @var array<string,string[]> clave => los métodos que la devuelven
     */
    private array $accessorNames = [];

    /**
     * @var array<string,array<string,mixed>>
     */
    private array $modules = [];

    /**
     * @var array<string,array<int,array<string,mixed>>> clave => sitios
     */
    private array $sites = [];

    /**
     * @var array<int,array{file:string,line:int,constant:string,reason:string}>
     */
    private array $unseen = [];

    /**
     * @var array<int,array{file:string,line:int,text:string,reason:string}>
     */
    private array $genericReads = [];

    /**
     * @var array<int,array{t:string,s:int,e:int,c:list<int>}> el árbol booleano de la expresión que se clasifica
     */
    private array $nodes = [];

    /**
     * @var array<string,string> archivo => la carpeta de la *Routes que la posee (o '')
     */
    private array $ownerCache = [];

    /**
     * @var array<string,string|false> archivo => su código (false si no se lee); se lee una vez por construcción
     */
    private array $codeCache = [];

    /**
     * @var array<string,array{tokens:\PhpToken[],match:array<int,int>,structure:array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>}}> los archivos que
     *      se recorren en cada pasada (analyzeFile) o al buscar rutas: tokenizados una vez
     */
    private array $parsedCache = [];

    /**
     * @param string|null $root La carpeta src/ (con app/ dentro); null, la de la aplicación.
     */
    public function __construct(?string $root = null)
    {
        $this->live = $root === null;
        $this->root = rtrim(str_replace('\\', '/', $root ?? basepath('')), '/');
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public function modules(): array
    {
        $this->build();
        return $this->modules;
    }

    /**
     * @param string $key El nombre del define o `Clase::ENABLE` (con o sin barra inicial).
     * @return array<string,mixed>|null
     */
    public function byConstant(string $key): ?array
    {
        $this->build();
        return $this->modules[ltrim($key, '\\')] ?? null;
    }

    /**
     * @return array<string,array<int,array<string,mixed>>>
     */
    public function bySite(): array
    {
        $this->build();
        $found = [];
        foreach ($this->sites as $key => $sites) {
            foreach ($sites as $site) {
                $found[$site['file']][] = ['constant' => $key] + $site;
            }
        }
        ksort($found);
        return $found;
    }

    /**
     * @return array<int,array{file:string,line:int,constant:string,reason:string}>
     */
    public function unseen(): array
    {
        $this->build();
        return $this->unseen;
    }

    /**
     * @return array<int,array{file:string,line:int,text:string,reason:string}>
     */
    public function genericReads(): array
    {
        $this->build();
        return $this->genericReads;
    }

    /**
     * @return int
     */
    public function unclassifiedCount(): int
    {
        return count($this->unseen());
    }

    /**
     * @return array<int,array{class:string,constant:string,file:string,line:int,origin:array<string,mixed>,copies:?string}>
     */
    public function subSwitches(): array
    {
        $this->build();
        return $this->subSwitches;
    }

    /**
     * @return array{milliseconds:float,files:int,passes:int,tokenized:int}
     */
    public function stats(): array
    {
        $this->build();
        return ['milliseconds' => round($this->milliseconds, 1), 'files' => count($this->files), 'passes' => $this->passes, 'tokenized' => $this->tokenized];
    }

    /**
     * @return void
     */
    private function build(): void
    {
        if ($this->built) {
            return;
        }
        $this->built = true;
        $started = hrtime(true);
        $this->files = $this->phpFiles();
        $this->readDefines();
        foreach ($this->files as $file) {
            $this->readDeclarations($file);
        }
        $this->resolveSymbols();

        //Un método que devuelve el interruptor es otra forma de leerlo: se repite hasta que no salen métodos nuevos.
        $known = -1;
        while ($this->passes < self::MAX_PASSES && $known !== $this->accessorCount()) {
            $known = $this->accessorCount();
            $this->passes++;
            $this->sites = [];
            $this->unseen = [];
            $this->genericReads = [];
            foreach ($this->files as $file) {
                $this->analyzeFile($file);
            }
        }
        $this->assemble();
        //Lo leído solo sirve para construir: se suelta para que un proceso largo (bin/mcp) no lo arrastre.
        $this->codeCache = [];
        $this->parsedCache = [];
        $this->milliseconds = (hrtime(true) - $started) / 1e6;
    }

    /**
     * @return int
     */
    private function accessorCount(): int
    {
        return array_sum(array_map('count', $this->accessorSymbols));
    }

    /**
     * @return string[]
     */
    private function phpFiles(): array
    {
        $paths = [];
        $base = $this->root . '/app';
        if (!is_dir($base)) {
            return [];
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $entry->getPathname());
            //Sin enlaces simbólicos, como AtlasStore: el universo de R4 es el de R1-R3 y no lee fuera de src/app.
            if (!str_ends_with($path, '.php') || $entry->isLink() || array_filter(AtlasStore::APP_EXCLUDED, fn(string $part): bool => str_contains($path, $part)) !== []) {
                continue;
            }
            $paths[] = mb_substr($path, mb_strlen($this->root) + 1);
        }
        sort($paths);
        return $paths;
    }

    /**
     * @param string $file
     * @return string|false
     */
    private function code(string $file): string|false
    {
        if (!array_key_exists($file, $this->codeCache)) {
            $this->codeCache[$file] = @file_get_contents($this->root . '/' . $file);
        }
        return $this->codeCache[$file];
    }

    /**
     * Los tokens, sus parejas y su estructura de un archivo, guardados para las pasadas siguientes.
     *
     * @param string $file
     * @param string $code
     * @return array{tokens:\PhpToken[],match:array<int,int>,structure:array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>}}
     */
    private function parsed(string $file, string $code): array
    {
        if (!isset($this->parsedCache[$file])) {
            $this->tokenized++;
            $tokens = \PhpToken::tokenize($code);
            $match = self::matchMap($tokens);
            $this->parsedCache[$file] = ['tokens' => $tokens, 'match' => $match, 'structure' => self::structure($tokens, $match)];
        }
        return $this->parsedCache[$file];
    }

    /**
     * Los define de constants.php (todos, para resolver orígenes) y el valor literal de cada uno.
     *
     * @return void
     */
    private function readDefines(): void
    {
        $code = $this->code(self::CONSTANTS_FILE);
        if (!is_string($code)) {
            return;
        }
        ['tokens' => $tokens, 'match' => $match] = $this->parsed(self::CONSTANTS_FILE, $code);
        foreach ($this->defineCalls($tokens, $match) as $call) {
            $this->defines[$call['name']] = ['file' => self::CONSTANTS_FILE, 'line' => $call['line'], 'valueText' => $call['valueText'], 'value' => $this->literalValue($call['valueText'])];
        }
    }

    /**
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @return array<int,array{name:string,line:int,valueText:string}>
     */
    private function defineCalls(array $tokens, array $match): array
    {
        $calls = [];
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_STRING) || strtolower($token->text) !== 'define') {
                continue;
            }
            $open = TokenIndex::nextSignificant($tokens, $i);
            $previous = TokenIndex::previousSignificant($tokens, $i);
            if ($open === null || $tokens[$open]->text !== '(' || !isset($match[$open]) || ($previous !== null && $tokens[$previous]->is([T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON]))) {
                continue;
            }
            $arguments = self::splitArguments($tokens, $match, $open);
            if (count($arguments) < 2) {
                continue;
            }
            $name = self::literalString($tokens, $arguments[0][0], $arguments[0][1]);
            if ($name === null) {
                continue;
            }
            $calls[] = ['name' => $name, 'line' => $token->line, 'valueText' => self::text($tokens, $arguments[1][0], $arguments[1][1])];
        }
        return $calls;
    }

    /**
     * true/false literal, o `CRITICAL_CONSTANTS['X']` con su valor literal en critical-definitions.php.
     *
     * @param string $text
     * @return bool|null
     */
    private function literalValue(string $text): ?bool
    {
        $lower = strtolower(trim($text));
        if ($lower === 'true' || $lower === 'false') {
            return $lower === 'true';
        }
        if (preg_match('/^CRITICAL_CONSTANTS\[\'([A-Z0-9_]+)\'\]$/', trim($text), $found) === 1) {
            $code = @file_get_contents($this->root . '/' . self::CRITICAL_FILE);
            if (is_string($code) && preg_match('/\'' . preg_quote($found[1], '/') . '\'\s*=>\s*(true|false)\b/i', $code, $value) === 1) {
                return strtolower($value[1]) === 'true';
            }
        }
        return null;
    }

    /**
     * Las `const` de las clases *Routes (ENABLE y los subinterruptores), las que copian un define de módulo en
     * cualquier clase, y los define de un módulo hechos fuera de constants.php.
     *
     * @param string $file
     * @return void
     */
    private function readDeclarations(string $file): void
    {
        $code = $this->code($file);
        if (!is_string($code) || (!str_contains($code, 'const ') && !str_contains($code, 'define('))) {
            return;
        }
        //Lo único que se guarda de aquí nombra ENABLE o un define de módulo (DEFINE_PATTERN): sin eso, no hay nada.
        if (!str_contains($code, 'ENABLE') && !str_contains($code, '_MODULE') && !str_contains($code, 'API_REPORTS')) {
            return;
        }
        ['tokens' => $tokens, 'match' => $match, 'structure' => $structure] = $this->parsed($file, $code);
        if ($file !== self::CONSTANTS_FILE) {
            foreach ($this->defineCalls($tokens, $match) as $call) {
                if (preg_match(self::DEFINE_PATTERN, $call['name']) === 1) {
                    $this->alsoDefinedAt[$call['name']][] = ['file' => $file, 'line' => $call['line']];
                }
            }
        }
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_CONST)) {
                continue;
            }
            $class = self::classAt($structure['classes'], $i);
            $name = TokenIndex::nextSignificant($tokens, $i);
            $equals = $name !== null ? TokenIndex::nextSignificant($tokens, $name) : null;
            if ($class === null || $name === null || $equals === null || $tokens[$equals]->text !== '=' || !$tokens[$name]->is(T_STRING)) {
                continue;
            }
            $end = self::statementEnd($tokens, $match, $equals + 1);
            $origin = $this->origin($tokens, $match, $equals + 1, $end, $structure, $file);
            $constant = $tokens[$name]->text;
            $isRoutes = str_ends_with($class['name'], 'Routes');
            if ($isRoutes && $constant === 'ENABLE') {
                $this->routesClasses[strtolower($class['name'])] = ['class' => $class['name'], 'file' => $file, 'line' => $tokens[$name]->line, 'origin' => $origin['origin'], 'atoms' => $origin['atoms'], 'conjunction' => $origin['conjunction']];
                continue;
            }
            $copiesDefine = $origin['origin']['kind'] === 'define' && preg_match(self::DEFINE_PATTERN, (string) $origin['origin']['constant']) === 1;
            if ($isRoutes && preg_match(self::SUB_SWITCH_PATTERN, $constant) === 1) {
                $this->switchCandidates[] = ['class' => $class['name'], 'constant' => $class['name'] . '::' . $constant, 'file' => $file, 'line' => $tokens[$name]->line, 'origin' => $origin['origin'], 'copies' => $copiesDefine ? (string) $origin['origin']['constant'] : null];
            } elseif ($copiesDefine) {
                $this->constSymbols[strtolower($class['name']) . '::' . strtolower($constant)] = (string) $origin['origin']['constant'];
            }
        }
    }

    /**
     * Un trozo de una conjunción `A && B::C`: si es un nombre o una constante de clase, va a $atoms; si no, la expresión
     * deja de ser una conjunción de interruptores. Vacía $current.
     *
     * @param int[] $current
     * @param string[] $atoms
     * @param bool $conjunction
     * @param \PhpToken[] $tokens
     * @param array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>} $structure
     * @return void
     */
    private static function flushAtom(array &$current, array &$atoms, bool &$conjunction, array $tokens, array $structure): void
    {
        if (count($current) === 1 && $tokens[$current[0]]->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
            $atoms[] = ltrim($tokens[$current[0]]->text, '\\');
        } elseif (count($current) === 3 && $tokens[$current[1]]->is(T_DOUBLE_COLON) && $tokens[$current[2]]->is(T_STRING)) {
            $class = self::resolveName($tokens[$current[0]]->text, $structure, $current[0]);
            $atoms[] = $class . '::' . $tokens[$current[2]]->text;
        } else {
            $conjunction = false;
        }
        $current = [];
    }

    /**
     * El origen de un valor de `const`: un define, otra constante, un literal o una expresión (con sus átomos).
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $start
     * @param int $end exclusivo
     * @param array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>} $structure
     * @param string $file
     * @return array{origin:array<string,mixed>,atoms:string[],conjunction:bool}
     */
    private function origin(array $tokens, array $match, int $start, int $end, array $structure, string $file): array
    {
        $positions = self::significant($tokens, $start, $end);
        $text = self::text($tokens, $start, $end);
        $atoms = [];
        $conjunction = true;
        $current = [];
        foreach ($positions as $position) {
            if ($tokens[$position]->is([T_BOOLEAN_AND, T_LOGICAL_AND])) {
                self::flushAtom($current, $atoms, $conjunction, $tokens, $structure);
                continue;
            }
            $current[] = $position;
        }
        self::flushAtom($current, $atoms, $conjunction, $tokens, $structure);
        if (count($atoms) === 1 && $conjunction) {
            $atom = $atoms[0];
            $lower = strtolower($atom);
            if ($lower === 'true' || $lower === 'false') {
                return ['origin' => ['kind' => 'literal', 'value' => $lower === 'true'], 'atoms' => [], 'conjunction' => true];
            }
            if (!str_contains($atom, '::')) {
                $define = $this->defines[$atom] ?? null;
                return ['origin' => ['kind' => 'define', 'constant' => $atom, 'file' => $define['file'] ?? null, 'line' => $define['line'] ?? null, 'value' => $define['valueText'] ?? null], 'atoms' => $atoms, 'conjunction' => true];
            }
            return ['origin' => ['kind' => 'constant', 'constant' => $atom, 'file' => $file, 'line' => $tokens[$positions[0]]->line], 'atoms' => $atoms, 'conjunction' => true];
        }
        return ['origin' => ['kind' => 'expression', 'text' => self::safeText($text), 'constants' => $atoms, 'conjunction' => $conjunction], 'atoms' => $atoms, 'conjunction' => $conjunction];
    }

    /**
     * Las claves de cada interruptor: los define de módulo y la `Clase::ENABLE` que no copia un define tal cual.
     *
     * @return void
     */
    private function resolveSymbols(): void
    {
        //En una *Routes con ENABLE propia, las otras ENABLE_* son subinterruptores; sin ella, la que copia un define es el
        //interruptor del módulo con otro nombre (FileManagerRoutes::FILE_MANAGER_ENABLE).
        foreach ($this->switchCandidates as $candidate) {
            if (isset($this->routesClasses[strtolower($candidate['class'])]) || $candidate['copies'] === null) {
                $this->subSwitches[] = $candidate;
                //Si copia un define de módulo, leerla es leer ese define: lo que guarde se apaga con él.
                if ($candidate['copies'] !== null) {
                    $this->constSymbols[strtolower($candidate['constant'])] = $candidate['copies'];
                }
            } else {
                $this->constSymbols[strtolower($candidate['constant'])] = $candidate['copies'];
            }
        }
        foreach ($this->defines as $name => $define) {
            if (preg_match(self::DEFINE_PATTERN, $name) === 1) {
                $this->modules[$name] = [];
            }
        }
        foreach ($this->routesClasses as $lower => $routes) {
            $origin = $routes['origin'];
            if ($origin['kind'] === 'define' && is_string($origin['constant'] ?? null)) {
                $key = $origin['constant'];
            } else {
                $key = $routes['class'] . '::ENABLE';
            }
            $this->modules[$key] ??= [];
            $this->constSymbols[$lower . '::enable'] = $key;
        }
        //`const ENABLE = Otra::ENABLE` es la clave de la otra.
        foreach ($this->routesClasses as $lower => $routes) {
            if ($routes['origin']['kind'] === 'constant') {
                $target = strtolower((string) $routes['origin']['constant']);
                if (isset($this->constSymbols[$target])) {
                    unset($this->modules[$this->constSymbols[$lower . '::enable']]);
                    $this->constSymbols[$lower . '::enable'] = $this->constSymbols[$target];
                }
            }
        }
    }

    /**
     * La clave de un átomo de un origen (define o `Clase::CONSTANTE`), o null.
     *
     * @param string $atom
     * @return string|null
     */
    private function keyOfAtom(string $atom): ?string
    {
        if (!str_contains($atom, '::')) {
            return isset($this->modules[$atom]) ? $atom : null;
        }
        return $this->constSymbols[strtolower($atom)] ?? null;
    }

    /**
     * Las lecturas y los sitios de un archivo.
     *
     * @param string $file
     * @return void
     */
    private function analyzeFile(string $file): void
    {
        $code = $this->code($file);
        if (!is_string($code) || !$this->mentionsSwitch($code)) {
            return;
        }
        ['tokens' => $tokens, 'match' => $match, 'structure' => $structure] = $this->parsed($file, $code);
        $reads = $this->reads($tokens, $match, $structure, $file);
        if ($reads === []) {
            return;
        }
        $context = ['file' => $file, 'tokens' => $tokens, 'match' => $match, 'structure' => $structure, 'reads' => $reads];
        foreach ($reads as $read) {
            foreach ($read['keys'] as $key => $mode) {
                $this->classify($context, $read, $key);
            }
        }
    }

    /**
     * @param string $code
     * @return bool
     */
    private function mentionsSwitch(string $code): bool
    {
        if (str_contains($code, 'ENABLE')) {
            return true;
        }
        foreach (array_keys($this->modules) as $key) {
            if (!str_contains($key, '::') && str_contains($code, $key)) {
                return true;
            }
        }
        $lower = $this->accessorSymbols !== [] ? strtolower($code) : '';
        foreach ($this->accessorSymbols as $symbol => $keys) {
            if (str_contains($lower, (string) mb_substr($symbol, (int) strrpos($symbol, ':') + 1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Las lecturas de un interruptor en un archivo: posición, fin y claves con su modo (exact: es el interruptor; on:
     * verdadero solo si está encendido).
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>} $structure
     * @param string $file
     * @return array<int,array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool}>
     */
    private function reads(array $tokens, array $match, array $structure, string $file): array
    {
        $reads = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!$token->is(self::NAME_TOKENS)) {
                if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                    $this->stringRead($tokens, $i, $file);
                }
                continue;
            }
            $previous = TokenIndex::previousSignificant($tokens, $i);
            $next = TokenIndex::nextSignificant($tokens, $i);
            //`$objeto->constant(…)` o `Clase::constant(…)` es un método, no la función constant().
            if ($token->is(T_STRING) && strtolower($token->text) === 'constant' && $next !== null && $tokens[$next]->text === '(' && isset($match[$next])
                && ($previous === null || !$tokens[$previous]->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION, T_NEW]))) {
                $this->genericRead($tokens, $next, $match[$next], $file);
            }
            if ($previous !== null && $tokens[$previous]->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION, T_CONST, T_NEW, T_USE, T_NAMESPACE, T_CLASS, T_EXTENDS, T_IMPLEMENTS, T_INSTANCEOF])) {
                continue;
            }
            if ($next !== null && $tokens[$next]->is(T_DOUBLE_COLON)) {
                $member = TokenIndex::nextSignificant($tokens, $next);
                if ($member === null || !$tokens[$member]->is(T_STRING)) {
                    continue;
                }
                $class = strtolower(self::resolveName($token->text, $structure, $i));
                $after = TokenIndex::nextSignificant($tokens, $member);
                $isCall = $after !== null && $tokens[$after]->text === '(' && isset($match[$after]);
                $symbol = $class . '::' . strtolower($tokens[$member]->text);
                if ($isCall && isset($this->accessorSymbols[$symbol])) {
                    $end = $match[(int) $after];
                    $reads[] = ['start' => $i, 'end' => $end, 'line' => $tokens[$member]->line, 'text' => self::text($tokens, $i, $end + 1), 'keys' => $this->accessorSymbols[$symbol]];
                } elseif (!$isCall && isset($this->constSymbols[$symbol]) && !$this->insideConst($tokens, $match, $i)) {
                    $reads[] = ['start' => $i, 'end' => $member, 'line' => $tokens[$member]->line, 'text' => self::text($tokens, $i, $member + 1), 'keys' => [$this->constSymbols[$symbol] => 'exact']];
                }
                $i = $member;
                continue;
            }
            $name = ltrim($token->text, '\\');
            if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && isset($this->modules[$name]) && !str_contains($name, '::')
                && ($next === null || $tokens[$next]->text !== '(') && !$this->insideConst($tokens, $match, $i)) {
                $reads[] = ['start' => $i, 'end' => $i, 'line' => $token->line, 'text' => $name, 'keys' => [$name => 'exact']];
            }
        }
        foreach ($reads as $position => $read) {
            $reads[$position] += self::comparison($tokens, $read['end']);
        }
        return $reads;
    }

    /**
     * `LECTURA === true`, `=== false`, `!== false`…: dónde acaba la comparación y si niega la lectura.
     *
     * @param \PhpToken[] $tokens
     * @param int $end El último token de la lectura.
     * @return array{compareEnd:?int,compareNegates:bool}
     */
    private static function comparison(array $tokens, int $end): array
    {
        $operator = TokenIndex::nextSignificant($tokens, $end);
        $value = $operator !== null ? TokenIndex::nextSignificant($tokens, $operator) : null;
        if ($operator === null || $value === null || !$tokens[$operator]->is([T_IS_IDENTICAL, T_IS_EQUAL, T_IS_NOT_IDENTICAL, T_IS_NOT_EQUAL])) {
            return ['compareEnd' => null, 'compareNegates' => false];
        }
        $literal = strtolower($tokens[$value]->text);
        if ($literal !== 'true' && $literal !== 'false') {
            return ['compareEnd' => null, 'compareNegates' => false];
        }
        $negated = $tokens[$operator]->is([T_IS_NOT_IDENTICAL, T_IS_NOT_EQUAL]);
        return ['compareEnd' => $value, 'compareNegates' => ($literal === 'false') !== $negated];
    }

    /**
     * `constant('X')` con un define de módulo: una lectura por nombre que no se clasifica.
     *
     * @param \PhpToken[] $tokens
     * @param int $index
     * @param string $file
     * @return void
     */
    private function stringRead(array $tokens, int $index, string $file): void
    {
        $value = mb_substr($tokens[$index]->text, 1, -1);
        if (!isset($this->modules[$value]) || str_contains($value, '::')) {
            return;
        }
        $open = TokenIndex::previousSignificant($tokens, $index);
        $function = $open !== null ? TokenIndex::previousSignificant($tokens, $open) : null;
        $receiver = $function !== null ? TokenIndex::previousSignificant($tokens, $function) : null;
        if ($open !== null && $function !== null && $tokens[$open]->text === '(' && strtolower($tokens[$function]->text) === 'constant'
            && ($receiver === null || !$tokens[$receiver]->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION, T_NEW]))) {
            $this->unseen[] = ['file' => $file, 'line' => $tokens[$index]->line, 'constant' => $value, 'reason' => "constant('{$value}'): una lectura por nombre"];
        }
    }

    /**
     * `constant("{$clase}::ENABLE")` o `constant($clase . '::ENABLE')`: la lectura del interruptor de un módulo cualquiera
     * (no se sabe de cuál), que va a genericReads(), no a unseen(): no guarda nada de un módulo concreto.
     *
     * @param \PhpToken[] $tokens
     * @param int $open
     * @param int $close
     * @param string $file
     * @return void
     */
    private function genericRead(array $tokens, int $open, int $close, string $file): void
    {
        $positions = self::significant($tokens, $open + 1, $close);
        if ($positions === [] || (count($positions) === 1 && $tokens[$positions[0]]->is(T_CONSTANT_ENCAPSED_STRING))) {
            return;
        }
        $text = self::text($tokens, $open + 1, $close);
        if (preg_match('/::ENABLE[\'"]$/', $text) === 1) {
            $this->genericReads[] = ['file' => $file, 'line' => $tokens[$open]->line, 'text' => 'constant(' . self::safeText($text) . ')', 'reason' => 'lee la ENABLE de una clase *Routes calculada: cualquier módulo'];
        }
    }

    /**
     * Si la posición está en una declaración `const` (es un origen, no una lectura).
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $index
     * @return bool
     */
    private function insideConst(array $tokens, array $match, int $index): bool
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $text = $tokens[$i]->text;
            if (isset($match[$i]) && $match[$i] < $i && in_array($text, [')', ']'], true)) {
                $i = $match[$i];
                continue;
            }
            if ($tokens[$i]->is(T_CONST)) {
                return true;
            }
            if (in_array($text, [';', '{', '}'], true) || $tokens[$i]->is([T_OPEN_TAG, T_CLOSE_TAG])) {
                return false;
            }
        }
        return false;
    }

    /**
     * @param array{file:string,line:int,constant:string} $at
     * @param string $reason
     * @return void
     */
    private function addUnseen(array $at, string $reason): void
    {
        $this->unseen[] = $at + ['reason' => $reason];
    }

    /**
     * Clasifica una lectura para una clave: el if que la contiene (y su else, y el resto si el bloque sale), el
     * cortocircuito, el ternario, el valor devuelto o un argumento conocido. Lo demás, a unseen().
     *
     * @param array{file:string,tokens:\PhpToken[],match:array<int,int>,structure:array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>},reads:array<int,array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool}>} $context
     * @param array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool} $read
     * @param string $key
     * @return void
     */
    private function classify(array $context, array $read, string $key): void
    {
        $tokens = $context['tokens'];
        $match = $context['match'];
        [$left, $right] = self::expressionBounds($tokens, $match, $read['start'], $read['end']);
        $tree = $this->parseBoolean($tokens, $match, $left + 1, $right);
        $leftToken = $tokens[$left] ?? null;
        $rightToken = $tokens[$right] ?? null;
        $readInfo = ['line' => $read['line'], 'text' => self::safeText($read['text'])];
        $unseenAt = ['file' => $context['file'], 'line' => $read['line'], 'constant' => $key];

        if ($this->opaque($tree, $context['reads'], $key)) {
            $this->addUnseen($unseenAt, 'el interruptor va dentro de una expresión que no se lee: ' . self::safeText(self::text($tokens, $left + 1, $right)));
            return;
        }
        $onTrue = $this->polarity($tree, $context['reads'], $key, 'T');
        $onFalse = $this->polarity($tree, $context['reads'], $key, 'F');

        //Ternario: el `?` cierra la condición por la derecha.
        if ($rightToken !== null && $rightToken->text === '?') {
            $colon = self::ternaryColon($tokens, $match, $right);
            if ($colon === null) {
                $this->addUnseen($unseenAt, 'ternario corto (?:) o sin dos ramas');
                return;
            }
            $end = self::expressionEnd($tokens, $match, $colon + 1);
            $this->addSite($context, $key, 'ternario', $onTrue, $right + 1, $colon, $readInfo);
            $this->addSite($context, $key, 'ternario', $onFalse, $colon + 1, $end, $readInfo);
            if ($onTrue === null && $onFalse === null) {
                $this->addUnseen($unseenAt, 'la condición del ternario no depende solo del interruptor');
            }
            return;
        }

        $control = $leftToken !== null && $leftToken->text === '(' ? TokenIndex::previousSignificant($tokens, $left) : null;
        if ($control !== null && $tokens[$control]->is([T_IF, T_ELSEIF]) && ($match[$left] ?? null) === $right) {
            $this->classifyIf($context, $key, $right, $onTrue, $onFalse, $readInfo, $unseenAt);
            return;
        }
        if ($control !== null && $tokens[$control]->is([T_WHILE, T_SWITCH, T_MATCH])) {
            $this->addUnseen($unseenAt, 'condición de un ' . strtolower($tokens[$control]->text) . ': no se clasifica');
            return;
        }

        //Lo que devuelve una función: si es verdadero solo encendido, el método es otra forma de leer el interruptor.
        $returned = $leftToken !== null && $leftToken->is(T_RETURN);
        if (!$returned && $leftToken !== null && $leftToken->is(T_COALESCE)) {
            $before = self::expressionBounds($tokens, $match, $left - 1, $left - 1)[0];
            $returned = isset($tokens[$before]) && $tokens[$before]->is(T_RETURN);
        }
        if ($returned && $rightToken !== null && ($rightToken->text === ';' || $rightToken->is(T_CLOSE_TAG))) {
            if ($onTrue !== self::POLARITY_ON) {
                $this->addUnseen($unseenAt, 'devuelve una expresión que no depende solo del interruptor');
                return;
            }
            $function = self::functionAt($context['structure']['functions'], $read['start']);
            $owner = $function === null ? 'el archivo' : (($function['class'] ?? null) !== null ? $function['class'] . '::' . $function['name'] . '()' : ($function['name'] ?? 'una función anónima'));
            $this->addSite($context, $key, 'valor', self::POLARITY_ON, $left, $right + 1, $readInfo, [['kind' => 'valor', 'line' => $read['line'], 'detail' => $owner . ' devuelve el interruptor (verdadero solo si está encendido)', 'symbol' => $function !== null && ($function['class'] ?? null) !== null ? $function['class'] . '::' . $function['name'] : null]]);
            if ($function !== null && ($function['static'] ?? false) && ($function['class'] ?? null) !== null && ($function['name'] ?? null) !== null) {
                $exact = $this->isExact($tree, $context['reads'], $key);
                $symbol = strtolower($function['class'] . '::' . $function['name']);
                if (!isset($this->accessorSymbols[$symbol][$key])) {
                    $this->accessorSymbols[$symbol][$key] = $exact ? 'exact' : 'on';
                    $this->accessorNames[$key][] = $function['class'] . '::' . $function['name'];
                }
            }
            return;
        }

        //Cortocircuito: lo que queda a la derecha de la lectura en una cadena && o ||.
        $root = $this->nodes[$tree];
        if (in_array($root['t'], ['and', 'or'], true)) {
            $children = $root['c'];
            foreach ($children as $position => $child) {
                $data = $this->nodes[$child];
                if ($data['s'] <= $read['start'] && $read['start'] < $data['e']) {
                    if ($position === count($children) - 1 || !$this->isLeaf($child, $context['reads'], $key)) {
                        break;
                    }
                    $polarity = $this->polarity($child, $context['reads'], $key, $root['t'] === 'and' ? 'T' : 'F');
                    if ($polarity === null) {
                        break;
                    }
                    $this->addSite($context, $key, 'cortocircuito', $polarity, $this->nodes[$children[$position + 1]]['s'], $this->nodes[$children[count($children) - 1]]['e'], $readInfo);
                    return;
                }
            }
        }

        $callee = $leftToken !== null && in_array($leftToken->text, ['(', ','], true) ? self::enclosingCallee($tokens, $match, $left) : null;
        if ($callee !== null) {
            $known = $this->knownArgument($tokens, $callee);
            if ($known !== null && $onTrue !== null) {
                $this->addSite($context, $key, 'argumento', $onTrue, $read['start'], $read['end'] + 1, $readInfo, [['kind' => $known[0], 'line' => $read['line'], 'detail' => $known[1]]]);
                return;
            }
            $this->addUnseen($unseenAt, 'argumento de ' . self::safeText($tokens[$callee]->text) . '(): lo que haga depende de quien lo recibe');
            return;
        }
        if ($leftToken !== null && $leftToken->is(T_DOUBLE_ARROW)) {
            $arrayKey = TokenIndex::previousSignificant($tokens, $left);
            $keyText = $arrayKey !== null ? $tokens[$arrayKey]->text : '';
            if ($keyText === "'visible'" && $onTrue !== null) {
                $this->addSite($context, $key, 'argumento', $onTrue, $read['start'], $read['end'] + 1, $readInfo, [['kind' => 'menú', 'line' => $read['line'], 'detail' => "'visible' de una entrada de menú"]]);
                return;
            }
            $this->addUnseen($unseenAt, 'valor de la clave ' . self::safeText($keyText) . ' de un arreglo');
            return;
        }
        if ($leftToken !== null && ($leftToken->text === '=' || $leftToken->is([T_COALESCE_EQUAL, T_AND_EQUAL, T_OR_EQUAL]))) {
            $target = TokenIndex::previousSignificant($tokens, $left);
            $this->addUnseen($unseenAt, 'se guarda en ' . ($target !== null ? self::safeText($tokens[$target]->text) : 'una variable') . ': no se sigue');
            return;
        }
        $this->addUnseen($unseenAt, 'lectura sin condición que la use (' . self::safeText($leftToken !== null ? $leftToken->text : 'inicio') . ' … ' . self::safeText($rightToken !== null ? $rightToken->text : 'fin') . ')');
    }

    /**
     * El if, su else y elseif, y el resto de la función si el bloque sale con return, throw o exit.
     *
     * @param array{file:string,tokens:\PhpToken[],match:array<int,int>,structure:array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>},reads:array<int,array<string,mixed>>} $context
     * @param string $key
     * @param int $close El `)` de la condición.
     * @param string|null $onTrue
     * @param string|null $onFalse
     * @param array{line:int,text:string} $readInfo
     * @param array{file:string,line:int,constant:string} $unseenAt Dónde va lo que no se clasifica.
     * @return void
     */
    private function classifyIf(array $context, string $key, int $close, ?string $onTrue, ?string $onFalse, array $readInfo, array $unseenAt): void
    {
        $tokens = $context['tokens'];
        $match = $context['match'];
        if ($onTrue === null && $onFalse === null) {
            $this->addUnseen($unseenAt, 'la condición no depende solo del interruptor (con || u otra condición lo puede cumplir)');
            return;
        }
        $before = count($this->sites[$key] ?? []);
        $then = self::blockAfter($tokens, $match, $close);
        if ($then === null) {
            $this->addUnseen($unseenAt, 'if sin bloque legible');
            return;
        }
        $this->addSite($context, $key, 'if', $onTrue, $then['start'], $then['end'], $readInfo);
        $next = $then['next'];
        $hasElse = false;
        while ($next !== null && $tokens[$next]->is([T_ELSE, T_ELSEIF])) {
            $hasElse = true;
            if ($tokens[$next]->is(T_ELSEIF)) {
                $open = TokenIndex::nextSignificant($tokens, $next);
                if ($open === null || !isset($match[$open])) {
                    break;
                }
                $block = self::blockAfter($tokens, $match, $match[$open]);
            } else {
                $block = self::blockAfter($tokens, $match, $next);
            }
            if ($block === null) {
                break;
            }
            $this->addSite($context, $key, 'else', $onFalse, $block['start'], $block['end'], $readInfo);
            $next = $block['next'];
        }
        if (!$hasElse && $then['exits']) {
            $function = self::functionAt($context['structure']['functions'], $close);
            $from = $then['after'];
            //Hasta el cierre del bloque que contiene el if: anidado, lo de fuera de ese bloque corre igual.
            $to = self::enclosingBlockClose($tokens, $match, $close) ?? ($function !== null ? (int) $function['close'] : count($tokens));
            if ($from < $to && self::significant($tokens, $from, $to) !== []) {
                $this->addSite($context, $key, 'return temprano', $onFalse, $from, $to, $readInfo);
            }
        }
        if (count($this->sites[$key] ?? []) === $before) {
            $this->addUnseen($unseenAt, 'la condición no hace necesario el interruptor (con || otra la cumple) y no tiene else');
        }
    }

    /**
     * El `}` del bloque más interior que contiene $position, o null si no hay ninguno (nivel superior del archivo).
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $position
     * @return int|null
     */
    private static function enclosingBlockClose(array $tokens, array $match, int $position): ?int
    {
        for ($i = $position - 1; $i >= 0; $i--) {
            if (($tokens[$i]->text === '}' || $tokens[$i]->text === ')' || $tokens[$i]->text === ']') && isset($match[$i]) && $match[$i] < $i) {
                $i = $match[$i];
                continue;
            }
            if (($tokens[$i]->text === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) && isset($match[$i]) && $match[$i] > $position) {
                return $match[$i];
            }
        }
        return null;
    }

    /**
     * El nombre de la función (o el `)` de una llamada encadenada) cuyo argumento empieza tras $left (un `(` o una `,`);
     * null si no es el argumento de una llamada.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $left
     * @return int|null
     */
    private static function enclosingCallee(array $tokens, array $match, int $left): ?int
    {
        for ($i = $left; $i >= 0; $i--) {
            $text = $tokens[$i]->text;
            if ($i < $left && in_array($text, [')', ']'], true) && isset($match[$i])) {
                $i = $match[$i];
                continue;
            }
            if ($text === '(') {
                return self::isGrouping($tokens, $i) ? null : TokenIndex::previousSignificant($tokens, $i);
            }
            if (in_array($text, ['[', ';', '{', '}'], true) || $tokens[$i]->is([T_OPEN_TAG, T_CLOSE_TAG])) {
                return null;
            }
        }
        return null;
    }

    /**
     * Las llamadas que reciben el interruptor y se sabe qué hacen con él.
     *
     * @param \PhpToken[] $tokens
     * @param int $callee El token del nombre de la función o del método.
     * @return array{0:string,1:string}|null
     */
    private function knownArgument(array $tokens, int $callee): ?array
    {
        $name = strtolower($tokens[$callee]->text);
        $previous = TokenIndex::previousSignificant($tokens, $callee);
        $isMethod = $previous !== null && $tokens[$previous]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]);
        if ($isMethod && $name === 'active') {
            return ['rutas', 'RouteGroup::active(): apagado, el grupo no registra sus rutas'];
        }
        if ($tokens[$callee]->text === ')') {
            $open = null;
            for ($i = $callee - 1; $i >= 0 && $open === null; $i--) {
                if ($tokens[$i]->is(T_CONSTANT_ENCAPSED_STRING) && $tokens[$i]->text === "'staticRouteModulesResolver'") {
                    $open = $i;
                }
                if ($tokens[$i]->text === ';' || $tokens[$i]->text === '{') {
                    break;
                }
            }
            if ($open !== null) {
                return ['otro', 'staticRouteModulesResolver: apagado, la URL de los estáticos del módulo es una cadena vacía'];
            }
        }
        return null;
    }

    /**
     * Añade un sitio con su contenido (si la polaridad se conoce y el tramo no está vacío).
     *
     * @param array{file:string,tokens:\PhpToken[],match:array<int,int>,structure:array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>},reads:array<int,array<string,mixed>>} $context
     * @param string $key
     * @param string $kind
     * @param string|null $polarity
     * @param int $start
     * @param int $end exclusivo
     * @param array{line:int,text:string} $readInfo
     * @param array<int,array<string,mixed>>|null $contents
     * @return void
     */
    private function addSite(array $context, string $key, string $kind, ?string $polarity, int $start, int $end, array $readInfo, ?array $contents = null): void
    {
        if ($polarity === null) {
            return;
        }
        $tokens = $context['tokens'];
        $positions = self::significant($tokens, $start, $end);
        if ($positions === []) {
            return;
        }
        $lines = [$tokens[$positions[0]]->line, $tokens[end($positions)]->line];
        foreach ($this->sites[$key] ?? [] as $site) {
            if ($site['file'] === $context['file'] && $site['lines'] === $lines && $site['polarity'] === $polarity && $site['kind'] === $kind) {
                return;
            }
        }
        $this->sites[$key][] = [
            'file' => $context['file'],
            'lines' => $lines,
            'polarity' => $polarity,
            'kind' => $kind,
            'read' => $readInfo,
            'contents' => $contents ?? $this->contents($context, $start, $end, true),
        ];
    }

    /**
     * Lo que hay en un tramo: rutas, menús, tareas, escuchadores, archivos protegidos, tipos de usuario, registros,
     * traducciones y, sentencia a sentencia, lo demás. Sigue una vez las llamadas a `self::`/`static::` de la clase.
     *
     * @param array{file:string,tokens:\PhpToken[],match:array<int,int>,structure:array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>},reads:array<int,array<string,mixed>>} $context
     * @param int $start
     * @param int $end exclusivo
     * @param bool $follow
     * @return array<int,array<string,mixed>>
     */
    private function contents(array $context, int $start, int $end, bool $follow): array
    {
        $tokens = $context['tokens'];
        $match = $context['match'];
        $structure = $context['structure'];
        $items = [];
        $marked = [];
        for ($i = $start; $i < $end; $i++) {
            $token = $tokens[$i];
            $item = null;
            if ($token->is(T_NEW)) {
                $name = TokenIndex::nextSignificant($tokens, $i);
                if ($name !== null && $tokens[$name]->is(self::NAME_TOKENS)) {
                    $class = self::resolveName($tokens[$name]->text, $structure, $name);
                    $open = TokenIndex::nextSignificant($tokens, $name);
                    if ($class === self::ROUTE_CLASS && $open !== null && isset($match[$open])) {
                        $arguments = self::splitArguments($tokens, $match, $open);
                        $routeName = $arguments[2] ?? null;
                        $item = ['kind' => 'rutas', 'line' => $token->line, 'detail' => 'new Route: ' . ($routeName !== null ? self::safeText(self::text($tokens, $routeName[0], $routeName[1])) : 'sin nombre')];
                    } elseif ($class === self::ROUTE_GROUP_CLASS) {
                        $item = ['kind' => 'rutas', 'line' => $token->line, 'detail' => 'new RouteGroup'];
                    } elseif (in_array($class, self::MENU_CLASSES, true)) {
                        $item = ['kind' => 'menú', 'line' => $token->line, 'detail' => 'new ' . self::shortName($class)];
                    }
                }
            } elseif ($token->is(self::NAME_TOKENS)) {
                $item = $this->callItem($context, $i, $follow);
            } elseif ($token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                $method = TokenIndex::nextSignificant($tokens, $i);
                $open = $method !== null ? TokenIndex::nextSignificant($tokens, $method) : null;
                if ($method !== null && $open !== null && $tokens[$open]->text === '(') {
                    $item = match (strtolower($tokens[$method]->text)) {
                        'register' => ['kind' => 'rutas', 'line' => $token->line, 'detail' => '->register() de un grupo de rutas'],
                        'additem' => ['kind' => 'menú', 'line' => $token->line, 'detail' => '->addItem() del menú'],
                        default => null,
                    };
                }
            }
            if ($item === null) {
                continue;
            }
            foreach (isset($item[0]) ? $item : [$item] as $one) {
                $items[] = $one;
            }
            $marked[$i] = true;
        }
        if (!$follow) {
            return $items;
        }
        //Lo demás, por sentencias de primer nivel del tramo.
        $others = [];
        foreach (self::statements($tokens, $match, $start, $end) as [$from, $to]) {
            $hasItem = false;
            foreach (array_keys($marked) as $position) {
                if ($from <= $position && $position < $to) {
                    $hasItem = true;
                    break;
                }
            }
            if (!$hasItem) {
                $positions = self::significant($tokens, $from, $to);
                if ($positions !== [] && !in_array($tokens[$positions[0]]->text, ['}', ';', '{'], true) && !$tokens[$positions[0]]->is([T_CLOSE_TAG, T_OPEN_TAG, T_INLINE_HTML])) {
                    $others[] = ['kind' => 'otro', 'line' => $tokens[$positions[0]]->line, 'detail' => self::safeText(self::text($tokens, $from, $to))];
                }
            }
        }
        $html = array_values(array_filter(range($start, max($start, $end - 1)), fn(int $i): bool => isset($tokens[$i]) && $i < $end && $tokens[$i]->is(T_INLINE_HTML) && trim($tokens[$i]->text) !== ''));
        if ($html !== []) {
            $others[] = ['kind' => 'otro', 'line' => $tokens[$html[0]]->line, 'detail' => 'HTML de la vista (' . count($html) . ' tramo(s))'];
        }
        if (count($others) > self::MAX_OTHER) {
            $rest = count($others) - self::MAX_OTHER;
            $others = array_slice($others, 0, self::MAX_OTHER);
            $others[] = ['kind' => 'otro', 'line' => 0, 'detail' => "… y {$rest} sentencia(s) más"];
        }
        return array_merge($items, $others);
    }

    /**
     * Una llamada estática del tramo, por su clase y su método.
     *
     * @param array{file:string,tokens:\PhpToken[],match:array<int,int>,structure:array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>},reads:array<int,array<string,mixed>>} $context
     * @param int $i
     * @param bool $follow
     * @return array<mixed>|null Un contenido, una lista de contenidos (lo seguido) o null.
     */
    private function callItem(array $context, int $i, bool $follow): ?array
    {
        $tokens = $context['tokens'];
        $match = $context['match'];
        $structure = $context['structure'];
        $token = $tokens[$i];
        $colon = TokenIndex::nextSignificant($tokens, $i);
        if ($colon === null) {
            return null;
        }
        if ($tokens[$colon]->text === '(' && strtolower($token->text) === 'get_sidebar_menu') {
            return ['kind' => 'menú', 'line' => $token->line, 'detail' => 'get_sidebar_menu()'];
        }
        if (!$tokens[$colon]->is(T_DOUBLE_COLON)) {
            return null;
        }
        $method = TokenIndex::nextSignificant($tokens, $colon);
        $open = $method !== null ? TokenIndex::nextSignificant($tokens, $method) : null;
        if ($method === null || $open === null || $tokens[$open]->text !== '(' || !isset($match[$open])) {
            return null;
        }
        $written = strtolower($token->text);
        $class = self::resolveName($token->text, $structure, $i);
        $short = self::shortName($class);
        $name = $tokens[$method]->text;
        $lower = strtolower($name);
        $arguments = self::splitArguments($tokens, $match, $open);
        $firstArgument = $arguments !== [] ? self::safeText(self::text($tokens, $arguments[0][0], $arguments[0][1])) : '';
        $line = $token->line;
        if ($lower === 'routes' || $lower === 'registerroutes' || $lower === 'genericmanageroutes') {
            return ['kind' => 'rutas', 'line' => $line, 'detail' => $short . '::' . $name . '()', 'class' => $class];
        }
        if ($short === 'CronJobTask' && $lower === 'make') {
            return ['kind' => 'tarea programada', 'line' => $line, 'detail' => $firstArgument];
        }
        if ($short === 'ProtectFileMiddleware' && str_starts_with($lower, 'protect')) {
            return ['kind' => 'archivo protegido', 'line' => $line, 'detail' => $name . '(' . $firstArgument . ')'];
        }
        if (($short === 'BaseEventDispatcher' && $lower === 'listen') || preg_match('/^on[A-Z]/', $name) === 1) {
            return ['kind' => 'escuchador', 'line' => $line, 'detail' => $short . '::' . $name . '(' . $firstArgument . ')'];
        }
        if ($short === 'Roles' && str_starts_with($lower, 'registerrole')) {
            return ['kind' => 'tipo de usuario', 'line' => $line, 'detail' => $short . '::' . $name . '()'];
        }
        if ($lower === 'injectlang') {
            return ['kind' => 'traducciones', 'line' => $line, 'detail' => $short . '::' . $name . '()'];
        }
        if (str_ends_with($short, 'Registry') || str_starts_with($lower, 'register')) {
            return ['kind' => 'registro', 'line' => $line, 'detail' => $short . '::' . $name . '(' . $firstArgument . ')'];
        }
        if ($follow && ($written === 'self' || $written === 'static')) {
            $body = self::methodBody($structure, $class, $name);
            if ($body !== null) {
                $followed = $this->contents($context, $body[0], $body[1], false);
                foreach ($followed as $position => $item) {
                    $followed[$position]['via'] = $written . '::' . $name . '()';
                }
                return $followed !== [] ? $followed : null;
            }
        }
        return null;
    }

    /**
     * Junta claves, orígenes, sitios, rutas y lo que se apaga en cadena.
     *
     * @return void
     */
    private function assemble(): void
    {
        $byKeyClasses = [];
        foreach ($this->routesClasses as $lower => $routes) {
            $byKeyClasses[$this->constSymbols[$lower . '::enable']][] = $routes;
        }
        //Lo que se apaga en cadena: una clave cuyo origen es una conjunción se apaga con cada uno de sus átomos.
        $dependsOn = [];
        foreach ($this->routesClasses as $lower => $routes) {
            if ($routes['origin']['kind'] === 'expression' && $routes['conjunction']) {
                $key = $this->constSymbols[$lower . '::enable'];
                foreach ($routes['atoms'] as $atom) {
                    $atomKey = $this->keyOfAtom($atom);
                    if ($atomKey !== null && $atomKey !== $key) {
                        $dependsOn[$atomKey][] = $key;
                    }
                }
            }
        }
        $names = $this->liveRouteNames();
        $declarations = $this->routeDeclarations($names);
        $registered = $this->registeredByClass();
        $modules = [];
        $keys = array_keys($this->modules);
        sort($keys);
        foreach ($keys as $key) {
            $classes = $byKeyClasses[$key] ?? [];
            $routesClass = $classes[0] ?? null;
            $define = $this->defines[$key] ?? null;
            if ($routesClass !== null && ($routesClass['origin']['kind'] !== 'define')) {
                $origin = $routesClass['origin'];
            } else {
                $origin = ['kind' => 'define', 'constant' => $key, 'file' => $define['file'] ?? null, 'line' => $define['line'] ?? null, 'value' => $define !== null ? self::safeText($define['valueText']) : null];
            }
            $routes = [];
            $registeredRoutes = null;
            foreach ($classes as $class) {
                foreach ($declarations[strtolower($class['class'])] ?? [] as $route) {
                    $routes[] = $route;
                }
                if ($registered !== null) {
                    $registeredRoutes = array_merge($registeredRoutes ?? [], $registered[$class['class']] ?? []);
                }
            }
            $seen = array_flip(array_map(fn(array $route): string => $route['file'] . ':' . $route['line'], $routes));
            foreach ($this->sites[$key] ?? [] as $site) {
                foreach ($site['contents'] as $item) {
                    $at = $site['file'] . ':' . $item['line'];
                    if ($item['kind'] === 'rutas' && str_starts_with((string) $item['detail'], 'new Route: ') && !isset($seen[$at]) && !isset($item['via'])) {
                        $seen[$at] = true;
                        $routes[] = ['name' => $names[$at] ?? self::literalText(mb_substr((string) $item['detail'], 11)), 'file' => $site['file'], 'line' => $item['line'], 'from' => 'sitio'];
                    }
                }
            }
            $alsoOff = [];
            $pending = $dependsOn[$key] ?? [];
            while ($pending !== []) {
                $next = array_shift($pending);
                if (!in_array($next, $alsoOff, true)) {
                    $alsoOff[] = $next;
                    $pending = array_merge($pending, $dependsOn[$next] ?? []);
                }
            }
            sort($alsoOff);
            $modules[$key] = [
                'routesClass' => $routesClass['class'] ?? null,
                'declaredAt' => $routesClass !== null ? $routesClass['file'] . ':' . $routesClass['line'] : null,
                'alsoDefinedAt' => array_map(fn(array $at): string => $at['file'] . ':' . $at['line'], $this->alsoDefinedAt[$key] ?? []),
                'origin' => $origin,
                'enabled' => $this->enabledOf($key, $origin, []),
                'alsoOff' => $alsoOff,
                'accessors' => $this->accessorNames[$key] ?? [],
                'sites' => $this->sites[$key] ?? [],
                'routes' => $routes,
                'registered' => $registeredRoutes,
            ];
            if (count($classes) > 1) {
                $modules[$key]['otherRoutesClasses'] = array_map(fn(array $c): string => $c['class'], array_slice($classes, 1));
            }
        }
        $this->modules = $modules;
    }

    /**
     * El valor en este árbol, si se lee por tokens.
     *
     * @param string $key
     * @param array<string,mixed> $origin
     * @param string[] $visiting
     * @return bool|null
     */
    private function enabledOf(string $key, array $origin, array $visiting): ?bool
    {
        if (in_array($key, $visiting, true)) {
            return null;
        }
        $visiting[] = $key;
        if ($origin['kind'] === 'literal') {
            return (bool) $origin['value'];
        }
        if ($origin['kind'] === 'define') {
            return $this->defines[(string) $origin['constant']]['value'] ?? null;
        }
        if ($origin['kind'] === 'expression' && $origin['conjunction']) {
            $all = true;
            foreach ($origin['constants'] as $atom) {
                $atomKey = $this->keyOfAtom($atom);
                $value = null;
                if ($atomKey !== null && !str_contains($atomKey, '::')) {
                    $value = $this->defines[$atomKey]['value'] ?? null;
                } elseif ($atomKey !== null) {
                    $class = $this->routesClasses[strtolower((string) mb_substr($atomKey, 0, -8))] ?? null;
                    $value = $class !== null ? $this->enabledOf($atomKey, $class['origin'], $visiting) : null;
                }
                if ($value === false) {
                    return false;
                }
                $all = $all && $value === true;
            }
            return $all ? true : null;
        }
        return null;
    }

    /**
     * Los `new Route(` de la carpeta de cada clase *Routes (sin las subcarpetas de otra *Routes con ENABLE).
     *
     * @param array<string,string> $names `archivo:línea` => nombre evaluado (liveRouteNames)
     * @return array<string,array<int,array{name:?string,file:string,line:int,from:string}>> clase en minúsculas => rutas
     */
    private function routeDeclarations(array $names): array
    {
        $directories = [];
        foreach ($this->routesClasses as $lower => $routes) {
            $directories[dirname($routes['file'])][] = $lower;
        }
        $found = [];
        foreach ($this->files as $file) {
            $owner = $this->ownerDirectory($file, $directories);
            if ($owner === '') {
                continue;
            }
            $code = $this->code($file);
            if (!is_string($code) || !str_contains($code, 'Route(')) {
                continue;
            }
            ['tokens' => $tokens, 'match' => $match, 'structure' => $structure] = $this->parsed($file, $code);
            foreach ($tokens as $i => $token) {
                if (!$token->is(T_NEW)) {
                    continue;
                }
                $name = TokenIndex::nextSignificant($tokens, $i);
                $open = $name !== null ? TokenIndex::nextSignificant($tokens, $name) : null;
                if ($name === null || $open === null || !isset($match[$open]) || self::resolveName($tokens[$name]->text, $structure, $name) !== self::ROUTE_CLASS) {
                    continue;
                }
                $arguments = self::splitArguments($tokens, $match, $open);
                $routeName = $names[$file . ':' . $token->line] ?? (isset($arguments[2]) ? self::literalString($tokens, $arguments[2][0], $arguments[2][1]) : null);
                foreach ($directories[$owner] as $lower) {
                    $found[$lower][] = ['name' => $routeName, 'file' => $file, 'line' => $token->line, 'from' => 'carpeta'];
                }
            }
        }
        return $found;
    }

    /**
     * La carpeta de la *Routes más cercana subiendo desde el archivo, dentro de app/; '' si no hay.
     *
     * @param string $file
     * @param array<string,string[]> $directories
     * @return string
     */
    private function ownerDirectory(string $file, array $directories): string
    {
        if (isset($this->ownerCache[$file])) {
            return $this->ownerCache[$file];
        }
        $directory = dirname($file);
        while (str_starts_with($directory, 'app/') && $directory !== 'app/classes') {
            if (isset($directories[$directory])) {
                return $this->ownerCache[$file] = $directory;
            }
            $directory = dirname($directory);
        }
        return $this->ownerCache[$file] = '';
    }

    /**
     * En la aplicación, el nombre evaluado de cada `new Route(` (Expression sobre TokenIndex): `archivo:línea` => nombre.
     *
     * @return array<string,string>
     */
    private function liveRouteNames(): array
    {
        if (!$this->live) {
            return [];
        }
        $names = [];
        $index = TokenIndex::get();
        foreach ($index->routes() as $route) {
            $argument = $route['arguments']['name'] ?? null;
            if ($argument === null) {
                continue;
            }
            $value = Expression::evaluate($index, $route['file'], $argument['start'], $argument['end']);
            if ($value['resolved'] && is_string($value['value'])) {
                $names[$route['file'] . ':' . $route['line']] = $value['value'];
            }
        }
        return $names;
    }

    /**
     * En la aplicación arrancada, las rutas registradas de cada clase *Routes según PermissionModel::moduleOfRoute().
     *
     * @return array<string,string[]>|null clase => nombres
     */
    private function registeredByClass(): ?array
    {
        if (!$this->live || !function_exists('get_routes')) {
            return null;
        }
        $registry = get_routes();
        if (!is_array($registry)) {
            return null;
        }
        $found = [];
        foreach (array_keys($registry) as $route) {
            $module = PermissionModel::moduleOfRoute((string) $route);
            if (is_array($module) && is_string($module['class'] ?? null)) {
                $found[$module['class']][] = (string) $route;
            }
        }
        return $found;
    }

    //──── El árbol booleano y su evaluación a tres valores ────

    /**
     * El árbol de una expresión en [$start, $end): or, xor, and, not, atom; cada nodo con su tramo de tokens.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $start
     * @param int $end
     * @return int El nodo raíz en $this->nodes.
     */
    private function parseBoolean(array $tokens, array $match, int $start, int $end): int
    {
        $positions = self::significant($tokens, $start, $end);
        $this->nodes = [];
        return $this->parseLevel($tokens, $match, $positions, 0, 0, count($positions));
    }

    /**
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int[] $positions
     * @param int $level
     * @param int $a
     * @param int $b
     * @return int
     */
    private function parseLevel(array $tokens, array $match, array $positions, int $level, int $a, int $b): int
    {
        if ($a >= $b) {
            return $this->atomNode($positions, $a, $b);
        }
        $operators = [[T_LOGICAL_OR], [T_LOGICAL_XOR], [T_LOGICAL_AND], [T_BOOLEAN_OR], [T_BOOLEAN_AND]];
        $types = ['or', 'xor', 'and', 'or', 'and'];
        if ($level < 5) {
            $parts = [];
            $from = $a;
            for ($k = $a; $k < $b; $k++) {
                $index = $positions[$k];
                if (isset($match[$index]) && $match[$index] > $index) {
                    $closing = $match[$index];
                    while ($k + 1 < $b && $positions[$k + 1] <= $closing) {
                        $k++;
                    }
                    continue;
                }
                if ($tokens[$index]->is($operators[$level])) {
                    $parts[] = [$from, $k];
                    $from = $k + 1;
                }
            }
            if ($parts === []) {
                return $this->parseLevel($tokens, $match, $positions, $level + 1, $a, $b);
            }
            $parts[] = [$from, $b];
            $children = array_values(array_map(fn(array $part): int => $this->parseLevel($tokens, $match, $positions, $level + 1, $part[0], $part[1]), $parts));
            return $this->node($types[$level], $positions[$a], $positions[$b - 1] + 1, $children);
        }
        $first = $tokens[$positions[$a]];
        if ($first->text === '!' || $first->is(T_BOOL_CAST)) {
            $inner = $this->parseLevel($tokens, $match, $positions, 5, $a + 1, $b);
            return $first->text === '!' ? $this->node('not', $positions[$a], $this->nodes[$inner]['e'], [$inner]) : $inner;
        }
        if ($first->text === '(' && ($match[$positions[$a]] ?? null) === $positions[$b - 1]) {
            $previous = TokenIndex::previousSignificant($tokens, $positions[$a]);
            $isCall = $previous !== null && ($tokens[$previous]->is(self::NAME_TOKENS) || $tokens[$previous]->is(T_VARIABLE) || in_array($tokens[$previous]->text, [')', ']'], true));
            if (!$isCall || $a === 0) {
                return $this->parseLevel($tokens, $match, $positions, 0, $a + 1, $b - 1);
            }
        }
        return $this->atomNode($positions, $a, $b);
    }

    /**
     * @param int[] $positions
     * @param int $a
     * @param int $b
     * @return int
     */
    private function atomNode(array $positions, int $a, int $b): int
    {
        return $this->node('atom', $positions[$a] ?? 0, isset($positions[$b - 1]) ? $positions[$b - 1] + 1 : 0, []);
    }

    /**
     * @param string $type
     * @param int $start
     * @param int $end
     * @param list<int> $children
     * @return int
     */
    private function node(string $type, int $start, int $end, array $children): int
    {
        $this->nodes[] = ['t' => $type, 's' => $start, 'e' => $end, 'c' => $children];
        return count($this->nodes) - 1;
    }

    /**
     * Si un átomo es una lectura de la clave (sola, o comparada con true o false): [modo, negada] o null.
     *
     * @param int $node
     * @param array<int,array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool}> $reads
     * @param string $key
     * @return array{0:string,1:bool}|null
     */
    private function leafRead(int $node, array $reads, string $key): ?array
    {
        $data = $this->nodes[$node];
        if ($data['t'] !== 'atom') {
            return null;
        }
        foreach ($reads as $read) {
            if (!isset($read['keys'][$key]) || $read['start'] !== $data['s']) {
                continue;
            }
            if ($read['end'] + 1 === $data['e']) {
                return [$read['keys'][$key], false];
            }
            if ($read['compareEnd'] !== null && $read['compareEnd'] + 1 === $data['e']) {
                return [$read['keys'][$key], $read['compareNegates']];
            }
        }
        return null;
    }

    /**
     * Valor a tres (T, F, U) de un nodo con el interruptor en $state (on|off).
     *
     * @param int $node
     * @param array<int,array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool}> $reads
     * @param string $key
     * @param string $state
     * @return string
     */
    private function evaluate(int $node, array $reads, string $key, string $state): string
    {
        $data = $this->nodes[$node];
        switch ($data['t']) {
            case 'not':
                $inner = $this->evaluate($data['c'][0], $reads, $key, $state);
                return $inner === 'U' ? 'U' : ($inner === 'T' ? 'F' : 'T');
            case 'and':
                $values = array_map(fn(int $child): string => $this->evaluate($child, $reads, $key, $state), $data['c']);
                return in_array('F', $values, true) ? 'F' : (in_array('U', $values, true) ? 'U' : 'T');
            case 'or':
                $values = array_map(fn(int $child): string => $this->evaluate($child, $reads, $key, $state), $data['c']);
                return in_array('T', $values, true) ? 'T' : (in_array('U', $values, true) ? 'U' : 'F');
            case 'atom':
                $leaf = $this->leafRead($node, $reads, $key);
                if ($leaf === null) {
                    return 'U';
                }
                $value = $state === 'off' ? 'F' : ($leaf[0] === 'exact' ? 'T' : 'U');
                if ($leaf[1]) {
                    return $value === 'U' ? 'U' : ($value === 'T' ? 'F' : 'T');
                }
                return $value;
        }
        return 'U';
    }

    /**
     * Si la expresión vale $value, ¿qué estado del interruptor exige? encendido, apagado o null (ninguno).
     *
     * @param int $node
     * @param array<int,array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool}> $reads
     * @param string $key
     * @param string $value T|F
     * @return string|null
     */
    private function polarity(int $node, array $reads, string $key, string $value): ?string
    {
        $opposite = $value === 'T' ? 'F' : 'T';
        if ($this->evaluate($node, $reads, $key, 'off') === $opposite) {
            return self::POLARITY_ON;
        }
        if ($this->evaluate($node, $reads, $key, 'on') === $opposite) {
            return self::POLARITY_OFF;
        }
        return null;
    }

    /**
     * Si alguna lectura de la clave cae dentro de un átomo sin ser el átomo entero.
     *
     * @param int $node
     * @param array<int,array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool}> $reads
     * @param string $key
     * @return bool
     */
    private function opaque(int $node, array $reads, string $key): bool
    {
        $data = $this->nodes[$node];
        if ($data['t'] !== 'atom') {
            foreach ($data['c'] as $child) {
                if ($this->opaque($child, $reads, $key)) {
                    return true;
                }
            }
            return false;
        }
        if ($this->leafRead($node, $reads, $key) !== null) {
            return false;
        }
        foreach ($reads as $read) {
            if (isset($read['keys'][$key]) && $data['s'] <= $read['start'] && $read['start'] < $data['e']) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param int $node
     * @param array<int,array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool}> $reads
     * @param string $key
     * @return bool
     */
    private function isLeaf(int $node, array $reads, string $key): bool
    {
        if ($this->nodes[$node]['t'] === 'not') {
            return $this->isLeaf($this->nodes[$node]['c'][0], $reads, $key);
        }
        return $this->leafRead($node, $reads, $key) !== null;
    }

    /**
     * Si la expresión es la lectura sola, de modo exact (el método devuelve el interruptor tal cual).
     *
     * @param int $node
     * @param array<int,array{start:int,end:int,line:int,text:string,keys:array<string,string>,compareEnd:?int,compareNegates:bool}> $reads
     * @param string $key
     * @return bool
     */
    private function isExact(int $node, array $reads, string $key): bool
    {
        $leaf = $this->leafRead($node, $reads, $key);
        return $leaf !== null && $leaf[0] === 'exact' && !$leaf[1];
    }

    //──── Tokens ────

    /**
     * Las parejas de ( [ { (y `{$`, `${`, `#[`) en los dos sentidos.
     *
     * @param \PhpToken[] $tokens
     * @return array<int,int>
     */
    private static function matchMap(array $tokens): array
    {
        $match = [];
        $stack = [];
        foreach ($tokens as $i => $token) {
            $text = $token->text;
            if ($text === '(' || $text === '[' || $text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $stack[] = $i;
            } elseif (($text === ')' || $text === ']' || $text === '}') && $stack !== []) {
                $open = array_pop($stack);
                $match[$open] = $i;
                $match[$i] = $open;
            }
        }
        return $match;
    }

    /**
     * Espacio de nombres, use, clases y funciones (con su clase, nombre, si es estática y su cuerpo).
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @return array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>,functions:array<int,array<string,mixed>>}
     */
    private static function structure(array $tokens, array $match): array
    {
        $namespace = '';
        $uses = [];
        $classes = [];
        $functions = [];
        $depth = 0;
        foreach ($tokens as $i => $token) {
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            } elseif ($token->is(T_NAMESPACE) && $depth === 0) {
                $next = TokenIndex::nextSignificant($tokens, $i);
                if ($next !== null && $tokens[$next]->is([T_STRING, T_NAME_QUALIFIED])) {
                    $namespace = $tokens[$next]->text;
                }
            } elseif ($token->is(T_USE) && $depth === 0) {
                $previous = TokenIndex::previousSignificant($tokens, $i);
                if ($previous === null || $tokens[$previous]->text !== ')') {
                    TokenIndex::readUseStatement($tokens, $i, $uses);
                }
            } elseif ($token->is([T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM])) {
                $previous = TokenIndex::previousSignificant($tokens, $i);
                $name = TokenIndex::nextSignificant($tokens, $i);
                if (($previous !== null && $tokens[$previous]->is([T_DOUBLE_COLON, T_NEW])) || $name === null || !$tokens[$name]->is(T_STRING)) {
                    continue;
                }
                $parent = null;
                $open = null;
                for ($j = $name + 1; isset($tokens[$j]); $j++) {
                    if ($tokens[$j]->text === '{') {
                        $open = $j;
                        break;
                    }
                    if ($tokens[$j]->is(T_EXTENDS)) {
                        $parentToken = TokenIndex::nextSignificant($tokens, $j);
                        $parent = $parentToken !== null ? TokenIndex::resolveClass($tokens[$parentToken]->text, $namespace, $uses) : null;
                    }
                }
                if ($open !== null && isset($match[$open])) {
                    $classes[] = ['name' => ltrim($namespace . '\\' . $tokens[$name]->text, '\\'), 'start' => $i, 'end' => $match[$open], 'parent' => $parent];
                }
            } elseif ($token->is(T_FUNCTION)) {
                $name = TokenIndex::nextSignificant($tokens, $i);
                if ($name !== null && $tokens[$name]->text === '&') {
                    $name = TokenIndex::nextSignificant($tokens, $name);
                }
                $functionName = $name !== null && $tokens[$name]->is(T_STRING) ? $tokens[$name]->text : null;
                $open = null;
                for ($j = $i + 1; isset($tokens[$j]); $j++) {
                    if ($tokens[$j]->text === '(' && isset($match[$j])) {
                        $j = $match[$j];
                        continue;
                    }
                    if ($tokens[$j]->text === '{' || $tokens[$j]->text === ';') {
                        $open = $tokens[$j]->text === '{' ? $j : null;
                        break;
                    }
                }
                if ($open === null || !isset($match[$open])) {
                    continue;
                }
                $static = false;
                for ($j = $i - 1; $j >= 0; $j--) {
                    if ($tokens[$j]->isIgnorable()) {
                        continue;
                    }
                    if (!$tokens[$j]->is([T_STATIC, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_FINAL, T_ABSTRACT])) {
                        break;
                    }
                    $static = $static || $tokens[$j]->is(T_STATIC);
                }
                $functions[] = ['name' => $functionName, 'start' => $i, 'open' => $open, 'close' => $match[$open], 'static' => $static, 'classIndex' => $i];
            }
        }
        foreach ($functions as $position => $function) {
            $class = $function['name'] !== null ? self::classAt($classes, $function['start']) : null;
            $functions[$position]['class'] = $class['name'] ?? null;
        }
        return ['namespace' => $namespace, 'uses' => $uses, 'classes' => $classes, 'functions' => $functions];
    }

    /**
     * @param array<int,array{name:string,start:int,end:int,parent:?string}> $classes
     * @param int $index
     * @return array{name:string,start:int,end:int,parent:?string}|null
     */
    private static function classAt(array $classes, int $index): ?array
    {
        $found = null;
        foreach ($classes as $class) {
            if ($class['start'] <= $index && $index <= $class['end']) {
                $found = $class;
            }
        }
        return $found;
    }

    /**
     * La función (o closure) más interna cuyo cuerpo contiene la posición.
     *
     * @param array<int,array<string,mixed>> $functions
     * @param int $index
     * @return array<string,mixed>|null
     */
    private static function functionAt(array $functions, int $index): ?array
    {
        $found = null;
        foreach ($functions as $function) {
            if ($function['open'] < $index && $index < $function['close'] && ($found === null || $function['open'] > $found['open'])) {
                $found = $function;
            }
        }
        return $found;
    }

    /**
     * El cuerpo [abre+1, cierra) de un método de una clase del archivo.
     *
     * @param array{functions:array<int,array<string,mixed>>} $structure
     * @param string $class
     * @param string $method
     * @return array{0:int,1:int}|null
     */
    private static function methodBody(array $structure, string $class, string $method): ?array
    {
        foreach ($structure['functions'] as $function) {
            if (($function['class'] ?? null) === $class && strtolower((string) $function['name']) === strtolower($method)) {
                return [(int) $function['open'] + 1, (int) $function['close']];
            }
        }
        return null;
    }

    /**
     * Resuelve un nombre de clase en su sitio: self, static y parent por la clase que lo contiene.
     *
     * @param string $name
     * @param array{namespace:string,uses:array<string,string>,classes:array<int,array{name:string,start:int,end:int,parent:?string}>} $structure
     * @param int $index
     * @return string
     */
    private static function resolveName(string $name, array $structure, int $index): string
    {
        $lower = strtolower($name);
        if ($lower === 'self' || $lower === 'static' || $lower === 'parent') {
            $class = self::classAt($structure['classes'], $index);
            if ($class === null) {
                return $name;
            }
            return $lower === 'parent' ? (string) ($class['parent'] ?? $name) : $class['name'];
        }
        return TokenIndex::resolveClass($name, $structure['namespace'], $structure['uses']);
    }

    /**
     * Los límites de la expresión que contiene [$start, $end]: [delimitador izquierdo, delimitador derecho]. Atraviesa
     * los paréntesis de agrupación; se para en el de una llamada o de una estructura de control.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $start
     * @param int $end
     * @return array{0:int,1:int}
     */
    private static function expressionBounds(array $tokens, array $match, int $start, int $end): array
    {
        $count = count($tokens);
        while (true) {
            $left = $start - 1;
            while ($left >= 0) {
                $token = $tokens[$left];
                if ($token->isIgnorable()) {
                    $left--;
                    continue;
                }
                if (in_array($token->text, [')', ']'], true) && isset($match[$left])) {
                    $left = $match[$left] - 1;
                    continue;
                }
                if (self::isDelimiter($token)) {
                    break;
                }
                $left--;
            }
            $right = $end + 1;
            while ($right < $count) {
                $token = $tokens[$right];
                if ($token->isIgnorable()) {
                    $right++;
                    continue;
                }
                if (in_array($token->text, ['(', '['], true) && isset($match[$right]) && $match[$right] > $right) {
                    $right = $match[$right] + 1;
                    continue;
                }
                if (self::isDelimiter($token) || in_array($token->text, [')', ']'], true)) {
                    break;
                }
                $right++;
            }
            //Un paréntesis que agrupa SOLO esta expresión se atraviesa; si dentro hay un ternario o una coma, no.
            if ($left >= 0 && $tokens[$left]->text === '(' && ($match[$left] ?? null) === $right && self::isGrouping($tokens, $left)) {
                $start = $left;
                $end = $right;
                continue;
            }
            return [$left, $right];
        }
    }

    /**
     * @param \PhpToken $token
     * @return bool
     */
    private static function isDelimiter(\PhpToken $token): bool
    {
        return in_array($token->text, self::DELIMITER_TEXTS, true) || $token->is([
            T_RETURN, T_ECHO, T_PRINT, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_ELLIPSIS, T_YIELD, T_THROW, T_CASE,
            T_DOUBLE_ARROW, T_COALESCE, T_COALESCE_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_CONCAT_EQUAL, T_AND_EQUAL, T_OR_EQUAL,
            T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_AS, T_INLINE_HTML,
        ]);
    }

    /**
     * Si un `(` agrupa (no es de una llamada ni de una estructura de control).
     *
     * @param \PhpToken[] $tokens
     * @param int $open
     * @return bool
     */
    private static function isGrouping(array $tokens, int $open): bool
    {
        $previous = TokenIndex::previousSignificant($tokens, $open);
        if ($previous === null) {
            return true;
        }
        $token = $tokens[$previous];
        if ($token->is(self::NAME_TOKENS) || $token->is([T_VARIABLE, T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_MATCH, T_ISSET, T_EMPTY, T_ARRAY, T_LIST, T_FUNCTION, T_FN, T_USE, T_NEW, T_EXIT, T_EVAL, T_UNSET, T_CATCH, T_DECLARE])) {
            return false;
        }
        return !in_array($token->text, [')', ']', '}'], true);
    }

    /**
     * El `:` de un ternario cuyo `?` está en $question; null si es corto (`?:`) o no se encuentra.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $question
     * @return int|null
     */
    private static function ternaryColon(array $tokens, array $match, int $question): ?int
    {
        $next = TokenIndex::nextSignificant($tokens, $question);
        if ($next === null || $tokens[$next]->text === ':') {
            return null;
        }
        $nested = 0;
        $count = count($tokens);
        for ($i = $question + 1; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if (in_array($text, ['(', '[', '{'], true) && isset($match[$i]) && $match[$i] > $i) {
                $i = $match[$i];
                continue;
            }
            if ($text === '?') {
                $nested++;
            } elseif ($text === ':') {
                if ($nested === 0) {
                    return $i;
                }
                $nested--;
            } elseif ($text === ';' || $text === ',' || $text === ')' || $text === ']' || $text === '}') {
                return null;
            }
        }
        return null;
    }

    /**
     * El final (exclusivo) de una expresión que empieza en $start: el primer `;`, `,` o cierre sin pareja.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $start
     * @return int
     */
    private static function expressionEnd(array $tokens, array $match, int $start): int
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if (in_array($text, ['(', '[', '{'], true) && isset($match[$i]) && $match[$i] > $i) {
                $i = $match[$i];
                continue;
            }
            if (in_array($text, [';', ',', ')', ']', '}'], true) || $tokens[$i]->is(T_CLOSE_TAG)) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * El final (exclusivo) de la sentencia que empieza en $start: su `;` de primer nivel.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $start
     * @return int
     */
    private static function statementEnd(array $tokens, array $match, int $start): int
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            if (in_array($tokens[$i]->text, ['(', '[', '{'], true) && isset($match[$i]) && $match[$i] > $i) {
                $i = $match[$i];
                continue;
            }
            if ($tokens[$i]->text === ';' || $tokens[$i]->is(T_CLOSE_TAG)) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * El bloque tras el `)` de un if/elseif o tras un `else`: con llaves, con `:` (hasta else/elseif/endif) o una
     * sentencia. start/end es el contenido; next, el token que sigue (else, elseif o endif); after, lo primero después
     * de todo el if; exits, si su última sentencia es return, throw o exit.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $after
     * @return array{start:int,end:int,next:?int,after:int,exits:bool}|null
     */
    private static function blockAfter(array $tokens, array $match, int $after): ?array
    {
        $first = TokenIndex::nextSignificant($tokens, $after);
        if ($first === null) {
            return null;
        }
        $count = count($tokens);
        if ($tokens[$first]->text === '{' && isset($match[$first])) {
            $close = $match[$first];
            $next = TokenIndex::nextSignificant($tokens, $close);
            return ['start' => $first + 1, 'end' => $close, 'next' => $next, 'after' => $close + 1, 'exits' => self::lastStatementExits($tokens, $match, $first + 1, $close)];
        }
        if ($tokens[$first]->text === ':') {
            $nested = 0;
            for ($i = $first + 1; $i < $count; $i++) {
                $token = $tokens[$i];
                if ($token->text === '{' && isset($match[$i])) {
                    $i = $match[$i];
                    continue;
                }
                if ($token->is(T_IF)) {
                    $open = TokenIndex::nextSignificant($tokens, $i);
                    $colon = $open !== null && isset($match[$open]) ? TokenIndex::nextSignificant($tokens, $match[$open]) : null;
                    if ($colon !== null && $tokens[$colon]->text === ':') {
                        $nested++;
                    }
                    continue;
                }
                if ($token->is(T_ENDIF)) {
                    if ($nested === 0) {
                        $end = self::statementEnd($tokens, $match, $i);
                        return ['start' => $first + 1, 'end' => $i, 'next' => $i, 'after' => min($end + 1, $count), 'exits' => self::lastStatementExits($tokens, $match, $first + 1, $i)];
                    }
                    $nested--;
                    continue;
                }
                if ($nested === 0 && $token->is([T_ELSE, T_ELSEIF])) {
                    return ['start' => $first + 1, 'end' => $i, 'next' => $i, 'after' => $i, 'exits' => false];
                }
            }
            return null;
        }
        $end = $first;
        for ($i = $first; $i < $count; $i++) {
            if (in_array($tokens[$i]->text, ['(', '['], true) && isset($match[$i])) {
                $i = $match[$i];
                continue;
            }
            if ($tokens[$i]->text === '{' && isset($match[$i])) {
                $end = $match[$i] + 1;
                break;
            }
            if ($tokens[$i]->text === ';' || $tokens[$i]->is(T_CLOSE_TAG)) {
                $end = $i + 1;
                break;
            }
        }
        $next = TokenIndex::nextSignificant($tokens, $end - 1);
        return ['start' => $first, 'end' => $end, 'next' => $next, 'after' => $end, 'exits' => $tokens[$first]->is([T_RETURN, T_THROW, T_EXIT])];
    }

    /**
     * Si la última sentencia de primer nivel de [$start, $end) es return, throw o exit.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $start
     * @param int $end
     * @return bool
     */
    private static function lastStatementExits(array $tokens, array $match, int $start, int $end): bool
    {
        $statements = self::statements($tokens, $match, $start, $end);
        $last = end($statements);
        if ($last === false) {
            return false;
        }
        $positions = self::significant($tokens, $last[0], $last[1]);
        return $positions !== [] && $tokens[$positions[0]]->is([T_RETURN, T_THROW, T_EXIT]);
    }

    /**
     * Las sentencias de primer nivel de [$start, $end): cortes en `;` y tras un bloque `{…}` cerrado.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $start
     * @param int $end
     * @return array<int,array{0:int,1:int}>
     */
    private static function statements(array $tokens, array $match, int $start, int $end): array
    {
        $statements = [];
        $from = $start;
        for ($i = $start; $i < $end; $i++) {
            $text = $tokens[$i]->text;
            if (in_array($text, ['(', '['], true) && isset($match[$i]) && $match[$i] > $i) {
                $i = min($match[$i], $end - 1);
                continue;
            }
            if ($text === '{' && isset($match[$i]) && $match[$i] > $i) {
                $i = min($match[$i], $end - 1);
                $next = TokenIndex::nextSignificant($tokens, $i);
                $continues = $next !== null && $next < $end && ($tokens[$next]->is([T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY]) || in_array($tokens[$next]->text, [')', ',', ';', '->', '('], true) || $tokens[$next]->is(T_OBJECT_OPERATOR));
                if (!$continues) {
                    $statements[] = [$from, $i + 1];
                    $from = $i + 1;
                }
                continue;
            }
            if ($text === ';' || $tokens[$i]->is(T_CLOSE_TAG)) {
                $statements[] = [$from, $i + 1];
                $from = $i + 1;
            }
        }
        if (self::significant($tokens, $from, $end) !== []) {
            $statements[] = [$from, $end];
        }
        return array_values(array_filter($statements, fn(array $s): bool => self::significant($tokens, $s[0], $s[1]) !== []));
    }

    /**
     * Los argumentos de una llamada: [inicio, fin) de cada uno, sin el `nombre:` de un argumento con nombre.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $open
     * @return array<int,array{0:int,1:int}>
     */
    private static function splitArguments(array $tokens, array $match, int $open): array
    {
        $close = $match[$open] ?? null;
        if ($close === null) {
            return [];
        }
        $arguments = [];
        $from = $open + 1;
        for ($i = $open + 1; $i <= $close; $i++) {
            $text = $tokens[$i]->text;
            if ($i < $close && in_array($text, ['(', '[', '{'], true) && isset($match[$i]) && $match[$i] > $i) {
                $i = $match[$i];
                continue;
            }
            if ($text === ',' || $i === $close) {
                $positions = self::significant($tokens, $from, $i);
                if ($positions !== []) {
                    $first = $positions[0];
                    if (count($positions) > 2 && $tokens[$first]->is(T_STRING) && $tokens[$positions[1]]->text === ':') {
                        $first = $positions[2];
                    }
                    $arguments[] = [$first, $i];
                }
                $from = $i + 1;
            }
        }
        return $arguments;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $start
     * @param int $end exclusivo
     * @return int[]
     */
    private static function significant(array $tokens, int $start, int $end): array
    {
        $positions = [];
        for ($i = max(0, $start); $i < $end && isset($tokens[$i]); $i++) {
            if (!$tokens[$i]->isIgnorable()) {
                $positions[] = $i;
            }
        }
        return $positions;
    }

    /**
     * El texto de [$start, $end) sin comentarios y con los espacios juntos.
     *
     * @param \PhpToken[] $tokens
     * @param int $start
     * @param int $end
     * @return string
     */
    private static function text(array $tokens, int $start, int $end): string
    {
        $text = '';
        for ($i = max(0, $start); $i < $end && isset($tokens[$i]); $i++) {
            $text .= $tokens[$i]->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $tokens[$i]->text;
        }
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Recorta y esconde el texto que nombra un secreto (AtlasSecrets::textNamesSecret, palabra a palabra).
     *
     * @param string $text
     * @return string
     */
    private static function safeText(string $text): string
    {
        if (AtlasSecrets::textNamesSecret($text)) {
            return self::SECRET_TEXT;
        }
        $text = self::hideValues($text);
        return mb_strlen($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT) . '…' : $text;
    }

    /**
     * Esconde con «…» los literales que pueden ser un valor de configuración o una credencial (AtlasSecrets::hideValues()).
     *
     * @param string $text
     * @return string
     */
    public static function hideValues(string $text): string
    {
        return AtlasSecrets::hideValues($text);
    }

    /**
     * La cadena de un literal solo (`'x'` o `"x"` sin interpolar), o null.
     *
     * @param \PhpToken[] $tokens
     * @param int $start
     * @param int $end
     * @return string|null
     */
    private static function literalString(array $tokens, int $start, int $end): ?string
    {
        $positions = self::significant($tokens, $start, $end);
        if (count($positions) !== 1 || !$tokens[$positions[0]]->is(T_CONSTANT_ENCAPSED_STRING)) {
            return null;
        }
        return stripcslashes(mb_substr($tokens[$positions[0]]->text, 1, -1));
    }

    /**
     * El literal de un texto ya compactado (`'x'`), o null.
     *
     * @param string $text
     * @return string|null
     */
    private static function literalText(string $text): ?string
    {
        return preg_match('/^([\'"])([^\'"$]*)\1$/', $text, $found) === 1 ? $found[2] : null;
    }

    /**
     * @param string $class
     * @return string
     */
    private static function shortName(string $class): string
    {
        $parts = explode('\\', $class);
        return (string) end($parts);
    }
}
