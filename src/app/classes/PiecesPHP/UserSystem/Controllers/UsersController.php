<?php

/**
 * UsersController.php
 */

namespace PiecesPHP\UserSystem\Controllers;

use EventsLog\Mappers\LogsMapper;
use Forms\FormsRoutes;
use MySpace\Controllers\MyProfileController;
use News\NewsRoutes;
use Organizations\Controllers\OrganizationsController;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes;
use PiecesPHP\Core\BaseToken;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Database\ActiveRecordModel;
use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItem;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItemGroup;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\MaintenanceMode;
use PiecesPHP\Core\Pagination\PageQuery;
use PiecesPHP\Core\Pagination\PaginationResult;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Utilities\Helpers\DataTablesHelper;
use PiecesPHP\Core\Utilities\ReturnTypes\Operation;
use PiecesPHP\Core\Utilities\ReturnTypes\ResultOperations;
use PiecesPHP\Core\Validation\Parameters\Exceptions\InvalidParameterValueException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\MissingRequiredParameterException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\ParsedValueException;
use PiecesPHP\Core\Validation\Parameters\Parameter;
use PiecesPHP\Core\Validation\Parameters\Parameters;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\MailCatalog\Definitions\OtherProblemsMail;
use PiecesPHP\MailCatalog\Definitions\RecoveryPasswordMail;
use PiecesPHP\MailCatalog\Definitions\VerificationCodeMail;
use PiecesPHP\MailCatalog\MailCatalog;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Tokens\Controllers\TokenController;
use PiecesPHP\UserSystem\AccountChangeNotice;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\Authentication\OTPHandler;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Authentication\SessionCookie;
use PiecesPHP\UserSystem\Authentication\TokenEvents;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\Controllers\RecoveryPasswordController;
use PiecesPHP\UserSystem\Controllers\UserProblemsController;
use PiecesPHP\UserSystem\ORM\AvatarModel;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\ORM\UserTypeArchiveMapper;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserIdentity;
use PiecesPHP\UserSystem\UserSystemFeaturesRoutes;
use PiecesPHP\UserSystem\UserTypeChange;
use PiecesPHP\UserSystem\UserTypes;
use Publications\PublicationsRoutes;
use Slim\Exception\HttpForbiddenException;
use SystemApprovals\SystemApprovalsRoutes;
use SystemApprovals\Util\Packages\UsersApprovalHandler;
use \PiecesPHP\Core\Routing\RequestRoute as Request;
use \PiecesPHP\Core\Routing\ResponseRoute as Response;

/**
 * UsersController.
 *
 * Controlador de usuarios
 *
 * @package     PiecesPHP\Core
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 */
class UsersController extends AdminPanelController
{

    /**
     * El layout del panel vive en la carpeta global de vistas, no en la del módulo: lo pide una
     * instancia aparte, que es el patrón de SystemStatus y de Publications.
     *
     * @var HelperController
     */
    protected $helpController = null;

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $baseRouteName = 'users';

    /**
     * El propósito de la firma del {type} del alta (ADR 0061 §10): una llave propia sacada de app_key.
     */
    const SIGNUP_TYPE_PURPOSE = 'signup-type';

    //Atributo de la petición que pone el alta pública por API (nunca un dato suyo): la organización pedida ya existía.
    const ATTRIBUTE_EXTERNAL_SIGNUP_TO_EXISTING_ORGANIZATION = 'externalSignupToExistingOrganization';

    /**
     * Controlador de Tokens
     *
     * @var TokenController
     */
    protected $token_controller = null;

    /**
     * @var ActiveRecordModel
     */
    protected $model = null;

    /**
     * @var UsersModel
     */
    protected $mapper = null;

    /**
     * URL para recuperación de contraseña
     *
     * @var string
     */
    public $url_recovery = 'users/recovery/';

    /**
     * URL para recuperación de contraseña
     *
     * @var string
     */
    public $requested_uri = '';

    //Constantes de errores
    /**
     * Campos del usuario que el login manda al navegador. LISTA BLANCA: lo que no esté aquí NO viaja, aunque la tabla
     * lo tenga. Antes se quitaban a mano dos campos, así que una columna nueva viajaba sola. Ver files/dev/login-user-data-declared.json.
     */
    const LOGIN_USER_DATA_FIELDS = [
        'id',
        'username',
        'email',
        'firstname',
        'secondname',
        'firstLastname',
        'secondLastname',
        'type',
        'organization',
    ];

    /**
     * La carpeta del formulario de cada tipo de fábrica en `usuarios/form-by-type/<modo>/` (ADR 0089); un tipo propio usa
     * `type-<código>`. Sin carpeta para el tipo, se pinta el genérico `user-form.php`.
     */
    const FORM_TYPE_FOLDERS = [
        UsersModel::TYPE_USER_ROOT => 'root',
        UsersModel::TYPE_USER_ADMIN_GRAL => 'admin-general',
        UsersModel::TYPE_USER_ADMIN_ORG => 'admin-organization',
        UsersModel::TYPE_USER_GENERAL => 'general',
        UsersModel::TYPE_USER_INSTITUCIONAL => 'institucional',
        UsersModel::TYPE_USER_COMUNICACIONES => 'comunicaciones',
    ];

    const NO_ERROR = 'NO_ERROR';
    const GENERIC_ERROR = 'GENERIC_ERROR';
    const DUPLICATE_USER = 'DUPLICATE_USER';
    const DUPLICATE_EMAIL = 'DUPLICATE_EMAIL';
    const INCORRECT_PASSWORD = 'INCORRECT_PASSWORD';
    const USER_NO_EXISTS = 'USER_NO_EXISTS';
    const MISSING_OR_UNEXPECTED_PARAMS = 'MISSING_OR_UNEXPECTED_PARAMS';
    const TOKEN_EXPIRED = 'TOKEN_EXPIRED';
    const UNEXPECTED_ACTION = 'UNEXPECTED_ACTION';
    const ACTIVE_SESSION = 'ACTIVE_SESSION';
    const BLOCKED_FOR_ATTEMPTS = 'BLOCKED_FOR_ATTEMPTS';
    const APPROVED_PENDING = 'APPROVED_PENDING';
    const INACTIVE_USER = 'INACTIVE_USER';
    const ORGANIZATION_IS_NOT_ACTIVE = 'ORGANIZATION_IS_NOT_ACTIVE';
    const EXPIRED_OR_NOT_EXIST_CODE = 'EXPIRED_OR_NOT_EXIST_CODE';
    const NOT_MATCH_PASSWORDS = 'NOT_MATCH_PASSWORDS';
    const NO_EXTERNAL_LOGIN_AVAILABLE = 'NO_EXTERNAL_LOGIN_AVAILABLE';
    const INVALID_TWO_FACTOR_CODE = 'INVALID_TWO_FACTOR_CODE';
    /** El tipo del usuario ya no es un rol: no entra, y no se le borra (P290, fase 1). */
    const INVALID_USER_TYPE = 'INVALID_USER_TYPE';
    /** El modo mantenimiento detiene a su tipo: no recibe sesión (P299). El mismo código que el JSON de la 503. */
    const MAINTENANCE_MODE = 'MAINTENANCE_MODE';
    /** El acceso de una app trae una clave de dispositivo que no es una P-256 válida (ADR 0092 §2): no se abre ninguna sesión. */
    const INVALID_DEVICE_KEY = 'INVALID_DEVICE_KEY';

    //Constante de intentos máximos permitidos
    const MAX_ATTEMPTS = 4;
    /**
     * El largo de las columnas de texto de pcsphp_users que edita edit() (varchar(255) en utf8mb4: caracteres; ver
     * databases/piecesphp_structure.sql). Más largo, MySQL lo rechaza con un error interno.
     */
    const TEXT_FIELD_MAX_LENGTH = 255;
    /**
     * Lo más largo que mira bcrypt (password_hash() con PASSWORD_DEFAULT): lo que pase de 72 bytes se ignora en silencio.
     */
    const PASSWORD_MAX_BYTES = 72;

    //Hash fijo de una cadena al azar: un usuario que no existe paga el mismo password_verify() y no se delata por el tiempo.
    const TIMING_DUMMY_HASH = '$2y$12$HJuocNDtMI94kysJwvwQre5TTws1QSuAPPBvF/holWMQ374a/8ahW';

    /**
     * Quién puede cerrar las sesiones de otro usuario. La ruta lo declara y el controlador lo vuelve a comprobar.
     */
    const CAN_REVOKE_USER_SESSIONS = [
        UsersModel::TYPE_USER_ROOT,
        UsersModel::TYPE_USER_ADMIN_GRAL,
    ];

    /**
     * Quién cambia el tipo de un usuario (H184, fase 2): solo root. La ruta lo declara y el controlador lo vuelve a comprobar.
     */
    const CAN_CHANGE_USER_TYPE = [
        UsersModel::TYPE_USER_ROOT,
    ];

    const LANG_GROUP = UserDataPackage::LANG_GROUP;

    /** El parámetro de /admin/users/profile/ que elige la pestaña activa, desde el servidor (H252). */
    const PROFILE_TAB_PARAM = 'tab';

    /** La pestaña de las preferencias de cada persona en su perfil: el tamaño de letra (H252). */
    const PROFILE_PREFERENCES_TAB = 'preferences';

    /** Los nombres viejos de una pestaña: un enlace guardado con ?tab=preferencias sigue abriéndola (H373). */
    const PROFILE_TAB_ALIASES = ['preferencias' => self::PROFILE_PREFERENCES_TAB];

    /**
     * La dirección del perfil propio con una pestaña abierta.
     *
     * @param string $tab El data-tab de una pestaña de usuarios/form.php
     * @return string
     */
    public static function profileTabURL(string $tab): string
    {
        return self::routeName('form-profile') . '?' . http_build_query([self::PROFILE_TAB_PARAM => $tab]);
    }

    /** @ignore */
    public function __construct()
    {

        $this->token_controller = new TokenController();

        parent::__construct();

        $this->mapper = new UsersModel();
        $this->model = $this->mapper->getModel();

        $flash = get_flash_messages();

        $global_variables = $this->getGlobalVariables();
        $global_variables['requested_uri'] = $flash['requested_uri'] ?? '';
        $this->setVariables($global_variables);

        //Al final y no tras el parent, como en SystemStatus: aquí las variables globales se amplían
        //más abajo, y el ayudante tiene que recibirlas completas.
        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        //Sus veintitrés vistas viven en el módulo. Lo del armazón —el layout y el recortador— lo
        //pide el ayudante, que no lleva este directorio.
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    /**
     * La vista del formulario de un tipo en un modo (ADR 0089): la suya si existe; si no, el genérico.
     *
     * @param string $mode 'create', 'edit' o 'profile'
     * @param int $typeCode
     * @return string
     */
    private function formViewByType(string $mode, int $typeCode): string
    {
        $folder = self::FORM_TYPE_FOLDERS[$typeCode] ?? "type-{$typeCode}";
        $view = "usuarios/form-by-type/{$mode}/{$folder}/form";
        $file = $this->getInstanceViewDir() . $view . '.php';
        //Uno vaciado cuenta como ausente (ADR 0089): pintarlo dejaría la pantalla sin formulario.
        return is_file($file) && filesize($file) > 0 ? $view : 'usuarios/form-by-type/user-form';
    }

    /**
     * Vista del listado de todos los usuarios
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function usersList(Request $req, Response $res)
    {
        $langGroup = UsersController::LANG_GROUP;
        $title = __($langGroup, 'Usuarios');
        $addLink = self::routeName('selection-create');

        set_title($title);

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('js/users-list.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header');
        $this->render('panel/pages/list-usuarios', [
            'langGroup' => $langGroup,
            'title' => $title,
            'description' => __($langGroup, 'Las personas que pueden entrar a la plataforma, su tipo, su estado y la organización a la que pertenecen.'),
            'addLink' => $addLink,
            'process_table' => self::routeName('datatables'),
            'countsByStatus' => $this->visibleUsersCountByStatus(),
        ]);
        $this->helpController->render('panel/layout/footer');

        return $res;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTablesRequestUsers(Request $request, Response $response)
    {

        $filterStatus = $request->getQueryParam('with-status', null);
        $filterStatus = Validator::isInteger($filterStatus) ? (int) $filterStatus : null;

        $whereItems = $this->visibleUsersWhereItems();

        if ($filterStatus !== null) {
            $whereItems[] = new WhereItem('status', WhereItem::EQUAL_OPERATOR, $filterStatus, WhereItem::AND_OPERATOR);
        }

        $whereSegment = new WhereSegment($whereItems);

        $selectFields = UsersModel::fieldsToSelect();
        //Para buscar por la organización (su nombre en el idioma por omisión) sin tocar el listado común de campos.
        //Con Organizaciones apagado no se busca por ella (P384 a).
        $organizationsEnabled = OrganizationsRoutes::enabled();
        if ($organizationsEnabled) {
            $organizations = OrganizationMapper::TABLE;
            $selectFields[] = "(SELECT {$organizations}.name FROM {$organizations} WHERE {$organizations}.id = " . UsersModel::TABLE . '.organization) AS organizationName';
        }

        $columnsOrder = [
            UsersModel::TABLE . '.id',
            //La búsqueda recorre los tres: «Nombre, usuario, email u organización», también el nombre completo.
            $organizationsEnabled ? ['names', 'fullname', 'organizationName'] : ['names', 'fullname'],
            'lastNames',
            'email',
            'username',
            'statusText',
            'typeName',
        ];
        $customOrder = [
            UsersModel::TABLE . '.id' => 'DESC',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $viewer = new UsersModel($this->user->id);
        //id => si quien mira puede editarlo. Se decide una vez, con la fila ya leída, para la tabla y la tarjeta.
        $manageable = [];

        $result = DataTablesHelper::process([
            'where_segment' => $whereSegment,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'custom_order' => $customOrder,
            'mapper' => new UsersModel(),
            'request' => $request,
            'on_set_data' => function ($element) use ($viewer, &$manageable) {

                $buttons = [];

                $target = new UsersModel();
                $target->id = (int) $element->id;
                $target->type = (int) $element->type;
                if ($element->organization !== null) {
                    $target->organization = (int) $element->organization;
                }
                $canManage = self::canManageUser($viewer, $target);
                $manageable[(int) $element->id] = $canManage;

                //Un tipo sin rol en esta instalación no se edita (formEditByType lo manda a cambiar su tipo): se ofrece eso.
                $hasRole = Roles::roleExists((int) $element->type);
                $editLink = $hasRole && $canManage ? self::routeName('form-edit', ['id' => $element->id]) : '';
                $editLink = is_string($editLink) ? $editLink : '';
                if (!$hasRole && self::canChangeTypeOf((int) $element->id)) {
                    $changeTypeLink = self::routeName('change-type-form', ['id' => (int) $element->id]);
                    if (is_string($changeTypeLink) && mb_strlen($changeTypeLink) > 0) {
                        $changeTypeText = '<i class="icon exchange alternate"></i>' . __(self::LANG_GROUP, 'Cambiar tipo');
                        $buttons[] = "<a class='ui button' href='" . escape_html($changeTypeLink) . "'>{$changeTypeText}</a>";
                    }
                }

                if (mb_strlen($editLink) > 0) {
                    $editText = '<i class="icon edit"></i>' . __(self::LANG_GROUP, 'Editar');
                    $editButton = "<a class='ui button green' href='{$editLink}'>{$editText}</a>";
                    $buttons[] = $editButton;
                }

                $columns = [];

                //Leer no escribe: un usuario cuyo tipo ya no existe sale tal cual, con su tipo rotulado (H20).
                $typeName = $element->typeName;
                if (!$hasRole) {
                    $typeName = __(self::LANG_GROUP, 'Tipo desconocido');
                }

                $columns[] = $element->idPadding;
                $columns[] = escape_html($element->names);
                $columns[] = escape_html($element->lastNames);
                $columns[] = escape_html($element->email);
                $columns[] = escape_html($element->username);
                $columns[] = $element->statusText;
                $columns[] = $typeName;
                $columns[] = implode(' ', $buttons);

                return $columns;
            },
        ]);

        $rawData = DataTablesHelper::rawRows($result);

        foreach ($rawData as $index => $element) {

            $mapper = new UsersModel($element->id);

            $rawData[$index] = $this->render(
                'usuarios/utils/user-card',
                [
                    'mapper' => $mapper,
                    'data' => $result->getValue('data')[$index],
                    'langGroup' => self::LANG_GROUP,
                    'canManage' => $manageable[(int) $element->id] ?? false,
                ],
                false
            );
        }

        $result->setValue('rawData', $rawData);

        return $response->withJson($result->getValues());
    }

    /**
     * Los usuarios que quien mira puede ver en el listado: ni él mismo, ni los eliminados, ni el de sistema, ni los de
     * tipos de más prioridad y, con el módulo de organizaciones encendido y sin poder sobre todas, solo los de la suya. Lo
     * usan el listado y sus contadores: los dos ven lo mismo.
     *
     * @return WhereItem[]
     */
    protected function visibleUsersWhereItems(): array
    {
        $currentUser = new UsersModel($this->user->id);
        $disallowedTypes = $currentUser->getHigherPriorityTypes();

        //POR MARCADOR, con `where_segment`. El `AND` del último criterio lo descarta
        //`WhereSegment::toString()`, que usa `toString(false)` para el que cierra. Ver T157.
        $whereItems = [
            new WhereItem(UsersModel::TABLE . '.id', WhereItem::NOT_EQUAL_OPERATOR, $this->user->id, WhereItem::AND_OPERATOR),
            //No mostrar usuarios marcados eliminados
            new WhereItem(UsersModel::TABLE . '.status', WhereItem::NOT_EQUAL_OPERATOR, UsersModel::STATUS_USER_DELETED, WhereItem::AND_OPERATOR),
            UsersModel::excludeSystemUserWhereItem(UsersModel::TABLE . '.id', WhereItem::AND_OPERATOR),
        ];

        if (is_array($disallowedTypes) && !empty($disallowedTypes)) {
            foreach ($disallowedTypes as $disallowedType) {
                $whereItems[] = new WhereItem(UsersModel::TABLE . '.type', WhereItem::NOT_EQUAL_OPERATOR, $disallowedType, WhereItem::AND_OPERATOR);
            }
        }

        $ownOrganization = self::ownOrganizationWhereItem($currentUser);
        if ($ownOrganization !== null) {
            $whereItems[] = $ownOrganization;
        }

        return $whereItems;
    }

    /**
     * Las filas del selector de usuarios: sin borrados ni el de sistema, sin los tipos y estados dados, de la organización
     * de quien mira si no puede con todas; como mucho 15, nada sin búsqueda o por debajo de 2 caracteres y «%» y «_»
     * literales. Lo usan users-search-dropdown (root) y el selector de autor de Publicaciones, que fija sus tipos en el servidor.
     *
     * @param UsersModel $viewer
     * @param string|null $search
     * @param int[] $ignoreTypes
     * @param int[] $ignoreStatuses
     * @param bool $matchUsername Si se busca también por el usuario de inicio de sesión
     * @param int[]|null $allowedTypes Los únicos tipos que salen (lista blanca); null, sin ese filtro
     * @return \stdClass[]
     */
    public static function dropdownRows(UsersModel $viewer, ?string $search, array $ignoreTypes, array $ignoreStatuses, bool $matchUsername, ?array $allowedTypes = null): array
    {
        //Sin búsqueda o por debajo de 2 caracteres no se busca: lista vacía, como el cliente (minCharacters).
        if ($search === null || mb_strlen($search) < 2 || $allowedTypes === []) {
            return [];
        }

        $model = UsersModel::model();
        $model->select(UsersModel::fieldsToSelect());
        $model->orderBy('fullname ASC, username ASC, id DESC');

        //UN SOLO `where()`: SUSTITUYE el segmento, no acumula (T153). Un «!=» por valor y por marcador: nunca NOT IN,
        //que se concatena, y la lista llega de quien llama.
        $criteriosWhere = [];
        foreach ($ignoreTypes as $type) {
            $criteriosWhere[] = new WhereItem('type', WhereItem::NOT_EQUAL_OPERATOR, (int) $type, WhereItem::AND_OPERATOR);
        }
        $criteriosWhere[] = new WhereItem('status', WhereItem::NOT_EQUAL_OPERATOR, UsersModel::STATUS_USER_DELETED, WhereItem::AND_OPERATOR);
        foreach ($ignoreStatuses as $status) {
            $criteriosWhere[] = new WhereItem('status', WhereItem::NOT_EQUAL_OPERATOR, (int) $status, WhereItem::AND_OPERATOR);
        }
        $criteriosWhere[] = UsersModel::excludeSystemUserWhereItem();
        //Solo la organización de quien mira, si no puede con todas.
        $ownOrganization = self::ownOrganizationWhereItem($viewer);
        if ($ownOrganization !== null) {
            $criteriosWhere[] = $ownOrganization;
        }
        $segmentoWhere = new WhereSegment($criteriosWhere);
        //Lista blanca: un tipo sin etiqueta (50, uno retirado) no sale porque nadie lo enumeró. Un «=» por marcador, en OR.
        if ($allowedTypes !== null) {
            $permitidos = [];
            foreach (array_values($allowedTypes) as $i => $type) {
                $permitidos[] = new WhereItem('type', WhereItem::EQUAL_OPERATOR, (int) $type, $i === count($allowedTypes) - 1 ? WhereItem::AND_OPERATOR : WhereItem::OR_OPERATOR);
            }
            $segmentoWhere->addGroup(new WhereItemGroup($permitidos));
        }
        $model->where($segmentoWhere);

        //`having(string)` CONCATENA: por marcador, en HAVING porque `fullname` es alias de `fieldsToSelect()`.
        //%, _ y | se escapan con | y ESCAPE '|' (como Region), que no depende del modo SQL.
        $patron = str_replace(['|', '%', '_'], ['||', '|%', '|_'], mb_strtolower($search)) . '%';
        $criteriosHaving = [];
        //El usuario de inicio de sesión solo se busca si se puede ver: si no, la búsqueda serviría para adivinarlo.
        $columnas = $matchUsername ? ['fullname', 'username', 'firstname', 'secondname', 'secondLastname', 'firstLastname'] : ['fullname', 'firstname', 'secondname', 'secondLastname', 'firstLastname'];
        foreach ($columnas as $columna) {
            $criteriosHaving[] = new HavingItem(
                "LOWER({$columna})",
                HavingItem::LIKE_OPERATOR,
                $patron,
                HavingItem::OR_OPERATOR,
                'LOWER(' . HavingItem::REPLACEMENT_VALUE_ON_RIGHT_WRAP_FUNCTION . ") ESCAPE '|'"
            );
        }

        $model->having(new HavingSegment($criteriosHaving));
        $model->execute(false, 1, 15);

        $rows = $model->result();
        return is_array($rows) ? $rows : [];
    }

    /**
     * El criterio «solo los de su organización» para quien no puede con todas; null si no le toca (o el módulo está
     * apagado). Lo comparten el listado, users-ajax-all y el selector de usuarios.
     *
     * @param UsersModel $viewer
     * @return WhereItem|null
     */
    protected static function ownOrganizationWhereItem(UsersModel $viewer): ?WhereItem
    {
        if (!self::restrictedToOwnOrganization((int) $viewer->type)) {
            return null;
        }
        return new WhereItem(UsersModel::TABLE . '.organization', WhereItem::EQUAL_OPERATOR, $viewer->organization, WhereItem::AND_OPERATOR);
    }

    /**
     * Cuántos usuarios ve quien mira, por estado (con la visibilidad del listado), y en `all` la suma.
     *
     * @return array<int|string,int>
     */
    protected function visibleUsersCountByStatus(): array
    {
        $model = UsersModel::model();
        $model->resetAll();
        $model->select([UsersModel::TABLE . '.status', 'COUNT(' . UsersModel::TABLE . '.id) AS total'])->where(new WhereSegment($this->visibleUsersWhereItems()))->groupBy(UsersModel::TABLE . '.status')->execute();
        $counts = ['all' => 0];
        foreach ((array) $model->result() as $row) {
            $counts[(int) $row->status] = (int) $row->total;
            $counts['all'] += (int) $row->total;
        }
        return $counts;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function searchDropdown(Request $request, Response $response)
    {

        $RESULT_FULLNAME = 'RESULT_FULLNAME';
        $RESULT_FULLNAME_USERNAME = 'RESULT_FULLNAME_USERNAME';
        $RESULT_USERNAME = 'RESULT_USERNAME';

        $typeResult = $request->getQueryParam('typeResult', null);
        $typeResult = is_string($typeResult) && mb_strlen(trim($typeResult)) > 0 ? trim($typeResult) : $RESULT_FULLNAME;

        $search = $request->getQueryParam('search', null);
        $search = is_string($search) && mb_strlen(trim($search)) > 0 ? trim($search) : null;

        $ignoreTypes = $request->getQueryParam('ignoreTypes', null);
        $ignoreTypes = is_string($ignoreTypes) && mb_strlen(trim($ignoreTypes)) > 0 ? trim($ignoreTypes) : null;
        $ignoreTypes = is_string($ignoreTypes) ? explode(',', $ignoreTypes) : [];
        //`is_numeric` ANTES de `intval`: `intval('abc')` da 0, y 0 es `TYPE_USER_ROOT`.
        //Las prioridades son las únicas que enumeran los siete tipos. Ver T153.
        $tiposConocidos = array_keys(UserTypes::priorities());
        $ignoreTypes = array_values(array_filter(
            array_map('intval', array_filter($ignoreTypes, 'is_numeric')),
            static fn (int $tipo): bool => in_array($tipo, $tiposConocidos, true)
        ));

        //Los estados que no se ofrecen (el autor de una publicación: ni inactivos); solo los conocidos, como los tipos.
        $ignoreStatuses = $request->getQueryParam('ignoreStatuses', null);
        $ignoreStatuses = is_string($ignoreStatuses) && mb_strlen(trim($ignoreStatuses)) > 0 ? explode(',', trim($ignoreStatuses)) : [];
        $ignoreStatuses = array_values(array_filter(
            array_map('intval', array_filter($ignoreStatuses, 'is_numeric')),
            static fn (int $estado): bool => array_key_exists($estado, UsersModel::STATUSES)
        ));

        $results = new \stdClass;
        $results->success = true;
        $results->results = [];
        $resultsQuery = self::dropdownRows(new UsersModel($this->user->id), $search, $ignoreTypes, $ignoreStatuses, true);

        //Fomantic pinta `name` como HTML (preserveHTML): va escapado.
        foreach ($resultsQuery as $element) {

            $elementResult = [
                'value' => $element->id,
                'name' => escape_html($element->fullname),
            ];

            if ($typeResult == $RESULT_FULLNAME) {

                $elementResult = [
                    'value' => $element->id,
                    'name' => escape_html($element->fullname),
                ];

            } elseif ($typeResult == $RESULT_FULLNAME_USERNAME) {

                $elementResult = [
                    'value' => $element->id,
                    'name' => escape_html("{$element->fullname} ({$element->username})"),
                ];

            } elseif ($typeResult == $RESULT_USERNAME) {

                $elementResult = [
                    'value' => $element->id,
                    'name' => escape_html($element->username),
                ];

            }

            $results->results[] = $elementResult;
        }

        return $response->withJson($results);
    }

    /**
     * No espera parámetros.
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @return Response
     */
    public function loginForm(Request $request, Response $response)
    {

        set_title(str_replace('.', '', __('general', 'loging')));

        /* JQuery */
        import_jquery();
        /* Semantic */
        import_fomantic();
        /* Librerías de la aplicación */
        import_app_libraries(['baseStyle']);

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('css/login.css'),
        ], 'css');

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('js/login.js'),
        ], 'js');

        //La URL de la redirección manda sobre el aviso de un solo uso, que una recarga del login pierde (P145).
        $next = self::safeNextURL($request->getQueryParam('next'));
        if ($next !== null) {
            $variables = $this->getGlobalVariables();
            $variables['requested_uri'] = $next;
            $this->setVariables($variables);
        }

        $this->render('usuarios/login');

        return $response;
    }

    /**
     * La URL a la que volver tras entrar, solo si es absoluta y de este sitio: mismo esquema, host y puerto que baseurl()
     * y bajo su ruta, sin segmentos «.» ni «..» (ni cifrados, %2e), que la sacarían de esa ruta. Cualquier otra cosa da
     * null, porque `next` llega de la petición y sin esto sería una redirección abierta.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function safeNextURL(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $value) === 1) {
            return null;
        }
        $url = parse_url($value);
        $base = parse_url(baseurl());
        if (!is_array($url) || !is_array($base) || isset($url['user']) || isset($url['pass'])) {
            return null;
        }
        if (!isset($url['scheme'], $url['host'], $base['scheme'], $base['host'])) {
            return null;
        }
        $port = static fn(array $parts): int => (int) ($parts['port'] ?? (mb_strtolower((string) $parts['scheme']) === 'https' ? 443 : 80));
        $sameOrigin = mb_strtolower($url['scheme']) === mb_strtolower($base['scheme'])
            && mb_strtolower($url['host']) === mb_strtolower($base['host'])
            && $port($url) === $port($base);
        //La ruta base TERMINADA en «/»: sin la barra, «…/src» dejaría pasar «…/srcmalicioso».
        $basePath = rtrim($base['path'] ?? '', '/') . '/';
        $path = $url['path'] ?? '';
        //Un segmento de puntos sube de la ruta base aunque el prefijo case: «<base>/../otra». Cifrado o no, se rechaza.
        if (stripos($path, '%2e') !== false || count(array_intersect(['.', '..'], explode('/', rawurldecode($path)))) > 0) {
            return null;
        }
        $underBase = str_starts_with($path, $basePath) || $path === rtrim($basePath, '/');
        return $sameOrigin && $underBase ? $value : null;
    }

    /**
     * Qué hace cada tipo de fábrica, para «Agregar usuario», nombrando solo los módulos encendidos. El que no tenga nada que
     * contar no sale: su tarjeta lleva la frase general.
     *
     * @param string[] $modules Los encendidos, de modulesInDescriptions()
     * @return array<int,string>
     */
    public static function typeDescriptions(array $modules): array
    {
        $news = in_array('news', $modules, true);
        $publications = in_array('publications', $modules, true);
        $banners = in_array('banners', $modules, true);
        $creates = array_values(array_filter([
            $news ? __(self::LANG_GROUP, 'noticias') : null,
            $publications ? __(self::LANG_GROUP, 'publicaciones') : null,
            $banners ? __(self::LANG_GROUP, 'banners') : null,
        ]));
        $communications = match (count($creates)) {
            0 => null,
            1 => sprintf(__(self::LANG_GROUP, 'Crea %s'), $creates[0]),
            2 => sprintf(__(self::LANG_GROUP, 'Crea %s y %s'), $creates[0], $creates[1]),
            default => __(self::LANG_GROUP, 'Crea noticias, publicaciones y banners'),
        };
        return array_filter([
            UsersModel::TYPE_USER_ROOT => __(self::LANG_GROUP, 'Acceso total y configuración del sistema'),
            UsersModel::TYPE_USER_ADMIN_GRAL => __(self::LANG_GROUP, 'Gestiona contenidos y usuarios'),
            UsersModel::TYPE_USER_ADMIN_ORG => in_array('organizations', $modules, true) ? __(self::LANG_GROUP, 'Gestiona usuarios de su organización') : null,
            UsersModel::TYPE_USER_GENERAL => in_array('forms', $modules, true) ? __(self::LANG_GROUP, 'Consulta contenidos y diligencia formularios') : __(self::LANG_GROUP, 'Consulta contenidos'),
            UsersModel::TYPE_USER_INSTITUCIONAL => $news || $publications ? __(self::LANG_GROUP, 'Publica contenidos en nombre de la institución') : null,
            UsersModel::TYPE_USER_COMUNICACIONES => $communications,
        ]);
    }

    /**
     * Los módulos encendidos de los que hablan las descripciones de typeDescriptions().
     *
     * @return string[]
     */
    private static function modulesInDescriptions(): array
    {
        $modules = [];
        if (OrganizationsRoutes::ENABLE) {
            $modules[] = 'organizations';
        }
        if (FormsRoutes::ENABLE) {
            $modules[] = 'forms';
        }
        if (NewsRoutes::ENABLE) {
            $modules[] = 'news';
        }
        if (PublicationsRoutes::ENABLE) {
            $modules[] = 'publications';
        }
        if (BuiltInBannerRoutes::ENABLE) {
            $modules[] = 'banners';
        }
        return $modules;
    }

    /**
     * Vista de selección de tipo de usuario para crear
     *
     * @return void
     */
    public function selectionTypeToCreate()
    {
        $types = UsersModel::getTypesUser();
        $currentUser = new UsersModel($this->user->id);

        $title = __(self::LANG_GROUP, 'Agregar usuario');
        set_title($title);

        $typeDescriptions = self::typeDescriptions(self::modulesInDescriptions());

        foreach ($types as $key => $display) {

            $type_encrypt = self::signedType((int) $key);

            //Un tipo con creatable en false (user-types.php) no se ofrece: los que ya lo tienen siguen igual.
            $hasAuthority = self::offersTypeToCreate($currentUser, (int) $key);

            if ($hasAuthority) {

                $declaredDescription = UserTypes::description((int) $key);
                $types[$key] = [
                    'link' => self::routeName('form-create', ['type' => $type_encrypt]),
                    'text' => $display,
                    'description' => $declaredDescription !== null
                        ? __(self::LANG_GROUP, $declaredDescription)
                        : ($typeDescriptions[$key] ?? strReplaceTemplate(__(self::LANG_GROUP, 'Agregar nuevo usuario ${type}'), ['${type}' => $display])),
                ];

            } else {

                unset($types[$key]);

            }

        }

        $this->helpController->render('panel/layout/header');
        $this->render('usuarios/select-type-user', [
            'types' => $types,
            'title' => $title,
            'description' => __(self::LANG_GROUP, 'Elige qué tipo de usuario vas a crear.'),
        ]);
        $this->helpController->render('panel/layout/footer');
    }

    /**
     * Vista de creación de usuario por tipo
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function formCreateByType(Request $req, Response $res)
    {

        set_title(__(self::LANG_GROUP, 'Agregar usuario'));

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('js/users-forms.js'),
        ], 'js');

        $type = $req->getAttribute('type', null);
        $type = is_string($type) ? self::typeFromSigned($type) : null;

        //El {type} de la URL va firmado: si la firma no casa, no es un tipo y la ruta no existe. Tampoco para uno que no se crea.
        if ($type === null || !UserTypes::isCreatable($type)) {
            throw new NotFoundException($req, $res);
        }

        $currentUser = new UsersModel($this->user->id);
        $hasAuthority = $currentUser->hasAuthorityOver($type);

        if (!$hasAuthority) {
            return throw403($req, [
                'url' => self::routeName('selection-create'),
            ]);
        }

        if (isset(UsersModel::getTypesUser()[$type])) {

            $status_options = UsersModel::statuses();
            unsetKeys(UsersModel::STATUSES_HIDDEN_ON_CREATION, $status_options);
            $status_options = array_flip($status_options);

            $data_form = [];
            $data_form['status_options'] = $status_options;

            $form = $this->render($this->formViewByType('create', (int) $type), array_merge($data_form, ['formMode' => 'create', 'typeCode' => (int) $type]), false);

            $data = [];
            $data['form'] = $form;
            $data['typeName'] = UsersModel::getTypeUserName($type);
            $data['create'] = true;
            $data['pageTitle'] = __(self::LANG_GROUP, 'Agregar usuario');
            $data['pageDescription'] = $data['typeName'];
            //Subvista de la elección de tipo: Inicio › Tipo de usuario › Agregar usuario (vistas-referencia.md §3.44).
            $selectionLink = self::routeName('selection-create');
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => ['url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName('')],
            ];
            if ($selectionLink !== '') {
                $data['breadcrumbs'][__(self::LANG_GROUP, 'Tipo de usuario')] = ['url' => $selectionLink];
            }
            $data['breadcrumbs'][] = $data['pageTitle'];

            $this->helpController->render('panel/layout/header');
            $this->render('usuarios/form', $data);
            $this->helpController->render('panel/layout/footer');

            return $res;

        } else {
            throw new NotFoundException($req, $res);
        }
    }

    /**
     * Vista de edición de usuario por tipo
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function formEditByType(Request $req, Response $res)
    {
        set_title(__(self::LANG_GROUP, 'Editar usuario'));

        import_cropper();

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('js/users-forms.js'),
        ], 'js');

        $id = $req->getAttribute('id', null);
        $id = Validator::isInteger($id) ? (int) $id : null;

        $user = new UsersModel($id);

        $currentUser = new UsersModel($this->user->id);

        //Existe con un tipo sin rol aquí (retirado, o de un módulo apagado): no es «no existe» (P380); se dice y root puede
        //cambiarle el tipo (H796). El usuario del sistema no entra: responde como lo que no existe.
        if (!is_null($user->id) && (int) $user->status !== UsersModel::STATUS_USER_DELETED && !UsersModel::isSystemUser((int) $user->id) && !Roles::roleExists($user->type)) {
            if (!self::canChangeTypeOf((int) $user->id)) {
                return throw403($req, [
                    'url' => self::routeName('list'),
                ]);
            }
            $data = [];
            $data['pageTitle'] = __(self::LANG_GROUP, 'Editar usuario');
            $data['pageDescription'] = trim("{$user->firstname} {$user->firstLastname}");
            $data['breadcrumbs'] = $this->usersBreadcrumbs($data['pageTitle']);
            $data['noticeText'] = __(self::LANG_GROUP, 'El tipo de este usuario no está activo en esta instalación');
            $data['noticeDescription'] = __(self::LANG_GROUP, 'Mientras no tenga un tipo activo no puede entrar ni editarse. Cámbiale el tipo.');
            $data['changeTypeAction'] = [
                'text' => __(self::LANG_GROUP, 'Cambiar tipo'),
                'url' => self::routeName('change-type-form', ['id' => (int) $user->id]),
                'icon' => 'exchange alternate',
            ];
            $this->helpController->render('panel/layout/header');
            $this->render('usuarios/inactive-type', $data);
            $this->helpController->render('panel/layout/footer');
            return $res;
        }

        //La autoridad se mira con el usuario ya encontrado: con un id que no existe, type es null y reventaba (500).
        //Un eliminado (su baja propia) no se abre, ni para root: responde como un id que no existe (P380).
        if (!is_null($user->id) && (int) $user->status !== UsersModel::STATUS_USER_DELETED && Roles::roleExists($user->type)) {

            //Su POST no deja tocar a un usuario de otra organización: el GET tampoco lo enseña.
            if (!$currentUser->hasAuthorityOver($user->type) || !self::canManageUser($currentUser, $user)) {
                return throw403($req, [
                    'url' => self::routeName('list'),
                ]);
            }

            $is_same = $user->id == $this->user->id;

            if (!$is_same) {

                $type = $user->type;

                $status_options = UsersModel::statuses();
                unsetKeys(UsersModel::STATUSES_HIDDEN_ON_EDIT, $status_options);
                $status_options = array_flip($status_options);

                $data_form = [];
                $data_form['status_options'] = $status_options;
                $data_form['edit_user'] = $user;

                $form = $this->render($this->formViewByType('edit', (int) $type), array_merge($data_form, ['formMode' => 'edit', 'typeCode' => (int) $type]), false);

                $data = [];
                $data['form'] = $form;
                $data['typeName'] = UsersModel::getTypeUserName($type);
                $data['edit_user'] = $user;
                $data['avatar'] = AvatarModel::getAvatar($user->id);
                $data['hasAvatar'] = !is_null($data['avatar']);
                $data['create'] = false;
                $data['pageTitle'] = __(self::LANG_GROUP, 'Editar usuario');
                $data['pageDescription'] = trim("{$user->firstname} {$user->firstLastname}") . ' · ' . $data['typeName'];
                $data['breadcrumbs'] = $this->usersBreadcrumbs($data['pageTitle']);
                if (self::canChangeTypeOf((int) $user->id)) {
                    $data['pageSecondaryActions'] = [[
                        'text' => __(self::LANG_GROUP, 'Cambiar tipo'),
                        'url' => self::routeName('change-type-form', ['id' => (int) $user->id]),
                        'icon' => 'exchange alternate',
                    ]];
                }

                $this->helpController->render('panel/layout/header');
                $this->render('usuarios/form', $data);
                $this->helpController->render('panel/layout/footer');

                return $res;

            } else {

                throw new NotFoundException($req, $res);

            }

        } else {
            throw new NotFoundException($req, $res);
        }
    }

    /**
     * Si quien mira puede abrir el cambio de tipo de este usuario: root, con la ruta, y ni él mismo ni el de sistema.
     *
     * @param int $userID
     * @return bool
     */
    public static function canChangeTypeOf(int $userID): bool
    {
        $currentUser = getLoggedFrameworkUser();
        return $currentUser !== null
            && in_array((int) $currentUser->type, self::CAN_CHANGE_USER_TYPE, true)
            && (int) $currentUser->id !== $userID
            && !UsersModel::isSystemUser($userID)
            && self::allowedRoute('change-type-form', ['id' => $userID]);
    }

    /**
     * La pantalla de root para cambiar el tipo de un usuario (H184, fase 2). Sin ?type=, los tipos a los que puede pasar;
     * con él, el formulario de edición del tipo destino, que manda a users-change-type-request.
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function changeTypeForm(Request $req, Response $res)
    {
        $currentUser = getLoggedFrameworkUserOrFail();
        if (!in_array((int) $currentUser->type, self::CAN_CHANGE_USER_TYPE, true)) {
            return throw403($req, [
                'url' => self::routeName('list'),
            ]);
        }

        $id = $req->getAttribute('id', null);
        $id = Validator::isInteger($id) ? (int) $id : null;
        if ($id === null) {
            throw new NotFoundException($req, $res);
        }

        //A sí mismo, al de sistema o a uno que no existe: 404, como la edición de uno mismo ($is_same de formEditByType).
        if (UserTypeChange::subjectError($id, (int) $currentUser->id) !== null) {
            throw new NotFoundException($req, $res);
        }
        $user = new UsersModel($id);
        $fromType = (int) $user->type;
        $fromName = UsersModel::getTypeUserName($fromType) ?? (string) $fromType;
        $fullName = trim("{$user->firstname} {$user->firstLastname}");
        $title = __(self::LANG_GROUP, 'Cambiar tipo de usuario');
        set_title($title);

        $requestedType = $req->getQueryParam('type', null);
        $toType = null;
        if ($requestedType !== null) {
            $toType = Validator::isInteger($requestedType) ? (int) $requestedType : null;
            if ($toType === null || UserTypeChange::destinationError($fromType, $toType) !== null) {
                throw new NotFoundException($req, $res);
            }
        }

        //Sin la tabla del archivo, todo envío daría 503: se dice aquí, con y sin ?type=, en vez de ofrecer el formulario.
        if (UserTypeArchiveMapper::tableState() === false) {
            $this->helpController->render('panel/layout/header');
            $this->render('usuarios/select-type-user', [
                'types' => [],
                'title' => $title,
                'description' => $fullName,
                'breadcrumbs' => $this->changeTypeBreadcrumbs($id, $title),
                'unavailableMessage' => UserTypeChange::message(UserTypeChange::TABLE_MISSING),
            ]);
            $this->helpController->render('panel/layout/footer');
            return $res;
        }

        if ($toType === null) {
            $types = [];
            foreach (array_keys(UsersModel::getTypesUser()) as $code) {
                if (UserTypeChange::destinationError($fromType, (int) $code) !== null) {
                    continue;
                }
                $display = (string) UsersModel::getTypeUserName((int) $code);
                $types[] = [
                    'link' => self::routeName('change-type-form', ['id' => $id]) . '?' . http_build_query(['type' => (int) $code]),
                    'text' => $display,
                    'description' => strReplaceTemplate(__(self::LANG_GROUP, 'Pasar a ${type}'), ['${type}' => $display]),
                ];
            }
            $this->helpController->render('panel/layout/header');
            $this->render('usuarios/select-type-user', [
                'types' => $types,
                'title' => $title,
                'description' => strtr(__(self::LANG_GROUP, 'Elige el nuevo tipo de %s (hoy, %t).'), ['%s' => $fullName, '%t' => $fromName]),
                'breadcrumbs' => $this->changeTypeBreadcrumbs($id, $title),
                'cardIcon' => 'exchange alternate',
            ]);
            $this->helpController->render('panel/layout/footer');
            return $res;
        }

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('js/users-forms.js'),
        ], 'js');

        $toName = (string) UsersModel::getTypeUserName($toType);
        $status_options = UsersModel::statuses();
        unsetKeys(UsersModel::STATUSES_HIDDEN_ON_EDIT, $status_options);
        $confirmation = strtr(__(self::LANG_GROUP, '%s pasará de «%f» a «%t». Se cerrarán todas sus sesiones.'), ['%s' => (string) $user->username, '%f' => $fromName, '%t' => $toName]);
        $form = $this->render($this->formViewByType('edit', $toType), [
            'status_options' => array_flip($status_options),
            'edit_user' => $user,
            'formMode' => 'edit',
            'typeCode' => $toType,
            'formAction' => self::routeName('change-type-request'),
            'formConfirmation' => $confirmation,
        ], false);
        //Un formulario de edición reescrito por un proyecto no conoce $formAction: el envoltorio se lo pone (users-forms.js).
        $form = '<div data-change-type-target data-action="' . escape_html(self::routeName('change-type-request')) . '" data-type="' . $toType . '" data-confirmation-title="' . escape_html($title) . '" data-confirmation-message="' . escape_html($confirmation) . '">' . $form . '</div>';

        $this->helpController->render('panel/layout/header');
        $this->render('usuarios/form', [
            'form' => $form,
            'typeName' => $toName,
            'edit_user' => $user,
            'create' => false,
            //Sin las pestañas de foto y sesiones: aquí solo se cambia el tipo.
            'onlyProfile' => true,
            'pageTitle' => $title,
            'pageDescription' => strtr(__(self::LANG_GROUP, '%s · de «%f» a «%t». Solo cambian el tipo y la organización; el resto se edita en «Editar usuario».'), ['%s' => $fullName, '%f' => $fromName, '%t' => $toName]),
            'breadcrumbs' => $this->changeTypeBreadcrumbs($id, $title),
        ]);
        $this->helpController->render('panel/layout/footer');
        return $res;
    }

    /**
     * Root cambia el tipo de un usuario (H184, fase 2): el borde de UserTypeChange::change(). Cuerpo: id, type y, si el
     * destino la requiere, organization.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function changeTypeRequest(Request $request, Response $response)
    {
        $name = __(self::LANG_GROUP, 'Cambiar tipo de usuario');

        $currentUser = getLoggedFrameworkUserOrFail();
        if (!in_array((int) $currentUser->type, self::CAN_CHANGE_USER_TYPE, true)) {
            return self::changeTypeFailure($response, 403, __(self::LANG_GROUP, 'Solo un superadministrador puede cambiar el tipo de un usuario.'));
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $id = $body['id'] ?? null;
        $type = $body['type'] ?? null;
        if (!Validator::isInteger($id)) {
            return self::changeTypeFailure($response, 400, __(self::LANG_GROUP, 'El usuario indicado no es válido.'));
        }
        if (!Validator::isInteger($type)) {
            return self::changeTypeFailure($response, 400, __(self::LANG_GROUP, 'El tipo de usuario elegido no existe.'));
        }

        $result = UserTypeChange::change((int) $id, (int) $type, $body['organization'] ?? null, (int) $currentUser->id);
        if (!$result['success']) {
            $message = $result['code'] === UserTypeChange::ORGANIZATION_ADMINISTRATOR ? self::administratorMessage($result['organizations']) : $result['message'];
            return self::changeTypeFailure($response, UserTypeChange::HTTP_STATUS[$result['code']] ?? 500, $message);
        }

        return $response->withJson([
            'success' => true,
            'name' => $name,
            'message' => $result['message'],
            'values' => [
                'redirect' => true,
                'redirect_to' => self::routeName('form-edit', ['id' => (int) $id]),
            ],
        ]);
    }

    /**
     * La respuesta de un cambio de tipo rechazado: su código y su mensaje, que genericFormHandler enseña.
     *
     * @param Response $response
     * @param int $status
     * @param string $message
     * @return Response
     */
    private static function changeTypeFailure(Response $response, int $status, string $message): Response
    {
        return $response->withStatus($status)->withJson([
            'success' => false,
            'name' => __(self::LANG_GROUP, 'Cambiar tipo de usuario'),
            'message' => $message,
        ]);
    }

    /**
     * El rechazo de 1a con cada organización enlazada a su edición, donde se cambia el encargado, si quien mira puede abrirla.
     *
     * @param array<int,array{id:int,name:string}> $organizations
     * @return string HTML: los nombres van escapados
     */
    private static function administratorMessage(array $organizations): string
    {
        $names = array_map(function (array $organization): string {
            $name = '«' . escape_html($organization['name']) . '»';
            if (!OrganizationsController::allowedRoute('forms-edit', ['id' => $organization['id']])) {
                return $name;
            }
            $url = OrganizationsController::routeName('forms-edit', ['id' => $organization['id']]);
            return '<a href="' . escape_html($url) . '">' . $name . '</a>';
        }, $organizations);
        return strtr(__(self::LANG_GROUP, 'Es el encargado de %s. Asigna otro encargado antes de cambiarle el tipo.'), ['%s' => implode(', ', $names)]);
    }

    /**
     * Inicio › Usuarios › Editar usuario › la pantalla.
     *
     * @param int $userID
     * @param string $current Ya traducido
     * @return array<string|int,string|array{url:string}>
     */
    private function changeTypeBreadcrumbs(int $userID, string $current): array
    {
        $items = $this->usersBreadcrumbs(__(self::LANG_GROUP, 'Editar usuario'));
        array_pop($items);
        $items[__(self::LANG_GROUP, 'Editar usuario')] = ['url' => self::routeName('form-edit', ['id' => $userID])];
        $items[] = $current;
        return $items;
    }

    /**
     * Las migas de las pantallas de usuarios: Inicio › Usuarios (si se puede abrir) › la pantalla.
     *
     * @param string $current Ya traducido
     * @return array<string|int,string|array{url:string}> Para page-header.php, que las escapa
     */
    protected function usersBreadcrumbs(string $current): array
    {
        $items = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
        ];
        $listLink = self::routeName('list');
        if ($listLink !== '') {
            $items[__(self::LANG_GROUP, 'Usuarios')] = ['url' => $listLink];
        }
        $items[] = $current;
        return $items;
    }

    /**
     * Vista de perfil de usuario por tipo
     *
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function formProfileByType(Request $req, Response $res)
    {

        $onlyProfile = $req->getQueryParam('onlyProfile', 'no') === 'yes';
        $onlyImage = $req->getQueryParam('onlyImage', 'no') === 'yes';

        import_cropper();

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('js/users-forms.js'),
        ], 'js');

        $user = new UsersModel($this->user->id);

        if (!is_null($user->id)) {

            $type = $user->type;

            $data_form = [];
            $data_form['edit_user'] = $user;

            $form = $this->render($this->formViewByType('profile', (int) $type), array_merge($data_form, ['formMode' => 'profile', 'typeCode' => (int) $type]), false);

            $data = [];
            $data['form'] = $form;
            $data['typeName'] = UsersModel::getTypeUserName($type);
            $data['edit_user'] = $user;
            $data['avatar'] = AvatarModel::getAvatar($user->id);
            $data['hasAvatar'] = !is_null($data['avatar']);
            $data['create'] = false;
            $data['onlyProfile'] = $onlyProfile;
            $data['onlyImage'] = $onlyImage;
            //Solo el perfil propio lleva «Preferencias»; la pestaña la elige ?tab= desde el servidor (usuarios/form.php).
            $data['showPreferences'] = true;
            $requestedTab = $req->getQueryParam(self::PROFILE_TAB_PARAM, '');
            $data['requestedTab'] = is_string($requestedTab) ? (self::PROFILE_TAB_ALIASES[$requestedTab] ?? $requestedTab) : '';
            //Lo ELEGIDO (o «Como el sitio», PREFERENCE_SITE, sin meta) y lo que pone el sitio en cada grupo (H327).
            $userID = (int) $user->id;
            $data['textSize'] = AdminPanelController::preferenceChoiceOf($userID, AdminPanelController::TEXT_SIZE_META, AdminPanelController::TEXT_SIZES);
            $data['themeMode'] = AdminPanelController::preferenceChoiceOf($userID, AdminPanelController::THEME_MODE_META, AdminPanelController::THEME_MODES);
            $data['contrast'] = AdminPanelController::preferenceChoiceOf($userID, AdminPanelController::CONTRAST_META, AdminPanelController::CONTRASTS);
            $data['motion'] = AdminPanelController::preferenceChoiceOf($userID, AdminPanelController::MOTION_META, AdminPanelController::MOTIONS);
            $data['focus'] = AdminPanelController::preferenceChoiceOf($userID, AdminPanelController::FOCUS_META, AdminPanelController::FOCUSES);
            $data['textSpacing'] = AdminPanelController::preferenceChoiceOf($userID, AdminPanelController::TEXT_SPACING_META, AdminPanelController::TEXT_SPACINGS);
            $data['transparency'] = AdminPanelController::preferenceChoiceOf($userID, AdminPanelController::TRANSPARENCY_META, AdminPanelController::TRANSPARENCIES);
            $data['font'] = AdminPanelController::preferenceChoiceOf($userID, AdminPanelController::FONT_META, AdminPanelController::FONTS);
            $data['sitePreferences'] = [
                'themeMode' => SettingsController::accessibilityThemeMode(),
                'textSize' => SettingsController::accessibilityTextSize(),
                'contrast' => SettingsController::accessibilityContrast(),
                'motion' => SettingsController::accessibilityMotion(),
                'focus' => SettingsController::accessibilityFocus(),
                'textSpacing' => SettingsController::accessibilityTextSpacing(),
                'transparency' => SettingsController::accessibilityTransparency(),
                //La del sitio no va en <html>: es la de Colores › Fuente, y aquí solo se nombra.
                'font' => SettingsController::themeFont(),
            ];
            $data['pageTitle'] = __(self::LANG_GROUP, 'Mi cuenta');
            set_title($data['pageTitle']);
            $data['pageDescription'] = trim("{$user->firstname} {$user->firstLastname}") . ' · ' . $data['typeName'];
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                $data['pageTitle'],
            ];
            //La cuenta enlaza con el perfil público, y él con ella (PO, 2026-10-10): solo si el tipo lleva perfil.
            $data['pageSecondaryActions'] = UserTypes::shouldHaveProfile((int) $type) && MyProfileController::allowedRoute('my-profile') ? [
                ['text' => __(self::LANG_GROUP, 'Perfil público'), 'url' => MyProfileController::routeName('my-profile'), 'icon' => 'id card outline'],
            ] : [];

            $this->helpController->render('panel/layout/header');
            $this->render('usuarios/form', $data);
            $this->helpController->render('panel/layout/footer');

            return $res;

        } else {
            throw new NotFoundException($req, $res);
        }
    }

    /**
     * Este método espera recibir por POST: [username,password]
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @return Response
     */
    public function login(Request $request, Response $response)
    {

        $usernameParameter = new Parameter(
            'username',
            null,
            function ($value) {
                return is_string($value);
            },
            false,
            function ($value) {
                return trim(mb_strtolower($value));
            }
        );

        $passwordParameter = new Parameter(
            'password',
            null,
            function ($value) {
                return is_string($value);
            }
        );

        $twoFactorCode = new Parameter(
            'twoFactor',
            null,
            function ($value) {
                return is_string($value) || null;
            },
            true,
            function ($value) {
                return is_string($value) ? $value : '';
            }
        );

        $resolutionWidth = $request->getQueryParam('vp-w', null);
        $resolutionHeight = $request->getQueryParam('vp-h', null);
        //El que declara el cliente, si es base64 de un texto; si no, el de la cabecera.
        $declaredUserAgent = $request->getQueryParam('user-agent', null);
        $userAgent = is_string($declaredUserAgent) ? base64_decode($declaredUserAgent, true) : false;
        if ($userAgent === false || !mb_check_encoding($userAgent, 'UTF-8')) {
            $userAgent = is_string($_SERVER['HTTP_USER_AGENT'] ?? null) ? mb_scrub($_SERVER['HTTP_USER_AGENT'], 'UTF-8') : null;
        }
        $extraDataLog = [
            'dimensions' => [
                'w' => !is_null($resolutionWidth) ? (int) $resolutionWidth : null,
                'h' => !is_null($resolutionHeight) ? (int) $resolutionHeight : null,
            ],
            'userAgent' => $userAgent,
        ];

        $isExternalLogin = $request->getHeaderLine('isExternalLogin') === 'yes';

        $expectedParameters = new Parameters([
            $usernameParameter,
            $passwordParameter,
            $twoFactorCode,
            new Parameter(
                'overwriteSession',
                false,
                function ($value) {
                    return is_bool($value) || $value === 'yes' || $value === 'no';
                },
                true,
                function ($value) {
                    return $value === true || $value === 'yes';
                }
            ),
            //La clave pública del dispositivo de una app (ADR 0092 §2); sin ella, el acceso es el de siempre.
            new Parameter(
                'deviceKey',
                null,
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return trim((string) $value);
                }
            ),
        ]);

        $inputData = $request->getParsedBody();
        $inputData = is_array($inputData) ? $inputData : [];
        //Un nombre que el recorte deja vacío, como el '' exacto (parámetro que falta): si no, buscaría username = '' OR email = ''.
        if (is_string($inputData['username'] ?? null) && trim(mb_strtolower($inputData['username'])) === '') {
            $inputData['username'] = '';
        }
        $expectedParameters->setInputValues($inputData);

        $resultOperation = new ResultOperations([], 'Login', '');
        $resultOperation->setSingleOperation(true);
        $resultOperation->setValues([
            'auth' => false,
            'isAuth' => false,
            'token' => '',
            'error' => self::NO_ERROR,
            'user' => '',
            'message' => '',
            'userData' => [],
        ]);

        //Se verifica si ya existe una sesión activa
        $JWT = SessionToken::getJWTReceived();
        //La clave del dispositivo de una sesión de app, ya normalizada: solo se fija si el acceso abre una (ADR 0092 §2).
        $appDeviceKey = null;

        try {

            $expectedParameters->validate();

            $overwriteSession = $expectedParameters->getValue('overwriteSession');

            //Un token vivo de un usuario que ya no está activo no es una sesión abierta: sigue el acceso normal, que lo rechaza.
            $tokenData = UserSessions::jwtIsValid($JWT) ? BaseToken::getData($JWT) : null;
            $tokenUser = $tokenData instanceof \stdClass ? UsersModel::getBy((int) ($tokenData->id ?? 0), 'id') : null;
            //Y su organización la admite (la regla de index.php y de la suplantación): si no, el panel lo devolvería al acceso sin fin.
            $activeSession = $tokenUser !== null && !in_array($tokenUser->status, UsersModel::STATUSES_INACTIVE_EQUIVALENT) && Impersonation::organizationAllowsSession($tokenUser->organization);

            if (!$activeSession || $overwriteSession) {

                //Se selecciona un elemento que concuerde con el usuario
                //Sin escapeString(): where() con array ya liga el valor, y escapar lo alteraba (ADR 0009).
                $username = $usernameParameter->getValue();
                $password = $passwordParameter->getValue();

                //FRENO POR IP (otp_security): con la IP frenada, 429 antes de buscar el usuario o mirar la contraseña.
                $secondsToUnlockIP = OTPRateLimiter::loginSecondsToUnlock(OTPRateLimiter::clientIP());
                if ($secondsToUnlockIP > 0) {
                    return OTPRateLimiter::lockedLoginResponse($response, OTPRateLimiter::VIA_LOGIN_PASSWORD, (string) $username, $secondsToUnlockIP);
                }

                //Una sola cuenta aunque el texto nombre a dos (resolveByIdentifier, la exacta primero): la contraseña y el segundo factor se miran en ELLA.
                $user = UserIdentity::resolveByIdentifier((string) $username);
                //El usuario de sistema no entra nunca: se responde como a uno que no existe, antes de mirar contraseña u OTP.
                if ($user instanceof \stdClass && UsersModel::isSystemUser((int) $user->id)) {
                    $user = null;
                }
                $resultOperation->setValue('user', $username);

                //Verificación de existencia
                if ($user instanceof \stdClass) {

                    $user->status = (int) $user->status;
                    $userMapper = new UsersModel($user->id);
                    $requireAprobation = UsersModel::REQUIRE_APPROBATION_FOR_LOGIN;
                    $statusOk = $requireAprobation ? in_array($user->status, UsersModel::STATUSES_OK_FOR_LOGIN_ON_REQUIRE_APPROBATION) : in_array($user->status, UsersModel::STATUSES_OK_FOR_LOGIN_ON_NO_REQUIRE_APPROBATION);

                    //Organización, si aplica. Con Organizaciones apagado no se lee su tabla (H381).
                    $organizationID = $user->organization;
                    $organizationMapper = OrganizationsRoutes::enabled() && $organizationID !== null ? OrganizationMapper::objectToMapper(OrganizationMapper::getBy($organizationID, 'id')) : null;
                    $organizationOk = OrganizationMapper::statusAllowsSession($organizationMapper);

                    //LA CONTRASEÑA ANTES QUE EL ESTADO: sin ella buena, ningún mensaje dice si la cuenta existe ni cómo está (P201).
                    $otpIsValid = OTPHandler::checkValidityOTPForUser((string) $password, (int) $user->id);
                    $passwordIsValid = password_verify($password, $user->password);
                    //En toda cuenta que no puede entrar, con la contraseña buena o la mala: las dos pagan la misma consulta.
                    $underAttack = (!$statusOk || !$organizationOk) && OTPRateLimiter::loginAccountUnderAttack($user->username, self::MAX_ATTEMPTS);
                    //La contraseña mala, y bajo ataque la cuenta que no puede entrar (P223 a, marcada): la MISMA respuesta y el mismo registro.
                    $failAsWrongPassword = function (array $mark = []) use ($resultOperation, $user, $extraDataLog): void {
                        $resultOperation->setValue('error', self::INCORRECT_PASSWORD);
                        $resultOperation->setValue('message', $this->getMessage(self::INCORRECT_PASSWORD));
                        LoginAttemptsModel::addLogin(
                            (int) $user->id,
                            $user->username,
                            false,
                            $resultOperation->getValue('message'),
                            $extraDataLog + [OTPRateLimiter::EXTRA_DATA_VIA => OTPRateLimiter::VIA_LOGIN_PASSWORD] + $mark
                        );
                    };

                    if (!$passwordIsValid && !$otpIsValid) {

                        $failAsWrongPassword();

                        //Solo cuenta intentos la cuenta que podría entrar: la que está bloqueada, pendiente o inactiva se registra y no suma.
                        if ($statusOk && $organizationOk) {

                            $attempts = $user->failedAttempts >= self::MAX_ATTEMPTS ? (int) $user->failedAttempts : $this->mapper->updateAttempts($user->id);

                            //LA CUENTA SOLO SE BLOQUEA SI LOS FALLOS VIENEN DE VARIAS IP: desde una sola, la frena el límite por IP,
                            //y así quien sepa un usuario no puede dejarlo fuera. Responde como cualquier contraseña mala (P201).
                            if ($attempts >= self::MAX_ATTEMPTS && OTPRateLimiter::loginShouldBlockAccount($user->username)) {
                                $this->mapper->changeStatus(UsersModel::STATUS_USER_ATTEMPTS_BLOCK, $user->id);
                            }
                        }

                    } elseif (!Roles::roleExists((int) $user->type)) {

                        //Solo con la contraseña buena, como el resto de estados (P201): sin token ni borrado (P290, fase 1).
                        $resultOperation->setValue('error', self::INVALID_USER_TYPE);
                        $resultOperation->setValue('message', $this->getMessage(self::INVALID_USER_TYPE));
                        LoginAttemptsModel::addLogin(
                            (int) $user->id,
                            $user->username,
                            false,
                            $resultOperation->getValue('message'),
                            $extraDataLog
                        );

                    } elseif ($statusOk) {

                        if ($organizationOk) {

                            if ($isExternalLogin) {
                                if (!UserTypes::hasExternalLogin((int) $user->type)) {
                                    $resultOperation->setValue('error', self::NO_EXTERNAL_LOGIN_AVAILABLE);
                                    $resultOperation->setValue('message', __(self::LANG_GROUP, 'El usuario no está habilitado para usar este método de inicio de sesión'));
                                    return $response->withJson($resultOperation->getValues());
                                }
                            }

                            $require2FA = OTPHandler::isEnabled2FA($userMapper->id) && OTPHandler::wasViewedCurrentUserQRData($userMapper->id);
                            //LÍMITE DEL SEGUNDO FACTOR (otp_security): con el usuario o la IP bloqueados, 429 antes de mirar el código.
                            $secondsToUnlock = $require2FA ? OTPRateLimiter::secondsToUnlock($user->username, OTPRateLimiter::clientIP()) : 0;
                            if ($secondsToUnlock > 0) {
                                return OTPRateLimiter::lockedLoginResponse($response, OTPRateLimiter::VIA_LOGIN_TOTP, $user->username, $secondsToUnlock);
                            }
                            $twoFactorCodeValue = $twoFactorCode->getValue();
                            $twoFactorCodeValue = is_string($twoFactorCodeValue) ? $twoFactorCodeValue : '';
                            $twoFactorIsValid = OTPHandler::checkValidityTOTPForUser($twoFactorCodeValue, (int) $user->id);

                            //UNA SESIÓN DE APP solo con acceso externo, clave enviada, la renovación registrada, el llavero legible y la
                            //migración de las sesiones de app: sin una de las cinco, la clave se ignora y el acceso es el de siempre.
                            $deviceKeyValue = $expectedParameters->getValue('deviceKey');
                            $appLoginRequested = $isExternalLogin && is_string($deviceKeyValue) && $deviceKeyValue !== '' && \API\APIRoutes::ENABLE_USERS && !Config::app_keyring_unreadable() && UserSessions::hasAppColumns();
                            $appDeviceKey = $appLoginRequested ? UserSessions::normalizeDeviceKey((string) $deviceKeyValue) : null;

                            if ((!$require2FA || $twoFactorIsValid) && MaintenanceMode::stopsRole((int) $user->type)) {

                                //Tras contraseña y segundo factor (antes delataría el tipo); antes del código de un uso y de la sesión.
                                $resultOperation->setValue('error', self::MAINTENANCE_MODE);
                                $resultOperation->setValue('message', __('page503', 'El sitio está en mantenimiento y tu tipo de usuario no puede entrar ahora.'));
                                LoginAttemptsModel::addLogin(
                                    (int) $user->id,
                                    $user->username,
                                    false,
                                    $resultOperation->getValue('message'),
                                    $extraDataLog
                                );

                            } elseif ((!$require2FA || $twoFactorIsValid) && $appLoginRequested && $appDeviceKey === null) {

                                //Tras contraseña, segundo factor y mantenimiento: una clave inválida no abre sesión, y no cae a la web.
                                $resultOperation->setValue('error', self::INVALID_DEVICE_KEY);
                                $resultOperation->setValue('message', $this->getMessage(self::INVALID_DEVICE_KEY));
                                LoginAttemptsModel::addLogin(
                                    (int) $user->id,
                                    $user->username,
                                    false,
                                    $resultOperation->getValue('message'),
                                    $extraDataLog
                                );

                            } elseif (!$require2FA || $twoFactorIsValid) {

                                $resultOperation->setValue('auth', true);

                                //EL TOKEN DICE QUIÉN, NUNCA QUÉ ES (tipo, estado y organización, de la fila en cada
                                //petición); lleva además el identificador de su sesión, cuya fila manda (ADR 0026).
                                if ($appDeviceKey !== null) {
                                    //La sesión de app: token corto sin aud y la llave de renovación (ADR 0092 §2).
                                    $appSession = UserSessions::issueAppToken((int) $user->id, $appDeviceKey);
                                    $token = $appSession['token'];
                                    $resultOperation->setValue('refreshToken', $appSession['refreshToken']);
                                    $resultOperation->setValue('accessTokenExpiresAt', $appSession['accessTokenExpiresAt']);
                                    $resultOperation->setValue('accessTokenExpiresIn', $appSession['accessTokenExpiresIn']);
                                } else {
                                    $token = UserSessions::issueToken((int) $user->id, (bool) get_config('check_aud_on_auth'));
                                }
                                $resultOperation->setValue('token', $token);
                                //El código de un uso se gasta con la sesión ya abierta: si abrirla falla, el código sigue valiendo.
                                OTPHandler::toExpireOTPForUser((int) $user->id);
                                if ($otpIsValid && !$passwordIsValid) {
                                    TokenEvents::log(LogsMapper::MSG_TOKEN_USED, TokenEvents::KIND_ONE_USE_CODE, (int) $user->id, (string) $user->username);
                                }

                                //Valores de usuario devueltos, FILTRADOS POR LISTA BLANCA: se toma lo declarado,
                                //no se quita lo que sobra. Así una columna nueva no viaja sola al navegador.
                                $userReadable = $userMapper->humanReadable();
                                $userLoginData = [];
                                foreach (self::LOGIN_USER_DATA_FIELDS as $campo) {
                                    if (array_key_exists($campo, $userReadable)) {
                                        $userLoginData[$campo] = $userReadable[$campo];
                                    }
                                }
                                $userLoginData['misc'] = [
                                    'avatar' => AvatarModel::getAvatar($userMapper->id),
                                ];

                                foreach ($userReadable as $k => $i) {
                                    if (str_contains($k, 'META:')) {
                                        $userLoginData['misc'][str_replace('META:', '', $k)] = $i;
                                    }
                                }

                                $resultOperation->setValue('userData', $userLoginData);

                                $this->mapper->resetAttempts($user->id);

                                LoginAttemptsModel::addLogin(
                                    (int) $user->id,
                                    $user->username,
                                    true,
                                    '',
                                    $extraDataLog
                                );

                                //La cookie, solo al JavaScript del propio sitio (X-Requested-With) y NUNCA a una sesión de app: un
                                //formulario de otro sitio no puede mandarla, y sin esto metería su sesión aquí. El cuerpo, para la API.
                                if ($request->isXhr() && $appDeviceKey === null) {
                                    SessionCookie::put($token);
                                }

                            } else {

                                $resultOperation->setValue('error', self::INVALID_TWO_FACTOR_CODE);
                                $resultOperation->setValue('message', $this->getMessage(self::INVALID_TWO_FACTOR_CODE));
                                //El fallo del segundo factor no suma failedAttempts: lo cuenta el límite de OTPRateLimiter, por su vía.
                                LoginAttemptsModel::addLogin(
                                    (int) $user->id,
                                    $user->username,
                                    false,
                                    $resultOperation->getValue('message'),
                                    $extraDataLog + [OTPRateLimiter::EXTRA_DATA_VIA => OTPRateLimiter::VIA_LOGIN_TOTP]
                                );

                            }

                        } elseif ($underAttack) {

                            $failAsWrongPassword(['statusWithheld' => true]);

                        } else {

                            $errorType = self::ORGANIZATION_IS_NOT_ACTIVE;
                            $errorTypeMessage = vsprintf($this->getMessage(self::ORGANIZATION_IS_NOT_ACTIVE), [$organizationMapper !== null ? $organizationMapper->name : '']);

                            $resultOperation->setValue('error', $errorType);
                            $resultOperation->setValue('message', $errorTypeMessage);

                            LoginAttemptsModel::addLogin(
                                $user->id,
                                $username,
                                false,
                                $resultOperation->getValue('message'),
                                $extraDataLog
                            );

                        }

                    } elseif ($underAttack) {

                        $failAsWrongPassword(['statusWithheld' => true]);

                    } else {

                        if ($user->status == UsersModel::STATUS_USER_ATTEMPTS_BLOCK) {

                            $errorType = self::BLOCKED_FOR_ATTEMPTS;
                            $errorTypeMessage = vsprintf($this->getMessage(self::BLOCKED_FOR_ATTEMPTS), [$user->username]);

                        } elseif ($user->status == UsersModel::STATUS_USER_APPROVED_PENDING && $requireAprobation) {

                            $errorType = self::APPROVED_PENDING;
                            $errorTypeMessage = vsprintf($this->getMessage(self::APPROVED_PENDING), [$user->username]);

                        } else {

                            $errorType = self::INACTIVE_USER;
                            $errorTypeMessage = vsprintf($this->getMessage(self::INACTIVE_USER), [$user->username]);

                        }

                        $resultOperation->setValue('error', $errorType);
                        $resultOperation->setValue('message', $errorTypeMessage);

                        LoginAttemptsModel::addLogin(
                            null,
                            $username,
                            false,
                            $resultOperation->getValue('message'),
                            $extraDataLog
                        );

                    }

                } else {

                    //Quien no existe responde como una contraseña mala y paga el mismo password_verify() (P201, G2).
                    //RETORNO-IGNORADO: solo iguala el tiempo; el hash es de relleno y no casa con nada.
                    password_verify((string) $password, self::TIMING_DUMMY_HASH);
                    $resultOperation->setValue('error', self::INCORRECT_PASSWORD);
                    $resultOperation->setValue('message', $this->getMessage(self::INCORRECT_PASSWORD));
                    LoginAttemptsModel::addLogin(
                        null,
                        $username,
                        false,
                        $resultOperation->getValue('message'),
                        $extraDataLog + [OTPRateLimiter::EXTRA_DATA_VIA => OTPRateLimiter::VIA_LOGIN_PASSWORD]
                    );

                }
            } else {
                $resultOperation->setValue('auth', false);
                $resultOperation->setValue('isAuth', true);
                $resultOperation->setValue('error', self::ACTIVE_SESSION);
                $resultOperation->setValue('message', $this->getMessage(self::ACTIVE_SESSION));
            }

        } catch (MissingRequiredParameterException $e) {

            //Un parámetro que falta o de otro tipo es el uso de un cliente mal formado (o de un robot), no un fallo: anotarlo
            //llenaba el registro de errores con el uso normal (H522, como H511).
            $resultOperation->setValue('error', self::MISSING_OR_UNEXPECTED_PARAMS);
            $resultOperation->setValue('message', $e->getMessage());
        } catch (ParsedValueException $e) {

            $resultOperation->setValue('error', self::GENERIC_ERROR);
            $resultOperation->setValue('message', __(self::LANG_GROUP, 'Ha ocurrido un error desconocido con los valores ingresados.'));
            log_exception($e);
        } catch (InvalidParameterValueException $e) {

            $resultOperation->setValue('error', self::GENERIC_ERROR);
            $resultOperation->setValue('message', $e->getMessage());
        }

        //La llave de renovación de una sesión de app no se guarda en ninguna caché intermedia.
        if ($appDeviceKey !== null) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }
        return $response->withJson($resultOperation->getValues());
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function verifySession(Request $request, Response $response)
    {
        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Verificar sesión'), '');
        $resultOperation->setSingleOperation(true);
        $resultOperation->setValues([
            'auth' => false,
            'isAuth' => false,
        ]);

        //Se verifica si ya existe una sesión activa
        $JWT = SessionToken::getJWTReceived();
        //Como index.php: un usuario suspendido no tiene usuario actual; si no, login.js recargaría el acceso sin fin (H217).
        $isActiveSession = UserSessions::jwtIsValid($JWT) && getLoggedFrameworkUser() !== null;
        $resultOperation->setValue('isAuth', $isActiveSession);
        //Verificar status de la organización si aplica
        $currentUser = getLoggedFrameworkUser();
        if ($currentUser !== null) {
            $organizationID = $currentUser->organization;
            //Con Organizaciones apagado no se lee su tabla (H381).
            $organizationMapper = OrganizationsRoutes::enabled() && $organizationID !== null ? OrganizationMapper::objectToMapper(OrganizationMapper::getBy($organizationID, 'id')) : null;
            if (!OrganizationMapper::statusAllowsSession($organizationMapper)) {
                $resultOperation->setValue('isAuth', false);
            }
        }
        //La cookie, al día: con sesión se vuelve a poner (pasa a HttpOnly la que escribía el JavaScript hasta la 10.5); sin
        //ella, se borra la que llegó. Solo si el token vino EN la cookie: uno de cabecera no se copia a ella, ni la borra.
        if (!SessionToken::receivedByHeader() && is_string($JWT) && $JWT !== '') {
            if ($resultOperation->getValue('isAuth') === true) {
                SessionCookie::put($JWT);
            } else {
                SessionCookie::forget();
            }
        }
        return $response->withJson($resultOperation->getValues());
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function deleteAccount(Request $request, Response $response)
    {
        $currentUser = getLoggedFrameworkUser();
        $result = [
            'success' => false,
        ];
        if ($currentUser !== null) {
            $mapper = $currentUser->getMapper();
            $statusBefore = (int) $mapper->status;
            $mapper->status = UsersModel::STATUS_USER_DELETED;
            $result['success'] = $mapper->update();
            if ($result['success']) {
                //RETORNO-IGNORADO: la baja ya está hecha; cerrar sus sesiones no cambia la respuesta.
                UsersModel::closeSessionsIfInactivated((int) $mapper->id, $statusBefore, UsersModel::STATUS_USER_DELETED);
            }
        }
        return $response->withJSON($result);
    }

    /**
     * Un administrador cierra todas las sesiones de un usuario (ADR 0026). No emite token.
     *
     * LISTA BLANCA, no negra: quien pide tiene que ser root o administrador general, comprobado AQUÍ además de en la
     * ruta; y si el destino es root, quien pide también. Un rol nuevo no hereda el poder de echar a root.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function revokeUserSessions(Request $request, Response $response)
    {
        $name = __(self::LANG_GROUP, 'Cerrar sesiones');
        $fail = function (int $status, string $message) use ($response, $name): Response {
            return $response->withStatus($status)->withJson([
                'success' => false,
                'name' => $name,
                'message' => $message,
            ]);
        };

        $currentUser = getLoggedFrameworkUserOrFail();
        $currentType = (int) $currentUser->type;
        if (!in_array($currentType, self::CAN_REVOKE_USER_SESSIONS, true)) {
            return $fail(403, __(self::LANG_GROUP, 'No tiene permisos para cerrar las sesiones de otro usuario.'));
        }

        $body = $request->getParsedBody();
        $id = is_array($body) && array_key_exists('id', $body) ? $body['id'] : null;
        if (!Validator::isInteger($id) || (int) $id < 1) {
            return $fail(400, __(self::LANG_GROUP, 'El usuario indicado no es válido.'));
        }

        $target = new UsersModel((int) $id);
        //Un eliminado, como uno que no existe (P380): ni se le escribe la marca ni se le deja un aviso.
        if ($target->id === null || (int) $target->status === UsersModel::STATUS_USER_DELETED) {
            return $fail(404, __(self::LANG_GROUP, 'El usuario no existe.'));
        }

        if ((int) $target->type === UsersModel::TYPE_USER_ROOT && $currentType !== UsersModel::TYPE_USER_ROOT) {
            return $fail(403, __(self::LANG_GROUP, 'Solo un superadministrador puede cerrar las sesiones de otro superadministrador.'));
        }

        //La jerarquía de las sesiones ajenas (P133): fuera de root, solo sobre rangos estrictamente menores.
        $currentOrganization = $currentUser->organization ?? null;
        if (!UserSessions::canActOn($currentType, is_numeric($currentOrganization) ? (int) $currentOrganization : null, (int) $target->type, $target->organization !== null ? (int) $target->organization : null)) {
            return $fail(403, __(self::LANG_GROUP, 'No tiene permisos para cerrar las sesiones de otro usuario.'));
        }

        if (!(new UsersModel())->revokeSessions((int) $target->id)) {
            return $fail(500, __(self::LANG_GROUP, 'No se pudieron cerrar las sesiones.'));
        }

        LogsMapper::addLog(LogsMapper::MSG_REVOKE_USER_SESSIONS, [
            '%username%' => $currentUser->username,
            '%target%' => $target->username,
        ], 'id', (string) $target->id, UsersModel::TABLE);
        //RETORNO-IGNORADO: el aviso no cambia la respuesta; no avisa si es el propio usuario.
        AccountChangeNotice::notify((int) $target->id, AccountChangeNotice::ALL_SESSIONS);

        return $response->withJson([
            'success' => true,
            'name' => $name,
            //El aviso se pinta como HTML y el nombre lo elige el propio usuario: va escapado.
            'message' => strReplaceTemplate(__(self::LANG_GROUP, 'Se cerraron todas las sesiones de %s.'), ['%s' => escape_html($target->username)]),
        ]);
    }

    /**
     * Si se puede ofrecer el cierre de sesiones de este usuario: la misma regla de root que aplica la ruta.
     *
     * @param int $targetType
     * @return bool
     */
    public static function canRevokeSessionsOf(int $targetType): bool
    {
        $currentUser = getLoggedFrameworkUser();
        if ($currentUser === null || !self::allowedRoute('revoke-sessions-request')) {
            return false;
        }
        $currentType = (int) $currentUser->type;
        //Con la jerarquía de P133: el administrador general no actúa sobre otro administrador general.
        return in_array($currentType, self::CAN_REVOKE_USER_SESSIONS, true)
            && ($targetType !== UsersModel::TYPE_USER_ROOT || $currentType === UsersModel::TYPE_USER_ROOT)
            && ($currentType === UsersModel::TYPE_USER_ROOT || UserSessions::rank($targetType) < UserSessions::rank($currentType));
    }

    /**
     * Registra un usuario nuevo desde el panel: el borde de users-register-request. Aplica la política del formulario
     * de alta (canCreateUser) y delega en el núcleo.
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @return Response
     */
    public function register(Request $request, Response $response)
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        //Con Organizaciones apagado el servidor manda (P384 a): toda alta va a la global, llegue lo que llegue.
        if (!OrganizationsRoutes::enabled()) {
            $body['organization'] = OrganizationMapper::INITIAL_ID_GLOBAL;
            $request = $request->withParsedBody($body);
        }
        $type = $body['type'] ?? null;
        $status = $body['status'] ?? null;
        $organization = $body['organization'] ?? null;
        //Sin tipo o estado enteros no hay alta: la validación del núcleo la rechaza con su mensaje.
        if (Validator::isInteger($type) && Validator::isInteger($status)) {
            $organization = Validator::isInteger($organization) ? (int) $organization : null;
            if (!self::canCreateUser(new UsersModel(getLoggedFrameworkUserOrFail()->id), (int) $type, $organization, (int) $status)) {
                return throw403($request);
            }
        }
        return $this->createUserFromRequest($request, $response);
    }

    /**
     * El núcleo del alta: valida, comprueba duplicados, guarda y responde.
     *
     * ATENCIÓN: no comprueba quién da el alta. Cada borde HTTP aplica su política (register() la del panel,
     * APIController la del alta pública); ninguna ruta debe apuntar aquí.
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @return Response
     */
    public function createUserFromRequest(Request $request, Response $response): Response
    {

        $operation_name = __(self::LANG_GROUP, 'Creación de usuario');

        $result = new ResultOperations([
            new Operation($operation_name),
        ], $operation_name);

        $parametersExcepted = new Parameters([
            new Parameter(
                'username',
                null,
                function ($value) {
                    return is_string($value);
                },
                false,
                function ($value) {
                    return mb_strtolower($value);
                }
            ),
            new Parameter(
                'email',
                null,
                function ($value) {
                    return is_string($value);
                },
                false,
                function ($value) {
                    return mb_strtolower($value);
                }
            ),
            new Parameter(
                'password',
                null,
                function ($value) {
                    return is_string($value);
                }
            ),
            new Parameter(
                'password2',
                null,
                function ($value) {
                    return is_string($value);
                }
            ),
            new Parameter(
                'firstname',
                null,
                function ($value) {
                    return is_string($value);
                },
                false,
                function ($value) {
                    return self::uppercaseInitials($value);
                }
            ),
            new Parameter(
                'secondname',
                '',
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return self::uppercaseInitials($value);
                }
            ),
            new Parameter(
                'first_lastname',
                null,
                function ($value) {
                    return is_string($value);
                },
                false,
                function ($value) {
                    return self::uppercaseInitials($value);
                }
            ),
            new Parameter(
                'second_lastname',
                '',
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return self::uppercaseInitials($value);
                }
            ),
            new Parameter(
                'type',
                null,
                function ($value) {
                    return Validator::isInteger($value);
                }
            ),
            new Parameter(
                'status',
                null,
                function ($value) {
                    return Validator::isInteger($value);
                }
            ),
            new Parameter(
                'organization',
                null,
                function ($value) {
                    return Validator::isInteger($value) || is_null($value);
                },
                true,
                function ($value) {
                    return Validator::isInteger($value) ? (int) $value : $value;
                }
            ),
        ]);

        //Sin cuerpo, getParsedBody() da null: con [] la validación responde su 400, no un TypeError.
        $body = $request->getParsedBody();
        $parametersExcepted->setInputValues(is_array($body) ? $body : []);

        $message_create = __(self::LANG_GROUP, 'Usuario creado.');
        $message_duplicate_email = __(self::LANG_GROUP, 'Ya existe un usuario con ese email.');
        $message_duplicate_user = __(self::LANG_GROUP, 'Ya existe un usuario con ese nombre de usuario.');
        $message_duplicate_all = __(self::LANG_GROUP, 'Ya existe un usuario con ese email y nombre de usuario.');
        $message_password_unmatch = __(self::LANG_GROUP, 'Las contraseñas no coinciden.');
        $message_organization_required = __(self::LANG_GROUP, 'Debe seleccionar una organización.');
        $message_unknow_error = __(self::LANG_GROUP, 'Ha ocurrido un error inesperado.');

        try {

            $parametersExcepted->validate();

            $username = $parametersExcepted->getValue('username');
            $email = $parametersExcepted->getValue('email');
            $password = $parametersExcepted->getValue('password');
            $password2 = $parametersExcepted->getValue('password2');
            $firstname = $parametersExcepted->getValue('firstname');
            $secondname = $parametersExcepted->getValue('secondname');
            $first_lastname = $parametersExcepted->getValue('first_lastname');
            $second_lastname = $parametersExcepted->getValue('second_lastname');
            $type = $parametersExcepted->getValue('type');
            $organization = $parametersExcepted->getValue('organization');
            $status = $parametersExcepted->getValue('status');

            //Solo caracteres válidos al crearse (P427 d): se pintan en avisos, listados y correos.
            if (!UserIdentity::usernameIsValid((string) $username)) {
                $result->setMessage(__(self::LANG_GROUP, 'El nombre de usuario solo admite letras sin tildes, números y los signos . _ @ + -, de 3 a 255 caracteres.'));
                return $response->withJson($result);
            }
            if (!UserIdentity::emailIsValid((string) $email)) {
                $result->setMessage(__(self::LANG_GROUP, 'El correo no es válido: sin comillas, espacios ni los signos < y >.'));
                return $response->withJson($result);
            }

            //Ni el usuario ni el correo pueden nombrar ya a otra cuenta, en ninguna de las dos columnas ni con otras mayúsculas.
            $username_duplicate = UserIdentity::identifierTaken((string) $username);
            $email_duplicate = UserIdentity::identifierTaken((string) $email);

            $password_match = $password === $password2;

            if (trim((string) $password) === '') {
                $result->setMessage(__(self::LANG_GROUP, 'La contraseña no puede estar vacía.'));
                return $response->withJson($result);
            }
            if (self::passwordHasInvalidCharacter($password) || self::passwordHasInvalidCharacter($password2)) {
                $result->setMessage(__(self::LANG_GROUP, 'La contraseña tiene un carácter no válido.'));
                return $response->withJson($result);
            }
            if (self::passwordTooLong($password) || self::passwordTooLong($password2)) {
                $result->setMessage(__(self::LANG_GROUP, 'La contraseña es demasiado larga: como mucho 72 caracteres, menos si lleva tildes o emojis.'));
                return $response->withJson($result);
            }

            //Validar que la organización sea obligatoria si el tipo la requiere (UserTypes::requiresOrganization())
            //Apagado, siempre la global (P384 a): ni se exige la que llegue ni se lee su tabla (H381).
            if (UserTypes::requiresOrganization((int) $type) && !OrganizationsRoutes::enabled()) {
                $organization = OrganizationMapper::INITIAL_ID_GLOBAL;
            } elseif (UserTypes::requiresOrganization((int) $type)) {
                if (!Validator::isInteger($organization)) {
                    $result
                        ->setMessage($message_organization_required);
                    return $response->withJson($result);
                }
                //Sin esto, una que no existe llega a la clave foránea y sale como error interno.
                if (!OrganizationMapper::existsNotDeletedByID((int) $organization)) {
                    $result
                        ->setMessage(__(self::LANG_GROUP, 'La organización indicada no existe.'));
                    return $response->withJson($result);
                }
            }

            if (!$username_duplicate && !$email_duplicate && $password_match) {

                $userMapper = new UsersModel();

                $userMapper->username = $username;
                $userMapper->email = $email;
                $userMapper->password = password_hash($password, \PASSWORD_DEFAULT);
                $userMapper->firstname = $firstname;
                $userMapper->secondname = $secondname;
                $userMapper->firstLastname = $first_lastname;
                $userMapper->secondLastname = $second_lastname;
                $userMapper->type = $type;
                $userMapper->status = $status;
                $userMapper->failedAttempts = 0;
                $userMapper->createdAt = new \DateTime();
                $userMapper->modifiedAt = $userMapper->createdAt;

                //Asignar la organización si el tipo la requiere (UserTypes::requiresOrganization())
                if (UserTypes::requiresOrganization((int) $type)) {
                    $userMapper->organization = $organization;
                }

                $success = $userMapper->save();

                if ($success) {

                    //El perfil se crea aquí, no al leerlo ni en cada petición: la creación vive en los caminos de escritura.
                    if ($userMapper->id !== null) {
                        //RETORNO-IGNORADO: el alta ya se guardó; un tipo sin perfil da true y uno que falle lo rellena profiles-create-missing.
                        UserProfileMapper::ensureFor((int) $userMapper->id);
                    }

                    //Un pendiente de una organización aprobada se aprueba aquí, al crearlo; navegar ya no lo hace (P220 b).
                    //Salvo el administrador de organización que se registra desde fuera en una que ya existía: ese espera.
                    $awaitsOwnApproval = $request->getAttribute(self::ATTRIBUTE_EXTERNAL_SIGNUP_TO_EXISTING_ORGANIZATION) === true && (int) $userMapper->type === UsersModel::TYPE_USER_ADMIN_ORG;
                    if (SystemApprovalsRoutes::enabled() && !$awaitsOwnApproval) {
                        //RETORNO-IGNORADO: la respuesta del alta es la misma, quede aprobado o pendiente.
                        UsersApprovalHandler::approveIfOrganizationApproved($userMapper);
                    }

                    $result->setValue('reload', true);

                    $result
                        ->setMessage($message_create);
                    //La operación se creó con este nombre en el constructor: si faltara, es un fallo de verdad.
                    ($result->operation($operation_name) ?? throw new \LogicException('La operación del resultado no existe.'))->setSuccess(true);

                } else {

                    $result
                        ->setMessage($message_unknow_error);

                }

            } else {

                if (!$password_match) {

                    $result
                        ->setMessage($message_password_unmatch);

                } elseif ($username_duplicate && $email_duplicate) {

                    $result
                        ->setMessage($message_duplicate_all);

                } elseif ($username_duplicate) {

                    $result
                        ->setMessage($message_duplicate_user);

                } elseif ($email_duplicate) {

                    $result
                        ->setMessage($message_duplicate_email);

                }

            }

        } catch (\PDOException $e) {
            $reference = log_exception($e);

            //Apagado, toda alta va a la global sin leer su tabla: si falta, la clave foránea lo dice y aquí se nombra (H381).
            //Solo a quien tiene sesión (el panel): al alta pública sin sesión, el genérico, que no cuenta cómo está la instalación.
            $missingGlobal = !OrganizationsRoutes::enabled() && getLoggedFrameworkUser() !== null && (int) ($e->errorInfo[1] ?? 0) === 1452 && str_contains($e->getMessage(), 'FOREIGN KEY (`organization`)');
            $result
                ->setMessage($missingGlobal ? __(self::LANG_GROUP, 'No existe la organización global (-10), donde va toda alta con Organizaciones apagado. Restáurala (databases/piecesphp_data.sql) antes de dar altas.') : CustomSlimErrorHandler::genericMessage($reference));

        } catch (MissingRequiredParameterException|InvalidParameterValueException|ParsedValueException $e) {

            $result->setMessage($e->getMessage());
            log_exception($e);

        } catch (\Exception $e) {
            $reference = log_exception($e);

            $result
                ->setMessage(CustomSlimErrorHandler::genericMessage($reference));

        }

        return $response->withJson($result);

    }

    /**
     * Un POST no concede más que su GET (pendientes.md 380): lo que el formulario de edición no deja hacer, la
     * petición tampoco. El permiso del formulario, la autoridad sobre el tipo, sus estados y, sin poder sobre todas
     * las organizaciones, solo usuarios de la propia y sin moverlos.
     *
     * @param UsersModel $actor
     * @param UsersModel $target
     * @param int|null $organization La que trae la petición
     * @param int|null $status El que trae la petición
     * @return bool
     */
    private static function canEditOtherUser(UsersModel $actor, UsersModel $target, ?int $organization, ?int $status): bool
    {
        if (UsersModel::isSystemUser($target->id !== null ? (int) $target->id : null)) {
            return false;
        }
        if (!Roles::hasPermissions('users-form-edit', (int) $actor->type, true) || !Roles::roleExists((int) $target->type) || !$actor->hasAuthorityOver((int) $target->type)) {
            return false;
        }
        //Lista blanca: los estados que ofrece el formulario de edición, no «todo menos los ocultos».
        if ($status !== null && !in_array($status, array_diff(array_keys(UsersModel::STATUSES), UsersModel::STATUSES_HIDDEN_ON_EDIT), true)) {
            return false;
        }
        if (self::restrictedToOwnOrganization((int) $actor->type)) {
            $own = $actor->organization;
            if ($own === null || $target->organization != $own || ($organization !== null && $organization != $own)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Si quien actúa solo puede con los usuarios de su organización. Con el módulo apagado la organización no cuenta: ni
     * concede ni recorta, y decide solo el rol (P384 a).
     *
     * @param int $actorType
     * @return bool
     */
    private static function restrictedToOwnOrganization(int $actorType): bool
    {
        return OrganizationsRoutes::enabled() && !OrganizationMapper::canModifyAnyOrganization($actorType);
    }

    /**
     * Si el actor puede gestionar al destino: es él mismo, o podría abrir su formulario de edición (la regla de
     * canEditOtherUser sin estado ni organización pedidos). La usan el GET de edición y el avatar (pendientes.md 382).
     *
     * @param UsersModel $actor
     * @param UsersModel $target
     * @return bool
     */
    public static function canManageUser(UsersModel $actor, UsersModel $target): bool
    {
        if ($actor->id !== null && $actor->id == $target->id) {
            return true;
        }
        return $target->id !== null && self::canEditOtherUser($actor, $target, null, null);
    }

    /**
     * Si «Agregar usuario» le ofrece a quien actúa ese tipo: asignable con rol, creable y bajo su autoridad. La misma
     * regla para la pantalla, el alta y la importación (H797): una copia en otro sitio se desviaría.
     *
     * @param UsersModel $actor
     * @param int $type
     * @return bool
     */
    public static function offersTypeToCreate(UsersModel $actor, int $type): bool
    {
        return isset(UsersModel::getTypesUser()[$type]) && UserTypes::isCreatable($type) && $actor->hasAuthorityOver($type);
    }

    /**
     * Lo mismo para el alta: lo que ofrece el formulario de creación de ese tipo.
     *
     * @param UsersModel $actor
     * @param int $type
     * @param int|null $organization
     * @param int $status
     * @return bool
     */
    private static function canCreateUser(UsersModel $actor, int $type, ?int $organization, int $status): bool
    {
        if (!Roles::hasPermissions('users-form-create', (int) $actor->type, true) || !self::offersTypeToCreate($actor, $type)) {
            return false;
        }
        //Lista blanca: los estados que ofrece el formulario de alta.
        if (!in_array($status, array_diff(array_keys(UsersModel::STATUSES), UsersModel::STATUSES_HIDDEN_ON_CREATION), true)) {
            return false;
        }
        if (UserTypes::requiresOrganization((int) $type) && self::restrictedToOwnOrganization((int) $actor->type)) {
            $own = $actor->organization;
            if ($own === null || $organization != $own) {
                return false;
            }
        }
        return true;
    }

    /**
     * Edita un usuario
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @return Response
     */
    public function edit(Request $request, Response $response)
    {

        $operation_name = __(self::LANG_GROUP, 'Edición de usuario');

        $result = new ResultOperations([
            new Operation($operation_name),
        ], $operation_name);

        $parametersExcepted = new Parameters([
            new Parameter(
                'id',
                null,
                function ($value) {
                    return Validator::isInteger($value);
                }
            ),
            new Parameter(
                'username',
                null,
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return mb_strtolower($value);
                }
            ),
            new Parameter(
                'email',
                null,
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return mb_strtolower($value);
                }
            ),
            new Parameter(
                'is_profile',
                false,
                function ($value) {
                    return is_string($value) || is_bool($value);
                },
                true,
                function ($value) {
                    return is_string($value) ? $value == 'yes' : $value === true;
                }
            ),
            new Parameter(
                'current-password',
                null,
                function ($value) {
                    return is_string($value) || is_null($value);
                },
                true
            ),
            new Parameter(
                'password',
                null,
                function ($value) {
                    return is_string($value) || is_null($value);
                },
                true
            ),
            new Parameter(
                'password2',
                null,
                function ($value) {
                    return is_string($value) || is_null($value);
                },
                true
            ),
            new Parameter(
                'firstname',
                null,
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return self::nameInitialsOrReject('firstname', $value);
                }
            ),
            new Parameter(
                'secondname',
                '',
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return self::nameInitialsOrReject('secondname', $value);
                }
            ),
            new Parameter(
                'first_lastname',
                null,
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return self::nameInitialsOrReject('first_lastname', $value);
                }
            ),
            new Parameter(
                'second_lastname',
                '',
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return self::nameInitialsOrReject('second_lastname', $value);
                }
            ),
            new Parameter(
                'status',
                null,
                function ($value) {
                    return Validator::isInteger($value);
                },
                true
            ),
            new Parameter(
                'organization',
                null,
                function ($value) {
                    return Validator::isInteger($value) || is_null($value);
                },
                true,
                function ($value) {
                    return Validator::isInteger($value) ? (int) $value : $value;
                }
            ),
        ]);

        //Sin cuerpo, getParsedBody() da null: con [] la validación responde su 400, no un TypeError.
        $body = $request->getParsedBody();
        $parametersExcepted->setInputValues(is_array($body) ? $body : []);

        $message_edit = __(self::LANG_GROUP, 'Usuario editado.');
        $message_duplicate_email = __(self::LANG_GROUP, 'Ya existe un usuario con ese email.');
        $message_duplicate_user = __(self::LANG_GROUP, 'Ya existe un usuario con ese nombre de usuario.');
        $message_duplicate_all = __(self::LANG_GROUP, 'Ya existe un usuario con ese email y nombre de usuario.');
        $message_password_unmatch = __(self::LANG_GROUP, 'Las contraseñas no coinciden.');
        $message_password_wrong = __(self::LANG_GROUP, 'La contraseña es errónea.');
        $message_organization_required = __(self::LANG_GROUP, 'Debe seleccionar una organización.');
        $message_unknow_error = __(self::LANG_GROUP, 'Ha ocurrido un error inesperado.');

        try {

            $parametersExcepted->validate();

            $isProfile = $parametersExcepted->getValue('is_profile');

            $parametersExcepted->getParameter('username')->setOptional($isProfile);
            $parametersExcepted->getParameter('email')->setOptional($isProfile);
            $parametersExcepted->getParameter('firstname')->setOptional($isProfile);
            $parametersExcepted->getParameter('first_lastname')->setOptional($isProfile);
            $parametersExcepted->getParameter('status')->setOptional($isProfile);

            $parametersExcepted->validate();

            foreach (['username' => 'user', 'email' => 'email-standard', 'firstname' => 'firstname', 'secondname' => 'secondname', 'first_lastname' => 'first-lastname', 'second_lastname' => 'second-lastname'] as $textField => $textLabel) {
                $textValue = $parametersExcepted->getValue($textField);
                if (is_string($textValue) && mb_strlen($textValue) > self::TEXT_FIELD_MAX_LENGTH) {
                    $result->setMessage(strReplaceTemplate(__(self::LANG_GROUP, '${field} admite como mucho ${max} caracteres.'), [
                        '${field}' => __(self::LANG_GROUP, $textLabel),
                        '${max}' => (string) self::TEXT_FIELD_MAX_LENGTH,
                    ]));
                    return $response->withJson($result);
                }
            }

            $id = $parametersExcepted->getValue('id');
            $username = $parametersExcepted->getValue('username');
            $email = $parametersExcepted->getValue('email');
            $currentPassword = $parametersExcepted->getValue('current-password');
            $password = $parametersExcepted->getValue('password');
            $password2 = $parametersExcepted->getValue('password2');
            $firstname = $parametersExcepted->getValue('firstname');
            $secondname = $parametersExcepted->getValue('secondname');
            $first_lastname = $parametersExcepted->getValue('first_lastname');
            $second_lastname = $parametersExcepted->getValue('second_lastname');
            $status = $parametersExcepted->getValue('status');
            //Con Organizaciones apagado guardar no mueve a nadie de organización (P384 a): lo que llegue se ignora.
            $organizationsEnabled = OrganizationsRoutes::enabled();
            $organization = $organizationsEnabled ? $parametersExcepted->getValue('organization') : null;

            $userMapper = new UsersModel($id);
            //Un eliminado no se guarda, ni para root: guardarlo lo devolvía al estado enviado. Responde como un id que no
            //existe, por el mismo camino (P380).
            if ($userMapper->id !== null && (int) $userMapper->status === UsersModel::STATUS_USER_DELETED) {
                $userMapper = new UsersModel();
            }

            //El usuario de sistema no se edita ni cambia de estado: para quien pide, no existe.
            if (UsersModel::isSystemUser($userMapper->id !== null ? (int) $userMapper->id : null)) {
                $result->setMessage(__(self::LANG_GROUP, 'El usuario no existe.'));
                return $response->withStatus(404)->withJson($result);
            }

            if ($userMapper->id !== null) {
                $actor = new UsersModel(getLoggedFrameworkUserOrFail()->id);
                if ($userMapper->id == $actor->id) {
                    //Uno mismo, por la vía que sea, es su perfil: el estado no cambia y la contraseña pide la actual.
                    $isProfile = true;
                    $status = null;
                } elseif ($isProfile || !self::canEditOtherUser($actor, $userMapper, $organization, $status)) {
                    return throw403($request);
                }
            }
            if ($username === null) {
                $username = $userMapper->username;
            }
            if ($email === null) {
                $email = $userMapper->email;
            }
            //Solo si cambian (P427 d): uno de antes de la regla sigue guardándose mientras conserve su nombre y su correo.
            if (mb_strtolower((string) $username) !== mb_strtolower((string) $userMapper->username) && !UserIdentity::usernameIsValid((string) $username)) {
                $result->setMessage(__(self::LANG_GROUP, 'El nombre de usuario solo admite letras sin tildes, números y los signos . _ @ + -, de 3 a 255 caracteres.'));
                return $response->withJson($result);
            }
            if (mb_strtolower((string) $email) !== mb_strtolower((string) $userMapper->email) && !UserIdentity::emailIsValid((string) $email)) {
                $result->setMessage(__(self::LANG_GROUP, 'El correo no es válido: sin comillas, espacios ni los signos < y >.'));
                return $response->withJson($result);
            }
            //Idéntico al guardado: una pareja de antes sigue editándose (P442). Si cambia de verdad, el cruce completo.
            $caseOnly = fn(string $new, string $stored): bool => $new !== $stored && mb_strtolower($new) === mb_strtolower($stored);
            $crossDuplicate = fn(string $new, string $stored): bool => $new !== $stored && !$caseOnly($new, $stored) && UserIdentity::identifierTaken($new, $id);
            //Solo mayúsculas: si otra cuenta es dueña del texto, se conserva lo guardado (no traslada a quién nombra).
            $keepStored = fn(string $new, string $stored): bool => $caseOnly($new, $stored) && UserIdentity::identifierTaken($new, $id);
            if ($keepStored((string) $username, (string) $userMapper->username)) {
                $username = (string) $userMapper->username;
            }
            if ($keepStored((string) $email, (string) $userMapper->email)) {
                $email = (string) $userMapper->email;
            }
            //Sobre el valor final: con lo guardado conservado, una pareja «Admin»/«admin» sigue editándose.
            $username_duplicate = UsersModel::isDuplicateUsername($username, $id) || $crossDuplicate((string) $username, (string) $userMapper->username);
            $email_duplicate = UsersModel::isDuplicateEmail($email, $id) || $crossDuplicate((string) $email, (string) $userMapper->email);

            $change_password = !is_null($password);
            $password_match = $change_password ? $password === $password2 : true;
            //Como la recuperación: solo espacios no es una contraseña, y con un byte nulo password_hash() lanzaría.
            if ($change_password && trim((string) $password) === '') {
                $result->setMessage(__(self::LANG_GROUP, 'La contraseña no puede estar vacía.'));
                return $response->withJson($result);
            }
            if ($change_password && (self::passwordHasInvalidCharacter($password) || self::passwordHasInvalidCharacter($password2))) {
                $result->setMessage(__(self::LANG_GROUP, 'La contraseña tiene un carácter no válido.'));
                return $response->withJson($result);
            }
            if ($change_password && (self::passwordTooLong($password) || self::passwordTooLong($password2))) {
                $result->setMessage(__(self::LANG_GROUP, 'La contraseña es demasiado larga: como mucho 72 caracteres, menos si lleva tildes o emojis.'));
                return $response->withJson($result);
            }
            $password_ok = true;

            //Conserva su organización eliminada si no llega (el formulario la pinta deshabilitada) o llega la misma; otra
            //eliminada se rechaza abajo (P380).
            $keepsDeletedOrganization = $organizationsEnabled && !$isProfile && $userMapper->id !== null && $userMapper->organization !== null
                && ($organization === null || (int) $organization === (int) $userMapper->organization)
                && !OrganizationMapper::existsNotDeletedByID((int) $userMapper->organization);
            if ($keepsDeletedOrganization) {
                $organization = (int) $userMapper->organization;
            }

            //Validar que la organización sea obligatoria si el tipo la requiere (UserTypes::requiresOrganization())
            if ($organizationsEnabled && UserTypes::requiresOrganization((int) $userMapper->type)) {
                if (!Validator::isInteger($organization) && !$isProfile) {
                    $result
                        ->setMessage($message_organization_required);
                    return $response->withJson($result);
                }
                //Como en el alta: una que no existe llegaría a la clave foránea como error interno.
                if (!$isProfile && !$keepsDeletedOrganization && !OrganizationMapper::existsNotDeletedByID((int) $organization)) {
                    $result
                        ->setMessage(__(self::LANG_GROUP, 'La organización indicada no existe.'));
                    return $response->withJson($result);
                }
            }

            if ($userMapper->id !== null) {

                //En el perfil, cambiar la contraseña, el usuario o el correo pide la actual (P206); se compara como los duplicados.
                $identity_changed = $username !== $userMapper->username || $email !== $userMapper->email;
                if ($isProfile && ($change_password || $identity_changed)) {
                    $password_ok = is_string($currentPassword) && password_verify($currentPassword, $userMapper->password);
                }

                //Sobre lo ya normalizado y con las mismas reglas que la asignación de abajo: solo cambia el mensaje, no lo
                //que se guarda. El estado y la organización no cuentan: en el perfil no se asignan.
                $nothing_to_save = $isProfile && !$change_password && !$identity_changed
                    && ($firstname === null || $firstname === (string) $userMapper->firstname)
                    && ($secondname === null || $secondname === (string) $userMapper->secondname)
                    && ($first_lastname === null || $first_lastname === (string) $userMapper->firstLastname)
                    && ($second_lastname === null || $second_lastname === (string) $userMapper->secondLastname);

                if (!$username_duplicate && !$email_duplicate && $password_match && $password_ok) {

                    $userMapper->username = $username;
                    $userMapper->email = $email;

                    if ($firstname !== null) {
                        $userMapper->firstname = $firstname;
                    }
                    if ($secondname !== null) {
                        $userMapper->secondname = $secondname;
                    }
                    if ($first_lastname !== null) {
                        $userMapper->firstLastname = $first_lastname;
                    }
                    if ($second_lastname !== null) {
                        $userMapper->secondLastname = $second_lastname;
                    }
                    $statusBefore = (int) $userMapper->status;
                    if ($status !== null) {
                        $userMapper->status = $status;
                    }
                    if ($organization !== null && UserTypes::requiresOrganization((int) $userMapper->type) && !$isProfile) {
                        $userMapper->organization = $organization;
                    }
                    $userMapper->modifiedAt = new \DateTime();

                    if ($change_password) {
                        $userMapper->password = password_hash($password, \PASSWORD_DEFAULT);
                    }

                    $success = $userMapper->update();

                    if ($success) {

                        //RETORNO-IGNORADO: cerrar sus sesiones no cambia la respuesta de la edición.
                        UsersModel::closeSessionsIfInactivated((int) $userMapper->id, $statusBefore, (int) $userMapper->status);

                        if ($change_password) {
                            //RETORNO-IGNORADO: cuántas se cerraron no cambia la respuesta de la edición.
                            UserSessions::closeAfterPasswordChange((int) $userMapper->id);
                            //RETORNO-IGNORADO: el aviso no cambia la respuesta; no avisa si es el propio usuario.
                            AccountChangeNotice::notify((int) $userMapper->id, AccountChangeNotice::PASSWORD);
                        }

                        $result->setValue('reload', true);

                        $result
                            ->setMessage($nothing_to_save ? __(self::LANG_GROUP, 'No hay cambios que guardar.') : $message_edit);
                        //La operación se creó con este nombre en el constructor: si faltara, es un fallo de verdad.
                        ($result->operation($operation_name) ?? throw new \LogicException('La operación del resultado no existe.'))->setSuccess(true);

                    } else {

                        $result
                            ->setMessage($message_unknow_error);

                    }

                } else {

                    if (!$password_ok) {

                        //Vacía no es «errónea»: el usuario no sabía que hacía falta escribirla.
                        $currentPasswordEmpty = $currentPassword === null || $currentPassword === '';
                        $result
                            ->setMessage(match (true) {
                                $currentPasswordEmpty && $identity_changed => __(self::LANG_GROUP, 'Para cambiar tu usuario o tu correo, escribe tu contraseña actual.'),
                                $currentPasswordEmpty && $change_password => __(self::LANG_GROUP, 'Escribe tu contraseña actual.'),
                                default => $message_password_wrong,
                            });

                    } elseif (!$password_match) {

                        $result
                            ->setMessage($message_password_unmatch);

                    } elseif ($username_duplicate && $email_duplicate) {

                        $result
                            ->setMessage($message_duplicate_all);

                    } elseif ($username_duplicate) {

                        $result
                            ->setMessage($message_duplicate_user);

                    } elseif ($email_duplicate) {

                        $result
                            ->setMessage($message_duplicate_email);

                    }

                }

            } else {

                $result
                    ->setMessage(__(self::LANG_GROUP, 'No existe el usuario que intenta modificar.'));

            }

        } catch (\PDOException $e) {
            $reference = log_exception($e);

            $result
                ->setMessage(CustomSlimErrorHandler::genericMessage($reference));

        } catch (MissingRequiredParameterException|InvalidParameterValueException|ParsedValueException $e) {

            $result->setMessage($e->getMessage());
            log_exception($e);

        } catch (HttpForbiddenException $e) {
            //throw403() lanza: sin esto, el catch de \Exception se come la denegación y responde el error genérico (B16).
            throw $e;
        } catch (\Exception $e) {
            $reference = log_exception($e);

            $result
                ->setMessage(CustomSlimErrorHandler::genericMessage($reference));

        }

        return $response->withJson($result);

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function all(Request $request, Response $response)
    {

        $expectedParameters = new Parameters([
            new Parameter(
                'page',
                1,
                function ($value) {
                    return Validator::isInteger($value);
                },
                true,
                function ($value) {
                    return (int) $value;
                }
            ),
            new Parameter(
                'per_page',
                10,
                function ($value) {
                    return Validator::isInteger($value);
                },
                true,
                function ($value) {
                    return (int) $value;
                }
            ),
            new Parameter(
                'type',
                null,
                function ($value) {
                    return Validator::isInteger($value) || $value == 'ANY';
                },
                true,
                function ($value) {
                    return $value != 'ANY' ? (int) $value : $value;
                }
            ),
            new Parameter(
                'ignore',
                [],
                function ($value) {
                    return is_array($value) || Validator::isInteger($value);
                },
                true,
                function ($value) {

                    if (is_scalar($value)) {
                        $value = [$value];
                    }

                    $value = is_array($value) ? $value : [];

                    $value = array_filter($value, function ($i) {

                        return Validator::isInteger($i);

                    });
                    $value = array_map(function ($i) {

                        return (int) $i;

                    }, $value);

                    return $value;

                }
            ),
        ]);

        $expectedParameters->setInputValues($request->getQueryParams());
        $expectedParameters->validate();

        /**
         * @var int $page
         * @var int $perPage
         * @var int $type
         * @var int[] $ignore
         */
        $page = $expectedParameters->getValue('page');
        $perPage = $expectedParameters->getValue('per_page');
        $type = $expectedParameters->getValue('type');
        $type = $type === 'ANY' ? null : $type;
        $ignore = $expectedParameters->getValue('ignore');

        //Quien no puede con todas las organizaciones ve lo mismo que en su listado; sin esto salían todos los usuarios.
        $viewer = new UsersModel($this->user->id);
        $visibleWhereItems = OrganizationMapper::canModifyAnyOrganization((int) $viewer->type) ? null : $this->visibleUsersWhereItems();

        $result = self::_all($page, $perPage, $type, $ignore, $visibleWhereItems);

        return $response->withJson($result);
    }

    /**
     * @param int $page
     * @param int $perPage
     * @param int $type
     * @param int[] $ignore
     * @param WhereItem[]|null $visibleWhereItems Los criterios del listado de quien pide (visibleUsersWhereItems()); null, sin recorte
     * @return PaginationResult
     */
    public static function _all(int $page = 1, int $perPage = 10, ?int $type = null, array $ignore = [], ?array $visibleWhereItems = null)
    {
        $table = 'pcsphp_users';
        //LISTA BLANCA, la misma del login: una columna nueva de la tabla NO viaja sola. Antes se
        //quitaba solo `password` y salían estado, intentos fallidos, fechas y la marca de revocación.
        $columns = self::LOGIN_USER_DATA_FIELDS;
        $fields = array_map(fn ($f) => "{$table}.{$f}", $columns);

        $whereString = null;
        $where = [
            UsersModel::excludeSystemUserSQL("{$table}.id"),
            //Un usuario Eliminado deja de existir en la práctica: no se lista.
            " AND {$table}.status != " . UsersModel::STATUS_USER_DELETED,
            $type !== null ? " AND {$table}.type = {$type}" : '',
        ];

        $where = array_filter($where, function ($i) {
            return mb_strlen($i) > 0;
        });

        if (!empty($ignore)) {
            $ignore = implode(', ', array_map(fn ($i) => (int) $i, $ignore));
            $where[] = (!empty($where) ? ' AND ' : '') . "{$table}.id NOT IN ($ignore)";
        }

        //Por marcador: los valores (la organización, el id de quien pide) viajan aparte.
        $boundValues = [];
        if ($visibleWhereItems !== null && !empty($visibleWhereItems)) {
            $visibleSegment = new WhereSegment($visibleWhereItems);
            $where[] = (!empty($where) ? ' AND ' : '') . '(' . preg_replace('/^WHERE /', '', $visibleSegment->toString()) . ')';
            $boundValues = $visibleSegment->getReplacementValues();
        }

        if (!empty($where)) {
            $whereString = implode('', $where);
        }

        $fields = implode(', ', $fields);
        $sqlSelect = "SELECT {$fields} FROM {$table}";
        $sqlCount = "SELECT COUNT({$table}.id) AS total FROM {$table}";

        if ($whereString !== null) {
            $sqlSelect .= " WHERE {$whereString}";
            $sqlCount .= " WHERE {$whereString}";
        }

        $pageQuery = new PageQuery($sqlSelect, $sqlCount, $page, $perPage, 'total', $boundValues);

        $pagination = $pageQuery->getPagination();

        return $pagination;
    }

    /**
     * El {type} del alta, firmado: «<tipo>-<hmac>». La firma impide inventarse un tipo en la URL; antes iba ofuscado con
     * una contraseña escrita en el código.
     *
     * @param int $type
     * @return string
     */
    public static function signedType(int $type): string
    {
        return $type . '-' . hash_hmac('sha256', (string) $type, Config::app_key_derived(self::SIGNUP_TYPE_PURPOSE));
    }

    /**
     * El tipo de un {type} firmado; null si la firma no casa.
     *
     * @param string $signed
     * @return int|null
     */
    public static function typeFromSigned(string $signed): ?int
    {
        if (preg_match('/^(-?[0-9]{1,9})-[0-9a-f]{64}$/', $signed, $match) !== 1) {
            return null;
        }
        return hash_equals(self::signedType((int) $match[1]), $signed) ? (int) $match[1] : null;
    }

    /**
     * Si todos esos campos del cuerpo son texto: una lista o un objeto darían un TypeError o un aviso de PHP al tratarlos
     * como cadena. La usan la recuperación de contraseña y los problemas de acceso (rutas públicas).
     *
     * @param array<mixed> $body
     * @param string[] $keys
     * @return bool
     */
    public static function allStrings(array $body, array $keys): bool
    {
        foreach ($keys as $key) {
            if (!is_string($body[$key] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Si una contraseña trae un carácter que password_hash() no admite (el byte nulo: bcrypt lanza ValueError).
     *
     * @param mixed $password
     * @return bool
     */
    public static function passwordHasInvalidCharacter(mixed $password): bool
    {
        return is_string($password) && str_contains($password, "\0");
    }

    /**
     * Si una contraseña pasa de lo que mira bcrypt (PASSWORD_MAX_BYTES, en bytes): el resto se ignoraría sin aviso.
     *
     * @param mixed $password
     * @return bool
     */
    public static function passwordTooLong(mixed $password): bool
    {
        return is_string($password) && strlen($password) > self::PASSWORD_MAX_BYTES;
    }

    /**
     * El parse de los cuatro nombres en edit(). `Parameter::isValid()` da por válido un array cuando el valor por omisión es
     * null (`[] == null`): sin esta comprobación, uppercaseInitials() recibía el array y lanzaba un TypeError (500).
     *
     * @param string $name
     * @param mixed $value
     * @return string
     * @throws InvalidParameterValueException
     */
    private static function nameInitialsOrReject(string $name, mixed $value): string
    {
        if (!is_string($value)) {
            //El mismo texto que Parameter::onError(), para que la respuesta sea la de siempre.
            throw new InvalidParameterValueException("El parámetro {$name} ha recibido un tipo no permitido (" . gettype($value) . ')');
        }
        return self::uppercaseInitials($value);
    }

    /**
     * La inicial de cada palabra en mayúscula, también con tilde o ñ (ucwords solo sube ASCII). El resto queda como
     * llegó, igual que ucwords: «MCDONALD» se queda, «de la peña» pasa a «De La Peña».
     *
     * @param string $value
     * @return string
     */
    public static function uppercaseInitials(string $value): string
    {
        $result = preg_replace_callback('/(^|[ \t\r\n\f\v])(.)/u', fn (array $m): string => $m[1] . mb_convert_case($m[2], \MB_CASE_UPPER, 'UTF-8'), $value);
        //Con UTF-8 mal formado preg_replace_callback() da null: se queda como estaba, como hacía ucwords con lo que no es ASCII.
        return is_string($result) ? $result : $value;
    }

    /**
     * Devuelve el mensaje asociado del grupo 'users' configurado en el archivo lang/*.php
     *
     * @param mixed $message
     * @return string
     */
    public function getMessage($message)
    {
        return __('users', $message);
    }

    /**
     * @param RouteGroup $groupAdministration Las rutas con sesión: el backoffice (P51).
     * @param RouteGroup|null $groupPublic Las rutas sin sesión: acceso, recuperación y bloqueo.
     * @return RouteGroup[] Con los índices groupAdministration y groupPublic
     */
    public static function routes(RouteGroup $groupAdministration, ?RouteGroup $groupPublic = null)
    {
        //Opcional porque `AdminPanelController::routes()` recibe un grupo: sin el público, todo va al único.
        $groupPublic ??= $groupAdministration;
        //Los correos de la recuperación y de los problemas de acceso, en el catálogo de correos (son del núcleo).
        MailCatalog::register(new RecoveryPasswordMail(false));
        MailCatalog::register(new VerificationCodeMail(VerificationCodeMail::FORGET));
        MailCatalog::register(new VerificationCodeMail(VerificationCodeMail::BLOCKED));
        MailCatalog::register(new OtherProblemsMail());
        //Cada ruta va al grupo que dice su `require_login`: así una ruta nueva no se equivoca de zona.
        $registrar = function (array $rutas) use ($groupAdministration, $groupPublic): void {
            foreach ($rutas as $ruta) {
                ($ruta->requireLogin() === true ? $groupAdministration : $groupPublic)->register([$ruta]);
            }
        };
        $groupSegmentURL = $groupAdministration->getGroupSegment();
        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = $lastIsBar ? '' : '/';
        $users = self::class;
        $recovery = RecoveryPasswordController::class;
        $users_problems = UserProblemsController::class;
        /**
         * @var int[]
         */
        $allRoles = UserTypes::codes();
        //EL LISTADO DE USUARIOS NO LO VE `general` (PO, 2026-09-25), salvo que sea el encargado de su organización: la
        //pantalla y su tabla le llegan de PERMISSIONS_ON_ADMINISTRATOR.
        $listadoDeUsuarios = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
            UsersModel::TYPE_USER_INSTITUCIONAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
        ];

        //──── GET ─────────────────────────────────────────────────────────────────────────

        //Usuarios
        $registrar([
            //Listado de usuarios
            new Route(
                "{$startRoute}list[/]",
                $users . ':usersList',
                'users-list',
                'GET',
                true
            ),
            //Vista de selección de tipo para creación
            new Route(
                "{$startRoute}select-type/add[/]",
                $users . ':selectionTypeToCreate',
                'users-selection-create',
                'GET',
                true
            ),
            //Vista de formulario para creación por tipo
            new Route(
                "{$startRoute}add/type/{type}[/]",
                $users . ':formCreateByType',
                'users-form-create',
                'GET',
                true
            ),
            //Vista de formulario para edición por tipo
            new Route(
                "{$startRoute}edit/{id}[/]",
                $users . ':formEditByType',
                'users-form-edit',
                'GET',
                true
            ),
            //Cambio de tipo (H184): solo root
            new Route(
                "{$startRoute}change-type/{id}[/]",
                $users . ':changeTypeForm',
                'users-change-type-form',
                'GET',
                true,
                null,
                self::CAN_CHANGE_USER_TYPE
            ),
            //Vista de perfil de usuario
            new Route(
                "{$startRoute}profile[/]",
                $users . ':formProfileByType',
                'users-form-profile',
                'GET',
                true
            ),

            //Datatables
            new Route(
                "{$startRoute}datatables[/]",
                $users . ':dataTablesRequestUsers',
                'users-datatables',
                'GET',
                true,
                null,
                $listadoDeUsuarios
            ),
            //Search Dropdown
            //Solo root (la suplantación): devuelve el usuario de inicio de sesión. El autor de una publicación tiene su ruta.
            new Route(
                "{$startRoute}search-dropdown[/]",
                $users . ':searchDropdown',
                'users-search-dropdown',
                'GET',
                true,
                null,
                [UsersModel::TYPE_USER_ROOT]
            ),

            //JSON
            new Route( //JSON con todos los elementos
                "{$startRoute}/all[/]",
                $users . ':all',
                'users-ajax-all',
                'GET',
                true,
                null,
                $listadoDeUsuarios
            ),
        ]);

        //Inicio, cierre, registro y edición
        $registrar([
            new Route(
                "{$startRoute}login[/]",
                $users . ':loginForm',
                'users-form-login'
            ),
        ]);

        //Problemas
        $registrar([
            new Route(
                "{$startRoute}recovery[/]",
                $recovery . ':recoveryPasswordForm',
                'users-recovery-form'
            ),
            new Route(
                "{$startRoute}recovery/{url_token}[/]",
                $recovery . ':newPasswordCreate',
                'users-new-password-create'
            ),
            new Route(
                "{$startRoute}user-forget[/]",
                $users_problems . ':userForgetForm',
                'users-forget-form'
            ),
            new Route(
                "{$startRoute}user-blocked[/]",
                $users_problems . ':userBlockedForm',
                'users-blocked-form'
            ),
            new Route(
                "{$startRoute}other-problems[/]",
                $users_problems . ':otherProblemsForm',
                'users-other-problems-form'
            ),
            new Route(
                "{$startRoute}problems[/]",
                $users_problems . ':userProblemsList',
                'users-problems-list'
            ),
        ]);

        //──── POST ─────────────────────────────────────────────────────────────────────────

        //Inicio, cierre, registro y edición
        $registrar([
            new Route(
                "{$startRoute}login[/]",
                $users . ':login',
                'users-login-request',
                'POST'
            ),
            new Route(
                "{$startRoute}verify[/]",
                $users . ':verifySession',
                'users-verify-login-request',
                'POST'
            ),
            new Route(
                "{$startRoute}delete-account[/]",
                $users . ':deleteAccount',
                'users-delete-account-request',
                'POST', true,
                null,
                $allRoles
            ),
            new Route(
                "{$startRoute}register[/]",
                $users . ':register',
                'users-register-request',
                'POST',
                true,
                null,
                $allRoles
            ),
            new Route(
                "{$startRoute}edit[/]",
                $users . ':edit',
                'users-edit-request',
                'POST',
                true,
                null,
                $allRoles
            ),
            new Route(
                "{$startRoute}revoke-sessions[/]",
                $users . ':revokeUserSessions',
                'users-revoke-sessions-request',
                'POST',
                true,
                null,
                self::CAN_REVOKE_USER_SESSIONS
            ),
            new Route(
                "{$startRoute}change-type[/]",
                $users . ':changeTypeRequest',
                'users-change-type-request',
                'POST',
                true,
                null,
                self::CAN_CHANGE_USER_TYPE
            ),
        ]);

        //Problemas
        $registrar([
            new Route(
                "{$startRoute}recovery[/]",
                $recovery . ':recoveryPasswordRequest',
                'users-recovery-password-request',
                'POST'
            ),
            new Route(
                "{$startRoute}recovery-code[/]",
                $recovery . ':recoveryPasswordRequestCode',
                'users-recovery-password-request-code',
                'POST'
            ),
            new Route(
                "{$startRoute}create-password-code[/]",
                $recovery . ':newPasswordCreateCode',
                'users-new-password-create-code',
                'POST'
            ),
            new Route(
                "{$startRoute}verify-create-password-code[/]",
                $recovery . ':verifyCode',
                'users-new-password-verify-code',
                'POST'
            ),
            new Route(
                "{$startRoute}user-forget-code[/]",
                $users_problems . ':generateCode',
                'users-forget-request-code',
                'POST'
            ),
            new Route(
                "{$startRoute}user-blocked-code[/]",
                $users_problems . ':generateCode',
                'users-blocked-request-code',
                'POST'
            ),
            new Route(
                "{$startRoute}get-username[/]",
                $users_problems . ':resolveProblem',
                'users-forget-get',
                'POST'
            ),
            new Route(
                "{$startRoute}unblock-user[/]",
                $users_problems . ':resolveProblem',
                'users-blocked-resolve',
                'POST'
            ),
            new Route(
                "{$startRoute}other-problems[/]",
                $users_problems . ':sendMailOtherProblems',
                'users-other-problems-send',
                'POST'
            ),
        ]);

        return [
            'groupAdministration' => $groupAdministration,
            'groupPublic' => $groupPublic,
        ];
    }
}
