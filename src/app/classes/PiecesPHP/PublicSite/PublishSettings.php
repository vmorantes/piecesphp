<?php

/**
 * PublishSettings.php
 */

namespace PiecesPHP\PublicSite;

/**
 * PublishSettings - Lee y valida $config['public_site_publish'] (ADR 0110).
 *
 * Un valor que no vale se cambia por el de fábrica y se anota una vez. Dos carpetas que se pisan, o que caen donde está el
 * sitio, no tienen arreglo de fábrica: foldersProblem() lo dice y no se publica nada.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublishSettings
{

    const CONFIG_KEY = 'public_site_publish';

    const DEFAULT_INBOX = 'tmp/public-site-inbox';
    const DEFAULT_STATE = 'app/public-site-state';

    const DEFAULT_LIMITS = ['max_files' => 5000, 'max_bytes' => 314572800, 'max_upload' => 104857600, 'pending' => 10];

    /**
     * La configuración con la que se trabaja en lugar de la real; null, la real. Solo para las suites.
     *
     * @var mixed
     */
    private static $configForTesting = null;

    /**
     * Recibe los avisos en lugar del registro de errores. Solo para las suites.
     *
     * @var (\Closure(string): void)|null
     */
    private static ?\Closure $noticeForTesting = null;

    /**
     * @param mixed $config
     * @return void
     */
    public static function configForTesting(mixed $config): void
    {
        self::$configForTesting = $config;
    }

    /**
     * @param (callable(string): void)|null $notice
     * @return void
     */
    public static function noticeForTesting(?callable $notice): void
    {
        self::$noticeForTesting = $notice !== null ? \Closure::fromCallable($notice) : null;
    }

    /**
     * Solo true enciende.
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        $enabled = self::config()['enabled'] ?? false;
        if (!is_bool($enabled)) {
            self::noticeDefault('enabled', 'false');
        }
        return $enabled === true;
    }

    /**
     * @return array{max_files:int,max_bytes:int,max_upload:int,pending:int}
     */
    public static function limits(): array
    {
        $config = self::config();
        $limits = [];
        foreach (self::DEFAULT_LIMITS as $name => $default) {
            $value = $config[$name] ?? $default;
            if (!is_int($value) || $value < 1) {
                self::noticeDefault($name, (string) $default);
                $value = $default;
            }
            $limits[$name] = $value;
        }
        return ['max_files' => $limits['max_files'], 'max_bytes' => $limits['max_bytes'], 'max_upload' => $limits['max_upload'], 'pending' => $limits['pending']];
    }

    /**
     * @return string Absoluta, sin barra final
     */
    public static function inboxDirectory(): string
    {
        return self::directory('inbox', self::DEFAULT_INBOX);
    }

    /**
     * @return string Absoluta, sin barra final
     */
    public static function stateDirectory(): string
    {
        return self::directory('state', self::DEFAULT_STATE);
    }

    /** Los nombres de carpeta que publica casi cualquier servidor. */
    const SERVED_NAMES = ['public_html', 'public_shtml', 'httpdocs', 'httpsdocs', 'htdocs', 'html'];

    /**
     * La carpeta del diseñador tal como está configurada; '' si no hay entrada por SFTP.
     *
     * @return string
     */
    public static function sftpDirectory(): string
    {
        $value = self::config()['sftp'] ?? '';
        if (!is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            self::noticeDefault('sftp', 'ninguna');
            return '';
        }
        return $value === '' ? '' : (rtrim((string) preg_replace('#/+#', '/', $value), '/') ?: '/');
    }

    /**
     * Por qué la carpeta del diseñador no vale; null si vale o si no hay. Quien escribe en una carpeta que sirve la web puede
     * ejecutar lo que suba, con un .htaccess suyo: por eso va fuera, y ya creada. Solo lo sabe la terminal: la web puede no
     * llegar a ella. Límite: aquí no se conoce la raíz que sirve la web (el panel sí la compara).
     *
     * @return PublishNotice|null
     */
    public static function sftpProblem(): ?PublishNotice
    {
        $directory = self::sftpDirectory();
        if ($directory === '') {
            return null;
        }
        $real = str_starts_with($directory, '/') ? @realpath($directory) : false;
        return match (true) {
            !str_starts_with($directory, '/') => PublishNotice::make('sftp-relative', $directory),
            $real === false || !is_dir($real) => PublishNotice::make('sftp-missing', $directory),
            //Quien escriba en la que la contiene la cambiaría por otra del dueño, y sus .zip se copiarían y se borrarían.
            $real !== $directory => PublishNotice::make('sftp-link', $directory, $real),
            self::overlap($directory, rtrim(basepath(''), '/')) => PublishNotice::make('sftp-inside', $directory),
            self::overlap($directory, self::inboxDirectory()) || self::overlap($directory, self::stateDirectory()) => PublishNotice::make('sftp-crossed', $directory),
            array_intersect(array_map('strtolower', [...explode('/', $directory), ...explode('/', $real)]), self::SERVED_NAMES) !== [] => PublishNotice::make('sftp-served', $directory),
            default => null,
        };
    }

    /**
     * Por qué las dos carpetas configuradas no valen; null si valen. Se compara también lo que hay detrás de los enlaces.
     *
     * @return PublishNotice|null
     */
    public static function foldersProblem(): ?PublishNotice
    {
        $inbox = self::inboxDirectory();
        $state = self::stateDirectory();
        $problem = null;
        if (self::overlap($inbox, $state)) {
            $problem = PublishNotice::make('folders-overlap');
        }
        foreach (['inbox' => $inbox, 'state' => $state] as $name => $directory) {
            //La de estado cierra sus permisos y la vigilada se vacía: ninguna puede contener el sitio ni estar en él.
            if (self::overlap($directory, basepath('app/view')) || self::overlap($directory, basepath('statics'))) {
                $problem = PublishNotice::make('folders-on-site', $name);
            }
        }
        if ($problem !== null) {
            self::notice($problem->spanish());
        }
        return $problem;
    }

    /** Quién más puede escribir en una carpeta: nadie, otro grupo o cualquiera. */
    const WRITERS_NONE = '';
    const WRITERS_GROUP = 'group';
    const WRITERS_ANY = 'any';

    /**
     * Quién, además del dueño y del grupo de este proceso, puede escribir en una carpeta de la publicación o en la que la contiene:
     * quien escribe en la contenedora la cambia entera por otra. La marca de /tmp (1777) no la salva.
     *
     * @param string $directory
     * @param int|null $allowedGroup Un grupo que también vale: la tarea no corre con el de la web, y la bandeja es de los dos
     * @return string Una de WRITERS_*; si no se puede mirar, WRITERS_ANY
     */
    public static function otherWriters(string $directory, ?int $allowedGroup = null): string
    {
        $stat = @lstat((string) @realpath($directory));
        if ($stat === false || ($stat['mode'] & 0002) !== 0) {
            return self::WRITERS_ANY;
        }
        $isOtherGroup = function_exists('posix_getegid') && $stat['gid'] !== posix_getegid() && $stat['gid'] !== $allowedGroup;
        return ($stat['mode'] & 0020) !== 0 && $isOtherGroup ? self::WRITERS_GROUP : self::WRITERS_NONE;
    }

    /**
     * Anota algo una sola vez en el registro de errores, aunque se repita en cada pasada.
     *
     * @param string $message
     * @return void
     */
    public static function notice(string $message): void
    {
        if (self::$noticeForTesting !== null) {
            self::$noticeForTesting->__invoke($message);
            return;
        }
        PublicSite::logUnique(new \RuntimeException($message));
    }

    /**
     * @return array<mixed>
     */
    private static function config(): array
    {
        $config = self::$configForTesting ?? get_config(self::CONFIG_KEY);
        return is_array($config) ? $config : [];
    }

    /**
     * @param string $name
     * @param string $default
     * @return void
     */
    private static function noticeDefault(string $name, string $default): void
    {
        self::notice("\$config['" . self::CONFIG_KEY . "']['{$name}'] no vale: se usa el de fábrica, {$default}.");
    }

    /**
     * @param string $name
     * @param string $default
     * @return string
     */
    private static function directory(string $name, string $default): string
    {
        $value = self::config()[$name] ?? $default;
        if (!is_string($value) || trim($value, '/ ') === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || array_intersect(explode('/', $value), ['.', '..']) !== []) {
            self::noticeDefault($name, $default);
            $value = $default;
        }
        $value = rtrim((string) preg_replace('#/+#', '/', $value), '/');
        return str_starts_with($value, '/') ? $value : rtrim(basepath(''), '/') . "/{$value}";
    }

    /**
     * @param string $first
     * @param string $second
     * @return bool Si son la misma o una contiene a la otra
     */
    private static function overlap(string $first, string $second): bool
    {
        foreach ([[$first, $second], [self::resolved($first), self::resolved($second)]] as [$one, $other]) {
            if (str_starts_with("{$one}/", "{$other}/") || str_starts_with("{$other}/", "{$one}/")) {
                return true;
            }
        }
        return false;
    }

    /**
     * La ruta sin enlaces, también si aún no existe.
     *
     * @param string $path
     * @return string
     */
    private static function resolved(string $path): string
    {
        $rest = '';
        for ($current = rtrim($path, '/'); $current !== dirname($current); $current = dirname($current)) {
            $real = @realpath($current);
            if ($real !== false) {
                return rtrim($real, '/') . $rest;
            }
            $rest = '/' . basename($current) . $rest;
        }
        return rtrim($path, '/');
    }
}
