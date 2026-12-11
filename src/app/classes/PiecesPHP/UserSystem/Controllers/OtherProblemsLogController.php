<?php

/**
 * OtherProblemsLogController.php
 */

namespace PiecesPHP\UserSystem\Controllers;

use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Utilities\Helpers\DataTablesHelper;
use PiecesPHP\Core\Utilities\Helpers\StatusLabel;
use PiecesPHP\Logs\LogTab;
use PiecesPHP\Logs\LogTabRegistry;
use PiecesPHP\SystemStatus\SystemAlert;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\UserSystem\ORM\TicketsLogModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserSystemFeaturesLang;
use PiecesPHP\UserSystem\UserSystemFeaturesRoutes;

/**
 * OtherProblemsLogController - Los mensajes de «Otros problemas» de la pantalla de acceso: su pestaña de solo lectura en
 * Registros y el aviso de que no llegan a nadie (H656).
 *
 * @package     PiecesPHP\UserSystem\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class OtherProblemsLogController extends AdminPanelController
{
    use ControllerRoutingTrait;

    const LANG_GROUP = UserSystemFeaturesLang::LANG_GROUP;

    const TAB = 'other-problems';

    const ALERT_NO_DESTINATION = 'other-problems-no-destination';

    //La pantalla donde se configura osTicket (Configuración › Integraciones › OsTicket).
    const FIX_ROUTE = 'configurations-integrations-osticket';

    //Por encima, el mensaje sale recortado y entero en «Ver más».
    const SHORT_MESSAGE_LENGTH = 200;

    const ROLES = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];

    /**
     * @var string
     */
    protected static $URLDirectory = 'other-problems-log';

    /**
     * @var string
     */
    protected static $baseRouteName = 'other-problems-log';

    /**
     * @var bool
     */
    private static $alertRegistered = false;

    /**
     * Las filas de «otros problemas», de la más nueva a la más vieja. Solo lectura; todo lo que sale, escapado.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTables(Request $request, Response $response)
    {
        $table = (new TicketsLogModel())->getModel()->getTable();
        $where = [];
        foreach (self::logTypes() as $type) {
            $where[] = new WhereItem("{$table}.type", WhereItem::EQUAL_OPERATOR, $type, WhereItem::OR_OPERATOR);
        }

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([
            'where_segment' => new WhereSegment($where),
            'select_fields' => [
                "{$table}.id",
                "{$table}.created",
                "{$table}.name",
                "{$table}.email",
                "{$table}.message",
                "{$table}.information",
            ],
            'columns_order' => ['created', 'name', 'email', 'message'],
            'custom_order' => ['id' => 'DESC'],
            'mapper' => new TicketsLogModel(),
            'request' => $request,
            'on_set_data' => fn($e): array => self::row($e),
        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * Las celdas de una fila: fecha, nombre, correo, mensaje, si se envió e IP.
     *
     * @param object $e
     * @return string[]
     */
    public static function row(object $e): array
    {
        $information = $e->information ?? null;
        if (is_string($information)) {
            $information = json_decode($information, true);
        }
        $information = is_object($information) ? (array) $information : (is_array($information) ? $information : []);
        $sent = ($information['email_sended'] ?? false) === true;
        $ip = is_string($information['ip'] ?? null) ? $information['ip'] : '';
        $created = $e->created ?? null;
        $created = $created instanceof \DateTime ? $created->format('d-m-Y H:i:s') : (is_string($created) && strtotime($created) !== false ? date('d-m-Y H:i:s', (int) strtotime($created)) : '');
        return [
            escape_html($created),
            escape_html(is_string($e->name ?? null) ? $e->name : ''),
            escape_html(is_string($e->email ?? null) ? $e->email : ''),
            self::messageCell(is_string($e->message ?? null) ? $e->message : ''),
            $sent ? StatusLabel::html(__(self::LANG_GROUP, 'Enviado'), StatusLabel::POSITIVE) : StatusLabel::html(__(self::LANG_GROUP, 'Sin enviar'), StatusLabel::WARNING),
            escape_html($ip),
        ];
    }

    /**
     * El mensaje como texto: entero si es corto; si no, recortado y entero al desplegar «Ver más».
     *
     * @param string $message
     * @return string
     */
    public static function messageCell(string $message): string
    {
        if (mb_strlen($message) <= self::SHORT_MESSAGE_LENGTH) {
            return '<span class="other-problems-message">' . escape_html($message) . '</span>';
        }
        $short = rtrim(mb_substr($message, 0, self::SHORT_MESSAGE_LENGTH)) . '…';
        return '<details class="other-problems-message"><summary>' . escape_html($short) . ' <strong>' . escape_html(__(self::LANG_GROUP, 'Ver más')) . '</strong></summary>'
            . '<p>' . escape_html($message) . '</p></details>';
    }

    /**
     * El tipo con que se guardan las filas, en cada idioma permitido: se guarda traducido al idioma de quien escribe.
     *
     * @return string[]
     */
    public static function logTypes(): array
    {
        $types = [UserProblemsController::OTHER_PROBLEMS_LOG_TYPE];
        foreach (Config::get_allowed_langs() as $lang) {
            //El grupo entero y no el mensaje: con el mensaje, en local se anotaría como faltante en cada idioma sin él.
            $group = lang(UserProblemsController::LANG_GROUP, null, (string) $lang);
            $translated = is_array($group) ? ($group[UserProblemsController::OTHER_PROBLEMS_LOG_TYPE] ?? null) : null;
            if (is_string($translated) && $translated !== '') {
                $types[] = $translated;
            }
        }
        return array_values(array_unique($types));
    }

    /**
     * La pestaña «Otros problemas» de Registros.
     *
     * @param Request $request
     * @param string $tabURL
     * @return string
     */
    public static function logTab(Request $request, string $tabURL): string
    {
        add_global_asset(UserSystemFeaturesRoutes::staticRoute('js/other-problems-log.js'), 'js');
        return (string) (new HelperController())->setInstanceViewDir(__DIR__ . '/../Views/')->render('panel/pages/other-problems/tab', [
            'langGroup' => self::LANG_GROUP,
            'processTableLink' => self::routeName('datatables'),
            'hasDestination' => UserProblemsController::otherProblemsHasDestination(),
        ], false);
    }

    /**
     * @return void
     */
    public static function registerLogTab(): void
    {
        LogTabRegistry::register(new LogTab(
            self::TAB,
            __(self::LANG_GROUP, 'Otros problemas'),
            'life ring outline',
            self::$baseRouteName . '-datatables',
            fn(Request $request, string $tabURL): string => self::logTab($request, $tabURL),
            45,
            __(self::LANG_GROUP, 'Los mensajes del formulario «Otros problemas» de la pantalla de acceso, y si se enviaron.')
        ));
    }

    /**
     * El aviso de que «Otros problemas» no llega a nadie, una sola vez (como SystemStatusRoutes::registerCoreAlerts()).
     *
     * @return void
     */
    public static function registerAlert(): void
    {
        if (self::$alertRegistered) {
            return;
        }
        self::$alertRegistered = true;

        SystemAlertRegistry::register(new SystemAlert(
            self::ALERT_NO_DESTINATION,
            SystemAlert::SEVERITY_WARNING,
            fn(): string => __(self::LANG_GROUP, 'Los mensajes de "Otros problemas" de la pantalla de acceso no llegan a nadie: configura osTicket o añade destinatarios en other_problems_recipients de config.php. Mientras, se guardan en Registros › Otros problemas.'),
            fn(): bool => !UserProblemsController::otherProblemsHasDestination(),
            true,
            self::ROLES,
            true,
            self::FIX_ROUTE,
            __(self::LANG_GROUP, 'Configurar osTicket')
        ));
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $startRoute = (last_char($group->getGroupSegment()) == '/' ? '' : '/') . self::$URLDirectory;

        $group->register([
            new Route("{$startRoute}/datatables[/]", self::class . ':dataTables', self::$baseRouteName . '-datatables', 'GET', true, null, self::ROLES),
        ]);

        return $group;
    }
}
