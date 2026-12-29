<?php

/**
 * Repository.php
 */

namespace PiecesPHP\PublicSite;

/**
 * Repository - Lo que las órdenes del diseño le preguntan a git, siempre en lectura: sin tocar el índice, sin shell, sin
 * las variables GIT_* heredadas (dentro de un gancho mandarían sobre -C y se miraría otro repositorio) y sin salir a ningún
 * remoto (un clon parcial le pediría los objetos que le faltan).
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class Repository
{

    /**
     * Si esa carpeta es la raíz de un repositorio con el que se puede trabajar y que tiene algún commit.
     *
     * @param string $root
     * @return bool
     */
    public static function exists(string $root): bool
    {
        $top = self::run($root, ['rev-parse', '--show-toplevel']);
        return $top !== null && realpath(rtrim($top, "\n")) === realpath($root) && self::run($root, ['rev-parse', '--verify', '-q', 'HEAD']) !== null;
    }

    /**
     * El commit actual, corto.
     *
     * @param string $root
     * @return string|null null sin repositorio
     */
    public static function head(string $root): ?string
    {
        $head = self::run($root, ['rev-parse', '--short', 'HEAD']);
        return $head !== null ? trim($head) : null;
    }

    /**
     * De esas rutas (archivos o carpetas), los archivos que no están tal cual en el último commit: cambiados, borrados,
     * nuevos o ignorados por git.
     *
     * @param string $root
     * @param string[] $paths Relativas a la raíz
     * @return string[]|null Relativas a la raíz y en orden; null si git no contesta
     */
    public static function uncommitted(string $root, array $paths): ?array
    {
        if ($paths === []) {
            return [];
        }
        $output = self::run($root, ['status', '--porcelain=v1', '-z', '--no-renames', '--untracked-files=all', '--ignored=matching', '--', ...array_values($paths)]);
        if ($output === null) {
            return null;
        }
        $files = array_map(fn (string $entry): string => substr($entry, 3), array_filter(explode("\0", $output), fn (string $entry): bool => strlen($entry) > 3));
        sort($files, \SORT_STRING);
        return array_values(array_unique($files));
    }

    /**
     * Una orden de git en ese repositorio.
     *
     * @param string $root
     * @param string[] $arguments Cada ruta, literal: aquí no hay comodines
     * @return string|null Su salida; null si falla o si no hay git
     */
    public static function run(string $root, array $arguments): ?string
    {
        if (!is_dir($root)) {
            return null;
        }
        $command = ['git', '--no-optional-locks', '--literal-pathspecs', '-c', 'core.fsmonitor=false', '-c', 'core.quotePath=false', '-C', $root, ...array_values($arguments)];
        $environment = array_filter(getenv(), fn (string $name): bool => !str_starts_with($name, 'GIT_'), \ARRAY_FILTER_USE_KEY);
        //Manda también sobre la configuración de quien lo usa, que podría permitir un protocolo concreto.
        $environment['GIT_ALLOW_PROTOCOL'] = 'none';
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $environment);
        if (!is_resource($process)) {
            return null;
        }
        $output = stream_get_contents($pipes[1]);
        //RETORNO-IGNORADO: cerrar la lectura no cambia lo leído.
        fclose($pipes[1]);
        return proc_close($process) === 0 && is_string($output) ? $output : null;
    }
}
