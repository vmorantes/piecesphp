<?php

/**
 * ProjectTranslations.php
 */

namespace PiecesPHP\LocalizationSystem\Util;

use PiecesPHP\Core\Config;
use PiecesPHP\SystemStatus\Controllers\SystemStatusController;

/**
 * ProjectTranslations - Las traducciones de proyecto escritas a mano en PHP: app/lang/project-translations/<idioma>/<grupo>.php,
 * una carpeta que el servidor web no escribe (ADR 0094). De app/lang/dynamic-translations/ solo se lee el JSON de siempre:
 * un .php que quede ahí no se carga, y legacyFiles() lo lista para la Salud de la instalación y verify-integrity.
 *
 * @package     PiecesPHP\LocalizationSystem\Util
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ProjectTranslations
{

    /** La carpeta de las traducciones de proyecto en PHP, relativa a src/. No está en writable-dirs.txt. */
    const DIRECTORY = 'app/lang/project-translations';

    /** La carpeta de antes, que el servidor web escribe: de ella solo se lee el JSON. */
    const LEGACY_DIRECTORY = 'app/lang/dynamic-translations';

    /**
     * Incluye cada <idioma>/<grupo>.php de la carpeta y añade sus textos al grupo. Solo los idiomas admitidos y «default»,
     * y solo archivos regulares: un enlace simbólico podría llevar a una carpeta que la web escribe.
     *
     * @param string|null $root La raíz de src/; null, la de la instalación. Solo las suites la cambian.
     * @return string[] Los archivos cargados, relativos a la carpeta
     */
    public static function load(?string $root = null): array
    {
        $loaded = [];
        $directory = self::path(self::DIRECTORY, $root);
        //Tampoco la carpeta misma puede ser un enlace: llevaría a otra, quizá a la que escribe la web.
        if (is_link($directory)) {
            return [];
        }
        foreach (array_merge(Config::get_allowed_langs(), ['default']) as $lang) {
            $langDirectory = "{$directory}/{$lang}";
            if (!is_dir($langDirectory) || is_link($langDirectory)) {
                continue;
            }
            $files = scandir($langDirectory);
            foreach ($files === false ? [] : $files as $file) {
                $path = "{$langDirectory}/{$file}";
                if (!str_ends_with($file, '.php') || is_link($path) || !is_file($path)) {
                    continue;
                }
                $messages = (static function (string $file): mixed {
                    return include $file;
                })($path);
                if (!is_array($messages)) {
                    continue;
                }
                $group = substr($file, 0, -4);
                foreach ($messages as $key => $value) {
                    if (is_string($value)) {
                        Config::addLangMessage($lang, $group, (string) $key, $value);
                    }
                }
                $loaded[] = "{$lang}/{$file}";
            }
        }
        return $loaded;
    }

    /**
     * Los .php que quedan en la carpeta de antes: ya no se cargan.
     *
     * @param string|null $root La raíz de src/; null, la de la instalación. Solo las suites la cambian.
     * @return string[] Relativos a src/
     */
    public static function legacyFiles(?string $root = null): array
    {
        $directory = self::path(self::LEGACY_DIRECTORY, $root);
        if (!is_dir($directory)) {
            return [];
        }
        $found = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && strtolower($item->getExtension()) === 'php') {
                $found[] = self::LEGACY_DIRECTORY . substr(str_replace('\\', '/', $item->getPathname()), strlen($directory));
            }
        }
        sort($found, \SORT_STRING);
        return $found;
    }

    /**
     * Qué hacer con uno de legacyFiles(): el mismo texto en la Salud de la instalación y en verify-integrity.
     *
     * @param string $relative
     * @return string
     */
    public static function legacyMessage(string $relative): string
    {
        $target = self::DIRECTORY . substr($relative, strlen(self::LEGACY_DIRECTORY));
        return sprintf(__(SystemStatusController::LANG_GROUP, '%s ya no se carga: las traducciones de proyecto en PHP van en %s/<idioma>/. Muévelo a %s (con git mv si está versionado).'), $relative, self::DIRECTORY, $target);
    }

    /**
     * @param string $relative
     * @param string|null $root
     * @return string
     */
    private static function path(string $relative, ?string $root): string
    {
        return rtrim($root ?? basepath(''), '/') . '/' . $relative;
    }
}
