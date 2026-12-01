<?php

/**
 * FormsRoutes.php
 */

namespace Forms;

use Forms\Categories\CategoriesLang;
use Forms\Categories\CategoriesRoutes;
use Forms\Categories\Controllers\CategoriesController;
use Forms\DocumentTypes\DocumentTypesRoutes;
use PiecesPHP\Core\Menu\MenuGroup;
use PiecesPHP\Core\Menu\MenuGroupCollection;
use PiecesPHP\Core\Menu\MenuItem;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;

/**
 * FormsRoutes.
 *
 * @package     Forms
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2022
 */
class FormsRoutes
{

    const ENABLE = FORMS_MODULE_ENABLE;

    /**
     * @var bool|null Solo las pruebas lo ponen (swapEnabledForTesting); null es ENABLE.
     */
    private static ?bool $enabledForTesting = null;

    /**
     * @var boolean
     */
    private static $init = false;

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
     * @return RouteGroup[] Con los índices groupAdministration
     */
    public static function routes(RouteGroup $groupAdministration)
    {
        if (self::ENABLE) {

            CategoriesRoutes::routes($groupAdministration);
            DocumentTypesRoutes::routes($groupAdministration);

            \PiecesPHP\Core\Routing\InvocationStrategy::appendBeforeCallMethod(function () {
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

            $sidebar->addItem(new MenuGroup([
                'name' => __(ADMIN_MENU_LANG_GROUP, 'Formularios'),
                'icon' => 'clipboard list',
                'items' => [
                    new MenuItem([
                        'text' => __(CategoriesLang::LANG_GROUP, 'Categorías'),
                        'href' => CategoriesController::routeName('list'),
                        'visible' => CategoriesController::allowedRoute('list'),
                    ]),
                ],
                'position' => MenuGroupCollection::BAND_CONTENTS + 30,
            ]));

        }

        self::$init = true;

    }

}
