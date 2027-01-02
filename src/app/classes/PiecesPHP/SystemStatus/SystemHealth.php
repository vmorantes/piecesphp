<?php

/**
 * SystemHealth.php
 */

namespace PiecesPHP\SystemStatus;

use API\Adapters\FfmpegAudioAdapter;
use PiecesPHP\Core\AppEnvironment;
use PiecesPHP\Core\AppVersion;
use PiecesPHP\Core\Backups\BackupPolicy;
use PiecesPHP\Core\Backups\BackupRotation;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Crypto\AppKeyring;
use PiecesPHP\Core\Crypto\WebProcessMark;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\InstalledPackages;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Core\Statics\ProtectFileMiddleware;
use PiecesPHP\LocalizationSystem\Util\ProjectTranslations;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\SystemStatus\Controllers\SystemStatusController;
use PiecesPHP\Terminal\CronJobTask;
use PiecesPHP\Terminal\TaskRunMapper;
use Publications\Controllers\PublicationsController;
use Terminal\Distribution;
use Terminal\InstallationCommands;
use Terminal\Tasks\SchemeSqlTask;
use Terminal\Tasks\StaticsProtectMigrateTask;

/**
 * SystemHealth - La Salud de la instalación: cada fila es un hecho de esta instalación y de dónde sale.
 *
 * Nunca un valor que comprometa: ni llaves, ni contraseñas, ni host, usuario o nombre de la base, ni rutas absolutas
 * del servidor. Solo «definida», «cargada», «escribible», versiones y cuentas (P179).
 *
 * @package     PiecesPHP\SystemStatus
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SystemHealth
{
    const STATE_OK = 'ok';
    const STATE_WARNING = 'aviso';
    const STATE_MISSING = 'falta';
    const STATE_INFO = 'info';

    const GROUP_FRAMEWORK = 'framework';
    const GROUP_PACKAGES = 'packages';
    const GROUP_PHP = 'php';
    const GROUP_DATABASE = 'database';
    const GROUP_TASKS = 'tasks';
    const GROUP_FOLDERS = 'folders';
    const GROUP_SECURITY = 'security';

    /**
     * El bloque «Lo que pide atención» en markdown(): los avisos y las faltas de todos los grupos.
     */
    const GROUP_ATTENTION = 'attention';

    /**
     * La clave de la fila que lleva el botón «Comprobar ahora».
     */
    const PRIVATE_FILES_PROBE = 'security-private-files-probe';

    /**
     * La lista de carpetas escribibles, relativa a src/: la lee también el guion de permisos.
     */
    const WRITABLE_DIRS_FILE = 'app/config/writable-dirs.txt';

    /**
     * Las carpetas y los archivos que solo lee la aplicación, relativos a src/: la misma lista que cierra el guion de permisos.
     */
    const PRIVATE_PATHS_FILE = 'app/config/private-paths.txt';

    /**
     * Delante de una entrada de PRIVATE_PATHS_FILE: el guion de permisos solo la cierra. Aquí no cambia nada: se quita.
     */
    const ONLY_CLOSE = 'only-close:';

    /**
     * Los ajustes de PHP que se enseñan, tal cual los da ini_get().
     */
    const INI_SETTINGS = ['memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size'];

    /**
     * Todas las filas, por bloque y en orden.
     *
     * @param string[] $requiredExtensions Para las pruebas: las ext-* que se comprueban; por defecto, las de composer.json.
     * @return array<int,array{group:string,label:string,value:string,state:string,origin:string,key:string}>
     */
    public static function rows(?array $requiredExtensions = null): array
    {
        return array_merge(
            self::frameworkRows(),
            self::packageRows(),
            self::phpRows($requiredExtensions),
            self::databaseRows(),
            self::taskRows(),
            self::folderRows(),
            self::securityRows()
        );
    }

    /**
     * @return array<string,string> Los títulos de los bloques, ya traducidos, por grupo.
     */
    public static function groupTitles(): array
    {
        return [
            self::GROUP_FRAMEWORK => self::t('Framework'),
            self::GROUP_PACKAGES => self::t('Paquetes de PHP'),
            self::GROUP_PHP => self::t('PHP'),
            self::GROUP_DATABASE => self::t('Base de datos'),
            self::GROUP_TASKS => self::t('Respaldos y tareas'),
            self::GROUP_FOLDERS => self::t('Carpetas'),
            self::GROUP_SECURITY => self::t('Seguridad'),
        ];
    }

    /**
     * @return array<int,array{group:string,label:string,value:string,state:string,origin:string,key:string}>
     */
    private static function frameworkRows(): array
    {
        $rows = [];
        $rows[] = self::row(self::GROUP_FRAMEWORK, self::t('Versión'), AppVersion::version(), self::STATE_INFO, 'AppVersion::version()', 'framework-version');
        $rows[] = self::row(self::GROUP_FRAMEWORK, self::t('Fecha de la versión'), AppVersion::date(), self::STATE_INFO, 'AppVersion::date()', 'framework-date');
        $commit = AppVersion::commit();
        $commitOrigin = AppVersion::commitSource() === AppVersion::SOURCE_STAMP ? AppVersion::STAMP_RELATIVE_PATH : '.git/HEAD';
        $rows[] = $commit !== null
            ? self::row(self::GROUP_FRAMEWORK, self::t('Commit'), $commit, self::STATE_INFO, "AppVersion::commit() ({$commitOrigin})", 'framework-commit')
            : self::row(self::GROUP_FRAMEWORK, self::t('Commit'), self::t('Sin commit conocido'), self::STATE_WARNING, 'AppVersion::commit()', 'framework-commit');

        $markPath = Distribution::root() . '/' . Distribution::MARK_FILE;
        if (Distribution::isDistribution()) {
            $mark = (string) @file_get_contents($markPath);
            $tag = preg_match('/^etiqueta: (.+)$/m', $mark, $tagMatch) === 1 ? trim($tagMatch[1]) : '';
            $markCommit = preg_match('/^commit: (.+)$/m', $mark, $commitMatch) === 1 ? trim($commitMatch[1]) : '';
            $rows[] = self::row(self::GROUP_FRAMEWORK, self::t('Distribución'), trim("{$tag} · {$markCommit}", ' ·'), self::STATE_INFO, Distribution::MARK_FILE, 'framework-distribution');
        } else {
            $rows[] = self::row(self::GROUP_FRAMEWORK, self::t('Distribución'), self::t('No es una distribución'), self::STATE_INFO, Distribution::MARK_FILE, 'framework-distribution');
        }

        $rows[] = self::row(
            self::GROUP_FRAMEWORK,
            self::t('Entorno'),
            AppEnvironment::isConfigured() ? AppEnvironment::get() : self::t('Sin declarar'),
            AppEnvironment::isConfigured() ? self::STATE_OK : self::STATE_WARNING,
            'AppEnvironment::get() (app/config/environment.php)',
            'framework-environment'
        );
        return $rows;
    }

    /**
     * @return array<int,array{group:string,label:string,value:string,state:string,origin:string,key:string}>
     */
    private static function packageRows(): array
    {
        $rows = [];
        foreach (InstalledPackages::required() as $package) {
            $value = sprintf(self::t('Pide %s · instalada %s'), $package['constraint'], $package['installed'] ? $package['version'] : '—')
                . ($package['license'] !== '' ? ' · ' . $package['license'] : '');
            $rows[] = self::row(
                self::GROUP_PACKAGES,
                InstalledPackages::displayName($package['name']),
                $value,
                $package['installed'] ? self::STATE_OK : self::STATE_MISSING,
                'composer.json, Composer\InstalledVersions, vendor/composer/installed.json',
                'package'
            );
        }
        return $rows;
    }

    /**
     * El estado de la fila «Versión de PHP»: aviso por debajo de la 8.5.13 (CVE-2026-128064).
     *
     * @param int $versionId Como PHP_VERSION_ID
     * @return string
     */
    public static function phpVersionState(int $versionId): string
    {
        return $versionId < 80513 ? self::STATE_WARNING : self::STATE_INFO;
    }

    /**
     * @param string[]|null $requiredExtensions
     * @return array<int,array{group:string,label:string,value:string,state:string,origin:string,key:string}>
     */
    private static function phpRows(?array $requiredExtensions): array
    {
        $require = InstalledPackages::requireList();
        $rows = [];
        $phpVersion = sprintf(self::t('%s (pide %s)'), PHP_VERSION, $require['php'] ?? '—');
        $phpState = self::phpVersionState(PHP_VERSION_ID);
        if ($phpState === self::STATE_WARNING) {
            $phpVersion .= ' · ' . self::t('Esta versión de PHP tiene un fallo de seguridad corregido en la 8.5.13: conviene actualizar el PHP del servidor.');
        }
        $rows[] = self::row(self::GROUP_PHP, self::t('Versión de PHP'), $phpVersion, $phpState, 'PHP_VERSION, PHP_VERSION_ID, composer.json', 'php-version');

        if ($requiredExtensions === null) {
            $requiredExtensions = [];
            foreach (array_keys($require) as $name) {
                if (str_starts_with($name, 'ext-')) {
                    $requiredExtensions[] = substr($name, 4);
                }
            }
        }
        foreach ($requiredExtensions as $extension) {
            $loaded = extension_loaded($extension);
            $rows[] = self::row(self::GROUP_PHP, "ext-{$extension}", $loaded ? self::t('Cargada') : self::t('No cargada'), $loaded ? self::STATE_OK : self::STATE_MISSING, "extension_loaded('{$extension}')", 'php-extension');
        }

        foreach (self::INI_SETTINGS as $setting) {
            $value = ini_get($setting);
            $rows[] = self::row(self::GROUP_PHP, $setting, $value === false ? '—' : $value, self::STATE_INFO, "ini_get('{$setting}')", 'php-ini');
        }

        $opcache = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $opcacheOn = is_array($opcache) && ($opcache['opcache_enabled'] ?? false) === true;
        $rows[] = self::row(self::GROUP_PHP, 'OPcache', $opcacheOn ? self::t('Activo') : self::t('Inactivo'), $opcacheOn ? self::STATE_OK : self::STATE_INFO, 'opcache_get_status()', 'php-opcache');
        $validates = (bool) ini_get('opcache.validate_timestamps');
        $rows[] = self::row(
            self::GROUP_PHP,
            self::t('OPcache revalida los archivos'),
            $validates ? sprintf(self::t('Sí, cada %s s'), (string) ini_get('opcache.revalidate_freq')) : self::t('No'),
            self::STATE_INFO,
            "ini_get('opcache.validate_timestamps'), ini_get('opcache.revalidate_freq')",
            'php-opcache-revalidate'
        );

        foreach (['ffmpeg' => FfmpegAudioAdapter::COMMON_PATHS_FFMPEG, 'ffprobe' => FfmpegAudioAdapter::COMMON_PATHS_FFPROBE] as $binary => $paths) {
            //Con open_basedir, una ruta de fuera avisaría al mirarla: se miran solo las de dentro, y sin ninguna no aplica.
            $reachable = array_values(array_filter($paths, fn(string $path): bool => path_within_open_basedir($path)));
            if ($reachable === []) {
                $rows[] = self::row(self::GROUP_PHP, $binary, self::t('No aplicable: open_basedir no deja mirar sus rutas'), self::STATE_INFO, 'FfmpegAudioAdapter::COMMON_PATHS_* · open_basedir', 'php-binary');
                continue;
            }
            $found = FfmpegAudioAdapter::findBinary($reachable) !== null;
            $rows[] = self::row(self::GROUP_PHP, $binary, $found ? self::t('Instalado') : self::t('No encontrado'), $found ? self::STATE_OK : self::STATE_WARNING, 'FfmpegAudioAdapter::findBinary()', 'php-binary');
        }
        return $rows;
    }

    /**
     * @return array<int,array{group:string,label:string,value:string,state:string,origin:string,key:string}>
     */
    private static function databaseRows(): array
    {
        $rows = [];
        $database = null;
        try {
            $database = (new \PiecesPHP\Core\BaseModel())->getDatabase();
        } catch (\Throwable) {
            $database = null;
        }
        if ($database === null) {
            return [self::row(self::GROUP_DATABASE, self::t('Conexión'), self::t('Sin conexión'), self::STATE_MISSING, 'BaseModel::getDatabase()', 'database-connection')];
        }

        $version = (string) $database->query('SELECT VERSION()')->fetchColumn();
        $rows[] = self::row(self::GROUP_DATABASE, self::t('Motor y versión'), $version, self::STATE_INFO, 'SELECT VERSION()', 'database-engine');

        $config = get_config('database');
        $charset = is_array($config) && isset($config['default']['charset']) && is_string($config['default']['charset']) ? $config['default']['charset'] : '—';
        $rows[] = self::row(self::GROUP_DATABASE, self::t('Juego de caracteres de la conexión'), $charset, self::STATE_INFO, "\$config['database']['default']['charset']", 'database-charset-connection');
        $schemaCharset = (string) $database->query('SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()')->fetchColumn();
        $rows[] = self::row(self::GROUP_DATABASE, self::t('Juego de caracteres de la base'), $schemaCharset !== '' ? $schemaCharset : '—', self::STATE_INFO, 'information_schema.SCHEMATA', 'database-charset-schema');

        $tables = SettingsController::databaseTables();
        $rows[] = self::row(self::GROUP_DATABASE, self::t('Tablas'), (string) count($tables), self::STATE_INFO, 'SettingsController::databaseTables()', 'database-tables');

        //Las que declara un mapper de src/app/classes y la base no tiene: el mismo descubrimiento que scheme-create.
        $declared = [];
        foreach (SchemeSqlTask::discover('all')['creators'] as $creator) {
            $declared[$creator->getTable()] = true;
        }
        $missing = self::missingDeclaredTables(array_keys($declared), $tables, self::databaseViews());
        $rows[] = self::row(
            self::GROUP_DATABASE,
            self::t('Tablas declaradas que la base no tiene'),
            count($missing) > 0 ? implode(', ', $missing) : sprintf(self::t('Ninguna, de %d declaradas'), count($declared)),
            count($missing) > 0 ? self::STATE_WARNING : self::STATE_OK,
            'SchemeSqlTask::discover(\'all\') (scheme-create)',
            'database-missing-tables'
        );
        return $rows;
    }

    /**
     * Las tablas declaradas que la base no tiene ni como tabla ni como vista (un proyecto puede sustituir una tabla por una
     * vista: cuenta como existente), en orden. Pura.
     *
     * @param string[] $declared
     * @param string[] $tables
     * @param string[] $views
     * @return string[]
     */
    public static function missingDeclaredTables(array $declared, array $tables, array $views): array
    {
        $missing = array_values(array_diff($declared, $tables, $views));
        sort($missing);
        return $missing;
    }

    /**
     * Las vistas de la base de la instalación (SettingsController::databaseTables() da solo las tablas).
     *
     * @return string[]
     */
    public static function databaseViews(): array
    {
        $database = (new \PiecesPHP\Core\BaseModel())->getDatabase();
        if ($database === null) {
            return [];
        }
        return array_map('strval', $database->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW'")->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * El aviso de respaldos que aún llevan el nombre de antes, o null si no queda ninguno. Solo la cuenta: nunca los
     * nombres.
     *
     * @param string $directory La carpeta de los respaldos; las pruebas pasan una temporal.
     * @return array{group:string,label:string,value:string,state:string,origin:string,key:string}|null
     */
    public static function legacyBackupsRow(string $directory): ?array
    {
        $count = count(BackupRotation::legacyNamesIn($directory));
        if ($count === 0) {
            return null;
        }
        return self::row(
            self::GROUP_TASKS,
            self::t('Respaldos con el nombre antiguo'),
            sprintf(self::t('%d respaldo(s)'), $count),
            self::STATE_WARNING,
            'BackupRotation::legacyNamesIn()',
            'backup-legacy-names'
        );
    }

    /**
     * @return array<int,array{group:string,label:string,value:string,state:string,origin:string,key:string}>
     */
    private static function taskRows(): array
    {
        $rows = [];
        $backups = SettingsController::backupStatus();
        $rows[] = $backups['latest'] !== null
            ? self::row(self::GROUP_TASKS, self::t('Último respaldo'), $backups['latest']->format('d-m-Y H:i'), self::STATE_OK, 'SettingsController::backupStatus()', 'backup-last')
            : self::row(self::GROUP_TASKS, self::t('Último respaldo'), self::t('Ninguno hecho por el sistema'), self::STATE_WARNING, 'SettingsController::backupStatus()', 'backup-last');
        $rows[] = self::row(
            self::GROUP_TASKS,
            self::t('Siguiente respaldo'),
            $backups['due'] ? self::t('Toca ya') : ($backups['next'] !== null ? $backups['next']->format('d-m-Y H:i') : '—'),
            self::STATE_INFO,
            'SettingsController::backupStatus()',
            'backup-next'
        );
        $legacyBackups = self::legacyBackupsRow(BackupPolicy::dumpsDirectory());
        if ($legacyBackups !== null) {
            $rows[] = $legacyBackups;
        }

        $latest = SystemStatusController::registeredRuns(TaskRunMapper::latestByTask());
        foreach (CronJobTask::getCronJobs() as $task) {
            $name = $task->getName();
            if (!isset($latest[$name])) {
                $rows[] = self::row(self::GROUP_TASKS, SystemStatusController::taskDisplayName($name), self::t('Sin ejecuciones anotadas'), self::STATE_WARNING, 'TaskRunMapper::latestByTask()', 'task-run');
                continue;
            }
            $run = $latest[$name];
            $rows[] = self::row(
                self::GROUP_TASKS,
                SystemStatusController::taskDisplayName($name),
                self::taskRunText($run['status'], $run['startedAt']),
                in_array($run['status'], [CronJobTask::STATUS_FAILED, CronJobTask::STATUS_NO_STATE], true) ? self::STATE_WARNING : self::STATE_OK,
                'TaskRunMapper::latestByTask()',
                'task-run'
            );
        }
        return $rows;
    }

    /**
     * Cómo acabó una tarea y cuándo, en el idioma del panel. Un estado que no se conoce sale como viene.
     *
     * @param string $status Una de CronJobTask::STATUS_*
     * @param string $startedAt
     * @return string
     */
    public static function taskRunText(string $status, string $startedAt): string
    {
        $at = strtotime($startedAt);
        return (SystemStatusController::taskRunStatusLabels()[$status][1] ?? $status) . ($at !== false ? ' · ' . date('d-m-Y H:i', $at) : '');
    }

    /**
     * @return array<int,array{group:string,label:string,value:string,state:string,origin:string,key:string}>
     */
    private static function folderRows(): array
    {
        $rows = [];
        foreach (self::writableDirs() as $relative) {
            $path = basepath($relative);
            $exists = is_dir($path);
            $writable = $exists && is_writable($path);
            $rows[] = self::row(
                self::GROUP_FOLDERS,
                $relative,
                $writable ? self::t('Escribible') : ($exists ? self::t('No escribible') : self::t('No existe')),
                $writable ? self::STATE_OK : self::STATE_MISSING,
                'is_writable() · ' . self::WRITABLE_DIRS_FILE,
                'folder-writable'
            );
        }
        $siteCache = self::publicSiteCacheRow(PublicSite::activeSite(), PublicSite::cacheDirectory());
        if ($siteCache !== null) {
            $rows[] = $siteCache;
        }
        $private = self::privatePathsRow(basepath(''), self::webUser());
        if ($private !== null) {
            $rows[] = $private;
        }
        //La carpeta de claves, la que usa el framework (AppKeyring::directory(): secure-keys/ o private/secure-keys/, y
        //solo dentro de open_basedir): «Falta» solo si no hay ninguna. Se mira si se puede escribir, nunca su contenido.
        $keys = AppKeyring::directory();
        $label = self::keysLabel($keys, dirname(rtrim(str_replace('\\', '/', basepath('')), '/')));
        $writable = $keys !== null && is_writable($keys);
        $rows[] = self::row(
            self::GROUP_FOLDERS,
            $label,
            $keys === null ? self::t('Falta') : ($writable ? self::t('Escribible') : self::t('No escribible')),
            $keys !== null && $writable ? self::STATE_OK : self::STATE_MISSING,
            'AppKeyring::directory() · is_writable()',
            'folder-keys'
        );
        $unusable = self::unusableErrorLogs(basepath('app/logs'));
        $rows[] = self::row(
            self::GROUP_FOLDERS,
            self::t('Registros de errores'),
            $unusable === [] ? self::t('Escribibles') : implode(' ', array_map(fn(string $file, string $reason): string => sprintf($reason, 'app/logs/' . $file), array_keys($unusable), $unusable)),
            $unusable === [] ? self::STATE_OK : self::STATE_MISSING,
            'is_link() · is_writable() · app/logs',
            'folder-error-logs'
        );
        return $rows;
    }

    /**
     * Si se pueden guardar las páginas ya preparadas del sitio por marcas: sin eso, la que falte no se sirve (sale la del framework o un 404).
     * Si la carpeta aún no existe, se mira dónde se crearía. Null sin sitio en uso.
     *
     * @param string|null $site
     * @param string $cacheDirectory Absoluta, sin barra final
     * @return array{group:string,label:string,value:string,state:string,origin:string,key:string}|null
     */
    public static function publicSiteCacheRow(?string $site, string $cacheDirectory): ?array
    {
        if ($site === null) {
            return null;
        }
        $directory = "{$cacheDirectory}/{$site}";
        $existing = $directory;
        clearstatcache();
        while (!file_exists($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }
        //Un enlace en su sitio no se sigue: SiteRenderer no guarda en él.
        $isWritable = !is_link($directory) && is_dir($existing) && is_writable($existing);
        return self::row(
            self::GROUP_FOLDERS,
            self::t('Caché del sitio público'),
            $isWritable ? self::t('Escribible') : self::t('No escribible: las páginas del diseño que falten por preparar no se ven, y en su lugar sale la del framework o un 404'),
            $isWritable ? self::STATE_OK : self::STATE_MISSING,
            'is_writable() · ' . PublicSite::CACHE_DIRECTORY . "/{$site}",
            'folder-public-site-cache'
        );
    }

    /**
     * Los registros de errores, y sus carpetas, que no se pueden usar. Uno que falta no cuenta: se crea con el siguiente error.
     *
     * @param string $directory
     * @return array<string,string> El motivo, con %s para la ruta, por nombre de archivo o de carpeta
     */
    public static function unusableErrorLogs(string $directory): array
    {
        $unusable = [];
        $folders = [GenericHandler::DIRECTORY_ROTATED, GenericHandler::DIRECTORY_TRACES, GenericHandler::DIRECTORY_SOFT];
        foreach ([GenericHandler::FILE_ENTRIES, GenericHandler::FILE_PLAIN, GenericHandler::FILE_UNIQUE, 'deprecations.log', ...$folders] as $file) {
            $path = $directory . '/' . $file;
            clearstatcache(true, $path);
            if (is_link($path)) {
                $unusable[$file] = self::t('%s es un enlace: no se escribe en él. Quítalo.');
            } elseif (file_exists($path) && ((in_array($file, $folders, true) ? !is_dir($path) : !is_file($path)) || !is_readable($path) || !is_writable($path))) {
                $unusable[$file] = self::t('En %s no se puede leer y escribir.');
            }
        }
        return $unusable;
    }

    /**
     * El usuario con el que corre la web: el de este proceso si es ella; en la terminal, el de su marca. Null, no se sabe.
     *
     * @return int|null
     */
    private static function webUser(): ?int
    {
        if (!in_array(\PHP_SAPI, ['cli', 'cli-server'], true)) {
            return function_exists('posix_geteuid') ? posix_geteuid() : null;
        }
        return WebProcessMark::read(basepath(Config::WEB_PROCESS_MARKER))['uid'] ?? null;
    }

    /**
     * Si algo de private-paths.txt lo puede leer otro usuario del servidor. También cuenta un grupo que no sea el de la web ni
     * el del dueño: suele ser el del servidor de los estáticos. Si no se sabe con quién corre la web, no se da por bueno.
     * Sin lista, o vacía, avisa. Null si no hay nada de ella o el sistema no tiene esos permisos (Windows).
     *
     * @param string $appDirectory La carpeta de la aplicación
     * @param int|null $webUser webUser()
     * @return array{group:string,label:string,value:string,state:string,origin:string,key:string}|null
     */
    public static function privatePathsRow(string $appDirectory, ?int $webUser): ?array
    {
        if (\DIRECTORY_SEPARATOR !== '/') {
            return null;
        }
        $appDirectory = rtrim(str_replace('\\', '/', $appDirectory), '/');
        $list = $appDirectory . '/' . self::PRIVATE_PATHS_FILE;
        $paths = self::listedPaths($list);
        if ($paths === []) {
            return self::privateRow(sprintf(is_file($list) ? self::t('%s está vacía: no se cierra nada') : self::t('Falta %s: el guion de permisos no puede cerrar nada'), self::PRIVATE_PATHS_FILE), self::STATE_WARNING);
        }
        $webGroup = self::primaryGroup($webUser);
        $open = [];
        $unknown = [];
        $seen = 0;
        foreach ($paths as $relative) {
            $relative = str_starts_with($relative, self::ONLY_CLOSE) ? ltrim(substr($relative, strlen(self::ONLY_CLOSE))) : $relative;
            $path = $appDirectory . '/' . $relative;
            clearstatcache(true, $path);
            $mode = @fileperms($path);
            if ($mode === false) {
                continue;
            }
            $seen++;
            //En una carpeta, entrar basta para leer un archivo del que se sepa el nombre.
            $readable = is_dir($path) ? 0005 : 0004;
            $byGroup = ($mode & ($readable << 3)) !== 0 && !in_array(@filegroup($path), [$webGroup, self::primaryGroup(@fileowner($path))], true);
            if (($mode & $readable) !== 0 || ($byGroup && $webGroup !== null)) {
                $open[] = $relative;
            } elseif ($byGroup) {
                $unknown[] = $relative;
            }
        }
        if ($seen === 0) {
            return null;
        }
        if ($open !== []) {
            return self::privateRow(sprintf(self::t('Los pueden leer otros usuarios del servidor: %s'), implode(', ', $open)), self::STATE_WARNING);
        }
        return $unknown === []
            ? self::privateRow(self::t('Cerrados a los demás usuarios'), self::STATE_OK)
            : self::privateRow(sprintf(self::t('Los puede leer su grupo, y no se sabe si es el de la web (abre el sitio y vuelve a mirar): %s'), implode(', ', $unknown)), self::STATE_INFO);
    }

    /**
     * @param string $value
     * @param string $state STATE_*
     * @return array{group:string,label:string,value:string,state:string,origin:string,key:string}
     */
    private static function privateRow(string $value, string $state): array
    {
        return self::row(self::GROUP_FOLDERS, self::t('Carpetas y archivos privados'), $value, $state, 'fileperms() · ' . self::PRIVATE_PATHS_FILE, 'folder-private');
    }

    /**
     * @param int|false|null $user
     * @return int|null El grupo principal de esa cuenta; null si no se sabe
     */
    private static function primaryGroup(int|false|null $user): ?int
    {
        return is_int($user) && function_exists('posix_getpwuid') ? (posix_getpwuid($user)['gid'] ?? null) : null;
    }

    /**
     * Cómo se lanza el guion de permisos de esta instalación, sin rutas del servidor.
     *
     * @return string
     */
    private static function permissionsAdvice(): string
    {
        return sprintf(InstallationCommands::permissionsNeedRoot()
            ? self::t('Ejecuta, como root, el guion de permisos del paquete de la versión, descomprimido fuera del sitio (%s; con --help dice cómo). No uses el del sitio ni una copia suya: quien controle el sitio pudo cambiarlo.')
            : self::t('Ejecuta el guion de permisos, con la cuenta dueña del sitio y no como root (%s; con --help dice cómo).'), InstallationCommands::ROOT_PERMISSIONS);
    }

    /**
     * Los archivos privados de carpetas protegidas que siguen con su nombre público, solo contados. No lanza.
     *
     * @param (callable():array{0: array<int, array{module: string, directory: string, public: bool, recursive?: bool}>, 1: array<int, array{module: string, directory: string}>, 2: array<string, int>, 3: string[]})|null $inventory Otro que StaticsProtectMigrateTask::inventory(): solo para las suites
     * @param bool|null $publicationsEnabled El de StaticsProtectMigrateTask::inventory(); otro que null, solo para las suites
     * @return array{exposed:int,legacy:int,incomplete:bool,failed:bool,skipped:int} `legacy`, los que están tras el .htaccess antiguo; `failed`, no se supo ni qué mirar
     */
    public static function unmigratedPrivateFilesStatus(?callable $inventory = null, ?bool $publicationsEnabled = null): array
    {
        $status = ['exposed' => 0, 'legacy' => 0, 'incomplete' => false, 'failed' => false, 'skipped' => 0];
        try {
            [$folders, $roots, , $skipped] = $inventory !== null ? $inventory() : StaticsProtectMigrateTask::inventory($publicationsEnabled, true); //@pcsphp-llama \Terminal\Tasks\StaticsProtectMigrateTask::inventory
            $status['skipped'] = count($skipped);
            //Con el módulo apagado y sin que el proyecto la proteja, el inventario ni la nombra: si guarda algo con nombre público, no se revisó.
            $publications = realpath(append_to_path_system((string) get_config('upload_dir'), PublicationsController::UPLOAD_DIR));
            if ($skipped === [] && $publications !== false && !in_array($publications, array_column($roots, 'directory'), true)) {
                $left = self::countPublicNames($publications, true, []);
                $status['skipped'] = $left['files'] > 0 || $left['incomplete'] ? 1 : 0;
            }
            $legacyRoots = array_filter($roots, fn(array $root): bool => self::hasRewriteHtaccess($root['directory']));
            $own = array_fill_keys(array_column($folders, 'directory'), true);
            foreach ($folders as $folder) {
                if ($folder['public']) {
                    continue;
                }
                $count = self::countPublicNames($folder['directory'], $folder['recursive'] ?? true, $own);
                $isLegacy = array_any($legacyRoots, fn(array $root): bool => str_starts_with($folder['directory'] . \DIRECTORY_SEPARATOR, $root['directory'] . \DIRECTORY_SEPARATOR));
                $status[$isLegacy ? 'legacy' : 'exposed'] += $count['files'];
                $status['incomplete'] = $status['incomplete'] || $count['incomplete'];
            }
        } catch (\Throwable $e) {
            //Sin la base no se sabe qué es privado, y eso no es «Ninguno»; el motivo, solo en el registro de errores, una entrada al día.
            GenericHandler::logSoft($e, 'log_soft_error');
            $status['incomplete'] = $status['failed'] = true;
        }
        return $status;
    }

    /**
     * @param (callable():array{0: array<int, array{module: string, directory: string, public: bool, recursive?: bool}>, 1: array<int, array{module: string, directory: string}>, 2: array<string, int>, 3: string[]})|null $inventory El de unmigratedPrivateFilesStatus()
     * @param bool|null $publicationsEnabled El de unmigratedPrivateFilesStatus()
     * @return array{group:string,label:string,value:string,state:string,origin:string,key:string}
     */
    public static function unmigratedPrivateFilesRow(?callable $inventory = null, ?bool $publicationsEnabled = null): array
    {
        $status = self::unmigratedPrivateFilesStatus($inventory, $publicationsEnabled);
        $parts = self::unmigratedPrivateFilesCounts($status);
        if ($status['incomplete']) {
            $parts[] = $status['failed'] ? self::t('No se pudo revisar') : self::t('No se pudo revisar todo');
        }
        $pending = $parts !== [];
        if ($status['skipped'] > 0) {
            $parts[] = self::t('Sin revisar la carpeta de Publicaciones: su módulo está apagado');
        }
        $state = match (true) {
            $pending => self::STATE_WARNING,
            $status['skipped'] > 0 => self::STATE_INFO,
            default => self::STATE_OK,
        };
        return self::row(self::GROUP_SECURITY, self::t('Archivos privados sin migrar'), $parts === [] ? self::t('Ninguno') : implode(' · ', $parts), $state, 'StaticsProtectMigrateTask::inventory() · ProtectedUploads::suffix()', 'security-unmigrated-private-files');
    }

    /**
     * Los dos grupos, ya escritos, y solo los que tienen alguno: los mismos textos en la fila y en el aviso.
     *
     * @param array{exposed:int,legacy:int,incomplete:bool,failed:bool,skipped:int} $status
     * @return string[]
     */
    public static function unmigratedPrivateFilesCounts(array $status): array
    {
        $counts = [];
        if ($status['exposed'] > 0) {
            $counts[] = sprintf(self::t('Ya se entregan sin sesión: %d'), $status['exposed']);
        }
        if ($status['legacy'] > 0) {
            $counts[] = sprintf(self::t('Dependen de la protección antigua (.htaccess), que nginx no lee: %d'), $status['legacy']);
        }
        return $counts;
    }

    /**
     * Si la carpeta conserva, tal cual, el .htaccess de «reescribir todo» que escribía protect(): uno distinto no protege.
     *
     * @param string $directory
     * @return bool
     */
    private static function hasRewriteHtaccess(string $directory): bool
    {
        $htaccess = $directory . \DIRECTORY_SEPARATOR . '.htaccess';
        return is_file($htaccess) && @file_get_contents($htaccess) === ProtectFileMiddleware::rewriteHtaccessContent($directory);
    }

    /**
     * Cuántos archivos llevan su nombre público, los que ve ProtectedUploads::listFiles() sin guardar sus rutas, y si algo no se pudo mirar.
     *
     * @param string $directory
     * @param bool $recursive Con sus subcarpetas o solo los archivos de la carpeta
     * @param array<string,bool> $own Las carpetas del inventario, por ruta: cada una se cuenta en su turno, no dentro de otra
     * @return array{files:int,incomplete:bool}
     */
    private static function countPublicNames(string $directory, bool $recursive, array $own): array
    {
        $suffix = ProtectedUploads::suffix();
        $files = 0;
        $incomplete = false;
        $pending = [$directory];
        while ($pending !== []) {
            $current = array_pop($pending);
            if (!is_dir($current)) {
                continue;
            }
            //Si no se puede atravesar, is_file() dice que no a todo y daría cero sin fallar; en Windows no existe ese permiso.
            if (!is_readable($current) || (\DIRECTORY_SEPARATOR === '/' && !is_executable($current))) {
                $incomplete = true;
                continue;
            }
            try {
                foreach (new \FilesystemIterator($current, \FilesystemIterator::SKIP_DOTS) as $item) {
                    if (!$item instanceof \SplFileInfo) {
                        continue;
                    }
                    if ($item->isDir()) {
                        if (!$recursive || isset($own[$item->getPathname()])) {
                            continue;
                        }
                        //La migración no entra en un enlace a una carpeta y el servidor web sí: queda sin revisar.
                        if ($item->isLink()) {
                            $incomplete = true;
                        } else {
                            $pending[] = $item->getPathname();
                        }
                    } elseif ($item->isFile() && !str_starts_with($item->getFilename(), '.') && !str_ends_with($item->getFilename(), $suffix)) {
                        $files++;
                    }
                }
            } catch (\Throwable $e) {
                //La que falla a medias no esconde la cuenta de las demás.
                GenericHandler::logSoft($e, 'log_soft_error');
                $incomplete = true;
            }
        }
        return ['files' => $files, 'incomplete' => $incomplete];
    }

    /**
     * PHP apagado en las carpetas de subidas (P319), la lista de dominios permitidos y el entorno.
     *
     * @return array<int,array{group:string,label:string,value:string,state:string,origin:string,key:string}>
     */
    private static function securityRows(): array
    {
        $rows = [];
        //El .htaccess solo lo lee Apache; con otro servidor (o en la terminal, sin servidor) lo que manda es su configuración.
        $software = $_SERVER['SERVER_SOFTWARE'] ?? null;
        $isApache = is_string($software) && str_contains($software, 'Apache');
        $uploads = get_config('upload_dir');
        //Las dos que protege writeDenyHtaccess() (app/core/extensions/protected-files.php).
        $directories = [is_string($uploads) ? $uploads : basepath('statics/uploads'), basepath('statics/filemanager')];
        foreach ($directories as $directory) {
            //Relativa a src/: nunca una ruta absoluta del servidor (P179).
            $relative = ltrim(str_replace('\\', '/', mb_substr($directory, mb_strlen(rtrim(basepath(''), '/\\')))), '/');
            $label = sprintf(self::t('PHP en %s'), $relative);
            $origin = 'ProtectedUploads::writeDenyHtaccess()';
            if (!$isApache) {
                $rows[] = self::row(self::GROUP_SECURITY, $label, self::t('Depende del servidor: mira la guía de nginx'), self::STATE_INFO, $origin, 'security-uploads-php');
                continue;
            }
            if (!is_dir($directory)) {
                $rows[] = self::row(self::GROUP_SECURITY, $label, self::t('La carpeta no existe'), self::STATE_INFO, $origin, 'security-uploads-php');
                continue;
            }
            $htaccess = rtrim($directory, '/\\') . \DIRECTORY_SEPARATOR . '.htaccess';
            $content = is_file($htaccess) ? @file_get_contents($htaccess) : false;
            $reason = match (true) {
                !is_string($content) => self::t('Sin .htaccess'),
                !str_starts_with($content, ProtectedUploads::DENY_HTACCESS_MARK) => self::t('El .htaccess no es del sistema'),
                !str_contains($content, ProtectedUploads::denyServerScriptsBlock()) => self::t('Sin el bloque que niega PHP'),
                default => null,
            };
            $rows[] = self::row(self::GROUP_SECURITY, $label, $reason ?? self::t('Apagado'), $reason === null ? self::STATE_OK : self::STATE_WARNING, $origin, 'security-uploads-php');
        }

        $allowed = get_config('allowed_hosts');
        $origin = "\$config['allowed_hosts']";
        if (!SystemStatusRoutes::allowedHostsMissing($allowed)) {
            $hosts = array_filter(is_array($allowed) ? $allowed : [], fn($host): bool => is_string($host) && trim($host) !== '');
            $rows[] = self::row(self::GROUP_SECURITY, self::t('Dominios permitidos'), implode(', ', $hosts), self::STATE_OK, $origin, 'security-allowed-hosts');
        } else {
            $rows[] = self::row(self::GROUP_SECURITY, self::t('Dominios permitidos'), self::t('Vacía: cualquier dominio'), is_local() ? self::STATE_INFO : self::STATE_WARNING, $origin, 'security-allowed-hosts');
        }

        //Un .php en la carpeta de traducciones que escribe la web ya no se carga (ADR 0094): se dice cuál y adónde va.
        $legacyTranslations = ProjectTranslations::legacyFiles();
        $rows[] = self::row(
            self::GROUP_SECURITY,
            self::t('Traducciones en PHP en la carpeta que escribe la web'),
            $legacyTranslations === [] ? self::t('Ninguna') : implode(' ', array_map(fn(string $file): string => ProjectTranslations::legacyMessage($file), $legacyTranslations)),
            $legacyTranslations === [] ? self::STATE_OK : self::STATE_WARNING,
            'ProjectTranslations::legacyFiles() · ' . ProjectTranslations::LEGACY_DIRECTORY,
            'security-legacy-translations'
        );

        $protectedStatus = ServerDelegatedLinks::protectedStatus();
        $protectedLinks = count($protectedStatus['links']);
        $protectedValue = match (true) {
            $protectedStatus['unreadable'] === 0 => $protectedLinks === 0 ? self::t('Ninguno') : (string) $protectedLinks,
            $protectedLinks === 0 => self::t('No se pudo revisar'),
            default => sprintf(self::t('%d, y no se pudo revisar todo'), $protectedLinks),
        };
        $rows[] = self::row(
            self::GROUP_SECURITY,
            self::t('Accesos directos hacia carpetas protegidas'),
            $protectedValue,
            $protectedLinks === 0 && $protectedStatus['unreadable'] === 0 ? self::STATE_OK : self::STATE_WARNING,
            'ServerDelegatedLinks::protectedStatus() · ' . ServerDelegatedLinks::RELATIVE_ROOT,
            'security-protected-links'
        );
        $rows[] = self::unmigratedPrivateFilesRow();
        $rows[] = self::privateFilesProbeRow(PrivateFilesProbe::result());

        $isLocal = AppEnvironment::get() === AppEnvironment::LOCAL;
        $rows[] = AppEnvironment::isConfigured()
            ? self::row(self::GROUP_SECURITY, self::t('Entorno'), $isLocal ? self::t('Local') : self::t('Producción'), self::STATE_INFO, 'AppEnvironment · ' . AppEnvironment::FILE_RELATIVE_PATH, 'security-environment')
            : self::row(self::GROUP_SECURITY, self::t('Entorno'), self::t('Producción (sin environment.php)'), self::STATE_WARNING, 'AppEnvironment · ' . AppEnvironment::FILE_RELATIVE_PATH, 'security-environment');
        return $rows;
    }

    /**
     * Lo que dio la última comprobación de los archivos privados (PrivateFilesProbe). Pura.
     *
     * @param array{at:string,canary:bool,moved:bool,verdicts:array<string,array<string,string>>,skipped:array<string,string>,exposed:array<string,string[]>,exposedAt:string|null}|null $result PrivateFilesProbe::result()
     * @return array{group:string,label:string,value:string,state:string,origin:string,key:string}
     */
    public static function privateFilesProbeRow(?array $result): array
    {
        [$value, $state] = $result === null ? [self::t('Sin comprobar'), self::STATE_INFO] : self::privateFilesProbeValue($result);
        return self::row(self::GROUP_SECURITY, self::t('Archivos privados desde la web'), $value, $state, 'PrivateFilesProbe::result()', self::PRIVATE_FILES_PROBE);
    }

    /**
     * @param array{at:string,canary:bool,moved:bool,verdicts:array<string,array<string,string>>,skipped:array<string,string>,exposed:array<string,string[]>,exposedAt:string|null} $result
     * @return array{0:string,1:string} El texto y su STATE_*
     */
    private static function privateFilesProbeValue(array $result): array
    {
        $date = self::probeDate($result['at']);
        if ($result['moved']) {
            return [self::privateFilesProbeMoved($result), self::STATE_WARNING];
        }
        //Qué quedó sin saberse, para decirlo también en rojo. Sin el estático de control no se enumera: no se sabe de ninguna.
        $unanswered = PrivateFilesProbe::withVerdict($result['verdicts'], PrivateFilesProbe::UNCHECKED);
        $pending = PrivateFilesProbe::withVerdict($result['verdicts'], PrivateFilesProbe::PENDING);
        $unwritable = array_keys($result['skipped'], PrivateFilesProbe::SKIPPED_UNWRITABLE, true);
        $gaps = [];
        if ($result['canary'] && $unanswered !== []) {
            $gaps[] = sprintf(self::t('Sin respuesta clara de: %s.'), PrivateFilesProbe::listText($unanswered));
        }
        if ($unwritable !== []) {
            $gaps[] = sprintf(self::t('No se pudo probar en %s: el servidor web no puede escribir ahí.'), self::probeFolders($unwritable));
        }
        if ($pending !== []) {
            $gaps[] = sprintf(self::t('Falta comprobar %s, que esta versión también guarda.'), PrivateFilesProbe::listText($pending));
        }
        if ($result['exposed'] !== []) {
            $texts = [sprintf(self::t('Se descargan: %s (comprobado el %s).'), PrivateFilesProbe::listText($result['exposed']), self::probeDate($result['exposedAt'])), self::privateFilesProbeFix()];
            if ($result['exposedAt'] !== $result['at']) {
                $texts[] = sprintf(self::t('La última comprobación (%s) no terminó.'), $date);
            }
            return [implode(' ', [...$texts, ...$gaps]), self::STATE_MISSING];
        }
        if (!$result['canary']) {
            return [implode(' ', [sprintf(self::t('No se pudo comprobar (%s): no llegó ni un archivo público del sitio.'), $date), ...$gaps]), self::STATE_WARNING];
        }
        if ($gaps !== []) {
            return [implode(' ', [sprintf(self::t('No se pudo comprobar del todo (%s).'), $date), ...$gaps]), self::STATE_WARNING];
        }
        $missing = array_keys($result['skipped'], PrivateFilesProbe::SKIPPED_MISSING, true);
        return [
            sprintf(self::t('Protegido (comprobado el %s)'), $date) . ($missing !== [] ? ' · ' . sprintf(self::t('No existe: %s'), self::probeFolders($missing)) : ''),
            self::STATE_OK,
        ];
    }

    /**
     * Lo que se descargaba antes de cambiar de servidor o de carpeta, lo mismo en la fila y en el aviso.
     *
     * @param array{exposed:array<string,string[]>,exposedAt:string|null,...} $result
     * @return string
     */
    public static function privateFilesProbeMoved(array $result): string
    {
        return sprintf(self::t('El %s se descargaban: %s. Desde entonces la instalación cambió de servidor o de carpeta: vuelve a comprobar.'), self::probeDate($result['exposedAt']), PrivateFilesProbe::listText($result['exposed']));
    }

    /**
     * @param string[] $folders
     * @return string
     */
    private static function probeFolders(array $folders): string
    {
        return implode(', ', array_map(fn (string $folder): string => "{$folder}/", $folders));
    }

    /**
     * @param string|null $at Y-m-d H:i:s
     * @return string
     */
    private static function probeDate(?string $at): string
    {
        return date('d-m-Y H:i', (int) strtotime((string) $at));
    }

    /**
     * Cómo se arregla, lo mismo en la fila y en el aviso.
     *
     * @return string
     */
    public static function privateFilesProbeFix(): string
    {
        return self::t('Con un proxy delante (nginx), quita esas extensiones de las que sirve él solo; con Apache, haz que lea los .htaccess (AllowOverride All). Después, vuelve a comprobar.');
    }

    /**
     * Qué mide cada TIPO de fila, qué hacer si está mal y cuándo es una falsa alarma, por la clave de la fila. Cada texto
     * sale del código que calcula la fila (arriba, en este archivo).
     *
     * @return array<string,array{measures:string,ifWrong:string,falseAlarm:string}>
     */
    public static function explanations(): array
    {
        $none = self::t('Ninguna conocida.');
        $info = self::t('Es informativa: no pide nada.');
        $terminalPhp = self::t('El PHP de la terminal y el del servidor web pueden ser distintos (versión, extensiones, php.ini): esta fila mide el PHP que la calcula, el del servidor web si la ves en el panel o la exportas desde él.');
        return [
            'framework-version' => ['measures' => self::t('La versión del framework que corre esta instalación.'), 'ifWrong' => $info, 'falseAlarm' => $none],
            'framework-date' => ['measures' => self::t('La fecha de esa versión.'), 'ifWrong' => $info, 'falseAlarm' => $none],
            'framework-commit' => [
                'measures' => self::t('El commit del código, del sello de la distribución o de .git/HEAD.'),
                'ifWrong' => self::t('«Sin commit conocido»: no hay sello ni repositorio, así que no se sabe de qué commit viene el código. Despliega desde una distribución, que lleva el sello, o desde el repositorio.'),
                'falseAlarm' => self::t('Una copia subida a mano sin .git ni sello: el código puede estar bien; solo falta saber de dónde salió.'),
            ],
            'framework-distribution' => ['measures' => self::t('Si la instalación es una distribución (tiene su marca) y, si lo es, su etiqueta y su commit.'), 'ifWrong' => $info, 'falseAlarm' => $none],
            'framework-environment' => [
                'measures' => self::t('El entorno declarado en app/config/environment.php.'),
                'ifWrong' => self::t('«Sin declarar»: la instalación se trata como producción. Crea app/config/environment.php con su entorno.'),
                'falseAlarm' => $none,
            ],
            'package' => [
                'measures' => self::t('Cada paquete que pide composer.json: la versión que pide, la instalada y su licencia.'),
                'ifWrong' => self::t('«Falta»: el paquete no está instalado. Ejecuta composer install con el composer.json del proyecto.'),
                'falseAlarm' => $none,
            ],
            'php-version' => [
                'measures' => self::t('La versión de PHP y la que pide composer.json. Avisa por debajo de la 8.5.13, que corrige un fallo de seguridad.'),
                'ifWrong' => self::t('Actualiza el PHP del servidor a la 8.5.13 o posterior.'),
                'falseAlarm' => $terminalPhp,
            ],
            'php-extension' => [
                'measures' => self::t('Si cada extensión que pide composer.json (ext-*) está cargada en este PHP.'),
                'ifWrong' => self::t('Instala o activa la extensión en el PHP del servidor web y reinícialo.'),
                'falseAlarm' => self::t('La terminal y el servidor web cargan cada uno su php.ini: que una extensión esté en uno no dice que esté en el otro.'),
            ],
            'php-ini' => [
                'measures' => self::t('Un ajuste de PHP tal cual lo da ini_get(): la memoria, el tiempo de ejecución o el tamaño de las subidas.'),
                'ifWrong' => self::t('Es informativa: si las subidas fallan o las tareas se cortan, súbelo en el php.ini del servidor web.'),
                'falseAlarm' => self::t('La terminal y el servidor web leen cada uno su php.ini: el valor de uno no es el del otro.'),
            ],
            'php-opcache' => [
                'measures' => self::t('Si OPcache está activo en este PHP.'),
                'ifWrong' => self::t('Inactivo no es un error; en producción conviene activarlo.'),
                'falseAlarm' => self::t('En la terminal OPcache suele estar apagado (opcache.enable_cli): eso no dice nada del servidor web.'),
            ],
            'php-opcache-revalidate' => [
                'measures' => self::t('Si OPcache comprueba que los archivos cambiaron y cada cuántos segundos.'),
                'ifWrong' => self::t('Es informativa: con «No», un cambio en el código no se ve hasta reiniciar PHP o vaciar OPcache.'),
                'falseAlarm' => self::t('Justo después de desplegar, durante esos segundos se puede servir el código anterior.'),
            ],
            'php-binary' => [
                'measures' => self::t('Si ffmpeg y ffprobe están en alguna de sus rutas habituales (los usa el audio). Con open_basedir solo se miran las rutas permitidas.'),
                'ifWrong' => self::t('«No encontrado»: instálalo si usas las funciones de audio; si no, no hace falta.'),
                'falseAlarm' => self::t('Con open_basedir sin ninguna de esas rutas, la fila dice «No aplicable» en vez de buscar: no significa que falte. Y puede estar instalado en una ruta que no es de las habituales.'),
            ],
            'database-connection' => [
                'measures' => self::t('Si la aplicación se conecta a la base.'),
                'ifWrong' => self::t('Revisa la configuración de la base y que el servidor de base de datos esté encendido.'),
                'falseAlarm' => $none,
            ],
            'database-engine' => ['measures' => self::t('El motor y la versión de la base.'), 'ifWrong' => $info, 'falseAlarm' => $none],
            'database-charset-connection' => ['measures' => self::t('El juego de caracteres con el que se conecta la aplicación, de la configuración de la base.'), 'ifWrong' => self::t('Es informativa: utf8mb4 guarda cualquier carácter.'), 'falseAlarm' => $none],
            'database-charset-schema' => ['measures' => self::t('El juego de caracteres por omisión de la base.'), 'ifWrong' => self::t('Es informativa: utf8mb4 guarda cualquier carácter.'), 'falseAlarm' => $none],
            'database-tables' => ['measures' => self::t('Cuántas tablas tiene la base.'), 'ifWrong' => $info, 'falseAlarm' => $none],
            'database-missing-tables' => [
                'measures' => sprintf(self::t('Las tablas que declara algún mapper del código y la base no tiene ni como tabla ni como vista (el mismo descubrimiento que %s).'), InstallationCommands::actionWithoutPath('scheme-create')),
                'ifWrong' => sprintf(self::t('Crea esas tablas: aplica las actualizaciones de databases/actualizaciones/ o el SQL que genera %s.'), InstallationCommands::actionWithoutPath('scheme-create')),
                'falseAlarm' => self::t('Una vista con el nombre de la tabla cuenta como existente; no sale aquí.'),
            ],
            'backup-last' => [
                'measures' => self::t('Cuándo hizo el sistema el último respaldo.'),
                'ifWrong' => self::t('«Ninguno hecho por el sistema»: comprueba que la tarea de respaldos esté programada en el cron del servidor, o haz uno desde Respaldos.'),
                'falseAlarm' => self::t('Los respaldos hechos fuera de la aplicación (por ejemplo, desde el panel del servidor) no cuentan aquí.'),
            ],
            'backup-next' => ['measures' => self::t('Cuándo toca el siguiente respaldo.'), 'ifWrong' => $info, 'falseAlarm' => $none],
            'backup-legacy-names' => [
                'measures' => self::t('Cuántos respaldos de la carpeta de respaldos conservan el formato de nombre anterior, sin la parte aleatoria.'),
                'ifWrong' => sprintf(self::t('Se renombran solos tras el siguiente respaldo correcto, o con %s. Si el aviso sigue, comprueba que se pueda escribir en la carpeta de respaldos.'), InstallationCommands::actionWithoutPath('db-backup-rotate apply=yes')),
                'falseAlarm' => $none,
            ],
            'task-run' => [
                'measures' => self::t('La última ejecución anotada de cada tarea programada y su estado.'),
                'ifWrong' => self::t('Sin ejecuciones o con fallo: comprueba que el cron del servidor llame a las tareas y mira su registro en Tareas programadas.'),
                'falseAlarm' => self::t('En una instalación recién hecha, o con el cron recién configurado, todavía no hay ejecuciones.'),
            ],
            'folder-writable' => [
                'measures' => self::t('Si cada carpeta de app/config/writable-dirs.txt existe y PHP puede escribir en ella.'),
                'ifWrong' => self::permissionsAdvice() . ' ' . self::t('También crea las que falten.'),
                'falseAlarm' => self::t('La terminal y el servidor web corren con usuarios distintos: una carpeta puede ser escribible para uno y no para el otro. Lo que cuenta para la aplicación es lo que ve el servidor web, el que pinta el panel.'),
            ],
            'folder-public-site-cache' => [
                'measures' => self::t('Si PHP puede escribir en la carpeta donde guarda, ya preparadas, las páginas del sitio hecho con un diseño; o, si aún no existe, en la que la contendrá.'),
                'ifWrong' => self::permissionsAdvice(),
                'falseAlarm' => self::t('La terminal y el servidor web corren con usuarios distintos: una carpeta puede ser escribible para uno y no para el otro. Lo que cuenta para la aplicación es lo que ve el servidor web, el que pinta el panel.'),
            ],
            'folder-private' => [
                'measures' => self::t('Si algo de app/config/private-paths.txt (registros, caché, temporales, respaldos, la configuración de la base) lo puede leer otro usuario del servidor, como el del servidor de los estáticos.'),
                'ifWrong' => self::t('Si la lista falta o está vacía, reponla del paquete de la versión.') . ' ' . self::permissionsAdvice(),
                'falseAlarm' => self::t('Se miran los permisos de cada entrada, no si el servidor web llega a entregarla: puede que ya lo impida su configuración.'),
            ],
            'folder-keys' => [
                'measures' => self::t('La carpeta de claves que usa el framework (AppKeyring::directory()): secure-keys/ junto a la instalación o, si no está, private/secure-keys/, siempre dentro de open_basedir; y si se puede escribir en ella. Nunca su contenido.'),
                'ifWrong' => self::t('«Falta»: si la carpeta existe, open_basedir no la incluye: añádela a la configuración de PHP del sitio; si no existe, la crea el guion de permisos, o dice cómo. «No escribible»: la ajusta el guion de permisos.') . ' ' . self::permissionsAdvice(),
                'falseAlarm' => self::t('Que la carpeta sea la segunda (private/secure-keys/) no es un fallo: la fila enseña la que se usa. Y la terminal y el servidor web pueden tener open_basedir y usuarios distintos.'),
            ],
            'folder-error-logs' => [
                'measures' => self::t('Si el sistema puede usar los registros de errores de app/logs/ y sus carpetas (los rotados, las trazas y los contadores). Si en el sitio de uno hay un enlace, no lo usa.'),
                'ifWrong' => self::t('Mientras tanto, ahí no se anota nada, y sin la carpeta de los rotados el registro crece sin rotar. Si es un enlace, bórralo (el enlace, no su destino): se crea solo con el siguiente error. Si no se puede leer y escribir, da esos permisos al usuario del servidor web.'),
                'falseAlarm' => self::t('Que uno falte no es un fallo: todavía no hubo errores que anotar ahí. Y la terminal y el servidor web pueden correr con usuarios distintos.'),
            ],
            'security-uploads-php' => [
                'measures' => self::t('Si PHP está apagado en las carpetas de subidas por el .htaccess que escribe el sistema.'),
                'ifWrong' => self::t('Sin .htaccess, con uno que no es del sistema o sin el bloque que niega PHP: vuelve a generarlo, o configura el servidor para que no ejecute PHP en esas carpetas.'),
                'falseAlarm' => self::t('Con un servidor que no es Apache (nginx) o desde la terminal, el .htaccess no se lee y la fila dice «Depende del servidor»: manda su configuración.'),
            ],
            'security-allowed-hosts' => [
                'measures' => self::t('La lista de dominios permitidos de la configuración.'),
                'ifWrong' => self::t('Vacía en producción: la instalación responde con cualquier dominio. Añade los tuyos en la configuración.'),
                'falseAlarm' => self::t('En local, vacía es lo normal y sale como información.'),
            ],
            'security-environment' => [
                'measures' => self::t('Si la instalación está en local o en producción, según app/config/environment.php.'),
                'ifWrong' => self::t('Sin environment.php se trata como producción: créalo.'),
                'falseAlarm' => $none,
            ],
            'security-legacy-translations' => [
                'measures' => self::t('Si quedan archivos .php en app/lang/dynamic-translations/, la carpeta de traducciones que escribe el servidor web. Ya no se cargan: las traducciones de proyecto en PHP van en app/lang/project-translations/<idioma>/.'),
                'ifWrong' => self::t('Mueve cada archivo a la misma ruta dentro de app/lang/project-translations/ (con git mv si está versionado). Mientras tanto, sus textos se ven en el idioma por defecto.'),
                'falseAlarm' => $none,
            ],
            'security-protected-links' => [
                'measures' => self::t('Si queda algún acceso directo de statics/server-delegated hacia una carpeta protegida. El servidor web los entrega directamente, sin pasar por la aplicación.'),
                'ifWrong' => self::t('Bórralos con «Borrar todos los accesos directos», en Estado y cachés: se borra el acceso, nunca el archivo. Si alguno no se puede borrar, es de otro usuario del servidor: corrige el dueño o los permisos de statics/server-delegated.') . ' ' . self::t('Si dice que no se pudo revisar, el servidor web no puede leer statics/server-delegated o alguna de sus carpetas: corrige sus permisos.'),
                'falseAlarm' => self::t('Cuenta también los que hoy no llevan a ningún archivo, porque el archivo puede volver.'),
            ],
            'security-unmigrated-private-files' => [
                'measures' => self::t('Cuántos archivos privados de las carpetas protegidas siguen con su nombre público, sin el sufijo que los protege: pasa al proteger una carpeta que ya tenía archivos. Los que ya se entregan sin sesión los da el servidor web a quien tenga su dirección. Los que dependen de la protección antigua solo los guarda Apache, con el .htaccess de su carpeta.'),
                'ifWrong' => sprintf(
                    self::t('Guarda una copia de statics/uploads. Después, con la cuenta dueña del sitio y no como root, ejecuta %s, que solo simula y dice qué cambiaría, y luego %s, que los protege y dice cuáles no pudo.'),
                    InstallationCommands::actionWithoutPath('statics-protect-migrate'),
                    InstallationCommands::actionWithoutPath('statics-protect-migrate --run')
                ) . ' ' . self::t('Si dice que no se pudo revisar, la base de datos no responde, el servidor web no puede leer alguna carpeta protegida o dentro de una hay un enlace simbólico a otra carpeta, que esa orden tampoco cambia: corrígelo y vuelve a mirar. El motivo de un fallo queda en el registro de errores.'),
                'falseAlarm' => self::t('Con Apache solo, los que dependen de la protección antigua no se entregan, pero falta migrarlos. Una publicación que acaba de caducar cuenta hasta que la tarea programada de cada hora protege sus archivos. También cuentan las imágenes que una publicación visible usa de la carpeta de otra que no lo está, o sueltas en la raíz de statics/uploads/publications. Al ejecutar la orden, esas dejan de verse sin sesión hasta la tarea de cada hora; ante la duda, ejecútala.'),
            ],
            self::PRIVATE_FILES_PROBE => [
                'measures' => sprintf(self::t('Si el servidor web entrega a cualquiera un archivo de una carpeta privada. «Comprobar ahora» crea unos archivos de prueba con las extensiones que el sistema guarda en cada una (%s), este navegador los pide sin sesión, como un visitante, y se borran. Antes y después pide un archivo público: si no llega, no se da nada por protegido.'), PrivateFilesProbe::listText(array_map(fn (array $folder): array => $folder['extensions'], PrivateFilesProbe::FOLDERS)))
                    . ' ' . self::t('Las imágenes no se miran: es normal que las sirva el proxy, aunque estén en una carpeta privada.')
                    . ' ' . self::t('La carpeta de claves tampoco se mira: la web no escribe archivos de prueba ahí.'),
                'ifWrong' => self::privateFilesProbeFix() . ' ' . self::t('Con nginx sin Apache, niega en su configuración las carpetas de app/config/private-paths.txt. Si solo es dumps/, mira que tenga su .htaccess: si falta, lo crea el siguiente respaldo. Si no se pudo comprobar, mira que el sitio se abra sin contraseña del servidor y sin un bloqueo a las peticiones seguidas.'),
                'falseAlarm' => self::t('El resultado es del día de su fecha: vuelve a comprobar tras cambiar el servidor, el proxy o el dominio. Por app/ responde app/cache; otra de sus carpetas con una configuración propia en el servidor puede comportarse distinto.'),
            ],
        ];
    }

    /**
     * La Salud en Markdown: la vista entera (primero lo que pide atención, después cada grupo en el orden de
     * $groupTitles) o un solo bloque. La cabecera lleva el título, la fecha y hora de generación y la versión del
     * framework; nada más (ni dominio, ni rutas, ni secretos). Pura salvo esa fecha y esa versión.
     *
     * @param array<int,array{group:string,label:string,value:string,state:string,origin:string,key?:string}> $rows
     * @param array<string,string> $groupTitles
     * @param string|null $group Un grupo de $groupTitles, o GROUP_ATTENTION para lo que pide atención; null, todo
     * @return string
     * @throws \InvalidArgumentException Si $group no es ninguno de esos
     */
    public static function markdown(array $rows, array $groupTitles, ?string $group = null): string
    {
        if (!self::isExportGroup($group, $groupTitles)) {
            throw new \InvalidArgumentException(self::unknownGroupMessage((string) $group));
        }

        $explanations = self::explanations();
        $cell = fn(string $text): string => str_replace(["\r\n", "\r", "\n"], '<br>', self::escapeMarkdown($text));
        $inline = fn(string $text): string => str_replace(["\r\n", "\r", "\n"], ' ', self::escapeMarkdown($text));
        $entries = function (array $blockRows) use ($explanations, $inline): string {
            $lines = [];
            foreach ($blockRows as $row) {
                $explanation = $explanations[$row['key'] ?? ''] ?? null;
                if ($explanation === null) {
                    continue;
                }
                $lines[] = sprintf('- **%s**: %s %s %s %s %s', $inline($row['label']), $explanation['measures'], self::t('Si está mal:'), $explanation['ifWrong'], self::t('Falsa alarma:'), $explanation['falseAlarm']);
            }
            return $lines === [] ? '' : "\n" . implode("\n", $lines) . "\n";
        };

        $out = '# ' . self::t('Salud de la instalación') . "\n\n";
        $out .= self::t('Documento interno: describe esta instalación (versiones, configuración y estado). No lo publiques.') . "\n\n";
        $out .= sprintf(self::t('Generado el %s · framework %s'), date('d-m-Y H:i:s'), AppVersion::version()) . "\n";

        if ($group === null || $group === self::GROUP_ATTENTION) {
            $attention = array_values(array_filter($rows, fn(array $row): bool => in_array($row['state'], [self::STATE_WARNING, self::STATE_MISSING], true)));
            $out .= "\n## " . self::t('Lo que pide atención') . "\n\n";
            if ($attention === []) {
                $out .= self::t('Todo en orden.') . "\n";
            } else {
                $out .= '| ' . self::t('Grupo') . ' | ' . self::t('Dato') . ' | ' . self::t('Estado') . ' | ' . self::t('Valor') . ' | ' . self::t('Origen') . " |\n";
                $out .= "| :-- | :-- | :-- | :-- | :-- |\n";
                foreach ($attention as $row) {
                    $out .= '| ' . $cell($groupTitles[$row['group']] ?? $row['group']) . ' | ' . $cell($row['label']) . ' | ' . $cell(self::stateText($row)) . ' | ' . $cell($row['value']) . ' | ' . $cell($row['origin']) . " |\n";
                }
                $out .= $entries($attention);
            }
        }

        foreach ($groupTitles as $key => $title) {
            if ($group !== null && $group !== $key) {
                continue;
            }
            $blockRows = array_values(array_filter($rows, fn(array $row): bool => $row['group'] === $key));
            $out .= "\n## " . $inline($title) . "\n\n";
            $out .= '| ' . self::t('Dato') . ' | ' . self::t('Estado') . ' | ' . self::t('Valor') . ' | ' . self::t('Origen') . " |\n";
            $out .= "| :-- | :-- | :-- | :-- |\n";
            foreach ($blockRows as $row) {
                $out .= '| ' . $cell($row['label']) . ' | ' . $cell(self::stateText($row)) . ' | ' . $cell($row['value']) . ' | ' . $cell($row['origin']) . " |\n";
            }
            $out .= $entries($blockRows);
        }

        return $out;
    }

    /**
     * Si $group es un bloque que se puede exportar: null (la vista entera), GROUP_ATTENTION o un grupo de $groupTitles.
     *
     * @param string|null $group
     * @param array<string,string> $groupTitles
     * @return bool
     */
    public static function isExportGroup(?string $group, array $groupTitles): bool
    {
        return $group === null || $group === self::GROUP_ATTENTION || array_key_exists($group, $groupTitles);
    }

    /**
     * El mensaje de un bloque que no existe: lo nombra solo si tiene la forma de un bloque (minúsculas y guiones, hasta
     * 32); si no, no repite lo que se mandó.
     *
     * @param string $group
     * @return string
     */
    public static function unknownGroupMessage(string $group): string
    {
        return preg_match('/^[a-z-]{1,32}$/D', $group) === 1
            ? sprintf(self::t('El bloque «%s» no existe en la salud de la instalación.'), $group)
            : self::t('Ese bloque no existe en la salud de la instalación.');
    }

    /**
     * Escapa para Markdown lo que no es texto: \ ` * _ < > [ ] y |, con una barra invertida delante. Pura.
     *
     * @param string $text
     * @return string
     */
    public static function escapeMarkdown(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_<>\[\]|])/', '\\\\$1', $text);
    }

    /**
     * El nombre de la carpeta de claves en la fila: relativo a la raíz de la instalación («../secure-keys») si está dentro, y
     * si no, solo su nombre (secure-keys o private/secure-keys): nunca una ruta absoluta. Los separadores se igualan antes de
     * comparar (en Windows llega con \). Pura.
     *
     * @param string|null $keys AppKeyring::directory()
     * @param string $root El padre de src/, con /
     * @return string
     */
    public static function keysLabel(?string $keys, string $root): string
    {
        if ($keys === null) {
            return 'secure-keys';
        }
        $keys = rtrim(str_replace('\\', '/', $keys), '/');
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if ($root !== '' && str_starts_with($keys, $root . '/')) {
            return '../' . substr($keys, strlen($root) + 1);
        }
        return str_ends_with($keys, '/private/secure-keys') ? 'private/secure-keys' : 'secure-keys';
    }

    /**
     * @return string[] Las carpetas de app/config/writable-dirs.txt, relativas a src/
     */
    public static function writableDirs(): array
    {
        return self::listedPaths(basepath(self::WRITABLE_DIRS_FILE));
    }

    /**
     * Las entradas de una de las dos listas de carpetas; ninguna si el archivo falta.
     *
     * @param string $file
     * @return string[]
     */
    private static function listedPaths(string $file): array
    {
        $lines = is_file($file) ? @file($file, FILE_IGNORE_NEW_LINES) : false;
        $paths = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                $paths[] = $line;
            }
        }
        return $paths;
    }

    /**
     * @param string $key El TIPO de fila (las de cada extensión, carpeta o tarea comparten uno): su explicación en explanations()
     * @return array{group:string,label:string,value:string,state:string,origin:string,key:string}
     */
    private static function row(string $group, string $label, string $value, string $state, string $origin, string $key): array
    {
        return ['group' => $group, 'label' => $label, 'value' => $value, 'state' => $state, 'origin' => $origin, 'key' => $key];
    }

    /**
     * El valor de una fila, escapado. Un hash de commit no tiene por dónde partirse: sin el <wbr> se sale de la fila en un móvil.
     *
     * @param string $value
     * @return string
     */
    public static function valueHTML(string $value): string
    {
        return preg_match('/^[0-9a-f]{40}$/D', $value) === 1 ? implode('<wbr>', str_split($value, 20)) : escape_html($value);
    }

    /**
     * El nombre de un estado, para la pantalla y el informe. La comprobación de los archivos privados dice lo suyo en rojo:
     * ahí no falta nada, sobra lo que se descarga.
     *
     * @param array<string,mixed> $row Una fila de rows()
     * @return string
     */
    public static function stateText(array $row): string
    {
        $state = is_string($row['state'] ?? null) ? $row['state'] : '';
        if ($state === self::STATE_MISSING && ($row['key'] ?? '') === self::PRIVATE_FILES_PROBE) {
            return self::t('Expuestos');
        }
        $texts = [
            self::STATE_OK => self::t('Bien'),
            self::STATE_WARNING => self::t('Atención'),
            self::STATE_MISSING => self::t('Falta'),
            self::STATE_INFO => self::t('Información'),
        ];
        return $texts[$state] ?? $state;
    }

    private static function t(string $text): string
    {
        return __(SystemStatusController::LANG_GROUP, $text);
    }
}
