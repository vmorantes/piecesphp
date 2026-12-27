<?php

/**
 * ServerDelegatedLinks.php
 */

namespace PiecesPHP\SystemStatus;

use PiecesPHP\Core\Statics\ProtectFileMiddleware;

/**
 * ServerDelegatedLinks - Los enlaces simbólicos de src/statics/server-delegated: cuántos hay, cuáles están rotos y su borrado.
 *
 * Nunca sigue un enlace: recorre el árbol sin entrar en los enlaces a carpetas, y borrar un enlace roto borra el
 * enlace, jamás su destino. Solo borra dentro de la raíz, y la raíz no se borra nunca.
 *
 * @package     PiecesPHP\SystemStatus
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ServerDelegatedLinks
{
    const RELATIVE_ROOT = 'statics/server-delegated';

    /**
     * @var string|null Raíz fijada por una prueba
     */
    private static $testRoot = null;

    /**
     * @return string
     */
    public static function root(): string
    {
        if (self::$testRoot === null) {
            return basepath(self::RELATIVE_ROOT);
        }
        //Como basepath(): con los enlaces resueltos.
        $resolved = realpath(self::$testRoot);
        return $resolved !== false ? $resolved : self::$testRoot;
    }

    /**
     * SOLO PARA PRUEBAS: recorre otra raíz; null vuelve a la real.
     *
     * @internal
     * @param string|null $root
     * @return void
     */
    public static function useRootForTesting(?string $root): void
    {
        self::$testRoot = $root;
    }

    /**
     * Todos los enlaces bajo la raíz, con si están rotos. Rutas relativas a la raíz.
     *
     * @return array{total:int,broken:string[]}
     */
    public static function scan(): array
    {
        $total = 0;
        $broken = [];
        foreach (self::links() as $path) {
            $total++;
            //file_exists() mira el destino sin tocarlo: false es que apunta a algo que no existe.
            if (!file_exists($path)) {
                $broken[] = self::relative($path);
            }
        }
        sort($broken);
        return ['total' => $total, 'broken' => $broken];
    }

    /**
     * Borra los enlaces rotos y luego las carpetas que quedan vacías dentro de la raíz (nunca la raíz).
     *
     * @return array{deleted:string[],emptiedDirectories:string[],failed:int}
     */
    public static function deleteBroken(): array
    {
        $root = rtrim(self::root(), '/');
        $deleted = [];
        $failed = 0;
        foreach (self::links() as $path) {
            if (!file_exists($path) && is_link($path) && self::isInside($path, $root)) {
                if (self::removeLink($path)) {
                    $deleted[] = self::relative($path);
                } else {
                    $failed++;
                }
            }
        }

        //De dentro hacia fuera, para que una carpeta cuyo único contenido era otra vacía también se vaya.
        $emptied = [];
        if (is_dir($root) && !is_link($root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $item) {
                $path = (string) $item->getPathname();
                if ($item->isDir() && !is_link($path) && $path !== $root && self::isInside($path, $root) && count(scandir($path) ?: []) === 2 && is_writable(dirname($path)) && rmdir($path)) {
                    $emptied[] = self::relative($path);
                }
            }
        }
        sort($deleted);
        sort($emptied);
        return ['deleted' => $deleted, 'emptiedDirectories' => $emptied, 'failed' => $failed];
    }

    /**
     * Borra TODOS los enlaces bajo la raíz, rotos o no, y luego las carpetas que quedan vacías
     * (nunca la raíz). Se regeneran al pedirse el estático.
     *
     * Cuerpo duplicado de deleteBroken() a propósito: unificarlos toca el camino de borrado que ya
     * está probado, y eso pide su propia ronda con su prueba.
     *
     * @return array{deleted:string[],emptiedDirectories:string[],failed:int}
     */
    public static function deleteAll(): array
    {
        $root = rtrim(self::root(), '/');
        $deleted = [];
        $failed = 0;
        foreach (self::links() as $path) {
            //Se borra el ENLACE, jamás su destino, y solo dentro de la raíz.
            if (is_link($path) && self::isInside($path, $root)) {
                if (self::removeLink($path)) {
                    $deleted[] = self::relative($path);
                } else {
                    $failed++;
                }
            }
        }

        //De dentro hacia fuera, para que una carpeta cuyo único contenido era otra vacía también se vaya.
        $emptied = [];
        if (is_dir($root) && !is_link($root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $item) {
                $path = (string) $item->getPathname();
                if ($item->isDir() && !is_link($path) && $path !== $root && self::isInside($path, $root) && count(scandir($path) ?: []) === 2 && is_writable(dirname($path)) && rmdir($path)) {
                    $emptied[] = self::relative($path);
                }
            }
        }
        sort($deleted);
        sort($emptied);
        return ['deleted' => $deleted, 'emptiedDirectories' => $emptied, 'failed' => $failed];
    }

    /**
     * Los enlaces que apuntan a una carpeta protegida, rotos o no. Rutas relativas a la raíz.
     *
     * @return string[]
     */
    public static function protectedLinks(): array
    {
        return self::protectedStatus()['links'];
    }

    /**
     * Los enlaces que apuntan a una carpeta protegida y cuántas carpetas no se pudieron mirar: con alguna, que no salga
     * ningún enlace no significa que no los haya. No lanza.
     *
     * @return array{links:string[],unreadable:int}
     */
    public static function protectedStatus(): array
    {
        $walk = self::linksAndUnreadable();
        $links = [];
        $unreadable = $walk['unreadable'];
        foreach ($walk['links'] as $path) {
            try {
                if (self::pointsToProtected($path)) {
                    $links[] = self::relative($path);
                }
            } catch (\Throwable) {
                //Un destino fuera de open_basedir da un aviso, y el aviso puede llegar como excepción.
                $unreadable++;
            }
        }
        sort($links);
        return ['links' => $links, 'unreadable' => $unreadable];
    }

    /**
     * Borra los enlaces que apuntan a una carpeta protegida. Las carpetas vacías se quedan: corre con el sitio en marcha, y
     * otra petición puede estar a punto de enlazar en ellas.
     *
     * @return array{deleted:string[],failed:int,unreadable:int}
     */
    public static function deleteProtected(): array
    {
        $root = rtrim(self::root(), '/');
        $deleted = [];
        $failed = 0;
        $walk = self::linksAndUnreadable();
        $unreadable = $walk['unreadable'];
        foreach ($walk['links'] as $path) {
            try {
                //Se borra el ENLACE, jamás su destino, y solo dentro de la raíz.
                if (self::pointsToProtected($path) && is_link($path) && self::isInside($path, $root)) {
                    if (self::removeLink($path)) {
                        $deleted[] = self::relative($path);
                    } else {
                        $failed++;
                    }
                }
            } catch (\Throwable) {
                //Uno que no se puede mirar no deja sin retirar a los demás.
                $unreadable++;
            }
        }
        sort($deleted);
        return ['deleted' => $deleted, 'failed' => $failed, 'unreadable' => $unreadable];
    }

    /**
     * Si el enlace lleva a una carpeta protegida, a algo de dentro o a una carpeta que contiene alguna. De uno roto se mira
     * adónde llevaría: su archivo puede volver.
     *
     * @param string $link
     * @return bool
     */
    private static function pointsToProtected(string $link): bool
    {
        $target = @readlink($link);
        if ($target === false) {
            return false;
        }
        if (!str_starts_with($target, '/') && preg_match('#^([A-Za-z]:|\\\\)#', $target) !== 1) {
            $target = dirname($link) . '/' . $target;
        }
        $real = realpath($target);
        if ($real === false) {
            $parent = realpath(dirname($target));
            $real = $parent !== false ? $parent . \DIRECTORY_SEPARATOR . basename($target) : $target;
        }
        if (ProtectFileMiddleware::isProtected($real)) {
            return true;
        }
        foreach (array_keys(ProtectFileMiddleware::getProtectedDirectories()) as $directory) {
            if (str_starts_with($directory, rtrim($real, '/\\') . \DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Borra un enlace si el proceso puede: sin permiso sobre su carpeta, un unlink da un aviso, y aquí un aviso aborta la
     * petición entera. Lo que no puede, no lo intenta y lo dice.
     *
     * @param string $path
     * @return bool
     */
    private static function removeLink(string $path): bool
    {
        if (!is_writable(dirname($path))) {
            return false;
        }
        if (@unlink($path)) {
            return true;
        }
        //Otro proceso pudo borrarlo antes: si ya no está, está hecho.
        clearstatcache(true, $path);
        return !is_link($path);
    }

    /**
     * Bytes de una carpeta, sin seguir enlaces; 0 si no existe.
     *
     * @param string $directory
     * @return int
     */
    public static function directorySize(string $directory): int
    {
        if (!is_dir($directory)) {
            return 0;
        }
        $size = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $item) {
            if ($item->isFile() && !$item->isLink()) {
                $size += (int) $item->getSize();
            }
        }
        return $size;
    }

    /**
     * Las rutas de los enlaces bajo la raíz. RecursiveDirectoryIterator no entra en los enlaces a carpetas.
     *
     * @return string[]
     */
    private static function links(): array
    {
        $root = self::root();
        if (!is_dir($root) || is_link($root)) {
            return [];
        }
        $links = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $item) {
            $path = (string) $item->getPathname();
            if (is_link($path)) {
                $links[] = $path;
            }
        }
        return $links;
    }

    /**
     * Lo mismo que links(), sin lanzar: lo que no se puede mirar se cuenta. Si server-delegated
     * es un enlace (una carpeta que comparten varias versiones), root() ya da la de verdad y se recorre.
     *
     * @return array{links:string[],unreadable:int}
     */
    private static function linksAndUnreadable(): array
    {
        $links = [];
        $unreadable = 0;
        try {
            $root = self::root();
            if (!is_dir($root)) {
                return ['links' => [], 'unreadable' => 0];
            }
            $unreadable += self::isUnreadableDirectory($root) ? 1 : 0;
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $item) {
                $path = (string) $item->getPathname();
                try {
                    if (is_link($path)) {
                        $links[] = $path;
                    } elseif (self::isUnreadableDirectory($path)) {
                        $unreadable++;
                    }
                } catch (\Throwable) {
                    //Un destino fuera de open_basedir da un aviso ya en is_link(): se cuenta ese, y se sigue con los demás.
                    $unreadable++;
                }
            }
        } catch (\Throwable) {
            //No se pudo abrir, o un aviso de PHP llegó como excepción: lo que falte por ver cuenta como no mirado.
            $unreadable = max(1, $unreadable);
        }
        return ['links' => $links, 'unreadable' => $unreadable];
    }

    /**
     * Si es una carpeta que este proceso no puede listar o atravesar: sin lo segundo, lo que hay dentro no se sabe qué es.
     *
     * @param string $path
     * @return bool
     */
    private static function isUnreadableDirectory(string $path): bool
    {
        if (!is_dir($path) || (is_readable($path) && (\DIRECTORY_SEPARATOR === '\\' || is_executable($path)))) {
            return false;
        }
        //Otro proceso pudo borrarla mientras se miraba: entonces no hay nada que contar.
        clearstatcache(true, $path);
        return is_dir($path);
    }

    /**
     * Por la ruta escrita, no por realpath: un enlace se juzga por dónde está, no por adónde apunta.
     *
     * @param string $path
     * @param string $root
     * @return bool
     */
    private static function isInside(string $path, string $root): bool
    {
        return str_starts_with($path, $root . '/') && !str_contains($path, '/../');
    }

    /**
     * @param string $path
     * @return string
     */
    private static function relative(string $path): string
    {
        return ltrim(mb_substr($path, mb_strlen(rtrim(self::root(), '/'))), '/');
    }
}
