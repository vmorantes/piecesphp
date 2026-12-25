<?php

/**
 * InternalNames.php
 */

namespace Terminal;

use PiecesPHP\PublicSite\SiteLint;

/**
 * InternalNames - Los nombres internos del equipo en los COMENTARIOS del código que viaja en la distribución.
 *
 * Trinquete por archivo y categoría: subir falla, un archivo nuevo empieza en cero y bajar pide rehacer la línea base.
 * Lee comentarios, nunca cadenas ni código: PHP con PhpToken, JS, TS, SCSS y CSS con SiteLint::withoutComments(), Python
 * con su módulo tokenize y shell con el lector de esta clase. Lo que no se puede leer se declara, no se cuenta a ojo.
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class InternalNames
{

    /**
     * La línea base, relativa a la raíz del repositorio.
     *
     * @var string
     */
    const BASELINE_RELATIVE_PATH = 'files/dev/internal-names-baseline.json';

    /**
     * Lo que no viaja, relativo a la raíz del repositorio.
     *
     * @var string
     */
    const EXCLUDE_RELATIVE_PATH = 'bin/distribution-exclude.txt';

    /**
     * La orden que rehace la línea base.
     *
     * @var string
     */
    const UPDATE_COMMAND = 'bin/cli verify-integrity update-internal-names=yes';

    /**
     * La orden que lista cada aparición.
     *
     * @var string
     */
    const LIST_COMMAND = 'bin/cli verify-integrity list-internal-names=yes';

    /**
     * Cada categoría con lo que se lee en los avisos.
     *
     * @var array<string,string>
     */
    const CATEGORIES = [
        'owner' => 'siglas de quien decide el producto',
        'question' => 'número de pregunta',
        'finding' => 'número de hallazgo',
        'message' => 'número de mensaje entre sesiones',
        'answer' => 'número de mensaje al dueño',
        'round' => 'nombre de ronda',
        'date' => 'fecha de trabajo',
        'entry' => 'cita T del registro interno',
        'register' => 'mención al registro interno',
    ];

    /**
     * El patrón de cada categoría. El de `date` da candidatas: las filtra isWorkDate().
     *
     * @var array<string,string>
     */
    const PATTERNS = [
        'owner' => '/(?<![\w.$-])PO(?![\w-])/u',
        //Con un solo dígito son pasos y principios, no preguntas.
        //Fuera, el formato P12, el percentil 95 y la curva P256 cuando lo dicen: solos, son preguntas de verdad.
        'question' => '/(?<![\w-])(?<!percentil )(?<!curva )P(?!12\b)\d{2,3}(?!\w)/u',
        //Del 1 al 6 son los títulos de HTML; 264 y 265, códecs de vídeo.
        'finding' => '/(?<![\w-])H(?!26[45]\b)(?:[7-9]|\d{2,4})(?!\w)/u',
        //Ni entidades de HTML ni anclas de una URL, ni un color de cifras repetidas.
        'message' => '/(?<![\w&#\/.…=-])#(?!(\d)\1{2,3}\b)\d{3,4}(?![\w;])/u',
        'answer' => '/(?<![\w-])A-\d{3,4}(?!\w)/u',
        //Tres letras con J delante; las de dos, solo tras su palabra.
        'round' => '/(?<![\w-])(?:J(?!PG|WT|SX|IT|RE\b|DK|PY|SR|AR\b|AN\b|UN\b|UL\b)[A-Z]{2}(?:-\d+)?|(?i:bloques?|lotes?|rondas?) (?!(?:IA|JS|UN|SU|DE|EN|UI|IF|IP|ID|OK|OR|AS|NO)\b)[A-Z]{2}(?:-\d+)?)(?!\w)/u',
        //Ni el nombre de un archivo de actualización ni la cita que exige la marca de desuso.
        'date' => '/(?<![\w-])(?<!decisiones-del-po )\d{4}-\d{2}-\d{2}(?!\w|-\w)/u',
        //Con una sola cifra son pasos de una tarea; pegada a una cifra, la hora de una fecha ISO.
        'entry' => '/(?<![\w-])T\d{2,3}(?!\w|:\d)/u',
        'register' => '/(?<![\w-])(?:pendientes\.md|pendientes \d{3}\.\d+|(?:context\/)?18-siguientes-ventanas|context\/18\b|(?i:doc(?:umento)?\.?) 18\b|(?i:el) 18 (?=T\d))/u',
    ];

    /**
     * Lo que no se mira, dicho en la línea de la comprobación y en la línea base.
     *
     * @var string
     */
    const NOT_SEEN = 'las cadenas (tampoco las de las suites: los nombres de sus casos) ni los docstring; los comentarios del tema (src/statics/plugins/fomantic-piecesphp, que se genera en su repositorio); terceros, minificados y generados; los nombres de ronda de dos letras sin «bloque», «lote» o «ronda» delante; LEY y ADR';

    /**
     * Desde qué día una fecha completa es de trabajo: antes son versiones de protocolos y ejemplos.
     *
     * @var string
     */
    const WORK_DATE_SINCE = '2026-08-01';

    /**
     * Lo de terceros o generado, por prefijo; en plugins/ está también el tema, que se genera en su repositorio.
     *
     * @var string[]
     */
    const EXCLUDED_PREFIXES = ['src/vendor/', 'src/statics/plugins/', 'src/statics/server-delegated/', 'bin/tools/vendor/', 'bin/tools/phpfmt/', 'bin/tools/js-beautify/'];

    /**
     * El lenguaje de cada extensión; un archivo sin extensión lo dice su primera línea.
     *
     * @var array<string,string>
     */
    const LANGUAGES = [
        'php' => 'php', 'html' => 'html', 'js' => 'js', 'cjs' => 'js', 'mjs' => 'js', 'ts' => 'js', 'scss' => 'scss', 'css' => 'css',
        'sh' => 'shell', 'bash' => 'shell', 'zsh' => 'shell', 'py' => 'python',
        'htaccess' => 'hash', 'gitignore' => 'hash', 'editorconfig' => 'hash', 'neon' => 'hash', 'txt' => 'hash',
    ];

    /**
     * Los comentarios de Python por su módulo tokenize: recibe {ruta: código} y da {ruta: [[línea, texto]] o null}.
     *
     * @var string
     */
    const PYTHON_READER = <<<'PY'
import io, json, sys, tokenize
out = {}
for path, code in json.load(sys.stdin).items():
    try:
        out[path] = [[t.start[0], t.string] for t in tokenize.generate_tokens(io.StringIO(code).readline) if t.type == tokenize.COMMENT]
    except Exception:
        out[path] = None
json.dump(out, sys.stdout)
PY;

    /**
     * Los archivos no ignorados de src/ y bin/ que viajan, con su código; null si git no lista nada.
     *
     * @param string $root
     * @return array{sources:array<string,string>,unseen:array<string,int>,stays:int}|null
     */
    public static function sources(string $root): ?array
    {
        $output = shell_exec('git --no-optional-locks -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files -z --cached --others --exclude-standard -- src bin 2>/dev/null');
        $listed = is_string($output) ? array_values(array_unique(array_filter(explode("\0", $output), static fn (string $file): bool => $file !== ''))) : [];
        $exclude = @file($root . '/' . self::EXCLUDE_RELATIVE_PATH, \FILE_IGNORE_NEW_LINES);
        if ($listed === [] || !is_array($exclude)) {
            return null;
        }
        sort($listed);
        $all = array_fill_keys($listed, true);
        $result = ['sources' => [], 'unseen' => [], 'stays' => 0];
        foreach ($listed as $relative) {
            $path = $root . '/' . $relative;
            if (!is_file($path) || is_link($path) || self::isForeign($relative, $all)) {
                continue;
            }
            if (!self::travels($relative, $exclude)) {
                $result['stays']++;
                continue;
            }
            $code = (string) file_get_contents($path);
            if (self::language($relative, $code) === null) {
                $extension = pathinfo($relative, \PATHINFO_EXTENSION);
                $kind = $extension !== '' ? '.' . strtolower($extension) : 'sin extensión';
                $result['unseen'][$kind] = ($result['unseen'][$kind] ?? 0) + 1;
                continue;
            }
            $result['sources'][$relative] = $code;
        }
        ksort($result['unseen']);
        return $result;
    }

    /**
     * Si un archivo es de terceros, minificado o generado (el JS que sale de un TS del repositorio).
     *
     * @param string $relative
     * @param array<string,bool> $all Todos los archivos listados.
     * @return bool
     */
    public static function isForeign(string $relative, array $all = []): bool
    {
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }
        $typescript = (string) preg_replace('#^src/statics/core/js/(.+)\.js$#', 'src/statics/core/ts/$1.ts', $relative);
        return str_contains($relative, '/node_modules/') || str_contains($relative, '.min.') || ($typescript !== $relative && isset($all[$typescript]));
    }

    /**
     * Si un archivo viaja según las líneas de bin/distribution-exclude.txt: rutas o globs desde la raíz, que se llevan su carpeta.
     *
     * @param string $relative
     * @param string[] $exclude
     * @return bool
     */
    public static function travels(string $relative, array $exclude): bool
    {
        foreach ($exclude as $pattern) {
            $pattern = rtrim($pattern, "\r/");
            if ($pattern === '' || $pattern[0] === '#') {
                continue;
            }
            if ($relative === $pattern || str_starts_with($relative, $pattern . '/')) {
                return false;
            }
            if (strpbrk($pattern, '*?[') !== false) {
                $depth = substr_count($pattern, '/') + 1;
                if (fnmatch($pattern, implode('/', array_slice(explode('/', $relative), 0, $depth)), \FNM_PATHNAME)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * El lenguaje con el que se leen los comentarios de un archivo, o null si no se mira.
     *
     * @param string $relative
     * @param string $code
     * @return string|null
     */
    public static function language(string $relative, string $code): ?string
    {
        $extension = strtolower(pathinfo($relative, \PATHINFO_EXTENSION));
        if ($extension !== '') {
            return self::LANGUAGES[$extension] ?? null;
        }
        if (preg_match('/^#!.*?\b(php|python|bash|sh|zsh|node)[\d.]*\b/', strtok($code, "\n") ?: '', $match) !== 1) {
            return null;
        }
        return ['php' => 'php', 'python' => 'python', 'node' => 'js'][$match[1]] ?? 'shell';
    }

    /**
     * Las apariciones de unos archivos, por archivo y categoría, y los que no se pudieron leer.
     *
     * @param array<string,string> $sources Ruta relativa => código.
     * @param list<array{archivo:string,texto:string,motivo:string}> $exceptions Trozos de comentario que no son nombres internos.
     * @return array{hits:array<string,array<string,list<array{line:int,text:string}>>>,languages:array<string,int>,unread:string[],stale:string[]}
     */
    public static function census(array $sources, array $exceptions = []): array
    {
        $exempt = [];
        foreach ($exceptions as $exception) {
            $exempt[$exception['archivo']][$exception['texto']] = false;
        }
        $languages = [];
        $python = [];
        $comments = [];
        foreach ($sources as $relative => $code) {
            $language = (string) self::language($relative, $code);
            $languages[$language] = ($languages[$language] ?? 0) + 1;
            //Sin nada que parezca un nombre en el archivo entero no hay comentario que leer.
            if (self::find($code) === []) {
                continue;
            }
            if ($language === 'python') {
                $python[$relative] = $code;
            } else {
                $comments[$relative] = self::comments($code, $language);
            }
        }
        if ($python !== []) {
            $comments += self::pythonComments($python);
        }
        $hits = [];
        $unread = [];
        foreach ($comments as $relative => $pieces) {
            if ($pieces === null) {
                $unread[] = $relative;
                continue;
            }
            foreach ($pieces as [$start, $text]) {
                foreach (explode("\n", $text) as $offset => $row) {
                    foreach (array_keys($exempt[$relative] ?? []) as $fragment) {
                        $fragment = (string) $fragment;
                        //Entero: exceptuar un nombre corto no puede tapar el largo que empieza igual.
                        $whole = '/(?<!\w)' . preg_quote($fragment, '/') . '(?!\w)/u';
                        $masked = preg_match('//u', $row) === 1 ? (string) preg_replace($whole, "\x01", $row) : $row;
                        if ($masked !== $row) {
                            $exempt[$relative][$fragment] = true;
                            $row = $masked;
                        }
                    }
                    foreach (self::find($row) as $category => $names) {
                        foreach ($names as $name) {
                            $hits[$relative][$category][] = ['line' => $start + $offset, 'text' => $name];
                        }
                    }
                }
            }
        }
        ksort($hits);
        ksort($languages);
        sort($unread);
        $stale = [];
        foreach ($exempt as $relative => $fragments) {
            foreach (array_keys($fragments, false, true) as $fragment) {
                $stale[] = "{$relative} «{$fragment}»";
            }
        }
        return ['hits' => $hits, 'languages' => $languages, 'unread' => $unread, 'stale' => $stale];
    }

    /**
     * Los nombres internos de un texto, por categoría.
     *
     * @param string $text
     * @return array<string,string[]>
     */
    public static function find(string $text): array
    {
        if (preg_match('//u', $text) !== 1) {
            $text = mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
        }
        $found = [];
        foreach (self::PATTERNS as $category => $pattern) {
            if ((int) preg_match_all($pattern, $text, $matches) === 0) {
                continue;
            }
            $names = $category === 'date' ? array_values(array_filter($matches[0], [self::class, 'isWorkDate'])) : $matches[0];
            if ($names !== []) {
                $found[$category] = $names;
            }
        }
        return $found;
    }

    /**
     * Si una fecha AAAA-MM-DD existe y es de WORK_DATE_SINCE en adelante.
     *
     * @param string $date
     * @return bool
     */
    public static function isWorkDate(string $date): bool
    {
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        return checkdate($month, $day, $year) && $date >= self::WORK_DATE_SINCE;
    }

    /**
     * Los comentarios de un código, cada uno con su línea; null si no se puede leer con fiabilidad.
     *
     * @param string $code
     * @param string $language Uno de los valores de LANGUAGES, menos python.
     * @return list<array{0:int,1:string}>|null
     */
    public static function comments(string $code, string $language): ?array
    {
        $code = str_replace("\r\n", "\n", $code);
        return match ($language) {
            'php' => self::phpComments($code),
            'html' => self::htmlComments($code),
            'js', 'scss' => self::maskedComments($code, 'js'),
            'css' => self::maskedComments($code, 'css'),
            'shell' => self::shellComments($code),
            'hash' => self::hashLines($code),
            default => null,
        };
    }

    /**
     * Los de PHP y los de su HTML: <!-- -->, y los de <script> y <style>.
     *
     * @param string $code
     * @return list<array{0:int,1:string}>|null
     */
    private static function phpComments(string $code): ?array
    {
        $comments = [];
        $html = '';
        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->is(\T_INLINE_HTML)) {
                $html .= $token->text;
                continue;
            }
            if ($token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                $comments[] = [$token->line, $token->text];
            }
            //La isla de PHP se queda en un 0 y sus saltos: las líneas del HTML no se mueven.
            $html .= ($token->is([\T_OPEN_TAG, \T_OPEN_TAG_WITH_ECHO]) ? '0' : '') . str_repeat("\n", substr_count($token->text, "\n"));
        }
        $inHtml = self::htmlComments($html);
        return $inHtml === null ? null : array_merge($comments, $inHtml);
    }

    /**
     * @param string $html
     * @return list<array{0:int,1:string}>|null
     */
    private static function htmlComments(string $html): ?array
    {
        $comments = [];
        $found = preg_match_all('~<!--.*?-->|<script\b([^>]*)>(.*?)</script>|<style\b[^>]*>(.*?)</style>~is', $html, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
        if ($found === false) {
            return null;
        }
        foreach ($matches as $match) {
            $script = $match[2][0] ?? null;
            $style = $match[3][0] ?? null;
            $offset = (int) ($match[$script !== null ? 2 : ($style !== null ? 3 : 0)][1] ?? 0);
            $line = substr_count($html, "\n", 0, $offset) + 1;
            if ($script === null && $style === null) {
                $comments[] = [$line, (string) $match[0][0]];
                continue;
            }
            //Un <script> de datos (JSON, plantillas) no tiene comentarios.
            if ($script !== null && preg_match('~(?<![\w-])type\s*=\s*["\']?+(?!text/javascript|application/javascript|module|["\'])~i', (string) ($match[1][0] ?? '')) === 1) {
                continue;
            }
            $inner = self::maskedComments((string) ($script ?? $style), $script !== null ? 'js' : 'css');
            if ($inner === null) {
                return null;
            }
            foreach ($inner as [$innerLine, $text]) {
                $comments[] = [$line + $innerLine - 1, $text];
            }
        }
        return $comments;
    }

    /**
     * Los de JS, TS, SCSS o CSS: lo que SiteLint::withoutComments() deja en blanco, con el código tapado y sus saltos.
     *
     * @param string $code
     * @param string $kind js o css
     * @return list<array{0:int,1:string}>|null
     */
    private static function maskedComments(string $code, string $kind): ?array
    {
        //Tras estas palabras empieza una expresión regular; withoutComments() solo lo sabe tras un signo.
        $readable = $kind === 'js' ? (string) preg_replace('~\b(retur|typeo|cas)[nfe](?=\s*/(?![/*]))~', '$1(', $code) : $code;
        //Centinela: si el comentario del final no se ve, quedó una cadena abierta y lo leído no vale.
        $sentinel = "\n/*fin*/";
        $blanked = SiteLint::withoutComments($readable . $sentinel, $kind);
        if (strlen($readable) !== strlen($code) || strlen($blanked) !== strlen($code . $sentinel) || !str_ends_with($blanked, "\n       ")) {
            return null;
        }
        $rows = [];
        $plain = explode("\n", $readable);
        $original = explode("\n", $code);
        foreach (explode("\n", $blanked) as $index => $row) {
            if (!isset($plain[$index]) || $row === $plain[$index]) {
                continue;
            }
            $text = '';
            for ($i = 0, $length = strlen($row); $i < $length; $i++) {
                $text .= $row[$i] !== $plain[$index][$i] || ctype_space($row[$i]) ? $original[$index][$i] : "\x01";
            }
            $rows[] = [$index + 1, $text];
        }
        return $rows;
    }

    /**
     * Los de shell: una almohadilla que empieza palabra, fuera de comillas y de los documentos incrustados.
     *
     * @param string $code
     * @return list<array{0:int,1:string}>|null null si acaba con una comilla o un documento sin cerrar
     */
    private static function shellComments(string $code): ?array
    {
        $comments = [];
        $length = strlen($code);
        $pending = [];
        //Cada $( abierto: si estaba entre comillas y cuántos paréntesis lleva dentro.
        $quoted = [];
        $depths = [];
        $inDouble = false;
        for ($i = 0; $i < $length; $i++) {
            $char = $code[$i];
            if ($char === '\\') {
                $i++;
                continue;
            }
            if ($char === '$' && ($code[$i + 1] ?? '') === '(') {
                $quoted[] = $inDouble;
                $depths[] = 0;
                $inDouble = false;
                $i++;
                continue;
            }
            if ($char === '"') {
                $inDouble = !$inDouble;
                continue;
            }
            if ($inDouble) {
                continue;
            }
            if ($char === "'") {
                $ansi = $i > 0 && $code[$i - 1] === '$';
                for ($i++; $i < $length && $code[$i] !== "'"; $i++) {
                    $i += $ansi && $code[$i] === '\\' ? 1 : 0;
                }
                if ($i >= $length) {
                    return null;
                }
                continue;
            }
            $top = count($depths) - 1;
            if ($char === '(' && $top >= 0) {
                $depths[$top]++;
            } elseif ($char === ')' && $top >= 0) {
                if ($depths[$top] > 0) {
                    $depths[$top]--;
                } else {
                    $inDouble = (bool) array_pop($quoted);
                    //RETORNO-IGNORADO: la cuenta ya está a cero; solo se retira.
                    array_pop($depths);
                }
            } elseif ($char === '#' && ($i === 0 || str_contains(" \t\n;&|()", $code[$i - 1]))) {
                $end = strpos($code, "\n", $i);
                $end = $end === false ? $length : $end;
                $comments[] = [substr_count($code, "\n", 0, $i) + 1, substr($code, $i, $end - $i)];
                $i = $end - 1;
            } elseif ($char === '<' && preg_match('/\G<<(-?)[ \t]*(["\']?)([A-Za-z_]\w*)\2/', $code, $here, 0, $i) === 1 && ($code[$i - 1] ?? '') !== '<') {
                $pending[] = [$here[1] === '-', $here[3]];
                $i += strlen($here[0]) - 1;
            } elseif ($char === "\n") {
                foreach ($pending as [$tabs, $word]) {
                    if (preg_match('/^' . ($tabs ? '\t*' : '') . preg_quote($word, '/') . '$/m', $code, $close, \PREG_OFFSET_CAPTURE, $i + 1) !== 1) {
                        return null;
                    }
                    $i = (int) $close[0][1] + strlen($close[0][0]);
                }
                $pending = [];
            }
        }
        return $inDouble || $depths !== [] || $pending !== [] ? null : $comments;
    }

    /**
     * Los de un archivo de configuración: solo la línea entera que empieza por una almohadilla.
     *
     * @param string $code
     * @return list<array{0:int,1:string}>
     */
    private static function hashLines(string $code): array
    {
        $comments = [];
        foreach (explode("\n", $code) as $index => $row) {
            if (str_starts_with(ltrim($row), '#')) {
                $comments[] = [$index + 1, $row];
            }
        }
        return $comments;
    }

    /**
     * Los de unos archivos de Python, en un solo proceso; null en cada uno si no se pudo leer.
     *
     * @param array<string,string> $sources
     * @return array<string,list<array{0:int,1:string}>|null>
     */
    public static function pythonComments(array $sources): array
    {
        $unread = array_fill_keys(array_keys($sources), null);
        $input = json_encode($sources, \JSON_INVALID_UTF8_SUBSTITUTE);
        $process = @proc_open(['python3', '-I', '-B', '-c', self::PYTHON_READER], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process) || !is_string($input)) {
            return $unread;
        }
        //RETORNO-IGNORADO: si no lo recibe todo, su salida no es el JSON esperado y los archivos quedan sin leer.
        @fwrite($pipes[0], $input);
        //RETORNO-IGNORADO: cierra la entrada; si algo faltó, lo dice la lectura de abajo.
        fclose($pipes[0]);
        $read = json_decode((string) stream_get_contents($pipes[1]), true);
        //RETORNO-IGNORADO: ya está leída.
        fclose($pipes[1]);
        //RETORNO-IGNORADO: lo que decide es la salida leída, no el código.
        proc_close($process);
        foreach (is_array($read) ? $read : [] as $relative => $pieces) {
            if (array_key_exists($relative, $unread) && is_array($pieces)) {
                $unread[$relative] = array_map(static fn (array $piece): array => [(int) $piece[0], (string) $piece[1]], array_values($pieces));
            }
        }
        return $unread;
    }

    /**
     * Si hay un python3 en el PATH.
     *
     * @return bool
     */
    private static function hasPython(): bool
    {
        foreach (explode(\PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && @is_executable($directory . '/python3')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Las cuentas por archivo y categoría de un censo.
     *
     * @param array<string,array<string,list<array{line:int,text:string}>>> $hits
     * @return array<string,array<string,int>>
     */
    public static function counts(array $hits): array
    {
        return array_map(static fn (array $byCategory): array => array_map('count', $byCategory), $hits);
    }

    /**
     * El total de cada categoría, con las que están a cero.
     *
     * @param array<string,array<string,int>> $counts
     * @return array<string,int>
     */
    public static function totals(array $counts): array
    {
        $totals = array_fill_keys(array_keys(self::CATEGORIES), 0);
        foreach ($counts as $byCategory) {
            foreach ($byCategory as $category => $count) {
                $totals[$category] = ($totals[$category] ?? 0) + $count;
            }
        }
        return $totals;
    }

    /**
     * Unas cuentas en una línea: «nombre 3, otro 5».
     *
     * @param array<string,int> $values
     * @return string
     */
    public static function pairs(array $values): string
    {
        return implode(', ', array_map(static fn (string $name, int $count): string => "{$name} {$count}", array_keys($values), $values));
    }

    /**
     * El censo contra su línea base: lo que sube falla; lo que baja, avisa.
     *
     * @param array{hits:array<string,array<string,list<array{line:int,text:string}>>>,languages:array<string,int>,unread:string[],stale:string[]} $census
     * @param array{files:array<string,array<string,int>>,unread:string[],exceptions:list<array{archivo:string,texto:string,motivo:string}>} $baseline
     * @return array{failures:string[],lowered:int}
     */
    public static function compare(array $census, array $baseline): array
    {
        if (array_sum($census['languages']) === 0 || ($census['languages']['php'] ?? 0) === 0) {
            return ['failures' => ['CANARIO: el universo no trae ningún archivo de PHP que viaje: la comprobación no miró nada'], 'lowered' => 0];
        }
        $counts = self::counts($census['hits']);
        $failures = [];
        foreach ($counts as $relative => $byCategory) {
            foreach ($byCategory as $category => $count) {
                $allowed = $baseline['files'][$relative][$category] ?? 0;
                if ($count <= $allowed) {
                    continue;
                }
                $sites = array_map(static fn (array $hit): string => "{$hit['line']} «{$hit['text']}»", $census['hits'][$relative][$category]);
                $failures[] = "{$relative} — " . self::CATEGORIES[$category] . ": {$count} en sus comentarios y la línea base admite {$allowed}"
                    . (isset($baseline['files'][$relative]) ? '' : ' (un archivo nuevo o renombrado empieza en cero; si solo se renombró, ' . self::UPDATE_COMMAND . ')') . '. Líneas '
                    . implode(', ', array_slice($sites, 0, 6)) . (count($sites) > 6 ? '… (' . self::LIST_COMMAND . ')' : '')
                    . '. Este código es público: di lo que hace y por qué, sin el nombre interno; el rastro va en el commit. Si no es un nombre interno, decláralo en «excepciones» de '
                    . self::BASELINE_RELATIVE_PATH . ': {"archivo": "' . $relative . '", "texto": "el trozo exacto del comentario, con el nombre dentro", "motivo": "…"}.';
            }
        }
        foreach (array_diff($census['unread'], $baseline['unread']) as $relative) {
            $failures[] = $relative . ' — nombra algo interno y sus comentarios no se pudieron leer (cadena o documento sin cerrar, o no hay python3): no se sabe si cuenta. Ciérralo o pon python3 en el PATH y repite; '
                . self::UPDATE_COMMAND . ' no lo admite: si no tiene arreglo, se añade a mano a «sin_leer».';
        }
        $lowered = 0;
        foreach ($baseline['files'] as $relative => $byCategory) {
            foreach ($byCategory as $category => $allowed) {
                $lowered += max(0, $allowed - ($counts[$relative][$category] ?? 0));
            }
        }
        return ['failures' => $failures, 'lowered' => $lowered];
    }

    /**
     * Por qué no se puede rehacer la línea base con un censo, o null. Nada sube, salvo lo que un archivo que no estaba en ella
     * trae de otro que ya no existe; y ningún archivo nuevo sin leer: escribirlo lo eximiría para siempre.
     *
     * @param array{hits:array<string,array<string,list<array{line:int,text:string}>>>,languages:array<string,int>,unread:string[],stale:string[]} $census
     * @param array{files:array<string,array<string,int>>,unread:string[],exceptions:list<array{archivo:string,texto:string,motivo:string}>}|null $previous null si no hay ninguna.
     * @param string[] $universe Los archivos mirados hoy.
     * @return string|null
     */
    public static function rebuildProblem(array $census, ?array $previous, array $universe): ?string
    {
        $problems = [];
        $unread = array_diff($census['unread'], $previous['unread'] ?? []);
        if ($unread !== []) {
            $problems[] = count($unread) . ' archivo(s) que no se pudieron leer y no están en «sin_leer» (' . implode(', ', array_slice($unread, 0, 5)) . '): cierra lo que esté abierto o pon python3 en el PATH';
        }
        if ($previous === null) {
            return $problems === [] ? null : $problems[0];
        }
        $gone = self::totals(array_diff_key($previous['files'], array_fill_keys($universe, true)));
        $moved = array_fill_keys(array_keys(self::CATEGORIES), 0);
        $where = [];
        foreach (self::counts($census['hits']) as $relative => $byCategory) {
            foreach ($byCategory as $category => $count) {
                $more = $count - ($previous['files'][$relative][$category] ?? 0);
                if ($more <= 0) {
                    continue;
                }
                if (isset($previous['files'][$relative])) {
                    $problems[] = "{$relative} sube {$more} en " . self::CATEGORIES[$category];
                    continue;
                }
                $moved[$category] += $more;
                $where[$category][] = "{$relative} (+{$more})";
            }
        }
        foreach ($moved as $category => $more) {
            if ($more > $gone[$category]) {
                $problems[] = self::CATEGORIES[$category] . ": los archivos nuevos traen {$more} y los retirados o renombrados tenían {$gone[$category]}: " . implode(', ', array_slice($where[$category] ?? [], 0, 5));
            }
        }
        return $problems === [] ? null : implode('; ', $problems);
    }

    /**
     * La línea base, o null si no se lee, si su total no cuadra con sus archivos o si una excepción no trae archivo, texto con un nombre dentro y motivo.
     *
     * @param string $path Ruta absoluta.
     * @return array{files:array<string,array<string,int>>,unread:string[],exceptions:list<array{archivo:string,texto:string,motivo:string}>}|null
     */
    public static function loadBaseline(string $path): ?array
    {
        $document = json_decode((string) @file_get_contents($path), true);
        if (!is_array($document) || !is_array($document['cifras']['por_archivo'] ?? null) || !is_array($document['sin_leer'] ?? null) || !is_array($document['excepciones'] ?? null)) {
            return null;
        }
        $files = [];
        foreach ($document['cifras']['por_archivo'] as $relative => $byCategory) {
            foreach (is_array($byCategory) ? $byCategory : [] as $category => $count) {
                if (!isset(self::CATEGORIES[$category]) || !is_int($count) || $count < 1) {
                    return null;
                }
                $files[(string) $relative][(string) $category] = $count;
            }
        }
        $exceptions = [];
        foreach ($document['excepciones'] as $exception) {
            $file = $exception['archivo'] ?? null;
            $fragment = $exception['texto'] ?? null;
            $why = $exception['motivo'] ?? null;
            if (!is_string($file) || !is_string($fragment) || !is_string($why) || trim($file) === '' || trim($why) === '' || self::find($fragment) === []) {
                return null;
            }
            $exceptions[] = ['archivo' => $file, 'texto' => $fragment, 'motivo' => $why];
        }
        if (($document['cifras']['total'] ?? null) !== self::totals($files)) {
            return null;
        }
        return ['files' => $files, 'unread' => array_values(array_map('strval', $document['sin_leer'])), 'exceptions' => $exceptions];
    }

    /**
     * El documento de la línea base, con su método dentro.
     *
     * @param array{hits:array<string,array<string,list<array{line:int,text:string}>>>,languages:array<string,int>,unread:string[],stale:string[]} $census
     * @param string $commit
     * @param string $date
     * @param list<array{archivo:string,texto:string,motivo:string}> $exceptions Las que traía: se conservan.
     * @return array<string,mixed>
     */
    public static function baselineDocument(array $census, string $commit, string $date, array $exceptions = []): array
    {
        $counts = self::counts($census['hits']);
        return [
            'why' => 'El código que viaja en la distribución no lleva nombres internos en sus comentarios (comprobación 88 de bin/cli verify-integrity). Lo que ya había se congela por archivo y categoría: solo baja.',
            'metodo' => 'Unidad: apariciones, no líneas. Universo: lo no ignorado por git de src/ y bin/ que ' . self::EXCLUDE_RELATIVE_PATH . ' no excluye, sin terceros, minificados ni generados. Solo comentarios: PHP con PhpToken (y <!-- -->, <script> y <style> de su HTML), JS, TS, SCSS y CSS con SiteLint::withoutComments(), Python con tokenize, shell con InternalNames, y las líneas que empiezan por # de .htaccess, .gitignore, .editorconfig, .neon y .txt. ADR y LEY no cuentan.',
            'no_mira' => self::NOT_SEEN . '.',
            'rehacer' => self::UPDATE_COMMAND . ', en el commit que baja la cifra o que renombra el archivo. No admite subir: si cambia un patrón o deja de excluirse un archivo, se borra este archivo antes de rehacerlo, se vuelven a poner a mano sus excepciones y el commit dice por qué.',
            'como_exceptuar' => 'excepciones: lo que se parece a un nombre interno y no lo es. Cada una, {archivo, texto, motivo}: la ruta desde la raíz, el trozo exacto del comentario con el nombre dentro (en una sola línea) y por qué. Se escribe a mano, se conserva al rehacer y avisa si ya no casa.',
            'medido' => ['commit' => $commit, 'fecha' => $date, 'archivos' => $census['languages'], 'patrones' => self::PATTERNS, 'fecha_de_trabajo_desde' => self::WORK_DATE_SINCE],
            'cifras' => ['total' => self::totals($counts), 'por_archivo' => (object) $counts],
            'excepciones' => $exceptions,
            'sin_leer' => $census['unread'],
        ];
    }

    /**
     * El canario (LEY 16): cada lector ve lo sembrado en un comentario y no lo de una cadena. Null si vive.
     *
     * @return string|null
     */
    public static function canary(): ?string
    {
        $name = 'H' . '999';
        $samples = [
            'zz.php' => "<?php\n\$a = '{$name}'; //{$name}\n?><p>{$name}</p><!-- {$name} --><script>var b = '{$name}' // {$name}\n</script>",
            'zz.js' => "const a = '{$name}' // {$name}\nconst b = () => { return /'\\/\\//.test(a) } /* {$name} */\nconst c = `{$name}` // {$name}\n",
            'zz.scss' => ".a { content: '{$name}'; } // {$name}\n/* {$name}\n{$name} */\n",
            'zz.css' => ".a { content: '{$name}'; } /* {$name}\n{$name} {$name} */\n",
            'zz.sh' => "a=\"{$name} \$(echo '{$name}' # {$name}\n)\" # {$name}\ncat <<'FIN'\n# {$name}\nFIN\n# {$name}\n",
            'zz.neon' => "# {$name}\na: '{$name}'\n  # {$name} {$name}\n",
        ];
        if (self::hasPython()) {
            $samples['zz.py'] = "# {$name}\na = '# {$name}'  # {$name}\n\"\"\"{$name}\"\"\"\n    # {$name}\n";
        }
        $census = self::census($samples);
        foreach (array_keys($samples) as $sample) {
            $seen = count($census['hits'][$sample]['finding'] ?? []);
            if ($seen !== 3) {
                return "CANARIO: el lector de {$sample} vio {$seen} de 3 nombres sembrados en comentarios: la comprobación no mide";
            }
        }
        return null;
    }

}
