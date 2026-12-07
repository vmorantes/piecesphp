<?php

/**
 * RecoveryPasswordController.php
 */

namespace PiecesPHP\UserSystem\Controllers;

use EventsLog\Mappers\LogsMapper;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\Mailer;
use PiecesPHP\MailCatalog\Definitions\RecoveryPasswordMail;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\Authentication\RespondFirst;
use PiecesPHP\UserSystem\Authentication\TokenEvents;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\RecoveryPasswordModel;
use PiecesPHP\UserSystem\ORM\TicketsLogModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserIdentity;
use PiecesPHP\UserSystem\UserSystemFeaturesRoutes;
use \PiecesPHP\Core\Routing\RequestRoute as Request;
use \PiecesPHP\Core\Routing\ResponseRoute as Response;
use \stdClass;

/**
 * RecoveryPasswordController.
 *
 * Controlador de recuperacón de contraseña
 *
 * @package     PiecesPHP\Core
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2018
 */
class RecoveryPasswordController extends UsersController
{
    const LANG_GROUP = 'revoveryPasswordModule';
    const EMPTY_PASSWORD = 'EMPTY_PASSWORD';
    const INVALID_PASSWORD_CHARACTER = 'INVALID_PASSWORD_CHARACTER';
    const PASSWORD_TOO_LONG = 'PASSWORD_TOO_LONG';

    //Frenan que se inunde el buzón de alguien y la tabla: un código por usuario cada minuto y no más de cinco por hora.
    const CODE_MIN_SECONDS_BETWEEN = 60;
    const CODE_MAX_PER_HOUR = 5;

    /**
     * @var UsersModel
     */
    public $userMapper = null;

    /** @ignore */
    public function __construct()
    {
        parent::__construct();
        $this->userMapper = new UsersModel();
        //Sus vistas viven en el módulo, no en la carpeta global: las diez que renderiza están en
        //`UserSystem/Views/`, y ninguna de ellas es el layout del panel.
        $this->setInstanceViewDir(__DIR__ . '/../Views/');
    }

    /**
     * No espera parámetros.
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @return Response
     */
    public function recoveryPasswordForm(Request $request, Response $response)
    {

        set_title(__(self::LANG_GROUP, 'Recuperación de contraseña'));

        /* JQuery */
        import_jquery();
        /* Semantic */
        import_fomantic();
        /* Librerías de la aplicación */
        import_app_libraries(['baseStyle']);

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('css/problems-form.css'),
        ], 'css');

        set_custom_assets([
            UserSystemFeaturesRoutes::staticRoute('js/recovery-password.js'),
        ], 'js');

        $this->render('usuarios/problems/password');

        return $response;
    }

    /**
     * Envía un correo para recuperar la contraseña. Responde igual exista o no el usuario (ADR 0018).
     *
     * Este método espera recibir por POST: [username|email]
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @return Response
     */
    public function recoveryPasswordRequest(Request $request, Response $response)
    {
        return $this->recoveryCodeRequestResponse($request, $response);
    }

    /**
     * Envía un correo para recuperar la contraseña. Responde igual exista o no el usuario (ADR 0018).
     *
     * Este método espera recibir por POST: [username]
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @return Response
     */
    public function recoveryPasswordRequestCode(Request $request, Response $response)
    {
        return $this->recoveryCodeRequestResponse($request, $response);
    }

    /**
     * El enlace antiguo ya no cambia la contraseña: lleva al formulario de recuperación.
     *
     * @param Request $request Petición
     * @param Response $response Respuesta. Espera $args['url_token]
     * @return Response
     */
    public function newPasswordCreate(Request $request, Response $response, array $args)
    {
        if ($request->isXhr()) {
            return $response->withJson([
                'success' => false,
                'error' => self::EXPIRED_OR_NOT_EXIST_CODE,
                'message' => $this->getMessage(self::EXPIRED_OR_NOT_EXIST_CODE),
            ]);
        }
        return $response->withRedirect(self::routeName('recovery-form'));
    }

    /**
     * Cambia la contraseña con un código.
     *
     * Este método espera recibir por POST: [username, code, password, repassword]
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @param array $args
     * @return Response
     */
    public function newPasswordCreateCode(Request $request, Response $response, array $args)
    {
        //Cuerpo de respuesta
        $json_response = [
            'success' => false,
            'error' => self::NO_ERROR,
            'message' => '',
        ];

        //Conjunto posible de datos para autenticación
        $requerido = [
            'username',
            'code',
            'password',
            'repassword',
        ];

        $args = $request->getParsedBody();
        //Un cuerpo que no es un objeto (un JSON que es una cadena) llega como null: 400, no un TypeError.
        if (!is_array($args)) {
            return self::notAnObjectResponse($response, $json_response, $this->getMessage(self::MISSING_OR_UNEXPECTED_PARAMS));
        }

        //Verificar que el grupo de datos para autenticación sea válido
        $parametros_ok = require_keys($requerido, $args) === true && count($requerido) === count($args);
        //Un campo que no es texto (una lista) daría un aviso de PHP al convertirlo: 400, como un cuerpo que no es un objeto.
        if ($parametros_ok && !self::allStrings($args, $requerido)) {
            return self::notAnObjectResponse($response, $json_response, $this->getMessage(self::MISSING_OR_UNEXPECTED_PARAMS));
        }

        if ($parametros_ok) {

            $username = trim((string) $args['username']);
            $code = trim((string) $args['code']);
            //Sin recortar: el acceso compara la contraseña tal cual, y una recortada aquí no entraría con la escrita.
            $password = (string) $args['password'];
            $repassword = (string) $args['repassword'];

            //Vacía (o solo espacios) no vale; y se comparan como texto: con == «1e1» y «10» eran el mismo número.
            if (trim($password) === '') {
                $json_response['error'] = self::EMPTY_PASSWORD;
                $json_response['message'] = __(self::LANG_GROUP, 'La contraseña no puede estar vacía.');
            } elseif (UsersController::passwordHasInvalidCharacter($password) || UsersController::passwordHasInvalidCharacter($repassword)) {
                //Antes del freno: depende solo de lo enviado, y password_hash() lanzaría con un byte nulo.
                $json_response['error'] = self::INVALID_PASSWORD_CHARACTER;
                $json_response['message'] = __(self::LANG_GROUP, 'La contraseña tiene un carácter no válido.');
            } elseif (UsersController::passwordTooLong($password) || UsersController::passwordTooLong($repassword)) {
                $json_response['error'] = self::PASSWORD_TOO_LONG;
                $json_response['message'] = __(self::LANG_GROUP, 'La contraseña es demasiado larga: como mucho 72 caracteres, menos si lleva tildes o emojis.');
            } elseif ($password === $repassword) {

                //EL LÍMITE VA ANTES DE MIRAR EL CÓDIGO: sin él, un código de 6 cifras se adivina. Cuenta por la cuenta resuelta:
                //alternar su nombre y su correo no da dos presupuestos.
                $user = $this->resolveUser($username);
                $secondsToUnlock = OTPRateLimiter::secondsToUnlock($username, OTPRateLimiter::clientIP(), null, $user !== null ? (int) $user->id : null);
                if ($secondsToUnlock > 0) {
                    return OTPRateLimiter::lockedResponse($response, OTPRateLimiter::VIA_RECOVERY_CODE, $username, $secondsToUnlock);
                }
                //El intento cuenta como fallo ANTES de comparar: una ráfaga paralela no compara más de lo que permite el tope.
                $attemptID = OTPRateLimiter::recordProvisionalFailure(OTPRateLimiter::VIA_RECOVERY_CODE, $user !== null ? (int) $user->id : null, $username, $this->getMessage(self::EXPIRED_OR_NOT_EXIST_CODE));
                if (OTPRateLimiter::exceedsAfterProvisional($username, OTPRateLimiter::clientIP(), $user !== null ? (int) $user->id : null)) {
                    return OTPRateLimiter::lockedResponse($response, OTPRateLimiter::VIA_RECOVERY_CODE, $username, OTPRateLimiter::config()['lockMinutes'] * 60);
                }

                $recoveryPassword = $user !== null ? RecoveryPasswordModel::findValid((string) $user->email, $code) : null;
                if ($recoveryPassword !== null) {
                    OTPRateLimiter::settleAttempt($attemptID, true, '');
                }

                if ($user !== null && $recoveryPassword !== null) {

                    //Actualizar contraseña
                    $updated = $this->userMapper->changePassword($user->email, password_hash($password, \PASSWORD_DEFAULT));

                    $json_response['updated'] = $updated;

                    //Verificar si la contraseña fue actualizada
                    if ($updated) {
                        //RETORNO-IGNORADO: cuántas se cerraron no cambia la respuesta de la recuperación.
                        UserSessions::closeAfterPasswordChange((int) $user->id);
                        $json_response['success'] = true;
                        $json_response['message'] = __(self::LANG_GROUP, 'Contraseña cambiada.');
                        RecoveryPasswordModel::deleteByEmail((string) $user->email);
                        TokenEvents::log(LogsMapper::MSG_TOKEN_USED, TokenEvents::KIND_RECOVERY, (int) $user->id, (string) $user->username);
                    } else {
                        //NO_ERROR con success false, como el desbloqueo que falla: el código sigue valiendo, así que
                        //EXPIRED_OR_NOT_EXIST_CODE mentiría y llevaría a pedir otro. Ningún código nuevo: el enum está publicado.
                        $json_response['message'] = __(self::LANG_GROUP, 'No se pudo cambiar la contraseña. Inténtelo de nuevo.');
                    }
                } else {
                    $this->logRejected($user, $code);
                    $json_response['error'] = self::EXPIRED_OR_NOT_EXIST_CODE;
                    $json_response['message'] = $this->getMessage($json_response['error']);
                }
            } else {
                $json_response['error'] = self::NOT_MATCH_PASSWORDS;
                $json_response['message'] = $this->getMessage($json_response['error']);
            }
        } else {
            $json_response['error'] = self::MISSING_OR_UNEXPECTED_PARAMS;
            $json_response['message'] = $this->getMessage($json_response['error']);
        }

        return $response->withJson($json_response);
    }

    /**
     * Verifica que el código sea vigente para ese usuario.
     *
     * Este método espera recibir por POST: [username, code]
     *
     * @param Request $request Petición
     * @param Response $response Respuesta
     * @param array $args
     * @return Response
     */
    public function verifyCode(Request $request, Response $response, array $args)
    {
        //Cuerpo de respuesta
        $json_response = [
            'success' => false,
            'error' => self::NO_ERROR,
            'message' => '',
        ];

        //Conjunto posible de dato
        $requerido = [
            'username',
            'code',
        ];

        $args = $request->getParsedBody();
        if (!is_array($args)) {
            return self::notAnObjectResponse($response, $json_response, $this->getMessage(self::MISSING_OR_UNEXPECTED_PARAMS));
        }

        //Verificar que el grupo de datos sea válido
        $parametros_ok = require_keys($requerido, $args) === true && count($requerido) === count($args);
        //Un campo que no es texto (una lista) daría un aviso de PHP al convertirlo: 400, como un cuerpo que no es un objeto.
        if ($parametros_ok && !self::allStrings($args, $requerido)) {
            return self::notAnObjectResponse($response, $json_response, $this->getMessage(self::MISSING_OR_UNEXPECTED_PARAMS));
        }

        if ($parametros_ok) {

            $username = trim((string) $args['username']);
            $code = trim((string) $args['code']);

            //EL LÍMITE VA ANTES DE MIRAR EL CÓDIGO: sin él, un código de 6 cifras se adivina. Cuenta por la cuenta resuelta.
            $user = $this->resolveUser($username);
            $secondsToUnlock = OTPRateLimiter::secondsToUnlock($username, OTPRateLimiter::clientIP(), null, $user !== null ? (int) $user->id : null);
            if ($secondsToUnlock > 0) {
                return OTPRateLimiter::lockedResponse($response, OTPRateLimiter::VIA_RECOVERY_CODE, $username, $secondsToUnlock);
            }
            //El intento cuenta como fallo ANTES de comparar: una ráfaga paralela no compara más de lo que permite el tope.
            $attemptID = OTPRateLimiter::recordProvisionalFailure(OTPRateLimiter::VIA_RECOVERY_CODE, $user !== null ? (int) $user->id : null, $username, $this->getMessage(self::EXPIRED_OR_NOT_EXIST_CODE));
            if (OTPRateLimiter::exceedsAfterProvisional($username, OTPRateLimiter::clientIP(), $user !== null ? (int) $user->id : null)) {
                return OTPRateLimiter::lockedResponse($response, OTPRateLimiter::VIA_RECOVERY_CODE, $username, OTPRateLimiter::config()['lockMinutes'] * 60);
            }

            $recoveryPassword = $user !== null ? RecoveryPasswordModel::findValid((string) $user->email, $code) : null;
            if ($recoveryPassword !== null) {
                OTPRateLimiter::settleAttempt($attemptID, true, '');
            }

            if ($recoveryPassword !== null) {
                $json_response['success'] = true;
            } else {
                $this->logRejected($user, $code);
                $json_response['error'] = self::EXPIRED_OR_NOT_EXIST_CODE;
                $json_response['message'] = $this->getMessage($json_response['error']);
            }

        } else {
            $json_response['error'] = self::MISSING_OR_UNEXPECTED_PARAMS;
            $json_response['message'] = $this->getMessage($json_response['error']);
        }

        return $response->withJson($json_response);
    }

    /**
     * Un código de recuperación que no sirvió, con su motivo. Sin usuario no se anota: el límite de intentos ya deja el
     * rastro del nombre pedido, y aquí no hay de quién era el código.
     *
     * @param stdClass|null $user
     * @param string $code
     * @return void
     */
    protected function logRejected(?stdClass $user, string $code): void
    {
        if ($user === null) {
            return;
        }
        $reason = RecoveryPasswordModel::existsCode((string) $user->email, $code) ? TokenEvents::REASON_EXPIRED : TokenEvents::REASON_NOT_FOUND;
        TokenEvents::log(LogsMapper::MSG_TOKEN_REJECTED, TokenEvents::KIND_RECOVERY, (int) $user->id, (string) $user->username, ['%reason%' => $reason]);
    }

    /**
     * El usuario por nombre de usuario o por correo.
     *
     * @param string $username
     * @return stdClass|null
     */
    public function resolveUser(string $username): ?stdClass
    {
        //Un solo dueño aunque el texto nombre a dos cuentas: resolveByIdentifier, sin distinguir mayúsculas, la exacta primero.
        $usuario = UserIdentity::resolveByIdentifier($username);
        //El usuario de sistema no recupera nada, y un eliminado tampoco (P380): para quien pide, no existen.
        return $usuario instanceof stdClass && !UsersModel::isSystemUser((int) $usuario->id) && (int) $usuario->status !== UsersModel::STATUS_USER_DELETED ? $usuario : null;
    }

    /**
     * Crea el código de recuperación y lo envía, si el usuario existe.
     *
     * @param string $username Nombre de usuario o correo
     * @param bool $onlyCode
     * @return stdClass|null El usuario, o null si no existe. Quien responde por HTTP no lo distingue (ADR 0018).
     */
    public function requestRecoveryCode(string $username, bool $onlyCode = false): ?stdClass
    {
        $usuario = $this->resolveUser($username);
        if ($usuario === null) {
            return null;
        }
        //Con el límite alcanzado no se crea ni se envía nada; quien llama responde como si se hubiera enviado.
        if (self::codeLimitReached((string) $usuario->email)) {
            return $usuario;
        }

        $recoveryPassword = new RecoveryPasswordModel();
        $recoveryPassword->created = new \DateTime();
        $recoveryPassword->expired = (clone $recoveryPassword->created)->modify('+24 hour');
        $recoveryPassword->email = $usuario->email;
        $recoveryPassword->code = generate_code(6);
        $recoveryPassword->save();
        $newCodeID = (int) $recoveryPassword->id;
        TokenEvents::log(LogsMapper::MSG_TOKEN_ISSUED, TokenEvents::KIND_RECOVERY, (int) $usuario->id, (string) $usuario->username);

        try {
            $sent = $this->mailRecoveryPasswordCode($recoveryPassword->code, $usuario, $onlyCode);
        } catch (\Throwable $exception) {
            $sent = false;
        }
        if (!$sent) {
            //Se caduca y no se borra: uno que no llegó no deja sin efecto el del buzón, y sigue contando para codeLimitReached().
            if ($newCodeID > 0) {
                //RETORNO-IGNORADO: si no caduca, el que vale es el nuevo que no llegó; el fallo del envío ya queda anotado.
                RecoveryPasswordModel::expireByID($newCodeID);
            }
            log_exception(new \RuntimeException('Falló el envío del correo de recuperación de contraseña para el usuario ' . $usuario->id . '.'));
        }

        //El código NO se registra: el log no puede servir para cambiar la contraseña.
        $logRequest = new TicketsLogModel();
        $logRequest->created = $recoveryPassword->created;
        $logRequest->email = $recoveryPassword->email;
        $logRequest->information = [
            'email_sended' => $sent,
            'ip' => \PiecesPHP\Core\VisitorIP::get(),
        ];
        $logRequest->type = (string) __(self::LANG_GROUP, 'Solicitud de restablecimiento de contraseña.');
        $logRequest->save();

        return $usuario;
    }

    /**
     * La respuesta de las dos rutas de petición: la misma exista o no el usuario.
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    private function recoveryCodeRequestResponse(Request $request, Response $response)
    {
        $params = $request->getParsedBody();
        if (!is_array($params)) {
            return self::notAnObjectResponse($response, ['send_mail' => false], $this->getMessage(self::MISSING_OR_UNEXPECTED_PARAMS));
        }

        $requerido = [
            'username',
        ];

        $parametros_ok = require_keys($requerido, $params) === true && count($requerido) === count($params);
        if ($parametros_ok && !self::allStrings($params, $requerido)) {
            return self::notAnObjectResponse($response, ['send_mail' => false], $this->getMessage(self::MISSING_OR_UNEXPECTED_PARAMS));
        }

        if (!$parametros_ok) {
            return $response->withJson([
                'send_mail' => false,
                'error' => self::MISSING_OR_UNEXPECTED_PARAMS,
                'message' => $this->getMessage(self::MISSING_OR_UNEXPECTED_PARAMS),
            ]);
        }

        //Se responde ya y el código se crea y se envía después (RespondFirst): el tiempo no dice si el usuario existe.
        $username = trim((string) $params['username']);
        return RespondFirst::json($response, [
            'send_mail' => true,
            'error' => self::NO_ERROR,
            'message' => OTPRateLimiter::uniformOTPMessage(),
        ], function () use ($username): void {
            $this->requestRecoveryCode($username);
        });
    }

    /**
     * La respuesta a un cuerpo que no es un objeto (un JSON que es una cadena o un número): 400 con el formato de error de
     * la ruta y MISSING_OR_UNEXPECTED_PARAMS.
     *
     * @param Response $response
     * @param array<string,mixed> $body El cuerpo de error de la ruta, sin `error` ni `message`
     * @param string $message
     * @return Response
     */
    public static function notAnObjectResponse(Response $response, array $body, string $message): Response
    {
        $body['error'] = self::MISSING_OR_UNEXPECTED_PARAMS;
        $body['message'] = $message;
        return $response->withStatus(400)->withJson($body);
    }

    /**
     * Envía un correo de recuperación de contraseña.
     *
     * @param string $code
     * @param stdClass $usuario
     * @param bool $onlyCode
     *
     * @return bool true si se envió, false si no
     */
    public function mailRecoveryPasswordCode(string $code, stdClass $usuario, bool $onlyCode = false)
    {
        $mail = new Mailer();
        $mailConfig = new MailConfig;

        $to = $usuario->email;

        $to_name = $usuario->username;

        //El asunto y el cuerpo, con su definición del catálogo de correos: la misma que pinta la vista previa.
        $definition = new RecoveryPasswordMail($onlyCode);
        $mailData = ['code' => $code, 'email' => (string) $usuario->email, 'renderer' => $this];
        $subject = $definition->subject($mailData);
        $message = $definition->render($mailData);

        $mail->setFrom($mailConfig->user(), $mailConfig->name());
        $mail->addAddress($to, $to_name);
        $mail->isHTML(true);
        $mail->Subject = (string) $subject;
        $mail->Body = $message;
        $mail->AltBody = strip_tags($message);

        if (!$mail->checkSettedSMTP()) {
            $mail->asSystemMailer();
        }

        return $mail->send();
    }

    /**
     * Si ese correo ya pidió un código hace menos de CODE_MIN_SECONDS_BETWEEN o CODE_MAX_PER_HOUR en la última hora.
     *
     * @param string $email
     * @return bool
     */
    private static function codeLimitReached(string $email): bool
    {
        $now = new \DateTime();
        return RecoveryPasswordModel::countSince($email, (clone $now)->modify('-' . self::CODE_MIN_SECONDS_BETWEEN . ' seconds')) > 0
            || RecoveryPasswordModel::countSince($email, (clone $now)->modify('-1 hour')) >= self::CODE_MAX_PER_HOUR;
    }
}
