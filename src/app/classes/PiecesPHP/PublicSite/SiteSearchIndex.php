<?php

/**
 * SiteSearchIndex.php
 */

namespace PiecesPHP\PublicSite;

/**
 * SiteSearchIndex - Las páginas del diseño para el buscador del sitio (SiteSearch): qué dice cada una y con qué palabras la
 * llaman los enlaces. Se lee del HTML una vez y se guarda en app/cache/public-site/<sitio>/search-<huella>.json.
 *
 * Son datos (ADR 0108): al leerlo se valida valor por valor y, si no se entiende, se rehace. Guarda la clave y el texto de
 * reserva de cada trozo traducible, no su traducción: cambiar una traducción no lo deja viejo.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteSearchIndex
{

    /**
     * El HTML de las páginas y de las partes, leído una vez por objeto: isListed() y load() miran los mismos archivos.
     *
     * @var array{pages:array<int|string,string>,parts:array<int|string,string>}|null
     */
    private $sources = null;

    /** El JSON no pasa de aquí, ni al guardarlo ni al leerlo. */
    const MAX_BYTES = CompiledView::MAX_BYTES;
    const MAX_DEPTH = 8;

    /** Las palabras de una búsqueda que cuentan. */
    const MAX_WORDS = 8;

    /** Lo que mide el extracto de una página, en caracteres. */
    const EXCERPT_LENGTH = 160;

    /**
     * Lo que no es texto que se vea, y los controles de un formulario, que no son contenido. Las partes no cuentan: son las mismas
     * en todas las páginas.
     */
    const SKIPPED_ELEMENTS = [
        'pcs-part', 'pcs-list', 'template', 'script', 'style', 'noscript', 'iframe', 'noembed', 'noframes',
        'select', 'option', 'datalist', 'textarea', 'label', 'legend',
    ];

    /** Los elementos que no parten una palabra: «<b>ho</b>la» es «hola». */
    const INLINE_ELEMENTS = [
        'a', 'abbr', 'b', 'bdi', 'bdo', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'font', 'i', 'ins', 'kbd', 'mark', 'q', 's',
        'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr', 'pcs-link', 'pcs-text',
    ];

    /** Entre el título de una página y el nombre del sitio. */
    const TITLE_SEPARATORS = ['|', '·', '•', ':', '–', '—', '-'];

    /** Los separadores de un título que se miran, desde el final: el nombre del sitio va detrás. */
    const MAX_TITLE_ENDINGS = 4;

    /** Las letras con tilde de siempre: con ellas no hace falta descomponer el texto, que cuesta cuatro veces más. */
    const ACCENTS = [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ä' => 'a', 'Ã' => 'a', 'Å' => 'a',
        'ç' => 'c', 'Ç' => 'c',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'ñ' => 'n', 'Ñ' => 'n',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Ö' => 'o', 'Õ' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'Ý' => 'y', 'Ÿ' => 'y',
    ];

    /** Lo que no se ve ni separa palabras (guion opcional, espacios de ancho cero, marca de orden): con ello no casarían. */
    const INVISIBLE = ["\u{00AD}" => '', "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '', "\u{2060}" => '', "\u{FEFF}" => ''];

    /** Dos seguidos sin nada entre ellos son dos cosas si uno es de estos; entre los demás, letras de una palabra. */
    const APART_ELEMENTS = ['a', 'pcs-link', 'time'];

    /**
     * @param string $pagesDirectory La de un sitio importado (pages/) o site/ de un paquete
     * @param string $partsDirectory
     * @param bool $packaged Si $pagesDirectory es site/ de un paquete (PublicSite::pageFiles())
     * @param array<string,string> $records Recurso => la página que es su ficha: no se encuentra, la pinta su módulo
     * @param string $cacheDirectory La de este sitio; vacía, no se guarda
     */
    public function __construct(
        private readonly string $pagesDirectory,
        private readonly string $partsDirectory,
        private readonly bool $packaged,
        private readonly array $records,
        private readonly string $cacheDirectory = '',
    ) {
    }

    /**
     * El de un sitio importado.
     *
     * @param string $site
     * @param string|null $siteDirectory La carpeta con pages/ y parts/; null, app/view/<sitio>
     * @param string|null $cacheDirectory null, app/cache/public-site
     * @return self
     */
    public static function ofSite(string $site, ?string $siteDirectory = null, ?string $cacheDirectory = null): self
    {
        $directory = rtrim($siteDirectory ?? PublicSite::viewDirectory($site), '/');
        return new self(
            "{$directory}/" . PublicSite::PAGES_DIRECTORY,
            "{$directory}/" . PublicSite::PARTS_DIRECTORY,
            false,
            PublicSite::recordPagesIn($directory),
            rtrim($cacheDirectory ?? PublicSite::cacheDirectory(), '/') . "/{$site}",
        );
    }

    /**
     * Los nombres de todas las páginas, también los de las que no se encuentran.
     *
     * @return string[]
     */
    public function pageNames(): array
    {
        return PublicSite::pageNames($this->pagesDirectory, $this->packaged);
    }

    /**
     * Las fichas: no se encuentran, pero el público las ve con cada registro.
     *
     * @return string[]
     */
    public function recordPages(): array
    {
        return array_values($this->records);
    }

    /**
     * Si alguna página o parte del sitio lleva una lista de `search`. No hace el índice.
     *
     * @return bool
     */
    public function isListed(): bool
    {
        $sources = $this->sources();
        foreach ([...$sources['pages'], ...array_combine(array_map(fn (int|string $name): string => PublicSite::PARTS_DIRECTORY . "/{$name}", array_keys($sources['parts'])), $sources['parts'])] as $name => $html) {
            //Casi todas se descartan por su texto: analizar cuesta. Un valor con entidades (&#115;) puede ser el nuestro.
            if (stripos($html, 'pcs-list') === false || preg_match('/(?:pcs-list|resource)\s*+=\s*+["\']?+\s*+(?:' . SiteSearch::RESOURCE . '|[^"\'>&]*+&)/i', $html) !== 1) {
                continue;
            }
            $document = self::parsed((string) $name, $html);
            if ($document !== null && in_array(SiteSearch::RESOURCE, self::declaredLists($document), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Las páginas que casan: primero las que casan por su título o por el nombre que les da un enlace.
     *
     * @param string[] $words words()
     * @param array<mixed> $messages Las traducciones del sitio en el idioma de quien busca (texto o clave => traducción)
     * @param array<int|string,true> $hidden Las páginas que no ve el público, por su nombre
     * @return array<int,array{page:string,title:string,excerpt:string}>
     */
    public function search(array $words, array $messages, array $hidden): array
    {
        if ($words === []) {
            return [];
        }
        $index = $this->load();
        $pages = self::shownPages($index['pages'], $hidden);
        $titles = self::shownTitles(array_map(fn (array $page): string => self::message($messages, $page['title'], $page['title']), $pages));
        $names = self::names($index['links'], $messages, $hidden);
        $titles = self::namedTitles($pages, $titles, $names);
        $named = [];
        $others = [];
        foreach ($pages as $position => $page) {
            $title = $titles[$position];
            $name = self::fold($title . "\n" . implode("\n", $names[$page['page']] ?? []));
            $missing = array_filter($words, fn (string $word): bool => !str_contains($name, $word));
            $description = self::message($messages, $page['description'], $page['description']);
            $text = $foldedText = '';
            if ($missing !== [] || $description === '') {
                $text = self::text($page['text'], $messages);
                $foldedText = self::fold($text);
            }
            if ($missing !== []) {
                $foldedDescription = self::fold($description);
                foreach ($missing as $word) {
                    if (!str_contains($foldedText, $word) && !str_contains($foldedDescription, $word)) {
                        continue 2;
                    }
                }
            }
            $excerpt = $missing === [] && $description !== '' ? '' : self::excerpt($text, $foldedText, $words);
            $row = ['page' => $page['page'], 'title' => $title, 'excerpt' => $excerpt !== '' ? $excerpt : self::summary($description, $text)];
            if ($missing === []) {
                $named[] = $row;
            } else {
                $others[] = $row;
            }
        }
        return array_merge($named, $others);
    }

    /**
     * Todas las páginas que se pueden encontrar, con los textos del diseñador: los ejemplos de la vista previa.
     *
     * @param array<int|string,true> $hidden
     * @return array<int,array{page:string,title:string,excerpt:string}>
     */
    public function examples(array $hidden): array
    {
        $index = $this->load();
        $pages = self::shownPages($index['pages'], $hidden);
        $titles = self::namedTitles($pages, self::shownTitles(array_column($pages, 'title')), self::names($index['links'], [], $hidden));
        $rows = [];
        foreach ($pages as $position => $page) {
            $rows[] = ['page' => $page['page'], 'title' => $titles[$position], 'excerpt' => self::summary($page['description'], self::text($page['text'], []))];
        }
        return $rows;
    }

    /**
     * Las páginas sin las ocultas. Se quitan antes de nada: ni lo que se tarda ni la coletilla de los títulos las delatan.
     *
     * @param list<array{page:string,title:string,description:string,text:list<string|array{0:string,1:string}>}> $pages
     * @param array<int|string,true> $hidden
     * @return list<array{page:string,title:string,description:string,text:list<string|array{0:string,1:string}>}>
     */
    private static function shownPages(array $pages, array $hidden): array
    {
        return array_values(array_filter($pages, fn (array $page): bool => !isset($hidden[$page['page']])));
    }

    /**
     * Las palabras de una búsqueda, sin mayúsculas ni tildes: hasta MAX_WORDS.
     *
     * @param string $query
     * @return string[]
     */
    public static function words(string $query): array
    {
        $words = preg_split('/\s+/u', self::fold(mb_scrub($query, 'UTF-8')), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        return array_slice(array_values(array_unique($words)), 0, self::MAX_WORDS);
    }

    /**
     * Un texto sin mayúsculas, tildes ni invisibles, como normalized() de pcs.js. Los blancos no cambian: excerpt() cuenta con ello.
     *
     * @param string $text UTF-8
     * @return string
     */
    public static function fold(string $text): string
    {
        $plain = strtolower(strtr($text, self::ACCENTS + self::INVISIBLE));
        //Si de lo que no es ASCII solo quedan signos («», ¿, …, —), ya está.
        if (preg_match('/[\xC3-\xE1\xE3-\xFF]|\xE2[\x83-\xBF]/', $plain) !== 1) {
            return $plain;
        }
        $lower = mb_strtolower(strtr($text, self::INVISIBLE), 'UTF-8');
        $decomposed = class_exists(\Normalizer::class) ? \Normalizer::normalize($lower, \Normalizer::FORM_D) : strtr($lower, self::ACCENTS);
        return (string) preg_replace('/[\x{0300}-\x{036F}]+/u', '', is_string($decomposed) ? $decomposed : $lower);
    }

    /**
     * Las páginas y los enlaces, de la caché si está al día. Si no se puede guardar se busca igual, y se anota una vez.
     *
     * @return array{pages:list<array{page:string,title:string,description:string,text:list<string|array{0:string,1:string}>}>,links:list<array{pages:list<string>,names:list<array{0:string,1:list<string|array{0:string,1:string}>}>}>}
     */
    private function load(): array
    {
        ['pages' => $pages, 'parts' => $parts] = $this->sources();
        if ($this->cacheDirectory === '') {
            return $this->build($pages, $parts);
        }
        $name = 'search-' . $this->fingerprint($pages, $parts) . '.json';
        $index = self::read("{$this->cacheDirectory}/{$name}");
        if ($index === null) {
            $index = $this->build($pages, $parts);
            $this->store($name, $index);
        }
        //Lo que diga el archivo no añade páginas al sitio.
        $index['pages'] = array_values(array_filter($index['pages'], fn (array $page): bool => isset($pages[$page['page']]) && !in_array($page['page'], $this->records, true)));
        return $index;
    }

    /**
     * @return array{pages:array<int|string,string>,parts:array<int|string,string>}
     */
    private function sources(): array
    {
        if ($this->sources === null) {
            $this->sources = ['pages' => [], 'parts' => []];
            foreach (PublicSite::pageFiles($this->pagesDirectory, $this->packaged) as $page) {
                $this->sources['pages'][$page['name']] = (string) file_get_contents("{$this->pagesDirectory}/{$page['file']}");
            }
            foreach (PublicSite::namesIn($this->partsDirectory) as $name) {
                $this->sources['parts'][$name] = (string) file_get_contents("{$this->partsDirectory}/{$name}.html");
            }
        }
        return $this->sources;
    }

    /**
     * @param array<int|string,string> $pages
     * @param array<int|string,string> $parts
     * @return string
     */
    private function fingerprint(array $pages, array $parts): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, PublicSite::ENGINE_VERSION . "\0" . MarkRules::fingerprint() . "\0" . implode(',', MarkRegistry::names()) . "\0" . implode(',', MarkRegistry::changed()) . "\0" . (json_encode($this->records) ?: ''));
        foreach (['page' => $pages, 'part' => $parts] as $kind => $files) {
            foreach ($files as $name => $html) {
                hash_update($hash, "\0{$kind}\0{$name}\0" . strlen($html) . "\0{$html}");
            }
        }
        return substr(hash_final($hash), 0, 24);
    }

    /**
     * El índice guardado, o null si no está, no cabe o algo no es lo que tiene que ser: se rehace.
     *
     * @param string $file
     * @return array{pages:list<array{page:string,title:string,description:string,text:list<string|array{0:string,1:string}>}>,links:list<array{pages:list<string>,names:list<array{0:string,1:list<string|array{0:string,1:string}>}>}>}|null
     */
    private static function read(string $file): ?array
    {
        $size = is_file($file) ? filesize($file) : false;
        $raw = is_int($size) && $size <= self::MAX_BYTES ? @file_get_contents($file) : false; //con @: otra petición puede borrarlo entre medias, y entonces se rehace
        $data = is_string($raw) ? json_decode($raw, true, self::MAX_DEPTH) : null;
        if (!is_array($data) || !is_array($data['pages'] ?? null) || !is_array($data['links'] ?? null)) {
            return null;
        }
        $index = ['pages' => [], 'links' => []];
        foreach ($data['pages'] as $page) {
            $name = is_array($page) ? ($page['page'] ?? null) : null;
            $title = is_array($page) ? ($page['title'] ?? null) : null;
            $description = is_array($page) ? ($page['description'] ?? null) : null;
            $text = is_array($page) ? self::validPieces($page['text'] ?? null) : null;
            if (!self::isPageName($name) || !is_string($title) || !is_string($description) || $text === null) {
                return null;
            }
            $index['pages'][] = ['page' => $name, 'title' => $title, 'description' => $description, 'text' => $text];
        }
        foreach ($data['links'] as $source) {
            $from = is_array($source) ? ($source['pages'] ?? null) : null;
            $written = is_array($source) ? ($source['names'] ?? null) : null;
            if (!is_array($from) || !is_array($written)) {
                return null;
            }
            $origins = [];
            foreach ($from as $origin) {
                if (!self::isPageName($origin)) {
                    return null;
                }
                $origins[] = $origin;
            }
            $names = [];
            foreach ($written as $link) {
                $page = is_array($link) ? ($link[0] ?? null) : null;
                $pieces = is_array($link) ? self::validPieces($link[1] ?? null) : null;
                if (!self::isPageName($page) || $pieces === null) {
                    return null;
                }
                $names[] = [$page, $pieces];
            }
            $index['links'][] = ['pages' => $origins, 'names' => $names];
        }
        return $index;
    }

    /**
     * @param mixed $name
     * @return bool
     * @phpstan-assert-if-true string $name
     */
    private static function isPageName(mixed $name): bool
    {
        return is_string($name) && PublicSite::isValidPageName($name);
    }

    /**
     * Los trozos de un texto: uno del diseñador, tal cual, o [clave, texto de reserva]. Null si alguno no lo es.
     *
     * @param mixed $pieces
     * @return list<string|array{0:string,1:string}>|null
     */
    private static function validPieces(mixed $pieces): ?array
    {
        if (!is_array($pieces)) {
            return null;
        }
        $valid = [];
        foreach ($pieces as $piece) {
            if (is_string($piece)) {
                $valid[] = $piece;
            } elseif (is_array($piece) && count($piece) === 2 && is_string($piece[0] ?? null) && is_string($piece[1] ?? null)) {
                $valid[] = [$piece[0], $piece[1]];
            } else {
                return null;
            }
        }
        return $valid;
    }

    /**
     * Guarda el índice y borra los anteriores de este sitio.
     *
     * @param string $name
     * @param array<string,mixed> $index
     * @return void
     */
    private function store(string $name, array $index): void
    {
        try {
            $json = json_encode($index, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR, self::MAX_DEPTH);
            if (strlen($json) > self::MAX_BYTES) {
                throw new \RuntimeException('pasa de ' . self::MAX_BYTES . ' bytes');
            }
            SiteRenderer::storeInCache($this->cacheDirectory, $name, $json);
        } catch (\Throwable $e) {
            PublicSite::logUnique(ResourceContract::failure("El índice del buscador no se pudo guardar en {$this->cacheDirectory}, y cada búsqueda lo hace otra vez", $e));
            return;
        }
        foreach (glob("{$this->cacheDirectory}/search-*") ?: [] as $old) {
            if (basename($old) !== $name && preg_match('/^search-[0-9a-f]{24}\.json$/D', basename($old)) === 1) {
                @unlink($old); //RETORNO-IGNORADO: un índice viejo que no se borra no se vuelve a leer: su huella ya no casa
            }
        }
    }

    /**
     * El índice, leído del HTML. Una página o una parte que no se puede leer se salta, y se anota una vez.
     *
     * @param array<int|string,string> $pages
     * @param array<int|string,string> $parts
     * @return array{pages:list<array{page:string,title:string,description:string,text:list<string|array{0:string,1:string}>}>,links:list<array{pages:list<string>,names:list<array{0:string,1:list<string|array{0:string,1:string}>}>}>}
     */
    private function build(array $pages, array $parts): array
    {
        $index = ['pages' => [], 'links' => []];
        $found = [];
        $partLinks = [];
        //Las que pide cada parte: todas, y las que quedan sin las marcas del proyecto.
        $partParts = ['all' => [], 'public' => []];
        $partHides = [];
        $shownIn = [];
        foreach ($parts as $name => $html) {
            $document = self::parsed((string) $name, '<!DOCTYPE html><html><head></head><body>' . $html . '</body></html>');
            if ($document === null) {
                continue;
            }
            $partHides[$name] = self::asksNoIndex($document);
            $partParts['all'][$name] = self::partsIn($document);
            self::removeProjectMarks($document, $html);
            $partParts['public'][$name] = self::partsIn($document);
            $partLinks[$name] = $document->body !== null ? self::linksIn($document->body, '') : [];
        }
        foreach ($pages as $name => $html) {
            $name = (string) $name;
            $document = self::parsed($name, $html);
            if ($document === null) {
                continue;
            }
            //Lo que la saca del buscador cuenta esté donde esté, también en una parte o dentro de una marca del proyecto.
            $isHidden = self::asksNoIndex($document);
            foreach (self::reached(self::partsIn($document), $partParts['all']) as $part) {
                $isHidden = $isHidden || ($partHides[$part] ?? false);
            }
            //La página de resultados no se encuentra a sí misma. Las listas de sus partes no cuentan: un buscador en la cabecera está en todas.
            $isHidden = $isHidden || in_array(SiteSearch::RESOURCE, self::declaredLists($document), true);
            self::removeProjectMarks($document, $html);
            foreach (self::reached(self::partsIn($document), $partParts['public']) as $part) {
                $shownIn[$part][] = $name;
            }
            $body = $document->body;
            if ($body === null) {
                continue;
            }
            $index['links'][] = ['pages' => [$name], 'names' => self::linksIn($body, PublicSite::pageDirectory($name))];
            if ($isHidden || in_array($name, $this->records, true)) {
                continue;
            }
            $head = self::headOf($document);
            $found[$name] = true;
            $pieces = [];
            self::collect($body, $pieces, false);
            $index['pages'][] = ['page' => $name, 'title' => $head['title'], 'description' => $head['description'], 'text' => self::joined($pieces)];
        }
        //Las partes, delante: el menú nombra las páginas mejor que un «aquí» de otra.
        $fromParts = [];
        foreach ($shownIn as $part => $in) {
            $fromParts[] = ['pages' => $in, 'names' => $partLinks[$part] ?? []];
        }
        $index['links'] = array_merge($fromParts, $index['links']);
        foreach ($index['links'] as &$source) {
            $source['names'] = array_values(array_filter($source['names'], fn (array $name): bool => isset($found[$name[0]])));
        }
        unset($source);
        $index['links'] = array_values(array_filter($index['links'], fn (array $source): bool => $source['names'] !== []));
        return $index;
    }

    /**
     * @param string $name
     * @param string $html
     * @return \Dom\HTMLDocument|null Null si no se puede leer
     */
    private static function parsed(string $name, string $html): ?\Dom\HTMLDocument
    {
        try {
            return Compiler::parse(Compiler::voidMarks($html) ?? $html);
        } catch (\Throwable $e) {
            PublicSite::logUnique(ResourceContract::failure("El buscador del sitio público no puede leer «{$name}», y no sale en él", $e));
            return null;
        }
    }

    /**
     * El título y la descripción, leídos como el compilador.
     *
     * @param \Dom\HTMLDocument $document
     * @return array{title:string,description:string}
     */
    private static function headOf(\Dom\HTMLDocument $document): array
    {
        $head = ['title' => trim((string) $document->head?->getElementsByTagName('title')->item(0)?->textContent), 'description' => ''];
        foreach (iterator_to_array($document->getElementsByTagName('meta')) as $meta) {
            //Una <pcs-part name="description"> también es aquí una <meta> (Compiler::voidMarks()).
            if (!$meta->hasAttribute('data-pcs-mark') && mb_strtolower(mb_trim((string) $meta->getAttribute('name'))) === 'description') {
                $head['description'] = trim((string) $meta->getAttribute('content'));
            }
        }
        return $head;
    }

    /**
     * Si una página o una parte pide a los buscadores que no la enseñen: <meta name="robots"> con noindex o none.
     *
     * @param \Dom\HTMLDocument $document
     * @return bool
     */
    private static function asksNoIndex(\Dom\HTMLDocument $document): bool
    {
        foreach (iterator_to_array($document->getElementsByTagName('meta')) as $meta) {
            if (!$meta->hasAttribute('data-pcs-mark') && mb_strtolower(mb_trim((string) $meta->getAttribute('name'))) === 'robots') {
                $directives = preg_split('/[\s,]+/', strtolower((string) $meta->getAttribute('content')), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
                if (array_intersect(['noindex', 'none'], $directives) !== []) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Quita las marcas del proyecto con todo lo que llevan, en sus dos formas: a quién enseñan su contenido solo lo saben ellas.
     * También las que nadie registra, que se pintan vacías, y las del kit que el proyecto sustituyó o quitó.
     *
     * @param \Dom\HTMLDocument $document
     * @param string $html El suyo
     * @return void
     */
    private static function removeProjectMarks(\Dom\HTMLDocument $document, string $html): void
    {
        $changed = MarkRegistry::changed();
        $kit = array_diff(array_keys(MarkRules::kitRules()['marks']), $changed);
        $hasMarks = preg_match_all('/<(pcs-[a-z0-9-]++)/i', $html, $written) > 0;
        $selectors = array_diff(array_unique(array_map(strtolower(...), $hasMarks ? $written[1] : [])), $kit);
        //Una marca sin contenido ya es aquí una <meta> (Compiler::voidMarks()).
        foreach ($changed as $mark) {
            $selectors[] = "meta[data-pcs-mark=\"{$mark}\"]";
        }
        foreach (MarkRules::attributeMarks() as $attribute => $mark) {
            if (!in_array($mark['mark'], $kit, true)) {
                $selectors[] = "[{$attribute}]";
            }
        }
        foreach ($selectors !== [] ? iterator_to_array($document->querySelectorAll(implode(', ', $selectors))) : [] as $element) {
            /** @var \Dom\Element $element */
            $element->remove();
        }
    }

    /**
     * Unas partes y las que llevan dentro, sin repetir; en círculo, una vez.
     *
     * @param list<string> $names
     * @param array<int|string,list<string>> $inside Parte => las que pide
     * @return list<string>
     */
    private static function reached(array $names, array $inside): array
    {
        for ($position = 0; $position < count($names); $position++) {
            $names = array_merge($names, array_values(array_diff($inside[$names[$position]] ?? [], $names)));
        }
        return $names;
    }

    /**
     * Los recursos que lista la página en su propio HTML.
     *
     * @param \Dom\HTMLDocument $document
     * @return string[]
     */
    private static function declaredLists(\Dom\HTMLDocument $document): array
    {
        $resources = [];
        foreach ($document->querySelectorAll('pcs-list[resource], [' . MarkRules::LIST_ATTRIBUTE . ']') as $list) {
            /** @var \Dom\Element $list */
            $resources[] = trim((string) $list->getAttribute($list->localName === 'pcs-list' ? 'resource' : MarkRules::LIST_ATTRIBUTE));
        }
        return $resources;
    }

    /**
     * Las partes que pide una página o una parte, también en su <head>, sin repetir.
     *
     * @param \Dom\HTMLDocument|\Dom\Element $root
     * @return list<string>
     */
    private static function partsIn(\Dom\HTMLDocument|\Dom\Element $root): array
    {
        $names = [];
        foreach ($root->querySelectorAll('meta[data-pcs-mark="pcs-part"], pcs-part') as $part) {
            /** @var \Dom\Element $part */
            $names[] = (string) $part->getAttribute('name');
        }
        return array_values(array_unique($names));
    }

    /**
     * Los enlaces a páginas del sitio y su texto; también los de un menú que empieza escondido.
     *
     * @param \Dom\Element $root
     * @param string $directory La carpeta de la página dentro de site/ (PublicSite::pageDirectory()); vacía en una parte
     * @return list<array{0:string,1:list<string|array{0:string,1:string}>}>
     */
    private static function linksIn(\Dom\Element $root, string $directory): array
    {
        $links = [];
        foreach ($root->querySelectorAll('pcs-link[page], [data-pcs-link], a[href]') as $link) {
            /** @var \Dom\Element $link */
            $page = $link->localName === 'pcs-link' ? $link->getAttribute('page') : ($link->getAttribute('data-pcs-link') ?? self::pageOf((string) $link->getAttribute('href'), $directory));
            if ($page === null || !PublicSite::isValidPageName(trim($page))) {
                continue;
            }
            $pieces = self::translatable($link);
            if ($pieces === []) {
                self::collect($link, $pieces, true);
            }
            $name = [trim($page), self::joined($pieces)];
            if ($name[1] !== []) {
                $links[json_encode($name) ?: ''] = $name;
            }
        }
        return array_values($links);
    }

    /**
     * La página de un enlace escrito con su archivo («about.html#x», «../../pages/a/b.html»), con las formas que reescribe el
     * compilador; null si no va a una.
     *
     * @param string $href
     * @param string $directory
     * @return string|null
     */
    private static function pageOf(string $href, string $directory): ?string
    {
        $path = explode('#', trim($href))[0];
        if (!str_ends_with($path, '.html') || !PublicSite::isRelativeReference($path)) {
            return null;
        }
        $segments = [];
        foreach (explode('/', $directory . $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }
        $path = substr(implode('/', $segments), 0, -5);
        return str_starts_with($path, PublicSite::PAGES_DIRECTORY . '/') ? substr($path, strlen(PublicSite::PAGES_DIRECTORY) + 1) : $path;
    }

    /**
     * Los trozos de texto de un elemento, en orden.
     *
     * @param \Dom\Node $node
     * @param list<string|array{0:string,1:string}> $pieces
     * @param bool $withHidden Si cuenta lo que lleva `hidden`
     * @return void
     */
    private static function collect(\Dom\Node $node, array &$pieces, bool $withHidden): void
    {
        for ($child = $node->firstChild; $child !== null; $child = $child->nextSibling) {
            if ($child instanceof \Dom\Text) {
                $pieces[] = $child->data;
                continue;
            }
            if (!$child instanceof \Dom\Element || in_array($child->localName, self::SKIPPED_ELEMENTS, true) || self::isControl($child) || (!$withHidden && $child->hasAttribute('hidden'))) {
                continue;
            }
            $isInline = in_array($child->localName, self::INLINE_ELEMENTS, true);
            $previous = $child->previousSibling;
            $pieces[] = $isInline && !($previous instanceof \Dom\Element && (self::isApart($child) || self::isApart($previous))) ? '' : ' ';
            $translatable = self::translatable($child);
            if ($translatable !== []) {
                array_push($pieces, ...$translatable);
            } else {
                self::collect($child, $pieces, $withHidden);
            }
            $pieces[] = $isInline ? '' : ' ';
        }
    }

    /**
     * Si un <button> es de un formulario o de una lista. Los demás cuentan: muchas preguntas frecuentes son botones que
     * despliegan la respuesta.
     *
     * @param \Dom\Element $element
     * @return bool
     */
    private static function isControl(\Dom\Element $element): bool
    {
        if ($element->localName !== 'button') {
            return false;
        }
        $lists = MarkRules::listRules();
        $marks = array_filter([$lists['more'], $lists['filter'], $lists['search'], $lists['loading'], $lists['error']], fn (string $name): bool => $element->hasAttribute($name));
        return $marks !== [] || $element->hasAttribute('form') || $element->closest('form, pcs-form') !== null;
    }

    /**
     * @param \Dom\Element $element
     * @return bool
     */
    private static function isApart(\Dom\Element $element): bool
    {
        return in_array($element->localName, self::APART_ELEMENTS, true) || $element->hasAttribute('data-pcs-link');
    }

    /**
     * Los trozos de un elemento con pcs-text, en sus dos formas; vacío si no lo lleva.
     *
     * @param \Dom\Element $element
     * @return list<string|array{0:string,1:string}>
     */
    private static function translatable(\Dom\Element $element): array
    {
        $key = (string) $element->getAttribute($element->localName === 'pcs-text' ? 'key' : 'data-pcs-text');
        if ($key === '') {
            return [];
        }
        $content = (string) $element->textContent;
        //Los blancos de los extremos, fuera de la clave, como en la página.
        return [preg_match('/^\s/', $content) === 1 ? ' ' : '', [$key, self::collapsed(trim($content))], preg_match('/\s$/D', $content) === 1 ? ' ' : ''];
    }

    /**
     * Los trozos de collect() con los seguidos juntos y sus blancos en uno; vacío si no dicen nada.
     *
     * @param list<string|array{0:string,1:string}> $pieces
     * @return list<string|array{0:string,1:string}>
     */
    private static function joined(array $pieces): array
    {
        $joined = [];
        $text = '';
        $says = false;
        foreach ([...$pieces, null] as $piece) {
            if (is_string($piece)) {
                $text .= $piece;
                continue;
            }
            $text = self::collapsed($text);
            if ($text !== '') {
                $says = $says || $text !== ' ';
                $joined[] = $text;
            }
            $text = '';
            if ($piece !== null) {
                $says = true;
                $joined[] = $piece;
            }
        }
        return $says ? $joined : [];
    }

    /**
     * @param string $text
     * @return string
     */
    private static function collapsed(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', strtr($text, self::INVISIBLE));
    }

    /**
     * Una traducción del sitio; sin ella, el texto de reserva. La misma regla que pcs-text, y que el título y la descripción.
     *
     * @param array<mixed> $messages
     * @param string $key
     * @param string $fallback
     * @return string
     */
    private static function message(array $messages, string $key, string $fallback): string
    {
        $translated = $key !== '' ? $messages[$key] ?? $key : '';
        return is_string($translated) && $translated !== $key ? mb_scrub($translated, 'UTF-8') : $fallback;
    }

    /**
     * @param list<string|array{0:string,1:string}> $pieces
     * @param array<mixed> $messages
     * @return string
     */
    private static function text(array $pieces, array $messages): string
    {
        $text = '';
        foreach ($pieces as $piece) {
            $text .= is_string($piece) ? $piece : self::message($messages, $piece[0], $piece[1]);
        }
        return $text;
    }

    /**
     * Cómo llaman a cada página los enlaces que ve el público: el de una página oculta, o el de una parte que solo usan
     * páginas ocultas, no cuenta.
     *
     * @param list<array{pages:list<string>,names:list<array{0:string,1:list<string|array{0:string,1:string}>}>}> $links
     * @param array<mixed> $messages
     * @param array<int|string,true> $hidden
     * @return array<int|string,list<string>>
     */
    private static function names(array $links, array $messages, array $hidden): array
    {
        $names = [];
        foreach ($links as $source) {
            $isSeen = array_diff_key(array_flip($source['pages']), $hidden) !== [];
            foreach ($isSeen ? $source['names'] : [] as [$page, $pieces]) {
                $names[$page][] = self::text($pieces, $messages);
            }
        }
        return $names;
    }

    /**
     * Los títulos, con el primer nombre que le da un enlace a la página que no tiene <title>; sin enlaces, su nombre de archivo.
     *
     * @param list<array{page:string,title:string,description:string,text:list<string|array{0:string,1:string}>}> $pages
     * @param array<int,string> $titles
     * @param array<int|string,list<string>> $names
     * @return array<int,string>
     */
    private static function namedTitles(array $pages, array $titles, array $names): array
    {
        foreach ($pages as $position => $page) {
            if ($titles[$position] === '') {
                $written = array_filter(array_map(trim(...), $names[$page['page']] ?? []), fn (string $name): bool => $name !== '');
                $titles[$position] = array_values($written)[0] ?? $page['page'];
            }
        }
        return $titles;
    }

    /**
     * Los títulos sin la coletilla común del sitio (« | Nombre»): la más larga que lleve más de la mitad, con tres páginas o más.
     *
     * @param array<int,string> $titles
     * @return array<int,string>
     */
    private static function shownTitles(array $titles): array
    {
        $titles = array_map(fn (string $title): string => trim(self::collapsed($title)), $titles);
        if (count($titles) < 3) {
            return $titles;
        }
        $endings = [];
        $counts = [];
        foreach ($titles as $position => $title) {
            $endings[$position] = self::endingsOf($title);
            foreach ($endings[$position] as $ending) {
                $counts[$ending] = ($counts[$ending] ?? 0) + 1;
            }
        }
        foreach ($endings as $position => $candidates) {
            foreach ($candidates as $ending) {
                if ($counts[$ending] * 2 > count($titles)) {
                    $titles[$position] = substr($titles[$position], 0, -strlen($ending));
                    break;
                }
            }
        }
        return $titles;
    }

    /**
     * Los finales de un título desde cada uno de sus últimos separadores, el más largo primero. El título entero no es un final:
     * no se queda vacío.
     *
     * @param string $title Con sus blancos en uno
     * @return list<string>
     */
    private static function endingsOf(string $title): array
    {
        $endings = [];
        $length = strlen($title);
        $next = $length;
        //Hacia atrás y sin partirlo: un título con miles de separadores no gasta memoria.
        while ($next > 0 && count($endings) < self::MAX_TITLE_ENDINGS) {
            $space = strrpos($title, ' ', $next - 1 - $length);
            if ($space === false || $space === 0) {
                break;
            }
            if ($next < $length && in_array(substr($title, $space + 1, $next - $space - 1), self::TITLE_SEPARATORS, true)) {
                array_unshift($endings, substr($title, $space));
            }
            $next = $space;
        }
        return $endings;
    }

    /**
     * De qué va una página: su descripción y, si no la tiene, cómo empieza.
     *
     * @param string $description
     * @param string $text
     * @return string
     */
    private static function summary(string $description, string $text): string
    {
        return $description !== '' ? $description : self::window(explode(' ', trim($text)), 0);
    }

    /**
     * El trozo del texto alrededor de la primera palabra buscada que aparece en él; vacío si ninguna.
     *
     * @param string $text
     * @param string $folded fold($text): tiene los mismos blancos, así que la palabra número n es la misma en los dos
     * @param string[] $words
     * @return string
     */
    private static function excerpt(string $text, string $folded, array $words): string
    {
        foreach ($words as $word) {
            $position = strpos($folded, $word);
            if ($position !== false) {
                return self::window(explode(' ', $text), substr_count($folded, ' ', 0, $position));
            }
        }
        return '';
    }

    /**
     * Unas EXCERPT_LENGTH letras alrededor de una palabra, sin cortar ninguna; solo se corta la que no quepa entera.
     *
     * @param string[] $tokens
     * @param int $center
     * @return string
     */
    private static function window(array $tokens, int $center): string
    {
        $length = mb_strlen($tokens[$center] ?? '');
        if ($length > self::EXCERPT_LENGTH) {
            return mb_substr($tokens[$center], 0, self::EXCERPT_LENGTH) . '…';
        }
        $from = $to = $center;
        //Un tercio delante; lo demás, detrás; y si detrás no hay tanto, otra vez delante.
        foreach ([intdiv(self::EXCERPT_LENGTH, 3), self::EXCERPT_LENGTH, self::EXCERPT_LENGTH] as $step => $limit) {
            while (true) {
                $next = $step === 1 ? $to + 1 : $from - 1;
                $grown = $length + 1 + mb_strlen($tokens[$next] ?? '');
                if (!isset($tokens[$next]) || $grown > $limit) {
                    break;
                }
                $length = $grown;
                $from = min($from, $next);
                $to = max($to, $next);
            }
        }
        $shown = trim(self::collapsed(implode(' ', array_slice($tokens, $from, $to - $from + 1))));
        $before = trim(implode('', array_slice($tokens, 0, $from))) !== '';
        $after = trim(implode('', array_slice($tokens, $to + 1))) !== '';
        return $shown === '' ? '' : ($before ? '…' : '') . $shown . ($after ? '…' : '');
    }
}
