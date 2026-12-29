<?php

/**
 * GoogleReCaptchaV3Controller.php
 */

namespace PiecesPHP\GoogleReCaptchaV3\Controllers;

use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Http\HttpClient;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Validation\Parameters\Exceptions\InvalidParameterValueException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\MissingRequiredParameterException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\ParsedValueException;
use PiecesPHP\Core\Validation\Parameters\Parameter;
use PiecesPHP\Core\Validation\Parameters\Parameters;
use PiecesPHP\GoogleReCaptchaV3\GoogleReCaptchaV3Lang;
use PiecesPHP\Settings\ORM\SettingsModel;

/**
 * GoogleReCaptchaV3Controller.
 *
 * @package     PiecesPHP\GoogleReCaptchaV3\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2021
 */
class GoogleReCaptchaV3Controller extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'google-recaptcha-v3';
    /**
     * @var string
     */
    protected static $baseRouteName = 'google-recaptcha-v3';

    const LANG_GROUP = GoogleReCaptchaV3Lang::LANG_GROUP;
    /**
     * El nombre de su opción en la configuración: cambiarlo dejaría huérfana la ya guardada.
     */
    const CONFIG_NAME = 'GoogleReCaptchaV3Controller';
    /**
     * Segundos que se espera a Google; menos que los 10 del adaptador, para que la página reciba la respuesta.
     */
    const VERIFY_TIMEOUT = 8;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * La clave secreta de reCAPTCHA v3, cargada por api-keys.php. Null si no está configurada.
     *
     * @return string|null
     */
    public static function secretKey(): ?string
    {
        $secret = get_config('GoogleReCaptchaV3SecretKey');
        if (!is_string($secret) || mb_strlen(trim($secret)) === 0) {
            $secret = get_config('GoogleReCaptchaV3TestSecretKey');
        }
        if (!is_string($secret) || mb_strlen(trim($secret)) === 0) {
            log_exception(new \RuntimeException('reCAPTCHA v3 sin clave secreta: falta la clave recaptcha-v3-secret en las claves seguras (ver api-keys.php).'));
            return null;
        }
        return $secret;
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
                'token',
                null,
                function ($value) {
                    return is_string($value) && strlen(trim($value)) > 0;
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

        $responseJSON = [
            'message' => '',
            'verify' => [],
        ];

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var string $token
             */
            $token = $expectedParameters->getValue('token');

            $now = new \DateTime();
            $nowLess1Hour = (clone $now)->modify('-1 hour');
            //SIN CLAVE SECRETA NO SE PREGUNTA A GOOGLE: se responde rechazo (falla cerrada).
            $secretKey = self::secretKey();
            if ($secretKey === null) {
                $responseJSON['verify'] = (object) ['success' => false, 'score' => 0.0, 'token' => $token];
                return $response->withJson($responseJSON);
            }
            $requestHTTP = $this->verificationClient();
            $requestHTTP->request('siteverify', 'POST', [
                'secret' => $secretKey,
                'response' => $token,
            ]);
            $defaultResult = (object) [
                'success' => false,
                'challenge_ts' => $now->format('c'),
                'hostname' => $_SERVER['HTTP_HOST'],
                'score' => 0.0,
                'action' => 'submit',
            ];
            $recaptchaResult = $requestHTTP->getResponseParsedBody(HttpClient::MODE_PARSED_FROM_JSON);
            $recaptchaResult = $recaptchaResult instanceof \stdClass ? $recaptchaResult : (is_array($recaptchaResult) ? (object) $recaptchaResult : null);
            //SIN RESPUESTA NO HAY RESULTADO, y no es un rechazo: `verify` va vacío, el adaptador no lo da por bueno y reintenta.
            if ($recaptchaResult === null || !is_bool($recaptchaResult->success ?? null)) {
                return $response->withJson($responseJSON);
            }
            if (array_key_exists('error-codes', (array) $recaptchaResult)) {
                $captchaErrorCodes = ((array) $recaptchaResult)['error-codes'];
                if (is_array($captchaErrorCodes) && !empty($captchaErrorCodes)) {
                    $recaptchaResult = $defaultResult;
                }
            }
            $recaptchaResult->token = $token;
            //Verificar validez
            $recaptchaResult->success = ($recaptchaResult->score ?? 0.0) >= 0.5;

            $configElement = new SettingsModel(self::CONFIG_NAME);
            $tokens = (array) $configElement->value;
            $hasChanged = $recaptchaResult->success;

            if ($recaptchaResult->success) {
                $tokens[] = [
                    'date' => $now->format('Y-m-d H:i:s'),
                    'token' => $token,
                ];
            }

            foreach ($tokens as $indexToken => $valueToken) {
                $valueToken = (array) $valueToken;
                $dateAddedToken = new \DateTime($valueToken['date']);
                if ($dateAddedToken < $nowLess1Hour) {
                    unset($tokens[$indexToken]);
                    $hasChanged = true;
                }
            }

            //SOLO SI CAMBIÓ: la ruta es pública, y un token rechazado no tiene nada que guardar.
            if ($hasChanged) {
                $configElement->value = $tokens;
                if ($configElement->id === null) {
                    $configElement->name = self::CONFIG_NAME;
                    $configElement->save();
                } else {
                    $configElement->update();
                }
            }
            $responseJSON['verify'] = $recaptchaResult;

        } catch (MissingRequiredParameterException|ParsedValueException|InvalidParameterValueException $e) {

            $responseJSON['message'] = $e->getMessage();
            self::logMalformedRequest($e);

        } catch (\Exception $e) {

            //La ruta es pública: el texto de la excepción va al registro, nunca a la respuesta.
            $responseJSON['message'] = CustomSlimErrorHandler::genericMessage(log_exception($e));

        }

        return $response->withJson($responseJSON);
    }

    /**
     * El cliente con el que se pregunta a Google. Es un método para que las pruebas lo dirijan a un servidor local.
     *
     * @return HttpClient
     */
    protected function verificationClient(): HttpClient
    {
        return new HttpClient('https://www.google.com/recaptcha/api/', ['timeout' => self::VERIFY_TIMEOUT]);
    }

    /**
     * Anota una petición mal formada: el adaptador siempre manda un token de texto. Leve, y una sola entrada al día.
     *
     * @param \Exception $e La de Parameters: su texto lleva el nombre del parámetro y el tipo recibido, nunca el valor
     * @return void
     */
    private static function logMalformedRequest(\Exception $e): void
    {
        //Creada aquí y no la original: el registro agrupa por tipo, archivo y línea, y Parameters lanza desde varias.
        $notice = new \ErrorException('Comprobación de reCAPTCHA sin hacer: petición mal formada. ' . $e->getMessage(), 0, \E_USER_NOTICE, __FILE__, __LINE__);
        //RETORNO-IGNORADO: si no se puede anotar, no hay otro sitio donde decirlo, y la respuesta no cambia.
        GenericHandler::logSoft($notice, 'recaptcha-verify:malformed');
    }

    /**
     * @param string $token
     * @return bool
     */
    public static function verifyTokenCaptcha(string $token)
    {
        //Sin clave secreta ningún token pudo verificarse con Google: se rechaza (falla cerrada).
        if (self::secretKey() === null) {
            return false;
        }
        $configElement = new SettingsModel(self::CONFIG_NAME);
        if ($configElement->id === null) {
            $configElement->name = self::CONFIG_NAME;
            $configElement->value = [];
            $configElement->save();
            $configElement->id = $configElement->getLastInsertID();
        }
        $tokens = (array) $configElement->value;
        $existsToken = false;
        foreach ($tokens as $indexToken => $valueToken) {
            $valueToken = (array) $valueToken;
            if ($valueToken['token'] === $token) {
                $existsToken = true;
                unset($tokens[$indexToken]);
                break;
            }
        }
        if ($existsToken) {
            $configElement->value = $tokens;
            $configElement->update();
        }
        return $existsToken;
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

        $routes = [

            //──── POST ──────────────────────────────────────────────────────────────────────────────

            new Route( //Acción de verificar token
                "{$startRoute}/action/recaptcha-verify[/]",
                $classname . ':action',
                self::$baseRouteName . '-actions-verify',
                'POST'
            ),

        ];

        $group->register($routes);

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
