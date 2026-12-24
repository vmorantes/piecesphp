<?php

/**
 * ContactFormsController.php
 */

namespace App\Controller;

use Newsletter\Mappers\NewsletterSuscriberMapper;
use Newsletter\NewsletterRoutes;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Mailer;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Utilities\ReturnTypes\ResultOperations;
use PiecesPHP\Core\Validation\Parameters\Exceptions\InvalidParameterValueException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\MissingRequiredParameterException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\ParsedValueException;
use PiecesPHP\Core\Validation\Parameters\Parameter;
use PiecesPHP\Core\Validation\Parameters\Parameters;
use PiecesPHP\GoogleReCaptchaV3\Controllers\GoogleReCaptchaV3Controller;
use PiecesPHP\GoogleReCaptchaV3\GoogleReCaptchaV3Routes;
use PiecesPHP\MailCatalog\Definitions\ContactFormMail;
use PiecesPHP\MailCatalog\MailCatalogLang;
use PiecesPHP\SystemStatus\SystemAlert;
use PiecesPHP\SystemStatus\SystemAlertRegistry;
use PiecesPHP\UserSystem\ORM\UsersModel;
use \PiecesPHP\Core\Routing\RequestRoute as Request;
use \PiecesPHP\Core\Routing\ResponseRoute as Response;

/**
 * ContactFormsController.
 *
 * @package     App\Controller
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2020
 */
class ContactFormsController extends PublicAreaController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $baseRouteName = 'contact-forms';

    /**
     * @var string
     */
    private static $prefixNameRoutes = 'contact-forms';

    /**
     * @var string
     */
    private static $startSegmentRoutes = 'contact';

    /**
     * El aviso del panel: el formulario está encendido y `contact_form_recipients` no da ningún destinatario (H788).
     */
    public const ALERT_WITHOUT_RECIPIENTS = 'contact-form-without-recipients';

    /**
     * @var bool
     */
    private static $alertRegistered = false;

    /**
     * Cuántos campos de más entran en el cuerpo del correo como máximo; el resto se descarta.
     */
    public const EXTRA_FIELDS_LIMIT = 10;

    /**
     * Caracteres por valor de un campo de más; lo que pase se corta y termina en «…».
     */
    public const EXTRA_FIELD_LENGTH_LIMIT = 500;

    /**
     * Las etiquetas que ya pinta la vista del correo (mailing/generic-contact-form): un campo de más que se llame
     * igual se descarta, para que el visitante no imite las del sistema. Se comparan también traducidas.
     */
    private const MAIL_VIEW_LABELS = ['Nombre', 'E-mail', 'Asunto', 'Mensaje', 'Acepta que le envíen actualizaciones', 'Correo', 'Correo electrónico', 'Otros campos del formulario'];

    /**
     * Los campos que el formulario envía y la acción no lee (un teléfono, por ejemplo), para el cuerpo del correo.
     *
     * Solo nombres con forma segura; nunca los esperados, los que se llamen como una etiqueta de la vista del correo
     * ni los de protección (CAPTCHA, CSRF, tokens, contraseñas, secretos, OTP, PIN). La etiqueta sale del nombre, no
     * del HTML del cliente. Devuelve texto SIN escapar: lo escapa la vista del correo.
     *
     * @param array<mixed> $input El cuerpo de la petición
     * @param string[] $expectedNames Los nombres que ya lee la acción
     * @return array<int,array{label:string,value:string}>
     */
    public static function extraFields(array $input, array $expectedNames): array
    {
        $reserved = [];
        foreach (array_merge($expectedNames, self::MAIL_VIEW_LABELS) as $reservedLabel) {
            $reserved[self::normalizeLabel($reservedLabel)] = true;
            $reserved[self::normalizeLabel((string) __(LANG_GROUP, $reservedLabel))] = true;
        }
        $fields = [];
        foreach ($input as $fieldName => $rawValue) {
            if (count($fields) >= self::EXTRA_FIELDS_LIMIT) {
                break;
            }
            //Con /D: sin él, «name\n» casa y se salta la lista de esperados.
            if (!is_string($fieldName) || preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $fieldName) !== 1) {
                continue;
            }
            $label = trim((string) preg_replace(['/([a-z0-9])([A-Z])/', '/[_-]+/'], ['$1 $2', ' '], $fieldName));
            if (isset($reserved[self::normalizeLabel($label)]) || self::isProtectionField($label)) {
                continue;
            }
            if (is_array($rawValue)) {
                //Una lista de casillas (name="x[]"); lo anidado o con claves no se adivina.
                if (!array_is_list($rawValue) || count(array_filter($rawValue, fn ($item) => !is_scalar($item))) > 0) {
                    continue;
                }
                $rawValue = implode(', ', array_map(fn ($item) => (string) $item, $rawValue));
            }
            if (!is_scalar($rawValue)) {
                continue;
            }
            $value = mb_scrub((string) $rawValue, 'UTF-8');
            $value = trim((string) preg_replace('/[\s\x{0000}-\x{001F}\x{007F}]+/u', ' ', $value));
            if ($value === '') {
                continue;
            }
            if (mb_strlen($value) > self::EXTRA_FIELD_LENGTH_LIMIT) {
                $value = mb_substr($value, 0, self::EXTRA_FIELD_LENGTH_LIMIT) . '…';
            }
            $fields[] = ['label' => mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1), 'value' => $value];
        }
        return $fields;
    }

    /**
     * Minúsculas, sin acentos y sin nada que no sea letra o cifra: «E-mail», «email_» y «Email» son la misma.
     *
     * @param string $label
     * @return string
     */
    private static function normalizeLabel(string $label): string
    {
        $decomposed = \Normalizer::normalize(mb_strtolower($label), \Normalizer::FORM_D);
        return (string) preg_replace('/[^a-z0-9]+/', '', is_string($decomposed) ? $decomposed : mb_strtolower($label));
    }

    /**
     * Los de protección. Por subcadena, las raíces que no forman palabras comunes; por palabra entera (separada por
     * mayúscula, guion o cifra), las cortas que sí («pin» está en «spinner» y «opinion»; «otp», en «footprint»).
     *
     * @param string $label La etiqueta ya separada en palabras
     * @return bool
     */
    private static function isProtectionField(string $label): bool
    {
        $lower = mb_strtolower($label);
        if (preg_match('/captcha|turnstile|csrf|xsrf|token|nonce|passw|secret/', $lower) === 1) {
            return true;
        }
        $words = preg_split('/[^a-z]+/', $lower, -1, \PREG_SPLIT_NO_EMPTY);
        return count(array_intersect(is_array($words) ? $words : [], ['pwd', 'pass', 'passcode', 'otp', 'totp', 'pin', 'mfa'])) > 0;
    }

    /**
     * Destinatarios del formulario de contacto, leídos de la configuración.
     *
     * Falla cerrado: si `contact_form_recipients` no es una lista no vacía de direcciones válidas, devuelve una lista vacía.
     *
     * @return string[]
     */
    public static function recipients(): array
    {
        $configured = get_config('contact_form_recipients');
        if (!is_array($configured) || count($configured) === 0) {
            return [];
        }
        $recipients = [];
        foreach ($configured as $recipient) {
            $recipient = is_string($recipient) ? trim($recipient) : '';
            //filter_var y no Validator::isEmail(): ese consulta el DNS en cada llamada.
            if (filter_var($recipient, \FILTER_VALIDATE_EMAIL) === false) {
                return [];
            }
            $recipients[] = $recipient;
        }
        return $recipients;
    }

    /**
     * @param Request $req
     * @param Response $res
     * @return Response
     */
    public function contactMessage(Request $req, Response $res)
    {

        //──── Entrada ───────────────────────────────────────────────────────────────────────────

        //Definición de validaciones y procesamiento
        $expectedParameters = new Parameters([
            new Parameter(
                'from',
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
                'name',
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
                'email',
                null,
                function ($value) {
                    return is_string($value) && mb_strlen(trim($value)) > 0;
                },
                false,
                function ($value) {
                    return clean_string($value);
                }
            ),
            //Opcional: sin él, o vacío, ContactFormMail pone el asunto por defecto.
            new Parameter(
                'subject',
                '',
                function ($value) {
                    return is_null($value) || is_string($value);
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : '';
                }
            ),
            new Parameter(
                'message',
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
                'updates',
                false,
                function ($value) {
                    return (is_string($value) && $value === 'yes') || is_bool($value);
                },
                true,
                function ($value) {
                    return $value === true ? true : ($value === 'yes');
                }
            ),
            new Parameter(
                'tokenCaptcha',
                '',
                function ($value) {
                    return is_null($value) || (is_string($value) && mb_strlen(trim($value)) > 0);
                },
                true,
                function ($value) {
                    return !is_null($value) ? clean_string($value) : '';
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $req->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(LANG_GROUP, 'Mensaje'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $successMessage = __(LANG_GROUP, 'El mensaje ha sido enviado.');
        $unknowErrorMessage = __(LANG_GROUP, 'Ha ocurrido un error desconocido, intente más tarde.');
        $unknowErrorWithValuesMessage = __(LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');
        $captchaFailErrorMessage = __(LANG_GROUP, 'CAPTCHA_FAIL');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var string $from
             * @var string $name
             * @var string $email
             * @var string $subject
             * @var string $message
             * @var bool $updates
             * @var string $tokenCaptcha
             */
            $from = $expectedParameters->getValue('from');
            $name = $expectedParameters->getValue('name');
            $email = $expectedParameters->getValue('email');
            $subject = $expectedParameters->getValue('subject');
            $message = $expectedParameters->getValue('message');
            $updates = $expectedParameters->getValue('updates');
            $tokenCaptcha = $expectedParameters->getValue('tokenCaptcha');

            //Sin crear hasta que haya destinatarios: el catch no puede dar por hecho que existe.
            $mailer = null;

            try {

                //Verificar token si GoogleReCaptchaV3Controller está activo
                $captchaSuccess = true;
                if (GoogleReCaptchaV3Routes::ENABLE) {
                    $captchaSuccess = GoogleReCaptchaV3Controller::verifyTokenCaptcha($tokenCaptcha);
                }

                if ($captchaSuccess) {

                    $recipients = self::recipients();
                    $sent = false;

                    if (count($recipients) === 0) {

                        log_exception(new \RuntimeException(
                            "Formulario de contacto sin enviar: \$config['contact_form_recipients'] debe ser una lista no vacía de direcciones de correo válidas."
                        ));
                        $resultOperation->setMessage($unknowErrorMessage);

                    } else {

                        //El asunto y el cuerpo, con su definición del catálogo de correos: la misma que pinta la vista previa.
                        $mailDefinition = new ContactFormMail();
                        $mailData = [
                            'name' => $name,
                            'email' => $email,
                            'subject' => $subject,
                            'message' => $message,
                            'updates' => $updates,
                            'extraFields' => self::extraFields(is_array($inputData) ? $inputData : [], array_keys($expectedParameters->getParameters())),
                            'titleSuffix' => get_title(),
                            'renderer' => $this,
                        ];
                        $subject = $mailDefinition->subject($mailData);
                        $bodyMessage = $mailDefinition->render($mailData);
                        $mailer = new Mailer();
                        $mailConfig = new MailConfig;
                        //El diálogo SMTP solo va al registro, y solo si el envío falla (el catch de abajo): nunca al cliente.
                        $mailer->SMTPDebug = 2;
                        $mailer->isHTML(true);
                        $mailer->setFrom($mailConfig->user());
                        $mailer->addReplyTo($email, $name);
                        foreach ($recipients as $recipient) {
                            $mailer->addAddress($recipient);
                        }

                        $mailer->Subject = mb_convert_encoding($subject, 'UTF-8');
                        $mailer->Body = $bodyMessage;
                        if (!$mailer->checkSettedSMTP() && !is_local()) {
                            $mailer->asSystemMailer(true);
                        }

                        $success = $mailer->send();

                        if ($success) {
                            $sent = true;
                            $resultOperation->setMessage($successMessage);
                            $resultOperation->setSuccessOnSingleOperation($success);
                        } else {
                            $resultOperation->setMessage($unknowErrorMessage);
                        }

                    }

                    //Solo un mensaje enviado suscribe, y solo con un correo válido. Uno ya suscrito no se toca: save(true) sobre él
                    //actualizaría un mapper sin id y el visitante vería un error interno con su mensaje ya enviado.
                    if ($sent && NewsletterRoutes::ENABLE && filter_var(trim($email), \FILTER_VALIDATE_EMAIL) !== false && !NewsletterSuscriberMapper::existByEmail(trim($email))) {
                        //Agregar a suscriptores
                        $suscriber = new NewsletterSuscriberMapper();
                        $suscriber->name = $name;
                        $suscriber->email = trim($email);
                        $suscriber->acceptUpdates = $updates ? NewsletterSuscriberMapper::ACCEPT_UPDATES_YES : NewsletterSuscriberMapper::ACCEPT_UPDATES_NO;
                        $suscriber->save();
                    }

                } else {
                    $resultOperation->setMessage($captchaFailErrorMessage);
                }

            } catch (\Exception $e) {

                //EL LOG SMTP NO SALE AL CLIENTE: `SMTPDebug = 2` lo llena con el banner del
                //servidor y el texto del fallo de autenticacion, y esta ruta es PUBLICA.
                if ($mailer instanceof Mailer) {
                    $logSmtp = json_encode($mailer->log(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
                    $reference = log_exception(new \Exception('Log SMTP del formulario de contacto: ' . (is_string($logSmtp) ? $logSmtp : '(no serializable)'), 0, $e));
                } else {
                    $reference = log_exception($e);
                }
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

        return $res->withJson($resultOperation);

    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        self::registerAlert();

        $groupSegmentURL = $group->getGroupSegment();

        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = $lastIsBar ? '' : '/';

        //Otras rutas
        $namePrefix = self::$prefixNameRoutes;

        if (mb_strlen(self::$startSegmentRoutes) > 0) {
            $startRoute .= self::$startSegmentRoutes;
        } else {
            $startRoute = '';
        }

        //──── GET ─────────────────────────────────────────────────────────────────────────

        //Generales
        $group->register([
            new Route(
                "{$startRoute}/general[/]",
                self::class . ":contactMessage",
                "{$namePrefix}-general",
                'POST'
            ),
        ]);

        //──── POST ─────────────────────────────────────────────────────────────────────────

        return $group;
    }

    /**
     * El aviso de un formulario encendido sin destinatarios, una sola vez; root lo ve en el panel: cada mensaje se pierde
     * con un error para quien escribe y una línea en el registro de errores.
     *
     * @return void
     */
    public static function registerAlert(): void
    {
        if (self::$alertRegistered) {
            return;
        }
        self::$alertRegistered = true;
        SystemAlertRegistry::register(new SystemAlert(
            self::ALERT_WITHOUT_RECIPIENTS,
            SystemAlert::SEVERITY_WARNING,
            fn(): string => __(MailCatalogLang::LANG_GROUP, 'El formulario de contacto está encendido y no tiene destinatarios: cada mensaje se pierde. Pon al menos una dirección en $config[\'contact_form_recipients\'] (src/app/config/config.php).'),
            fn(): bool => self::recipients() === [],
            false,
            [UsersModel::TYPE_USER_ROOT],
            true
        ));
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
