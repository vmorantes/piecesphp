<?php

/**
 * AllProfilesController.php
 */

namespace Directory\Controllers;

use Directory\DirectoryLang;
use Directory\DirectoryRoutes;
use Organizations\Controllers\OrganizationProfileController;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Utilities\Helpers\DataTablesHelper;
use PiecesPHP\Core\Utilities\Helpers\RowActions;
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\UserSystem\ORM\AvatarModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;
use SystemApprovals\Mappers\SystemApprovalsMapper;

/**
 * AllProfilesController.
 *
 * @package     Directory\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 */
class AllProfilesController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'all-profiles';
    /**
     * @var string
     */
    protected static $baseRouteName = 'all-profiles-admin';

    /**
     * @var HelperController
     */
    protected $helpController = null;

    const BASE_JS_DIR = 'js';
    const LANG_GROUP = DirectoryLang::LANG_GROUP;

    public function __construct()
    {
        parent::__construct();

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());
        add_global_asset(DirectoryRoutes::staticRoute('globals-vars.css'), 'css');

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTables(Request $request, Response $response)
    {

        $whereString = null;
        $havingString = null;
        $and = 'AND';

        //Los tipos que tienen perfil, de UserTypes (ADR 0090). Sin ninguno, IN (NULL) no casa nada.
        $allowedUserTypes = UserTypes::profileTypes() !== [] ? implode(',', array_map('intval', UserTypes::profileTypes())) : 'NULL';

        $where = [];
        //PARENTIZADO: sin ellos sale `A AND B OR C` y los usuarios se listan sin comprobar su
        //aprobación, porque `AND` liga más fuerte. Ver T166.
        $having = [
            "(systemApprovalStatus = '" . SystemApprovalsMapper::STATUS_APPROVED . "')",
            "AND (userType IS NULL OR userType IN ({$allowedUserTypes}))",
        ];

        //PLANTILLA, no una regla apagada: `FIELD = VALUE` no tiene sujeto y está en mayúsculas.
        if (false) {
            $beforeOperator = !empty($having) ? $and : '';
            $critery = "FIELD = VALUE";
            $having[] = "{$beforeOperator} ({$critery})";
        }

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
        }

        if (!empty($having)) {
            $havingString = trim(implode(' ', $having));
        }

        $tableUserProfile = UserProfileMapper::TABLE;
        $selectFieldsUserProfiles = implode(",", UserProfileMapper::fieldsToSelect());
        $selectForUserProfiles = "SELECT {$selectFieldsUserProfiles} FROM {$tableUserProfile} WHERE {$tableUserProfile}.publicVisible = 1 HAVING userStatus != " . UsersModel::STATUS_USER_INACTIVE . " AND userStatus != " . UsersModel::STATUS_USER_DELETED;
        $tableUserProfile = 'userQuery';
        $selectFieldsUserProfiles = implode(",", [
            "{$tableUserProfile}.belongsTo AS id",
            "{$tableUserProfile}.fullname AS name",
            "{$tableUserProfile}.fullLocation",
            "{$tableUserProfile}.createdAt",
            "'USER' AS type",
            "NULL AS image",
            "type AS userType",
            "systemApprovalStatus",
        ]);
        $selectForUserProfiles = "SELECT {$selectFieldsUserProfiles} " . " FROM ({$selectForUserProfiles}) " . "AS {$tableUserProfile}";

        $initialOrgID = OrganizationMapper::INITIAL_ID_GLOBAL; //Ignorar organización de base
        //Lo eliminado no vuelve por la interfaz (P380). La aprobación no lo cubre: nadie la pasa a DELETED al eliminar.
        $orgDeleted = OrganizationMapper::DELETED;
        $tableOrganization = OrganizationMapper::TABLE;
        $selectFieldsOrganizations = implode(",", OrganizationMapper::fieldsToSelect());
        $selectForOrganizations = "SELECT {$selectFieldsOrganizations} FROM {$tableOrganization} WHERE {$tableOrganization}.id != {$initialOrgID} AND {$tableOrganization}.publicVisible = 1 AND {$tableOrganization}.status != {$orgDeleted}";
        $tableOrganization = 'organizationsQuery';
        $selectFieldsOrganizations = implode(",", [
            "{$tableOrganization}.id",
            "{$tableOrganization}.name",
            "{$tableOrganization}.fullLocation",
            "{$tableOrganization}.createdAt",
            "'ORGANIZATION' AS type",
            "logo AS image",
            "NULL AS userType",
            "systemApprovalStatus",
        ]);
        $selectForOrganizations = "SELECT {$selectFieldsOrganizations} " . " FROM ({$selectForOrganizations}) " . "AS {$tableOrganization}";

        $table = 'derivatedTable';
        //Con Organizaciones apagado el directorio son solo las personas: su tabla no se lee (H381).
        $mainSQL = \Organizations\OrganizationsRoutes::enabled() ? "{$selectForUserProfiles} UNION ALL {$selectForOrganizations}" : $selectForUserProfiles;

        $selectFields = [
            'id',
            'name',
            'fullLocation',
            'type',
            'createdAt',
            'image',
            'systemApprovalStatus',
            'userType',
        ];

        $columnsOrder = [
            'name',
            'fullLocation',
        ];

        $customOrder = [
            'createdAt' => 'DESC',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::processFromQuery([
            'tableName' => $table,
            'fakeTable' => $mainSQL,
            'where_string' => $whereString,
            'having_string' => $havingString,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'custom_order' => $customOrder,
            'request' => $request,
            'on_set_data' => function ($e) {
                $isOrg = $e->type == 'ORGANIZATION';
                $profileLink = $isOrg ? OrganizationProfileController::routeName('profile', ['organizationID' => $e->id]) : ProfileController::routeName('profile', ['userID' => $e->id]);
                $direct = mb_strlen($profileLink) > 0 ? RowActions::action(__(self::LANG_GROUP, 'Ver perfil'), $profileLink, 'eye') : null;
                $buttons = RowActions::cell($direct);
                $columns = [];

                $avatar = $e->image;
                if ($isOrg) {
                    if ($avatar == null) {
                        $avatar = 'statics/images/default-avatar-org.jpg';
                    }
                } else {
                    $avatar = AvatarModel::getAvatar($e->id);
                    $avatar = !is_null($avatar) ? $avatar : baseurl('statics/images/default-avatar.png');
                }

                $avatar = escape_html($avatar);
                $name = escape_html($e->name);
                $typeLabel = escape_html($isOrg ? __(self::LANG_GROUP, 'Organización') : __(self::LANG_GROUP, 'Persona'));

                $columns[] = "<h4 class='ui image header'><img class='ui avatar image' src='{$avatar}' alt=''><div class='content'>{$name}<div class='sub header'>{$typeLabel}</div></div></h4>";
                $columns[] = escape_html($e->fullLocation);
                $columns[] = $buttons;
                return $columns;
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * @inheritDoc
     */
    public function render(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        return parent::render(trim($name, '/'), $data, $mode, $format);
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {

        //Rutas
        $routes = [];

        $groupSegmentURL = $group->getGroupSegment();

        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = ($lastIsBar ? '' : '/') . self::$URLDirectory;

        $classname = self::class;

        //MISMO REPARTO QUE LA PANTALLA QUE LA CONSUME (PO, 2026-09-25):
        //`directory-admin-list`, que es su único consumidor. Fuera comunicaciones.
        $list = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
            UsersModel::TYPE_USER_GENERAL,
            UsersModel::TYPE_USER_INSTITUCIONAL,
        ];

        $routes = [

            //──── GET ───────────────────────────────────────────────────────────────────────────────

            //JSON
            new Route( //Datos para datatables
                "{$startRoute}/datatables[/]",
                $classname . ':dataTables',
                self::$baseRouteName . '-datatables',
                'GET',
                true,
                null,
                $list
            ),

        ];

        $group->register($routes);

        $group->addMiddleware(function (\PiecesPHP\Core\Routing\RequestRoute $request, $handler) {
            return (new DefaultAccessControlModules(self::$baseRouteName . '-', function (string $name, array $params) {
                return self::routeName($name, $params);
            }))->getResponse($request, $handler);
        });

        return $group;
    }

    /**
     * Verificar si una ruta es permitida y determinar pasos para permitirla o no
     *
     * PUNTO DE VARIACIÓN DEL MÓDULO. Aquí, y en ningún otro sitio, van las reglas de negocio
     * que oculten una ruta que los roles SÍ permiten. Está vacío a propósito: es la plantilla,
     * y su presencia dice dónde se escribe la regla el día que aparezca.
     *
     * Devolver `false` ESTRECHA lo que ya concedieron los roles; nunca ensancha. `routeName()`
     * llama a este método SIEMPRE, y `allowedRoute()` no hace más que preguntarle a
     * `routeName()` si devolvió cadena.
     *
     * @param string $name
     * @param string $route
     * @param array $params
     * @return bool
     */
    protected static function _allowedRoute(string $name, string $route, array $params = [])
    {
        return true;
    }
}
