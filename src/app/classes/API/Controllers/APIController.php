<?php

/**
 * APIController.php
 */

namespace API\Controllers;

use API\Adapters\APIExternalAdapterExample;
use API\APILang;
use API\APIRoutes;
use EventsLog\Mappers\LogsMapper;
use News\Controllers\NewsCategoryController;
use News\Controllers\NewsController;
use News\Mappers\NewsMapper;
use Organizations\Controllers\OrganizationsController;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\AI\AICapabilityRegistry;
use PiecesPHP\AI\AIGateway;
use PiecesPHP\AI\AITranslator;
use PiecesPHP\AI\AIUnavailableException;
use PiecesPHP\App\Locations\Mappers\CountryMapper;
use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\Core\BaseHashEncryption;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Http\Utf8InputMiddleware;
use PiecesPHP\Core\Mailer;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException;
use PiecesPHP\Core\Utilities\ReturnTypes\Operation;
use PiecesPHP\Core\Utilities\ReturnTypes\ResultOperations;
use PiecesPHP\Core\Validation\Parameters\Exceptions\MissingRequiredParameterException;
use PiecesPHP\Core\Validation\Parameters\Parameter;
use PiecesPHP\Core\Validation\Parameters\Parameters;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\LocalizationSystem\Packages\JSONTranslationsPackage;
use PiecesPHP\LocalizationSystem\Util\DynamicTranslationsHelper;
use PiecesPHP\MailCatalog\Definitions\ApiUserCreatedMail;
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\Terminal\CronJobTask;
use PiecesPHP\Terminal\TaskRunMapper;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Authentication\RespondFirst;
use PiecesPHP\UserSystem\Controllers\AvatarController;
use PiecesPHP\UserSystem\Controllers\RecoveryPasswordController;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\AvatarModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Controllers\PublicationsCategoryController;
use Publications\Controllers\PublicationsController;
use Publications\Mappers\PublicationCategoryMapper;
use Publications\Mappers\PublicationMapper;
use ReportsManage\Queries\ReportsManageQueries;

/**
 * APIController.
 *
 * @package     API\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2023
 */
class APIController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'api';
    /**
     * @var string
     */
    protected static $baseRouteName = 'api-admin';
    /**
     * @var string
     */
    protected static $title = 'API';

    /**
     * @var HelperController
     */
    protected $helpController = null;

    const LANG_GROUP = APILang::LANG_GROUP;

    /**
     * La opción con los tipos de usuario que pueden traducir con IA (P208 b): se cambia en Configuración › IA.
     */
    const TRANSLATION_AI_USER_TYPES_CONFIG = 'translationAIUserTypes';

    //Topes de TODO lo guardado de las traducciones dinámicas (volcado + pendiente + lo nuevo): lo carga cada petición del
    //sitio. Medido en los clones con lang-group (2026-12-09): como mucho 16 grupos, 54 claves por grupo y 69 KB.
    private const DYNAMIC_KEYS_MAX_PER_LANG_GROUP = 500;
    private const DYNAMIC_GROUPS_MAX_PER_LANG = 100;
    private const DYNAMIC_KEYS_MAX_PER_LANG = 5000;
    private const DYNAMIC_STORED_MAX_BYTES = 2 * 1024 * 1024;

    public function __construct()
    {
        parent::__construct();

        self::$title = __(self::LANG_GROUP, self::$title);

        set_title(self::$title);

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function publications(Request $request, Response $response)
    {

        $context = $request->getAttribute('context');
        $actionType = $request->getAttribute('actionType');
        $method = mb_strtoupper($request->getMethod());

        if ($context == 'publications') {

            if ($actionType == 'list') {

                if ($method !== 'GET') {
                    throw new NotFoundException($request, $response);
                }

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
                        'perPage',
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

                $page = $expectedParameters->getValue('page');
                $perPage = $expectedParameters->getValue('perPage');
                $category = $expectedParameters->getValue('category');
                $title = $expectedParameters->getValue('title');
                /**
                 * @var int $page
                 * @var int $perPage
                 * @var int $category
                 * @var string $title
                 */

                $controller = new PublicationsController();
                $all = $controller->_all($page, $perPage, $category, null, null, $title);

                $response = $response->withJson($all);

            } elseif ($actionType == 'detail') {

                if ($method !== 'GET') {
                    throw new NotFoundException($request, $response);
                }

                $expectedParameters = new Parameters([
                    new Parameter(
                        'id',
                        null,
                        function ($value) {
                            return Validator::isInteger($value);
                        },
                        false,
                        function ($value) {
                            return (int) $value;
                        }
                    ),
                ]);

                $expectedParameters->setInputValues($request->getQueryParams());
                $expectedParameters->validate();

                $id = $expectedParameters->getValue('id');
                /**
                 * @var int $id
                 */

                $elementData = [];

                $publicationMapper = new PublicationMapper($id);

                //La API no enseña más que la vista pública: lo que no se ve, como lo que no existe, es un 404; lo eliminado, también (P380).
                if ($publicationMapper->id === null || (int) $publicationMapper->status === PublicationMapper::INACTIVE || (!$publicationMapper->isVisibleToPublic() && !PublicationMapper::canBePreviewedBy(
                    $publicationMapper,
                    getLoggedFrameworkUser(),
                    $publicationMapper->status == PublicationMapper::ACTIVE && $publicationMapper->isActiveByDates()
                ))) {
                    throw new NotFoundException($request, $response);
                }

                $elementData = $publicationMapper->humanReadable();
                $elementData['mainImage'] = baseurl($publicationMapper->mainImage);
                $elementData['thumbImage'] = baseurl($publicationMapper->thumbImage);
                $elementData['createdBy'] = $publicationMapper->createdBy->id ?? null;
                $elementData['modifiedBy'] = $publicationMapper->modifiedBy->id ?? null;
                //El autor, por LISTA BLANCA: lo que enseña la vista pública. humanReadable() lo trae entero.
                $author = $publicationMapper->author;
                $elementData['author'] = $author instanceof UsersModel || is_int($author) ? [
                    'id' => $author instanceof UsersModel ? $author->id : $author,
                    'fullName' => $publicationMapper->authorFullName(),
                ] : null;
                unset($elementData['category']['meta']);
                unset($elementData['category']['META:langData']);
                unset($elementData['meta']);
                unset($elementData['META:langData']);

                $response = $response->withJson([
                    'publicationData' => $elementData,
                ]);
            } else {
                throw new NotFoundException($request, $response);
            }

        } else if ($context == 'categories') {

            if ($actionType == 'list') {

                if ($method !== 'GET') {
                    throw new NotFoundException($request, $response);
                }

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
                        'perPage',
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

                $page = $expectedParameters->getValue('page');
                $perPage = $expectedParameters->getValue('perPage');
                /**
                 * @var int $page
                 * @var int $perPage
                 */

                $controller = new PublicationsCategoryController();
                $all = $controller->_all($page, $perPage);

                $response = $response->withJson($all);

                return $response;
            } else {
                throw new NotFoundException($request, $response);
            }
        } else {
            throw new NotFoundException($request, $response);
        }

        return $response;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function news(Request $request, Response $response)
    {
        $actionType = $request->getAttribute('actionType');
        $method = mb_strtoupper($request->getMethod());

        if ($actionType == 'list') {

            if ($method !== 'GET') {
                throw new NotFoundException($request, $response);
            }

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
                    'perPage',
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
            ]);

            $expectedParameters->setInputValues($request->getQueryParams());
            $expectedParameters->validate();

            $page = $expectedParameters->getValue('page');
            $perPage = $expectedParameters->getValue('perPage');
            $category = $expectedParameters->getValue('category'); /**
             * @var int $page
             * @var int $perPage
             * @var int $category
             */

            $controller = new NewsController();
            $all = $controller->_all($page, $perPage, $category);

            $response = $response->withJson($all);

        } elseif ($actionType == 'detail') {

            if ($method !== 'GET') {
                throw new NotFoundException($request, $response);
            }

            $expectedParameters = new Parameters([
                new Parameter(
                    'id',
                    null,
                    function ($value) {
                        return Validator::isInteger($value);
                    },
                    false,
                    function ($value) {
                        return (int) $value;
                    }
                ),
            ]);

            $expectedParameters->setInputValues($request->getQueryParams());
            $expectedParameters->validate();

            $id = $expectedParameters->getValue('id');
            /**
             * @var int $id
             */

            $elementData = [];

            $newsMapper = new NewsMapper($id);

            //La API no enseña más que el listado de noticias a ese usuario: lo que no ve, como lo que no existe, es un 404.
            if ($newsMapper->id === null || !$newsMapper->isVisibleTo(getLoggedFrameworkUser())) {
                throw new NotFoundException($request, $response);
            }

            $elementData = $newsMapper->humanReadable();
            $elementData['profilesTarget'] = (array) $newsMapper->profilesTarget;
            $elementData['createdBy'] = $newsMapper->createdBy->id ?? null;
            $elementData['modifiedBy'] = $newsMapper->modifiedBy->id ?? null;
            $elementData['category']['iconImage'] = baseurl($elementData['category']['iconImage']);
            unset($elementData['category']['meta']);
            unset($elementData['category']['META:langData']);
            unset($elementData['meta']);
            unset($elementData['META:langData']);

            $response = $response->withJson([
                'newsData' => $elementData,
            ]);

        } elseif ($actionType == 'categories') {

            if ($method !== 'GET') {
                throw new NotFoundException($request, $response);
            }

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
                    'perPage',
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

            $page = $expectedParameters->getValue('page');
            $perPage = $expectedParameters->getValue('perPage');
            /**
             * @var int $page
             * @var int $perPage
             */

            $controller = new NewsCategoryController();
            $all = $controller->_all($page, $perPage, true);

            $response = $response->withJson($all);

            return $response;
        } else {
            throw new NotFoundException($request, $response);
        }

        return $response;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function translations(Request $request, Response $response)
    {
        $actionType = $request->getAttribute('actionType', 'translate');

        if (getLoggedFrameworkUser() === null) {
            return throw403($request);
        }
        //La lista de quién traduce con IA recorta solo lo que gasta créditos: registrar textos no llama a la IA (H642).
        if (in_array($actionType, ['translate', 'translateGroup'], true) && !self::currentUserCanTranslate()) {
            return throw403($request);
        }

        //Acciones permitidas
        $allowedActions = [
            self::translationAIAvailable() ? 'translate' : uniqid(),
            self::translationAIAvailable() ? 'translateGroup' : uniqid(),
            'registerGroup',
            'saveGroup',
        ];
        if (!in_array($actionType, $allowedActions)) {
            throw new NotFoundException($request, $response);
        }

        //Selección de idioma de respuesta
        $lang = Config::get_lang();
        $expectedLang = get_config('responseExpectedLang');
        $lang = is_string($expectedLang) && mb_strlen($expectedLang) > 1 ? $expectedLang : $lang;
        set_config('app_lang', $lang);

        //Obtener dominio actual y verificar si la petición es del mismo dominio
        $isSameDomain = requestIsSameDomain();

        $method = mb_strtoupper($request->getMethod());
        $responseJSON = [
            'success' => false,
            'message' => '',
        ];

        try {
            if ($method === 'GET' || $method === 'POST') {

                if ($actionType == 'translate') {

                    $expectedParameters = new Parameters([
                        new Parameter(
                            'text',
                            null,
                            function ($value) {
                                return is_string($value) || is_array($value) || is_null($value);
                            },
                            false,
                            function ($value) {
                                $jsonParsed = null;
                                $parseJSON = function (string $jsonStr) {
                                    $decoded = json_decode($jsonStr, true);
                                    $decoded = json_last_error() === \JSON_ERROR_NONE ? $decoded : null;
                                    return $decoded;
                                };
                                if (is_string($value)) {

                                    //Intentar convertir a JSON directamente
                                    $jsonParsed = ($parseJSON)($value);
                                    //Tratar de decodificar Base 64
                                    if ($jsonParsed == null) {
                                        $base64Decoded = url_safe_base64_decode($value);
                                        $jsonParsed = ($parseJSON)($base64Decoded);
                                    }

                                }
                                return $jsonParsed;
                            }
                        ),
                        new Parameter(
                            'from',
                            null,
                            function ($value) {
                                return is_string($value);
                            },
                            false,
                            function ($value) {
                                return $value;
                            }
                        ),
                        new Parameter(
                            'to',
                            null,
                            function ($value) {
                                return is_string($value);
                            },
                            false,
                            function ($value) {
                                return $value;
                            }
                        ),
                        new Parameter(
                            'asHTMLProperties',
                            [],
                            function ($value) {
                                return is_array($value);
                            },
                            true,
                            function ($value) {
                                return $value;
                            }
                        ),
                    ]);

                    if ($method === 'POST') {
                        $inputValues = $request->getParsedBody();
                    } else {
                        $inputValues = $request->getQueryParams();
                    }
                    //Sin cuerpo, getParsedBody() da null: con [] la validación responde su 400, no un TypeError.
                    $expectedParameters->setInputValues(is_array($inputValues) ? $inputValues : []);
                    $expectedParameters->validate();

                    $text = $expectedParameters->getValue('text') ?? [];
                    $from = $expectedParameters->getValue('from');
                    $to = $expectedParameters->getValue('to');
                    /**
                     * @var array<string,string> $text
                     * @var string $from
                     * @var string $to
                     */
                    $asHTMLProperties = $expectedParameters->getValue('asHTMLProperties');

                    $translationAI = get_config('translationAI');
                    $translationAI = is_string($translationAI) ? $translationAI : '';
                    $modelOpenAI = get_config('modelOpenAI');
                    $modelOpenAI = is_string($modelOpenAI) && trim($modelOpenAI) !== '' ? $modelOpenAI : AIGateway::LEGACY_DEFAULT_MODEL_OPENAI;
                    $modelMistral = get_config('modelMistral');
                    $modelMistral = is_string($modelMistral) && trim($modelMistral) !== '' ? $modelMistral : AIGateway::LEGACY_DEFAULT_MODEL_MISTRAL;
                    $aiUnavailable = null;
                    try {
                        /** @var AITranslator $aiHandler */
                        $aiHandler = AIGateway::translator();
                        //El que se anota y se devuelve: el registro (con el heredado, OpenAI o Mistral, como siempre).
                        $translationAI = AIGateway::usageProviderName($aiHandler->provider());
                    } catch (AIUnavailableException $e) {
                        $aiHandler = null;
                        $aiUnavailable = $e->getMessage();
                    }
                    $lastUsage = [];
                    $lastAskToChatOriginalResponse = [];

                    $responseJSON = [
                        'success' => false,
                        'message' => '',
                        'result' => [
                            'text' => $text,
                            'from' => $from,
                            'to' => $to,
                            'translation' => null,
                        ],
                        'error' => null,
                        'AI' => [
                            'provider' => $translationAI,
                            //El que pide el proveedor elegido (el mismo que se anota); modelOpenAI y modelMistral, en desuso hasta la 11 (P495).
                            'model' => $aiHandler?->provider()->model(),
                            'modelOpenAI' => $modelOpenAI,
                            'modelMistral' => $modelMistral,
                            'lastUsage' => [],
                            'tokensUsed' => 0,
                            'lastAskToChatOriginalResponseOnError' => [],
                        ],
                    ];

                    if ($aiHandler === null) {
                        return $response->withJson([
                             ...$responseJSON,
                            'success' => false,
                            'message' => $aiUnavailable ?? __(self::LANG_GROUP, 'No se pudo establecer conexión con el proveedor de IA'),
                        ]);
                    }

                    try {

                        /* Segmentar entradas HTML según las propiedades en $asHTMLProperties */
                        $textSplitted = [];
                        if (is_array($text) && count($text) > 0) {
                            $textSplitted = $this->splitHTMLProperties($text, $asHTMLProperties);
                            if (is_local()) {
                                $responseJSON['AI']['translationSplitted'] = $textSplitted;
                            }
                        }

                        /* Generar traducciones */
                        $aiResult = $this->translateWithAI($aiHandler, $text, $textSplitted, $from, $to);
                        $translation = $aiResult['translation'];
                        $lastUsage = $aiResult['lastUsage'];
                        $lastAskToChatOriginalResponse = $aiResult['lastAskToChatOriginalResponse'];
                        $tokensUsed = $aiResult['tokensUsed'];

                        $responseJSON['AI']['lastUsage'] = $lastUsage;
                        $responseJSON['AI']['tokensUsed'] = $tokensUsed;

                        //Actualizar el uso de tokens
                        AIGateway::recordUsage('translation', (string) $translationAI, (int) $tokensUsed, $aiHandler->getInputTokensUsed($lastUsage), $aiHandler->getOutputTokensUsed($lastUsage), $aiHandler->provider()->model(), $aiHandler->provider()->recordId(), $aiHandler->reportedCostUsd($lastUsage));

                        if ($translation !== null) {
                            $responseJSON['success'] = true;
                            $responseJSON['result']['translation'] = $translation;
                            $responseJSON['message'] = __(self::LANG_GROUP, 'La traducción se realizó con éxito.');
                            if (is_local()) {
                                $responseJSON['AI']['lastAskToChatOriginalResponse'] = $lastAskToChatOriginalResponse;
                            }
                        } else {
                            $responseJSON['message'] = __(self::LANG_GROUP, 'No pudo efectuarse la traducción, intente más tarde.');
                            $responseJSON['AI']['lastAskToChatOriginalResponseOnError'] = $lastAskToChatOriginalResponse;
                        }

                    } catch (\Throwable $e) {
                        log_exception($e);
                        $responseJSON['message'] = __(self::LANG_GROUP, 'Ha ocurrido un error con el servicio de traducción, intente más tarde.');
                        $responseJSON['error'] = $e->getMessage();
                    }

                } elseif ($actionType == 'translateGroup') {

                    //Solo claves, nunca valores: el servidor traduce, filtra y guarda (#063).
                    if ($method !== 'POST') {
                        return $response->withJson([
                            'success' => false,
                            'message' => __(self::LANG_GROUP, 'Esta acción solo admite POST.'),
                        ], 405);
                    }
                    if (!$isSameDomain) {
                        throw new NotFoundException($request, $response);
                    }

                    $body = $request->getParsedBody();
                    $body = is_array($body) ? $body : [];
                    $to = $body['to'] ?? null;
                    $group = $body['group'] ?? null;
                    $keys = $body['keys'] ?? null;
                    $keys = is_string($keys) ? json_decode($keys, true) : $keys;
                    $keys = is_array($keys) && array_is_list($keys) ? $keys : null;

                    $inputError = $this->dynamicTranslationsInputError($to, $group, $keys);
                    if ($inputError !== null || !is_string($to) || !is_string($group) || $keys === null) {
                        return $response->withJson([
                            'success' => false,
                            'message' => $inputError,
                            'translation' => [],
                            'rejected' => [],
                        ], 400);
                    }

                    $pendingData = $this->pendingDynamicTranslations();
                    $pending = [];
                    foreach ($keys as $key) {
                        if (is_string($key) && !in_array($key, $pending, true) && !$this->hasTranslation($to, $group, $key, $pendingData)) {
                            $pending[] = $key;
                        }
                    }

                    $responseJSON = [
                        'success' => true,
                        'message' => __(self::LANG_GROUP, 'No hay claves pendientes de traducción.'),
                        'translation' => [$group => []],
                        'rejected' => [],
                        'saved' => 0,
                        'error' => null,
                        'AI' => [
                            'tokensUsed' => 0,
                        ],
                    ];

                    //Antes de gastar créditos: si ni con la estimación cabe, la traducción no podría guardarse.
                    $limitError = $this->dynamicTranslationsLimitError($to, $group, $this->dynamicTranslationsEstimate($pending), $pendingData);
                    if ($limitError !== null) {
                        return $response->withJson([
                            'success' => false,
                            'message' => $limitError,
                            'translation' => [],
                            'rejected' => [],
                        ], 400);
                    }

                    if (count($pending) > 0) {
                        $translationAI = get_config('translationAI');
                        $translationAI = is_string($translationAI) ? $translationAI : '';
                        $aiUnavailable = null;
                        try {
                            $aiHandler = AIGateway::translator();
                            $translationAI = AIGateway::usageProviderName($aiHandler->provider());
                        } catch (AIUnavailableException $e) {
                            $aiHandler = null;
                            $aiUnavailable = $e->getMessage();
                        }
                        if ($aiHandler === null) {
                            $responseJSON['success'] = false;
                            $responseJSON['message'] = $aiUnavailable ?? __(self::LANG_GROUP, 'No se pudo establecer conexión con el proveedor de IA');
                        } else {
                            try {
                                $aiResult = $this->translateWithAI($aiHandler, array_combine($pending, $pending), [], __('lang', Config::get_default_lang()), __('lang', $to));
                                AIGateway::recordUsage('translation', (string) $translationAI, (int) $aiResult['tokensUsed'], $aiHandler->getInputTokensUsed($aiResult['lastUsage']), $aiHandler->getOutputTokensUsed($aiResult['lastUsage']), $aiHandler->provider()->model(), $aiHandler->provider()->recordId(), $aiHandler->reportedCostUsd($aiResult['lastUsage']));
                                $filtered = DynamicTranslationsHelper::acceptTranslations($pending, $aiResult['translation'] ?? []);
                                //Con lo traducido delante, el de bytes otra vez: la traducción puede ocupar más que la clave.
                                $limitError = $this->dynamicTranslationsLimitError($to, $group, $filtered['accepted'], $this->pendingDynamicTranslations());
                                if ($limitError !== null) {
                                    return $response->withJson([
                                        'success' => false,
                                        'message' => $limitError,
                                        'translation' => [],
                                        'rejected' => $filtered['rejected'],
                                    ], 400);
                                }
                                $responseJSON['saved'] = $this->saveDynamicTranslations($to, $group, $filtered['accepted']);
                                $responseJSON['translation'] = [$group => $filtered['accepted']];
                                $responseJSON['rejected'] = $filtered['rejected'];
                                $responseJSON['AI']['tokensUsed'] = $aiResult['tokensUsed'];
                                $responseJSON['message'] = __(self::LANG_GROUP, 'La traducción se realizó con éxito.');
                            } catch (\Throwable $e) {
                                log_exception($e);
                                $responseJSON['success'] = false;
                                $responseJSON['message'] = __(self::LANG_GROUP, 'Ha ocurrido un error con el servicio de traducción, intente más tarde.');
                                $responseJSON['error'] = $e->getMessage();
                            }
                        }
                    }

                } elseif ($actionType == 'registerGroup') {

                    //Registra lo que falta con la clave como valor, para que lo traduzcan personas (H642). Ningún valor del
                    //cuerpo se lee: solo las claves.
                    if ($method !== 'POST') {
                        return $response->withJson([
                            'success' => false,
                            'message' => __(self::LANG_GROUP, 'Esta acción solo admite POST.'),
                        ], 405);
                    }
                    if (!$isSameDomain) {
                        throw new NotFoundException($request, $response);
                    }

                    $body = $request->getParsedBody();
                    $body = is_array($body) ? $body : [];
                    $to = $body['to'] ?? null;
                    $group = $body['group'] ?? null;
                    $keys = $body['keys'] ?? null;
                    $keys = is_string($keys) ? json_decode($keys, true) : $keys;
                    $keys = is_array($keys) && array_is_list($keys) ? $keys : null;

                    $inputError = $this->dynamicTranslationsInputError($to, $group, $keys, true);
                    if ($inputError !== null || !is_string($to) || !is_string($group) || $keys === null) {
                        return $response->withJson([
                            'success' => false,
                            'message' => $inputError,
                            'translation' => [],
                            'saved' => 0,
                        ], 400);
                    }

                    $pendingData = $this->pendingDynamicTranslations();
                    //Lo que tiene valor en 'default' ya se pinta: registrarlo clave→clave taparía esa reserva.
                    $loaded = get_config('pcsphp_system_translations');
                    $defaults = is_array($loaded) && isset($loaded['default'][$group]) && is_array($loaded['default'][$group]) ? $loaded['default'][$group] : [];
                    $pending = [];
                    foreach ($keys as $key) {
                        if (is_string($key) && !in_array($key, $pending, true) && !isset($defaults[$key]) && !$this->hasTranslation($to, $group, $key, $pendingData)) {
                            $pending[] = $key;
                        }
                    }
                    $registered = array_combine($pending, $pending);
                    $limitError = $this->dynamicTranslationsLimitError($to, $group, $registered, $pendingData);
                    if ($limitError !== null) {
                        return $response->withJson([
                            'success' => false,
                            'message' => $limitError,
                            'translation' => [],
                            'saved' => 0,
                        ], 400);
                    }
                    $saved = $this->saveDynamicTranslations($to, $group, $registered);

                    $responseJSON = [
                        'success' => true,
                        'message' => $saved > 0 ? __(self::LANG_GROUP, 'Los textos se registraron para traducirlos.') : __(self::LANG_GROUP, 'No hay textos pendientes de registro.'),
                        'saved' => $saved,
                        'translation' => [$group => $registered],
                    ];

                } elseif ($actionType == 'saveGroup') {

                    //Retirada (#069): aceptaba el valor que mandara el navegador. Registrar es registerGroup; traducir, translateGroup.
                    return $response->withJson([
                        'success' => false,
                        'message' => __(self::LANG_GROUP, 'saveGroup ya no guarda traducciones: use registerGroup o translateGroup.'),
                        'error' => null,
                        'saved' => 0,
                        'rejected' => [],
                    ], 410);

                }

                return $response->withJson($responseJSON);

            } else {
                throw new NotFoundException($request, $response);
            }
        } catch (MissingRequiredParameterException $e) {
            $responseJSON['success'] = false;
            $responseJSON['error'] = $e->getMessage();
            $response = $response->withJson($responseJSON);
        }
        return $response;
    }

    /**
     * Separa en segmentos las entradas que son HTML según $asHTMLProperties, y las quita de $text
     *
     * @param array<mixed> $text
     * @param array<mixed> $asHTMLProperties
     * @return array<mixed>
     */
    private function splitHTMLProperties(array &$text, array $asHTMLProperties): array
    {
        $textSplitted = [];
        foreach ($text as $key => $value) {
            if (in_array($key, $asHTMLProperties)) {
                $textSplitted[$key] = array_merge($textSplitted, HelperController::splitHtmlSafely($value));
                unset($text[$key]);
            }
        }
        return $textSplitted;
    }

    /**
     * Traduce con la IA las entradas normales y las HTML segmentadas
     *
     * @param AITranslator $aiHandler
     * @param array<mixed> $text
     * @param array<mixed> $textSplitted
     * @param mixed $from
     * @param mixed $to
     * @return array{translation: array<mixed>|null, lastUsage: array<mixed>, lastAskToChatOriginalResponse: array<mixed>, tokensUsed: mixed}
     */
    private function translateWithAI(AITranslator $aiHandler, array $text, array $textSplitted, $from, $to): array
    {
        $lastUsage = [];
        $lastAskToChatOriginalResponse = [];

        /* Generar traducciones */
        $translation = [];
        $tranlationCallback = function ($value, bool $isSplitted = false) use ($text) {
            $expectedProperties = array_keys($text);
            $hasProperties = is_array($value);
            if ($hasProperties) {
                foreach ($expectedProperties as $expectedProperty) {
                    if (!array_key_exists($expectedProperty, $value)) {
                        $hasProperties = false;
                        break;
                    }
                }
            }
            if ($isSplitted) {
                $hasProperties = is_array($value) && !empty($value);
            }
            $result = !$hasProperties ? HelperController::tryParseTranslationResult($value) : $value;
            return $result;
        };

        //Traducir entradas normales tal como vienen
        $translationNormal = $aiHandler->translate($text, $from, $to, $tranlationCallback);
        $lastUsage = array_merge($lastUsage, $aiHandler->lastUsage());
        $lastAskToChatOriginalResponse[] = $aiHandler->getLastAskToChatOriginalResponse();

        //Traducir entradas HTML segmentadas
        $translationSplitted = [];
        foreach ($textSplitted as $key => $splitted) {
            //Recorrer cada elemento de la entrada HTML segmentada
            foreach ($splitted as $valueIndex => $splittedElement) {

                //Traducir segmento
                $translationSplittedResult = $aiHandler->translate([
                    'segment' => $splittedElement,
                ], $from, $to, function ($value) use ($tranlationCallback) {
                    return $tranlationCallback($value, true);
                });

                //Añadir segmento
                if ($translationSplittedResult !== null) {
                    $translationSplitted[$key][$valueIndex] = implode("\n", $translationSplittedResult);
                }
                $lastUsage = array_merge($lastUsage, $aiHandler->lastUsage());
                $lastAskToChatOriginalResponse[] = $aiHandler->getLastAskToChatOriginalResponse();
            }

            //Juntar segmentos
            $translationSplitted[$key] = implode("\n", $translationSplitted[$key]);
        }

        /* Agregar traducciones */

        //Agregar entradas normales
        if ($translationNormal !== null) {
            $translation = $translationNormal;
        }

        //Agregar entradas HTML segmentadas
        if (count($translationSplitted) > 0) {
            $translation = array_merge($translation, $translationSplitted);
        }

        //Verificar que haya traducciones
        $translation = !empty($translation) ? $translation : null;

        return [
            'translation' => $translation,
            'lastUsage' => $lastUsage,
            'lastAskToChatOriginalResponse' => $lastAskToChatOriginalResponse,
            'tokensUsed' => $aiHandler->getTokensUsed($lastUsage),
        ];
    }

    /**
     * El error de entrada de registerGroup y translateGroup, dentro de __(), o null si todo es válido
     *
     * @param mixed $to
     * @param mixed $group
     * @param array<mixed>|null $keys
     * @param bool $allowDefaultLang registerGroup admite el idioma por omisión; translateGroup no
     * @return string|null
     */
    private function dynamicTranslationsInputError($to, $group, ?array $keys, bool $allowDefaultLang = false): ?string
    {
        if (!is_string($to) || !in_array($to, Config::get_allowed_langs(), true)) {
            return __(self::LANG_GROUP, 'El idioma de destino no está permitido.');
        }
        //El idioma por omisión es el de origen: traducir a él guardaría la clave como traducción de sí misma.
        if (!$allowDefaultLang && $to === Config::get_default_lang()) {
            return __(self::LANG_GROUP, 'El idioma de destino es el idioma por omisión del sitio: no se traduce.');
        }
        if (!is_string($group) || !mb_check_encoding($group, 'UTF-8') || preg_match(DynamicTranslationsHelper::GROUP_PATTERN, $group) !== 1) {
            return __(self::LANG_GROUP, 'El grupo de traducción no es válido.');
        }
        if ($keys === null || count($keys) === 0 || count($keys) > DynamicTranslationsHelper::KEYS_MAX_PER_GROUP) {
            return __(self::LANG_GROUP, 'Las claves deben ser una lista no vacía y dentro del tope.');
        }
        foreach ($keys as $key) {
            //Un byte inválido haría que json_encode diera false y la opción guardara false.
            if (is_string($key) && !mb_check_encoding($key, 'UTF-8')) {
                return __(self::LANG_GROUP, 'Cada clave debe ser texto UTF-8 válido.');
            }
            if (!is_string($key) || trim($key) === '' || mb_strlen($key) > DynamicTranslationsHelper::KEY_MAX_LENGTH) {
                return __(self::LANG_GROUP, 'Cada clave debe ser un texto no vacío y dentro del tope.');
            }
        }
        return null;
    }

    /**
     * El tope global que pasaría guardar $new en $lang/$group, dentro de __(), o null si cabe: se cuenta sobre la unión de
     * lo volcado al JSON dinámico, lo pendiente en la base y lo nuevo, tal como la escribiría el volcado. Al pasarse no se
     * guarda nada.
     *
     * @param string $lang
     * @param string $group
     * @param array<string,string> $new
     * @param array<mixed> $pendingData
     * @return string|null
     */
    private function dynamicTranslationsLimitError(string $lang, string $group, array $new, array $pendingData): ?string
    {
        if (count($new) === 0) {
            return null;
        }
        $dumped = DynamicTranslationsHelper::getCurrentDynamicTranslationsJSON()->getData();

        $keys = array_unique(array_merge($this->dynamicTranslationsKeysOf($dumped, $lang, $group), $this->dynamicTranslationsKeysOf($pendingData, $lang, $group), array_map('strval', array_keys($new))));
        if (count($keys) > self::DYNAMIC_KEYS_MAX_PER_LANG_GROUP) {
            return sprintf(__(self::LANG_GROUP, 'El grupo alcanzó el tope de %s textos por idioma: no se guardó nada.'), self::DYNAMIC_KEYS_MAX_PER_LANG_GROUP);
        }
        $groups = array_unique(array_merge($this->dynamicTranslationsKeysOf($dumped, $lang), $this->dynamicTranslationsKeysOf($pendingData, $lang), [$group]));
        if (count($groups) > self::DYNAMIC_GROUPS_MAX_PER_LANG) {
            return sprintf(__(self::LANG_GROUP, 'El idioma alcanzó el tope de %s grupos de traducción: no se guardó nada.'), self::DYNAMIC_GROUPS_MAX_PER_LANG);
        }

        $pendingAfter = $pendingData;
        $pendingAfter[$lang] = isset($pendingAfter[$lang]) && is_array($pendingAfter[$lang]) ? $pendingAfter[$lang] : [];
        $pendingAfter[$lang][$group] = isset($pendingAfter[$lang][$group]) && is_array($pendingAfter[$lang][$group]) ? $pendingAfter[$lang][$group] : [];
        foreach ($new as $key => $value) {
            if (!array_key_exists($key, $pendingAfter[$lang][$group])) {
                $pendingAfter[$lang][$group][$key] = $value;
            }
        }
        $merged = $this->dynamicTranslationsMerge($dumped, $pendingAfter);

        $langEntries = 0;
        $langLevel = $merged[$lang] ?? null;
        if (is_array($langLevel)) {
            foreach ($langLevel as $groupLevel) {
                $langEntries += is_array($groupLevel) ? count($groupLevel) : 0;
            }
        }
        if ($langEntries > self::DYNAMIC_KEYS_MAX_PER_LANG) {
            return sprintf(__(self::LANG_GROUP, 'El idioma alcanzó el tope de %s textos entre todos sus grupos: no se guardó nada.'), self::DYNAMIC_KEYS_MAX_PER_LANG);
        }

        //Los indicadores de DynamicTranslationsHelper::writeJSONFile(): sin ellos una tilde cuenta 6 bytes y escrita ocupa 2.
        $written = json_encode(new JSONTranslationsPackage(new \DateTime(), $merged), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        if ($written === false || strlen($written) > self::DYNAMIC_STORED_MAX_BYTES) {
            return sprintf(__(self::LANG_GROUP, 'Las traducciones dinámicas guardadas alcanzaron el tope de %s bytes: no se guardó nada.'), self::DYNAMIC_STORED_MAX_BYTES);
        }
        return null;
    }

    /**
     * Lo volcado con lo pendiente encima, por idioma, grupo y clave: lo mismo que escribe el volcado de
     * add-dynamic-translations.php
     *
     * @param array<mixed> $dumped
     * @param array<mixed> $pending
     * @return array<mixed>
     */
    private function dynamicTranslationsMerge(array $dumped, array $pending): array
    {
        $merged = $dumped;
        foreach ($pending as $lang => $groups) {
            if (!is_array($groups)) {
                continue;
            }
            $merged[$lang] = isset($merged[$lang]) && is_array($merged[$lang]) ? $merged[$lang] : [];
            foreach ($groups as $group => $translations) {
                if (!is_array($translations)) {
                    continue;
                }
                $merged[$lang][$group] = isset($merged[$lang][$group]) && is_array($merged[$lang][$group]) ? $merged[$lang][$group] : [];
                foreach ($translations as $key => $value) {
                    $merged[$lang][$group][$key] = $value;
                }
            }
        }
        return $merged;
    }

    /**
     * Lo que ocuparían las traducciones de $pending antes de pedirlas: cada clave, con un valor del doble de su tamaño
     *
     * @param string[] $pending
     * @return array<string,string>
     */
    private function dynamicTranslationsEstimate(array $pending): array
    {
        $estimate = [];
        foreach ($pending as $key) {
            $estimate[$key] = $key . $key;
        }
        return $estimate;
    }

    /**
     * Las claves de $data[$lang][$group], o los grupos de $data[$lang] sin $group, como texto
     *
     * @param array<mixed> $data
     * @param string $lang
     * @param string|null $group
     * @return string[]
     */
    private function dynamicTranslationsKeysOf(array $data, string $lang, ?string $group = null): array
    {
        $level = $data[$lang] ?? null;
        if ($group !== null) {
            $level = is_array($level) ? ($level[$group] ?? null) : null;
        }
        return is_array($level) ? array_map('strval', array_keys($level)) : [];
    }

    /**
     * Las traducciones dinámicas guardadas y aún no volcadas al JSON
     *
     * @return array<mixed>
     */
    private function pendingDynamicTranslations(): array
    {
        $pendingData = GenericContentPseudoMapper::getContentData(get_config('DYNAMIC_TRANSLATIONS')['dataConfigName']);
        return is_array($pendingData) ? $pendingData : [];
    }

    /**
     * Si la clave ya tiene traducción en ese idioma: estática, del JSON dinámico o pendiente en base de datos
     *
     * @param string $lang
     * @param string $group
     * @param string $key
     * @param array<mixed> $pendingData
     * @return bool
     */
    private function hasTranslation(string $lang, string $group, string $key, array $pendingData): bool
    {
        $loaded = get_config('pcsphp_system_translations');
        if (is_array($loaded) && isset($loaded[$lang][$group][$key])) {
            return true;
        }
        return isset($pendingData[$lang][$group][$key]);
    }

    /**
     * Guarda lo aceptado sin sobrescribir nada, con la fecha, y devuelve cuántas claves guardó
     *
     * @param string $to
     * @param string $group
     * @param array<string,string> $accepted
     * @return int
     */
    private function saveDynamicTranslations(string $to, string $group, array $accepted): int
    {
        $DYNAMIC_TRANSLATIONS_CONFIG = get_config('DYNAMIC_TRANSLATIONS');
        $dataConfigName = $DYNAMIC_TRANSLATIONS_CONFIG['dataConfigName'];
        $lastDateConfigName = $DYNAMIC_TRANSLATIONS_CONFIG['lastDateConfigName'];

        $currentData = $this->pendingDynamicTranslations();
        $currentData[$to] = isset($currentData[$to]) && is_array($currentData[$to]) ? $currentData[$to] : [];
        $currentData[$to][$group] = isset($currentData[$to][$group]) && is_array($currentData[$to][$group]) ? $currentData[$to][$group] : [];

        $saved = 0;
        foreach ($accepted as $key => $value) {
            if (!array_key_exists($key, $currentData[$to][$group])) {
                $currentData[$to][$group][$key] = $value;
                $saved++;
            }
        }

        if ($saved > 0) {
            GenericContentPseudoMapper::setContentData($dataConfigName, $currentData);
            GenericContentPseudoMapper::setContentData($lastDateConfigName, new \DateTime());
        }

        return $saved;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function reports(Request $request, Response $response)
    {

        $actionType = $request->getAttribute('actionType');
        $method = mb_strtoupper($request->getMethod());
        $dataReportsActionsAvailables = [
            'get-generic-data',
        ];

        if (in_array($actionType, $dataReportsActionsAvailables)) {

            if ($method !== 'GET') {
                throw new NotFoundException($request, $response);
            }

            $currentUser = getLoggedFrameworkUser();
            if ($currentUser === null) {
                return throw403($request, [
                    'line' => __LINE__,
                    'file' => __FILE__,
                ]);
            } else {
                if (!in_array($currentUser->type, ReportsManageQueries::ROLES_WITH_REPORTS)) {
                    throw new NotFoundException($request, $response);
                }
            }

            //Solicitud HTTP
            $expectedParameters = new Parameters([]);

            $expectedParameters->setInputValues($request->getQueryParams());
            $expectedParameters->validate();

            //Obtener datos
            $reportData = [];

            if ($actionType == 'get-generic-data') {
                $reportData = ReportsManageQueries::genericReportData();
            }

            //Resultado
            $response = $response->withJson($reportData);

        } else {
            throw new NotFoundException($request, $response);
        }

        return $response;
    }

    /**
     * Si el alta sin sesión está encendida en este clon (API_PUBLIC_SIGNUP). Las suites la encienden en una subclase.
     *
     * @return bool
     */
    protected static function publicSignupEnabled(): bool
    {
        return APIRoutes::ENABLE_PUBLIC_SIGNUP;
    }

    /**
     * El tipo de un alta pública: administrador de organización o general, y general si no es ninguno. Con Organizaciones
     * apagado, siempre general: un administrador de organización en la global ganaría autoridad sobre todas las altas el
     * día que se encendiera el módulo (H381).
     *
     * @param string|null $inputUserType El que pide la petición, ya descifrado
     * @param bool $organizationsEnabled
     * @return int
     */
    public static function publicSignupType(?string $inputUserType, bool $organizationsEnabled): int
    {
        if (!$organizationsEnabled) {
            return UsersModel::TYPE_USER_GENERAL;
        }
        $availableUserTypes = [
            UsersModel::TYPE_USER_ADMIN_ORG,
            UsersModel::TYPE_USER_GENERAL,
        ];
        return in_array($inputUserType, $availableUserTypes) ? (int) $inputUserType : UsersModel::TYPE_USER_GENERAL;
    }

    /**
     * El tipo que de verdad da el alta pública: el de publicSignupType() si está en UserTypes::assignableCodes(); si no,
     * el general si lo está; null si tampoco, y el alta se niega. publicSignupType() sigue siendo el que el alta pretende
     * dar: de él sale el aviso de UserTypes::moduleConflicts() al retirar uno de sus tipos.
     *
     * @param string|null $inputUserType El que pide la petición, ya descifrado
     * @param bool $organizationsEnabled
     * @return int|null
     */
    public static function publicSignupAssignableType(?string $inputUserType, bool $organizationsEnabled): ?int
    {
        $assignable = UserTypes::assignableCodes();
        $type = static::publicSignupType($inputUserType, $organizationsEnabled);
        if (in_array($type, $assignable, true)) {
            return $type;
        }
        return in_array(UsersModel::TYPE_USER_GENERAL, $assignable, true) ? UsersModel::TYPE_USER_GENERAL : null;
    }

    /**
     * La negativa del alta pública sin tipo que dar: el mensaje genérico con su referencia, y el motivo solo al registro.
     *
     * @param Response $response
     * @param string $reason El motivo para el registro, tras «Alta pública por API negada: »
     * @return Response
     */
    private static function publicSignupWithoutType(Response $response, string $reason): Response
    {
        $reference = log_exception(new \RuntimeException('Alta pública por API negada: ' . $reason));
        $operationName = __(self::LANG_GROUP, 'Creación de usuario');
        $failedResult = new ResultOperations([
            new Operation($operationName),
        ], $operationName);
        $failedResult->setMessage(CustomSlimErrorHandler::genericMessage($reference));
        return $response->withJson($failedResult);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function usersActions(Request $request, Response $response)
    {

        $actionType = $request->getAttribute('actionType');
        $method = mb_strtoupper($request->getMethod());

        if ($actionType == 'register') {

            if ($method !== 'POST' || !static::publicSignupEnabled()) {
                throw new NotFoundException($request, $response);
            }

            //Acciones de REGISTRO EXTERNO PERSONALIZADO - INICIO
            /**
             * Se espera que userType y organizationID pasaran por encriptación con BaseHashEncryption.
             * Si organanizationID resulta como NONE se crea la organización desde organizationName.
             */
            $parsedBody = $request->getParsedBody();
            //La organización y el tipo solo los fija el servidor: los cifrados de abajo o la organización que se crea aquí.
            unset($parsedBody['type'], $parsedBody['organization']);
            $equivalences = [
                'type' => [
                    'from' => 'userType',
                    'parse' => function ($value) {
                        return BaseHashEncryption::decryptBidirectionalHash($value);
                    },
                ],
                'firstname' => [
                    'from' => 'firstName',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'secondname' => [
                    'from' => 'secondName',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'first_lastname' => [
                    'from' => 'firstLastName',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'second_lastname' => [
                    'from' => 'secondLastName',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'password' => [
                    'from' => 'password',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'password2' => [
                    'from' => 'passwordConfirm',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'username' => [
                    'from' => 'email',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'email' => [
                    'from' => 'email',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'organization' => [
                    'from' => 'organizationID',
                    'parse' => function ($value) {
                        $value = mb_strlen($value) > 0 ? BaseHashEncryption::decryptBidirectionalHash($value) : null;
                        return $value != 'NONE' ? $value : null;
                    },
                ],
                'organizationID' => [
                    'from' => 'organizationID',
                    'parse' => function ($value) {
                        $value = mb_strlen($value) > 0 ? BaseHashEncryption::decryptBidirectionalHash($value) : null;
                        return $value;
                    },
                ],
                'phoneCode' => [
                    'from' => 'phoneCode',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
                'phoneNumber' => [
                    'from' => 'phoneNumber',
                    'parse' => function ($value) {
                        return $value;
                    },
                ],
            ];
            foreach ($equivalences as $targetName => $configEquivalence) {
                $fromName = $configEquivalence['from'];
                $fromValue = $parsedBody[$fromName] ?? null;
                if ($fromValue !== null) {
                    $fromValueParsed = $configEquivalence['parse']($fromValue);
                    if ($fromValueParsed !== null) {
                        if (!in_array($fromName, array_keys($equivalences))) {
                            unset($parsedBody[$fromName]);
                        }
                        $parsedBody[$targetName] = $configEquivalence['parse']($fromValue);
                    }
                }
            }
            $organizationID = $parsedBody['organizationID'] ?? null;
            $organizationName = $parsedBody['organizationName'] ?? null;
            $organizationCreated = null;
            //Con Organizaciones apagado no se crea ninguna: el alta va a la global, como la del panel (P384 a, H381).
            $organizationsEnabled = OrganizationsRoutes::enabled();
            if (!$organizationsEnabled) {
                unset($parsedBody['organizationID'], $parsedBody['organizationName']);
                $parsedBody['organization'] = OrganizationMapper::INITIAL_ID_GLOBAL;
            } elseif ($organizationID == 'NONE') {
                if (is_string($organizationName) && mb_strlen(trim($organizationName)) > 0) {

                    //Antes de crear la organización: si el alta se va a negar, no queda una sin administrador.
                    if (static::publicSignupAssignableType((string) UsersModel::TYPE_USER_ADMIN_ORG, true) !== UsersModel::TYPE_USER_ADMIN_ORG) {
                        return self::publicSignupWithoutType($response, 'quien crea su organización sería su encargado (tipo ' . UsersModel::TYPE_USER_ADMIN_ORG . '), y ese tipo no está entre los asignables (retirado o sin rol).');
                    }

                    //LLAMADA DIRECTA al alta del módulo (P37). Fabricar una petición y leer su JSON dependía del nombre
                    //de la ruta que llegara, y el `orgID` se leía sin mirar si el alta había salido bien.
                    $organizationError = null;

                    try {
                        $organizationCreated = OrganizationsController::createOrganization([
                            'name' => $organizationName,
                            'nit' => mb_strtoupper(uniqid(OrganizationMapper::NIT_WITHOUT_INFORMATION_PREFIX)),
                        ]);
                    } catch (\Throwable $e) {
                        $organizationError = $e;
                    }

                    if ($organizationCreated === null || $organizationCreated->id === null) {
                        //SIN ORGANIZACIÓN NO SE SIGUE: un usuario a medias es peor que un alta que falla.
                        $reference = log_exception($organizationError ?? new \RuntimeException(
                            'No se creó la organización del alta pública por API.'
                        ));
                        $operationName = __(self::LANG_GROUP, 'Creación de usuario');
                        $failedResult = new ResultOperations([
                            new Operation($operationName),
                        ], $operationName);
                        $failedResult->setMessage(CustomSlimErrorHandler::genericMessage($reference));
                        return $response->withJson($failedResult);
                    }

                    $parsedBody['organization'] = $organizationCreated->id;
                    //Dado que esta persona creó su organización se pone como adminstrador de organización
                    $parsedBody['type'] = UsersModel::TYPE_USER_ADMIN_ORG;
                }
            }
            //P39: la organización global no es destino de un alta pública; se pide una de verdad.
            $resolvedOrganization = $parsedBody['organization'] ?? null;
            if ($organizationsEnabled && Validator::isInteger($resolvedOrganization) && (int) $resolvedOrganization === OrganizationMapper::INITIAL_ID_GLOBAL) {
                $operationName = __(self::LANG_GROUP, 'Creación de usuario');
                $failedResult = new ResultOperations([
                    new Operation($operationName),
                ], $operationName);
                $failedResult->setMessage(__(UsersController::LANG_GROUP, 'Debe seleccionar una organización.'));
                return $response->withJson($failedResult);
            }
            $request = $request->withParsedBody($parsedBody);
            //Acciones de REGISTRO EXTERNO PERSONALIZADO - FIN

            //Espera username, email, password, password2, firstname y first_lastname; type y status, opcionales.
            $parsedBody = $request->getParsedBody();
            $inputUserType = $request->getParsedBodyParam('type', null);
            //El tipo puede venir como entero: lo pone el bloque de arriba cuando esta persona crea su organización.
            //Mirando solo `is_string()` se perdía, y quien creaba su organización acababa siendo usuario general.
            $inputUserType = is_int($inputUserType) ? (string) $inputUserType : (is_string($inputUserType) ? trim($inputUserType) : null);
            //Solo un tipo asignable: uno retirado o sin rol quedaría en la base sin rol ni etiqueta (H740 e).
            $signupType = static::publicSignupAssignableType($inputUserType, $organizationsEnabled);
            if ($signupType === null) {
                return self::publicSignupWithoutType($response, 'ni el tipo «' . $inputUserType . '» ni el general están entre los asignables (retirados o sin rol).');
            }
            $parsedBody['type'] = (string) $signupType;
            $parsedBody['status'] = (string) UsersModel::STATUS_USER_APPROVED_PENDING;

            //P39: el -10 solo vale de defecto para los tipos sin organización (UserTypes::requiresOrganization()), y aquí no se admite ninguno
            //de esos tipos: sin organización el alta falla con su mensaje —lo dice register()— y queda en el log.
            if (!array_key_exists('organization', $parsedBody)) {
                log_exception(new \RuntimeException(
                    'Alta pública por API sin organización para el tipo de usuario «' . $parsedBody['type'] . '»: no se aplica el -10 (P39).'
                ));
            }

            //La que se crea aquí mismo no cuenta: su encargado se aprueba con ella.
            $request = $request->withParsedBody($parsedBody)->withAttribute(UsersController::ATTRIBUTE_EXTERNAL_SIGNUP_TO_EXISTING_ORGANIZATION, $organizationCreated === null);

            $controller = new UsersController();
            $response = $controller->createUserFromRequest($request, $response);

            //Acciones de REGISTRO EXTERNO PERSONALIZADO - INICIO
            $creationSuccess = json_decode($response->getBody()->__toString(), true)['success'];
            $username = $request->getParsedBodyParam('username');
            $phoneCode = $request->getParsedBodyParam('phoneCode');
            $phoneNumber = $request->getParsedBodyParam('phoneNumber');
            //Un prefijo que no es de ningún país activo no se guarda, pero no deshace el alta: se dice en la respuesta.
            $phoneCodeRejected = ($phoneCode !== null && !is_string($phoneCode)) || !CountryMapper::acceptsPhoneCode(is_string($phoneCode) ? $phoneCode : null, null);
            if ($phoneCodeRejected) {
                $phoneCode = null;
            }
            $userCreated = false;
            if ($creationSuccess) {
                $userByUsername = UsersModel::getBy(is_string($username) ? mb_strtolower($username) : '', 'username', [], null, true);
                if ($userByUsername !== null) {
                    $userCreated = true;
                    //Viene de registrar al usuario justo arriba: garantizar su perfil aquí es
                    //legítimo, y es idempotente si el alta ya lo creó.
                    $profileUser = UserProfileMapper::ensureFor((int) $userByUsername->id) ? UserProfileMapper::getProfile((int) $userByUsername->id) : null;
                    if ($profileUser !== null) {
                        $profileUser->phoneCode = $phoneCode;
                        $profileUser->phoneNumber = $phoneNumber;
                        $profileUser->update();
                    }
                    if ($organizationCreated !== null) {
                        $organizationCreated->administrator = $userByUsername->id;
                        $organizationCreated->update();
                    }

                    //Envío de correo - INICIO
                    //El asunto y el cuerpo, con su definición del catálogo de correos: la misma que pinta la vista previa.
                    $mailDefinition = new ApiUserCreatedMail();
                    $mailData = ['name' => (string) $userByUsername->getFullName(), 'renderer' => $this->helpController];
                    $mailer = new Mailer();
                    $mailConfig = new MailConfig;
                    $subject = $mailDefinition->subject($mailData);
                    $mailer->setFrom($mailConfig->user(), $mailConfig->name());
                    $mailer->addAddress($userByUsername->email, $userByUsername->getFullName());
                    $mailer->isHTML(true);
                    $mailer->Subject = mb_convert_encoding($subject, 'UTF-8');
                    $mailer->Body = $mailDefinition->render($mailData);
                    if (!$mailer->checkSettedSMTP()) {
                        $mailer->asSystemMailer();
                    }
                    $mailer->send();
                    //Envío de correo - FIN

                }
            }

            if ($userCreated && $phoneCodeRejected) {
                $creationResult = $response->getRawJsonDataInserted();
                if ($creationResult instanceof ResultOperations) {
                    $creationResult->setMessage(trim($creationResult->getMessage() . ' ' . __(LOCATIONS_LANG_GROUP, 'El prefijo telefónico no es de ningún país activo.')));
                    $response = $response->withJson($creationResult);
                }
            }

            if ($organizationCreated !== null && !$userCreated) {
                //Se creó PARA este usuario y no llegó a haberlo: se retira como la retira el módulo (status DELETED),
                //que es lo que dejan fuera el listado, las aprobaciones y la comprobación de nit repetido.
                $organizationCreated->status = OrganizationMapper::DELETED;
                $organizationCreated->update();
                log_exception(new \RuntimeException(
                    'Alta pública por API: el usuario no se creó y se retiró la organización ' . $organizationCreated->id . ' que se había creado para él.'
                ));
            }
            //Acciones de REGISTRO EXTERNO PERSONALIZADO - FIN

        } elseif ($actionType == 'edit') {

            if ($method !== 'POST') {
                throw new NotFoundException($request, $response);
            }

            $currentUser = getLoggedFrameworkUser();

            //Verificar que la sesión está activa
            if ($currentUser !== null) {

                //id, obligatorio; opcionales: username, email, is_profile, current-password, password, password2,
                //firstname y first_lastname.
                $parsedBody = $request->getParsedBody();
                $userID = (int) $request->getParsedBodyParam('id', null);

                //parámetro => columna: eran el mismo texto y dejaron de serlo.
                $availableParams = [
                    'username' => 'username',
                    'email' => 'email',
                    'firstname' => 'firstname',
                    'first_lastname' => 'firstLastname',
                ];

                $isSameUser = $userID == $currentUser->id;
                $userMapper = null;

                if ($isSameUser) {

                    if (Validator::isInteger($userID)) {

                        $userMapper = new UsersModel($userID);
                        $parsedBody['is_profile'] = true;

                        if ($userMapper->id !== null) {

                            $availableFields = array_merge(array_keys($userMapper->getFields()), array_keys($userMapper->getMetaProperties()));

                            foreach ($availableParams as $paramName => $fieldName) {
                                if (!array_key_exists($paramName, $parsedBody) && in_array($fieldName, $availableFields) && $fieldName !== 'meta') {
                                    $specialBehaviour = [
                                        'TEST' => function ($mapper) {
                                            return '';
                                        },
                                    ];
                                    $parsedBody[$paramName] = array_key_exists($fieldName, $specialBehaviour) ? ($specialBehaviour[$fieldName])($userMapper) : $userMapper->$fieldName;
                                }
                            }
                        }
                    } else {
                        return throw403($request, [
                            'line' => __LINE__,
                            'file' => __FILE__,
                        ]);
                    }

                    $request = $request->withParsedBody($parsedBody);

                    $controller = new UsersController();
                    $response = $controller->edit($request, $response);

                    $arrayBodyResponse = json_decode($response->getBody()->__toString(), true);

                    if ($arrayBodyResponse['success'] && $userMapper !== null && $userMapper->id !== null) {
                        LogsMapper::addLogSafe(LogsMapper::MSG_UPDATE_PROFILE, [
                            '%username%' => $userMapper->username,
                        ], 'id', $userMapper->id, UsersModel::TABLE);
                    }

                } else {
                    return throw403($request, [
                        'line' => __LINE__,
                        'file' => __FILE__,
                    ]);
                }

            } else {
                return throw403($request, [
                    'line' => __LINE__,
                    'file' => __FILE__,
                ]);
            }
        } elseif ($actionType == 'profile-image') {

            if ($method !== 'POST') {
                throw new NotFoundException($request, $response);
            }

            $currentUser = getLoggedFrameworkUser();

            //Verificar que la sesión está activa
            if ($currentUser !== null) {

                //id - OBLIGATORIO
                $parsedBody = $request->getParsedBody();
                $userID = (int) $request->getParsedBodyParam('id', null);

                $isSameUser = $userID == $currentUser->id;
                $userMapper = null;

                if ($isSameUser) {

                    if (Validator::isInteger($userID)) {

                        $userMapper = new UsersModel($userID);

                        if ($userMapper->id !== null) {

                            $parsedBody['user_id'] = $userID;
                        } else {
                            return throw403($request, [
                                'line' => __LINE__,
                                'file' => __FILE__,
                            ]);
                        }
                    } else {
                        return throw403($request, [
                            'line' => __LINE__,
                            'file' => __FILE__,
                        ]);
                    }

                    $request = $request->withParsedBody($parsedBody);

                    $controller = new AvatarController();
                    $response = $controller->register($request, $response);

                    $arrayBodyResponse = json_decode($response->getBody()->__toString(), true);

                    if ($arrayBodyResponse['success'] && $userMapper !== null && $userMapper->id !== null) {
                        LogsMapper::addLogSafe(LogsMapper::MSG_UPDATE_PROFILE_IMAGE, [
                            '%username%' => $userMapper->username,
                        ], 'id', $userMapper->id, UsersModel::TABLE);
                    }

                } else {
                    return throw403($request, [
                        'line' => __LINE__,
                        'file' => __FILE__,
                    ]);
                }
            } else {
                return throw403($request, [
                    'line' => __LINE__,
                    'file' => __FILE__,
                ]);
            }
        } elseif ($actionType == 'get-data-user') {

            if ($method !== 'GET') {
                throw new NotFoundException($request, $response);
            }

            $currentUser = getLoggedFrameworkUser();

            //Verificar que la sesión está activa
            if ($currentUser !== null) {

                //id - OBLIGATORIO
                $parsedBody = $request->getParsedBody();
                $userID = (int) $request->getQueryParam('id', null);

                $isSameUser = $userID == $currentUser->id;

                if ($isSameUser) {

                    $userMapper = new UsersModel($userID);

                    if ($userMapper->id !== null) {

                        $userLoginData = $userMapper->humanReadable();

                        $avatar = AvatarModel::getAvatar($userMapper->id);
                        $userLoginData['misc'] = [
                            'avatar' => $avatar,
                        ];
                        //Lista NEGRA, no blanca: los excluidos de files/dev/login-user-data-declared.json que no deben salir nunca.
                        unset($userLoginData['password']);
                        unset($userLoginData['meta']);
                        unset($userLoginData['failedAttempts']);
                        unset($userLoginData['sessionsValidFrom']);

                        foreach ($userLoginData as $k => $i) {
                            if (str_contains($k, 'META:')) {
                                unset($userLoginData[$k]);
                                $userLoginData['misc'][str_replace('META:', '', $k)] = $i;
                            }
                        }

                        $response = $response->withJson([
                            'userData' => $userLoginData,
                        ]);
                    } else {
                        return throw403($request, [
                            'line' => __LINE__,
                            'file' => __FILE__,
                        ]);
                    }
                } else {
                    return throw403($request, [
                        'line' => __LINE__,
                        'file' => __FILE__,
                    ]);
                }
            } else {
                return throw403($request, [
                    'line' => __LINE__,
                    'file' => __FILE__,
                ]);
            }
        } elseif ($actionType == 'recovery-password') {

            if ($method !== 'POST') {
                throw new NotFoundException($request, $response);
            }

            $controller = new RecoveryPasswordController();

            //Parámetros
            $params = $request->getParsedBody();
            //Un cuerpo que no es un objeto llega como null: 400, no un TypeError.
            if (!is_array($params)) {
                return RecoveryPasswordController::notAnObjectResponse($response, ['send_mail' => false], $controller->getMessage(RecoveryPasswordController::MISSING_OR_UNEXPECTED_PARAMS));
            }

            //Conjunto posible de datos para autenticación
            $requerido = [
                'username',
            ];

            //Verificar que el grupo de datos para solicitados esté completo
            $parametros_ok = require_keys($requerido, $params) === true && count($requerido) === count($params);
            if ($parametros_ok && !RecoveryPasswordController::allStrings($params, $requerido)) {
                return RecoveryPasswordController::notAnObjectResponse($response, ['send_mail' => false], $controller->getMessage(RecoveryPasswordController::MISSING_OR_UNEXPECTED_PARAMS));
            }

            if ($parametros_ok) {

                //Se responde ya y el código se crea y se envía después (RespondFirst): el tiempo no dice si el usuario existe.
                $username = trim((string) $params['username']);
                $response = RespondFirst::json($response, [
                    'send_mail' => true,
                    'error' => RecoveryPasswordController::NO_ERROR,
                    'message' => OTPRateLimiter::uniformOTPMessage(),
                ], function () use ($controller, $username): void {
                    $usuario = $controller->requestRecoveryCode($username, true);
                    if ($usuario !== null) {
                        LogsMapper::addLogSafe(LogsMapper::MSG_REQUEST_PASSWORD_RECOVERY, [
                            '%username%' => $usuario->username,
                        ], 'id', $usuario->id, UsersModel::TABLE);
                    }
                });
            } else {
                $response = $response->withJson([
                    'send_mail' => false,
                    'error' => RecoveryPasswordController::MISSING_OR_UNEXPECTED_PARAMS,
                    'message' => $controller->getMessage(RecoveryPasswordController::MISSING_OR_UNEXPECTED_PARAMS),
                ]);
            }

        } elseif ($actionType == 'change-password-code') {

            if ($method !== 'POST') {
                throw new NotFoundException($request, $response);
            }

            $parsedBody = $request->getParsedBody();
            $request = $request->withParsedBody($parsedBody);

            $controller = new RecoveryPasswordController();
            $response = $controller->newPasswordCreateCode($request, $response, []);

            $arrayBodyResponse = json_decode($response->getBody()->__toString(), true);

            if (is_array($arrayBodyResponse) && ($arrayBodyResponse['success'] ?? false) === true && is_array($parsedBody) && is_string($parsedBody['username'] ?? null)) {
                $usuario = $controller->resolveUser(trim($parsedBody['username']));
                if ($usuario !== null) {
                    LogsMapper::addLogSafe(LogsMapper::MSG_PASSWORD_RECOVERY_BY_CODE, [
                        '%username%' => $usuario->username,
                    ], 'id', $usuario->id, UsersModel::TABLE);
                }
            }
        } elseif ($actionType == 'renew-session') {

            //Renovar la sesión de una app (ADR 0092 §4): solo POST y sin sesión; todo lo decide la fila.
            if ($method !== 'POST') {
                throw new NotFoundException($request, $response);
            }
            $response = \PiecesPHP\UserSystem\Authentication\AppSessionRenewal::handle($request, $response);

        } else {
            throw new NotFoundException($request, $response);
        }

        return $response;
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function cronJobs(Request $request, Response $response)
    {

        $request = $request->withHeader('Accept', 'application/json');

        //Cron cada minuto: curl -X GET -H "Cron-Job-Key: LLAVE" https://domain.tld/core/api/cron-jobs/run (la franja la pone
        //cada tarea). La clave, solo en la cabecera: como parámetro GET quedaría en los registros de acceso.
        $actionType = $request->getAttribute('actionType');
        $method = mb_strtoupper($request->getMethod());

        $CronJobKey = get_config('CronJobKey');
        //FALLA CERRADA: sin secure-keys/cronjob la clave es '', y '' === '' dejaba pasar una petición sin cabecera.
        if (!is_string($CronJobKey) || $CronJobKey === '') {
            log_exception(new \RuntimeException('cron-jobs: CronJobKey no está configurada; la ruta responde 403.'));
            return throw403($request, [
                'line' => __LINE__,
                'file' => __FILE__,
            ]);
        }
        $cronJobKeyIsValid = self::cronJobKeyAccepted($CronJobKey, $request->getHeaderLine('Cron-Job-Key'));

        if (!$cronJobKeyIsValid) {
            return throw403($request, [
                'line' => __LINE__,
                'file' => __FILE__,
            ]);
        }

        $responseJSON = [
            'TasksRuns' => [],
        ];

        if ($actionType == 'run') {

            if ($method !== 'GET') {
                throw new NotFoundException($request, $response);
            }

            $responseJSON['TasksRuns']["CheckWorking"] = true;

            $systemCronjobs = CronJobTask::getCronJobs();
            $now = new \DateTime();
            foreach ($systemCronjobs as $cronTask) {
                //run(): franja, ventana, intentos, bloqueo y estado. La respuesta no lleva la traza.
                $responseJSON['TasksRuns'][$cronTask->getName()] = $cronTask->setTriggeredBy(TaskRunMapper::TRIGGER_HTTP)->run($now);
            }

        } else {
            throw new NotFoundException($request, $response);
        }

        return $response->withJson($responseJSON);
    }

    /**
     * Si la petición trae la clave del cron. Falla cerrada: sin clave configurada no pasa nada.
     *
     * @param mixed $configuredKey get_config('CronJobKey')
     * @param string $headerKey La cabecera Cron-Job-Key; el parámetro de consulta no se acepta (queda en los logs de acceso)
     * @return bool
     */
    protected static function cronJobKeyAccepted($configuredKey, string $headerKey): bool
    {
        if (!is_string($configuredKey) || $configuredKey === '') {
            return false;
        }
        return $headerKey !== '' && hash_equals($configuredKey, $headerKey);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function externalActions(Request $request, Response $response)
    {

        $context = $request->getAttribute('context');
        $actionType = $request->getAttribute('actionType');
        $method = mb_strtoupper($request->getMethod());

        $apiHandler = new APIExternalAdapterExample('user@domain.tld', '123456');
        $hasValidToken = $apiHandler->verifyCurrentAuthToken();
        if (!$hasValidToken) {
            $apiHandler->login();
        }

        if ($context == 'context') {

            if ($actionType == 'action') {

                if ($method !== 'GET') {
                    throw new NotFoundException($request, $response);
                }

                $responseJSON = [];
                $response = $response->withJson($responseJSON);

            } else {
                throw new NotFoundException($request, $response);
            }

        } else {
            throw new NotFoundException($request, $response);
        }

        return $response;
    }

    /**
     * Quién puede traducir con IA. Sin opción (nunca guardada), los seis tipos (P202); guardada y sin forma de lista, solo
     * root: falla cerrada (H311). Lo que no es un tipo conocido se descarta, y root siempre puede.
     *
     * @param mixed $option El valor de TRANSLATION_AI_USER_TYPES_CONFIG
     * @return int[]
     */
    public static function translationUserTypes($option): array
    {
        $known = UserTypes::codes();
        if ($option === false || $option === null) {
            return $known;
        }
        //Llega de la base como lista, o como objeto (H304).
        if ($option instanceof \stdClass) {
            $option = get_object_vars($option);
        }
        $types = [UsersModel::TYPE_USER_ROOT];
        if (!is_array($option)) {
            return $types;
        }
        foreach ($option as $type) {
            if (Validator::isInteger($type) && in_array((int) $type, $known, true)) {
                $types[] = (int) $type;
            }
        }
        return array_values(array_unique($types));
    }

    /**
     * Si el usuario conectado está en la lista de quién traduce con IA (Configuración › IA). Cada traducción gasta créditos
     * de pago del proveedor. Se pregunta al atender, con las opciones de la base ya aplicadas (P208 b).
     *
     * @return bool
     */
    public static function currentUserCanTranslate(): bool
    {
        $user = getLoggedFrameworkUser();
        if ($user === null) {
            return false;
        }
        //Con la capacidad registrada, una sola fuente: la puerta (ai_center, o lo de antes por la capa de los heredados).
        if (AICapabilityRegistry::get('translation') !== null) {
            return (int) $user->type === UsersModel::TYPE_USER_ROOT || in_array((int) $user->type, AIGateway::settingsFor('translation')['userTypes'], true);
        }
        return in_array((int) $user->type, self::translationUserTypes(get_config(self::TRANSLATION_AI_USER_TYPES_CONFIG)), true);
    }

    /**
     * Si la traducción con IA está disponible: el interruptor general y el de la capacidad, en la puerta. Sin la capacidad
     * registrada, la casilla de antes.
     *
     * @return bool
     */
    public static function translationAIAvailable(): bool
    {
        if (AICapabilityRegistry::get('translation') !== null) {
            return AIGateway::isEnabled() && AIGateway::settingsFor('translation')['enabled'];
        }
        return (bool) get_config('translationAIEnable');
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

        $publications = $allRoles;

        $news = $allRoles;

        //Root y administradores (P459); la lista de quién traduce con IA recorta además la IA, al atender.
        $translations = [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL];

        $usersActions = $allRoles;

        $cronJobs = $allRoles;

        $reports = $allRoles;

        $externalActions = $allRoles;

        $other = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
        ];

        $routes = [];
        $routesGeneral = [

            //──── GET|POST ───────────────────────────────────────────────────────────────────────────────
            //JSON
             ...(\Publications\PublicationsRoutes::ENABLE ? [new Route( //Rutas de publicaciones
                "{$startRoute}/publications/{context}/{actionType}[/]",
                $classname . ':publications',
                self::$baseRouteName . '-publications-actions',
                'GET',
                true,
                null,
                $publications,
            )] : []),
            //Con Noticias apagado no se registra: su manejador lee las tablas del módulo, que pueden no existir (H381).
             ...(\News\NewsRoutes::ENABLE ? [new Route( //Rutas de noticias
                "{$startRoute}/news/{actionType}[/]",
                $classname . ':news',
                self::$baseRouteName . '-news-actions',
                'GET',
                true,
                null,
                $news,
            )] : []),
            //@codigo-comentado · Ruta de muestra para acciones sobre una API externa.
            //new Route( //Acciones sobre API externa (muestra)
            //    "{$startRoute}/external/{context}/{actionType}[/]",
            //    $classname . ':externalActions',
            //    self::$baseRouteName . '-external-actions',
            //    'GET|POST',
            //    false,
            //    null,
            //    $externalActions,
            //),

        ];
        $routesUsers = [

            //──── GET|POST ───────────────────────────────────────────────────────────────────────────────
            //JSON
            new Route( //Acciones sobre el módulo de usuarios
                "{$startRoute}/users/{actionType}[/]",
                $classname . ':usersActions',
                self::$baseRouteName . '-users-actions',
                'GET|POST',
                false,
                null,
                $usersActions,
            ),

        ];
        $routesTranslation = [

            //──── GET|POST ───────────────────────────────────────────────────────────────────────────────
            //JSON
            new Route( //Rutas de traducciones (corta)
                "{$startRoute}/translations[/]",
                $classname . ':translations',
                self::$baseRouteName . '-translations-actions',
                'GET|POST',
                true,
                null,
                $translations,
                [
                    'actionType' => 'translate',
                ]
            ),
            new Route( //Rutas de traducciones (larga)
                "{$startRoute}/translations/{actionType}[/]",
                $classname . ':translations',
                self::$baseRouteName . '-translations-actions-full',
                'GET|POST',
                true,
                null,
                $translations
            ),

        ];
        $routesReports = [
            //──── GET|POST ───────────────────────────────────────────────────────────────────────────────
            new Route( //Rutas de reportes
                "{$startRoute}/reports/{actionType}[/]",
                $classname . ':reports',
                self::$baseRouteName . '-reports-actions',
                'GET|POST',
                false,
                null,
                $reports,
            ),
        ];
        $routesCronJobs = [
            new Route( //Acciones sobre el módulo de usuarios
                "{$startRoute}/cron-jobs/{actionType}[/]",
                $classname . ':cronJobs',
                self::$baseRouteName . '-cron-jobs',
                'GET|POST',
                false,
                null,
                $cronJobs,
            ),
        ];

        if (APIRoutes::ENABLE) {
            $routes = array_merge($routes, $routesGeneral);
        }

        if (APIRoutes::ENABLE_CRONJOBS) {
            $routes = array_merge($routes, $routesCronJobs);
        }

        if (APIRoutes::ENABLE_TRANSLATIONS) {
            $routes = array_merge($routes, $routesTranslation);
        }

        if (APIRoutes::ENABLE_USERS) {
            $routes = array_merge($routes, $routesUsers);
            Utf8InputMiddleware::passwordFields(self::$baseRouteName . '-users-actions', ['current-password'], ['password', 'password2', 'passwordConfirm', 'repassword']);
        }

        if (APIRoutes::ENABLE_REPORTS) {
            $routes = array_merge($routes, $routesReports);
        }

        if (APIRoutes::ENABLE || APIRoutes::ENABLE_TRANSLATIONS || APIRoutes::ENABLE_USERS || APIRoutes::ENABLE_REPORTS || APIRoutes::ENABLE_CRONJOBS) {
            $group->register($routes);

            $group->addMiddleware(function (\PiecesPHP\Core\Routing\RequestRoute $request, $handler) {
                return (new DefaultAccessControlModules(self::$baseRouteName . '-', function (string $name, array $params) {
                    return self::routeName($name, $params);
                }))->getResponse($request, $handler);
            });
        }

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
