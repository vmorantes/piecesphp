<?php

/**
 * CheckLimits.php
 */

namespace PiecesPHP\PublicSite;

/**
 * CheckLimits - La memoria y el tiempo que puede gastar la comprobación de un diseño que manda otra persona. Al pasarse, PHP
 * corta la orden: por eso se ponen antes de comprobar y se quitan antes de colocar, que a medias dejaría el sitio roto.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class CheckLimits
{

    /** Con menos, un vídeo grande no pasaría: la comprobación de rastro gasta el triple de cada archivo. */
    const MEMORY = '1024M';
    const SECONDS = 120;

    /** Lo que puede ocupar el proceso entero: el analizador de HTML reserva por su cuenta y memory_limit no lo ve. */
    const PROCESS_BYTES = 2684354560;

    private readonly string $memory;
    private readonly int $seconds;

    /**
     * El límite del proceso que había; null si no se cambió.
     *
     * @var array{int,int}|null
     */
    private $process = null;

    /**
     * Guarda los límites que hay y pone los de la comprobación, si los que hay son más altos.
     */
    public function __construct()
    {
        $this->memory = (string) ini_get('memory_limit');
        $this->seconds = (int) ini_get('max_execution_time');
        $limit = ini_parse_quantity($this->memory);
        if ($limit < 0 || $limit > ini_parse_quantity(self::MEMORY)) {
            ini_set('memory_limit', self::MEMORY); //RETORNO-IGNORADO: si no se deja cambiar, sigue el que había
        }
        if ($this->seconds === 0 || $this->seconds > self::SECONDS) {
            set_time_limit(self::SECONDS); //RETORNO-IGNORADO: ídem
        }
        $this->limitProcess();
    }

    /**
     * Antes de colocar: la memoria de antes, y sin tope de tiempo.
     *
     * @return void
     */
    public function lift(): void
    {
        //La importación vuelve a comprobar: sin soltar los documentos de la primera vez, la memoria del analizador se duplica.
        gc_collect_cycles(); //RETORNO-IGNORADO: cuántos soltó no importa
        ini_set('memory_limit', $this->memory); //RETORNO-IGNORADO: si no se deja cambiar, tampoco se puso el tope
        set_time_limit(0); //RETORNO-IGNORADO: ídem
        $this->freeProcess();
    }

    /**
     * Al terminar: los dos como estaban.
     *
     * @return void
     */
    public function restore(): void
    {
        ini_set('memory_limit', $this->memory); //RETORNO-IGNORADO: si no se deja cambiar, tampoco se puso el tope
        set_time_limit($this->seconds); //RETORNO-IGNORADO: ídem
        $this->freeProcess();
    }

    /**
     * Baja el límite blando del proceso, que se puede volver a subir. Solo en la terminal: en un servidor web el proceso
     * atiende después a otras personas.
     *
     * @return void
     */
    private function limitProcess(): void
    {
        if (\PHP_SAPI !== 'cli' || !function_exists('posix_getrlimit') || !function_exists('posix_setrlimit') || !defined('POSIX_RLIMIT_AS')) {
            return;
        }
        $current = posix_getrlimit(\POSIX_RLIMIT_AS);
        if ($current === false) {
            return;
        }
        [$soft, $hard] = array_map(fn (mixed $value): int => is_int($value) ? $value : \POSIX_RLIMIT_INFINITY, array_values($current));
        $isHigher = $soft === \POSIX_RLIMIT_INFINITY || $soft > self::PROCESS_BYTES;
        $isAllowed = $hard === \POSIX_RLIMIT_INFINITY || $hard >= self::PROCESS_BYTES;
        if ($isHigher && $isAllowed && posix_setrlimit(\POSIX_RLIMIT_AS, self::PROCESS_BYTES, $hard)) {
            $this->process = [$soft, $hard];
        }
    }

    /**
     * @return void
     */
    private function freeProcess(): void
    {
        if ($this->process !== null) {
            posix_setrlimit(\POSIX_RLIMIT_AS, ...$this->process); //RETORNO-IGNORADO: subir el blando hasta el duro siempre se puede
            $this->process = null;
        }
    }
}
