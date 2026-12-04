<?php

/**
 * SymbolIndex.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * SymbolIndex - Las declaraciones y las llamadas de UN archivo PHP para el mapa del código (ADR 0091, R2a), leídas con
 * PhpToken sin ejecutar nada.
 *
 * extract() devuelve dos listas: los símbolos (tipos, miembros, funciones, closures y arrow functions, con sus líneas, su
 * firma como texto, el resumen del docblock y los atributos) y las llamadas EN BRUTO (lo escrito, con los nombres ya
 * resueltos por `use` y espacio de nombres, y el tipo de la variable cuando sale de un parámetro tipado, de un `new` en
 * la misma función o de un `@var`/`@param` del docblock; una llamada encadenada apunta a la llamada de la que sale).
 * Resolver a quién llama cada una necesita todos los archivos: lo hace CallGraph.
 *
 * Las marcas (ADR 0091, Decisión 4): una línea de comentario que EMPIEZA por el prefijo de MARK_PREFIX seguido de un tipo
 * de MARK_PATTERNS y sus valores separados por comas; vale para la sentencia siguiente, o para su propia línea si cierra
 * código. Una de llamada anota las llamadas dinámicas de esa sentencia (`annotated`). marks() las devuelve.
 *
 * Los VALORES no entran: ni de constantes ni de propiedades; y en app/config/ tampoco los valores por defecto de los
 * parámetros (pueden ser de configuración), ni en ningún sitio el de un parámetro secreto (AtlasSecrets::parameterName():
 * por su nombre o por #[\SensitiveParameter]).
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SymbolIndex
{
    /**
     * Sube cuando cambia lo que extract() devuelve: lo guardado con otra versión se vuelve a leer entero.
     */
    const FORMAT_VERSION = 4;

    const KIND_CLASS = 'class';
    const KIND_INTERFACE = 'interface';
    const KIND_TRAIT = 'trait';
    const KIND_ENUM = 'enum';
    const KIND_ANONYMOUS_CLASS = 'anonymous-class';
    const KIND_METHOD = 'method';
    const KIND_PROPERTY = 'property';
    const KIND_CONSTANT = 'constant';
    const KIND_CASE = 'case';
    const KIND_FUNCTION = 'function';
    const KIND_CLOSURE = 'closure';
    const KIND_ARROW = 'arrow';
    const KIND_GLOBAL_CONSTANT = 'global-constant';

    const TYPE_KINDS = [self::KIND_CLASS, self::KIND_INTERFACE, self::KIND_TRAIT, self::KIND_ENUM, self::KIND_ANONYMOUS_CLASS];

    /**
     * Una carpeta cuyos valores no se copian al índice, ni como valor por defecto de un parámetro.
     */
    const NO_VALUES_PREFIX = 'app/config/';

    /**
     * El prefijo que separa del código un trozo de cadena de un solo signo (se quita al leer texto).
     */
    const TEXT_MARK = "\0";

    /**
     * El prefijo de las marcas del mapa del código.
     */
    const MARK_PREFIX = '@pcsphp-';

    /**
     * El grupo de una marca `@pcsphp-texto`, sin delimitadores y con /u: lo usan MARK_PATTERNS y TextIndex::parseMark().
     */
    const TEXT_GROUP_PATTERN = '[\w.-]+';

    /**
     * Los tipos de marca de la gramática y la forma de cada valor. `llama` y `roles` nombran símbolos con su `\` inicial.
     */
    const MARK_PATTERNS = [
        'llama' => '/^\\\\[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*(?:::[A-Za-z_]\w*)?$/',
        'roles' => '/^\\\\[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*::[A-Za-z_]\w*$/',
        'ruta' => '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/',
        'flujo' => '/^[a-z0-9-]+$/',
        'escribe' => '/^[A-Za-z_][\w.]*$/',
        'lee' => '/^[A-Za-z_][\w.]*$/',
        'opcion' => '/^[\w.-]+$/',
        'texto' => '/^' . self::TEXT_GROUP_PATTERN . '(?:\s*›\s*\S.*)?$/u',
        'escucha' => '/^[\w.:\\\\-]+$/',
    ];

    /**
     * Marcas con el mismo prefijo que NO son de esta gramática: la de dueño de los archivos de configuración.
     */
    const FOREIGN_MARK_TYPES = ['config'];

    const MODIFIERS = [T_PUBLIC => 'public', T_PROTECTED => 'protected', T_PRIVATE => 'private', T_STATIC => 'static', T_ABSTRACT => 'abstract', T_FINAL => 'final', T_READONLY => 'readonly', T_VAR => 'public'];

    /**
     * @var \PhpToken[]
     */
    private array $tokens;

    private int $count;

    /**
     * @var array<int,int> índice de un `(`, `[`, `{`, `#[` o `${`/`{$` => índice de su cierre
     */
    private array $match = [];

    /**
     * @var array<int,int> índice de un cierre => índice de su apertura
     */
    private array $opener = [];

    /**
     * @var array<int,int> índice del nombre de una llamada => su posición en $this->calls (para las encadenadas)
     */
    private array $callAt = [];

    /**
     * @var array<int,array<string,string>> posición del símbolo de una función => [variable => clase] de los `@var` de su docblock
     */
    private array $docVars = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $marks = [];

    /**
     * @var array<int,int> posición de una llamada en $this->calls => el token de readCalls() que la produjo
     */
    private array $callToken = [];

    private int $currentToken = 0;

    /**
     * @var array<int,string> índice del token => espacio de nombres en vigor
     */
    private array $namespaceAt = [];

    /**
     * @var array<int,array{classes:array<string,string>,functions:array<string,string>}> por tramo de espacio de nombres
     */
    private array $usesByBlock = [];

    /**
     * @var array<int,int> índice del token => tramo de espacio de nombres
     */
    private array $blockAt = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $symbols = [];

    /**
     * @var array<int,array{start:int,end:int,symbol:int}> los ámbitos con cuerpo (tipos y funciones), por posición
     */
    private array $scopes = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $calls = [];

    /**
     * @var array<int,array{line:int,reason:string}>
     */
    private array $unindexed = [];

    /**
     * @var array<string,int> identificadores anónimos ya usados => cuántos
     */
    private array $anonymousIds = [];

    private string $file;

    private bool $withValues;

    /**
     * @param string $code
     * @param string $file Relativo a la raíz del índice (en src/app, relativo a src/).
     */
    private function __construct(string $code, string $file)
    {
        $this->tokens = \PhpToken::tokenize($code);
        $this->count = count($this->tokens);
        foreach ($this->tokens as $token) {
            //Un trozo de cadena interpolada que es solo «(» o «;» no es código: se marca para que no se lea como tal.
            if ($token->is([T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML]) && mb_strlen($token->text) === 1 && !ctype_alnum($token->text)) {
                $token->text = self::TEXT_MARK . $token->text;
            }
        }
        $this->file = $file;
        $this->withValues = !str_starts_with($file, self::NO_VALUES_PREFIX);
    }

    /**
     * Las declaraciones y las llamadas en bruto de un archivo.
     *
     * @param string $code
     * @param string $file Relativo a la raíz del índice.
     * @return array{symbols:array<int,array<string,mixed>>,calls:array<int,array<string,mixed>>,unindexed:array<int,array{line:int,reason:string}>}
     */
    public static function extract(string $code, string $file): array
    {
        $index = self::read($code, $file);
        return ['symbols' => $index->symbols, 'calls' => $index->calls, 'unindexed' => $index->unindexed];
    }

    /**
     * Las marcas de un archivo: tipo, valores, línea, las líneas de la sentencia a la que se aplican, el símbolo que las
     * contiene o declara, el error si está mal formada y, las de llamada, cuántas llamadas dinámicas anotan.
     *
     * @param string $code
     * @param string $file Relativo a la raíz del índice.
     * @return array<int,array<string,mixed>>
     */
    public static function marks(string $code, string $file): array
    {
        return self::read($code, $file)->marks;
    }

    /**
     * @param string $code
     * @param string $file
     * @return self
     */
    private static function read(string $code, string $file): self
    {
        $index = new self($code, $file);
        $index->matchBrackets();
        $index->readNamespaces();
        $index->readDeclarations();
        $index->readMembers();
        $index->readCalls();
        $index->readMarks();
        return $index;
    }

    /**
     * Una línea de comentario como marca: null si no empieza por el prefijo o es de otra gramática (FOREIGN_MARK_TYPES);
     * si no, su tipo, sus valores y el error si el tipo no existe o un valor no tiene la forma de su tipo.
     *
     * @param string $line
     * @return array{type:string,values:string[],error:?string,text:string}|null
     */
    public static function parseMarkLine(string $line): ?array
    {
        $line = trim((string) preg_replace('#^\s*(?:/\*\*?|\*(?!/)|//|\#)\s*#', '', $line));
        $line = trim((string) preg_replace('#\*/$#', '', $line));
        if (!str_starts_with($line, self::MARK_PREFIX)) {
            return null;
        }
        $rest = mb_substr($line, mb_strlen(self::MARK_PREFIX));
        $type = (string) preg_replace('/\s.*$/s', '', $rest);
        if (in_array($type, self::FOREIGN_MARK_TYPES, true)) {
            return null;
        }
        //Se valida lo escrito; lo que se guarda e imprime va sin caracteres de control (un ESC falsearía la terminal).
        $mark = ['type' => self::printable($type), 'values' => [], 'error' => null, 'text' => self::printable($line)];
        $pattern = self::MARK_PATTERNS[$type] ?? null;
        if ($pattern === null) {
            $mark['error'] = 'tipo desconocido «' . $mark['type'] . '»';
            return $mark;
        }
        $raw = trim(mb_substr($rest, mb_strlen($type)));
        if ($raw === '') {
            $mark['error'] = 'sin valor';
            return $mark;
        }
        //La clave de un texto puede llevar comas: `@pcsphp-texto grupo › clave` es un solo valor.
        $values = $type === 'texto' ? [$raw] : array_map('trim', explode(',', $raw));
        foreach ($values as $value) {
            if (preg_match($pattern, $value) !== 1) {
                $mark['error'] = 'valor mal formado «' . self::printable($value) . '»';
                break;
            }
        }
        $mark['values'] = array_map(fn(string $value): string => self::printable($value), $values);
        return $mark;
    }

    /**
     * Un texto sin caracteres de control, para imprimirlo.
     *
     * @param string $text
     * @return string
     */
    public static function printable(string $text): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/', '', $text);
    }

    //──── Estructura ───────────────────────────────────────────────────────────────────────────────

    /**
     * Empareja cada apertura con su cierre: `(`/`)`, `[`/`]`, `{`/`}` (también `{$` y `${` de las cadenas) y `#[`/`]`.
     *
     * @return void
     */
    private function matchBrackets(): void
    {
        $stack = [];
        for ($i = 0; $i < $this->count; $i++) {
            $token = $this->tokens[$i];
            $text = $token->text;
            if ($text === '(' || $text === '[' || $text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $stack[] = $i;
                continue;
            }
            if ($text === ')' || $text === ']' || $text === '}') {
                $open = array_pop($stack);
                if ($open !== null) {
                    $this->match[$open] = $i;
                    $this->opener[$i] = $open;
                }
            }
        }
    }

    /**
     * El espacio de nombres y los `use` en vigor en cada token (un archivo puede tener varios `namespace`).
     *
     * @return void
     */
    private function readNamespaces(): void
    {
        $namespace = '';
        $block = 0;
        $this->usesByBlock[0] = ['classes' => [], 'functions' => []];
        $depth = 0;
        for ($i = 0; $i < $this->count; $i++) {
            $token = $this->tokens[$i];
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            } elseif ($token->is(T_NAMESPACE)) {
                $next = $this->next($i);
                //`namespace\Foo` es un nombre relativo, no una declaración.
                if ($next !== null && !$this->tokens[$next]->is(T_NS_SEPARATOR) && !$this->tokens[$next]->is(T_NAME_RELATIVE)) {
                    $namespace = $next !== null && $this->tokens[$next]->is([T_STRING, T_NAME_QUALIFIED]) ? $this->tokens[$next]->text : '';
                    $block++;
                    $this->usesByBlock[$block] = ['classes' => [], 'functions' => []];
                }
            } elseif ($token->is(T_USE) && $depth === 0 || ($token->is(T_USE) && $depth === 1 && $this->bracedNamespaceAt($i))) {
                $previous = $this->previous($i);
                if ($previous === null || $this->tokens[$previous]->text !== ')') {
                    $this->readUse($i, $block);
                }
            }
            $this->namespaceAt[$i] = $namespace;
            $this->blockAt[$i] = $block;
        }
    }

    /**
     * Si la posición está dentro de un `namespace X { … }` de primer nivel.
     *
     * @param int $index
     * @return bool
     */
    private function bracedNamespaceAt(int $index): bool
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if ($this->tokens[$i]->is(T_NAMESPACE)) {
                $open = $this->nextText($i, '{', ';');
                return $open !== null && $this->tokens[$open]->text === '{' && ($this->match[$open] ?? $this->count) > $index;
            }
        }
        return false;
    }

    /**
     * Un `use` de importación: clases (y alias), `use function` y `use const` (este último no se guarda).
     *
     * @param int $index
     * @param int $block
     * @return void
     */
    private function readUse(int $index, int $block): void
    {
        $next = $this->next($index);
        if ($next === null) {
            return;
        }
        $kind = 'classes';
        if ($this->tokens[$next]->is(T_FUNCTION)) {
            $kind = 'functions';
            $index = $next;
        } elseif ($this->tokens[$next]->is(T_CONST)) {
            return;
        }
        $uses = [];
        TokenIndex::readUseStatement($this->tokens, $index, $uses);
        foreach ($uses as $alias => $full) {
            $this->usesByBlock[$block][$kind][$alias] = $full;
        }
    }

    /**
     * Las clases importadas en vigor en una posición (alias en minúsculas => nombre completo).
     *
     * @param int $index
     * @return array<string,string>
     */
    private function classUses(int $index): array
    {
        return $this->usesByBlock[$this->blockAt[$index] ?? 0]['classes'] ?? [];
    }

    /**
     * Resuelve un nombre de clase escrito en una posición, como PHP.
     *
     * @param string $name
     * @param int $index
     * @return string
     */
    private function resolveClass(string $name, int $index): string
    {
        return TokenIndex::resolveClass($name, $this->namespaceAt[$index] ?? '', $this->classUses($index));
    }

    //──── Declaraciones ────────────────────────────────────────────────────────────────────────────

    /**
     * Los tipos, las funciones con nombre, las closures, las arrow functions y las constantes globales, con su tramo.
     *
     * @return void
     */
    private function readDeclarations(): void
    {
        for ($i = 0; $i < $this->count; $i++) {
            $token = $this->tokens[$i];
            if ($token->is(T_ATTRIBUTE)) {
                //Lo de dentro de un atributo no declara ni llama (se lee como texto al declarar lo que acompaña).
                $i = $this->match[$i] ?? $i;
                continue;
            }
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $this->readType($i);
                continue;
            }
            if ($token->is(T_FUNCTION)) {
                $previous = $this->previous($i);
                if ($previous !== null && $this->tokens[$previous]->is(T_USE)) {
                    continue;
                }
                $this->readFunction($i);
                continue;
            }
            if ($token->is(T_FN)) {
                $this->readArrow($i);
                continue;
            }
            if ($token->is(T_CONST) && $this->typeAt($i) === null && $this->functionAt($i) === null) {
                $this->readGlobalConstant($i);
            }
        }
        usort($this->scopes, fn(array $a, array $b): int => $a['start'] <=> $b['start'] ?: $b['end'] <=> $a['end']);
    }

    /**
     * @param int $index El índice de class, interface, trait o enum.
     * @return void
     */
    private function readType(int $index): void
    {
        $previous = $this->previous($index);
        if ($previous !== null && $this->tokens[$previous]->is(T_DOUBLE_COLON)) {
            return;
        }
        $next = $this->next($index);
        if ($this->tokens[$index]->is(T_ENUM) && ($next === null || !$this->tokens[$next]->is(T_STRING))) {
            return;
        }
        $anonymous = false;
        for ($j = $previous; $j !== null && $this->tokens[$j]->is([T_READONLY, T_FINAL, T_ABSTRACT]); $j = $this->previous($j)) {
        }
        if ($j !== null && $this->tokens[$j]->text === ']' && $this->openerOf($j) !== null && $this->tokens[(int) $this->openerOf($j)]->is(T_ATTRIBUTE)) {
            $j = $this->previous((int) $this->openerOf($j));
        }
        if ($j !== null && $this->tokens[$j]->is(T_NEW)) {
            $anonymous = true;
        }
        $open = $this->nextText($index, '{');
        if ($open === null || !isset($this->match[$open])) {
            $this->unindexed[] = ['line' => $this->tokens[$index]->line, 'reason' => 'un tipo sin cuerpo entre llaves'];
            return;
        }
        $kind = match (true) {
            $anonymous => self::KIND_ANONYMOUS_CLASS,
            $this->tokens[$index]->is(T_INTERFACE) => self::KIND_INTERFACE,
            $this->tokens[$index]->is(T_TRAIT) => self::KIND_TRAIT,
            $this->tokens[$index]->is(T_ENUM) => self::KIND_ENUM,
            default => self::KIND_CLASS,
        };
        $header = $anonymous ? $this->skipGroup($this->next($index)) : $next;
        $name = $anonymous ? null : ($next !== null ? $this->tokens[$next]->text : null);
        $extends = [];
        $implements = [];
        $backing = null;
        $mode = null;
        for ($j = (int) $header + 1; $j < $open; $j++) {
            $token = $this->tokens[$j];
            if ($token->isIgnorable()) {
                continue;
            }
            if ($token->is(T_EXTENDS)) {
                $mode = 'extends';
            } elseif ($token->is(T_IMPLEMENTS)) {
                $mode = 'implements';
            } elseif ($token->text === ':' && $kind === self::KIND_ENUM) {
                $mode = 'backing';
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
                if ($mode === 'extends') {
                    $extends[] = $this->resolveClass($token->text, $j);
                } elseif ($mode === 'implements') {
                    $implements[] = $this->resolveClass($token->text, $j);
                } elseif ($mode === 'backing') {
                    $backing = $token->text;
                }
            }
        }
        $namespace = $this->namespaceAt[$index] ?? '';
        $id = $anonymous ? $this->anonymousId($this->tokens[$index]->line) : ltrim($namespace . '\\' . $name, '\\');
        $symbol = [
            'id' => $id,
            'kind' => $kind,
            'name' => $name ?? 'class@anonymous',
            'line' => $this->tokens[$index]->line,
            'endLine' => $this->tokens[$this->match[$open]]->line,
            'namespace' => $namespace,
            //Una interfaz puede extender varias; una clase, una.
            'extends' => $kind === self::KIND_INTERFACE ? null : ($extends[0] ?? null),
            'implements' => $kind === self::KIND_INTERFACE ? $extends : $implements,
            'traits' => [],
            'traitRules' => [],
            'modifiers' => $this->modifiersBefore($index),
            'summary' => $this->summaryBefore($index),
            'attributes' => $this->attributesBefore($index),
        ];
        if ($backing !== null) {
            $symbol['backingType'] = $backing;
        }
        $this->addScope($symbol, $open, $this->match[$open]);
    }

    /**
     * Una función con nombre (método o global) o una closure.
     *
     * @param int $index El índice de `function`.
     * @return void
     */
    private function readFunction(int $index): void
    {
        $next = $this->next($index);
        $byReference = false;
        if ($next !== null && $this->tokens[$next]->text === '&') {
            $byReference = true;
            $next = $this->next($next);
        }
        if ($next === null) {
            return;
        }
        $named = $this->tokens[$next]->text !== '(';
        $paramsOpen = $named ? $this->next($next) : $next;
        if ($paramsOpen === null || $this->tokens[$paramsOpen]->text !== '(' || !isset($this->match[$paramsOpen])) {
            $this->unindexed[] = ['line' => $this->tokens[$index]->line, 'reason' => 'una función sin lista de parámetros legible'];
            return;
        }
        $paramsClose = $this->match[$paramsOpen];
        $after = $this->next($paramsClose);
        $uses = [];
        if (!$named && $after !== null && $this->tokens[$after]->is(T_USE)) {
            $useOpen = $this->next($after);
            if ($useOpen !== null && isset($this->match[$useOpen])) {
                for ($j = $useOpen + 1; $j < $this->match[$useOpen]; $j++) {
                    if ($this->tokens[$j]->is(T_VARIABLE)) {
                        $uses[] = $this->tokens[$j]->text;
                    }
                }
                $after = $this->next($this->match[$useOpen]);
            }
        }
        $returnType = null;
        if ($after !== null && $this->tokens[$after]->text === ':') {
            $end = $this->nextText($after, '{', ';');
            $returnType = $end !== null ? $this->text($after + 1, $end) : null;
            $after = $end;
        }
        $type = $this->typeAt($index);
        $function = $this->functionAt($index);
        $isMethod = $named && $type !== null && ($function === null || $this->scopes[$function]['start'] < $this->scopes[$type]['start']);
        $namespace = $this->namespaceAt[$index] ?? '';
        $typeId = $type !== null ? (string) $this->symbols[$this->scopes[$type]['symbol']]['id'] : null;
        $tags = self::docTags($this->docBefore($index) ?? '');
        $params = $this->readParams($paramsOpen, $paramsClose);
        foreach ($params as $position => $param) {
            //Un `@param` cuenta si el tipo nativo no da una clase: sin tipo, `mixed` u `object`.
            $docType = $tags['params'][(string) $param['name']] ?? null;
            if (!isset($param['classType']) && $docType !== null && in_array(strtolower((string) $param['type']), ['', 'mixed', 'object'], true)) {
                $class = $this->docClass($docType, $index, $typeId);
                if ($class !== null) {
                    $params[$position]['classType'] = $class;
                    $params[$position]['classTypeFrom'] = 'docblock';
                }
            }
        }
        $returnClass = $returnType !== null ? $this->docClass($returnType, $index, $typeId) : null;
        $returnClassFrom = $returnClass !== null ? 'nativo' : null;
        $returnLate = $returnClass !== null && $returnType !== null && self::isLateType($returnType);
        //Como con `@param`: el `@return` solo cuenta si el nativo falta o es `mixed` u `object`.
        if ($returnClass === null && $tags['return'] !== null && in_array(strtolower(ltrim((string) $returnType, '?')), ['', 'mixed', 'object'], true)) {
            $returnClass = $this->docClass($tags['return'], $index, $typeId);
            $returnClassFrom = $returnClass !== null ? 'docblock' : null;
            $returnLate = $returnClass !== null && self::isLateType($tags['return']);
        }
        if ($isMethod && $type !== null) {
            $owner = $this->symbols[$this->scopes[$type]['symbol']]['id'];
            $id = $owner . '::' . $this->tokens[$next]->text;
            $kind = self::KIND_METHOD;
        } elseif ($named) {
            $id = '\\' . ltrim($namespace . '\\' . $this->tokens[$next]->text, '\\');
            $kind = self::KIND_FUNCTION;
        } else {
            $id = $this->anonymousId($this->tokens[$index]->line);
            $kind = self::KIND_CLOSURE;
        }
        $hasBody = $after !== null && $this->tokens[$after]->text === '{' && isset($this->match[$after]);
        $end = $hasBody ? $this->match[$after] : ($after ?? $paramsClose);
        $symbol = [
            'id' => $id,
            'kind' => $kind,
            'name' => $named ? $this->tokens[$next]->text : '{closure}',
            'line' => $this->tokens[$index]->line,
            'endLine' => $this->tokens[$end]->line,
            'namespace' => $namespace,
            'modifiers' => $this->modifiersBefore($index),
            'byReference' => $byReference,
            'params' => $params,
            'returnType' => $returnType,
            'returnClass' => $returnClass,
            'returnClassFrom' => $returnClassFrom,
            'returnLate' => $returnLate,
            'summary' => $this->summaryBefore($index),
            'attributes' => $this->attributesBefore($index),
        ];
        $this->docVars[count($this->symbols)] = $this->docVarClasses($tags['vars'], $index, $typeId);
        if ($isMethod && $type !== null) {
            $symbol['owner'] = $this->symbols[$this->scopes[$type]['symbol']]['id'];
        }
        if ($kind === self::KIND_FUNCTION) {
            $symbol['conditional'] = $this->insideBlock($index);
        }
        if ($kind === self::KIND_CLOSURE) {
            $symbol['uses'] = $uses;
        }
        if ($hasBody) {
            $this->addScope($symbol, $paramsOpen, $end);
        } else {
            $this->symbols[] = $symbol;
        }
        if ($isMethod && $type !== null && strtolower($this->tokens[$next]->text) === '__construct') {
            $this->readPromoted($paramsOpen, $paramsClose, (string) $this->symbols[$this->scopes[$type]['symbol']]['id']);
        }
    }

    /**
     * Una arrow function: su cuerpo es la expresión tras `=>`, hasta la coma, el punto y coma o el cierre que la contiene.
     *
     * @param int $index El índice de `fn`.
     * @return void
     */
    private function readArrow(int $index): void
    {
        $paramsOpen = $this->next($index);
        if ($paramsOpen !== null && $this->tokens[$paramsOpen]->text === '&') {
            $paramsOpen = $this->next($paramsOpen);
        }
        if ($paramsOpen === null || $this->tokens[$paramsOpen]->text !== '(' || !isset($this->match[$paramsOpen])) {
            $this->unindexed[] = ['line' => $this->tokens[$index]->line, 'reason' => 'una arrow function sin parámetros legibles'];
            return;
        }
        $paramsClose = $this->match[$paramsOpen];
        $arrow = $this->nextText($paramsClose, '=>');
        if ($arrow === null) {
            return;
        }
        $returnType = null;
        $colon = $this->next($paramsClose);
        if ($colon !== null && $this->tokens[$colon]->text === ':') {
            $returnType = $this->text($colon + 1, $arrow);
        }
        $end = $arrow;
        for ($j = $arrow + 1; $j < $this->count; $j++) {
            $text = $this->tokens[$j]->text;
            if (isset($this->match[$j])) {
                $end = $this->match[$j];
                $j = $this->match[$j];
                continue;
            }
            if ($text === ',' || $text === ';' || $text === ')' || $text === ']' || $text === '}' || $this->tokens[$j]->is(T_DOUBLE_ARROW)) {
                break;
            }
            if (!$this->tokens[$j]->isIgnorable()) {
                $end = $j;
            }
        }
        $symbol = [
            'id' => $this->anonymousId($this->tokens[$index]->line),
            'kind' => self::KIND_ARROW,
            'name' => '{arrow}',
            'line' => $this->tokens[$index]->line,
            'endLine' => $this->tokens[$end]->line,
            'namespace' => $this->namespaceAt[$index] ?? '',
            'modifiers' => $this->modifiersBefore($index),
            'byReference' => false,
            'params' => $this->readParams($paramsOpen, $paramsClose),
            'returnType' => $returnType,
            'summary' => '',
            'attributes' => $this->attributesBefore($index),
        ];
        $this->addScope($symbol, $paramsOpen, $end);
    }

    /**
     * `const NOMBRE = …;` fuera de un tipo: una constante del espacio de nombres.
     *
     * @param int $index
     * @return void
     */
    private function readGlobalConstant(int $index): void
    {
        $namespace = $this->namespaceAt[$index] ?? '';
        foreach ($this->constantNames($index) as [$name, $line]) {
            $this->symbols[] = ['id' => '\\' . ltrim($namespace . '\\' . $name, '\\'), 'kind' => self::KIND_GLOBAL_CONSTANT, 'name' => $name, 'line' => $line, 'endLine' => $this->tokens[$this->statementEnd($index)]->line, 'namespace' => $namespace, 'summary' => $this->summaryBefore($index)];
        }
    }

    //──── Miembros ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Lo que se declara en el cuerpo de un tipo y no es un método: propiedades, constantes, casos y `use` de traits.
     *
     * @return void
     */
    private function readMembers(): void
    {
        foreach ($this->scopes as $scope) {
            $type = $this->symbols[$scope['symbol']];
            if (!in_array($type['kind'], self::TYPE_KINDS, true)) {
                continue;
            }
            $statementStart = $scope['start'] + 1;
            for ($i = $scope['start'] + 1; $i < $scope['end']; $i++) {
                $token = $this->tokens[$i];
                if ($token->isIgnorable()) {
                    continue;
                }
                if ($token->is(T_FUNCTION)) {
                    //El método es un ámbito: se salta entero (su cuerpo o hasta su `;` si es abstracto).
                    $i = $this->memberEnd($i);
                    $statementStart = $i + 1;
                    continue;
                }
                if (isset($this->match[$i]) && !$token->is(T_ATTRIBUTE)) {
                    $i = $this->match[$i];
                    continue;
                }
                if ($token->is(T_ATTRIBUTE)) {
                    $i = $this->match[$i] ?? $i;
                    continue;
                }
                if ($token->text === ';' || $token->text === '}') {
                    $statementStart = $i + 1;
                    continue;
                }
                if ($token->is(T_CONST)) {
                    foreach ($this->constantNames($i) as [$name, $line]) {
                        $this->symbols[] = ['id' => $type['id'] . '::' . $name, 'kind' => self::KIND_CONSTANT, 'name' => $name, 'owner' => $type['id'], 'line' => $line, 'endLine' => $this->tokens[$this->statementEnd($i)]->line, 'modifiers' => $this->modifiersBefore($i), 'summary' => $this->summaryBefore($i), 'attributes' => $this->attributesBefore($i)];
                    }
                    $i = $this->statementEnd($i);
                    $statementStart = $i + 1;
                    continue;
                }
                if ($token->is(T_CASE)) {
                    $name = $this->next($i);
                    if ($name !== null) {
                        $this->symbols[] = ['id' => $type['id'] . '::' . $this->tokens[$name]->text, 'kind' => self::KIND_CASE, 'name' => $this->tokens[$name]->text, 'owner' => $type['id'], 'line' => $this->tokens[$name]->line, 'endLine' => $this->tokens[$this->statementEnd($i)]->line, 'modifiers' => [], 'summary' => $this->summaryBefore($i), 'attributes' => $this->attributesBefore($i)];
                    }
                    $i = $this->statementEnd($i);
                    $statementStart = $i + 1;
                    continue;
                }
                if ($token->is(T_USE)) {
                    $i = $this->readTraitUse($i, $scope['symbol']);
                    $statementStart = $i + 1;
                    continue;
                }
                if ($token->is(T_VARIABLE)) {
                    $i = $this->readProperties($statementStart, $i, $type['id']);
                    $statementStart = $i + 1;
                }
            }
        }
    }

    /**
     * Las propiedades de una sentencia (`public ?int $a = 1, $b;`) desde su primera variable.
     *
     * @param int $statementStart
     * @param int $first La primera variable.
     * @param string $owner
     * @return int El índice del `;` que la cierra.
     */
    private function readProperties(int $statementStart, int $first, string $owner): int
    {
        $modifiers = [];
        $typeStart = null;
        for ($j = $statementStart; $j < $first; $j++) {
            $token = $this->tokens[$j];
            if ($token->isIgnorable() || $token->is(T_ATTRIBUTE)) {
                if ($token->is(T_ATTRIBUTE)) {
                    $j = $this->match[$j] ?? $j;
                }
                continue;
            }
            if (isset(self::MODIFIERS[$token->id])) {
                $modifiers[] = self::MODIFIERS[$token->id];
                continue;
            }
            $typeStart ??= $j;
        }
        $type = $typeStart !== null ? $this->text($typeStart, $first) : null;
        $classType = $type !== null && $typeStart !== null ? $this->classTypeOf($type, $typeStart) : null;
        $end = $this->statementEnd($first);
        $anchor = $typeStart ?? $first;
        $classTypeFrom = $classType !== null ? 'nativo' : null;
        $tags = $classType === null && in_array(strtolower((string) $type), ['', 'mixed', 'object'], true) ? self::docTags($this->docBefore($anchor) ?? '') : null;
        $variables = 0;
        for ($j = $first; $j < $end; $j++) {
            if (isset($this->match[$j])) {
                $j = $this->match[$j];
            } elseif ($this->tokens[$j]->is(T_VARIABLE)) {
                $variables++;
            }
        }
        $summary = $this->summaryBefore($anchor);
        $attributes = $this->attributesBefore($anchor);
        $depth = 0;
        for ($j = $first; $j < $end; $j++) {
            $token = $this->tokens[$j];
            if (isset($this->match[$j])) {
                $j = $this->match[$j];
                continue;
            }
            if ($token->is(T_VARIABLE) && $depth === 0) {
                //El `@var` con nombre es de esa propiedad; sin nombre, solo si la sentencia declara una.
                $docType = $tags !== null ? ($tags['vars'][$token->text] ?? ($variables === 1 ? $tags['var'] : null)) : null;
                $ownClass = $docType !== null ? $this->docClass($docType, $j, $owner) : $classType;
                $ownFrom = $docType !== null ? ($ownClass !== null ? 'docblock' : null) : $classTypeFrom;
                $this->symbols[] = ['id' => $owner . '::' . $token->text, 'kind' => self::KIND_PROPERTY, 'name' => mb_substr($token->text, 1), 'owner' => $owner, 'line' => $token->line, 'endLine' => $this->tokens[$end]->line, 'modifiers' => $modifiers, 'type' => $type, 'classType' => $ownClass, 'classTypeFrom' => $ownFrom, 'promoted' => false, 'summary' => $summary, 'attributes' => $attributes];
                //Lo que sigue hasta la coma es su valor por defecto: no es otra propiedad.
                for ($k = $j + 1; $k < $end; $k++) {
                    if (isset($this->match[$k])) {
                        $k = $this->match[$k];
                        continue;
                    }
                    if ($this->tokens[$k]->text === ',') {
                        break;
                    }
                }
                $j = $k;
            }
        }
        return $end;
    }

    /**
     * Las propiedades promovidas del constructor.
     *
     * @param int $open
     * @param int $close
     * @param string $owner
     * @return void
     */
    private function readPromoted(int $open, int $close, string $owner): void
    {
        foreach ($this->paramSpans($open, $close) as [$start, $end]) {
            $modifiers = [];
            $variable = null;
            for ($j = $start; $j < $end; $j++) {
                if ($this->tokens[$j]->is(T_ATTRIBUTE)) {
                    $j = $this->match[$j] ?? $j;
                    continue;
                }
                if (isset(self::MODIFIERS[$this->tokens[$j]->id])) {
                    $modifiers[] = self::MODIFIERS[$this->tokens[$j]->id];
                }
                if ($this->tokens[$j]->is(T_VARIABLE)) {
                    $variable = $j;
                    break;
                }
            }
            if ($modifiers === [] || $variable === null) {
                continue;
            }
            $param = $this->readParam($start, $end);
            $this->symbols[] = ['id' => $owner . '::' . $this->tokens[$variable]->text, 'kind' => self::KIND_PROPERTY, 'name' => mb_substr($this->tokens[$variable]->text, 1), 'owner' => $owner, 'line' => $this->tokens[$variable]->line, 'endLine' => $this->tokens[$variable]->line, 'modifiers' => $modifiers, 'type' => $param['type'], 'classType' => $param['classType'] ?? null, 'classTypeFrom' => isset($param['classType']) ? 'nativo' : null, 'promoted' => true, 'summary' => '', 'attributes' => $param['attributes']];
        }
    }

    /**
     * `use A, B { A::x insteadof B; B::x as y; }` dentro de un tipo.
     *
     * @param int $index
     * @param int $symbol
     * @return int El índice que cierra la sentencia.
     */
    private function readTraitUse(int $index, int $symbol): int
    {
        for ($j = $index + 1; $j < $this->count; $j++) {
            $token = $this->tokens[$j];
            if ($token->text === ';') {
                return $j;
            }
            if ($token->text === '{') {
                $close = $this->match[$j] ?? $j;
                $rules = trim((string) preg_replace('/\s+/', ' ', $this->text($j + 1, $close)));
                foreach (array_filter(array_map('trim', explode(';', $rules))) as $rule) {
                    $this->symbols[$symbol]['traitRules'][] = $rule;
                }
                return $close;
            }
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $this->symbols[$symbol]['traits'][] = $this->resolveClass($token->text, $j);
            }
        }
        return $this->count - 1;
    }

    //──── Llamadas ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Cada llamada de cada cuerpo, en bruto: lo escrito con los nombres resueltos; CallGraph decide a quién llama.
     *
     * @return void
     */
    private function readCalls(): void
    {
        $stack = [];
        $next = 0;
        $scopes = $this->scopes;
        $scopeCount = count($scopes);
        $localTypes = [];
        //Las asignaciones con un `@var` justo encima: conservan su tipo.
        $docAssigned = [];
        for ($i = 0; $i < $this->count; $i++) {
            $this->currentToken = $i;
            while ($stack !== [] && $scopes[end($stack)]['end'] < $i) {
                array_pop($stack);
            }
            while ($next < $scopeCount && $scopes[$next]['start'] <= $i) {
                $stack[] = $next;
                $next++;
            }
            $token = $this->tokens[$i];
            if ($token->is(T_DOC_COMMENT) && $stack !== [] && !in_array($this->symbols[$this->scopes[$stack[count($stack) - 1]]['symbol']]['kind'], self::TYPE_KINDS, true)) {
                //`/** @var Clase $v */` dentro de una función; sin variable, la de la asignación que sigue.
                $owner = $this->fromSymbol($stack);
                $tags = self::docTags($token->text);
                $assigned = $this->next($i);
                $equals = $assigned !== null ? $this->next($assigned) : null;
                if ($tags['var'] !== null && $assigned !== null && $this->tokens[$assigned]->is(T_VARIABLE) && $equals !== null && $this->tokens[$equals]->text === '=') {
                    $tags['vars'][$this->tokens[$assigned]->text] ??= $tags['var'];
                }
                $ownerID = $owner['id'] ?? null;
                foreach ($owner !== null ? $this->docVarClasses($tags['vars'], $i, $owner['owner']) : [] as $variable => $class) {
                    $localTypes[(string) $ownerID][$variable] = $class;
                }
                if ($assigned !== null && isset($tags['vars'][$this->tokens[$assigned]->text])) {
                    $docAssigned[$assigned] = true;
                }
                continue;
            }
            if ($token->isIgnorable()) {
                continue;
            }
            if ($token->is(T_ATTRIBUTE)) {
                $i = $this->match[$i] ?? $i;
                continue;
            }
            $from = $this->fromSymbol($stack);
            if ($token->is(T_VARIABLE) && $from !== null) {
                //`$x = new Clase` en la misma función: el tipo de $x para sus llamadas.
                $equals = $this->next($i);
                $new = $equals !== null && $this->tokens[$equals]->text === '=' ? $this->next($equals) : null;
                $class = $new !== null && $this->tokens[$new]->is(T_NEW) ? $this->next($new) : null;
                if ($class !== null && $this->tokens[$class]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE]) && !in_array(strtolower($this->tokens[$class]->text), ['class', 'static', 'self', 'parent'], true)) {
                    $localTypes[$from['id']][$token->text] = $this->resolveClass($this->tokens[$class]->text, $class);
                } elseif ($new !== null && !isset($docAssigned[$i])) {
                    //Reasignada sin `new` ni `@var` encima: su tipo ya no se sabe (tampoco el del parámetro).
                    $localTypes[$from['id']][$token->text] = '';
                }
            }
            if ($token->is(T_NEW)) {
                $this->readNew($i, $from, $stack);
                continue;
            }
            if ($token->is(T_DOUBLE_COLON)) {
                $this->readStaticCall($i, $from, $stack);
                continue;
            }
            if ($token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                $this->readObjectCall($i, $from, $stack, $localTypes);
                continue;
            }
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
                $this->readFunctionCall($i, $from);
                continue;
            }
            if ($token->is(T_VARIABLE) || $token->text === ')' || $token->text === ']') {
                //`$fn(`, `($a)(`, `$x[0](`: una llamada dinámica.
                $open = $this->next($i);
                $previous = $this->previous($i);
                $afterOperator = $previous !== null && $this->tokens[$previous]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_FN, T_NEW]);
                if ($open !== null && $this->tokens[$open]->text === '(' && !$afterOperator && $from !== null && ($token->is(T_VARIABLE) || $this->invokesResult($i))) {
                    $this->addCall($from, ['kind' => 'dynamic', 'form' => $token->is(T_VARIABLE) ? $token->text . '(…)' : 'expresión(…)', 'line' => $token->line]);
                }
            }
        }
    }

    /**
     * @param int $index El índice de `new`.
     * @param array{id:string,owner:?string,ownerParent:?string,inTrait:bool}|null $from
     * @param int[] $stack
     * @return void
     */
    private function readNew(int $index, ?array $from, array $stack): void
    {
        if ($from === null) {
            return;
        }
        $class = $this->next($index);
        if ($class === null) {
            return;
        }
        $token = $this->tokens[$class];
        $line = $this->tokens[$index]->line;
        if ($token->is([T_CLASS, T_READONLY, T_FINAL, T_ABSTRACT, T_ATTRIBUTE])) {
            //`new class`: la clase anónima que empieza aquí.
            $anonymous = null;
            foreach ($this->symbols as $symbol) {
                if ($symbol['kind'] === self::KIND_ANONYMOUS_CLASS && $symbol['line'] >= $line && ($anonymous === null || $symbol['line'] < $anonymous['line'])) {
                    $anonymous = $symbol;
                }
            }
            $this->addCall($from, ['kind' => 'new', 'class' => $anonymous['id'] ?? null, 'written' => 'new class', 'line' => $line]);
            return;
        }
        if ($token->is(T_STATIC) || ($token->is(T_STRING) && in_array(strtolower($token->text), ['self', 'parent'], true))) {
            $special = strtolower($token->text);
            $resolved = $special === 'parent' ? $from['ownerParent'] : $from['owner'];
            $this->addCall($from, ['kind' => 'new', 'class' => $resolved, 'written' => 'new ' . $token->text, 'line' => $line, 'late' => $special === 'static']);
            return;
        }
        if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
            $this->addCall($from, ['kind' => 'new', 'class' => $this->resolveClass($token->text, $class), 'written' => 'new ' . $token->text, 'line' => $line]);
            return;
        }
        $this->addCall($from, ['kind' => 'dynamic', 'form' => 'new ' . $token->text . '…', 'line' => $line]);
    }

    /**
     * `Clase::metodo(`, `self::`, `static::`, `parent::`, y `Clase::metodo(...)` (callable de primera clase).
     *
     * @param int $index El índice de `::`.
     * @param array{id:string,owner:?string,ownerParent:?string,inTrait:bool}|null $from
     * @param int[] $stack
     * @return void
     */
    private function readStaticCall(int $index, ?array $from, array $stack): void
    {
        if ($from === null) {
            return;
        }
        $left = $this->previous($index);
        $right = $this->next($index);
        if ($left === null || $right === null) {
            return;
        }
        $open = $this->next($right);
        $isCall = $open !== null && $this->tokens[$open]->text === '(';
        $rightToken = $this->tokens[$right];
        $line = $rightToken->line;
        if ($rightToken->is(T_VARIABLE) || $rightToken->text === '{') {
            //`Clase::$m(` o `Clase::{$m}(`; `Clase::$propiedad` sin paréntesis no es una llamada.
            $afterName = $rightToken->text === '{' ? $this->next($this->match[$right] ?? $right) : $open;
            if ($afterName !== null && $this->tokens[$afterName]->text === '(') {
                $this->addCall($from, ['kind' => 'dynamic', 'form' => $this->tokens[$left]->text . '::' . ($rightToken->text === '{' ? '{…}' : $rightToken->text) . '(…)', 'line' => $line]);
            }
            return;
        }
        if (!$isCall || !$rightToken->is(T_STRING)) {
            return;
        }
        $callable = $this->isFirstClassCallable((int) $open);
        $leftToken = $this->tokens[$left];
        $written = $leftToken->text . '::' . $rightToken->text;
        $lower = strtolower($leftToken->text);
        $this->callAt[$right] = count($this->calls);
        if ($leftToken->is(T_STATIC) || $lower === 'self') {
            $this->addCall($from, ['kind' => 'static', 'class' => $from['owner'], 'method' => $rightToken->text, 'written' => $written, 'line' => $line, 'callable' => $callable, 'late' => $leftToken->is(T_STATIC), 'inTrait' => $from['inTrait']]);
            return;
        }
        if ($lower === 'parent') {
            $this->addCall($from, ['kind' => 'static', 'class' => $from['ownerParent'], 'method' => $rightToken->text, 'written' => $written, 'line' => $line, 'callable' => $callable, 'parent' => true, 'inTrait' => $from['inTrait']]);
            return;
        }
        if ($leftToken->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
            $this->addCall($from, ['kind' => 'static', 'class' => $this->resolveClass($leftToken->text, $left), 'method' => $rightToken->text, 'written' => $written, 'line' => $line, 'callable' => $callable]);
            return;
        }
        //`$obj::metodo(`, `$clase::metodo(`: la clase la da una variable.
        $this->addCall($from, ['kind' => 'by-name', 'method' => $rightToken->text, 'written' => $written, 'line' => $line, 'callable' => $callable]);
    }

    /**
     * `$this->metodo(`, `$this->prop->metodo(`, `$x->metodo(`, `$x?->metodo(`, `$obj->$metodo(`.
     *
     * @param int $index El índice de `->` o `?->`.
     * @param array{id:string,owner:?string,ownerParent:?string,inTrait:bool}|null $from
     * @param int[] $stack
     * @param array<string,array<string,string>> $localTypes
     * @return void
     */
    private function readObjectCall(int $index, ?array $from, array $stack, array $localTypes): void
    {
        if ($from === null) {
            return;
        }
        $right = $this->next($index);
        if ($right === null) {
            return;
        }
        $open = $this->next($right);
        $isCall = $open !== null && $this->tokens[$open]->text === '(';
        $rightToken = $this->tokens[$right];
        $line = $rightToken->line;
        if ($rightToken->is(T_VARIABLE) || $rightToken->text === '{') {
            //`$obj->$m(` o `$obj->{$m}(`: solo si de verdad se llama (sin paréntesis es leer una propiedad).
            $afterName = $rightToken->text === '{' ? $this->next($this->match[$right] ?? $right) : $open;
            if ($afterName !== null && $this->tokens[$afterName]->text === '(') {
                $this->addCall($from, ['kind' => 'dynamic', 'form' => '->' . ($rightToken->text === '{' ? '{…}' : $rightToken->text) . '(…)', 'line' => $line]);
            }
            return;
        }
        if (!$isCall || !$rightToken->is(T_STRING)) {
            return;
        }
        $callable = $this->isFirstClassCallable((int) $open);
        $method = $rightToken->text;
        $this->callAt[$right] = count($this->calls);
        $left = $this->previous($index);
        $leftToken = $left !== null ? $this->tokens[$left] : null;
        $before = $left !== null ? $this->previous($left) : null;
        $chained = $before !== null && $this->tokens[$before]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]);
        if ($leftToken !== null && $leftToken->is(T_VARIABLE) && $leftToken->text === '$this' && !$chained) {
            $this->addCall($from, ['kind' => 'this', 'class' => $from['owner'], 'method' => $method, 'written' => '$this->' . $method, 'line' => $line, 'callable' => $callable, 'inTrait' => $from['inTrait']]);
            return;
        }
        if ($leftToken !== null && $leftToken->is(T_STRING) && $before !== null && $this->tokens[$before]->is(T_OBJECT_OPERATOR)) {
            $thisToken = $this->previous($before);
            if ($thisToken !== null && $this->tokens[$thisToken]->text === '$this') {
                $prior = $this->previous($thisToken);
                if ($prior === null || !$this->tokens[$prior]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
                    $this->addCall($from, ['kind' => 'this-property', 'class' => $from['owner'], 'property' => $leftToken->text, 'method' => $method, 'written' => '$this->' . $leftToken->text . '->' . $method, 'line' => $line, 'callable' => $callable]);
                    return;
                }
            }
        }
        if ($leftToken !== null && $leftToken->is(T_VARIABLE) && !$chained) {
            $local = $localTypes[$from['id']][$leftToken->text] ?? null;
            $type = $local === null ? $this->parameterType($stack, $leftToken->text) : ($local !== '' ? $local : null);
            $this->addCall($from, ['kind' => 'variable', 'variable' => $leftToken->text, 'type' => $type, 'method' => $method, 'written' => $leftToken->text . '->' . $method, 'line' => $line, 'callable' => $callable]);
            return;
        }
        if ($leftToken !== null && $left !== null && $leftToken->text === ')' && ($opener = $this->openerOf($left)) !== null) {
            //`algo(…)->m(`: el objeto es lo que devuelve la llamada anterior (CallGraph mira su tipo de retorno).
            $name = $this->previous($opener);
            $newClass = null;
            if ($name !== null && ($beforeName = $this->previous($name)) !== null && $this->tokens[$beforeName]->is(T_NEW)) {
                //`new Clase(…)->m(`: el paréntesis es la lista de argumentos del `new`.
                $newClass = $name;
            } elseif ($name !== null && isset($this->callAt[$name])) {
                $this->addCall($from, ['kind' => 'chain', 'after' => $this->callAt[$name], 'method' => $method, 'written' => '…->' . $method, 'line' => $line, 'callable' => $callable]);
                return;
            } elseif ($name === null || !($this->tokens[$name]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_VARIABLE, T_STATIC]) || in_array($this->tokens[$name]->text, [')', ']', '}'], true))) {
                //`(new Clase(…))->m(`: el paréntesis agrupa, y lo de dentro es solo el `new`.
                $new = $this->next($opener);
                $candidate = $new !== null && $this->tokens[$new]->is(T_NEW) ? $this->next($new) : null;
                $after = $candidate !== null ? $this->next($candidate) : null;
                if ($after !== null && $this->tokens[$after]->text === '(' && isset($this->match[$after])) {
                    $after = $this->next($this->match[$after]);
                }
                $newClass = $after === $left ? $candidate : null;
            }
            if ($newClass !== null && $this->tokens[$newClass]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC])) {
                $special = strtolower($this->tokens[$newClass]->text);
                $type = in_array($special, ['self', 'static'], true) ? $from['owner'] : ($special === 'parent' ? $from['ownerParent'] : $this->resolveClass($this->tokens[$newClass]->text, $newClass));
                $this->addCall($from, ['kind' => 'variable', 'variable' => 'new', 'type' => $type, 'method' => $method, 'written' => '(new …)->' . $method, 'line' => $line, 'callable' => $callable]);
                return;
            }
        }
        $this->addCall($from, ['kind' => 'by-name', 'method' => $method, 'written' => '…->' . $method, 'line' => $line, 'callable' => $callable]);
    }

    /**
     * `funcion(`, `Ns\funcion(`, `\funcion(`, y `funcion(...)`; también `call_user_func` con lo que recibe.
     *
     * @param int $index
     * @param array{id:string,owner:?string,ownerParent:?string,inTrait:bool}|null $from
     * @return void
     */
    private function readFunctionCall(int $index, ?array $from): void
    {
        if ($from === null) {
            return;
        }
        $open = $this->next($index);
        if ($open === null || $this->tokens[$open]->text !== '(') {
            return;
        }
        $previous = $this->previous($index);
        if ($previous !== null && $this->tokens[$previous]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST, T_USE, T_INSTANCEOF, T_FN, T_GOTO])) {
            return;
        }
        if ($previous !== null && $this->tokens[$previous]->text === '&' && ($pp = $this->previous($previous)) !== null && $this->tokens[$pp]->is(T_FUNCTION)) {
            return;
        }
        $name = $this->tokens[$index]->text;
        $lower = strtolower($name);
        if (in_array($lower, ['self', 'parent', 'static'], true)) {
            return;
        }
        $namespace = $this->namespaceAt[$index] ?? '';
        $functionUses = $this->usesByBlock[$this->blockAt[$index] ?? 0]['functions'] ?? [];
        if (str_starts_with($name, '\\')) {
            $candidates = [ltrim($name, '\\')];
        } elseif (str_starts_with($lower, 'namespace\\')) {
            $candidates = [ltrim($namespace . '\\' . mb_substr($name, 10), '\\')];
        } elseif (str_contains($name, '\\')) {
            $candidates = [TokenIndex::resolveClass($name, $namespace, $this->classUses($index))];
        } elseif (isset($functionUses[$lower])) {
            $candidates = [$functionUses[$lower]];
        } else {
            $candidates = array_values(array_unique(array_filter([$namespace !== '' ? $namespace . '\\' . $name : '', $name])));
        }
        $call = ['kind' => 'function', 'candidates' => $candidates, 'written' => $name, 'line' => $this->tokens[$index]->line, 'callable' => $this->isFirstClassCallable($open)];
        $this->callAt[$index] = count($this->calls);
        $this->addCall($from, $call);
        if (in_array($lower, ['call_user_func', 'call_user_func_array'], true)) {
            $this->readCallUserFunc($open, $from);
        }
    }

    /**
     * Lo que recibe `call_user_func`: una cadena literal o `[Clase::class, 'metodo']` se resuelven; lo demás es dinámico.
     *
     * @param int $open
     * @param array{id:string,owner:?string,ownerParent:?string,inTrait:bool} $from
     * @return void
     */
    private function readCallUserFunc(int $open, array $from): void
    {
        $first = $this->next($open);
        if ($first === null) {
            return;
        }
        $line = $this->tokens[$first]->line;
        $token = $this->tokens[$first];
        $after = $this->next($first);
        $alone = $after !== null && in_array($this->tokens[$after]->text, [',', ')'], true);
        if ($token->is(T_CONSTANT_ENCAPSED_STRING) && $alone) {
            $inner = mb_substr($token->text, 1, -1);
            //Entre comillas simples solo \\ y \' son escapes: `'Ns\tool'` no lleva un tabulador.
            $literal = trim(str_starts_with($token->text, "'") ? str_replace(['\\\\', "\\'"], ['\\', "'"], $inner) : stripcslashes($inner));
            if (str_contains($literal, '::')) {
                [$class, $method] = explode('::', $literal, 2);
                $this->addCall($from, ['kind' => 'static', 'class' => ltrim($class, '\\'), 'method' => $method, 'written' => "call_user_func('{$literal}')", 'line' => $line, 'callable' => true]);
            } elseif ($literal !== '') {
                $this->addCall($from, ['kind' => 'function', 'candidates' => [ltrim($literal, '\\')], 'written' => "call_user_func('{$literal}')", 'line' => $line, 'callable' => true]);
            }
            return;
        }
        if ($token->text === '[' && isset($this->match[$first])) {
            $parts = [];
            for ($j = $first + 1; $j < $this->match[$first]; $j++) {
                if (!$this->tokens[$j]->isIgnorable()) {
                    $parts[] = $j;
                }
            }
            //[Clase::class, 'metodo']
            if (count($parts) === 5 && $this->tokens[$parts[1]]->is(T_DOUBLE_COLON) && strtolower($this->tokens[$parts[2]]->text) === 'class' && $this->tokens[$parts[3]]->text === ',' && $this->tokens[$parts[4]]->is(T_CONSTANT_ENCAPSED_STRING)) {
                $classToken = $this->tokens[$parts[0]];
                $class = in_array(strtolower($classToken->text), ['self', 'static'], true) || $classToken->is(T_STATIC) ? $from['owner'] : $this->resolveClass($classToken->text, $parts[0]);
                $this->addCall($from, ['kind' => 'static', 'class' => $class, 'method' => mb_substr($this->tokens[$parts[4]]->text, 1, -1), 'written' => 'call_user_func([…::class, …])', 'line' => $line, 'callable' => true]);
                return;
            }
        }
        $this->addCall($from, ['kind' => 'dynamic', 'form' => 'call_user_func(' . $token->text . '…)', 'line' => $line]);
    }

    //──── Marcas ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Las marcas de los comentarios, con la sentencia a la que se aplican; las de llamada anotan sus llamadas dinámicas.
     *
     * @return void
     */
    private function readMarks(): void
    {
        for ($i = 0; $i < $this->count; $i++) {
            $token = $this->tokens[$i];
            if (!$token->is([T_COMMENT, T_DOC_COMMENT]) || !str_contains($token->text, self::MARK_PREFIX)) {
                continue;
            }
            foreach (preg_split('/\R/', $token->text) ?: [] as $offset => $text) {
                $mark = self::parseMarkLine($text);
                if ($mark === null) {
                    continue;
                }
                [$first, $last] = $this->markTarget($i);
                $start = $this->tokens[$first]->line;
                $end = $this->tokens[$last]->line + substr_count($this->tokens[$last]->text, "\n");
                $mark['line'] = $token->line + $offset;
                $mark['target'] = [$start, $end];
                $mark['symbol'] = $this->markSymbol($first, $start, $end);
                if ($mark['type'] === 'llama' && $mark['error'] === null) {
                    $mark['applied'] = $this->annotateCalls($first, $last, $mark['values']);
                }
                $this->marks[] = $mark;
            }
        }
    }

    /**
     * Los tokens [primero, último] de lo que marca un comentario: si cierra código en su línea, la última sentencia o
     * elemento de esa línea; si no, la sentencia o el elemento (de un arreglo, de unos argumentos) que sigue. De una
     * estructura de control o de una declaración, solo su cabecera.
     *
     * @param int $comment
     * @return array{0:int,1:int}
     */
    private function markTarget(int $comment): array
    {
        $line = $this->tokens[$comment]->line;
        $previous = $this->previous($comment);
        if ($previous !== null && $this->tokens[$previous]->line + substr_count($this->tokens[$previous]->text, "\n") === $line) {
            return $this->trailingTarget($previous) ?? [$comment, $comment];
        }
        $first = $this->next($comment);
        if ($first === null) {
            return [$comment, $comment];
        }
        $token = $this->tokens[$first];
        $end = $first;
        if ($token->is([T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_CATCH, T_DECLARE])) {
            $open = $this->next($first);
            $end = $open !== null && isset($this->match[$open]) ? $this->match[$open] : $first;
        } elseif ($token->is([T_ELSE, T_TRY, T_DO, T_FINALLY])) {
            $end = $first;
        } elseif ($token->is([T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_ABSTRACT, T_FINAL, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY, T_VAR, T_CONST, T_CASE, T_ATTRIBUTE])
            || ($token->is(T_STATIC) && ($after = $this->next($first)) !== null && !$this->tokens[$after]->is(T_DOUBLE_COLON))) {
            $end = $this->nextText($first, '{', ';') ?? $first;
        } else {
            for ($j = $first; $j < $this->count; $j++) {
                if (isset($this->match[$j])) {
                    $end = $this->match[$j];
                    $j = $this->match[$j];
                    continue;
                }
                $text = $this->tokens[$j]->text;
                if ($text === ';' || $text === ',' || $this->tokens[$j]->is(T_CLOSE_TAG)) {
                    break;
                }
                if ($text === '}' || $text === ')' || $text === ']') {
                    break;
                }
                if (!$this->tokens[$j]->isIgnorable()) {
                    $end = $j;
                }
            }
        }
        return [$first, $end];
    }

    /**
     * Lo que marca un comentario al final de una línea: la sentencia o el elemento que acaba en $last (si acaba en un
     * bloque `{…}`, solo su cabecera), hacia atrás hasta un `;`, una `,`, una llave o el paréntesis que lo contiene.
     *
     * @param int $last
     * @return array{0:int,1:int}|null
     */
    private function trailingTarget(int $last): ?array
    {
        $text = $this->tokens[$last]->text;
        if ($text === ';' || $text === ',') {
            $last = $this->previous($last);
        } elseif ($text === '}' && ($open = $this->openerOf($last)) !== null) {
            $last = $this->previous($open);
        } elseif ($text === '{') {
            $last = $this->previous($last);
        }
        if ($last === null) {
            return null;
        }
        $first = $last;
        for ($j = $last; $j >= 0; $j--) {
            $token = $this->tokens[$j];
            if ($token->isIgnorable()) {
                continue;
            }
            if (in_array($token->text, [')', ']', '}'], true) && ($open = $this->openerOf($j)) !== null) {
                $first = $open;
                $j = $open;
                continue;
            }
            if (in_array($token->text, [';', ',', '{', '}', '(', '['], true) || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                break;
            }
            $first = $j;
        }
        return [$first, $last];
    }

    /**
     * El símbolo de una marca: el que se declara en su sentencia (no una closure) o, si no, el que la contiene.
     *
     * @param int $anchor
     * @param int $start
     * @param int $end
     * @return string
     */
    private function markSymbol(int $anchor, int $start, int $end): string
    {
        foreach ($this->symbols as $symbol) {
            if (!in_array($symbol['kind'], [self::KIND_CLOSURE, self::KIND_ARROW], true) && $symbol['line'] >= $start && $symbol['line'] <= $end) {
                return (string) $symbol['id'];
            }
        }
        $inside = $this->functionAt($anchor) ?? $this->typeAt($anchor);
        return $inside !== null ? (string) $this->symbols[$this->scopes[$inside]['symbol']]['id'] : $this->file;
    }

    /**
     * Anota con sus destinos las llamadas dinámicas de esos tokens (también un `new` cuya clase no se lee).
     *
     * @param int $first
     * @param int $last
     * @param string[] $targets
     * @return int Cuántas anotó.
     */
    private function annotateCalls(int $first, int $last, array $targets): int
    {
        $annotated = 0;
        foreach ($this->calls as $position => $call) {
            $dynamic = $call['kind'] === 'dynamic' || ($call['kind'] === 'new' && !is_string($call['class'] ?? null));
            $at = $this->callToken[$position] ?? -1;
            if ($dynamic && $at >= $first && $at <= $last) {
                $this->calls[$position]['annotated'] = array_values(array_unique([...(is_array($call['annotated'] ?? null) ? $call['annotated'] : []), ...$targets]));
                $annotated++;
            }
        }
        return $annotated;
    }

    /**
     * @param array{id:string,owner:?string,ownerParent:?string,inTrait:bool} $from
     * @param array<string,mixed> $call
     * @return void
     */
    private function addCall(array $from, array $call): void
    {
        $this->callToken[count($this->calls)] = $this->currentToken;
        $this->calls[] = ['from' => $from['id']] + $call;
    }

    /**
     * El símbolo que contiene la posición (la función más interna, o el archivo), con la clase que da $this y su padre.
     *
     * @param int[] $stack
     * @return array{id:string,owner:?string,ownerParent:?string,inTrait:bool}|null
     */
    private function fromSymbol(array $stack): ?array
    {
        $from = null;
        $owner = null;
        $ownerParent = null;
        $inTrait = false;
        foreach ($stack as $position) {
            $symbol = $this->symbols[$this->scopes[$position]['symbol']];
            if (in_array($symbol['kind'], self::TYPE_KINDS, true)) {
                $owner = $symbol['id'];
                $ownerParent = $symbol['extends'] ?? null;
                $inTrait = $symbol['kind'] === self::KIND_TRAIT;
                $from = null;
                continue;
            }
            //Una closure estática no tiene $this; una normal lo hereda del método que la contiene.
            $from = $symbol['id'];
        }
        return ['id' => $from ?? $this->file, 'owner' => $owner, 'ownerParent' => $ownerParent, 'inTrait' => $inTrait];
    }

    /**
     * El tipo de clase de un parámetro de la función más interna (o de las que la contienen, si la closure lo recibe por `use`).
     *
     * @param int[] $stack
     * @param string $variable
     * @return string|null
     */
    private function parameterType(array $stack, string $variable): ?string
    {
        foreach (array_reverse($stack) as $position) {
            $symbol = $this->symbols[$this->scopes[$position]['symbol']];
            if (in_array($symbol['kind'], self::TYPE_KINDS, true)) {
                return null;
            }
            foreach ($symbol['params'] ?? [] as $param) {
                if ($param['name'] === $variable) {
                    return $param['classType'] ?? null;
                }
            }
            if (isset($this->docVars[$this->scopes[$position]['symbol']][$variable])) {
                return $this->docVars[$this->scopes[$position]['symbol']][$variable];
            }
            if ($symbol['kind'] === self::KIND_CLOSURE && !in_array($variable, $symbol['uses'] ?? [], true)) {
                return null;
            }
        }
        return null;
    }

    //──── Parámetros, modificadores, docblock y atributos ─────────────────────────────────────────

    /**
     * @param int $open
     * @param int $close
     * @return array<int,array<string,mixed>>
     */
    private function readParams(int $open, int $close): array
    {
        $params = [];
        foreach ($this->paramSpans($open, $close) as [$start, $end]) {
            $params[] = $this->readParam($start, $end);
        }
        return $params;
    }

    /**
     * Los tramos [inicio, fin) de cada parámetro, separados por comas de primer nivel.
     *
     * @param int $open
     * @param int $close
     * @return array<int,array{0:int,1:int}>
     */
    private function paramSpans(int $open, int $close): array
    {
        $spans = [];
        $start = $open + 1;
        for ($j = $open + 1; $j < $close; $j++) {
            if (isset($this->match[$j])) {
                $j = $this->match[$j];
                continue;
            }
            if ($this->tokens[$j]->text === ',') {
                $spans[] = [$start, $j];
                $start = $j + 1;
            }
        }
        if ($this->text($start, $close) !== '') {
            $spans[] = [$start, $close];
        }
        return $spans;
    }

    /**
     * @param int $start
     * @param int $end
     * @return array<string,mixed>
     */
    private function readParam(int $start, int $end): array
    {
        $attributes = [];
        $modifiers = [];
        $typeStart = null;
        $typeEnd = null;
        $variable = null;
        $variadic = false;
        $byReference = false;
        $default = null;
        $sensitive = false;
        for ($j = $start; $j < $end; $j++) {
            $token = $this->tokens[$j];
            if ($token->isIgnorable()) {
                continue;
            }
            if ($token->is(T_ATTRIBUTE)) {
                $attributes[] = $this->text($j, ($this->match[$j] ?? $j) + 1);
                $sensitive = $sensitive || $this->namesSensitiveParameter($j, $this->match[$j] ?? $j);
                $j = $this->match[$j] ?? $j;
                continue;
            }
            if ($variable === null && isset(self::MODIFIERS[$token->id])) {
                $modifiers[] = self::MODIFIERS[$token->id];
                continue;
            }
            if ($variable === null && $token->is(T_ELLIPSIS)) {
                $variadic = true;
                $typeEnd ??= $j;
                continue;
            }
            if ($variable === null && ($token->text === '&' || $token->is([T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG]))) {
                $byReference = true;
                $typeEnd ??= $j;
                continue;
            }
            if ($token->is(T_VARIABLE) && $variable === null) {
                $variable = $token->text;
                $typeEnd ??= $j;
                continue;
            }
            if ($variable === null) {
                $typeStart ??= $j;
                continue;
            }
            if ($token->text === '=') {
                $default = $this->text($j + 1, $end);
                break;
            }
        }
        $type = $typeStart !== null && $typeEnd !== null && $typeEnd > $typeStart ? $this->text($typeStart, $typeEnd) : null;
        $param = [
            'name' => $variable ?? '',
            'type' => $type,
            'default' => $default !== null ? ($this->withValues && !AtlasSecrets::parameterName($variable ?? '', $sensitive) ? $default : '…') : null,
            'variadic' => $variadic,
            'byReference' => $byReference,
            'attributes' => $attributes,
        ];
        if ($modifiers !== []) {
            $param['promoted'] = $modifiers;
        }
        $classType = $type !== null ? $this->classTypeOf($type, $typeStart ?? $start) : null;
        if ($classType !== null) {
            $param['classType'] = $classType;
        }
        return $param;
    }

    /**
     * Si un grupo de atributos `#[…]` lleva #[\SensitiveParameter], entre otros o solo: escrito con barra, sin ella (con o
     * sin `use`; sin `use`, PHP lo leería en el espacio de nombres, pero se esconde igual) o con un alias importado.
     *
     * @param int $open El `#[`.
     * @param int $close Su `]`.
     * @return bool
     */
    private function namesSensitiveParameter(int $open, int $close): bool
    {
        $expectName = true;
        for ($j = $open + 1; $j < $close; $j++) {
            $token = $this->tokens[$j];
            if ($token->isIgnorable()) {
                continue;
            }
            if ($expectName && $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
                $written = ltrim($token->text, '\\');
                if (strcasecmp($written, AtlasSecrets::SENSITIVE_ATTRIBUTE) === 0 || strcasecmp(ltrim($this->resolveClass($token->text, $j), '\\'), AtlasSecrets::SENSITIVE_ATTRIBUTE) === 0) {
                    return true;
                }
            }
            $expectName = $token->text === ',';
            if (isset($this->match[$j])) {
                $j = $this->match[$j];
            }
        }
        return false;
    }

    /**
     * La clase de un tipo escrito, si es UNA clase (`Foo`, `?Foo`, `Foo|null`); null si es escalar o una unión de clases.
     *
     * @param string $type
     * @param int $index
     * @return string|null
     */
    private function classTypeOf(string $type, int $index): ?string
    {
        $parts = array_values(array_filter(explode('|', str_replace(['?', '(', ')', ' '], '', $type)), fn(string $part): bool => strtolower($part) !== 'null'));
        if (count($parts) !== 1 || str_contains($parts[0], '&')) {
            return null;
        }
        $builtin = ['int', 'float', 'string', 'bool', 'array', 'callable', 'iterable', 'object', 'mixed', 'void', 'never', 'false', 'true', 'self', 'static', 'parent'];
        if (in_array(strtolower($parts[0]), $builtin, true)) {
            return null;
        }
        return $this->resolveClass($parts[0], $index);
    }

    /**
     * Los modificadores escritos antes de una declaración (saltando los atributos).
     *
     * @param int $index
     * @return string[]
     */
    private function modifiersBefore(int $index): array
    {
        $modifiers = [];
        for ($j = $this->previous($index); $j !== null; $j = $this->previous($j)) {
            $token = $this->tokens[$j];
            if (isset(self::MODIFIERS[$token->id])) {
                array_unshift($modifiers, self::MODIFIERS[$token->id]);
                continue;
            }
            if ($token->text === ']' && ($open = $this->openerOf($j)) !== null && $this->tokens[$open]->is(T_ATTRIBUTE)) {
                $j = $open;
                continue;
            }
            break;
        }
        return array_values(array_unique($modifiers));
    }

    /**
     * Los atributos `#[…]` escritos antes de una declaración, como texto.
     *
     * @param int $index
     * @return string[]
     */
    private function attributesBefore(int $index): array
    {
        $attributes = [];
        for ($j = $this->previous($index); $j !== null; $j = $this->previous($j)) {
            $token = $this->tokens[$j];
            if (isset(self::MODIFIERS[$token->id])) {
                continue;
            }
            if ($token->text === ']' && ($open = $this->openerOf($j)) !== null && $this->tokens[$open]->is(T_ATTRIBUTE)) {
                array_unshift($attributes, trim((string) preg_replace('/\s+/', ' ', $this->text($open, $j + 1))));
                $j = $open;
                continue;
            }
            break;
        }
        return $attributes;
    }

    /**
     * La primera frase del docblock pegado a una declaración (saltando modificadores y atributos); '' si no hay.
     *
     * @param int $index
     * @return string
     */
    private function summaryBefore(int $index): string
    {
        $docblock = $this->docBefore($index);
        return $docblock !== null ? self::firstSentence($docblock) : '';
    }

    /**
     * El docblock pegado a una declaración (saltando modificadores y atributos), o null.
     *
     * @param int $index
     * @return string|null
     */
    private function docBefore(int $index): ?string
    {
        for ($j = $index - 1; $j >= 0; $j--) {
            $token = $this->tokens[$j];
            if ($token->is(T_WHITESPACE) || isset(self::MODIFIERS[$token->id]) || $token->is(T_NEW)) {
                continue;
            }
            if ($token->text === ']' && ($open = $this->openerOf($j)) !== null && $this->tokens[$open]->is(T_ATTRIBUTE)) {
                $j = $open;
                continue;
            }
            return $token->is(T_DOC_COMMENT) ? $token->text : null;
        }
        return null;
    }

    /**
     * Los tipos escritos en las etiquetas de un docblock: `@param T $v`, `@var T $v`, `@var T` (sin variable) y `@return T`.
     *
     * @param string $docblock
     * @return array{params:array<string,string>,vars:array<string,string>,var:?string,return:?string}
     */
    private static function docTags(string $docblock): array
    {
        $tags = ['params' => [], 'vars' => [], 'var' => null, 'return' => null];
        if ($docblock === '' || preg_match_all('/@(param|var|return)\s+([^\s*]+)(?:[ \t]+&?(?:\.\.\.)?(\$\w+))?/', $docblock, $found, \PREG_SET_ORDER) < 1) {
            return $tags;
        }
        foreach ($found as $tag) {
            $variable = $tag[3] ?? '';
            if ($tag[1] === 'param' && $variable !== '') {
                $tags['params'][$variable] ??= $tag[2];
            } elseif ($tag[1] === 'var' && $variable !== '') {
                $tags['vars'][$variable] ??= $tag[2];
            } elseif ($tag[1] === 'var') {
                $tags['var'] ??= $tag[2];
            } elseif ($tag[1] === 'return') {
                $tags['return'] ??= $tag[2];
            }
        }
        return $tags;
    }

    /**
     * La clase de un tipo escrito en un docblock o en una firma, si es UNA (`Foo`, `?Foo`, `Foo|null`, `\Ns\Foo`); self,
     * static y $this son la clase que lo declara. Null si es escalar, una unión, un arreglo o un genérico.
     *
     * @param string $type
     * @param int $index
     * @param string|null $owner
     * @return string|null
     */
    private function docClass(string $type, int $index, ?string $owner): ?string
    {
        if (preg_match('/^[\\\\\w|?$]+$/', $type) !== 1) {
            return null;
        }
        $parts = array_values(array_filter(explode('|', str_replace('?', '', $type)), fn(string $part): bool => $part !== '' && strtolower($part) !== 'null'));
        if (count($parts) === 1 && in_array(strtolower($parts[0]), ['self', 'static', '$this'], true)) {
            return $owner;
        }
        //Los pseudotipos de los docblocks no son clases.
        if (count($parts) !== 1 || in_array(strtolower($parts[0]), ['resource', 'scalar', 'numeric', 'number', 'double', 'integer', 'boolean', 'list', 'null'], true)) {
            return null;
        }
        return $this->classTypeOf($parts[0], $index);
    }

    /**
     * Si un tipo es self, static o $this: la clase de lo devuelto es la del receptor, no la que declara el método.
     *
     * @param string $type
     * @return bool
     */
    private static function isLateType(string $type): bool
    {
        $parts = array_values(array_filter(explode('|', str_replace('?', '', $type)), fn(string $part): bool => $part !== '' && strtolower($part) !== 'null'));
        return count($parts) === 1 && in_array(strtolower(trim($parts[0])), ['self', 'static', '$this'], true);
    }

    /**
     * Los `@var T $v` de un docblock de función que dan una clase.
     *
     * @param array<string,string> $vars
     * @param int $index
     * @param string|null $owner
     * @return array<string,string>
     */
    private function docVarClasses(array $vars, int $index, ?string $owner): array
    {
        $classes = [];
        foreach ($vars as $variable => $type) {
            $class = $this->docClass($type, $index, $owner);
            if ($class !== null) {
                $classes[$variable] = $class;
            }
        }
        return $classes;
    }

    /**
     * La primera frase de un docblock: lo de antes de la primera línea en blanco o de la primera etiqueta, hasta el primer
     * punto seguido de espacio.
     *
     * @param string $docblock
     * @return string
     */
    public static function firstSentence(string $docblock): string
    {
        $lines = preg_split('/\R/', $docblock) ?: [];
        $text = [];
        foreach ($lines as $line) {
            $line = trim((string) preg_replace('#^\s*(/\*\*|\*/|\*)?#', '', $line));
            $line = trim((string) preg_replace('#\*/$#', '', $line));
            if ($line === '' && $text !== []) {
                break;
            }
            if (str_starts_with($line, '@')) {
                break;
            }
            if ($line !== '') {
                $text[] = $line;
            }
        }
        $joined = implode(' ', $text);
        if (preg_match('/^(.+?[.!?])(\s|$)/u', $joined, $match) === 1) {
            return $match[1];
        }
        return $joined;
    }

    //──── Ayudas ───────────────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $symbol
     * @param int $start
     * @param int $end
     * @return void
     */
    private function addScope(array $symbol, int $start, int $end): void
    {
        $this->symbols[] = $symbol;
        $this->scopes[] = ['start' => $start, 'end' => $end, 'symbol' => count($this->symbols) - 1];
    }

    /**
     * Un identificador para lo anónimo: archivo:línea, y #2, #3… si en la misma línea hay más de uno.
     *
     * @param int $line
     * @return string
     */
    private function anonymousId(int $line): string
    {
        $base = $this->file . ':' . $line;
        $this->anonymousIds[$base] = ($this->anonymousIds[$base] ?? 0) + 1;
        return $this->anonymousIds[$base] === 1 ? $base : $base . '#' . $this->anonymousIds[$base];
    }

    /**
     * El ámbito de tipo más interno que contiene la posición (por su índice en $this->scopes), o null.
     *
     * @param int $index
     * @return int|null
     */
    private function typeAt(int $index): ?int
    {
        return $this->innermost($index, true);
    }

    /**
     * El ámbito de función más interno que contiene la posición, o null.
     *
     * @param int $index
     * @return int|null
     */
    private function functionAt(int $index): ?int
    {
        return $this->innermost($index, false);
    }

    /**
     * @param int $index
     * @param bool $types
     * @return int|null
     */
    private function innermost(int $index, bool $types): ?int
    {
        $found = null;
        foreach ($this->scopes as $position => $scope) {
            if ($scope['start'] < $index && $index < $scope['end']) {
                $isType = in_array($this->symbols[$scope['symbol']]['kind'], self::TYPE_KINDS, true);
                if ($isType === $types && ($found === null || $scope['start'] > $this->scopes[$found]['start'])) {
                    $found = $position;
                }
            }
        }
        return $found;
    }

    /**
     * Si la posición está dentro de un bloque `{ }` que no es de un tipo ni de una función (un `if`, por ejemplo).
     *
     * @param int $index
     * @return bool
     */
    private function insideBlock(int $index): bool
    {
        foreach ($this->match as $open => $close) {
            if ($open < $index && $index < $close && $this->tokens[$open]->text === '{') {
                $owned = false;
                foreach ($this->scopes as $scope) {
                    if ($scope['end'] === $close) {
                        $owned = true;
                    }
                }
                if (!$owned) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * El final de un miembro con `function`: el cierre de su cuerpo o su `;`.
     *
     * @param int $index
     * @return int
     */
    private function memberEnd(int $index): int
    {
        $open = $this->nextText($index, '(');
        if ($open === null || !isset($this->match[$open])) {
            return $index;
        }
        $end = $this->nextText($this->match[$open], '{', ';');
        if ($end === null) {
            return $this->count - 1;
        }
        return $this->tokens[$end]->text === '{' ? ($this->match[$end] ?? $end) : $end;
    }

    /**
     * Los nombres que declara un `const` (`const A = 1, B = 2;` y `const int A = 1;`).
     *
     * @param int $index
     * @return array<int,array{0:string,1:int}>
     */
    private function constantNames(int $index): array
    {
        $names = [];
        $end = $this->statementEnd($index);
        $expectName = true;
        for ($j = $index + 1; $j < $end; $j++) {
            $token = $this->tokens[$j];
            if (isset($this->match[$j])) {
                $j = $this->match[$j];
                continue;
            }
            if ($token->text === ',') {
                $expectName = true;
                continue;
            }
            if ($expectName && !$token->isIgnorable() && preg_match('/^[a-zA-Z_\x80-\xff][\w\x80-\xff]*$/', $token->text) === 1) {
                $next = $this->next($j);
                if ($next !== null && $this->tokens[$next]->text === '=') {
                    $names[] = [$token->text, $token->line];
                    $expectName = false;
                }
            }
        }
        return $names;
    }

    /**
     * El `;` que cierra la sentencia que empieza en la posición (saltando lo que va entre paréntesis o corchetes).
     *
     * @param int $index
     * @return int
     */
    private function statementEnd(int $index): int
    {
        for ($j = $index; $j < $this->count; $j++) {
            if (isset($this->match[$j]) && $j !== $index) {
                $j = $this->match[$j];
                continue;
            }
            if ($this->tokens[$j]->text === ';') {
                return $j;
            }
        }
        return $this->count - 1;
    }

    /**
     * Si un `)` o `]` seguido de `(` invoca lo que da la expresión (`$x[0](…)`, `f()(…)`, `(fn() => 1)()`) y no cierra la
     * cabecera de una declaración o de una estructura de control (`function (…)`, `if (…)`, `#[…]`).
     *
     * @param int $index
     * @return bool
     */
    private function invokesResult(int $index): bool
    {
        $open = $this->openerOf($index);
        if ($open === null || $this->tokens[$open]->is(T_ATTRIBUTE)) {
            return false;
        }
        if ($this->tokens[$index]->text === ']') {
            return true;
        }
        $before = $this->previous($open);
        if ($before === null) {
            return true;
        }
        $token = $this->tokens[$before];
        if ($token->is([T_FUNCTION, T_FN, T_USE, T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_CATCH, T_DECLARE, T_MATCH, T_ARRAY, T_LIST, T_ISSET, T_EMPTY, T_UNSET, T_EXIT, T_EVAL])) {
            return false;
        }
        //El nombre de una función o de un método que se declara: `function foo(…)`.
        $beforeName = $this->previous($before);
        return !($beforeName !== null && ($this->tokens[$beforeName]->is(T_FUNCTION) || $this->tokens[$beforeName]->text === '&'));
    }

    /**
     * Si una llamada es un callable de primera clase: `f(...)`.
     *
     * @param int $open
     * @return bool
     */
    private function isFirstClassCallable(int $open): bool
    {
        $inside = $this->next($open);
        $close = $inside !== null ? $this->next($inside) : null;
        return $inside !== null && $this->tokens[$inside]->is(T_ELLIPSIS) && $close !== null && $this->tokens[$close]->text === ')';
    }

    /**
     * @param int|null $index
     * @return int|null El índice tras el grupo entre paréntesis que empieza en $index, o $index si no lo es.
     */
    private function skipGroup(?int $index): ?int
    {
        if ($index !== null && $this->tokens[$index]->text === '(' && isset($this->match[$index])) {
            return $this->match[$index];
        }
        return $index !== null ? $this->previous($index) : null;
    }

    /**
     * @param int $close
     * @return int|null
     */
    private function openerOf(int $close): ?int
    {
        return $this->opener[$close] ?? null;
    }

    /**
     * El texto de los tokens [desde, hasta), con los espacios reducidos.
     *
     * @param int $from
     * @param int $to
     * @return string
     */
    private function text(int $from, int $to): string
    {
        $text = '';
        for ($j = $from; $j < $to && $j < $this->count; $j++) {
            if ($this->tokens[$j]->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }
            $text .= $this->tokens[$j]->text;
        }
        return trim((string) preg_replace('/\s+/', ' ', str_replace(self::TEXT_MARK, '', $text)));
    }

    /**
     * El siguiente token significativo cuyo texto es uno de los dados, saltando lo que va entre paréntesis.
     *
     * @param int $index
     * @param string ...$texts
     * @return int|null
     */
    private function nextText(int $index, string ...$texts): ?int
    {
        for ($j = $index + 1; $j < $this->count; $j++) {
            if (in_array($this->tokens[$j]->text, $texts, true)) {
                return $j;
            }
            if (($this->tokens[$j]->text === '(' || $this->tokens[$j]->is(T_ATTRIBUTE)) && isset($this->match[$j]) && !in_array('(', $texts, true)) {
                $j = $this->match[$j];
            }
        }
        return null;
    }

    /**
     * @param int $index
     * @return int|null
     */
    private function next(int $index): ?int
    {
        return TokenIndex::nextSignificant($this->tokens, $index);
    }

    /**
     * @param int $index
     * @return int|null
     */
    private function previous(int $index): ?int
    {
        return TokenIndex::previousSignificant($this->tokens, $index);
    }
}
