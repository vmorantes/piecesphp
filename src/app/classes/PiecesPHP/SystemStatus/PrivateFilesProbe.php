<?php

/**
 * PrivateFilesProbe.php
 */

namespace PiecesPHP\SystemStatus;

use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use PiecesPHP\Settings\ORM\SettingsModel;

/**
 * PrivateFilesProbe - Si el servidor web entrega archivos de las carpetas privadas (PRIVATE_PATHS_FILE de SystemHealth).
 *
 * La web crea en cada carpeta de FOLDERS una de prueba con un archivo por extensión y un texto al azar; el NAVEGADOR los pide,
 * que es quien pasa por el proxy, y manda un veredicto por archivo. El resultado va en la configuración (SettingsModel) y no en
 * app/cache: una limpieza no puede apagar el aviso. Lleva la huella de la instalación: en otro servidor no vale.
 *
 * @phpstan-type ProbeRecord array{at:string,installation:string,canary:bool,verdicts:array<string,array<string,string>>,skipped:array<string,string>,exposed:array<string,string[]>,exposedAt:string|null}
 * @phpstan-type ProbeResult array{at:string,canary:bool,moved:bool,verdicts:array<string,array<string,string>>,skipped:array<string,string>,exposed:array<string,string[]>,exposedAt:string|null}
 *
 * @package     PiecesPHP\SystemStatus
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PrivateFilesProbe
{
    /**
     * La opción de la configuración con el último resultado.
     */
    const RESULT_CONFIG = 'private_files_probe';

    /**
     * La carpeta de prueba dentro de cada una de FOLDERS: una subcarpeta, porque quien lee dumps/ solo mira su raíz.
     */
    const DIRECTORY_NAME = 'server-probe';

    /**
     * Dónde se prueba y con qué: las extensiones que el framework guarda en cada una, y quién las escribe. app/cache responde
     * por app/. Las imágenes se quedan fuera (es normal que las sirva el proxy), y nunca una que el servidor pueda ejecutar.
     */
    const FOLDERS = [
        'app' => ['parent' => 'app/cache', 'extensions' => [
            'json', //app/logs/error-traces (GenericHandler), app/lang/dynamic-translations, app/cache/web-process.json, app/public-site-state
            'jsonl', //app/logs/error.log.jsonl y los rotados de app/logs/olds (GenericHandler)
            'log', //app/logs/error.plain.log y deprecations.log (GenericHandler)
            'txt', //app/cache: la marca de los estáticos, protected-directories.txt y el token de APIExternalAdapterExample
            'eml', //app/logs, el buzón en disco del correo retenido (Mailer::saveToOutbox)
            'xml', //app/cache/sitemap.xml (SiteFilesController)
            'zip', //app/public-site-state: las versiones guardadas del diseño (PublishState)
        ]],
        'dumps' => ['parent' => 'dumps', 'extensions' => [
            'sql', //los respaldos sin comprimir (DbBackupTask)
            'gz', //los respaldos, .sql.gz (DbBackupTask)
        ]],
        'tmp' => ['parent' => 'tmp', 'extensions' => [
            'json', //las fichas de las entregas del diseño (PublishInbox) y las métricas de fuentes de mPDF (PDFManager)
            'zip', //las entregas del diseño sin publicar (PublishInbox, PublishSettings::DEFAULT_INBOX)
        ]],
    ];

    /**
     * El estático público que tiene que llegar: si no llega, no se puede decir nada de los demás.
     */
    const CANARY = 'statics/js/generic-views/tabs.js';

    const SERVED = 'served';
    const PROTECTED = 'protected';
    const UNCHECKED = 'unchecked';
    const VERDICTS = [self::SERVED, self::PROTECTED, self::UNCHECKED];

    /**
     * La que nunca se pidió: la añadió una versión posterior a la comprobación. No la manda el navegador.
     */
    const PENDING = 'pending';

    /**
     * Por qué se saltó una carpeta: no existe (nada que entregar) o la web no puede escribir en ella (no se sabe).
     */
    const SKIPPED_MISSING = 'missing';
    const SKIPPED_UNWRITABLE = 'unwritable';

    /**
     * Lo que vive una comprobación abierta, en segundos.
     */
    const LIFETIME = 600;

    /**
     * La primera cifra dice qué carpetas se abrieron (un bit por cada una de FOLDERS, en su orden): lo escribe el servidor en el
     * nombre de la carpeta y no lo puede cambiar quien manda el resultado.
     */
    const ID_PATTERN = '/^[1-7][0-9a-f]{31}$/D';
    const FILE_PATTERN = '/^probe\.[a-z0-9]{1,10}$/D';

    /**
     * @var string Sin barra final; '' es la de la instalación
     */
    private string $root;

    /**
     * @param string|null $root Otra raíz que la de la instalación (src/): solo para las suites
     */
    public function __construct(?string $root = null)
    {
        $this->root = rtrim((string) $root, '/\\');
    }

    /**
     * Borra lo abandonado y abre una comprobación nueva en las carpetas que existen y dejan escribir. Null si en ninguna.
     *
     * @return array{id:string,text:string,files:array<string,array<string,string>>}|null `files`: rutas relativas a src/, por carpeta y extensión
     */
    public function open(): ?array
    {
        $this->clean();
        //Se escribe con el nombre definitivo, que lleva dentro qué carpetas se abrieron: primero se mira en cuáles se puede.
        $mask = 0;
        foreach (array_keys(self::FOLDERS) as $position => $folder) {
            $mask |= $this->canWrite($folder) ? 1 << $position : 0;
        }
        if ($mask === 0) {
            return null;
        }
        $id = $mask . substr(bin2hex(random_bytes(16)), 1);
        $text = bin2hex(random_bytes(32));
        $files = [];
        //umask 0002, como el resto de app/cache: con el 0644 de la web, la terminal no podría limpiar lo abandonado.
        $previousUmask = umask(0002);
        try {
            foreach (self::openedFolders($id) as $folder) {
                $path = $this->directory($folder) . "/{$id}";
                $isWritten = InheritedDirectory::create($path);
                foreach (self::FOLDERS[$folder]['extensions'] as $extension) {
                    //Un .gz sin comprimir por dentro: hay servidores que lo mandan con Content-Encoding, y el navegador fallaría al abrirlo.
                    $content = $extension === 'gz' ? (string) gzencode($text, 0) : $text;
                    $isWritten = $isWritten && @file_put_contents("{$path}/probe.{$extension}", $content) === strlen($content);
                    $files[$folder][$extension] = self::FOLDERS[$folder]['parent'] . '/' . self::DIRECTORY_NAME . "/{$id}/probe.{$extension}";
                }
                if (!$isWritten) {
                    $this->close($id);
                    return null;
                }
            }
        } finally {
            umask($previousUmask);
        }
        return ['id' => $id, 'text' => $text, 'files' => $files];
    }

    /**
     * Si esa es la comprobación abierta, no ha caducado y siguen todos sus archivos: uno borrado daría un «protegido» falso.
     *
     * @param mixed $id Lo que mandó el navegador
     * @return bool
     */
    public function isOpen(mixed $id): bool
    {
        if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
            return false;
        }
        clearstatcache();
        foreach (self::openedFolders($id) as $folder) {
            $path = $this->directory($folder) . "/{$id}";
            $time = !is_link(dirname($path)) && !is_link($path) && is_dir($path) ? @filemtime($path) : false;
            if ($time === false || time() - $time > self::LIFETIME) {
                return false;
            }
            foreach (self::FOLDERS[$folder]['extensions'] as $extension) {
                if (!is_file("{$path}/probe.{$extension}")) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Borra los archivos de una comprobación: solo los suyos, por su nombre; lo que no sea suyo se queda, y con ello la carpeta.
     *
     * @param string $id
     * @return bool Si ya no queda en ninguna
     */
    public function close(string $id): bool
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return false;
        }
        $isGone = true;
        foreach (array_keys(self::FOLDERS) as $folder) {
            $directory = $this->directory($folder);
            $path = "{$directory}/{$id}";
            if (is_link($directory) || is_link($path)) {
                $isGone = $isGone && !in_array($folder, self::openedFolders($id), true);
                continue;
            }
            foreach (is_dir($path) ? (@scandir($path) ?: []) : [] as $name) {
                if (preg_match(self::FILE_PATTERN, $name) === 1 && (is_link("{$path}/{$name}") || is_file("{$path}/{$name}"))) {
                    //RETORNO-IGNORADO: si uno no se borra, la carpeta tampoco, y el resultado de este método lo dice.
                    @unlink("{$path}/{$name}");
                }
            }
            if (is_dir($path)) {
                //RETORNO-IGNORADO: lo comprueba la línea de abajo.
                @rmdir($path);
            }
            clearstatcache();
            $isGone = $isGone && !file_exists($path);
            if (is_dir($directory)) {
                //RETORNO-IGNORADO: la carpeta común solo se quita si quedó vacía.
                @rmdir($directory);
            }
        }
        return $isGone;
    }

    /**
     * Borra las comprobaciones que quedaron a medias, reconocidas por su nombre.
     *
     * @return void
     */
    public function clean(): void
    {
        foreach (array_keys(self::FOLDERS) as $folder) {
            $directory = $this->directory($folder);
            foreach (!is_link($directory) && is_dir($directory) ? (@scandir($directory) ?: []) : [] as $name) {
                if (preg_match(self::ID_PATTERN, $name) === 1) {
                    //RETORNO-IGNORADO: la que no se pueda borrar no impide abrir otra; se reintenta en la siguiente.
                    $this->close($name);
                }
            }
        }
    }

    /**
     * Las carpetas que esa comprobación no abrió, y por qué.
     *
     * @param string $id
     * @return array<string,string> SKIPPED_* por carpeta
     */
    public function skipped(string $id): array
    {
        $skipped = [];
        foreach (array_diff(array_keys(self::FOLDERS), self::openedFolders($id)) as $folder) {
            $skipped[$folder] = is_dir(dirname($this->directory($folder))) ? self::SKIPPED_UNWRITABLE : self::SKIPPED_MISSING;
        }
        return $skipped;
    }

    /**
     * Las carpetas que abrió, según su primera cifra. Pura.
     *
     * @param string $id
     * @return string[]
     */
    public static function openedFolders(string $id): array
    {
        $mask = (int) substr($id, 0, 1);
        return array_values(array_filter(array_keys(self::FOLDERS), fn (string $folder): bool => ($mask & (1 << (int) array_search($folder, array_keys(self::FOLDERS), true))) !== 0));
    }

    /**
     * El trozo del estático de control que tiene que traer su respuesta; '' si el archivo no está, y nunca se da por llegado.
     *
     * @return string
     */
    public static function canaryText(): string
    {
        $content = @file_get_contents(basepath(self::CANARY), false, null, 0, 400);
        return is_string($content) && preg_match('/[\x21-\x7E]{12,80}/', $content, $found) === 1 ? $found[0] : '';
    }

    /**
     * Los veredictos que mandó el navegador: exactamente las carpetas abiertas y las extensiones de cada una, con uno de los
     * tres valores.
     *
     * @param mixed $raw JSON
     * @param string[] $folders openedFolders()
     * @return array<string,array<string,string>>|null Null si no valen; en el orden de FOLDERS
     */
    public static function parseVerdicts(mixed $raw, array $folders): ?array
    {
        $sent = is_string($raw) && strlen($raw) <= 2000 ? json_decode($raw, true) : null;
        if (!is_array($sent) || $folders === [] || count($sent) !== count($folders)) {
            return null;
        }
        $verdicts = [];
        foreach ($folders as $folder) {
            $extensions = self::FOLDERS[$folder]['extensions'] ?? [];
            $ofFolder = $sent[$folder] ?? null;
            if (!is_array($ofFolder) || count($ofFolder) !== count($extensions)) {
                return null;
            }
            foreach ($extensions as $extension) {
                $verdict = $ofFolder[$extension] ?? null;
                if (!in_array($verdict, self::VERDICTS, true)) {
                    return null;
                }
                $verdicts[$folder][$extension] = $verdict;
            }
        }
        return $verdicts;
    }

    /**
     * Lo que se guarda. Sin el estático de control nada queda por protegido, pero lo que se descargó, se descargó. Lo que ya
     * se descargaba sigue contando hasta una comprobación en la que respondieron todos. Pura.
     *
     * @param array<string,array<string,string>> $verdicts parseVerdicts()
     * @param array<string,string> $skipped skipped()
     * @param bool $canary Si llegó el estático público, antes y después
     * @param array<string,mixed>|null $previous result()
     * @param string $at Y-m-d H:i:s
     * @param string $installation installation()
     * @return ProbeRecord
     */
    public static function record(array $verdicts, array $skipped, bool $canary, ?array $previous, string $at, string $installation): array
    {
        if (!$canary) {
            $verdicts = array_map(fn (array $ofFolder): array => array_map(fn (string $verdict): string => $verdict === self::PROTECTED ? self::UNCHECKED : $verdict, $ofFolder), $verdicts);
        }
        $served = self::withVerdict($verdicts, self::SERVED);
        $isAnswered = $canary && self::withVerdict($verdicts, self::UNCHECKED) === [] && !in_array(self::SKIPPED_UNWRITABLE, $skipped, true);
        $before = !$isAnswered && is_array($previous['exposed'] ?? null) ? $previous['exposed'] : [];
        $exposed = [];
        foreach (self::FOLDERS as $folder => $definition) {
            $ofBefore = is_array($before[$folder] ?? null) ? $before[$folder] : [];
            $both = array_values(array_filter($definition['extensions'], fn (string $extension): bool => in_array($extension, $served[$folder] ?? [], true) || in_array($extension, $ofBefore, true)));
            if ($both !== []) {
                $exposed[$folder] = $both;
            }
        }
        return [
            'at' => $at,
            'installation' => $installation,
            'canary' => $canary,
            'verdicts' => $verdicts,
            'skipped' => $skipped,
            'exposed' => $exposed,
            'exposedAt' => $exposed === [] ? null : ($served === [] && is_string($previous['exposedAt'] ?? null) ? $previous['exposedAt'] : $at),
        ];
    }

    /**
     * Lo guardado, si se entiende. Lo que no, es como no haber comprobado nunca. De otra instalación solo vale lo que se
     * descargaba, y con `moved`: hay que volver a comprobar. Pura.
     *
     * @param mixed $stored
     * @param string $installation installation()
     * @return ProbeResult|null
     */
    public static function validRecord(mixed $stored, string $installation): ?array
    {
        $stored = json_decode((string) json_encode($stored), true);
        if (!is_array($stored) || !is_string($stored['installation'] ?? null) || !self::isDate($stored['at'] ?? null) || !is_bool($stored['canary'] ?? null) || !is_array($stored['verdicts'] ?? null) || !is_array($stored['skipped'] ?? null) || !is_array($stored['exposed'] ?? null)) {
            return null;
        }
        $verdicts = [];
        $skipped = [];
        $exposed = [];
        foreach (self::FOLDERS as $folder => $definition) {
            $reason = $stored['skipped'][$folder] ?? null;
            if (in_array($reason, [self::SKIPPED_MISSING, self::SKIPPED_UNWRITABLE], true)) {
                $skipped[$folder] = $reason;
            }
            $ofStored = is_array($stored['verdicts'][$folder] ?? null) ? $stored['verdicts'][$folder] : [];
            $before = is_array($stored['exposed'][$folder] ?? null) ? $stored['exposed'][$folder] : [];
            foreach ($definition['extensions'] as $extension) {
                if (!isset($skipped[$folder])) {
                    //Una versión posterior puede traer otro reparto: lo que nunca se pidió no es «sin respuesta».
                    $verdict = array_key_exists($extension, $ofStored) ? $ofStored[$extension] : self::PENDING;
                    $known = $stored['canary'] ? [self::PENDING, ...self::VERDICTS] : [self::PENDING, self::SERVED];
                    $verdicts[$folder][$extension] = in_array($verdict, $known, true) ? $verdict : self::UNCHECKED;
                }
                if (in_array($extension, $before, true) || ($verdicts[$folder][$extension] ?? null) === self::SERVED) {
                    $exposed[$folder][] = $extension;
                }
            }
        }
        $isMoved = $stored['installation'] !== $installation;
        if ($isMoved && $exposed === []) {
            return null;
        }
        return [
            'at' => $stored['at'],
            'canary' => $stored['canary'],
            'moved' => $isMoved,
            'verdicts' => $verdicts,
            'skipped' => $skipped,
            'exposed' => $exposed,
            'exposedAt' => $exposed === [] ? null : (self::isDate($stored['exposedAt'] ?? null) ? $stored['exposedAt'] : $stored['at']),
        ];
    }

    /**
     * El último resultado; null si no hay ninguno que valga.
     *
     * @return ProbeResult|null
     */
    public static function result(): ?array
    {
        return self::validRecord(SettingsModel::getConfigValue(self::RESULT_CONFIG), self::installation());
    }

    /**
     * @param array<string,array<string,string>> $verdicts parseVerdicts()
     * @param array<string,string> $skipped skipped()
     * @param bool $canary
     * @return array{saved:bool,cleared:bool} `cleared`: quitó un rojo. Sin guardar, vale lo anterior
     */
    public static function save(array $verdicts, array $skipped, bool $canary): array
    {
        $previous = self::validRecord(SettingsModel::readFromDatabase(self::RESULT_CONFIG), self::installation());
        $record = self::record($verdicts, $skipped, $canary, $previous, date('Y-m-d H:i:s'), self::installation());
        $isSaved = (bool) SettingsModel::setConfigValue(self::RESULT_CONFIG, $record);
        return ['saved' => $isSaved, 'cleared' => $isSaved && ($previous['exposed'] ?? []) !== [] && $record['exposed'] === []];
    }

    /**
     * Las extensiones con ese veredicto, por carpeta; sin las carpetas que no tienen ninguna. Pura.
     *
     * @param array<string,array<string,string>> $verdicts
     * @param string $verdict
     * @return array<string,string[]>
     */
    public static function withVerdict(array $verdicts, string $verdict): array
    {
        return array_filter(array_map(fn (array $ofFolder): array => array_keys($ofFolder, $verdict, true), $verdicts), fn (array $extensions): bool => $extensions !== []);
    }

    /**
     * Las extensiones de cada carpeta, ya traducidas: «.json, .zip en app/; .gz en dumps/».
     *
     * @param array<string,string[]> $byFolder
     * @return string
     */
    public static function listText(array $byFolder): string
    {
        $parts = [];
        foreach ($byFolder as $folder => $extensions) {
            $parts[] = sprintf(__(SystemStatusLang::LANG_GROUP, '%s en %s'), implode(', ', array_map(fn (string $extension): string => ".{$extension}", $extensions)), "{$folder}/");
        }
        return implode('; ', $parts);
    }

    /**
     * La huella de esta instalación en este servidor: ni el nombre ni la ruta se guardan.
     *
     * @return string
     */
    public static function installation(): string
    {
        return self::fingerprint(basepath(''));
    }

    /**
     * Un alojamiento puede desactivar cualquiera de las dos funciones que dan el nombre del equipo; sin ninguna, solo la ruta.
     *
     * @param string $path
     * @return string
     */
    public static function fingerprint(string $path): string
    {
        $host = match (true) {
            function_exists('php_uname') => php_uname('n'),
            function_exists('gethostname') => (string) gethostname(),
            default => '',
        };
        return substr(hash('sha256', $host . '|' . (realpath($path) ?: $path)), 0, 16);
    }

    /**
     * La carpeta de prueba de una de FOLDERS. basepath() sigue los enlaces: se le da la que la contiene, y así un enlace en su
     * último tramo se ve como lo que es.
     *
     * @param string $folder
     * @return string
     */
    private function directory(string $folder): string
    {
        $parent = self::FOLDERS[$folder]['parent'];
        return rtrim($this->root !== '' ? "{$this->root}/{$parent}" : basepath($parent), '/\\') . '/' . self::DIRECTORY_NAME;
    }

    /**
     * Si se puede crear ahí. La carpeta que la contiene tiene que existir ya: no se crea para probarla.
     *
     * @param string $folder
     * @return bool
     */
    private function canWrite(string $folder): bool
    {
        $directory = $this->directory($folder);
        clearstatcache();
        if (is_link($directory)) {
            return false;
        }
        $writable = file_exists($directory) ? $directory : dirname($directory);
        return is_dir($writable) && is_writable($writable);
    }

    /**
     * @param mixed $date
     * @return bool
     */
    private static function isDate(mixed $date): bool
    {
        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $date) === 1;
    }
}
