<?php

/**
 * PublicSiteProjectFilesTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\Repository;
use PiecesPHP\PublicSite\SiteProjectFiles;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Terminal\Distribution;
use Terminal\InstallationCommands;

/**
 * PublicSiteProjectFilesTask - Escribe en el proyecto los dos guiones y la guía con los que trabaja su diseño
 * (SiteProjectFiles). En el repositorio del framework y sin repositorio de git, se para.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class PublicSiteProjectFilesTask extends TerminalTaskAbstract
{

    const ACTION = 'public-site-project-files';

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $this->description = new StringArray([
            "Escribe los dos guiones y la guía con los que este proyecto recibe y entrega su diseño.\r\n",
            "\tDeja " . SiteProjectFiles::COMPILE_SCRIPT . ', ' . SiteProjectFiles::PACKAGE_SCRIPT . ' y ' . SiteProjectFiles::GUIDE_FILE . ", para commitearlos con el proyecto.\r\n",
            "\tUn guion cambiado a mano no se pisa; de la guía solo rehace la parte generada.\r\n",
            "\tParámetros:\r\n",
            "\t  site=<nombre> El sitio. Si falta, el que está activo o el de files/design/adaptado/\r\n",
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
        exit(self::launch(is_array($arguments) ? $arguments : [], Distribution::root(), PublicSite::activeSite()));
    }

    /**
     * Lee los argumentos y, si valen, corre la orden.
     *
     * @param array<int|string,mixed> $arguments
     * @param string $root
     * @param string|null $activeSite
     * @return int El código de salida
     */
    public static function launch(array $arguments, string $root, ?string $activeSite): int
    {
        $bad = PublicSiteImportTask::badArguments($arguments, ['site'], []);
        if ($bad !== null) {
            echoTerminal("\e[31mERROR:\e[39m {$bad} No se ha escrito nada. Uso: " . InstallationCommands::action(self::ACTION . ' [site=<nombre>]'));
            return 1;
        }
        $site = $arguments['site'] ?? '';
        return self::run($root, is_string($site) ? $site : '', $activeSite);
    }

    /**
     * La orden, con su raíz por parámetro.
     *
     * @param string $root
     * @param string $site Vacío, el del proyecto
     * @param string|null $activeSite
     * @return int El código de salida
     */
    public static function run(string $root, string $site, ?string $activeSite): int
    {
        if (SiteProjectFiles::isFramework($root)) {
            return self::stop('este es el repositorio del framework: esos tres archivos los genera cada proyecto en el suyo. No se ha escrito nada.', 'Lanza la orden en el proyecto que tiene el diseño.');
        }
        if (!Repository::exists($root)) {
            return self::stop('aquí no hay un repositorio de git con algún commit. Es una orden del equipo de desarrollo, no de un servidor. No se ha escrito nada.', 'Lánzala en el ordenador donde se desarrolla el proyecto.');
        }
        if ($site === '') {
            $site = SiteProjectFiles::resolveSite($root, $activeSite) ?? '';
            if ($site === '') {
                return self::stop('todavía no hay un diseño: ni un sitio activo ni files/design/adaptado/pcs.json. No se ha escrito nada.', 'Empieza por adaptarlo e importarlo: source-docs/project/docs/piecesphp/new-features/adaptar-plantillas.md. Si ya lo importaste, repite con site=<nombre>.');
            }
        } elseif (!SiteProjectFiles::siteExists($root, $site)) {
            return self::stop("no hay ningún sitio «{$site}»: ni importado (src/app/view/{$site}/) ni en files/design/adaptado/. No se ha escrito nada.", 'Revisa el nombre, o importa antes el diseño con public-site-import.');
        }
        $result = SiteProjectFiles::write($root, $site);
        if (!$result['ok']) {
            //RETORNO-IGNORADO: el código de salida ya es el de error.
            PublicSiteImportTask::printProblems($result['problems']);
            return 1;
        }
        foreach (array_keys(SiteProjectFiles::status($root, $site)) as $file) {
            echoTerminal((in_array($file, $result['written'], true) ? "\e[32mEscrito:\e[39m " : 'Ya estaba al día: ') . $file);
        }
        if ($result['written'] !== []) {
            echoTerminal('Commitéalos con el proyecto: git add -- ' . implode(' ', $result['written']));
            echoTerminal('Cómo se usan: ' . SiteProjectFiles::GUIDE_FILE);
        }
        return 0;
    }

    private static function stop(string $message, string $fix): int
    {
        echoTerminal("\e[31mERROR:\e[39m {$message}");
        echoTerminal("      Qué hacer: {$fix}");
        return 1;
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new PublicSiteProjectFilesTask($startRoute, $namePrefix);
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
