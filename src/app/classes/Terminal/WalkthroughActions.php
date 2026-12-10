<?php

/**
 * WalkthroughActions.php
 */

namespace Terminal;

use PiecesPHP\Core\Atlas\Atlas;

/**
 * WalkthroughActions - Las acciones que hace una persona en una pantalla y cuáles tienen su recorrido real (comprobación 79, ADR 0098).
 *
 * Una acción es una ruta que pide una pantalla (un formulario de una vista resuelto por el motor de la comprobación 70 o
 * una petición del JavaScript de `src/app` resuelta por JsRequestFields) y que escribe: su método no es solo GET o, si lo
 * es, el mapa del código (`Atlas::writes()`) le ve alguna escritura. Tiene recorrido si alguna pieza de
 * `bin/tools/recorridos` la nombra en su lista `acciones`, que se lee por texto: una lista literal de nombres de ruta.
 *
 * Lo que NO ve: lo que esos dos motores no resuelven (se cuenta), el JavaScript de `src/statics` (se cuentan sus peticiones
 * sin resolverlas) y, en una ruta con marcadores, qué variante recorre la pieza: la cobertura es por nombre de ruta.
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class WalkthroughActions
{

    /**
     * La línea base: las acciones sin recorrido, relativa a la raíz del repositorio.
     *
     * @var string
     */
    const BASELINE_RELATIVE_PATH = 'files/dev/walkthrough-missing-actions.json';

    /**
     * La carpeta de las piezas de recorridos, relativa a la raíz.
     *
     * @var string
     */
    const PIECES_RELATIVE_DIR = 'bin/tools/recorridos';

    /**
     * El JavaScript que los motores no miran: se cuentan sus peticiones para la cobertura.
     *
     * @var string
     */
    const UNSEEN_JS_DIR = 'src/statics/core/js';

    /**
     * El conjunto de los que no son piezas en el corredor: la 79 lee las piezas con su mismo criterio.
     *
     * @var string
     */
    const HELPERS_PATTERN = '/(?<![\w$.])NO_SON_RECORRIDOS\s*=\s*new\s+Set\(\s*\[/';

    /**
     * El objeto que exporta una pieza.
     *
     * @var string
     */
    const EXPORTS_PATTERN = '/(?<![\w$.])module\.exports\s*=\s*\{/';

    /**
     * La lista `acciones` que EXPORTA una pieza: la literal de `acciones: [...]` o la constante que nombra el export
     * (`acciones` abreviado o `acciones: otra`), declarada una sola vez. Null si no exporta `pieza` y `acciones` o la lista
     * no es literal.
     *
     * @param string $code El código de la pieza.
     * @return string[]|null
     */
    public static function parseActions(string $code): ?array
    {
        $code = JsRequestFields::stripJsComments($code);
        if (preg_match_all(self::EXPORTS_PATTERN, $code, $found, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $properties = [];
        foreach (self::topLevelItems($code, $found[0][0][1] + strlen($found[0][0][0]), '}') ?? [] as $item) {
            if (preg_match('/^([A-Za-z_$][\w$]*)\s*(?::\s*(.+))?$/s', $item, $property) === 1) {
                $properties[$property[1]] = trim($property[2] ?? $property[1]);
            }
        }
        if (!array_key_exists('pieza', $properties) || !array_key_exists('acciones', $properties)) {
            return null;
        }
        $value = $properties['acciones'];
        if (str_starts_with($value, '[')) {
            return self::stringList($value, 1);
        }
        if (preg_match('/^[A-Za-z_$][\w$]*$/', $value) !== 1) {
            return null;
        }
        $declaration = '/(?<![\w$.])(?:const|let|var)\s+' . preg_quote($value, '/') . '\s*=\s*\[/';
        if (preg_match_all($declaration, $code, $declared, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        return self::stringList($code, $declared[0][0][1] + strlen($declared[0][0][0]));
    }

    /**
     * Los elementos de primer nivel desde justo después de una llave o corchete hasta su cierre, sin vacíos; null si no cierra.
     *
     * @param string $code
     * @param int $start
     * @param string $close `}` o `]`.
     * @return string[]|null
     */
    public static function topLevelItems(string $code, int $start, string $close): ?array
    {
        $items = [];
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
                    if ($char !== $close) {
                        return null;
                    }
                    $items[] = trim($current);
                    return array_values(array_filter($items, static fn (string $item): bool => $item !== ''));
                }
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $items[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }
        return null;
    }

    /**
     * Una lista literal de cadenas desde justo después de su `[`; null si algún elemento no es una cadena literal simple.
     *
     * @param string $code
     * @param int $start
     * @return string[]|null
     */
    public static function stringList(string $code, int $start): ?array
    {
        $items = self::topLevelItems($code, $start, ']');
        if ($items === null) {
            return null;
        }
        $names = [];
        foreach ($items as $item) {
            if (preg_match('/^([\'"])([^\'"\\\\\n]+)\1$/', $item, $literal) !== 1) {
                return null;
            }
            $names[] = $literal[2];
        }
        return $names;
    }

    /**
     * Las piezas de recorridos con sus acciones, leídas con el criterio del corredor: todo `.js` de su carpeta salvo los de
     * su `NO_SON_RECORRIDOS`. Una pieza que no se lee es un fallo.
     *
     * @param string $root Raíz del repositorio.
     * @param string|null $dir La carpeta de las piezas (con su corredor.js); null, la del repositorio.
     * @return array{pieces: array<string,string[]>, failures: string[]}
     */
    public static function pieces(string $root, ?string $dir = null): array
    {
        $dir = $dir ?? $root . '/' . self::PIECES_RELATIVE_DIR;
        $pieces = [];
        $failures = [];
        $runner = JsRequestFields::stripJsComments((string) @file_get_contents($dir . '/corredor.js'));
        $helpers = preg_match_all(self::HELPERS_PATTERN, $runner, $found, PREG_OFFSET_CAPTURE) === 1 ? self::stringList($runner, $found[0][0][1] + strlen($found[0][0][0])) : null;
        if ($helpers === null) {
            return ['pieces' => [], 'failures' => [self::PIECES_RELATIVE_DIR . '/corredor.js: no se lee su `NO_SON_RECORRIDOS = new Set([…])` como una lista literal: sin el criterio del corredor, la comprobación no sabe qué es una pieza']];
        }
        $files = glob($dir . '/*.js') ?: [];
        sort($files);
        foreach ($files as $path) {
            $file = basename($path);
            if (in_array($file, $helpers, true)) {
                continue;
            }
            $relative = self::PIECES_RELATIVE_DIR . '/' . $file;
            $actions = self::parseActions((string) file_get_contents($path));
            if ($actions === null) {
                $failures[] = "{$relative}: no se lee como pieza: su module.exports tiene que llevar `pieza` y `acciones`, y `acciones` ser una lista literal de nombres de ruta (o la constante que la declara una sola vez)";
                continue;
            }
            $pieces[$relative] = $actions;
        }
        if ($pieces === [] && $failures === []) {
            $failures[] = 'ninguna pieza en ' . self::PIECES_RELATIVE_DIR . ': el lector no ve ninguna y la comprobación no miró nada';
        }
        return ['pieces' => $pieces, 'failures' => $failures];
    }

    /**
     * Las rutas que piden las pantallas, con su origen, y la cobertura de los dos motores.
     *
     * @param list<array<string,mixed>> $forms El censo de la comprobación 70 (FormActionFields::census).
     * @param array<string,mixed> $declaredForms Su archivo de excepciones (`accion-declarada`).
     * @param list<array<string,mixed>> $requests El censo de JsRequestFields::censusJs.
     * @param array<string,mixed> $declaredJs Su archivo de excepciones (`url-declarada`).
     * @return array{targets: array<string,string[]>, stats: array<string,int>}
     */
    public static function screenTargets(array $forms, array $declaredForms, array $requests, array $declaredJs): array
    {
        $targets = [];
        $stats = ['forms' => count($forms), 'formsResolved' => 0, 'formsOff' => 0, 'formsUnresolved' => 0, 'requests' => count($requests), 'requestsResolved' => 0, 'requestsUnresolved' => 0];
        $manualForms = is_array($declaredForms['accion-declarada'] ?? null) ? $declaredForms['accion-declarada'] : [];
        foreach ($forms as $form) {
            $routes = array_map('strval', array_keys((array) ($form['targets'] ?? [])));
            $manual = $manualForms[(string) $form['key']] ?? null;
            if ($routes === [] && is_array($manual) && is_string($manual['ruta'] ?? null)) {
                $routes = [$manual['ruta']];
            }
            if ($routes === []) {
                $stats[($form['out'] ?? null) === 'módulo apagado' ? 'formsOff' : 'formsUnresolved']++;
                continue;
            }
            $stats['formsResolved']++;
            foreach ($routes as $route) {
                $targets[$route][] = "{$form['file']}:{$form['line']} (formulario)";
            }
        }
        $manualJs = is_array($declaredJs['url-declarada'] ?? null) ? $declaredJs['url-declarada'] : [];
        foreach ($requests as $request) {
            $routes = array_map('strval', (array) ($request['routes'] ?? []));
            $manual = $manualJs[(string) $request['key']] ?? null;
            if ($routes === [] && is_array($manual) && is_string($manual['ruta'] ?? null)) {
                $routes = [$manual['ruta']];
            }
            if ($routes === []) {
                $stats['requestsUnresolved']++;
                continue;
            }
            $stats['requestsResolved']++;
            foreach ($routes as $route) {
                $targets[$route][] = "{$request['file']}:{$request['line']} (petición JS)";
            }
        }
        ksort($targets);
        return ['targets' => $targets, 'stats' => $stats];
    }

    /**
     * Los métodos HTTP de una ruta del registro, en mayúsculas.
     *
     * @param array<string,mixed> $route
     * @return string[]
     */
    public static function methods(array $route): array
    {
        $methods = [];
        foreach ((array) ($route['method'] ?? []) as $method) {
            foreach (preg_split('/[|,\s]+/', strtoupper((string) $method)) ?: [] as $one) {
                if ($one !== '') {
                    $methods[] = $one;
                }
            }
        }
        return array_values(array_unique($methods));
    }

    /**
     * Las acciones: de las rutas que piden las pantallas, las registradas cuyo método no es solo GET o con escrituras según el mapa.
     *
     * @param array<string,string[]> $targets Ruta => sus orígenes (screenTargets()).
     * @param array<string,mixed> $routes El registro de rutas.
     * @return array{actions: array<string,array{methods: string[], why: string, origins: string[]}>, stats: array<string,int>}
     */
    public static function actions(array $targets, array $routes): array
    {
        $actions = [];
        $stats = ['targets' => count($targets), 'unregistered' => 0, 'get' => 0, 'getWrites' => 0, 'getUnseen' => 0];
        foreach ($targets as $route => $origins) {
            if (!is_array($routes[$route] ?? null)) {
                $stats['unregistered']++;
                continue;
            }
            $methods = self::methods($routes[$route]);
            if (array_diff($methods, ['GET', 'HEAD']) !== [] || $methods === []) {
                $actions[$route] = ['methods' => $methods, 'why' => 'método ' . implode('|', $methods), 'origins' => $origins];
                continue;
            }
            $stats['get']++;
            $writes = Atlas::writes($route);
            $total = is_array($writes) && is_int($writes['total'] ?? null) ? $writes['total'] : 0;
            if ($total > 0) {
                $stats['getWrites']++;
                $actions[$route] = ['methods' => $methods, 'why' => "GET con {$total} escritura(s) según el mapa", 'origins' => $origins];
            } elseif (is_array($writes) && (array) ($writes['unseen'] ?? []) !== []) {
                $stats['getUnseen']++;
            }
        }
        return ['actions' => $actions, 'stats' => $stats];
    }

    /**
     * Compara las acciones con lo que declaran las piezas y con la línea base.
     *
     * @param array<string,mixed> $actions Ruta => datos (actions()).
     * @param array<string,string[]> $pieces Pieza => sus acciones.
     * @param array{count: int, missing: string[]}|null $baseline null si no hay línea base que comparar.
     * @param string[] $registered Los nombres de las rutas registradas.
     * @param string[] $off Las rutas declaradas sin registrar que son de un módulo apagado.
     * @return array{failures: string[], notices: string[], missing: string[], covered: array<string,string[]>, outside: string[]}
     */
    public static function compare(array $actions, array $pieces, ?array $baseline, array $registered, array $off = []): array
    {
        $failures = [];
        $notices = [];
        $covered = [];
        $registeredSet = array_flip($registered);
        foreach ($pieces as $piece => $names) {
            foreach ($names as $name) {
                if (!array_key_exists($name, $registeredSet)) {
                    if (in_array($name, $off, true)) {
                        $notices[] = "{$piece} declara `{$name}`, de un módulo apagado: no aplica aquí";
                    } else {
                        $failures[] = "{$piece} declara la acción `{$name}`, que no es una ruta registrada: corrige el nombre (es el de la ruta, no su URL)";
                    }
                    continue;
                }
                $covered[$name][] = $piece;
            }
        }
        $missing = array_values(array_diff(array_keys($actions), array_keys($covered)));
        sort($missing);
        $outside = array_values(array_diff(array_keys($covered), array_keys($actions)));
        sort($outside);
        if ($baseline !== null) {
            foreach (array_diff($missing, $baseline['missing']) as $route) {
                $failures[] = "acción sin recorrido: `{$route}` (" . implode(', ', array_slice((array) ($actions[$route]['origins'] ?? []), 0, 3)) . '); recórrela en una pieza de ' . self::PIECES_RELATIVE_DIR . ' y nómbrala en su `acciones`: la lista de ' . self::BASELINE_RELATIVE_PATH . ' solo baja';
            }
            $gone = array_values(array_diff($baseline['missing'], $missing));
            if ($gone !== []) {
                $notices[] = 'ya no están sin recorrido (lo ganaron o dejaron de ser acción): ' . implode(', ', $gone) . '; regenera la línea base con bin/cli verify-integrity update-walkthrough-actions=yes en el commit que la baja';
            }
        }
        return ['failures' => $failures, 'notices' => $notices, 'missing' => $missing, 'covered' => $covered, 'outside' => $outside];
    }

    /**
     * La línea base, o null si no se lee o no tiene su forma; si su cifra no cuadra con su lista, lo dice en $error.
     *
     * @param string $root
     * @param string|null $error
     * @param string|null $path Otra línea base (absoluta); null, la del repositorio.
     * @return array{count: int, missing: string[]}|null
     */
    public static function loadBaseline(string $root, ?string &$error = null, ?string $path = null): ?array
    {
        $error = null;
        $document = json_decode((string) @file_get_contents($path ?? $root . '/' . self::BASELINE_RELATIVE_PATH), true);
        if (!is_array($document) || !is_int($document['count'] ?? null) || !is_array($document['missing'] ?? null)) {
            $error = self::BASELINE_RELATIVE_PATH . ' no se puede leer o le falta «count» o «missing»: sin línea base no hay trinquete (bin/cli verify-integrity update-walkthrough-actions=yes)';
            return null;
        }
        $missing = array_values(array_map('strval', $document['missing']));
        if (count($missing) !== $document['count']) {
            $error = self::BASELINE_RELATIVE_PATH . ": «count» dice {$document['count']} y «missing» tiene " . count($missing) . ': regenérala con su herramienta';
        }
        return ['count' => count($missing), 'missing' => $missing];
    }

    /**
     * El documento de la línea base para unas acciones sin recorrido.
     *
     * @param string[] $missing
     * @return array<string,mixed>
     */
    public static function baselineDocument(array $missing): array
    {
        sort($missing);
        return [
            'why' => 'Cada acción que hace una persona en una pantalla tiene su recorrido real (ADR 0098, Decisión 2): esta lista de acciones sin recorrido solo baja (comprobación 79 de bin/cli verify-integrity).',
            'metodo' => 'bin/cli verify-integrity update-walkthrough-actions=yes. Acción: ruta registrada que pide un formulario de una vista (motor de la comprobación 70) o una petición del JS de src/app (JsRequestFields), cuyo método no es solo GET o que, siendo GET, tiene escrituras según Atlas::writes(). Con recorrido: la nombra el `acciones` de alguna pieza de bin/tools/recorridos. No mira el JS de src/statics.',
            'count' => count($missing),
            'missing' => $missing,
        ];
    }

    /**
     * Las peticiones del JavaScript que los motores no miran (`src/statics/core/js`), contadas sin resolver.
     *
     * @param string $root
     * @return array{files: int, requests: int}
     */
    public static function unseenRequests(string $root): array
    {
        $output = shell_exec('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -z -- ' . escapeshellarg(self::UNSEEN_JS_DIR));
        $files = 0;
        $requests = 0;
        foreach (is_string($output) ? explode("\0", $output) : [] as $relative) {
            if (!str_ends_with($relative, '.js') || str_ends_with($relative, '.min.js') || !is_file($root . '/' . $relative)) {
                continue;
            }
            $files++;
            $code = JsRequestFields::stripJsComments((string) file_get_contents($root . '/' . $relative));
            //Sin las definiciones (`function postRequest(` de helpers.js): no son peticiones.
            $requests += (int) preg_match_all(JsRequestFields::CALL_PATTERN, $code) - (int) preg_match_all('/\bfunction\s+(?:postRequest|getRequest|fetch)\(/', $code);
        }
        return ['files' => $files, 'requests' => $requests];
    }

    /**
     * El canario del lector de `acciones`. Null si ve.
     *
     * @return string|null
     */
    public static function canary(): ?string
    {
        $short = "//const acciones = ['zz-comentada']\nconst pieza = 'zz'\nconst acciones = [\n    'zz-uno', // la primera\n    \"zz-dos\",\n]\nmodule.exports = { pieza, archivos, acciones, casos }\n";
        if (self::parseActions($short) !== ['zz-uno', 'zz-dos']) {
            return 'el lector no da las dos acciones de la forma abreviada (o lee la comentada): ' . json_encode(self::parseActions($short));
        }
        $other = "const acciones = ['zz-no']\nconst otras = ['zz-si']\nmodule.exports = { pieza: 'zz', acciones: otras }\n";
        if (self::parseActions($other) !== ['zz-si']) {
            return 'con `acciones: otras` el lector no lee la constante exportada: ' . json_encode(self::parseActions($other));
        }
        $bad = [
            'una variable en la lista' => "const acciones = ['zz-uno', OTRA]\nmodule.exports = { pieza: 'zz', acciones }\n",
            'una plantilla' => "module.exports = { pieza: 'zz', acciones: [`zz-\${x}`] }\n",
            'sin exportarla' => "const acciones = ['zz-uno']\nmodule.exports = { pieza: 'zz', casos }\n",
            'sin pieza' => "module.exports = { acciones: ['zz-uno'] }\n",
            'una llamada' => "module.exports = { pieza: 'zz', acciones: lista() }\n",
            'dos declaraciones' => "const acciones = ['zz-uno']\nlet acciones = ['zz-dos']\nmodule.exports = { pieza: 'zz', acciones }\n",
        ];
        foreach ($bad as $why => $code) {
            if (self::parseActions($code) !== null) {
                return "el lector acepta una pieza que no vale ({$why})";
            }
        }
        if (self::parseActions("module.exports = { pieza: 'zz', acciones: [] }\n") !== []) {
            return 'el lector no acepta la lista vacía en el module.exports';
        }
        return null;
    }

}
