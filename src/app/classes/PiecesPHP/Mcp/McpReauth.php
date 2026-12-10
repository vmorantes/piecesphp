<?php

/**
 * McpReauth.php
 */

namespace PiecesPHP\Mcp;

use PiecesPHP\Core\BaseModel;
use PiecesPHP\UserSystem\Authentication\OTPHandler;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * McpReauth - La reautenticación antes de crear una clave de API: con el doble factor activo, el código de la aplicación
 * o el de seguridad; sin él, la contraseña. Los fallos se anotan en login_attempts con su propia vía, fuera de
 * OTPRateLimiter::VIAS, y frenan por grupo de IP como la entrada externa (McpExternalAccess).
 *
 * Se llama antes de McpApiKeys::issue() y fuera de una transacción.
 *
 * @package     PiecesPHP\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class McpReauth
{
    /**
     * La vía con que se anotan los fallos.
     */
    const VIA = OTPRateLimiter::VIA_API_KEY_REAUTH;

    /**
     * Cuántos fallos admite un grupo de IP en una hora antes de frenar.
     */
    const MAX_FAILURES_PER_IP_PER_HOUR = 10;

    /**
     * Qué falla para que esa persona cree una clave ahora; null si vale. Un fallo cuenta para el freno; un campo vacío,
     * no.
     *
     * @param UserDataPackage $user Quien crea la clave: el de la sesión
     * @param string $password Se mira sin doble factor
     * @param string $totp El código de la aplicación o el de seguridad; se mira con doble factor
     * @return string|null El mensaje para la pantalla
     */
    public static function problem(UserDataPackage $user, string $password, string $totp): ?string
    {
        if (OTPRateLimiter::ipSendLimitReached(self::VIA, OTPRateLimiter::clientIP(), self::MAX_FAILURES_PER_IP_PER_HOUR)) {
            //Frenada no se anota: una IP frenada no puede seguir llenando login_attempts.
            return OTPRateLimiter::lockedMessage();
        }
        $userID = (int) $user->id;
        $secondFactor = self::usesSecondFactor($userID);
        if ($secondFactor && trim($totp) === '') {
            return __(McpLang::LANG_GROUP, 'Escribe el código de tu aplicación de doble factor o tu código de seguridad.');
        }
        if (!$secondFactor && $password === '') {
            return __(McpLang::LANG_GROUP, 'Escribe tu contraseña.');
        }
        $failure = $secondFactor ? __(McpLang::LANG_GROUP, 'El código de doble factor no es válido.') : __(McpLang::LANG_GROUP, 'La contraseña no es correcta.');
        //El intento cuenta como fallo ANTES de comparar: una ráfaga paralela no compara más de lo que permite el tope.
        $attemptID = OTPRateLimiter::recordProvisionalFailure(self::VIA, $userID, (string) $user->username, $failure);
        if (OTPRateLimiter::ipSendLimitReached(self::VIA, OTPRateLimiter::clientIP(), self::MAX_FAILURES_PER_IP_PER_HOUR + 1)) {
            //Sigue contando para el tope, pero el registro no dice que comparó lo que no llegó a comparar.
            OTPRateLimiter::settleAttempt($attemptID, false, OTPRateLimiter::lockedMessage());
            return OTPRateLimiter::lockedMessage();
        }
        if ($secondFactor) {
            $valid = OTPHandler::checkValidityTOTPForUser(trim($totp), $userID);
        } else {
            $hash = self::storedPasswordHash($userID);
            $valid = $hash !== null && password_verify($password, $hash);
        }
        if (!$valid) {
            return $failure;
        }
        //El tope cuenta todas las filas de la vía: un acierto no puede gastarlo.
        self::forgetAttempt($attemptID);
        return null;
    }

    /**
     * El criterio del login: activo y con el código QR ya visto.
     *
     * @param int $userID
     * @return bool
     */
    public static function usesSecondFactor(int $userID): bool
    {
        return OTPHandler::isEnabled2FA($userID) && OTPHandler::wasViewedCurrentUserQRData($userID);
    }

    /**
     * Borra la reserva de un intento que acertó: solo esa fila, la que acaba de anotar recordProvisionalFailure().
     *
     * @param int $attemptID
     * @return void
     */
    private static function forgetAttempt(int $attemptID): void
    {
        if ($attemptID <= 0) {
            return;
        }
        $database = (new BaseModel())->getDatabase();
        if (!$database instanceof \PDO) {
            throw new \RuntimeException('Sin conexión a la base: no se puede asentar la reautenticación.');
        }
        $statement = $database->prepare('DELETE FROM `' . LoginAttemptsModel::TABLE . '` WHERE id = ?');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza.
        $statement->execute([$attemptID]);
    }

    /**
     * El resumen de la contraseña leído de la fila, no del paquete de la sesión; null si no hay fila.
     *
     * @param int $userID
     * @return string|null
     */
    private static function storedPasswordHash(int $userID): ?string
    {
        $database = (new BaseModel())->getDatabase();
        if (!$database instanceof \PDO) {
            throw new \RuntimeException('Sin conexión a la base: no se puede comprobar la contraseña.');
        }
        $statement = $database->prepare('SELECT password FROM `' . UsersModel::TABLE . '` WHERE id = ? LIMIT 1');
        $statement->execute([$userID]);
        $hash = $statement->fetchColumn();
        return is_string($hash) && $hash !== '' ? $hash : null;
    }
}
