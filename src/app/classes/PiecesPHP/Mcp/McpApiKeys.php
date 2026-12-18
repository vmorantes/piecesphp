<?php

/**
 * McpApiKeys.php
 */

namespace PiecesPHP\Mcp;

use EventsLog\LogsRoutes;
use EventsLog\Mappers\LogsMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItemGroup;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\VisitorIP;
use PiecesPHP\Mcp\Mappers\McpApiKeyMapper;
use PiecesPHP\Mcp\Mappers\McpApiKeyUsageMapper;
use PiecesPHP\UserSystem\Authentication\Impersonation;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserHierarchy;

/**
 * McpApiKeys - Las claves de API de la entrada externa del MCP (ADR 0097): emitir, revocar y verificar. Una clave lleva
 * herramientas externas; una que escribe (una puerta) en su lista es el alcance expreso de escritura (P469).
 *
 * La emite su propio dueño, de un tipo que la política deja crear (McpApiKeysPolicy), con caducidad, y solo con lo que
 * el dueño puede usar. Cerrar las sesiones del dueño (cambiar la contraseña, «cerrar las demás», cerrarlas todas) revoca
 * sus claves vivas (onOwnerSessionsClosed()); cerrar UNA sesión o salir, no.
 *
 * La clave es «pcmcp_<selector>_<verificador>»: el selector (16 caracteres base64url) busca la fila y del verificador
 * (64 hex) solo se guarda su sha256. La clave en claro la devuelve issue() una vez y no va a registros ni a meta.
 *
 * Cada clave tiene dos topes de peticiones servidas, por minuto y por día, en franjas de hora local (consumeQuota()).
 *
 * @package     PiecesPHP\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class McpApiKeys
{
    const TABLE = McpApiKeyMapper::TABLE;
    const PREFIX = 'pcmcp_';

    const LABEL_MAX_LENGTH = 100;
    const SELECTOR_BYTES = 12;
    const VERIFIER_BYTES = 32;

    /**
     * El selector mide exactamente 16 y puede llevar «_» y «-»: por eso la longitud fija y no un separador.
     */
    const KEY_PATTERN = '/^pcmcp_([A-Za-z0-9_-]{16})_([0-9a-f]{64})$/D';

    const LOG_ISSUED = 'MCP_API_KEY_ISSUED';
    const LOG_REVOKED = 'MCP_API_KEY_REVOKED';
    const LOG_REVOKED_BY_SESSIONS = 'MCP_API_KEY_REVOKED_BY_SESSIONS';

    const USAGE_TABLE = McpApiKeyUsageMapper::TABLE;

    const STATUS_LIVE = 'live';
    const STATUS_EXPIRED = 'expired';
    const STATUS_REVOKED = 'revoked';

    /**
     * Las columnas que pueden salir de esta clase hacia una pantalla. Nunca verifierHash; meta tampoco.
     */
    const PUBLIC_COLUMNS = ['id', 'owner', 'label', 'selector', 'tools', 'createdAt', 'createdBy', 'expiresAt', 'revokedAt', 'revokedBy', 'lastUsedAt', 'lastUsedIp'];

    /**
     * Peticiones servidas por clave en un minuto de reloj.
     */
    const MAX_CALLS_PER_MINUTE = 60;

    /**
     * Peticiones servidas por clave en un día de reloj, de medianoche a medianoche.
     */
    const MAX_CALLS_PER_DAY = 5000;

    /**
     * Una de cada tantas peticiones sumadas poda las franjas viejas.
     */
    const USAGE_PRUNE_ONE_IN = 100;
    const USAGE_KEEP_MINUTE_SECONDS = 86400;
    const USAGE_KEEP_DAY_DAYS = 90;

    /**
     * Solo las respuestas seguras: un fallo de la base se vuelve a preguntar.
     *
     * @var array<string,bool>
     */
    private static $tableStateMemo = [];

    /**
     * Emite una clave para su dueño y devuelve su id y la clave en claro, la única vez que se ve. Quien la crea es el dueño:
     * con una sesión abierta, tiene que ser la suya, y no suplantando. Sin sesión, solo desde la terminal (DE24, DE26). La
     * sesión se mira antes de guardar y otra vez después: si se cerró, la clave no queda (DE19, DE27). No se llama dentro
     * de una transacción (DE28).
     *
     * @param int $owner
     * @param string $label 1-100 caracteres, recortada
     * @param array<mixed> $tools Claves de herramientas externas del catálogo que el dueño puede usar
     * @param \DateTimeInterface|null $expiresAt Obligatoria y futura, sin techo: null se rechaza con su mensaje
     * @return array{id:int, key:string}
     * @throws \InvalidArgumentException si la etiqueta, la caducidad, el dueño, su tipo o las herramientas no valen
     * @throws \RuntimeException si no se puede guardar
     * @throws \LogicException si se llama dentro de una transacción
     */
    public static function issue(int $owner, string $label, array $tools, ?\DateTimeInterface $expiresAt): array
    {
        $label = trim($label);
        $labelLength = mb_strlen($label);
        if ($labelLength < 1 || $labelLength > self::LABEL_MAX_LENGTH) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'El nombre de la clave tiene que tener entre 1 y 100 caracteres.'));
        }
        $now = time();
        if ($expiresAt === null) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'La clave necesita una fecha de caducidad.'));
        }
        if ($expiresAt->getTimestamp() <= $now) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'La fecha de caducidad de la clave ya pasó.'));
        }
        $database = self::database();
        if ($database->inTransaction()) {
            throw new \LogicException('McpApiKeys::issue() no se llama dentro de una transacción: con REPEATABLE READ no vería el cierre de la sesión ni lo vería la revocación.');
        }
        $session = getLoggedFrameworkUser();
        $sessionHash = $session !== null ? UserSessions::currentHash() : null;
        if (self::needsSession($session, $sessionHash, \PHP_SAPI)) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'Para crear una clave hace falta una sesión abierta.'));
        }
        if ($sessionHash === null) {
            //En la terminal, el usuario del terminalToken no tiene fila de sesión: cuenta como sin sesión.
            $session = null;
        }
        if (($session !== null && (int) $session->id !== $owner) || Impersonation::isImpersonating()) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'Cada persona crea sus propias claves: no se puede crear una para otro usuario ni suplantando.'));
        }
        if ($session !== null && self::sessionProblem($owner) !== null) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'Tu sesión se cerró mientras se creaba la clave: no se ha creado.'));
        }
        $ownerProblem = McpExternalAccess::ownerProblem($owner);
        if ($ownerProblem !== null) {
            throw new \InvalidArgumentException($ownerProblem);
        }
        $ownerRow = McpExternalAccess::ownerRow($owner);
        if ($ownerRow === null) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'El dueño de la clave no existe.'));
        }
        $ownerType = (int) $ownerRow->type;
        if (!McpApiKeysPolicy::canCreate($ownerType)) {
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'La política de claves no deja crear claves de API a tu tipo de usuario.'));
        }
        $tools = self::validTools($tools, $ownerType);
        $ownerName = (string) $ownerRow->username;

        $selector = self::base64url(random_bytes(self::SELECTOR_BYTES));
        $verifier = bin2hex(random_bytes(self::VERIFIER_BYTES));
        $statement = $database->prepare('INSERT INTO `' . self::TABLE . '` (owner, label, selector, verifierHash, tools, createdAt, createdBy, expiresAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([
            $owner,
            $label,
            $selector,
            hash('sha256', $verifier),
            json_encode($tools, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
            date('Y-m-d H:i:s', $now),
            $owner,
            date('Y-m-d H:i:s', $expiresAt->getTimestamp()),
        ]);
        $id = (int) $database->lastInsertId();
        if ($id < 1) {
            throw new \RuntimeException('No se pudo guardar la clave de API del MCP.');
        }
        //Tras guardarla: un cierre de sesiones que llegó en medio ya pasó por las claves vivas y no vio esta. La clave no
        //llegó a nadie (se devuelve al final): se borra, sin nada que auditar.
        if ($session !== null && self::sessionProblem($owner) !== null) {
            $delete = $database->prepare('DELETE FROM `' . self::TABLE . '` WHERE id = ?');
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza.
            $delete->execute([$id]);
            throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'Tu sesión se cerró mientras se creaba la clave: no se ha creado.'));
        }
        self::log(self::LOG_ISSUED, $id, $label, $ownerName, $ownerName);
        return ['id' => $id, 'key' => self::PREFIX . $selector . '_' . $verifier];
    }

    /**
     * Revoca las claves vivas del dueño porque se cerraron sus sesiones (DE10): al cambiar su contraseña, con «cerrar las
     * demás» o al cerrarlas todas. Cada una queda revocada por el usuario de la sesión (o nadie) y anotada con el motivo.
     * Corre también con el módulo apagado (DE22); sin la tabla no hace nada. No lanza: un fallo va al registro de errores,
     * con las claves que siguen vivas (DE23), y quien la llama sigue (el cambio de contraseña ya está guardado).
     *
     * @param int $owner
     * @param string $reason El motivo de cierre (UserSessions::REASON_*)
     * @return int Cuántas revocó
     */
    public static function onOwnerSessionsClosed(int $owner, string $reason): int
    {
        return self::revokeLive($owner, $reason);
    }

    /**
     * Revoca las claves vivas de todos: se cerraron las sesiones de todos (sessions-revoke-all). Como onOwnerSessionsClosed().
     *
     * @param string $reason
     * @return int Cuántas revocó
     */
    public static function onAllSessionsClosed(string $reason): int
    {
        return self::revokeLive(null, $reason);
    }

    /**
     * Revoca una clave viva. false si no existe o ya estaba revocada.
     *
     * @param int $id
     * @param int|null $by null: el usuario de la sesión o, sin ella, el del sistema
     * @return bool
     */
    public static function revoke(int $id, ?int $by = null): bool
    {
        $database = self::database();
        $by = $by ?? self::actorID();
        $byName = self::username($database, $by);
        if ($byName === null) {
            return false;
        }
        $statement = $database->prepare('UPDATE `' . self::TABLE . '` SET revokedAt = ?, revokedBy = ? WHERE id = ? AND revokedAt IS NULL');
        $statement->execute([date('Y-m-d H:i:s'), $by, $id]);
        if ($statement->rowCount() < 1) {
            return false;
        }
        //RETORNO-IGNORADO: cuántos se borraron no cambia nada; un fallo ya va al registro y la subida mira la clave en vivo.
        McpUploadTickets::discardLiveForKey($id);
        $row = self::rowBy($database, 'id', $id);
        if ($row !== null) {
            self::log(self::LOG_REVOKED, $id, (string) $row['label'], (string) (self::username($database, (int) $row['owner']) ?? $row['owner']), $byName);
        }
        return true;
    }

    /**
     * Revoca una clave viva de ESE dueño, por él mismo. false si no existe, no es suya o ya estaba revocada: las tres
     * responden igual.
     *
     * @param int $id
     * @param int $owner
     * @return bool
     */
    public static function revokeOwn(int $id, int $owner): bool
    {
        $database = self::database();
        $ownerName = self::username($database, $owner);
        if ($ownerName === null) {
            return false;
        }
        $statement = $database->prepare('UPDATE `' . self::TABLE . '` SET revokedAt = ?, revokedBy = ? WHERE id = ? AND owner = ? AND revokedAt IS NULL');
        $statement->execute([date('Y-m-d H:i:s'), $owner, $id, $owner]);
        if ($statement->rowCount() < 1) {
            return false;
        }
        //RETORNO-IGNORADO: cuántos se borraron no cambia nada; un fallo ya va al registro y la subida mira la clave en vivo.
        McpUploadTickets::discardLiveForKey($id);
        $row = self::rowBy($database, 'id', $id);
        self::log(self::LOG_REVOKED, $id, $row !== null ? (string) $row['label'] : '', $ownerName, $ownerName);
        return true;
    }

    /**
     * Las herramientas del catálogo que una clave puede llevar, sin mirar a nadie: externas y, si escriben, una puerta
     * con su ruta válida.
     *
     * @return list<McpTool>
     */
    public static function externalTools(): array
    {
        return array_values(array_filter(McpToolRegistry::all(), fn(McpTool $tool): bool => self::isKeyTool($tool)));
    }

    /**
     * Las que un dueño de ese tipo puede poner en una clave: externas, con el permiso de su tipo a su ruta y permitidas
     * por la política. Es el criterio de issue().
     *
     * @param int $ownerType
     * @param array{factory?:bool, creators?:list<int>, grantable:array<int,list<string>>}|null $policy La de
     * McpApiKeysPolicy::current() ya calculada (una vez por petición al pintar la matriz); null: la lee
     * @return list<McpTool>
     */
    public static function grantableTools(int $ownerType, ?array $policy = null): array
    {
        $policy = $policy ?? McpApiKeysPolicy::current();
        return array_values(array_filter(self::externalTools(), fn(McpTool $tool): bool => self::ownerCanUse($tool, $ownerType) && McpApiKeysPolicy::allowsToolIn($policy, $ownerType, $tool->key())));
    }

    /**
     * Si los permisos del tipo le dan la ruta de la herramienta (sin la política). En la matriz, la casilla que no, va
     * desactivada.
     *
     * @param McpTool $tool
     * @param int $ownerType
     * @return bool
     */
    public static function ownerCanUse(McpTool $tool, int $ownerType): bool
    {
        return Roles::hasPermissions($tool->permissionRoute(), $ownerType, true);
    }

    /**
     * El estado de una fila: revocada manda sobre caducada.
     *
     * @param array<string,mixed> $row Con revokedAt y expiresAt
     * @param int|null $now Por omisión, ahora
     * @return string Uno de STATUS_*
     */
    public static function status(array $row, ?int $now = null): string
    {
        if (($row['revokedAt'] ?? null) !== null) {
            return self::STATUS_REVOKED;
        }
        $expiresAt = $row['expiresAt'] ?? null;
        if ($expiresAt !== null) {
            $expires = strtotime((string) $expiresAt);
            if ($expires === false || $expires <= ($now ?? time())) {
                return self::STATUS_EXPIRED;
            }
        }
        return self::STATUS_LIVE;
    }

    /**
     * Las claves de un dueño, la más nueva primero (publicRow()).
     *
     * @param int $owner
     * @return list<array<string,mixed>>
     */
    public static function ownedBy(int $owner): array
    {
        return self::publicRows('k.owner = ?', [$owner]);
    }

    /**
     * Una clave si quien mira la alcanza (visibleTo()); null si no existe o no la alcanza, que responden igual (404).
     *
     * @param int $id
     * @param object $actor Con id, type y organization (UserDataPackage)
     * @return array<string,mixed>|null La de publicRow()
     */
    public static function visibleRow(int $id, object $actor): ?array
    {
        $row = self::publicRows('k.id = ?', [$id])[0] ?? null;
        return $row !== null && self::visibleTo($actor, $row) ? $row : null;
    }

    /**
     * Si quien mira alcanza la clave: la suya, o la de un dueño sobre el que UserHierarchy::canActOn() da verdadero (P474).
     * La de un dueño que ya no existe, solo root. Es UserHierarchy::canSee(), el criterio de las sesiones.
     *
     * @param object $actor Con id, type y organization (UserDataPackage)
     * @param array<string,mixed> $row Con owner, ownerType y ownerOrganization (publicRow() o adminSelectFields())
     * @return bool
     */
    public static function visibleTo(object $actor, array $row): bool
    {
        $ownerType = $row['ownerType'] ?? null;
        $ownerOrganization = $row['ownerOrganization'] ?? null;
        return UserHierarchy::canSee(
            $actor,
            (int) ($row['owner'] ?? 0),
            is_numeric($ownerType) ? (int) $ownerType : null,
            is_numeric($ownerOrganization) ? (int) $ownerOrganization : null
        );
    }

    /**
     * Los campos de la consulta de la tabla de administración: PUBLIC_COLUMNS y, del dueño, ownerUsername, ownerType,
     * ownerOrganization y ownerRank (para adminVisibilityGroup()). Solo constantes.
     *
     * @return list<string>
     */
    public static function adminSelectFields(): array
    {
        $table = self::TABLE;
        $fields = array_map(fn(string $column): string => "{$table}.{$column}", self::PUBLIC_COLUMNS);
        $fields[] = self::ownerColumnSQL('username') . ' AS ownerUsername';
        $fields[] = self::ownerColumnSQL('type') . ' AS ownerType';
        $fields[] = self::ownerColumnSQL('organization') . ' AS ownerOrganization';
        $fields[] = UserHierarchy::rankSQL(self::ownerColumnSQL('type')) . ' AS ownerRank';
        return $fields;
    }

    /**
     * La subconsulta de una columna del dueño de la clave. Solo con nombres de columna constantes.
     *
     * @param string $column
     * @return string
     */
    private static function ownerColumnSQL(string $column): string
    {
        $table = self::TABLE;
        $users = UsersModel::TABLE;
        return "(SELECT {$users}.{$column} FROM {$users} WHERE {$users}.id = {$table}.owner)";
    }

    /**
     * El alcance de quien mira, como grupo HAVING sobre los alias de adminSelectFields(); null si es root. Como
     * UserSessionsController::dataTables().
     *
     * @param object $actor
     * @return HavingItemGroup|null
     */
    public static function adminVisibilityGroup(object $actor): ?HavingItemGroup
    {
        return UserHierarchy::visibilityGroup($actor, 'owner', 'ownerRank', 'ownerOrganization');
    }

    /**
     * Lo que el registro de eventos anotó con la referencia de la clave, lo más nuevo primero, con el texto ya resuelto
     * como lo pinta el registro.
     *
     * @param int $id
     * @param int $limit
     * @return list<array{createdAt:string, text:string}>
     */
    public static function activity(int $id, int $limit = 50): array
    {
        if (!LogsRoutes::enabled()) {
            return [];
        }
        $entries = [];
        foreach (LogsMapper::allByReference((string) $id, self::TABLE) as $log) {
            if (!$log instanceof LogsMapper) {
                continue;
            }
            /** @var LogsMapper $log */
            $createdAt = $log->createdAt;
            $entries[] = [
                'createdAt' => $createdAt instanceof \DateTimeInterface ? $createdAt->format('Y-m-d H:i:s') : (string) $createdAt,
                'text' => $log->getMessage(),
            ];
            if (count($entries) >= max(1, $limit)) {
                break;
            }
        }
        return $entries;
    }

    /**
     * Lo gastado de los topes en la franja de minuto y en la de día de ahora, con las franjas de consumeQuota(). Sin la
     * tabla del uso (un clon que no aplicó su actualización), ceros: las pantallas no dan un 500 por eso.
     *
     * @param int $id
     * @param int|null $now Por omisión, ahora
     * @return array{minute:int, day:int}
     */
    public static function usage(int $id, ?int $now = null): array
    {
        $now = $now ?? time();
        $usage = ['minute' => 0, 'day' => 0];
        if (self::tableState(self::USAGE_TABLE) !== true) {
            return $usage;
        }
        $statement = self::database()->prepare('SELECT period, calls FROM `' . self::USAGE_TABLE . '` WHERE keyId = ? AND ((period = ? AND periodStart = ?) OR (period = ? AND periodStart = ?))');
        $statement->execute([$id, McpApiKeyUsageMapper::PERIOD_MINUTE, date('Y-m-d H:i:s', $now - $now % 60), McpApiKeyUsageMapper::PERIOD_DAY, date('Y-m-d 00:00:00', $now)]);
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $usage[$row['period'] === McpApiKeyUsageMapper::PERIOD_MINUTE ? 'minute' : 'day'] = (int) $row['calls'];
        }
        return $usage;
    }

    /**
     * Las claves vivas que con esa política perderían herramientas que hoy la política les deja, por el tipo de su dueño.
     * Calcula, no guarda. Con $actor, las que no alcanza (visibleTo()) salen sin id, nombre ni dueño: se cuentan, no se
     * nombran.
     *
     * @param array{factory?:bool, creators?:list<int>, grantable:array<int,list<string>>} $policy La de
     * McpApiKeysPolicy::candidate()
     * @param object|null $actor
     * @return list<array{id:int, label:string, owner:int, ownerName:string, tools:list<string>, visible:bool}>
     */
    public static function liveKeysLosingTools(array $policy, ?object $actor = null): array
    {
        if (!self::tableExists()) {
            return [];
        }
        $current = McpApiKeysPolicy::current();
        $losing = [];
        foreach (self::publicRows('k.revokedAt IS NULL AND (k.expiresAt IS NULL OR k.expiresAt > ?)', [date('Y-m-d H:i:s')]) as $row) {
            //Sin dueño la clave ya no sirve: no pierde nada.
            if ($row['ownerType'] === null) {
                continue;
            }
            $type = (int) $row['ownerType'];
            $lost = array_values(array_filter($row['tools'], fn(string $key): bool => McpApiKeysPolicy::allowsToolIn($current, $type, $key) && !McpApiKeysPolicy::allowsToolIn($policy, $type, $key)));
            if ($lost === []) {
                continue;
            }
            $visible = $actor === null || self::visibleTo($actor, $row);
            $losing[] = [
                'id' => $visible ? (int) $row['id'] : 0,
                'label' => $visible ? (string) $row['label'] : '',
                'owner' => $visible ? (int) $row['owner'] : 0,
                'ownerName' => $visible ? (string) ($row['ownerUsername'] ?? '') : '',
                'tools' => $visible ? $lost : [],
                'visible' => $visible,
            ];
        }
        return $losing;
    }

    /**
     * La fila de una clave válida (existe, el verificador casa, ni revocada ni caducada), o null por cualquier otro motivo.
     * No escribe: el uso lo anota markUsed() cuando la petición se va a servir.
     *
     * `createdAt` es la marca de tiempo de su emisión (null si no se entiende): con ella se compara la revocación por
     * sesiones del dueño.
     *
     * @param string|null $presented
     * @return array{id:int, owner:int, label:string, tools:list<string>, selector:string, createdAt:int|null}|null
     */
    public static function verify(?string $presented): ?array
    {
        $parts = self::parse($presented);
        if ($parts === null || !self::tableExists()) {
            return null;
        }
        try {
            $row = self::rowBy(self::database(), 'selector', $parts['selector']);
        } catch (\Throwable $e) {
            log_exception($e);
            return null;
        }
        //Sin fila se compara igual, contra un resumen que no casa con nada: el tiempo no dice si el selector existe.
        $stored = $row !== null ? (string) $row['verifierHash'] : str_repeat('0', 64);
        $matches = hash_equals($stored, hash('sha256', $parts['verifier']));
        if (!$matches || $row === null || $row['revokedAt'] !== null) {
            return null;
        }
        if ($row['expiresAt'] !== null) {
            $expires = strtotime((string) $row['expiresAt']);
            if ($expires === false || $expires <= time()) {
                return null;
            }
        }
        $tools = json_decode((string) $row['tools'], true);
        $tools = is_array($tools) ? array_values(array_filter($tools, 'is_string')) : [];
        $createdAt = strtotime((string) $row['createdAt']);
        return [
            'id' => (int) $row['id'],
            'owner' => (int) $row['owner'],
            'label' => (string) $row['label'],
            'tools' => $tools,
            'selector' => (string) $row['selector'],
            'createdAt' => $createdAt !== false ? $createdAt : null,
        ];
    }

    /**
     * Lo de verify() para una clave ya conocida por su id (la de un ticket de subida): la fila si sigue viva (ni revocada
     * ni caducada); null si no existe o no lo está. Sin el secreto: quien la llama ya probó otro (el del ticket).
     *
     * @param int $id
     * @return array{id:int, owner:int, label:string, tools:list<string>, selector:string, createdAt:int|null}|null
     */
    public static function liveById(int $id): ?array
    {
        if ($id < 1 || !self::tableExists()) {
            return null;
        }
        try {
            $row = self::rowBy(self::database(), 'id', $id);
        } catch (\Throwable $e) {
            log_exception($e);
            return null;
        }
        if ($row === null || self::status($row) !== self::STATUS_LIVE) {
            return null;
        }
        $tools = json_decode((string) $row['tools'], true);
        $createdAt = strtotime((string) $row['createdAt']);
        return [
            'id' => (int) $row['id'],
            'owner' => (int) $row['owner'],
            'label' => (string) $row['label'],
            'tools' => is_array($tools) ? array_values(array_filter($tools, 'is_string')) : [],
            'selector' => (string) $row['selector'],
            'createdAt' => $createdAt !== false ? $createdAt : null,
        ];
    }

    /**
     * Anota el último uso de una clave: la hora y la IP. Un fallo al anotar va al registro de errores y no se propaga.
     *
     * @param int $id
     * @return void
     */
    public static function markUsed(int $id): void
    {
        try {
            $statement = self::database()->prepare('UPDATE `' . self::TABLE . '` SET lastUsedAt = ?, lastUsedIp = ? WHERE id = ?');
            $statement->execute([date('Y-m-d H:i:s'), mb_substr(VisitorIP::get(), 0, 45), $id]);
        } catch (\Throwable $e) {
            //Anotar el uso no puede negar una clave buena.
            log_exception($e);
        }
    }

    /**
     * Cuenta una petición que se va a servir en las franjas de minuto y de día de la clave, si las dos están por debajo
     * de su tope. Si una no lo está no suma a ninguna, y devuelve cuál, su tope y los segundos hasta que se renueva.
     *
     * Comprobar y sumar es UNA sentencia sobre las dos filas (incrementUsage()): dos peticiones a la vez no pasan las dos
     * del tope, y una rechazada no suma. De vez en cuando poda las franjas viejas; si la poda falla, se registra y sigue.
     *
     * @param int $id
     * @param int|null $now Por omisión, ahora
     * @return array{period:string, limit:int, retryAfter:int}|null null: contada, se puede servir
     * @throws \RuntimeException|\PDOException si la base falla: sin contar no se sirve
     */
    public static function consumeQuota(int $id, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $database = self::database();
        //Con el desfase de la zona en minutos enteros, el minuto de reloj local empieza en un múltiplo de 60.
        $minuteStart = date('Y-m-d H:i:s', $now - $now % 60);
        $dayStart = date('Y-m-d 00:00:00', $now);
        if (!self::incrementUsage($database, $id, $minuteStart, $dayStart)) {
            //Con las dos filas ya creadas, no sumar es un tope pasado: sin INSERT, que gasta AUTO_INCREMENT y bloqueos.
            if (self::usageRows($database, $id, $minuteStart, $dayStart) === 2) {
                return self::exceededQuota($database, $id, $dayStart, $now);
            }
            //La primera petición de una franja no tiene fila: se crean a cero y se repite.
            $insert = $database->prepare('INSERT INTO `' . self::USAGE_TABLE . '` (keyId, period, periodStart, calls) VALUES (?, ?, ?, 0), (?, ?, ?, 0) ON DUPLICATE KEY UPDATE calls = calls');
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza.
            $insert->execute([$id, McpApiKeyUsageMapper::PERIOD_MINUTE, $minuteStart, $id, McpApiKeyUsageMapper::PERIOD_DAY, $dayStart]);
            if (!self::incrementUsage($database, $id, $minuteStart, $dayStart)) {
                return self::exceededQuota($database, $id, $dayStart, $now);
            }
        }
        if (random_int(1, self::USAGE_PRUNE_ONE_IN) === 1) {
            try {
                self::pruneUsage($now);
            } catch (\Throwable $e) {
                //Podar no puede negar una petición que ya se contó.
                log_exception($e);
            }
        }
        return null;
    }

    /**
     * Borra las franjas de minuto de hace más de un día y las de día de hace más de 90 días. Devuelve cuántas filas.
     *
     * @param int|null $now Por omisión, ahora
     * @return int
     * @throws \RuntimeException|\PDOException si la base falla
     */
    public static function pruneUsage(?int $now = null): int
    {
        $now = $now ?? time();
        $statement = self::database()->prepare('DELETE FROM `' . self::USAGE_TABLE . '` WHERE (period = ? AND periodStart < ?) OR (period = ? AND periodStart < ?)');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo borrado lo dice rowCount().
        $statement->execute([
            McpApiKeyUsageMapper::PERIOD_MINUTE,
            date('Y-m-d H:i:s', $now - self::USAGE_KEEP_MINUTE_SECONDS),
            McpApiKeyUsageMapper::PERIOD_DAY,
            date('Y-m-d H:i:s', (int) strtotime('-' . self::USAGE_KEEP_DAY_DAYS . ' days', $now)),
        ]);
        return $statement->rowCount();
    }

    /**
     * Si la tabla de las claves existe en la base actual. Falla cerrado: si no se puede saber, no.
     *
     * @return bool
     */
    public static function tableExists(): bool
    {
        return self::tableState(self::TABLE) === true;
    }

    /**
     * Si una tabla existe en la base actual: true, false si la base dice que no, null si no se pudo saber (el error va
     * al registro). Por `information_schema`, como TaskRunMapper::tableExists(): `SHOW TABLES LIKE` toma el `_` por
     * comodín.
     *
     * @param string $table
     * @return bool|null
     */
    public static function tableState(string $table): ?bool
    {
        if (array_key_exists($table, self::$tableStateMemo)) {
            return self::$tableStateMemo[$table];
        }
        try {
            $statement = self::database()->prepare('SELECT COUNT(*) FROM `information_schema`.`tables` WHERE `table_schema` = DATABASE() AND `table_name` = ?');
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo que cuenta es el COUNT que sigue.
            $statement->execute([$table]);
            self::$tableStateMemo[$table] = ((int) $statement->fetchColumn()) > 0;
            return self::$tableStateMemo[$table];
        } catch (\Throwable $e) {
            log_exception($e);
            return null;
        }
    }

    /**
     * Declara en el registro de eventos los tipos de emitir y revocar (y los de la política), si el módulo está encendido y no están ya.
     *
     * @return void
     */
    public static function registerLogMessages(): void
    {
        if (!LogsRoutes::enabled()) {
            return;
        }
        $messages = [
            self::LOG_ISSUED => 'MCP: %username% emitió la clave de API externa «%label%» (n.º %id%) para %owner%.',
            self::LOG_REVOKED => 'MCP: %username% revocó la clave de API externa «%label%» (n.º %id%) de %owner%.',
            self::LOG_REVOKED_BY_SESSIONS => 'MCP: la clave de API externa «%label%» (n.º %id%) de %owner% quedó revocada al cerrarse sus sesiones (%reason%); lo hizo %username%.',
        ];
        foreach ($messages as $code => $text) {
            if (!array_key_exists($code, LogsMapper::messages())) {
                LogsMapper::registerMessage($code, $text);
            }
        }
        McpApiKeysPolicy::registerLogMessages();
    }

    /**
     * Suma uno a la fila de minuto y a la de día de la clave, solo si las dos existen y están por debajo de su tope.
     *
     * @param \PDO $database
     * @param int $id
     * @param string $minuteStart
     * @param string $dayStart
     * @return bool false: falta una fila o una ya está en su tope, y no se sumó nada
     */
    private static function incrementUsage(\PDO $database, int $id, string $minuteStart, string $dayStart): bool
    {
        $table = self::USAGE_TABLE;
        //Las dos filas en una sentencia: InnoDB las bloquea al leerlas, así que la condición y la suma no se separan.
        $statement = $database->prepare("UPDATE `{$table}` AS m JOIN `{$table}` AS d ON d.keyId = m.keyId AND d.period = ? AND d.periodStart = ?"
            . ' SET m.calls = m.calls + 1, d.calls = d.calls + 1'
            . ' WHERE m.keyId = ? AND m.period = ? AND m.periodStart = ? AND m.calls < ? AND d.calls < ?');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo sumado lo dice rowCount().
        $statement->execute([McpApiKeyUsageMapper::PERIOD_DAY, $dayStart, $id, McpApiKeyUsageMapper::PERIOD_MINUTE, $minuteStart, self::MAX_CALLS_PER_MINUTE, self::MAX_CALLS_PER_DAY]);
        return $statement->rowCount() > 0;
    }

    /**
     * Cuántas de las dos filas de la franja (minuto y día) existen ya: 0, 1 o 2.
     *
     * @param \PDO $database
     * @param int $id
     * @param string $minuteStart
     * @param string $dayStart
     * @return int
     */
    private static function usageRows(\PDO $database, int $id, string $minuteStart, string $dayStart): int
    {
        $statement = $database->prepare('SELECT COUNT(*) FROM `' . self::USAGE_TABLE . '` WHERE keyId = ? AND ((period = ? AND periodStart = ?) OR (period = ? AND periodStart = ?))');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo que cuenta es el fetchColumn().
        $statement->execute([$id, McpApiKeyUsageMapper::PERIOD_MINUTE, $minuteStart, McpApiKeyUsageMapper::PERIOD_DAY, $dayStart]);
        return (int) $statement->fetchColumn();
    }

    /**
     * El tope que se pasó, tras un incrementUsage() que no sumó con las dos filas creadas. Con los dos, el de día, que
     * tarda más en renovarse.
     *
     * @param \PDO $database
     * @param int $id
     * @param string $dayStart
     * @param int $now
     * @return array{period:string, limit:int, retryAfter:int}
     */
    private static function exceededQuota(\PDO $database, int $id, string $dayStart, int $now): array
    {
        $statement = $database->prepare('SELECT calls FROM `' . self::USAGE_TABLE . '` WHERE keyId = ? AND period = ? AND periodStart = ?');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo que cuenta es el fetchColumn().
        $statement->execute([$id, McpApiKeyUsageMapper::PERIOD_DAY, $dayStart]);
        if ((int) $statement->fetchColumn() >= self::MAX_CALLS_PER_DAY) {
            $nextDay = mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now) + 1, (int) date('Y', $now));
            return ['period' => McpApiKeyUsageMapper::PERIOD_DAY, 'limit' => self::MAX_CALLS_PER_DAY, 'retryAfter' => max(1, $nextDay - $now)];
        }
        return ['period' => McpApiKeyUsageMapper::PERIOD_MINUTE, 'limit' => self::MAX_CALLS_PER_MINUTE, 'retryAfter' => 60 - $now % 60];
    }

    /**
     * @param int|null $owner null: las de todos
     * @param string $reason
     * @return int
     */
    private static function revokeLive(?int $owner, string $reason): int
    {
        //Sin mirar si el módulo está encendido: si no, al volver a encenderlo resucitan claves que debían morir.
        if (self::tableState(self::TABLE) === false) {
            return 0;
        }
        $rows = null;
        try {
            $database = self::database();
            $now = date('Y-m-d H:i:s');
            $where = 'revokedAt IS NULL AND (expiresAt IS NULL OR expiresAt > ?)' . ($owner !== null ? ' AND owner = ?' : '');
            $values = $owner !== null ? [$now, $owner] : [$now];
            /** @var \PDOStatement $select */
            $select = $database->prepare('SELECT id, owner, label FROM `' . self::TABLE . "` WHERE {$where}");
            $select->execute($values);
            $rows = $select->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) {
                return 0;
            }
            $actor = getLoggedFrameworkUser();
            $actorID = $actor !== null ? (int) $actor->id : null;
            $actorName = $actorID !== null ? (self::username($database, $actorID) ?? (string) $actorID) : __(McpLang::LANG_GROUP, 'el sistema');
            $revoked = 0;
            foreach ($rows as $row) {
                //Fila a fila y con la misma condición: una revocada entre la lectura y aquí no se cuenta ni se anota dos veces.
                /** @var \PDOStatement $update */
                $update = $database->prepare('UPDATE `' . self::TABLE . '` SET revokedAt = ?, revokedBy = ? WHERE id = ? AND revokedAt IS NULL');
                $update->execute([$now, $actorID, (int) $row['id']]);
                if ($update->rowCount() < 1) {
                    continue;
                }
                $revoked++;
                //RETORNO-IGNORADO: cuántos se borraron no cambia nada; un fallo ya va al registro y la subida mira la clave en vivo.
                McpUploadTickets::discardLiveForKey((int) $row['id']);
                $ownerName = self::username($database, (int) $row['owner']) ?? (string) $row['owner'];
                self::log(self::LOG_REVOKED_BY_SESSIONS, (int) $row['id'], (string) $row['label'], $ownerName, $actorName, mb_substr($reason, 0, 40));
            }
            return $revoked;
        } catch (\Throwable $e) {
            $whose = $owner !== null ? (self::safeUsername($owner) ?? (string) $owner) : 'todos los usuarios';
            $ids = is_array($rows) && $rows !== [] ? ' (claves: ' . implode(', ', array_map(fn(array $row): string => (string) $row['id'], $rows)) . ')' : '';
            log_exception(new \RuntimeException("No se pudieron revocar las claves de API del MCP de {$whose} (motivo " . mb_substr($reason, 0, 40) . "){$ids}; siguen vivas: revócalas a mano.", 0, $e));
            return 0;
        }
    }

    /**
     * Si crear una clave pide una sesión abierta que no hay: fuera de la terminal, sin usuario o sin fila de sesión (DE24,
     * DE26). En la terminal, nunca.
     *
     * @param mixed $session Lo de getLoggedFrameworkUser()
     * @param string|null $sessionHash Lo de UserSessions::currentHash()
     * @param string $sapi PHP_SAPI
     * @return bool
     */
    private static function needsSession(mixed $session, ?string $sessionHash, string $sapi): bool
    {
        return ($session === null || $sessionHash === null) && $sapi !== 'cli';
    }

    /**
     * Qué falla en la sesión de esta petición para crear una clave del dueño: que no exista, que no sea suya o que no esté
     * abierta (DE19, DE26); null si vale.
     *
     * @param int $owner
     * @return string|null
     */
    private static function sessionProblem(int $owner): ?string
    {
        $row = UserSessions::current();
        if ($row === null) {
            return 'sin fila';
        }
        if ((int) ($row['userID'] ?? 0) !== $owner) {
            return 'de otro usuario';
        }
        return UserSessions::isOpen($row) ? null : 'cerrada';
    }

    /**
     * El usuario del dueño para un mensaje de error; null si tampoco se puede leer.
     *
     * @param int $owner
     * @return string|null
     */
    private static function safeUsername(int $owner): ?string
    {
        try {
            return self::username(self::database(), $owner);
        } catch (\Throwable $e) {
            //Solo adorna el mensaje de un fallo que ya se está anotando.
            return null;
        }
    }

    /**
     * Las herramientas de la clave, con el criterio de grantableTools(); cada rechazo, con su motivo.
     *
     * @param array<mixed> $tools
     * @param int $ownerType
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private static function validTools(array $tools, int $ownerType): array
    {
        $grantable = array_map(fn(McpTool $tool): string => $tool->key(), self::grantableTools($ownerType));
        $valid = [];
        foreach ($tools as $key) {
            if (is_string($key) && in_array($key, $grantable, true)) {
                $valid[$key] = $key;
                continue;
            }
            /** @var McpTool|null $tool */
            $tool = is_string($key) ? McpToolRegistry::get($key) : null;
            $name = is_scalar($key) ? mb_substr((string) $key, 0, 64) : gettype($key);
            if ($tool === null || !self::isKeyTool($tool)) {
                throw new \InvalidArgumentException(strReplaceTemplate(__(McpLang::LANG_GROUP, 'La herramienta «%tool%» no existe o no es para programas externos.'), ['%tool%' => $name]));
            }
            if (!self::ownerCanUse($tool, $ownerType)) {
                throw new \InvalidArgumentException(strReplaceTemplate(__(McpLang::LANG_GROUP, 'El dueño de la clave no tiene permiso para la herramienta «%tool%».'), ['%tool%' => $name]));
            }
            throw new \InvalidArgumentException(strReplaceTemplate(__(McpLang::LANG_GROUP, 'La política de claves no permite la herramienta «%tool%» a tu tipo de usuario.'), ['%tool%' => $name]));
        }
        if ($valid === []) {
            $offered = array_map(fn(McpTool $tool): string => "{$tool->title()} ({$tool->key()})", self::grantableTools($ownerType));
            if ($offered === []) {
                throw new \InvalidArgumentException(__(McpLang::LANG_GROUP, 'La clave tiene que permitir al menos una herramienta. Hoy tu tipo de usuario no puede dar ninguna a una clave.'));
            }
            throw new \InvalidArgumentException(strReplaceTemplate(__(McpLang::LANG_GROUP, 'La clave tiene que permitir al menos una herramienta. Las que tu tipo de usuario puede dar: %tools%.'), ['%tools%' => implode(', ', $offered)]));
        }
        return array_values($valid);
    }

    /**
     * @param McpTool $tool
     * @return bool
     */
    private static function isKeyTool(McpTool $tool): bool
    {
        return $tool->servesAudience(McpTool::AUDIENCE_EXTERNAL) && (!$tool->writes() || $tool->isRouteDoor()) && $tool->routeDoorProblem() === null;
    }

    /**
     * Las filas con PUBLIC_COLUMNS y su dueño, la más nueva primero: tools decodificada, status (STATUS_*), y
     * ownerUsername, ownerType y ownerOrganization (null si el dueño ya no existe).
     *
     * @param string $where Sobre el alias k; solo texto escrito en esta clase
     * @param list<mixed> $values
     * @return list<array<string,mixed>>
     */
    private static function publicRows(string $where, array $values): array
    {
        $columns = implode(', ', array_map(fn(string $column): string => "k.`{$column}`", self::PUBLIC_COLUMNS));
        $statement = self::database()->prepare("SELECT {$columns}, u.username AS ownerUsername, u.type AS ownerType, u.organization AS ownerOrganization FROM `" . self::TABLE . '` k LEFT JOIN `' . UsersModel::TABLE . "` u ON u.id = k.owner WHERE {$where} ORDER BY k.id DESC");
        $statement->execute($values);
        $now = time();
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $tools = json_decode((string) $row['tools'], true);
            $row['id'] = (int) $row['id'];
            $row['owner'] = (int) $row['owner'];
            $row['tools'] = is_array($tools) ? array_values(array_filter($tools, 'is_string')) : [];
            $row['ownerType'] = is_numeric($row['ownerType']) ? (int) $row['ownerType'] : null;
            $row['ownerOrganization'] = is_numeric($row['ownerOrganization']) ? (int) $row['ownerOrganization'] : null;
            $row['status'] = self::status($row, $now);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * @param string|null $presented
     * @return array{selector:string, verifier:string}|null
     */
    private static function parse(?string $presented): ?array
    {
        if ($presented === null || preg_match(self::KEY_PATTERN, $presented, $matches) !== 1) {
            return null;
        }
        return ['selector' => $matches[1], 'verifier' => $matches[2]];
    }

    /**
     * @param \PDO $database
     * @param string $column id o selector
     * @param int|string $value
     * @return array<string,mixed>|null
     */
    private static function rowBy(\PDO $database, string $column, $value): ?array
    {
        $column = $column === 'id' ? 'id' : 'selector';
        $statement = $database->prepare('SELECT * FROM `' . self::TABLE . "` WHERE `{$column}` = ? LIMIT 1");
        $statement->execute([$value]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param \PDO $database
     * @param int $userID
     * @return string|null null si no existe
     */
    private static function username(\PDO $database, int $userID): ?string
    {
        $statement = $database->prepare('SELECT username FROM `' . UsersModel::TABLE . '` WHERE id = ? LIMIT 1');
        $statement->execute([$userID]);
        $username = $statement->fetchColumn();
        return $username !== false ? (string) $username : null;
    }

    /**
     * @return int
     */
    private static function actorID(): int
    {
        $user = getLoggedFrameworkUser();
        return $user !== null ? (int) $user->id : UsersModel::SYSTEM_USER_ID;
    }

    /**
     * Nunca el secreto: id, etiqueta, dueño y quién.
     *
     * @param string $type
     * @param int $id
     * @param string $label
     * @param string $owner
     * @param string $actor
     * @param string|null $reason Solo en LOG_REVOKED_BY_SESSIONS
     * @return void
     */
    private static function log(string $type, int $id, string $label, string $owner, string $actor, ?string $reason = null): void
    {
        try {
            self::registerLogMessages();
            if (LogsRoutes::enabled()) {
                $variables = [
                    '%username%' => $actor,
                    '%label%' => $label,
                    '%id%' => (string) $id,
                    '%owner%' => $owner,
                ];
                if ($reason !== null) {
                    $variables['%reason%'] = $reason;
                }
                LogsMapper::addLogSafe($type, $variables, 'id', (string) $id, self::TABLE);
            }
        } catch (\Throwable $e) {
            //Anotar no puede deshacer lo que ya se hizo.
            log_exception($e);
        }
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
     * @return \PDO
     * @throws \RuntimeException
     */
    private static function database(): \PDO
    {
        $database = (new BaseModel())->getDatabase();
        if (!$database instanceof \PDO) {
            throw new \RuntimeException('Sin conexión a la base: no se pueden gestionar las claves de API del MCP.');
        }
        return $database;
    }
}
