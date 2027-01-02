<?php

/**
 * AtlasStore.php
 */

namespace PiecesPHP\Core\Atlas;

/**
 * AtlasStore - El índice de símbolos y el grafo de llamadas de una carpeta, guardado por archivo y al día por huella
 * (ADR 0091, R2a).
 *
 * Guarda, en su carpeta de salida (para src/app, files/atlas/ del repositorio, con su .gitignore: no se versiona), un JSON
 * por archivo fuente con el sha1 de su contenido y lo que SymbolIndex extrajo, y un índice general con el commit, la hora
 * de la última pasada y la huella del analizador. Al refrescar solo vuelve a leer lo que cambió de sha1 y retira lo
 * borrado; si cambia el analizador (su código o FORMAT_VERSION), lo vuelve a leer todo: un índice de otro analizador
 * mentiría. Sin carpeta de salida trabaja en memoria (para las suites que miden la incrementalidad sin escribir).
 *
 * @package     PiecesPHP\Core\Atlas
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class AtlasStore
{
    /**
     * Los trozos de ruta de src/app que no entran en el mapa del código: los que lo recorren aparte (R4) usan estos mismos.
     */
    const APP_EXCLUDED = ['/vendor/', '/local-tests/', '/zz-prueba-', '/app/cache/'];

    const INDEX_FILE = 'index.json';
    const FILES_DIRECTORY = 'files';
    const GITIGNORE = "*\n!.gitignore\n";

    /**
     * Los archivos del propio analizador: si cambia uno, lo guardado ya no vale.
     */
    const ANALYZER_FILES = ['SymbolIndex.php', 'CallGraph.php', 'AtlasStore.php', 'TokenIndex.php', 'AtlasSecrets.php'];

    /**
     * @var self|null
     */
    private static ?self $app = null;

    /**
     * @var array<string,array{symbols:array<int,array<string,mixed>>,calls:array<int,array<string,mixed>>,unindexed:array<int,array{line:int,reason:string}>}>
     */
    private array $extracted = [];

    /**
     * @var array<string,string> archivo => sha1
     */
    private array $hashes = [];

    private ?CallGraph $graph = null;

    /**
     * Si el grafo en memoria salió de una pasada de este proceso que nadie ha invalidado: graph() no vuelve a hacer el
     * sha1 del árbol. refresh() lo hace siempre (Atlas::freshen, antes de cada respuesta de bin/mcp).
     */
    private bool $current = false;

    /**
     * Cuántas veces se ha medido el sha1 del árbol (currentHashes()).
     */
    private int $hashPasses = 0;

    /**
     * @var array<string,mixed>
     */
    private array $lastRun = [];

    /**
     * @param string $sourceRoot La carpeta que se indexa.
     * @param string $relativeTo La carpeta respecto de la que se nombran los archivos (para src/app, src/).
     * @param string|null $outputDirectory Dónde se guarda; null, solo en memoria.
     * @param string[] $excluded Trozos de ruta que no se indexan (para src/app, APP_EXCLUDED).
     */
    public function __construct(
        private string $sourceRoot,
        private string $relativeTo,
        private ?string $outputDirectory = null,
        private array $excluded = []
    ) {
        $this->sourceRoot = rtrim(str_replace('\\', '/', $sourceRoot), '/');
        $this->relativeTo = rtrim(str_replace('\\', '/', $relativeTo), '/');
        $this->outputDirectory = $outputDirectory !== null ? rtrim(str_replace('\\', '/', $outputDirectory), '/') : null;
    }

    /**
     * El de src/app (sin lo de APP_EXCLUDED), guardado en files/atlas/ del repositorio. Uno por proceso.
     *
     * @return self
     */
    public static function app(): self
    {
        if (self::$app === null) {
            $src = rtrim(str_replace('\\', '/', basepath('')), '/');
            self::$app = new self($src . '/app', $src, dirname($src) . '/files/atlas', self::APP_EXCLUDED);
        }
        return self::$app;
    }

    /**
     * Olvida el de src/app (para las suites).
     *
     * @return void
     */
    public static function resetApp(): void
    {
        self::$app = null;
    }

    /**
     * Pone el índice al día: lee lo guardado (la primera vez), vuelve a extraer lo que cambió de sha1, retira lo borrado
     * y, si hubo cambios, guarda. Devuelve qué hizo.
     *
     * @param bool $full Desde cero, sin mirar lo guardado.
     * @param array<string,string>|null $current El sha1 del árbol ya medido en esta misma pregunta (currentHashes()); null,
     *                                           se mide.
     * @return array{files:int,reindexed:int,removed:int,full:bool,milliseconds:float,written:bool}
     */
    public function refresh(bool $full = false, ?array $current = null): array
    {
        $started = hrtime(true);
        $current ??= $this->currentHashes();
        $analyzer = self::analyzerFingerprint();
        $saved = $full ? null : $this->readIndex();
        $reuseSaved = $saved !== null && ($saved['analyzer'] ?? null) === $analyzer && ($saved['format'] ?? null) === SymbolIndex::FORMAT_VERSION;
        if ($full || (!$reuseSaved && $this->hashes === [])) {
            $this->extracted = [];
            $this->hashes = [];
        }
        $known = $reuseSaved && $this->hashes === [] ? (array) ($saved['files'] ?? []) : $this->hashes;
        $reindexed = 0;
        $changed = false;
        foreach ($current as $file => $hash) {
            if (($known[$file] ?? null) === $hash) {
                if (!isset($this->extracted[$file])) {
                    $loaded = $this->readFile($file, $hash);
                    if ($loaded !== null) {
                        $this->extracted[$file] = $loaded;
                        $this->hashes[$file] = $hash;
                        continue;
                    }
                } else {
                    continue;
                }
            }
            $code = (string) @file_get_contents($this->relativeTo . '/' . $file);
            $this->extracted[$file] = SymbolIndex::extract($code, $file);
            $this->hashes[$file] = $hash;
            $this->writeFile($file, $hash, $this->extracted[$file]);
            $reindexed++;
            $changed = true;
        }
        $removed = 0;
        foreach (array_keys(array_diff_key($this->hashes + $known, $current)) as $file) {
            unset($this->extracted[$file], $this->hashes[$file]);
            //Solo se borra el JSON de una ruta que podría salir del disco: una clave de index.json con `..` no borra fuera.
            if (self::isSafeRelative((string) $file)) {
                $this->deleteFile((string) $file);
            }
            $removed++;
            $changed = true;
        }
        ksort($this->extracted);
        $written = false;
        if ($changed || $saved === null || !$reuseSaved) {
            $written = $this->writeIndex($analyzer);
        }
        if ($changed || $this->graph === null) {
            $this->graph = new CallGraph($this->extracted);
        }
        $this->lastRun = [
            'files' => count($current),
            'reindexed' => $reindexed,
            'removed' => $removed,
            'full' => $full || !$reuseSaved,
            'milliseconds' => round((hrtime(true) - $started) / 1e6, 1),
            'written' => $written,
        ];
        $this->current = true;
        return $this->lastRun;
    }

    /**
     * El grafo de la última pasada de este proceso; si no la hay o se invalidó, refresca antes. Quien necesite ver una
     * edición hecha después (un proceso largo) llama a refresh() o a invalidate().
     *
     * @return CallGraph
     */
    public function graph(): CallGraph
    {
        if (!$this->current || $this->graph === null) {
            $this->refresh();
        }
        return $this->graph ?? new CallGraph($this->extracted);
    }

    /**
     * Olvida que el grafo en memoria está al día: el próximo graph() vuelve a mirar el disco.
     *
     * @return void
     */
    public function invalidate(): void
    {
        $this->current = false;
    }

    /**
     * Lo de la última pasada guardada: commit, hora, archivos y si lo guardado está al día con el disco, sin escribir (si no
     * lo está, invalida el grafo en memoria).
     *
     * @param array<string,string>|null $current El sha1 del árbol ya medido en esta misma pregunta (currentHashes()); null,
     *                                           se mide.
     * @return array{upToDate:bool,commit:?string,time:?string,files:int,changed:string[],added:string[],removed:string[],analyzerChanged:bool}
     */
    public function check(?array $current = null): array
    {
        $saved = $this->readIndex();
        $known = is_array($saved['files'] ?? null) ? $saved['files'] : [];
        $current ??= $this->currentHashes();
        $changed = [];
        $added = [];
        foreach ($current as $file => $hash) {
            if (!isset($known[$file])) {
                $added[] = $file;
            } elseif ($known[$file] !== $hash || ($this->outputDirectory !== null && !is_file($this->filePath($file)))) {
                $changed[] = $file;
            }
        }
        $removed = array_values(array_map('strval', array_keys(array_diff_key($known, $current))));
        $analyzerChanged = $saved !== null && (($saved['analyzer'] ?? null) !== self::analyzerFingerprint() || ($saved['format'] ?? null) !== SymbolIndex::FORMAT_VERSION);
        $upToDate = $saved !== null && !$analyzerChanged && $changed === [] && $added === [] && $removed === [];
        if (!$upToDate) {
            //Lo que check() ve cambiado no puede seguir sirviéndose del grafo en memoria (atlas_status pregunta así).
            $this->current = false;
        }
        return [
            'upToDate' => $upToDate,
            'commit' => is_string($saved['commit'] ?? null) ? $saved['commit'] : null,
            'time' => is_string($saved['time'] ?? null) ? $saved['time'] : null,
            'files' => count($current),
            'changed' => $changed,
            'added' => $added,
            'removed' => $removed,
            'analyzerChanged' => $analyzerChanged,
        ];
    }

    /**
     * Una pasada de sha1 por el árbol: archivo => sha1. Quien hace varias preguntas seguidas (atlas_status) la mide una vez y
     * la pasa a check() y a refresh().
     *
     * @return array<string,string>
     */
    public function currentHashes(): array
    {
        $this->hashPasses++;
        $current = [];
        foreach ($this->sourceFiles() as $path) {
            $hash = sha1_file($path);
            if ($hash !== false) {
                $current[$this->relative($path)] = $hash;
            }
        }
        return $current;
    }

    /**
     * Cuántas pasadas de sha1 por el árbol lleva este almacén (para las suites: atlas_status hace una).
     *
     * @return int
     */
    public function hashPasses(): int
    {
        return $this->hashPasses;
    }

    /**
     * Lo que hizo la última pasada de este proceso.
     *
     * @return array<string,mixed>
     */
    public function lastRun(): array
    {
        return $this->lastRun;
    }

    /**
     * Lo extraído de cada archivo (archivo => símbolos, llamadas y lo no indexado), tal como está en memoria.
     *
     * @return array<string,array{symbols:array<int,array<string,mixed>>,calls:array<int,array<string,mixed>>,unindexed:array<int,array{line:int,reason:string}>}>
     */
    public function extracted(): array
    {
        return $this->extracted;
    }

    /**
     * La ruta absoluta de un archivo del índice.
     *
     * @param string $file
     * @return string
     */
    public function absolute(string $file): string
    {
        return $this->relativeTo . '/' . $file;
    }

    /**
     * El sha1 de cada archivo indexado.
     *
     * @return array<string,string>
     */
    public function hashes(): array
    {
        return $this->hashes;
    }

    /**
     * La huella del analizador: su versión de formato y el sha1 de su código.
     *
     * @return string
     */
    public static function analyzerFingerprint(): string
    {
        $parts = [(string) SymbolIndex::FORMAT_VERSION];
        foreach (self::ANALYZER_FILES as $file) {
            $parts[] = (string) @sha1_file(__DIR__ . '/' . $file);
        }
        return sha1(implode('|', $parts));
    }

    //──── Disco ────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return string[]
     */
    private function sourceFiles(): array
    {
        if (!is_dir($this->sourceRoot)) {
            return [];
        }
        $paths = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->sourceRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo || !$entry->isFile()) {
                continue;
            }
            $path = str_replace('\\', '/', $entry->getPathname());
            //Un enlace simbólico podría traer código de fuera de la carpeta: no se indexa.
            if (!str_ends_with($path, '.php') || $entry->isLink()) {
                continue;
            }
            foreach ($this->excluded as $fragment) {
                if (str_contains($path, $fragment)) {
                    continue 2;
                }
            }
            $paths[] = $path;
        }
        sort($paths);
        return $paths;
    }

    /**
     * Si una ruta relativa es de las que lista el disco: sin `..`, sin raíz absoluta y acabada en .php.
     *
     * @param string $file
     * @return bool
     */
    private static function isSafeRelative(string $file): bool
    {
        return str_ends_with($file, '.php') && !str_starts_with($file, '/') && preg_match('#(^|/)\.\.(/|$)#', $file) !== 1 && !str_contains($file, "\0");
    }

    /**
     * @param string $path
     * @return string
     */
    private function relative(string $path): string
    {
        return str_starts_with($path, $this->relativeTo . '/') ? mb_substr($path, mb_strlen($this->relativeTo) + 1) : $path;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function readIndex(): ?array
    {
        if ($this->outputDirectory === null) {
            return null;
        }
        $decoded = json_decode((string) @file_get_contents($this->outputDirectory . '/' . self::INDEX_FILE), true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param string $analyzer
     * @return bool
     */
    private function writeIndex(string $analyzer): bool
    {
        if ($this->outputDirectory === null || !$this->prepareOutput()) {
            return false;
        }
        $root = dirname($this->relativeTo);
        $commit = is_dir($root . '/.git') ? trim((string) @shell_exec('git -C ' . escapeshellarg($root) . ' --no-optional-locks rev-parse --short HEAD 2>/dev/null')) : '';
        $index = [
            'format' => SymbolIndex::FORMAT_VERSION,
            'analyzer' => $analyzer,
            'commit' => $commit !== '' ? $commit : null,
            'time' => date('c'),
            'root' => $this->relative($this->sourceRoot),
            'files' => $this->hashes,
        ];
        ksort($index['files']);
        return @file_put_contents($this->outputDirectory . '/' . self::INDEX_FILE, json_encode($index, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n") !== false;
    }

    /**
     * Lo guardado de un archivo, si su sha1 es el esperado.
     *
     * @param string $file
     * @param string $hash
     * @return array{symbols:array<int,array<string,mixed>>,calls:array<int,array<string,mixed>>,unindexed:array<int,array{line:int,reason:string}>}|null
     */
    private function readFile(string $file, string $hash): ?array
    {
        if ($this->outputDirectory === null) {
            return null;
        }
        $decoded = json_decode((string) @file_get_contents($this->filePath($file)), true);
        if (!is_array($decoded) || ($decoded['sha1'] ?? null) !== $hash || !is_array($decoded['symbols'] ?? null) || !is_array($decoded['calls'] ?? null)) {
            return null;
        }
        return ['symbols' => $decoded['symbols'], 'calls' => $decoded['calls'], 'unindexed' => is_array($decoded['unindexed'] ?? null) ? $decoded['unindexed'] : []];
    }

    /**
     * @param string $file
     * @param string $hash
     * @param array<string,mixed> $extracted
     * @return void
     */
    private function writeFile(string $file, string $hash, array $extracted): void
    {
        if ($this->outputDirectory === null || !$this->prepareOutput()) {
            return;
        }
        $path = $this->filePath($file);
        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0777, true) && !is_dir(dirname($path))) {
            //Sin carpeta no se guarda: la próxima pasada lo vuelve a extraer.
            return;
        }
        //RETORNO-IGNORADO: si no se puede guardar, la próxima pasada lo vuelve a extraer (no hay huella que mienta).
        @file_put_contents($path, json_encode(['file' => $file, 'sha1' => $hash] + $extracted, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * @param string $file
     * @return void
     */
    private function deleteFile(string $file): void
    {
        if ($this->outputDirectory === null) {
            return;
        }
        $path = $this->filePath($file);
        if (is_file($path)) {
            //RETORNO-IGNORADO: el índice general ya no lo nombra; un JSON huérfano no se lee.
            @unlink($path);
        }
    }

    /**
     * @param string $file
     * @return string
     */
    private function filePath(string $file): string
    {
        return $this->outputDirectory . '/' . self::FILES_DIRECTORY . '/' . $file . '.json';
    }

    /**
     * La carpeta de salida con su .gitignore (todo menos él mismo).
     *
     * @return bool
     */
    private function prepareOutput(): bool
    {
        if ($this->outputDirectory === null) {
            return false;
        }
        if (!is_dir($this->outputDirectory) && !@mkdir($this->outputDirectory, 0777, true) && !is_dir($this->outputDirectory)) {
            return false;
        }
        $gitignore = $this->outputDirectory . '/.gitignore';
        if (!is_file($gitignore)) {
            //RETORNO-IGNORADO: sin él, git status lo enseña y quien commitea lo ve.
            @file_put_contents($gitignore, self::GITIGNORE);
        }
        return true;
    }
}
