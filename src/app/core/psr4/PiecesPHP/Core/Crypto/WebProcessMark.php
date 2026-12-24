<?php

/**
 * WebProcessMark.php
 */
namespace PiecesPHP\Core\Crypto;

use PiecesPHP\Core\Config;

/**
 * WebProcessMark - La marca con la que la web dice quién es y qué clave usa (ADR 0104 §5).
 *
 * Desde la terminal no se adivina quién sirve la web: lo dice ella, y `bin/cli app-key-status` lo compara. Lleva la huella
 * de la clave, nunca la clave. La escribe Config::note_web_process().
 *
 * @package     PiecesPHP\Core\Crypto
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class WebProcessMark
{
    /** La web la reescribe pasado este tiempo, aunque nada cambie. */
    const REFRESH_SECONDS = 86400;

    /**
     * Lo mismo si no ve llavero: puede que exista y no pueda entrar en su carpeta. Entonces no conoce su fecha, y sin esto
     * la marca de antes de crearlo duraría un día.
     */
    const REFRESH_WITHOUT_KEYRING_SECONDS = 60;

    /** La terminal no se fía de una más vieja. */
    const TRUST_SECONDS = 172800;

    const STALE_FUTURE = 'future';
    const STALE_BEFORE_KEYRING = 'before-keyring';
    const STALE_OLD = 'old';

    /** Más que esto no es una marca: no se lee entero lo que otro haya puesto ahí. */
    const MAX_BYTES = 4096;

    /**
     * Desde cuándo está el llavero como está; null si este proceso no lo ve o le falta alguna de las tres fechas: su mtime, su
     * ctime y la ctime de su carpeta. Un cambio de dueño o de permisos no toca la mtime, y es lo que deja a la web sin leerlo.
     * Límite: que cambien los grupos del usuario de la web no toca ninguna; ahí solo protege el plazo de la marca.
     *
     * @param string|null $keyringPath
     * @param int|null $forTesting La que se da por buena si el llavero se ve: solo para las suites, que no pueden fijar una ctime.
     * @return int|null
     */
    public static function keyringTime(?string $keyringPath, ?int $forTesting = null): ?int
    {
        if ($keyringPath === null) {
            return null;
        }
        clearstatcache(true, $keyringPath);
        clearstatcache(true, dirname($keyringPath));
        if (!is_file($keyringPath)) {
            return null;
        }
        $modified = @filemtime($keyringPath);
        $changed = @filectime($keyringPath);
        $folderChanged = @filectime(dirname($keyringPath));
        if ($modified === false || $changed === false || $folderChanged === false) {
            return null;
        }
        return $forTesting ?? max($modified, $changed, $folderChanged);
    }

    /**
     * Lo que este proceso sabe de sí mismo y de la clave, sin los nombres ni la fecha.
     *
     * @param AppKeyring $keyring El que está en uso
     * @param int|null $keyringTime keyringTime(): null, no ve llavero
     * @return array{uid:int|null,gid:int|null,keyringExists:bool,keyringReadable:bool,source:string,placeholder:bool,fingerprint:string}
     */
    public static function describe(AppKeyring $keyring, ?int $keyringTime): array
    {
        $exists = $keyringTime !== null;
        return [
            'uid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
            'gid' => function_exists('posix_getegid') ? posix_getegid() : null,
            'keyringExists' => $exists,
            'keyringReadable' => $exists && $keyring->source() === AppKeyring::SOURCE_KEYRING,
            'source' => $keyring->source(),
            'placeholder' => Config::app_key_is_placeholder($keyring->current()),
            'fingerprint' => $keyring->currentFingerprint(),
        ];
    }

    /**
     * Si hay que reescribirla: no hay, cambió algo, es anterior al llavero o venció. Los nombres no se comparan: buscarlos
     * en cada petición cuesta, y salen del uid y del gid.
     *
     * @param array<string,mixed>|null $mark La que hay (read())
     * @param array{uid:int|null,gid:int|null,keyringExists:bool,keyringReadable:bool,source:string,placeholder:bool,fingerprint:string} $current
     * @param int|null $keyringTime keyringTime()
     * @param int $now
     * @return bool
     */
    public static function needsWriting(?array $mark, array $current, ?int $keyringTime, int $now): bool
    {
        if ($mark === null) {
            return true;
        }
        foreach ($current as $name => $value) {
            if ($mark[$name] !== $value) {
                return true;
            }
        }
        $maximum = $current['keyringExists'] ? self::REFRESH_SECONDS : self::REFRESH_WITHOUT_KEYRING_SECONDS;
        return self::staleReason((int) $mark['time'], $keyringTime, $maximum, $now) !== null;
    }

    /**
     * Por qué una marca de esa fecha no vale; null si vale. La misma cuenta para quien la escribe y para quien la lee: con
     * dos, la web podría dar por buena una que la terminal rechaza.
     *
     * @param int $markTime
     * @param int|null $keyringTime
     * @param int $maximumAge
     * @param int $now
     * @return string|null STALE_*
     */
    public static function staleReason(int $markTime, ?int $keyringTime, int $maximumAge, int $now): ?string
    {
        if ($markTime > $now) {
            return self::STALE_FUTURE;
        }
        //Del mismo segundo no prueba nada: cuenta como anterior.
        if ($keyringTime !== null && $markTime <= $keyringTime) {
            return self::STALE_BEFORE_KEYRING;
        }
        return $now - $markTime > $maximumAge ? self::STALE_OLD : null;
    }

    /**
     * La marca, con cada campo comprobado; null si no hay o no se entiende. La carpeta la escribe la web, y esto se imprime
     * en una terminal: un nombre con otros caracteres (secuencias de control) queda en null.
     *
     * @phpstan-impure Lee el disco: dos llamadas pueden dar distinto.
     * @param string $path
     * @return array{uid:int|null,user:string|null,gid:int|null,group:string|null,keyringExists:bool,keyringReadable:bool,source:string,placeholder:bool,fingerprint:string,writtenAt:string,time:int}|null
     */
    public static function read(string $path): ?array
    {
        $content = is_file($path) ? @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1) : false;
        $data = is_string($content) && strlen($content) <= self::MAX_BYTES ? json_decode($content, true) : null;
        if (!is_array($data)) {
            return null;
        }
        $exists = $data['keyringExists'] ?? null;
        $readable = $data['keyringReadable'] ?? null;
        $source = $data['source'] ?? null;
        $placeholder = $data['placeholder'] ?? null;
        $fingerprint = $data['fingerprint'] ?? null;
        $writtenAt = $data['writtenAt'] ?? null;
        $time = is_string($writtenAt) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/D', $writtenAt) === 1 ? strtotime($writtenAt) : false;
        if (!is_bool($exists) || !is_bool($readable) || !is_bool($placeholder) || !is_string($writtenAt) || $time === false
            || !in_array($source, [AppKeyring::SOURCE_KEYRING, AppKeyring::SOURCE_CONFIG, AppKeyring::SOURCE_DEFAULT], true)
            || !is_string($fingerprint) || preg_match('/^[0-9a-f]{' . AppKeyring::FINGERPRINT_LENGTH . '}$/D', $fingerprint) !== 1) {
            return null;
        }
        return [
            'uid' => is_int($data['uid'] ?? null) ? $data['uid'] : null,
            'user' => self::printableName($data['user'] ?? null),
            'gid' => is_int($data['gid'] ?? null) ? $data['gid'] : null,
            'group' => self::printableName($data['group'] ?? null),
            'keyringExists' => $exists,
            'keyringReadable' => $readable,
            'source' => $source,
            'placeholder' => $placeholder,
            'fingerprint' => $fingerprint,
            'writtenAt' => $writtenAt,
            'time' => $time,
        ];
    }

    /**
     * @param mixed $value
     * @return string|null
     */
    private static function printableName(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[\w.@\\\\$-]{1,64}$/D', $value) === 1 ? $value : null;
    }

    /**
     * La escribe entera o no la toca (temporal y rename), con sus nombres y su fecha. Si no puede, no avisa: es un dato de
     * diagnóstico, y app-key-status dice que falta.
     *
     * @param string $path
     * @param array{uid:int|null,gid:int|null,keyringExists:bool,keyringReadable:bool,source:string,placeholder:bool,fingerprint:string} $current
     * @param int $now
     * @return bool
     */
    public static function write(string $path, array $current, int $now): bool
    {
        if (!is_writable(dirname($path))) {
            return false;
        }
        $user = $current['uid'] !== null && function_exists('posix_getpwuid') ? posix_getpwuid($current['uid']) : false;
        $group = $current['gid'] !== null && function_exists('posix_getgrgid') ? posix_getgrgid($current['gid']) : false;
        $encoded = json_encode([
            'uid' => $current['uid'],
            'user' => $user !== false ? $user['name'] : null,
            'gid' => $current['gid'],
            'group' => $group !== false ? $group['name'] : null,
            'keyringExists' => $current['keyringExists'],
            'keyringReadable' => $current['keyringReadable'],
            'source' => $current['source'],
            'placeholder' => $current['placeholder'],
            'fingerprint' => $current['fingerprint'],
            'writtenAt' => date('c', $now),
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($encoded)) {
            return false;
        }
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        //umask 0002, como el resto de app/cache: con otra más cerrada, la terminal no la podría leer.
        $previousUmask = umask(0002);
        try {
            if (@file_put_contents($temporary, $encoded . "\n") !== false && @rename($temporary, $path)) {
                return true;
            }
            if (is_file($temporary)) {
                //RETORNO-IGNORADO: el temporal no lo lee nadie; el fallo ya lo dice el false.
                @unlink($temporary);
            }
            return false;
        } finally {
            umask($previousUmask);
        }
    }
}
