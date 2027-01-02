<?php

/**
 * SiteExporter.php
 */

namespace PiecesPHP\PublicSite;

use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;

/**
 * SiteExporter - `bin/cli public-site-export`: arma desde el proyecto el paquete del diseñador. site/ es el sitio tal
 * cual (las páginas en su raíz, index.html la portada; pages/<tema>/, las anidadas; parts/, assets/, data/ y el lector oculto .pcs/); en la raíz,
 * CHECK.html, GUIDE.html, pcs.json, DESIGN.md si el sitio lo trae, PROJECT.md (las reglas del proyecto) y el andamiaje
 * de su agente (AGENTS.md, CLAUDE.md, .agents/, .claude/, .cursor/, y tools/, las dos órdenes de Node que miden el sitio).
 *
 * El origen (ADR 0086/0087): una carpeta con site/ y pcs.json (from=), un sitio importado, o, si el sitio no está
 * importado, el ejemplo del kit. El destino: fuera del proyecto, el paquete entero; dentro de files/design/, solo el
 * sitio (site/, pcs.json y DESIGN.md), que es lo que el proyecto versiona; sin destino y con zip, solo el .zip del paquete,
 * en files/design/paquetes/, montado en un temporal de fuera.
 *
 * Qué sale del kit y adónde: PACKAGE_FILES, más kit/package-map.json si existe ({"files": {destino: origen | null}}).
 * El andamiaje solo puede caer en ALLOWED_AGENT_PATTERNS, y el paquete pasa por la comprobación de rastro
 * (TraceScanner) con esos archivos como única excepción: si queda otro rastro, falla y no deja nada.
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SiteExporter
{

    /** Las reglas de Cursor y el alwaysApply que debe llevar cada una. */
    const CURSOR_RULES = ['designer' => true, 'adapt-design' => false];

    /** Destino en el paquete => origen en el kit. Todos obligatorios. */
    const PACKAGE_FILES = [
        'CHECK.html' => 'CHECK.html',
        'GUIDE.html' => 'GUIDE.html',
        'AGENTS.md' => 'AGENTS.md',
        'CLAUDE.md' => 'CLAUDE.md',
        '.agents/skills/designer/SKILL.md' => 'skills/designer/SKILL.md',
        '.agents/skills/adapt-design/SKILL.md' => 'skills/adapt-design/SKILL.md',
        '.claude/skills/designer/SKILL.md' => 'skills/designer/SKILL.md',
        '.claude/skills/adapt-design/SKILL.md' => 'skills/adapt-design/SKILL.md',
        '.claude/agents/design-explorer.md' => 'subagents/design-explorer.md',
        '.claude/agents/design-adapter.md' => 'subagents/design-adapter.md',
        '.claude/agents/design-reviewer.md' => 'subagents/design-reviewer.md',
        '.cursor/rules/designer.mdc' => 'cursor-rules/designer.mdc',
        '.cursor/rules/adapt-design.mdc' => 'cursor-rules/adapt-design.mdc',
        'tools/site-census.mjs' => 'tools/site-census.mjs',
        'tools/site-compare.mjs' => 'tools/site-compare.mjs',
    ];

    /** El mapa que puede dejar el kit para añadir o quitar archivos (hoy, los ajustes de su agente). */
    const PACKAGE_MAP = 'package-map.json';

    /** Dónde puede caer el andamiaje del agente del diseñador (fnmatch por segmentos). Lo demás fuera de site/, no. */
    const ALLOWED_AGENT_PATTERNS = [
        'AGENTS.md',
        'CLAUDE.md',
        '.agents/skills/designer/*',
        '.agents/skills/adapt-design/*',
        '.claude/skills/designer/*',
        '.claude/skills/adapt-design/*',
        '.claude/agents/design-explorer.md',
        '.claude/agents/design-adapter.md',
        '.claude/agents/design-reviewer.md',
        '.claude/settings.json',
        '.cursor/rules/designer.mdc',
        '.cursor/rules/adapt-design.mdc',
        'tools/site-census.mjs',
        'tools/site-compare.mjs',
    ];

    /** Lo del kit fuera del andamiaje y de site/. */
    const KIT_PAGES = ['CHECK.html', 'GUIDE.html'];

    /** Dónde busca el lector en el kit, en orden. */
    const READER_SOURCES = ['site/.pcs', '.pcs', 'pcs'];

    /** Las notas del diseño: viajan con el sitio en los dos sentidos, byte a byte, y el diseñador puede editarlas. */
    const DESIGN_FILE = 'DESIGN.md';

    /** Las reglas del proyecto para el diseñador: solo van al paquete, protegidas; la importación las ignora. */
    const PROJECT_FILE = 'PROJECT.md';

    /** La línea que PROJECT.md tiene que llevar (ADR 0087, precisión 7); se busca con PENDING_HEADING_PATTERN. */
    const PENDING_HEADING = '## Pendientes conocidos';

    /** PENDING_HEADING tal cual o numerada («## 5. Pendientes conocidos», «## 5 Pendientes conocidos»); nada más laxo (H551). */
    const PENDING_HEADING_PATTERN = '/^## (?:[0-9]+\.? )?Pendientes conocidos\r*$/m';

    /** Donde el proyecto guarda el diseño, relativa a la raíz: el único destino permitido dentro del proyecto. */
    const DESIGN_DIRECTORY = 'files/design';

    /** Donde queda el .zip para el diseñador si no se pide otro destino; git la ignora. */
    const PACKAGES_DIRECTORY = 'files/design/paquetes';

    /** Los archivos que se nombran en una parada o un aviso; del resto se dice cuántos son. */
    const LISTED_FILES = 30;

    /** El sitio de ejemplo del kit, origen de un sitio que aún no existe. */
    const EXAMPLE_DIRECTORY = 'example';

    /**
     * @var string
     */
    private $kitDirectory;

    /**
     * @var string
     */
    private $siteDirectory;

    /**
     * @var string
     */
    private $staticsDirectory;

    /**
     * @param string $site
     * @param string $destination La carpeta que se crea; no puede existir. Vacío y con $zip, solo el .zip en PACKAGES_DIRECTORY
     * @param bool $zip Además, <sitio>-<AAAA-MM-DD>.zip junto al destino
     * @param string|null $kitDirectory null, el kit del framework
     * @param string|null $siteDirectory null, app/view/<sitio>
     * @param string|null $staticsDirectory null, statics/<sitio>
     * @param string|null $from Una carpeta con site/ y pcs.json como origen (relativa a la raíz o absoluta)
     * @param string|null $projectFile null, <raíz>/files/design/PROJECT.md (relativa a la raíz o absoluta)
     * @param string|null $repositoryRoot null, la raíz del repositorio
     * @param bool $committed Parar si algo de lo que viaja no está en el último commit
     * @param bool $force Seguir, con aviso, si PROJECT.md es más viejo que la integración
     */
    public function __construct(
        private readonly string $site,
        private readonly string $destination,
        private readonly bool $zip = false,
        ?string $kitDirectory = null,
        ?string $siteDirectory = null,
        ?string $staticsDirectory = null,
        private readonly ?string $from = null,
        private readonly ?string $projectFile = null,
        private readonly ?string $repositoryRoot = null,
        private readonly bool $committed = false,
        private readonly bool $force = false,
    ) {
        $this->kitDirectory = rtrim($kitDirectory ?? DesignerKit::KIT_DIRECTORY, '/');
        $this->siteDirectory = rtrim($siteDirectory ?? PublicSite::viewDirectory($site), '/');
        $this->staticsDirectory = rtrim($staticsDirectory ?? PublicSite::staticsDirectory($site), '/');
    }

    /**
     * La ruta del .zip que se crea con zip=yes y un destino.
     *
     * @return string
     */
    public function zipPath(): string
    {
        return dirname(rtrim($this->destination, '/')) . "/{$this->site}-" . date('Y-m-d') . '.zip';
    }

    /**
     * Una ruta de las órdenes del sitio (from=, destination=, project-file=, folder=): absoluta, tal cual; relativa, desde la
     * raíz del repositorio (bin/cli corre desde src/). La única regla, para exportar y para importar.
     *
     * @param string $path
     * @param string $root
     * @return string
     */
    public static function fromRoot(string $path, string $root): string
    {
        return str_starts_with($path, '/') ? $path : rtrim($root, '/') . '/' . $path;
    }

    /**
     * Lo que el contrato del proyecto (SiteContract) pide al origen y el origen aún no cumple baja a aviso: el origen es el
     * punto de partida (el ejemplo del kit no conoce el proyecto) y la adaptación lo deja en cero errores. Un archivo del
     * proyecto distinto en el origen, también: el paquete lleva el del proyecto. La importación los sigue dando por error.
     *
     * @param array<int,array{level:string,file:string,line:int,message:string,fix:string}> $problems
     * @param string $siteRoot La carpeta site/ del origen
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    public static function contractAsWarnings(array $problems, string $siteRoot): array
    {
        $texts = [];
        foreach (PublicSite::filesIn($siteRoot) as $relative) {
            $texts[$relative] = preg_match(SiteImporter::TEXT_FILES_PATTERN, $relative) === 1 ? (string) file_get_contents("{$siteRoot}/{$relative}") : null;
        }
        $contract = array_map(fn (array $p): string => "{$p['file']}\0{$p['message']}", SiteContract::problems($texts));
        $prefix = DesignerKit::SITE_DIRECTORY . '/';
        foreach ($problems as $index => $problem) {
            if ($problem['level'] !== 'error') {
                continue;
            }
            if (str_starts_with($problem['file'], $prefix) && array_key_exists(substr($problem['file'], strlen($prefix)), SiteContract::projectFiles())) {
                $problems[$index]['level'] = 'aviso';
                $problems[$index]['message'] .= ' (Se reemplaza por el del proyecto en el paquete.)';
            } elseif (in_array("{$problem['file']}\0{$problem['message']}", $contract, true)) {
                $problems[$index]['level'] = 'aviso';
                $problems[$index]['message'] .= ' (Lo exige el proyecto: la adaptación tiene que cumplirlo.)';
            }
        }
        return $problems;
    }

    /**
     * El ejemplo del kit pide un recurso y una acción que este proyecto puede no tener (Publicaciones o Contacto apagados):
     * baja a aviso solo ese error. Los problemas no llevan tipo: se reconoce la frase del compilador y, además, se comprueba
     * en el registro que el nombre falta de verdad.
     *
     * @param array<int,array{level:string,file:string,line:int,message:string,fix:string}> $problems
     * @return array<int,array{level:string,file:string,line:int,message:string,fix:string}>
     */
    public static function unregisteredAsWarnings(array $problems): array
    {
        $pattern = '/^(?:La lista data-pcs-list|La ficha pcs-record|<pcs-list resource|<(pcs-form) action)="([^"]*)">? pide (?:un recurso|una acción) que no existe(?: \(|: )/u';
        foreach ($problems as $index => $problem) {
            if ($problem['level'] !== 'error' || preg_match($pattern, $problem['message'], $match) !== 1) {
                continue;
            }
            $isAction = $match[1] !== '';
            if ($isAction ? !FormActionRegistry::has($match[2]) : ResourceRegistry::get($match[2]) === null) {
                $problems[$index]['level'] = 'aviso';
                $problems[$index]['message'] .= $isAction ? ' (Este proyecto no tiene esa acción: al adaptar, se quita esa parte.)' : ' (Este proyecto no tiene ese recurso: al adaptar, se quita esa parte.)';
            }
        }
        return $problems;
    }

    /**
     * Lo que cambió después del último commit de PROJECT.md, y por eso puede haberlo dejado viejo: en un commit posterior o
     * todavía sin commitear. Un PROJECT.md sin commitear no es viejo: se está escribiendo. Un archivo que git ignora no tiene
     * historia y no cuenta. Sin repositorio, sin PROJECT.md o sin ningún commit suyo no hay nada que mirar.
     *
     * @param string $root La raíz del repositorio
     * @param string|null $projectFile null, files/design/PROJECT.md (relativa a la raíz o absoluta)
     * @return array{required:string[],declaring:string[]} Relativas a la raíz: lo que el proyecto entrega (requireFile() y
     *                                                     starterFile() con origen) y el código que declara el contrato
     * @throws \RuntimeException Si git deja de contestar a mitad
     */
    public static function staleProjectFile(string $root, ?string $projectFile = null): array
    {
        $none = ['required' => [], 'declaring' => []];
        $project = self::inRepository(self::fromRoot($projectFile ?? self::DESIGN_DIRECTORY . '/' . self::PROJECT_FILE, $root), $root);
        if ($project === null || !is_file(rtrim($root, '/') . "/{$project}") || !Repository::exists($root)) {
            return $none;
        }
        $commit = Repository::run($root, ['log', '-1', '--no-show-signature', '--format=%H', '--', $project]);
        if ($commit === null) {
            throw new \RuntimeException('git no contesta');
        }
        $commit = trim($commit);
        if ($commit === '' || self::changedSince($root, 'HEAD', [$project]) !== []) {
            return $none;
        }
        $relative = fn (array $files): array => array_values(array_unique(array_filter(array_map(fn (string $file): ?string => self::inRepository($file, $root), array_values($files)))));
        $required = $relative(array_merge(SiteContract::projectFiles(), SiteContract::starterFiles()));
        $declaring = array_values(array_diff($relative(SiteContract::declaringFiles()), $required));
        return ['required' => self::changedSince($root, $commit, $required), 'declaring' => self::changedSince($root, $commit, $declaring)];
    }

    /**
     * De esas rutas, las que toca un commit posterior a ese o tienen algo sin commitear (sin contar lo que git ignora).
     *
     * @param string $root
     * @param string $commit
     * @param string[] $paths Relativas a la raíz
     * @return string[] En orden
     * @throws \RuntimeException Si git falla: vacío diría que no cambió nada
     */
    private static function changedSince(string $root, string $commit, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        //-c: una mezcla cuenta si trae algo que no estaba en ninguna de sus ramas.
        $history = Repository::run($root, ['log', '-c', '--no-show-signature', '--format=', '--name-only', '--no-renames', '-z', "{$commit}..HEAD", '--', ...$paths]);
        $status = Repository::run($root, ['status', '--porcelain=v1', '-z', '--no-renames', '--untracked-files=all', '--', ...$paths]);
        if ($history === null || $status === null) {
            throw new \RuntimeException('git no contesta');
        }
        $files = array_merge(array_map(fn (string $name): string => ltrim($name, "\n"), explode("\0", $history)), array_map(fn (string $entry): string => substr($entry, 3), explode("\0", $status)));
        $files = array_values(array_unique(array_filter($files, fn (string $file): bool => $file !== '')));
        sort($files, \SORT_STRING);
        return $files;
    }

    /**
     * Una ruta absoluta, relativa a la raíz del repositorio y con sus enlaces resueltos; null si queda fuera. Vale también
     * para un archivo borrado, si su carpeta sigue ahí.
     *
     * @param string $path
     * @param string $root
     * @return string|null
     */
    private static function inRepository(string $path, string $root): ?string
    {
        $realRoot = realpath($root);
        $real = realpath($path);
        if ($real === false && realpath(dirname($path)) !== false) {
            $real = realpath(dirname($path)) . '/' . basename($path);
        }
        return $realRoot !== false && $real !== false && str_starts_with($real, $realRoot . '/') ? substr($real, strlen($realRoot) + 1) : null;
    }

    /**
     * De lo que viaja, lo que no está tal cual en el último commit: cambiado, borrado, nuevo, ignorado por git o de fuera del
     * repositorio. Lo que la exportación genera (site/.pcs/, site/data/ y parts.js) no viaja: no cuenta.
     *
     * @param string $repository
     * @param array<string,callable(string):bool> $folders Carpeta absoluta => si uno de sus archivos (relativo a ella) viaja
     * @param string[] $files Archivos sueltos, absolutos
     * @return string[]|null En orden; null si git no contesta
     */
    private static function uncommittedIn(string $repository, array $folders, array $files): ?array
    {
        $outside = [];
        $roots = [];
        $travels = [];
        $present = [];
        foreach ($folders as $folder => $accepts) {
            //Una carpeta borrada también se mira: lo que tenía el commit ya no viaja.
            $relative = self::inRepository($folder, $repository);
            if ($relative === null) {
                if (is_dir($folder)) {
                    $outside[] = $folder;
                }
                continue;
            }
            $roots[] = $relative;
            $travels[$relative] = $accepts;
            foreach (array_filter(PublicSite::filesIn($folder), $accepts) as $file) {
                $present["{$relative}/{$file}"] = true;
            }
        }
        foreach ($files as $file) {
            $relative = self::inRepository($file, $repository);
            if ($relative === null) {
                if (is_file($file)) {
                    $outside[] = $file;
                }
                continue;
            }
            $roots[] = $relative;
            if (is_file($file)) {
                $present[$relative] = true;
            }
        }
        $roots = array_values(array_unique($roots));
        $changed = Repository::uncommitted($repository, $roots);
        $tracked = $roots === [] ? '' : Repository::run($repository, ['ls-tree', '-r', '-z', '--full-tree', 'HEAD', '--', ...$roots]);
        if ($changed === null || $tracked === null) {
            return null;
        }
        //git no dice nada de lo que hay dentro de otro repositorio, y de una carpeta ignorada solo da su nombre: cada archivo
        //que viaja tiene que estar en el commit.
        /** @var array<string,bool> $committed Archivo del commit => si es un enlace simbólico, que no viaja */
        $committed = [];
        foreach (array_filter(explode("\0", $tracked)) as $entry) {
            [$mode, $name] = explode("\t", $entry, 2) + ['', ''];
            $committed[$name] = str_starts_with($mode, '120000 ');
        }
        $pending = array_keys(array_diff_key($present, $committed));
        foreach ($changed as $file) {
            $isLoose = in_array($file, $roots, true);
            //Ni viaja ahora ni viajaría desde el commit: un enlace nuevo, cambiado o borrado no cuenta.
            if (!$isLoose && !isset($present[$file]) && ($committed[$file] ?? true)) {
                continue;
            }
            foreach ($travels as $folder => $accepts) {
                $isLoose = $isLoose || (str_starts_with($file, "{$folder}/") && !str_ends_with($file, '/') && $accepts(substr($file, strlen($folder) + 1)));
            }
            if ($isLoose) {
                $pending[] = $file;
            }
        }
        $pending = array_values(array_unique(array_merge($outside, $pending)));
        sort($pending, \SORT_STRING);
        return $pending;
    }

    /**
     * Las páginas, las partes y los archivos de assets/ que no son iguales en la carpeta de origen y en el sitio importado.
     *
     * @param array{pages:string,parts:string,assets:string} $folder
     * @param array{pages:string,parts:string,assets:string} $installed
     * @return string[] Relativas al paquete («site/index.html»), en orden
     */
    private static function differences(array $folder, array $installed): array
    {
        $hashes = function (array $directories, bool $packaged): array {
            $files = [];
            foreach (PublicSite::pageFiles($directories['pages'], $packaged) as $page) {
                $files[PublicSite::pagePath($page['name'])] = hash_file('sha256', "{$directories['pages']}/{$page['file']}");
            }
            foreach (PublicSite::namesIn($directories['parts']) as $name) {
                $files[PublicSite::PARTS_DIRECTORY . "/{$name}.html"] = hash_file('sha256', "{$directories['parts']}/{$name}.html");
            }
            foreach (array_filter(PublicSite::filesIn($directories['assets']), self::isAsset(...)) as $relative) {
                $files[PublicSite::ASSETS_DIRECTORY . "/{$relative}"] = hash_file('sha256', "{$directories['assets']}/{$relative}");
            }
            return $files;
        };
        [$ours, $theirs] = [$hashes($folder, true), $hashes($installed, false)];
        //Una pieza de partida que la exportación puso en la carpeta y el sitio aún no tiene: nadie la cambió.
        foreach (SiteContract::starterFiles() as $path => $source) {
            if (isset($ours[$path]) && !isset($theirs[$path]) && $ours[$path] === hash_file('sha256', $source)) {
                unset($ours[$path]);
            }
        }
        $different = array_filter(array_keys($ours + $theirs), fn (string $file): bool => ($ours[$file] ?? null) !== ($theirs[$file] ?? null));
        sort($different, \SORT_STRING);
        return array_map(fn (string $file): string => DesignerKit::SITE_DIRECTORY . "/{$file}", $different);
    }

    /**
     * Si un archivo de la carpeta de las partes (relativo a ella) es una parte.
     *
     * @param string $relative
     * @return bool
     */
    private static function isPart(string $relative): bool
    {
        return str_ends_with($relative, '.html') && PublicSite::isValidName(substr($relative, 0, -5));
    }

    /**
     * Si un archivo de una carpeta de páginas (relativo a ella) es una página; en un paquete, las anidadas cuelgan de pages/.
     *
     * @param string $relative
     * @param bool $packaged
     * @return bool
     */
    private static function isPage(string $relative, bool $packaged): bool
    {
        $prefix = PublicSite::PAGES_DIRECTORY . '/';
        if ($packaged && str_contains($relative, '/')) {
            $relative = str_starts_with($relative, $prefix) ? substr($relative, strlen($prefix)) : '';
            if (!str_contains($relative, '/')) {
                return false;
            }
        }
        return str_ends_with($relative, '.html') && PublicSite::isValidPageName(substr($relative, 0, -5));
    }

    /**
     * Si un archivo de assets/ (relativo a ella) viaja: lo oculto, no.
     *
     * @param string $relative
     * @return bool
     */
    private static function isAsset(string $relative): bool
    {
        return preg_match(DesignerKit::HIDDEN_PATTERN, $relative) !== 1;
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
     * Qué se copia del kit: PACKAGE_FILES con lo que añada o quite kit/package-map.json.
     *
     * @return array<string,string> Destino en el paquete => origen en el kit
     * @throws \RuntimeException Si el mapa del kit no tiene la forma esperada
     */
    public function packageFiles(): array
    {
        $files = self::PACKAGE_FILES;
        $mapFile = "{$this->kitDirectory}/" . self::PACKAGE_MAP;
        if (is_file($mapFile)) {
            $map = json_decode((string) file_get_contents($mapFile), true);
            if (!is_array($map) || !is_array($map['files'] ?? null)) {
                throw new \RuntimeException(self::PACKAGE_MAP . ' del kit no tiene la forma {"files": {destino: origen}}');
            }
            foreach ($map['files'] as $destination => $source) {
                if ($source === null) {
                    unset($files[$destination]);
                } elseif (is_string($destination) && is_string($source)) {
                    $files[$destination] = $source;
                }
            }
        }
        ksort($files, \SORT_STRING);
        return $files;
    }

    /**
     * Lo que no vale en el mapa: rutas vacías, absolutas, con «\\» o «..», destinos en site/ o pcs.json, y orígenes
     * que no existen o que, resueltos, quedan fuera del kit.
     *
     * @param array<string,string> $packageFiles
     * @return string[]
     */
    public function packageFileProblems(array $packageFiles): array
    {
        $isRelative = fn (string $path): bool => $path !== '' && !str_starts_with($path, '/') && !str_contains($path, '\\') && !str_contains($path, "\0") && preg_match('/^[a-zA-Z]:/', $path) !== 1 && !in_array('..', explode('/', $path), true) && !in_array('.', explode('/', $path), true);
        $kit = realpath($this->kitDirectory);
        $problems = [];
        foreach ($packageFiles as $to => $from) {
            if (!$isRelative($to) || str_starts_with($to, DesignerKit::SITE_DIRECTORY . '/') || $to === PublicSite::MANIFEST) {
                $problems[] = "destino «{$to}»";
            }
            $real = $isRelative($from) ? realpath("{$this->kitDirectory}/{$from}") : false;
            if ($kit === false || $real === false || !str_starts_with($real, $kit . '/')) {
                $problems[] = "origen «{$from}»";
            }
        }
        return $problems;
    }

    /**
     * Si un destino del paquete es del andamiaje del agente del diseñador (no es site/ ni una página del kit).
     *
     * @param string $path
     * @return bool
     */
    public static function isAgentFile(string $path): bool
    {
        return !str_starts_with($path, DesignerKit::SITE_DIRECTORY . '/') && !in_array($path, self::KIT_PAGES, true) && $path !== PublicSite::MANIFEST;
    }

    /**
     * @param string $path
     * @return bool
     */
    public static function isAllowedAgentFile(string $path): bool
    {
        foreach (self::ALLOWED_AGENT_PATTERNS as $pattern) {
            if (fnmatch($pattern, $path, \FNM_PATHNAME | \FNM_PERIOD)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{ok:bool,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,files:int,zip:string|null,trace:string,origin:string,destination?:string} Sin `destination` si solo se deja el .zip
     */
    public function export(): array
    {
        $problems = [];
        $repository = rtrim($this->repositoryRoot ?? dirname(rtrim(basepath(), '/')), '/');
        $resolve = fn (string $path): string => self::fromRoot($path, $repository);
        if (!PublicSite::isValidName($this->site)) {
            return self::failed($problems, '', "El nombre del sitio «{$this->site}» no vale.", 'Usa solo minúsculas, números y guiones, por ejemplo site=mi-sitio.');
        }

        //El origen: una carpeta (from=), el sitio importado, o el ejemplo del kit si el sitio no existe todavía.
        $imported = is_file("{$this->siteDirectory}/" . PublicSite::MANIFEST);
        $folder = null;
        //Los enlaces simbólicos del sitio importado, con su ruta en el paquete: no viajan.
        $linked = [];
        if ($this->from !== null) {
            $folder = rtrim($resolve($this->from), '/');
            $origin = "la carpeta {$folder}";
        } elseif (!$imported) {
            $folder = "{$this->kitDirectory}/" . self::EXAMPLE_DIRECTORY;
            $origin = 'el sitio de ejemplo del kit (el sitio no está importado)';
        } else {
            $origin = "el sitio importado «{$this->site}»";
        }
        if ($folder !== null) {
            if (!is_dir("{$folder}/" . DesignerKit::SITE_DIRECTORY) || !is_file("{$folder}/" . PublicSite::MANIFEST)) {
                return self::failed($problems, $this->from ?? 'kit/' . self::EXAMPLE_DIRECTORY, 'La carpeta de origen no tiene site/ y pcs.json.', 'Indica con from= una carpeta del diseño: la que tiene site/ y pcs.json (por ejemplo files/design/adaptado).');
            }
            //Con el sitio importado, la carpeta tiene que ser la suya: con otro nombre se entregaría un sitio por otro.
            if ($this->from !== null && $imported) {
                $manifest = json_decode((string) file_get_contents("{$folder}/" . PublicSite::MANIFEST), true);
                $name = is_array($manifest) && is_string($manifest['name'] ?? null) ? $manifest['name'] : '';
                if ($name !== $this->site) {
                    return self::failed($problems, "{$this->from}/" . PublicSite::MANIFEST, "«{$this->site}» ya es un sitio importado, y la carpeta de from= " . ($name === '' ? 'no dice de qué sitio es.' : "es de otro: «{$name}»."), 'Usa la carpeta de ese sitio, la que dice «name»: «' . $this->site . '» en su pcs.json; o exporta el importado, con site= y sin from=.');
                }
            }
            //Las mismas comprobaciones que la importación: lo que no se podría importar tampoco se exporta, y sus avisos (lo
            //que no se importa tampoco viaja) se dicen.
            $sourceChecks = (new SiteImporter($folder, $this->site, dirname($this->siteDirectory), dirname($this->staticsDirectory)))->check(false);
            //El ejemplo se llama «example» en su pcs.json: que el sitio nuevo se llame de otra forma es lo normal.
            if ($this->from === null) {
                $sourceChecks = array_values(array_filter($sourceChecks, fn (array $p): bool => !($p['level'] === 'aviso' && $p['file'] === PublicSite::MANIFEST && str_starts_with($p['message'], 'El manifiesto dice que el sitio es'))));
                $sourceChecks = self::unregisteredAsWarnings($sourceChecks);
            } else {
                //Exportar no quita páginas del sitio importado: que falten en la carpeta lo dice, abajo, el aviso de las diferencias.
                $sourceChecks = array_values(array_filter($sourceChecks, fn (array $p): bool => !($p['level'] === 'aviso' && str_starts_with($p['message'], 'Si se importa, se perdería '))));
            }
            $sourceChecks = self::contractAsWarnings($sourceChecks, "{$folder}/" . DesignerKit::SITE_DIRECTORY);
            $problems = $sourceChecks;
            if (array_filter($sourceChecks, fn (array $p): bool => $p['level'] === 'error') !== []) {
                return self::failed($problems, $this->from ?? 'kit/' . self::EXAMPLE_DIRECTORY, 'La carpeta de origen no pasa las comprobaciones de la importación (arriba).', 'Corrígela antes de exportarla.');
            }
            $pagesDirectory = "{$folder}/" . DesignerKit::SITE_DIRECTORY;
            $partsDirectory = "{$pagesDirectory}/" . PublicSite::PARTS_DIRECTORY;
            $assetsDirectory = "{$pagesDirectory}/" . PublicSite::ASSETS_DIRECTORY;
            $designFile = "{$folder}/" . self::DESIGN_FILE;
            $different = $imported ? self::differences(['pages' => $pagesDirectory, 'parts' => $partsDirectory, 'assets' => $assetsDirectory], ['pages' => "{$this->siteDirectory}/" . PublicSite::PAGES_DIRECTORY, 'parts' => "{$this->siteDirectory}/" . PublicSite::PARTS_DIRECTORY, 'assets' => $this->staticsDirectory]) : [];
            if ($different !== []) {
                self::warn($problems, (string) $this->from, "La carpeta y el sitio importado «{$this->site}» no son iguales: " . self::listed($different) . '. Se exporta la carpeta.', "Si la carpeta es la buena, ponla antes en el sitio: " . SiteProjectFiles::receiveCommand($repository, (string) $this->from) . '. Si el cambio bueno está en el sitio, no: la carpeta lo pisaría.');
            }
        } else {
            $pagesDirectory = "{$this->siteDirectory}/" . PublicSite::PAGES_DIRECTORY;
            $partsDirectory = "{$this->siteDirectory}/" . PublicSite::PARTS_DIRECTORY;
            $assetsDirectory = $this->staticsDirectory;
            $designFile = "{$this->siteDirectory}/" . self::DESIGN_FILE;
            //De una carpeta con site/, un enlace ya es error en la comprobación de arriba.
            $links = [];
            foreach ([PublicSite::PAGES_DIRECTORY => $pagesDirectory, PublicSite::PARTS_DIRECTORY => $partsDirectory, PublicSite::ASSETS_DIRECTORY => $assetsDirectory] as $kind => $directory) {
                foreach (array_keys(array_filter(SiteImporter::filesWithLinks($directory))) as $relative) {
                    //Una página de la raíz no lleva pages/ en el paquete; una carpeta enlazada, sí.
                    $linked[] = $kind === PublicSite::PAGES_DIRECTORY && !str_contains($relative, '/') && str_ends_with($relative, '.html') ? $relative : "{$kind}/{$relative}";
                    $links[] = (self::inRepository($directory, $repository) ?? $directory) . "/{$relative}";
                }
            }
            if ($links !== []) {
                self::warn($problems, '', 'No viajan en la exportación, porque son enlaces simbólicos: ' . self::listed($links) . '.', 'Si tienen que ir, pon en su lugar el archivo, copiado como archivo normal, y repite.');
            }
        }
        if (is_link($designFile)) {
            return self::failed($problems, self::DESIGN_FILE, 'DESIGN.md es un enlace simbólico.', 'Cópialo como archivo normal.');
        }
        //Se lee una vez: lo que se escribe son estos bytes, aunque el archivo cambie después.
        $designBytes = is_file($designFile) ? file_get_contents($designFile) : null;
        if ($designBytes === false) {
            return self::failed($problems, self::DESIGN_FILE, 'No se pudo leer DESIGN.md.', 'Revisa sus permisos.');
        }

        $realRepository = realpath($repository);
        $realDesign = realpath($repository . '/' . self::DESIGN_DIRECTORY);
        //files/design/ cuenta solo si es esa carpeta de verdad: un enlace la haría apuntar a otro sitio del repositorio o fuera.
        $designPath = $realRepository === false ? null : $realRepository . '/' . self::DESIGN_DIRECTORY;
        if ($realDesign !== false && $realDesign !== $designPath) {
            return self::failed($problems, self::DESIGN_DIRECTORY . '/', self::DESIGN_DIRECTORY . '/ es un enlace a otra carpeta.', 'Que sea una carpeta normal del repositorio.');
        }
        //El destino: fuera del proyecto, el paquete del diseñador; dentro, solo bajo files/design/ y solo el sitio; sin él, el
        //.zip del paquete en PACKAGES_DIRECTORY. Relativo, contra la raíz del repositorio, como from= y project-file=.
        $onlyZip = $this->destination === '';
        $packages = "{$repository}/" . self::PACKAGES_DIRECTORY;
        $inDesign = false;
        if ($onlyZip) {
            if (!$this->zip) {
                return self::failed($problems, '', 'Falta decir dónde se deja la exportación.', 'Añade zip=yes para dejar el .zip del diseñador en ' . self::PACKAGES_DIRECTORY . '/, o destination=<carpeta nueva> (fuera del repositorio, el paquete entero; dentro de ' . self::DESIGN_DIRECTORY . '/, solo el sitio).');
            }
            $head = Repository::exists($repository) ? Repository::head($repository) : null;
            if ($head === null) {
                return self::failed($problems, '', 'No hay un repositorio de git que se pueda leer, y el nombre del paquete lleva su commit.', 'Esta orden es del equipo de desarrollo: se lanza en el repositorio del proyecto, con algún commit, no en un servidor. Para dejar el paquete en otra parte, indica destination=<carpeta nueva>.');
            }
            if (is_link($packages) || (file_exists($packages) && !is_dir($packages))) {
                return self::failed($problems, self::PACKAGES_DIRECTORY . '/', self::PACKAGES_DIRECTORY . '/ no es una carpeta normal.', 'Quítala: la orden la crea.');
            }
            $rootName = "{$this->site}-diseno-" . date('Y-m-d') . "-{$head}";
            $zipFile = "{$packages}/{$rootName}.zip";
            $parent = '';
            $destination = '';
        } else {
            $destination = rtrim($resolve($this->destination), '/');
            $parent = dirname($destination);
            $rootName = basename($destination);
            if ($realDesign === false && !is_dir($parent) && str_starts_with($destination, "{$repository}/" . self::DESIGN_DIRECTORY . '/')) {
                return self::failed($problems, self::DESIGN_DIRECTORY . '/', 'Falta la carpeta ' . self::DESIGN_DIRECTORY . '/, donde el proyecto guarda su diseño.', 'Créala desde la raíz del proyecto (mkdir -p ' . self::DESIGN_DIRECTORY . ') y repite la orden.');
            }
            if (file_exists($destination) || is_link($destination) || !is_dir($parent)) {
                return self::failed($problems, $destination, 'El destino ya existe o su carpeta padre no existe.', 'Indica una carpeta nueva dentro de una que exista: no se sobrescribe nada.');
            }
            $realParent = realpath($parent);
            $inProject = $realParent !== false && $realRepository !== false && str_starts_with($realParent . '/', $realRepository . '/');
            $inDesign = $inProject && $realDesign !== false && str_starts_with($realParent . '/', $realDesign . '/');
            if ($realParent === false || ($inProject && !$inDesign)) {
                return self::failed($problems, $destination, 'El destino queda dentro del proyecto, fuera de ' . self::DESIGN_DIRECTORY . '/.', 'Exporta fuera del repositorio (el paquete del diseñador) o dentro de ' . self::DESIGN_DIRECTORY . '/ (solo el sitio).');
            }
            if ($inDesign && $this->zip) {
                return self::failed($problems, $destination, 'zip=yes no vale dentro de ' . self::DESIGN_DIRECTORY . '/: ahí solo se deja el sitio.', 'Quita zip=yes, o quita destination= para dejar el paquete comprimido en ' . self::PACKAGES_DIRECTORY . '/.');
            }
            $zipFile = $this->zip ? $this->zipPath() : null;
        }
        if ($zipFile !== null && !class_exists(\ZipArchive::class)) {
            return self::failed($problems, $zipFile, 'Este PHP no tiene ZipArchive: no se puede crear el .zip.', $onlyZip ? 'Instala la extensión zip de PHP, o exporta con destination=<carpeta nueva> y comprímela a mano.' : 'Exporta sin zip=yes y comprímelo a mano.');
        }

        //PROJECT.md, solo para el paquete: dentro del repositorio, archivo normal y con su sección de pendientes.
        $projectFile = null;
        $projectBytes = null;
        if (!$inDesign) {
            $projectFile = $resolve($this->projectFile ?? self::DESIGN_DIRECTORY . '/' . self::PROJECT_FILE);
            $realProject = is_link($projectFile) ? false : realpath($projectFile);
            if ($realProject === false || !is_file($realProject) || $realRepository === false || !str_starts_with($realProject, $realRepository . '/')) {
                return self::failed($problems, $projectFile, 'No está PROJECT.md (las reglas del proyecto para el diseñador), o no es un archivo normal dentro del repositorio.', 'Escríbelo en ' . self::DESIGN_DIRECTORY . '/' . self::PROJECT_FILE . ' (o indica otro dentro del repositorio con project-file=), con su sección «' . self::PENDING_HEADING . '».');
            }
            $projectBytes = file_get_contents($realProject);
            if ($projectBytes === false || preg_match(self::PENDING_HEADING_PATTERN, $projectBytes) !== 1) {
                return self::failed($problems, $projectFile, 'PROJECT.md no tiene la línea «' . self::PENDING_HEADING . '».', 'Añádela tal cual (o numerada, «## 5. Pendientes conocidos»), con lo que queda pendiente debajo (o «Ninguno»): sin ella no se exporta.');
            }
            $projectFile = $realProject;
        }

        if ($this->committed) {
            if (!Repository::exists($repository)) {
                return self::failed($problems, '', 'committed=yes necesita un repositorio de git que se pueda leer y con algún commit, y aquí no lo hay.', 'Lanza la orden en el repositorio del proyecto, o quita committed=yes.');
            }
            $pending = self::uncommittedIn($repository, [
                $pagesDirectory => fn (string $file): bool => self::isPage($file, $folder !== null),
                $partsDirectory => self::isPart(...),
                $assetsDirectory => self::isAsset(...),
                $this->kitDirectory => fn (string $file): bool => true,
            ], array_merge(
                [$designFile, $folder !== null ? "{$folder}/" . PublicSite::MANIFEST : "{$this->siteDirectory}/" . PublicSite::MANIFEST],
                $projectFile !== null ? [$projectFile] : [],
                array_values(SiteContract::projectFiles()),
                array_values(SiteContract::starterFiles()),
                array_values(DesignerKit::previewScripts()),
            ));
            if ($pending === null) {
                return self::failed($problems, '', 'git no contesta: no se puede comprobar que lo que viaja está commiteado.', 'Prueba git status en la raíz del proyecto, o quita committed=yes.');
            }
            if ($pending !== []) {
                return self::failed($problems, '', 'Hay archivos que viajan en la exportación y no están en el último commit (sin commitear, ignorados por git o fuera del repositorio): ' . self::listed($pending) . '.', 'Commitéalos o descarta el cambio, y repite. (Lo comprueba committed=yes.)');
            }
        }
        if (!$inDesign) {
            try {
                $stale = self::staleProjectFile($repository, $projectFile);
            } catch (\RuntimeException) {
                return self::failed($problems, (string) $projectFile, 'git no contesta: no se puede saber si PROJECT.md es más viejo que la integración.', 'Prueba git status en la raíz del proyecto y repite.');
            }
            if ($stale['declaring'] !== []) {
                self::warn($problems, (string) $projectFile, 'Después del último commit de PROJECT.md cambió el código que declara el contrato del diseño: ' . self::listed($stale['declaring']) . '.', 'Mira si PROJECT.md sigue diciendo la verdad. Si el cambio era de otra cosa, no hay nada que hacer.');
            }
            if ($stale['required'] !== []) {
                $message = 'PROJECT.md es más viejo que la integración: después de su último commit cambió lo que el proyecto entrega al diseñador: ' . self::listed($stale['required']) . '.';
                if (!$this->force) {
                    return self::failed($problems, (string) $projectFile, $message, 'Revisa PROJECT.md, commitéalo y repite. Si no hay nada que cambiar en él, repite con force=yes.');
                }
                self::warn($problems, (string) $projectFile, $message . ' Se exporta igual (force=yes).', 'Revisa PROJECT.md cuando puedas: el diseñador lo lee.');
            }
        }
        //Después de lo que está sin commitear: con el paquete de antes ya hecho, aquí se diría que se envíe ese.
        if ($zipFile !== null && (file_exists($zipFile) || is_link($zipFile))) {
            return self::failed($problems, $zipFile, 'El .zip ya existe.', $onlyZip ? 'Ya hay un paquete de hoy con este mismo commit. Si es el que buscas, envía ese; si no, muévelo o bórralo y repite.' : 'Muévelo o bórralo antes.');
        }
        //Las exenciones de rastro de PROJECT.md (H743): del paquete, el exigido; hacia files/design/, el que haya.
        $exemptionsFile = $projectFile;
        $exemptionsBytes = $projectBytes;
        if ($inDesign) {
            $candidate = self::fromRoot($this->projectFile ?? self::DESIGN_DIRECTORY . '/' . self::PROJECT_FILE, $repository);
            $realCandidate = is_link($candidate) ? false : realpath($candidate);
            if ($realCandidate !== false && is_file($realCandidate) && $realRepository !== false && str_starts_with($realCandidate, $realRepository . '/')) {
                $exemptionsFile = $realCandidate;
                $exemptionsBytes = file_get_contents($realCandidate);
            }
        }
        $exemptions = [];
        if (is_string($exemptionsBytes)) {
            [$exemptions, $exemptionErrors] = TraceScanner::projectExemptions($exemptionsBytes, DesignerKit::SITE_DIRECTORY);
            if ($exemptionErrors !== []) {
                return self::failed($problems, (string) $exemptionsFile, 'PROJECT.md tiene exenciones de rastro que no valen: ' . implode('; ', $exemptionErrors) . '.', 'Cada fila de «## Exenciones de rastro»: «| término | páginas | motivo |», con un término exacto del rastro, las páginas relativas a site/ separadas por comas y el motivo.');
            }
        }

        try {
            $packageFiles = $inDesign ? [] : $this->packageFiles();
        } catch (\RuntimeException $e) {
            return self::failed($problems, 'kit/' . self::PACKAGE_MAP, 'El mapa del kit está dañado.', 'Corrígelo: {"files": {"<destino en el paquete>": "<origen en el kit>"}}.');
        }
        $reader = null;
        foreach (self::READER_SOURCES as $candidate) {
            if (is_file("{$this->kitDirectory}/{$candidate}/pcs.js")) {
                $reader = "{$this->kitDirectory}/{$candidate}";
                break;
            }
        }
        $missing = array_values(array_unique(array_filter($packageFiles, fn (string $source): bool => !is_file("{$this->kitDirectory}/{$source}"))));
        if ($reader === null) {
            $missing[] = 'el lector (' . implode(' o ', array_map(fn (string $c): string => "{$c}/pcs.js", self::READER_SOURCES)) . ')';
        }
        if ($missing !== [] || $reader === null) {
            return self::failed($problems, 'kit/', 'Faltan piezas del kit del diseñador: ' . implode(', ', $missing) . '.', 'Sin ellas el paquete no sirve al diseñador: hay que depositarlas en ' . $this->kitDirectory . '.');
        }
        $badEntries = $this->packageFileProblems($packageFiles);
        if ($badEntries !== []) {
            return self::failed($problems, 'kit/' . self::PACKAGE_MAP, 'El mapa del kit tiene rutas que no valen: ' . implode('; ', $badEntries) . '.', 'Cada destino y cada origen es una ruta relativa, sin «..», sin «\\» y dentro del paquete o del kit; site/ y pcs.json no se mapean.');
        }
        $notAllowed = array_values(array_filter(array_keys($packageFiles), fn (string $path): bool => self::isAgentFile($path) && !self::isAllowedAgentFile($path)));
        if ($notAllowed !== []) {
            return self::failed($problems, 'kit/' . self::PACKAGE_MAP, 'El mapa pone archivos fuera del andamiaje permitido del diseñador: ' . implode(', ', $notAllowed) . '.', 'Solo valen: ' . implode(', ', self::ALLOWED_AGENT_PATTERNS) . '.');
        }
        foreach (self::CURSOR_RULES as $rule => $alwaysApply) {
            $source = $packageFiles[".cursor/rules/{$rule}.mdc"] ?? null;
            $problem = $source !== null ? self::cursorRuleProblem((string) file_get_contents("{$this->kitDirectory}/{$source}"), $alwaysApply) : null;
            if ($problem !== null) {
                return self::failed($problems, "kit/{$source}", "La regla de Cursor no es válida: {$problem}.", 'Corrige su cabecera: «---», description, globs y alwaysApply, y «---».');
            }
        }

        $site = DesignerKit::SITE_DIRECTORY;
        $workDirectory = null;
        $staging = $onlyZip ? null : "{$parent}/." . basename($destination) . '.pcs-exporting-' . bin2hex(random_bytes(3));
        $zipTemporary = $zipFile !== null ? $zipFile . '.tmp-' . bin2hex(random_bytes(3)) : null;
        $trace = '';
        $createdDirectories = [];
        $previousUmask = umask(0002);
        try {
            if ($staging === null) {
                $workDirectory = PackageReader::temporaryDirectory();
                $staging = "{$workDirectory}/package";
            }
            foreach (PublicSite::pageFiles($pagesDirectory, $folder !== null) as $page) {
                if (is_link("{$pagesDirectory}/{$page['file']}")) {
                    continue;
                }
                SiteImporter::copyFile("{$pagesDirectory}/{$page['file']}", "{$staging}/{$site}/" . PublicSite::pagePath($page['name']));
            }
            foreach (PublicSite::namesIn($partsDirectory) as $name) {
                if (is_link("{$partsDirectory}/{$name}.html")) {
                    continue;
                }
                SiteImporter::copyFile("{$partsDirectory}/{$name}.html", "{$staging}/{$site}/parts/{$name}.html");
            }
            SiteImporter::ensureDirectory("{$staging}/{$site}/parts");
            foreach (PublicSite::filesIn($assetsDirectory) as $relative) {
                if (preg_match(DesignerKit::HIDDEN_PATTERN, $relative) === 1) {
                    continue;
                }
                SiteImporter::copyFile("{$assetsDirectory}/{$relative}", "{$staging}/{$site}/assets/{$relative}");
            }
            SiteImporter::ensureDirectory("{$staging}/{$site}/assets");
            //La integración del proyecto (SiteContract::requireFile con origen) viaja siempre, la suya, y protegida; las
            //piezas de partida, solo si el sitio no las trae. Antes de generar parts.js: una parte de partida cuenta.
            foreach (SiteContract::projectFiles() as $relative => $source) {
                if (is_dir("{$staging}/{$site}/{$relative}")) {
                    SiteImporter::removeTree("{$staging}/{$site}/{$relative}");
                }
                SiteImporter::copyFile($source, "{$staging}/{$site}/{$relative}");
            }
            foreach (SiteContract::starterFiles() as $relative => $source) {
                //Donde el sitio tiene un enlace no va la pieza de partida: al volver, pisaría lo que el sitio usa.
                $isLinked = array_filter($linked, fn (string $link): bool => $relative === $link || str_starts_with($relative, "{$link}/")) !== [];
                if (!$isLinked && !file_exists("{$staging}/{$site}/{$relative}")) {
                    SiteImporter::copyFile($source, "{$staging}/{$site}/{$relative}");
                }
            }
            foreach (SiteImporter::generated("{$staging}/{$site}/parts", "{$staging}/{$site}", true) as $relative => $content) {
                SiteImporter::write("{$staging}/{$site}/{$relative}", $content);
            }
            foreach (PublicSite::filesIn($reader) as $relative) {
                SiteImporter::copyFile("{$reader}/{$relative}", "{$staging}/{$site}/" . DesignerKit::READER_DIRECTORY . "/{$relative}");
            }
            //Las reglas que valen (las del kit y las de las marcas del proyecto), en las dos formas: CHECK.html lee rules.json
            //y la vista previa, rules.js. Con ellas, los scripts de vista previa del proyecto; todo queda en `protected`.
            $rules = MarkRules::rules();
            SiteImporter::write("{$staging}/{$site}/" . DesignerKit::RULES_DATA, DesignerKit::rulesJson($rules));
            SiteImporter::write("{$staging}/{$site}/" . DesignerKit::RULES_SCRIPT, DesignerKit::rulesScript($rules));
            foreach (DesignerKit::previewScripts() as $relative => $script) {
                SiteImporter::copyFile($script, "{$staging}/{$site}/" . DesignerKit::READER_DIRECTORY . "/{$relative}");
            }
            foreach ($packageFiles as $to => $from) {
                SiteImporter::copyFile("{$this->kitDirectory}/{$from}", "{$staging}/{$to}");
            }
            if (is_string($designBytes)) {
                SiteImporter::write("{$staging}/" . self::DESIGN_FILE, $designBytes);
            }
            if (is_string($projectBytes)) {
                SiteImporter::write("{$staging}/" . self::PROJECT_FILE, $projectBytes);
            }
            $siteHashes = [];
            foreach (PublicSite::filesIn("{$staging}/{$site}") as $relative) {
                $siteHashes[$relative] = (string) hash_file('sha256', "{$staging}/{$site}/{$relative}");
            }
            $protected = [];
            foreach ($siteHashes as $relative => $hash) {
                if (str_starts_with($relative, DesignerKit::READER_DIRECTORY . '/') || array_key_exists($relative, SiteContract::projectFiles())) {
                    $protected["{$site}/{$relative}"] = $hash;
                }
            }
            foreach (array_keys($packageFiles) as $to) {
                if (self::isAgentFile($to)) {
                    $protected[$to] = (string) hash_file('sha256', "{$staging}/{$to}");
                }
            }
            //PROJECT.md, protegido: son las reglas del proyecto. DESIGN.md no: es del diseñador.
            if (is_string($projectBytes)) {
                $protected[self::PROJECT_FILE] = (string) hash_file('sha256', "{$staging}/" . self::PROJECT_FILE);
            }
            SiteImporter::write("{$staging}/" . PublicSite::MANIFEST, DesignerKit::manifest($this->site, $siteHashes, $protected, PublicSite::servedPrefixesIn($folder ?? $this->siteDirectory)));

            //Exentos: el andamiaje, pcs.json (lista sus rutas en protected), el lector, que comprueba esas rutas, y las notas
            //del diseño y del proyecto, que pueden nombrar AGENTS.md sin ser rastro de la metodología.
            $exempt = array_merge(array_keys($protected), [PublicSite::MANIFEST, self::DESIGN_FILE, self::PROJECT_FILE]);
            [$clean, $trace] = self::traceCheck($staging, $exempt, self::withSearchData($exemptions));
            if (!$clean) {
                SiteImporter::removeTree($staging);
                return self::failed($problems, '', 'El paquete lleva rastro de la metodología del proyecto: no se deja nada.', 'Revisa lo que señala la comprobación (abajo) y quítalo del kit o del sitio.', $trace);
            }
            $count = count(PublicSite::filesIn($staging));
            if ($onlyZip) {
                for ($missing = $packages; !is_dir($missing) && $missing !== $repository; $missing = dirname($missing)) {
                    $createdDirectories[] = $missing;
                }
                if (!InheritedDirectory::create($packages)) {
                    throw new \RuntimeException("no se pudo crear {$packages}");
                }
            }
            if ($zipTemporary !== null) {
                self::zipFolder($staging, $zipTemporary, $rootName);
            }
            if (!$onlyZip && !rename($staging, $destination)) {
                throw new \RuntimeException("no se pudo mover el paquete a {$destination}");
            }
            if ($zipTemporary !== null && !rename($zipTemporary, (string) $zipFile)) {
                throw new \RuntimeException("no se pudo dejar el .zip en {$zipFile}");
            }
        } catch (\Throwable $e) {
            if ($staging !== null) {
                SiteImporter::removeTree($staging);
            }
            if ($zipTemporary !== null && is_file($zipTemporary)) {
                @unlink($zipTemporary); //RETORNO-IGNORADO: un .zip a medias que queda lleva sufijo .tmp-: no se confunde
            }
            foreach ($createdDirectories as $created) {
                @rmdir($created); //RETORNO-IGNORADO: solo quita la carpeta que creó esta orden, y solo si sigue vacía
            }
            return self::failed($problems, '', 'No se pudo exportar: ' . $e->getMessage(), 'Revisa los permisos del destino.');
        } finally {
            if ($workDirectory !== null) {
                PackageReader::removeTemporary($workDirectory); //RETORNO-IGNORADO: vuelve a intentarse al salir
            }
            umask($previousUmask);
        }
        $result = ['ok' => true, 'problems' => $problems, 'files' => $count, 'zip' => $zipFile, 'trace' => MarkRules::printable($trace), 'origin' => MarkRules::printable($origin)];
        return $onlyZip ? $result : $result + ['destination' => $destination];
    }

    /**
     * Lo que falla en la cabecera de una regla de Cursor (.mdc): YAML entre dos «---» con solo description, globs y
     * alwaysApply, alwaysApply con el valor esperado y, si no se aplica siempre, una description que diga cuándo.
     * Análisis mínimo, sin un lector de YAML: no hay ninguno en las dependencias.
     *
     * @param string $content
     * @param bool $alwaysApply
     * @return string|null Null si vale
     */
    public static function cursorRuleProblem(string $content, bool $alwaysApply): ?string
    {
        if (preg_match('/^\x{FEFF}?---\r?\n(.*?)\r?\n---\r?(\n|$)/su', $content, $match) !== 1) {
            return 'no empieza por una cabecera entre dos líneas «---»';
        }
        $keys = [];
        foreach (preg_split('/\r?\n/', $match[1]) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (preg_match('/^([A-Za-z]+):\s*(.*)$/', $line, $pair) !== 1) {
                return "la línea «{$line}» no es «clave: valor»";
            }
            if (!in_array($pair[1], ['description', 'globs', 'alwaysApply'], true)) {
                return "la clave «{$pair[1]}» no es de Cursor (description, globs, alwaysApply)";
            }
            $keys[$pair[1]] = trim($pair[2]);
        }
        if (!in_array($keys['alwaysApply'] ?? null, ['true', 'false'], true)) {
            return 'alwaysApply tiene que ser true o false';
        }
        if (($keys['alwaysApply'] === 'true') !== $alwaysApply) {
            return 'alwaysApply tiene que ser ' . ($alwaysApply ? 'true' : 'false');
        }
        if (!$alwaysApply && trim($keys['description'] ?? '', " \t\"'") === '') {
            return 'sin alwaysApply necesita una description que diga cuándo usarla';
        }
        return null;
    }

    /**
     * Añade el error a los problemas y devuelve el resultado fallido de export().
     *
     * @param array<int,array{level:string,file:string,line:int,message:string,fix:string}> $problems
     * @param string $file
     * @param string $message
     * @param string $fix
     * @param string $trace
     * @return array{ok:false,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,files:int,zip:null,trace:string,origin:string}
     */
    private static function failed(array &$problems, string $file, string $message, string $fix, string $trace = ''): array
    {
        //Sin órdenes de terminal: el nombre o un archivo pueden venir del diseñador (su pcs.json).
        $problems[] = ['level' => 'error', 'file' => MarkRules::printable($file), 'line' => 0, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
        return ['ok' => false, 'problems' => $problems, 'files' => 0, 'zip' => null, 'trace' => MarkRules::printable($trace), 'origin' => ''];
    }

    /**
     * @param array<int,array{level:string,file:string,line:int,message:string,fix:string}> $problems
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return void
     */
    private static function warn(array &$problems, string $file, string $message, string $fix): void
    {
        $problems[] = ['level' => 'aviso', 'file' => MarkRules::printable($file), 'line' => 0, 'message' => MarkRules::printable($message), 'fix' => MarkRules::printable($fix)];
    }

    /**
     * La comprobación de rastro (TraceScanner, en PHP) sobre una carpeta, con esos archivos como únicas excepciones.
     *
     * @param string $folder
     * @param string[] $allowed Rutas exactas, relativas a la carpeta
     * @param array<string,string[]> $exemptions Ruta exacta => términos eximidos en su contenido (PROJECT.md)
     * @return array{0:bool,1:string} Si está limpia, y su salida
     */
    public static function traceCheck(string $folder, array $allowed, array $exemptions = []): array
    {
        return TraceScanner::check($folder, $allowed, $exemptions);
    }

    /**
     * Las exenciones de PROJECT.md con las de las páginas y las partes también en data/search.js, que repite sus títulos, sus
     * descripciones y, si una página no tiene <title>, el nombre que le da un enlace: sin esto, un sitio con una palabra eximida dejaría de exportarse por un archivo que no escribe nadie.
     *
     * @param array<string,string[]> $exemptions Las de TraceScanner::projectExemptions()
     * @return array<string,string[]>
     */
    public static function withSearchData(array $exemptions): array
    {
        $site = DesignerKit::SITE_DIRECTORY . '/';
        $terms = [];
        foreach ($exemptions as $path => $exempted) {
            if (str_starts_with($path, $site) && str_ends_with($path, '.html')) {
                $terms = array_merge($terms, $exempted);
            }
        }
        $data = "{$site}data/" . SiteSearch::RESOURCE . '.js';
        return $terms !== [] ? [$data => array_values(array_unique(array_merge($exemptions[$data] ?? [], $terms)))] + $exemptions : $exemptions;
    }

    /**
     * Comprime una carpeta en un .zip bajo una carpeta raíz, con archivos (nunca enlaces) y en orden de ruta.
     *
     * @param string $folder
     * @param string $zipFile
     * @param string $rootName
     * @return void
     * @throws \RuntimeException
     */
    private static function zipFolder(string $folder, string $zipFile, string $rootName): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException("no se pudo crear {$zipFile}");
        }
        foreach (PublicSite::filesIn($folder) as $relative) {
            if (!$zip->addFile("{$folder}/{$relative}", "{$rootName}/{$relative}")) {
                $zip->close();
                throw new \RuntimeException("no se pudo añadir {$relative} al .zip");
            }
        }
        if (!$zip->close()) {
            throw new \RuntimeException("no se pudo cerrar {$zipFile}");
        }
    }
}
