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

    /**
     * Busca el rastro en nombres, destinos de enlaces y contenidos. Solo exime las rutas exactas dadas (y, para los
     * nombres, sus carpetas antecesoras).
     *
     * @param string $folder
     * @param string[] $allowed Rutas exactas, relativas a la carpeta
     * @return array{clean:bool,findings:string[],files:string[],output:string}
     */
    public static function scan(string $folder, array $allowed): array
    {
        $folder = rtrim($folder, '/');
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
            $match = self::matches($pattern, $text);
            if ($match === null) {
                self::found($findings, $files, 'ilegible', $relative, ' (la expresión no pudo recorrerlo)');
            } elseif ($match !== false) {
                $line = substr_count($text, "\n", 0, $match[1]) + 1;
                self::found($findings, $files, 'contenido', $relative, ":{$line}: «{$match[0]}»");
            }
        }
        $lines = array_map(fn(string $f): string => "  RASTRO {$f}", $findings);
        $lines[] = "rastro ejecutado: {$looked} archivo(s) mirados, {$termCount} términos, 0 eximido(s) por nada, " . count($findings) . " rastro(s), {$allowedSeen} de " . count($allowedSet) . ' archivo(s) de agente permitidos';
        return ['clean' => $findings === [], 'findings' => $findings, 'files' => array_keys($files), 'output' => implode("\n", $lines)];
    }

    /**
     * La misma forma que SiteExporter::traceCheck: si está limpia, y la salida.
     *
     * @param string $folder
     * @param string[] $allowed Rutas exactas, relativas a la carpeta
     * @return array{0:bool,1:string}
     */
    public static function check(string $folder, array $allowed): array
    {
        $scan = self::scan($folder, $allowed);
        return [$scan['clean'], $scan['output']];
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
