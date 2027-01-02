<?php

/**
 * LaneObserver.php
 */

namespace Terminal;

/**
 * LaneObserver - Lo que GatesTask::runInLanes() pregunta y cuenta a quien reparte los trabajos en carriles.
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
interface LaneObserver
{

    /**
     * La orden de una suite, ya partida en argumentos.
     *
     * @param string $suite
     * @return string[]
     */
    public function commandOf(string $suite): array;

    /**
     * Un trabajo acabó.
     *
     * @param array{suite:string,lane:string,shares:string[]} $job
     * @param string $output
     * @param int $status 128 + la señal, si lo mató una
     * @param float $elapsed En segundos
     * @param string $slot El nombre del carril
     */
    public function finished(array $job, string $output, int $status, float $elapsed, string $slot): void;

    /**
     * Va a empezar uno de los que corren de uno en uno («base» o «sola»).
     *
     * @param string $suite
     */
    public function beforeSerial(string $suite): void;

    /**
     * Cuántas veces se ha pedido parar: con una no empieza nadie más y se espera a los vivos; con dos, se cortan.
     */
    public function interruptions(): int;

    /**
     * Se acaba de pedir parar y estas suites siguen vivas.
     *
     * @param string[] $suites
     * @param float $grace Los segundos que se les da para acabar y limpiar lo suyo
     */
    public function waiting(array $suites, float $grace): void;
}
