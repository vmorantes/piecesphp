<?php

/**
 * ManualCaptures.php
 */

namespace Terminal;

use FastRoute\RouteParser\Std;
use Terminal\Seeding\SeedPlanner;

/**
 * Las recetas de las capturas del manual (src/app/manual/<origen>/captures.json), resueltas contra las rutas de ESTA
 * instalación: de qué dirección sale cada una, con qué usuario y qué hay que pulsar, ocultar o rellenar. Solo lee.
 *
 * Una receta del proyecto sustituye entera a la del framework con el mismo nombre.
 *
 * @package     Terminal
 */
class ManualCaptures
{
    const FILE_NAME = 'captures.json';
    const ORIGINS = ['framework', 'proyecto'];
    const USER_ROOT = 'root';
    /** La pantalla se captura sin haber entrado. */
    const USER_ANONYMOUS = 'anonymous';
    const FIELDS = ['route', 'user', 'from', 'click', 'hide', 'hideIfPresent', 'fill', 'fillIfPresent', 'missing', 'redirectsTo', 'maxHeight', 'needs'];

    /**
     * @param string|null $directory La carpeta con framework/ y proyecto/; sin ella, la del manual
     * @return array<string,array<string,mixed>> Nombre de la captura => receta, con su `origin`, por orden de nombre. Una mal escrita lleva solo
     *         `origin` y `malformed`, el motivo: no impide las demás, ni deja ver la del framework que quería sustituir
     * @throws \RuntimeException Si un archivo no es un JSON válido
     */
    public static function recipes(?string $directory = null): array
    {
        $directory ??= basepath('app/manual');
        $recipes = [];
        foreach (self::ORIGINS as $origin) {
            $file = "{$directory}/{$origin}/" . self::FILE_NAME;
            if (!is_file($file)) {
                continue;
            }
            $content = json_decode((string) file_get_contents($file), true);
            if (!is_array($content)) {
                throw new \RuntimeException("{$file} no es un JSON válido: " . json_last_error_msg());
            }
            foreach ($content as $name => $recipe) {
                $problem = self::problem((string) $name, $recipe);
                $recipes[(string) $name] = ($problem === null ? $recipe : ['malformed' => "receta mal escrita en {$origin}/" . self::FILE_NAME . ": {$problem}"]) + ['origin' => $origin];
            }
        }
        ksort($recipes);
        return $recipes;
    }

    /**
     * Qué tiene de malo una receta; null si nada.
     *
     * @param string $name
     * @param mixed $recipe
     * @return string|null
     */
    public static function problem(string $name, mixed $recipe): ?string
    {
        //El nombre acaba siendo el de un archivo: nada que salga de su carpeta.
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $name) !== 1) {
            return 'el nombre solo lleva minúsculas, cifras y guiones';
        }
        if (!is_array($recipe)) {
            return 'la receta no es un objeto';
        }
        $unknown = array_diff(array_keys($recipe), self::FIELDS);
        if ($unknown !== []) {
            return 'campos que no existen: ' . implode(', ', $unknown);
        }
        if (!self::isText($recipe['route'] ?? null)) {
            return 'falta `route`, el nombre de la ruta';
        }
        if (isset($recipe['missing'])) {
            return self::isText($recipe['missing']) ? null : '`missing` dice por qué no hay receta';
        }
        if (!self::isText($recipe['user'] ?? null) || preg_match('/^[a-z]+(?:-[a-z]+)*$/', $recipe['user']) !== 1) {
            return 'falta `user`: «' . self::USER_ROOT . '», «' . self::USER_ANONYMOUS . '» o un tipo, como «admin-general»';
        }
        if (isset($recipe['from']) && (!is_array($recipe['from']) || !self::isText($recipe['from']['route'] ?? null) || !self::isText($recipe['from']['link'] ?? null))) {
            return '`from` lleva `route` (la lista) y `link` (el selector del enlace)';
        }
        foreach (['click', 'hide', 'hideIfPresent'] as $field) {
            if (isset($recipe[$field]) && !self::isTextList($recipe[$field])) {
                return "`{$field}` es una lista de selectores";
            }
        }
        foreach (['fill', 'fillIfPresent'] as $field) {
            if (isset($recipe[$field]) && (!is_array($recipe[$field]) || array_is_list($recipe[$field]) || array_filter($recipe[$field], 'is_string') !== $recipe[$field])) {
                return "`{$field}` va de selector a texto";
            }
        }
        foreach (['redirectsTo', 'needs'] as $field) {
            if (isset($recipe[$field]) && !self::isText($recipe[$field])) {
                return "`{$field}` es un texto";
            }
        }
        if (isset($recipe['maxHeight']) && (!is_int($recipe['maxHeight']) || $recipe['maxHeight'] < 1)) {
            return '`maxHeight` es un entero positivo, en píxeles';
        }
        return null;
    }

    /**
     * @param mixed $value
     * @return bool
     */
    private static function isText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    /**
     * @param mixed $value
     * @return bool
     */
    private static function isTextList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, [self::class, 'isText']) === $value;
    }

    /**
     * Las recetas pedidas, con sus direcciones. `problem` dice por qué una no se puede hacer aquí; null si se puede.
     *
     * @param string[] $names Vacía: todas
     * @param string|null $directory Como en recipes()
     * @return array<int,array<string,mixed>>
     * @throws \RuntimeException Como recipes()
     */
    public static function resolve(array $names = [], ?string $directory = null): array
    {
        $recipes = self::recipes($directory);
        $resolved = [];
        foreach ($names !== [] ? array_values(array_unique($names)) : array_keys($recipes) as $name) {
            $name = (string) $name;
            $recipe = $recipes[$name] ?? null;
            if ($recipe === null) {
                $resolved[] = ['name' => $name, 'problem' => 'no tiene receta en src/app/manual/{framework,proyecto}/' . self::FILE_NAME];
                continue;
            }
            if (isset($recipe['malformed'])) {
                $resolved[] = ['name' => $name, 'origin' => $recipe['origin'], 'broken' => true, 'problem' => $recipe['malformed']];
                continue;
            }
            $item = ['name' => $name] + $recipe + ['problem' => null];
            if (isset($recipe['missing'])) {
                $item['problem'] = 'sin receta: ' . $recipe['missing'];
                $resolved[] = $item;
                continue;
            }
            $item['pattern'] = self::pattern($recipe['route']);
            $item['path'] = self::path($recipe['route']);
            $unknown = $item['pattern'] === null ? [$recipe['route']] : [];
            if (isset($recipe['from'])) {
                $item['from'] += ['path' => self::path($recipe['from']['route']), 'pattern' => self::pattern($recipe['from']['route'])];
                if ($item['from']['path'] === null) {
                    $unknown[] = $recipe['from']['route'];
                }
            } elseif ($item['path'] === null && $unknown === []) {
                $item['problem'] = "la ruta «{$recipe['route']}» pide un registro: le falta `from`, la lista de la que se llega";
            }
            if (isset($recipe['redirectsTo'])) {
                $item['arrival'] = self::pattern($recipe['redirectsTo']);
                if ($item['arrival'] === null) {
                    $unknown[] = $recipe['redirectsTo'];
                }
            }
            if ($unknown !== []) {
                $item['problem'] = 'esta instalación no tiene la ruta «' . implode('», «', $unknown) . '»: su módulo está apagado. Enciéndelo, o deja la captura que hay';
            }
            $resolved[] = $item;
        }
        return $resolved;
    }

    /**
     * La dirección de una ruta, relativa a la instalación; null si no existe o exige un parámetro.
     *
     * @param string $name
     * @return string|null
     */
    public static function path(string $name): ?string
    {
        $url = get_route($name, [], true);
        if (!is_string($url)) {
            return null;
        }
        $path = ltrim(mb_substr($url, mb_strlen(baseurl())), '/');
        return $path === '' ? './' : $path;
    }

    /**
     * La expresión que casa con las direcciones de una ruta, relativas a la instalación y sin barra final.
     *
     * @param string $name
     * @return string|null Null si la ruta no existe
     */
    public static function pattern(string $name): ?string
    {
        if (get_route_info($name) === null) {
            return null;
        }
        $variants = [];
        foreach ((new Std())->parse(get_router()->getRouteCollector()->getNamedRoute($name)->getPattern()) as $variant) {
            $expression = '';
            foreach ($variant as $part) {
                $expression .= is_string($part) ? preg_quote($part, '/') : '(?:' . $part[1] . ')';
            }
            $expression = preg_replace('/^(?:\\\\\/)+|(?:\\\\\/)+$/', '', $expression);
            $variants[(string) $expression] = true;
        }
        return '^(?:' . implode('|', array_keys($variants)) . ')$';
    }

    /**
     * Si hay datos de prueba sembrados: sin ellos, una lista vacía no tiene registro que abrir.
     *
     * @return bool
     */
    public static function isSeeded(): bool
    {
        return array_filter(SeedPlanner::seededIds(SeedPlanner::discover('all'))) !== [];
    }
}
