<?php

/**
 * TraceScanner.php
 */

namespace PiecesPHP\PublicSite;

/**
 * TraceScanner - La comprobación de rastro del paquete del diseñador, en PHP: el modo «paquete» de
 * entregar-al-cliente --comprobar, con sus mismos términos y reglas, sin bash ni python3. Falla cerrada: lo que no
 * puede leer cuenta como rastro.
 *
 * Los términos se arman por partes: este archivo viaja en la entrega al cliente y no puede llevarlos escritos.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class TraceScanner
{

    /** La sección de exenciones de PROJECT.md, tal cual o numerada («## 6. Exenciones de rastro»); nada más laxo. */
    const EXEMPTIONS_HEADING_PATTERN = '/^## (?:[0-9]+\.? )?Exenciones de rastro\r*$/m';

    /** El resumen de scan(), que es el del guion byte a byte: archivos mirados, rastros y coincidencias permitidas. */
    const SUMMARY_PATTERN = '/^rastro ejecutado: ([0-9]+) archivo\(s\) mirados, .*?, ([0-9]+) rastro\(s\), [0-9]+ de [0-9]+ archivo\(s\) de agente permitidos(?:, ([0-9]+) coincidencia\(s\) eximida\(s\) por PROJECT\.md)?\z/m';

    /** Lo que no vale en un término ni en una página: no hay comodines, la exención nombra lo exacto. */
    const WILDCARD_PATTERN = '/[*?\[\]{}]/';

    /**
     * Busca el rastro en nombres, destinos de enlaces y contenidos. Solo exime las rutas exactas dadas (y, para los
     * nombres, sus carpetas antecesoras).
     *
     * Las exenciones solo valen en el contenido de esa ruta y para ese término (sin distinguir mayúsculas, como la
     * expresión); nunca en nombres ni en destinos de enlaces.
     *
     * @param string $folder
     * @param string[] $allowed Rutas exactas, relativas a la carpeta
     * @param array<string,string[]> $exemptions Ruta exacta => términos eximidos en ella (de projectExemptions)
     * @return array{clean:bool,findings:string[],files:string[],output:string}
     */
    public static function scan(string $folder, array $allowed, array $exemptions = []): array
    {
        $folder = rtrim($folder, '/');
        $exemptTerms = [];
        foreach ($exemptions as $path => $terms) {
            $exemptTerms[$path] = array_fill_keys(array_map(fn(string $t): string => mb_strtolower($t, 'UTF-8'), $terms), true);
        }
        $exemptedMatches = 0;
        $allowedSet = array_fill_keys($allowed, true);
        $ancestors = [];
        foreach ($allowed as $path) {
            for ($dir = dirname($path); $dir !== '.' && $dir !== '' && $dir !== '/'; $dir = dirname($dir)) {
                $ancestors[$dir] = true;
            }
        }
        [$pattern, $keys, $termCount] = self::pattern();
        $findings = [];
        $files = [];
        $looked = 0;
        $allowedSeen = 0;
        $paths = [];
        if (!is_dir($folder)) {
            self::found($findings, $files, 'carpeta', $folder, ' (no existe)');
        } else {
            self::walk($folder, '', $paths, $findings, $files);
        }
        foreach ($paths as $relative) {
            $full = "{$folder}/{$relative}";
            $isLink = is_link($full);
            if (!isset($allowedSet[$relative]) && !isset($ancestors[$relative]) && self::matches($pattern, self::utf8(basename($relative))) !== false) {
                self::found($findings, $files, 'nombre', $relative);
            }
            if (is_dir($full) && !$isLink) {
                continue;
            }
            if (isset($allowedSet[$relative]) && !$isLink) {
                $allowedSeen++;
                continue;
            }
            if ($isLink) {
                $target = readlink($full);
                if ($target === false) {
                    self::found($findings, $files, 'ilegible', $relative);
                } elseif (self::matches($pattern, self::utf8($target)) !== false) {
                    self::found($findings, $files, 'enlace', $relative, " -> {$target}");
                }
                continue;
            }
            if (!is_file($full)) {
                //Un FIFO o un dispositivo: leerlo puede no terminar, y el paquete solo lleva archivos.
                self::found($findings, $files, 'especial', $relative);
                continue;
            }
            $bytes = @file_get_contents($full);
            if ($bytes === false) {
                self::found($findings, $files, 'ilegible', $relative);
                continue;
            }
            $looked++;
            $text = self::utf8($bytes);
            $lower = mb_strtolower($text, 'UTF-8');
            $candidate = false;
            foreach ($keys as $key) {
                if (str_contains($lower, $key)) {
                    $candidate = true;
                    break;
                }
            }
            if (!$candidate) {
                continue;
            }
            $match = isset($exemptTerms[$relative])
                ? self::firstNotExempted($pattern, $text, $exemptTerms[$relative], $exemptedMatches)
                : self::matches($pattern, $text);
            if ($match === null) {
                self::found($findings, $files, 'ilegible', $relative, ' (la expresión no pudo recorrerlo)');
            } elseif ($match !== false) {
                $line = substr_count($text, "\n", 0, $match[1]) + 1;
                self::found($findings, $files, 'contenido', $relative, ":{$line}: «{$match[0]}»");
            }
        }
        $lines = array_map(fn(string $f): string => "  RASTRO {$f}", $findings);
        $lines[] = "rastro ejecutado: {$looked} archivo(s) mirados, {$termCount} términos, 0 eximido(s) por nada, " . count($findings) . " rastro(s), {$allowedSeen} de " . count($allowedSet) . ' archivo(s) de agente permitidos';
        if ($exemptions !== []) {
            //Solo con exenciones: sin ellas, el resumen es el del guion, byte a byte (la suite los compara).
            $lines[count($lines) - 1] .= ", {$exemptedMatches} coincidencia(s) eximida(s) por PROJECT.md";
        }
        return ['clean' => $findings === [], 'findings' => $findings, 'files' => array_keys($files), 'output' => implode("\n", $lines)];
    }

    /**
     * La salida de scan() para enseñarla en pantalla: lo encontrado, igual, y el resumen, en palabras de quien no programa.
     *
     * @param string $output
     * @return string
     */
    public static function readable(string $output): string
    {
        if (preg_match(self::SUMMARY_PATTERN, $output, $match) !== 1) {
            return $output;
        }
        $summary = $match[2] === '0'
            ? "Comprobado: el paquete no lleva nada interno del equipo de desarrollo ({$match[1]} archivos mirados)."
            : "Comprobado si el paquete lleva algo interno del equipo de desarrollo: {$match[1]} archivos mirados y {$match[2]} sitio(s) con algo que quitar, los de arriba.";
        if (($match[3] ?? '0') !== '0') {
            $summary .= " Aparte, PROJECT.md permite {$match[3]} coincidencia(s).";
        }
        return substr($output, 0, -strlen($match[0])) . $summary;
    }

    /**
     * La misma forma que SiteExporter::traceCheck: si está limpia, y la salida.
     *
     * @param string $folder
     * @param string[] $allowed Rutas exactas, relativas a la carpeta
     * @param array<string,string[]> $exemptions Ruta exacta => términos eximidos en ella
     * @return array{0:bool,1:string}
     */
    public static function check(string $folder, array $allowed, array $exemptions = []): array
    {
        $scan = self::scan($folder, $allowed, $exemptions);
        return [$scan['clean'], $scan['output']];
    }

    /**
     * Las exenciones de rastro de un PROJECT.md: la tabla bajo «## Exenciones de rastro», una fila por término, con
     * «| Término | Páginas | Motivo |». El término, exacto y del rastro; las páginas, rutas exactas relativas a site/
     * separadas por comas; el motivo, obligatorio. Sin comodines. Una fila que no vale es un error, nunca se salta.
     *
     * @param string $markdown
     * @param string $prefix La carpeta del sitio en lo que se escanea (site)
     * @return array{0:array<string,string[]>,1:string[]} Ruta => términos, y los errores
     */
    public static function projectExemptions(string $markdown, string $prefix): array
    {
        $count = preg_match_all(self::EXEMPTIONS_HEADING_PATTERN, $markdown, $headings, PREG_OFFSET_CAPTURE);
        if ($count === 0 || $count === false) {
            return [[], []];
        }
        if ($count > 1) {
            return [[], ['hay más de una sección «## Exenciones de rastro»']];
        }
        $body = substr($markdown, $headings[0][0][1] + strlen($headings[0][0][0]));
        //La sección acaba en el siguiente título de nivel 1 o 2.
        $body = preg_split('/^#{1,2} /m', $body, 2)[0] ?? '';
        [, $keys] = self::pattern();
        $known = array_fill_keys($keys, true);
        $exemptions = [];
        $errors = [];
        foreach (preg_split('/\r?\n|\r/', $body) ?: [] as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '|')) {
                continue;
            }
            $cells = array_map('trim', explode('|', trim(substr($line, 1), " \t")));
            if (end($cells) === '') {
                array_pop($cells);
            }
            //Una fila de solo «|» no deja celdas: no es una exención ni una fila mal hecha.
            if ($cells === []) {
                continue;
            }
            if (preg_match('/^:?-{3,}:?$/', $cells[0]) === 1 || in_array(mb_strtolower($cells[0], 'UTF-8'), ['término', 'termino'], true)) {
                continue;
            }
            if (count($cells) !== 3) {
                $errors[] = "la fila «{$line}» no tiene tres columnas (término | páginas | motivo)";
                continue;
            }
            [$term, $pagesCell, $reason] = $cells;
            $rowErrors = [];
            if ($term === '') {
                $rowErrors[] = 'no tiene término';
            } elseif (preg_match(self::WILDCARD_PATTERN, $term) === 1) {
                $rowErrors[] = "el término «{$term}» lleva un comodín: va exacto, uno por fila";
            } elseif (!isset($known[mb_strtolower($term, 'UTF-8')])) {
                $rowErrors[] = "«{$term}» no es un término del rastro";
            }
            $pages = array_map('trim', explode(',', $pagesCell));
            foreach ($pages as $page) {
                if ($page === '' || preg_match(self::WILDCARD_PATTERN, $page) === 1 || str_starts_with($page, '/') || str_contains($page, '\\')
                    || array_intersect(explode('/', $page), ['', '.', '..']) !== []) {
                    $rowErrors[] = "la página «{$page}» no vale: ruta exacta relativa a site/, sin comodines ni «..»";
                }
            }
            //Un motivo sin una sola letra («-», «—») no es un motivo.
            if (preg_match('/\p{L}/u', $reason) !== 1) {
                $rowErrors[] = 'no tiene motivo';
            }
            if ($rowErrors !== []) {
                $errors[] = "la fila «{$line}» " . implode(', ', $rowErrors);
                continue;
            }
            foreach ($pages as $page) {
                $exemptions["{$prefix}/{$page}"][] = $term;
            }
        }
        return [array_map(fn(array $terms): array => array_values(array_unique($terms)), $exemptions), $errors];
    }

    /**
     * La primera coincidencia que no es un término eximido, contando las eximidas; como matches().
     *
     * @param string $pattern
     * @param string $text
     * @param array<string,bool> $exempt Términos en minúsculas
     * @param int $exempted
     * @return array{0:string,1:int}|false|null
     */
    private static function firstNotExempted(string $pattern, string $text, array $exempt, int &$exempted): array|false|null
    {
        if (preg_match_all($pattern, $text, $all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
            return null;
        }
        foreach ($all as $match) {
            if (!isset($exempt[mb_strtolower($match[0][0], 'UTF-8')])) {
                return [$match[0][0], $match[0][1]];
            }
            $exempted++;
        }
        return false;
    }

    /**
     * Las rutas bajo una carpeta, en orden; no entra en los enlaces. Una carpeta que no se puede listar es rastro.
     *
     * @param string $folder
     * @param string $prefix
     * @param string[] $paths
     * @param string[] $findings
     * @param array<string,bool> $files
     * @return void
     */
    private static function walk(string $folder, string $prefix, array &$paths, array &$findings, array &$files): void
    {
        $names = @scandir($prefix === '' ? $folder : "{$folder}/{$prefix}");
        if ($names === false) {
            self::found($findings, $files, 'ilegible', $prefix === '' ? '.' : $prefix);
            return;
        }
        foreach (array_diff($names, ['.', '..']) as $name) {
            $relative = $prefix === '' ? $name : "{$prefix}/{$name}";
            $paths[] = $relative;
            if (is_dir("{$folder}/{$relative}") && !is_link("{$folder}/{$relative}")) {
                self::walk($folder, $relative, $paths, $findings, $files);
            }
        }
    }

    /**
     * Anota un rastro y su ruta.
     *
     * @param string[] $findings
     * @param array<string,bool> $files
     * @param string $kind
     * @param string $relative
     * @param string $detail
     * @return void
     */
    private static function found(array &$findings, array &$files, string $kind, string $relative, string $detail = ''): void
    {
        $findings[] = "{$kind}: {$relative}{$detail}";
        $files[$relative] = true;
    }

    /**
     * La primera coincidencia y su desplazamiento, sobre UTF-8 válido; false si no hay; null si PCRE falla (un límite).
     *
     * @param string $pattern
     * @param string $text
     * @return array{0:string,1:int}|false|null
     */
    private static function matches(string $pattern, string $text): array|false|null
    {
        $result = preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE);
        if ($result === false) {
            return null;
        }
        return $result === 1 ? [$match[0][0], $match[0][1]] : false;
    }

    /**
     * La expresión, las claves del filtro previo y cuántos términos son.
     *
     * @return array{0:string,1:string[],2:int}
     */
    private static function pattern(): array
    {
        $literals = [
            'guardia' . '.py', 'AGE' . 'NTS.md', 'CLA' . 'UDE.md', 'core.hooks' . 'Path', 'project-archi' . 'tect-co' . 'der',
            'generar' . '_agentes', 'verificar' . '.sh', 'decisiones' . '-del-po', 'AHO' . 'RA.md', 'capas' . '.json',
        ];
        //Con límites de palabra: «encoder» no es la palabra, ni «arquitectura».
        $words = ['arqui' . 'tecto', 'arqui' . 'tecta', 'arqui' . 'tectos', 'arqui' . 'tectas', 'co' . 'der', 'co' . 'ders', 'sub' . 'agente', 'sub' . 'agentes'];
        $folders = ['.ag' . 'ents', '.cla' . 'ude'];
        $terms = array_merge(
            array_map(fn(string $t): string => preg_quote($t, '/'), $literals),
            array_map(fn(string $t): string => '\b' . preg_quote($t, '/') . '\b', $words),
            array_map(fn(string $t): string => '(?<![\w.-])' . preg_quote($t, '/') . '\b', $folders)
        );
        $keys = array_map(fn(string $t): string => mb_strtolower($t, 'UTF-8'), array_merge($literals, $words, $folders));
        return ['/(*UCP)' . implode('|', $terms) . '/iu', $keys, count($terms)];
    }

    /**
     * Bytes cualesquiera como UTF-8 válido (lo inválido, sustituido), para que /u no falle.
     *
     * @param string $bytes
     * @return string
     */
    private static function utf8(string $bytes): string
    {
        return mb_scrub($bytes, 'UTF-8');
    }
}
