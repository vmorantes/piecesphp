<?php

/**
 * ManualScreens.php
 */

namespace Terminal;

use PiecesPHP\Core\Atlas\AssetIndex;
use PiecesPHP\Core\Atlas\Atlas;
use PiecesPHP\Core\Atlas\AtlasMarkdown;
use PiecesPHP\Core\Atlas\AtlasStore;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Core\Atlas\SymbolIndex;

/**
 * ManualScreens - Qué pantallas del manual de usuario cambiaron después de quedar al día con su capítulo.
 *
 * Por cada ruta que cita un capítulo, una huella de lo que la pinta: las vistas que alcanza su método según el mapa del
 * código, con las que esas incluyen, y el JS y el CSS que pide de la carpeta `Statics/` de un módulo. De un CSS compilado se
 * mira su fuente `.scss`: el compilado cambia con el tema. Sin comentarios ni espacios, para que ninguno cuente.
 *
 * La huella NO ve: lo global (GLOBAL_VIEWS y todo `src/statics`), los textos de los diccionarios, ni lo que el controlador
 * decide por datos (columnas, permisos, opciones). Una ruta cuyas vistas no resuelve el mapa sale en `unwatched` con su motivo.
 *
 * El estado vive en dos archivos: el del framework, que una actualización sobrescribe, y el del proyecto (merge()). Una pantalla está pendiente si su huella no es la guardada y el texto de su capítulo, sí.
 *
 * @package     Terminal
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class ManualScreens
{

    /**
     * @var string
     */
    const FRAMEWORK_FILE = 'src/app/manual/framework/screens.json';

    /**
     * @var string
     */
    const PROJECT_FILE = 'src/app/manual/proyecto/screens.json';

    /**
     * Las recetas de las capturas: nombre => {route, …}. Las del proyecto sustituyen por nombre.
     *
     * @var string[]
     */
    const CAPTURE_FILES = ['src/app/manual/framework/captures.json', 'src/app/manual/proyecto/captures.json'];

    /**
     * El idioma cuyo texto cuenta como el del capítulo: el de las capturas.
     *
     * @var string
     */
    const MAIN_LANG = 'es';

    /**
     * La carpeta de las vistas comunes a todo el panel (marco, menú, cabecera de página, barra de guardar, campos), relativa a
     * `src/`: un cambio suyo no es de una pantalla, es del tema.
     *
     * @var string
     */
    const GLOBAL_VIEWS = 'app/view/';

    /**
     * La forma del archivo de estado.
     *
     * @var int
     */
    const FORMAT = 1;

    const BY_CAPTURE = 'captura';
    const BY_CHAPTER = 'capítulo';
    const BY_NO_CHANGE = 'sin cambio visible';
    const BY_FIRST = 'de antes de esta comprobación';

    /**
     * El apunte de un proyecto sobre una pantalla del framework que el mapa del código ya no resuelve: no se vigila.
     */
    const BY_UNWATCHED = 'sin vigilar';

    /**
     * El motivo de una ruta que esta instalación no registra: lo suyo ni se mira ni se pierde.
     */
    const NOT_REGISTERED = 'la ruta no está registrada aquí (su módulo está apagado o no existe)';

    /**
     * Lo que hay que hacer con una pantalla pendiente.
     *
     * @var string
     */
    const WAYS_OUT = 'rehaz su captura (bin/capturas-manual <nombre>), toca el texto de su capítulo y corre bin/manual, o declara que'
        . ' no se nota (bin/capturas-manual --sin-cambio <ruta>… --motivo "…")';

    /**
     * Lo que hay que hacer con una pantalla guardada que el mapa del código ya no resuelve.
     *
     * @var string
     */
    const LOST_WAY_OUT = 'arregla lo que impide al mapa del código ver su vista, o acepta que nadie la vigile (bin/cli manual-screens no-change=<ruta> reason="…"), que borra su apunte';

    /**
     * La palabra tras la que una barra de JavaScript abre una expresión regular.
     *
     * @var string
     */
    const JS_REGEX_WORDS = '/(?:^|[^\w$.])(?:return|typeof|case|in|of|delete|void|throw|new|else|do|instanceof|yield|await)$/';

    /**
     * Otra raíz para el estado y las recetas. Privada y sin orden que la cambie: solo la ponen las pruebas, por reflexión.
     */
    private static ?string $testRoot = null;

    /**
     * Si cuenta como un proyecto; null, lo que sea esta instalación. Solo para las pruebas, como la anterior.
     */
    private static ?bool $testProject = null;

    /**
     * Las pantallas de los capítulos con su huella de ahora.
     *
     * @param array<string,string> $replacements Archivo (relativo a `src/`) => contenido que se mira en su lugar, para las pruebas.
     * @return array{screens:array<string,array{screen:string,chapter:string,text:string,files:string[],unresolved:string[]}>,unwatched:array<string,string>}
     */
    public static function measure(array $replacements = []): array
    {
        $routes = get_routes();
        $routes = is_array($routes) ? $routes : [];
        $graph = AtlasStore::app()->graph();
        $views = Atlas::views();
        $assets = Atlas::assets();
        $viewSites = self::byFile((array) ($views['sites'] ?? []));
        $assetSites = self::byFile((array) ($assets['sites'] ?? []));
        $hashes = [];
        $screens = [];
        $unwatched = [];
        foreach (self::chapters() as $route => $chapter) {
            if (!isset($routes[$route])) {
                $unwatched[$route] = self::NOT_REGISTERED;
                continue;
            }
            $handler = self::handler($graph, $routes[$route]['controller'] ?? null);
            if ($handler === null) {
                $unwatched[$route] = 'el mapa del código no encuentra el método que la atiende';
                continue;
            }
            [$files, $unresolved] = self::filesOf($graph, $views, $viewSites, $assetSites, $handler);
            if (array_filter($files, fn(string $file): bool => str_ends_with($file, '.php')) === []) {
                $unwatched[$route] = 'el mapa del código no resuelve ninguna vista suya' . ($unresolved !== [] ? ': ' . $unresolved[0] : '');
                continue;
            }
            $parts = [];
            foreach ($files as $file) {
                $hashes[$file] ??= sha1(self::normalize($file, $replacements[$file] ?? (string) @file_get_contents(basepath($file))));
                $parts[] = $file . ' ' . $hashes[$file];
            }
            $screens[$route] = ['screen' => sha1(implode("\n", $parts)), 'chapter' => $chapter['slug'], 'text' => $chapter['text'], 'files' => $files, 'unresolved' => $unresolved];
        }
        ksort($screens);
        ksort($unwatched);
        return ['screens' => $screens, 'unwatched' => $unwatched];
    }

    /**
     * La ruta de cada capítulo con pantalla, con su capítulo y la huella de su texto (la de bin/manual).
     *
     * @return array<string,array{slug:string,text:string}>
     */
    public static function chapters(): array
    {
        $index = is_file(basepath('app/classes/MySpace/Views/manual/index.php')) ? require basepath('app/classes/MySpace/Views/manual/index.php') : [];
        $chapters = [];
        $langs = [];
        foreach (is_array($index) ? $index : [] as $entry) {
            if (!is_array($entry) || !is_array($entry['rutas'] ?? null)) {
                continue;
            }
            $lang = (string) ($entry['idioma'] ?? '');
            foreach ($entry['rutas'] as $route) {
                $route = (string) $route;
                //La primera vez que sale, salvo que lo anterior fuera de otro idioma y esto sea del principal.
                if (!isset($chapters[$route]) || ($langs[$route] !== self::MAIN_LANG && $lang === self::MAIN_LANG)) {
                    $chapters[$route] = ['slug' => (string) ($entry['slug'] ?? ''), 'text' => (string) ($entry['huella'] ?? '')];
                    $langs[$route] = $lang;
                }
            }
        }
        ksort($chapters);
        return $chapters;
    }

    /**
     * @param array<int,mixed> $sites
     * @return array<string,array<int,array<string,mixed>>>
     */
    private static function byFile(array $sites): array
    {
        $byFile = [];
        foreach ($sites as $site) {
            if (is_array($site)) {
                $byFile[(string) ($site['file'] ?? '')][] = $site;
            }
        }
        return $byFile;
    }

    /**
     * @param CallGraph $graph
     * @param mixed $controller
     * @return string|null
     */
    private static function handler(CallGraph $graph, mixed $controller): ?string
    {
        if ($controller instanceof \Closure) {
            //Por su archivo y su línea, sin ejecutarla.
            $reflection = new \ReflectionFunction($controller);
            $src = rtrim(str_replace('\\', '/', basepath('')), '/') . '/';
            $file = str_replace('\\', '/', (string) $reflection->getFileName());
            return str_starts_with($file, $src) ? $graph->canonicalId(substr($file, strlen($src)) . ':' . $reflection->getStartLine()) : null;
        }
        if (!is_string($controller) || preg_match('/^([\w\\\\]+)::?(\w+)$/', $controller, $match) !== 1) {
            return null;
        }
        $type = $graph->typeId($match[1]);
        return $graph->canonicalId($match[1] . '::' . $match[2]) ?? ($type !== null ? $graph->findMethod($type, $match[2]) : null);
    }

    /**
     * Las vistas y los activos de módulo de una pantalla, relativos a `src/` y ordenados, y los sitios que no se resuelven, con su motivo.
     *
     * @param CallGraph $graph
     * @param array<string,mixed> $views Lo de Atlas::views().
     * @param array<string,array<int,array<string,mixed>>> $viewSites
     * @param array<string,array<int,array<string,mixed>>> $assetSites
     * @param string $handler
     * @return array{0:string[],1:string[]}
     */
    private static function filesOf(CallGraph $graph, array $views, array $viewSites, array $assetSites, string $handler): array
    {
        $reached = self::reached($graph, $handler);
        $found = [];
        $unresolved = [];
        $pending = array_merge(...array_values(array_map(fn(string $file, array $lines): array => self::within($viewSites[$file] ?? [], $lines), array_keys($reached), $reached)));
        while ($pending !== []) {
            $site = array_shift($pending);
            $file = $site['resolved'] ?? null;
            if (!is_string($file) || !isset($views['views'][$file])) {
                $unresolved[] = $site['file'] . ':' . $site['line'] . ', ' . ($site['reason'] ?? 'la vista no se resuelve');
            } elseif (!str_starts_with($file, self::GLOBAL_VIEWS) && !isset($found[$file])) {
                $found[$file] = true;
                array_push($pending, ...($viewSites[$file] ?? []));
            }
        }
        //Solo los activos de un módulo de la pantalla: los que carga el panel entero pudrirían todas a la vez.
        $modules = array_map(fn(string $view): string => explode('/Views/', $view)[0], array_keys($found));
        $modules[] = explode('/Controllers/', (string) ($graph->symbol($handler)['file'] ?? ''))[0];
        $assets = array_merge(...array_values(array_map(fn(string $file, array $lines): array => self::within($assetSites[$file] ?? [], $lines), array_keys($reached), $reached)));
        foreach (array_keys($found) as $view) {
            array_push($assets, ...($assetSites[$view] ?? []));
        }
        foreach ($assets as $site) {
            $file = self::assetSource($site);
            if ($file !== null && in_array(explode('/Statics/', $file)[0], $modules, true)) {
                $found += array_fill_keys(self::withImports($file), true);
            }
        }
        $files = array_keys($found);
        sort($files);
        return [$files, array_values(array_unique($unresolved))];
    }

    /**
     * Los sitios de un archivo que caen en alguno de sus trozos.
     *
     * @param array<int,array<string,mixed>> $sites
     * @param array<int,array{0:int,1:int}> $lines
     * @return array<int,array<string,mixed>>
     */
    private static function within(array $sites, array $lines): array
    {
        return array_values(array_filter($sites, function (array $site) use ($lines): bool {
            foreach ($lines as [$from, $to]) {
                if ((int) $site['line'] >= $from && (int) $site['line'] <= $to) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Los trozos de código que corren al atender la ruta: el método, el constructor de su clase y lo que llaman.
     *
     * @param CallGraph $graph
     * @param string $handler
     * @return array<string,array<int,array{0:int,1:int}>>
     */
    private static function reached(CallGraph $graph, string $handler): array
    {
        $type = $graph->typeId(explode('::', $handler)[0]);
        $constructor = $type !== null ? $graph->findMethod($type, '__construct') : null;
        $level = $constructor !== null ? [$handler, $constructor] : [$handler];
        $seen = array_fill_keys($level, true);
        for ($depth = 0; $depth < AtlasMarkdown::TREE_DEPTH && $level !== []; $depth++) {
            $next = [];
            foreach ($level as $one) {
                foreach ($graph->callees($one) as $edge) {
                    if (!in_array($edge['precision'] ?? null, [CallGraph::EXACT, CallGraph::ANNOTATED], true)) {
                        continue;
                    }
                    $targets = is_array($edge['targets'] ?? null) && $edge['targets'] !== [] ? $edge['targets'] : [$edge['to'] ?? null];
                    foreach ($targets as $to) {
                        if (is_string($to) && !isset($seen[$to]) && $graph->symbol($to) !== null) {
                            $seen[$to] = true;
                            $next[] = $to;
                        }
                    }
                }
            }
            $level = $next;
        }
        $ranges = [];
        foreach (array_keys($seen) as $id) {
            $symbol = $graph->symbol((string) $id);
            if ($symbol !== null && in_array($symbol['kind'] ?? null, [SymbolIndex::KIND_METHOD, SymbolIndex::KIND_FUNCTION, SymbolIndex::KIND_CLOSURE], true)) {
                $ranges[(string) $symbol['file']][] = [(int) $symbol['line'], (int) ($symbol['endLine'] ?? $symbol['line'])];
            }
        }
        return $ranges;
    }

    /**
     * El JS o el CSS de módulo de un sitio, o null si no es de un módulo; de un CSS compilado, su `.scss`.
     *
     * @param array<string,mixed> $site
     * @return string|null
     */
    private static function assetSource(array $site): ?string
    {
        $file = $site['resolved'] ?? null;
        if (($site['precision'] ?? null) !== AssetIndex::FILE || !is_string($file) || !str_contains($file, '/Statics/') || !str_starts_with($file, 'app/')) {
            return null;
        }
        $source = preg_replace('#/Statics/css/(.+)\.css$#', '/Statics/sass/$1.scss', $file);
        $file = is_string($source) && is_file(basepath($source)) ? $source : $file;
        return is_file(basepath($file)) ? $file : null;
    }

    /**
     * Un archivo y, si es `.scss`, los que usa de su misma carpeta `Statics/`: los del tema no cuentan.
     *
     * @param string $file
     * @return string[]
     */
    private static function withImports(string $file): array
    {
        $all = [$file => true];
        $pending = str_ends_with($file, '.scss') ? [$file] : [];
        while ($pending !== []) {
            $one = array_shift($pending);
            $uses = [];
            if (preg_match_all('/^\s*@(?:use|forward|import)\s+([\'"])([^\'"]+)\1/m', (string) @file_get_contents(basepath($one)), $uses) === false) {
                continue;
            }
            foreach ($uses[2] as $use) {
                $target = dirname($one) . '/' . $use;
                foreach ([$target . '.scss', dirname($target) . '/_' . basename($target) . '.scss'] as $candidate) {
                    if (!str_contains($use, '..') && is_file(basepath($candidate)) && !isset($all[$candidate])) {
                        $all[$candidate] = true;
                        $pending[] = $candidate;
                    }
                }
            }
        }
        return array_keys($all);
    }

    //──── El estado ────────────────────────────────────────────────────────────────────────────────

    /**
     * La raíz bajo la que viven el estado y las recetas.
     *
     * @return string
     */
    public static function root(): string
    {
        return self::$testRoot ?? Distribution::root();
    }

    /**
     * @return bool
     */
    public static function isProject(): bool
    {
        return self::$testProject ?? Distribution::isDistribution();
    }

    /**
     * Qué archivo de estado está y no se entiende (un conflicto de git, una edición a medias), dicho para quien lo arregla; null
     * si ninguno. Hay que mirarlo antes de leer o escribir: tomarlo por vacío borraría lo apuntado.
     *
     * @return string|null
     */
    public static function broken(): ?string
    {
        foreach ([self::FRAMEWORK_FILE, self::PROJECT_FILE] as $file) {
            if (file_exists(self::root() . '/' . $file) && self::decode($file) === null) {
                return "{$file} no se entiende (¿un conflicto de git sin resolver?): arréglalo a mano o recupéralo de git. No se ha tocado.";
            }
        }
        return null;
    }

    /**
     * Lo guardado de cada pantalla: lo del proyecto y, si no lo hay, lo del framework.
     *
     * @param array<string,array<string,mixed>> $screens Lo de measure().
     * @return array<string,array<string,string>>
     */
    public static function state(array $screens): array
    {
        return self::merge($screens, self::read(self::FRAMEWORK_FILE), self::read(self::PROJECT_FILE));
    }

    /**
     * Una actualización que trae la pantalla y su apunte vale más que un apunte viejo del proyecto. Si el proyecto tiene su
     * propia captura, su texto se da por puesto al día y su pantalla no: esa captura sí se quedó atrás.
     *
     * @param array<string,array<string,mixed>> $screens
     * @param array<string,array<string,string>> $framework
     * @param array<string,array<string,string>> $project
     * @return array<string,array<string,string>>
     */
    public static function merge(array $screens, array $framework, array $project): array
    {
        $state = $project + $framework;
        foreach (array_intersect_key($framework, $project, $screens) as $route => $saved) {
            if (self::compare([$route => $screens[$route]], [$route => $saved]) === ['pending' => [], 'unrecorded' => []]) {
                $state[$route] = ($project[$route]['by'] ?? '') === self::BY_CAPTURE ? ['chapter' => $saved['chapter'], 'text' => $saved['text']] + $project[$route] : $saved;
            }
        }
        return $state;
    }

    /**
     * Las capturas de cada ruta, según sus recetas.
     *
     * @return array<string,string[]>
     */
    public static function captures(): array
    {
        $recipes = [];
        foreach (self::CAPTURE_FILES as $file) {
            $read = json_decode((string) @file_get_contents(self::root() . '/' . $file), true);
            $recipes = array_merge($recipes, is_array($read) ? $read : []);
        }
        $captures = [];
        foreach ($recipes as $name => $recipe) {
            if (is_array($recipe) && is_string($recipe['route'] ?? null)) {
                $captures[$recipe['route']][] = (string) $name;
            }
        }
        return $captures;
    }

    /**
     * Cómo está cada pantalla respecto de lo guardado: `pending`, cambió y nadie lo miró; `unrecorded`, cambió el texto de su
     * capítulo (o es nueva) y falta apuntarlo: sin eso, el próximo cambio de la pantalla pasaría por visto.
     *
     * @param array<string,array<string,mixed>> $screens Lo de measure().
     * @param array<string,array<string,string>> $state
     * @return array{pending:string[],unrecorded:string[]}
     */
    public static function compare(array $screens, array $state): array
    {
        $pending = [];
        $unrecorded = [];
        foreach ($screens as $route => $screen) {
            $saved = $state[$route] ?? null;
            if ($saved === null || ($saved['text'] ?? '') !== $screen['text']) {
                $unrecorded[] = (string) $route;
            } elseif (($saved['screen'] ?? '') !== $screen['screen']) {
                $pending[] = (string) $route;
            } elseif (($saved['chapter'] ?? '') !== $screen['chapter']) {
                //Solo cambió el nombre del capítulo: se apunta, pero no tapa un cambio de la pantalla.
                $unrecorded[] = (string) $route;
            }
        }
        return ['pending' => $pending, 'unrecorded' => $unrecorded];
    }

    /**
     * Las pantallas guardadas que un capítulo cita y que han dejado de vigilarse: nadie vería su próximo cambio.
     *
     * @param array<string,string> $unwatched Lo de measure().
     * @param array<string,array<string,string>> $state
     * @return string[]
     */
    public static function lost(array $unwatched, array $state): array
    {
        $lost = [];
        foreach (array_intersect_key($unwatched, $state) as $route => $reason) {
            if ($reason !== self::NOT_REGISTERED && ($state[$route]['by'] ?? '') !== self::BY_UNWATCHED) {
                $lost[] = (string) $route;
            }
        }
        return $lost;
    }

    /**
     * El archivo en el que escribe esta instalación, relativo a la raíz: en un proyecto, el suyo.
     *
     * @return string
     */
    public static function ownFile(): string
    {
        return self::isProject() ? self::PROJECT_FILE : self::FRAMEWORK_FILE;
    }

    /**
     * Los apuntes de unas pantallas como están ahora, sin escribirlos.
     *
     * @param array<string,array<string,mixed>> $screens Lo de measure().
     * @param string[] $routes
     * @param string $by Una de las constantes BY_*.
     * @param string|null $reason El motivo, si es BY_NO_CHANGE.
     * @return array<string,array<string,string>>
     */
    public static function stamp(array $screens, array $routes, string $by, ?string $reason = null): array
    {
        $stamps = [];
        foreach ($routes as $route) {
            $screen = $screens[$route];
            $stamps[$route] = ['screen' => $screen['screen'], 'chapter' => $screen['chapter'], 'text' => $screen['text'], 'by' => $by, 'date' => date('Y-m-d')]
                 + ($reason !== null ? ['reason' => $reason] : []);
        }
        return $stamps;
    }

    /**
     * Apunta unas pantallas al día en el archivo de esta instalación.
     *
     * @param array<string,array<string,mixed>> $screens Lo de measure().
     * @param string[] $routes
     * @param string $by Una de las constantes BY_*.
     * @param string|null $reason El motivo, si es BY_NO_CHANGE.
     * @return bool
     */
    public static function record(array $screens, array $routes, string $by, ?string $reason = null): bool
    {
        return self::write(self::stamp($screens, $routes, $by, $reason) + self::read(self::ownFile()));
    }

    /**
     * Deja de vigilar unas pantallas que el mapa del código ya no resuelve: borra su apunte. En un proyecto, el del framework no es
     * suyo y volvería: lo tapa con uno propio.
     *
     * @param string[] $routes
     * @param string $reason
     * @return bool
     */
    public static function forget(array $routes, string $reason): bool
    {
        $own = array_diff_key(self::read(self::ownFile()), array_fill_keys($routes, true));
        if (self::isProject()) {
            foreach (array_intersect($routes, array_keys(self::read(self::FRAMEWORK_FILE))) as $route) {
                $own[$route] = ['by' => self::BY_UNWATCHED, 'date' => date('Y-m-d'), 'reason' => $reason];
            }
        }
        return self::write($own);
    }

    /**
     * @param array<string,array<string,string>> $own
     * @return bool
     */
    private static function write(array $own): bool
    {
        if (self::broken() !== null) {
            return false;
        }
        //Lo de una ruta que ya no cita ningún capítulo sale; la de un módulo apagado aquí se queda.
        $own = array_intersect_key($own, self::chapters());
        ksort($own);
        $json = json_encode(['format' => self::FORMAT, 'screens' => (object) $own], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $path = self::root() . '/' . self::ownFile();
        //A un temporal y renombrar: una escritura a medias perdería todo lo apuntado.
        if ($json === false || @file_put_contents($path . '.tmp', $json . "\n") === false) {
            return false;
        }
        return rename($path . '.tmp', $path);
    }

    /**
     * @param string $file Relativo a la raíz.
     * @return array<string,array<string,string>>
     */
    private static function read(string $file): array
    {
        return self::decode($file) ?? [];
    }

    /**
     * @param string $file Relativo a la raíz.
     * @return array<string,array<string,string>>|null null si no está o no se entiende.
     */
    private static function decode(string $file): ?array
    {
        $read = json_decode((string) @file_get_contents(self::root() . '/' . $file), true);
        if (!is_array($read) || ($read['format'] ?? null) !== self::FORMAT || !is_array($read['screens'] ?? null)) {
            return null;
        }
        $screens = [];
        foreach ($read['screens'] as $route => $saved) {
            if (!is_array($saved) || array_filter($saved, 'is_string') !== $saved) {
                return null;
            }
            $screens[(string) $route] = $saved;
        }
        return $screens;
    }

    //──── Lo que cuenta de un archivo ──────────────────────────────────────────────────────────────

    /**
     * El contenido sin comentarios ni espacios que no cambian nada.
     *
     * @param string $file Solo su extensión.
     * @param string $code
     * @return string
     */
    public static function normalize(string $file, string $code): string
    {
        $code = str_replace(["\r\n", "\r"], "\n", $code);
        return match (strtolower(pathinfo($file, \PATHINFO_EXTENSION))) {
            'php' => self::normalizePhp($code),
            'js' => self::stripCode($code, true),
            'css', 'scss' => self::stripCode($code, false),
            default => $code,
        };
    }

    /**
     * Una vista: su PHP por tokens y su HTML, con los `<script>` y `<style>` como lo que son.
     *
     * @param string $code
     * @return string
     */
    private static function normalizePhp(string $code): string
    {
        //Cada trozo de PHP pasa a una marca para que un <script> partido por PHP se lea entero.
        $html = '';
        $chunks = [];
        $chunk = null;
        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->is(T_INLINE_HTML)) {
                $html .= $token->text;
                continue;
            }
            if ($token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO])) {
                $chunk = [trim($token->text)];
                continue;
            }
            if ($token->is(T_CLOSE_TAG)) {
                $html .= self::placeholder((array) $chunk, $chunks);
                $chunk = null;
                continue;
            }
            if (!$token->isIgnorable()) {
                $chunk[] = $token->text;
            }
        }
        $html .= self::placeholder((array) $chunk, $chunks);
        $parts = preg_split('#(<(script|style)\b[^>]*>)(.*?)(</\2\s*>)#is', $html, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $result = '';
        for ($i = 0; $i < count($parts); $i += 5) {
            $result .= self::stripHtml($parts[$i]);
            if (isset($parts[$i + 4])) {
                $result .= self::stripHtml($parts[$i + 1]) . self::stripCode($parts[$i + 3], strtolower($parts[$i + 2]) === 'script') . $parts[$i + 4];
            }
        }
        //Solo cuenta el PHP que queda: el de dentro de un comentario HTML se fue con él.
        return (string) preg_replace_callback('/\x01(\d+)\x02/', fn(array $match): string => "\n" . $chunks[(int) $match[1]] . "\n", $result);
    }

    /**
     * La marca de un bloque de PHP, que se guarda en $chunks. Uno solo con su apertura llevaba un comentario: no cuenta.
     *
     * @param string[] $tokens
     * @param string[] $chunks
     * @return string
     */
    private static function placeholder(array $tokens, array &$chunks): string
    {
        if (count($tokens) < 2) {
            return '';
        }
        $chunks[] = implode(' ', $tokens);
        return "\x01" . (count($chunks) - 1) . "\x02";
    }

    /**
     * @param string $html
     * @return string
     */
    private static function stripHtml(string $html): string
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
        $html = (string) preg_replace('/\s+/', ' ', $html);
        return (string) preg_replace('/ ?([<>\x01\x02]) ?/', '$1', $html);
    }

    /**
     * JavaScript, CSS o SCSS sin comentarios ni espacios fuera de sus cadenas; las cadenas, plantillas y expresiones
     * regulares, intactas.
     *
     * @param string $code
     * @param bool $js
     * @return string
     */
    private static function stripCode(string $code, bool $js): string
    {
        $out = '';
        $space = false;
        $length = strlen($code);
        for ($i = 0; $i < $length;) {
            $char = $code[$i];
            $two = substr($code, $i, 2);
            if ($two === '/*') {
                $end = strpos($code, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
                $space = $space || $js;
                continue;
            }
            //Un `//` de CSS dentro de url(…) sin comillas es la dirección, no un comentario.
            if ($two === '//' && ($js || preg_match('/url\([^)\s]*$/i', substr($out, -2000)) !== 1)) {
                $i += strcspn($code, "\n", $i);
                continue;
            }
            if (ctype_space($char)) {
                $i += strspn($code, " \t\n\f\v", $i);
                $space = true;
                continue;
            }
            if ($char === '"' || $char === "'" || ($js && $char === '`')) {
                $piece = substr($code, $i, self::stringEnd($code, $i, $length) - $i);
            } elseif ($js && $char === '/' && preg_match('#\G/(?:[^\n/\\\\\[]|\\\\.|\[(?:[^\]\n\\\\]|\\\\.)*\])+/#', $code, $regex, 0, $i) === 1
                && (preg_match('/(?:^|[(,=:\[!&|?{};+\-*%~^<>])$/', $out) === 1 || preg_match(self::JS_REGEX_WORDS, substr($out, -20)) === 1
                    //Tras un `)` puede ser una división. Si dentro hay lo que abriría un comentario, entra tal cual: contar de más, nunca de menos.
                    || preg_match('#/[/*]#', substr($regex[0], 1, -1)) === 1)) {
                $piece = $regex[0];
            } else {
                $piece = $char;
            }
            if ($space && $out !== '' && self::spaceCounts($out[-1], $piece[0], $js)) {
                $out .= ' ';
            }
            $space = false;
            $out .= $piece;
            $i += strlen($piece);
        }
        return $out;
    }

    /**
     * Si un espacio entre estos dos caracteres cambia lo que dice el código. En CSS, `a :hover` no es `a:hover`: cuenta salvo junto a
     * lo que ya separa.
     *
     * @param string $before
     * @param string $after
     * @param bool $js
     * @return bool
     */
    private static function spaceCounts(string $before, string $after, bool $js): bool
    {
        if (!$js) {
            return !str_contains('{};,>(:', $before) && !str_contains('{};,>)', $after);
        }
        $word = '/[\w$\x80-\xff]/';
        return (preg_match($word, $before) === 1 && preg_match($word, $after) === 1) || ($before === $after && str_contains('+-', $before));
    }

    /**
     * Dónde acaba la cadena o la plantilla que empieza en $start (la posición siguiente a su cierre).
     *
     * @param string $code
     * @param int $start
     * @param int $length
     * @return int
     */
    private static function stringEnd(string $code, int $start, int $length): int
    {
        $quote = $code[$start];
        for ($i = $start + 1; $i < $length; $i++) {
            if ($code[$i] === '\\') {
                $i++;
            } elseif ($code[$i] === $quote) {
                return $i + 1;
            } elseif ($quote !== '`' && $code[$i] === "\n") {
                return $i;
            } elseif ($quote === '`' && $code[$i] === '$' && ($code[$i + 1] ?? '') === '{') {
                $open = 1;
                for ($i += 2; $i < $length && $open > 0; $i++) {
                    if (str_contains('"\'`', $code[$i])) {
                        $i = self::stringEnd($code, $i, $length) - 1;
                    } else {
                        $open += $code[$i] === '{' ? 1 : ($code[$i] === '}' ? -1 : 0);
                    }
                }
                $i--;
            }
        }
        return $length;
    }
}
