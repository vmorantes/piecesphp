<?php

/**
 * UserTypeArchiveMapper.php
 */

namespace PiecesPHP\UserSystem\ORM;

use PiecesPHP\Core\BaseEntityMapper;
use PiecesPHP\Core\Config;

/**
 * UserTypeArchiveMapper - Lo que un usuario tenía al cambiar de tipo (H184, 3a): una fila por cambio, con el tipo de
 * origen y el de destino, quién lo hizo y lo archivado en `payload`. Nada lo restaura solo: `restoredAt` lo marca quien lo haga.
 *
 * Lo escribe UserTypeChange con sentencias preparadas dentro de su transacción: este mapper declara la tabla para
 * `scheme-create` y la lee.
 *
 * @property int|null $id
 * @property int $user
 * @property int $fromType
 * @property int $toType
 * @property string $archivedAt
 * @property int|null $archivedBy null: quien lo cambió ya no existe
 * @property string $payload JSON: {"meta": el meta del usuario, "organization": la que tenía}
 * @property string|null $restoredAt
 * @package     PiecesPHP\UserSystem\ORM
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class UserTypeArchiveMapper extends BaseEntityMapper
{

    const TABLE = 'user_type_archive';

    /**
     * El archivo que un clon aplica para tener la tabla.
     */
    const UPDATE_FILE = 'databases/actualizaciones/2026-12-14-archivo-de-cambios-de-tipo.sql';

    /**
     * @var string
     */
    protected $table = self::TABLE;

    /**
     * Lo que ya contestó la base, por nombre de tabla: tableState() se pregunta en cada pantalla y en cada aviso.
     *
     * @var array<string,bool>
     */
    private static array $tableStateMemo = [];

    /**
     * Solo las pruebas lo ponen (swapTableForTesting): el nombre por el que pregunta tableState(); null es TABLE.
     *
     * @var string|null
     */
    private static ?string $tableForTesting = null;
    /**
     * El índice de user, el ON DELETE CASCADE de user y el ON DELETE SET NULL de archivedBy no los emite `scheme-create`:
     * van a mano en el esquema y en el archivo de actualización.
     *
     * @var array<string,array<string,mixed>>
     */
    protected $fields = [
        'id' => [
            'type' => 'bigint',
            'primary_key' => true,
        ],
        'user' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
        ],
        'fromType' => [
            'type' => 'int',
        ],
        'toType' => [
            'type' => 'int',
        ],
        'archivedAt' => [
            'type' => 'datetime',
        ],
        'archivedBy' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'null' => true,
        ],
        'payload' => [
            'type' => 'json',
        ],
        'restoredAt' => [
            'type' => 'datetime',
            'null' => true,
        ],
    ];

    /**
     * Si la tabla existe en la base actual: true, false si la base dice que no, null si no se pudo saber (el error va al
     * registro; sin conexión no hay error que anotar). Por `information_schema`, como McpApiKeys::tableState(): `SHOW
     * TABLES LIKE` toma el `_` por comodín.
     *
     * @return bool|null
     */
    public static function tableState(): ?bool
    {
        $table = self::$tableForTesting ?? self::TABLE;
        if (array_key_exists($table, self::$tableStateMemo)) {
            return self::$tableStateMemo[$table];
        }
        try {
            $pdo = UsersModel::model()::getDb(Config::app_db('default')['db']);
            if ($pdo === null) {
                return null;
            }
            $statement = $pdo->prepare('SELECT COUNT(*) FROM `information_schema`.`tables` WHERE `table_schema` = DATABASE() AND `table_name` = ?');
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
     * Cambia el nombre por el que pregunta tableState() (null: TABLE) y devuelve el anterior. Solo eso: archive() y
     * forUser() siguen en la tabla real, así que la suite simula que falta sin tocarla.
     *
     * @internal Solo para las suites.
     * @param string|null $table
     * @return string|null
     */
    public static function swapTableForTesting(?string $table): ?string
    {
        $previous = self::$tableForTesting;
        self::$tableForTesting = $table;
        return $previous;
    }

    /**
     * Archiva lo de un usuario en la conexión dada: la de la transacción del cambio de tipo, para que un fallo después la deshaga.
     *
     * @param \PDO $pdo
     * @param int $userID
     * @param int $fromType
     * @param int $toType
     * @param int|null $archivedBy
     * @param array<string,mixed> $payload
     * @return int El id de la fila
     */
    public static function archive(\PDO $pdo, int $userID, int $fromType, int $toType, ?int $archivedBy, array $payload): int
    {
        $statement = $pdo->prepare('INSERT INTO `' . self::TABLE . '` (`user`, `fromType`, `toType`, `archivedAt`, `archivedBy`, `payload`) VALUES (?, ?, ?, ?, ?, ?)');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o inserta o lanza.
        $statement->execute([$userID, $fromType, $toType, date('Y-m-d H:i:s'), $archivedBy, json_encode((object) $payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Lo archivado de un usuario, del más reciente al más viejo, con `payload` ya decodificado: lo que se recupera.
     *
     * @param int $userID
     * @return array<int,array{id:int,user:int,fromType:int,toType:int,archivedAt:string,archivedBy:int|null,payload:array<string,mixed>,restoredAt:string|null}>
     */
    public static function forUser(int $userID): array
    {
        $pdo = UsersModel::model()::getDb(Config::app_db('default')['db']);
        if ($pdo === null) {
            return [];
        }
        $statement = $pdo->prepare('SELECT `id`, `user`, `fromType`, `toType`, `archivedAt`, `archivedBy`, `payload`, `restoredAt` FROM `' . self::TABLE . '` WHERE `user` = ? ORDER BY `id` DESC');
        //RETORNO-IGNORADO: PDO va en ERRMODE_EXCEPTION: o lee o lanza.
        $statement->execute([$userID]);
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $payload = json_decode((string) $row['payload'], true);
            $rows[] = [
                'id' => (int) $row['id'],
                'user' => (int) $row['user'],
                'fromType' => (int) $row['fromType'],
                'toType' => (int) $row['toType'],
                'archivedAt' => (string) $row['archivedAt'],
                'archivedBy' => $row['archivedBy'] !== null ? (int) $row['archivedBy'] : null,
                'payload' => is_array($payload) ? $payload : [],
                'restoredAt' => $row['restoredAt'] !== null ? (string) $row['restoredAt'] : null,
            ];
        }
        return $rows;
    }
}
