<?php

/**
 * PublicSite.php
 */

namespace PiecesPHP\PublicSite;

use App\Controller\PublicAreaController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Routing\RouteGroupAdapter;
use PiecesPHP\Core\Utilities\Helpers\MetaTags;
use PiecesPHP\Settings\Controllers\SettingsController;

/**
 * PublicSite - El sitio público hecho con marcas (ADR 0084): qué sitio sirve el proyecto, dónde vive cada cosa y cómo se
 * llama la ruta de cada página. El sitio está en app/view/<sitio>/ (pages/, parts/, pcs.json) y sus estáticos en
 * statics/<sitio>/; lo activa `$config['public_site']`, vacío de fábrica.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublicSite
{

    const CONFIG_KEY = 'public_site';

    /** Sube cuando cambia lo que escribe el compilador: invalida todas las vistas compiladas. */
    const ENGINE_VERSION = '11';

    const MANIFEST = 'pcs.json';

    /** Qué página es la ficha de cada recurso ({"recurso": "página"}); lo escribe la importación. */
    const RECORDS_FILE = 'records.json';

    /** Qué páginas listan cada recurso en su propio HTML ({"recurso": ["página", …]}); lo escribe la importación. */
    const LISTS_FILE = 'lists.json';

    const PAGES_DIRECTORY = 'pages';
    const PARTS_DIRECTORY = 'parts';
    const ASSETS_DIRECTORY = 'assets';

    /** Relativa a basepath(); app/cache no se sirve y git la ignora. */
    const CACHE_DIRECTORY = 'app/cache/public-site';

    /** Estas páginas toman la ruta que ya tenía el framework, con su nombre: los correos y el panel enlazan a ellas. */
    const FRAMEWORK_PAGES = [
        'index' => 'index',
        'contact' => 'contact',
    ];

    /** Su dirección chocaría con otra zona o con una ruta del framework: la comprobación las rechaza. */
    const RESERVED_PAGES = ['admin', 'core', 'statics', 'terminal', 'tokens', 'components', 'unsubscribe', 'general', 'site'];

    /** Carpetas del proyecto que no se sirven (o no deben): un prefijo servido no empieza por ellas. */
    const SERVED_RESERVED = ['app', 'vendor', 'tmp', 'dumps'];

    /** Lo global del framework que llega a cada página por defecto; excludeGlobals() quita lo nombrado. */
    const GLOBALS = ['seo', 'favicon', 'theme', 'loader', 'scripts', 'fonts'];

    /** Lo del framework que solo llega si se pide con useShared(). */
    const SHARED = ['framework-js'];

    /**
     * @var bool
     */
    private static $misconfigurationLogged = false;

    /**
     * @var array<string,true>
     */
    private static $excludedGlobals = [];

    /**
     * @var array<string,true>
     */
    private static $sharedGlobals = [];

    /**
     * Quita del sitio, en esta petición, lo global nombrado (GLOBALS); se llama antes de pintar.
     *
     * @param string ...$names
     * @return void
     * @throws \InvalidArgumentException Si un nombre no está en GLOBALS
     */
    public static function excludeGlobals(string ...$names): void
    {
        self::assertNames($names, self::GLOBALS, 'excludeGlobals');
        foreach ($names as $name) {
            self::$excludedGlobals[$name] = true;
        }
    }

    /**
     * Añade al sitio, en esta petición, lo compartido nombrado (SHARED); se llama antes de pintar.
     *
     * @param string ...$names
     * @return void
     * @throws \InvalidArgumentException Si un nombre no está en SHARED
     */
    public static function useShared(string ...$names): void
    {
        self::assertNames($names, self::SHARED, 'useShared');
        foreach ($names as $name) {
            self::$sharedGlobals[$name] = true;
        }
    }

    /**
     * Si lo global nombrado se excluyó con excludeGlobals().
     *
     * @param string $name
     * @return bool
     */
    public static function isGlobalExcluded(string $name): bool
    {
        return isset(self::$excludedGlobals[$name]);
    }

    /**
     * Si lo compartido nombrado se pidió con useShared().
     *
     * @param string $name
     * @return bool
     */
    public static function isShared(string $name): bool
    {
        return isset(self::$sharedGlobals[$name]);
    }

    /**
     * Si la página conserva el JavaScript global del framework (jQuery, Fomantic, configurations.min.js): con pcs-form o useShared('framework-js').
     *
     * @param bool $usesForm
     * @return bool
     */
    public static function keepsFrameworkJs(bool $usesForm): bool
    {
        return $usesForm || self::isShared('framework-js');
    }

    /**
     * Vuelve a lo de fábrica: nada excluido ni compartido (las pruebas).
     *
     * @return void
     */
    public static function resetGlobals(): void
    {
        self::$excludedGlobals = [];
        self::$sharedGlobals = [];
    }

    /**
     * @param string[] $names
     * @param string[] $valid
     * @param string $method
     * @return void
     * @throws \InvalidArgumentException
     */
    private static function assertNames(array $names, array $valid, string $method): void
    {
        foreach ($names as $name) {
            if (!in_array($name, $valid, true)) {
                throw new \InvalidArgumentException("PublicSite::{$method}(): «{$name}» no vale; los válidos son " . implode(', ', $valid) . '.');
            }
        }
    }

    /**
     * El sitio activo: `$config['public_site']` con forma de nombre y su app/view/<sitio>/pcs.json en disco; si no, null.
     *
     * @return string|null
     */
    public static function activeSite(): ?string
    {
        $site = get_config(self::CONFIG_KEY);
        if (!is_string($site) || trim($site) === '') {
            return null;
        }
        $site = trim($site);
        if (!self::isValidName($site) || !is_file(self::viewDirectory($site) . '/' . self::MANIFEST)) {
            //Una vez por proceso y como error único: se consulta en cada petición y en cada ruta.
            if (self::$misconfigurationLogged) {
                return null;
            }
            self::$misconfigurationLogged = true;
            self::logUnique(new \RuntimeException("\$config['" . self::CONFIG_KEY . "'] = «{$site}» no es un sitio importado (falta app/view/{$site}/" . self::MANIFEST . "): no se sirve."));
            return null;
        }
        return $site;
    }

    /**
     * Anota un error del sitio una sola vez en el registro, aunque se repita en cada petición.
     *
     * @param \Throwable $e
     * @return void
     */
    public static function logUnique(\Throwable $e): void
    {
        (new GenericHandler($e))->loggingUniqueMessage();
    }

    /**
     * Las direcciones ya registradas en los grupos de rutas (grupo + patrón, sin «[/]» ni barra final), leídas sin tocar
     * el registro: una página del sitio con la misma dirección haría que FastRoute tumbara todas las peticiones.
     *
     * @return array<string,string> Dirección => nombre de la ruta
     */
    public static function takenPaths(): array
    {
        $taken = [];
        $groups = (new \ReflectionProperty(RouteGroupAdapter::class, 'groups'))->getValue();
        $routesProperty = new \ReflectionProperty(RouteGroupAdapter::class, 'routes');
        foreach (is_array($groups) ? $groups : [] as $group) {
            if (!$group instanceof RouteGroupAdapter) {
                continue;
            }
            $routes = $routesProperty->getValue($group);
            foreach (is_array($routes) ? $routes : [] as $route) {
                $segment = $route instanceof Route ? $route->routeSegment() : null;
                $name = $route instanceof Route ? $route->name() : null;
                if (is_string($segment)) {
                    $taken[self::normalizePath(rtrim($group->getGroupSegment(), '/') . $segment)] = is_string($name) ? $name : '';
                }
            }
        }
        return $taken;
    }

    /**
     * @param string $path
     * @return string
     */
    public static function normalizePath(string $path): string
    {
        return '/' . trim((string) preg_replace('#\[/\]$#', '', $path), '/');
    }

    /**
     * Las páginas del sitio que reciben ruta propia: sin las del framework (index, contact), sin las reservadas y sin las
     * que ya tienen la dirección tomada por otra ruta (se anotan y se saltan).
     *
     * @param string[] $pages
     * @param string $groupSegment El segmento del grupo de la zona pública
     * @param array<string,string> $taken takenPaths()
     * @return array{pages:string[],skipped:array<string,string>} Página => la ruta que tenía su dirección
     */
    public static function registrablePages(array $pages, string $groupSegment, array $taken): array
    {
        $registrable = [];
        $skipped = [];
        foreach ($pages as $page) {
            if (array_key_exists($page, self::FRAMEWORK_PAGES) || in_array($page, self::RESERVED_PAGES, true)) {
                continue;
            }
            $path = self::normalizePath(rtrim($groupSegment, '/') . "/{$page}");
            if (isset($taken[$path])) {
                $skipped[$page] = $taken[$path];
                continue;
            }
            $registrable[] = $page;
        }
        return ['pages' => $registrable, 'skipped' => $skipped];
    }

    /**
     * @param string $name
     * @return bool
     */
    public static function isValidName(string $name): bool
    {
        return preg_match('/' . MarkRules::namePattern() . '/D', $name) === 1;
    }

    /**
     * @param string $site
     * @return string Absoluta, sin barra final
     */
    public static function viewDirectory(string $site): string
    {
        return rtrim(basepath("app/view/{$site}"), '/');
    }

    /**
     * @param string $site
     * @return string Absoluta, sin barra final
     */
    public static function staticsDirectory(string $site): string
    {
        return rtrim(basepath("statics/{$site}"), '/');
    }

    /**
     * La ruta de un estático del sitio para set_custom_assets() y baseurl().
     *
     * @param string $site
     * @param string $relative Relativa a la carpeta assets/ del diseñador
     * @return string
     */
    public static function staticPath(string $site, string $relative): string
    {
        return "statics/{$site}/" . ltrim($relative, '/');
    }

    /**
     * @return string Absoluta, sin barra final
     */
    public static function cacheDirectory(): string
    {
        return rtrim(basepath(self::CACHE_DIRECTORY), '/');
    }

    /**
     * El grupo de traducciones de las marcas pcs-text del sitio.
     *
     * @param string $site
     * @return string
     */
    public static function langGroup(string $site): string
    {
        return "public-site-{$site}";
    }

    /**
     * @param string $site
     * @return string[] Los nombres, ordenados
     */
    public static function pages(string $site): array
    {
        return self::namesIn(self::viewDirectory($site) . '/' . self::PAGES_DIRECTORY);
    }

    /**
     * Las fichas del sitio: qué página pinta el registro de cada recurso (app/view/<sitio>/records.json). Ausente o roto,
     * ninguna; una entrada sin forma de nombre se salta.
     *
     * @param string $site
     * @return array<string,string> Recurso => página
     */
    public static function recordPages(string $site): array
    {
        return self::recordPagesIn(self::viewDirectory($site));
    }

    /**
     * Las fichas de la vista de una carpeta (la del sitio o la de una prueba): su records.json.
     *
     * @param string $directory
     * @return array<string,string> Recurso => página
     */
    public static function recordPagesIn(string $directory): array
    {
        $file = rtrim($directory, '/') . '/' . self::RECORDS_FILE;
        $raw = is_file($file) ? file_get_contents($file) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $records = [];
        foreach (is_array($decoded) ? $decoded : [] as $resource => $page) {
            if (is_string($resource) && is_string($page) && self::isValidName($resource) && self::isValidName($page)) {
                $records[$resource] = $page;
            }
        }
        ksort($records, \SORT_STRING);
        return $records;
    }

    /**
     * Las páginas de la vista de una carpeta que listan cada recurso: su lists.json. Sin él (un sitio importado antes de
     * H788), se leen las páginas; roto, ninguna; una entrada sin forma de nombre se salta.
     *
     * @param string $directory
     * @return array<string,string[]> Recurso => las páginas
     */
    public static function listPagesIn(string $directory): array
    {
        $directory = rtrim($directory, '/');
        $file = "{$directory}/" . self::LISTS_FILE;
        if (!is_file($file)) {
            return SiteImporter::listPages("{$directory}/" . self::PAGES_DIRECTORY);
        }
        $raw = file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $lists = [];
        foreach (is_array($decoded) ? $decoded : [] as $resource => $pages) {
            if (!is_string($resource) || !self::isValidName($resource) || !is_array($pages)) {
                continue;
            }
            $lists[$resource] = array_values(array_filter($pages, fn (mixed $page): bool => is_string($page) && self::isValidName($page)));
        }
        return $lists;
    }

    /**
     * La página del sitio activo que lista el recurso, para que el listado de fábrica del módulo lleve a ella (H788): la
     * única servible que lo lista en su propio HTML; si son varias, sin contar la portada (index). Null sin sitio activo,
     * si ninguna lo lista o si quedan varias.
     *
     * @param string $resource
     * @return string|null
     */
    public static function listingPage(string $resource): ?string
    {
        $site = self::activeSite();
        if ($site === null) {
            return null;
        }
        $pages = array_values(array_intersect(self::listPagesIn(self::viewDirectory($site))[$resource] ?? [], self::servablePages($site)));
        //La portada suele traer «lo último» además de la página propia del recurso: con varias, no cuenta.
        if (count($pages) > 1) {
            $pages = array_values(array_diff($pages, ['index']));
        }
        return count($pages) === 1 ? $pages[0] : null;
    }

    /**
     * Las páginas que se sirven sueltas: todas menos las fichas, que solo pinta el módulo con su registro.
     *
     * @param string $site
     * @return string[] Los nombres, ordenados
     */
    public static function servablePages(string $site): array
    {
        return array_values(array_diff(self::pages($site), self::recordPages($site)));
    }

    /**
     * Una página del sitio activo, o null si no hay sitio, no tiene esa página o es una ficha. Solo carga los estáticos
     * del diseñador: los CSS del framework no van, y su JavaScript solo con pcs-form o useShared('framework-js').
     *
     * @param string $page
     * @param ResponseRoute $res
     * @return ResponseRoute|null
     */
    public static function servePage(string $page, ResponseRoute $res): ?ResponseRoute
    {
        $site = self::activeSite();
        if ($site === null || !in_array($page, self::servablePages($site), true)) {
            return null;
        }
        return self::respond($site, $page, $res, null);
    }

    /**
     * Si el sitio activo trae la ficha del recurso: el módulo se ahorra montar la fila cuando no la hay.
     *
     * @param string $resource
     * @return bool
     */
    public static function hasRecordPage(string $resource): bool
    {
        $site = self::activeSite();
        return $site !== null && isset(self::recordPages($site)[$resource]);
    }

    /**
     * La ficha de un registro con el diseño del sitio activo: la página que records.json da para el recurso, con la fila
     * limpia por su contrato. El título y las metas son los que ya puso el módulo; los del diseñador no se pintan. Null
     * (y el módulo pinta su vista de siempre) sin sitio activo, sin ficha para el recurso, sin contrato o si falla.
     *
     * @param string $resource
     * @param array<mixed> $row
     * @param ResponseRoute $res
     * @return ResponseRoute|null
     */
    public static function renderRecord(string $resource, array $row, ResponseRoute $res): ?ResponseRoute
    {
        $site = self::activeSite();
        $page = $site !== null ? (self::recordPages($site)[$resource] ?? null) : null;
        if ($site === null || $page === null || !in_array($page, self::pages($site), true)) {
            return null;
        }
        $contract = ResourceRegistry::get($resource);
        if ($contract === null) {
            self::logUnique(new \RuntimeException("Sitio público «{$site}»: la ficha «{$page}» es de «{$resource}», un recurso que no está registrado: se sirve la vista del módulo."));
            return null;
        }
        return self::respond($site, $page, $res, ['resource' => $resource, 'row' => $contract->cleanRow($row)]);
    }

    /**
     * El «Título para compartir» de «Identidad y SEO» es el de la tarjeta de la portada: la del framework y la del sitio.
     *
     * @return void
     */
    public static function applyShareTitle(): void
    {
        $shareTitle = get_config(SettingsController::SEO_OPTION_SHARE_TITLE);
        if (is_string($shareTitle) && trim($shareTitle) !== '') {
            MetaTags::setShareTitle(trim($shareTitle));
        }
    }

    /**
     * Lo común de servePage() y renderRecord(). Con registro, el SEO es el del módulo aunque se excluyera con
     * excludeGlobals('seo') (solo mientras se pinta), y si falla deja los estáticos como estaban.
     *
     * @param string $site
     * @param string $page
     * @param ResponseRoute $res
     * @param array{resource:string,row:array<string,string>}|null $record
     * @return ResponseRoute|null
     */
    private static function respond(string $site, string $page, ResponseRoute $res, ?array $record): ?ResponseRoute
    {
        $renderer = new SiteRenderer($site);
        $info = $renderer->pageInfo($page);
        if ($info === null) {
            return null;
        }
        if ($record === null) {
            if ($info['title'] !== '') {
                set_title(__(self::langGroup($site), $info['title']));
                //El título del diseño ya lleva el nombre del sitio: sin la marca saldría duplicado (H747).
                MetaTags::setTitleIsFinal();
            }
            if ($info['description'] !== '') {
                MetaTags::setDescription(__(self::langGroup($site), $info['description']));
            }
            if ($page === 'index') {
                self::applyShareTitle();
            }
        }
        $globalAssets = get_config('global_assets');
        $customAssets = get_config('custom_assets');
        set_global_assets([], 'css');
        if (!self::keepsFrameworkJs($info['usesForm'])) {
            set_global_assets([], 'js');
        }
        set_custom_assets($info['css'], 'css');
        set_custom_assets($info['js'], 'js');
        $seoExcluded = $record !== null && self::isGlobalExcluded('seo');
        if ($seoExcluded) {
            unset(self::$excludedGlobals['seo']);
        }
        try {
            $html = $renderer->paintPage($page, $record);
        } finally {
            if ($seoExcluded) {
                self::$excludedGlobals['seo'] = true;
            }
        }
        if ($html === null && $record !== null) {
            set_config('global_assets', $globalAssets);
            set_config('custom_assets', $customAssets);
            return null;
        }
        return $res->write($html ?? '');
    }

    /**
     * @param string $site
     * @return string[] Los nombres, ordenados
     */
    public static function parts(string $site): array
    {
        return self::namesIn(self::viewDirectory($site) . '/' . self::PARTS_DIRECTORY);
    }

    /**
     * Los .html de una carpeta con forma de nombre, sin la extensión.
     *
     * @param string $directory
     * @return string[]
     */
    public static function namesIn(string $directory): array
    {
        $names = [];
        foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $entry) {
            if (str_ends_with($entry, '.html') && is_file("{$directory}/{$entry}")) {
                $name = substr($entry, 0, -5);
                if (self::isValidName($name)) {
                    $names[] = $name;
                }
            }
        }
        sort($names);
        return $names;
    }

    /**
     * Los prefijos servidos de un manifiesto (`served`) que tienen la forma de rules.json (`servedPattern`); los demás no
     * cuentan, y la importación los rechaza con servedPrefixProblems().
     *
     * @param mixed $served
     * @return string[]
     */
    public static function servedPrefixes(mixed $served): array
    {
        $pattern = MarkRules::rules()['servedPattern'] ?? null;
        if (!is_array($served) || !is_string($pattern)) {
            return [];
        }
        $prefixes = array_values(array_unique(array_filter($served, fn ($prefix): bool => is_string($prefix) && preg_match('#' . str_replace('#', '\\#', $pattern) . '#', $prefix) === 1)));
        sort($prefixes, \SORT_STRING);
        return $prefixes;
    }

    /**
     * Los prefijos servidos del sitio instalado en esa carpeta (su pcs.json).
     *
     * @param string $siteDirectory
     * @return string[]
     */
    public static function servedPrefixesIn(string $siteDirectory): array
    {
        $file = "{$siteDirectory}/" . self::MANIFEST;
        $raw = is_file($file) && !is_link($file) ? file_get_contents($file) : false;
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($manifest) ? self::servedPrefixes($manifest['served'] ?? null) : [];
    }

    /**
     * Lo que falla en `served` de un pcs.json: que no sea una lista de prefijos con la forma de rules.json, o que su primer
     * segmento sea una página reservada, una carpeta del proyecto que no se sirve, un idioma o una página del sitio, que el
     * sitio reescribe a su manera. Una ruta registrada no se rechaza: servirla es su propósito.
     *
     * @param mixed $served
     * @param string[] $pages Las páginas del sitio
     * @return string[]
     */
    public static function servedPrefixProblems(mixed $served, array $pages): array
    {
        if ($served === null) {
            return [];
        }
        if (!is_array($served) || !array_is_list($served)) {
            return ['«served» tiene que ser una lista de prefijos, por ejemplo ["documentos/"]'];
        }
        $reserved = array_merge(self::RESERVED_PAGES, SiteImporter::RESERVED_SITES, self::SERVED_RESERVED, Config::get_allowed_langs(), $pages);
        $problems = [];
        foreach ($served as $prefix) {
            if (!is_string($prefix) || self::servedPrefixes([$prefix]) === []) {
                $problems[] = 'el prefijo servido ' . json_encode($prefix, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) . ' no vale: minúsculas, números y guiones por tramo, sin barra al principio y con barra al final (por ejemplo «documentos/»)';
                continue;
            }
            $first = explode('/', $prefix)[0];
            if (in_array($first, $reserved, true)) {
                $problems[] = "el prefijo servido «{$prefix}» empieza por «{$first}», que es una página reservada, una carpeta que no se sirve, un idioma o una página del sitio";
            }
        }
        return $problems;
    }

    /**
     * La ruta a pedir a la raíz del sitio si una referencia del diseño cae en un prefijo servido (sin la barra inicial, con
     * su consulta y su fragmento); si no, null. Se compara DECODIFICADA: un tramo «.» o «..» (también «%2e%2e» o con «\»)
     * no casa con ningún prefijo. Como servedPath() de check.js.
     *
     * @param string $value
     * @param string[] $prefixes servedPrefixes()
     * @return string|null
     */
    public static function servedPath(string $value, array $prefixes): ?string
    {
        if ($prefixes === [] || $value === '' || str_contains($value, '{{') || preg_match('/^([a-z][a-z0-9+.-]*:|\/\/|#|\?)/i', $value) === 1) {
            return null;
        }
        $path = str_starts_with($value, '/') ? substr($value, 1) : $value;
        $decoded = rawurldecode(explode('?', explode('#', $path)[0])[0]);
        foreach (preg_split('#[/\\\\]#', $decoded) ?: [] as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }
        foreach ($prefixes as $prefix) {
            if (str_starts_with($decoded, $prefix) && strlen($decoded) > strlen($prefix)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * El sufijo de la ruta de una página en PublicAreaController: index y contact, los del framework; las demás, site-<página>.
     *
     * @param string $page
     * @return string
     */
    public static function routeSuffix(string $page): string
    {
        return self::FRAMEWORK_PAGES[$page] ?? "site-{$page}";
    }

    /**
     * La página de un sufijo de ruta de PublicAreaController, o null si no es de una página del sitio.
     *
     * @param string $suffix
     * @return string|null
     */
    public static function pageFromRouteSuffix(string $suffix): ?string
    {
        $page = array_search($suffix, self::FRAMEWORK_PAGES, true);
        if (is_string($page)) {
            return $page;
        }
        return str_starts_with($suffix, 'site-') ? substr($suffix, 5) : null;
    }

    /**
     * La URL de una página del sitio en el idioma actual; vacía si su ruta no existe.
     *
     * @param string $page
     * @return string
     */
    public static function pageURL(string $page): string
    {
        $url = PublicAreaController::routeName(self::routeSuffix($page), [], true);
        return is_string($url) ? $url : '';
    }

    /**
     * La dirección de los datos de las listas de un recurso (ruta <prefijo>-pcs-lists): la página siguiente y la
     * búsqueda. Vacía si el recurso no existe, no tiene paginador o la ruta no está registrada.
     *
     * @param string $resource
     * @return string
     */
    public static function listDataURL(string $resource): string
    {
        $contract = ResourceRegistry::get($resource);
        if ($contract === null || !$contract->hasPaginator()) {
            return '';
        }
        $url = PublicAreaController::routeName('pcs-lists', ['resource' => $resource], true);
        return is_string($url) ? $url : '';
    }

    /**
     * La dirección del JavaScript de las listas del kit (ruta <prefijo>-pcs-lists-script), con la huella del archivo para
     * que un cambio llegue aunque el navegador lo guarde un día; vacía si no está registrada.
     *
     * @return string
     */
    public static function listScriptURL(): string
    {
        $url = PublicAreaController::routeName('pcs-lists-script', [], true);
        if (!is_string($url) || $url === '') {
            return '';
        }
        $hash = is_file(SiteLists::SCRIPT_FILE) ? sha1_file(SiteLists::SCRIPT_FILE) : false;
        return $url . (is_string($hash) ? '?v=' . substr($hash, 0, 12) : '');
    }

    /**
     * Los archivos de una carpeta, recursivos, relativos y ordenados; sin enlaces simbólicos ni nombres con «\\» (fuera de
     * Windows es un carácter más del nombre, y al convertirlo una ruta podría salirse de su carpeta).
     *
     * @param string $directory
     * @return string[]
     */
    public static function filesIn(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile() && !$item->isLink()) {
                $relative = substr($item->getPathname(), strlen($directory));
                $relative = \DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $relative) : $relative;
                if (str_contains($relative, '\\') || in_array('..', explode('/', $relative), true)) {
                    continue;
                }
                $files[] = ltrim($relative, '/');
            }
        }
        sort($files, \SORT_STRING);
        return $files;
    }
}
