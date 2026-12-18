<?php

/**
 * McpUploadTicketMapper.php
 */

namespace PiecesPHP\Mcp\Mappers;

use PiecesPHP\Core\BaseEntityMapper;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * McpUploadTicketMapper - Un ticket de subida de la entrada externa del MCP (ADR 0102 §1): una puerta con archivos pedida
 * por una clave, con sus argumentos ya validados, que se ejecuta cuando llegan los archivos. De un solo uso y con caducidad.
 * Guarda el sha256 del secreto, nunca el secreto.
 *
 * Lo lee y lo escribe McpUploadTickets con sentencias preparadas: este mapper declara la tabla para `scheme-create`, no se
 * hidrata fila a fila.
 *
 * @property int|null $id
 * @property string $ticketId El identificador público: el que ve el programa y pregunta mcp_upload_status
 * @property string $tokenHash sha256 en hex del secreto
 * @property int $apiKey La clave que lo pidió
 * @property int $owner El dueño de la clave al pedirlo
 * @property string $tool La key de la herramienta
 * @property string $arguments JSON: los argumentos ya validados
 * @property string $createdAt
 * @property string $expiresAt
 * @property string|null $consumedAt null: no se ha gastado
 * @package     PiecesPHP\Mcp\Mappers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpUploadTicketMapper extends BaseEntityMapper
{

    const TABLE_PREFIX = 'pcsphp_';
    const TABLE_NAME = 'mcp_upload_tickets';
    const TABLE = self::TABLE_PREFIX . self::TABLE_NAME;

    /**
     * El archivo que un clon aplica para tener la tabla.
     */
    const UPDATE_FILE = 'databases/actualizaciones/2026-12-17-mcp-tickets-de-subida.sql';

    /**
     * @var string
     */
    protected $table = self::TABLE;

    /**
     * Los únicos de ticketId y tokenHash, el índice de los vivos por clave y los ON DELETE CASCADE de apiKey y owner no los
     * emite `scheme-create`: van a mano en el esquema y en el archivo de actualización.
     *
     * @var array<string,array<string,mixed>>
     */
    protected $fields = [
        'id' => [
            'type' => 'bigint',
            'primary_key' => true,
        ],
        'ticketId' => [
            'type' => 'varchar',
            'length' => 32,
        ],
        'tokenHash' => [
            'type' => 'varchar',
            'length' => 64,
        ],
        'apiKey' => [
            'type' => 'bigint',
            'reference_table' => McpApiKeyMapper::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
        ],
        'owner' => [
            'type' => 'bigint',
            'reference_table' => UsersModel::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
        ],
        'tool' => [
            'type' => 'varchar',
            'length' => 64,
        ],
        'arguments' => [
            'type' => 'json',
        ],
        'createdAt' => [
            'type' => 'datetime',
        ],
        'expiresAt' => [
            'type' => 'datetime',
        ],
        'consumedAt' => [
            'type' => 'datetime',
            'null' => true,
        ],
    ];
}
