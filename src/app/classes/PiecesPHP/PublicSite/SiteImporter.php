<?php

/**
 * SiteImporter.php
 */

namespace PiecesPHP\PublicSite;

/**
 * SiteImporter - `bin/cli public-site-import`: comprueba site/ del paquete del diseñador con las reglas de rules.json
 * (las de CHECK.html), el contrato de los recursos y lo que existe, y la coloca en app/view/<sitio>/ y statics/<sitio>/.
 * DESIGN.md, si está en la raíz del paquete, va byte a byte a app/view/<sitio>/DESIGN.md. Lo demás del paquete
 * (CHECK.html, GUIDE.html, PROJECT.md, AGENTS.md, CLAUDE.md, .agents/, .claude/, .cursor/, site/.pcs/) se ignora, y
 * site/data/ no se guarda: ni site/.pcs/ ni site/data/ hacen falta.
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

    /** Nombres de sitio que no se pueden usar: chocan con carpetas propias del motor. */
    const RESERVED_SITES = ['backups'];

    /** Los respaldos que quedan de cada sitio tras una importación buena: los más recientes (H550). */
    const BACKUPS_KEPT = 3;

    /** Un respaldo se renombra así antes de borrarlo: a medio borrar ya no casa con el patrón ni cuenta entre los que quedan. */
    const BACKUP_DELETING_PREFIX = '.pcs-borrando-';

    /** Dónde van los respaldos, relativo a src/: fuera de writable-dirs.txt (ADR 0094). */
    const BACKUP_DIRECTORY = 'app/backups/public-site';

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
     * @param string $folder La carpeta del diseñador
     * @param string $site
     * @param string|null $viewRoot null, app/view
     * @param string|null $staticsRoot null, statics
     * @param string|null $backupRoot null, BACKUP_DIRECTORY
     * @param string|null $legacyBackupRoot null, app/cache/public-site/backups (la de antes: solo se avisa)
     */
    public function __construct(
        private readonly string $folder,
        private readonly string $site,
        ?string $viewRoot = null,
        ?string $staticsRoot = null,
        ?string $backupRoot = null,
        ?string $legacyBackupRoot = null,
    ) {
        $this->viewRoot = rtrim($viewRoot ?? basepath('app/view'), '/');
        $this->staticsRoot = rtrim($staticsRoot ?? basepath('statics'), '/');
        $this->backupRoot = rtrim($backupRoot ?? basepath(self::BACKUP_DIRECTORY), '/');
        $this->legacyBackupRoot = rtrim($legacyBackupRoot ?? PublicSite::cacheDirectory() . '/backups', '/');
    }

    /**
     * Comprueba sin tocar nada. Solo mira site/ del paquete (y pcs.json); lo demás es del kit o del agente del diseñador.
     *
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}> Con level «error» o «aviso»
     */
    public function check(): array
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
        if (!is_dir($siteRoot)) {
            $this->error($folder, 0, 'No encuentro la carpeta site/ del paquete.', 'Indica con folder= la carpeta que contiene site/: la del paquete, o donde dejaste lo que devolvió el diseñador.');
            return $this->problems;
        }
        $this->checkDestination();
        $this->checkManifest($folder);
        if (is_link("{$folder}/" . SiteExporter::DESIGN_FILE)) {
            $this->error(SiteExporter::DESIGN_FILE, 0, 'Es un enlace simbólico.', 'Cópialo como archivo normal.');
        }

        foreach ($this->filesWithLinks($siteRoot) as $relative => $isLink) {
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
            } elseif ($top === PublicSite::PARTS_DIRECTORY && $relative !== DesignerKit::PARTS_SCRIPT && (substr_count($relative, '/') > 1 || !str_ends_with($relative, '.html') || !PublicSite::isValidName(substr(basename($relative), 0, -5)))) {
                $this->error($path, 0, 'En site/parts/ solo van archivos .html sueltos con nombre de minúsculas, números y guiones.', 'Renómbralo (por ejemplo «menu-principal.html») o muévelo a site/assets/.');
            } elseif (!in_array($top, [PublicSite::PARTS_DIRECTORY, PublicSite::ASSETS_DIRECTORY, 'data'], true)) {
                $this->warning($path, 0, 'No es parte del formato y no se importa.', 'Si es tuyo, muévelo a site/assets/.');
            }
        }

        $pages = PublicSite::namesIn($siteRoot);
        $parts = PublicSite::namesIn("{$siteRoot}/parts");
        if ($pages === []) {
            $this->error('site/', 0, 'No hay ninguna página.', 'Las páginas van sueltas en site/, con extensión .html; la portada es site/index.html.');
        } elseif (!in_array('index', $pages, true)) {
            $this->warning('site/index.html', 0, 'No hay portada (site/index.html): la portada del proyecto seguirá siendo la del framework.', 'Si el sitio tiene portada, llámala index.html.');
        }
        $this->checkPageNames($pages);
        $this->checkLostPages($pages);
        $declared = [];
        foreach ($pages as $name) {
            $declared[$name] = Compiler::declaredRecords((string) file_get_contents("{$siteRoot}/{$name}.html"));
        }
        $this->checkRecordPages($declared);
        $this->checkListsWithoutRecord($siteRoot, $pages, $parts, self::recordMap($declared));
        $compiler = new Compiler($this->site, $pages, $parts, self::recordMap($declared), $this->served);
        $includes = ['' => [], 'parts/' => []];
        foreach (['' => $pages, 'parts/' => $parts] as $directory => $names) {
            foreach ($names as $name) {
                $file = "{$directory}{$name}.html";
                $result = $compiler->compile((string) file_get_contents("{$siteRoot}/{$file}"), $directory === '' ? Compiler::KIND_PAGE : Compiler::KIND_PART, $name);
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
            $texts[$relative] = preg_match(self::TEXT_FILES_PATTERN, $relative) === 1 ? (string) file_get_contents("{$siteRoot}/{$relative}") : null;
        }
        foreach (SiteContract::problems($texts) as $problem) {
            if ($problem['level'] === 'aviso') {
                $this->warning($problem['file'], $problem['line'], $problem['message'], $problem['fix']);
            } else {
                $this->error($problem['file'], $problem['line'], $problem['message'], $problem['fix']);
            }
        }
        //Los archivos del proyecto (requireFile con origen): idénticos a los suyos, o no se importa.
        foreach (SiteContract::projectFileProblems($siteRoot) as $problem) {
            $this->error($problem['file'], $problem['line'], $problem['message'], $problem['fix']);
        }
        //Lo demás que mira CHECK.html (SiteLint): lo que no es de un sitio, el peso de las imágenes, las referencias, lo que
        //finge, las URL ajenas y los bloques repetidos. Lo oculto (.DS_Store, Thumbs.db, __MACOSX/) no cuenta.
        $lint = [];
        foreach (PublicSite::filesIn($siteRoot) as $relative) {
            $lint[$relative] = ['text' => $texts[$relative] ?? null, 'size' => (int) filesize("{$siteRoot}/{$relative}")];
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
                $this->error("site/{$page}.html", 0, "La página acabaría pintando {$total} partes (más de " . SiteRenderer::MAX_PART_RENDERS . ').', 'Reduce las partes que se incluyen unas dentro de otras.');
            }
        }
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
        $problems = $this->check();
        if (array_filter($problems, fn (array $p): bool => $p['level'] === 'error') !== []) {
            return ['ok' => false, 'problems' => $problems, 'backup' => null, 'pruned' => []];
        }
        $lostPages = $this->lostPages;
        if ($lostPages !== []) {
            $lostFiles = implode(', ', array_map(fn (string $name): string => DesignerKit::SITE_DIRECTORY . "/{$name}.html", $lostPages));
            if (!$removePages) {
                $problems[] = ['level' => 'error', 'file' => '', 'line' => 0, 'message' => MarkRules::printable('La importación se ha parado: el paquete no trae ' . count($lostPages) . " página(s) del sitio instalado «{$this->site}», que se perderían: {$lostFiles}."), 'fix' => 'No se ha tocado nada. Si esas páginas sobran, repite la orden con remove-pages=yes; si no, que vuelvan al paquete en site/.'];
                return ['ok' => false, 'problems' => $problems, 'backup' => null, 'pruned' => []];
            }
            //Con remove-pages=yes, el aviso de «se perdería» lo sustituye, tras colocar, el de dónde quedó cada una.
            $problems = array_values(array_filter($problems, fn (array $p): bool => !($p['level'] === 'aviso' && str_starts_with($p['message'], 'Si se importa, se perdería '))));
        }
        $siteRoot = rtrim($this->folder, '/') . '/' . DesignerKit::SITE_DIRECTORY;
        $suffix = date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $viewTarget = "{$this->viewRoot}/{$this->site}";
        $staticsTarget = "{$this->staticsRoot}/{$this->site}";
        $viewStaging = "{$this->viewRoot}/.pcs-staging-{$this->site}-{$suffix}";
        $staticsStaging = "{$this->staticsRoot}/.pcs-staging-{$this->site}-{$suffix}";
        $backup = "{$this->backupRoot}/{$this->site}-{$suffix}";
        $done = [];
        $previousUmask = umask(0002);
        try {
            $hashes = [];
            foreach (PublicSite::namesIn($siteRoot) as $name) {
                self::copyFile("{$siteRoot}/{$name}.html", "{$viewStaging}/pages/{$name}.html");
                $hashes["{$name}.html"] = (string) hash_file('sha256', "{$siteRoot}/{$name}.html");
            }
            foreach (PublicSite::namesIn("{$siteRoot}/parts") as $name) {
                self::copyFile("{$siteRoot}/parts/{$name}.html", "{$viewStaging}/parts/{$name}.html");
                $hashes["parts/{$name}.html"] = (string) hash_file('sha256', "{$siteRoot}/parts/{$name}.html");
            }
            self::ensureDirectory("{$viewStaging}/parts");
            foreach (PublicSite::filesIn("{$siteRoot}/assets") as $relative) {
                if (preg_match(DesignerKit::HIDDEN_PATTERN, $relative) === 1) {
                    continue;
                }
                self::copyFile("{$siteRoot}/assets/{$relative}", "{$staticsStaging}/{$relative}");
                $hashes["assets/{$relative}"] = (string) hash_file('sha256', "{$siteRoot}/assets/{$relative}");
            }
            self::ensureDirectory($staticsStaging);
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
            $generated = self::generated("{$viewStaging}/parts", "{$viewStaging}/pages");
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
            if (is_dir($viewTarget)) {
                self::move($viewTarget, "{$backup}/view");
                $done[] = ["{$backup}/view", $viewTarget];
            }
            if (is_dir($staticsTarget)) {
                self::move($staticsTarget, "{$backup}/statics");
                $done[] = ["{$backup}/statics", $staticsTarget];
            }
            self::move($viewStaging, $viewTarget);
            $done[] = [$viewTarget, null];
            self::move($staticsStaging, $staticsTarget);
            $done[] = [$staticsTarget, null];
        } catch (\Throwable $e) {
            //Se deshace en orden inverso: lo nuevo sale y lo anterior vuelve a su sitio.
            foreach (array_reverse($done) as [$from, $to]) {
                if ($to === null) {
                    self::removeTree($from);
                } else {
                    @rename($from, $to); //RETORNO-IGNORADO: si no vuelve, el respaldo sigue en $backup y el reporte lo dice
                }
            }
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
        (new SiteRenderer($this->site))->clearCache();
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
            $problems[] = ['level' => 'aviso', 'file' => MarkRules::printable(DesignerKit::SITE_DIRECTORY . "/{$name}.html"), 'line' => 0, 'message' => MarkRules::printable("Se quitó la página site/{$name}.html del sitio (remove-pages=yes): el paquete no la traía. Está en el respaldo, {$backup}/view/" . PublicSite::PAGES_DIRECTORY . "/{$name}.html."), 'fix' => 'Si la querías, cópiala del respaldo a site/ del paquete y vuelve a importar.'];
        }
        $pruning = $this->pruneBackups($hasBackup ? $backup : null);
        foreach ($pruning['notes'] as [$message, $fix]) {
            $problems[] = ['level' => 'aviso', 'file' => '', 'line' => 0, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
        }
        return ['ok' => true, 'problems' => $problems, 'backup' => $hasBackup ? $backup : null, 'pruned' => $pruning['pruned']];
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
     * @return array<string,string> Ruta relativa a site/ => contenido
     */
    public static function generated(string $partsDirectory, string $pagesDirectory): array
    {
        $parts = [];
        foreach (PublicSite::namesIn($partsDirectory) as $name) {
            $parts[$name] = (string) file_get_contents("{$partsDirectory}/{$name}.html");
        }
        return [DesignerKit::PARTS_SCRIPT => DesignerKit::partsScript($parts, PublicSite::namesIn($pagesDirectory), self::recordPages($pagesDirectory))] + DesignerKit::dataScripts();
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
     * @param string $pagesDirectory
     * @return array<string,string[]> Recurso => las páginas, ordenadas; con las claves ordenadas
     */
    public static function listPages(string $pagesDirectory): array
    {
        $lists = [];
        foreach (PublicSite::namesIn($pagesDirectory) as $name) {
            foreach (Compiler::declaredLists((string) file_get_contents("{$pagesDirectory}/{$name}.html")) as $resource) {
                $lists[$resource][] = $name;
            }
        }
        ksort($lists, \SORT_STRING);
        return $lists;
    }

    /**
     * Recurso => su ficha, desde lo que declara cada página: la primera meta de cada una; con dos fichas del mismo recurso,
     * la primera por nombre (la importación ya lo da por error). La portada, contacto y una meta sin recurso no son fichas.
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
            if ($resources !== [] && $resources[0] !== '' && !array_key_exists($page, PublicSite::FRAMEWORK_PAGES)) {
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
            if ($resources !== [] && $resources[0] !== '') {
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
     * @param string $siteRoot
     * @param string[] $pages
     * @param string[] $parts
     * @param array<string,string> $records Recurso => su ficha (recordMap)
     * @return void
     */
    private function checkListsWithoutRecord(string $siteRoot, array $pages, array $parts, array $records): void
    {
        foreach (['' => $pages, PublicSite::PARTS_DIRECTORY . '/' => $parts] as $directory => $names) {
            foreach ($names as $name) {
                $file = "{$directory}{$name}.html";
                $html = (string) file_get_contents("{$siteRoot}/{$file}");
                if (!str_contains($html, 'pcs-list')) {
                    continue;
                }
                $document = \Dom\HTMLDocument::createFromString(Compiler::voidMarks($html) ?? $html, \LIBXML_NOERROR);
                foreach ($document->querySelectorAll('pcs-list[resource], [' . MarkRules::LIST_ATTRIBUTE . ']') as $list) {
                    /** @var \Dom\Element $list */
                    $isMark = $list->localName === 'pcs-list';
                    $resource = trim((string) $list->getAttribute($isMark ? 'resource' : MarkRules::LIST_ATTRIBUTE));
                    //Un recurso que no existe ya es error en su página.
                    if ($resource === '' || array_key_exists($resource, $records) || ResourceRegistry::get($resource) === null || preg_match('/\{\{\s*+[@!]?url\s*+\}\}/', $list->innerHTML) !== 1) {
                        continue;
                    }
                    $mark = $isMark ? "<pcs-list resource=\"{$resource}\">" : MarkRules::LIST_ATTRIBUTE . "=\"{$resource}\"";
                    $this->warning(DesignerKit::SITE_DIRECTORY . "/{$file}", $list->getLineNo() + 1, "La lista {$mark} enlaza cada elemento con {{url}}, pero el paquete no trae la ficha de «{$resource}»: el enlace abrirá la página de fábrica del módulo, no una del diseño.", "Si el diseño tiene la página del detalle, ponle <meta name=\"pcs-record\" content=\"{$resource}\"> y márcala con data-pcs-record; si no, quita el enlace o déjalo así a propósito.");
                }
            }
        }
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
        $this->lostPages = array_values(array_diff(PublicSite::namesIn($installedPages), $pages));
        foreach ($this->lostPages as $name) {
            $file = DesignerKit::SITE_DIRECTORY . "/{$name}.html";
            $this->warning($file, 0, "Si se importa, se perdería {$file}: el sitio instalado «{$this->site}» tiene esa página (app/view/{$this->site}/" . PublicSite::PAGES_DIRECTORY . "/{$name}.html) y el paquete no la trae. Al importar, la página deja de existir y solo queda en un respaldo.", "Si sobra, importa con remove-pages=yes: sin ese argumento la importación se para y no toca nada. Si no sobra, que el diseñador la devuelva en site/, o cópiala de app/view/{$this->site}/" . PublicSite::PAGES_DIRECTORY . "/{$name}.html a site/{$name}.html del paquete.");
        }
    }

    /**
     * Una página no puede tomar la dirección de otra ruta: ni las reservadas ni una ya registrada.
     *
     * @param string[] $pages
     * @return void
     */
    private function checkPageNames(array $pages): void
    {
        //Por la URL, no por el patrón: el patrón guardado no lleva el prefijo de su grupo («/about[/]» es admin/about/).
        $routes = function_exists('get_routes') ? get_routes() : [];
        $base = rtrim(baseurl(), '/') . '/';
        $taken = [];
        foreach (is_array($routes) ? array_keys($routes) : [] as $name) {
            if (!is_string($name) || str_starts_with($name, 'public-site-')) {
                continue;
            }
            try {
                $url = (string) get_route($name, [], true);
            } catch (\Throwable) {
                continue;
            }
            $path = str_starts_with($url, $base) ? trim(substr($url, strlen($base)), '/') : '';
            if ($path !== '' && !str_contains($path, '/')) {
                $taken[$path] = $name;
            }
        }
        foreach ($pages as $page) {
            if (array_key_exists($page, PublicSite::FRAMEWORK_PAGES)) {
                continue;
            }
            if (in_array($page, PublicSite::RESERVED_PAGES, true) || isset($taken[$page])) {
                $this->error(DesignerKit::SITE_DIRECTORY . "/{$page}.html", 0, "La página «{$page}» usaría una dirección que ya es del sistema" . (isset($taken[$page]) ? " (ruta {$taken[$page]})" : '') . '.', 'Renómbrala, por ejemplo «' . $page . '-info.html», y cambia sus enlaces.');
            }
        }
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
            str_contains($message, 'página que no existe'), str_contains($message, 'que no existe') => 'Crea el archivo que falta o corrige el nombre.',
            default => 'Corrígelo y vuelve a abrir CHECK.html antes de importar.',
        };
    }

    /**
     * @param string $directory
     * @return array<string,bool> Ruta relativa => si es un enlace simbólico
     */
    private function filesWithLinks(string $directory): array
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
