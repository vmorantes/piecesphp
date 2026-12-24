<?php

/**
 * DocumentsRoutes.php
 */

namespace Documents;

use Documents\Controllers\DocumentsController;
use Documents\Util\DocumentFileTypes;
use Forms\DocumentTypes\DocumentTypesRoutes;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Core\Menu\MenuGroup;
use PiecesPHP\Core\Menu\MenuGroupCollection;
use PiecesPHP\Core\Menu\MenuItem;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\CSSVariables;

/**
 * DocumentsRoutes.
 *
 * @package     Documents
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2022
 */
class DocumentsRoutes
{

    /**
     * @var boolean
     */
    private static $init = false;

    const ENABLE = DOCUMENTS_MODULE_ENABLE && DocumentTypesRoutes::ENABLE;

    /**
     * @var bool|null Solo las pruebas lo ponen (swapEnabledForTesting); null es el interruptor de verdad.
     */
    private static ?bool $enabledForTesting = null;

    /**
     * El interruptor del módulo para lo que corre fuera del registro de rutas (la siembra, H381). Sin la prueba, el suyo
     * y el de los tipos de documento, como ENABLE.
     *
     * @return bool
     */
    public static function enabled(): bool
    {
        return self::$enabledForTesting ?? (DOCUMENTS_MODULE_ENABLE && DocumentTypesRoutes::enabled());
    }

    /**
     * Solo el interruptor de Documentos, sin la cadena: lo lee DocumentTypesRoutes::enabled() (leer enabled() sería un ciclo).
     *
     * @return bool
     */
    public static function switchedOn(): bool
    {
        return self::$enabledForTesting ?? DOCUMENTS_MODULE_ENABLE;
    }

    /**
     * Apaga (false) o devuelve (null); true enciende aunque los tipos de documento estén apagados, imposible en producción.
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
    public static function routes(RouteGroup $groupAdministration)
    {
        //Fuera del if, como las demás: la fila existe aunque el módulo esté apagado.
        ConfigOptions::declare(DocumentFileTypes::CONFIG_NAME, DocumentFileTypes::class, ConfigOptions::SHAPE_JSON);
        if (self::ENABLE) {

            $groupAdministration = DocumentsController::routes($groupAdministration);

            self::staticResolver($groupAdministration);

            DocumentsLang::injectLang();

            DocumentsMcp::register();

            \PiecesPHP\Core\Routing\InvocationStrategy::appendBeforeCallMethod(function () {
                //La fila de la base se aplica después de registrar las rutas: la puerta anuncia los tipos que rigen ya.
                DocumentsMcp::refreshFileTypes();
                self::init();
            });

        }

        return [
            'groupAdministration' => $groupAdministration,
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

            $sidebar->addItem(new MenuGroup(
                [
                    'name' => __(DocumentsLang::LANG_GROUP, 'Documentos'),
                    'icon' => 'file alternate outline',
                    'position' => MenuGroupCollection::BAND_CONTENTS + 20,
                    'items' => [
                        new MenuItem([
                            'text' => __(DocumentsLang::LANG_GROUP, 'Gestionar'),
                            'visible' => DocumentsController::allowedRoute('list'),
                            'href' => DocumentsController::routeName('list'),
                        ]),
                        new MenuItem([
                            'text' => __(DocumentsLang::LANG_GROUP, 'Explorar'),
                            'visible' => DocumentsController::allowedRoute('explorer'),
                            'href' => DocumentsController::routeName('explorer'),
                        ]),
                    ],
                ]
            ));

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
            new Route('document/statics-resolver/globals-vars.css', $cssGlobalVariables, DocumentsRoutes::class . '-global-vars'),
            new Route('document/statics-resolver/[{params:.*}]', $callableHandler, DocumentsRoutes::class),
        ];

        $group->register($routeStatics);

    }

}
