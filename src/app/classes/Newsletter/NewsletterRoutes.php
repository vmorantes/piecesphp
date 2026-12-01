<?php

/**
 * NewsletterRoutes.php
 */

namespace Newsletter;

use Newsletter\Controllers\NewsletterController;
use PiecesPHP\Core\Menu\MenuGroup;
use PiecesPHP\Core\Menu\MenuGroupCollection;
use PiecesPHP\Core\ProjectStart;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\CSSVariables;

/**
 * NewsletterRoutes.
 *
 * @package     Newsletter
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 */
class NewsletterRoutes
{

    /**
     * @var boolean
     */
    private static $init = false;

    const ENABLE = NEWSLETTER_MODULE;

    /**
     * @var bool|null Solo las pruebas lo ponen (swapEnabledForTesting); null es ENABLE.
     */
    private static ?bool $enabledForTesting = null;

    /**
     * El interruptor del módulo para lo que corre fuera del registro de rutas (la siembra, H381).
     *
     * @return bool
     */
    public static function enabled(): bool
    {
        return self::$enabledForTesting ?? self::ENABLE;
    }

    /**
     * Enciende (true), apaga (false) o devuelve a ENABLE (null) el interruptor, y devuelve lo que había.
     *
     * @param bool|null $enabled
     * @return bool|null
     */
    public static function swapEnabledForTesting(?bool $enabled): ?bool
    {
        $previous = self::$enabledForTesting;
        self::$enabledForTesting = $enabled;
        return $previous;
    }

    /**
     * @param RouteGroup $groupAdministration
     * @param RouteGroup $groupPublic
     * @return RouteGroup[] Con los índices groupAdministration y groupPublic
     */
    public static function routes(RouteGroup $groupAdministration, RouteGroup $groupPublic)
    {
        if (self::ENABLE) {

            //El alta sin sesión es un dato (un formulario de máquina): con public_area = false no se registra (P399).
            NewsletterController::routes($groupAdministration, $groupPublic, ProjectStart::publicData());

            self::staticResolver($groupAdministration);

            NewsletterLang::injectLang();

            \PiecesPHP\Core\Routing\InvocationStrategy::appendBeforeCallMethod(function () {
                self::init();
            });

        }

        return [
            'groupAdministration' => $groupAdministration,
            'groupPublic' => $groupPublic,
        ];
    }

    /**
     * @return void|null
     */
    public static function init()
    {

        if (!self::$init) {

            $currentUser = getLoggedFrameworkUser();

            if ($currentUser === null) {
                return null;
            }

            $currentUserType = (int) $currentUser->type;

            /**
             * @category AddToBackendSidebarMenu
             * @var MenuGroupCollection $sidebar
             */
            $sidebar = get_sidebar_menu();

            $sidebar->addItem(new MenuGroup([
                'name' => __(NewsletterLang::LANG_GROUP, 'Suscriptores'),
                'icon' => 'envelope open outline',
                'asLink' => true,
                'href' => NewsletterController::routeName('list'),
                'visible' => NewsletterController::allowedRoute('list'),
                'position' => MenuGroupCollection::BAND_COMMUNICATION,
            ]));

        }

        self::$init = true;

    }

    /**
     * @param string $segment
     * @return string
     */
    public static function staticRoute(string $segment = '')
    {
        return get_router()->getContainer()->get('staticRouteModulesResolver')(self::class, $segment, __DIR__ . '/Statics', self::ENABLE);
    }

    /**
     * @param RouteGroup $group
     * @return void
     */
    protected static function staticResolver(RouteGroup $group)
    {

        /**
         * @param Request $request
         * @param Response $response
         * @param array $args
         * @return Response
         */
        $callableHandler = function (Request $request, Response $response, array $args) {
            $server = new ServerStatics();
            return $server->serve($request, $response, $args, __DIR__ . '/Statics');
        };

        /**
         * @param Request $request
         * @param Response $response
         * @return Response
         */
        $cssGlobalVariables = function (Request $request, Response $response) {
            $css = CSSVariables::instance('global');
            return $css->toResponse($request, $response, false);
        };

        $routeStatics = [
            new Route('newsletter/statics/globals-vars.css', $cssGlobalVariables, NewsletterRoutes::class . '-global-vars'),
            new Route('newsletter/statics/[{params:.*}]', $callableHandler, NewsletterRoutes::class),
        ];
        $group->register($routeStatics);

    }

}
