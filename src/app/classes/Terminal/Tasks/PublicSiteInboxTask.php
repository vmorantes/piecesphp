<?php

/**
 * PublicSiteInboxTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\SitePublisher;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Terminal\InstallationCommands;

/**
 * PublicSiteInboxTask - Publica lo que haya en la carpeta vigilada del diseño (SitePublisher, ADR 0110). Es la única que publica, y
 * va en el programador de tareas del dueño de los archivos, una vez por minuto: sin nada que contar, no escribe nada.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class PublicSiteInboxTask extends TerminalTaskAbstract
{

    const ACTION = 'public-site-inbox';

    const USAGE = self::ACTION . ' [check=yes]';

    /** Cómo se dice cada resultado; con check=yes, el segundo. */
    const RESULTS = [
        SitePublisher::RESULT_PUBLISHED => ["\e[32mPublicado\e[39m", "\e[32mSe publicaría\e[39m"],
        SitePublisher::RESULT_REJECTED => ["\e[31mRechazado\e[39m", "\e[31mSe rechazaría\e[39m"],
        SitePublisher::RESULT_UNCHANGED => ['Sin cambios', 'Sin cambios'],
    ];

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $this->description = new StringArray([
            "Publica el diseño del sitio que haya en la carpeta vigilada: lo que dejó el panel o lo que llegó por SFTP.\r\n",
            "\tVa en el programador de tareas, cada minuto y con el dueño de los archivos. Apagada de fábrica (\$config['public_site_publish'])\r\n",
            "\tParámetros:\r\n",
            "\t  check=yes     Dice qué haría con cada cosa, y no toca nada\r\n",
        ]);
        $this->route = "{$startRoute}/" . self::ACTION . '[/]';
        $this->controller = self::class . '::main';
        $this->name = ($namePrefix !== null ? $namePrefix . '-' : '') . self::ACTION;
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray([UsersModel::TYPE_USER_ROOT]);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {
        $arguments = TerminalData::instance()->arguments();
        exit(self::launch(is_array($arguments) ? $arguments : []));
    }

    /**
     * @param array<int|string,mixed> $arguments
     * @param SitePublisher|null $publisher null, el de verdad; las suites dan el suyo
     * @return int El código de salida: 1 si hubo algún rechazo o no se pudo correr
     */
    public static function launch(array $arguments, ?SitePublisher $publisher = null): int
    {
        //Un «check=si» que se pasara por alto publicaría de verdad.
        $bad = PublicSiteImportTask::badArguments($arguments, ['check'], ['check']);
        if ($bad !== null) {
            echoTerminal("\e[31mERROR:\e[39m {$bad} No se ha tocado nada. Uso: " . InstallationCommands::action(self::USAGE));
            return 1;
        }
        $onlyCheck = ($arguments['check'] ?? 'no') === 'yes';
        $pass = ($publisher ?? new SitePublisher())->processInbox($onlyCheck);
        if ($pass['message'] !== '') {
            echoTerminal(($pass['ok'] ? '' : "\e[31mERROR:\e[39m ") . $pass['message']);
        }
        foreach ($pass['notes'] as $note) {
            echoTerminal("\e[33mAVISO\e[39m: {$note}");
        }
        foreach ($pass['items'] as $item) {
            $counts = $item['changes']['counts'] ?? null;
            echoTerminal(self::RESULTS[$item['result']][$onlyCheck ? 1 : 0] . ': ' . MarkRules::printable($item['name'] !== '' ? $item['name'] : $item['id']) . ($counts !== null && array_sum($counts) > 0 ? " ({$counts['added']} nuevos, {$counts['changed']} cambiados, {$counts['removed']} quitados)" : ''));
            PublicSiteImportTask::printProblems($item['problems']); //RETORNO-IGNORADO: el resultado ya dice si hubo errores
        }
        if ($onlyCheck) {
            foreach ($pass['waiting'] as $item) {
                echoTerminal('En espera: ' . MarkRules::printable($item['name'] !== '' ? $item['name'] : $item['id']) . ($item['readyIn'] > 0 ? " (se recoge en {$item['readyIn']} s, si no cambia)" : ''));
            }
            if ($pass['status'] === SitePublisher::STATUS_DONE && $pass['items'] === [] && $pass['waiting'] === [] && $pass['notes'] === []) {
                echoTerminal('No hay nada en la carpeta vigilada.');
            }
        }
        return $pass['ok'] ? 0 : 1;
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new PublicSiteInboxTask($startRoute, $namePrefix);
        return new Route(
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
    }
}
