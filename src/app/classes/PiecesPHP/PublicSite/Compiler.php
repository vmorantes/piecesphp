<?php

/**
 * Compiler.php
 */

namespace PiecesPHP\PublicSite;

/**
 * Compiler - Convierte el HTML del diseñador (una página o una parte) con marcas en las piezas de una vista (CompiledView).
 * No lee ni escribe disco: recibe el HTML y lo que existe (páginas, partes), y devuelve las piezas, sus estáticos y los problemas.
 *
 * SEGURIDAD: la salida son datos (ADR 0108). Todo `<?` o `<%` del diseñador es texto de una pieza y un
 * `<script language="php">` se quita; nada del diseñador se evalúa ni se incluye.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class Compiler
{

    const KIND_PAGE = 'page';
    const KIND_PART = 'part';

    /** Los atributos donde un {{campo}} pasa por el filtro de URL sea cual sea su tipo ({{@campo}} en lo compilado). */
    const URL_FIELD_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'poster', 'srcset', 'xlink:href', 'data-src', 'data-srcset'];

    /** Las animaciones SVG y sus atributos de valor: con attributeName="href" pondrían el dato en un enlace. */
    const ANIMATION_ELEMENTS = ['set', 'animate', 'animatetransform', 'animatemotion'];
    const ANIMATION_VALUE_ATTRIBUTES = ['to', 'from', 'values', 'by'];

    /** Los atributos con una URL que se reescribe. */
    const URL_ATTRIBUTES = ['src', 'href', 'poster', 'data-src', 'srcset', 'data-srcset'];

    /** Un dato en el nombre de una etiqueta o de un atributo: el escapado no lo encierra, el nombre cambiaría con él. */
    const FIELD_IN_NAME_PROBLEM = 'un dato no puede ir en el nombre de una etiqueta ni de un atributo: ponlo en el valor, atributo="{{campo}}"';

    /** En un atributo de dirección, el esquema lo fija el diseñador: el dato no puede elegirlo. */
    const URL_START_PROBLEM = 'un dato no puede decidir el esquema de una dirección: pon el campo solo (href="{{campo}}"), detrás de un comienzo fijo (./, /, #, ?, https://…) o delante de un texto sin dos puntos ({{campo}}.html)';

    /** Lo que carga o redirige la página: ningún atributo suyo lleva un dato. */
    const LOADING_ELEMENTS = ['script', 'link', 'base', 'meta', 'object', 'frame'];

    /** Lo que incrusta otra página: un dato solo en src, con el origen fijo, o en EMBED_FIELD_ATTRIBUTES y aria-*. */
    const EMBED_ELEMENTS = ['iframe', 'embed'];
    const EMBED_FIELD_ATTRIBUTES = ['title', 'width', 'height', 'class', 'id'];

    /** Donde el navegador lee el contenido distinto que la importación (texto crudo o sin scripting): ningún dato dentro. */
    const RAW_CONTEXT_ELEMENTS = ['noscript', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext'];

    /** Lo que es un blanco dentro de url(…). */
    const CSS_BLANKS = " \t\n\r\v\f";

    /** Lo que quita trim(). */
    const TRIMMED = " \n\r\t\v\0";

    /** Cada nivel de <template> se relee entero: sin tope, el coste crece con el cuadrado del anidamiento. */
    const TEMPLATE_DEPTH_LIMIT = 16;

    /** Delante de la marca de sustitución que es el valor de un atributo que pinta entero su operación (writtenAttribute()). */
    private const ATTRIBUTE_SLOT = 'PCSATTR';

    /** Los <input> en los que no se escribe ni se elige: lo que pide la dirección no cabe en su value. */
    private const NOT_WRITABLE = ['button', 'submit', 'reset', 'image', 'file'];

    /**
     * @var string
     */
    private $nonce = '';

    /**
     * @var string
     */
    private $kind = self::KIND_PAGE;

    /**
     * @var string El modo de SEO de la página (SiteRenderer::SEO_*), según traiga o no pcs-meta
     */
    private $seoMode = SiteRenderer::SEO_DEFAULT;

    /**
     * @var string La marca de sustitución de los atributos del <html>; vacía hasta finishPage()
     */
    private $htmlAttributesSlot = '';

    /**
     * @var array<int,non-empty-list<mixed>> Marca de sustitución => la operación de CompiledView que la reemplaza
     */
    private $slots = [];

    /**
     * @var array<int,array{line:int,message:string,fix?:string}> Con fix, el texto ya es el que ve el diseñador
     */
    private $problems = [];

    /**
     * @var string El recurso del que esta página es la ficha (<meta name="pcs-record">); vacío si no lo es
     */
    private $record = '';

    /**
     * @var int La línea de esa meta
     */
    private $recordLine = 0;

    /**
     * @var int Cuántos elementos con data-pcs-record lleva esta vista
     */
    private $recordElements = 0;

    /**
     * @var int Las marcas abiertas en el punto que se recorre: CompiledView no pinta más de MAX_OPENED, una dentro de otra
     */
    private $opened = 0;

    /**
     * @var string La sección de esta página (<meta name="pcs-parent">), ya comprobada; vacía si no la dice o no vale
     */
    private $parent = '';

    /**
     * @var array<int,string[]> Línea => motivos de cada <pcs-part> que, en el HTML sin convertir, está dentro de <svg>,
     * <math> o <noscript> (misplacedParts()): convertida en <meta>, el analizador la sacaría de ahí sin decir nada
     */
    private $misplacedParts = [];

    /**
     * @var bool Si el molde que se revisa es el de una ficha (data-pcs-record): cambia sus textos y lo que no admite
     */
    private $moldIsRecord = false;

    /**
     * @var string El HTML de esta vista, como lo escribió el diseñador
     */
    private $source = '';

    /**
     * SiteLint::molds() de $source; null mientras nadie lo pida.
     *
     * @var array{top:list<int>,molds:array<int,array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}>}|null
     */
    private $sourceMolds = null;

    /**
     * Las <template> de fuera de esta vista => cuál son en $sourceMolds.
     *
     * @var \SplObjectStorage<\Dom\Element,int>
     */
    private $templates;

    /**
     * Las <template> ya revisadas como molde de una lista: al recorrer la página se vuelven a leer, sin repetir lo que tenían mal.
     *
     * @var \SplObjectStorage<\Dom\Element,bool>
     */
    private $checkedMolds;

    /**
     * Cómo encontrar en el texto el molde que se revisa: leerlo cuesta, y solo hace falta si hay algo que decir.
     *
     * @var (\Closure():(array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}|null))|null
     */
    private $moldSource = null;

    /**
     * @var array{css:string[],js:string[],parts:string[],formActions:string[],usesImage:bool,usesListControls:bool,title:string,description:string}
     */
    private $meta = ['css' => [], 'js' => [], 'parts' => [], 'formActions' => [], 'usesImage' => false, 'usesListControls' => false, 'title' => '', 'description' => ''];

    /**
     * Las listas por atributo de esta vista: id del contenedor => su recurso (las que no tienen id, sin entrada).
     *
     * @var array<string,string>
     */
    private $lists = [];

    /**
     * De esas, las que leen la dirección de la página (data-pcs-url) y se pintan: el servidor pone en sus controles lo que pide.
     *
     * @var array<string,string>
     */
    private $addressLists = [];

    /**
     * El campo de cada búsqueda de esta vista: [id de su lista, su <input>].
     *
     * @var array<int,array{0:string,1:\Dom\Element}>
     */
    private $searchInputs = [];

    /**
     * Cuántas listas por atributo lleva esta vista: da la clave de cada una.
     *
     * @var int
     */
    private $listCount = 0;

    /**
     * Los «Cargar más» y las búsquedas de esta vista: [atributo, id al que apuntan, línea, si es un form con su input].
     *
     * @var array<int,array{0:string,1:string,2:int,3:bool}>
     */
    private $listControls = [];

    /**
     * Los filtros de listas de esta vista: [elemento, su etiqueta (la de la marca, si lo es), línea].
     *
     * @var array<int,array{0:\Dom\Element,1:string,2:int}>
     */
    private $listFilters = [];

    /**
     * Lo que se avisa sin impedir nada (por ejemplo, «Cargar más» sobre un recurso sin paginador).
     *
     * @var array<int,array{line:int,message:string}>
     */
    private $notices = [];

    /**
     * La carpeta de la página dentro de site/ (PublicSite::pageDirectory()); vacía en la raíz y en una parte.
     *
     * @var string
     */
    private $directory = '';

    /**
     * MarkRules::attributeMarks(), leído una vez por vista.
     *
     * @var array<string,array{mark:string,on:string[]|null,value:string,keep:bool,others:array<string,string>}>
     */
    private $attributeMarks = [];

    /**
     * Los elementos que una marca por atributo sustituyó => su etiqueta de antes. Las marcas de siempre no están: lo que solo
     * se mira en la forma nueva no puede cambiar un sitio ya importado.
     *
     * @var \SplObjectStorage<\Dom\Element,string>
     */
    private $written;

    /**
     * El que hace de analizador de PHP. Solo para las suites, que simulan que se queda sin memoria.
     *
     * @var (callable(string): mixed)|null
     */
    private static $parserForTesting = null;

    /**
     * @param string $site
     * @param string[] $pages Las páginas que existen
     * @param string[] $parts Las partes que existen
     * @param array<string,string> $records Recurso => la página que es su ficha: un enlace a ella no lleva a ningún registro
     * @param string[] $served Los prefijos que sirve el proyecto (PublicSite::servedPrefixes()): van a la raíz del sitio
     */
    public function __construct(
        private readonly string $site,
        private readonly array $pages,
        private readonly array $parts,
        private readonly array $records = [],
        private readonly array $served = [],
    ) {
    }

    /**
     * @param string $html
     * @param string $kind KIND_PAGE (un documento entero) o KIND_PART (un fragmento)
     * @param string $name El nombre de la página o de la parte
     * @return array{pieces:list<string|list<mixed>>,parent:string,problems:array<int,array{line:int,message:string,fix?:string}>,notices:array<int,array{line:int,message:string}>,css:string[],js:string[],parts:string[],formActions:string[],usesImage:bool,usesListControls:bool,title:string,description:string}
     */
    public function compile(string $html, string $kind, string $name): array
    {
        $this->nonce = bin2hex(random_bytes(6));
        $this->kind = $kind;
        $this->htmlAttributesSlot = '';
        $this->seoMode = SiteRenderer::SEO_DEFAULT;
        $this->slots = [];
        $this->problems = [];
        $this->meta = ['css' => [], 'js' => [], 'parts' => [], 'formActions' => [], 'usesImage' => false, 'usesListControls' => false, 'title' => '', 'description' => ''];
        $this->lists = [];
        $this->addressLists = [];
        $this->searchInputs = [];
        $this->listCount = 0;
        $this->listControls = [];
        $this->listFilters = [];
        $this->notices = [];
        $this->record = '';
        $this->recordLine = 0;
        $this->recordElements = 0;
        $this->opened = 0;
        $this->parent = '';
        $this->attributeMarks = MarkRules::attributeMarks();
        $this->written = new \SplObjectStorage();
        $this->source = $html;
        $this->sourceMolds = null;
        $this->moldSource = null;
        $this->templates = new \SplObjectStorage();
        $this->checkedMolds = new \SplObjectStorage();
        $this->directory = $kind === self::KIND_PAGE ? PublicSite::pageDirectory($name) : '';

        if (MarkRules::isWideEncoded($html)) {
            $problem = MarkRules::wideEncodedProblem($kind === self::KIND_PART);
            $this->problemWithFix(0, $problem['message'], $problem['fix']);
            return $this->result('');
        }
        foreach (self::phpTagLines($html) as $line) {
            $this->problem($line, 'hay código de servidor (<?, <% o <script language="php">): se sale como texto y no se ejecuta');
        }

        $this->misplacedParts = self::misplacedParts($html, $kind);
        $source = self::voidMarks($html);
        if ($source === null) {
            $this->problem(0, 'el HTML es demasiado complejo para leer sus marcas sin contenido: revisa que cada etiqueta se cierre con «>»');
            $source = $html;
        }
        if ($kind === self::KIND_PAGE) {
            $document = self::parse($source);
            $root = $document->documentElement;
        } else {
            $document = self::parse('<!DOCTYPE html><html><head></head><body></body></html>');
            $root = $document->body;
            if ($root !== null) {
                $root->innerHTML = $source;
            }
        }
        if ($root === null) {
            $this->problem(0, 'el HTML no se pudo leer');
            return $this->result('');
        }

        foreach (iterator_to_array($root->getElementsByTagName('template'), false) as $index => $template) {
            $this->templates->offsetSet($template, $index);
        }
        foreach (iterator_to_array($root->getElementsByTagName('script')) as $script) {
            if (mb_strtolower(trim((string) $script->getAttribute('language'))) === 'php') {
                $script->remove();
            }
        }
        $this->removeBases($root, 0);
        $this->removeClosingNoscripts($root);
        if (stripos($html, 'data-pcs-') !== false) {
            foreach ([$root, ...iterator_to_array($root->getElementsByTagName('*'))] as $element) {
                $this->translateAttributeMarks($element);
            }
        }

        if ($kind === self::KIND_PAGE) {
            $this->preparePage($document, $name);
        } else {
            foreach (self::recordMetas($root) as $meta) {
                $this->problemWithFix($meta->getLineNo() + 1, 'La meta pcs-record no puede ir en una parte.', 'Llévala a la página de la ficha.');
                $meta->remove();
            }
            foreach (self::namedMetas($root, MarkRules::PARENT_META) as $meta) {
                $this->problemWithFix($meta->getLineNo() + 1, 'La meta pcs-parent no puede ir en una parte.', 'Llévala a cada página de esa sección.');
                $meta->remove();
            }
        }
        $this->walk($root, $kind, $name);
        $this->checkListControls();
        if ($this->record !== '' && $this->recordElements === 0 && !($kind === self::KIND_PAGE && (array_key_exists($name, PublicSite::FRAMEWORK_PAGES) || str_contains($name, '/')))) {
            $this->problemWithFix($this->recordLine, "Esta página es la ficha de «{$this->record}», pero no tiene ningún elemento con data-pcs-record.", "Marca dónde van los datos: <article data-pcs-record=\"{$this->record}\"><template>…</template></article>.");
        }
        if ($kind === self::KIND_PAGE) {
            $this->finishPage($document);
        }

        $serialized = self::withLeadingNewLines($kind === self::KIND_PAGE ? $document->saveHtml() : $root->innerHTML);
        if ($kind === self::KIND_PAGE && $this->htmlAttributesSlot !== '') {
            $serialized = (string) preg_replace('/ ' . preg_quote($this->htmlMarker(), '/') . '=""/', $this->htmlAttributesSlot, $serialized, 1);
        }
        return $this->result($serialized);
    }

    /**
     * El framework pone su <base> (finishPage): uno del diseñador cambiaría a dónde van todas las URL relativas. Se quita
     * también del contenido de cada <template>, que getElementsByTagName() no ve; se lee aparte y, si lo llevaba, se reescribe.
     *
     * @param \Dom\Element $root
     * @param int $lineOffset La línea (desde 0) donde empieza $root en el HTML del diseñador
     * @param int $depth Las <template> que rodean a $root; pasado el tope no se baja (lo avisa rewriteTemplate())
     * @return void
     */
    private function removeBases(\Dom\Element $root, int $lineOffset, int $depth = 0): void
    {
        foreach (iterator_to_array($root->getElementsByTagName('base')) as $base) {
            $this->problem($lineOffset + $base->getLineNo() + 1, 'tu página trae su propio <base>: se quita');
            $base->remove();
        }
        foreach (iterator_to_array($root->getElementsByTagName('template')) as $template) {
            $inner = (string) $template->innerHTML;
            if ($depth >= self::TEMPLATE_DEPTH_LIMIT || stripos($inner, '<base') === false) {
                continue;
            }
            $body = self::templateContainer($inner);
            if ($body !== null) {
                self::rereadMatches($body, $inner, true); //RETORNO-IGNORADO: aquí solo repone los saltos
                $this->removeBases($body, $lineOffset + $template->getLineNo(), $depth + 1);
                $template->innerHTML = self::innerHTMLToReparse($body);
            }
        }
    }

    /**
     * Un <noscript> que lleve «</noscript» dentro (en un atributo, un comentario o un texto crudo): la importación lo lee
     * sin scripting y lo deja entero, pero el navegador lo cierra ahí y lee lo que sigue como HTML. Se quita. También dentro
     * de cada <template> (una con shadowrootmode se pinta), que getElementsByTagName() no ve: se lee aparte, como removeBases().
     *
     * @param \Dom\Element $root
     * @param int $lineOffset La línea (desde 0) donde empieza $root en el HTML del diseñador
     * @param int $depth Las <template> que rodean a $root
     * @return void
     */
    private function removeClosingNoscripts(\Dom\Element $root, int $lineOffset = 0, int $depth = 0): void
    {
        foreach (iterator_to_array($root->getElementsByTagName('noscript')) as $noscript) {
            if ($noscript->isConnected && stripos((string) $noscript->innerHTML, '</noscript') !== false) {
                $this->problem($lineOffset + $noscript->getLineNo() + 1, 'un <noscript> lleva «</noscript» dentro (en un atributo, un comentario o un texto): el navegador lo cierra ahí y lee lo demás distinto que la importación; se quita');
                $noscript->remove();
            }
        }
        foreach (iterator_to_array($root->getElementsByTagName('template')) as $template) {
            $inner = (string) $template->innerHTML;
            if ($depth >= self::TEMPLATE_DEPTH_LIMIT || stripos($inner, '<noscript') === false) {
                continue;
            }
            $body = self::templateContainer($inner);
            if ($body !== null) {
                $before = count($this->problems);
                self::rereadMatches($body, $inner, true); //RETORNO-IGNORADO: aquí solo repone los saltos
                $this->removeClosingNoscripts($body, $lineOffset + $template->getLineNo(), $depth + 1);
                if (count($this->problems) > $before) {
                    $template->innerHTML = self::innerHTMLToReparse($body);
                }
            }
        }
    }

    /**
     * Las marcas que un elemento lleva como atributo pasan a la marca de siempre, y desde ahí es la única que hay: la que lo
     * sustituye le cambia el nombre (así conserva su línea y su contenido) y la que lo deja («keep») envuelve su contenido. Si
     * lleva dos, la que lo deja va por dentro. Lo mismo que translateMarks() de check.js y pcs.js.
     *
     * @param \Dom\Element $element
     * @return void
     */
    private function translateAttributeMarks(\Dom\Element $element): void
    {
        $line = $element->getLineNo() + 1;
        $tag = mb_strtolower(self::markName($element));
        /** @var array<string,array<string,string>> $found El atributo de cada marca y los atributos que le tocan */
        $found = [];
        $replacing = '';
        foreach ($this->attributeMarks as $attribute => $mark) {
            if (!$element->hasAttribute($attribute)) {
                continue;
            }
            $problem = MarkRules::attributeMarkProblem($attribute, $mark, $tag);
            if ($problem !== null) {
                $this->problemWithFix($line, $problem['message'], $problem['fix']);
                continue;
            }
            if (!$mark['keep'] && $replacing !== '') {
                $this->problemWithFix($line, "Un elemento no puede llevar {$replacing} y {$attribute} a la vez.", 'Deja uno de los dos: cada uno pone su propio elemento.');
                continue;
            }
            $replacing = $mark['keep'] ? $replacing : $attribute;
            $found[$attribute] = [$mark['value'] => (string) $element->getAttribute($attribute)];
            foreach ($mark['others'] as $written => $name) {
                if ($element->hasAttribute($written)) {
                    $found[$attribute][$name] = (string) $element->getAttribute($written);
                }
            }
        }
        if ($found === []) {
            return;
        }
        $replaced = MarkRules::replacedAttributes($tag, array_keys($found), $this->attributeMarks);
        foreach (array_keys($found) as $attribute) {
            foreach ([$attribute, ...array_keys($this->attributeMarks[$attribute]['others'])] as $written) {
                $element->removeAttribute($written);
            }
        }
        $clash = $replacing !== '' ? MarkRules::attributeMarkClash($replacing, $element->getAttributeNames()) : null;
        if ($clash !== null) {
            //Se queda en lista o ficha, para que lo suyo se siga comprobando.
            $this->problemWithFix($line, $clash['message'], $clash['fix']);
            foreach ($replaced as $name) {
                $element->removeAttribute($name);
            }
            $replacing = '';
        }
        foreach ($found as $attribute => $attributes) {
            $mark = $this->attributeMarks[$attribute];
            if (!$mark['keep']) {
                continue;
            }
            $this->attributeTextProblem($element, $mark['mark'], $line);
            //Copia del elemento, sin sus hijos: lleva su línea, que un elemento creado aquí no tendría.
            /** @var \Dom\Element $inner */
            $inner = $element->cloneNode(false);
            foreach ($inner->getAttributeNames() as $name) {
                $inner->removeAttribute($name);
            }
            //RETORNO-IGNORADO: Dom\Element::rename() no devuelve nada; si no puede, lanza.
            $inner->rename($inner->namespaceURI, $mark['mark']);
            foreach ($attributes as $name => $value) {
                $inner->setAttribute($name, $value);
            }
            $inner->append(...iterator_to_array($element->childNodes));
            $element->append($inner);
        }
        if ($replacing === '') {
            return;
        }
        $this->attributeTextProblem($element, $this->attributeMarks[$replacing]['mark'], $line);
        foreach ($replaced as $name) {
            $element->removeAttribute($name);
        }
        //RETORNO-IGNORADO: Dom\Element::rename() no devuelve nada; si no puede, lanza.
        $element->rename($element->namespaceURI, $this->attributeMarks[$replacing]['mark']);
        $this->written->offsetSet($element, $tag);
        foreach ($found[$replacing] as $name => $value) {
            $element->setAttribute($name, $value);
        }
    }

    /**
     * Una marca de solo texto sobre un elemento con etiquetas dentro: se perderían. En <pcs-text> solo lo dice CHECK, porque
     * los sitios ya importados pueden llevarlo.
     *
     * @param \Dom\Element $element
     * @param string $mark
     * @param int $line
     * @return void
     */
    private function attributeTextProblem(\Dom\Element $element, string $mark, int $line): void
    {
        if (MarkRules::content($mark) === MarkRules::CONTENT_TEXT && $element->firstElementChild !== null) {
            $this->problemWithFix($line, "<{$mark}> solo admite texto, y tiene etiquetas dentro.", 'Pon las etiquetas fuera: <strong><pcs-text key="…">texto</pcs-text></strong>.');
        }
    }

    /**
     * Las marcas por atributo de un elemento que está dentro de una <template>, donde ninguna se resuelve.
     *
     * @param \Dom\Element $element
     * @param \Closure(\Dom\Element):int $lineOf Cuesta: solo se pide si lleva alguna
     * @return bool Si lleva alguna: el elemento se quita, como una marca
     */
    private function attributeMarksInTemplate(\Dom\Element $element, \Closure $lineOf): bool
    {
        $found = false;
        foreach (array_keys($this->attributeMarks) as $attribute) {
            if ($element->hasAttribute($attribute)) {
                $this->problemWithFix($lineOf($element), "Dentro de una <template> no van marcas: {$attribute} no se resolvería en el sitio real.", 'Sácala de la <template>; dentro solo van HTML y {{campos}}.'); //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::moldLine
                $found = true;
            }
        }
        return $found;
    }

    /**
     * Las líneas (desde 1) con `<?`, `<%` o `<script language=php>`.
     *
     * @param string $html
     * @return int[]
     */
    public static function phpTagLines(string $html): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $html) ?: [] as $index => $line) {
            if (str_contains($line, '<?') || str_contains($line, '<%') || preg_match('/<script\b[^>]*\blanguage\s*=\s*["\']?php/i', $line) === 1) {
                $lines[] = $index + 1;
            }
        }
        return $lines;
    }

    /**
     * Las marcas sin contenido pasan a <meta data-pcs-mark="…">: un elemento desconocido en <head> lo cierra, y el
     * analizador mandaría al <body> todo lo que sigue. Se conservan los saltos de línea para no mover los números de línea.
     *
     * @param string $html
     * @return string|null Null si la expresión falla (preg_last_error)
     */
    public static function voidMarks(string $html): ?string
    {
        $names = array_values(array_filter(MarkRules::markNames(), fn (string $mark): bool => MarkRules::content($mark) === MarkRules::CONTENT_EMPTY));
        if ($names === []) {
            return $html;
        }
        //Posesivos: con «[^>]*?» y «\s*» solapados, «<pcs-meta» y 300.000 espacios tardaban 12 s y vaciaban la página.
        $pattern = '/<(' . implode('|', array_map(fn (string $n): string => preg_quote($n, '/'), $names)) . ')((?:\s[^>]*+)?)>(?:\s*+<\/\1\s*+>)?/i';
        $result = preg_replace_callback($pattern, function (array $match): string {
            //Los saltos que se quedan en los atributos ya cuentan: se añaden solo los que se quitaron.
            $attributes = rtrim($match[2], " \t\n\r\f/");
            $newLines = str_repeat("\n", substr_count($match[0], "\n") - substr_count($attributes, "\n"));
            return '<meta data-pcs-mark="' . mb_strtolower($match[1]) . '"' . $attributes . $newLines . '>';
        }, $html);
        return is_string($result) && preg_last_error() === \PREG_NO_ERROR ? $result : null;
    }

    /**
     * Las <pcs-part> del HTML sin convertir que están dentro de <svg>, <math> o <noscript>, por línea, con el problema de
     * cada una. Solo se relee si el HTML trae una parte y alguno de esos tres: si no, no cuesta nada.
     *
     * @param string $html
     * @param string $kind
     * @return array<int,string[]>
     */
    private static function misplacedParts(string $html, string $kind): array
    {
        if (!self::mayHaveMisplacedPart($html)) {
            return [];
        }
        if ($kind === self::KIND_PAGE) {
            $root = self::parse($html)->documentElement;
        } else {
            $root = self::parse('<!DOCTYPE html><html><head></head><body></body></html>')->body;
            if ($root !== null) {
                $root->innerHTML = $html;
            }
        }
        $misplaced = [];
        foreach ($root !== null ? iterator_to_array($root->getElementsByTagName('*')) : [] as $element) {
            if (mb_strtolower($element->localName) !== 'pcs-part') {
                continue;
            }
            $where = self::insideSvgOrMath($element) ? 'de <svg> ni de <math>' : (self::insideElement($element, ['noscript']) ? 'de <noscript>' : '');
            if ($where !== '') {
                $misplaced[$element->getLineNo() + 1][] = "<pcs-part> no puede ir dentro {$where}: sácala de ahí";
            }
        }
        return $misplaced;
    }

    /**
     * Si antes de alguna <pcs-part> queda abierto un <svg>, <math> o <noscript>, contado en el texto sin comentarios,
     * <script> ni <style>. Solo decide si releer: si se equivoca hacia el sí, relee de más.
     *
     * @param string $html
     * @return bool
     */
    private static function mayHaveMisplacedPart(string $html): bool
    {
        if (stripos($html, '<pcs-part') === false || preg_match('/<(?:svg|math|noscript)\b/i', $html) !== 1) {
            return false;
        }
        $text = (string) preg_replace(['/<!--.*?(?:-->|$)/s', '/<(script|style)\b.*?(?:<\/\1\s*>|$)/is'], '', $html);
        if (preg_match_all('/<pcs-part\b/i', $text, $parts, \PREG_OFFSET_CAPTURE) === 0) {
            return true;
        }
        foreach ($parts[0] as [, $offset]) {
            $before = substr($text, 0, (int) $offset);
            foreach (['svg', 'math', 'noscript'] as $tag) {
                if (preg_match_all('/<' . $tag . '\b/i', $before) > preg_match_all('/<\/' . $tag . '\s*>/i', $before)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Título y descripción del diseñador, y si la página trae pcs-meta (con o sin sus datos estructurados).
     *
     * @param \Dom\HTMLDocument $document
     * @param string $name
     * @return void
     */
    private function preparePage(\Dom\HTMLDocument $document, string $name): void
    {
        $this->seoMode = SiteRenderer::SEO_DEFAULT;
        $metas = self::recordMetas($document);
        if ($metas !== []) {
            //Con mb_trim(), como check.js: « publications» es publications, también con un espacio duro.
            $this->record = mb_trim((string) $metas[0]->getAttribute('content'));
            $this->recordLine = $metas[0]->getLineNo() + 1;
            if (count($metas) > 1) {
                $this->problemWithFix($metas[1]->getLineNo() + 1, 'Esta página declara dos veces de qué recurso es la ficha.', 'Deja una sola <meta name="pcs-record">.');
            }
            $frameworkPage = array_key_exists($name, PublicSite::FRAMEWORK_PAGES);
            $isNested = str_contains($name, '/');
            if ($isNested) {
                $this->problemWithFix($this->recordLine, 'Una página que está en una carpeta no puede ser la ficha de un recurso.', 'Llévala a la raíz de site/, como site/<nombre>.html.');
            }
            if ($frameworkPage) {
                $this->problemWithFix($this->recordLine, 'La portada y la página de contacto no pueden ser la ficha de un recurso.', 'Pon la meta pcs-record en una página propia.');
            }
            if ($this->record === '') {
                $this->recordEmptyProblem($this->recordLine);
            } elseif (!$frameworkPage && !$isNested && SiteSearch::isSearcher($this->record)) {
                $this->problemWithFix($this->recordLine, 'El buscador no tiene ficha: cada resultado ya lleva a su propia página.', "Quita la <meta name=\"pcs-record\" content=\"{$this->record}\">.");
            } elseif (!$frameworkPage && !$isNested && ResourceRegistry::get($this->record) === null) {
                //En la portada, en contacto o en una carpeta basta con el problema de arriba, como en check.js.
                $this->problem($this->recordLine, "la ficha pcs-record=\"{$this->record}\" pide un recurso que no existe" . self::knownResources());
            }
            //Es una orden para la importación, no del documento: no se sirve.
            foreach ($metas as $meta) {
                $meta->remove();
            }
        }
        $this->parent = $this->parentPage($document, $name);
        $head = $document->head;
        if ($head === null) {
            return;
        }
        $title = $head->getElementsByTagName('title')->item(0);
        $this->meta['title'] = $title !== null ? trim((string) $title->textContent) : '';
        foreach (iterator_to_array($document->getElementsByTagName('meta')) as $meta) {
            if ($meta->getAttribute('data-pcs-mark') === 'pcs-meta' && $this->seoMode === SiteRenderer::SEO_DEFAULT) {
                $this->seoMode = $meta->getAttribute('structured-data') === 'off' ? SiteRenderer::SEO_MARK_WITHOUT_STRUCTURED_DATA : SiteRenderer::SEO_MARK;
            }
            if (mb_strtolower((string) $meta->getAttribute('name')) === 'description') {
                $this->meta['description'] = trim((string) $meta->getAttribute('content'));
            }
        }
    }

    /**
     * Las <meta name="pcs-record"> de una página o de una parte, también fuera del <head> (se aceptan como si estuvieran
     * en él); las del contenido de una <template> no, que getElementsByTagName() no entra.
     *
     * @param \Dom\HTMLDocument|\Dom\Element $root Leído tras voidMarks(): una marca vacía en el <head> lo cerraría antes de tiempo
     * @return \Dom\Element[]
     */
    private static function recordMetas(\Dom\HTMLDocument|\Dom\Element $root): array
    {
        return self::namedMetas($root, MarkRules::RECORD_META);
    }

    /**
     * Las metas con ese nombre, comparado como en check.js y pcs.js: sin mayúsculas ni espacios alrededor, tampoco duros.
     *
     * @param \Dom\HTMLDocument|\Dom\Element $root
     * @param string $name En minúsculas
     * @return \Dom\Element[]
     */
    private static function namedMetas(\Dom\HTMLDocument|\Dom\Element $root, string $name): array
    {
        $metas = [];
        foreach (iterator_to_array($root->getElementsByTagName('meta')) as $meta) {
            if (mb_strtolower(mb_trim((string) $meta->getAttribute('name'))) === $name) {
                $metas[] = $meta;
            }
        }
        return $metas;
    }

    /**
     * La sección que dice una página con <meta name="pcs-parent">, comprobada; quita la meta, que no se sirve. Los mismos
     * casos y textos que checkParentMetas() de check.js. Una ficha no vale: ningún <pcs-link> puede ir a ella. Sin meta, la de
     * una página anidada es la más cercana de sus carpetas que exista como página.
     *
     * @param \Dom\HTMLDocument $document
     * @param string $name
     * @return string Vacía si no la dice o no vale
     */
    private function parentPage(\Dom\HTMLDocument $document, string $name): string
    {
        $metas = self::namedMetas($document, MarkRules::PARENT_META);
        if ($metas === []) {
            for ($parent = $name; str_contains($parent, '/');) {
                $parent = substr($parent, 0, (int) strrpos($parent, '/'));
                if (in_array($parent, $this->pages, true)) {
                    return $parent;
                }
            }
            return '';
        }
        if (count($metas) > 1) {
            $this->problemWithFix($metas[1]->getLineNo() + 1, 'Esta página declara dos veces cuál es su sección.', 'Deja una sola <meta name="pcs-parent">.');
        }
        //mb_trim(), como el trim() de check.js y pcs.js: un espacio duro pegado al nombre no cuenta.
        $parent = mb_trim((string) $metas[0]->getAttribute('content'));
        $line = $metas[0]->getLineNo() + 1;
        foreach ($metas as $meta) {
            $meta->remove();
        }
        if ($parent === '') {
            $this->problemWithFix($line, 'La meta pcs-parent no dice cuál es la sección de la página.', 'Escribe el nombre de su página, sin .html: <meta name="pcs-parent" content="news">.');
        } elseif ($parent === $name) {
            $this->problemWithFix($line, 'La sección de esta página es ella misma.', 'Nombra otra página, o quita la meta pcs-parent.');
        } elseif (!in_array($parent, $this->pages, true)) {
            $this->problemWithFix($line, "La sección de esta página es «{$parent}», una página que no existe.", 'Escribe el nombre de una página de site/, sin .html.');
        } elseif (in_array($parent, $this->records, true)) {
            $this->problemWithFix($line, "La sección de esta página es «{$parent}», la ficha de un recurso, y ningún enlace del menú puede ir a ella.", 'Nombra la página que lleva la lista de ese recurso.');
        } else {
            return $parent;
        }
        return '';
    }

    /**
     * Una meta pcs-record sin recurso.
     *
     * @param int $line
     * @return void
     */
    private function recordEmptyProblem(int $line): void
    {
        $this->problemWithFix($line, 'La meta pcs-record no dice de qué recurso es la ficha.', 'Escribe el recurso: <meta name="pcs-record" content="publications">.');
    }

    /**
     * De qué recurso dice ser la ficha una página: el content de cada <meta name="pcs-record">, en orden (vacío si no lo dice).
     *
     * @param string $html La página entera
     * @return string[] Vacío si no es una ficha
     */
    public static function declaredRecords(string $html): array
    {
        $document = self::parse(self::voidMarks($html) ?? $html);
        return array_map(fn (\Dom\Element $meta): string => mb_trim((string) $meta->getAttribute('content')), self::recordMetas($document));
    }

    /**
     * @param (callable(string): mixed)|null $parser
     * @return void
     */
    public static function parserForTesting(?callable $parser): void
    {
        self::$parserForTesting = $parser;
    }

    /**
     * Un HTML analizado. Sin memoria, el analizador solo avisa y devuelve false, y quien lo tomara por «no hay nada» daría por
     * buena una página sin mirarla: aquí es siempre una excepción.
     *
     * @param string $html
     * @return \Dom\HTMLDocument
     * @throws \RuntimeException
     */
    public static function parse(string $html): \Dom\HTMLDocument
    {
        try {
            $document = self::rawParse($html);
        } catch (\ErrorException) {
            $document = false; //En local, el aviso de PHP ya es una excepción.
        }
        if (!$document instanceof \Dom\HTMLDocument) {
            throw new \RuntimeException('una página o una parte del diseño gasta demasiada memoria al leerla. Lleva muchas etiquetas sin cerrar o demasiados elementos: que el diseñador la revise en CHECK.html.');
        }
        return $document;
    }

    /**
     * @param string $html
     * @return mixed El documento; false sin memoria, aunque PHP declare que no
     */
    private static function rawParse(string $html): mixed
    {
        return self::$parserForTesting !== null ? (self::$parserForTesting)($html) : \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
    }

    /**
     * Los recursos que lista una página en su propio HTML (data-pcs-list o <pcs-list resource>), sin repetir y ordenados;
     * las listas de sus partes no cuentan.
     *
     * @param string $html La página entera
     * @return string[]
     */
    public static function declaredLists(string $html): array
    {
        if (!str_contains($html, 'pcs-list')) {
            return [];
        }
        $document = self::parse(self::voidMarks($html) ?? $html);
        $resources = [];
        foreach ($document->querySelectorAll('pcs-list[resource], [' . MarkRules::LIST_ATTRIBUTE . ']') as $list) {
            /** @var \Dom\Element $list */
            $resource = trim((string) $list->getAttribute($list->localName === 'pcs-list' ? 'resource' : MarkRules::LIST_ATTRIBUTE));
            if ($resource !== '') {
                $resources[$resource] = true;
            }
        }
        $resources = array_keys($resources);
        sort($resources, \SORT_STRING);
        return $resources;
    }

    /**
     * Lo que el framework pone en toda página: <base>, charset y viewport si faltan, atributos del <html>, <head> y <body>.
     * Lo del diseñador que sustituye (SEO, favicon) se decide al servir: PublicSite::excludeGlobals() no se conoce aquí.
     *
     * @param \Dom\HTMLDocument $document
     * @return void
     */
    private function finishPage(\Dom\HTMLDocument $document): void
    {
        $html = $document->documentElement;
        if ($html !== null) {
            $html->setAttribute('lang', $this->slot([CompiledView::LANG]));
            $html->setAttribute('dlang', $this->slot([CompiledView::DEFAULT_LANG]));
            $designerAttributes = [];
            foreach (iterator_to_array($html->attributes) as $attribute) {
                if ($attribute->name === 'data-theme' || str_starts_with($attribute->name, 'data-loader-')) {
                    $designerAttributes[$attribute->name] = (string) $attribute->value;
                    $html->removeAttribute($attribute->name);
                }
            }
            $html->setAttribute($this->htmlMarker(), '');
            $this->htmlAttributesSlot = $this->slot([CompiledView::HTML_ATTRIBUTES, $designerAttributes]);
        }
        $head = $document->head;
        $body = $document->body;
        if ($head !== null) {
            foreach (iterator_to_array($head->children) as $node) {
                $kind = SiteRenderer::designerHeadKind($node->localName, (string) $node->getAttribute('name'), (string) $node->getAttribute('property'), (string) $node->getAttribute('rel'), (string) $node->getAttribute('hreflang'), (string) $node->getAttribute('type'));
                if ($kind !== null) {
                    $this->replaceByDesignerHead($document, $node, $kind);
                }
            }
            foreach (iterator_to_array($document->getElementsByTagName('script')) as $script) {
                if ($script->isConnected && SiteRenderer::designerHeadKind('script', '', '', '', '', (string) $script->getAttribute('type')) !== null) {
                    $this->replaceByDesignerHead($document, $script, SiteRenderer::DESIGNER_STRUCTURED_DATA);
                }
            }
            $base = $document->createElement('base');
            $base->setAttribute('href', $this->slot([CompiledView::BASE]));
            $head->prepend($base);
            $hasCharset = false;
            $hasViewport = false;
            foreach (iterator_to_array($head->getElementsByTagName('meta')) as $meta) {
                $hasCharset = $hasCharset || $meta->hasAttribute('charset') || mb_strtolower(trim((string) $meta->getAttribute('http-equiv'))) === 'content-type';
                $hasViewport = $hasViewport || mb_strtolower(trim((string) $meta->getAttribute('name'))) === 'viewport';
            }
            if (!$hasViewport) {
                $viewport = $document->createElement('meta');
                $viewport->setAttribute('name', 'viewport');
                $viewport->setAttribute('content', 'width=device-width, initial-scale=1');
                $base->after($viewport);
            }
            if (!$hasCharset) {
                $charset = $document->createElement('meta');
                $charset->setAttribute('charset', 'utf-8');
                $head->prepend($charset);
            }
            if ($this->meta['css'] === []) {
                $head->append($document->createComment($this->commentSlot([CompiledView::CSS])));
            }
            $head->append($document->createComment($this->commentSlot([CompiledView::HEAD, $this->seoMode])));
        }
        if ($body !== null) {
            $body->prepend($document->createComment($this->commentSlot([CompiledView::BODY_START])));
            if ($this->meta['js'] === []) {
                $body->append($document->createComment($this->commentSlot([CompiledView::JS])));
            }
            $body->append($document->createComment($this->commentSlot([CompiledView::BODY_END])));
        }
    }

    /**
     * Un elemento del diseñador que el framework puede sustituir: queda como una llamada que, al servir, lo pinta o no.
     *
     * @param \Dom\HTMLDocument $document
     * @param \Dom\Element $element
     * @param string $kind
     * @return void
     */
    private function replaceByDesignerHead(\Dom\HTMLDocument $document, \Dom\Element $element, string $kind): void
    {
        $markup = $this->argumentPieces($document->saveHtml($element));
        $element->replaceWith($document->createComment($this->commentSlot([CompiledView::DESIGNER_HEAD, $kind, $markup, $this->seoMode])));
    }

    /**
     * El atributo provisional del <html> que se cambia, ya serializado, por los atributos que se deciden al servir.
     *
     * @return string
     */
    private function htmlMarker(): string
    {
        return "data-pcs-html-{$this->nonce}";
    }

    /**
     * Recorre los hijos: reescribe URLs, saca los estáticos del diseñador y convierte cada marca.
     *
     * @param \Dom\Element $parent
     * @param string $kind
     * @param string $name
     * @return void
     */
    private function walk(\Dom\Element $parent, string $kind, string $name): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if (!$node instanceof \Dom\Element) {
                if ($node instanceof \Dom\Text && $parent->localName === 'style') {
                    $node->data = $this->rewriteCssUrls($node->data);
                }
                continue;
            }
            $markName = self::markName($node);
            $written = $this->written->offsetExists($node) ? $this->written->offsetGet($node) : null;
            $this->noteListFilter($node, $written ?? $markName);
            if (str_starts_with($markName, 'pcs-')) {
                if ($written !== null) {
                    $this->noteListControl($node, $written);
                }
                $this->mark($node, $markName, $kind, $name);
                continue;
            }
            $this->noteListControl($node, $node->localName);
            //Como las marcas: el navegador lee <svg>, <math> y <noscript> distinto que la importación (T17).
            foreach ([MarkRules::RECORD_ATTRIBUTE, MarkRules::LIST_ATTRIBUTE] as $attribute) {
                $where = $node->hasAttribute($attribute) ? (self::enclosingTag($node, ['svg', 'math']) ?? self::enclosingTag($node, ['noscript'])) : null;
                if ($where !== null) {
                    $this->problemWithFix($node->getLineNo() + 1, "{$attribute} está dentro de <{$where}>: el navegador lo lee distinto que la importación.", 'Sácalo de ahí.');
                }
            }
            if ($node->hasAttribute(MarkRules::RECORD_ATTRIBUTE) && $node->hasAttribute(MarkRules::LIST_ATTRIBUTE)) {
                //Ni lista ni ficha: el contenedor se queda como está, con su <template> sin pintar.
                $this->problemWithFix($node->getLineNo() + 1, 'Un elemento no puede ser lista y ficha a la vez.', 'Usa data-pcs-list o data-pcs-record, no los dos.');
                //Cuenta como elemento de la ficha, como en check.js: el problema es este, no que falte.
                $this->recordElements++;
                $this->rewriteUrls($node);
                $this->walk($node, $kind, $name);
                continue;
            }
            if ($node->hasAttribute(MarkRules::RECORD_ATTRIBUTE)) {
                $this->attributeRecord($node, $kind, $name);
                continue;
            }
            if ($node->hasAttribute(MarkRules::LIST_ATTRIBUTE)) {
                $this->attributeList($node, $kind, $name);
                continue;
            }
            if ($this->extractAsset($node)) {
                continue;
            }
            $this->rewriteUrls($node);
            if ($node->localName === 'template') {
                $said = count($this->problems);
                $this->rewriteTemplate($node, 0, 1, $this->sourceOf($node), fn (): int => $node->getLineNo() + 1);
                if ($this->checkedMolds->offsetExists($node)) {
                    array_splice($this->problems, $said);
                }
            } else {
                $this->walk($node, $kind, $name);
            }
        }
    }

    /**
     * El contenido de una <template> que no es la de pcs-list: walk() no lo ve. Solo se reescriben sus URL (con el <base>
     * del framework, una relativa daría 404); no se extrae ningún estático y una marca ahí es error, como en el kit (check.js).
     *
     * @param \Dom\Element $template
     * @param int $lineOffset La línea (desde 0) donde empieza el documento de $template en el HTML del diseñador
     * @param int $depth El nivel de anidamiento de $template (1 la de fuera)
     * @param \Closure():(array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}|null) $source Lo de dentro, en el texto
     * @param \Closure():int $ownLine La línea de $template en el texto
     * @return void
     */
    private function rewriteTemplate(\Dom\Element $template, int $lineOffset, int $depth, \Closure $source, \Closure $ownLine): void
    {
        $offset = $lineOffset + $template->getLineNo();
        if ($depth > self::TEMPLATE_DEPTH_LIMIT) {
            $this->problem($ownLine(), 'hay más de ' . self::TEMPLATE_DEPTH_LIMIT . ' <template> anidadas: lo de dentro no se revisa ni se reescribe'); //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::moldLine
            return;
        }
        $inner = (string) $template->innerHTML;
        if (preg_match('/(?:src|href|poster|srcset|formaction)=|<form\s|url\(|pcs-/i', $inner) !== 1) {
            return;
        }
        $body = self::templateContainer($inner);
        if ($body === null || !self::rereadMatches($body, $inner, true)) {
            $this->problem($ownLine(), 'una <template> cuyo contenido no se puede releer sin cambiarlo: se deja como está y sus URL no se reescriben'); //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::moldLine
            return;
        }
        $written = iterator_to_array($body->getElementsByTagName('*'), false);
        $places = self::placesOf($written);
        $around = $this->moldSource;
        $lineOf = function (\Dom\Element $element) use ($places, $offset, $source): int {
            $this->moldSource = $source;
            return $this->moldLine($places, $element, $offset);
        };
        foreach ($written as $element) {
            if (!$element->isConnected) {
                continue;
            }
            $markName = self::markName($element);
            if (str_starts_with($markName, 'pcs-')) {
                $this->problem($lineOf($element), "Dentro de una <template> no van marcas: <{$markName}> no se resolvería en el sitio real; se quita"); //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::moldLine
                $element->remove();
                continue;
            }
            if ($this->attributeMarksInTemplate($element, $lineOf)) {
                $element->remove();
                continue;
            }
            $this->rewriteUrlsAt($element, $lineOf);
            if ($element->localName === 'style') {
                $element->textContent = $this->rewriteCssUrls((string) $element->textContent);
            } elseif ($element->localName === 'template') {
                $this->moldSource = $source;
                $this->rewriteTemplate($element, $offset, $depth + 1, $this->moldSourceOf($places, $element), fn (): int => $lineOf($element)); //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::moldLine
            }
        }
        $this->moldSource = $around;
        $template->innerHTML = self::innerHTMLToReparse($body);
    }

    /**
     * El nombre de marca de un elemento: el suyo, o el de la marca vacía que voidMarks() dejó como <meta data-pcs-mark>.
     *
     * @param \Dom\Element $element
     * @return string
     */
    private static function markName(\Dom\Element $element): string
    {
        return $element->localName === 'meta' && $element->hasAttribute('data-pcs-mark') ? (string) $element->getAttribute('data-pcs-mark') : $element->localName;
    }

    /**
     * El contenido de una <template> leído aparte, en el contexto que pide su primera etiqueta: en un <body>, el analizador
     * tiraría <tr>, <td>, <thead>… Los espacios y comentarios de delante no cuentan, pero se quedan en el contenido. Sin
     * saltos de línea añadidos, para que las líneas del contenido no se muevan.
     *
     * @param string $inner
     * @return \Dom\Element|null El elemento cuyo innerHTML es el contenido releído
     */
    private static function templateContainer(string $inner): ?\Dom\Element
    {
        $first = preg_match('/^(?:\s++|<!--(?:[^-]++|-(?!->))*+-->)*+<([a-z][a-z0-9]*+)/i', $inner, $match) === 1 ? mb_strtolower($match[1]) : '';
        $wrappers = match (true) {
            in_array($first, ['td', 'th'], true) => ['table', 'tbody', 'tr'],
            $first === 'tr' => ['table', 'tbody'],
            $first === 'col' => ['table', 'colgroup'],
            in_array($first, ['thead', 'tbody', 'tfoot', 'caption', 'colgroup'], true) => ['table'],
            default => [],
        };
        $open = implode('', array_map(fn (string $tag): string => "<{$tag}>", $wrappers));
        $close = implode('', array_map(fn (string $tag): string => "</{$tag}>", array_reverse($wrappers)));
        $container = self::parse('<!DOCTYPE html><html><head></head><body>' . $open . $inner . $close . '</body></html>')->body;
        foreach ($wrappers as $tag) {
            $container = $container?->firstElementChild;
            if ($container === null || $container->localName !== $tag) {
                return null;
            }
        }
        return $container;
    }

    /**
     * Los <pre>, <textarea> y <listing> (HTML) de $body, sin entrar en sus <template>: a su contenido el analizador le
     * quita un salto de línea inicial.
     *
     * @param \Dom\Element $body
     * @return \Dom\Element[]
     */
    private static function leadingNewLineElements(\Dom\Element $body): array
    {
        $elements = [];
        foreach (iterator_to_array($body->getElementsByTagName('*')) as $element) {
            if (in_array($element->localName, ['pre', 'textarea', 'listing'], true) && $element->namespaceURI === 'http://www.w3.org/1999/xhtml') {
                $elements[] = $element;
            }
        }
        return $elements;
    }

    /**
     * El HTML ya serializado con otro salto de línea donde el contenido de un <pre>, <textarea> o <listing> empieza por uno: el
     * navegador quita el primero, y el diseñador se quedaría sin su línea en blanco. También dentro de las <template>.
     *
     * @param string $html Lo que da el serializador: los valores de los atributos, entre comillas dobles
     * @return string
     */
    private static function withLeadingNewLines(string $html): string
    {
        if (preg_match('/<(?:pre|textarea|listing)[\s>]/i', $html) !== 1) {
            return $html;
        }
        //Con un cursor y no con un patrón para todo: un <script> grande agotaría pcre.backtrack_limit, y se perdería sin decirlo.
        $result = '';
        $copied = 0;
        $at = 0;
        while (($at = strpos($html, '<', $at)) !== false) {
            if (substr_compare($html, '<!--', $at, 4) === 0) {
                $end = strpos($html, '-->', $at + 4);
                $at = $end !== false ? $end + 3 : strlen($html);
                continue;
            }
            //La etiqueta entera: un «>» dentro del valor de un atributo no la cierra.
            if (preg_match('/\G<([a-z][^\s>]*+)(?:[^">]++|"[^"]*+")*+>/i', $html, $match, 0, $at) !== 1) {
                $at++;
                continue;
            }
            $at += strlen($match[0]);
            $tag = strtolower($match[1]);
            //El texto crudo se pasa de largo: un «<pre>» de ahí no es una etiqueta.
            if (in_array($tag, ['script', 'style', 'xmp', 'iframe', 'noembed', 'noframes'], true)) {
                $end = stripos($html, "</{$tag}", $at);
                $at = $end !== false ? $end : strlen($html);
            } elseif (in_array($tag, ['pre', 'textarea', 'listing'], true) && ($html[$at] ?? '') === "\n") {
                $result .= substr($html, $copied, $at - $copied) . "\n";
                $copied = $at;
            }
        }
        return $result . substr($html, $copied);
    }

    /**
     * El innerHTML de $body para asignarlo a una <template>, que lo vuelve a analizar: delante del contenido de cada
     * <pre>, <textarea> y <listing> va el salto que ese análisis quita, y lo que queda es el mismo contenido.
     *
     * @param \Dom\Element $body
     * @return string
     */
    private static function innerHTMLToReparse(\Dom\Element $body): string
    {
        $added = [];
        foreach (self::leadingNewLineElements($body) as $element) {
            $newLine = $element->ownerDocument?->createTextNode("\n");
            if ($newLine !== null) {
                $element->prepend($newLine);
                $added[] = $newLine;
            }
        }
        $html = $body->innerHTML;
        foreach ($added as $newLine) {
            $newLine->remove();
        }
        return $html;
    }

    /**
     * Si $body, releído de $inner, dice lo mismo que $inner. Solo se tolera lo que impone la norma HTML: el analizador
     * quita UN salto de línea justo tras la etiqueta de apertura de <pre>, <textarea> y <listing> (HTML), y el serializador
     * no lo repone. Cualquier otro byte distinto, o un salto en otro sitio, es contenido perdido. Las <template> de dentro
     * no se miran por dentro: un <pre> ahí sigue dando la diferencia.
     *
     * @param \Dom\Element $body
     * @param string $inner
     * @param bool $restore Si se repone en $body el salto quitado, para que se serialice con los mismos bytes que $inner
     * @return bool
     */
    private static function rereadMatches(\Dom\Element $body, string $inner, bool $restore): bool
    {
        $elements = self::leadingNewLineElements($body);
        if ($elements === []) {
            return $body->innerHTML === $inner;
        }
        //Un atributo propio, el último de cada uno, marca dónde acaba su etiqueta de apertura en lo serializado.
        $marker = 'data-pcsnl' . bin2hex(random_bytes(6));
        foreach ($elements as $index => $element) {
            $element->setAttribute($marker, (string) $index);
        }
        $chunks = preg_split('/ ' . $marker . '="(\d++)">/', $body->innerHTML, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($elements as $element) {
            $element->removeAttribute($marker);
        }
        $position = 0;
        $lost = [];
        $last = count($chunks) - 1;
        foreach ($chunks as $index => $chunk) {
            if ($index % 2 === 1) {
                if (substr($inner, $position, 1) === "\n") {
                    $lost[] = $elements[(int) $chunk];
                    $position++;
                }
                continue;
            }
            $expected = $index < $last ? $chunk . '>' : $chunk;
            if (substr($inner, $position, strlen($expected)) !== $expected) {
                return false;
            }
            $position += strlen($expected);
        }
        if ($chunks === [] || $position !== strlen($inner)) {
            return false;
        }
        if (!$restore) {
            return true;
        }
        foreach ($lost as $element) {
            $element->prepend("\n");
        }
        return $body->innerHTML === $inner;
    }

    /**
     * Una marca: si está mal, se quita y queda el problema; si está bien, se cambia por la llamada a su pintor.
     *
     * @param \Dom\Element $element
     * @param string $markName
     * @param string $kind
     * @param string $name
     * @return void
     */
    private function mark(\Dom\Element $element, string $markName, string $kind, string $name): void
    {
        $line = $element->getLineNo() + 1;
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            if ($attribute->name !== 'data-pcs-mark') {
                $attributes[$attribute->name] = (string) $attribute->value;
            }
        }
        $problems = [];
        if (!MarkRules::isKnown($markName) && !MarkRegistry::has($markName)) {
            $problems[] = "<{$markName}> no es una marca conocida (" . implode(', ', MarkRules::markNames()) . ')';
        }
        $problems = array_merge($problems, MarkRules::attributeProblems($markName, $attributes));
        $content = [];
        $template = null;
        if ($problems === []) {
            $problems = $this->markReferenceProblems($markName, $attributes, $kind, $name);
        }
        if ($problems === [] && $markName === 'pcs-link' && in_array($attributes['page'] ?? '', $this->records, true)) {
            $this->recordLinkProblem($line);
            $element->remove();
            return;
        }
        $contentType = MarkRules::content($markName);
        if ($problems === [] && $contentType === MarkRules::CONTENT_TEMPLATE && self::insideSvgOrMath($element)) {
            $problems[] = "<{$markName}> no puede ir dentro de <svg> ni de <math>: sácala de ahí";
        }
        //Vista antes de voidMarks(): convertida en <meta>, una parte se saldría del <svg> o el <math> sin avisar.
        if ($problems === [] && $markName === 'pcs-part' && ($this->misplacedParts[$line] ?? []) !== []) {
            $problems[] = (string) array_shift($this->misplacedParts[$line]);
        }
        //Lo que pinta datos o HTML de otro archivo: el navegador lee un <noscript> como texto, la importación no.
        if ($problems === [] && in_array($markName, ['pcs-list', 'pcs-part'], true) && self::insideElement($element, ['noscript'])) {
            $problems[] = "<{$markName}> no puede ir dentro de <noscript>: sácala de ahí";
        }
        if ($problems === [] && $markName === 'pcs-part' && self::insideSvgOrMath($element)) {
            $problems[] = "<{$markName}> no puede ir dentro de <svg> ni de <math>: sácala de ahí";
        }
        if ($problems === [] && $contentType === MarkRules::CONTENT_TEMPLATE) {
            foreach ($element->children as $child) {
                if ($child->localName === 'template') {
                    $template = $child;
                    break;
                }
            }
            if ($template === null) {
                $problems[] = "<{$markName}> necesita dentro una <template> con lo que se repite";
            } else {
                $mold = $this->templateContent($template, $attributes['resource'] ?? '', $line);
                if ($mold === null) {
                    //Su causa ya está dicha, con su línea.
                    $element->remove();
                    return;
                }
                $content = $mold;
            }
        }
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->problem($line, $problem . ': se pinta vacía');
            }
            $element->remove();
            return;
        }

        if ($this->written->offsetExists($element) && $element->hasAttribute(MarkRules::listRules()['more']) && self::isHiddenMore($element, $this->written->offsetGet($element))) {
            //Después de revisar los del diseñador: hidden no es un atributo que él pueda poner en una marca.
            $attributes['hidden'] = '';
            $attributes[MarkRules::HIDDEN_ATTRIBUTE] = '';
        }
        $style = [];
        if ($this->written->offsetExists($element) && array_key_exists('style', $attributes)) {
            //En <pcs-…> las url() de style se quedan como estaban: así salen en los sitios ya importados.
            $style = $this->argumentPieces($this->rewriteCssUrls($attributes['style']));
            //Vacío, no diría que el style va el primero.
            $style = $style !== [] ? $style : [''];
        }
        if (array_key_exists(MarkRules::HIDDEN_ATTRIBUTE, $attributes)) {
            $style[] = MarkRules::HIDDEN_STYLE;
        }

        if ($contentType === MarkRules::CONTENT_INLINE || $contentType === MarkRules::CONTENT_ANY) {
            $this->opened++;
            if ($this->opened === CompiledView::MAX_OPENED + 1) {
                $this->problemWithFix($line, 'Aquí hay más de ' . CompiledView::MAX_OPENED . ' marcas abiertas, una dentro de otra: no se pintaría nada.', 'Cierra las que se quedaron abiertas (por ejemplo, un <pcs-link> sin su </pcs-link>).');
            }
            $this->walk($element, $kind, $name);
            $this->opened--;
            $start = $element->ownerDocument?->createComment($this->commentSlot([CompiledView::OPEN]));
            $end = $element->ownerDocument?->createComment($this->commentSlot([CompiledView::CLOSE, $markName, $attributes, $style]));
            if ($start !== null && $end !== null) {
                $element->before($start, ...iterator_to_array($element->childNodes));
                $element->replaceWith($end);
            }
            return;
        }
        if ($contentType === MarkRules::CONTENT_TEXT) {
            $text = (string) $element->textContent;
            $content = $this->argumentPieces(trim($text));
            if ($markName === 'pcs-text') {
                //Fuera de la marca: con ellos dentro, el texto no casaría con su traducción.
                $before = substr($text, 0, strspn($text, self::TRIMMED));
                $element->before($before);
                $element->after($before !== $text ? substr($text, strlen(rtrim($text))) : '');
            }
        }
        $comment = $element->ownerDocument?->createComment($this->commentSlot([CompiledView::MARK, $markName, $attributes, $style, $content]));
        if ($comment !== null) {
            $element->replaceWith($comment);
        }
    }

    /**
     * Los recursos que hay, para decirlo detrás de «no existe».
     *
     * @return string
     */
    private static function knownResources(): string
    {
        $names = array_keys(ResourceRegistry::all());
        return $names !== [] ? ' (' . implode(', ', $names) . ')' : ': este proyecto no tiene ninguno registrado';
    }

    /**
     * Lo que una marca nombra y tiene que existir: la parte, la página, el recurso, la imagen de marca, la acción.
     *
     * @param string $markName
     * @param array<string,string> $attributes
     * @param string $kind
     * @param string $name
     * @return string[]
     */
    private function markReferenceProblems(string $markName, array $attributes, string $kind, string $name): array
    {
        switch ($markName) {
            case 'pcs-part':
                $part = $attributes['name'] ?? '';
                if (!in_array($part, $this->parts, true)) {
                    return ["<pcs-part name=\"{$part}\"> pide parts/{$part}.html, que no existe"];
                }
                if ($kind === self::KIND_PART && $part === $name) {
                    return ["la parte «{$name}» se incluye a sí misma"];
                }
                $this->meta['parts'][] = $part;
                return [];
            case 'pcs-link':
                $page = $attributes['page'] ?? '';
                //El texto de check.js: vale también para data-pcs-link, y pages/ es del sitio instalado, no del paquete.
                return in_array($page, $this->pages, true) ? [] : ["el enlace va a la página «{$page}», que no existe"];
            case 'pcs-list':
                $resource = $attributes['resource'] ?? '';
                return ResourceRegistry::get($resource) !== null ? [] : ["<pcs-list resource=\"{$resource}\"> pide un recurso que no existe" . self::knownResources()];
            case 'pcs-image':
                $brand = $attributes['brand'] ?? '';
                $this->meta['usesImage'] = true;
                return in_array($brand, MarkRegistry::brandNames(), true) ? [] : ["<pcs-image brand=\"{$brand}\"> no es una imagen de marca (" . implode(', ', MarkRegistry::brandNames()) . ')'];
            case 'pcs-form':
                $action = $attributes['action'] ?? '';
                if (!FormActionRegistry::has($action)) {
                    return ["<pcs-form action=\"{$action}\"> pide una acción que no existe (" . implode(', ', FormActionRegistry::names()) . ')'];
                }
                $this->meta['formActions'][] = $action;
                return [];
        }
        return [];
    }

    /**
     * La <template> de un pcs-list en piezas: sus URLs reescritas, cada {{campo}} comprobado contra el recurso,
     * sin marcas dentro (no se pintarían) y nunca en un sitio donde el escapado HTML no basta.
     *
     * @param \Dom\Element $template
     * @param string $resource
     * @param int $line
     * @param bool $record Si es el molde de una ficha (data-pcs-record): solo ahí un campo html sale sin escapar ({{!campo}})
     * @return list<string|list<mixed>>|null Null si un {{campo}} está donde checkMold() no lo admite, también en una <template> de dentro, si se pasa el tope de anidamiento o si, releído, un {{campo}} no acaba en un texto o en un valor: la marca no se pinta
     */
    private function templateContent(\Dom\Element $template, string $resource, int $line, bool $record = false): ?array
    {
        //En el contexto que pide su primera etiqueta: en un <body>, una fila de tabla perdería <tr> y <td>.
        $body = self::templateContainer((string) $template->innerHTML);
        if ($body === null) {
            $body = self::parse('<!DOCTYPE html><html><head></head><body></body></html>')->body;
            if ($body === null) {
                return [];
            }
            $body->innerHTML = $template->innerHTML;
        }
        //innerHTML ya viene normalizado: cualquier diferencia es contenido perdido o movido, no forma (rereadMatches()).
        $this->moldIsRecord = $record;
        $this->moldSource = $this->sourceOf($template);
        if (!self::rereadMatches($body, (string) $template->innerHTML, true)) {
            $this->problem($line, 'la <template> de ' . ($record ? MarkRules::RECORD_ATTRIBUTE : 'pcs-list') . ' no se puede releer sin cambiarla: perdería texto o etiquetas fuera de su sitio');
        }
        if (!$this->checkMold($body, $template->getLineNo(), $line, 1)) {
            return null;
        }
        //El pintor lo pega en la página y el navegador lo vuelve a analizar: sin el salto añadido, un <pre> perdería el suyo.
        $html = self::innerHTMLToReparse($body);
        //La red por debajo de checkMold(): un {{campo}} que, releído, no acaba en un texto ni en un valor no se pinta.
        if (!self::fieldsLandInValues($html)) {
            $this->problem($line, 'un {{campo}} de la <template> de pcs-list no acaba en un texto ni en el valor de un atributo: la lista no se pinta');
            return null;
        }
        $contract = ResourceRegistry::get($resource);
        //Con lo que rewriteUrl() guardó en sus marcas («assets/{{x}}», «#{{x}}»): un {{!x}} o un campo html escondido ahí
        //también se ve.
        $fields = preg_match_all('/\{\{\s*+@?([^}\s]*+)\s*+\}\}/', $this->withSlotSources($html), $matches) > 0 ? array_unique($matches[1]) : [];
        $fieldLines = null;
        foreach ($fields as $field) {
            if ($contract === null || !array_key_exists($field, $contract->fields)) {
                $this->problem(($fieldLines ??= $this->moldFieldLines())[$field] ?? $line, "{{{$field}}} no es un campo del recurso «{$resource}» (" . implode(', ', $contract !== null ? array_keys($contract->fields) : []) . '): sale vacío');
            }
        }
        $htmlFields = $contract !== null ? array_map('strval', array_keys(array_filter($contract->fields, fn (array $field): bool => $field['type'] === ResourceContract::TYPE_HTML))) : [];
        if ($htmlFields !== []) {
            if ($record) {
                self::rawHtmlFields($body, $htmlFields);
                $html = self::innerHTMLToReparse($body);
            }
            //Lo que queda como {{campo}} o {{@campo}} de un campo html no es el único contenido de un elemento de una ficha.
            foreach ($htmlFields as $field) {
                if (preg_match('/\{\{\s*+@?' . preg_quote($field, '/') . '\s*+\}\}/', $this->withSlotSources($html)) !== 1) {
                    continue;
                }
                if ($record) {
                    $this->problemWithFix(($fieldLines ??= $this->moldFieldLines())[$field] ?? $line, "El campo «{{{$field}}}» lleva HTML: solo puede ser el único contenido de un elemento.", "Ponlo solo dentro de un elemento: <div>{{{$field}}}</div>.");
                } else {
                    $this->problemWithFix(($fieldLines ??= $this->moldFieldLines())[$field] ?? $line, "El campo «{{{$field}}}» lleva HTML y no se pinta en una lista.", 'Úsalo en la ficha, no en el molde de la lista.');
                }
            }
        }
        return $this->argumentPieces($html);
    }

    /**
     * Cada campo html que es el único contenido de texto de un elemento del molde pasa a {{!campo}}, el único que el pintor
     * deja sin escapar. Ni en un texto crudo (<textarea>, <title>, RAW_CONTEXT_ELEMENTS) ni dentro de <svg> o <math>.
     *
     * @param \Dom\Element $body
     * @param string[] $fields
     * @return void
     */
    private static function rawHtmlFields(\Dom\Element $body, array $fields): void
    {
        $pattern = '/^(\s*+)\{\{\s*+(' . implode('|', array_map(fn (string $field): string => preg_quote($field, '/'), $fields)) . ')\s*+\}\}(\s*+)$/D';
        $raw = array_merge(['script', 'style', 'textarea', 'title'], self::RAW_CONTEXT_ELEMENTS);
        //<template>{{content}}</template>: el contenedor data-pcs-record es entonces el elemento del que es el único contenido.
        $alone = $body->firstChild;
        if ($body->childNodes->length === 1 && $alone instanceof \Dom\Text && preg_match($pattern, $alone->data, $match) === 1) {
            $alone->data = $match[1] . '{{!' . $match[2] . '}}' . $match[3];
            return;
        }
        foreach (iterator_to_array($body->getElementsByTagName('*')) as $element) {
            $text = $element->firstChild;
            if ($element->childNodes->length !== 1 || !$text instanceof \Dom\Text || in_array(mb_strtolower($element->localName), $raw, true) || self::insideSvgOrMath($element)) {
                continue;
            }
            if (preg_match($pattern, $text->data, $match) === 1) {
                $text->data = $match[1] . '{{!' . $match[2] . '}}' . $match[3];
            }
        }
    }

    /**
     * Una ficha por atributo (data-pcs-record): el contenedor del diseñador se queda con sus atributos y su contenido, y
     * su <template> hija directa, con las mismas comprobaciones que el molde de data-pcs-list, se cambia por el registro
     * relleno. Solo en la página que es la ficha de ese recurso; si algo falla, el contenedor se queda tal cual.
     *
     * @param \Dom\Element $element
     * @param string $kind
     * @param string $name
     * @return void
     */
    private function attributeRecord(\Dom\Element $element, string $kind, string $name): void
    {
        $line = $element->getLineNo() + 1;
        $resource = (string) $element->getAttribute(MarkRules::RECORD_ATTRIBUTE);
        $this->recordElements++;
        $this->rewriteUrls($element);
        $template = null;
        //La primera <template> que no es la del vacío (data-pcs-empty) ni la de antes de buscar, como en check.js y pcs.js.
        ['empty' => $empty, 'initial' => $initial] = MarkRules::listRules();
        foreach ($element->children as $child) {
            if ($child->localName === 'template' && !$child->hasAttribute($empty) && !$child->hasAttribute($initial)) {
                $template = $child;
                break;
            }
        }
        $checked = null;
        if ($kind === self::KIND_PART) {
            $this->problemWithFix($line, 'data-pcs-record no puede ir en una parte: una parte se pinta en todas las páginas.', 'Llévalo a la página de la ficha.');
        } elseif ($resource !== $this->record && SiteSearch::isSearcher($resource)) {
            $this->problemWithFix($line, 'El buscador no tiene ficha: cada resultado ya lleva a su propia página.', "Quita data-pcs-record=\"{$resource}\".");
        } elseif ($resource !== $this->record) {
            $this->problemWithFix($line, "data-pcs-record=\"{$resource}\" solo puede ir en la página que es la ficha de «{$resource}».", "Añade <meta name=\"pcs-record\" content=\"{$resource}\"> en su <head>, o quita el atributo.");
        } elseif ($template === null) {
            $this->problemWithFix($line, "El elemento data-pcs-record=\"{$resource}\" no tiene una <template> dentro: es el molde con el que se pinta la ficha.", 'Pon dentro una <template> con los {{campos}}.');
        } elseif (ResourceRegistry::get($resource) !== null) {
            //Un recurso que no existe ya lo dice la meta (preparePage()).
            $mold = $this->templateContent($template, $resource, $line, true);
            $this->moldIsRecord = false;
            $call = $mold !== null ? $element->ownerDocument?->createComment($this->commentSlot([CompiledView::RECORD, $resource, $mold])) : null;
            if ($call !== null) {
                $template->replaceWith($call);
            } else {
                //Ya revisado como molde: walk() lo volvería a revisar como <template> suelta y repetiría cada problema.
                $checked = $element->ownerDocument?->createComment('');
            }
        }
        if ($checked !== null && $template !== null) {
            $template->replaceWith($checked);
            $this->walk($element, $kind, $name);
            $checked->replaceWith($template);
            return;
        }
        $this->walk($element, $kind, $name);
    }

    /**
     * Una lista (data-pcs-list o <pcs-list>) dentro del molde de una ficha.
     *
     * @param int $line
     * @return void
     */
    private function recordListProblem(int $line): void
    {
        $this->problemWithFix($line, 'Hay una lista dentro del molde de una ficha: el molde pinta un solo registro.', 'Saca la lista del molde.');
    }

    /**
     * Un data-pcs-record dentro del molde de una lista o de otra ficha.
     *
     * @param int $line
     * @return void
     */
    private function recordInMoldProblem(int $line): void
    {
        $this->problemWithFix($line, 'data-pcs-record no puede ir dentro del molde de una lista ni de otra ficha.', 'Sácalo del molde.');
    }

    /**
     * Un enlace a la página que es la ficha de un recurso: sin el registro, no tiene qué pintar.
     *
     * @param int $line
     * @return void
     */
    private function recordLinkProblem(int $line): void
    {
        $this->problemWithFix($line, 'Un enlace a la ficha de un recurso no lleva a ningún registro.', 'Enlaza la ficha desde una lista, con {{url}}.');
    }

    /**
     * Lo de dentro de un molde de pcs-list (o de una <template> dentro de él): fuera las marcas, sus URL reescritas y cada
     * {{campo}} comprobado. getElementsByTagName() no entra en una <template>, y el pintor sí cambia sus {{campo}}: cada
     * una se relee y se comprueba igual (moldTemplate()).
     *
     * @param \Dom\Element $body
     * @param int $offset La línea (desde 0) donde empieza $body en el HTML del diseñador, para las marcas
     * @param int $line La del molde, para lo que no tiene un elemento que señalar
     * @param int $depth Las <template> que rodean a $body, contando la del molde
     * @return bool Si no hay un {{campo}} en on*, style, <script>, <style>, en un nombre, en un comentario, dentro de RAW_CONTEXT_ELEMENTS, en lo que carga o incrusta (loadingFieldProblem()), decidiendo el esquema de una dirección ni en un sitio que no se pudo revisar
     */
    private function checkMold(\Dom\Element $body, int $offset, int $line, int $depth): bool
    {
        $safe = true;
        $written = iterator_to_array($body->getElementsByTagName('*'), false);
        $places = self::placesOf($written);
        $lineOf = fn (\Dom\Element $element): int => $this->moldLine($places, $element, $offset);
        foreach ($written as $element) {
            if (!$element->isConnected) {
                continue;
            }
            //Las vacías ya son <meta data-pcs-mark> (voidMarks()): sin mirarlas, saldrían en cada fila.
            $markName = self::markName($element);
            if ($markName === 'pcs-list' && $this->moldIsRecord) {
                $this->recordListProblem($this->moldLine($places, $element, $offset));
                $element->remove();
            } elseif (str_starts_with($markName, 'pcs-')) {
                $this->problem($this->moldLine($places, $element, $offset), "Dentro de una <template> no van marcas: <{$markName}> no se resolvería en el sitio real; se quita");
                $element->remove();
            } elseif ($this->attributeMarksInTemplate($element, $lineOf)) {
                $element->remove();
            } elseif ($element->hasAttribute(MarkRules::RECORD_ATTRIBUTE)) {
                $this->recordInMoldProblem($this->moldLine($places, $element, $offset));
                $safe = false;
            } elseif ($this->moldIsRecord && $element->hasAttribute(MarkRules::LIST_ATTRIBUTE)) {
                $this->recordListProblem($this->moldLine($places, $element, $offset));
                $safe = false;
            }
        }
        //Sobre lo que escribió el diseñador, ANTES de reescribir: una URL de assets/ pasa a marca y escondería su {{campo}}.
        foreach (iterator_to_array($body->getElementsByTagName('*')) as $element) {
            if (self::hasFieldDelimiter($element->localName)) {
                $this->problem($this->moldLine($places, $element, $offset), self::FIELD_IN_NAME_PROBLEM);
                $safe = false;
            }
            foreach (iterator_to_array($element->attributes) as $attribute) {
                if (self::hasFieldDelimiter($attribute->name)) {
                    $this->problem($this->moldLine($places, $element, $offset), self::FIELD_IN_NAME_PROBLEM);
                    $safe = false;
                }
                $name = mb_strtolower($attribute->name);
                //Si además es un atributo peligroso, lo dice la comprobación de abajo.
                $isUnsafe = str_contains((string) $attribute->value, '{{') && self::isUnsafeFieldAttribute($element, $name);
                $loading = !$isUnsafe ? self::loadingFieldProblem(mb_strtolower($element->localName), $name, (string) $attribute->value) : null;
                if ($loading === null && in_array($name, self::URL_FIELD_ATTRIBUTES, true) && !in_array($name, ['srcset', 'data-srcset'], true) && !self::urlStartIsFixed((string) $attribute->value)) {
                    $this->problem($this->moldLine($places, $element, $offset), "en «{$attribute->name}», " . self::URL_START_PROBLEM);
                    $safe = false;
                }
                if ($loading !== null) {
                    $this->problem($this->moldLine($places, $element, $offset), $loading);
                    $safe = false;
                }
            }
            if (mb_strtolower($element->localName) === 'noscript') {
                $this->problem($this->moldLine($places, $element, $offset), 'un <noscript> no puede ir en el molde de ' . ($this->moldIsRecord ? 'una ficha' : 'una lista') . ': el navegador lo lee distinto que la importación; sácalo');
                $safe = false;
            } elseif (in_array(mb_strtolower($element->localName), self::RAW_CONTEXT_ELEMENTS, true) && str_contains((string) $element->innerHTML, '{{')) {
                $this->problem($this->moldLine($places, $element, $offset), "un dato no puede ir dentro de <{$element->localName}>: ahí el navegador lo lee distinto que la importación; sácalo de ahí");
                $safe = false;
            }
            if (in_array($element->localName, ['script', 'style'], true) && str_contains((string) $element->textContent, '{{')) {
                $this->problem($this->moldLine($places, $element, $offset), "{{campo}} dentro de <{$element->localName}> no se admite: ahí el escapado no protege");
                $safe = false;
            }
            foreach (iterator_to_array($element->attributes) as $attribute) {
                if (str_contains((string) $attribute->value, '{{') && self::isUnsafeFieldAttribute($element, mb_strtolower($attribute->name))) {
                    $this->problem($this->moldLine($places, $element, $offset), "{{campo}} en el atributo «{$attribute->name}» no se admite: ahí el escapado no protege");
                    $safe = false;
                }
            }
        }
        if (self::commentHas($body, '{{')) {
            $this->problem($this->moldText()['comment'] ?? $line, 'un dato no puede ir en un comentario del molde: sácalo del comentario');
            $safe = false;
        }
        foreach (iterator_to_array($body->getElementsByTagName('*')) as $element) {
            $this->rewriteUrlsAt($element, $lineOf);
            if ($element->localName === 'template' && !$this->moldTemplate($element, $offset, $lineOf, $depth + 1, $this->moldSourceOf($places, $element))) {
                $safe = false;
            } elseif ($element->localName === 'style' && $depth > 1) {
                //Como rewriteTemplate(); el molde de fuera nunca lo ha hecho.
                $element->textContent = $this->rewriteCssUrls((string) $element->textContent);
            }
            foreach (iterator_to_array($element->attributes) as $attribute) {
                $name = mb_strtolower($attribute->name);
                $value = (string) $attribute->value;
                if (str_contains($value, '{{') && in_array($name, self::URL_FIELD_ATTRIBUTES, true)) {
                    $element->setAttribute($attribute->name, (string) preg_replace('/\{\{\s*+@?/', '{{@', $value));
                }
            }
        }
        return $safe;
    }

    /**
     * Qué lugar ocupa cada elemento de un molde, antes de quitar ninguno: el mismo que en SiteLint::molds().
     *
     * @param \Dom\Element[] $written
     * @return \SplObjectStorage<\Dom\Element,int>
     */
    private static function placesOf(array $written): \SplObjectStorage
    {
        /** @var \SplObjectStorage<\Dom\Element,int> $places */
        $places = new \SplObjectStorage();
        foreach (array_values($written) as $index => $element) {
            $places->offsetSet($element, $index);
        }
        return $places;
    }

    /**
     * La línea de cada {{campo}} del molde que se revisa: la de él y, si no lo tiene, la de las <template> de dentro. De una sola
     * vez para todos: buscándolos uno a uno, miles de <template> con un campo mal escrito tardarían minutos.
     *
     * @return array<string,int>
     */
    private function moldFieldLines(): array
    {
        $lines = [];
        $pending = [$this->moldText()];
        for ($index = 0; $index < count($pending); $index++) {
            $mold = $pending[$index];
            $lines += $mold['fields'] ?? [];
            foreach ($mold['elements'] ?? [] as $element) {
                if ($element['mold'] !== null) {
                    $pending[] = $this->molds()['molds'][$element['mold']] ?? null;
                }
            }
        }
        return $lines;
    }

    /**
     * La línea de un elemento de un molde. innerHTML junta en un renglón la etiqueta que el diseñador partió en varios, así que
     * las de lo releído se quedan cortas: la buena sale del texto (SiteLint::molds()), y solo se busca cuando hay algo que decir.
     *
     * @param \SplObjectStorage<\Dom\Element,int> $places placesOf()
     * @param \Dom\Element $element
     * @param int $offset
     * @return int
     */
    private function moldLine(\SplObjectStorage $places, \Dom\Element $element, int $offset): int
    {
        $found = $this->moldText()['elements'][$places->offsetExists($element) ? $places->offsetGet($element) : -1] ?? null;
        return $found !== null && $found['tag'] === self::markName($element) ? $found['line'] : $offset + $element->getLineNo() + 1;
    }

    /**
     * Lo mismo para una <template> de dentro: cómo encontrar su molde en el texto.
     *
     * @param \SplObjectStorage<\Dom\Element,int> $places
     * @param \Dom\Element $template
     * @return \Closure():(array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}|null)
     */
    private function moldSourceOf(\SplObjectStorage $places, \Dom\Element $template): \Closure
    {
        $around = $this->moldSource;
        return function () use ($places, $template, $around): ?array {
            $mold = $around !== null ? ($around()['elements'][$places->offsetExists($template) ? $places->offsetGet($template) : -1]['mold'] ?? null) : null; //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::molds
            return $mold !== null ? ($this->molds()['molds'][$mold] ?? null) : null;
        };
    }

    /**
     * Cómo encontrar en el texto una <template> de fuera.
     *
     * @param \Dom\Element $template
     * @return \Closure():(array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}|null)
     */
    private function sourceOf(\Dom\Element $template): \Closure
    {
        $index = $this->templates->offsetExists($template) ? $this->templates->offsetGet($template) : -1;
        return fn (): ?array => $this->molds()['molds'][$this->molds()['top'][$index] ?? -1] ?? null;
    }

    /**
     * rewriteUrls() de un elemento leído aparte: si dice algo, con su línea en el texto.
     *
     * @param \Dom\Element $element
     * @param \Closure(\Dom\Element):int $lineOf
     * @return void
     */
    private function rewriteUrlsAt(\Dom\Element $element, \Closure $lineOf): void
    {
        $said = count($this->problems);
        $this->rewriteUrls($element);
        for ($index = $said; $index < count($this->problems); $index++) {
            $this->problems[$index]['line'] = $lineOf($element); //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::moldLine
        }
    }

    /**
     * El molde que se revisa, en el texto; null si no se encuentra.
     *
     * @return array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}|null
     */
    private function moldText(): ?array
    {
        return $this->moldSource !== null ? ($this->moldSource)() : null; //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::molds
    }

    /**
     * @return array{top:list<int>,molds:array<int,array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}>}
     */
    private function molds(): array
    {
        return $this->sourceMolds ??= SiteLint::molds($this->source);
    }

    /**
     * Una <template> dentro del molde de pcs-list: se relee, se comprueba como el molde y se escribe lo releído, que es
     * lo comprobado. Si releída cambia, o pasado el tope de anidamiento, no se escribe y la lista no se pinta.
     *
     * @param \Dom\Element $template
     * @param int $lineOffset La línea (desde 0) donde empieza el documento de $template en el HTML del diseñador
     * @param \Closure(\Dom\Element):int $lineOf La línea de un elemento en el texto: cuesta, y solo se pide si hay algo que decir
     * @param int $depth El nivel de $template, contando la del molde como 1
     * @param \Closure():(array{elements:list<array{tag:string,line:int,mold:int|null}>,fields:array<string,int>,comment:int|null}|null) $source moldSourceOf()
     * @return bool Lo mismo que checkMold()
     */
    private function moldTemplate(\Dom\Element $template, int $lineOffset, \Closure $lineOf, int $depth, \Closure $source): bool
    {
        $offset = $lineOffset + $template->getLineNo();
        if ($depth > self::TEMPLATE_DEPTH_LIMIT) {
            $this->problem($lineOf($template), 'hay más de ' . self::TEMPLATE_DEPTH_LIMIT . ' <template> anidadas en pcs-list: lo de dentro no se revisa y la lista no se pinta'); //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::moldLine
            return false;
        }
        $inner = (string) $template->innerHTML;
        $body = self::templateContainer($inner);
        if ($body === null) {
            $body = self::parse('<!DOCTYPE html><html><head></head><body></body></html>')->body;
            if ($body === null) {
                return false;
            }
            $body->innerHTML = $inner;
        }
        //Se relee en un <body>, no como contenido de <template>: lo que cambie no se escribe, porque no sería lo del diseñador.
        if (!self::rereadMatches($body, $inner, true)) {
            $this->problem($lineOf($template), 'una <template> dentro de la de pcs-list no se puede releer sin cambiarla: perdería texto o etiquetas fuera de su sitio; la lista no se pinta'); //@pcsphp-llama \PiecesPHP\PublicSite\Compiler::moldLine
            return false;
        }
        $around = $this->moldSource;
        $this->moldSource = $source;
        $safe = $this->checkMold($body, $offset, $offset + 1, $depth);
        $this->moldSource = $around;
        $template->innerHTML = self::innerHTMLToReparse($body);
        return $safe;
    }

    /**
     * Si cada {{campo}} que sustituirá el pintor cae, releído el molde, solo en un texto o en el valor de un atributo, y
     * no en un nombre, un comentario, <script>/<style> ni RAW_CONTEXT_ELEMENTS, también dentro de cada <template>: cada
     * uno se cambia por un testigo único, y uno que falte o sobre lo rechaza.
     *
     * @param string $html El molde ya compilado, el que recibe el pintor
     * @return bool
     */
    private static function fieldsLandInValues(string $html): bool
    {
        $sentinel = 'pcsfield' . bin2hex(random_bytes(6)) . 'n';
        $put = 0;
        $marked = (string) preg_replace_callback('/\{\{\s*+@?(?:' . trim(MarkRules::fieldPattern(), '^$') . ')\s*+\}\}/', function () use (&$put, $sentinel): string {
            return $sentinel . ($put++) . 'z';
        }, $html);
        if ($put === 0) {
            return true;
        }
        //El testigo (letras y dígitos) se serializa igual en texto y en valor: se cuenta en el HTML serializado.
        $container = self::fieldsContainer($marked);
        if ($container === null || self::fieldMisplaced($container, $sentinel, str_contains($marked, '<!--'))) {
            return false;
        }
        $found = preg_match_all('/' . $sentinel . '(\d++)z/', (string) $container->innerHTML, $matches) > 0 ? array_map('intval', $matches[1]) : [];
        sort($found);
        return $found === range(0, $put - 1);
    }

    /**
     * Si un testigo de fieldsLandInValues() está en un comentario, en el nombre de una etiqueta o de un atributo, en un
     * <script>/<style> o dentro de uno de RAW_CONTEXT_ELEMENTS, en $root o en una de sus <template>, releída aparte
     * (getElementsByTagName() no entra en ellas).
     *
     * @param \Dom\Element $root
     * @param string $sentinel
     * @param bool $comments Si el molde trae algún «<!--»: sin él no hay comentario que mirar
     * @return bool
     */
    private static function fieldMisplaced(\Dom\Element $root, string $sentinel, bool $comments): bool
    {
        if ($comments && self::commentHas($root, $sentinel)) {
            return true;
        }
        foreach ($root->getElementsByTagName('*') as $element) {
            $name = $element->localName;
            if (str_contains($name . ' ' . ($element->prefix ?? '') . ' ' . implode(' ', $element->getAttributeNames()), $sentinel)) {
                return true;
            }
            if (in_array($name, ['script', 'style'], true) && str_contains((string) $element->textContent, $sentinel)) {
                return true;
            }
            if (in_array(mb_strtolower($name), self::RAW_CONTEXT_ELEMENTS, true) && str_contains((string) $element->innerHTML, $sentinel)) {
                return true;
            }
            if (mb_strtolower($name) === 'noscript') {
                return true;
            }
            if ($name === 'template') {
                $inner = self::fieldsContainer((string) $element->innerHTML);
                if ($inner === null || self::fieldMisplaced($inner, $sentinel, $comments)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Si algún comentario de $root (sin entrar en sus <template>) contiene $text.
     *
     * @param \Dom\Element $root
     * @param string $text
     * @return bool
     */
    private static function commentHas(\Dom\Element $root, string $text): bool
    {
        if ($root->ownerDocument === null) {
            return false;
        }
        foreach ((new \Dom\XPath($root->ownerDocument))->query('.//comment()', $root) as $comment) {
            if (str_contains((string) $comment->textContent, $text)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Un HTML releído en el contexto que pide su primera etiqueta (templateContainer()), o en un <body> si no pide ninguno.
     *
     * @param string $html
     * @return \Dom\Element|null
     */
    private static function fieldsContainer(string $html): ?\Dom\Element
    {
        $container = self::templateContainer($html);
        if ($container !== null) {
            return $container;
        }
        $body = self::parse('<!DOCTYPE html><html><head></head><body></body></html>')->body;
        if ($body !== null) {
            $body->innerHTML = $html;
        }
        return $body;
    }

    /**
     * Si el esquema de una dirección con {{campo}} no lo puede elegir un dato, limpia como en MarkRegistry::safeUrl(): lo
     * de antes del primer campo empieza por http(s):, mailto: o tel:; o, en el texto fijo entero, el primero de «:», «/»,
     * «?» y «#» no es «:». Cada campo pasa por safeUrl(), que solo deja un «:» detrás de un «/» o de un esquema permitido:
     * un esquema que salga de los campos acaba en uno de esos.
     *
     * @param string $value El valor que escribió el diseñador
     * @return bool
     */
    private static function urlStartIsFixed(string $value): bool
    {
        $clean = (string) preg_replace('/[\t\r\n]/', '', ltrim($value, "\x00..\x20"));
        $field = '\{\{\s*+@?(?:' . trim(MarkRules::fieldPattern(), '^$') . ')\s*+\}\}';
        if (preg_match('/' . $field . '/', $clean, $first, \PREG_OFFSET_CAPTURE) !== 1) {
            return true;
        }
        $start = substr($clean, 0, (int) $first[0][1]);
        if (preg_match('/^(?:https?|mailto|tel):/i', $start) === 1) {
            return true;
        }
        return preg_match('#[:/?\#]#', (string) preg_replace('/' . $field . '/', '', $clean), $delimiter) !== 1 || $delimiter[0] !== ':';
    }

    /**
     * El problema de un {{campo}} en un atributo de lo que carga o incrusta (LOADING_ELEMENTS, EMBED_ELEMENTS), o null.
     *
     * @param string $tag En minúsculas
     * @param string $name El atributo, en minúsculas
     * @param string $value
     * @return string|null
     */
    private static function loadingFieldProblem(string $tag, string $name, string $value): ?string
    {
        if (!str_contains($value, '{{')) {
            return null;
        }
        if (in_array($tag, self::LOADING_ELEMENTS, true)) {
            return "en <{$tag}> no va ningún dato: lo que carga o redirige la página lo escribe el diseñador; sácalo del molde";
        }
        if (!in_array($tag, self::EMBED_ELEMENTS, true) || in_array($name, self::EMBED_FIELD_ATTRIBUTES, true) || str_starts_with($name, 'aria-')) {
            return null;
        }
        if ($name === 'src') {
            return self::originIsFixed($value) ? null : "en el src de <{$tag}>, un dato no puede decidir de dónde se carga: escribe el dominio (https://www.youtube.com/embed/{{id}}) o una ruta del sitio";
        }
        return "en <{$tag}>, un dato solo va en src (con el dominio escrito), title, width, height, class, id o aria-*: sácalo de «{$name}»";
    }

    /**
     * Si el origen de una dirección lo fija el diseñador, limpia como en MarkRegistry::safeUrl(): https?://<host entero
     * escrito>, seguido de «/», «?» o «#»; «/» seguido de texto fijo que no sea «/» ni «\»; o «./» o «../».
     *
     * @param string $value
     * @return bool
     */
    private static function originIsFixed(string $value): bool
    {
        $clean = (string) preg_replace('/[\t\r\n]/', '', ltrim($value, "\x00..\x20"));
        return preg_match('#^(?:https?://(?:(?!\{\{)[^/?\#\\\\])++[/?\#]|/(?![/\\\\]|\{\{)|\.\.?/)#i', $clean) === 1;
    }

    /**
     * Si el elemento está dentro de un <svg> o un <math>, también donde vuelve a ser HTML (foreignObject, el texto de
     * MathML): ahí el navegador puede leer distinto lo que se pinte.
     *
     * @param \Dom\Element $element
     * @return bool
     */
    private static function insideSvgOrMath(\Dom\Element $element): bool
    {
        return self::insideElement($element, ['svg', 'math']);
    }

    /**
     * El antepasado más cercano (sin contar el propio elemento) que es uno de $tags, o null.
     *
     * @param \Dom\Element $element
     * @param string[] $tags En minúsculas
     * @return string|null
     */
    private static function enclosingTag(\Dom\Element $element, array $tags): ?string
    {
        for ($up = $element->parentElement; $up !== null; $up = $up->parentElement) {
            if (in_array(mb_strtolower($up->localName), $tags, true)) {
                return mb_strtolower($up->localName);
            }
        }
        return null;
    }

    /**
     * Si el elemento está dentro de alguno de $tags (o es uno de ellos).
     *
     * @param \Dom\Element $element
     * @param string[] $tags En minúsculas
     * @return bool
     */
    private static function insideElement(\Dom\Element $element, array $tags): bool
    {
        for ($up = $element; $up !== null; $up = $up->parentElement) {
            if (in_array(mb_strtolower($up->localName), $tags, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Si un nombre (de etiqueta o de atributo) trae «{{» o «}}»: el pintor lo sustituiría también ahí.
     *
     * @param string $name
     * @return bool
     */
    private static function hasFieldDelimiter(string $name): bool
    {
        return str_contains($name, '{{') || str_contains($name, '}}');
    }

    /**
     * Una lista por atributo (data-pcs-list): el contenedor del diseñador se queda con sus atributos, su contenido y sus
     * <template>; justo antes de la del molde (la <template> hija directa sin data-pcs-empty ni data-pcs-initial) van las filas reales de la
     * primera página, y esa <template> lleva dónde sigue la lista (data-pcs-next, data-pcs-final). Si algo falla, el
     * contenedor se queda tal cual, sin filas, y queda el problema.
     *
     * @param \Dom\Element $element
     * @param string $kind
     * @param string $name
     * @return void
     */
    private function attributeList(\Dom\Element $element, string $kind, string $name): void
    {
        $line = $element->getLineNo() + 1;
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            $attributes[$attribute->name] = (string) $attribute->value;
        }
        $resource = $attributes[MarkRules::LIST_ATTRIBUTE] ?? '';
        ['empty' => $empty, 'initial' => $initial] = MarkRules::listRules();
        $problems = MarkRules::listAttributeProblems($attributes);
        $contract = ResourceRegistry::get($resource);
        if ($problems === [] && $contract === null) {
            $problems[] = "la lista data-pcs-list=\"{$resource}\" pide un recurso que no existe" . self::knownResources();
        }
        $template = null;
        $emptyTemplate = null;
        $initialTemplate = null;
        foreach ($element->children as $child) {
            if ($child->localName !== 'template') {
                continue;
            }
            if ($child->hasAttribute($empty)) {
                $emptyTemplate ??= $child;
            } elseif ($child->hasAttribute($initial)) {
                $initialTemplate ??= $child;
            } else {
                $template ??= $child;
            }
        }
        if ($template === null) {
            $problems[] = 'la lista data-pcs-list="' . $resource . '" necesita una <template> hija directa con lo que se repite';
        }
        //Dos listas («destacada + resto») van una junto a otra, nunca una dentro del molde de la otra: no se resolvería.
        foreach ([$template, $emptyTemplate, $initialTemplate] as $mold) {
            if ($mold !== null && preg_match('/\s' . preg_quote(MarkRules::LIST_ATTRIBUTE, '/') . '(\s*=|[\s>\/])/i', (string) $mold->innerHTML) === 1) {
                $problems[] = 'la lista data-pcs-list="' . $resource . '" lleva otra lista dentro de su molde';
                break;
            }
        }
        $blocked = false;
        foreach ([$template, $emptyTemplate, $initialTemplate] as $mold) {
            if ($mold !== null && preg_match('/\s' . preg_quote(MarkRules::RECORD_ATTRIBUTE, '/') . '(\s*=|[\s>\/])/i', (string) $mold->innerHTML) === 1) {
                $this->recordInMoldProblem($line);
                $blocked = true;
                break;
            }
        }
        //Antes de marcarlo: un molde que no se relee igual (en el contexto de su primera etiqueta) perdería contenido sin
        //decirlo, y la marca lo taparía.
        foreach ([$template, $emptyTemplate, $initialTemplate] as $mold) {
            $moldBody = $mold !== null ? self::moldBody((string) $mold->innerHTML) : null;
            if ($mold !== null && ($moldBody === null || !self::rereadMatches($moldBody, (string) $mold->innerHTML, false))) {
                $problems[] = 'la lista data-pcs-list="' . $resource . '" tiene un molde que no se puede releer sin cambiarlo: perdería texto o etiquetas fuera de su sitio';
                break;
            }
        }
        //data-pcs-item en los elementos de primer nivel del molde, del vacío y del de antes de buscar, al compilar: con el HTML del diseñador, nunca
        //sobre lo ya relleno con datos (volver a leer y serializar un HTML con datos puede cambiar qué es texto y qué marca).
        foreach ([$template, $emptyTemplate, $initialTemplate] as $marked) {
            if ($marked !== null) {
                $marked->innerHTML = self::withItemMarks((string) $marked->innerHTML);
            }
        }
        $rowPieces = null;
        if ($template !== null && $problems === [] && !$blocked) {
            $rowPieces = $this->templateContent($template, $resource, $line);
            $this->checkedMolds->offsetSet($template, true);
        }
        $id = trim((string) $element->getAttribute('id'));
        //Con un id repetido, el JavaScript enlaza los controles con la primera.
        $isFirst = $id !== '' && !array_key_exists($id, $this->lists);
        if ($id !== '') {
            $this->lists[$id] = $resource;
        }
        foreach ($problems as $problem) {
            $this->problem($line, $problem . ': se queda sin filas');
        }
        //Sin $rowPieces y sin problemas aquí, el del molde ya está dicho, con su línea.
        if ($problems !== [] || $template === null || $rowPieces === null) {
            $this->walkListChildren($element, $kind, $name);
            return;
        }
        $key = "{$kind}:{$name}:" . $this->listCount++;
        [$emptyPieces, $initialPieces] = array_map(fn (?\Dom\Element $state): array => $state !== null ? $this->argumentPieces($this->rewrittenFragment((string) $state->innerHTML)) : [], [$emptyTemplate, $initialTemplate]);
        $rows = $element->ownerDocument?->createComment($this->commentSlot([CompiledView::LISTING, $resource, $attributes, $rowPieces, $emptyPieces, $initialPieces, $key]));
        if ($rows !== null) {
            $template->before($rows);
        }
        //Lo que lee el JavaScript de las listas: dónde sigue, si es la última y de dónde pedir más (vacío sin paginador).
        $template->setAttribute('data-pcs-next', $this->slot([CompiledView::LIST_NEXT, $key]));
        $template->setAttribute('data-pcs-final', $this->slot([CompiledView::LIST_FINAL, $key]));
        $template->setAttribute('data-pcs-source', $this->slot([CompiledView::LIST_SOURCE, $resource]));
        if ($isFirst) {
            //Sin id no hay controles que la cambien: nada que anunciar.
            $template->setAttribute('data-pcs-texts', $this->slot([CompiledView::LIST_TEXTS, $resource]));
        }
        if (MarkRules::listSettings($attributes)['fromURL']) {
            $template->setAttribute('data-pcs-params', $this->slot([CompiledView::LIST_PARAMS, $resource]));
            if ($isFirst) {
                $this->addressLists[$id] = $resource;
            }
        }
        //El molde que se queda en la página es el que usa el JavaScript para las filas siguientes: con sus URL reescritas y
        //los campos de URL e imagen como {{@campo}}, que el JavaScript filtra como URL (el servidor no le manda los tipos).
        $kept = $this->rewrittenFragment((string) $template->innerHTML);
        $typed = array_keys(array_filter($contract !== null ? $contract->fields : [], fn (array $field): bool => in_array($field['type'], [ResourceContract::TYPE_URL, ResourceContract::TYPE_IMAGE], true)));
        if ($typed !== []) {
            $kept = (string) preg_replace('/\{\{\s*+@?(' . implode('|', array_map(fn (string $field): string => preg_quote($field, '/'), $typed)) . ')\s*+\}\}/', '{{@$1}}', $kept);
        }
        $template->innerHTML = $kept;
        $this->walkListChildren($element, $kind, $name);
    }

    /**
     * Un trozo de HTML del diseñador con data-pcs-item (rules.json, lists.item) en cada elemento de primer nivel.
     *
     * @param string $html
     * @return string
     */
    private static function withItemMarks(string $html): string
    {
        $body = self::moldBody($html);
        if ($body === null) {
            return $html;
        }
        self::rereadMatches($body, $html, true); //RETORNO-IGNORADO: aquí solo repone los saltos; si no casa, ya se ha dicho
        foreach (iterator_to_array($body->children) as $element) {
            $element->setAttribute(MarkRules::listRules()['item'], '');
        }
        return self::innerHTMLToReparse($body);
    }

    /**
     * Un molde (o un trozo suyo) leído en el contexto que pide su primera etiqueta, como templateContent(): en un <body>,
     * una fila de tabla perdería <tr> y <td> sin decir nada. Lo que aun así no se relee igual lo dice templateContent().
     *
     * @param string $html
     * @return \Dom\Element|null
     */
    private static function moldBody(string $html): ?\Dom\Element
    {
        $body = self::templateContainer($html);
        if ($body === null) {
            $body = self::parse('<!DOCTYPE html><html><head></head><body></body></html>')->body;
            if ($body === null) {
                return null;
            }
            $body->innerHTML = $html;
        }
        return $body;
    }

    /**
     * Lo de dentro de una lista que no son sus <template>: puede llevar marcas u otra lista.
     *
     * @param \Dom\Element $element
     * @param string $kind
     * @param string $name
     * @return void
     */
    private function walkListChildren(\Dom\Element $element, string $kind, string $name): void
    {
        $this->walk($element, $kind, $name);
    }

    /**
     * Un trozo de HTML con sus URL reescritas (assets/ y páginas), sin tocar los {{campos}}.
     *
     * @param string $html
     * @return string
     */
    private function rewrittenFragment(string $html): string
    {
        $body = self::moldBody($html);
        if ($body === null) {
            return $html;
        }
        self::rereadMatches($body, $html, true); //RETORNO-IGNORADO: aquí solo repone los saltos; si no casa, ya se ha dicho
        $said = count($this->problems);
        foreach (iterator_to_array($body->getElementsByTagName('*')) as $inner) {
            $this->rewriteUrls($inner);
        }
        //Un enlace roto ya lo dice el recorrido de su <template>, que sabe en qué línea está.
        array_splice($this->problems, $said);
        return self::innerHTMLToReparse($body);
    }

    /**
     * Apunta un «Cargar más» (data-pcs-more), una búsqueda (data-pcs-search), un indicador de espera (data-pcs-loading) o
     * un aviso de fallo (data-pcs-error) para comprobar a qué lista van.
     *
     * @param \Dom\Element $element
     * @param string $tag La etiqueta, como la escribió el diseñador
     * @return void
     */
    private function noteListControl(\Dom\Element $element, string $tag): void
    {
        $rules = MarkRules::listRules();
        foreach ([$rules['more'], $rules['search'], $rules['loading'], $rules['error']] as $attribute) {
            if (!$element->hasAttribute($attribute)) {
                continue;
            }
            $this->meta['usesListControls'] = true;
            $hasInput = true;
            if ($attribute === $rules['search']) {
                $input = $tag === 'form' ? $element->querySelector('input[name="' . $rules['searchInput'] . '"]') : null;
                $hasInput = $input !== null;
                if ($input !== null) {
                    $this->searchInputs[] = [trim((string) $element->getAttribute($attribute)), $input];
                }
            }
            if ($attribute === $rules['more'] && $tag === $element->localName && self::isHiddenMore($element, $tag)) {
                //El de una marca, en mark().
                $element->setAttribute('hidden', '');
                $element->setAttribute(MarkRules::HIDDEN_ATTRIBUTE, '');
                $element->setAttribute('style', $element->getAttribute('style') . MarkRules::HIDDEN_STYLE);
            }
            $this->listControls[] = [$attribute, trim((string) $element->getAttribute($attribute)), $element->getLineNo() + 1, $hasInput];
        }
    }

    /**
     * Si un «Cargar más» sale oculto: lo enseña su JavaScript si hay más, y sin él no haría nada. No, si es un enlace con destino,
     * que sirve sin JavaScript, ni si el diseñador ya lo ocultó. Como hidesMore() de pcs.js.
     *
     * @param \Dom\Element $element
     * @param string $tag La etiqueta, como la escribió el diseñador
     * @return bool
     */
    private static function isHiddenMore(\Dom\Element $element, string $tag): bool
    {
        if ($element->hasAttribute('hidden') || $element->localName === 'pcs-link') {
            return false;
        }
        return $tag !== 'a' || preg_match('/^(?:$|#|javascript:)/Di', (string) preg_replace('/[\x00-\x20]+/', '', (string) $element->getAttribute('href'))) === 1;
    }

    /**
     * Apunta un filtro de una lista (data-pcs-filter) para comprobarlo cuando se conozcan todas las listas: la suya puede ir
     * después. Un data-pcs-options que no va en el <select> de un filtro se dice aquí.
     *
     * @param \Dom\Element $element
     * @param string $tag La etiqueta, como la escribió el diseñador
     * @return void
     */
    private function noteListFilter(\Dom\Element $element, string $tag): void
    {
        $rules = MarkRules::listRules();
        $line = $element->getLineNo() + 1;
        $isFilter = $element->hasAttribute($rules['filter']);
        if ($element->hasAttribute($rules['options']) && (!$isFilter || $tag !== 'select')) {
            $this->problemWithFix($line, "{$rules['options']} solo va en un <select> con {$rules['filter']}.", 'Ponlo en el <select> del filtro, o quítalo.');
        }
        if ($isFilter) {
            $this->meta['usesListControls'] = true;
            $this->listFilters[] = [$element, $tag, $line];
        }
    }

    /**
     * Cada filtro (noteListFilter()) apunta a una lista de la misma vista, va en un control y nombra un filtro del recurso; y
     * el <select> con data-pcs-options recibe las opciones al servir. Los mismos casos y textos que checkListFilters() de
     * check.js.
     *
     * @return void
     */
    private function checkListFilters(): void
    {
        $rules = MarkRules::listRules();
        /** @var array<string,array{resource:string,filter:string,attribute:string,hasOptions:bool,controls:list<array{0:\Dom\Element,1:string|null}>}> $groups */
        $groups = [];
        /** @var \Dom\Element $element */
        foreach ($this->listFilters as [$element, $tag, $line]) {
            $id = trim((string) $element->getAttribute($rules['filter']));
            $written = "{$rules['filter']}=\"{$id}\"";
            if (!array_key_exists($id, $this->lists)) {
                $this->problemWithFix($line, "{$written} apunta a un id que no es una lista (data-pcs-list) de esta página.", "Pon el id del contenedor de la lista: <div id=\"noticias\" data-pcs-list=\"…\"> y {$rules['filter']}=\"noticias\".");
                continue;
            }
            if (!in_array($tag, ['select', 'input', 'button'], true)) {
                $this->problemWithFix($line, "{$written} está en un <{$tag}>: un filtro va en un <select>, un <input> o un <button>.", 'Ponlo en el control con el que se elige.');
                continue;
            }
            $type = strtolower(trim((string) $element->getAttribute('type')));
            if ($tag === 'input' && in_array($type, ['button', 'submit', 'reset', 'image', 'file', 'hidden'], true)) {
                $this->problemWithFix($line, "El <input type=\"{$type}\"> con {$written} no puede filtrar: no se elige nada en él.", 'Usa un <button type="button"> con su value, un <select> o un <input> en el que se escriba o se marque.');
            }
            if ($tag === 'button' && $type !== 'button') {
                $this->problemWithFix($line, "El <button> con {$written} no lleva type=\"button\": al pulsarlo enviaría su formulario.", 'Escríbelo así: <button type="button" …>.');
            }
            $resource = $this->lists[$id];
            /** @var ResourceContract|null $contract */
            $contract = ResourceRegistry::get($resource);
            if ($contract === null) {
                continue;
            }
            $filter = trim((string) $element->getAttribute('name'));
            $known = $contract->filters !== [] ? 'Los filtros de ese recurso son: ' . implode(', ', array_keys($contract->filters)) . '.' : 'Ese recurso no tiene filtros: pídeselos al equipo del proyecto o quita ' . $rules['filter'] . '.';
            if ($filter === '') {
                $this->problemWithFix($line, "A {$written} le falta el atributo name, que dice qué filtro es.", $known);
            } elseif (!array_key_exists($filter, $contract->filters)) {
                $this->problemWithFix($line, "El recurso «{$resource}» no tiene un filtro «{$filter}».", $known);
            } elseif (!$element->hasAttribute($rules['options']) || $tag !== 'select') {
                $groups = $this->withAddressControl($groups, $id, $filter, $element, $tag, $type, false);
            } else {
                if (!$contract->hasFilterOptions($filter)) {
                    $this->problemWithFix($line, "El filtro «{$filter}» de «{$resource}» no da opciones: {$rules['options']} no añadiría ninguna.", 'Escribe tú las <option> y quita ' . $rules['options'] . ', o pídeselas al equipo del proyecto.');
                } else {
                    $options = $element->ownerDocument?->createComment($this->commentSlot(($this->addressLists[$id] ?? null) === $resource
                        ? [CompiledView::FILTER_OPTIONS_CHOSEN, $resource, $filter, array_values(array_filter(array_column($this->optionValues($element), 1), is_string(...)))]
                        : [CompiledView::FILTER_OPTIONS, $resource, $filter]));
                    $groups = $this->withAddressControl($groups, $id, $filter, $element, $tag, $type, true);
                    if ($options !== null) {
                        $element->append($options);
                    }
                }
            }
            if (!$contract->hasPaginator()) {
                $this->notices[] = ['line' => $line, 'message' => MarkRules::printable("El recurso «{$resource}» no se puede paginar ni buscar, así que {$written} no hará nada")];
            }
        }
        foreach ($groups as $group) {
            $this->addressChoices($group);
        }
    }

    /**
     * Un control de un filtro, si su lista lee la dirección: un campo en el que se escribe recibe ya su operación; lo que se elige
     * (las opciones de un <select>, o los botones, o las casillas y radios del mismo filtro, como en bindFilter() de
     * pcs-lists.js) va a su grupo, porque elegir uno quita a los demás.
     *
     * @param array<string,array{resource:string,filter:string,attribute:string,hasOptions:bool,controls:list<array{0:\Dom\Element,1:string|null}>}> $groups
     * @param string $id El de la lista
     * @param string $filter
     * @param \Dom\Element $element
     * @param string $tag
     * @param string $type
     * @param bool $hasOptions Si es un <select> al que se le añaden las opciones del recurso
     * @return array<string,array{resource:string,filter:string,attribute:string,hasOptions:bool,controls:list<array{0:\Dom\Element,1:string|null}>}>
     */
    private function withAddressControl(array $groups, string $id, string $filter, \Dom\Element $element, string $tag, string $type, bool $hasOptions): array
    {
        $resource = $this->addressLists[$id] ?? null;
        if ($resource === null || $resource !== ($this->lists[$id] ?? null)) {
            return $groups;
        }
        $isCheck = $tag === 'input' && in_array($type, ['radio', 'checkbox'], true);
        if ($tag === 'input' && !$isCheck) {
            if (!in_array($type, self::NOT_WRITABLE, true)) {
                $this->addressInput($element, $resource, $filter);
            }
            return $groups;
        }
        $attribute = $tag === 'select' ? 'selected' : ($isCheck ? 'checked' : 'aria-pressed');
        $key = $tag === 'select' ? 'select:' . count($groups) : "{$attribute}:{$id}:{$filter}";
        $groups[$key] ??= ['resource' => $resource, 'filter' => $filter, 'attribute' => $attribute, 'hasOptions' => $hasOptions, 'controls' => []];
        $controls = $tag === 'select'
            ? $this->optionValues($element)
            : [[$element, self::controlValue($element->hasAttribute('value') ? (string) $element->getAttribute('value') : ($isCheck ? 'on' : ''))]];
        $groups[$key]['controls'] = array_merge($groups[$key]['controls'], $controls);
        return $groups;
    }

    /**
     * Las opciones escritas de un <select>, con su valor; null si no se sabe al compilar (el texto de una marca, sin value).
     *
     * @param \Dom\Element $select
     * @return list<array{0:\Dom\Element,1:string|null}>
     */
    private function optionValues(\Dom\Element $select): array
    {
        $values = [];
        foreach (iterator_to_array($select->getElementsByTagName('option')) as $option) {
            $value = $option->getAttribute('value');
            if ($value === null && !str_contains($option->innerHTML, "PCSSLOT{$this->nonce}")) {
                $value = (string) preg_replace('/[\t\n\f\r ]+/', ' ', (string) $option->textContent);
            }
            $values[] = [$option, $value !== null ? self::controlValue($value) : null];
        }
        return $values;
    }

    /**
     * El valor de un control, limpio como lo limpia clean() de pcs-lists.js, que quita también los espacios que no son ASCII; null si no cabe en la vista (no es UTF-8).
     *
     * @param string $value
     * @return string|null
     */
    private static function controlValue(string $value): ?string
    {
        return mb_check_encoding($value, 'UTF-8') ? mb_trim(SiteLists::cleanText($value)) : null;
    }

    /**
     * El value de un campo de texto de una lista con data-pcs-url, según la dirección.
     *
     * @param \Dom\Element $input
     * @param string $resource
     * @param string $name
     * @return void
     */
    private function addressInput(\Dom\Element $input, string $resource, string $name): void
    {
        $written = self::writtenAttribute($input, 'value');
        if ($written !== null) {
            $input->setAttribute('value', self::ATTRIBUTE_SLOT . $this->slot([CompiledView::LIST_VALUE, $resource, $name, $written]));
        }
    }

    /**
     * Qué control de un grupo está elegido, según la dirección. Con dos del mismo valor, el que ya venía elegido o el primero.
     *
     * @param array{resource:string,filter:string,attribute:string,hasOptions:bool,controls:list<array{0:\Dom\Element,1:string|null}>} $group
     * @return void
     */
    private function addressChoices(array $group): void
    {
        ['resource' => $resource, 'filter' => $filter, 'attribute' => $attribute, 'controls' => $controls] = $group;
        $owner = [];
        foreach ($controls as $index => [$element, $value]) {
            if ($value !== null && $value !== '' && (!isset($owner[$value]) || (self::isChosen($element, $attribute) && !self::isChosen($controls[$owner[$value]][0], $attribute)))) {
                $owner[$value] = $index;
            }
        }
        foreach ($controls as $index => [$element, $value]) {
            $own = $value !== null && ($owner[$value] ?? null) === $index ? $value : '';
            $on = self::isChosen($element, $attribute);
            if ($own === '' && !$on) {
                continue;
            }
            $others = $on ? array_map(strval(...), array_keys($value !== null ? array_diff_key($owner, [$value => true]) : $owner)) : [];
            $source = $group['hasOptions'] ? CompiledView::CHOICES_RESOURCE : CompiledView::CHOICES_WRITTEN;
            $written = self::writtenAttribute($element, $attribute);
            if ($written !== null) {
                $element->setAttribute($attribute, self::ATTRIBUTE_SLOT . $this->slot([CompiledView::LIST_CHOICE, $resource, $filter, $attribute, $own, $written, $others, $source]));
            }
        }
    }

    /**
     * Si un control viene elegido del diseño.
     *
     * @param \Dom\Element $element
     * @param string $attribute Uno de CompiledView::CHOICE_ATTRIBUTES
     * @return bool
     */
    private static function isChosen(\Dom\Element $element, string $attribute): bool
    {
        return $attribute === 'aria-pressed' ? $element->getAttribute($attribute) === 'true' : $element->hasAttribute($attribute);
    }

    /**
     * Un atributo que va a pintar entero una operación, como lo escribiría el analizador: « nombre="valor"», o vacío si el
     * diseñador no lo escribió. Null si no es UTF-8: no cabe en la vista, y se queda como está.
     *
     * @param \Dom\Element $element
     * @param string $name
     * @return string|null
     */
    private static function writtenAttribute(\Dom\Element $element, string $name): ?string
    {
        $written = '';
        $document = $element->ownerDocument;
        if ($element->hasAttribute($name) && $document instanceof \Dom\HTMLDocument) {
            $probe = $document->createElement('i');
            $probe->setAttribute($name, (string) $element->getAttribute($name));
            $written = substr($document->saveHtml($probe), strlen('<i'), -strlen('></i>'));
        }
        return mb_check_encoding($written, 'UTF-8') ? $written : null;
    }

    /**
     * Cada control de lista (noteListControl()) apunta al id de una lista por atributo de la misma vista; una búsqueda es un
     * <form> con su input; y si el recurso no tiene paginador, se avisa: no podrá pedir más. Los filtros, en checkListFilters().
     *
     * @return void
     */
    private function checkListControls(): void
    {
        $rules = MarkRules::listRules();
        foreach ($this->listControls as [$attribute, $id, $line, $hasInput]) {
            if (!array_key_exists($id, $this->lists)) {
                $this->problem($line, "{$attribute}=\"{$id}\" apunta a un id que no es una lista (data-pcs-list) de esta página: no hará nada");
                continue;
            }
            if (!$hasInput) {
                $this->problem($line, "{$attribute}=\"{$id}\" va en un <form> con un <input name=\"{$rules['searchInput']}\">: sin él no hay qué buscar");
            }
            /** @var ResourceContract|null $contract */
            $contract = ResourceRegistry::get($this->lists[$id]);
            if ($contract !== null && !$contract->hasPaginator()) {
                $this->notices[] = ['line' => $line, 'message' => MarkRules::printable("{$attribute}=\"{$id}\": el recurso «{$this->lists[$id]}» no se puede paginar ni buscar, así que no hará nada")];
            }
        }
        $this->checkListFilters();
        foreach ($this->searchInputs as [$id, $input]) {
            $resource = $this->addressLists[$id] ?? null;
            $type = strtolower(trim((string) $input->getAttribute('type')));
            if ($resource !== null && $resource === $this->lists[$id] && !in_array($type, ['checkbox', 'radio', ...self::NOT_WRITABLE], true)) {
                $this->addressInput($input, $resource, $rules['searchInput']);
            }
        }
    }

    /**
     * Si un {{campo}} en este atributo podría ejecutar código aunque vaya escapado: on*, style, srcdoc, el data de <object>,
     * el href de MathML, el content de <meta http-equiv=refresh>, to/from/values/by de las animaciones SVG y cualquiera
     * de <annotation-xml> (siempre).
     *
     * @param \Dom\Element $element
     * @param string $name En minúsculas
     * @return bool
     */
    public static function isUnsafeFieldAttribute(\Dom\Element $element, string $name): bool
    {
        $tag = mb_strtolower($element->localName);
        if (str_starts_with($name, 'on') || in_array($name, ['style', 'srcdoc'], true) || ($name === 'data' && $tag === 'object')) {
            return true;
        }
        //El encoding de <annotation-xml> decide si lo de dentro es HTML: un dato no puede elegirlo.
        if ($tag === 'annotation-xml') {
            return true;
        }
        if ($name === 'content' && $tag === 'meta' && mb_strtolower(trim((string) $element->getAttribute('http-equiv'))) === 'refresh') {
            return true;
        }
        if (in_array($name, self::ANIMATION_VALUE_ATTRIBUTES, true) && in_array($tag, self::ANIMATION_ELEMENTS, true)) {
            return true;
        }
        if (in_array($name, ['href', 'xlink:href'], true)) {
            for ($up = $element; $up !== null; $up = $up->parentElement) {
                if (mb_strtolower($up->localName) === 'math') {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Un <link rel=stylesheet> o un <script src> del diseñador: los de assets/ pasan a set_custom_assets (en su orden; el
     * primero de una página deja el sitio donde se cargan) y los de la vista previa (.pcs/, data/, parts.js) se quitan.
     *
     * @param \Dom\Element $element
     * @return bool Si el elemento se quitó o se sustituyó
     */
    private function extractAsset(\Dom\Element $element): bool
    {
        $isStylesheet = $element->localName === 'link' && in_array('stylesheet', preg_split('/\s+/', mb_strtolower((string) $element->getAttribute('rel'))) ?: [], true);
        $isScript = $element->localName === 'script' && $element->hasAttribute('src');
        if (!$isStylesheet && !$isScript) {
            return false;
        }
        $url = $this->fromSite(trim((string) $element->getAttribute($isStylesheet ? 'href' : 'src')));
        if (preg_match('#^(\./)?(\.\./)?(\.?pcs/|data/|parts/parts\.js)#', $url) === 1) {
            $element->remove();
            return true;
        }
        $asset = self::assetPath($url);
        if ($asset === null || ($isScript && $element->hasAttribute('type') && mb_strtolower((string) $element->getAttribute('type')) === 'module')) {
            return false;
        }
        $list = $isStylesheet ? 'css' : 'js';
        $first = $this->meta[$list] === [];
        $this->meta[$list][] = PublicSite::staticPath($this->site, $asset);
        if ($first && $this->kind === self::KIND_PAGE) {
            $comment = $element->ownerDocument?->createComment($this->commentSlot([$isStylesheet ? CompiledView::CSS : CompiledView::JS]));
            if ($comment !== null) {
                $element->replaceWith($comment);
                return true;
            }
        }
        $element->remove();
        return true;
    }

    /**
     * Las URLs de un elemento: las de assets/ van a statics/<sitio>/, y los enlaces a una página .html, a su ruta.
     *
     * @param \Dom\Element $element
     * @param int $lineOffset Para los problemas de un elemento leído aparte (el contenido de una <template>)
     * @return void
     */
    private function rewriteUrls(\Dom\Element $element, int $lineOffset = 0): void
    {
        foreach (self::URL_ATTRIBUTES as $attribute) {
            if (!$element->hasAttribute($attribute)) {
                continue;
            }
            $value = (string) $element->getAttribute($attribute);
            if (str_contains($attribute, 'srcset')) {
                $candidates = array_map(function (string $candidate): string {
                    $parts = preg_split('/\s+/', trim($candidate), 2) ?: [''];
                    return $this->rewriteUrl($parts[0], false) . (isset($parts[1]) ? ' ' . $parts[1] : '');
                }, explode(',', $value));
                $element->setAttribute($attribute, implode(', ', $candidates));
                continue;
            }
            $element->setAttribute($attribute, $this->rewriteUrl($value, $attribute === 'href', $lineOffset + $element->getLineNo() + 1));
        }
        $action = (string) $element->getAttribute('action');
        if ($element->localName === 'form' && self::formOpensPage((string) $element->getAttribute('method'), $action)) {
            //Sin su «?…»: al enviarse con GET, el navegador lo cambia por los campos.
            $element->setAttribute('action', $this->rewriteUrl((string) preg_replace('/\?[^#]*+/', '', $action), true, $lineOffset + $element->getLineNo() + 1, true));
        }
        if ($element->hasAttribute('formaction') && in_array($element->localName, ['button', 'input'], true)) {
            $action = (string) $element->getAttribute('formaction');
            $form = $element->closest('form, pcs-form');
            $method = $element->getAttribute('formmethod') ?? ($form?->localName === 'form' ? (string) $form->getAttribute('method') : ($form !== null ? 'post' : ''));
            if (self::formOpensPage($method, $action)) {
                $element->setAttribute('formaction', $this->rewriteUrl((string) preg_replace('/\?[^#]*+/', '', $action), true, $lineOffset + $element->getLineNo() + 1, true));
            }
        }
        if ($element->hasAttribute('style')) {
            $element->setAttribute('style', $this->rewriteCssUrls((string) $element->getAttribute('style')));
        }
    }

    /**
     * Si enviar un <form> es abrir una página del sitio, como un enlace: va con GET a un .html relativo. El navegador lee como
     * GET todo method que no sea post ni dialog. Como formOpensPage() de check.js.
     *
     * @param string $method
     * @param string $action
     * @return bool
     */
    public static function formOpensPage(string $method, string $action): bool
    {
        $action = trim($action, self::CSS_BLANKS);
        return !in_array(strtolower($method), ['post', 'dialog'], true) && PublicSite::isRelativeReference($action) && !str_contains($action, '{{')
            && preg_match('/^[^?#]*+(?<=\.html)(?:[?#]|$)/D', $action) === 1;
    }

    /**
     * @param string $url
     * @param bool $mayBePage
     * @param int $line
     * @param bool $isForm La dirección de un <form>, para decirlo en el problema
     * @return string
     */
    private function rewriteUrl(string $url, bool $mayBePage, int $line = 0, bool $isForm = false): string
    {
        $written = $url;
        $url = $this->fromSite($url);
        $asset = self::assetPath(trim($url));
        if ($asset !== null) {
            return $this->slot([CompiledView::URL, PublicSite::staticPath($this->site, $asset)]);
        }
        //Lo que sirve el proyecto, a la raíz del sitio: también «/documentos/…» con la aplicación en una subcarpeta.
        $served = PublicSite::servedPath(trim($url), $this->served);
        if ($served !== null) {
            return $this->slot([CompiledView::URL, $served]);
        }
        //Con el <base> del framework, «#x» iría a la portada: va a la página que se pinta, también desde una parte.
        if ($mayBePage && str_starts_with(trim($url), '#')) {
            return $this->slot([CompiledView::HERE, trim($url)]);
        }
        //Con un {{campo}} no se sabe a qué página irá: no se comprueba ni se reescribe.
        if ($mayBePage && !str_contains($url, '{{') && preg_match('#^(?:\./)?(?|(?:\.\./pages/)?([^/?\#]+)|(?:\.\./)?pages/((?:[^/?\#]+/)+[^/?\#]+))\.html(\#[^\s]*)?$#', trim($url), $match) === 1) {
            $page = $match[1] ?? '';
            if (!in_array($page, $this->pages, true)) {
                if ($isForm) {
                    $this->problemWithFix($line, "El formulario va a la página «{$page}», que no existe.", 'Crea site/' . PublicSite::pagePath($page) . ' o corrige el nombre.');
                } else {
                    $this->problem($line, "el enlace a «{$url}» apunta a una página que no existe");
                }
                return $this->rewriteUrl('#', true);
            }
            if (in_array($page, $this->records, true)) {
                $this->recordLinkProblem($line);
                return $this->rewriteUrl('#', true);
            }
            return $this->slot([CompiledView::PAGE, $page, $match[2] ?? '']);
        }
        //Lo demás de una página anidada, desde la raíz del sitio, como lo resuelve el navegador en una de la raíz; en una marca,
        //para que una segunda lectura no lo vuelva a resolver.
        return $url === $written || str_contains($url, '{{') ? $written : $this->slot([CompiledView::URL, $url]);
    }

    /**
     * Una ruta relativa de una página anidada, como se escribiría desde site/: lo que sigue solo conoce esa forma. En una
     * página de la raíz y en una parte, tal cual. Los «..» de más se quedan en site/, como hace el navegador con la raíz (el
     * error lo da SiteLint).
     *
     * @param string $url
     * @return string
     */
    private function fromSite(string $url): string
    {
        $clean = trim($url);
        if ($this->directory === '' || !PublicSite::isRelativeReference($clean) || str_starts_with($clean, "PCSSLOT{$this->nonce}")) {
            return $url;
        }
        $end = strcspn($clean, '?#');
        $segments = [];
        foreach (explode('/', $this->directory . substr($clean, 0, $end)) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }
        return implode('/', $segments) . substr($clean, $end);
    }

    /**
     * Las url(…) de un CSS, con sus direcciones reescritas. La que no se cierra se queda como está.
     *
     * @param string $css
     * @return string
     */
    private function rewriteCssUrls(string $css): string
    {
        $lower = strtolower($css);
        $result = '';
        $copied = 0;
        $delimiter = -1;
        for ($start = strpos($lower, 'url('); $start !== false; $start = strpos($lower, 'url(', max($start + 1, $copied))) {
            $begin = $start + 4;
            $begin += strspn($css, self::CSS_BLANKS, $begin);
            $quote = in_array($css[$begin] ?? '', ['"', "'"], true) ? $css[$begin] : '';
            $begin += strlen($quote);
            //El siguiente delimitador vale para todas las «url(» que haya antes de él: buscarlo en cada una sería cuadrático.
            $delimiter = $delimiter < $begin ? $begin + strcspn($css, '\'")', $begin) : $delimiter;
            $end = $delimiter + strlen($quote);
            $end += $quote !== '' ? strspn($css, self::CSS_BLANKS, $end) : 0;
            if ($delimiter === $begin || ($css[$end] ?? '') !== ')' || ($quote !== '' && ($css[$delimiter] ?? '') !== $quote)) {
                continue;
            }
            $result .= substr($css, $copied, $start - $copied) . 'url(' . $quote . $this->rewriteUrl(substr($css, $begin, $delimiter - $begin), false) . $quote . ')';
            $copied = $end + 1;
        }
        return $result . substr($css, $copied);
    }

    /**
     * La ruta dentro de assets/ de una URL del diseñador (../assets/x, ./assets/x o assets/x), o null si no es de assets/.
     *
     * @param string $url
     * @return string|null
     */
    public static function assetPath(string $url): ?string
    {
        if (preg_match('#^(?:\./)?(?:\.\./)?assets/(.+)$#', $url, $match) !== 1 || str_contains($match[1], '../')) {
            return null;
        }
        return $match[1];
    }

    /**
     * El HTML con cada marca de sustitución cambiada por los textos que guarda: para buscar en él los {{campos}}.
     *
     * @param string $html
     * @return string
     */
    private function withSlotSources(string $html): string
    {
        return (string) preg_replace_callback('/PCSSLOT' . preg_quote($this->nonce, '/') . 'x(\d+)x/', fn (array $match): string => implode(' ', array_filter($this->slots[(int) $match[1]] ?? [], is_string(...))), $html);
    }

    /**
     * Una marca de sustitución en texto o en un atributo: solo letras y números, para que el serializador no la toque.
     *
     * @param non-empty-list<mixed> $operation Una de CompiledView, con sus argumentos
     * @return string
     */
    private function slot(array $operation): string
    {
        $id = count($this->slots);
        $this->slots[$id] = $operation;
        return "PCSSLOT{$this->nonce}x{$id}x";
    }

    /**
     * Lo mismo, como texto de un comentario.
     *
     * @param non-empty-list<mixed> $operation
     * @return string
     */
    private function commentSlot(array $operation): string
    {
        return 'PCS' . $this->slot($operation);
    }

    /**
     * Una marca de sustitución en un HTML ya serializado, con lo que se va con ella: su comentario, o el atributo entero.
     *
     * @return string Su número es el único grupo
     */
    private function slotPattern(): string
    {
        $slot = 'PCSSLOT' . $this->nonce . 'x(\d+)x';
        return '/(?| [a-z-]+="' . self::ATTRIBUTE_SLOT . $slot . '"|(?:<!--PCS)?' . $slot . '(?:-->)?)/';
    }

    /**
     * Un HTML con marcas de sustitución, en piezas, para el argumento de una operación. Los estáticos de la página no se cargan
     * desde ahí.
     *
     * @param string $html
     * @return list<string|list<mixed>>
     */
    private function argumentPieces(string $html): array
    {
        $pieces = [];
        foreach (preg_split($this->slotPattern(), $html, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [$html] as $index => $part) {
            $operation = $index % 2 === 1 ? ($this->slots[(int) $part] ?? null) : null;
            if ($operation !== null && !in_array($operation[0], [CompiledView::CSS, CompiledView::JS], true)) {
                $pieces[] = $operation;
            } elseif ($index % 2 === 0) {
                self::appendText($pieces, $part);
            }
        }
        return $pieces;
    }

    /**
     * Un texto al final de unas piezas, junto al que ya hubiera; si no es UTF-8, en base64.
     *
     * @param list<string|list<mixed>> $pieces
     * @param string $text
     * @return void
     */
    private static function appendText(array &$pieces, string $text): void
    {
        if ($text === '') {
            return;
        }
        $last = count($pieces) - 1;
        if (!mb_check_encoding($text, 'UTF-8')) {
            $pieces[] = [CompiledView::BYTES, base64_encode($text)];
        } elseif ($last >= 0 && is_string($pieces[$last])) {
            $pieces[$last] .= $text;
        } else {
            $pieces[] = $text;
        }
    }

    /**
     * @param int $line
     * @param string $message
     * @return void
     */
    private function problem(int $line, string $message): void
    {
        $this->problems[] = ['line' => $line, 'message' => MarkRules::printable($message)];
    }

    /**
     * Un problema con su texto entero y su «qué hacer»: la importación los enseña tal cual, sin retocarlos.
     *
     * @param int $line
     * @param string $message
     * @param string $fix
     * @return void
     */
    private function problemWithFix(int $line, string $message, string $fix): void
    {
        $this->problems[] = ['line' => $line, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
    }

    /**
     * La vista final: el HTML del diseñador, con cada marca de sustitución cambiada por su operación.
     *
     * @param string $serialized
     * @return array{pieces:list<string|list<mixed>>,parent:string,problems:array<int,array{line:int,message:string,fix?:string}>,notices:array<int,array{line:int,message:string}>,css:string[],js:string[],parts:string[],formActions:string[],usesImage:bool,usesListControls:bool,title:string,description:string}
     */
    private function result(string $serialized): array
    {
        $pieces = [];
        foreach (preg_split($this->slotPattern(), $serialized, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [$serialized] as $index => $chunk) {
            if ($index % 2 === 0) {
                self::appendText($pieces, $chunk);
            } elseif (isset($this->slots[(int) $chunk])) {
                $pieces[] = $this->slots[(int) $chunk];
            }
        }
        $this->meta['parts'] = array_values(array_unique($this->meta['parts']));
        $this->meta['formActions'] = array_values(array_unique($this->meta['formActions']));
        return ['pieces' => $pieces, 'parent' => $this->parent, 'problems' => $this->problems, 'notices' => $this->notices] + $this->meta;
    }
}
