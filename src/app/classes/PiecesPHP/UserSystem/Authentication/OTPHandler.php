<?php
/**
 * OTPHandler.php
 */
namespace PiecesPHP\UserSystem\Authentication;

use EventsLog\Mappers\LogsMapper;
use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\Mailer;
use PiecesPHP\MailCatalog\Definitions\OneUseCodeMail;
use PiecesPHP\UserSystem\Exceptions\SafeException;
use PiecesPHP\UserSystem\ORM\OTPSecretsUsersMapper;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserIdentity;
use PiecesPHP\UserSystem\UserSystemFeaturesLang;

/**
 * OTPHandler.
 *
 * @package     PiecesPHP\UserSystem\Authentication
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2024
 */
class OTPHandler
{

    const LANG_GROUP = UserSystemFeaturesLang::LANG_GROUP;
    const METHOD_TOTP = OTPSecretsUsersMapper::METHOD_TOTP;
    const METHOD_ONE_USE_CODE = OTPSecretsUsersMapper::METHOD_ONE_USE_CODE;
    const METHODS = OTPSecretsUsersMapper::METHODS;

    /**
     * @param string $password
     * @param string $username
     * @return bool
     */
    public static function checkValidityOTP(string $password, string $username)
    {
        $userData = self::getUserDataByUsername($username);
        return $userData !== null && self::checkValidityOTPForUser($password, (int) $userData->id);
    }

    /**
     * El código de un uso de ESA cuenta: el acceso lo comprueba contra la fila ya resuelta, no volviendo a buscar por texto.
     *
     * @param string $password
     * @param int $userID
     * @return bool
     */
    public static function checkValidityOTPForUser(string $password, int $userID): bool
    {
        $valid = false;
        $userDataPackage = UsersModel::getBy($userID, 'id') !== null ? new UserDataPackage($userID) : null;
        if ($userDataPackage !== null) {
            $otpData = OTPSecretsUsersMapper::getOTPData($userID, OTPSecretsUsersMapper::METHOD_ONE_USE_CODE);
            if ($otpData !== null) {
                $now = new \DateTime();
                $expired = $now > $otpData->maxDate;
                $math = $password === $otpData->oneUseCode;

                if (!$expired) {
                    if ($math) {
                        $valid = true;
                    }
                }
            }
        }
        return $valid;
    }

    /**
     * @param string $username
     * @return void
     */
    public static function toExpireOTP(string $username)
    {
        $userData = self::getUserDataByUsername($username);
        if ($userData !== null) {
            self::toExpireOTPForUser((int) $userData->id);
        }
    }

    /**
     * @param int $userID
     * @return void
     */
    public static function toExpireOTPForUser(int $userID): void
    {
        if (UsersModel::getBy($userID, 'id') !== null) {
            $otpData = OTPSecretsUsersMapper::getOTPData($userID, OTPSecretsUsersMapper::METHOD_ONE_USE_CODE);
            //Sin registro no hay código que caducar: es lo normal para quien nunca pidió uno. NO crear uno: no autentica.
            if ($otpData === null) {
                return;
            }
            $otpData->maxDate = new \DateTime('2000-01-01');
            $otpData->oneUseCode = "";
            $otpData->update();
        }
    }

    /**
     * @param string $totp TOTP o código de seguridad
     * @param string $username
     * @return bool
     */
    public static function checkValidityTOTP(string $totp, string $username)
    {
        $userData = self::getUserDataByUsername($username);
        return $userData !== null && self::checkValidityTOTPForUser($totp, (int) $userData->id);
    }

    /**
     * El TOTP o el código de seguridad de ESA cuenta (ver checkValidityOTPForUser()).
     *
     * @param string $totp
     * @param int $userID
     * @return bool
     */
    public static function checkValidityTOTPForUser(string $totp, int $userID): bool
    {
        $valid = false;
        $userDataPackage = UsersModel::getBy($userID, 'id') !== null ? new UserDataPackage($userID) : null;
        //Sin registro TOTP no hay segundo factor configurado: «no válido» es la respuesta.
        if ($userDataPackage !== null && $userDataPackage->TOTPData !== null) {
            $secret = $userDataPackage->TOTPData->plainSecret();
            $totpManager = new TOTPStandard($secret);
            $valid = $totpManager->verifyTOTP($totp, $secret, 1);
            if (!$valid) {
                $valid = password_verify($totp, $userDataPackage->TOTPData->twoAuthFactorSecurityCode);
            }
        }
        return $valid;
    }

    /**
     * @param BaseController $controller
     * @param string $username
     * @param string $relativeView
     * @throws SafeException Si el usuario no existe (o está eliminado) o ocurre algún error
     */
    public static function generateOTP(BaseController $controller, string $username, string $relativeView = 'mails/otp-code')
    {
        //Sin nombre no se consulta: username = '' OR email = '' daría con un usuario sin correo, como uno que no existe.
        $userData = trim($username) !== '' ? self::getUserDataByUsernameForAccessGates($username) : null;
        if ($userData !== null) {

            $code = generate_code(6, true);

            $minutes = OTPRateLimiter::config()['oneUseCodeMinutes'];
            $OTPCreated = OTPSecretsUsersMapper::setOTP($userData->id, $code, OTPSecretsUsersMapper::METHOD_ONE_USE_CODE, $minutes);

            if ($OTPCreated) {

                TokenEvents::log(LogsMapper::MSG_TOKEN_ISSUED, TokenEvents::KIND_ONE_USE_CODE, (int) $userData->id, (string) $userData->username);

                //El asunto y el cuerpo, con su definición del catálogo de correos: la misma que pinta la vista previa.
                $definition = new OneUseCodeMail();
                $mailData = ['code' => $code, 'minutes' => $minutes, 'renderer' => $controller, 'view' => $relativeView];
                $subject = $definition->subject($mailData);
                $bodyMessage = $definition->render($mailData);
                $mailer = new Mailer();
                $mailConfig = new MailConfig;
                $mailer->isHTML(true);
                $mailer->setFrom($mailConfig->user());
                $mailer->addAddress($userData->email);
                $mailer->Subject = mb_convert_encoding($subject, 'UTF-8');
                $mailer->Body = $bodyMessage;
                if (!$mailer->checkSettedSMTP() && !is_local()) {
                    $mailer->asSystemMailer(true);
                }
                $sended = $mailer->send();

                if (!$sended) {
                    throw new SafeException(__(self::LANG_GROUP, 'Ha ocurrido un error, el correo no pudo ser enviado. Aún puede ingresar con su contraseña de siempre.'));
                }

            } else {
                throw new SafeException(__(self::LANG_GROUP, 'Ha ocurrido un error, la contraseña no pudo ser creada. Aún puede ingresar con su contraseña de siempre.'));
            }

        } else {
            throw new SafeException(__(self::LANG_GROUP, 'El usuario no existe'), SafeException::USER_NOT_EXISTS);
        }
    }

    /**
     * @return string
     */
    public static function getCurrentUserTOTP()
    {
        $totp = "";
        $userDataPackage = getLoggedFrameworkUser();
        if ($userDataPackage !== null && $userDataPackage->TOTPData !== null) {
            $totpManager = new TOTPStandard($userDataPackage->TOTPData->plainSecret());
            $totp = $totpManager->generateTOTP();
        }
        return $totp;
    }

    /**
     * @return string
     */
    public static function getCurrentUserQRData()
    {
        $qrData = "";
        $userDataPackage = getLoggedFrameworkUser();
        if ($userDataPackage !== null && $userDataPackage->TOTPData !== null) {
            $totpManager = new TOTPStandard($userDataPackage->TOTPData->plainSecret());
            //twoAuthFactorAlias está vacío hasta que el usuario lo bautice: sin este respaldo, TypeError.
            $issuer = $userDataPackage->TOTPData->twoAuthFactorAlias;
            $issuer = is_string($issuer) && $issuer !== '' ? $issuer : (string) get_config('owner');
            $qrData = $totpManager->getQRCodeUrl($userDataPackage->username, $issuer);
        }
        return $qrData;
    }

    /**
     * @param int|null $userID
     * @return bool
     */
    public static function wasViewedCurrentUserQRData(?int $userID = null)
    {
        $wasViewed = false;
        $userDataPackage = getLoggedFrameworkUser();
        try {
            $userDataPackage = $userID !== null ? new UserDataPackage($userID) : $userDataPackage;
        } catch (\Exception) {
            $userDataPackage = null;
        }
        if ($userDataPackage !== null && $userDataPackage->TOTPData !== null) {
            $wasViewed = $userDataPackage->TOTPData->twoAuthFactorQRViewed == 1;
        }
        return $wasViewed;
    }

    /**
     * @param int|null $userID
     * @return bool
     */
    public static function isEnabled2FA(?int $userID = null)
    {
        $enabled = false;
        $userDataPackage = getLoggedFrameworkUser();
        try {
            $userDataPackage = $userID !== null ? new UserDataPackage($userID) : $userDataPackage;
        } catch (\Exception) {
            $userDataPackage = null;
        }
        if ($userDataPackage !== null) {
            $enabled = OTPSecretsUsersMapper::isEnabled2FA($userDataPackage->id);
        }
        return $enabled;
    }

    /**
     * @param bool $enable
     * @param string $securityCode
     * @param string|null $alias
     * @return TOTPStandard|null
     */
    public static function toggleCurrentUser2AF(bool $enable, string $securityCode, ?string $alias = null)
    {
        $totpManager = null;
        $userDataPackage = getLoggedFrameworkUser();
        if ($userDataPackage !== null) {
            OTPSecretsUsersMapper::toggle2FA($userDataPackage->id, $enable, $securityCode, $alias);
            if ($enable) {
                $userDataPackage = getLoggedFrameworkUser(true);
                if ($userDataPackage !== null && $userDataPackage->TOTPData !== null) {
                    $totpManager = new TOTPStandard($userDataPackage->TOTPData->plainSecret());
                }
            }
        }
        return $totpManager;
    }

    /**
     * @param string $username
     * @return \stdClass|null
     */
    public static function getUserDataByUsername(string $username)
    {
        //Un nombre vacío no casa con nadie: username = '' OR email = '' daría con un usuario sin correo. Con trim(), porque
        //WhereItem recorta el valor que liga: ' ' o "\t" llegarían como ''.
        if (trim($username) === '') {
            return null;
        }
        //Por marcador y con un solo dueño aunque el texto nombre a dos cuentas: resolveByIdentifier, sin distinguir mayúsculas, la exacta primero.
        return UserIdentity::resolveByIdentifier($username);
    }

    /**
     * La de getUserDataByUsername() (que ya no da nunca el usuario de sistema), salvo un eliminado, que da null: las puertas sin sesión
     * (generar el código de un uso, verificar el TOTP, el estado del doble factor) les responden como a uno que no existe
     * (P380). El acceso (login) resuelve con UserIdentity::resolveByIdentifier(): ahí el estado lo decide su propia comprobación.
     *
     * @param string $username
     * @return \stdClass|null
     */
    public static function getUserDataByUsernameForAccessGates(string $username)
    {
        $userData = self::getUserDataByUsername($username);
        return $userData !== null && (int) $userData->status !== UsersModel::STATUS_USER_DELETED && !UsersModel::isSystemUser((int) $userData->id) ? $userData : null;
    }

    /**
     * @deprecated 11.0.0 Usa getUserDataByUsernameForAccessGates(), que dice lo que hace (también excluye al usuario de
     * sistema).
     * @param string $username
     * @return \stdClass|null
     */
    public static function getUserDataByUsernameUnlessDeleted(string $username)
    {
        return self::getUserDataByUsernameForAccessGates($username);
    }
}
