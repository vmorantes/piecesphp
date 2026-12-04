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
 * solo executeConfirmed(), que llama la ruta de confirmación del asistente, la ejecuta (ADR 0083).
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
            fn(mixed $id, string $name, ?array $arguments): array => self::call($id, $name, $arguments, $user)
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
        if ($tool === null || !$tool->servesAudience(self::AUDIENCE) || !Roles::hasPermissions($tool->permissionRoute(), (int) $user->type, true)) {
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
     * Ejecuta una herramienta que escribe, YA CONFIRMADA por la persona. Solo la llama la ruta de confirmación del
     * asistente. Vuelve a comprobar todo: existe, es de AUDIENCE, el permiso del rol, writes() === true y los argumentos
     * contra el esquema. Una excepción de la función va a log_exception() y se devuelve el error genérico.
     *
     * Una herramienta inexistente, de otro público, sin permiso o de solo lectura dan el mismo error: el de una que no
     * existe. Una de lectura no tiene nada que confirmar.
     *
     * @param string $name
     * @param array<mixed> $arguments
     * @param UserDataPackage $user
     * @return array{ok:bool,result:array<mixed>|null,error:?string}
     */
    public static function executeConfirmed(string $name, array $arguments, UserDataPackage $user): array
    {
        $tool = McpToolRegistry::get($name);
        //La confirmación viene de otra petición: lo que valía al pedirla se vuelve a comprobar aquí.
        if ($tool === null || !$tool->servesAudience(self::AUDIENCE) || !Roles::hasPermissions($tool->permissionRoute(), (int) $user->type, true) || !$tool->writes()) {
            return ['ok' => false, 'result' => null, 'error' => McpProtocol::text('Herramienta desconocida: ${name}.', ['${name}' => $name])];
        }
        $problem = McpProtocol::argumentsProblem($tool->inputSchema(), $arguments);
        if ($problem !== null) {
            return ['ok' => false, 'result' => null, 'error' => $problem];
        }
        try {
            return ['ok' => true, 'result' => $tool->call($user, $arguments), 'error' => null];
        } catch (\Throwable $e) {
            //Ni el mensaje ni la pila salen a la ventana: van al registro de errores.
            log_exception($e);
            return ['ok' => false, 'result' => null, 'error' => McpProtocol::text('La herramienta no pudo responder. El error quedó en el registro de errores de la instalación.')];
        }
    }
}
