<?php

/**
 * InstallationCommands.php
 */

namespace Terminal;

/**
 * InstallationCommands - Cómo se escribe una orden en ESTA instalación, para decírsela a una persona.
 *
 * En un servidor se publica el contenido de src/, no el repositorio: ahí no hay bin/cli ni permissions-and-property.sh. Los
 * dos cuentan con que la aplicación esté en una carpeta src/ a su lado; sin ella no son de esta instalación.
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class InstallationCommands
{
    const CLI = 'bin/cli';
    const ROOT_PERMISSIONS = 'permissions-and-property.sh';

    /**
     * Una acción de la terminal, lista para copiar: en un servidor, con el cambio a su carpeta delante.
     *
     * @param string $action Con sus parámetros
     * @param string|null $appDirectory La carpeta de la aplicación; null, la de esta (basepath(''))
     * @return string
     */
    public static function action(string $action, ?string $appDirectory = null): string
    {
        $appDirectory = self::directory($appDirectory);
        return self::besideApp(self::CLI, $appDirectory) !== null
            ? self::CLI . ' ' . $action
            : 'cd ' . (preg_match('#^[\w./-]+$#D', $appDirectory) === 1 ? $appDirectory : escapeshellarg($appDirectory)) . " && php8.5 index.php cli {$action}";
    }

    /**
     * Lo mismo sin la carpeta: para un texto que sale de la instalación, como el informe de la Salud.
     *
     * @param string $action Con sus parámetros
     * @param string|null $appDirectory La carpeta de la aplicación; null, la de esta (basepath(''))
     * @return string
     */
    public static function actionWithoutPath(string $action, ?string $appDirectory = null): string
    {
        return (self::besideApp(self::CLI, self::directory($appDirectory)) !== null ? self::CLI : 'php8.5 index.php cli') . ' ' . $action;
    }

    /**
     * El guion que ajusta esa carpeta de claves; null si ninguno lo hace. Solo el de la raíz ajusta la que está a su lado: ni la
     * de private/, ni nada en un servidor, donde permissions.sh no sale de la carpeta de la aplicación.
     *
     * @param string|null $keysDirectory null: aún no hay; el guion crea la de su lado
     * @param string|null $appDirectory La carpeta de la aplicación; null, la de esta (basepath(''))
     * @return string|null
     */
    public static function keysPermissionsScript(?string $keysDirectory, ?string $appDirectory = null): ?string
    {
        $appDirectory = self::directory($appDirectory);
        return $keysDirectory === null || dirname($keysDirectory) === dirname($appDirectory) ? self::besideApp(self::ROOT_PERMISSIONS, $appDirectory) : null;
    }

    /**
     * @param string|null $appDirectory
     * @return string Sin barra final
     */
    private static function directory(?string $appDirectory): string
    {
        return rtrim(str_replace('\\', '/', $appDirectory ?? basepath('')), '/');
    }

    /**
     * La ruta de un archivo del repositorio que contiene la carpeta de la aplicación; null si no está.
     *
     * @param string $relative
     * @param string $appDirectory
     * @return string|null
     */
    private static function besideApp(string $relative, string $appDirectory): ?string
    {
        $path = dirname($appDirectory) . '/' . $relative;
        //Fuera de open_basedir, is_file() avisa: ese candidato se salta sin tocar el disco.
        return basename($appDirectory) === 'src' && path_within_open_basedir($path) && is_file($path) ? $path : null;
    }
}
