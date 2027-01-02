<?php

/**
 * PublicSite.php
 */

namespace PiecesPHP\PublicSite;

use App\Controller\PublicAreaController;
use FastRoute\RouteParser\Std;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\ProjectStart;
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
    const ENGINE_VERSION = '18';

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

    /** Además, el primer tramo de una página anidada no puede ser uno de estos: taparía los datos de las listas o se confundiría con una parte. */
    const NESTED_RESERVED = ['site-lists', self::PARTS_DIRECTORY];

    /** El nombre entero de una anidada: más largo, el archivo de su caché pasaría de los 255 bytes y nunca se serviría. */
    const NESTED_NAME_LENGTH = 150;

    /** El controlador de las páginas del sitio, como lo escribe PublicAreaController::routes(). */
    const PAGE_CONTROLLER = PublicAreaController::class . ':publicSiteView';

    /** Lo global del framework que llega a cada página por defecto; excludeGlobals() quita lo nombrado. */
    const GLOBALS = ['seo', 'favicon', 'theme', 'loader', 'scripts', 'fonts'];

    /** Lo del framework que solo llega si se pide con useShared(). */
    const SHARED = ['framework-js'];

    /**
     * @var bool
     */
    private static $misconfigurationLogged = false;

    /**
     * markPagesPosition()
     *
     * @var array{group:RouteGroupAdapter,before:int}|null
     */
    private static $pagesPosition = null;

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
     * Dónde van las páginas del sitio entre las rutas: el grupo de la zona pública y cuántas rutas tenía ya. Lo dice
     * PublicAreaController::routes() antes de registrar nada; sin decirlo, takenPaths() las supone detrás de todas.
     *
     * @param RouteGroupAdapter $group
     * @return void
     */
    public static function markPagesPosition(RouteGroupAdapter $group): void
    {
        $routes = (new \ReflectionProperty(RouteGroupAdapter::class, 'routes'))->getValue($group);
        self::$pagesPosition = ['group' => $group, 'before' => is_array($routes) ? count($routes) : 0];
    }

    /**
     * Las rutas ya registradas en los grupos (grupo + patrón), leídas sin tocar el registro: una página del sitio con la
     * dirección de una de ellas haría que FastRoute tumbara todas las peticiones. Las compara routeTaking().
     *
     * Dos literales iguales chocan en cualquier orden; una con marcadores, solo si va antes que la página, y ese orden es el
     * de RouteGroupAdapter::initRoutes(): el de los grupos y, dentro de cada uno, el de registro. Lo que decide es dónde está
     * la ruta y no cómo se llama: un proyecto puede registrar la suya con el nombre de una del framework.
     *
     * @return array{literal:array<string,string>,variable:array<int,array{path:string,name:string,head:string,isBehind:bool}>} literal,
     *         dirección normalizada => nombre; variable, las que admiten GET y tienen marcadores o tramos opcionales
     */
    public static function takenPaths(): array
    {
        $taken = ['literal' => [], 'variable' => []];
        $groups = (new \ReflectionProperty(RouteGroupAdapter::class, 'groups'))->getValue();
        $routesProperty = new \ReflectionProperty(RouteGroupAdapter::class, 'routes');
        $isBehind = false;
        foreach (is_array($groups) ? $groups : [] as $group) {
            if (!$group instanceof RouteGroupAdapter) {
                continue;
            }
            $before = self::$pagesPosition !== null && self::$pagesPosition['group'] === $group ? self::$pagesPosition['before'] : null;
            $prefix = rtrim($group->getGroupSegment(), '/');
            $position = 0;
            $routes = $routesProperty->getValue($group);
            foreach (is_array($routes) ? $routes : [] as $route) {
                $isBehind = $isBehind || ($before !== null && $position >= $before);
                $position++;
                $segment = $route instanceof Route ? $route->routeSegment() : null;
                //Las del propio sitio, si ya está activo: sus páginas no chocan consigo mismas.
                if (!is_string($segment) || $route->controller() === self::PAGE_CONTROLLER) {
                    continue;
                }
                $path = $prefix . $segment;
                $name = $route->name();
                $name = is_string($name) ? $name : '';
                $fixed = str_ends_with($path, '[/]') ? substr($path, 0, -3) : $path;
                if (strpbrk($fixed, '[{') === false) {
                    $taken['literal'][self::normalizePath($path)] ??= $name;
                } elseif (in_array('GET', array_map(fn (mixed $method): string => strtoupper(trim((string) $method)), (array) $route->method(null, true)), true)) {
                    //head, lo fijo del principio: descarta casi todas sin analizar el patrón, y esto corre en cada petición.
                    $taken['variable'][] = ['path' => $path, 'name' => $name, 'head' => substr($path, 0, strcspn($path, '[{')), 'isBehind' => $isBehind];
                }
            }
            $isBehind = $isBehind || $before !== null;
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
     * El nombre de la ruta que ya tiene una dirección, o null. Se prueba con y sin barra final: la página registra las dos.
     *
     * @param string $path Con el prefijo de su grupo
     * @param array{literal?:array<string,string>,variable?:array<int,array{path:string,name:string,head:string,isBehind:bool}>} $taken takenPaths()
     * @return string|null
     */
    public static function routeTaking(string $path, array $taken): ?string
    {
        $path = self::normalizePath($path);
        if (isset($taken['literal'][$path])) {
            return $taken['literal'][$path];
        }
        $withBar = "{$path}/";
        foreach ($taken['variable'] ?? [] as $route) {
            if (!str_starts_with($withBar, $route['head'])) {
                continue;
            }
            foreach (self::routeExpressions($route['path'], $route['isBehind']) as $expression) {
                if (preg_match($expression, $path) === 1 || preg_match($expression, $withBar) === 1) {
                    return $route['name'];
                }
            }
        }
        return null;
    }

    /**
     * Las expresiones con las que FastRoute compara un patrón, una por tramo opcional; vacío si no lo puede analizar (esa
     * ruta tampoco se registra).
     *
     * @param string $pattern
     * @param bool $onlyLiteral Solo las variantes sin marcadores: las únicas que chocan si la ruta va detrás de la página
     * @return string[]
     */
    private static function routeExpressions(string $pattern, bool $onlyLiteral): array
    {
        try {
            $variants = (new Std())->parse($pattern);
        } catch (\FastRoute\BadRouteException) {
            return [];
        }
        $expressions = [];
        foreach ($variants as $parts) {
            $parts = is_array($parts) ? $parts : [];
            if ($onlyLiteral && array_filter($parts, is_array(...)) !== []) {
                continue;
            }
            $expression = '';
            foreach ($parts as $part) {
                $expression .= is_array($part) ? "({$part[1]})" : preg_quote((string) $part, '~');
            }
            $expressions[] = "~^{$expression}$~";
        }
        return $expressions;
    }

    /**
     * Por qué el primer tramo de una página anidada no puede ser ese, o null si puede. En una página de la raíz, siempre null.
     *
     * @param string $page
     * @param string[] $served servedPrefixes() del sitio
     * @return string|null
     */
    public static function reservedTheme(string $page, array $served = []): ?string
    {
        if (!str_contains($page, '/')) {
            return null;
        }
        $first = explode('/', $page)[0];
        foreach ($served as $prefix) {
            if (explode('/', $prefix)[0] === $first) {
                return "ahí empieza «{$prefix}», que sirve el proyecto (pcs.json)";
            }
        }
        return match (true) {
            $first === ProjectStart::adminPath() => 'ahí está el panel de administración',
            in_array($first, self::RESERVED_PAGES, true) => 'es una dirección del framework',
            $first === self::PARTS_DIRECTORY => 'es la carpeta de las partes',
            in_array($first, self::NESTED_RESERVED, true) => 'de ahí salen los datos de las listas',
            in_array($first, self::SERVED_RESERVED, true) => 'es una carpeta de la aplicación',
            in_array($first, Config::get_allowed_langs(), true) => 'es un idioma del sitio',
            default => null,
        };
    }

    /**
     * Las páginas del sitio que reciben ruta propia: sin las del framework (index, contact), sin las reservadas y sin las
     * que ya tienen la dirección tomada por otra ruta (se anotan y se saltan).
     *
     * @param string[] $pages
     * @param string $groupSegment El segmento del grupo de la zona pública
     * @param array{literal?:array<string,string>,variable?:array<int,array{path:string,name:string,head:string,isBehind:bool}>} $taken takenPaths()
     * @return array{pages:string[],skipped:array<string,string>,reserved:array<string,string>} Página => la ruta que tenía su
     *         dirección (skipped) o por qué no puede usar su primer tramo (reserved)
     */
    public static function registrablePages(array $pages, string $groupSegment, array $taken): array
    {
        $registrable = [];
        $skipped = [];
        $reserved = [];
        foreach ($pages as $page) {
            if (array_key_exists($page, self::FRAMEWORK_PAGES) || in_array($page, self::RESERVED_PAGES, true)) {
                continue;
            }
            $why = self::reservedTheme($page);
            if ($why !== null) {
                $reserved[$page] = $why;
                continue;
            }
            $route = self::routeTaking(rtrim($groupSegment, '/') . "/{$page}", $taken);
            if ($route !== null) {
                $skipped[$page] = $route;
                continue;
            }
            $registrable[] = $page;
        }
        return ['pages' => $registrable, 'skipped' => $skipped, 'reserved' => $reserved];
    }

    /**
     * Lo que se anota de las páginas que no reciben ruta: un aviso por motivo y no uno por página, porque cada uno relee el
     * registro en cada petición. En orden, para que el texto sea el mismo entre peticiones y no se repita.
     *
     * @param string $site
     * @param array{skipped:array<string,string>,reserved:array<string,string>} $split registrablePages()
     * @return string[]
     */
    public static function skippedNotices(string $site, array $split): array
    {
        $notices = [];
        if ($split['skipped'] !== []) {
            $notices[] = "Sitio público «{$site}»: páginas que no se sirven porque su dirección ya es de otra ruta: " . self::pagesWithReason($split['skipped']) . ". Cámbiales el nombre o, si esa ruta es un comodín del proyecto, regístrala en un grupo suyo: va detrás del público y ganan las páginas.";
        }
        if ($split['reserved'] !== []) {
            $notices[] = "Sitio público «{$site}»: páginas que no se sirven porque su primer tramo lo usa el sistema: " . self::pagesWithReason($split['reserved']) . '.';
        }
        return $notices;
    }

    /**
     * @param array<string,string> $pages Página => su motivo
     * @return string «a» (motivo), «b» (motivo), por orden de nombre
     */
    private static function pagesWithReason(array $pages): string
    {
        ksort($pages, \SORT_STRING);
        return implode(', ', array_map(fn (int|string $page, string $why): string => "«{$page}» ({$why})", array_keys($pages), $pages));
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
     * El nombre de una página: de uno a cuatro tramos con forma de nombre («noticias/2026»), y hasta NESTED_NAME_LENGTH si son
     * varios. Partes, recursos y sitios, isValidName().
     *
     * @param string $name
     * @return bool
     */
    public static function isValidPageName(string $name): bool
    {
        return MarkRules::matchesPattern('page', $name) && (!str_contains($name, '/') || strlen($name) <= self::NESTED_NAME_LENGTH);
    }

    /**
     * El archivo de una página dentro de site/: las de un tramo, en la raíz; las demás, en pages/.
     *
     * @param string $page
     * @return string
     */
    public static function pagePath(string $page): string
    {
        return (str_contains($page, '/') ? self::PAGES_DIRECTORY . '/' : '') . "{$page}.html";
    }

    /**
     * La carpeta de una página dentro de site/, con barra final: desde ahí escribe el diseñador sus rutas. Vacía en la raíz.
     *
     * @param string $page
     * @return string
     */
    public static function pageDirectory(string $page): string
    {
        return str_contains($page, '/') ? dirname(self::pagePath($page)) . '/' : '';
    }

    /**
     * Si una referencia del diseño es una ruta relativa a la carpeta de su página: ni con esquema, ni desde la raíz («/»), ni
     * «#x», ni «?x», ni la que empieza por un {{campo}}, que la escribe el dato. Como isRelative() de pcs.js.
     *
     * @param string $value Sin blancos alrededor
     * @return bool
     */
    public static function isRelativeReference(string $value): bool
    {
        return $value !== '' && preg_match('~^(?:[a-z][a-z0-9+.-]*:|[/\\\\#?]|\{\{)~i', $value) !== 1;
    }

    /**
     * Las páginas de una carpeta. En un paquete (site/) las anidadas cuelgan de pages/; en un sitio importado, de la misma
     * carpeta que las demás. Hay que decir cuál es: un tema puede llamarse «pages».
     *
     * @param string $directory
     * @param bool $packaged
     * @return array<int,array{name:string,file:string}> Ordenadas por nombre; file, relativo a la carpeta
     */
    public static function pageFiles(string $directory, bool $packaged): array
    {
        $prefix = $packaged ? self::PAGES_DIRECTORY . '/' : '';
        $names = array_merge(self::namesIn($directory), self::nestedNamesIn($directory . ($packaged ? '/' . self::PAGES_DIRECTORY : ''), ''));
        sort($names);
        return array_map(fn (string $name): array => ['name' => $name, 'file' => (str_contains($name, '/') ? $prefix : '') . "{$name}.html"], $names);
    }

    /**
     * Solo los nombres de pageFiles().
     *
     * @param string $directory
     * @param bool $packaged
     * @return string[]
     */
    public static function pageNames(string $directory, bool $packaged): array
    {
        return array_column(self::pageFiles($directory, $packaged), 'name');
    }

    /**
     * Los nombres de las páginas de las carpetas de $directory; sin enlaces simbólicos y sin un index.html, que no es una
     * página en una carpeta.
     *
     * @param string $directory
     * @param string $theme Los tramos ya recorridos, con barra final
     * @return string[]
     */
    private static function nestedNamesIn(string $directory, string $theme): array
    {
        $names = [];
        foreach (is_dir($directory) && !is_link($directory) ? (scandir($directory) ?: []) : [] as $entry) {
            $path = "{$directory}/{$entry}";
            if (is_link($path)) {
                continue;
            }
            //Una carpeta que ya no cabe como tramo no se abre: así tampoco se baja sin fin.
            if (is_dir($path) && self::isValidPageName("{$theme}{$entry}/x")) {
                $names = array_merge($names, self::nestedNamesIn($path, "{$theme}{$entry}/"));
            } elseif ($theme !== '' && $entry !== 'index.html' && str_ends_with($entry, '.html') && is_file($path) && self::isValidPageName($theme . substr($entry, 0, -5))) {
                $names[] = $theme . substr($entry, 0, -5);
            }
        }
        return $names;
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
        return self::pageNames(self::viewDirectory($site) . '/' . self::PAGES_DIRECTORY, false);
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
            $lists[$resource] = array_values(array_filter($pages, fn (mixed $page): bool => is_string($page) && self::isValidPageName($page)));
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
     * Una página del sitio activo, o null si no hay sitio, no tiene esa página, es una ficha o no se puede pintar. Solo carga los estáticos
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
     * Lo común de servePage() y renderRecord(). Si la vista guardada de la página o de una parte no se puede pintar se
     * compila otra vez, una sola; si la página tampoco, null, con el título, las metas y los estáticos como estaban, y quien llama hace lo que haría sin esa página.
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
        $state = self::pageState();
        $html = self::paintWithAssets($renderer, $site, $page, $record);
        //Dos veces como mucho: la página rehecha y, si al pintarla se rehace una parte con otros estáticos, otra con ellos.
        for ($repaints = 0; $repaints < 2 && $renderer->refresh($page); $repaints++) {
            self::restorePageState($state);
            $html = self::paintWithAssets($renderer, $site, $page, $record);
        }
        if ($html === null) {
            self::restorePageState($state);
            return null;
        }
        return $res->write($html);
    }

    /**
     * El título, los estáticos y las metas de la petición, para reponerlos. MetaTags no da cómo volver atrás, y sus propiedades no
     * son públicas.
     *
     * @return array{configs:array<string,mixed>,metas:array<string,mixed>}
     */
    private static function pageState(): array
    {
        return [
            'configs' => [
                'title' => get_config('title'),
                'alternatives_url' => get_config('alternatives_url'),
                'global_assets' => get_config('global_assets'),
                'custom_assets' => get_config('custom_assets'),
                //Lo que cambia un import_*() al pintar: si quedara puesto, la vista del framework creería que ya está importado.
                'global_requireds_assets' => get_config('global_requireds_assets'),
                'imported_assets' => get_config('imported_assets'),
                'as_modules_assets' => get_config('as_modules_assets'),
            ],
            'metas' => (new \ReflectionClass(MetaTags::class))->getStaticProperties(),
        ];
    }

    /**
     * @param array{configs:array<string,mixed>,metas:array<string,mixed>} $state Lo de pageState()
     * @return void
     */
    private static function restorePageState(array $state): void
    {
        foreach ($state['configs'] as $name => $value) {
            set_config($name, $value);
        }
        $metaTags = new \ReflectionClass(MetaTags::class);
        foreach ($state['metas'] as $name => $value) {
            $metaTags->setStaticPropertyValue($name, $value);
        }
    }

    /**
     * La página pintada con su título, sus metas y sus estáticos puestos; null si no se puede. Con registro, el SEO es el del
     * módulo aunque se excluyera con excludeGlobals('seo') (solo mientras se pinta).
     *
     * @param SiteRenderer $renderer
     * @param string $site
     * @param string $page
     * @param array{resource:string,row:array<string,string>}|null $record
     * @return string|null
     */
    private static function paintWithAssets(SiteRenderer $renderer, string $site, string $page, ?array $record): ?string
    {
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
            self::declareURL(self::pageURL($page), true);
        } else {
            //Los otros idiomas de un registro los pone su módulo: pueden tener otra dirección.
            self::declareURL($record['row']['url'] ?? '', false);
        }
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
            return $renderer->paintPage($page, $record);
        } finally {
            if ($seoExcluded) {
                self::$excludedGlobals['seo'] = true;
            }
        }
    }

    /**
     * La canónica de lo que se sirve, como la anuncia el sitemap: su dirección, con la barra final aunque se haya pedido sin ella.
     * Solo cambia eso: con otra dirección, o si alguien ya puso la suya con MetaTags::setURL(), se queda la que había.
     *
     * @param string $url
     * @param bool $withLanguages Si también las de sus otros idiomas
     * @return void
     */
    private static function declareURL(string $url, bool $withLanguages): void
    {
        $current = MetaTags::getURL();
        //La de un registro es un dato: la de otro sitio, o con un esquema raro, no es la de esta página aunque el camino coincida.
        $url = MarkContext::ownURL($url);
        if ($url === '' || MarkContext::pathOf($url) !== MarkContext::pathOf($current) || $current !== MetaTags::canonicalURL()) {
            return;
        }
        MetaTags::setURL(MetaTags::canonicalFor($url, Config::get_lang()));
        $alternatives = $withLanguages ? get_config('alternatives_url') : null;
        if (is_array($alternatives)) {
            foreach (array_keys($alternatives) as $lang) {
                $alternatives[$lang] = MetaTags::canonicalFor($url, (string) $lang);
            }
            set_config('alternatives_url', $alternatives);
        }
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
        $prefixes = array_values(array_unique(array_filter($served, fn ($prefix): bool => is_string($prefix) && preg_match('#' . str_replace('#', '\\#', $pattern) . '#D', $prefix) === 1)));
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
     * El sufijo de la ruta de una página en PublicAreaController: index y contact, los del framework; las demás, site-<página>,
     * con «--» entre tramos (un nombre no lleva dos guiones seguidos).
     *
     * @param string $page
     * @return string
     */
    public static function routeSuffix(string $page): string
    {
        return self::FRAMEWORK_PAGES[$page] ?? 'site-' . str_replace('/', '--', $page);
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
        return str_starts_with($suffix, 'site-') ? str_replace('--', '/', substr($suffix, 5)) : null;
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
     * La dirección de los datos de las listas de un recurso (ruta <prefijo>-pcs-lists): la página siguiente, la
     * búsqueda y los filtros. Vacía si el recurso no existe, no tiene paginador o la ruta no está registrada.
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
