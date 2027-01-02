<?php

/**
 * ConfigIndex.php
 */

namespace PiecesPHP\Core\Atlas;

use PiecesPHP\Core\ConfigHelpers\ConfigOptions;

/**
 * ConfigIndex - Las opciones de configuración del mapa del código (ADR 0091, R4), leídas por tokens sin ejecutar nada:
 * quién declara cada una (ConfigOptions::declare, también a través de un closure envoltorio), dónde se le da valor por
 * omisión (los archivos con cabecera `@pcsphp-config`), quién la escribe y quién la lee, y de quién es cada archivo de
 * configuración con sus bloques «Del framework» y «Del clon».
 *
 * Cada lectura y escritura lleva su PRECISIÓN: «exacta» (el nombre es un literal), «constante» (sale de constantes,
 * arrays o variables que se resuelven), «anotada» (no se resuelve, pero una marca `@pcsphp-opcion nombre` de su sentencia
 * lo dice) o «dinámica» (ni lo uno ni lo otro: va a unseen() con su motivo, nunca se calla).
 *
 * API:
 *  - new ConfigIndex(CallGraph $graph, string $root, ?TokenIndex $tokens = null): `$root` es la carpeta respecto de la
 *    que se nombran los archivos (src/ en la app); se leen los .php de `$root/app` sin vendor, pruebas ni caché. El grafo da
 *    las constantes de clase (dónde se declaran) y el método que contiene cada sitio. Con `$tokens`, lo que el índice no
 *    resuelve se prueba con Expression::evaluate() (solo vale si `$root` es la src/ de ese TokenIndex).
 *  - options(): nombre => {declared, defaults, reads, writes, secret}, por nombre.
 *    - declared: {file, line, owner, shape} o null.
 *    - defaults: [{file, line, block, blockOwner, precision, form}]: lo que se escribe en un archivo con `@pcsphp-config`.
 *    - reads: [{file, line, symbol, precision, form}].
 *    - writes: [{file, line, symbol, precision, block, blockOwner, form}]: lo que se escribe fuera de esos archivos.
 *    - secret: el nombre casa con AtlasSecrets::constantName() o la forma declarada es SHAPE_SECRET o SHAPE_SEALED.
 *    `block` es {owner, from, to} o null; `blockOwner`, el dueño del bloque o, fuera de un bloque, el del archivo.
 *    `form`: get_config, set_config, Config::get_config, Config::set_config, $config, set_configs_from_secure_keys o
 *    set_configs_if_empty. `symbol` es el método o la función del grafo que contiene el sitio, o null.
 *  - fileOwners(): archivo => {owner, editHint, blocks: [{owner, from, to}]}; los bloques, solo en los «ambos».
 *  - unseen(): [{file, line, what (declare|get|set), symbol, reason}].
 *  - dynamicReads(): cuántas lecturas son dinámicas y sin anotar (el trinquete).
 *  - counts(): cuántas lecturas y escrituras hay por precisión, y cuántas declaraciones se vieron y cuántas no.
 *
 * NINGÚN valor sale del índice: de una escritura solo se lee el nombre. El texto de un nombre que no se resuelve se
 * enseña con sus literales que no parecen un nombre cambiados por «…».
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ConfigIndex
{
    const EXACT = 'exacta';
    const CONSTANT = 'constante';
    const ANNOTATED = 'anotada';
    const DYNAMIC = 'dinámica';

    const PRECISIONS = [self::EXACT, self::CONSTANT, self::ANNOTATED, self::DYNAMIC];

    const CONFIG_OPTIONS = 'PiecesPHP\\Core\\ConfigHelpers\\ConfigOptions';
    const CONFIG_CLASS = 'PiecesPHP\\Core\\Config';

    const OWNERS = ['framework', 'clon', 'ambos'];

    /**
     * Las mismas que VerifyIntegrityTask::CONFIG_MARK_FRAMEWORK y CONFIG_MARK_CLON (la comprobación 41).
     */
    const MARK_FRAMEWORK = '//── Del framework: no lo edites ──';
    const MARK_CLON = '//── Del clon ──';

    const EDIT_HINT = 'Qué conviene editar aquí:';

    /**
     * Las funciones de AppHelpers que escriben opciones desde una lista de `['configName' => …]`.
     */
    const LIST_WRITERS = ['set_configs_from_secure_keys', 'set_configs_if_empty'];

    /**
     * Las funciones que se ejecutan al evaluar: puras sobre arrays. Las de array_map, solo por su nombre literal.
     */
    const PURE_FUNCTIONS = ['array_values', 'array_keys', 'array_merge', 'array_unique', 'array_map'];

    const MAX_DEPTH = 10;

    const FILE_CACHE_SIZE = 16;

    /**
     * Lo que parece un nombre de opción: lo demás no se enseña en un texto.
     */
    const NAME_PATTERN = '/^[\w.|:-]{1,255}$/u';

    private CallGraph $graph;

    private string $root;

    private ?TokenIndex $tokens;

    private bool $built = false;

    /**
     * @var array<string,array<string,mixed>>
     */
    private array $options = [];

    /**
     * @var array<string,array{owner:string,editHint:string,blocks:array<int,array{owner:string,from:int,to:int}>}>
     */
    private array $fileOwners = [];

    /**
     * @var array<int,array{file:string,line:int,what:string,symbol:?string,reason:string}>
     */
    private array $unseen = [];

    private int $dynamicReads = 0;

    /**
     * @var array{get:array<string,int>,set:array<string,int>,declare:array{seen:int,unseen:int}}
     */
    private array $counts = ['get' => [], 'set' => [], 'declare' => ['seen' => 0, 'unseen' => 0]];

    /**
     * @var array<string,array<string,mixed>> archivo => sus tokens y su estructura (los últimos FILE_CACHE_SIZE)
     */
    private array $fileCache = [];

    /**
     * @var array<string,array<int,array{0:int,1:int,2:string}>>|null archivo => [línea, línea final, id] de sus métodos
     */
    private ?array $symbolsByFile = null;

    /**
     * @var array<string,array{ok:bool,value:mixed,reason:?string}>
     */
    private array $constantCache = [];

    /**
     * @var array<string,true>
     */
    private array $evaluating = [];

    /**
     * @var array<string,array<int,array{file:string,start:int,end:int}>>|null nombre => los `define('NOMBRE', …)` de $root/app
     */
    private ?array $defines = null;

    /**
     * @param CallGraph $graph El grafo de los mismos archivos (AtlasStore), nombrados respecto de $root.
     * @param string $root La carpeta respecto de la que se nombran los archivos (src/ en la app).
     * @param TokenIndex|null $tokens Para probar con Expression lo que no se resuelve aquí.
     */
    public function __construct(CallGraph $graph, string $root, ?TokenIndex $tokens = null)
    {
        $this->graph = $graph;
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->tokens = $tokens;
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public function options(): array
    {
        $this->build();
        return $this->options;
    }

    /**
     * @return array<string,array{owner:string,editHint:string,blocks:array<int,array{owner:string,from:int,to:int}>}>
     */
    public function fileOwners(): array
    {
        $this->build();
        return $this->fileOwners;
    }

    /**
     * @return array<int,array{file:string,line:int,what:string,symbol:?string,reason:string}>
     */
    public function unseen(): array
    {
        $this->build();
        return $this->unseen;
    }

    /**
     * @return int
     */
    public function dynamicReads(): int
    {
        $this->build();
        return $this->dynamicReads;
    }

    /**
     * @return array{get:array<string,int>,set:array<string,int>,declare:array{seen:int,unseen:int}}
     */
    public function counts(): array
    {
        $this->build();
        return $this->counts;
    }

    /**
     * El dueño, la indicación y los bloques de un archivo por su texto, o null si su primer docblock no lleva cabecera.
     *
     * @param string $code
     * @return array{owner:string,editHint:string,blocks:array<int,array{owner:string,from:int,to:int}>}|null
     */
    public static function ownerOf(string $code): ?array
    {
        $docblock = null;
        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->is(T_DOC_COMMENT)) {
                $docblock = $token->text;
                break;
            }
        }
        if ($docblock === null || preg_match('/@pcsphp-config\s+(\w+)/u', $docblock, $found) !== 1 || !in_array($found[1], self::OWNERS, true)) {
            return null;
        }
        $hint = [];
        $inHint = false;
        foreach (preg_split('/\R/', $docblock) ?: [] as $line) {
            $text = trim((string) preg_replace('#^\s*(?:/\*\*|\*/|\*)\s?#', '', $line));
            $text = trim((string) preg_replace('#\*/$#', '', $text));
            if (!$inHint && str_starts_with($text, self::EDIT_HINT)) {
                $inHint = true;
                $text = trim(mb_substr($text, mb_strlen(self::EDIT_HINT)));
            } elseif ($inHint && ($text === '' || str_starts_with($text, '@'))) {
                break;
            } elseif (!$inHint) {
                continue;
            }
            if ($text !== '') {
                $hint[] = $text;
            }
        }
        $blocks = [];
        if ($found[1] === 'ambos') {
            $lines = preg_split('/\R/', rtrim($code, "\r\n")) ?: [];
            $starts = [];
            foreach ($lines as $number => $line) {
                $owner = match (trim($line)) {
                    self::MARK_FRAMEWORK => 'framework',
                    self::MARK_CLON => 'clon',
                    default => null,
                };
                if ($owner !== null) {
                    $starts[] = [$owner, $number + 1];
                }
            }
            foreach ($starts as $k => $start) {
                $blocks[] = ['owner' => $start[0], 'from' => $start[1], 'to' => isset($starts[$k + 1]) ? $starts[$k + 1][1] - 1 : count($lines)];
            }
        }
        return ['owner' => $found[1], 'editHint' => implode(' ', $hint), 'blocks' => $blocks];
    }

    //──── Construcción ────────────────────────────────────────────────────────────────────────────

    /**
     * @return void
     */
    private function build(): void
    {
        if ($this->built) {
            return;
        }
        $this->built = true;
        foreach ($this->phpFiles() as $file) {
            $code = @file_get_contents($this->root . '/' . $file);
            if (!is_string($code)) {
                continue;
            }
            $owner = str_contains($code, '@pcsphp-config') ? self::ownerOf($code) : null;
            if ($owner !== null) {
                $this->fileOwners[$file] = $owner;
            }
            if (preg_match('/get_config|set_config|declare\s*\(|\$config\s*\[/', $code) !== 1) {
                continue;
            }
            $this->scanFile($file, $code, $owner);
        }
        foreach ($this->options as $name => $option) {
            $shape = $option['declared']['shape'] ?? null;
            $this->options[$name]['secret'] = AtlasSecrets::constantName($name) || in_array($shape, [ConfigOptions::SHAPE_SECRET, ConfigOptions::SHAPE_SEALED], true);
        }
        ksort($this->options);
        ksort($this->fileOwners);
        $this->counts['get'] = array_merge(array_fill_keys(self::PRECISIONS, 0), $this->counts['get']);
        $this->counts['set'] = array_merge(array_fill_keys(self::PRECISIONS, 0), $this->counts['set']);
    }

    /**
     * @param string $file
     * @param string $code
     * @param array{owner:string,editHint:string,blocks:array<int,array{owner:string,from:int,to:int}>}|null $owner
     * @return void
     */
    private function scanFile(string $file, string $code, ?array $owner): void
    {
        $data = $this->fileData($file);
        if ($data === null) {
            return;
        }
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $marks = [];
        if (str_contains($code, SymbolIndex::MARK_PREFIX . 'opcion')) {
            foreach (SymbolIndex::marks($code, $file) as $mark) {
                if (($mark['type'] ?? null) === 'opcion' && ($mark['error'] ?? null) === null && is_array($mark['target'] ?? null)) {
                    $marks[] = ['from' => (int) $mark['target'][0], 'to' => (int) $mark['target'][1], 'values' => array_map('strval', (array) ($mark['values'] ?? []))];
                }
            }
        }
        $consumed = $this->wrappers($file, $data);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC])) {
                $colon = $this->next($tokens, $i);
                if ($colon !== null && $tokens[$colon]->is(T_DOUBLE_COLON)) {
                    $method = $this->next($tokens, $colon);
                    $open = $method !== null ? $this->next($tokens, $method) : null;
                    //Tras `::`, un nombre reservado (declare) llega con su propio tipo de token, no como T_STRING.
                    if ($method === null || $open === null || $tokens[$open]->text !== '(' || preg_match('/^\w+$/', $tokens[$method]->text) !== 1) {
                        continue;
                    }
                    $class = $this->classOf($data, $i);
                    $name = strtolower($tokens[$method]->text);
                    if ($class === self::CONFIG_OPTIONS && $name === 'declare' && !isset($consumed[$open])) {
                        $this->directDeclare($file, $data, $open);
                    } elseif ($class === self::CONFIG_CLASS && ($name === 'get_config' || $name === 'set_config')) {
                        $this->access($file, $data, $open, $name === 'get_config' ? 'get' : 'set', 'Config::' . $name, $owner, $marks);
                    }
                    $i = $open;
                    continue;
                }
            }
            if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                $name = strtolower(ltrim($token->text, '\\'));
                if (!in_array($name, ['get_config', 'set_config', ...self::LIST_WRITERS], true)) {
                    continue;
                }
                $open = $this->next($tokens, $i);
                $before = $this->previous($tokens, $i);
                if ($open === null || $tokens[$open]->text !== '(' || ($before !== null && $tokens[$before]->is([T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW]))) {
                    continue;
                }
                if (in_array($name, self::LIST_WRITERS, true)) {
                    $this->listWriter($file, $data, $open, $name, $owner);
                } else {
                    $this->access($file, $data, $open, $name === 'get_config' ? 'get' : 'set', $name, $owner, $marks);
                }
                continue;
            }
            if ($owner !== null && $token->is(T_VARIABLE) && $token->text === '$config') {
                $this->configArray($file, $data, $i, $owner);
            }
        }
    }

    /**
     * Una lectura o escritura con el nombre en el primer argumento.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $open
     * @param string $what get|set
     * @param string $form
     * @param array{owner:string,editHint:string,blocks:array<int,array{owner:string,from:int,to:int}>}|null $owner
     * @param array<int,array{from:int,to:int,values:string[]}> $marks
     * @return void
     */
    private function access(string $file, array $data, int $open, string $what, string $form, ?array $owner, array $marks): void
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $line = $tokens[$open]->line;
        $arguments = $this->arguments($data, $open);
        $symbol = $this->symbolAt($file, $line);
        $names = [];
        $precision = self::DYNAMIC;
        $reason = 'sin argumentos';
        if (isset($arguments[0])) {
            $resolved = $this->resolveName($file, $data, $arguments[0][0], $arguments[0][1]);
            if ($resolved['name'] !== null) {
                $names = [$resolved['name']];
                $precision = $resolved['precision'];
            } else {
                $reason = $resolved['reason'];
            }
        }
        if ($names === []) {
            foreach ($marks as $mark) {
                if ($mark['from'] <= $line && $line <= $mark['to']) {
                    $names = $mark['values'];
                    $precision = self::ANNOTATED;
                    break;
                }
            }
        }
        $this->tally($what, $precision);
        if ($names === []) {
            if ($what === 'get') {
                $this->dynamicReads++;
            }
            $this->unseen[] = ['file' => $file, 'line' => $line, 'what' => $what, 'symbol' => $symbol, 'reason' => $reason];
            return;
        }
        foreach ($names as $name) {
            $this->option($name);
            if ($what === 'get') {
                $this->options[$name]['reads'][] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'precision' => $precision, 'form' => $form];
                continue;
            }
            $this->addWrite($name, $file, $line, $symbol, $precision, $form, $owner);
        }
    }

    /**
     * `set_configs_from_secure_keys([['configName' => …], …])` y `set_configs_if_empty(…)`: una escritura por elemento.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $open
     * @param string $form
     * @param array{owner:string,editHint:string,blocks:array<int,array{owner:string,from:int,to:int}>}|null $owner
     * @return void
     */
    private function listWriter(string $file, array $data, int $open, string $form, ?array $owner): void
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $line = $tokens[$open]->line;
        $symbol = $this->symbolAt($file, $line);
        $arguments = $this->arguments($data, $open);
        $elements = isset($arguments[0]) ? $this->arrayElements($data, $arguments[0][0], $arguments[0][1]) : null;
        if ($elements === null) {
            $this->tally('set', self::DYNAMIC);
            $this->unseen[] = ['file' => $file, 'line' => $line, 'what' => 'set', 'symbol' => $symbol, 'reason' => "{$form}() sin una lista literal: no se sabe qué opciones escribe"];
            return;
        }
        foreach ($elements as $element) {
            $pairs = $this->arrayElements($data, $element['value'][0], $element['value'][1]) ?? [];
            $found = null;
            foreach ($pairs as $pair) {
                if ($pair['key'] !== null && $this->literalText($tokens, $pair['key'][0], $pair['key'][1]) === 'configName') {
                    $found = $pair['value'];
                }
            }
            $elementLine = $tokens[$element['value'][0]]->line;
            $resolved = $found !== null ? $this->resolveName($file, $data, $found[0], $found[1]) : ['name' => null, 'precision' => self::DYNAMIC, 'reason' => 'un elemento sin «configName» literal'];
            $this->tally('set', $resolved['precision']);
            if ($resolved['name'] === null) {
                $this->unseen[] = ['file' => $file, 'line' => $elementLine, 'what' => 'set', 'symbol' => $symbol, 'reason' => $resolved['reason']];
                continue;
            }
            $this->option($resolved['name']);
            $this->addWrite($resolved['name'], $file, $elementLine, $symbol, $resolved['precision'], $form, $owner);
        }
    }

    /**
     * `$config['nombre'] = …` (o `$config['nombre'][…] = …`) en un archivo con cabecera: un valor por omisión.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $variable
     * @param array{owner:string,editHint:string,blocks:array<int,array{owner:string,from:int,to:int}>} $owner
     * @return void
     */
    private function configArray(string $file, array $data, int $variable, array $owner): void
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        /** @var array<int,int> $match */
        $match = $data['match'];
        $open = $this->next($tokens, $variable);
        if ($open === null || $tokens[$open]->text !== '[' || !isset($match[$open])) {
            return;
        }
        $after = $match[$open];
        do {
            $next = $this->next($tokens, $after);
            if ($next !== null && $tokens[$next]->text === '[' && isset($match[$next])) {
                $after = $match[$next];
                continue;
            }
            break;
        } while (true);
        if ($next === null || !($tokens[$next]->text === '=' || $tokens[$next]->is(T_COALESCE_EQUAL))) {
            return;
        }
        $line = $tokens[$variable]->line;
        $symbol = $this->symbolAt($file, $line);
        $resolved = $this->resolveName($file, $data, $open + 1, $match[$open]);
        $this->tally('set', $resolved['precision']);
        if ($resolved['name'] === null) {
            $this->unseen[] = ['file' => $file, 'line' => $line, 'what' => 'set', 'symbol' => $symbol, 'reason' => $resolved['reason']];
            return;
        }
        $this->option($resolved['name']);
        $this->addWrite($resolved['name'], $file, $line, $symbol, $resolved['precision'], '$config', $owner);
    }

    /**
     * @param string $name
     * @param string $file
     * @param int $line
     * @param string|null $symbol
     * @param string $precision
     * @param string $form
     * @param array{owner:string,editHint:string,blocks:array<int,array{owner:string,from:int,to:int}>}|null $owner
     * @return void
     */
    private function addWrite(string $name, string $file, int $line, ?string $symbol, string $precision, string $form, ?array $owner): void
    {
        $block = null;
        foreach ($owner['blocks'] ?? [] as $candidate) {
            if ($candidate['from'] <= $line && $line <= $candidate['to']) {
                $block = $candidate;
            }
        }
        $blockOwner = $block['owner'] ?? ($owner['owner'] ?? null);
        if ($owner !== null) {
            $this->options[$name]['defaults'][] = ['file' => $file, 'line' => $line, 'block' => $block, 'blockOwner' => $blockOwner, 'precision' => $precision, 'form' => $form];
            return;
        }
        $this->options[$name]['writes'][] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'precision' => $precision, 'block' => null, 'blockOwner' => null, 'form' => $form];
    }

    /**
     * @param string $what get|set
     * @param string $precision
     * @return void
     */
    private function tally(string $what, string $precision): void
    {
        if ($what === 'get') {
            $this->counts['get'][$precision] = ($this->counts['get'][$precision] ?? 0) + 1;
        } else {
            $this->counts['set'][$precision] = ($this->counts['set'][$precision] ?? 0) + 1;
        }
    }

    /**
     * @param string $name
     * @return void
     */
    private function option(string $name): void
    {
        if (!isset($this->options[$name])) {
            $this->options[$name] = ['declared' => null, 'defaults' => [], 'reads' => [], 'writes' => [], 'secret' => false];
        }
    }

    //──── Declaraciones ───────────────────────────────────────────────────────────────────────────

    /**
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $open
     * @return void
     */
    private function directDeclare(string $file, array $data, int $open): void
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $line = $tokens[$open]->line;
        $arguments = $this->arguments($data, $open);
        if (!isset($arguments[0])) {
            $this->unseenDeclare($file, $line, 'ConfigOptions::declare() sin argumentos');
            return;
        }
        $name = $this->evaluate($file, $arguments[0][0], $arguments[0][1]);
        if (!$name['ok'] && $this->tokens !== null) {
            $name = $this->viaExpression($file, $arguments[0][0], $arguments[0][1]) ?? $name;
        }
        $owner = isset($arguments[1]) ? $this->evaluate($file, $arguments[1][0], $arguments[1][1]) : ['ok' => false, 'value' => null, 'reason' => 'sin dueño'];
        $shape = isset($arguments[2]) ? $this->evaluate($file, $arguments[2][0], $arguments[2][1]) : ['ok' => true, 'value' => null, 'reason' => null];
        $this->declareNames($file, $line, [$name], $owner, $shape);
    }

    /**
     * Los closures envoltorio de un archivo (`$f = fn (…) => … ConfigOptions::declare(…) …`) y sus llamadas. Devuelve
     * las aperturas de los declare() que hay dentro, que no son declaraciones por sí mismos.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @return array<int,true>
     */
    private function wrappers(string $file, array $data): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        /** @var array<int,array{start:int,open:int,close:int,bodyStart:int,bodyEnd:int,arrow:bool,params:string[]}> $functions */
        $functions = $data['functions'];
        $consumed = [];
        foreach ($functions as $closure) {
            $equals = $this->previous($tokens, $closure['start']);
            if ($equals !== null && $tokens[$equals]->is(T_STATIC)) {
                $equals = $this->previous($tokens, $equals);
            }
            $variable = $equals !== null && $tokens[$equals]->text === '=' ? $this->previous($tokens, $equals) : null;
            if ($variable === null || !$tokens[$variable]->is(T_VARIABLE)) {
                continue;
            }
            $templates = [];
            for ($i = $closure['bodyStart']; $i < $closure['bodyEnd']; $i++) {
                $open = $this->declareOpen($data, $i);
                if ($open === null) {
                    continue;
                }
                $consumed[$open] = true;
                $templates[] = $this->template($file, $data, $closure, $open);
            }
            if ($templates === []) {
                continue;
            }
            $this->wrapperCalls($file, $data, $variable, $closure, $templates);
        }
        return $consumed;
    }

    /**
     * Cómo sale cada argumento del declare() interior de los del envoltorio: `param` (el argumento n), `each` (cada
     * elemento del argumento n, por un array_map), `fixed` (un valor que se resuelve) o null (no se sabe).
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param array{start:int,open:int,close:int,bodyStart:int,bodyEnd:int,arrow:bool,params:string[]} $wrapper
     * @param int $open
     * @return array{line:int,args:array<int,array{0:string,1:mixed}|null>}
     */
    private function template(string $file, array $data, array $wrapper, int $open): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        /** @var array<int,array{start:int,open:int,close:int,bodyStart:int,bodyEnd:int,arrow:bool,params:string[]}> $functions */
        $functions = $data['functions'];
        $args = [];
        foreach (array_slice($this->arguments($data, $open), 0, 3) as $argument) {
            $positions = $this->significant($tokens, $argument[0], $argument[1]);
            $single = count($positions) === 1 && $tokens[$positions[0]]->is(T_VARIABLE) ? $tokens[$positions[0]]->text : null;
            $index = $single !== null ? array_search($single, $wrapper['params'], true) : false;
            if (is_int($index)) {
                $args[] = ['param', $index];
                continue;
            }
            if ($single !== null) {
                $inner = null;
                foreach ($functions as $function) {
                    if ($function['start'] > $wrapper['start'] && $function['bodyStart'] <= $open && $open <= $function['bodyEnd'] && in_array($single, $function['params'], true)) {
                        $inner = $function;
                    }
                }
                $each = $inner !== null ? $this->mappedParameter($data, $inner, $wrapper) : null;
                $args[] = $each !== null ? ['each', $each] : null;
                continue;
            }
            $value = $this->evaluate($file, $argument[0], $argument[1]);
            $args[] = $value['ok'] ? ['fixed', $value['value']] : null;
        }
        return ['line' => $tokens[$open]->line, 'args' => $args];
    }

    /**
     * Si el closure es el primer argumento de un array_map cuyo segundo argumento es un parámetro del envoltorio, cuál.
     *
     * @param array<string,mixed> $data
     * @param array{start:int,open:int,close:int,bodyStart:int,bodyEnd:int,arrow:bool,params:string[]} $inner
     * @param array{start:int,open:int,close:int,bodyStart:int,bodyEnd:int,arrow:bool,params:string[]} $wrapper
     * @return int|null
     */
    private function mappedParameter(array $data, array $inner, array $wrapper): ?int
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $paren = $this->previous($tokens, $inner['start']);
        if ($paren !== null && $tokens[$paren]->is(T_STATIC)) {
            $paren = $this->previous($tokens, $paren);
        }
        $callee = $paren !== null && $tokens[$paren]->text === '(' ? $this->previous($tokens, $paren) : null;
        if ($paren === null || $callee === null || !$tokens[$callee]->is(T_STRING) || strtolower($tokens[$callee]->text) !== 'array_map') {
            return null;
        }
        $arguments = $this->arguments($data, $paren);
        if (!isset($arguments[1])) {
            return null;
        }
        $positions = $this->significant($tokens, $arguments[1][0], $arguments[1][1]);
        $index = count($positions) === 1 ? array_search($tokens[$positions[0]]->text, $wrapper['params'], true) : false;
        return is_int($index) ? $index : null;
    }

    /**
     * Las llamadas `$f(…)` al envoltorio en su mismo ámbito, desde su asignación hasta que se reasigna.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $variable
     * @param array{start:int,open:int,close:int,bodyStart:int,bodyEnd:int,arrow:bool,params:string[]} $wrapper
     * @param array<int,array{line:int,args:array<int,array{0:string,1:mixed}|null>}> $templates
     * @return void
     */
    private function wrapperCalls(string $file, array $data, int $variable, array $wrapper, array $templates): void
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $name = $tokens[$variable]->text;
        $scope = $this->enclosing($data, $variable)[0] ?? null;
        $end = $scope !== null ? $scope['bodyEnd'] : count($tokens);
        for ($i = $wrapper['bodyEnd'] + 1; $i < $end; $i++) {
            if (!$tokens[$i]->is(T_VARIABLE) || $tokens[$i]->text !== $name) {
                continue;
            }
            $open = $this->next($tokens, $i);
            if ($open !== null && $tokens[$open]->text === '=') {
                break;
            }
            $before = $this->previous($tokens, $i);
            if ($open === null || $tokens[$open]->text !== '(' || ($before !== null && $tokens[$before]->is([T_OBJECT_OPERATOR, T_DOUBLE_COLON]))) {
                continue;
            }
            $line = $tokens[$i]->line;
            $arguments = $this->arguments($data, $open);
            foreach ($templates as $template) {
                $values = [];
                foreach ([0, 1, 2] as $k) {
                    $how = $template['args'][$k] ?? ($k === 2 ? ['fixed', null] : null);
                    $values[$k] = $this->templateValue($file, $how, $arguments, $k === 0);
                }
                $this->declareNames($file, $line, [$values[0]], $values[1], $values[2], $values[0]['each'] ?? false);
            }
        }
    }

    /**
     * @param string $file
     * @param array{0:string,1:mixed}|null $how
     * @param array<int,array{0:int,1:int}> $arguments
     * @param bool $isName
     * @return array{ok:bool,value:mixed,reason:?string,each?:bool}
     */
    private function templateValue(string $file, ?array $how, array $arguments, bool $isName): array
    {
        if ($how === null) {
            return ['ok' => false, 'value' => null, 'reason' => 'el envoltorio no pasa este argumento de una forma que se lea'];
        }
        if ($how[0] === 'fixed') {
            return ['ok' => true, 'value' => $how[1], 'reason' => null];
        }
        $argument = $arguments[(int) $how[1]] ?? null;
        if ($argument === null) {
            return ['ok' => false, 'value' => null, 'reason' => 'falta el argumento ' . ((int) $how[1] + 1) . ' de la llamada al envoltorio'];
        }
        $value = $this->evaluate($file, $argument[0], $argument[1]);
        if ($isName) {
            $value['each'] = $how[0] === 'each';
        }
        return $value;
    }

    /**
     * Registra lo declarado; lo que no se resuelve va a unseen().
     *
     * @param string $file
     * @param int $line
     * @param array<int,array{ok:bool,value:mixed,reason:?string}> $names
     * @param array{ok:bool,value:mixed,reason:?string} $owner
     * @param array{ok:bool,value:mixed,reason:?string} $shape
     * @param bool $each El valor del nombre es una lista de nombres.
     * @return void
     */
    private function declareNames(string $file, int $line, array $names, array $owner, array $shape, bool $each = false): void
    {
        $name = $names[0];
        if (!$name['ok']) {
            $this->unseenDeclare($file, $line, 'el nombre no se resuelve: ' . ($name['reason'] ?? ''));
            return;
        }
        $list = $each ? $name['value'] : [$name['value']];
        if (!is_array($list) || $list === [] || array_filter($list, fn(mixed $item): bool => !is_string($item) || $item === '') !== []) {
            $this->unseenDeclare($file, $line, $each ? 'los nombres no son una lista de cadenas' : 'el nombre no es una cadena');
            return;
        }
        if (!$owner['ok'] || !is_string($owner['value'])) {
            $this->unseenDeclare($file, $line, 'el dueño no se resuelve: ' . ($owner['reason'] ?? 'no es una cadena'));
        }
        if (!$shape['ok'] || !($shape['value'] === null || is_string($shape['value']))) {
            $this->unseenDeclare($file, $line, 'la forma no se resuelve: ' . ($shape['reason'] ?? 'no es una cadena'));
        }
        foreach ($list as $optionName) {
            $this->counts['declare']['seen']++;
            $this->option($optionName);
            $declared = [
                'file' => $file,
                'line' => $line,
                'owner' => $owner['ok'] && is_string($owner['value']) ? $owner['value'] : null,
                'shape' => $shape['ok'] && is_string($shape['value']) ? $shape['value'] : null,
            ];
            $previous = $this->options[$optionName]['declared'];
            if ($previous === null) {
                $this->options[$optionName]['declared'] = $declared;
            } elseif ($previous['owner'] !== $declared['owner'] || $previous['shape'] !== $declared['shape']) {
                $this->unseenDeclare($file, $line, "«{$optionName}» ya la declara {$previous['file']}:{$previous['line']} con otro dueño o forma");
            }
        }
    }

    /**
     * @param string $file
     * @param int $line
     * @param string $reason
     * @return void
     */
    private function unseenDeclare(string $file, int $line, string $reason): void
    {
        $this->counts['declare']['unseen']++;
        $this->unseen[] = ['file' => $file, 'line' => $line, 'what' => 'declare', 'symbol' => $this->symbolAt($file, $line), 'reason' => $reason];
    }

    /**
     * La apertura de `ConfigOptions::declare(` si empieza en $i.
     *
     * @param array<string,mixed> $data
     * @param int $i
     * @return int|null
     */
    private function declareOpen(array $data, int $i): ?int
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        if (!$tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC])) {
            return null;
        }
        $colon = $this->next($tokens, $i);
        $method = $colon !== null && $tokens[$colon]->is(T_DOUBLE_COLON) ? $this->next($tokens, $colon) : null;
        $open = $method !== null ? $this->next($tokens, $method) : null;
        if ($method === null || $open === null || $tokens[$open]->text !== '(' || strtolower($tokens[$method]->text) !== 'declare') {
            return null;
        }
        return $this->classOf($data, $i) === self::CONFIG_OPTIONS ? $open : null;
    }

    //──── Evaluación ──────────────────────────────────────────────────────────────────────────────

    /**
     * El nombre de una opción escrito en [$start, $end): con su precisión, o null y el motivo.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $start
     * @param int $end
     * @return array{name:?string,precision:string,reason:string}
     */
    private function resolveName(string $file, array $data, int $start, int $end): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $positions = $this->significant($tokens, $start, $end);
        $value = $this->evaluate($file, $start, $end);
        if (!$value['ok'] && $this->tokens !== null) {
            $value = $this->viaExpression($file, $start, $end) ?? $value;
        }
        if ($value['ok'] && is_string($value['value']) && $value['value'] !== '') {
            $literal = count($positions) === 1 && $tokens[$positions[0]]->is(T_CONSTANT_ENCAPSED_STRING);
            return ['name' => $value['value'], 'precision' => $literal ? self::EXACT : self::CONSTANT, 'reason' => ''];
        }
        $text = $this->shownText($tokens, $positions);
        $why = $value['ok'] ? 'no es una cadena' : ($value['reason'] ?? '');
        return ['name' => null, 'precision' => self::DYNAMIC, 'reason' => "nombre calculado «{$text}»: {$why}"];
    }

    /**
     * Lo que da Expression::evaluate() sobre el mismo tramo, o null si tampoco lo resuelve.
     *
     * @param string $file
     * @param int $start
     * @param int $end
     * @return array{ok:bool,value:mixed,reason:?string}|null
     */
    private function viaExpression(string $file, int $start, int $end): ?array
    {
        if ($this->tokens === null || $this->tokens->file($file) === null) {
            return null;
        }
        $result = Expression::evaluate($this->tokens, $file, $start, $end);
        //Una constante con nombre de secreto sale escondida: ese «…» no es el nombre de ninguna opción.
        if ($result['resolved'] && str_contains((string) json_encode($result['value'], \JSON_UNESCAPED_UNICODE), Expression::HIDDEN)) {
            return null;
        }
        return $result['resolved'] ? ['ok' => true, 'value' => $result['value'], 'reason' => null] : null;
    }

    /**
     * El valor de la expresión escrita en [$start, $end) de un archivo: literales, `Clase::class`, `Clase::CONSTANTE` de
     * las clases del grafo, arrays, concatenación, la única asignación de una variable y las funciones puras de arrays.
     *
     * @param string $file
     * @param int $start
     * @param int $end Exclusivo.
     * @param int $depth
     * @return array{ok:bool,value:mixed,reason:?string}
     */
    private function evaluate(string $file, int $start, int $end, int $depth = 0): array
    {
        $data = $this->fileData($file);
        if ($data === null) {
            return self::fail('archivo sin leer');
        }
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        /** @var array<int,int> $match */
        $match = $data['match'];
        $positions = $this->significant($tokens, $start, $end);
        if ($positions === []) {
            return self::fail('vacía');
        }
        if ($depth > self::MAX_DEPTH) {
            return self::fail('demasiadas indirecciones');
        }
        $parts = $this->splitTop($tokens, $match, $positions, '.');
        if (count($parts) > 1) {
            $text = '';
            foreach ($parts as $part) {
                $piece = $this->evaluate($file, $part[0], end($part) + 1, $depth + 1);
                if (!$piece['ok'] || !is_scalar($piece['value'])) {
                    return self::fail('un trozo de la concatenación no se resuelve' . ($piece['ok'] ? '' : ': ' . $piece['reason']));
                }
                $text .= (string) $piece['value'];
            }
            return self::ok($text);
        }
        $first = $positions[0];
        $last = end($positions);
        $count = count($positions);
        if ($tokens[$first]->text === '(' && ($match[$first] ?? null) === $last) {
            return $this->evaluate($file, $first + 1, $last, $depth + 1);
        }
        if (($tokens[$first]->text === '[' && ($match[$first] ?? null) === $last) || ($tokens[$first]->is(T_ARRAY) && $count > 2 && ($match[$positions[1]] ?? null) === $last)) {
            $elements = $this->arrayElements($data, $first, $last + 1) ?? [];
            $values = [];
            foreach ($elements as $element) {
                $item = $this->evaluate($file, $element['value'][0], $element['value'][1], $depth + 1);
                if (!$item['ok']) {
                    return self::fail('un elemento del array no se resuelve: ' . $item['reason']);
                }
                if ($element['spread']) {
                    if (!is_array($item['value'])) {
                        return self::fail('un ... sobre algo que no es un array');
                    }
                    foreach ($item['value'] as $spread) {
                        $values[] = $spread;
                    }
                } elseif ($element['key'] !== null) {
                    $key = $this->evaluate($file, $element['key'][0], $element['key'][1], $depth + 1);
                    if (!$key['ok'] || !(is_int($key['value']) || is_string($key['value']))) {
                        return self::fail('una clave del array no se resuelve');
                    }
                    $values[$key['value']] = $item['value'];
                } else {
                    $values[] = $item['value'];
                }
            }
            return self::ok($values);
        }
        if ($count === 1) {
            $token = $tokens[$first];
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                return self::ok(self::unquote($token->text));
            }
            if ($token->is(T_LNUMBER)) {
                return self::ok(intval(str_replace('_', '', $token->text), 0));
            }
            if ($token->is(T_STRING) && in_array(strtolower($token->text), ['true', 'false', 'null'], true)) {
                return self::ok(['true' => true, 'false' => false, 'null' => null][strtolower($token->text)]);
            }
            if ($token->is(T_VARIABLE)) {
                return $this->variable($file, $data, $first, $depth);
            }
            if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && preg_match('/^\\\\?[A-Z][A-Z0-9_]*$/', $token->text) === 1) {
                return $this->globalConstant(ltrim($token->text, '\\'), $depth + 1);
            }
        }
        if ($count === 3 && $tokens[$positions[1]]->is(T_DOUBLE_COLON)) {
            $class = $this->classOf($data, $first);
            if ($class === null) {
                return self::fail('no se sabe de qué clase es «' . $tokens[$first]->text . '»');
            }
            if ($tokens[$positions[2]]->is(T_CLASS)) {
                return self::ok($class);
            }
            if ($tokens[$positions[2]]->is(T_STRING)) {
                return $this->constant($class, $tokens[$positions[2]]->text, $depth + 1);
            }
            return self::fail('una propiedad estática no se lee');
        }
        $open = null;
        foreach ($positions as $k => $position) {
            if ($tokens[$position]->text === '(') {
                $open = $k;
                break;
            }
            if (isset($match[$position])) {
                break;
            }
        }
        if ($open !== null && ($match[$positions[$open]] ?? null) === $last) {
            return $this->call($file, $data, array_slice($positions, 0, $open), $positions[$open], $depth);
        }
        return self::fail('forma que no se evalúa');
    }

    /**
     * Una llamada a una de PURE_FUNCTIONS; las demás no se ejecutan.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int[] $callee
     * @param int $open
     * @param int $depth
     * @return array{ok:bool,value:mixed,reason:?string}
     */
    private function call(string $file, array $data, array $callee, int $open, int $depth): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $name = count($callee) === 1 && $tokens[$callee[0]]->is([T_STRING, T_NAME_FULLY_QUALIFIED]) ? strtolower(ltrim($tokens[$callee[0]]->text, '\\')) : null;
        $written = implode('', array_map(fn(int $position): string => $tokens[$position]->text, $callee));
        if ($name === null || !in_array($name, self::PURE_FUNCTIONS, true)) {
            return self::fail("llamada que no se ejecuta al evaluar: {$written}()");
        }
        $values = [];
        foreach ($this->arguments($data, $open) as $k => $argument) {
            $positions = $this->significant($tokens, $argument[0], $argument[1]);
            $spread = $positions !== [] && $tokens[$positions[0]]->is(T_ELLIPSIS);
            if ($name === 'array_map' && $k === 0) {
                $callback = count($positions) === 1 && $tokens[$positions[0]]->is(T_CONSTANT_ENCAPSED_STRING) ? strtolower(self::unquote($tokens[$positions[0]]->text)) : null;
                if ($callback === null || $callback === 'array_map' || !in_array($callback, self::PURE_FUNCTIONS, true)) {
                    return self::fail('array_map con una función que no se ejecuta al evaluar');
                }
                $values[] = $callback;
                continue;
            }
            $value = $this->evaluate($file, $spread ? $positions[0] + 1 : $argument[0], $argument[1], $depth + 1);
            if (!$value['ok'] || !is_array($value['value'])) {
                return self::fail("un argumento de {$name}() no se resuelve" . ($value['ok'] ? '' : ': ' . $value['reason']));
            }
            if ($spread) {
                foreach ($value['value'] as $item) {
                    if (!is_array($item)) {
                        return self::fail("un ... de {$name}() sobre algo que no son arrays");
                    }
                    $values[] = $item;
                }
            } else {
                $values[] = $value['value'];
            }
        }
        $arrays = array_values(array_filter($values, 'is_array'));
        return match ($name) {
            'array_values' => self::ok(array_values($arrays[0] ?? [])),
            'array_keys' => self::ok(array_keys($arrays[0] ?? [])),
            'array_merge' => self::ok(array_merge(...$arrays)),
            'array_unique' => self::ok(array_values(array_unique($arrays[0] ?? [], SORT_REGULAR))),
            default => self::ok(array_map(fn(mixed $item): mixed => is_array($item) ? ($values[0] === 'array_keys' ? array_keys($item) : ($values[0] === 'array_unique' ? array_values(array_unique($item, SORT_REGULAR)) : array_values($item))) : $item, $arrays[0] ?? [])),
        };
    }

    /**
     * La última asignación de la variable antes de su uso, en la función que la contiene o en las que la envuelven.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $position
     * @param int $depth
     * @return array{ok:bool,value:mixed,reason:?string}
     */
    private function variable(string $file, array $data, int $position, int $depth): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $name = $tokens[$position]->text;
        if ($name === '$this') {
            return self::fail('$this no se evalúa');
        }
        $scopes = $this->enclosing($data, $position);
        $bounds = array_map(fn(array $function): int => $function['bodyStart'], $scopes);
        $bounds[] = -1;
        $from = $position - 1;
        $compound = [T_CONCAT_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_MOD_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL];
        foreach ($bounds as $k => $bound) {
            //Solo con UNA asignación simple en su ámbito: con dos (un if y su else) o con `.=`, el valor depende del camino.
            $assignment = null;
            for ($i = $from; $i > $bound; $i--) {
                if (!$tokens[$i]->is(T_VARIABLE) || $tokens[$i]->text !== $name) {
                    continue;
                }
                $before = $this->previous($tokens, $i);
                if ($before !== null && $tokens[$before]->is(T_AS)) {
                    return self::fail("{$name} sale de un foreach");
                }
                $equals = $this->next($tokens, $i);
                if ($equals !== null && ($tokens[$equals]->is($compound) || $tokens[$equals]->text === '[')) {
                    return self::fail("{$name} se modifica antes de usarse");
                }
                if ($equals !== null && $tokens[$equals]->text === '=') {
                    if ($assignment !== null) {
                        return self::fail("{$name} se asigna más de una vez");
                    }
                    $assignment = $equals;
                }
            }
            if ($assignment !== null) {
                return $this->evaluate($file, $assignment + 1, $this->expressionEnd($tokens, $assignment + 1, false), $depth + 1);
            }
            if (isset($scopes[$k]) && in_array($name, $scopes[$k]['params'], true)) {
                return self::fail("{$name} es un parámetro");
            }
            $from = $bound;
        }
        return self::fail("no se encontró la asignación de {$name}");
    }

    /**
     * El valor de `Clase::NOMBRE` por el grafo (dónde se declara) y sus tokens; sube por la herencia.
     *
     * @param string $class
     * @param string $name
     * @param int $depth
     * @return array{ok:bool,value:mixed,reason:?string}
     */
    private function constant(string $class, string $name, int $depth): array
    {
        $key = strtolower($class) . '::' . $name;
        if (isset($this->constantCache[$key])) {
            return $this->constantCache[$key];
        }
        if (isset($this->evaluating[$key]) || $depth > self::MAX_DEPTH) {
            return self::fail("{$class}::{$name} se define en círculo");
        }
        $this->evaluating[$key] = true;
        $result = $this->constantUncached($class, $name, $depth);
        unset($this->evaluating[$key]);
        if (AtlasSecrets::constantName($name) && $result['ok'] && !AtlasSecrets::nameValue($result['value'])) {
            $result = self::fail("{$class}::{$name} tiene nombre de secreto y su valor no parece un nombre de opción");
        }
        return $this->constantCache[$key] = $result;
    }

    /**
     * @param string $class
     * @param string $name
     * @param int $depth
     * @return array{ok:bool,value:mixed,reason:?string}
     */
    private function constantUncached(string $class, string $name, int $depth): array
    {
        $symbol = $this->graph->symbol($class . '::' . $name);
        if ($symbol === null || ($symbol['kind'] ?? null) !== SymbolIndex::KIND_CONSTANT) {
            $type = $this->graph->symbol($class);
            $parents = [];
            if (is_string($type['extends'] ?? null)) {
                $parents[] = $type['extends'];
            }
            foreach (is_array($type['implements'] ?? null) ? $type['implements'] : [] as $interface) {
                $parents[] = (string) $interface;
            }
            foreach ($parents as $parent) {
                $inherited = $this->constant(ltrim($parent, '\\'), $name, $depth + 1);
                if ($inherited['ok']) {
                    return $inherited;
                }
            }
            return self::fail("la constante {$class}::{$name} no está en los archivos leídos");
        }
        $file = is_string($symbol['file'] ?? null) ? $symbol['file'] : '';
        $data = $this->fileData($file);
        if ($data === null) {
            return self::fail("no se puede leer {$file}");
        }
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $line = is_int($symbol['line'] ?? null) ? $symbol['line'] : 0;
        $endLine = is_int($symbol['endLine'] ?? null) ? $symbol['endLine'] : $line;
        foreach ($tokens as $i => $token) {
            if ($token->line < $line || $token->line > $endLine || !$token->is(T_STRING) || $token->text !== $name) {
                continue;
            }
            $equals = $this->next($tokens, $i);
            if ($equals !== null && $tokens[$equals]->text === '=') {
                return $this->evaluate($file, $equals + 1, $this->expressionEnd($tokens, $equals + 1, true), $depth + 1);
            }
        }
        return self::fail("no se encontró el valor de {$class}::{$name} en {$file}");
    }

    /**
     * El valor de una constante global por su `define('NOMBRE', …)` de $root/app, si hay uno solo; con nombre de secreto,
     * solo si el valor es un nombre (AtlasSecrets::nameValue).
     *
     * @param string $name
     * @param int $depth
     * @return array{ok:bool,value:mixed,reason:?string}
     */
    private function globalConstant(string $name, int $depth): array
    {
        $key = '::' . $name;
        if (isset($this->constantCache[$key])) {
            return $this->constantCache[$key];
        }
        if (isset($this->evaluating[$key]) || $depth > self::MAX_DEPTH) {
            return self::fail("{$name} se define en círculo");
        }
        $places = $this->defines()[$name] ?? [];
        if (count($places) !== 1) {
            return $this->constantCache[$key] = self::fail($places === [] ? "la constante global {$name} no se define con define() en los archivos leídos" : "la constante global {$name} se define en " . count($places) . ' sitios');
        }
        $this->evaluating[$key] = true;
        $result = $this->evaluate($places[0]['file'], $places[0]['start'], $places[0]['end'], $depth + 1);
        unset($this->evaluating[$key]);
        if (AtlasSecrets::constantName($name) && $result['ok'] && !AtlasSecrets::nameValue($result['value'])) {
            $result = self::fail("{$name} tiene nombre de secreto y su valor no parece un nombre de opción");
        }
        return $this->constantCache[$key] = $result;
    }

    /**
     * Los `define('NOMBRE', valor)` de $root/app con un nombre literal: dónde está el tramo de su valor.
     *
     * @return array<string,array<int,array{file:string,start:int,end:int}>>
     */
    private function defines(): array
    {
        if ($this->defines !== null) {
            return $this->defines;
        }
        $this->defines = [];
        foreach ($this->phpFiles() as $file) {
            $code = @file_get_contents($this->root . '/' . $file);
            if (!is_string($code) || !str_contains($code, 'define(')) {
                continue;
            }
            $data = $this->fileData($file);
            /** @var \PhpToken[] $tokens */
            $tokens = $data['tokens'] ?? [];
            foreach ($tokens as $i => $token) {
                if (!$token->is(T_STRING) || strtolower($token->text) !== 'define' || $data === null) {
                    continue;
                }
                $open = $this->next($tokens, $i);
                $before = $this->previous($tokens, $i);
                if ($open === null || $tokens[$open]->text !== '(' || ($before !== null && $tokens[$before]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW]))) {
                    continue;
                }
                $arguments = $this->arguments($data, $open);
                $namePositions = isset($arguments[1]) ? $this->significant($tokens, $arguments[0][0], $arguments[0][1]) : [];
                if (count($namePositions) !== 1 || !$tokens[$namePositions[0]]->is(T_CONSTANT_ENCAPSED_STRING)) {
                    continue;
                }
                $this->defines[self::unquote($tokens[$namePositions[0]]->text)][] = ['file' => $file, 'start' => $arguments[1][0], 'end' => $arguments[1][1]];
            }
        }
        return $this->defines;
    }

    //──── Tokens ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Los tokens de un archivo con sus paréntesis emparejados, su espacio de nombres, sus `use`, sus clases y sus funciones.
     *
     * @param string $file
     * @return array<string,mixed>|null
     */
    private function fileData(string $file): ?array
    {
        if (isset($this->fileCache[$file])) {
            return $this->fileCache[$file];
        }
        $code = $file !== '' ? @file_get_contents($this->root . '/' . $file) : false;
        if (!is_string($code)) {
            return null;
        }
        $tokens = \PhpToken::tokenize($code);
        $count = count($tokens);
        $match = [];
        $stack = [];
        $namespace = '';
        $uses = [];
        $depth = 0;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = $token->text;
            if ($text === '(' || $text === '[' || $text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $stack[] = $i;
                if ($text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                }
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $open = array_pop($stack);
                if ($open !== null) {
                    $match[$open] = $i;
                }
                if ($text === '}') {
                    $depth--;
                }
            } elseif ($token->is(T_NAMESPACE)) {
                $next = $this->next($tokens, $i);
                if ($next !== null && $tokens[$next]->is([T_STRING, T_NAME_QUALIFIED])) {
                    $namespace = $tokens[$next]->text;
                    $uses = [];
                }
            } elseif ($token->is(T_USE) && $depth === 0) {
                TokenIndex::readUseStatement($tokens, $i, $uses);
            }
        }
        $classes = [];
        $functions = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $before = $this->previous($tokens, $i);
                $nameAt = $this->next($tokens, $i);
                if (($before !== null && $tokens[$before]->is([T_DOUBLE_COLON, T_NEW])) || $nameAt === null || !$tokens[$nameAt]->is(T_STRING)) {
                    continue;
                }
                $parent = null;
                for ($j = $nameAt + 1; $j < $count && $tokens[$j]->text !== '{'; $j++) {
                    if ($tokens[$j]->is(T_EXTENDS)) {
                        $parentAt = $this->next($tokens, $j);
                        $parent = $parentAt !== null ? TokenIndex::resolveClass($tokens[$parentAt]->text, $namespace, $uses) : null;
                    }
                }
                if ($j < $count && isset($match[$j])) {
                    $classes[] = ['name' => ltrim($namespace . '\\' . $tokens[$nameAt]->text, '\\'), 'start' => $i, 'end' => $match[$j], 'parent' => $parent];
                }
                continue;
            }
            if (!$token->is([T_FUNCTION, T_FN])) {
                continue;
            }
            $open = null;
            for ($j = $i + 1; $j < $count; $j++) {
                if ($tokens[$j]->text === '(') {
                    $open = $j;
                    break;
                }
                if (!$tokens[$j]->isIgnorable() && !$tokens[$j]->is(T_STRING) && $tokens[$j]->text !== '&') {
                    break;
                }
            }
            if ($open === null || !isset($match[$open])) {
                continue;
            }
            $close = $match[$open];
            $params = [];
            $level = 0;
            for ($j = $open + 1; $j < $close; $j++) {
                $text = $tokens[$j]->text;
                if ($text === '(' || $text === '[' || $text === '{') {
                    $level++;
                } elseif ($text === ')' || $text === ']' || $text === '}') {
                    $level--;
                } elseif ($level === 0 && $tokens[$j]->is(T_VARIABLE)) {
                    $previous = $this->previous($tokens, $j);
                    if ($previous === null || $tokens[$previous]->text !== '=') {
                        $params[] = $text;
                    }
                }
            }
            if ($token->is(T_FN)) {
                $arrow = null;
                for ($j = $close + 1; $j < $count; $j++) {
                    if ($tokens[$j]->is(T_DOUBLE_ARROW)) {
                        $arrow = $j;
                        break;
                    }
                }
                if ($arrow !== null) {
                    $functions[] = ['start' => $i, 'open' => $open, 'close' => $close, 'bodyStart' => $arrow, 'bodyEnd' => $this->expressionEnd($tokens, $arrow + 1, true), 'arrow' => true, 'params' => $params];
                }
                continue;
            }
            for ($j = $close + 1; $j < $count; $j++) {
                if ($tokens[$j]->is(T_USE)) {
                    $useOpen = $this->next($tokens, $j);
                    $j = $useOpen !== null && isset($match[$useOpen]) ? $match[$useOpen] : $j;
                    continue;
                }
                if ($tokens[$j]->text === ';' || $tokens[$j]->text === '{') {
                    break;
                }
            }
            if ($j < $count && $tokens[$j]->text === '{' && isset($match[$j])) {
                $functions[] = ['start' => $i, 'open' => $open, 'close' => $close, 'bodyStart' => $j, 'bodyEnd' => $match[$j], 'arrow' => false, 'params' => $params];
            }
        }
        if (count($this->fileCache) >= self::FILE_CACHE_SIZE) {
            array_shift($this->fileCache);
        }
        return $this->fileCache[$file] = ['tokens' => $tokens, 'match' => $match, 'namespace' => $namespace, 'uses' => $uses, 'classes' => $classes, 'functions' => $functions];
    }

    /**
     * Las funciones (no flecha) que contienen una posición, de la más interior a la más exterior.
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return array<int,array{start:int,open:int,close:int,bodyStart:int,bodyEnd:int,arrow:bool,params:string[]}>
     */
    private function enclosing(array $data, int $position): array
    {
        /** @var array<int,array{start:int,open:int,close:int,bodyStart:int,bodyEnd:int,arrow:bool,params:string[]}> $functions */
        $functions = $data['functions'];
        $found = array_values(array_filter($functions, fn(array $f): bool => !$f['arrow'] && $f['bodyStart'] < $position && $position <= $f['bodyEnd']));
        usort($found, fn(array $a, array $b): int => $b['bodyStart'] <=> $a['bodyStart']);
        return $found;
    }

    /**
     * La clase que nombra el token de una posición (self, static, parent o un nombre).
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return string|null
     */
    private function classOf(array $data, int $position): ?string
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        /** @var array<int,array{name:string,start:int,end:int,parent:?string}> $classes */
        $classes = $data['classes'];
        $name = $tokens[$position]->text;
        $lower = strtolower($name);
        if ($lower === 'self' || $lower === 'static' || $lower === 'parent') {
            $current = null;
            foreach ($classes as $class) {
                if ($class['start'] <= $position && $position <= $class['end']) {
                    $current = $class;
                }
            }
            return $lower === 'parent' ? ($current['parent'] ?? null) : ($current['name'] ?? null);
        }
        /** @var array<string,string> $uses */
        $uses = $data['uses'];
        return TokenIndex::resolveClass($name, (string) $data['namespace'], $uses);
    }

    /**
     * Los argumentos de la llamada que abre en $open: [inicio, fin exclusivo] de cada uno.
     *
     * @param array<string,mixed> $data
     * @param int $open
     * @return array<int,array{0:int,1:int}>
     */
    private function arguments(array $data, int $open): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        /** @var array<int,int> $match */
        $match = $data['match'];
        $close = $match[$open] ?? null;
        if ($close === null) {
            return [];
        }
        $arguments = [];
        $start = $open + 1;
        for ($i = $open + 1; $i < $close; $i++) {
            if (isset($match[$i])) {
                $i = $match[$i];
                continue;
            }
            if ($tokens[$i]->text === ',') {
                $arguments[] = [$start, $i];
                $start = $i + 1;
            }
        }
        $arguments[] = [$start, $close];
        return array_values(array_filter($arguments, fn(array $argument): bool => $this->significant($tokens, $argument[0], $argument[1]) !== []));
    }

    /**
     * Los elementos de un array literal escrito en [$start, $end): su clave, su valor y si es un `...`; null si no lo es.
     *
     * @param array<string,mixed> $data
     * @param int $start
     * @param int $end
     * @return array<int,array{key:?array{0:int,1:int},value:array{0:int,1:int},spread:bool}>|null
     */
    private function arrayElements(array $data, int $start, int $end): ?array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        /** @var array<int,int> $match */
        $match = $data['match'];
        $positions = $this->significant($tokens, $start, $end);
        if ($positions === []) {
            return null;
        }
        $first = $positions[0];
        $open = $tokens[$first]->text === '[' ? $first : ($tokens[$first]->is(T_ARRAY) ? ($positions[1] ?? null) : null);
        if ($open === null || ($match[$open] ?? null) !== end($positions)) {
            return null;
        }
        $elements = [];
        foreach ($this->arguments($data, $open) as $element) {
            $arrow = null;
            for ($i = $element[0]; $i < $element[1]; $i++) {
                if (isset($match[$i])) {
                    $i = $match[$i];
                    continue;
                }
                if ($tokens[$i]->is(T_DOUBLE_ARROW)) {
                    $arrow = $i;
                    break;
                }
            }
            $inner = $this->significant($tokens, $element[0], $element[1]);
            $spread = $inner !== [] && $tokens[$inner[0]]->is(T_ELLIPSIS);
            $elements[] = [
                'key' => $arrow !== null ? [$element[0], $arrow] : null,
                'value' => $arrow !== null ? [$arrow + 1, $element[1]] : ($spread ? [$inner[0] + 1, $element[1]] : $element),
                'spread' => $spread,
            ];
        }
        return $elements;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $start
     * @param int $end
     * @return string|null El texto de un literal de cadena solo, o null.
     */
    private function literalText(array $tokens, int $start, int $end): ?string
    {
        $positions = $this->significant($tokens, $start, $end);
        return count($positions) === 1 && $tokens[$positions[0]]->is(T_CONSTANT_ENCAPSED_STRING) ? self::unquote($tokens[$positions[0]]->text) : null;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int[] $positions
     * @param string $separator
     * @return array<int,int[]>
     */
    private function splitTop(array $tokens, array $match, array $positions, string $separator): array
    {
        $parts = [];
        $current = [];
        $skipUntil = -1;
        foreach ($positions as $position) {
            if ($position <= $skipUntil) {
                $current[] = $position;
                continue;
            }
            if (isset($match[$position])) {
                $skipUntil = $match[$position];
                $current[] = $position;
                continue;
            }
            if ($tokens[$position]->text === $separator) {
                if ($current !== []) {
                    $parts[] = $current;
                }
                $current = [];
                continue;
            }
            $current[] = $position;
        }
        if ($current !== []) {
            $parts[] = $current;
        }
        return $parts;
    }

    /**
     * El final (exclusivo) de una expresión: el `;` de primer nivel, el cierre que la contiene y, con $comma, la `,`.
     *
     * @param \PhpToken[] $tokens
     * @param int $from
     * @param bool $comma
     * @return int
     */
    private function expressionEnd(array $tokens, int $from, bool $comma): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($text === '(' || $text === '[' || $text === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                if (--$depth < 0) {
                    return $i;
                }
            } elseif ($depth === 0 && ($text === ';' || ($comma && $text === ',') || $tokens[$i]->is(T_CLOSE_TAG))) {
                return $i;
            }
        }
        return $count;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $start
     * @param int $end
     * @return list<int>
     */
    private function significant(array $tokens, int $start, int $end): array
    {
        $positions = [];
        for ($i = $start; $i < $end; $i++) {
            if (isset($tokens[$i]) && !$tokens[$i]->isIgnorable()) {
                $positions[] = $i;
            }
        }
        return $positions;
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $index
     * @return int|null
     */
    private function next(array $tokens, int $index): ?int
    {
        return TokenIndex::nextSignificant($tokens, $index);
    }

    /**
     * @param \PhpToken[] $tokens
     * @param int $index
     * @return int|null
     */
    private function previous(array $tokens, int $index): ?int
    {
        return TokenIndex::previousSignificant($tokens, $index);
    }

    /**
     * El texto de un nombre que no se resuelve, para el motivo: los literales que no parecen un nombre salen «…».
     *
     * @param \PhpToken[] $tokens
     * @param int[] $positions
     * @return string
     */
    private function shownText(array $tokens, array $positions): string
    {
        $parts = [];
        foreach ($positions as $position) {
            $token = $tokens[$position];
            $parts[] = $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && !self::nameLike(trim(self::unquote($token->text), '"\''))
                ? "'…'" : $token->text;
        }
        $text = SymbolIndex::printable(implode('', $parts));
        return mb_strlen($text) > 160 ? mb_substr($text, 0, 159) . '…' : $text;
    }

    //──── Símbolos y archivos ─────────────────────────────────────────────────────────────────────

    /**
     * El método o la función del grafo que contiene una línea de un archivo (el más interior), o null.
     *
     * @param string $file
     * @param int $line
     * @return string|null
     */
    private function symbolAt(string $file, int $line): ?string
    {
        if ($this->symbolsByFile === null) {
            $this->symbolsByFile = [];
            foreach ($this->graph->symbols() as $id => $symbol) {
                if (!in_array($symbol['kind'] ?? null, [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION], true) || !is_string($symbol['file'] ?? null)) {
                    continue;
                }
                $this->symbolsByFile[$symbol['file']][] = [is_int($symbol['line'] ?? null) ? $symbol['line'] : 0, is_int($symbol['endLine'] ?? null) ? $symbol['endLine'] : 0, (string) $id];
            }
        }
        $found = null;
        foreach ($this->symbolsByFile[$file] ?? [] as $range) {
            if ($range[0] <= $line && $line <= $range[1] && ($found === null || $range[0] >= $found[0])) {
                $found = $range;
            }
        }
        return $found[2] ?? null;
    }

    /**
     * Los .php de `$root/app`, sin vendor, pruebas ni caché, relativos a $root y en orden.
     *
     * @return string[]
     */
    private function phpFiles(): array
    {
        $directory = $this->root . '/app';
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $entry->getPathname());
            //Sin enlaces simbólicos, como AtlasStore: el universo de R4 es el de R1-R3 y no lee fuera de src/app.
            if (!str_ends_with($path, '.php') || $entry->isLink() || array_filter(AtlasStore::APP_EXCLUDED, fn(string $part): bool => str_contains($path, $part)) !== []) {
                continue;
            }
            $files[] = mb_substr($path, mb_strlen($this->root) + 1);
        }
        sort($files);
        return $files;
    }

    /**
     * @param mixed $value
     * @return bool Si es un nombre de opción o una lista de ellos.
     */
    private static function nameLike(mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, fn(mixed $item): bool => !self::nameLike($item)) === [];
        }
        return is_string($value) && preg_match(self::NAME_PATTERN, $value) === 1;
    }

    /**
     * @param string $literal Con sus comillas.
     * @return string
     */
    private static function unquote(string $literal): string
    {
        $quote = $literal[0] ?? '';
        if ($quote !== "'" && $quote !== '"') {
            return $literal;
        }
        $inner = mb_substr($literal, 1, -1);
        return $quote === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $inner) : stripcslashes($inner);
    }

    /**
     * @param mixed $value
     * @return array{ok:bool,value:mixed,reason:?string}
     */
    private static function ok(mixed $value): array
    {
        return ['ok' => true, 'value' => $value, 'reason' => null];
    }

    /**
     * @param string $reason
     * @return array{ok:bool,value:mixed,reason:?string}
     */
    private static function fail(string $reason): array
    {
        return ['ok' => false, 'value' => null, 'reason' => $reason];
    }
}
