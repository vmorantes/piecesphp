<?php

/**
 * SiteUpdater.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;

/**
 * SiteUpdater - `bin/cli public-site-update`: recibe lo que devuelve el diseñador, en este orden: abrir, comprobar, importar
 * (SiteImporter) y rehacer files/design/adaptado/ desde el sitio recién importado (SiteExporter), y dice qué cambió.
 *
 * Todo lo que puede parar la orden se mira antes de importar. adaptado/ no tiene más respaldo que git: con cambios sin
 * commitear la orden se para, y la carpeta vieja no se borra hasta que la nueva está en su sitio.
 *
 * Si el proceso muere entre los dos cambios de nombre, la vieja queda como .adaptado.pcs-anterior-*: run() la devuelve al
 * empezar; con check=yes solo lo dice, y no escribe nada en el repositorio. Lo que quede con los otros prefijos es basura de una orden muerta y se borra.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteUpdater
{

    const ADAPTED_NAME = 'adaptado';

    /** Los archivos que se nombran en una parada o un aviso; del resto se dice cuántos son. */
    const LISTED_FILES = 10;

    /** Las versiones de un archivo del proyecto que se miran en la historia, y el tamaño desde el que no se comparan. */
    const HISTORY_VERSIONS = 200;
    const HISTORY_BYTES = 8388608;

    /** La copia del sitio que el proyecto versiona, relativa a la raíz. */
    const ADAPTED_DIRECTORY = SiteExporter::DESIGN_DIRECTORY . '/' . self::ADAPTED_NAME;

    /** Las carpetas de trabajo, hermanas de adaptado/. Solo «anterior» puede guardar algo que no esté en otro sitio. */
    const NEW_PREFIX = '.' . self::ADAPTED_NAME . '.pcs-nueva-';
    const PREVIOUS_PREFIX = '.' . self::ADAPTED_NAME . '.pcs-anterior-';
    const DELETING_PREFIX = '.' . self::ADAPTED_NAME . '.pcs-borrando-';

    const RECOVERED_MESSAGE = 'Una orden anterior se cortó a mitad y ' . self::ADAPTED_DIRECTORY . '/ no estaba en su sitio: se ha devuelto.';
    const TO_RECOVER_MESSAGE = 'Una orden anterior se cortó a mitad y ' . self::ADAPTED_DIRECTORY . '/ no está en su sitio: la orden de verdad la devolverá.';
    const OTHER_SITE_MESSAGE = self::ADAPTED_DIRECTORY . '/ es de otro sitio, y pasará a ser del que se recibe.';
    const SAME_NAME_MESSAGE = 'Hay otro archivo que se llama igual salvo por las mayúsculas: en Windows y en Mac son el mismo, y uno de los dos se pierde.';

    /**
     * Se llama con «open» antes de abrir el paquete y con el nombre de cada paso de refresh(), justo antes de darlo. Solo para las suites, que lo cortan ahí.
     *
     * @var (callable(string): void)|null
     */
    private static $stepForTesting = null;

    /**
     * @var string
     */
    private $root;

    /**
     * @var string
     */
    private $viewRoot;

    /**
     * @var string
     */
    private $staticsRoot;

    /**
     * @var array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    private $problems = [];

    /**
     * Los avisos propios: se conservan cuando los problemas de la importación sustituyen a los de la comprobación.
     *
     * @var array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    private $notes = [];

    /**
     * Los archivos del proyecto que llegaron en una versión anterior: ruta relativa a site/ => el de ahora, que es el que vale.
     *
     * @var array<string,string>
     */
    private $currentFiles = [];

    /**
     * Si un fallo inesperado pilla a la importación en marcha, no se puede decir que no se ha tocado nada.
     *
     * @var bool
     */
    private $isImporting = false;

    /**
     * @var string
     */
    private $backupRoot;

    /**
     * @var CheckLimits|null
     */
    private $limits = null;

    /**
     * @param (callable(string): void)|null $step
     * @return void
     */
    public static function stepForTesting(?callable $step): void
    {
        self::$stepForTesting = $step;
    }

    /**
     * @param string $package El .zip o la carpeta, relativa a la raíz o absoluta
     * @param string|null $site null, el del paquete, el de adaptado/ o el activo, en ese orden
     * @param string|null $repositoryRoot null, la raíz del repositorio
     * @param string|null $viewRoot null, app/view
     * @param string|null $staticsRoot null, statics
     * @param string|null $backupRoot null, SiteImporter::BACKUP_DIRECTORY
     * @param string|null $temporaryRoot null, la carpeta temporal del sistema
     * @param string|null $kitDirectory null, el kit del framework
     * @param string|null $cacheRoot null, app/cache/public-site
     */
    public function __construct(
        private readonly string $package,
        private readonly ?string $site = null,
        ?string $repositoryRoot = null,
        ?string $viewRoot = null,
        ?string $staticsRoot = null,
        ?string $backupRoot = null,
        private readonly ?string $temporaryRoot = null,
        private readonly ?string $kitDirectory = null,
        private readonly ?string $cacheRoot = null,
    ) {
        $root = $repositoryRoot ?? dirname(rtrim(basepath(), '/'));
        $this->root = rtrim(realpath($root) ?: $root, '/');
        $this->viewRoot = rtrim($viewRoot ?? basepath('app/view'), '/');
        $this->staticsRoot = rtrim($staticsRoot ?? basepath('statics'), '/');
        $this->backupRoot = rtrim($backupRoot ?? basepath(SiteImporter::BACKUP_DIRECTORY), '/');
    }

    /**
     * Recibe el paquete. `ok` es si la orden terminó entera (con $onlyCheck, si terminaría); `placed`, si el sitio se colocó:
     * con placed y sin ok, falta rehacer adaptado/ y repetir la orden lo termina.
     *
     * @param bool $onlyCheck true (`check=yes`): no coloca nada
     * @param bool $removePages true (`remove-pages=yes`): quitar las páginas que el paquete no trae
     * @return array{ok:bool,placed:bool,site:string|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,changes:array{first:bool,added:string[],changed:string[],removed:string[],pages:string[],allPages:bool,total:int}|null,backup:string|null,pruned:string[]}
     */
    public function run(bool $onlyCheck = false, bool $removePages = false): array
    {
        $this->problems = [];
        $this->notes = [];
        $this->isImporting = false;
        $this->currentFiles = [];
        $result = ['ok' => false, 'placed' => false, 'site' => null, 'problems' => [], 'changes' => null, 'backup' => null, 'pruned' => []];
        if (!Repository::exists($this->root)) {
            $this->error('', 'Esta orden es del equipo de desarrollo, no de un servidor: necesita el repositorio de git del proyecto, y aquí no lo hay (o git no lo puede leer, o no tiene ningún commit).', 'Recibe el diseño en tu copia de trabajo del proyecto, commitéalo y publícalo como el resto del código.');
            $result['problems'] = $this->problems;
            return $result;
        }
        //Dos órdenes a la vez en el mismo proyecto se pisarían las carpetas de trabajo. Se bloquea la propia carpeta: no deja
        //ningún archivo, y el sistema lo suelta aunque el proceso muera. Donde una carpeta no se puede abrir, no hay bloqueo.
        $lock = @fopen($this->root, 'r');
        if ($lock !== false && !flock($lock, \LOCK_EX | \LOCK_NB)) {
            $this->error('', 'Ya hay otra orden public-site-update en marcha.', 'Espera a que termine y repite.');
            $result['problems'] = $this->problems;
            return $result;
        }
        $reader = new PackageReader($this->temporaryRoot);
        try {
            $this->receive($reader, $onlyCheck, $removePages, $result);
        } catch (\Throwable $e) {
            $result['ok'] = false;
            $this->error('', 'La orden se paró por un fallo inesperado: ' . self::reason($e), $result['placed'] ? 'El sitio ya está colocado. Repite la orden con el mismo paquete.' : ($this->isImporting ? 'Falló al colocar el sitio: mira con «git status» si llegó a cambiar, y repite la orden.' : 'No se ha tocado nada.'));
        } finally {
            $this->limits?->restore();
            $this->limits = null;
            if (!$reader->close()) {
                $this->warning('', 'No se pudo borrar la carpeta temporal del paquete.', 'Está en la carpeta temporal del sistema y se llama pcs-package-…: bórrala a mano.');
            }
            if ($lock !== false) {
                fclose($lock); //RETORNO-IGNORADO: el sistema suelta el bloqueo al acabar el proceso
            }
        }
        $result['problems'] = $this->problems;
        return $result;
    }

    /**
     * Los pasos de la orden, con el repositorio comprobado y el bloqueo tomado.
     *
     * @param PackageReader $reader
     * @param bool $onlyCheck
     * @param bool $removePages
     * @param array{ok:bool,placed:bool,site:string|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,changes:array{first:bool,added:string[],changed:string[],removed:string[],pages:string[],allPages:bool,total:int}|null,backup:string|null,pruned:string[]} $result
     * @return void
     */
    private function receive(PackageReader $reader, bool $onlyCheck, bool $removePages, array &$result): void
    {
        if (!$this->checkDesignDirectory()) {
            return;
        }
        //Antes de abrir el paquete: puede ser la propia adaptado/.
        $adapted = $this->recover($onlyCheck);
        $before = $onlyCheck ? [] : self::fingerprints($adapted);
        $package = SiteExporter::fromRoot($this->package, $this->root);
        //Antes de leer nada del paquete: unos KB hechos a propósito llegaban a gigas.
        $limits = $this->limits = new CheckLimits();
        self::step('open');
        $problem = $reader->open(rtrim($package, '/') === $this->root . '/' . self::ADAPTED_DIRECTORY ? $adapted : $package);
        if ($problem !== null) {
            $this->problems[] = $problem;
            return;
        }
        $folder = $reader->folder();
        $oversized = SiteImporter::manifestProblem($folder);
        if ($oversized !== null) {
            $this->problems[] = $oversized;
            return;
        }
        $siteRoot = "{$folder}/" . DesignerKit::SITE_DIRECTORY;
        $isAdapted = realpath($folder) === realpath($adapted);
        $site = $this->siteName($folder, $adapted);
        if ($site === null) {
            return;
        }
        $result['site'] = $site;
        $this->findOldProjectFiles($siteRoot, $site, $isAdapted);
        $importer = new SiteImporter($folder, $site, $this->viewRoot, $this->staticsRoot, $this->backupRoot, null, $this->cacheRoot, $this->currentFiles);
        $checked = $importer->check();
        array_push($this->problems, ...($removePages ? SiteImporter::withoutLostPageWarnings($checked) : $checked));
        if (!$isAdapted) {
            array_push($this->problems, ...SiteImporter::oldKitProblems($siteRoot));
        }
        $this->checkNames($folder);
        if ($this->hasErrors()) {
            return;
        }
        $result['changes'] = self::changes($folder, "{$this->viewRoot}/{$site}", "{$this->staticsRoot}/{$site}", $this->currentFiles);
        if ($importer->lostPages() !== [] && !$removePages) {
            $this->problems[] = $importer->lostPagesProblem();
        }
        $this->checkUnsaved($isAdapted);
        $this->checkWritable($site);
        $this->checkTrace($folder);
        if ($this->hasErrors()) {
            return;
        }
        $this->warnUnsavedSite($site, $folder);
        if ($onlyCheck) {
            $result['ok'] = true;
            return;
        }

        //Lo que se coloca ya cupo en los topes.
        $limits->lift();
        $this->isImporting = true;
        $import = $importer->import($removePages);
        $this->isImporting = false;
        //Los de la importación repiten los de check(): se enseñan una vez. El del kit no va con la propia adaptado/.
        $this->problems = array_merge($this->notes, array_values(array_filter($import['problems'], fn (array $p): bool => !$isAdapted || $p['message'] !== SiteImporter::OLD_KIT_MESSAGE)));
        if (!$import['ok']) {
            return;
        }
        $result['placed'] = true;
        $result['backup'] = $import['backup'];
        $result['pruned'] = $import['pruned'];
        try {
            $this->refresh($site, $before);
            $result['ok'] = true;
        } catch (\Throwable $e) {
            $state = $this->workDirectories([self::PREVIOUS_PREFIX]) !== [] && !is_dir($adapted) ? 'quedó apartada en ' . SiteExporter::DESIGN_DIRECTORY . '/ (la orden siguiente la devuelve)' : 'sigue como estaba';
            $this->error(self::ADAPTED_DIRECTORY . '/', 'El sitio ya está colocado, pero ' . self::ADAPTED_DIRECTORY . "/ no se pudo poner al día y {$state}: " . self::reason($e), 'Corrige esa causa y repite la misma orden con el mismo paquete: lo termina.');
        }
    }

    /**
     * files/design/ tiene que ser una carpeta de verdad y dejarse escribir, y adaptado/, si está, una carpeta de verdad: lo
     * exige el último paso, y para entonces el sitio ya estaría colocado. Una adaptado/ que no se deja escribir no estorba:
     * se le cambia el nombre igual, y si después no se puede borrar, es un aviso.
     *
     * @return bool
     */
    private function checkDesignDirectory(): bool
    {
        $design = $this->root . '/' . SiteExporter::DESIGN_DIRECTORY;
        $adapted = $this->root . '/' . self::ADAPTED_DIRECTORY;
        $existing = $design;
        while (@lstat($existing) === false) {
            $existing = dirname($existing);
        }
        if (is_link($existing) || !is_dir($existing) || realpath($existing) !== $existing) {
            $this->error(SiteExporter::DESIGN_DIRECTORY . '/', 'No es una carpeta normal del repositorio.', 'No se ha tocado nada. Quita el enlace o el archivo que ocupa su lugar.');
            return false;
        }
        if (is_link($adapted) || (file_exists($adapted) && !is_dir($adapted))) {
            $this->error(self::ADAPTED_DIRECTORY, 'No es una carpeta normal.', 'No se ha tocado nada. Quita el enlace o el archivo que ocupa su lugar.');
            return false;
        }
        if (!is_writable($existing)) {
            $this->error(SiteExporter::DESIGN_DIRECTORY . '/', 'Tu usuario no puede escribir en esa carpeta.', 'No se ha tocado nada. Corrige sus permisos y repite.');
            return false;
        }
        return true;
    }

    /**
     * Devuelve adaptado/ a su sitio si una orden murió entre los dos cambios de nombre.
     *
     * @param bool $onlyCheck true: no la mueve, solo avisa
     * @return string Dónde está adaptado/ ahora mismo, exista o no
     * @throws \RuntimeException
     */
    private function recover(bool $onlyCheck): string
    {
        $adapted = $this->root . '/' . self::ADAPTED_DIRECTORY;
        $previous = $this->workDirectories([self::PREVIOUS_PREFIX]);
        if ($previous === [] || is_dir($adapted)) {
            return $adapted;
        }
        //La fecha va en el nombre: la última es la más reciente.
        $last = $previous[count($previous) - 1];
        if ($onlyCheck) {
            $this->note(self::ADAPTED_DIRECTORY . '/', self::TO_RECOVER_MESSAGE, 'Esta comprobación la ha leído donde quedó, y ahí no se puede saber si tenía algo sin commitear: si lo tenía, la orden de verdad se parará y dirá qué.');
            return $last;
        }
        self::moveOrFail($last, $adapted);
        $this->note(self::ADAPTED_DIRECTORY . '/', self::RECOVERED_MESSAGE, 'No tienes que hacer nada: es la que había antes de aquella orden.');
        return $adapted;
    }

    /**
     * El nombre del sitio: site=; si no, el del pcs.json del paquete, el de adaptado/ o el activo. Sin site=, un paquete y
     * una adaptado/ de sitios distintos paran la orden: adaptado/ acabaría siendo de otro sitio sin que nadie lo pidiera.
     *
     * @param string $folder
     * @param string $adapted Dónde está adaptado/
     * @return string|null null si no se sabe: el problema queda anotado
     */
    private function siteName(string $folder, string $adapted): ?string
    {
        $inPackage = self::manifestName($folder);
        $inAdapted = self::manifestName($adapted);
        if ($this->site !== null && $this->site !== '') {
            if ($inAdapted !== null && $inAdapted !== $this->site) {
                $this->note(self::ADAPTED_DIRECTORY . '/', self::OTHER_SITE_MESSAGE, "Hoy es de «{$inAdapted}». Si no es lo que quieres, repite con site={$inAdapted}.");
            }
            return $this->site;
        }
        if ($inPackage !== null && $inAdapted !== null && $inPackage !== $inAdapted) {
            $this->error(PublicSite::MANIFEST, "El paquete dice que es el sitio «{$inPackage}», y " . self::ADAPTED_DIRECTORY . "/ es el sitio «{$inAdapted}».", "No se ha tocado nada. Si el paquete es de este proyecto, di cuál es con site={$inAdapted}, o que el diseñador devuelva solo site/. Si de verdad es otro sitio, site={$inPackage}.");
            return null;
        }
        $site = $inPackage ?? $inAdapted ?? PublicSite::activeSite();
        if ($site === null) {
            $this->error('', 'No se sabe qué sitio es: el paquete no trae pcs.json, no hay ' . self::ADAPTED_DIRECTORY . '/ y ningún sitio está activo.', 'Dilo con site=<nombre>.');
        }
        return $site;
    }

    /**
     * El `name` del pcs.json de una carpeta.
     *
     * @param string $folder
     * @return string|null
     */
    private static function manifestName(string $folder): ?string
    {
        $file = "{$folder}/" . PublicSite::MANIFEST;
        $raw = is_file($file) && !is_link($file) && SiteImporter::manifestProblem($folder) === null ? file_get_contents($file) : false;
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        $name = is_array($manifest) ? ($manifest['name'] ?? null) : null;
        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Los archivos del proyecto que no llegan como están ahora, pero sí como estuvieron: el diseñador trabaja con un paquete de
     * antes de que cambiaran, no los tocó. Se anota el de ahora, que es el único que se coloca, y se avisa. Cualquier duda, y un
     * git que no contesta, deja el error de siempre (SiteContract::projectFileProblems()).
     *
     * @param string $siteRoot
     * @param string $site
     * @param bool $isAdapted El paquete es la propia adaptado/
     * @return void
     */
    private function findOldProjectFiles(string $siteRoot, string $site, bool $isAdapted): void
    {
        foreach (SiteContract::projectFiles() as $path => $source) {
            $incoming = "{$siteRoot}/{$path}";
            if (!is_file($incoming) || is_link($incoming) || !is_file($source) || hash_file('sha256', $incoming) === hash_file('sha256', $source)) {
                continue;
            }
            $size = (int) filesize($incoming);
            if ($size > self::HISTORY_BYTES) {
                continue;
            }
            $isText = preg_match(SiteImporter::TEXT_FILES_PATTERN, $path) === 1;
            $content = self::comparable((string) file_get_contents($incoming), $isText);
            if ($isText && filesize($source) <= self::HISTORY_BYTES && $content === self::comparable((string) file_get_contents($source), true)) {
                $this->note(DesignerKit::SITE_DIRECTORY . "/{$path}", 'Este archivo es del proyecto y solo llegó con otros saltos de línea: se coloca el del proyecto.', 'No tienes que hacer nada.');
            } elseif ($this->isInHistory($content, $isText, $source, $site)) {
                $this->note(DesignerKit::SITE_DIRECTORY . "/{$path}", 'Este archivo es del proyecto y llegó en una versión anterior: se coloca la de ahora.', $isAdapted ? 'No tienes que hacer nada: la copia queda al día.' : 'Este paquete vale. Dale al diseñador uno nuevo, para que siga trabajando con la de ahora.');
            } else {
                continue;
            }
            $this->currentFiles[$path] = $source;
        }
    }

    /**
     * Si un contenido es el de alguna versión commiteada de ese origen, también de cuando se llamaba de otra forma. No
     * cuentan las que estuvieron donde pudo escribirlas un diseñador (las vistas, los estáticos, los respaldos y files/design/),
     * salvo en la ruta que tiene ahora el origen: git sigue también las copias, y ahí empezaría la historia de otro.
     *
     * @param string $content comparable()
     * @param bool $isText
     * @param string $source Absoluta
     * @param string $site
     * @return bool
     */
    private function isInHistory(string $content, bool $isText, string $source, string $site): bool
    {
        $relative = $this->fromRepository((string) realpath($source));
        //En blanco, casaría con cualquier archivo que alguna vez estuvo vacío.
        if ($relative === '' || str_starts_with($relative, '/') || trim($content) === '') {
            return false;
        }
        //-m y --full-history: también lo que solo existió en una rama ya mezclada o en la propia mezcla.
        $log = Repository::run($this->root, ['log', '--follow', '-m', '--full-history', '--no-show-signature', '--no-color', '--format=', '--raw', '--no-abbrev', '-z', 'HEAD', '--', $relative]);
        $designed = array_map(fn (string $directory): string => $this->fromRepository($directory) . '/', [$this->root . '/' . SiteExporter::DESIGN_DIRECTORY, $this->viewRoot, $this->staticsRoot, $this->backupRoot]);
        //La ruta de ahora vale aunque esté en statics/ (statics/js/…), pero no dentro de este sitio ni de su copia.
        $ofThisSite = array_map(fn (string $directory): string => $this->fromRepository($directory) . '/', [$this->root . '/' . self::ADAPTED_DIRECTORY, "{$this->viewRoot}/{$site}", "{$this->staticsRoot}/{$site}", $this->backupRoot]);
        $current = self::isUnder($relative, $ofThisSite) ? null : $relative;
        $blobs = [];
        $fields = explode("\0", $log ?? '');
        //Cada cambio: «:modo modo id id letra» y su ruta, o dos si cambió de nombre: la nueva es la segunda.
        for ($at = 0; $at < count($fields) - 1; $at++) {
            if (preg_match('/^\n*:\d{6} (\d{6}) [0-9a-f]+ ([0-9a-f]+) ([A-Z])\d*$/D', $fields[$at], $match) === 1) {
                $at += in_array($match[3], ['R', 'C'], true) ? 2 : 1;
                $path = $fields[$at] ?? '';
                if (str_starts_with($match[1], '100') && ($path === $current || !self::isUnder($path, $designed))) {
                    $blobs[$match[2]] = true;
                }
            }
        }
        //El tamaño primero: uno que no puede ser el mismo no se lee. Un texto con CRLF pesa un byte más por línea.
        $smallest = strlen($content);
        $largest = $smallest + ($isText ? substr_count($content, "\n") : 0);
        foreach (array_slice(array_keys($blobs), 0, self::HISTORY_VERSIONS) as $id) {
            $size = (int) trim(Repository::run($this->root, ['cat-file', '-s', (string) $id]) ?? '-1');
            if ($size < $smallest || $size > $largest) {
                continue;
            }
            $version = Repository::run($this->root, ['cat-file', 'blob', (string) $id]);
            if ($version !== null && self::comparable($version, $isText) === $content) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $path
     * @param string[] $directories Con barra final
     * @return bool
     */
    private static function isUnder(string $path, array $directories): bool
    {
        return array_filter($directories, fn (string $directory): bool => str_starts_with($path, $directory)) !== [];
    }

    /**
     * @param string $content
     * @param bool $isText
     * @return string En un texto, sin contar el tipo de salto de línea
     */
    private static function comparable(string $content, bool $isText): string
    {
        return $isText ? str_replace("\r\n", "\n", $content) : $content;
    }

    /**
     * Avisa de los archivos que en un equipo que no distingue mayúsculas serían el mismo.
     *
     * @param string $folder
     * @return void
     */
    private function checkNames(string $folder): void
    {
        $seen = [];
        foreach (array_keys(self::siteFiles($folder)) as $path) {
            $key = mb_strtolower($path, 'UTF-8');
            if (isset($seen[$key])) {
                $this->note($path, self::SAME_NAME_MESSAGE, "El otro es {$seen[$key]}. Que el diseñador deje uno, o les cambie el nombre.");
            }
            $seen[$key] ??= $path;
        }
    }

    /**
     * Para si adaptado/ tiene algo que se perdería al reemplazarla.
     *
     * @param bool $isAdapted El paquete es la propia adaptado/
     * @return void
     */
    private function checkUnsaved(bool $isAdapted): void
    {
        $files = $this->unsavedFiles($isAdapted);
        if ($files === null) {
            $this->error(self::ADAPTED_DIRECTORY . '/', 'Git no contesta: no se sabe si esa carpeta tiene cambios sin commitear.', 'No se ha tocado nada. Prueba «git status» en el proyecto y repite.');
        } elseif ($files !== []) {
            $list = self::listed($files);
            if ($isAdapted) {
                $this->error(self::ADAPTED_DIRECTORY . '/', "Tiene archivos sin commitear que no son parte del sitio, y se perderían: {$list}.", 'No se ha tocado nada. Commitéalos o sácalos de esa carpeta, y repite.');
            } else {
                $this->error(self::ADAPTED_DIRECTORY . '/', "Tiene cambios sin commitear (o archivos que git ignora), y se perderían: {$list}.", 'No se ha tocado nada. Commitéalos o descártalos, y repite. Si son el diseño que quieres poner, pásalo antes con esta orden: ' . SiteProjectFiles::receiveCommand($this->root, self::ADAPTED_DIRECTORY));
            }
        }
    }

    /**
     * Lo de adaptado/ que no está en el último commit y se perdería. Si el paquete es la propia adaptado/, solo lo que la
     * importación no se lleva: lo demás vuelve desde el sitio.
     *
     * @param bool $isAdapted
     * @return string[]|null Relativas a la raíz; null si git no contesta
     */
    private function unsavedFiles(bool $isAdapted): ?array
    {
        $adapted = $this->root . '/' . self::ADAPTED_DIRECTORY;
        if (!is_dir($adapted)) {
            return [];
        }
        $files = Repository::uncommitted($this->root, [self::ADAPTED_DIRECTORY]);
        if ($files === null) {
            return null;
        }
        if ($isAdapted) {
            $prefix = strlen(self::ADAPTED_DIRECTORY) + 1;
            $generated = self::generatedFiles($adapted);
            $files = array_filter($this->onDisk($files, self::ADAPTED_DIRECTORY), fn (string $file): bool => !self::comesBack(substr($file, $prefix), $generated));
        }
        return array_values(array_filter($files, fn (string $file): bool => preg_match(PackageReader::SYSTEM_FILES_PATTERN, $file) !== 1));
    }

    /**
     * Lo que dice git de una carpeta, archivo a archivo (de una carpeta ignorada solo da su nombre) y sin lo que ya no está.
     *
     * @param string[] $files De Repository::uncommitted()
     * @param string $directory La que se preguntó, relativa a la raíz
     * @return string[] Relativas a la raíz
     */
    private function onDisk(array $files, string $directory): array
    {
        $all = [];
        foreach ($files as $file) {
            $isWhole = str_starts_with("{$directory}/", $file);
            array_push($all, ...(str_ends_with($file, '/') ? self::entriesIn($this->root, $isWhole ? $directory : rtrim($file, '/')) : [$file]));
        }
        return array_values(array_filter(array_unique($all), fn (string $file): bool => @lstat("{$this->root}/{$file}") !== false));
    }

    /**
     * Los archivos que la exportación escribe en adaptado/ sin sacarlos del sitio, por su nombre exacto: en site/data/ y en
     * site/.pcs/ también puede haber algo de una persona.
     *
     * @param string $adapted
     * @return array<string,bool> Relativas a adaptado/
     */
    private static function generatedFiles(string $adapted): array
    {
        $site = DesignerKit::SITE_DIRECTORY;
        $names = [PublicSite::MANIFEST];
        foreach (array_keys(SiteImporter::generated("{$adapted}/{$site}/" . PublicSite::PARTS_DIRECTORY, "{$adapted}/{$site}", true)) as $name) {
            $names[] = "{$site}/{$name}";
        }
        foreach (array_keys(DesignerKit::readerHashes()) as $name) {
            $names[] = "{$site}/" . DesignerKit::READER_DIRECTORY . "/{$name}";
        }
        return array_fill_keys($names, true);
    }

    /**
     * Si un archivo de adaptado/ vuelve a estar en ella tras importarla: porque la importación lo coloca o porque se genera.
     *
     * @param string $relative
     * @param array<string,bool> $generated generatedFiles()
     * @return bool
     */
    private static function comesBack(string $relative, array $generated): bool
    {
        if ($relative === SiteExporter::DESIGN_FILE || isset($generated[$relative])) {
            return true;
        }
        if (preg_match('#^site/(?:parts/)?([^/]+)\.html$#D', $relative, $match) === 1) {
            return PublicSite::isValidName($match[1]);
        }
        if (preg_match('#^site/pages/(.+/.+)\.html$#D', $relative, $match) === 1) {
            return PublicSite::isValidPageName($match[1]) && !str_ends_with($match[1], '/index');
        }
        return str_starts_with($relative, 'site/assets/') && preg_match(DesignerKit::HIDDEN_PATTERN, $relative) !== 1;
    }

    /**
     * Los archivos y los enlaces de una carpeta del repositorio.
     *
     * @param string $root
     * @param string $directory Relativa a la raíz
     * @return string[] Relativas a la raíz
     */
    private static function entriesIn(string $root, string $directory): array
    {
        if (!is_dir("{$root}/{$directory}")) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$directory}", \FilesystemIterator::SKIP_DOTS)) as $item) {
            if ($item instanceof \SplFileInfo) {
                $files[] = substr($item->getPathname(), strlen($root) + 1);
            }
        }
        sort($files, \SORT_STRING);
        return $files;
    }

    /**
     * Las huellas de una carpeta, para saber si alguien la toca mientras corre la orden. Lo que añade el sistema no cuenta.
     *
     * @param string $directory Absoluta
     * @return array<string,string> Ruta relativa a ella => huella, o el destino si es un enlace
     */
    private static function fingerprints(string $directory): array
    {
        clearstatcache();
        $hashes = [];
        foreach (self::entriesIn(dirname($directory), basename($directory)) as $file) {
            if (preg_match(PackageReader::SYSTEM_FILES_PATTERN, $file) !== 1) {
                $path = dirname($directory) . "/{$file}";
                $hashes[$file] = is_link($path) ? 'enlace a ' . readlink($path) : (string) hash_file('sha256', $path);
            }
        }
        return $hashes;
    }

    /**
     * Para si la importación no podría escribir donde escribe: al mover una carpeta a otro sitio también se escribe en ella.
     *
     * @param string $site
     * @return void
     */
    private function checkWritable(string $site): void
    {
        $blocked = [];
        foreach ([$this->viewRoot, $this->staticsRoot, "{$this->viewRoot}/{$site}", "{$this->staticsRoot}/{$site}", $this->backupRoot] as $directory) {
            //La que falta se crea dentro de la primera que exista.
            while (!file_exists($directory) && dirname($directory) !== $directory) {
                $directory = dirname($directory);
            }
            if (is_link($this->backupRoot) && $directory === $this->backupRoot || !is_dir($directory) || !is_writable($directory)) {
                $blocked[$this->fromRepository($directory)] = true;
            }
        }
        foreach (array_keys($blocked) as $directory) {
            $this->error("{$directory}/", 'Ahí se coloca el sitio o su respaldo, y tu usuario no puede escribir (o es un enlace).', 'No se ha tocado nada. Corrige sus permisos y repite.');
        }
    }

    /**
     * Avisa de lo que hay sin commitear en el sitio instalado y no es igual en el paquete: al colocarlo se reemplaza. Lo que
     * dejó una orden que no terminó es igual que su paquete, así que al repetirla no sale.
     *
     * @param string $site
     * @param string $folder
     * @return void
     */
    private function warnUnsavedSite(string $site, string $folder): void
    {
        $view = $this->fromRepository("{$this->viewRoot}/{$site}");
        $statics = $this->fromRepository("{$this->staticsRoot}/{$site}");
        $new = self::siteFiles($folder, $this->currentFiles);
        $installed = array_flip(array_map($this->fromRepository(...), self::installedFiles("{$this->viewRoot}/{$site}", "{$this->staticsRoot}/{$site}")));
        $generated = array_map(fn (string $name): string => "{$view}/{$name}", [PublicSite::MANIFEST, PublicSite::RECORDS_FILE, PublicSite::LISTS_FILE, DesignerKit::PARTS_SCRIPT]);
        $files = [];
        foreach ([$view, $statics] as $directory) {
            foreach ($this->onDisk(Repository::uncommitted($this->root, [$directory]) ?? [], $directory) as $file) {
                $path = $installed[$file] ?? null;
                $isKept = $path === SiteExporter::DESIGN_FILE && !isset($new[$path]) && !file_exists("{$folder}/" . PublicSite::MANIFEST);
                $isSame = $path !== null && isset($new[$path]) && self::hash($new[$path]) === self::hash("{$this->root}/{$file}");
                if (!$isKept && !$isSame && !in_array($file, $generated, true) && preg_match(PackageReader::SYSTEM_FILES_PATTERN, $file) !== 1) {
                    $files[] = $file;
                }
            }
        }
        if ($files !== []) {
            $this->note('', 'El sitio instalado tiene cambios sin commitear que el paquete no trae igual: ' . self::listed($files) . '. Al colocar el paquete se reemplazan, y quedan en el respaldo.', 'Si los quieres conservar, commitéalos antes de recibir, o pide que entren en el diseño.');
        }
    }

    /**
     * Una ruta absoluta, relativa a la raíz del repositorio si está dentro.
     *
     * @param string $path
     * @return string
     */
    private function fromRepository(string $path): string
    {
        return str_starts_with($path, "{$this->root}/") ? substr($path, strlen($this->root) + 1) : $path;
    }

    /**
     * @param string[] $files
     * @return string
     */
    private static function listed(array $files): string
    {
        $more = count($files) - self::LISTED_FILES;
        return implode(', ', array_slice($files, 0, self::LISTED_FILES)) . ($more > 0 ? " y {$more} más" : '');
    }

    /**
     * La exportación del último paso se niega si el sitio lleva rastro (TraceScanner), y repetir la orden no lo arreglaría:
     * se mira antes, sobre una copia temporal de lo que se va a importar.
     *
     * @param string $folder
     * @return void
     */
    private function checkTrace(string $folder): void
    {
        $exemptions = [];
        $projectFile = $this->root . '/' . SiteExporter::DESIGN_DIRECTORY . '/' . SiteExporter::PROJECT_FILE;
        if (is_file($projectFile) && !is_link($projectFile)) {
            [$exemptions, $errors] = TraceScanner::projectExemptions((string) file_get_contents($projectFile), DesignerKit::SITE_DIRECTORY);
            if ($errors !== []) {
                $this->error(SiteExporter::DESIGN_DIRECTORY . '/' . SiteExporter::PROJECT_FILE, 'PROJECT.md tiene exenciones de rastro que no valen: ' . implode('; ', $errors) . '.', 'No se ha tocado nada. Corrige esas filas de «## Exenciones de rastro» y repite.');
                return;
            }
        }
        $copy = PackageReader::temporaryDirectory($this->temporaryRoot);
        try {
            foreach (self::siteFiles($folder, $this->currentFiles) as $relative => $file) {
                SiteImporter::copyFile($file, "{$copy}/{$relative}");
            }
            $site = "{$copy}/" . DesignerKit::SITE_DIRECTORY;
            foreach (SiteImporter::generated("{$site}/" . PublicSite::PARTS_DIRECTORY, $site, true) as $relative => $content) {
                SiteImporter::write("{$site}/{$relative}", $content);
            }
            //Las mismas excepciones que la exportación: las notas del diseño y los archivos del proyecto.
            $exempt = array_map(fn (string $path): string => DesignerKit::SITE_DIRECTORY . "/{$path}", array_keys(SiteContract::projectFiles()));
            $exempt[] = SiteExporter::DESIGN_FILE;
            $scan = TraceScanner::scan($copy, $exempt, SiteExporter::withSearchData($exemptions));
            foreach ($scan['findings'] as $finding) {
                $this->error('', "El sitio lleva rastro de la metodología del proyecto, y no se podría sacar de él el paquete del diseñador: {$finding}.", 'No se ha tocado nada. Quítalo del diseño o, si es un texto legítimo, exímelo en la tabla «## Exenciones de rastro» de ' . SiteExporter::DESIGN_DIRECTORY . '/' . SiteExporter::PROJECT_FILE . '.');
            }
        } finally {
            PackageReader::removeTemporary($copy); //RETORNO-IGNORADO: es una copia en la carpeta temporal; vuelve a intentarse al salir
        }
    }

    /**
     * Rehace adaptado/ desde el sitio importado: la nueva se arma al lado y se cambia por nombre.
     *
     * @param string $site
     * @param array<string,string> $before Las huellas de adaptado/ al empezar la orden
     * @return void
     * @throws \RuntimeException Con adaptado/ como estaba
     */
    private function refresh(string $site, array $before): void
    {
        $design = $this->root . '/' . SiteExporter::DESIGN_DIRECTORY;
        $adapted = $this->root . '/' . self::ADAPTED_DIRECTORY;
        if (!InheritedDirectory::create($design)) {
            throw new \RuntimeException('no se pudo crear ' . SiteExporter::DESIGN_DIRECTORY . '/.');
        }
        //Restos de una orden que murió; el primero, el montaje de la exportación, que antepone un punto.
        $this->removeLeftovers(['.' . self::NEW_PREFIX, self::NEW_PREFIX, self::DELETING_PREFIX]);
        $stamp = date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $new = "{$design}/" . self::NEW_PREFIX . $stamp;
        $previous = "{$design}/" . self::PREVIOUS_PREFIX . $stamp;
        try {
            self::step('export');
            $export = (new SiteExporter($site, $new, kitDirectory: $this->kitDirectory, siteDirectory: "{$this->viewRoot}/{$site}", staticsDirectory: "{$this->staticsRoot}/{$site}", repositoryRoot: $this->root))->export();
            if (!$export['ok']) {
                $errors = array_filter($export['problems'], fn (array $p): bool => $p['level'] === 'error');
                throw new \RuntimeException(implode(' ', array_map(fn (array $p): string => $p['message'], $errors)));
            }
            //Por huellas y no con git: con la propia adaptado/ como paquete, un cambio en el sitio no lo distingue.
            if (self::fingerprints($adapted) !== $before) {
                throw new \RuntimeException('alguien cambió esa carpeta mientras corría la orden.');
            }
            $this->swap($adapted, $new, $previous);
        } catch (\Throwable $e) {
            $this->removeLeftovers(['.' . self::NEW_PREFIX, self::NEW_PREFIX]);
            throw $e;
        }
        //Con la nueva en su sitio: la que se acaba de apartar y la de una orden que murió justo aquí.
        self::step('delete');
        $this->removeLeftovers([self::PREVIOUS_PREFIX]);
    }

    /**
     * Pone $new en el lugar de $adapted, y aparta esta como $previous. Si el segundo cambio falla, la vieja vuelve.
     *
     * @param string $adapted
     * @param string $new
     * @param string $previous
     * @return void
     * @throws \RuntimeException
     */
    private function swap(string $adapted, string $new, string $previous): void
    {
        SiteImporter::uninterrupted(function () use ($adapted, $new, $previous): void {
            self::step('aside');
            $hadAdapted = is_dir($adapted);
            if ($hadAdapted) {
                self::moveOrFail($adapted, $previous);
            }
            try {
                self::step('place');
                self::moveOrFail($new, $adapted);
            } catch (\Throwable $e) {
                if ($hadAdapted) {
                    self::moveOrFail($previous, $adapted);
                }
                throw $e;
            }
        });
    }

    /**
     * Borra las carpetas de trabajo de esos prefijos; lo que se resista se avisa y no para la orden.
     *
     * @param string[] $prefixes
     * @return void
     */
    private function removeLeftovers(array $prefixes): void
    {
        foreach ($this->workDirectories($prefixes) as $directory) {
            $deleting = $directory;
            try {
                //A medio borrar deja de llamarse «anterior»: así recover() nunca devuelve una carpeta incompleta.
                if (str_starts_with(basename($directory), self::PREVIOUS_PREFIX)) {
                    $deleting = dirname($directory) . '/' . self::DELETING_PREFIX . substr(basename($directory), strlen(self::PREVIOUS_PREFIX));
                    self::moveOrFail($directory, $deleting);
                }
                $left = SiteImporter::removeTree($deleting);
            } catch (\Throwable) {
                $left = 1;
            }
            if ($left > 0) {
                $this->warning(substr(is_dir($deleting) ? $deleting : $directory, strlen($this->root) + 1), 'No se pudo borrar una carpeta de trabajo de esta orden. No estorba, y la siguiente lo vuelve a intentar.', 'Revisa sus permisos y bórrala a mano. No la commitees.');
            }
        }
    }

    /**
     * Las carpetas de files/design/ que empiezan por alguno de esos prefijos (los de esta clase), por nombre.
     *
     * @param string[] $prefixes
     * @return string[] Rutas absolutas
     */
    private function workDirectories(array $prefixes): array
    {
        $design = $this->root . '/' . SiteExporter::DESIGN_DIRECTORY;
        $directories = [];
        foreach (is_dir($design) ? (scandir($design) ?: []) : [] as $name) {
            foreach ($prefixes as $prefix) {
                //La fecha y el código, exactos: una carpeta de otra persona con un nombre parecido no se toca.
                if (preg_match('/^' . preg_quote($prefix, '/') . '\d{14}-[0-9a-f]{6}(\.pcs-exporting-[0-9a-f]+)?$/D', $name) === 1 && !is_link("{$design}/{$name}") && is_dir("{$design}/{$name}")) {
                    $directories[] = "{$design}/{$name}";
                }
            }
        }
        return $directories;
    }

    /**
     * Qué cambia entre lo instalado y el paquete, y a qué páginas del paquete afecta: las que cambian, las que incluyen una
     * parte que cambia (también a través de otra) y las que piden un estático que cambia (también a través de una hoja o un
     * módulo de JavaScript). Lo que pone el proyecto no cuenta. Límite: una ruta que un script arma al vuelo no se ve.
     *
     * @param string $folder La carpeta que contiene site/
     * @param string $viewDirectory app/view/<sitio>
     * @param string $staticsDirectory statics/<sitio>
     * @param array<string,string> $currentFiles Los archivos del proyecto que no valen como llegaron
     * @return array{first:bool,added:string[],changed:string[],removed:string[],pages:string[],allPages:bool,total:int} Rutas como en el paquete; `pages`, sin .html
     */
    public static function changes(string $folder, string $viewDirectory, string $staticsDirectory, array $currentFiles = []): array
    {
        $first = !is_file("{$viewDirectory}/" . PublicSite::MANIFEST);
        $all = $new = self::siteFiles($folder, $currentFiles);
        $old = $first ? [] : self::installedFiles($viewDirectory, $staticsDirectory);
        $design = SiteExporter::DESIGN_FILE;
        if (!isset($new[$design]) && !file_exists("{$folder}/" . PublicSite::MANIFEST)) {
            unset($old[$design]); //Solo site/: la importación conserva el DESIGN.md instalado.
        }
        $prefix = DesignerKit::SITE_DIRECTORY . '/';
        foreach (array_keys(SiteContract::projectFiles()) as $path) {
            unset($new[$prefix . $path], $old[$prefix . $path]);
        }
        foreach (SiteContract::starterFiles() as $path => $source) {
            if (isset($new[$prefix . $path]) && !isset($old[$prefix . $path]) && self::hash($new[$prefix . $path]) === self::hash($source)) {
                unset($new[$prefix . $path]);
            }
        }
        $added = array_keys(array_diff_key($new, $old));
        $removed = array_keys(array_diff_key($old, $new));
        $changed = [];
        foreach (array_intersect_key($new, $old) as $path => $file) {
            if (self::hash($file) !== self::hash($old[$path])) {
                $changed[] = $path;
            }
        }
        $pages = PublicSite::pageNames("{$folder}/" . DesignerKit::SITE_DIRECTORY, true);
        $affected = self::reachedFrom(array_merge($added, $changed, $removed), $all, $old);
        $affectedPages = array_values(array_filter($pages, fn (string $page): bool => isset($affected[$prefix . PublicSite::pagePath($page)])));
        return ['first' => $first, 'added' => $added, 'changed' => $changed, 'removed' => $removed, 'pages' => $affectedPages, 'allPages' => $pages !== [] && count($affectedPages) === count($pages), 'total' => count($pages)];
    }

    /**
     * Lo que la importación se lleva de un paquete: páginas, partes, assets/ sin lo oculto y DESIGN.md.
     *
     * @param string $folder
     * @param array<string,string> $currentFiles Ruta relativa a site/ => el archivo que vale en lugar del que trae
     * @return array<string,string> Ruta en el paquete => archivo, por orden de ruta
     */
    private static function siteFiles(string $folder, array $currentFiles = []): array
    {
        $site = "{$folder}/" . DesignerKit::SITE_DIRECTORY;
        $files = self::filesOf($site, true, "{$site}/" . PublicSite::PARTS_DIRECTORY, "{$site}/" . PublicSite::ASSETS_DIRECTORY, "{$folder}/" . SiteExporter::DESIGN_FILE);
        foreach ($currentFiles as $path => $source) {
            if (isset($files[DesignerKit::SITE_DIRECTORY . "/{$path}"])) {
                $files[DesignerKit::SITE_DIRECTORY . "/{$path}"] = $source;
            }
        }
        return $files;
    }

    /**
     * Lo mismo, del sitio instalado.
     *
     * @param string $viewDirectory
     * @param string $staticsDirectory
     * @return array<string,string> Ruta en el paquete => archivo
     */
    private static function installedFiles(string $viewDirectory, string $staticsDirectory): array
    {
        return self::filesOf("{$viewDirectory}/" . PublicSite::PAGES_DIRECTORY, false, "{$viewDirectory}/" . PublicSite::PARTS_DIRECTORY, $staticsDirectory, "{$viewDirectory}/" . SiteExporter::DESIGN_FILE);
    }

    /**
     * @param string $pages
     * @param bool $packaged Si $pages es site/ de un paquete (PublicSite::pageFiles())
     * @param string $parts
     * @param string $assets
     * @param string $designFile
     * @return array<string,string>
     */
    private static function filesOf(string $pages, bool $packaged, string $parts, string $assets, string $designFile): array
    {
        $files = [];
        $prefix = DesignerKit::SITE_DIRECTORY . '/';
        foreach (PublicSite::pageFiles($pages, $packaged) as $page) {
            $files[$prefix . PublicSite::pagePath($page['name'])] = "{$pages}/{$page['file']}";
        }
        foreach (PublicSite::namesIn($parts) as $name) {
            $files[$prefix . PublicSite::PARTS_DIRECTORY . "/{$name}.html"] = "{$parts}/{$name}.html";
        }
        foreach (PublicSite::filesIn($assets) as $relative) {
            if (preg_match(DesignerKit::HIDDEN_PATTERN, $relative) !== 1) {
                $files[$prefix . PublicSite::ASSETS_DIRECTORY . "/{$relative}"] = "{$assets}/{$relative}";
            }
        }
        if (is_file($designFile) && !is_link($designFile)) {
            $files[SiteExporter::DESIGN_FILE] = $designFile;
        }
        ksort($files, \SORT_STRING);
        return $files;
    }

    /**
     * La huella de un archivo. En los de texto, sin contar el tipo de salto de línea, como el diff de git: el sitio instalado
     * pudo salir de un clon y el paquete, de un Windows.
     *
     * @param string $file
     * @return string
     */
    private static function hash(string $file): string
    {
        return preg_match(SiteImporter::TEXT_FILES_PATTERN, $file) === 1
            ? hash('sha256', self::comparable((string) file_get_contents($file), true))
            : (string) hash_file('sha256', $file);
    }

    /**
     * Todo lo que llega a depender de esos archivos, con ellos.
     *
     * @param string[] $changed
     * @param array<string,string> $new
     * @param array<string,string> $old Lo que se quita también lo puede pedir alguien
     * @return array<string,bool>
     */
    private static function reachedFrom(array $changed, array $new, array $old): array
    {
        if ($changed === []) {
            return [];
        }
        $known = $new + $old;
        $dependents = [];
        foreach ($new as $path => $file) {
            foreach (self::references($path, $file) as $target) {
                if (isset($known[$target])) {
                    $dependents[$target][] = $path;
                }
            }
        }
        $reached = [];
        $pending = $changed;
        while ($pending !== []) {
            $path = array_pop($pending);
            if (!isset($reached[$path])) {
                $reached[$path] = true;
                array_push($pending, ...($dependents[$path] ?? []));
            }
        }
        return $reached;
    }

    /**
     * Los archivos del paquete que pide otro: una página o una parte, sus partes y sus assets/; una hoja, lo de sus @import y
     * url(); un script, los módulos que importa.
     *
     * @param string $path Ruta en el paquete
     * @param string $file
     * @return string[] Rutas en el paquete, existan o no
     */
    private static function references(string $path, string $file): array
    {
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        $isAsset = str_starts_with($path, DesignerKit::SITE_DIRECTORY . '/' . PublicSite::ASSETS_DIRECTORY . '/');
        if ($path === SiteExporter::DESIGN_FILE || !in_array($extension, $isAsset ? ['css', 'js', 'mjs'] : ['html'], true)) {
            return [];
        }
        $text = (string) file_get_contents($file);
        $values = [];
        $targets = [];
        if ($isAsset) {
            $base = substr(dirname($path), strlen(DesignerKit::SITE_DIRECTORY) + 1) . '/';
            $values = $extension === 'css' ? self::styleReferences(SiteLint::withoutComments($text, 'css')) : self::matchesOf('/\b(?:from|import)\s*+\(?+\s*+["\']([^"\'\n]++)["\']/', $text);
        } else {
            //Una parte escribe sus rutas como desde site/, igual que una página. Las de una anidada suben hasta site/ con sus «../»,
            //que resolve() deja en site/.
            $base = '';
            $pending = SiteLint::tree($text)->children;
            while ($pending !== []) {
                $node = array_pop($pending);
                if ($node->tag === '#text') {
                    if ($node->raw && str_contains($node->text, PublicSite::ASSETS_DIRECTORY . '/')) {
                        array_push($values, ...self::styleReferences($node->text), ...self::matchesOf('/["\'`]([^"\'`\n]{1,500})["\'`]/', $node->text));
                    }
                    continue;
                }
                if ($node->tag === 'pcs-part') {
                    $targets[] = DesignerKit::SITE_DIRECTORY . '/' . PublicSite::PARTS_DIRECTORY . '/' . trim((string) ($node->attrs['name'] ?? '')) . '.html';
                }
                foreach ($node->attrs as $value) {
                    if (str_contains($value, PublicSite::ASSETS_DIRECTORY . '/')) {
                        //Entero, por si el nombre lleva espacios, y a trozos, por srcset.
                        array_push($values, $value, ...(preg_split('/[\s,]+/', $value) ?: []), ...self::styleReferences($value));
                    }
                }
                array_push($pending, ...$node->children);
            }
        }
        foreach (array_unique($values) as $value) {
            $target = self::resolve($base, $value);
            if ($target !== null) {
                $targets[] = DesignerKit::SITE_DIRECTORY . "/{$target}";
            }
        }
        return array_values(array_unique($targets));
    }

    /**
     * Con cuantificadores que no vuelven atrás: con muchos blancos, PCRE se rendía y la hoja se quedaba sin referencias.
     *
     * @param string $css
     * @return string[]
     */
    private static function styleReferences(string $css): array
    {
        return array_merge(self::matchesOf('/url\(\s*+["\']?+([^"\')]{1,2000}+)["\']?+\s*+\)/i', $css), self::matchesOf('/@import\s++["\']([^"\']{1,2000}+)["\']/i', $css));
    }

    /**
     * @param string $pattern Con un grupo
     * @param string $text
     * @return string[]
     */
    private static function matchesOf(string $pattern, string $text): array
    {
        return preg_match_all($pattern, $text, $matches) !== false ? $matches[1] : [];
    }

    /**
     * Una referencia como ruta dentro de site/; null si es de fuera, un ancla o lleva un {{campo}}.
     *
     * @param string $base Carpeta relativa a site/, con barra final, o vacía
     * @param string $value
     * @return string|null
     */
    private static function resolve(string $base, string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^([a-z][a-z0-9+.-]*:|\/\/|#|\?)/i', $value) === 1 || str_contains($value, '{{')) {
            return null;
        }
        $clean = explode('?', explode('#', $value)[0])[0];
        $segments = [];
        foreach (explode('/', (str_starts_with($clean, '/') ? '' : $base) . $clean) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }
        return rawurldecode(implode('/', $segments));
    }

    /**
     * rename() sin aviso de PHP, que en local aborta: el fallo es la excepción, con las rutas relativas a files/design/.
     *
     * @param string $from
     * @param string $to
     * @return void
     * @throws \RuntimeException
     */
    private static function moveOrFail(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new \RuntimeException('no se pudo cambiar el nombre de ' . basename($from) . ' a ' . basename($to) . ' en ' . SiteExporter::DESIGN_DIRECTORY . '/.');
        }
    }

    /**
     * @param string $step
     * @return void
     */
    private static function step(string $step): void
    {
        if (self::$stepForTesting !== null) {
            (self::$stepForTesting)($step);
        }
    }

    /**
     * @param \Throwable $e
     * @return string
     */
    private static function reason(\Throwable $e): string
    {
        return $e->getMessage();
    }

    /**
     * @return bool
     */
    private function hasErrors(): bool
    {
        return array_filter($this->problems, fn (array $p): bool => $p['level'] === 'error') !== [];
    }

    /**
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return void
     */
    private function error(string $file, string $message, string $fix): void
    {
        $this->problems[] = ['level' => 'error', 'file' => MarkRules::printable($file), 'line' => 0, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
    }

    /**
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return void
     */
    private function warning(string $file, string $message, string $fix): void
    {
        $this->problems[] = ['level' => 'aviso', 'file' => MarkRules::printable($file), 'line' => 0, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
    }

    /**
     * Un aviso propio: además de salir ahora, se conserva tras importar.
     *
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return void
     */
    private function note(string $file, string $message, string $fix): void
    {
        $this->warning($file, $message, $fix);
        $this->notes[] = $this->problems[count($this->problems) - 1];
    }
}
