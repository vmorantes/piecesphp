<?php

/**
 * SiteLint.php
 */

namespace PiecesPHP\PublicSite;

/**
 * SiteLint - Lo que el comprobador del diseñador (kit/pcs/check.js, lint()) y la importación miran del sitio más allá de
 * las marcas, con los mismos textos y el mismo veredicto: lo que finge funcionar, las URL absolutas a servicios que el
 * proyecto no conoce (y la ruta local disfrazada, error), los bloques copiados en vez de partes, las referencias a
 * archivos que no existen o que existen con otras mayúsculas (HTML, partes y CSS), los archivos que no son de un sitio
 * y las imágenes pesadas. Las listas y los límites salen de rules.json. externalUrls(), repeatedBlocks() y
 * withoutComments() son los de PiecesPHP 10.63.0; el recorrido por texto es el de parseHtml() de check.js.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteLint
{

    const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
    const RAW = ['script', 'style', 'textarea', 'title'];
    const URL_ATTRIBUTES = ['src', 'href', 'srcset', 'data-srcset', 'poster', 'data-src', 'data-bg', 'data-background', 'action', 'formaction'];
    const RESOURCE_RELS = ['stylesheet', 'preload', 'modulepreload', 'prefetch', 'icon', 'apple-touch-icon', 'manifest'];
    const SCRIPT_TYPES = ['', 'text/javascript', 'application/javascript', 'module'];
    const NAMESPACE_HOSTS = ['www.w3.org'];
    const BLANKS = "\t\n\f\r ";
    const TEXT_URL = '/[`\'"(][\t\n\f\r ]*((?:https?:)?\/\/(?:localhost|\d{1,3}(?:\.\d{1,3}){3}|[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})(?::\d+)?[^\t\n\f\r \'"`()<>]*)/';
    const STYLE_URL = '/url\([\t\n\f\r ]*[\'"]?((?:https?:)?\/\/[^\'")\t\n\f\r ]+)/i';
    const TAG_PATTERN = '/<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*(\/?)>/A';
    const ATTR_PATTERN = '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/';
    const BLOCK_MINIMUM = 300;
    const BLOCK_PAGES = 3;

    /** Clases de lo que finge ser un botón o un campo (lintFakes de check.js). */
    const BUTTON_CLASSES = ['btn', 'button', 'w-button'];
    const FIELD_CLASS = '/^(search|field|input)(-|$)/i';

    /** Lo que no puede ir dentro de un enlace (<a> o <pcs-link>): otro elemento interactivo. */
    const INTERACTIVE = ['a', 'button', 'input', 'select', 'textarea', 'pcs-link', 'pcs-form', 'form', 'iframe', 'details', 'label'];

    /** Etiquetas y atributos con la ruta de un archivo del paquete (checkLocalReference de check.js). */
    const REFERENCE_ATTRIBUTES = ['img' => 'src', 'script' => 'src', 'source' => 'src', 'video' => 'src', 'audio' => 'src', 'link' => 'href', 'a' => 'href'];

    /** Las imágenes cuyo peso se mira. */
    const IMAGE_PATTERN = '/\.(jpe?g|png|gif|webp|avif)$/iD';

    /** Lo que se añade a cada problema de una referencia en una parte. */
    const PART_PATH_NOTE = ' (en una parte, las rutas se escriben como desde site/, porque la parte se pinta dentro de la página)';

    /**
     * Los problemas que va encontrando problems(); se vacía al empezar y al terminar.
     *
     * @var array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    private static $found = [];

    /**
     * Los prefijos que sirve el proyecto (pcs.json, `served`): una referencia a ellos no se busca en el paquete.
     *
     * @var string[]
     */
    private static $served = [];

    /**
     * @param string $level
     * @param string $file
     * @param int $line
     * @param string $message
     * @param string $fix
     * @return void
     */
    private static function report(string $level, string $file, int $line, string $message, string $fix): void
    {
        self::$found[] = ['level' => $level, 'file' => $file, 'line' => $line, 'message' => $message, 'fix' => $fix];
    }

    /**
     * Todos los problemas de un sitio, en el orden de check.js: lo que no es de un sitio, el peso de las imágenes, las
     * referencias, lo que finge, las URL ajenas y los bloques repetidos. Lo oculto (DesignerKit::HIDDEN_PATTERN) no cuenta.
     *
     * @param array<string,array{text:string|null,size:int}> $files Ruta relativa a site/ => su texto (null si no es de texto) y su peso
     * @param string[] $handled Prefijos de atributo que el proyecto maneja con su JS (además de data-pcs-)
     * @param string[] $served PublicSite::servedPrefixes() del pcs.json
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    public static function problems(array $files, array $handled = [], array $served = []): array
    {
        self::$found = [];
        self::$served = $served;
        $visible = [];
        foreach ($files as $path => $file) {
            if (preg_match(DesignerKit::HIDDEN_PATTERN, (string) $path) !== 1) {
                $visible[(string) $path] = $file;
            }
        }
        ksort($visible, \SORT_STRING);
        $site = DesignerKit::SITE_DIRECTORY;
        $rules = MarkRules::rules();
        $limit = (int) ($rules['imageWarningBytes'] ?? 0);
        foreach ($visible as $path => $file) {
            if (MarkRules::isForbiddenPath($path, $rules)) {
                self::report('error', "{$site}/{$path}", 0, 'Este tipo de archivo no se admite en un sitio: el servidor podría ejecutarlo.', 'Quítalo; el sitio solo lleva HTML, CSS, JavaScript, imágenes, fuentes y documentos.');
            }
            if ($limit > 0 && preg_match(self::IMAGE_PATTERN, $path) === 1 && $file['size'] > $limit) {
                self::report('aviso', "{$site}/{$path}", 0, 'Esta imagen pesa ' . (int) round($file['size'] / 1024) . ' KB (más de ' . (int) round($limit / 1024) . ' KB): tarda en cargar.', 'Guárdala más ligera (WebP, a la medida en que se ve) antes de devolver el paquete.');
            }
        }
        $htmlPaths = array_values(array_filter(array_keys($visible), fn (string $path): bool => preg_match('#^([^/]+|parts/[^/]+)\.html$#i', $path) === 1));
        foreach ($htmlPaths as $path) {
            $tree = self::tree((string) ($visible[$path]['text'] ?? ''));
            self::references("{$site}/{$path}", $tree, $visible, str_starts_with($path, 'parts/'));
            self::fakes("{$site}/{$path}", $tree, $handled);
        }
        foreach (array_keys($visible) as $path) {
            if (preg_match('#^assets/.+\.css$#i', $path) === 1) {
                self::cssReferences($path, (string) ($visible[$path]['text'] ?? ''), $visible);
            }
        }
        $inputs = [];
        foreach ($htmlPaths as $path) {
            $inputs[] = ['file' => "{$site}/{$path}", 'text' => (string) ($visible[$path]['text'] ?? ''), 'kind' => 'html'];
        }
        foreach (array_keys($visible) as $path) {
            if (preg_match('#^assets/.+\.(css|js)$#i', $path, $extension) === 1) {
                $inputs[] = ['file' => "{$site}/{$path}", 'text' => (string) ($visible[$path]['text'] ?? ''), 'kind' => strtolower($extension[1])];
            }
        }
        foreach (self::externalUrls($inputs, MarkRules::knownHosts(), array_keys($visible)) as $url) {
            if ($url['exact']) {
                self::report('error', $url['file'], $url['line'], "Es una ruta local disfrazada: «{$url['url']}» apunta a un archivo que está en el paquete ({$url['path']}).", "Enlázalo con su ruta relativa dentro del paquete, la de site/{$url['path']}.");
            } elseif ($url['path'] !== '') {
                self::report('aviso', $url['file'], $url['line'], "Quizá una ruta local disfrazada: «{$url['url']}» se llama como un archivo del paquete ({$url['path']}).", "Si es ese archivo, enlázalo con su ruta relativa (site/{$url['path']}); si es otro de fuera, déjalo.");
            } else {
                self::report('aviso', $url['file'], $url['line'], "Una dirección absoluta a un servicio que el proyecto no conoce ({$url['host']}).", 'Si el archivo es tuyo, ponlo en el paquete y enlázalo con su ruta relativa; si es un servicio de fuera, pídele al equipo del proyecto que lo añada a su lista.');
            }
        }
        $pageTexts = [];
        foreach ($htmlPaths as $path) {
            if (!str_contains($path, '/')) {
                $pageTexts["{$site}/{$path}"] = (string) ($visible[$path]['text'] ?? '');
            }
        }
        foreach (self::repeatedBlocks($pageTexts) as $block) {
            $pageList = implode(', ', array_map(fn (string $path): string => substr($path, strlen($site) + 1), $block['pages']));
            self::report('aviso', $block['file'], $block['line'], 'Este bloque aparece igual en ' . count($block['pages']) . " páginas ({$pageList}): parece una parte.", 'Pásalo a site/parts/<nombre>.html y ponlo en cada página con <pcs-part name="<nombre>"></pcs-part>.');
        }
        $problems = self::$found;
        self::$found = [];
        return $problems;
    }

    /**
     * Un nodo del árbol de tree(), como \stdClass: tag, attrs, children, parent, line y, los de texto, text y raw.
     *
     * @param array<string,mixed> $properties
     * @return \stdClass
     */
    private static function node(array $properties): \stdClass
    {
        $node = new \stdClass();
        foreach ($properties as $name => $value) {
            $node->{$name} = $value;
        }
        return $node;
    }

    /**
     * Un nodo de texto de $text, de $from a $to, como hijo de $current (nada si está vacío).
     *
     * @param \stdClass $current
     * @param string $text
     * @param int $from
     * @param int $to
     * @return void
     */
    private static function addText(\stdClass $current, string $text, int $from, int $to): void
    {
        if ($to > $from) {
            $current->children[] = self::node(['tag' => '#text', 'text' => substr($text, $from, $to - $from), 'line' => self::lineOf($text, $from), 'parent' => $current, 'raw' => false]);
        }
    }

    /**
     * El árbol de un HTML con el mismo recorrido que parseHtml() de check.js: cada nodo con tag, attrs, children, parent,
     * line y, los de texto, text y raw.
     *
     * @param string $text
     * @return \stdClass La raíz (#root)
     */
    public static function tree(string $text): \stdClass
    {
        $root = self::node(['tag' => '#root', 'attrs' => [], 'children' => [], 'parent' => null, 'line' => 1]);
        $current = $root;
        $length = strlen($text);
        $position = 0;
        while ($position < $length) {
            $lt = strpos($text, '<', $position);
            if ($lt === false) {
                self::addText($current, $text, $position, $length);
                break;
            }
            if (substr($text, $lt, 4) === '<!--') {
                self::addText($current, $text, $position, $lt);
                $end = strpos($text, '-->', $lt + 4);
                $position = $end === false ? $length : $end + 3;
                continue;
            }
            if (substr($text, $lt, 2) === '<!' || substr($text, $lt, 2) === '<?') {
                self::addText($current, $text, $position, $lt);
                $end = strpos($text, '>', $lt);
                $position = $end === false ? $length : $end + 1;
                continue;
            }
            if (preg_match(self::TAG_PATTERN, $text, $match, 0, $lt) !== 1) {
                self::addText($current, $text, $position, $lt + 1);
                $position = $lt + 1;
                continue;
            }
            self::addText($current, $text, $position, $lt);
            $tag = strtolower($match[2]);
            $position = $lt + strlen($match[0]);
            if ($match[1] === '/') {
                for ($up = $current; $up !== null && $up !== $root; $up = $up->parent) {
                    if ($up->tag === $tag) {
                        $current = $up->parent;
                        break;
                    }
                }
                continue;
            }
            $attrs = [];
            if (preg_match_all(self::ATTR_PATTERN, $match[3], $pairs, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL) !== false) {
                foreach ($pairs as $pair) {
                    $name = strtolower((string) $pair[1]);
                    if (!array_key_exists($name, $attrs)) {
                        $attrs[$name] = self::decodeEntities((string) ($pair[2] ?? $pair[3] ?? $pair[4] ?? ''));
                    }
                }
            }
            $element = self::node(['tag' => $tag, 'attrs' => $attrs, 'children' => [], 'parent' => $current, 'line' => self::lineOf($text, $lt)]);
            $current->children[] = $element;
            if (in_array($tag, self::VOID, true) || (($match[4] ?? '') === '/' && !str_contains($tag, '-'))) {
                continue;
            }
            if (in_array($tag, self::RAW, true)) {
                $endRaw = stripos($text, '</' . $tag, $position);
                $stop = $endRaw === false ? $length : $endRaw;
                $element->children[] = self::node(['tag' => '#text', 'text' => substr($text, $position, $stop - $position), 'line' => self::lineOf($text, $position), 'parent' => $element, 'raw' => true]);
                $closeEnd = $endRaw === false ? false : strpos($text, '>', $endRaw);
                $position = $closeEnd === false ? $length : $closeEnd + 1;
                continue;
            }
            $current = $element;
        }
        return $root;
    }

    /**
     * Los elementos de un árbol, en orden de documento (también los de dentro de <template>).
     *
     * @param \stdClass $node
     * @return \stdClass[]
     */
    private static function elementsOf(\stdClass $node): array
    {
        $found = [];
        foreach ($node->children as $child) {
            if ($child->tag === '#text') {
                continue;
            }
            $found[] = $child;
            array_push($found, ...self::elementsOf($child));
        }
        return $found;
    }

    /**
     * Si el elemento lleva un atributo que maneja el JS del kit (data-pcs-) o del proyecto ($handled).
     *
     * @param \stdClass $node
     * @param string[] $handled
     * @return bool
     */
    private static function isHandled(\stdClass $node, array $handled): bool
    {
        foreach (array_keys($node->attrs) as $name) {
            foreach (array_merge(['data-pcs-'], $handled) as $prefix) {
                if (str_starts_with((string) $name, $prefix)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Lo que finge funcionar (lintFakes de check.js): enlaces sin destino, imágenes sin alt, formularios que no envían,
     * botones y campos que solo son un dibujo, y un elemento interactivo dentro de un enlace. Lo que lleva un atributo que
     * maneja el JS del kit o del proyecto no finge.
     *
     * @param string $file
     * @param \stdClass $tree
     * @param string[] $handled
     * @return void
     */
    private static function fakes(string $file, \stdClass $tree, array $handled): void
    {
        foreach (self::elementsOf($tree) as $node) {
            $classes = preg_split('/\s+/', strtolower((string) ($node->attrs['class'] ?? '')), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
            $handledHere = self::isHandled($node, $handled);
            if ($node->tag === 'a' || $node->tag === 'pcs-link') {
                foreach (self::elementsOf($node) as $inner) {
                    if (in_array($inner->tag, self::INTERACTIVE, true)) {
                        self::report('aviso', $file, $inner->line, "Hay un <{$inner->tag}> dentro de un enlace: un enlace no puede llevar dentro otro elemento que se pulse.", 'Sácalo del enlace, o quita uno de los dos.');
                    }
                }
            }
            if ($node->tag === 'a') {
                $href = $node->attrs['href'] ?? null;
                if ($href === null) {
                    if (!$handledHere && !array_key_exists('id', $node->attrs) && !array_key_exists('name', $node->attrs)) {
                        self::report('aviso', $file, $node->line, 'Un enlace sin href no lleva a ninguna parte.', 'Ponle su destino (otra página, una sección con #id o una dirección), o usa <button> si es una acción.');
                    }
                } elseif (!$handledHere && preg_match('/^(#?|javascript:.*)$/i', (string) preg_replace('/\s+/', '', $href)) === 1) {
                    self::report('aviso', $file, $node->line, 'Un enlace finge: href="' . trim($href) . '" no lleva a ninguna parte.', 'Ponle su destino de verdad (otra página, una sección con #id o una dirección), o usa <button> si es una acción.');
                }
            } elseif ($node->tag === 'img' && !array_key_exists('alt', $node->attrs)) {
                self::report('aviso', $file, $node->line, 'Una imagen sin alt.', 'Ponle un alt que diga qué muestra, o alt="" si es solo adorno.');
            } elseif ($node->tag === 'form') {
                $action = $node->attrs['action'] ?? null;
                $inPcsForm = false;
                for ($up = $node->parent; $up !== null; $up = $up->parent) {
                    $inPcsForm = $inPcsForm || $up->tag === 'pcs-form';
                }
                if (!$inPcsForm && !$handledHere && ($action === null || trim($action) === '' || trim($action) === '#')) {
                    self::report('aviso', $file, $node->line, 'Un formulario que no envía a ninguna parte.', 'Envuélvelo en <pcs-form action="…"> con la acción que te dé el equipo del proyecto.');
                }
            } elseif (($node->tag === 'div' || $node->tag === 'span') && !$handledHere) {
                //Con role="button" y tabindex ya es un botón accesible (los menús de Webflow): no finge.
                $fakeButton = strtolower((string) ($node->attrs['role'] ?? '')) === 'button' ? !array_key_exists('tabindex', $node->attrs) : array_intersect($classes, self::BUTTON_CLASSES) !== [];
                if ($fakeButton) {
                    self::report('aviso', $file, $node->line, "Un <{$node->tag}> finge ser un botón.", 'Usa <button> para una acción o <a> con su destino para ir a otra página.');
                } elseif (array_filter($classes, fn (string $name): bool => preg_match(self::FIELD_CLASS, $name) === 1) !== []) {
                    $real = array_filter(self::elementsOf($node), fn (\stdClass $child): bool => in_array($child->tag, ['input', 'select', 'textarea'], true)) !== [];
                    if (!$real) {
                        self::report('aviso', $file, $node->line, "Un <{$node->tag}> parece un campo y no lo es.", 'Pon dentro un <input>, <select> o <textarea> de verdad (y su <label>).');
                    }
                }
            }
        }
    }

    /**
     * Las referencias de un HTML a archivos del paquete (img, script, source, video, audio: src; link, a: href), como
     * desde site/: las que no existen, y las que existen con otras mayúsculas (error: el servidor distingue).
     *
     * @param string $file
     * @param \stdClass $tree
     * @param array<string,mixed> $visible
     * @param bool $isPart
     * @return void
     */
    private static function references(string $file, \stdClass $tree, array $visible, bool $isPart): void
    {
        foreach (self::elementsOf($tree) as $node) {
            $attribute = self::REFERENCE_ATTRIBUTES[$node->tag] ?? null;
            if ($attribute === null) {
                continue;
            }
            //Los blancos de HTML, como check.js: un NBSP no es un blanco que se quite.
            $value = trim((string) ($node->attrs[$attribute] ?? ''), self::BLANKS);
            if (PublicSite::servedPath($value, self::$served) !== null) {
                continue;
            }
            $target = self::localTarget('', $value);
            //Un <a> a otra página lo comprueban el compilador y check.js con su propio mensaje.
            if ($target === null || ($node->tag === 'a' && preg_match('/\.html?$/i', $target) === 1 && !str_contains($target, '/'))) {
                continue;
            }
            self::reportReference($file, $node->line, $value, $target, $visible, $isPart ? self::PART_PATH_NOTE : '', $node->tag);
        }
    }

    /**
     * Las url() de una hoja de estilos del paquete, relativas a su carpeta.
     *
     * @param string $path Relativa a site/
     * @param string $text
     * @param array<string,mixed> $visible
     * @return void
     */
    private static function cssReferences(string $path, string $text, array $visible): void
    {
        $clean = self::withoutComments($text, 'css');
        if (preg_match_all('/url\([\t\n\f\r ]*([\'"]?)([^\'")]*)\1[\t\n\f\r ]*\)/i', $clean, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE) === false) {
            return;
        }
        $directory = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/') + 1) : '';
        foreach ($all as $match) {
            $value = trim((string) $match[2][0], self::BLANKS);
            $target = self::localTarget($directory, $value);
            //Una hoja de assets/ se copia sin reescribir y su url() relativa sale de statics/<sitio>/: no llega a lo servido.
            $served = $target !== null ? PublicSite::servedPath($target, self::$served) : null;
            if ($served !== null) {
                self::report('error', DesignerKit::SITE_DIRECTORY . "/{$path}", self::lineOf($clean, (int) $match[0][1]), "«{$value}» es un archivo que sirve el proyecto, y una hoja de estilos de assets/ se copia tal cual: desde ahí no llega.", 'Pon esa url() en un style= o en un <style> de la página, que el sitio sí reescribe.');
            } elseif ($target !== null) {
                self::reportReference(DesignerKit::SITE_DIRECTORY . "/{$path}", self::lineOf($clean, (int) $match[0][1]), $value, $target, $visible, '', '');
            }
        }
    }

    /**
     * La ruta dentro de site/ de una referencia local, o null si no es un archivo del paquete que haya que mirar
     * (vacía, con esquema, //, #, ?, {{campo}}, o dentro de site/.pcs/). Como resolve() de check.js: «/x» es site/x.
     *
     * @param string $base Carpeta relativa a site/, con barra final, o vacía
     * @param string $value
     * @return string|null
     */
    private static function localTarget(string $base, string $value): ?string
    {
        //Con un {{campo}} en cualquier sitio no se sabe qué archivo será: no se comprueba.
        if ($value === '' || preg_match('/^([a-z][a-z0-9+.-]*:|\/\/|#|\?)/i', $value) === 1 || str_contains($value, '{{')) {
            return null;
        }
        $clean = explode('?', explode('#', $value)[0])[0];
        if ($clean === '') {
            return null;
        }
        $out = [];
        foreach (explode('/', $base . $clean) as $segment) {
            if ($segment === '..') {
                array_pop($out);
            } elseif ($segment !== '.' && $segment !== '') {
                $out[] = $segment;
            }
        }
        $target = rawurldecode(implode('/', $out));
        return str_starts_with($target, DesignerKit::READER_DIRECTORY . '/') ? null : $target;
    }

    /**
     * El error de una referencia a la raíz del paquete, que no existe, o que existe con otras mayúsculas.
     *
     * @param string $file
     * @param int $line
     * @param string $value
     * @param string $target
     * @param array<string,mixed> $visible
     * @param string $note
     * @param string $tag La etiqueta de la referencia; vacía, un url() de CSS
     * @return void
     */
    private static function reportReference(string $file, int $line, string $value, string $target, array $visible, string $note, string $tag): void
    {
        //La raíz del paquete («/», «./»): no es un archivo y en la vista previa no lleva a la portada; el mismo texto que
        //check.js. $tag vacío es un url() de CSS.
        if ($target === '') {
            if ($tag === 'a') {
                self::report('error', $file, $line, "El enlace «{$value}» no lleva a la portada del paquete.", 'Cámbialo por <pcs-link page="index">…</pcs-link>: el sitio sirve la portada en su dirección.');
            } else {
                self::report('error', $file, $line, "«{$value}» apunta a la raíz del sitio, no a un archivo del paquete.", 'Escribe la ruta del archivo dentro de site/ (por ejemplo, assets/…).');
            }
            return;
        }
        if (array_key_exists($target, $visible)) {
            return;
        }
        foreach (array_keys($visible) as $candidate) {
            //mb_strtolower, como toLowerCase() de check.js: también las mayúsculas que no son ASCII.
            if (mb_strtolower((string) $candidate) === mb_strtolower($target)) {
                self::report('error', $file, $line, "El archivo «{$value}» no existe con esas mayúsculas: se llama «{$candidate}».", 'Escribe el nombre tal cual: en el servidor una mayúscula cambia el archivo.');
                return;
            }
        }
        self::report('error', $file, $line, "El archivo «{$value}» no existe{$note}.", 'Corrige la ruta o copia el archivo a site/assets/.');
    }

    /**
     * Las URL absolutas (http, https o //) a un host fuera de la lista, con su línea; path, el archivo del paquete que se
     * llama como su último segmento, y exact si además coincide el final de su ruta (desde site/ o site/assets/): la ruta
     * local disfrazada. En la navegación (<a>, <link> que no carga nada), solo la disfrazada.
     *
     * @param array<int,array{file:string,text:string,kind:string}> $inputs kind «html», «css» o «js»
     * @param string[] $knownHosts
     * @param string[] $packagePaths Las rutas de los archivos del paquete dentro de site/, ordenadas
     * @return array<int,array{file:string,line:int,url:string,host:string,path:string,exact:bool}>
     */
    public static function externalUrls(array $inputs, array $knownHosts, array $packagePaths): array
    {
        $found = [];
        $consider = function (string $file, int $line, string $value, bool $navigation) use (&$found, $knownHosts, $packagePaths): void {
            $url = trim($value, self::BLANKS);
            if (preg_match('/^(?:https?:)?\/\/([^\/?#]*)([^?#]*)/i', $url, $match) !== 1) {
                return;
            }
            $host = strtolower((string) preg_replace('/:\d*$/', '', (string) preg_replace('/^.*@/', '', $match[1])));
            if ($host === '' || in_array($host, self::NAMESPACE_HOSTS, true) || in_array($host, $knownHosts, true)) {
                return;
            }
            $urlPath = $match[2];
            $segments = explode('/', $urlPath);
            $last = (string) end($segments);
            $path = '';
            $exact = false;
            if ($last !== '') {
                foreach ($packagePaths as $candidate) {
                    $tails = str_starts_with($candidate, 'assets/') ? [$candidate, substr($candidate, 7)] : [$candidate];
                    $isExact = false;
                    //Exacta solo si coincide al menos una carpeta: «…/style.css» de otro dominio es solo el nombre.
                    foreach ($tails as $tail) {
                        $isExact = $isExact || (str_contains($tail, '/') && str_ends_with($urlPath, '/' . $tail));
                    }
                    if ($isExact && !$exact) {
                        $path = $candidate;
                        $exact = true;
                    } elseif (!$exact && $path === '' && basename($candidate) === $last) {
                        $path = $candidate;
                    }
                }
            }
            if ($path !== '' || !$navigation) {
                $found[] = ['file' => $file, 'line' => $line, 'url' => $url, 'host' => $host, 'path' => $path, 'exact' => $exact];
            }
        };
        foreach ($inputs as $input) {
            $text = $input['text'];
            if ($input['kind'] !== 'html') {
                $clean = self::withoutComments($text, $input['kind']);
                foreach (self::matches(self::TEXT_URL, $clean) as [$offset, $url]) {
                    $consider($input['file'], self::lineOf($clean, $offset), $url, false);
                }
                continue;
            }
            foreach (self::elements($text) as $node) {
                if ($node['tag'] === '#raw') {
                    $clean = self::withoutComments($node['text'], $node['attrs']['kind'] ?? 'js');
                    foreach (self::matches(self::TEXT_URL, $clean) as [$offset, $url]) {
                        $consider($input['file'], $node['line'] + self::lineOf($clean, $offset) - 1, $url, false);
                    }
                    continue;
                }
                $rels = explode(' ', strtolower((string) preg_replace('/\s+/', ' ', $node['attrs']['rel'] ?? '')));
                $navigation = $node['tag'] === 'a' || ($node['tag'] === 'link' && array_intersect($rels, self::RESOURCE_RELS) === []);
                foreach (self::URL_ATTRIBUTES as $name) {
                    if (!array_key_exists($name, $node['attrs'])) {
                        continue;
                    }
                    $values = $name === 'srcset' || $name === 'data-srcset'
                        ? array_map(fn (string $candidate): string => (string) (preg_split('/[\t\n\f\r ]+/', ltrim($candidate, self::BLANKS)) ?: [''])[0], explode(',', $node['attrs'][$name]))
                        : [$node['attrs'][$name]];
                    foreach ($values as $value) {
                        $consider($input['file'], $node['line'], $value, $navigation && $name === 'href');
                    }
                }
                if (array_key_exists('style', $node['attrs'])) {
                    foreach (self::matches(self::STYLE_URL, $node['attrs']['style']) as [, $url]) {
                        $consider($input['file'], $node['line'], $url, false);
                    }
                }
            }
        }
        return $found;
    }

    /**
     * Los elementos de 300 o más caracteres (sin espacios) idénticos en 3 o más páginas, fuera de <pcs-part>: cada bloque
     * una vez, el más externo, en la primera página (por nombre) donde lo es.
     *
     * @param array<string,string> $pages Ruta (site/x.html) => texto
     * @return array<int,array{file:string,line:int,pages:string[]}>
     */
    public static function repeatedBlocks(array $pages): array
    {
        ksort($pages, \SORT_STRING);
        //Por página, arrays paralelos por elemento: etiqueta, padre, línea y su marcado sin espacios (o null).
        $perPage = [];
        $pagesOf = [];
        foreach ($pages as $file => $text) {
            $file = (string) $file;
            /** @var string[] $tags */
            $tags = [];
            /** @var int[] $starts */
            $starts = [];
            /** @var int[] $ends */
            $ends = [];
            /** @var array<int,int|null> $parents */
            $parents = [];
            /** @var int[] $stack */
            $stack = [];
            $position = 0;
            $length = strlen($text);
            while ($position < $length) {
                $lt = strpos($text, '<', $position);
                if ($lt === false) {
                    break;
                }
                if (substr($text, $lt, 4) === '<!--') {
                    $end = strpos($text, '-->', $lt + 4);
                    $position = $end === false ? $length : $end + 3;
                    continue;
                }
                if (substr($text, $lt, 2) === '<!' || substr($text, $lt, 2) === '<?') {
                    $end = strpos($text, '>', $lt);
                    $position = $end === false ? $length : $end + 1;
                    continue;
                }
                if (preg_match(self::TAG_PATTERN, $text, $match, 0, $lt) !== 1) {
                    $position = $lt + 1;
                    continue;
                }
                $tag = strtolower($match[2]);
                $position = $lt + strlen($match[0]);
                if ($match[1] === '/') {
                    for ($index = count($stack) - 1; $index >= 0; $index--) {
                        if ($tags[$stack[$index]] === $tag) {
                            $ends[$stack[$index]] = $position;
                            array_splice($stack, $index);
                            break;
                        }
                    }
                    continue;
                }
                if (in_array($tag, self::VOID, true) || (($match[4] ?? '') === '/' && !str_contains($tag, '-'))) {
                    continue;
                }
                $id = count($tags);
                $tags[$id] = $tag;
                $starts[$id] = $lt;
                $ends[$id] = -1;
                $parents[$id] = $stack === [] ? null : $stack[count($stack) - 1];
                if (in_array($tag, self::RAW, true)) {
                    $endRaw = stripos($text, '</' . $tag, $position);
                    $closeEnd = $endRaw === false ? false : strpos($text, '>', $endRaw);
                    $ends[$id] = $closeEnd === false ? -1 : $closeEnd + 1;
                    $position = $closeEnd === false ? $length : $closeEnd + 1;
                    continue;
                }
                $stack[] = $id;
            }
            /** @var array<int,string|null> $norms */
            $norms = [];
            /** @var int[] $lines */
            $lines = [];
            foreach ($tags as $id => $tag) {
                $inPart = false;
                for ($up = $id; $up !== null; $up = $parents[$up]) {
                    $inPart = $inPart || $tags[$up] === 'pcs-part';
                }
                $norm = $ends[$id] === -1 || $inPart || in_array($tag, ['html', 'head', 'body'], true)
                    ? null : (string) preg_replace('/[\t\n\f\r ]+/', '', substr($text, $starts[$id], $ends[$id] - $starts[$id]));
                if ($norm !== null && mb_strlen($norm) >= self::BLOCK_MINIMUM) {
                    $pagesOf[$norm] ??= [];
                    if (!in_array($file, $pagesOf[$norm], true)) {
                        $pagesOf[$norm][] = $file;
                    }
                } else {
                    $norm = null;
                }
                $norms[$id] = $norm;
                $lines[$id] = self::lineOf($text, $starts[$id]);
            }
            $perPage[$file] = ['parents' => $parents, 'norms' => $norms, 'lines' => $lines];
        }
        $found = [];
        $reported = [];
        $qualifies = fn (?string $norm): bool => $norm !== null && count($pagesOf[$norm] ?? []) >= self::BLOCK_PAGES;
        foreach ($perPage as $file => $page) {
            foreach ($page['norms'] as $id => $norm) {
                if ($norm === null || !$qualifies($norm) || isset($reported[$norm])) {
                    continue;
                }
                for ($up = $page['parents'][$id]; $up !== null; $up = $page['parents'][$up]) {
                    if ($qualifies($page['norms'][$up])) {
                        continue 2;
                    }
                }
                $reported[$norm] = true;
                $found[] = ['file' => (string) $file, 'line' => $page['lines'][$id], 'pages' => $pagesOf[$norm] ?? []];
            }
        }
        return $found;
    }

    /**
     * Los elementos de un HTML con sus atributos y su línea, y el texto de cada <script> sin src: el recorrido de
     * parseHtml() de check.js, aplanado (el texto de <style> y de un <script> de JavaScript, como «#raw»).
     *
     * @param string $text
     * @return array<int,array{tag:string,attrs:array<string,string>,line:int,text:string}>
     */
    private static function elements(string $text): array
    {
        $nodes = [];
        $position = 0;
        $length = strlen($text);
        while ($position < $length) {
            $lt = strpos($text, '<', $position);
            if ($lt === false) {
                break;
            }
            if (substr($text, $lt, 4) === '<!--') {
                $end = strpos($text, '-->', $lt + 4);
                $position = $end === false ? $length : $end + 3;
                continue;
            }
            if (substr($text, $lt, 2) === '<!' || substr($text, $lt, 2) === '<?') {
                $end = strpos($text, '>', $lt);
                $position = $end === false ? $length : $end + 1;
                continue;
            }
            if (preg_match(self::TAG_PATTERN, $text, $match, 0, $lt) !== 1) {
                $position = $lt + 1;
                continue;
            }
            $position = $lt + strlen($match[0]);
            if ($match[1] === '/') {
                continue;
            }
            $tag = strtolower($match[2]);
            $attrs = [];
            $pairs = [];
            if (preg_match_all(self::ATTR_PATTERN, $match[3], $pairs, \PREG_SET_ORDER) === false) {
                $pairs = [];
            }
            foreach ($pairs as $pair) {
                $name = strtolower($pair[1]);
                if (!array_key_exists($name, $attrs)) {
                    $value = ($pair[2] ?? '') !== '' ? $pair[2] : (($pair[3] ?? '') !== '' ? $pair[3] : ($pair[4] ?? ''));
                    $attrs[$name] = self::decodeEntities($value);
                }
            }
            $line = self::lineOf($text, $lt);
            $nodes[] = ['tag' => $tag, 'attrs' => $attrs, 'line' => $line, 'text' => ''];
            if (in_array($tag, self::VOID, true) || (($match[4] ?? '') === '/' && !str_contains($tag, '-'))) {
                continue;
            }
            if (in_array($tag, self::RAW, true)) {
                $endRaw = stripos($text, '</' . $tag, $position);
                $stop = $endRaw === false ? $length : $endRaw;
                //El texto de un <style> y el de un <script> de JavaScript sin src (no el de un JSON-LD, con URL del propio sitio).
                if ($tag === 'style' || ($tag === 'script' && !array_key_exists('src', $attrs) && in_array(strtolower(trim($attrs['type'] ?? '')), self::SCRIPT_TYPES, true))) {
                    $nodes[] = ['tag' => '#raw', 'attrs' => ['kind' => $tag === 'style' ? 'css' : 'js'], 'line' => self::lineOf($text, $position), 'text' => substr($text, $position, $stop - $position)];
                }
                $closeEnd = $endRaw === false ? false : strpos($text, '>', $endRaw);
                $position = $closeEnd === false ? $length : $closeEnd + 1;
            }
        }
        return $nodes;
    }

    /**
     * Los comentarios en blanco, con sus saltos (las líneas no se mueven): /* *\/ en CSS; en JS, además // fuera de cadenas
     * y de expresiones regulares (una / tras ( , = : [ ! & | ? { } ; o al empezar). Límite: no es un analizador de JS.
     *
     * @param string $text
     * @param string $kind «css» o «js»
     * @return string
     */
    public static function withoutComments(string $text, string $kind): string
    {
        $out = '';
        $quote = '';
        $previous = '';
        $length = strlen($text);
        $blank = fn (string $piece): string => (string) preg_replace('/[^\n]/', ' ', $piece);
        for ($i = 0; $i < $length; $i++) {
            $ch = $text[$i];
            if ($quote !== '') {
                $out .= $ch;
                if ($ch === '\\') {
                    $out .= $i + 1 < $length ? $text[++$i] : '';
                } elseif ($ch === $quote) {
                    $quote = '';
                }
            } elseif ($ch === '"' || $ch === "'" || ($kind === 'js' && $ch === '`')) {
                $quote = $ch;
                $out .= $ch;
            } elseif ($kind === 'js' && $ch === '/' && ($text[$i + 1] ?? '') !== '/' && ($text[$i + 1] ?? '') !== '*' && str_contains('(,=:[!&|?{};', $previous === '' ? '(' : $previous)) {
                $inClass = false;
                $out .= $ch;
                for ($i++; $i < $length && $text[$i] !== "\n"; $i++) {
                    $out .= $text[$i];
                    if ($text[$i] === '\\') {
                        $out .= $i + 1 < $length ? $text[++$i] : '';
                    } elseif ($text[$i] === '[') {
                        $inClass = true;
                    } elseif ($text[$i] === ']') {
                        $inClass = false;
                    } elseif ($text[$i] === '/' && !$inClass) {
                        break;
                    }
                }
                $previous = '/';
                continue;
            } elseif ($ch === '/' && ($text[$i + 1] ?? '') === '*') {
                $close = strpos($text, '*/', $i + 2);
                $stop = $close === false ? $length : $close + 2;
                $out .= $blank(substr($text, $i, $stop - $i));
                $i = $stop - 1;
            } elseif ($kind === 'js' && $ch === '/' && ($text[$i + 1] ?? '') === '/') {
                $newline = strpos($text, "\n", $i);
                $end = $newline === false ? $length : $newline;
                $out .= $blank(substr($text, $i, $end - $i));
                $i = $end - 1;
            } else {
                $out .= $ch;
            }
            if (!str_contains(self::BLANKS, $ch)) {
                $previous = $ch;
            }
        }
        return $out;
    }

    /**
     * @param string $value
     * @return string
     */
    private static function decodeEntities(string $value): string
    {
        return strtr($value, ['&amp;' => '&', '&lt;' => '<', '&gt;' => '>', '&quot;' => '"', '&#39;' => "'", '&apos;' => "'"]);
    }

    /**
     * La línea (desde 1) de un desplazamiento en bytes.
     *
     * @param string $text
     * @param int $offset
     * @return int
     */
    private static function lineOf(string $text, int $offset): int
    {
        return substr_count(substr($text, 0, $offset), "\n") + 1;
    }

    /**
     * Las coincidencias del primer grupo, con su desplazamiento.
     *
     * @param string $pattern
     * @param string $text
     * @return array<int,array{0:int,1:string}>
     */
    private static function matches(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        return array_map(fn (array $match): array => [(int) $match[0][1], (string) $match[1][0]], $all);
    }
}
