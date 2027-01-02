<?php

/**
 * SiteRenderer.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use PiecesPHP\Core\Utilities\Helpers\ExtraScripts;
use PiecesPHP\Core\Utilities\Helpers\MetaTags;
use PiecesPHP\Core\Utilities\Helpers\StructuredData;
use PiecesPHP\LocalizationSystem\Controllers\LocalizationSystemController;
use PiecesPHP\Settings\Controllers\SettingsController;

/**
 * SiteRenderer - Pinta las páginas y partes de un sitio desde su vista compilada en caché. Cada vista se compila una vez
 * por huella (la del HTML, la del motor, las reglas y los registros) y se guarda en app/cache/public-site/<sitio>/.
 *
 * Formato de la caché: <tipo>-<nombre>-<huella>.json («--» separa los tramos del nombre), con las piezas de la vista (CompiledView),
 * sus estáticos, partes, título y descripción; al cambiar la huella se escribe la nueva y se borran las anteriores de esa vista.
 * El índice del buscador (SiteSearchIndex) va en la misma carpeta, en search-<huella>.json.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteRenderer
{

    /** Cómo llega el SEO a una página: por defecto (sin pcs-meta), o lo pinta pcs-meta (con o sin datos estructurados). */
    const SEO_DEFAULT = 'default';
    const SEO_MARK = 'mark';
    const SEO_MARK_WITHOUT_STRUCTURED_DATA = 'mark-without-structured-data';

    const SEO_MODES = [self::SEO_DEFAULT, self::SEO_MARK, self::SEO_MARK_WITHOUT_STRUCTURED_DATA];

    /** Lo del <head> del diseñador que el framework sustituye por lo suyo (designerHead()). */
    const DESIGNER_SEO = 'seo';
    const DESIGNER_ROBOTS = 'robots';
    const DESIGNER_THEME_COLOR = 'theme-color';
    const DESIGNER_STRUCTURED_DATA = 'structured-data';
    const DESIGNER_FAVICON = 'favicon';
    const DESIGNER_APPLE_TOUCH_ICON = 'apple-touch-icon';
    const DESIGNER_KINDS = [self::DESIGNER_SEO, self::DESIGNER_ROBOTS, self::DESIGNER_THEME_COLOR, self::DESIGNER_STRUCTURED_DATA, self::DESIGNER_FAVICON, self::DESIGNER_APPLE_TOUCH_ICON];

    /** El cargador del framework, suelto, para las páginas sin configurations.min.js. */
    const LOADER_CSS = 'statics/core/css/pcsphp-loader.css';
    const LOADER_JS = 'statics/core/js/pcsphp-loader.js';
    const LOADER_ELEMENT_JS = 'statics/core/js/helpers-lib/GenericLoaderElement.js';

    /** Partes dentro de partes: más allá, la parte se pinta vacía y se anota. */
    const MAX_PART_DEPTH = 8;

    /** Partes pintadas en una misma página: más allá, vacías y anotadas. La importación rechaza una página que pase. */
    const MAX_PART_RENDERS = 200;

    /**
     * @var int
     */
    private static $compilations = 0;

    /**
     * @var int
     */
    private $depth = 0;

    /**
     * @var int
     */
    private $partRenders = 0;

    /**
     * @var bool Si ya se anotó, en la página que se pinta, que una parte pasó de MAX_PART_DEPTH o de MAX_PART_RENDERS
     */
    private $isPartLimitReported = false;

    /**
     * @var string La página cuya vista guardada no se pudo pintar (refresh()); vacía si ninguna
     */
    private $unpainted = '';

    /**
     * @var bool Si, al pintar la página, una parte se rehizo y sus estáticos no son los que dio pageInfo()
     */
    private $isStale = false;

    /**
     * Las vistas ya resueltas por este objeto (uno por petición): una parte repetida no relee disco ni rehace su huella.
     * @var array<string,array{file:string,view:CompiledView,isStored:bool,meta:array{css:string[],js:string[],parts:string[],formActions:string[],usesImage:bool,usesListControls:bool,title:string,description:string,problems:int}}|null>
     */
    private $resolved = [];

    /**
     * @var array<string,string[]>
     */
    private $listings = [];

    /**
     * @var string
     */
    private $siteDirectory;

    /**
     * @var string
     */
    private $cacheDirectory;

    /**
     * @param string $site
     * @param string|null $siteDirectory La carpeta con pages/ y parts/; null, app/view/<sitio>
     * @param string|null $cacheDirectory null, app/cache/public-site
     */
    public function __construct(public readonly string $site, ?string $siteDirectory = null, ?string $cacheDirectory = null)
    {
        $this->siteDirectory = rtrim($siteDirectory ?? PublicSite::viewDirectory($site), '/');
        $this->cacheDirectory = rtrim($cacheDirectory ?? PublicSite::cacheDirectory(), '/') . '/' . $site;
        MarkRegistry::resetReports();
    }

    /**
     * Cuántas vistas se han compilado en este proceso: las pruebas miran que sin cambios no se recompila.
     *
     * @return int
     */
    public static function compilations(): int
    {
        return self::$compilations;
    }

    /**
     * @return string[]
     */
    public function pages(): array
    {
        return $this->listings['pages'] ??= PublicSite::pageNames($this->siteDirectory . '/' . PublicSite::PAGES_DIRECTORY, false);
    }

    /**
     * @return string[]
     */
    public function parts(): array
    {
        return $this->listings['parts'] ??= PublicSite::namesIn($this->siteDirectory . '/' . PublicSite::PARTS_DIRECTORY);
    }

    /**
     * Lo que el controlador necesita antes de pintar: título y descripción del diseñador, y los estáticos de la página y
     * de todas sus partes, en orden; las hojas de sus acciones de formulario, delante. Null si la página no existe.
     *
     * @param string $page
     * @return array{title:string,description:string,css:string[],js:string[],usesForm:bool}|null
     */
    public function pageInfo(string $page): ?array
    {
        $compiled = $this->compiled(Compiler::KIND_PAGE, $page);
        if ($compiled === null) {
            return null;
        }
        $meta = $compiled['meta'];
        $css = $meta['css'];
        $js = $meta['js'];
        $formActions = $meta['formActions'];
        $usesListControls = $meta['usesListControls'];
        //Las cien primeras distintas, en el orden en que se piden: repetidas, un archivo hecho a mano gastaría segundos.
        $pending = array_slice(array_values(array_unique($meta['parts'])), 0, 100);
        for ($index = 0; $index < count($pending); $index++) {
            $part = $pending[$index];
            $partCompiled = $this->compiled(Compiler::KIND_PART, $part);
            if ($partCompiled === null) {
                continue;
            }
            $css = array_merge($css, $partCompiled['meta']['css']);
            $js = array_merge($js, $partCompiled['meta']['js']);
            $formActions = array_merge($formActions, $partCompiled['meta']['formActions']);
            $usesListControls = $usesListControls || $partCompiled['meta']['usesListControls'];
            if (count($pending) < 100) {
                $pending = array_slice(array_values(array_unique(array_merge($pending, $partCompiled['meta']['parts']))), 0, 100);
            }
        }
        $actionsCss = [];
        foreach (array_unique($formActions) as $action) {
            $definition = FormActionRegistry::resolve($action);
            $js = array_merge($js, $definition['js'] ?? []);
            $actionsCss = array_merge($actionsCss, $definition['css'] ?? []);
        }
        //Antes que las del diseño: a igual especificidad gana la última, y tiene que ser la suya.
        $css = array_merge($actionsCss, $css);
        //Con «Cargar más» o búsqueda, en la página o en una de sus partes, el JavaScript de las listas del kit; después de
        //los del diseñador.
        if ($usesListControls) {
            $listsScript = PublicSite::listScriptURL();
            if ($listsScript !== '') {
                $js[] = $listsScript;
            }
        }
        return [
            'title' => $meta['title'],
            'description' => $meta['description'],
            'css' => array_values(array_unique($css)),
            'js' => array_values(array_unique($js)),
            'usesForm' => $formActions !== [],
        ];
    }

    /**
     * La página pintada; vacía si no existe.
     *
     * @param string $page
     * @param array{resource:string,row:array<string,string>}|null $record En la ficha de un registro, ese registro
     * @return string
     */
    public function renderPage(string $page, ?array $record = null): string
    {
        return $this->paintPage($page, $record) ?? '';
    }

    /**
     * Como renderPage(), pero null si la página no existe, no compila o su vista lanza al pintarse.
     *
     * @param string $page
     * @param array{resource:string,row:array<string,string>}|null $record
     * @return string|null
     */
    public function paintPage(string $page, ?array $record = null): ?string
    {
        $compiled = $this->compiled(Compiler::KIND_PAGE, $page);
        $this->partRenders = 0;
        $this->isPartLimitReported = false;
        $this->unpainted = '';
        $this->isStale = false;
        //Una ficha con problemas no se pinta (falla cerrado, como la importación): el módulo sirve su vista de siempre. Se
        //avisa una vez, no en cada visita.
        if ($compiled !== null && $record !== null && $compiled['meta']['problems'] > 0) {
            PublicSite::logUnique(new \RuntimeException(MarkRules::printable("Sitio público «{$this->site}»: la ficha «{$page}» tiene {$compiled['meta']['problems']} problema(s) al compilarse: se sirve la vista del módulo.")));
            return null;
        }
        $html = $compiled !== null ? $compiled['view']->paint(new MarkContext($this->site, $page, $this, null, $record)) : null;
        $this->unpainted = $compiled !== null && $html === null && $compiled['isStored'] ? $page : '';
        if ($html === null) {
            $this->isStale = false;
        }
        return $html;
    }

    /**
     * Tras pintar una página, si hay que volver a pintarla, con pageInfo() otra vez: porque su vista guardada no se pudo pintar y
     * se ha rehecho, o porque una parte rehecha lleva otros estáticos, que van en el <head>, antes que ella. Cada vista se rehace
     * una vez por objeto.
     *
     * @param string $page
     * @return bool
     */
    public function refresh(string $page): bool
    {
        if ($this->unpainted !== '') {
            $isPage = $this->unpainted === $page;
            $this->unpainted = '';
            return $isPage && $this->rebuild(Compiler::KIND_PAGE, $page) !== null;
        }
        $isStale = $this->isStale;
        $this->isStale = false;
        return $isStale;
    }

    /**
     * Una vista guardada que se lee bien y no se puede pintar, compilada otra vez; null, y no se escribe nada, si no cambiaría.
     *
     * @param string $kind
     * @param string $name
     * @return array{file:string,view:CompiledView,isStored:bool,meta:array{css:string[],js:string[],parts:string[],formActions:string[],usesImage:bool,usesListControls:bool,title:string,description:string,problems:int}}|null
     */
    private function rebuild(string $kind, string $name): ?array
    {
        $key = "{$kind}\0{$name}";
        $broken = $this->resolved[$key] ?? null;
        if ($broken === null || !$broken['isStored']) {
            return null;
        }
        //La que falla no se vuelve a intentar en esta petición.
        $this->resolved[$key] = ['isStored' => false] + $broken;
        try {
            $rebuilt = $this->compileOrLoad($kind, $name, $broken['view']);
        } catch (\Throwable $e) {
            log_exception($e);
            $rebuilt = null;
        }
        if ($rebuilt !== null) {
            $this->resolved[$key] = $rebuilt;
        }
        return $rebuilt;
    }

    /**
     * Una parte pintada con el contexto de la página que la pide; vacía si no existe o si se anida demasiado.
     *
     * @param string $name
     * @param MarkContext $context
     * @return string
     */
    public function renderPart(string $name, MarkContext $context): string
    {
        if ($this->depth >= self::MAX_PART_DEPTH || $this->partRenders >= self::MAX_PART_RENDERS) {
            if (!$this->isPartLimitReported) {
                $this->isPartLimitReported = true;
                MarkRegistry::report($context, 'la parte «' . MarkRegistry::reportedName($name) . '» pasa de ' . self::MAX_PART_DEPTH . ' niveles o de ' . self::MAX_PART_RENDERS . ' partes por página: se pinta vacía, y las demás que pasen también');
            }
            return '';
        }
        $this->partRenders++;
        $compiled = $this->compiled(Compiler::KIND_PART, $name);
        if ($compiled === null) {
            MarkRegistry::report($context, 'la parte «' . MarkRegistry::reportedName($name) . '» no existe: se pinta vacía');
            return '';
        }
        $this->depth++;
        try {
            $html = $compiled['view']->paint($context, true);
            $rebuilt = $html === null ? $this->rebuild(Compiler::KIND_PART, $name) : null;
            if ($rebuilt === null) {
                return $html ?? '';
            }
            //Lo que pageInfo() leyó de la parte: si cambia, la página se pinta otra vez (refresh()).
            $read = array_flip(['css', 'js', 'parts', 'formActions', 'usesListControls']);
            $this->isStale = $this->isStale || array_intersect_key($rebuilt['meta'], $read) !== array_intersect_key($compiled['meta'], $read);
            return $rebuilt['view']->paint($context, true) ?? '';
        } finally {
            $this->depth--;
        }
    }

    /**
     * La vista compilada de una página o parte, compilándola si su huella cambió. Null si su HTML no existe o si
     * compilar o guardar falla (queda en el registro de errores y el controlador sirve la página del framework).
     *
     * @param string $kind
     * @param string $name
     * @return array{file:string,view:CompiledView,isStored:bool,meta:array{css:string[],js:string[],parts:string[],formActions:string[],usesImage:bool,usesListControls:bool,title:string,description:string,problems:int}}|null
     */
    public function compiled(string $kind, string $name): ?array
    {
        $key = "{$kind}\0{$name}";
        if (!array_key_exists($key, $this->resolved)) {
            try {
                $this->resolved[$key] = $this->compileOrLoad($kind, $name);
            } catch (\Throwable $e) {
                log_exception($e);
                $this->resolved[$key] = null;
            }
        }
        return $this->resolved[$key];
    }

    /**
     * La huella de una vista compilada: con otro motor, otro sitio, otras reglas o el HTML cambiado, otro archivo.
     *
     * @param string $engine PublicSite::ENGINE_VERSION; las pruebas pasan otro para fabricar la vista de un motor anterior
     * @param string $kind
     * @param string $name
     * @param string $html
     * @param string[] $pages
     * @param string[] $parts
     * @param array<string,string> $records Recurso => página de su ficha
     * @param string[] $served Los prefijos que sirve el proyecto: cambian a dónde va un enlace
     * @return string
     */
    private function fingerprint(string $engine, string $kind, string $name, string $html, array $pages, array $parts, array $records = [], array $served = []): string
    {
        return substr(hash('sha256', implode("\0", [
            $engine,
            MarkRules::fingerprint(),
            implode(',', MarkRegistry::names()),
            json_encode(array_map(fn (ResourceContract $c): array => $c->fields, ResourceRegistry::all())) ?: '',
            //El compilador decide con ellos: un filtro nuevo sin tocar campos ni HTML dejaría la vista vieja.
            json_encode(array_map(fn (ResourceContract $c): array => array_map(fn (string $filter): bool => $c->hasFilterOptions($filter), array_combine(array_keys($c->filters), array_keys($c->filters))), ResourceRegistry::all())) ?: '',
            json_encode(array_map(fn (ResourceContract $c): array => $c->search, ResourceRegistry::all())) ?: '',
            implode(',', FormActionRegistry::names()),
            implode(',', MarkRegistry::brandNames()),
            $this->site,
            implode(',', $pages),
            implode(',', $parts),
            json_encode($records) ?: '',
            implode(',', $served),
            $kind,
            $name,
            hash('sha256', $html),
        ])), 0, 24);
    }

    /**
     * @param string $kind
     * @param string $name
     * @param CompiledView|null $broken La guardada, si no se pudo pintar: se compila otra vez, y null si sale la misma
     * @return array{file:string,view:CompiledView,isStored:bool,meta:array{css:string[],js:string[],parts:string[],formActions:string[],usesImage:bool,usesListControls:bool,title:string,description:string,problems:int}}|null
     */
    private function compileOrLoad(string $kind, string $name, ?CompiledView $broken = null): ?array
    {
        $directory = $kind === Compiler::KIND_PAGE ? PublicSite::PAGES_DIRECTORY : PublicSite::PARTS_DIRECTORY;
        $source = "{$this->siteDirectory}/{$directory}/{$name}.html";
        $isValid = $kind === Compiler::KIND_PAGE ? PublicSite::isValidPageName($name) : PublicSite::isValidName($name);
        if (!$isValid || !is_file($source)) {
            return null;
        }
        $html = (string) file_get_contents($source);
        $pages = $this->pages();
        $parts = $this->parts();
        $records = PublicSite::recordPagesIn($this->siteDirectory);
        $served = PublicSite::servedPrefixesIn($this->siteDirectory);
        $fingerprint = $this->fingerprint(PublicSite::ENGINE_VERSION, $kind, $name, $html, $pages, $parts, $records, $served);
        $cacheName = "{$kind}-" . str_replace('/', '--', $name);
        $base = "{$this->cacheDirectory}/{$cacheName}-{$fingerprint}";
        $stored = $broken !== null ? null : CompiledView::read("{$base}.json");
        if ($stored !== null) {
            return ['file' => "{$base}.json", 'view' => new CompiledView($stored['pieces'], $stored['parent']), 'isStored' => true, 'meta' => self::normalizeMeta($stored['meta'])];
        }

        self::$compilations++;
        //Con las fichas: un enlace a una ficha no lleva a ningún registro (T8) y no se reescribe a una página sin ruta.
        $result = (new Compiler($this->site, $pages, $parts, $records, $served))->compile($html, $kind, $name);
        if ($broken !== null && $broken->isMadeOf($result['pieces'], $result['parent'])) {
            return null;
        }
        $context = new MarkContext($this->site, $name);
        foreach ($result['problems'] as $problem) {
            MarkRegistry::report($context, "{$directory}/{$name}.html, línea {$problem['line']}: {$problem['message']}", false);
        }
        $meta = self::normalizeMeta($result);
        try {
            self::storeInCache($this->cacheDirectory, basename($base) . '.json', CompiledView::write($result['pieces'], $result['parent'], $meta));
        } catch (\Throwable $e) {
            log_exception($e);
            return null;
        }
        foreach (glob("{$this->cacheDirectory}/{$cacheName}-*") ?: [] as $old) {
            //Con la huella exacta: «page-a-*» también casa con las de la página «a-b». Los .php son de motores anteriores.
            if ($old !== "{$base}.json" && preg_match('/^' . preg_quote("{$cacheName}-", '/') . '[0-9a-f]{24}\.(php|json)$/', basename($old)) === 1) {
                @unlink($old); //RETORNO-IGNORADO: una vista vieja que no se borra no se vuelve a leer: su huella ya no casa
            }
        }
        return ['file' => "{$base}.json", 'view' => new CompiledView($result['pieces'], $result['parent']), 'isStored' => false, 'meta' => $meta];
    }

    /**
     * Borra todas las vistas compiladas de un sitio y el índice de su buscador (la importación lo hace al cambiar el sitio), y
     * nada más: otro archivo se queda y no cuenta; una carpeta se queda y cuenta. Si la caché es un enlace simbólico no se toca, y cuenta.
     *
     * @return int Lo que no se pudo borrar
     */
    public function clearCache(): int
    {
        if (is_link($this->cacheDirectory)) {
            return 1;
        }
        $left = 0;
        foreach (glob("{$this->cacheDirectory}/*") ?: [] as $file) {
            if (!is_file($file)) {
                $left++;
            } elseif (preg_match('/^(?:(?:page|part)-.+-[0-9a-f]{24}\.(?:php|json)|search-[0-9a-f]{24}\.json)(?:\.tmp-[0-9a-f]{8})?$/D', basename($file)) === 1) {
                $left += unlink($file) ? 0 : 1;
            }
        }
        return $left;
    }

    /**
     * Lo que va al final del <head> de cada página: lo que lee el JavaScript del framework, el SEO (si la página no trae
     * pcs-meta), el favicon, la regla de las imágenes de marca, las fuentes, la hoja del cargador y los scripts extra.
     *
     * @param MarkContext $context
     * @param string $seoMode SEO_DEFAULT, SEO_MARK o SEO_MARK_WITHOUT_STRUCTURED_DATA: lo decide el compilador
     * @return string
     */
    public static function headFragment(MarkContext $context, string $seoMode = self::SEO_DEFAULT): string
    {
        $metas = [
            'cache-stamp' => (string) get_config('cacheStamp'),
            'lang-messages-from-server-url' => base64_encode((string) LocalizationSystemController::routeName('get-lang-messages-by-group', [], true)),
            'config-admin-url' => base64EncodeOrDefault(jsonEncodeFallbackNull(get_config('admin_url')), '{}'),
            'front-configurations' => base64EncodeOrDefault(jsonEncodeFallbackNull(get_front_configurations()), '[]'),
        ];
        $html = '';
        foreach ($metas as $name => $value) {
            $html .= '<meta name="' . $name . '" value="' . escape_html($value) . '">';
        }
        if ($seoMode === self::SEO_DEFAULT && !PublicSite::isGlobalExcluded('seo')) {
            $html .= MetaTags::getMetaTagsGeneric() . MetaTags::getMetaTagsOpenGraph() . StructuredData::get();
        }
        $html .= self::faviconTag();
        $dark = '.brand-image-light{display:none}html[data-theme="%1$s"] .brand-image-dark{display:revert}html[data-theme="%1$s"] .invert-on-dark{filter:invert(1)}';
        $html .= '<style>.brand-image-dark{display:none}html[data-theme="dark"] ' . sprintf($dark, 'dark') . '@media (prefers-color-scheme:dark){html[data-theme="auto"] ' . sprintf($dark, 'auto') . '}</style>';
        if (!PublicSite::isGlobalExcluded('fonts')) {
            ob_start();
            load_font();
            $html .= (string) ob_get_clean();
        }
        if (!PublicSite::isGlobalExcluded('loader')) {
            $html .= '<link rel="stylesheet" href="' . escape_html(add_cache_stamp_to_url(baseurl(self::LOADER_CSS))) . '">';
        }
        return $html . (PublicSite::isGlobalExcluded('scripts') ? '' : ExtraScripts::getScriptsFor(ExtraScripts::ZONE_PUBLIC, ExtraScripts::POSITION_HEAD));
    }

    /**
     * Lo que va al principio del <body>: los scripts extra del panel de ese punto.
     *
     * @param MarkContext $context
     * @return string
     */
    public static function bodyStartFragment(MarkContext $context): string
    {
        return PublicSite::isGlobalExcluded('scripts') ? '' : ExtraScripts::getScriptsFor(ExtraScripts::ZONE_PUBLIC, ExtraScripts::POSITION_BODY_START);
    }

    /**
     * Lo que va al final del <body>: el JavaScript del cargador (si no viene ya con configurations.min.js) y los scripts extra.
     *
     * @param MarkContext $context
     * @return string
     */
    public static function bodyEndFragment(MarkContext $context): string
    {
        $html = '';
        if (!PublicSite::isGlobalExcluded('loader') && !self::frameworkJsLoaded()) {
            //El elemento antes que su envoltorio: así no tiene que pedirlo él (su red de seguridad).
            $html .= '<script src="' . escape_html(add_cache_stamp_to_url(baseurl(self::LOADER_ELEMENT_JS))) . '"></script>';
            $html .= '<script src="' . escape_html(add_cache_stamp_to_url(baseurl(self::LOADER_JS))) . '"></script>';
        }
        return $html . (PublicSite::isGlobalExcluded('scripts') ? '' : ExtraScripts::getScriptsFor(ExtraScripts::ZONE_PUBLIC, ExtraScripts::POSITION_BODY_END));
    }

    /**
     * Los atributos del <html> que se deciden al servir, escapados y con un espacio delante: data-theme y data-loader-*.
     *
     * @param array<string,string> $designer Los mismos atributos del diseñador: se pintan los suyos si ese global se excluye
     * @return string
     */
    public static function htmlAttributes(array $designer): string
    {
        $values = [];
        $designerLoader = array_filter($designer, fn (string $name): bool => str_starts_with($name, 'data-loader-'), \ARRAY_FILTER_USE_KEY);
        if (PublicSite::isGlobalExcluded('theme')) {
            $values += array_key_exists('data-theme', $designer) ? ['data-theme' => $designer['data-theme']] : [];
        } else {
            $values['data-theme'] = SettingsController::accessibilityThemeMode();
        }
        $values += PublicSite::isGlobalExcluded('loader') ? $designerLoader : SettingsController::loaderAttributeValues();
        $attributes = '';
        foreach ($values as $name => $value) {
            if (MarkRegistry::isSafeAttributeName($name)) {
                $attributes .= ' ' . $name . '="' . escape_html($value) . '"';
            }
        }
        return $attributes;
    }

    /**
     * Un elemento del <head> del diseñador que el framework sustituye: se pinta solo si el framework no pinta el suyo.
     *
     * @param string $kind Un DESIGNER_*
     * @param string $html El elemento, ya reescrito por el compilador
     * @param string $seoMode SEO_DEFAULT, SEO_MARK o SEO_MARK_WITHOUT_STRUCTURED_DATA
     * @return string
     */
    public static function designerHead(string $kind, string $html, string $seoMode): string
    {
        $frameworkSeo = $seoMode !== self::SEO_DEFAULT || !PublicSite::isGlobalExcluded('seo');
        $replaced = match ($kind) {
            self::DESIGNER_FAVICON => self::publicFavicon() !== null,
            self::DESIGNER_APPLE_TOUCH_ICON => self::publicFavicon() !== null && SettingsController::appleTouchIcon() !== null,
            self::DESIGNER_ROBOTS => $frameworkSeo && MetaTags::getRobots() !== null,
            self::DESIGNER_THEME_COLOR => $frameworkSeo && MetaTags::getThemeColor() !== null,
            self::DESIGNER_STRUCTURED_DATA => $frameworkSeo && $seoMode !== self::SEO_MARK_WITHOUT_STRUCTURED_DATA,
            default => $frameworkSeo,
        };
        return $replaced ? '' : $html;
    }

    /**
     * Qué es, para el framework, un elemento del <head> del diseñador (DESIGNER_*), o null si no lo sustituye.
     *
     * @param string $tag
     * @param string $name
     * @param string $property
     * @param string $rel
     * @param string $hreflang
     * @param string $type
     * @return string|null
     */
    public static function designerHeadKind(string $tag, string $name, string $property, string $rel, string $hreflang, string $type): ?string
    {
        $name = mb_strtolower(trim($name));
        $property = mb_strtolower(trim($property));
        $rels = preg_split('/\s+/', mb_strtolower(trim($rel)), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        return match (true) {
            $tag === 'title' => self::DESIGNER_SEO,
            $tag === 'meta' && $name === 'robots' => self::DESIGNER_ROBOTS,
            $tag === 'meta' && $name === 'theme-color' => self::DESIGNER_THEME_COLOR,
            $tag === 'meta' && (in_array($name, ['description', 'keywords', 'author'], true) || str_starts_with($name, 'twitter:') || str_starts_with($property, 'og:') || str_starts_with($property, 'twitter:')) => self::DESIGNER_SEO,
            $tag === 'link' && array_intersect(['apple-touch-icon', 'apple-touch-icon-precomposed'], $rels) !== [] => self::DESIGNER_APPLE_TOUCH_ICON,
            $tag === 'link' && in_array('icon', $rels, true) => self::DESIGNER_FAVICON,
            $tag === 'link' && (in_array('canonical', $rels, true) || (in_array('alternate', $rels, true) && trim($hreflang) !== '')) => self::DESIGNER_SEO,
            $tag === 'script' && mb_strtolower(trim($type)) === 'application/ld+json' => self::DESIGNER_STRUCTURED_DATA,
            default => null,
        };
    }

    /**
     * El favicon de Configuración y, si se puede, su apple-touch-icon (H673); vacío si se excluyó o no hay favicon.
     *
     * @return string
     */
    public static function faviconTag(): string
    {
        $favicon = self::publicFavicon();
        if ($favicon === null) {
            return '';
        }
        $touchIcon = SettingsController::appleTouchIcon();
        return '<link rel="icon" href="' . escape_html(add_cache_stamp_to_url($favicon)) . '">'
            . ($touchIcon !== null ? '<link rel="apple-touch-icon" href="' . escape_html(baseurl($touchIcon)) . '">' : '');
    }

    /**
     * El favicon de Configuración, recortado; null si se excluyó o no hay. Sin tocar el apple-touch-icon.
     *
     * @return string|null
     */
    private static function publicFavicon(): ?string
    {
        $favicon = get_config('favicon');
        return PublicSite::isGlobalExcluded('favicon') || !is_string($favicon) || trim($favicon) === '' ? null : trim($favicon);
    }

    /**
     * Si la página ya carga configurations.min.js, que trae el cargador: con pcs-form o useShared('framework-js').
     *
     * @return bool
     */
    private static function frameworkJsLoaded(): bool
    {
        $assets = get_config('global_assets');
        $js = is_array($assets) && is_array($assets['js'] ?? null) ? $assets['js'] : [];
        foreach ($js as $file) {
            if (is_string($file) && str_ends_with((string) strtok($file, '?#'), 'configurations.min.js')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string,mixed> $meta
     * @return array{css:string[],js:string[],parts:string[],formActions:string[],usesImage:bool,usesListControls:bool,title:string,description:string,problems:int}
     */
    private static function normalizeMeta(array $meta): array
    {
        $strings = fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
        return [
            'css' => $strings($meta['css'] ?? []),
            'js' => $strings($meta['js'] ?? []),
            'parts' => $strings($meta['parts'] ?? []),
            'formActions' => $strings($meta['formActions'] ?? []),
            'usesImage' => ($meta['usesImage'] ?? false) === true,
            'usesListControls' => ($meta['usesListControls'] ?? false) === true,
            'title' => is_string($meta['title'] ?? null) ? $meta['title'] : '',
            'description' => is_string($meta['description'] ?? null) ? $meta['description'] : '',
            //Al compilar llegan los problemas; guardados, su cuenta.
            'problems' => is_array($meta['problems'] ?? null) ? count($meta['problems']) : (is_int($meta['problems'] ?? null) ? $meta['problems'] : 0),
        ];
    }

    /**
     * Guarda un archivo en la caché de un sitio, entero o nada; crea la carpeta si falta.
     *
     * @param string $directory La de ese sitio
     * @param string $name
     * @param string $content
     * @return void
     * @throws \RuntimeException Si no se puede, o si la carpeta es un enlace simbólico
     */
    public static function storeInCache(string $directory, string $name, string $content): void
    {
        $previousUmask = umask(0002);
        try {
            if (is_link($directory)) {
                throw new \RuntimeException("La caché del sitio público es un enlace simbólico, y ahí no se escribe: {$directory}");
            }
            if (!InheritedDirectory::createOrWarn($directory)) {
                throw new \RuntimeException("No se pudo crear la caché del sitio público: {$directory}");
            }
            self::writeAtomically("{$directory}/{$name}", $content);
        } finally {
            umask($previousUmask);
        }
    }

    /**
     * @param string $file
     * @param string $content
     * @return void
     * @throws \RuntimeException
     */
    private static function writeAtomically(string $file, string $content): void
    {
        $temporary = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($temporary, $content, \LOCK_EX) !== strlen($content) || !rename($temporary, $file)) {
            @unlink($temporary); //RETORNO-IGNORADO: el temporal a medias no se queda; si no existe, no hay nada que borrar
            throw new \RuntimeException("No se pudo guardar en la caché del sitio público: {$file}");
        }
    }
}
