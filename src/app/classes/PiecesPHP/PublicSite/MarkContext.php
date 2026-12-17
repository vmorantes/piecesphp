<?php

/**
 * MarkContext.php
 */

namespace PiecesPHP\PublicSite;

/**
 * MarkContext - Lo que recibe cada marca al pintarse: el sitio, la página, quién pinta las partes y la dirección que se
 * está sirviendo (la usa una lista con data-pcs-exclude-current para no repetir la página abierta) y, en la ficha de un
 * registro, ese registro (MarkRegistry::renderRecord()): viaja aquí, nunca en un estático.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class MarkContext
{

    /**
     * @param string $site
     * @param string $page
     * @param SiteRenderer|null $renderer Sin él, una pcs-part se pinta vacía
     * @param string|null $url La dirección que se sirve; null, la de la petición (get_current_url())
     * @param array{resource:string,row:array<string,string>}|null $record La ficha: el recurso y su fila, ya limpia por
     *                                                                     su contrato (ResourceContract::cleanRow())
     */
    public function __construct(
        public readonly string $site,
        public readonly string $page,
        public readonly ?SiteRenderer $renderer = null,
        private readonly ?string $url = null,
        public readonly ?array $record = null,
    ) {
    }

    /**
     * El camino de la dirección que se sirve, sin barra final («/mi-sitio/noticias/una-noticia»); vacío si no hay
     * petición (la terminal).
     *
     * @return string
     */
    public function currentPath(): string
    {
        $url = $this->url ?? (function_exists('get_current_url') && isset($_SERVER['HTTP_HOST']) ? (string) get_current_url() : '');
        return self::pathOf($url);
    }

    /**
     * El camino de una URL, sin barra final; vacío si no tiene.
     *
     * @param string $url
     * @return string
     */
    public static function pathOf(string $url): string
    {
        $path = parse_url($url, \PHP_URL_PATH);
        return is_string($path) ? rtrim($path, '/') : '';
    }

    /**
     * @return string
     */
    public function langGroup(): string
    {
        return PublicSite::langGroup($this->site);
    }

    /**
     * Una parte del sitio, compilada y pintada.
     *
     * @param string $name
     * @return string
     */
    public function part(string $name): string
    {
        return $this->renderer !== null ? $this->renderer->renderPart($name, $this) : '';
    }
}
