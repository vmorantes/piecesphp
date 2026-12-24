<?php

/**
 * DocumentsController.php
 */

namespace Documents\Controllers;

use Documents\DocumentsLang;
use Documents\DocumentsRoutes;
use Documents\Exceptions\DuplicateException;
use Documents\Exceptions\SafeException;
use Documents\Mappers\DocumentsMapper;
use Documents\Util\DocumentFileTypes;
use Forms\DocumentTypes\Controllers\DocumentTypesController;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Organizations\Util\OrganizationAdministration;
use PDOException;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItem;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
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
 * DocumentsController.
 *
 * @package     Documents\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2022
 */
class DocumentsController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'documents';
    /**
     * @var string
     */
    protected static $baseRouteName = 'documents-admin';
    /**
     * @var string
     */
    protected static $title = 'Documento';
    /**
     * @var string
     */
    protected static $pluralTitle = 'Documentos';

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

    const BASE_VIEW_DIR = 'documents';
    const BASE_JS_DIR = 'js/documents';
    const BASE_CSS_DIR = 'css/documents';
    const UPLOAD_DIR = 'documents';
    const LANG_GROUP = DocumentsLang::LANG_GROUP;

    /**
     * El icono de Fomantic de cada tipo de archivo, por extensión, para la tarjeta del explorador sin miniatura.
     * Lo que no está aquí lleva FILE_TYPE_ICON_DEFAULT.
     */
    const FILE_TYPE_ICONS = [
        'file pdf outline' => ['pdf'],
        'file image outline' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'],
        'file excel outline' => ['xls', 'xlsx', 'ods', 'csv'],
        'file word outline' => ['doc', 'docx', 'odt'],
        'file alternate outline' => ['txt', 'md', 'rtf'],
    ];
    const FILE_TYPE_ICON_DEFAULT = 'file outline';

    public function __construct()
    {
        parent::__construct();

        self::$title = __(self::LANG_GROUP, self::$title);
        self::$pluralTitle = __(self::LANG_GROUP, self::$pluralTitle);

        $this->model = (new DocumentsMapper())->getModel();
        set_title(self::$pluralTitle);

        $baseURL = base_url();
        $pcsUploadDir = get_config('upload_dir');
        $pcsUploadDirURL = get_config('upload_dir_url');

        $this->uploadDir = append_to_path_system($pcsUploadDir, self::UPLOAD_DIR);
        $this->uploadDirURL = str_replace($baseURL, '', append_to_url($pcsUploadDirURL, self::UPLOAD_DIR));

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(DocumentsRoutes::staticRoute('globals-vars.css'), 'css');
        add_global_asset(DocumentsRoutes::staticRoute(self::BASE_CSS_DIR . '/documents-style.css'), 'css');

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function listView(Request $request, Response $response)
    {

        $processTableLink = self::routeName('datatables');
        $addLink = self::routeName('forms-add');
        $listDocumentsTypesLink = DocumentTypesController::routeName('list');

        $title = __(self::LANG_GROUP, 'Documentos');
        $description = __(self::LANG_GROUP, 'Los archivos que se comparten en el panel, con su tipo.');

        set_title($title);

        $data = [];
        $data['langGroup'] = self::LANG_GROUP;
        $data['processTableLink'] = $processTableLink;
        $data['title'] = $title;
        $data['description'] = $description;
        $data['addLink'] = $addLink;
        $data['hasPermissionsAdd'] = mb_strlen($addLink) > 0;
        $data['listDocumentsTypesLink'] = $listDocumentsTypesLink;
        $data['hasPermissionsListDocumentsTypesLink'] = mb_strlen($listDocumentsTypesLink) > 0;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            $title,
        ];

        set_custom_assets([
            DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
            DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/list.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header');
        self::view('list', $data);
        $this->helpController->render('panel/layout/footer');

        return $response;

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function explorerView(Request $request, Response $response)
    {

        $processTableLink = self::routeName('datatables-explorer');

        $title = __(self::LANG_GROUP, 'Documentos');
        $description = __(self::LANG_GROUP, 'Busque y abra los documentos compartidos en el panel.');

        set_title($title);

        $data = [];
        $data['langGroup'] = self::LANG_GROUP;
        $data['processTableLink'] = $processTableLink;
        $data['title'] = $title;
        $data['description'] = $description;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Documentos') => [
                'url' => self::routeName('list'),
            ],
            __(self::LANG_GROUP, 'Explorar'),
        ];

        set_custom_assets([
            DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/explorer.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header');
        self::view('explorer', $data);
        $this->helpController->render('panel/layout/footer');

        return $response;

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addForm(Request $request, Response $response)
    {

        import_simple_upload_placeholder();
        import_cropper();
        set_custom_assets([
            DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/utils.js'),
            DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
            DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/add-form.js'),
        ], 'js');

        $action = self::routeName('actions-add');
        $backLink = self::routeName('list');
        $documentTypes = array_to_html_options(array_map('escape_html', array_filter(DocumentTypesMapper::allForSelect('', ''), 'is_scalar')), null);
        $title = __(self::LANG_GROUP, 'Nuevo documento');

        set_title($title);

        $data = [];
        $data['action'] = $action;
        $data['langGroup'] = self::LANG_GROUP;
        $data['backLink'] = $backLink;
        $data['title'] = $title;
        $data['documentTypes'] = $documentTypes;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Documentos') => [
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
     * Los tipos activos y, si se da, el actual del documento aunque esté borrado, rotulado como tal: así una edición
     * guarda sin obligar a cambiarle el tipo (H31). La opción vacía ('') es el rótulo del desplegable.
     *
     * @param int|null $currentDocumentType
     * @return array<string,string>
     */
    private static function documentTypesForSelect(?int $currentDocumentType = null): array
    {
        $options = DocumentTypesMapper::allForSelect('', '');
        if ($currentDocumentType !== null && !array_key_exists((string) $currentDocumentType, $options)) {
            $current = new DocumentTypesMapper($currentDocumentType);
            if ($current->id !== null) {
                $options[(string) $current->id] = $current->currentLangData('documentTypeName') . ' ' . __(self::LANG_GROUP, '(eliminado)');
            }
        }
        return $options;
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

        $element = new DocumentsMapper($id);

        if ($element->id !== null && DocumentsMapper::existsNotDeletedByID($element->id)) {

            import_simple_upload_placeholder();
            import_cropper();
            set_custom_assets([
                DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/utils.js'),
                DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
                DocumentsRoutes::staticRoute(self::BASE_JS_DIR . '/edit-form.js'),
            ], 'js');

            $action = self::routeName('actions-edit');
            $backLink = self::routeName('list');
            $currentDocumentType = $element->documentType instanceof DocumentTypesMapper ? $element->documentType->id : $element->documentType;
            $documentTypes = array_to_html_options(array_map('escape_html', array_filter(self::documentTypesForSelect($currentDocumentType), 'is_scalar')), $currentDocumentType);
            $manyLangs = count($allowedLangs) > 1 && !empty($element->getTranslatableProperties());
            $allowedLangs = array_to_html_options(self::allowedLangsForSelect($lang, $element->id), $lang);
            //El nombre del documento, recortado como en publicaciones; lo escapan la cabecera y MetaTags, las migas no.
            $documentName = (string) $element->getLangData($lang, 'documentName');
            $documentName = mb_strlen($documentName) <= 60 ? $documentName : mb_substr($documentName, 0, 57) . '...';
            $title = sprintf(__(self::LANG_GROUP, 'Editar: %s'), $documentName);

            set_title($title);

            $data = [];
            $data['action'] = $action;
            $data['element'] = $element;
            $data['deleteRoute'] = self::routeName('actions-delete', ['id' => $element->id]);
            $data['allowDelete'] = self::allowedRoute('actions-delete', ['id' => $element->id]);
            $data['langGroup'] = self::LANG_GROUP;
            $data['backLink'] = $backLink;
            $data['title'] = $title;
            $data['documentTypes'] = $documentTypes;
            $data['allowedLangs'] = $allowedLangs;
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Documentos') => [
                    'url' => $backLink,
                ],
                $title,
            ];
            $data['manyLangs'] = $manyLangs;
            $data['lang'] = $lang;

            $this->helpController->render('panel/layout/header');
            self::view('forms/edit', $data, true, false);
            $this->helpController->render('panel/layout/footer');

            return $response;

        } else {
            throw new NotFoundException($request, $response);
        }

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
                'documentType',
                null,
                function ($value) {
                    return Validator::isInteger($value);
                },
                false,
                function ($value) {
                    return (int) $value;
                }
            ),
            new Parameter(
                'documentName',
                null,
                function ($value) {
                    return is_string($value) && mb_strlen($value) > 0;
                },
                false,
                function ($value) {
                    return trim(clean_string($value));
                }
            ),
            new Parameter(
                'description',
                '',
                function ($value) {
                    return is_null($value) || (is_string($value) && mb_strlen($value) > 0);
                },
                true,
                function ($value) {
                    return is_string($value) ? trim(clean_string($value)) : '';
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Documento'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'El documento que intenta modificar no existe.');
        $successCreateMessage = __(self::LANG_GROUP, 'Documento creado.');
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
             * @var string $lang
             * @var int $id
             * @var int $documentType
             * @var string $documentName
             * @var string $description
             */
            $lang = $expectedParameters->getValue('lang');
            $id = $expectedParameters->getValue('id');
            $documentType = $expectedParameters->getValue('documentType');
            $documentName = $expectedParameters->getValue('documentName');
            $description = $expectedParameters->getValue('description');

            //LA OPERACIÓN LA DECIDE LA RUTA, que es lo mismo que concede el permiso. Ver T120.
            $isEdit = self::isEditRoute($request);
            if ($isEdit !== ($id !== -1)) {
                return self::rejectOperationMismatch($request, $response, $isEdit, $id);
            }

            try {

                $allowedLangs = Config::get_allowed_langs();

                if ($isEdit) {
                    if (!in_array($lang, $allowedLangs)) {
                        throw new \Exception(vsprintf($notAllowedLangMessage, [$lang]));
                    }
                } else {
                    $lang = get_config('default_lang');
                }

                //Solo un tipo activo, o el que el documento ya tiene aunque se borrara después (H31): cualquier otro id, fuera.
                $currentDocumentType = null;
                //Se carga UNA vez: lo que se comprueba es lo que se guarda, o uno creado entre dos lecturas se guardaría sin comprobar.
                $currentDocument = $isEdit ? new DocumentsMapper((int) $id) : null;
                //Lo eliminado no se guarda: responde como lo que no existe (P380).
                $exists = $currentDocument !== null && $currentDocument->id !== null && DocumentsMapper::existsNotDeletedByID($currentDocument->id);
                //Lo no vivo da 404 aquí, antes de subir ni guardar (H809); lo eliminado después lo cubre el bloqueo de abajo.
                if ($isEdit && !$exists) {
                    return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
                }
                if ($currentDocument !== null) {
                    //Un POST no concede más que su GET: editar exige lo mismo que abrir su formulario (_allowedRoute).
                    if ($exists && !self::allowedRoute('forms-edit', ['id' => $currentDocument->id])) {
                        return throw403($request);
                    }
                    $currentDocumentType = $currentDocument->documentType instanceof DocumentTypesMapper ? $currentDocument->documentType->id : $currentDocument->documentType;
                }
                if (!array_key_exists((string) $documentType, self::documentTypesForSelect($currentDocumentType))) {
                    throw new SafeException(__(self::LANG_GROUP, 'El tipo de documento no existe o fue eliminado.'));
                }

                //Nada se mueve, se sustituye ni se guarda hasta que TODO lo que llega pase su validación.
                /** @var FormUploadHandler $uploads */
                $uploads = FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE)->deferred();
                $uploadFields = [
                    'document' => DocumentFileTypes::validatorTypes(),
                    'documentImage' => [
                        FileValidator::TYPE_JPEG,
                        FileValidator::TYPE_JPG,
                    ],
                ];
                $received = [];
                foreach ($uploadFields as $uploadField => $uploadTypes) {
                    self::validateUploadOrFail($uploadField, $uploadTypes);
                    $received[$uploadField] = $uploads->received($uploadField);
                }

                if (!$isEdit) {
                    //Nuevo

                    //El asterisco del formulario no llegaba aquí: sin archivo, la subida devuelve
                    //cadena vacía y el guardado la guardaba como si fuera una ruta.
                    if (!$received['document']) {
                        throw new SafeException(sprintf(
                            __(self::LANG_GROUP, 'Falta un archivo obligatorio: %s.'),
                            __(self::LANG_GROUP, 'Documento')
                        ));
                    }

                    $mapper = new DocumentsMapper();

                    $mapper->setLangData($lang, 'documentType', $documentType);
                    $mapper->setLangData($lang, 'documentName', $documentName);
                    $mapper->setLangData($lang, 'description', $description);
                    $mapper->folder = str_replace('.', '', uniqid());

                    $saved = $uploads->store($mapper->getModel()->getDatabase(), function () use ($mapper, $lang, $uploadFields): bool {
                        /** @var DocumentsMapper $mapper */
                        foreach ($uploadFields as $uploadField => $uploadTypes) {
                            $mapper->setLangData($lang, $uploadField, self::handlerUpload($uploadField, $mapper->folder, null, $uploadTypes));
                        }
                        return $mapper->save();
                    });

                    $resultOperation->setSuccessOnSingleOperation($saved);

                    if ($saved) {

                        $mapper->id = $mapper->getInsertIDOnSave();

                        //El id lo devuelve la puerta MCP (documents_create) a quien lo pidió: sin él no puede editarlo ni borrarlo.
                        $resultOperation
                            ->setMessage($successCreateMessage)
                            ->setValue('id', (int) $mapper->id)
                            ->setValue('redirect', true)
                            ->setValue('redirect_to', self::routeName('list'));

                    } else {
                        $resultOperation->setMessage($unknowErrorMessage);
                    }

                } else {
                    //Existente

                    $mapper = $currentDocument;

                    if ($exists && $mapper !== null) {

                        //Entre comprobar y guardar puede cambiar la fila: se bloquea y se vuelve a mirar, o uno eliminado
                        //entretanto se reescribiría (P380).
                        $stillExists = false;
                        $connection = $mapper->getModel()->getDatabase();
                        $updated = $uploads->store($connection, function (\PDO $connection) use ($id, $lang, $documentType, $documentName, $description, $uploadFields, &$stillExists): bool {
                            $lock = $connection->prepare('SELECT status FROM `' . DocumentsMapper::TABLE . '` WHERE id = :id FOR UPDATE');
                            $currentStatus = $lock->execute([':id' => $id]) ? $lock->fetchColumn() : false;
                            $stillExists = $currentStatus !== false && (int) $currentStatus !== DocumentsMapper::STATUS_INACTIVE;
                            if (!$stillExists) {
                                return false;
                            }
                            //Se relee ya bloqueada: el archivo que se sustituye es el que la fila tiene ahora, no el de antes de esperar.
                            $mapper = new DocumentsMapper($id);
                            $mapper->setLangData($lang, 'documentType', $documentType);
                            $mapper->setLangData($lang, 'documentName', $documentName);
                            $mapper->setLangData($lang, 'description', $description);
                            foreach ($uploadFields as $uploadField => $uploadTypes) {
                                //Lo que había en el sitio donde setLangData() va a escribir.
                                $translatable = in_array($uploadField, $mapper->getTranslatableProperties(), true);
                                $stored = self::handlerUpload($uploadField, $mapper->folder, FormUploadHandler::replaceableRoute($mapper, $translatable ? $mapper->getLangData($lang, $uploadField, false, null) : $mapper->$uploadField, array_keys($uploadFields)), $uploadTypes);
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

            } catch (HttpForbiddenException $e) {
                //throw403() lanza: sin esto, el catch de \Exception se come la denegación y responde el error genérico (B16).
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
            //throw403() lanza: sin esto, el catch de \Exception se come la denegación y responde el error genérico (B16).
            throw $e;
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

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Eliminar documento'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);
        $resultOperation->setValue('received', $inputData);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'El documento que intenta eliminar no existe.');
        $successMessage = __(self::LANG_GROUP, 'Documento eliminado.');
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

                //Eliminarlo otra vez responde como eliminar lo que no existe (P380).
                $exists = DocumentsMapper::existsNotDeletedByID($id);

                if ($exists) {
                    //La guarda pudo ver el id aún sin crear: lo creado entre medias no se borra sin su permiso.
                    if (!self::allowedRoute('actions-delete', ['id' => $id])) {
                        return throw403($request);
                    }

                    $table = DocumentsMapper::TABLE;
                    $inactiveStatus = DocumentsMapper::STATUS_INACTIVE;

                    $transactionSQLDeleteQueries = [
                        [
                            'query' => "UPDATE {$table} SET {$table}.status = {$inactiveStatus} WHERE {$table}.id = :ID",
                            'aliasConfig' => [
                                ':ID' => $id,
                            ],
                        ],
                    ];

                    $pdo = DocumentsMapper::model()::getDb(Config::app_db('default')['db']);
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

                        //Dirección de redirección
                        $redirectURLOn = self::routeName('list');

                        $resultOperation
                            ->setMessage($successMessage)
                            ->setValue('redirect', true)
                            ->setValue('redirect_to', $redirectURLOn);

                    } catch (\Exception $e) {
                        $reference = log_exception($e);
                        if ($e instanceof PDOException) {
                            $pdo->rollBack();
                            $resultOperation->setValue('transactionError', CustomSlimErrorHandler::genericMessage($reference));
                        }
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
                'id',
                null,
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
         * @var int $id
         */
        $page = $expectedParameters->getValue('page');
        $perPage = $expectedParameters->getValue('per_page');
        $id = $expectedParameters->getValue('id');

        $result = self::_all($page, $perPage, $id);

        return $response->withJson($result);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTables(Request $request, Response $response)
    {
        $status = DocumentsMapper::STATUS_ACTIVE;

        $table = DocumentsMapper::TABLE;

        $whereString = null;
        $where = [];

        if ($status !== null) {

            $beforeOperator = !empty($where) ? 'AND' : '';
            $field = "{$table}.status";
            $critery = "{$field} = {$status}";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
        }

        $selectFields = DocumentsMapper::fieldsToSelect();

        //Por POSICIÓN, como las columnas de la vista. La del nombre busca también por número y por tipo, que ya no
        //tienen columna propia (P123: el número sigue buscándose).
        $columnsOrder = [
            ['documentName', "{$table}.id", 'documentTypeName'],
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
            'mapper' => new DocumentsMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {

                $mapper = DocumentsMapper::objectToMapper($e);
                //Null solo si al SELECT le faltara una columna: la fila se salta (un [] metería una fila vacía).
                if ($mapper === null) {
                    return null;
                }

                $hasEdit = self::allowedRoute('forms-edit', ['id' => $e->id]);
                $hasDelete = self::allowedRoute('actions-delete', ['id' => $e->id]);
                $editLink = $hasEdit ? self::routeName('forms-edit', ['id' => $e->id]) : '';
                $fileLink = $mapper->currentLangData('document');

                $menu = [];
                if (is_string($fileLink) && $fileLink !== '') {
                    $menu[] = RowActions::action(__(self::LANG_GROUP, 'Ver el archivo'), $fileLink, 'external alternate', [
                        'target' => '_blank',
                        'rel' => 'noopener',
                    ]);
                }
                if ($hasDelete) {
                    $deleteLink = self::routeName('actions-delete', ['id' => $mapper->id]);
                    //Los atributos que espera delete-config.js, que sigue siendo quien borra.
                    $menu[] = RowActions::delete(__(self::LANG_GROUP, 'Eliminar'), $deleteLink, __(self::LANG_GROUP, '¿Seguro de eliminar el elemento?'), [
                        'delete-document-button' => '',
                        'data-route' => $deleteLink,
                    ]);
                }
                $direct = $hasEdit ? RowActions::action(__(self::LANG_GROUP, 'Editar'), $editLink, 'edit') : null;

                $name = (string) $e->documentName;
                $nameHTML = $hasEdit ? '<a href="' . escape_html($editLink) . '">' . escape_html($name) . '</a>' : escape_html($name);

                $columns = [];
                $columns[] = $nameHTML . '<br><span class="ui small grey text">' . escape_html($e->documentTypeName) . '</span>';
                $columns[] = RowActions::cell($direct, $menu);
                return $columns;
            },
        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * El icono de Fomantic del archivo, por su extensión (FILE_TYPE_ICONS).
     *
     * @param string $path Ruta o URL del archivo.
     * @return string
     */
    public static function fileTypeIcon(string $path): string
    {
        $extension = mb_strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        foreach (self::FILE_TYPE_ICONS as $icon => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return $icon;
            }
        }
        return self::FILE_TYPE_ICON_DEFAULT;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTablesExplorer(Request $request, Response $response)
    {

        $table = DocumentsMapper::TABLE;

        //POR MARCADOR, con `where_segment`. El `AND` del último criterio lo descarta
        //`WhereSegment::toString()`, que usa `toString(false)` para el que cierra.
        $whereItems = [];

        $status = DocumentsMapper::STATUS_ACTIVE;
        if ($status !== null && $status !== -1) {
            $whereItems[] = new WhereItem("{$table}.status", WhereItem::EQUAL_OPERATOR, $status, WhereItem::AND_OPERATOR);
        }

        $whereSegment = count($whereItems) > 0 ? new WhereSegment($whereItems) : null;

        $selectFields = DocumentsMapper::fieldsToSelect();

        $columnsOrder = [
            'documentName',
            'description',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([

            'where_segment' => $whereSegment,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'mapper' => new DocumentsMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {
                return [
                    '',
                    '',
                ];
            },

        ]);

        $rawData = DataTablesHelper::rawRows($result);

        foreach ($rawData as $index => $element) {

            $mapper = new DocumentsMapper($element->id);

            $rawData[$index] = mb_convert_encoding(self::view(
                'util/item-explorer',
                [
                    'mapper' => $mapper,
                    'langGroup' => self::LANG_GROUP,
                ],
                false
            ), 'utf8');

        }

        $result->setValue('rawData', $rawData);

        return $response->withJson($result->getValues());
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function searchDropdown(Request $request, Response $response)
    {

        $search = $request->getQueryParam('search', null);
        $search = is_string($search) && mb_strlen(trim($search)) > 0 ? trim($search) : null;

        $results = new \stdClass;
        $results->success = true;
        $results->results = [];

        $model = DocumentsMapper::model();
        $model->select(DocumentsMapper::fieldsToSelect());
        $model->orderBy('documentName ASC');
        $model->where("status = " . DocumentsMapper::STATUS_ACTIVE);

        if ($search !== null) {

            //`having(string)` CONCATENA igual que `where(string)`. Por marcador. Ver T152.
            $havingSegment = new HavingSegment([
                new HavingItem(
                    'LOWER(documentName)',
                    HavingItem::LIKE_OPERATOR,
                    mb_strtolower($search) . '%',
                    '',
                    'LOWER(' . HavingItem::REPLACEMENT_VALUE_ON_RIGHT_WRAP_FUNCTION . ')'
                ),
            ]);

            $model->having($havingSegment);

            $model->execute();

        } else {
            $model->execute(false, 1, 15);
        }

        $resultsQuery = $model->result();
        $resultsQuery = is_array($resultsQuery) ? $resultsQuery : [];

        foreach ($resultsQuery as $element) {
            $results->results[] = [
                'value' => $element->id,
                'name' => $element->documentName,
            ];
        }

        return $response->withJson($results);
    }

    /**
     * @param int $page =1
     * @param int $perPage =10
     * @param int $id =NULL
     * @return PaginationResult
     */
    public static function _all(
        ?int $page = null,
        ?int $perPage = null,
        ?int $id = null
    ) {
        $page ??= 1;
        $perPage ??= 10;

        $table = DocumentsMapper::TABLE;
        $fields = DocumentsMapper::fieldsToSelect();
        $jsonExtractExists = DocumentsMapper::jsonExtractExistsMySQL();

        $whereString = null;
        $where = [];
        $and = 'AND';

        //Criterio, no par clave-valor: `implode(' ', $where)` descarta la clave y quedaba `WHERE 1`.
        $beforeOperator = !empty($where) ? $and : '';
        $critery = "{$table}.status = " . DocumentsMapper::STATUS_ACTIVE;
        $where[] = "{$beforeOperator} ({$critery})";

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

        if ($id != null) {
            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.id = {$id}";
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

        $sqlSelect .= " ORDER BY " . implode(', ', DocumentsMapper::ORDER_BY_PREFERENCE);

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

            $value = self::routeName('forms-edit', ['id' => $elementID, 'lang' => $i]);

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
        return (new DocumentsController)->render(self::BASE_VIEW_DIR . '/' . trim($name, '/'), $data, $mode, $format);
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

            $currentUser = getLoggedFrameworkUser();

            if ($currentUser !== null) {

                $currentUserType = $currentUser->type;
                $currentUserID = $currentUser->id;

                if ($name == 'actions-delete') {

                    $id = $params['id'];
                    $element = DocumentsMapper::getBy($id, 'id');
                    //Lo inexistente y lo eliminado no se deciden aquí: el método responde 404 (P380, H489).
                    $element = $element !== null && (int) $element->status !== DocumentsMapper::STATUS_INACTIVE ? $element : null;

                    if ($element !== null) {

                        $createdByID = (int) $element->createdBy;
                        $allow = $createdByID == $currentUserID;

                        if (in_array($currentUserType, DocumentsMapper::CAN_DELETE_ALL) || (!$allow && OrganizationAdministration::administersCreatorOf($element->createdBy, $currentUser))) {
                            $allow = true;
                        }

                    }

                } elseif ($name == 'forms-edit' || $name == 'actions-edit') {

                    $id = $params['id'] ?? null;
                    $id ??= $_GET['id'] ?? null;
                    $id ??= $_POST['id'] ?? null;

                    if ($id !== null) {

                        $id = Validator::isInteger($id) ? (int) $id : -1;
                        $element = DocumentsMapper::getBy($id, 'id');
                        //Lo eliminado se trata como lo que no existe (P380): la acción responde «no existe».
                        $element = $element !== null && (int) $element->status !== DocumentsMapper::STATUS_INACTIVE ? $element : null;

                        if ($element !== null) {

                            $allow = false;

                            $createdByID = (int) $element->createdBy;
                            $allow = $createdByID == $currentUserID;

                            if (in_array($currentUserType, DocumentsMapper::CAN_EDIT_ALL) || (!$allow && OrganizationAdministration::administersCreatorOf($element->createdBy, $currentUser))) {
                                $allow = true;
                            }

                        }

                    }

                } elseif ($name == 'forms-add' || $name == 'actions-add') {

                    //Sin restricción por tipo de usuario: la condición que había aquí tenía las
                    //DOS ramas iguales y ya permitía siempre. Ver bloque S.
                    $allow = true;

                }

                $checkNames = [
                    'list',
                ];

                if (in_array($name, $checkNames)) {

                    //Sin restricción por tipo de usuario: la condición que había aquí tenía las
                    //DOS ramas iguales y ya permitía siempre. Ver bloque S.
                    $allow = true;

                }

            }

        }

        return $allow;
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
            throw self::uploadRejection($nameOnFiles, $e);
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
                ->upload($nameOnFiles, $folder, $currentRoute, $allowedTypes ?? [FileValidator::TYPE_ALL_IMAGES], $setNameByInput, $name);
        } catch (FormUploadRejectedException $e) {
            throw self::uploadRejection((string) $nameOnFiles, $e);
        }
    }

    /**
     * Un tipo no permitido es culpa de quien sube: se le explica, y no es un error interno que registrar.
     *
     * @param string $nameOnFiles
     * @param FormUploadRejectedException $e
     * @return SafeException
     */
    private static function uploadRejection(string $nameOnFiles, FormUploadRejectedException $e): SafeException
    {
        $message = $e->getMessage();
        return new SafeException($nameOnFiles === 'document' ? DocumentFileTypes::explainRejection($message) : $message);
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
        $explorerView = $allRoles;
        $list = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
            UsersModel::TYPE_USER_GENERAL,
        ];
        $creation = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
            UsersModel::TYPE_USER_GENERAL,
        ];
        $edition = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
            UsersModel::TYPE_USER_GENERAL,
        ];
        $deletion = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
            UsersModel::TYPE_USER_GENERAL,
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
            new Route( //Vista de exploración
                "{$startRoute}/explorer[/]",
                $classname . ':explorerView',
                self::$baseRouteName . '-explorer',
                'GET',
                true,
                null,
                $explorerView
            ),
            new Route( //Formulario de crear
                "{$startRoute}/forms/agregar[/]",
                $classname . ':addForm',
                self::$baseRouteName . '-forms-add',
                'GET',
                true,
                null,
                $creation
            ),
            new Route( //Formulario de editar
                "{$startRoute}/forms/editar/{id}/{lang}[/]",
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
            new Route( //Datos para datatables
                "{$startRoute}/datatables-explorer[/]",
                $classname . ':dataTablesExplorer',
                self::$baseRouteName . '-datatables-explorer',
                'GET',
                true,
                null,
                $explorerView
            ),
            //Search Dropdown
            new Route(
                "{$startRoute}/search-dropdown[/]",
                $classname . ':searchDropdown',
                self::$baseRouteName . '-search-dropdown',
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
