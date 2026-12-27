<?php

/**
 * Utf8InputMiddleware.php
 */

namespace PiecesPHP\Core\Http;

use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\TerminalData;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Utf8InputMiddleware - Una petición que envía datos con un texto que no es UTF-8 se rechaza con 400, sin llegar al
 * controlador.
 *
 * Mira el cuerpo ya analizado, la consulta y los parámetros de ruta, valores y claves, a cualquier profundidad. No mira las
 * visitas (GET, HEAD y OPTIONS, aunque traigan cuerpo), los archivos subidos, las cabeceras ni las cookies. Un JSON con bytes
 * que no son UTF-8 no se puede analizar y llegaría como un cuerpo vacío: se rechaza igual, mirando el cuerpo crudo.
 *
 * Se registra ANTES que el que analiza el cuerpo (el último registrado corre primero): así corre después de él y de la
 * sesión, el mantenimiento y los permisos. DEVUELVE la respuesta en vez de lanzar: no es un error de la aplicación.
 *
 * @package     PiecesPHP\Core\Http
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class Utf8InputMiddleware implements MiddlewareInterface
{
    const LANG_GROUP = 'page400';

    const ERROR_CODE = 'INVALID_TEXT_ENCODING';

    const VIEW = 'pages/400';

    /**
     * Los métodos que no envían datos.
     */
    const METHODS_NOT_CHECKED = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Los campos de contraseña de cada ruta, por su nombre.
     *
     * @var array<string,array{compared:string[],new:string[]}>
     */
    private static array $passwordFields = [];

    /**
     * Las rutas que leen el cuerpo crudo y contestan ellas a uno que no se puede analizar, por su nombre.
     *
     * @var array<string,true>
     */
    private static array $rawBodyRoutes = [];

    /**
     * Declara los campos de contraseña de una ruta, en el primer nivel del cuerpo. Lo llama el módulo donde registra sus
     * rutas.
     *
     * Las que se COMPARAN con una guardada no se miran: una contraseña se guarda byte a byte, y la cuenta que ya tenga una
     * que no es UTF-8 tiene que poder entrar. Las NUEVAS se rechazan, con un mensaje que dice que es la contraseña.
     *
     * @param string $routeName
     * @param string[] $compared
     * @param string[] $new
     * @return void
     */
    public static function passwordFields(string $routeName, array $compared, array $new = []): void
    {
        self::$passwordFields[$routeName] = ['compared' => $compared, 'new' => $new];
    }

    /**
     * Declara una ruta que lee el cuerpo crudo y responde en su propio protocolo a un JSON que no se puede analizar (JSON-RPC):
     * ese caso se le deja a ella. Lo demás se mira igual. Lo llama el módulo donde registra sus rutas.
     *
     * @param string $routeName
     * @return void
     */
    public static function answersMalformedJson(string $routeName): void
    {
        self::$rawBodyRoutes[$routeName] = true;
    }

    /**
     * Lo declarado con passwordFields(), por nombre de ruta.
     *
     * @return array<string,array{compared:string[],new:string[]}>
     */
    public static function declaredPasswordFields(): array
    {
        return self::$passwordFields;
    }

    /**
     * El primer campo con un texto (valor o clave) que no es UTF-8.
     *
     * @param array<mixed> $data
     * @param string[] $exceptFields Campos del primer nivel que no se miran si son un texto
     * @return string|null null si todo es legible; '' si el nombre del campo tampoco se puede decir
     */
    public static function firstInvalid(array $data, array $exceptFields = []): ?string
    {
        foreach ($exceptFields as $field) {
            if (is_string($data[$field] ?? null)) {
                unset($data[$field]);
            }
        }
        //De una vez y en C, claves incluidas: lo normal es que todo valga.
        if (mb_check_encoding($data, 'UTF-8')) {
            return null;
        }
        foreach ($data as $key => $value) {
            //Un objeto (un cuerpo XML) no se mira: su analizador ya entrega UTF-8.
            if (!is_object($value) && !mb_check_encoding([$key => $value], 'UTF-8') && self::hasInvalid([$key => $value])) {
                return preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', (string) $key) === 1 ? (string) $key : '';
            }
        }
        return null;
    }

    /**
     * El mensaje para quien envió la petición. Nunca lleva el valor.
     *
     * @param bool $isNewPassword
     * @return string
     */
    public static function message(bool $isNewPassword = false): string
    {
        return $isNewPassword
            ? __(self::LANG_GROUP, 'La contraseña tiene un carácter que no se puede leer. Escríbela de nuevo.')
            : __(self::LANG_GROUP, 'Hay un texto que no se puede leer. Revísalo y vuelve a enviarlo.');
    }

    /**
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$request instanceof RequestRoute || in_array(mb_strtoupper($request->getMethod()), self::METHODS_NOT_CHECKED, true)) {
            return $handler->handle($request);
        }

        $route = $request->getRoute();
        $routeName = $route !== null ? (string) $route->getName() : '';
        $passwords = self::$passwordFields[$routeName] ?? ['compared' => [], 'new' => []];

        $parsedBody = $request->getParsedBody();
        $body = is_array($parsedBody) ? $parsedBody : [];
        //$_POST y $_GET también: hay código que los lee, y no siempre son lo mismo que lo que analizó la petición.
        $bodyField = self::firstInvalid($body, $passwords['compared'])
            ?? ($_POST !== $body ? self::firstInvalid($_POST, $passwords['compared']) : null);
        $query = $request->getQueryParams();
        $otherField = self::firstInvalid($route !== null ? $route->getArguments() : [])
            ?? self::firstInvalid($query)
            ?? ($_GET !== $query ? self::firstInvalid($_GET) : null);

        if ($bodyField === null && $otherField === null && !($parsedBody === null && !isset(self::$rawBodyRoutes[$routeName]) && self::isUnreadableJson($request))) {
            return $handler->handle($request);
        }
        return self::rejection($request, $routeName, (string) $bodyField, in_array($bodyField, $passwords['new'], true));
    }

    /**
     * El 400: JSON a quien pide o envía datos, con el criterio del mantenimiento, y la página de error a lo demás.
     *
     * @param RequestRoute $request
     * @param string $routeName
     * @param string $field Solo un campo del cuerpo; '' si no se dice
     * @param bool $isNewPassword
     * @return ResponseRoute
     */
    private static function rejection(RequestRoute $request, string $routeName, string $field, bool $isNewPassword): ResponseRoute
    {
        $response = (new ResponseRoute())->withStatus(400);
        $message = self::message($isNewPassword);
        $wantsData = $request->isXhr()
            || mb_strtolower($request->getHeaderLine('Accept')) === 'application/json'
            || self::sendsJson($request)
            || MaintenanceMode::answersData($routeName)
            || TerminalData::getInstance()->isTerminal();

        if ($wantsData) {
            return $response->withJson([
                'success' => false,
                'error' => self::ERROR_CODE,
                'message' => $message,
            ] + ($field !== '' ? ['field' => $field] : []));
        }

        //Al cuerpo, nunca con eco: una página mayor que el búfer de salida enviaría las cabeceras con 200.
        $response->getBody()->write((string) (new BaseController(false))->render(self::VIEW, ['message' => $message, 'field' => $field], false));
        return $response;
    }

    /**
     * El mismo criterio que el analizador del cuerpo: application/json o un tipo terminado en «+json».
     *
     * @param RequestRoute $request
     * @return bool
     */
    private static function sendsJson(RequestRoute $request): bool
    {
        $type = mb_strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
        return $type === 'application/json' || str_ends_with($type, '+json');
    }

    /**
     * Si el cuerpo es un JSON que no se pudo analizar por traer bytes que no son UTF-8. Solo se llama sin cuerpo analizado: uno
     * bueno no se lee otra vez.
     *
     * @param RequestRoute $request
     * @return bool
     */
    private static function isUnreadableJson(RequestRoute $request): bool
    {
        //Convertido a texto y no con read(): el flujo guarda una copia de lo leído, y read() la escribiría dos veces.
        return self::sendsJson($request) && !mb_check_encoding((string) $request->getBody(), 'UTF-8');
    }

    /**
     * Si hay un texto o una clave que no es UTF-8, a cualquier profundidad y sin mirar los objetos.
     *
     * @param array<mixed> $data
     * @return bool
     */
    private static function hasInvalid(array $data): bool
    {
        foreach ($data as $key => $value) {
            if (!mb_check_encoding((string) $key, 'UTF-8')
                || (is_string($value) && !mb_check_encoding($value, 'UTF-8'))
                || (is_array($value) && self::hasInvalid($value))) {
                return true;
            }
        }
        return false;
    }
}
