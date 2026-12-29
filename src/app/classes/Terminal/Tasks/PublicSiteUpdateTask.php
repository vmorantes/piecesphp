<?php

/**
 * PublicSiteUpdateTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteProjectFiles;
use PiecesPHP\PublicSite\SiteUpdater;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Terminal\InstallationCommands;

/**
 * PublicSiteUpdateTask - Recibe lo que devuelve el diseñador (SiteUpdater): lo comprueba, lo coloca, pone al día
 * files/design/adaptado/ y dice qué cambió. Es una orden del equipo de desarrollo: sin repositorio, se para.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class PublicSiteUpdateTask extends TerminalTaskAbstract
{

    /** Los archivos que se enseñan de cada grupo; del resto se dice cuántos son. */
    const LISTED_FILES = 30;

    const USAGE = 'public-site-update package=<zip o carpeta> [site=<nombre>] [check=yes] [remove-pages=yes]';

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $this->description = new StringArray([
            "Recibe lo que devolvió el diseñador: lo comprueba, lo coloca, pone al día files/design/adaptado/ y dice qué cambió. No commitea.\r\n",
            "\tParámetros:\r\n",
            "\t  package=<ruta> El .zip o la carpeta, relativa a la raíz o absoluta: el paquete entero, o solo site/ (y DESIGN.md)\r\n",
            "\t  site=<nombre> El nombre del sitio. Si falta: el del pcs.json del paquete, el de files/design/adaptado/ o el activo\r\n",
            "\t  check=yes     Solo comprueba y dice qué cambiaría; falla si la orden de verdad se pararía\r\n",
            "\t  remove-pages=yes Quita las páginas del sitio instalado que el paquete no trae. Sin él, si falta alguna, se para\r\n",
        ]);
        $this->route = "{$startRoute}/public-site-update[/]";
        $this->controller = self::class . '::main';
        $this->name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'public-site-update';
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
     * Lee los argumentos y, si valen, recibe el paquete.
     *
     * @param array<int|string,mixed> $arguments
     * @param (callable(string,string|null): SiteUpdater)|null $updater null, el de verdad; las suites dan el suyo
     * @return int El código de salida
     */
    public static function launch(array $arguments, ?callable $updater = null): int
    {
        //Un «check=si» que se pasara por alto recibiría de verdad.
        $bad = PublicSiteImportTask::badArguments($arguments, ['package', 'site', 'check', 'remove-pages'], ['check', 'remove-pages']);
        $package = $arguments['package'] ?? '';
        if ($bad !== null || !is_string($package) || $package === '') {
            echoTerminal("\e[31mERROR:\e[39m " . ($bad ?? 'Falta el paquete.') . ' No se ha tocado nada. Uso: ' . (SiteProjectFiles::isLaunchedBy(SiteProjectFiles::COMPILE_SCRIPT) ? SiteProjectFiles::COMPILE_USAGE : InstallationCommands::action(self::USAGE)));
            return 1;
        }
        $site = $arguments['site'] ?? '';
        $site = is_string($site) && $site !== '' ? $site : null;
        $onlyCheck = ($arguments['check'] ?? 'no') === 'yes';
        $receiver = $updater !== null ? $updater($package, $site) : new SiteUpdater($package, $site);
        return self::report($receiver->run($onlyCheck, ($arguments['remove-pages'] ?? 'no') === 'yes'), $onlyCheck);
    }

    /**
     * Enseña el resultado de SiteUpdater::run().
     *
     * @param array{ok:bool,placed:bool,site:string|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,changes:array{first:bool,added:string[],changed:string[],removed:string[],pages:string[],allPages:bool,total:int}|null,backup:string|null,pruned:string[]} $result
     * @param bool $onlyCheck
     * @return int El código de salida
     */
    public static function report(array $result, bool $onlyCheck): int
    {
        $errors = PublicSiteImportTask::printProblems($result['problems']);
        if ($result['changes'] !== null) {
            foreach (self::describeChanges($result['changes'], (string) $result['site'], $result['placed']) as $line) {
                echoTerminal($line);
            }
        }
        if (!$result['placed']) {
            if ($onlyCheck && $result['ok']) {
                echoTerminal("\e[32mComprobado: se puede recibir.\e[39m No se ha tocado nada.");
                return 0;
            }
            echoTerminal("\e[31m{$errors} error(es): el sitio no se ha colocado.\e[39m");
            return 1;
        }
        echoTerminal("\e[32mColocado:\e[39m app/view/{$result['site']}/ y statics/{$result['site']}/.");
        if ($result['backup'] !== null) {
            echoTerminal("Lo anterior, respaldado en {$result['backup']}.");
            echoTerminal(self::wayBack(dirname(rtrim(basepath(), '/'))));
        }
        foreach ($result['pruned'] as $pruned) {
            echoTerminal("Respaldo antiguo borrado: {$pruned}");
        }
        if (!$result['ok']) {
            echoTerminal("\e[31mFalta un paso: " . SiteUpdater::ADAPTED_DIRECTORY . "/ no está al día (arriba, por qué).\e[39m");
            return 1;
        }
        echoTerminal("\e[32mAl día:\e[39m " . SiteUpdater::ADAPTED_DIRECTORY . '/.');
        if (get_config(PublicSite::CONFIG_KEY) !== $result['site']) {
            echoTerminal("Para servirlo: \$config['" . PublicSite::CONFIG_KEY . "'] = '{$result['site']}'; en src/app/config/config.php.");
        }
        PublicSiteImportTask::remindProjectFiles((string) $result['site']);
        echoTerminal('No se ha commiteado nada: mira el cambio en tu editor y en el sitio local, y commitéalo.');
        return 0;
    }

    /**
     * Cómo volver atrás. Mover el respaldo a mano dejaría files/design/adaptado/ distinta del sitio.
     *
     * @param string $root La raíz del repositorio
     * @return string
     */
    public static function wayBack(string $root): string
    {
        $guide = SiteExporter::DESIGN_DIRECTORY . '/LEEME.md';
        return is_file("{$root}/{$guide}") ? "Para volver atrás: {$guide}, apartado 5." : 'Para volver atrás, con git: el diseño del último commit sigue ahí.';
    }

    /**
     * Qué cambió, en líneas para enseñar.
     *
     * @param array{first:bool,added:string[],changed:string[],removed:string[],pages:string[],allPages:bool,total:int} $changes
     * @param string $site
     * @param bool $placed
     * @return string[]
     */
    public static function describeChanges(array $changes, string $site, bool $placed): array
    {
        if ($changes['first']) {
            return [($placed ? 'Primera vez que se coloca' : 'Sería la primera vez que se coloca') . " «{$site}»: todo es nuevo ({$changes['total']} páginas, " . count($changes['added']) . ' archivos en total).'];
        }
        if ($changes['added'] === [] && $changes['changed'] === [] && $changes['removed'] === []) {
            return ['Sin cambios en el diseño: es igual que el sitio instalado. Los archivos que pone el proyecto no se cuentan.'];
        }
        $lines = [$placed ? 'Qué cambió:' : 'Qué cambiaría:'];
        foreach (['Nuevos' => $changes['added'], 'Cambiados' => $changes['changed'], 'Quitados' => $changes['removed']] as $title => $files) {
            if ($files === []) {
                continue;
            }
            $lines[] = "  {$title} (" . count($files) . '):';
            foreach (array_slice($files, 0, self::LISTED_FILES) as $file) {
                $lines[] = '    ' . MarkRules::printable($file);
            }
            if (count($files) > self::LISTED_FILES) {
                $lines[] = '    … y ' . (count($files) - self::LISTED_FILES) . ' más.';
            }
        }
        $lines[] = '  Páginas afectadas: ' . match (true) {
            $changes['allPages'] => "todas las páginas ({$changes['total']}).",
            $changes['pages'] === [] => 'ninguna.',
            default => implode(', ', $changes['pages']) . ' (' . count($changes['pages']) . " de {$changes['total']}).",
        };
        return $lines;
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new PublicSiteUpdateTask($startRoute, $namePrefix);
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
