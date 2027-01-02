<?php

/**
 * NewsletterController.php
 */

namespace Newsletter\Controllers;

use App\Controller\ContactFormsController;
use Newsletter\Mappers\NewsletterSuscriberMapper;
use Newsletter\NewsletterLang;
use Newsletter\NewsletterRoutes;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Pagination\PageQuery;
use PiecesPHP\Core\Pagination\PaginationResult;
use PiecesPHP\Core\Roles;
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
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Exceptions\SafeException;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * NewsletterController.
 *
 * @package     Newsletter\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 */
class NewsletterController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /** Las suscripciones que puede intentar un visitante en una hora: más que un formulario de soporte, porque en un acto muchas personas comparten conexión. */
    const SUBSCRIPTIONS_MAX_PER_HOUR = 20;

    /**
     * @var string
     */
    protected static $URLDirectory = 'newsletter';
    /**
     * @var string
     */
    protected static $baseRouteName = 'newsletter-admin';
    /**
     * @var string
     */
    protected static $title = 'Contacto';
    /**
     * @var string
     */
    protected static $pluralTitle = 'Contactos';

    /**
     * @var HelperController
     */
    protected $helpController = null;

    const BASE_VIEW_DIR = 'newsletter';
    const BASE_JS_DIR = 'js/newsletter';
    const BASE_CSS_DIR = 'css';
    const LANG_GROUP = NewsletterLang::LANG_GROUP;

    public function __construct()
    {
        parent::__construct();

        self::$title = __(self::LANG_GROUP, self::$title);
        self::$pluralTitle = __(self::LANG_GROUP, self::$pluralTitle);

        $this->model = (new NewsletterSuscriberMapper())->getModel();
        set_title(self::$title);

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(NewsletterRoutes::staticRoute('globals-vars.css'), 'css');

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addForm(Request $request, Response $response)
    {

        set_custom_assets([
            NewsletterRoutes::staticRoute(self::BASE_JS_DIR . '/forms.js'),
        ], 'js');

        $action = self::routeName('actions-add');
        $backLink = self::routeName('list');

        $title = __(self::LANG_GROUP, 'Agregar contacto');
        $description = '';

        set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));

        $data = [];
        $data['action'] = $action;
        $data['langGroup'] = self::LANG_GROUP;
        $data['title'] = $title;
        $data['description'] = $description;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Contactos') => [
                'url' => $backLink,
            ],
            $title,
        ];

        $this->helpController->render('panel/layout/header');
        self::view('forms/add', $data);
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

        $element = new NewsletterSuscriberMapper($id);

        if ($element->id !== null && NewsletterSuscriberMapper::existsByID($element->id)) {

            set_custom_assets([
                NewsletterRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
                NewsletterRoutes::staticRoute(self::BASE_JS_DIR . '/forms.js'),
            ], 'js');

            $action = self::routeName('actions-edit');
            $backLink = self::routeName('list');

            $title = __(self::LANG_GROUP, 'Editar contacto');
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
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Contactos') => [
                    'url' => $backLink,
                ],
                $title,
            ];

            $this->helpController->render('panel/layout/header');
            self::view('forms/edit', $data, true, false);
            $this->helpController->render('panel/layout/footer');

            return $response;

        } else {
            throw new NotFoundException($request, $response);
        }

    }

    /**
     * @return void
     */
    public function listView()
    {

        $addLink = self::routeName('forms-add');
        $processTableLink = self::routeName('datatables');

        $title = __(self::LANG_GROUP, 'Contactos');
        $description = __(self::LANG_GROUP, 'Listado');

        set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));

        $data = [];
        $data['processTableLink'] = $processTableLink;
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
            NewsletterRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
            NewsletterRoutes::staticRoute(self::BASE_JS_DIR . '/list.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header');
        self::view('list', $data);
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
                'name',
                NewsletterSuscriberMapper::UNSPECIFIED_VALUE,
                function ($value) {
                    return is_string($value) && trim($value) !== '';
                },
                true,
                function ($value) {
                    return clean_string($value);
                }
            ),
            new Parameter(
                'email',
                null,
                function ($value) {
                    return is_string($value) && trim($value) !== '';
                },
                false,
                function ($value) {
                    return NewsletterSuscriberMapper::normalizeEmail($value);
                }
            ),
            new Parameter(
                'acceptUpdates',
                false,
                function ($value) {
                    $isNumber = Validator::isInteger($value);
                    $value = $isNumber ? $value == NewsletterSuscriberMapper::ACCEPT_UPDATES_YES : false;
                    return is_bool($value);
                },
                true,
                function ($value) {
                    return !is_bool($value) ? ((int) $value) === NewsletterSuscriberMapper::ACCEPT_UPDATES_YES : $value;
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Contacto'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'El contacto que intenta modificar no existe.');
        $successCreateMessage = __(self::LANG_GROUP, 'Contacto creado.');
        $successEditMessage = __(self::LANG_GROUP, 'Datos guardados.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var int $id
             * @var string $name
             * @var string $email
             * @var bool $acceptUpdates
             */
            $id = $expectedParameters->getValue('id');
            $name = $expectedParameters->getValue('name');
            $email = $expectedParameters->getValue('email');
            $acceptUpdates = $expectedParameters->getValue('acceptUpdates');

            //LA OPERACIÓN LA DECIDE LA RUTA, que es lo mismo que concede el permiso. Ver T120.
            $isEdit = self::isEditRoute($request);
            if ($isEdit !== ($id !== -1)) {
                return self::rejectOperationMismatch($request, $response, $isEdit, $id);
            }
            //Lo inexistente da 404 antes de guardar, como su formulario de edición (H809).
            if ($isEdit && !NewsletterSuscriberMapper::existsByID($id)) {
                return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
            }

            //Un correo, un contacto. Al editar, solo si cambia: los repetidos de antes tienen que poder editarse.
            $current = $isEdit ? NewsletterSuscriberMapper::getBy($id) : null;
            if (($current === null || !NewsletterSuscriberMapper::isSameEmail((string) $current->email, $email)) && NewsletterSuscriberMapper::isEmailOfAnother($email, max(0, $id))) {
                return $response->withJson($resultOperation->setMessage(strReplaceTemplate(__(self::LANG_GROUP, 'El email "{EMAIL}" ya existe'), [
                    '{EMAIL}' => escape_html($email),
                ])));
            }

            try {

                if (!$isEdit) {
                    //Nuevo

                    $mapper = new NewsletterSuscriberMapper();

                    $mapper->name = $name;
                    $mapper->email = $email;
                    $mapper->setConsent($acceptUpdates, NewsletterSuscriberMapper::CONSENT_ORIGIN_PANEL);

                    $saved = $mapper->save();
                    $resultOperation->setSuccessOnSingleOperation($saved);

                    if ($saved) {

                        $mapper->id = $mapper->getInsertIDOnSave();

                        $resultOperation
                            ->setMessage($successCreateMessage)
                            ->setValue('redirect', true)
                            ->setValue('redirect_to', self::routeName('list'));

                    } else {
                        $resultOperation->setMessage($unknowErrorMessage);
                    }

                } else {
                    //Existente

                    $mapper = new NewsletterSuscriberMapper((int) $id);
                    $exists = !is_null($mapper->id);

                    if ($exists) {

                        $mapper->name = $name;
                        $mapper->email = $email;
                        $mapper->setConsent($acceptUpdates, NewsletterSuscriberMapper::CONSENT_ORIGIN_PANEL);

                        $updated = $mapper->update();
                        $resultOperation->setSuccessOnSingleOperation($updated);

                        if ($updated) {

                            $resultOperation
                                ->setMessage($successEditMessage)
                                ->setValue('redirect', true)
                                ->setValue('redirect_to', self::routeName('list'));

                        } else {

                            $resultOperation->setMessage($unknowErrorMessage);

                        }

                    } else {
                        //Borrado tras la comprobación de arriba: el mismo 404.
                        return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
                    }

                }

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

        } catch (\Exception $e) {
            $reference = log_exception($e);

            $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));

        }

        return $response->withJson($resultOperation);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addSuscriber(Request $request, Response $response)
    {

        //──── Entrada ───────────────────────────────────────────────────────────────────────────

        //Definición de validaciones y procesamiento
        $expectedParameters = new Parameters([
            new Parameter(
                'email',
                null,
                function ($value) {
                    //Ruta pública sin sesión: solo un correo válido, con la regla del formulario de contacto.
                    return is_string($value) && ContactFormsController::isValidEmail(ContactFormsController::cleanEmail($value));
                },
                false,
                function ($value) {
                    //Recortado como se validó: si no, el mismo correo con un espacio entra dos veces.
                    return ContactFormsController::cleanEmail($value);
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Añadir al boletín'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $successCreateMessage = __(self::LANG_GROUP, 'Ha sido añadido satisfactoriamente.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var string $email
             */
            $email = $expectedParameters->getValue('email');

            try {

                if (OTPRateLimiter::ipSendLimitReached(OTPRateLimiter::VIA_PUBLIC_SUBSCRIPTION, OTPRateLimiter::clientIP(), self::SUBSCRIPTIONS_MAX_PER_HOUR)) {
                    //La misma forma y el mismo código que un correo que ya acepta. El aviso leve se agrupa: frenar no llena el registro.
                    $reference = log_soft_error('Un visitante pasó del tope de suscripciones por hora desde el sitio.');
                    $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));
                } else {
                    //Cuenta el INTENTO, antes de registrar y como fallo: no es un acceso, y los informes cuentan los éxitos como ingresos.
                    OTPRateLimiter::record(OTPRateLimiter::VIA_PUBLIC_SUBSCRIPTION, null, '', false, (string) __(self::LANG_GROUP, 'Intento de suscripción desde el sitio.'));
                    if (NewsletterSuscriberMapper::register(NewsletterSuscriberMapper::UNSPECIFIED_VALUE, $email, true, NewsletterSuscriberMapper::CONSENT_ORIGIN_SUBSCRIPTION)) {
                        $resultOperation->setSuccessOnSingleOperation(true);
                        $resultOperation
                            ->setMessage($successCreateMessage)
                            ->setValue('redirect', false);
                    } else {
                        //Quien ya estaba en «Sí», o en un «No» que solo cambia el equipo, sin distinguirlos, recibe el error de siempre: esa respuesta es contrato publicado de la API.
                        $reference = log_soft_error('Se pidió una suscripción que no cambia nada: el correo ya acepta comunicaciones, o solo lo puede cambiar el equipo.');
                        $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));
                    }
                }

            } catch (\Exception $e) {
                $reference = log_exception($e);

                $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));

            }

        } catch (MissingRequiredParameterException $e) {

            $resultOperation->setMessage($e->getMessage());
            //Lo que escribe un visitante no es un error del sistema: un aviso leve, que se agrupa, y sin el correo.
            log_soft_error('Se pidió una suscripción desde el sitio sin un correo.'); //RETORNO-IGNORADO: el mensaje al visitante no lleva referencia

        } catch (ParsedValueException $e) {

            $resultOperation->setMessage($unknowErrorWithValuesMessage);
            log_exception($e);

        } catch (InvalidParameterValueException $e) {

            $resultOperation->setMessage($e->getMessage());
            log_soft_error('Se pidió una suscripción desde el sitio con un correo que no vale.'); //RETORNO-IGNORADO: el mensaje al visitante no lleva referencia

        } catch (\Exception $e) {
            $reference = log_exception($e);

            $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));

        }

        return $response->withJson($resultOperation);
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

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Eliminar contacto'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);
        $resultOperation->setValue('received', $inputData);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'El contacto que intenta eliminar no existe.');
        $successMessage = __(self::LANG_GROUP, 'Contacto eliminado.');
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

                $exists = NewsletterSuscriberMapper::existsByID($id);

                if ($exists) {

                    //Dirección de redirección en caso de creación
                    $redirectURLOn = self::routeName('list');

                    $table = NewsletterSuscriberMapper::TABLE;

                    $transactionSQLDeleteQueries = [
                        [
                            'query' => "DELETE FROM {$table} WHERE id = :ID",
                            'aliasConfig' => [
                                ':ID' => $id,
                            ],
                        ],
                    ];

                    $pdo = NewsletterSuscriberMapper::model()::getDb(Config::app_db('default')['db']);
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
                    //Lo inexistente responde 404, como su formulario de edición (H809).
                    return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
                }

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
        ]);

        $expectedParameters->setInputValues($request->getQueryParams());
        $expectedParameters->validate();

        /**
         * @var int $page
         * @var int $perPage
         */
        $page = $expectedParameters->getValue('page');
        $perPage = $expectedParameters->getValue('per_page');

        $result = self::_all($page, $perPage);
        return $response->withJson($result);

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTables(Request $request, Response $response)
    {

        $whereString = null;
        $table = NewsletterSuscriberMapper::TABLE;
        $where = [];

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
        }

        $selectFields = NewsletterSuscriberMapper::fieldsToSelect();

        $columnsOrder = [
            "{$table}.id",
            'name',
            'email',
            'acceptUpdatesDisplay',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([

            'where_string' => $whereString,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'mapper' => new NewsletterSuscriberMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {

                $mapper = NewsletterSuscriberMapper::objectToMapper($e);
                //Null solo si al SELECT le faltara una columna: la fila se salta (un [] metería una fila vacía).
                if ($mapper === null) {
                    return null;
                }

                $hasEdit = self::allowedRoute('forms-edit', ['id' => $e->id]);
                $hasDelete = self::allowedRoute('actions-delete', ['id' => $e->id]);
                $menu = [];
                if ($hasDelete) {
                    $deleteLink = self::routeName('actions-delete', ['id' => $mapper->id]);
                    //Los atributos que espera delete-config.js, que sigue siendo quien borra.
                    $menu[] = RowActions::delete(__(self::LANG_GROUP, 'Eliminar'), $deleteLink, __(self::LANG_GROUP, '¿Seguro de eliminar el elemento?'), [
                        'delete-newsletter-suscriber-button' => '',
                        'data-route' => $deleteLink,
                    ]);
                }
                $direct = $hasEdit ? RowActions::action(__(self::LANG_GROUP, 'Editar'), self::routeName('forms-edit', ['id' => $e->id]), 'edit') : null;
                $buttons = RowActions::cell($direct, $menu);
                $columns = [];

                $columns[] = $e->idPadding;
                //Escapados: el correo llega de una suscripción pública, y los registros de antes no se validaron.
                $columns[] = htmlspecialchars((string) $mapper->nameDisplay(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $columns[] = htmlspecialchars((string) $mapper->emailDisplay(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $columns[] = $e->acceptUpdatesDisplay;
                $columns[] = $buttons;
                return $columns;
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * @param int $page =1
     * @param int $perPage =10
     * @return PaginationResult
     */
    public static function _all(?int $page = null, ?int $perPage = null)
    {
        $page ??= 1;
        $perPage ??= 10;
        $table = NewsletterSuscriberMapper::TABLE;
        $fields = NewsletterSuscriberMapper::fieldsToSelect();

        $whereString = null;
        $where = [];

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

        $sqlSelect .= " ORDER BY " . implode(', ', NewsletterSuscriberMapper::ORDER_BY_PREFERENCE);

        $pageQuery = new PageQuery($sqlSelect, $sqlCount, $page, $perPage, 'total');

        $parser = null;
        $each = null;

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

            $value = self::routeName('forms-edit', ['id' => $elementID]);

            $allowedLangsForSelect[$value] = __('lang', $i);

        }

        return $allowedLangsForSelect;

    }

    /**
     * @param string $name
     * @param array $data
     * @param bool $mode
     * @param bool $format
     * @return void|string
     */
    public static function view(string $name, array $data = [], bool $mode = true, bool $format = true)
    {
        return (new NewsletterController)->render(self::BASE_VIEW_DIR . '/' . trim($name, '/'), $data, $mode, $format);
    }

    /**
     * @param RouteGroup $groupAdministration Las rutas con sesión: la gestión de contactos.
     * @param RouteGroup|null $groupPublic Las rutas sin sesión: el alta desde el formulario público (P51).
     * @param bool $withPublic Si se registran las rutas sin sesión (con public_area = false, no: P399).
     * @return RouteGroup[] Con los índices groupAdministration y groupPublic
     */
    public static function routes(RouteGroup $groupAdministration, ?RouteGroup $groupPublic = null, bool $withPublic = true)
    {
        //Opcional porque `AdminPanelController::routes()` recibe un grupo: sin el público, todo va al único.
        $groupPublic ??= $groupAdministration;
        $routes = [];

        $groupSegmentURL = $groupAdministration->getGroupSegment();

        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = ($lastIsBar ? '' : '/') . self::$URLDirectory;

        $classname = self::class;

        //Permisos: ver, crear, editar y borrar van juntos, o el modulo se entrega a medias.
        /**
         * @var array<int>
         */
        $modulo = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
        ];
        $list = $modulo;
        $creation = $modulo;
        $edition = $modulo;
        $deletion = $modulo;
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
                $list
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
                "{$startRoute}/forms/edit/{id}[/]",
                $classname . ':editForm',
                self::$baseRouteName . '-forms-edit',
                'GET',
                true,
                null,
                $edition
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
                "{$startRoute}/add[/]",
                $classname . ':addSuscriber',
                self::$baseRouteName . '-add',
                'POST'
            ),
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

        //Cada ruta va al grupo que dice su `require_login`: la suscripción es pública aunque su nombre diga «admin».
        foreach ($routes as $route) {
            if ($route->requireLogin() === true) {
                $groupAdministration->register([$route]);
            } elseif ($withPublic) {
                $groupPublic->register([$route]);
            }
        }

        return [
            'groupAdministration' => $groupAdministration,
            'groupPublic' => $groupPublic,
        ];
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
