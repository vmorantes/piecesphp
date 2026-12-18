<?php
/**
 * TasksManager.php
 */

namespace PiecesPHP\ComposerTasks;

use PiecesPHP\Core\Helpers\Directories\DirectoryObject;

/**
 * TasksManager - Manejador de tareas composer
 *
 * @package     PiecesPHP\ComposerTasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class TasksManager
{
    /** Los métodos públicos que no son tareas: los usa la propia maquinaria. */
    const NOT_TASKS = ['task', 'params'];

    /**
     * @param object $event El evento de script de Composer; se tipa como object porque su clase solo existe
     *                      mientras corre Composer y el análisis no la ve.
     * @return void
     */
    public static function task(object $event)
    {

        //COMPOSER_DEV_MODE lo pone Composer para sus scripts. Se lee del entorno y no del
        //$event para no depender de una clase que el análisis no ve. Ver T84.
        if (getenv('COMPOSER_DEV_MODE') !== '0') {
            self::setupDevTools();
        } else {
            echo "[PiecesPHP] Sin modo desarrollo: no se tocan las herramientas de bin/tools.\n";
        }

        $params = self::params($event);

        if (isset($params['task']) && is_string($params['task'])) {
            $task = $params['task'];
            unset($params['task']);

            if (self::isTask($task)) {
                call_user_func(TasksManager::class . '::' . $task, $params);
            } else {
                echo "\r\nLa tarea $task no existe\r\n\r\n";
            }
        }
    }

    /**
     * Si `task=<nombre>` nombra una tarea: un método público y estático de esta clase que no sea de la maquinaria.
     * Sin esto, `task=params` o `task=task` daban un TypeError y `task=run-composer` corría un método interno.
     *
     * @param string $name
     * @return bool
     */
    protected static function isTask(string $name): bool
    {
        if (!method_exists(self::class, $name)) {
            return false;
        }
        //Por el nombre declarado: PHP no distingue mayúsculas en los métodos y «Params» también es params().
        $method = new \ReflectionMethod(self::class, $name);
        return !in_array($method->getName(), self::NOT_TASKS, true) && $method->isPublic() && $method->isStatic()
            && $method->getDeclaringClass()->getName() === self::class;
    }

    /**
     * Los argumentos «nombre=valor» del evento, con `task` pasado de «a-b-c» a «aBC». Sin getArguments(), vacío.
     *
     * @param object $event
     * @return array<string,string>
     */
    public static function params(object $event): array
    {
        $params_raw = method_exists($event, 'getArguments') ? (array) $event->getArguments() : [];
        $params = [];

        foreach ($params_raw as $param) {
            $param = explode('=', $param);
            if (count($param) == 2) {
                $name = $param[0];
                $value = $param[1];
                $params[$name] = $value;
            }
        }

        if (isset($params['task']) && count(explode('-', $params['task'])) > 0) {

            $taskName = explode('-', $params['task']);
            $isFirstWord = true;

            foreach ($taskName as $k => $i) {

                if ($isFirstWord) {
                    $taskName[$k] = mb_strtolower($i);
                    $isFirstWord = false;
                } else {
                    $i = mb_strtolower($i);
                    $iStrlen = mb_strlen($i);
                    if ($iStrlen > 1) {
                        $iFirstChar = mb_substr($i, 0, 1);
                        $iThen = mb_substr($i, 1, $iStrlen - 1);
                        $i = mb_strtoupper($iFirstChar) . $iThen;
                    } else {
                        $i = mb_strtoupper($i);
                    }
                    $taskName[$k] = $i;
                }

            }

            $params['task'] = implode('', $taskName);

        }

        return $params;
    }

    /**
     * Instala tools y crea symlink vendor-dev
     */
    protected static function setupDevTools(): void
    {
        $root = realpath(__DIR__ . '/../'); // src/
        $toolsDir = realpath($root . '/bin/tools');

        if ($toolsDir && is_dir($toolsDir)) {

            //La distribución lleva bin/tools sin su composer.json (bin/distribution-exclude.txt): sin esto, composer
            //install fallaba en todo clon de la distribución.
            if (!is_file($toolsDir . '/composer.json')) {
                echo "[PiecesPHP] Sin instrumental de desarrollo en esta copia (bin/tools/composer.json no existe; la distribución no lo lleva): no se instala.\n";
                return;
            }

            // 1. Instalar tools segun el lock. SIEMPRE `install`: `update` ignoraria
            //`bin/tools/composer.lock`, que esta versionado, y dos clones medirian con
            //analizadores distintos. Subir una herramienta se hace a mano en `bin/tools`.
            chdir($toolsDir);
            echo "[PiecesPHP] Instalando herramientas de desarrollo segun su lock...\n";
            self::runComposer('install');

            // 2. Instalar repositorio de phpstan para intellisense
            $phpstanRepoDir = $toolsDir . '/phpstan-src';
            if (!file_exists($phpstanRepoDir)) {
                mkdir($phpstanRepoDir, 0777, true);
            }
            if (is_dir($phpstanRepoDir) && !file_exists($phpstanRepoDir . '/phpstancode.zip')) {
                chdir($phpstanRepoDir);
                echo "[PiecesPHP] Instalando repositorio de phpstan para intellisense...\n";
                self::run('wget https://github.com/phpstan/phpstan-src/archive/refs/heads/2.2.x.zip -O phpstancode.zip');
                self::run('unzip phpstancode.zip -d .');
            } else {
                echo "[PiecesPHP] Repositorio de phpstan para intellisense ya instalado\n";
            }

        }
    }

    /**
     * Corre un comando y avisa si falla, en vez de tragárselo.
     *
     * @return void
     */
    protected static function run(string $command): void
    {
        $output = [];
        $status = 0;
        exec($command . ' 2>&1', $output, $status);
        if ($status !== 0) {
            echo "[PiecesPHP] AVISO: «{$command}» terminó con código {$status}.\n";
            foreach ($output as $line) {
                echo '    ' . $line . "\n";
            }
        }
    }

    /**
     * El PHP con el que hay que correr Composer, que NO es necesariamente el del PATH.
     *
     * Composer es un guion PHP y toma el `php` del PATH. Si ese está por debajo del piso
     * declarado, se niega a resolver y no toca nada. Es la misma trampa que motivó el selector
     * de `bin/cli`, y aquí llevaba fallando desde el 2026-08-20. Ver T81 y T84.
     *
     * @return string
     */
    protected static function phpBinary(): string
    {
        $declared = getenv('PCSPHP_PHP_BIN');
        if (is_string($declared) && $declared !== '') {
            return $declared;
        }

        foreach (['php8.5', 'php8.4'] as $candidate) {
            $found = trim((string) shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null'));
            if ($found !== '') {
                return $candidate;
            }
        }

        return 'php';
    }

    /**
     * Corre Composer con el binario correcto y NO se traga el fallo.
     *
     * @return void
     */
    protected static function runComposer(string $action): void
    {
        //Composer pone su propia ruta aquí cuando ejecuta un script: es el phar que está corriendo.
        $composer = (string) ($_SERVER['COMPOSER_BINARY'] ?? '');
        if ($composer === '' || !is_file($composer)) {
            $composer = trim((string) shell_exec('command -v composer 2>/dev/null'));
        }

        if ($composer === '') {
            self::childFailed($action, 1, ['No se encontró el ejecutable de Composer.']);
            return;
        }

        $command = escapeshellarg(self::phpBinary()) . ' ' . escapeshellarg($composer) . ' ' . $action
            . ' --no-interaction 2>&1';

        $output = [];
        $status = 0;
        exec($command, $output, $status);

        foreach ($output as $line) {
            echo '    ' . $line . "\n";
        }

        if ($status !== 0) {
            self::childFailed($action, $status, $output);
        }
    }

    /**
     * Un comando que termina bien mientras su hijo falla es una puerta omitida. Ver LEY 13.
     *
     * @param string[] $output
     * @return void
     */
    protected static function childFailed(string $action, int $status, array $output): void
    {
        $rule = str_repeat('=', 78);
        echo "\n{$rule}\n";
        echo "[PiecesPHP] FALLO: `composer {$action}` de bin/tools terminó con código {$status}.\n";
        echo "El instrumental de desarrollo NO se ha instalado ni actualizado.\n";
        echo "Si el mensaje de arriba habla de la versión de PHP, es el PHP del PATH, no el de la web:\n";
        echo "  PCSPHP_PHP_BIN=php8.5 composer install\n";
        echo "{$rule}\n\n";

        throw new \RuntimeException("composer {$action} de bin/tools falló con código {$status}.");
    }

    /**
     * @param array $args
     * @return void
     */
    public static function langsToExcels(array $args)
    {
        $langsDir = realpath(__DIR__ . '/../src/app/lang');
        $dirMapper = new DirectoryObject($langsDir, $langsDir);

        $dirMapper->process();

        $files = $dirMapper->getFiles();
        $langsData = [];
        $langs = [];

        foreach ($files as $file) {

            $name = $file->getBasename();
            $onlyName = pathinfo($name, \PATHINFO_FILENAME);
            $extension = pathinfo($name, \PATHINFO_EXTENSION);

            if ($extension == 'php') {

                $langsData[$onlyName] = include $file->getPath();
                $langs[] = $onlyName;

            }

        }

        foreach ($langs as $lang) {

            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $first = true;
            $added = [];

            foreach ($langsData[$lang] as $group => $messages) {

                if ($first) {
                    $sheet = $spreadsheet->getActiveSheet();
                    $first = false;
                } else {
                    $sheet = $spreadsheet->createSheet();
                }

                $sheet->setTitle($group);

                $sheet->setCellValue('A1', 'Nombre');
                $sheet->setCellValue('B1', 'Mensaje');

                $row = 2;

                foreach ($messages as $name => $message) {

                    $validAdded = $group . '::' . $name;

                    if (!in_array($validAdded, $added)) {

                        $sheet->setCellValue("A{$row}", $name);
                        $sheet->setCellValue("B{$row}", $message);

                        $added[] = $validAdded;
                        $row++;

                    }

                }

            }

            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save($langsDir . "/{$lang}.xlsx");

        }

    }

}
