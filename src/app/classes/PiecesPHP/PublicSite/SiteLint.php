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
    const ANY_CSS_URL = '/url\([\t\n\f\r ]*[\'"]?([^\'")]+)/i';
    const TAG_PATTERN = '/<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*+)\s*(\/?)>/A';
    /** El comienzo de una etiqueta y un atributo suyo, uno a uno: para tagAt(). */
    const TAG_NAME_PATTERN = '/<\/?[a-zA-Z][a-zA-Z0-9:-]*/A';
    const TAG_ATTRIBUTE_PATTERN = '/\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/A';

    /** Un url() entre comillas (grupo 2) o sin ellas (grupo 3); sin ninguno, uno sin cerrar: se consume para no releerlo, hasta el siguiente que abre comillas. */
    const CSS_URL_PATTERN = '/url\([\t\n\f\r ]*(?:([\'"])([^\'")]*)\1[\t\n\f\r ]*\)|([^\'")]*+)\)|(?:(?!url\([\t\n\f\r ]*[\'"])[^\'")])*+)/i';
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

    /** Los demás atributos donde un archivo de site/pages/ no se serviría. */
    const PAGES_FILE_ATTRIBUTES = ['poster', 'data-src', 'srcset', 'data-srcset'];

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
     * Las rutas del sitio en minúsculas, cada una con la primera que se escribe así.
     *
     * @var array<string,string>
     */
    private static $lowerPaths = [];

    /**
     * MarkRules::attributeMarks(), leído una vez por sitio.
     *
     * @var array<string,array{mark:string,on:string[]|null,value:string,keep:bool,others:array<string,string>}>
     */
    private static $attributeMarks = [];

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
        self::$lowerPaths = [];
        foreach (array_keys($visible) as $path) {
            //mb_strtolower, como toLowerCase() de check.js: también las mayúsculas que no son ASCII.
            self::$lowerPaths[mb_strtolower((string) $path)] ??= (string) $path;
        }
        $site = DesignerKit::SITE_DIRECTORY;
        $rules = MarkRules::rules();
        self::$attributeMarks = MarkRules::attributeMarks();
        $knownAttributes = MarkRules::knownAttributes();
        $limit = (int) ($rules['imageWarningBytes'] ?? 0);
        foreach ($visible as $path => $file) {
            $forbidden = MarkRules::forbiddenFileProblem((string) $path, $rules);
            if ($forbidden !== null) {
                self::report('error', "{$site}/{$path}", 0, $forbidden['message'], $forbidden['fix']);
            }
            if ($limit > 0 && preg_match(self::IMAGE_PATTERN, $path) === 1 && $file['size'] > $limit) {
                self::report('aviso', "{$site}/{$path}", 0, 'Esta imagen pesa ' . (int) round($file['size'] / 1024) . ' KB (más de ' . (int) round($limit / 1024) . ' KB): tarda en cargar.', 'Guárdala más ligera (WebP, a la medida en que se ve) antes de devolver el paquete.');
            }
        }
        $htmlPaths = array_values(array_filter(array_keys($visible), fn (string $path): bool => preg_match('#^([^/]+|parts/[^/]+|pages/[^/]+/.+)\.html$#i', $path) === 1));
        $views = [];
        foreach ($htmlPaths as $path) {
            $tree = self::tree((string) ($visible[$path]['text'] ?? ''));
            $nodes = self::elementsOf($tree);
            self::references("{$site}/{$path}", $nodes, $visible, str_starts_with($path, 'parts/'), $handled);
            self::fakes("{$site}/{$path}", $nodes, $handled);
            self::uselessAttributes("{$site}/{$path}", $nodes, $knownAttributes, $handled);
            self::uselessInitial("{$site}/{$path}", $nodes);
            self::nestedForms("{$site}/{$path}", $nodes);
            $views[$path] = self::searchesOf($nodes, (string) ($visible[$path]['text'] ?? ''));
            self::dismantle($tree, $nodes);
        }
        self::listsWithoutText($views);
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
        foreach (self::externalUrls($inputs, MarkRules::knownHosts(), array_keys($visible), self::$attributeMarks) as $url) {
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
            if (!str_starts_with($path, 'parts/')) {
                $pageTexts["{$site}/{$path}"] = (string) ($visible[$path]['text'] ?? '');
            }
        }
        foreach (self::repeatedBlocks($pageTexts) as $block) {
            $pageList = implode(', ', array_map(fn (string $path): string => substr($path, strlen($site) + 1), $block['pages']));
            self::report('aviso', $block['file'], $block['line'], 'Este bloque aparece igual en ' . count($block['pages']) . " páginas ({$pageList}): parece una parte.", 'Pásalo a site/parts/<nombre>.html y ponlo en cada página con <pcs-part name="<nombre>"></pcs-part>.');
        }
        $problems = self::$found;
        self::$found = [];
        self::$lowerPaths = [];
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
     * @param array{int,int} $cursor El de lineAt()
     * @return void
     */
    private static function addText(\stdClass $current, string $text, int $from, int $to, array &$cursor): void
    {
        if ($to > $from) {
            $current->children[] = self::node(['tag' => '#text', 'text' => substr($text, $from, $to - $from), 'line' => self::lineAt($text, $from, $cursor), 'parent' => $current, 'raw' => false]);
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
        $cursor = [0, 1];
        $dead = [];
        //Cuántas hay abiertas de cada etiqueta: un cierre sin pareja no sube hasta la raíz.
        $open = [];
        while ($position < $length) {
            $lt = strpos($text, '<', $position);
            if ($lt === false) {
                self::addText($current, $text, $position, $length, $cursor);
                break;
            }
            if (substr($text, $lt, 4) === '<!--') {
                self::addText($current, $text, $position, $lt, $cursor);
                $end = strpos($text, '-->', $lt + 4);
                if (!isset($current->comment) && str_contains(substr($text, $lt, ($end === false ? $length : $end) - $lt), '{{')) {
                    $current->comment = self::lineAt($text, $lt, $cursor);
                }
                $position = $end === false ? $length : $end + 3;
                continue;
            }
            if (substr($text, $lt, 2) === '<!' || substr($text, $lt, 2) === '<?') {
                self::addText($current, $text, $position, $lt, $cursor);
                $end = strpos($text, '>', $lt);
                if (!isset($current->comment) && str_contains(substr($text, $lt, ($end === false ? $length : $end) - $lt), '{{')) {
                    $current->comment = self::lineAt($text, $lt, $cursor);
                }
                $position = $end === false ? $length : $end + 1;
                continue;
            }
            $match = self::tagAt($text, $lt, $dead);
            if ($match === null) {
                self::addText($current, $text, $position, $lt + 1, $cursor);
                $position = $lt + 1;
                continue;
            }
            self::addText($current, $text, $position, $lt, $cursor);
            $tag = strtolower($match[2]);
            $position = $lt + strlen($match[0]);
            if ($match[1] === '/') {
                if (($open[$tag] ?? 0) > 0) {
                    do {
                        $closed = $current->tag;
                        $open[$closed]--;
                        $current = $current->parent;
                    } while ($closed !== $tag);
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
            $element = self::node(['tag' => $tag, 'attrs' => $attrs, 'children' => [], 'parent' => $current, 'line' => self::lineAt($text, $lt, $cursor)]);
            $current->children[] = $element;
            if (in_array($tag, self::VOID, true) || (($match[4] ?? '') === '/' && !str_contains($tag, '-'))) {
                continue;
            }
            if (in_array($tag, self::RAW, true)) {
                $endRaw = self::closingAt($text, $tag, $position);
                $stop = $endRaw === false ? $length : $endRaw;
                $element->children[] = self::node(['tag' => '#text', 'text' => substr($text, $position, $stop - $position), 'line' => self::lineAt($text, $position, $cursor), 'parent' => $element, 'raw' => true]);
                $closeEnd = $endRaw === false ? false : strpos($text, '>', $endRaw);
                $position = $closeEnd === false ? $length : $closeEnd + 1;
                continue;
            }
            $current = $element;
            $open[$tag] = ($open[$tag] ?? 0) + 1;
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
        //Con una pila y no con llamadas: el diseñador decide lo hondo que es el árbol.
        $pending = [$node];
        while ($pending !== []) {
            $current = array_pop($pending);
            if ($current !== $node) {
                $found[] = $current;
            }
            for ($index = count($current->children) - 1; $index >= 0; $index--) {
                if ($current->children[$index]->tag !== '#text') {
                    $pending[] = $current->children[$index];
                }
            }
        }
        return $found;
    }

    /**
     * Dónde está, en el texto, cada cosa de las <template> de un HTML: para que el compilador diga la línea que ve el diseñador.
     * `top`, las de fuera, en orden; de cada una, sus elementos en orden (sin los de una <template> de dentro, que es otro molde),
     * la línea de cada {{campo}} suyo la primera vez que sale y la del primer comentario que lleva uno. Lo de dentro no se suma a lo
     * de fuera: con muchas anidadas crecería con el cuadrado.
     *
     * @param string $html
     * @return array{top:list<int>,molds:array<int,array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}>}
     */
    public static function molds(string $html): array
    {
        $tree = self::tree($html);
        $top = [];
        $elements = [];
        $fields = [];
        $comments = [];
        //[nodo, el molde en el que está]: con una pila y no con llamadas, que el diseñador decide lo hondo que es.
        $pending = [[$tree, null]];
        while ($pending !== []) {
            [$node, $mold] = array_pop($pending);
            $line = (int) $node->line;
            $tag = (string) $node->tag;
            if ($tag === '#text') {
                if ($mold !== null) {
                    $fields[$mold] += self::fieldLines((string) $node->text, $line, true);
                }
                continue;
            }
            $inside = $mold;
            if ($tag === 'template') {
                $inside = count($elements);
                $elements[$inside] = [];
                $fields[$inside] = [];
                $comments[$inside] = null;
                if ($mold === null) {
                    $top[] = $inside;
                }
            }
            if ($mold !== null) {
                $elements[$mold][] = ['tag' => $tag, 'line' => $line, 'mold' => $inside !== $mold ? $inside : null];
                $fields[$mold] += self::fieldLines(implode(' ', $node->attrs), $line, false);
            }
            if (isset($node->comment) && $inside !== null) {
                $comments[$inside] ??= (int) $node->comment;
            }
            for ($index = count($node->children) - 1; $index >= 0; $index--) {
                $pending[] = [$node->children[$index], $inside];
            }
        }
        self::dismantle($tree, self::elementsOf($tree));
        $molds = [];
        foreach ($elements as $index => $inMold) {
            $molds[$index] = ['elements' => $inMold, 'fields' => $fields[$index] ?? [], 'comment' => $comments[$index] ?? null];
        }
        return ['top' => $top, 'molds' => $molds];
    }

    /**
     * La línea de cada {{campo}} de un texto, la primera vez que sale.
     *
     * @param string $text
     * @param int $line La línea donde empieza el texto
     * @param bool $isText Si no, es de un atributo: todos son de la línea de su etiqueta
     * @return array<string,int>
     */
    private static function fieldLines(string $text, int $line, bool $isText): array
    {
        if (!str_contains($text, '{{') || !is_int(preg_match_all('/\{\{\s*+@?([^}\s]*+)\s*+\}\}/', $text, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE))) {
            return [];
        }
        $fields = [];
        $at = 0;
        foreach ($matches as $match) {
            if ($isText) {
                //Desde el campo anterior y no desde el principio: con miles en un texto, contaría lo mismo miles de veces.
                $line += substr_count($text, "\n", $at, $match[0][1] - $at);
                $at = $match[0][1];
            }
            $fields[$match[1][0]] ??= $line;
        }
        return $fields;
    }

    /**
     * Suelta un árbol que ya no se usa. Sus nodos se apuntan entre sí (parent): sin esto, la memoria de cada página seguiría
     * ocupada con la siguiente, y soltar la raíz destruiría en cadena un anidado tan hondo como se quiera.
     *
     * @param \stdClass $tree
     * @param \stdClass[] $nodes elementsOf() de ese árbol
     * @return void
     */
    private static function dismantle(\stdClass $tree, array $nodes): void
    {
        $tree->children = [];
        foreach ($nodes as $node) {
            $node->children = [];
            $node->parent = null;
        }
    }

    /**
     * Si es un <form data-pcs-form>.
     *
     * @param \stdClass $node
     * @return bool
     */
    private static function isAttributeForm(\stdClass $node): bool
    {
        return $node->tag === 'form' && isset(self::$attributeMarks['data-pcs-form']) && array_key_exists('data-pcs-form', $node->attrs);
    }

    /**
     * Una <template data-pcs-initial> en la lista de un recurso que da filas sin buscar: no se pintaría nunca.
     *
     * @param string $file
     * @param \stdClass[] $nodes elementsOf() de la página
     * @return void
     */
    private static function uselessInitial(string $file, array $nodes): void
    {
        $initial = MarkRules::listRules()['initial'];
        foreach ($nodes as $node) {
            $resource = $node->tag === 'template' && array_key_exists($initial, $node->attrs) ? ($node->parent->attrs[MarkRules::LIST_ATTRIBUTE] ?? null) : null;
            $contract = $resource !== null ? ResourceRegistry::get($resource) : null;
            if ($contract !== null && !$contract->requiresText()) {
                self::report('aviso', $file, $node->line, "La lista de «{$resource}» lleva una <template {$initial}>, pero «{$resource}» da resultados sin buscar nada: no se verá nunca.", 'Quítala: es para las listas que no enseñan nada hasta que se escribe algo.');
            }
        }
    }

    /**
     * Lo que hace falta de una página o de una parte para saber si a sus listas les puede llegar un texto (listsWithoutText()):
     * las que lo necesitan y no llevan data-pcs-url (en <pcs-list> no cuenta), a qué listas buscan sus campos, sus partes y si puede
     * llevar algo que aquí no se ve.
     *
     * @param \stdClass[] $nodes elementsOf(), en orden: el de fuera va antes
     * @param string $html
     * @return array{lists:array<int,array{line:int,resource:string,id:string,isMark:bool}>,searches:string[],parts:string[],isUnknown:bool}
     */
    private static function searchesOf(array $nodes, string $html): array
    {
        $rules = MarkRules::listRules();
        $kit = array_keys(MarkRules::kitRules()['marks']);
        $view = ['lists' => [], 'searches' => [], 'parts' => [], 'isUnknown' => MarkRules::isWideEncoded($html)];
        $inTemplate = [];
        foreach ($nodes as $node) {
            $isInside = $node->parent->tag === 'template' || isset($inTemplate[spl_object_id($node->parent)]);
            if ($isInside) {
                $inTemplate[spl_object_id($node)] = true;
            }
            if ($node->tag === 'pcs-part') {
                $view['parts'][] = trim((string) ($node->attrs['name'] ?? ''));
            }
            //Una marca del proyecto puede pintar el campo.
            $marks = array_column(array_intersect_key(self::$attributeMarks, $node->attrs), 'mark');
            if (array_diff(str_starts_with($node->tag, 'pcs-') ? [$node->tag, ...$marks] : $marks, $kit) !== []) {
                $view['isUnknown'] = true;
            }
            if (array_key_exists($rules['search'], $node->attrs)) {
                $view['searches'][] = trim((string) $node->attrs[$rules['search']]);
            }
            $isMark = $node->tag === 'pcs-list';
            $resource = (string) ($node->attrs[$isMark ? 'resource' : MarkRules::LIST_ATTRIBUTE] ?? '');
            if ($resource !== '' && !$isInside && ($isMark || !array_key_exists($rules['url'], $node->attrs)) && ResourceRegistry::get($resource)?->requiresText() === true) {
                $view['lists'][] = ['line' => (int) $node->line, 'resource' => $resource, 'id' => trim((string) ($node->attrs['id'] ?? '')), 'isMark' => $isMark];
            }
        }
        return $view;
    }

    /**
     * Las listas que se quedarían siempre como antes de buscar: en ninguna página que las lleva hay un data-pcs-search que apunte
     * a ellas, tampoco en sus partes. Si algo de esas páginas no se puede ver, o la parte no se usa, no se dice nada; de una
     * <pcs-list>, siempre: esa forma no admite buscador ni data-pcs-url.
     *
     * @param array<string,array{lists:array<int,array{line:int,resource:string,id:string,isMark:bool}>,searches:string[],parts:string[],isUnknown:bool}> $views Por su ruta en site/
     * @return void
     */
    private static function listsWithoutText(array $views): void
    {
        $lists = array_filter(array_column(array_map(fn (string $path, array $view): array => [$path, $view['lists']], array_keys($views), $views), 1, 0));
        if ($lists === []) {
            return;
        }
        $directory = PublicSite::PARTS_DIRECTORY . '/';
        $reached = [];
        foreach (array_filter(array_keys($views), fn (string $path): bool => !str_starts_with($path, $directory)) as $page) {
            $paths = [$page];
            for ($position = 0; $position < count($paths); $position++) {
                $parts = array_map(fn (string $name): string => "{$directory}{$name}.html", array_unique($views[$paths[$position]]['parts'] ?? []));
                $paths = array_merge($paths, array_values(array_diff($parts, $paths)));
            }
            $reached[] = $paths;
        }
        foreach ($lists as $path => $own) {
            $around = array_unique(array_merge([], ...array_filter($reached, fn (array $paths): bool => in_array($path, $paths, true))));
            foreach ($own as $list) {
                $mayHaveText = !$list['isMark'] && ($around === [] || array_filter($around, fn (string $one): bool => ($views[$one]['isUnknown'] ?? true) || ($list['id'] !== '' && in_array($list['id'], $views[$one]['searches'], true))) !== []);
                if (!$mayHaveText) {
                    self::report('aviso', DesignerKit::SITE_DIRECTORY . "/{$path}", $list['line'], "A la lista de «{$list['resource']}» no le llega ningún texto: se queda siempre como antes de buscar.", $list['isMark'] ? 'Cámbiala por un contenedor con data-pcs-list, y ponle data-pcs-url o un formulario con data-pcs-search="<id de la lista>" y un <input name="q">: <pcs-list> no puede llevar un buscador.' : 'Pon un formulario con data-pcs-search="<id de la lista>" y un <input name="q">, o data-pcs-url en la lista si el texto llega en la dirección de la página.');
                }
            }
        }
    }

    /**
     * Un formulario dentro de otro, si alguno de los dos va por atributo: el navegador quita el de dentro. Se mira en el texto
     * porque el analizador del compilador también lo quita, sin decirlo. Con <pcs-form> y <form>, como siempre, solo CHECK.
     *
     * @param string $file
     * @param \stdClass[] $nodes elementsOf() de la página, en orden: el de fuera va antes
     * @return void
     */
    private static function nestedForms(string $file, array $nodes): void
    {
        /** @var array<int,\stdClass> $formOf De cada elemento, el formulario más cercano que lo contiene */
        $formOf = [];
        foreach ($nodes as $node) {
            $isForm = $node->parent->tag === 'form' || $node->parent->tag === 'pcs-form';
            $outer = $isForm ? $node->parent : ($formOf[spl_object_id($node->parent)] ?? null);
            if ($outer === null) {
                continue;
            }
            $formOf[spl_object_id($node)] = $outer;
            if (($node->tag === 'form' || $node->tag === 'pcs-form') && (self::isAttributeForm($node) || self::isAttributeForm($outer))) {
                self::report('error', $file, $node->line, 'Un formulario está dentro de otro: el navegador quita el de dentro.', 'Sácalo de ahí: cada formulario va por su lado.');
            }
        }
    }

    /**
     * Los data-pcs-* que no harían nada, y nada más lo diría: los que no son del kit, ni de una marca del proyecto, ni de los
     * prefijos que maneja su JavaScript; los de una marca que falta en el elemento; y los que escribe el sistema.
     *
     * @param string $file
     * @param \stdClass[] $nodes elementsOf() de la página
     * @param array<string,string[]> $known MarkRules::knownAttributes()
     * @param string[] $handled
     * @return void
     */
    private static function uselessAttributes(string $file, array $nodes, array $known, array $handled): void
    {
        $engine = MarkRules::attributeMarkRules()['engine'];
        foreach ($nodes as $node) {
            foreach (array_keys($node->attrs) as $name) {
                $name = (string) $name;
                if (!str_starts_with($name, 'data-pcs-') || array_filter($handled, fn (string $prefix): bool => str_starts_with($name, $prefix)) !== []) {
                    continue;
                }
                $companions = $known[$name] ?? null;
                if ($companions === null) {
                    self::report('aviso', $file, $node->line, "No conozco el atributo «{$name}»: no hará nada.", 'Revisa cómo está escrito; los que existen están en GUIDE.html.');
                } elseif (in_array($name, $engine, true)) {
                    self::report('aviso', $file, $node->line, "El atributo «{$name}» lo escribe el sistema: en el diseño no se pone.", 'Quítalo.');
                } elseif ($companions !== [] && array_intersect_key(array_flip($companions), $node->attrs) === []) {
                    $together = implode(' o ', $companions);
                    self::report('aviso', $file, $node->line, "{$name} solo hace algo junto a {$together}.", "Pon {$together} en ese elemento, o quítalo.");
                }
            }
        }
    }

    /**
     * Los atributos de un elemento, sin los que pone en su lugar la marca que lleva como atributo: el href de un enlace con
     * data-pcs-link no se sirve.
     *
     * @param string $tag
     * @param array<string,string> $attributes
     * @param array<string,array{mark:string,on:string[]|null,value:string,keep:bool,others:array<string,string>}> $attributeMarks MarkRules::attributeMarks()
     * @return array<string,string>
     */
    private static function servedAttributes(string $tag, array $attributes, array $attributeMarks): array
    {
        return array_diff_key($attributes, array_fill_keys(MarkRules::replacedAttributes($tag, array_map(strval(...), array_keys($attributes)), $attributeMarks), true));
    }

    /**
     * Si el elemento lleva un atributo que maneja el JS del kit (data-pcs-) o del proyecto ($handled). El de una marca que lo
     * deja como está (data-pcs-text) no lo hace funcionar.
     *
     * @param \stdClass $node
     * @param string[] $handled
     * @return bool
     */
    private static function isHandled(\stdClass $node, array $handled): bool
    {
        foreach (array_keys($node->attrs) as $name) {
            if ((self::$attributeMarks[$name]['keep'] ?? false) === true) {
                continue;
            }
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
     * maneja el JS del kit o del proyecto no finge, ni el formulario que lleva dentro un filtro de una lista. Cada elemento dentro de un enlace se avisa una vez, por el más cercano.
     *
     * @param string $file
     * @param \stdClass[] $nodes elementsOf() de la página
     * @param string[] $handled
     * @return void
     */
    private static function fakes(string $file, array $nodes, array $handled): void
    {
        //De cada elemento, por su identificador: el enlace más cercano que lo contiene, si está dentro de un <pcs-form> y si
        //contiene un campo de verdad. Una pasada: buscarlo desde cada uno crecería con el cuadrado de la página.
        $linkOf = [];
        $inForm = [];
        $insideLink = [];
        foreach ($nodes as $node) {
            $id = spl_object_id($node);
            $parent = $node->parent;
            $parentId = spl_object_id($parent);
            $link = $parent->tag === 'a' || $parent->tag === 'pcs-link' ? $parentId : ($linkOf[$parentId] ?? null);
            if ($link !== null) {
                $linkOf[$id] = $link;
                if (in_array($node->tag, self::INTERACTIVE, true)) {
                    $insideLink[$link][] = $node;
                }
            }
            if ($parent->tag === 'pcs-form' || isset($inForm[$parentId])) {
                $inForm[$id] = true;
            }
        }
        $hasField = [];
        $hasFilter = [];
        for ($index = count($nodes) - 1; $index >= 0; $index--) {
            if (isset($hasField[spl_object_id($nodes[$index])]) || in_array($nodes[$index]->tag, ['input', 'select', 'textarea'], true)) {
                $hasField[spl_object_id($nodes[$index]->parent)] = true;
            }
            if (isset($hasFilter[spl_object_id($nodes[$index])]) || array_key_exists('data-pcs-filter', $nodes[$index]->attrs)) {
                $hasFilter[spl_object_id($nodes[$index]->parent)] = true;
            }
        }
        foreach ($nodes as $node) {
            $id = spl_object_id($node);
            $classes = preg_split('/\s+/', strtolower((string) ($node->attrs['class'] ?? '')), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
            $handledHere = self::isHandled($node, $handled);
            foreach ($insideLink[$id] ?? [] as $inner) {
                self::report('aviso', $file, $inner->line, "Hay un <{$inner->tag}> dentro de un enlace: un enlace no puede llevar dentro otro elemento que se pulse.", 'Sácalo del enlace, o quita uno de los dos.');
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
                //Sin action, el JavaScript de las listas aplica los filtros en vez de enviarlo; con «#» no lo toca y finge.
                $isFilters = isset($hasFilter[$id]) && trim((string) $action) === '';
                if (!isset($inForm[$id]) && !$handledHere && !$isFilters && ($action === null || trim($action) === '' || trim($action) === '#')) {
                    self::report('aviso', $file, $node->line, 'Un formulario que no envía a ninguna parte.', 'Envuélvelo en <pcs-form action="…"> con la acción que te dé el equipo del proyecto.');
                }
            } elseif (($node->tag === 'div' || $node->tag === 'span') && !$handledHere) {
                //Con role="button" y tabindex ya es un botón accesible (los menús de Webflow): no finge.
                $fakeButton = strtolower((string) ($node->attrs['role'] ?? '')) === 'button' ? !array_key_exists('tabindex', $node->attrs) : array_intersect($classes, self::BUTTON_CLASSES) !== [];
                if ($fakeButton) {
                    self::report('aviso', $file, $node->line, "Un <{$node->tag}> finge ser un botón.", 'Usa <button> para una acción o <a> con su destino para ir a otra página.');
                } elseif (array_filter($classes, fn (string $name): bool => preg_match(self::FIELD_CLASS, $name) === 1) !== []) {
                    if (!isset($hasField[$id])) {
                        self::report('aviso', $file, $node->line, "Un <{$node->tag}> parece un campo y no lo es.", 'Pon dentro un <input>, <select> o <textarea> de verdad (y su <label>).');
                    }
                }
            }
        }
    }

    /**
     * Las referencias de un HTML a archivos del paquete (img, script, source, video, audio: src; link, a: href), como
     * desde site/ o, en una página anidada, desde su carpeta: las que no existen, las que existen con otras mayúsculas (error:
     * el servidor distingue) y las que se salen de site/.
     *
     * @param string $file
     * @param \stdClass[] $nodes elementsOf() de la página
     * @param array<string,mixed> $visible
     * @param bool $isPart
     * @param string[] $handled
     * @return void
     */
    private static function references(string $file, array $nodes, array $visible, bool $isPart, array $handled): void
    {
        $inside = substr($file, strlen(DesignerKit::SITE_DIRECTORY) + 1);
        $base = str_starts_with($inside, PublicSite::PAGES_DIRECTORY . '/') ? dirname($inside) . '/' : '';
        foreach ($nodes as $node) {
            if ($base !== '') {
                self::climbing($file, $node, $base);
            }
            self::inPages($file, $node, $base, $visible);
            self::rootForm($file, $node, $base, $handled);
            $pageAttribute = self::pageFormAttribute($node);
            $opensPage = $pageAttribute !== null;
            $attribute = $pageAttribute ?? (self::REFERENCE_ATTRIBUTES[$node->tag] ?? null);
            if ($attribute === null) {
                continue;
            }
            //Los blancos de HTML, como check.js: un NBSP no es un blanco que se quite.
            $value = trim((string) (self::servedAttributes($node->tag, $node->attrs, self::$attributeMarks)[$attribute] ?? ''), self::BLANKS);
            $isFromPage = $base !== '' && PublicSite::isRelativeReference($value);
            if ($isFromPage && self::climbs($base, $value)) {
                continue;
            }
            $target = self::localTarget($isFromPage ? $base : '', $value);
            if (PublicSite::servedPath($isFromPage ? (string) $target : $value, self::$served) !== null) {
                continue;
            }
            //Un <a> o un <form> a otra página lo comprueban el compilador y check.js con su propio mensaje.
            if ($target === null || (($node->tag === 'a' || $opensPage) && preg_match('#^(?:[^/]+|pages/[^/]+/.+)\.html?$#i', $target) === 1)) {
                continue;
            }
            //Un <link> a otra página sí llega: su href se reescribe como el de un enlace.
            if (self::isInPages($target, $visible) && ($node->tag !== 'link' || preg_match('/\.html?$/iD', $target) !== 1)) {
                self::reportInPages($file, $node->line, $value);
                continue;
            }
            self::reportReference($file, $node->line, $value, $target, $visible, $isPart ? self::PART_PATH_NOTE : '', $node->tag);
        }
    }

    /**
     * A dónde envía un elemento: el action de un <form> o el formaction de un botón, con el método con el que va (el de su
     * botón o, sin él, el de su formulario; <pcs-form> y data-pcs-form van con POST). Null si no envía. Como sendingOf() de check.js.
     *
     * @param \stdClass $node
     * @return array{attribute:string,value:string,method:string}|null
     */
    private static function sendingOf(\stdClass $node): ?array
    {
        if ($node->tag === 'form' && array_key_exists('action', $node->attrs)) {
            return ['attribute' => 'action', 'value' => $node->attrs['action'], 'method' => self::isAttributeForm($node) ? 'post' : ($node->attrs['method'] ?? '')];
        }
        if (!in_array($node->tag, ['button', 'input'], true) || !array_key_exists('formaction', $node->attrs)) {
            return null;
        }
        $method = $node->attrs['formmethod'] ?? null;
        for ($up = $node->parent; $method === null && $up !== null; $up = $up->parent) {
            if (in_array($up->tag, ['form', 'pcs-form'], true)) {
                $method = $up->tag === 'pcs-form' || self::isAttributeForm($up) ? 'post' : ($up->attrs['method'] ?? '');
            }
        }
        return ['attribute' => 'formaction', 'value' => $node->attrs['formaction'], 'method' => $method ?? ''];
    }

    /**
     * El atributo por el que un formulario o su botón abren una página del sitio (Compiler::formOpensPage()); null si no. El action
     * de un data-pcs-form no cuenta: servedAttributes() lo quita.
     *
     * @param \stdClass $node
     * @return string|null
     */
    private static function pageFormAttribute(\stdClass $node): ?string
    {
        $sending = self::sendingOf($node);
        return $sending !== null && Compiler::formOpensPage($sending['method'], $sending['value']) ? $sending['attribute'] : null;
    }

    /**
     * Un formulario o un botón que envía a una dirección que empieza por «/»: el compilador no la convierte. Si es de una página, se
     * dice cómo escribirla; si no, puede ser una ruta del proyecto. Aviso y no error: un sitio ya publicado tiene que poder volver a
     * importarse. La de un data-pcs-form la pone el sitio, y lo que sirve el
     * proyecto va a su sitio. Los textos, los de rootForm() de check.js.
     *
     * @param string $file
     * @param \stdClass $node
     * @param string $base Carpeta de la página relativa a site/, con barra final
     * @param string[] $handled
     * @return void
     */
    private static function rootForm(string $file, \stdClass $node, string $base, array $handled): void
    {
        $sending = self::sendingOf($node);
        $value = trim($sending['value'] ?? '', self::BLANKS);
        if ($sending === null || ($sending['attribute'] === 'action' && self::isAttributeForm($node)) || preg_match('#^/(?!/)#', $value) !== 1 || str_contains($value, '{{') || PublicSite::servedPath($value, self::$served) !== null) {
            return;
        }
        $what = $sending['attribute'] === 'action' ? 'El formulario' : 'El botón';
        $target = self::joined('', explode('?', explode('#', $value)[0])[0]);
        if (self::isHandled($node, $handled)) {
            return;
        }
        if (!in_array(strtolower($sending['method']), ['post', 'dialog'], true) && ($target === '' || preg_match('/\.html?$/iD', $target) === 1)) {
            $written = str_repeat('../', substr_count($base, '/')) . ($target === '' ? 'index.html' : $target);
            self::report('aviso', $file, $node->line, "{$what} va a «{$value}»: con «/» delante, el sitio no la convierte en la dirección de la página y la vista previa no la abre.", "Escribe la ruta desde esta página, como en un enlace: {$sending['attribute']}=\"{$written}\".");
        } else {
            self::report('aviso', $file, $node->line, "{$what} va a «{$value}», una dirección del servidor: el sitio la deja tal cual y la vista previa no la abre.", 'Si es una página del sitio, escribe su archivo, como en un enlace. Si es un envío, usa <pcs-form> con la acción que te dé el equipo del proyecto; y si la dirección te la dio él, déjala.');
        }
    }

    /**
     * Las rutas de un elemento de una página anidada que suben más carpetas de las que hay: el navegador las lee desde la raíz
     * y, abiertas con doble clic, apuntan fuera del paquete. Los mismos atributos que reescribe el compilador, y su CSS.
     *
     * @param string $file
     * @param \stdClass $node
     * @param string $base Carpeta de la página relativa a site/, con barra final
     * @return void
     */
    private static function climbing(string $file, \stdClass $node, string $base): void
    {
        $attributes = self::servedAttributes($node->tag, $node->attrs, self::$attributeMarks);
        $values = array_merge(self::attributeValues($attributes, [...Compiler::URL_ATTRIBUTES, ...array_filter([self::pageFormAttribute($node)])]), self::cssValues(self::cssOf($node, $attributes)));
        $up = str_repeat('../', substr_count($base, '/'));
        foreach (array_unique($values) as $value) {
            if (self::climbs($base, $value)) {
                self::report('error', $file, $node->line, "La ruta «{$value}» sube más carpetas de las que hay: se sale de site/.", "Desde esta página, lo de site/ se escribe con {$up} delante (por ejemplo, {$up}assets/…).");
            }
        }
    }

    /**
     * Lo que un elemento de una página o de una parte coge de site/pages/ fuera de REFERENCE_ATTRIBUTES, que mira references(): srcset,
     * poster, data-src, data-srcset y las url() de su style o de un <style>. Una página (.html) no cuenta: esa sí se publica.
     *
     * @param string $file
     * @param \stdClass $node
     * @param string $base Carpeta de la página relativa a site/, con barra final; vacía en la raíz y en una parte
     * @param array<string,mixed> $visible
     * @return void
     */
    private static function inPages(string $file, \stdClass $node, string $base, array $visible): void
    {
        $attributes = self::servedAttributes($node->tag, $node->attrs, self::$attributeMarks);
        //Sin los comentarios del CSS: una url() comentada no se pide.
        $values = array_merge(self::attributeValues($attributes, self::PAGES_FILE_ATTRIBUTES), self::cssValues(self::withoutComments(self::cssOf($node, $attributes), 'css')));
        //El de src o href, si está ahí, ya lo dice references().
        $reference = trim((string) ($attributes[self::REFERENCE_ATTRIBUTES[$node->tag] ?? ''] ?? ''), self::BLANKS);
        foreach (array_diff(array_unique($values), [$reference]) as $value) {
            //Las que suben de más en una página anidada son de climbing(); en la raíz, el navegador se queda en ella.
            $target = $base === '' || !PublicSite::isRelativeReference($value) || !self::climbs($base, $value) ? self::localTarget($base, $value) : null;
            if ($target !== null && self::isInPages($target, $visible) && preg_match('/\.html?$/iD', $target) !== 1 && PublicSite::servedPath($target, self::$served) === null) {
                self::reportInPages($file, $node->line, $value);
            }
        }
    }

    /**
     * @param string $target Relativa a site/
     * @param array<string,mixed> $visible
     * @return bool
     */
    private static function isInPages(string $target, array $visible): bool
    {
        return str_starts_with($target, PublicSite::PAGES_DIRECTORY . '/') && array_key_exists($target, $visible);
    }

    /**
     * @param string $file
     * @param int $line
     * @param string $value
     * @return void
     */
    private static function reportInPages(string $file, int $line, string $value): void
    {
        self::report('error', $file, $line, "El archivo «{$value}» está en site/pages/, y de ahí solo se publican las páginas.", 'Muévelo a site/assets/ y cambia la ruta.');
    }

    /**
     * Las direcciones de esos atributos; de un srcset, cada una de su lista.
     *
     * @param array<string,string> $attributes
     * @param string[] $names
     * @return string[]
     */
    private static function attributeValues(array $attributes, array $names): array
    {
        $values = [];
        foreach ($names as $name) {
            $value = (string) ($attributes[$name] ?? '');
            array_push($values, ...(str_contains($name, 'srcset') ? array_map(fn (string $one): string => (string) (preg_split('/[\t\n\f\r ]+/', trim($one, self::BLANKS)) ?: [''])[0], explode(',', $value)) : [trim($value, self::BLANKS)]));
        }
        return $values;
    }

    /**
     * El CSS de un elemento: su style y, si es un <style>, su texto.
     *
     * @param \stdClass $node
     * @param array<string,string> $attributes servedAttributes()
     * @return string
     */
    private static function cssOf(\stdClass $node, array $attributes): string
    {
        $css = (string) ($attributes['style'] ?? '');
        foreach ($node->tag === 'style' ? $node->children : [] as $child) {
            $css .= ' ' . (string) ($child->text ?? '');
        }
        return $css;
    }

    /**
     * @param string $css
     * @return string[]
     */
    private static function cssValues(string $css): array
    {
        return array_map(fn (array $match): string => trim($match[1], self::BLANKS), self::matches(self::ANY_CSS_URL, $css));
    }

    /**
     * Si una ruta relativa, desde esa carpeta, sale de site/.
     *
     * @param string $base Con barra final
     * @param string $value
     * @return bool
     */
    private static function climbs(string $base, string $value): bool
    {
        if (!PublicSite::isRelativeReference($value)) {
            return false;
        }
        $depth = substr_count($base, '/');
        foreach (explode('/', str_ireplace('%2e', '.', substr($value, 0, strcspn($value, '?#')))) as $segment) {
            $depth += $segment === '..' ? -1 : ($segment === '.' || $segment === '' ? 0 : 1);
            if ($depth < 0) {
                return true;
            }
        }
        return false;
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
        if (preg_match_all(self::CSS_URL_PATTERN, $clean, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE) === false) {
            return;
        }
        $cursor = [0, 1];
        $directory = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/') + 1) : '';
        foreach ($all as $match) {
            $written = ($match[1][0] ?? '') !== '' ? ($match[2] ?? null) : ($match[3] ?? null);
            if ($written === null) {
                continue;
            }
            $value = trim((string) $written[0], self::BLANKS);
            $target = self::localTarget($directory, $value);
            $line = self::lineAt($clean, (int) $match[0][1], $cursor);
            //Una hoja de assets/ se copia sin reescribir y su url() relativa sale de statics/<sitio>/: no llega a lo servido.
            $served = $target !== null ? PublicSite::servedPath($target, self::$served) : null;
            if ($served !== null) {
                self::report('error', DesignerKit::SITE_DIRECTORY . "/{$path}", $line, "«{$value}» es un archivo que sirve el proyecto, y una hoja de estilos de assets/ se copia tal cual: desde ahí no llega.", 'Pon esa url() en un style= o en un <style> de la página, que el sitio sí reescribe.');
            } elseif ($target !== null && self::isInPages($target, $visible)) {
                self::reportInPages(DesignerKit::SITE_DIRECTORY . "/{$path}", $line, $value);
            } elseif ($target !== null) {
                self::reportReference(DesignerKit::SITE_DIRECTORY . "/{$path}", $line, $value, $target, $visible, '', '');
            }
        }
    }

    /**
     * Una ruta relativa a esa carpeta, como se escribiría desde site/, con su consulta y su fragmento; null si no lo es o si
     * sale de site/. Sin decodificar: se compara con lo escrito.
     *
     * @param string $base Con barra final, o vacía
     * @param string $value
     * @return string|null
     */
    public static function fromSite(string $base, string $value): ?string
    {
        if (!PublicSite::isRelativeReference($value) || self::climbs($base, $value)) {
            return null;
        }
        $end = strcspn($value, '?#');
        return self::joined($base, substr($value, 0, $end)) . substr($value, $end);
    }

    /**
     * @param string $base
     * @param string $path Sin consulta ni fragmento
     * @return string Sin «.» ni «..»; los «..» de más se quedan en site/
     */
    private static function joined(string $base, string $path): string
    {
        $out = [];
        foreach (explode('/', $base . $path) as $segment) {
            if ($segment === '..') {
                array_pop($out);
            } elseif ($segment !== '.' && $segment !== '') {
                $out[] = $segment;
            }
        }
        return implode('/', $out);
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
        $target = rawurldecode(self::joined($base, $clean));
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
                self::report('error', $file, $line, "El enlace «{$value}» no lleva a la portada del paquete.", 'Pon data-pcs-link="index" en ese mismo <a>, o cámbialo por <pcs-link page="index">…</pcs-link>: el sitio sirve la portada en su dirección.');
            } else {
                self::report('error', $file, $line, "«{$value}» apunta a la raíz del sitio, no a un archivo del paquete.", 'Escribe la ruta del archivo dentro de site/ (por ejemplo, assets/…).');
            }
            return;
        }
        if (array_key_exists($target, $visible)) {
            return;
        }
        $candidate = self::$lowerPaths[mb_strtolower($target)] ?? null;
        if ($candidate !== null) {
            self::report('error', $file, $line, "El archivo «{$value}» no existe con esas mayúsculas: se llama «{$candidate}».", 'Escribe el nombre tal cual: en el servidor una mayúscula cambia el archivo.');
            return;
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
     * @param array<string,array{mark:string,on:string[]|null,value:string,keep:bool,others:array<string,string>}> $attributeMarks Las marcas por atributo: lo que ponen en su lugar no cuenta
     * @return array<int,array{file:string,line:int,url:string,host:string,path:string,exact:bool}>
     */
    public static function externalUrls(array $inputs, array $knownHosts, array $packagePaths, array $attributeMarks = []): array
    {
        $found = [];
        //Un archivo solo puede ser el de una dirección si se llama como su último tramo.
        $byName = [];
        foreach ($packagePaths as $candidate) {
            $byName[substr((string) strrchr("/{$candidate}", '/'), 1)][] = $candidate;
        }
        $consider = function (string $file, int $line, string $value, bool $navigation) use (&$found, $knownHosts, $byName): void {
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
                foreach ($byName[$last] ?? [] as $candidate) {
                    $tails = str_starts_with($candidate, 'assets/') ? [$candidate, substr($candidate, 7)] : [$candidate];
                    $isExact = false;
                    //Exacta solo si coincide al menos una carpeta: «…/style.css» de otro dominio es solo el nombre.
                    foreach ($tails as $tail) {
                        $isExact = $isExact || (str_contains($tail, '/') && str_ends_with($urlPath, '/' . $tail));
                    }
                    if ($isExact && !$exact) {
                        $path = $candidate;
                        $exact = true;
                    } elseif (!$exact && $path === '') {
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
                $cursor = [0, 1];
                foreach (self::matches(self::TEXT_URL, $clean) as [$offset, $url]) {
                    $consider($input['file'], self::lineAt($clean, $offset, $cursor), $url, false);
                }
                continue;
            }
            foreach (self::elements($text) as $node) {
                if ($node['tag'] === '#raw') {
                    $clean = self::withoutComments($node['text'], $node['attrs']['kind'] ?? 'js');
                    $cursor = [0, 1];
                    foreach (self::matches(self::TEXT_URL, $clean) as [$offset, $url]) {
                        $consider($input['file'], $node['line'] + self::lineAt($clean, $offset, $cursor) - 1, $url, false);
                    }
                    continue;
                }
                $rels = explode(' ', strtolower((string) preg_replace('/\s+/', ' ', $node['attrs']['rel'] ?? '')));
                $navigation = $node['tag'] === 'a' || ($node['tag'] === 'link' && array_intersect($rels, self::RESOURCE_RELS) === []);
                $attributes = self::servedAttributes($node['tag'], $node['attrs'], $attributeMarks);
                foreach (self::URL_ATTRIBUTES as $name) {
                    if (!array_key_exists($name, $attributes)) {
                        continue;
                    }
                    $values = $name === 'srcset' || $name === 'data-srcset'
                        ? array_map(fn (string $candidate): string => (string) (preg_split('/[\t\n\f\r ]+/', ltrim($candidate, self::BLANKS)) ?: [''])[0], explode(',', $attributes[$name]))
                        : [$attributes[$name]];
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
        //El contenido de un elemento es su texto sin blancos con cada hijo cambiado por « número »: el número de ese contenido.
        //Dos elementos con el mismo número dicen lo mismo, y cada carácter se guarda una vez aunque lo contengan mil elementos.
        $numbers = [];
        $perPage = [];
        $pagesOf = [];
        foreach ($pages as $file => $text) {
            $perPage[(string) $file] = self::blocksOf($text, $numbers);
            foreach (array_unique(array_filter($perPage[(string) $file]['blocks'], is_int(...))) as $number) {
                $pagesOf[$number][] = (string) $file;
            }
        }
        $found = [];
        $reported = [];
        foreach ($perPage as $file => $page) {
            //Si algún elemento que lo contiene ya cuenta: se hereda del padre, que va antes.
            $covered = [];
            foreach ($page['blocks'] as $id => $number) {
                $parent = $page['parents'][$id];
                $parentNumber = $parent === null ? null : $page['blocks'][$parent];
                $covered[$id] = $parent !== null && ($covered[$parent] || ($parentNumber !== null && count($pagesOf[$parentNumber]) >= self::BLOCK_PAGES));
                if ($number === null || $covered[$id] || isset($reported[$number]) || count($pagesOf[$number]) < self::BLOCK_PAGES) {
                    continue;
                }
                $reported[$number] = true;
                $found[] = ['file' => (string) $file, 'line' => $page['lines'][$id], 'pages' => $pagesOf[$number]];
            }
        }
        return $found;
    }

    /**
     * Los elementos de una página para repeatedBlocks(), en orden y en arrays paralelos: el número de su contenido (null si
     * no cuenta: corto, sin cerrar, dentro de <pcs-part>, o <html>, <head> y <body>), su padre y su línea.
     *
     * @param string $text
     * @param array<string,int> $numbers Contenido => su número, común a todas las páginas
     * @return array{blocks:array<int,int|null>,parents:array<int,int|null>,lines:array<int,int>}
     */
    private static function blocksOf(string $text, array &$numbers): array
    {
        $blocks = [];
        $parents = [];
        $lines = [];
        $inPart = [];
        /** @var string[] $tags */
        $tags = [];
        //Los abiertos, por su número de orden, y de cada uno lo que lleva dentro, sin blancos, y cuánto mide.
        /** @var int[] $stack */
        $stack = [];
        $contents = [];
        $lengths = [];
        $open = [];
        $cursor = [0, 1];
        $dead = [];
        $position = 0;
        //Hasta dónde se ha guardado ya el texto.
        $kept = 0;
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
            $match = self::tagAt($text, $lt, $dead);
            if ($match === null) {
                $position = $lt + 1;
                continue;
            }
            $tag = strtolower($match[2]);
            $position = $lt + strlen($match[0]);
            $isClosing = $match[1] === '/';
            if ($isClosing ? ($open[$tag] ?? 0) === 0 : in_array($tag, self::VOID, true) || (($match[4] ?? '') === '/' && !str_contains($tag, '-'))) {
                continue;
            }
            $top = $stack === [] ? null : $stack[count($stack) - 1];
            $reached = $isClosing ? $position : $lt;
            if ($top !== null) {
                $piece = self::withoutBlanks(substr($text, $kept, $reached - $kept));
                $contents[$top] .= $piece;
                $lengths[$top] += mb_strlen($piece);
            }
            $kept = $reached;
            if (!$isClosing) {
                $id = count($blocks);
                $blocks[$id] = null;
                $parents[$id] = $top;
                $tags[$id] = $tag;
                $lines[$id] = self::lineAt($text, $lt, $cursor);
                $inPart[$id] = $tag === 'pcs-part' || ($top !== null && $inPart[$top]);
                $stack[] = $id;
                $contents[$id] = '';
                $lengths[$id] = 0;
                $open[$tag] = ($open[$tag] ?? 0) + 1;
                if (!in_array($tag, self::RAW, true)) {
                    continue;
                }
                $endRaw = self::closingAt($text, $tag, $position);
                $closeEnd = $endRaw === false ? false : strpos($text, '>', $endRaw);
                if ($closeEnd === false) {
                    break;
                }
                $position = $closeEnd + 1;
                $contents[$id] = self::withoutBlanks(substr($text, $kept, $position - $kept));
                $lengths[$id] = mb_strlen($contents[$id]);
                $kept = $position;
            }
            //Lo que quedó abierto dentro es texto de quien se cierra.
            $inner = [];
            $size = 0;
            do {
                $closed = (int) array_pop($stack);
                $open[$tags[$closed]]--;
                $inner[] = $contents[$closed];
                $size += $lengths[$closed];
                unset($contents[$closed], $lengths[$closed]);
            } while ($tags[$closed] !== $tag);
            $content = implode('', array_reverse($inner));
            $number = $numbers[$content] ??= count($numbers);
            if ($size >= self::BLOCK_MINIMUM && !$inPart[$closed] && !in_array($tag, ['html', 'head', 'body'], true)) {
                $blocks[$closed] = $number;
            }
            if ($stack !== []) {
                $top = $stack[count($stack) - 1];
                $contents[$top] .= " {$number} ";
                $lengths[$top] += $size;
            }
        }
        return ['blocks' => $blocks, 'parents' => $parents, 'lines' => $lines];
    }

    /**
     * @param string $text
     * @return string
     */
    private static function withoutBlanks(string $text): string
    {
        return (string) preg_replace('/[\t\n\f\r ]+/', '', $text);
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
        $cursor = [0, 1];
        $dead = [];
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
            $match = self::tagAt($text, $lt, $dead);
            if ($match === null) {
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
            $line = self::lineAt($text, $lt, $cursor);
            $nodes[] = ['tag' => $tag, 'attrs' => $attrs, 'line' => $line, 'text' => ''];
            if (in_array($tag, self::VOID, true) || (($match[4] ?? '') === '/' && !str_contains($tag, '-'))) {
                continue;
            }
            if (in_array($tag, self::RAW, true)) {
                $endRaw = self::closingAt($text, $tag, $position);
                $stop = $endRaw === false ? $length : $endRaw;
                //El texto de un <style> y el de un <script> de JavaScript sin src (no el de un JSON-LD, con URL del propio sitio).
                if ($tag === 'style' || ($tag === 'script' && !array_key_exists('src', $attrs) && in_array(strtolower(trim($attrs['type'] ?? '')), self::SCRIPT_TYPES, true))) {
                    $nodes[] = ['tag' => '#raw', 'attrs' => ['kind' => $tag === 'style' ? 'css' : 'js'], 'line' => self::lineAt($text, $position, $cursor), 'text' => substr($text, $position, $stop - $position)];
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
     * La línea (desde 1) de un desplazamiento en bytes. Sigue desde la última que dio: contar siempre desde el principio
     * crece con el cuadrado del texto. Los desplazamientos de un mismo $cursor no pueden ir hacia atrás.
     *
     * @param string $text
     * @param int $offset
     * @param array{int,int} $cursor El último desplazamiento y su línea; se empieza con [0, 1]
     * @return int
     */
    private static function lineAt(string $text, int $offset, array &$cursor): int
    {
        $cursor = [$offset, $cursor[1] + substr_count($text, "\n", $cursor[0], $offset - $cursor[0])];
        return $cursor[1];
    }

    /**
     * La etiqueta que empieza en $lt (los grupos de TAG_PATTERN), o null si lo de ahí no es una etiqueta entera.
     *
     * Una etiqueta sin cerrar se lee hasta donde llega, y dentro puede haber miles de «<» que llegan al mismo sitio: $dead
     * guarda desde dónde ya se sabe que no se cierra. Cada atributo se lee de una sola forma, así que vale para todas.
     *
     * @param string $text
     * @param int $lt
     * @param array<int,bool> $dead
     * @return array<int,string>|null
     */
    private static function tagAt(string $text, int $lt, array &$dead): ?array
    {
        //Un «<» suelto, antes que las expresiones: cada una busca su «>» unos miles de caracteres más allá.
        if (!ctype_alpha($text[$lt + (($text[$lt + 1] ?? '') === '/' ? 2 : 1)] ?? '')) {
            return null;
        }
        if ($dead !== [] && preg_match(self::TAG_NAME_PATTERN, $text, $name, 0, $lt) === 1 && isset($dead[$lt + strlen($name[0])])) {
            return null;
        }
        if (preg_match(self::TAG_PATTERN, $text, $match, 0, $lt) === 1) {
            return $match;
        }
        if (preg_match(self::TAG_NAME_PATTERN, $text, $name, 0, $lt) === 1) {
            $position = $lt + strlen($name[0]);
            while (!isset($dead[$position])) {
                $dead[$position] = true;
                if (preg_match(self::TAG_ATTRIBUTE_PATTERN, $text, $attribute, 0, $position) !== 1) {
                    break;
                }
                $position += strlen($attribute[0]);
            }
        }
        return null;
    }

    /**
     * Dónde empieza el cierre de un <script>, <style>, <textarea> o <title>, o false. No con stripos(): en cada llamada pasa
     * a minúsculas el texto entero.
     *
     * @param string $text
     * @param string $tag
     * @param int $from
     * @return int|false
     */
    private static function closingAt(string $text, string $tag, int $from): int|false
    {
        return preg_match("~</{$tag}~i", $text, $match, \PREG_OFFSET_CAPTURE, $from) === 1 ? (int) $match[0][1] : false;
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
