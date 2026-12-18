<?php

/**
 * PanelServer.php
 */

namespace PiecesPHP\Core\Mcp;

use PiecesPHP\Core\Roles;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * PanelServer - El servidor MCP de la instalación (ADR 0075, punto 2): habla con la sesión y los permisos de quien
 * pregunta. Lo sirve la ruta 'mcp-panel-server'; handle() no lee la petición, recibe el mensaje ya decodificado.
 *
 * tools/list da solo las herramientas del registro que el usuario puede usar, y tools/call lo vuelve a comprobar. Una
 * herramienta sin permiso, o de otro público, responde EXACTAMENTE igual que una que no existe: así no se revela qué hay.
 *
 * Una herramienta que escribe nunca se ejecuta por tools/call: responde que necesita la confirmación de la persona, y
 * solo executeConfirmed(), que llama la ruta de confirmación del asistente, la ejecuta (ADR 0083). Una puerta
 * (McpTool::forRoute(), ADR 0097) se ejecuta por McpRouteDispatcher, que lee el resultado de su acción.
 *
 * @package     PiecesPHP\Core\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PanelServer
{
    const SERVER_NAME = 'piecesphp-panel';

    /**
     * El público de este servidor: ve y llama solo las herramientas que lo sirven.
     */
    const AUDIENCE = McpTool::AUDIENCE_ASSISTANT;

    /**
     * La marca del resultado de una herramienta que escribe pedida por tools/call: no se ejecutó.
     */
    const CONFIRMATION_REQUIRED = 'confirmationRequired';

    /**
     * Quien puede llamar executeConfirmed(): la confirmación del asistente, que consume el testigo de un solo uso (H8).
     * Por su nombre: el núcleo no carga el módulo del asistente para comprobarlo.
     */
    const CONFIRMING_CLASS = 'PiecesPHP\\Mcp\\Assistant';
    const CONFIRMING_METHOD = 'confirmPending';

    /**
     * La respuesta a un mensaje JSON-RPC 2.0; null si es una notificación (sin id), que no se responde.
     *
     * @param array<mixed> $message
     * @param UserDataPackage $user
     * @return array<string,mixed>|null
     */
    public static function handle(array $message, UserDataPackage $user): ?array
    {
        $serverInfo = ['name' => self::SERVER_NAME, 'version' => defined('APP_VERSION') ? (string) APP_VERSION : ''];
        return McpProtocol::handle(
            $message,
            $serverInfo,
            fn(): array => array_values(array_map(fn(McpTool $tool): array => $tool->definition(), McpToolRegistry::visibleFor((int) $user->type, self::AUDIENCE))),
            fn(mixed $id, string $name, ?array $arguments): array => self::call($id, $name, $arguments, $user),
            fn(): string => McpToolRegistry::instructionsFor(self::AUDIENCE, array_keys(McpToolRegistry::visibleFor((int) $user->type, self::AUDIENCE)))
        );
    }

    /**
     * @param mixed $id
     * @param string $name
     * @param array<mixed>|null $arguments
     * @param UserDataPackage $user
     * @return array<string,mixed>
     */
    private static function call(mixed $id, string $name, ?array $arguments, UserDataPackage $user): array
    {
        $tool = McpToolRegistry::get($name);
        //La segunda comprobación: tools/list ya filtró, pero una llamada puede nombrar cualquier cosa.
        if ($tool === null || !$tool->servesAudience(self::AUDIENCE) || !Roles::hasPermissions($tool->permissionRoute(), (int) $user->type, true) || $tool->routeDoorProblem() !== null) {
            return McpProtocol::unknownTool($id, $name);
        }
        if ($arguments === null) {
            return McpProtocol::badArguments($id);
        }
        $problem = McpProtocol::argumentsProblem($tool->inputSchema(), $arguments);
        if ($problem !== null) {
            return McpProtocol::error($id, McpProtocol::INVALID_PARAMS, $problem);
        }
        //Lo que escribe no se ejecuta aquí: lo pide el modelo, y solo la persona lo confirma (executeConfirmed()).
        if ($tool->writes()) {
            return McpProtocol::toolResult($id, [
                self::CONFIRMATION_REQUIRED => true,
                'tool' => $tool->key(),
                'title' => $tool->title(),
                'arguments' => $arguments,
                'message' => McpProtocol::text('Esta herramienta cambia datos: solo se ejecuta cuando la persona lo confirma en el asistente del panel.'),
            ], true);
        }
        //El sobre va dentro: un dato que no se puede codificar falla igual que una excepción de la herramienta.
        try {
            return McpProtocol::toolResult($id, $tool->call($user, $arguments), false);
        } catch (\Throwable $e) {
            //Ni el mensaje ni la pila salen al cliente: van al registro de errores, como cualquier otra excepción.
            log_exception($e);
            return McpProtocol::toolResult($id, McpProtocol::text('La herramienta no pudo responder. El error quedó en el registro de errores de la instalación.'), true);
        }
    }

    /**
     * Ejecuta una herramienta que escribe, YA CONFIRMADA por la persona. Solo la llama Assistant::confirmPending() después
     * de consumir el testigo de la confirmación (H8): llamada desde otro sitio lanza, para que nadie ejecute lo que escribe
     * sin el «sí». Vuelve a comprobar todo: existe, es de AUDIENCE, el permiso del rol, writes() === true, una puerta con
     * su ruta válida y los argumentos contra el esquema. Una excepción de la función va a log_exception() y se devuelve
     * el error genérico.
     *
     * Una herramienta inexistente, de otro público, sin permiso o de solo lectura dan el mismo error: el de una que no
     * existe. Una de lectura no tiene nada que confirmar.
     *
     * Una puerta (McpTool::forRoute()) devuelve ok solo si su acción dijo que sí: un success=false de la acción, un 403 o
     * un rechazo del despachador son ok false con su mensaje, nunca «Hecho»; `unknown` dice que la acción corrió sin decir
     * si se hizo (McpRouteDispatcher::STATUS_UNKNOWN). `recorded` dice si el resultado ya quedó en el registro de eventos
     * (lo anota el despachador, para cualquier capa): quien llama no lo anota otra vez. Los archivos solo los recibe una
     * puerta: a otra herramienta, con archivos, se responde como a una desconocida.
     *
     * @internal
     * @param string $name
     * @param array<mixed> $arguments
     * @param UserDataPackage $user
     * @param array<string,array<string,mixed>> $files Las subidas de la persona, por campo, como en $_FILES
     * @return array{ok:bool,result:array<mixed>|null,error:?string,recorded:bool,unknown:bool}
     * @throws \LogicException si no la llama Assistant::confirmPending()
     */
    public static function executeConfirmed(string $name, array $arguments, UserDataPackage $user, array $files = []): array
    {
        $caller = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [];
        if (($caller['class'] ?? null) !== self::CONFIRMING_CLASS || ($caller['function'] ?? null) !== self::CONFIRMING_METHOD) {
            throw new \LogicException('PanelServer::executeConfirmed() solo lo llama ' . self::CONFIRMING_CLASS . '::' . self::CONFIRMING_METHOD . '(), tras la confirmación de la persona.');
        }
        return self::runConfirmed($name, $arguments, $user, $files);
    }

    /**
     * El trabajo de executeConfirmed(), sin la comprobación de quién llama.
     *
     * @param string $name
     * @param array<mixed> $arguments
     * @param UserDataPackage $user
     * @param array<string,array<string,mixed>> $files
     * @return array{ok:bool,result:array<mixed>|null,error:?string,recorded:bool,unknown:bool}
     */
    private static function runConfirmed(string $name, array $arguments, UserDataPackage $user, array $files = []): array
    {
        $tool = McpToolRegistry::get($name);
        //La confirmación viene de otra petición: lo que valía al pedirla se vuelve a comprobar aquí.
        if ($tool === null || !$tool->servesAudience(self::AUDIENCE) || !Roles::hasPermissions($tool->permissionRoute(), (int) $user->type, true) || !$tool->writes() || $tool->routeDoorProblem() !== null || ($files !== [] && !$tool->isRouteDoor())) {
            return ['ok' => false, 'result' => null, 'error' => McpProtocol::text('Herramienta desconocida: ${name}.', ['${name}' => $name]), 'recorded' => false, 'unknown' => false];
        }
        $problem = McpProtocol::argumentsProblem($tool->inputSchema(), $arguments);
        if ($problem !== null) {
            return ['ok' => false, 'result' => null, 'error' => $problem, 'recorded' => false, 'unknown' => false];
        }
        try {
            $result = $tool->call($user, $arguments, $files);
        } catch (\Throwable $e) {
            //Ni el mensaje ni la pila salen a la ventana: van al registro de errores.
            log_exception($e);
            return ['ok' => false, 'result' => null, 'error' => McpProtocol::text('La herramienta no pudo responder. El error quedó en el registro de errores de la instalación.'), 'recorded' => false, 'unknown' => false];
        }
        if ($tool->isRouteDoor()) {
            //Lo que devuelve McpRouteDispatcher::run(): el «sí» lo da la acción, no haber llegado hasta aquí.
            $message = is_string($result['message'] ?? null) ? $result['message'] : '';
            if (($result['ok'] ?? null) !== true) {
                return ['ok' => false, 'result' => null, 'error' => $message !== '' ? $message : McpProtocol::text('Algo salió mal. Inténtalo de nuevo.'), 'recorded' => true, 'unknown' => ($result['status'] ?? null) === McpRouteDispatcher::STATUS_UNKNOWN];
            }
            return ['ok' => true, 'result' => ['message' => $message, 'values' => is_array($result['values'] ?? null) ? $result['values'] : []], 'error' => null, 'recorded' => true, 'unknown' => false];
        }
        return ['ok' => true, 'result' => $result, 'error' => null, 'recorded' => false, 'unknown' => false];
    }
}
