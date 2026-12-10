<?php

/**
 * ExternalServer.php
 */

namespace PiecesPHP\Core\Mcp;

use PiecesPHP\Core\Roles;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * ExternalServer - El servidor MCP de los programas externos (ADR 0097, etapas E1 y E2), con una clave de API. handle()
 * no lee la petición ni conoce el módulo que la sirve: recibe el mensaje ya decodificado, el dueño de la clave, la lista
 * de herramientas de la clave y su id.
 *
 * Una herramienta se lista y se ejecuta solo si cumple TODO: sirve al público externo, si escribe es una puerta, está en
 * la clave, el rol del dueño tiene su ruta y, si es una puerta, su ruta vale. Cualquier otra responde EXACTAMENTE como
 * una que no existe, igual que en el panel. La clave solo resta: nunca da lo que el dueño no tiene.
 *
 * Una puerta en la lista de la clave se ejecuta sin tarjeta de confirmación (P469: esa lista es el alcance expreso), por
 * McpRouteDispatcher en su capa externa, que vuelve a mirar el permiso, el mantenimiento y que el usuario actual sea el
 * dueño, y anota la clave en el registro.
 *
 * Mientras corre la herramienta, el dueño es el usuario actual (current_user y getLoggedFrameworkUser()), y al terminar
 * vuelve lo que había, también si la herramienta lanza: sus lecturas comparan con el usuario actual.
 *
 * @package     PiecesPHP\Core\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class ExternalServer
{
    const SERVER_NAME = 'piecesphp-external';

    /**
     * El público de este servidor: ve y llama solo las herramientas que lo sirven.
     */
    const AUDIENCE = McpTool::AUDIENCE_EXTERNAL;

    /**
     * Donde getLoggedFrameworkUser() guarda el usuario ya cargado (AppHelpers.php): se vacía y se repone con el principal.
     */
    const STORED_USER_CONFIG = 'pcsphp_current_user_stored';

    /**
     * La respuesta a un mensaje JSON-RPC 2.0; null si es una notificación (sin id), que no se responde.
     *
     * @param array<mixed> $message
     * @param UserDataPackage $owner El dueño de la clave, ya comprobado por quien sirve la entrada
     * @param \stdClass $ownerRow La fila del dueño, como index.php la deja en current_user para una sesión
     * @param list<string> $keyTools Las herramientas de la clave, por su key
     * @param int $keyId El id de la clave: va al registro de lo que escribe
     * @return array<string,mixed>|null
     */
    public static function handle(array $message, UserDataPackage $owner, \stdClass $ownerRow, array $keyTools, int $keyId): ?array
    {
        $serverInfo = ['name' => self::SERVER_NAME, 'version' => defined('APP_VERSION') ? (string) APP_VERSION : ''];
        return McpProtocol::handle(
            $message,
            $serverInfo,
            fn(): array => array_values(array_map(fn(McpTool $tool): array => $tool->definition(), self::visibleFor($owner, $keyTools))),
            fn(mixed $id, string $name, ?array $arguments): array => self::call($id, $name, $arguments, $owner, $ownerRow, $keyTools, $keyId)
        );
    }

    /**
     * Las herramientas que la clave deja ver y usar a su dueño, en el orden del registro.
     *
     * @param UserDataPackage $owner
     * @param list<string> $keyTools
     * @return array<string,McpTool>
     */
    public static function visibleFor(UserDataPackage $owner, array $keyTools): array
    {
        return array_filter(McpToolRegistry::all(), fn(McpTool $tool): bool => self::allows($tool, $owner, $keyTools));
    }

    /**
     * Si la clave deja a su dueño ver y usar la herramienta: las cinco condiciones, todas.
     *
     * @param McpTool|null $tool
     * @param UserDataPackage $owner
     * @param list<string> $keyTools
     * @return bool
     */
    private static function allows(?McpTool $tool, UserDataPackage $owner, array $keyTools): bool
    {
        return $tool !== null
            && $tool->servesAudience(self::AUDIENCE)
            && (!$tool->writes() || $tool->isRouteDoor())
            && in_array($tool->key(), $keyTools, true)
            && Roles::hasPermissions($tool->permissionRoute(), (int) $owner->type, true)
            && $tool->routeDoorProblem() === null;
    }

    /**
     * @param mixed $id
     * @param string $name
     * @param array<mixed>|null $arguments
     * @param UserDataPackage $owner
     * @param \stdClass $ownerRow
     * @param list<string> $keyTools
     * @param int $keyId
     * @return array<string,mixed>
     */
    private static function call(mixed $id, string $name, ?array $arguments, UserDataPackage $owner, \stdClass $ownerRow, array $keyTools, int $keyId): array
    {
        /** @var McpTool|null $tool */
        $tool = McpToolRegistry::get($name);
        //La segunda comprobación: tools/list ya filtró, pero una llamada puede nombrar cualquier cosa.
        if ($tool === null || !self::allows($tool, $owner, $keyTools)) {
            return McpProtocol::unknownTool($id, $name);
        }
        if ($arguments === null) {
            return McpProtocol::badArguments($id);
        }
        $problem = McpProtocol::argumentsProblem($tool->inputSchema(), $arguments);
        if ($problem !== null) {
            return McpProtocol::error($id, McpProtocol::INVALID_PARAMS, $problem);
        }
        $previous = [get_config('current_user'), get_config(self::STORED_USER_CONFIG)];
        try {
            try {
                self::fixPrincipal($owner, $ownerRow);
                //La comprobación propia de la herramienta (al menos un cambio al editar), con el dueño ya como usuario actual.
                $problem = $tool->argumentCheckProblem($arguments, $owner);
                if ($problem !== null) {
                    return McpProtocol::error($id, McpProtocol::INVALID_PARAMS, $problem);
                }
                $data = $tool->writes() ? $tool->call($owner, $arguments, [], $keyId) : $tool->call($owner, $arguments);
            } finally {
                set_config('current_user', $previous[0]);
                set_config(self::STORED_USER_CONFIG, $previous[1]);
            }
            //Una puerta dice si se hizo con `ok` (McpRouteDispatcher::run()): un rechazo o un fallo no es un resultado bueno.
            return McpProtocol::toolResult($id, $data, $tool->writes() && ($data['ok'] ?? null) !== true);
        } catch (\Throwable $e) {
            //Ni el mensaje ni la pila salen al cliente: van al registro de errores, como en PanelServer.
            log_exception($e);
            return McpProtocol::toolResult($id, McpProtocol::text('La herramienta no pudo responder. El error quedó en el registro de errores de la instalación.'), true);
        }
    }

    /**
     * Hace del dueño el usuario actual, como index.php con una sesión. Quien llama guarda antes lo que había y lo repone.
     *
     * @param UserDataPackage $owner
     * @param \stdClass $ownerRow
     * @return void
     * @throws \RuntimeException si el usuario actual no queda siendo el dueño
     */
    private static function fixPrincipal(UserDataPackage $owner, \stdClass $ownerRow): void
    {
        set_config('current_user', $ownerRow);
        //El rol no se fija: después solo lo lee menu.php, y Roles::setCurrentRole() no vuelve a null.
        $current = getLoggedFrameworkUser(true);
        if ($current === null || (int) $current->id !== (int) $owner->id) {
            throw new \RuntimeException('ExternalServer: el usuario actual no quedó siendo el dueño de la clave.');
        }
    }
}
