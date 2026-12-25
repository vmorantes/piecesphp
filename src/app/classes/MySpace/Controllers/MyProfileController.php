<?php

/**
 * MyProfileController.php
 */

namespace MySpace\Controllers;

use Directory\DirectoryRoutes;
use Directory\Geo\PersonsGeoSource;
use MySpace\Exceptions\SafeException;
use MySpace\MySpaceLang;
use MySpace\MySpaceRoutes;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\App\Locations\Mappers\CountryMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Utilities\ReturnTypes\ResultOperations;
use PiecesPHP\Core\Validation\Parameters\Exceptions\InvalidParameterValueException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\MissingRequiredParameterException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\ParsedValueException;
use PiecesPHP\Core\Validation\Parameters\Parameter;
use PiecesPHP\Core\Validation\Parameters\Parameters;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\Geo\GeoRoutes;
use PiecesPHP\Geo\GeoSourceRegistry;
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;

/**
 * MyProfileController.
 *
 * @package     MySpace\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 */
class MyProfileController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'my-profile';
    /**
     * @var string
     */
    protected static $baseRouteName = 'my-profile-admin';

    /**
     * @var HelperController
     */
    protected $helpController = null;

    const BASE_JS_DIR = 'js';
    const BASE_CSS_DIR = 'css';
    const LANG_GROUP = MySpaceLang::LANG_GROUP;

    public function __construct()
    {
        parent::__construct();

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/my-profile');

        add_global_asset(MySpaceRoutes::staticRoute('globals-vars.css'), 'css');
        add_global_asset(MySpaceRoutes::staticRoute(self::BASE_CSS_DIR . '/my-profile.css'), 'css');

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function myProfileView(Request $request, Response $response)
    {
        //Sin el inicio automático del panel (autoInit): esta pantalla inicia sus selects y su mapa con su propio JS.
        remove_imported_asset('locations');
        import_locations([], false, true);
        set_custom_assets([
            MySpaceRoutes::staticRoute(self::BASE_JS_DIR . '/my-profile.js'),
        ], 'js');

        $currentUser = getLoggedFrameworkUserOrFail();
        $action = self::routeName('actions-save-profile');

        $title = __(self::LANG_GROUP, 'Mi perfil');
        $publicVisibilityTexts = self::publicVisibilityTexts(DirectoryRoutes::ENABLE, GeoRoutes::ENABLE && GeoSourceRegistry::get(PersonsGeoSource::KEY) !== null);
        $description = $publicVisibilityTexts['description'];
        set_title($title);

        $data = [];
        $data['action'] = $action;
        $data['langGroup'] = self::LANG_GROUP;
        $data['currentUser'] = $currentUser;
        $data['title'] = $title;
        $data['description'] = $description;
        $data['publicVisibleLabel'] = $publicVisibilityTexts['publicVisibleLabel'];
        $data['helpController'] = $this->helpController;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            $title,
        ];

        $this->helpController->render('panel/layout/header');
        if (UserTypes::shouldHaveProfile((int) $currentUser->type)) {
            $this->render('my-profile', $data);
        }
        $this->helpController->render('panel/layout/footer');

        return $response;
    }

    /**
     * La frase de la cabecera de «Mi perfil» y la etiqueta de su casilla de visibilidad: nombran solo dónde sale el perfil.
     * La persona sale en el mapa solo si su fuente está registrada, y la registra el Directorio.
     *
     * @param bool $inDirectory Si el Directorio está encendido
     * @param bool $onMap Si el mapa está encendido y enseña personas
     * @return array{description:string,publicVisibleLabel:string|null} Sin ninguno de los dos, '' y null: no se pintan, y
     *         sin la casilla el guardado no toca la visibilidad.
     */
    public static function publicVisibilityTexts(bool $inDirectory, bool $onMap): array
    {
        if ($inDirectory && $onMap) {
            return [
                'description' => __(self::LANG_GROUP, 'Lo que los demás ven de ti en el Directorio y en el mapa.'),
                'publicVisibleLabel' => __(self::LANG_GROUP, 'Mostrar mi perfil en el directorio y en el mapa'),
            ];
        }
        if ($inDirectory) {
            return [
                'description' => __(self::LANG_GROUP, 'Lo que los demás ven de ti en el Directorio.'),
                'publicVisibleLabel' => __(self::LANG_GROUP, 'Mostrar mi perfil en el directorio'),
            ];
        }
        if ($onMap) {
            return [
                'description' => __(self::LANG_GROUP, 'Lo que los demás ven de ti en el mapa.'),
                'publicVisibleLabel' => __(self::LANG_GROUP, 'Mostrar mi perfil en el mapa'),
            ];
        }
        return ['description' => '', 'publicVisibleLabel' => null];
    }

    /**
     * Guardar datos de perfil
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function saveProfileAction(Request $request, Response $response)
    {

        //──── Entrada ───────────────────────────────────────────────────────────────────────────

        //Definición de validaciones y procesamiento
        $expectedParameters = new Parameters([
            new Parameter(
                'jobPosition',
                null,
                function ($value) {
                    return is_string($value) && mb_strlen(trim($value)) > 0;
                },
                false,
                function ($value) {
                    return clean_string($value);
                }
            ),
            new Parameter(
                'phoneCode',
                null,
                function ($value) {
                    return (is_string($value) && mb_strlen(trim($value)) > 0) || is_null($value);
                },
                true,
                function ($value) {
                    return !is_null($value) ? clean_string($value) : null;
                }
            ),
            new Parameter(
                'phoneNumber',
                null,
                function ($value) {
                    return (is_string($value) && mb_strlen(trim($value)) > 0) || is_null($value);
                },
                true,
                function ($value) {
                    return !is_null($value) ? clean_string($value) : null;
                }
            ),
            new Parameter(
                'nationality',
                null,
                function ($value) {
                    return is_string($value) && mb_strlen(trim($value)) > 0;
                },
                false,
                function ($value) {
                    return clean_string($value);
                }
            ),
            new Parameter(
                'linkedinLink',
                null,
                function ($value) {
                    return (is_string($value) && mb_strlen(trim($value)) > 0) || is_null($value);
                },
                true,
                function ($value) {
                    return !is_null($value) ? clean_string($value) : null;
                }
            ),
            new Parameter(
                'websiteLink',
                null,
                function ($value) {
                    return (is_string($value) && mb_strlen(trim($value)) > 0) || is_null($value);
                },
                true,
                function ($value) {
                    return !is_null($value) ? clean_string($value) : null;
                }
            ),
            new Parameter(
                'country',
                null,
                function ($value) {
                    return Validator::isInteger($value);
                },
                false,
                function ($value) {
                    return Validator::isInteger($value) ? (int) $value : null;
                }
            ),
            new Parameter(
                'city',
                null,
                function ($value) {
                    return Validator::isInteger($value);
                },
                false,
                function ($value) {
                    return Validator::isInteger($value) ? (int) $value : null;
                }
            ),
            new Parameter(
                'latitude',
                null,
                function ($value) {
                    return is_null($value) || Validator::isDouble($value);
                },
                true,
                function ($value) {
                    return Validator::isDouble($value) ? (float) $value : null;
                }
            ),
            new Parameter(
                'longitude',
                null,
                function ($value) {
                    return is_null($value) || Validator::isDouble($value);
                },
                true,
                function ($value) {
                    return Validator::isDouble($value) ? (float) $value : null;
                }
            ),
            //P136: si el perfil se lista y se muestra. Sin enviar, no se toca.
            new Parameter(
                'publicVisible',
                null,
                function ($value) {
                    return in_array($value, ['0', '1', 0, 1], true) || is_null($value);
                },
                true,
                function ($value) {
                    return is_null($value) ? null : (int) $value;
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
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Perfil'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $successEditMessage = __(self::LANG_GROUP, 'Datos guardados.');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var string $jobPosition
             * @var string|null $phoneCode
             * @var string|null $phoneNumber
             * @var string $nationality
             * @var string|null $linkedinLink
             * @var string|null $websiteLink
             * @var int $country
             * @var int $city
             * @var double|null $latitude
             * @var double|null $longitude
             * @var string[] $affiliatedInstitutions
             */
            $id = getLoggedFrameworkUserOrFail()->id;
            $jobPosition = $expectedParameters->getValue('jobPosition');
            $phoneCode = $expectedParameters->getValue('phoneCode');
            $phoneNumber = $expectedParameters->getValue('phoneNumber');
            $nationality = $expectedParameters->getValue('nationality');
            $linkedinLink = $expectedParameters->getValue('linkedinLink');
            $websiteLink = $expectedParameters->getValue('websiteLink');
            $country = $expectedParameters->getValue('country');
            $city = $expectedParameters->getValue('city');
            $latitude = $expectedParameters->getValue('latitude');
            $longitude = $expectedParameters->getValue('longitude');
            $affiliatedInstitutions = $expectedParameters->getValue('affiliatedInstitutions');
            $publicVisible = $expectedParameters->getValue('publicVisible');

            try {

                //Un tipo sin perfil no tiene qué guardar: ensureFor() lo da por bueno sin crear la fila.
                if (!UserTypes::shouldHaveProfile((int) getLoggedFrameworkUserOrFail()->type)) {
                    throw new SafeException(__(self::LANG_GROUP, 'Su tipo de usuario no tiene perfil que guardar.'));
                }

                $lang = Config::get_default_lang();

                //Se valida antes de crear el perfil: un rechazo no escribe nada.
                $storedProfile = UserProfileMapper::getProfile($id);
                $storedPhoneCode = $storedProfile !== null ? $storedProfile->getLangData($lang, 'phoneCode') : null;
                $storedNationality = $storedProfile !== null ? $storedProfile->getLangData($lang, 'nationality') : null;
                if (!CountryMapper::acceptsPhoneCode($phoneCode, is_string($storedPhoneCode) ? $storedPhoneCode : null)) {
                    throw new SafeException(__(LOCATIONS_LANG_GROUP, 'El prefijo telefónico no es de ningún país activo.'));
                }
                if (!CountryMapper::acceptsDemonym($nationality, is_string($storedNationality) ? $storedNationality : null)) {
                    throw new SafeException(__(LOCATIONS_LANG_GROUP, 'La nacionalidad no es de ningún país activo.'));
                }

                if (($latitude === null) !== ($longitude === null)) {
                    throw new SafeException(__(self::LANG_GROUP, 'La latitud y la longitud van juntas: falta una de las dos.'));
                }

                $values = compact('jobPosition', 'phoneCode', 'phoneNumber', 'nationality', 'linkedinLink', 'websiteLink', 'country', 'city');
                //Sin coordenadas en el envío se conservan las guardadas, o su nulo: nunca 0.
                if ($latitude !== null && $longitude !== null) {
                    $values += compact('latitude', 'longitude');
                }
                //Se comprueba sobre lo guardado, o sobre un perfil vacío, antes de crear la fila.
                $draft = $storedProfile ?? new UserProfileMapper();
                self::fillProfile($draft, $lang, $values, $affiliatedInstitutions, $publicVisible);
                self::ensureStorable($draft);

                //Guardar el perfil propio ES el camino legítimo de creación: si aún no
                //existe la fila, se materializa aquí y no en un constructor.
                $mapper = UserProfileMapper::ensureFor($id) ? UserProfileMapper::getProfile($id) : null;
                //Null solo si el usuario no existe o la fila no se creó; aquí hay sesión, así que es un fallo de verdad.
                if ($mapper === null) {
                    throw new \Exception('No se pudo leer ni crear el perfil del usuario ' . $id);
                }

                self::fillProfile($mapper, $lang, $values, $affiliatedInstitutions, $publicVisible);

                $updated = $mapper->update();
                $resultOperation->setSuccessOnSingleOperation($updated);

                if ($updated) {

                    $resultOperation
                        ->setMessage($successEditMessage)
                        ->setValue('reload', false)
                        ->setValue('redirect', false)
                        ->setValue('redirect_to', self::routeName('list'));

                } else {

                    $resultOperation->setMessage($unknowErrorMessage);

                }

            } catch (SafeException $e) {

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
     * Pone en el perfil lo que llega del formulario, sin guardarlo.
     *
     * @param UserProfileMapper $mapper
     * @param string $lang
     * @param array<string,mixed> $values Propiedad => valor
     * @param string[] $affiliatedInstitutions
     * @param int|null $publicVisible Null si no se envió: no se toca
     * @return void
     */
    protected static function fillProfile(UserProfileMapper $mapper, string $lang, array $values, array $affiliatedInstitutions, ?int $publicVisible): void
    {
        foreach ($values as $property => $value) {
            $mapper->setLangData($lang, $property, $value);
        }
        $mapper->affiliatedInstitutions = $affiliatedInstitutions;
        if ($publicVisible !== null) {
            $mapper->publicVisible = $publicVisible;
        }
    }

    /**
     * Comprueba, antes de guardar, que todo lo que el registro va a escribir se puede guardar y volver a leer, `meta` incluida.
     *
     * @param EntityMapperExtensible $mapper Con sus valores nuevos ya puestos
     * @return void
     * @throws SafeException Si algo no se puede guardar o no se volvería a leer
     */
    protected static function ensureStorable(EntityMapperExtensible $mapper): void
    {
        $values = [];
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
            if (isset($read->meta->$name) && !$property->validateValue($read->meta->$name)) {
                $storable = false;
            }
        }
        if (!$storable) {
            throw new SafeException(__(self::LANG_GROUP, 'Hay un dato con caracteres o valores que no se pueden guardar. Revíselo e inténtelo de nuevo.'));
        }
    }

    /**
     * @inheritDoc
     */
    public function render(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        return parent::render(trim($name, '/'), $data, $mode, $format);
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        //Los perfiles que falten ya no se crean aquí, en cada petición (P266): el alta los crea, y bin/cli profiles-create-missing
        //rellena una vez los de una instalación anterior.

        //Rutas
        $routes = [];

        $groupSegmentURL = $group->getGroupSegment();

        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = ($lastIsBar ? '' : '/') . self::$URLDirectory;

        $classname = self::class;

        /**
         * @var int[]
         */
        $allRoles = UserTypes::codes();
        $saveProfile = $allRoles;
        $withProfile = UserTypes::profileTypes();

        $routes = [

            //──── GET ───────────────────────────────────────────────────────────────────────────────
            //HTML
            new Route(
                "{$startRoute}[/]",
                $classname . ':myProfileView',
                self::$baseRouteName . '-my-profile',
                'GET',
                true,
                null,
                $withProfile
            ),
            //JSON
            //──── POST ──────────────────────────────────────────────────────────────────────────────
            new Route( //Acción guardar el perfil
                "{$startRoute}/action/profile/save[/]",
                $classname . ':saveProfileAction',
                self::$baseRouteName . '-actions-save-profile',
                'POST',
                true,
                null,
                $saveProfile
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
