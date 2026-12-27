<?php

/**
 * DamagedMetaNotice.php
 */

namespace PiecesPHP\Core\Database\Meta;

/**
 * DamagedMetaNotice - El aviso del registro de errores de que hay filas cuya `meta` no se lee entera, con cuántas hay.
 *
 * El registro pide extraData() solo al crear la entrada, no en cada repetición: contar cuesta una consulta.
 *
 * @package     PiecesPHP\Core\Database\Meta
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class DamagedMetaNotice extends \ErrorException
{

    /**
     * @param string $table
     * @param string $condition Qué filas no se pueden leer, en SQL. Solo literales del código: va tal cual en el WHERE
     * @param \PDO|null $database
     * @param string $file El archivo del mapper: el registro agrupa por archivo y línea
     * @param int $line
     */
    public function __construct(private readonly string $table, private readonly string $condition, private readonly ?\PDO $database, string $file, int $line)
    {
        parent::__construct("Hay un registro de «{$table}» con datos adicionales que no se pueden leer enteros: se usa lo que se puede y, para el resto, lo de por omisión. Se corrige al volver a guardarlo.", 0, \E_USER_NOTICE, $file, $line);
    }

    /**
     * Cuántas de las que mira la condición (puede ser 0: un daño menor avisa y no cuenta), nunca cuáles. Si contar falla, null: el aviso y la lectura siguen.
     *
     * @return array{unreadableRows:int|null}
     */
    public function extraData(): array
    {
        try {
            $statement = $this->database?->query("SELECT COUNT(*) FROM `{$this->table}` WHERE {$this->condition}");
            return ['unreadableRows' => $statement instanceof \PDOStatement ? (int) $statement->fetchColumn() : null];
        } catch (\Throwable) {
            return ['unreadableRows' => null];
        }
    }
}
