<?php

/**
 * PublishState.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;

/**
 * PublishState - La carpeta de estado de la publicación del diseño (ADR 0110): el historial, los zips guardados, la carpeta de
 * trabajo, el candado y la nota de lo que está en curso. Solo escribe en ella la tarea; la web la lee.
 *
 * @phpstan-import-type Entry from SitePublisher
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class PublishState
{

    const HISTORY_FILE = 'history.json';
    const MIRROR_FILE = 'mirror.json';
    /** Lo que está en curso: si una pasada lo encuentra, la anterior murió con ello. */
    const CURRENT_FILE = 'current.json';
    const LOCK_FILE = '.lock';
    /** Lo que espera en la carpeta del diseñador, y si vale: la web no llega a ella. */
    const FOLDER_FILE = 'folder.json';
    /** La hora de la última pasada de verdad. */
    const PASS_FILE = 'pass.json';

    const WORK = 'work';
    const PUBLISHED = 'published';
    const REJECTED = 'rejected';
    /** El sitio de antes de la primera publicación: un solo zip, que no se poda. */
    const INITIAL = 'initial';

    const ENTRIES_KEPT = 50;
    const PACKAGES_KEPT = 5;

    /**
     * @var resource|null
     */
    private $lock = null;

    /**
     * @param string $directory Absoluta, sin barra final
     */
    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Por qué este proceso no puede guardar ahí; null si puede, también si falta y la puede crear.
     *
     * @return string|null
     */
    public function writeProblem(): ?string
    {
        clearstatcache();
        if (is_link($this->directory)) {
            return "La carpeta de estado es un enlace simbólico: {$this->directory}. Pon una carpeta normal en su lugar.";
        }
        if (!is_dir($this->directory)) {
            $existing = $this->directory;
            while (@lstat($existing) === false && dirname($existing) !== $existing) {
                $existing = dirname($existing);
            }
            return is_dir($existing) && is_writable($existing) ? null : "Falta la carpeta de estado, {$this->directory}, y no se puede crear. Créala con el dueño de los archivos del sitio.";
        }
        $stat = @lstat($this->directory);
        if ($stat === false || !is_writable($this->directory) || !is_readable($this->directory)) {
            return "No se puede escribir en la carpeta de estado, {$this->directory}: sin historial ni versiones guardadas no se publica. Corrige sus permisos.";
        }
        //Quien escriba aquí puede cambiar lo que se publica después de comprobarlo: solo el dueño.
        if ((function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid()) || ($stat['mode'] & 0022) !== 0) {
            return "La carpeta de estado, {$this->directory}, tiene que ser del usuario que publica, y nadie más puede escribir en ella (modo 2750).";
        }
        //Quien escriba en la que la contiene la puede cambiar entera por otra.
        if (PublishSettings::otherWriters(dirname($this->directory)) !== PublishSettings::WRITERS_NONE) {
            return 'La carpeta que contiene a la de estado, ' . dirname($this->directory) . ', la puede escribir otro usuario, y podría cambiarla por otra. Pon la de estado donde solo escriba el dueño.';
        }
        return null;
    }

    /**
     * Por qué este proceso no puede leer el historial; null si puede o si aún no hay carpeta.
     *
     * @return PublishNotice|null
     */
    public function readProblem(): ?PublishNotice
    {
        clearstatcache();
        if (@lstat($this->directory) === false) {
            return null;
        }
        $file = "{$this->directory}/" . self::HISTORY_FILE;
        return is_dir($this->directory) && is_readable($this->directory) && is_executable($this->directory) && (!is_file($file) || is_readable($file))
            ? null
            : PublishNotice::make('state-unreadable', $this->directory);
    }

    /**
     * Crea la carpeta y las suyas si faltan, y toma el candado. Con false, hay otra pasada en marcha.
     *
     * @return bool
     * @throws \RuntimeException
     */
    public function open(): bool
    {
        $this->ensure($this->directory);
        foreach ([self::PUBLISHED, self::REJECTED, self::INITIAL] as $name) {
            $this->ensure("{$this->directory}/{$name}");
        }
        $lock = @fopen("{$this->directory}/" . self::LOCK_FILE, 'c');
        if ($lock === false) {
            throw new PublishFailure('lock-failed');
        }
        if (!flock($lock, \LOCK_EX | \LOCK_NB)) {
            fclose($lock); //RETORNO-IGNORADO: no se ha escrito nada
            return false;
        }
        $this->lock = $lock;
        //Quien lo pueda abrir puede tomarlo, y parar la cola.
        @chmod("{$this->directory}/" . self::LOCK_FILE, 0600); //RETORNO-IGNORADO: el guion de permisos lo abre a la web, que solo podría pararla
        //Lo que se comprueba y aún no se ha publicado no lo lee nadie más.
        self::ensureWork($this->workDirectory());
        return true;
    }

    /**
     * Crea la carpeta de trabajo, o una de dentro, que solo ve este usuario.
     *
     * @param string $directory
     * @return void
     * @throws PublishFailure
     */
    public static function ensureWork(string $directory): void
    {
        try {
            SiteImporter::ensurePrivateDirectory($directory);
        } catch (\Exception) {
            throw new PublishFailure('work-not-ready');
        }
    }

    /**
     * Suelta el candado.
     *
     * @return void
     */
    public function close(): void
    {
        if ($this->lock !== null) {
            fclose($this->lock); //RETORNO-IGNORADO: el sistema suelta el candado igual
            $this->lock = null;
        }
    }

    /**
     * @return string
     */
    public function workDirectory(): string
    {
        return "{$this->directory}/" . self::WORK;
    }

    /**
     * Borra lo que dejó una pasada muerta, y solo lo que se reconoce como suyo por su nombre.
     *
     * @param string|null $keepID El elemento que se va a retomar
     * @return void
     */
    public function cleanWork(?string $keepID): void
    {
        foreach (@scandir($this->workDirectory()) ?: [] as $name) {
            $path = $this->workDirectory() . "/{$name}";
            $isOwn = preg_match('/^(\d{14}-[0-9a-f]{6})(\.zip)?$/D', $name, $match) === 1;
            try {
                if (preg_match('/^pcs-package-[0-9a-f]{24}$/D', $name) === 1 || ($isOwn && $match[1] !== $keepID)) {
                    if (is_dir($path) && !is_link($path)) {
                        SiteImporter::removeTree($path); //RETORNO-IGNORADO: lo que se resista no estorba
                    } else {
                        unlink($path); //RETORNO-IGNORADO: ídem
                    }
                }
            } catch (\Throwable) {
                //Lo que se resista no estorba: cada elemento trabaja con nombres nuevos.
                continue;
            }
        }
        foreach ([self::PUBLISHED, self::REJECTED, self::INITIAL] as $kind) {
            foreach (@scandir("{$this->directory}/{$kind}") ?: [] as $name) {
                if (preg_match('/^\.\d{14}-[0-9a-f]{6}\.zip\.part$/D', $name) === 1) {
                    @unlink("{$this->directory}/{$kind}/{$name}"); //RETORNO-IGNORADO: una copia a medias no se lee nunca
                }
            }
        }
        foreach (@scandir($this->directory) ?: [] as $name) {
            if (preg_match('/^\.[a-z]+\.json-[0-9a-f]{12}$/D', $name) === 1) {
                @unlink("{$this->directory}/{$name}"); //RETORNO-IGNORADO: una escritura a medias que se queda no se lee nunca
            }
        }
    }

    /**
     * @param string $file Uno de los *_FILE que son JSON
     * @return array<mixed>|null
     */
    public function read(string $file): ?array
    {
        $path = "{$this->directory}/{$file}";
        clearstatcache(true, $path);
        $raw = is_file($path) && !is_link($path) ? @file_get_contents($path) : false;
        $data = $raw !== false ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    /**
     * Escribe un archivo de estado entero, o no lo toca.
     *
     * @param string $file
     * @param array<mixed> $data
     * @return void
     * @throws \RuntimeException
     */
    public function write(string $file, array $data): void
    {
        $content = json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR) . "\n";
        $temporary = "{$this->directory}/.{$file}-" . bin2hex(random_bytes(6));
        $isWritten = @file_put_contents($temporary, $content) === strlen($content) && @chmod($temporary, 0640) && @rename($temporary, "{$this->directory}/{$file}");
        if (!$isWritten) {
            @unlink($temporary); //RETORNO-IGNORADO: el fallo que importa es el de abajo
            throw new PublishFailure('write-failed', $file);
        }
    }

    /**
     * @param string $file
     * @return void
     */
    public function forget(string $file): void
    {
        @unlink("{$this->directory}/{$file}"); //RETORNO-IGNORADO: si no se deja, la pasada siguiente lo da por cortado y lo dice
    }

    /**
     * Las entradas del historial, lo último primero; la de antes de la primera publicación sale de su zip y va la última.
     *
     * @return array<int,Entry>
     */
    public function entries(): array
    {
        $entries = self::validEntries($this->read(self::HISTORY_FILE)) ?? [];
        $initial = $this->initialID();
        if ($initial !== null) {
            $time = @filemtime($this->packagePath(self::INITIAL, $initial));
            $entries[] = ['id' => $initial, 'date' => date('c', $time !== false ? $time : 0), 'origin' => SitePublisher::ORIGIN_INITIAL, 'kind' => SitePublisher::KIND_ZIP, 'name' => '', 'who' => null, 'restores' => null, 'result' => SitePublisher::RESULT_PUBLISHED, 'changes' => null, 'problems' => [], 'moreProblems' => 0, 'signature' => null];
        }
        return $entries;
    }

    /**
     * Aparta el historial si está roto, para empezar otro.
     *
     * @return string|null El nombre con el que se apartó
     * @throws \RuntimeException
     */
    public function setAsideBroken(): ?string
    {
        $path = "{$this->directory}/" . self::HISTORY_FILE;
        clearstatcache(true, $path);
        if (@lstat($path) === false || self::validEntries($this->read(self::HISTORY_FILE)) !== null) {
            return null;
        }
        $name = 'history.broken-' . PublishInbox::newId() . '.json';
        if (!@rename($path, "{$this->directory}/{$name}")) {
            throw new PublishFailure('history-stuck');
        }
        return $name;
    }

    /**
     * @param Entry $entry
     * @return void
     * @throws \RuntimeException
     */
    public function add(array $entry): void
    {
        $entries = self::validEntries($this->read(self::HISTORY_FILE)) ?? [];
        array_unshift($entries, $entry);
        $this->write(self::HISTORY_FILE, ['version' => 1, 'entries' => array_slice($entries, 0, self::ENTRIES_KEPT)]);
    }

    /**
     * La carpeta donde está el zip guardado de ese id (PUBLISHED, REJECTED o INITIAL); null si no hay.
     *
     * @param string $id
     * @return string|null
     */
    public function kindOf(string $id): ?string
    {
        if (preg_match(PublishInbox::ID_PATTERN, $id) !== 1) {
            return null;
        }
        foreach ([self::PUBLISHED, self::REJECTED, self::INITIAL] as $kind) {
            $path = $this->packagePath($kind, $id);
            if (is_file($path) && !is_link($path)) {
                return $kind;
            }
        }
        return null;
    }

    /**
     * @param string $kind
     * @param string $id
     * @return string
     */
    public function packagePath(string $kind, string $id): string
    {
        return "{$this->directory}/{$kind}/{$id}.zip";
    }

    /**
     * El id del zip de antes de la primera publicación; null si aún no lo hay.
     *
     * @return string|null
     */
    public function initialID(): ?string
    {
        foreach (is_dir("{$this->directory}/" . self::INITIAL) ? (@scandir("{$this->directory}/" . self::INITIAL) ?: []) : [] as $name) {
            if (str_ends_with($name, '.zip') && preg_match(PublishInbox::ID_PATTERN, substr($name, 0, -4)) === 1 && $this->kindOf(substr($name, 0, -4)) !== null) {
                return substr($name, 0, -4);
            }
        }
        return null;
    }

    /**
     * Si se ha publicado algo, aunque su zip no se pudiera guardar.
     *
     * @return bool
     */
    public function hasPublished(): bool
    {
        foreach (self::validEntries($this->read(self::HISTORY_FILE)) ?? [] as $entry) {
            if ($entry['result'] === SitePublisher::RESULT_PUBLISHED) {
                return true;
            }
        }
        foreach (@scandir("{$this->directory}/" . self::PUBLISHED) ?: [] as $name) {
            if (str_ends_with($name, '.zip')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pone un zip en su carpeta y deja los PACKAGES_KEPT últimos; el de antes de la primera publicación no se poda.
     *
     * @param string $zip En la carpeta de trabajo
     * @param string $kind
     * @param string $id
     * @return void
     * @throws \RuntimeException
     */
    public function keep(string $zip, string $kind, string $id): void
    {
        $target = $this->packagePath($kind, $id);
        //Copiado, no movido: así nace con el grupo de su carpeta, y la web lo puede dar a descargar.
        $part = "{$this->directory}/{$kind}/.{$id}.zip.part";
        try {
            if (!@copy($zip, $part) || @filesize($part) !== @filesize($zip) || !@chmod($part, 0640) || !@rename($part, $target)) {
                throw new \RuntimeException('no se pudo guardar el zip en la carpeta de estado');
            }
        } finally {
            if (@lstat($part) !== false) {
                @unlink($part); //RETORNO-IGNORADO: cleanWork() lo quita en la pasada siguiente
            }
        }
        @unlink($zip); //RETORNO-IGNORADO: lo que quede en la de trabajo lo quita cleanWork()
        if ($kind === self::INITIAL) {
            return;
        }
        clearstatcache();
        $dates = [];
        foreach (@scandir("{$this->directory}/{$kind}") ?: [] as $name) {
            $path = "{$this->directory}/{$kind}/{$name}";
            if (preg_match('/^\d{14}-[0-9a-f]{6}\.zip$/D', $name) === 1 && !is_link($path) && is_file($path)) {
                //El recién puesto, siempre el primero: varios pueden llevar el mismo segundo.
                $dates[$name] = $path === $target ? \PHP_INT_MAX : (int) @filemtime($path);
            }
        }
        //Con el mismo segundo decide el historial, que va por orden.
        $order = array_flip(array_reverse(array_column($this->entries(), 'id')));
        $names = array_keys($dates);
        usort($names, fn (string $one, string $other): int => [$dates[$other], $order[substr($other, 0, -4)] ?? -1] <=> [$dates[$one], $order[substr($one, 0, -4)] ?? -1]);
        foreach (array_slice($names, self::PACKAGES_KEPT) as $name) {
            @unlink("{$this->directory}/{$kind}/{$name}"); //RETORNO-IGNORADO: uno de más no estorba, y se intenta en la siguiente
        }
    }

    /**
     * Crea una carpeta que la web lee y no escribe, y que los demás usuarios no ven. Una que ya está no se toca.
     *
     * @param string $directory
     * @return void
     * @throws \RuntimeException
     */
    private function ensure(string $directory): void
    {
        clearstatcache(true, $directory);
        if (is_dir($directory) && !is_link($directory)) {
            return;
        }
        if (!InheritedDirectory::create($directory)) {
            throw new PublishFailure('state-not-created');
        }
        //Sin setgid en la de arriba nace con el grupo de este usuario, y la web no la leería.
        $group = @filegroup(dirname($directory));
        if ($group !== false && @filegroup($directory) !== $group) {
            @chgrp($directory, $group); //RETORNO-IGNORADO: si no se deja, el panel dice que no la puede leer, y el guion de permisos lo arregla
        }
        if (!@chmod($directory, 02750)) {
            throw new PublishFailure('state-not-closed');
        }
    }

    /**
     * @param array<mixed>|null $data
     * @return array<int,Entry>|null null si no tiene la forma del historial
     */
    private static function validEntries(?array $data): ?array
    {
        if ($data === null || !is_array($data['entries'] ?? null)) {
            return null;
        }
        $entries = [];
        foreach ($data['entries'] as $raw) {
            $entry = self::validEntry($raw);
            if ($entry === null) {
                return null;
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * @param mixed $raw
     * @return Entry|null
     */
    private static function validEntry(mixed $raw): ?array
    {
        if (!is_array($raw) || !is_array($raw['problems'] ?? null)) {
            return null;
        }
        $id = $raw['id'] ?? null;
        $date = $raw['date'] ?? null;
        $origin = $raw['origin'] ?? null;
        $kind = $raw['kind'] ?? null;
        $name = $raw['name'] ?? null;
        $result = $raw['result'] ?? null;
        $restores = $raw['restores'] ?? null;
        $more = $raw['moreProblems'] ?? null;
        $who = self::validWho($raw['who'] ?? null);
        $changes = self::validChanges($raw['changes'] ?? null);
        if (!is_string($id) || preg_match(PublishInbox::ID_PATTERN, $id) !== 1 || !is_string($date) || !is_string($origin) || !is_string($kind) || !is_string($name) || !is_string($result) || !is_int($more)
            || ($restores !== null && !is_string($restores)) || ($who === null && isset($raw['who'])) || ($changes === null && isset($raw['changes']))) {
            return null;
        }
        //Una entrada de antes no la trae, y vale igual: solo no se puede saber si es la publicada ahora.
        $signature = is_string($raw['signature'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $raw['signature']) === 1 ? $raw['signature'] : null;
        $problems = [];
        foreach ($raw['problems'] as $problem) {
            if (!is_array($problem) || !is_string($problem['level'] ?? null) || !is_string($problem['file'] ?? null) || !is_int($problem['line'] ?? null) || !is_string($problem['message'] ?? null) || !is_string($problem['fix'] ?? null)) {
                return null;
            }
            $problems[] = ['level' => $problem['level'], 'file' => $problem['file'], 'line' => $problem['line'], 'message' => $problem['message'], 'fix' => $problem['fix']];
        }
        return ['id' => $id, 'date' => $date, 'origin' => $origin, 'kind' => $kind, 'name' => $name, 'who' => $who, 'restores' => $restores, 'result' => $result, 'changes' => $changes, 'problems' => $problems, 'moreProblems' => $more, 'signature' => $signature];
    }

    /**
     * @param mixed $who
     * @return array{id:int,username:string}|null
     */
    public static function validWho(mixed $who): ?array
    {
        return is_array($who) && is_int($who['id'] ?? null) && is_string($who['username'] ?? null) ? ['id' => $who['id'], 'username' => $who['username']] : null;
    }

    /**
     * @param mixed $changes
     * @return array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}|null
     */
    public static function validChanges(mixed $changes): ?array
    {
        $counts = is_array($changes) ? ($changes['counts'] ?? null) : null;
        if (!is_array($changes) || !is_array($counts) || !is_array($changes['added'] ?? null) || !is_array($changes['changed'] ?? null) || !is_array($changes['removed'] ?? null) || !is_int($counts['added'] ?? null) || !is_int($counts['changed'] ?? null) || !is_int($counts['removed'] ?? null)) {
            return null;
        }
        return ['first' => ($changes['first'] ?? false) === true, 'added' => array_values(array_filter($changes['added'], is_string(...))), 'changed' => array_values(array_filter($changes['changed'], is_string(...))), 'removed' => array_values(array_filter($changes['removed'], is_string(...))), 'counts' => ['added' => $counts['added'], 'changed' => $counts['changed'], 'removed' => $counts['removed']]];
    }
}
