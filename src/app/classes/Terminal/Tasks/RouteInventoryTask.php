<?php

/**
 * RouteInventoryTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * RouteInventoryTask.
 *
 * Vuelca el INVENTARIO DE RUTAS que el propio framework tiene registrado, en JSON.
 *
 * Existe para que el recorredor de rutas no trabaje sobre una lista escrita a mano: una
 * lista a mano envejece en silencio y deja de cubrir justo lo que se acaba de añadir. El
 * framework ya sabe cuáles son todas sus rutas —es lo que muestra la pantalla `configurations-system-routes`—
 * y esto lo expone sin necesidad de sesión ni de navegador.
 *
 * Es de SOLO LECTURA: no toca base de datos ni escribe nada fuera del archivo de salida.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class RouteInventoryTask extends TerminalTaskAbstract
{

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'route-inventory';

        $permissions = [
            UsersModel::TYPE_USER_ROOT,
        ];
        $this->description = new StringArray([
            "Vuelca en JSON el inventario de rutas registrado por el framework.\r\n",
            "\tSolo lectura. Lo consume el recorredor de rutas (bin/walk-routes).\r\n",
            "\tParámetros:\r\n",
            "\t  output=<ruta> archivo de salida. Por defecto: files/dev/route-inventory.json",
        ]);
        $this->route = "{$startRoute}/route-inventory[/]";
        $this->controller = self::class . '::main';
        $this->name = $name;
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray($permissions);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    /**
     * @param RequestRoute|null $requestRoute
     * @param ResponseRoute|null $responseRoute
     * @param array<mixed>|null $parameters
     * @return void
     * @throws \RuntimeException Si falla: bin/cli sale con código distinto de 0, y quien la llame dentro del proceso sigue vivo
     */
    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {
        $titleTask = 'Inventario de rutas';
        echoTerminal("\e[32m*** {$titleTask} ***\e[39m");

        $repoRoot = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
        $output = TerminalData::instance()->getArgument('output', $repoRoot . '/files/dev/route-inventory.json');
        $output = is_string($output) ? $output : $repoRoot . '/files/dev/route-inventory.json';

        $inventory = self::inventory();
        if ($inventory === null) {
            throw new \RuntimeException('El framework no devolvió ningún inventario de rutas.');
        }

        $json = json_encode($inventory, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        //En un clon files/dev no viaja: sin crearla, el inventario que pide bin/navegador no se podría escribir.
        $folder = dirname($output);
        if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new \RuntimeException("No se pudo crear {$folder}: el inventario de rutas no se escribió.");
        }
        if (@file_put_contents($output, $json . "\n") === false) {
            throw new \RuntimeException("No se pudo escribir {$output}: el inventario de rutas no se escribió.");
        }

        $withUrl = count(array_filter($inventory, fn (array $r) => $r['url'] !== ''));
        $withoutUrl = count($inventory) - $withUrl;

        echoTerminal("\e[94mINFO:\e[39m " . count($inventory) . " rutas registradas.");
        echoTerminal("\e[94mINFO:\e[39m {$withUrl} con URL resoluble sin dar parámetros.");
        echoTerminal("\e[94mINFO:\e[39m {$withoutUrl} sin URL: exigen un parámetro obligatorio o no resolvieron.");
        echoTerminal("\e[34mEscrito:\e[39m {$output}");
        echoTerminal("\e[32m*** {$titleTask}, tarea finalizada ***\e[39m");
    }

    /**
     * El inventario de rutas del registro vivo (get_routes()), ordenado por nombre: lo vuelca main() a
     * files/dev/route-inventory.json y lo lee bin/mcp (DevServer). Null si el framework no devolvió registro.
     *
     * @param bool $withUrls Si resuelve la dirección de las rutas sin parámetros obligatorios (en la terminal, sobre localhost)
     * @return array<int,array{name:string,method:string,pattern:string,requireLogin:bool,rolesAllowed:array<int,mixed>,parameters:array<int,mixed>,url:string}>|null
     */
    public static function inventory(bool $withUrls = true): ?array
    {
        $routes = get_routes();
        if (!is_array($routes)) {
            return null;
        }

        $inventory = [];

        foreach ($routes as $key => $route) {
            //EL NOMBRE ES LA CLAVE, no el campo `name`: una ruta con alias se guarda dos veces y
            //las dos llevan el `name` principal, así que el alias salía duplicado y su ruta faltaba.
            $name = is_string($key) && $key !== '' ? $key : ($route['name'] ?? null);
            if (!is_string($name) || $name === '') {
                continue;
            }

            $parametersOfRoute = (array) ($route['parameters'] ?? []);

            //Siempre, no por count($parametersOfRoute): un opcional (`[{params:.*}]`) cuenta ahí y no impide la URL.
            //En modo silencioso, si falta un obligatorio da null.
            $url = '';
            if ($withUrls) {
                $resolved = get_route($name, [], true);
                $url = is_string($resolved) ? $resolved : '';
            }

            $inventory[] = [
                'name' => $name,
                'method' => $route['method'] ?? 'GET',
                'pattern' => $route['route'] ?? '',
                'requireLogin' => (bool) ($route['require_login'] ?? false),
                'rolesAllowed' => array_values((array) ($route['roles_allowed'] ?? [])),
                'parameters' => array_values($parametersOfRoute),
                'url' => $url,
            ];
        }

        usort($inventory, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
        return $inventory;
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new RouteInventoryTask($startRoute, $namePrefix);
        return new Route(
            $instance->route,
            $instance->controller,
            $instance->name,
            $instance->method,
            $instance->requireLogin,
            null,
            $instance->rolesAllowed->getArrayCopy(),
            $instance->defaultParamsValues,
            $instance->middlewares
        );
    }

}
