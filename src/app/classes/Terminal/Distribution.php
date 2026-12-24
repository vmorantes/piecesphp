<?php

/**
 * Distribution.php
 */

namespace Terminal;

/**
 * Distribution - Si esta instalación es la distribución pública, y qué comprobación no aplica en ella.
 *
 * Existe por el ADR 0049: el repositorio público se genera con `bin/make-distribution` y **no lleva**
 * nuestras líneas base (`files/dev/`), los censos e instrumentos de `bin/` que se quedan, los artefactos
 * de PHPStan ni la capa C del andamiaje. Una comprobación que los necesita fallaría en cada clon por algo
 * que no es suyo, y una verificación que falla sin culpa se apaga el primer día.
 *
 * **La única forma de saber que se está en la distribución es su marca**, `.piecesphp-distribution` en la
 * raíz, que escribe `bin/make-distribution`. Sin ella, lo que falta es un fallo, como siempre (LEY 18). Con
 * ella, la comprobación lo dice en su línea `[NO APLICA EN LA DISTRIBUCIÓN]`: nunca en silencio.
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class Distribution
{

    /**
     * La marca, relativa a la raíz del repositorio.
     *
     * @var string
     */
    const MARK_FILE = '.piecesphp-distribution';

    /**
     * El prefijo de cada línea de la marca que nombra una acción de bin/cli definida en un archivo que la distribución
     * excluye a propósito (bin/make-distribution). Las líneas «etiqueta:» y «commit:» no cambian.
     *
     * @var string
     */
    const EXCLUDED_ACTION_PREFIX = 'acción excluida: ';

    /**
     * El prefijo de la línea que reemplaza a una comprobación que no aplica.
     *
     * @var string
     */
    const NOT_APPLICABLE = '[NO APLICA EN LA DISTRIBUCIÓN]';

    /**
     * Los valores de fábrica que `bin/make-distribution` aplica a lo que se distribuye. No viaja.
     *
     * @var string
     */
    const VALUES_FILE = 'bin/distribution-values.txt';

    /**
     * Los nombres internos que no pueden salir en la distribución (ADR 0107), y quien los busca y los sustituye. No viajan.
     *
     * @var string
     */
    const PRIVATE_WORDS_FILE = 'bin/distribution-private-words.txt';

    /**
     * @var string
     */
    const PRIVATE_WORDS_TOOL = 'bin/tools/distribution/private-words.py';

    /**
     * El archivo de proyecto de la guarda. Viaja sin lo que es del repositorio de desarrollo.
     *
     * @var string
     */
    const PROJECT_FILE = '.agents/project-architect-coder.json';

    /**
     * Cuántas comprobaciones han dicho que no aplican en este proceso: el resumen final tiene que contarlas.
     *
     * @var int
     */
    protected static int $announced = 0;

    /**
     * El archivo de proyecto de la guarda como lo deja `limpiar_proyecto` de bin/make-distribution, byte a byte.
     *
     * @param string $content
     * @return string|null null si no tiene la forma esperada
     */
    public static function cleanProject(string $content): ?string
    {
        $project = json_decode($content);
        if (!$project instanceof \stdClass || !($project->guard ?? null) instanceof \stdClass) {
            return null;
        }
        foreach (['sibling_repositories', 'allowed_dependencies', 'writable_paths'] as $list) {
            $project->guard->{$list} = [];
        }
        $project->project = 'PiecesPHP';
        $project->sessions = ['architect' => 'PiecesPHP-Arquitecto-Main', 'coder' => 'PiecesPHP-Coder-Main'];
        $clean = json_encode($project, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        return is_string($clean) ? $clean . "\n" : null;
    }

    /**
     * La raíz del repositorio (no `src/`).
     *
     * @return string
     */
    public static function root(): string
    {
        return dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    }

    /**
     * @param string|null $root La raíz que se mira; por defecto, la de esta instalación.
     * @return bool
     */
    public static function isDistribution(?string $root = null): bool
    {
        $mark = ($root ?? self::root()) . '/' . self::MARK_FILE;
        //Fuera de open_basedir, is_file() avisa en cada petición: entonces no es la distribución que se puede saber.
        return path_within_open_basedir($mark) && is_file($mark);
    }

    /**
     * Las acciones de bin/cli que la distribución excluye a propósito, según su marca; ninguna sin marca.
     *
     * @param string|null $root La raíz que se mira; por defecto, la de esta instalación.
     * @return string[]
     */
    public static function excludedActions(?string $root = null): array
    {
        $root = $root ?? self::root();
        if (!self::isDistribution($root)) {
            return [];
        }
        $mark = (string) @file_get_contents($root . '/' . self::MARK_FILE);
        //RETORNO-IGNORADO: sin ninguna línea, $matches[1] queda vacío.
        preg_match_all('/^' . preg_quote(self::EXCLUDED_ACTION_PREFIX, '/') . '(\S+)\s*$/mu', $mark, $matches);
        return array_values(array_unique($matches[1]));
    }

    /**
     * Las entradas de una lista de valores de fábrica (VALUES_FILE): cada una, tres líneas «archivo:», «de:» y «a:»; las
     * vacías y las que empiezan por # no cuentan. Las mismas reglas que `aplicar_valores()` en bin/make-distribution, que es
     * quien manda: UnitTest-DistributionMark pasa la misma tabla por los dos. Lo raro se rechaza, no se interpreta.
     *
     * @param string $content El texto de la lista
     * @return array{entries:list<array{file:string,from:string,to:string}>,error:string|null} Con error, las entradas de antes de él
     */
    public static function parseValues(string $content): array
    {
        if (preg_match('//u', $content) !== 1) {
            return ['entries' => [], 'error' => 'no es UTF-8 válido'];
        }
        $keys = ['archivo', 'de', 'a'];
        $entries = [];
        $open = [];
        foreach (explode("\n", $content) as $index => $line) {
            $line = self::withoutCr($line);
            if (trim($line, " \t") === '' || $line[0] === '#') {
                continue;
            }
            $where = 'línea ' . ($index + 1) . ' mal formada';
            if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $line) === 1) {
                return ['entries' => $entries, 'error' => "{$where}, tiene un carácter de control"];
            }
            $expected = $keys[count($open)];
            $value = str_starts_with($line, "{$expected}: ") ? substr($line, strlen($expected) + 2) : '';
            if (preg_match('/^[ \t\x{00A0}]*$/u', $value) === 1) {
                return ['entries' => $entries, 'error' => "{$where}, se esperaba «{$expected}: …»: {$line}"];
            }
            $open[] = $value;
            if (count($open) < count($keys)) {
                continue;
            }
            [$file, $from, $to] = $open;
            $open = [];
            if (array_intersect(explode('/', $file), ['', '.', '..']) !== []) {
                return ['entries' => $entries, 'error' => "«{$file}» no es una ruta normalizada desde la raíz"];
            }
            if ($from === $to) {
                return ['entries' => $entries, 'error' => "la entrada de {$file} no cambia nada: {$from}"];
            }
            $entries[] = ['file' => $file, 'from' => $from, 'to' => $to];
        }
        if ($open !== []) {
            return ['entries' => $entries, 'error' => 'la última entrada está incompleta'];
        }
        return ['entries' => $entries, 'error' => count($entries) === 0 ? 'no tiene ninguna entrada' : null];
    }

    /**
     * Una línea sin UN «\r» final: con dos, el segundo es contenido, como en el generador.
     *
     * @param string $line
     * @return string
     */
    private static function withoutCr(string $line): string
    {
        return str_ends_with($line, "\r") ? substr($line, 0, -1) : $line;
    }

    /**
     * Cuántas líneas de un texto son exactamente `$line`, con cualquier final de línea.
     *
     * @param string $content
     * @param string $line
     * @return int
     */
    public static function exactLineCount(string $content, string $line): int
    {
        return count(array_filter(explode("\n", $content), fn (string $candidate): bool => self::withoutCr($candidate) === $line));
    }

    /**
     * El texto con la línea `$from` cambiada por `$to`, con su final de línea; null si `$from` no está exactamente una vez,
     * que es cuando bin/make-distribution se niega.
     *
     * @param string $content
     * @param string $from
     * @param string $to
     * @return string|null
     */
    public static function applyValue(string $content, string $from, string $to): ?string
    {
        if (self::exactLineCount($content, $from) !== 1) {
            return null;
        }
        return implode("\n", array_map(
            fn (string $line): string => self::withoutCr($line) === $from ? $to . (str_ends_with($line, "\r") ? "\r" : '') : $line,
            explode("\n", $content)
        ));
    }

    /**
     * Lo que falta de una lista de rutas relativas a la raíz.
     *
     * @param string[] $required
     * @param string|null $root
     * @return string[]
     */
    public static function missing(array $required, ?string $root = null): array
    {
        $root = $root ?? self::root();
        return array_values(array_filter($required, fn (string $relative): bool => !file_exists($root . '/' . $relative)));
    }

    /**
     * La línea que imprime una comprobación que no aplica, con lo que falta y por qué no viaja.
     *
     * @param string $check El número o el nombre de la comprobación.
     * @param string[] $missing
     * @return string
     */
    public static function notApplicableLine(string $check, array $missing): string
    {
        $reasons = [];
        foreach ($missing as $relative) {
            $reasons[self::reason($relative)][] = $relative;
        }
        $parts = [];
        foreach ($reasons as $reason => $paths) {
            $parts[] = implode(', ', $paths) . (count($paths) > 1 ? ', que no viajan' : ', que no viaja') . ($reason !== '' ? ' (' . $reason . ')' : '');
        }
        return self::NOT_APPLICABLE . ' ' . $check . ': ' . implode('; ', $parts);
    }

    /**
     * Si una comprobación aplica aquí. En la distribución, sin lo que necesita, imprime su línea y NO aplica;
     * en el repositorio de desarrollo aplica siempre, y lo que falte lo dirá ella como fallo.
     *
     * @param string $check
     * @param string[] $required
     * @return bool
     */
    public static function applies(string $check, array $required): bool
    {
        if (!self::isDistribution()) {
            return true;
        }
        $missing = self::missing($required);
        if (count($missing) === 0) {
            return true;
        }
        self::announce(self::notApplicableLine($check, $missing));
        return false;
    }

    /**
     * Imprime una línea de «no aplica» y la cuenta.
     *
     * @param string $line
     * @return void
     */
    public static function announce(string $line): void
    {
        self::$announced++;
        echoTerminal("\e[33m" . $line . "\e[39m");
    }

    /**
     * @return int
     */
    public static function announcedCount(): int
    {
        return self::$announced;
    }

    /**
     * @param string $relative
     * @return string
     */
    protected static function reason(string $relative): string
    {
        if (str_starts_with($relative, 'PHPStanResult')) {
            return 'ADR 0049 §5';
        }
        if (str_starts_with($relative, 'bin/')) {
            return 'ADR 0049 §6';
        }
        if (str_starts_with($relative, '.agents/')) {
            return 'capa C, ADR 0049 §3';
        }
        return 'ADR 0049, bin/distribution-exclude.txt';
    }

}
