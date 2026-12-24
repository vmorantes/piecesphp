<?php

/**
 * BuiltInBannerPublicController.php
 */

namespace PiecesPHP\BuiltIn\Banner\Controllers;

use PiecesPHP\BuiltIn\Banner\BuiltInBannerLang;
use PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes;
use PiecesPHP\BuiltIn\Banner\Mappers\BuiltInBannerMapper;
use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Utilities\OsTicket\OsTicketAPI;
use PiecesPHP\UserSystem\ORM\AvatarModel;
use PiecesPHP\UserSystem\UserTypes;

/**
 * BuiltInBannerPublicController.
 *
 * @package     PiecesPHP\BuiltIn\Banner\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 */
class BuiltInBannerPublicController extends BaseController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'built-in-banner';

    /**
     * @var string
     */
    protected static $baseRouteName = 'built-in-banner';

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

    const BASE_JS_DIR = BuiltInBannerController::BASE_JS_DIR;
    const BASE_CSS_DIR = BuiltInBannerController::BASE_CSS_DIR;
    const LANG_GROUP = BuiltInBannerLang::LANG_GROUP;

    public function __construct()
    {
        parent::__construct(false); //No cargar ningún modelo automáticamente.
        $this->init();

        $this->model = (new BuiltInBannerMapper())->getModel();
        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');
        add_global_asset(BuiltInBannerRoutes::staticRoute('globals-vars.css'), 'css');
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function all(Request $request, Response $response)
    {
        return (new BuiltInBannerController)->all($request, $response);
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
        return (new BuiltInBannerPublicController)->render($name, $data, $mode, $format);
    }

    /**
     * @inheritDoc
     */
    public function render(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        return parent::render(trim($name, '/'), $data, $mode, $format);
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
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
            //JSON
            new Route( //JSON con todos los elementos
                "{$startRoute}/all[/]",
                $classname . ':all',
                self::$baseRouteName . '-ajax-all',
                'GET'
            ),

        ];

        $group->register($routes);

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
            //La vista recibe una copia: el usuario de la petición es compartido y otros controladores lo leen después.
            $viewUser = clone $this->user;
            $viewUser->avatar = AvatarModel::getAvatar((int) $this->user->id);
            $viewUser->hasAvatar = !is_null($viewUser->avatar);
            unset($viewUser->password, $viewUser->meta, $viewUser->failedAttempts, $viewUser->sessionsValidFrom);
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
