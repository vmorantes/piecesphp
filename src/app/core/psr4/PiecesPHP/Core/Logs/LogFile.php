<?php

/**
 * LogFile.php
 */

namespace PiecesPHP\Core\Logs;

/**
 * LogFile - La única forma de abrir o crear un registro de errores: nunca a través de un enlace.
 *
 * La carpeta de registros la escribe el servidor web. Si en la ruta de un registro hay un enlace, escribir por él cambiaría
 * otro archivo con los permisos de quien escribe. Solo se usa un archivo normal, y es el abierto el que se comprueba.
 *
 * Sin chmod() por ruta, que también seguiría el enlace: el modo sale de la umask. Ningún método deja salir un aviso de PHP:
 * los llama el manejador de errores.
 *
 * @package     PiecesPHP\Core\Logs
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class LogFile
{
    /**
     * Lo que se le quita a un archivo nuevo: queda en 0664, para la web y la terminal.
     */
    const UMASK = 0002;

    /**
     * Otro proceso puede rotar o podar el archivo entre dos pasos: se vuelve a empezar estas veces.
     */
    const MAX_ROUNDS = 5;

    /**
     * Lo que tiene de fábrica una carpeta de registros: ni se borra ni se cuenta como ajeno.
     */
    const FOLDER_FIXTURES = ['.', '..', '.keep', '.gitignore', '.htaccess'];

    /**
     * Desde cuándo un temporal es un resto, y no de otro proceso en marcha.
     */
    const TEMPORARY_SECONDS = 3600;

    /**
     * Abre el registro para leer y escribir, al final, y lo crea si falta. Sin cerrojo: para escribir, openLocked().
     *
     * @param string $path
     * @return resource|null null si ahí hay un enlace, una carpeta, una tubería…, o no se puede abrir
     */
    public static function open(string $path)
    {
        $previousUmask = umask(self::UMASK);
        try {
            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                clearstatcache(true, $path);
                $there = @lstat($path);
                if ($there !== false && !self::isRegular($there)) {
                    return null;
                }
                if ($there === false) {
                    if (!self::create($path)) {
                        return null;
                    }
                    continue;
                }
                //«r+» no crea: con «a», «c» o «x», un enlace roto puesto entre medias crearía su destino, porque PHP resuelve los
                //enlaces antes de abrir. «n»: una tubería puesta entre medias no deja esperando.
                $handle = @fopen($path, 'r+n');
                if ($handle === false) {
                    clearstatcache(true, $path);
                    $now = @lstat($path);
                    if ($now !== false && self::isSame($now, $there)) {
                        return null;
                    }
                    continue;
                }
                $opened = fstat($handle);
                if ($opened !== false && self::isSame($opened, $there) && fseek($handle, 0, \SEEK_END) === 0) {
                    return $handle;
                }
                self::close($handle);
            }
            return null;
        } finally {
            umask($previousUmask);
        }
    }

    /**
     * Lo mismo, con LOCK_EX tomado sobre el archivo que AHORA está en la ruta y colocado al final. Quien esperaba el cerrojo
     * mientras otro rotaba o podaba tiene el archivo viejo: lo escrito ahí se perdería.
     *
     * @param string $path
     * @return resource|null
     */
    public static function openLocked(string $path)
    {
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $handle = self::open($path);
            if ($handle === null) {
                return null;
            }
            if (!flock($handle, \LOCK_EX)) {
                self::close($handle);
                return null;
            }
            clearstatcache(true, $path);
            $there = @lstat($path);
            $opened = fstat($handle);
            if ($there !== false && $opened !== false && self::isSame($opened, $there) && fseek($handle, 0, \SEEK_END) === 0) {
                return $handle;
            }
            self::close($handle);
        }
        return null;
    }

    /**
     * @param string $path
     * @param string $text
     * @return bool Si se escribió entero
     */
    public static function append(string $path, string $text): bool
    {
        $handle = self::openLocked($path);
        if ($handle === null) {
            return false;
        }
        $written = @fwrite($handle, $text) === strlen($text) && @fflush($handle);
        self::close($handle);
        return $written;
    }

    /**
     * Deja el registro con ese contenido. Se trunca lo ya abierto y comprobado, nunca la ruta.
     *
     * @param string $path
     * @param string $content
     * @return bool Si se escribió entero
     */
    public static function replace(string $path, string $content): bool
    {
        $handle = self::openLocked($path);
        if ($handle === null) {
            return false;
        }
        $written = @ftruncate($handle, 0) && rewind($handle) && @fwrite($handle, $content) === strlen($content) && @fflush($handle);
        self::close($handle);
        return $written;
    }

    /**
     * Pasa lo que hay en el registro a otro archivo, nuevo, y lo vacía. Con su cerrojo ya tomado. De archivo abierto a archivo
     * abierto: rename() entre dos sistemas de archivos copia y cambia permisos por ruta, que otro puede cambiar entre medias.
     *
     * El registro sigue siendo el mismo archivo: quien espera el cerrojo escribe donde debe. Si el proceso muere entre copiar y
     * vaciar, quedan entradas repetidas. La copia se lleva a disco antes de vaciar, por si se cae la máquina.
     *
     * @param resource $handle El registro, de openLocked()
     * @param string $rotated
     * @return bool Si no, el registro queda como estaba y colocado al final
     */
    public static function rotate($handle, string $rotated): bool
    {
        $folder = dirname($rotated);
        $source = fstat($handle);
        clearstatcache();
        $before = @lstat($folder);
        if ($source === false || $before === false || !self::isFolder($before) || @lstat($rotated) !== false) {
            return false;
        }
        $copy = self::open($rotated);
        if ($copy === null) {
            return false;
        }
        $created = fstat($copy);
        clearstatcache();
        $after = @lstat($folder);
        $isNew = $created !== false && $created['size'] === 0 && $after !== false && self::isSame($after, $before);
        $copied = $isNew && rewind($handle) && @stream_copy_to_stream($handle, $copy) === $source['size'] && @fsync($copy);
        $whole = $copied ? fstat($copy) : false;
        $done = $whole !== false && $whole['size'] === $source['size'] && @ftruncate($handle, 0);
        if (!$done && $created !== false && $created['size'] === 0) {
            self::removeIfSame($rotated, $created);
        }
        self::close($copy);
        return fseek($handle, 0, \SEEK_END) === 0 && $done;
    }

    /**
     * Retira la copia a medias, si sigue siendo la que se creó.
     *
     * @param string $path
     * @param array<int|string,int> $created Su fstat()
     * @return void
     */
    private static function removeIfSame(string $path, array $created): void
    {
        clearstatcache(true, $path);
        $there = @lstat($path);
        if ($there !== false && self::isSame($there, $created)) {
            //RETORNO-IGNORADO: una copia que no se borra repite entradas; el registro las conserva todas.
            @unlink($path);
        }
    }

    /**
     * Borra de una carpeta, sin entrar en las de dentro, solo los archivos con un nombre de los nuestros. Si otro cambia la
     * carpeta por un enlace a mitad, el nombre exacto es lo que protege a lo demás.
     *
     * @param string $folder
     * @param string $form El nombre, como expresión regular sin delimitadores ni anclas
     * @param int $foreign Se le suma lo que hay y no es nuestro
     * @return int Los borrados
     */
    public static function clearFolder(string $folder, string $form, int &$foreign = 0): int
    {
        if (is_link($folder) || !is_dir($folder)) {
            return 0;
        }
        $removed = 0;
        foreach (array_diff(@scandir($folder) ?: [], self::FOLDER_FIXTURES) as $name) {
            $path = $folder . '/' . $name;
            if (preg_match('/^(?:' . $form . ')((?:\.[0-9a-f]{12}\.tmp)*)$/D', $name, $matched) !== 1) {
                $foreign++;
                continue;
            }
            //Un temporal reciente es de otro proceso que está escribiendo.
            $stat = @lstat($path);
            if (end($matched) !== '' && $stat !== false && $stat['mtime'] > time() - self::TEMPORARY_SECONDS) {
                continue;
            }
            $removed += @unlink($path) ? 1 : 0;
        }
        return $removed;
    }

    /**
     * Pone un archivo ya escrito en su sitio, si ahí no hay nada, y retira el temporal. link() no sigue enlaces y falla si ya hay
     * algo. Donde no se puede usar (desactivada en PHP, o un sistema de archivos que no la admite), rename(), que tampoco los sigue
     * pero pisaría lo que otro proceso acabara de crear ahí.
     *
     * @param string $temporary
     * @param string $path
     * @return bool Si lo puso esta llamada
     */
    public static function place(string $temporary, string $path): bool
    {
        $placed = function_exists('link') && @link($temporary, $path);
        if (!$placed && !is_link(dirname($path))) {
            clearstatcache(true, $path);
            $placed = @lstat($path) === false && @rename($temporary, $path);
        }
        //RETORNO-IGNORADO: tras rename() ya no está; si sobra, no estorba.
        @unlink($temporary);
        return $placed;
    }

    /**
     * Crea el archivo vacío con un nombre que nadie puede prever y lo pone en su sitio.
     *
     * @param string $path
     * @return bool false si no se puede crear; true si se creó o se adelantó otro
     */
    private static function create(string $path): bool
    {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temporary, 'xn');
        if ($handle === false) {
            return false;
        }
        self::close($handle);
        $placed = self::place($temporary, $path);
        clearstatcache(true, $path);
        return $placed || @lstat($path) !== false;
    }

    /**
     * @param array<int|string,int> $stat Lo que da lstat() o fstat()
     * @return bool
     */
    private static function isRegular(array $stat): bool
    {
        return ($stat['mode'] & 0170000) === 0100000;
    }

    /**
     * @param array<int|string,int> $stat Lo que da lstat() o fstat()
     * @return bool
     */
    private static function isFolder(array $stat): bool
    {
        return ($stat['mode'] & 0170000) === 0040000;
    }

    /**
     * @param array<int|string,int> $one
     * @param array<int|string,int> $other
     * @return bool
     */
    private static function isSame(array $one, array $other): bool
    {
        return $one['dev'] === $other['dev'] && $one['ino'] === $other['ino'];
    }

    /**
     * @param resource $handle
     * @return void
     */
    private static function close($handle): void
    {
        //RETORNO-IGNORADO: lo escrito ya se midió; al cerrar, el sistema suelta el cerrojo igual.
        fclose($handle);
    }
}
