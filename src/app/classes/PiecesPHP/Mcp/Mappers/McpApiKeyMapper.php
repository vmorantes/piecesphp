<?php

/**
 * McpApiKeyMapper.php
 */

namespace PiecesPHP\Mcp\Mappers;

use PiecesPHP\Core\BaseEntityMapper;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * McpApiKeyMapper - Una clave de API con la que un programa externo consulta el MCP (ADR 0097, entrada externa): con dueño,
 * la lista de herramientas que permite, caducidad y revocación. Guarda el sha256 del verificador, nunca la clave.
 *
 * Lo lee y lo escribe McpApiKeys con sentencias preparadas: este mapper declara la tabla para `scheme-create`, no se
 * hidrata fila a fila.
 *
 * @property int|null $id
 * @property int $owner
 * @property string $label
 * @property string $selector La parte pública de la clave: por ella se busca la fila
 * @property string $verifierHash sha256 en hex del verificador
 * @property string $tools JSON: la lista de claves de herramienta permitidas
 * @property string $createdAt
 * @property int|null $createdBy null: quien la emitió ya no existe
 * @property string|null $expiresAt null: sin caducidad
 * @property string|null $revokedAt
 * @property int|null $revokedBy
 * @property string|null $lastUsedAt
 * @property string|null $lastUsedIp
 * @property string|null $meta JSON
 * @package     PiecesPHP\Mcp\Mappers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpApiKeyMapper extends BaseEntityMapper
{

    const TABLE_PREFIX = 'pcsphp_';
    const TABLE_NAME = 'mcp_api_keys';
    const TABLE = self::TABLE_PREFIX . self::TABLE_NAME;

    /**
     * El archivo que un clon aplica para tener la tabla.
     */
    const UPDATE_FILE = 'databases/actualizaciones/2026-12-09-claves-mcp.sql';

    /**
     * @var string
     */
    protected $table = self::TABLE;

    /**
     * El único de selector, el índice de owner, el ON DELETE CASCADE de owner y el ON DELETE SET NULL de createdBy y
     * revokedBy no los emite `scheme-create`: van a mano en el esquema y en los archivos de actualización.
     *
     * @var array<string,array<string,mixed>>
     */
    protected $fields = [
        'id' => [
            'type' => 'bigint',
            'primary_key' => true,
        ],
        'owner' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
        ],
        'label' => [
            'type' => 'varchar',
            'length' => 100,
        ],
        'selector' => [
            'type' => 'varchar',
            'length' => 16,
        ],
        'verifierHash' => [
            'type' => 'varchar',
            'length' => 64,
        ],
        'tools' => [
            'type' => 'json',
        ],
        'createdAt' => [
            'type' => 'datetime',
        ],
        'createdBy' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'null' => true,
        ],
        'expiresAt' => [
            'type' => 'datetime',
            'null' => true,
        ],
        'revokedAt' => [
            'type' => 'datetime',
            'null' => true,
        ],
        'revokedBy' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
            'null' => true,
        ],
        'lastUsedAt' => [
            'type' => 'datetime',
            'null' => true,
        ],
        'lastUsedIp' => [
            'type' => 'varchar',
            'length' => 45,
            'null' => true,
        ],
        'meta' => [
            'type' => 'json',
            'null' => true,
        ],
    ];
}
