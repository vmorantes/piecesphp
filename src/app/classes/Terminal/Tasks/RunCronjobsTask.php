<?php

/**
 * RunCronjobsTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CronJobTask;
use PiecesPHP\Terminal\TaskRunMapper;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;

/**
 * RunCronjobsTask.
 *
 * Ejecuta las tareas cronjobs en segundo plano sin límites de tiempo HTTP.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 * @see https://misc.flogisoft.com/bash/tip_colors_and_formatting Colores para texto de terminal
 */
class RunCronjobsTask extends TerminalTaskAbstract
{

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        //Procesar entrada
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'run-cronjobs';

        //Permisos
        $permissions = [
            UsersModel::TYPE_USER_ROOT,
        ];
        //Establecer propiedades
        $this->description = new StringArray([
            "Ejecuta las tareas cronjobs en segundo plano sin límites de tiempo HTTP.\r\n",
            "\tParámetros:\r\n",
            "\t  N/A\r\n",
        ]);
        $this->route = "{$startRoute}/run-cronjobs[/]";
        $this->controller = self::class . '::main';
        $this->name = $name;
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray($permissions);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    /**
     * @param RequestRoute|null $requestRoute
     * @param ResponseRoute|null $responseRoute
     * @param array<mixed>|null $parameters
     * @return void
     */
    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {
        // Mensaje de respuesta
        $titleTask = "Ejecutando Cronjobs del Sistema";
        $result = self::runAll(CronJobTask::getCronJobs(), new \DateTime());
        echoTerminal(implode("\r\n", ["\e[32m*** {$titleTask} ***\e[39m", ...$result['lines'], "\e[32m*** {$titleTask}, tarea finalizada ***\e[39m"]));
        if ($result['problem'] !== null) {
            //También por la salida de error: es la que mira quien descarta la normal en su cron.
            if (defined('STDERR')) {
                //RETORNO-IGNORADO: si está cerrada no hay dónde decirlo; el código de salida lo dice igual.
                @fwrite(STDERR, "run-cronjobs: {$result['problem']}\n");
            }
            exit(1);
        }
    }

    /**
     * Corre las tareas en orden y cuenta lo que pasó, sin imprimir ni salir. Que una no pueda, o falle, no detiene a las demás;
     * una excepción fuera de la tarea (en su condición), sí.
     *
     * @param array<CronJobTask> $cronjobs
     * @param \DateTime $now
     * @return array{lines:string[],problem:string|null} `problem`: por qué la orden falla. Una tarea fallida, agotada o saltada no
     * lo es: eso queda en su registro.
     */
    public static function runAll(array $cronjobs, \DateTime $now): array
    {
        $lines = [];
        $withoutState = [];
        $withoutPermission = [];
        $executedCount = 0;
        try {
            if ($cronjobs === []) {
                return ['lines' => ["\e[33mNo hay cronjobs registrados.\e[39m"], 'problem' => null];
            }
            foreach ($cronjobs as $cronTask) {
                //run(): franja, ventana, intentos, bloqueo y estado. Una línea por tarea.
                $result = $cronTask->setTriggeredBy(TaskRunMapper::TRIGGER_CLI)->run($now);
                $name = $cronTask->getName();
                $permissionProblem = $cronTask->permissionProblem();
                $lines[] = match ($result['status']) {
                    CronJobTask::STATUS_EXECUTED => "\e[32m-> {$name}: ejecutada · {$result['message']}\e[39m",
                    CronJobTask::STATUS_FAILED => "\e[31m-> {$name}: fallida (intento {$result['attempt']} de {$result['maxAttempts']}) · {$result['message']}\e[39m",
                    CronJobTask::STATUS_LOCKED => "\e[33m-> {$name}: saltada, en curso\e[39m",
                    CronJobTask::STATUS_OUTSIDE_WINDOW => "\e[33m-> {$name}: fuera de ventana (franja {$result['slot']})\e[39m",
                    CronJobTask::STATUS_EXHAUSTED => "\e[31m-> {$name}: agotada ({$result['maxAttempts']} intentos en la franja {$result['slot']})\e[39m",
                    CronJobTask::STATUS_NO_STATE => $permissionProblem !== null ? "\e[31m-> {$name}: no pudo trabajar · {$permissionProblem}\e[39m" : "\e[31m-> {$name}: sin estado escribible, no se ejecuta. {$cronTask->stateProblem()}\e[39m",
                    default => "\e[90m-> {$name}: no toca\e[39m",
                };
                if ($permissionProblem !== null) {
                    $withoutPermission[] = "{$name} no pudo trabajar: {$permissionProblem}";
                } elseif ($result['status'] === CronJobTask::STATUS_NO_STATE) {
                    $withoutState[] = $name;
                }
                if (in_array($result['status'], [CronJobTask::STATUS_EXECUTED, CronJobTask::STATUS_FAILED], true)) {
                    $executedCount++;
                }
            }
            $lines[] = "\e[36mSe revisaron " . count($cronjobs) . " tareas en total. Se ejecutaron {$executedCount}.\e[39m";
        } catch (\Exception $e) {
            log_exception($e);
            $problem = "Ha ocurrido un error general: {$e->getMessage()}";
            return ['lines' => [...$lines, "\e[31m{$problem}\e[39m"], 'problem' => $problem];
        }
        $problems = $withoutState !== [] ? [count($withoutState) . ' de ' . count($cronjobs) . ' tareas no pueden escribir su estado y no se ejecutan: ' . implode(', ', $withoutState) . '.'] : [];
        $problem = implode(' ', [...$problems, ...$withoutPermission]);
        if ($problem === '') {
            return ['lines' => $lines, 'problem' => null];
        }
        return ['lines' => [...$lines, "\e[31m{$problem}\e[39m"], 'problem' => $problem];
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new RunCronjobsTask($startRoute, $namePrefix);
        $route = new Route(
            $instance->route,
            $instance->controller,
            $instance->name,
            $instance->method,
            $instance->requireLogin,
            null,
            $instance->rolesAllowed->getArrayCopy(),
            $instance->defaultParamsValues,
            $instance->middlewares
        );
        return $route;
    }

}
