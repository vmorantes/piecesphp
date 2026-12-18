<?php

/**
 * McpUploadTickets.php
 */

namespace PiecesPHP\Mcp;

use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Mcp\McpRouteDispatcher;
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpUploadTicketIssuer;
use PiecesPHP\Mcp\Controllers\McpExternalController;
use PiecesPHP\Mcp\Mappers\McpUploadTicketMapper;
use PiecesPHP\UserSystem\UserDataPackage;

/**
 * McpUploadTickets - Los tickets de subida de la entrada externa del MCP (ADR 0102 §1 y §2): los emite cuando una clave
 * pide una puerta con archivos, los busca por su secreto y los gasta una sola vez al llegar los archivos (POST mcp/upload).
 *
 * El secreto (SECRET_BYTES aleatorios, en base64url) solo sale una vez, en el fragmento de uploadPage, y del secreto solo
 * se guarda su sha256. Como mucho MAX_LIVE_PER_KEY vivos por clave. Caduca a los ticketTtlMinutes de la política, nunca
 * después que su clave; no nace de una clave revocada o caducada, y revocarla borra sus tickets vivos (discardLiveForKey()).
 *
 * @package     PiecesPHP\Mcp
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class McpUploadTickets implements McpUploadTicketIssuer
{
    const TABLE = McpUploadTicketMapper::TABLE;

    const MAX_LIVE_PER_KEY = 10;
    const SECRET_BYTES = 32;
    const TICKET_ID_BYTES = 12;

    /**
     * El secreto: 32 bytes en base64url sin relleno, 43 caracteres.
     */
    const SECRET_PATTERN = '/^[A-Za-z0-9_-]{43}$/D';

    const TICKET_ID_PATTERN = '/^[A-Za-z0-9_-]{16}$/D';

    const STATUS_AWAITING = 'awaiting_files';
    const STATUS_COMPLETED = 'completed';
    const STATUS_EXPIRED = 'expired';

    /**
     * Una de cada tantas emisiones poda los tickets gastados o caducados de hace más de PRUNE_AFTER_SECONDS.
     */
    const PRUNE_ONE_IN = 50;
    const PRUNE_AFTER_SECONDS = 86400;

    /**
     * Si la tabla existe: sin ella, la entrada no recibe emisor y las puertas con archivos no se ven.
     *
     * @return bool
     */
    public static function available(): bool
    {
        return McpApiKeys::tableState(self::TABLE) === true;
    }

    /**
     * @inheritDoc
     * @throws \LogicException si se llama dentro de una transacción
     */
    public function issue(int $keyId, UserDataPackage $owner, McpTool $tool, array $arguments): array|string
    {
        if (!self::available()) {
            return __(McpLang::LANG_GROUP, 'Las subidas de archivos no están instaladas en esta plataforma: la acción no se puede hacer desde fuera.');
        }
        $database = self::database();
        $secret = self::base64url(random_bytes(self::SECRET_BYTES));
        $ticketId = self::base64url(random_bytes(self::TICKET_ID_BYTES));
        $table = self::TABLE;
        //Las emisiones de una clave, en fila por el bloqueo de su fila: un INSERT … SELECT sobre la misma tabla se
        //interbloqueaba en MariaDB con emisiones simultáneas (error 1467, JTX L4).
        if ($database->inTransaction()) {
            throw new \LogicException('McpUploadTickets::issue() no se llama dentro de una transacción: con REPEATABLE READ la cuenta de vivos usaría una foto vieja y pasaría el tope.');
        }
        $denied = __(McpLang::LANG_GROUP, 'No se pudo hacer: no tienes permiso para esta acción o ahora no está disponible.');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o abre la transacción o lanza.
        $database->beginTransaction();
        try {
            $now = time();
            //Lectura con bloqueo: ve la revocación ya confirmada, y una revocación posterior espera a este commit y borra el ticket.
            $key = self::lockKey($database, $keyId);
            if ($key === null || McpApiKeys::status($key, $now) !== McpApiKeys::STATUS_LIVE) {
                //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o deshace o lanza.
                $database->rollBack();
                return $denied;
            }
            $expires = $now + McpApiKeysPolicy::ticketTtlMinutes() * 60;
            //Nunca después que su clave: una clave caducada no completa nada.
            $keyExpires = $key['expiresAt'] !== null ? strtotime((string) $key['expiresAt']) : false;
            if ($keyExpires !== false) {
                $expires = min($expires, $keyExpires);
            }
            if ($expires <= $now) {
                //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o deshace o lanza.
                $database->rollBack();
                return $denied;
            }
            $nowText = date('Y-m-d H:i:s', $now);
            //Lectura consistente sin bloqueos (un bloqueo aquí se cruzaría con el de spend()): su foto se toma ya con la fila
            //de la clave en la mano, así que ve los tickets de las emisiones anteriores ya confirmadas.
            $count = $database->prepare("SELECT COUNT(*) FROM `{$table}` WHERE apiKey = ? AND consumedAt IS NULL AND expiresAt > ?");
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo que cuenta es el fetchColumn().
            $count->execute([$keyId, $nowText]);
            if ((int) $count->fetchColumn() >= self::MAX_LIVE_PER_KEY) {
                //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o deshace o lanza.
                $database->rollBack();
                return strReplaceTemplate(__(McpLang::LANG_GROUP, 'Esta clave ya tiene %max% subidas pendientes: completa o deja caducar alguna antes de pedir otra.'), ['%max%' => (string) self::MAX_LIVE_PER_KEY]);
            }
            $statement = $database->prepare("INSERT INTO `{$table}` (ticketId, tokenHash, apiKey, owner, tool, arguments, createdAt, expiresAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o inserta o lanza.
            $statement->execute([
                $ticketId,
                hash('sha256', $secret),
                $keyId,
                (int) $owner->id,
                $tool->key(),
                json_encode($arguments, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
                $nowText,
                date('Y-m-d H:i:s', $expires),
            ]);
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o confirma o lanza.
            $database->commit();
        } catch (\Throwable $e) {
            try {
                if ($database->inTransaction()) {
                    //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o deshace o lanza.
                    $database->rollBack();
                }
            } catch (\Throwable $rollBackError) {
                //Lo que sube es el fallo original; el del rollBack() queda en el registro.
                log_exception($rollBackError);
            }
            throw $e;
        }
        if (random_int(1, self::PRUNE_ONE_IN) === 1) {
            try {
                self::prune($now);
            } catch (\Throwable $e) {
                //Podar no puede negar un ticket que ya se emitió.
                log_exception($e);
            }
        }
        return [
            'ticketId' => $ticketId,
            'uploadUrl' => self::uploadUrl(),
            'uploadPage' => self::uploadUrl() . '#' . $secret,
            'fields' => self::pageFields($tool),
            'expiresAt' => date('c', $expires),
        ];
    }

    /**
     * @inheritDoc
     */
    public function status(int $keyId, string $ticketId): ?array
    {
        if (preg_match(self::TICKET_ID_PATTERN, $ticketId) !== 1 || !self::available()) {
            return null;
        }
        $statement = self::database()->prepare('SELECT ticketId, tool, createdAt, expiresAt, consumedAt FROM `' . self::TABLE . '` WHERE ticketId = ? AND apiKey = ? LIMIT 1');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo que cuenta es el fetch().
        $statement->execute([$ticketId, $keyId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $status = self::statusOf($row);
        return [
            'ticketId' => (string) $row['ticketId'],
            'tool' => (string) $row['tool'],
            'status' => $status,
            'createdAt' => self::isoDate($row['createdAt']),
            'expiresAt' => self::isoDate($row['expiresAt']),
            'consumedAt' => $row['consumedAt'] !== null ? self::isoDate($row['consumedAt']) : null,
            'message' => match ($status) {
                self::STATUS_AWAITING => __(McpLang::LANG_GROUP, 'Espera los archivos.'),
                self::STATUS_COMPLETED => __(McpLang::LANG_GROUP, 'Ya se usó: la acción se ejecutó con los archivos que llegaron (su resultado lo dio la respuesta de la subida).'),
                default => __(McpLang::LANG_GROUP, 'Caducó sin que llegaran los archivos: pide la acción otra vez.'),
            },
        ];
    }

    /**
     * La fila del ticket de ese secreto, con su estado (STATUS_*); null si el secreto no tiene la forma o no casa con
     * ninguno. Se busca por el resumen y se compara con hash_equals().
     *
     * @param string $secret
     * @return array{id:int,ticketId:string,apiKey:int,owner:int,tool:string,arguments:array<mixed>,expiresAt:string,status:string}|null
     */
    public static function findBySecret(string $secret): ?array
    {
        if (preg_match(self::SECRET_PATTERN, $secret) !== 1 || !self::available()) {
            return null;
        }
        $hash = hash('sha256', $secret);
        $statement = self::database()->prepare('SELECT id, ticketId, tokenHash, apiKey, owner, tool, arguments, expiresAt, consumedAt FROM `' . self::TABLE . '` WHERE tokenHash = ? LIMIT 1');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo que cuenta es el fetch().
        $statement->execute([$hash]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row) || !hash_equals((string) $row['tokenHash'], $hash)) {
            return null;
        }
        $arguments = json_decode((string) $row['arguments'], true);
        return [
            'id' => (int) $row['id'],
            'ticketId' => (string) $row['ticketId'],
            'apiKey' => (int) $row['apiKey'],
            'owner' => (int) $row['owner'],
            'tool' => (string) $row['tool'],
            'arguments' => is_array($arguments) ? $arguments : [],
            'expiresAt' => (string) $row['expiresAt'],
            'status' => self::statusOf($row),
        ];
    }

    /**
     * Gasta el ticket: una sola sentencia que solo cambia una fila viva, y solo si su clave sigue viva en ese instante
     * (sin revocar ni caducar, la condición de McpApiKeys::status()) y es del mismo dueño. true si lo gastó esta llamada.
     *
     * @param int $id
     * @return bool
     */
    public static function spend(int $id): bool
    {
        $now = date('Y-m-d H:i:s');
        $table = self::TABLE;
        $keys = McpApiKeys::TABLE;
        //En la misma sentencia: una revocación entre la comprobación en vivo y el gasto no deja completar la acción.
        $statement = self::database()->prepare("UPDATE `{$table}` AS t JOIN `{$keys}` AS k ON k.id = t.apiKey AND k.owner = t.owner SET t.consumedAt = ?"
            . ' WHERE t.id = ? AND t.consumedAt IS NULL AND t.expiresAt > ? AND k.revokedAt IS NULL AND (k.expiresAt IS NULL OR k.expiresAt > ?)');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo gastado lo dice rowCount().
        $statement->execute([$now, $id, $now, $now]);
        return $statement->rowCount() === 1;
    }

    /**
     * Quema el ticket vivo de ese secreto: lo da por caducado sin ejecutar nada (después responde 410 TICKET_EXPIRED).
     * Para el secreto que llegó donde no debía (en la dirección, que guardan los registros). true si había uno vivo.
     *
     * @param string $secret
     * @return bool
     */
    public static function burnBySecret(string $secret): bool
    {
        if (preg_match(self::SECRET_PATTERN, $secret) !== 1 || !self::available()) {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        $statement = self::database()->prepare('UPDATE `' . self::TABLE . '` SET consumedAt = ?, expiresAt = ? WHERE tokenHash = ? AND consumedAt IS NULL AND expiresAt > ?');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo quemado lo dice rowCount().
        $statement->execute([$now, $now, hash('sha256', $secret), $now]);
        return $statement->rowCount() > 0;
    }

    /**
     * Borra los tickets sin gastar de una clave: al revocarla. Sin la tabla no hace nada. No lanza: un fallo va al
     * registro de errores (la revocación ya está hecha, y la subida vuelve a mirar la clave en vivo).
     *
     * @param int $keyId
     * @return int Cuántos borró
     */
    public static function discardLiveForKey(int $keyId): int
    {
        try {
            if (McpApiKeys::tableState(self::TABLE) !== true) {
                return 0;
            }
            $statement = self::database()->prepare('DELETE FROM `' . self::TABLE . '` WHERE apiKey = ? AND consumedAt IS NULL');
            //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo borrado lo dice rowCount().
            $statement->execute([$keyId]);
            return $statement->rowCount();
        } catch (\Throwable $e) {
            log_exception(new \RuntimeException('No se pudieron borrar los tickets de subida MCP de la clave ' . $keyId . '; caducan solos y la subida vuelve a mirar la clave.', 0, $e));
            return 0;
        }
    }

    /**
     * Borra los tickets gastados o caducados de hace más de PRUNE_AFTER_SECONDS. Devuelve cuántos.
     *
     * @param int|null $now
     * @return int
     */
    public static function prune(?int $now = null): int
    {
        $limit = date('Y-m-d H:i:s', ($now ?? time()) - self::PRUNE_AFTER_SECONDS);
        $statement = self::database()->prepare('DELETE FROM `' . self::TABLE . '` WHERE (consumedAt IS NOT NULL AND consumedAt < ?) OR expiresAt < ?');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo borrado lo dice rowCount().
        $statement->execute([$limit, $limit]);
        return $statement->rowCount();
    }

    /**
     * Los campos de archivo de una puerta como los pinta la página de subida: con el tope de cada uno ya recortado al de
     * la política (effectiveMaxBytes()).
     *
     * @param McpTool $tool
     * @return list<array{name:string,label:string,required:bool,accept:list<string>,maxBytes:int,maxText:string}>
     */
    public static function pageFields(McpTool $tool): array
    {
        $fields = [];
        foreach ($tool->fileFields() as $field) {
            $maxBytes = self::effectiveMaxBytes((int) $field['maxBytes']);
            $fields[] = [
                'name' => (string) $field['name'],
                'label' => (string) $field['label'],
                'required' => (bool) $field['required'],
                'accept' => array_values(array_map('strval', $field['accept'])),
                'maxBytes' => $maxBytes,
                'maxText' => McpRouteDispatcher::readableBytes($maxBytes),
            ];
        }
        return $fields;
    }

    /**
     * El tope de un campo con el de la política (maxUploadMegabytes, en base 1000 como FileValidator).
     *
     * @param int $fieldMaxBytes
     * @return int
     */
    public static function effectiveMaxBytes(int $fieldMaxBytes): int
    {
        return min($fieldMaxBytes, McpApiKeysPolicy::maxUploadMegabytes() * 1000 * 1000);
    }

    /**
     * La dirección absoluta del POST de la subida.
     *
     * @return string
     */
    public static function uploadUrl(): string
    {
        return (string) get_route(McpExternalController::ROUTE_NAME_UPLOAD, [], true);
    }

    /**
     * @param array<string,mixed> $row Con expiresAt y consumedAt
     * @return string
     */
    private static function statusOf(array $row): string
    {
        //Quemado (burnBySecret) deja consumedAt = expiresAt, que un gasto real nunca deja: no se ejecutó nada, caducó.
        if (($row['consumedAt'] ?? null) !== null) {
            return strtotime((string) $row['consumedAt']) < strtotime((string) ($row['expiresAt'] ?? '')) ? self::STATUS_COMPLETED : self::STATUS_EXPIRED;
        }
        $expires = strtotime((string) ($row['expiresAt'] ?? ''));
        return $expires !== false && $expires > time() ? self::STATUS_AWAITING : self::STATUS_EXPIRED;
    }

    /**
     * @param mixed $date
     * @return string
     */
    private static function isoDate(mixed $date): string
    {
        $time = is_string($date) ? strtotime($date) : false;
        return $time !== false ? date('c', $time) : '';
    }

    /**
     * La fila de la clave (revokedAt y expiresAt, lo que mira McpApiKeys::status()); null si no existe. Bloquea la fila
     * hasta el final de la transacción: es lo que pone en fila las emisiones de esa clave y las de su revocación.
     *
     * @param \PDO $database
     * @param int $keyId
     * @return array{revokedAt:mixed,expiresAt:mixed}|null
     */
    private static function lockKey(\PDO $database, int $keyId): ?array
    {
        $statement = $database->prepare('SELECT revokedAt, expiresAt FROM `' . McpApiKeys::TABLE . '` WHERE id = ? LIMIT 1 FOR UPDATE');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o hace su trabajo o lanza. Lo que cuenta es el fetch().
        $statement->execute([$keyId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? ['revokedAt' => $row['revokedAt'] ?? null, 'expiresAt' => $row['expiresAt'] ?? null] : null;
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
            throw new \RuntimeException('Sin conexión a la base: no se pueden gestionar los tickets de subida del MCP.');
        }
        return $database;
    }
}
