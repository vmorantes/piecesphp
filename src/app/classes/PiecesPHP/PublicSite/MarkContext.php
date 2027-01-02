<?php

/**
 * MarkContext.php
 */

namespace PiecesPHP\PublicSite;

/**
 * MarkContext - Lo que recibe cada marca al pintarse: el sitio, la página, quién pinta las partes y la dirección que se
 * está sirviendo (la usa una lista con data-pcs-exclude-current para no repetir la página abierta) y, en la ficha de un
 * registro, ese registro (MarkRegistry::renderRecord()): viaja aquí, nunca en un estático. La sección de la página la pone
 * CompiledView::paint() con withParent(), y así llega también a sus partes. Los parámetros de la dirección los lee una
 * lista con data-pcs-url (urlParameters()): son del visitante y nunca se pintan sin escapar.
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
     * @param string $parent La página que es la sección de esta (<meta name="pcs-parent">); vacía si no la dice
     * @param array<mixed>|null $query Los parámetros de la dirección que se sirve; null, los de la petición ($_GET)
     */
    public function __construct(
        public readonly string $site,
        public readonly string $page,
        public readonly ?SiteRenderer $renderer = null,
        private readonly ?string $url = null,
        public readonly ?array $record = null,
        public readonly string $parent = '',
        private readonly ?array $query = null,
    ) {
    }

    /**
     * El mismo contexto con la sección de la página.
     *
     * @param string $parent
     * @return self
     */
    public function withParent(string $parent): self
    {
        return new self($this->site, $this->page, $this->renderer, $this->url, $this->record, $parent, $this->query);
    }

    /**
     * Los parámetros de la dirección que se sirve, tal como llegaron.
     *
     * @return array<mixed>
     */
    public function urlParameters(): array
    {
        return $this->query ?? $_GET;
    }

    /**
     * El camino de la dirección que se sirve, sin barra final («/mi-sitio/noticias/una-noticia»); vacío si no hay
     * petición (la terminal).
     *
     * @return string
     */
    public function currentPath(): string
    {
        return self::pathOf($this->requestURL());
    }

    /**
     * La dirección de la página que se pinta, para sus enlaces «#x»: la de su ruta y, en una ficha, la del registro; si el
     * registro no trae una de este sitio, la de la petición. Vacía solo si no hay ninguna (la terminal).
     *
     * @return string
     */
    public function pageURL(): string
    {
        if ($this->record === null) {
            return PublicSite::pageURL($this->page);
        }
        $url = self::ownURL($this->record['row']['url'] ?? '');
        return $url !== '' ? $url : self::ownURL($this->requestURL());
    }

    /**
     * La dirección que se sirve; vacía sin petición.
     *
     * @return string
     */
    private function requestURL(): string
    {
        return $this->url ?? (function_exists('get_current_url') && isset($_SERVER['HTTP_HOST']) ? (string) get_current_url() : '');
    }

    /**
     * Una dirección absoluta o desde la raíz («/…»), sin su «#», si es de este sitio; vacía si es de otro, si se sale de la
     * carpeta de la aplicación o si no tiene esa forma.
     *
     * @param string $url
     * @return string
     */
    public static function ownURL(string $url): string
    {
        $base = parse_url(baseurl());
        $parts = parse_url(trim($url));
        if (!is_array($base) || !is_array($parts) || !isset($base['scheme'], $base['host'], $parts['path'])) {
            return '';
        }
        $sameHost = isset($parts['host'], $parts['scheme'])
            ? in_array(strtolower($parts['scheme']), ['http', 'https'], true) && strcasecmp($parts['host'], $base['host']) === 0 && ($parts['port'] ?? null) === ($base['port'] ?? null)
            : !isset($parts['host']) && !isset($parts['scheme']);
        $root = rtrim($base['path'] ?? '', '/') . '/';
        //El navegador lee «\» como «/» y «%2e» como «.»: con ellos, «..» saldría de la carpeta.
        $climbs = preg_match('#(?:^|[/\\\\])(?:\.|%2e){1,2}(?:[/\\\\]|$)#i', $parts['path']) !== 0;
        if (!$sameHost || $climbs || !str_starts_with($parts['path'], $root)) {
            return '';
        }
        //Se rehace con el origen propio. Las llaves, codificadas: dentro del molde, un «{{campo}}» de la dirección se rellenaría.
        return $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ":{$base['port']}" : '')
            . str_replace(['{', '}'], ['%7B', '%7D'], $parts['path'] . (isset($parts['query']) ? "?{$parts['query']}" : ''));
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
