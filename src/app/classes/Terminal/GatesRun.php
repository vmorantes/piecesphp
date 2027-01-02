<?php

/**
 * GatesRun.php
 */

namespace Terminal;

use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\GatesTask;

/**
 * GatesRun - Una corrida de `gates`: qué suites corren, el veredicto de cada una y lo que se cuenta al final. Lo mismo en
 * serie y en carriles (lanes=yes).
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class GatesRun implements LaneObserver
{

    /** Las que interrumpen una corrida en carriles: las suites no están en el grupo de la terminal y no las recibirían. */
    const SIGNALS = [\SIGINT, \SIGTERM, \SIGHUP, \SIGQUIT];

    /** @var string[] */
    public array $failed = [];

    /** @var string[] */
    public array $skipped = [];

    /** @var string[] */
    public array $notApplicable = [];

    /** @var string[] */
    public array $withoutShell = [];

    /** @var string[] */
    public array $moduleOff = [];

    /** @var string[] */
    public array $configOff = [];

    public int $omittedTotal = 0;

    /** La última que corrió en serie, para atribuirle los restos que aparezcan antes de la siguiente. */
    public ?string $lastRun = null;

    /** La primera señal recibida, o 0. */
    public int $signal = 0;

    /** Cuántas han llegado. */
    private int $signals = 0;

    /** @var array<string,array{suites:int,seconds:float}> Por carril */
    public array $laneSeconds = [];

    /**
     * @param string $root La raíz del repositorio
     * @param bool $withExternal
     * @param array<string,string[]> $suiteModules Suite => los módulos que pide
     * @param array<string,string[]> $suiteConfig Suite => las condiciones de configuración que pide
     * @param array<string,array{lane:string|null,shares:string[],invalid:string[]}> $suiteLanes Suite => sus marcas de carril
     * @param \Closure(self):void $measureLeftovers Mide lo que dejó la última que corrió
     */
    public function __construct(
        private string $root,
        private bool $withExternal,
        private array $suiteModules,
        private array $suiteConfig,
        private array $suiteLanes,
        private \Closure $measureLeftovers
    ) {
    }

    /**
     * Si la suite corre; si no, imprime por qué y la cuenta donde toca.
     *
     * @param string $suite
     * @return bool
     */
    public function decide(string $suite): bool
    {
        $short = str_replace('unit-tests:', '', $suite);
        $label = str_pad($short, 24);
        $action = CliActions::get($suite);
        $effects = $action !== null ? $action->getEffects() : null;

        //SIN DECLARACIÓN NO SE CORRE. El estado por defecto es «no sé qué hace esto».
        if ($effects === null) {
            $this->failed[] = $suite;
            echoTerminal("   \e[31m[SIN DECLARAR]\e[39m  {$label} no dice qué hace fuera de sí misma: setEffects() en su registro");
            return false;
        }

        //Una marca de carril mal escrita correría a la vez que quien no debe: falla también en serie, que es cuando se ve antes.
        $laneProblems = $this->suiteLanes[$suite]['invalid'] ?? [];
        if ($laneProblems !== []) {
            $this->failed[] = $suite;
            echoTerminal("   \e[31m[SIN DECLARAR]\e[39m  {$label} " . implode('; ', $laneProblems));
            return false;
        }

        $external = array_values(array_intersect($effects, CliActions::EFFECTS_EXTERNAL));
        if (count($external) > 0 && !$this->withExternal) {
            $this->skipped[] = $suite;
            echoTerminal("   \e[33m[NO SE CORRE]\e[39m   {$label} declara «" . implode(', ', $external)
                . "». Para incluirla: bin/cli gates with=external");
            return false;
        }
        if (count($external) > 0) {
            echoTerminal("   \e[33mAVISO:\e[39m {$short} va a SALIR AL EXTERIOR: " . implode(', ', $external));
        }

        //Una suite que prueba un módulo no tiene nada que probar si esta instalación lo apagó.
        $modules = GatesTask::moduleStates($this->suiteModules[$suite] ?? []);
        if ($modules['invalid'] !== []) {
            $this->failed[] = $suite;
            echoTerminal("   \e[31m[SIN DECLARAR]\e[39m  {$label} //@requires-module nombra lo que no es una clase *Routes con ENABLE: " . implode(', ', $modules['invalid']));
            return false;
        }
        if ($modules['off'] !== []) {
            $this->moduleOff[] = $suite;
            echoTerminal("   \e[33m[OMITIDA]\e[39m      {$label} pide " . implode(', ', $modules['off']) . ', apagado(s) en esta instalación (//@requires-module)');
            return false;
        }

        //Lo que la suite necesita de la configuración, medido ahora: sin eso no tiene nada que probar, y no cuenta como pasada.
        $config = ConfigConditions::evaluate($this->suiteConfig[$suite] ?? []);
        if ($config['invalid'] !== []) {
            $this->failed[] = $suite;
            echoTerminal("   \e[31m[SIN DECLARAR]\e[39m  {$label} //@requires-config nombra lo que no es una condición de ConfigConditions: " . implode(', ', $config['invalid']));
            return false;
        }
        if ($config['reason'] !== null) {
            $this->configOff[] = $suite;
            echoTerminal("   \e[33m" . ConfigConditions::NOT_APPLICABLE . "\e[39m {$label} {$config['reason']}");
            return false;
        }

        //Cada suite corre en su proceso: sin exec() no aplica, y gates llega igual a su resumen.
        if (!Shell::processes()) {
            $this->withoutShell[] = $suite;
            echoTerminal("   \e[33m" . Shell::NOT_APPLICABLE . " {$short}: " . Shell::processesReason() . "\e[39m");
            return false;
        }

        if (Distribution::isDistribution()) {
            $faltan = Distribution::missing(GatesTask::SUITE_DISTRIBUTION_REQUIREMENTS[$suite] ?? []);
            //La matriz solo les da la base HTTP: con PCSPHP_WALK_BASE no la necesitan.
            if ((string) getenv(GatesTask::BASE_URL_VARIABLE) !== '') {
                $faltan = array_values(array_diff($faltan, [GatesTask::PERMISSIONS_MATRIX]));
            }
            if (count($faltan) > 0) {
                $this->notApplicable[] = $suite;
                echoTerminal("   \e[33m" . Distribution::notApplicableLine($short, $faltan) . "\e[39m");
                return false;
            }
            $motivo = GatesTask::cloneNotApplicable($suite, $this->root);
            if ($motivo !== null) {
                $this->notApplicable[] = $suite;
                echoTerminal("   \e[33m" . Distribution::NOT_APPLICABLE . " {$short}: {$motivo}\e[39m");
                return false;
            }
        }

        return true;
    }

    /**
     * El veredicto de una suite que corrió, en su línea.
     *
     * @param string $suite
     * @param array{ran:bool,reason:string,balance:string,failures:int,exit:int,failedCases:string[],omitted?:int|false} $result
     * @param float $elapsed En segundos
     * @param string $laneNote
     */
    public function report(string $suite, array $result, float $elapsed, string $laneNote = ''): void
    {
        $label = str_pad(str_replace('unit-tests:', '', $suite), 24);
        $seconds = ' (' . number_format($elapsed, 1, ',', '') . ' s)';

        if ($result['ran'] === false) {
            //Omitida y acabada-sin-decir-nada son indistinguibles desde fuera.
            $this->failed[] = $suite;
            echoTerminal("   \e[31m[SIN VEREDICTO]\e[39m {$label} {$result['reason']}{$seconds}{$laneNote}");
            return;
        }

        if ($result['failures'] > 0 || $result['exit'] !== 0) {
            $this->failed[] = $suite;
            echoTerminal("   \e[31m[FALLÓ]\e[39m        {$label} {$result['balance']}{$seconds}{$laneNote}");
            //QUÉ CASO CAE: sin él, una intermitente no se puede atribuir.
            foreach ($result['failedCases'] !== [] ? $result['failedCases'] : ["sin caso marcado: código de salida {$result['exit']}"] as $case) {
                echoTerminal("                    {$case}");
            }
            return;
        }

        $omittedNote = ($result['omitted'] ?? 0) > 0 ? " · {$result['omitted']} omisión(es) dentro de la suite" : '';
        $this->omittedTotal += (int) ($result['omitted'] ?? 0);
        echoTerminal("   \e[32m[PASÓ]\e[39m         {$label} {$result['balance']}{$omittedNote}{$seconds}{$laneNote}");
    }

    /**
     * Mide lo que dejó la anterior y apunta esta como la última.
     */
    public function beforeSerial(string $suite): void
    {
        ($this->measureLeftovers)($this);
        $this->lastRun = str_replace('unit-tests:', '', $suite);
    }

    public function commandOf(string $suite): array
    {
        return [$this->root . '/bin/cli', $suite];
    }

    public function finished(array $job, string $output, int $status, float $elapsed, string $slot): void
    {
        $sofar = $this->laneSeconds[$slot] ?? ['suites' => 0, 'seconds' => 0.0];
        $this->laneSeconds[$slot] = ['suites' => $sofar['suites'] + 1, 'seconds' => $sofar['seconds'] + $elapsed];
        $this->report($job['suite'], GatesTask::verdictOf($output, $status), $elapsed, " · {$slot}");
    }

    public function interruptions(): int
    {
        //RETORNO-IGNORADO: sin señales pendientes no hace nada; lo que cuenta es $signal.
        pcntl_signal_dispatch();
        //Sin quien lea la salida (`gates … | head`) nadie vería el veredicto: es como una interrupción.
        if ($this->signal === 0 && connection_aborted() === 1) {
            $this->signal = \SIGPIPE;
            $this->signals = 1;
        }
        return $this->signals;
    }

    public function waiting(array $suites, float $grace): void
    {
        echoTerminal("   \e[33mINTERRUPCIÓN:\e[39m no empieza ninguna más; hasta " . (int) $grace . ' s para que acaben y limpien ' . implode(', ', $this->shortNames($suites)) . '. Otra señal las corta.');
    }

    /**
     * @param string[] $suites
     * @return string[]
     */
    public function shortNames(array $suites): array
    {
        return array_map(static fn(string $suite): string => str_replace('unit-tests:', '', $suite), $suites);
    }

    /**
     * Desde ahora, una interrupción no mata a gates: la apunta, y quien reparte para las suites y limpia.
     */
    public function catchSignals(): void
    {
        //Escribir en una tubería cerrada mataría a gates sin pasar por ningún finally, con las suites vivas.
        ignore_user_abort(true);
        foreach (self::SIGNALS as $number) {
            pcntl_signal($number, function (int $received): void {
                $this->signal = $this->signal === 0 ? $received : $this->signal;
                $this->signals++;
            });
        }
    }

    /**
     * Las señales vuelven a hacer lo de siempre.
     */
    public function releaseSignals(): void
    {
        foreach (self::SIGNALS as $number) {
            pcntl_signal($number, \SIG_DFL);
        }
    }
}
