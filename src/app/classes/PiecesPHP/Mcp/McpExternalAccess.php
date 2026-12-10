<?php

/**
 * McpExternalAccess.php
 */

namespace PiecesPHP\Mcp;

use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\ORM\UsersModel;
use SystemApprovals\SystemApprovalsRoutes;
use SystemApprovals\Util\Packages\UsersApprovalHandler;
use SystemApprovals\Util\SystemApprovalManager;

/**
 * McpExternalAccess - Quién puede usar la entrada MCP externa (ADR 0097, etapa E1): el dueño de una clave de API, con
 * las mismas comprobaciones que src/index.php hace a una sesión (también la revocación por sesiones, sobre la fecha de
 * emisión de la clave), y el freno de fallos por IP en login_attempts.
 *
 * Lo que index.php RECORTA a una sesión (restringido a lo suyo, sin aprobar) aquí se RECHAZA: recortarlo exigiría
 * cambiar el registro global de roles en mitad de la petición.
 *
 * @package     PiecesPHP\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class McpExternalAccess
{
    /**
     * La vía con que se anotan en login_attempts los fallos de la entrada.
     */
    const VIA = OTPRateLimiter::VIA_MCP_API_KEY;

    /**
     * Cuántos fallos de clave o de dueño admite un grupo de IP en una hora antes del 429.
     */
    const MAX_FAILURES_PER_IP_PER_HOUR = 20;

    /**
     * El Retry-After del 429, en segundos: la ventana entera, que es lo más que puede tardar en levantarse.
     */
    const LOCK_RETRY_SECONDS = 3600;

    /**
     * Por qué un usuario no puede ser dueño de una clave (OWNER_*), con su fila cuando existe.
     */
    const OWNER_MISSING = 'missing';
    const OWNER_NOT_A_ROLE = 'not-a-role';
    const OWNER_INACTIVE = 'inactive';
    const OWNER_ORGANIZATION = 'organization';
    const OWNER_RESTRICTED = 'restricted';
    const OWNER_UNAPPROVED = 'unapproved';

    /**
     * La fila del dueño, como index.php la deja en current_user, si puede usar la entrada; null si no (ownerCheck()).
     *
     * @param int $ownerID
     * @return \stdClass|null
     */
    public static function ownerRow(int $ownerID): ?\stdClass
    {
        $check = self::ownerCheck($ownerID);
        return $check['problem'] === null ? $check['row'] : null;
    }

    /**
     * Por qué el usuario no puede ser dueño de una clave, en texto para quien la emite; null si puede. Las reglas son las
     * de ownerCheck(), las mismas que la entrada aplica en cada petición.
     *
     * @param int $ownerID
     * @return string|null
     */
    public static function ownerProblem(int $ownerID): ?string
    {
        return match (self::ownerCheck($ownerID)['problem']) {
            null => null,
            self::OWNER_MISSING => __(McpLang::LANG_GROUP, 'El dueño de la clave no existe.'),
            self::OWNER_NOT_A_ROLE => __(McpLang::LANG_GROUP, 'El tipo de usuario del dueño de la clave no es un rol del panel.'),
            self::OWNER_INACTIVE => __(McpLang::LANG_GROUP, 'El dueño de la clave está inactivo o eliminado.'),
            self::OWNER_ORGANIZATION => __(McpLang::LANG_GROUP, 'La organización del dueño de la clave no admite sesiones.'),
            self::OWNER_RESTRICTED => __(McpLang::LANG_GROUP, 'El dueño de la clave está restringido a lo suyo.'),
            default => __(McpLang::LANG_GROUP, 'El dueño de la clave no está aprobado.'),
        };
    }

    /**
     * Si el usuario puede usar la entrada, y su fila como index.php la deja en current_user.
     *
     * Se rechaza: el usuario que no existe, el de un tipo que no es rol (también el usuario de sistema), el inactivo o
     * eliminado, el de una organización que no admite sesión (con Organizaciones apagado no cuenta), el restringido a lo
     * suyo y, con las aprobaciones encendidas, el que no está aprobado. Root no se restringe ni se aprueba.
     *
     * @param int $ownerID
     * @return array{row:\stdClass|null, problem:string|null} problem: uno de OWNER_*, o null si puede
     */
    private static function ownerCheck(int $ownerID): array
    {
        $model = UsersModel::model()->select()->where(['id' => $ownerID]);
        $model->execute();
        $rows = $model->result();
        $row = is_array($rows) && ($rows[0] ?? null) instanceof \stdClass ? $rows[0] : null;
        if ($row === null) {
            return ['row' => null, 'problem' => self::OWNER_MISSING];
        }
        $userID = (int) $row->id;
        $type = (int) $row->type;
        $isRoot = $type === UsersModel::TYPE_USER_ROOT;
        if (!Roles::roleExists($type)) {
            return ['row' => $row, 'problem' => self::OWNER_NOT_A_ROLE];
        }
        if (in_array($row->status, UsersModel::STATUSES_INACTIVE_EQUIVALENT)) {
            return ['row' => $row, 'problem' => self::OWNER_INACTIVE];
        }
        $organizationID = $row->organization ?? null;
        $organizationRow = OrganizationsRoutes::enabled() && $organizationID !== null ? OrganizationMapper::getBy($organizationID, 'id') : null;
        $organization = $organizationRow instanceof \stdClass ? OrganizationMapper::objectToMapper($organizationRow) : null;
        if (!OrganizationMapper::statusAllowsSession($organization)) {
            return ['row' => $row, 'problem' => self::OWNER_ORGANIZATION];
        }
        if (!$isRoot && UsersModel::isRestrictedToOwn($userID, (int) $row->status)) {
            return ['row' => $row, 'problem' => self::OWNER_RESTRICTED];
        }
        if (!$isRoot && SystemApprovalsRoutes::enabled() && !self::isApproved($userID)) {
            return ['row' => $row, 'problem' => self::OWNER_UNAPPROVED];
        }
        $row->fullName = trim(implode(' ', [
            trim(is_string($row->firstname ?? null) ? $row->firstname : ''),
            trim(is_string($row->firstLastname ?? null) ? $row->firstLastname : ''),
            trim(is_string($row->secondname ?? null) ? $row->secondname : ''),
            trim(is_string($row->secondLastname ?? null) ? $row->secondLastname : ''),
        ]));
        return ['row' => $row, 'problem' => null];
    }

    /**
     * Si la clave nació DESPUÉS de las marcas de revocación (la global y la del dueño): la regla de las sesiones de
     * index.php, SessionToken::revocationAllows(), con la fecha de emisión de la clave en lugar del `iat` del token.
     *
     * @param \stdClass $ownerRow La de ownerRow()
     * @param int|null $keyCreatedAt La `createdAt` de McpApiKeys::verify(); sin ella, se niega
     * @return bool
     */
    public static function keyOutlivesRevocations(\stdClass $ownerRow, ?int $keyCreatedAt): bool
    {
        $userMark = $ownerRow->sessionsValidFrom ?? null;
        return SessionToken::revocationAllows($keyCreatedAt, is_string($userMark) ? $userMark : null, false);
    }

    /**
     * El criterio de SystemApprovalsMiddleware::handle(): aprobado, o de aprobación automática.
     *
     * @param int $userID
     * @return bool
     */
    private static function isApproved(int $userID): bool
    {
        return SystemApprovalManager::getInstance()->isApproved(UsersModel::class, $userID) || UsersApprovalHandler::isAutoApproval($userID);
    }

    /**
     * Si el grupo de IP ya llegó al tope de fallos de la última hora.
     *
     * @return bool
     */
    public static function ipLocked(): bool
    {
        return OTPRateLimiter::ipSendLimitReached(self::VIA, OTPRateLimiter::clientIP(), self::MAX_FAILURES_PER_IP_PER_HOUR);
    }

    /**
     * Anota un fallo: cuenta para el freno por IP. El usernameAttempt va vacío: nada de la clave, ni su selector.
     *
     * @param int|null $ownerID El dueño, si la clave valía y el rechazado fue él
     * @return void
     */
    public static function recordFailure(?int $ownerID): void
    {
        $message = $ownerID === null
            ? __(McpLang::LANG_GROUP, 'Clave de API del MCP no válida.')
            : __(McpLang::LANG_GROUP, 'El dueño de la clave de API del MCP no puede usarla.');
        OTPRateLimiter::record(self::VIA, $ownerID, '', false, $message);
    }

    /**
     * El 429 de un fallo con la IP frenada: la respuesta de OTPRateLimiter::lockedResponse(), SIN anotar otra fila.
     *
     * @param ResponseRoute $response
     * @return ResponseRoute
     */
    public static function lockedResponse(ResponseRoute $response): ResponseRoute
    {
        //lockedResponse() anota la respuesta frenada; aquí no: una IP frenada no puede seguir llenando login_attempts.
        return $response->withHeader('Retry-After', (string) self::LOCK_RETRY_SECONDS)->withJson([
            'success' => false,
            'error' => OTPRateLimiter::ERROR_TOO_MANY_ATTEMPTS,
            'message' => OTPRateLimiter::lockedMessage(),
            'retryAfter' => self::LOCK_RETRY_SECONDS,
        ], 429);
    }
}
