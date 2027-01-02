<?php

/**
 * ServerPaths.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Config;

/**
 * ServerPaths - Quita las rutas del servidor de lo que se enseña fuera de la terminal: el único sitio que lo hace para el
 * historial y los resultados de la publicación del diseño. Lo de dentro de la aplicación queda relativo a ella.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ServerPaths
{

    /** Un temporal de PackageReader, con su content/, y la carpeta de trabajo de un elemento: lo que sigue es la ruta en el paquete. */
    const WORK_PATTERN = '#^/?(?:[^\s«»"\']*/)?(?:pcs-package-[0-9a-f]{24}(?:/content)?|\d{14}-[0-9a-f]{6})(?:/|$)#';

    /** Hasta dónde llega una ruta suelta dentro de un texto. */
    const REST = '[^\s«»"\'`,;()<>]*';

    /**
     * Ruta => lo que se pone en su lugar, de la más larga a la más corta.
     *
     * @var array<string,string>
     */
    private $names = [];

    /**
     * El principio de esas rutas (dos carpetas): lo que quede ahí debajo también es del servidor.
     *
     * @var string[]
     */
    private $ancestors = [];

    /**
     * @param array<string,string> $directories Carpeta absoluta => cómo se llama en un texto
     */
    public function __construct(array $directories)
    {
        $base = rtrim(basepath(''), '/');
        $directories += [
            $base => 'la carpeta de la aplicación',
            rtrim(Config::app_path(), '/') => 'la carpeta de la aplicación',
            dirname($base) => 'la carpeta del proyecto',
            sys_get_temp_dir() => 'la carpeta temporal',
        ];
        foreach ($directories as $directory => $name) {
            $directory = rtrim((string) $directory, '/');
            if ($directory === '') {
                continue;
            }
            foreach ([$directory, (string) @realpath($directory)] as $path) {
                //Un problema pasa por printable() al hacerse, así que la ruta puede llegar sin sus caracteres de control.
                foreach ([$path, MarkRules::printable($path)] as $variant) {
                    if ($variant !== '' && $variant !== '/') {
                        $this->names[$variant] ??= $name;
                    }
                }
            }
        }
        uksort($this->names, fn (string $one, string $other): int => strlen($other) <=> strlen($one));
        foreach (array_keys($this->names) as $path) {
            $this->ancestors[] = implode('/', array_slice(explode('/', $path), 0, 3));
        }
        $this->ancestors = array_values(array_unique($this->ancestors));
    }

    /**
     * @param string $text
     * @return string
     */
    public function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        foreach ($this->names as $path => $name) {
            if (!str_contains($text, $path)) {
                continue;
            }
            $quoted = preg_quote($path, '#');
            //Lo que sigue a la ruta tiene que ser su final: /srv/sitio no es /srv/sitio2.
            $text = (string) preg_replace_callback("#(?<![\\w.-]){$quoted}(?:(/)(" . self::REST . ')|(?![\w-]))#u', function (array $match) use ($name): string {
                $rest = $match[2] ?? '';
                if ($rest === '') {
                    return $name;
                }
                $inside = (string) preg_replace(self::WORK_PATTERN, '', $rest);
                return $inside !== '' ? $inside : $name;
            }, $text);
        }
        foreach ($this->ancestors as $ancestor) {
            $text = (string) preg_replace('#(?<![\w./-])' . preg_quote($ancestor, '#') . '(?:/' . self::REST . '|(?![\w-]))#u', 'una carpeta del servidor', $text);
        }
        return $text;
    }

    /**
     * @param array{level:string,file:string,line:int,message:string,fix:string} $problem
     * @return array{level:string,file:string,line:int,message:string,fix:string}
     */
    public function cleanProblem(array $problem): array
    {
        foreach (['file', 'message', 'fix'] as $field) {
            $problem[$field] = $this->clean($problem[$field]);
        }
        return $problem;
    }
}
