<?php

/**
 * CleanCacheTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\RequestRouteFactory;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * CleanCacheTask.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 * @see https://misc.flogisoft.com/bash/tip_colors_and_formatting Colores para texto de terminal
 */
class CleanCacheTask extends TerminalTaskAbstract
{

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        //Procesar entrada
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'clean-cache';

        //Permisos
        $permissions = [
            UsersModel::TYPE_USER_ROOT,
        ];
        //Establecer propiedades
        $this->description = new StringArray([
            "Fuerza la limpieza de caché de estáticos mediante la renovación del token.\r\n",
            "\tParámetros:\r\n",
            "\t  N/A\r\n",
        ]);
        $this->route = "{$startRoute}/clean-cache[/]";
        $this->controller = self::class . '::main';
        $this->name = $name;
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray($permissions);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {

        //Mensaje de respuesta
        $titleTask = "Limpiando caché";
        $message = [
            "\e[32m*** {$titleTask} ***\e[39m",
        ];

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            $controllerConfig = new SettingsController();
            $response = $controllerConfig->recreateStaticCacheStamp(RequestRouteFactory::createFromGlobals(), new ResponseRoute(), [], true);
            $responseJSON = json_decode($response->getLastWriteBodyData(), true);
            //El mensaje de la pantalla habla a quien la usa; el terminal conserva el suyo. Un error sí se dice tal cual.
            $responseMessage = ($responseJSON['success'] ?? false) === true ? 'Memoria caché restaurada' : $responseJSON['message'];

            $message[] = "\e[34m{$responseMessage}\e[39m";

            if (($responseJSON['success'] ?? false) === true && !($responseJSON['values']['staticsStampRenewed'] ?? true)) {
                $stampFile = (string) ($responseJSON['values']['staticsStampFile'] ?? '');
                $message[] = "\e[33mEl sello de los estáticos ({$stampFile}) no se pudo reescribir: su carpeta no admite escritura para este usuario; lo demás se limpió\e[39m";
            }

            if ($responseJSON['values']['serverDelegatedSymLinksRemoved'] ?? false) {
                $message[] = "\e[34mCaché de enlaces simbólicos eliminada\e[39m";
            }
            $failedLinks = (int) ($responseJSON['values']['serverDelegatedSymLinksFailed'] ?? 0);
            if ($failedLinks > 0) {
                $message[] = "\e[33m{$failedLinks} enlace(s) de statics/server-delegated sin permiso para borrarse: siguen ahí\e[39m";
            }

            $sweptThumbnails = (int) ($responseJSON['values']['geoThumbnailsSwept'] ?? 0);
            if ($sweptThumbnails > 0) {
                $message[] = "\e[34m{$sweptThumbnails} miniatura(s) del geovisor de puntos que ya no se ven, borradas\e[39m";
            }
            if ($responseJSON['values']['webpCachePurged'] ?? false) {
                $message[] = "\e[34mCaché de conversiones a WebP purgada\e[39m";
            }

        } catch (\Exception $e) {
            $message[] = "\e[31mHa ocurrido un error: {$e->getMessage()}\e[39m";
            log_exception($e);
        }

        $message[] = "\e[32m*** {$titleTask}, tarea finalizada ***\e[39m";
        if (count($message) > 1) {
            echoTerminal(implode("\r\n", $message));
        }
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new CleanCacheTask($startRoute, $namePrefix);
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
