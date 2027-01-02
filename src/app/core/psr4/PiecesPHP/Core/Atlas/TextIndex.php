<?php

/**
 * TextIndex.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * TextIndex - Las peticiones de texto de interfaz en PHP del mapa del código (ADR 0091, R5), leídas por tokens sin
 * ejecutar nada: cada `__(`, `lang(` y `Config::i18n(` de src/app (sin vendor, pruebas ni caché), cada
 * `new NotificationMessage(` con argumentos con nombre (`langGroup:`, `titleKey:`, `bodyKey:`) y cada llamada a un
 * envoltorio (un método o una función que recibe la clave y llama a `__()` con un grupo fijo).
 *
 * El grupo se resuelve como literal, como `define()` o con Expression (constantes de clase por self, static o Clase,
 * variables asignadas en el método); la clave, si es literal (o una concatenación de literales y constantes).
 *
 * Cada petición lleva su PRECISIÓN:
 *  - «exacta»: grupo y clave se resuelven;
 *  - «envoltorio»: se pide a través de un envoltorio y se resuelve en el sitio que lo llama, por las aristas del grafo;
 *    la llamada interior del envoltorio va también como «envoltorio», con `delegated` y sin clave;
 *  - «anotada»: no se resuelve, pero una marca `@pcsphp-texto grupo` (clave literal) o `@pcsphp-texto grupo › clave` de
 *    su sentencia lo dice;
 *  - «por vista» (R6a): el grupo es una variable que la vista no asigna y que TODOS los sitios que la pintan dan como
 *    texto (ViewIndex); `groups` lista los grupos distintos, `group` es el primero y `via` los sitios ({site, at});
 *  - «grupo dinámico» y «clave dinámica»: ni lo uno ni lo otro, con su motivo (`reason`). Nunca se calla.
 * Lo que no se juzga (una NotificationMessage con posicionales, una llamada a un envoltorio que no se localiza en su
 * línea) va a `notSeen` con su motivo y cuenta en el universo como «no visto». Las llamadas dentro de las propias
 * funciones de traducción (`__`, `lang`, `Config::i18n`) son su definición: van a `definitions`, fuera del universo.
 *
 * API: TextIndex::build(CallGraph $graph, string $root, ?TokenIndex $tokens = null, ?array $views = null): array, con
 * `$root` la carpeta respecto de la que se nombran los archivos (src/ en la app), `$tokens` el índice de tokens de esa
 * misma src/ (sin él, solo se resuelven literales y `define`) y `$views` lo de ViewIndex::build() (sin él, nada es «por
 * vista»; de él solo se lee `bound[archivo][variable] = [{value?, site, from, at, reason?}]`). Devuelve un arreglo
 * serializable:
 *  - files: cuántos archivos PHP forman el universo; universe: cuántas peticiones (con las no vistas);
 *  - coverage: precisión => cuántas, con «no visto»; byForm: forma => cuántas;
 *  - requests: [{file, line, symbol, form, group, key, precision, groupFrom, keyFrom, reason?, via?, delegated?, whole?,
 *    mark?, groups?}]; `symbol` es el método, la función o la closure del grafo que la contiene, o el archivo;
 *  - unresolved: [{file, line, symbol, form, precision, reason}], las de grupo o clave dinámicos;
 *  - wrappers: [{id, file, line, group, groupFrom, groupParam, keyParam, keyName, callers}];
 *  - notSeen: [{file, line, symbol, form, reason}]; definitions: [{file, line, symbol, form}];
 *  - ambiguous: [{file, line, symbol, method, candidates, wrappers}], las llamadas «por nombre» cuyo nombre comparten un
 *    envoltorio y otros métodos: fuera del universo (no se sabe si piden un texto), pero contadas y listadas;
 *  - marks: [{file, line, text, group, key, error, applied}];
 *  - graph: el cotejo de las `__(` leídas por tokens con las aristas exactas del grafo hacia `\__`;
 *  - milliseconds.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class TextIndex
{
    const EXACT = 'exacta';
    const WRAPPER = 'envoltorio';
    const ANNOTATED = 'anotada';
    const VIEW = 'por vista';
    const DYNAMIC_GROUP = 'grupo dinámico';
    const DYNAMIC_KEY = 'clave dinámica';
    const NOT_SEEN = 'no visto';

    const PRECISIONS = [self::EXACT, self::WRAPPER, self::ANNOTATED, self::VIEW, self::DYNAMIC_GROUP, self::DYNAMIC_KEY];

    /**
     * Las precisiones que cuentan como resueltas en la cobertura y en el trinquete.
     */
    const RESOLVED = [self::EXACT, self::WRAPPER, self::ANNOTATED, self::VIEW];

    const FORM_TRANSLATE = '__';
    const FORM_LANG = 'lang';
    const FORM_I18N = 'Config::i18n';
    const FORM_NOTIFICATION = 'NotificationMessage';
    const FORM_WRAPPER = 'envoltorio';

    const CONFIG_CLASS = 'PiecesPHP\\Core\\Config';
    const NOTIFICATION_CLASS = 'PiecesPHP\\Notifications\\NotificationMessage';

    /**
     * Las funciones de traducción: id del grafo => forma, posición del grupo y de la clave, y sus nombres.
     */
    const ENTRY_POINTS = [
        '\\__' => ['form' => self::FORM_TRANSLATE, 'names' => ['type', 'message']],
        '\\lang' => ['form' => self::FORM_LANG, 'names' => ['type', 'message']],
        self::CONFIG_CLASS . '::i18n' => ['form' => self::FORM_I18N, 'names' => ['groupName', 'message']],
    ];

    const MARK_TYPE = 'texto';
    const MARK_SEPARATOR = '›';

    const MAX_DEPTH = 6;

    /**
     * Lo que delata en el texto de un archivo que puede tener algo que leer.
     */
    const FILE_FILTER = '/(?:\b(?:__|lang|i18n)\s*\(|NotificationMessage|define\s*\(|@pcsphp-texto)/i';

    private CallGraph $graph;

    private string $root;

    private ?TokenIndex $tokens;

    /**
     * @var array<string,array<string,mixed>>|null archivo => variable => sitios que la pintan (ViewIndex), o null sin vistas
     */
    private ?array $bound;

    /**
     * @var array<string,array{value:?string,reason:?string}> define => su valor o por qué no se sabe
     */
    private array $defines = [];

    /**
     * @var array<string,array<int,array{0:int,1:int,2:string,3:string}>>|null archivo => [línea, línea final, id, tipo]
     */
    private ?array $symbolsByFile = null;

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $requests = [];

    /**
     * @var array<string,array<string,mixed>> id => envoltorio
     */
    private array $wrappers = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $notSeen = [];

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $definitions = [];

    /**
     * @var array<int,array<string,mixed>> las llamadas «por nombre» que pueden ir a un envoltorio o a otro método
     */
    private array $ambiguous = [];

    /**
     * @var array<string,array<int,array<string,mixed>>> archivo => sus marcas de texto
     */
    private array $marks = [];

    private int $fileCount = 0;

    /**
     * @var array<string,int> archivo:línea => cuántas `__(` directas por tokens
     */
    private array $translateCalls = [];

    /**
     * @param CallGraph $graph
     * @param string $root
     * @param TokenIndex|null $tokens
     * @param array<string,mixed>|null $views
     */
    private function __construct(CallGraph $graph, string $root, ?TokenIndex $tokens, ?array $views)
    {
        $this->graph = $graph;
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->tokens = $tokens;
        $this->bound = $views !== null ? array_filter((array) ($views['bound'] ?? []), 'is_array') : null;
    }

    /**
     * Las peticiones de texto de los .php de `$root/app` (sin vendor, pruebas ni caché), con su cobertura.
     *
     * @param CallGraph $graph El grafo de los mismos archivos (AtlasStore), nombrados respecto de $root.
     * @param string $root La carpeta respecto de la que se nombran los archivos (src/ en la app).
     * @param TokenIndex|null $tokens El índice de tokens de esa misma carpeta, para Expression.
     * @param array<string,mixed>|null $views Lo de ViewIndex::build(), para el grupo que da quien pinta una vista.
     * @return array<string,mixed>
     */
    public static function build(CallGraph $graph, string $root, ?TokenIndex $tokens = null, ?array $views = null): array
    {
        $started = hrtime(true);
        $index = new self($graph, $root, $tokens, $views);
        $files = [];
        foreach ($index->phpFiles() as $file) {
            $index->fileCount++;
            $code = @file_get_contents($index->root . '/' . $file);
            if (is_string($code) && preg_match(self::FILE_FILTER, $code) === 1) {
                $files[$file] = str_contains($code, 'define');
            }
        }
        foreach ($files as $file => $hasDefine) {
            if ($hasDefine) {
                $index->readDefines($file);
            }
        }
        foreach (array_keys($files) as $file) {
            $index->scanFile($file);
        }
        $index->resolveWrapperCallers();
        return $index->result((hrtime(true) - $started) / 1e6);
    }

    //──── Construcción ────────────────────────────────────────────────────────────────────────────

    /**
     * @param float $milliseconds
     * @return array<string,mixed>
     */
    private function result(float $milliseconds): array
    {
        usort($this->requests, fn(array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
        $coverage = array_fill_keys(self::PRECISIONS, 0) + [self::NOT_SEEN => count($this->notSeen)];
        $byForm = [];
        $unresolved = [];
        foreach ($this->requests as $request) {
            $coverage[$request['precision']]++;
            $byForm[$request['form']] = ($byForm[$request['form']] ?? 0) + 1;
            if (in_array($request['precision'], [self::DYNAMIC_GROUP, self::DYNAMIC_KEY], true)) {
                $unresolved[] = ['file' => $request['file'], 'line' => $request['line'], 'symbol' => $request['symbol'], 'form' => $request['form'], 'precision' => $request['precision'], 'reason' => $request['reason'] ?? ''];
            }
        }
        ksort($byForm);
        $marks = [];
        foreach ($this->marks as $file => $list) {
            foreach ($list as $mark) {
                $marks[] = ['file' => $file, 'line' => $mark['line'], 'text' => $mark['text'], 'group' => $mark['group'], 'key' => $mark['key'], 'error' => $mark['error'], 'applied' => $mark['applied']];
            }
        }
        $wrappers = array_values($this->wrappers);
        usort($wrappers, fn(array $a, array $b): int => strcmp($a['id'], $b['id']));
        return [
            'files' => $this->fileCount,
            'universe' => count($this->requests) + count($this->notSeen),
            'coverage' => $coverage,
            'byForm' => $byForm,
            'requests' => $this->requests,
            'unresolved' => $unresolved,
            'wrappers' => $wrappers,
            'notSeen' => $this->notSeen,
            'definitions' => $this->definitions,
            'ambiguous' => $this->ambiguous,
            'marks' => $marks,
            'graph' => $this->graphCrossCheck(),
            'milliseconds' => round($milliseconds, 1),
        ];
    }

    /**
     * Los `define('NOMBRE', valor)` de un archivo; uno definido dos veces con valores distintos no se resuelve.
     *
     * @param string $file
     * @return void
     */
    private function readDefines(string $file): void
    {
        $data = $this->fileData($file);
        if ($data === null) {
            return;
        }
        $tokens = $data['tokens'];
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_STRING) || strtolower($token->text) !== 'define') {
                continue;
            }
            $before = TokenIndex::previousSignificant($tokens, $i);
            if ($before !== null && $tokens[$before]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW])) {
                continue;
            }
            $open = TokenIndex::nextSignificant($tokens, $i);
            if ($open === null || $tokens[$open]->text !== '(' || !isset($data['match'][$open])) {
                continue;
            }
            $arguments = $this->arguments($tokens, $data['match'], $open);
            $name = $arguments[0] ?? null;
            if ($name === null || count($name['positions']) !== 1 || !$tokens[$name['positions'][0]]->is(T_CONSTANT_ENCAPSED_STRING) || !isset($arguments[1])) {
                continue;
            }
            $constant = ltrim(self::unquote($tokens[$name['positions'][0]]->text), '\\');
            $value = $this->evaluate($file, $data, $arguments[1]['positions'], 0);
            $entry = ['value' => $value['value'], 'reason' => $value['reason']];
            if (isset($this->defines[$constant]) && $this->defines[$constant] !== $entry) {
                $entry = ['value' => null, 'reason' => "el define {$constant} tiene más de una definición con valores distintos"];
            }
            $this->defines[$constant] = $entry;
        }
    }

    /**
     * Las peticiones directas de un archivo y sus marcas de texto.
     *
     * @param string $file
     * @return void
     */
    private function scanFile(string $file): void
    {
        $data = $this->fileData($file);
        if ($data === null) {
            return;
        }
        $this->readMarks($file, $data);
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is(T_NEW)) {
                $this->notification($file, $data, $i);
                continue;
            }
            if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $name = strtolower(ltrim($token->text, '\\'));
            if ($name !== '__' && $name !== 'lang' && $name !== 'i18n') {
                continue;
            }
            $open = TokenIndex::nextSignificant($tokens, $i);
            if ($open === null || $tokens[$open]->text !== '(' || !isset($data['match'][$open])) {
                continue;
            }
            $before = TokenIndex::previousSignificant($tokens, $i);
            $entry = null;
            if ($name === 'i18n') {
                if ($before !== null && $tokens[$before]->is(T_DOUBLE_COLON) && $this->classBefore($data, $before) === self::CONFIG_CLASS) {
                    $entry = self::CONFIG_CLASS . '::i18n';
                }
            } elseif ($before === null || !$tokens[$before]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST])) {
                $namespace = self::namespaceAt($data, $i);
                //Una función con el mismo nombre en el espacio de nombres del archivo tapa a la global (PHP la prefiere).
                $shadow = $token->is(T_STRING) && $namespace !== '' ? $this->graph->symbol('\\' . $namespace . '\\' . $token->text) : null;
                if ($shadow === null || ($shadow['kind'] ?? null) !== SymbolIndex::KIND_FUNCTION) {
                    $entry = '\\' . $name;
                }
            }
            if ($entry === null) {
                continue;
            }
            $this->direct($file, $data, $i, $open, $entry);
        }
    }

    /**
     * Una llamada directa a una función de traducción.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $at El nombre de la llamada.
     * @param int $open
     * @param string $entry
     * @return void
     */
    private function direct(string $file, array $data, int $at, int $open, string $entry): void
    {
        $tokens = $data['tokens'];
        $line = $tokens[$at]->line;
        $spec = self::ENTRY_POINTS[$entry];
        $form = $spec['form'];
        $symbol = $this->symbolAt($file, $line);
        if ($form === self::FORM_TRANSLATE) {
            $this->translateCalls[$file . ':' . $line] = ($this->translateCalls[$file . ':' . $line] ?? 0) + 1;
        }
        if (isset(self::ENTRY_POINTS[$symbol['id']])) {
            $this->definitions[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol['id'], 'form' => $form];
            return;
        }
        $arguments = $this->arguments($tokens, $data['match'], $open);
        [$group, $key, $problem] = self::pick($arguments, $spec['names']);
        if ($problem !== null) {
            $this->notSeen[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol['id'], 'form' => $form, 'reason' => $problem];
            return;
        }
        $groupValue = $group !== null ? $this->evaluate($file, $data, $group['positions'], 0) : ['value' => null, 'from' => null, 'reason' => 'sin grupo'];
        $keyValue = $key !== null ? $this->evaluate($file, $data, $key['positions'], 0) : ['value' => null, 'from' => 'ninguna', 'reason' => null];
        $request = ['file' => $file, 'line' => $line, 'symbol' => $symbol['id'], 'form' => $form, 'group' => $groupValue['value'], 'key' => $keyValue['value'], 'precision' => self::EXACT, 'groupFrom' => $groupValue['from'], 'keyFrom' => $keyValue['from']];
        if ($key === null || ($keyValue['value'] === null && $keyValue['from'] === 'literal')) {
            $request['whole'] = true;
        }
        $keyKnown = $keyValue['value'] !== null || isset($request['whole']);

        //Un envoltorio: la clave es un parámetro del método o la función que la contiene.
        $keyParam = $key !== null && count($key['positions']) === 1 ? $this->parameterIndex($symbol, $tokens[$key['positions'][0]]->text) : null;
        $groupParam = $group !== null && count($group['positions']) === 1 ? $this->parameterIndex($symbol, $tokens[$group['positions'][0]]->text) : null;
        if ($keyParam !== null && in_array($symbol['kind'], [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION], true) && ($groupValue['value'] !== null || $groupParam !== null)) {
            $this->wrappers[$symbol['id']] = [
                'id' => $symbol['id'],
                'file' => $file,
                'line' => $line,
                'group' => $groupValue['value'],
                'groupFrom' => $groupValue['value'] !== null ? $groupValue['from'] : null,
                'groupParam' => $groupValue['value'] !== null ? null : $groupParam,
                'keyParam' => $keyParam,
                'keyName' => $tokens[$key['positions'][0]]->text,
                'callers' => 0,
            ];
            $request['precision'] = self::WRAPPER;
            $request['delegated'] = true;
            $request['key'] = null;
            $request['keyFrom'] = 'parámetro ' . $tokens[$key['positions'][0]]->text . ', resuelto en los sitios que llaman';
            $this->requests[] = $request;
            return;
        }
        [$request, $groupValue, $exact] = self::byViews($request, $groupValue, self::EXACT);
        $this->requests[] = $this->classify($request, $groupValue, $keyValue, $keyKnown, $exact);
    }

    /**
     * La precisión de una petición ya evaluada: exacta, anotada por una marca de su sentencia, o dinámica con su motivo.
     *
     * @param array<string,mixed> $request
     * @param array{value:?string,from:?string,reason:?string} $group
     * @param array{value:?string,from:?string,reason:?string} $key
     * @param bool $keyKnown
     * @param string $exact La precisión si todo se resuelve.
     * @return array<string,mixed>
     */
    private function classify(array $request, array $group, array $key, bool $keyKnown, string $exact = self::EXACT): array
    {
        if ($group['value'] !== null && $keyKnown) {
            $request['precision'] = $exact;
            return $request;
        }
        foreach ($this->marks[$request['file']] ?? [] as $position => $mark) {
            if ($mark['error'] !== null || $request['line'] < $mark['from'] || $request['line'] > $mark['to']) {
                continue;
            }
            if ($group['value'] !== null && $group['value'] !== $mark['group']) {
                continue;
            }
            if (!$keyKnown && $mark['key'] === null) {
                continue;
            }
            $request['group'] = $mark['group'];
            if (!$keyKnown) {
                $request['key'] = $mark['key'];
            }
            $request['precision'] = self::ANNOTATED;
            $request['mark'] = $request['file'] . ':' . $mark['line'];
            $this->marks[$request['file']][$position]['applied']++;
            return $request;
        }
        if ($group['value'] === null) {
            $request['precision'] = self::DYNAMIC_GROUP;
            $request['reason'] = 'el grupo no se resuelve: ' . ($group['reason'] ?? '?') . ($keyKnown ? '' : '; y la clave tampoco: ' . ($key['reason'] ?? '?'));
        } else {
            $request['precision'] = self::DYNAMIC_KEY;
            $request['reason'] = 'la clave no se resuelve: ' . ($key['reason'] ?? '?');
        }
        return $request;
    }

    /**
     * Si el grupo lo dan los sitios que pintan la vista: la petición lleva `groups` y `via`, el grupo es el primero y la
     * precisión, «por vista».
     *
     * @param array<string,mixed> $request
     * @param array{value:?string,from:?string,reason:?string,views?:array{groups:string[],via:array<int,array{site:string,at:string}>}} $group
     * @param string $exact
     * @return array{0:array<string,mixed>,1:array{value:?string,from:?string,reason:?string},2:string}
     */
    private static function byViews(array $request, array $group, string $exact): array
    {
        $views = $group['views'] ?? null;
        if ($views === null || $views['groups'] === []) {
            return [$request, ['value' => $group['value'], 'from' => $group['from'], 'reason' => $group['reason']], $exact];
        }
        $request['group'] = $views['groups'][0];
        $request['groups'] = $views['groups'];
        $request['groupFrom'] = 'vista';
        $request['via'] = $views['via'];
        return [$request, ['value' => $views['groups'][0], 'from' => 'vista', 'reason' => null], self::VIEW];
    }

    /**
     * `new NotificationMessage(...)`: con argumentos con nombre, una petición por titleKey y otra por bodyKey; con
     * posicionales, no se juzga (como bin/censo-claves-huerfanas).
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $new
     * @return void
     */
    private function notification(string $file, array $data, int $new): void
    {
        $tokens = $data['tokens'];
        $name = TokenIndex::nextSignificant($tokens, $new);
        if ($name === null || !$tokens[$name]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            return;
        }
        if (TokenIndex::resolveClass($tokens[$name]->text, self::namespaceAt($data, $name), self::usesAt($data, $name)) !== self::NOTIFICATION_CLASS) {
            return;
        }
        $open = TokenIndex::nextSignificant($tokens, $name);
        $line = $tokens[$new]->line;
        $symbol = $this->symbolAt($file, $line)['id'];
        if ($open === null || $tokens[$open]->text !== '(' || !isset($data['match'][$open])) {
            $this->notSeen[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'form' => self::FORM_NOTIFICATION, 'reason' => 'sin argumentos'];
            return;
        }
        $named = [];
        foreach ($this->arguments($tokens, $data['match'], $open) as $argument) {
            if ($argument['name'] === null) {
                $this->notSeen[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'form' => self::FORM_NOTIFICATION, 'reason' => 'argumentos posicionales o desplegados: no se juzga cuál es el grupo ni cuáles las claves'];
                return;
            }
            $named[$argument['name']] = $argument;
        }
        if (!isset($named['langGroup'], $named['titleKey'])) {
            $this->notSeen[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'form' => self::FORM_NOTIFICATION, 'reason' => 'sin langGroup: o sin titleKey:'];
            return;
        }
        $group = $this->evaluate($file, $data, $named['langGroup']['positions'], 0);
        foreach (['titleKey', 'bodyKey'] as $field) {
            if (!isset($named[$field])) {
                continue;
            }
            $key = $this->evaluate($file, $data, $named[$field]['positions'], 0);
            if ($field === 'bodyKey' && $key['value'] === null && $key['from'] === 'literal') {
                continue;
            }
            $request = ['file' => $file, 'line' => $tokens[$named[$field]['positions'][0]]->line, 'symbol' => $symbol, 'form' => self::FORM_NOTIFICATION, 'group' => $group['value'], 'key' => $key['value'], 'precision' => self::EXACT, 'groupFrom' => $group['from'], 'keyFrom' => $key['from']];
            [$request, $groupByView, $exact] = self::byViews($request, $group, self::EXACT);
            $this->requests[] = $this->classify($request, $groupByView, $key, $key['value'] !== null, $exact);
        }
    }

    /**
     * Las llamadas a los envoltorios, por las aristas del grafo: el grupo, del envoltorio (o del argumento de su
     * parámetro); la clave, del argumento en el sitio que llama.
     *
     * @return void
     */
    private function resolveWrapperCallers(): void
    {
        if ($this->wrappers === []) {
            return;
        }
        $lowerWrappers = [];
        foreach ($this->wrappers as $id => $wrapper) {
            $lowerWrappers[strtolower($id)] = $id;
        }
        $byAt = [];
        foreach ($this->graph->edges() as $edge) {
            $byAt[(string) $edge['at']][] = $edge;
        }
        foreach ($byAt as $at => $edges) {
            foreach ($edges as $position => $edge) {
                $targets = is_array($edge['targets'] ?? null) ? $edge['targets'] : [$edge['to']];
                $wrapperId = null;
                foreach ($targets as $target) {
                    if (is_string($target) && isset($lowerWrappers[strtolower($target)])) {
                        $wrapperId = $lowerWrappers[strtolower($target)];
                    }
                }
                $candidates = [];
                if ($wrapperId === null && ($edge['precision'] ?? null) === CallGraph::BY_NAME) {
                    foreach ((array) ($edge['candidates'] ?? []) as $candidate) {
                        if (is_string($candidate) && isset($lowerWrappers[strtolower($candidate)])) {
                            $candidates[] = $lowerWrappers[strtolower($candidate)];
                        }
                    }
                    if ($candidates === []) {
                        continue;
                    }
                }
                if ($wrapperId === null && $candidates === []) {
                    continue;
                }
                $this->wrapperCall($at, $edges, $position, $wrapperId, $candidates);
            }
        }
    }

    /**
     * Una arista hacia un envoltorio (o «por nombre» con envoltorios entre sus candidatos).
     *
     * @param string $at archivo:línea
     * @param array<int,array<string,mixed>> $edges Las aristas de esa línea, en su orden.
     * @param int $position La de esta arista entre ellas.
     * @param string|null $wrapperId
     * @param string[] $candidates
     * @return void
     */
    private function wrapperCall(string $at, array $edges, int $position, ?string $wrapperId, array $candidates): void
    {
        $edge = $edges[$position];
        $separator = (int) strrpos($at, ':');
        $file = substr($at, 0, $separator);
        $line = (int) substr($at, $separator + 1);
        $symbol = (string) $edge['from'];
        $anyId = $wrapperId ?? $candidates[0];
        $name = (string) ($this->graph->symbol($anyId)['name'] ?? '');
        $form = self::FORM_WRAPPER;
        if ($wrapperId === null) {
            $groups = array_unique(array_map(fn(string $id): string => (string) $this->wrappers[$id]['group'], $candidates));
            $total = is_int($edge['candidateCount'] ?? null) ? $edge['candidateCount'] : count((array) ($edge['candidates'] ?? []));
            if ($total !== count($candidates)) {
                //Un nombre que comparten un envoltorio y otros métodos (getMessage de las excepciones): no se sabe si pide un texto.
                $this->ambiguous[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'method' => $name, 'candidates' => $total, 'wrappers' => $candidates];
                return;
            }
            if (count($groups) !== 1 || $this->wrappers[$candidates[0]]['group'] === null) {
                $this->requests[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'form' => $form, 'group' => null, 'key' => null, 'precision' => self::DYNAMIC_GROUP, 'groupFrom' => null, 'keyFrom' => null, 'via' => $candidates,
                    'reason' => "llamada por nombre a {$name}: {$total} candidatos, " . count($candidates) . ' envoltorios' . (count($groups) > 1 ? ' de grupos distintos' : '') . '; no se sabe a cuál llama'];
                return;
            }
            $wrapperId = $candidates[0];
        }
        $wrapper = $this->wrappers[$wrapperId];
        $this->wrappers[$wrapperId]['callers']++;
        //La arista no guarda sus tokens: se busca la llamada en su línea, en el mismo orden que las aristas del mismo nombre.
        $data = $this->fileData($file);
        $sameName = [];
        foreach ($edges as $k => $other) {
            if (strtolower(self::edgeName($other)) === strtolower($name)) {
                $sameName[] = $k;
            }
        }
        $calls = $data !== null ? $this->callsNamed($data, $line, $name) : [];
        $nth = array_search($position, $sameName, true);
        if ($data === null || count($calls) !== count($sameName) || $nth === false) {
            $this->notSeen[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'form' => $form, 'reason' => 'la llamada a ' . $wrapperId . ' no se localiza por tokens en su línea (' . count($calls) . ' llamadas «' . $name . '» y ' . count($sameName) . ' aristas)'];
            return;
        }
        $arguments = $this->arguments($data['tokens'], $data['match'], $calls[$nth]);
        $keyArgument = null;
        $groupArgument = null;
        foreach ($arguments as $k => $argument) {
            if ($argument['name'] === null && $argument['spread']) {
                $this->notSeen[] = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'form' => $form, 'reason' => 'argumentos desplegados (...) al llamar a ' . $wrapperId];
                return;
            }
            $param = $argument['name'] !== null ? $this->parameterIndex(['id' => $wrapperId], '$' . $argument['name']) : $k;
            if ($param === $wrapper['keyParam']) {
                $keyArgument = $argument;
            }
            if ($wrapper['groupParam'] !== null && $param === $wrapper['groupParam']) {
                $groupArgument = $argument;
            }
        }
        $group = $wrapper['group'] !== null
            ? ['value' => $wrapper['group'], 'from' => 'envoltorio', 'reason' => null]
            : ($groupArgument !== null ? $this->evaluate($file, $data, $groupArgument['positions'], 0) : ['value' => null, 'from' => null, 'reason' => 'sin el argumento del grupo']);
        $key = $keyArgument !== null ? $this->evaluate($file, $data, $keyArgument['positions'], 0) : ['value' => null, 'from' => null, 'reason' => 'sin el argumento de la clave'];
        $request = ['file' => $file, 'line' => $line, 'symbol' => $symbol, 'form' => $form, 'group' => $group['value'], 'key' => $key['value'], 'precision' => self::WRAPPER, 'groupFrom' => $group['from'], 'keyFrom' => $key['from'], 'via' => $wrapperId];
        if (($edge['precision'] ?? null) === CallGraph::BY_NAME) {
            $request['edge'] = CallGraph::BY_NAME;
        }
        $this->requests[] = $this->classify($request, $group, $key, $key['value'] !== null, self::WRAPPER);
    }

    /**
     * El cotejo con el grafo: las aristas exactas hacia `\__` contra las `__(` leídas por tokens, por archivo:línea.
     *
     * @return array{edges:int,tokens:int,onlyInGraph:string[],onlyInTokens:string[]}
     */
    private function graphCrossCheck(): array
    {
        $graph = [];
        foreach ($this->graph->edges() as $edge) {
            if (($edge['to'] ?? null) === '\\__' && ($edge['precision'] ?? null) === CallGraph::EXACT) {
                $graph[(string) $edge['at']] = ($graph[(string) $edge['at']] ?? 0) + 1;
            }
        }
        $onlyInGraph = [];
        $onlyInTokens = [];
        foreach ($graph + $this->translateCalls as $at => $ignored) {
            $inGraph = $graph[$at] ?? 0;
            $inTokens = $this->translateCalls[$at] ?? 0;
            if ($inGraph > $inTokens) {
                $onlyInGraph[] = $at;
            } elseif ($inTokens > $inGraph) {
                $onlyInTokens[] = $at;
            }
        }
        sort($onlyInGraph);
        sort($onlyInTokens);
        return ['edges' => array_sum($graph), 'tokens' => array_sum($this->translateCalls), 'onlyInGraph' => $onlyInGraph, 'onlyInTokens' => $onlyInTokens];
    }

    //──── Valores ─────────────────────────────────────────────────────────────────────────────────

    /**
     * El valor de texto de un argumento: literal, `define`, o lo que diga Expression; null con su motivo si no.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int[] $positions Los tokens significativos del argumento.
     * @param int $depth
     * @return array{value:?string,from:?string,reason:?string,views?:array{groups:string[],via:array<int,array{site:string,at:string}>}}
     */
    private function evaluate(string $file, array $data, array $positions, int $depth): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        if ($positions === []) {
            return ['value' => null, 'from' => null, 'reason' => 'vacío'];
        }
        $first = $tokens[$positions[0]];
        if (count($positions) === 1) {
            if ($first->is(T_CONSTANT_ENCAPSED_STRING)) {
                return ['value' => self::unquote($first->text), 'from' => 'literal', 'reason' => null];
            }
            if ($first->is(T_STRING) && strtolower($first->text) === 'null') {
                return ['value' => null, 'from' => 'literal', 'reason' => 'null'];
            }
            if ($first->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && !in_array(strtolower($first->text), ['true', 'false'], true)) {
                $name = ltrim($first->text, '\\');
                if (isset($this->defines[$name])) {
                    $define = $this->defines[$name];
                    return $define['value'] !== null
                        ? ['value' => $define['value'], 'from' => 'define', 'reason' => null]
                        : ['value' => null, 'from' => null, 'reason' => (string) $define['reason']];
                }
                return ['value' => null, 'from' => null, 'reason' => "la constante {$name} no es un define que se lea"];
            }
            if ($first->is(T_VARIABLE) && $first->text !== '$this' && $this->symbolAt($file, $first->line)['kind'] === 'file') {
                return $this->fileVariable($file, $data, $positions[0], $depth);
            }
        }
        //Una closure de una vista ve las variables de la vista (por `use` o, la flecha, sola).
        $outsideFunctions = count($positions) === 1 && $first->is(T_VARIABLE) && $first->text !== '$this' && $this->symbolAt($file, $first->line, true)['kind'] === 'file';
        if ($depth < self::MAX_DEPTH && $this->tokens !== null && $this->tokens->file($file) !== null) {
            $result = Expression::evaluate($this->tokens, $file, $positions[0], end($positions) + 1);
            if ($result['resolved'] && (is_string($result['value']) || is_int($result['value'])) && $result['value'] !== Expression::HIDDEN) {
                return ['value' => (string) $result['value'], 'from' => $result['kind'], 'reason' => null];
            }
            if ($result['resolved']) {
                return ['value' => null, 'from' => null, 'reason' => 'se resuelve, pero no a un texto: ' . $result['text']];
            }
            if ($outsideFunctions) {
                return $this->fileVariable($file, $data, $positions[0], $depth);
            }
            return ['value' => null, 'from' => null, 'reason' => (string) ($result['reason'] ?? 'no se resuelve') . ': ' . $result['text']];
        }
        if ($outsideFunctions) {
            return $this->fileVariable($file, $data, $positions[0], $depth);
        }
        $text = trim((string) preg_replace('/\s+/', ' ', implode('', array_map(fn(int $i): string => $tokens[$i]->text, $positions))));
        return ['value' => null, 'from' => null, 'reason' => ($this->tokens === null ? 'sin índice de tokens' : 'el archivo no está en el índice de tokens') . ' y no es literal ni define: ' . SymbolIndex::printable(mb_substr($text, 0, 120))];
    }

    /**
     * Una variable fuera de toda función (una vista, un guion): las asignaciones anteriores, también fuera de funciones, que
     * pueden llegar a su uso (Expression::reachingAssignments()). Expression solo busca dentro de un método.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @param int $position
     * @param int $depth
     * @return array{value:?string,from:?string,reason:?string,views?:array{groups:string[],via:array<int,array{site:string,at:string}>}}
     */
    private function fileVariable(string $file, array $data, int $position, int $depth): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $name = $tokens[$position]->text;
        if ($depth >= self::MAX_DEPTH) {
            return ['value' => null, 'from' => null, 'reason' => "demasiadas indirecciones: {$name}"];
        }
        $skip = [];
        for ($i = 0; $i < $position; $i++) {
            if ($tokens[$i]->is(T_VARIABLE) && $tokens[$i]->text === $name && $this->symbolAt($file, $tokens[$i]->line)['kind'] !== 'file') {
                $skip[$i] = true;
            }
        }
        $reaching = Expression::reachingAssignments($tokens, $name, -1, $position, $skip);
        if ($reaching['reason'] !== null) {
            return ['value' => null, 'from' => null, 'reason' => $reaching['reason']];
        }
        if ($reaching['assignments'] === []) {
            return $this->fromPainters($file, $name);
        }
        $values = [];
        $count = count($tokens);
        foreach ($reaching['assignments'] as $assignment) {
            $assigned = [];
            for ($j = $assignment['equals'] + 1; $j < $count && $tokens[$j]->text !== ';' && !$tokens[$j]->is(T_CLOSE_TAG); $j++) {
                if ($tokens[$j]->isIgnorable()) {
                    continue;
                }
                $assigned[] = $j;
                if (isset($data['match'][$j])) {
                    for ($k = $j + 1; $k <= $data['match'][$j]; $k++) {
                        if (!$tokens[$k]->isIgnorable()) {
                            $assigned[] = $k;
                        }
                    }
                    $j = $data['match'][$j];
                }
            }
            $value = $this->evaluate($file, $data, $assigned, $depth + 1);
            if (isset($value['views']) && count($reaching['assignments']) === 1) {
                return $value;
            }
            if ($value['value'] === null) {
                return ['value' => null, 'from' => null, 'reason' => "{$name} se asigna en la línea {$assignment['line']} con algo que no se resuelve: " . (string) $value['reason']];
            }
            $values[] = ['value' => $value['value']];
        }
        $distinct = Expression::branchesDiffer($values, $reaching['assignments'], $name);
        return $distinct === null ? ['value' => $values[0]['value'], 'from' => 'variable', 'reason' => null] : ['value' => null, 'from' => null, 'reason' => $distinct];
    }

    /**
     * Una variable que la vista no asigna: lo que dan los sitios que la pintan (ViewIndex), solo si TODOS dan un texto. El
     * valor queda null (no es un valor del archivo, y una clave no se resuelve así): los textos van en `views`.
     *
     * @param string $file
     * @param string $name Con su `$`.
     * @return array{value:?string,from:?string,reason:?string,views?:array{groups:string[],via:array<int,array{site:string,at:string}>}}
     */
    private function fromPainters(string $file, string $name): array
    {
        $unassigned = "{$name} no se asigna en el archivo: la da quien lo pinta o lo incluye";
        if ($this->bound === null) {
            return ['value' => null, 'from' => null, 'reason' => $unassigned];
        }
        $sites = $this->bound[$file][$name] ?? $this->bound[$file][ltrim($name, '$')] ?? null;
        if (!is_array($sites) || $sites === []) {
            return ['value' => null, 'from' => null, 'reason' => $unassigned . '; ningún sitio que pinte la vista la da'];
        }
        $groups = [];
        $via = [];
        foreach ($sites as $site) {
            $site = is_array($site) ? $site : [];
            //Lo pisa una global del mismo sitio: extract() no deja ver ese valor.
            if (!empty($site['overridden'])) {
                continue;
            }
            $where = (is_scalar($site['site'] ?? null) ? (string) $site['site'] : '?') . ' (' . (is_scalar($site['at'] ?? null) ? (string) $site['at'] : '?') . ')';
            $value = $site['value'] ?? null;
            if (!is_string($value) && !is_int($value)) {
                $why = is_scalar($site['reason'] ?? null) ? (string) $site['reason'] : (is_scalar($site['from'] ?? null) ? (string) $site['from'] : 'sin valor');
                return ['value' => null, 'from' => null, 'reason' => $unassigned . "; el sitio {$where} no la resuelve: {$why}"];
            }
            $groups[] = (string) $value;
            $via[] = ['site' => is_scalar($site['site'] ?? null) ? (string) $site['site'] : '?', 'at' => is_scalar($site['at'] ?? null) ? (string) $site['at'] : '?'];
        }
        if ($groups === []) {
            return ['value' => null, 'from' => null, 'reason' => $unassigned . '; en todos los sitios que pintan la vista la pisa una global'];
        }
        $groups = array_values(array_unique($groups));
        sort($groups, SORT_STRING);
        return ['value' => null, 'from' => null, 'reason' => "{$name} la dan quienes pintan la vista: " . implode(', ', $groups), 'views' => ['groups' => $groups, 'via' => $via]];
    }

    /**
     * El grupo y la clave de unos argumentos según los nombres de los parámetros, o el motivo por el que no se juzgan.
     *
     * @param array<int,array{name:?string,spread:bool,positions:int[]}> $arguments
     * @param string[] $names
     * @return array{0:?array{name:?string,spread:bool,positions:int[]},1:?array{name:?string,spread:bool,positions:int[]},2:?string}
     */
    private static function pick(array $arguments, array $names): array
    {
        $byParam = [];
        foreach ($arguments as $k => $argument) {
            if ($argument['spread']) {
                return [null, null, 'argumentos desplegados (...)'];
            }
            $param = $argument['name'] !== null ? array_search($argument['name'], $names, true) : $k;
            if ($param !== false) {
                $byParam[$param] = $argument;
            }
        }
        if (!isset($byParam[0])) {
            return [null, null, 'sin grupo'];
        }
        return [$byParam[0], $byParam[1] ?? null, null];
    }

    /**
     * La posición de un parámetro de un símbolo del grafo por el nombre de su variable, o null.
     *
     * @param array{id:string} $symbol
     * @param string $variable Con su `$`.
     * @return int|null
     */
    private function parameterIndex(array $symbol, string $variable): ?int
    {
        foreach ((array) ($this->graph->symbol($symbol['id'])['params'] ?? []) as $k => $param) {
            if (is_array($param) && ($param['name'] ?? null) === $variable && empty($param['variadic'])) {
                return (int) $k;
            }
        }
        return null;
    }

    //──── Marcas ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Las marcas `@pcsphp-texto grupo` y `@pcsphp-texto grupo › clave` de un archivo, con las líneas que anotan.
     *
     * @param string $file
     * @param array<string,mixed> $data
     * @return void
     */
    private function readMarks(string $file, array $data): void
    {
        if (!str_contains($data['code'], SymbolIndex::MARK_PREFIX . self::MARK_TYPE)) {
            return;
        }
        foreach (SymbolIndex::marks($data['code'], $file) as $mark) {
            if (($mark['type'] ?? null) !== self::MARK_TYPE || !is_array($mark['target'] ?? null)) {
                continue;
            }
            $text = (string) ($mark['text'] ?? '');
            $parsed = self::parseMark($text);
            $this->marks[$file][] = ['line' => (int) ($mark['line'] ?? 0), 'from' => (int) $mark['target'][0], 'to' => (int) $mark['target'][1], 'text' => $text] + $parsed + ['applied' => 0];
        }
    }

    /**
     * El grupo y la clave de una marca de texto, o el error.
     *
     * @param string $text La línea de la marca, desde el prefijo.
     * @return array{group:?string,key:?string,error:?string}
     */
    public static function parseMark(string $text): array
    {
        $rest = trim(mb_substr($text, mb_strlen(SymbolIndex::MARK_PREFIX . self::MARK_TYPE)));
        $parts = explode(self::MARK_SEPARATOR, $rest, 2);
        $group = trim($parts[0]);
        $key = isset($parts[1]) ? trim($parts[1]) : null;
        if ($group === '' || preg_match('/^' . SymbolIndex::TEXT_GROUP_PATTERN . '$/u', $group) !== 1) {
            return ['group' => null, 'key' => null, 'error' => 'grupo mal formado «' . SymbolIndex::printable($group) . '»'];
        }
        if ($key === '') {
            return ['group' => null, 'key' => null, 'error' => 'clave vacía tras «' . self::MARK_SEPARATOR . '»'];
        }
        return ['group' => $group, 'key' => $key, 'error' => null];
    }

    //──── Tokens ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Los argumentos de una llamada: su nombre (si va con nombre), si se despliega y sus tokens significativos.
     *
     * @param \PhpToken[] $tokens
     * @param array<int,int> $match
     * @param int $open
     * @return array<int,array{name:?string,spread:bool,positions:int[]}>
     */
    private function arguments(array $tokens, array $match, int $open): array
    {
        $close = $match[$open];
        $arguments = [];
        $current = [];
        for ($i = $open + 1; $i < $close; $i++) {
            if ($tokens[$i]->isIgnorable()) {
                continue;
            }
            if ($tokens[$i]->text === ',') {
                $arguments[] = $current;
                $current = [];
                continue;
            }
            $current[] = $i;
            if (isset($match[$i])) {
                for ($j = $i + 1; $j <= $match[$i]; $j++) {
                    if (!$tokens[$j]->isIgnorable()) {
                        $current[] = $j;
                    }
                }
                $i = $match[$i];
            }
        }
        if ($current !== []) {
            $arguments[] = $current;
        }
        $result = [];
        foreach ($arguments as $positions) {
            $name = null;
            if (count($positions) > 2 && $tokens[$positions[1]]->text === ':' && preg_match('/^[A-Za-z_]\w*$/', $tokens[$positions[0]]->text) === 1) {
                $name = $tokens[$positions[0]]->text;
                $positions = array_slice($positions, 2);
            }
            $spread = $positions !== [] && $tokens[$positions[0]]->is(T_ELLIPSIS);
            $result[] = ['name' => $name, 'spread' => $spread, 'positions' => $positions];
        }
        return $result;
    }

    /**
     * Los `(` de las llamadas a un nombre en una línea, en orden.
     *
     * @param array<string,mixed> $data
     * @param int $line
     * @param string $name
     * @return int[]
     */
    private function callsNamed(array $data, int $line, string $name): array
    {
        /** @var \PhpToken[] $tokens */
        $tokens = $data['tokens'];
        $found = [];
        foreach ($tokens as $i => $token) {
            if ($token->line < $line) {
                continue;
            }
            if ($token->line > $line) {
                break;
            }
            if (!$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $parts = explode('\\', $token->text);
            if (strtolower((string) end($parts)) !== strtolower($name)) {
                continue;
            }
            $open = TokenIndex::nextSignificant($tokens, $i);
            $before = TokenIndex::previousSignificant($tokens, $i);
            if ($open !== null && $tokens[$open]->text === '(' && isset($data['match'][$open]) && ($before === null || !$tokens[$before]->is([T_FUNCTION, T_NEW]))) {
                $found[] = $open;
            }
        }
        return $found;
    }

    /**
     * La clase nombrada antes de un `::` (self y static, la del archivo que lo contiene), o null.
     *
     * @param array<string,mixed> $data
     * @param int $colon
     * @return string|null
     */
    private function classBefore(array $data, int $colon): ?string
    {
        $tokens = $data['tokens'];
        $class = TokenIndex::previousSignificant($tokens, $colon);
        if ($class === null) {
            return null;
        }
        $text = $tokens[$class]->text;
        if ($tokens[$class]->is(T_STATIC) || in_array(strtolower($text), ['self', 'static'], true)) {
            return self::classAt($data, $class);
        }
        if (!$tokens[$class]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            return null;
        }
        return TokenIndex::resolveClass($text, self::namespaceAt($data, $class), self::usesAt($data, $class));
    }

    /**
     * Los tokens de un archivo (los del índice de tokens si los tiene: Expression cuenta posiciones sobre ellos), con sus
     * paréntesis emparejados, y quién da el espacio de nombres, los `use` y la clase en cada posición.
     *
     * @param string $file
     * @return array<string,mixed>|null
     */
    private function fileData(string $file): ?array
    {
        $code = @file_get_contents($this->root . '/' . $file);
        if (!is_string($code)) {
            return null;
        }
        $indexed = $this->tokens?->file($file);
        $tokens = $indexed !== null ? $indexed['tokens'] : \PhpToken::tokenize($code);
        $match = [];
        $stack = [];
        $namespaces = [];
        $uses = [];
        $usesSnapshots = [];
        $classes = [];
        $depth = 0;
        $namespace = '';
        $pendingClass = null;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = $token->text;
            if ($text === '(' || $text === '[' || $text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $stack[] = $i;
                if ($text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    $depth++;
                    if ($pendingClass !== null && $text === '{') {
                        $classes[] = ['name' => $pendingClass, 'start' => $i];
                        $pendingClass = null;
                    }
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
                $next = TokenIndex::nextSignificant($tokens, $i);
                if ($next !== null && $tokens[$next]->is([T_STRING, T_NAME_QUALIFIED])) {
                    $namespace = $tokens[$next]->text;
                    $namespaces[] = [$i, $namespace];
                    $uses = [];
                    $usesSnapshots[] = [$i, $uses];
                }
            } elseif ($token->is(T_USE) && $depth === 0) {
                TokenIndex::readUseStatement($tokens, $i, $uses);
                $usesSnapshots[] = [$i, $uses];
            } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                $before = TokenIndex::previousSignificant($tokens, $i);
                $next = TokenIndex::nextSignificant($tokens, $i);
                if (($before === null || !$tokens[$before]->is([T_DOUBLE_COLON, T_NEW])) && $next !== null && $tokens[$next]->is(T_STRING)) {
                    $pendingClass = ltrim($namespace . '\\' . $tokens[$next]->text, '\\');
                }
            }
        }
        foreach ($classes as $k => $class) {
            $classes[$k]['end'] = $match[$class['start']] ?? $count;
        }
        return [
            'code' => $code,
            'tokens' => $tokens,
            'match' => $match,
            'namespaces' => $namespaces,
            'usesSnapshots' => $usesSnapshots,
            'classes' => $classes,
        ];
    }

    /**
     * El espacio de nombres en una posición de los tokens de fileData().
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return string
     */
    private static function namespaceAt(array $data, int $position): string
    {
        return (string) self::lastAt((array) $data['namespaces'], $position, '');
    }

    /**
     * Los `use` vigentes en una posición de los tokens de fileData().
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return array<mixed>
     */
    private static function usesAt(array $data, int $position): array
    {
        return (array) self::lastAt((array) $data['usesSnapshots'], $position, []);
    }

    /**
     * La clase con nombre más interna que contiene una posición de los tokens de fileData(), o null.
     *
     * @param array<string,mixed> $data
     * @param int $position
     * @return string|null
     */
    private static function classAt(array $data, int $position): ?string
    {
        $found = null;
        foreach ((array) $data['classes'] as $class) {
            if ($class['start'] <= $position && $position <= $class['end']) {
                $found = $class['name'];
            }
        }
        return $found;
    }

    /**
     * El último valor de una lista [posición, valor] ordenada cuya posición no pasa de $position; si ninguno, $default.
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
     * El método, la función o la closure del grafo más interno que contiene una línea; si ninguno, el archivo.
     *
     * @param string $file
     * @param int $line
     * @param bool $named Solo métodos y funciones (sin closures).
     * @return array{id:string,kind:string}
     */
    private function symbolAt(string $file, int $line, bool $named = false): array
    {
        if ($this->symbolsByFile === null) {
            $this->symbolsByFile = [];
            $kinds = [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION, SymbolIndex::KIND_CLOSURE, SymbolIndex::KIND_ARROW];
            foreach ($this->graph->symbols() as $id => $symbol) {
                if (!in_array($symbol['kind'] ?? null, $kinds, true) || !is_string($symbol['file'] ?? null)) {
                    continue;
                }
                $this->symbolsByFile[$symbol['file']][] = [is_int($symbol['line'] ?? null) ? $symbol['line'] : 0, is_int($symbol['endLine'] ?? null) ? $symbol['endLine'] : 0, (string) $id, (string) $symbol['kind']];
            }
        }
        $found = null;
        foreach ($this->symbolsByFile[$file] ?? [] as $range) {
            if ($named && !in_array($range[3], [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION], true)) {
                continue;
            }
            if ($range[0] <= $line && $line <= $range[1] && ($found === null || $range[0] > $found[0] || ($range[0] === $found[0] && $range[1] <= $found[1]))) {
                $found = $range;
            }
        }
        return $found !== null ? ['id' => $found[2], 'kind' => $found[3]] : ['id' => $file, 'kind' => 'file'];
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
     * Los .php de `$root/app`, sin vendor, pruebas, caché ni enlaces, relativos a $root y en orden (el universo de R4).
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
            if (!str_ends_with($path, '.php') || $entry->isLink() || array_filter(AtlasStore::APP_EXCLUDED, fn(string $part): bool => str_contains($path, $part)) !== []) {
                continue;
            }
            $files[] = mb_substr($path, mb_strlen($this->root) + 1);
        }
        sort($files);
        return $files;
    }

    /**
     * Desescapa como Dictionaries, para que la clave pedida y la del diccionario casen igual.
     *
     * @param string $literal Con sus comillas.
     * @return string
     */
    public static function unquote(string $literal): string
    {
        return Dictionaries::literal($literal);
    }
}
