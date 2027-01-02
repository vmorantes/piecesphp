<?php

/**
 * OTPRateLimiter.php
 */

namespace PiecesPHP\UserSystem\Authentication;

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\UserSystemFeaturesLang;

/**
 * OTPRateLimiter - Límite de intentos de las vías del OTP y del segundo factor, por usuario y por IP.
 *
 * Cuenta los fallos que login_attempts guarda con su vía en extraData (clave `otpVia`). La configuración es
 * `otp_security` (config.php).
 *  - Un bloqueo empieza en el fallo que completa el tope dentro de la ventana y dura `lockMinutes` desde él.
 *  - Las respuestas bloqueadas se registran marcadas (`otpLocked`) y no cuentan: el bloqueo no se alarga solo. La
 *    excepción es la recuperación en ráfaga: su fallo provisional (recordProvisionalFailure()) ya se anotó y cuenta
 *    aunque exceedsAfterProvisional() la rechace después.
 *  - Sin la columna extraData, que no está en el esquema declarado (el modelo la detecta al vuelo), o si no se puede
 *    leer, no se sabe la vía de un fallo y cuenta: falla cerrado. Una fila que no guarda ninguna vía no cuenta.
 *
 * @package     PiecesPHP\UserSystem\Authentication
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class OTPRateLimiter
{
    const VIA_GENERATE_OTP = 'generate-otp';
    const VIA_CHECK_TOTP = 'check-totp';
    const VIA_TWO_FACTOR_STATUS = 'two-factor-auth-status';
    const VIA_LOGIN_TOTP = 'login-totp';
    const VIA_RECOVERY_CODE = 'recovery-code';
    const VIA_USER_PROBLEM_CODE = 'user-problem-code';
    const VIAS = [
        self::VIA_GENERATE_OTP,
        self::VIA_CHECK_TOTP,
        self::VIA_TWO_FACTOR_STATUS,
        self::VIA_LOGIN_TOTP,
        self::VIA_RECOVERY_CODE,
        self::VIA_USER_PROBLEM_CODE,
    ];
    //FUERA DE VIAS a propósito: los topes del OTP no cuentan las contraseñas, y el freno del login no cuenta el OTP.
    const VIA_LOGIN_PASSWORD = 'login-password';
    //FUERA DE VIAS a propósito: es un tope de envíos con éxito, no de fallos, y no gasta el presupuesto del OTP.
    const VIA_OTHER_PROBLEMS_SEND = 'other-problems-send';
    //FUERA DE VIAS a propósito: los fallos de la entrada MCP externa (PiecesPHP\Mcp\McpExternalAccess) tienen su propio tope.
    const VIA_MCP_API_KEY = 'mcp-api-key';
    //FUERA DE VIAS a propósito: la reautenticación al crear una clave de API (PiecesPHP\Mcp\McpReauth) tiene su propio tope.
    const VIA_API_KEY_REAUTH = 'api-key-reauth';
    //FUERA DE VIAS a propósito: las suscripciones desde la zona pública tienen su propio tope y no gastan el de los accesos.
    const VIA_PUBLIC_SUBSCRIPTION = 'public-subscription';

    //El largo de usernameAttempt y el de los nombres y correos de las cuentas.
    const MAX_USERNAME_LENGTH = 255;

    const EXTRA_DATA_VIA = 'otpVia';
    const EXTRA_DATA_LOCKED = 'otpLocked';
    const CONFIG_KEY = 'otp_security';
    const ERROR_TOO_MANY_ATTEMPTS = 'TOO_MANY_ATTEMPTS';

    const LANG_GROUP = UserSystemFeaturesLang::LANG_GROUP;

    /**
     * Espera mínima y tope por hora del envío del código de un uso, por usuario (nombre o correo).
     * 45 s es RESEND_SECONDS de UserSystem/Statics/js/login.js: si cambia uno, cambia el otro.
     */
    const SEND_MIN_SECONDS_BETWEEN = 45;
    const SEND_MAX_PER_HOUR = 5;

    /**
     * La configuración, con el valor por defecto donde falte o no sea válido.
     *
     * @return array{maxFailuresPerUser: int, maxFailuresPerIP: int, windowMinutes: int, lockMinutes: int, uniformResponse: bool, oneUseCodeMinutes: int, loginMaxFailuresPerIP: int, loginAccountDistinctIPs: int, loginAccountWindowMinutes: int}
     */
    public static function config(): array
    {
        $configured = get_config(self::CONFIG_KEY);
        $configured = is_array($configured) ? $configured : [];
        $uniformResponse = $configured['uniformResponse'] ?? null;
        return [
            'maxFailuresPerUser' => self::positiveInt($configured['maxFailuresPerUser'] ?? null, 5),
            'maxFailuresPerIP' => self::positiveInt($configured['maxFailuresPerIP'] ?? null, 20),
            'windowMinutes' => self::positiveInt($configured['windowMinutes'] ?? null, 15),
            'lockMinutes' => self::positiveInt($configured['lockMinutes'] ?? null, 15),
            'uniformResponse' => is_bool($uniformResponse) ? $uniformResponse : true,
            'oneUseCodeMinutes' => self::positiveInt($configured['oneUseCodeMinutes'] ?? null, 20),
            'loginMaxFailuresPerIP' => self::positiveInt($configured['loginMaxFailuresPerIP'] ?? null, 5),
            'loginAccountDistinctIPs' => self::positiveInt($configured['loginAccountDistinctIPs'] ?? null, 3),
            'loginAccountWindowMinutes' => self::positiveInt($configured['loginAccountWindowMinutes'] ?? null, 1440),
        ];
    }

    /**
     * La IP de la petición, como la guarda login_attempts.
     *
     * @return string
     */
    public static function clientIP(): string
    {
        return \PiecesPHP\Core\VisitorIP::get();
    }

    /**
     * La IP como se compara en los frenos: una IPv4 tal cual, una IPv6 por su /64 y una IPv6 que mapea una IPv4, esa IPv4.
     * Lo que no es una IP vuelve tal cual. login_attempts sigue guardando la dirección exacta.
     *
     * @param string $ip
     * @return string
     */
    public static function ipGroup(string $ip): string
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $binary = inet_pton($ip);
        if ($binary === false || strlen($binary) !== 16) {
            return $ip;
        }
        if (substr($binary, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $mapped = inet_ntop(substr($binary, 12));
            return $mapped !== false ? $mapped : $ip;
        }
        $network = inet_ntop(substr($binary, 0, 8) . str_repeat("\0", 8));
        return $network !== false ? $network . '/64' : $ip;
    }

    /**
     * @param string $username
     * @param string $ip
     * @param \DateTimeInterface|null $now Null: la hora de la base, la misma con la que se guardan los intentos
     * @return bool
     */
    public static function isLocked(string $username, string $ip, ?\DateTimeInterface $now = null): bool
    {
        return self::secondsToUnlock($username, $ip, $now) > 0;
    }

    /**
     * Segundos hasta que se levanta el bloqueo del usuario o de la IP; 0 si no hay bloqueo.
     *
     * @param string $username
     * @param string $ip
     * @param \DateTimeInterface|null $now Null: la hora de la base, la misma con la que se guardan los intentos
     * @param int|null $userID La cuenta ya resuelta: sus fallos cuentan juntos aunque se tecleara su nombre o su correo
     * @return int
     */
    public static function secondsToUnlock(string $username, string $ip, ?\DateTimeInterface $now = null, ?int $userID = null): int
    {
        $config = self::config();
        $database = (new BaseModel())->getDatabase();
        //SIN BASE NO SE PUEDE CONTAR: falla cerrado, ninguna vía del OTP sigue sin comprobar el límite.
        if ($database === null) {
            throw new \RuntimeException('OTPRateLimiter: sin conexión a la base no se puede comprobar el límite de intentos.');
        }
        if ($now === null) {
            $statement = $database->prepare('SELECT NOW()');
            $statement->execute();
            $databaseNow = $statement->fetchColumn();
            $parsed = is_string($databaseNow) ? \DateTime::createFromFormat('Y-m-d H:i:s', $databaseNow) : false;
            $now = $parsed !== false ? $parsed : new \DateTime();
        }
        return self::secondsToUnlockFromRows(self::windowRows($username, $ip, $now, $userID), $username, $ip, $now, $config, $userID);
    }

    /**
     * Un nombre tal como se guarda y se compara en los frenos: sin espacios alrededor y en minúsculas. Sin esto, « bob»,
     * «\tbob» y «bob\n» serían contadores distintos de la misma cuenta. En UTF-8 válido y con el largo de la columna.
     *
     * @param string $username
     * @return string
     */
    public static function normalizeUsername(string $username): string
    {
        return trim(mb_substr(mb_strtolower(trim(mb_scrub($username, 'UTF-8')), 'UTF-8'), 0, self::MAX_USERNAME_LENGTH, 'UTF-8'));
    }

    /**
     * Los datos de una fila: [] si no guarda ninguno (NULL) y null si no se pueden leer, porque falta la columna o no son
     * una lista. Con null no se sabe la vía, y quien decide CUENTA la fila: falla cerrado.
     *
     * @param array<mixed> $row
     * @return array<mixed>|null
     */
    protected static function rowExtraData(array $row): ?array
    {
        if (!array_key_exists('extraData', $row)) {
            return null;
        }
        $extraData = $row['extraData'];
        if ($extraData === null || $extraData === 'null') {
            return [];
        }
        $extraData = is_string($extraData) ? json_decode($extraData, true) : $extraData;
        return is_array($extraData) ? $extraData : null;
    }

    /**
     * Las filas que lee secondsToUnlock(): los fallos de la ventana de ese usuario o del grupo de esa IP.
     *
     * @param string $username
     * @param string $ip
     * @param \DateTimeInterface $now
     * @param int|null $userID La cuenta ya resuelta: también sus filas, las tecleara con su nombre o con su correo
     * @return array<int,array<string,mixed>>
     */
    public static function windowRows(string $username, string $ip, \DateTimeInterface $now, ?int $userID = null): array
    {
        $config = self::config();
        $since = date('Y-m-d H:i:s', $now->getTimestamp() - ($config['windowMinutes'] + $config['lockMinutes']) * 60);
        //Una fila sin grupo es de antes de la columna: se compara por la dirección exacta.
        //Sin usuario (recortado: en MySQL ' ' casa con '') no se filtra por él: leería los fallos sin usuario de todas las IP.
        $byAccount = $userID !== null ? ' OR userID = ?' : '';
        $accountParameters = $userID !== null ? [$userID] : [];
        if (trim($username) === '') {
            $statement = self::databaseOrFail()->prepare('SELECT * FROM ' . LoginAttemptsModel::TABLE . ' WHERE success = ? AND date >= ? AND (ipGroup = ? OR (ipGroup IS NULL AND ip = ?)' . $byAccount . ')');
            $statement->execute(array_merge([LoginAttemptsModel::FAIL_ATTEMPT, $since, self::ipGroup($ip), $ip], $accountParameters));
            return $statement->fetchAll(\PDO::FETCH_ASSOC);
        }
        //Tal cual y normalizado: lo guardado antes de normalizar sigue contando dentro de su ventana.
        $statement = self::databaseOrFail()->prepare('SELECT * FROM ' . LoginAttemptsModel::TABLE . ' WHERE success = ? AND date >= ? AND (usernameAttempt IN (?, ?) OR ipGroup = ? OR (ipGroup IS NULL AND ip = ?)' . $byAccount . ')');
        $statement->execute(array_merge([LoginAttemptsModel::FAIL_ATTEMPT, $since, $username, self::normalizeUsername($username), self::ipGroup($ip), $ip], $accountParameters));
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * La lógica del límite, sin base: los segundos hasta que se levanta el bloqueo, a partir de las filas de login_attempts.
     *
     * @param array<mixed> $rows Filas con usernameAttempt, ip, success, date (Y-m-d H:i:s) y, si la columna existe, extraData
     * @param string $username
     * @param string $ip
     * @param \DateTimeInterface $now
     * @param array{maxFailuresPerUser: int, maxFailuresPerIP: int, windowMinutes: int, lockMinutes: int, uniformResponse: bool, oneUseCodeMinutes: int} $config
     * @param int|null $userID Las filas de esa cuenta cuentan para el usuario aunque se tecleara otro de sus identificadores
     * @return int
     */
    public static function secondsToUnlockFromRows(array $rows, string $username, string $ip, \DateTimeInterface $now, array $config, ?int $userID = null): int
    {
        $username = self::normalizeUsername($username);
        $ipGroup = self::ipGroup($ip);
        $byUser = [];
        $byIP = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !self::countsAsFailure($row)) {
                continue;
            }
            $date = \DateTime::createFromFormat('Y-m-d H:i:s', (string) ($row['date'] ?? ''));
            if ($date === false) {
                continue;
            }
            $sameName = $username !== '' && self::normalizeUsername((string) ($row['usernameAttempt'] ?? '')) === $username;
            $sameAccount = $userID !== null && isset($row['userID']) && (int) $row['userID'] === $userID;
            if ($sameName || $sameAccount) {
                $byUser[] = $date->getTimestamp();
            }
            if ($ip !== '' && self::ipGroup((string) ($row['ip'] ?? '')) === $ipGroup) {
                $byIP[] = $date->getTimestamp();
            }
        }
        $window = $config['windowMinutes'] * 60;
        $lock = $config['lockMinutes'] * 60;
        $until = max(self::lockedUntil($byUser, $config['maxFailuresPerUser'], $window, $lock), self::lockedUntil($byIP, $config['maxFailuresPerIP'], $window, $lock));
        return max(0, $until - $now->getTimestamp());
    }

    /**
     * Segundos hasta que se levanta el freno del login con contraseña para una IP; 0 si no hay freno.
     *
     * @param string $ip
     * @param \DateTimeInterface|null $now Null: la hora de la base, la misma con la que se guardan los intentos
     * @return int
     */
    public static function loginSecondsToUnlock(string $ip, ?\DateTimeInterface $now = null): int
    {
        $config = self::config();
        $database = self::databaseOrFail();
        $now = $now ?? self::databaseNow($database);
        return self::loginSecondsToUnlockFromRows(self::loginWindowRows($ip, $now), $ip, $now, $config);
    }

    /**
     * Las filas que lee loginSecondsToUnlock(): los fallos de la ventana del grupo de esa IP.
     *
     * @param string $ip
     * @param \DateTimeInterface $now
     * @return array<int,array<string,mixed>>
     */
    public static function loginWindowRows(string $ip, \DateTimeInterface $now): array
    {
        $config = self::config();
        $since = date('Y-m-d H:i:s', $now->getTimestamp() - ($config['windowMinutes'] + $config['lockMinutes']) * 60);
        //Una fila sin grupo es de antes de la columna: se compara por la dirección exacta.
        $statement = self::databaseOrFail()->prepare('SELECT * FROM ' . LoginAttemptsModel::TABLE . ' WHERE success = ? AND date >= ? AND (ipGroup = ? OR (ipGroup IS NULL AND ip = ?))');
        $statement->execute([LoginAttemptsModel::FAIL_ATTEMPT, $since, self::ipGroup($ip), $ip]);
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * La lógica del freno del login por IP, sin base: el fallo que completa loginMaxFailuresPerIP dentro de windowMinutes
     * frena esa IP lockMinutes desde él.
     *
     * @param array<mixed> $rows Filas con ip, success, date (Y-m-d H:i:s) y, si la columna existe, extraData
     * @param string $ip
     * @param \DateTimeInterface $now
     * @param array{windowMinutes: int, lockMinutes: int, loginMaxFailuresPerIP: int} $config
     * @return int
     */
    public static function loginSecondsToUnlockFromRows(array $rows, string $ip, \DateTimeInterface $now, array $config): int
    {
        if ($ip === '') {
            return 0;
        }
        $ipGroup = self::ipGroup($ip);
        $byIP = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !self::countsAsLoginFailure($row) || self::ipGroup((string) ($row['ip'] ?? '')) !== $ipGroup) {
                continue;
            }
            $date = \DateTime::createFromFormat('Y-m-d H:i:s', (string) ($row['date'] ?? ''));
            if ($date !== false) {
                $byIP[] = $date->getTimestamp();
            }
        }
        $until = self::lockedUntil($byIP, $config['loginMaxFailuresPerIP'], $config['windowMinutes'] * 60, $config['lockMinutes'] * 60);
        return max(0, $until - $now->getTimestamp());
    }

    /**
     * Si los fallos de contraseña de un usuario vienen de bastantes IP distintas como para bloquear la cuenta.
     *
     * @param string $username
     * @param \DateTimeInterface|null $now Null: la hora de la base, la misma con la que se guardan los intentos
     * @return bool
     */
    public static function loginShouldBlockAccount(string $username, ?\DateTimeInterface $now = null): bool
    {
        $config = self::config();
        $database = self::databaseOrFail();
        $now = $now ?? self::databaseNow($database);
        $since = date('Y-m-d H:i:s', $now->getTimestamp() - $config['loginAccountWindowMinutes'] * 60);
        $statement = $database->prepare('SELECT * FROM ' . LoginAttemptsModel::TABLE . ' WHERE success = ? AND date >= ? AND usernameAttempt IN (?, ?)');
        $statement->execute([LoginAttemptsModel::FAIL_ATTEMPT, $since, $username, self::normalizeUsername($username)]);
        return self::loginDistinctIPsFromRows($statement->fetchAll(\PDO::FETCH_ASSOC), $username, $now, $config) >= $config['loginAccountDistinctIPs'];
    }

    /**
     * Si una cuenta está BAJO ATAQUE: la misma condición con la que se bloquea una activa (P223 a), al menos $minFailures
     * fallos de contraseña en loginAccountWindowMinutes y desde loginAccountDistinctIPs IP distintas.
     *
     * @param string $username
     * @param int $minFailures UsersController::MAX_ATTEMPTS
     * @param \DateTimeInterface|null $now Null: la hora de la base, la misma con la que se guardan los intentos
     * @return bool
     */
    public static function loginAccountUnderAttack(string $username, int $minFailures, ?\DateTimeInterface $now = null): bool
    {
        $config = self::config();
        $database = self::databaseOrFail();
        $now = $now ?? self::databaseNow($database);
        $since = date('Y-m-d H:i:s', $now->getTimestamp() - $config['loginAccountWindowMinutes'] * 60);
        $statement = $database->prepare('SELECT * FROM ' . LoginAttemptsModel::TABLE . ' WHERE success = ? AND date >= ? AND usernameAttempt IN (?, ?)');
        $statement->execute([LoginAttemptsModel::FAIL_ATTEMPT, $since, $username, self::normalizeUsername($username)]);
        return self::loginAccountUnderAttackFromRows($statement->fetchAll(\PDO::FETCH_ASSOC), $username, $minFailures, $now, $config);
    }

    /**
     * La decisión de loginAccountUnderAttack(), sin base.
     *
     * @param array<mixed> $rows Filas con usernameAttempt, ip, success, date (Y-m-d H:i:s) y, si la columna existe, extraData
     * @param string $username
     * @param int $minFailures
     * @param \DateTimeInterface $now
     * @param array{loginAccountWindowMinutes: int, loginAccountDistinctIPs: int} $config
     * @return bool
     */
    public static function loginAccountUnderAttackFromRows(array $rows, string $username, int $minFailures, \DateTimeInterface $now, array $config): bool
    {
        $username = self::normalizeUsername($username);
        if ($username === '') {
            return false;
        }
        $since = $now->getTimestamp() - $config['loginAccountWindowMinutes'] * 60;
        $failures = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || !self::countsAsLoginFailure($row) || self::normalizeUsername((string) ($row['usernameAttempt'] ?? '')) !== $username) {
                continue;
            }
            $date = \DateTime::createFromFormat('Y-m-d H:i:s', (string) ($row['date'] ?? ''));
            if ($date !== false && $date->getTimestamp() >= $since && $date->getTimestamp() <= $now->getTimestamp()) {
                $failures++;
            }
        }
        return $failures >= $minFailures && self::loginDistinctIPsFromRows($rows, $username, $now, $config) >= $config['loginAccountDistinctIPs'];
    }

    /**
     * Cuántas IP distintas tienen fallos de contraseña de un usuario en las últimas loginAccountWindowMinutes, sin base.
     *
     * @param array<mixed> $rows Filas con usernameAttempt, ip, success, date (Y-m-d H:i:s) y, si la columna existe, extraData
     * @param string $username
     * @param \DateTimeInterface $now
     * @param array{loginAccountWindowMinutes: int} $config
     * @return int
     */
    public static function loginDistinctIPsFromRows(array $rows, string $username, \DateTimeInterface $now, array $config): int
    {
        $username = self::normalizeUsername($username);
        if ($username === '') {
            return 0;
        }
        $since = $now->getTimestamp() - $config['loginAccountWindowMinutes'] * 60;
        $ips = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !self::countsAsLoginFailure($row) || self::normalizeUsername((string) ($row['usernameAttempt'] ?? '')) !== $username) {
                continue;
            }
            $date = \DateTime::createFromFormat('Y-m-d H:i:s', (string) ($row['date'] ?? ''));
            if ($date !== false && $date->getTimestamp() >= $since && $date->getTimestamp() <= $now->getTimestamp()) {
                $ips[self::ipGroup((string) ($row['ip'] ?? ''))] = true;
            }
        }
        return count($ips);
    }

    /**
     * Si un usuario ya no puede recibir otro código de un uso: el último envío con éxito tiene menos de
     * SEND_MIN_SECONDS_BETWEEN, o hay SEND_MAX_PER_HOUR en la última hora.
     *
     * @param string[] $names Su nombre y su correo: generate-otp acepta los dos, y cada uno sería un contador aparte
     * @param \DateTimeInterface|null $now Null: la hora de la base, la misma con la que se guardan los intentos
     * @return bool
     */
    public static function sendLimitReached(array $names, ?\DateTimeInterface $now = null): bool
    {
        $names = array_values(array_filter($names, fn ($name): bool => is_string($name) && $name !== ''));
        if ($names === []) {
            return false;
        }
        $database = self::databaseOrFail();
        $now = $now ?? self::databaseNow($database);
        $since = date('Y-m-d H:i:s', $now->getTimestamp() - 3600);
        //Una consulta por nombre, POR MARCADOR: el nombre se escribió sin sesión.
        $statement = $database->prepare('SELECT * FROM ' . LoginAttemptsModel::TABLE . ' WHERE success = ? AND date >= ? AND usernameAttempt IN (?, ?)');
        $rows = [];
        foreach (array_unique($names) as $name) {
            $statement->execute([LoginAttemptsModel::SUCCESS_ATTEMPT, $since, $name, self::normalizeUsername($name)]);
            foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $rows[(string) ($row['id'] ?? count($rows))] = $row;
            }
        }
        return self::sendLimitReachedFromRows(array_values($rows), $names, $now);
    }

    /**
     * La decisión de sendLimitReached(), sobre filas ya leídas: cuentan los éxitos de VIA_GENERATE_OTP de cualquiera de
     * los nombres, sin distinguir mayúsculas, de la última hora. Una fila del futuro cuenta como reciente: falla cerrado.
     *
     * @param array<mixed> $rows Filas con usernameAttempt, success, date (Y-m-d H:i:s) y, si la columna existe, extraData
     * @param string[] $names
     * @param \DateTimeInterface $now
     * @return bool
     */
    public static function sendLimitReachedFromRows(array $rows, array $names, \DateTimeInterface $now): bool
    {
        $wanted = array_map(fn ($name): string => self::normalizeUsername((string) $name), $names);
        $nowTime = $now->getTimestamp();
        $times = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (int) ($row['success'] ?? LoginAttemptsModel::FAIL_ATTEMPT) !== LoginAttemptsModel::SUCCESS_ATTEMPT) {
                continue;
            }
            if (!in_array(self::normalizeUsername((string) ($row['usernameAttempt'] ?? '')), $wanted, true)) {
                continue;
            }
            $extraData = self::rowExtraData($row);
            if ($extraData !== null && ($extraData[self::EXTRA_DATA_VIA] ?? null) !== self::VIA_GENERATE_OTP) {
                continue;
            }
            $time = strtotime((string) ($row['date'] ?? ''));
            if ($time === false || $time < $nowTime - 3600) {
                continue;
            }
            $times[] = $time;
        }
        if ($times === []) {
            return false;
        }
        return $nowTime - max($times) < self::SEND_MIN_SECONDS_BETWEEN || count($times) >= self::SEND_MAX_PER_HOUR;
    }

    /**
     * Si una IP ya hizo $maxPerHour intentos registrados de una vía en la última hora (por su grupo, como los frenos), con
     * cualquier resultado y sin contar las respuestas frenadas.
     *
     * @param string $via
     * @param string $ip
     * @param int $maxPerHour
     * @param \DateTimeInterface|null $now Null: la hora de la base, la misma con la que se guardan los intentos
     * @return bool
     */
    public static function ipSendLimitReached(string $via, string $ip, int $maxPerHour, ?\DateTimeInterface $now = null): bool
    {
        $database = self::databaseOrFail();
        $now = $now ?? self::databaseNow($database);
        $since = date('Y-m-d H:i:s', $now->getTimestamp() - 3600);
        //Por marcador; una fila sin grupo es de antes de la columna: se compara por la dirección exacta.
        $statement = $database->prepare('SELECT * FROM ' . LoginAttemptsModel::TABLE . ' WHERE date >= ? AND (ipGroup = ? OR (ipGroup IS NULL AND ip = ?))');
        $statement->execute([$since, self::ipGroup($ip), $ip]);
        return self::ipSendLimitReachedFromRows($statement->fetchAll(\PDO::FETCH_ASSOC), $via, $ip, $maxPerHour, $now);
    }

    /**
     * La decisión de ipSendLimitReached(), sobre filas ya leídas: cuentan las filas de ESA vía del mismo grupo de IP en la
     * última hora, con cualquier resultado, salvo las respuestas frenadas (otpLocked). Sin datos legibles cuenta, y una
     * fila del futuro cuenta como reciente: falla cerrado.
     *
     * @param array<mixed> $rows Filas con ip, date (Y-m-d H:i:s) y, si la columna existe, extraData
     * @param string $via
     * @param string $ip
     * @param int $maxPerHour
     * @param \DateTimeInterface $now
     * @return bool
     */
    public static function ipSendLimitReachedFromRows(array $rows, string $via, string $ip, int $maxPerHour, \DateTimeInterface $now): bool
    {
        $ipGroup = self::ipGroup($ip);
        $since = $now->getTimestamp() - 3600;
        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || self::ipGroup((string) ($row['ip'] ?? '')) !== $ipGroup) {
                continue;
            }
            $extraData = self::rowExtraData($row);
            if ($extraData !== null && (($extraData[self::EXTRA_DATA_VIA] ?? null) !== $via || !empty($extraData[self::EXTRA_DATA_LOCKED]))) {
                continue;
            }
            $time = strtotime((string) ($row['date'] ?? ''));
            if ($time === false || $time < $since) {
                continue;
            }
            $count++;
        }
        return $count >= $maxPerHour;
    }

    /**
     * Registra un intento de una de las vías, con su vía en extraData.
     *
     * @param string $via La vía que se registra (una de VIAS cuenta para el límite)
     * @param int|null $userID
     * @param string $username
     * @param bool $success
     * @param string $message
     * @param bool $locked Si fue una respuesta bloqueada: se registra, pero no cuenta para el límite
     * @return int El id de la fila registrada (0 si no se guardó)
     */
    public static function record(string $via, ?int $userID, string $username, bool $success, string $message, bool $locked = false): int
    {
        $extraData = [self::EXTRA_DATA_VIA => $via];
        if ($locked) {
            $extraData[self::EXTRA_DATA_LOCKED] = true;
        }
        return LoginAttemptsModel::addLogin($userID, $username, $success, $message, $extraData);
    }

    /**
     * Anota el intento como FALLO antes de comparar el código, y devuelve su id: así una ráfaga paralela ya cuenta antes de
     * que ninguna comparación ocurra. Si el código acierta, settleAttempt() lo pasa a éxito.
     *
     * @param string $via
     * @param int|null $userID
     * @param string $username
     * @param string $message
     * @return int El id de la fila registrada (0 si no se guardó: settleAttempt() no hace nada con él)
     */
    public static function recordProvisionalFailure(string $via, ?int $userID, string $username, string $message): int
    {
        //El id sale de la entidad, no de lastInsertId(): addLogin() recorta el registro después y eso lo pone a 0.
        return self::record($via, $userID, $username, false, $message);
    }

    /**
     * Si, contado ya el intento provisional, el usuario o el grupo de su IP SUPERAN su tope en la ventana: entonces se
     * rechaza sin comparar el código.
     *
     * @param string $username
     * @param string $ip
     * @param int|null $userID
     * @return bool
     */
    public static function exceedsAfterProvisional(string $username, string $ip, ?int $userID): bool
    {
        $config = self::config();
        $now = self::databaseNow(self::databaseOrFail());
        $since = $now->getTimestamp() - $config['windowMinutes'] * 60;
        $name = self::normalizeUsername($username);
        $ipGroup = self::ipGroup($ip);
        $byUser = 0;
        $byIP = 0;
        foreach (self::windowRows($username, $ip, $now, $userID) as $row) {
            $date = \DateTime::createFromFormat('Y-m-d H:i:s', (string) ($row['date'] ?? ''));
            if (!self::countsAsFailure($row) || $date === false || $date->getTimestamp() < $since) {
                continue;
            }
            $sameName = $name !== '' && self::normalizeUsername((string) ($row['usernameAttempt'] ?? '')) === $name;
            $sameAccount = $userID !== null && isset($row['userID']) && (int) $row['userID'] === $userID;
            if ($sameName || $sameAccount) {
                $byUser++;
            }
            if ($ip !== '' && self::ipGroup((string) ($row['ip'] ?? '')) === $ipGroup) {
                $byIP++;
            }
        }
        return $byUser > $config['maxFailuresPerUser'] || $byIP > $config['maxFailuresPerIP'];
    }

    /**
     * Cierra un intento provisional: éxito si el código acertó.
     *
     * @param int $attemptID
     * @param bool $success
     * @param string $message
     * @return void
     */
    public static function settleAttempt(int $attemptID, bool $success, string $message): void
    {
        if ($attemptID <= 0) {
            return;
        }
        $statement = self::databaseOrFail()->prepare('UPDATE ' . LoginAttemptsModel::TABLE . ' SET success = ?, message = ? WHERE id = ?');
        $statement->execute([$success ? LoginAttemptsModel::SUCCESS_ATTEMPT : LoginAttemptsModel::FAIL_ATTEMPT, $message, $attemptID]);
    }

    /**
     * La respuesta de un intento bloqueado: 429 con Retry-After y un mensaje genérico. Se registra marcada, y no cuenta.
     *
     * @param ResponseRoute $response
     * @param string $via La vía que se registra (una de VIAS cuenta para el límite)
     * @param string $username
     * @param int $seconds
     * @return ResponseRoute
     */
    public static function lockedResponse(ResponseRoute $response, string $via, string $username, int $seconds): ResponseRoute
    {
        $seconds = max(1, $seconds);
        self::record($via, null, $username, false, self::lockedMessage(), true);
        return $response->withHeader('Retry-After', (string) $seconds)->withJson([
            'success' => false,
            'error' => self::ERROR_TOO_MANY_ATTEMPTS,
            'message' => self::lockedMessage(),
            'retryAfter' => $seconds,
        ], 429);
    }

    /**
     * La respuesta bloqueada del formulario de acceso: la de lockedResponse(), con los campos que el cliente del login
     * espera (sin `auth` lo trata como un error inesperado).
     *
     * @param ResponseRoute $response
     * @param string $via VIA_LOGIN_PASSWORD o VIA_LOGIN_TOTP
     * @param string $username
     * @param int $seconds
     * @return ResponseRoute
     */
    public static function lockedLoginResponse(ResponseRoute $response, string $via, string $username, int $seconds): ResponseRoute
    {
        $seconds = max(1, $seconds);
        self::record($via, null, $username, false, self::lockedMessage(), true);
        return $response->withHeader('Retry-After', (string) $seconds)->withJson([
            'success' => false,
            'auth' => false,
            'isAuth' => false,
            'token' => '',
            'error' => self::ERROR_TOO_MANY_ATTEMPTS,
            'user' => $username,
            'message' => self::lockedMessage(),
            'userData' => [],
            'retryAfter' => $seconds,
        ], 429);
    }

    /**
     * @return string
     */
    public static function lockedMessage(): string
    {
        return __(self::LANG_GROUP, 'Demasiados intentos. Inténtelo de nuevo más tarde.');
    }

    /**
     * La respuesta de generate-otp con uniformResponse: la misma exista o no el usuario.
     *
     * @return string
     */
    public static function uniformOTPMessage(): string
    {
        return __(self::LANG_GROUP, 'Si el usuario existe, recibirá un código en su correo.');
    }

    /**
     * @param array<mixed> $row
     * @return bool
     */
    protected static function countsAsFailure(array $row): bool
    {
        if ((int) ($row['success'] ?? LoginAttemptsModel::SUCCESS_ATTEMPT) !== LoginAttemptsModel::FAIL_ATTEMPT) {
            return false;
        }
        $extraData = self::rowExtraData($row);
        if ($extraData === null) {
            return true;
        }
        return in_array($extraData[self::EXTRA_DATA_VIA] ?? null, self::VIAS, true) && empty($extraData[self::EXTRA_DATA_LOCKED]);
    }

    /**
     * Si una fila es un fallo del login con contraseña que cuenta para su freno.
     *
     * @param array<mixed> $row
     * @return bool
     */
    protected static function countsAsLoginFailure(array $row): bool
    {
        if ((int) ($row['success'] ?? LoginAttemptsModel::SUCCESS_ATTEMPT) !== LoginAttemptsModel::FAIL_ATTEMPT) {
            return false;
        }
        $extraData = self::rowExtraData($row);
        if ($extraData === null) {
            return true;
        }
        return ($extraData[self::EXTRA_DATA_VIA] ?? null) === self::VIA_LOGIN_PASSWORD && empty($extraData[self::EXTRA_DATA_LOCKED]);
    }

    /**
     * @return \PDO
     */
    protected static function databaseOrFail(): \PDO
    {
        $database = (new BaseModel())->getDatabase();
        //SIN BASE NO SE PUEDE CONTAR: falla cerrado, el login no sigue sin comprobar su freno.
        if ($database === null) {
            throw new \RuntimeException('OTPRateLimiter: sin conexión a la base no se puede comprobar el límite de intentos.');
        }
        return $database;
    }

    /**
     * @param \PDO $database
     * @return \DateTimeInterface La hora de la base, la misma con la que se guardan los intentos
     */
    protected static function databaseNow(\PDO $database): \DateTimeInterface
    {
        $statement = $database->prepare('SELECT NOW()');
        $statement->execute();
        $databaseNow = $statement->fetchColumn();
        $parsed = is_string($databaseNow) ? \DateTime::createFromFormat('Y-m-d H:i:s', $databaseNow) : false;
        return $parsed !== false ? $parsed : new \DateTime();
    }

    /**
     * Hasta cuándo bloquean unos fallos: el que completa $max dentro de la ventana bloquea $lock segundos desde él.
     *
     * @param int[] $times Marcas de tiempo de los fallos
     * @param int $max
     * @param int $window Segundos
     * @param int $lock Segundos
     * @return int Marca de tiempo; 0 si nunca se completó el tope
     */
    protected static function lockedUntil(array $times, int $max, int $window, int $lock): int
    {
        sort($times);
        $until = 0;
        $count = count($times);
        for ($index = $max - 1; $index < $count; $index++) {
            if ($times[$index] - $times[$index - $max + 1] <= $window) {
                $until = max($until, $times[$index] + $lock);
            }
        }
        return $until;
    }

    /**
     * @param mixed $value
     * @param int $default
     * @return int
     */
    protected static function positiveInt($value, int $default): int
    {
        return is_int($value) && $value > 0 ? $value : $default;
    }
}
