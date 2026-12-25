<?php

/**
 * TestRun.php
 */

namespace Terminal;

use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;

/**
 * TestRun - Las peticiones de las suites llevan el id de su corrida (ADR 0063 §1), y sus repositorios git de prueba no
 * escriben en el real (dropGitEnvironment() y createToyRepository()).
 *
 * Un error que escribe el servidor mientras atiende a una suite lleva así la marca de esa corrida y se poda al
 * terminar. Sustituyen a curl_init(), curl_setopt() y curl_setopt_array() en las suites: la cabecera se añade también
 * cuando la suite fija después su propio CURLOPT_HTTPHEADER, que de otro modo la borraría.
 *
 * **Lo que NO cubre**: una petición que no pase por aquí (file_get_contents con contexto, bin/navegador) sale sin
 * marca, y lo que escriba se queda en el registro como si fuera real.
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class TestRun
{

    /**
     * @param string|null $url
     * @return \CurlHandle
     * @throws \RuntimeException Si cURL no da un manejador: la suite no puede pedir nada
     */
    public static function curlInit(?string $url = null): \CurlHandle
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new \RuntimeException('curl_init() no dio un manejador');
        }
        self::curlSetopt($handle, CURLOPT_HTTPHEADER, []);
        return $handle;
    }

    /**
     * @param \CurlHandle $handle
     * @param int $option
     * @param mixed $value
     * @return bool
     */
    public static function curlSetopt(\CurlHandle $handle, int $option, mixed $value): bool
    {
        if ($option === CURLOPT_HTTPHEADER && is_array($value)) {
            $value = self::withHeader($value);
        }
        return curl_setopt($handle, $option, $value);
    }

    /**
     * @param \CurlHandle $handle
     * @param array<int,mixed> $options
     * @return bool
     */
    public static function curlSetoptArray(\CurlHandle $handle, array $options): bool
    {
        if (array_key_exists(CURLOPT_HTTPHEADER, $options) && is_array($options[CURLOPT_HTTPHEADER])) {
            $options[CURLOPT_HTTPHEADER] = self::withHeader($options[CURLOPT_HTTPHEADER]);
        }
        return curl_setopt_array($handle, $options);
    }

    /**
     * Las cabeceras con la del id de la corrida, si hay una.
     *
     * @param array<mixed> $headers
     * @return array<mixed>
     */
    public static function withHeader(array $headers): array
    {
        $run = getenv(GenericHandler::TEST_RUN_ENV);
        if (!is_string($run) || preg_match(GenericHandler::TEST_RUN_PATTERN, $run) !== 1) {
            return $headers;
        }
        $headers[] = GenericHandler::TEST_RUN_HEADER . ': ' . $run;
        return $headers;
    }

    /**
     * Quita del proceso toda variable GIT_*: la heredan los git que lanza una suite, y con GIT_DIR o GIT_INDEX_FILE (los pone
     * un gancho de git) escribirían en el repositorio real aunque lleven `-C <temporal>`. Se llama antes del primer git.
     *
     * @return string[] Los nombres quitados
     */
    public static function dropGitEnvironment(): array
    {
        $names = array_values(array_filter(array_map('strval', array_keys(getenv())), fn (string $name): bool => str_starts_with($name, 'GIT_')));
        foreach ($names as $name) {
            if (!putenv($name)) {
                throw new \RuntimeException("no se pudo quitar {$name} del entorno: la prueba se para sin escribir.");
            }
        }
        return $names;
    }

    /**
     * Crea un repositorio git de prueba en una carpeta que ya existe, y para la prueba si git no escribiría en ella.
     *
     * @param string $directory
     * @return void
     * @throws \RuntimeException Antes de crear nada, si git ya apunta a otro repositorio; o si, creado, no es el de la carpeta
     */
    public static function createToyRepository(string $directory): void
    {
        $output = [];
        $status = 0;
        //Con el techo en su padre, una carpeta sin .git no encuentra ninguno: si git da uno, se lo impone el entorno.
        //RETORNO-IGNORADO: aquí deciden el código de salida y la salida entera.
        exec('GIT_CEILING_DIRECTORIES=' . escapeshellarg(dirname((string) realpath($directory))) . ' git -C ' . escapeshellarg($directory) . ' rev-parse --absolute-git-dir 2>/dev/null', $output, $status);
        if (!is_dir($directory) || $status === 0) {
            throw new \RuntimeException("git no escribiría en {$directory}, sino en " . ($output[0] ?? 'otro sitio') . ': la prueba se para sin escribir.');
        }
        //RETORNO-IGNORADO: aquí deciden el código de salida y la salida entera.
        exec('git -C ' . escapeshellarg($directory) . ' init -q -b master 2>&1', $output, $status);
        if ($status !== 0) {
            throw new \RuntimeException("git init falló en {$directory}: " . implode(' ', $output));
        }
        self::assertToyRepository($directory);
    }

    /**
     * Para la prueba si el git de esa carpeta no es enteramente suyo: su raíz, su .git, su índice y sus objetos. La raíz sola
     * no basta: con GIT_DIR, `--show-toplevel` da la carpeta de `-C` mientras los commits van a otro repositorio.
     *
     * @param string $directory
     * @return void
     * @throws \RuntimeException
     */
    public static function assertToyRepository(string $directory): void
    {
        $real = (string) realpath($directory);
        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: aquí deciden el código de salida y la salida entera.
        exec('git -C ' . escapeshellarg($directory) . ' rev-parse --path-format=absolute --show-toplevel --git-dir --git-common-dir --git-path index --git-path objects 2>&1', $output, $status);
        if ($real === '' || $status !== 0 || $output !== [$real, "{$real}/.git", "{$real}/.git", "{$real}/.git/index", "{$real}/.git/objects"]) {
            throw new \RuntimeException("el git de {$directory} no es el suyo, sino: " . implode(', ', array_diff($output, [$real, "{$real}/.git"])) . '. La prueba se para sin escribir.');
        }
    }

    /**
     * Qué hacer si una suite cae porque la terminal no puede escribir donde escribe la web (H563, grupo G): un entorno mal
     * montado se ve en rojo, pero con la salida dicha. Vacío si el error es otro.
     *
     * @param \Throwable $e
     * @return string
     */
    public static function permissionHint(\Throwable $e): string
    {
        if (!str_contains($e->getMessage(), 'Permission denied')) {
            return '';
        }
        return ' · La terminal no puede escribir donde escribe la web: corre las suites con el mismo usuario que el servidor web, o'
            . ' deja las carpetas de app/config/writable-dirs.txt escribibles por los dos con el guion de permisos' . (InstallationCommands::permissionsNeedRoot() ? ', como root' : ', con la cuenta dueña del sitio y no como root') . ': ' . InstallationCommands::permissions() . '.';
    }
}
