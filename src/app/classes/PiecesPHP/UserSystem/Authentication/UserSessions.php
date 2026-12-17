<?php

/**
 * UserSessions.php
 */

namespace PiecesPHP\UserSystem\Authentication;

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\BaseToken;
use PiecesPHP\Core\Crypto\Sealed;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Mcp\McpApiKeys;
use PiecesPHP\TerminalData;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserHierarchy;
use PiecesPHP\UserSystem\UserSystemFeaturesLang;

/**
 * UserSessions - Cada sesión con su fila (ADR 0026, fases B y C; P130 a).
 *
 * El token lleva dentro de `data` el id del usuario y el IDENTIFICADOR de su sesión; la base guarda solo su sha256. Una
 * sesión vale si su fila existe, es del mismo usuario, no está cerrada y no ha caducado: la fila manda sobre la caducidad
 * del token, que se emite con el tope (session_ceiling; sin tope, SESSION_TOKEN_NO_CEILING) para que extender sea mover
 * la fila. La fila caduca por inactividad (session_inactivity) y cada uso, como mucho cada ACTIVITY_WRITE_SECONDS, la corre.
 *
 * Todo por SQL preparado: se consulta en cada petición y no puede pagar un mapper.
 *
 * @package     PiecesPHP\UserSystem\Authentication
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class UserSessions
{
    const TABLE = UserSessionsModel::TABLE;

    const REASON_LOGOUT = 'logout';
    const REASON_CLOSED_BY_USER = 'closed-by-user';
    const REASON_CLOSED_BY_ADMIN = 'closed-by-admin';
    const REASON_REVOKE_ALL_USER = 'revoke-all-user';
    const REASON_REVOKE_ALL_GLOBAL = 'revoke-all-global';
    /** El tipo del usuario ya no es un rol: el arranque le cierra la sesión sin borrarlo (P290, fase 1). */
    const REASON_INVALID_TYPE = 'invalid-type';
    /** Root le cambió el tipo (H184, fase 2): sus sesiones llevaban los permisos del tipo viejo. */
    const REASON_TYPE_CHANGED = 'type-changed';
    const REASON_PASSWORD_CHANGED = 'password-changed';
    const REASON_REFRESH_REUSE = 'refresh-reuse';
    const REASON_APP_KEY_ROTATED = 'app-key-rotated';
    const REASON_REPLACED = 'replaced';

    /** El tipo de la fila (ADR 0092): la web o una app que entra con su clave de dispositivo. */
    const KIND_WEB = 'web';
    const KIND_APP = 'app';
    /** Un tipo que no es ninguno de los dos: no se renueva ni se trata como web (falla cerrado). */
    const KIND_UNKNOWN = 'unknown';

    /** El comienzo de la SPKI de una clave P-256 con el punto sin comprimir (RFC 5480), antes de los 65 bytes del punto. */
    const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** El tamaño máximo de la clave pública del dispositivo en base64 (una SPKI P-256 son 124). */
    const DEVICE_KEY_MAX_LENGTH = 200;

    /**
     * La marca en `data` del token que el terminal se fabrica a sí mismo: sin fila, y solo vale en el terminal.
     */
    const TERMINAL_FLAG = 'terminal';

    /**
     * Cada cuánto, como mucho, se escribe la última actividad de una sesión.
     */
    const ACTIVITY_WRITE_SECONDS = 300;

    /**
     * La vida del token y de la fila cuando una opción vale 0 («sin ese límite»): 10 años. El token lleva siempre `exp`
     * (BaseToken), así que «no caduca» es «caduca muy lejos»; lo que de verdad la cierra es la fila (revocable).
     */
    const SESSION_TOKEN_NO_CEILING = 10 * 365 * 24 * 3600;

    /**
     * Cuánto se guardan las filas cerradas o caducadas antes de borrarlas.
     */
    const RETENTION_DAYS = 30;

    /**
     * El hash de la sesión de esta petición, fijado por index.php al validarla.
     *
     * @var string|null
     */
    private static $currentHash = null;

    /**
     * Si la tabla tiene las columnas de las sesiones de app (la migración 2026-11-26-sesiones-de-app), una vez por proceso.
     *
     * @var bool|null
     */
    private static $appColumns = null;

    /**
     * Abre una sesión y devuelve su token: la fila caduca con la duración configurada; el token, con el tope.
     *
     * @param int $userID
     * @param bool $aud La comprobación de origen del token (la del login: check_aud_on_auth)
     * @return string
     * @throws \RuntimeException si no se puede guardar la fila
     */
    public static function issueToken(int $userID, bool $aud = false): string
    {
        $identifier = self::open($userID);
        //El token vive el tope; la sesión, lo que diga su fila (que la actividad y extender mueven hasta ese tope).
        return SessionToken::generateToken(['id' => $userID, 'sid' => $identifier], null, self::tokenLifetime(), $aud);
    }

    /**
     * El token que el terminal se fabrica sin sesión de nadie: sin fila, y marcado para que fuera del terminal no entre.
     *
     * @param int $userID
     * @return string
     */
    public static function terminalToken(int $userID): string
    {
        return SessionToken::generateToken(['id' => $userID, self::TERMINAL_FLAG => true]);
    }

    /**
     * Crea la fila de una sesión nueva y devuelve su identificador en claro (que solo debe ir dentro de un token).
     *
     * @param int $userID
     * @return string
     * @throws \RuntimeException
     */
    public static function open(int $userID): string
    {
        $database = self::database();
        self::purge($database);
        $identifier = bin2hex(random_bytes(32));
        $now = time();
        $userAgent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
        $ip = mb_substr(\PiecesPHP\Core\VisitorIP::get(), 0, 45);
        $statement = $database->prepare('INSERT INTO `' . self::TABLE . '` (userID, sessionHash, createdAt, lastActivityAt, expiresAt, ip, userAgent) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([
            $userID,
            self::hash($identifier),
            date('Y-m-d H:i:s', $now),
            date('Y-m-d H:i:s', $now),
            date('Y-m-d H:i:s', self::expiryAt($now, $now)),
            $ip,
            $userAgent,
        ]);
        return $identifier;
    }

    /**
     * Si los datos de un token (los de `data`) son de una sesión viva de ese usuario. Un token sin identificador no
     * entra (la ruptura de P130 a); el del terminal, solo en el terminal. Fija la sesión actual y, como mucho cada
     * ACTIVITY_WRITE_SECONDS, su última actividad.
     *
     * @param mixed $tokenData Lo que BaseToken::getData() devuelve
     * @param int $userID El usuario del token (ANTES de una suplantación)
     * @return bool
     */
    public static function tokenIsValid($tokenData, int $userID): bool
    {
        self::$currentHash = null;
        if (!$tokenData instanceof \stdClass) {
            return false;
        }
        if (($tokenData->{self::TERMINAL_FLAG} ?? false) === true) {
            return TerminalData::getInstance()->isTerminal() === true;
        }
        $identifier = $tokenData->sid ?? null;
        if (!self::identifierIsWellFormed($identifier)) {
            return false;
        }
        $row = self::rowByIdentifier((string) $identifier);
        if ($row === null || !self::isOpen($row) || (int) $row['userID'] !== $userID) {
            return false;
        }
        self::$currentHash = (string) $row['sessionHash'];
        self::recordActivity($row);
        return true;
    }

    /**
     * Si un token entero vale: su firma y vigencia (SessionToken::isActiveSession()) y su fila. Para quien decide fuera de
     * index.php si hay sesión (el login, «¿estoy dentro?»): con solo la firma, un token viejo sin fila hacía un bucle
     * entre el acceso y el panel.
     *
     * @param string $jwt
     * @return bool
     */
    public static function jwtIsValid(string $jwt): bool
    {
        if (!SessionToken::isActiveSession($jwt)) {
            return false;
        }
        $data = BaseToken::getData($jwt);
        $id = $data instanceof \stdClass ? ($data->id ?? null) : null;
        return (is_int($id) || (is_string($id) && ctype_digit($id))) && self::tokenIsValid($data, (int) $id);
    }

    /**
     * Si el usuario de un token puede abrir archivos protegidos con sesión: el token vale (jwtIsValid()) y además la regla
     * de estado del panel (index.php): no inactivo, su organización con sesión y, salvo root, no restringido a lo suyo.
     * Las listas viven en UsersModel e Impersonation: aquí solo se usan.
     *
     * @param string $jwt
     * @return bool
     */
    public static function jwtOpensProtectedFiles(string $jwt): bool
    {
        if (!self::jwtIsValid($jwt)) {
            return false;
        }
        $data = BaseToken::getData($jwt);
        $user = $data instanceof \stdClass ? UsersModel::getBy((int) ($data->id ?? 0), 'id') : null;
        if ($user === null || in_array($user->status, UsersModel::STATUSES_INACTIVE_EQUIVALENT)) {
            return false;
        }
        if (!Impersonation::organizationAllowsSession($user->organization ?? null)) {
            return false;
        }
        return (int) $user->type === UsersModel::TYPE_USER_ROOT || !UsersModel::isRestrictedToOwn((int) $user->id, (int) $user->status);
    }

    /**
     * Si el identificador de un token es de una sesión abierta de ese usuario (la renovación por lista blanca).
     *
     * @param mixed $identifier
     * @param int $userID
     * @return bool
     */
    public static function identifierIsOpen($identifier, int $userID): bool
    {
        if (!self::identifierIsWellFormed($identifier)) {
            return false;
        }
        $row = self::rowByIdentifier((string) $identifier);
        return $row !== null && self::isOpen($row) && (int) $row['userID'] === $userID;
    }

    /**
     * Si el identificador es de una sesión abierta de ese usuario que renewExpired puede renovar: solo las web.
     *
     * @param mixed $identifier
     * @param int $userID
     * @return bool
     */
    public static function identifierIsRenewable($identifier, int $userID): bool
    {
        if (!self::identifierIsWellFormed($identifier)) {
            return false;
        }
        $row = self::rowByIdentifier((string) $identifier);
        return $row !== null && self::isOpen($row) && (int) $row['userID'] === $userID && self::kindOf($row) === self::KIND_WEB;
    }

    /**
     * La clave pública del dispositivo, normalizada: una SPKI EC prime256v1 en base64 de DEVICE_KEY_MAX_LENGTH caracteres
     * como mucho, reconstruida SIEMPRE con el punto sin comprimir (la misma clave comprimida, híbrida o sin comprimir da el
     * mismo PEM y la misma huella). RSA, otra curva, bytes tras la estructura o un punto pelado sin SPKI dan null, nunca
     * una excepción.
     *
     * @param string $base64
     * @return string|null
     */
    public static function normalizeDeviceKey(string $base64): ?string
    {
        if ($base64 === '' || strlen($base64) > self::DEVICE_KEY_MAX_LENGTH) {
            return null;
        }
        $der = base64_decode($base64, true);
        if (!is_string($der) || !self::derIsOneSequence($der)) {
            return null;
        }
        try {
            $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
            $details = $key !== false ? openssl_pkey_get_details($key) : false;
        } catch (\Throwable $e) {
            $details = false;
        }
        //La cola de errores de openssl se vacía: la siguiente operación no debe leer los de esta.
        while (openssl_error_string() !== false) {
        }
        $x = is_array($details) ? ($details['ec']['x'] ?? null) : null;
        $y = is_array($details) ? ($details['ec']['y'] ?? null) : null;
        if (!is_array($details) || ($details['type'] ?? null) !== \OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? null) !== 'prime256v1'
            || !is_string($x) || !is_string($y) || strlen($x) > 32 || strlen($y) > 32) {
            return null;
        }
        //LA FORMA CANÓNICA: 0x04 || X || Y, cada coordenada a 32 bytes. Sin esto, la misma clave en otra forma da otro PEM.
        $canonical = hex2bin(self::P256_SPKI_PREFIX) . "\x04" . str_pad($x, 32, "\0", \STR_PAD_LEFT) . str_pad($y, 32, "\0", \STR_PAD_LEFT);
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($canonical), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Si unos bytes son exactamente una SEQUENCE DER, sin nada detrás (OpenSSL ignora lo que sobra).
     *
     * @param string $der
     * @return bool
     */
    private static function derIsOneSequence(string $der): bool
    {
        $length = strlen($der);
        if ($length < 2 || $der[0] !== "\x30") {
            return false;
        }
        $first = ord($der[1]);
        if ($first < 0x80) {
            return $length === 2 + $first;
        }
        if ($first === 0x81 && $length >= 3) {
            return $length === 3 + ord($der[2]);
        }
        if ($first === 0x82 && $length >= 4) {
            return $length === 4 + (ord($der[2]) << 8 | ord($der[3]));
        }
        return false;
    }

    /**
     * La huella corta de una clave de dispositivo normalizada: los 16 primeros caracteres hex del sha256 de su SPKI en DER.
     *
     * @param string $spki El PEM de normalizeDeviceKey()
     * @return string
     */
    public static function deviceKeyFingerprint(string $spki): string
    {
        $body = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $spki);
        $der = base64_decode(is_string($body) ? $body : '', true);
        return substr(hash('sha256', is_string($der) ? $der : ''), 0, 16);
    }

    /**
     * Lo que una sesión de app necesita antes de escribirse: identificador, selector, verificador y el verificador sellado.
     * Todo lo que puede fallar (el azar, el sellado) está aquí, fuera de la base.
     *
     * @return array{identifier: string, selector: string, verifier: string, pending: string}
     * @throws \RuntimeException
     */
    public static function appMaterial(): array
    {
        $verifier = self::base64url(random_bytes(32));
        return [
            'identifier' => bin2hex(random_bytes(32)),
            'selector' => self::base64url(random_bytes(16)),
            'verifier' => $verifier,
            'pending' => Sealed::seal($verifier, Sealed::PURPOSE_SESSION_REFRESH_PENDING),
        ];
    }

    /**
     * Abre una sesión de app y devuelve su identificador y su llave de renovación (`selector.verificador`). En UNA
     * transacción, cierra antes las sesiones de app abiertas del mismo usuario con la misma clave (REASON_REPLACED): si el
     * alta falla, la anterior sigue abierta.
     *
     * @param int $userID
     * @param string $deviceKey Ya normalizada (normalizeDeviceKey())
     * @param array{identifier: string, selector: string, verifier: string, pending: string}|null $material appMaterial(), ya fabricado
     * @return array{identifier: string, refreshToken: string}
     * @throws \RuntimeException
     */
    public static function openApp(int $userID, string $deviceKey, ?array $material = null): array
    {
        //El acceso y la renovación ya lo comprueban; esto frena a un clon que llame directo sin la migración.
        if (!self::hasAppColumns()) {
            throw new \RuntimeException('Falta aplicar databases/actualizaciones/2026-11-26-sesiones-de-app.sql: la sesión de app necesita sus columnas.');
        }
        //TODO LO QUE PUEDE FALLAR VA ANTES DE ESCRIBIR: si el sellado lanza, no queda una fila a medias ni la anterior cerrada.
        $material ??= self::appMaterial();
        $database = self::database();
        self::purge($database);
        $now = time();
        $userAgent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
        $ip = mb_substr(\PiecesPHP\Core\VisitorIP::get(), 0, 45);
        $ownTransaction = !$database->inTransaction();
        if ($ownTransaction) {
            $database->beginTransaction();
        }
        try {
            $database->prepare('UPDATE `' . self::TABLE . '` SET closedAt = ?, closeReason = ?, refreshPending = NULL WHERE userID = ? AND kind = ? AND deviceKey = ? AND closedAt IS NULL')
                ->execute([date('Y-m-d H:i:s', $now), self::REASON_REPLACED, $userID, self::KIND_APP, $deviceKey]);
            $statement = $database->prepare('INSERT INTO `' . self::TABLE . '` (userID, sessionHash, createdAt, lastActivityAt, expiresAt, ip, userAgent, kind, deviceKey, refreshSelector, refreshHash, refreshPrevHash, refreshPending, refreshLastTimestamp) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, NULL)');
            $statement->execute([
                $userID,
                self::hash($material['identifier']),
                date('Y-m-d H:i:s', $now),
                date('Y-m-d H:i:s', $now),
                date('Y-m-d H:i:s', self::expiryAt($now, $now, self::KIND_APP)),
                $ip,
                $userAgent,
                self::KIND_APP,
                $deviceKey,
                $material['selector'],
                hash('sha256', $material['verifier']),
                $material['pending'],
            ]);
            if ($ownTransaction) {
                $database->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $database->inTransaction()) {
                $database->rollBack();
            }
            throw $e;
        }
        return ['identifier' => $material['identifier'], 'refreshToken' => $material['selector'] . '.' . $material['verifier']];
    }

    /**
     * Abre una sesión de app y emite su token de acceso: vida corta (tokenLifetime(KIND_APP)) y SIN aud, porque una app
     * cambia de red.
     *
     * @param int $userID
     * @param string $deviceKey Ya normalizada
     * @return array{token: string, refreshToken: string, accessTokenExpiresAt: int, accessTokenExpiresIn: int}
     * @throws \RuntimeException
     */
    public static function issueAppToken(int $userID, string $deviceKey): array
    {
        //EL TOKEN SE FIRMA ANTES DE ESCRIBIR: un fallo al firmar o al sellar no deja fila ni cierra la anterior.
        $material = self::appMaterial();
        $lifetime = self::tokenLifetime(self::KIND_APP);
        $now = time();
        $token = SessionToken::generateToken(['id' => $userID, 'sid' => $material['identifier']], null, $lifetime, false);
        $session = self::openApp($userID, $deviceKey, $material);
        return [
            'token' => $token,
            'refreshToken' => $session['refreshToken'],
            'accessTokenExpiresAt' => $now + $lifetime,
            'accessTokenExpiresIn' => $lifetime,
        ];
    }

    /**
     * El hash de la sesión de esta petición (null fuera de una sesión con fila).
     *
     * @return string|null
     */
    public static function currentHash(): ?string
    {
        return self::$currentHash;
    }

    /**
     * La fila de la sesión de esta petición.
     *
     * @return array<string,mixed>|null
     */
    public static function current(): ?array
    {
        return self::$currentHash !== null ? self::rowBy('sessionHash', self::$currentHash) : null;
    }

    /**
     * @param int $id
     * @return array<string,mixed>|null
     */
    public static function byID(int $id): ?array
    {
        return self::rowBy('id', $id);
    }

    /**
     * Cierra una fila abierta.
     *
     * @param int $id
     * @param int|null $closedBy
     * @param string $reason
     * @return bool false si ya estaba cerrada o no existe
     */
    public static function close(int $id, ?int $closedBy, string $reason): bool
    {
        $statement = self::database()->prepare('UPDATE `' . self::TABLE . '` SET closedAt = ?, closedBy = ?, closeReason = ?' . self::pendingReset() . ' WHERE id = ? AND closedAt IS NULL');
        $statement->execute([date('Y-m-d H:i:s'), $closedBy, $reason, $id]);
        return $statement->rowCount() > 0;
    }

    /**
     * Cierra las filas abiertas de un usuario, menos la que se diga.
     *
     * @param int $userID
     * @param int|null $closedBy
     * @param string $reason
     * @param string|null $exceptHash
     * @return int Cuántas se cerraron
     */
    public static function closeAllOfUser(int $userID, ?int $closedBy, string $reason, ?string $exceptHash = null): int
    {
        $sql = 'UPDATE `' . self::TABLE . '` SET closedAt = ?, closedBy = ?, closeReason = ?' . self::pendingReset() . ' WHERE userID = ? AND closedAt IS NULL';
        $values = [date('Y-m-d H:i:s'), $closedBy, $reason, $userID];
        if ($exceptHash !== null) {
            $sql .= ' AND sessionHash <> ?';
            $values[] = $exceptHash;
        }
        $statement = self::database()->prepare($sql);
        $statement->execute($values);
        return $statement->rowCount();
    }

    /**
     * La llaman todos los caminos que cambian la contraseña de un usuario existente, tras guardarla; una prueba de censo
     * lo vigila. Al propio usuario le conserva la sesión actual.
     *
     * @param int $userID
     * @return int Las filas cerradas
     */
    public static function closeAfterPasswordChange(int $userID): int
    {
        $actor = getLoggedFrameworkUser();
        $currentHash = self::currentHash();
        try {
            if ($actor !== null && (int) $actor->id === $userID && $currentHash !== null) {
                return self::closeAllOfUser($userID, $userID, self::REASON_PASSWORD_CHANGED, $currentHash);
            }
            return self::closeAllOfUser($userID, $actor !== null ? (int) $actor->id : null, self::REASON_PASSWORD_CHANGED);
        } finally {
            //Sus claves de API del MCP caen con sus sesiones (ADR 0097, DE10, DE19): después de cerrarlas, para que una
            //sesión que siga viva no emita una en medio, y aunque cerrarlas falle. No lanza.
            McpApiKeys::onOwnerSessionsClosed($userID, self::REASON_PASSWORD_CHANGED);
        }
    }

    /**
     * Cierra todas las filas abiertas de todos.
     *
     * @param string $reason
     * @return int
     */
    public static function closeAll(string $reason): int
    {
        $statement = self::database()->prepare('UPDATE `' . self::TABLE . '` SET closedAt = ?, closeReason = ?' . self::pendingReset() . ' WHERE closedAt IS NULL');
        $statement->execute([date('Y-m-d H:i:s'), $reason]);
        return $statement->rowCount();
    }

    /**
     * Cierra todas las sesiones de app abiertas (rotar la clave de la aplicación, ADR 0092 §5): ninguna queda abierta sin
     * poder renovarse. Las web no se tocan.
     *
     * @param string $reason
     * @param \PDO|null $database La de quien llama, si está en una transacción (la rotación); si no, la de la aplicación
     * @return int Cuántas se cerraron
     */
    public static function closeAllApp(string $reason, ?\PDO $database = null): int
    {
        //Sin la migración no hay filas de app que cerrar, y la rotación de la clave no se rompe por eso.
        if (!self::hasAppColumns($database)) {
            return 0;
        }
        $statement = ($database ?? self::database())->prepare('UPDATE `' . self::TABLE . '` SET closedAt = ?, closeReason = ?, refreshPending = NULL WHERE kind = ? AND closedAt IS NULL');
        $statement->execute([date('Y-m-d H:i:s'), $reason, self::KIND_APP]);
        return $statement->rowCount();
    }

    /**
     * Si la tabla de sesiones tiene las columnas de las sesiones de app. Sin la migración, no: cerrar sesiones sigue
     * funcionando, pero no hay sesiones de app (el acceso ignora deviceKey y renew-session responde REAUTH_REQUIRED).
     *
     * @param \PDO|null $database
     * @return bool
     */
    public static function hasAppColumns(?\PDO $database = null): bool
    {
        if (self::$appColumns === null) {
            $statement = ($database ?? self::database())->prepare('SELECT COUNT(*) FROM `information_schema`.`columns` WHERE `table_schema` = DATABASE() AND `table_name` = ? AND `column_name` = ?');
            $statement->execute([self::TABLE, 'kind']);
            self::$appColumns = (int) $statement->fetchColumn() > 0;
        }
        return self::$appColumns;
    }

    /**
     * Lo que vive el token de una sesión: en una web, el tope configurado o, sin tope (0), SESSION_TOKEN_NO_CEILING; en una
     * app, la vida corta de su token de acceso (session_app_access_lifetime).
     *
     * @param string $kind KIND_WEB o KIND_APP
     * @return int Segundos
     */
    public static function tokenLifetime(string $kind = self::KIND_WEB): int
    {
        if ($kind === self::KIND_APP) {
            return SessionToken::appAccessLifetime();
        }
        $ceiling = SessionToken::ceiling();
        return $ceiling > 0 ? $ceiling : self::SESSION_TOKEN_NO_CEILING;
    }

    /**
     * La caducidad de una sesión abierta en `$createdAt` si su última actividad es `$activityAt`: la inactividad desde
     * esa actividad, sin pasar del tope desde su inicio. Una opción a 0 no limita; con las dos a 0, SESSION_TOKEN_NO_CEILING.
     * Una app usa las suyas: session_app_inactivity y session_app_ceiling.
     *
     * @param int $activityAt
     * @param int $createdAt
     * @param string $kind KIND_WEB o KIND_APP
     * @return int Marca de tiempo
     */
    public static function expiryAt(int $activityAt, int $createdAt, string $kind = self::KIND_WEB): int
    {
        $inactivity = $kind === self::KIND_APP ? SessionToken::appInactivity() : SessionToken::inactivity();
        $ceiling = $kind === self::KIND_APP ? SessionToken::appCeiling() : SessionToken::ceiling();
        $limits = [];
        if ($inactivity > 0) {
            $limits[] = $activityAt + $inactivity;
        }
        if ($ceiling > 0) {
            $limits[] = $createdAt + $ceiling;
        }
        return $limits !== [] ? min($limits) : $createdAt + self::SESSION_TOKEN_NO_CEILING;
    }

    /**
     * El techo de una extensión: su inicio más el tope configurado (sin tope, SESSION_TOKEN_NO_CEILING). En una web es
     * también la caducidad de su token; en una app, el tope de app (session_app_ceiling).
     *
     * @param array<string,mixed> $row
     * @return int Marca de tiempo
     */
    public static function ceiling(array $row): int
    {
        $createdAt = (int) strtotime((string) $row['createdAt']);
        if (self::kindOf($row) === self::KIND_APP) {
            $appCeiling = SessionToken::appCeiling();
            return $createdAt + ($appCeiling > 0 ? $appCeiling : self::SESSION_TOKEN_NO_CEILING);
        }
        return $createdAt + self::tokenLifetime();
    }

    /**
     * El tipo de una fila: KIND_APP, KIND_WEB (también sin la columna, de antes) o KIND_UNKNOWN con cualquier otro valor.
     *
     * @param array<string,mixed> $row
     * @return string
     */
    public static function kindOf(array $row): string
    {
        $kind = $row['kind'] ?? null;
        if ($kind === null || $kind === self::KIND_WEB) {
            return self::KIND_WEB;
        }
        return $kind === self::KIND_APP ? self::KIND_APP : self::KIND_UNKNOWN;
    }

    /**
     * Mueve la caducidad de una fila abierta `$days` días desde ahora, sin pasar del techo.
     *
     * @param int $id
     * @param int $days
     * @return \DateTimeImmutable|null La caducidad nueva; null si la fila no está abierta o se pasa del techo
     */
    public static function extend(int $id, int $days): ?\DateTimeImmutable
    {
        $row = self::byID($id);
        if ($row === null || !self::isOpen($row) || $days < 1) {
            return null;
        }
        $until = time() + $days * 86400;
        if ($until > self::ceiling($row)) {
            return null;
        }
        $statement = self::database()->prepare('UPDATE `' . self::TABLE . '` SET expiresAt = ? WHERE id = ? AND closedAt IS NULL');
        $statement->execute([date('Y-m-d H:i:s', $until), $id]);
        return (new \DateTimeImmutable())->setTimestamp($until);
    }

    /**
     * Las sesiones abiertas de un usuario, de la más reciente a la más vieja.
     *
     * @param int $userID
     * @return array<int,array<string,mixed>>
     */
    public static function openOfUser(int $userID): array
    {
        $statement = self::database()->prepare('SELECT * FROM `' . self::TABLE . '` WHERE userID = ? AND closedAt IS NULL AND expiresAt > ? ORDER BY lastActivityAt DESC, id DESC');
        $statement->execute([$userID, date('Y-m-d H:i:s')]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<string,mixed> $row
     * @return bool
     */
    public static function isOpen(array $row): bool
    {
        $expires = strtotime((string) ($row['expiresAt'] ?? ''));
        return ($row['closedAt'] ?? null) === null && $expires !== false && $expires > time();
    }

    /**
     * El rango de un tipo de usuario (P133). La regla vive en UserHierarchy, compartida con los registros.
     *
     * @param int $userType
     * @return int
     */
    public static function rank(int $userType): int
    {
        return UserHierarchy::rank($userType);
    }

    /**
     * Si quien actúa puede ver y cerrar las sesiones de otro usuario (P133): UserHierarchy::canActOn(). Las propias van
     * por «Mis sesiones», no por aquí.
     *
     * @param int $actorType
     * @param int|null $actorOrganization
     * @param int $targetType
     * @param int|null $targetOrganization
     * @return bool
     */
    public static function canActOn(int $actorType, ?int $actorOrganization, int $targetType, ?int $targetOrganization): bool
    {
        return UserHierarchy::canActOn($actorType, $actorOrganization, $targetType, $targetOrganization);
    }

    /**
     * Si quien actúa puede extender las sesiones de ese usuario: root y el administrador general, sobre lo que pueden
     * cerrar.
     *
     * @param int $actorType
     * @param int|null $actorOrganization
     * @param int $targetType
     * @param int|null $targetOrganization
     * @return bool
     */
    public static function canExtendOn(int $actorType, ?int $actorOrganization, int $targetType, ?int $targetOrganization): bool
    {
        return in_array($actorType, [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], true)
            && self::canActOn($actorType, $actorOrganization, $targetType, $targetOrganization);
    }

    /**
     * El navegador y el sistema, legibles («Firefox en Linux»), a partir de la cadena del agente de usuario.
     *
     * @param string|null $userAgent
     * @return string
     */
    public static function describeUserAgent(?string $userAgent): string
    {
        $userAgent = (string) $userAgent;
        if (trim($userAgent) === '') {
            return __(UserSystemFeaturesLang::LANG_GROUP, 'Navegador desconocido');
        }
        $browsers = [
            'Edg/' => 'Edge',
            'OPR/' => 'Opera',
            'Firefox/' => 'Firefox',
            'Chrome/' => 'Chrome',
            'Chromium/' => 'Chromium',
            'Safari/' => 'Safari',
            'curl/' => 'curl',
        ];
        $browser = __(UserSystemFeaturesLang::LANG_GROUP, 'Otro navegador');
        foreach ($browsers as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                $browser = $name;
                break;
            }
        }
        $systems = [
            'Android' => 'Android',
            'iPhone' => 'iOS',
            'iPad' => 'iPadOS',
            'Windows' => 'Windows',
            'Mac OS X' => 'macOS',
            'Linux' => 'Linux',
        ];
        $system = null;
        foreach ($systems as $needle => $name) {
            if (str_contains($userAgent, $needle)) {
                $system = $name;
                break;
            }
        }
        return $system !== null ? sprintf(__(UserSystemFeaturesLang::LANG_GROUP, '%s en %s'), $browser, $system) : $browser;
    }

    /**
     * @param string $identifier
     * @return string
     */
    public static function hash(string $identifier): string
    {
        return hash('sha256', $identifier);
    }

    /**
     * @param mixed $identifier
     * @return bool
     */
    private static function identifierIsWellFormed($identifier): bool
    {
        return is_string($identifier) && preg_match('/^[0-9a-f]{64}$/D', $identifier) === 1;
    }

    /**
     * @param string $identifier
     * @return array<string,mixed>|null
     */
    private static function rowByIdentifier(string $identifier): ?array
    {
        return self::rowBy('sessionHash', self::hash($identifier));
    }

    /**
     * @param string $column id o sessionHash
     * @param int|string $value
     * @return array<string,mixed>|null
     */
    private static function rowBy(string $column, $value): ?array
    {
        $column = $column === 'id' ? 'id' : 'sessionHash';
        $statement = self::database()->prepare('SELECT * FROM `' . self::TABLE . "` WHERE `{$column}` = ? LIMIT 1");
        $statement->execute([$value]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * La última actividad, como mucho una vez cada ACTIVITY_WRITE_SECONDS por sesión (la condición va también en el
     * UPDATE), y con ella la caducidad corre: expiryAt(). Nunca la ACORTA: una extensión de un administrador se respeta.
     *
     * @param array<string,mixed> $row
     * @return void
     */
    private static function recordActivity(array $row): void
    {
        $now = time();
        $last = strtotime((string) $row['lastActivityAt']);
        if ($last !== false && $now - $last < self::ACTIVITY_WRITE_SECONDS) {
            return;
        }
        $created = strtotime((string) $row['createdAt']);
        $current = strtotime((string) $row['expiresAt']);
        $expires = self::expiryAt($now, $created !== false ? $created : $now, self::kindOf($row));
        $expires = $current !== false ? max($current, $expires) : $expires;
        $statement = self::database()->prepare('UPDATE `' . self::TABLE . '` SET lastActivityAt = ?, expiresAt = ? WHERE id = ? AND lastActivityAt < ? AND closedAt IS NULL');
        $statement->execute([date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $expires), (int) $row['id'], date('Y-m-d H:i:s', $now - self::ACTIVITY_WRITE_SECONDS)]);
    }

    /**
     * El trozo del SET que vacía la llave pendiente al cerrar; sin las columnas de app, nada (el cierre no puede fallar por eso).
     *
     * @return string
     */
    private static function pendingReset(): string
    {
        return self::hasAppColumns() ? ', refreshPending = NULL' : '';
    }

    /**
     * base64url sin relleno.
     *
     * @param string $bytes
     * @return string
     */
    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * La retención: las filas cerradas o caducadas hace más de RETENTION_DAYS, y las de usuarios que ya no existen.
     *
     * @param \PDO $database
     * @return void
     */
    private static function purge(\PDO $database): void
    {
        $limit = date('Y-m-d H:i:s', time() - self::RETENTION_DAYS * 86400);
        $database->prepare('DELETE FROM `' . self::TABLE . '` WHERE (closedAt IS NOT NULL AND closedAt < ?) OR expiresAt < ?')->execute([$limit, $limit]);
        $database->exec('DELETE s FROM `' . self::TABLE . '` s LEFT JOIN `pcsphp_users` u ON u.id = s.userID WHERE u.id IS NULL');
    }

    /**
     * @return \PDO
     * @throws \RuntimeException
     */
    private static function database(): \PDO
    {
        $database = (new BaseModel())->getDatabase();
        if (!$database instanceof \PDO) {
            throw new \RuntimeException('Sin conexión a la base: no se puede gestionar la sesión.');
        }
        return $database;
    }
}
