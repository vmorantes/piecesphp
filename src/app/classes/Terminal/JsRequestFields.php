<?php

/**
 * JsRequestFields.php
 */

namespace Terminal;

/**
 * JsRequestFields - Lo que manda cada petición del JavaScript de `src/app` contra lo que exige el servidor de su ruta.
 *
 * Extiende el motor de la comprobación 70 (`FormActionFields`): resolución de la acción de una vista y lectura de un
 * controlador. Nace de `user-problem-list.js`, que desde la v8.0.0 no mandaba `username` a `users/create-password-code`.
 *
 * Lo que exige el servidor: `new Parameter('x', …)` sin `optional` (cuarto argumento `true` u `optional: true`) y
 * `require_keys($lista, …)` con su lista literal; con `count($lista) === count(…)` el conteo es estricto y lo que sobra
 * también cae. Se lee el método de la ruta y los de su clase a los que llama (`READ_DEPTH` niveles).
 *
 * Lo que NO ve: el JavaScript en línea de las vistas, el de `src/statics`, una URL o un cuerpo que no se resuelven a un
 * literal (se declaran en `fuera`), un cuerpo hecho con el `FormData` de un formulario de la vista (lo cruza la 70) y las
 * exigencias que viven en otra clase o se arman con nombres dinámicos.
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class JsRequestFields extends FormActionFields
{

    /**
     * Las excepciones, relativas a la raíz del repositorio.
     *
     * @var string
     */
    const DECLARED_RELATIVE_PATH = 'files/dev/js-request-fields.json';

    /**
     * Las secciones del archivo de excepciones.
     *
     * @var string[]
     */
    const SECTIONS = ['fuera', 'url-declarada', 'desajustes'];

    /**
     * Las llamadas que hacen una petición.
     *
     * @var string
     */
    const CALL_PATTERN = '/(?<![\w.$])(postRequest|getRequest|fetch)\(|\$\.(ajax|post|get)\(/';

    /**
     * Dónde buscar el formulario de un `new FormData(x)`: el JS que se censa, los PHP y HTML de `src/app` y su lector.
     *
     * @var array{script: string, files: string[], index: list<array<string,mixed>>}|null
     */
    protected static ?array $formContext = null;

    /**
     * La raíz y los sustitutos de la lectura en curso (`source()`).
     *
     * @var array{root: string, overrides: array<string,string>}
     */
    protected static array $sourceContext = ['root' => '', 'overrides' => []];

    /**
     * Las peticiones del JavaScript de `src/app`, cada una con su ruta, lo que manda y lo que exige su servidor.
     *
     * @param string $root Raíz del repositorio.
     * @param array<string,string> $overrides Ruta relativa => código que sustituye a un archivo (JS o vista).
     * @return array{requests: list<array<string,mixed>>, files: int}
     */
    public static function censusJs(string $root, array $overrides = []): array
    {
        $listed = self::nulSeparated('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -z --cached --others --exclude-standard -- src/app');
        $scripts = [];
        $views = [];
        foreach (array_unique(array_merge($listed, array_keys($overrides))) as $relative) {
            if (str_contains($relative, '/vendor/') || array_filter(self::EXCLUDED_PREFIXES, static fn (string $prefix): bool => str_starts_with($relative, $prefix)) !== []) {
                continue;
            }
            if (str_ends_with($relative, '.js') && !str_ends_with($relative, '.min.js')) {
                $scripts[] = $relative;
            } elseif (str_ends_with($relative, '.php') || str_ends_with($relative, '.html')) {
                $views[] = $relative;
            }
        }
        sort($scripts);
        self::$sourceContext = ['root' => $root, 'overrides' => $overrides];
        $index = self::renderIndex($root, $listed);
        $routes = function_exists('get_routes') && is_array(get_routes()) ? get_routes() : [];
        $patterns = self::routePatterns($routes);

        $requests = [];
        foreach ($scripts as $relative) {
            $code = self::stripJsComments(self::source($relative));
            if (preg_match_all(self::CALL_PATTERN, $code, $calls, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($calls as $n => $call) {
                $position = $call[0][1];
                $kind = ($call[1][0] ?? '') !== '' ? $call[1][0] : '$.' . ($call[2][0] ?? '');
                $arguments = self::jsArguments($code, $position + strlen($call[0][0]));
                [$urlExpression, $bodyExpression] = self::urlAndBody($kind, $arguments);
                $entry = [
                    'key' => $relative . '#' . ($n + 1), 'file' => $relative, 'line' => substr_count(substr($code, 0, $position), "\n") + 1,
                    'kind' => $kind, 'url' => $urlExpression, 'sent' => null, 'bodyOut' => null, 'routes' => [], 'out' => null,
                ];
                self::$formContext = ['script' => $relative, 'files' => $views, 'index' => $index];
                $body = self::resolveBody($bodyExpression, $code, $position, 0);
                self::$formContext = null;
                $entry['sent'] = $body['sent'];
                $entry['bodyOut'] = $body['out'];
                $url = self::resolveUrl($urlExpression, $code, $position, 0);
                //Lo que viaja en la cadena de consulta de una URL armada con `searchParams`.
                $urlVariable = preg_replace('/\.href$/', '', trim($urlExpression));
                $assigned = is_string($urlVariable) && preg_match('/^[A-Za-z_$][\w$]*$/', $urlVariable) === 1 ? self::jsAssignment($urlVariable, $code, $position) : null;
                if ($assigned !== null && $entry['sent'] !== null && preg_match_all('/(?<![\w$.])' . preg_quote($urlVariable, '/') . '\.searchParams\.(?:set|append)\(\s*([\'"`])([^\'"`$]+)\1/', substr($code, $assigned[1], $position - $assigned[1]), $query) > 0) {
                    $entry['sent'] = array_values(array_unique(array_merge($entry['sent'], $query[2])));
                    sort($entry['sent']);
                }
                if ($url['type'] === 'path') {
                    $entry['routes'] = self::routesForPath($url['value'], $patterns, $routes, self::httpMethod($kind, $arguments));
                    $entry['out'] = count($entry['routes']) === 0 ? 'la URL literal no casa con ninguna ruta' : null;
                } elseif ($url['type'] === 'attr') {
                    $resolved = self::routesForAttribute($url['value'], $relative, $code, $views, $index);
                    $entry['routes'] = $resolved['routes'];
                    $entry['out'] = $resolved['out'];
                } else {
                    $entry['out'] = $url['value'];
                }
                $requests[] = $entry;
            }
        }

        return ['requests' => $requests, 'files' => count($scripts)];
    }

    /**
     * Compara el censo con las excepciones declaradas y con lo que exige cada servidor.
     *
     * @param list<array<string,mixed>> $requests
     * @param array<string,mixed> $declared
     * @param array<string,mixed> $routes El registro de rutas.
     * @return array{failures: string[], stats: array<string,int>, outReasons: array<string,int>, mismatches: list<array<string,mixed>>, crossed: string[], readsOnly: string[]}
     */
    public static function compareJs(array $requests, array $declared, array $routes = []): array
    {
        $failures = [];
        $mismatches = [];
        $crossed = [];
        $readsOnly = [];
        $out = is_array($declared['fuera'] ?? null) ? $declared['fuera'] : [];
        $manual = is_array($declared['url-declarada'] ?? null) ? $declared['url-declarada'] : [];
        $accepted = is_array($declared['desajustes'] ?? null) ? $declared['desajustes'] : [];
        $used = ['fuera' => [], 'url-declarada' => [], 'desajustes' => []];
        $patterns = self::routePatterns($routes);
        $stats = ['requests' => count($requests), 'urlResolved' => 0, 'crossed' => 0, 'pairs' => 0, 'out' => 0, 'mismatches' => 0];
        $outReasons = [];

        foreach ($requests as $request) {
            $key = (string) $request['key'];
            $targets = $request['routes'];
            $reason = $request['out'];
            if (array_key_exists($key, $manual)) {
                $used['url-declarada'][$key] = true;
                $route = is_array($manual[$key]) ? (string) ($manual[$key]['ruta'] ?? '') : '';
                if (count($targets) > 0) {
                    $failures[] = self::DECLARED_RELATIVE_PATH . ": url-declarada `{$key}` sobra: la URL se resuelve sola; quítala";
                } elseif (!array_key_exists($route, $routes)) {
                    $failures[] = self::DECLARED_RELATIVE_PATH . ": url-declarada `{$key}` nombra la ruta `{$route}`, que no está registrada";
                    continue;
                } else {
                    $targets = [$route];
                    $reason = null;
                }
            }
            if (count($targets) > 0) {
                $stats['urlResolved']++;
            }
            if (count($targets) > 0 && $request['sent'] === null) {
                $reason = 'cuerpo: ' . $request['bodyOut'];
            }
            $pairs = [];
            if ($reason === null) {
                foreach ($targets as $route) {
                    $requires = self::handlerRequires($routes[$route]['controller'] ?? null);
                    if ($requires['required'] === [] && $requires['extraAllowed']) {
                        continue;
                    }
                    $pairs[$route] = $requires;
                }
                if (count($pairs) === 0) {
                    $reason = count($targets) > 0 && !array_key_exists((string) $targets[0], $routes) ? 'ruta sin registrar' : 'el servidor no exige nada que se lea estáticamente';
                    //Sin exigencia, solo se informa de lo que el servidor lee (la 70) y no se manda, y de lo que se manda y no lee.
                    foreach ($targets as $route) {
                        $reads = self::handlerReads($routes[$route]['controller'] ?? null);
                        $placeholders = self::placeholders((string) ($patterns[$route] ?? ''));
                        $unsent = array_diff($reads, (array) $request['sent'], $placeholders);
                        $unread = array_diff((array) $request['sent'], $reads);
                        if (count($reads) > 0 && (count($unsent) > 0 || count($unread) > 0)) {
                            $readsOnly[] = "{$request['file']}:{$request['line']} → {$route} · lee sin envío [" . implode(', ', $unsent) . '] · manda sin lector [' . implode(', ', $unread) . ']';
                        }
                    }
                }
            }
            //Declarada fuera pero cruzable: cae, para que una exención rancia no tape el día en que el servidor empieza a exigir.
            if ($reason === null && array_key_exists($key, $out) && count($pairs) > 0 && !array_key_exists($key, $manual)) {
                $used['fuera'][$key] = true;
                $failures[] = "{$request['file']}:{$request['line']}: `{$key}` está en `fuera` de " . self::DECLARED_RELATIVE_PATH . ' pero se cruza con ' . implode(', ', array_keys($pairs)) . '; quítala de ahí';
            }
            if ($reason !== null) {
                $stats['out']++;
                $outReasons[(string) $reason] = ($outReasons[(string) $reason] ?? 0) + 1;
                if (array_key_exists($key, $out)) {
                    $used['fuera'][$key] = true;
                } else {
                    $towards = count($targets) > 0 ? ' → ' . implode(', ', $targets) : '';
                    $failures[] = "{$request['file']}:{$request['line']}: petición fuera del cruce ({$reason}){$towards} sin declarar; declara `{$key}` en `fuera` de " . self::DECLARED_RELATIVE_PATH . ' con su motivo, o haz que se resuelva';
                }
                continue;
            }

            $stats['crossed']++;
            $sent = (array) $request['sent'];
            foreach ($pairs as $route => $requires) {
                $stats['pairs']++;
                $pair = "{$key} → {$route}";
                $placeholders = self::placeholders((string) ($patterns[$route] ?? ''));
                $crossed[] = "{$request['file']}:{$request['line']} → {$route} · manda [" . implode(', ', $sent) . '] · exige [' . implode(', ', $requires['required']) . ']' . ($requires['extraAllowed'] ? '' : ' exacto') . ($placeholders !== [] ? ' · en la URL [' . implode(', ', $placeholders) . ']' : '');
                $problems = [];
                foreach (array_diff($requires['required'], $sent, $placeholders) as $field) {
                    $problems[$field] = "no manda `{$field}` y `{$route}` lo exige ({$requires['origin'][$field]})";
                }
                if (!$requires['extraAllowed']) {
                    foreach (array_diff($sent, $requires['required']) as $field) {
                        $problems[$field] = "manda `{$field}` y `{$route}` exige el conteo exacto de " . implode(', ', $requires['required']) . " ({$requires['strictOrigin']})";
                    }
                }
                foreach ($problems as $field => $text) {
                    $stats['mismatches']++;
                    if (is_array($accepted[$pair] ?? null) && array_key_exists($field, $accepted[$pair])) {
                        $used['desajustes'][$pair . ' · ' . $field] = true;
                        continue;
                    }
                    $mismatches[] = ['file' => $request['file'], 'line' => $request['line'], 'route' => $route, 'field' => $field, 'text' => $text];
                    $failures[] = "{$request['file']}:{$request['line']}: {$text}; si es legítimo, decláralo en `desajustes` · `{$pair}`";
                }
            }
        }

        foreach (['fuera' => $out, 'url-declarada' => $manual] as $section => $entries) {
            foreach (array_keys($entries) as $key) {
                if (!array_key_exists((string) $key, $used[$section])) {
                    $failures[] = self::DECLARED_RELATIVE_PATH . ": `{$section}` · `{$key}` ya no casa con ninguna petición fuera del cruce; quítala";
                }
            }
        }
        foreach ($accepted as $pair => $fields) {
            foreach (array_keys(is_array($fields) ? $fields : []) as $field) {
                if (!array_key_exists($pair . ' · ' . $field, $used['desajustes'])) {
                    $failures[] = self::DECLARED_RELATIVE_PATH . ": `desajustes` · `{$pair}` · `{$field}` ya no casa con nada; quítala";
                }
            }
        }

        return ['failures' => $failures, 'stats' => $stats, 'outReasons' => $outReasons, 'mismatches' => $mismatches, 'crossed' => $crossed, 'readsOnly' => $readsOnly];
    }

    /**
     * El canario: un JS y un servidor sintéticos con la forma del fallo de `user-problem-list.js`. Null si ve.
     *
     * @return string|null
     */
    public static function canaryJs(): ?string
    {
        $js = "const lang = 'es/'\n//postRequest(lang + 'users/comentada', {})\nconst formData = new FormData()\nformData.set('code', x)\n"
            . "formData.append(\"password\", y)\npostRequest(lang + \"users/zz-canary\", formData).done(() => {})\n"
            . "fetch(url, { method: 'POST', body: { a: 1, 'b': 2, c } })\n";
        $code = self::stripJsComments($js);
        if (preg_match_all(self::CALL_PATTERN, $code, $calls, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) !== 2) {
            return 'el canario no ve las dos peticiones sintéticas (o ve la comentada)';
        }
        $first = self::urlAndBody('postRequest', self::jsArguments($code, $calls[0][0][1] + strlen($calls[0][0][0])));
        $url = self::resolveUrl($first[0], $code, $calls[0][0][1], 0);
        $body = self::resolveBody($first[1], $code, $calls[0][0][1], 0);
        if ($url !== ['type' => 'path', 'value' => 'users/zz-canary'] || $body['sent'] !== ['code', 'password']) {
            return 'el canario no resuelve la URL literal ni el FormData con set y append: ' . json_encode([$url, $body]);
        }
        $second = self::urlAndBody('fetch', self::jsArguments($code, $calls[1][0][1] + strlen($calls[1][0][0])));
        if (self::resolveBody($second[1], $code, $calls[1][0][1], 0)['sent'] !== ['a', 'b', 'c']) {
            return 'el canario no lee las claves del objeto del cuerpo de fetch';
        }
        $server = "\$requerido = ['username', 'code', 'password'];\n\$ok = require_keys(\$requerido, \$args) === true && count(\$requerido) === count(\$args);\n"
            . "\$p = new Parameters([new Parameter('lang', null), new Parameter('page', 1, null, true), new Parameter('per', 1, optional: true)]);\n";
        $requires = self::requiresIn($server, null, [], 'zz', 1);
        if ($requires['required'] !== ['code', 'lang', 'password', 'username'] || $requires['extraAllowed']) {
            return 'el canario no lee las exigencias sintéticas (require_keys estricto y Parameter obligatorio, no los opcionales): ' . json_encode($requires);
        }
        if (array_values(array_diff($requires['required'], $body['sent'])) !== ['lang', 'username']) {
            return 'el canario no cae por lo que falta';
        }
        return null;
    }

    /**
     * El código JS sin comentarios, con sus saltos de línea y sus cadenas intactos.
     *
     * @param string $code
     * @return string
     */
    public static function stripJsComments(string $code): string
    {
        $result = '';
        $length = strlen($code);
        $quote = null;
        for ($i = 0; $i < $length; $i++) {
            $char = $code[$i];
            if ($quote !== null) {
                $result .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $result .= $code[++$i];
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            $next = $code[$i + 1] ?? '';
            if ($char === '/' && $next === '/') {
                while ($i < $length && $code[$i] !== "\n") {
                    $i++;
                }
                $result .= "\n";
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = strpos($code, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $result .= str_repeat("\n", substr_count(substr($code, $i, $end - $i), "\n"));
                $i = $end - 1;
                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                $quote = $char;
            }
            $result .= $char;
        }
        return $result;
    }

    /**
     * Los argumentos de una llamada JS desde justo después de su paréntesis, partidos por las comas de su nivel.
     *
     * @param string $code
     * @param int $start
     * @return string[]
     */
    protected static function jsArguments(string $code, int $start): array
    {
        $arguments = [];
        $current = '';
        $depth = 0;
        $quote = null;
        $length = strlen($code);
        for ($i = $start; $i < $length; $i++) {
            $char = $code[$i];
            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $code[++$i];
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                $quote = $char;
            } elseif ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $arguments[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if (trim($current) !== '' || count($arguments) > 0) {
            $arguments[] = trim($current);
        }
        return $arguments;
    }

    /**
     * Las propiedades de primer nivel de un objeto literal JS: nombre => expresión; null si tiene propagación o claves calculadas.
     *
     * @param string $object
     * @return array<string,string>|null
     */
    protected static function objectProperties(string $object): ?array
    {
        $object = trim($object);
        if (!str_starts_with($object, '{') || !str_ends_with($object, '}')) {
            return null;
        }
        $properties = [];
        foreach (self::jsArguments(substr($object, 1, -1) . ')', 0) as $item) {
            if ($item === '') {
                continue;
            }
            if (preg_match('/^(?:([\'"])([^\'"]+)\1|([A-Za-z_$][\w$]*))\s*(?::\s*(.*))?$/s', $item, $match) !== 1 || str_starts_with($item, '...')) {
                return null;
            }
            $name = ($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? '');
            $properties[$name] = trim($match[4] ?? $name);
        }
        return $properties;
    }

    /**
     * La expresión de la URL y la del cuerpo según la forma de la llamada.
     *
     * @param string $kind
     * @param string[] $arguments
     * @return array{0: string, 1: string}
     */
    protected static function urlAndBody(string $kind, array $arguments): array
    {
        if ($kind === '$.ajax') {
            $options = self::objectProperties($arguments[0] ?? '') ?? [];
            return [$options['url'] ?? '', $options['data'] ?? ''];
        }
        if ($kind === 'fetch') {
            $options = self::objectProperties($arguments[1] ?? '') ?? [];
            return [$arguments[0] ?? '', $options['body'] ?? ''];
        }
        return [$arguments[0] ?? '', $arguments[1] ?? ''];
    }

    /**
     * El método HTTP de una llamada, o null si no se sabe.
     *
     * @param string $kind
     * @param string[] $arguments
     * @return string|null
     */
    protected static function httpMethod(string $kind, array $arguments): ?string
    {
        if ($kind === 'postRequest' || $kind === '$.post') {
            return 'POST';
        }
        if ($kind === 'getRequest' || $kind === '$.get') {
            return 'GET';
        }
        $options = self::objectProperties($kind === 'fetch' ? ($arguments[1] ?? '{}') : ($arguments[0] ?? '{}')) ?? [];
        $declared = self::literal((string) ($options['method'] ?? $options['type'] ?? ''));
        if ($declared !== null && $declared !== '') {
            return strtoupper($declared);
        }
        return ($options['method'] ?? $options['type'] ?? null) === null ? 'GET' : null;
    }

    /**
     * La última expresión asignada a un nombre (`x`, `this.x`) antes de una posición, y dónde acaba la asignación.
     *
     * @param string $name
     * @param string $code
     * @param int $before
     * @return array{0: string, 1: int}|null
     */
    protected static function jsAssignment(string $name, string $code, int $before): ?array
    {
        $pattern = '/(?<![\w$.])' . preg_quote($name, '/') . '\s*=(?![=>])\s*/';
        if (preg_match_all($pattern, substr($code, 0, $before), $matches, PREG_OFFSET_CAPTURE) === 0) {
            return null;
        }
        $last = end($matches[0]);
        $start = $last[1] + strlen($last[0]);
        $expression = self::jsArguments($code . ')', $start)[0] ?? '';
        $expression = trim((string) preg_split('/\n\s*(?:const|let|var|if|return|[\w$.]+\s*=(?![=>])|[\w$.]+\()/', $expression)[0]);
        return [rtrim($expression, ';'), $start];
    }

    /**
     * Lo que manda un cuerpo: la lista de nombres, o null con el motivo si no se resuelve.
     *
     * @param string $expression
     * @param string $code
     * @param int $position Donde está la llamada.
     * @param int $depth
     * @return array{sent: string[]|null, out: string|null}
     */
    protected static function resolveBody(string $expression, string $code, int $position, int $depth): array
    {
        $expression = trim($expression);
        if ($expression === '' || $expression === '{}' || preg_match('/^new\s+FormData\(\s*\)$/', $expression) === 1) {
            return self::bodySent([]);
        }
        if (preg_match('/^new\s+FormData\((.+)\)$/s', $expression, $form) === 1) {
            return self::formBody($form[1], $code, $position);
        }
        if (preg_match('/^\$\.param\((.*)\)$/s', $expression, $param) === 1) {
            return self::resolveBody($param[1], $code, $position, $depth + 1);
        }
        if (str_starts_with($expression, '{')) {
            $properties = self::objectProperties($expression);
            return $properties === null ? self::bodyOut('objeto con propagación o claves calculadas') : self::bodySent(array_keys($properties));
        }
        if (preg_match('/^([\'"])([^\'"]*)\1$/', $expression, $string) === 1) {
            parse_str($string[2], $query);
            return self::bodySent(array_map('strval', array_keys($query)));
        }
        if ($depth < 3 && preg_match('/^(?:this\.)?[A-Za-z_$][\w$]*$/', $expression) === 1) {
            $assigned = self::jsAssignment($expression, $code, $position);
            if ($assigned === null) {
                return self::bodyOut('variable sin asignación en el archivo (parámetro de función)');
            }
            [$value, $from] = $assigned;
            $between = substr($code, $from, $position - $from);
            $quoted = preg_quote($expression, '/');
            if (preg_match('/^new\s+FormData\(.*\)$/s', $value) === 1 || str_starts_with($value, '{')) {
                $base = self::resolveBody($value, $code, $position, $depth + 1);
                if ($base['sent'] === null) {
                    return $base;
                }
                //Solo cuenta lo que se añade en un bloque que también contiene la llamada: un `set` de la rama hermana no viaja.
                $callBlocks = self::openBlocks($code, $from, $position);
                $added = [];
                if (preg_match_all('/(?<![\w$.])' . $quoted . '\.(?:set|append)\(\s*([\'"`])([^\'"`$]+)\1/', $between, $set, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
                    foreach ($set as $match) {
                        if (self::reaches($callBlocks, self::openBlocks($code, $from, $from + $match[0][1]))) {
                            $added[] = $match[2][0];
                        }
                    }
                }
                if (preg_match_all('/(?<![\w$.])' . $quoted . '(?:\.(\w+)|\[\s*[\'"]([^\'"]+)[\'"]\s*\])\s*=(?![=>])/', $between, $props, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
                    foreach ($props as $match) {
                        if (self::reaches($callBlocks, self::openBlocks($code, $from, $from + $match[0][1]))) {
                            $added[] = ($match[1][0] ?? '') !== '' ? $match[1][0] : $match[2][0];
                        }
                    }
                }
                if (preg_match('/(?<![\w$.])' . $quoted . '\.(?:set|append)\(\s*(?![\'"`][^\'"`$]+[\'"`])/', $between) === 1) {
                    return self::bodyOut('FormData con una clave dinámica');
                }
                return self::bodySent(array_merge($base['sent'], $added));
            }
            return self::resolveBody($value, $code, $position, $depth + 1);
        }
        return self::bodyOut('cuerpo no literal');
    }

    /**
     * Lo que manda el `FormData` de un formulario: se localiza por la cadena de selectores del JS (`$('[x]').find('form')`)
     * y sus campos los lee `formsIn` de la comprobación 70.
     *
     * @param string $argument
     * @param string $code
     * @param int $position
     * @return array{sent: string[]|null, out: string|null}
     */
    protected static function formBody(string $argument, string $code, int $position): array
    {
        $context = self::$formContext;
        $argument = (string) preg_replace('/(?:\[0\]|\.get\(0\))$/', '', trim($argument));
        $chain = self::selectorChain($argument, $code, $position, 0);
        if ($context === null || $chain === null) {
            return self::bodyOut('el FormData de un formulario que no se localiza (e.target, this, un parámetro)');
        }
        $anchor = null;
        $anchorIsForm = false;
        foreach (array_reverse($chain, true) as $i => $selector) {
            if (preg_match('/\[([\w-]+)|#([\w-]+)/', $selector, $found) === 1) {
                $anchor = ($found[1] ?? '') !== '' ? ['attr', $found[1]] : ['id', $found[2] ?? ''];
                $anchorIsForm = $i === array_key_last($chain) && str_starts_with(trim($selector), 'form');
                break;
            }
        }
        if ($anchor === null) {
            return self::bodyOut('el formulario del FormData no tiene un atributo o un id por el que localizarlo');
        }
        $tag = $anchor[0] === 'attr' ? '/<' . ($anchorIsForm ? 'form' : '[\w-]+') . '\b[^>]*?\s' . preg_quote($anchor[1], '/') . '(?=[\s=>\/])/i' : '/<' . ($anchorIsForm ? 'form' : '[\w-]+') . '\b[^>]*?\sid=["\']' . preg_quote($anchor[1], '/') . '["\']/i';
        $script = $context['script'];
        $moduleRoot = str_contains($script, '/Statics/') ? explode('/Statics/', $script, 2)[0] . '/' : dirname($script) . '/';
        foreach ([$moduleRoot, 'src/app/view/', 'src/app/lang/files/'] as $scope) {
            $candidates = [];
            foreach ($context['files'] as $relative) {
                if (!str_starts_with($relative, $scope) || (str_ends_with($relative, '.php') && !str_contains($relative, '/Views/') && !str_starts_with($relative, 'src/app/view/'))) {
                    continue;
                }
                $source = self::source($relative);
                if (!str_contains($source, $anchor[1])) {
                    continue;
                }
                $parsed = self::parseView($source);
                if (preg_match($tag, $parsed['html'], $hit, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }
                $line = substr_count(substr($parsed['html'], 0, $hit[0][1]), "\n") + 1;
                foreach (self::formsIn($parsed) as $form) {
                    if ($form['line'] >= $line) {
                        $candidates[$relative . ':' . $form['line']] = $form;
                        break;
                    }
                }
            }
            if (count($candidates) === 0) {
                continue;
            }
            //Entre vistas gemelas gana la que pinta el método que carga este JS.
            $painted = array_column(array_filter($context['index'], static fn (array $render): bool => str_contains((string) $render['body'], basename($script))), 'view');
            $own = array_filter($candidates, static fn (array $form, string $where): bool => count(array_filter($painted, static fn ($view): bool => str_ends_with(explode('.', explode(':', $where)[0])[0], '/' . ltrim((string) $view, '/')))) > 0, ARRAY_FILTER_USE_BOTH);
            $candidates = count($own) > 0 ? $own : $candidates;
            $shapes = array_unique(array_map(static fn (array $form): string => implode(',', $form['sent']) . '|' . implode(',', $form['dynamic']), $candidates));
            if (count($shapes) > 1) {
                return self::bodyOut('el formulario del FormData es ambiguo: ' . implode(', ', array_keys($candidates)));
            }
            $form = reset($candidates);
            return count($form['dynamic']) > 0 ? self::bodyOut('el formulario del FormData tiene campos con name dinámico') : ['sent' => $form['sent'], 'out' => null];
        }
        return self::bodyOut("el formulario del FormData (`{$anchor[1]}`) no se encuentra en las vistas");
    }

    /**
     * Los selectores que llevan a un elemento: `$('a')`, `document.querySelector('a')`, `x.find('b')` o una variable asignada a ellos.
     *
     * @param string $expression
     * @param string $code
     * @param int $position
     * @param int $depth
     * @return string[]|null
     */
    protected static function selectorChain(string $expression, string $code, int $position, int $depth): ?array
    {
        $expression = trim($expression);
        if (preg_match('/^(?:\$|jQuery|document\.querySelector)\(\s*([\'"])([^\'"]+)\1\s*\)$/', $expression, $direct) === 1) {
            return [$direct[2]];
        }
        if (preg_match('/^(.+)\.(?:find|querySelector)\(\s*([\'"])([^\'"]+)\2\s*\)$/s', $expression, $find) === 1) {
            $outer = self::selectorChain($find[1], $code, $position, $depth);
            return $outer === null ? null : array_merge($outer, [$find[3]]);
        }
        if ($depth < 4 && preg_match('/^[A-Za-z_$][\w$]*$/', $expression) === 1) {
            $assigned = self::jsAssignment($expression, $code, $position);
            return $assigned === null ? null : self::selectorChain($assigned[0], $code, $position, $depth + 1);
        }
        return null;
    }

    /**
     * Un cuerpo resuelto: sus nombres, sin repetir y en orden.
     *
     * @param string[] $list
     * @return array{sent: string[]|null, out: string|null}
     */
    protected static function bodySent(array $list): array
    {
        $list = array_values(array_unique(array_map('strval', $list)));
        sort($list);
        return ['sent' => $list, 'out' => null];
    }

    /**
     * Un cuerpo sin resolver, con su motivo.
     *
     * @param string $why
     * @return array{sent: string[]|null, out: string|null}
     */
    protected static function bodyOut(string $why): array
    {
        return ['sent' => null, 'out' => $why];
    }

    /**
     * Si un bloque abierto (sus llaves) está dentro de los que siguen abiertos en la llamada.
     *
     * @param int[] $callBlocks
     * @param int[] $blocks
     * @return bool
     */
    protected static function reaches(array $callBlocks, array $blocks): bool
    {
        return array_slice($callBlocks, 0, count($blocks)) === $blocks;
    }

    /**
     * El código de un archivo de `src/app`, o su sustituto de la lectura en curso.
     *
     * @param string $relative
     * @return string
     */
    protected static function source(string $relative): string
    {
        $path = self::$sourceContext['root'] . '/' . $relative;
        return self::$sourceContext['overrides'][$relative] ?? (is_file($path) ? (string) file_get_contents($path) : '');
    }

    /**
     * La línea entera de un texto en la que cae una posición.
     *
     * @param string $text
     * @param int $offset
     * @return string
     */
    protected static function lineAt(string $text, int $offset): string
    {
        $start = strrpos(substr($text, 0, $offset), "\n");
        $start = $start === false ? 0 : $start + 1;
        $end = strpos($text, "\n", $offset);
        return substr($text, $start, ($end === false ? strlen($text) : $end) - $start);
    }

    /**
     * Las llaves abiertas en `$to`, contando desde `$from` y sin mirar dentro de las cadenas.
     *
     * @param string $code
     * @param int $from
     * @param int $to
     * @return int[]
     */
    protected static function openBlocks(string $code, int $from, int $to): array
    {
        $stack = [];
        $quote = null;
        for ($i = $from; $i < $to; $i++) {
            $char = $code[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                $quote = $char;
            } elseif ($char === '{') {
                $stack[] = $i;
            } elseif ($char === '}') {
                array_pop($stack);
            }
        }
        return $stack;
    }

    /**
     * La URL de una petición: un camino literal, el atributo de la vista del que sale, o el motivo por el que no se resuelve.
     *
     * @param string $expression
     * @param string $code
     * @param int $position
     * @param int $depth
     * @return array{type: string, value: string}
     */
    protected static function resolveUrl(string $expression, string $code, int $position, int $depth): array
    {
        $expression = trim($expression);
        if ($expression === '') {
            return ['type' => 'out', 'value' => 'sin URL'];
        }
        if (preg_match('/^(?:[\w$.]+\s*\+\s*)?([\'"`])([\w\/.-]+)\1$/', $expression, $path) === 1 || preg_match('/^`\$\{[\w$.]+\}([\w\/.-]+)`$/', $expression, $template) === 1) {
            return ['type' => 'path', 'value' => trim($path[2] ?? $template[1] ?? '', '/')];
        }
        if (preg_match('/(?:\.attr|getAttribute)\(\s*[\'"]([\w-]+)[\'"]\s*\)|\.data\(\s*[\'"]([\w-]+)[\'"]\s*\)|\bdataset\.(\w+)/', $expression, $attribute) === 1) {
            if (($attribute[1] ?? '') !== '') {
                $name = $attribute[1];
            } elseif (($attribute[2] ?? '') !== '') {
                $name = 'data-' . $attribute[2];
            } else {
                $name = 'data-' . strtolower((string) preg_replace('/[A-Z]/', '-$0', $attribute[3] ?? ''));
            }
            return $name === 'action' ? ['type' => 'out', 'value' => 'la acción de un formulario de la vista'] : ['type' => 'attr', 'value' => $name];
        }
        if (preg_match('/\.action$/', $expression) === 1) {
            return ['type' => 'out', 'value' => 'la acción de un formulario de la vista'];
        }
        $inner = preg_match('/^(?:String|withQuery|new\s+URL)\((.+?)(?:\s*\|\|[^,]*)?(?:,.*)?\)$/s', $expression, $wrapped) === 1 ? trim($wrapped[1]) : $expression;
        $inner = (string) preg_replace('/\.href$/', '', $inner);
        if ($depth < 4 && preg_match('/^(?:this\.)?[A-Za-z_$][\w$]*$/', $inner) === 1) {
            $assigned = self::jsAssignment($inner, $code, $position);
            if ($assigned === null && str_starts_with($inner, 'this.')) {
                $assigned = self::jsAssignment($inner, $code, strlen($code));
            }
            return $assigned === null ? ['type' => 'out', 'value' => 'URL de un parámetro o de una variable global'] : self::resolveUrl($assigned[0], $code, $position, $depth + 1);
        }
        return ['type' => 'out', 'value' => 'URL dinámica'];
    }

    /**
     * Las rutas que pinta un atributo en el PHP del módulo del JS y en `src/app/view/`, resueltas con el motor de la 70:
     * `attr="<?= … ?>"` en una vista, `'attr' => …` en un arreglo y `attr="' . … . '"` en una cadena.
     *
     * @param string $attribute
     * @param string $script
     * @param string $scriptCode Para preferir el sitio cuya etiqueta lleva un selector que el JS usa.
     * @param string[] $phpFiles
     * @param list<array<string,mixed>> $index
     * @return array{routes: string[], out: string|null}
     */
    protected static function routesForAttribute(string $attribute, string $script, string $scriptCode, array $phpFiles, array $index): array
    {
        $moduleRoot = str_contains($script, '/Statics/') ? explode('/Statics/', $script, 2)[0] . '/' : dirname($script) . '/';
        $selectors = preg_match_all('/\[([\w-]+)/', $scriptCode, $named) > 0 ? array_diff(array_unique($named[1]), [$attribute]) : [];
        foreach ([$moduleRoot, 'src/app/view/'] as $scope) {
            $found = self::attributeSites($attribute, $scope, $phpFiles, $index);
            if (count($found) === 0) {
                continue;
            }
            $near = array_filter($found, static fn (array $site): bool => count(array_filter($selectors, static fn (string $selector): bool => preg_match('/(?<![\w-])' . preg_quote($selector, '/') . '(?![\w-])/', $site['line']) === 1)) > 0);
            $sites = count($near) > 0 ? $near : $found;
            $routes = array_values(array_unique(array_merge(...array_column($sites, 'routes'))));
            sort($routes);
            if (count($routes) === 0) {
                return ['routes' => [], 'out' => "el atributo `{$attribute}` no se resuelve a una ruta"];
            }
            return count($routes) > 1 ? ['routes' => [], 'out' => "el atributo `{$attribute}` es ambiguo: " . implode(', ', $routes)] : ['routes' => $routes, 'out' => null];
        }
        return ['routes' => [], 'out' => "el atributo `{$attribute}` no se pinta en el PHP del módulo ni en src/app/view"];
    }

    /**
     * Cada sitio de un ámbito donde el PHP pinta un atributo: la línea de la etiqueta y las rutas a las que se resuelve.
     *
     * @param string $attribute
     * @param string $scope
     * @param string[] $phpFiles
     * @param list<array<string,mixed>> $index
     * @return list<array{line: string, routes: string[]}>
     */
    protected static function attributeSites(string $attribute, string $scope, array $phpFiles, array $index): array
    {
        $sites = [];
        $quoted = preg_quote($attribute, '/');
        foreach ($phpFiles as $relative) {
            if (!str_starts_with($relative, $scope)) {
                continue;
            }
            $code = self::source($relative);
            if (!str_contains($code, $attribute)) {
                continue;
            }
            $isView = str_contains($relative, '/Views/') || str_starts_with($relative, 'src/app/view/');
            if ($isView) {
                $parsed = self::parseView($code);
                if (preg_match_all('/(?<![\w-])' . $quoted . '\s*=\s*["\']\s*\x01(\d+)\x02\s*["\']/', $parsed['html'], $found, PREG_OFFSET_CAPTURE) > 0) {
                    foreach ($found[1] as $i => $segment) {
                        $expression = rtrim(trim($parsed['segments'][(int) $segment[0]]['code']), ';');
                        $sites[] = ['line' => self::lineAt($parsed['html'], $found[0][$i][1]), 'routes' => self::resolveViewTarget($expression, (int) $segment[0], $parsed, $relative, $index)];
                    }
                }
            }
            $namespace = preg_match('/^\s*namespace\s+([\\\\\w]+)\s*;/m', $code, $ns) === 1 ? $ns[1] . '\\' : '';
            $class = !$isView && preg_match('/^\s*(?:(?:final|abstract)\s+)*class\s+(\w+)/m', $code, $cl) === 1 ? $namespace . $cl[1] : null;
            $uses = self::usesIn($code) + ['' => $namespace];
            foreach ($isView ? ['' => $code] : self::methodBodies($code) as $body) {
                if (preg_match_all('/[\'"]' . $quoted . '[\'"]\s*=>\s*|(?<![\w-])' . $quoted . '=\\\\?"\'\s*\.\s*/', $body, $matches, PREG_OFFSET_CAPTURE) === 0) {
                    continue;
                }
                $assign = static function (string $variable) use ($body): array {
                    $found = [];
                    if (preg_match_all('/\$' . preg_quote($variable, '/') . '\s*=(?![=>])\s*/', $body, $assignments, PREG_OFFSET_CAPTURE) > 0) {
                        foreach ($assignments[0] as $assignment) {
                            $found[] = self::expressionAt($body, $assignment[1] + strlen($assignment[0]));
                        }
                    }
                    return $found;
                };
                foreach ($matches[0] as $match) {
                    $expression = (string) preg_replace('/\s*\.\s*[\'"].*$/s', '', self::expressionAt($body, $match[1] + strlen($match[0])));
                    $resolved = self::resolveExpression($expression, $class, $uses, $assign, 0);
                    if ($resolved === null && $isView && preg_match('/^(?:[\\\\\w]+\()?\s*\$(\w+)\s*\)?$/', trim($expression), $variable) === 1) {
                        $resolved = self::resolveFromRenderers($variable[1], $relative, $index, 0);
                    }
                    $sites[] = ['line' => self::lineAt($body, $match[1]), 'routes' => $resolved ?? []];
                }
            }
        }
        return $sites;
    }

    /**
     * El patrón completo de cada ruta con nombre, del router (incluye el prefijo de su grupo).
     *
     * @param array<string,mixed> $routes
     * @return array<string,string>
     */
    protected static function routePatterns(array $routes): array
    {
        $patterns = [];
        $router = function_exists('get_router') ? get_router() : null;
        if ($router instanceof \Slim\App) {
            /** @var \Slim\Interfaces\RouteInterface $route */
            foreach ($router->getRouteCollector()->getRoutes() as $route) {
                $name = (string) $route->getName();
                if ($name !== '') {
                    $patterns[$name] = (string) $route->getPattern();
                }
            }
        }
        foreach ($routes as $name => $route) {
            if (!array_key_exists((string) $name, $patterns) && is_array($route) && is_string($route['route'] ?? null)) {
                $patterns[(string) $name] = $route['route'];
            }
        }
        return $patterns;
    }

    /**
     * Las rutas cuyo patrón entero casa con el final de un camino literal.
     *
     * @param string $path
     * @param array<string,string> $patterns
     * @param array<string,mixed> $routes El registro, para el método HTTP.
     * @param string|null $method
     * @return string[]
     */
    protected static function routesForPath(string $path, array $patterns, array $routes = [], ?string $method = null): array
    {
        $found = [];
        $fewest = PHP_INT_MAX;
        $subject = '/' . trim($path, '/');
        foreach ($patterns as $name => $pattern) {
            $regex = '';
            $trimmed = ltrim($pattern, '/');
            $length = strlen($trimmed);
            for ($i = 0; $i < $length; $i++) {
                $char = $trimmed[$i];
                if ($char === '{') {
                    $end = strpos($trimmed, '}', $i);
                    $i = $end === false ? $length : $end;
                    $regex .= '[^/]+';
                } elseif ($char === '[') {
                    $regex .= '(?:';
                } elseif ($char === ']') {
                    $regex .= ')?';
                } else {
                    $regex .= preg_quote($char, '#');
                }
            }
            $methods = array_map('strtoupper', (array) ($routes[$name]['method'] ?? []));
            if ($method !== null && count($methods) > 0 && !in_array($method, $methods, true) && !in_array('*', $methods, true)) {
                continue;
            }
            if ($trimmed !== '' && preg_match('#(?:^|/)' . $regex . '/?$#', $subject) === 1) {
                //Gana la ruta más concreta: la de menos marcadores, no la genérica que casa con todo.
                $count = substr_count($trimmed, '{');
                $found[$count][] = $name;
                $fewest = min($fewest, $count);
            }
        }
        $chosen = $found[$fewest] ?? [];
        sort($chosen);
        return $chosen;
    }

    /**
     * Los nombres de los marcadores `{x}` de un patrón: los manda la URL, no el cuerpo.
     *
     * @param string $pattern
     * @return string[]
     */
    protected static function placeholders(string $pattern): array
    {
        return preg_match_all('/\{(\w+)/', $pattern, $matches) > 0 ? $matches[1] : [];
    }

    /**
     * Lo que exige el método de una ruta y los de su clase a los que llama.
     *
     * @param mixed $controller `Clase:método` del registro de rutas.
     * @return array{required: string[], extraAllowed: bool, origin: array<string,string>, strictOrigin: string}
     */
    public static function handlerRequires($controller): array
    {
        $result = ['required' => [], 'extraAllowed' => true, 'origin' => [], 'strictOrigin' => ''];
        if (!is_string($controller) || !str_contains($controller, ':')) {
            return $result;
        }
        [$class, $method] = explode(':', $controller, 2);
        $pending = [[$class, $method, 0]];
        $seen = [];
        while (count($pending) > 0) {
            [$currentClass, $current, $depth] = array_shift($pending);
            if (array_key_exists($currentClass . '::' . $current, $seen) || !class_exists($currentClass) || !method_exists($currentClass, $current)) {
                continue;
            }
            $seen[$currentClass . '::' . $current] = true;
            $reflection = new \ReflectionMethod($currentClass, $current);
            $file = str_replace('\\', '/', (string) $reflection->getFileName());
            if (str_contains($file, '/vendor/')) {
                continue;
            }
            $body = self::methodSource($reflection);
            $code = is_file($file) ? (string) file_get_contents($file) : '';
            $uses = self::usesIn($code) + ['' => substr($currentClass, 0, (int) strrpos($currentClass, '\\') + 1)];
            $relative = str_contains($file, '/src/app/') ? 'src/app/' . explode('/src/app/', $file, 2)[1] : $file;
            $found = self::requiresIn($body, $currentClass, $uses, $relative, (int) $reflection->getStartLine());
            foreach ($found['required'] as $field) {
                $result['origin'][$field] = $result['origin'][$field] ?? $found['origin'][$field];
            }
            $result['required'] = array_values(array_unique(array_merge($result['required'], $found['required'])));
            if (!$found['extraAllowed']) {
                $result['extraAllowed'] = false;
                $result['strictOrigin'] = $result['strictOrigin'] !== '' ? $result['strictOrigin'] : $found['strictOrigin'];
            }
            if ($depth < self::READ_DEPTH && preg_match_all('/(?:\$this->|self::|static::)(\w+)\s*\(/', $body, $calls) > 0) {
                foreach ($calls[1] as $call) {
                    $pending[] = [$currentClass, $call, $depth + 1];
                }
            }
        }
        sort($result['required']);
        return $result;
    }

    /**
     * Lo que exige un código: `new Parameter` sin `optional` y las listas literales de `require_keys`, con su archivo:línea.
     *
     * @param string $body
     * @param string|null $class
     * @param array<string,string> $uses
     * @param string $file
     * @param int $firstLine
     * @return array{required: string[], extraAllowed: bool, origin: array<string,string>, strictOrigin: string}
     */
    public static function requiresIn(string $body, ?string $class, array $uses, string $file, int $firstLine): array
    {
        $code = '';
        foreach (token_get_all(str_starts_with(ltrim($body), '<?php') ? $body : "<?php\n" . $body) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $code .= is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) ? str_repeat("\n", substr_count($text, "\n")) : $text;
        }
        $offsetLine = str_starts_with(ltrim($body), '<?php') ? 0 : 1;
        $required = [];
        $origin = [];
        $extraAllowed = true;
        $strictOrigin = '';
        if (preg_match_all('/new\s+\\\\?(?:[\w\\\\]+\\\\)?Parameter\(/', $code, $news, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($news[0] as $new) {
                $arguments = self::jsArguments($code, $new[1] + strlen($new[0]));
                $name = self::literal($arguments[0] ?? '');
                if ($name === null && $class !== null && preg_match('/^(self|static|[\\\\\w]+)::([A-Z][A-Z0-9_]*)$/', trim($arguments[0] ?? ''), $constant) === 1) {
                    $owner = in_array(mb_strtolower($constant[1]), ['self', 'static'], true) ? $class : self::fullClass($constant[1], $uses);
                    $value = defined($owner . '::' . $constant[2]) ? constant($owner . '::' . $constant[2]) : null;
                    $name = is_string($value) ? $value : null;
                }
                $optional = false;
                foreach ($arguments as $i => $argument) {
                    if (preg_match('/^optional\s*:\s*(.+)$/s', $argument, $named) === 1) {
                        $optional = mb_strtolower(trim($named[1])) !== 'false';
                    } elseif ($i === 3 && !str_contains($argument, ':')) {
                        $optional = mb_strtolower(trim($argument)) !== 'false';
                    }
                }
                if ($name !== null && !$optional && !str_contains($name, '$')) {
                    $required[$name] = true;
                    $origin[$name] = $origin[$name] ?? $file . ':' . ($firstLine - $offsetLine + substr_count(substr($code, 0, $new[1]), "\n"));
                }
            }
        }
        if (preg_match_all('/require_keys\(\s*(\$\w+|\[[^\]]*\])\s*,\s*(\$\w+)/', $code, $calls, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($calls as $call) {
                $list = $call[1][0];
                if (str_starts_with($list, '$') && preg_match('/' . preg_quote($list, '/') . '\s*=\s*(\[[^\]]*\])\s*;/', $code, $assigned) === 1) {
                    $list = $assigned[1];
                }
                if (!str_starts_with($list, '[') || preg_match_all('/[\'"]([^\'"]+)[\'"]/', $list, $keys) === 0) {
                    continue;
                }
                foreach ($keys[1] as $key) {
                    $required[$key] = true;
                    $origin[$key] = $origin[$key] ?? $file . ':' . ($firstLine - $offsetLine + substr_count(substr($code, 0, $call[0][1]), "\n"));
                }
                $listVariable = preg_quote($call[1][0], '/');
                $input = preg_quote($call[2][0], '/');
                if (str_starts_with($call[1][0], '$') && preg_match('/count\(\s*' . $listVariable . '\s*\)\s*===?\s*count\(\s*' . $input . '\s*\)|count\(\s*' . $input . '\s*\)\s*===?\s*count\(\s*' . $listVariable . '\s*\)/', $code) === 1) {
                    $extraAllowed = false;
                    $strictOrigin = $strictOrigin !== '' ? $strictOrigin : $file . ':' . ($firstLine - $offsetLine + substr_count(substr($code, 0, $call[0][1]), "\n"));
                }
            }
        }
        $names = array_keys($required);
        sort($names);
        return ['required' => array_map('strval', $names), 'extraAllowed' => $extraAllowed, 'origin' => $origin, 'strictOrigin' => $strictOrigin];
    }

    /**
     * Las excepciones declaradas, o null si el archivo no se puede leer.
     *
     * @param string $root
     * @return array<string,mixed>|null
     */
    public static function loadDeclaredJs(string $root): ?array
    {
        $declared = json_decode((string) @file_get_contents($root . '/' . self::DECLARED_RELATIVE_PATH), true);
        if (!is_array($declared)) {
            return null;
        }
        foreach (self::SECTIONS as $section) {
            if (!is_array($declared[$section] ?? null)) {
                return null;
            }
        }
        return $declared;
    }

}
