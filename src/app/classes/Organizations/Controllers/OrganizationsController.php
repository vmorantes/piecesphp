<?php

/**
 * OrganizationsController.php
 */

namespace Organizations\Controllers;

use Organizations\Exceptions\DuplicateException;
use Organizations\Exceptions\SafeException;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsLang;
use Organizations\OrganizationsRoutes;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\App\Locations\Mappers\CountryMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItem;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Forms\FormUploadHandler;
use PiecesPHP\Core\Forms\FormUploadRejectedException;
use PiecesPHP\Core\Pagination\PageQuery;
use PiecesPHP\Core\Pagination\PaginationResult;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException;
use PiecesPHP\Core\Utilities\Helpers\DataTablesHelper;
use PiecesPHP\Core\Utilities\Helpers\RowActions;
use PiecesPHP\Core\Utilities\ReturnTypes\ResultOperations;
use PiecesPHP\Core\Validation\Parameters\Exceptions\InvalidParameterValueException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\MissingRequiredParameterException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\ParsedValueException;
use PiecesPHP\Core\Validation\Parameters\Parameter;
use PiecesPHP\Core\Validation\Parameters\Parameters;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;
use Slim\Exception\HttpForbiddenException;

/**
 * OrganizationsController.
 *
 * @package     Organizations\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2024
 */
class OrganizationsController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * Vacío: el grupo ya es `/admin/organizations` (P51), como publicaciones bajo `/admin`.
     * @var string
     */
    protected static $URLDirectory = '';
    /**
     * @var string
     */
    protected static $baseRouteName = 'organizations-admin';
    /**
     * @var string
     */
    protected static $title = 'Organización';

    /**
     * @var string
     */
    protected $uploadDir = '';
    /**
     * @var string
     */
    protected $uploadDirURL = '';
    /**
     * @var HelperController
     */
    protected $helpController = null;

    const BASE_VIEW_DIR = 'organizations';
    const BASE_JS_DIR = 'js/organizations';
    const BASE_CSS_DIR = 'css';
    const UPLOAD_DIR = 'organizations';
    //Sin SVG ni HTML: se sirven con su tipo y sin descarga forzada, y quien los abre ejecuta su script con su sesión.
    const RUT_ALLOWED_TYPES = [
        FileValidator::TYPE_JPG,
        FileValidator::TYPE_JPEG,
        FileValidator::TYPE_PNG,
        FileValidator::TYPE_WEBP,
        FileValidator::TYPE_PDF,
    ];
    const LOGO_ALLOWED_TYPES = [
        FileValidator::TYPE_JPG,
        FileValidator::TYPE_JPEG,
        FileValidator::TYPE_PNG,
        FileValidator::TYPE_WEBP,
    ];
    const LANG_GROUP = OrganizationsLang::LANG_GROUP;

    const RESPONSE_SOURCE_STATIC_CACHE = 'STATIC_CACHE';
    const RESPONSE_SOURCE_NORMAL_RESULT = 'NORMAL_RESULT';
    const ENABLE_CACHE = true;

    public function __construct()
    {
        parent::__construct();

        $this->model = (new OrganizationMapper())->getModel();

        $baseURL = base_url();
        $pcsUploadDir = get_config('upload_dir');
        $pcsUploadDirURL = get_config('upload_dir_url');

        $this->uploadDir = append_to_path_system($pcsUploadDir, self::UPLOAD_DIR);
        $this->uploadDirURL = str_replace($baseURL, '', append_to_url($pcsUploadDirURL, self::UPLOAD_DIR));

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(OrganizationsRoutes::staticRoute('globals-vars.css'), 'css');
        add_global_asset(OrganizationsRoutes::staticRoute(self::BASE_CSS_DIR . '/organizations.css'), 'css');

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addForm(Request $request, Response $response)
    {

        //Sin el inicio automático del panel (autoInit): esta pantalla llena sus selects de ubicación con su propio JS.
        remove_imported_asset('locations');
        import_locations([], false, true);
        import_cropper();
        import_simple_upload_placeholder();
        set_custom_assets([
            OrganizationsRoutes::staticRoute(self::BASE_JS_DIR . '/forms.js'),
        ], 'js');

        $action = self::routeName('actions-add');
        $backLink = self::routeName('list');
        $optionsStatus = array_to_html_options(OrganizationMapper::statusesForSelect(), null);
        $optionsSizes = array_to_html_options(OrganizationMapper::sizesForSelect(), null);
        $optionsActionLines = array_to_html_options(OrganizationMapper::actionLinesForSelect(), null, true);
        $optionsEsal = array_to_html_options(OrganizationMapper::esalOptionsForSelect(), null);

        $title = __(self::LANG_GROUP, 'Agregar organización');
        $description = '';

        set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));

        $data = [];
        $data['action'] = $action;
        $data['langGroup'] = self::LANG_GROUP;
        $data['title'] = $title;
        $data['description'] = $description;
        $data['optionsStatus'] = $optionsStatus;
        $data['optionsSizes'] = $optionsSizes;
        $data['optionsActionLines'] = $optionsActionLines;
        $data['optionsEsal'] = $optionsEsal;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Organizaciones') => [
                'url' => $backLink,
            ],
            $title,
        ];

        $this->helpController->render('panel/layout/header');
        $this->render('forms/add', $data);
        $this->helpController->render('panel/layout/footer');

        return $response;

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function editForm(Request $request, Response $response)
    {

        $id = $request->getAttribute('id', null);
        $id = Validator::isInteger($id) ? (int) $id : null;

        $lang = $request->getAttribute('lang', null);
        $lang = is_string($lang) ? $lang : null;

        $allowedLangs = Config::get_allowed_langs();

        if ($lang === null || !in_array($lang, $allowedLangs)) {
            throw new NotFoundException($request, $response);
        }

        $element = new OrganizationMapper($id);

        if ($element->id !== null && OrganizationMapper::existsNotDeletedByID($element->id)) {

            //Sin el inicio automático del panel (autoInit): esta pantalla llena sus selects de ubicación con su propio JS.
            remove_imported_asset('locations');
            import_locations([], false, true);
            import_cropper();
            import_simple_upload_placeholder();
            set_custom_assets([
                OrganizationsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
                OrganizationsRoutes::staticRoute(self::BASE_JS_DIR . '/forms.js'),
            ], 'js');

            $action = self::routeName('actions-edit', [
                'id' => $element->id,
            ]);
            $backLink = self::routeName('list');
            $optionsStatus = array_to_html_options(OrganizationMapper::statusesForSelect(), $element->status);
            $optionsSizes = array_to_html_options(OrganizationMapper::sizesForSelect(), $element->size);
            $actionLines = is_array($element->actionLines) ? $element->actionLines : [];
            //Las líneas añadidas a mano son valor y texto a la vez: se escapan las dos cosas y la selección también.
            $escapedActionLines = array_map('escape_html', array_filter($actionLines, 'is_scalar'));
            $actionLinesOptions = [];
            foreach (OrganizationMapper::actionLinesForSelect('', '', $actionLines) as $actionLineValue => $actionLineText) {
                $actionLinesOptions[escape_html($actionLineValue)] = escape_html($actionLineText);
            }
            $optionsActionLines = array_to_html_options($actionLinesOptions, $escapedActionLines, true);
            $optionsEsal = array_to_html_options(OrganizationMapper::esalOptionsForSelect(), $element->esal);
            $administratorID = $element->administrator instanceof UsersModel ? $element->administrator->id : $element->administrator;
            $optionsUsersAdministratorsBase = UsersModel::allOrganizationUsersCanBeAdminForSelect($element->id);
            //Un encargado que ya no sale entre las opciones (Eliminado) dejaría el campo obligatorio vacío y la organización sin
            //poder guardarse: el campo deja de ser obligatorio y, vacío, el guardado conserva el encargado.
            $administratorMissing = $administratorID !== null && !array_key_exists((string) $administratorID, $optionsUsersAdministratorsBase);
            //Recién creada no tiene a quién elegir: exigirlo la dejaría sin poder guardarse. La primera opción es «Usuarios», sin valor.
            $hasAdministratorOptions = count($optionsUsersAdministratorsBase) > 1;
            $optionsUsersAdministrators = array_to_html_options(array_map('escape_html', $optionsUsersAdministratorsBase), $administratorID);
            $manyLangs = count($allowedLangs) > 1;
            $allowedLangs = array_to_html_options(self::allowedLangsForSelect($lang, $element->id), $lang);

            $title = __(self::LANG_GROUP, 'Edición de organización');
            $description = '';

            set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));

            $data = [];
            $data['action'] = $action;
            $data['element'] = $element;
            $data['deleteRoute'] = self::routeName('actions-delete', ['id' => $element->id]);
            $data['allowDelete'] = self::allowedRoute('actions-delete', ['id' => $element->id]);
            $data['langGroup'] = self::LANG_GROUP;
            $data['title'] = $title;
            $data['description'] = $description;
            $data['optionsStatus'] = $optionsStatus;
            $data['optionsSizes'] = $optionsSizes;
            $data['optionsActionLines'] = $optionsActionLines;
            $data['optionsEsal'] = $optionsEsal;
            $data['optionsUsersAdministrators'] = $optionsUsersAdministrators;
            $data['administratorMissing'] = $administratorMissing;
            $data['hasAdministratorOptions'] = $hasAdministratorOptions;
            $data['allowedLangs'] = $allowedLangs;
            $data['manyLangs'] = $manyLangs;
            $data['lang'] = $lang;
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Organizaciones') => [
                    'url' => $backLink,
                ],
                $title,
            ];

            $this->helpController->render('panel/layout/header');
            $this->render('forms/edit', $data, true, false);
            $this->helpController->render('panel/layout/footer');

            return $response;

        } else {
            throw new NotFoundException($request, $response);
        }

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return void
     */
    public function listView(Request $request, Response $response)
    {
        $addLink = self::routeName('forms-add');
        $processTableActivesLink = self::routeName('datatables') . "?status=" . OrganizationMapper::ACTIVE;
        $processTableInactivesLink = self::routeName('datatables') . "?status=" . OrganizationMapper::INACTIVE;
        $processTablePendingsLink = self::routeName('datatables') . "?status=" . OrganizationMapper::PENDING_APPROVAL;

        $title = __(self::LANG_GROUP, 'Organizaciones');
        $description = __(self::LANG_GROUP, 'Listado de organizaciones');

        set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));

        $data = [];
        $data['processTableActivesLink'] = $processTableActivesLink;
        $data['processTableInactivesLink'] = $processTableInactivesLink;
        $data['processTablePendingsLink'] = $processTablePendingsLink;
        $data['langGroup'] = self::LANG_GROUP;
        $data['addLink'] = $addLink;
        $data['hasPermissionsAdd'] = (string) $addLink !== '';
        $data['title'] = $title;
        $data['description'] = $description;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            $title,
        ];

        set_custom_assets([
            OrganizationsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
            OrganizationsRoutes::staticRoute(self::BASE_JS_DIR . '/list.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header');
        $this->render('list', $data);
        $this->helpController->render('panel/layout/footer');

    }

    /**
     * Creación/Edición
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function action(Request $request, Response $response)
    {
        //LA OPERACIÓN LA DECIDE LA RUTA, que es lo mismo que concede el permiso. Ver T120.
        $isEdit = self::isEditRoute($request);
        //Un POST no concede más que su GET: editar exige lo mismo que abrir su formulario (_allowedRoute).
        if ($isEdit) {
            $body = $request->getParsedBody();
            $bodyID = is_array($body) && Validator::isInteger($body['id'] ?? null) ? (int) $body['id'] : null;
            //Lo no vivo al mirar da 404 AQUÍ: lo creado entre esta lectura y la de saveOrganization() se editaría sin permiso
            //(H800). Sin id (-1) o no entero sigue su camino: el 400 de rejectOperationMismatch() o la validación.
            if ($bodyID !== null && $bodyID !== -1 && !OrganizationMapper::existsNotDeletedByID($bodyID)) {
                $notFound = new ResultOperations([], __(self::LANG_GROUP, 'Organización'));
                $notFound->setSingleOperation(true);
                $notFound->setSuccessOnSingleOperation(false);
                $notFound->setValue('redirect', false);
                $notFound->setValue('redirect_to', null);
                $notFound->setValue('reload', false);
                return $response->withStatus(404)->withJson($notFound->setMessage(__(self::LANG_GROUP, 'La organización que intenta modificar no existe.')));
            }
            //Con un cuerpo JSON o un ?id= distinto, la puerta no ve este id: esta es entonces la única comprobación.
            if ($bodyID !== null && !self::allowedRoute('forms-edit', ['id' => $bodyID])) {
                return throw403($request);
            }
        }
        return $this->saveOrganization($request, $response, $isEdit);
    }

    /**
     * El guardado de una organización, con la operación ya decidida por el servidor: `action()` la saca del nombre de su
     * ruta, y «Mi organización» (`MyOrganizationProfileController::saveProfileAction()`), cuya ruta no es de alta ni de
     * edición, la fija en edición tras su propia autorización. Un id del cuerpo que no case con la operación da 400.
     *
     * @param Request $request
     * @param Response $response
     * @param bool $isEdit
     * @return Response
     */
    public function saveOrganization(Request $request, Response $response, bool $isEdit): Response
    {

        //──── Entrada ───────────────────────────────────────────────────────────────────────────

        //Definición de validaciones y procesamiento
        $expectedParameters = new Parameters([
            new Parameter(
                'id',
                    -1,
                function ($value) {
                    return Validator::isInteger($value);
                },
                true,
                function ($value) {
                    return (int) $value;
                }
            ),
            new Parameter(
                'lang',
                Config::get_lang(),
                function ($value) {
                    return is_string($value) && trim($value) !== '';
                },
                true,
                function ($value) {
                    return clean_string($value);
                }
            ),
            new Parameter(
                "status",
                null,
                function ($value) {
                    //Eliminar es su propia acción: el estado 0 no se elige ni llega por POST (P380).
                    return Validator::isInteger($value) && (int) $value !== OrganizationMapper::DELETED;
                },
                true,
                function ($value) {
                    $value = (int) $value;
                    return $value;
                }
            ),
            new Parameter(
                "name",
                null,
                function ($value) {
                    return is_string($value) && trim($value) !== '';
                },
                false,
                function ($value) {
                    return clean_string($value);
                }
            ),
            new Parameter(
                "nit",
                null,
                function ($value) {
                    return is_string($value) && mb_strlen(trim($value)) > 0;
                },
                true,
                function ($value) {
                    return clean_string($value);
                }
            ),
            new Parameter(
                "size",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                "activitySector",
                null,
                function ($value) {
                    $isArray = is_array($value);
                    $valid = is_null($value) || (is_string($value) && mb_strlen(trim($value)) > 0) || $isArray;
                    $allowedLangs = Config::get_allowed_langs();
                    if ($isArray) {
                        foreach ($value as $key => $v) {
                            if (!(
                                is_string($key) &&
                                in_array($key, $allowedLangs) &&
                                is_string($v) &&
                                mb_strlen(trim($v)) > 0
                            )) {
                                $valid = false;
                            }
                        }
                    }

                    return $valid;
                },
                true,
                function ($value) {
                    $parsed = [];
                    $allowedLangs = Config::get_allowed_langs();
                    if (is_array($value)) {
                        foreach ($value as $key => $v) {
                            if ((
                                is_string($key) &&
                                in_array($key, $allowedLangs) &&
                                is_string($v) &&
                                mb_strlen(trim($v)) > 0
                            )) {
                                $parsed[$key] = clean_string($v);
                            }
                        }
                        return $parsed;
                    } else {
                        return is_string($value) ? clean_string($value) : $value;
                    }
                }
            ),
            new Parameter(
                "actionLines",
                null,
                function ($value) {
                    return is_array($value) || is_null($value);
                },
                true,
                function ($value) {
                    return $value;
                }
            ),
            new Parameter(
                "esal",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                "country",
                null,
                function ($value) {
                    return is_null($value) || Validator::isInteger($value);
                },
                true,
                function ($value) {
                    return Validator::isInteger($value) ? (int) $value : $value;
                }
            ),
            new Parameter(
                "city",
                null,
                function ($value) {
                    return is_null($value) || Validator::isInteger($value);
                },
                true,
                function ($value) {
                    return Validator::isInteger($value) ? (int) $value : $value;
                }
            ),
            new Parameter(
                "longitude",
                null,
                function ($value) {
                    return is_null($value) || Validator::isDouble($value);
                },
                true,
                function ($value) {
                    return Validator::isDouble($value) ? (float) $value : $value;
                }
            ),
            new Parameter(
                "latitude",
                null,
                function ($value) {
                    return is_null($value) || Validator::isDouble($value);
                },
                true,
                function ($value) {
                    return Validator::isDouble($value) ? (float) $value : $value;
                }
            ),
            new Parameter(
                "address",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                "phoneCode",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                "phone",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                "linkedinLink",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                "websiteLink",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                "informativeEmail",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                "billingEmail",
                null,
                function ($value) {
                    return is_null($value) || (is_string($value) && trim($value) !== '');
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : $value;
                }
            ),
            new Parameter(
                'affiliatedInstitutions',
                [],
                function ($value) {
                    $isArray = is_array($value);
                    $valid = $isArray || is_null($value);
                    if ($valid) {
                        foreach ($value as $i) {
                            if (!is_scalar($i)) {
                                return false;
                            }
                        }
                    }
                    return $valid;
                },
                true,
                function ($value) {
                    //Siempre una lista.
                    return is_array($value) ? array_values(array_map(function ($e) {
                        if (is_scalar($e)) {
                            return clean_string((string) $e);
                        } else {
                            return null;
                        }
                    }, $value)) : [];
                }
            ),
            new Parameter(
                'administrator',
                null,
                function ($value) {
                    //Un usuario que no existe, o Eliminado, no se elige como encargado.
                    return Validator::isInteger($value) && UsersModel::existsAndNotDeleted((int) $value);
                },
                true,
                function ($value) {
                    return Validator::isInteger($value) ? (int) $value : -1;
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Organización'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La organización que intenta modificar no existe.');
        $successCreateMessage = __(self::LANG_GROUP, 'Organización creada.');
        $successEditMessage = __(self::LANG_GROUP, 'Datos guardados.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');
        $notAllowedLangMessage = __(self::LANG_GROUP, 'El idioma "%s" no está permitido.');
        $invalidPhoneCodeMessage = __(LOCATIONS_LANG_GROUP, 'El prefijo telefónico no es de ningún país activo.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var int $id
             * @var string $lang
             * @var string $name
             * @var string $nit
             * @var string|null $size
             * @var string|array|null $activitySector
             * @var string[]|null $actionLines
             * @var string|null $esal
             * @var string|null $country
             * @var string|null $city
             * @var double|null $longitude
             * @var double|null $latitude
             * @var string|null $address
             * @var string|null $phoneCode
             * @var string|null $phone
             * @var string|null $linkedinLink
             * @var string|null $websiteLink
             * @var string|null $informativeEmail
             * @var string|null $billingEmail
             * @var string[] $affiliatedInstitutions
             * @var int $status
             * @var int $administrator
             */
            $id = $expectedParameters->getValue('id');
            $lang = $expectedParameters->getValue('lang');
            $name = $expectedParameters->getValue('name');
            $nit = $expectedParameters->getValue('nit');
            $size = $expectedParameters->getValue('size');
            $activitySector = $expectedParameters->getValue('activitySector');
            $actionLines = $expectedParameters->getValue('actionLines');
            $esal = $expectedParameters->getValue('esal');
            $country = $expectedParameters->getValue('country');
            $city = $expectedParameters->getValue('city');
            $longitude = $expectedParameters->getValue('longitude');
            $latitude = $expectedParameters->getValue('latitude');
            $address = $expectedParameters->getValue('address');
            $phoneCode = $expectedParameters->getValue('phoneCode');
            $phone = $expectedParameters->getValue('phone');
            $linkedinLink = $expectedParameters->getValue('linkedinLink');
            $websiteLink = $expectedParameters->getValue('websiteLink');
            $informativeEmail = $expectedParameters->getValue('informativeEmail');
            $billingEmail = $expectedParameters->getValue('billingEmail');
            $affiliatedInstitutions = $expectedParameters->getValue('affiliatedInstitutions');
            $status = $expectedParameters->getValue('status');
            $administrator = $expectedParameters->getValue('administrator');

            if ($isEdit !== ($id !== -1)) {
                return self::rejectOperationMismatch($request, $response, $isEdit, $id);
            }

            try {

                if (($latitude === null) !== ($longitude === null)) {
                    throw new SafeException(__(self::LANG_GROUP, 'La latitud y la longitud van juntas: falta una de las dos.'));
                }

                $allowedLangs = Config::get_allowed_langs();

                if ($isEdit) {
                    if (!in_array($lang, $allowedLangs)) {
                        throw new SafeException(vsprintf($notAllowedLangMessage, [$lang]));
                    }
                } else {
                    $lang = get_config('default_lang');
                }

                if (!$isEdit) {
                    //Nuevo. El alta vive en createOrganization(): el alta pública por API llama a ESE MISMO método (P37).

                    if (!CountryMapper::acceptsPhoneCode($phoneCode, null)) {
                        throw new SafeException($invalidPhoneCodeMessage);
                    }

                    $mapper = self::createOrganization([
                        'lang' => $lang,
                        'name' => $name,
                        'nit' => $nit,
                        'size' => $size,
                        'activitySector' => $activitySector,
                        'actionLines' => $actionLines,
                        'esal' => $esal,
                        'country' => $country,
                        'city' => $city,
                        'longitude' => $longitude,
                        'latitude' => $latitude,
                        'address' => $address,
                        'phoneCode' => $phoneCode,
                        'phone' => $phone,
                        'linkedinLink' => $linkedinLink,
                        'websiteLink' => $websiteLink,
                        'informativeEmail' => $informativeEmail,
                        'billingEmail' => $billingEmail,
                        'affiliatedInstitutions' => $affiliatedInstitutions,
                        'status' => $status,
                        'requiredRutLabel' => __(self::LANG_GROUP, 'RUT'),
                    ]);

                    $saved = $mapper !== null;
                    $resultOperation->setSuccessOnSingleOperation($saved);

                    if ($mapper !== null) {

                        $formsEdit = self::routeName('forms-edit', [
                            'id' => $mapper->id,
                        ]);
                        $resultOperation
                            ->setMessage($successCreateMessage)
                            ->setValue('orgID', $mapper->id)
                            ->setValue('redirect', true)
                            ->setValue('redirect_to', mb_strlen($formsEdit) > 0 ? $formsEdit : self::routeName('list'));

                    } else {
                        $resultOperation->setMessage($unknowErrorMessage);
                    }

                } else {

                    //Existente
                    $mapper = new OrganizationMapper((int) $id);
                    //Lo eliminado no se guarda: se responde como lo que no existe (P380).
                    $exists = $mapper->id !== null && OrganizationMapper::existsNotDeletedByID($mapper->id);
                    $valueOnNotRequest = uniqid();

                    /* Comprobaciones en edición para no sobreescribir valores que no están ingresando en la solicitud */
                    if ($exists) {

                        //Valores procesados
                        $inputsValues = [
                            'id' => $id,
                            'lang' => $lang,
                            'name' => $name,
                            'nit' => $nit,
                            'size' => $size,
                            'activitySector' => $activitySector,
                            'actionLines' => $actionLines,
                            'esal' => $esal,
                            'country' => $country,
                            'city' => $city,
                            'address' => $address,
                            'phoneCode' => $phoneCode,
                            'phone' => $phone,
                            'linkedinLink' => $linkedinLink,
                            'websiteLink' => $websiteLink,
                            'informativeEmail' => $informativeEmail,
                            'billingEmail' => $billingEmail,
                            'affiliatedInstitutions' => $affiliatedInstitutions,
                            'status' => $status,
                            'administrator' => $administrator,
                        ];
                        //Valores interpretados como vacíos
                        $emptyInputs = array_filter($inputsValues, function ($e) {
                            return $e === '' || $e === null || (is_array($e) && empty($e));
                        });
                        //Revisar si realmente no entraron en la solicitud
                        foreach ($emptyInputs as $emptyInputName => $emptyInputvalue) {
                            $inputValueInRequest = array_key_exists($emptyInputName, $inputData) ? $inputData[$emptyInputName] : $valueOnNotRequest;
                            if ($inputValueInRequest == $valueOnNotRequest) {
                                //Si no entraron se asigna un valor de control
                                $$emptyInputName = $valueOnNotRequest;
                            }
                        }
                    }

                    if ($exists) {

                        $invalidVal = $valueOnNotRequest;
                        if ($phoneCode !== $invalidVal && !CountryMapper::acceptsPhoneCode($phoneCode, $mapper->phoneCode)) {
                            throw new SafeException($invalidPhoneCodeMessage);
                        }
                        //Nada se mueve, se sustituye ni se guarda hasta que TODO lo que llega pase su validación.
                        /** @var FormUploadHandler $uploads */
                        $uploads = FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE)->deferred();
                        foreach (self::uploadFields() as $uploadField => $uploadTypes) {
                            self::validateUploadOrFail($uploadField, $uploadTypes);
                        }

                        $currentUser = getLoggedFrameworkUserOrFail();
                        $connection = $mapper->getModel()->getDatabase();
                        if ($connection === null) {
                            throw new SafeException(__(self::LANG_GROUP, 'No pudo conectarse a la base de datos'));
                        }
                        //Entre comprobar y guardar puede cambiar la fila: se bloquea y se vuelve a mirar. Una eliminada
                        //entretanto volvería con el estado que se guarda (P380), y el encargado y el permiso serían los de antes.
                        $stillExists = false;
                        $stillAllowed = false;
                        $updated = $uploads->store($connection, function (\PDO $connection) use ($id, $lang, $invalidVal, $currentUser, $name, $nit, $size, $activitySector, $actionLines, $esal, $country, $city, $longitude, $latitude, $address, $phoneCode, $phone, $linkedinLink, $websiteLink, $informativeEmail, $billingEmail, $affiliatedInstitutions, $status, $administrator, &$stillExists, &$stillAllowed): bool {
                            //Releída ya bloqueada: lo que se conserva y el archivo que se sustituye son los de ahora.
                            /** @var OrganizationMapper|null $mapper */
                            $mapper = OrganizationMapper::lockNotDeletedByID($connection, (int) $id);
                            $stillExists = $mapper !== null;
                            $stillAllowed = $mapper !== null && $mapper->canBeSavedBy($currentUser);
                            if ($mapper === null || !$stillAllowed) {
                                return false;
                            }
                            $storedAdministrator = $mapper->storedAdministratorID();
                            $administratorRequested = false;
                            if ($name !== $invalidVal) {$mapper->setLangData($lang, 'name', $name);}
                            if ($nit !== $invalidVal) {$mapper->setLangData($lang, 'nit', $nit);}
                            if ($size !== $invalidVal) {$mapper->setLangData($lang, 'size', $size);}
                            if ($actionLines !== $invalidVal) {$mapper->setLangData($lang, 'actionLines', $actionLines);}
                            if ($esal !== $invalidVal) {$mapper->setLangData($lang, 'esal', $esal);}
                            if ($country !== $invalidVal) {$mapper->setLangData($lang, 'country', $country);}
                            if ($city !== $invalidVal) {$mapper->setLangData($lang, 'city', $city);}
                            //Ausentes o vacías, se conservan las guardadas, o su nulo: nunca 0.
                            if ($longitude !== null && $latitude !== null) {
                                $mapper->longitude = $longitude;
                                $mapper->latitude = $latitude;
                            }
                            if ($address !== $invalidVal) {$mapper->setLangData($lang, 'address', $address);}
                            if ($phoneCode !== $invalidVal) {$mapper->phoneCode = $phoneCode;}
                            if ($phone !== $invalidVal) {$mapper->setLangData($lang, 'phone', $phone);}
                            if ($linkedinLink !== $invalidVal) {$mapper->setLangData($lang, 'linkedinLink', $linkedinLink);}
                            if ($websiteLink !== $invalidVal) {$mapper->setLangData($lang, 'websiteLink', $websiteLink);}
                            if ($informativeEmail !== $invalidVal) {$mapper->setLangData($lang, 'informativeEmail', $informativeEmail);}
                            if ($billingEmail !== $invalidVal) {$mapper->setLangData($lang, 'billingEmail', $billingEmail);}
                            if ($affiliatedInstitutions !== $invalidVal) {$mapper->affiliatedInstitutions = $affiliatedInstitutions;}
                            if (OrganizationMapper::canModifyAnyOrganization($currentUser->type)) {
                                if ($status !== null) {
                                    if ($status !== $invalidVal) {$mapper->setLangData($lang, 'status', $status);}
                                }
                                if ($administrator !== null) {
                                    if ($administrator !== $invalidVal) {
                                        //El encargado tiene que ser de esta organización, como en «Mi organización».
                                        $newAdminUser = UsersModel::getBy((int) $administrator);
                                        if (!is_object($newAdminUser) || (int) ($newAdminUser->organization ?? 0) !== (int) $mapper->id) {
                                            throw new SafeException(__(self::LANG_GROUP, 'El usuario seleccionado como encargado no pertenece a esta organización'));
                                        }
                                        $mapper->administrator = $administrator;
                                        $administratorRequested = true;
                                    }
                                }
                            }

                            if ($activitySector !== $invalidVal) {
                                if (is_array($activitySector)) {
                                    foreach ($activitySector as $l => $v) {
                                        $mapper->setLangData($l, 'activitySector', $v);
                                    }
                                } else {
                                    $mapper->setLangData($lang, 'activitySector', $activitySector);
                                }
                            }

                            self::ensureStorable($mapper, $actionLines);

                            foreach (self::uploadFields() as $uploadField => $uploadTypes) {
                                $current = FormUploadHandler::replaceableRoute($mapper, $mapper->$uploadField, array_keys(self::uploadFields()));
                                $stored = self::handlerUpload($uploadField, $mapper->folder, $current, $uploadTypes);
                                if (mb_strlen($stored) > 0) {
                                    $mapper->setLangData($lang, $uploadField, $stored);
                                }
                            }
                            if (!$administratorRequested) {
                                $mapper->administrator = $storedAdministrator;
                            }
                            return $mapper->update();
                        });
                        //Dejó de poder editarla entretanto: lo mismo que quien nunca pudo.
                        if ($stillExists && !$stillAllowed) {
                            return throw403($request);
                        }
                        $resultOperation->setSuccessOnSingleOperation($updated);

                        if ($updated) {

                            $resultOperation
                                ->setMessage($successEditMessage)
                                ->setValue('redirect', true)
                                ->setValue('redirect_to', self::routeName('list'));

                        } elseif ($stillExists) {

                            $resultOperation->setMessage($unknowErrorMessage);

                        } else {
                            //Eliminada entre la comprobación y el bloqueo: 404, como la que ya no existía.
                            return $response->withStatus(404)->withJson($resultOperation->setMessage($notExistsMessage));
                        }

                    } else {
                        //Lo inexistente y lo eliminado responden 404, como borrar (P380, H800).
                        return $response->withStatus(404)->withJson($resultOperation->setMessage($notExistsMessage));
                    }

                }

            } catch (SafeException|DuplicateException $e) {

                $resultOperation->setMessage($e->getMessage());

            } catch (HttpForbiddenException $e) {
                //throw403() lanza: sin esto, los catch de \Exception se comen la denegación.
                throw $e;
            } catch (\Exception $e) {
                $reference = log_exception($e);

                $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));

            }

        } catch (SafeException $e) {

            $resultOperation->setMessage($e->getMessage());

        } catch (ParsedValueException $e) {

            $resultOperation->setMessage($unknowErrorWithValuesMessage);
            log_exception($e);

        } catch (MissingRequiredParameterException|InvalidParameterValueException $e) {

            $resultOperation->setMessage($e->getMessage());
            log_exception($e);

        } catch (HttpForbiddenException $e) {
            throw $e;
        } catch (\Exception $e) {
            $reference = log_exception($e);

            $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));

        }

        return $response->withJson($resultOperation);
    }

    /**
     * Comprueba, antes de guardar, que todo lo que el registro va a escribir se puede guardar y volver a leer, `meta` incluida.
     *
     * @param EntityMapperExtensible $mapper Con sus valores nuevos ya puestos
     * @param mixed $actionLines Tal como llegan: el mapper las convierte al recibirlas
     * @return void
     * @throws SafeException Si algo no se puede guardar o no se volvería a leer
     */
    protected static function ensureStorable(EntityMapperExtensible $mapper, mixed $actionLines): void
    {
        $values = ['received' => $actionLines];
        foreach (array_keys($mapper->getFields()) as $field) {
            $value = $mapper->$field;
            if (is_scalar($value) || is_array($value)) {
                $values[$field] = $value;
            }
        }
        $values['meta'] = $mapper->metaValueToUpdate();
        $written = json_encode($values);
        $read = $written !== false ? json_decode($written) : null;
        $storable = $read instanceof \stdClass;
        foreach ($storable ? $mapper->getMetaProperties() : [] as $name => $property) {
            //El encargado se guarda por su id y se lee como usuario: su validación no vale para el id.
            if ($name !== 'administrator' && isset($read->meta->$name) && !$property->validateValue($read->meta->$name)) {
                $storable = false;
            }
        }
        if (!$storable) {
            throw new SafeException(__(self::LANG_GROUP, 'Hay un dato con caracteres o valores que no se pueden guardar. Revíselo e inténtelo de nuevo.'));
        }
    }

    /**
     * El alta de una organización. UN SOLO CAMINO: lo usa la acción HTTP y lo usa el alta pública por API (P37).
     *
     * Antes la API fabricaba una petición con `RequestRouteFactory::createFromGlobals()`, llamaba a `action()` y leía
     * su JSON. Eso dependía del nombre de la ruta que llegara —`isEditRoute()` no lo reconocía y reventaba— y el
     * `orgID` se leía sin mirar si el alta había salido bien.
     *
     * El estado y el idioma NO se reciben a discreción: un alta va siempre en el idioma por defecto, y solo quien puede
     * modificar cualquier organización elige el estado; el resto nace pendiente de aprobación.
     *
     * @param array<string,mixed> $values Al menos `name` y `nit`. El resto es opcional y se guarda si viene.
     *                                     Con `requiredRutLabel` el RUT pasa a ser obligatorio y esa
     *                                     clave es su nombre en el formulario: solo la pasa el panel,
     *                                     porque por la API no hay archivos que adjuntar.
     * @return OrganizationMapper|null La organización creada, o null si no se guardó.
     * @throws \Organizations\Exceptions\SafeException Si se exige el RUT y no llega ningún archivo, o si algo no se puede guardar.
     * @throws \Organizations\Exceptions\DuplicateException Si el nit ya existe.
     */
    public static function createOrganization(array $values): ?OrganizationMapper
    {

        $langValue = $values['lang'] ?? null;
        $lang = is_string($langValue) && trim($langValue) !== '' ? $langValue : (string) get_config('default_lang');
        $activitySector = $values['activitySector'] ?? null;
        $status = $values['status'] ?? null;
        $currentUser = getLoggedFrameworkUser();

        $mapper = new OrganizationMapper();

        $mapper->setLangData($lang, 'name', $values['name'] ?? null);
        $mapper->setLangData($lang, 'nit', $values['nit'] ?? null);
        $mapper->setLangData($lang, 'size', $values['size'] ?? null);
        $mapper->setLangData($lang, 'actionLines', $values['actionLines'] ?? null);
        $mapper->setLangData($lang, 'esal', $values['esal'] ?? null);
        $mapper->setLangData($lang, 'country', $values['country'] ?? null);
        $mapper->setLangData($lang, 'city', $values['city'] ?? null);
        $mapper->longitude = $values['longitude'] ?? null;
        $mapper->latitude = $values['latitude'] ?? null;
        $mapper->setLangData($lang, 'address', $values['address'] ?? null);
        $mapper->phoneCode = $values['phoneCode'] ?? null;
        $mapper->setLangData($lang, 'phone', $values['phone'] ?? null);
        $mapper->setLangData($lang, 'linkedinLink', $values['linkedinLink'] ?? null);
        $mapper->setLangData($lang, 'websiteLink', $values['websiteLink'] ?? null);
        $mapper->setLangData($lang, 'informativeEmail', $values['informativeEmail'] ?? null);
        $mapper->setLangData($lang, 'billingEmail', $values['billingEmail'] ?? null);
        $mapper->affiliatedInstitutions = $values['affiliatedInstitutions'] ?? null;
        $mapper->setLangData($lang, 'folder', str_replace('.', '', uniqid()));
        if ($currentUser !== null && OrganizationMapper::canModifyAnyOrganization($currentUser->type)) {
            if ($status !== null) {
                $mapper->setLangData($lang, 'status', $status);
            }
        } else {
            $mapper->setLangData($lang, 'status', OrganizationMapper::PENDING_APPROVAL);
        }

        if (is_array($activitySector)) {
            foreach ($activitySector as $l => $v) {
                $mapper->setLangData((string) $l, 'activitySector', $v);
            }
        } else {
            $mapper->setLangData($lang, 'activitySector', $activitySector);
        }

        self::ensureStorable($mapper, $values['actionLines'] ?? null);

        //Por la API no hay $_FILES y nunca los habrá: ahí la cadena vacía es correcta. Por eso el RUT
        //solo se exige cuando el llamador pasa `requiredRutLabel`, y solo lo pasa el formulario del panel.
        /** @var FormUploadHandler $uploads */
        $uploads = FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE)->deferred();
        $received = [];
        foreach (self::uploadFields() as $uploadField => $uploadTypes) {
            self::validateUploadOrFail($uploadField, $uploadTypes);
            $received[$uploadField] = $uploads->received($uploadField);
        }

        $requiredRutLabel = $values['requiredRutLabel'] ?? null;
        if (is_string($requiredRutLabel) && !$received['rut']) {
            throw new SafeException(sprintf(__(self::LANG_GROUP, 'Falta un archivo obligatorio: %s.'), $requiredRutLabel));
        }

        $saved = $uploads->store($mapper->getModel()->getDatabase(), function () use ($mapper, $lang): bool {
            /** @var OrganizationMapper $mapper */
            foreach (self::uploadFields() as $uploadField => $uploadTypes) {
                $mapper->setLangData($lang, $uploadField, self::handlerUpload($uploadField, $mapper->folder, null, $uploadTypes));
            }
            return $mapper->save();
        });

        return $saved ? $mapper : null;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @param array $args
     * @return Response
     */
    public function toDelete(Request $request, Response $response, array $args)
    {

        //──── Entrada ───────────────────────────────────────────────────────────────────────────

        //Definición de validaciones y procesamiento
        $expectedParameters = new Parameters([
            new Parameter(
                'id',
                    -1,
                function ($value) {
                    return Validator::isInteger($value);
                },
                true,
                function ($value) {
                    return (int) $value;
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $args;

        //Asignación de datos para procesar
        $expectedParameters->setInputValues($inputData);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Eliminar organización'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);
        $resultOperation->setValue('received', $inputData);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La organización que intenta eliminar no existe.');
        $successMessage = __(self::LANG_GROUP, 'Organización eliminada.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario

            /**
             * @var int $id
             */
            $id = $expectedParameters->getValue('id');

            try {

                $exists = OrganizationMapper::existsNotDeletedByID($id);

                if ($exists) {
                    //La guarda pudo ver el id aún sin crear: lo creado entre medias no se borra sin su permiso.
                    if (!self::allowedRoute('actions-delete', ['id' => $id])) {
                        return throw403($request);
                    }

                    //Dirección de redirección en caso de creación
                    $redirectURLOn = self::routeName('list');

                    $table = OrganizationMapper::TABLE;
                    $deleted = OrganizationMapper::DELETED;

                    $transactionSQLDeleteQueries = [
                        [
                            'query' => "UPDATE {$table} SET {$table}.status = {$deleted} WHERE id = :ID",
                            'aliasConfig' => [
                                ':ID' => $id,
                            ],
                        ],
                    ];

                    $pdo = OrganizationMapper::model()::getDb(Config::app_db('default')['db']);
                    if ($pdo === null) {
                        throw new SafeException(__(self::LANG_GROUP, 'No pudo conectarse a la base de datos'));
                    }

                    try {

                        $pdo->beginTransaction();

                        foreach ($transactionSQLDeleteQueries as $sqlQueryConfig) {

                            $query = $sqlQueryConfig['query'];
                            $aliasConfig = $sqlQueryConfig['aliasConfig'];

                            $preparedStatement = $pdo->prepare($query);
                            $preparedStatement->execute($aliasConfig);

                        }

                        $pdo->commit();

                        $resultOperation->setSuccessOnSingleOperation(true);

                        $resultOperation
                            ->setMessage($successMessage)
                            ->setValue('redirect', true)
                            ->setValue('redirect_to', $redirectURLOn);

                    } catch (\Exception $e) {
                        $reference = log_exception($e);
                        $pdo->rollBack();
                        $resultOperation->setValue('transactionError', CustomSlimErrorHandler::genericMessage($reference));
                        $resultOperation->setMessage($unknowErrorMessage);
                    }

                } else {
                    //Lo inexistente y lo eliminado responden 404, como su formulario de edición (H489).
                    return $response->withStatus(404)->withJson($resultOperation->setMessage($notExistsMessage));
                }

            } catch (HttpForbiddenException $e) {
                //throw403() lanza: sin esto, el catch de \Exception se come la denegación.
                throw $e;
            } catch (SafeException $e) {

                $resultOperation->setMessage($e->getMessage());

            } catch (\Exception $e) {
                $reference = log_exception($e);

                $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));

            }

        } catch (MissingRequiredParameterException $e) {

            $resultOperation->setMessage($e->getMessage());
            log_exception($e);

        } catch (ParsedValueException $e) {

            $resultOperation->setMessage($unknowErrorWithValuesMessage);
            log_exception($e);

        } catch (InvalidParameterValueException $e) {

            $resultOperation->setMessage($e->getMessage());
            log_exception($e);

        }

        return $response->withJson($resultOperation);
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
                'status',
                null,
                function ($value) {
                    return Validator::isInteger($value) || (is_string($value) && mb_strtoupper($value) == 'ANY');
                },
                true,
                function ($value) {
                    return (is_string($value) && mb_strtoupper($value) == 'ANY') ? 'ANY' : (int) $value;
                }
            ),
            new Parameter(
                'name',
                null,
                function ($value) {
                    return is_scalar($value) && mb_strlen((string) $value) > 0;
                },
                true,
                function ($value) {
                    return (string) $value;
                }
            ),
        ]);

        $expectedParameters->setInputValues($request->getQueryParams());
        $expectedParameters->validate();

        /**
         * @var int $page
         * @var int $perPage
         * @var int $status
         * @var string $name
         */
        $page = $expectedParameters->getValue('page');
        $perPage = $expectedParameters->getValue('per_page');
        $status = $expectedParameters->getValue('status');
        $name = $expectedParameters->getValue('name');

        $ignoreStatus = $status === 'ANY';
        $status = $status === 'ANY' ? null : $status;

        $sourceData = self::RESPONSE_SOURCE_NORMAL_RESULT;
        $result = self::_all($page, $perPage, $status, $name, $ignoreStatus);
        $response = $response->withJson($result);
        $response = $response->withHeader('PCSPHP-Response-Source', $sourceData);

        return $response;

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTables(Request $request, Response $response)
    {

        $status = $request->getQueryParam('status', null);

        $whereString = null;
        $and = 'AND';
        $table = OrganizationMapper::TABLE;
        $deleted = OrganizationMapper::DELETED;

        //Lo eliminado no sale con ningún estado pedido, tampoco con status=0 (P380).
        $where = [
            "{$table}.status != {$deleted}",
        ];
        //POR MARCADOR. La validación de dominio SE QUEDA: el `-1` cierra el dominio y el
        //marcador es la segunda línea de defensa, no la sustituta de la primera. Ver T163.
        $havingSegment = null;

        if ($status !== null) {
            $statusToCritery = in_array($status, array_keys(OrganizationMapper::STATUSES)) ? $status : -1;
            $havingSegment = new HavingSegment([
                new HavingItem("{$table}.status", HavingItem::EQUAL_OPERATOR, $statusToCritery, HavingItem::AND_OPERATOR),
            ]);
        }

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
        }

        $selectFields = OrganizationMapper::fieldsToSelect();

        $columnsOrder = [
            'code',
            'nit',
            'name',
            'countryName',
            'cityName',
        ];

        //Sin `code` de orden por defecto: es AL AZAR, y ordenar por él no diría nada. Manda la fecha.
        $customOrder = [
            'createdAt' => 'DESC',
            'updatedAt' => 'DESC',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([

            'where_string' => $whereString,
            'having_segment' => $havingSegment,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'custom_order' => $customOrder,
            'mapper' => new OrganizationMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {

                $mapper = OrganizationMapper::objectToMapper($e);
                //Null solo si al SELECT le faltara una columna: la fila se salta (un [] metería una fila vacía).
                if ($mapper === null) {
                    return null;
                }

                $hasEdit = self::allowedRoute('forms-edit', ['id' => $e->id]);
                $hasDelete = self::allowedRoute('actions-delete', ['id' => $e->id]);
                $editProfileLink = MyOrganizationProfileController::routeName('my-organization-profile', [
                    'organizationID' => $e->id,
                ], true);
                $hasEditProfile = mb_strlen($editProfileLink) > 0;
                $profileViewLink = OrganizationProfileController::routeName('profile', [
                    'organizationID' => $e->id,
                ], true);
                $hasProfileViewLink = mb_strlen($profileViewLink) > 0;

                //Una directa (Editar) y el resto en el menú; ningún icono repetido entre acciones distintas.
                $menu = [];
                if ($hasEditProfile) {
                    $menu[] = RowActions::action(__(self::LANG_GROUP, 'Perfil público'), $editProfileLink, 'id card outline');
                }
                if ($hasProfileViewLink && $e->id != OrganizationMapper::INITIAL_ID_GLOBAL) {
                    $menu[] = RowActions::action(__(self::LANG_GROUP, 'Ver perfil'), $profileViewLink, 'eye');
                }
                if ($hasDelete) {
                    $deleteLink = self::routeName('actions-delete', ['id' => $mapper->id]);
                    //Los atributos que espera delete-config.js, que sigue siendo quien borra.
                    $menu[] = RowActions::delete(__(self::LANG_GROUP, 'Eliminar'), $deleteLink, __(self::LANG_GROUP, '¿Seguro de eliminar el elemento?'), [
                        'delete-organization-button' => '',
                        'data-route' => $deleteLink,
                    ]);
                }
                $direct = $hasEdit ? RowActions::action(__(self::LANG_GROUP, 'Editar'), self::routeName('forms-edit', ['id' => $e->id]), 'edit') : null;

                $buttons = RowActions::cell($direct, $menu);
                $columns = [];

                $name = mb_strlen($e->name) <= 54 ? $e->name : mb_substr($e->name, 0, 51) . '...';

                $columns[] = escape_html($e->code);
                $columns[] = escape_html($e->nit);
                $columns[] = escape_html($name);
                $columns[] = escape_html($e->countryName);
                $columns[] = escape_html($e->cityName);
                $columns[] = $buttons;
                return $columns;
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * @param int $page =1
     * @param int $perPage =10
     * @param int $status =OrganizationMapper::ACTIVE
     * @param string $name =null
     * @param bool $ignoreStatus =false
     * @return PaginationResult
     */
    public static function _all(
        ?int $page = null,
        ?int $perPage = null,
        ?int $status = null,
        ?string $name = null,
        bool $ignoreStatus = false
    ) {
        $page ??= 1;
        $perPage ??= 10;
        $status ??= OrganizationMapper::ACTIVE;

        $table = OrganizationMapper::TABLE;
        $fields = OrganizationMapper::fieldsToSelect();
        $jsonExtractExists = OrganizationMapper::jsonExtractExistsMySQL();

        $whereString = null;
        $where = [];
        $and = 'AND';

        if (!$ignoreStatus) {

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.status = {$status}";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        //Lo eliminado no sale en ningún listado, tampoco con status=0 o ANY (P380).
        $deleted = OrganizationMapper::DELETED;
        $beforeOperator = !empty($where) ? $and : '';
        $where[] = "{$beforeOperator} ({$table}.status != {$deleted})";

        $boundValues = [];
        if ($name !== null) {

            $beforeOperator = !empty($where) ? $and : '';
            $nameField = OrganizationMapper::fieldCurrentLangForSQL('name');
            //Valor de la petición: va por marcador.
            $critery = "UPPER({$nameField}) LIKE UPPER(:name)";
            $boundValues[':name'] = "%{$name}%";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        //Verificación de idioma
        $defaultLang = Config::get_default_lang();
        $currentLang = Config::get_lang();

        if ($currentLang != $defaultLang) {

            if ($jsonExtractExists) {
                $beforeOperator = !empty($where) ? $and : '';
                $critery = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}')) IS NOT NULL";
                $where[] = "{$beforeOperator} ({$critery})";
            } else {
                $beforeOperator = !empty($where) ? $and : '';
                $critery = "POSITION('\"{$currentLang}\":{' IN meta) != 0 || POSITION(\"'{$currentLang}':{\" IN meta) != 0";
                $where[] = "{$beforeOperator} ({$critery})";
            }

        }

        if (!empty($where)) {
            $whereString = implode(' ', $where);
        }

        $fields = implode(', ', $fields);
        $sqlSelect = "SELECT {$fields} FROM {$table}";
        $sqlCount = "SELECT COUNT({$table}.id) AS total FROM {$table}";

        if ($whereString !== null) {
            $sqlSelect .= " WHERE {$whereString}";
            $sqlCount .= " WHERE {$whereString}";
        }

        $sqlSelect .= " ORDER BY " . implode(', ', OrganizationMapper::ORDER_BY_PREFERENCE);

        $pageQuery = new PageQuery($sqlSelect, $sqlCount, $page, $perPage, 'total', $boundValues);

        $parser = function ($element) {
            $element = OrganizationMapper::objectToMapper($element);
            //Va a una respuesta JSON: el mapper entero publicaría el esquema de la tabla (jsonSerialize() del paquete).
            return $element !== null ? array_diff_key($element->jsonSerialize(), array_flip(['table', 'primaryKey', 'foreingsKeys', 'fields'])) : null;
        };
        $each = !$jsonExtractExists ? function ($element) {
            $mapper = OrganizationMapper::objectToMapper($element);
            $element = OrganizationMapper::translateEntityObject($element);
            return $element;
        } : function ($element) {
            $mapper = OrganizationMapper::objectToMapper($element);
            return $element;
        };

        $pagination = $pageQuery->getPagination($parser, $each);

        return $pagination;
    }

    /**
     * @param string $currentLang
     * @param int $elementID
     * @return array
     */
    public static function allowedLangsForSelect(string $currentLang, int $elementID)
    {

        $allowedLangsForSelect = [];

        $allowedLangs = Config::get_allowed_langs();

        $allowedLangs = array_filter($allowedLangs, function ($l) use ($currentLang) {
            return $l != $currentLang;
        });

        array_unshift($allowedLangs, $currentLang);

        foreach ($allowedLangs as $i) {

            $value = self::routeName('forms-edit', ['id' => $elementID, 'lang' => $i]);

            $allowedLangsForSelect[$value] = __('lang', $i);

        }

        return $allowedLangsForSelect;

    }

    /**
     * @inheritDoc
     */
    public function render(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        return parent::render(self::BASE_VIEW_DIR . '/' . trim($name, '/'), $data, $mode, $format);
    }

    /**
     * Verificar si una ruta es permitida y determinar pasos para permitirla o no
     *
     * @param string $name
     * @param string $route
     * @param array $params
     * @return bool
     */
    protected static function _allowedRoute(string $name, string $route, array $params = [])
    {

        $getParam = function ($paramName) use ($params) {
            $_POST = isset($_POST) && is_array($_POST) ? $_POST : [];
            $_GET = isset($_GET) && is_array($_GET) ? $_GET : [];
            $paramValue = $params[$paramName] ?? null;
            $paramValue ??= $_GET[$paramName] ?? null;
            $paramValue ??= $_POST[$paramName] ?? null;
            return $paramValue;
        };

        $allow = $route !== '';

        if ($allow) {

            $currentUser = getLoggedFrameworkUser();

            if ($currentUser !== null) {

                $currentUserType = $currentUser->type;
                $currentUserID = $currentUser->id;

                if ($name == 'actions-delete') {

                    $id = ($getParam)('id');
                    $id = Validator::isInteger($id) ? (int) $id : -1;
                    $initialInmutableID = OrganizationMapper::INITIAL_ID_GLOBAL;
                    $organization = OrganizationMapper::getBy($id, 'id');
                    //Lo inexistente y lo eliminado no se deciden aquí: el método responde 404 (P380, H489).
                    $organization = $organization !== null && (int) $organization->status !== OrganizationMapper::DELETED ? $organization : null;
                    $allow = $organization === null;

                    if ($organization !== null && $initialInmutableID != $id) {

                        $createdByID = (int) $organization->createdBy;
                        $allow = $createdByID == $currentUserID;

                        if (in_array($currentUserType, OrganizationMapper::CAN_DELETE_ALL)) {
                            $allow = true;
                        }

                    }

                } elseif ($name == 'forms-edit' || $name == 'actions-edit') {

                    $allow = false;
                    $id = ($getParam)('id');
                    $id = Validator::isInteger($id) ? (int) $id : -1;
                    $organization = OrganizationMapper::getBy($id, 'id');
                    //Lo eliminado cuenta como lo que no existe: no se decide aquí, responde 404 (P380, H800).
                    $organization = $organization !== null && (int) $organization->status !== OrganizationMapper::DELETED ? $organization : null;
                    //Una organización que no existe no tiene meta: su encargado queda en -1.
                    $organizationMeta = $organization !== null ? json_decode($organization->meta) : null;
                    $organizationAdministratorID = is_object($organizationMeta) && property_exists($organizationMeta, 'administrator') ? $organizationMeta->administrator : -1;
                    $isEditor = in_array($currentUserType, OrganizationMapper::EDITORS);
                    $initialInmutableID = OrganizationMapper::INITIAL_ID_GLOBAL;
                    $isAdministrator = $currentUserID == $organizationAdministratorID;
                    //Lo inexistente y lo eliminado no se niegan por serlo: el formulario (editForm) y la acción (action)
                    //responden 404, como borrar (P380, H489, H800); DISABLE_NORMAL_EDIT_FORM, abajo, sigue mandando.
                    if ($organization === null) {
                        $allow = true;
                    }

                    if ($organization !== null) {

                        $currentUserOrganization = $currentUser->organization;
                        $allow = $isEditor && $currentUserOrganization == $organization->id && $currentUserOrganization !== $initialInmutableID;

                        if (in_array($currentUserType, OrganizationMapper::CAN_MODIFY_ALL)) {
                            $allow = true;
                        } else if (!$allow) {
                            if ($currentUserOrganization !== null) {
                                $allow = $isAdministrator;
                            }
                        }

                    }

                    if (OrganizationMapper::DISABLE_NORMAL_EDIT_FORM) {
                        $allowedOnDisableEditForm = [
                            UsersModel::TYPE_USER_ROOT,
                        ];
                        if (!in_array($currentUserType, $allowedOnDisableEditForm)) {
                            $allow = false;
                        }
                    }

                }

            }

        }

        return $allow;
    }

    /**
     * Los campos de archivo de una organización, con lo que admite cada uno.
     *
     * @return array<string,array>
     */
    private static function uploadFields(): array
    {
        return ['rut' => self::RUT_ALLOWED_TYPES, 'logo' => self::LOGO_ALLOWED_TYPES];
    }

    /**
     * Lo que comprueba la subida antes de mover, sin mover nada. Sin archivo en el campo, no hace nada.
     *
     * @param string $nameOnFiles El campo en $_FILES
     * @param array $allowedTypes Los mismos que pasa su handlerUpload()
     * @return void
     * @throws SafeException Con el mensaje que daría la subida
     */
    private static function validateUploadOrFail(string $nameOnFiles, array $allowedTypes): void
    {
        try {
            //RETORNO-IGNORADO: si llegó o no lo dice received(); aquí solo importa que, si llega, valga.
            FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE)->check($nameOnFiles, $allowedTypes);
        } catch (FormUploadRejectedException $e) {
            //Un tipo no permitido es culpa de quien sube: se le explica, y no es un error interno que registrar.
            /** @var FormUploadRejectedException $e */
            throw new SafeException($e->getMessage());
        }
    }

    /**
     * @param string $nameOnFiles
     * @param string $folder
     * @param string $currentRoute
     * @param array $allowedTypes
     * @param bool $setNameByInput
     * @param string $name
     * @return string
     * @throws \Exception
     */
    protected static function handlerUpload(?string $nameOnFiles, string $folder, ?string $currentRoute = null, ?array $allowedTypes = null, bool $setNameByInput = true, ?string $name = null)
    {
        try {
            //Dentro de store(), lo subido queda en su cuenta; fuera, el anterior se borra al momento.
            return FormUploadHandler::current(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE)
                ->upload($nameOnFiles, $folder, $currentRoute, $allowedTypes ?? [FileValidator::TYPE_ANY], $setNameByInput, $name);
        } catch (FormUploadRejectedException $e) {
            throw new SafeException($e->getMessage());
        }
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $routes = [];

        $groupSegmentURL = $group->getGroupSegment();

        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = ($lastIsBar ? '' : '/') . self::$URLDirectory;

        $classname = self::class;

        /**
         * @var int[]
         */
        $allRoles = UserTypes::codes();

        //Permisos
        $baseList = OrganizationMapper::CAN_VIEW_BASE_LIST;
        //Las tres capacidades se solapan —root está en CAN_MODIFY_ALL y en CAN_VIEW_BASE_LIST—, así
        //que sin deduplicar la ruta declaraba [0, 1, 0] y el 0 salía dos veces en quién la abre.
        $list = array_values(array_unique(array_merge(OrganizationMapper::CAN_VIEW_ALL, OrganizationMapper::CAN_MODIFY_ALL, OrganizationMapper::CAN_VIEW_BASE_LIST)));
        $creation = OrganizationMapper::CAN_MODIFY_ALL;
        $edition = array_merge(OrganizationMapper::EDITORS, OrganizationMapper::CAN_MODIFY_ALL, OrganizationMapper::PROFILE_EDITOR);
        $deletion = [
            UsersModel::TYPE_USER_ROOT,
        ];
        $routes = [

            //──── GET ───────────────────────────────────────────────────────────────────────────────
            //HTML
            new Route( //Vista del listado
                "{$startRoute}/list[/]",
                $classname . ':listView',
                self::$baseRouteName . '-list',
                'GET',
                true,
                null,
                $baseList
            ),
            new Route( //Formulario de crear
                "{$startRoute}/forms/add[/]",
                $classname . ':addForm',
                self::$baseRouteName . '-forms-add',
                'GET',
                true,
                null,
                $creation
            ),
            new Route( //Formulario de editar
                "{$startRoute}/forms/edit/{id}/{lang}[/]",
                $classname . ':editForm',
                self::$baseRouteName . '-forms-edit',
                'GET',
                true,
                null,
                $edition,
                [
                    'lang' => Config::get_default_lang(),
                ]
            ),

            //JSON
            new Route( //JSON con todos los elementos
                "{$startRoute}/all[/]",
                $classname . ':all',
                self::$baseRouteName . '-ajax-all',
                'GET',
                true,
                null,
                $list
            ),
            new Route( //Datos para datatables
                "{$startRoute}/datatables[/]",
                $classname . ':dataTables',
                self::$baseRouteName . '-datatables',
                'GET',
                true,
                null,
                $list
            ),

            //──── POST ──────────────────────────────────────────────────────────────────────────────

            new Route( //Acción de crear
                "{$startRoute}/action/add[/]",
                $classname . ':action',
                self::$baseRouteName . '-actions-add',
                'POST',
                true,
                null,
                $creation
            ),
            new Route( //Acción de editar
                "{$startRoute}/action/edit[/]",
                $classname . ':action',
                self::$baseRouteName . '-actions-edit',
                'POST',
                true,
                null,
                $edition
            ),
            new Route( //Acción de eliminar
                "{$startRoute}/action/delete/{id}[/]",
                $classname . ':toDelete',
                self::$baseRouteName . '-actions-delete',
                'POST',
                true,
                null,
                $deletion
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
}
