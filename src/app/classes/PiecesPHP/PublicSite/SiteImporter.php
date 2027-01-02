<?php

/**
 * SiteImporter.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Config;
use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;

/**
 * SiteImporter - `bin/cli public-site-import`: comprueba site/ del paquete del diseñador con las reglas de rules.json
 * (las de CHECK.html), el contrato de los recursos y lo que existe, y la coloca en app/view/<sitio>/ y statics/<sitio>/.
 * DESIGN.md, si está en la raíz del paquete, va byte a byte a app/view/<sitio>/DESIGN.md. Lo demás del paquete
 * (CHECK.html, GUIDE.html, PROJECT.md, AGENTS.md, CLAUDE.md, .agents/, .claude/, .cursor/, tools/, site/.pcs/) se
 * ignora, y site/data/ no se guarda: ni site/.pcs/ ni site/data/ hacen falta.
 *
 * El diseñador puede devolver solo site/ (y DESIGN.md si lo cambió; H549 e): sin pcs.json, si <sitio> ya está importado
 * (app/view/<sitio>/pcs.json, por el site= de la orden), se toma su manifiesto y se conserva su DESIGN.md, con un aviso.
 * Si pcs.json viene y <sitio> está importado, su name y protected tienen que ser los del instalado, y su formatVersion, el
 * del instalado o el vigente del framework (contractDifferences()). Un formatVersion mayor que el vigente falla siempre.
 *
 * Una página del sitio instalado que el paquete no trae se perdería al importar (H792): check() la avisa, aunque nadie la
 * enlace, e import() se para sin tocar nada salvo con import(true) (`remove-pages=yes`). Las partes no: una parte que
 * falta y se incluye ya es error, y una que nadie incluye no se sirve.
 *
 * Coloca de forma atómica: prepara todo en carpetas temporales hermanas y cambia nombres; lo anterior se guarda en
 * app/backups/public-site/, fuera de lo que escribe la web y con modo 0700 (ADR 0094). Si algo falla, no queda nada a
 * medias y el sitio anterior sigue sirviendo.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteImporter
{

    /** Los archivos que CHECK.html lee como texto (TEXT de CHECK.html): los demás llegan al contrato sin texto. */
    const TEXT_FILES_PATTERN = '/\.(html?|js|json|css|svg|txt|md|xml)$/iD';

    /** Los tramos que puede tener una página: los de pagePattern, en rules.json. */
    const PAGE_LEVELS = 4;

    /** Nombres de sitio que no se pueden usar: chocan con carpetas propias del motor. */
    const RESERVED_SITES = ['backups'];

    /** El aviso de un paquete con el lector (site/.pcs/) de un kit anterior. */
    const OLD_KIT_MESSAGE = 'El paquete es de una versión anterior del kit.';

    /** Los respaldos que quedan de cada sitio tras una importación buena: los más recientes (H550). */
    const BACKUPS_KEPT = 3;

    /** Un respaldo se renombra así antes de borrarlo: a medio borrar ya no casa con el patrón ni cuenta entre los que quedan. */
    const BACKUP_DELETING_PREFIX = '.pcs-borrando-';

    /** Dónde van los respaldos, relativo a src/: fuera de writable-dirs.txt (ADR 0094). */
    const BACKUP_DIRECTORY = 'app/backups/public-site';

    /** Lo que puede pesar pcs.json: uno de verdad no llega a 1 MB, y leer uno enorme gasta muchas veces su tamaño. */
    const MANIFEST_MAX_BYTES = 5242880;

    /** De un sitio que falta entero, sin rastro de una importación cortada, solo se avisa si su respaldo es de estos días. */
    const RECENT_BACKUP = 604800;

    /** Cuánto por delante del reloj puede ir la fecha de un respaldo antes de no contar para el orden. */
    const BACKUP_FUTURE_TOLERANCE = 86400;

    /**
     * El dueño con el que se compara al podar; null es el usuario efectivo del proceso. Solo para las suites, que no
     * pueden crear archivos de otro usuario sin root.
     *
     * @var int|null
     */
    private static $ownerForTesting = null;

    /**
     * false simula que no se puede lanzar `rm` (sin proc_open en el hosting). Solo para las suites.
     *
     * @var bool|null
     */
    private static $commandDeletionForTesting = null;

    /**
     * Se llama con lo anterior ya apartado y lo nuevo sin poner. Solo para las suites, que cortan la importación ahí.
     *
     * @var (callable(): void)|null
     */
    private static $midwayForTesting = null;

    /**
     * @var array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    private $problems = [];

    /**
     * El paquete no trae pcs.json y vale el del sitio instalado: la importación conserva también su DESIGN.md.
     *
     * @var bool
     */
    private $manifestFromInstalled = false;

    /**
     * Los prefijos que sirve el proyecto, del pcs.json que vale (PublicSite::servedPrefixes()).
     *
     * @var string[]
     */
    private $served = [];

    /**
     * Las páginas del sitio instalado que el paquete no trae, de la última check(): al importar se perderían (H792).
     *
     * @var string[]
     */
    private $lostPages = [];

    /**
     * @var string
     */
    private $viewRoot;

    /**
     * @var string
     */
    private $staticsRoot;

    /**
     * @var string
     */
    private $backupRoot;

    /**
     * Donde se guardaban antes (app/cache/public-site/backups/): solo se avisa de lo que queda.
     *
     * @var string
     */
    private $legacyBackupRoot;

    /**
     * Fija el dueño con el que la poda compara (null vuelve al del proceso). Solo para las suites.
     *
     * @param int|null $uid
     * @return void
     */
    public static function ownerForTesting(?int $uid): void
    {
        self::$ownerForTesting = $uid;
    }

    /**
     * Con false, la poda se comporta como si no pudiera lanzar `rm` (null vuelve a lo real). Solo para las suites.
     *
     * @param bool|null $available
     * @return void
     */
    public static function commandDeletionForTesting(?bool $available): void
    {
        self::$commandDeletionForTesting = $available;
    }

    /**
     * @param (callable(): void)|null $midway
     * @return void
     */
    public static function midwayForTesting(?callable $midway): void
    {
        self::$midwayForTesting = $midway;
    }

    /**
     * @param string $folder La carpeta del diseñador
     * @param string $site
     * @param string|null $viewRoot null, app/view
     * @param string|null $staticsRoot null, statics
     * @param string|null $backupRoot null, BACKUP_DIRECTORY
     * @param string|null $legacyBackupRoot null, app/cache/public-site/backups (la de antes: solo se avisa)
     * @param string|null $cacheRoot null, app/cache/public-site
     * @param array<string,string> $currentFiles Archivos del proyecto que se miran y se colocan como están ahora en él, y no como
     *                                           llegaron: ruta relativa a site/ => su origen. Lo decide quien recibe (SiteUpdater)
     */
    public function __construct(
        private readonly string $folder,
        private readonly string $site,
        ?string $viewRoot = null,
        ?string $staticsRoot = null,
        ?string $backupRoot = null,
        ?string $legacyBackupRoot = null,
        private readonly ?string $cacheRoot = null,
        private readonly array $currentFiles = [],
    ) {
        $this->viewRoot = rtrim($viewRoot ?? basepath('app/view'), '/');
        $this->staticsRoot = rtrim($staticsRoot ?? basepath('statics'), '/');
        $this->backupRoot = rtrim($backupRoot ?? basepath(self::BACKUP_DIRECTORY), '/');
        $this->legacyBackupRoot = rtrim($legacyBackupRoot ?? PublicSite::cacheDirectory() . '/backups', '/');
    }

    /**
     * Comprueba sin tocar nada. Solo mira site/ del paquete (y pcs.json); lo demás es del kit o del agente del diseñador.
     *
     * @param bool $isPlacing false: no se va a colocar (la exportación), y da igual que falte el sitio instalado
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}> Con level «error» o «aviso»
     */
    public function check(bool $isPlacing = true): array
    {
        $this->problems = [];
        $this->manifestFromInstalled = false;
        $this->served = [];
        $this->lostPages = [];
        $folder = rtrim($this->folder, '/');
        $siteRoot = $folder . '/' . DesignerKit::SITE_DIRECTORY;
        if (!PublicSite::isValidName($this->site) || in_array($this->site, self::RESERVED_SITES, true)) {
            $this->error('', 0, "El nombre del sitio «{$this->site}» no vale.", 'Usa solo minúsculas, números y guiones, por ejemplo site=mi-sitio (y no ' . implode(', ', self::RESERVED_SITES) . ').');
            return $this->problems;
        }
        //Un site/ o un pcs.json enlazados harían leer (e importar, y servir) otra carpeta que la del paquete.
        if (is_link($siteRoot) || is_link("{$folder}/" . PublicSite::MANIFEST)) {
            $this->error(is_link($siteRoot) ? DesignerKit::SITE_DIRECTORY . '/' : PublicSite::MANIFEST, 0, 'Es un enlace simbólico.', 'Copia la carpeta del paquete con archivos y carpetas normales.');
            return $this->problems;
        }
        $oversized = self::manifestProblem($folder);
        if ($oversized !== null) {
            $this->problems[] = $oversized;
            return $this->problems;
        }
        if (!is_dir($siteRoot)) {
            $this->error($folder, 0, 'No encuentro la carpeta site/ del paquete.', 'Indica con folder= la carpeta que contiene site/: la del paquete, o donde dejaste lo que devolvió el diseñador.');
            return $this->problems;
        }
        //Sin el sitio instalado, lo que se compara con él (contrato, páginas perdidas) daría errores que no son.
        if ($isPlacing && $this->checkMissingSite()) {
            return $this->problems;
        }
        $this->checkDestination();
        $this->checkManifest($folder);
        if (is_link("{$folder}/" . SiteExporter::DESIGN_FILE)) {
            $this->error(SiteExporter::DESIGN_FILE, 0, 'Es un enlace simbólico.', 'Cópialo como archivo normal.');
        }

        //Antes de leer ninguna página: analizar una enorme es lo que hay que evitar.
        $sizes = [];
        foreach (PublicSite::filesIn($siteRoot) as $relative) {
            $sizes[$relative] = (int) filesize($this->sourceOf($relative));
        }
        $oversized = MarkRules::oversizedPages($sizes);
        if ($oversized !== []) {
            array_push($this->problems, ...$oversized);
            return $this->problems;
        }
        foreach (self::filesWithLinks($siteRoot) as $relative => $isLink) {
            $path = DesignerKit::SITE_DIRECTORY . "/{$relative}";
            $top = explode('/', $relative)[0];
            if ($isLink) {
                $this->error($path, 0, 'Es un enlace simbólico.', 'Cópialo como archivo normal.');
            } elseif (str_contains($relative, '\\')) {
                $this->error($path, 0, 'El nombre lleva una barra invertida «\\».', 'Renómbralo sin ella.');
            } elseif (self::isForbidden($relative)) {
                //El error lo da SiteLint, con el texto de CHECK.html; aquí solo no se sigue mirando.
                continue;
            } elseif (!str_contains($relative, '/')) {
                if (!str_ends_with($relative, '.html')) {
                    $this->warning($path, 0, 'En la raíz de site/ solo van las páginas .html: este archivo no se importa.', 'Muévelo a site/assets/ y enlázalo desde ahí.');
                } elseif (!PublicSite::isValidName(substr($relative, 0, -5))) {
                    $this->error($path, 0, 'El nombre de la página no vale.', 'Renómbrala solo con minúsculas, números y guiones (por ejemplo «sobre-nosotros.html») y cambia sus enlaces.');
                }
            } elseif ($top === PublicSite::PAGES_DIRECTORY && preg_match('/\.html$/iD', $relative) === 1) {
                $nested = self::nestedPageProblem((string) preg_replace('/\.html$/D', '', substr($relative, strlen(PublicSite::PAGES_DIRECTORY) + 1)));
                if ($nested !== null) {
                    $this->error($path, 0, $nested['message'], $nested['fix']);
                }
            } elseif ($top === PublicSite::PARTS_DIRECTORY && $relative !== DesignerKit::PARTS_SCRIPT && (substr_count($relative, '/') > 1 || !str_ends_with($relative, '.html') || !PublicSite::isValidName(substr(basename($relative), 0, -5)))) {
                $this->error($path, 0, 'En site/parts/ solo van archivos .html sueltos con nombre de minúsculas, números y guiones.', 'Renómbralo (por ejemplo «menu-principal.html») o muévelo a site/assets/.');
            } elseif (!in_array($top, [PublicSite::PARTS_DIRECTORY, PublicSite::ASSETS_DIRECTORY, 'data'], true) && preg_match('/\.html$/iD', $relative) === 1) {
                $this->warning($path, 0, 'Esta página no se publicará: no está en la raíz de site/ ni en site/pages/.', 'Muévela a site/ o, si va dentro de un tema, a site/pages/<tema>/.');
            } elseif (!in_array($top, [PublicSite::PARTS_DIRECTORY, PublicSite::ASSETS_DIRECTORY, 'data'], true)) {
                $this->warning($path, 0, 'No es parte del formato y no se importa.', 'Si es tuyo, muévelo a site/assets/.');
            }
        }

        $pages = PublicSite::pageNames($siteRoot, true);
        $parts = PublicSite::namesIn("{$siteRoot}/parts");
        if ($pages === []) {
            $this->error('site/', 0, 'No hay ninguna página.', 'Las páginas van sueltas en site/, con extensión .html; la portada es site/index.html.');
        } elseif (PublicSite::namesIn($siteRoot) === []) {
            $this->error('site/', 0, 'No hay ninguna página en la raíz de site/.', 'En site/pages/ van las que cuelgan de un tema; la portada, site/index.html, va en la raíz, y sin ninguna página ahí no se recibe el paquete.');
        } elseif (!in_array('index', $pages, true)) {
            $this->warning('site/index.html', 0, 'No hay portada (site/index.html): la portada del proyecto seguirá siendo la del framework.', 'Si el sitio tiene portada, llámala index.html.');
        }
        $this->checkPageNames($pages);
        $this->checkLostPages($pages);
        $declared = [];
        foreach ($pages as $name) {
            $declared[$name] = Compiler::declaredRecords((string) file_get_contents($this->sourceOf(PublicSite::pagePath($name))));
        }
        $this->checkRecordPages($declared);
        $this->checkListsWithoutRecord($pages, $parts, self::recordMap($declared));
        $compiler = new Compiler($this->site, $pages, $parts, self::recordMap($declared), $this->served);
        $includes = ['' => [], 'parts/' => []];
        foreach (['' => $pages, 'parts/' => $parts] as $directory => $names) {
            foreach ($names as $name) {
                $file = $directory === '' ? PublicSite::pagePath($name) : "{$directory}{$name}.html";
                $result = $compiler->compile((string) file_get_contents($this->sourceOf($file)), $directory === '' ? Compiler::KIND_PAGE : Compiler::KIND_PART, $name);
                $includes[$directory][$name] = $result['parts'];
                foreach ($result['problems'] as $problem) {
                    //Con su «qué hacer», el texto ya es el del diseñador (el mismo que en CHECK.html): va tal cual.
                    if (isset($problem['fix'])) {
                        $this->error(DesignerKit::SITE_DIRECTORY . "/{$file}", $problem['line'], $problem['message'], $problem['fix']);
                        continue;
                    }
                    $this->error(DesignerKit::SITE_DIRECTORY . "/{$file}", $problem['line'], ucfirst(preg_replace('/: (se pinta vacía|se sale como texto y no se ejecuta|sale vacío|se quita|se queda sin filas|no hará nada)$/', '', $problem['message']) ?? '') . '.', self::fixFor($problem['message']));
                }
                foreach ($result['notices'] as $notice) {
                    $this->warning(DesignerKit::SITE_DIRECTORY . "/{$file}", $notice['line'], ucfirst($notice['message']) . '.', 'Pídeselo al equipo del proyecto o quita ese atributo.');
                }
            }
        }
        $this->checkPartGraph($includes['parts/'], $includes['']);
        //Lo que el proyecto exige a las páginas (SiteContract): lo mismo que comprueba CHECK.html, con los mismos textos.
        $texts = [];
        foreach (PublicSite::filesIn($siteRoot) as $relative) {
            $texts[$relative] = preg_match(self::TEXT_FILES_PATTERN, $relative) === 1 ? (string) file_get_contents($this->sourceOf($relative)) : null;
        }
        foreach (SiteContract::problems($texts) as $problem) {
            if ($problem['level'] === 'aviso') {
                $this->warning($problem['file'], $problem['line'], $problem['message'], $problem['fix']);
            } else {
                $this->error($problem['file'], $problem['line'], $problem['message'], $problem['fix']);
            }
        }
        //Los archivos del proyecto (requireFile con origen): idénticos a los suyos, o no se importa.
        foreach (SiteContract::projectFileProblems($siteRoot, $this->currentFiles) as $problem) {
            $this->error($problem['file'], $problem['line'], $problem['message'], $problem['fix']);
        }
        //Lo demás que mira CHECK.html (SiteLint): lo que no es de un sitio, el peso de las imágenes, las referencias, lo que
        //finge, las URL ajenas y los bloques repetidos. Lo oculto (.DS_Store, Thumbs.db, __MACOSX/) no cuenta.
        $lint = [];
        foreach (PublicSite::filesIn($siteRoot) as $relative) {
            $lint[$relative] = ['text' => $texts[$relative] ?? null, 'size' => (int) filesize($this->sourceOf($relative))];
        }
        foreach (SiteLint::problems($lint, SiteContract::handledAttributes(), $this->served) as $problem) {
            if ($problem['level'] === 'error') {
                $this->error($problem['file'], $problem['line'], $problem['message'], $problem['fix']);
            } else {
                $this->warning($problem['file'], $problem['line'], $problem['message'], $problem['fix']);
            }
        }
        return $this->problems;
    }

    /**
     * Si un archivo es de los que el servidor ejecutaría o leería como configuración (rules.json, forbiddenFilesPattern,
     * siempre con su suelo: MarkRules::forbiddenFilesPattern()).
     *
     * @param string $relative
     * @return bool
     */
    public static function isForbidden(string $relative): bool
    {
        return MarkRules::isForbiddenPath($relative);
    }

    /**
     * Partes que se incluyen en círculo, o una página que acabaría pintando más de MAX_PART_INCLUSIONS partes.
     *
     * @param array<string,string[]> $partIncludes Parte => las partes que incluye
     * @param array<string,string[]> $pageIncludes Página => las partes que incluye
     * @return void
     */
    private function checkPartGraph(array $partIncludes, array $pageIncludes): void
    {
        $state = [];
        $cycles = [];
        $visit = function (string $part, array $path) use (&$visit, &$state, &$cycles, $partIncludes): void {
            if (($state[$part] ?? 0) === 2) {
                return;
            }
            if (($state[$part] ?? 0) === 1) {
                $cycles[] = implode(' → ', array_merge(array_slice($path, (int) array_search($part, $path, true)), [$part]));
                return;
            }
            $state[$part] = 1;
            foreach ($partIncludes[$part] ?? [] as $child) {
                $visit($child, array_merge($path, [$part]));
            }
            $state[$part] = 2;
        };
        foreach (array_keys($partIncludes) as $part) {
            $visit((string) $part, []);
        }
        foreach (array_unique($cycles) as $cycle) {
            $this->error('site/parts/', 0, "Las partes se incluyen en círculo: {$cycle}.", 'Quita una de esas <pcs-part> para romper el círculo.');
        }
        if ($cycles !== []) {
            return;
        }
        $memo = [];
        $count = function (string $part) use (&$count, &$memo, $partIncludes): int {
            if (!isset($memo[$part])) {
                $memo[$part] = 0;
                $total = 0;
                foreach ($partIncludes[$part] ?? [] as $child) {
                    $total += 1 + $count($child);
                }
                $memo[$part] = min($total, PHP_INT_MAX >> 1);
            }
            return $memo[$part];
        };
        foreach ($pageIncludes as $page => $parts) {
            $total = 0;
            foreach ($parts as $part) {
                $total += 1 + $count($part);
            }
            if ($total > SiteRenderer::MAX_PART_RENDERS) {
                $this->error(DesignerKit::SITE_DIRECTORY . '/' . PublicSite::pagePath((string) $page), 0, "La página acabaría pintando {$total} partes (más de " . SiteRenderer::MAX_PART_RENDERS . ').', 'Reduce las partes que se incluyen unas dentro de otras.');
            }
        }
    }

    /**
     * Las páginas del sitio instalado que el paquete no trae, de la última check().
     *
     * @return string[]
     */
    public function lostPages(): array
    {
        return $this->lostPages;
    }

    /**
     * Quita los avisos de checkLostPages(): con remove-pages=yes, aconsejar ese argumento sobra.
     *
     * @param array<int,array{level:string,file:string,line:int,message:string,fix:string}> $problems
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    public static function withoutLostPageWarnings(array $problems): array
    {
        return array_values(array_filter($problems, fn (array $p): bool => !($p['level'] === 'aviso' && str_starts_with($p['message'], 'Si se importa, se perdería '))));
    }

    /**
     * El error que para una importación sin remove-pages=yes cuando lostPages() no está vacía.
     *
     * @return array{level:string,file:string,line:int,message:string,fix:string}
     */
    public function lostPagesProblem(): array
    {
        $lostFiles = implode(', ', array_map(fn (string $name): string => DesignerKit::SITE_DIRECTORY . '/' . PublicSite::pagePath($name), $this->lostPages));
        return ['level' => 'error', 'file' => '', 'line' => 0, 'message' => MarkRules::printable('La importación se ha parado: el paquete no trae ' . count($this->lostPages) . " página(s) del sitio instalado «{$this->site}», que se perderían: {$lostFiles}."), 'fix' => 'No se ha tocado nada. Si esas páginas sobran, repite la orden con remove-pages=yes; si no, que vuelvan al paquete en site/.'];
    }

    /**
     * El aviso de que el lector del paquete (site/.pcs/) no es el que el kit exporta hoy. Va aparte de check(), que también usa
     * la exportación: allí el lector viejo se reemplaza por el vigente y no hay nada que avisar. Sin site/.pcs/ no se avisa.
     *
     * @param string $siteRoot
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}> Vacío o un aviso
     */
    public static function oldKitProblems(string $siteRoot): array
    {
        $reader = "{$siteRoot}/" . DesignerKit::READER_DIRECTORY;
        if (!is_dir($reader) || is_link($siteRoot) || is_link($reader)) {
            return [];
        }
        $incoming = [];
        foreach (PublicSite::filesIn($reader) as $relative) {
            if (preg_match(DesignerKit::HIDDEN_PATTERN, $relative) !== 1) {
                $incoming[$relative] = (string) hash_file('sha256', "{$reader}/{$relative}");
            }
        }
        ksort($incoming, \SORT_STRING);
        if ($incoming === DesignerKit::readerHashes()) {
            return [];
        }
        return [['level' => 'aviso', 'file' => DesignerKit::SITE_DIRECTORY . '/' . DesignerKit::READER_DIRECTORY . '/', 'line' => 0, 'message' => self::OLD_KIT_MESSAGE, 'fix' => 'El sitio se comprueba con las reglas de ahora, así que vale. Envíale al diseñador un paquete nuevo para que siga trabajando sobre él.']];
    }

    /**
     * Comprueba y, si no hay errores, coloca el sitio: las páginas de site/ van a app/view/<sitio>/pages/, sus partes a
     * parts/ y site/assets/ a statics/<sitio>/. site/data/ no se guarda: la exportación la genera de los recursos.
     * Si el sitio instalado tiene páginas que el paquete no trae, se para sin tocar nada, salvo con $removePages.
     *
     * @param bool $removePages true (`remove-pages=yes`): quitar las páginas del instalado que el paquete no trae
     * @return array{ok:bool,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,backup:string|null,pruned:string[]}
     */
    public function import(bool $removePages = false): array
    {
        $this->check(); //RETORNO-IGNORADO: son los de $this->problems, que se completan abajo
        $siteRoot = rtrim($this->folder, '/') . '/' . DesignerKit::SITE_DIRECTORY;
        array_push($this->problems, ...self::oldKitProblems($siteRoot));
        $problems = $this->problems;
        if (array_filter($problems, fn (array $p): bool => $p['level'] === 'error') !== []) {
            return ['ok' => false, 'problems' => $problems, 'backup' => null, 'pruned' => []];
        }
        $lostPages = $this->lostPages;
        if ($lostPages !== []) {
            if (!$removePages) {
                $problems[] = $this->lostPagesProblem();
                return ['ok' => false, 'problems' => $problems, 'backup' => null, 'pruned' => []];
            }
            //Lo sustituye, tras colocar, el de dónde quedó cada una.
            $problems = self::withoutLostPageWarnings($problems);
        }
        $suffix = date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $viewTarget = "{$this->viewRoot}/{$this->site}";
        $staticsTarget = "{$this->staticsRoot}/{$this->site}";
        $viewStaging = "{$this->viewRoot}/.pcs-staging-{$this->site}-{$suffix}";
        $staticsStaging = "{$this->staticsRoot}/.pcs-staging-{$this->site}-{$suffix}";
        $backup = "{$this->backupRoot}/{$this->site}-{$suffix}";
        //Cada árbol nace con los permisos de la carpeta que lo contiene (ADR 0104): un servidor no abre la escritura al grupo.
        $viewMask = self::maskInside($this->viewRoot);
        $staticsMask = self::maskInside($this->staticsRoot);
        $previousUmask = umask($viewMask);
        try {
            $hashes = [];
            foreach (PublicSite::pageFiles($siteRoot, true) as ['name' => $name, 'file' => $file]) {
                self::copyFile($this->sourceOf($file), "{$viewStaging}/pages/{$name}.html");
                $hashes[$file] = (string) hash_file('sha256', "{$viewStaging}/pages/{$name}.html");
            }
            foreach (PublicSite::namesIn("{$siteRoot}/parts") as $name) {
                self::copyFile($this->sourceOf("parts/{$name}.html"), "{$viewStaging}/parts/{$name}.html");
                $hashes["parts/{$name}.html"] = (string) hash_file('sha256', "{$viewStaging}/parts/{$name}.html");
            }
            self::ensureDirectory("{$viewStaging}/parts");
            umask($staticsMask); //RETORNO-IGNORADO: la de antes la repone el finally
            foreach (PublicSite::filesIn("{$siteRoot}/assets") as $relative) {
                if (preg_match(DesignerKit::HIDDEN_PATTERN, $relative) === 1) {
                    continue;
                }
                self::copyFile($this->sourceOf("assets/{$relative}"), "{$staticsStaging}/{$relative}");
                $hashes["assets/{$relative}"] = (string) hash_file('sha256', "{$staticsStaging}/{$relative}");
            }
            self::ensureDirectory($staticsStaging);
            umask($viewMask); //RETORNO-IGNORADO: ídem
            //Las notas del diseño viajan con el sitio, dentro de la misma escritura atómica; PROJECT.md no.
            $designFile = rtrim($this->folder, '/') . '/' . SiteExporter::DESIGN_FILE;
            if (is_file($designFile) && !is_link($designFile)) {
                $designBytes = file_get_contents($designFile);
                if ($designBytes === false) {
                    throw new \RuntimeException("no se pudo leer {$designFile}");
                }
                self::write("{$viewStaging}/" . SiteExporter::DESIGN_FILE, $designBytes);
            } elseif ($this->manifestFromInstalled && is_file("{$viewTarget}/" . SiteExporter::DESIGN_FILE) && !is_link("{$viewTarget}/" . SiteExporter::DESIGN_FILE)) {
                //Solo site/: las notas del diseño que no vuelven son las del sitio instalado.
                $designBytes = file_get_contents("{$viewTarget}/" . SiteExporter::DESIGN_FILE);
                if ($designBytes === false) {
                    throw new \RuntimeException("no se pudo leer {$viewTarget}/" . SiteExporter::DESIGN_FILE);
                }
                self::write("{$viewStaging}/" . SiteExporter::DESIGN_FILE, $designBytes);
                $problems[] = ['level' => 'aviso', 'file' => SiteExporter::DESIGN_FILE, 'line' => 0, 'message' => 'El paquete no trae DESIGN.md: se conserva el del sitio instalado.', 'fix' => 'Si el diseñador lo cambió, que lo devuelva junto a site/.'];
            }
            $generated = self::generated("{$viewStaging}/parts", "{$viewStaging}/pages", false);
            self::write("{$viewStaging}/" . DesignerKit::PARTS_SCRIPT, $generated[DesignerKit::PARTS_SCRIPT]);
            foreach ($generated as $relative => $content) {
                $hashes[$relative] = hash('sha256', $content);
            }
            self::write("{$viewStaging}/" . PublicSite::MANIFEST, DesignerKit::manifest($this->site, $hashes, null, $this->served));
            //Lo lee el motor al servir (PublicSite::recordPages()): las fichas no se buscan página a página en cada petición.
            self::write("{$viewStaging}/" . PublicSite::RECORDS_FILE, self::recordsJson(self::recordPages("{$viewStaging}/pages")));
            //Igual con las listas (PublicSite::listPages()): el listado de fábrica de un módulo redirige a la suya (H788).
            self::write("{$viewStaging}/" . PublicSite::LISTS_FILE, self::recordsJson(self::listPages("{$viewStaging}/pages")));

            //Solo el dueño entra: el grupo de la web no puede cambiar nada dentro de un respaldo.
            self::ensurePrivateDirectory($this->backupRoot);
            self::ensurePrivateDirectory($backup);
            self::uninterrupted(fn () => self::place($viewStaging, $viewTarget, $staticsStaging, $staticsTarget, $backup));
        } catch (\Throwable $e) {
            self::removeTree($viewStaging);
            self::removeTree($staticsStaging);
            if (is_dir($backup) && (scandir($backup) ?: []) === ['.', '..']) {
                @rmdir($backup); //RETORNO-IGNORADO: un respaldo vacío que queda no estorba
            }
            $this->problems[] = ['level' => 'error', 'file' => '', 'line' => 0, 'message' => MarkRules::printable('No se pudo colocar el sitio: ' . $e->getMessage()), 'fix' => MarkRules::printable("No se cambió nada. Revisa los permisos de app/view/, statics/ y {$this->backupRoot}; si quedó un respaldo, está en {$backup}.")];
            return ['ok' => false, 'problems' => $this->problems, 'backup' => null, 'pruned' => []];
        } finally {
            umask($previousUmask);
        }
        //En local un aviso de unlink es una excepción, y el sitio ya está colocado: se avisa y se sigue.
        try {
            $cached = (new SiteRenderer($this->site, null, $this->cacheRoot))->clearCache();
        } catch (\Throwable) {
            $cached = 1;
        }
        if ($cached > 0) {
            $cache = ($this->cacheRoot ?? PublicSite::cacheDirectory()) . "/{$this->site}";
            $problems[] = ['level' => 'aviso', 'file' => '', 'line' => 0, 'message' => MarkRules::printable("No se pudo vaciar la caché de páginas del sitio: {$cache}."), 'fix' => MarkRules::printable("El sitio ya está colocado. Corrige los permisos de esa carpeta y borra a mano lo que tiene dentro.")];
        }
        $hasBackup = is_dir("{$backup}/view") || is_dir("{$backup}/statics");
        if (!$hasBackup) {
            @rmdir($backup); //RETORNO-IGNORADO: era la primera importación: no había nada que respaldar
        }
        //El sitio queda como el paquete: sin su DESIGN.md, el anterior sale (y se dice dónde quedó).
        if (is_file("{$backup}/view/" . SiteExporter::DESIGN_FILE) && !is_file("{$viewTarget}/" . SiteExporter::DESIGN_FILE)) {
            $problems[] = ['level' => 'aviso', 'file' => SiteExporter::DESIGN_FILE, 'line' => 0, 'message' => 'El paquete no trae DESIGN.md: se quitó el anterior, que está en el respaldo.', 'fix' => MarkRules::printable("Si lo querías, cópialo de {$backup}/view/" . SiteExporter::DESIGN_FILE . ' al paquete y vuelve a importar.')];
        }
        try {
            $legacy = is_dir($this->legacyBackupRoot) ? array_diff(scandir($this->legacyBackupRoot) ?: [], ['.', '..']) : [];
        } catch (\Throwable) {
            //En local un aviso de scandir es una excepción, y el sitio ya está colocado: se avisa y se sigue.
            $legacy = [];
            $problems[] = ['level' => 'aviso', 'file' => '', 'line' => 0, 'message' => MarkRules::printable('No se pudo leer la carpeta de los respaldos de antes, ' . $this->legacyBackupRoot . '.'), 'fix' => MarkRules::printable('El sitio ya está colocado. Revisa sus permisos; si guarda respaldos que no necesitas, bórralos a mano.')];
        }
        if ($legacy !== []) {
            $problems[] = ['level' => 'aviso', 'file' => '', 'line' => 0, 'message' => MarkRules::printable('Quedan respaldos de importaciones anteriores en ' . $this->legacyBackupRoot . ' (' . count($legacy) . '): ya no se usan ni se podan, porque los respaldos van ahora en ' . $this->backupRoot . '.'), 'fix' => MarkRules::printable('Si no los necesitas, bórralos a mano; si alguno sí, cópialo fuera antes.')];
        }
        foreach ($lostPages as $name) {
            $problems[] = ['level' => 'aviso', 'file' => MarkRules::printable(DesignerKit::SITE_DIRECTORY . '/' . PublicSite::pagePath($name)), 'line' => 0, 'message' => MarkRules::printable('Se quitó la página ' . DesignerKit::SITE_DIRECTORY . '/' . PublicSite::pagePath($name) . " del sitio (remove-pages=yes): el paquete no la traía. Está en el respaldo, {$backup}/view/" . PublicSite::PAGES_DIRECTORY . "/{$name}.html."), 'fix' => 'Si la querías, cópiala del respaldo a ' . DesignerKit::SITE_DIRECTORY . '/' . PublicSite::pagePath($name) . ' del paquete y vuelve a importar.'];
        }
        $pruning = $this->pruneBackups($hasBackup ? $backup : null);
        foreach ($pruning['notes'] as [$message, $fix]) {
            $problems[] = ['level' => 'aviso', 'file' => '', 'line' => 0, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
        }
        return ['ok' => true, 'problems' => $problems, 'backup' => $hasBackup ? $backup : null, 'pruned' => $pruning['pruned']];
    }

    /**
     * La umask con la que lo que se cree sale con los permisos de esa carpeta; si no se leen, 0755 y 0644.
     *
     * @param string $container
     * @return int
     */
    private static function maskInside(string $container): int
    {
        return 0777 & ~(InheritedDirectory::modeInside($container) ?? 0755);
    }

    /**
     * Aparta lo anterior al respaldo y pone lo nuevo. Si algo falla, lo nuevo sale y lo anterior vuelve a su sitio.
     *
     * @param string $viewStaging
     * @param string $viewTarget
     * @param string $staticsStaging
     * @param string $staticsTarget
     * @param string $backup
     * @return void
     * @throws \Throwable
     */
    private static function place(string $viewStaging, string $viewTarget, string $staticsStaging, string $staticsTarget, string $backup): void
    {
        $done = [];
        try {
            if (is_dir($viewTarget)) {
                self::move($viewTarget, "{$backup}/view");
                $done[] = ["{$backup}/view", $viewTarget];
            }
            if (is_dir($staticsTarget)) {
                self::move($staticsTarget, "{$backup}/statics");
                $done[] = ["{$backup}/statics", $staticsTarget];
            }
            if (self::$midwayForTesting !== null) {
                (self::$midwayForTesting)();
            }
            self::move($viewStaging, $viewTarget);
            $done[] = [$viewTarget, null];
            self::move($staticsStaging, $staticsTarget);
        } catch (\Throwable $e) {
            foreach (array_reverse($done) as [$from, $to]) {
                if ($to === null) {
                    self::removeTree($from);
                } else {
                    @rename($from, $to); //RETORNO-IGNORADO: si no vuelve, el respaldo sigue en $backup y el reporte lo dice
                }
            }
            throw $e;
        }
    }

    /**
     * Hace algo que un Ctrl+C no puede dejar a medias: la señal espera a que termine. Sin pcntl, se hace sin esa protección.
     *
     * @param callable(): void $do
     * @return void
     */
    public static function uninterrupted(callable $do): void
    {
        $previous = [];
        $blocked = function_exists('pcntl_sigprocmask') && pcntl_sigprocmask(\SIG_BLOCK, [\SIGINT, \SIGTERM, \SIGHUP], $previous);
        try {
            $do();
        } finally {
            if ($blocked) {
                pcntl_sigprocmask(\SIG_SETMASK, is_array($previous) ? $previous : []); //RETORNO-IGNORADO: solo repone lo que había
            }
        }
    }

    /**
     * Deja los BACKUPS_KEPT respaldos más recientes de este sitio y borra los demás; solo tras una importación buena.
     * Del sitio es solo la carpeta real (no un enlace) «<sitio>-AAAAMMDDhhmmss-<6 hex>» exacta y del mismo dueño que este
     * proceso, que es quien crea los respaldos: un señuelo de otro usuario no se toca. Una fecha de más de un día en el
     * futuro no cuenta para el orden. Antes de borrar, se renombra a BACKUP_DELETING_PREFIX: lo que quede a medias ya no
     * casa con el patrón.
     *
     * @param string|null $current El respaldo de esta importación: nunca se borra
     * @return array{pruned:string[],notes:array<int,array{0:string,1:string}>} Lo borrado y los avisos
     */
    private function pruneBackups(?string $current): array
    {
        $pruned = [];
        $notes = [];
        $owner = self::$ownerForTesting ?? (function_exists('posix_geteuid') ? posix_geteuid() : null);
        try {
            $entries = is_dir($this->backupRoot) ? scandir($this->backupRoot) : [];
        } catch (\Throwable) {
            //En local un aviso de scandir es una excepción: el sitio ya está colocado, así que solo se avisa.
            $entries = false;
        }
        if ($entries === false) {
            return ['pruned' => [], 'notes' => [["No se pudo leer la carpeta de respaldos {$this->backupRoot}: no se ha podado nada.", 'El sitio ya está colocado. Revisa los permisos de esa carpeta.']]];
        }
        if ($owner === null) {
            return ['pruned' => [], 'notes' => [['No se sabe con qué usuario corre la orden (falta la extensión posix de PHP): no se han podado los respaldos antiguos.', 'El sitio ya está colocado. Borra a mano los respaldos que sobren en ' . $this->backupRoot . '.']]];
        }
        $pattern = '/^' . preg_quote($this->site, '/') . '-(\d{14})-[0-9a-f]{6}$/D';
        $limit = date('YmdHis', time() + self::BACKUP_FUTURE_TOLERANCE);
        $own = [];
        foreach ($entries as $name) {
            $path = "{$this->backupRoot}/{$name}";
            if (preg_match($pattern, $name, $match) !== 1 || is_link($path) || !is_dir($path)) {
                continue;
            }
            //lstat: el dueño de la entrada, sin seguir un enlace que aparezca entre medias.
            $stat = @lstat($path);
            if ($stat === false || $stat['uid'] !== $owner) {
                $notes[] = ["Un respaldo de este sitio es de otro usuario y no se ha tocado: {$path}.", 'Si sobra, revísalo y bórralo a mano.'];
                continue;
            }
            if (strcmp($match[1], $limit) > 0) {
                $notes[] = ["Un respaldo lleva una fecha futura y no cuenta para saber cuáles son los más recientes: {$path}.", 'Revisa el reloj del servidor; si el respaldo sobra, bórralo a mano.'];
                continue;
            }
            $own[] = $name;
        }
        rsort($own, \SORT_STRING);
        foreach (array_slice($own, self::BACKUPS_KEPT) as $name) {
            $path = "{$this->backupRoot}/{$name}";
            if ($path === $current) {
                continue;
            }
            $deleting = "{$this->backupRoot}/" . self::BACKUP_DELETING_PREFIX . $name;
            if (!@rename($path, $deleting)) {
                $notes[] = ["No se pudo borrar un respaldo antiguo del sitio: {$path}.", 'El sitio ya está colocado. Revisa los permisos de esa carpeta y bórrala a mano si sobra.'];
                continue;
            }
            //Lo renombrado tiene que seguir siendo una carpeta real del mismo dueño: si no, no se borra.
            $stat = @lstat($deleting);
            if ($stat === false || $stat['uid'] !== $owner || is_link($deleting) || !is_dir($deleting)) {
                $notes[] = ["Un respaldo cambió mientras se podaba y no se ha borrado: {$deleting}.", 'Revísalo y bórralo a mano si sobra.'];
                continue;
            }
            //Con rm y no con removeTree(): rm recorre el árbol con openat y unlinkat, sin seguir un enlace que alguien con
            //escritura en el respaldo cambie a mitad del borrado; removeTree() abre cada carpeta por su ruta.
            $deleted = self::deleteWithCommand($deleting);
            clearstatcache(true, $deleting);
            if ($deleted === null) {
                $notes[] = ["No se pudo lanzar rm para borrar un respaldo antiguo del sitio (proc_open no está disponible): queda en {$deleting}.", 'El sitio ya está colocado. Bórralo a mano; para que la poda funcione, la terminal necesita proc_open.'];
            } elseif (!$deleted || @lstat($deleting) !== false) {
                $notes[] = ["No se pudo borrar del todo un respaldo antiguo del sitio: {$deleting}.", 'El sitio ya está colocado. Revisa los permisos de esa carpeta y bórrala a mano.'];
            } else {
                $pruned[] = $path;
            }
        }
        return ['pruned' => $pruned, 'notes' => $notes];
    }

    /**
     * Borra una carpeta con `rm -rf --`, sin shell: los argumentos van en un array.
     *
     * @param string $path
     * @return bool|null true si rm salió con 0, false si no, null si no se pudo lanzar
     */
    private static function deleteWithCommand(string $path): ?bool
    {
        if (self::$commandDeletionForTesting === false || !function_exists('proc_open')) {
            return null;
        }
        try {
            $process = @proc_open(['rm', '-rf', '--', $path], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        } catch (\Throwable) {
            return null;
        }
        if (!is_resource($process)) {
            return null;
        }
        foreach ($pipes as $pipe) {
            @stream_get_contents($pipe); //RETORNO-IGNORADO: se vacía para que rm no se bloquee escribiendo; no se usa
            @fclose($pipe); //RETORNO-IGNORADO: cerrar la tubería no cambia el resultado de rm
        }
        return proc_close($process) === 0;
    }

    /**
     * parts/parts.js y los data/<recurso>.js (relativos a site/), generados igual al importar que al exportar.
     *
     * @param string $partsDirectory
     * @param string $pagesDirectory
     * @param bool $packaged Si $pagesDirectory es site/ de un paquete (PublicSite::pageFiles())
     * @return array<string,string> Ruta relativa a site/ => contenido
     */
    public static function generated(string $partsDirectory, string $pagesDirectory, bool $packaged): array
    {
        $parts = [];
        foreach (PublicSite::namesIn($partsDirectory) as $name) {
            $parts[$name] = (string) file_get_contents("{$partsDirectory}/{$name}.html");
        }
        return [DesignerKit::PARTS_SCRIPT => DesignerKit::partsScript($parts, PublicSite::pageNames($pagesDirectory, $packaged), self::recordPages($pagesDirectory))] + DesignerKit::dataScripts($pagesDirectory, $partsDirectory, $packaged);
    }

    /**
     * Las fichas de las páginas de una carpeta: recurso => la página que lo declara con <meta name="pcs-record">.
     *
     * @param string $pagesDirectory
     * @return array<string,string> Con las claves ordenadas
     */
    public static function recordPages(string $pagesDirectory): array
    {
        $declared = [];
        foreach (PublicSite::namesIn($pagesDirectory) as $name) {
            $declared[$name] = Compiler::declaredRecords((string) file_get_contents("{$pagesDirectory}/{$name}.html"));
        }
        return self::recordMap($declared);
    }

    /**
     * Las páginas de una carpeta que listan cada recurso en su propio HTML (Compiler::declaredLists()).
     *
     * @param string $pagesDirectory La de un sitio importado (app/view/<sitio>/pages)
     * @return array<string,string[]> Recurso => las páginas, ordenadas; con las claves ordenadas
     */
    public static function listPages(string $pagesDirectory): array
    {
        $lists = [];
        foreach (PublicSite::pageNames($pagesDirectory, false) as $name) {
            foreach (Compiler::declaredLists((string) file_get_contents("{$pagesDirectory}/{$name}.html")) as $resource) {
                $lists[$resource][] = $name;
            }
        }
        ksort($lists, \SORT_STRING);
        return $lists;
    }

    /**
     * Recurso => su ficha, desde lo que declara cada página: la primera meta de cada una; con dos fichas del mismo recurso,
     * la primera por nombre (la importación ya lo da por error). La portada, contacto, una página en una carpeta y una meta sin
     * recurso no son fichas.
     *
     * @param array<string,string[]> $declared Página => los recursos de sus metas pcs-record
     * @return array<string,string>
     */
    public static function recordMap(array $declared): array
    {
        ksort($declared, \SORT_STRING);
        $records = [];
        foreach ($declared as $page => $resources) {
            $page = (string) $page;
            if ($resources !== [] && $resources[0] !== '' && !array_key_exists($page, PublicSite::FRAMEWORK_PAGES) && !str_contains($page, '/')) {
                $records[$resources[0]] ??= $page;
            }
        }
        ksort($records, \SORT_STRING);
        return $records;
    }

    /**
     * app/view/<sitio>/records.json (y lists.json): un objeto con las claves ordenadas, `{}` si no hay fichas.
     *
     * @param array<string,string|string[]> $records
     * @return string
     */
    public static function recordsJson(array $records): string
    {
        ksort($records, \SORT_STRING);
        return json_encode($records === [] ? new \stdClass() : $records, \JSON_PRETTY_PRINT | DesignerKit::JSON_FLAGS) . "\n";
    }

    /**
     * Un recurso tiene una sola ficha: dos páginas con la misma meta pcs-record son un error.
     *
     * @param array<string,string[]> $declared Página => los recursos de sus metas pcs-record
     * @return void
     */
    private function checkRecordPages(array $declared): void
    {
        ksort($declared, \SORT_STRING);
        $owners = [];
        foreach ($declared as $page => $resources) {
            //Sin recurso ya es error en su página (La meta pcs-record no dice de qué recurso es la ficha).
            if ($resources !== [] && $resources[0] !== '' && !str_contains((string) $page, '/')) {
                $owners[$resources[0]][] = (string) $page;
            }
        }
        foreach ($owners as $resource => $pages) {
            foreach (array_slice($pages, 1) as $other) {
                $this->error(DesignerKit::SITE_DIRECTORY . "/{$other}.html", 0, "Dos páginas son la ficha de «{$resource}»: «{$pages[0]}» y «{$other}».", 'Deja la meta pcs-record en una sola.');
            }
        }
    }

    /**
     * Una lista cuyo molde enlaza a la ficha de cada elemento ({{url}}) sin que el paquete traiga la ficha de ese recurso:
     * aviso, no error; el enlace abre la vista del módulo (H763). Una lista sin {{url}} no avisa.
     *
     * @param string[] $pages
     * @param string[] $parts
     * @param array<string,string> $records Recurso => su ficha (recordMap)
     * @return void
     */
    private function checkListsWithoutRecord(array $pages, array $parts, array $records): void
    {
        foreach (['' => $pages, PublicSite::PARTS_DIRECTORY . '/' => $parts] as $directory => $names) {
            foreach ($names as $name) {
                $file = $directory === '' ? PublicSite::pagePath($name) : "{$directory}{$name}.html";
                $html = (string) file_get_contents($this->sourceOf($file));
                if (!str_contains($html, 'pcs-list')) {
                    continue;
                }
                $document = Compiler::parse(Compiler::voidMarks($html) ?? $html);
                foreach ($document->querySelectorAll('pcs-list[resource], [' . MarkRules::LIST_ATTRIBUTE . ']') as $list) {
                    /** @var \Dom\Element $list */
                    $isMark = $list->localName === 'pcs-list';
                    $resource = trim((string) $list->getAttribute($isMark ? 'resource' : MarkRules::LIST_ATTRIBUTE));
                    //Un recurso que no existe ya es error en su página. El buscador no tiene ficha: cada resultado lleva a su página.
                    if ($resource === '' || array_key_exists($resource, $records) || ResourceRegistry::get($resource) === null || SiteSearch::isSearcher($resource) || preg_match('/\{\{\s*+[@!]?url\s*+\}\}/', $list->innerHTML) !== 1) {
                        continue;
                    }
                    $mark = $isMark ? "<pcs-list resource=\"{$resource}\">" : MarkRules::LIST_ATTRIBUTE . "=\"{$resource}\"";
                    $this->warning(DesignerKit::SITE_DIRECTORY . "/{$file}", $list->getLineNo() + 1, "La lista {$mark} enlaza cada elemento con {{url}}, pero el paquete no trae la ficha de «{$resource}»: el enlace abrirá la página de fábrica del módulo, no una del diseño.", "Si el diseño tiene la página del detalle, ponle <meta name=\"pcs-record\" content=\"{$resource}\"> y márcala con data-pcs-record; si no, quita el enlace o déjalo así a propósito.");
                }
            }
        }
    }

    /**
     * El error de un pcs.json demasiado grande para leerlo; null si cabe o no está.
     *
     * @param string $folder
     * @return array{level:string,file:string,line:int,message:string,fix:string}|null
     */
    public static function manifestProblem(string $folder): ?array
    {
        $file = "{$folder}/" . PublicSite::MANIFEST;
        if (!is_file($file) || (int) filesize($file) <= self::MANIFEST_MAX_BYTES) {
            return null;
        }
        return ['level' => 'error', 'file' => PublicSite::MANIFEST, 'line' => 0, 'message' => 'pcs.json pasa de ' . intdiv(self::MANIFEST_MAX_BYTES, 1048576) . ' MB: no es el que hace el kit.', 'fix' => 'Que el diseñador lo rehaga con «Actualizar el paquete» en CHECK.html, o que devuelva solo site/.'];
    }

    /**
     * De dónde sale un archivo de site/: del paquete, o del proyecto si se coloca el suyo.
     *
     * @param string $relative Relativa a site/
     * @return string
     */
    private function sourceOf(string $relative): string
    {
        return $this->currentFiles[$relative] ?? rtrim($this->folder, '/') . '/' . DesignerKit::SITE_DIRECTORY . "/{$relative}";
    }

    /**
     * Si falta la vista del sitio y un respaldo suyo la tiene: con el montaje de una importación al lado, o con los estáticos
     * en su sitio, para; colocar el paquete como si fuera el primero no diría qué páginas se pierden. Sin nada de eso, el
     * sitio se quitó entero (deshacer una primera entrega lo deja así): avisa y se sigue. Nunca restaura nada.
     *
     * @return bool Si paró
     */
    private function checkMissingSite(): bool
    {
        $view = "{$this->viewRoot}/{$this->site}";
        $statics = "{$this->staticsRoot}/{$this->site}";
        if (file_exists($view) || is_link($view)) {
            return false;
        }
        $backup = $this->latestSiteBackup();
        if ($backup === null) {
            return false;
        }
        //El montaje de la importación que hizo ese respaldo lleva su misma fecha y código: si sigue ahí, no terminó.
        $suffix = substr(basename($backup['path']), strlen($this->site) + 1);
        $staging = array_values(array_filter(["{$this->viewRoot}/.pcs-staging-{$this->site}-{$suffix}", "{$this->staticsRoot}/.pcs-staging-{$this->site}-{$suffix}"], fn (string $directory): bool => is_dir($directory) && !is_link($directory)));
        $pages = count(PublicSite::pageNames("{$backup['path']}/view/" . PublicSite::PAGES_DIRECTORY, false));
        $described = 'Hay un respaldo suyo del ' . date('Y-m-d H:i:s', $backup['time']) . ", con {$pages} página(s): {$backup['path']}.";
        if ($staging === [] && !is_dir($statics)) {
            if ($backup['time'] >= time() - self::RECENT_BACKUP) {
                $this->warning("app/view/{$this->site}/", 0, "El sitio «{$this->site}» no estaba instalado: se coloca como si fuera la primera vez. {$described}", 'Si lo quitaste tú, no tienes que hacer nada. Si no, lo que había está en esa carpeta.');
            }
            return false;
        }
        $fromBackup = $this->restoreFromBackup($backup['path'], $staging);
        if ($staging !== []) {
            $this->missingSiteError("una importación se cortó a mitad. {$described}", ['No se ha tocado nada. Mira si ese respaldo es el que quieres. Si lo es, devuélvelo a su sitio y repite tu orden. Si el sitio se quitó a propósito, saca esa carpeta de los respaldos y repite.', ...$fromBackup]);
            return true;
        }
        $fromGit = $this->restoreFromGit();
        $lines = $fromGit !== null
            ? ['No se ha tocado nada. Lo primero, git: esta orden, desde la raíz del proyecto, devuelve el sitio como estaba en git. Después, repite la tuya:', $fromGit, 'Si no es eso lo que quieres, el respaldo es lo que había ANTES de la última importación.', ...$fromBackup]
            : ['No se ha tocado nada. El sitio no está en git. El respaldo es lo que había ANTES de la última importación: si te vale, devuélvelo a su sitio y repite tu orden.', ...$fromBackup];
        $this->missingSiteError("están sus estáticos, pero no sus páginas. {$described}", $lines);
        return true;
    }

    /**
     * El error del sitio que falta. Cada orden va en su propia línea, y por eso no pasa por error(), que las juntaría.
     *
     * @param string $cause
     * @param string[] $lines
     * @return void
     */
    private function missingSiteError(string $cause, array $lines): void
    {
        $this->problems[] = ['level' => 'error', 'file' => MarkRules::printable("app/view/{$this->site}/"), 'line' => 0, 'message' => MarkRules::printable("Falta el sitio instalado «{$this->site}»: {$cause}"), 'fix' => implode("\n", array_map(MarkRules::printable(...), $lines))];
    }

    /**
     * La orden que devuelve el sitio desde el índice de git o, si alguien lo quitó también de ahí, desde el último commit; null
     * si no está en ninguno o no hay git. Unos estáticos con cambios sin
     * commitear no entran: git restore los borraría.
     *
     * @return string|null
     */
    private function restoreFromGit(): ?string
    {
        $root = is_dir($this->viewRoot) ? Repository::run($this->viewRoot, ['rev-parse', '--show-toplevel']) : null;
        $root = $root !== null ? realpath(rtrim($root, "\n")) : false;
        $viewRoot = realpath($this->viewRoot);
        $staticsRoot = realpath($this->staticsRoot);
        if ($root === false || $viewRoot === false || !str_starts_with($viewRoot, "{$root}/")) {
            return null;
        }
        $view = substr($viewRoot, strlen($root) + 1) . "/{$this->site}";
        //Sin --staged: una página preparada y sin commitear tiene ahí su única copia.
        $manifest = "{$view}/" . PublicSite::MANIFEST;
        $isPrepared = (Repository::run($root, ['ls-files', '-z', '--', $manifest]) ?? '') !== '';
        if ((!$isPrepared && (Repository::run($root, ['ls-tree', '-z', '--name-only', '--full-tree', 'HEAD', '--', $manifest]) ?? '') === '') || !self::isPasteable($view)) {
            return null;
        }
        $order = 'git restore ' . ($isPrepared ? '' : '--source=HEAD --worktree ') . '-- ' . self::shellPath($view);
        if ($staticsRoot !== false && str_starts_with($staticsRoot, "{$root}/")) {
            $statics = substr($staticsRoot, strlen($root) + 1) . "/{$this->site}";
            if (self::isPasteable($statics) && (Repository::run($root, ['ls-files', '-z', '--', $statics]) ?? '') !== '' && Repository::uncommitted($root, [$statics]) === []) {
                $order .= ' ' . self::shellPath($statics);
            }
        }
        return $order;
    }

    /**
     * La orden que devuelve el sitio desde un respaldo, sin borrar nada ni gastarlo. Pegada dos veces, la segunda no hace nada:
     * una copia sobre una carpeta que ya está la metería dentro.
     *
     * @param string $backup
     * @param string[] $staging El montaje de una importación cortada: se guarda con el respaldo
     * @return string[] Las líneas para enseñar
     */
    private function restoreFromBackup(string $backup, array $staging): array
    {
        $view = "{$this->viewRoot}/{$this->site}";
        $statics = "{$this->staticsRoot}/{$this->site}";
        $withStatics = is_dir("{$backup}/statics");
        //Una ruta con un carácter que no se enseña saldría recortada, y la orden sería otra.
        if (!self::isPasteable("{$backup}{$view}{$statics}")) {
            return ['La ruta lleva caracteres que la terminal no enseña, así que no hay una orden para pegar. Copia a mano la carpeta view/ de ese respaldo como ' . "app/view/{$this->site}/" . ($withStatics ? ', y su carpeta statics/ como ' . "statics/{$this->site}/; si esa ya existe, apártala antes" : '') . '.'];
        }
        $aside = "{$backup}/statics-apartada";
        $steps = ['test ! -e ' . self::shellPath($view)];
        if ($withStatics) {
            if (is_dir($statics)) {
                $steps[] = 'test ! -e ' . self::shellPath($aside);
                $steps[] = 'mv ' . self::shellPath($statics) . ' ' . self::shellPath($aside);
            } else {
                $steps[] = 'test ! -e ' . self::shellPath($statics);
            }
            $steps[] = 'cp -a ' . self::shellPath("{$backup}/statics") . ' ' . self::shellPath($statics);
        }
        //La vista, al final: con ella puesta el sitio vuelve a contar como instalado.
        $steps[] = 'cp -a ' . self::shellPath("{$backup}/view") . ' ' . self::shellPath($view);
        //Nada de borrar en una orden que se pega: el montaje se guarda con el respaldo.
        foreach ($staging as $directory) {
            $steps[] = 'mv ' . self::shellPath($directory) . ' ' . self::shellPath("{$backup}/montaje-" . basename(dirname($directory)));
        }
        return ['La orden para devolver el respaldo, entera:', implode(' && ', $steps)];
    }

    /**
     * Si una ruta se enseña en la terminal tal cual es (MarkRules::printable() le quitaría lo que no).
     *
     * @param string $path
     * @return bool
     */
    private static function isPasteable(string $path): bool
    {
        return mb_check_encoding($path, 'UTF-8') && MarkRules::printable($path) === $path;
    }

    /**
     * El respaldo más reciente de este sitio que tiene su vista, con las mismas exigencias que la poda: carpeta real, con el
     * nombre exacto, de este usuario y sin fecha futura.
     *
     * @return array{path:string,time:int}|null
     */
    private function latestSiteBackup(): ?array
    {
        $owner = self::$ownerForTesting ?? (function_exists('posix_geteuid') ? posix_geteuid() : null);
        $names = is_dir($this->backupRoot) && is_readable($this->backupRoot) ? (scandir($this->backupRoot, \SCANDIR_SORT_DESCENDING) ?: []) : [];
        foreach ($names as $name) {
            $path = "{$this->backupRoot}/{$name}";
            if (preg_match('/^' . preg_quote($this->site, '/') . '-(\d{14})-[0-9a-f]{6}$/D', $name, $match) !== 1 || is_link($path) || !is_dir($path) || is_link("{$path}/view") || !is_file("{$path}/view/" . PublicSite::MANIFEST)) {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('YmdHis', $match[1]);
            if ($date === false || $date->getTimestamp() > time() + self::BACKUP_FUTURE_TOLERANCE || ($owner !== null && @fileowner($path) !== $owner)) {
                continue;
            }
            return ['path' => $path, 'time' => $date->getTimestamp()];
        }
        return null;
    }

    /**
     * Una ruta para pegarla en una terminal: entre comillas solo si le hacen falta.
     *
     * @param string $path
     * @return string
     */
    private static function shellPath(string $path): string
    {
        return preg_match('#^[\w./-]+$#D', $path) === 1 ? $path : escapeshellarg($path);
    }

    /**
     * El sitio no pisa una carpeta del framework: si app/view/<sitio> o statics/<sitio> existen, tienen que ser de un
     * sitio importado antes (con su pcs.json).
     *
     * @return void
     */
    private function checkDestination(): void
    {
        $view = "{$this->viewRoot}/{$this->site}";
        $imported = is_file("{$view}/" . PublicSite::MANIFEST);
        if (is_dir($view) && !$imported) {
            $this->error("app/view/{$this->site}/", 0, 'Esa carpeta ya existe y no es de un sitio importado.', 'Elige otro nombre de sitio con site=.');
        }
        if (is_dir("{$this->staticsRoot}/{$this->site}") && !$imported) {
            $this->error("statics/{$this->site}/", 0, 'Esa carpeta de estáticos ya existe y no es de un sitio importado.', 'Elige otro nombre de sitio con site=.');
        }
    }

    /**
     * El pcs.json del paquete o, si no lo trae, el del sitio instalado con el mismo nombre (H549 e).
     *
     * @param string $folder
     * @return void
     */
    private function checkManifest(string $folder): void
    {
        $installed = $this->installedManifest();
        $packageFile = "{$folder}/" . PublicSite::MANIFEST;
        if (!file_exists($packageFile) && $installed !== null) {
            $this->manifestFromInstalled = true;
            $this->warning(PublicSite::MANIFEST, 0, "El paquete no trae pcs.json: se toma el del sitio instalado «{$this->site}» (app/view/{$this->site}/pcs.json).", 'Si el diseñador cambió el contrato del sitio, pídele el paquete entero con su pcs.json.');
            $manifest = $installed;
        } else {
            $raw = is_file($packageFile) ? file_get_contents($packageFile) : false;
            $manifest = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($manifest)) {
                $this->error('pcs.json', 0, 'Falta el manifiesto pcs.json o está dañado.', 'Abre CHECK.html y pulsa «Actualizar el paquete»: lo vuelve a escribir.');
                return;
            }
        }
        $version = $manifest['formatVersion'] ?? null;
        if (!is_int($version) || $version > MarkRules::formatVersion()) {
            $this->error('pcs.json', 0, 'El sitio usa una versión del formato (' . json_encode($version) . ') que este proyecto no conoce (' . MarkRules::formatVersion() . ').', 'Actualiza el framework del proyecto, o exporta de nuevo el sitio desde él.');
        }
        $served = $manifest['served'] ?? null;
        //Solo las de la raíz: una anidada bajo un prefijo servido es un error de la página (checkPageNames()).
        $servedProblems = PublicSite::servedPrefixProblems($served, PublicSite::namesIn("{$folder}/" . DesignerKit::SITE_DIRECTORY));
        foreach ($servedProblems as $problem) {
            $this->error('pcs.json', 0, ucfirst($problem) . '.', 'Corrige «served» en el pcs.json: lo escribe el equipo del proyecto, no el diseñador.');
        }
        $this->served = $servedProblems === [] ? PublicSite::servedPrefixes($served) : [];
        if ($installed !== null && !$this->manifestFromInstalled) {
            $changed = self::contractDifferences($manifest, $installed);
            if ($changed !== []) {
                $this->error('pcs.json', 0, "El pcs.json del paquete no es el del sitio instalado «{$this->site}»: cambia " . implode(', ', $changed) . '. Es un cambio de contrato.', 'No se ha tocado nada. Si el paquete es de otro sitio, impórtalo con su site=; si no, exporta de nuevo el sitio y que el diseñador trabaje sobre ese paquete, o que devuelva solo site/.');
            }
            return;
        }
        if (is_string($manifest['name'] ?? null) && $manifest['name'] !== '' && $manifest['name'] !== $this->site) {
            $this->warning('pcs.json', 0, "El manifiesto dice que el sitio es «{$manifest['name']}» y se importa como «{$this->site}».", 'Si no es lo que quieres, repite la orden con site=' . $manifest['name'] . '.');
        }
    }

    /**
     * El pcs.json del sitio ya importado con este nombre, si es un archivo normal y legible; si no, null.
     *
     * @return array<mixed>|null
     */
    private function installedManifest(): ?array
    {
        $view = "{$this->viewRoot}/{$this->site}";
        $file = "{$view}/" . PublicSite::MANIFEST;
        if (is_link($view) || is_link($file) || !is_file($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($manifest) ? $manifest : null;
    }

    /**
     * En qué difiere el contrato del paquete del instalado: name, formatVersion (vale también el vigente: el de exportar tras
     * actualizar el framework) y protected y served, solo si el instalado los guarda (protected no lo escribe la
     * importación; served, sí: un paquete que lo añade vale, uno que lo pierde o lo cambia, no).
     *
     * @param array<mixed> $package
     * @param array<mixed> $installed
     * @return string[]
     */
    public static function contractDifferences(array $package, array $installed): array
    {
        $changed = [];
        if (($package['name'] ?? null) !== ($installed['name'] ?? null)) {
            $changed[] = 'name';
        }
        $version = $package['formatVersion'] ?? null;
        if ($version !== ($installed['formatVersion'] ?? null) && $version !== MarkRules::formatVersion()) {
            $changed[] = 'formatVersion';
        }
        if (array_key_exists('protected', $installed)) {
            $packageProtected = $package['protected'] ?? null;
            $installedProtected = $installed['protected'];
            if (is_array($packageProtected)) {
                ksort($packageProtected, \SORT_STRING);
            }
            if (is_array($installedProtected)) {
                ksort($installedProtected, \SORT_STRING);
            }
            if ($packageProtected !== $installedProtected) {
                $changed[] = 'protected';
            }
        }
        if (array_key_exists('served', $installed) && PublicSite::servedPrefixes($package['served'] ?? null) !== PublicSite::servedPrefixes($installed['served'])) {
            $changed[] = 'served';
        }
        return $changed;
    }

    /**
     * Las páginas del sitio instalado con este nombre que el paquete no trae: al importar desaparecerían del sitio, aunque
     * nadie las enlace (H792). Solo se mira un sitio importado (con su pcs.json) y una carpeta pages/ real.
     *
     * @param string[] $pages Las del paquete
     * @return void
     */
    private function checkLostPages(array $pages): void
    {
        $view = "{$this->viewRoot}/{$this->site}";
        $installedPages = "{$view}/" . PublicSite::PAGES_DIRECTORY;
        if (is_link($view) || !is_file("{$view}/" . PublicSite::MANIFEST) || is_link($installedPages)) {
            return;
        }
        $this->lostPages = array_values(array_diff(PublicSite::pageNames($installedPages, false), $pages));
        foreach ($this->lostPages as $name) {
            $file = DesignerKit::SITE_DIRECTORY . '/' . PublicSite::pagePath($name);
            $this->warning($file, 0, "Si se importa, se perdería {$file}: el sitio instalado «{$this->site}» tiene esa página (app/view/{$this->site}/" . PublicSite::PAGES_DIRECTORY . "/{$name}.html) y el paquete no la trae. Al importar, la página deja de existir y solo queda en un respaldo.", "Si sobra, importa con remove-pages=yes: sin ese argumento la importación se para y no toca nada. Si no sobra, que el diseñador la devuelva en site/, o cópiala de app/view/{$this->site}/" . PublicSite::PAGES_DIRECTORY . "/{$name}.html a {$file} del paquete.");
        }
    }

    /**
     * Una página no puede tomar la dirección de otra ruta: ni las reservadas ni una ya registrada, también si es variable
     * («/noticias/{slug}») y va antes que las páginas.
     *
     * @param string[] $pages
     * @return void
     */
    private function checkPageNames(array $pages): void
    {
        $taken = PublicSite::takenPaths();
        $langPrefix = get_config('prefix_lang');
        $langPrefix = is_string($langPrefix) ? $langPrefix : '';
        foreach ($pages as $page) {
            if (array_key_exists($page, PublicSite::FRAMEWORK_PAGES)) {
                continue;
            }
            $file = DesignerKit::SITE_DIRECTORY . '/' . PublicSite::pagePath($page);
            $isNested = str_contains($page, '/');
            $fix = $isNested ? 'Cambia el nombre de su carpeta (el primer tramo de la dirección) y sus enlaces.' : 'Renómbrala, por ejemplo «' . $page . '-info.html», y cambia sus enlaces.';
            $why = PublicSite::reservedTheme($page, $this->served);
            if ($why !== null) {
                $this->error($file, 0, "La página «{$page}» no puede empezar por «" . explode('/', $page)[0] . "»: ese primer tramo lo usa el sistema, {$why}.", $fix);
                continue;
            }
            $route = PublicSite::routeTaking("{$langPrefix}/{$page}", $taken);
            $segments = explode('/', $page, 2);
            if ($route !== null && PublicSite::routeTaking("{$langPrefix}/{$segments[0]}-info" . (isset($segments[1]) ? "/{$segments[1]}" : ''), $taken) === $route) {
                $fix = 'Otro nombre no lo arregla: esa ruta es un comodín que se queda con todas las páginas como esta. El equipo del proyecto tiene que registrarla en un grupo de rutas suyo, que va detrás de las páginas.';
            }
            if (in_array($page, PublicSite::RESERVED_PAGES, true) || $route !== null) {
                $this->error($file, 0, "La página «{$page}» usaría una dirección que ya es del sistema" . ($route !== null ? " (ruta {$route})" : '') . '.', $fix);
                continue;
            }
            $hidden = self::hiddenPageReason($page);
            //Una ficha no se sirve en la dirección de su nombre.
            if ($hidden !== null && Compiler::declaredRecords((string) file_get_contents($this->sourceOf(PublicSite::pagePath($page)))) === []) {
                $this->warning($file, 0, $hidden, $fix);
            }
        }
    }

    /**
     * Qué se ve en la dirección de una página de la raíz que se llama como un idioma del sitio o como una carpeta de la
     * aplicación, o null si se ve ella. En los demás idiomas su dirección lleva prefijo, y ahí sí se ve.
     *
     * @param string $page
     * @return string|null
     */
    private static function hiddenPageReason(string $page): ?string
    {
        if (get_config('lang_by_url') === true && $page !== Config::get_default_lang() && in_array($page, Config::get_allowed_langs(), true)) {
            return "La página «{$page}» no se verá en el idioma principal: /{$page} es la dirección de la portada en ese idioma del sitio, y sus enlaces llevan ahí.";
        }
        if (in_array($page, PublicSite::SERVED_RESERVED, true)) {
            return "La página «{$page}» no se verá en /{$page}: en el servidor es una carpeta de la aplicación, que mientras exista responde «prohibido» (403).";
        }
        return null;
    }

    /**
     * Lo que está mal en el nombre o en el sitio de un .html de site/pages/, o null; lo mismo que nestedPageProblem() de
     * check.js.
     *
     * @param string $page Relativa a pages/, sin la extensión
     * @return array{message:string,fix:string}|null
     */
    private static function nestedPageProblem(string $page): ?array
    {
        $segments = explode('/', $page);
        $theme = implode('/', array_slice($segments, 0, -1));
        return match (true) {
            count($segments) === 1 => ['message' => 'Las páginas de un solo nivel van en la raíz de site/.', 'fix' => "Muévela a site/{$page}.html."],
            strtolower($segments[count($segments) - 1]) === 'index' => ['message' => 'La portada de un tema no va dentro de su carpeta.', 'fix' => 'Es la página site/' . PublicSite::pagePath($theme) . '.'],
            count($segments) > self::PAGE_LEVELS => ['message' => 'Esta página está en demasiadas carpetas, una dentro de otra.', 'fix' => 'Como mucho, ' . self::PAGE_LEVELS . ' niveles contando la página: site/pages/a/b/c/pagina.html.'],
            !MarkRules::matchesPattern('page', $page) => ['message' => 'El nombre de la página o de una de sus carpetas no vale.', 'fix' => 'Usa solo minúsculas, números y guiones (por ejemplo «servicios/sobre-nosotros.html») y cambia sus enlaces.'],
            strlen($page) > PublicSite::NESTED_NAME_LENGTH => ['message' => 'El nombre de esta página, con sus carpetas, es demasiado largo.', 'fix' => 'Como mucho, ' . PublicSite::NESTED_NAME_LENGTH . ' caracteres entre todos los tramos.'],
            default => null,
        };
    }

    /**
     * Qué hacer ante un problema del compilador, en llano.
     *
     * @param string $message
     * @return string
     */
    private static function fixFor(string $message): string
    {
        return match (true) {
            str_contains($message, 'su propio <base>') => 'Quita tu <base>; el sitio pone el suyo.',
            str_contains($message, 'pide un recurso que no existe') => 'Ese recurso no está registrado en el proyecto: lo registra el equipo del proyecto en el routes() de uno de sus módulos (ResourceRegistry). Pídeselo o corrige el nombre.',
            str_contains($message, 'pide una acción que no existe') => 'Esa acción no está registrada en el proyecto: la registra el equipo del proyecto en el routes() de uno de sus módulos (FormActionRegistry). Pídesela o corrige el nombre.',
            str_contains($message, 'código de servidor') => 'Quítalo: el sitio no puede llevar código de servidor; lo dinámico va con marcas <pcs-…>.',
            str_contains($message, 'no es una marca conocida') => 'Revisa cómo se escribe la marca; las que existen están en GUIDE.html.',
            str_contains($message, 'no es una lista (data-pcs-list)') => 'Pon el id del contenedor de la lista en data-pcs-more o data-pcs-search, y ese id en el contenedor.',
            str_contains($message, 'necesita una <template> hija directa') => 'Pon dentro del contenedor, como hija directa, <template> con el HTML de UN elemento de la lista.',
            str_contains($message, 'le falta el atributo'), str_contains($message, 'no admite el atributo'), str_contains($message, 'vale «') => 'Corrige el atributo como indica GUIDE.html.',
            str_contains($message, 'no es un campo') => 'Usa solo los campos que trae data/ para ese recurso.',
            str_contains($message, 'página que no existe'), str_contains($message, 'que no existe') => 'Crea el archivo que falta, corrige el nombre o, si lo que sobra es el enlace o la marca que lo pide, quítalo.',
            default => 'Corrígelo y vuelve a abrir CHECK.html antes de importar.',
        };
    }

    /**
     * Los archivos y los enlaces de una carpeta, sin lo oculto y sin seguir ningún enlace.
     *
     * @param string $directory
     * @return array<string,bool> Ruta relativa => si es un enlace simbólico
     */
    public static function filesWithLinks(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $relative = substr($item->getPathname(), strlen($directory));
            $relative = ltrim(\DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $relative) : $relative, '/');
            if (preg_match(DesignerKit::HIDDEN_PATTERN, $relative) === 1) {
                continue;
            }
            if ($item->isLink() || $item->isFile()) {
                $files[$relative] = $item->isLink();
            }
        }
        ksort($files, \SORT_STRING);
        return $files;
    }

    /**
     * @param string $file
     * @param int $line
     * @param string $message
     * @param string $fix
     * @return void
     */
    private function error(string $file, int $line, string $message, string $fix): void
    {
        $this->problems[] = ['level' => 'error', 'file' => MarkRules::printable($file), 'line' => $line, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
    }

    /**
     * @param string $file
     * @param int $line
     * @param string $message
     * @param string $fix
     * @return void
     */
    private function warning(string $file, int $line, string $message, string $fix): void
    {
        $this->problems[] = ['level' => 'aviso', 'file' => MarkRules::printable($file), 'line' => $line, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
    }

    /**
     * @param string $directory
     * @return void
     * @throws \RuntimeException
     */
    public static function ensurePrivateDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new \RuntimeException("{$directory} es un enlace simbólico: los respaldos van en una carpeta real");
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException("no se pudo crear {$directory}");
        }
        //mkdir respeta la umask: el modo se fija aparte, y si no queda 0700 no se respalda ahí.
        if ((fileperms($directory) & 0777) !== 0700 && !chmod($directory, 0700)) {
            throw new \RuntimeException("no se pudo dejar {$directory} con modo 0700");
        }
    }

    /**
     * @param string $directory
     * @return void
     * @throws \RuntimeException
     */
    public static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException("no se pudo crear {$directory}");
        }
    }

    /**
     * Copia y comprueba que llegó entero.
     *
     * @param string $from
     * @param string $to
     * @return void
     * @throws \RuntimeException
     */
    public static function copyFile(string $from, string $to): void
    {
        self::ensureDirectory(dirname($to));
        if (!copy($from, $to) || hash_file('sha256', $from) !== hash_file('sha256', $to)) {
            throw new \RuntimeException("no se pudo copiar {$from}");
        }
    }

    /**
     * @param string $file
     * @param string $content
     * @return void
     * @throws \RuntimeException
     */
    public static function write(string $file, string $content): void
    {
        self::ensureDirectory(dirname($file));
        if (file_put_contents($file, $content, \LOCK_EX) !== strlen($content)) {
            throw new \RuntimeException("no se pudo escribir {$file}");
        }
    }

    /**
     * @param string $from
     * @param string $to
     * @return void
     * @throws \RuntimeException
     */
    private static function move(string $from, string $to): void
    {
        if (!rename($from, $to)) {
            throw new \RuntimeException("no se pudo mover {$from} a {$to}");
        }
    }

    /**
     * Borra una carpeta entera; sin seguir enlaces mientras nadie los cambie a mitad: abre cada carpeta por su ruta.
     *
     * @param string $directory
     * @return int Las entradas que no se pudieron borrar
     */
    public static function removeTree(string $directory): int
    {
        if (!is_dir($directory) || is_link($directory)) {
            return 0;
        }
        $left = 0;
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo) {
                $left += ($item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname())) ? 0 : 1;
            }
        }
        return $left + (rmdir($directory) ? 0 : 1);
    }
}
