<?php

/**
 * BuiltInBannerController.php
 */

namespace PiecesPHP\BuiltIn\Banner\Controllers;

use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\BuiltIn\Banner\BuiltInBannerLang;
use PiecesPHP\BuiltIn\Banner\BuiltInBannerRoutes;
use PiecesPHP\BuiltIn\Banner\Exceptions\DuplicateException;
use PiecesPHP\BuiltIn\Banner\Exceptions\SafeException;
use PiecesPHP\BuiltIn\Banner\Mappers\BuiltInBannerMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Forms\FormUploadHandler;
use PiecesPHP\Core\Forms\FormUploadRejectedException;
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
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Slim\Exception\HttpForbiddenException;

/**
 * BuiltInBannerController.
 *
 * @package     PiecesPHP\BuiltIn\Banner\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 */
class BuiltInBannerController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'built-in-banner';
    /**
     * @var string
     */
    protected static $baseRouteName = 'built-in-banner-admin';
    /**
     * @var string
     */
    protected static $title = 'Banner';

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

    const BASE_JS_DIR = 'js';
    const BASE_CSS_DIR = 'css';
    const UPLOAD_DIR = 'built-in-banner';
    const LANG_GROUP = BuiltInBannerLang::LANG_GROUP;

    const RESPONSE_SOURCE_STATIC_CACHE = 'STATIC_CACHE';
    const RESPONSE_SOURCE_NORMAL_RESULT = 'NORMAL_RESULT';
    const ENABLE_CACHE = true;

    public function __construct()
    {
        parent::__construct();

        $this->model = (new BuiltInBannerMapper())->getModel();

        $baseURL = base_url();
        $pcsUploadDir = get_config('upload_dir');
        $pcsUploadDirURL = get_config('upload_dir_url');

        $this->uploadDir = append_to_path_system($pcsUploadDir, self::UPLOAD_DIR);
        $this->uploadDirURL = str_replace($baseURL, '', append_to_url($pcsUploadDirURL, self::UPLOAD_DIR));

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(BuiltInBannerRoutes::staticRoute('globals-vars.css'), 'css');

        $aspectRatioDesktopDefault = 16 / 9;
        $aspectRatioMobileDefault = 4 / 3;
        $outputWidthDesktopDefault = 1920;
        $outputWidthMobileDefault = 800;

        if (get_config('BuiltInBannerConfiguration') === false) {
            set_config('BuiltInBannerConfiguration', [
                'desktop' => [
                    'aspectRatio' => 12 / 5,
                    'outputWidth' => 1920,
                    'referenceW' => 1920,
                    'referenceH' => 800,
                    'sizeRecommendedText' => strReplaceTemplate(__(self::LANG_GROUP, 'Tamaño {%1}'), [
                        '{%1}' => "1920x800",
                    ]),
                ],
                'mobile' => [
                    'aspectRatio' => 4 / 3,
                    'outputWidth' => 800,
                    'referenceW' => 800,
                    'referenceH' => 600,
                    'sizeRecommendedText' => strReplaceTemplate(__(self::LANG_GROUP, 'Tamaño {%1}'), [
                        '{%1}' => "800x600",
                    ]),
                ],
            ]);

        }

        add_to_front_configurations('BuiltInBannerConfiguration', get_config('BuiltInBannerConfiguration'));
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addForm(Request $request, Response $response)
    {

        set_custom_assets([
            BuiltInBannerRoutes::staticRoute(self::BASE_JS_DIR . '/forms.js'),
        ], 'js');

        import_cropper();
        import_default_rich_editor();

        $action = self::routeName('actions-add');
        $backLink = self::routeName('list');

        $title = __(self::LANG_GROUP, 'Agregar banner');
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
            __(self::LANG_GROUP, 'Banners') => [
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

        $element = new BuiltInBannerMapper($id);

        if ($element->id !== null && BuiltInBannerMapper::existsNotDeletedByID($element->id)) {

            set_custom_assets([
                BuiltInBannerRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
                BuiltInBannerRoutes::staticRoute(self::BASE_JS_DIR . '/forms.js'),
            ], 'js');

            import_cropper();
            import_default_rich_editor();

            $action = self::routeName('actions-edit');
            $backLink = self::routeName('list');
            $manyLangs = count($allowedLangs) > 1;
            $allowedLangs = array_to_html_options(self::allowedLangsForSelect($lang, $element->id), $lang);

            $title = __(self::LANG_GROUP, 'Edición de banner');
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
            $data['allowedLangs'] = $allowedLangs;
            $data['manyLangs'] = $manyLangs;
            $data['lang'] = $lang;
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Banners') => [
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
        $processTableLink = self::routeName('datatables');

        $title = __(self::LANG_GROUP, 'Banners');
        $description = __(self::LANG_GROUP, 'Listado de banners');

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
            BuiltInBannerRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
            BuiltInBannerRoutes::staticRoute(self::BASE_JS_DIR . '/list.js'),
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
                'title',
                null,
                function ($value) {
                    return is_string($value) && trim($value) !== '';
                },
                true,
                function ($value) {
                    return clean_string($value);
                }
            ),
            new Parameter(
                'content',
                null,
                function ($value) {
                    return is_string($value) && trim($value) !== '';
                },
                true,
                function ($value) {
                    return clean_string($value);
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
                'orderPosition',
                0,
                function ($value) {
                    return Validator::isInteger($value);
                },
                true,
                function ($value) {
                    return (int) $value;
                }
            ),
            new Parameter(
                'link',
                null,
                function ($value) {
                    return is_string($value);
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : '';
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Banner'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'El banner que intenta modificar no existe.');
        $successCreateMessage = __(self::LANG_GROUP, 'Banner creado.');
        $successEditMessage = __(self::LANG_GROUP, 'Datos guardados.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');
        $notAllowedLangMessage = __(self::LANG_GROUP, 'El idioma "%s" no está permitido.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var int $id
             * @var string $lang
             * @var string|null $title
             * @var string|null $content
             * @var \DateTime|null $startDate
             * @var \DateTime|null $endDate
             * @var string $orderPosition
             * @var string|null $link
             */
            $id = $expectedParameters->getValue('id');
            $lang = $expectedParameters->getValue('lang');
            $title = $expectedParameters->getValue('title');
            $content = $expectedParameters->getValue('content');
            $startDate = $expectedParameters->getValue('startDate');
            $endDate = $expectedParameters->getValue('endDate');
            $orderPosition = $expectedParameters->getValue('orderPosition');
            $link = $expectedParameters->getValue('link');

            //LA OPERACIÓN LA DECIDE LA RUTA, que es lo mismo que concede el permiso. Ver T120.
            $isEdit = self::isEditRoute($request);
            if ($isEdit !== ($id !== -1)) {
                return self::rejectOperationMismatch($request, $response, $isEdit, $id);
            }
            //Lo no vivo da 404 aquí, antes de subir ni guardar (H809); lo eliminado después lo cubre el bloqueo de abajo.
            if ($isEdit && !BuiltInBannerMapper::existsNotDeletedByID((int) $id)) {
                return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
            }

            try {

                $allowedLangs = Config::get_allowed_langs();

                if ($isEdit) {
                    if (!in_array($lang, $allowedLangs)) {
                        throw new SafeException(vsprintf($notAllowedLangMessage, [$lang]));
                    }
                } else {
                    $lang = get_config('default_lang');
                }

                //Nada se mueve, se sustituye ni se guarda hasta que TODO lo que llega pase su validación.
                /** @var FormUploadHandler $uploads */
                $uploads = FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PUBLIC)->deferred();
                $uploadFields = ['desktopImage', 'mobileImage'];
                foreach ($uploadFields as $uploadField) {
                    self::validateUploadOrFail($uploadField, [FileValidator::TYPE_ALL_IMAGES]);
                }

                if (!$isEdit) {
                    //Nuevo

                    $mapper = new BuiltInBannerMapper();

                    $mapper->setLangData($lang, 'title', $title);
                    $mapper->setLangData($lang, 'content', $content);
                    $mapper->setLangData($lang, 'startDate', $startDate);
                    $mapper->setLangData($lang, 'endDate', $endDate);
                    $mapper->setLangData($lang, 'orderPosition', $orderPosition);
                    $mapper->setLangData($lang, 'link', $link);
                    $mapper->setLangData($lang, 'folder', str_replace('.', '', uniqid()));

                    $saved = $uploads->store($mapper->getModel()->getDatabase(), function () use ($mapper, $lang, $uploadFields): bool {
                        /** @var BuiltInBannerMapper $mapper */
                        foreach ($uploadFields as $uploadField) {
                            $mapper->setLangData($lang, $uploadField, self::handlerUpload($uploadField, $mapper->folder));
                        }
                        return $mapper->save();
                    });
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

                    $mapper = new BuiltInBannerMapper((int) $id);
                    //Lo eliminado no se guarda: guardarlo lo devolvería a ACTIVE y a la web pública (P380).
                    $exists = $mapper->id !== null && BuiltInBannerMapper::existsNotDeletedByID($mapper->id);

                    if ($exists) {

                        //Entre comprobar y guardar puede cambiar la fila: se bloquea y se vuelve a mirar, o uno eliminado
                        //entretanto volvería a ACTIVE (P380).
                        $stillExists = false;
                        $connection = $mapper->getModel()->getDatabase();
                        if ($connection === null) {
                            throw new SafeException(__(self::LANG_GROUP, 'No pudo conectarse a la base de datos'));
                        }
                        $updated = $uploads->store($connection, function (\PDO $connection) use ($id, $lang, $title, $content, $startDate, $endDate, $orderPosition, $link, $uploadFields, &$stillExists): bool {
                            $lock = $connection->prepare('SELECT status FROM `' . BuiltInBannerMapper::TABLE . '` WHERE id = :id FOR UPDATE');
                            $currentStatus = $lock->execute([':id' => $id]) ? $lock->fetchColumn() : false;
                            $stillExists = $currentStatus !== false && (int) $currentStatus !== BuiltInBannerMapper::INACTIVE;
                            if (!$stillExists) {
                                return false;
                            }
                            //Se relee ya bloqueada: la imagen que se sustituye es la que la fila tiene ahora, no la de antes de esperar.
                            $mapper = new BuiltInBannerMapper((int) $id);
                            $mapper->setLangData($lang, 'title', $title);
                            $mapper->setLangData($lang, 'content', $content);
                            $mapper->setLangData($lang, 'startDate', $startDate);
                            $mapper->setLangData($lang, 'endDate', $endDate);
                            $mapper->setLangData($lang, 'orderPosition', $orderPosition);
                            $mapper->setLangData($lang, 'link', $link);
                            $mapper->status = BuiltInBannerMapper::ACTIVE;
                            foreach ($uploadFields as $uploadField) {
                                $current = FormUploadHandler::replaceableRoute($mapper, $mapper->getLangData($lang, $uploadField, false, null), $uploadFields);
                                $stored = self::handlerUpload($uploadField, $mapper->folder, $current);
                                if (mb_strlen($stored) > 0) {
                                    $mapper->setLangData($lang, $uploadField, $stored);
                                }
                            }
                            return $mapper->update();
                        });
                        $resultOperation->setSuccessOnSingleOperation($updated);

                        if ($updated) {

                            $resultOperation
                                ->setMessage($successEditMessage)
                                ->setValue('redirect', true)
                                ->setValue('redirect_to', self::routeName('list'));

                        } elseif ($stillExists) {

                            $resultOperation->setMessage($unknowErrorMessage);

                        } else {

                            return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);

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

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Eliminar banner'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);
        $resultOperation->setValue('received', $inputData);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'El banner que intenta eliminar no existe.');
        $successMessage = __(self::LANG_GROUP, 'Banner eliminado.');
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

                $exists = BuiltInBannerMapper::existsNotDeletedByID($id);

                if ($exists) {
                    //La guarda pudo ver el id aún sin crear: lo creado entre medias no se borra sin su permiso.
                    if (!self::allowedRoute('actions-delete', ['id' => $id])) {
                        return throw403($request);
                    }

                    //Dirección de redirección en caso de creación
                    $redirectURLOn = self::routeName('list');

                    $table = BuiltInBannerMapper::TABLE;
                    $inactive = BuiltInBannerMapper::INACTIVE;

                    $transactionSQLDeleteQueries = [
                        [
                            'query' => "UPDATE {$table} SET {$table}.status = {$inactive} WHERE id = :ID",
                            'aliasConfig' => [
                                ':ID' => $id,
                            ],
                        ],
                    ];

                    $pdo = BuiltInBannerMapper::model()::getDb(Config::app_db('default')['db']);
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
                'title',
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
         * @var string $title
         */
        $page = $expectedParameters->getValue('page');
        $perPage = $expectedParameters->getValue('per_page');
        $status = $expectedParameters->getValue('status');
        $title = $expectedParameters->getValue('title');
        $ignoreStatus = $status === 'ANY';
        $status = $status === 'ANY' ? null : $status;
        $currentUser = getLoggedFrameworkUser();
        if (!self::canListAnyStatus($currentUser !== null ? (int) $currentUser->type : null)) {
            //La ruta es pública: el `status` de la petición solo cuenta con sesión y permiso de listado.
            $status = null;
            $ignoreStatus = false;
        }

        $sourceData = self::RESPONSE_SOURCE_NORMAL_RESULT;
        $result = self::_all($page, $perPage, $status, $title, $ignoreStatus);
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
        $table = BuiltInBannerMapper::TABLE;
        $inactive = BuiltInBannerMapper::INACTIVE;

        $where = [
            "{$table}.status != {$inactive}",
        ];

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
        }

        //SIN having_string: no había ningún criterio (el bloque muerto nunca se ejecutaba), y el
        //buscador ya va por marcador solo (T3 de #045).
        $selectFields = BuiltInBannerMapper::fieldsToSelect();

        $columnsOrder = [
            "{$table}.id",
            'title',
            'orderPosition',
            'desktopImage',
            'mobileImage',
        ];

        $customOrder = [
            "{$table}.id" => 'DESC',
            'createdAt' => 'DESC',
            'updatedAt' => 'DESC',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([

            'where_string' => $whereString,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'custom_order' => $customOrder,
            'mapper' => new BuiltInBannerMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {

                $mapper = BuiltInBannerMapper::objectToMapper($e);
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
                        'delete-built-in-banner-button' => '',
                        'data-route' => $deleteLink,
                    ]);
                }
                $direct = $hasEdit ? RowActions::action(__(self::LANG_GROUP, 'Editar'), self::routeName('forms-edit', ['id' => $e->id]), 'edit') : null;
                $buttons = RowActions::cell($direct, $menu);
                $columns = [];

                $title = is_string($e->title) ? (mb_strlen($e->title) <= 54 ? $e->title : mb_substr($e->title, 0, 51) . '...') : 'N/A';
                $startDateFormat = $e->startDateFormat;
                $endDateFormat = $e->endDateFormat;
                $dates = array_filter([
                    $e->startDate !== null ? $startDateFormat : null,
                    $e->endDate !== null ? $endDateFormat : null,
                ], function ($e) {return $e !== null;});
                $dates = !empty($dates) ? implode(' a ', $dates) : 'N/A';

                $columns[] = $e->idPadding;
                $columns[] = escape_html($title);
                $columns[] = $e->orderPosition;
                $columns[] = $e->desktopImage !== null ? "<a class='ui icon basic button' href='#' title='" . escape_html(__(self::LANG_GROUP, 'Ver la imagen de escritorio')) . "' data-image-preview='" . escape_html($e->desktopImage) . "'><i class='desktop icon'></i></a>" : 'N/A';
                $columns[] = $e->mobileImage !== null && mb_strlen($e->mobileImage) > 0 ? "<a class='ui icon basic button' href='#' title='" . escape_html(__(self::LANG_GROUP, 'Ver la imagen de móviles')) . "' data-image-preview='" . escape_html($e->mobileImage) . "'><i class='mobile alternate icon'></i></a>" : 'N/A';
                $columns[] = $dates;
                $columns[] = $buttons;
                return $columns;
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * Si quien consulta puede pedir cualquier estado: el que puede ver el listado de admin.
     *
     * @param int|null $userType Tipo del usuario con sesión, o null sin sesión
     * @return bool
     */
    protected static function canListAnyStatus(?int $userType): bool
    {
        //routeName() SIN USUARIO CONCEDE: por eso se exige la sesión y se pregunta al rol directamente.
        return $userType !== null && Roles::hasPermissions(self::$baseRouteName . '-list', $userType, true);
    }

    /**
     * @param int $page =1
     * @param int $perPage =10
     * @param int $status =BuiltInBannerMapper::ACTIVE
     * @param string $title =null
     * @param bool $ignoreStatus =false
     * @param bool $ignoreDateLimit =false
     * @return PaginationResult
     */
    public static function _all(
        ?int $page = null,
        ?int $perPage = null,
        ?int $status = null,
        ?string $title = null,
        bool $ignoreStatus = false,
        bool $ignoreDateLimit = false
    ) {
        $page ??= 1;
        $perPage ??= 10;
        $status ??= BuiltInBannerMapper::ACTIVE;

        $table = BuiltInBannerMapper::TABLE;
        $fields = BuiltInBannerMapper::fieldsToSelect();

        $whereString = null;
        $where = [];
        $and = 'AND';

        if (!$ignoreStatus) {

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.status = {$status}";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        //Lo eliminado no sale en ningún listado, tampoco con status=0 o ANY (P380).
        $deleted = BuiltInBannerMapper::INACTIVE;
        $beforeOperator = !empty($where) ? $and : '';
        $where[] = "{$beforeOperator} ({$table}.status != {$deleted})";

        $boundValues = [];
        if ($title !== null) {

            $beforeOperator = !empty($where) ? $and : '';
            $titleField = BuiltInBannerMapper::fieldCurrentLangForSQL('title');
            //Lo que no es UTF-8 no casa con nada, sin depender de cómo lo lea el motor.
            $critery = '0 = 1';
            if (mb_check_encoding($title, 'UTF-8')) {
                //Valor de la petición: va por marcador.
                $critery = "UPPER({$titleField}) LIKE UPPER(:title)";
                $boundValues[':title'] = "%{$title}%";
            }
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

        //Verificación de idioma
        $defaultLang = Config::get_default_lang();
        $currentLang = Config::get_lang();

        if ($currentLang != $defaultLang) {
            $beforeOperator = !empty($where) ? $and : '';
            $critery = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}')) IS NOT NULL";
            $where[] = "{$beforeOperator} ({$critery})";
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

        $sqlSelect .= " ORDER BY " . implode(', ', BuiltInBannerMapper::ORDER_BY_PREFERENCE);

        $pageQuery = new PageQuery($sqlSelect, $sqlCount, $page, $perPage, 'total', $boundValues);

        $parser = function ($element) {
            $element = BuiltInBannerMapper::objectToMapper($element);
            $element = BuiltInBannerPublicController::view('public/util/item', [
                'element' => $element,
            ], false, false);
            return $element;
        };
        $each = function ($element) {
            $mapper = BuiltInBannerMapper::objectToMapper($element);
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
        return parent::render(trim($name, '/'), $data, $mode, $format);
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
                    $builtInBanner = BuiltInBannerMapper::getBy($id, 'id');
                    //Lo inexistente y lo eliminado no se deciden aquí: el método responde 404 (P380, H489).
                    $builtInBanner = $builtInBanner !== null && (int) $builtInBanner->status !== BuiltInBannerMapper::INACTIVE ? $builtInBanner : null;

                    if ($builtInBanner !== null) {

                        $createdByID = (int) $builtInBanner->createdBy;
                        $allow = $createdByID == $currentUserID;

                        if (in_array($currentUserType, BuiltInBannerMapper::CAN_DELETE_ALL)) {
                            $allow = true;
                        }

                    }

                }

            }

        }

        return $allow;
    }

    public static function pathFrontBuiltInBannerAdapter()
    {
        return BuiltInBannerRoutes::staticRoute('js/BuiltInBannerAdapter.js');
    }

    /**
     * El nombre de un archivo subido, sin extensión, reducido a letras, números, «_» y «-», y a 100 bytes. Lo elige quien
     * sube y va a una ruta que se pinta en atributos y en el JavaScript de la vista previa. Sin puntos: la extensión la pone
     * moveTo() de la original ya validada, y así no se forma «shell.php.png». Si no queda nada, uno generado.
     *
     * @param string $name
     * @return string
     */
    public static function safeUploadName(string $name): string
    {
        return safe_upload_name($name);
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
            FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PUBLIC)->check($nameOnFiles, $allowedTypes);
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
            return FormUploadHandler::current(self::UPLOAD_DIR, FormUploadHandler::MODE_PUBLIC)
                ->upload($nameOnFiles, $folder, $currentRoute, $allowedTypes ?? [FileValidator::TYPE_ALL_IMAGES], $setNameByInput, $name);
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

        //Permisos
        $list = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
        ];
        $creation = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
        ];
        $edition = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
        ];
        $deletion = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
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
