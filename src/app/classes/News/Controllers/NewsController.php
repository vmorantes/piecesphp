<?php

/**
 * NewsController.php
 */

namespace News\Controllers;

use News\Exceptions\DuplicateException;
use News\Exceptions\SafeException;
use News\Mappers\NewsCategoryMapper;
use News\Mappers\NewsMapper;
use News\Mappers\NewsReadedMapper;
use News\NewsLang;
use News\NewsRoutes;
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
use PiecesPHP\Core\Utilities\Helpers\StatusLabel;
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
 * NewsController.
 *
 * @package     News\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2022
 */
class NewsController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'news';
    /**
     * @var string
     */
    protected static $baseRouteName = 'news-admin';
    /**
     * @var string
     */
    protected static $title = 'Noticia';

    /**
     * @var HelperController
     */
    protected $helpController = null;

    const BASE_VIEW_DIR = 'news';
    const BASE_JS_DIR = 'js/news';
    const BASE_CSS_DIR = 'css';
    const LANG_GROUP = NewsLang::LANG_GROUP;

    const RESPONSE_SOURCE_STATIC_CACHE = 'STATIC_CACHE';
    const RESPONSE_SOURCE_NORMAL_RESULT = 'NORMAL_RESULT';
    const ENABLE_CACHE = true;

    public function __construct()
    {
        parent::__construct();

        self::$title = __(self::LANG_GROUP, self::$title);

        $this->model = (new NewsMapper())->getModel();
        set_title(self::$title);

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(NewsRoutes::staticRoute('globals-vars.css'), 'css');

        NewsCategoryMapper::uncategorizedCategory();
        NewsCategoryMapper::newOpportunitiesCategory();

        add_to_front_configurations('NewsModuleMarkAsReadedEndpoint', self::routeName('actions-mark-as-read', ['newsID' => '{ID}']));

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addForm(Request $request, Response $response)
    {

        set_custom_assets([
            NewsRoutes::staticRoute(self::BASE_JS_DIR . '/add-form.js'),
        ], 'js');

        import_default_rich_editor();

        $title = __(self::LANG_GROUP, 'Nueva noticia');
        $description = '';

        set_title($title);

        $langsOptions = array_to_html_options(HelperController::getLangsForSelect(), Config::get_default_lang());
        $action = self::routeName('actions-add');
        $backLink = self::routeName('list');
        $allCategories = array_to_html_options(array_map('escape_html', array_filter(NewsCategoryMapper::allForSelect(), 'is_scalar')), null);
        $ignoreUserTypes = [
            UsersModel::TYPE_USER_ROOT,
        ];
        $userTypesForSelect = array_filter(UsersModel::typesUserForSelect(), function ($key) use ($ignoreUserTypes) {
            return !in_array($key, $ignoreUserTypes);
        }, \ARRAY_FILTER_USE_KEY);
        $allUsersTypes = array_to_html_options($userTypesForSelect, null, true);

        $data = [];
        $data['action'] = $action;
        $data['langGroup'] = self::LANG_GROUP;
        $data['title'] = $title;
        $data['description'] = $description;
        $data['langsOptions'] = $langsOptions;
        $data['allCategories'] = $allCategories;
        $data['allUsersTypes'] = $allUsersTypes;
        $data['backLink'] = $backLink;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Noticias internas') => [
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

        $selectedLang = $request->getQueryParam('lang', Config::get_default_lang());

        $element = new NewsMapper($id);

        if ($element->id !== null && NewsMapper::existsNotDeletedByID($element->id)) {

            set_custom_assets([
                NewsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
                NewsRoutes::staticRoute(self::BASE_JS_DIR . '/edit-form.js'),
            ], 'js');

            import_default_rich_editor();

            //El título de la noticia, recortado como en publicaciones; lo escapan la cabecera y MetaTags, las migas no.
            $newsTitle = (string) $element->newsTitle;
            $newsTitle = mb_strlen($newsTitle) <= 60 ? $newsTitle : mb_substr($newsTitle, 0, 57) . '...';
            $title = sprintf(__(self::LANG_GROUP, 'Editar: %s'), $newsTitle);
            $description = '';

            set_title($title);

            $action = self::routeName('actions-edit');
            $backLink = self::routeName('list');
            $allCategories = array_to_html_options(array_map('escape_html', array_filter(NewsCategoryMapper::allForSelect(), 'is_scalar')), $element->category instanceof NewsCategoryMapper ? $element->category->id : $element->category);
            $ignoreUserTypes = [
                UsersModel::TYPE_USER_ROOT,
            ];
            $userTypesForSelect = array_filter(UsersModel::typesUserForSelect(), function ($key) use ($ignoreUserTypes) {
                return !in_array($key, $ignoreUserTypes);
            }, \ARRAY_FILTER_USE_KEY);
            $allUsersTypes = array_to_html_options($userTypesForSelect, $element->profilesTarget, true);

            $data = [];
            $data['action'] = $action;
            $data['element'] = $element;
            $data['deleteRoute'] = self::routeName('actions-delete', ['id' => $element->id]);
            $data['allowDelete'] = self::allowedRoute('actions-delete', ['id' => $element->id]);
            $data['langGroup'] = self::LANG_GROUP;
            $data['title'] = $title;
            $data['description'] = $description;
            $data['allCategories'] = $allCategories;
            $data['allUsersTypes'] = $allUsersTypes;
            $data['selectedLang'] = $selectedLang;
            $data['backLink'] = $backLink;
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Noticias internas') => [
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

        $backLink = \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName('');
        $addLink = self::routeName('forms-add');
        $listCategoriesLink = NewsCategoryController::routeName('list');
        $processTableLink = self::routeName('datatables');
        $processTableLink = self::routeName('datatables');

        $title = __(self::LANG_GROUP, 'Noticias internas');
        $description = __(self::LANG_GROUP, 'Los avisos que ven los usuarios del panel, por perfil y con sus fechas.');

        set_title($title);

        $data = [];
        $data['processTableLink'] = $processTableLink;
        $data['langGroup'] = self::LANG_GROUP;
        $data['addLink'] = $addLink;
        $data['hasPermissionsAdd'] = (string) $addLink !== '';
        $data['listCategoriesLink'] = $listCategoriesLink;
        $data['hasPermissionsListCategories'] = (string) $listCategoriesLink !== '';
        $data['title'] = $title;
        $data['description'] = $description;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => $backLink,
            ],
            $title,
        ];

        set_custom_assets([
            NewsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
            NewsRoutes::staticRoute(self::BASE_JS_DIR . '/list.js'),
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
            new Parameter(
                'lang',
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
                'profilesTarget',
                null,
                function ($value) {
                    return is_array($value) && !empty($value);
                },
                false,
                function ($value) {
                    $parse = [];
                    if (is_array($value)) {
                        foreach ($value as $i) {
                            if (Validator::isInteger($i)) {
                                $parse[] = (int) $i;
                            }
                        }
                    }
                    return $parse;
                }
            ),
            new Parameter(
                'category',
                null,
                function ($value) {
                    return Validator::isInteger($value) || $value == NewsCategoryMapper::UNCATEGORIZED_ID;
                },
                false,
                function ($value) {
                    return (int) $value;
                }
            ),
            new Parameter(
                'newsTitle',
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
                false,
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
                'content',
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
                false,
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
                'startDate',
                null,
                function ($value) {
                    return $value === null || Validator::isDate($value, 'd-m-Y h:i A');
                },
                true,
                function ($value) {
                    return $value === null ? $value : \DateTime::createFromFormat('d-m-Y h:i A', $value);
                }
            ),
            new Parameter(
                'endDate',
                null,
                function ($value) {
                    return $value === null || Validator::isDate($value, 'd-m-Y h:i A');
                },
                true,
                function ($value) {
                    return $value === null ? $value : \DateTime::createFromFormat('d-m-Y h:i A', $value);
                }
            ),
            new Parameter(
                'draft',
                false,
                function ($value) {
                    return $value === 'yes' || $value === true;
                },
                true,
                function ($value) {
                    return $value === 'yes' || $value === true;
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Noticia'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La noticia que intenta modificar no existe.');
        $successCreateMessage = __(self::LANG_GROUP, 'Noticia creada.');
        $successEditMessage = __(self::LANG_GROUP, 'Datos guardados.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');
        $categoryNotExistsMessage = __(self::LANG_GROUP, 'No hay existe la categoría.');
        $notAllowedLangMessage = __(self::LANG_GROUP, 'El idioma "%s" no está permitido.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var int $id
             * @var string $lang
             * @var string $baseLang
             * @var int[] $profilesTarget
             * @var int $category
             * @var string $content
             * @var string $newsTitle
             * @var \DateTime|null $startDate
             * @var \DateTime|null $endDate
             * @var bool $draft
             */
            $id = $expectedParameters->getValue('id');
            $lang = $expectedParameters->getValue('lang');
            $baseLang = $expectedParameters->getValue('baseLang');
            $profilesTarget = $expectedParameters->getValue('profilesTarget');
            $category = $expectedParameters->getValue('category');
            $newsTitle = $expectedParameters->getValue('newsTitle');
            $content = $expectedParameters->getValue('content');
            $startDate = $expectedParameters->getValue('startDate');
            $endDate = $expectedParameters->getValue('endDate');
            $draft = $expectedParameters->getValue('draft');

            //LA OPERACIÓN LA DECIDE LA RUTA, que es lo mismo que concede el permiso. Ver T120.
            $isEdit = self::isEditRoute($request);
            if ($isEdit !== ($id !== -1)) {
                return self::rejectOperationMismatch($request, $response, $isEdit, $id);
            }
            //Lo no vivo da 404 antes de validar nada más, como borrar (H809): editarlo no escribe.
            if ($isEdit && !NewsMapper::existsNotDeletedByID($id)) {
                return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
            }

            try {

                $allowedLangs = Config::get_allowed_langs();

                if (!NewsCategoryMapper::existsByID($category)) {
                    throw new SafeException($categoryNotExistsMessage);
                }

                if ($isEdit) {
                    if (!in_array($lang, $allowedLangs)) {
                        throw new SafeException(vsprintf($notAllowedLangMessage, [$lang]));
                    }
                } else {
                    $lang = get_config('default_lang');
                }

                if (!$isEdit) {
                    //Nuevo

                    //En creación $lang es el idioma base
                    $lang = $baseLang ?? $lang;
                    $mapper = new NewsMapper();

                    $mapper->setLangData($lang, 'profilesTarget', $profilesTarget);
                    $mapper->setLangData($lang, 'category', $category);
                    $mapper->addDataManyLangs('newsTitle', $newsTitle, array_keys($newsTitle));
                    $mapper->addDataManyLangs('content', $content, array_keys($newsTitle));
                    $mapper->setLangData($lang, 'startDate', $startDate);
                    $mapper->setLangData($lang, 'endDate', $endDate);
                    $mapper->draft = $draft ? 1 : 0;
                    $mapper->setLangData($lang, 'folder', str_replace('.', '', uniqid()));

                    $saved = $mapper->save();
                    $resultOperation->setSuccessOnSingleOperation($saved);

                    if ($saved) {

                        $resultOperation
                            ->setMessage($successCreateMessage)
                            ->setValue('redirect', true)
                            ->setValue('redirect_to', self::routeName('list'));

                    } else {
                        $resultOperation->setMessage($unknowErrorMessage);
                    }

                } else {
                    //Existente

                    $mapper = new NewsMapper((int) $id);
                    //Lo eliminado no se guarda: guardarlo lo devolvería a la interfaz (P380).
                    $exists = $mapper->id !== null && NewsMapper::existsNotDeletedByID($mapper->id);

                    if ($exists) {

                        $mapper->setLangData($lang, 'profilesTarget', $profilesTarget);
                        $mapper->setLangData($lang, 'category', $category);
                        $mapper->addDataManyLangs('newsTitle', $newsTitle, array_keys($newsTitle));
                        $mapper->addDataManyLangs('content', $content, array_keys($newsTitle));
                        $mapper->setLangData($lang, 'startDate', $startDate);
                        $mapper->setLangData($lang, 'endDate', $endDate);
                        $mapper->draft = $draft ? 1 : 0;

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
                        //Eliminada tras la comprobación de arriba: el mismo 404.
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

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Eliminar noticia'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);
        $resultOperation->setValue('received', $inputData);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La noticia que intenta eliminar no existe.');
        $successMessage = __(self::LANG_GROUP, 'Noticia eliminada.');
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

                $exists = NewsMapper::existsNotDeletedByID($id);

                if ($exists) {
                    //La guarda pudo ver el id aún sin crear: lo creado entre medias no se borra sin su permiso.
                    if (!self::allowedRoute('actions-delete', ['id' => $id])) {
                        return throw403($request);
                    }

                    //Dirección de redirección en caso de creación
                    $redirectURLOn = self::routeName('list');

                    $table = NewsMapper::TABLE;
                    $inactive = NewsMapper::INACTIVE;

                    $transactionSQLDeleteQueries = [
                        [
                            'query' => "UPDATE {$table} SET {$table}.status = {$inactive} WHERE id = :ID",
                            'aliasConfig' => [
                                ':ID' => $id,
                            ],
                        ],
                    ];

                    $pdo = NewsMapper::model()::getDb(Config::app_db('default')['db']);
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
                    return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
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
     * @param array $args
     * @return Response
     */
    public function markAsRead(Request $request, Response $response, array $args)
    {

        //──── Entrada ───────────────────────────────────────────────────────────────────────────

        //Definición de validaciones y procesamiento
        $expectedParameters = new Parameters([
            new Parameter(
                'newsID',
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

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Marcar como leída'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);
        $resultOperation->setValue('received', $inputData);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La noticia que intenta marcar como leída no existe.');
        $successMessage = __(self::LANG_GROUP, 'Noticia marcada como leída.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario

            /**
             * @var int $newsID
             * @var int $userID
             */
            $currentUser = getLoggedFrameworkUserOrFail();
            $newsID = $expectedParameters->getValue('newsID');
            $userID = $currentUser->id;

            try {

                $exists = NewsMapper::existsNotDeletedByID($newsID);

                if ($exists) {

                    try {
                        NewsReadedMapper::addRecord($userID, $newsID);
                    } catch (\PDOException) {}

                    $resultOperation->setSuccessOnSingleOperation(true);

                    $resultOperation
                        ->setMessage($successMessage);

                } else {
                    $resultOperation->setMessage($notExistsMessage);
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
                'category',
                null,
                function ($value) {
                    return Validator::isInteger($value) || $value == NewsCategoryMapper::UNCATEGORIZED_ID;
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
                'newsTitle',
                null,
                function ($value) {
                    return is_scalar($value) && mb_strlen((string) $value) > 0;
                },
                true,
                function ($value) {
                    return (string) $value;
                }
            ),
            new Parameter(
                'ignoreSlugs',
                [],
                function ($value) {
                    $valid = is_array($value);
                    if ($valid) {
                        foreach ($value as $slug) {
                            $valid = $valid && is_scalar($slug) && mb_strlen((string) $slug) > 0;
                        }
                    }
                    return $valid;
                },
                true,
                function ($value) {
                    $result = [];
                    $value = is_array($value) ? $value : [$value];
                    foreach ($value as $key => $slug) {
                        if (is_scalar($slug) && mb_strlen((string) $slug) > 0) {
                            $result[$key] = (string) $slug;
                        }
                    }
                    return $result;
                }
            ),
        ]);

        $expectedParameters->setInputValues($request->getQueryParams());
        $expectedParameters->validate();

        /**
         * @var int $page
         * @var int $perPage
         * @var int $category
         * @var int $status
         * @var string $newsTitle
         * @var string[] $ignoreSlugs
         */
        $page = $expectedParameters->getValue('page');
        $perPage = $expectedParameters->getValue('per_page');
        $category = $expectedParameters->getValue('category');
        $status = $expectedParameters->getValue('status');
        $newsTitle = $expectedParameters->getValue('newsTitle');
        $ignoreSlugs = $expectedParameters->getValue('ignoreSlugs');

        $ignoreStatus = $status === 'ANY';
        $status = $status === 'ANY' ? null : $status;

        $sourceData = self::RESPONSE_SOURCE_NORMAL_RESULT;
        $result = self::_all($page, $perPage, $category, $status, $newsTitle, $ignoreStatus, false, $ignoreSlugs);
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

        $whereString = null;
        $and = 'AND';
        $table = NewsMapper::TABLE;
        $inactive = NewsMapper::INACTIVE;

        $where = [
            "{$table}.status != {$inactive}",
        ];

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
        }

        //SIN having_string: no había ningún criterio, y el buscador ya va por marcador solo (T3 de #045).
        $selectFields = NewsMapper::fieldsToSelect();

        //Por POSICIÓN, como las columnas de la vista. La del título busca también por número y por categoría, que ya no
        //tienen columna propia (P123: el número sigue buscándose).
        $columnsOrder = [
            ['newsTitle', "{$table}.id", 'categoryName'],
            'activeText',
            'startDateFormat',
            'endDateFormat',
        ];

        $customOrder = [
            "{$table}.id" => 'DESC',
            'createdAt' => 'DESC',
            'updatedAt' => 'DESC',
            'newsTitle' => 'ASC',
            'categoryName' => 'ASC',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([

            'where_string' => $whereString,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'custom_order' => $customOrder,
            'mapper' => new NewsMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {

                $mapper = NewsMapper::objectToMapper($e);
                //Null solo si al SELECT le faltara una columna: la fila se salta (un [] metería una fila vacía).
                if ($mapper === null) {
                    return null;
                }

                $hasEdit = self::allowedRoute('forms-edit', ['id' => $e->id]);
                $hasDelete = self::allowedRoute('actions-delete', ['id' => $e->id]);
                $editLink = $hasEdit ? self::routeName('forms-edit', ['id' => $e->id]) : '';

                $menu = [];
                if ($hasDelete) {
                    $deleteLink = self::routeName('actions-delete', ['id' => $mapper->id]);
                    //Los atributos que espera delete-config.js, que sigue siendo quien borra.
                    $menu[] = RowActions::delete(__(self::LANG_GROUP, 'Eliminar'), $deleteLink, __(self::LANG_GROUP, '¿Seguro de eliminar el elemento?'), [
                        'delete-news-button' => '',
                        'data-route' => $deleteLink,
                    ]);
                }
                $direct = $hasEdit ? RowActions::action(__(self::LANG_GROUP, 'Editar'), $editLink, 'edit') : null;

                $tagColor = $e->draft == 0 ? NewsMapper::STATUSES_COLORS[$e->activeStatus] : NewsMapper::STATUSES_COLORS[NewsMapper::PSEUDO_STATUS_DRAFT];
                $tagText = $e->draft == 0 ? $e->activeText : __(self::LANG_GROUP, 'Borrador');
                $newsTitle = mb_strlen($e->newsTitle) <= 54 ? $e->newsTitle : mb_substr($e->newsTitle, 0, 51) . '...';
                $titleHTML = $hasEdit ? '<a href="' . escape_html($editLink) . '">' . escape_html($newsTitle) . '</a>' : escape_html($newsTitle);

                $columns = [];
                $columns[] = $titleHTML . '<br><span class="ui small grey text">' . escape_html($e->categoryName) . '</span>';
                $columns[] = StatusLabel::html($tagText, $tagColor);
                $columns[] = $e->startDateFormat;
                $columns[] = $e->endDateFormat;
                $columns[] = RowActions::cell($direct, $menu);
                return $columns;
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * @param int $page =1
     * @param int $perPage =10
     * @param int $category =null
     * @param int $status =NewsMapper::ACTIVE
     * @param string $newsTitle =null
     * @param bool $ignoreStatus =false
     * @param bool $ignoreDateLimit =false
     * @param string[] $ignoreSlugs =[]
     * @return PaginationResult
     */
    public static function _all(
        ?int $page = null,
        ?int $perPage = null,
        ?int $category = null,
        ?int $status = null,
        ?string $newsTitle = null,
        bool $ignoreStatus = false,
        bool $ignoreDateLimit = false,
        array $ignoreSlugs = []
    ) {
        $page ??= 1;
        $perPage ??= 10;
        $status ??= NewsMapper::ACTIVE;

        $table = NewsMapper::TABLE;
        $tableNewsReaded = NewsReadedMapper::TABLE;
        $fields = NewsMapper::fieldsToSelect();

        $whereString = null;
        $where = [];
        $havingString = null;
        $having = [];
        $and = 'AND';

        $currentUser = getLoggedFrameworkUser();
        $currentTypeUser = $currentUser !== null ? $currentUser->type : -1;

        if (!in_array($currentTypeUser, NewsMapper::CAN_VIEW_TARGET_ALL)) {
            $beforeOperator = !empty($where) ? $and : '';
            $critery = "JSON_CONTAINS({$table}.profilesTarget, {$currentTypeUser}, '$')";
            $where[] = "{$beforeOperator} ({$critery})";
        }

        if ($category !== null) {

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.category = {$category}";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        //Lo eliminado no sale con ningún estado pedido, tampoco ANY ni 0 (P380).
        $inactive = NewsMapper::INACTIVE;
        $beforeOperator = !empty($where) ? $and : '';
        $where[] = "{$beforeOperator} ({$table}.status != {$inactive})";

        if (!$ignoreStatus) {

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.status = {$status}";
            $where[] = "{$beforeOperator} ({$critery})";

            $beforeOperator = !empty($having) ? $and : '';
            $critery = "draft = 0";
            $having[] = "{$beforeOperator} ({$critery})";

        }

        $boundValues = [];
        if (!empty($ignoreSlugs)) {

            $beforeOperator = !empty($where) ? $and : '';
            //Valor de la petición: va por marcador.
            $placeholders = [];
            foreach (array_values($ignoreSlugs) as $index => $slug) {
                $placeholders[] = ":ignoreSlug{$index}";
                $boundValues[":ignoreSlug{$index}"] = $slug;
            }
            $critery = "{$table}.preferSlug NOT IN (" . implode(', ', $placeholders) . ")";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        if ($newsTitle !== null) {

            $beforeOperator = !empty($where) ? $and : '';
            $newsTitleField = NewsMapper::fieldCurrentLangForSQL('newsTitle');
            //Valor de la petición: va por marcador.
            $critery = "UPPER({$newsTitleField}) LIKE UPPER(:newsTitle)";
            $boundValues[':newsTitle'] = "%{$newsTitle}%";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        $now = \DateTime::createFromFormat('Y-m-d H:i:s', date('Y-m-d H:i:00'));
        $now = $now->getTimestamp();
        $unixNowDate = "FROM_UNIXTIME({$now})";
        $startDateSQL = "{$table}.startDate";
        $endDateSQL = "{$table}.endDate";

        if (!$ignoreDateLimit) {

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$startDateSQL} <= {$unixNowDate} OR {$table}.startDate IS NULL";
            $where[] = "{$beforeOperator} ({$critery})";

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$endDateSQL} > {$unixNowDate} OR {$table}.endDate IS NULL";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        //Ocultar leídas
        $currentUser = getLoggedFrameworkUser();
        $userID = $currentUser !== null ? $currentUser->id : null;
        if ($userID !== null) {
            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.id NOT IN (SELECT news FROM {$tableNewsReaded} WHERE {$tableNewsReaded}.readerUser = {$userID} AND {$tableNewsReaded}.news = {$table}.id)";
            $where[] = "{$beforeOperator} ({$critery})";
        }

        //Verificar idiomas
        $showAlways = false; //Define si se muestra siempre aunque no tenga traducción
        $currentLang = Config::get_lang();

        if (!$showAlways) {
            $beforeOperator = !empty($where) ? $and : '';
            $critery = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}')) IS NOT NULL || JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.baseLang')) = '{$currentLang}'";
            $where[] = "{$beforeOperator} ({$critery})";
        }

        if (!empty($where)) {
            $whereString = implode(' ', $where);
        }

        if (!empty($having)) {
            $havingString = implode(' ', $having);
        }

        $fields = implode(', ', $fields);
        $sqlSelect = "SELECT {$fields} FROM {$table}";

        if ($whereString !== null) {
            $sqlSelect .= " WHERE {$whereString}";
        }
        if ($havingString !== null) {
            $sqlSelect .= " HAVING {$havingString}";
        }

        $sqlSelect .= " ORDER BY " . implode(', ', NewsMapper::ORDER_BY_PREFERENCE);
        $sqlCount = "SELECT COUNT(mainQuery.id) AS total " . "FROM ({$sqlSelect}) AS mainQuery";

        $pageQuery = new PageQuery($sqlSelect, $sqlCount, $page, $perPage, 'total', $boundValues);

        $controller = new NewsController;
        $parser = function ($element) use ($controller) {
            $element = NewsMapper::objectToMapper($element);
            if ($element === null) {
                return '';
            }
            $element = mb_convert_encoding($controller->render('public/util/item', [
                'element' => $element,
                'langGroup' => self::LANG_GROUP,
            ], false, false), 'UTF-8');
            return $element;
        };
        $each = function ($element) {
            $mapper = NewsMapper::objectToMapper($element);
            if ($mapper === null) {
                return $element;
            }
            $category = new NewsCategoryMapper($mapper->category);
            $element->profilesTarget = $mapper->profilesTarget;
            $element->createdBy = $mapper->createdBy;
            $element->modifiedBy = $mapper->modifiedBy;
            $element->category = [
                'id' => $category->id,
                'name' => $category->name,
                'iconImage' => $category->iconImage,
                'color' => $category->color,
            ];

            unset($element->meta);
            foreach ($element as $key => $value) {
                if (is_string($value)) {
                    $element->$key = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
                }
            }
            return $element;
        };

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
                    $id = $id === null ? null : (Validator::isInteger($id) ? (int) $id : -1);
                    $news = NewsMapper::getBy($id, 'id');
                    //Lo inexistente y lo eliminado no se deciden aquí: el método responde 404 (P380, H489).
                    $news = $news !== null && (int) $news->status !== NewsMapper::INACTIVE ? $news : null;

                    if ($news !== null) {

                        $createdByID = (int) $news->createdBy;
                        $allow = $createdByID == $currentUserID;

                        if (in_array($currentUserType, NewsMapper::CAN_DELETE_ALL)) {
                            $allow = true;
                        }

                    }

                }

            }

        }

        return $allow;
    }

    public static function pathFrontNewsAdapter()
    {
        return NewsRoutes::staticRoute('js/NewsAdapter.js');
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
        $queries = $allRoles;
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
            UsersModel::TYPE_USER_COMUNICACIONES,
            UsersModel::TYPE_USER_INSTITUCIONAL,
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
                $queries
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
            new Route( //Acción de marcar como leída
                "{$startRoute}/action/mark-as-read/{newsID}[/]",
                $classname . ':markAsRead',
                self::$baseRouteName . '-actions-mark-as-read',
                'POST',
                true,
                null,
                $queries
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
