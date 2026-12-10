<?php

/**
 * McpApiKeyUsageMapper.php
 */

namespace PiecesPHP\Mcp\Mappers;

use PiecesPHP\Core\BaseEntityMapper;

/**
 * McpApiKeyUsageMapper - Las peticiones servidas por una clave de API del MCP en cada franja (ADR 0097, entrada externa):
 * una fila por (keyId, period, periodStart), con su cuenta. Con ella McpApiKeys aplica los topes por minuto y por día.
 *
 * Lo lee y lo escribe McpApiKeys con sentencias preparadas: este mapper declara la tabla para `scheme-create`, no se
 * hidrata fila a fila.
 *
 * @property int|null $id
 * @property int $keyId
 * @property string $period PERIOD_MINUTE o PERIOD_DAY
 * @property string $periodStart El inicio de la franja, en hora local
 * @property int $calls
 * @package     PiecesPHP\Mcp\Mappers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class McpApiKeyUsageMapper extends BaseEntityMapper
{

    const TABLE_PREFIX = 'pcsphp_';
    const TABLE_NAME = 'mcp_api_key_usage';
    const TABLE = self::TABLE_PREFIX . self::TABLE_NAME;

    const PERIOD_MINUTE = 'minute';
    const PERIOD_DAY = 'day';

    /**
     * El archivo que un clon aplica para tener la tabla.
     */
    const UPDATE_FILE = 'databases/actualizaciones/2026-12-09-uso-de-claves-mcp.sql';

    /**
     * @var string
     */
    protected $table = self::TABLE;

    /**
     * El único (keyId, period, periodStart), el índice de la poda y el ON DELETE CASCADE de keyId no los emite
     * `scheme-create`: van a mano en el esquema y en el archivo de actualización.
     *
     * @var array<string,array<string,mixed>>
     */
    protected $fields = [
        'id' => [
            'type' => 'bigint',
            'primary_key' => true,
        ],
        'keyId' => [
            'type' => 'bigint',
            'reference_table' => McpApiKeyMapper::TABLE,
            'reference_field' => 'id',
            'reference_primary_key' => 'id',
        ],
        'period' => [
            'type' => 'varchar',
            'length' => 8,
        ],
        'periodStart' => [
            'type' => 'datetime',
        ],
        'calls' => [
            'type' => 'int',
        ],
    ];
}
