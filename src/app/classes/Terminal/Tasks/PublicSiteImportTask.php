<?php

/**
 * PublicSiteImportTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\PublicSite\CheckLimits;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\Repository;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteProjectFiles;
use PiecesPHP\TerminalData;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Terminal\InstallationCommands;

/**
 * PublicSiteImportTask - Importa la carpeta del diseñador como sitio público (ADR 0084): la comprueba entera y, si no hay
 * errores, la coloca de forma atómica en app/view/<sitio>/ y statics/<sitio>/, con respaldo de lo anterior.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class PublicSiteImportTask extends TerminalTaskAbstract
{

    const USAGE = 'public-site-import folder=<ruta> site=<nombre> [check=yes [contract=no] | remove-pages=yes]';

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }
        $this->description = new StringArray([
            "Importa la carpeta del diseñador como sitio público: la comprueba y la coloca sin dejar nada a medias.\r\n",
            "\tParámetros:\r\n",
            "\t  folder=<ruta> La carpeta del paquete del diseñador (la que tiene site/ y pcs.json), relativa a la raíz o absoluta.\r\n",
            "\t                pcs.json puede faltar si ya hay un sitio instalado con ese site=: se toma el suyo\r\n",
            "\t  site=<nombre> El nombre del sitio: app/view/<nombre>/ y statics/<nombre>/\r\n",
            "\t  check=yes     Solo comprueba; no coloca nada\r\n",
            "\t  contract=no   Con check=yes, comprueba sin el contrato del proyecto (SiteContract): para las pruebas del framework\r\n",
            "\t  remove-pages=yes Quita las páginas del sitio instalado que el paquete no trae (quedan en el respaldo).\r\n",
            "\t                Sin él, si el paquete no trae alguna, la importación se para y no toca nada; check=yes las avisa\r\n",
        ]);
        $this->route = "{$startRoute}/public-site-import[/]";
        $this->controller = self::class . '::main';
        $this->name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'public-site-import';
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray([UsersModel::TYPE_USER_ROOT]);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    /**
     * La carpeta del paquete: relativa, contra la raíz del repositorio, como la exportación (bin/cli corre desde src/).
     *
     * @param string $folder
     * @param string $root
     * @return string
     */
    public static function resolveFolder(string $folder, string $root): string
    {
        return SiteExporter::fromRoot($folder, $root);
    }

    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {
        $arguments = TerminalData::instance()->arguments();
        exit(self::launch(is_array($arguments) ? $arguments : []));
    }

    /**
     * Lee los argumentos y, si valen, comprueba la carpeta y la coloca.
     *
     * @param array<int|string,mixed> $arguments
     * @param SiteImporter|null $importer null, el de folder= y site=; las suites dan el suyo
     * @return int El código de salida
     */
    public static function launch(array $arguments, ?SiteImporter $importer = null): int
    {
        //Un «check=si» que se pasara por alto colocaría el sitio de verdad.
        $bad = self::badArguments($arguments, ['folder', 'site', 'check', 'contract', 'remove-pages'], ['check', 'contract', 'remove-pages']);
        if ($bad !== null) {
            echoTerminal("\e[31mERROR:\e[39m {$bad} No se ha tocado nada. Uso: " . InstallationCommands::action(self::USAGE));
            return 1;
        }
        $folder = $arguments['folder'] ?? '';
        $site = $arguments['site'] ?? '';
        $onlyCheck = ($arguments['check'] ?? 'no') === 'yes';
        $withoutContract = ($arguments['contract'] ?? 'yes') === 'no';
        $removePages = ($arguments['remove-pages'] ?? 'no') === 'yes';
        if (!is_string($folder) || $folder === '' || !is_string($site) || $site === '') {
            echoTerminal("\e[31mERROR:\e[39m faltan parámetros. Uso: " . InstallationCommands::action(self::USAGE));
            return 1;
        }
        if ($withoutContract) {
            //Sin el contrato solo se comprueba: colocar un sitio que el proyecto no ha validado sería saltarse su exigencia.
            if (!$onlyCheck) {
                echoTerminal("\e[31mERROR:\e[39m contract=no solo vale con check=yes: un sitio se coloca siempre con el contrato del proyecto.");
                return 1;
            }
            SiteContract::swapForTesting(null);
            SiteContract::swapFilesForTesting(null);
            SiteContract::swapHandledForTesting(null);
        }
        $folder = self::resolveFolder($folder, dirname(rtrim(basepath(), '/')));
        $result = self::runImport($importer ?? new SiteImporter($folder, $site), $folder, $onlyCheck, $removePages);
        $errors = self::printProblems($result['problems']);
        if ($onlyCheck || !$result['ok']) {
            //Con contract=no el verde no avala el sitio para este proyecto: el mensaje lo dice.
            $checked = $withoutContract ? 'Comprobado SIN el contrato del proyecto (contract=no)' : 'Comprobado';
            echoTerminal($errors === 0 ? "\e[32m{$checked}: sin errores.\e[39m" : "\e[31m{$errors} error(es): no se ha tocado nada.\e[39m");
            return $errors === 0 && $result['ok'] ? 0 : 1;
        }
        echoTerminal("\e[32mImportado:\e[39m app/view/{$site}/ y statics/{$site}/ (" . count(PublicSite::namesIn(PublicSite::viewDirectory($site) . '/pages')) . ' páginas).');
        if ($result['backup'] !== null) {
            echoTerminal("Lo anterior, respaldado en {$result['backup']}.");
            //En un servidor no hay repositorio ni copia que cuadrar: ahí sí se vuelve moviendo las carpetas.
            $root = dirname(rtrim(basepath(), '/'));
            echoTerminal(Repository::exists($root) ? PublicSiteUpdateTask::wayBack($root) : 'Para volver atrás, aparta las dos carpetas del sitio y mueve a su lugar view/ y statics/ del respaldo.');
        }
        foreach ($result['pruned'] as $pruned) {
            echoTerminal("Respaldo antiguo borrado: {$pruned}");
        }
        if (get_config(PublicSite::CONFIG_KEY) !== $site) {
            echoTerminal("Para servirlo: \$config['" . PublicSite::CONFIG_KEY . "'] = '{$site}'; en src/app/config/config.php.");
        }
        self::remindProjectFiles($site);
        return 0;
    }

    /**
     * Comprueba con los topes de CheckLimits y, si no hay errores, los quita y coloca. La importación vuelve a comprobar por su
     * cuenta: de las dos comprobaciones, que dicen lo mismo, solo se devuelve una.
     *
     * @param SiteImporter $importer
     * @param string $folder
     * @param bool $onlyCheck
     * @param bool $removePages
     * @return array{ok:bool,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,backup:string|null,pruned:string[]}
     */
    private static function runImport(SiteImporter $importer, string $folder, bool $onlyCheck, bool $removePages): array
    {
        $limits = new CheckLimits();
        try {
            $problems = $importer->check();
            if ($onlyCheck) {
                return ['ok' => true, 'problems' => array_merge($problems, SiteImporter::oldKitProblems(rtrim($folder, '/') . '/' . DesignerKit::SITE_DIRECTORY)), 'backup' => null, 'pruned' => []];
            }
            if (array_filter($problems, fn (array $p): bool => $p['level'] === 'error') !== []) {
                return ['ok' => false, 'problems' => $problems, 'backup' => null, 'pruned' => []];
            }
            $limits->lift();
            return $importer->import($removePages);
        } finally {
            $limits->restore();
        }
    }

    /**
     * Recuerda public-site-project-files si al proyecto le falta alguno de sus archivos. No lo dice donde no hacen falta: sin
     * repositorio (un servidor) ni en el del framework, donde esa orden se niega.
     *
     * @param string $site
     * @param string|null $root null, la raíz del repositorio
     * @return bool Si lo dijo
     */
    public static function remindProjectFiles(string $site, ?string $root = null): bool
    {
        $root = rtrim($root ?? dirname(rtrim(basepath(), '/')), '/');
        if (SiteProjectFiles::isFramework($root) || !Repository::exists($root) || !in_array('missing', SiteProjectFiles::status($root, $site), true)) {
            return false;
        }
        echoTerminal('Este proyecto aún no tiene sus guiones ni su guía para el diseño. Escríbelos, una sola vez: ' . InstallationCommands::action("public-site-project-files site={$site}"));
        return true;
    }

    /**
     * Lo que no vale de los argumentos de una orden: un nombre que no conoce (también «--check»), uno sin su valor, o uno de
     * yes/no con otra cosa. Sin esto, un argumento mal escrito se pasa por alto y la orden hace lo contrario de lo pedido.
     *
     * @param array<int|string,mixed> $arguments TerminalData::arguments(): sin la orden, ni --local, ni la de correr como root
     * @param string[] $names Los que conoce la orden
     * @param string[] $yesNo De ellos, los que solo admiten yes o no
     * @return string|null La frase para enseñar; null si todo vale
     */
    public static function badArguments(array $arguments, array $names, array $yesNo): ?string
    {
        $bad = [];
        foreach ($arguments as $name => $value) {
            $name = (string) $name;
            //Sin «=», la terminal da true.
            $shown = '«' . MarkRules::printable(is_scalar($value) && $value !== true ? "{$name}={$value}" : $name) . '»';
            if (in_array($name, $yesNo, true)) {
                if (!in_array($value, ['yes', 'no'], true)) {
                    $bad[] = "{$shown} no vale: {$name}= solo admite yes o no.";
                }
            } elseif (!in_array($name, $names, true)) {
                $bad[] = "{$shown} no es un argumento de esta orden.";
            } elseif ($value === true) {
                $bad[] = "{$shown} viene sin su valor: se escribe {$name}=<valor>.";
            }
        }
        return $bad === [] ? null : implode(' ', $bad);
    }

    /**
     * @param array<int,array{level:string,file:string,line:int,message:string,fix:string}> $problems
     * @return int Los errores
     */
    public static function printProblems(array $problems): int
    {
        $errors = 0;
        foreach ($problems as $problem) {
            $isError = $problem['level'] === 'error';
            $errors += $isError ? 1 : 0;
            $where = $problem['file'] . ($problem['line'] > 0 ? ":{$problem['line']}" : '');
            echoTerminal(($isError ? "\e[31mERROR\e[39m" : "\e[33mAVISO\e[39m") . ($where !== '' ? " {$where}" : '') . ": {$problem['message']}");
            if ($problem['fix'] !== '') {
                echoTerminal("      Qué hacer: {$problem['fix']}");
            }
        }
        return $errors;
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new PublicSiteImportTask($startRoute, $namePrefix);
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
