<?php

/**
 * McpExternalController.php
 */

namespace PiecesPHP\Mcp\Controllers;

use PiecesPHP\Core\Mcp\ExternalServer;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Mcp\Mappers\McpApiKeyUsageMapper;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpApiKeysPolicy;
use PiecesPHP\Mcp\McpExternalAccess;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * McpExternalController - La entrada MCP de los programas externos (ADR 0097, etapas E1 y E2): `POST mcp/`, sin sesión,
 * con una clave de API en `Authorization: Bearer`. La responde ExternalServer con el dueño de la clave: consulta, y escribe
 * solo con las puertas que la clave lleva en su lista.
 *
 * Las comprobaciones van en un orden fijo (server()), y el orden es parte del contrato: la clave se verifica siempre,
 * y el freno por IP solo decide qué recibe un FALLO (429 sin anotar si la IP está frenada; si no, se anota y 401): una
 * clave buena con un dueño válido se sirve aunque la IP esté frenada. Todo fallo de clave o de dueño responde el mismo
 * 401. Lo que se va a servir cuenta para los topes de la clave (McpApiKeys::consumeQuota()): pasado uno, 429 sin ejecutar
 * y sin sumar. Los rechazos llevan un JSON sencillo, {success: false, error, message}, la forma de
 * OTPRateLimiter::lockedResponse().
 *
 * @package     PiecesPHP\Mcp\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpExternalController
{
    const LANG_GROUP = McpLang::LANG_GROUP;

    const URL_SEGMENT = 'mcp';
    const ROUTE_NAME = 'mcp-external-server';
    /**
     * La ruta de los demás métodos, con el mismo patrón: sin ella el framework responde un 404 a un GET.
     */
    const ROUTE_NAME_OTHER_METHODS = 'mcp-external-server-other-methods';
    const OTHER_METHODS = 'GET|PUT|PATCH|DELETE|OPTIONS';

    const PROTOCOL_VERSION_HEADER = 'MCP-Protocol-Version';

    const ERROR_METHOD_NOT_ALLOWED = 'METHOD_NOT_ALLOWED';
    const ERROR_QUERY_NOT_ALLOWED = 'QUERY_NOT_ALLOWED';
    const ERROR_SESSION_NOT_ALLOWED = 'SESSION_NOT_ALLOWED';
    const ERROR_ORIGIN_NOT_ALLOWED = 'ORIGIN_NOT_ALLOWED';
    const ERROR_UNSUPPORTED_PROTOCOL_VERSION = 'UNSUPPORTED_PROTOCOL_VERSION';
    const ERROR_UNAUTHORIZED = 'UNAUTHORIZED';
    const ERROR_FORBIDDEN = 'FORBIDDEN';
    const ERROR_PAYLOAD_TOO_LARGE = 'PAYLOAD_TOO_LARGE';
    const ERROR_UNSUPPORTED_MEDIA_TYPE = 'UNSUPPORTED_MEDIA_TYPE';
    const ERROR_QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';

    /**
     * POST: un mensaje JSON-RPC 2.0, respondido por ExternalServer con el dueño de la clave.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function server(Request $request, Response $response): Response
    {
        if (mb_strtoupper($request->getMethod()) !== 'POST') {
            return self::methodNotAllowedResponse($response);
        }
        if ($request->getQueryParams() !== []) {
            return self::rejection($response, 400, self::ERROR_QUERY_NOT_ALLOWED, McpProtocol::text('Esta entrada no admite parámetros en la dirección.'));
        }
        //La sesión del panel no vale aquí: con ella, index.php ya habría tratado la petición como de ese usuario.
        if (SessionToken::getJWTReceived() !== '') {
            return self::rejection($response->withHeader('WWW-Authenticate', 'Bearer'), 401, self::ERROR_SESSION_NOT_ALLOWED, McpProtocol::text('Esta entrada no admite la sesión del panel: identifícate solo con la clave de API.'));
        }
        if ($request->hasHeader('Origin')) {
            return self::rejection($response, 403, self::ERROR_ORIGIN_NOT_ALLOWED, McpProtocol::text('Esta entrada no admite peticiones desde un navegador (cabecera Origin).'));
        }
        if ($request->hasHeader(self::PROTOCOL_VERSION_HEADER) && !in_array(trim($request->getHeaderLine(self::PROTOCOL_VERSION_HEADER)), McpProtocol::SUPPORTED_PROTOCOL_VERSIONS, true)) {
            return self::rejection($response, 400, self::ERROR_UNSUPPORTED_PROTOCOL_VERSION, McpProtocol::text('Versión del protocolo MCP no admitida. Admitidas: ${versions}.', ['${versions}' => implode(', ', McpProtocol::SUPPORTED_PROTOCOL_VERSIONS)]));
        }
        $key = McpApiKeys::verify(self::bearer($request));
        $ownerRow = $key !== null ? McpExternalAccess::ownerRow($key['owner']) : null;
        if ($key === null || $ownerRow === null || !McpExternalAccess::keyOutlivesRevocations($ownerRow, $key['createdAt'])) {
            //Con la IP frenada el fallo no se anota: si no, el freno se alargaría solo y llenaría login_attempts.
            if (McpExternalAccess::ipLocked()) {
                return McpExternalAccess::lockedResponse($response);
            }
            McpExternalAccess::recordFailure($key !== null ? $key['owner'] : null);
            return self::unauthorized($response);
        }
        $body = McpController::guardedBody($request);
        if (is_int($body)) {
            return self::bodyRejection($response, $body);
        }
        if (!$body['valid']) {
            return $response->withJson(McpProtocol::parseError(McpProtocol::text('El cuerpo no es JSON válido.')));
        }
        if ($body['batch']) {
            return $response->withJson(McpProtocol::error(null, McpProtocol::INVALID_REQUEST, McpProtocol::text('Este servidor no admite lotes: un mensaje por petición.')));
        }
        if (!is_array($body['decoded'])) {
            return $response->withJson(McpProtocol::error(null, McpProtocol::INVALID_REQUEST, McpProtocol::text('Petición JSON-RPC 2.0 no válida.')));
        }
        $quota = McpApiKeys::consumeQuota($key['id']);
        if ($quota !== null) {
            return self::quotaExceeded($response, $quota);
        }
        McpApiKeys::markUsed($key['id']);
        $answer = ExternalServer::handle($body['decoded'], new UserDataPackage((int) $ownerRow->id), $ownerRow, self::grantedTools($ownerRow, $key['tools']), $key['id']);
        if ($answer === null) {
            //Sin cuerpo no hay tipo: sin esto PHP pone text/html, y una cabecera vacía la emite tal cual el servidor de php -S.
            //RETORNO-IGNORADO: el valor anterior no hace falta: la petición acaba aquí.
            ini_set('default_mimetype', '');
            return $response->withStatus(202)->withoutHeader('Content-Type');
        }
        return $response->withJson($answer, null, \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Cualquier método que no sea POST: 405.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function methodNotAllowed(Request $request, Response $response): Response
    {
        return self::methodNotAllowedResponse($response);
    }

    /**
     * Las herramientas de la clave que la política deja hoy al tipo del dueño (DE21): una que ya no concede deja de
     * listarse y responde como desconocida, sin revocar la clave.
     *
     * @param \stdClass $ownerRow La de McpExternalAccess::ownerRow()
     * @param list<string> $tools Las de la clave
     * @return list<string>
     */
    public static function grantedTools(\stdClass $ownerRow, array $tools): array
    {
        $ownerType = (int) $ownerRow->type;
        return array_values(array_filter($tools, fn(string $key): bool => McpApiKeysPolicy::allowsTool($ownerType, $key)));
    }

    /**
     * La clave de `Authorization: Bearer <clave>`; null si la cabecera falta o no tiene esa forma.
     *
     * @param Request $request
     * @return string|null
     */
    private static function bearer(Request $request): ?string
    {
        //Dos cabeceras Authorization llegan unidas por una coma y no casan: se trata como ausente.
        return preg_match('/^Bearer +(\S+)$/i', trim($request->getHeaderLine('Authorization')), $matches) === 1 ? $matches[1] : null;
    }

    /**
     * El 401 de toda clave o dueño rechazado: el mismo cuerpo y las mismas cabeceras, sea cual sea el motivo.
     *
     * @param Response $response
     * @return Response
     */
    private static function unauthorized(Response $response): Response
    {
        return self::rejection($response->withHeader('WWW-Authenticate', 'Bearer'), 401, self::ERROR_UNAUTHORIZED, McpProtocol::text('Se necesita una clave de API válida.'));
    }

    /**
     * El 429 de un tope de la clave pasado, con Retry-After hasta que su franja se renueva.
     *
     * @param Response $response
     * @param array{period:string, limit:int, retryAfter:int} $quota La de McpApiKeys::consumeQuota()
     * @return Response
     */
    private static function quotaExceeded(Response $response, array $quota): Response
    {
        $pairs = ['${limit}' => $quota['limit'], '${seconds}' => $quota['retryAfter']];
        $message = $quota['period'] === McpApiKeyUsageMapper::PERIOD_DAY
            ? McpProtocol::text('La clave llegó a su tope de ${limit} peticiones por día. Se renueva en ${seconds} segundos, a medianoche (hora del servidor).', $pairs)
            : McpProtocol::text('La clave llegó a su tope de ${limit} peticiones por minuto. Se renueva en ${seconds} segundos.', $pairs);
        return self::rejection($response->withHeader('Retry-After', (string) $quota['retryAfter']), 429, self::ERROR_QUOTA_EXCEEDED, $message);
    }

    /**
     * @param Response $response
     * @return Response
     */
    private static function methodNotAllowedResponse(Response $response): Response
    {
        return self::rejection($response->withHeader('Allow', 'POST'), 405, self::ERROR_METHOD_NOT_ALLOWED, McpProtocol::text('Esta entrada solo admite POST.'));
    }

    /**
     * Los rechazos de McpController::guardedBody(), con el cuerpo de los demás.
     *
     * @param Response $response
     * @param int $status
     * @return Response
     */
    private static function bodyRejection(Response $response, int $status): Response
    {
        return match ($status) {
            413 => self::rejection($response, 413, self::ERROR_PAYLOAD_TOO_LARGE, McpProtocol::text('El cuerpo pasa del tamaño máximo (${n} bytes).', ['${n}' => McpController::MAX_BODY_BYTES])),
            415 => self::rejection($response, 415, self::ERROR_UNSUPPORTED_MEDIA_TYPE, McpProtocol::text('El cuerpo tiene que ser JSON (Content-Type: application/json).')),
            default => self::rejection($response, $status, self::ERROR_FORBIDDEN, McpProtocol::text('Petición rechazada.')),
        };
    }

    /**
     * @param Response $response
     * @param int $status
     * @param string $error
     * @param string $message
     * @return Response
     */
    private static function rejection(Response $response, int $status, string $error, string $message): Response
    {
        return $response->withJson(['success' => false, 'error' => $error, 'message' => $message], $status);
    }

    /**
     * La entrada, en el grupo de la zona pública: antes de sus comodines, que también casarían con un GET a `mcp/`.
     *
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $startRoute = (last_char($group->getGroupSegment()) == '/' ? '' : '/') . self::URL_SEGMENT;
        $group->register([
            new Route("{$startRoute}[/]", self::class . ':server', self::ROUTE_NAME, 'POST', false),
            new Route("{$startRoute}[/]", self::class . ':methodNotAllowed', self::ROUTE_NAME_OTHER_METHODS, self::OTHER_METHODS, false),
        ]);
        return $group;
    }
}
