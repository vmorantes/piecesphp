<?php

/**
 * InvalidIdentityUsersTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\InvalidIdentityUsersAlert;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * InvalidIdentityUsersTask - Cuántos usuarios tienen un nombre de usuario o un correo que hoy no se admitiría.
 *
 * La misma cifra que el aviso de root en el panel (InvalidIdentityUsersAlert), para un proyecto que no entra al panel
 * como root. Solo lee.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class InvalidIdentityUsersTask extends TerminalTaskAbstract
{

    /**
     * Cuántos pares se listan como mucho: una tabla heredada con un correo de relleno daría millones.
     */
    const PAIRS_LIMIT = 100;

    /**
     * @param string $startRoute
     * @param string|null $namePrefix
     */
    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $this->description = new StringArray([
            "Cuántos usuarios tienen un nombre de usuario o un correo que hoy no se admitiría, y cuántas coincidencias de nombre de usuario o correo hay entre cuentas (las cifras de los avisos de root). Solo lee.\r\n",
            "\tParámetros:\r\n",
            "\t  list=yes   además, el id y el nombre de usuario de cada uno, y los primeros 100 pares de ids que comparten un nombre o un correo\r\n",
        ]);
        $this->route = "{$startRoute}/invalid-identity-users[/]";
        $this->controller = self::class . '::main';
        $this->name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'invalid-identity-users';
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray([UsersModel::TYPE_USER_ROOT]);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    /**
     * @param RequestRoute|null $requestRoute
     * @param ResponseRoute|null $responseRoute
     * @param array|null $parameters
     * @return void
     */
    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {
        $invalid = InvalidIdentityUsersAlert::invalidUsers();
        $collisions = InvalidIdentityUsersAlert::collisionCount(true);
        echoTerminal('Usuarios con nombre de usuario o correo no válidos: ' . count($invalid) . '.');
        echoTerminal('Coincidencias de nombre de usuario o correo entre cuentas: ' . $collisions . '.');
        if (TerminalData::instance()->getArgument('list', '') !== 'yes') {
            return;
        }
        foreach ($invalid as $id => $username) {
            echoTerminal(self::line($id, $username));
        }
        //Uno de más para saber si hubo recorte.
        $pairs = InvalidIdentityUsersAlert::collisionPairs(self::PAIRS_LIMIT + 1);
        foreach (array_slice($pairs, 0, self::PAIRS_LIMIT) as [$first, $second]) {
            echoTerminal("  par {$first} {$second}");
        }
        if (count($pairs) > self::PAIRS_LIMIT) {
            echoTerminal('  (solo los primeros ' . self::PAIRS_LIMIT . ' pares)');
        }
    }

    /**
     * Una línea de list=yes: el id y el nombre en JSON con todo lo no ASCII escapado (C0, C1 y bidi no llegan crudos a la terminal).
     *
     * @param int $id
     * @param string $username
     * @return string
     */
    public static function line(int $id, string $username): string
    {
        return "  {$id} " . (string) json_encode($username, \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param string $startRoute
     * @param string|null $namePrefix
     * @return Route
     */
    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new InvalidIdentityUsersTask($startRoute, $namePrefix);
        $route = new Route(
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
        return $route;
    }

}
