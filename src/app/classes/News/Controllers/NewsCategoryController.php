<?php

/**
 * NewsCategoryController.php
 */

namespace News\Controllers;

use News\Exceptions\DuplicateException;
use News\Exceptions\SafeException;
use News\Mappers\NewsCategoryMapper;
use News\Mappers\NewsMapper;
use News\NewsLang;
use News\NewsRoutes;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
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
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * NewsCategoryController.
 *
 * @package     News\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2022
 */
class NewsCategoryController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'news/categories';
    /**
     * @var string
     */
    protected static $baseRouteName = 'news-category-admin';
    /**
     * @var string
     */
    protected static $title = 'Categoría de noticia';

    /**
     * @var HelperController
     */
    protected $helpController = null;
    /**
     * @var string
     */
    protected $uploadDir = '';

    /**
     * @var string
     */
    protected $uploadDirURL = '';

    const BASE_VIEW_DIR = 'categories';
    const BASE_CSS_DIR = 'css';
    const BASE_JS_DIR = 'js/categories';
    const UPLOAD_DIR = 'news-categories';
    const LANG_GROUP = NewsLang::LANG_GROUP;

    public function __construct()
    {
        parent::__construct();

        self::$title = __(self::LANG_GROUP, self::$title);

        $this->model = (new NewsCategoryMapper())->getModel();
        set_title(self::$title);

        $baseURL = base_url();
        $pcsUploadDir = get_config('upload_dir');
        $pcsUploadDirURL = get_config('upload_dir_url');

        $this->uploadDir = append_to_path_system($pcsUploadDir, self::UPLOAD_DIR);
        $this->uploadDirURL = str_replace($baseURL, '', append_to_url($pcsUploadDirURL, self::UPLOAD_DIR));

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());
        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(NewsRoutes::staticRoute('globals-vars.css'), 'css');

        NewsCategoryMapper::uncategorizedCategory();

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addForm(Request $request, Response $response)
    {

        set_custom_assets([
            NewsRoutes::staticRoute(self::BASE_JS_DIR . '/utils.js'),
            NewsRoutes::staticRoute(self::BASE_JS_DIR . '/add-form.js'),
        ], 'js');

        import_default_rich_editor();

        $title = __(self::LANG_GROUP, 'Nueva categoría');

        set_title($title);

        $action = self::routeName('actions-add');
        $backLink = self::routeName('list');

        $data = [];
        $data['action'] = $action;
        $data['langGroup'] = self::LANG_GROUP;
        $data['title'] = $title;
        $data['backLink'] = $backLink;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Noticias internas') => [
                'url' => NewsController::routeName('list'),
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
        $id = Validator::isInteger($id) || $id == NewsCategoryMapper::UNCATEGORIZED_ID ? (int) $id : null;

        $selectedLang = $request->getQueryParam('lang', Config::get_default_lang());

        $element = new NewsCategoryMapper($id);

        if ($element->id !== null && NewsCategoryMapper::existsByID($element->id)) {

            set_custom_assets([
                NewsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
                NewsRoutes::staticRoute(self::BASE_JS_DIR . '/utils.js'),
                NewsRoutes::staticRoute(self::BASE_JS_DIR . '/edit-form.js'),
            ], 'js');

            import_default_rich_editor();

            //El nombre de la categoría, recortado como en publicaciones; lo escapan la cabecera y MetaTags, las migas no.
            $categoryName = (string) $element->getLangData($selectedLang, 'name', true, '');
            $categoryName = mb_strlen($categoryName) <= 60 ? $categoryName : mb_substr($categoryName, 0, 57) . '...';
            $title = sprintf(__(self::LANG_GROUP, 'Editar: %s'), $categoryName);

            set_title($title);

            $action = self::routeName('actions-edit');
            $backLink = self::routeName('list');
            $allowedLangs = Config::get_allowed_langs();
            $manyLangs = count($allowedLangs) > 1;
            $allowedLangsOptions = array_to_html_options(self::allowedLangsForSelect(), $selectedLang);

            $data = [];
            $data['action'] = $action;
            $data['element'] = $element;
            $data['deleteRoute'] = self::routeName('actions-delete', ['id' => $element->id]);
            $data['allowDelete'] = self::allowedRoute('actions-delete', ['id' => $element->id]);
            $data['langGroup'] = self::LANG_GROUP;
            $data['title'] = $title;
            $data['backLink'] = $backLink;
            $data['manyLangs'] = $manyLangs;
            $data['allowedLangsOptions'] = $allowedLangsOptions;
            $data['selectedLang'] = $selectedLang;
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Noticias internas') => [
                    'url' => NewsController::routeName('list'),
                ],
                __(self::LANG_GROUP, 'Categorías') => [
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

        $title = __(self::LANG_GROUP, 'Categorías de noticias');

        set_title($title);

        $data = [];
        $data['processTableLink'] = $processTableLink;
        $data['langGroup'] = self::LANG_GROUP;
        $data['addLink'] = $addLink;
        $data['hasPermissionsAdd'] = (string) $addLink !== '';
        $data['title'] = $title;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Noticias internas') => [
                'url' => NewsController::routeName('list'),
            ],
            __(self::LANG_GROUP, 'Categorías'),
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
                'name',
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
                'color',
                null,
                function ($value) {
                    //Se pinta dentro de un style: solo un color de forma cerrada, lo demás inyectaría CSS.
                    return is_string($value) && Validator::isColor(clean_string($value));
                },
                false,
                function ($value) {
                    return clean_string($value);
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
             * @var string $name
             * @var string $color
             */
            $id = $expectedParameters->getValue('id');
            $lang = $expectedParameters->getValue('lang');
            $baseLang = $expectedParameters->getValue('baseLang');
            $name = $expectedParameters->getValue('name');
            $color = $expectedParameters->getValue('color');

            //LA OPERACIÓN LA DECIDE LA RUTA, que es lo mismo que concede el permiso. Ver T120.
            $isEdit = self::isEditRoute($request);
            if ($isEdit !== ($id !== -1)) {
                return self::rejectOperationMismatch($request, $response, $isEdit, $id);
            }
            //Lo inexistente da 404 antes de subir nada, como borrar (H809): editarlo no escribe.
            if ($isEdit && !NewsCategoryMapper::existsByID($id)) {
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

                //Nada se mueve, se sustituye ni se guarda hasta que lo que llega pase su validación.
                /** @var FormUploadHandler $uploads */
                $uploads = FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE)->deferred();
                $iconTypes = [FileValidator::TYPE_ALL_IMAGES];
                try {
                    //RETORNO-IGNORADO: el icono es opcional; aquí solo importa que, si llega, valga.
                    $uploads->check('iconImage', $iconTypes);
                } catch (FormUploadRejectedException $e) {
                    /** @var FormUploadRejectedException $e */
                    $message = $e->getMessage();
                    if (str_contains($message, __(FileValidator::LANG_GROUP, 'Tipo de archivo inválido.'))) {
                        $extensions = array_map(fn (string $extension): string => ".{$extension}", FileValidator::extensionsFor(FileValidator::TYPE_ALL_IMAGES));
                        $message = trim($message) . ' ' . sprintf(__(self::LANG_GROUP, 'El icono admite estas imágenes: %s.'), implode(', ', $extensions));
                    }
                    throw new SafeException($message);
                }

                if (!$isEdit) {
                    //Nuevo

                    //En creación $lang es el idioma base
                    $lang = $baseLang ?? $lang;
                    $mapper = new NewsCategoryMapper();

                    $mapper->setLangData($lang, 'name', $name);
                    $mapper->setLangData($lang, 'color', $color);

                    $saved = $uploads->store($mapper->getModel()->getDatabase(), function () use ($mapper, $uploads, $iconTypes): bool {
                        /** @var FormUploadHandler $uploads */
                        /** @var NewsCategoryMapper $mapper */
                        $iconImage = $uploads->upload('iconImage', uniqid(), null, $iconTypes, false, bin2hex(random_bytes(8)));
                        $mapper->iconImage = $iconImage !== '' ? $iconImage : null;
                        return $mapper->save();
                    });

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

                    $mapper = new NewsCategoryMapper((int) $id);
                    $exists = !is_null($mapper->id);

                    if ($exists) {

                        $replacedIcon = null;
                        $stillExists = false;
                        $updated = $uploads->store($mapper->getModel()->getDatabase(), function (\PDO $connection) use ($id, $lang, $name, $color, $uploads, $iconTypes, &$replacedIcon, &$stillExists): bool {
                            /** @var FormUploadHandler $uploads */
                            $lock = $connection->prepare('SELECT id FROM `' . NewsCategoryMapper::TABLE . '` WHERE id = :id FOR UPDATE');
                            $stillExists = $lock->execute([':id' => $id]) && $lock->fetchColumn() !== false;
                            if (!$stillExists) {
                                return false;
                            }
                            //Se relee ya bloqueada: el icono que se sustituye es el que la fila tiene ahora, no el de antes de esperar.
                            $mapper = new NewsCategoryMapper((int) $id);
                            $mapper->setLangData($lang, 'name', $name);
                            $mapper->setLangData($lang, 'color', $color);
                            $iconImage = $uploads->upload('iconImage', uniqid(), null, $iconTypes, false, bin2hex(random_bytes(8)));
                            if ($iconImage !== '') {
                                $replacedIcon = $mapper->iconImage;
                                $mapper->iconImage = $iconImage;
                            }
                            return $mapper->update();
                        });

                        if (!$updated && !$stillExists) {
                            return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
                        }
                        //Tras confirmar: otra categoría puede usar el mismo, y entonces se queda.
                        if ($updated && is_string($replacedIcon)) {
                            $this->removeCategoryIcon($replacedIcon);
                        }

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
                        //Borrada tras la comprobación de arriba: el mismo 404.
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
                    if ($value == NewsCategoryMapper::UNCATEGORIZED_ID || $value == (string) NewsCategoryMapper::UNCATEGORIZED_ID) {
                        $value = NewsCategoryMapper::UNCATEGORIZED_ID;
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

                $exists = NewsCategoryMapper::existsByID($id);

                if ($exists) {

                    //Dirección de redirección en caso de creación
                    $redirectURLOn = self::routeName('list');

                    $tableNews = NewsMapper::TABLE;
                    $table = NewsCategoryMapper::TABLE;

                    $uncategorizedMapper = NewsCategoryMapper::uncategorizedCategory();
                    $isUncategorized = $uncategorizedMapper->id == $id;

                    if ($isUncategorized) {
                        throw new SafeException($notAllowedDelete);
                    }

                    $transactionSQLDeleteQueries = [
                        [
                            'query' => "UPDATE {$tableNews} SET {$tableNews}.category = {$uncategorizedMapper->id} WHERE category = :ID",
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

                    $iconImage = (string) (new NewsCategoryMapper($id))->iconImage;
                    $pdo = NewsCategoryMapper::model()->getDatabase();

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

                        $this->removeCategoryIcon($iconImage);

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
                    //Lo inexistente responde 404, como su formulario de edición (H809).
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
     * Borra el icono de una categoría ya borrada, si es suyo: dentro de la carpeta de iconos del módulo (no un enlace), no
     * el de por omisión y que ninguna otra categoría use. Un fallo se anota y no cambia la respuesta: la fila ya no está.
     *
     * @param string $iconImage La ruta guardada, relativa a basepath()
     * @return void
     */
    protected function removeCategoryIcon(string $iconImage): void
    {
        if (trim($iconImage) === '' || $iconImage === NewsCategoryMapper::DEFAULT_ICON) {
            return;
        }
        try {
            [$file] = \PiecesPHP\Core\Statics\ProtectedUploads::resolve(basepath($iconImage));
            $iconsDirectory = realpath($this->uploadDir);
            $realFile = $file !== null && !is_link($file) ? realpath($file) : false;
            if ($iconsDirectory === false || $realFile === false || !str_starts_with($realFile, $iconsDirectory . \DIRECTORY_SEPARATOR)) {
                return;
            }
            $model = NewsCategoryMapper::model();
            //RETORNO-IGNORADO: la conexión va en ERRMODE_EXCEPTION; lo que cuenta es result(), que se lee abajo.
            $model->select()->where(new \PiecesPHP\Core\Database\ORM\Statements\WhereSegment([
                \PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem::isEqual('iconImage', $iconImage),
            ]))->execute();
            if (!empty($model->result())) {
                return;
            }
            if (!unlink($realFile)) {
                throw new \RuntimeException("No se pudo borrar el icono de la categoría: {$iconImage}");
            }
            //Cada icono nace en su propia carpeta (uniqid): se va con él si queda vacía, como al cambiarlo en la edición.
            $iconDirectory = dirname($realFile);
            $remaining = scandir($iconDirectory);
            if ($iconDirectory !== $iconsDirectory && is_array($remaining) && count($remaining) === 2 && !rmdir($iconDirectory)) {
                throw new \RuntimeException("No se pudo borrar la carpeta del icono de la categoría: {$iconImage}");
            }
        } catch (\Throwable $e) {
            log_exception($e);
        }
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
        $response = $response->withJson($result);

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
        $table = NewsCategoryMapper::TABLE;

        $where = [
        ];

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
        }

        //SIN having_string: no había ningún criterio, y el buscador ya va por marcador solo (T3 de #045).
        $selectFields = NewsCategoryMapper::fieldsToSelect();

        //Por POSICIÓN, como las columnas de la vista; el nombre busca también por número.
        $columnsOrder = [
            ['name', "{$table}.id"],
            'color',
        ];

        $customOrder = [
            "{$table}.id" => 'DESC',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([

            'where_string' => $whereString,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'custom_order' => $customOrder,
            'mapper' => new NewsCategoryMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {

                $mapper = NewsCategoryMapper::objectToMapper($e);
                //Null solo si al SELECT le faltara una columna: la fila se salta (un [] metería una fila vacía).
                if ($mapper === null) {
                    return null;
                }

                $hasEdit = self::allowedRoute('forms-edit', ['id' => $e->id]);
                $hasDelete = self::allowedRoute('actions-delete', ['id' => $e->id]);

                $direct = $hasEdit ? RowActions::action(__(self::LANG_GROUP, 'Editar'), self::routeName('forms-edit', ['id' => $e->id]), 'edit') : null;
                $menu = [];
                if ($hasDelete) {
                    $deleteLink = self::routeName('actions-delete', ['id' => $mapper->id]);
                    //Los atributos que espera delete-config.js, que sigue siendo quien borra.
                    $menu[] = RowActions::delete(__(self::LANG_GROUP, 'Eliminar'), $deleteLink, __(self::LANG_GROUP, '¿Seguro de eliminar el elemento?'), [
                        'delete-news-category-button' => '',
                        'data-route' => $deleteLink,
                    ]);
                }

                $columns = [];
                //Una fila vieja puede traer algo que no es un color: dentro de un style se pinta el de defecto.
                $color = Validator::isColor($e->color) ? $e->color : NewsCategoryMapper::DEFAULT_COLOR;
                $sampleColor = "<span style='display:inline-block; width: 40px; height: 40px; background-color: " . escape_html($color) . ";'></span>";
                $iconImage = "<div style='text-align:center;'><img style='max-width: 100%; width: 90px' src='" . escape_html($e->iconImage) . "'/></div>";

                $columns[] = escape_html($e->name);
                $columns[] = $sampleColor;
                $columns[] = $iconImage;
                $columns[] = RowActions::cell($direct, $menu);
                return $columns;
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * @param int $page
     * @param int $perPage
     * @param bool $absolutePathUrl
     * @return PaginationResult
     */
    public static function _all(int $page = 1, int $perPage = 10, bool $absolutePathUrl = false)
    {

        $page ??= 1;
        $perPage ??= 10;

        $table = NewsCategoryMapper::TABLE;
        $fields = NewsCategoryMapper::fieldsToSelect();

        $whereString = null;
        $where = [];
        $and = 'AND';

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

        $fields = implode(', ', $fields);
        $sqlSelect = "SELECT {$fields} FROM {$table}";
        $sqlCount = "SELECT COUNT({$table}.id) AS total FROM {$table}";

        if ($whereString !== null) {
            $sqlSelect .= " WHERE {$whereString}";
            $sqlCount .= " WHERE {$whereString}";
        }

        $sqlSelect .= " ORDER BY " . implode(', ', NewsCategoryMapper::ORDER_BY_PREFERENCE);

        $pageQuery = new PageQuery($sqlSelect, $sqlCount, $page, $perPage, 'total');

        $parser = function ($element) {
            return $element->id;
        };
        $each = function ($element) use ($absolutePathUrl) {
            $mapper = NewsCategoryMapper::objectToMapper($element);
            if ($mapper === null) {
                return $element;
            }
            $element->iconImage = $absolutePathUrl ? baseurl($mapper->iconImage) : $mapper->iconImage;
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
     * @return array
     */
    public static function allowedLangsForSelect()
    {

        $allowedLangsForSelect = [];

        $allowedLangs = Config::get_allowed_langs(true, Config::get_default_lang());

        foreach ($allowedLangs as $i) {
            $allowedLangsForSelect[$i] = __('lang', $i);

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

            if ($name == 'actions-delete') { //Denegar ruta de eliminación a la categoría genérica de huérfanos

                if (array_key_exists('id', $params)) {

                    $id = $params['id'];
                    $uncategorizedID = NewsCategoryMapper::UNCATEGORIZED_ID;
                    $isUncategorized = is_scalar($id) && ($id === $uncategorizedID || $id === (string) $uncategorizedID);

                    $allow = !$isUncategorized;

                }

            }

        }

        return $allow;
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

        //HOMOLOGADO CON PUBLICACIONES (PO, 2026-09-25). `$queries` y `$list` eran los seis tipos, así que un
        //usuario general gestionaba las categorías sin poder abrir la lista de noticias.
        $modulo = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
            UsersModel::TYPE_USER_INSTITUCIONAL,
        ];

        //Permisos
        $queries = $modulo;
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

        ];

        $group->register($routes);

        return $group;
    }
}
