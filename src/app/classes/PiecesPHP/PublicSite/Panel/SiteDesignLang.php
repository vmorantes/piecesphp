<?php

/**
 * SiteDesignLang.php
 */

namespace PiecesPHP\PublicSite\Panel;

use PiecesPHP\Core\Config;
use PiecesPHP\LangInjector;

/**
 * SiteDesignLang - Los textos de «Diseño del sitio».
 *
 * @package     PiecesPHP\PublicSite\Panel
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class SiteDesignLang extends LangInjector
{

    const LANG_GROUP = 'site-design';

    /**
     * @return void
     */
    public static function injectLang()
    {
        $injector = new LangInjector(__DIR__ . '/lang', Config::get_allowed_langs());
        $injector->injectGroup(self::LANG_GROUP);
    }

}
