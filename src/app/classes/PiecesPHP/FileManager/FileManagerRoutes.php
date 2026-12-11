<?php

/**
 * FileManagerRoutes.php
 */

namespace PiecesPHP\FileManager;

use PiecesPHP\Core\Menu\MenuGroup;
use PiecesPHP\Core\Menu\MenuGroupCollection;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\FileManager\Controllers\FileManagerController;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * FileManagerRoutes.
 *
 * @package     PiecesPHP\FileManager
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 */
class FileManagerRoutes
{

    /**
     * @var boolean
     */
    private static $init = false;

    /**
     * @var boolean
     */
    private static $sharedRegistered = false;

    //La pantalla del gestor; el Atlas la lee como el interruptor del módulo: no la vuelvas «alguna capa».
    const FILE_MANAGER_ENABLE = FILE_MANAGER_MODULE;
    const RICH_EDITOR_ENABLE = FILE_MANAGER_RICH_EDITOR_MODULE;

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        if (self::FILE_MANAGER_ENABLE) {
            $group = self::shared($group);
            \PiecesPHP\Core\Routing\InvocationStrategy::appendBeforeCallMethod(function () {
                self::init();
            });
        }

        if (self::RICH_EDITOR_ENABLE) {
            $group = self::shared($group);
            \PiecesPHP\Core\Routing\InvocationStrategy::appendBeforeCallMethod(function () {
                //El editor enriquecido no arma estas URL: viven bajo admin/ y admin_url no lo dice. Vacías, sin permiso.
                add_to_front_configurations('richEditorFileManagerURLs', [
                    'configuration' => FileManagerController::routeName('filemanager-configuration-rich-editor'),
                    'explorer' => FileManagerController::routeName('filemanager-rich-editor'),
                ]);
            });
        }

        return $group;
    }

    /**
     * Lo que necesitan las dos capas: las rutas (cada una con su interruptor), los estáticos y las traducciones
     *
     * @param RouteGroup $group
     * @return RouteGroup
     */
    protected static function shared(RouteGroup $group)
    {
        //Las dos capas lo piden: las rutas y el resolvedor de estáticos se registran una sola vez.
        if (!self::$sharedRegistered) {
            $group = FileManagerController::routes($group);
            self::staticResolver($group);
            FileManagerLang::injectLang();
            self::$sharedRegistered = true;
        }
        return $group;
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

            if ($currentUserType === UsersModel::TYPE_USER_ROOT) {

                $sidebar->addItem(new MenuGroup(
                    [
                        'name' => __(FileManagerLang::LANG_GROUP, 'Gestor de archivos'),
                        'visible' => FileManagerController::allowedRoute('filemanager'),
                        'href' => FileManagerController::routeName('filemanager'),
                        'asLink' => true,
                        'position' => MenuGroupCollection::BAND_DATA + 10,
                        'icon' => 'hdd outline',
                    ]
                ));

            }
        }

        self::$init = true;

    }

    /**
     * @param string $segment
     * @return string
     */
    public static function staticRoute(string $segment = '')
    {
        //El resolvedor existe si alguna capa lo registró en shared().
        return get_router()->getContainer()->get('staticRouteModulesResolver')(self::class, $segment, __DIR__ . '/Statics', self::$sharedRegistered);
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

        $routeStatics = new Route('filemanager/statics-resolver/[{params:.*}]', $callableHandler, FileManagerRoutes::class);
        $group->register([$routeStatics]);

    }

}
