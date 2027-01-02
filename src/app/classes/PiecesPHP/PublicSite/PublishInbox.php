<?php

/**
 * PublishInbox.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;

/**
 * PublishInbox - Una carpeta de la que se recoge (ADR 0110): qué espera en ella, cómo deja algo el panel, y cómo se copia sin
 * fiarse. Son dos, y no se mezclan: la del panel, donde solo vale lo que lleva su ficha o es una petición suya, y la del diseñador
 * (SFTP), donde ninguna ficha ni petición vale nada: si no, podría quitar páginas o volver a una versión.
 *
 * En ellas escriben otros, y las lee el dueño de los archivos: cualquier nombre puede ser un enlace, o cambiar entre que
 * se mira y se abre. Por eso nada se lee sin comparar lo abierto con lo mirado, y nada se escribe siguiendo lo que haya puesto.
 *
 * En la del diseñador, en la raíz: los .zip, y el espejo del site/ del diseñador si hay alguna página suelta. Lo que empieza por «.» o «_» no es
 * ninguna de las dos cosas: ahí van los resultados y, en la del panel, sus fichas (_<id>.json) y peticiones (_<id>.restore.json).
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublishInbox
{

    /** Cuánto tiene que llevar quieto lo que llega por SFTP: antes, puede estar a medio subir. */
    const STABLE_SECONDS = 60;

    const ID_PATTERN = '/^\d{14}-[0-9a-f]{6}$/D';

    const MIRROR_RESULT = '_RESULTADO.txt';
    /** El aviso de lo que no se recoge: aparte, para no pisar el resultado de un rechazo. */
    const NOTICE_FILE = '_AVISO.txt';
    const RESULT_SUFFIX = '.RESULTADO.txt';
    const RESULTS_KEPT = 10;

    /** Los nombres que se dicen de lo que no se recoge, y lo que ocupan juntos: enteros, o no se dicen. */
    const IGNORED_LISTED = 10;
    const IGNORED_LENGTH = 240;

    /** Lo que puede pesar una ficha del panel. */
    const NOTE_BYTES = 4096;

    /** Los nombres que se leen, por cada archivo admitido: lo oculto no cuenta para el tope, pero también se lee. */
    const READ_FACTOR = 4;

    /** Los nombres que se leen al buscar resultados viejos y fichas sueltas. */
    const NAMES_READ = 20000;

    /** Una ficha o una subida del panel que lleva así un día es de una petición que murió. */
    const ORPHAN_SECONDS = 86400;

    /** Lo que distingue a un archivo de otro que ocupe su nombre. */
    const IDENTITY = ['dev', 'ino', 'size', 'mtime', 'ctime'];

    const COPIED = 'copied';
    /** Cambió mientras se copiaba: no es un rechazo, se deja para la pasada siguiente. */
    const MOVED = 'moved';

    private const TYPE_MASK = 0170000;
    private const TYPE_FILE = 0100000;
    private const TYPE_DIRECTORY = 0040000;

    /**
     * Desde dónde se trabaja: la carpeta o, dentro de ella (enter()), «.».
     *
     * @var string
     */
    private $base;

    /**
     * La carpeta del proceso antes de enter().
     *
     * @var string|null
     */
    private $previous = null;

    /**
     * Los enter() sin su leave().
     *
     * @var int
     */
    private $depth = 0;

    /**
     * @var bool
     */
    private $isCrowded = false;

    /**
     * @var int
     */
    private $strays = 0;

    /**
     * El reloj con el que se mide la espera: el ctime no se puede poner a mano. Solo para las suites.
     *
     * @var int|null
     */
    private static $nowForTesting = null;

    /**
     * Se llama con la ruta de cada archivo tras mirarlo y antes de abrirlo. Solo para las suites, que lo cambian ahí.
     *
     * @var (\Closure(string): void)|null
     */
    private static ?\Closure $beforeOpenForTesting = null;

    /**
     * @param int|null $now
     * @return void
     */
    public static function nowForTesting(?int $now): void
    {
        self::$nowForTesting = $now;
    }

    /**
     * @param (callable(string): void)|null $beforeOpen
     * @return void
     */
    public static function beforeOpenForTesting(?callable $beforeOpen): void
    {
        self::$beforeOpenForTesting = $beforeOpen !== null ? \Closure::fromCallable($beforeOpen) : null;
    }

    /**
     * @return int
     */
    public static function now(): int
    {
        return self::$nowForTesting ?? time();
    }

    /**
     * @param string $directory Absoluta, sin barra final
     * @param bool $isDesigner Si es la del diseñador
     */
    public function __construct(private readonly string $directory, private readonly bool $isDesigner = false)
    {
        $this->base = $directory;
    }

    /**
     * Entra en la carpeta, y desde ahí todo va por nombres relativos: quien pueda escribir en la que la contiene puede cambiarla
     * por un enlace a mitad de pasada, y con la ruta entera se leería y se borraría en otro sitio.
     *
     * @return bool false si no se puede entrar o no es la que se ve por su ruta
     */
    public function enter(): bool
    {
        if ($this->depth > 0) {
            $this->depth++;
            return true;
        }
        $previous = getcwd();
        if ($previous === false || !@chdir($this->directory)) {
            return false;
        }
        clearstatcache();
        $here = @lstat('.');
        $seen = @lstat($this->directory);
        if ($here === false || $seen === false || ($seen['mode'] & self::TYPE_MASK) !== self::TYPE_DIRECTORY || $here['dev'] !== $seen['dev'] || $here['ino'] !== $seen['ino']
            //La del diseñador no puede llevar un enlace en ningún tramo; la del panel sí: la instalación puede estar detrás de uno.
            || ($this->isDesigner && getcwd() !== $this->directory)) {
            chdir($previous); //RETORNO-IGNORADO: era la de este proceso
            return false;
        }
        $this->base = '.';
        $this->previous = $previous;
        $this->depth = 1;
        return true;
    }

    /**
     * @return void
     */
    public function leave(): void
    {
        if ($this->depth > 0 && --$this->depth === 0) {
            @chdir((string) $this->previous); //RETORNO-IGNORADO: lo demás va con rutas absolutas
            $this->previous = null;
            $this->base = $this->directory;
        }
    }

    /**
     * Lo que vio items() en la carpeta del panel y no dejó el panel: ni se recoge ni se borra.
     *
     * @return int
     */
    public function strays(): int
    {
        return $this->strays;
    }

    /**
     * Si la última lectura de items() llegó al tope de nombres: puede haber cosas en la cola que no se ven.
     *
     * @return bool
     */
    public function isCrowded(): bool
    {
        return $this->isCrowded;
    }

    /**
     * Por qué este proceso no puede escribir en la carpeta; null si puede, también si falta y la puede crear.
     *
     * @return PublishNotice|null
     */
    public function writeProblem(): ?PublishNotice
    {
        clearstatcache();
        if (is_link($this->directory)) {
            return PublishNotice::make($this->isDesigner ? 'folder-link' : 'inbox-link', $this->directory);
        }
        if (is_dir($this->directory)) {
            return is_writable($this->directory) && is_readable($this->directory) && is_executable($this->directory) ? null : PublishNotice::make($this->isDesigner ? 'folder-closed' : 'inbox-closed', $this->directory);
        }
        if ($this->isDesigner) {
            return PublishNotice::make('folder-missing', $this->directory);
        }
        $existing = $this->directory;
        while (@lstat($existing) === false && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }
        return is_dir($existing) && is_writable($existing) ? null : PublishNotice::make('inbox-missing', $this->directory, $existing);
    }

    /**
     * Por qué se publicaría lo que deje ahí cualquiera; null si no. Solo lo pregunta la tarea: la web corre con otro grupo y respondería
     * otra cosa. El grupo de la propia carpeta no se mira: por él suele entrar quien sube. De una sin crear se mira dónde se crearía, y
     * se acepta su grupo: no se distingue uno ajeno del de la web, que es el de fábrica.
     *
     * @return PublishNotice|null
     */
    public function openProblem(): ?PublishNotice
    {
        clearstatcache();
        if (@lstat($this->directory) === false) {
            $existing = $this->directory;
            while (@lstat($existing) === false && dirname($existing) !== $existing) {
                $existing = dirname($existing);
            }
            $isOpen = !$this->isDesigner && PublishSettings::otherWriters($existing, (int) @filegroup($existing)) !== PublishSettings::WRITERS_NONE;
            return $isOpen ? PublishNotice::make('inbox-parent-open', $existing) : null;
        }
        if (PublishSettings::otherWriters($this->directory) === PublishSettings::WRITERS_ANY) {
            return PublishNotice::make($this->isDesigner ? 'folder-open' : 'inbox-open', $this->directory);
        }
        //El grupo que ya puede dejar un .zip en la bandeja no gana nada escribiendo en la que la contiene: es el de la web, de fábrica.
        $stat = @lstat($this->directory);
        $allowedGroup = !$this->isDesigner && $stat !== false && ($stat['mode'] & 0020) !== 0 ? $stat['gid'] : null;
        $parent = dirname($this->directory);
        return match (PublishSettings::otherWriters($parent, $allowedGroup)) {
            PublishSettings::WRITERS_ANY => PublishNotice::make($this->isDesigner ? 'folder-parent-open' : 'inbox-parent-open', $parent),
            PublishSettings::WRITERS_GROUP => PublishNotice::make($this->isDesigner ? 'folder-parent-group' : 'inbox-parent-group', $parent),
            default => null,
        };
    }

    /**
     * Crea la carpeta si falta.
     *
     * @return bool Si está
     */
    public function ensure(): bool
    {
        return $this->writeProblem() === null && InheritedDirectory::create($this->directory);
    }

    /**
     * Lo que hay, por antigüedad. `path` es la ruta en la carpeta, `stat` la identidad con la que se vio y `key` la del espejo.
     *
     * @param int $maxFiles
     * @param string|null $doneKey La clave del último espejo procesado: si es la misma, no sale
     * @return array<int,array{id:string,kind:string,name:string,origin:string,since:int,readyIn:int,who:array{id:int,username:string}|null,restores:string|null,path:string,removePages:bool,key:string}>
     */
    public function items(int $maxFiles, ?string $doneKey): array
    {
        clearstatcache();
        if (is_link($this->base) || !is_dir($this->base)) {
            return [];
        }
        $items = [];
        $hasPages = false;
        $this->strays = 0;
        $names = self::names($this->base, ($maxFiles + 1) * self::READ_FACTOR) ?? [];
        $this->isCrowded = count($names) >= ($maxFiles + 1) * self::READ_FACTOR;
        foreach ($names as $name) {
            $path = "{$this->base}/{$name}";
            $restore = str_starts_with($name, '_') && str_ends_with($name, '.restore.json') ? substr($name, 1, -13) : '';
            if (!$this->isDesigner && preg_match(self::ID_PATTERN, $restore) === 1) {
                $stat = @lstat($path);
                $note = $this->note($path);
                if ($stat !== false && $note !== null) {
                    $items[] = ['id' => $restore, 'kind' => SitePublisher::KIND_RESTORE, 'name' => '', 'origin' => SitePublisher::ORIGIN_RESTORE, 'since' => $stat['ctime'], 'readyIn' => 0, 'who' => self::who($note), 'restores' => is_string($note['restores'] ?? null) && preg_match(self::ID_PATTERN, $note['restores']) === 1 ? $note['restores'] : '', 'path' => $path, 'removePages' => true, 'key' => ''];
                }
                continue;
            }
            if (str_starts_with($name, '.') || str_starts_with($name, '_')) {
                continue;
            }
            $stat = @lstat($path);
            if ($stat === false) {
                continue;
            }
            if (self::isZip($name, $stat)) {
                $base = substr($name, 0, -4);
                $note = !$this->isDesigner && preg_match(self::ID_PATTERN, $base) === 1 ? $this->note($this->notePath($base)) : null;
                if (!$this->isDesigner && $note === null) {
                    $this->strays++;
                    continue;
                }
                $items[] = [
                    'id' => $note !== null ? $base : self::idFor($stat['ctime'], "{$name}|{$stat['ino']}|{$stat['ctime']}"),
                    'kind' => SitePublisher::KIND_ZIP,
                    'name' => self::shown($note !== null && is_string($note['name'] ?? null) && $note['name'] !== '' ? $note['name'] : $name),
                    'origin' => $note !== null ? SitePublisher::ORIGIN_PANEL : SitePublisher::ORIGIN_FOLDER,
                    'since' => $stat['ctime'],
                    'readyIn' => $note !== null ? 0 : self::readyIn($stat['ctime']),
                    'who' => $note !== null ? self::who($note) : null,
                    'restores' => null,
                    'path' => $path,
                    'removePages' => $note !== null && ($note['removePages'] ?? false) === true,
                    'key' => '',
                ];
            } elseif (!$this->isDesigner) {
                $this->strays++;
            } elseif (self::isPage($name)) {
                $hasPages = true;
            }
        }
        if ($hasPages) {
            $entries = self::tree($this->base, $maxFiles);
            $key = self::key($entries);
            if ($key !== $doneKey) {
                //Borrar algo de la raíz solo mueve la fecha de la propia carpeta.
                $root = @lstat($this->base);
                $since = max([0, $root !== false ? $root['ctime'] : 0, ...array_column($entries, 'ctime')]);
                $items[] = ['id' => self::idFor($since, $key), 'kind' => SitePublisher::KIND_MIRROR, 'name' => DesignerKit::SITE_DIRECTORY . '/', 'origin' => SitePublisher::ORIGIN_FOLDER, 'since' => $since, 'readyIn' => self::readyIn($since), 'who' => null, 'restores' => null, 'path' => $this->base, 'removePages' => false, 'key' => $key];
            }
        }
        usort($items, fn (array $one, array $other): int => [$one['since'], $one['id']] <=> [$other['since'], $other['id']]);
        return $items;
    }

    /**
     * Lo que hay en la carpeta del diseñador cuando nada de ella se recoge: ni un .zip ni páginas en la raíz. Null si algo se recoge
     * o si no hay nada. names, sin escapar, los de la raíz que caben; more, cuántos faltan; hasSite, si hay una carpeta site/ con páginas.
     *
     * @param int $maxFiles
     * @return array{key:string,readyIn:int,hasSite:bool,names:string[],more:int}|null
     */
    public function ignored(int $maxFiles): ?array
    {
        clearstatcache();
        if (!$this->isDesigner) {
            return null;
        }
        $names = [];
        foreach (self::names($this->base, ($maxFiles + 1) * self::READ_FACTOR) ?? [] as $name) {
            $stat = str_starts_with($name, '.') || str_starts_with($name, '_') ? false : @lstat("{$this->base}/{$name}");
            if ($stat === false) {
                continue;
            }
            if (self::isZip($name, $stat) || self::isPage($name)) {
                return null;
            }
            $names[] = self::shown($name) . (($stat['mode'] & self::TYPE_MASK) === self::TYPE_DIRECTORY ? '/' : '');
        }
        if ($names === []) {
            return null;
        }
        $listed = array_slice($names, 0, self::IGNORED_LISTED);
        while (count($listed) > 1 && mb_strlen(implode(', ', $listed)) > self::IGNORED_LENGTH) {
            array_pop($listed);
        }
        $entries = self::tree($this->base, $maxFiles);
        $root = @lstat($this->base);
        $inSite = array_filter(array_keys($entries), fn (int|string $path): bool => str_starts_with((string) $path, DesignerKit::SITE_DIRECTORY . '/') && self::isPage((string) $path));
        return ['key' => self::key($entries), 'readyIn' => self::readyIn(max([0, $root !== false ? $root['ctime'] : 0, ...array_column($entries, 'ctime')])), 'hasSite' => $inSite !== [], 'names' => $listed, 'more' => count($names) - count($listed)];
    }

    /**
     * Deja en la carpeta un zip del panel. Con un nombre que empieza por «.» hasta que está entero: la tarea no ve uno a medias.
     *
     * @param string $uploadedFile
     * @param string $name El nombre que se enseña; vacío, el que le pone el servidor
     * @param array{id:int,username:string} $who
     * @param bool $removePages
     * @param int $maxUpload
     * @return string|null El id; null si no se pudo
     */
    public function putPackage(string $uploadedFile, string $name, array $who, bool $removePages, int $maxUpload): ?string
    {
        $id = self::newId();
        $part = "{$this->base}/.{$id}.zip.part";
        $isPlaced = false;
        try {
            if ($this->copyFile($uploadedFile, $part, $maxUpload)['status'] !== self::COPIED) {
                return null;
            }
            chmod($part, 0660); //RETORNO-IGNORADO: si no se deja, la tarea lo dirá al leerlo
            //La ficha, antes que el zip: sin ella pasaría por uno de SFTP.
            $isPlaced = $this->put("_{$id}.json", self::encode(['name' => self::shown($name), 'who' => $who, 'removePages' => $removePages])) && rename($part, "{$this->base}/{$id}.zip");
        } catch (\Throwable) {
            $isPlaced = false;
        } finally {
            if (!$isPlaced) {
                self::unlinkQuietly($part);
                self::unlinkQuietly($this->notePath($id));
            }
        }
        return $isPlaced ? $id : null;
    }

    /**
     * Deja la petición de volver a una versión.
     *
     * @param string $restores
     * @param array{id:int,username:string} $who
     * @return string|null El id de la petición
     */
    public function putRestore(string $restores, array $who): ?string
    {
        $id = self::newId();
        return $this->put("_{$id}.restore.json", self::encode(['restores' => $restores, 'who' => $who])) ? $id : null;
    }

    /**
     * Copia un archivo de la carpeta a uno nuevo de este usuario. Lo abierto tiene que ser lo que se miró.
     *
     * @param string $from
     * @param string $to No puede existir
     * @param int $maxBytes
     * @return array{status:string,message:string,fix:string,seen:array<string,int>} status, COPIED, MOVED o vacío: hay un problema. seen, para discard()
     */
    public function copyFile(string $from, string $to, int $maxBytes): array
    {
        clearstatcache(true, $from);
        $result = ['status' => '', 'message' => '', 'fix' => 'Sube el .zip como un archivo normal, sin enlaces.', 'seen' => []];
        $seen = @lstat($from);
        if ($seen === false) {
            return ['status' => self::MOVED] + $result;
        }
        $result = ['seen' => self::identity($seen)] + $result;
        if (($seen['mode'] & self::TYPE_MASK) !== self::TYPE_FILE) {
            return ['message' => 'No es un archivo normal: es un enlace simbólico o algo que no se puede leer como un .zip.'] + $result;
        }
        if ($seen['nlink'] !== 1) {
            return ['message' => 'Es un enlace duro a otro archivo del servidor: no se lee.'] + $result;
        }
        if ($seen['size'] > $maxBytes) {
            return ['message' => 'El .zip pesa más de ' . self::megabytes($maxBytes) . '.', 'fix' => 'Que el diseñador comprima solo site/ (y DESIGN.md), sin los originales de su programa.'] + $result;
        }
        $in = $this->openSeen($from, $seen);
        if ($in === null) {
            return @lstat($from) === false || self::hasChanged($from, $seen) ? ['status' => self::MOVED] + $result : ['message' => 'No se puede leer.', 'fix' => 'Revisa los permisos con los que se sube: el dueño de los archivos tiene que poder leerlo. Después, súbelo otra vez.'] + $result;
        }
        try {
            $copied = self::pour($in, $to, $seen['size']);
        } finally {
            fclose($in); //RETORNO-IGNORADO: cerrar la lectura no cambia lo leído
        }
        if ($copied !== $seen['size'] || self::hasChanged($from, $seen)) {
            self::unlinkQuietly($to);
            //Sin cambios en el origen, lo que falló es el destino.
            return self::hasChanged($from, $seen) ? ['status' => self::MOVED] + $result : throw new PublishFailure('not-copied');
        }
        return ['status' => self::COPIED] + $result;
    }

    /**
     * La foto del espejo: una copia archivo a archivo, en una carpeta nueva. Lo listado antes, lo abierto y lo listado después
     * tienen que ser lo mismo: también delata una carpeta cambiada por un enlace mientras se recorría.
     *
     * @param string $to
     * @param string $key La clave con la que se vio quieto
     * @param int $maxFiles
     * @param int $maxBytes
     * @return array{status:string,file:string,message:string,fix:string}
     */
    public function copyMirror(string $to, string $key, int $maxFiles, int $maxBytes): array
    {
        clearstatcache();
        $moved = ['status' => self::MOVED, 'file' => '', 'message' => '', 'fix' => ''];
        $isTruncated = false;
        $entries = self::tree($this->base, $maxFiles, $isTruncated);
        if (self::key($entries) !== $key) {
            return $moved;
        }
        if ($isTruncated) {
            return self::mirrorProblem('', "La carpeta tiene más de {$maxFiles} archivos y carpetas.", 'Sube solo lo que hay en tu site/, sin carpetas de tu herramienta como node_modules/.');
        }
        //Antes de copiar nada: lo que el servidor ejecutaría no llega a estar en la carpeta de trabajo, que cuelga de la aplicación.
        $refused = [];
        foreach ($entries as $relative => $seen) {
            //Una carpeta con ese final («Inter.var») sí se admite, como al importar.
            $forbidden = ($seen['mode'] & self::TYPE_MASK) === self::TYPE_DIRECTORY ? null : MarkRules::forbiddenFileProblem((string) $relative);
            if ($forbidden !== null) {
                $refused[(string) $relative] = $forbidden;
            }
        }
        if ($refused !== []) {
            $first = array_key_first($refused);
            $others = array_slice(array_map(self::shown(...), array_map(strval(...), array_keys($refused))), 1, 20);
            $more = count($refused) - 1 - count($others);
            return self::mirrorProblem((string) $first, $refused[$first]['message'] . ($others !== [] ? ' Hay más: ' . implode(', ', $others) . ($more > 0 ? " y {$more} más" : '') . '.' : ''), $refused[$first]['fix']);
        }
        self::ensureCopyDirectory($to);
        $left = $maxBytes;
        foreach ($entries as $relative => $seen) {
            $relative = (string) $relative;
            if (strlen($relative) > PackageReader::MAX_PATH_LENGTH || substr_count($relative, '/') > PackageReader::MAX_PATH_DEPTH) {
                return self::mirrorProblem(mb_strcut(mb_scrub($relative, 'UTF-8'), 0, 80, 'UTF-8') . '…', 'La ruta es demasiado larga o tiene demasiadas carpetas, una dentro de otra.', 'Acorta los nombres.');
            }
            if (!mb_check_encoding($relative, 'UTF-8') || preg_match('/[:\\\\\p{Cc}\x{061C}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', $relative) === 1) {
                return self::mirrorProblem($relative, 'El nombre lleva caracteres que no se admiten.', 'Cámbialo, sin «:», «\\» ni caracteres raros.');
            }
            $type = $seen['mode'] & self::TYPE_MASK;
            if ($type === self::TYPE_DIRECTORY) {
                //Una carpeta que no se lee parece vacía: sin esto se publicaría el sitio sin lo que tiene.
                if (!is_readable("{$this->base}/{$relative}") || !is_executable("{$this->base}/{$relative}")) {
                    return self::mirrorProblem($relative, 'No se puede leer esa carpeta.', 'Revisa los permisos con los que se sube: el dueño de los archivos tiene que poder leerla.');
                }
                self::ensureCopyDirectory("{$to}/{$relative}");
                continue;
            }
            if ($type !== self::TYPE_FILE || $seen['nlink'] !== 1) {
                return self::mirrorProblem($relative, $type === self::TYPE_FILE ? 'Es un enlace duro a otro archivo del servidor.' : 'No es un archivo normal: es un enlace simbólico o algo que no se puede leer.', 'Bórralo y súbelo como un archivo normal.');
            }
            $left -= $seen['size'];
            if ($left < 0) {
                return self::mirrorProblem('', 'La carpeta pesa más de ' . self::megabytes($maxBytes) . '.', 'Sube solo lo que hay en tu site/, sin los originales de tu programa.');
            }
            $in = $this->openSeen("{$this->base}/{$relative}", $seen);
            if ($in === null) {
                return self::hasChanged("{$this->base}/{$relative}", $seen) ? $moved : self::mirrorProblem($relative, 'No se puede leer.', 'Revisa los permisos con los que se sube: el dueño de los archivos tiene que poder leerlo.');
            }
            try {
                $copied = self::pour($in, "{$to}/{$relative}", $seen['size']);
            } finally {
                fclose($in); //RETORNO-IGNORADO: cerrar la lectura no cambia lo leído
            }
            if ($copied !== $seen['size']) {
                return self::hasChanged("{$this->base}/{$relative}", $seen) ? $moved : throw new PublishFailure('not-copied');
            }
        }
        clearstatcache();
        //Otra vez la lista entera: una carpeta cambiada por un enlace al listar daría la identidad de algo de fuera.
        return self::key(self::tree($this->base, $maxFiles)) === $key ? ['status' => self::COPIED, 'file' => '', 'message' => '', 'fix' => ''] : $moved;
    }

    /**
     * @param string $directory En la carpeta de trabajo
     * @return void
     * @throws PublishFailure
     */
    private static function ensureCopyDirectory(string $directory): void
    {
        try {
            SiteImporter::ensureDirectory($directory);
        } catch (\Exception) {
            throw new PublishFailure('not-copied');
        }
    }

    /**
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return array{status:string,file:string,message:string,fix:string}
     */
    private static function mirrorProblem(string $file, string $message, string $fix): array
    {
        return ['status' => '', 'file' => self::shown($file), 'message' => $message, 'fix' => $fix];
    }

    /**
     * @param array<int|string,int> $stat
     * @return array<string,int>
     */
    public static function identity(array $stat): array
    {
        return array_intersect_key($stat, array_flip(self::IDENTITY));
    }

    /**
     * Quita de la carpeta un archivo ya copiado, si sigue siendo el mismo: puede ser otro con su nombre.
     *
     * @param string $path
     * @param array<int|string,int> $seen Su lstat() al copiarlo: el sistema reutiliza el inodo de un archivo borrado, así que solo no basta
     * @return bool Si ya no está o ya es otro
     */
    public function discard(string $path, array $seen): bool
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || array_filter(self::IDENTITY, fn (string $field): bool => $stat[$field] !== ($seen[$field] ?? null)) !== []) {
            return true;
        }
        self::unlinkQuietly($path);
        clearstatcache(true, $path);
        return @lstat($path) === false;
    }

    /**
     * Quita la ficha del panel de un elemento.
     *
     * @param string $id
     * @return void
     */
    public function discardNote(string $id): void
    {
        self::unlinkQuietly($this->notePath($id));
        self::unlinkQuietly("{$this->base}/_{$id}.restore.json");
    }

    /**
     * Deja el aviso de lo que no se recoge.
     *
     * @param string $text
     * @return array<string,int>|null Su identidad, para quitarlo con discardNotice(); null si no se pudo
     */
    public function putNotice(string $text): ?array
    {
        $stat = $this->put(self::NOTICE_FILE, str_replace("\n", "\r\n", $text)) ? @lstat("{$this->base}/" . self::NOTICE_FILE) : false;
        return $stat !== false ? self::identity($stat) : null;
    }

    /**
     * Quita el aviso si es el que se dejó: otro con su nombre lo puso alguien, y no se toca.
     *
     * @param array<string,int> $seen La de putNotice()
     * @return bool Si ya no está o ya es otro
     */
    public function discardNotice(array $seen): bool
    {
        return $this->discard("{$this->base}/" . self::NOTICE_FILE, $seen);
    }

    /**
     * Deja el resultado junto a lo que subió el diseñador y quita los de los zips más viejos.
     *
     * @param string|null $zipName El nombre del zip; null, el espejo
     * @param string $text
     * @return bool
     */
    public function putResult(?string $zipName, string $text): bool
    {
        //Cortado: con lo que se le añade, un nombre largo no cabría en el disco.
        $name = $zipName === null ? self::MIRROR_RESULT : '_' . mb_strcut((string) preg_replace('/\.zip$/iD', '', $zipName), 0, 200, 'UTF-8') . self::RESULT_SUFFIX;
        //Los saltos de Windows: los abre el Bloc de notas de cualquiera.
        $isPlaced = $this->put($name, str_replace("\n", "\r\n", $text));
        if ($zipName !== null) {
            $results = [];
            foreach (self::names($this->base, self::NAMES_READ) ?? [] as $entry) {
                if (str_starts_with($entry, '_') && str_ends_with($entry, self::RESULT_SUFFIX) && $entry !== self::MIRROR_RESULT) {
                    $stat = @lstat("{$this->base}/{$entry}");
                    if ($stat !== false && ($stat['mode'] & self::TYPE_MASK) !== self::TYPE_DIRECTORY) {
                        $results[$entry] = $entry === $name ? \PHP_INT_MAX : $stat['mtime'];
                    }
                }
            }
            arsort($results);
            foreach (array_keys(array_slice($results, self::RESULTS_KEPT)) as $entry) {
                self::unlinkQuietly("{$this->base}/{$entry}");
            }
        }
        return $isPlaced;
    }

    /**
     * Borra lo que dejó el panel a medias hace más de un día: una subida cortada, o una ficha sin su zip.
     *
     * @return void
     */
    public function removeOrphans(): void
    {
        foreach (self::names($this->base, self::NAMES_READ) ?? [] as $name) {
            $isPart = preg_match('/^\.\d{14}-[0-9a-f]{6}\.zip\.part$/D', $name) === 1 || preg_match('/^\.pcs-[0-9a-f]{12}\.part$/D', $name) === 1;
            $isNote = preg_match('/^_(\d{14}-[0-9a-f]{6})\.json$/D', $name, $match) === 1 && @lstat("{$this->base}/{$match[1]}.zip") === false;
            $stat = $isPart || $isNote ? @lstat("{$this->base}/{$name}") : false;
            if ($stat !== false && self::now() - $stat['ctime'] > self::ORPHAN_SECONDS) {
                self::unlinkQuietly("{$this->base}/{$name}");
            }
        }
    }

    /**
     * Lo que se puede enseñar de un nombre.
     *
     * @param string $name
     * @return string
     */
    public static function shown(string $name): string
    {
        return mb_substr(MarkRules::printable(mb_scrub($name, 'UTF-8')), 0, 120);
    }

    /**
     * @return string
     */
    public static function newId(): string
    {
        return date('YmdHis') . '-' . bin2hex(random_bytes(3));
    }

    /**
     * El id de lo que llegó por SFTP: el mismo mientras espera y en el historial.
     *
     * @param int $time
     * @param string $identity
     * @return string
     */
    private static function idFor(int $time, string $identity): string
    {
        return date('YmdHis', $time) . '-' . substr(hash('sha256', $identity), 0, 6);
    }

    /**
     * @param int $since
     * @return int
     */
    private static function readyIn(int $since): int
    {
        return min(self::STABLE_SECONDS, max(0, self::STABLE_SECONDS - (self::now() - $since)));
    }

    /**
     * Una carpeta llamada «algo.zip» no es un zip: va con el espejo. Un enlace sí: se recoge para rechazarlo.
     *
     * @param string $name
     * @param array<int|string,int> $stat
     * @return bool
     */
    private static function isZip(string $name, array $stat): bool
    {
        return preg_match('/\.zip$/iD', $name) === 1 && ($stat['mode'] & self::TYPE_MASK) !== self::TYPE_DIRECTORY;
    }

    /**
     * @param string $path
     * @return bool
     */
    private static function isPage(string $path): bool
    {
        return preg_match('/\.html$/iD', $path) === 1;
    }

    /**
     * @param string $id
     * @return string
     */
    private function notePath(string $id): string
    {
        return "{$this->base}/_{$id}.json";
    }

    /**
     * Una ficha del panel; null si no está o no es un archivo normal con JSON.
     *
     * @param string $path
     * @return array<mixed>|null
     */
    private function note(string $path): ?array
    {
        $seen = @lstat($path);
        if ($seen === false || ($seen['mode'] & self::TYPE_MASK) !== self::TYPE_FILE || $seen['nlink'] !== 1 || $seen['size'] > self::NOTE_BYTES) {
            return null;
        }
        $in = $this->openSeen($path, $seen);
        if ($in === null) {
            return null;
        }
        $note = json_decode((string) stream_get_contents($in, self::NOTE_BYTES), true);
        fclose($in); //RETORNO-IGNORADO: cerrar la lectura no cambia lo leído
        return is_array($note) ? $note : null;
    }

    /**
     * @param array<mixed> $note
     * @return array{id:int,username:string}|null
     */
    private static function who(array $note): ?array
    {
        $who = $note['who'] ?? null;
        return is_array($who) && is_int($who['id'] ?? null) && is_string($who['username'] ?? null) ? ['id' => $who['id'], 'username' => self::shown($who['username'])] : null;
    }

    /**
     * Abre un archivo y comprueba que es el que se miró; null si no se deja abrir o es otro.
     *
     * @param string $path
     * @param array<int|string,int> $seen Su lstat()
     * @return resource|null
     */
    private function openSeen(string $path, array $seen): mixed
    {
        self::$beforeOpenForTesting?->__invoke($path);
        //«n»: si en medio lo cambian por una tubería, abrirla no espera a nadie.
        $handle = @fopen($path, 'rbn');
        if ($handle === false) {
            return null;
        }
        $opened = fstat($handle);
        foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'ctime'] as $field) {
            if ($opened === false || $opened[$field] !== $seen[$field]) {
                fclose($handle); //RETORNO-IGNORADO: no se ha leído nada
                return null;
            }
        }
        stream_set_blocking($handle, true); //RETORNO-IGNORADO: en un archivo normal da igual
        return $handle;
    }

    /**
     * @param string $path
     * @param array<int|string,int> $seen
     * @return bool
     */
    private static function hasChanged(string $path, array $seen): bool
    {
        clearstatcache(true, $path);
        $now = @lstat($path);
        foreach (['dev', 'ino', 'mode', 'size', 'mtime', 'ctime'] as $field) {
            if ($now === false || $now[$field] !== $seen[$field]) {
                return true;
            }
        }
        return false;
    }

    /**
     * Escribe lo que da un archivo abierto en otro nuevo, sin pasar de lo esperado más un byte: basta para saber que creció.
     *
     * @param resource $in
     * @param string $to
     * @param int $size
     * @return int|false Lo escrito; false si no se pudo
     */
    private static function pour(mixed $in, string $to, int $size): int|false
    {
        //«x»: nunca sobre algo que ya esté.
        $out = @fopen($to, 'xb');
        if ($out === false) {
            return false;
        }
        $copied = @stream_copy_to_stream($in, $out, $size + 1);
        $isWritten = fflush($out);
        return fclose($out) && $isWritten && $copied !== false && @filesize($to) === $copied ? $copied : false;
    }

    /**
     * Escribe un archivo en la carpeta sin seguir lo que haya con ese nombre: se escribe aparte y se le pone el nombre al final.
     *
     * @param string $name
     * @param string $content
     * @return bool
     */
    private function put(string $name, string $content): bool
    {
        $part = sprintf('%s/.pcs-%s.part', $this->base, bin2hex(random_bytes(6)));
        try {
            $out = @fopen($part, 'xb');
            if ($out === false) {
                return false;
            }
            $written = fwrite($out, $content);
            $isPlaced = fclose($out) && $written === strlen($content) && @chmod($part, 0660) && @rename($part, "{$this->base}/{$name}");
        } catch (\Throwable) {
            $isPlaced = false;
        }
        if (!$isPlaced) {
            self::unlinkQuietly($part);
        }
        return $isPlaced;
    }

    /**
     * Los archivos y carpetas del espejo, con su lstat() y sin seguir enlaces.
     *
     * @param string $root
     * @param int $maxFiles
     * @param bool $isTruncated Sale true si hay más de lo admitido: no está todo
     * @return array<string,array<int|string,int>>
     */
    private static function tree(string $root, int $maxFiles, bool &$isTruncated = false): array
    {
        $isTruncated = false;
        $entries = [];
        $pending = [''];
        $budget = ($maxFiles + 1) * self::READ_FACTOR;
        while ($pending !== []) {
            $relative = (string) array_shift($pending);
            $names = self::names($relative === '' ? $root : "{$root}/{$relative}", $budget) ?? [];
            $budget -= count($names);
            foreach ($names as $name) {
                $path = $relative === '' ? $name : "{$relative}/{$name}";
                if (str_starts_with($name, '.') || ($relative === '' && str_starts_with($name, '_'))) {
                    continue;
                }
                $stat = @lstat("{$root}/{$path}");
                if ($stat === false || ($relative === '' && self::isZip($name, $stat))) {
                    continue;
                }
                $entries[$path] = $stat;
                if (count($entries) > $maxFiles) {
                    $isTruncated = true;
                    return $entries;
                }
                if (($stat['mode'] & self::TYPE_MASK) === self::TYPE_DIRECTORY && substr_count($path, '/') <= PackageReader::MAX_PATH_DEPTH) {
                    $pending[] = $path;
                }
            }
            if ($budget <= 0) {
                //Lo oculto no cuenta para el tope, pero sin fin tampoco: se rechaza, no se recorta en silencio.
                $isTruncated = true;
                return $entries;
            }
        }
        return $entries;
    }

    /**
     * Los nombres de una carpeta, ordenados; con readdir y un tope, que scandir la leería entera.
     *
     * @param string $directory
     * @param int $limit
     * @return string[]|null null si no se pudo leer
     */
    private static function names(string $directory, int $limit): ?array
    {
        $handle = @opendir($directory);
        if ($handle === false) {
            return null;
        }
        $names = [];
        while (count($names) < $limit && ($name = readdir($handle)) !== false) {
            if ($name !== '.' && $name !== '..') {
                $names[] = $name;
            }
        }
        closedir($handle); //RETORNO-IGNORADO: no devuelve nada
        sort($names, \SORT_STRING);
        return $names;
    }

    /**
     * La clave de un árbol: cambia con cualquier subida, cambio o borrado, sin leer los contenidos.
     *
     * @param array<string,array<int|string,int>> $entries
     * @return string
     */
    private static function key(array $entries): string
    {
        $hash = hash_init('sha256');
        foreach ($entries as $path => $stat) {
            hash_update($hash, "{$path}\0" . implode('|', array_map(fn (string $field): int => $stat[$field], ['dev', 'ino', 'mode', 'size', 'mtime', 'ctime'])) . "\n"); //RETORNO-IGNORADO: siempre true
        }
        return hash_final($hash);
    }

    /**
     * @param array<string,mixed> $data
     * @return string
     */
    private static function encode(array $data): string
    {
        return json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
    }

    /**
     * @param int $bytes
     * @return string
     */
    public static function megabytes(int $bytes): string
    {
        return max(1, (int) round($bytes / 1048576)) . ' MB';
    }

    /**
     * @param string $path
     * @return void
     */
    private static function unlinkQuietly(string $path): void
    {
        try {
            if (@lstat($path) !== false) {
                unlink($path); //RETORNO-IGNORADO: quien necesita saberlo mira después si sigue
            }
        } catch (\Throwable) {
            return;
        }
    }
}
