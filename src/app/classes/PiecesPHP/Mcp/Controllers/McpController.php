<?php

/**
 * McpController.php
 */

namespace PiecesPHP\Mcp\Controllers;

use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Mcp\PanelServer;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Mcp\Assistant;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\UserSystem\UserTypes;

/**
 * McpController - Las rutas del servidor MCP del panel y del asistente (ADR 0075), con la sesión del usuario.
 *
 * Solo POST con un mensaje JSON-RPC 2.0 (MCP 2025-06-18 no admite lotes). Un Origin de otro dominio no pasa: la cookie
 * de sesión viaja en las peticiones de otro sitio que la política SameSite deja pasar, y esto responde datos del usuario.
 * La confirmación acepta además multipart/form-data, para los archivos de una puerta (ADR 0097 §5), con las mismas defensas.
 *
 * @package     PiecesPHP\Mcp\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpController extends AdminPanelController
{
    use ControllerRoutingTrait;

    const LANG_GROUP = McpLang::LANG_GROUP;

    /**
     * El cuerpo más grande que se lee, en bytes (64 KiB): un mensaje MCP es pequeño.
     */
    const MAX_BODY_BYTES = 65536;

    /**
     * @var string
     */
    protected static $URLDirectory = 'mcp';

    /**
     * @var string
     */
    protected static $baseRouteName = 'mcp';

    /**
     * POST: un mensaje JSON-RPC 2.0, respondido por PanelServer con el usuario de la sesión.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function server(Request $request, Response $response): Response
    {
        $body = self::guardedBody($request);
        if (is_int($body)) {
            return $response->withStatus($body);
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
        $answer = PanelServer::handle($body['decoded'], getLoggedFrameworkUserOrFail());
        if ($answer === null) {
            return $response->withStatus(202);
        }
        return $response->withJson($answer);
    }

    /**
     * POST: una pregunta al asistente del panel, {question: string, history?: list}. Responde lo que da Assistant::reply().
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function ask(Request $request, Response $response): Response
    {
        $body = self::guardedBody($request);
        if (is_int($body)) {
            return $response->withStatus($body);
        }
        $decoded = $body['valid'] && !$body['batch'] && is_array($body['decoded']) ? $body['decoded'] : null;
        if ($decoded === null || !is_string($decoded['question'] ?? null)) {
            return $response->withJson(['ok' => false, 'error' => McpProtocol::text('El cuerpo tiene que ser un objeto JSON con la pregunta en «question».')], 400);
        }
        $history = is_array($decoded['history'] ?? null) ? $decoded['history'] : [];
        //La respuesta del proveedor puede traer bytes que no son UTF-8: se sustituyen en vez de fallar al codificar.
        return $response->withJson(Assistant::reply(getLoggedFrameworkUserOrFail(), $decoded['question'], $history), null, \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * POST: la respuesta de la persona a una acción pendiente del asistente, {token, decision: yes|no, tool, arguments}.
     * Responde lo que da Assistant::confirmPending().
     *
     * En multipart/form-data, los mismos cuatro como campos de texto (arguments, su JSON) y un archivo por campo de la
     * puerta, con el nombre del campo; los archivos solo cuentan con «yes». Un archivo en una lista (`campo[]`) no se
     * admite. Qué campos valen, su extensión, su tamaño y que sean subidas reales lo comprueba el despachador.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function confirmPending(Request $request, Response $response): Response
    {
        if (self::contentType($request) === 'multipart/form-data') {
            $form = self::guardedForm($request);
            if (is_int($form)) {
                return $response->withStatus($form);
            }
            $fields = $form['fields'] ?? [];
            $arguments = is_string($fields['arguments'] ?? null) ? json_decode($fields['arguments'], true) : null;
            if ($form === null || !is_string($fields['token'] ?? null) || !is_string($fields['decision'] ?? null) || !is_string($fields['tool'] ?? null) || !is_array($arguments)) {
                return $response->withJson(['ok' => false, 'error' => McpProtocol::text('El cuerpo tiene que ser un objeto JSON con «token», «decision», «tool» y «arguments».')], 400);
            }
            $files = $fields['decision'] === Assistant::DECISION_YES ? $form['files'] : [];
            return $response->withJson(Assistant::confirmPending(getLoggedFrameworkUserOrFail(), $fields['token'], $fields['decision'], $fields['tool'], $arguments, $files), null, \JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $body = self::guardedBody($request);
        if (is_int($body)) {
            return $response->withStatus($body);
        }
        $decoded = $body['valid'] && !$body['batch'] && is_array($body['decoded']) ? $body['decoded'] : null;
        if ($decoded === null || !is_string($decoded['token'] ?? null) || !is_string($decoded['decision'] ?? null) || !is_string($decoded['tool'] ?? null) || !is_array($decoded['arguments'] ?? null)) {
            return $response->withJson(['ok' => false, 'error' => McpProtocol::text('El cuerpo tiene que ser un objeto JSON con «token», «decision», «tool» y «arguments».')], 400);
        }
        return $response->withJson(Assistant::confirmPending(getLoggedFrameworkUserOrFail(), $decoded['token'], $decoded['decision'], $decoded['tool'], $decoded['arguments']), null, \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Las defensas comunes de las tres rutas: el mismo origen (también por Sec-Fetch-Site y sin «Origin: null»), JSON y
     * como mucho MAX_BODY_BYTES. Devuelve el código HTTP con que rechazar, o el cuerpo decodificado una sola vez. La usa
     * también la entrada externa (McpExternalController), después de sus propias comprobaciones.
     *
     * @internal
     * @param Request $request
     * @return int|array{valid:bool,batch:bool,decoded:mixed}
     */
    public static function guardedBody(Request $request): int|array
    {
        $rejection = self::originRejection($request);
        if ($rejection !== null) {
            return $rejection;
        }
        if (self::contentType($request) !== 'application/json') {
            return 415;
        }
        $raw = (string) $request->getBody();
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return 413;
        }
        $decoded = json_decode($raw, true);
        //Decodificado a array, «{}» y «[]» dan lo mismo: el lote se reconoce por su primer carácter.
        return ['valid' => json_last_error() === \JSON_ERROR_NONE, 'batch' => str_starts_with(ltrim($raw), '['), 'decoded' => $decoded];
    }

    /**
     * Las defensas de la confirmación en multipart/form-data: las de origen de guardedBody(), y como mucho MAX_BODY_BYTES
     * en lo que no es archivo (los archivos tienen su tope en la puerta). Devuelve el código HTTP con que rechazar, null si
     * el formulario no tiene la forma (un campo que no es texto, un archivo en una lista), o sus campos y sus archivos
     * como en $_FILES. La usa también la subida de los tickets de la entrada externa (McpExternalController::upload()).
     *
     * @internal
     * @param Request $request
     * @return int|array{fields:array<string,string>,files:array<string,array{name:string,type:string,tmp_name:string,error:int,size:int}>}|null
     */
    public static function guardedForm(Request $request): int|array|null
    {
        $rejection = self::originRejection($request);
        if ($rejection !== null) {
            return $rejection;
        }
        $parsed = $request->getParsedBody();
        if (!is_array($parsed)) {
            return null;
        }
        $fields = [];
        $bytes = 0;
        foreach ($parsed as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                return null;
            }
            $bytes += strlen($name) + strlen($value);
            $fields[$name] = $value;
        }
        if ($bytes > self::MAX_BODY_BYTES) {
            return 413;
        }
        $files = [];
        foreach ($request->getUploadedFiles() as $name => $file) {
            if (!is_string($name) || !$file instanceof \Slim\Psr7\UploadedFile) {
                return null;
            }
            $files[$name] = [
                'name' => (string) $file->getClientFilename(),
                'type' => (string) $file->getClientMediaType(),
                'tmp_name' => $file->getFilePath(),
                'error' => $file->getError(),
                'size' => (int) $file->getSize(),
            ];
        }
        return ['fields' => $fields, 'files' => $files];
    }

    /**
     * El código con que rechazar una petición de otro origen; null si es del mismo.
     *
     * @param Request $request
     * @return int|null
     */
    private static function originRejection(Request $request): ?int
    {
        $origin = $request->getHeaderLine('Origin');
        $fetchSite = $request->getHeaderLine('Sec-Fetch-Site');
        //«Origin: null» lo manda un origen opaco (un iframe con sandbox, un archivo local), y requestIsSameDomain() lo
        //dejaría pasar por el Referer. Sec-Fetch-Site lo pone el navegador y la página no lo puede falsear.
        if (mb_strtolower(trim($origin)) === 'null' || ($fetchSite !== '' && mb_strtolower(trim($fetchSite)) !== 'same-origin')) {
            return 403;
        }
        if ($origin !== '' && !requestIsSameDomain()) {
            return 403;
        }
        return null;
    }

    /**
     * @param Request $request
     * @return string El tipo de la cabecera Content-Type, sin parámetros y en minúsculas
     */
    private static function contentType(Request $request): string
    {
        return mb_strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $startRoute = (last_char($group->getGroupSegment()) == '/' ? '' : '/') . self::$URLDirectory;
        $allRoles = UserTypes::codes();
        $group->register([
            new Route("{$startRoute}[/]", self::class . ':server', self::$baseRouteName . '-panel-server', 'POST', true, null, $allRoles),
            new Route((last_char($group->getGroupSegment()) == '/' ? '' : '/') . 'assistant[/]', self::class . ':ask', self::$baseRouteName . '-assistant-ask', 'POST', true, null, $allRoles),
            new Route((last_char($group->getGroupSegment()) == '/' ? '' : '/') . 'assistant/confirm[/]', self::class . ':confirmPending', self::$baseRouteName . '-assistant-confirm', 'POST', true, null, $allRoles),
        ]);
        foreach (['-panel-server', '-assistant-ask', '-assistant-confirm'] as $suffix) {
            Utf8InputMiddleware::answersMalformedJson(self::$baseRouteName . $suffix);
        }
        return $group;
    }
}
