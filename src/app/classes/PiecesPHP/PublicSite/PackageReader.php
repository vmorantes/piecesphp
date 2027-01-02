<?php

/**
 * PackageReader.php
 */

namespace PiecesPHP\PublicSite;

/**
 * PackageReader - Abre lo que devuelve el diseñador, un .zip o una carpeta, y encuentra su única site/.
 *
 * Un zip se abre entrada a entrada en un temporal propio (0700) que close() borra; una carpeta se lee donde está y nunca se
 * toca. No sabe nada de la terminal: sus errores son problemas con la misma forma que los de SiteImporter, sin rutas del
 * servidor, para enseñarlos donde haga falta.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PackageReader
{

    /** Las entradas que puede traer un zip, contando carpetas y lo que añade un Mac. */
    const MAX_FILES = 5000;

    /** Lo que puede ocupar un zip descomprimido: 300 MB. */
    const MAX_BYTES = 314572800;

    /** Lo que mide una ruta del zip, en bytes y en niveles: más larga no cabe al colocarla, y más honda no se podría borrar. */
    const MAX_PATH_LENGTH = 240;
    const MAX_PATH_DEPTH = 20;

    /** Lo que se mira de una carpeta buscando su site/: que una ruta equivocada no recorra el disco entero. */
    const MAX_SEARCHED = 20000;

    /** Lo que el sistema del diseñador añade al comprimir: ni se escribe ni se mira. */
    const SYSTEM_FILES_PATTERN = '#(^|/)(__MACOSX(/|$)|\.DS_Store$|\._[^/]*$|Thumbs\.db$|desktop\.ini$|Icon\r$)#i';

    /** Las señales que paran la orden y dejan borrar antes el temporal. Con SIGKILL no se puede: su nombre no lo usa ninguna otra apertura. */
    const STOP_SIGNALS = ['SIGINT', 'SIGTERM', 'SIGHUP'];

    /**
     * Los temporales que este proceso tiene sin borrar, y el proceso que los creó: un hijo no borra los de su padre.
     *
     * @var array<string,int>
     */
    private static $alive = [];

    /**
     * Las señales con el manejador puesto, y si antes se atendían de forma asíncrona; null, sin poner.
     *
     * @var array{signals:int[],async:bool,handler:\Closure}|null
     */
    private static $watch = null;

    /**
     * @var string|null
     */
    private $temporary = null;

    /**
     * @var string|null
     */
    private $folder = null;

    /**
     * @param string|null $temporaryRoot null, la carpeta temporal del sistema
     * @param int $maxFiles
     * @param int $maxBytes
     */
    public function __construct(
        private readonly ?string $temporaryRoot = null,
        private readonly int $maxFiles = self::MAX_FILES,
        private readonly int $maxBytes = self::MAX_BYTES,
    ) {
    }

    public function __destruct()
    {
        $this->close(); //RETORNO-IGNORADO: al destruirse no queda a quién decírselo
    }

    /**
     * La carpeta que contiene site/, tras un open() sin problema.
     *
     * @return string
     * @throws \RuntimeException
     */
    public function folder(): string
    {
        return $this->folder ?? throw new \RuntimeException('no hay ningún paquete abierto');
    }

    /**
     * Abre el paquete. Con un problema no queda nada abierto ni ningún temporal.
     *
     * @param string $package Ruta absoluta del .zip o de la carpeta
     * @return array{level:string,file:string,line:int,message:string,fix:string}|null null si se abrió
     */
    public function open(string $package): ?array
    {
        $this->close(); //RETORNO-IGNORADO: lo de una apertura anterior; un temporal que se resista no impide abrir otro
        $name = basename($package);
        try {
            $problem = match (true) {
                is_dir($package) => $this->find($package, $name),
                is_file($package) => $this->extract($package, $name) ?? $this->find("{$this->temporary}/content", $name),
                default => self::problem($name, 'No encuentro ese paquete.', 'Revisa la ruta: tiene que ser el .zip o la carpeta que devolvió el diseñador.'),
            };
        } catch (\Throwable) {
            //Sin el texto de la excepción: llevaría rutas del servidor.
            $problem = self::problem($name, 'No se pudo abrir el paquete: falló la lectura o la escritura en la carpeta temporal.', 'Revisa los permisos del paquete y el espacio libre, y repite.');
        }
        if ($problem !== null) {
            $this->close(); //RETORNO-IGNORADO: el problema que importa es el del paquete
        }
        return $problem;
    }

    /**
     * Borra el temporal de esta apertura. Una carpeta dada como paquete no se toca.
     *
     * @return bool false si quedó algo sin borrar
     */
    public function close(): bool
    {
        $temporary = $this->temporary;
        $this->temporary = null;
        $this->folder = null;
        return $temporary === null || self::removeTemporary($temporary);
    }

    /**
     * Una carpeta temporal nueva, con un nombre que no se adivina y modo 0700.
     *
     * @param string|null $root null, la del sistema
     * @return string
     * @throws \RuntimeException
     */
    public static function temporaryDirectory(?string $root = null): string
    {
        $directory = rtrim($root ?? sys_get_temp_dir(), '/') . '/pcs-package-' . bin2hex(random_bytes(12));
        if (@lstat($directory) !== false) {
            throw new \RuntimeException('la carpeta temporal ya existía');
        }
        self::$alive[$directory] = (int) getmypid();
        self::watchSignals();
        SiteImporter::ensurePrivateDirectory($directory);
        //Un exit() o un error fatal no destruyen los objetos: sin esto, el temporal se quedaría.
        register_shutdown_function(static function () use ($directory): void {
            self::removeTemporary($directory); //RETORNO-IGNORADO: el proceso termina; no queda a quién decírselo
        });
        return $directory;
    }

    /**
     * Borra una carpeta de temporaryDirectory(), y ninguna otra.
     *
     * @param string $directory
     * @return bool Si ya no está
     */
    public static function removeTemporary(string $directory): bool
    {
        if (preg_match('#/pcs-package-[0-9a-f]{24}$#D', $directory) !== 1) {
            return false;
        }
        //El hijo hereda los objetos y las funciones de cierre de su padre, que lo sigue usando.
        if ((self::$alive[$directory] ?? getmypid()) !== getmypid()) {
            return false;
        }
        try {
            return SiteImporter::removeTree($directory) === 0;
        } catch (\Throwable) {
            return false;
        } finally {
            unset(self::$alive[$directory]);
            if (self::$alive === []) {
                self::unwatchSignals();
            }
        }
    }

    /**
     * Mientras haya un temporal, una señal lo borra antes de parar el proceso. Solo en la terminal, y solo las señales que nadie
     * atiende ya. SIGHUP, solo con una terminal delante: nohup la deja ignorada, PHP no lo distingue, y atenderla cortaría la orden.
     *
     * @return void
     */
    private static function watchSignals(): void
    {
        if (self::$watch !== null || \PHP_SAPI !== 'cli' || !function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            return;
        }
        $signals = [];
        $handler = self::stop(...);
        $hasTerminal = array_filter([0, 1, 2], fn (int $descriptor): bool => @posix_isatty($descriptor)) !== [];
        foreach (self::STOP_SIGNALS as $name) {
            $signal = (int) constant($name);
            if (($hasTerminal || $name !== 'SIGHUP') && pcntl_signal_get_handler($signal) === \SIG_DFL && pcntl_signal($signal, $handler)) {
                $signals[] = $signal;
            }
        }
        self::$watch = ['signals' => $signals, 'async' => pcntl_async_signals(), 'handler' => $handler];
        pcntl_async_signals(true); //RETORNO-IGNORADO: devuelve cómo estaba, ya guardado
    }

    /**
     * @return void
     */
    private static function unwatchSignals(): void
    {
        if (self::$watch === null) {
            return;
        }
        foreach (self::$watch['signals'] as $signal) {
            //Si otro puso el suyo entre medias, se queda.
            if (pcntl_signal_get_handler($signal) === self::$watch['handler']) {
                pcntl_signal($signal, \SIG_DFL); //RETORNO-IGNORADO: si no vuelve, stop() sin temporales para el proceso igual
            }
        }
        pcntl_async_signals(self::$watch['async']); //RETORNO-IGNORADO: devuelve cómo estaba
        self::$watch = null;
    }

    /**
     * Borra los temporales y deja que la señal haga lo suyo: quien lanzó la orden ve que la paró una señal.
     *
     * @param int $signal
     * @return void
     */
    private static function stop(int $signal): void
    {
        foreach (array_keys(self::$alive) as $directory) {
            self::removeTemporary($directory); //RETORNO-IGNORADO: el proceso termina; no queda a quién decírselo
        }
        pcntl_signal($signal, \SIG_DFL); //RETORNO-IGNORADO: si falla, el exit() de abajo termina igual
        posix_kill((int) getmypid(), $signal); //RETORNO-IGNORADO: ídem
        exit(128 + $signal);
    }

    /**
     * Abre el zip en $this->temporary/content. Primero se miran todas las entradas; si una no vale, no se escribe ninguna.
     *
     * @param string $zip
     * @param string $name
     * @return array{level:string,file:string,line:int,message:string,fix:string}|null
     */
    private function extract(string $zip, string $name): ?array
    {
        if (!class_exists(\ZipArchive::class)) {
            return self::problem($name, 'Este PHP no tiene la extensión zip: no se puede abrir.', 'Descomprime el zip a mano y da la carpeta.');
        }
        $archive = new \ZipArchive();
        //Un archivo vacío no llega a open(): PHP lo admite como un zip nuevo, con un aviso.
        if ((int) filesize($zip) === 0 || $archive->open($zip, \ZipArchive::RDONLY) !== true) {
            return self::problem($name, 'No es un .zip que se pueda abrir.', 'Si es de otro tipo (.rar, .7z), descomprímelo y da la carpeta; si es un .zip, llegó dañado: pídelo otra vez.');
        }
        try {
            if ($archive->numFiles > $this->maxFiles) {
                return self::problem($name, "El zip trae {$archive->numFiles} entradas, y el tope es {$this->maxFiles}.", 'Que el diseñador comprima solo site/ (y DESIGN.md), sin carpetas de su herramienta como node_modules/ o .git/.');
            }
            $tooBig = self::problem($name, 'El zip descomprimido pasa de ' . (int) round($this->maxBytes / 1048576) . ' MB.', 'Que el diseñador comprima solo site/ (y DESIGN.md), sin los originales de su programa.');
            $entries = [];
            $seen = [];
            $directories = [];
            $total = 0;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $stat = $archive->statIndex($index);
                $entry = is_array($stat) ? (string) $stat['name'] : '';
                $size = is_array($stat) ? (int) $stat['size'] : -1;
                //Ni se escribe ni se juzga: el gemelo «._nombre» de un Mac es más largo que su archivo, y su icono lleva un control.
                if (preg_match(self::SYSTEM_FILES_PATTERN, $entry) === 1) {
                    continue;
                }
                if (strlen($entry) > self::MAX_PATH_LENGTH || substr_count($entry, '/') > self::MAX_PATH_DEPTH) {
                    return self::problem(mb_strcut($entry, 0, 80, 'UTF-8') . '…', 'El zip trae una ruta demasiado larga o con demasiadas carpetas, una dentro de otra.', 'Que el diseñador acorte los nombres, o comprima solo site/ (y DESIGN.md).');
                }
                if (!self::isSafePath($entry)) {
                    return self::problem($entry, 'El zip trae una ruta que no se admite.', 'Que el diseñador cambie ese nombre, sin «:», «\\» ni caracteres raros, y vuelva a comprimir la carpeta con el programa de su sistema.');
                }
                $system = 0;
                $attributes = 0;
                //La marca de enlace se mira venga del sistema que venga: el campo del sistema también lo escribe quien hace el zip.
                if ($archive->getExternalAttributesIndex($index, $system, $attributes) && (($attributes >> 16) & 0170000) === 0120000) {
                    return self::problem($entry, 'El zip trae un enlace simbólico.', 'Que el diseñador ponga el archivo de verdad en su lugar.');
                }
                $key = rtrim($entry, '/');
                //Una entrada crea también las carpetas que la contienen, y el zip no las cuenta.
                for ($parent = dirname($key); $parent !== '.' && !isset($directories[$parent]); $parent = dirname($parent)) {
                    $directories[$parent] = true;
                }
                if (count($directories) > $this->maxFiles) {
                    return self::problem($name, "El zip trae más de {$this->maxFiles} carpetas.", 'Que el diseñador comprima solo site/ (y DESIGN.md), sin carpetas de su herramienta como node_modules/ o .git/.');
                }
                if (isset($seen[$key])) {
                    return self::problem($entry, 'El zip trae dos veces el mismo archivo.', 'Que el diseñador vuelva a comprimir la carpeta desde cero.');
                }
                $seen[$key] = true;
                if ($size < 0 || $size > $this->maxBytes - $total) {
                    return $tooBig;
                }
                $total += $size;
                $entries[$index] = ['name' => $entry, 'size' => $size];
            }
            $this->temporary = self::temporaryDirectory($this->temporaryRoot);
            SiteImporter::ensureDirectory("{$this->temporary}/content");
            foreach ($entries as $index => $entry) {
                $target = "{$this->temporary}/content/{$entry['name']}";
                if (str_ends_with($target, '/')) {
                    SiteImporter::ensureDirectory(rtrim($target, '/'));
                    continue;
                }
                $problem = self::extractEntry($archive, $index, $entry, $target);
                if ($problem !== null) {
                    return $problem;
                }
            }
        } finally {
            $archive->close(); //RETORNO-IGNORADO: se abrió en solo lectura
        }
        return null;
    }

    /**
     * Escribe una entrada como archivo normal (los permisos del zip no se miran), sin pasar nunca del tamaño que declara.
     *
     * @param \ZipArchive $archive
     * @param int $index
     * @param array{name:string,size:int} $entry
     * @param string $target
     * @return array{level:string,file:string,line:int,message:string,fix:string}|null
     */
    private static function extractEntry(\ZipArchive $archive, int $index, array $entry, string $target): ?array
    {
        $unreadable = self::problem($entry['name'], 'Esa entrada del zip no se puede leer: está dañada, tiene contraseña o su nombre no vale en este equipo.', 'Que el diseñador vuelva a comprimir la carpeta, sin contraseña.');
        $stream = false;
        $out = false;
        try {
            SiteImporter::ensureDirectory(dirname($target));
            $stream = $archive->getStreamIndex($index);
            //«x»: nunca sobre algo que ya esté.
            $out = $stream !== false ? fopen($target, 'xb') : false;
            if ($stream === false || $out === false) {
                return $unreadable;
            }
            //Un byte más de lo declarado basta para saber que mentía, sin escribir el resto.
            $written = stream_copy_to_stream($stream, $out, $entry['size'] + 1);
        } catch (\Throwable) {
            return $unreadable;
        } finally {
            if (is_resource($stream)) {
                fclose($stream); //RETORNO-IGNORADO: cerrar la lectura no cambia lo leído
            }
            $closed = is_resource($out) && fclose($out);
        }
        //La biblioteca comprueba el CRC al leer: un contenido dañado llega aquí como false, o como excepción arriba.
        if ($written === false || !$closed) {
            return $unreadable;
        }
        if ($written !== $entry['size']) {
            return self::problem($entry['name'], 'Esa entrada del zip no tiene el tamaño que dice, o no cupo en el disco.', 'Mira el espacio libre; si sobra, el zip está dañado: pídelo otra vez.');
        }
        return null;
    }

    /**
     * Una ruta relativa que no se sale de su carpeta, en ningún sistema, y que se lee como es: sin caracteres de control,
     * invisibles ni de los que cambian el sentido del texto.
     *
     * @param string $path
     * @return bool
     */
    private static function isSafePath(string $path): bool
    {
        return $path !== '' && !str_starts_with($path, '/') && !str_contains($path, '\\') && !str_contains($path, "\0")
            && mb_check_encoding($path, 'UTF-8') && preg_match('/[:\p{Cc}\x{061C}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', $path) !== 1 && !in_array('..', explode('/', $path), true);
    }

    /**
     * Deja en $this->folder la carpeta que contiene la única site/ con alguna página. No entra en enlaces, en lo oculto, en
     * node_modules/ ni dentro de una site/ ya encontrada.
     *
     * @param string $root
     * @param string $name
     * @return array{level:string,file:string,line:int,message:string,fix:string}|null
     */
    private function find(string $root, string $name): ?array
    {
        $root = realpath($root);
        if ($root === false) {
            return self::problem($name, 'No se puede leer esa carpeta.', 'Revisa sus permisos.');
        }
        $found = [];
        $pending = [''];
        $searched = 0;
        while ($pending !== []) {
            $relative = array_shift($pending);
            $directory = $relative === '' ? $root : "{$root}/{$relative}";
            foreach (scandir($directory) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (++$searched > max(self::MAX_SEARCHED, $this->maxFiles)) {
                    return self::problem($name, 'Esa carpeta tiene demasiados archivos para buscar site/ en ella.', 'Da la carpeta que contiene site/, no una de más arriba.');
                }
                $path = "{$directory}/{$entry}";
                $inside = $relative === '' ? $entry : "{$relative}/{$entry}";
                if (!is_dir($path) || $entry === 'node_modules' || preg_match(DesignerKit::HIDDEN_PATTERN, $entry) === 1) {
                    continue;
                }
                if (is_link($path)) {
                    if ($entry === DesignerKit::SITE_DIRECTORY) {
                        return self::problem($inside, 'site/ es un enlace simbólico.', 'Copia la carpeta del paquete con archivos y carpetas normales.');
                    }
                    continue;
                }
                if ($entry !== DesignerKit::SITE_DIRECTORY) {
                    $pending[] = $inside;
                } elseif (array_filter(scandir($path) ?: [], fn (string $page): bool => str_ends_with($page, '.html')) !== []) {
                    $found[$inside . '/'] = $directory;
                }
            }
        }
        if ($found === []) {
            return self::problem($name, 'No trae ninguna carpeta site/ con páginas .html.', 'Tiene que haber una carpeta llamada site, en minúsculas, con index.html dentro. Si diste la propia site/, da la carpeta que la contiene.');
        }
        if (count($found) > 1) {
            return self::problem($name, 'Trae ' . count($found) . ' carpetas site/ y no se sabe cuál es la buena: ' . implode(', ', array_slice(array_keys($found), 0, 5)) . '.', 'Deja solo una, o da la carpeta que contiene la buena.');
        }
        $this->folder = array_values($found)[0];
        return null;
    }

    /**
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return array{level:string,file:string,line:int,message:string,fix:string}
     */
    private static function problem(string $file, string $message, string $fix): array
    {
        return ['level' => 'error', 'file' => MarkRules::printable(mb_scrub($file, 'UTF-8')), 'line' => 0, 'message' => MarkRules::printable(mb_scrub($message, 'UTF-8')), 'fix' => $fix];
    }
}
