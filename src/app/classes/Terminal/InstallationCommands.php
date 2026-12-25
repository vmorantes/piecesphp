<?php

/**
 * InstallationCommands.php
 */

namespace Terminal;

/**
 * InstallationCommands - Cómo se escribe una orden en ESTA instalación, para decírsela a una persona.
 *
 * En un servidor se publica el contenido de src/, no el repositorio: ahí no hay bin/cli, y el guion de permisos lo lanza root
 * desde el paquete de la versión, fuera del sitio (ADR 0106 §2).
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
            : 'cd ' . self::argument($appDirectory) . " && php8.5 index.php cli {$action}";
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
     * La orden que ajusta los permisos de la instalación, lista para copiar. En un servidor la lanza root
     * (permissionsNeedRoot()) desde el paquete de la versión, descomprimido fuera del sitio en `/root/<carpeta>`, que solo sabe
     * quien lo hizo: nunca el guion del sitio ni una copia suya, que pudo cambiar cualquiera que lo controle.
     *
     * @param string|null $appDirectory La carpeta de la aplicación; null, la de esta (basepath(''))
     * @return string
     */
    public static function permissions(?string $appDirectory = null): string
    {
        $appDirectory = self::directory($appDirectory);
        $script = self::besideApp(self::ROOT_PERMISSIONS, $appDirectory);
        return $script !== null
            ? 'bash ' . self::argument($script)
            : 'chown -R root:root /root/<carpeta> && chmod -R go-w /root/<carpeta> && bash /root/<carpeta>/' . self::ROOT_PERMISSIONS . ' ' . self::argument($appDirectory);
    }

    /**
     * Si esa orden la tiene que lanzar root: en un servidor, el usuario del sitio no puede cambiar dueños.
     *
     * @param string|null $appDirectory La carpeta de la aplicación; null, la de esta (basepath(''))
     * @return bool
     */
    public static function permissionsNeedRoot(?string $appDirectory = null): bool
    {
        return self::besideApp(self::ROOT_PERMISSIONS, self::directory($appDirectory)) === null;
    }

    /**
     * La orden que ajusta esa carpeta de claves, permissions(); null si es otra que las dos que conoce el guion, las mismas que
     * AppKeyring::directory(): la de al lado de la aplicación y la de private/.
     *
     * @param string|null $keysDirectory null: aún no hay; el guion la crea
     * @param string|null $appDirectory La carpeta de la aplicación; null, la de esta (basepath(''))
     * @return string|null
     */
    public static function keysPermissionsScript(?string $keysDirectory, ?string $appDirectory = null): ?string
    {
        $parent = dirname(self::directory($appDirectory));
        return $keysDirectory === null || in_array(dirname($keysDirectory), [$parent, "{$parent}/private"], true) ? self::permissions($appDirectory) : null;
    }

    /**
     * Una ruta como argumento de una orden: entre comillas solo si le hacen falta.
     *
     * @param string $path
     * @return string
     */
    private static function argument(string $path): string
    {
        return preg_match('#^[\w./-]+$#D', $path) === 1 ? $path : escapeshellarg($path);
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
