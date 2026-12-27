<?php

/**
 * McpExternalController.php
 */

namespace PiecesPHP\Mcp\Controllers;

use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Mcp\ExternalServer;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Mcp\McpRouteDispatcher;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Mcp\Assistant;
use PiecesPHP\Mcp\Mappers\McpApiKeyUsageMapper;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpApiKeysPolicy;
use PiecesPHP\Mcp\McpExternalAccess;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\Mcp\McpUploadTickets;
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
 * Y la subida de los tickets (ADR 0102 §1 y §2): `POST mcp/upload` (multipart, el secreto en el campo TICKET_FIELD) gasta
 * el ticket y ejecuta su acción con los archivos (upload()); `GET mcp/upload` es la página para una persona, que lee el
 * secreto del fragmento de la dirección y usa el mismo POST; `POST mcp/upload/info` le da los campos que pintar.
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
    const ERROR_BAD_FORM = 'BAD_FORM';
    const ERROR_TICKET_USED = 'TICKET_USED';
    const ERROR_TICKET_EXPIRED = 'TICKET_EXPIRED';
    const ERROR_FILES_REJECTED = 'FILES_REJECTED';
    const ERROR_INTERNAL = 'INTERNAL_ERROR';

    /**
     * La subida de los tickets: el POST que la completa, la página y lo que la página pinta.
     */
    const UPLOAD_SEGMENT = 'upload';
    const ROUTE_NAME_UPLOAD = 'mcp-upload';
    const ROUTE_NAME_UPLOAD_PAGE = 'mcp-upload-page';
    const ROUTE_NAME_UPLOAD_INFO = 'mcp-upload-info';

    /**
     * El campo del multipart con el secreto del ticket: nunca en la dirección, donde lo guardarían los registros.
     */
    const TICKET_FIELD = 'ticket';

    /**
     * La CSP de la página de subida: solo lo que sirve este sitio, y ni formularios propios ni marcos.
     */
    const UPLOAD_PAGE_CSP = "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'";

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
        //Sin la tabla de los tickets no hay emisor, y las puertas con archivos no se ven.
        $ticketIssuer = McpUploadTickets::available() ? new McpUploadTickets() : null;
        $answer = ExternalServer::handle($body['decoded'], new UserDataPackage((int) $ownerRow->id), $ownerRow, self::grantedTools($ownerRow, $key['tools']), $key['id'], $ticketIssuer);
        if ($answer === null) {
            //Sin cuerpo no hay tipo: sin esto PHP pone text/html, y una cabecera vacía la emite tal cual el servidor de php -S.
            //RETORNO-IGNORADO: el valor anterior no hace falta: la petición acaba aquí.
            ini_set('default_mimetype', '');
            return $response->withStatus(202)->withoutHeader('Content-Type');
        }
        return $response->withJson($answer, null, \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * POST mcp/upload: los archivos de un ticket. Las comprobaciones van en el orden del ADR 0102 §1, salvo que los archivos
     * van ANTES de la cuota (H767): un archivo rechazado no gasta cuota ni el ticket, que sigue vivo; el gasto es atómico.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function upload(Request $request, Response $response): Response
    {
        $response = self::privateHeaders($response);
        //Si algo lanza, el 500 dice si el ticket ya se gastó. Los pasos van aquí mismo: completeWithFiles() mira el llamante.
        $spent = false;
        try {
            //(a) La sesión del panel no vale: la página sube con credentials: 'omit'.
            if (SessionToken::getJWTReceived() !== '') {
                return self::sessionRejected($response);
            }
            //(b) El tope de texto de guardedForm(), y antes el de PHP: pasado post_max_size, PHP vacía el formulario entero.
            $form = self::uploadForm($request, $response);
            if ($form instanceof Response) {
                return $form;
            }
            //(c) El ticket por su secreto.
            $ticket = McpUploadTickets::findBySecret($form['fields'][self::TICKET_FIELD]);
            if ($ticket === null) {
                return self::ticketUnauthorized($response);
            }
            if ($ticket['status'] !== McpUploadTickets::STATUS_AWAITING) {
                return self::ticketGone($response, $ticket['status']);
            }
            //(d) Otra vez y en vivo: la clave, su dueño, sus revocaciones, la herramienta concedida hoy y, tras (e), la cuota.
            $live = self::liveTicketContext($ticket, $response);
            if ($live instanceof Response) {
                return $live;
            }
            //(e) Los archivos contra los campos de la puerta y el tope de la política, sin gastar el ticket.
            $filesProblem = self::filesProblem($ticket['tool'], $form['files']);
            if ($filesProblem !== null) {
                return $response->withJson(['success' => false, 'error' => self::ERROR_FILES_REJECTED, 'message' => $filesProblem['message'], 'ticketSpent' => false], $filesProblem['status']);
            }
            $quota = McpApiKeys::consumeQuota($live['keyId']);
            if ($quota !== null) {
                return self::quotaExceeded($response, $quota);
            }
            McpApiKeys::markUsed($live['keyId']);
            //(f) El gasto: una fila viva, una sola vez, con la clave aún viva.
            if (!McpUploadTickets::spend($ticket['id'])) {
                return self::ticketGone($response, McpUploadTickets::STATUS_COMPLETED);
            }
            $spent = true;
            //(g) La misma acción del panel, con las subidas de ESTA petición; directo desde aquí: la guarda mira el llamante.
            $result = ExternalServer::completeWithFiles($ticket['tool'], $ticket['arguments'], new UserDataPackage((int) $live['ownerRow']->id), $live['ownerRow'], $live['granted'], $live['keyId'], $form['files']);
            //(h) Sin redirect ni redirect_to: completeWithFiles() ya los quitó. ticketSpent: un 422 de aquí no admite reintento.
            return $response->withJson([
                'success' => $result['ok'],
                'ticketId' => $ticket['ticketId'],
                'ticketSpent' => true,
                'status' => $result['status'],
                'message' => $result['message'],
                'values' => (object) $result['values'],
            ], $result['ok'] ? 200 : 422, \JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            log_exception($e);
            return self::internalError($response, $spent);
        }
    }

    /**
     * POST mcp/upload/info: lo que la página necesita para pintar los campos de un ticket vivo, con el secreto en el campo
     * TICKET_FIELD (como el de la subida, nunca en la dirección). Ni gasta el ticket ni cuenta para la cuota.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function uploadInfo(Request $request, Response $response): Response
    {
        $response = self::privateHeaders($response);
        try {
            if (SessionToken::getJWTReceived() !== '') {
                return self::sessionRejected($response);
            }
            $form = self::uploadForm($request, $response);
            if ($form instanceof Response) {
                return $form;
            }
            if ($form['files'] !== []) {
                return self::rejection($response, 400, self::ERROR_BAD_FORM, McpProtocol::text('Esta dirección solo recibe el ticket, sin archivos.'));
            }
            $ticket = McpUploadTickets::findBySecret($form['fields'][self::TICKET_FIELD]);
            if ($ticket === null) {
                return self::ticketUnauthorized($response);
            }
            if ($ticket['status'] !== McpUploadTickets::STATUS_AWAITING) {
                return self::ticketGone($response, $ticket['status']);
            }
            $live = self::liveTicketContext($ticket, $response);
            if ($live instanceof Response) {
                return $live;
            }
            $expiresAt = strtotime($ticket['expiresAt']);
            $summaryRows = self::ticketSummaryRows($live['tool'], $ticket['arguments'], (int) $live['ownerRow']->id);
            return $response->withJson([
                'success' => true,
                'ticketId' => $ticket['ticketId'],
                'tool' => ['key' => $live['tool']->key(), 'title' => $live['tool']->title()],
                //`summary`, en texto, es contrato publicado: no cambia; la página usa `summaryRows`, con la etiqueta aparte.
                'summary' => self::summaryLines($summaryRows),
                'summaryRows' => $summaryRows,
                'fields' => McpUploadTickets::pageFields($live['tool']),
                'expiresAt' => $expiresAt !== false ? date('c', $expiresAt) : '',
                'ticketField' => self::TICKET_FIELD,
            ], 200, \JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Throwable $e) {
            log_exception($e);
            return self::internalError($response, null);
        }
    }

    /**
     * GET mcp/upload: la página para una persona. No lee nada del ticket: el secreto va en el fragmento, que no viaja, y
     * la página lo manda por POST a mcp/upload/info y a mcp/upload sin cookies.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function uploadPage(Request $request, Response $response): Response
    {
        $html = (new McpUploadPageView())->page((string) get_route(self::ROUTE_NAME_UPLOAD_INFO, [], true), McpUploadTickets::uploadUrl(), self::TICKET_FIELD);
        $response = self::privateHeaders($response)
            ->withHeader('Content-Security-Policy', self::UPLOAD_PAGE_CSP)
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Type', 'text/html; charset=UTF-8');
        $response->getBody()->write($html);
        return $response;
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
     * Las cabeceras de todo lo de la subida: nada se guarda en cachés, nada sale en el Referer y nada se indexa.
     *
     * @param Response $response
     * @return Response
     */
    private static function privateHeaders(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * El 401 de una petición de la subida que llega con la sesión del panel.
     *
     * @param Response $response
     * @return Response
     */
    private static function sessionRejected(Response $response): Response
    {
        return self::rejection($response, 401, self::ERROR_SESSION_NOT_ALLOWED, McpProtocol::text('Esta dirección no admite la sesión del panel: basta el ticket. Desde un navegador, sube sin enviar sus cookies.'));
    }

    /**
     * El formulario de la subida con sus defensas: el tope de PHP, el de texto de McpController::guardedForm() y solo el
     * campo TICKET_FIELD como texto. Devuelve la respuesta de rechazo, o los campos y los archivos.
     *
     * @param Request $request
     * @param Response $response
     * @return Response|array{fields:array{ticket:string},files:array<string,array{name:string,type:string,tmp_name:string,error:int,size:int}>}
     */
    private static function uploadForm(Request $request, Response $response): Response|array
    {
        if ($request->getQueryParams() !== []) {
            //Un secreto en la dirección ya está en los registros: su ticket se quema antes de rechazar.
            self::burnQuerySecrets($request->getQueryParams());
            return self::rejection($response, 400, self::ERROR_QUERY_NOT_ALLOWED, McpProtocol::text('Esta entrada no admite parámetros en la dirección.'));
        }
        $postMax = McpApiKeysPolicy::iniBytes('post_max_size');
        $length = $request->getHeaderLine('Content-Length');
        $multipart = mb_strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) === 'multipart/form-data';
        $parsed = $request->getParsedBody();
        $uploaded = $request->getUploadedFiles();
        //Sin Content-Length (troceado) PHP también vacía $_POST y $_FILES al pasar de post_max_size: no es un secreto fallido.
        $emptied = $multipart && ($parsed === null || $parsed === []) && $uploaded === [];
        if (($postMax > 0 && ctype_digit($length) && (int) $length > $postMax) || $emptied) {
            return self::rejection($response, 413, self::ERROR_PAYLOAD_TOO_LARGE, McpProtocol::text('La subida pasa del tamaño máximo que admite el servidor (${limit} en total).', ['${limit}' => McpRouteDispatcher::readableBytes($postMax)]));
        }
        //Archivos sin ningún campo de texto: getParsedBody() no es un arreglo, y sin el secreto es un ticket que no existe.
        if ($multipart && $parsed === null && $uploaded !== []) {
            return ['fields' => [self::TICKET_FIELD => ''], 'files' => []];
        }
        $form = McpController::guardedForm($request);
        if (is_int($form)) {
            return $form === 413
                ? self::rejection($response, 413, self::ERROR_PAYLOAD_TOO_LARGE, McpProtocol::text('El cuerpo pasa del tamaño máximo (${n} bytes).', ['${n}' => McpController::MAX_BODY_BYTES]))
                : self::rejection($response, $form, self::ERROR_FORBIDDEN, McpProtocol::text('Petición rechazada.'));
        }
        $fields = $form['fields'] ?? null;
        //Sin el campo del secreto sigue: es un ticket que no existe (401 con el freno), no un formulario mal hecho.
        if ($form === null || !is_array($fields) || array_diff(array_keys($fields), [self::TICKET_FIELD]) !== []) {
            return self::rejection($response, 400, self::ERROR_BAD_FORM, McpProtocol::text('El formulario tiene que ser multipart/form-data con el secreto del ticket en «${field}» y un archivo por campo, sin otros campos de texto.', ['${field}' => self::TICKET_FIELD]));
        }
        return ['fields' => [self::TICKET_FIELD => $fields[self::TICKET_FIELD] ?? ''], 'files' => $form['files']];
    }

    /**
     * Lo que se va a crear, como lo resume la tarjeta del asistente (Assistant::summary()), con los argumentos del ticket:
     * el resumen propio de la herramienta o, sin él, una fila por argumento con su etiqueta (la descripción, sin su punto
     * final), sin los sensibles (la página la abre quien tenga el enlace). Cada valor, recortado como en la tarjeta
     * (`value`: SUMMARY_VALUE_CHARS caracteres y SUMMARY_VALUE_LINES líneas), con `omitted`, los caracteres que faltan, para
     * que nada se recorte en silencio. Texto plano, con los saltos de línea de un argumento de varias líneas: la página lo
     * pinta con textContent.
     *
     * @param \PiecesPHP\Core\Mcp\McpTool $tool
     * @param array<mixed> $arguments
     * @param int $ownerId
     * @return list<array{label:string,value:string,omitted:int}>
     */
    private static function ticketSummaryRows(\PiecesPHP\Core\Mcp\McpTool $tool, array $arguments, int $ownerId): array
    {
        //Siempre, también con resumen propio: si este falla, Assistant::summary() cae al genérico con lo que reciba.
        $arguments = array_filter($arguments, fn(mixed $value, int|string $name): bool => !is_string($name) || (!in_array($name, $tool->sensitiveArguments(), true) && !\PiecesPHP\Core\Mcp\McpTool::isSensitiveName($name)), \ARRAY_FILTER_USE_BOTH);
        $rows = Assistant::summary($tool, $arguments, new UserDataPackage($ownerId));
        $labels = self::summaryFullLabels($tool, $arguments);
        $result = [];
        foreach ($rows as $index => $row) {
            //`value`, el recortado, nunca `full`: el enlace lo abre quien lo tenga. Tope de líneas por si llegan saltos (hoy summary() ya los acota).
            $value = $row['value'];
            $omitted = $row['omitted'];
            if (substr_count($value, "\n") >= Assistant::SUMMARY_VALUE_LINES) {
                $value = rtrim(implode("\n", array_slice(explode("\n", $value), 0, Assistant::SUMMARY_VALUE_LINES)), " \n");
                $omitted = mb_strlen($row['full']) - mb_strlen($value);
            }
            //El punto final se quita ANTES de recortar: recortada, la etiqueta perdería un punto que no era el final.
            $label = $row['label'];
            if ($label !== '') {
                $source = mb_strlen($label) >= Assistant::SUMMARY_VALUE_CHARS && isset($labels[$index]) ? $labels[$index] : $label;
                $label = rtrim(mb_substr((string) preg_replace('/\.$/u', '', rtrim($source)), 0, Assistant::SUMMARY_VALUE_CHARS));
            }
            $result[] = ['label' => $label, 'value' => $value, 'omitted' => max(0, $omitted)];
        }
        return $result;
    }

    /**
     * Las etiquetas de las filas genéricas de Assistant::summary() SIN recortar, en el mismo orden y neutralizadas igual:
     * la descripción de cada argumento pasada como valor (sin usuario, así que sin resumen propio), y su `full`.
     *
     * @param \PiecesPHP\Core\Mcp\McpTool $tool
     * @param array<mixed> $arguments Los ya filtrados
     * @return list<string>
     */
    private static function summaryFullLabels(\PiecesPHP\Core\Mcp\McpTool $tool, array $arguments): array
    {
        $properties = $tool->inputSchema()['properties'] ?? [];
        $descriptions = [];
        foreach (is_array($properties) ? $properties : [] as $name => $property) {
            if (!is_string($name) || !array_key_exists($name, $arguments)) {
                continue;
            }
            $label = is_array($property) && is_string($property['description'] ?? null) && trim($property['description']) !== '' ? $property['description'] : $name;
            //Sin saltos ni tabuladores, que la etiqueta tampoco lleva: así un argumento de varias líneas se neutraliza igual.
            $descriptions[$name] = str_replace(["\r", "\n", "\t"], '', $label);
        }
        return array_column(Assistant::summary($tool, $descriptions), 'full');
    }

    /**
     * `summary` de mcp/upload/info: cada fila como «etiqueta: valor», o solo el valor si no tiene etiqueta.
     *
     * @param list<array{label:string,value:string,omitted:int}> $rows
     * @return list<string>
     */
    private static function summaryLines(array $rows): array
    {
        return array_map(fn(array $row): string => $row['label'] !== '' ? $row['label'] . ': ' . $row['value'] : $row['value'], $rows);
    }

    /**
     * El 500 de un fallo inesperado (la base, sobre todo), ya anotado por quien lo captura, con la forma de los rechazos.
     *
     * @param Response $response
     * @param bool|null $ticketSpent En la subida, si el ticket ya se gastó; null fuera de ella
     * @return Response
     */
    private static function internalError(Response $response, ?bool $ticketSpent): Response
    {
        $body = ['success' => false, 'error' => self::ERROR_INTERNAL, 'message' => McpProtocol::text('La plataforma no pudo atender la petición. El error quedó en el registro de errores de la instalación.')];
        if ($ticketSpent !== null) {
            $body['ticketSpent'] = $ticketSpent;
        }
        return $response->withJson($body, 500);
    }

    /**
     * Quema los tickets vivos de los valores de la dirección que tienen la forma de un secreto.
     *
     * @param array<mixed> $query
     * @return void
     */
    private static function burnQuerySecrets(array $query): void
    {
        foreach ($query as $value) {
            if (is_array($value)) {
                self::burnQuerySecrets($value);
            } elseif (is_string($value) && preg_match(McpUploadTickets::SECRET_PATTERN, $value) === 1) {
                //RETORNO-IGNORADO: haya o no ticket vivo, la respuesta es el mismo 400.
                McpUploadTickets::burnBySecret($value);
            }
        }
    }

    /**
     * El 401 de un secreto que no casa con ningún ticket, con el freno por IP de la entrada: con la IP frenada, 429 sin
     * anotar; si no, se anota el fallo.
     *
     * @param Response $response
     * @return Response
     */
    private static function ticketUnauthorized(Response $response): Response
    {
        if (McpExternalAccess::ipLocked()) {
            return McpExternalAccess::lockedResponse($response);
        }
        McpExternalAccess::recordFailure(null);
        return self::rejection($response, 401, self::ERROR_UNAUTHORIZED, McpProtocol::text('Se necesita un ticket de subida válido.'));
    }

    /**
     * El 410 de un ticket que existe pero ya no espera archivos: quien lo dice tiene el secreto, así que no revela nada.
     *
     * @param Response $response
     * @param string $status McpUploadTickets::STATUS_*
     * @return Response
     */
    private static function ticketGone(Response $response, string $status): Response
    {
        return $status === McpUploadTickets::STATUS_EXPIRED
            ? self::rejection($response, 410, self::ERROR_TICKET_EXPIRED, McpProtocol::text('Este enlace de subida caducó: pide la acción otra vez para recibir uno nuevo.'))
            : self::rejection($response, 410, self::ERROR_TICKET_USED, McpProtocol::text('Este enlace de subida ya se usó: cada uno sirve una sola vez.'));
    }

    /**
     * Lo que server() comprueba con la clave, en vivo y para la clave del ticket: que siga viva, que su dueño siga pudiendo
     * usarla (el del ticket), que nació después de sus revocaciones y que la herramienta siga concedida hoy. Devuelve la
     * respuesta de rechazo o lo que hace falta para completar.
     *
     * @param array{id:int,ticketId:string,apiKey:int,owner:int,tool:string,arguments:array<mixed>,expiresAt:string,status:string} $ticket
     * @param Response $response
     * @return Response|array{keyId:int,ownerRow:\stdClass,granted:list<string>,tool:\PiecesPHP\Core\Mcp\McpTool}
     */
    private static function liveTicketContext(array $ticket, Response $response): Response|array
    {
        $key = McpApiKeys::liveById($ticket['apiKey']);
        $ownerRow = $key !== null && $key['owner'] === $ticket['owner'] ? McpExternalAccess::ownerRow($key['owner']) : null;
        if ($key === null || $ownerRow === null || !McpExternalAccess::keyOutlivesRevocations($ownerRow, $key['createdAt'])) {
            return self::rejection($response, 401, self::ERROR_UNAUTHORIZED, McpProtocol::text('La clave que pidió esta subida ya no es válida.'));
        }
        $granted = self::grantedTools($ownerRow, $key['tools']);
        $tool = McpToolRegistry::get($ticket['tool']);
        if ($tool === null || !in_array($ticket['tool'], $granted, true) || $tool->fileFields() === []) {
            return self::rejection($response, 403, self::ERROR_FORBIDDEN, McpProtocol::text('No se pudo hacer: no tienes permiso para esta acción o ahora no está disponible.'));
        }
        return ['keyId' => $key['id'], 'ownerRow' => $ownerRow, 'granted' => $granted, 'tool' => $tool];
    }

    /**
     * Por qué los archivos no valen para la puerta del ticket (los de McpRouteDispatcher::filesRejection() y el tope de la
     * política), con su código; null si valen.
     *
     * @param string $toolKey
     * @param array<string,array{name:string,type:string,tmp_name:string,error:int,size:int}> $files
     * @return array{status:int,message:string}|null
     */
    private static function filesProblem(string $toolKey, array $files): ?array
    {
        $tool = McpToolRegistry::get($toolKey);
        if ($tool === null) {
            return ['status' => 403, 'message' => McpProtocol::text('No se pudo hacer: no tienes permiso para esta acción o ahora no está disponible.')];
        }
        foreach (McpUploadTickets::pageFields($tool) as $field) {
            $file = $files[$field['name']] ?? null;
            if ($file !== null && $file['error'] !== \UPLOAD_ERR_NO_FILE && $file['size'] > $field['maxBytes']) {
                return ['status' => 413, 'message' => McpProtocol::text('El archivo «${label}» pasa del tamaño máximo (${limit}).', ['${label}' => $field['label'], '${limit}' => $field['maxText']])];
            }
        }
        $rejection = McpRouteDispatcher::filesRejection($tool, $files);
        return $rejection !== null ? ['status' => 422, 'message' => $rejection['message']] : null;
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
            new Route("{$startRoute}/" . self::UPLOAD_SEGMENT . '/info[/]', self::class . ':uploadInfo', self::ROUTE_NAME_UPLOAD_INFO, 'POST', false),
            new Route("{$startRoute}/" . self::UPLOAD_SEGMENT . '[/]', self::class . ':upload', self::ROUTE_NAME_UPLOAD, 'POST', false),
            new Route("{$startRoute}/" . self::UPLOAD_SEGMENT . '[/]', self::class . ':uploadPage', self::ROUTE_NAME_UPLOAD_PAGE, 'GET', false),
        ]);
        //En mantenimiento, a un programa se le responde en JSON. La página de subida no: la abre una persona.
        foreach ([self::ROUTE_NAME, self::ROUTE_NAME_OTHER_METHODS, self::ROUTE_NAME_UPLOAD_INFO, self::ROUTE_NAME_UPLOAD] as $dataRoute) {
            MaintenanceMode::registerDataRoute($dataRoute);
            Utf8InputMiddleware::answersMalformedJson($dataRoute);
        }
        return $group;
    }
}
