<?php

/**
 * SiteLists.php
 */

namespace PiecesPHP\PublicSite;

/**
 * SiteLists - Los datos de las listas por atributo (data-pcs-list) para su «Cargar más» y su búsqueda, y el JavaScript
 * que los pide (kit/pcs/pcs-lists.js). Los sirve PublicAreaController en dos rutas públicas de solo lectura:
 * <prefijo>-pcs-lists (GET site-lists/<recurso>/?offset=&limit=&q=&exclude=) y <prefijo>-pcs-lists-script
 * (GET site-lists/script.js).
 *
 * Solo responde por los recursos registrados que declaran paginador (ResourceContract), con sus campos y nada más; el
 * paginador filtra por permisos y visibilidad. El navegador los escribe como texto (pcs-lists.js, como fillNode de pcs.js).
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteLists
{

    /** El JavaScript de las listas, dentro del kit: el mismo que viaja al paquete del diseñador en site/.pcs/. */
    const SCRIPT_FILE = __DIR__ . '/kit/pcs/pcs-lists.js';

    /** Hasta dónde se puede pedir: más allá, la consulta no tiene sentido para una lista pública. */
    const MAX_OFFSET = 10000;

    /** El texto buscado más largo que se acepta (en caracteres). */
    const MAX_QUERY_LENGTH = 100;

    /**
     * La respuesta de una petición de datos: 200 con {items, isFinal, next}; 404 si el recurso no existe o no tiene
     * paginador. next es el desplazamiento de la página siguiente: offset más las filas consumidas, la excluida incluida.
     *
     * @param string $resource
     * @param array<string,mixed> $query Los parámetros de la petición (offset, limit, q, exclude)
     * @param MarkContext|null $context null, uno del sitio activo
     * @return array{status:int,body:array{items:array<int,array<string,string>>,isFinal:bool,next?:int}}
     */
    public static function data(string $resource, array $query, ?MarkContext $context = null): array
    {
        $notFound = ['status' => 404, 'body' => ['items' => [], 'isFinal' => true]];
        $contract = PublicSite::isValidName($resource) ? ResourceRegistry::get($resource) : null;
        if ($contract === null || !$contract->hasPaginator()) {
            return $notFound;
        }
        $max = MarkRules::listRules()['maxLimit'];
        $offset = self::integer($query['offset'] ?? null, 0, 0, self::MAX_OFFSET);
        $limit = self::integer($query['limit'] ?? null, min($max, MarkRules::defaultListCount()), 1, $max);
        //Una búsqueda que no es UTF-8 no casa con nada: responde como una sin resultados.
        if (is_string($query['q'] ?? null) && !mb_check_encoding($query['q'], 'UTF-8')) {
            return ['status' => 200, 'body' => ['items' => [], 'isFinal' => true, 'next' => $offset]];
        }
        $text = is_string($query['q'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $query['q'])) : '';
        $text = mb_substr($text, 0, self::MAX_QUERY_LENGTH);
        $exclude = is_string($query['exclude'] ?? null) ? MarkContext::pathOf((string) $query['exclude']) : '';
        $context ??= new MarkContext(PublicSite::activeSite() ?? '', 'site-lists');

        $page = $contract->page($offset, $limit + ($exclude !== '' ? 1 : 0), $text, $context);
        $items = [];
        $dropped = false;
        //Solo las filas vistas mientras la página se llenaba: la de más, pedida para saber si hay siguiente, no se consume.
        $consumed = 0;
        foreach ($page['rows'] as $row) {
            if (count($items) < $limit) {
                $consumed++;
            }
            if ($exclude !== '' && !$dropped && MarkContext::pathOf($row['url'] ?? '') === $exclude) {
                $dropped = true;
                continue;
            }
            if (count($items) < $limit) {
                $items[] = $row;
            }
        }
        $more = count($page['rows']) - ($dropped ? 1 : 0) > $limit;
        return ['status' => 200, 'body' => ['items' => $items, 'isFinal' => $page['isFinal'] && !$more, 'next' => $offset + $consumed]];
    }

    /**
     * El JavaScript de las listas; vacío si falta.
     *
     * @return string
     */
    public static function script(): string
    {
        $script = is_file(self::SCRIPT_FILE) ? file_get_contents(self::SCRIPT_FILE) : false;
        return is_string($script) ? $script : '';
    }

    /**
     * Un entero de la petición dentro de sus límites; si no es un entero, el de por defecto.
     *
     * @param mixed $value
     * @param int $default
     * @param int $min
     * @param int $max
     * @return int
     */
    private static function integer(mixed $value, int $default, int $min, int $max): int
    {
        if (!is_string($value) && !is_int($value)) {
            return $default;
        }
        $value = (string) $value;
        if (preg_match('/^\d{1,9}$/D', $value) !== 1) {
            return $default;
        }
        return max($min, min($max, (int) $value));
    }
}
