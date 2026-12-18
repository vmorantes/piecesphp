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
 * Archivos (ADR 0102): una puerta con campos de archivo solo se ve si quien sirve la entrada inyecta un emisor de tickets
 * (McpUploadTicketIssuer). Pedida por tools/call NO se ejecuta: el emisor guarda la petición y se responde
 * `awaiting_files` con el ticket; la ejecuta completeWithFiles() con las subidas reales de la petición que lo gasta, y es
 * el único llamante al que McpTool::call() y McpRouteDispatcher::run() dejan pasar archivos en esta capa. Con el emisor,
 * la entrada lista además mcp_upload_status. Las respuestas de esta capa no llevan `redirect` ni `redirect_to`.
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
     * El único método al que las guardas de McpTool::call() y McpRouteDispatcher::run() dejan pasar archivos en esta capa.
     */
    const COMPLETING_METHOD = 'completeWithFiles';

    /**
     * El único llamante de completeWithFiles(), por clase y función: la subida que gasta el ticket. Texto y no ::class: el
     * núcleo no carga el módulo.
     */
    const COMPLETING_CALLER = ['PiecesPHP\\Mcp\\Controllers\\McpExternalController', 'upload'];

    /**
     * El `status` del resultado de una puerta con archivos pedida por tools/call: no se ejecutó, espera la subida.
     */
    const AWAITING_FILES = 'awaiting_files';

    /**
     * La herramienta del núcleo que da el estado de un ticket de la clave; el estado lo da el emisor inyectado.
     */
    const UPLOAD_STATUS_TOOL = 'mcp_upload_status';

    /**
     * Lo que se quita de `values` en las respuestas de esta capa: un programa no navega.
     */
    const STRIPPED_VALUES = ['redirect', 'redirect_to'];

    /**
     * La respuesta a un mensaje JSON-RPC 2.0; null si es una notificación (sin id), que no se responde.
     *
     * @param array<mixed> $message
     * @param UserDataPackage $owner El dueño de la clave, ya comprobado por quien sirve la entrada
     * @param \stdClass $ownerRow La fila del dueño, como index.php la deja en current_user para una sesión
     * @param list<string> $keyTools Las herramientas de la clave, por su key
     * @param int $keyId El id de la clave: va al registro de lo que escribe
     * @param McpUploadTicketIssuer|null $ticketIssuer El emisor de tickets de subida; sin él, las puertas con archivos no se ven
     * @return array<string,mixed>|null
     */
    public static function handle(array $message, UserDataPackage $owner, \stdClass $ownerRow, array $keyTools, int $keyId, ?McpUploadTicketIssuer $ticketIssuer = null): ?array
    {
        $serverInfo = ['name' => self::SERVER_NAME, 'version' => defined('APP_VERSION') ? (string) APP_VERSION : ''];
        $withFiles = $ticketIssuer !== null;
        return McpProtocol::handle(
            $message,
            $serverInfo,
            fn(): array => self::toolList($owner, $keyTools, $withFiles),
            fn(mixed $id, string $name, ?array $arguments): array => self::call($id, $name, $arguments, $owner, $ownerRow, $keyTools, $keyId, $ticketIssuer),
            fn(): string => McpToolRegistry::instructionsFor(self::AUDIENCE, self::visibleKeys($owner, $keyTools, $withFiles))
        );
    }

    /**
     * Las herramientas que la clave deja ver y usar a su dueño, en el orden del registro.
     *
     * @param UserDataPackage $owner
     * @param list<string> $keyTools
     * @param bool $withFiles Si hay emisor de tickets: solo entonces se ven las puertas con archivos
     * @return array<string,McpTool>
     */
    public static function visibleFor(UserDataPackage $owner, array $keyTools, bool $withFiles = false): array
    {
        return array_filter(McpToolRegistry::all(), fn(McpTool $tool): bool => self::allows($tool, $owner, $keyTools, $withFiles));
    }

    /**
     * Ejecuta, con las subidas de la petición en curso, la puerta con archivos de un ticket ya gastado (ADR 0102 §1). Lo
     * llama quien sirve la subida, después de comprobar el ticket, la clave en vivo y McpRouteDispatcher::filesRejection().
     * Vuelve a comprobarlo todo como tools/call (la herramienta, la clave, el rol, el esquema y la comprobación propia), y
     * el despachador exige que cada archivo sea una subida real de esta petición (is_uploaded_file()).
     *
     * @param string $toolKey
     * @param array<mixed> $arguments Los que guardó el ticket
     * @param UserDataPackage $owner
     * @param \stdClass $ownerRow
     * @param list<string> $keyTools Las herramientas de la clave HOY
     * @param int $keyId
     * @param array<string,array<string,mixed>> $files Las subidas de esta petición, por campo, como en $_FILES
     * @return array{ok:bool,status:string,message:string,values:array<string,mixed>} El de McpRouteDispatcher::run(), sin redirecciones
     * @throws \LogicException si no la llama COMPLETING_CALLER
     */
    public static function completeWithFiles(string $toolKey, array $arguments, UserDataPackage $owner, \stdClass $ownerRow, array $keyTools, int $keyId, array $files): array
    {
        $caller = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [];
        if (($caller['class'] ?? null) !== self::COMPLETING_CALLER[0] || ($caller['function'] ?? null) !== self::COMPLETING_CALLER[1]) {
            throw new \LogicException('ExternalServer::completeWithFiles() solo la llama ' . implode('::', self::COMPLETING_CALLER) . '(), después de gastar el ticket.');
        }
        $tool = McpToolRegistry::get($toolKey);
        if ($tool === null || !self::allows($tool, $owner, $keyTools, true) || $tool->fileFields() === [] || $keyId < 1) {
            return self::completion(McpRouteDispatcher::STATUS_REJECTED, McpProtocol::text('No se pudo hacer: no tienes permiso para esta acción o ahora no está disponible.'));
        }
        $problem = McpProtocol::argumentsProblem($tool->inputSchema(), $arguments);
        if ($problem !== null) {
            return self::completion(McpRouteDispatcher::STATUS_REJECTED, $problem);
        }
        $previous = [get_config('current_user'), get_config(self::STORED_USER_CONFIG)];
        try {
            self::fixPrincipal($owner, $ownerRow);
            $problem = $tool->argumentCheckProblem($arguments, $owner);
            if ($problem !== null) {
                return self::completion(McpRouteDispatcher::STATUS_REJECTED, $problem);
            }
            //Directo desde este método, sin cierre: las guardas miran la función que llama.
            $data = $tool->call($owner, $arguments, $files, $keyId);
        } catch (\Throwable $e) {
            log_exception($e);
            return self::completion(McpRouteDispatcher::STATUS_ERROR, McpProtocol::text('La herramienta no pudo responder. El error quedó en el registro de errores de la instalación.'));
        } finally {
            set_config('current_user', $previous[0]);
            set_config(self::STORED_USER_CONFIG, $previous[1]);
        }
        $values = is_array($data['values'] ?? null) ? self::withoutRedirects($data['values']) : [];
        return [
            'ok' => ($data['ok'] ?? null) === true,
            'status' => is_string($data['status'] ?? null) ? $data['status'] : McpRouteDispatcher::STATUS_UNKNOWN,
            'message' => is_string($data['message'] ?? null) ? $data['message'] : '',
            'values' => $values,
        ];
    }

    /**
     * Los `values` sin STRIPPED_VALUES.
     *
     * @param array<mixed> $values
     * @return array<string,mixed>
     */
    public static function withoutRedirects(array $values): array
    {
        $clean = [];
        foreach ($values as $name => $value) {
            if (!in_array((string) $name, self::STRIPPED_VALUES, true)) {
                $clean[(string) $name] = $value;
            }
        }
        return $clean;
    }

    /**
     * @param string $status
     * @param string $message
     * @return array{ok:bool,status:string,message:string,values:array<string,mixed>}
     */
    private static function completion(string $status, string $message): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message, 'values' => []];
    }

    /**
     * Lo de tools/list: las visibles y, si alguna pide archivos, mcp_upload_status.
     *
     * @param UserDataPackage $owner
     * @param list<string> $keyTools
     * @param bool $withFiles
     * @return list<array<string,mixed>>
     */
    private static function toolList(UserDataPackage $owner, array $keyTools, bool $withFiles): array
    {
        $visible = self::visibleFor($owner, $keyTools, $withFiles);
        $list = array_values(array_map(fn(McpTool $tool): array => $tool->definition(), $visible));
        if (self::showsUploadStatus($visible, $withFiles)) {
            $list[] = self::uploadStatusDefinition();
        }
        return $list;
    }

    /**
     * Las keys de lo que tools/list le da a esta clave, mcp_upload_status incluida: con ellas se eligen las instrucciones.
     *
     * @param UserDataPackage $owner
     * @param list<string> $keyTools
     * @param bool $withFiles
     * @return list<string>
     */
    private static function visibleKeys(UserDataPackage $owner, array $keyTools, bool $withFiles): array
    {
        $visible = self::visibleFor($owner, $keyTools, $withFiles);
        $keys = array_values(array_map(fn(McpTool $tool): string => $tool->key(), $visible));
        if (self::showsUploadStatus($visible, $withFiles)) {
            $keys[] = self::UPLOAD_STATUS_TOOL;
        }
        return $keys;
    }

    /**
     * mcp_upload_status solo se ve con emisor y si la clave ve alguna puerta con archivos: sin ellas no hay tickets suyos.
     *
     * @param array<string,McpTool> $visible
     * @param bool $withFiles
     * @return bool
     */
    private static function showsUploadStatus(array $visible, bool $withFiles): bool
    {
        return $withFiles && array_filter($visible, fn(McpTool $tool): bool => $tool->fileFields() !== []) !== [];
    }

    /**
     * La definición de mcp_upload_status en tools/list.
     *
     * @return array<string,mixed>
     */
    private static function uploadStatusDefinition(): array
    {
        return [
            'name' => self::UPLOAD_STATUS_TOOL,
            'title' => McpProtocol::text('Estado de una subida'),
            'description' => McpProtocol::text('Dice en qué estado está un ticket de subida de esta clave: si espera los archivos, si ya se completó o si caducó. Recibe el ticketId que devolvió la herramienta que pidió los archivos.'),
            'inputSchema' => McpProtocol::wireSchema(self::uploadStatusSchema()),
            'annotations' => ['readOnlyHint' => true],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function uploadStatusSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['ticketId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'description' => McpProtocol::text('El identificador del ticket (ticketId).')]],
            'required' => ['ticketId'],
            'additionalProperties' => false,
        ];
    }

    /**
     * Si la clave deja a su dueño ver y usar la herramienta: las cinco condiciones, todas; y una puerta con archivos, solo
     * con emisor de tickets (o al completar uno).
     *
     * @param McpTool|null $tool
     * @param UserDataPackage $owner
     * @param list<string> $keyTools
     * @param bool $withFiles
     * @return bool
     */
    private static function allows(?McpTool $tool, UserDataPackage $owner, array $keyTools, bool $withFiles = false): bool
    {
        return $tool !== null
            && $tool->servesAudience(self::AUDIENCE)
            && (!$tool->writes() || $tool->isRouteDoor())
            && ($withFiles || $tool->fileFields() === [])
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
     * @param McpUploadTicketIssuer|null $ticketIssuer
     * @return array<string,mixed>
     */
    private static function call(mixed $id, string $name, ?array $arguments, UserDataPackage $owner, \stdClass $ownerRow, array $keyTools, int $keyId, ?McpUploadTicketIssuer $ticketIssuer = null): array
    {
        if ($name === self::UPLOAD_STATUS_TOOL && $ticketIssuer !== null && self::showsUploadStatus(self::visibleFor($owner, $keyTools, true), true)) {
            return self::uploadStatus($id, $arguments, $keyId, $ticketIssuer);
        }
        /** @var McpTool|null $tool */
        $tool = McpToolRegistry::get($name);
        //La segunda comprobación: tools/list ya filtró, pero una llamada puede nombrar cualquier cosa.
        if ($tool === null || !self::allows($tool, $owner, $keyTools, $ticketIssuer !== null)) {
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
                //Con archivos no se ejecuta aquí: el ticket espera la subida (allows() ya exigió el emisor).
                if ($tool->fileFields() !== [] && $ticketIssuer !== null) {
                    $ticket = $ticketIssuer->issue($keyId, $owner, $tool, $arguments);
                    return is_string($ticket) ? McpProtocol::toolResult($id, $ticket, true) : McpProtocol::toolResult($id, self::awaitingFiles($tool, $ticket), false);
                }
                $data = $tool->writes() ? $tool->call($owner, $arguments, [], $keyId) : $tool->call($owner, $arguments);
            } finally {
                set_config('current_user', $previous[0]);
                set_config(self::STORED_USER_CONFIG, $previous[1]);
            }
            if ($tool->isRouteDoor() && is_array($data['values'] ?? null)) {
                $data['values'] = self::withoutRedirects($data['values']);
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
     * El resultado `awaiting_files` con lo que devolvió el emisor y los campos: los suyos si los da (con el tope que la
     * subida aplicará), si no los de la puerta.
     *
     * @param McpTool $tool
     * @param array<mixed> $ticket
     * @return array{status:string,ticketId:string,uploadUrl:string,uploadPage:string,fields:list<array<string,mixed>>,expiresAt:string}
     * @throws \UnexpectedValueException si al ticket le falta algo
     */
    private static function awaitingFiles(McpTool $tool, array $ticket): array
    {
        foreach (['ticketId', 'uploadUrl', 'uploadPage', 'expiresAt'] as $field) {
            if (!is_string($ticket[$field] ?? null) || $ticket[$field] === '') {
                throw new \UnexpectedValueException("El emisor de tickets MCP devolvió un ticket sin «{$field}».");
            }
        }
        return [
            'status' => self::AWAITING_FILES,
            'ticketId' => $ticket['ticketId'],
            'uploadUrl' => $ticket['uploadUrl'],
            'uploadPage' => $ticket['uploadPage'],
            'fields' => is_array($ticket['fields'] ?? null) ? array_values($ticket['fields']) : $tool->fileFields(),
            'expiresAt' => $ticket['expiresAt'],
        ];
    }

    /**
     * La respuesta de mcp_upload_status: el estado que da el emisor, solo de un ticket de esta clave.
     *
     * @param mixed $id
     * @param array<mixed>|null $arguments
     * @param int $keyId
     * @param McpUploadTicketIssuer $ticketIssuer
     * @return array<string,mixed>
     */
    private static function uploadStatus(mixed $id, ?array $arguments, int $keyId, McpUploadTicketIssuer $ticketIssuer): array
    {
        if ($arguments === null) {
            return McpProtocol::badArguments($id);
        }
        $problem = McpProtocol::argumentsProblem(self::uploadStatusSchema(), $arguments);
        if ($problem !== null) {
            return McpProtocol::error($id, McpProtocol::INVALID_PARAMS, $problem);
        }
        try {
            $status = $ticketIssuer->status($keyId, (string) $arguments['ticketId']);
            if ($status === null) {
                return McpProtocol::toolResult($id, McpProtocol::text('No hay ningún ticket con ese identificador para esta clave.'), true);
            }
            return McpProtocol::toolResult($id, $status, false);
        } catch (\Throwable $e) {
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
