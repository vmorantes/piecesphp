<?php

/**
 * APIRoutes.php
 */

namespace API;

use API\Adapters\BlobStorageAzureAdapter;
use API\Adapters\SpeechToTextAzureAdapter;
use API\Adapters\SpeechToTextGroqAdapter;
use API\Controllers\APIController;
use PiecesPHP\AI\AICapability;
use PiecesPHP\AI\AICapabilityRegistry;
use PiecesPHP\AI\AIGateway;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\MailCatalog\Definitions\ApiUserCreatedMail;
use PiecesPHP\MailCatalog\Definitions\RecoveryPasswordMail;
use PiecesPHP\MailCatalog\MailCatalog;
use PiecesPHP\UserSystem\UserTypes;

/**
 * APIRoutes.
 *
 * @package     API
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2023
 */
class APIRoutes
{

    /**
     * @var boolean
     */
    private static $init = false;

    const ENABLE = API_MODULE;
    const ENABLE_CRONJOBS = API_CRONJOBS;
    const ENABLE_TRANSLATIONS = API_TRANSLATION_MODULE;
    const ENABLE_USERS = API_USERS;
    const ENABLE_PUBLIC_SIGNUP = API_PUBLIC_SIGNUP;
    const ENABLE_REPORTS = API_REPORTS;

    /**
     * @param RouteGroup $groupAdministration
     * @return RouteGroup[] Con los índices groupAdministration
     */
    public static function routes(RouteGroup $groupAdministration)
    {
        if (self::ENABLE || self::ENABLE_TRANSLATIONS || self::ENABLE_USERS || self::ENABLE_REPORTS || self::ENABLE_CRONJOBS) {

            $groupAdministration = APIController::routes($groupAdministration);

            APILang::injectLang();

            //Los correos de los usuarios por la API (el alta y el código de recuperación), en el catálogo de correos.
            if (self::ENABLE_USERS) {
                MailCatalog::register(new ApiUserCreatedMail(), 'API');
                MailCatalog::register(new RecoveryPasswordMail(true), 'API');
            }

            //La traducción, en el centro de mando de la IA (ADR 0074), con los valores por omisión de hoy.
            if (self::ENABLE_TRANSLATIONS) {
                AICapabilityRegistry::register(new AICapability(
                    'translation',
                    fn(): string => __(APILang::LANG_GROUP, 'Traducción con IA'),
                    AICapability::PROVIDER_CHAT,
                    true,
                    UserTypes::codes(),
                    0,
                    AICapability::PERIOD_ACCUMULATED,
                    //Lo de antes del centro (hasta la 11.0.0): la casilla y quién traduce. La cuota de Configuración › IA no se
                    //hereda aún: es «Solo informativo» y limitar sin poder reiniciar dejaría sin traducción a quien la pasó.
                    static function (): array {
                        $legacy = ['userTypes' => APIController::translationUserTypes(get_config(APIController::TRANSLATION_AI_USER_TYPES_CONFIG))];
                        $enabled = get_config('translationAIEnable');
                        if (is_bool($enabled)) {
                            $legacy['enabled'] = $enabled;
                        }
                        return $legacy;
                    },
                ));
                //Las URL de las traducciones dinámicas, del servidor: vacías sin permiso, y así el navegador no pide nada (H642).
                \PiecesPHP\Core\Routing\InvocationStrategy::appendBeforeCallMethod(function () {
                    $register = ['actionType' => 'registerGroup'];
                    $translate = ['actionType' => 'translateGroup'];
                    $canTranslate = APIController::translationAIAvailable() && APIController::currentUserCanTranslate() && APIController::allowedRoute('translations-actions-full', $translate);
                    $registerURL = APIController::allowedRoute('translations-actions-full', $register) ? (string) APIController::routeName('translations-actions-full', $register) : '';
                    add_to_front_configurations('dynamicTranslationsEndpoints', [
                        'register' => $registerURL,
                        'translate' => $canTranslate ? (string) APIController::routeName('translations-actions-full', $translate) : '',
                        //Con la IA encendida y translate vacía (fuera de la lista), el navegador no registra: taparía la traducción.
                        //Sin register, false: quien no puede registrar no aprende si la IA está encendida.
                        'aiEnabled' => $registerURL !== '' && APIController::translationAIAvailable(),
                    ]);
                });
            }

            //La voz a texto, en el centro de mando de la IA (ADR 0077 §6): apagada, solo root y mensual hasta que se configure.
            AICapabilityRegistry::register(new AICapability(
                AIGateway::SPEECH_CAPABILITY,
                fn(): string => __(APILang::LANG_GROUP, 'Voz a texto'),
                AICapability::PROVIDER_SPEECH,
                false,
                [],
                0,
                AICapability::PERIOD_MONTHLY,
            ));

            \PiecesPHP\Core\Routing\InvocationStrategy::appendBeforeCallMethod(function () {
                self::init();
            });

        }

        //Inicializaciones independientes de la API
        BlobStorageAzureAdapter::init();
        SpeechToTextAzureAdapter::init();
        SpeechToTextGroqAdapter::init();

        return [
            'groupAdministration' => $groupAdministration,
        ];
    }

    /**
     * @return void|null
     */
    public static function init()
    {

        if (!self::$init) {

            $currentUser = getLoggedFrameworkUser();

            if ($currentUser === null) {
                return null;
            }

            $currentUserType = (int) $currentUser->type;

        }

        self::$init = true;

    }

}
