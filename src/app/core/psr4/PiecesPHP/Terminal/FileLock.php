<?php

/**
 * FileLock.php
 */

namespace PiecesPHP\Terminal;

/**
 * FileLock - Un cerrojo por archivo que sustituye el que dejó otro usuario, sin que dos procesos entren a la vez.
 *
 * Un archivo que creó otro (un cron que corría como root) no se puede abrir para escribir. Pero flock() vale también sobre un
 * archivo abierto en solo lectura: si nadie lo tiene, se borra CON EL CERROJO TOMADO y se crea uno propio. Nada de chown.
 *
 * La regla que lo hace seguro: solo manda quien tiene el flock del archivo que AHORA está en la ruta. Tomar el de uno ya
 * sustituido no vale nada, y por eso tras cada flock() se compara lo abierto con lo que hay en la ruta.
 *
 * @package     PiecesPHP\Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class FileLock
{
    const TAKEN = 'taken';
    const BUSY = 'busy';
    /** No se puede usar: ni abrirlo, ni sustituirlo, ni saber si hay alguien dentro. */
    const UNUSABLE = 'unusable';

    /** Si en estas vueltas otros lo siguen sustituyendo, cuenta como ocupado: habrá otra pasada. */
    const MAX_ROUNDS = 3;

    /**
     * Toma el cerrojo, creando el archivo si falta. Nunca deja un aviso de PHP. Un enlace no se sigue ni se borra.
     *
     * @param string $path
     * @return array{0:string,1:resource|null} TAKEN y el archivo abierto; si no, BUSY o UNUSABLE y null
     */
    public static function acquire(string $path): array
    {
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            if (is_link($path)) {
                return [self::UNUSABLE, null];
            }
            //«n»: una tubería con nombre en esa ruta falla al momento, en vez de esperar a que alguien la lea.
            $handle = @fopen($path, 'cn');
            if ($handle !== false) {
                $wouldBlock = 0;
                if (!flock($handle, \LOCK_EX | \LOCK_NB, $wouldBlock)) {
                    self::close($handle);
                    return [self::refusal($wouldBlock), null];
                }
                if (self::isCurrent($handle, $path)) {
                    return [self::TAKEN, $handle];
                }
                self::close($handle);
                continue;
            }
            $replaced = self::removeIfFree($path);
            if ($replaced !== self::TAKEN) {
                return [$replaced, null];
            }
        }
        //Ocupado, salvo que ni ahora se pueda crear: no lo tiene otro, no se puede (un disco lleno).
        $handle = @fopen($path, 'cn');
        if ($handle !== false) {
            self::close($handle);
            return [self::BUSY, null];
        }
        clearstatcache(true, $path);
        return [file_exists($path) ? self::BUSY : self::UNUSABLE, null];
    }

    /**
     * Borra el archivo si nadie tiene su cerrojo, con él tomado mientras lo borra.
     *
     * @param string $path
     * @return string TAKEN: ya no está, o lo acaba de sustituir otro; BUSY: alguien lo tiene; UNUSABLE: no se puede saber o borrar
     */
    public static function removeIfFree(string $path): string
    {
        clearstatcache(true, $path);
        //Una sola mirada: con dos, el que otro sustituye entre medias parece otra cosa.
        $there = @lstat($path);
        if ($there === false) {
            //Lo borró otro a la vez, o no se puede crear: lo dice la carpeta.
            return is_writable(dirname($path)) ? self::TAKEN : self::UNUSABLE;
        }
        if (($there['mode'] & 0170000) !== 0100000) {
            return self::UNUSABLE;
        }
        //Primero para escribir y sin crearlo: en NFS, un flock exclusivo pide el archivo abierto para escribir.
        $handle = @fopen($path, 'r+n') ?: @fopen($path, 'rn');
        if ($handle === false) {
            return self::isUnreadable($path) ? self::UNUSABLE : self::TAKEN;
        }
        try {
            $wouldBlock = 0;
            if (!flock($handle, \LOCK_EX | \LOCK_NB, $wouldBlock)) {
                return self::refusal($wouldBlock);
            }
            if (!self::isCurrent($handle, $path)) {
                return self::TAKEN;
            }
            return @unlink($path) ? self::TAKEN : self::UNUSABLE;
        } finally {
            self::close($handle);
        }
    }

    /**
     * Si el archivo está y no se puede leer. Uno que otro sustituye entre medias falla alguna vez; uno ilegible, todas.
     *
     * @param string $path
     * @return bool
     */
    private static function isUnreadable(string $path): bool
    {
        for ($look = 0; $look < 5; $look++) {
            clearstatcache(true, $path);
            if (is_readable($path) || @lstat($path) === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Por qué flock() dijo que no: lo tiene otro, o el sistema de archivos no lo admite (NFS, sobre uno en solo lectura). Lo
     * segundo no es «en curso»: sería callar en cada pasada.
     *
     * @param int $wouldBlock El tercer argumento de flock()
     * @return string
     */
    private static function refusal(int $wouldBlock): string
    {
        return $wouldBlock === 1 ? self::BUSY : self::UNUSABLE;
    }

    /**
     * Si lo abierto sigue siendo lo que hay en la ruta: pudo sustituirlo otro entre abrirlo y tomar su cerrojo.
     *
     * @param resource $handle
     * @param string $path
     * @return bool
     */
    private static function isCurrent($handle, string $path): bool
    {
        clearstatcache(true, $path);
        $opened = fstat($handle);
        $there = @lstat($path);
        return $opened !== false && $there !== false && $opened['dev'] === $there['dev'] && $opened['ino'] === $there['ino'];
    }

    /**
     * @param resource $handle
     * @return void
     */
    private static function close($handle): void
    {
        //RETORNO-IGNORADO: al cerrar, el sistema suelta el flock igual; lo decidido no cambia.
        fclose($handle);
    }
}
