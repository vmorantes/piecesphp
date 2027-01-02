<?php

/**
 * SiteLists.php
 */

namespace PiecesPHP\PublicSite;

/**
 * SiteLists - Los datos de las listas por atributo (data-pcs-list) para su «Cargar más», su búsqueda y sus filtros, y el JavaScript
 * que los pide (kit/pcs/pcs-lists.js). Los sirve PublicAreaController en dos rutas públicas de solo lectura:
 * <prefijo>-pcs-lists (GET site-lists/<recurso>/?offset=&limit=&q=&exclude=&<filtro>=) y <prefijo>-pcs-lists-script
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

    /** La página del contexto de una petición a la ruta de datos, que no es la de ninguna página. */
    const ROUTE_PAGE = 'site-lists';

    /** Hasta dónde se puede pedir: más allá, la consulta no tiene sentido para una lista pública. */
    const MAX_OFFSET = 10000;

    /** El texto buscado, o el valor de un filtro, más largo que se acepta (en caracteres). */
    const MAX_QUERY_LENGTH = 100;

    /**
     * La respuesta de una petición de datos: 200 con {items, isFinal, next}; 404 si el recurso no existe o no tiene
     * paginador, y con el buscador de fábrica, si el sitio no lo lleva. En un recurso que necesita un texto y no lo trae, sin filas y con `initial: true`. next es el desplazamiento de la página siguiente: offset más las filas consumidas, la excluida incluida.
     *
     * Cada filtro va suelto en la dirección, con su nombre. Aquí solo se mira su forma: validar el valor contra su dominio
     * (que sea una categoría que existe, un año…) es del paginador del recurso.
     *
     * @param string $resource
     * @param array<string,mixed> $query Los parámetros de la petición (offset, limit, q, exclude y los filtros del recurso)
     * @param MarkContext|null $context null, uno del sitio activo
     * @return array{status:int,body:array{items:array<int,array<string,string>>,isFinal:bool,initial?:true,next?:int}}
     */
    public static function data(string $resource, array $query, ?MarkContext $context = null): array
    {
        $notFound = ['status' => 404, 'body' => ['items' => [], 'isFinal' => true]];
        /** @var ResourceContract|null $contract */
        $contract = PublicSite::isValidName($resource) ? ResourceRegistry::get($resource) : null;
        if ($contract === null || !$contract->hasPaginator()) {
            return $notFound;
        }
        $context ??= new MarkContext(PublicSite::activeSite() ?? '', self::ROUTE_PAGE);
        //Solo en la ruta: la página que pinta la lista ya la lleva.
        if ($context->page === self::ROUTE_PAGE && $contract === SiteSearch::contract() && !SiteSearch::isListed($context)) {
            return $notFound;
        }
        $max = MarkRules::listRules()['maxLimit'];
        $offset = self::integer($query['offset'] ?? null, 0, 0, self::MAX_OFFSET);
        $limit = self::integer($query['limit'] ?? null, min($max, MarkRules::defaultListCount()), 1, $max);
        $criteria = self::criteria($contract, $query);
        if ($criteria === null) {
            return ['status' => 200, 'body' => ['items' => [], 'isFinal' => true, 'next' => $offset]];
        }
        if ($contract->requiresText() && mb_trim($criteria['text']) === '') {
            return ['status' => 200, 'body' => ['items' => [], 'isFinal' => true, 'initial' => true, 'next' => $offset]];
        }
        $exclude = is_string($query['exclude'] ?? null) ? MarkContext::pathOf((string) $query['exclude']) : '';

        $page = $contract->page($offset, $limit + ($exclude !== '' ? 1 : 0), $criteria['text'], $context, $criteria['filters']);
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
     * Lo que se busca en una petición: el texto y los filtros DECLARADOS por el recurso que traen valor; lo demás de la
     * dirección no sale de aquí. Null si algo no es UTF-8: no casa con nada y se responde como una búsqueda sin resultados.
     *
     * @param ResourceContract $contract
     * @param array<mixed> $query
     * @return array{text:string,filters:array<string,string>}|null
     */
    public static function criteria(ResourceContract $contract, array $query): ?array
    {
        $text = self::text($query['q'] ?? null);
        $filters = [];
        foreach (array_keys($contract->filters) as $name) {
            $value = self::text($query[$name] ?? null);
            if ($value === null) {
                return null;
            }
            if ($value !== '') {
                $filters[$name] = $value;
            }
        }
        return $text !== null ? ['text' => $text, 'filters' => $filters] : null;
    }

    /**
     * Los parámetros que una lista con data-pcs-url lee de la dirección de su página: q y los filtros del recurso. Vacío
     * si no tiene paginador: su dirección no se lee.
     *
     * @param string $resource
     * @return string[]
     */
    public static function addressParameters(string $resource): array
    {
        /** @var ResourceContract|null $contract */
        $contract = ResourceRegistry::get($resource);
        return $contract !== null && $contract->hasPaginator() ? array_merge(['q'], array_keys($contract->filters)) : [];
    }

    /**
     * Lo que pcs-lists.js dice a un lector de pantalla al cambiar las filas, en el idioma de la página, en JSON; vacío si el
     * recurso no tiene paginador. Las claves y {n}, las de ANNOUNCEMENTS de pcs-lists.js.
     *
     * @param string $resource
     * @return string
     */
    public static function announcements(string $resource): string
    {
        /** @var ResourceContract|null $contract */
        $contract = ResourceRegistry::get($resource);
        if ($contract === null || !$contract->hasPaginator()) {
            return '';
        }
        return json_encode([
            'none' => __(LANG_GROUP, 'No hay resultados.'),
            'one' => __(LANG_GROUP, 'Se muestra 1 resultado. No hay más.'),
            'oneMore' => __(LANG_GROUP, 'Se muestra 1 resultado. Hay más.'),
            'many' => __(LANG_GROUP, 'Se muestran {n} resultados. No hay más.'),
            'manyMore' => __(LANG_GROUP, 'Se muestran {n} resultados. Hay más.'),
        ], \JSON_UNESCAPED_UNICODE) ?: '';
    }

    /**
     * Lo que la dirección de la página da a un parámetro de una lista con data-pcs-url, limpio y con el tope con que se busca;
     * vacío si no lo trae o si la lista no lo lee. Es del visitante: nunca se pinta sin escapar.
     *
     * @param string $resource
     * @param string $name q o un filtro del recurso
     * @param MarkContext $context
     * @return string
     */
    public static function addressValue(string $resource, string $name, MarkContext $context): string
    {
        $query = $context->urlParameters();
        $contract = isset($query[$name]) ? ResourceRegistry::get($resource) : null;
        if ($contract === null || !in_array($name, self::addressParameters($resource), true)) {
            return '';
        }
        $criteria = self::criteria($contract, $query);
        return $name === 'q' ? ($criteria['text'] ?? '') : ($criteria['filters'][$name] ?? '');
    }

    /**
     * Un texto sin caracteres de control ni blancos alrededor, como clean() de pcs-lists.js.
     *
     * @param string $value En UTF-8
     * @return string
     */
    public static function cleanText(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value));
    }

    /**
     * Un texto de la petición, sin caracteres de control y con su tope; vacío si no es una cadena y null si no es UTF-8.
     *
     * @param mixed $value
     * @return string|null
     */
    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return '';
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        return mb_substr(self::cleanText($value), 0, self::MAX_QUERY_LENGTH);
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
