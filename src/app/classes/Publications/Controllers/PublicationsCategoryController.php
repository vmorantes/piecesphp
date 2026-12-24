<?php

/**
 * PublicationsCategoryController.php
 */

namespace Publications\Controllers;

use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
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
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Exceptions\DuplicateException;
use Publications\Exceptions\SafeException;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsLang;
use Publications\PublicationsRoutes;

/**
 * PublicationsCategoryController.
 *
 * @package     Publications\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 */
class PublicationsCategoryController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'publications/categories';
    /**
     * @var string
     */
    protected static $baseRouteName = 'publications-category-admin';
    /**
     * @var string
     */
    protected static $title = 'Categoría de publicación';
    /**
     * @var string
     */
    protected static $pluralTitle = 'Categorías de publicaciones';

    /**
     * @var HelperController
     */
    protected $helpController = null;

    const BASE_VIEW_DIR = 'categories';
    const BASE_CSS_DIR = 'css';
    const BASE_JS_DIR = 'js/categories';
    const LANG_GROUP = PublicationsLang::LANG_GROUP;

    /**
     * Opción del proyecto (`$config` de app/config/config.php): ids de categoría que no se pueden eliminar, además de
     * UNCATEGORIZED_ID, que lo está siempre. Las que el proyecto busca por id (una lista del sitio público, un menú).
     */
    const PROTECTED_CATEGORIES_CONFIG = 'publications_protected_categories';

    public function __construct()
    {
        parent::__construct();

        self::$title = __(self::LANG_GROUP, self::$title);
        self::$pluralTitle = __(self::LANG_GROUP, self::$pluralTitle);

        $this->model = (new PublicationCategoryMapper())->getModel();
        set_title(self::$pluralTitle);

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());
        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(PublicationsRoutes::staticRoute('globals-vars.css'), 'css');
        add_global_asset(PublicationsRoutes::staticRoute(self::BASE_CSS_DIR . '/publications.css'), 'css');

        PublicationCategoryMapper::uncategorizedCategory();

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addForm(Request $request, Response $response)
    {

        set_custom_assets([
            PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/forms.js'),
        ], 'js');

        $action = self::routeName('actions-add');
        $backLink = self::routeName('list');

        $title = __(self::LANG_GROUP, 'Agregar categoría');
        $description = '';

        set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));

        $langsOptions = array_to_html_options(HelperController::getLangsForSelect(), Config::get_default_lang());

        $data = [];
        $data['action'] = $action;
        $data['backLink'] = $backLink;
        $data['langGroup'] = self::LANG_GROUP;
        $data['title'] = $title;
        $data['langsOptions'] = $langsOptions;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Categorías') => [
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
        $id = Validator::isInteger($id) || $id == PublicationCategoryMapper::UNCATEGORIZED_ID ? (int) $id : null;

        $mode = $request->getQueryParam('mode', null);
        $mode = is_string($mode) ? $mode : null;
        $detailMode = $mode == 'detail';

        $element = new PublicationCategoryMapper($id);

        if ($element->id !== null && PublicationCategoryMapper::existsByID($element->id)) {

            set_custom_assets([
                PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
                PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/forms.js'),
            ], 'js');

            $action = self::routeName('actions-edit');
            $backLink = self::routeName('list');

            $title = __(self::LANG_GROUP, 'Edición de categoría');
            $description = '';

            set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));

            $data = [];
            $data['action'] = $action;
            $data['element'] = $element;
            $data['backLink'] = $backLink;
            $data['deleteRoute'] = self::routeName('actions-delete', ['id' => $element->id]);
            $data['allowDelete'] = self::allowedRoute('actions-delete', ['id' => $element->id]);
            $data['langGroup'] = self::LANG_GROUP;
            $data['title'] = $title;
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Categorías') => [
                    'url' => $backLink,
                ],
                $title,
            ];
            $data['detailMode'] = $detailMode;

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
        $processTableLink = self::routeName('datatables');

        $title = __(self::LANG_GROUP, 'Categorías de publicaciones');

        set_title($title);

        $data = [];
        $data['processTableLink'] = $processTableLink;
        $data['langGroup'] = self::LANG_GROUP;
        $data['addLink'] = $addLink;
        $data['hasPermissionsAdd'] = (string) $addLink !== '';
        $data['addAction'] = self::routeName('actions-add');
        $data['langs'] = Config::get_allowed_langs();
        $data['defaultLang'] = Config::get_default_lang();
        $data['title'] = $title;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Publicaciones') => [
                'url' => PublicationsController::routeName('list'),
            ],
            __(self::LANG_GROUP, 'Categorías'),
        ];

        set_custom_assets([
            PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
            PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/list.js'),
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

        //──── Entrada ───────────────────────────────────────────────────────────────────────────

        //Definición de validaciones y procesamiento
        $baseLang = $request->getParsedBodyParam('baseLang', Config::get_default_lang());
        $allowedLangs = Config::get_allowed_langs();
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
                null,
                function ($value) use ($baseLang) {
                    $valid = is_array($value);
                    if ($valid) {
                        foreach ($value as $langCode => $text) {
                            $valid = $langCode == $baseLang ? mb_strlen(trim($text)) > 0 : true;
                            if (!$valid) {
                                break;
                            }
                        }
                        $valid = $valid && array_key_exists($baseLang, $value);
                    }
                    return $valid;
                },
                false,
                function ($value) use ($allowedLangs) {
                    $parsed = [];
                    foreach ($value as $langCode => $text) {
                        if (in_array($langCode, $allowedLangs)) {
                            $parsed[$langCode] = clean_string($text);
                        }
                    }
                    return $parsed;
                }
            ),
            new Parameter(
                'baseLang',
                null,
                function ($value) {
                    $valid = is_string($value) && mb_strlen(trim($value)) > 0;
                    $allowedLangs = Config::get_allowed_langs();
                    if ($valid) {
                        $valid = in_array($value, $allowedLangs);
                        if (!$valid) {
                            throw new SafeException(__(self::LANG_GROUP, 'El idioma seleccionado no es válido.'));
                        }
                    }
                    return $valid;
                },
                true,
                function ($value) {
                    return is_string($value) && mb_strlen(trim($value)) > 0 ? $value : Config::get_default_lang();
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Categoría'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La categoría que intenta modificar no existe.');
        $successCreateMessage = __(self::LANG_GROUP, 'Categoría creada.');
        $successEditMessage = __(self::LANG_GROUP, 'Datos guardados.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');

        //Lo inexistente da 404 antes de validar (H809). Sin id, -1 o no entero sigue: el 400 de
        //rejectOperationMismatch() o la validación.
        if (self::isEditRoute($request)) {
            $bodyID = is_array($inputData) && Validator::isInteger($inputData['id'] ?? null) ? (int) $inputData['id'] : null;
            if ($bodyID !== null && $bodyID !== -1 && !PublicationCategoryMapper::existsByID($bodyID)) {
                return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
            }
        }

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var int $id
             * @var string $baseLang
             * @var array<string,string> $name
             */
            $id = $expectedParameters->getValue('id');
            $baseLang = $expectedParameters->getValue('baseLang');
            $name = $expectedParameters->getValue('name');

            //LA OPERACIÓN LA DECIDE LA RUTA, que es lo mismo que concede el permiso. Ver T120.
            $isEdit = self::isEditRoute($request);
            if ($isEdit !== ($id !== -1)) {
                return self::rejectOperationMismatch($request, $response, $isEdit, $id);
            }

            try {

                if (!$isEdit) {
                    //Nuevo

                    $mapper = new PublicationCategoryMapper();
                    $mapper->baseLang = $baseLang;

                    foreach ($name as $langName => $textName) {
                        if (mb_strlen($textName) > 0) {
                            $mapper->setLangData($langName, 'name', $textName);
                        }
                    }

                    $saved = $mapper->save();

                    $mapper->id = $mapper->getInsertIDOnSave();

                    $resultOperation->setSuccessOnSingleOperation($saved);

                    if ($saved) {

                        $resultOperation
                            ->setMessage($successCreateMessage)
                            ->setValue('redirect', true)
                            ->setValue('redirect_to', self::routeName('forms-edit', [
                                'id' => $mapper->id,
                            ]));

                    } else {
                        $resultOperation->setMessage($unknowErrorMessage);
                    }
                } else {
                    //Existente

                    $mapper = new PublicationCategoryMapper((int) $id);
                    $exists = !is_null($mapper->id);

                    if ($exists) {

                        foreach ($name as $langName => $textName) {
                            if (mb_strlen($textName) > 0) {
                                $mapper->setLangData($langName, 'name', $textName);
                            }
                        }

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

                        return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);

                    }

                }

            } catch (SafeException|DuplicateException $e) {

                $resultOperation->setMessage($e->getMessage());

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
                    if ($value == PublicationCategoryMapper::UNCATEGORIZED_ID || $value == (string) PublicationCategoryMapper::UNCATEGORIZED_ID) {
                        $value = PublicationCategoryMapper::UNCATEGORIZED_ID;
                    }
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

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Eliminar categoría'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);
        $resultOperation->setValue('received', $inputData);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La categoría que intenta eliminar no existe.');
        $successMessage = __(self::LANG_GROUP, 'Categoría eliminada.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');
        $notAllowedDelete = __(self::LANG_GROUP, 'No está permitido eliminar esta categoría.');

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

                $exists = PublicationCategoryMapper::existsByID($id);

                if ($exists) {

                    //Dirección de redirección en caso de creación
                    $redirectURLOn = self::routeName('list');

                    $tablePublications = PublicationMapper::TABLE;
                    $table = PublicationCategoryMapper::TABLE;

                    $uncategorizedMapper = PublicationCategoryMapper::uncategorizedCategory();

                    //La ruta se puede pedir sin el botón del listado: la protección se comprueba también aquí.
                    if (self::isProtectedCategory($id)) {
                        throw new SafeException($notAllowedDelete);
                    }

                    $transactionSQLDeleteQueries = [
                        [
                            'query' => "UPDATE {$tablePublications} SET {$tablePublications}.category = {$uncategorizedMapper->id} WHERE category = :ID",
                            'aliasConfig' => [
                                ':ID' => $id,
                            ],
                        ],
                        [
                            'query' => "DELETE FROM {$table} WHERE id = :ID",
                            'aliasConfig' => [
                                ':ID' => $id,
                            ],
                        ],
                    ];

                    $pdo = PublicationCategoryMapper::model()->getDatabase();

                    try {

                        //Null solo sin conexión, que el arranque ya exige: aquí sería un fallo de verdad, y el catch lo registra.
                        if ($pdo === null) {
                            throw new \Exception('Sin conexión a la base de datos al borrar la categoría ' . $id);
                        }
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
                        if ($pdo !== null && $pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $resultOperation->setValue('transactionError', CustomSlimErrorHandler::genericMessage($reference));
                        $resultOperation->setMessage($unknowErrorMessage);
                    }

                } else {
                    return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
                }

            } catch (SafeException $e) {
                //El motivo es para quien borra (H370): no es un fallo del sistema.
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

        $selectFields = PublicationCategoryMapper::fieldsToSelect();

        //Por POSICIÓN, como las columnas de la vista; el nombre busca también por número.
        $columnsOrder = [
            ['name', PublicationCategoryMapper::TABLE . '.id'],
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $langs = Config::get_allowed_langs();
        $editAction = self::routeName('actions-edit');

        $result = DataTablesHelper::process([

            'where_string' => $whereString,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'mapper' => new PublicationCategoryMapper(),
            'request' => $request,
            'on_set_data' => function ($e) use ($langs, $editAction) {

                $mapper = PublicationCategoryMapper::objectToMapper($e);
                //Null solo si al SELECT le faltara una columna: la fila se salta (un [] metería una fila vacía).
                if ($mapper === null) {
                    return null;
                }

                $hasEdit = self::allowedRoute('forms-edit', ['id' => $mapper->id]);
                $hasDelete = self::allowedRoute('actions-delete', ['id' => $mapper->id]);
                $name = (string) $mapper->currentLangData('name');

                $direct = null;
                if ($hasEdit) {
                    //Editar abre la ventana del listado con sus valores; su enlace, la página, queda para quien no la tenga.
                    $values = ['id' => (string) $mapper->id, 'baseLang' => (string) $mapper->baseLang, '__required' => ["name[{$mapper->baseLang}]"]];
                    foreach ($langs as $lang) {
                        $values["name[{$lang}]"] = (string) $mapper->getLangData($lang, 'name', false, '');
                    }
                    $direct = RowActions::action(__(self::LANG_GROUP, 'Editar'), self::routeName('forms-edit', ['id' => $mapper->id]), 'edit', [
                        'data-content-modal' => 'publications-category-modal',
                        'data-content-modal-values' => json_encode($values, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
                        'data-content-modal-action' => $editAction,
                        'data-content-modal-title' => sprintf(__(self::LANG_GROUP, 'Editar: %s'), $name),
                    ]);
                }
                $menu = [];
                if ($hasDelete) {
                    $deleteLink = self::routeName('actions-delete', ['id' => $mapper->id]);
                    //Los atributos que espera delete-config.js, que sigue siendo quien borra.
                    $menu[] = RowActions::delete(__(self::LANG_GROUP, 'Eliminar'), $deleteLink, __(self::LANG_GROUP, '¿Seguro de eliminar el elemento?'), [
                        'delete-publication-category-button' => '',
                        'data-route' => $deleteLink,
                    ]);
                }

                return [
                    escape_html($name),
                    RowActions::cell($direct, $menu),
                ];
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * @param int $page
     * @param int $perPage
     * @param int $category
     * @return PaginationResult
     */
    public static function _all(int $page = 1, int $perPage = 10)
    {
        $table = PublicationCategoryMapper::TABLE;
        $fields = PublicationCategoryMapper::fieldsToSelect();

        $whereString = null;
        $where = [];

        //Verificar idiomas
        $showAlways = false; //Define si se muestra siempre aunque no tenga traducción
        $currentLang = Config::get_lang();

        if (!$showAlways) {
            $beforeOperator = !empty($where) ? 'AND' : '';
            $critery = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}')) IS NOT NULL || JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.baseLang')) = '{$currentLang}'";
            $where[] = "{$beforeOperator} ({$critery})";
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

        $sqlSelect .= " ORDER BY " . implode(', ', PublicationCategoryMapper::ORDER_BY_PREFERENCE);

        $pageQuery = new PageQuery($sqlSelect, $sqlCount, $page, $perPage, 'total');

        $parser = null;
        $each = null;

        $pagination = $pageQuery->getPagination($parser, $each);

        return $pagination;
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

        $allow = $route !== '';

        if ($allow) {

            if ($name == 'actions-delete') { //Denegar ruta de eliminación a las categorías protegidas

                if (array_key_exists('id', $params)) {

                    $allow = !self::isProtectedCategory($params['id']);

                }

            }

        }

        return $allow;
    }

    /**
     * Si la categoría no se puede eliminar: UNCATEGORIZED_ID o una de PROTECTED_CATEGORIES_CONFIG.
     *
     * @param mixed $id
     * @return bool
     */
    public static function isProtectedCategory($id): bool
    {
        if (!is_scalar($id) || !Validator::isInteger($id)) {
            return false;
        }
        return in_array((int) $id, self::protectedCategoryIDs(), true);
    }

    /**
     * Los ids que no se pueden eliminar: UNCATEGORIZED_ID y los de PROTECTED_CATEGORIES_CONFIG.
     * Una entrada que no sea un entero se ignora y queda en el registro de errores; las demás siguen protegidas.
     *
     * @return int[]
     */
    public static function protectedCategoryIDs(): array
    {
        $ids = [PublicationCategoryMapper::UNCATEGORIZED_ID];
        $configured = get_config(self::PROTECTED_CATEGORIES_CONFIG);
        if ($configured === false || $configured === null || $configured === []) {
            return $ids;
        }
        $configured = is_array($configured) ? $configured : [$configured];
        $valid = array_filter($configured, fn ($id): bool => is_scalar($id) && Validator::isInteger($id));
        if (count($valid) !== count($configured)) {
            log_exception(new \RuntimeException("\$config['" . self::PROTECTED_CATEGORIES_CONFIG . "'] tiene que ser una lista de ids enteros: lo que no lo es se ignora."));
        }
        foreach ($valid as $id) {
            $ids[] = (int) $id;
        }
        return array_values(array_unique($ids));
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
        $list = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
            UsersModel::TYPE_USER_INSTITUCIONAL,
        ];
        $creation = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
            UsersModel::TYPE_USER_INSTITUCIONAL,
        ];
        $edition = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
            UsersModel::TYPE_USER_INSTITUCIONAL,
        ];
        $deletion = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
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

        return $group;
    }
}
