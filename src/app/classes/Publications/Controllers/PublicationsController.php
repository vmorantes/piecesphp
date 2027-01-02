<?php

/**
 * PublicationsController.php
 */

namespace Publications\Controllers;

use Organizations\OrganizationsRoutes;
use Organizations\Util\OrganizationAdministration;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\Cache\CacheControllersCriteries;
use PiecesPHP\Core\Cache\CacheControllersCritery;
use PiecesPHP\Core\Cache\CacheControllersManager;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItem;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Forms\Attachments\AttachmentsPayload;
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
use PiecesPHP\Core\SessionToken;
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
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Exceptions\DuplicateException;
use Publications\Exceptions\SafeException;
use Publications\Mappers\AttachmentPublicationMapper;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use Publications\PublicationsLang;
use Publications\PublicationsRoutes;
use Publications\Util\AttachmentPackage;
use Publications\Util\PublicationAttachmentStore;
use Slim\Exception\HttpForbiddenException;
use Spatie\Url\Url as URLManager;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\SystemApprovalsRoutes;

/**
 * PublicationsController.
 *
 * @package     Publications\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 */
class PublicationsController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'publications';
    /**
     * @var string
     */
    protected static $baseRouteName = 'publications-admin';
    /**
     * @var string
     */
    protected static $title = 'Publicación';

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
    /**
     * @var string
     */
    protected $urlForSearchUsers = '';

    const BASE_VIEW_DIR = 'publications';
    const BASE_JS_DIR = 'js/publications';
    const BASE_CSS_DIR = 'css';
    const UPLOAD_DIR = 'publications';
    const LANG_GROUP = PublicationsLang::LANG_GROUP;

    const RESPONSE_SOURCE_STATIC_CACHE = 'STATIC_CACHE';
    const RESPONSE_SOURCE_NORMAL_RESULT = 'NORMAL_RESULT';
    const ENABLE_CACHE = false;
    /**
     * Si es true, quien no administra la organización solo ve las publicaciones que creó.
     * Apagado por decisión del PO.
     */
    const SOLO_PROPIAS = false;

    /**
     * Los tipos que pueden ser autor de una publicación, antes de quitar los retirados: se lee por authorTypes().
     * Ser autor concede editarla y borrarla (P431 2 a).
     */
    const AUTHOR_TYPES = [
        UsersModel::TYPE_USER_COMUNICACIONES,
        UsersModel::TYPE_USER_INSTITUCIONAL,
    ];

    /**
     * Los estados con los que nadie puede ser autor: ni el selector los ofrece ni el guardado los acepta.
     */
    const AUTHOR_EXCLUDED_STATUSES = UsersModel::STATUSES_INACTIVE_EQUIVALENT;

    /**
     * Los de AUTHOR_TYPES que siguen vigentes en esta instalación (UserTypes::codes()): retirar uno no lo deja como
     * autor. Todo lo que decide quién es autor lee esto, no la constante.
     *
     * @return int[]
     */
    public static function authorTypes(): array
    {
        return array_values(array_intersect(self::AUTHOR_TYPES, UserTypes::codes()));
    }

    public function __construct()
    {
        parent::__construct();

        $this->model = (new PublicationMapper())->getModel();

        $baseURL = base_url();
        $pcsUploadDir = get_config('upload_dir');
        $pcsUploadDirURL = get_config('upload_dir_url');

        $this->uploadDir = append_to_path_system($pcsUploadDir, self::UPLOAD_DIR);
        $this->uploadDirURL = str_replace($baseURL, '', append_to_url($pcsUploadDirURL, self::UPLOAD_DIR));

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(PublicationsRoutes::staticRoute('globals-vars.css'), 'css');
        add_global_asset(PublicationsRoutes::staticRoute(self::BASE_CSS_DIR . '/publications.css'), 'css');

        PublicationCategoryMapper::uncategorizedCategory();

        //Para autor: su propia ruta; los tipos, los estados y la organización los fija el servidor (authorSearch()).
        $this->urlForSearchUsers = URLManager::fromString(self::routeName('author-search'))
            ->withQueryParameter('search', '{query}')
            ->__toString();

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function addForm(Request $request, Response $response)
    {

        //AttachmentsField.js solo donde se pinta la pieza: en el grupo global, add_global_asset() pisaba otro script del acceso.
        set_custom_assets([
            'statics/core/own-plugins/AttachmentsField.js',
            PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/add-form.js'),
        ], 'js');

        import_cropper();
        import_default_rich_editor();
        import_simple_upload_placeholder();

        $dynamicAttachments = [
            new AttachmentPackage(-1, -1, __(self::LANG_GROUP, 'Copia en PDF'), false),
        ];

        $action = self::routeName('actions-add');
        $backLink = self::routeName('list');
        //NOTE: Solo sobre proyecto, seleccionar por defecto categoría base
        $allCategories = array_to_html_options(array_map('escape_html', array_filter(PublicationCategoryMapper::allForSelect(), 'is_scalar')), PublicationCategoryMapper::UNCATEGORIZED_ID);
        $searchUsersURL = $this->urlForSearchUsers;

        $title = __(self::LANG_GROUP, 'Nueva publicación');
        $description = '';

        set_title($title);

        $langsOptions = array_to_html_options(HelperController::getLangsForSelect(), Config::get_default_lang());

        $data = [];
        $data['action'] = $action;
        $data['langGroup'] = self::LANG_GROUP;
        $data['title'] = $title;
        $data['description'] = $description;
        $data['langsOptions'] = $langsOptions;
        $data['allCategories'] = $allCategories;
        $data['dynamicAttachments'] = $dynamicAttachments;
        $data['searchUsersURL'] = $searchUsersURL;
        $data['backLink'] = $backLink;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            __(self::LANG_GROUP, 'Publicaciones') => [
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

        $selectedLang = $request->getQueryParam('lang', null);

        $element = new PublicationMapper($id);

        if ($element->id !== null && PublicationMapper::existsNotDeletedByID($element->id)) {

            set_custom_assets([
                PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
                PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/translation-config.js'),
                'statics/core/own-plugins/AttachmentsField.js',
                PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/edit-form.js'),
            ], 'js');

            import_cropper();
            import_default_rich_editor();
            import_simple_upload_placeholder();

            $action = self::routeName('actions-edit');
            $backLink = self::routeName('list');
            $allCategories = array_to_html_options(array_map('escape_html', array_filter(PublicationCategoryMapper::allForSelect(), 'is_scalar')), $element->category instanceof PublicationCategoryMapper ? $element->category->id : $element->category);
            $searchUsersURL = $this->urlForSearchUsers;

            //El título de la publicación, recortado como en el listado; lo escapan la cabecera y MetaTags, las migas no.
            $publicationTitle = (string) $element->title;
            $publicationTitle = mb_strlen($publicationTitle) <= 60 ? $publicationTitle : mb_substr($publicationTitle, 0, 57) . '...';
            $title = sprintf(__(self::LANG_GROUP, 'Editar: %s'), $publicationTitle);
            $description = '';
            $hasPreview = PublicationsPublicController::allowedRoute('single', ['slug' => $element->getSlug()]);

            set_title($title);

            $data = [];
            $data['action'] = $action;
            $data['element'] = $element;
            $data['deleteRoute'] = self::routeName('actions-delete', ['id' => $element->id]);
            $data['allowDelete'] = self::allowedRoute('actions-delete', ['id' => $element->id]);
            $data['langGroup'] = self::LANG_GROUP;
            $data['title'] = $title;
            $data['description'] = $description;
            $data['allCategories'] = $allCategories;
            $data['selectedLang'] = $selectedLang;
            $data['searchUsersURL'] = $searchUsersURL;
            $data['backLink'] = $backLink;
            $data['previewLink'] = $hasPreview ? PublicationsPublicController::routeName('single', ['slug' => $element->getSlug()]) : '';
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Publicaciones') => [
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
     * @return Response
     */
    public function listView(Request $request, Response $response)
    {

        $addLink = self::routeName('forms-add');
        $listCategoriesLink = PublicationsCategoryController::routeName('list');
        $processTableLink = self::routeName('datatables');
        $processTablePublicatedLink = self::routeName('datatables') . "?visibility=" . PublicationMapper::VISIBILITY_VISIBLE;
        $processTableDraftLink = self::routeName('datatables') . "?visibility=" . PublicationMapper::VISIBILITY_DRAFT;
        $processTableScheduledLink = self::routeName('datatables') . "?visibility=" . PublicationMapper::VISIBILITY_SCHEDULED;

        $title = __(self::LANG_GROUP, 'Publicaciones');
        $description = __(self::LANG_GROUP, 'Lo que se publica en el sitio, con su categoría y su fecha.');

        set_title($title);

        $data = [];
        $data['processTableLink'] = $processTableLink;
        $data['processTablePublicatedLink'] = $processTablePublicatedLink;
        $data['processTableDraftLink'] = $processTableDraftLink;
        $data['processTableScheduledLink'] = $processTableScheduledLink;
        $data['langGroup'] = self::LANG_GROUP;
        $data['addLink'] = $addLink;
        $data['hasPermissionsAdd'] = (string) $addLink !== '';
        $data['listCategoriesLink'] = $listCategoriesLink;
        $data['hasPermissionsListCategories'] = (string) $listCategoriesLink !== '';
        $data['title'] = $title;
        $data['description'] = $description;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            $title,
        ];

        set_custom_assets([
            PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/delete-config.js'),
            PublicationsRoutes::staticRoute(self::BASE_JS_DIR . '/list.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header');
        $this->render('list', $data);
        $this->helpController->render('panel/layout/footer');
        return $response;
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
                'author',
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
                'title',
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
                'content',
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
                'seoDescription',
                null,
                function ($value) {
                    return $value === null || is_string($value);
                },
                true,
                function ($value) {
                    return is_string($value) && trim($value) !== '' ? clean_string($value) : '';
                }
            ),
            new Parameter(
                'category',
                null,
                function ($value) {
                    return Validator::isInteger($value) || $value == PublicationCategoryMapper::UNCATEGORIZED_ID;
                },
                false,
                function ($value) {
                    return (int) $value;
                }
            ),
            new Parameter(
                'publicDate',
                null,
                function ($value) {
                    return Validator::isDate($value, 'd-m-Y');
                },
                false,
                function ($value) {
                    return \DateTime::createFromFormat('d-m-Y H:i:s', "{$value} 00:00:00");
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
                'featured',
                PublicationMapper::UNFEATURED,
                function ($value) {
                    return Validator::isInteger($value);
                },
                true,
                function ($value) {
                    return (int) $value;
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

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Publicación'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La publicación que intenta modificar no existe.');
        $successCreateMessage = __(self::LANG_GROUP, 'Publicación creada.');
        $successEditMessage = __(self::LANG_GROUP, 'Datos guardados.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');
        $categoryNotExistsMessage = __(self::LANG_GROUP, 'No hay existe la categoría.');
        $notAllowedLangMessage = __(self::LANG_GROUP, 'El idioma "%s" no está permitido.');

        //Lo no vivo da 404 antes de validar y subir nada (H809). Sin id, -1 o no entero sigue: el 400 de
        //rejectOperationMismatch() o la validación; lo eliminado después lo para el bloqueo de abajo.
        if (self::isEditRoute($request)) {
            $bodyID = is_array($inputData) && Validator::isInteger($inputData['id'] ?? null) ? (int) $inputData['id'] : null;
            if ($bodyID !== null && $bodyID !== -1 && !PublicationMapper::existsNotDeletedByID($bodyID)) {
                return $response->withJson($resultOperation->setMessage($notExistsMessage), 404);
            }
        }

        //──── Anexos ────────────────────────────────────────────────────────────────────────────

        $attachmentsPayload = self::attachmentsPayload();
        $attachmentsUploaded = $attachmentsPayload->items();
        //Solo la edición tiene bajas: en el alta no hay adjunto que quitar.
        $attachmentsToDelete = $attachmentsPayload->deletedIds();

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var int $id
             * @var int $author
             * @var string $lang
             * @var string $baseLang
             * @var string $title
             * @var string $content
             * @var string $seoDescription
             * @var int $category
             * @var \DateTime $publicDate
             * @var \DateTime|null $startDate
             * @var \DateTime|null $endDate
             * @var int $featured
             * @var int|null $draft
             */
            $id = $expectedParameters->getValue('id');
            $author = $expectedParameters->getValue('author');
            $lang = $expectedParameters->getValue('lang');
            $baseLang = $expectedParameters->getValue('baseLang');
            $title = $expectedParameters->getValue('title');
            $content = $expectedParameters->getValue('content');
            $seoDescription = $expectedParameters->getValue('seoDescription');
            $category = $expectedParameters->getValue('category');
            $publicDate = $expectedParameters->getValue('publicDate');
            $startDate = $expectedParameters->getValue('startDate');
            $endDate = $expectedParameters->getValue('endDate');
            $featured = $expectedParameters->getValue('featured') == PublicationMapper::FEATURED ? PublicationMapper::FEATURED : PublicationMapper::UNFEATURED;
            $draft = $expectedParameters->getValue('draft');
            $toTranslation = $request->getParsedBodyParam('toTranslation', 'no') == 'yes';

            //LA OPERACIÓN LA DECIDE LA RUTA, que es lo mismo que concede el permiso. Ver T120.
            $isEdit = self::isEditRoute($request);
            if ($isEdit !== ($id !== -1)) {
                return self::rejectOperationMismatch($request, $response, $isEdit, $id);
            }

            try {

                $allowedLangs = Config::get_allowed_langs();

                if (!PublicationCategoryMapper::existsByID($category)) {
                    throw new SafeException($categoryNotExistsMessage);
                }

                if ($isEdit) {
                    if (!in_array($lang, $allowedLangs)) {
                        throw new SafeException(vsprintf($notAllowedLangMessage, [$lang]));
                    }
                } else {
                    $lang = get_config('default_lang');
                }

                /** @var FormUploadHandler $uploads */
                $uploads = FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE_MULTIPLE)->deferred();
                $imageFields = ['mainImage', 'thumbImage', 'ogImage'];

                if (!$isEdit) {
                    //Nuevo

                    self::assertValidAuthor($author);

                    //En creación $lang es el idioma base
                    $lang = $baseLang;
                    $mapper = new PublicationMapper();

                    $mapper->baseLang = $baseLang;
                    $mapper->setLangData($lang, 'title', $title);
                    $mapper->setLangData($lang, 'content', $content);
                    $mapper->setLangData($lang, 'seoDescription', $seoDescription);
                    $mapper->setLangData($lang, 'publicDate', $publicDate);
                    $mapper->setLangData($lang, 'startDate', $startDate);
                    $mapper->setLangData($lang, 'endDate', $endDate);
                    $mapper->setLangData($lang, 'category', $category);
                    $mapper->setLangData($lang, 'visits', 0);
                    $mapper->setLangData($lang, 'author', $author);
                    $mapper->setLangData($lang, 'folder', str_replace('.', '', uniqid()));
                    $mapper->setLangData($lang, 'featured', $featured);

                    if ($draft) {
                        $mapper->status = PublicationMapper::DRAFT;
                    }

                    //Nada se mueve ni se guarda hasta que TODO lo que llega pase su validación, y estén los obligatorios.
                    foreach ($attachmentsUploaded as $attachmentUploaded) {
                        if ($attachmentUploaded['nameOnFiles'] !== null) {
                            self::validateUploadOrFail($attachmentUploaded['nameOnFiles'], PublicationAttachmentStore::ALLOWED_TYPES);
                        }
                    }
                    $received = [];
                    foreach ($imageFields as $imageField) {
                        self::validateUploadOrFail($imageField, [FileValidator::TYPE_ALL_IMAGES]);
                        $received[$imageField] = $uploads->received($imageField);
                    }
                    //El asterisco del formulario no llegaba aquí: sin archivo, la subida devuelve
                    //cadena vacía y el guardado la guardaba como si fuera una ruta.
                    if (!$received['mainImage']) {
                        throw new SafeException(sprintf(
                            __(self::LANG_GROUP, 'Falta un archivo obligatorio: %s.'),
                            __(self::LANG_GROUP, 'Imagen principal')
                        ));
                    }
                    if (!$received['thumbImage']) {
                        throw new SafeException(sprintf(
                            __(self::LANG_GROUP, 'Falta un archivo obligatorio: %s.'),
                            __(self::LANG_GROUP, 'Imagen miniatura')
                        ));
                    }

                    //La publicación, sus imágenes y sus adjuntos, con las filas de estos: todo o nada.
                    $saved = $uploads->store($mapper->getModel()->getDatabase(), function () use ($mapper, $lang, $imageFields, $attachmentsUploaded): bool {
                        /** @var PublicationMapper $mapper */
                        $attachmentLocations = [];
                        //La subida sobrescribe: dos títulos iguales en el mismo envío no comparten nombre en disco.
                        $attachmentFileNames = [];
                        foreach ($attachmentsUploaded as $attachmentIndex => $attachmentUploaded) {
                            if ($attachmentUploaded['file'] !== null) {
                                $attachmentName = (new AttachmentPackage(null, -1, $attachmentUploaded['name'], false, $lang))->getDisplayName();
                                $attachmentFileBase = friendly_url($attachmentName);
                                $attachmentFileBase = $attachmentFileBase !== '' ? $attachmentFileBase : 'anexo';
                                $attachmentFileName = $attachmentFileBase;
                                for ($attachmentSuffix = 2; isset($attachmentFileNames[$attachmentFileName]); $attachmentSuffix++) {
                                    $attachmentFileName = "{$attachmentFileBase}-{$attachmentSuffix}";
                                }
                                $attachmentFileNames[$attachmentFileName] = true;
                                $attachmentLocations[$attachmentIndex] = self::handlerUpload($attachmentUploaded['nameOnFiles'], $mapper->folder . '/' . 'attachments', null, PublicationAttachmentStore::ALLOWED_TYPES, false, $attachmentFileName);
                            }
                        }
                        foreach ($imageFields as $imageField) {
                            $mapper->setLangData($lang, $imageField, self::handlerUpload($imageField, $mapper->folder, null, null));
                        }
                        if (!$mapper->save()) {
                            return false;
                        }
                        foreach ($attachmentsUploaded as $attachmentIndex => $attachmentUploaded) {

                            if (array_key_exists($attachmentIndex, $attachmentLocations)) {
                                $attachmentConfig = new AttachmentPackage($mapper->id, -1, $attachmentUploaded['name'], false, $lang);
                                $attachMapper = $attachmentConfig->getMapper();
                                $attachMapper ??= new AttachmentPublicationMapper();
                                $attachMapper->publication = $mapper->id;
                                $attachMapper->lang = $lang;
                                $attachMapper->attachmentName = $attachmentConfig->getDisplayName();
                                $attachMapper->folder = $mapper->folder . '/' . 'attachments';

                                $attachFile = $attachmentLocations[$attachmentIndex];

                                if (mb_strlen($attachFile) > 0) {
                                    $attachMapper->fileLocation = $attachFile;
                                    $attachMapper->id !== null ? $attachMapper->update() : $attachMapper->save();
                                }
                            }

                        }
                        return true;
                    });
                    $resultOperation->setSuccessOnSingleOperation($saved);

                    if ($saved) {

                        //El id del alta: sin él, quien crea por la entrada MCP no puede publicar ni editar lo creado (ADR 0102).
                        $resultOperation->setValue('id', (int) $mapper->id);

                        //La carpeta nace privada y queda pública solo si la publicación ya se ve sin sesión (una aprobada al
                        //crearse, por ejemplo). init() crea aquí su fila de aprobación, para que isVisibleToPublic() la vea.
                        \SystemApprovals\Util\SystemApprovalManager::init();
                        self::syncUploadsVisibility($mapper);

                        if ($toTranslation) {
                            $toLang = $baseLang;
                            $allowedLangs = array_filter(Config::get_allowed_langs(), function ($lang) use ($toLang) {
                                return $lang != $toLang;
                            });
                            $toLang = array_key_exists(0, $allowedLangs) ? $allowedLangs[0] : $toLang;

                            $resultOperation
                                ->setMessage($successCreateMessage)
                                ->setValue('redirect', true)
                                ->setValue('redirect_to', self::routeName('forms-edit', [
                                    'id' => $mapper->id,
                                ]) . '?lang=' . $toLang);
                        } else {
                            $resultOperation
                                ->setMessage($successCreateMessage)
                                ->setValue('redirect', true)
                                ->setValue('redirect_to', self::routeName('list'));
                        }

                    } else {
                        $resultOperation->setMessage($unknowErrorMessage);
                    }

                } else {
                    //Existente

                    $mapper = new PublicationMapper((int) $id);
                    //Lo eliminado no se guarda: guardarlo lo devolvería a ACTIVE o a borrador (P380).
                    $exists = $mapper->id !== null && PublicationMapper::existsNotDeletedByID($mapper->id);

                    //Un POST no concede más que su GET: editar exige lo mismo que abrir su formulario (_allowedRoute).
                    if ($exists && !self::allowedRoute('forms-edit', ['id' => $mapper->id])) {
                        return throw403($request);
                    }

                    if ($exists) {

                        //Solo si cambia: el formulario reenvía siempre el autor, y revalidar el guardado dejaría sin guardar a un
                        //autor que puso quien edita todas (P431). Se comparan ids: del mapper cargado salen usuarios.
                        $savedAuthor = $mapper->author;
                        if ($author !== (is_object($savedAuthor) ? (int) $savedAuthor->id : (int) $savedAuthor)) {
                            self::assertValidAuthor($author);
                        }

                        //Nada se mueve, se sustituye, se borra ni se guarda hasta que TODOS los archivos recibidos pasen su
                        //validación: un rechazo deja la publicación, sus imágenes y sus adjuntos como estaban (H80).
                        foreach ($imageFields as $imageField) {
                            self::validateUploadOrFail($imageField, [FileValidator::TYPE_ALL_IMAGES]);
                        }
                        foreach ($attachmentsUploaded as $attachmentUploaded) {
                            if ($attachmentUploaded['nameOnFiles'] !== null) {
                                self::validateUploadOrFail($attachmentUploaded['nameOnFiles'], PublicationAttachmentStore::ALLOWED_TYPES);
                            }
                        }

                        $connection = $mapper->getModel()->getDatabase();
                        if ($connection === null) {
                            throw new SafeException(__(self::LANG_GROUP, 'No pudo conectarse a la base de datos'));
                        }
                        $savedPublication = $mapper;
                        $attachmentStore = null;
                        $stillExists = false;
                        //Entre comprobar y guardar puede cambiar la fila: se bloquea y se vuelve a mirar, o una eliminada
                        //entretanto volvería a ACTIVE (P380).
                        $updated = false;
                        try {
                            $updated = $uploads->store($connection, function (\PDO $connection) use ($id, $lang, $title, $content, $seoDescription, $publicDate, $startDate, $endDate, $category, $featured, $author, $draft, $attachmentsUploaded, $attachmentsToDelete, $imageFields, &$savedPublication, &$attachmentStore, &$stillExists): bool {
                                $lock = $connection->prepare('SELECT status FROM `' . PublicationMapper::TABLE . '` WHERE id = :id FOR UPDATE');
                                $currentStatus = $lock->execute([':id' => $id]) ? $lock->fetchColumn() : false;
                                $stillExists = $currentStatus !== false && (int) $currentStatus !== PublicationMapper::INACTIVE;
                                if (!$stillExists) {
                                    return false;
                                }
                                //Se relee ya bloqueada: la imagen que se sustituye es la que la fila tiene ahora, no la de antes de esperar.
                                $mapper = new PublicationMapper((int) $id);
                                $savedPublication = $mapper;
                                $baseLang = $mapper->baseLang;
                                $isBaseLang = $lang == $baseLang;
                                //langData viene siempre como objeto (por defecto, vacío); una copia de nada sería un 500.
                                $translationData = $mapper->langData instanceof \stdClass ? clone $mapper->langData : new \stdClass;
                                $translationExists = !$isBaseLang ? property_exists($translationData, $lang) : true;

                                $mapper->setLangData($lang, 'title', $title);
                                $mapper->setLangData($lang, 'content', $content);
                                $mapper->setLangData($lang, 'seoDescription', $seoDescription);
                                $mapper->setLangData($lang, 'publicDate', $publicDate);
                                $mapper->setLangData($lang, 'startDate', $startDate);
                                $mapper->setLangData($lang, 'endDate', $endDate);
                                $mapper->setLangData($lang, 'category', $category);
                                $mapper->setLangData($lang, 'featured', $featured);
                                $mapper->setLangData($lang, 'author', $author);

                                if ($draft) {
                                    $mapper->status = PublicationMapper::DRAFT;
                                } else {
                                    $mapper->status = PublicationMapper::ACTIVE;
                                }

                                if (!is_string($mapper->folder) || trim($mapper->folder) === '') {
                                    //Sin carpeta, las subidas irían a la raíz de publications/: se le asigna una, como en el alta.
                                    $mapper->folder = str_replace('.', '', uniqid());
                                }

                                //Cada baja, de ESTA publicación y de este idioma: una sola ajena rechaza la edición entera, aun sin
                                //nada movido. Quitar y conservar el mismo adjunto a la vez es ambiguo, y también se rechaza.
                                $attachmentStore = new PublicationAttachmentStore($mapper, $lang, self::handlerUpload(...));
                                $attachmentKeptIDs = array_map(fn($e) => Validator::isInteger($e['id']) ? (int) $e['id'] : -1, $attachmentsUploaded);
                                foreach ($attachmentsToDelete as $attachmentToDeleteID) {
                                    if (in_array($attachmentToDeleteID, $attachmentKeptIDs, true)) {
                                        throw new SafeException(__(self::LANG_GROUP, 'Un anexo no puede quitarse y conservarse a la vez.'));
                                    }
                                    if ($attachmentStore->findAttachment($attachmentToDeleteID) === null) {
                                        throw new SafeException(__(self::LANG_GROUP, 'El anexo que intenta quitar no existe en esta publicación.'));
                                    }
                                }

                                //Al reemplazar, la nueva va SIEMPRE a la carpeta de la publicación, aunque la vieja estuviera en otra.
                                $suffixLangName = !$translationExists ? $lang : '';
                                foreach ($imageFields as $imageField) {
                                    $current = FormUploadHandler::replaceableRoute($mapper, $translationExists ? $mapper->getLangData($lang, $imageField, false, null) : null, $imageFields);
                                    $image = self::handlerUpload($imageField, $mapper->folder, $current, null, true, null, $suffixLangName);
                                    if (mb_strlen($image) > 0) {
                                        $mapper->setLangData($lang, $imageField, $image);
                                    }
                                }

                                //Un id que no es de esta publicación y este idioma no edita nada: con archivo, es un adjunto nuevo.
                                foreach ($attachmentsUploaded as $attachmentUploaded) {
                                    $attachmentID = $attachmentUploaded['id'];
                                    $attachmentID = Validator::isInteger($attachmentID) ? (int) $attachmentID : -1;
                                    if ($attachmentStore->updateAttachment($attachmentID, $attachmentUploaded['name'], $attachmentUploaded['nameOnFiles']) === null) {
                                        $attachmentStore->createAttachment($attachmentUploaded['name'], $attachmentUploaded['nameOnFiles']);
                                    }
                                }

                                if (!$mapper->update()) {
                                    return false;
                                }
                                //Las filas, en la transacción; sus archivos, tras confirmarla.
                                foreach ($attachmentsToDelete as $attachmentToDeleteID) {
                                    $attachmentStore->deleteAttachment($attachmentToDeleteID);
                                }
                                return true;
                            });
                        } finally {
                            //Al volver, lo de antes recupera el nombre que tenía: si su visibilidad cambió entretanto, se le pone la de ahora.
                            if (!$updated) {
                                try {
                                    self::syncUploadsVisibility(new PublicationMapper((int) $id));
                                } catch (\Throwable $syncError) {
                                    //Se registra y sigue: no puede tapar el motivo por el que no se guardó.
                                    log_exception($syncError);
                                }
                            }
                        }
                        $resultOperation->setSuccessOnSingleOperation($updated);

                        if ($updated) {

                            $mapper = $savedPublication;
                            $attachmentStore?->purgeDeleted();

                            //La carpeta pasa a la visibilidad que le toca tras la edición: estado, fechas y aprobación.
                            self::syncUploadsVisibility($mapper);

                            //El id y el estado como lo nombra el listado (visibilityText): quien publica por la entrada MCP sabe cómo quedó (ADR 0102).
                            //La edición ya está guardada: si esta lectura falla, el estado sale vacío y la respuesta sigue siendo de éxito.
                            try {
                                /** @var \PiecesPHP\Core\Database\ActiveRecordModel $statusModel */
                                $statusModel = PublicationMapper::model();
                                $statusModel->resetAll();
                                $statusModel->select(PublicationMapper::fieldsToSelect());
                                $statusModel->where(PublicationMapper::TABLE . '.id = ' . (int) $mapper->id);
                                $statusModel->execute(false, 1, 1);
                                $statusRows = $statusModel->result();
                                $statusRow = is_array($statusRows) ? ($statusRows[0] ?? null) : null;
                            } catch (\Throwable) {
                                $statusRow = null;
                            }

                            $resultOperation
                                ->setMessage($successEditMessage)
                                ->setValue('id', (int) $mapper->id)
                                ->setValue('status', $statusRow instanceof \stdClass ? (string) ($statusRow->visibilityText ?? '') : '')
                                ->setValue('reload', false)
                                ->setValue('redirect', false)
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

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Eliminar publicación'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);
        $resultOperation->setValue('received', $inputData);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'La publicación que intenta eliminar no existe.');
        $successMessage = __(self::LANG_GROUP, 'Publicación eliminada.');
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

                $exists = PublicationMapper::existsNotDeletedByID($id);

                if ($exists) {
                    //La guarda pudo ver el id aún sin crear: lo creado entre medias no se borra sin su permiso.
                    if (!self::allowedRoute('actions-delete', ['id' => $id])) {
                        return throw403($request);
                    }

                    //Dirección de redirección en caso de creación
                    $redirectURLOn = self::routeName('list');

                    $table = PublicationMapper::TABLE;
                    $inactive = PublicationMapper::INACTIVE;

                    $transactionSQLDeleteQueries = [
                        [
                            'query' => "UPDATE {$table} SET {$table}.status = {$inactive} WHERE id = :ID",
                            'aliasConfig' => [
                                ':ID' => $id,
                            ],
                        ],
                    ];

                    $pdo = PublicationMapper::model()::getDb(Config::app_db('default')['db']);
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
                        //Sus archivos pasan a privados: el servidor web ya no los sirve sin el validador, que la niega (P380).
                        self::syncUploadsVisibility(new PublicationMapper($id), false);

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
     * El selector de autor (publications-author-search): los usuarios que pueden ser autor, de la organización de quien
     * mira si no puede con todas, solo con su nombre visible. Tope 15, mínimo 2 caracteres y sin búsqueda nada (UsersController::dropdownRows).
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function authorSearch(Request $request, Response $response)
    {
        $search = $request->getQueryParam('search', null);
        $search = is_string($search) && mb_strlen(trim($search)) > 0 ? trim($search) : null;
        //Lo que acepta el guardado (assertValidAuthor), por lista blanca y fijado aquí: lo que mande el cliente no amplía nada.
        $rows = \PiecesPHP\UserSystem\Controllers\UsersController::dropdownRows(new UsersModel($this->user->id), $search, [], self::AUTHOR_EXCLUDED_STATUSES, false, self::authorTypes());
        $results = [];
        foreach ($rows as $row) {
            //Fomantic pinta `name` como HTML (preserveHTML): va escapado.
            $results[] = ['value' => $row->id, 'name' => escape_html($row->fullname)];
        }
        return $response->withJson(['success' => true, 'results' => $results]);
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
                    return Validator::isInteger($value) || $value == PublicationCategoryMapper::UNCATEGORIZED_ID;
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
            new Parameter(
                'featured',
                null,
                function ($value) {
                    return Validator::isInteger($value) || is_null($value);
                },
                true,
                function ($value) {
                    return Validator::isInteger($value) ? (int) $value : null;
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
         * @var string $title
         * @var int $featured
         * @var string[] $ignoreSlugs
         */
        $page = $expectedParameters->getValue('page');
        $perPage = $expectedParameters->getValue('per_page');
        $category = $expectedParameters->getValue('category');
        $status = $expectedParameters->getValue('status');
        $title = $expectedParameters->getValue('title');
        $featured = $expectedParameters->getValue('featured');
        $ignoreSlugs = $expectedParameters->getValue('ignoreSlugs');
        //El aleatorio lo pide esta ruta (listing.js) y llega a _all() como argumento: el método no lee la petición.
        $random = $request->getQueryParam('random', null) === 'yes';

        $ignoreStatus = $status === 'ANY';
        $status = $status === 'ANY' ? null : $status;
        $currentUser = getLoggedFrameworkUser();
        [$status, $ignoreStatus] = self::publicStatusFilter($status, $ignoreStatus, $currentUser !== null ? (int) $currentUser->type : null);
        //Lo que no está activo solo se ve en la propia organización; sin ella, nada (pendientes.md 380). Lo activo, igual.
        //Con Organizaciones apagado la organización no acota (P384 a): decide el permiso de borradores.
        $organizationScope = $currentUser !== null && OrganizationsRoutes::enabled() && !in_array((int) $currentUser->type, PublicationMapper::CAN_VIEW_ALL)
            ? ($currentUser->organization !== null ? (int) $currentUser->organization : -1)
            : null;

        if (self::ENABLE_CACHE) {

            //=================Definir política de cache=================//

            //Datos para la verificación
            $currentLang = Config::get_lang();
            $activesByDateIDs = PublicationMapper::activesByDateIDs();
            $lastModifiedElement = PublicationMapper::lastModifiedElement(true);
            //El sello del mapper puede no venir hidratado: sin la guarda, getTimestamp() sobre
            //una cadena es un fatal. El constructor no devuelve false; createFromFormat sí.
            $lastModification = new \DateTime('1990-01-01 00:00:00');
            if ($lastModifiedElement !== null) {
                $lastModified = $lastModifiedElement->updatedAt ?? $lastModifiedElement->createdAt;
                if ($lastModified instanceof \DateTime) {
                    $lastModification = $lastModified;
                }
            }
            $checksum = self::listCacheChecksum(
                $currentLang,
                $page,
                $perPage,
                $category,
                $status,
                $ignoreStatus,
                $title,
                $featured,
                $ignoreSlugs,
                $random,
                sha1($activesByDateIDs . ':' . $lastModification->getTimestamp()),
                $organizationScope
            );

            //Validar cacheo por cabeceras
            $headersAndStatus = generateCachingHeadersAndStatus($request, $lastModification, $checksum);
            foreach ($headersAndStatus['headers'] as $header => $value) {
                $response = $response->withHeader($header, $value);
            }
            $response = $response->withStatus($headersAndStatus['status']);
            $shouldBeRecached = $response->getStatusCode() == 200; //La información cambió o debe ser actualizada
            $hasCache = false;

            //Verificar si ya hay archivos estáticos generados para esta petición
            if ($shouldBeRecached) {
                $cacheHandler = new CacheControllersManager(self::class, 'all', 3600 * 24 * 7 * 4);
                $cacheCriteries = new CacheControllersCriteries([
                    new CacheControllersCritery('checksum', $checksum),
                ]);
                $hasCache = $cacheHandler->setCriteries($cacheCriteries)->process()->hasCachedData();
            }

            //=================Fin de política de cache=================//

            $sourceData = self::RESPONSE_SOURCE_NORMAL_RESULT;

            if ($shouldBeRecached) {

                if (!$hasCache) {

                    $result = self::_all($page, $perPage, $category, $status, $featured, $title, $ignoreStatus, false, $ignoreSlugs, $organizationScope, $random);
                    $response = $response->withJson($result);

                    //Definir respuesta para la generación del archivo estático
                    $cacheHandler->setDataCache(json_encode($result, \JSON_THROW_ON_ERROR), CacheControllersManager::CONTENT_TYPE_JSON);

                } else {
                    $response = $response
                        ->withHeader('Content-Type', $cacheHandler->getContentType())
                        ->write($cacheHandler->getCachedData(false));
                    $sourceData = self::RESPONSE_SOURCE_STATIC_CACHE;
                }

            }

        } else {

            $sourceData = self::RESPONSE_SOURCE_NORMAL_RESULT;
            $result = self::_all($page, $perPage, $category, $status, $featured, $title, $ignoreStatus, false, $ignoreSlugs, $organizationScope, $random);
            $response = $response->withJson($result);

        }

        $response = $response->withHeader('PCSPHP-Response-Source', $sourceData);

        return $response;

    }

    /**
     * Lo que el listado del panel nunca enseña: lo eliminado. Lo comparten dataTables() y las herramientas del asistente
     * (Publications\PublicationsMcp): una pieza que solo cambie en un lado le enseñaría al asistente lo que el
     * listado esconde.
     *
     * @return string Una condición del WHERE
     */
    public static function listWhereString(): string
    {
        $table = PublicationMapper::TABLE;
        $inactive = PublicationMapper::INACTIVE;
        return "{$table}.status != {$inactive}";
    }

    /**
     * Las publicaciones que el listado del panel le enseña a un usuario, sobre los campos de fieldsToSelect(): la
     * organización y la autoría. Lo comparten dataTables() y las herramientas del asistente, por el mismo motivo que
     * listWhereString().
     *
     * @param UserDataPackage $currentUser
     * @return HavingItem[]
     */
    public static function listHavingItems(UserDataPackage $currentUser): array
    {
        $currentUserID = $currentUser->id;
        $currentUserType = $currentUser->type;
        $currentOrganizationMapper = $currentUser->organizationMapper;
        $organizationAdmin = $currentOrganizationMapper !== null && is_object($currentOrganizationMapper) ? $currentOrganizationMapper->administrator : null;
        //POR MARCADOR: los dos valores son de SESION o de lista blanca, y ahora ademas viajan
        //como dato. Ver T163.
        $havingItems = [];

        //Restricciones según organización (a menos que pueda verlas todas por PublicationMapper::CAN_VIEW_ALL)
        if (!in_array($currentUserType, PublicationMapper::CAN_VIEW_ALL)) {

            if (!OrganizationsRoutes::enabled()) {

                //Con Organizaciones apagado la organización no acota (P384 a): solo SOLO_PROPIAS, si el proyecto lo activa.
                if (self::SOLO_PROPIAS) {
                    $havingItems[] = new HavingItem('createdBy', HavingItem::EQUAL_OPERATOR, $currentUserID, HavingItem::AND_OPERATOR);
                }
            } elseif ($currentOrganizationMapper !== null && (int) $currentUserType === UsersModel::TYPE_USER_ADMIN_ORG && !OrganizationAdministration::administersOwnOrganization($currentUser)) {

                //El administrador de organización ve las de su organización solo si es su encargado y no es la general (P426).
                $havingItems[] = new HavingItem('createdBy', HavingItem::EQUAL_OPERATOR, $currentUserID, HavingItem::AND_OPERATOR);
            } elseif ($currentOrganizationMapper !== null) {

                //Ver solo las de su organización
                $havingItems[] = new HavingItem('organizationID', HavingItem::EQUAL_OPERATOR, $currentOrganizationMapper->id, HavingItem::AND_OPERATOR);

                if (($organizationAdmin->id ?? null) !== $currentUserID && self::SOLO_PROPIAS) {
                    $havingItems[] = new HavingItem('createdBy', HavingItem::EQUAL_OPERATOR, $currentUserID, HavingItem::AND_OPERATOR);
                }
            } else {
                //Sin organización no hay de cuál ver: falla cerrada, ninguna fila (pendientes.md 379.2). Nunca sin filtro.
                $havingItems[] = new HavingItem('organizationID', HavingItem::EQUAL_OPERATOR, -1, HavingItem::AND_OPERATOR);
            }

        }

        return $havingItems;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTables(Request $request, Response $response)
    {

        //Lista blanca sobre `VISIBILITIES`, que enumera las cuatro declaradas. Ver T155 y T163.
        $visibility = $request->getQueryParam('visibility', null);
        $visibility = Validator::isInteger($visibility)
            && array_key_exists((int) $visibility, PublicationMapper::VISIBILITIES)
            ? (int) $visibility
            : null;

        $whereString = null;
        $table = PublicationMapper::TABLE;

        $where = [
            self::listWhereString(),
        ];
        $havingItems = self::listHavingItems(getLoggedFrameworkUserOrFail());

        if ($visibility !== null) {
            $havingItems[] = new HavingItem('visibility', HavingItem::EQUAL_OPERATOR, $visibility, HavingItem::AND_OPERATOR);
        }

        $havingSegment = count($havingItems) > 0 ? new HavingSegment($havingItems) : null;

        if (!empty($where)) {
            $whereString = trim(implode(' ', $where));
        }

        $selectFields = PublicationMapper::fieldsToSelect();

        //Por POSICIÓN, como las columnas de la vista. La del título busca también por número y por categoría, que ya no
        //tienen columna propia (P123: el número sigue buscándose).
        $columnsOrder = [
            ['title', "{$table}.id", 'categoryName'],
            'visibilityText',
            'publicDateFormat',
            'authorName',
            'visits',
            'featuredDisplay',
        ];

        $customOrder = [
            "{$table}.id" => 'DESC',
            'createdAt' => 'DESC',
            'updatedAt' => 'DESC',
            'authorName' => 'DESC',
            'categoryName' => 'DESC',
            'featuredDisplay' => 'DESC',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([

            'where_string' => $whereString,
            'having_segment' => $havingSegment,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'custom_order' => $customOrder,
            'mapper' => new PublicationMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {

                $mapper = PublicationMapper::objectToMapper($e);
                //Null solo si al SELECT le faltara una columna: la fila se salta (un [] metería una fila vacía).
                if ($mapper === null) {
                    return null;
                }

                $hasEdit = self::allowedRoute('forms-edit', ['id' => $e->id]);
                $hasDelete = self::allowedRoute('actions-delete', ['id' => $e->id]);
                $hasPreview = PublicationsPublicController::allowedRoute('single', ['slug' => $mapper->getSlug()]);
                $editLink = $hasEdit ? self::routeName('forms-edit', ['id' => $e->id]) : '';

                $menu = [];
                if ($hasPreview) {
                    $menu[] = RowActions::action(__(self::LANG_GROUP, 'Ver en el sitio'), PublicationsPublicController::routeName('single', ['slug' => $mapper->getSlug()]), 'external alternate', [
                        'target' => '_blank',
                        'rel' => 'noopener',
                    ]);
                }
                if ($hasDelete) {
                    $deleteLink = self::routeName('actions-delete', ['id' => $mapper->id]);
                    //Los atributos que espera delete-config.js, que sigue siendo quien borra.
                    $menu[] = RowActions::delete(__(self::LANG_GROUP, 'Eliminar'), $deleteLink, __(self::LANG_GROUP, '¿Seguro de eliminar el elemento?'), [
                        'delete-publication-button' => '',
                        'data-route' => $deleteLink,
                    ]);
                }
                $direct = $hasEdit ? RowActions::action(__(self::LANG_GROUP, 'Editar'), $editLink, 'edit') : null;

                $tagColor = PublicationMapper::VISIBILITIES_COLORS[$e->visibility];
                $title = mb_strlen($e->title) <= 54 ? $e->title : mb_substr($e->title, 0, 51) . '...';
                $titleHTML = $hasEdit ? '<a href="' . escape_html($editLink) . '">' . escape_html($title) . '</a>' : escape_html($title);

                $columns = [];
                $columns[] = $titleHTML . '<br><span class="ui small grey text">' . escape_html($e->categoryName) . '</span>';
                $columns[] = StatusLabel::html($e->visibilityText, $tagColor);
                $columns[] = $e->publicDateFormat;
                $columns[] = escape_html($e->authorName);
                $columns[] = $e->visits;
                $columns[] = $e->featuredDisplay;
                $columns[] = RowActions::cell($direct, $menu);
                return $columns;
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * La clave de caché del listado, con el estado ya filtrado por publicStatusFilter().
     *
     * @param string $lang
     * @param int $page
     * @param int $perPage
     * @param int|null $category
     * @param int|null $status
     * @param bool $ignoreStatus
     * @param string|null $title
     * @param int|null $featured
     * @param string[] $ignoreSlugs
     * @param bool $random
     * @param string $dataStamp
     * @param int|null $organizationScope La organización que acota lo no activo: dos usuarios de distinta no comparten respuesta
     * @return string
     */
    protected static function listCacheChecksum(string $lang, int $page, int $perPage, ?int $category, ?int $status, bool $ignoreStatus, ?string $title, ?int $featured, array $ignoreSlugs, bool $random, string $dataStamp, ?int $organizationScope = null): string
    {
        //TODO LO QUE CAMBIA LA RESPUESTA ENTRA EN LA CLAVE, también `ignoreStatus`: si no, un anónimo recibe lo de otro.
        //serialize() y no JSON: el título de una visita puede no ser UTF-8, y la clave tiene que salir igual.
        return sha1(serialize([$lang, $page, $perPage, $category, $status, $ignoreStatus, $title, $featured, array_values($ignoreSlugs), $random, $dataStamp, $organizationScope]));
    }

    /**
     * El estado que puede pedir quien consulta el listado. Sin permiso de borradores, el pedido no
     * cuenta y se aplica ACTIVE, con el mismo criterio que singleView().
     *
     * @param int|null $status
     * @param bool $ignoreStatus
     * @param int|null $userType Tipo del usuario con sesión, o null sin sesión
     * @return array{0:int|null,1:bool}
     */
    protected static function publicStatusFilter(?int $status, bool $ignoreStatus, ?int $userType): array
    {
        //La ruta es pública: el `status` de la petición solo cuenta con permiso de borradores.
        if ($userType === null || !in_array($userType, PublicationMapper::CAN_VIEW_DRAFT, true)) {
            return [null, false];
        }
        return [$status, $ignoreStatus];
    }

    /**
     * Validador de la carpeta de subidas (protected-files.php): sin sesión, solo los archivos de una publicación visible
     * al público; con sesión, además los de la que el usuario puede previsualizar o editar, y lo que no es de ninguna si
     * no es privado (lo privado sin publicación, solo CAN_VIEW_ALL).
     *
     * @param Request $request
     * @param string $filePath Ruta real del archivo pedido
     * @return bool
     */
    public static function uploadedFileValidator(Request $request, string $filePath): bool
    {
        $publicationsDir = append_to_path_system(get_config('upload_dir'), self::UPLOAD_DIR);
        $findByFolder = function (string $folder): ?PublicationMapper {
            return PublicationMapper::getBy($folder, 'folder', true);
        };
        //Con sesión es la que index.php aceptó: un token firmado pero revocado, o de un usuario inactivo, no deja usuario y
        //vale como sin sesión (sin esto, allowedRoute() concedía sin usuario).
        if (SessionToken::isActiveSession((string) SessionToken::getJWTReceived()) && getLoggedFrameworkUser() !== null) {
            //Con sesión, lo de una publicación no pública solo a quien puede verla (pendientes.md 382). Lo PRIVADO que no
            //es de ninguna (raíz, carpetas huérfanas, datos antiguos), falla cerrada: solo CAN_VIEW_ALL.
            $publication = self::publicationOfFile($filePath, $publicationsDir, $findByFolder);
            if ($publication === null) {
                $currentUser = getLoggedFrameworkUser();
                return !str_ends_with($filePath, \PiecesPHP\Core\Statics\ProtectedUploads::suffix())
                    || ($currentUser !== null && in_array((int) $currentUser->type, PublicationMapper::CAN_VIEW_ALL));
            }
            //Los archivos de una eliminada no se sirven a nadie (P380).
            if ((int) $publication->status === PublicationMapper::INACTIVE) {
                return false;
            }
            return $publication->isVisibleToPublic() || PublicationMapper::canBePreviewedBy(
                $publication,
                getLoggedFrameworkUser(),
                $publication->status == PublicationMapper::ACTIVE && $publication->isActiveByDates()
                //Quien puede editarla (el autor de otra organización, por ejemplo) ve sus archivos en el formulario.
            ) || self::allowedRoute('forms-edit', ['id' => $publication->id]);
        }
        return self::publicFileIsServable($filePath, $publicationsDir, $findByFolder);
    }

    /**
     * Pone las subidas de la publicación en la visibilidad que le toca: con su nombre real si se ve sin sesión (las sirve
     * el servidor web directamente) y con el sufijo de lo privado si no (las sirve PHP tras validar). Cubre su carpeta y,
     * además, lo que referencia fuera de ella dentro de publications/ (imágenes de todos los idiomas y adjuntos).
     *
     * @param PublicationMapper $publication
     * @param bool|null $visible Si ya se sabe (el cambio de una aprobación aún sin guardar); si no, isVisibleToPublic()
     * @return array{renamed: int, unchanged: int, conflicts: string[], failed: string[]}
     */
    public static function syncUploadsVisibility(PublicationMapper $publication, ?bool $visible = null): array
    {
        $visible ??= $publication->isVisibleToPublic();
        $publicationsDir = append_to_path_system((string) get_config('upload_dir'), self::UPLOAD_DIR);
        $report = ['renamed' => 0, 'unchanged' => 0, 'conflicts' => [], 'failed' => []];
        $folder = is_string($publication->folder) ? trim($publication->folder) : '';
        $folderDir = null;
        if ($folder !== '' && !str_contains($folder, '..') && !str_contains($folder, '/') && !str_contains($folder, '\\')) {
            $folderDir = append_to_path_system($publicationsDir, $folder);
            $report = \PiecesPHP\Core\Statics\ProtectedUploads::setFolderVisibility($folderDir, $visible);
        }
        $outside = array_filter(self::referencedUploads($publication), function (string $path) use ($folderDir): bool {
            return $folderDir === null || !str_starts_with($path, $folderDir . \DIRECTORY_SEPARATOR);
        });
        $loose = \PiecesPHP\Core\Statics\ProtectedUploads::setFilesVisibility($outside, $publicationsDir, $visible);
        $report['renamed'] += $loose['renamed'];
        $report['unchanged'] += $loose['unchanged'];
        $report['conflicts'] = array_merge($report['conflicts'], $loose['conflicts']);
        $report['failed'] = array_merge($report['failed'], $loose['failed']);
        if ($report['conflicts'] !== [] || $report['failed'] !== []) {
            log_exception(new \RuntimeException("publications: las subidas de la publicación {$publication->id} no cambiaron del todo de visibilidad: "
                . count($report['conflicts']) . ' conflicto(s) y ' . count($report['failed']) . ' fallo(s).'));
        }
        return $report;
    }

    /**
     * Las rutas en disco, por su nombre público, de lo que la publicación referencia: sus imágenes en todos los
     * idiomas y los archivos de sus adjuntos.
     *
     * @param PublicationMapper $publication
     * @return string[]
     */
    protected static function referencedUploads(PublicationMapper $publication): array
    {
        $references = [];
        foreach (['mainImage', 'thumbImage', 'ogImage'] as $property) {
            $references[] = $publication->$property;
            foreach ((array) ($publication->langData ?? []) as $data) {
                $references[] = is_object($data) ? ($data->$property ?? null) : null;
            }
        }
        if ($publication->id !== null) {
            foreach (AttachmentPublicationMapper::allBy('publication', $publication->id, true) as $attachment) {
                $references[] = $attachment instanceof AttachmentPublicationMapper ? $attachment->fileLocation : null;
            }
        }
        $paths = [];
        foreach ($references as $reference) {
            if (is_string($reference) && trim($reference) !== '') {
                $paths[] = basepath(ltrim($reference, '/'));
            }
        }
        return array_values(array_unique($paths));
    }

    /**
     * Para el cron: sincroniza las carpetas de todas las publicaciones ACTIVE, que son las que cambian de visibilidad
     * con la fecha (startDate y endDate). Las demás cambian al editarlas o al resolver su aprobación.
     *
     * @return array{publications: int, renamed: int, conflicts: int, failed: int}
     */
    public static function syncAllUploadsVisibility(): array
    {
        $summary = ['publications' => 0, 'renamed' => 0, 'conflicts' => 0, 'failed' => 0];
        $model = (new PublicationMapper())->getModel();
        $model->select('id')->where(['status' => PublicationMapper::ACTIVE])->execute();
        $rows = $model->result();
        foreach (is_array($rows) ? $rows : [] as $row) {
            $report = self::syncUploadsVisibility(new PublicationMapper((int) $row->id));
            $summary['publications']++;
            $summary['renamed'] += $report['renamed'];
            $summary['conflicts'] += count($report['conflicts']);
            $summary['failed'] += count($report['failed']);
        }
        return $summary;
    }

    /**
     * Sin sesión: el archivo se sirve si la carpeta de su primer segmento es de una publicación visible.
     *
     * @param string $filePath Ruta real del archivo pedido
     * @param string $publicationsDir Carpeta de subidas de publicaciones
     * @param callable(string): (PublicationMapper|null) $findByFolder
     * @return bool
     */
    protected static function publicFileIsServable(string $filePath, string $publicationsDir, callable $findByFolder): bool
    {
        //FALLA CERRADO: lo que no se pueda atribuir a una publicación visible no se sirve sin sesión.
        $publication = self::publicationOfFile($filePath, $publicationsDir, $findByFolder);
        return $publication instanceof PublicationMapper && $publication->isVisibleToPublic();
    }

    /**
     * La publicación de un archivo: la de la carpeta de su primer segmento bajo publications/. Null si está fuera, en la
     * raíz o en una carpeta que no es de ninguna.
     *
     * @param string $filePath Ruta real del archivo pedido
     * @param string $publicationsDir Carpeta de subidas de publicaciones
     * @param callable(string): (PublicationMapper|null) $findByFolder
     * @return PublicationMapper|null
     */
    protected static function publicationOfFile(string $filePath, string $publicationsDir, callable $findByFolder): ?PublicationMapper
    {
        $base = realpath($publicationsDir);
        if ($base === false) {
            return null;
        }
        $base = rtrim($base, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR;
        if (mb_strpos($filePath, $base) !== 0) {
            return null;
        }
        //Un archivo suelto en la raíz no está en la carpeta de ninguna publicación.
        $segments = explode(\DIRECTORY_SEPARATOR, mb_substr($filePath, mb_strlen($base)));
        if (count($segments) < 2 || $segments[0] === '') {
            return null;
        }
        $publication = $findByFolder($segments[0]);
        return $publication instanceof PublicationMapper ? $publication : null;
    }

    /**
     * @param int $page =1
     * @param int $perPage =10
     * @param int $category =null
     * @param int $status =PublicationMapper::ACTIVE
     * @param int $featured =null
     * @param string $title =null
     * @param bool $ignoreStatus =false
     * @param bool $ignoreDateLimit =false
     * @param string[] $ignoreSlugs =[]
     * @param int|null $nonActiveOrganization =null Si viene, lo que no está activo solo sale de esa organización
     * @param bool $random =false Orden aleatorio en vez del de preferencia
     * @param bool $withItemHTML =true Con false, parsedElements() trae cadenas vacías: no se pinta la vista de cada una. elements() no cambia
     * @return PaginationResult
     */
    public static function _all(
        ?int $page = null,
        ?int $perPage = null,
        ?int $category = null,
        ?int $status = null,
        ?int $featured = null,
        ?string $title = null,
        bool $ignoreStatus = false,
        bool $ignoreDateLimit = false,
        array $ignoreSlugs = [],
        ?int $nonActiveOrganization = null,
        bool $random = false,
        bool $withItemHTML = true
    ) {
        $page ??= 1;
        $perPage ??= 10;
        $status ??= PublicationMapper::ACTIVE;

        $table = PublicationMapper::TABLE;
        $fields = PublicationMapper::fieldsToSelect();
        //str_contains, no mb_strpos: array_filter evalúa por veracidad y la posición 0 es falsa.
        $validateSystemApprovals = SystemApprovalsRoutes::enabled() && !empty(array_filter($fields, fn ($e) => str_contains((string) $e, 'systemApprovalStatus')));

        $whereString = null;
        $where = [];
        $havingString = null;
        $having = [];
        $and = 'AND';

        if ($category !== null) {

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.category = {$category}";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        if (!$ignoreStatus) {

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.status = {$status}";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        //Lo eliminado no sale en ningún listado, tampoco con status=0 o ANY (P380).
        $deleted = PublicationMapper::INACTIVE;
        $beforeOperator = !empty($where) ? $and : '';
        $where[] = "{$beforeOperator} ({$table}.status != {$deleted})";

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

        if ($title !== null) {

            $beforeOperator = !empty($where) ? $and : '';
            $titleField = PublicationMapper::fieldCurrentLangForSQL('title');
            //Lo que no es UTF-8 no casa con nada, sin depender de cómo lo lea el motor.
            $critery = '0 = 1';
            if (mb_check_encoding($title, 'UTF-8')) {
                //Valor de la petición: va por marcador, con %, _ y | escapados con | y ESCAPE '|' (como Region): se leen como texto.
                //La columna y su JSON son utf8mb4_bin: el cotejo iguala mayúsculas y tildes. Sin CONVERT, una tabla utf8mb3 daría error.
                $critery = "CONVERT({$titleField} USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :title ESCAPE '|'";
                $boundValues[':title'] = '%' . str_replace(['|', '%', '_'], ['||', '|%', '|_'], $title) . '%';
            }
            $where[] = "{$beforeOperator} ({$critery})";

        }

        if ($featured !== null) {

            $beforeOperator = !empty($where) ? $and : '';
            $critery = "{$table}.featured = {$featured}";
            $where[] = "{$beforeOperator} ({$critery})";

        }

        if ($validateSystemApprovals) {
            $approved = SystemApprovalsMapper::STATUS_APPROVED;
            $beforeOperator = !empty($having) ? $and : '';
            $critery = "systemApprovalStatus = '{$approved}'";
            $having[] = "{$beforeOperator} ({$critery})";
        }

        if ($nonActiveOrganization !== null) {
            $active = PublicationMapper::ACTIVE;
            $beforeOperator = !empty($having) ? $and : '';
            $critery = "{$table}.status = {$active} OR organizationID = {$nonActiveOrganization}";
            $having[] = "{$beforeOperator} ({$critery})";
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

        //Verificar idiomas
        $showAlways = false; //Define si se muestra siempre aunque no tenga traducción
        $currentLang = Config::get_lang();

        if (!$showAlways) {
            $beforeOperator = !empty($where) ? $and : '';
            $critery = "JSON_UNQUOTE(JSON_EXTRACT({$table}.meta, '$.langData.{$currentLang}')) IS NOT NULL || " . PublicationMapper::baseLangForSQL() . " = '{$currentLang}'";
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

        $sqlCount = "SELECT COUNT(subQuery.id) AS total FROM ({$sqlSelect}) " . 'AS subQuery';

        $orderBy = $random ? ['RAND()'] : PublicationMapper::ORDER_BY_PREFERENCE;
        $sqlSelect .= " ORDER BY " . implode(', ', $orderBy);

        $pageQuery = new PageQuery($sqlSelect, $sqlCount, $page, $perPage, 'total', $boundValues);

        $parser = function ($element) use ($withItemHTML) {
            if (!$withItemHTML) {
                return '';
            }
            $element = PublicationMapper::objectToMapper($element);
            if ($element === null) {
                return '';
            }
            $element = mb_convert_encoding(PublicationsPublicController::view('public/util/item', [
                'element' => $element,
            ], false, false), 'UTF-8');
            return $element;
        };
        $each = function ($element) {
            $mapper = PublicationMapper::objectToMapper($element);
            if ($mapper === null) {
                return $element;
            }
            //Sin páginas públicas (public_area 'headless' o false) la publicación no tiene página: enlace vacío (P399).
            $element->link = PublicationsPublicController::routeName('single', ['slug' => $mapper->getSlug()], true);
            $excerpt = $mapper->excerpt(253);
            $excerptAlt = $mapper->excerpt(102);
            $element->excerpt = mb_strpos($excerpt, '...') ? $excerpt : $excerpt . '...';
            $element->excerptAlt = mb_strpos($excerptAlt, '...') ? $excerptAlt : $excerptAlt . '...';
            unset($element->author);
            unset($element->visits);
            unset($element->folder);
            unset($element->id);
            unset($element->idPadding);
            unset($element->isActiveByDate);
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
                    $publication = PublicationMapper::getBy($id, 'id');
                    //Lo inexistente y lo eliminado no se deciden aquí: el método responde 404 (P380, H489).
                    $publication = $publication !== null && (int) $publication->status !== PublicationMapper::INACTIVE ? $publication : null;

                    if ($publication !== null) {

                        $createdByID = (int) $publication->createdBy;
                        $authorID = (int) $publication->author;
                        //El encargado, de cualquier tipo con acceso a estas rutas; la organización general no cuenta.
                        $allowByOrg = OrganizationAdministration::administersCreatorOf($publication->createdBy, $currentUser, false);

                        //Figurar como autor concede mientras se siga siendo de un tipo de autor (un autor que pasa a otro tipo, no).
                        $allow = $createdByID == $currentUserID || ($authorID == $currentUserID && in_array((int) $currentUserType, self::authorTypes(), true));

                        if (in_array($currentUserType, PublicationMapper::CAN_DELETE_ALL) || $allowByOrg) {
                            $allow = true;
                        }

                    }

                } elseif ($name == 'forms-edit') {

                    $id = ($getParam)('id');
                    $id = $id === null ? null : (Validator::isInteger($id) ? (int) $id : -1);
                    $publication = PublicationMapper::getBy($id, 'id');
                    //Lo inexistente y lo eliminado no se deciden aquí: el método responde 404 (P380, H489).
                    $publication = $publication !== null && (int) $publication->status !== PublicationMapper::INACTIVE ? $publication : null;

                    if ($publication !== null) {

                        $createdByID = (int) $publication->createdBy;
                        $authorID = (int) $publication->author;
                        //El encargado, de cualquier tipo con acceso a estas rutas; la organización general no cuenta.
                        $allowByOrg = OrganizationAdministration::administersCreatorOf($publication->createdBy, $currentUser, false);

                        //Figurar como autor concede mientras se siga siendo de un tipo de autor (un autor que pasa a otro tipo, no).
                        $allow = $createdByID == $currentUserID || ($authorID == $currentUserID && in_array((int) $currentUserType, self::authorTypes(), true));

                        if (in_array($currentUserType, PublicationMapper::CAN_EDIT_ALL) || $allowByOrg) {
                            $allow = true;
                        }

                    }

                }

            }

        }

        return $allow;
    }

    /**
     * Los anexos del envío. Con ellos apagados (PublicationMapper::WITH_ATTACHMENTS) no cuenta ninguno, ni altas ni bajas:
     * lo que el formulario no ofrece tampoco se guarda si llega por POST.
     *
     * @param bool $enabled
     * @return AttachmentsPayload
     */
    public static function attachmentsPayload(bool $enabled = PublicationMapper::WITH_ATTACHMENTS): AttachmentsPayload
    {
        return $enabled ? new AttachmentsPayload('attachments') : new AttachmentsPayload('attachments', [], []);
    }

    /**
     * El autor que se asigna a una publicación, antes de tocar nada. Ser autor concede editarla y borrarla (_allowedRoute),
     * así que solo vale un usuario activo de authorTypes() y, si quien guarda no puede editar todas y Organizaciones está
     * encendido, de la organización de quien guarda: la misma que acota el selector (P431 2 a). El mensaje no dice qué
     * falló.
     *
     * @param int $authorID
     * @return void
     * @throws SafeException
     */
    public static function assertValidAuthor(int $authorID): void
    {
        $author = UsersModel::getBy($authorID, 'id');
        $valid = $author !== null && in_array((int) $author->type, self::authorTypes(), true) && !in_array((int) $author->status, self::AUTHOR_EXCLUDED_STATUSES, true);
        $saver = getLoggedFrameworkUserOrFail();
        if ($valid && OrganizationsRoutes::enabled() && !in_array((int) $saver->type, PublicationMapper::CAN_EDIT_ALL)) {
            $organizationOf = fn ($organization): ?int => is_numeric($organization) ? (int) $organization : null;
            //Sin organización no hay a quién ofrecer: el selector filtra «organization = NULL», que no casa con nadie.
            $valid = $organizationOf($saver->organization) !== null && $organizationOf($author->organization) === $organizationOf($saver->organization);
        }
        if (!$valid) {
            throw new SafeException(__(self::LANG_GROUP, 'El autor elegido no es válido para esta publicación.'));
        }
    }

    public static function pathFrontPublicationsAdapter()
    {
        return PublicationsRoutes::staticRoute('js/PublicationsAdapter.js');
    }

    /**
     * @param string $nameOnFiles
     * @param string $folder
     * @param string $currentRoute
     * @param array $allowedTypes
     * @param bool $setNameByInput
     * @param string $name
     * @param string $suffixName
     * @return string
     * @throws \Exception
     */
    protected static function handlerUpload(?string $nameOnFiles, string $folder, ?string $currentRoute = null, ?array $allowedTypes = null, bool $setNameByInput = true, ?string $name = null, string $suffixName = '')
    {
        try {
            //Dentro de store(), lo subido queda en su cuenta; fuera, el anterior se borra al momento.
            return FormUploadHandler::current(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE_MULTIPLE)
                ->upload($nameOnFiles, $folder, $currentRoute, $allowedTypes ?? [FileValidator::TYPE_ALL_IMAGES], $setNameByInput, $name, $suffixName);
        } catch (FormUploadRejectedException $e) {
            throw new SafeException($e->getMessage());
        }
    }

    /**
     * Lo que comprueba la subida antes de mover, sin mover nada. Sin archivo en el campo, no hace nada.
     *
     * @param string $nameOnFiles El campo en $_FILES
     * @param array $allowedTypes Los mismos que pasa su handlerUpload()
     * @return void
     * @throws SafeException Con el mensaje que daría la subida
     */
    protected static function validateUploadOrFail(string $nameOnFiles, array $allowedTypes): void
    {
        try {
            //RETORNO-IGNORADO: si llegó o no lo dice received(); aquí solo importa que, si llega, valga.
            FormUploadHandler::forModule(self::UPLOAD_DIR, FormUploadHandler::MODE_PRIVATE_MULTIPLE)->check($nameOnFiles, $allowedTypes);
        } catch (FormUploadRejectedException $e) {
            //Un tipo no permitido es culpa de quien sube: se le explica, y no es un error interno que registrar.
            /** @var FormUploadRejectedException $e */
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

        //Permisos. El administrador de organización está en lista, edición y borrado, no en creación: edita y borra lo de
        //su organización si es su encargado (P426; lo decide _allowedRoute).
        $list = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
            UsersModel::TYPE_USER_INSTITUCIONAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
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
            UsersModel::TYPE_USER_ADMIN_ORG,
        ];
        $deletion = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_COMUNICACIONES,
            UsersModel::TYPE_USER_INSTITUCIONAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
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
            new Route( //Selector de autor: los tipos que pueden ser autor, solo su nombre
                "{$startRoute}/author-search[/]",
                $classname . ':authorSearch',
                self::$baseRouteName . '-author-search',
                'GET',
                true,
                null,
                $edition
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
