<?php

//public-site-export al entregar: from= con el sitio importado, el paquete sin destination=, committed=yes, PROJECT.md viejo y el
//ejemplo del kit con módulos apagados. Todo en un repositorio git de juguete dentro de un temporal, que se retira.
//@areas nucleo

use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\FormActionRegistry;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\PublicSite;
use PiecesPHP\PublicSite\Repository;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteContract;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteUpdater;
use PiecesPHP\Terminal\CliActions;
use Terminal\TestRun;

CliActions::make('unit-tests:public-site/export', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteExport] Entregar el paquete del diseñador\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, mixed $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            $text = is_string($detail) ? $detail : (string) json_encode($detail, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($text !== '' ? ' — ' . mb_substr($text, 0, 1500) : ''));
        }
    };

    $temporary = rtrim(sys_get_temp_dir(), '/');
    $root = "{$temporary}/zz-public-site-export-" . getmypid() . '-' . bin2hex(random_bytes(3));
    $repo = "{$root}/repo";
    $site = 'zz-export';
    [$view, $statics, $kit] = ["{$repo}/src/view/{$site}", "{$repo}/src/statics/{$site}", "{$repo}/src/kit"];
    $adapted = "{$repo}/files/design/adaptado";
    $packages = "{$repo}/" . SiteExporter::PACKAGES_DIRECTORY;
    $project = "{$repo}/files/design/PROJECT.md";
    $integration = "{$repo}/src/integration";
    $write = fn (string $file, string $content) => SiteImporter::write($file, $content);
    $git = function (string ...$arguments) use ($repo): string {
        TestRun::assertToyRepository($repo);
        $output = Repository::run($repo, ['-c', 'user.name=zz', '-c', 'user.email=zz@zz.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', ...$arguments]);
        if ($output === null) {
            throw new \RuntimeException('git falló en el repositorio de juguete: ' . implode(' ', $arguments));
        }
        return $output;
    };
    $commit = function (string $message) use ($git): void {
        $git('add', '-A');
        $git('commit', '-q', '-m', $message);
    };
    //Cada caso parte de un repositorio limpio: lo que ensució el anterior se descarta aquí, dentro del de juguete.
    $clean = function () use ($git): void {
        $git('reset', '-q', '--hard', 'HEAD');
        $git('clean', '-q', '-f', '-f', '-d', '-x');
    };
    $export = fn (string $destination = '', bool $zip = true, ?string $from = 'files/design/adaptado', bool $committed = false, bool $force = false, ?string $name = null, ?string $repository = null): array => (new SiteExporter($name ?? $site, $destination, $zip, $kit, dirname($view) . '/' . ($name ?? $site), dirname($statics) . '/' . ($name ?? $site), $from, null, $repository ?? $repo, $committed, $force))->export();
    $texts = fn (array $result, string $level): string => implode(' | ', array_map(fn (array $p): string => "{$p['file']} {$p['message']} {$p['fix']}", array_filter($result['problems'], fn (array $p): bool => $p['level'] === $level)));
    $zipNames = function (?string $file): array {
        $names = [];
        $zip = new \ZipArchive();
        if ($file !== null && $zip->open($file) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = (string) $zip->getNameIndex($i);
            }
            $zip->close();
        }
        return $names;
    };
    $entries = fn (string $directory): array => is_dir($directory) ? array_values(array_diff(scandir($directory) ?: [], ['.', '..'])) : [];
    $temporaries = fn (): array => glob("{$temporary}/pcs-package-*") ?: [];

    $gitEnvironment = TestRun::dropGitEnvironment();
    if ($gitEnvironment !== []) {
        echoTerminal('   Variables de git del entorno, retiradas: ' . implode(', ', $gitEnvironment));
    }
    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousMarks = MarkRegistry::swapForTesting(null);
    $previousContract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
    $actions = new \ReflectionProperty(FormActionRegistry::class, 'actions');
    FormActionRegistry::names(); //RETORNO-IGNORADO: carga las acciones de fábrica antes de guardarlas
    $previousActions = $actions->getValue();

    try {
        ResourceRegistry::register(new ResourceContract('zz-items', ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título']], fn (int $count): array => []));
        SiteImporter::ensureDirectory($repo);
        TestRun::createToyRepository($repo);
        foreach (PublicSite::filesIn(DesignerKit::KIT_DIRECTORY) as $relative) {
            SiteImporter::copyFile(DesignerKit::KIT_DIRECTORY . "/{$relative}", "{$kit}/{$relative}");
        }
        SiteImporter::copyFile(basepath('../.gitignore'), "{$repo}/.gitignore");
        $write($project, "# Reglas\n\n## Pendientes conocidos\n\nNinguno.\n");
        $page = fn (string $title): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>{$title}</title><script src=\".pcs/pcs.js\"></script><link rel=\"stylesheet\" href=\"assets/css/site.css\"></head>\n<body><pcs-part name=\"menu\"></pcs-part><p>{$title}</p></body>\n</html>\n";
        foreach (['index', 'about'] as $name) {
            $write("{$view}/pages/{$name}.html", $page($name));
        }
        $write("{$view}/parts/menu.html", "<nav>MENU</nav>\n");
        $write("{$view}/pcs.json", DesignerKit::manifest($site, []));
        $write("{$statics}/css/site.css", "body{margin:0}\n");
        $write("{$integration}/contract.js", "//contrato\n");
        $write("{$integration}/footer.html", "<footer>PIE</footer>\n");
        $write("{$integration}/ProjectContract.php", "<?php\n\nuse PiecesPHP\\PublicSite\\SiteContract;\n\nSiteContract::requireFile('assets/js/contract.js', 'Falta.', __DIR__ . '/contract.js');\nSiteContract::starterFile('parts/footer.html', __DIR__ . '/footer.html');\nSiteContract::handleAttributes('data-zz-');\n");
        $write("{$integration}/Texts.php", "<?php\n\nuse PiecesPHP\\PublicSite\\SiteContract;\n\nreturn array_map([SiteContract::class, 'requireText'], ['index'], ['MENU'], ['zz'], [true]);\n");

        //─── d · Quién declara el contrato ───────────────────────────────────────────────────────────────
        echoTerminal('[d] SiteContract::declaringFiles()');
        require "{$integration}/ProjectContract.php";
        $check(SiteContract::declaringFiles() === ["{$integration}/ProjectContract.php"], 'd1 da el archivo del proyecto que llama, no el del framework', SiteContract::declaringFiles());
        require "{$integration}/Texts.php";
        $both = ["{$integration}/ProjectContract.php", "{$integration}/Texts.php"];
        $check(SiteContract::declaringFiles() === $both, 'd2 también cuando llama a través de una función de PHP (array_map)', SiteContract::declaringFiles());
        $contract = [SiteContract::swapForTesting(null), SiteContract::swapFilesForTesting(null), SiteContract::swapHandledForTesting(null)];
        $emptied = SiteContract::declaringFiles();
        SiteContract::requireText('*', 'zz', 'De la suite.');
        $suite = SiteContract::declaringFiles();
        SiteContract::swapForTesting($contract[0]);
        SiteContract::swapFilesForTesting($contract[1]);
        SiteContract::swapHandledForTesting($contract[2]);
        $check($emptied === [] && $suite === [__FILE__] && SiteContract::declaringFiles() === $both, 'd3 sin contrato, ninguno; y al devolver el contrato que una suite cambió, los de antes, sin el de la suite', [$emptied, $suite, SiteContract::declaringFiles()]);
        //Texts.php exige «MENU» en la portada, que lo lleva en una parte: solo servía para d2.
        SiteContract::swapForTesting(array_values(array_filter(SiteContract::all(), fn (array $requirement): bool => $requirement['type'] !== SiteContract::TYPE_TEXT)));

        //─── o · from= con el sitio importado ────────────────────────────────────────────────────────────
        echoTerminal('[o] from= con el sitio ya importado');
        $write("{$statics}/js/contract.js", "//contrato\n");
        $write("{$view}/parts/footer.html", "<footer>PIE</footer>\n");
        $first = $export('files/design/adaptado', false, null);
        $check($first['ok'] && $entries($adapted) === ['pcs.json', 'site'] && ($first['destination'] ?? '') === $adapted, 'o1 banco: del sitio importado a files/design/adaptado, solo el sitio', $first);
        $commit('partida');
        $same = $export("{$root}/o2", false);
        $check($same['ok'] && is_file("{$root}/o2/CHECK.html") && !str_contains($texts($same, 'aviso'), 'no son iguales'), 'o2 DISCRIMINANTE: desde files/design/adaptado con el sitio importado se exporta, y sin diferencias no avisa', $same);
        $write("{$adapted}/site/index.html", $page('cambiada'));
        $write("{$adapted}/site/assets/img/nueva.svg", "<svg xmlns=\"http://www.w3.org/2000/svg\"/>\n");
        $write("{$adapted}/site/parts/menu.html", "<nav>OTRO</nav>\n");
        $check(unlink("{$adapted}/site/about.html"), 'o3 banco: la carpeta cambia una página, una parte y un archivo, y pierde una página');
        $different = $export("{$root}/o3", false);
        $warning = $texts($different, 'aviso');
        $check($different['ok'] && str_contains($warning, 'no son iguales: site/about.html, site/assets/img/nueva.svg, site/index.html, site/parts/menu.html.') && !str_contains($warning, 'se perdería') && file_get_contents("{$root}/o3/site/index.html") === $page('cambiada') && !file_exists("{$root}/o3/site/about.html"), 'o3b DISCRIMINANTE: si difieren, avisa con cada archivo y exporta la carpeta', $different);
        $write("{$repo}/bin/public-site-compile", "#!/bin/bash\n");
        $withScript = $texts($export("{$root}/o3e", false), 'aviso');
        $check(str_contains($warning, 'ponla antes en el sitio: bin/cli public-site-update package=files/design/adaptado. Si') && str_contains($withScript, 'ponla antes en el sitio: bin/public-site-compile files/design/adaptado. Si') && !str_contains($withScript, 'bin/cli'), 'o3e el consejo nombra el guion del proyecto si lo tiene; si no, la orden', $withScript);
        $clean();
        $check(unlink("{$view}/parts/footer.html"), 'o3c banco: el sitio no tiene la pieza de partida que la exportación puso en la carpeta');
        $starter = $export("{$root}/o3c", false);
        $write("{$adapted}/site/parts/footer.html", "<footer>OTRO PIE</footer>\n");
        $edited = $export("{$root}/o3d", false);
        $check($starter['ok'] && !str_contains($texts($starter, 'aviso'), 'no son iguales') && str_contains($texts($edited, 'aviso'), 'no son iguales: site/parts/footer.html.'), 'o3d DISCRIMINANTE: esa pieza sin tocar no es una diferencia; cambiada, sí', [$starter, $edited]);
        $clean();
        $manifest = (string) file_get_contents("{$adapted}/pcs.json");
        foreach (['o4 con el nombre de otro sitio' => ['"zz-export"', '"zz-otro"', '«zz-otro»'], 'o5 sin nombre' => ['"name"', '"zz-name"', 'no dice de qué sitio es']] as $label => [$search, $replace, $says]) {
            $write("{$adapted}/pcs.json", str_replace($search, $replace, $manifest));
            $other = $export("{$root}/o4", false);
            $check(!$other['ok'] && !file_exists("{$root}/o4") && str_contains($texts($other, 'error'), $says) && count(array_filter($other['problems'], fn (array $p): bool => $p['level'] === 'error')) === 1, "{$label} en su pcs.json, falla y no deja nada", $other);
        }
        $write("{$adapted}/pcs.json", DesignerKit::manifest('zz-sin-importar', [], null, ['documentos/']));
        $served = $export("{$root}/o6", false, name: 'zz-sin-importar');
        $servedManifest = json_decode((string) @file_get_contents("{$root}/o6/pcs.json"), true);
        $check($served['ok'] && is_array($servedManifest) && ($servedManifest['served'] ?? null) === ['documentos/'], 'o6 DISCRIMINANTE: sin sitio importado, `served` sale del pcs.json de la carpeta', [$served, $servedManifest['served'] ?? null]);
        $clean();

        //─── t · Las herramientas de medir ───────────────────────────────────────────────────────────────
        echoTerminal('[t] tools/: viaja protegido, y al volver no sobra');
        $tools = ['tools/site-census.mjs', 'tools/site-compare.mjs'];
        $withTools = $export("{$root}/t1", false, null);
        $toolsManifest = json_decode((string) @file_get_contents("{$root}/t1/pcs.json"), true);
        $toolsProtected = is_array($toolsManifest) ? array_intersect_key($toolsManifest['protected'] ?? [], array_flip($tools)) : [];
        $check($withTools['ok'] && $entries("{$root}/t1/tools") === ['site-census.mjs', 'site-compare.mjs'] && $toolsProtected === array_combine($tools, array_map(fn (string $tool): string => (string) hash_file('sha256', "{$kit}/{$tool}"), $tools)), 't1 DISCRIMINANTE: el paquete lleva las dos, las del kit, y sus huellas en `protected`', [$withTools['problems'], $toolsManifest['protected'] ?? null]);
        $check(array_filter(array_keys($toolsManifest['files'] ?? []), fn (int|string $file): bool => str_starts_with((string) $file, 'tools/')) === [] && !file_exists("{$adapted}/tools"), 't2 no son del sitio: ni en `files` de pcs.json ni en files/design/adaptado', $toolsManifest['files'] ?? null);
        $returned = (new SiteImporter("{$root}/t1", $site, dirname($view), dirname($statics)))->check();
        $update = (new SiteUpdater("{$root}/t1", null, $repo, dirname($view), dirname($statics), "{$root}/backups", null, $kit, "{$root}/cache"))->run(true);
        $complaints = array_filter(array_merge($returned, $update['problems']), fn (array $p): bool => $p['level'] === 'error' || str_contains("{$p['file']} {$p['message']} {$p['fix']}", 'tools') || str_contains("{$p['file']} {$p['message']}", '.mjs'));
        $check($update['ok'] && $complaints === [], 't3 DISCRIMINANTE: la importación y la recepción aceptan el paquete con tools/ y no dicen nada de ella', [$update, $returned]);
        $changes = $update['changes'] ?? null;
        $check($changes !== null && [$changes['added'], $changes['changed'], $changes['removed']] === [[], [], []], 't4 y no la cuentan como un cambio del sitio', $changes);
        $check(unlink("{$kit}/tools/site-census.mjs"), 't5 banco: al kit le falta una');
        $withoutTool = $export("{$root}/t5", false, null);
        $check(!$withoutTool['ok'] && !file_exists("{$root}/t5") && str_contains($texts($withoutTool, 'error'), 'tools/site-census.mjs'), 't5b y sin ella no se exporta', $withoutTool);
        $check(!SiteExporter::isAllowedAgentFile('tools/otra.mjs') && SiteExporter::isAllowedAgentFile('tools/site-census.mjs'), 't6 en tools/ solo valen esas dos');
        $clean();

        //─── p · El paquete sin destination= ─────────────────────────────────────────────────────────────
        echoTerminal('[p] Sin destination=');
        $temporariesBefore = $temporaries();
        $nowhere = $export('', false);
        $check(!$nowhere['ok'] && str_contains($texts($nowhere, 'error'), 'zip=yes') && str_contains($texts($nowhere, 'error'), 'destination='), 'p1 sin zip=yes ni destination=, error con lo que hay que hacer', $nowhere);
        $package = $export();
        $expected = "{$packages}/{$site}-diseno-" . date('Y-m-d') . '-' . Repository::head($repo) . '.zip';
        $names = $zipNames($package['zip']);
        $folder = basename($expected, '.zip');
        $check($package['ok'] && $package['zip'] === $expected && !isset($package['destination']) && $entries($packages) === [basename($expected)], 'p2 DISCRIMINANTE: solo el .zip, con el sitio, la fecha y el commit, en files/design/paquetes/, que se crea', [$package, $entries($packages)]);
        $check($package['files'] === count($names) && array_diff(["{$folder}/CHECK.html", "{$folder}/PROJECT.md", "{$folder}/AGENTS.md", "{$folder}/site/index.html", "{$folder}/site/.pcs/pcs.js"], $names) === [], 'p3 y dentro, el paquete entero en su carpeta', $names);
        $check($temporaries() === $temporariesBefore && array_diff($entries(dirname($packages)), ['PROJECT.md', 'adaptado', 'paquetes']) === [], 'p4 no queda ninguna carpeta suelta, ni en el temporal ni en files/design/', [$temporaries(), $entries(dirname($packages))]);
        $check(trim(Repository::run($repo, ['status', '--porcelain']) ?? 'x') === '', 'p5 git ignora el paquete con el .gitignore del proyecto', Repository::run($repo, ['status', '--porcelain']));
        $hash = hash_file('sha256', $expected);
        $twice = $export();
        $check(!$twice['ok'] && str_contains($texts($twice, 'error'), 'mismo commit') && hash_file('sha256', $expected) === $hash && $entries($packages) === [basename($expected)], 'p6 otra vez el mismo día y con el mismo commit: falla, dice cuál hay y no lo toca', $twice);
        $write("{$adapted}/site/index.html", $page('sin commitear'));
        $older = $export(committed: true);
        $check(!$older['ok'] && str_contains($texts($older, 'error'), 'site/index.html') && !str_contains($texts($older, 'error'), 'mismo commit'), 'p6b con cambios sin commitear y committed=yes dice eso, no que se envíe el paquete que ya hay', $older);
        $clean();
        $write("{$kit}/GUIDE.html", "<!DOCTYPE html><title>Guía</title><p>Mira AHO" . "RA.md</p>\n");
        $traced = $export();
        $check(!$traced['ok'] && $traced['trace'] !== '' && !file_exists($packages) && $temporaries() === $temporariesBefore, 'p7 si el paquete no pasa la comprobación de rastro, no deja nada, ni el temporal ni la carpeta', [$traced['problems'], $temporaries()]);
        $clean();
        $check(chmod(dirname($packages), 0555), 'p8 banco: files/design/ sin permiso de escritura');
        $denied = $export();
        $check(chmod(dirname($packages), 0755) && !$denied['ok'] && !file_exists($packages) && $temporaries() === $temporariesBefore, 'p8b si no se puede crear la carpeta de los paquetes, falla y no deja nada', $denied);
        //Un nombre de archivo de más de 255 bytes: la carpeta de los paquetes se crea y el .zip no.
        $long = str_repeat('z', 217);
        $write("{$adapted}/pcs.json", DesignerKit::manifest($long, []));
        $tooLong = $export(name: $long);
        $check(!$tooLong['ok'] && str_contains($texts($tooLong, 'error'), 'No se pudo exportar') && !file_exists($packages) && $temporaries() === $temporariesBefore, 'p8c si el .zip no se puede escribir, retira también la carpeta que creó', $tooLong);
        $clean();
        $check(symlink($root, $packages), 'p9 banco: files/design/paquetes es un enlace');
        $linked = $export();
        $check(unlink($packages) && !$linked['ok'] && (glob("{$root}/*.zip*") ?: []) === [], 'p9b un enlace en su lugar no se sigue', $linked);
        $bare = "{$root}/sin-git";
        foreach (['PROJECT.md', 'adaptado/pcs.json', ...array_map(fn (string $f): string => "adaptado/site/{$f}", PublicSite::filesIn("{$adapted}/site"))] as $relative) {
            SiteImporter::copyFile("{$repo}/files/design/{$relative}", "{$bare}/files/design/{$relative}");
        }
        $server = $export(repository: $bare);
        $check(!$server['ok'] && str_contains($texts($server, 'error'), 'no en un servidor') && !file_exists("{$bare}/files/design/paquetes"), 'p10 sin repositorio de git se para y dice que es una orden del equipo de desarrollo', $server);
        SiteImporter::ensureDirectory("{$root}/vacio");
        $noDesign = $export('files/design/adaptado', false, null, repository: "{$root}/vacio");
        $check(!$noDesign['ok'] && str_contains($texts($noDesign, 'error'), 'Falta la carpeta files/design/') && $entries("{$root}/vacio") === [], 'p11 sin la carpeta files/design/, el error la nombra y dice cómo crearla', $noDesign);

        //─── c · committed=yes ───────────────────────────────────────────────────────────────────────────
        echoTerminal('[c] committed=yes');
        $index = hash_file('sha256', "{$repo}/.git/index");
        $write("{$adapted}/site/.pcs/zz.js", "//de otra versión del kit\n");
        $write("{$adapted}/site/data/zz-items.js", "//cambiado\n");
        $write("{$adapted}/site/assets/.DS_Store", "x\n");
        $good = $export(committed: true);
        $check($good['ok'] && hash_file('sha256', "{$repo}/.git/index") === $index, 'c1 con todo commiteado se exporta, sin tocar el índice; lo que se regenera o no viaja (.pcs/, data/, lo oculto) no cuenta', $good);
        $clean();
        $dirty = [
            'c2 una página del diseño cambiada' => ['files/design/adaptado/site/index.html', fn () => $write("{$adapted}/site/index.html", $page('sin commitear'))],
            'c3 una página del diseño nueva' => ['files/design/adaptado/site/nueva.html', fn () => $write("{$adapted}/site/nueva.html", $page('nueva'))],
            'c4 una página del diseño borrada' => ['files/design/adaptado/site/about.html', fn () => unlink("{$adapted}/site/about.html")],
            'c5 un archivo del diseño que git ignora' => ['files/design/adaptado/site/assets/node_modules/zz.js', fn () => $write("{$adapted}/site/assets/node_modules/zz.js", "//\n")],
            'c6 PROJECT.md' => ['files/design/PROJECT.md', fn () => $write($project, "# Otras\n\n## Pendientes conocidos\n")],
            'c7 un archivo de la integración' => ['src/integration/contract.js', fn () => $write("{$integration}/contract.js", "//cambiado\n")],
            'c8 una pieza de partida' => ['src/integration/footer.html', fn () => $write("{$integration}/footer.html", "<footer>OTRO</footer>\n")],
            'c9 el kit' => ['src/kit/GUIDE.html', fn () => $write("{$kit}/GUIDE.html", "<!DOCTYPE html><title>Otra</title>\n")],
        ];
        foreach ($dirty as $label => [$file, $change]) {
            $change();
            $blocked = $export(committed: true, force: true);
            $check(!$blocked['ok'] && str_contains($texts($blocked, 'error'), "del repositorio): {$file}.") && !file_exists($packages), "{$label}: se para y nombra solo ese archivo", $blocked);
            $clean();
        }
        $check(SiteImporter::removeTree($statics) === 0, 'c10 banco: la carpeta de estáticos del sitio importado, borrada');
        $removed = $export(from: null, committed: true);
        $check(!$removed['ok'] && str_contains($texts($removed, 'error'), 'src/statics/zz-export/css/site.css, src/statics/zz-export/js/contract.js.'), 'c10b una carpeta entera borrada: nombra lo que tenía', $removed);
        $clean();
        $write("{$view}/pages/index.html", $page('sin commitear'));
        $imported = $export(from: null, committed: true);
        $check(!$imported['ok'] && str_contains($texts($imported, 'error'), 'src/view/zz-export/pages/index.html.'), 'c11 desde el sitio importado, mira ese sitio', $imported);
        $clean();
        //─── n · Enlaces simbólicos en el sitio importado ─────────────────────────────────────────────────
        echoTerminal('[n] Un enlace simbólico en el sitio importado no viaja, y se dice');
        $target = "{$root}/de-fuera.html";
        $write($target, $page('de fuera'));
        SiteImporter::ensureDirectory("{$view}/pages/temas");
        $linked = ["{$view}/pages/enlazada.html", "{$view}/pages/temas/enlazada.html", "{$view}/parts/enlazada.html", "{$statics}/enlazada.css"];
        $check(array_filter($linked, fn (string $link): bool => !symlink($target, $link)) === [], 'n1 banco: un enlace en la raíz, en una carpeta, en las partes y en los estáticos');
        $linkedExport = $export("{$root}/n2", false, null);
        $travelled = array_values(array_filter(PublicSite::filesIn("{$root}/n2"), fn (string $file): bool => str_contains($file, 'enlazada')));
        $warned = 'No viajan en la exportación, porque son enlaces simbólicos: src/view/zz-export/pages/enlazada.html, src/view/zz-export/pages/temas/enlazada.html, src/view/zz-export/parts/enlazada.html, src/statics/zz-export/enlazada.css.';
        $check($linkedExport['ok'] && $travelled === [] && is_file("{$root}/n2/site/about.html") && str_contains($texts($linkedExport, 'aviso'), $warned), 'n2 DISCRIMINANTE: ninguno de los cuatro viaja, un aviso los nombra y lo demás sale', [$travelled, $texts($linkedExport, 'aviso')]);
        $commit('los enlaces');
        $linkedCommitted = $export(from: null, committed: true);
        $check($linkedCommitted['ok'] && str_contains($texts($linkedCommitted, 'aviso'), $warned) && array_filter($zipNames($linkedCommitted['zip']), fn (string $name): bool => str_contains($name, 'enlazada')) === [], 'n3 con committed=yes y los enlaces en el commit, lo mismo', $texts($linkedCommitted, 'error'));
        $check(unlink("{$view}/parts/enlazada.html") && unlink("{$statics}/enlazada.css") && symlink($root, "{$statics}/enlazada.css") && symlink($target, "{$statics}/nueva.css") && symlink($target, "{$view}/pages/nueva.html"), 'n5 banco: un enlace borrado, uno cambiado y dos nuevos, sin commitear');
        $linkedPending = $export("{$root}/n5", false, null, committed: true);
        $check($linkedPending['ok'], 'n5b con committed=yes, un enlace sin commitear no cuenta', $texts($linkedPending, 'error'));
        $git('reset', '-q', '--hard', 'HEAD');
        $check(unlink("{$view}/pages/about.html") && symlink($target, "{$view}/pages/about.html"), 'n6 banco: una página del commit, cambiada por un enlace');
        $replaced = $export("{$root}/n6", false, null, committed: true);
        $check(!$replaced['ok'] && str_contains($texts($replaced, 'error'), 'del repositorio): src/view/zz-export/pages/about.html.'), 'n6b DISCRIMINANTE: esa sí cuenta: el commit la tiene y el paquete no la llevaría', $replaced);
        $clean();
        $check(symlink($root, "{$statics}/carpeta"), 'n7 banco: una carpeta enlazada en los estáticos');
        $starters = array_fill_keys(['parts/enlazada.html', 'enlazada.html', 'pages/temas/enlazada.html', 'assets/enlazada.css', 'assets/carpeta/x.css', 'parts/zz-libre.html'], "{$integration}/footer.html");
        $savedStarters = SiteContract::swapFilesForTesting(['project' => [], 'starter' => $starters]);
        $started = $export("{$root}/n7", false, null);
        SiteContract::swapFilesForTesting($savedStarters);
        $placed = array_values(array_filter(array_keys($starters), fn (string $file): bool => file_exists("{$root}/n7/site/{$file}")));
        $check($started['ok'] && $placed === ['parts/zz-libre.html'], 'n7b DISCRIMINANTE: donde el sitio tiene un enlace no se pone la pieza de partida (parte, página, estático y carpeta); donde no hay nada, sí', [$placed, $texts($started, 'error')]);
        $clean();
        $git('rm', '-q', '-r', '--', ...array_map(fn (string $link): string => substr($link, strlen($repo) + 1), $linked));
        $commit('sin los enlaces');
        $check(!str_contains($texts($export("{$root}/n4", false, null), 'aviso'), 'enlaces simbólicos'), 'n4 sin enlaces, sin aviso');
        $clean();
        $outsideSource = "{$root}/fuera.js";
        $write($outsideSource, "//contrato\n");
        $files = SiteContract::swapFilesForTesting(['project' => ['assets/js/contract.js' => $outsideSource], 'starter' => []]);
        $outside = $export(committed: true);
        SiteContract::swapFilesForTesting($files);
        $check(!$outside['ok'] && str_contains($texts($outside, 'error'), $outsideSource), 'c12 un archivo de fuera del repositorio no puede estar commiteado: se para y lo nombra', $outside);
        $nested = "{$repo}/files/design/otro";
        foreach (['pcs.json', ...array_map(fn (string $f): string => "site/{$f}", PublicSite::filesIn("{$adapted}/site"))] as $relative) {
            SiteImporter::copyFile("{$adapted}/{$relative}", "{$nested}/{$relative}");
        }
        TestRun::createToyRepository($nested);
        $inner = Repository::run($nested, ['add', '-A']) !== null && Repository::run($nested, ['-c', 'user.name=zz', '-c', 'user.email=zz@zz.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', 'commit', '-q', '-m', 'dentro']) !== null;
        $nestedExport = $export(from: 'files/design/otro', committed: true);
        $check($inner && !$nestedExport['ok'] && str_contains($texts($nestedExport, 'error'), 'files/design/otro/site/index.html'), 'c13 DISCRIMINANTE: un diseño commiteado en otro repositorio de dentro no está en el del proyecto', $nestedExport);
        SiteImporter::removeTree($nested); //RETORNO-IGNORADO: si queda, lo dice p4 en la siguiente corrida y z1 aquí
        $noGit = $export("{$root}/c14", false, committed: true, repository: $bare);
        $check(!$noGit['ok'] && !file_exists("{$root}/c14") && str_contains($texts($noGit, 'error'), 'committed=yes necesita un repositorio'), 'c14 sin repositorio de git, falla', $noGit);
        $check(putenv("GIT_DIR={$root}/no-es") && putenv("GIT_INDEX_FILE={$root}/no-es-indice"), 'c15 banco: variables GIT_* heredadas');
        $hooked = $export(committed: true);
        $check(putenv('GIT_DIR') && putenv('GIT_INDEX_FILE') && $hooked['ok'], 'c15b dentro de un gancho de git se mira este repositorio', $hooked);
        $clean();

        //─── s · PROJECT.md más viejo que la integración ─────────────────────────────────────────────────
        echoTerminal('[s] PROJECT.md más viejo que la integración');
        $none = ['required' => [], 'declaring' => []];
        $check(SiteExporter::staleProjectFile($repo) === $none, 's1 en el mismo commit, no es viejo', SiteExporter::staleProjectFile($repo));
        $write("{$integration}/ProjectContract.php", (string) file_get_contents("{$integration}/ProjectContract.php") . "//otra cosa\n");
        $commit('el código que declara');
        $declared = $export();
        $check(SiteExporter::staleProjectFile($repo) === ['required' => [], 'declaring' => ['src/integration/ProjectContract.php']] && $declared['ok'] && str_contains($texts($declared, 'aviso'), 'declara el contrato del diseño: src/integration/ProjectContract.php.'), 's2 DISCRIMINANTE: si cambió el código que declara el contrato, avisa y exporta', $declared);
        $clean();
        $write("{$integration}/contract.js", "//contrato dos\n");
        $pending = SiteExporter::staleProjectFile($repo);
        $check($pending['required'] === ['src/integration/contract.js'], 's3 lo que está sin commitear también cuenta', $pending);
        $write("{$integration}/footer.html", "<footer>PIE DOS</footer>\n");
        $write("{$adapted}/site/assets/js/contract.js", "//contrato dos\n");
        $write("{$statics}/js/contract.js", "//contrato dos\n");
        $commit('la integración');
        $stale = $export();
        $check(!$stale['ok'] && !file_exists($packages) && str_contains($texts($stale, 'error'), 'más viejo que la integración') && str_contains($texts($stale, 'error'), 'src/integration/contract.js, src/integration/footer.html.') && str_contains($texts($stale, 'error'), 'force=yes'), 's4 DISCRIMINANTE: si un commit posterior toca lo que el proyecto entrega, se para, nombra los archivos y no deja nada', $stale);
        $forced = $export(force: true);
        $check($forced['ok'] && str_contains($texts($forced, 'aviso'), 'más viejo que la integración'), 's5 con force=yes, avisa y exporta', $forced);
        $clean();
        $inside = $export('files/design/zz-hermana', false, null);
        $check($inside['ok'] && !str_contains($texts($inside, 'aviso'), 'PROJECT.md'), 's6 hacia files/design/, donde PROJECT.md no va, no se mira', $inside);
        $clean();
        $write($project, "# Reglas dos\n\n## Pendientes conocidos\n\nNinguno.\n");
        $check(SiteExporter::staleProjectFile($repo) === $none && SiteExporter::staleProjectFile($repo, $project) === $none, 's7 un PROJECT.md con cambios sin commitear no es viejo', SiteExporter::staleProjectFile($repo));
        $commit('PROJECT.md al día');
        $check(SiteExporter::staleProjectFile($repo) === $none, 's8 y commiteado, tampoco', SiteExporter::staleProjectFile($repo));
        $write("{$repo}/files/design/NUEVO.md", "# Reglas\n\n## Pendientes conocidos\n");
        $write("{$integration}/contract.js", "//contrato tres\n");
        $check(SiteExporter::staleProjectFile($repo, 'files/design/NUEVO.md') === $none && SiteExporter::staleProjectFile($repo)['required'] === ['src/integration/contract.js'], 's9 un PROJECT.md que nunca se commiteó no es viejo', SiteExporter::staleProjectFile($repo, 'files/design/NUEVO.md'));
        $write("{$repo}/files/design/node_modules/OTRO.md", "# Reglas\n\n## Pendientes conocidos\n");
        $check(SiteExporter::staleProjectFile($repo, 'files/design/node_modules/OTRO.md') === $none, 's9b ni uno que git ignora', SiteExporter::staleProjectFile($repo, 'files/design/node_modules/OTRO.md'));
        $check(SiteExporter::staleProjectFile($repo, 'files/design/no-esta.md') === $none && SiteExporter::staleProjectFile($bare) === $none && SiteExporter::staleProjectFile("{$root}/no-existe") === $none, 's10 sin PROJECT.md, sin git o sin carpeta, nada que mirar');
        $clean();
        $ignored = "{$integration}/node_modules/zz.js";
        $write($ignored, "//\n");
        $files = SiteContract::swapFilesForTesting(['project' => ['assets/js/zz.js' => $ignored], 'starter' => []]);
        $ignoredStale = SiteExporter::staleProjectFile($repo);
        SiteContract::swapFilesForTesting($files);
        $check($ignoredStale === $none, 's11 un archivo que git ignora no tiene historia: no cuenta', $ignoredStale);

        //─── m · El ejemplo del kit con los módulos apagados ─────────────────────────────────────────────
        echoTerminal('[m] El paquete de partida con Publicaciones y Contacto apagados');
        ResourceRegistry::swapForTesting([]);
        $actions->setValue(null, []);
        $check(ResourceRegistry::get('publications') === null && !FormActionRegistry::has('contact'), 'm1 banco: ni el recurso publications ni la acción contact');
        $start = $export("{$root}/m2", false, null, name: 'zz-nuevo');
        $startWarnings = $texts($start, 'aviso');
        $check($start['ok'] && is_file("{$root}/m2/site/news.html") && str_contains($startWarnings, 'Este proyecto no tiene ese recurso') && str_contains($startWarnings, 'Este proyecto no tiene esa acción'), 'm2 DISCRIMINANTE: el paquete de partida sale, con un aviso por cada parte que sobra', $start);
        $write("{$kit}/example/site/about.html", str_replace('</body>', "<pcs-zz-inventada></pcs-zz-inventada>\n</body>", (string) file_get_contents("{$kit}/example/site/about.html")));
        $broken = $export("{$root}/m3", false, null, name: 'zz-nuevo');
        $brokenErrors = $texts($broken, 'error');
        $check(!$broken['ok'] && !file_exists("{$root}/m3") && str_contains($brokenErrors, 'pcs-zz-inventada') && !str_contains($brokenErrors, 'recurso que no existe'), 'm3 DISCRIMINANTE: cualquier otro error del ejemplo sigue parando', $broken);
        $clean();
        $fromExample = $export("{$root}/m4", false, 'src/kit/example', name: 'zz-nuevo');
        $check(!$fromExample['ok'] && str_contains($texts($fromExample, 'error'), 'recurso que no existe'), 'm4 desde una carpeta (from=), un recurso sin registrar sigue siendo un error', $fromExample);
        $problem = ['level' => 'error', 'file' => 'site/x.html', 'line' => 1, 'message' => 'La lista data-pcs-list="zz-items" pide un recurso que no existe ().', 'fix' => ''];
        ResourceRegistry::swapForTesting(['zz-items' => ResourceContract::estimated('zz-items', ['title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'T']], [])]);
        $check(SiteExporter::unregisteredAsWarnings([$problem])[0]['level'] === 'error', 'm5 si el recurso está registrado, la frase sola no baja el error');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        ResourceRegistry::swapForTesting($previousResources);
        MarkRegistry::swapForTesting($previousMarks);
        $actions->setValue(null, $previousActions);
        SiteContract::swapForTesting($previousContract[0]);
        SiteContract::swapFilesForTesting($previousContract[1]);
        SiteContract::swapHandledForTesting($previousContract[2]);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('public-site-export al entregar: from= con el sitio importado (su nombre, el aviso de las diferencias y served), las herramientas de tools/ (protegidas, y la recepción no las toma por algo que sobra), el .zip en files/design/paquetes/ sin dejar nada suelto, committed=yes con cada parte sin commitear, PROJECT.md más viejo que la integración (parada, aviso y force=yes), quién declara el contrato, y el paquete de partida con Publicaciones y Contacto apagados.')->setEffects([CliActions::EFFECT_FILES])->register();
