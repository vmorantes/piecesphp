<?php

/**
 * McpApiKeysMineController.php
 */

namespace PiecesPHP\Mcp\Controllers;

use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\AdminPanel\Controllers\HelperController;
use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Utilities\Helpers\StatusLabel;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\Mcp\McpApiKeysPolicy;
use PiecesPHP\Mcp\McpLang;
use PiecesPHP\Mcp\McpReauth;
use PiecesPHP\Mcp\McpRoutes;
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\Authentication\OTPHandler;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserTypes;

/**
 * McpApiKeysMineController - Las claves de API de cada persona (ADR 0097, E2b): crear una y revocar las suyas, desde
 * Mi espacio › Seguridad. Nadie crea ni revoca aquí claves de otro, y no suplantando.
 *
 * @package     PiecesPHP\Mcp\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpApiKeysMineController extends AdminPanelController
{
    use ControllerRoutingTrait;

    const LANG_GROUP = McpLang::LANG_GROUP;

    /**
     * @var string
     */
    protected static $URLDirectory = 'api-keys/mine';

    /**
     * @var string
     */
    protected static $baseRouteName = 'api-keys-mine';

    /**
     * Crea una clave del usuario de la sesión y devuelve el secreto, la única vez que sale del servidor.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function add(Request $request, Response $response): Response
    {
        $user = getLoggedFrameworkUserOrFail();
        if (!McpApiKeys::tableExists()) {
            return self::unavailable($response);
        }
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $label = is_string($body['label'] ?? null) ? $body['label'] : '';
        $tools = is_array($body['tools'] ?? null) ? array_values($body['tools']) : [];
        $expiresAt = self::parseDate($body['expiresAt'] ?? null);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $totp = is_string($body['totp'] ?? null) ? $body['totp'] : '';

        //Antes de emitir y fuera de transacción: issue() no se llama dentro de una.
        $problem = McpReauth::problem($user, $password, $totp);
        if ($problem !== null) {
            return self::rejected($response, $problem);
        }
        try {
            $issued = McpApiKeys::issue((int) $user->id, $label, $tools, $expiresAt);
        } catch (\InvalidArgumentException $exception) {
            /** @var \InvalidArgumentException $exception */
            return self::rejected($response, $exception->getMessage());
        }
        return $response->withHeader('Cache-Control', 'no-store')->withJson([
            'success' => true,
            'name' => __(self::LANG_GROUP, 'Crear clave'),
            'message' => __(self::LANG_GROUP, 'Clave creada. Cópiala ahora: no se volverá a mostrar.'),
            'values' => [
                'id' => $issued['id'],
                'key' => $issued['key'],
            ],
        ]);
    }

    /**
     * Revoca una clave viva del usuario de la sesión. La de otro, o una que no existe, responde igual: 404.
     *
     * @param Request $request
     * @param Response $response
     * @param array<string,mixed> $args
     * @return Response
     */
    public function revoke(Request $request, Response $response, array $args = []): Response
    {
        $user = getLoggedFrameworkUserOrFail();
        if (!McpApiKeys::tableExists()) {
            return self::unavailable($response);
        }
        $id = $args['id'] ?? null;
        $valid = is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/', $id) === 1;
        if (!$valid || !McpApiKeys::revokeOwn((int) $id, (int) $user->id)) {
            return $response->withStatus(404)->withJson([
                'success' => false,
                'name' => __(self::LANG_GROUP, 'Revocar clave'),
                'message' => __(self::LANG_GROUP, 'No existe esa clave, o ya no está viva.'),
            ]);
        }
        return $response->withJson([
            'success' => true,
            'name' => __(self::LANG_GROUP, 'Revocar clave'),
            'message' => __(self::LANG_GROUP, 'La clave quedó revocada: ya no da acceso.'),
        ]);
    }

    /**
     * Las claves del usuario y el formulario para crear una, para la pestaña «Claves de API» de Mi espacio › Seguridad.
     * Vacío con el módulo apagado o sin la tabla.
     *
     * @param UserDataPackage $user
     * @return string
     */
    public static function myKeysHTML(UserDataPackage $user): string
    {
        if (!McpRoutes::ENABLE || !McpApiKeys::tableExists()) {
            return '';
        }
        $userID = (int) $user->id;
        $canCreate = self::allowedRoute('actions-add');
        $now = time();
        $rows = [];
        foreach (McpApiKeys::ownedBy($userID) as $row) {
            $status = McpApiKeys::status($row, $now);
            $id = (int) $row['id'];
            $usage = $status === McpApiKeys::STATUS_LIVE ? McpApiKeys::usage($id, $now) : null;
            $rows[] = [
                'id' => $id,
                'label' => (string) $row['label'],
                'prefix' => McpApiKeys::PREFIX . (string) $row['selector'] . '_…',
                'tools' => self::toolTitles($row['tools'] ?? []),
                'status' => self::statusHTML($status),
                'live' => $status === McpApiKeys::STATUS_LIVE,
                'expiresAt' => self::timeHTML($row['expiresAt'] ?? null),
                'lastUsedAt' => self::timeHTML($row['lastUsedAt'] ?? null),
                'lastUsedIp' => (string) ($row['lastUsedIp'] ?? ''),
                'usedToday' => $usage !== null ? (int) $usage['day'] : null,
                'revokeURL' => $status === McpApiKeys::STATUS_LIVE ? self::routeName('actions-revoke', ['id' => $id]) : '',
            ];
        }
        $tools = [];
        if ($canCreate) {
            foreach (McpApiKeys::grantableTools((int) $user->type) as $tool) {
                $tools[] = ['key' => $tool->key(), 'title' => $tool->title(), 'description' => $tool->description(), 'writes' => $tool->writes()];
            }
        }
        add_global_asset(McpRoutes::staticRoute('js/api-keys-mine.js'), 'js');
        return (string) (new HelperController())->setInstanceViewDir(__DIR__ . '/../Views/')->render('api-keys/mine', [
            'langGroup' => self::LANG_GROUP,
            'rows' => $rows,
            'canCreate' => $canCreate,
            'addURL' => $canCreate ? self::routeName('actions-add') : '',
            'tools' => $tools,
            'twoFactor' => OTPHandler::isEnabled2FA($userID) && OTPHandler::wasViewedCurrentUserQRData($userID),
            'endpoint' => (string) get_route(McpExternalController::ROUTE_NAME, [], true),
            'labelMaxLength' => McpApiKeys::LABEL_MAX_LENGTH,
            'maxCallsPerDay' => McpApiKeys::MAX_CALLS_PER_DAY,
        ], false);
    }

    /**
     * La fecha del calendario del panel (d-m-Y) o la ISO (Y-m-d), al final de ese día en hora local; null si no es una
     * fecha real de cuatro cifras de año: issue() la rechaza con su mensaje y la base nunca ve un año que no cabe.
     *
     * @param mixed $value
     * @return \DateTimeImmutable|null
     */
    protected static function parseDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        $format = match (true) {
            preg_match('/^\d{2}-\d{2}-\d{4}$/D', $value) === 1 => '!d-m-Y',
            preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 => '!Y-m-d',
            default => null,
        };
        if ($format === null) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat($format, $value);
        //createFromFormat() acepta el 31-02 y lo desborda a marzo: se compara con lo escrito.
        if ($date === false || $date->format(ltrim($format, '!')) !== $value) {
            return null;
        }
        return $date->setTime(23, 59, 59);
    }

    /**
     * @param mixed $tools La columna tal como venga: el JSON guardado o la lista ya decodificada
     * @return list<string>
     */
    protected static function toolTitles(mixed $tools): array
    {
        if (is_string($tools)) {
            $tools = json_decode($tools, true);
        }
        $titles = [];
        foreach (is_array($tools) ? $tools : [] as $key) {
            if (!is_string($key)) {
                continue;
            }
            $tool = McpToolRegistry::get($key);
            $titles[] = $tool !== null ? $tool->title() : $key;
        }
        return $titles;
    }

    /**
     * @param string $status McpApiKeys::STATUS_*
     * @return string
     */
    protected static function statusHTML(string $status): string
    {
        return match ($status) {
            McpApiKeys::STATUS_LIVE => StatusLabel::html(__(self::LANG_GROUP, 'Viva'), StatusLabel::POSITIVE),
            McpApiKeys::STATUS_EXPIRED => StatusLabel::html(__(self::LANG_GROUP, 'Caducada'), StatusLabel::WARNING),
            default => StatusLabel::html(__(self::LANG_GROUP, 'Revocada'), StatusLabel::NEGATIVE),
        };
    }

    /**
     * La fecha en `<time>`, ya escapada; vacía si no hay.
     *
     * @param mixed $date
     * @return string
     */
    protected static function timeHTML(mixed $date): string
    {
        $time = is_string($date) && $date !== '' ? strtotime($date) : false;
        if ($time === false) {
            return '';
        }
        return '<time datetime="' . escape_html(date('Y-m-d\TH:i', $time)) . '">' . escape_html(date('d-m-Y H:i', $time)) . '</time>';
    }

    /**
     * @param Response $response
     * @param string $message
     * @return Response
     */
    protected static function rejected(Response $response, string $message): Response
    {
        return $response->withStatus(400)->withHeader('Cache-Control', 'no-store')->withJson([
            'success' => false,
            'name' => __(self::LANG_GROUP, 'Crear clave'),
            'message' => $message,
        ]);
    }

    /**
     * @param Response $response
     * @return Response
     */
    protected static function unavailable(Response $response): Response
    {
        return $response->withStatus(404)->withJson([
            'success' => false,
            'name' => __(self::LANG_GROUP, 'Claves de API'),
            'message' => __(self::LANG_GROUP, 'Las claves de API no están disponibles: falta su tabla en la base de datos.'),
        ]);
    }

    /**
     * Estrecha lo que conceden los roles: suplantando no se toca ninguna clave, y crear exige que la política deje al tipo.
     *
     * @param string $name
     * @param string $route
     * @param array $params
     * @return bool
     */
    protected static function _allowedRoute(string $name, string $route, array $params = [])
    {
        if (Impersonation::isImpersonating()) {
            return false;
        }
        if ($name === 'actions-add') {
            $user = getLoggedFrameworkUser();
            return $user !== null && McpApiKeysPolicy::canCreate((int) $user->type);
        }
        return true;
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $startRoute = (last_char($group->getGroupSegment()) == '/' ? '' : '/') . self::$URLDirectory;
        $allRoles = UserTypes::codes();
        Utf8InputMiddleware::passwordFields(self::$baseRouteName . '-actions-add', ['password']);
        $group->register([
            new Route("{$startRoute}/action/add[/]", self::class . ':add', self::$baseRouteName . '-actions-add', 'POST', true, null, $allRoles),
            new Route("{$startRoute}/action/revoke/{id}[/]", self::class . ':revoke', self::$baseRouteName . '-actions-revoke', 'POST', true, null, $allRoles),
        ]);
        $group->addMiddleware(function (Request $request, $handler) {
            return (new DefaultAccessControlModules(self::$baseRouteName . '-', function (string $name, array $params) {
                return self::routeName($name, $params);
            }))->getResponse($request, $handler);
        });
        return $group;
    }
}
