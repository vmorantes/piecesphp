<?php

/**
 * PublicationsPublicController.php
 */

namespace Publications\Controllers;

use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException;
use PiecesPHP\Core\Sitemap\SitemapItem;
use PiecesPHP\Core\Utilities\Helpers\MetaTags;
use PiecesPHP\Core\Utilities\Helpers\StructuredData;
use PiecesPHP\Core\Utilities\OsTicket\OsTicketAPI;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\UserSystem\ORM\AvatarModel;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsLang;
use Publications\PublicationsRoutes;

/**
 * PublicationsPublicController.
 *
 * @package     Publications\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 */
class PublicationsPublicController extends BaseController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'publications';

    /**
     * @var string
     */
    protected static $baseRouteName = 'publications';

    /**
     * @var BaseController
     */
    protected $helpController = null;

    /**
     * Usuario logueado
     *
     * @var \stdClass
     */
    protected $user = null;

    const BASE_VIEW_DIR = PublicationsController::BASE_VIEW_DIR;
    const BASE_JS_DIR = PublicationsController::BASE_JS_DIR;
    const BASE_CSS_DIR = PublicationsController::BASE_CSS_DIR;
    const LANG_GROUP = PublicationsLang::LANG_GROUP;
    const LANG_GROUP_PUBLIC = PublicationsLang::LANG_GROUP_PUBLIC;

    /** El recurso de las publicaciones en el sitio por marcas (ResourceRegistry): sus listas y su ficha. */
    const SITE_RESOURCE = 'publications';

    public function __construct()
    {
        parent::__construct(false); //No cargar ningún modelo automáticamente.
        $this->init();

        $this->model = (new PublicationMapper())->getModel();
        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        import_jquery();
        import_fomantic();
        import_app_libraries();
        import_app_front_libraries();

        add_global_asset(PublicationsRoutes::staticRoute('globals-vars.css'), 'css');

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function listView(Request $request, Response $response)
    {

        //Con un sitio por marcas activo, el listado de fábrica no se pinta: lleva a la página del sitio que lista las
        //publicaciones, y sin una sola, 404 (H788).
        if (PublicSite::activeSite() !== null) {
            $listingPage = PublicSite::listingPage(self::SITE_RESOURCE);
            $listingURL = $listingPage !== null ? PublicSite::pageURL($listingPage) : '';
            if ($listingURL === '') {
                throw new NotFoundException($request, $response);
            }
            return $response->withRedirect($listingURL, 302);
        }

        try {

            $categorySlug = $request->getAttribute('categorySlug', null);
            $category = $categorySlug;
            $categoryMapper = null;

            if (is_string($category)) {
                $category = PublicationCategoryMapper::extractIDFromSlug($category);
            }

            set_title(__(LANG_GROUP, 'Publicaciones'));
            $titleSection = __(LANG_GROUP, 'Publicaciones');

            if ($category !== null) {

                $categoryMapper = new PublicationCategoryMapper($category);

                if ($categoryMapper->id === null) {
                    throw new NotFoundException($request, $response);
                }
                //Una URL que no es la verdadera (otro título, la forma vieja sin dígitos) va a la verdadera.
                $trueSlug = $categoryMapper->getSlug();
                if (is_string($categorySlug) && $categorySlug !== $trueSlug) {
                    return $response->withRedirect(self::trueURL('list-by-category', ['categorySlug' => $trueSlug]), 301);
                }
                $titleSection .= ': ' . $categoryMapper->currentLangData('name');
            }

            $ajaxURL = self::routeName('ajax-all') . ($category !== null ? "?category={$category}" : '');

            $data = [];
            $data['titleSection'] = $titleSection;
            $data['ajaxURL'] = $ajaxURL;

            set_custom_assets([
                'statics/css/style.css',
            ], 'css');

            set_custom_assets([
                PublicationsController::pathFrontPublicationsAdapter(),
                PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/public/listing.js'),
                'statics/js/main.js',
            ], 'js');

            $this->helpController->render('layout/header');
            $this->helpController->render('layout/menu');
            $this->render('public/list', $data);
            $this->helpController->render('layout/footer');

        } catch (\Exception $e) {
            throw new NotFoundException($request, $response);
        }

        return $response;

    }

    /**
     * **La redirección a la URL verdadera va DENTRO de `$allowShow`, nunca antes**: su cabecera `Location`
     * lleva el título, y el token del slug se puede fabricar. Antes de comprobar la visibilidad, adivinar
     * un token daría el título de un borrador o de algo programado. Un borrador responde 404 como siempre.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function singleView(Request $request, Response $response)
    {

        $slug = $request->getAttribute('slug', '');
        $slugID = PublicationMapper::extractIDFromSlug($slug);
        $element = new PublicationMapper($slugID);
        $currentLang = Config::get_lang();

        $exists = $element->id !== null;
        $allowShow = false;
        $isScheduled = $element->status == PublicationMapper::ACTIVE && !$element->isActiveByDates();
        $allowWithoutTranslation = false; //Define si se puede mostrar el elemento aunque no tenga traducción al idioma actual

        if ($element->isDraft() || $isScheduled) {

            if ($exists && $this->user instanceof \stdClass) {

                $allowShow = PublicationMapper::canBePreviewedBy($element, getLoggedFrameworkUser());

            } else {
                $allowShow = false;
            }

        } else {
            $allowShow = $element->isVisibleToPublic();
            //P25: lo activo y en fecha que aún no está aprobado lo ven, como vista previa, los mismos que ven un borrador.
            if (!$allowShow && $exists && $this->user instanceof \stdClass && PublicationMapper::canBePreviewedBy($element, getLoggedFrameworkUser(), true)) {
                $allowShow = $element->status == PublicationMapper::ACTIVE && $element->isActiveByDates();
            }
        }

        if (!$allowWithoutTranslation && !$element->hasLang($currentLang)) {
            throw new NotFoundException($request, $response);
        }

        if ($allowShow) {

            $trueSlug = $element->getSlug();
            if ($slug !== $trueSlug) {
                return $response->withRedirect(self::trueURL('single', ['slug' => $trueSlug]), 301);
            }

            set_custom_assets([
                'statics/css/style.css',
            ], 'css');

            set_custom_assets([
                PublicationsController::pathFrontPublicationsAdapter(),
                PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/public/listing.js'),
                PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/public/detail.js'),
                'statics/js/main.js',
            ], 'js');

            $title = $element->currentLangData('title');

            set_title($title);

            //Agregar visita
            if ($element->countsVisits()) {
                $element->addVisit();
            }

            //Configuraciones de SEO
            $seoDescription = $element->getLangData($currentLang, 'seoDescription', false, null);
            $seoDescription =
            is_string($seoDescription) && mb_strlen($seoDescription) > 0 ?
            $seoDescription :
            strip_tags($element->currentLangData('content'));

            $imageOpenGraph = $element->getLangData($currentLang, 'ogImage');
            $imageOpenGraph = is_string($imageOpenGraph) && mb_strlen($imageOpenGraph) > 0 ? $imageOpenGraph : $element->currentLangData('mainImage');

            MetaTags::setDescription($seoDescription);
            MetaTags::setImage(baseurl($imageOpenGraph));
            //RETORNO-IGNORADO: MetaTags::setType() no devuelve nada; el censo lo confunde con el setType() de la serialización.
            MetaTags::setType('article');
            //Solo lo que public/single enseña: título, imagen principal, fecha pública y autor. La de modificación no se ve.
            $article = [
                '@type' => 'Article',
                'headline' => $title,
                'datePublished' => $element->publicDate instanceof \DateTime ? $element->publicDate->format('c') : null,
                'author' => ['@type' => 'Person', 'name' => $element->authorFullName()],
                'mainEntityOfPage' => MetaTags::canonicalURL(),
                'inLanguage' => $currentLang,
                'publisher' => ['@id' => baseurl() . '#organization'],
            ];
            $mainImage = $element->currentLangData('mainImage');
            if (is_string($mainImage) && $mainImage !== '') {
                $article['image'] = str_contains($mainImage, '://') ? $mainImage : baseurl(ltrim($mainImage, '/'));
            }
            StructuredData::add(array_filter($article, fn($value) => $value !== null));

            //URL alternativas según el idioma
            Config::set_config('alternatives_url', $element->getURLAlternatives());

            //Con un sitio por marcas que tenga la ficha de publicaciones, la pinta su página; el título y las metas ya están.
            $sitePage = PublicSite::hasRecordPage(self::SITE_RESOURCE) ? PublicSite::renderRecord(self::SITE_RESOURCE, ResourceRegistry::publicationRow(ResourceRegistry::publicationItem($element)), $response) : null;
            if ($sitePage !== null) {
                return $sitePage;
            }

            $ajaxURL = self::routeName('ajax-all');

            $data = [];
            $data['langGroup'] = self::LANG_GROUP;
            $data['element'] = $element;
            $data['bodyClasses'] = 'body';
            $data['ajaxURL'] = $ajaxURL;

            $this->helpController->render('layout/header');
            $this->helpController->render('layout/menu');
            $this->render('public/single', $data);
            $this->helpController->render('layout/footer');

        } else {
            throw new NotFoundException($request, $response);
        }

        return $response;

    }

    /**
     * La URL de una ruta de este controlador en el idioma actual, con su idioma tal como viaja (en la ruta o
     * en `?i18n=`): la misma que `MetaTags::canonicalFor()` daría como canónica. Así la redirección es una sola.
     *
     * @param string $name
     * @param array<string,string> $params
     * @return string
     */
    private static function trueURL(string $name, array $params): string
    {
        return MetaTags::canonicalFor(self::routeName($name, $params), Config::get_lang());
    }

    /**
     * El proveedor de sitemap del módulo: el listado, las categorías y las publicaciones visibles al público, una entrada
     * por idioma en que existe cada página, y cada URL la canónica de esa página en ese idioma (MetaTags::canonicalFor()).
     *
     * Las filas se leen del modelo y se convierten una a una: la que no convierte, o revienta al calcular su URL, se
     * registra y se salta sin tumbar el resto.
     *
     * @return SitemapItem[]
     */
    public static function sitemapItems(): array
    {
        $langs = Config::get_allowed_langs();
        $absolute = fn(string $url): string => str_contains($url, '://') ? $url : baseurl(ltrim($url, '/'));
        $canonical = fn(string $url, string $lang): string => MetaTags::canonicalFor($absolute($url), $lang);
        $allRows = function (ActiveRecordModel $model): array {
            $model->select()->execute();
            $rows = $model->result();
            return is_array($rows) ? $rows : [];
        };
        $items = [];
        //Con un sitio por marcas activo, el listado y las categorías de fábrica redirigen o dan 404 (H788): su página la
        //anuncia el sitio.
        $factoryListings = PublicSite::activeSite() === null;

        foreach ($factoryListings ? $langs : [] as $lang) {
            $items[] = new SitemapItem($canonical((string) self::routeName('list', [], true), $lang));
        }

        foreach ($factoryListings ? $allRows(PublicationCategoryMapper::model()) : [] as $row) {
            try {
                $category = $row instanceof \stdClass ? PublicationCategoryMapper::objectToMapper($row) : null;
                //«Sin categoría» es la de reserva de las publicaciones sin la suya: no es una sección del sitio.
                if ($category === null || (int) $category->id === PublicationCategoryMapper::UNCATEGORIZED_ID) {
                    continue;
                }
                foreach ($langs as $lang) {
                    //El filtro de su listado: la categoría existe en ese idioma.
                    if ($category->baseLang === $lang || $category->getLangData($lang, 'name', false, null) !== null) {
                        $items[] = new SitemapItem($canonical((string) self::routeName('list-by-category', ['categorySlug' => $category->getSlug($lang)], true), $lang));
                    }
                }
            } catch (\Throwable $e) {
                log_exception($e);
            }
        }

        foreach ($allRows(PublicationMapper::model()) as $row) {
            try {
                $article = $row instanceof \stdClass ? PublicationMapper::objectToMapper($row) : null;
                //El criterio de singleView(): el sitemap no anuncia una URL que al visitante le da 404.
                if ($article === null || !$article->isVisibleToPublic()) {
                    continue;
                }
                $date = $article->updatedAt ?? $article->createdAt;
                $date = $date instanceof \DateTime ? $date : new \DateTime((string) $date);
                foreach ($langs as $lang) {
                    if ($article->hasLang($lang)) {
                        $items[] = new SitemapItem($canonical((string) self::routeName('single', ['slug' => $article->getSlug($lang)], true), $lang), $date, SitemapItem::FREQ_WEEK);
                    }
                }
            } catch (\Throwable $e) {
                log_exception($e);
            }
        }

        return $items;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function all(Request $request, Response $response)
    {
        return (new PublicationsController)->all($request, $response);
    }

    /**
     * @param string $name
     * @param array $data
     * @param bool $mode
     * @param bool $format
     * @return void|string
     */
    public static function view(string $name, array $data = [], bool $mode = true, bool $format = true)
    {
        return (new PublicationsPublicController)->render($name, $data, $mode, $format);
    }

    /**
     * @inheritDoc
     */
    public function render(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        return parent::render(self::BASE_VIEW_DIR . '/' . trim($name, '/'), $data, $mode, $format);
    }

    /**
     * @param RouteGroup $group
     * @param bool $withPages Las páginas HTML (listados y la publicación).
     * @param bool $withData El JSON de todas.
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group, bool $withPages = true, bool $withData = true)
    {
        $routes = [];

        $groupSegmentURL = $group->getGroupSegment();

        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = ($lastIsBar ? '' : '/') . self::$URLDirectory;

        $classname = self::class;

        /**
         * @var int[]
         */
        $all_roles = UserTypes::codes();

        $routes = [

            //──── GET ───────────────────────────────────────────────────────────────────────────────
            //HTML
            $withPages ? new Route( //Vista del listado
                "{$startRoute}/list[/]",
                $classname . ':listView',
                self::$baseRouteName . '-list',
                'GET'
            ) : null,
            $withPages ? new Route( //Vista del listado
                "{$startRoute}/list/{categorySlug}[/]",
                $classname . ':listView',
                self::$baseRouteName . '-list-by-category',
                'GET'
            ) : null,
            //JSON
            $withData ? new Route( //JSON con todos los elementos
                "{$startRoute}/all[/]",
                $classname . ':all',
                self::$baseRouteName . '-ajax-all',
                'GET'
            ) : null,
            //HTML
            $withPages ? new Route( //Vista del listado
                "{$startRoute}/{slug}[/]",
                $classname . ':singleView',
                self::$baseRouteName . '-single',
                'GET',
                false
            ) : null,

        ];

        $group->register(array_values(array_filter($routes)));

        return $group;
    }

    /**
     * @return void
     */
    protected function init()
    {
        $api_url = get_config('osTicketAPI');
        $api_key = get_config('osTicketAPIKey');

        OsTicketAPI::setBaseURL(is_string($api_url) ? $api_url : '');
        OsTicketAPI::setBaseAPIKey(is_string($api_key) ? $api_key : '');

        $view_data = [];
        $currentUser = getLoggedFrameworkUser();
        if ($currentUser !== null) {
            $this->user = $currentUser->userStdClass;
        }

        if ($this->user instanceof \stdClass) {
            //La vista recibe una copia: el usuario de la petición es compartido y otros controladores leen después su id.
            //El id no viaja a la zona pública: ninguna vista lo usa (ADR 0061 §10).
            $viewUser = clone $this->user;
            $viewUser->avatar = AvatarModel::getAvatar((int) $this->user->id);
            $viewUser->hasAvatar = !is_null($viewUser->avatar);
            unset($viewUser->id, $viewUser->password, $viewUser->meta, $viewUser->failedAttempts, $viewUser->sessionsValidFrom);
            $view_data['user'] = $viewUser;
        }

        $this->setVariables($view_data);

    }

    /**
     * Verificar si una ruta es permitida y determinar pasos para permitirla o no
     *
     * PUNTO DE VARIACIÓN DEL MÓDULO. Aquí, y en ningún otro sitio, van las reglas de negocio
     * que oculten una ruta que los roles SÍ permiten. Está vacío a propósito: es la plantilla,
     * y su presencia dice dónde se escribe la regla el día que aparezca.
     *
     * Devolver `false` ESTRECHA lo que ya concedieron los roles; nunca ensancha. `routeName()`
     * llama a este método SIEMPRE, y `allowedRoute()` no hace más que preguntarle a
     * `routeName()` si devolvió cadena.
     *
     * @param string $name
     * @param string $route
     * @param array $params
     * @return bool
     */
    protected static function _allowedRoute(string $name, string $route, array $params = [])
    {
        return true;
    }
}
