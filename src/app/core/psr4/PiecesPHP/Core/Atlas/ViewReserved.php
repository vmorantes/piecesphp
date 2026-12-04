<?php

/**
 * ViewReserved.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * ViewReserved - Las variables reservadas de render() y _render() en el mapa del código (ADR 0091, R6b): las dos
 * cargadoras de BaseController hacen extract($data) y extract($this->global_variables) y requieren la vista en su propio
 * ámbito, y DESPUÉS leen sus parámetros `$mode` (eco o devolución) y `$format` (formatear la salida). Una vista que los
 * asigna, o unos datos o unas globales con la clave 'mode' o 'format', cambian lo que hace la cargadora. `$output` queda
 * fuera: se pisa con la salida antes de leerse.
 *
 * Lista INFO, sin trinquete. Sale de lo que ya leyó ViewIndex, sin abrir ningún archivo.
 *
 * API: ViewReserved::build(array $views): array, con $views lo de ViewIndex::build():
 *  - views[] = {file, line, at, symbol, variable}: la vista (o parcial) que asigna una reservada fuera de toda función,
 *    con la línea de la primera asignación; `symbol` es la vista;
 *  - sites[] = {id, file, line, at, symbol, family, variable, key, from (data o global), keyAt, resolved, value?}: el
 *    sitio que pasa la clave en sus datos o en sus globales;
 *  - coverage {views, viewsAssigning, sites, sitesPassing, dataUnread, globalsUnread}, unseen[] = {id, file, line, reason}
 *    (los sitios cuyos datos o globales no se leen: ahí una clave reservada no se ve), milliseconds.
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ViewReserved
{
    /**
     * Los parámetros de render() y _render() que se leen después del require.
     */
    const RESERVED = ['$mode', '$format'];

    /**
     * @param array<string,mixed> $views Lo de ViewIndex::build().
     * @return array{views:list<array<string,mixed>>,sites:list<array<string,mixed>>,coverage:array<string,int>,unseen:list<array<string,mixed>>,milliseconds:float}
     */
    public static function build(array $views): array
    {
        $started = hrtime(true);
        $assigning = [];
        $viewsAssigning = [];
        foreach ((array) ($views['views'] ?? []) as $file => $view) {
            $assignedAt = (array) ($view['assignedAt'] ?? []);
            foreach (self::RESERVED as $variable) {
                if (!isset($assignedAt[$variable])) {
                    continue;
                }
                $line = (int) $assignedAt[$variable];
                $assigning[] = ['file' => (string) $file, 'line' => $line, 'at' => $file . ':' . $line, 'symbol' => (string) $file, 'variable' => $variable];
                $viewsAssigning[(string) $file] = true;
            }
        }
        $passing = [];
        $sitesPassing = [];
        $unseen = [];
        $dataUnread = 0;
        $globalsUnread = 0;
        $sites = (array) ($views['sites'] ?? []);
        foreach ($sites as $site) {
            foreach (['dataReason' => 'data', 'globalsReason' => 'global'] as $field => $from) {
                if (is_string($site[$field] ?? null)) {
                    $from === 'data' ? $dataUnread++ : $globalsUnread++;
                    $unseen[] = ['id' => $site['id'], 'file' => $site['file'], 'line' => $site['line'], 'reason' => ($from === 'data' ? 'sus datos: ' : 'sus globales: ') . $site[$field]];
                }
            }
            foreach (['data' => 'data', 'globals' => 'global'] as $field => $from) {
                foreach ((array) ($site[$field] ?? []) as $key => $entry) {
                    $variable = '$' . $key;
                    if (!in_array($variable, self::RESERVED, true)) {
                        continue;
                    }
                    $item = [
                        'id' => $site['id'],
                        'file' => $site['file'],
                        'line' => $site['line'],
                        'at' => $site['file'] . ':' . $site['line'],
                        'symbol' => $site['symbol'],
                        'family' => $site['family'],
                        'variable' => $variable,
                        'key' => (string) $key,
                        'from' => $from,
                        'keyAt' => $entry['at'] ?? null,
                        'resolved' => $site['resolved'] ?? null,
                    ];
                    if (is_array($entry) && array_key_exists('value', $entry)) {
                        $item['value'] = $entry['value'];
                    }
                    $passing[] = $item;
                    $sitesPassing[(string) $site['id']] = true;
                }
            }
        }
        usort($assigning, fn(array $a, array $b): int => [$a['file'], $a['line'], $a['variable']] <=> [$b['file'], $b['line'], $b['variable']]);
        usort($passing, fn(array $a, array $b): int => [$a['file'], $a['line'], $a['id'], $a['from'], $a['key']] <=> [$b['file'], $b['line'], $b['id'], $b['from'], $b['key']]);
        return [
            'views' => $assigning,
            'sites' => $passing,
            'coverage' => [
                'views' => count((array) ($views['views'] ?? [])),
                'viewsAssigning' => count($viewsAssigning),
                'sites' => count($sites),
                'sitesPassing' => count($sitesPassing),
                'dataUnread' => $dataUnread,
                'globalsUnread' => $globalsUnread,
            ],
            'unseen' => $unseen,
            'milliseconds' => round((hrtime(true) - $started) / 1e6, 1),
        ];
    }
}
