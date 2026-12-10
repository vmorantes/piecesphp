<?php

/**
 * McpRoutes.php
 */

namespace PiecesPHP\Mcp;

use EventsLog\LogsRoutes;
use EventsLog\Mappers\LogsMapper;
use PiecesPHP\AdminPanel\PanelSearchSource;
use PiecesPHP\AI\AICapability;
use PiecesPHP\AI\AICapabilityRegistry;
use PiecesPHP\Core\ConfigHelpers\ConfigOptions;
use PiecesPHP\Core\Mcp\McpRouteDispatcher;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Statics\ServerStatics;
use PiecesPHP\Mcp\Controllers\McpApiKeysAdminController;
use PiecesPHP\Mcp\Controllers\McpApiKeysMineController;
use PiecesPHP\Mcp\Controllers\McpController;
use PiecesPHP\Mcp\Controllers\McpExternalController;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * McpRoutes - El servidor MCP del panel (ADR 0075): su ruta y las herramientas del propio panel. Las de cada módulo las
 * registra ese módulo en su Routes, con McpToolRegistry::register(). Y la entrada de los programas externos (ADR 0097,
 * etapa E1), en la zona pública.
 *
 * @package     PiecesPHP\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpRoutes
{
    const ENABLE = MCP_MODULE;

    /**
     * La herramienta que busca en el panel: lo mismo que el buscador de la barra (Ctrl K).
     */
    const TOOL_PANEL_FIND = 'panel_find';

    /**
     * La cuota por omisión del asistente: tokens al mes. Lo que guarde quien administra en Configuración › IA manda.
     */
    const ASSISTANT_DEFAULT_QUOTA = 200000;

    /**
     * @param RouteGroup $groupAdministration
     * @param RouteGroup|null $groupPublic La zona pública, para la entrada externa (`POST mcp/`); sin ella no se registra
     * @return RouteGroup
     */
    public static function routes(RouteGroup $groupAdministration, ?RouteGroup $groupPublic = null)
    {
        //La política de las claves de API (P470); fuera del if, como las demás: la fila existe aunque el módulo esté apagado.
        ConfigOptions::declare(McpApiKeysPolicy::CONFIG_NAME, McpApiKeysPolicy::class, ConfigOptions::SHAPE_JSON);
        if (self::ENABLE) {
            McpLang::injectLang();
            $groupAdministration = McpController::routes($groupAdministration);
            $groupAdministration = McpApiKeysAdminController::routes($groupAdministration);
            $groupAdministration = McpApiKeysMineController::routes($groupAdministration);
            //Sin ProjectStart::publicData() a propósito: es una API con clave, como la de las tareas, no el sitio público.
            if ($groupPublic !== null) {
                McpExternalController::routes($groupPublic);
            }
            self::staticResolver($groupAdministration);
            self::registerLogMessages();
            //Cada escritura de un programa externo queda referida a su clave: así se lee la actividad de cada una.
            McpRouteDispatcher::useApiKeyReference(McpApiKeys::TABLE);
            if (McpToolRegistry::get(self::TOOL_PANEL_FIND) === null) {
                McpToolRegistry::register(self::panelFindTool());
            }
            //El asistente, en el centro de mando de la IA (ADR 0074): apagado hasta que alguien lo encienda en Configuración › IA,
            //y con cuota: sin ella, una pregunta podría gastar sin límite.
            if (AICapabilityRegistry::get(Assistant::CAPABILITY) === null) {
                AICapabilityRegistry::register(new AICapability(Assistant::CAPABILITY, fn(): string => __(McpLang::LANG_GROUP, 'Asistente del panel'), AICapability::PROVIDER_CHAT, false, [], self::ASSISTANT_DEFAULT_QUOTA, AICapability::PERIOD_MONTHLY, null, true));
            }
        }
        return $groupAdministration;
    }

    /**
     * Declara en el registro de eventos los tipos de las acciones confirmadas del asistente (Assistant::LOG_*). Con el
     * módulo de eventos apagado no declara nada; uno ya declarado no se vuelve a declarar (registerMessage() lanzaría).
     *
     * @return void
     */
    public static function registerLogMessages(): void
    {
        if (!LogsRoutes::enabled()) {
            return;
        }
        $messages = [
            Assistant::LOG_WRITE_DONE => 'El asistente del panel ejecutó «%tool%», confirmado por %username%. Argumentos: %arguments%',
            Assistant::LOG_WRITE_FAILED => 'El asistente del panel no pudo ejecutar «%tool%», confirmado por %username%. Argumentos: %arguments%',
            Assistant::LOG_CONFIRMATION_REJECTED => 'El asistente del panel rechazó sin ejecutar una confirmación de %username% para «%tool%». Argumentos: %arguments%',
            Assistant::LOG_WRITE_DECLINED => '%username% no confirmó «%tool%» en el asistente del panel. Argumentos: %arguments%',
        ];
        foreach ($messages as $code => $text) {
            if (!array_key_exists($code, LogsMapper::messages())) {
                LogsMapper::registerMessage($code, $text);
            }
        }
        //Los del resultado de una puerta (ADR 0097), que anota el despachador.
        McpRouteDispatcher::registerLogMessages();
        //Los de las claves de API de la entrada externa.
        McpApiKeys::registerLogMessages();
    }

    /**
     * @return McpTool
     */
    public static function panelFindTool(): McpTool
    {
        return new McpTool(
            self::TOOL_PANEL_FIND,
            __(McpLang::LANG_GROUP, 'Buscar en el panel'),
            __(McpLang::LANG_GROUP, 'Busca pantallas del panel de administración y capítulos del manual de uso por su nombre o su sección, igual que el buscador de la barra (Ctrl K). Úsala cuando haya que decir dónde se hace algo, cómo se usa una pantalla o dar el enlace a una pantalla o al manual. Busca con palabras clave, no con frases. Devuelve, para cada coincidencia, el título, la sección (módulos, configuración, cuenta o manual) y la dirección completa. Solo incluye lo que el usuario que pregunta puede ver.'),
            [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => __(McpLang::LANG_GROUP, 'Palabras clave que buscar en el título o la sección; no distingue mayúsculas ni tildes.')],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20, 'description' => __(McpLang::LANG_GROUP, 'Cuántas coincidencias como mucho; por omisión, 20.')],
                ],
                'required' => ['query'],
                'additionalProperties' => false,
            ],
            'admin',
            function (UserDataPackage $user, array $arguments): array {
                $results = array_map(fn(array $entry): array => [
                    'title' => $entry['title'],
                    'category' => $entry['category'],
                    'url' => preg_match('#^[a-z][a-z0-9+.-]*://#i', $entry['url']) === 1 ? $entry['url'] : baseurl(ltrim($entry['url'], '/')),
                ], PanelSearchSource::find($user, (string) $arguments['query'], (int) ($arguments['limit'] ?? 20)));
                return ['total' => count($results), 'results' => $results];
            }
        );
    }

    /**
     * @param string $segment
     * @return string
     */
    public static function staticRoute(string $segment = '')
    {
        return get_router()->getContainer()->get('staticRouteModulesResolver')(self::class, $segment, __DIR__ . '/Statics', self::ENABLE);
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    protected static function staticResolver(RouteGroup $group)
    {
        $callableHandler = function (Request $request, Response $response, array $args) {
            $server = new ServerStatics();
            return $server->serve($request, $response, $args, __DIR__ . '/Statics');
        };
        $group->register([
            new Route('mcp/statics/[{params:.*}]', $callableHandler, self::class),
        ]);
        return $group;
    }
}
