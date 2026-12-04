<?php

/**
 * AtlasMarks.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * AtlasMarks - Lo que la comprobación 78 coteja de las marcas del mapa del código (ADR 0091, Decisión 4): que estén bien
 * formadas y que lo que nombran exista (las de llamada y de roles, en el índice; las de ruta, entre las registradas; las
 * de escritura y lectura, entre las tablas conocidas, y las de opción, entre las opciones conocidas, si se dan), que
 * cada marca de escritura anote algo, que cada marca de texto nombre un grupo o una clave de los diccionarios y anote
 * algo (textMarks()), que cada marca de escucha tenga la forma contexto:evento, anote un listen() dinámico y nombre un par
 * que alguien emite (si se dan los eventos), y el trinquete de las llamadas dinámicas sin anotar. La gramática vive en SymbolIndex (MARK_PREFIX,
 * MARK_PATTERNS).
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AtlasMarks
{
    /**
     * La clave de la línea base con las llamadas dinámicas sin anotar (solo bajan).
     */
    const BASELINE_KEY = 'dynamicUnannotated';

    /**
     * Las marcas de los archivos del índice: solo se releen los que contienen el prefijo (el resto no puede tener).
     *
     * @param AtlasStore $store
     * @return array<string,array<int,array<string,mixed>>> archivo => sus marcas
     */
    public static function collect(AtlasStore $store): array
    {
        $store->refresh();
        $marks = [];
        foreach (array_keys($store->hashes()) as $file) {
            $code = (string) @file_get_contents($store->absolute($file));
            if (str_contains($code, SymbolIndex::MARK_PREFIX)) {
                $found = SymbolIndex::marks($code, $file);
                if ($found !== []) {
                    $marks[$file] = $found;
                }
            }
        }
        ksort($marks);
        return $marks;
    }

    /**
     * La lógica de la 78 sobre unas marcas y un grafo dados: los fallos y las cifras. Pura: no lee el disco.
     *
     * @param array<string,array<int,array<string,mixed>>> $marks archivo => sus marcas (las de SymbolIndex::marks())
     * @param CallGraph $graph
     * @param string[] $routes Los nombres de las rutas registradas.
     * @param string[]|null $tables Los nombres de las tablas conocidas; null no coteja `escribe` ni `lee`. Una marca
     *                              `tabla.columna` se coteja por la parte de antes del primer punto, con mayúsculas exactas.
     * @param string[]|null $options Las opciones conocidas (declaradas, o leídas o escritas sin la propia marca); null no
     *                               coteja `opcion`.
     * @param array<string,mixed>|null $events Lo de EventIndex::build(); null solo coteja la forma de `escucha`.
     * @return array{failures:string[],byType:array<string,int>,total:int,broken:int,malformed:int,annotated:int,dynamic:int}
     */
    public static function check(array $marks, CallGraph $graph, array $routes, ?array $tables = null, ?array $options = null, ?array $events = null): array
    {
        $failures = [];
        $byType = array_fill_keys(array_keys(SymbolIndex::MARK_PATTERNS), 0);
        $total = 0;
        $broken = 0;
        $malformed = 0;
        $knownRoutes = array_fill_keys($routes, true);
        $knownTables = $tables !== null ? array_fill_keys($tables, true) : null;
        $knownOptions = $options !== null ? array_fill_keys($options, true) : null;
        foreach ($marks as $file => $list) {
            foreach ($list as $mark) {
                $total++;
                $type = SymbolIndex::printable((string) ($mark['type'] ?? ''));
                $where = $file . ':' . (is_int($mark['line'] ?? null) ? $mark['line'] : 0);
                $text = SymbolIndex::printable((string) ($mark['text'] ?? ''));
                $error = $mark['error'] ?? null;
                if (is_string($error)) {
                    $malformed++;
                    $failures[] = "{$where}: marca mal formada (" . SymbolIndex::printable($error) . "): {$text}";
                    continue;
                }
                if ($type === EventIndex::MARK_TYPE) {
                    $bad = array_values(array_filter((array) ($mark['values'] ?? []), fn($value): bool => EventIndex::parseMarkValue((string) $value) === null));
                    if ($bad !== []) {
                        $malformed++;
                        $failures[] = "{$where}: marca mal formada (valor mal formado «" . SymbolIndex::printable((string) $bad[0]) . "»: se espera contexto:evento, con el contexto de clase como \\Clase): {$text}";
                        continue;
                    }
                }
                $byType[$type] = ($byType[$type] ?? 0) + 1;
                $missing = [];
                foreach (is_array($mark['values'] ?? null) ? $mark['values'] : [] as $value) {
                    $value = (string) $value;
                    $exists = match ($type) {
                        'llama' => $graph->resolveMarkTarget($value) !== null,
                        'roles' => ($graph->symbol(ltrim($value, '\\'))['kind'] ?? null) === SymbolIndex::KIND_CONSTANT,
                        'ruta' => isset($knownRoutes[$value]),
                        'escribe', 'lee' => $knownTables === null || isset($knownTables[explode('.', $value, 2)[0]]),
                        'opcion' => $knownOptions === null || isset($knownOptions[$value]),
                        default => true,
                    };
                    if (!$exists) {
                        $missing[] = $value;
                    }
                }
                if ($missing !== []) {
                    $broken++;
                    $what = ['llama' => 'un método, una función o una clase del índice', 'roles' => 'una constante de clase del índice', 'ruta' => 'una ruta registrada', 'escribe' => 'una tabla conocida', 'lee' => 'una tabla conocida', 'opcion' => 'una opción declarada, leída o escrita'][$type] ?? 'algo que exista';
                    $failures[] = "{$where}: la marca nombra " . SymbolIndex::printable(implode(', ', $missing)) . ", que no es {$what}: {$text}";
                } elseif ($type === EventIndex::MARK_TYPE && $events !== null) {
                    $line = is_int($mark['line'] ?? null) ? $mark['line'] : 0;
                    $applied = array_sum(array_map(fn($own): int => is_array($own) && ($own['file'] ?? null) === $file && ($own['line'] ?? null) === $line ? (int) ($own['applied'] ?? 0) : 0, (array) ($events['marks'] ?? [])));
                    $silent = [];
                    foreach ((array) ($mark['values'] ?? []) as $value) {
                        $pair = EventIndex::parseMarkValue((string) $value);
                        if ($pair !== null && !EventIndex::emits($events, $pair['context'], $pair['event'])) {
                            $silent[] = $pair['context'] . ':' . $pair['event'];
                        }
                    }
                    if ($applied === 0) {
                        $broken++;
                        $lines = is_array($mark['target'] ?? null) ? implode('-', $mark['target']) : '?';
                        $failures[] = "{$where}: la marca de escucha no anota ningún listen() dinámico de su sentencia (líneas {$lines}): {$text}";
                    } elseif ($silent !== []) {
                        $broken++;
                        $failures[] = "{$where}: la marca de escucha nombra " . SymbolIndex::printable(implode(', ', $silent)) . ", que nadie emite: {$text}";
                    }
                } elseif ($type === 'llama' && ($mark['applied'] ?? 0) === 0) {
                    $broken++;
                    $lines = is_array($mark['target'] ?? null) ? implode('-', $mark['target']) : '?';
                    $failures[] = "{$where}: la marca de llamada no anota ninguna llamada dinámica de su sentencia (líneas {$lines}): {$text}";
                }
            }
        }
        $calls = $graph->coverage()['calls'];
        return [
            'failures' => $failures,
            'byType' => $byType,
            'total' => $total,
            'broken' => $broken,
            'malformed' => $malformed,
            'annotated' => $calls[CallGraph::ANNOTATED] ?? 0,
            'dynamic' => $calls[CallGraph::DYNAMIC] ?? 0,
        ];
    }

    /**
     * Los fallos de las marcas de escritura bien formadas que no anotan ningún sumidero ni ninguna escritura sin ver de su
     * sentencia: se pudren en silencio si el código de debajo cambia. Pura: no lee el disco.
     *
     * @param array<int,array<string,mixed>> $writeMarks Las de WriteSinks::marks() (file, line, error, applied).
     * @return string[]
     */
    public static function unappliedWrites(array $writeMarks): array
    {
        $failures = [];
        foreach ($writeMarks as $mark) {
            if (($mark['error'] ?? null) === null && ($mark['applied'] ?? 0) === 0) {
                $file = SymbolIndex::printable((string) ($mark['file'] ?? ''));
                $line = is_int($mark['line'] ?? null) ? $mark['line'] : 0;
                $failures[] = "{$file}:{$line}: la marca de escritura no anota ninguna escritura dinámica ni sin ver de su sentencia";
            }
        }
        return $failures;
    }

    /**
     * Los fallos de las marcas de texto bien formadas (las de TextIndex: file, line, group, key, error, applied): el grupo
     * o la (grupo, clave) que nombran no está en ningún diccionario de PHP, o no anotan ninguna petición dinámica de su
     * sentencia. Pura: no lee el disco.
     *
     * @param array<int,array<string,mixed>> $textMarks
     * @param array<int,array<string,mixed>> $entries Las de Dictionaries::build() (lang, group, key…).
     * @return string[]
     */
    public static function textMarks(array $textMarks, array $entries): array
    {
        $groups = [];
        $pairs = [];
        foreach ($entries as $entry) {
            $groups[(string) ($entry['group'] ?? '')] = true;
            $pairs[(string) ($entry['group'] ?? '') . "\0" . (string) ($entry['key'] ?? '')] = true;
        }
        $failures = [];
        foreach ($textMarks as $mark) {
            if (($mark['error'] ?? null) !== null || !is_string($mark['group'] ?? null)) {
                continue;
            }
            $where = SymbolIndex::printable((string) ($mark['file'] ?? '')) . ':' . (is_int($mark['line'] ?? null) ? $mark['line'] : 0);
            $group = $mark['group'];
            $key = is_string($mark['key'] ?? null) ? $mark['key'] : null;
            if (!isset($groups[$group])) {
                $failures[] = "{$where}: la marca de texto nombra el grupo «" . SymbolIndex::printable($group) . '», que no está en ningún diccionario';
            } elseif ($key !== null && !isset($pairs[$group . "\0" . $key])) {
                $failures[] = "{$where}: la marca de texto nombra la clave «" . SymbolIndex::printable($key) . '» del grupo «' . SymbolIndex::printable($group) . '», que no está en ningún diccionario';
            } elseif (($mark['applied'] ?? 0) === 0) {
                $failures[] = "{$where}: la marca de texto no anota ninguna petición de texto dinámica de su sentencia";
            }
        }
        return $failures;
    }

    /**
     * El trinquete de las dinámicas sin anotar contra la línea base decodificada: el fallo, o null; $notice dice si bajó.
     *
     * @param int $dynamic
     * @param mixed $baseline El JSON de la línea base, decodificado.
     * @param string $baselinePath Para el mensaje.
     * @param string|null $notice
     * @return string|null
     */
    public static function ratchet(int $dynamic, mixed $baseline, string $baselinePath, ?string &$notice = null): ?string
    {
        $floor = is_array($baseline) && is_int($baseline[self::BASELINE_KEY] ?? null) ? $baseline[self::BASELINE_KEY] : null;
        if ($floor === null) {
            return "{$baselinePath} no tiene «" . self::BASELINE_KEY . '»: sin línea base no hay trinquete de llamadas dinámicas sin anotar';
        }
        if ($dynamic > $floor) {
            return "las llamadas dinámicas sin anotar suben de {$floor} a {$dynamic}: anota la nueva con su marca de llamada o tipa lo que llama";
        }
        if ($dynamic < $floor) {
            $notice = "las llamadas dinámicas sin anotar bajan de {$floor} a {$dynamic}: baja «" . self::BASELINE_KEY . "» en el commit que las baja.";
        }
        return null;
    }
}
