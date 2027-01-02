<?php

/**
 * SiteDesignRoutes.php
 */

namespace PiecesPHP\PublicSite\Panel;

use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\PublicSite\Panel\Controllers\SiteDesignController;
use PiecesPHP\PublicSite\SitePublisher;

//El interruptor vive en $config['public_site_publish'] y no en constants.php. Como constante, el manual y las comprobaciones
//tratan esto como cualquier módulo apagado.
if (!defined('PUBLIC_SITE_PUBLISH_PANEL')) {
    define('PUBLIC_SITE_PUBLISH_PANEL', SitePublisher::isEnabled());
}

/**
 * SiteDesignRoutes - «Diseño del sitio» (ADR 0110): rutas, estáticos y aviso, solo root. Apagado no registra nada.
 *
 * @package     PiecesPHP\PublicSite\Panel
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class SiteDesignRoutes
{
    const ENABLE = PUBLIC_SITE_PUBLISH_PANEL;

    /**
     * @param RouteGroup $groupAdministration
     * @return RouteGroup
     */
    public static function routes(RouteGroup $groupAdministration): RouteGroup
    {
        //Fuera del if: el mapa del código no sabe leer un interruptor que sale de config.php y echaría en falta estos textos.
        SiteDesignLang::injectLang();
        if (self::ENABLE) {
            $groupAdministration = SiteDesignController::routes($groupAdministration);
            self::staticResolver($groupAdministration);
            PublicationAlert::register();
        }
        return $groupAdministration;
    }

    /**
     * Su entrada en Configuración › Sistema; vacío, apagado.
     *
     * @return array<int,array{name:string,icon:string,href:string,visible:bool}>
     */
    public static function menuItems(): array
    {
        if (!self::ENABLE) {
            return [];
        }
        return [[
            'name' => __(SiteDesignLang::LANG_GROUP, 'Diseño del sitio'),
            'icon' => 'object group outline',
            'href' => (string) SiteDesignController::routeName('view', [], true),
            'visible' => SiteDesignController::allowedRoute('view'),
        ]];
    }

    /**
     * @param string $segment
     * @return string
     */
    public static function staticRoute(string $segment = '')
    {
        return get_router()->getContainer()->get('staticRouteModulesResolver')(self::class, $segment, __DIR__ . '/Statics', self::ENABLE); //@pcsphp-llama \PiecesPHP\Core\Statics\ServerStatics::getSymbolicLink
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    protected static function staticResolver(RouteGroup $group)
    {
        $callableHandler = function (Request $request, Response $response, array $args) {
            $server = new ServerStatics();
            return $server->serve($request, $response, $args, __DIR__ . '/Statics');
        };
        $group->register([
            new Route('site-design/statics/[{params:.*}]', $callableHandler, self::class),
        ]);
        return $group;
    }
}
