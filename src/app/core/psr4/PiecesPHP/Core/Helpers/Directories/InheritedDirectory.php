<?php

/**
 * InheritedDirectory.php
 */

namespace PiecesPHP\Core\Helpers\Directories;

/**
 * InheritedDirectory. Crea carpetas con los permisos de la que las contiene (ADR 0104).
 *
 * El guion de permisos decide quién escribe en cada carpeta y la aplicación lo copia: la web y la terminal comparten lo que
 * comparta la de arriba, y no se abre nada donde solo escribe un usuario. El grupo y el setgid los hereda el sistema: un
 * chmod() después le quitaría el setgid.
 *
 * @package     PiecesPHP\Core\Helpers\Directories
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class InheritedDirectory
{
    /** Lo que se copia de la contenedora: nunca la escritura de otros. */
    const MODE_MASK = 0775;

    const GROUP_WRITE = 0020;

    const SETGID = 02000;

    /**
     * Crea la carpeta y las que falten hasta ella. La que ya existe no se toca. No avisa: el fallo es el false.
     *
     * @param string $path
     * @return bool Si la carpeta existe al terminar
     */
    public static function create(string $path): bool
    {
        return self::build($path, false);
    }

    /**
     * Como create(), y si no puede deja además el aviso de mkdir(), que en local aborta: para quien no mira el resultado.
     *
     * @param string $path
     * @return bool Si la carpeta existe al terminar
     */
    public static function createOrWarn(string $path): bool
    {
        return self::build($path, true);
    }

    /**
     * El modo con el que nace una carpeta dentro de esa otra, leído del disco; null si no se puede leer.
     *
     * @param string $container
     * @return int|null
     */
    public static function modeInside(string $container): ?int
    {
        clearstatcache(true, $container);
        $permissions = @fileperms($container);
        if ($permissions === false) {
            return null;
        }
        $mode = $permissions & self::MODE_MASK;
        //Sin setgid, la nueva nace con el grupo del proceso: si no es el de la contenedora, se le abriría a otro grupo.
        if (($permissions & self::SETGID) === 0 && @filegroup($container) !== self::processGroup()) {
            $mode &= ~self::GROUP_WRITE;
        }
        return $mode;
    }

    /**
     * El grupo efectivo del proceso; null si no se sabe, y entonces no coincide con ninguno.
     *
     * @return int|null
     */
    private static function processGroup(): ?int
    {
        if (function_exists('posix_getegid')) {
            return posix_getegid();
        }
        //Sin la extensión posix, el dueño de /proc/self (Linux): si no se deja leer, null, que quita la escritura de grupo.
        $group = @filegroup('/proc/self');
        return $group !== false ? $group : null;
    }

    /**
     * @param string $path
     * @param bool $warn
     * @return bool
     */
    private static function build(string $path, bool $warn): bool
    {
        clearstatcache(true, $path);
        $missing = [];
        for ($current = $path; !is_dir($current); $current = dirname($current)) {
            if ($current === dirname($current)) {
                return false;
            }
            $missing[] = $current;
        }
        foreach (array_reverse($missing) as $level) {
            //De uno en uno: mkdir() recursivo da a los intermedios el modo del último, no el de su contenedora.
            //Un archivo o un enlace roto en medio falla aquí, en su nivel.
            if (!is_dir($level) && !self::makeLevel($level, self::modeInside(dirname($level)) ?? 0700, $warn)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Un nivel. Si otro proceso lo creó antes, vale el suyo.
     *
     * @param string $level
     * @param int $mode
     * @param bool $warn
     * @return bool
     */
    private static function makeLevel(string $level, int $mode, bool $warn): bool
    {
        $previousUmask = umask(0);
        try {
            if (@mkdir($level, $mode)) {
                return true;
            }
        } finally {
            umask($previousUmask);
        }
        clearstatcache(true, $level);
        if (is_dir($level)) {
            return true;
        }
        //Se repite sin silenciar para que el aviso sea el de PHP, con su motivo; ya con la umask del proceso, porque el
        //manejador puede escribir su registro ahí mismo.
        return $warn && mkdir($level, $mode);
    }
}
