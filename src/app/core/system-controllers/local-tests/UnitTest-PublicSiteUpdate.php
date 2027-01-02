<?php

//Recibir lo que devuelve el diseñador (PackageReader, SiteUpdater y public-site-update): abrir el zip, parar antes de tocar
//nada, importar, rehacer files/design/adaptado/ y decir qué cambió. Todo en un repositorio de juguete, en un temporal.
//@areas nucleo

use PiecesPHP\PublicSite\CheckLimits;
use PiecesPHP\PublicSite\Compiler;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\PackageReader;
use PiecesPHP\PublicSite\Repository;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteUpdater;
use PiecesPHP\Terminal\CliActions;
use Terminal\Distribution;
use Terminal\Tasks\PublicSiteImportTask;
use Terminal\Tasks\PublicSiteUpdateTask;
use Terminal\TestRun;

CliActions::make('unit-tests:public-site/update', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteUpdate] Recibir un diseño: abrirlo, comprobarlo, colocarlo y poner al día adaptado/\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? ' — ' . mb_substr($detail, 0, 1500) : ''));
        }
        return $condition;
    };
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $errorsOf = fn (array $result): array => array_values(array_filter($result['problems'], fn (array $p): bool => $p['level'] === 'error'));
    $says = fn (array $result, string $text): bool => str_contains($dump($result['problems']), $text);

    $root = rtrim((string) realpath(sys_get_temp_dir()), '/') . '/zz-site-update-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-recibido';
    $temporary = "{$root}/temporal";
    $repository = "{$root}/proyecto";
    $view = "{$repository}/src/app/view";
    $statics = "{$repository}/src/statics";
    $backups = "{$repository}/respaldos";
    $cache = "{$root}/cache";
    $design = "{$repository}/files/design";
    $adapted = "{$design}/adaptado";

    //Todo lo que hay bajo unas carpetas: rutas, contenidos y, en un enlace, su destino.
    $footprint = function (string ...$directories): string {
        $entries = [];
        foreach ($directories as $directory) {
            if (!is_dir($directory)) {
                $entries[] = "{$directory}: no está";
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item) {
                if ($item instanceof \SplFileInfo) {
                    $entries[] = $item->getPathname() . ($item->isLink() ? ' -> ' . readlink($item->getPathname()) : ($item->isDir() ? '/' : ' ' . hash_file('sha256', $item->getPathname())));
                }
            }
        }
        sort($entries, \SORT_STRING);
        return hash('sha256', implode("\n", $entries));
    };
    $all = fn (): string => $footprint($view, $statics, $backups, $design);
    $hidden = fn (): array => array_values(array_filter(scandir($design) ?: [], fn (string $name): bool => str_starts_with($name, '.') && trim($name, '.') !== ''));
    $temporaries = fn (): array => array_values(array_diff(is_dir($temporary) ? (scandir($temporary) ?: []) : [], ['.', '..']));
    $git = function (string $arguments) use ($repository): string {
        $output = [];
        $status = -1;
        exec('git -C ' . escapeshellarg($repository) . ' -c user.name=zz -c user.email=zz@example.test -c commit.gpgsign=false -c core.hooksPath=/dev/null -c core.excludesFile=/dev/null ' . $arguments . ' 2>&1', $output, $status); //RETORNO-IGNORADO: deciden el código de salida y la salida entera
        if ($status !== 0) {
            throw new \RuntimeException("git {$arguments}: " . implode(' ', $output));
        }
        return implode("\n", $output);
    };
    $commit = fn (): string => $git('add -A') . $git('commit -q --allow-empty -m zz');

    $page = fn (string $body, string $head = ''): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title>{$head}<script src=\".pcs/pcs.js\"></script></head>\n<body>\n{$body}\n</body>\n</html>\n";
    //menu incluye a logo; index y about, a menu; about pide base.css, que importa tema.css, que usa fondo.svg; zz-sola no
    //incluye ninguna parte y pide solo.css.
    $base = [
        'site/index.html' => $page('<pcs-part name="menu"></pcs-part><p>ZZ inicio</p><img src="assets/img/foto.svg" alt="">'),
        'site/about.html' => $page('<pcs-part name="menu"></pcs-part><p>ZZ sobre</p>', '<link rel="stylesheet" href="assets/css/base.css">'),
        'site/zz-sola.html' => $page('<p>ZZ sola</p>', '<link rel="stylesheet" href="assets/css/solo.css">'),
        'site/parts/menu.html' => "<nav><pcs-part name=\"logo\"></pcs-part></nav>\n",
        'site/parts/logo.html' => "<b>ZZ</b>\n",
        'site/assets/css/base.css' => "@import \"tema.css\";\np{color:red}\n",
        'site/assets/css/tema.css' => "body{background:url('../img/fondo.svg')}\n",
        'site/assets/css/solo.css' => "p{color:blue}\n",
        'site/assets/img/fondo.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"/>\n",
        'site/assets/img/foto.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"><g/></svg>\n",
        'DESIGN.md' => "# ZZ notas\n",
    ];
    $manifest = '{"name":"' . $site . '","formatVersion":' . MarkRules::formatVersion() . ',"files":{}}';
    //Una carpeta del diseñador: el sitio de partida con estos cambios (null quita el archivo).
    $folder = function (string $name, array $changes = [], bool $withManifest = true) use ($root, $base, $manifest): string {
        $files = array_merge($base, $withManifest ? ['pcs.json' => $manifest] : [], $changes);
        foreach (array_filter($files, is_string(...)) as $relative => $content) {
            SiteImporter::write("{$root}/paquetes/{$name}/{$relative}", $content);
        }
        return "{$root}/paquetes/{$name}";
    };
    //Un .zip con esas entradas, tal cual; con $before, lo que haga falta antes de cerrarlo.
    $zip = function (string $name, array $entries, ?callable $before = null) use ($root): string {
        SiteImporter::ensureDirectory("{$root}/zips");
        $file = "{$root}/zips/{$name}.zip";
        $archive = new \ZipArchive();
        if ($archive->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("no se pudo crear {$file}");
        }
        foreach ($entries as $entry => $content) {
            if (!(str_ends_with((string) $entry, '/') ? $archive->addEmptyDir((string) $entry) : $archive->addFromString((string) $entry, $content))) {
                throw new \RuntimeException("no se pudo añadir {$entry}");
            }
        }
        if ($before !== null) {
            $before($archive);
        }
        if (!$archive->close()) {
            throw new \RuntimeException("no se pudo cerrar {$file}");
        }
        return $file;
    };
    $zipOf = function (string $name, string $source, string $inside = '') use ($zip): string {
        $entries = [];
        foreach (\PiecesPHP\PublicSite\PublicSite::filesIn($source) as $relative) {
            $entries[$inside . $relative] = (string) file_get_contents("{$source}/{$relative}");
        }
        return $zip($name, $entries);
    };
    $updater = fn (string $package, ?string $name = null, ?string $kit = null): SiteUpdater => new SiteUpdater($package, $name, $repository, $view, $statics, $backups, $temporary, $kit, $cache);
    //Lo que hay en adaptado/ es lo instalado, byte a byte (páginas, partes, assets/ y DESIGN.md).
    $same = function () use ($view, $statics, $site, $adapted): bool {
        $ours = [];
        foreach ([["{$view}/{$site}/pages", ''], ["{$view}/{$site}/parts", 'parts/'], ["{$statics}/{$site}", 'assets/']] as [$from, $to]) {
            foreach (\PiecesPHP\PublicSite\PublicSite::filesIn($from) as $relative) {
                $ours["site/{$to}{$relative}"] = hash_file('sha256', "{$from}/{$relative}");
            }
        }
        if (is_file("{$view}/{$site}/DESIGN.md")) {
            $ours['DESIGN.md'] = hash_file('sha256', "{$view}/{$site}/DESIGN.md");
        }
        $theirs = [];
        foreach (\PiecesPHP\PublicSite\PublicSite::filesIn($adapted) as $relative) {
            if (preg_match('#^(pcs\.json$|site/(\.pcs|data)/)#', $relative) !== 1) {
                $theirs[$relative] = hash_file('sha256', "{$adapted}/{$relative}");
            }
        }
        ksort($ours);
        ksort($theirs);
        return $ours !== [] && $ours === $theirs;
    };

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    try {
        TestRun::dropGitEnvironment(); //RETORNO-IGNORADO: los nombres quitados no hacen falta
        SiteImporter::ensureDirectory($temporary);
        SiteImporter::ensureDirectory($view);
        SiteImporter::ensureDirectory($statics);
        TestRun::createToyRepository($repository);
        SiteImporter::write("{$repository}/.gitignore", "/respaldos/\n*.ignorado\n");
        $commit();

        echoTerminal('[1/11] Abrir el paquete: lo que vale y lo que no');
        $read = function (string $package, ?PackageReader $reader = null) use ($temporary): array {
            $reader ??= new PackageReader($temporary);
            $problem = $reader->open($package);
            $opened = $problem === null ? $reader->folder() : null;
            $files = $opened !== null ? \PiecesPHP\PublicSite\PublicSite::filesIn($opened) : [];
            $mode = $opened !== null && str_starts_with($opened, $temporary) ? fileperms($temporary . '/' . explode('/', substr($opened, strlen($temporary) + 1))[0]) & 0777 : null;
            return ['problem' => $problem, 'folder' => $opened, 'files' => $files, 'mode' => $mode, 'closed' => $reader->close()];
        };
        $html = $page('<p>ZZ</p>');
        $good = $read($zip('raiz', ['site/index.html' => $html, 'DESIGN.md' => 'zz']));
        $check($good['problem'] === null && $good['files'] === ['DESIGN.md', 'site/index.html'] && $good['mode'] === 0700 && $good['closed'] && $temporaries() === [], 'a1 con site/ en la raíz se abre en un temporal 0700, y al cerrar no queda nada', $dump($good));
        $mac = $read($zip('mac', ['Mi sitio/' => '', 'Mi sitio/.DS_Store' => 'x', "Mi sitio/Icon\r" => '', '__MACOSX/' . str_repeat('m', PackageReader::MAX_PATH_LENGTH) . '/._a.css' => 'x', 'Mi sitio/site/' => '', 'Mi sitio/site/index.html' => $html, 'Mi sitio/site/.pcs/pcs.js' => 'x', 'Mi sitio/site/assets/site/index.html' => $html, '__MACOSX/Mi sitio/site/index.html' => $html, '__MACOSX/Mi sitio/site/._index.html' => 'x']));
        $check($mac['problem'] === null && str_ends_with((string) $mac['folder'], '/Mi sitio') && $mac['files'] === ['site/.pcs/pcs.js', 'site/assets/site/index.html', 'site/index.html'], 'a2 un zip de Mac, con una carpeta por encima y otra site/ dentro de assets/: una sola site/, sin __MACOSX/ ni .DS_Store', $dump($mac));
        $reader = new PackageReader($temporary);
        $odd = $reader->open($zip('permisos', ['site/index.html' => $html], fn (\ZipArchive $archive): bool => $archive->setExternalAttributesName('site/index.html', \ZipArchive::OPSYS_UNIX, 0104111 << 16)));
        $mode = $odd === null ? (int) fileperms($reader->folder() . '/site/index.html') : 0;
        $check($odd === null && ($mode & 07111) === 0 && is_readable($reader->folder() . '/site/index.html') && $reader->close(), 'a3 los permisos que trae el zip no se aplican', $dump([$odd, decoct($mode)]));
        $lying = $zip('mentiroso', ['site/index.html' => $html, 'site/assets/a.css' => str_repeat('a', 50000)]);
        $bytes = (string) file_get_contents($lying);
        SiteImporter::write($lying, str_replace(pack('V', 50000), pack('V', 10), $bytes));
        $damaged = $zip('danado', ['site/index.html' => $html, 'site/assets/a.css' => 'zz-original'], fn (\ZipArchive $archive): bool => $archive->setCompressionName('site/assets/a.css', \ZipArchive::CM_STORE));
        SiteImporter::write($damaged, str_replace('zz-original', 'zz-cambiado', (string) file_get_contents($damaged)));
        $bad = [
            'sube' => [$zip('sube', ['site/index.html' => $html, '../fuera.txt' => 'x']), 'ruta que no se admite'],
            'sube por dentro' => [$zip('sube2', ['site/../../fuera.txt' => 'x', 'site/index.html' => $html]), 'ruta que no se admite'],
            'absoluta' => [$zip('absoluta', ['/zz-fuera.txt' => 'x', 'site/index.html' => $html]), 'ruta que no se admite'],
            'barra invertida' => [$zip('barra', ['site\\index.html' => $html]), 'ruta que no se admite'],
            'unidad' => [$zip('unidad', ['C:/zz.txt' => 'x', 'site/index.html' => $html]), 'ruta que no se admite'],
            'dos puntos' => [$zip('dospuntos', ['site/index.html' => $html, 'site/assets/a:b.css' => 'x']), 'ruta que no se admite'],
            'texto al revés' => [$zip('reves', ['site/index.html' => $html, "site/assets/foto\u{202E}gnp.js" => 'x']), 'ruta que no se admite'],
            'demasiado larga' => [$zip('larga', ['site/index.html' => $html, 'site/assets/' . str_repeat('a', PackageReader::MAX_PATH_LENGTH) => 'x']), 'demasiado larga'],
            'demasiado honda' => [$zip('honda', ['site/index.html' => $html, 'site/' . str_repeat('a/', PackageReader::MAX_PATH_DEPTH) . 'b.css' => 'x']), 'demasiadas carpetas'],
            'enlace' => [$zip('enlace', ['site/index.html' => $html, 'site/assets/zz' => '/etc/hostname'], fn (\ZipArchive $archive): bool => $archive->setExternalAttributesName('site/assets/zz', \ZipArchive::OPSYS_UNIX, 0120777 << 16)), 'enlace simbólico'],
            'dos site/' => [$zip('dos', ['a/site/index.html' => $html, 'b/site/index.html' => $html]), 'Trae 2 carpetas site/'],
            'ninguna site/' => [$zip('ninguna', ['web/index.html' => $html]), 'No trae ninguna carpeta site/'],
            'site/ sin páginas' => [$zip('vacia', ['site/assets/a.css' => 'x']), 'No trae ninguna carpeta site/'],
            'archivo y carpeta' => [$zip('choque', ['site/index.html' => $html, 'site/zz' => 'x', 'site/zz/a.css' => 'x']), 'no se puede leer'],
            'tamaño que miente' => [$lying, 'no tiene el tamaño que dice'],
            'contenido dañado' => [$damaged, 'no se puede leer'],
            'no es un zip' => [(function () use ($root): string {
                SiteImporter::write("{$root}/zips/falso.zip", 'no soy un zip');
                return "{$root}/zips/falso.zip";
            })(), 'No es un .zip'],
            'vacío' => [(function () use ($root): string {
                SiteImporter::write("{$root}/zips/vacio.zip", '');
                return "{$root}/zips/vacio.zip";
            })(), 'No es un .zip'],
            'no existe' => ["{$root}/zips/no-esta.zip", 'No encuentro ese paquete'],
        ];
        $wrong = [];
        foreach ($bad as $name => [$file, $text]) {
            $tried = $read($file);
            if ($tried['problem'] === null || !str_contains($dump($tried['problem']), $text) || str_contains($dump($tried['problem']), $root) || $temporaries() !== []) {
                $wrong[$name] = [$tried['problem'], $temporaries()];
            }
        }
        $check($wrong === [] && !file_exists("{$temporary}/fuera.txt") && !file_exists("{$root}/fuera.txt") && !file_exists('/zz-fuera.txt'), 'a4 ' . count($bad) . ' paquetes que no valen: cada uno con su motivo, sin rutas del servidor, sin escribir fuera y sin dejar temporales', $dump($wrong));
        //Fuera de local, un aviso de PHP no es una excepción: el mismo zip dañado se lee como false.
        set_error_handler(fn (): bool => true);
        $quiet = $read($damaged);
        restore_error_handler();
        $check(str_contains($dump($quiet['problem']), 'no se puede leer') && $temporaries() === [], 'a4b y el contenido dañado, igual sin excepciones de por medio', $dump($quiet));
        $many = $zip('muchos', ['site/index.html' => $html, 'site/assets/1.css' => 'x', 'site/assets/2.css' => 'x']);
        $nested = $zip('anidadas', ['site/index.html' => $html, 'site/assets/a/b/c/d/1.css' => 'x']);
        $check(str_contains($dump($read($nested, new PackageReader($temporary, 5))['problem']), 'más de 5 carpetas') && $read($nested, new PackageReader($temporary, 6))['problem'] === null, 'a4c las carpetas que una entrada crea sin decirlo también cuentan', $dump($temporaries()));
        $limits = [$read($many, new PackageReader($temporary, 2)), $read($many, new PackageReader($temporary, 3)), $read($many, new PackageReader($temporary, 5000, 100)), $read($many, new PackageReader($temporary, 5000, strlen($html) + 2))];
        $check(str_contains($dump($limits[0]['problem']), 'trae 3 entradas, y el tope es 2') && $limits[1]['problem'] === null && str_contains($dump($limits[2]['problem']), 'descomprimido pasa de') && $limits[3]['problem'] === null && $temporaries() === [], 'a5 los topes de archivos y de tamaño paran justo al pasarse', $dump($limits));
        $source = $folder('de-carpeta');
        $before = $footprint($source);
        $fromFolder = $read($source);
        $check($fromFolder['folder'] === $source && $footprint($source) === $before && $temporaries() === [], 'a6 una carpeta se lee donde está, y cerrarla no la toca', $dump($fromFolder));
        $inside = $read("{$source}/site");
        $check(str_contains($dump($inside['problem']), 'da la carpeta que la contiene'), 'a7 dar la propia site/ dice qué dar', $dump($inside));
        echoTerminal(' ');

        $must = fn (bool $did): bool => $did ?: throw new \RuntimeException('no se pudo preparar la prueba');
        echoTerminal('[2/11] La primera vez: ni sitio instalado ni files/design/');
        $first = $folder('primera');
        $before = $all();
        $tried = $updater($first)->run(true);
        $check($tried['ok'] && !$tried['placed'] && ($tried['changes']['first'] ?? false) && $tried['site'] === $site && $all() === $before && !is_dir($design), 'b1 check=yes: valdría, el nombre sale del paquete y no se escribe nada (ni files/design/)', $dump($tried));
        $done = $updater($zipOf('primera', $first, 'entrega/'))->run();
        $check($done['ok'] && $done['placed'] && $same() && $hidden() === [] && $temporaries() === [] && is_file("{$adapted}/site/.pcs/pcs.js"), 'b2 un zip: se coloca, adaptado/ nace igual que el sitio, con el lector del kit, y no quedan carpetas de trabajo', $dump($done['problems']) . $dump($hidden()));
        $commit();
        $again = $updater($first)->run(true);
        $check($again['ok'] && $again['changes'] !== null && !$again['changes']['first'] && array_merge($again['changes']['added'], $again['changes']['changed'], $again['changes']['removed'], $again['changes']['pages']) === [], 'b3 el mismo paquete otra vez: sin cambios', $dump($again));
        echoTerminal(' ');

        echoTerminal('[3/11] Una página quitada: ni el sitio ni adaptado/ cambian sin remove-pages=yes');
        $missing = $folder('sin-una', ['site/zz-sola.html' => null, 'site/assets/css/solo.css' => null, 'site/index.html' => $page('<pcs-part name="menu"></pcs-part><p>ZZ otro</p>')]);
        $before = $all();
        $stopped = $updater($missing)->run();
        $check(!$stopped['ok'] && !$stopped['placed'] && $says($stopped, 'site/zz-sola.html') && $says($stopped, 'remove-pages=yes') && count($errorsOf($stopped)) === 1, 'c1 se para, la nombra y dice cómo seguir', $dump($stopped['problems']));
        $check($all() === $before, 'c2 y no ha cambiado nada: ni el sitio, ni los respaldos, ni adaptado/');
        $checked = $updater($missing)->run(true);
        $check(!$checked['ok'] && $all() === $before && PublicSiteUpdateTask::report($checked, true) === 1, 'c3 check=yes también falla, y la orden sale con error', $dump($checked['problems']));
        $willing = $updater($missing)->run(true, true);
        $check($willing['ok'] && !$says($willing, 'remove-pages=yes') && in_array('site/zz-sola.html', $willing['changes']['removed'] ?? [], true) && $all() === $before, 'c3b check=yes remove-pages=yes: valdría, y no aconseja el argumento que ya lleva', $dump($willing['problems']));
        $accepted = $updater($missing)->run(false, true);
        $check($accepted['ok'] && $same() && !is_file("{$adapted}/site/zz-sola.html") && !is_file("{$view}/{$site}/pages/zz-sola.html") && in_array('site/zz-sola.html', $accepted['changes']['removed'] ?? [], true), 'c4 con remove-pages=yes desaparece de los dos sitios y se dice', $dump($accepted));
        $git('checkout -q -- .');
        $git('clean -fdq');
        echoTerminal(' ');

        echoTerminal('[4/11] Lo que falla a mitad');
        $changed = $folder('cambiado', ['site/index.html' => $page('<pcs-part name="menu"></pcs-part><p>ZZ cambiado</p>'), 'DESIGN.md' => "# ZZ notas nuevas\n"]);
        $before = $all();
        SiteImporter::midwayForTesting(fn () => throw new \RuntimeException('zz fallo a mitad'));
        $broken = $updater($changed)->run();
        SiteImporter::midwayForTesting(null);
        $check(!$broken['ok'] && !$broken['placed'] && $says($broken, 'No se pudo colocar el sitio') && $all() === $before, 'd1 la importación falla con el sitio anterior ya apartado: vuelve y adaptado/ no se ha tocado', $dump($broken['problems']));
        foreach (['export' => 'd2', 'aside' => 'd3', 'place' => 'd4'] as $step => $id) {
            $before = $footprint($design);
            SiteUpdater::stepForTesting(function (string $current) use ($step): void {
                if ($current === $step) {
                    throw new \RuntimeException("zz fallo en {$step}");
                }
            });
            $partial = $updater($changed)->run();
            SiteUpdater::stepForTesting(null);
            $check(!$partial['ok'] && $partial['placed'] && $footprint($design) === $before && $says($partial, 'El sitio ya está colocado') && $says($partial, 'sigue como estaba') && $says($partial, "zz fallo en {$step}") && PublicSiteUpdateTask::report($partial, false) === 1, "{$id} el último paso falla en «{$step}»: adaptado/ queda como estaba, se dice y sale con error", $dump($partial));
        }
        $before = $footprint($design);
        SiteUpdater::stepForTesting(function (string $current) use ($adapted): void {
            if ($current === 'export') {
                SiteImporter::write("{$adapted}/zz-a-mitad.txt", 'zz');
            }
        });
        $raced = $updater($changed)->run();
        SiteUpdater::stepForTesting(null);
        $kept = is_file("{$adapted}/zz-a-mitad.txt");
        $must(@unlink("{$adapted}/zz-a-mitad.txt") || !$kept);
        $check(!$raced['ok'] && $raced['placed'] && $kept && $says($raced, 'alguien cambió esa carpeta') && $footprint($design) === $before, 'd4b lo que alguien guarda en adaptado/ mientras corre la orden no se pierde', $dump($raced['problems']));
        SiteImporter::write("{$cache}/{$site}/page-zz-" . str_repeat('0', 24) . '.json', 'zz');
        $must(chmod("{$cache}/{$site}", 0555));
        $cached = $updater($changed)->run();
        $must(chmod("{$cache}/{$site}", 0755));
        $check($cached['ok'] && $cached['placed'] && $same() && $says($cached, 'No se pudo vaciar la caché') && $says($cached, "{$cache}/{$site}") && $errorsOf($cached) === [], 'd4c una caché que no se puede vaciar es un aviso que dice cuál, y la orden termina', $dump($cached['problems']));
        $git('checkout -q -- .');
        $noKit = $updater($changed, null, "{$root}/kit-que-no-esta")->run();
        $check(!$noKit['ok'] && $noKit['placed'] && $says($noKit, 'Faltan piezas del kit'), 'd5 si falla la exportación, dice por qué', $dump($noKit['problems']));
        $finished = $updater($changed)->run();
        $check($finished['ok'] && $same() && str_contains((string) file_get_contents("{$adapted}/site/index.html"), 'ZZ cambiado') && $hidden() === [], 'd6 repetir la orden con el mismo paquete lo termina', $dump($finished['problems']));
        $commit();
        echoTerminal(' ');

        echoTerminal('[5/11] El proceso muere a mitad del último paso (SIGKILL)');
        $die = function (string $step, string $package) use ($updater): bool {
            $child = pcntl_fork();
            if ($child === 0) {
                SiteUpdater::stepForTesting(function (string $current) use ($step): void {
                    if ($current === $step) {
                        posix_kill(posix_getpid(), SIGKILL); //RETORNO-IGNORADO: si no muere, lo nota el padre
                    }
                });
                ob_start();
                $updater($package)->run(); //RETORNO-IGNORADO: el proceso muere dentro
                posix_kill(posix_getpid(), SIGTERM); //RETORNO-IGNORADO: no llegó al paso; el padre lo ve por la señal
            }
            $status = 0;
            return $child > 0 && pcntl_waitpid($child, $status) === $child && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL;
        };
        $number = 0;
        foreach (['export' => true, 'aside' => true, 'place' => false] as $step => $isThere) {
            $number++;
            $package = $folder("muere-{$step}", ['site/index.html' => $page("<p>ZZ muere {$step}</p>")]);
            $old = $footprint($adapted);
            $died = $die($step, $package);
            $left = $hidden();
            $check($died && is_dir($adapted) === $isThere && ($isThere ? $footprint($adapted) === $old : $left !== []), "e{$number} muere en «{$step}»: adaptado/ " . ($isThere ? 'sigue como estaba' : 'está apartada, entera'), $dump([$died, $left]));
            if ($step === 'place') {
                $tree = $footprint($repository);
                $looked = $updater($package)->run(true);
                $check($looked['ok'] && $says($looked, 'la orden de verdad la devolverá') && $says($looked, 'no se puede saber si tenía algo sin commitear') && $footprint($repository) === $tree, 'e3b con check=yes solo lo avisa: el árbol queda igual, también lo que dejó la orden muerta', $dump($looked['problems']));
                $itself = $updater('files/design/adaptado')->run(true);
                $other = $updater($folder('de-otro', ['pcs.json' => str_replace($site, 'zz-otro', $manifest)]))->run(true);
                $check($itself['ok'] && !$other['ok'] && $says($other, 'es el sitio') && $footprint($repository) === $tree, 'e3b2 y comprueba lo mismo que la de verdad: la lee donde quedó apartada', $dump([$itself['problems'], $other['problems']]));
                $check($die($step, $package) && !is_dir($adapted), 'e3c y si vuelve a morir ahí');
            }
            $recovered = $updater($package)->run();
            $check($recovered['ok'] && ($step !== 'place' || $says($recovered, 'se ha devuelto')) && $same() && $hidden() === [] && str_contains((string) file_get_contents("{$adapted}/site/index.html"), "ZZ muere {$step}"), "e{$number}d repetir la orden lo termina y no deja carpetas de trabajo", $dump($recovered['problems']) . $dump($hidden()));
            $commit();
        }
        $interrupted = function (bool $midway, string $package) use ($updater): bool {
            $child = pcntl_fork();
            if ($child === 0) {
                $interrupt = function (): void {
                    posix_kill(posix_getpid(), SIGINT); //RETORNO-IGNORADO: si no llega, lo nota el padre
                };
                if ($midway) {
                    SiteImporter::midwayForTesting($interrupt);
                } else {
                    SiteUpdater::stepForTesting(fn (string $current) => $current === 'place' ? $interrupt() : null);
                }
                $updater($package)->run(); //RETORNO-IGNORADO: el proceso muere dentro
                posix_kill(posix_getpid(), SIGKILL); //RETORNO-IGNORADO: la señal no lo paró; el padre lo ve
            }
            $status = 0;
            return $child > 0 && pcntl_waitpid($child, $status) === $child && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGINT;
        };
        $package = $folder('ctrl-c', ['site/index.html' => $page('<p>ZZ ctrl-c</p>'), 'site/assets/css/solo.css' => "p{color:navy}\n"]);
        $stopped = $interrupted(true, $package);
        $check($stopped && is_file("{$view}/{$site}/pcs.json") && str_contains((string) file_get_contents("{$view}/{$site}/pages/index.html"), 'ZZ ctrl-c') && str_contains((string) @file_get_contents("{$statics}/{$site}/css/solo.css"), 'navy'), 'e6 un Ctrl+C a mitad de colocar espera: el sitio queda entero', $dump($stopped));
        $stopped = $interrupted(false, $package);
        $check($stopped && is_dir($adapted) && $same(), 'e7 y a mitad de poner adaptado/, también', $dump([$stopped, $hidden()]));
        $commit();
        $must($updater($package)->run()['ok'] && $hidden() === []);
        $commit();
        $opened = $zip('senal', ['site/index.html' => $page('<p>ZZ</p>')]);
        $stoppedWith = function (int $signal) use ($opened, $temporary): bool {
            $child = pcntl_fork();
            if ($child === 0) {
                $reader = new PackageReader($temporary);
                $isOpen = $reader->open($opened) === null && is_file($reader->folder() . '/site/index.html');
                posix_kill(posix_getpid(), $isOpen ? $signal : SIGUSR1); //RETORNO-IGNORADO: si no llega, lo nota el padre
                posix_kill(posix_getpid(), SIGKILL); //RETORNO-IGNORADO: la señal no lo paró; el padre lo ve
            }
            $status = 0;
            return $child > 0 && pcntl_waitpid($child, $status) === $child && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === $signal;
        };
        $left = [];
        foreach (['SIGINT' => SIGINT, 'SIGTERM' => SIGTERM] as $name => $signal) {
            $left[$name] = [$stoppedWith($signal), $temporaries()];
        }
        $check($left === array_fill_keys(['SIGINT', 'SIGTERM'], [true, []]), 'e8 GUARDA: una señal con el paquete abierto borra su temporal, y el proceso muere por esa señal', $dump($left));
        $reader = new PackageReader($temporary);
        $isWatched = $reader->open($opened) === null && pcntl_signal_get_handler(SIGTERM) !== SIG_DFL;
        $check($isWatched && $reader->close() && pcntl_signal_get_handler(SIGTERM) === SIG_DFL && !pcntl_async_signals(), 'e8b al cerrar el paquete, las señales vuelven a como estaban');
        $child = pcntl_fork();
        if ($child === 0) {
            //Como lo deja nohup: la señal ignorada antes de arrancar, y sin terminal.
            pcntl_signal(SIGHUP, SIG_IGN);
            $code = 'require $argv[1] . "/app/classes/PiecesPHP/PublicSite/SiteImporter.php"; require $argv[1] . "/app/classes/PiecesPHP/PublicSite/PackageReader.php"; $d = PiecesPHP\\PublicSite\\PackageReader::temporaryDirectory($argv[2]); posix_kill(getmypid(), SIGHUP); exit(is_dir($d) ? 0 : 3);';
            $process = proc_open([\PHP_BINARY, '-d', 'memory_limit=256M', '-r', $code, '--', rtrim(basepath(), '/'), $temporary], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $code = is_resource($process) ? proc_close($process) : 9;
            posix_kill(posix_getpid(), $code === 0 ? SIGUSR1 : SIGKILL); //RETORNO-IGNORADO: el padre lo ve por la señal
        }
        $status = 0;
        $check($child > 0 && pcntl_waitpid($child, $status) === $child && pcntl_wtermsig($status) === SIGUSR1 && $temporaries() === [], 'e8d GUARDA: lanzada con nohup, cerrar la terminal no la corta', $dump([$status, $temporaries()]));
        $reader = new PackageReader($temporary);
        $isOpen = $reader->open($opened) === null;
        $child = pcntl_fork();
        if ($child === 0) {
            $reader->close(); //RETORNO-IGNORADO: lo comprueba el padre
            posix_kill(posix_getpid(), SIGKILL); //RETORNO-IGNORADO: sin exit(): correría los cierres de la suite
        }
        $check($isOpen && pcntl_waitpid($child, $status) === $child && is_file($reader->folder() . '/site/index.html') && $reader->close(), 'e8e GUARDA: un hijo que termina no borra el temporal de su padre');
        $own = fn () => null;
        $isOpen = $reader->open($opened) === null;
        pcntl_signal(SIGTERM, $own); //RETORNO-IGNORADO: lo comprueba la línea siguiente
        $check($isOpen && $reader->close() && pcntl_signal_get_handler(SIGTERM) === $own && pcntl_signal(SIGTERM, SIG_DFL), 'e8f GUARDA: el manejador que otro puso con el paquete abierto se queda');
        $killed = $stoppedWith(SIGKILL);
        $rest = $temporaries();
        $again = (new PackageReader($temporary))->open($opened);
        $check($killed && count($rest) === 1 && $again === null && PackageReader::removeTemporary("{$temporary}/" . basename((string) $rest[0])) && $temporaries() === [], 'e8c con SIGKILL queda, y no estorba a la apertura siguiente', $dump([$rest, $again]));
        $died = $die('delete', $folder('muere-delete', ['site/index.html' => $page('<p>ZZ muere delete</p>')]));
        $check($died && $same() && count($hidden()) === 1, 'e4 muere con la nueva ya en su sitio: adaptado/ es la nueva y la vieja queda al lado', $dump($hidden()));
        $git('add files/design/adaptado src');
        $git('commit -q -m zz');
        //Una carpeta de otra persona con un nombre parecido no es de la orden.
        SiteImporter::write("{$design}/.adaptado.pcs-anterior-mia/zz.txt", 'zz');
        $next = $updater($first)->run();
        $check($next['ok'] && $same() && $hidden() === ['.adaptado.pcs-anterior-mia'], 'e5 la orden siguiente borra esa, y no una de nombre parecido', $dump($next['problems']) . $dump($hidden()));
        SiteImporter::removeTree("{$design}/.adaptado.pcs-anterior-mia"); //RETORNO-IGNORADO: si queda, lo dicen los casos siguientes
        $commit();
        echoTerminal(' ');

        echoTerminal('[6/11] Lo que está sin commitear, y adaptado/ como paquete');
        SiteImporter::write("{$adapted}/site/about.html", $page('<p>ZZ a mano</p>'));
        SiteImporter::write("{$adapted}/zz.ignorado", 'zz');
        SiteImporter::write("{$adapted}/.DS_Store", 'zz');
        $before = $all();
        $dirty = $updater($changed)->run();
        $check(!$dirty['placed'] && $says($dirty, 'cambios sin commitear') && $says($dirty, 'adaptado/site/about.html') && $says($dirty, 'adaptado/zz.ignorado') && !$says($dirty, 'DS_Store') && $says($dirty, 'bin/cli public-site-update package=files/design/adaptado') && $all() === $before && !$updater($changed)->run(true)['ok'], 'f1 un cambio y un archivo ignorado en adaptado/ paran la orden (también con check=yes) y se nombran; un .DS_Store no', $dump($dirty['problems']));
        $own = $updater('files/design/adaptado')->run();
        $check(!$own['placed'] && $says($own, 'no son parte del sitio') && $says($own, 'zz.ignorado') && !$says($own, 'about.html') && $all() === $before, 'f2 con la propia adaptado/ como paquete solo para lo que se perdería: lo que no es del sitio', $dump($own['problems']));
        $must(unlink("{$adapted}/zz.ignorado"));
        SiteImporter::write("{$adapted}/site/.pcs/pcs.js", '// viejo');
        $own = $updater('files/design/adaptado')->run();
        $check($own['ok'] && ($own['changes']['pages'] ?? []) === ['about'] && $same() && str_contains((string) file_get_contents("{$adapted}/site/about.html"), 'ZZ a mano') && hash_file('sha256', "{$adapted}/site/.pcs/pcs.js") === DesignerKit::readerHashes()['pcs.js'] && !$says($own, SiteImporter::OLD_KIT_MESSAGE), 'f3 y sin eso, se recibe sin estar commiteada: su cambio llega al sitio y el lector queda el vigente', $dump($own));
        $commit();
        SiteImporter::write("{$adapted}/site/data/mis-notas.js", '// mías');
        SiteImporter::write("{$adapted}/site/.pcs/mio.js", '// mío');
        $before = $all();
        $mine = $updater('files/design/adaptado')->run();
        $check(!$mine['placed'] && $says($mine, 'site/data/mis-notas.js') && $says($mine, 'site/.pcs/mio.js') && $all() === $before, 'f3b en site/data/ y site/.pcs/ solo vuelve lo que se genera: lo de una persona para la orden', $dump($mine['problems']));
        $must(unlink("{$adapted}/site/data/mis-notas.js") && unlink("{$adapted}/site/.pcs/mio.js"));
        SiteUpdater::stepForTesting(function (string $current) use ($adapted, $page): void {
            if ($current === 'export') {
                SiteImporter::write("{$adapted}/site/about.html", $page('<p>ZZ mientras corre</p>'));
            }
        });
        $during = $updater('files/design/adaptado')->run();
        SiteUpdater::stepForTesting(null);
        $check(!$during['ok'] && $says($during, 'alguien cambió esa carpeta') && str_contains((string) file_get_contents("{$adapted}/site/about.html"), 'ZZ mientras corre'), 'f3c con adaptado/ como paquete, una página guardada mientras corre la orden tampoco se pierde', $dump($during['problems']));
        $git('checkout -q -- .');

        SiteImporter::write("{$view}/{$site}/pages/about.html", $page('<p>ZZ retoque del sitio</p>'));
        SiteImporter::write("{$view}/{$site}/nota.txt", 'zz');
        SiteImporter::write("{$statics}/{$site}/css/solo.css", $base['site/assets/css/solo.css'] . 'a{color:red}');
        $looked = $updater($changed)->run(true);
        SiteUpdater::stepForTesting(fn (string $current) => $current === 'export' ? throw new \RuntimeException('zz') : null);
        $placed = $updater($changed)->run();
        SiteUpdater::stepForTesting(null);
        $kept = is_file("{$placed['backup']}/view/nota.txt");
        $repeated = $updater($changed)->run();
        $lines = fn (array $result): array => array_values(array_filter($result['problems'], fn (array $p): bool => str_contains($p['message'], 'El sitio instalado tiene cambios sin commitear')));
        $named = $lines($looked)[0]['message'] ?? '';
        $check($looked['ok'] && str_contains($named, "src/app/view/{$site}/pages/about.html") && str_contains($named, "src/app/view/{$site}/nota.txt") && str_contains($named, "src/statics/{$site}/css/solo.css") && !str_contains($named, 'pcs.json') && !str_contains($named, 'index.html') && $lines($placed) === $lines($looked) && $placed['placed'] && $kept, 'f6 lo retocado en el sitio instalado sin commitear es un aviso con sus nombres, también con check=yes, y queda en el respaldo', $dump([$looked['problems'], $placed['problems']]));
        $check($repeated['ok'] && $lines($repeated) === [], 'f6b y no sale al repetir tras un fallo del último paso', $dump($repeated['problems']));
        $commit();
        $before = $all();
        $wrong = [];
        foreach (["{$view}/{$site}", "{$statics}/{$site}", $view, $statics, $backups, $design] as $directory) {
            $mode = fileperms($directory) & 07777;
            $must(chmod($directory, 0555));
            $tries = [$updater($first)->run(true), $updater($first)->run()];
            $must(chmod($directory, $mode));
            foreach ($tries as $tried) {
                if ($tried['ok'] || $tried['placed'] || !$says($tried, 'no puede escribir') || !$says($tried, substr($directory, strlen($repository) + 1) . '/')) {
                    $wrong[$directory] = $tried['problems'];
                }
            }
        }
        $check($wrong === [] && $all() === $before, 'f7 una carpeta donde no se puede escribir para la orden antes de tocar nada, también con check=yes', $dump($wrong));
        $must(chmod("{$adapted}/site/assets/img", 0555));
        $stuck = $updater($folder('no-se-borra', ['site/index.html' => $page('<p>ZZ no se borra</p>')]))->run();
        $left = $hidden();
        foreach ($left as $name) {
            $must(chmod("{$design}/{$name}/site/assets/img", 0755));
        }
        $check($stuck['ok'] && $same() && count($left) === 1 && str_starts_with($left[0], SiteUpdater::DELETING_PREFIX) && $says($stuck, 'No se pudo borrar una carpeta de trabajo'), 'f8 una vieja que no se deja borrar es un aviso y ya no se llama «anterior»: nadie la devolverá a medias', $dump([$left, $stuck['problems']]));
        $git('add files/design/adaptado src');
        $git('commit -q -m zz');
        $must($updater($changed)->run()['ok'] && $hidden() === []);
        $commit();
        $notRepository = "{$root}/servidor";
        SiteImporter::ensureDirectory($notRepository);
        $server = (new SiteUpdater($changed, null, $notRepository, $view, $statics, $backups, $temporary))->run();
        $check(!$server['placed'] && $says($server, 'es del equipo de desarrollo') && $temporaries() === [], 'f4 sin repositorio se para y dice que es una orden del equipo de desarrollo', $dump($server['problems']));
        $limit = str_repeat('a', MarkRules::PAGE_MAX_BYTES + 1);
        $tree = $footprint($repository);
        $heavy = [];
        foreach (['site/about.html', 'site/parts/menu.html', 'site/assets/zz.HTM'] as $file) {
            $result = $updater($zipOf('pesada-' . count($heavy), $folder('pesada-' . count($heavy), [$file => $limit])))->run(true);
            $errors = array_values(array_filter($result['problems'], fn (array $p): bool => $p['level'] === 'error'));
            $heavy[] = !$result['ok'] && count($errors) === 1 && $errors[0]['file'] === $file && $errors[0]['message'] === 'Esta página pasa de 2 MB.';
        }
        $check($heavy === [true, true, true] && $footprint($repository) === $tree, 'f4d una página de más de 2 MB para la orden sin mirar nada más, en cualquier carpeta de site/ y se escriba como se escriba', $dump($heavy));
        $huge = $folder('manifiesto-enorme', ['pcs.json' => '{"name":"' . $site . '","x":"' . str_repeat('a', SiteImporter::MANIFEST_MAX_BYTES) . '"}']);
        $tooBig = [$updater($zipOf('manifiesto-enorme', $huge))->run(true), $updater($huge, $site)->run(), ['problems' => (new SiteImporter($huge, $site, $view, $statics, $backups, null, $cache))->check()]];
        $check(array_map(fn (array $result): array => array_column($errorsOf($result), 'message'), $tooBig) === array_fill(0, 3, ['pcs.json pasa de 5 MB: no es el que hace el kit.']) && !$says($tooBig[0], 'No se sabe qué sitio es'), 'f4e un pcs.json enorme no se lee: un solo error, al recibir y al importar', $dump($tooBig));
        //Sin site= ni adaptado/, el nombre saldría de ese pcs.json: el error es el suyo, no que no se sabe qué sitio es.
        $must(rename($adapted, "{$root}/apartada"));
        $nameless = $updater($huge)->run(true);
        $must(rename("{$root}/apartada", $adapted));
        $check(array_column($errorsOf($nameless), 'message') === ['pcs.json pasa de 5 MB: no es el que hace el kit.'], 'f4e2 y sin otro sitio de donde sacar el nombre, el mismo error', $dump($nameless['problems']));
        $atOpen = null;
        SiteUpdater::stepForTesting(function (string $current) use (&$atOpen): void {
            $atOpen = $current === 'open' ? ini_get('memory_limit') : $atOpen;
        });
        $memory = ini_get('memory_limit');
        $must(ini_set('memory_limit', '-1') !== false);
        $updater($changed)->run(true); //RETORNO-IGNORADO: aquí solo importa el tope que había al abrir
        $must(ini_set('memory_limit', (string) $memory) !== false);
        SiteUpdater::stepForTesting(null);
        $check($atOpen === CheckLimits::MEMORY, 'f4f los topes están puestos antes de abrir el paquete', $dump($atOpen));
        //Sin memoria, el analizador avisa y devuelve false; en local, el aviso es una excepción.
        $tree = $footprint($repository);
        $starved = [];
        foreach ([fn (string $html): bool => false, fn (string $html): never => throw new \ErrorException('Out of memory')] as $parser) {
            Compiler::parserForTesting($parser);
            $result = $updater($changed)->run();
            Compiler::parserForTesting(null);
            $starved[] = !$result['ok'] && !$result['placed'] && $says($result, 'demasiada memoria') && $says($result, 'No se ha tocado nada');
        }
        $check($starved === [true, true] && $footprint($repository) === $tree, 'f4g una página que deja sin memoria al analizador para la orden, sin colocar nada: no se da por buena sin mirarla', $dump($starved));
        $check(Repository::run($repository, ['archive', 'HEAD', 'files/design']) !== null && Repository::run($repository, ['archive', "--remote={$repository}", 'HEAD', 'files/design']) === null, 'f4b ninguna pregunta a git puede salir a un remoto');
        $limits = fn (): array => [ini_get('memory_limit'), ini_get('max_execution_time')];
        $outside = $limits();
        $inside = null;
        SiteUpdater::stepForTesting(function (string $current) use (&$inside, $limits): void {
            $inside = $current === 'export' ? $limits() : $inside;
        });
        $limited = $updater($folder('topes', ['site/index.html' => $page('<p>ZZ topes</p>')]))->run();
        SiteUpdater::stepForTesting(null);
        $commit();
        $check($limited['ok'] && $inside === [$outside[0], '0'] && $limits() === $outside, 'f4c los topes son solo de la comprobación: colocar no se corta, y al terminar quedan los de antes', $dump([$outside, $inside, $limits()]));
        $lock = fopen($repository, 'r');
        $must($lock !== false && flock($lock, \LOCK_EX));
        $busy = $updater($changed)->run();
        $must($lock !== false && fclose($lock));
        $check(!$busy['placed'] && $says($busy, 'Ya hay otra orden'), 'f5 con otra orden en marcha se para', $dump($busy['problems']));
        echoTerminal(' ');

        echoTerminal('[7/11] Qué cambió y a qué páginas afecta');
        SiteImporter::removeTree($adapted); //RETORNO-IGNORADO: si queda, lo dice g0
        $restored = $updater($first)->run();
        $commit();
        $check($restored['ok'] && $same(), 'g0 con adaptado/ borrada a mano no hay nada que perder: la orden la rehace', $dump($restored['problems']));
        $changesOf = fn (string $name, array $changes): array => $updater($folder($name, $changes))->run(true)['changes'] ?? throw new \RuntimeException("«{$name}» no llegó a comparar");
        $part = $changesOf('parte', ['site/parts/logo.html' => "<b>ZZ nuevo</b>\n"]);
        $check($part['changed'] === ['site/parts/logo.html'] && $part['pages'] === ['about', 'index'] && !$part['allPages'], 'g1 una parte que incluye otra parte: las páginas de las dos', $dump($part));
        $sheet = $changesOf('fondo', ['site/assets/img/fondo.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"><a/></svg>\n"]);
        $check($sheet['pages'] === ['about'], 'g2 una imagen que pide una hoja que importa otra: la página que carga la primera', $dump($sheet));
        $theme = $changesOf('tema', ['site/assets/css/tema.css' => "body{margin:0;background:url('../img/fondo.svg')}\n"]);
        $check($theme['pages'] === ['about'], 'g3 una hoja que otra importa', $dump($theme));
        $photo = $changesOf('foto', ['site/assets/img/foto.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"/>\n", 'site/assets/img/nueva.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"/>\n"]);
        $check($photo['pages'] === ['index'] && $photo['added'] === ['site/assets/img/nueva.svg'] && $photo['changed'] === ['site/assets/img/foto.svg'], 'g4 una imagen de una página, y una nueva que nadie pide', $dump($photo));
        $every = $changesOf('todas', ['site/parts/menu.html' => "<nav>ZZ</nav>\n", 'site/assets/css/solo.css' => "p{color:green}\n"]);
        $shown = PublicSiteUpdateTask::describeChanges($every, $site, false);
        $none = PublicSiteUpdateTask::describeChanges($changesOf('igual', []), $site, false);
        $check($every['allPages'] && end($shown) === '  Páginas afectadas: todas las páginas (3).' && $none === ['Sin cambios en el diseño: es igual que el sitio instalado. Los archivos que pone el proyecto no se cuentan.'], 'g5 si son todas, dice «todas las páginas»; si no cambia nada, lo dice', $dump([$shown, $none]));
        $windows = $changesOf('windows', ['site/assets/css/solo.css' => "p{color:blue}\r\n"]);
        $check($windows['changed'] === [], 'g6 un cambio solo de saltos de línea no cuenta, como en git', $dump($windows));
        $integration = "{$repository}/integracion.js";
        $starter = "{$repository}/pieza.html";
        SiteImporter::write($integration, "/* zz */\n");
        SiteImporter::write($starter, "<i>ZZ pieza</i>\n");
        SiteContract::requireFile('assets/js/integracion.js', '', $integration);
        SiteContract::starterFile('parts/pieza.html', $starter);
        $withProject = ['site/assets/js/integracion.js' => "/* zz */\n", 'site/parts/pieza.html' => "<i>ZZ pieza</i>\n"];
        $ours = $changesOf('integracion', $withProject);
        $theirs = $changesOf('pieza', array_merge($withProject, ['site/parts/pieza.html' => "<i>ZZ del diseñador</i>\n"]));
        SiteContract::swapForTesting([]); //RETORNO-IGNORADO: el contrato de esta prueba no se guarda
        SiteContract::swapFilesForTesting(null); //RETORNO-IGNORADO: ídem
        $check(($ours['added'] ?? null) === [] && $ours['changed'] === [] && ($theirs['added'] ?? null) === ['site/parts/pieza.html'], 'g7 los archivos que pone el proyecto no salen como cambio del diseñador; una pieza de partida que él cambió, sí', $dump([$ours, $theirs]));
        echoTerminal(' ');

        echoTerminal('[8/11] El nombre del sitio, el contrato, el kit y las notas');
        $only = $folder('solo-site', ['DESIGN.md' => null, 'site/index.html' => $page('<p>ZZ solo site</p>')], false);
        $onlyDone = $updater($only)->run();
        $check($onlyDone['ok'] && $onlyDone['site'] === $site && $same() && file_get_contents("{$adapted}/DESIGN.md") === $base['DESIGN.md'] && !in_array('DESIGN.md', $onlyDone['changes']['removed'] ?? [], true), 'h1 solo site/: el nombre sale de adaptado/, y DESIGN.md se conserva en los dos sitios sin contar como cambio', $dump($onlyDone));
        $commit();
        //Las notas pueden nombrar un archivo de su asistente: la exportación las exime del rastro, y la comprobación también.
        $otherNotes = '# ZZ otras: AGE' . "NTS.md\n";
        $notes = $updater($folder('notas', ['DESIGN.md' => $otherNotes], false))->run();
        $check($notes['ok'] && in_array('DESIGN.md', $notes['changes']['changed'] ?? [], true) && file_get_contents("{$view}/{$site}/DESIGN.md") === $otherNotes && $same(), 'h2 un DESIGN.md devuelto junto a site/ llega al sitio y a adaptado/', $dump($notes));
        $commit();
        $other = $folder('otro', ['pcs.json' => str_replace($site, 'zz-otro', $manifest)]);
        $before = $all();
        $mismatch = $updater($other)->run();
        $check(!$mismatch['placed'] && $says($mismatch, '«zz-otro»') && $says($mismatch, "site={$site}") && $all() === $before, 'h3 un paquete de otro sitio, sin site=: se para y nombra los dos', $dump($mismatch['problems']));
        $forced = $updater($other, $site)->run();
        $check(!$forced['placed'] && $says($forced, 'cambio de contrato') && $all() === $before, 'h4 y con el site= de este, lo para el contrato', $dump($forced['problems']));
        $explicit = $updater($other, 'zz-otro')->run(true);
        $check($explicit['ok'] && $says($explicit, SiteUpdater::OTHER_SITE_MESSAGE), 'h5 con el site= del otro, avisa de que adaptado/ cambiará de sitio', $dump($explicit['problems']));
        $nameless = (new SiteUpdater($only, null, $repository, "{$root}/nada", "{$root}/nada", $backups, $temporary));
        $must(rename($adapted, "{$root}/apartada"));
        $unknown = $nameless->run();
        $must(rename("{$root}/apartada", $adapted));
        $check(\PiecesPHP\PublicSite\PublicSite::activeSite() !== null || (!$unknown['placed'] && $says($unknown, 'No se sabe qué sitio es') && $says($unknown, 'site=<nombre>')), 'h6 sin pcs.json, sin adaptado/ y sin sitio activo: pide site=', $dump($unknown['problems']));

        //El paquete entero, como lo recibe el diseñador, devuelto tras cambiar una regla del kit.
        SiteImporter::write("{$design}/PROJECT.md", "# ZZ\n\n## Pendientes conocidos\n\nNinguno.\n");
        $commit();
        $export = (new SiteExporter($site, "{$root}/entregado", false, null, "{$view}/{$site}", "{$statics}/{$site}", null, null, $repository))->export();
        $fresh = $updater("{$root}/entregado")->run(true);
        $check($export['ok'] && $fresh['ok'] && !$says($fresh, SiteImporter::OLD_KIT_MESSAGE) && ($fresh['changes']['changed'] ?? null) === [], 'h7 el paquete recién exportado vuelve sin cambios y sin aviso de kit viejo', $dump([$export['problems'], $fresh]));
        $rules = "{$root}/entregado/site/.pcs/rules.json";
        SiteImporter::write($rules, str_replace('"formatVersion"', '"zzVieja": true, "formatVersion"', (string) file_get_contents($rules)));
        $returned = json_decode((string) file_get_contents("{$root}/entregado/pcs.json"), true);
        $returned['protected']['site/.pcs/rules.json'] = hash_file('sha256', $rules);
        SiteImporter::write("{$root}/entregado/pcs.json", (string) json_encode($returned));
        $old = $updater($zipOf('entregado', "{$root}/entregado", 'zz-diseno/'))->run();
        $check($old['ok'] && count(array_filter($old['problems'], fn (array $p): bool => $p['message'] === SiteImporter::OLD_KIT_MESSAGE && $p['level'] === 'aviso')) === 1 && hash_file('sha256', "{$adapted}/site/.pcs/rules.json") === DesignerKit::readerHashes()['rules.json'], 'h8 con el lector de otro kit: un aviso, no un cambio de contrato, y adaptado/ lleva el vigente', $dump($old['problems']));
        $commit();
        echoTerminal(' ');

        echoTerminal('[9/11] Lo que el último paso no podría hacer se dice antes, y el recordatorio de los guiones');
        $before = $all();
        $trace = $updater($folder('rastro', ['site/index.html' => $page('<p>Lee AGE' . 'NTS.md</p>')]))->run();
        $check(!$trace['placed'] && $says($trace, 'rastro de la metodología') && $says($trace, 'site/index.html') && $all() === $before, 'i1 un texto que no podría salir en el paquete para la orden antes de tocar el sitio', $dump($trace['problems']));
        //La palabra está en el título, que data/search.js repite: la exención de la página tiene que valer también ahí.
        $word = 'co' . 'der';
        $titled = $folder('titulo-eximido', ['site/index.html' => str_replace('<title>ZZ</title>', "<title>ZZ {$word}</title>", $base['site/index.html'])]);
        $notes = (string) file_get_contents("{$design}/PROJECT.md");
        $refused = $updater($titled)->run(true);
        SiteImporter::write("{$design}/PROJECT.md", "{$notes}\n## Exenciones de rastro\n\n| Término | Páginas | Motivo |\n| --- | --- | --- |\n| {$word} | index.html | Es el nombre de un taller |\n");
        $exempted = $updater($titled)->run(true);
        SiteImporter::write("{$design}/PROJECT.md", $notes);
        $check(!$refused['ok'] && $says($refused, 'site/index.html') && $exempted['ok'] && !$says($exempted, 'rastro de la metodología') && $all() === $before, 'i1b DISCRIMINANTE: una palabra que PROJECT.md exime en una página, y que sale en su título, no para la orden por data/search.js; sin la exención, sí', $dump([$refused['problems'], $exempted['problems']]));
        $twins = $updater($folder('gemelos', ['site/assets/img/Foto.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"/>\n"]))->run(true);
        $check($twins['ok'] && $says($twins, SiteUpdater::SAME_NAME_MESSAGE), 'i2 dos nombres que solo cambian en mayúsculas: aviso', $dump($twins['problems']));
        $must(rename($adapted, "{$root}/apartada") && symlink("{$root}/apartada", $adapted));
        $linked = $updater($first)->run();
        $must(unlink($adapted) && rename("{$root}/apartada", $adapted));
        $check(!$linked['placed'] && $says($linked, 'No es una carpeta normal') && $all() === $before, 'i3 adaptado/ como enlace: se para sin tocarla', $dump($linked['problems']));
        $inFramework = PublicSiteImportTask::remindProjectFiles($site, $repository);
        SiteImporter::write("{$repository}/" . Distribution::MARK_FILE, 'zz');
        $missingFiles = PublicSiteImportTask::remindProjectFiles($site, $repository);
        $onServer = PublicSiteImportTask::remindProjectFiles($site, $notRepository);
        $check($missingFiles && !$inFramework && !$onServer, 'i4 se recuerda public-site-project-files si faltan sus archivos; ni en el framework ni en un servidor', $dump([$missingFiles, $inFramework, $onServer]));
        $calls = 0;
        $counted = function (string $package, ?string $name) use (&$calls, $updater): SiteUpdater {
            $calls++;
            return $updater($package, $name);
        };
        $codes = [];
        foreach ([['check' => 'si'], ['chek' => 'yes'], ['--check' => 'yes'], ['check' => true], ['check' => ''], ['remove-pages' => 'YES'], ['site' => true], ['zz-suelto.zip' => true]] as $extra) {
            $codes[] = PublicSiteUpdateTask::launch(['package' => $first] + $extra, $counted);
        }
        $codes[] = PublicSiteUpdateTask::launch([], $counted);
        $check($calls === 0 && array_unique($codes) === [1], 'i6 un argumento que no se conoce o que no dice yes o no para la orden antes de empezar', $dump([$calls, $codes]));
        $code = PublicSiteUpdateTask::launch(['package' => $first, 'site' => $site, 'check' => 'yes', 'remove-pages' => 'no'], $counted);
        $check($calls === 1 && $code === 0 && $all() === $before, 'i6b DISCRIMINANTE: bien escritos, la orden corre', $dump([$calls, $code]));
        $names = [['package', 'site', 'check'], ['check']];
        $phrases = [PublicSiteImportTask::badArguments(['check' => 'si', 'chek' => 'yes', 'site' => true], ...$names), PublicSiteImportTask::badArguments(['package' => 'a', 'check' => 'no'], ...$names)];
        $check($phrases === ['«check=si» no vale: check= solo admite yes o no. «chek=yes» no es un argumento de esta orden. «site» viene sin su valor: se escribe site=<valor>.', null], 'i6c y dice qué sobra y por qué', $dump($phrases));
        $withoutGuide = PublicSiteUpdateTask::wayBack($repository);
        SiteImporter::write("{$design}/LEEME.md", 'zz');
        $check(str_contains($withoutGuide, 'con git') && PublicSiteUpdateTask::wayBack($repository) === 'Para volver atrás: files/design/LEEME.md, apartado 5.', 'i7 cómo volver atrás: la guía del proyecto si está; si no, git', $dump($withoutGuide));
        $check($temporaries() === [], 'i5 en toda la prueba no quedó ningún temporal del paquete', $dump($temporaries()));
        echoTerminal(' ');

        echoTerminal('[10/11] Un archivo del proyecto que llega como estaba antes');
        $commit();
        $integration = "{$repository}/src/integracion/zz-proyecto.js";
        $notice = "{$repository}/src/integracion/zz-aviso.html";
        $place = 'site/assets/js/zz-proyecto.js';
        $version = fn (int $number, string $extra = ''): string => "/* version {$number} */\nvar zz = {$number};\n{$extra}";
        //Con una marca que ya no vale y un texto que la exportación no deja salir: si se mirara el que llega, pararía.
        $oldNotice = '<p>AGE' . "NTS.md, ZZ antes <pcs-part name=\"no-existe\"></pcs-part></p>\n";
        $newNotice = "<p>ZZ ahora <pcs-part name=\"logo\"></pcs-part></p>\n";
        SiteImporter::write($integration, $version(1));
        SiteImporter::write($notice, $oldNotice);
        $commit();
        SiteImporter::write($integration, $version(2));
        SiteImporter::write($notice, $newNotice);
        SiteContract::requireFile('assets/js/zz-proyecto.js', '', $integration);
        SiteContract::requireFile('parts/zz-aviso.html', '', $notice);
        //Solo lo cumple el de ahora.
        SiteContract::requireText('assets/js/zz-proyecto.js', 'version 2');
        $withFiles = fn (string $script, string $part = ''): array => [$place => $script, 'site/parts/zz-aviso.html' => $part !== '' ? $part : $newNotice, 'site/zz-sola.html' => $page('<pcs-part name="zz-aviso"></pcs-part>')];
        $placed = fn (): array => [@file_get_contents("{$statics}/{$site}/js/zz-proyecto.js"), @file_get_contents("{$adapted}/{$place}"), ((array) json_decode((string) file_get_contents("{$view}/{$site}/pcs.json"), true))['files'][$place] ?? null];
        $all2 = [$version(2), $version(2), hash('sha256', $version(2))];
        $must($updater($folder('con-integracion', $withFiles($version(2))))->run()['ok'] && $placed() === $all2);
        $commit();
        $oldMessage = 'llegó en una versión anterior: se coloca la de ahora';
        $oldPackage = $folder('de-antes', $withFiles($version(1), $oldNotice));
        $tree = $footprint($oldPackage);
        $before = $all();
        $looked = $updater($oldPackage)->run(true);
        $check($looked['ok'] && count(array_filter($looked['problems'], fn (array $p): bool => $p['level'] === 'aviso' && str_contains($p['message'], $oldMessage))) === 2 && $says($looked, $place) && $says($looked, 'site/parts/zz-aviso.html') && $says($looked, 'Dale al diseñador uno nuevo') && $all() === $before, 'k1 con check=yes: no es un error, avisa de cada uno por su nombre y no escribe; lo demás se mira con los de ahora', $dump($looked['problems']));
        $received = $updater($oldPackage)->run();
        $check($received['ok'] && $placed() === $all2 && file_get_contents("{$view}/{$site}/parts/zz-aviso.html") === $newNotice && $same() && $says($received, $oldMessage) && $received['changes'] !== null && array_merge($received['changes']['added'], $received['changes']['changed'], $received['changes']['removed']) === [] && $footprint($oldPackage) === $tree, 'k2 al recibir se colocan los de ahora (sitio, huella de pcs.json y adaptado/), no cuentan como cambio y el paquete sigue igual', $dump([$placed(), $received]));
        $zipped = $updater($zipOf('de-antes', $oldPackage))->run(true);
        $windows = $updater($folder('de-antes-crlf', $withFiles(str_replace("\n", "\r\n", $version(1)))))->run(true);
        $check($zipped['ok'] && $says($zipped, $oldMessage) && $windows['ok'] && $says($windows, $oldMessage), 'k3 igual desde un zip, y con los saltos de línea de Windows', $dump([$zipped['problems'], $windows['problems']]));
        $onlyBreaks = $updater($folder('ahora-crlf', $withFiles(str_replace("\n", "\r\n", $version(2)))))->run(true);
        $check($onlyBreaks['ok'] && $says($onlyBreaks, 'solo llegó con otros saltos de línea') && !$says($onlyBreaks, $oldMessage), 'k4 el de ahora con otros saltos de línea: se coloca el del proyecto y no se llama «anterior»', $dump($onlyBreaks['problems']));
        $graph = $updater($folder('parte-del-proyecto', array_merge($withFiles($version(1), $oldNotice), ['site/parts/logo.html' => "<b>ZZ por dentro</b>\n"])))->run(true);
        $check(in_array('zz-sola', $graph['changes']['pages'] ?? [], true), 'k5 las páginas afectadas se siguen también a través de una parte del proyecto, la de ahora', $dump($graph['changes']));

        $isRejected = fn (array $result): bool => !$result['ok'] && !$result['placed'] && array_unique(array_column($errorsOf($result), 'file')) === [$place] && $says($result, 'Este archivo es del proyecto y llegó cambiado.');
        $before = $all();
        $touched = $updater($folder('tocado', $withFiles($version(1, "zz(1);\n"))))->run();
        $check($isRejected($touched) && $says($touched, 'Si lo cambió el diseñador, que lo deje como venía en su paquete; si necesita ese cambio, que lo pida. Si no lo tocó, su paquete es viejo: dale uno nuevo.') && $all() === $before, 'k6 cambiado por el diseñador: el error de siempre, y nada se mueve', $dump($touched['problems']));
        //El contenido del diseñador está en la historia, pero no en la de ese origen.
        $foreign = $version(1, "zz(2);\n");
        SiteImporter::write("{$design}/apuntes.js", $foreign);
        SiteImporter::write("{$repository}/src/otro.js", $foreign);
        $commit();
        $elsewhere = $updater($folder('de-otro-archivo', $withFiles($foreign)))->run();
        $check($isRejected($elsewhere), 'k7 un contenido que está en la historia de otro archivo no vale', $dump($elsewhere['problems']));
        $alone = (new SiteImporter($oldPackage, $site, $view, $statics, $backups, null, $cache))->check();
        $check(count(array_filter($alone, fn (array $p): bool => $p['level'] === 'error' && str_contains($p['message'], 'es del proyecto y llegó cambiado'))) === 2, 'k8 public-site-import no cambia: sin historia sigue siendo un error', $dump($alone));

        SiteImporter::write($integration, $version(2, "//en marcha\n"));
        SiteUpdater::stepForTesting(fn (string $current) => $current === 'export' ? throw new \RuntimeException('zz') : null);
        $must($updater($folder('de-ahora-commiteado', $withFiles($version(2))))->run()['placed']);
        SiteUpdater::stepForTesting(null);
        $pending = $updater($folder('de-ahora-commiteado', $withFiles($version(2))))->run();
        $check($pending['ok'] && $says($pending, $oldMessage) && $placed()[0] === $version(2, "//en marcha\n") && $placed()[1] === $placed()[0] && !$says($pending, 'El sitio instalado tiene cambios sin commitear'), 'k9 con el origen sin commitear, el de ahora es el del disco, y es el que se coloca', $dump([$placed(), $pending['problems']]));
        $commit();
        SiteImporter::write($integration, $version(2, "//otra\n"));
        $itself = $updater('files/design/adaptado')->run();
        $check($itself['ok'] && $says($itself, $oldMessage) && $says($itself, 'No tienes que hacer nada: la copia queda al día.') && !$says($itself, 'Dale al diseñador uno nuevo') && $placed()[1] === $version(2, "//otra\n") && $same(), 'k10 la propia adaptado/ con la integración ya cambiada se recibe y queda al día', $dump($itself['problems']));
        $commit();

        $must(rename($integration, "{$repository}/src/integracion/zz-nombre-nuevo.js"));
        $commit();
        $renamed = "{$repository}/src/integracion/zz-nombre-nuevo.js";
        SiteImporter::write($renamed, $version(2, "//renombrado\n"));
        $restart = function (string $source) use ($notice): void {
            SiteContract::swapForTesting(null); //RETORNO-IGNORADO: el contrato de esta prueba no se guarda
            SiteContract::swapFilesForTesting(null); //RETORNO-IGNORADO: ídem
            SiteContract::requireFile('assets/js/zz-proyecto.js', '', $source);
            SiteContract::requireFile('parts/zz-aviso.html', '', $notice);
        };
        $restart($renamed);
        $moved = $updater($oldPackage)->run();
        $check($moved['ok'] && $says($moved, $oldMessage) && $placed()[0] === $version(2, "//renombrado\n"), 'k11 un origen que cambió de nombre conserva su historia', $dump($moved['problems']));
        $commit();
        $blob = $git('hash-object ' . escapeshellarg("{$oldPackage}/{$place}"));
        $object = "{$repository}/.git/objects/" . substr($blob, 0, 2) . '/' . substr($blob, 2);
        $must(rename($object, "{$root}/objeto"));
        $broken = $updater($oldPackage)->run();
        $must(rename("{$root}/objeto", $object));
        $check($isRejected($broken), 'k12 si git no puede dar esa versión, el error de siempre', $dump($broken['problems']));
        $ignored = "{$repository}/src/integracion/zz.ignorado";
        SiteImporter::write($ignored, $version(5));
        $restart($ignored);
        $unknown = $updater($oldPackage)->run();
        $check($isRejected($unknown), 'k13 un origen que git ignora no tiene historia: el error de siempre', $dump($unknown['problems']));
        //Un origen que antes fue del sitio: lo que escribió ahí el diseñador no cuenta como versión del proyecto.
        SiteImporter::write("{$statics}/{$site}/js/zz-suyo.js", $version(7, "//relleno para que se parezcan\n//relleno\n"));
        $commit();
        SiteImporter::write("{$statics}/{$site}/js/zz-suyo.js", $version(8, "//relleno para que se parezcan\n//relleno\n"));
        $commit();
        $adopted = "{$repository}/src/integracion/zz-adoptado.js";
        $must(rename("{$statics}/{$site}/js/zz-suyo.js", $adopted));
        $commit();
        SiteImporter::write($adopted, $version(9, "//relleno para que se parezcan\n//relleno\n"));
        $restart($adopted);
        $his = $updater($folder('suyo', $withFiles($version(7, "//relleno para que se parezcan\n//relleno\n"))))->run();
        $adoptedNow = $updater($folder('adoptado', $withFiles($version(8, "//relleno para que se parezcan\n//relleno\n"))))->run(true);
        $check($isRejected($his) && $adoptedNow['ok'] && $says($adoptedNow, $oldMessage), 'k14 las versiones de cuando el origen estaba en el sitio no cuentan; las de fuera, sí', $dump([$his['problems'], $adoptedNow['problems']]));
        //git sigue también las copias: el origen nace como copia de algo que escribió otro diseñador.
        $filler = "//relleno para que se parezcan\n//relleno\n";
        $borrowed = [];
        foreach (['src/statics/zz-otro-sitio/js/a.js', 'src/app/view/zz-otro-sitio/a.js', 'respaldos/zz-otro-sitio/a.js', 'files/design/original/a.js'] as $index => $from) {
            foreach ([20, 21] as $number) {
                SiteImporter::write("{$repository}/{$from}", $version($number + $index * 10, $filler));
                $git('add -f ' . escapeshellarg($from));
                $commit();
            }
            $copied = "{$repository}/src/integracion/zz-copia-{$index}.js";
            SiteImporter::copyFile("{$repository}/{$from}", $copied);
            $commit();
            SiteImporter::write($copied, $version(22 + $index * 10, $filler));
            $restart($copied);
            $borrowed[$from] = $isRejected($updater($folder("prestado-{$index}", $withFiles($version(20 + $index * 10, $filler))))->run(true));
        }
        $check($borrowed !== [] && !in_array(false, $borrowed, true), 'k14b tampoco las de otro sitio, un respaldo o files/design/ de donde se copió', $dump($borrowed));
        $shared = "{$statics}/js/zz-compartido.js";
        foreach ([60, 61] as $number) {
            SiteImporter::write($shared, $version($number));
            $commit();
        }
        $restart($shared);
        $fromStatics = $updater($folder('de-statics', $withFiles($version(60))))->run(true);
        $check($fromStatics['ok'] && $says($fromStatics, $oldMessage), 'k14c un origen que vive en src/statics/js/ sí tiene su historia', $dump($fromStatics['problems']));
        SiteImporter::write($shared, "\n");
        $commit();
        SiteImporter::write($shared, $version(62));
        $blank = $updater($folder('en-blanco', $withFiles("\n")))->run(true);
        $check($isRejected($blank), 'k14d un archivo en blanco nunca es una versión anterior', $dump($blank['problems']));
        $restart($adopted);
        $spaces = str_repeat(' ', 200000);
        $slow = [];
        foreach (['assets/js/lento.js' => "from{$spaces}", 'assets/css/lento.css' => str_repeat('url(', 50000) . '"a)', 'assets/css/lento-2.css' => "url({$spaces}x\"a)"] as $file => $content) {
            $started = microtime(true);
            $added = SiteUpdater::changes($folder('lento-' . count($slow), ["site/{$file}" => $content]), "{$view}/{$site}", "{$statics}/{$site}")['added'];
            $slow[$file] = in_array("site/{$file}", $added, true) ? round(microtime(true) - $started, 2) : 99;
        }
        $check(max($slow) < 1, 'k14e buscar qué pide cada archivo no se eterniza con blancos ni con url( sin cerrar', $dump($slow));
        SiteContract::requireElement('index', '#zz-nuevo');
        $needs = $updater($folder('sin-lo-nuevo', $withFiles($version(9, "//relleno para que se parezcan\n//relleno\n"))))->run();
        $check(!$needs['placed'] && $says($needs, '#zz-nuevo'), 'k15 un elemento que el contrato pide ahora sigue siendo un error', $dump($needs['problems']));
        SiteContract::swapForTesting(null); //RETORNO-IGNORADO: el contrato de esta prueba no se guarda
        SiteContract::swapFilesForTesting(null); //RETORNO-IGNORADO: ídem
        $git('checkout -q -- .');
        $git('clean -fdq');
        $guided = $repository . '/bin/public-site-compile';
        SiteImporter::write($guided, 'zz');
        SiteImporter::write("{$adapted}/zz-suelto.txt", 'zz');
        $advised = $updater($changed)->run();
        $must(unlink($guided) && unlink("{$adapted}/zz-suelto.txt"));
        $check($says($advised, 'con esta orden: bin/public-site-compile files/design/adaptado'), 'k16 si el proyecto tiene su guion, la orden que se aconseja es la suya', $dump($advised['problems']));
        echoTerminal(' ');

        echoTerminal('[11/11] Una importación que muere a mitad: el sitio falta y su respaldo lo tiene');
        SiteImporter::removeTree($backups); //RETORNO-IGNORADO: si queda alguno, el caso siguiente nombraría otro
        $must($updater($first)->run()['ok']);
        $commit();
        SiteImporter::removeTree($backups); //RETORNO-IGNORADO: ídem
        $whole = $footprint("{$view}/{$site}", "{$statics}/{$site}");
        $child = pcntl_fork();
        if ($child === 0) {
            SiteImporter::midwayForTesting(function (): void {
                posix_kill(posix_getpid(), SIGKILL); //RETORNO-IGNORADO: si no muere, lo nota el padre
            });
            $updater($changed)->run(); //RETORNO-IGNORADO: el proceso muere dentro
            posix_kill(posix_getpid(), SIGTERM); //RETORNO-IGNORADO: no llegó; el padre lo ve por la señal
        }
        $status = 0;
        $must($child > 0 && pcntl_waitpid($child, $status) === $child && pcntl_wtermsig($status) === SIGKILL && !is_dir("{$view}/{$site}") && !is_dir("{$statics}/{$site}"));
        $before = $all();
        $cut = $updater($changed)->run();
        $error = $errorsOf($cut)[0] ?? ['message' => '', 'fix' => ''];
        $backup = (glob("{$backups}/{$site}-*") ?: [''])[0];
        $check(!$cut['placed'] && count($errorsOf($cut)) === 1 && str_contains($error['message'], "Falta el sitio instalado «{$site}»: una importación se cortó a mitad.") && str_contains($error['message'], $backup) && str_contains($error['message'], date('Y-m-d')) && str_contains($error['message'], '3 página(s)') && !$says($cut, 'Elige otro nombre') && $all() === $before && $updater($changed)->run(true)['problems'] === $cut['problems'], 'l1 lo dice, nombra el respaldo con su fecha y no toca nada; con check=yes, lo mismo', $dump($cut['problems']));
        $lines = explode("\n", $error['fix']);
        $order = $lines[count($lines) - 1];
        $output = [];
        exec('cd / && ' . $order . ' 2>&1', $output, $status); //RETORNO-IGNORADO: deciden el código de salida y lo que queda
        $leftovers = array_merge(glob("{$view}/.pcs-staging-*") ?: [], glob("{$statics}/.pcs-staging-*") ?: []);
        $check($status === 0 && $footprint("{$view}/{$site}", "{$statics}/{$site}") === $whole && $leftovers === [] && is_file("{$backup}/view/pcs.json"), 'l2 la orden que da, tal cual, deja el sitio como estaba, quita el montaje a medias y no gasta el respaldo', $order . $dump([$output, $leftovers]));
        $finished = $updater($changed)->run();
        $check($finished['ok'] && $same(), 'l3 y repetir la orden la termina', $dump($finished['problems']));
        $commit();
        $whole = $footprint("{$view}/{$site}", "{$statics}/{$site}");
        $wholeView = $footprint("{$view}/{$site}");
        $lost = function () use ($view, $site, $updater, $changed, $errorsOf): array {
            SiteImporter::removeTree("{$view}/{$site}"); //RETORNO-IGNORADO: si queda, lo dice el caso
            return $errorsOf($updater($changed)->run());
        };
        $gone = $lost();
        $lines = explode("\n", $gone[0]['fix'] ?? '');
        $gitOrder = "git restore -- src/app/view/{$site} src/statics/{$site}";
        $check(count($gone) === 1 && ($lines[1] ?? '') === $gitOrder && str_contains($lines[0], 'Lo primero, git') && str_contains($lines[2] ?? '', 'el respaldo es lo que había ANTES de la última importación') && str_starts_with($lines[4] ?? '', 'test ! -e '), 'l4 sin páginas y con estáticos, commiteado: primero git, y después el respaldo y qué es', $dump($gone));
        $output = [];
        exec('cd ' . escapeshellarg($repository) . ' && ' . ($lines[1] ?? 'false') . ' 2>&1', $output, $status); //RETORNO-IGNORADO: deciden el código de salida y lo que queda
        $check($status === 0 && $footprint("{$view}/{$site}", "{$statics}/{$site}") === $whole, 'l5 y la orden de git, tal cual, devuelve el sitio entero', $dump($output));
        SiteImporter::write("{$statics}/{$site}/css/solo.css", "a{color:tan}\n");
        $gone = $lost();
        $check((explode("\n", $gone[0]['fix'] ?? '')[1] ?? '') === "git restore -- src/app/view/{$site}", 'l6 unos estáticos con cambios sin commitear no entran en la orden: se perderían', $dump($gone));
        $git("rm -r -q --cached src/app/view/{$site}");
        $gone = $errorsOf($updater($changed)->run());
        $gitOrder = explode("\n", $gone[0]['fix'] ?? '')[1] ?? '';
        exec('cd ' . escapeshellarg($repository) . " && {$gitOrder} 2>&1", $output, $status); //RETORNO-IGNORADO: deciden el código de salida y lo que queda
        $check($gitOrder === "git restore --source=HEAD --worktree -- src/app/view/{$site}" && $status === 0 && is_file("{$view}/{$site}/pcs.json") && $footprint("{$view}/{$site}") === $wholeView, 'l6b y si alguien lo quitó también de lo preparado, la orden lo saca del último commit', $dump($gone));
        $git('checkout -q -- .');
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        SiteUpdater::stepForTesting(null);
        SiteImporter::midwayForTesting(null);
        ResourceRegistry::swapForTesting($previousResources);
        SiteContract::swapForTesting($previousContract[0]);
        SiteContract::swapFilesForTesting($previousContract[1]);
        SiteContract::swapHandledForTesting($previousContract[2]);
        //Un caso que cae puede dejar una carpeta sin permiso de escritura: se devuelve para poder borrar.
        foreach (is_dir($root) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) : [] as $item) {
            if ($item instanceof \SplFileInfo && $item->isDir() && !$item->isLink() && !$item->isWritable()) {
                $failed += chmod($item->getPathname(), 0755) ? 0 : 1;
            }
        }
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Recibir un diseño (public-site-update): abrir el zip con sus topes, parar antes de tocar nada, y adaptado/ intacta si algo falla o el proceso muere.')->setEffects([CliActions::EFFECT_NONE])->register();
